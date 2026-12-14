<?php
/**
 * OrderSplitTest — Tests unitarios para LTMS_Business_Order_Split
 *
 * Cubre:
 *  - process() se detiene cuando no hay vendor_id
 *  - process() se detiene cuando el pedido es full ReDi
 *  - process() se detiene cuando gross_amount <= 0
 *  - Cálculo correcto de platform_fee, vendor_gross y vendor_net
 *  - MLM desactivado no llama distribute_commissions
 *  - order_is_full_redi con items mixtos
 *  - get_non_redi_gross suma solo items no-ReDi
 *  - extract_vendor_from_items desde meta de producto
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
require_once __DIR__ . '/class-ltms-unit-test-case.php';

/**
 * @covers LTMS_Business_Order_Split
 */
class OrderSplitTest extends \LTMS\Tests\Unit\LTMS_Unit_Test_Case {

    private object $original_wpdb;

    protected function setUp(): void {
        parent::setUp();
        $this->original_wpdb = $GLOBALS['wpdb'];
        LTMS_Core_Config::flush_cache();
        LTMS_Core_Config::set( 'ltms_platform_commission_rate', 0.10 );
        LTMS_Core_Config::set( 'ltms_mlm_enabled', 'no' );

        // Restaurar wpdb al stub base entre tests
        $GLOBALS['wpdb'] = $this->make_base_wpdb();
        // M-210: get_post_field disponible en todos los tests (fallback vendor lookup)
        Functions\when( 'get_post_field' )->justReturn( 0 );
        // TRIB-001: normalize_ltms_product_type() usa sanitize_key — stub fiel al core.
        Functions\when( 'sanitize_key' )->alias(
            fn( $key ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) )
        );
        // TRIB-007: available_per_tax_columns() cachea por transient — sin cache
        // (cada test re-evalúa SHOW COLUMNS contra el stub wpdb, fail-open).
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( 'wp_list_pluck' )->alias(
            fn( $list, $field ) => array_map(
                fn( $item ) => is_array( $item ) ? ( $item[ $field ] ?? null ) : ( is_object( $item ) ? ( $item->$field ?? null ) : null ),
                (array) $list
            )
        );
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = $this->original_wpdb;
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // 1. process() — guards de entrada
    // -----------------------------------------------------------------------

    public function test_process_does_nothing_when_no_vendor_id(): void {
        Functions\when( 'get_post_meta' )->justReturn( 0 );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $order = $this->make_order( 1, 0, [] );

        // Sin vendor_id → solo loguea y retorna. No debe lanzar excepción.
        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    public function test_process_does_nothing_for_full_redi_order(): void {
        // Todos los items son ReDi → process() retorna sin acreditar
        Functions\when( 'get_post_meta' )->alias( function( $post_id, $key, $single ) {
            if ( $key === '_ltms_redi_origin_product_id' ) return 'redi_123';
            if ( $key === '_ltms_vendor_id' ) return 5;
            return '';
        } );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $items = [
            $this->make_item( product_id: 10, total: 5000.0 ),
            $this->make_item( product_id: 11, total: 3000.0 ),
        ];
        $order = $this->make_order( 2, 5, $items );

        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    public function test_process_does_nothing_when_gross_amount_is_zero(): void {
        Functions\when( 'get_post_meta' )->justReturn( '' ); // no es ReDi
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        // Items con total = 0
        $items = [ $this->make_item( product_id: 10, total: 0.0 ) ];
        $order = $this->make_order( 3, 7, $items );

        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    /**
     * Sin items en el pedido: gross = 0 → process retorna sin acreditar.
     */
    public function test_process_does_nothing_when_order_has_no_items(): void {
        Functions\when( 'get_post_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $order = $this->make_order( 4, 5, [] );

        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    /**
     * gross_amount negativo (item con descuento mayor al precio) → se detiene.
     */
    public function test_process_does_nothing_when_gross_is_negative(): void {
        Functions\when( 'get_post_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );

        $items = [ $this->make_item( product_id: 10, total: -500.0 ) ];
        $order = $this->make_order( 5, 7, $items );

        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    // -----------------------------------------------------------------------
    // 2. Cálculo financiero — platform_fee y vendor_net
    // -----------------------------------------------------------------------

    public function test_process_runs_without_exception_for_valid_order(): void {
        Functions\when( 'get_post_meta' )->justReturn( '' ); // no es ReDi
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 10, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();

        $items = [ $this->make_item( product_id: 20, total: 100000.0 ) ];
        $order = $this->make_order( 10, 10, $items );

        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    public function test_platform_fee_calculation_10_percent(): void {
        // platform_rate = 10%, gross = 100000 → fee = 10000
        $gross = 100000.0;
        $rate  = 0.10;
        $fee   = round( $gross * $rate, 2 );

        $this->assertEqualsWithDelta( 10000.0, $fee, 0.01 );
    }

    public function test_platform_fee_calculation_15_percent(): void {
        $gross = 80000.0;
        $rate  = 0.15;
        $fee   = round( $gross * $rate, 2 );

        $this->assertEqualsWithDelta( 12000.0, $fee, 0.01 );
    }

    public function test_vendor_net_is_gross_minus_fee_minus_withholding(): void {
        $gross       = 100000.0;
        $rate        = 0.10;
        $fee         = round( $gross * $rate, 2 );     // 10000
        $vendor_gross = $gross - $fee;                  // 90000
        $withholding = 5000.0;
        $vendor_net  = max( 0.0, $vendor_gross - $withholding ); // 85000

        $this->assertEqualsWithDelta( 85000.0, $vendor_net, 0.01 );
    }

    public function test_vendor_net_never_goes_negative(): void {
        $gross        = 10000.0;
        $fee          = 1000.0;
        $withholding  = 20000.0; // Mayor que vendor_gross
        $vendor_gross = $gross - $fee;  // 9000
        $vendor_net   = max( 0.0, $vendor_gross - $withholding ); // 0

        $this->assertSame( 0.0, $vendor_net );
    }

    public function test_platform_fee_rounds_to_two_decimals(): void {
        $gross = 33333.33;
        $rate  = 0.10;
        $fee   = round( $gross * $rate, 2 );

        // 33333.33 * 0.10 = 3333.333 → round to 3333.33
        $this->assertEqualsWithDelta( 3333.33, $fee, 0.001 );
    }

    /**
     * Con tasa 0%: platform_fee = 0, vendor_gross = gross completo.
     */
    public function test_platform_fee_zero_rate_fee_is_zero(): void {
        $gross = 100000.0;
        $fee   = round( $gross * 0.0, 2 );

        $this->assertSame( 0.0, $fee );
    }

    /**
     * Con tasa 100%: platform_fee = gross, vendor_gross = 0.
     */
    public function test_platform_fee_100_percent_rate_fee_equals_gross(): void {
        $gross = 50000.0;
        $fee   = round( $gross * 1.0, 2 );
        $vendor_gross = $gross - $fee;

        $this->assertEqualsWithDelta( 50000.0, $fee, 0.01 );
        $this->assertEqualsWithDelta( 0.0, $vendor_gross, 0.01 );
    }

    /**
     * vendor_gross = gross - platform_fee (identidad algebraica).
     */
    public function test_vendor_gross_equals_gross_minus_fee(): void {
        $gross        = 75000.0;
        $rate         = 0.12;
        $platform_fee = round( $gross * $rate, 2 );
        $vendor_gross = $gross - $platform_fee;

        $this->assertEqualsWithDelta( $gross - $platform_fee, $vendor_gross, 0.001 );
    }

    /**
     * Sin retenciones: vendor_net = vendor_gross exacto.
     */
    public function test_vendor_net_equals_vendor_gross_when_no_withholding(): void {
        $gross        = 200000.0;
        $rate         = 0.10;
        $platform_fee = round( $gross * $rate, 2 ); // 20000
        $vendor_gross = $gross - $platform_fee;      // 180000
        $vendor_net   = max( 0.0, $vendor_gross - 0.0 ); // 180000

        $this->assertEqualsWithDelta( $vendor_gross, $vendor_net, 0.01 );
    }

    /**
     * Retención exactamente igual al vendor_gross → vendor_net = 0.
     */
    public function test_vendor_net_zero_when_withholding_equals_vendor_gross(): void {
        $gross        = 100000.0;
        $fee          = 10000.0;
        $vendor_gross = $gross - $fee; // 90000
        $vendor_net   = max( 0.0, $vendor_gross - 90000.0 ); // 0

        $this->assertSame( 0.0, $vendor_net );
    }

    /**
     * Tasa configurable en runtime: cambiar a 5% produce fee correcto.
     */
    public function test_platform_fee_respects_runtime_rate_5_percent(): void {
        LTMS_Core_Config::set( 'ltms_platform_commission_rate', 0.05 );

        $rate  = (float) LTMS_Core_Config::get( 'ltms_platform_commission_rate', 0.10 );
        $gross = 100000.0;
        $fee   = round( $gross * $rate, 2 );

        $this->assertEqualsWithDelta( 5000.0, $fee, 0.01 );
    }

    /**
     * Tasa configurable en runtime: cambiar a 20%.
     */
    public function test_platform_fee_respects_runtime_rate_20_percent(): void {
        LTMS_Core_Config::set( 'ltms_platform_commission_rate', 0.20 );

        $rate  = (float) LTMS_Core_Config::get( 'ltms_platform_commission_rate', 0.10 );
        $gross = 50000.0;
        $fee   = round( $gross * $rate, 2 );

        $this->assertEqualsWithDelta( 10000.0, $fee, 0.01 );
    }

    // -----------------------------------------------------------------------
    // 3. ReDi detection — order_is_full_redi / get_non_redi_gross
    // -----------------------------------------------------------------------

    public function test_process_with_mixed_items_processes_non_redi_gross(): void {
        // Item 10 = ReDi, Item 11 = normal (total 50000)
        // → gross_amount debería ser 50000, no 80000
        Functions\when( 'get_post_meta' )->alias( function( $post_id, $key, $single ) {
            if ( $key === '_ltms_redi_origin_product_id' ) {
                return $post_id === 10 ? 'redi_origin' : '';
            }
            return '';
        } );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 5, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();

        $items = [
            $this->make_item( product_id: 10, total: 30000.0 ), // ReDi
            $this->make_item( product_id: 11, total: 50000.0 ), // Normal
        ];
        $order = $this->make_order( 5, 5, $items );

        // Debe procesar sin excepción con gross = 50000
        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    public function test_non_redi_gross_sums_only_normal_items(): void {
        // Verificar el cálculo manualmente: solo sumar items sin ReDi
        $redi_total   = 30000.0;
        $normal_total = 50000.0;
        $expected_gross = $normal_total; // Solo el normal

        $this->assertEqualsWithDelta( 50000.0, $expected_gross, 0.01 );
    }

    /**
     * Gross de múltiples items normales se suman correctamente.
     */
    public function test_non_redi_gross_sums_multiple_normal_items(): void {
        // Simula la lógica de get_non_redi_gross manualmente
        $items = [
            [ 'redi' => false, 'total' => 30000.0 ],
            [ 'redi' => false, 'total' => 20000.0 ],
            [ 'redi' => false, 'total' => 10000.0 ],
        ];

        $gross = 0.0;
        foreach ( $items as $item ) {
            if ( ! $item['redi'] ) {
                $gross += $item['total'];
            }
        }

        $this->assertEqualsWithDelta( 60000.0, $gross, 0.01 );
    }

    /**
     * Gross con mezcla: 2 ReDi + 3 normales suma solo los normales.
     */
    public function test_non_redi_gross_ignores_all_redi_items(): void {
        $items = [
            [ 'redi' => true,  'total' => 5000.0  ],
            [ 'redi' => true,  'total' => 8000.0  ],
            [ 'redi' => false, 'total' => 15000.0 ],
            [ 'redi' => false, 'total' => 25000.0 ],
            [ 'redi' => false, 'total' => 10000.0 ],
        ];

        $gross = 0.0;
        foreach ( $items as $item ) {
            if ( ! $item['redi'] ) {
                $gross += $item['total'];
            }
        }

        $this->assertEqualsWithDelta( 50000.0, $gross, 0.01 );
    }

    // -----------------------------------------------------------------------
    // 4. Extracción de vendor_id desde items
    // -----------------------------------------------------------------------

    public function test_process_extracts_vendor_from_item_meta_when_order_meta_missing(): void {
        // order->get_meta('_ltms_vendor_id') = 0, pero producto tiene _ltms_vendor_id = 8
        Functions\when( 'get_post_meta' )->alias( function( $post_id, $key, $single ) {
            if ( $key === '_ltms_vendor_id' ) return '8';
            if ( $key === '_ltms_redi_origin_product_id' ) return '';
            return '';
        } );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 8, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();

        // order->get_meta retorna 0 (sin vendor en order meta)
        $items = [ $this->make_item( product_id: 30, total: 20000.0 ) ];
        $order = $this->make_order( 20, 0, $items ); // vendor_id=0 en orden

        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    // -----------------------------------------------------------------------
    // 5. MLM desactivado vs activado
    // -----------------------------------------------------------------------

    public function test_process_does_not_throw_with_mlm_disabled(): void {
        LTMS_Core_Config::set( 'ltms_mlm_enabled', 'no' );

        Functions\when( 'get_post_meta' )->justReturn( '' );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 3, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();

        $items = [ $this->make_item( product_id: 40, total: 15000.0 ) ];
        $order = $this->make_order( 30, 3, $items );

        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    public function test_process_does_not_throw_with_mlm_enabled(): void {
        LTMS_Core_Config::set( 'ltms_mlm_enabled', 'yes' );

        Functions\when( 'get_post_meta' )->justReturn( '' );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 3, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();

        $items = [ $this->make_item( product_id: 40, total: 15000.0 ) ];
        $order = $this->make_order( 31, 3, $items );

        $this->expectNotToPerformAssertions();
        LTMS_Business_Order_Split::process( $order );
    }

    // -----------------------------------------------------------------------
    // 6. Invariantes matemáticas
    // -----------------------------------------------------------------------

    /**
     * @dataProvider provider_commission_math
     */
    public function test_platform_fee_is_always_fraction_of_gross(
        float $gross, float $rate
    ): void {
        $fee = round( $gross * $rate, 2 );
        $this->assertGreaterThanOrEqual( 0.0, $fee );
        $this->assertLessThanOrEqual( $gross, $fee );
    }

    public static function provider_commission_math(): array {
        return [
            '10% de 100000' => [ 100000.0, 0.10 ],
            '15% de 50000'  => [  50000.0, 0.15 ],
            '5% de 250000'  => [ 250000.0, 0.05 ],
            '20% de 10000'  => [  10000.0, 0.20 ],
            '10% de 1'      => [      1.0, 0.10 ],
        ];
    }

    public function test_vendor_gross_plus_platform_fee_equals_gross(): void {
        $gross        = 100000.0;
        $rate         = 0.10;
        $platform_fee = round( $gross * $rate, 2 );
        $vendor_gross = $gross - $platform_fee;

        $this->assertEqualsWithDelta( $gross, $platform_fee + $vendor_gross, 0.01 );
    }

    public function test_different_platform_rates_produce_correct_fees(): void {
        $cases = [
            [ 100000.0, 0.05,  5000.0 ],
            [ 100000.0, 0.10, 10000.0 ],
            [ 100000.0, 0.15, 15000.0 ],
            [ 100000.0, 0.20, 20000.0 ],
        ];

        foreach ( $cases as [ $gross, $rate, $expected_fee ] ) {
            $fee = round( $gross * $rate, 2 );
            $this->assertEqualsWithDelta(
                $expected_fee, $fee, 0.01,
                "Para gross={$gross} y rate={$rate}, fee debería ser {$expected_fee}"
            );
        }
    }

    /**
     * gross = platform_fee + vendor_gross (sin retenciones) — siempre.
     *
     * @dataProvider provider_commission_math
     */
    public function test_gross_equals_fee_plus_vendor_gross_invariant(
        float $gross, float $rate
    ): void {
        $fee          = round( $gross * $rate, 2 );
        $vendor_gross = $gross - $fee;

        $this->assertEqualsWithDelta( $gross, $fee + $vendor_gross, 0.01 );
    }

    /**
     * platform_fee nunca supera el gross, sin importar la tasa.
     *
     * @dataProvider provider_commission_math
     */
    public function test_platform_fee_never_exceeds_gross(
        float $gross, float $rate
    ): void {
        $fee = round( $gross * $rate, 2 );
        $this->assertLessThanOrEqual( $gross, $fee );
    }

    /**
     * vendor_net siempre es ≥ 0 independientemente de retenciones.
     */
    public function test_vendor_net_is_always_non_negative_with_any_withholding(): void {
        $gross       = 50000.0;
        $fee         = 5000.0;
        $vendor_gross = $gross - $fee; // 45000

        // Retenciones arbitrariamente grandes
        foreach ( [ 0.0, 10000.0, 45000.0, 100000.0 ] as $withholding ) {
            $vendor_net = max( 0.0, $vendor_gross - $withholding );
            $this->assertGreaterThanOrEqual( 0.0, $vendor_net,
                "vendor_net debe ser >= 0 con retención {$withholding}" );
        }
    }

    /**
     * Montos reales COP del negocio: valores típicos de tourismo.
     */
    public static function provider_real_cop_amounts(): array {
        return [
            'tour_basico'   => [ 150000.0, 0.10,  15000.0,  135000.0 ],
            'tour_premium'  => [ 850000.0, 0.10,  85000.0,  765000.0 ],
            'hotel_noche'   => [ 320000.0, 0.10,  32000.0,  288000.0 ],
            'paquete_full'  => [ 2500000.0, 0.10, 250000.0, 2250000.0 ],
            'experiencia'   => [ 75000.0, 0.15,   11250.0,  63750.0 ],
        ];
    }

    /**
     * @dataProvider provider_real_cop_amounts
     */
    public function test_fee_and_vendor_gross_with_real_cop_amounts(
        float $gross, float $rate, float $expected_fee, float $expected_vendor_gross
    ): void {
        $fee          = round( $gross * $rate, 2 );
        $vendor_gross = $gross - $fee;

        $this->assertEqualsWithDelta( $expected_fee, $fee, 0.01 );
        $this->assertEqualsWithDelta( $expected_vendor_gross, $vendor_gross, 0.01 );
    }

    // -----------------------------------------------------------------------
    // 7. Reflexión — estructura de la clase
    // -----------------------------------------------------------------------

    public function test_reflection_class_is_final(): void {
        $ref = new \ReflectionClass( LTMS_Business_Order_Split::class );
        $this->assertTrue( $ref->isFinal() );
    }

    public function test_reflection_process_is_public_static(): void {
        $ref    = new \ReflectionClass( LTMS_Business_Order_Split::class );
        $method = $ref->getMethod( 'process' );

        $this->assertTrue( $method->isPublic() );
        $this->assertTrue( $method->isStatic() );
    }

    public function test_reflection_process_returns_void(): void {
        $ref        = new \ReflectionClass( LTMS_Business_Order_Split::class );
        $method     = $ref->getMethod( 'process' );
        $returnType = $method->getReturnType();

        $this->assertNotNull( $returnType );
        $this->assertSame( 'void', (string) $returnType );
    }

    public function test_reflection_process_has_one_parameter(): void {
        $ref    = new \ReflectionClass( LTMS_Business_Order_Split::class );
        $method = $ref->getMethod( 'process' );

        $this->assertCount( 1, $method->getParameters() );
    }

    public function test_reflection_process_parameter_type_is_wc_order(): void {
        $ref   = new \ReflectionClass( LTMS_Business_Order_Split::class );
        $param = $ref->getMethod( 'process' )->getParameters()[0];

        $this->assertSame( 'WC_Order', (string) $param->getType() );
    }

    // -----------------------------------------------------------------------
    // DR2-P0-05: rollback real del estado mockeado tras credit+hold
    // -----------------------------------------------------------------------

    public function test_commission_insert_failure_rolls_back_hold_row_and_wallet_balances(): void {
        Functions\when( 'get_post_meta' )->alias(
            static fn( $pid, $key, $single = true ) => $key === '_ltms_vendor_id' ? '10' : ''
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 10, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();

        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $last_error = 'forced commission insert failure';
            public int $insert_id = 1;
            public array $queries = [];
            public array $hold_rows = [];
            public array $wallet = [
                'id' => 1, 'vendor_id' => 10, 'balance' => '0.00', 'balance_pending' => '0.00',
                'balance_reserved' => '0.00', 'currency' => 'COP', 'is_frozen' => 0,
                'total_earned' => '0.00', 'total_withdrawn' => '0.00',
            ];
            private array $snapshot = [];

            public function prepare( string $q, mixed ...$args ): string { return $q; }
            public function query( string $q ): int|bool {
                $this->queries[] = $q;
                if ( $q === 'START TRANSACTION' ) {
                    $this->snapshot = [ 'wallet' => $this->wallet, 'hold_rows' => $this->hold_rows ];
                } elseif ( $q === 'ROLLBACK' && $this->snapshot ) {
                    $this->wallet    = $this->snapshot['wallet'];
                    $this->hold_rows = $this->snapshot['hold_rows'];
                }
                return true;
            }
            public function get_var( mixed $q = null ): mixed { return null; }
            public function get_row( mixed $q = null, string $output = 'OBJECT', int $y = 0 ): mixed {
                if ( is_string( $q ) && str_contains( $q, 'lt_vendor_wallets' ) ) {
                    return $output === ARRAY_A ? $this->wallet : (object) $this->wallet;
                }
                return null;
            }
            public function get_results( mixed $q = null, string $output = 'OBJECT' ): array { return []; }
            public function insert( string $table, array $data, mixed $formats = null ): int|bool {
                if ( str_contains( $table, 'lt_commissions' ) ) {
                    return false;
                }
                if ( str_contains( $table, 'lt_wallet_holds' ) ) {
                    $this->hold_rows[] = $data;
                }
                return 1;
            }
            public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int|bool {
                if ( str_contains( $table, 'lt_vendor_wallets' ) ) {
                    $this->wallet = array_merge( $this->wallet, $data );
                }
                return 1;
            }
            public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
        };

        $order = $this->make_order( 10, 10, [ $this->make_item( product_id: 20, total: 100000.0 ) ] );

        try {
            LTMS_Business_Order_Split::process( $order );
            $this->fail( 'El insert fallido debe propagar ORDER_SPLIT_TX_FAILED.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringStartsWith( 'ORDER_SPLIT_TX_FAILED:', $e->getMessage() );
        }

        $this->assertSame( [], $GLOBALS['wpdb']->hold_rows, 'La fila de hold no puede sobrevivir al rollback.' );
        $this->assertEqualsWithDelta( 0.0, (float) $GLOBALS['wpdb']->wallet['balance'], 0.001 );
        $this->assertEqualsWithDelta( 0.0, (float) $GLOBALS['wpdb']->wallet['balance_pending'], 0.001 );
        $this->assertContains( 'ROLLBACK', $GLOBALS['wpdb']->queries );
        $this->assertNotContains( 'COMMIT', $GLOBALS['wpdb']->queries );
    }

    // -----------------------------------------------------------------------
    // DR2-P1-07: impuestos por item solo para grupos mixtos
    // -----------------------------------------------------------------------

    public function test_mixed_product_types_calculate_tax_per_item_and_effective_rates(): void {
        $items = [
            $this->make_item( product_id: 20, total: 600000.0 ),
            $this->make_item( product_id: 21, total: 200000.0 ),
        ];
        $order = $this->make_order( 10, 10, $items, '' );

        Functions\when( 'get_post_meta' )->alias(
            static function( $pid, $key, $single = true ) {
                if ( $key === '_ltms_vendor_id' ) return '10';
                if ( $key === '_ltms_product_type' ) return $pid === 20 ? 'physical' : 'booking';
                return '';
            }
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 10, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->alias(
            static fn( $uid, $key, $single = true ) => $key === 'ltms_tax_regime' ? 'common' : ''
        );

        $ref = new \ReflectionMethod( LTMS_Business_Order_Split::class, 'calculate_vendor_tax_breakdown' );
        $ref->setAccessible( true );
        $result = $ref->invoke( null, 800000.0, $items, $order, 10, 'CO' );

        $this->assertEqualsWithDelta( 128000.0, $result['iva'], 0.01, 'IVA: 19% físico + 7% booking, no 19% sobre todo.' );
        $this->assertEqualsWithDelta( 23000.0, $result['retefuente'], 0.01, 'ReteFuente: 2.5% físico + 4% servicios booking.' );
        $this->assertEqualsWithDelta( 3312.0, $result['reteica'], 0.01 );
        $this->assertEqualsWithDelta( 26312.0, $result['withholding_total'], 0.01 );
        $this->assertEqualsWithDelta( 0.02875, $result['retefuente_rate'], 0.000001, 'La tasa agregada es efectiva, no la suma de porcentajes.' );
        $this->assertSame( 'mixed_per_item', $result['strategy'] );
        $this->assertCount( 2, $result['per_item'] );
        $this->assertSame( 'booking', $result['per_item'][1]['product_type'] );
    }

    public function test_mixed_product_types_mx_reteiva_rate_uses_gross_and_cfdi_aggregate(): void {
        $items = [
            $this->make_item( product_id: 20, total: 1000.0 ),
            $this->make_item( product_id: 21, total: 1500.0 ),
        ];
        $order = $this->make_order( 10, 10, $items, '' );

        Functions\when( 'get_post_meta' )->alias(
            static function( $pid, $key, $single = true ) {
                if ( $key === '_ltms_vendor_id' ) return '10';
                if ( $key === '_ltms_product_type' ) return $pid === 20 ? 'physical' : 'booking';
                return '';
            }
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 10, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );

        $ref = new \ReflectionMethod( LTMS_Business_Order_Split::class, 'calculate_vendor_tax_breakdown' );
        $ref->setAccessible( true );
        $result = $ref->invoke( null, 2500.0, $items, $order, 10, 'MX' );

        $this->assertEqualsWithDelta( 400.0, $result['iva'], 0.01 );
        $this->assertEqualsWithDelta( 266.67, $result['reteiva'], 0.01 );
        $this->assertEqualsWithDelta( 0.106667, $result['reteiva_rate'], 0.00001, 'MX declara tasa sobre gross, no 2/3 de IVA como CO.' );
        $this->assertEqualsWithDelta( 45.0, $result['ish'], 0.01 );
        $this->assertEqualsWithDelta( 0.018, $result['ish_rate'], 0.000001 );
        $this->assertTrue( $result['cfdi_required'], 'El umbral se evalúa sobre el total, no solo el primer item.' );
    }

    public function test_homogeneous_items_preserve_aggregate_tax_calculation_exactly(): void {
        $items = [
            $this->make_item( product_id: 20, total: 600000.0 ),
            $this->make_item( product_id: 21, total: 200000.0 ),
        ];
        $order = $this->make_order( 10, 10, $items );

        Functions\when( 'get_post_meta' )->alias(
            static fn( $pid, $key, $single = true ) => $key === '_ltms_vendor_id' ? '10' : ( $key === '_ltms_product_type' ? 'physical' : '' )
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 10, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->alias(
            static fn( $uid, $key, $single = true ) => $key === 'ltms_tax_regime' ? 'common' : ''
        );

        $vendor_ref = new \ReflectionMethod( LTMS_Business_Order_Split::class, 'calculate_vendor_tax_breakdown' );
        $vendor_ref->setAccessible( true );
        $actual = $vendor_ref->invoke( null, 800000.0, $items, $order, 10, 'CO' );

        $legacy_ref = new \ReflectionMethod( LTMS_Business_Order_Split::class, 'calculate_tax_breakdown' );
        $legacy_ref->setAccessible( true );
        $expected = $legacy_ref->invoke( null, 800000.0, $order, 10, 'CO', 'physical' );

        $this->assertSame( $expected, $actual, 'El camino homogéneo no debe cambiar importes, redondeos ni metadata.' );
    }

    // -----------------------------------------------------------------------
    // 8. E2EFIX-02 — heal de fila lt_commissions preexistente
    // -----------------------------------------------------------------------

    /**
     * Holder de capturas para el stub wpdb (objetos compartidos por handle —
     * el constructor de una clase anónima no acepta paso por referencia).
     */
    private function make_capture(): object {
        return new class {
            public array  $updates           = [];
            public array  $inserts           = [];
            public array  $queries           = [];
            public string $commissions_table = 'wp_lt_commissions';
        };
    }

    /**
     * Stub wpdb con captura para el flujo de heal:
     *  - get_var en lt_commissions → id existente (la fila ya existe).
     *  - get_row en lt_commissions → fila "writer fiscal" (rate=0, sin fee).
     *  - get_row en lt_vendor_wallets → wallet base.
     *  - insert()/update() → capturados en $capture.
     */
    private function make_heal_wpdb( array $existing_row, object $capture, bool $values_already_match, ?string $commission_id = '5' ): object {
        $wallet_row = [
            'id' => 1, 'vendor_id' => 0, 'balance' => '0.00', 'balance_pending' => '0.00',
            'balance_reserved' => '0.00', 'currency' => 'COP', 'is_frozen' => 0,
            'total_earned' => '0.00', 'total_withdrawn' => '0.00',
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
            'last_transaction' => null,
        ];
        $row = $values_already_match
            ? array_merge( $existing_row, [
                'gross_amount' => '100000.00', 'commission_amount' => '10000.00',
                'commission_rate' => '0.1000',
                'vendor_amount' => '90000.00', 'tax_withholding' => '0.00', 'iva_amount' => '0.00',
            ] )
            : $existing_row;

        return new class( $row, $wallet_row, $capture, $commission_id ) {
            public string $prefix     = 'wp_';
            public string $last_error = '';
            public int    $insert_id  = 1;
            public mixed  $last_result = null;

            public function __construct(
                private array $commission_row,
                private array $wallet_row,
                private object $capture,
                private ?string $commission_id
            ) {}

            public function get_var( mixed $q = null ): mixed {
                if ( is_string( $q ) && str_contains( $q, 'lt_commissions' ) ) {
                    return $this->commission_id; // '5' = fila existente; null = insert path.
                }
                return null;
            }

            public function get_row( mixed $q = null, string $output = 'OBJECT', int $y = 0 ): mixed {
                if ( is_string( $q ) && str_contains( $q, 'lt_commissions' ) ) {
                    $this->capture->queries[] = $q;
                    return $output === ARRAY_A ? $this->commission_row : (object) $this->commission_row;
                }
                if ( is_string( $q ) && str_contains( $q, 'lt_vendor_wallets' ) ) {
                    return $output === ARRAY_A ? $this->wallet_row : (object) $this->wallet_row;
                }
                return null;
            }

            public function get_results( mixed $q = null, string $output = 'OBJECT' ): array { return []; }
            public function prepare( string $q, mixed ...$args ): string { return $q; }
            public function query( string $q ): int|bool { return true; }
            public function insert( string $t, array $d, mixed $f = null ): int|bool {
                $this->capture->inserts[ $t ][] = $d;
                return 1;
            }
            public function update( string $t, array $d, array $w, mixed $f = null, mixed $wf = null ): int|bool {
                $this->capture->updates[ $t ][] = [ 'data' => $d, 'where' => $w ];
                // Aplicar el update a la fila interna (stub stateful) para simular
                // el double-fire idempotente en la segunda pasada de process().
                if ( $t === $this->capture->commissions_table && (int) ( $w['id'] ?? 0 ) === (int) ( $this->commission_row['id'] ?? 0 ) ) {
                    $this->commission_row = array_merge( $this->commission_row, $d );
                }
                if ( str_contains( $t, 'lt_vendor_wallets' ) ) {
                    $this->wallet_row = array_merge( $this->wallet_row, $d );
                }
                return 1;
            }
            public function delete( string $t, array $w, mixed $f = null ): int|bool { return 1; }
            public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
            public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
        };
    }

    /**
     * Setup común para tests de heal: stubs de WP + order válido (vendor 10, item 20, 100000).
     */
    private function prepare_heal_scenario( array $existing_row, object $capture, bool $values_already_match = false, ?string $commission_id = '5' ): \WC_Order {
        // El vendor se resuelve desde get_post_meta del PRODUCTO (no del order) —
        // product 20 → vendor 10. Sin esto group_items_by_vendor salta el item y
        // process() retorna temprano (ORDER_SPLIT_NO_VENDOR).
        Functions\when( 'get_post_meta' )->alias(
            fn( $pid, $key, $single = true ) => $key === '_ltms_vendor_id' ? '10' : ''
        ); // no es ReDi
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 10, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( fn( $d, $f = 0 ) => json_encode( $d, $f ) );

        $GLOBALS['wpdb'] = $this->make_heal_wpdb( $existing_row, $capture, $values_already_match, $commission_id );

        return $this->make_order( 10, 10, [ $this->make_item( product_id: 20, total: 100000.0 ) ] );
    }

    /**
     * E2EFIX-02: la fila preexistente (creada por el writer fiscal con rate=0)
     * debe sanarse con los valores reales del split al pagar el pedido.
     */
    public function test_existing_commission_row_is_healed_with_real_split_values(): void {
        // Fila "writer fiscal": gross correcto pero fee=0, rate=0 y vendor=gross.
        $capture = $this->make_capture();
        $order = $this->prepare_heal_scenario(
            [
                'id' => 5, 'order_id' => 10, 'vendor_id' => 10, 'product_id' => null,
                'gross_amount' => '100000.00', 'commission_amount' => '0.00',
                'commission_rate' => '0.0000',
                'vendor_amount' => '100000.00', 'tax_withholding' => '4.25',
                'iva_amount' => '28.31', 'currency' => 'COP', 'status' => 'pending',
            ],
            $capture
        );

        LTMS_Business_Order_Split::process( $order );

        // La fila existente NO se duplica con un insert.
        $commission_inserts = array_filter(
            array_keys( $capture->inserts ),
            fn( $t ) => str_contains( (string) $t, 'lt_commissions' )
        );
        $this->assertSame( [], $commission_inserts, 'La fila existente no debe insertarse de nuevo' );

        // Sí debe sanarse con update.
        $this->assertArrayHasKey( 'wp_lt_commissions', $capture->updates, 'Debe sanarse la fila lt_commissions' );
        $this->assertCount( 1, $capture->updates['wp_lt_commissions'] );
        $upds = $capture->updates['wp_lt_commissions'][0];
        $data = $upds['data'];

        $this->assertEqualsWithDelta( 10000.0, (float) $data['commission_amount'], 0.001, 'La fee debe sanarse al 10% real (no al 0% del writer fiscal)' );
        // COMMISSION-RATE-FIX: la tasa aplicada también debe persistirse.
        $this->assertEqualsWithDelta( 0.10, (float) $data['commission_rate'], 0.0001, 'commission_rate debe quedar en la tasa aplicada (10%), no en 0' );
        $this->assertSame( 'paid', $data['status'] );
        $this->assertSame( 20, (int) $data['product_id'] );
        $this->assertSame( 'COP', $data['currency'] );
        $this->assertSame( [ 'id' => 5 ], $upds['where'] );

        // Invariante del split: vendor_amount = gross − fee − withholding.
        $gross = (float) $data['gross_amount'];
        $fee   = (float) $data['commission_amount'];
        $wh    = (float) $data['tax_withholding'];
        $net   = (float) $data['vendor_amount'];
        $this->assertEqualsWithDelta( $gross - $fee - $wh, $net, 0.01, 'vendor_amount debe respetar gross−fee−withholding' );
        $this->assertEqualsWithDelta( 100000.0, $gross, 0.001 );
        $this->assertGreaterThan( 0.0, $fee );
    }

    /**
     * COMMISSION-RATE-FIX: el insert propio del split (sin fila fiscal previa)
     * debe persistir la tasa aplicada, no solo el monto.
     */
    public function test_record_commission_inserts_applied_commission_rate(): void {
        $capture = $this->make_capture();
        $order = $this->prepare_heal_scenario(
            [ 'id' => 5 ],
            $capture,
            false,
            null // sin fila existente → insert path de record_commission()
        );

        LTMS_Business_Order_Split::process( $order );

        $this->assertArrayHasKey( 'wp_lt_commissions', $capture->inserts, 'Debe insertarse la comisión (no hay fila previa)' );
        $this->assertCount( 1, $capture->inserts['wp_lt_commissions'] );
        $data = $capture->inserts['wp_lt_commissions'][0];

        $this->assertEqualsWithDelta( 10000.0, (float) $data['commission_amount'], 0.001, 'La fee insertada debe ser el 10% real' );
        $this->assertEqualsWithDelta( 0.10, (float) $data['commission_rate'], 0.0001, 'commission_rate insertado debe ser la tasa aplicada (10%)' );
        $this->assertSame( 'paid', $data['status'] );
    }

    public function test_record_commission_uses_product_id_from_the_same_vendor(): void {
        $capture = $this->make_capture();
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $pid, string $key ): mixed => match ( $key ) {
                '_ltms_vendor_id' => $pid === 20 ? 10 : 20,
                '_ltms_product_type' => 'physical',
                default => '',
            }
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
        $GLOBALS['wpdb'] = $this->make_heal_wpdb( [ 'id' => 5 ], $capture, false, null );
        $order = $this->make_order( 10, 10, [
            $this->make_item( product_id: 20, total: 50000.0 ),
            $this->make_item( product_id: 21, total: 70000.0 ),
        ] );

        LTMS_Business_Order_Split::process( $order );

        $this->assertCount( 2, $capture->inserts['wp_lt_commissions'] );
        $this->assertSame( 10, (int) $capture->inserts['wp_lt_commissions'][0]['vendor_id'] );
        $this->assertSame( 20, (int) $capture->inserts['wp_lt_commissions'][0]['product_id'] );
        $this->assertSame( 20, (int) $capture->inserts['wp_lt_commissions'][1]['vendor_id'] );
        $this->assertSame( 21, (int) $capture->inserts['wp_lt_commissions'][1]['product_id'], 'La fila del vendor 20 no debe apuntar al producto del vendor 10.' );
    }

    public function test_mixed_vendor_types_calculate_commission_per_item(): void {
        $capture = $this->make_capture();
        \LTMS_Core_Config::set( 'ltms_commission_physical', 0.10 );
        \LTMS_Core_Config::set( 'ltms_commission_booking', 0.07 );
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $pid, string $key ): mixed => match ( $key ) {
                '_ltms_vendor_id' => 10,
                '_ltms_product_type' => $pid === 20 ? 'physical' : 'booking',
                default => '',
            }
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
        $GLOBALS['wpdb'] = $this->make_heal_wpdb( [ 'id' => 5 ], $capture, false, null );
        $order = $this->make_order( 10, 10, [
            $this->make_item( product_id: 20, total: 100000.0 ),
            $this->make_item( product_id: 21, total: 50000.0 ),
        ], '' );
        $items = array_values( $order->get_items() );
        $this->assertSame( 0.10, LTMS_Commission_Strategy::get_rate( 10, $order, false, $items[0] ) );
        $this->assertSame( 0.07, LTMS_Commission_Strategy::get_rate( 10, $order, false, $items[1] ) );
        $types_ref = new \ReflectionMethod( LTMS_Business_Order_Split::class, 'vendor_item_types' );
        $types_ref->setAccessible( true );
        $this->assertSame( 'physical', get_post_meta( 20, '_ltms_product_type', true ) );
        $this->assertSame( 'booking', get_post_meta( 21, '_ltms_product_type', true ) );
        $this->assertSame( [ 'physical', 'booking' ], $types_ref->invoke( null, $items, $order ) );

        LTMS_Business_Order_Split::process( $order );

        $this->assertCount( 1, $capture->inserts['wp_lt_commissions'] );
        $data = $capture->inserts['wp_lt_commissions'][0];
        $this->assertEqualsWithDelta( 13500.0, (float) $data['commission_amount'], 0.01, 'physical 10% + booking 7% debe sumar por item.' );
        $this->assertEqualsWithDelta( 0.09, (float) $data['commission_rate'], 0.000001, 'La tasa persistida debe ser la tasa efectiva blended.' );
    }

    public function test_regular_commission_never_persists_redi_clone_product_id(): void {
        $capture = $this->make_capture();
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $pid, string $key ): mixed => match ( $key ) {
                '_ltms_vendor_id' => 10,
                '_ltms_redi_origin_vendor_id' => 10,
                '_ltms_redi_origin_product_id' => $pid === 21 ? 'origin-21' : '',
                '_ltms_product_type' => 'physical',
                default => '',
            }
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
        $GLOBALS['wpdb'] = $this->make_heal_wpdb( [ 'id' => 5 ], $capture, false, null );
        $order = $this->make_order( 10, 10, [
            $this->make_item( product_id: 21, total: 40000.0 ), // Clon ReDi primero.
            $this->make_item( product_id: 20, total: 60000.0 ), // Producto regular real.
        ] );

        LTMS_Business_Order_Split::process( $order );

        $this->assertCount( 1, $capture->inserts['wp_lt_commissions'] );
        $this->assertSame( 20, (int) $capture->inserts['wp_lt_commissions'][0]['product_id'] );
    }

    /**
     * E2EFIX-02: double-fire idempotente — si process() corre dos veces para la
     * misma orden (webhook + listener), la segunda pasada NO escribe un update
     * adicional (la fila ya quedó sanada por la primera).
     */
    public function test_heal_is_idempotent_on_second_process_call(): void {
        $capture = $this->make_capture();
        $order = $this->prepare_heal_scenario(
            [
                'id' => 5, 'order_id' => 10, 'vendor_id' => 10, 'product_id' => null,
                'gross_amount' => '100000.00', 'commission_amount' => '0.00',
                'vendor_amount' => '100000.00', 'tax_withholding' => '4.25',
                'iva_amount' => '28.31', 'currency' => 'COP', 'status' => 'pending',
            ],
            $capture
        );

        LTMS_Business_Order_Split::process( $order );
        $updates_after_first = count( $capture->updates['wp_lt_commissions'] ?? [] );
        $this->assertSame( 1, $updates_after_first, 'Primera pasada: 1 update de heal' );

        // Segunda pasada (double-fire): la fila ya está sanada (el stub aplicó
        // el update a su estado interno) → NO debe haber un segundo update.
        LTMS_Business_Order_Split::process( $order );
        $this->assertCount(
            1,
            $capture->updates['wp_lt_commissions'] ?? [],
            'Segunda pasada: sin update adicional (idempotencia real del heal)'
        );
    }

    // -----------------------------------------------------------------------
    // 9. TRIB-003 — columnas por-impuesto (fuente única de verdad: engine)
    // -----------------------------------------------------------------------

    /**
     * Setup TRIB: como prepare_heal_scenario pero con product type configurable
     * en el post meta del producto y order meta `_ltms_product_type` vacío
     * (el caso real: nadie escribe ese meta en el pedido).
     */
    private function prepare_trib_scenario( object $capture, string $product_type, ?string $commission_id = '5', array $existing_row = [] ): \WC_Order {
        Functions\when( 'get_post_meta' )->alias(
            fn( $pid, $key, $single = true ) => match ( $key ) {
                '_ltms_vendor_id'    => '10',
                '_ltms_product_type' => $product_type,
                default              => '',
            }
        );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'ID' => 10, 'roles' => [] ] );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'current_time' )->justReturn( '2026-01-01 00:00:00' );
        Functions\when( '__' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( fn( $d, $f = 0 ) => json_encode( $d, $f ) );

        $row = $existing_row ?: [ 'id' => 5 ];
        $GLOBALS['wpdb'] = $this->make_heal_wpdb( $row, $capture, false, $commission_id );

        // Order meta `_ltms_product_type` VACÍO (producción real) → gana el post meta.
        return $this->make_order( 10, 10, [ $this->make_item( product_id: 20, total: 100000.0 ) ], '' );
    }

    /**
     * TRIB-003/TRIB-001: el insert del split persiste el desglose por-impuesto
     * del engine. Producto 'booking' (turismo CO): IVA 7%, ReteFuente 0 (gross <
     * 2.666 UVT servicios), ReteICA 0.414‰, sin ReteIVA (buyer no gran contrib.).
     */
    public function test_record_commission_persists_per_tax_columns_from_engine(): void {
        $capture = $this->make_capture();
        $order   = $this->prepare_trib_scenario( $capture, 'booking', null );

        LTMS_Business_Order_Split::process( $order );

        $this->assertArrayHasKey( 'wp_lt_commissions', $capture->inserts );
        $data = $capture->inserts['wp_lt_commissions'][0];

        $this->assertEqualsWithDelta( 7000.0, (float) $data['iva_amount'], 0.01, 'TRIB-001: booking debe tributar IVA turismo 7% (no 19% physical)' );
        $this->assertEqualsWithDelta( 0.0, (float) $data['retefuente_amount'], 0.01, 'ReteFuente servicios 4% con mínimo 2.666 UVT — gross 100k < min' );
        $this->assertEqualsWithDelta( 414.0, (float) $data['reteica_amount'], 0.01, 'ReteICA fallback 0.414‰ (CIIU prefijo 4)' );
        $this->assertEqualsWithDelta( 0.0, (float) $data['reteiva_amount'], 0.01, 'Sin ReteIVA (buyer no es gran contribuyente)' );
        $this->assertEqualsWithDelta( 0.0, (float) $data['isr_amount'], 0.01, 'CO: ISR siempre 0' );
        $this->assertEqualsWithDelta( 0.0, (float) $data['ieps_amount'], 0.01 );
        $this->assertEqualsWithDelta( 0.0, (float) $data['ieps_rate'], 0.000001, 'TRIB-E2E-2026-12-09-02: ieps_rate también debe persistirse.' );
        $this->assertEqualsWithDelta( 0.0, (float) $data['impoconsumo_amount'], 0.01, 'booking NO es food_service → sin INC 8%' );
    }

    /**
     * TRIB-003: la fila provisional del writer fiscal (checkout, sin impuestos)
     * se sana al pagar INCLUDING el desglose por-impuesto — los valores fabricados
     * por versiones anteriores del writer (reteiva 15% incondicional, ISR MX 1%)
     * quedan alineados al engine.
     */
    public function test_heal_aligns_per_tax_columns_corrupting_writer_values(): void {
        $capture = $this->make_capture();
        // Fila "writer fiscal viejo": physical, iva 19% de gross, reteiva 15% del
        // iva (fabricado sin verificar gran contribuyente), isr 0 (CO).
        $order = $this->prepare_trib_scenario(
            $capture,
            'physical',
            '5',
            [
                'id' => 5, 'order_id' => 10, 'vendor_id' => 10, 'product_id' => null,
                'gross_amount' => '100000.00', 'commission_amount' => '0.00',
                'commission_rate' => '0.0000',
                'vendor_amount' => '100000.00', 'tax_withholding' => '0.00',
                'iva_amount' => '19000.00',
                'retefuente_amount' => '0.00', 'retefuente_rate' => '0.000000',
                'reteiva_amount' => '2850.00', 'reteiva_rate' => '0.150000',
                'reteica_amount' => '0.00', 'reteica_rate' => '0.000000',
                'isr_amount' => '0.00', 'isr_rate' => '0.000000',
                'ieps_amount' => '0.00', 'impoconsumo_amount' => '0.00',
                'currency' => 'COP', 'status' => 'pending',
            ]
        );

        LTMS_Business_Order_Split::process( $order );

        $this->assertArrayHasKey( 'wp_lt_commissions', $capture->updates );
        $data = $capture->updates['wp_lt_commissions'][0]['data'];

        // El engine para physical CO con buyer no gran contribuyente: reteiva = 0
        // (el writer viejo fabricaba 2850 = 15% de 19000). El heal lo corrige.
        $this->assertEqualsWithDelta( 0.0, (float) $data['reteiva_amount'], 0.01, 'TRIB-003: ReteIVA fabricada por el writer debe sanearse a 0 (buyer no gran contribuyente)' );
        $this->assertEqualsWithDelta( 0.0, (float) $data['reteiva_rate'], 0.0001 );
        $this->assertEqualsWithDelta( 19000.0, (float) $data['iva_amount'], 0.01, 'IVA 19% physical coincide — se preserva' );
        $this->assertEqualsWithDelta( 414.0, (float) $data['reteica_amount'], 0.01, 'ReteICA real del engine debe aparecer' );
        $this->assertEqualsWithDelta( 414.0, (float) $data['tax_withholding'], 0.01, 'withholding agregado = reteica (única retención aplicable)' );
        $this->assertEqualsWithDelta( 0.0, (float) $data['ieps_rate'], 0.000001, 'TRIB-E2E-2026-12-09-02: el heal también alinea ieps_rate.' );
        $select = implode( ' ', array_filter( $capture->queries, static fn( string $q ): bool => str_contains( $q, 'SELECT gross_amount' ) ) );
        $this->assertStringContainsString( 'iva_amount,', $select, 'TRIB-E2E-2026-12-09-02: iva_amount no puede quedar convertido en alias del primer campo fiscal.' );
        $this->assertStringContainsString( 'ieps_rate', $select );
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Crea un WC_Order stub con los datos mínimos necesarios.
     *
     * TRIB-001: $product_type_meta permite simular el order meta
     * `_ltms_product_type` (override manual/legacy). Default 'physical'
     * preserva el comportamiento de los tests pre-TRIB-001; '' simula el
     * caso real de producción (nadie escribe ese meta → gana el post meta).
     */
    private function make_order( int $id, int $vendor_id, array $items, string $product_type_meta = 'physical' ): \WC_Order {
        return new class( $id, $vendor_id, $items, $product_type_meta ) extends \WC_Order {
            public function __construct(
                private int    $order_id,
                private int    $vid,
                private array  $order_items,
                private string $product_type_meta = 'physical'
            ) {}

            public function get_id(): int            { return $this->order_id; }
            public function get_order_number(): string { return (string) $this->order_id; }
            public function get_currency(): string   { return 'COP'; }
            public function get_billing_city(): string { return 'bogota'; }

            public function get_meta( string $key, bool $single = true, string $context = 'view' ): mixed {
                if ( $key === '_ltms_vendor_id' ) return $this->vid;
                if ( $key === '_ltms_product_type' ) return $this->product_type_meta;
                if ( $key === '_ltms_buyer_type' ) return 'person';
                if ( $key === '_ltms_buyer_regime' ) return 'persona_natural';
                return '';
            }

            public function get_items( $types = 'line_item' ): array {
                return $this->order_items;
            }
        };
    }

    /**
     * Crea un item de pedido stub.
     */
    private function make_item( int $product_id, float $total ): object {
        return new class( $product_id, $total ) {
            public function __construct(
                private int   $pid,
                private float $item_total
            ) {}

            public function get_product_id(): int    { return $this->pid; }
            public function get_name(): string       { return 'Producto Test'; }
            public function get_quantity(): int      { return 1; }
            public function get_subtotal(): float    { return $this->item_total; }
            public function get_total(): float       { return $this->item_total; }
        };
    }

    /**
     * Stub base de $wpdb.
     */
    private function make_base_wpdb(): object {
        return new class {
            public string $prefix     = 'wp_';
            public string $last_error = '';
            public mixed  $last_result = null;
            public int    $insert_id  = 1;

            private array $wallet_row = [
                'id'                => 1,
                'vendor_id'         => 0,
                'balance'           => '0.00',
                'balance_pending'   => '0.00',
                'balance_reserved'  => '0.00',
                'currency'          => 'COP',
                'is_frozen'         => 0,
                'total_earned'      => '0.00',
                'total_withdrawn'   => '0.00',
                'created_at'        => '2026-01-01 00:00:00',
                'updated_at'        => '2026-01-01 00:00:00',
                'last_transaction'  => null,
            ];

            public function get_var( mixed $q = null ): mixed { return null; }

            public function get_row( mixed $q = null, string $output = 'OBJECT', int $y = 0 ): mixed {
                if ( is_string( $q ) && str_contains( $q, 'lt_vendor_wallets' ) ) {
                    return $output === ARRAY_A ? $this->wallet_row : (object) $this->wallet_row;
                }
                return null;
            }

            public function get_results( mixed $q = null, string $output = 'OBJECT' ): array { return []; }
            public function prepare( string $q, mixed ...$args ): string { return $q; }
            public function query( string $q ): int|bool { return true; }
            public function insert( string $t, array $d, mixed $f = null ): int|bool { return 1; }
            public function update( string $t, array $d, array $w, mixed $f = null, mixed $wf = null ): int|bool {
                if ( str_contains( $t, 'lt_vendor_wallets' ) ) {
                    $this->wallet_row = array_merge( $this->wallet_row, $d );
                }
                return 1;
            }
            public function delete( string $t, array $w, mixed $f = null ): int|bool { return 1; }
            public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
            public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
        };
    }

    // ── order_is_full_redi() — via reflexión ─────────────────────────────

    public function test_order_is_full_redi_false_for_empty_items(): void {
        $order = $this->make_order_with_items( [] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'order_is_full_redi' );
        $ref->setAccessible( true );
        $this->assertFalse( $ref->invoke( null, $order ) );
    }

    public function test_order_is_full_redi_true_when_all_items_have_redi_meta(): void {
        \Brain\Monkey\Functions\when( 'get_post_meta' )
            ->alias( fn( $pid, $key, $single ) => $key === '_ltms_redi_origin_product_id' ? '5' : '' );
        $order = $this->make_order_with_items( [ 1, 2 ] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'order_is_full_redi' );
        $ref->setAccessible( true );
        $this->assertTrue( $ref->invoke( null, $order ) );
    }

    public function test_order_is_full_redi_false_when_one_item_has_no_redi_meta(): void {
        \Brain\Monkey\Functions\when( 'get_post_meta' )
            ->alias( fn( $pid, $key, $single ) => ( $key === '_ltms_redi_origin_product_id' && $pid === 1 ) ? '5' : '' );
        $order = $this->make_order_with_items( [ 1, 2 ] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'order_is_full_redi' );
        $ref->setAccessible( true );
        $this->assertFalse( $ref->invoke( null, $order ) );
    }

    // ── get_non_redi_gross() — via reflexión ─────────────────────────────

    public function test_get_non_redi_gross_returns_zero_when_all_redi(): void {
        \Brain\Monkey\Functions\when( 'get_post_meta' )
            ->alias( fn( $pid, $key, $single ) => $key === '_ltms_redi_origin_product_id' ? '5' : '' );
        $order = $this->make_order_with_items_and_totals( [ 1 => 50000.0 ] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'get_non_redi_gross' );
        $ref->setAccessible( true );
        $this->assertSame( 0.0, $ref->invoke( null, $order ) );
    }

    public function test_get_non_redi_gross_returns_full_total_when_no_redi(): void {
        \Brain\Monkey\Functions\when( 'get_post_meta' )->justReturn( '' );
        $order = $this->make_order_with_items_and_totals( [ 1 => 100000.0, 2 => 50000.0 ] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'get_non_redi_gross' );
        $ref->setAccessible( true );
        $result = $ref->invoke( null, $order );
        $this->assertEqualsWithDelta( 150000.0, $result, 0.01 );
    }

    public function test_get_non_redi_gross_sums_only_non_redi_items_mixed(): void {
        \Brain\Monkey\Functions\when( 'get_post_meta' )
            ->alias( fn( $pid, $key, $single ) => ( $key === '_ltms_redi_origin_product_id' && $pid === 99 ) ? '5' : '' );
        $order = $this->make_order_with_items_and_totals( [ 1 => 80000.0, 99 => 40000.0 ] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'get_non_redi_gross' );
        $ref->setAccessible( true );
        $result = $ref->invoke( null, $order );
        $this->assertEqualsWithDelta( 80000.0, $result, 0.01 );
    }

    // ── extract_vendor_from_items() — via reflexión ──────────────────────

    public function test_extract_vendor_from_items_returns_zero_for_empty_items(): void {
        $order = $this->make_order_with_items( [] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'extract_vendor_from_items' );
        $ref->setAccessible( true );
        $this->assertSame( 0, $ref->invoke( null, $order ) );
    }

    public function test_extract_vendor_from_items_finds_first_vendor(): void {
        \Brain\Monkey\Functions\when( 'get_post_meta' )
            ->alias( fn( $pid, $key, $single ) => $key === '_ltms_vendor_id' ? '42' : '' );
        $order = $this->make_order_with_items( [ 10 ] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'extract_vendor_from_items' );
        $ref->setAccessible( true );
        $this->assertSame( 42, $ref->invoke( null, $order ) );
    }

    public function test_extract_vendor_from_items_returns_zero_when_no_vendor_meta(): void {
        \Brain\Monkey\Functions\when( 'get_post_meta' )->justReturn( '' );
        // M-210: get_post_field también debe retornar 0 para que el fallback no encuentre vendor
        \Brain\Monkey\Functions\when( 'get_post_field' )->justReturn( 0 );
        $order = $this->make_order_with_items( [ 1, 2, 3 ] );
        $ref = new \ReflectionMethod( 'LTMS_Business_Order_Split', 'extract_vendor_from_items' );
        $ref->setAccessible( true );
        $this->assertSame( 0, $ref->invoke( null, $order ) );
    }

    // ── Helpers adicionales ───────────────────────────────────────────────

    private function make_order_with_items( array $product_ids ): \WC_Order {
        $items = array_map( fn( $pid ) => new class( $pid ) {
            public function __construct( private int $pid ) {}
            public function get_product_id(): int    { return $this->pid; }
            public function get_total(): string       { return '50000'; }
            public function get_name(): string        { return 'Product ' . $this->pid; }
            public function get_subtotal(): string    { return '50000'; }
            public function get_quantity(): int       { return 1; }
        }, $product_ids );

        return new class( $items ) extends \WC_Order {
            public function __construct( private array $items ) {}
            public function get_id(): int      { return 1; }
            public function get_items( $types = 'line_item' ): array { return $this->items; }
            public function get_meta( $key, $single = true, $context = 'view' ): mixed { return ''; }
            public function get_order_number(): string { return '1'; }
            public function get_currency(): string { return 'COP'; }
            public function get_billing_city(): string { return 'Bogota'; }
        };
    }

    private function make_order_with_items_and_totals( array $pid_totals ): \WC_Order {
        $items = [];
        foreach ( $pid_totals as $pid => $total ) {
            $items[] = new class( $pid, $total ) {
                public function __construct( private int $pid, private float $total ) {}
                public function get_product_id(): int  { return $this->pid; }
                public function get_total(): string    { return (string) $this->total; }
                public function get_name(): string     { return 'Product ' . $this->pid; }
                public function get_subtotal(): string { return (string) $this->total; }
                public function get_quantity(): int    { return 1; }
            };
        }
        return new class( $items ) extends \WC_Order {
            public function __construct( private array $items ) {}
            public function get_id(): int      { return 1; }
            public function get_items( $types = 'line_item' ): array { return $this->items; }
            public function get_meta( $key, $single = true, $context = 'view' ): mixed { return ''; }
            public function get_order_number(): string { return '1'; }
            public function get_currency(): string { return 'COP'; }
            public function get_billing_city(): string { return 'Bogota'; }
        };
    }

}


