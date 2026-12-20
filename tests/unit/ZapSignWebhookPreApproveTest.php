<?php
/**
 * ZapSignWebhookPreApproveTest — ZS-E1 (AUDIT-KYC-ZAPSIGN-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) que la auto-aprobación de KYC
 * por firma ZapSign ejecute el MISMO filtro de compliance que la aprobación
 * manual del admin:
 *
 * 1. El webhook aplica apply_filters( 'ltms_kyc_pre_approve', ... ) antes de
 *    aprobar — sin él, el screening SARLAFT fail-closed (OFAC/ONU/UE FT-2),
 *    RUT DIAN (RB-9), registro sanitario (restaurantes) y autorización de
 *    menores quedaban by-paseados en el flujo de auto-aprobación.
 * 2. Si el filtro bloquea (false o WP_Error), el vendor NO se aprueba: pasa a
 *    'pending' (cola manual del admin, cuyos approve/quick-approve ejecutan
 *    los filtros) y se loguea SECURITY.
 * 3. Si el filtro aprueba, se dispara ltms_vendor_approved (mismo flujo que
 *    el admin) para los listeners (tourism compliance, onboarding, etc.).
 * 4. Los caminos manuales (approve + quick-approve) ya ejecutan el filtro.
 *
 * @covers LTMS_Zapsign_Webhook_Handler
 * @covers LTMS_Admin_Payouts
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Zapsign_Webhook_Handler
 */
class ZapSignWebhookPreApproveTest extends TestCase {

	private const HANDLER_PATH = '/includes/api/webhooks/class-ltms-zapsign-webhook-handler.php';
	private const PAYOUTS_PATH = '/includes/admin/class-ltms-admin-payouts.php';

	/** @test */
	public function test_webhook_applies_pre_approve_filter_before_auto_approval(): void {
		$src = $this->handler_source();

		$this->assertStringContainsString(
			"apply_filters( 'ltms_kyc_pre_approve', true, \$vendor_id )",
			$src,
			'ZS-E1: el webhook de ZapSign debe aplicar ltms_kyc_pre_approve antes de auto-aprobar el KYC (mismo filtro que la aprobación manual).'
		);
	}

	/** @test */
	public function test_webhook_blocked_vendor_goes_to_pending_not_approved(): void {
		$src = $this->handler_source();

		// El branch de bloqueo NO debe contener la auto-aprobación: el vendor
		// bloqueado pasa a 'pending' (cola manual del admin con filtros).
		$block_pos = strpos( $src, "ZAPSIGN_KYC_AUTO_APPROVE_BLOCKED" );
		$this->assertNotFalse( $block_pos, 'Debe existir el branch de bloqueo con log SECURITY.' );

		$branch = substr( $src, $block_pos, 900 );
		$this->assertStringContainsString( "'pending'", $branch, 'Vendor bloqueado pasa a pending (cola manual).' );
		$this->assertStringNotContainsString(
			"'approved'",
			$branch,
			'El branch de bloqueo no puede aprobar el KYC.'
		);
		$this->assertStringNotContainsString(
			'ltms_vendor_approved',
			$branch,
			'El branch de bloqueo no debe disparar ltms_vendor_approved (listeners downstream).'
		);
	}

	/** @test */
	public function test_webhook_success_path_still_fires_vendor_approved(): void {
		$src = $this->handler_source();

		// El camino de éxito debe conservar ltms_vendor_approved para los
		// listeners (tourism compliance, onboarding Aveonline, etc.).
		$this->assertStringContainsString(
			"do_action( 'ltms_vendor_approved', \$vendor_id )",
			$src,
			'El camino de aprobación debe disparar ltms_vendor_approved.'
		);
		$this->assertStringContainsString(
			'ZAPSIGN_KYC_AUTO_APPROVED',
			$src,
			'Log de auto-aprobación debe seguir presente (con nota de compliance OK).'
		);
	}

	/** @test */
	public function test_both_admin_approval_paths_run_the_filter(): void {
		// Los caminos manuales ya ejecutaban el filtro (RB-9); verificar que
		// sigan presentes: approve y quick-approve.
		$src = file_get_contents( dirname( __DIR__, 2 ) . self::PAYOUTS_PATH );

		$this->assertSame(
			2,
			substr_count( $src, "apply_filters( 'ltms_kyc_pre_approve', true, \$vendor_id )",
			),
			'approve_kyc y quick_approve_kyc deben ejecutar ltms_kyc_pre_approve (RB-9).'
		);
	}

	/** @test */
	public function test_sanctions_screening_remains_hooked_to_pre_approve(): void {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-fintech-compliance.php' );

		$this->assertStringContainsString(
			"add_filter( 'ltms_kyc_pre_approve', [ __CLASS__, 'screen_against_sanctions_lists' ]",
			$src,
			'El screening SARLAFT debe seguir enganchado a ltms_kyc_pre_approve — ahora también cubre el flujo ZapSign.'
		);
	}

	/** @test */
	public function test_webhook_fail_closed_defaults(): void {
		$src = $this->handler_source();

		// El webhook ya era fail-closed sin token (FU1) — verificar que sigue.
		$this->assertStringContainsString(
			'ZAPSIGN_WEBHOOK_NO_TOKEN',
			$src,
			'Fail-closed sin token (FU1) debe seguir presente.'
		);
		$this->assertStringContainsString(
			"hash_equals( \$expected_token, \$req_token )",
			$src,
			'Validación de token con hash_equals (timing-safe).'
		);
	}

	private function handler_source(): string {
		$path = dirname( __DIR__, 2 ) . self::HANDLER_PATH;
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}
}
