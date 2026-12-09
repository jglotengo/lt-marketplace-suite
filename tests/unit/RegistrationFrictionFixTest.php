<?php
/**
 * RegistrationFrictionFixTest — REG-FRICTION-2026-12-08.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

final class RegistrationFrictionFixTest extends LTMS_Unit_Test_Case {

	private function path( string $relative ): string {
		return dirname( __DIR__, 2 ) . '/' . $relative;
	}

	private function invoke_validator( array $overrides = [] ): array {
		$data = [
			'first_name' => 'QA',
			'last_name' => 'Vendor',
			'email' => 'qa@example.test',
			'password' => 'StrongPass1',
			'confirm_pass' => 'StrongPass1',
			'phone' => '+573001112233',
			'store_name' => 'Tienda QA',
			'document_type' => 'CC',
			'document' => '123456789',
			'store_address' => 'Calle 1 # 1-1',
			'tax_regime' => 'responsable_iva',
			'terms_accepted' => true,
			'sagrilaft_accepted' => true,
			'vendor_country' => 'CO',
			'business_type' => 'physical',
		];
		$data = array_merge( $data, $overrides );
		$method = new \ReflectionMethod( \LTMS_Public_Auth_Handler::class, 'validate_registration' );
		$method->setAccessible( true );
		return $method->invoke( new \LTMS_Public_Auth_Handler(), $data );
	}

	public function test_document_type_is_required_in_backend(): void {
		$errors = $this->invoke_validator( [ 'document_type' => '' ] );
		$this->assertNotEmpty( $errors );
		$this->assertSame( 'document_type', $errors[0]['field'] );
		$this->assertSame( 'El tipo de documento es requerido.', $errors[0]['message'] );
	}

	public function test_document_type_whitelist_is_still_enforced(): void {
		$errors = $this->invoke_validator( [ 'document_type' => 'INVALID' ] );
		$this->assertNotEmpty( $errors );
		$this->assertSame( 'document_type', $errors[0]['field'] );
		$this->assertSame( 'Tipo de documento inválido.', $errors[0]['message'] );
	}

	public function test_go_to_page_does_not_clear_validation_notice(): void {
		$src = file_get_contents( $this->path( 'assets/js/ltms-login-register.js' ) );
		$start = strpos( $src, 'function goToPage(pageNum)' );
		$end = strpos( $src, '// Next button handler', $start );
		$body = substr( $src, $start, $end - $start );
		$this->assertStringNotContainsString( 'clearNotice();', $body, 'goToPage no debe borrar el aviso que submit acaba de crear.' );
		$this->assertStringContainsString( 'REG-FRICTION-2026-12-08', $body );
	}

	public function test_only_manual_next_back_clears_old_notice(): void {
		$src = file_get_contents( $this->path( 'assets/js/ltms-login-register.js' ) );
		$start = strpos( $src, '// Next button handler' );
		$body = substr( $src, $start, 1500 );
		$this->assertGreaterThanOrEqual( 2, substr_count( $body, 'clearNotice();' ), 'La limpieza debe ocurrir solo en next/back manual, no en goToPage.' );
	}

	public function test_registration_submit_uses_waf_fallback_and_null_guard(): void {
		$src = file_get_contents( $this->path( 'assets/js/ltms-login-register.js' ) );
		$this->assertStringContainsString( 'ltmsPostJson(registerUrls, formData)', $src );
		$this->assertStringContainsString( "registerUrls.push('/wp-admin/admin-ajax.php')", $src );
		$this->assertStringContainsString( 'if (!data)', $src, 'Debe existir guard para fallo total de red/WAF.' );
	}

	public function test_email_delivery_failure_is_explicit_in_backend(): void {
		$src = file_get_contents( $this->path( 'includes/frontend/class-ltms-public-auth-handler.php' ) );
		$this->assertStringContainsString( '$welcome_email_sent', $src );
		$this->assertStringContainsString( "'email_delivery_failed' => ! \$welcome_email_sent", $src );
		$this->assertStringContainsString( 'no pudimos enviar el correo de verificación', $src );
		$this->assertStringContainsString( 'return (bool) $sent;', $src );
	}

	public function test_email_failure_js_does_not_claim_email_arrived(): void {
		$src = file_get_contents( $this->path( 'assets/js/ltms-login-register.js' ) );
		$this->assertStringContainsString( 'data.data.email_delivery_failed', $src );
		$this->assertStringContainsString( "showNotice('<strong>' + data.data.message + '</strong>', 'error')", $src );
	}

	public function test_minified_js_contains_friction_fixes(): void {
		$min = file_get_contents( $this->path( 'assets/js/ltms-login-register.min.js' ) );
		$this->assertStringContainsString( 'Error de conexión. Verifica tu internet e intenta de nuevo.', $min, 'El minificado debe conservar el guard de fallo total de red/WAF.' );
		$this->assertStringContainsString( 'email_delivery_failed', $min );
	}
}
