<?php
/**
 * MediaGuardVaultTest — MG-001/MG-002 (AUDIT-MEDIA-B2-E2E-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) el pipeline de documentos
 * KYC en Backblaze B2 / vault:
 *
 * 1. MG-001: el INSERT en lt_media_files se verifica — sin registro, el
 *    vendor queda bloqueado de su propio documento vía vault (el proxy
 *    admin sí funciona vía lt_vendor_kyc). Fallo → crítico con SQL de
 *    reconciliación.
 * 2. MG-002: el fallback local documenta que el .htaccess no es efectivo en
 *    nginx (SiteGround) — la protección real es la UUID v4 no adivinable.
 * 3. Regresiones de seguridad preservadas: nonce en upload, finfo MIME +
 *    cross-check polyglot, auth en vault, validate_access owner/admin,
 *    proxy admin con whitelist regex + binding + realpath (Ciclo 2 P0),
 *    nopriv 401, fail-closed sin token en Backblaze client.
 *
 * @covers LTMS_Media_Guard
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Media_Guard
 */
class MediaGuardVaultTest extends TestCase {

	private const GUARD_PATH = '/includes/business/class-ltms-media-guard.php';

	private function guard_source(): string {
		$path = dirname( __DIR__, 2 ) . self::GUARD_PATH;
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	/** @test */
	public function test_media_files_insert_is_verified(): void {
		$src = $this->guard_source();

		$this->assertStringContainsString(
			'$media_inserted = $wpdb->insert( $table,',
			$src,
			'MG-001: el INSERT en lt_media_files debe capturar su resultado.'
		);
		$this->assertStringContainsString(
			'KYC_UPLOAD_MEDIA_RECORD_FAILED',
			$src,
			'MG-001: fallo del registro debe loguearse crítico (vendor bloqueado de su propio doc vía vault).'
		);
		$this->assertStringContainsString(
			'reconciliación manual',
			$src,
			'El crítico debe incluir SQL/ruta de reconciliación manual.'
		);
	}

	/** @test */
	public function test_local_fallback_documents_nginx_limitation(): void {
		$src = $this->guard_source();

		$this->assertStringContainsString(
			'.htaccess',
			$src,
			'El fallback local debe seguir escribiendo .htaccess (Apache).'
		);
		$this->assertStringContainsString(
			'nginx',
			$src,
			'MG-002: la limitación del .htaccess en nginx (SiteGround) debe estar documentada en el código.'
		);
	}

	/** @test */
	public function test_upload_security_controls_preserved(): void {
		$src = $this->guard_source();

		$this->assertStringContainsString(
			"check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' )",
			$src,
			'El upload AJAX debe verificar nonce.'
		);
		$this->assertStringContainsString(
			'finfo( FILEINFO_MIME_TYPE )',
			$src,
			'MIME real vía finfo (SEC-H1).'
		);
		$this->assertStringContainsString(
			'mime_mismatch',
			$src,
			'Cross-check extensión vs MIME (polyglot).'
		);
		$this->assertStringContainsString(
			'is_uploaded_file( $file[\'tmp_name\'] )',
			$src,
			'Validación de upload genuino.'
		);
		$this->assertStringContainsString(
			"wp_ajax_nopriv_ltms_upload_kyc_document",
			$src,
			'nopriv upload debe registrarse para rechazar anónimos con 401.'
		);
		$this->assertStringContainsString(
			"), 401 );",
			$src,
			'nopriv upload responde 401.'
		);
	}

	/** @test */
	public function test_vault_access_controls_preserved(): void {
		$src = $this->guard_source();

		$this->assertStringContainsString(
			'validate_access( $user_id, $entity, $b2_key )',
			$src,
			'Vault debe validar acceso antes de emitir signed URL.'
		);
		$this->assertStringContainsString(
			'wp_safe_redirect',
			$src,
			'Redirect seguro (SEC-13).'
		);
		$this->assertStringContainsString(
			'VAULT_ACCESS_DENIED',
			$src,
			'Accesos denegados logueados.'
		);
		$this->assertStringContainsString(
			'VAULT_ACCESS_GRANTED',
			$src,
			'Accesos concedidos logueados (Ley 1581 bitácora).'
		);
	}

	/** @test */
	public function test_validate_access_owner_or_admin_only(): void {
		$src = $this->guard_source();

		$this->assertStringContainsString(
			"current_user_can( 'ltms_manage_kyc' )",
			$src,
			'Admin con capability KYC puede acceder a todo.'
		);
		$this->assertStringContainsString(
			'(int) $row->uploader_id === $user_id',
			$src,
			'Uploader tiene acceso a sus propios archivos.'
		);
		// Sin fila en lt_media_files → acceso denegado (no hay fallback permisivo).
		$this->assertStringContainsString(
			"if ( ! \$row ) {\n            return false;",
			$src,
			'Sin registro en lt_media_files el acceso se deniega.'
		);
	}

	/** @test */
	public function test_admin_proxy_hardening_preserved(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ltms-admin-payouts.php' );

		$this->assertStringContainsString(
			"'ltms_kyc_proxy'",
			$src,
			'Proxy admin con nonce dedicado.'
		);
		$this->assertStringContainsString(
			'#^kyc/(\d+)/[A-Za-z0-9_\-]+\.(pdf|jpe?g|png|gif|webp)$#i',
			$src,
			'Whitelist regex de key (Ciclo 2 P0 anti path-traversal/IDOR).'
		);
		$this->assertStringContainsString(
			'realpath( $local_file )',
			$src,
			'Realpath check en fallback local (defensa en profundidad).'
		);
		$this->assertStringContainsString(
			'KYC_PROXY_INVALID_KEY',
			$src,
			'Keys inválidas logueadas.'
		);
	}

	/** @test */
	public function test_backblaze_client_validation_preserved(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/api/class-ltms-api-backblaze.php' );

		$this->assertStringContainsString(
			'validate_object_key',
			$src,
			'Validación de object key (path traversal + CRLF).'
		);
		$this->assertStringContainsString(
			'Endpoint must use HTTPS',
			$src,
			'HTTPS forzado en endpoint.'
		);
		$this->assertStringContainsString(
			'maybe_decrypt( $encrypted_app_key )',
			$src,
			'Application Key descifrada desde storage cifrado (AD-SET-112).'
		);
	}
}
