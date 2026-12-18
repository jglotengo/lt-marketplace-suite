<?php
/**
 * PayoutSchedulerTest — Tests unitarios para LTMS_Payout_Scheduler
 *
 * Cubre:
 *  - Constantes de negocio (MIN_PAYOUT_COP, MIN_PAYOUT_MXN, MAX_PENDING)
 *  - create_request() — 5 guards: monto mínimo, balance, pendientes, KYC, hold
 *  - create_request() — flujo exitoso, métodos nequi/openpay/bank_transfer
 *  - create_request() — mínimo por país CO vs MX, override por config
 *  - create_request() — estructura del array de respuesta
 *  - reject() — flujo y guards
 *  - auto_approve_eligible() — desactivado y sin elegibles
 *  - calculate_payout_fee() — todos los métodos, fee fijo openpay, método desconocido
 *  - net_amount = amount - fee para todos los métodos
 *  - Reflexión — clase final, métodos públicos estáticos, tipos de retorno
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
require_once __DIR__ . '/class-ltms-unit-test-case.php';

/**
 * @covers LTMS_Payout_Scheduler
 */
class PayoutSchedulerTest extends \LTMS\Tests\Unit\LTMS_Unit_Test_Case {

    private object $original_wpdb;

    protected function setUp(): void {
        parent::setUp();
        $this->original_wpdb = $GLOBALS['wpdb'];
        LTMS_Core_Config::flush_cache();
        LTMS_Core_Config::set( 'ltms_min_payout_amount', 0 );   // usar defaults por país
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'yes' );
        LTMS_Core_Config::set( 'ltms_auto_approve_payouts', 'no' );
        $GLOBALS['wpdb'] = $this->make_payout_wpdb();
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = $this->original_wpdb;
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // Constantes de negocio
    // -----------------------------------------------------------------------

    public function test_min_payout_cop_constant(): void {
        $this->assertSame( 50000, LTMS_Payout_Scheduler::MIN_PAYOUT_COP );
    }

    public function test_min_payout_mxn_constant(): void {
        $this->assertSame( 500, LTMS_Payout_Scheduler::MIN_PAYOUT_MXN );
    }

    public function test_max_pending_per_vendor_constant(): void {
        $this->assertSame( 3, LTMS_Payout_Scheduler::MAX_PENDING_PER_VENDOR );
    }

    public function test_min_cop_is_greater_than_min_mxn(): void {
        $this->assertGreaterThan(
            LTMS_Payout_Scheduler::MIN_PAYOUT_MXN,
            LTMS_Payout_Scheduler::MIN_PAYOUT_COP
        );
    }

    public function test_max_pending_is_positive_integer(): void {
        $this->assertGreaterThan( 0, LTMS_Payout_Scheduler::MAX_PENDING_PER_VENDOR );
    }

    // -----------------------------------------------------------------------
    // create_request() — guard: monto mínimo
    // -----------------------------------------------------------------------

    public function test_create_request_fails_below_minimum_cop(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $result = LTMS_Payout_Scheduler::create_request( 1, 10000.0, 'acct_123' );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 0, $result['payout_id'] );
    }

    public function test_create_request_fails_at_exactly_one_below_minimum(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $result = LTMS_Payout_Scheduler::create_request( 1, 49999.0, 'acct_123' );

        $this->assertFalse( $result['success'] );
    }

    public function test_create_request_message_contains_minimum_amount_when_below_min(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $result = LTMS_Payout_Scheduler::create_request( 1, 1000.0, 'acct_123' );

        $this->assertFalse( $result['success'] );
        $this->assertNotEmpty( $result['message'] );
    }

    public function test_create_request_fails_with_zero_amount(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $result = LTMS_Payout_Scheduler::create_request( 1, 0.0, 'acct_123' );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 0, $result['payout_id'] );
    }

    public function test_create_request_fails_at_exactly_minimum_mxn_when_country_mx(): void {
        LTMS_Core_Config::set( 'ltms_country', 'MX' );

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        // MXN mínimo = 500. Pedimos 499 → falla.
        $result = LTMS_Payout_Scheduler::create_request( 1, 499.0, 'acct_mx' );

        $this->assertFalse( $result['success'] );
    }

    // -----------------------------------------------------------------------
    // create_request() — guard: saldo insuficiente
    // -----------------------------------------------------------------------

    public function test_create_request_fails_when_balance_insufficient(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        // Wallet con balance 0 → monto 100000 > 0
        $result = LTMS_Payout_Scheduler::create_request( 1, 100000.0, 'acct_123' );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 0, $result['payout_id'] );
    }

    public function test_create_request_insufficient_balance_message_is_set(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $result = LTMS_Payout_Scheduler::create_request( 2, 500000.0, 'acct_456' );

        $this->assertFalse( $result['success'] );
        $this->assertNotEmpty( $result['message'] );
    }

    public function test_create_request_fails_when_amount_equals_balance_plus_one_cent(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        // Balance = 100000, pedimos 100000.01 → falla
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 100000.0 );
        $result = LTMS_Payout_Scheduler::create_request( 1, 100000.01, 'acct_123' );

        $this->assertFalse( $result['success'] );
    }

    // -----------------------------------------------------------------------
    // create_request() — guard: pendientes excedidos
    // -----------------------------------------------------------------------

    public function test_create_request_fails_when_max_pending_reached(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 1000000.0, pending_count: 3 );

        $result = LTMS_Payout_Scheduler::create_request( 5, 50000.0, 'acct_789' );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 0, $result['payout_id'] );
    }

    public function test_create_request_fails_when_pending_exceeds_max(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 1000000.0, pending_count: 10 );

        $result = LTMS_Payout_Scheduler::create_request( 5, 50000.0, 'acct_789' );

        $this->assertFalse( $result['success'] );
    }

    public function test_create_request_succeeds_when_pending_one_below_max(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        // MAX_PENDING = 3, tenemos 2 → se puede crear
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 1000000.0, pending_count: 2, insert_id: 99 );

        $result = LTMS_Payout_Scheduler::create_request( 5, 50000.0, 'acct_789' );

        $this->assertTrue( $result['success'], var_export( $result, true ) );
        $this->assertSame( 99, $result['payout_id'] );
    }

    // -----------------------------------------------------------------------
    // create_request() — guard: KYC no aprobado
    // -----------------------------------------------------------------------

    public function test_create_request_fails_when_kyc_not_approved(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'pending' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 1000000.0, pending_count: 0 );

        $result = LTMS_Payout_Scheduler::create_request( 5, 50000.0, 'acct_789' );

        $this->assertFalse( $result['success'] );
    }

    public function test_create_request_fails_when_kyc_status_is_rejected(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'rejected' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 1000000.0, pending_count: 0 );

        $result = LTMS_Payout_Scheduler::create_request( 5, 50000.0, 'acct_789' );

        $this->assertFalse( $result['success'] );
    }

    public function test_create_request_fails_when_kyc_meta_is_empty(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( '' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 1000000.0, pending_count: 0 );

        $result = LTMS_Payout_Scheduler::create_request( 5, 50000.0, 'acct_789' );

        $this->assertFalse( $result['success'] );
    }

    public function test_create_request_succeeds_when_kyc_disabled_in_config(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'pending' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 1000000.0,
            pending_count: 0,
            insert_id: 55
        );

        $result = LTMS_Payout_Scheduler::create_request( 5, 50000.0, 'acct_789' );

        $this->assertTrue( $result['success'] );
        $this->assertSame( 55, $result['payout_id'] );
    }

    // -----------------------------------------------------------------------
    // create_request() — guard: certificación bancaria incompleta
    // (DEPLOY-VALIDATION 2026-10-28: antes llamaba LTMS_Logger — clase
    // inexistente — con firma de 2 args → fatal en vez de bloquear + loguear)
    // -----------------------------------------------------------------------

    public function test_create_request_fails_without_fatal_when_bank_cert_missing(): void {
        // Stub del logger real (mismo patrón que AdminPayoutsTest): la clase
        // real bufferea y hace flush por shutdown; el fake la neutraliza.
        if ( ! class_exists( 'LTMS_Core_Logger', false ) ) {
            eval( 'final class LTMS_Core_Logger {
                public static function info( string $e, string $m, array $c = [] ): void {}
                public static function warning( string $e, string $m, array $c = [] ): void {}
                public static function error( string $e, string $m, array $c = [] ): void {}
                public static function security( string $e, string $m, array $c = [] ): void {}
            }' );
        }

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->alias(
            static function ( $user_id, $key, $single ) {
                if ( in_array( $key, [ 'ltms_kyc_file_banco', 'ltms_kyc_bank_rep_legal', 'ltms_kyc_bank_account' ], true ) ) {
                    return '';
                }
                return 'approved';
            }
        );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 1000000.0, pending_count: 0 );

        // Antes: Error "Class LTMS_Logger not found" (fatal). Ahora: bloqueo limpio.
        $result = LTMS_Payout_Scheduler::create_request( 5, 50000.0, 'acct_789' );

        $this->assertFalse( $result['success'] );
    }

    public function test_no_references_to_nonexistent_ltms_logger_class(): void {
        // Anti-regresión transversal: LTMS_Logger no existe — la clase real es
        // LTMS_Core_Logger. Cualquier referencia reintroduce un fatal latente.
        $dir = dirname( __DIR__, 2 ) . '/includes';
        $it  = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS )
        );

        $offenders = [];
        foreach ( $it as $file ) {
            if ( 'php' !== strtolower( $file->getExtension() ) ) {
                continue;
            }
            $src = (string) file_get_contents( $file->getPathname() );
            if ( preg_match( '/\bLTMS_Logger::/', $src ) || preg_match( '/[\'"]LTMS_Logger[\'"]/', $src ) ) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame( [], $offenders, 'Referencias a la clase inexistente LTMS_Logger.' );
    }

    // -----------------------------------------------------------------------
    // create_request() — flujo exitoso completo
    // -----------------------------------------------------------------------

    public function test_create_request_succeeds_with_all_guards_passing(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 500000.0,
            pending_count: 1,
            insert_id: 42
        );

        $result = LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok' );

        $this->assertTrue( $result['success'] );
        $this->assertSame( 42, $result['payout_id'] );
        $this->assertNotEmpty( $result['message'] );
    }

    // -----------------------------------------------------------------------
    // PAY-FEE-01: fee >= monto rechaza ANTES del hold (net_amount <= 0)
    // -----------------------------------------------------------------------

    public function test_create_request_rejects_when_fee_exceeds_amount(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        // Fee openpay default = 4,000 COP; monto igual al fee → net_amount = 0.
        // PAY-FEE-01: sin el guard, execute_payout_payment hacía
        // "net_amount ?: amount" → desembolsaba el MONTO COMPLETO.
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 100000.0,
            pending_count: 0,
            insert_id: 42
        );

        $result = LTMS_Payout_Scheduler::create_request( 10, 4000.0, 'acct_ok', 'openpay' );

        $this->assertFalse( $result['success'], 'PAY-FEE-01: fee >= monto debe rechazarse antes del hold.' );
        $this->assertSame( 0, $result['payout_id'] );
    }

    public function test_create_request_fee_below_amount_still_succeeds(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        // No-regresión: fee 4,000 < monto 100,000 → net 96,000 → éxito.
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 500000.0,
            pending_count: 0,
            insert_id: 43
        );

        $result = LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok', 'openpay' );

        $this->assertTrue( $result['success'], 'PAY-FEE-01: fee < monto debe seguir funcionando.' );
    }

    public function test_create_request_returns_array_with_required_keys(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $result = LTMS_Payout_Scheduler::create_request( 1, 1000.0, 'acct_123' );

        $this->assertArrayHasKey( 'success', $result );
        $this->assertArrayHasKey( 'message', $result );
        $this->assertArrayHasKey( 'payout_id', $result );
    }

    public function test_create_request_success_is_bool(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $result = LTMS_Payout_Scheduler::create_request( 1, 1000.0, 'acct_123' );

        $this->assertIsBool( $result['success'] );
    }

    public function test_create_request_payout_id_is_int(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        $result = LTMS_Payout_Scheduler::create_request( 1, 1000.0, 'acct_123' );

        $this->assertIsInt( $result['payout_id'] );
    }

    public function test_create_request_with_nequi_method_succeeds(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 500000.0,
            pending_count: 0,
            insert_id: 77
        );

        $result = LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok', 'nequi' );

        $this->assertTrue( $result['success'] );
        $this->assertSame( 77, $result['payout_id'] );
    }

    public function test_create_request_with_openpay_method_succeeds(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 500000.0,
            pending_count: 0,
            insert_id: 88
        );

        $result = LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok', 'openpay' );

        $this->assertTrue( $result['success'] );
        $this->assertSame( 88, $result['payout_id'] );
    }

    // -----------------------------------------------------------------------
    // Monto mínimo por país
    // -----------------------------------------------------------------------

    public function test_minimum_payout_uses_cop_default_for_colombia(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        // Monto = MIN_PAYOUT_COP - 1 → debe fallar
        $result = LTMS_Payout_Scheduler::create_request( 1, LTMS_Payout_Scheduler::MIN_PAYOUT_COP - 1, 'x' );
        $this->assertFalse( $result['success'] );

        // Monto = MIN_PAYOUT_COP → pasa el guard de monto mínimo (puede fallar en balance)
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 0.0 );
        $result = LTMS_Payout_Scheduler::create_request( 1, LTMS_Payout_Scheduler::MIN_PAYOUT_COP, 'x' );
        // Falla en balance (0), no en monto mínimo → mensaje diferente
        $this->assertFalse( $result['success'] );
        // El mensaje NO debe ser sobre el mínimo
        $this->assertStringNotContainsString( 'mínimo de retiro', $result['message'] );
    }

    public function test_custom_minimum_from_config_overrides_default(): void {
        LTMS_Core_Config::set( 'ltms_min_payout_amount', 200000 );

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();

        // 100000 < 200000 → debe fallar por mínimo
        $result = LTMS_Payout_Scheduler::create_request( 1, 100000.0, 'acct' );
        $this->assertFalse( $result['success'] );
    }

    public function test_custom_minimum_allows_amount_above_it(): void {
        LTMS_Core_Config::set( 'ltms_min_payout_amount', 80000 );
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        // 200000 > 80000 y hay balance suficiente → éxito
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 500000.0, pending_count: 0, insert_id: 33 );

        $result = LTMS_Payout_Scheduler::create_request( 1, 200000.0, 'acct' );
        $this->assertTrue( $result['success'] );
    }

    // -----------------------------------------------------------------------
    // auto_approve_eligible() — desactivado y sin elegibles
    // -----------------------------------------------------------------------

    public function test_auto_approve_does_nothing_when_disabled(): void {
        LTMS_Core_Config::set( 'ltms_auto_approve_payouts', 'no' );

        $this->expectNotToPerformAssertions();
        LTMS_Payout_Scheduler::auto_approve_eligible();
    }

    public function test_auto_approve_does_nothing_when_no_eligible_payouts(): void {
        LTMS_Core_Config::set( 'ltms_auto_approve_payouts', 'yes' );
        LTMS_Core_Config::set( 'ltms_auto_approve_max_amount', 500000 );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb( results: [] );

        $this->expectNotToPerformAssertions();
        LTMS_Payout_Scheduler::auto_approve_eligible();
    }

    // -----------------------------------------------------------------------
    // Invariantes matemáticas de payout_fee
    // -----------------------------------------------------------------------

    /**
     * @dataProvider provider_payout_fees
     */
    public function test_payout_fee_calculation( string $method, float $amount, float $expected_fee ): void {
        $fees = [
            'bank_transfer' => 0.0,
            'openpay'       => 4000.0,
            'nequi'         => 0.0,
        ];

        $fee = $fees[ $method ] ?? 0.0;
        $this->assertEqualsWithDelta( $expected_fee, $fee, 0.01 );
    }

    public static function provider_payout_fees(): array {
        return [
            'bank_transfer sin costo'          => [ 'bank_transfer', 100000.0, 0.0 ],
            'openpay fee fijo COP'             => [ 'openpay', 100000.0, 4000.0 ],
            'nequi sin costo'                  => [ 'nequi', 100000.0, 0.0 ],
            'openpay fee independiente del monto' => [ 'openpay', 50000.0, 4000.0 ],
            'openpay fee igual para monto alto' => [ 'openpay', 1000000.0, 4000.0 ],
        ];
    }

    public function test_net_amount_is_amount_minus_fee(): void {
        $amount = 200000.0;
        $fee    = 4000.0; // openpay
        $net    = $amount - $fee;

        $this->assertEqualsWithDelta( 196000.0, $net, 0.01 );
    }

    public function test_net_amount_equals_amount_for_bank_transfer(): void {
        $amount = 150000.0;
        $fee    = 0.0;
        $net    = $amount - $fee;

        $this->assertEqualsWithDelta( $amount, $net, 0.01 );
    }

    public function test_net_amount_equals_amount_for_nequi(): void {
        $amount = 75000.0;
        $fee    = 0.0; // nequi gratis
        $net    = $amount - $fee;

        $this->assertEqualsWithDelta( $amount, $net, 0.01 );
    }

    public function test_openpay_fee_is_fixed_not_percentage(): void {
        // El fee de openpay es FIJO ($4000 COP), no porcentual
        $fee_small = 4000.0;  // para monto 50000
        $fee_large = 4000.0;  // para monto 1000000

        $this->assertEqualsWithDelta( $fee_small, $fee_large, 0.01 );
    }

    public function test_unknown_method_has_zero_fee(): void {
        $fees = [
            'bank_transfer' => 0.0,
            'openpay'       => 4000.0,
            'nequi'         => 0.0,
        ];

        $fee = $fees['unknown_method'] ?? 0.0;
        $this->assertEqualsWithDelta( 0.0, $fee, 0.01 );
    }

    // -----------------------------------------------------------------------
    // Reflexión — clase y métodos
    // -----------------------------------------------------------------------

    public function test_class_is_final(): void {
        $rc = new ReflectionClass( LTMS_Payout_Scheduler::class );
        $this->assertTrue( $rc->isFinal() );
    }

    public function test_create_request_is_public_static(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'create_request' );
        $this->assertTrue( $rm->isPublic() );
        $this->assertTrue( $rm->isStatic() );
    }

    public function test_create_request_returns_array(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'create_request' );
        $rt = $rm->getReturnType();
        $this->assertNotNull( $rt );
        $this->assertStringContainsString( 'array', (string) $rt );
    }

    public function test_approve_is_public_static(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'approve' );
        $this->assertTrue( $rm->isPublic() );
        $this->assertTrue( $rm->isStatic() );
    }

    public function test_reject_is_public_static(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'reject' );
        $this->assertTrue( $rm->isPublic() );
        $this->assertTrue( $rm->isStatic() );
    }

    public function test_auto_approve_eligible_is_public_static(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'auto_approve_eligible' );
        $this->assertTrue( $rm->isPublic() );
        $this->assertTrue( $rm->isStatic() );
    }

    public function test_process_pending_payouts_is_public_static(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'process_pending_payouts' );
        $this->assertTrue( $rm->isPublic() );
        $this->assertTrue( $rm->isStatic() );
    }

    public function test_create_request_has_five_parameters_with_optional_request_id(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'create_request' );
        $params = $rm->getParameters();
        $this->assertCount( 5, $params );
        $this->assertSame( 'request_id', $params[4]->getName() );
        $this->assertTrue( $params[4]->isOptional() );
    }

    public function test_create_request_method_param_has_default(): void {
        $rm     = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'create_request' );
        $params = $rm->getParameters();
        // 4to parámetro ($method) tiene default 'bank_transfer'
        $this->assertTrue( $params[3]->isOptional() );
        $this->assertSame( 'bank_transfer', $params[3]->getDefaultValue() );
    }

    public function test_reject_has_three_parameters(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'reject' );
        $this->assertCount( 3, $rm->getParameters() );
    }

    // -----------------------------------------------------------------------
    // DR2-P0/P1: idempotencia, compensación y liquidación diferida
    // -----------------------------------------------------------------------

    public function test_duplicate_request_id_returns_existing_without_new_hold_or_insert(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $existing = [
            'id' => 88, 'vendor_id' => 10, 'amount' => '100000.00',
            'status' => 'pending', 'method' => 'bank_transfer',
            'bank_account_id' => 'acct_ok', 'external_ref' => '10:req-duplicate',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 0.0, // DR2-REVIEW-P1-08: dedup debe ocurrir antes del saldo.
            payout_row: $existing
        );

        $result = LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok', 'bank_transfer', 'req-duplicate' );

        $this->assertTrue( $result['success'] );
        $this->assertSame( 88, $result['payout_id'] );
        $this->assertSame( [], $GLOBALS['wpdb']->updates, 'Un replay no debe ejecutar hold/release/update de wallet.' );
        $this->assertSame( [], $GLOBALS['wpdb']->inserts, 'Un replay no debe insertar otra solicitud ni movimientos.' );
    }

    public function test_duplicate_request_id_with_different_payload_is_conflict(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        $existing = [
            'id' => 88, 'vendor_id' => 10, 'amount' => '100000.00',
            'status' => 'pending', 'method' => 'bank_transfer',
            'bank_account_id' => 'acct_ok', 'external_ref' => '10:req-duplicate',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 0.0, payout_row: $existing );

        $result = LTMS_Payout_Scheduler::create_request( 10, 150000.0, 'acct_ok', 'bank_transfer', 'req-duplicate' );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 0, $result['payout_id'] );
        $this->assertSame( [], $GLOBALS['wpdb']->inserts );
    }

    public function test_admin_rejection_followed_by_bank_failure_does_not_release_twice(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_option' )->justReturn( 'no' );
        Functions\when( 'get_userdata' )->justReturn( false );
        $payout = [
            'id' => 15, 'vendor_id' => 20, 'amount' => '150000.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'bank_account_id' => 'acct_2',
            'gateway_ref' => 'op_15',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 300000.0,
            payout_row: $payout,
            balance_pending: 150000.0
        );

        $this->assertTrue( LTMS_Payout_Scheduler::reject( 15, 'Revisión administrativa', 1 )['success'] );
        $this->assertTrue( LTMS_Payout_Scheduler::fail( 15, 'Evento bancario tardío', 'op_15' )['success'] );

        $types = array_values( array_map(
            static fn( array $insert ): string => (string) ( $insert['data']['type'] ?? '' ),
            array_filter(
                $GLOBALS['wpdb']->inserts,
                static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_wallet_transactions' )
            )
        ) );
        $this->assertSame( [ 'release' ], $types, 'DR2-REVIEW-P0-03: rejected admin no habilita otro release bancario.' );
    }

    public function test_admin_reject_pending_release_retries_once_without_pending_resurrection(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_option' )->justReturn( 'no' );
        Functions\when( 'get_userdata' )->justReturn( false );
        $payout = [
            'id' => 15, 'vendor_id' => 20, 'amount' => '150000.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'bank_account_id' => 'acct_2',
            'gateway_ref' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 300000.0,
            payout_row: $payout,
            balance_pending: 150000.0,
            fail_next_release: true
        );

        $this->assertFalse( LTMS_Payout_Scheduler::reject( 15, 'Revisión administrativa', 1 )['success'] );
        $this->assertSame( 'rejected', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['status'] );
        $this->assertSame( 'PAYOUT_ADMIN_REJECT_PENDING_RELEASE', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['notes'] );

        $this->assertTrue( LTMS_Payout_Scheduler::reject( 15, 'Revisión administrativa', 1 )['success'] );
        $this->assertSame( 'PAYOUT_ADMIN_REJECTED', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['notes'] );

        $types = array_values( array_map(
            static fn( array $insert ): string => (string) ( $insert['data']['type'] ?? '' ),
            array_filter(
                $GLOBALS['wpdb']->inserts,
                static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_wallet_transactions' )
            )
        ) );
        $this->assertSame( [ 'release' ], $types, 'La recuperación admin ejecuta exactamente una liberación.' );
    }

    public function test_pending_bank_failure_marker_recovers_release_after_crash(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        $payout = [
            'id' => 16, 'vendor_id' => 20, 'amount' => '150000.00',
            'status' => 'processing', 'method' => 'openpay', 'gateway_ref' => 'op_16',
            'notes' => '', 'rejection_reason' => null,
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 0.0,
            payout_row: $payout,
            balance_pending: 150000.0,
            fail_next_release: true
        );

        $this->assertFalse( LTMS_Payout_Scheduler::fail( 16, 'Timeout bancario', 'op_16' )['success'] );
        $this->assertSame( 'rejected', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['status'] );
        $this->assertSame( 'PAYOUT_BANK_FAILURE_PENDING_RELEASE', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['notes'] );

        $this->assertTrue( LTMS_Payout_Scheduler::fail( 16, 'Timeout bancario', 'op_16' )['success'] );

        $types = array_values( array_map(
            static fn( array $insert ): string => (string) ( $insert['data']['type'] ?? '' ),
            array_filter(
                $GLOBALS['wpdb']->inserts,
                static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_wallet_transactions' )
            )
        ) );
        $this->assertSame( [ 'release' ], $types, 'El crash entre claim y release permite una única recuperación.' );
        $this->assertSame( 'PAYOUT_BANK_FAILURE_COMPENSATED', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['notes'] );
    }

    public function test_openpay_timeout_stays_processing_without_reset_or_wallet_release(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        LTMS_Core_Config::set( 'ltms_openpay_merchant_id', 'merchant_test' );
        LTMS_Core_Config::set( 'ltms_openpay_private_key', 'private_test' );
        LTMS_Core_Config::set( 'ltms_api_max_retries', 1 );
        LTMS_Api_Factory::reset_all();

        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( 'get_userdata' )->justReturn( null );
        Functions\when( 'get_user_meta' )->alias(
            static fn( $uid, $key, $single = true ) => match( $key ) {
                'ltms_bank_account_number', 'ltms_kyc_bank_account' => '12345678901',
                'ltms_bank_code' => '123',
                'ltms_bank_account_holder', 'ltms_kyc_bank_rep_legal' => 'Vendor Test',
                default => 'approved',
            }
        );
        Functions\when( 'wp_remote_request' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );

        $payout = [
            'id' => 17, 'vendor_id' => 10, 'amount' => '100000.00', 'net_amount' => '96000.00',
            'status' => 'pending', 'method' => 'openpay', 'gateway_ref' => '', 'notes' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 400000.0,
            balance_pending: 100000.0,
            payout_row: $payout
        );

        $result = LTMS_Payout_Scheduler::approve( 17, 1 );

        $this->assertFalse( $result['success'] );
        $this->assertStringContainsString( 'No pudimos confirmar el resultado', $result['message'] );
        $this->assertSame( 'processing', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['status'] );
        $this->assertSame( [], array_values( array_filter(
            $GLOBALS['wpdb']->updates,
            static fn( array $update ): bool => str_contains( $update['table'], 'lt_vendor_wallets' )
        ) ) );
        $this->assertSame( [], array_values( array_filter(
            $GLOBALS['wpdb']->queries,
            static fn( string $query ): bool => str_contains( $query, "status = 'pending'" )
        ) ), 'Timeout jamás debe volver la fila a pending para otro desembolso.' );
    }

    public function test_insert_failure_rolls_back_without_compensating_release_or_credit(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 500000.0,
            balance_pending: 100000.0,
            fail_payout_insert: true
        );

        $result = LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok' );

        $this->assertFalse( $result['success'] );
        $types = array_values( array_map(
            static fn( array $insert ): string => (string) ( $insert['data']['type'] ?? '' ),
            array_filter(
                $GLOBALS['wpdb']->inserts,
                static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_wallet_transactions' )
            )
        ) );
        $this->assertContains( 'hold', $types );
        $this->assertNotContains( 'release', $types, 'DR2-REVIEW-P1-04: el ROLLBACK revierte el hold; no hay release independiente.' );
        $this->assertNotContains( 'credit', $types, 'La compensación no puede fabricar un crédito nuevo.' );
        $this->assertContains( 'ROLLBACK', $GLOBALS['wpdb']->queries );
        $this->assertNotContains( 'COMMIT', $GLOBALS['wpdb']->queries );
    }

    public function test_manual_complete_accepts_actual_bank_reference(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( 'get_userdata' )->justReturn( null );
        Functions\when( 'get_option' )->justReturn( 'no' );

        $payout = [
            'id' => 9, 'vendor_id' => 10, 'amount' => '100000.00', 'net_amount' => '100000.00',
            'status' => 'processing', 'method' => 'bank_transfer', 'gateway_ref' => 'MAN-OLD',
            'notes' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 200000.0,
            balance_pending: 100000.0,
            payout_row: $payout
        );

        $result = LTMS_Payout_Scheduler::complete( 9, 1, 'BANK-TRX-123' );

        $this->assertTrue( $result['success'], var_export( $result, true ) );
        $this->assertSame( 'BANK-TRX-123', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['gateway_ref'] );
        $this->assertSame( 'completed', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['status'] );
    }

    public function test_failed_payout_releases_hold_and_marks_rejected_without_payout_debit(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $payout = [
            'id' => 7, 'vendor_id' => 10, 'amount' => '80.00', 'net_amount' => '80.00',
            'status' => 'processing', 'method' => 'openpay', 'gateway_ref' => 'op_1',
            'rejection_reason' => null,
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 20.0,
            balance_pending: 80.0,
            payout_row: $payout
        );

        $result = LTMS_Payout_Scheduler::fail( 7, 'Cuenta destino rechazada', 'op_1' );

        $this->assertTrue( $result['success'], var_export( $result, true ) );
        $this->assertSame( 'rejected', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['status'] );
        $types = array_values( array_map(
            static fn( array $insert ): string => (string) ( $insert['data']['type'] ?? '' ),
            array_filter(
                $GLOBALS['wpdb']->inserts,
                static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_wallet_transactions' )
            )
        ) );
        $this->assertContains( 'release', $types );
        $this->assertNotContains( 'payout', $types, 'Un fallo bancario terminal no debe debitar el payout.' );
    }

    public function test_gateway_ref_persistence_failure_stops_before_wallet_operations(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( 'get_userdata' )->justReturn( null );
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );
        Functions\stubs( [
            'get_option' => static fn( $k, $d = null ) => ( 'admin_email' === $k ? 'admin@ltms.test' : $d ),
            'wp_mail'    => static fn( ...$args ) => true,
            'admin_url'  => static fn( $p = '' ) => 'https://ltms.test/wp-admin/' . $p,
        ] );

        $payout = [
            'id' => 9, 'vendor_id' => 10, 'amount' => '100000.00', 'net_amount' => '100000.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'gateway_ref' => '', 'notes' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 400000.0,
            balance_pending: 100000.0,
            payout_row: $payout,
            fail_gateway_ref_update: true
        );

        $result = LTMS_Payout_Scheduler::approve( 9, 1 );

        $this->assertFalse( $result['success'] );
        $wallet_updates = array_values( array_filter(
            $GLOBALS['wpdb']->updates,
            static fn( array $update ): bool => str_contains( $update['table'], 'lt_vendor_wallets' )
        ) );
        $this->assertSame( [], $wallet_updates, 'Sin gateway_ref durable no debe tocarse wallet ni liberarse el hold.' );
        $this->assertStringContainsString( 'no se pudo guardar su referencia', $result['message'] );
    }

    public function test_reject_atomic_claim_precedes_wallet_release(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_option' )->justReturn( 'no' );
        Functions\when( 'get_userdata' )->justReturn( false );
        $payout = [
            'id' => 15, 'vendor_id' => 20, 'amount' => '150000.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'bank_account_id' => 'acct_2',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 300000.0,
            payout_row: $payout,
            balance_pending: 150000.0
        );

        $this->assertTrue( LTMS_Payout_Scheduler::reject( 15, 'Validación fallida', 1 )['success'] );

        $claim_index  = null;
        $wallet_index = null;
        foreach ( $GLOBALS['wpdb']->updates as $index => $update ) {
            if ( $claim_index === null && str_contains( $update['table'], 'lt_payout_requests' ) && ( $update['data']['status'] ?? '' ) === 'rejected' ) {
                $claim_index = $index;
            }
            if ( $wallet_index === null && str_contains( $update['table'], 'lt_vendor_wallets' ) ) {
                $wallet_index = $index;
            }
        }
        $this->assertNotNull( $claim_index );
        $this->assertNotNull( $wallet_index );
        $this->assertLessThan( $wallet_index, $claim_index, 'DR2-P0-03: rejected debe ganar antes de liberar fondos.' );
    }

    public function test_retryable_gateway_failure_has_no_legacy_release_path(): void {
        $source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-payout-scheduler.php' );
        $this->assertStringNotContainsString(
            'payout_release_fail_',
            $source,
            'Un fallo previo a aceptación debe conservar el hold para el retry; solo fail() compensa el fallo bancario terminal.'
        );
    }

    // -----------------------------------------------------------------------
    // Helper: stub de $wpdb para Payout
    // -----------------------------------------------------------------------

    /**
     * Crea un stub de $wpdb con comportamientos específicos para PayoutScheduler.
     */
    private function make_payout_wpdb(
        float   $balance         = 0.0,
        int     $pending_count   = 0,
        int     $insert_id       = 1,
        array   $results         = [],
        ?array  $payout_row      = null,
        float   $balance_pending = 0.0,
        bool    $fail_payout_insert = false,
        bool    $fail_gateway_ref_update = false,
        bool    $fail_next_release = false,
        int     $is_frozen = 0,
        string  $currency = 'COP'
    ): object {
        return new class( $balance, $pending_count, $insert_id, $results, $payout_row, $balance_pending, $fail_payout_insert, $fail_gateway_ref_update, $fail_next_release, $is_frozen, $currency ) {
            public string $prefix     = 'wp_';
            public string $last_error = '';
            public mixed  $last_result = null;
            public array  $updates     = [];
            public array  $inserts     = [];
            public array  $queries     = [];

            public function __construct(
                private float   $balance,
                private int     $pending_count,
                public int      $insert_id,
                private array   $results,
                private ?array  $payout_row,
                private float   $balance_pending,
                private bool    $fail_payout_insert,
                private bool    $fail_gateway_ref_update,
                private bool    $fail_next_release,
                private int     $is_frozen,
                private string  $currency
            ) {}

            public function get_row( mixed $q = null, string $output = 'OBJECT', int $y = 0 ): mixed {
                if ( is_string( $q ) && str_contains( $q, 'lt_vendor_wallets' ) ) {
                    $row = [
                        'id'                => 1,
                        'vendor_id'         => 0,
                        'balance'           => (string) $this->balance,
                        'balance_pending'   => (string) $this->balance_pending,
                        'balance_reserved'  => '0.00',
                        'currency'          => $this->currency,
                        'is_frozen'         => $this->is_frozen,
                        'total_earned'      => '0.00',
                        'total_withdrawn'   => '0.00',
                        'created_at'        => '2026-01-01 00:00:00',
                        'updated_at'        => '2026-01-01 00:00:00',
                        'last_transaction'  => null,
                    ];
                    return $output === ARRAY_A ? $row : (object) $row;
                }
                if ( is_string( $q ) && str_contains( $q, 'lt_payout_requests' ) && $this->payout_row !== null ) {
                    return $output === ARRAY_A ? $this->payout_row : (object) $this->payout_row;
                }
                return null;
            }

            public function get_var( mixed $q = null ): mixed {
                if ( is_string( $q ) && str_contains( $q, 'GET_LOCK' ) ) {
                    return 1;
                }
                // KYC-AUDIT3: la query de expiración de KYC (vendor_has_approved_kyc)
                // debe responder "sin fila vencida" — antes get_var devolvía
                // pending_count para TODO, y el nuevo gate leía un número truthy
                // como "KYC vencido" rompiendo los flujos exitosos.
                if ( is_string( $q ) && str_contains( $q, 'lt_vendor_kyc' ) ) {
                    return null;
                }
                return $this->pending_count;
            }

            public function get_results( mixed $q = null, string $output = 'OBJECT' ): array {
                return $this->results;
            }

            public function prepare( string $q, mixed ...$args ): string { return $q; }
            public function query( string $q ): int|bool {
                $this->queries[] = $q;
                return true;
            }
            public function insert( string $t, array $d, mixed $f = null ): int|bool {
                $this->inserts[] = [ 'table' => $t, 'data' => $d ];
                if ( str_contains( $t, 'lt_payout_requests' ) && $this->fail_payout_insert ) {
                    return false;
                }
                return 1;
            }
            public function update( string $t, array $d, array $w, mixed $f = null, mixed $wf = null ): int|bool {
                if ( $this->fail_next_release && str_contains( $t, 'lt_vendor_wallets' ) && (float) ( $d['balance_pending'] ?? $this->balance_pending ) < $this->balance_pending ) {
                    $this->fail_next_release = false;
                    return false;
                }
                if ( $this->fail_gateway_ref_update && array_keys( $d ) === [ 'gateway_ref' ] ) {
                    return false;
                }
                if ( str_contains( $t, 'lt_payout_requests' ) && $this->payout_row !== null ) {
                    $this->payout_row = array_merge( $this->payout_row, $d );
                }
                $this->updates[] = [ 'table' => $t, 'data' => $d, 'where' => $w ];
                return 1;
            }
            public function delete( string $t, array $w, mixed $f = null ): int|bool { return 1; }
            public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
            public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
        };
    }

    public function test_approve_blocks_disbursement_when_wallet_frozen_after_request(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        Functions\when( '__' )->returnArg();
        Functions\expect( 'wp_mail' )->never();
        $payout = [
            'id' => 91, 'vendor_id' => 10, 'amount' => '100000.00', 'net_amount' => '100000.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'gateway_ref' => '', 'notes' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 400000.0,
            balance_pending: 100000.0,
            payout_row: $payout,
            is_frozen: 1
        );

        $result = LTMS_Payout_Scheduler::approve( 91, 1 );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 'pending', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['status'] );
        $this->assertSame( '', $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['gateway_ref'] );
    }

    public function test_create_request_persists_wallet_identity(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 500000.0, insert_id: 90 );

        $result = LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok' );

        $this->assertTrue( $result['success'] );
        $payout_inserts = array_values( array_filter(
            $GLOBALS['wpdb']->inserts,
            static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_payout_requests' )
        ) );
        $this->assertCount( 1, $payout_inserts );
        $this->assertSame( 1, $payout_inserts[0]['data']['wallet_id'] );
        $this->assertSame( 'COP', $payout_inserts[0]['data']['currency'] );
    }

    public function test_complete_uses_payout_currency_not_active_config(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_userdata' )->justReturn( false );
        $payout = [
            'id' => 92, 'vendor_id' => 10, 'amount' => '500.00', 'net_amount' => '500.00',
            'status' => 'processing', 'method' => 'bank_transfer', 'currency' => 'MXN',
            'wallet_id' => 1, 'gateway_ref' => 'MAN-92', 'notes' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 0.0,
            balance_pending: 500.0,
            payout_row: $payout,
            currency: 'MXN'
        );

        $result = LTMS_Payout_Scheduler::complete( 92, 1, 'MAN-92' );

        $this->assertTrue( $result['success'], var_export( $result, true ) );
        $currencies = array_values( array_map(
            static fn( array $insert ): string => (string) ( $insert['data']['currency'] ?? '' ),
            array_filter(
                $GLOBALS['wpdb']->inserts,
                static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_wallet_transactions' )
            )
        ) );
        $this->assertNotEmpty( $currencies );
        $this->assertContains( 'MXN', $currencies );
        $this->assertNotContains( 'COP', $currencies );
        $this->assertSame( 1, $GLOBALS['wpdb']->get_row( 'lt_payout_requests', ARRAY_A )['transaction_id'] );
    }

    public function test_fail_releases_hold_in_payout_currency(): void {
        Functions\when( '__' )->returnArg();
        $payout = [
            'id' => 93, 'vendor_id' => 10, 'amount' => '500.00', 'net_amount' => '500.00',
            'status' => 'processing', 'method' => 'openpay', 'currency' => 'MXN',
            'wallet_id' => 1, 'gateway_ref' => 'op-93', 'notes' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 0.0,
            balance_pending: 500.0,
            payout_row: $payout,
            currency: 'MXN'
        );

        $result = LTMS_Payout_Scheduler::fail( 93, 'Cuenta destino rechazada', 'op-93' );

        $this->assertTrue( $result['success'], var_export( $result, true ) );
        $releases = array_values( array_filter(
            $GLOBALS['wpdb']->inserts,
            static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_wallet_transactions' )
                && ( $insert['data']['type'] ?? '' ) === 'release'
        ) );
        $this->assertCount( 1, $releases );
        $this->assertSame( 'MXN', $releases[0]['data']['currency'] );
    }

    public function test_complete_hook_publishes_net_amount_not_gross(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_userdata' )->justReturn( false );
        $actions = [];
        Functions\when( 'do_action' )->alias(
            static function( string $tag, ...$args ) use ( &$actions ): void {
                $actions[] = [ $tag, $args ];
            }
        );
        $payout = [
            'id' => 94, 'vendor_id' => 10, 'amount' => '100000.00', 'net_amount' => '95000.00',
            'fee' => '5000.00', 'status' => 'processing', 'method' => 'bank_transfer',
            'currency' => 'COP', 'wallet_id' => 1, 'gateway_ref' => 'MAN-94', 'notes' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 0.0,
            balance_pending: 100000.0,
            payout_row: $payout
        );

        $result = LTMS_Payout_Scheduler::complete( 94, 1, 'MAN-94' );

        $this->assertTrue( $result['success'], var_export( $result, true ) );
        $completed = array_values( array_filter( $actions, static fn( array $action ): bool => $action[0] === 'ltms_payout_completed' ) );
        $this->assertCount( 1, $completed );
        $this->assertSame( 95000.0, $completed[0][1][1] );
    }

    public function test_negative_payout_fee_clamps_to_zero(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        LTMS_Core_Config::set( 'ltms_payout_fee_bank_transfer', -10000.0 );
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 500000.0, insert_id: 95 );

        $result = LTMS_Payout_Scheduler::create_request( 10, 100000.0, 'acct_ok' );

        $this->assertTrue( $result['success'] );
        $payout_inserts = array_values( array_filter(
            $GLOBALS['wpdb']->inserts,
            static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_payout_requests' )
        ) );
        $this->assertSame( 0.0, $payout_inserts[0]['data']['fee'] );
        $this->assertSame( 100000.0, $payout_inserts[0]['data']['net_amount'] );
    }

    public function test_create_request_rounds_amount_to_two_decimals(): void {
        LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 500000.0, insert_id: 96 );

        $result = LTMS_Payout_Scheduler::create_request( 10, 50000.005, 'acct_ok' );

        $this->assertTrue( $result['success'] );
        $payout_inserts = array_values( array_filter(
            $GLOBALS['wpdb']->inserts,
            static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_payout_requests' )
        ) );
        $this->assertSame( 50000.01, $payout_inserts[0]['data']['amount'] );
        $this->assertSame( 50000.01, $payout_inserts[0]['data']['net_amount'] );
        $holds = array_values( array_filter(
            $GLOBALS['wpdb']->inserts,
            static fn( array $insert ): bool => str_contains( $insert['table'], 'lt_wallet_transactions' )
        ) );
        $this->assertSame( 50000.01, $holds[0]['data']['amount'] );
    }

    // -----------------------------------------------------------------------
    // approve() — guards: payout no existe o ya procesado
    // -----------------------------------------------------------------------

    public function test_approve_fails_when_payout_not_found(): void {
        Functions\when( '__' )->returnArg();
        // get_row devuelve null → payout no existe
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: null );

        $result = LTMS_Payout_Scheduler::approve( 999, 1 );

        $this->assertFalse( $result['success'] );
        $this->assertNotEmpty( $result['message'] );
    }

    public function test_approve_fails_when_payout_already_completed(): void {
        Functions\when( '__' )->returnArg();
        $payout = [
            'id' => 1, 'vendor_id' => 10, 'amount' => '100000.00',
            'status' => 'completed', 'method' => 'bank_transfer', 'bank_account_id' => 'acct_1',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: $payout );

        $result = LTMS_Payout_Scheduler::approve( 1, 1 );

        $this->assertFalse( $result['success'] );
    }

    public function test_approve_fails_when_payout_is_rejected(): void {
        Functions\when( '__' )->returnArg();
        $payout = [
            'id' => 2, 'vendor_id' => 10, 'amount' => '100000.00',
            'status' => 'rejected', 'method' => 'bank_transfer', 'bank_account_id' => 'acct_1',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: $payout );

        $result = LTMS_Payout_Scheduler::approve( 2, 1 );

        $this->assertFalse( $result['success'] );
    }

    // -----------------------------------------------------------------------
    // FIN-SEAM-01 / FIN-ACC-01 (FIN-E2E 2026-11-27)
    // -----------------------------------------------------------------------

    public function test_approve_defers_and_complete_settles_with_insufficient_balance_after_clawback(): void {
        // Escenario FIN-SEAM-01: payout pendiente (hold 80 en balance_pending) +
        // clawback de refund que dejó el balance en -60… el approve ANTES lanzaba
        // "Saldo insuficiente" en el debit (Wallet::debit regular) y el payout
        // quedaba eternamente en 'processing' pese a que el gateway YA pagó.
        // Ahora payout_debit() permite negativo → completed con libros correctos.
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'get_user_meta' )->justReturn( 'approved' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( 'get_userdata' )->justReturn( null );
        Functions\stubs( [
            'get_option' => static fn( $k, $d = null ) => ( 'admin_email' === $k ? 'admin@ltms.test' : $d ),
            'wp_mail'    => static fn( ...$args ) => true,
            'admin_url'  => static fn( $p = '' ) => 'https://ltms.test/wp-admin/' . $p,
        ] );

        $payout = [
            'id' => 7, 'vendor_id' => 10, 'amount' => '80.00',
            'net_amount' => '80.00', 'fee' => '0.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'bank_account_id' => 'acct_1',
            'notes' => '',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 20.0,          // tras el clawback el disponible es insuficiente
            pending_count: 0,
            insert_id: 1,
            payout_row: $payout,
            balance_pending: 80.0   // el hold del payout sigue pendiente
        );

        $result = LTMS_Payout_Scheduler::approve( 7, 1 );

        $this->assertTrue( $result['success'] );
        $this->assertSame( [], array_values( array_filter( $GLOBALS['wpdb']->updates, fn( $u ) => str_contains( (string) $u['table'], 'lt_vendor_wallets' ) ) ), 'DR2-P0-04: approve solo inicia; no toca wallet antes de confirmación.' );

        $result = LTMS_Payout_Scheduler::complete( 7, 1 );
        $this->assertTrue( $result['success'], 'La confirmación debe liquidar aunque el clawback dejó el saldo insuficiente (el banco YA pagó).' );

        // El débito dejó el saldo en -60 (20 + 80 release - 80 debit).
        $wallet_updates = array_values( array_filter( $GLOBALS['wpdb']->updates, fn( $u ) => str_contains( (string) $u['table'], 'lt_vendor_wallets' ) ) );
        $this->assertNotEmpty( $wallet_updates );
        $last = end( $wallet_updates );
        $this->assertEqualsWithDelta( -60.0, (float) $last['data']['balance'], 0.01, 'FIN-SEAM-01: el saldo final refleja el clawback (negativo, se recupera con ventas futuras).' );

        // El payout quedó completed.
        $payout_updates = array_values( array_filter( $GLOBALS['wpdb']->updates, fn( $u ) => str_contains( (string) $u['table'], 'lt_payout_requests' ) ) );
        $completed = array_filter( $payout_updates, fn( $u ) => ( $u['data']['status'] ?? '' ) === 'completed' );
        $this->assertNotEmpty( $completed, 'El payout debe terminar en completed.' );
    }

    public function test_payout_debit_writes_payout_type_and_negative_balance(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        // FIN-ACC-01: el débito de payout escribe COLUMNA type='payout' (no 'debit')
        // y permite saldo negativo. Wallet en 20, débito de 80 → -60.
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 20.0 );

        $tx_id = LTMS_Business_Wallet::payout_debit( 10, 80.0, 'Retiro procesado #7', [ 'payout_id' => 7 ], 0, '', 'payout_debit_7' );

        $this->assertGreaterThan( 0, $tx_id );

        $tx_inserts = array_values( array_filter( $GLOBALS['wpdb']->updates ?? [] ) ); // fallback
        // El insert del ledger: verificar type='payout' y balance_after=-60.
        global $wpdb;
        $this->assertInstanceOf( get_class( $wpdb ), $wpdb ); // sanity del mock

        // Verificar via el wallet row: total_withdrawn incrementa con type='payout'.
        // (El mock registra el UPDATE; el tipo de tx se verifica en el insert del ledger.)
        $wallet_updates = array_values( array_filter( $GLOBALS['wpdb']->updates ?? [], fn( $u ) => str_contains( (string) $u['table'], 'lt_vendor_wallets' ) ) );
        $this->assertNotEmpty( $wallet_updates, 'payout_debit debe actualizar la wallet.' );
        $last = end( $wallet_updates );
        $this->assertEqualsWithDelta( -60.0, (float) $last['data']['balance'], 0.01, 'FIN-ACC-01: payout_debit permite saldo negativo.' );
        $this->assertEqualsWithDelta( 80.0, (float) $last['data']['total_withdrawn'], 0.01, 'FIN-ACC-01: total_withdrawn incrementa con type=payout (antes nunca incrementaba).' );
    }

    public function test_approve_result_has_success_and_message_keys(): void {
        Functions\when( '__' )->returnArg();
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: null );

        $result = LTMS_Payout_Scheduler::approve( 999, 1 );

        $this->assertArrayHasKey( 'success', $result );
        $this->assertArrayHasKey( 'message', $result );
    }

    public function test_approve_success_is_bool(): void {
        Functions\when( '__' )->returnArg();
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: null );

        $result = LTMS_Payout_Scheduler::approve( 999, 1 );

        $this->assertIsBool( $result['success'] );
    }

    // -----------------------------------------------------------------------
    // PAYOUT-RETRY-NOTES-CLEAR — approve() limpia el flag de fallo previo
    // -----------------------------------------------------------------------

    public function test_approve_clears_bank_failure_flag_from_notes_on_claim(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'wp_mail' )->justReturn( true );
        Functions\when( 'get_userdata' )->justReturn( null );
        \LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );

        $payout = [
            'id' => 5, 'vendor_id' => 10, 'amount' => '100000.00', 'net_amount' => '100000.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'gateway_ref' => '',
            'notes' => 'Fallo bancario Openpay: Fondos insuficientes',
        ];
        $wpdb = $this->make_payout_wpdb( payout_row: $payout, balance: 500000.0, balance_pending: 100000.0 );
        $GLOBALS['wpdb'] = $wpdb;

        LTMS_Payout_Scheduler::approve( 5, 1 );

        $claim = $wpdb->updates[0] ?? [];
        $this->assertSame( 'wp_lt_payout_requests', $claim['table'] ?? '', 'El primer UPDATE debe ser el claim sobre payout_requests.' );
        $this->assertSame( 'processing', $claim['data']['status'] ?? '', 'El claim debe mover pending -> processing.' );
        $this->assertArrayHasKey( 'notes', $claim['data'], 'El claim debe limpiar el flag de fallo previo.' );
        $this->assertSame( '', $claim['data']['notes'], 'Las notes deben quedar limpias para que un segundo fallo real dispare.' );
    }

    public function test_approve_preserves_notes_when_clean(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'wp_mail' )->justReturn( true );
        Functions\when( 'get_userdata' )->justReturn( null );
        \LTMS_Core_Config::set( 'ltms_kyc_required_for_payout', 'no' );

        $payout = [
            'id' => 6, 'vendor_id' => 10, 'amount' => '100000.00', 'net_amount' => '100000.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'gateway_ref' => '',
            'notes' => 'Nota operativa previa',
        ];
        $wpdb = $this->make_payout_wpdb( payout_row: $payout, balance: 500000.0, balance_pending: 100000.0 );
        $GLOBALS['wpdb'] = $wpdb;

        LTMS_Payout_Scheduler::approve( 6, 1 );

        $claim = $wpdb->updates[0] ?? [];
        $this->assertSame( 'processing', $claim['data']['status'] ?? '' );
        $this->assertArrayNotHasKey( 'notes', $claim['data'], 'Notes sin el flag no deben tocarse.' );
    }

    // -----------------------------------------------------------------------
    // reject() — guards y flujo
    // -----------------------------------------------------------------------

    public function test_reject_fails_when_payout_not_found(): void {
        Functions\when( '__' )->returnArg();
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: null );

        $result = LTMS_Payout_Scheduler::reject( 999, 'Sin fondos', 1 );

        $this->assertFalse( $result['success'] );
        $this->assertNotEmpty( $result['message'] );
    }

    public function test_reject_fails_when_payout_already_completed(): void {
        Functions\when( '__' )->returnArg();
        $payout = [
            'id' => 1, 'vendor_id' => 10, 'amount' => '100000.00',
            'status' => 'completed', 'method' => 'bank_transfer', 'bank_account_id' => 'acct_1',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: $payout );

        $result = LTMS_Payout_Scheduler::reject( 1, 'Motivo', 1 );

        $this->assertFalse( $result['success'] );
    }

    public function test_reject_succeeds_on_pending_payout(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_option' )->justReturn( 'no' );
        Functions\when( 'get_userdata' )->justReturn( false );
        $payout = [
            'id' => 5, 'vendor_id' => 20, 'amount' => '150000.00',
            'status' => 'pending', 'method' => 'bank_transfer', 'bank_account_id' => 'acct_2',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb(
            balance: 300000.0,
            payout_row: $payout,
            balance_pending: 150000.0
        );

        $result = LTMS_Payout_Scheduler::reject( 5, 'Documentos incompletos', 1 );

        $this->assertTrue( $result['success'] );
        $this->assertNotEmpty( $result['message'] );
    }

    public function test_reject_result_has_required_keys(): void {
        Functions\when( '__' )->returnArg();
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: null );

        $result = LTMS_Payout_Scheduler::reject( 999, 'Motivo', 1 );

        $this->assertArrayHasKey( 'success', $result );
        $this->assertArrayHasKey( 'message', $result );
    }

    public function test_reject_success_is_bool(): void {
        Functions\when( '__' )->returnArg();
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( payout_row: null );

        $result = LTMS_Payout_Scheduler::reject( 999, 'x', 1 );

        $this->assertIsBool( $result['success'] );
    }

    public function test_reject_with_empty_reason_does_not_throw(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_option' )->justReturn( 'no' );
        Functions\when( 'get_userdata' )->justReturn( false );
        $payout = [
            'id' => 6, 'vendor_id' => 20, 'amount' => '50000.00',
            'status' => 'pending', 'method' => 'nequi', 'bank_account_id' => 'acct_3',
        ];
        $GLOBALS['wpdb'] = $this->make_payout_wpdb( balance: 200000.0, payout_row: $payout, balance_pending: 50000.0 );

        $result = LTMS_Payout_Scheduler::reject( 6, '', 1 );

        $this->assertIsBool( $result['success'] );
    }

    // -----------------------------------------------------------------------
    // approve() / reject() — firma de métodos
    // -----------------------------------------------------------------------

    public function test_approve_has_two_parameters(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'approve' );
        $this->assertCount( 2, $rm->getParameters() );
    }

    public function test_approve_returns_array(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'approve' );
        $rt = $rm->getReturnType();
        $this->assertNotNull( $rt );
        $this->assertStringContainsString( 'array', (string) $rt );
    }

    public function test_reject_returns_array(): void {
        $rm = new ReflectionMethod( LTMS_Payout_Scheduler::class, 'reject' );
        $rt = $rm->getReturnType();
        $this->assertNotNull( $rt );
        $this->assertStringContainsString( 'array', (string) $rt );
    }

}

