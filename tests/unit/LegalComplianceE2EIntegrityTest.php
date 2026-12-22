<?php
/**
 * LegalComplianceE2EIntegrityTest - Tests del ciclo AUDIT-LEGAL-COMPLIANCE-E2E-2026-12-22.
 *
 * Cubre los fixes sobre LTMS_Legal_Compliance, la migración 2.9.24 y sus consumidores:
 *   - LEGAL-E2E-001 (P1): log_vault_access() insertaba accessor_id/document y actions
 *     view/download/upload/share, pero el ENUM real era read/write/decrypt/export/delete
 *     → MySQL truncaba action a '' (125/125 filas en prod) y el CREATE TABLE de la
 *     migración usaba el schema viejo (actor_id/field_name) → fresh installs fallaban.
 *     Fix: migración 2.9.24 idempotente (backfill document/accessor_id/action + ENUM
 *     extendido) y schema canónico en create_tables(); el registro usa VAULT_OP_UPLOAD.
 *   - LEGAL-E2E-002 (P2): los consentimientos de registro usaban versiones
 *     hardcodeadas '1.0' y tipos inconsistentes (terms_and_conditions/data_treatment/
 *     sagrilaft) y nunca escribían las metas ltms_terms_version/ltms_privacy_version/
 *     ltms_sagrilaft_version. Fix: registro manual y Google OAuth usan el helper
 *     log_registration_consents() con TERMS_VERSION/PRIVACY_VERSION/SAGRILAFT_VERSION;
 *     complete_profile usa SAGRILAFT_VERSION y sella la meta.
 *   - LEGAL-E2E-003 (P2): arco_rectify guardaba el teléfono en la meta huérfana 'phone'
 *     (el dato real vive en ltms_phone) e ignoraba is_email()/WP_Error de wp_update_user.
 *   - LEGAL-E2E-004 (P3): hook ltms_oauth_login_success registrado pero nunca disparado
 *     (Google llama log_oauth_access() directo) → hook muerto eliminado.
 *   - LEGAL-E2E-005 (P3): set_secure_cookie_flags() reenviaba Set-Cookie sin
 *     Domain/expires (cookie de 30 días → session cookie + duplicado host-only) para
 *     cookies ya emitidas correctamente en su origen → método/hook eliminados.
 *   - LEGAL-E2E-006 (P2): Google OAuth leía $_COOKIE['ltms_ref'], cookie que nadie
 *     setea; la canónica es ltms_referral (Coupon_Attribution_Listener) → atribución
 *     de referidos muerta en signups Google.
 *   - LEGAL-E2E-007 (P3): métodos Habeas Data/export/anonimización/reconsent sin
 *     callers ni tests (el guardian ARCO tiene su propia implementación) → eliminados,
 *     conservando máscara de documento y client IP.
 *
 * Tests source-based (file_get_contents + asserts), deterministas en UNIT_ONLY.
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

require_once __DIR__ . '/class-ltms-unit-test-case.php';

/**
 * @covers LTMS_Legal_Compliance
 */
final class LegalComplianceE2EIntegrityTest extends LTMS_Unit_Test_Case {

	private const LEGAL_PATH      = __DIR__ . '/../../includes/business/class-ltms-legal-compliance.php';
	private const MIGRATIONS_PATH = __DIR__ . '/../../includes/core/migrations/class-ltms-db-migrations.php';
	private const HANDLER_PATH    = __DIR__ . '/../../includes/frontend/class-ltms-public-auth-handler.php';
	private const OAUTH_PATH      = __DIR__ . '/../../includes/frontend/class-ltms-google-oauth.php';
	private const GUARDIAN_PATH   = __DIR__ . '/../../includes/business/class-ltms-compliance-guardian.php';
	private const LISTENER_PATH   = __DIR__ . '/../../includes/business/listeners/class-ltms-coupon-attribution-listener.php';

	private function src( string $path ): string {
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	private function slice( string $src, string $needle, int $length = 2500 ): string {
		$start = strpos( $src, $needle );
		$this->assertNotFalse( $start, 'No se encontró el ancla: ' . $needle );
		return substr( $src, $start, $length );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// LEGAL-E2E-001 (P1) — Schema de bkr_lt_vault_access_log
	// ─────────────────────────────────────────────────────────────────────────

	public function test_001_migration_2_9_24_is_wired(): void {
		$mig = $this->src( self::MIGRATIONS_PATH );

		$this->assertStringContainsString( "CURRENT_VERSION = '2.9.24'", $mig,
			'CURRENT_VERSION debe estar en 2.9.24.' );

		$run = $this->slice( $mig, "version_compare( \$installed_version, '2.9.23', '<' )", 500 );
		$this->assertStringContainsString( "version_compare( \$installed_version, '2.9.24', '<' )", $run,
			'run() debe ejecutar la migración cuando la versión instalada es < 2.9.24.' );
		$this->assertStringContainsString( 'self::migrate_2_9_24_vault_access_log_schema_fix();', $run,
			'run() debe invocar migrate_2_9_24_vault_access_log_schema_fix().' );
		$this->assertStringContainsString( 'private static function migrate_2_9_24_vault_access_log_schema_fix(): void', $mig,
			'El método de migración 2.9.24 debe existir.' );
	}

	public function test_001_fresh_schema_is_canonical(): void {
		$mig    = $this->src( self::MIGRATIONS_PATH );
		$schema = $this->slice( $mig, 'CREATE TABLE IF NOT EXISTS `{$p}lt_vault_access_log`', 1600 );

		$this->assertStringContainsString( '`accessor_id` BIGINT UNSIGNED NOT NULL DEFAULT 0', $schema,
			'El CREATE TABLE debe incluir accessor_id.' );
		$this->assertStringContainsString( '`document`', $schema,
			'El CREATE TABLE debe incluir document.' );
		$this->assertStringContainsString( "ENUM('read','write','decrypt','export','delete','view','download','upload','share')", $schema,
			'El ENUM de action debe incluir los 9 valores canónicos.' );
		$this->assertStringContainsString( 'KEY `idx_accessor` (`accessor_id`)', $schema,
			'El schema debe indexar accessor_id.' );
		$this->assertStringNotContainsString( '`actor_id`', $schema,
			'El schema fresh no debe usar la columna legacy actor_id.' );
		$this->assertStringNotContainsString( '`field_name`', $schema,
			'El schema fresh no debe usar la columna legacy field_name.' );
	}

	public function test_001_migration_backfills_and_extends_enum_idempotently(): void {
		$mig = $this->src( self::MIGRATIONS_PATH );
		$fn  = $this->slice( $mig, 'private static function migrate_2_9_24_vault_access_log_schema_fix', 8000 );

		$this->assertStringContainsString( 'ALTER TABLE `{$table}` ADD COLUMN `accessor_id`', $fn,
			'La migración debe agregar accessor_id si falta.' );
		$this->assertStringContainsString( 'ALTER TABLE `{$table}` ADD COLUMN `document`', $fn,
			'La migración debe agregar document si falta.' );
		$this->assertStringContainsString( "MODIFY COLUMN `field_name` VARCHAR(100) NOT NULL DEFAULT ''", $fn,
			'field_name legacy debe recibir default para no romper INSERTs en strict mode.' );
		$this->assertStringContainsString( 'UPDATE `{$table}` SET `document` = `field_name`', $fn,
			'La migración debe backfillear document desde field_name.' );
		$this->assertStringContainsString( 'UPDATE `{$table}` SET `accessor_id` = `actor_id`', $fn,
			'La migración debe backfillear accessor_id desde actor_id.' );
		$this->assertStringContainsString( 'UPDATE `{$table}` SET `action` = \'read\'', $fn,
			'La migración debe reparar action vacío antes de extender el ENUM.' );
		$this->assertStringContainsString( "ENUM('read','write','decrypt','export','delete','view','download','upload','share')", $fn,
			'La migración debe extender el ENUM de action a los 9 valores.' );
		$this->assertStringContainsString( 'false === $enum_fixed', $fn,
			'La migración debe detectar el fallo del ALTER del ENUM y loggearlo.' );
		$this->assertStringContainsString( 'v2.9.24 LEGAL-E2E-001', $fn,
			'La migración debe llevar el tag de trazabilidad v2.9.24 LEGAL-E2E-001.' );
	}

	public function test_001_handler_logs_vault_upload_with_canonical_constant(): void {
		$handler = $this->src( self::HANDLER_PATH );
		$legal   = $this->src( self::LEGAL_PATH );

		$this->assertMatchesRegularExpression( "/const VAULT_OP_UPLOAD\s+= 'upload';/", $legal,
			'LTMS_Legal_Compliance debe exponer VAULT_OP_UPLOAD = upload.' );
		$this->assertStringContainsString(
			"LTMS_Legal_Compliance::log_vault_access( \$user_id, \$user_id, 'ltms_document', LTMS_Legal_Compliance::VAULT_OP_UPLOAD, 'registration' )",
			$handler,
			'El registro debe usar VAULT_OP_UPLOAD (no el literal write, fuera del ENUM).'
		);
		$this->assertStringNotContainsString( "'ltms_document', 'write'", $handler,
			'No debe quedar la llamada con action write.' );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// LEGAL-E2E-002 (P2) — Consentimientos de registro con versiones canónicas
	// ─────────────────────────────────────────────────────────────────────────

	public function test_002_consent_version_constants_are_canonical(): void {
		$legal = $this->src( self::LEGAL_PATH );

		$this->assertMatchesRegularExpression( "/const TERMS_VERSION\s+= '4\\.1';/", $legal );
		$this->assertMatchesRegularExpression( "/const PRIVACY_VERSION\s+= '1\\.3';/", $legal );
		$this->assertMatchesRegularExpression( "/const SAGRILAFT_VERSION\s+= '2\\.0';/", $legal );
	}

	public function test_002_registration_helper_seals_versions_and_conditional_sagrilaft(): void {
		$legal  = $this->src( self::LEGAL_PATH );
		$helper = $this->slice( $legal, 'public static function log_registration_consents(', 3200 );

		$this->assertStringContainsString( 'self::TERMS_VERSION', $helper );
		$this->assertStringContainsString( 'self::PRIVACY_VERSION', $helper );
		$this->assertStringContainsString( 'self::SAGRILAFT_VERSION', $helper );
		$this->assertStringContainsString( "'ltms_terms_version'", $helper,
			'El helper debe sellar ltms_terms_version.' );
		$this->assertStringContainsString( "'ltms_privacy_version'", $helper,
			'El helper debe sellar ltms_privacy_version.' );
		$this->assertStringContainsString( "if ( ! empty( \$consents['sagrilaft'] ) ) {", $helper,
			'ltms_sagrilaft_version solo debe sellarse cuando se aceptó SAGRILAFT.' );
		$this->assertStringContainsString( "'ltms_sagrilaft_version'", $helper,
			'El helper debe sellar ltms_sagrilaft_version cuando corresponde.' );
	}

	public function test_002_manual_registration_uses_registration_consents_helper(): void {
		$handler = $this->src( self::HANDLER_PATH );

		$block = $this->slice( $handler, 'LEGAL-E2E-002 (P2) FIX:', 2800 );
		$this->assertStringContainsString(
			"LTMS_Legal_Compliance::log_registration_consents( \$user_id, \$registration_consents, 'web' )",
			$block,
			'El registro manual debe usar log_registration_consents() con canal web.'
		);
		$this->assertStringContainsString( "'terms'   => true", $block );
		$this->assertStringContainsString( "'privacy' => true", $block );
		$this->assertStringContainsString( '$registration_consents[\'sagrilaft\'] = true;', $block );
		$this->assertStringContainsString( "! empty( \$data['sagrilaft_accepted'] )", $block );
		$this->assertStringNotContainsString( "log_consent( \$user_id, 'terms_and_conditions'", $block );
		$this->assertStringNotContainsString( "log_consent( \$user_id, 'data_treatment'", $block );
		$this->assertStringNotContainsString( "'REGISTER_CONSENT_LOG_FAILED_DT'", $handler,
			'El bloque duplicado de data_treatment/sagrilaft debe estar consolidado.' );
	}

	public function test_002_complete_profile_uses_sagrilaft_version_constant(): void {
		$handler = $this->src( self::HANDLER_PATH );
		$block   = $this->slice( $handler, '// SAGRILAFT consent.', 1000 );

		$this->assertStringContainsString(
			"LTMS_Legal_Compliance::log_consent( \$user_id, 'sagrilaft', true, LTMS_Legal_Compliance::SAGRILAFT_VERSION, 'web' )",
			$block,
			'complete_profile debe registrar SAGRILAFT con SAGRILAFT_VERSION.'
		);
		$this->assertStringContainsString(
			"update_user_meta( \$user_id, 'ltms_sagrilaft_version', LTMS_Legal_Compliance::SAGRILAFT_VERSION )",
			$block,
			'complete_profile debe sellar ltms_sagrilaft_version.'
		);
		$this->assertStringNotContainsString( "'sagrilaft', true, '1.0'", $block,
			'No debe quedar la versión hardcodeada 1.0 en SAGRILAFT.' );
	}

	public function test_002_google_oauth_uses_registration_consents_helper(): void {
		$oauth = $this->src( self::OAUTH_PATH );
		$block = $this->slice( $oauth, 'Log consent for terms and data treatment', 1800 );

		$this->assertStringContainsString( 'LTMS_Legal_Compliance::log_registration_consents(', $block,
			'Google OAuth debe usar log_registration_consents().' );
		$this->assertStringContainsString( "'oauth'", $block,
			'Google OAuth debe registrar canal oauth.' );
		$this->assertStringContainsString( "'terms'   => true", $block );
		$this->assertStringContainsString( "'privacy' => true", $block );
		$this->assertStringNotContainsString( "log_consent( \$user_id, 'terms_and_conditions'", $block );
		$this->assertStringNotContainsString( "log_consent( \$user_id, 'data_treatment'", $block );
		$this->assertStringNotContainsString( "true, '1.0', 'web'", $block,
			'No debe quedar la versión hardcodeada 1.0 en los consentimientos de Google OAuth.' );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// LEGAL-E2E-003 (P2) — arco_rectify phone/email
	// ─────────────────────────────────────────────────────────────────────────

	public function test_003_guardian_arco_rectify_maps_phone_and_validates_email(): void {
		$guardian = $this->src( self::GUARDIAN_PATH );
		$rectify  = $this->slice( $guardian, 'public static function arco_rectify(', 1800 );

		$this->assertStringContainsString( '$meta_map = [ \'phone\' => \'ltms_phone\' ];', $rectify,
			'El teléfono debe mapearse a la meta real ltms_phone.' );
		$this->assertStringContainsString( 'is_email( $value )', $rectify,
			'El email debe validarse con is_email().' );
		$this->assertStringContainsString( 'is_wp_error( $result )', $rectify,
			'Debe propagarse el WP_Error de wp_update_user().' );
		$this->assertStringContainsString( '$meta_map[ $field ] ?? $field', $rectify,
			'Los demás campos deben seguir usando su meta.' );
		$this->assertStringContainsString( 'sanitize_text_field( $request->get_param( $field ) )', $rectify,
			'La sanitización de entrada debe conservarse.' );
		$this->assertStringNotContainsString( 'update_user_meta( $user_id, $field, $value )', $rectify,
			'No debe quedar el update directo a la meta huérfana phone.' );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// LEGAL-E2E-004/005 (P3) — Hooks/métodos muertos y cookies
	// ─────────────────────────────────────────────────────────────────────────

	public function test_004_dead_oauth_hook_removed_but_direct_log_preserved(): void {
		$legal = $this->src( self::LEGAL_PATH );
		$oauth = $this->src( self::OAUTH_PATH );

		$this->assertStringNotContainsString( "add_action( 'ltms_oauth_login_success'", $legal,
			'El hook muerto ltms_oauth_login_success no debe registrarse.' );
		$this->assertStringContainsString( 'public static function log_oauth_access(', $legal,
			'log_oauth_access() debe conservarse (Google lo llama directo).' );
		$this->assertStringContainsString( "LTMS_Legal_Compliance::log_oauth_access( \$user_id, 'google_oauth' );", $oauth,
			'Google OAuth debe seguir llamando log_oauth_access() directo.' );
	}

	public function test_005_secure_cookie_flags_dead_method_removed(): void {
		$legal = $this->src( self::LEGAL_PATH );

		$this->assertStringNotContainsString( 'function set_secure_cookie_flags', $legal,
			'set_secure_cookie_flags() no debe existir.' );
		$this->assertStringNotContainsString( "add_action( 'init', [ __CLASS__, 'set_secure_cookie_flags' ]", $legal,
			'El hook init de set_secure_cookie_flags no debe existir.' );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// LEGAL-E2E-006 (P2) — Cookie de referido canónica
	// ─────────────────────────────────────────────────────────────────────────

	public function test_006_google_oauth_reads_canonical_referral_cookie(): void {
		$listener = $this->src( self::LISTENER_PATH );
		$oauth    = $this->src( self::OAUTH_PATH );

		$this->assertStringContainsString( "setcookie( 'ltms_referral'", $listener,
			'El listener de atribución es quien setea la cookie ltms_referral.' );
		$this->assertStringContainsString( "if ( ! isset( \$_COOKIE['ltms_referral'] ) ) {", $listener );

		$block = $this->slice( $oauth, 'Registrar en la red de referidos', 2400 );
		$this->assertStringContainsString( "if ( ! empty( \$_COOKIE['ltms_referral'] ) )", $block,
			'Google OAuth debe leer la cookie canónica ltms_referral.' );
		$this->assertStringContainsString( "sanitize_text_field( wp_unslash( \$_COOKIE['ltms_referral'] ) )", $block,
			'La cookie ltms_referral debe seguir sanitizándose.' );
		$this->assertStringContainsString( 'strtoupper( substr( $raw_ref, 0, 8 ) )', $block,
			'El código debe seguir normalizándose a uppercase + 8 chars.' );
		$this->assertStringContainsString( 'AUTH-05 (P1) AUDIT-AUTH FIX', $block,
			'El comentario de trazabilidad AUTH-05 debe conservarse.' );
		$this->assertStringNotContainsString( "! empty( \$_COOKIE['ltms_ref'] )", $oauth,
			'No debe quedar la lectura de la cookie inexistente ltms_ref.' );
		$this->assertStringNotContainsString( "wp_unslash( \$_COOKIE['ltms_ref'] )", $oauth,
			'No debe quedar el sanitize de la cookie inexistente ltms_ref.' );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// LEGAL-E2E-007 (P3) — Métodos Habeas Data muertos eliminados
	// ─────────────────────────────────────────────────────────────────────────

	public function test_007_dead_habeas_methods_removed_and_live_utilities_preserved(): void {
		$legal = $this->src( self::LEGAL_PATH );

		$dead = [
			'export_user_data',
			'anonymize_user_data',
			'get_current_consent_version',
			'user_needs_reconsent',
			'get_pending_reconsents',
		];
		foreach ( $dead as $method ) {
			$this->assertStringNotContainsString( 'function ' . $method . '(', $legal,
				"El método muerto {$method}() debe seguir eliminado." );
		}

		$live = [
			'mask_document',
			'get_masked_document',
			'log_kyc_consent',
			'log_oauth_access',
			'save_checkout_consent',
			'log_registration_consents',
			'get_client_ip',
		];
		foreach ( $live as $method ) {
			$this->assertStringContainsString( 'function ' . $method . '(', $legal,
				"El método vivo {$method}() debe permanecer." );
		}
	}
}
