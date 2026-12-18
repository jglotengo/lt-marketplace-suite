<?php
/**
 * OpenpayWebhookDocsAlignmentTest — alineación del webhook Openpay con la doc
 * oficial (docs.openpay.co / documents.openpay.co).
 *
 * Cubre:
 *   1. Handshake `type=verification` (200 + persistencia del código) sin firma,
 *      tal como lo documenta Openpay (el payload no trae transaction).
 *   2. `verification_code` ausente → 400, sin persistir nada.
 *   3. Eventos de transacción sin firma siguen rechazados con 401 (fail-closed).
 *   4. Alias documentado `charge.refunded` despacha igual que `refund.succeeded`.
 *   5. El código persistido expira a las 24 h y se muestra a manage_woocommerce.
 *   6. HTTP Basic (mecanismo soportado por Openpay CO) aceptado sin HMAC;
 *      credenciales inválidas/ausentes → 401 cuando está configurado.
 *
 * Runtime real: instancia WP_REST_Request/Response (stubs mínimos en
 * tests/stubs/wp-rest-api-stubs.php) y ejecuta LTMS_Openpay_Webhook_Handler::handle().
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;

require_once __DIR__ . '/../stubs/wp-rest-api-stubs.php';

/**
 * @covers LTMS_Openpay_Webhook_Handler
 */
class OpenpayWebhookDocsAlignmentTest extends LTMS_Unit_Test_Case {

	private const HANDLER_PATH = __DIR__ . '/../../includes/api/webhooks/class-ltms-openpay-webhook-handler.php';

	protected function setUp(): void {
		parent::setUp();

		require_once self::HANDLER_PATH;

		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );

		// Aislar credenciales entre tests: las claves/secretos se cachean en
		// LTMS_Core_Config y podrían filtrarse de un test a otro.
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', '' );
		\LTMS_Core_Config::set( 'ltms_openpay_private_key', '' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', '' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', '' );
		\LTMS_Core_Config::set( 'ltms_openpay_webhook_basic_user', '' );
		\LTMS_Core_Config::set( 'ltms_openpay_webhook_basic_password', '' );
	}

	private function make_request( string $json, string $signature = '', array $headers = [] ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/openpay' );
		$request->set_body( $json );
		if ( '' !== $signature ) {
			$request->set_header( 'x-openpay-signature', $signature );
		}
		foreach ( $headers as $name => $value ) {
			$request->set_header( (string) $name, (string) $value );
		}
		return $request;
	}

	// ── 1. Verificación documentada ──────────────────────────────────────────

	public function test_verification_event_is_acknowledged_and_persisted_without_signature(): void {
		$captured = null;
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value, $autoload = null ) use ( &$captured ): bool {
				$captured = [ $key, $value, $autoload ];
				return true;
			}
		);

		$payload  = wp_json_encode(
			[
				'type'              => 'verification',
				'verification_code' => 'abc123def456',
			]
		);
		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'ok' => true ], $response->get_data() );

		$this->assertIsArray( $captured );
		$this->assertSame( 'ltms_openpay_webhook_verification', $captured[0] );
		$this->assertSame( 'abc123def456', $captured[1]['code'] );
		$this->assertArrayHasKey( 'received_at', $captured[1] );
		$this->assertSame( false, $captured[2] );
	}

	public function test_verification_event_without_code_is_rejected(): void {
		$captured = null;
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value, $autoload = null ) use ( &$captured ): bool {
				$captured = [ $key, $value ];
				return true;
			}
		);

		$payload  = wp_json_encode( [ 'type' => 'verification' ] );
		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNull( $captured, 'Sin verification_code no debe persistirse nada.' );
	}

	// ── 2. Fail-closed sigue intacto para transacciones ──────────────────────

	public function test_empty_validation_ping_is_acknowledged_without_side_effects(): void {
		$captured = null;
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value, $autoload = null ) use ( &$captured ): bool {
				$captured = [ $key, $value ];
				return true;
			}
		);

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( '{}' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'ok' => true ], $response->get_data() );
		$this->assertNull( $captured, 'El ping de validación no debe persistir nada.' );
	}

	public function test_non_empty_unknown_event_without_signature_is_rejected(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( '{"foo":"bar"}' ) );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_unsigned_transaction_event_is_still_rejected(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$payload  = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_test',
					'order_id' => '123',
				],
			]
		);
		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload ) );

		$this->assertSame( 401, $response->get_status() );
	}

	// ── 3. Evento documentado charge.refunded ────────────────────────────────

	public function test_charge_refunded_event_dispatches_refund_logic(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.0 );
		// E2E-BUYER-REFUND-RECORD: crea refund WC → acumulado 100 → refunded.
		$order->shouldReceive( 'get_total_refunded' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'get_meta' )->once()->with( '_ltms_openpay_refund_events' )->andReturn( [] );
		$order->shouldReceive( 'update_meta_data' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'update_status' )
			->once()
			->with( 'refunded', Mockery::type( 'string' ) )
			->andReturn( true );

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wc_create_refund' )->justReturn( new \stdClass() );
		Functions\when( 'is_wp_error' )->alias( static fn( $x ) => $x instanceof \WP_Error );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.refunded',
				'transaction' => [
					'id'       => 'tr_refund_1',
					'order_id' => '123',
					'amount'   => 100,
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'received' => true ], $response->get_data() );
	}

	public function test_refund_partial_creates_wc_refund_without_status_change(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'get_total_refunded' )->once()->andReturn( 50.0 );
		$order->shouldReceive( 'get_meta' )->once()->andReturn( [] );
		$order->shouldReceive( 'update_meta_data' )->once();
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldReceive( 'update_status' )->never();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::type( 'string' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wc_create_refund' )->justReturn( new \stdClass() );
		Functions\when( 'is_wp_error' )->alias( static fn( $x ) => $x instanceof \WP_Error );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.refunded',
				'transaction' => [
					'id'       => 'tr_refund_partial',
					'order_id' => '123',
					'amount'   => 50,
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_refund_duplicate_event_does_not_recreate_wc_refund(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'get_meta' )->once()->andReturn( [ 'tr_refund_dup' ] );
		$order->shouldReceive( 'get_total_refunded' )->once()->andReturn( 0.0 );
		$order->shouldReceive( 'update_status' )->never();
		$order->shouldReceive( 'add_order_note' )->never();

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wc_create_refund' )->justReturn( new \stdClass() );
		Functions\when( 'is_wp_error' )->alias( static fn( $x ) => $x instanceof \WP_Error );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.refunded',
				'transaction' => [
					'id'       => 'tr_refund_dup',
					'order_id' => '123',
					'amount'   => 100,
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_refund_wc_create_failure_returns_500_and_allows_retry(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'get_meta' )->once()->andReturn( [] );
		$order->shouldReceive( 'get_total_refunded' )->never();
		$order->shouldReceive( 'update_status' )->never();
		$order->shouldReceive( 'update_meta_data' )->never();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::type( 'string' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wc_create_refund' )->justReturn( new \WP_Error( 'ltms_test', 'boom' ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $x ) => $x instanceof \WP_Error );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.refunded',
				'transaction' => [
					'id'       => 'tr_refund_fail',
					'order_id' => '123',
					'amount'   => 100,
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 500, $response->get_status() );
	}

	public function test_duplicate_full_refund_reconciles_status_without_recreating_refund(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'get_meta' )->once()->andReturn( [ 'tr_refund_dup_full' ] );
		$order->shouldReceive( 'get_total_refunded' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'has_status' )->once()->with( 'refunded' )->andReturn( false );
		$order->shouldReceive( 'update_status' )->once()->with( 'refunded', Mockery::type( 'string' ) )->andReturn( true );

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\expect( 'wc_create_refund' )->never();
		Functions\when( 'is_wp_error' )->alias( static fn( $x ) => $x instanceof \WP_Error );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.refunded',
				'transaction' => [
					'id'       => 'tr_refund_dup_full',
					'order_id' => '123',
					'amount'   => 100,
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	// ── 3a-bis. E2E-BUYER: amount-guard en charge.succeeded y failed-guard ──

	public function test_charge_succeeded_matching_amount_completes_order(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( true );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'tr_amount_ok' )->andReturn( true );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::type( 'string' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_amount_ok',
					'order_id' => '123',
					'amount'   => 100,
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_charge_succeeded_rounded_cop_amount_completes_order(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( true );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.50 );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'tr_amount_rounded' )->andReturn( true );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::type( 'string' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_amount_rounded',
					'order_id' => '123',
					'amount'   => 101,
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_charge_succeeded_amount_mismatch_does_not_complete_order(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( true );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::type( 'string' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_amount_bad',
					'order_id' => '123',
					'amount'   => 50,
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_charge_succeeded_amount_missing_is_fail_safe(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( true );
		$order->shouldReceive( 'get_total' )->once()->andReturn( 100.0 );
		$order->shouldReceive( 'payment_complete' )->never();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::type( 'string' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_amount_none',
					'order_id' => '123',
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_transaction_expired_cancels_pending_order(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( true );
		$order->shouldReceive( 'update_status' )->once()->with( 'cancelled', Mockery::type( 'string' ) )->andReturn( true );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload   = wp_json_encode(
			[
				'type'        => 'transaction.expired',
				'transaction' => [
					'id'       => 'tr_expired_pending',
					'order_id' => '123',
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_transaction_expired_does_not_cancel_paid_order(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( false );
		$order->shouldReceive( 'update_status' )->never();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::type( 'string' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload   = wp_json_encode(
			[
				'type'        => 'transaction.expired',
				'transaction' => [
					'id'       => 'tr_expired_paid',
					'order_id' => '123',
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_charge_failed_ignores_order_already_paid(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( false );
		$order->shouldReceive( 'get_status' )->once()->andReturn( 'completed' );
		$order->shouldReceive( 'update_status' )->never();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::type( 'string' ) );

		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.failed',
				'transaction' => [
					'id'       => 'tr_failed_late',
					'order_id' => '123',
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
	}

	// ── 3b. HTTP Basic (mecanismo documentado por Openpay) ───────────────────

	public function test_basic_auth_event_is_accepted_without_hmac(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( false );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_basic_auth',
					'order_id' => '123',
				],
			]
		);
		$auth    = 'Basic ' . base64_encode( 'ltms_wh:super-secret' );

		$response = \LTMS_Openpay_Webhook_Handler::handle(
			$this->make_request( $payload, '', [ 'authorization' => $auth ] )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'received' => true ], $response->get_data() );
	}

	public function test_basic_auth_invalid_credentials_are_rejected(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$payload = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_basic_bad',
					'order_id' => '123',
				],
			]
		);
		$auth    = 'Basic ' . base64_encode( 'ltms_wh:wrong' );

		$response = \LTMS_Openpay_Webhook_Handler::handle(
			$this->make_request( $payload, '', [ 'authorization' => $auth ] )
		);

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_basic_auth_missing_header_is_rejected_when_configured(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$payload = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_basic_missing',
					'order_id' => '123',
				],
			]
		);

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload ) );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_hmac_fallback_still_works_when_basic_is_configured(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_private_key', 'sk_test_abc' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( false );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload   = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [
					'id'       => 'tr_hmac_fallback',
					'order_id' => '123',
				],
			]
		);
		$signature = 'sha256=' . hash_hmac( 'sha256', $payload, 'sk_test_abc' );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, $signature ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'received' => true ], $response->get_data() );
	}

	public function test_verification_event_still_needs_no_basic_auth(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );
		Functions\when( 'update_option' )->justReturn( true );

		$payload  = wp_json_encode(
			[
				'type'              => 'verification',
				'verification_code' => 'basic-order-check',
			]
		);
		$response = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'ok' => true ], $response->get_data() );
	}

	// ── 3c. Bypass del error de Basic de WP core (Application Passwords) ─────

	public function test_core_basic_auth_error_is_bypassed_for_openpay_webhook_routes(): void {
		$error = new \WP_Error( 'incorrect_password', 'Invalid credentials' );

		$_SERVER['REQUEST_URI'] = '/wp-json/ltms/v1/webhooks/openpay';
		$this->assertTrue( \LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( $error ) );

		$_SERVER['REQUEST_URI'] = '/wp-json/ltms/v1/webhook/openpay';
		$this->assertTrue( \LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( $error ) );

		// Otras rutas REST: el error de core pasa sin cambios.
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders';
		$this->assertSame( $error, \LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( $error ) );

		unset( $_SERVER['REQUEST_URI'] );
	}

	public function test_core_basic_auth_error_is_bypassed_via_rest_route_query_param(): void {
		$error = new \WP_Error( 'incorrect_password', 'Invalid credentials' );

		// En producción PHP ya decodifica la query; $_GET trae el valor decoded.
		$_GET['rest_route'] = '/ltms/v1/webhooks/openpay';
		$this->assertTrue( \LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( $error ) );

		// Sin error de core, el filtro no interviene.
		$_SERVER['REQUEST_URI'] = '/wp-json/ltms/v1/webhooks/openpay';
		$this->assertTrue( \LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( true ) );

		unset( $_GET['rest_route'], $_SERVER['REQUEST_URI'] );
	}

	public function test_bypass_does_not_fire_for_query_string_injection(): void {
		$error = new \WP_Error( 'incorrect_password', 'Invalid credentials' );

		// Substring del webhook dentro de la query de OTRA ruta: sin bypass.
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders/123?_wpnonce=x&x=/ltms/v1/webhooks/openpay';
		$this->assertSame( $error, \LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( $error ) );

		// La ruta propia con query string sigue siendo bypassable.
		$_SERVER['REQUEST_URI'] = '/wp-json/ltms/v1/webhooks/openpay?_wpnonce=bad';
		$this->assertTrue( \LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( $error ) );

		unset( $_SERVER['REQUEST_URI'] );
	}

	public function test_bypass_only_clears_application_password_errors(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/ltms/v1/webhooks/openpay';

		// Error ajeno a Basic (nonce de cookie inválido): el bypass NO interviene.
		$nonce_error = new \WP_Error( 'rest_cookie_invalid_nonce', 'Cookie nonce is invalid' );
		$this->assertSame( $nonce_error, \LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( $nonce_error ) );

		// Códigos de Application Passwords (Basic de un no-usuario WP): se limpian.
		foreach ( [ 'invalid_username', 'incorrect_password', 'application_passwords_disabled', 'application_passwords_disabled_for_user' ] as $code ) {
			$this->assertTrue(
				\LTMS_Openpay_Webhook_Handler::bypass_core_basic_auth_for_webhook( new \WP_Error( $code, 'x' ) ),
				"Código $code debe pasar el bypass"
			);
		}

		unset( $_SERVER['REQUEST_URI'] );
	}

	public function test_scalar_transaction_is_rejected_with_400_not_500(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$payload = wp_json_encode( [ 'type' => 'payout.created', 'transaction' => 'abc' ] );
		$auth    = 'Basic ' . base64_encode( 'ltms_wh:super-secret' );

		$response = \LTMS_Openpay_Webhook_Handler::handle(
			$this->make_request( $payload, '', [ 'authorization' => $auth ] )
		);

		$this->assertSame( 400, $response->get_status() );
	}

	// ── 3d. Idempotencia: el lock se libera si el procesamiento falla ────────

	/**
	 * Transients en memoria para poder observar el ciclo lock → release.
	 *
	 * @param array<string,mixed> $store Almacén compartido (por referencia).
	 * @return array{0:\Closure,1:\Closure,2:\Closure} [get, set, delete]
	 */
	private function make_transient_store( array &$store ): array {
		// OJO: closures con use (&$store) — las arrow fn (fn() =>) capturan por
		// VALOR (snapshot vacío) y el get nunca vería lo que el set escribió.
		$get = static function ( $key ) use ( &$store ) {
			return $store[ $key ] ?? false;
		};

		$set = static function ( $key, $value, $ttl = 0 ) use ( &$store ): bool {
			$store[ $key ] = $value;
			return true;
		};

		$del = static function ( $key ) use ( &$store ): bool {
			unset( $store[ $key ] );
			return true;
		};

		return [ $get, $set, $del ];
	}

	private function seen_keys_in_store( array $store ): array {
		return array_values(
			array_filter(
				array_keys( $store ),
				static fn( $key ) => str_contains( (string) $key, 'ltms_wh_seen_openpay_' )
			)
		);
	}

	public function test_failed_processing_releases_idempotency_lock_and_retry_reprocesses(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$store = [];
		[ $get, $set, $del ] = $this->make_transient_store( $store );
		Functions\when( 'get_transient' )->alias( $get );
		Functions\when( 'set_transient' )->alias( $set );
		Functions\when( 'delete_transient' )->alias( $del );

		$payload = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [ 'id' => 'tr_idem_fail', 'order_id' => '123' ],
			]
		);
		$auth = 'Basic ' . base64_encode( 'ltms_wh:super-secret' );

		// Primer intento: el proceso lanza a mitad (needs_payment explota).
		$exploding = Mockery::mock( \WC_Order::class );
		$exploding->shouldReceive( 'needs_payment' )->once()->andThrow( new \RuntimeException( 'db down' ) );
		Functions\when( 'wc_get_order' )->justReturn( $exploding );

		try {
			\LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, '', [ 'authorization' => $auth ] ) );
			$this->fail( 'El RuntimeException debe propagarse fuera de handle().' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'db down', $e->getMessage() );
		}

		$this->assertSame(
			[],
			$this->seen_keys_in_store( $store ),
			'El lock de idempotencia debe liberarse cuando el procesamiento lanza.'
		);

		// Reintento de Openpay: mismo evento, proceso OK → reprocesa (no "Already processed").
		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( false );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$response = \LTMS_Openpay_Webhook_Handler::handle(
			$this->make_request( $payload, '', [ 'authorization' => $auth ] )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'received' => true ], $response->get_data() );
	}

	public function test_order_not_found_releases_lock_so_retry_can_find_it(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$store = [];
		[ $get, $set, $del ] = $this->make_transient_store( $store );
		Functions\when( 'get_transient' )->alias( $get );
		Functions\when( 'set_transient' )->alias( $set );
		Functions\when( 'delete_transient' )->alias( $del );

		$payload = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [ 'id' => 'tr_idem_404', 'order_id' => '999' ],
			]
		);
		$auth = 'Basic ' . base64_encode( 'ltms_wh:super-secret' );

		// Primer intento: orden aún no visible → 404 y lock liberado.
		Functions\when( 'wc_get_order' )->justReturn( null );

		$response = \LTMS_Openpay_Webhook_Handler::handle(
			$this->make_request( $payload, '', [ 'authorization' => $auth ] )
		);

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame(
			[],
			$this->seen_keys_in_store( $store ),
			'Un 404 (orden no encontrada) debe liberar el lock para el reintento.'
		);

		// Reintento: la orden ya existe → el evento se procesa.
		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( false );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$retry = \LTMS_Openpay_Webhook_Handler::handle(
			$this->make_request( $payload, '', [ 'authorization' => $auth ] )
		);

		$this->assertSame( 200, $retry->get_status() );
		$this->assertSame( [ 'received' => true ], $retry->get_data() );
	}

	public function test_successful_processing_keeps_lock_and_replays_are_ignored(): void {
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$store = [];
		[ $get, $set, $del ] = $this->make_transient_store( $store );
		Functions\when( 'get_transient' )->alias( $get );
		Functions\when( 'set_transient' )->alias( $set );
		Functions\when( 'delete_transient' )->alias( $del );

		$order = Mockery::mock( \WC_Order::class );
		$order->shouldReceive( 'needs_payment' )->once()->andReturn( false );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$payload = wp_json_encode(
			[
				'type'        => 'charge.succeeded',
				'transaction' => [ 'id' => 'tr_idem_ok', 'order_id' => '123' ],
			]
		);
		$auth = 'Basic ' . base64_encode( 'ltms_wh:super-secret' );
		$request = $this->make_request( $payload, '', [ 'authorization' => $auth ] );

		$response = \LTMS_Openpay_Webhook_Handler::handle( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'received' => true ], $response->get_data() );
		$this->assertCount(
			1,
			$this->seen_keys_in_store( $store ),
			'El éxito debe conservar el lock de idempotencia.'
		);

		// Replay del mismo evento → "Already processed" (dedup intacto).
		$replay = \LTMS_Openpay_Webhook_Handler::handle( $this->make_request( $payload, '', [ 'authorization' => $auth ] ) );

		$this->assertSame( 200, $replay->get_status() );
		$this->assertSame( [ 'message' => 'Already processed' ], $replay->get_data() );
	}

	// ── 3e. Payout guard: payout.failed no re-fiere en re-entregas ───────────

	private function make_wpdb_payout( array $row, array &$updates ): object {
		return new class( $row, $updates ) {
			public string $prefix = 'wp_';
			public int $insert_id = 991;
			public string $last_error = '';
			private array $row;
			private array $updates;
			private bool $was_rejected;

			public function __construct( array $row, array &$updates ) {
				$this->row          = $row;
				$this->updates      = &$updates;
				$this->was_rejected = ( $row['status'] ?? '' ) === 'rejected';
			}

			public function prepare( string $query, mixed ...$args ): string {
				$i = 0;
				return (string) preg_replace_callback(
					'/%[sd]/',
					static function ( array $mm ) use ( $args, &$i ): string {
						$arg = $args[ $i++ ] ?? '';
						return is_int( $arg ) || is_float( $arg )
							? (string) (int) $arg
							: "'" . addslashes( (string) $arg ) . "'";
					},
					$query
				);
			}

			public function get_row( mixed $query = null, string $output = 'OBJECT', int $y = 0 ): mixed {
				$q = (string) $query;
				if ( str_contains( $q, 'lt_wallet_transactions' ) ) {
					if ( $this->was_rejected && str_contains( $q, 'payout_failed_release_' ) ) {
						$tx = [
							'id' => 999,
							'vendor_id' => (int) ( $this->row['vendor_id'] ?? 0 ),
							'type' => 'release',
							'amount' => (float) ( $this->row['amount'] ?? 0.0 ),
							'currency' => 'COP',
						];
						return $output === ARRAY_A ? $tx : (object) $tx;
					}
					return null;
				}
				if ( str_contains( $q, 'lt_vendor_wallets' ) ) {
					$wallet = [
						'id' => 1,
						'vendor_id' => (int) ( $this->row['vendor_id'] ?? 0 ),
						'balance' => '0.00',
						'balance_pending' => (string) ( $this->row['amount'] ?? '0.00' ),
						'currency' => 'COP',
						'is_frozen' => 0,
						'total_earned' => '0.00',
						'total_withdrawn' => '0.00',
					];
					return $output === ARRAY_A ? $wallet : (object) $wallet;
				}
				// Lookup 1: gateway_ref — solo matchea si el ref del row coincide.
				if ( str_contains( $q, 'WHERE gateway_ref' ) ) {
					preg_match( "/gateway_ref = '([^']*)'/", $q, $mm );
					return ( ( $mm[1] ?? '~none~' ) === (string) ( $this->row['gateway_ref'] ?? '' ) ) ? $this->row : null;
				}
				// Lookup 2: reference (fallback legacy, muerto en producción).
				if ( str_contains( $q, 'WHERE reference' ) ) {
					return null;
				}
				// Lookup 3: id parseado de order_ref 'PAY-{id}' (PAYOUT-LOOKUP-ORDERID).
				if ( preg_match( '/WHERE id = (\d+)/', $q, $mm ) ) {
					return ( (int) $mm[1] === (int) ( $this->row['id'] ?? 0 ) ) ? $this->row : null;
				}
				return empty( $this->row ) ? null : $this->row;
			}

			public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|bool {
				if ( str_contains( $table, 'lt_payout_requests' ) ) {
					$this->row = array_merge( $this->row, $data );
				}
				$this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
				return 1;
			}

			public function get_var( mixed $query = null ): mixed {
				$q = (string) $query;
				if ( str_contains( $q, 'GET_LOCK' ) ) {
					return 1;
				}
				if ( $this->was_rejected && str_contains( $q, 'payout_failed_release_' ) ) {
					return 999; // La compensación previa ya existe: replay sin efectos.
				}
				return null;
			}

			public function query( string $query ): int|bool {
				return 1;
			}

			public function insert( string $table, array $data, mixed $format = null ): int|bool {
				return 1;
			}

			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
			}

			public function get_results( mixed $query = null, string $output = 'OBJECT' ): array {
				return [];
			}
		};
	}

	private function run_payout_failed( array $payout_row, array &$updates, array &$mails, array &$actions, string $txn_id = 'po_guard_1', string $order_id = '' ): \WP_REST_Response {
		return $this->run_payout_event( 'payout.failed', $payout_row, $updates, $mails, $actions, $txn_id, $order_id );
	}

	private function run_payout_event( string $event_type, array $payout_row, array &$updates, array &$mails, array &$actions, string $txn_id = 'po_guard_1', string $order_id = '' ): \WP_REST_Response {
		$GLOBALS['wpdb'] = $this->make_wpdb_payout( $payout_row, $updates );

		Functions\when( 'current_time' )->justReturn( '2026-12-03 00:00:00' );
		Functions\when( 'get_userdata' )->justReturn( null );
		Functions\when( 'admin_url' )->justReturn( 'http://localhost/wp-admin/admin.php' );
		Functions\when( 'wp_mail' )->alias(
			static function ( ...$args ) use ( &$mails ): bool {
				$mails[] = $args;
				return true;
			}
		);
		Functions\when( 'do_action' )->alias(
			static function ( $tag, ...$args ) use ( &$actions ) {
				$actions[] = [ $tag, $args ];
				return null;
			}
		);
		$this->mock_options( [ 'admin_email' => 'admin@ltms.test' ] );

		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_user', 'ltms_wh' );
		\LTMS_Core_Config::set( 'ltms_openpay_CO_webhook_basic_password', 'super-secret' );

		$payload = wp_json_encode(
			[
				'type'        => $event_type,
				'transaction' => [
					'id'            => $txn_id,
					'error_message' => 'Fondos insuficientes en cuenta destino',
					'order_id'      => $order_id,
				],
			]
		);
		$auth = 'Basic ' . base64_encode( 'ltms_wh:super-secret' );

		return \LTMS_Openpay_Webhook_Handler::handle(
			$this->make_request( $payload, '', [ 'authorization' => $auth ] )
		);
	}

	public function test_payout_failed_first_delivery_fires_action_once(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		$row     = [
			'id'          => 7,
			'vendor_id'   => 3,
			'status'      => 'processing',
			'notes'       => null,
			'gateway_ref' => 'po_guard_1',
			'amount'      => '50000',
			'net_amount'  => '48500',
		];

		$response = $this->run_payout_failed( $row, $updates, $mails, $actions );

		$this->assertSame( 200, $response->get_status(), var_export( $response->get_data(), true ) );
		$payout_updates = array_values( array_filter(
			$updates,
			static fn( array $update ): bool => str_contains( $update['table'], 'lt_payout_requests' )
		) );
		$this->assertCount( 2, $payout_updates, 'Claim rejected + marca de compensación, sin updates adicionales.' );
		$this->assertSame( 'rejected', $payout_updates[0]['data']['status'] );
		$this->assertSame( 'PAYOUT_BANK_FAILURE_COMPENSATED', $payout_updates[1]['data']['notes'] );
		$this->assertSame( 'Fondos insuficientes en cuenta destino', $payout_updates[0]['data']['rejection_reason'] );
		$this->assertArrayNotHasKey( 'gateway_ref', $payout_updates[0]['data'], 'El fallo terminal no debe borrar la referencia de conciliación.' );
		$this->assertCount( 1, $mails );
		$failed_actions = array_values( array_filter(
			$actions,
			static fn( array $action ): bool => $action[0] === 'ltms_payout_failed'
		) );
		$this->assertCount( 1, $failed_actions );
		$this->assertSame( [ 7, 3, 'Fondos insuficientes en cuenta destino' ], $failed_actions[0][1] );
	}

	public function test_payout_failed_duplicate_delivery_is_ignored_without_refire(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		// DR2-P0-04: tras el primer procesamiento la fila queda rejected y la
		// compensación wallet ya existe. La re-entrega no repite email ni action.
		$row = [
			'id'        => 7,
			'vendor_id' => 3,
			'status'    => 'rejected',
			'amount'    => '50000',
			'notes'     => 'Fallo bancario Openpay: Fondos insuficientes',
		];

		$response = $this->run_payout_failed( $row, $updates, $mails, $actions, 'po_guard_1', 'PAY-7' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $updates, 'Re-entrega no debe re-actualizar el payout.' );
		$this->assertSame( [], $mails, 'Re-entrega no debe re-enviar el email.' );
		$this->assertSame( [], $actions, 'Re-entrega no debe re-firear ltms_payout_failed.' );
	}

	public function test_payout_succeeded_settles_wallet_and_completed_once(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		$row     = [
			'id' => 8, 'vendor_id' => 3, 'status' => 'processing',
			'amount' => '50000', 'net_amount' => '48500', 'gateway_ref' => 'po_success_1',
		];

		$response = $this->run_payout_event( 'payout.succeeded', $row, $updates, $mails, $actions, 'po_success_1' );

		$this->assertSame( 200, $response->get_status(), var_export( $response->get_data(), true ) );
		$completed = array_values( array_filter(
			$updates,
			static fn( array $update ): bool => str_contains( $update['table'], 'lt_payout_requests' ) && ( $update['data']['status'] ?? '' ) === 'completed'
		) );
		$this->assertCount( 1, $completed );
		$this->assertCount( 1, array_values( array_filter(
			$actions,
			static fn( array $action ): bool => $action[0] === 'ltms_payout_completed'
		) ) );
	}

	public function test_payout_created_does_not_resurrect_completed_payout(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		$row     = [
			'id' => 8, 'vendor_id' => 3, 'status' => 'completed',
			'amount' => '50000', 'net_amount' => '48500', 'gateway_ref' => 'po_success_1',
		];

		$response = $this->run_payout_event( 'payout.created', $row, $updates, $mails, $actions, 'po_success_1' );

		$this->assertSame( 200, $response->get_status(), var_export( $response->get_data(), true ) );
		$this->assertSame( [], $updates, 'payout.created histórico no puede volver completed a processing.' );
		$this->assertSame( [], $actions );
	}

	public function test_payout_event_without_transaction_id_is_ignored(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		// PAYOUT-EMPTY-ID-GUARD: evento sin transaction.id no puede referir a un
		// disbursement real — sin el guard, el lookup 1 (gateway_ref = '')
		// matchearía el primer payout con ref vacía y se procesaría un fallo
		// falso sobre un payout arbitrario.
		$row = [
			'id'        => 7,
			'vendor_id' => 3,
			'status'    => 'processing',
			'notes'     => '',
		];

		$response = $this->run_payout_failed( $row, $updates, $mails, $actions, '', 'PAY-7' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $updates, 'Evento sin id no debe tocar ningún payout.' );
		$this->assertSame( [], $mails );
		$this->assertSame( [], $actions );
	}

	public function test_payout_failed_falls_back_to_order_id_parse(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		// PAYOUT-LOOKUP-ORDERID: gateway_ref vacío (crash pre-persist), el evento
		// llega con order_id='PAY-7' — el fallback por id debe encontrar el payout
		// y la rama ref='' del guard PAYOUT-RETRY-REF-MATCH debe disparar.
		$row = [
			'id'        => 7,
			'vendor_id' => 3,
			'status'    => 'processing',
			'amount'    => '50000',
			'notes'     => '',
		];

		$response = $this->run_payout_failed( $row, $updates, $mails, $actions, 'po_x9', 'PAY-7' );

		$this->assertSame( 200, $response->get_status() );
		$payout_updates = array_values( array_filter(
			$updates,
			static fn( array $update ): bool => str_contains( $update['table'], 'lt_payout_requests' )
		) );
		$this->assertCount( 2, $payout_updates, 'El fallback procesa claim rejected + marca de compensación.' );
		$this->assertSame( 'rejected', $payout_updates[0]['data']['status'] );
		$this->assertSame( 'PAYOUT_BANK_FAILURE_COMPENSATED', $payout_updates[1]['data']['notes'] );
		$this->assertArrayNotHasKey( 'gateway_ref', $payout_updates[0]['data'] );
		$this->assertCount( 1, $mails );
		$this->assertCount( 1, array_values( array_filter(
			$actions,
			static fn( array $action ): bool => $action[0] === 'ltms_payout_failed'
		) ) );
	}

	public function test_payout_failed_terminal_rejected_is_ignored(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		$row     = [
			'id'               => 7,
			'vendor_id'        => 3,
			'status'           => 'rejected',
			'amount'           => '50000',
			'net_amount'       => '48500',
			'gateway_ref'      => 'po_guard_1',
			'rejection_reason' => 'Fondos insuficientes en cuenta destino',
			'notes'            => '',
		];

		$response = $this->run_payout_failed( $row, $updates, $mails, $actions, 'po_guard_1', 'PAY-7' );

		$this->assertSame( 200, $response->get_status(), var_export( $response->get_data(), true ) );
		$this->assertSame( [], $updates );
		$this->assertSame( [], $mails );
		$this->assertSame( [], $actions );
	}

	public function test_payout_failed_on_completed_payout_is_ignored_as_stale(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		$row     = [
			'id'          => 7,
			'vendor_id'   => 3,
			'status'      => 'completed',
			'notes'       => '',
			'gateway_ref' => 'po_guard_1',
		];

		$response = $this->run_payout_failed( $row, $updates, $mails, $actions );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $updates, 'DR2-P0-04: un fallo tardío no puede revertir un payout ya liquidado.' );
		$this->assertSame( [], $mails );
		$this->assertSame( [], $actions );
	}

	public function test_payout_failed_stale_event_with_new_disbursement_is_ignored(): void {
		$updates = [];
		$mails   = [];
		$actions = [];
		// PAYOUT-RETRY-REF-MATCH: evento VIEJO re-entregado tras un re-approve
		// (notes limpiadas, gateway_ref apunta al disbursement NUEVO). El guard no
		// debe disparar: la identidad del disbursement es gateway_ref.
		$row = [
			'id'          => 7,
			'vendor_id'   => 3,
			'status'      => 'processing',
			'notes'       => '',
			'gateway_ref' => 'po_new_456',
		];

		$response = $this->run_payout_failed( $row, $updates, $mails, $actions, 'po_guard_1', 'PAY-7' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], $updates, 'Evento stale no debe tocar el disbursement nuevo.' );
		$this->assertSame( [], $mails, 'Evento stale no debe re-alertar al admin.' );
		$this->assertSame( [], $actions, 'Evento stale no debe re-firear ltms_payout_failed.' );
	}

	// ── 4. Vigencia y exposición del código ──────────────────────────────────

	public function test_pending_verification_code_expires_after_24_hours(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'code'        => 'abc123',
				'received_at' => time() - 90000,
			]
		);

		$this->assertSame( [], \LTMS_Openpay_Webhook_Handler::get_pending_verification_code() );
	}

	public function test_pending_verification_code_is_returned_while_valid(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'code'        => 'abc123',
				'received_at' => time(),
			]
		);

		$pending = \LTMS_Openpay_Webhook_Handler::get_pending_verification_code();
		$this->assertSame( 'abc123', $pending['code'] );
	}

	public function test_verification_notice_renders_code_for_woocommerce_admins(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn(
			[
				'code'        => 'abc123',
				'received_at' => time(),
			]
		);

		ob_start();
		\LTMS_Openpay_Webhook_Handler::maybe_render_verification_notice();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'abc123', $output );
	}

	// ── 5. Alias legacy de la URL guardada en el dashboard ───────────────────

	public function test_register_route_exposes_canonical_and_legacy_alias(): void {
		$registered = [];
		Functions\when( 'register_rest_route' )->alias(
			static function ( $namespace, $route, $args ) use ( &$registered ): bool {
				$registered[] = $namespace . $route;
				return true;
			}
		);

		\LTMS_Openpay_Webhook_Handler::register_route();

		$this->assertContains( 'ltms/v1/webhooks/openpay', $registered );
		$this->assertContains( 'ltms/v1/webhook/openpay', $registered );
	}
}
