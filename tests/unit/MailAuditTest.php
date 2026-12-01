<?php
/**
 * MailAuditTest — MAIL-AUDIT-2026-11-27 (QA_REPORT §0.30)
 *
 * Invariantes de las notificaciones transaccionales:
 *
 * 1. MAIL-F1: el contenido HTML de los emails del cron central usa método
 *    estático con referencia estable (add/remove con la MISMA referencia) —
 *    las closures hacían el remove_filter no-op y filtraban text/html al
 *    resto de emails del request (bug reintroducido del booking v2.9.119 P1-1).
 * 2. MAIL-F2: la alerta de CONTRACARGO registra el fallo de envío (email
 *    crítico de cumplimiento — patrón v2.9.134 ERROR-AUDIT P1-1).
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

/**
 * Class MailAuditTest
 */
class MailAuditTest extends LTMS_Unit_Test_Case {

	private function src( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	// ── 1. MAIL-F1: sin closures para el content-type en el cron ─────────

	public function test_cron_content_type_uses_stable_callback(): void {
		$cron = $this->src( 'includes/core/class-ltms-core-cron-manager.php' );

		$this->assertStringContainsString(
			'set_html_content_type',
			$cron,
			'MAIL-F1: callback estable para wp_mail_content_type (referencia add/remove idéntica).'
		);
		$this->assertStringNotContainsString(
			"fn() => 'text/html'",
			$cron,
			'MAIL-F1: closures distintas en add/remove hacen el remove_filter no-op (leak de text/html al request).'
		);
		$this->assertTrue(
			method_exists( 'LTMS_Core_Cron_Manager', 'set_html_content_type' ),
			'El método estático del callback debe existir.'
		);
	}

	// ── 2. MAIL-F2: fallo de envío de CONTRACARGO se registra ────────────

	public function test_chargeback_alert_logs_send_failure(): void {
		$cp = $this->src( 'includes/business/class-ltms-business-consumer-protection.php' );

		$this->assertStringContainsString(
			'GATEWAY_DISPUTE_EMAIL_FAILED',
			$cp,
			'MAIL-F2: la alerta de contracargo es crítica de cumplimiento — el fallo de envío se registra.'
		);
	}

	// ── 3. Emails críticos existentes conservan su logging (no-regresión) ─

	public function test_critical_emails_keep_failure_logging(): void {
		$fintech = $this->src( 'includes/business/class-ltms-fintech-compliance.php' );
		$this->assertStringContainsString(
			'FT_SANCTIONS_EMAIL_FAILED',
			$fintech,
			'v2.9.134 P1-1: el email de match de listas restrictivas registra fallos.'
		);

		$auth = $this->src( 'includes/frontend/class-ltms-public-auth-handler.php' );
		$this->assertStringContainsString(
			'WELCOME_EMAIL_FAILED',
			$auth,
			'El email de bienvenida del vendor registra fallos.'
		);
	}
}
