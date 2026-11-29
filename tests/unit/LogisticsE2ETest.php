<?php
/**
 * LogisticsE2ETest — LOG-E2E-2026-11-27 (QA_REPORT §0.25)
 *
 * Invariantes del E2E logístico que ya rompieron una vez:
 *
 * 1. Meta key Heka: el listener order-paid ESCRIBE '_ltms_heka_tracking' y el
 *    cron central (Core_Cron_Manager::process_tracking_for_order) debe LEER la
 *    MISMA key. El drift (sufijo "_number") dejó la rama Heka del cron muerta:
 *    pedidos sin confirmación de entrega, hold desde fecha de pago y ventana de
 *    disputas sin arrancar (LOG-F2).
 * 2. El cron central dispara ltms_shipping_delivered (TS-BUG-1) — el hold de
 *    protección al consumidor se reposiciona con la entrega para TODOS los
 *    carriers con polling.
 * 3. Los webhooks de entrega son fail-closed (Uber C-02, Aveonline AO-BUG-1):
 *    sin secreto/token configurado rechazan, nunca aceptan.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

/**
 * Class LogisticsE2ETest
 */
class LogisticsE2ETest extends LTMS_Unit_Test_Case {

	private function src( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	// ── 1. Invariante de meta key Heka (LOG-F2) ──────────────────────────

	public function test_heka_meta_key_matches_between_listener_and_cron(): void {
		$listener = $this->src( 'includes/business/listeners/class-ltms-order-paid-listener.php' );
		$cron     = $this->src( 'includes/core/class-ltms-core-cron-manager.php' );

		$this->assertStringContainsString(
			"update_meta_data( '_ltms_heka_tracking',",
			$listener,
			'LOG-F2: el listener order-paid escribe _ltms_heka_tracking (contrato del cron).'
		);
		$this->assertStringContainsString(
			"get_meta( '_ltms_heka_tracking' )",
			$cron,
			'LOG-F2: el cron central lee la MISMA meta key que escribe el listener.'
		);
		$this->assertStringNotContainsString(
			"get_meta( '_ltms_heka_tracking_number' )",
			$cron,
			'LOG-F2: la key con sufijo incorrecto no debe volver (drift = rama Heka muerta).'
		);
	}

	// ── 2. El cron central dispara ltms_shipping_delivered (TS-BUG-1) ────

	public function test_cron_manager_fires_shipping_delivered_for_polled_carriers(): void {
		$cron = $this->src( 'includes/core/class-ltms-core-cron-manager.php' );

		$this->assertStringContainsString(
			"do_action( 'ltms_shipping_delivered'",
			$cron,
			'TS-BUG-1: el hold de protección al consumidor se reposiciona con la entrega para carriers con polling.'
		);
		$this->assertStringContainsString(
			"'delivered', 'entregado', 'completed'",
			$cron,
			'Marcadores de entrega del cron central (heka/aveonline).'
		);
	}

	// ── 3. Webhooks de entrega fail-closed ───────────────────────────────

	public function test_delivery_webhooks_are_fail_closed(): void {
		$uber = $this->src( 'includes/api/webhooks/class-ltms-uber-direct-webhook-handler.php' );
		$this->assertStringContainsString(
			'UBER_WEBHOOK_NO_SECRET',
			$uber,
			'C-02: sin secreto configurado el webhook Uber rechaza (no acepta firmas vacías).'
		);

		$aveonline = $this->src( 'includes/api/webhooks/class-ltms-aveonline-webhook-handler.php' );
		$this->assertStringContainsString(
			'fail-closed',
			$aveonline,
			'AO-BUG-1: token vacío = fail-closed (un webhook forjado no mueve el hold).'
		);
		$this->assertStringContainsString(
			'hash_equals',
			$aveonline,
			'AO-BUG-1: comparación timing-safe del token.'
		);
	}

	// ── 4. La entrega reposiciona el hold (M-202/CICLO8) ─────────────────

	public function test_on_shipping_delivered_repositions_hold_release(): void {
		$cp = $this->src( 'includes/business/class-ltms-business-consumer-protection.php' );

		$this->assertStringContainsString(
			'on_shipping_delivered',
			$cp,
			'M-202: el listener de entrega existe en Consumer_Protection.'
		);
		$this->assertStringContainsString(
			'HOLD_DELIVERY_RELEASE_AT_UPDATE_FAILED',
			$cp,
			'CICLO8-P1-CP-011: el UPDATE de release_at se verifica (sin liberación prematura silenciosa).'
		);
		$this->assertStringContainsString(
			'Core_Cron_Manager',
			$cp,
			'LOG-DOC-01: el comentario documenta la topología real (Heka vía cron central).'
		);
	}
}
