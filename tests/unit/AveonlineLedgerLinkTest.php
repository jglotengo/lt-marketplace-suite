<?php
/**
 * AveonlineLedgerLinkTest — AVE-LEDGER-001 (AUDIT-SHIPPING-AVE-2026-12-28).
 *
 * Verifica el eslabón entre la creación de guías Aveonline y el Shipping
 * Cost Ledger: al generar una guía desde el dashboard, el hook
 * `ltms_shipment_created` debe dispararse con (order_id, tracking, 'aveonline')
 * para que el ledger pase de 'quoted' a 'shipped' con tracking number y la
 * conciliación 1:1 contra la factura de Aveonline (match por guía) funcione.
 *
 * Antes de este fix SOLO el split Deprisa disparaba el hook — las guías
 * Aveonline quedaban en 'quoted' sin tracking y el match por guía de
 * `match_invoice_line_to_ledger()` se degradaba.
 *
 * @package LTMS\Tests\Unit
 * @group   aveonline
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-aveonline-guias.php';

final class AveonlineLedgerLinkTest extends \LTMS\Tests\Unit\LTMS_Unit_Test_Case {

	private array $fired = [];

	protected function setUp(): void {
		parent::setUp();

		$this->fired = [];
		Functions\when( 'do_action' )->alias( function( string $hook, ...$args ) {
			$this->fired[] = [ 'hook' => $hook, 'args' => $args ];
		} );
	}

	public function test_notify_shipment_created_fires_hook_with_aveonline_carrier(): void {
		\LTMS_Business_Aveonline_Guias::notify_shipment_created( 123, 'AVE-999' );

		$this->assertCount( 1, $this->fired, 'El hook ltms_shipment_created debe dispararse exactamente una vez.' );
		$this->assertSame( 'ltms_shipment_created', $this->fired[0]['hook'] );
		$this->assertSame( [ 123, 'AVE-999', 'aveonline' ], $this->fired[0]['args'], 'Contrato: (order_id, tracking, aveonline) — mismo que el split Deprisa.' );
	}

	public function test_notify_shipment_created_skips_when_no_order(): void {
		\LTMS_Business_Aveonline_Guias::notify_shipment_created( 0, 'AVE-999' );

		$this->assertSame( [], $this->fired, 'Guía sin pedido no debe notificar al ledger (vendor directo sin order).' );
	}

	public function test_notify_shipment_created_skips_when_no_tracking(): void {
		\LTMS_Business_Aveonline_Guias::notify_shipment_created( 123, '' );

		$this->assertSame( [], $this->fired, 'Sin tracking number no debe notificar (el match del ledger requiere la guía).' );
	}

	public function test_ajax_generar_guia_calls_notify(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-aveonline-guias.php' );
		$pos = strpos( $src, 'public static function ajax_generar_guia(' );
		$this->assertNotFalse( $pos, 'ajax_generar_guia debe existir.' );
		$end = strpos( $src, 'public static function ajax_mis_guias(', $pos );
		$this->assertNotFalse( $end );
		$block = substr( $src, $pos, $end - $pos );

		$this->assertStringContainsString(
			'self::notify_shipment_created(',
			$block,
			'AVE-LEDGER-001: la generación de guía debe notificar al ledger (entry quoted → shipped con tracking).'
		);
		$this->assertStringContainsString(
			"'aveonline'",
			$block,
			'AVE-LEDGER-001: el carrier notificado debe ser aveonline.'
		);
	}
}
