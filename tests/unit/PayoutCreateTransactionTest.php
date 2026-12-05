<?php
/**
 * DR2-REVIEW-P1-04 — atomicidad real de create_request.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class PayoutCreateTransactionTest extends LTMS_Unit_Test_Case {
    private object $original_wpdb;

    protected function setUp(): void {
        parent::setUp();
        $this->original_wpdb = $GLOBALS['wpdb'];
        \LTMS_Core_Config::flush_cache();
        \LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        \LTMS_Business_Wallet::rollback_transaction();

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );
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
        $GLOBALS['wpdb'] = new PayoutCreateTransactionWpdb( $mode, $timeline );
    }

    public function test_insert_failure_restores_wallet_and_emits_no_commit_hook(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'insert_fail', $timeline );

        $result = \LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok' );

        $this->assertFalse( $result['success'] );
        $this->assertSame( '500000.00', $GLOBALS['wpdb']->wallet['balance'] );
        $this->assertSame( '100000.00', $GLOBALS['wpdb']->wallet['balance_pending'] );
        $this->assertSame( [], $GLOBALS['wpdb']->wallet_transactions );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && $event[1] === 'ltms_wallet_tx_committed'
        ) ) );
    }

    public function test_commit_unknown_requires_reconciliation_and_no_commit_hook(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( 'commit_fail', $timeline );

        $result = \LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok' );

        $this->assertFalse( $result['success'] );
        $this->assertStringContainsString( 'No pudimos confirmar el resultado', $result['message'] );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && $event[1] === 'ltms_wallet_tx_committed'
        ) ) );
    }

    public function test_success_emits_wallet_hook_after_commit(): void {
        $timeline = (object) [ 'events' => [] ];
        $this->scenario( '', $timeline );

        $result = \LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok' );

        $this->assertTrue( $result['success'], var_export( $result, true ) );
        $commit_index = null;
        $hook_index   = null;
        foreach ( $timeline->events as $index => $event ) {
            if ( $commit_index === null && $event[0] === 'sql' && $event[1] === 'COMMIT' ) {
                $commit_index = $index;
            }
            if ( $hook_index === null && $event[0] === 'action' && $event[1] === 'ltms_wallet_tx_committed' ) {
                $hook_index = $index;
            }
        }
        $this->assertNotNull( $commit_index );
        $this->assertNotNull( $hook_index );
        $this->assertGreaterThan( $commit_index, $hook_index );
    }
}

final class PayoutCreateTransactionWpdb {
    public string $prefix = 'wp_';
    public string $last_error = 'forced payout create failure';
    public int $insert_id = 1;
    public array $wallet_transactions = [];
    public array $wallet = [
        'id' => 1, 'vendor_id' => 10, 'balance' => '500000.00', 'balance_pending' => '100000.00',
        'balance_reserved' => '0.00', 'currency' => 'COP', 'is_frozen' => 0,
        'total_earned' => '0.00', 'total_withdrawn' => '0.00',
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
            }
            return true;
        }
        return true;
    }

    public function get_var( mixed $query = null ): mixed { return null; }

    public function get_row( mixed $query = null, string $output = 'OBJECT', int $y = 0 ): mixed {
        if ( is_string( $query ) && str_contains( $query, 'lt_vendor_wallets' ) ) {
            return $output === ARRAY_A ? $this->wallet : (object) $this->wallet;
        }
        return null;
    }

    public function get_results( mixed $query = null, string $output = 'OBJECT' ): array { return []; }

    public function insert( string $table, array $data, mixed $formats = null ): int|bool {
        if ( str_contains( $table, 'lt_payout_requests' ) && $this->mode === 'insert_fail' ) {
            return false;
        }
        if ( str_contains( $table, 'lt_wallet_transactions' ) ) {
            $this->wallet_transactions[] = $data;
        }
        return 1;
    }

    public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int|bool {
        if ( str_contains( $table, 'lt_vendor_wallets' ) ) {
            $this->wallet = array_merge( $this->wallet, $data );
        }
        return 1;
    }

    public function get_charset_collate(): string {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }
}
