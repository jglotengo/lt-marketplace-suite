<?php
/**
 * ShippingPayerModeTest — AUDIT-SHIPPING-ABS-001 (2026-12-28).
 *
 * Verifica el switch de pagador del costo de envío absorbido:
 *
 *   - 'vendor' (default, comportamiento histórico): el costo real se debita
 *     de la wallet del vendedor (vendor_charged = costo).
 *   - 'platform' (modelo Lo Tengo paga el carrier): el entry queda con
 *     vendor_charged = 0 (SIN débito al vendor) pero conservando quote_cost
 *     con el costo real para la conciliación 1:1 contra la factura de
 *     Aveonline.
 *
 * Config: opción `ltms_shipping_absorbed_payer` = 'vendor'|'platform'.
 *
 * @package LTMS\Tests\Unit
 * @group  shipping
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-shipping-cost-ledger.php';

final class ShippingPayerModeTest extends \LTMS\Tests\Unit\LTMS_Unit_Test_Case {

	public array $inserts = [];
	private ?object $saved_wpdb = null;

	protected function setUp(): void {
		parent::setUp();

		$this->inserts = [];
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
			public function get_row( $sql = null, $o = OBJECT ) { return null; }
			public function get_results( $sql = null, $o = OBJECT ) { return []; }
			public function get_col( $sql = null ) { return []; }
			public function insert( $t, $d, $f = null ) {
				$this->test->inserts[] = [ 'table' => $t, 'data' => $d ];
				return 1;
			}
			public function update( $t, $d, $w, $f = null, $wf = null ) { return 1; }
			public function get_charset_collate() { return 'utf8mb4'; }
		};

		// El entry de plataforma requiere estas clases — si no están cargadas
		// el método simplemente salta esa rama (no afecta las aserciones).
		Functions\stubs( [
			'wp_mail' => true,
		] );
	}

	protected function tearDown(): void {
		if ( isset( $GLOBALS['__ltms_saved_wpdb'] ) ) {
			$GLOBALS['wpdb'] = $GLOBALS['__ltms_saved_wpdb'];
		}
		parent::tearDown();
	}

	/**
	 * Order mock sobre el stub WC_Order del bootstrap: absorbed cost de
	 * Aveonline y SIN shipping methods (CASO A del ledger).
	 */
	private function make_order(): \WC_Order {
		return new class extends \WC_Order {
			public function get_id(): int { return 55; }
			public function get_meta( string $key, bool $single = true ): mixed {
				$map = [
					'_ltms_absorbed_shipping_cost'     => 15000.0,
					'_ltms_absorbed_shipping_provider' => 'aveonline',
					'_ltms_vendor_id'                  => 7,
				];
				return $map[ $key ] ?? '';
			}
			public function get_shipping_methods(): array { return []; }
			public function get_shipping_total(): float { return 0.0; }
			public function get_shipping_tax(): float { return 0.0; }
			public function get_currency(): string { return 'COP'; }
		};
	}

	public function test_absorbed_payer_defaults_to_vendor(): void {
		$this->assertSame( 'vendor', \LTMS_Shipping_Cost_Ledger::absorbed_payer(), 'Default retrocompatible: el vendor absorbe.' );
	}

	public function test_absorbed_payer_reads_platform_config(): void {
		$this->mock_options( [ 'ltms_shipping_absorbed_payer' => 'platform' ] );
		$this->assertSame( 'platform', \LTMS_Shipping_Cost_Ledger::absorbed_payer() );
	}

	public function test_absorbed_payer_invalid_value_falls_back_to_vendor(): void {
		$this->mock_options( [ 'ltms_shipping_absorbed_payer' => 'nadie' ] );
		$this->assertSame( 'vendor', \LTMS_Shipping_Cost_Ledger::absorbed_payer(), 'Valores inválidos caen a vendor (retrocompatible).' );
	}

	public function test_vendor_mode_records_vendor_charged(): void {
		$this->mock_options( [ 'ltms_shipping_absorbed_payer' => 'vendor' ] );
		\LTMS_Shipping_Cost_Ledger::record_shipping_entry( $this->make_order() );

		$this->assertCount( 1, $this->inserts, 'CASO A: un entry por pedido sin shipping lines.' );
		$this->assertSame( 'wp_lt_shipping_cost_ledger', $this->inserts[0]['table'] );
		$this->assertSame( 15000.0, (float) $this->inserts[0]['data']['vendor_charged'], 'Modo vendor: el costo se carga al vendor.' );
		$this->assertSame( 15000.0, (float) $this->inserts[0]['data']['quote_cost'], 'quote_cost conserva el costo real.' );
		$this->assertSame( 'aveonline', $this->inserts[0]['data']['carrier'], 'El carrier se resuelve del provider absorbido.' );
	}

	public function test_platform_mode_records_zero_vendor_charge_but_keeps_quote_cost(): void {
		// Modelo "Lo Tengo paga el carrier": vendor_charged=0 SIN perder el
		// costo real del quote (necesario para conciliar contra la factura).
		$this->mock_options( [ 'ltms_shipping_absorbed_payer' => 'platform' ] );
		\LTMS_Shipping_Cost_Ledger::record_shipping_entry( $this->make_order() );

		$this->assertCount( 1, $this->inserts );
		$this->assertSame( 0.0, (float) $this->inserts[0]['data']['vendor_charged'], 'Modo platform: SIN débito al vendor.' );
		$this->assertSame( 15000.0, (float) $this->inserts[0]['data']['quote_cost'], 'Modo platform: quote_cost conserva el costo real para la conciliación.' );
		$this->assertSame( 'aveonline', $this->inserts[0]['data']['carrier'] );
	}
}
