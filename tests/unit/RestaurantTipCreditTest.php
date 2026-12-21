<?php
/**
 * RestaurantTipCreditTest — DQ-004 (AUDIT-RESTAURANTE-E2E-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) que la propina del comprador
 * se acredite a la wallet del restaurante:
 *
 * 1. DQ-004: el hook ltms_order_paid_after_split dispara credit_tip_to_vendor
 *    — antes el fee de propina era cobrado al comprador y absorbido por la
 *    plataforma (el UI promete "100% va al restaurante" pero no había código).
 * 2. El método extrae el fee 'Propina' de los fees del orden y reparte
 *    proporcionalmente al subtotal de cada restaurante.
 * 3. Idempotencia: key `tip_credit_o{order_id}_v{vendor_id}`.
 * 4. Edge case: tip sin restaurante en el pedido → plataforma absorbe con warning.
 * 5. El clamping del AJAX ([0, 50%]) y el nonce preservados.
 *
 * @covers LTMS_Restaurant_Compliance
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Restaurant_Compliance
 */
class RestaurantTipCreditTest extends TestCase {

	private const COMPLIANCE_PATH = '/includes/business/class-ltms-restaurant-compliance.php';

	private function compliance_source(): string {
		$path = dirname( __DIR__, 2 ) . self::COMPLIANCE_PATH;
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	/** @test */
	public function test_tip_credit_hooked_to_order_paid_after_split(): void {
		$src = $this->compliance_source();

		$this->assertStringContainsString(
			"add_action( 'ltms_order_paid_after_split', [ __CLASS__, 'credit_tip_to_vendor' ]",
			$src,
			'DQ-004: la propina debe acreditarse al restaurante en order paid (mismo momento que donaciones).'
		);
	}

	/** @test */
	public function test_tip_credit_extracts_fee_and_splits_proportionally(): void {
		$src = $this->compliance_source();

		$pos = strpos( $src, 'public static function credit_tip_to_vendor(' );
		$this->assertNotFalse( $pos, 'credit_tip_to_vendor debe existir.' );
		$block = substr( $src, $pos, 5000 );

		$this->assertStringContainsString(
			"str_starts_with( \$fee_name, 'Propina' )",
			$block,
			'El método debe extraer el fee de propina de los fees del orden.'
		);
		$this->assertStringContainsString(
			'$subtotal / $total_restaurant_subtotal',
			$block,
			'La propina debe repartirse proporcionalmente al subtotal de cada restaurante.'
		);
		$this->assertStringContainsString(
			'ltms_is_restaurant',
			$block,
			'Solo vendors con flag restaurante reciben propina.'
		);
	}

	/** @test */
	public function test_tip_credit_uses_idempotency_key_per_vendor(): void {
		$src = $this->compliance_source();

		$this->assertStringContainsString(
			"tip_credit_o%d_v%d",
			$src,
			'Idempotencia por (order_id, vendor_id) — re-procesamiento no duplica.'
		);
	}

	/** @test */
	public function test_tip_without_restaurant_absorbed_with_warning(): void {
		$src = $this->compliance_source();

		$this->assertStringContainsString(
			'TIP_NO_RESTAURANT_IN_ORDER',
			$src,
			'Tip sin restaurante en los items → plataforma absorbe con warning (trazabilidad).'
		);
	}

	/** @test */
	public function test_tip_credit_failure_logged_critical(): void {
		$src = $this->compliance_source();

		$this->assertStringContainsString(
			'TIP_CREDIT_FAILED',
			$src,
			'Fallo de crédito debe loguearse crítico.'
		);
	}

	/** @test */
	public function test_ajax_set_tip_clamp_and_nonce_preserved(): void {
		$src = $this->compliance_source();

		$this->assertStringContainsString(
			"check_ajax_referer( 'ltms_tip_nonce', 'nonce' )",
			$src,
			'El AJAX de propina debe verificar nonce.'
		);
		$this->assertStringContainsString(
			'min( 50, $pct )',
			$src,
			'El porcentaje de propina debe clampearse a máximo 50%.'
		);
		$this->assertStringContainsString(
			'max( 0,',
			$src,
			'El porcentaje de propina no puede ser negativo.'
		);
	}
}
