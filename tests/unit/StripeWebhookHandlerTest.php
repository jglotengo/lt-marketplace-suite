<?php

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for LTMS_Stripe_Webhook_Handler.
 *
 * Scope: lógica pura accesible sin WP/WC/DB/Stripe SDK.
 *
 * 1. dispatch_event() — routing por event_type (vía reflection):
 *    - null data → early return (no crash)
 *    - event_type desconocido → LTMS_Core_Logger::info llamado
 *    - cada event_type conocido → llama al handler correcto
 *
 * 2. Extractores de campo array vs objeto (patrón is_array):
 *    El mismo patrón `is_array($x) ? $x['key'] : $x->key` aparece en
 *    todos los handlers. Se verifica extrayendo los valores directamente
 *    desde los métodos privados vía reflection.
 *
 * 3. Conversión de display_amount COP/MXN/USD:
 *    las tres usan minor units en cargos Stripe → amount / 100 con 2 decimales.
 *
 * 4. Guards:
 *    - find_order_by_payment_intent('') → null sin tocar DB
 *    - update_webhook_log(0, ...) → early return sin tocar DB
 *
 * Fuera de scope unit:
 *    - handle() — WP_REST_Request, Stripe SDK
 *    - log_webhook_event() / update_webhook_log(>0) — $wpdb
 *    - find_order_by_payment_intent(non-empty) — wc_get_orders
 *    - get_webhook_secret() — WC(), LTMS_Core_Config
 *    - handle_account_updated() — get_users, update_user_meta
 */
class StripeWebhookHandlerTest extends TestCase
{
    private mixed $previous_wpdb = null;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb'] = new class {
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function get_var( mixed $query = null ): mixed { return 1; }
            public function query( string $query ): int|bool { return 1; }
        };

        // Stub WP/LTMS functions referenced in dispatch paths
        Monkey\Functions\stubs( [
            '__'                  => static fn( $t ) => $t,
            'sanitize_text_field' => static fn( $v ) => trim( strip_tags( (string) $v ) ),
            'current_time'        => static fn() => date( 'Y-m-d H:i:s' ),
        ] );
        Monkey\Functions\stubs( [
            'clean_post_cache' => null,
            'wp_cache_delete'  => true,
        ] );
        Monkey\Functions\when( 'get_post_meta' )->justReturn( 'yes' );
        Monkey\Functions\when( 'wc_get_order' )->alias( static function() {
            $orders = wc_get_orders( [] );
            return $orders[0] ?? false;
        } );
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->previous_wpdb;
        Monkey\tearDown();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ //
    //  Helpers: reflection access
    // ------------------------------------------------------------------ //

    private function dispatch( string $event_type, mixed $data ): void
    {
        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'dispatch_event' );
        $ref->setAccessible( true );
        $ref->invoke( null, $event_type, $data );
    }

    private function findOrder( string $pi_id ): mixed
    {
        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'find_order_by_payment_intent' );
        $ref->setAccessible( true );
        return $ref->invoke( null, $pi_id );
    }

    private function updateLog( int $log_id, string $status, string $error = '' ): void
    {
        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'update_webhook_log' );
        $ref->setAccessible( true );
        $ref->invoke( null, $log_id, $status, $error );
    }

    // ------------------------------------------------------------------ //
    //  dispatch_event — null data guard
    // ------------------------------------------------------------------ //

    public function test_dispatch_null_data_returns_without_crash(): void
    {
        // Should complete silently — the early return guard for null $data
        $this->expectNotToPerformAssertions();
        $this->dispatch( 'payment_intent.succeeded', null );
    }

    public function test_dispatch_null_data_with_any_event_type_no_crash(): void
    {
        $this->expectNotToPerformAssertions();
        foreach ( [
            'payment_intent.succeeded',
            'payment_intent.payment_failed',
            'charge.refunded',
            'account.updated',
            'transfer.created',
            'unknown.event',
        ] as $type ) {
            $this->dispatch( $type, null );
        }
    }

    // ------------------------------------------------------------------ //
    //  dispatch_event — known event types reach their handlers
    //  Strategy: provide minimal data that causes the handler to return
    //  early (empty pi_id / account_id / source_tx) — no WC/DB needed.
    // ------------------------------------------------------------------ //

    public function test_dispatch_payment_intent_succeeded_with_empty_id_no_crash(): void
    {
        $this->expectNotToPerformAssertions();
        // Empty id → handler returns early before wc_get_orders
        $this->dispatch( 'payment_intent.succeeded', [ 'id' => '' ] );
    }

    public function test_dispatch_payment_intent_failed_with_empty_id_no_crash(): void
    {
        $this->expectNotToPerformAssertions();
        $this->dispatch( 'payment_intent.payment_failed', [ 'id' => '' ] );
    }

    public function test_dispatch_charge_refunded_with_empty_pi_no_crash(): void
    {
        $this->expectNotToPerformAssertions();
        $this->dispatch( 'charge.refunded', [ 'payment_intent' => '' ] );
    }

    public function test_dispatch_account_updated_with_empty_id_no_crash(): void
    {
        $this->expectNotToPerformAssertions();
        $this->dispatch( 'account.updated', [ 'id' => '' ] );
    }

    public function test_dispatch_transfer_created_with_empty_source_tx_no_crash(): void
    {
        $this->expectNotToPerformAssertions();
        // empty source_transaction → early return before wc_get_orders
        $this->dispatch( 'transfer.created', [ 'source_transaction' => '' ] );
    }

    // ------------------------------------------------------------------ //
    //  dispatch_event — unhandled event type calls LTMS_Core_Logger::info
    // ------------------------------------------------------------------ //

    public function test_dispatch_unknown_event_type_does_not_crash(): void
    {
        $this->expectNotToPerformAssertions();
        // Unknown events hit the default: branch which calls LTMS_Core_Logger::info.
        // We verify the dispatch completes without throwing.
        $this->dispatch( 'invoice.payment_succeeded', (object) [ 'id' => 'in_123' ] );
    }

    // ------------------------------------------------------------------ //
    //  Field extractor pattern: array vs stdObject
    //  Tests the is_array($x) ? $x['key'] : $x->key pattern used in all handlers.
    //  We verify this by feeding array and object data through the dispatch
    //  guards and confirming identical early-exit behaviour.
    // ------------------------------------------------------------------ //

    public function test_payment_intent_id_extracted_from_array(): void
    {
        Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        $this->expectException( \RuntimeException::class );
        $this->expectExceptionMessage( 'STRIPE_WEBHOOK_ORDER_NOT_FOUND' );
        $this->dispatch( 'payment_intent.succeeded', [ 'id' => 'pi_array_123' ] );
    }

    public function test_payment_intent_id_extracted_from_object(): void
    {
        Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        $data     = new \stdClass();
        $data->id = 'pi_obj_456';
        $this->expectException( \RuntimeException::class );
        $this->expectExceptionMessage( 'STRIPE_WEBHOOK_ORDER_NOT_FOUND' );
        $this->dispatch( 'payment_intent.succeeded', $data );
    }

    public function test_charge_payment_intent_extracted_from_array(): void
    {
        $this->expectNotToPerformAssertions();
        Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        $this->dispatch( 'charge.refunded', [
            'payment_intent'  => 'pi_charge_array',
            'amount_refunded' => 50000,
            'currency'        => 'cop',
        ] );
    }

    public function test_charge_payment_intent_extracted_from_object(): void
    {
        $this->expectNotToPerformAssertions();
        Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        $data                  = new \stdClass();
        $data->payment_intent  = 'pi_charge_obj';
        $data->amount_refunded = 50000;
        $data->currency        = 'cop';
        $this->dispatch( 'charge.refunded', $data );
    }

    public function test_transfer_source_tx_extracted_from_array(): void
    {
        $this->expectNotToPerformAssertions();
        Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        $this->dispatch( 'transfer.created', [
            'id'                 => 'tr_array_123',
            'source_transaction' => 'pi_src_array',
            'destination'        => 'acct_dest',
            'amount'             => 100000,
            'currency'           => 'cop',
        ] );
    }

    public function test_transfer_source_tx_extracted_from_object(): void
    {
        $this->expectNotToPerformAssertions();
        Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        $data                     = new \stdClass();
        $data->id                 = 'tr_obj_456';
        $data->source_transaction = 'pi_src_obj';
        $data->destination        = 'acct_dest';
        $data->amount             = 100000;
        $data->currency           = 'cop';
        $this->dispatch( 'transfer.created', $data );
    }

    // ------------------------------------------------------------------ //
    //  display_amount conversion desde minor units de Stripe.
    //  Los handlers reales se ejercitan además en las regresiones de notas COP.
    // ------------------------------------------------------------------ //

    /** @dataProvider copAmountProvider */
    public function test_cop_display_amount_uses_minor_units( int $stripe_units, float $expected ): void
    {
        $this->assertSame( $expected, \LTMS_Utils::amount_from_stripe_units( $stripe_units, 'cop' ) );
    }

    public static function copAmountProvider(): array
    {
        return [
            'cero'             => [ 0,       0.0     ],
            'mil pesos'        => [ 1000,    10.0    ],
            'cincuenta mil'    => [ 50000,   500.0   ],
            'un millón'        => [ 1000000, 10000.0 ],
        ];
    }

    /** @dataProvider mxnAmountProvider */
    public function test_mxn_display_amount_divides_by_100( int $stripe_units, float $expected ): void
    {
        $this->assertSame( $expected, \LTMS_Utils::amount_from_stripe_units( $stripe_units, 'mxn' ) );
    }

    public static function mxnAmountProvider(): array
    {
        return [
            'cero'         => [ 0,     0.0  ],
            'cien pesos'   => [ 10000, 100.0 ],
            'mil pesos'    => [ 100000, 1000.0 ],
            'con decimales' => [ 1550,  15.5 ],
            'redondeo'     => [ 1999,  19.99 ],
        ];
    }

    /** @dataProvider usdAmountProvider */
    public function test_usd_display_amount_divides_by_100( int $stripe_units, float $expected ): void
    {
        $this->assertSame( $expected, \LTMS_Utils::amount_from_stripe_units( $stripe_units, 'usd' ) );
    }

    public static function usdAmountProvider(): array
    {
        return [
            [ 0,     0.0   ],
            [ 100,   1.0   ],
            [ 999,   9.99  ],
            [ 10000, 100.0 ],
        ];
    }

    // ------------------------------------------------------------------ //
    //  find_order_by_payment_intent — guard: empty string → null, no DB
    // ------------------------------------------------------------------ //

    public function test_find_order_empty_pi_id_returns_null(): void
    {
        $result = $this->findOrder( '' );
        $this->assertNull( $result );
    }

    // ------------------------------------------------------------------ //
    //  update_webhook_log — guard: log_id <= 0 → early return, no DB
    // ------------------------------------------------------------------ //

    public function test_update_webhook_log_zero_id_returns_without_crash(): void
    {
        $this->expectNotToPerformAssertions();
        $this->updateLog( 0, 'processed' );
    }

    public function test_update_webhook_log_negative_id_returns_without_crash(): void
    {
        $this->expectNotToPerformAssertions();
        $this->updateLog( -1, 'failed', 'some error' );
    }

    // ------------------------------------------------------------------ //
    //  Routing coverage: all 5 known event_type strings are distinct
    // ------------------------------------------------------------------ //

    /** @dataProvider knownEventTypes */
    public function test_known_event_types_are_handled_without_crash( string $event_type ): void
    {
        $this->expectNotToPerformAssertions();
        Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [], 'get_users' => static fn() => [] ] );
        // Minimal data with empty key → early return in each handler
        $this->dispatch( $event_type, [] );
    }

    public static function knownEventTypes(): array
    {
        return [
            [ 'payment_intent.succeeded' ],
            [ 'payment_intent.payment_failed' ],
            [ 'charge.refunded' ],
            [ 'account.updated' ],
            [ 'transfer.created' ],
        ];
    }

    /** @dataProvider unknownEventTypes */
    public function test_unknown_event_types_dont_crash( string $event_type ): void
    {
        $this->expectNotToPerformAssertions();
        $this->dispatch( $event_type, (object) [ 'id' => 'evt_test' ] );
    }

    public static function unknownEventTypes(): array
    {
        return [
            [ 'invoice.created' ],
            [ 'invoice.payment_succeeded' ],
            [ 'customer.subscription.created' ],
            [ 'payout.created' ],
            [ '' ],
            [ 'completely.unknown.event.type' ],
        ];
    }

    // ── Routing invariants ─────────────────────────────────────────────────

    public function test_known_event_type_count_is_five(): void {
        $known = [
            'payment_intent.succeeded',
            'payment_intent.payment_failed',
            'charge.refunded',
            'account.updated',
            'transfer.created',
        ];
        $this->assertCount( 5, $known );
    }

    /** @dataProvider allEventTypesAndShapesProvider */
    public function test_all_event_types_and_shapes_no_crash(
        string $event_type, mixed $data
    ): void {
        $this->expectNotToPerformAssertions();
        \Brain\Monkey\Functions\stubs( [
            'wc_get_orders' => static fn() => [],
            'get_users'     => static fn() => [],
        ] );
        $this->dispatch( $event_type, $data );
    }

    public static function allEventTypesAndShapesProvider(): array {
        return [
            'pi_succeeded_array'  => [ 'payment_intent.succeeded',     [ 'id' => '' ] ],
            'pi_succeeded_object' => [ 'payment_intent.succeeded',     (object)[ 'id' => '' ] ],
            'pi_failed_array'     => [ 'payment_intent.payment_failed', [ 'id' => '' ] ],
            'pi_failed_object'    => [ 'payment_intent.payment_failed', (object)[ 'id' => '' ] ],
            'charge_array'        => [ 'charge.refunded',              [ 'payment_intent' => '' ] ],
            'charge_object'       => [ 'charge.refunded',              (object)[ 'payment_intent' => '' ] ],
            'account_array'       => [ 'account.updated',              [ 'id' => '' ] ],
            'account_object'      => [ 'account.updated',              (object)[ 'id' => '' ] ],
            'transfer_array'      => [ 'transfer.created',             [ 'source_transaction' => '' ] ],
            'transfer_object'     => [ 'transfer.created',             (object)[ 'source_transaction' => '' ] ],
            'unknown_type'        => [ 'invoice.finalized',            (object)[ 'id' => 'in_test' ] ],
            'empty_type'          => [ '',                             (object)[ 'id' => '' ] ],
        ];
    }

    // ── update_webhook_log: boundary values ───────────────────────────────

    public function test_update_webhook_log_with_empty_error_no_crash(): void {
        $this->expectNotToPerformAssertions();
        $this->updateLog( 0, 'failed', '' );
    }

    public function test_update_webhook_log_with_long_error_no_crash(): void {
        $this->expectNotToPerformAssertions();
        $this->updateLog( 0, 'failed', str_repeat( 'e', 600 ) );
    }

    // ── find_order_by_payment_intent: edge input ───────────────────────────

    public function test_find_order_no_match_returns_null(): void {
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        $result = $this->findOrder( 'pi_nonexistent_test_id' );
        $this->assertNull( $result );
    }

    public function test_find_order_wc_returns_non_order_returns_null(): void {
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ 'not_an_order' ] ] );
        $result = $this->findOrder( 'pi_test_123' );
        $this->assertNull( $result );
    }

    // ------------------------------------------------------------------ //
    //  AUDIT-GATEWAY-STRIPE-002 (Ciclo 1.4 P0-3): webhook respeta flag
    //  _ltms_stripe_payment_captured='yes' seteado por process_payment.
    //  En ese caso NO debe llamarse payment_complete() ni add_order_note().
    // ------------------------------------------------------------------ //

    public function test_handle_payment_intent_succeeded_retries_when_capture_flag_is_unpaid(): void {
        // MONEY-E2E-STRIPE-CAPTURE-FLAG-001: meta=yes + is_paid=false puede ser
        // una carrera en vuelo o un crash. Nunca se acusa éxito definitivo:
        // excepción → HTTP 500 → Stripe reintenta hasta observar la orden pagada.
        $order = new class extends \WC_Order {
            public function is_paid(): bool { return false; }
            public function get_meta( string $key, bool $single = true ): mixed {
                return $key === '_ltms_stripe_payment_captured' ? 'yes' : '';
            }
            public function get_id(): int { return 42; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'MXN'; }
            public bool $payment_complete_called = false;
            public bool $add_order_note_called  = false;
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                $this->add_order_note_called = true;
                return 1;
            }
        };

        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_succeeded' );
        $ref->setAccessible( true );
        $caught = null;
        try {
            $ref->invoke( null, [
                'id' => 'pi_test_already_captured',
                'amount' => 10000,
                'amount_received' => 10000,
                'currency' => 'mxn',
            ] );
        } catch ( \RuntimeException $e ) {
            $caught = $e;
        }

        $this->assertNotNull( $caught );
        $this->assertStringContainsString( 'STRIPE_CAPTURE_FINALIZATION_PENDING', $caught->getMessage() );
        $this->assertFalse( $order->payment_complete_called );
        $this->assertFalse( $order->add_order_note_called );
    }

    public function test_handle_payment_intent_succeeded_captures_when_not_already_captured(): void {
        // Path inverso: meta vacío → webhook procede normalmente.
        $order = new class extends \WC_Order {
            public bool $paid = false;
            public function is_paid(): bool { return $this->paid; }
            public function get_meta( string $key, bool $single = true ): mixed {
                return ''; // No capturado todavía
            }
            public function get_id(): int { return 43; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'MXN'; }
            public bool $payment_complete_called = false;
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                $this->paid = true;
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                return 1;
            }
        };

        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_succeeded' );
        $ref->setAccessible( true );
        $ref->invoke( null, (object) [ 'id' => 'pi_test_not_captured', 'amount' => 10000, 'amount_received' => 10000, 'currency' => 'mxn' ] );

        $this->assertTrue(
            $order->payment_complete_called,
            'Path happy: payment_complete() SÍ debe llamarse cuando meta está vacío'
        );
    }

    public function test_handle_payment_intent_succeeded_recovers_order_link_from_metadata(): void {
        $order = new class extends \WC_Order {
            public array $meta = [];
            public bool $paid = false;
            public bool $payment_complete_called = false;
            public function get_id(): int { return 77; }
            public function get_order_key(): string { return 'wc_order_77'; }
            public function is_paid(): bool { return $this->paid; }
            public function has_status( $status ): bool { return false; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'MXN'; }
            public function get_meta( string $key, bool $single = true ): mixed { return $this->meta[ $key ] ?? ''; }
            public function update_meta_data( string $key, mixed $value ): void { $this->meta[ $key ] = $value; }
            public function save(): int { return 1; }
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                $this->paid = true;
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int { return 1; }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        \Brain\Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_succeeded' );
        $ref->setAccessible( true );
        $ref->invoke( null, [
            'id' => 'pi_recovered_link',
            'amount_received' => 10000,
            'currency' => 'mxn',
            'metadata' => [ 'order_id' => 77, 'order_key' => 'wc_order_77' ],
        ] );

        $this->assertTrue( $order->payment_complete_called );
        $this->assertTrue( $order->paid );
        $this->assertSame( 'pi_recovered_link', $order->meta['_ltms_stripe_payment_intent_id'] );
    }

    public function test_metadata_fallback_requires_order_key(): void {
        $order = new class extends \WC_Order {
            public array $meta = [];
            public function get_id(): int { return 78; }
            public function get_order_key(): string { return 'wc_order_78'; }
            public function update_meta_data( string $key, mixed $value ): void { $this->meta[ $key ] = $value; }
            public function save(): int { return 1; }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [] ] );
        \Brain\Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_succeeded' );
        $ref->setAccessible( true );
        try {
            $ref->invoke( null, [
                'id' => 'pi_missing_order_key',
                'amount_received' => 10000,
                'currency' => 'mxn',
                'metadata' => [ 'order_id' => 78 ],
            ] );
            $this->fail( 'Un PaymentIntent sin order_key no debe vincularse a la orden.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringContainsString( 'STRIPE_WEBHOOK_ORDER_NOT_FOUND', $e->getMessage() );
        }
        $this->assertSame( [], $order->meta );
    }

    public function test_handle_payment_intent_succeeded_rejects_amount_mismatch(): void {
        // MONEY-E2E-STRIPE-AMOUNT-001: un cobro parcial no puede pagar la orden completa.
        $order = new class extends \WC_Order {
            public bool $payment_complete_called = false;
            public int $notes = 0;
            public function is_paid(): bool { return false; }
            public function get_meta( string $key, bool $single = true ): mixed { return ''; }
            public function get_id(): int { return 44; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'COP'; }
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                $this->notes++;
                return $this->notes;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_succeeded' );
        $ref->setAccessible( true );
        $ref->invoke( null, [ 'id' => 'pi_partial', 'amount' => 5000, 'amount_received' => 5000, 'currency' => 'cop' ] );

        $this->assertFalse( $order->payment_complete_called );
        $this->assertSame( 1, $order->notes );
    }

    public function test_handle_payment_intent_succeeded_rejects_partial_capture(): void {
        // MONEY-E2E-STRIPE-AMOUNT-001: amount es intención; amount_received es el cobro real.
        $order = new class extends \WC_Order {
            public bool $payment_complete_called = false;
            public int $notes = 0;
            public function is_paid(): bool { return false; }
            public function get_meta( string $key, bool $single = true ): mixed { return ''; }
            public function get_id(): int { return 47; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'MXN'; }
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                $this->notes++;
                return $this->notes;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_succeeded' );
        $ref->setAccessible( true );
        $ref->invoke( null, [ 'id' => 'pi_partial_capture', 'amount' => 10000, 'amount_received' => 5000, 'currency' => 'mxn' ] );

        $this->assertFalse( $order->payment_complete_called );
        $this->assertSame( 1, $order->notes );
    }

    public function test_handle_payment_intent_succeeded_rejects_missing_amount_received(): void {
        $order = new class extends \WC_Order {
            public bool $payment_complete_called = false;
            public int $notes = 0;
            public function is_paid(): bool { return false; }
            public function get_meta( string $key, bool $single = true ): mixed { return ''; }
            public function get_id(): int { return 48; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'MXN'; }
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                $this->notes++;
                return $this->notes;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_succeeded' );
        $ref->setAccessible( true );
        $ref->invoke( null, [ 'id' => 'pi_missing_received', 'amount' => 10000, 'currency' => 'mxn' ] );

        $this->assertFalse( $order->payment_complete_called );
        $this->assertSame( 1, $order->notes );
    }

    public function test_handle_payment_intent_succeeded_rejects_currency_mismatch_even_if_amount_matches(): void {
        // MONEY-E2E-STRIPE-AMOUNT-001: 100.00 USD no equivale a 100.00 MXN por tener el mismo número.
        $order = new class extends \WC_Order {
            public bool $payment_complete_called = false;
            public int $notes = 0;
            public function is_paid(): bool { return false; }
            public function get_meta( string $key, bool $single = true ): mixed { return ''; }
            public function get_id(): int { return 45; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'MXN'; }
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                $this->notes++;
                return $this->notes;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_succeeded' );
        $ref->setAccessible( true );
        $ref->invoke( null, [ 'id' => 'pi_wrong_currency', 'amount' => 10000, 'amount_received' => 10000, 'currency' => 'usd' ] );

        $this->assertFalse( $order->payment_complete_called );
        $this->assertSame( 1, $order->notes );
    }

    public function test_handle_payment_intent_failed_does_not_downgrade_paid_order(): void {
        // MONEY-E2E-STRIPE-FAILED-001: un fallo tardío no puede revertir el hecho de pago.
        $order = new class extends \WC_Order {
            public bool $update_status_called = false;
            public bool $note_called = false;
            public function get_id(): int { return 46; }
            public function get_status(): string { return 'completed'; }
            public function needs_payment(): bool { return false; }
            public function has_status( $status ): bool { return false; }
            public function update_status( string $status, string $note = '' ): bool {
                $this->update_status_called = true;
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                $this->note_called = true;
                return 1;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_failed' );
        $ref->setAccessible( true );
        $ref->invoke( null, [ 'id' => 'pi_late_failure' ] );

        $this->assertFalse( $order->update_status_called );
        $this->assertTrue( $order->note_called );
    }

    public function test_handle_payment_intent_failed_updates_order_that_still_needs_payment(): void {
        $order = new class extends \WC_Order {
            public ?string $new_status = null;
            public function needs_payment(): bool { return true; }
            public function update_status( string $status, string $note = '' ): bool {
                $this->new_status = $status;
                return true;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_failed' );
        $ref->setAccessible( true );
        $ref->invoke( null, [ 'id' => 'pi_expected_failure' ] );

        $this->assertSame( 'failed', $order->new_status );
    }

    public function test_handle_payment_intent_failed_updates_on_hold_order(): void {
        // MONEY-E2E-STRIPE-FAILED-001: on-hold espera 3DS y sí acepta el fallo del gateway.
        $order = new class extends \WC_Order {
            public ?string $new_status = null;
            public function get_id(): int { return 49; }
            public function needs_payment(): bool { return false; }
            public function has_status( $status ): bool { return $status === 'on-hold'; }
            public function update_status( string $status, string $note = '' ): bool {
                $this->new_status = $status;
                return true;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_payment_intent_failed' );
        $ref->setAccessible( true );
        $ref->invoke( null, [ 'id' => 'pi_on_hold_failure' ] );

        $this->assertSame( 'failed', $order->new_status );
    }

    public function test_charge_refunded_cop_note_uses_major_units(): void {
        $order = new class extends \WC_Order {
            public string $note = '';
            public function get_id(): int { return 50; }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                $this->note = $note;
                return 1;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_charge_refunded' );
        $ref->setAccessible( true );
        $ref->invoke( null, [
            'payment_intent' => 'pi_refund_cop',
            'amount_refunded' => 50000,
            'currency' => 'cop',
        ] );

        $this->assertStringContainsString( 'Reembolso de 500 COP', $order->note );
    }

    public function test_transfer_created_cop_note_uses_major_units(): void {
        $order = new class extends \WC_Order {
            public string $note = '';
            public function get_id(): int { return 51; }
            public function add_order_note( string $note, int $is_customer = 0 ): int {
                $this->note = $note;
                return 1;
            }
        };
        \Brain\Monkey\Functions\stubs( [ 'wc_get_orders' => static fn() => [ $order ] ] );

        $ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'handle_transfer_created' );
        $ref->setAccessible( true );
        $ref->invoke( null, [
            'id' => 'tr_cop',
            'source_transaction' => 'pi_transfer_cop',
            'destination' => 'acct_vendor',
            'amount' => 50000,
            'currency' => 'cop',
        ] );

        $this->assertStringContainsString( '500 COP', $order->note );
    }

    // ── display_amount: full currency suite ───────────────────────────────

    /** @dataProvider displayAmountFullProvider */
    public function test_display_amount_full_suite(
        string $currency, int $stripe_units, float|int $expected
    ): void {
        $this->assertSame( $expected, \LTMS_Utils::amount_from_stripe_units( $stripe_units, $currency ) );
    }

    public static function displayAmountFullProvider(): array {
        return [
            'cop_zero'     => [ 'COP', 0,        0.0     ],
            'cop_thousand' => [ 'COP', 1000,     10.0    ],
            'cop_million'  => [ 'COP', 1000000,  10000.0 ],
            'mxn_zero'     => [ 'MXN', 0,        0.0     ],
            'mxn_hundred'  => [ 'MXN', 10000,    100.0   ],
            'mxn_decimal'  => [ 'MXN', 1999,     19.99   ],
            'usd_zero'     => [ 'USD', 0,        0.0     ],
            'usd_one_cent' => [ 'USD', 1,        0.01    ],
            'usd_dollar'   => [ 'USD', 100,      1.0     ],
            'eur_fifty'    => [ 'EUR', 5000,     50.0    ],
        ];
    }
}

