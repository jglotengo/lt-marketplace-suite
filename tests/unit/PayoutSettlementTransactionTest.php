<?php
/**
 * DR2-REVIEW-P0-01 — atomicidad release + payout debit.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class PayoutSettlementTransactionTest extends LTMS_Unit_Test_Case {
    private object $original_wpdb;

    protected function setUp(): void {
        parent::setUp();
        $this->original_wpdb = $GLOBALS['wpdb'];
        \LTMS_Business_Wallet::rollback_transaction();
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( 'get_userdata' )->justReturn( null );
        Functions\when( 'get_option' )->justReturn( 'no' );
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
        $GLOBALS['wpdb'] = new PayoutSettlementTransactionWpdb( $mode, $timeline );
    }

    public function test_debit_failure_rolls_back_release_and_retry_settles_exactly_once(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'debit_fail_once', $timeline );

        $first = \LTMS_Payout_Scheduler::complete( 7, 1, 'op_7' );

        $this->assertFalse( $first['success'] );
        $this->assertSame( '20.00', $GLOBALS['wpdb']->wallet['balance'] );
        $this->assertSame( '80.00', $GLOBALS['wpdb']->wallet['balance_pending'] );
        $this->assertSame( [], $GLOBALS['wpdb']->wallet_transactions );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && in_array( $event[1], [ 'ltms_wallet_tx_committed', 'ltms_payout_completed' ], true )
        ) ) );

        $second = \LTMS_Payout_Scheduler::complete( 7, 1, 'op_7' );

        $this->assertTrue( $second['success'], var_export( $second, true ) );
        $this->assertEqualsWithDelta( 20.0, (float) $GLOBALS['wpdb']->wallet['balance'], 0.001, 'release(+80) y payout(−80) se anulan: el saldo vuelve al inicial.' );
        $this->assertEqualsWithDelta( 0.0, (float) $GLOBALS['wpdb']->wallet['balance_pending'], 0.001 );
        $this->assertSame( [ 'release', 'payout' ], array_column( $GLOBALS['wpdb']->wallet_transactions, 'type' ) );
        $this->assertSame( 'completed', $GLOBALS['wpdb']->payout['status'] );
        $this->assertSame( 1, count( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && $event[1] === 'ltms_payout_completed'
        ) ) );
    }

    public function test_settlement_commit_unknown_emits_no_completed_hooks(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'commit_fail', $timeline );

        $result = \LTMS_Payout_Scheduler::complete( 7, 1, 'op_7' );

        $this->assertFalse( $result['success'] );
        $this->assertStringContainsString( 'reconciliación manual', $result['message'] );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && in_array( $event[1], [ 'ltms_wallet_tx_committed', 'ltms_payout_completed' ], true )
        ) ) );
    }
}

final class PayoutSettlementTransactionWpdb {
    public string $prefix = 'wp_';
    public string $last_error = 'forced settlement failure';
    public int $insert_id = 1;
    public array $wallet_transactions = [];
    public array $wallet = [
        'id' => 1, 'vendor_id' => 10, 'balance' => '20.00', 'balance_pending' => '80.00',
        'balance_reserved' => '0.00', 'currency' => 'COP', 'is_frozen' => 0,
        'total_earned' => '0.00', 'total_withdrawn' => '0.00',
    ];
    public array $payout = [
        'id' => 7, 'vendor_id' => 10, 'amount' => '80.00', 'net_amount' => '80.00',
        'status' => 'processing', 'method' => 'openpay', 'gateway_ref' => 'op_7', 'notes' => '',
    ];
    private array $snapshot = [];
    private bool $debit_failed = false;

    public function __construct( private string $mode, private object $timeline ) {}

    public function prepare( string $query, mixed ...$args ): string { return $query; }

    public function query( string $query ): int|bool {
        $this->timeline->events[] = [ 'sql', $query ];
        if ( $query === 'START TRANSACTION' ) {
            $this->snapshot = [
                'wallet' => $this->wallet,
                'wallet_transactions' => $this->wallet_transactions,
                'payout' => $this->payout,
            ];
            return true;
        }
        if ( $query === 'COMMIT' ) {
            return $this->mode === 'commit_fail' ? false : true;
        }
        if ( $query === 'ROLLBACK' ) {
            if ( $this->snapshot ) {
                $this->wallet              = $this->snapshot['wallet'];
                $this->wallet_transactions = $this->snapshot['wallet_transactions'];
                $this->payout              = $this->snapshot['payout'];
            }
            return true;
        }
        return true;
    }

    public function get_var( mixed $query = null ): mixed {
        $q = (string) $query;
        if ( str_contains( $q, 'GET_LOCK' ) ) {
            return 1;
        }
        if ( str_contains( $q, 'lt_wallet_transactions' ) && str_contains( $q, 'reference' ) ) {
            foreach ( $this->wallet_transactions as $index => $tx ) {
                if ( str_contains( $q, (string) $tx['reference'] ) ) {
                    return $index + 1;
                }
            }
        }
        return null;
    }

    public function get_row( mixed $query = null, string $output = 'OBJECT', int $y = 0 ): mixed {
        $q = (string) $query;
        if ( str_contains( $q, 'lt_vendor_wallets' ) ) {
            return $output === ARRAY_A ? $this->wallet : (object) $this->wallet;
        }
        if ( str_contains( $q, 'lt_payout_requests' ) ) {
            return $output === ARRAY_A ? $this->payout : (object) $this->payout;
        }
        return null;
    }

    public function get_results( mixed $query = null, string $output = 'OBJECT' ): array { return []; }

    public function insert( string $table, array $data, mixed $formats = null ): int|bool {
        if ( str_contains( $table, 'lt_wallet_transactions' ) ) {
            $this->wallet_transactions[] = $data;
        }
        return 1;
    }

    public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int|bool {
        if ( str_contains( $table, 'lt_vendor_wallets' ) ) {
            $new_withdrawn = (float) ( $data['total_withdrawn'] ?? (float) $this->wallet['total_withdrawn'] );
            if ( $this->mode === 'debit_fail_once' && ! $this->debit_failed && $new_withdrawn > (float) $this->wallet['total_withdrawn'] ) {
                $this->debit_failed = true;
                return false;
            }
            $this->wallet = array_merge( $this->wallet, $data );
            return 1;
        }
        if ( str_contains( $table, 'lt_payout_requests' ) ) {
            $this->payout = array_merge( $this->payout, $data );
        }
        return 1;
    }

    public function get_charset_collate(): string {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }
}
