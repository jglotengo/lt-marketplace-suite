<?php
/**
 * GoogleOAuthE2EIntegrityTest - Tests del ciclo AUDIT-GOOGLE-OAUTH-E2E-2026-12-22.
 *
 * Cubre los fixes sobre el flujo de login/registro con Google (LTMS_Google_OAuth):
 *   - GOAUTH-E2E-001 (P1): el botón Google renderizado en /mi-cuenta/ (hook
 *     woocommerce_login_form_start) enviaba nonce='' porque ltmsAuth NO se localiza
 *     en páginas de WooCommerce (solo en is_auth_page) y el fallback `ltms.nonce`
 *     no existe en ningún lado → check_ajax_referer respondía 403 → el botón
 *     fallaba siempre. Fix: pedir nonce fresco al endpoint nopriv ltms_auth_nonce
 *     (mismo patrón LOGIN-NONCE-FRESH) con fallback a ltmsAuth.nonce + .catch.
 *   - GOAUTH-E2E-002 (P2 seguridad): state anti-CSRF solo en transient global →
 *     login CSRF (el endpoint AJAX nopriv + nonce público permiten al atacante
 *     acuñar su propio state, iniciar OAuth con su cuenta e inducir a la víctima
 *     a abrir el callback → sesión de la víctima = cuenta del atacante). Fix:
 *     state ligado al navegador con cookie HttpOnly/Secure/SameSite=Lax +
 *     hash_equals() en el callback + limpieza de cookie/transient.
 *   - GOAUTH-E2E-003 (P2): el código de referido se pasaba a register_node() a
 *     mano y do_action('ltms_vendor_registered', $user_id) se disparaba SIN el
 *     código → TPTC creaba el afiliado con sponsor_code='' y el path divergía
 *     del canónico (auth handler pasa $referral_code al action). Fix: pasar
 *     $ref_code al action (Affiliates → link_to_sponsor).
 *   - GOAUTH-E2E-004 (P2): el bloque "Send welcome email" generaba el token pero
 *     NUNCA enviaba el correo (comentario decía "we send it here" sin wp_mail) →
 *     el vendor de Google no recibía la bienvenida. Fix: send_welcome_email()
 *     pasa a public static y se invoca DESPUÉS de ltms_vendor_registered (para
 *     que el email lea el ltms_referral_code canónico).
 *   - GOAUTH-E2E-005 (P3): update_user_meta ltms_referral_code con
 *     wp_generate_password(8,false) era código muerto (on_vendor_registered lo
 *     pisa con generate_unique_code). Fix: eliminado.
 *   - GOAUTH-E2E-006 (P2 legal): el registro nuevo vía Google loguea consentimiento
 *     terms_and_conditions + data_treatment=true sin aviso visible en el form de
 *     login. Fix: aviso "Al continuar con Google aceptas..." con links a Términos
 *     (ltms_terms_page_id) y Privacidad (ltms_privacy_page_id) junto al botón.
 *   - GOAUTH-E2E-007 (P2, RE-AUDITORÍA): expuesto por 004 — el email de
 *     bienvenida canónico asumía registro manual: pedía "Contraseña: la que
 *     registraste en el formulario" (la cuenta Google tiene user_pass aleatorio),
 *     asunto "Verifica tu cuenta" y "Sin verificar no podrás iniciar sesión"
 *     (el email ya está verificado por Google), y "Tu tienda "" ha sido creada"
 *     (ltms_store_name aún vacío hasta el wizard). Fix: send_welcome_email pasa
 *     is_google_sso (ltms_registration_method=google_oauth) + asunto condicional
 *     y el template adapta el copy.
 *
 * Tests source-based (file_get_contents + asserts), deterministas en UNIT_ONLY.
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

require_once __DIR__ . '/class-ltms-unit-test-case.php';

/**
 * @covers LTMS_Google_OAuth
 */
final class GoogleOAuthE2EIntegrityTest extends LTMS_Unit_Test_Case {

	private const OAUTH_PATH    = __DIR__ . '/../../includes/frontend/class-ltms-google-oauth.php';
	private const HANDLER_PATH  = __DIR__ . '/../../includes/frontend/class-ltms-public-auth-handler.php';
	private const TEMPLATE_PATH = __DIR__ . '/../../templates/emails/email-welcome-vendor.php';

	private function oauth_src(): string {
		$this->assertFileExists( self::OAUTH_PATH );
		return (string) file_get_contents( self::OAUTH_PATH );
	}

	private function handler_src(): string {
		$this->assertFileExists( self::HANDLER_PATH );
		return (string) file_get_contents( self::HANDLER_PATH );
	}

	private function template_src(): string {
		$this->assertFileExists( self::TEMPLATE_PATH );
		return (string) file_get_contents( self::TEMPLATE_PATH );
	}

	private function slice( string $src, string $from, string $to ): string {
		$start = strpos( $src, $from );
		$end   = strpos( $src, $to, (int) $start );
		$this->assertNotFalse( $start, "No se encontró '$from'." );
		$this->assertNotFalse( $end, "No se encontró '$to'." );
		return substr( $src, (int) $start, (int) $end - (int) $start );
	}

	// ── GOAUTH-E2E-001 (P1): nonce fresco para el botón (funciona en /mi-cuenta/) ──

	/**
	 * @test
	 */
	public function test_goauth_e2e_001_button_requests_fresh_auth_nonce(): void {
		$src = $this->oauth_src();
		$btn = $this->slice( $src, 'function render_google_button', 'function render_wc_google_button' );

		$this->assertStringContainsString(
			"'action=ltms_auth_nonce'",
			$btn,
			'GOAUTH-E2E-001: el JS del botón debe pedir nonce fresco a ltms_auth_nonce antes de redirigir.'
		);
		$this->assertStringContainsString(
			'fn.data.nonce',
			$btn,
			'GOAUTH-E2E-001: el JS debe usar el nonce devuelto por el endpoint.'
		);
		$this->assertStringContainsString(
			'btn.dataset.ajax',
			$btn,
			'GOAUTH-E2E-001: el botón debe usar su data-ajax (admin-ajax.php).'
		);
		$this->assertStringNotContainsString(
			'ltms.nonce',
			$src,
			'GOAUTH-E2E-001: el fallback `ltms.nonce` era dead code (ningún wp_localize_script usa el objeto ltms).'
		);

		// El endpoint nopriv que provee el nonce existe en el auth handler.
		$handler = $this->handler_src();
		$this->assertStringContainsString(
			'wp_ajax_nopriv_ltms_auth_nonce',
			$handler,
			'GOAUTH-E2E-001: ltms_auth_nonce debe estar registrado nopriv para guests en /mi-cuenta/.'
		);
	}

	/**
	 * @test
	 */
	public function test_goauth_e2e_001_redirect_handler_still_requires_auth_nonce(): void {
		$src = $this->oauth_src();
		$this->assertStringContainsString(
			"check_ajax_referer( 'ltms_auth_nonce', 'nonce' )",
			$src,
			'GOAUTH-E2E-001 no-regresión: ajax_redirect_to_google debe seguir verificando ltms_auth_nonce.'
		);
	}

	// ── GOAUTH-E2E-002 (P2): state ligado al navegador (anti login-CSRF) ──

	/**
	 * @test
	 */
	public function test_goauth_e2e_002_state_cookie_set_on_redirect(): void {
		$src   = $this->oauth_src();
		$block = $this->slice( $src, 'function ajax_redirect_to_google', 'function handle_callback' );

		$this->assertStringContainsString(
			"set_transient( self::STATE_META . '_' . \$state, 1, self::STATE_TTL )",
			$block,
			'GOAUTH-E2E-002: el state debe seguir guardado en transient.'
		);
		$this->assertStringContainsString(
			'self::set_state_cookie( $state );',
			$block,
			'GOAUTH-E2E-002: el state debe ligarse al navegador con una cookie.'
		);
	}

	/**
	 * @test
	 */
	public function test_goauth_e2e_002_state_cookie_is_http_only_secure_lax(): void {
		$src = $this->oauth_src();

		$this->assertStringContainsString(
			"private const STATE_COOKIE    = 'ltms_google_oauth_state';",
			$src,
			'GOAUTH-E2E-002: debe existir la constante STATE_COOKIE.'
		);
		$opts = $this->slice( $src, 'function state_cookie_options', 'function set_state_cookie' );
		$this->assertStringContainsString( "'httponly' => true", $opts, 'GOAUTH-E2E-002: la cookie de state debe ser HttpOnly.' );
		$this->assertStringContainsString( "'secure'   => is_ssl()", $opts, 'GOAUTH-E2E-002: la cookie de state debe ser Secure en HTTPS.' );
		$this->assertStringContainsString( "'samesite' => 'Lax'", $opts, 'GOAUTH-E2E-002: SameSite=Lax permite el redirect top-level de Google y bloquea cross-site POST.' );
	}

	/**
	 * @test
	 */
	public function test_goauth_e2e_002_callback_requires_cookie_state_match_before_exchange(): void {
		$src   = $this->oauth_src();
		$block = $this->slice( $src, 'function handle_callback', 'function exchange_code_for_token' );

		$hash_pos = strpos( $block, 'hash_equals( $cookie_state, $state )' );
		$exch_pos = strpos( $block, '$this->exchange_code_for_token( $code )' );

		$this->assertNotFalse( $hash_pos, 'GOAUTH-E2E-002: el callback debe validar la cookie contra el state con hash_equals.' );
		$this->assertNotFalse( $exch_pos, 'El callback debe seguir intercambiando el code por token.' );
		$this->assertLessThan(
			$exch_pos,
			$hash_pos,
			'GOAUTH-E2E-002: la validación de state/cookie debe ejecutarse ANTES de exchange_code_for_token().'
		);
		$this->assertStringContainsString(
			'get_transient( $transient_key )',
			$block,
			'GOAUTH-E2E-002: la validación por transient debe conservarse.'
		);
		$this->assertStringContainsString(
			'delete_transient( $transient_key );',
			$block,
			'GOAUTH-E2E-002: el state debe seguir siendo de un solo uso.'
		);
		$this->assertStringContainsString(
			'self::clear_state_cookie();',
			$block,
			'GOAUTH-E2E-002: la cookie de state debe limpiarse tras consumirse o fallar.'
		);
		$this->assertGreaterThanOrEqual(
			2,
			substr_count( $block, 'self::clear_state_cookie();' ),
			'GOAUTH-E2E-002: limpiar cookie tanto en el branch de error/cancelación como tras validar.'
		);
	}

	// ── GOAUTH-E2E-003 (P2): código de referido al action canónico ──

	/**
	 * @test
	 */
	public function test_goauth_e2e_003_ref_code_passed_to_vendor_registered_action(): void {
		$src = $this->oauth_src();

		$this->assertStringContainsString(
			"do_action( 'ltms_vendor_registered', \$user_id, \$ref_code );",
			$src,
			'GOAUTH-E2E-003: el action debe recibir $ref_code (path canónico → Affiliates → link_to_sponsor + TPTC sponsor_code).'
		);
		$this->assertStringNotContainsString(
			'register_node( $user_id, $ref_code )',
			$src,
			'GOAUTH-E2E-003: el registro manual del nodo (que salteaba link_to_sponsor) debe eliminarse.'
		);
	}

	// ── GOAUTH-E2E-004 (P2): email de bienvenida realmente enviado ──

	/**
	 * @test
	 */
	public function test_goauth_e2e_004_welcome_email_sent_after_vendor_registered_action(): void {
		$src  = $this->oauth_src();
		$act  = strpos( $src, "do_action( 'ltms_vendor_registered', \$user_id, \$ref_code );" );
		$send = strpos( $src, 'LTMS_Public_Auth_Handler::send_welcome_email( $user_id, $verify_token );' );

		$this->assertNotFalse( $act, 'Debe existir do_action(ltms_vendor_registered, ...).' );
		$this->assertNotFalse(
			$send,
			'GOAUTH-E2E-004: el registro nuevo vía Google debe enviar el email de bienvenida con el emisor canónico.'
		);
		$this->assertGreaterThan(
			$act,
			$send,
			'GOAUTH-E2E-004: el email se envía DESPUÉS del action para leer el ltms_referral_code canónico.'
		);
		$this->assertStringContainsString(
			"'WELCOME_EMAIL_FAILED'",
			$src,
			'GOAUTH-E2E-004: un fallo del email no debe romper el registro (log warning WELCOME_EMAIL_FAILED).'
		);
	}

	/**
	 * @test
	 */
	public function test_goauth_e2e_004_send_welcome_email_is_public_static(): void {
		$handler = $this->handler_src();

		$this->assertSame(
			1,
			preg_match( '/public\s+static\s+function\s+send_welcome_email\s*\(\s*int\s+\$user_id,\s*string\s+\$verify_token\s*\)\s*:\s*bool/', $handler ),
			'GOAUTH-E2E-004: send_welcome_email debe ser public static para ser invocado desde Google OAuth.'
		);
		$this->assertStringNotContainsString(
			'$this->send_welcome_email(',
			$handler,
			'GOAUTH-E2E-004: callers internos deben usar self::send_welcome_email().'
		);
	}

	// ── GOAUTH-E2E-005 (P3): eliminado referral code temporal dead code ──

	/**
	 * @test
	 */
	public function test_goauth_e2e_005_dead_temp_referral_code_removed(): void {
		$src = $this->oauth_src();

		$this->assertStringNotContainsString(
			'wp_generate_password( 8, false )',
			$src,
			'GOAUTH-E2E-005: el código temporal de referido (pisado por generate_unique_code) debe eliminarse.'
		);
		$this->assertStringContainsString(
			"do_action( 'ltms_vendor_registered', \$user_id, \$ref_code );",
			$src,
			'GOAUTH-E2E-005: el ltms_referral_code canónico lo sigue generando Affiliates en el action.'
		);
	}

	// ── GOAUTH-E2E-006 (P2 legal): aviso de Términos/Privacidad junto al botón ──

	/**
	 * @test
	 */
	public function test_goauth_e2e_006_consent_notice_rendered_with_button(): void {
		$src = $this->oauth_src();
		$btn = $this->slice( $src, 'function render_google_button', 'function render_wc_google_button' );

		$this->assertStringContainsString(
			'Al continuar con Google aceptas los',
			$btn,
			'GOAUTH-E2E-006: el botón debe mostrar aviso de aceptación de Términos y Privacidad.'
		);
		$this->assertStringContainsString(
			"'ltms_terms_page_id'",
			$btn,
			'GOAUTH-E2E-006: el aviso debe enlazar la página de Términos (ltms_terms_page_id).'
		);
		$this->assertStringContainsString(
			"'ltms_privacy_page_id'",
			$btn,
			'GOAUTH-E2E-006: el aviso debe enlazar la página de Privacidad (ltms_privacy_page_id).'
		);
		$this->assertStringContainsString(
			'rel="noopener noreferrer"',
			$btn,
			'GOAUTH-E2E-006: los enlaces deben llevar rel="noopener noreferrer" (patrón UX-008).'
		);
	}

	// ── GOAUTH-E2E-007 (P2): email de bienvenida correcto para vendors de Google ──

	/**
	 * @test
	 */
	public function test_goauth_e2e_007_handler_detects_google_sso_and_adapts_subject(): void {
		$handler = $this->handler_src();
		$fn      = $this->slice( $handler, 'function send_welcome_email', 'private function render_already_logged_in' );

		$this->assertStringContainsString(
			"'google_oauth' === (string) get_user_meta( \$user_id, 'ltms_registration_method', true )",
			$fn,
			'GOAUTH-E2E-007: send_welcome_email debe detectar el alta Google por ltms_registration_method=google_oauth.'
		);
		$this->assertStringContainsString(
			"'is_google_sso' => \$is_google_sso,",
			$fn,
			'GOAUTH-E2E-007: el flag is_google_sso debe pasarse al template.'
		);
		$this->assertStringContainsString(
			'¡Bienvenido a %s! Tu cuenta está lista',
			$fn,
			'GOAUTH-E2E-007: el asunto para vendor Google no debe pedir "Verifica tu cuenta" (ya está verificado).'
		);
		$this->assertStringContainsString(
			'¡Bienvenido a %s! Verifica tu cuenta',
			$fn,
			'GOAUTH-E2E-007 no-regresión: el asunto del vendor manual se conserva.'
		);
	}

	/**
	 * @test
	 */
	public function test_goauth_e2e_007_template_adapts_google_sso_copy(): void {
		$tpl = $this->template_src();

		$this->assertStringContainsString(
			"\$data['is_google_sso']",
			$tpl,
			'GOAUTH-E2E-007: el template debe leer el flag is_google_sso.'
		);
		$this->assertStringContainsString(
			'«Continuar con Google»',
			$tpl,
			'GOAUTH-E2E-007: el copy para Google debe indicar el login con Google.'
		);
		$this->assertStringContainsString(
			'Tu cuenta de vendedor ha sido creada exitosamente.',
			$tpl,
			'GOAUTH-E2E-007: si store_name está vacío no debe renderizarse "Tu tienda "" ha sido creada".'
		);
		$this->assertStringContainsString(
			'Email Verificado',
			$tpl,
			'GOAUTH-E2E-007: para Google el email ya está verificado (no "Sin verificar no podrás iniciar sesión").'
		);
		// El copy manual se conserva intacto (lo cubre WelcomeEmailAccessFlowTest).
		$this->assertStringContainsString(
			'la que registraste en el formulario.',
			$tpl,
			'GOAUTH-E2E-007 no-regresión: el copy de contraseña para registro manual se conserva.'
		);
		$this->assertStringContainsString(
			'Verificar mi email e ir a mi Panel',
			$tpl,
			'GOAUTH-E2E-007 no-regresión: el CTA manual se conserva.'
		);
	}
}
