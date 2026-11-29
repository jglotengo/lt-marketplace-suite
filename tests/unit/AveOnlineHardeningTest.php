<?php
/**
 * AveOnlineHardeningTest — AVE-AUDIT (2026-11-27, QA_REPORT §0.26)
 *
 * Invariantes de la integración Aveonline verificadas en el ciclo:
 *
 * 1. AVE-ENV-01: el cliente usa LTMS_Core_Config::is_production() (patrón
 *    canónico AUDIT-API-ADDI-001) y NO la constante global directa — un
 *    loader externo sin la constante no debe matar al cliente.
 * 2. El webhook es fail-closed con token + hash_equals (AO-BUG-1).
 * 3. Las guías requieren ownership del vendor (AO-BUG-5) y role check
 *    (AO-BUG-6).
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

/**
 * Class AveOnlineHardeningTest
 */
class AveOnlineHardeningTest extends LTMS_Unit_Test_Case {

	private function src( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $rel );
	}

	// ── 1. AVE-ENV-01: entorno vía Core_Config, no constante global ─────

	public function test_client_uses_config_is_production(): void {
		$client = $this->src( 'includes/api/class-ltms-api-aveonline.php' );

		$this->assertStringContainsString(
			'LTMS_Core_Config::is_production()',
			$client,
			'AVE-ENV-01: el entorno se resuelve vía Core_Config (patrón canónico AUDIT-API-ADDI-001).'
		);
		$this->assertStringNotContainsString(
			"LTMS_ENVIRONMENT === 'production'",
			$client,
			'AVE-ENV-01: la constante global directa fataría en un loader sin wp-config.'
		);
	}

	// ── 2. Webhook fail-closed (AO-BUG-1) ───────────────────────────────

	public function test_webhook_token_fail_closed(): void {
		$webhook = $this->src( 'includes/api/webhooks/class-ltms-aveonline-webhook-handler.php' );

		$this->assertStringContainsString( 'TOKEN_NOT_CONFIGURED', $webhook );
		$this->assertStringContainsString( 'hash_equals', $webhook );
	}

	// ── 3. Guías: ownership + role check ────────────────────────────────

	public function test_guias_require_ownership_and_vendor_role(): void {
		$guias = $this->src( 'includes/business/class-ltms-business-aveonline-guias.php' );

		$this->assertStringContainsString( 'vendor_owns_guias', $guias, 'AO-BUG-5: ownership de guías.' );
		$this->assertStringContainsString( 'check_vendor_nonce', $guias, 'AO-BUG-6: role check centralizado.' );
	}
}
