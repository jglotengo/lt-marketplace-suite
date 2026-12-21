<?php
/**
 * BundleActionDispatchTest — BX-001 (AUDIT-COMPRADOR-E2E-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) la resolución del conflicto de
 * doble registro en la acción AJAX ltms_add_bundle_to_cart:
 *
 * 1. BX-001: solo UNA clase registra la acción (Product_Bundles) — el
 *    registro duplicado de Checkout_Handler fue eliminado (su callback corría
 *    primero en algunos load orders y mataba el otro flujo con wp_die).
 * 2. Product_Bundles despacha por payload: bundle_id → flujo bundle canónico;
 *    product_ids sin bundle_id → delegación a
 *    LTMS_Frontend_Checkout_Handler::ajax_add_bundle_to_cart() (flujo
 *    Plaza Viva UX-FAKE-3).
 * 3. Ambos flujos JS existen y siguen posteando a la misma acción.
 * 4. La delegación preserva el ux_nonce check del handler delegado.
 *
 * @covers LTMS_Product_Bundles
 * @covers LTMS_Frontend_Checkout_Handler
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Product_Bundles
 * @covers LTMS_Frontend_Checkout_Handler
 */
class BundleActionDispatchTest extends TestCase {

	private const BUNDLES_PATH  = '/includes/business/class-ltms-product-bundles.php';
	private const CHECKOUT_PATH = '/includes/frontend/class-ltms-frontend-checkout-handler.php';

	/** @test */
	public function test_only_product_bundles_registers_the_action(): void {
		$bundles  = (string) file_get_contents( dirname( __DIR__, 2 ) . self::BUNDLES_PATH );
		$checkout = (string) file_get_contents( dirname( __DIR__, 2 ) . self::CHECKOUT_PATH );

		$bundles_reg  = preg_match_all( "/add_action\(\s*'wp_ajax.*ltms_add_bundle_to_cart'/", $bundles );
		$checkout_reg = preg_match_all( "/add_action\(\s*'wp_ajax.*ltms_add_bundle_to_cart'/", $checkout );

		$this->assertGreaterThanOrEqual( 2, $bundles_reg, 'Product_Bundles debe registrar auth + nopriv (canónico).' );
		$this->assertSame(
			0,
			$checkout_reg,
			'BX-001: Checkout_Handler NO debe registrar la acción (duplicado que mataba el flujo UX con wp_die del callback de Product_Bundles).'
		);
	}

	/** @test */
	public function test_product_bundles_dispatches_ux_payload_to_checkout_handler(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . self::BUNDLES_PATH );

		$pos = strpos( $src, 'public static function ajax_add_bundle_to_cart(' );
		$this->assertNotFalse( $pos, 'El callback debe existir.' );
		$block = substr( $src, $pos, 2500 );

		$this->assertStringContainsString(
			"empty( \$_POST['bundle_id'] ) && ! empty( \$_POST['product_ids'] )",
			$block,
			'BX-001: despacho por payload (product_ids sin bundle_id = flujo UX).'
		);
		$this->assertStringContainsString(
			'LTMS_Frontend_Checkout_Handler::ajax_add_bundle_to_cart()',
			$block,
			'La delegación debe invocar el handler canónico del flujo UX.'
		);
	}

	/** @test */
	public function test_checkout_handler_keeps_ux_nonce_validation(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . self::CHECKOUT_PATH );

		$pos = strpos( $src, 'public static function ajax_add_bundle_to_cart(' );
		$this->assertNotFalse( $pos, 'El handler delegado debe seguir existiendo.' );
		$block = substr( $src, $pos, 1500 );

		$this->assertStringContainsString(
			"check_ajax_referer( 'ltms_ux_nonce', 'nonce' )",
			$block,
			'El handler delegado debe validar su propio ux_nonce (el flujo UX envía ltmsUX.nonce).'
		);
		$this->assertStringContainsString(
			'product_ids',
			$block,
			'El handler delegado debe procesar product_ids (payload UX).'
		);
	}

	/** @test */
	public function test_both_js_flows_still_post_to_the_action(): void {
		// Ambos flujos JS viven y siguen apuntando a la acción unificada.
		$enhancements = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/ltms-product-enhancements.js' );
		$ux           = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/ltms-ux-enhancements.js' );

		$this->assertStringContainsString(
			"action: 'ltms_add_bundle_to_cart'",
			$enhancements,
			'Flujo bundle (product-enhancements) sigue posteando a la acción.'
		);
		$this->assertStringContainsString(
			"action: 'ltms_add_bundle_to_cart'",
			$ux,
			'Flujo UX (ux-enhancements UX-FAKE-3) sigue posteando a la acción.'
		);
	}

	/** @test */
	public function test_bundle_nonce_validation_preserved(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . self::BUNDLES_PATH );

		$this->assertStringContainsString(
			"wp_verify_nonce( \$nonce, 'ltms_bundle_' . \$bundle_id )",
			$src,
			'El flujo bundle canónico debe conservar su validación de nonce.'
		);
	}
}
