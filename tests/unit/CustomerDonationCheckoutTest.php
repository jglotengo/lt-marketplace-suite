<?php
/**
 * CustomerDonationCheckoutTest — DON-EXTRA-001 (AUDIT-COMPRADOR-E2E-2026-12-19, Opción A)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) la implementación de la
 * donación extra del comprador en checkout:
 *
 * 1. La clase existe y está registrada en el kernel (enterprise block).
 * 2. El gate usa las DOS claves de config: motor de donaciones habilitado +
 *    opt-in del comprador (ltms_donation_customer_opt_in, ya existente en
 *    settings con whitelist).
 * 3. El monto es clampeado server-side ([0, ltms_donation_extra_max]) — el
 *    comprador no puede pagar/donar un monto distinto al clampeado.
 * 4. El fee es no-taxable (las donaciones no llevan IVA) con label de la
 *    fundación.
 * 5. La meta `_ltms_customer_donation_extra` se persiste en
 *    woocommerce_checkout_create_order — el donation-manager ya la lee
 *    (el consumidor existía, faltaba el productor).
 * 6. Patrón XCover FIX #3: POST presente = decisión explícita; sesión como
 *    fallback para AJAX updates, con sync.
 *
 * @covers LTMS_Customer_Donation_Checkout
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Customer_Donation_Checkout
 */
class CustomerDonationCheckoutTest extends TestCase {

	private const CLASS_PATH  = '/includes/business/class-ltms-customer-donation-checkout.php';
	private const KERNEL_PATH = '/includes/core/class-ltms-kernel.php';

	private function class_source(): string {
		$path = dirname( __DIR__, 2 ) . self::CLASS_PATH;
		$this->assertFileExists( $path, 'LTMS_Customer_Donation_Checkout debe existir.' );
		return (string) file_get_contents( $path );
	}

	/** @test */
	public function test_class_is_registered_in_kernel(): void {
		$src = file_get_contents( dirname( __DIR__, 2 ) . self::KERNEL_PATH );

		$this->assertStringContainsString(
			"LTMS_Customer_Donation_Checkout",
			$src,
			'El kernel debe registrar la clase (enterprise block, patrón XCover).'
		);
	}

	/** @test */
	public function test_gate_requires_donations_enabled_and_opt_in(): void {
		$src = $this->class_source();

		$this->assertStringContainsString(
			"ltms_donation_enabled', 'no' ) === 'yes'",
			$src,
			'El motor de donaciones debe estar habilitado.'
		);
		$this->assertStringContainsString(
			"ltms_donation_customer_opt_in', 'no' ) === 'yes'",
			$src,
			'El opt-in del comprador debe estar habilitado por el admin (clave ya existente en settings).'
		);
	}

	/** @test */
	public function test_amount_is_clamped_server_side(): void {
		$src = $this->class_source();

		$this->assertStringContainsString(
			'min( $amount, self::get_max_amount() )',
			$src,
			'El monto debe clampearse al máximo configurado (anti-spoofing).'
		);
		$this->assertStringContainsString(
			'ltms_donation_extra_max',
			$src,
			'El máximo debe ser configurable vía option.'
		);
		$this->assertStringContainsString(
			"\$amount < 0",
			$src,
			'Montos negativos deben ir a 0 (el calculador también clampea, defensa en profundidad).'
		);
	}

	/** @test */
	public function test_fee_is_non_taxable_with_foundation_label(): void {
		$src = $this->class_source();

		$this->assertStringContainsString(
			'add_fee(',
			$src,
			'La donación debe cobrarse como fee del carrito (el comprador la paga real).'
		);
		$this->assertStringContainsString(
			"ltms_donation_foundation_name",
			$src,
			'El label del fee debe incluir el nombre de la fundación (transparencia).'
		);
		$this->assertStringContainsString(
			"\$amount,\n\t\t\tfalse",
			$src,
			'El fee debe ser no-taxable (las donaciones no llevan IVA).'
		);
	}

	/** @test */
	public function test_meta_persisted_at_checkout_create_order(): void {
		$src = $this->class_source();

		$this->assertStringContainsString(
			'woocommerce_checkout_create_order',
			$src,
			'La meta debe persistirse en checkout_create_order.'
		);
		$this->assertStringContainsString(
			"_ltms_customer_donation_extra",
			$src,
			'DV: la meta es la que lee LTMS_Donation_Manager::on_order_paid (el consumidor existía, faltaba el productor).'
		);
	}

	/** @test */
	public function test_session_sync_pattern_xcover(): void {
		$src = $this->class_source();

		$this->assertStringContainsString(
			'WC()->session->set( self::SESSION_KEY',
			$src,
			'Session sync cuando hay POST (patrón XCover FIX #3).'
		);
		$this->assertStringContainsString(
			'WC()->session->get( self::SESSION_KEY',
			$src,
			'Fallback a sesión para AJAX updates sin POST.'
		);
	}

	/** @test */
	public function test_fee_hook_guards_admin_and_session(): void {
		$src = $this->class_source();

		$this->assertStringContainsString(
			"is_admin() && ! defined( 'DOING_AJAX' )",
			$src,
			'El fee hook debe guard de admin (patrón WC).'
		);
		$this->assertStringContainsString(
			'! WC()->session',
			$src,
			'El fee hook debe guard de sesión disponible.'
		);
	}
}
