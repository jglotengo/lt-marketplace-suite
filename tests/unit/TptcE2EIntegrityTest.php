<?php
/**
 * TptcE2EIntegrityTest - Tests del ciclo AUDIT-TPTC-E2E-2026-12-22.
 *
 * Cubre los fixes sobre la integración TPTC (Te Paga Tus Compras):
 *   - TPTC-E2E-001 P1: LTMS_Affiliates::on_vendor_registered() llamaba
 *     register_affiliate($vendor_id, $code, $referral_code) con escalares, pero
 *     LTMS_Api_TPTC::register_affiliate() recibe UN array → TypeError capturado
 *     → el afiliado NUNCA se registraba en TPTC (y sync_sale() siempre
 *     retornaba "Afiliado no registrado"). Fix: payload array completo + log
 *     crítico TPTC_AFFILIATE_REGISTER_FAILED cuando el proveedor no devuelve
 *     affiliate_id (fallo de negocio sin excepción).
 *   - TPTC-E2E-002 P1: el listener ignoraba `success=false` de sync_sale() y
 *     reverse_sale() (fallos de negocio que no lanzan) → marcaba el pedido
 *     como synced/reversed, logueaba éxito y persistía transaction_id='' con
 *     el claim en '1' (sin retry). Fix: lanzar para caer en el catch existente
 *     (reset verificado del claim + metas failed + log).
 *   - TPTC-E2E-003 P2: currency usaba get_woocommerce_currency() (moneda base
 *     de la tienda) en vez de $order->get_currency() (patrón OS-BUG-2/DQ-001).
 *   - TPTC-E2E-004 P2: los campos TPTC no se renderizaban en la pestaña mlm
 *     (el mapa genérico era código muerto; section-mlm.php no los tenía) y el
 *     checkbox ltms_tptc_enabled estaba agrupado en 'payments' (un guardado de
 *     payments lo reseteaba a 'no' en silencio). Fix: campos en section-mlm +
 *     agrupación en 'mlm'.
 *   - TPTC-E2E-005 P2: register_affiliate() pisaba ltms_referral_code (código
 *     local del árbol MLM/atribución) con el referral_code de TPTC (default '')
 *     → vendor sin código TPTC perdía su código local. Fix: meta separada
 *     ltms_tptc_referral_code; el local no se toca.
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once __DIR__ . '/class-ltms-unit-test-case.php';

/**
 * @covers LTMS_Api_TPTC
 */
class TptcE2EIntegrityTest extends \LTMS\Tests\Unit\LTMS_Unit_Test_Case
{
    private const AFFILIATES_PATH = __DIR__ . '/../../includes/business/class-ltms-affiliates.php';
    private const LISTENER_PATH   = __DIR__ . '/../../includes/business/listeners/class-ltms-tptc-listener.php';
    private const API_PATH        = __DIR__ . '/../../includes/api/class-ltms-api-tptc.php';
    private const SECTION_MLM_PATH = __DIR__ . '/../../includes/admin/views/settings/section-mlm.php';
    private const ADMIN_SETTINGS_PATH = __DIR__ . '/../../includes/admin/class-ltms-admin-settings.php';

    protected function setUp(): void
    {
        parent::setUp();
        \LTMS_Core_Config::set('ltms_tptc_api_key', \LTMS_Core_Security::encrypt('tptc_key_test'));
        \LTMS_Core_Config::set('ltms_tptc_program_id', 'PROG-E2E');
    }

    protected function tearDown(): void
    {
        \LTMS_Core_Config::flush_cache();
        parent::tearDown();
    }

    private function stub_response(mixed $body, int $code = 200): void
    {
        Functions\when('wp_remote_request')->justReturn([]);
        Functions\when('is_wp_error')->justReturn(false);
        Functions\when('wp_remote_retrieve_response_code')->justReturn($code);
        Functions\when('wp_remote_retrieve_body')->justReturn(json_encode($body));
    }

    // ── TPTC-E2E-005 P2: meta referral_code local intacta ──────────

    /**
     * @test
     */
    public function test_register_affiliate_does_not_wipe_local_referral_code_without_tptc_code(): void
    {
        $client = new \LTMS_Api_TPTC();
        $this->stub_response(['affiliate_id' => 'TPTC-AFF-9']);

        $calls = [];
        Functions\when('update_user_meta')->alias(
            static function (int $uid, string $key, mixed $val) use (&$calls): bool {
                $calls[$key] = $val;
                return true;
            }
        );

        $result = $client->register_affiliate([
            'vendor_id' => 77, 'first_name' => 'Ana', 'last_name' => 'L', 'email' => 'a@b.com', 'phone' => '',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame('TPTC-AFF-9', $calls['ltms_tptc_affiliate_id'] ?? null);
        $this->assertArrayNotHasKey('ltms_referral_code', $calls, 'TPTC-E2E-005: nunca debe pisar el código local.');
        $this->assertArrayNotHasKey('ltms_tptc_referral_code', $calls, 'Sin referral_code de TPTC no se persiste meta TPTC.');
    }

    /**
     * @test
     */
    public function test_register_affiliate_stores_tptc_code_in_separate_meta(): void
    {
        $client = new \LTMS_Api_TPTC();
        $this->stub_response(['affiliate_id' => 'TPTC-AFF-10', 'referral_code' => 'TPTC-CODE']);

        $calls = [];
        Functions\when('update_user_meta')->alias(
            static function (int $uid, string $key, mixed $val) use (&$calls): bool {
                $calls[$key] = $val;
                return true;
            }
        );

        $client->register_affiliate([
            'vendor_id' => 78, 'first_name' => 'B', 'last_name' => 'C', 'email' => 'b@c.com', 'phone' => '',
        ]);

        $this->assertSame('TPTC-CODE', $calls['ltms_tptc_referral_code'] ?? null);
        $this->assertArrayNotHasKey('ltms_referral_code', $calls, 'TPTC-E2E-005: el código TPTC va en meta separada.');
    }

    /**
     * @test
     */
    public function test_register_affiliate_returns_message_on_business_failure(): void
    {
        $client = new \LTMS_Api_TPTC();
        $this->stub_response(['message' => 'duplicate affiliate']);

        $result = $client->register_affiliate([
            'vendor_id' => 79, 'first_name' => 'X', 'last_name' => 'Y', 'email' => 'x@y.com', 'phone' => '',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('duplicate affiliate', $result['message']);
    }

    // ── TPTC-E2E-001 P1: firma correcta del API client ─────────────

    /**
     * @test
     */
    public function test_affiliates_calls_register_affiliate_with_array_payload(): void
    {
        $source = file_get_contents(self::AFFILIATES_PATH);

        $this->assertStringContainsString('register_affiliate( [', $source, 'TPTC-E2E-001: debe pasar un array de datos.');
        $this->assertStringContainsString("'vendor_id'     => \$vendor_id,", $source);
        $this->assertStringNotContainsString(
            'register_affiliate( $vendor_id, $code, $referral_code )',
            $source,
            'TPTC-E2E-001: el call escalar (TypeError) no debe volver.'
        );
    }

    /**
     * @test
     */
    public function test_affiliates_logs_critical_on_register_business_failure(): void
    {
        $source = file_get_contents(self::AFFILIATES_PATH);

        $this->assertStringContainsString('TPTC_AFFILIATE_REGISTER_FAILED', $source);
        $this->assertStringContainsString("empty( \$result['success'] )", $source);
    }

    // ── TPTC-E2E-002 P1: listener respeta success=false ────────────

    /**
     * @test
     */
    public function test_listener_checks_sync_sale_success(): void
    {
        $source = file_get_contents(self::LISTENER_PATH);

        $this->assertStringContainsString('TPTC sync_sale sin éxito', $source);
        $this->assertMatchesRegularExpression(
            '/\$result\s*=\s*\$client->sync_sale\(/',
            $source,
            'El resultado de sync_sale debe capturarse en $result para verificar success.'
        );
    }

    /**
     * @test
     */
    public function test_listener_checks_reverse_sale_success(): void
    {
        $source = file_get_contents(self::LISTENER_PATH);

        $this->assertStringContainsString('TPTC reverse_sale sin éxito', $source);
        $this->assertMatchesRegularExpression(
            '/\$result\s*=\s*\$client->reverse_sale\(/',
            $source,
            'El resultado de reverse_sale debe capturarse en $result para verificar success.'
        );
    }

    // ── TPTC-E2E-003 P2: moneda del pedido ─────────────────────────

    /**
     * @test
     */
    public function test_listener_uses_order_currency_not_store_currency(): void
    {
        $source = file_get_contents(self::LISTENER_PATH);

        $this->assertStringNotContainsString(
            'get_woocommerce_currency()',
            $source,
            'TPTC-E2E-003: no debe usar la moneda base de la tienda.'
        );
        $this->assertGreaterThanOrEqual(
            2,
            substr_count($source, "\$order->get_currency()"),
            'TPTC-E2E-003: sync y reverse deben usar la moneda del pedido.'
        );
    }

    // ── TPTC-E2E-004 P2: settings UI ───────────────────────────────

    /**
     * @test
     */
    public function test_mlm_section_renders_tptc_settings_fields(): void
    {
        $source = file_get_contents(self::SECTION_MLM_PATH);

        $this->assertStringContainsString('name="ltms_tptc_enabled"', $source);
        $this->assertStringContainsString('name="ltms_tptc_api_key"', $source);
        $this->assertStringContainsString('name="ltms_tptc_program_id"', $source);
    }

    /**
     * @test
     */
    public function test_tptc_enabled_checkbox_grouped_in_mlm_not_payments(): void
    {
        $source = file_get_contents(self::ADMIN_SETTINGS_PATH);

        $this->assertSame(1, preg_match("/'payments'\\s*=>\\s*\\[[^\\]]*\\]/", $source, $payments));
        $this->assertStringNotContainsString(
            'ltms_tptc_enabled',
            $payments[0],
            'TPTC-E2E-004: payments no renderiza el campo; tenerlo ahí resetea TPTC a no al guardar payments.'
        );

        $this->assertSame(1, preg_match("/'mlm'\\s*=>\\s*\\[[^\\]]*\\]/", $source, $mlm));
        $this->assertStringContainsString('ltms_tptc_enabled', $mlm[0]);
    }

    // ── Trazabilidad: tags anti-reset ──────────────────────────────

    /**
     * @test
     */
    public function test_tptc_e2e_fix_tags_present(): void
    {
        $this->assertStringContainsString('TPTC-E2E-001', file_get_contents(self::AFFILIATES_PATH));
        $this->assertStringContainsString('TPTC-E2E-002', file_get_contents(self::LISTENER_PATH));
        $this->assertStringContainsString('TPTC-E2E-003', file_get_contents(self::LISTENER_PATH));
        $this->assertStringContainsString('TPTC-E2E-004', file_get_contents(self::SECTION_MLM_PATH));
        $this->assertStringContainsString('TPTC-E2E-004', file_get_contents(self::ADMIN_SETTINGS_PATH));
        $this->assertStringContainsString('TPTC-E2E-005', file_get_contents(self::API_PATH));
    }
}
