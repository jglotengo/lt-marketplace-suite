<?php
/**
 * WebhookRoutingAuditTest — AUDIT-WEBHOOKS-PAGOS-2026-12-28.
 *
 * Cubre los hallazgos del ciclo de auditoría del módulo includes/api/webhooks:
 *
 *  - WH-AUDIT-001 (P1): el regex genérico del router (/webhooks/{provider}) se
 *    registra ANTES que las rutas dedicadas de cada handler (orden en
 *    LTMS_Kernel::boot_api_integrations()) y WP REST despacha al PRIMER patrón
 *    que matchea (WP_REST_Server::find_handler_for_request itera endpoints en
 *    orden de registro, sin sort por especificidad). Sin 'stripe' y
 *    'uber-direct' en el mapa, ambas URLs respondían 404 "Unknown provider"
 *    SIN log — verificado en producción (HTTP 404 y cero filas en
 *    lt_webhook_logs). Fix: mapa del router como fuente de despacho canónica
 *    + warning con dedup por IP/minuto para providers desconocidos.
 *  - WH-AUDIT-002 (P2): client_ip() de Alegra con X-Forwarded-For manual sin
 *    trusted proxies — regresión del patrón CICLO25-P2-AD-GAP-003.
 *  - WH-AUDIT-003 (P2): dedup de Aveonline se escribía ANTES del token check
 *    — un atacante sin token podía pre-quemar la clave de idempotencia de un
 *    evento futuro legítimo y hacer que se descartara.
 *  - WH-AUDIT-004 (P2): docblocks huérfanos de un refactor de split en los
 *    archivos addi/siigo/openpay.
 *  - WH-AUDIT-005 (P3): TOKEN_MISMATCH de Aveonline logueaba el token completo.
 *  - WH-AUDIT-006 (P3): transfer.created de Stripe descartaba en silencio el
 *    evento sin orden vinculada (source_transaction es ch_, lookup por pi_).
 *
 * Tests runtime del router con WP_REST_Request real (patrón
 * WebhookIdempotencyRetryTest) + tests source-based (patrón C25).
 *
 * @package LTMS\Tests\Unit
 * @group   webhooks
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once __DIR__ . '/../stubs/wp-rest-api-stubs.php';
require_once dirname( __DIR__, 2 ) . '/includes/api/webhooks/class-ltms-api-webhook-router.php';
require_once dirname( __DIR__, 2 ) . '/includes/api/webhooks/class-ltms-stripe-webhook-handler.php';
require_once dirname( __DIR__, 2 ) . '/includes/api/webhooks/class-ltms-uber-direct-webhook-handler.php';

final class WebhookRoutingAuditTest extends LTMS_Unit_Test_Case {

	private const ROUTER_PATH     = __DIR__ . '/../../includes/api/webhooks/class-ltms-api-webhook-router.php';
	private const KERNEL_PATH     = __DIR__ . '/../../includes/core/class-ltms-kernel.php';
	private const ALEGRA_PATH     = __DIR__ . '/../../includes/api/webhooks/class-ltms-alegra-webhook-handler.php';
	private const AVEONLINE_PATH  = __DIR__ . '/../../includes/api/webhooks/class-ltms-aveonline-webhook-handler.php';
	private const ADDI_PATH       = __DIR__ . '/../../includes/api/webhooks/class-ltms-addi-webhook-handler.php';
	private const SIIGO_PATH      = __DIR__ . '/../../includes/api/webhooks/class-ltms-siigo-webhook-handler.php';
	private const OPENPAY_PATH    = __DIR__ . '/../../includes/api/webhooks/class-ltms-openpay-webhook-handler.php';
	private const STRIPE_PATH     = __DIR__ . '/../../includes/api/webhooks/class-ltms-stripe-webhook-handler.php';

	/**
	 * Mapa provider => clase que el router DEBE cubrir completo: todo handler
	 * con ruta dedicada propia debe estar aquí, porque el regex genérico
	 * matchea primero (WH-AUDIT-001).
	 */
	private const EXPECTED_MAP = [
		'addi'        => 'LTMS_Addi_Webhook_Handler',
		'openpay'     => 'LTMS_Openpay_Webhook_Handler',
		'siigo'       => 'LTMS_Siigo_Webhook_Handler',
		'aveonline'   => 'LTMS_Aveonline_Webhook_Handler',
		'zapsign'     => 'LTMS_Zapsign_Webhook_Handler',
		'alegra'      => 'LTMS_Alegra_Webhook_Handler',
		'stripe'      => 'LTMS_Stripe_Webhook_Handler',
		'uber-direct' => 'LTMS_Uber_Direct_Webhook_Handler',
		'uber-refund' => 'LTMS_Uber_Direct_Webhook_Handler',
	];

	private array $transients = [];
	private array $server_backup = [];

	protected function setUp(): void {
		parent::setUp();

		$this->transients = [];

		// Hermeticidad: la suite puede dejar $_SERVER contaminado (XFF de tests
		// de request-simulation) y secrets en options — fijar estado limpio.
		$this->server_backup = [
			'REMOTE_ADDR'           => $_SERVER['REMOTE_ADDR'] ?? null,
			'HTTP_X_FORWARDED_FOR'  => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
		];
		$_SERVER['REMOTE_ADDR']          = '0.0.0.0';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '';

		$this->mock_options( [
			'ltms_stripe_webhook_secret'      => '',
			'ltms_uber_direct_webhook_secret' => '',
		] );

		// El handler Stripe consulta WC()->payment_gateways en get_webhook_secret().
		// Brain Monkey define las funciones WP que stubbea — tras cualquier test
		// previo que haya mockeado WC, function_exists('WC') === true en TODA la
		// suite y una llamada sin mock lanza MissingFunctionExpectations. Stub
		// explícito null → el guard del handler cae al fallback de LTMS_Core_Config.
		Functions\when( 'WC' )->justReturn( null );

		Functions\when( 'sanitize_key' )->alias(
			static fn( string $key ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) )
		);
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias( function( string $key, mixed $value ): bool {
			$this->transients[ $key ] = $value;
			return true;
		} );
		Functions\when( 'delete_transient' )->alias( function( string $key ): bool {
			unset( $this->transients[ $key ] );
			return true;
		} );
	}

	protected function tearDown(): void {
		foreach ( $this->server_backup as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
		parent::tearDown();
	}

	// ====================================================================
	//  WH-AUDIT-001 (P1) — runtime: el router despacha stripe/uber-direct
	// ====================================================================

	public function test_dispatch_unknown_provider_returns_404(): void {
		$request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/nope' );
		$request->set_url_params( [ 'provider' => 'nope' ] );
		$request->set_body( '{}' );

		$response = \LTMS_Api_Webhook_Router::dispatch( $request );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( [ 'error' => 'Unknown provider' ], $response->get_data() );
	}

	public function test_dispatch_unknown_provider_writes_dedup_transient_for_warning(): void {
		$request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/nope' );
		$request->set_url_params( [ 'provider' => 'nope' ] );
		$request->set_body( '{}' );

		\LTMS_Api_Webhook_Router::dispatch( $request );

		$dedup_keys = array_values( array_filter(
			array_keys( $this->transients ),
			static fn( string $key ): bool => str_starts_with( $key, 'ltms_wh_unknown_' )
		) );
		$this->assertCount( 1, $dedup_keys, 'WH-AUDIT-001: el warning de provider desconocido debe dejar dedup por IP/minuto.' );
		$this->assertSame( 1, $this->transients[ $dedup_keys[0] ] );
	}

	public function test_dispatch_stripe_reaches_stripe_handler(): void {
		// wpdb mínimo para log_incoming (SHOW TABLES → tabla no existe → no insert).
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function get_var( $sql = null ): mixed { return null; }
		};

		// Sin secret configurado, el handler Stripe debe responder 401 fail-closed.
		// ANTES del fix el router devolvía 404 "Unknown provider" — que la
		// respuesta venga del HANDLER (401) prueba que el despacho llegó.
		$request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/stripe' );
		$request->set_url_params( [ 'provider' => 'stripe' ] );
		$request->set_body( '{}' );

		$response = \LTMS_Api_Webhook_Router::dispatch( $request );

		$this->assertSame(
			401,
			$response->get_status(),
			'WH-AUDIT-001: el handler Stripe debe responder 401 fail-closed sin secret.'
		);
		$this->assertSame( [ 'error' => 'Webhook endpoint not configured' ], $response->get_data() );
	}

	public function test_dispatch_uber_direct_reaches_uber_handler(): void {
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function get_var( $sql = null ): mixed { return null; }
		};

		$request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/uber-direct' );
		$request->set_url_params( [ 'provider' => 'uber-direct' ] );
		$request->set_body( '{}' );

		$response = \LTMS_Api_Webhook_Router::dispatch( $request );

		$this->assertSame(
			401,
			$response->get_status(),
			'WH-AUDIT-001: /webhooks/uber-direct debe alcanzar el handler Uber Direct (401 fail-closed sin secret), no el 404 del router.'
		);
		$this->assertSame( [ 'error' => 'Webhook endpoint not configured' ], $response->get_data() );
	}

	/**
	 * UBR-004 (P1, verificación prod 2027-01-01): POST /webhooks/uber-refund
	 * respondía 404 "Unknown provider" porque el regex genérico del router
	 * matchea antes (WH-AUDIT-001) y 'uber-refund' no estaba en el mapa. La
	 * respuesta debe venir de handle_refund_request() — 401 fail-closed sin
	 * secret — no del 404 del router.
	 */
	public function test_dispatch_uber_refund_reaches_refund_handler(): void {
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public function prepare( string $sql, ...$args ): string { return $sql; }
			public function get_var( $sql = null ): mixed { return null; }
		};

		$request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/uber-refund' );
		$request->set_url_params( [ 'provider' => 'uber-refund' ] );
		$request->set_body( '{}' );

		$response = \LTMS_Api_Webhook_Router::dispatch( $request );

		$this->assertSame(
			401,
			$response->get_status(),
			'UBR-004: /webhooks/uber-refund debe alcanzar handle_refund_request (401 fail-closed sin secret), no el 404 del router.'
		);
		$this->assertSame( [ 'error' => 'Webhook endpoint not configured' ], $response->get_data() );
	}

	// ====================================================================
	//  WH-AUDIT-001 (P1) — source: mapa completo + log de desconocidos
	// ====================================================================

	public function test_router_map_covers_every_provider_with_dedicated_route(): void {
		$source = file_get_contents( self::ROUTER_PATH );
		$this->assertNotFalse( $source );

		foreach ( self::EXPECTED_MAP as $provider => $handler_class ) {
			$this->assertSame(
				1,
				preg_match( "/'" . preg_quote( $provider, '/' ) . "'\s*=>\s*'" . preg_quote( $handler_class, '/' ) . "'/", $source ),
				"WH-AUDIT-001: el mapa del router debe cubrir '{$provider}' => {$handler_class} — su regex genérico matchea antes que la ruta dedicada."
			);
		}
	}

	/**
	 * UBR-004: handle_refund_request() no es handle() — el router debe
	 * resolver el método específico vía $handler_methods, no solo la clase.
	 */
	public function test_router_wires_uber_refund_to_refund_method(): void {
		$source = file_get_contents( self::ROUTER_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'uber-refund' => 'handle_refund_request'",
			$source,
			'UBR-004: el router debe resolver handle_refund_request() para uber-refund — despachar a handle() descartaría el evento refund_request.'
		);
	}

	/**
	 * UBR-004 (regresión estructural): TODA ruta dedicada '/webhooks/<name>'
	 * registrada por un handler debe tener entrada en el mapa $handlers del
	 * router, porque el regex genérico matchea antes (WH-AUDIT-001). Este test
	 * escanea dinámicamente los handlers — el gap de uber-refund existió
	 * porque la cobertura del mapa era una lista estática.
	 */
	public function test_router_map_covers_every_dedicated_webhook_path_in_handlers(): void {
		$router_source = file_get_contents( self::ROUTER_PATH );
		$this->assertNotFalse( $router_source );

		$this->assertSame(
			1,
			preg_match( '/private static array \$handlers = \[(.*?)\];/s', $router_source, $m ),
			'UBR-004: no se pudo extraer el mapa $handlers del router.'
		);
		$this->assertGreaterThan(
			0,
			preg_match_all( "/^\s*'([a-z0-9_\-]+)'\s*=>/m", $m[1], $keys ),
			'UBR-004: el mapa $handlers del router no puede estar vacío.'
		);

		$dedicated = [];
		foreach ( glob( dirname( self::ROUTER_PATH ) . '/class-ltms-*.php' ) ?: [] as $file ) {
			if ( $file === self::ROUTER_PATH ) {
				continue;
			}
			$src = file_get_contents( $file );
			$this->assertNotFalse( $src );
			if ( preg_match_all( "#'/webhooks/([a-z0-9_\-]+)'#", $src, $hits ) ) {
				foreach ( $hits[1] as $provider ) {
					$dedicated[ $provider ] = basename( $file );
				}
			}
		}
		$this->assertNotEmpty( $dedicated, 'UBR-004: deben existir rutas dedicadas /webhooks/ en los handlers.' );

		foreach ( $dedicated as $provider => $file ) {
			$this->assertContains(
				$provider,
				$keys[1],
				"UBR-004: la ruta dedicada '/webhooks/{$provider}' ({$file}) matchea el regex genérico del router ANTES que la ruta dedicada (WH-AUDIT-001) — sin entrada en \$handlers responde 404 'Unknown provider' y el proveedor pierde eventos."
			);
		}
	}

	public function test_router_logs_unknown_providers(): void {
		$source = file_get_contents( self::ROUTER_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			'WEBHOOK_UNKNOWN_PROVIDER',
			$source,
			'WH-AUDIT-001: los providers desconocidos deben dejar warning (antes el fallo de routing era 100% silencioso).'
		);
		$this->assertStringContainsString(
			'ltms_wh_unknown_',
			$source,
			'WH-AUDIT-001: el warning debe tener dedup por IP/minuto para no inundar el error_log.'
		);
	}

	public function test_kernel_registers_router_before_individual_handlers(): void {
		$source = file_get_contents( self::KERNEL_PATH );
		$this->assertNotFalse( $source );

		$router_pos = strpos( $source, 'LTMS_Api_Webhook_Router::init()' );
		$handlers_pos = strpos( $source, '$webhook_handlers' );

		$this->assertNotFalse( $router_pos );
		$this->assertNotFalse( $handlers_pos );
		$this->assertLessThan(
			$handlers_pos,
			$router_pos,
			'WH-AUDIT-001: el kernel registra el router ANTES que los handlers individuales — por eso el mapa del router debe ser la fuente canónica de despacho.'
		);
	}

	// ====================================================================
	//  WH-AUDIT-002 (P2) — Alegra client_ip() delega a Core_Security
	// ====================================================================

	public function test_alegra_client_ip_delegates_to_core_security(): void {
		$source = file_get_contents( self::ALEGRA_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			'LTMS_Core_Security::get_client_ip_safe()',
			$source,
			'WH-AUDIT-002: client_ip() de Alegra debe delegar a Core_Security (patrón transversal C25).'
		);
		$this->assertStringNotContainsString(
			"! empty( \$_SERVER['HTTP_X_FORWARDED_FOR'] )",
			$source,
			'WH-AUDIT-002: Alegra NO debe implementar X-Forwarded-For manualmente (regresión de CICLO25-P2-AD-GAP-003).'
		);
		$this->assertStringContainsString(
			'WH-AUDIT-002 FIX',
			$source,
			'WH-AUDIT-002: tag de trazabilidad requerido en el handler Alegra.'
		);
	}

	// ====================================================================
	//  WH-AUDIT-003 (P2) — Aveonline: token ANTES de escribir el dedup
	// ====================================================================

	public function test_aveonline_validates_token_before_writing_dedup_transient(): void {
		$source = file_get_contents( self::AVEONLINE_PATH );
		$this->assertNotFalse( $source );

		$token_check_pos = strpos( $source, 'hash_equals( $token_esperado, $token_recibido )' );
		$dedup_write_pos = strpos( $source, 'set_transient( $cache_key, true, HOUR_IN_SECONDS )' );

		$this->assertNotFalse( $token_check_pos );
		$this->assertNotFalse( $dedup_write_pos );
		$this->assertLessThan(
			$dedup_write_pos,
			$token_check_pos,
			'WH-AUDIT-003: la clave de dedup NO debe escribirse antes de validar el token — un atacante sin token podía pre-quemarla y descartar el evento legítimo futuro.'
		);
		$this->assertStringContainsString(
			'WH-AUDIT-003 FIX',
			$source,
			'WH-AUDIT-003: tag de trazabilidad requerido en el handler Aveonline.'
		);
	}

	// ====================================================================
	//  WH-AUDIT-005 (P3) — token enmascarado en el log de Aveonline
	// ====================================================================

	public function test_aveonline_masks_received_token_in_mismatch_log(): void {
		$source = file_get_contents( self::AVEONLINE_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringNotContainsString(
			'recibido={$token_recibido}',
			$source,
			'WH-AUDIT-005: el token recibido es material sensible — no loguearlo completo.'
		);
		$this->assertStringContainsString(
			'substr( $token_recibido, 0, 4 )',
			$source,
			'WH-AUDIT-005: el log de TOKEN_MISMATCH debe enmascarar el token (solo prefijo).'
		);
	}

	// ====================================================================
	//  WH-AUDIT-004 (P2) — sin docblocks huérfanos del refactor de split
	// ====================================================================

	public function test_no_orphan_class_docblocks_from_split_refactor(): void {
		$orphans = [
			self::ADDI_PATH    => 'Class LTMS_Openpay_Webhook_Handler',
			self::SIIGO_PATH   => 'Class LTMS_Aveonline_Webhook_Handler',
			self::OPENPAY_PATH => 'Class LTMS_Siigo_Webhook_Handler',
		];

		foreach ( $orphans as $file => $orphan_marker ) {
			$source = file_get_contents( $file );
			$this->assertNotFalse( $source );
			$this->assertStringNotContainsString(
				$orphan_marker,
				$source,
				'WH-AUDIT-004: ' . basename( $file ) . " no debe documentar la clase {$orphan_marker} (vive en su propio archivo) — docblock huérfano del split engaña sobre el contenido real."
			);
		}
	}

	// ====================================================================
	//  WH-AUDIT-006 (P3) — transfer sin orden vinculada queda registrado
	// ====================================================================

	public function test_stripe_transfer_logs_unlinked_order(): void {
		$source = file_get_contents( self::STRIPE_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			'STRIPE_TRANSFER_NO_ORDER',
			$source,
			'WH-AUDIT-006: transfer.created sin orden vinculada debe loguearse, no descartarse en silencio.'
		);
	}
}
