<?php
/**
 * RediCommissionRecordTest — RD-E1 (AUDIT-REFERIDOS-E2E→REDI-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) que record_redi_commission()
 * verifique el resultado del INSERT en lt_redi_commissions:
 *
 * 1. RD-E1: el INSERT se captura y se verifica — fallo silencioso dejaba
 *    wallets acreditadas sin fila (dashboard/reportes pierden la comisión y
 *    el idempotency check de process_item permitiría doble crédito en retry
 *    tras schema drift, incidente real documentado en TRIB-007).
 * 2. El crítico incluye SQL de reconciliación manual (patrón MG-001).
 * 3. Regresiones preservadas: FASE5 P0 idempotencia por order_item_id,
 *    RD-3 anti-comisión-circular (self-purchase), TRIB-001R tipo fiscal del
 *    producto origen, fallback de withholding (TRIB-E2E-2026-12-09-03).
 *
 * @covers LTMS_Business_Redi_Order_Split
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Business_Redi_Order_Split
 */
class RediCommissionRecordTest extends TestCase {

	private const SPLIT_PATH = '/includes/business/class-ltms-business-redi-order-split.php';

	private function split_source(): string {
		$path = dirname( __DIR__, 2 ) . self::SPLIT_PATH;
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	private function record_block( string $src ): string {
		$pos = strpos( $src, 'private static function record_redi_commission(' );
		$this->assertNotFalse( $pos, 'record_redi_commission debe existir.' );
		$end = strpos( $src, 'private static function get_vendor_data(', $pos );
		$this->assertNotFalse( $end, 'get_vendor_data debe existir después de record_redi_commission.' );
		return substr( $src, $pos, $end - $pos );
	}

	/** @test */
	public function test_insert_result_is_captured_and_verified(): void {
		$block = $this->record_block( $this->split_source() );

		$this->assertStringContainsString(
			'$inserted = $wpdb->insert(',
			$block,
			'RD-E1: el INSERT debe capturar su resultado (antes fallaba en silencio).'
		);
		$this->assertStringContainsString(
			'REDI_COMMISSION_RECORD_FAILED',
			$block,
			'RD-E1: fallo del INSERT debe loguearse crítico con SQL de reconciliación.'
		);
		$this->assertStringContainsString(
			'reconciliación manual',
			$block,
			'El crítico debe incluir SQL de reconciliación manual (patrón MG-001).'
		);
	}

	/** @test */
	public function test_idempotency_check_by_order_item_id_preserved(): void {
		$src = $this->split_source();

		$this->assertStringContainsString(
			'lt_redi_commissions WHERE order_id = %d AND order_item_id = %d LIMIT 1',
			$src,
			'FASE5 P0: idempotencia por (order_id, order_item_id) debe seguir presente.'
		);
		$this->assertStringContainsString(
			'REDI_SPLIT_SKIP_DUPLICATE',
			$src,
			'El skip idempotente debe loguearse.'
		);
	}

	/** @test */
	public function test_anti_circular_and_tax_guards_preserved(): void {
		$src = $this->split_source();

		$this->assertStringContainsString(
			'REDI_CIRCULAR_PURCHASE_BLOCKED',
			$src,
			'RD-3: self-purchase del reseller debe seguir bloqueado.'
		);
		$this->assertStringContainsString(
			'REDI_TAX_CALC_FAILED',
			$src,
			'Fallback de withholding (TRIB-E2E-2026-12-09-03) debe seguir presente.'
		);
		$this->assertStringContainsString(
			'REDI_NO_ACTIVE_AGREEMENT',
			$src,
			'RD-1: acuerdo inactivo se registra sin bloquear el pago al origin.'
		);
	}
}
