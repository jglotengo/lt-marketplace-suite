<?php
/**
 * DR2-REVIEW-P0-02/P1-03 — fronteras Wallet, FX, CP, Refund y Booking.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class WalletExternalBoundaryTest extends LTMS_Unit_Test_Case {
    private object $original_wpdb;

    protected function setUp(): void {
        parent::setUp();
        $this->original_wpdb = $GLOBALS['wpdb'];
        \LTMS_Business_Wallet::rollback_transaction();
        \LTMS_Core_Config::set( 'ltms_fx_manual_overrides', [ 'COP_MXN' => 0.005 ] );

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( 'delete_transient' )->justReturn( true );
    }

    protected function tearDown(): void {
        \LTMS_Business_Wallet::rollback_transaction();
        $GLOBALS['wpdb'] = $this->original_wpdb;
        parent::tearDown();
    }

    private function scenario( string $mode, object $timeline ): void {
        Functions\when( 'do_action' )->alias(
            static function( string $tag, ...$args ) use ( $timeline ): void {
                $timeline->events[] = [ 'action', $tag ];
            }
        );
        $GLOBALS['wpdb'] = new WalletExternalBoundaryWpdb( $mode, $timeline );
    }

    public function test_wallet_start_failure_does_not_mutate_wallet(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'start_fail', $timeline );

        try {
            \LTMS_Business_Wallet::credit( 10, 100.0, 'test' );
            $this->fail( 'START=false debe lanzar WALLET_TX_START_FAILED.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringStartsWith( 'WALLET_TX_START_FAILED:', $e->getMessage() );
        }

        $this->assertSame( [], $GLOBALS['wpdb']->wallet_transactions );
        $this->assertSame( '0.00', $GLOBALS['wpdb']->wallet['balance'] );
    }

    public function test_wallet_commit_failure_rolls_back_without_hook(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'commit_fail', $timeline );

        try {
            \LTMS_Business_Wallet::credit( 10, 100.0, 'test' );
            $this->fail( 'COMMIT=false debe lanzar WALLET_TX_COMMIT_UNKNOWN.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringStartsWith( 'WALLET_TX_COMMIT_UNKNOWN:', $e->getMessage() );
        }

        $this->assertSame( [], $GLOBALS['wpdb']->wallet_transactions );
        $this->assertSame( '0.00', $GLOBALS['wpdb']->wallet['balance'] );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && $event[1] === 'ltms_wallet_tx_committed'
        ) ) );
    }

    public function test_fx_commit_failure_returns_false_without_fx_hook(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'commit_fail', $timeline );

        $result = \LTMS_Business_Wallet::convert_balance( 10, 'COP', 'MXN', 100.0 );

        $this->assertFalse( $result['success'] );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && in_array( $event[1], [ 'ltms_wallet_fx_converted', 'ltms_wallet_tx_committed' ], true )
        ) ) );
    }

    public function test_consumer_hold_commit_failure_rolls_back_hold_and_wallet(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'commit_fail', $timeline );

        try {
            \LTMS_Business_Consumer_Protection::hold_commission( 10, 100.0, 1000 );
            $this->fail( 'COMMIT indeterminado debe propagarse para bloquear fallback ReDi.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'COMMISSION_HOLD_COMMIT_UNKNOWN', $e->getMessage() );
        }
        $this->assertSame( [], $GLOBALS['wpdb']->hold_rows );
        $this->assertSame( [], $GLOBALS['wpdb']->wallet_transactions );
        $this->assertSame( '0.00', $GLOBALS['wpdb']->wallet['balance'] );
        $this->assertSame( '0.00', $GLOBALS['wpdb']->wallet['balance_pending'] );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && $event[1] === 'ltms_wallet_tx_committed'
        ) ) );
    }

    public function test_refund_commit_unknown_does_not_fallback_clawback(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'commit_fail', $timeline );

        $this->assertFalse( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 10, 100, 500, 100.0 ) );
        $this->assertSame( [], $GLOBALS['wpdb']->wallet_transactions );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && $event[1] === 'ltms_wallet_tx_committed'
        ) ) );
    }

    public function test_cron_release_then_refund_does_not_release_other_holds(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( '', $timeline );
        $GLOBALS['wpdb']->wallet['balance_pending'] = '120.00'; // 80 hold original + 40 de otro pedido.

        try {
            $this->assertTrue( \LTMS_Business_Consumer_Protection::release_single_hold( 9, 10 ) );
        } catch ( \Throwable $e ) {
            $this->fail( $e->getMessage() );
        }
        $this->assertSame( 'released', $GLOBALS['wpdb']->single_hold['status'] );
        $this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 10, 100, 500, 80.0 ), var_export( $GLOBALS['wpdb']->wallet, true ) );

        $types = array_column( $GLOBALS['wpdb']->wallet_transactions, 'type' );
        $this->assertSame( [ 'release', 'debit' ], $types, 'Solo la liberación del cron y el clawback correcto, sin segundo release.' );
        $this->assertEqualsWithDelta( 0.0, (float) $GLOBALS['wpdb']->wallet['balance'], 0.01 );
        $this->assertEqualsWithDelta( 40.0, (float) $GLOBALS['wpdb']->wallet['balance_pending'], 0.01, 'El hold ajeno de 40 permanece retenido.' );
    }

    public function test_booking_claim_false_never_credits_or_emits_hooks(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'claim_fail', $timeline );

        \LTMS_Core_Cron_Manager::release_booking_deposits();

        $this->assertSame( [], $GLOBALS['wpdb']->wallet_transactions );
        $this->assertSame( 'checked_out', $GLOBALS['wpdb']->booking['status'] );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && in_array( $event[1], [ 'ltms_wallet_tx_committed', 'ltms_booking_deposit_released' ], true )
        ) ) );
    }
}

final class WalletExternalBoundaryWpdb {
    public string $prefix = 'wp_';
    public string $options = 'wp_options';
    public int $rows_affected = 1;
    public string $last_error = 'forced external boundary failure';
    public int $insert_id = 1;
    public array $wallet_transactions = [];
    public array $hold_rows = [];
    public array $wallet = [
        'id' => 1, 'vendor_id' => 10, 'balance' => '0.00', 'balance_pending' => '0.00',
        'balance_reserved' => '0.00', 'currency' => 'COP', 'is_frozen' => 0,
        'total_earned' => '0.00', 'total_withdrawn' => '0.00',
    ];
    public array $booking = [
        'id' => 7, 'vendor_id' => 10, 'deposit_amount' => '100.00', 'status' => 'checked_out',
    ];
    public array $single_hold = [
        'id' => 9, 'order_id' => 100, 'vendor_id' => 10, 'amount' => '80.00',
        'status' => 'held', 'reason' => 'consumer_protection',
    ];
    private array $snapshot = [];

    public function __construct( private string $mode, private object $timeline ) {}

    public function prepare( string $query, mixed ...$args ): string { return $query; }

    public function query( string $query ): int|bool {
        $this->timeline->events[] = [ 'sql', $query ];
        if ( $query === 'START TRANSACTION' ) {
            $this->snapshot = [
                'wallet' => $this->wallet,
                'wallet_transactions' => $this->wallet_transactions,
                'hold_rows' => $this->hold_rows,
                'booking' => $this->booking,
            ];
            return $this->mode === 'start_fail' ? false : true;
        }
        if ( $query === 'COMMIT' ) {
            return $this->mode === 'commit_fail' ? false : true;
        }
        if ( $query === 'ROLLBACK' ) {
            if ( $this->snapshot ) {
                $this->wallet              = $this->snapshot['wallet'];
                $this->wallet_transactions = $this->snapshot['wallet_transactions'];
                $this->hold_rows           = $this->snapshot['hold_rows'];
                $this->booking             = $this->snapshot['booking'];
            }
            return true;
        }
        return true;
    }

    public function get_var( mixed $query = null ): mixed {
        return is_string( $query ) && str_contains( $query, 'GET_LOCK' ) ? 1 : null;
    }

    public function get_col( mixed $query = null ): array { return [ 7 ]; }

    public function get_row( mixed $query = null, string $output = 'OBJECT', int $y = 0 ): mixed {
        $q = (string) $query;
        if ( str_contains( $q, 'lt_vendor_wallets' ) ) {
            return $output === ARRAY_A ? $this->wallet : (object) $this->wallet;
        }
        if ( str_contains( $q, 'lt_wallet_holds' ) ) {
            return in_array( $this->single_hold['status'], [ 'held', 'frozen' ], true )
                ? (object) $this->single_hold
                : null;
        }
        if ( str_contains( $q, 'lt_bookings' ) ) {
            return $output === ARRAY_A ? $this->booking : (object) $this->booking;
        }
        return null;
    }

    public function get_results( mixed $query = null, string $output = 'OBJECT' ): array { return []; }

    public function insert( string $table, array $data, mixed $formats = null ): int|bool {
        if ( str_contains( $table, 'lt_wallet_holds' ) ) {
            $this->hold_rows[] = $data;
        }
        if ( str_contains( $table, 'lt_wallet_transactions' ) ) {
            $this->wallet_transactions[] = $data;
        }
        return 1;
    }

    public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int|bool {
        if ( str_contains( $table, 'lt_bookings' ) ) {
            if ( $this->mode === 'claim_fail' ) {
                return false;
            }
            $this->booking = array_merge( $this->booking, $data );
            return 1;
        }
        if ( str_contains( $table, 'lt_wallet_holds' ) ) {
            $this->single_hold = array_merge( $this->single_hold, $data );
        }
        if ( str_contains( $table, 'lt_vendor_wallets' ) ) {
            $this->wallet = array_merge( $this->wallet, $data );
        }
        return 1;
    }

    public function get_charset_collate(): string {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }
}
