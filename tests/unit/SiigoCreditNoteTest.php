<?php
/**
 * SIIGO-REFUND-2026-12-10 — nota de crédito e idempotencia por reembolso.
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class SiigoCreditNoteApiFake extends \LTMS_Abstract_API_Client {
    public array $create_results = [];
    public array $get_results = [];
    public array $create_calls = [];
    public array $get_calls = [];
    public function health_check(): array { return [ 'status' => 'ok', 'message' => 'fake' ]; }
    public function get_provider_slug(): string { return 'siigo'; }
    public function create_credit_note( array $payload, string $key = '' ): array {
        $this->create_calls[] = [ $payload, $key ];
        if ( ! empty( $this->create_results ) && $this->create_results[0] instanceof \Throwable ) {
            throw array_shift( $this->create_results );
        }
        return array_shift( $this->create_results ) ?? [];
    }
    public function get_credit_note( string $id ): array {
        $this->get_calls[] = $id;
        if ( ! empty( $this->get_results ) && $this->get_results[0] instanceof \Throwable ) {
            throw array_shift( $this->get_results );
        }
        return array_shift( $this->get_results ) ?? [];
    }
}

final class SiigoCreditNoteTest extends LTMS_Unit_Test_Case {

    protected function setUp(): void {
        parent::setUp();
        if ( ! class_exists( 'WC_Order_Refund' ) ) {
            class_alias( 'WC_Order', 'WC_Order_Refund' );
        }
        require_once dirname( __DIR__, 2 ) . '/includes/api/class-ltms-api-siigo.php';
        require_once dirname( __DIR__, 2 ) . '/includes/core/class-ltms-core-cron-manager.php';
        \LTMS_Api_Factory::register( 'siigo', SiigoCreditNoteApiFake::class );
        \LTMS_Api_Factory::reset( 'siigo' );
        Functions\stubs( [
            '__' => static fn( string $text ): string => $text,
            'get_post_meta' => static fn(): string => '',
            'sanitize_key' => static fn( string $key ): string => strtolower( $key ),
            'set_transient' => static fn(): bool => true,
            'delete_transient' => static fn(): bool => true,
        ] );
    }

    protected function tearDown(): void {
        \LTMS_Api_Factory::register( 'siigo', \LTMS_Api_Siigo::class );
        \LTMS_Api_Factory::reset( 'siigo' );
        parent::tearDown();
    }

    private function make_order( array $meta = [], array $items = [] ): \WC_Order {
        return new class( $meta, $items ) extends \WC_Order {
            public array $notes = [];
            public function __construct( private array $meta, private array $items ) {}
            public function get_id(): int { return 100; }
            public function get_items(): array { return $this->items; }
            public function get_meta( string $key, bool $single = true ): mixed { return $this->meta[ $key ] ?? ''; }
            public function update_meta_data( string $key, mixed $value ): void { $this->meta[ $key ] = $value; }
            public function delete_meta_data( string $key ): void { unset( $this->meta[ $key ] ); }
            public function add_order_note( string $note ): int { $this->notes[] = $note; return count( $this->notes ); }
            public function save(): int { return 100; }
        };
    }

    private function make_refund( float $amount, int $id = 55, array $items = [], string $date = '' ): \WC_Order_Refund {
        return new class( $amount, $id, $items, $date ) extends \WC_Order_Refund {
            public function __construct( private float $amount, private int $id, private array $items, private string $date ) {}
            public function get_id(): int { return $this->id; }
            public function get_amount(): float { return $this->amount; }
            public function get_items(): array { return $this->items; }
            public function get_reason(): string { return 'Parcial'; }
            public function get_date_created(): ?\DateTimeImmutable {
                return $this->date !== '' ? new \DateTimeImmutable( $this->date ) : null;
            }
        };
    }

    public function test_payload_uses_real_refund_items_and_invoice(): void {
        $refund_item = new class {
            public function get_quantity(): int { return -2; }
            public function get_subtotal(): float { return -50.0; }
            public function get_name(): string { return 'Producto A'; }
            public function get_product_id(): int { return 42; }
        };
        $refund = new class( $refund_item ) extends \WC_Order_Refund {
            public function __construct( private object $item ) {}
            public function get_id(): int { return 55; }
            public function get_items(): array { return [ $this->item ]; }
            public function get_amount(): float { return -50.0; }
            public function get_reason(): string { return 'Devolución parcial'; }
        };
        $order = new class extends \WC_Order {
            public function get_id(): int { return 100; }
        };

        $payload = \LTMS_Core_Cron_Manager::build_siigo_credit_note_payload( $refund, $order, 99 );
        $this->assertSame( '99', $payload['invoice']['id'] );
        $this->assertSame( 55, $payload['refund_id'] );
        $this->assertSame( 'LTMS-PROD-42', $payload['items'][0]['code'] );
        $this->assertSame( 2, $payload['items'][0]['quantity'] );
        $this->assertSame( 25.0, $payload['items'][0]['price'] );
        $this->assertStringContainsString( 'Devolución parcial', $payload['observations'] );
    }

    public function test_payload_falls_back_to_global_refund_amount(): void {
        $refund = new class extends \WC_Order_Refund {
            public function get_id(): int { return 56; }
            public function get_items(): array { return []; }
            public function get_amount(): float { return -75.0; }
            public function get_reason(): string { return ''; }
        };
        $order = new class extends \WC_Order {
            public function get_id(): int { return 100; }
        };
        $payload = \LTMS_Core_Cron_Manager::build_siigo_credit_note_payload( $refund, $order, 99 );
        $this->assertSame( 75.0, $payload['items'][0]['price'] );
        $this->assertSame( 'REFUND-ORDER', $payload['items'][0]['code'] );
    }

    public function test_idempotency_key_scopes_refund_and_invoice(): void {
        $method = new \ReflectionMethod( \LTMS_Api_Siigo::class, 'resolve_credit_note_idempotency_key' );
        $method->setAccessible( true );
        $key = $method->invoke( null, [ 'invoice' => [ 'id' => 99 ], 'refund_id' => 55 ] );
        $this->assertSame( 'ltms_credit_note_refund_55_inv_99', $key );
    }

    public function test_refund_hook_is_registered(): void {
        $source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/core/class-ltms-core-cron-manager.php' );
        $this->assertStringContainsString( "woocommerce_order_refunded", $source );
        $this->assertStringContainsString( 'handle_siigo_refund', $source );
    }

    public function test_idempotency_key_preserves_uuid_invoice_id(): void {
        $method = new \ReflectionMethod( \LTMS_Api_Siigo::class, 'resolve_credit_note_idempotency_key' );
        $method->setAccessible( true );
        $key = $method->invoke( null, [ 'invoice' => [ 'id' => 'inv-9af0-uuid' ], 'refund_id' => 55 ] );
        $this->assertSame( 'ltms_credit_note_refund_55_inv_inv-9af0-uuid', $key );
    }

    public function test_payload_preserves_original_sku_taxes_and_refund_date(): void {
        $product = new class { public function get_sku(): string { return 'SKU-42'; } };
        $original = new class( $product ) {
            public function __construct( private object $product ) {}
            public function get_id(): int { return 501; }
            public function get_product_id(): int { return 42; }
            public function get_total(): float { return 100.0; }
            public function get_total_tax(): float { return 19.0; }
            public function get_product(): object { return $this->product; }
        };
        $refund_item = new class {
            public function get_id(): int { return 901; }
            public function get_meta( string $key ): int { return '_refunded_item_id' === $key ? 501 : 0; }
            public function get_quantity(): int { return -1; }
            public function get_total(): float { return -50.0; }
            public function get_total_tax(): float { return -9.5; }
            public function get_name(): string { return 'Producto A'; }
            public function get_product_id(): int { return 42; }
        };
        $order = $this->make_order( [], [ $original ] );
        $refund = $this->make_refund( -59.5, 55, [ $refund_item ], '2026-01-15 10:00:00' );
        $payload = \LTMS_Core_Cron_Manager::build_siigo_credit_note_payload( $refund, $order, 'inv-uuid', '2026-01-15' );
        $this->assertSame( 'inv-uuid', $payload['invoice']['id'] );
        $this->assertSame( '2026-01-15', $payload['date'] );
        $this->assertSame( 'SKU-42', $payload['items'][0]['code'] );
        $this->assertSame( [ [ 'id' => 29 ] ], $payload['items'][0]['taxes'] );
    }

    public function test_payload_rejects_tax_that_does_not_match_original_line(): void {
        $original = new class {
            public function get_id(): int { return 501; }
            public function get_product_id(): int { return 42; }
            public function get_total(): float { return 100.0; }
            public function get_total_tax(): float { return 19.0; }
            public function get_product(): object { return new class { public function get_sku(): string { return 'SKU-42'; } }; }
        };
        $refund_item = new class {
            public function get_meta( string $key ): int { return 501; }
            public function get_quantity(): int { return -1; }
            public function get_total(): float { return -50.0; }
            public function get_total_tax(): float { return -2.0; }
            public function get_name(): string { return 'Producto A'; }
            public function get_product_id(): int { return 42; }
        };
        $this->expectException( \RuntimeException::class );
        $this->expectExceptionCode( 422 );
        \LTMS_Core_Cron_Manager::build_siigo_credit_note_payload( $this->make_refund( -52.0, 55, [ $refund_item ] ), $this->make_order( [], [ $original ] ), 'inv-uuid' );
    }

    public function test_worker_retries_missing_invoice_then_persists_uuid_folio_and_date(): void {
        $order = $this->make_order();
        $refund = $this->make_refund( -50.0, 55, [], '2026-01-15 10:00:00' );
        Functions\when( 'wc_get_order' )->alias( static fn( int $id ) => 100 === $id ? $order : $refund );
        $client = \LTMS_Api_Factory::get( 'siigo' );
        $args = [ 'order_id' => 100, 'refund_id' => 55, 'refund_date' => '2026-01-15' ];
        try {
            \LTMS_Core_Cron_Manager::handle_siigo_credit_note( $args );
            $this->fail( 'La factura ausente debe activar retry sin llamar a Siigo.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 409, $e->getCode() );
        }
        $this->assertCount( 0, $client->create_calls );
        $order->update_meta_data( '_ltms_siigo_invoice_id', 'inv-9af0-uuid' );
        $client->create_results[] = [ 'id' => 'cn-uuid-1', 'prefix' => 'NC-', 'number' => 55 ];
        \LTMS_Core_Cron_Manager::handle_siigo_credit_note( $args );
        $this->assertCount( 1, $client->create_calls );
        $this->assertSame( 'inv-9af0-uuid', $client->create_calls[0][0]['invoice']['id'] );
        $this->assertSame( '2026-01-15', $client->create_calls[0][0]['date'] );
        $this->assertSame( 'cn-uuid-1', $order->get_meta( '_ltms_siigo_credit_note_55' ) );
        $this->assertSame( 'NC-55', $order->get_meta( '_ltms_siigo_credit_note_number_55' ) );
        $this->assertSame( '', $order->get_meta( '_ltms_siigo_credit_note_failed_55' ) );
    }

    public function test_existing_siigo_note_reconciles_without_second_post(): void {
        $order = $this->make_order( [ '_ltms_siigo_credit_note_55' => 'cn-uuid-1' ] );
        $refund = $this->make_refund( -50.0 );
        Functions\when( 'wc_get_order' )->alias( static fn( int $id ) => 100 === $id ? $order : $refund );
        $client = \LTMS_Api_Factory::get( 'siigo' );
        $client->get_results[] = [ 'id' => 'cn-uuid-1', 'prefix' => 'NC-', 'number' => 55 ];
        \LTMS_Core_Cron_Manager::handle_siigo_credit_note( [ 'order_id' => 100, 'refund_id' => 55, 'refund_date' => '2026-01-15' ] );
        $this->assertCount( 0, $client->create_calls );
        $this->assertSame( [ 'cn-uuid-1' ], $client->get_calls );
        $this->assertSame( 'NC-55', $order->get_meta( '_ltms_siigo_credit_note_number_55' ) );
    }

    public function test_enqueue_credit_note_dedupes_by_refund_and_preserves_date(): void {
        $refund = $this->make_refund( -50.0, 55, [], '2026-01-15 10:00:00' );
        Functions\when( 'wc_get_order' )->alias( static fn( int $id ) => $refund );
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public int $insert_id = 0;
            public array $inserts = [];
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function get_var( mixed $query = null ): mixed {
                if ( str_contains( (string) $query, 'GET_LOCK' ) ) { return 1; }
                return empty( $this->inserts ) ? null : 77;
            }
            public function insert( string $table, array $data, mixed $formats = null ): int {
                $this->inserts[] = [ $table, $data ];
                $this->insert_id = 77;
                return 1;
            }
            public function query( string $query ): int { return 1; }
        };
        $first = \LTMS_Core_Cron_Manager::enqueue_credit_note( 'siigo', 100, 55 );
        $second = \LTMS_Core_Cron_Manager::enqueue_credit_note( 'siigo', 100, 55 );
        $this->assertSame( 77, $first );
        $this->assertSame( 77, $second );
        $this->assertCount( 1, $GLOBALS['wpdb']->inserts );
        $data = $GLOBALS['wpdb']->inserts[0][1];
        $this->assertSame( 'ltms_sync_siigo_credit_note', $data['hook'] );
        $this->assertSame( 5, $data['max_attempts'] );
        $args = json_decode( $data['args'], true );
        $this->assertSame( 55, $args['refund_id'] );
        $this->assertSame( '2026-01-15', $args['refund_date'] );
    }

    public function test_credit_note_queue_success_clears_previous_error(): void {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $options = 'wp_options';
            public string $last_error = '';
            public int $rows_affected = 1;
            public array $updates = [];
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function query( string $query ): int { return 1; }
            public function get_results( mixed $query = null, string $output = 'OBJECT' ): array {
                return [ [ 'id' => 7, 'hook' => 'ltms_sync_siigo_credit_note', 'args' => '{"order_id":100,"refund_id":55}', 'attempts' => 1, 'max_attempts' => 5 ] ];
            }
            public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int {
                $this->updates[] = $data;
                return 1;
            }
        };
        \LTMS_Core_Cron_Manager::process_job_queue();
        $this->assertCount( 1, $GLOBALS['wpdb']->updates );
        $this->assertSame( 'completed', $GLOBALS['wpdb']->updates[0]['status'] );
        $this->assertNull( $GLOBALS['wpdb']->updates[0]['error_message'] );
    }

    public function test_credit_note_queue_failure_returns_pending_with_backoff(): void {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $options = 'wp_options';
            public string $last_error = '';
            public int $rows_affected = 1;
            public array $updates = [];
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function query( string $query ): int { return 1; }
            public function get_results( mixed $query = null, string $output = 'OBJECT' ): array {
                return [ [
                    'id' => 7,
                    'hook' => 'ltms_sync_siigo_credit_note',
                    'args' => '{"order_id":100,"refund_id":55}',
                    'attempts' => 0,
                    'max_attempts' => 5,
                ] ];
            }
            public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int {
                $this->updates[] = $data;
                return 1;
            }
        };
        Functions\when( 'do_action' )->alias( static function ( string $hook ): void {
            if ( 'ltms_sync_siigo_credit_note' === $hook ) {
                throw new \RuntimeException( 'timeout simulado', 500 );
            }
        } );
        \LTMS_Core_Cron_Manager::process_job_queue();
        $this->assertCount( 1, $GLOBALS['wpdb']->updates );
        $retry = $GLOBALS['wpdb']->updates[0];
        $this->assertSame( 'pending', $retry['status'] );
        $this->assertSame( 'timeout simulado', $retry['error_message'] );
        $this->assertArrayHasKey( 'scheduled_at', $retry );
    }
}
