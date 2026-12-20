<?php
/**
 * DisputeDebitClawbackTest — DQ-001/DQ-002 (AUDIT-DISPUTAS-E2E-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) el débito del vendor en
 * approve_dispute():
 *
 * 1. DQ-001: el débito usa la MONEDA DEL PEDIDO (OS-BUG-2 acreditó la wallet
 *    en order currency — antes pasaba '' = config currency y en pedidos
 *    multi-moneda debitaba la wallet equivocada o fallaba por mismatch).
 * 2. DQ-002: si el débito falla por saldo insuficiente (vendor ya retiró),
 *    se reintenta como CLAWBACK con saldo negativo (misma decisión POST-01
 *    que aplican RefundReversal y los payouts) — antes la plataforma absorbía
 *    el 100% con solo un log crítico.
 * 3. El retry de clawback usa el MISMO idempotency key (el primer intento
 *    falló y no creó tx — no hay riesgo de doble débito).
 * 4. Si el clawback también falla (floor/frozen), queda el crítico
 *    DISPUTE_DEBIT_FAILED para reconciliación manual (plataforma absorbe).
 *
 * @covers LTMS_Business_Consumer_Protection
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Business_Consumer_Protection
 */
class DisputeDebitClawbackTest extends TestCase {

	private const CP_PATH = '/includes/business/class-ltms-business-consumer-protection.php';

	private function approve_block(): string {
		$path  = dirname( __DIR__, 2 ) . self::CP_PATH;
		$this->assertFileExists( $path );
		$src   = (string) file_get_contents( $path );
		$pos   = strpos( $src, 'public static function approve_dispute(' );
		$this->assertNotFalse( $pos, 'approve_dispute debe existir.' );
		$end   = strpos( $src, 'public static function reject_dispute(', $pos );
		$this->assertNotFalse( $end, 'reject_dispute debe existir después de approve_dispute.' );
		return substr( $src, $pos, $end - $pos );
	}

	/** @test */
	public function test_debit_uses_order_currency_not_config_default(): void {
		$block = $this->approve_block();

		$this->assertStringContainsString(
			'(string) $order->get_currency(),',
			$block,
			'DQ-001: el débito debe usar la moneda del pedido (OS-BUG-2 acreditó en order currency).'
		);
		$this->assertStringNotContainsString(
			"$"."order_id,\n                        '',",
			$block,
			'No debe pasar currency vacía (config default) en el débito de disputa.'
		);
	}

	/** @test */
	public function test_insufficient_balance_falls_back_to_clawback(): void {
		$block = $this->approve_block();

		$this->assertStringContainsString(
			'LTMS_Business_Wallet::debit_clawback(',
			$block,
			'DQ-002: saldo insuficiente (vendor ya retiró) debe reintentar como clawback con saldo negativo (POST-01).'
		);
		$this->assertStringContainsString(
			'DISPUTE_DEBIT_CLAWBACK',
			$block,
			'El clawback aplicado debe loguearse como warning (trazabilidad).'
		);
	}

	/** @test */
	public function test_clawback_retry_shares_idempotency_key(): void {
		$block = $this->approve_block();

		$first_count  = substr_count( $block, "sprintf( 'cp_dispute_debit_d%d_v%d', \$dispute_id, \$v_id )" );
		$this->assertGreaterThanOrEqual(
			2,
			$first_count,
			'El clawback retry debe usar el MISMO idempotency key que el débito directo (el primer intento falló y no creó tx).'
		);
	}

	/** @test */
	public function test_double_failure_keeps_critical_manual_reconciliation(): void {
		$block = $this->approve_block();

		$this->assertStringContainsString(
			'DISPUTE_DEBIT_FAILED',
			$block,
			'Si débito y clawback fallan, el crítico DISPUTE_DEBIT_FAILED debe quedar (plataforma absorbe + reconciliación manual).'
		);
		$this->assertStringContainsString(
			'clawback_error',
			$block,
			'El contexto del crítico debe incluir el error del clawback para diagnóstico.'
		);
	}

	/** @test */
	public function test_post01_marker_and_refund_flow_preserved(): void {
		$block = $this->approve_block();

		// POST-01: marcador anti-doble-débito del listener de refund.
		$this->assertStringContainsString(
			"_ltms_dispute_debited_vendors",
			$block,
			'El marcador POST-01 anti-doble-débito debe seguir presente.'
		);
		// El refund al cliente va DESPUÉS de los débitos (RE-AUDIT P0).
		$this->assertStringContainsString(
			'wc_create_refund',
			$block,
			'El refund al cliente debe seguir presente.'
		);
		$this->assertStringContainsString(
			'DISPUTE_REFUND_FAILED',
			$block,
			'La verificación del refund (RE-AUDIT P0) debe seguir presente.'
		);
	}
}
