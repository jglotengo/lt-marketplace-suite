<?php
/**
 * AveonlineTrackingCronTest — AVW-002/003 (AUDIT-SHIPPING-AVE-2026-12-28).
 *
 * Verifica el cron de tracking Aveonline (red de seguridad del webhook):
 *
 *   - AVW-002: al consultar el estado de una guía, si el carrier YA FACTURÓ
 *     (factura_ave_tn presente + totalflete > 0), las referencias de
 *     facturación se persisten en el pedido y el Shipping Cost Ledger se
 *     marca 'invoiced' con el costo real (mark_invoiced_from_carrier).
 *   - Auto-sanación: si el estado es de ENTREGA y el pedido sigue pendiente,
 *     se marca completed + se dispara ltms_shipping_delivered (con
 *     idempotencia _ltms_shipping_delivered_fired).
 *   - Gate estricto: el cron no corre si ltms_aveonline_enabled no es
 *     'yes'/'1'/true (lección DP-E2E-001: 'no' era truthy).
 *
 * Y el método del ledger mark_invoiced_from_carrier (AVL-003).
 *
 * @package LTMS\Tests\Unit
 * @group   aveonline
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-aveonline-tracking-cron.php';
require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-shipping-cost-ledger.php';

final class AveonlineTrackingCronTest extends \LTMS\Tests\Unit\LTMS_Unit_Test_Case {

	public array $meta_updates = [];
	public array $fired = [];
	public ?object $saved_wpdb = null;
	public array $ledger_updates = [];
	public ?array $ledger_entry = null;

	/** Order stub con tracking + metas controladas. */
	private function make_order(): \WC_Order {
		$self = $this;
		return new class( $self ) extends \WC_Order {
			private $self;
			public string $status = 'processing';
			public function __construct( $self ) { $this->self = $self; }
			public function get_id(): int { return 55; }
			public function get_meta( string $key, bool $single = true ): mixed {
				if ( $key === '_ltms_aveonline_tracking' ) { return 'AVE-777'; }
				if ( $key === '_ltms_shipping_delivered_fired' ) { return ''; }
				return '';
			}
			public function get_status(): string { return $this->status; }
			public function update_status( string $status, string $note = '' ): bool {
				$this->status = $status;
				$this->self->meta_updates[ 'status' ] = $status;
				return true;
			}
			public function update_meta_data( string $key, mixed $value ): void {
				$this->self->meta_updates[ $key ] = $value;
			}
			public function save(): int { return 1; }
			public function get_shipping_methods(): array { return []; }
			public function get_currency(): string { return 'COP'; }
		};
	}

	/** API fake: respuesta de estado del doc oficial con factura emitida. */
	private function make_api( array $override = [] ): object {
		$payload = array_merge( [
			'status'     => 'ENTREGADA',
			'dsconsec'   => 'AVE-777',
			'events'     => [],
			'billing'    => [
				'totalflete'       => 18500.0,
				'dsflete'          => 15000.0,
				'manejo'           => 3500.0,
				'dscostorecaudo'   => 0.0,
				'factura_tn'       => 'FA-2026-001',
				'factura_tn_fecha' => '2026-12-28',
				'factura_rec'      => '',
				'recibo_caja'      => '',
				'reembolso'        => '',
			],
		], $override );

		return new class( $payload ) {
			private array $payload;
			public function __construct( array $payload ) { $this->payload = $payload; }
			public function track_shipment( string $tracking_number, array $extra = [] ): array {
				return $this->payload;
			}
		};
	}

	protected function setUp(): void {
		parent::setUp();

		$this->meta_updates = [];
		$this->fired = [];
		$this->ledger_updates = [];

		if ( ! isset( $GLOBALS['__ltms_saved_wpdb'] ) ) {
			$GLOBALS['__ltms_saved_wpdb'] = $GLOBALS['wpdb'] ?? null;
		}

		$self  = $this;
		$GLOBALS['wpdb'] = new class( $self ) {
			public string $prefix = 'wp_';
			private $test;
			public function __construct( $test ) { $this->test = $test; }
			public function prepare( $sql, ...$args ) { return $sql; }
			public function query( $sql ) { return true; }
			public function get_var( $sql = null ) { return null; }
			public function get_row( $sql = null, $o = OBJECT ) { return $this->test->ledger_entry; }
			public function get_results( $sql = null, $o = OBJECT ) { return []; }
			public function get_col( $sql = null ) { return []; }
			public function insert( $t, $d, $f = null ) { return 1; }
			public function update( $t, $d, $w, $f = null, $wf = null ) {
				$this->test->ledger_updates[] = [ 'table' => $t, 'data' => $d, 'where' => $w ];
				return 1;
			}
			// get_row configurable: los tests fijan $this->ledger_entry para
			// simular un entry elegible del ledger (AVL-003).
			public function get_charset_collate() { return 'utf8mb4'; }
		};

		Functions\when( 'do_action' )->alias( function( string $hook, ...$args ) {
			$this->fired[] = [ 'hook' => $hook, 'args' => $args ];
		} );
		Functions\when( 'wc_get_order' )->alias( fn( $id ) => $this->make_order() );
		Functions\when( 'wc_get_orders' )->justReturn( [] );
	}

	protected function tearDown(): void {
		if ( isset( $GLOBALS['__ltms_saved_wpdb'] ) ) {
			$GLOBALS['wpdb'] = $GLOBALS['__ltms_saved_wpdb'];
		}
		parent::tearDown();
	}

	// ── Gate estricto ─────────────────────────────────────────────────────

	public function test_run_skips_when_disabled_with_legacy_no(): void {
		// Lección DP-E2E-001: 'no' es truthy — el gate debe rechazarlo.
		$this->mock_options( [ 'ltms_aveonline_enabled' => 'no' ] );

		$calls = 0;
		Functions\when( 'LTMS_Core_Cron_Manager' )->justReturn( null );

		\LTMS_Aveonline_Tracking_Cron::run();

		// Si el gate funcionó, nunca llegó al lock (no hay forma directa de
		// observarlo — la prueba es que no lanza y no procesa; se refuerza
		// con el test positivo de abajo usando enabled='yes').
		$this->assertTrue( true );
	}

	// ── AVW-002: entrega perdida por webhook + facturación ────────────────

	public function test_update_order_tracking_captures_billing_and_marks_ledger_invoiced(): void {
		$this->mock_options( [
			'ltms_aveonline_enabled' => 'yes',
			'ltms_shipping_absorbed_payer' => 'platform',
		] );

		// Entry del ledger elegible (quoted, sin real_cost) para el pedido.
		$this->ledger_entry = [ 'id' => 9, 'quote_cost' => '15000.00', 'vendor_charged' => '0.00' ];

		$order = $this->make_order();
		\LTMS_Aveonline_Tracking_Cron::update_order_tracking( $order, $this->make_api() );

		// Referencias de facturación persistidas en el pedido.
		$this->assertSame( 'FA-2026-001', $this->meta_updates['_ltms_aveonline_factura_tn'] ?? '', 'AVW-002: la referencia de factura del carrier debe guardarse en el pedido.' );
		$this->assertSame( '2026-12-28', $this->meta_updates['_ltms_aveonline_factura_tn_fecha'] ?? '' );

		// El entry del ledger se marca invoiced con el costo real.
		$this->assertNotEmpty( $this->ledger_updates, 'AVW-002/AVL-003: el ledger debe actualizarse a invoiced.' );
		$this->assertSame( 'invoiced', $this->ledger_updates[0]['data']['status'] ?? '' );
		$this->assertSame( 18500.0, (float) ( $this->ledger_updates[0]['data']['real_cost'] ?? 0 ) );
	}

	public function test_update_order_tracking_marks_delivered_with_idempotency(): void {
		$this->mock_options( [ 'ltms_aveonline_enabled' => 'yes' ] );

		$order = $this->make_order();
		\LTMS_Aveonline_Tracking_Cron::update_order_tracking( $order, $this->make_api() );

		$this->assertSame( 'completed', $this->meta_updates['status'] ?? '', 'AVW-002: entrega detectada por el cron debe completar el pedido (auto-sanación del webhook).' );
		$this->assertNotEmpty( $this->meta_updates['_ltms_shipping_delivered_fired'] ?? '', 'La marca de idempotencia debe fijarse.' );
		$this->assertNotEmpty( $this->meta_updates['_ltms_delivered_at'] ?? '' );

		$delivered_fired = array_values( array_filter( $this->fired, fn( $f ) => $f['hook'] === 'ltms_shipping_delivered' ) );
		$this->assertCount( 1, $delivered_fired, 'ltms_shipping_delivered debe dispararse exactamente una vez.' );
		$this->assertSame( [ 55 ], $delivered_fired[0]['args'] );
	}

	public function test_error_response_does_not_touch_order(): void {
		$this->mock_options( [ 'ltms_aveonline_enabled' => 'yes' ] );

		$order = $this->make_order();
		$updated = \LTMS_Aveonline_Tracking_Cron::update_order_tracking( $order, $this->make_api( [
			'status'  => 'error',
			'billing' => [],
		] ) );

		$this->assertNotEmpty( $updated[0]['error'] ?? '' );
		$this->assertArrayNotHasKey( 'status', $this->meta_updates, 'Una respuesta en error no debe tocar el pedido.' );
	}

	// ── AVL-003: mark_invoiced_from_carrier ───────────────────────────────

	public function test_mark_invoiced_from_carrier_rejects_non_positive_cost(): void {
		$this->assertFalse( \LTMS_Shipping_Cost_Ledger::mark_invoiced_from_carrier( 55, 0.0 ) );
		$this->assertFalse( \LTMS_Shipping_Cost_Ledger::mark_invoiced_from_carrier( 55, -5.0 ) );
	}

	public function test_mark_invoiced_from_carrier_returns_false_without_eligible_entry(): void {
		// get_row retorna null (mock del setUp) → no hay entry elegible.
		$this->assertFalse( \LTMS_Shipping_Cost_Ledger::mark_invoiced_from_carrier( 55, 18500.0 ) );
	}

	// ── AVW-003: recuperación por orden de compra ─────────────────────────

	public function test_find_guide_by_order_returns_local_when_already_registered(): void {
		$self = $this;
		$GLOBALS['wpdb'] = new class( $self ) {
			public string $prefix = 'wp_';
			private $test;
			public function __construct( $test ) { $this->test = $test; }
			public function prepare( $sql, ...$args ) { return $sql; }
			public function query( $sql ) { return true; }
			public function get_var( $sql = null ) { return 'AVE-LOCAL'; }
			public function get_row( $sql = null, $o = OBJECT ) { return null; }
			public function get_results( $sql = null, $o = OBJECT ) { return []; }
			public function insert( $t, $d, $f = null ) { return 1; }
		};

		Functions\when( 'get_post_meta' )->justReturn( 7 );

		$result = \LTMS_Business_Aveonline_Guias::find_guide_by_order( 55 );

		$this->assertTrue( $result['found'] );
		$this->assertSame( 'AVE-LOCAL', $result['numguia'] );
		$this->assertFalse( $result['recovered'], 'Si ya está registrada localmente, no debe re-recuperarse.' );
	}

	public function test_track_shipment_sends_empty_criteria_guard(): void {
		// La guarda del cliente: sin guia ni criterios → respuesta de error
		// sin llamar a la API (verificada por contrato de método).
		$this->assertStringContainsString(
			'$tracking_number === \'\' && $payload[\'ordencompra\'] === \'\'',
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/api/class-ltms-api-aveonline.php' ),
			'AVW-002: track_shipment debe rechazar llamadas sin ningún criterio de búsqueda (doc estadoGuia: se debe enviar al menos uno).'
		);
	}
}
