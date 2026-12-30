<?php
/**
 * ReturnPolicyTest — AUDIT-SHIPPING-AVE-2026-12-30 (modelo Mercado Libre).
 *
 * Verifica la clasificación de devoluciones por motivo → determinación
 * automática del pagador + porcentaje de devolución de comisión.
 *
 * Modelo Mercado Libre:
 *   - Arrepentimiento         → plataforma absorbe (NO afecta vendor)
 *   - Producto distinto       → vendor paga (incentivo a publicar honesto)
 *   - Producto defectuoso     → vendor paga
 *   - Daño del carrier        → disputa (carrier asume)
 *
 * @package LTMS\Tests\Unit
 * @group  shipping
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-return-policy.php';

final class ReturnPolicyTest extends \LTMS\Tests\Unit\LTMS_Unit_Test_Case {

	// ── Clasificación motivo → pagador ────────────────────────────────────

	public function test_remorse_payer_is_platform(): void {
		$this->assertSame(
			\LTMS_Business_Return_Policy::PAYER_PLATFORM,
			\LTMS_Business_Return_Policy::determine_payer( \LTMS_Business_Return_Policy::REASON_REMORSE ),
			'Modelo Mercado Libre: arrepentimiento lo absorbe la plataforma (costo de adquisición del cliente).'
		);
	}

	public function test_wrong_product_payer_is_vendor(): void {
		$this->assertSame(
			\LTMS_Business_Return_Policy::PAYER_VENDOR,
			\LTMS_Business_Return_Policy::determine_payer( \LTMS_Business_Return_Policy::REASON_WRONG_PRODUCT ),
			'Modelo Mercado Libre: producto distinto a lo publicado — el vendor paga (incentivo a publicar honesto).'
		);
	}

	public function test_defective_payer_is_vendor(): void {
		$this->assertSame(
			\LTMS_Business_Return_Policy::PAYER_VENDOR,
			\LTMS_Business_Return_Policy::determine_payer( \LTMS_Business_Return_Policy::REASON_DEFECTIVE ),
			'Modelo Mercado Libre: producto defectuoso — el vendor paga.'
		);
	}

	public function test_carrier_damage_payer_is_carrier(): void {
		$this->assertSame(
			\LTMS_Business_Return_Policy::PAYER_CARRIER,
			\LTMS_Business_Return_Policy::determine_payer( \LTMS_Business_Return_Policy::REASON_CARRIER_DAMAGE ),
			'Daño del carrier → disputa (el carrier asume el costo del retorno).'
		);
	}

	public function test_invalid_reason_defaults_to_vendor(): void {
		$this->assertSame(
			\LTMS_Business_Return_Policy::PAYER_VENDOR,
			\LTMS_Business_Return_Policy::determine_payer( 'razón_random' ),
			'Motivo inválido → default conservador (vendor paga).'
		);
	}

	// ── Comisión refund por motivo ─────────────────────────────────────────

	public function test_commission_refund_is_100_for_remorse(): void {
		$this->assertSame( 100, \LTMS_Business_Return_Policy::commission_refund_pct( \LTMS_Business_Return_Policy::REASON_REMORSE ) );
	}

	public function test_commission_refund_is_100_for_vendor_fault(): void {
		$this->assertSame( 100, \LTMS_Business_Return_Policy::commission_refund_pct( \LTMS_Business_Return_Policy::REASON_WRONG_PRODUCT ) );
		$this->assertSame( 100, \LTMS_Business_Return_Policy::commission_refund_pct( \LTMS_Business_Return_Policy::REASON_DEFECTIVE ) );
	}

	public function test_commission_refund_is_0_for_carrier_damage(): void {
		$this->assertSame( 0, \LTMS_Business_Return_Policy::commission_refund_pct( \LTMS_Business_Return_Policy::REASON_CARRIER_DAMAGE ),
			'Si el carrier dañó el producto, la plataforma no devuelve comisión — el carrier asume.' );
	}

	// ── Motivos válidos para el frontend ──────────────────────────────────

	public function test_valid_reasons_returns_four_options(): void {
		$reasons = \LTMS_Business_Return_Policy::valid_reasons();
		$this->assertCount( 4, $reasons );

		$values = array_column( $reasons, 'value' );
		$this->assertContains( 'remorse', $values );
		$this->assertContains( 'wrong_product', $values );
		$this->assertContains( 'defective', $values );
		$this->assertContains( 'carrier_damage', $values );

		foreach ( $reasons as $r ) {
			$this->assertArrayHasKey( 'label', $r );
			$this->assertNotEmpty( $r['label'] );
		}
	}
}
