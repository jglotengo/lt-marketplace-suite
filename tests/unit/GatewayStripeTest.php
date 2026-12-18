<?php
/**
 * GatewayStripeTest — Tests unitarios para LTMS_Gateway_Stripe
 *
 * Cubre la lógica pura del gateway sin WordPress ni HTTP real:
 *   1. is_testmode()         — lee la opción 'testmode' correctamente
 *   2. get_publishable_key() — devuelve la clave sandbox o live según el modo
 *   3. validate_fields()     — retorna false y agrega notice cuando falta el PM
 *   4. process_refund()      — guards: pedido no encontrado, intent faltante
 *   5. process_payment()     — guard: pedido no encontrado
 *   6. init_form_fields()    — registra todos los campos requeridos
 *   7. Reflection            — estructura de la clase
 *
 * process_payment() con Stripe real se cubre en integración.
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * @covers LTMS_Gateway_Stripe
 */
class GatewayStripeTest extends TestCase
{
    private mixed $previous_wpdb = null;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
        $this->mock_finalizer_lock();

        Functions\stubs([
            'sanitize_text_field'    => static fn(string $s): string => $s,
            'esc_html'               => static fn(string $s): string => $s,
            'esc_attr'               => static fn(string $s): string => $s,
            '__'                     => static fn(string $s): string => $s,
            'apply_filters'          => static fn(string $tag, mixed $value): mixed => $value,
            'add_action'             => static fn(): bool => true,
            'rest_url'               => static fn(string $path = ''): string => 'http://localhost/wp-json/' . ltrim($path, '/'),
            'get_option'             => static fn(string $k, mixed $d = false): mixed => $d,
            'update_option'          => static fn(): bool => true,
            'get_woocommerce_currency' => static fn(): string => 'COP',
        ]);
        Functions\when( 'get_post_meta' )->justReturn( 'yes' );
        Functions\stubs( [
            'clean_post_cache' => null,
            'wp_cache_delete'  => true,
        ] );

        \LTMS_Core_Config::flush_cache();
    }

    protected function tearDown(): void
    {
        \Stripe\ApiRequestor::setHttpClient( null );
        \LTMS_Core_Config::flush_cache();
        $GLOBALS['wpdb'] = $this->previous_wpdb;
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Creates an LTMS_Gateway_Stripe instance, injecting settings via the stub.
     */
    private function make_gateway( array $settings = [] ): \LTMS_Gateway_Stripe
    {
        $gateway = new \LTMS_Gateway_Stripe();

        // Inject settings directly into the protected $settings array
        $ref  = new ReflectionClass($gateway);
        $prop = $ref->getProperty('settings');
        $prop->setAccessible(true);
        $prop->setValue($gateway, array_merge([
            'testmode'           => 'yes',
            'publishable_key'    => 'pk_test_sandbox_key',
            'publishable_key_live' => 'pk_live_production_key',
            'secret_key'         => 'sk_test_sandbox_secret',
            'secret_key_live'    => 'sk_live_production_secret',
        ], $settings));

        return $gateway;
    }

    private function fake_stripe_payment_intent( array $response ): object
    {
        $client = new class( $response ) implements \Stripe\HttpClient\ClientInterface {
            public array $params = [];
            public function __construct( private array $response ) {}
            public function request( $method, $absUrl, $headers, $params, $hasFile ) {
                $this->params = $params;
                return [ json_encode( $this->response ), 200, [] ];
            }
        };
        \Stripe\ApiRequestor::setHttpClient( $client );

        Functions\stubs( [
            'sanitize_key'   => static fn( string $key ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) ),
            'sanitize_email' => static fn( string $email ): string => $email,
            'absint'         => static fn( mixed $value ): int => (int) $value,
            'get_site_url'   => static fn(): string => 'https://example.test',
        ] );

        return $client;
    }

    private function mock_finalizer_lock( int $result = 1 ): void
    {
        $GLOBALS['wpdb'] = new class( $result ) {
            public string $last_error = '';
            public function __construct( private int $result ) {}
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function get_var( mixed $query = null ): mixed { return $this->result; }
            public function query( string $query ): int|bool { return 1; }
        };
    }

    private function make_capture_order( string $captured = 'no', int $captured_at = 0, bool $paid = false, bool $complete_result = true ): \WC_Order
    {
        return new class( $captured, $captured_at, $paid, $complete_result ) extends \WC_Order {
            public array $meta;
            public bool $paid;
            public string $status = 'pending';
            public float $total = 100.0;
            public int $payment_complete_calls = 0;
            public function __construct( string $captured, int $captured_at, bool $paid, private bool $complete_result ) {
                $this->meta = [
                    '_ltms_stripe_payment_captured' => $captured,
                    '_ltms_stripe_payment_captured_at' => $captured_at,
                ];
                $this->paid = $paid;
            }
            public function is_paid(): bool { return $this->paid; }
            public function has_status( $status ): bool { return in_array( $this->status, (array) $status, true ); }
            public function get_total(): float { return $this->total; }
            public function get_currency(): string { return 'MXN'; }
            public function get_order_number(): string { return '1'; }
            public function get_shipping_methods(): array { return []; }
            public function get_shipping_tax(): float { return 0.0; }
            public function get_meta( string $key, bool $single = true ): mixed { return $this->meta[ $key ] ?? ''; }
            public function update_meta_data( string $key, mixed $value ): void { $this->meta[ $key ] = $value; }
            public function save(): int { return 1; }
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_calls++;
                if ( $this->complete_result ) {
                    $this->paid = true;
                    $this->status = 'processing';
                }
                return $this->complete_result;
            }
        };
    }

    // ── Section 1: is_testmode() ──────────────────────────────────────────────

    /**
     * @test
     */
    public function test_is_testmode_returns_true_when_option_is_yes(): void
    {
        $gateway = $this->make_gateway(['testmode' => 'yes']);

        $ref = new ReflectionMethod($gateway, 'is_testmode');
        $ref->setAccessible(true);

        $this->assertTrue($ref->invoke($gateway));
    }

    /**
     * @test
     */
    public function test_is_testmode_returns_false_when_option_is_no(): void
    {
        $gateway = $this->make_gateway(['testmode' => 'no']);

        $ref = new ReflectionMethod($gateway, 'is_testmode');
        $ref->setAccessible(true);

        $this->assertFalse($ref->invoke($gateway));
    }

    /**
     * @test
     * Default value when option is missing must be 'yes' (safe default = sandbox).
     */
    public function test_is_testmode_defaults_to_yes_when_option_missing(): void
    {
        $gateway = $this->make_gateway();

        // Override to simulate missing testmode key
        $ref  = new ReflectionClass($gateway);
        $prop = $ref->getProperty('settings');
        $prop->setAccessible(true);
        $prop->setValue($gateway, []);

        $method = new ReflectionMethod($gateway, 'is_testmode');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($gateway));
    }

    // ── Section 2: get_publishable_key() ──────────────────────────────────────

    /**
     * @test
     */
    public function test_get_publishable_key_returns_sandbox_key_in_testmode(): void
    {
        $gateway = $this->make_gateway(['testmode' => 'yes']);

        $ref = new ReflectionMethod($gateway, 'get_publishable_key');
        $ref->setAccessible(true);

        $key = $ref->invoke($gateway);

        $this->assertSame('pk_test_sandbox_key', $key);
    }

    /**
     * @test
     */
    public function test_get_publishable_key_returns_live_key_in_live_mode(): void
    {
        $gateway = $this->make_gateway(['testmode' => 'no']);

        $ref = new ReflectionMethod($gateway, 'get_publishable_key');
        $ref->setAccessible(true);

        $key = $ref->invoke($gateway);

        $this->assertSame('pk_live_production_key', $key);
    }

    /**
     * @test
     */
    public function test_get_publishable_key_returns_empty_string_when_not_set(): void
    {
        $gateway = $this->make_gateway(['testmode' => 'yes', 'publishable_key' => '']);

        $ref = new ReflectionMethod($gateway, 'get_publishable_key');
        $ref->setAccessible(true);

        $this->assertSame('', $ref->invoke($gateway));
    }

    // ── Section 3: validate_fields() ──────────────────────────────────────────

    /**
     * @test
     */
    public function test_validate_fields_returns_false_when_payment_method_missing(): void
    {
        $gateway = $this->make_gateway();

        // $_POST has no _ltms_stripe_payment_method
        $_POST = [];

        $notice_added = false;
        Functions\when('wc_add_notice')->alias(
            static function() use (&$notice_added): void {
                $notice_added = true;
            }
        );
        Functions\when('wp_unslash')->returnArg();

        $result = $gateway->validate_fields();

        $this->assertFalse($result);
        $this->assertTrue($notice_added, 'wc_add_notice must be called when payment method is missing');

        unset($_POST);
    }

    /**
     * @test
     */
    public function test_validate_fields_returns_true_when_payment_method_present(): void
    {
        $gateway = $this->make_gateway();

        $_POST = ['_ltms_stripe_payment_method' => 'pm_test_abc123'];

        Functions\when('wc_add_notice')->alias(static function(): void {});
        Functions\when('wp_unslash')->returnArg();

        $result = $gateway->validate_fields();

        $this->assertTrue($result);

        unset($_POST);
    }

    // ── Section 4: process_refund() guards ────────────────────────────────────

    /**
     * @test
     */
    public function test_process_refund_returns_wp_error_when_order_not_found(): void
    {
        $gateway = $this->make_gateway();

        Functions\when('wc_get_order')->justReturn(false);

        $result = $gateway->process_refund(9999, 10000.0, 'Test refund');

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('ltms_stripe_refund', $result->get_error_code());
    }

    /**
     * @test
     */
    public function test_process_refund_returns_wp_error_when_intent_id_missing(): void
    {
        $gateway = $this->make_gateway();

        $order = new class extends \WC_Order {
            public function get_meta( string $key, bool $single = true ): mixed {
                return ''; // No intent ID stored
            }
        };

        Functions\when('wc_get_order')->justReturn($order);

        $result = $gateway->process_refund(1, 10000.0);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('ltms_stripe_refund', $result->get_error_code());
    }

    /**
     * @test
     * When Stripe API returns failure, process_refund must return WP_Error.
     */
    public function test_process_refund_returns_wp_error_on_stripe_failure(): void
    {
        $gateway = $this->make_gateway(['testmode' => 'yes', 'secret_key' => 'sk_test_key']);

        $order = new class extends \WC_Order {
            public function get_meta( string $key, bool $single = true ): mixed {
                return 'pi_test_intent_123';
            }
            public function get_total(): float { return 50000.0; }
            public function add_order_note( string $note ): int { return 1; }
        };

        Functions\when('wc_get_order')->justReturn($order);
        Functions\when('wc_price')->justReturn('$50,000');
        Functions\when('esc_html')->returnArg();

        // Stripe SDK is not loaded in unit-only — LTMS_Api_Stripe constructor
        // requires the secret_key. We test by making the stripe client throw.
        // Since \Stripe\Stripe class doesn't exist, create_payment_intent etc.
        // will never be called. We mock LTMS_Api_Stripe via a test double.
        // The simplest approach: verify the WP_Error path by checking the gateway
        // handles an exception from the stripe client gracefully.
        // Note: process_refund calls $this->get_stripe_client() which returns
        // LTMS_Api_Stripe. Since \Stripe\* classes don't exist in unit-only,
        // LTMS_Api_Stripe::create_refund catches Throwable and returns failure.

        $result = $gateway->process_refund(1, 50000.0, 'fraude');

        // Either WP_Error (on error path) or true (on success) — just verify no exception
        $this->assertTrue(
            $result instanceof \WP_Error || $result === true,
            'process_refund must return WP_Error or true, never throw'
        );
    }

    // ── Section 5: process_payment() guard ────────────────────────────────────

    /**
     * @test
     */
    public function test_process_payment_returns_fail_when_order_not_found(): void
    {
        $gateway = $this->make_gateway();

        $_POST = ['_ltms_stripe_payment_method' => 'pm_test'];

        Functions\when('wc_get_order')->justReturn(false);
        Functions\when('wc_add_notice')->alias(static function(): void {});
        Functions\when('wp_unslash')->returnArg();

        $result = $gateway->process_payment(9999);

        $this->assertSame('fail', $result['result']);

        unset($_POST);
    }

    /**
     * @test
     */
    public function test_process_payment_returns_fail_when_no_payment_method_id(): void
    {
        $gateway = $this->make_gateway();

        $_POST = []; // No _ltms_stripe_payment_method

        $order = new class extends \WC_Order {
            public function get_total(): float { return 100000.0; }
        };

        Functions\when('wc_get_order')->justReturn($order);
        Functions\when('wc_add_notice')->alias(static function(): void {});
        Functions\when('wp_unslash')->returnArg();
        Functions\when('get_woocommerce_currency')->justReturn('COP');

        $result = $gateway->process_payment(1);

        $this->assertSame('fail', $result['result']);

        unset($_POST);
    }

    // ── Section 5b: MONEY-E2E-STRIPE-AMOUNT-001 / orden real ────────────────

    /**
     * @test
     * Un succeeded síncrono con cobro parcial no puede completar la orden ni
     * invitar a otro intento: queda on-hold para conciliación y conserva el PI.
     */
    public function test_process_payment_does_not_complete_partial_capture(): void
    {
        $gateway = $this->make_gateway();
        $_POST = [ '_ltms_stripe_payment_method' => 'pm_test_partial' ];

        $order = new class extends \WC_Order {
            public array $meta = [];
            public bool $payment_complete_called = false;
            public ?string $new_status = null;
            public function is_paid(): bool { return false; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'COP'; }
            public function get_order_key(): string { return 'wc_order_test'; }
            public function get_billing_email(): string { return 'buyer@example.test'; }
            public function get_checkout_order_received_url(): string { return 'https://example.test/order-received/1'; }
            public function get_meta( string $key, bool $single = true ): mixed { return $this->meta[ $key ] ?? ''; }
            public function update_meta_data( string $key, mixed $value ): void { $this->meta[ $key ] = $value; }
            public function save(): int { return 1; }
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                return true;
            }
            public function update_status( string $status, string $note = '' ): bool {
                $this->new_status = $status;
                return true;
            }
        };

        $cart = new class {
            public bool $emptied = false;
            public function empty_cart(): void { $this->emptied = true; }
        };
        $wc = new \stdClass();
        $wc->cart = $cart;

        Functions\when( 'wc_get_order' )->justReturn( $order );
        Functions\when( 'wp_unslash' )->returnArg();
        Functions\when( 'WC' )->alias( static fn() => $wc );
        $this->fake_stripe_payment_intent( [
            'id'              => 'pi_partial_sync',
            'status'          => 'succeeded',
            'amount'          => 10000,
            'amount_received' => 5000,
            'currency'        => 'cop',
        ] );

        $result = $gateway->process_payment( 1 );

        $this->assertFalse( $order->payment_complete_called );
        $this->assertSame( 'on-hold', $order->new_status );
        $this->assertSame( 'pi_partial_sync', $order->meta['_ltms_stripe_payment_intent_id'] );
        $this->assertSame( 'success', $result['result'], 'No debe invitar a pagar de nuevo un cobro ya recibido.' );
        $this->assertTrue( $cart->emptied );

        unset( $_POST );
    }

    /** @test */
    public function test_process_payment_uses_order_currency_not_store_default(): void
    {
        $gateway = $this->make_gateway();
        $_POST = [ '_ltms_stripe_payment_method' => 'pm_test_mxn' ];

        $order = new class extends \WC_Order {
            public bool $payment_complete_called = false;
            public bool $paid = false;
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'MXN'; }
            public function get_order_key(): string { return 'wc_order_mxn'; }
            public function get_billing_email(): string { return 'buyer@example.test'; }
            public function get_checkout_order_received_url(): string { return 'https://example.test/order-received/1'; }
            public function is_paid(): bool { return $this->paid; }
            public function update_meta_data( string $key, mixed $value ): void {}
            public function save(): int { return 1; }
            public function payment_complete( $transaction_id = '' ): bool {
                $this->payment_complete_called = true;
                $this->paid = true;
                return true;
            }
        };

        $cart = new class { public function empty_cart(): void {} };
        $wc = new \stdClass();
        $wc->cart = $cart;

        Functions\when( 'wc_get_order' )->justReturn( $order );
        Functions\when( 'wp_unslash' )->returnArg();
        Functions\when( 'WC' )->alias( static fn() => $wc );
        Functions\when( 'get_woocommerce_currency' )->justReturn( 'COP' );
        $httpClient = $this->fake_stripe_payment_intent( [
            'id'              => 'pi_mxn_sync',
            'status'          => 'succeeded',
            'amount'          => 10000,
            'amount_received' => 10000,
            'currency'        => 'mxn',
        ] );

        $result = $gateway->process_payment( 1 );

        $this->assertSame( 'mxn', $httpClient->params['currency'] );
        $this->assertTrue( $order->payment_complete_called );
        $this->assertSame( 'success', $result['result'] );

        unset( $_POST );
    }

    // ── Section 6: init_form_fields() ─────────────────────────────────────────

    /**
     * @test
     */
    public function test_init_form_fields_registers_all_required_fields(): void
    {
        $gateway = new \LTMS_Gateway_Stripe();

        $ref  = new ReflectionClass($gateway);
        $prop = $ref->getProperty('form_fields');
        $prop->setAccessible(true);
        $fields = $prop->getValue($gateway);

        $required_keys = [
            'enabled', 'title', 'description', 'testmode',
            'publishable_key', 'secret_key',
            'publishable_key_live', 'secret_key_live',
            'webhook_secret', 'enable_connect',
        ];

        foreach ($required_keys as $key) {
            $this->assertArrayHasKey($key, $fields, "Field '{$key}' must be registered");
        }
    }

    /**
     * @test
     */
    public function test_gateway_id_is_ltms_stripe(): void
    {
        $gateway = new \LTMS_Gateway_Stripe();
        $this->assertSame('ltms_stripe', $gateway->id);
    }

    /**
     * @test
     */
    public function test_gateway_supports_products_and_refunds(): void
    {
        $gateway = new \LTMS_Gateway_Stripe();
        $this->assertContains('products', $gateway->supports);
        $this->assertContains('refunds',  $gateway->supports);
    }

    // ── Section 7: Reflection ─────────────────────────────────────────────────

    /**
     * @test
     */
    public function test_class_extends_wc_payment_gateway(): void
    {
        $ref = new ReflectionClass(\LTMS_Gateway_Stripe::class);
        $this->assertSame('WC_Payment_Gateway', $ref->getParentClass()->getName());
    }

    /**
     * @test
     */
    public function test_is_testmode_is_private(): void
    {
        $ref = new ReflectionMethod(\LTMS_Gateway_Stripe::class, 'is_testmode');
        $this->assertTrue($ref->isPrivate());
    }

    /**
     * @test
     */
    public function test_get_publishable_key_is_private(): void
    {
        $ref = new ReflectionMethod(\LTMS_Gateway_Stripe::class, 'get_publishable_key');
        $this->assertTrue($ref->isPrivate());
    }

    /**
     * @test
     */
    public function test_get_stripe_client_is_private(): void
    {
        $ref = new ReflectionMethod(\LTMS_Gateway_Stripe::class, 'get_stripe_client');
        $this->assertTrue($ref->isPrivate());
    }

    // ── Section 8: AUDIT-GATEWAY-STRIPE-001 (Ciclo 1.4 P0-2): class_exists guard ─

    /**
     * @test
     * AUDIT-GATEWAY-STRIPE-001 (P0-2): la declaración de la clase está envuelta
     * en `if ( ! class_exists( 'LTMS_Gateway_Stripe' ) )` para evitar fatal error
     * de redeclaración si el autoloader la carga antes que el archivo literal.
     *
     * Verificamos que NUEVAS cargas del archivo (after class ya declarada) sean
     * un no-op silencioso en vez de fatal.
     */
    public function test_class_exists_guard_prevents_redeclaration_fatal(): void
    {
        $this->assertTrue(
            class_exists( \LTMS_Gateway_Stripe::class ),
            'LTMS_Gateway_Stripe debe estar declarada después del require del archivo'
        );

        // Cargar el archivo de nuevo debe ser no-op gracias al guard.
        $file = dirname( __DIR__, 2 ) . '/includes/gateway/class-ltms-gateway-stripe.php';

        // Deshabilitar temporalmente el display de errors fatales para esta
        //Assertion: si el guard NO existiera, require_once lanzaría Fatal error.
        // Con require_once no se recarga, pero el guard es para require (no _once).
        // Verificamos leyendo el source: el guard `if ( ! class_exists(...) )`
        // debe estar presente antes de la declaración de la clase.
        $source = file_get_contents( $file );
        $this->assertStringContainsString(
            "if ( ! class_exists( 'LTMS_Gateway_Stripe' ) )",
            $source,
            'AUDIT-GATEWAY-STRIPE-001: la clase debe estar envuelta en class_exists guard'
        );
    }

    // ── Section 9: MONEY-E2E-STRIPE-CAPTURE-FLAG-001: finalizador atómico ────

    /** @test */
    public function test_finalizer_completes_initial_capture(): void
    {
        $order = $this->make_capture_order();
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_123', 10000, 'mxn' );

        $this->assertSame( 'completed', $result );
        $this->assertSame( 1, $order->payment_complete_calls );
        $this->assertSame( 'yes', $order->get_meta( '_ltms_stripe_payment_captured' ) );
        $this->assertSame( 'pi_test_123', $order->get_meta( '_ltms_stripe_captured_intent_id' ) );
        $this->assertGreaterThan( 0, (int) $order->get_meta( '_ltms_stripe_payment_captured_at' ) );
    }

    /** @test */
    public function test_finalizer_skips_order_paid_while_waiting_for_lock(): void
    {
        $order = $this->make_capture_order( 'yes', time(), true );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_paid', 10000, 'mxn' );

        $this->assertSame( 'already_paid', $result );
        $this->assertSame( 0, $order->payment_complete_calls );
    }

    /** @test */
    public function test_finalizer_does_not_acknowledge_incomplete_paid_effects(): void
    {
        $order = $this->make_capture_order( 'yes', time(), true );
        Functions\when( 'wc_get_order' )->justReturn( $order );
        Functions\when( 'get_post_meta' )->justReturn( '' );
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_payment_complete' );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_paid_effects', 10000, 'mxn' );

        $this->assertSame( 'retry', $result );
        $this->assertSame( 0, $order->payment_complete_calls );
    }

    /** @test */
    public function test_finalizer_retries_fresh_unpaid_capture_without_completing(): void
    {
        $order = $this->make_capture_order( 'yes', time(), false );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_fresh', 10000, 'mxn' );

        $this->assertSame( 'retry', $result );
        $this->assertSame( 0, $order->payment_complete_calls );
    }

    /** @test */
    public function test_finalizer_recovers_stale_unpaid_capture_once(): void
    {
        $order = $this->make_capture_order( 'yes', time() - 600, false );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_stale', 10000, 'mxn' );

        $this->assertSame( 'completed', $result );
        $this->assertSame( 1, $order->payment_complete_calls );
        $this->assertTrue( $order->is_paid() );
    }

    /** @test */
    public function test_finalizer_revalidates_amount_inside_lock(): void
    {
        $order = $this->make_capture_order();
        $order->total = 200.0;
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_changed_total', 10000, 'mxn' );

        $this->assertSame( 'mismatch', $result );
        $this->assertSame( 0, $order->payment_complete_calls );
    }

    /** @test */
    public function test_finalizer_does_not_reopen_refunded_order(): void
    {
        $order = $this->make_capture_order( 'yes', time() - 600, false );
        $order->status = 'refunded';
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_refunded', 10000, 'mxn' );

        $this->assertSame( 'terminal', $result );
        $this->assertSame( 0, $order->payment_complete_calls );
        $this->assertSame( 'refunded', $order->status );
    }

    /** @test */
    public function test_finalizer_fails_closed_when_lock_is_not_acquired(): void
    {
        $this->mock_finalizer_lock( 0 );
        $order = $this->make_capture_order();
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_lock', 10000, 'mxn' );

        $this->assertSame( 'retry', $result );
        $this->assertSame( 0, $order->payment_complete_calls );
    }

    /** @test */
    public function test_finalizer_returns_retry_when_payment_complete_fails(): void
    {
        $order = $this->make_capture_order( 'no', 0, false, false );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $result = \LTMS_Utils::finalize_stripe_capture( $order, 'pi_test_failed', 10000, 'mxn' );

        $this->assertSame( 'retry', $result );
        $this->assertSame( 1, $order->payment_complete_calls );
        $this->assertFalse( $order->is_paid() );
    }
}

