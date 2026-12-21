<?php
/**
 * VendorOrderCancellationTest — DQ-003 (AUDIT-VENDOR-ORDERS-E2E-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) el cierre del hueco de
 * cancelación de pedidos pagados por el vendor:
 *
 * 1. DQ-003: el hook woocommerce_order_status_cancelled congela los holds de
 *    pedidos PAGADOS — antes el vendor cancelaba su pedido pagado desde su
 *    panel y su hold quedaba 'held': el cron release_eligible_holds lo
 *    liberaba y retiraba la comisión de un pedido cancelado.
 * 2. El guard solo aplica a pedidos pagados con vendor_net > 0 (pre-pago no
 *    tiene nada que congelar).
 * 3. Reversión de ReDi en cancelación preservada (ya existía).
 * 4. El panel del vendor ya bloqueaba processing/completed sobre impagos
 *    online (AUDIT-FUNNEL-POST-05) y las transiciones tienen whitelist.
 *
 * @covers LTMS_Business_Consumer_Protection
 * @covers LTMS_Dashboard_Logic
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Business_Consumer_Protection
 * @covers LTMS_Dashboard_Logic
 */
class VendorOrderCancellationTest extends TestCase {

	private const CP_PATH       = '/includes/business/class-ltms-business-consumer-protection.php';
	private const DASHBOARD_PATH = '/includes/frontend/class-ltms-dashboard-logic.php';

	/** @test */
	public function test_cancelled_paid_order_freezes_holds(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . self::CP_PATH );

		$this->assertStringContainsString(
			"add_action( 'woocommerce_order_status_cancelled', [ self::class, 'freeze_holds_on_cancelled_paid_order' ]",
			$src,
			'DQ-003: el hook de cancelación debe estar registrado en Consumer_Protection.'
		);
		$this->assertStringContainsString(
			'freeze_holds_on_cancelled_paid_order',
			$src,
			'El método de freeze debe existir.'
		);
		$this->assertStringContainsString(
			'HOLDS_FROZEN_ORDER_CANCELLED',
			$src,
			'El freeze debe loguearse crítico con instrucciones para el admin.'
		);
	}

	/** @test */
	public function test_freeze_guard_only_paid_orders_with_vendor_net(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . self::CP_PATH );

		$pos = strpos( $src, 'freeze_holds_on_cancelled_paid_order( int $order_id' );
		$this->assertNotFalse( $pos, 'El método debe existir.' );
		$block = substr( $src, $pos, 2500 );

		$this->assertStringContainsString(
			'! $order->is_paid()',
			$block,
			'Solo pedidos pagados (cancelación pre-pago no tiene nada que congelar).'
		);
		$this->assertStringContainsString(
			"_ltms_vendor_net",
			$block,
			'El guard usa _ltms_vendor_net (split ya acreditado, escrito post-COMMIT).'
		);
		$this->assertStringContainsString(
			"freeze_hold_for_dispute( \$order_id, 'order_cancelled' )",
			$block,
			'El freeze usa la maquinaria de disputas existente (reason order_cancelled).'
		);
	}

	/** @test */
	public function test_vendor_cancel_transitions_and_unpaid_guard_preserved(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . self::DASHBOARD_PATH );

		// AUDIT-FUNNEL-POST-05: vendor no puede marcar processing/completed
		// sobre pedidos impagos online.
		$this->assertStringContainsString(
			"No puedes marcar como en proceso o completado un pedido que aún no ha sido pagado",
			$src,
			'El guard de impagos (AUDIT-FUNNEL-POST-05) debe seguir presente.'
		);
		// Whitelist de transiciones (pending/on-hold/processing → completed/cancelled).
		$this->assertStringContainsString(
			'get_allowed_status_transitions',
			$src,
			'La whitelist de transiciones debe seguir presente.'
		);
		// Ownership: vendor solo sus pedidos (o ReDi origin).
		$this->assertStringContainsString(
			'_ltms_redi_origin_vendor_id',
			$src,
			'El ownership debe cubrir ReDi origin (GAP-7).'
		);
	}

	/** @test */
	public function test_redi_cancellation_reversal_preserved(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/listeners/class-ltms-redi-order-listener.php' );

		$this->assertStringContainsString(
			"add_action( 'woocommerce_order_status_cancelled', [ __CLASS__, 'on_order_cancelled' ], 10 );",
			$src,
			'La reversión ReDi en cancelación debe seguir presente (origin + reseller holds).'
		);
	}
}
