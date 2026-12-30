<?php
/**
 * AveonlineWalletCentralTest — AVW-001 (Opción A: wallet central Aveonline).
 *
 * Aveonline opera con wallet PREPAGA a nivel de empresa y NO expone endpoint
 * público de saldo (desarrolladores.aveonline.co/docs/guias/recaudo-y-billetera
 * — "Esta receta no proporciona un endpoint público de billetera"). Decisión
 * de negocio confirmada por el owner: UNA sola wallet central de la plataforma
 * — todas las guías se cobran al idagente global, ignorando el agente por
 * vendedor aunque exista meta `_ltms_aveonline_idagente`.
 *
 * Config: opción `ltms_aveonline_wallet_central` = 'yes' (default 'no',
 * retrocompatible con el fallback por-vendedor).
 *
 * @package LTMS\Tests\Unit
 * @group   aveonline
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-aveonline-agents.php';

final class AveonlineWalletCentralTest extends \LTMS\Tests\Unit\LTMS_Unit_Test_Case {

	protected function setUp(): void {
		parent::setUp();

		// Global de configuración presente (la wallet central existe).
		Functions\stubs( [
			'get_user_meta' => static fn( $id, $key = '', $single = false ) => $key === '_ltms_aveonline_idagente' ? 'VENDOR-AGENT-99' : '',
		] );
		$this->mock_options( [
			'ltms_aveonline_idagente'        => 'PLATFORM-AGENT-1',
			'ltms_aveonline_wallet_central'  => 'yes',
		] );
	}

	public function test_wallet_central_routes_all_guides_to_platform_agent(): void {
		$this->assertSame(
			'PLATFORM-AGENT-1',
			\LTMS_Business_Aveonline_Agents::get_vendor_idagente( 7 ),
			'AVW-001: con wallet central, la guía de un vendor CON agente propio se cobra igual a la wallet de la plataforma.'
		);
		$this->assertSame(
			'PLATFORM-AGENT-1',
			\LTMS_Business_Aveonline_Agents::get_vendor_idagente( null ),
			'AVW-001: null (sin vendor) también usa la wallet central.'
		);
	}

	public function test_vendor_agent_used_when_wallet_central_disabled(): void {
		$this->mock_options( [
			'ltms_aveonline_idagente'       => 'PLATFORM-AGENT-1',
			'ltms_aveonline_wallet_central' => 'no',
		] );

		$this->assertSame(
			'VENDOR-AGENT-99',
			\LTMS_Business_Aveonline_Agents::get_vendor_idagente( 7 ),
			'Comportamiento retrocompatible: sin wallet central, el agente del vendor tiene prioridad.'
		);
	}

	public function test_vendor_without_agent_falls_back_to_platform(): void {
		Functions\stubs( [
			'get_user_meta' => static fn( $id, $key = '', $single = false ) => '',
		] );
		$this->mock_options( [
			'ltms_aveonline_idagente'       => 'PLATFORM-AGENT-1',
			'ltms_aveonline_wallet_central' => 'no',
		] );

		$this->assertSame(
			'PLATFORM-AGENT-1',
			\LTMS_Business_Aveonline_Agents::get_vendor_idagente( 7 ),
			'Fallback histórico: vendor sin agente → wallet de la plataforma.'
		);
	}
}
