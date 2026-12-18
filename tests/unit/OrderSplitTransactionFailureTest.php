<?php
/**
 * DR2-REVIEW-P1-05/06 — fronteras SQL y diferimiento de hooks wallet.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class OrderSplitTransactionFailureTest extends LTMS_Unit_Test_Case {
    private object $original_wpdb;

    protected function setUp(): void {
        parent::setUp();
        $this->original_wpdb = $GLOBALS['wpdb'];
        \LTMS_Core_Config::flush_cache();
        \LTMS_Core_Config::set( 'ltms_platform_commission_rate', 0.10 );
        \LTMS_Core_Config::set( 'ltms_mlm_enabled', 'no' );
        \LTMS_Business_Wallet::rollback_transaction();
    }

    protected function tearDown(): void {
        \LTMS_Business_Wallet::rollback_transaction();
        $GLOBALS['wpdb'] = $this->original_wpdb;
        parent::tearDown();
    }

    private function prepare_scenario( string $mode, object $timeline ): \WC_Order {
        Functions\when( 'get_post_meta' )->alias(
            static fn( $pid, $key, $single = true ) => $key === '_ltms_vendor_id' ? '10' : ( $key === '_ltms_product_type' ? 'physical' : '' )
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 10, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_key' )->alias(
            static fn( $key ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) )
        );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( 'wp_list_pluck' )->alias(
            static fn( $list, $field ) => array_map(
                static fn( $item ) => is_array( $item ) ? ( $item[ $field ] ?? null ) : ( is_object( $item ) ? ( $item->$field ?? null ) : null ),
                (array) $list
            )
        );
        Functions\when( 'do_action' )->alias(
            static function( string $tag, ...$args ) use ( $timeline ): void {
                $timeline->events[] = [ 'action', $tag ];
            }
        );

        $GLOBALS['wpdb'] = new OrderSplitTransactionWpdb( $mode, $timeline );
        $item = new class {
            public function get_product_id(): int { return 20; }
            public function get_name(): string { return 'Producto Test'; }
            public function get_quantity(): int { return 1; }
            public function get_subtotal(): float { return 100000.0; }
            public function get_total(): float { return 100000.0; }
        };

        return new class( $item ) extends \WC_Order {
            public function __construct( private object $item ) {}
            public function get_id(): int { return 10; }
            public function get_order_number(): string { return '10'; }
            public function get_currency(): string { return 'COP'; }
            public function get_billing_city(): string { return 'bogota'; }
            public function get_meta( string $key, bool $single = true, string $context = 'view' ): mixed {
                if ( $key === '_ltms_vendor_id' ) return 10;
                if ( $key === '_ltms_product_type' ) return 'physical';
                if ( $key === '_ltms_buyer_type' ) return 'person';
                if ( $key === '_ltms_buyer_regime' ) return 'persona_natural';
                return '';
            }
            public function get_items( $types = 'line_item' ): array { return [ $this->item ]; }
        };
    }

    public function test_start_failure_is_retryable_and_emits_no_commit_hook(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( 'start_fail', $timeline );

        try {
            \LTMS_Business_Order_Split::process( $order );
            $this->fail( 'START=false debe producir ORDER_SPLIT_TX_FAILED.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringStartsWith( 'ORDER_SPLIT_TX_FAILED:', $e->getMessage() );
        }

        $this->assertSame( [], $GLOBALS['wpdb']->hold_rows );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && $event[1] === 'ltms_wallet_tx_committed'
        ) ) );
    }

    public function test_commit_failure_is_indeterminate_and_emits_no_post_commit_effects(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( 'commit_fail', $timeline );

        try {
            \LTMS_Business_Order_Split::process( $order );
            $this->fail( 'COMMIT=false debe producir ORDER_SPLIT_COMMIT_UNKNOWN.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringStartsWith( 'ORDER_SPLIT_COMMIT_UNKNOWN:', $e->getMessage() );
        }

        $forbidden = array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && in_array(
                $event[1],
                [ 'ltms_wallet_tx_committed', 'ltms_order_paid_after_split', 'ltms_order_paid' ],
                true
            )
        ) );
        $this->assertSame( [], $forbidden );
    }

    public function test_rollback_failure_requires_reconciliation_and_no_commit_hook(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( 'rollback_fail', $timeline );

        try {
            \LTMS_Business_Order_Split::process( $order );
            $this->fail( 'ROLLBACK=false debe producir ORDER_SPLIT_ROLLBACK_FAILED.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringStartsWith( 'ORDER_SPLIT_ROLLBACK_FAILED:', $e->getMessage() );
        }

        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && $event[1] === 'ltms_wallet_tx_committed'
        ) ) );
    }

    public function test_wallet_commit_hook_is_emitted_only_after_real_commit(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( '', $timeline );

        \LTMS_Business_Order_Split::process( $order );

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
        $this->assertNotNull( $commit_index, 'Debe existir COMMIT real antes del hook.' );
        $this->assertNotNull( $hook_index, 'El hook exitoso debe emitirse.' );
        $this->assertGreaterThan( $commit_index, $hook_index, 'ltms_wallet_tx_committed debe ir DESPUÉS del COMMIT.' );
    }
    public function test_listener_transaction_failure_resets_claim_and_stops_pipeline(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( 'start_fail', $timeline );
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_payment_complete' );
        Functions\when( 'add_post_meta' )->justReturn( true );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        \LTMS_Order_Paid_Listener::on_order_paid( 10 );

        $reset = array_values( array_filter(
            $GLOBALS['wpdb']->meta_queries,
            static fn( string $query ): bool => str_contains( $query, "SET meta_value = '0' WHERE" ) && str_contains( $query, 'meta_value = %d' )
        ) );
        $this->assertNotSame( [], $reset, var_export( [ $timeline->events, $GLOBALS['wpdb']->meta_queries ], true ) );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && in_array( $event[1], [ 'ltms_wallet_tx_committed', 'ltms_order_paid_after_split', 'ltms_order_paid' ], true )
        ) ) );
    }

    public function test_listener_commit_unknown_does_not_reset_or_continue(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( 'commit_fail', $timeline );
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_payment_complete' );
        Functions\when( 'add_post_meta' )->justReturn( true );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        \LTMS_Order_Paid_Listener::on_order_paid( 10 );

        $reset = array_values( array_filter(
            $GLOBALS['wpdb']->meta_queries,
            static fn( string $query ): bool => str_contains( $query, "SET meta_value = '0' WHERE" ) && str_contains( $query, 'meta_value = %d' )
        ) );
        $this->assertSame( [], $reset, 'COMMIT desconocido no debe resetear ni habilitar retry ciego.' );
        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'action' && in_array( $event[1], [ 'ltms_wallet_tx_committed', 'ltms_order_paid_after_split', 'ltms_order_paid' ], true )
        ) ) );
    }
    public function test_stale_claim_with_financial_evidence_is_indeterminate_not_retried(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( '', $timeline );
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_payment_complete' );
        Functions\when( 'add_post_meta' )->justReturn( true );
        Functions\when( 'wc_get_order' )->justReturn( $order );
        Functions\when( 'get_post_meta' )->alias(
            static fn( $pid, $key, $single = true ) => match( $key ) {
                '_ltms_commissions_processed' => '123',
                '_ltms_vendor_id' => '10',
                '_ltms_product_type' => 'physical',
                default => '',
            }
        );
        $GLOBALS['wpdb']->stale_evidence = true;
        $GLOBALS['wpdb']->authoritative_claim = '123';

        \LTMS_Order_Paid_Listener::on_order_paid( 10 );

        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'sql' && $event[1] === 'START TRANSACTION'
        ) ) );
        $this->assertNotSame( [], array_values( array_filter(
            $GLOBALS['wpdb']->meta_queries,
            static fn( string $query ): bool => str_contains( $query, "SET meta_value = 'indeterminate'" )
        ) ) );
    }

    public function test_legacy_claim_one_is_not_marked_complete_or_replayed(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( '', $timeline );
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_payment_complete' );
        Functions\when( 'add_post_meta' )->justReturn( true );
        Functions\when( 'wc_get_order' )->justReturn( $order );
        Functions\when( 'get_post_meta' )->alias(
            static fn( $pid, $key, $single = true ) => match( $key ) {
                '_ltms_commissions_processed' => '1',
                '_ltms_order_paid_claim_protocol' => '',
                '_ltms_vendor_id' => '10',
                '_ltms_product_type' => 'physical',
                default => '',
            }
        );
        $GLOBALS['wpdb']->authoritative_claim = '1';
        $GLOBALS['wpdb']->authoritative_protocol = '';

        \LTMS_Order_Paid_Listener::on_order_paid( 10 );

        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'sql' && $event[1] === 'START TRANSACTION'
        ) ) );
        $this->assertNotSame( [], array_values( array_filter(
            $GLOBALS['wpdb']->meta_queries,
            static fn( string $query ): bool => str_contains( $query, "SET meta_value = 'indeterminate'" )
        ) ) );
    }
    public function test_stale_db_claim_is_checked_even_when_meta_cache_says_zero(): void {
        $timeline = (object) [ 'events' => [] ];
        $order    = $this->prepare_scenario( '', $timeline );
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_payment_complete' );
        Functions\when( 'add_post_meta' )->justReturn( true );
        Functions\when( 'wc_get_order' )->justReturn( $order );
        Functions\when( 'get_post_meta' )->justReturn( '0' );
        $GLOBALS['wpdb']->authoritative_claim = '123';
        $GLOBALS['wpdb']->stale_evidence = true;

        \LTMS_Order_Paid_Listener::on_order_paid( 10 );

        $this->assertSame( [], array_values( array_filter(
            $timeline->events,
            static fn( array $event ): bool => $event[0] === 'sql' && $event[1] === 'START TRANSACTION'
        ) ) );
        $this->assertNotSame( [], array_values( array_filter(
            $GLOBALS['wpdb']->meta_queries,
            static fn( string $query ): bool => str_contains( $query, "SET meta_value = 'indeterminate'" )
        ) ) );
    }
}

final class OrderSplitTransactionWpdb {
    public string $prefix = 'wp_';
    public string $last_error = 'forced transaction failure';
    public int $insert_id = 1;
    public array $hold_rows = [];
    public array $meta_queries = [];
    public bool $stale_evidence = false;
    public ?string $authoritative_claim = null;
    public ?string $authoritative_protocol = null;
    public array $last_prepare_args = [];
    public string $postmeta = 'wp_postmeta';
    public array $wallet = [
        'id' => 1, 'vendor_id' => 10, 'balance' => '0.00', 'balance_pending' => '0.00',
        'balance_reserved' => '0.00', 'currency' => 'COP', 'is_frozen' => 0,
        'total_earned' => '0.00', 'total_withdrawn' => '0.00',
    ];
    private array $snapshot = [];

    public function __construct( private string $mode, private object $timeline ) {}

    public function prepare( string $query, mixed ...$args ): string {
        $this->last_prepare_args = $args;
        return $query;
    }

    public function query( string $query ): int|bool {
        $this->timeline->events[] = [ 'sql', $query ];
        if ( str_contains( $query, 'postmeta' ) ) {
            $this->meta_queries[] = $query;
        }
        if ( $query === 'START TRANSACTION' ) {
            $this->snapshot = [ 'wallet' => $this->wallet, 'hold_rows' => $this->hold_rows ];
            return $this->mode === 'start_fail' ? false : true;
        }
        if ( $query === 'COMMIT' ) {
            return $this->mode === 'commit_fail' ? false : true;
        }
        if ( $query === 'ROLLBACK' ) {
            if ( $this->mode === 'rollback_fail' ) {
                return false;
            }
            if ( $this->snapshot ) {
                $this->wallet    = $this->snapshot['wallet'];
                $this->hold_rows = $this->snapshot['hold_rows'];
            }
            return true;
        }
        return true;
    }

    public function get_var( mixed $query = null ): mixed {
        if ( is_string( $query ) && str_contains( $query, 'GET_LOCK' ) ) {
            return 1;
        }
        if ( is_string( $query ) && str_contains( $query, 'SELECT meta_value' ) && in_array( '_ltms_order_paid_claim_protocol', $this->last_prepare_args, true ) ) {
            return $this->authoritative_protocol;
        }
        if ( is_string( $query ) && str_contains( $query, 'SELECT meta_value' ) && in_array( '_ltms_commissions_processed', $this->last_prepare_args, true ) ) {
            return $this->authoritative_claim ?? '0';
        }
        if ( $this->stale_evidence && is_string( $query ) && str_contains( $query, 'lt_wallet_transactions' ) ) {
            return 123;
        }
        return null;
    }

    public function get_row( mixed $query = null, string $output = 'OBJECT', int $y = 0 ): mixed {
        if ( is_string( $query ) && str_contains( $query, 'lt_vendor_wallets' ) ) {
            return $output === ARRAY_A ? $this->wallet : (object) $this->wallet;
        }
        return null;
    }

    public function get_results( mixed $query = null, string $output = 'OBJECT' ): array { return []; }

    public function insert( string $table, array $data, mixed $formats = null ): int|bool {
        if ( str_contains( $table, 'lt_commissions' ) && in_array( $this->mode, [ 'insert_fail', 'rollback_fail' ], true ) ) {
            return false;
        }
        if ( str_contains( $table, 'lt_wallet_holds' ) ) {
            $this->hold_rows[] = $data;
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
