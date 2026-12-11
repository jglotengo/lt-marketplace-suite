<?php
/**
 * ALEGRA-REFUND-2026-12-10 — ajuste de comisión, no de producto completo.
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class AlegraCreditNoteApiFake extends \LTMS_Abstract_API_Client {
    public array $create_results = [];
    public array $get_results = [];
    public array $create_calls = [];
    public array $get_calls = [];
    public function health_check(): array { return [ 'status' => 'ok', 'message' => 'fake' ]; }
    public function get_provider_slug(): string { return 'alegra'; }
    public function create_credit_note( array $payload, string $key = '' ): array {
        $this->create_calls[] = [ $payload, $key ];
        if ( ! empty( $this->create_results ) && $this->create_results[0] instanceof \Throwable ) {
            throw array_shift( $this->create_results );
        }
        return array_shift( $this->create_results ) ?? [];
    }
    public function get_credit_note( int $id ): array {
        $this->get_calls[] = $id;
        if ( ! empty( $this->get_results ) && $this->get_results[0] instanceof \Throwable ) {
            throw array_shift( $this->get_results );
        }
        return array_shift( $this->get_results ) ?? [];
    }
}

final class AlegraCreditNoteTest extends LTMS_Unit_Test_Case {

    protected function setUp(): void {
        parent::setUp();
        require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-alegra-sync.php';
        Functions\stubs( [
            '__' => static fn( string $text ): string => $text,
            'wp_cache_delete' => static fn(): bool => true,
            'get_option' => static fn( string $key, mixed $default = false ): mixed => 'ltms_alegra_commission_item_id' === $key ? 123 : $default,
            'update_option' => static fn(): bool => true,
            'wc_price' => static fn( float $amount, array $args = [] ): string => (string) $amount,
            'get_user_meta' => static fn(): string => '',
            'get_userdata' => static fn() => null,
        ] );
        if ( ! class_exists( 'WC_Order_Refund' ) ) {
            class_alias( 'WC_Order', 'WC_Order_Refund' );
        }
        \LTMS_Api_Factory::register( 'alegra', AlegraCreditNoteApiFake::class );
        \LTMS_Api_Factory::reset( 'alegra' );
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function get_var( mixed $query = null ): mixed { return null; }
            public function get_results( mixed $query = null ): array { return []; }
        };
    }

    protected function tearDown(): void {
        \LTMS_Api_Factory::register( 'alegra', \LTMS_Api_Alegra::class );
        \LTMS_Api_Factory::reset( 'alegra' );
        parent::tearDown();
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

    private function make_order( array $meta, float $total, array $items = [] ): \WC_Order {
        return new class( $meta, $total, $items ) extends \WC_Order {
            public array $notes = [];
            public function __construct( private array $meta, private float $total, private array $items ) {}
            public function get_id(): int { return 100; }
            public function get_order_number(): string { return '100'; }
            public function get_total(): float { return $this->total; }
            public function get_items(): array { return $this->items; }
            public function get_meta( string $key, bool $single = true ): mixed { return $this->meta[ $key ] ?? ''; }
            public function update_meta_data( string $key, mixed $value ): void { $this->meta[ $key ] = $value; }
            public function delete_meta_data( string $key ): void { unset( $this->meta[ $key ] ); }
            public function add_order_note( string $note ): int { $this->notes[] = $note; return count( $this->notes ); }
            public function save(): int { return 100; }
        };
    }

    public function test_refund_items_use_commission_ratio_not_product_amount(): void {
        $order = $this->make_order( [ '_ltms_platform_fee' => 20.0 ], 100.0 );
        $refund = $this->make_refund( -50.0 );
        $sync = new \LTMS_Alegra_Sync();
        $method = new \ReflectionMethod( \LTMS_Alegra_Sync::class, 'prepare_refund_items' );
        $method->setAccessible( true );
        $items = $method->invoke( $sync, $refund, $order );

        $this->assertCount( 1, $items );
        $this->assertSame( 10.0, $items[0]['price'] );
        $this->assertSame( 1, $items[0]['quantity'] );
        $this->assertStringContainsString( 'comisión marketplace', $items[0]['name'] );
    }

    public function test_refund_items_fall_back_to_original_commission_row(): void {
        $order = $this->make_order( [], 100.0 );
        $refund = $this->make_refund( -25.0 );
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function get_var( mixed $query = null ): mixed { return '20.00'; }
        };
        $sync = new \LTMS_Alegra_Sync();
        $method = new \ReflectionMethod( \LTMS_Alegra_Sync::class, 'prepare_refund_items' );
        $method->setAccessible( true );
        $items = $method->invoke( $sync, $refund, $order );
        $this->assertSame( 5.0, $items[0]['price'] );
    }

    public function test_multi_vendor_refund_does_not_create_wrong_note(): void {
        $order = $this->make_order( [
            '_ltms_platform_fee' => 20.0,
            '_ltms_vendor_split_breakdown' => [ 7 => [], 8 => [] ],
        ], 100.0 );
        $refund = $this->make_refund( -50.0 );
        Functions\when( 'wc_get_order' )->alias(
            static fn( int $id ) => 100 === $id ? $order : $refund
        );
        $sync = new \LTMS_Alegra_Sync();
        $sync->on_order_refunded( 100, 55 );
        $this->assertSame( '', $order->get_meta( '_ltms_alegra_credit_note_55' ) );
    }

    public function test_itemized_refund_uses_net_base_instead_of_tax_inclusive_ratio(): void {
        $original_item = new class {
            public function get_total(): float { return 100.0; }
        };
        $refund_item = new class {
            public function get_total(): float { return -50.0; }
        };
        $order = $this->make_order( [ '_ltms_platform_fee' => 20.0 ], 119.0, [ $original_item ] );
        $refund = $this->make_refund( -54.75, 55, [ $refund_item ] );
        $sync = new \LTMS_Alegra_Sync();
        $method = new \ReflectionMethod( \LTMS_Alegra_Sync::class, 'prepare_refund_items' );
        $method->setAccessible( true );
        $items = $method->invoke( $sync, $refund, $order );
        $this->assertSame( 10.0, $items[0]['price'] );
        $this->assertSame( [ [ 'id' => 4 ] ], $items[0]['tax'], 'La nota conserva el IVA de la línea de comisión original.' );
    }

    public function test_tax_only_itemized_refund_does_not_reduce_commission(): void {
        $original_item = new class { public function get_total(): float { return 100.0; } };
        $refund_item = new class { public function get_total(): float { return 0.0; } };
        $order = $this->make_order( [ '_ltms_platform_fee' => 20.0 ], 119.0, [ $original_item ] );
        $refund = $this->make_refund( -5.0, 55, [ $refund_item ] );
        $sync = new \LTMS_Alegra_Sync();
        $method = new \ReflectionMethod( \LTMS_Alegra_Sync::class, 'prepare_refund_items' );
        $method->setAccessible( true );
        $this->assertSame( [], $method->invoke( $sync, $refund, $order ) );
    }

    public function test_worker_retries_missing_invoice_then_uses_refund_date_and_stable_key(): void {
        $order = $this->make_order( [ '_ltms_platform_fee' => 20.0 ], 100.0 );
        $refund = $this->make_refund( -50.0, 55, [], '2026-02-03 08:30:00' );
        Functions\when( 'wc_get_order' )->alias(
            static fn( int $id ) => 100 === $id ? $order : $refund
        );
        $client = \LTMS_Api_Factory::get( 'alegra' );
        $sync = new \LTMS_Alegra_Sync();
        $args = [ 'order_id' => 100, 'refund_id' => 55, 'refund_date' => '2026-02-03' ];
        try {
            $sync->process_credit_note_job( $args );
            $this->fail( 'La factura ausente debe impedir el POST y activar retry.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 409, $e->getCode() );
        }
        $this->assertCount( 0, $client->create_calls );
        $this->assertSame( 1, $order->get_meta( '_ltms_alegra_credit_note_failed_55' ) );

        $order->update_meta_data( '_ltms_alegra_invoice_id', 99 );
        $client->create_results[] = [ 'id' => 501, 'numberTemplate' => [ 'fullNumber' => 'NC-501' ] ];
        $sync->process_credit_note_job( $args );
        $this->assertCount( 1, $client->create_calls );
        $this->assertSame( '2026-02-03', $client->create_calls[0][0]['date'] );
        $this->assertSame( 'ltms_credit_note_refund_55_inv_99', $client->create_calls[0][1] );
        $this->assertSame( '501', $order->get_meta( '_ltms_alegra_credit_note_55' ) );
        $this->assertSame( 'NC-501', $order->get_meta( '_ltms_alegra_credit_note_number_55' ) );
        $this->assertSame( '', $order->get_meta( '_ltms_alegra_credit_note_failed_55' ) );
    }

    public function test_existing_note_reconciles_with_get_without_posting_again(): void {
        $order = $this->make_order( [ '_ltms_alegra_credit_note_55' => '501' ], 100.0 );
        $refund = $this->make_refund( -50.0 );
        Functions\when( 'wc_get_order' )->alias(
            static fn( int $id ) => 100 === $id ? $order : $refund
        );
        $client = \LTMS_Api_Factory::get( 'alegra' );
        $client->get_results[] = [ 'id' => 501, 'numberTemplate' => [ 'fullNumber' => 'NC-501' ] ];
        ( new \LTMS_Alegra_Sync() )->process_credit_note_job( [ 'order_id' => 100, 'refund_id' => 55, 'refund_date' => '2026-02-03' ] );
        $this->assertCount( 0, $client->create_calls );
        $this->assertSame( [ 501 ], $client->get_calls );
        $this->assertSame( 'NC-501', $order->get_meta( '_ltms_alegra_credit_note_number_55' ) );
    }
}
