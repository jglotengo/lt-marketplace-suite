<?php
/**
 * DropiRulesTest — Tests unitarios para LTMS_Business_Dropi_Rules
 *
 * Cubre:
 *   1. config() — defaults, overrides y sanidad de tipos
 *   2. normalize_product() — mapeo feed DropAnalytics y BFF Dropi
 *   3. compute_price() — PVP KACHE, markup, revisión, terminación .900
 *   4. evaluate() — R1..R7 aprobado/rechazado con motivos
 *   4b. R1 — imágenes con marca Dropi: bloqueo, cola "buscar imagen"
 *   5. required_margin() — modo portafolio para tier S de alta velocidad
 *   6. evaluate_supplier() — whitelist, umbral pedidos, verificado, sin métricas
 *   7. filter_candidates() — clasificación aprobados/rechazados/revision
 *   8. compute_tier()/percentile()/looks_like_image()
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

use LTMS_Business_Dropi_Rules;

/**
 * @covers LTMS_Business_Dropi_Rules
 */
class DropiRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\stubs([
            'get_option'  => static fn(string $k, mixed $d = false): mixed => $d,
            'update_option' => static fn(): bool => true,
        ]);

        \LTMS_Core_Config::flush_cache();
    }

    protected function tearDown(): void
    {
        \LTMS_Core_Config::flush_cache();
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Producto ganador tipo EDREDON: pasa todas las reglas (con stock y margen).
     */
    private function winner(): array
    {
        return LTMS_Business_Dropi_Rules::normalize_product([
            'id'               => 88001,
            'nombre'           => 'EDREDON UNICOLOR OVEJERO CAMA DOBLE 5PZ',
            'tipo'             => 'SIMPLE',
            'precio_proveedor' => 100000,
            'precio_sugerido'  => 170000,
            'stock'            => 221,
            'tier'             => 'A',
            'vendidas_dia'     => 10,
            'proveedor_id'     => 359739,
            'proveedor'        => 'LAS VEGAS HOME',
            'imagenes'         => ['https://dropi.s3.amazonaws.com/colombia/user/359739/img/edredon.jpg'],
        ]);
    }

    private function good_supplier(): array
    {
        return ['id' => '359739', 'pedidos_mes' => 78116];
    }

    // ── Section 1: config() ───────────────────────────────────────────────────

    /** @test */
    public function test_config_defaults_match_hard_rules(): void
    {
        $cfg = \LTMS_Business_Dropi_Rules::config();

        $this->assertSame('portafolio', $cfg['mode']);
        $this->assertSame(25000.0, $cfg['flete']);
        $this->assertSame(10000.0, $cfg['cpa']);
        $this->assertSame(20000.0, $cfg['min_margin']);
        $this->assertSame(51, $cfg['min_stock']);
        $this->assertSame(['S', 'A', 'B'], $cfg['allowed_tiers']);
        $this->assertTrue($cfg['require_image']);
        $this->assertTrue($cfg['require_price']);
        $this->assertTrue($cfg['block_dropi_images']);
    }

    /** @test */
    public function test_config_overrides_and_sanitization(): void
    {
        $cfg = \LTMS_Business_Dropi_Rules::config([
            'min_stock'   => -5,      // → 0
            'flete'       => '30000', // → 30000.0
            'markup'      => 0.5,     // → 1.0 (mínimo)
            'markup_max'  => 2.0,     // → max(1.0, 2.0) = 2.0
            'mode'        => 'invalid-mode',
            'allowed_tiers' => ['S', 'X', 'B'],
        ]);

        $this->assertSame(0, $cfg['min_stock']);
        $this->assertSame(30000.0, $cfg['flete']);
        $this->assertSame(1.0, $cfg['markup']);
        $this->assertSame(2.0, $cfg['markup_max']);
        $this->assertSame('portafolio', $cfg['mode']); // modo inválido → default
        $this->assertSame(['S', 'B'], $cfg['allowed_tiers']); // X eliminado
    }

    // ── Section 2: normalize_product() ────────────────────────────────────────

    /** @test */
    public function test_normalize_from_feed_format(): void
    {
        $p = \LTMS_Business_Dropi_Rules::normalize_product([
            'id'               => 814947,
            'nombre'           => 'RODILLERA EXTRA LARGA',
            'tipo'             => 'SIMPLE',
            'precio_proveedor' => 9000,
            'precio_sugerido'  => 15000,
            'stock'            => '312',
            'tier'             => 's',
            'vendidas_dia'     => 146,
            'proveedor_id'     => 2498,
            'proveedor'        => 'HOBBY CITY',
        ]);

        $this->assertSame('814947', $p['id']);
        $this->assertSame(9000.0, $p['costo']);
        $this->assertSame(15000.0, $p['pvp_dropi']);
        $this->assertSame(312, $p['stock']);
        $this->assertSame('S', $p['tier']); // normalizado a mayúscula
        $this->assertSame('2498', $p['proveedor_id']);
    }

    /** @test */
    public function test_normalize_from_bff_format(): void
    {
        $p = \LTMS_Business_Dropi_Rules::normalize_product([
            'id'              => 8779,
            'name'            => 'FAJA CINTURIILLA CHALECO SIN CIERRE',
            'type'            => 'SIMPLE',
            'sale_price'      => 12000,
            'suggested_price' => 18000,
            'stock'           => 225,
            'supplier_id'     => 2498,
            'supplier'        => 'HOBBY CITY',
            'urlImage'        => 'colombia/user/2498/logo/faja.jpg',
            'categories'      => 'Otro; Ropa Deportiva; Hogar',
        ]);

        $this->assertSame(12000.0, $p['costo']);
        $this->assertSame(18000.0, $p['pvp_dropi']);
        $this->assertSame('2498', $p['proveedor_id']);
        $this->assertSame(
            ['https://dropi.s3.amazonaws.com/colombia/user/2498/logo/faja.jpg'],
            $p['imagenes']
        );
        $this->assertSame(['Otro', 'Ropa Deportiva', 'Hogar'], $p['categorias']);
    }

    // ── Section 3: compute_price() ────────────────────────────────────────────

    /** @test */
    public function test_compute_price_guarantees_min_margin(): void
    {
        // Reprecio: costo 50000 → piso = 50000+35000+20000 = 105000 → terminación alza 105900.
        // Candidato markup 2.5x = 125000 → terminación baja 124900. Sin PVP de mercado (0).
        $precio = \LTMS_Business_Dropi_Rules::compute_price(
            \LTMS_Business_Dropi_Rules::normalize_product(['precio_proveedor' => 50000, 'precio_sugerido' => 0]),
            \LTMS_Business_Dropi_Rules::config(['mode' => 'reprecio'])
        );

        $this->assertNotNull($precio);
        $this->assertSame(124900.0, $precio['pvp_kache']);
        $this->assertSame(39900.0, $precio['margen_neto']);
        $this->assertFalse($precio['revisar']); // 2.498x <= 3.0
    }

    /** @test */
    public function test_compute_price_floor_never_breaks_margin_with_ending(): void
    {
        // Costo 9000: piso = 64000; terminación alza → 64900 (63900 rompería la garantía).
        $precio = \LTMS_Business_Dropi_Rules::compute_price(
            \LTMS_Business_Dropi_Rules::normalize_product(['precio_proveedor' => 9000, 'precio_sugerido' => 0]),
            \LTMS_Business_Dropi_Rules::config(['mode' => 'reprecio'])
        );

        $this->assertSame(64900.0, $precio['pvp_kache']);
        $this->assertSame(20900.0, $precio['margen_neto']);
        $this->assertTrue($precio['revisar']); // 7.21x > 3.0: invendible → revisión manual
    }

    /** @test */
    public function test_compute_price_uses_market_price_when_margin_ok(): void
    {
        // EDREDON: PVP Dropi 170000 ya deja 35000 de margen → se publica competitivo.
        $precio = \LTMS_Business_Dropi_Rules::compute_price(
            \LTMS_Business_Dropi_Rules::normalize_product(['precio_proveedor' => 100000, 'precio_sugerido' => 170000]),
            \LTMS_Business_Dropi_Rules::config(['mode' => 'reprecio'])
        );

        $this->assertSame(169900.0, $precio['pvp_kache']);
        $this->assertSame(34900.0, $precio['margen_neto']);
        $this->assertFalse($precio['revisar']);
    }

    /** @test */
    public function test_compute_price_flags_unsellable_markup(): void
    {
        // Producto muy barato (costo 500): piso de margen = 55500 → 55900 → 111.8x,
        // excede cualquier markup máximo (10x) → revisar.
        $precio = \LTMS_Business_Dropi_Rules::compute_price(
            \LTMS_Business_Dropi_Rules::normalize_product(['precio_proveedor' => 500, 'precio_sugerido' => 0]),
            \LTMS_Business_Dropi_Rules::config(['mode' => 'reprecio', 'markup' => 10.0, 'markup_max' => 10.0])
        );

        $this->assertNotNull($precio);
        $this->assertTrue($precio['revisar']);
    }

    /** @test */
    public function test_compute_price_returns_null_without_cost(): void
    {
        $this->assertNull(
            \LTMS_Business_Dropi_Rules::compute_price(
                \LTMS_Business_Dropi_Rules::normalize_product(['precio_proveedor' => 0])
            )
        );
    }

    /** @test */
    public function test_price_ending_psychological(): void
    {
        $this->assertSame(63900.0, \LTMS_Business_Dropi_Rules::price_ending(64000.0));
        $this->assertSame(249900.0, \LTMS_Business_Dropi_Rules::price_ending(250000.0));
        $this->assertSame(999.0, \LTMS_Business_Dropi_Rules::price_ending(999.0, \LTMS_Business_Dropi_Rules::config(['min_pvp' => 0])));
    }

    // ── Section 4: evaluate() ─────────────────────────────────────────────────

    /** @test */
    public function test_evaluate_approves_high_ticket_product(): void
    {
        // Modo estricto: EDREDON pasa R1-R7 (margen 35.000 >= 20.000 con PVP Dropi).
        $v = \LTMS_Business_Dropi_Rules::evaluate(
            $this->winner(),
            $this->good_supplier(),
            ['mode' => 'estricto']
        );

        $this->assertTrue($v['aprobado'], 'Motivos: ' . implode(' | ', $v['motivos']));
        $this->assertSame([], $v['motivos']);
        foreach ($v['reglas'] as $id => $regla) {
            $this->assertTrue($regla['ok'], "Regla $id falló: " . $regla['motivo']);
        }
    }

    /** @test */
    public function test_evaluate_rejects_fast_moving_cheap_product_in_strict_mode(): void
    {
        // RODILLERA: tier S, stock 312, foto, pero PVP Dropi 15000 → margen neto -29000.
        $p = \LTMS_Business_Dropi_Rules::normalize_product([
            'id'               => 814947,
            'nombre'           => 'RODILLERA EXTRA LARGA',
            'precio_proveedor' => 9000,
            'precio_sugerido'  => 15000,
            'stock'            => 312,
            'tier'             => 'S',
            'vendidas_dia'     => 146,
            'proveedor_id'     => 2498,
            'imagenes'         => ['https://dropi.s3.amazonaws.com/colombia/x.jpg'],
        ]);

        $v = \LTMS_Business_Dropi_Rules::evaluate($p, ['id' => '2498', 'pedidos_mes' => 39682], ['mode' => 'estricto']);

        $this->assertFalse($v['aprobado']);
        $this->assertFalse($v['reglas']['R5']['ok']);
        $this->assertStringContainsString('Margen neto', $v['reglas']['R5']['motivo']);
    }

    /** @test */
    public function test_evaluate_r1_rejects_missing_photo(): void
    {
        $p            = $this->winner();
        $p['imagenes'] = [];

        $v = \LTMS_Business_Dropi_Rules::evaluate($p, $this->good_supplier(), ['mode' => 'estricto']);

        $this->assertFalse($v['aprobado']);
        $this->assertFalse($v['reglas']['R1']['ok']);
        $this->assertStringContainsString('Sin foto', $v['reglas']['R1']['motivo']);
    }

    // ── Section 4b: R1 — imágenes con marca Dropi (no se suben; buscar imagen) ─

    /** @test */
    public function test_is_dropi_branded_image_detection(): void
    {
        $fn = \LTMS_Business_Dropi_Rules::class . '::is_dropi_branded_image';

        // Palabra "dropi" en el nombre de archivo (material de Dropi re-subido).
        $this->assertTrue(\LTMS_Business_Dropi_Rules::is_dropi_branded_image('https://dropi.s3.amazonaws.com/colombia/user/1/img/banner-dropi.jpg'));
        $this->assertTrue(\LTMS_Business_Dropi_Rules::is_dropi_branded_image('https://dropi.s3.amazonaws.com/colombia/user/1/img/Producto Dropi.png'));
        $this->assertTrue(\LTMS_Business_Dropi_Rules::is_dropi_branded_image('colombia/user/1/img/DROPILOGO.jpg'));

        // Host de marca Dropi distinto del bucket de almacenamiento.
        $this->assertTrue(\LTMS_Business_Dropi_Rules::is_dropi_branded_image('https://www.dropi.co/assets/foto.jpg'));

        // Fotos legítimas: bucket de almacenamiento con filename limpio.
        $this->assertFalse(\LTMS_Business_Dropi_Rules::is_dropi_branded_image('https://dropi.s3.amazonaws.com/colombia/user/359739/img/edredon.jpg'));
        $this->assertFalse(\LTMS_Business_Dropi_Rules::is_dropi_branded_image('https://cdn.proveedor.com/img/abc.jpg?fm=webp'));
        $this->assertFalse(\LTMS_Business_Dropi_Rules::is_dropi_branded_image(''));
    }

    /** @test */
    public function test_normalize_separates_dropi_branded_images(): void
    {
        $p = \LTMS_Business_Dropi_Rules::normalize_product([
            'id'               => 88002,
            'nombre'           => 'PRODUCTO CON FOTO DE MARCA',
            'precio_proveedor' => 100000,
            'precio_sugerido'  => 170000,
            'stock'            => 221,
            'tier'             => 'A',
            'proveedor_id'     => 359739,
            'imagenes'         => [
                'https://dropi.s3.amazonaws.com/colombia/user/359739/img/limpia.jpg',
                'https://dropi.s3.amazonaws.com/colombia/user/359739/img/banner-dropi.jpg',
            ],
        ]);

        $this->assertSame(
            ['https://dropi.s3.amazonaws.com/colombia/user/359739/img/limpia.jpg'],
            $p['imagenes']
        );
        $this->assertSame(
            ['https://dropi.s3.amazonaws.com/colombia/user/359739/img/banner-dropi.jpg'],
            $p['imagenes_bloqueadas']
        );
    }

    /** @test */
    public function test_evaluate_branded_only_images_goes_to_revision(): void
    {
        $raw = [
            'id'               => 88002,
            'nombre'           => 'PRODUCTO CON SOLO FOTO DE MARCA',
            'tipo'             => 'SIMPLE',
            'precio_proveedor' => 100000,
            'precio_sugerido'  => 170000,
            'stock'            => 221,
            'tier'             => 'A',
            'vendidas_dia'     => 10,
            'proveedor_id'     => 359739,
            'imagenes'         => ['https://dropi.s3.amazonaws.com/colombia/user/359739/img/banner-dropi.jpg'],
        ];

        $v = \LTMS_Business_Dropi_Rules::evaluate($raw, $this->good_supplier(), ['mode' => 'estricto']);

        $this->assertFalse($v['aprobado']);
        $this->assertTrue($v['revisar'], 'Solo R1 con marca Dropi → cola de revisión');
        $this->assertTrue($v['buscar_imagen']);
        $this->assertStringContainsString('buscar una imagen limpia', $v['reglas']['R1']['motivo']);

        // filter_candidates: cae en "revision", no en rechazados.
        $res = \LTMS_Business_Dropi_Rules::filter_candidates(
            [$raw],
            ['359739' => $this->good_supplier()],
            ['mode' => 'estricto']
        );
        $this->assertCount(1, $res['revision']);
        $this->assertCount(0, $res['rechazados']);
    }

    /** @test */
    public function test_evaluate_branded_plus_other_failure_is_rejected(): void
    {
        $raw = [
            'id'               => 88003,
            'nombre'           => 'PRODUCTO FOTO MARCA Y SIN STOCK',
            'tipo'             => 'SIMPLE',
            'precio_proveedor' => 100000,
            'precio_sugerido'  => 170000,
            'stock'            => 10,
            'tier'             => 'A',
            'proveedor_id'     => 359739,
            'imagenes'         => ['https://dropi.s3.amazonaws.com/colombia/user/359739/img/banner-dropi.jpg'],
        ];

        $v = \LTMS_Business_Dropi_Rules::evaluate($raw, $this->good_supplier(), ['mode' => 'estricto']);

        $this->assertFalse($v['aprobado']);
        $this->assertFalse($v['revisar'], 'Falla R1 + R3 → rechazo duro, no cola de imagen');
        $this->assertTrue($v['buscar_imagen']);
        $this->assertCount(2, $v['motivos']);
    }

    /** @test */
    public function test_evaluate_block_dropi_images_disabled_publishes(): void
    {
        $raw = [
            'id'               => 88002,
            'nombre'           => 'PRODUCTO CON FOTO DE MARCA (BLOQUEO OFF)',
            'tipo'             => 'SIMPLE',
            'precio_proveedor' => 100000,
            'precio_sugerido'  => 170000,
            'stock'            => 221,
            'tier'             => 'A',
            'vendidas_dia'     => 10,
            'proveedor_id'     => 359739,
            'imagenes'         => ['https://dropi.s3.amazonaws.com/colombia/user/359739/img/banner-dropi.jpg'],
        ];

        $v = \LTMS_Business_Dropi_Rules::evaluate(
            $raw,
            $this->good_supplier(),
            ['mode' => 'estricto', 'block_dropi_images' => false]
        );

        $this->assertTrue($v['aprobado'], 'Motivos: ' . implode(' | ', $v['motivos']));
        $this->assertFalse($v['buscar_imagen']);
    }

    /** @test */
    public function test_evaluate_r3_rejects_low_and_unknown_stock(): void
    {
        $p  = $this->winner();
        $p['stock'] = 50; // límite exacto: stock > 50 exigido → rechaza

        $v = \LTMS_Business_Dropi_Rules::evaluate($p, $this->good_supplier(), ['mode' => 'estricto']);
        $this->assertFalse($v['reglas']['R3']['ok']);

        $p2 = $this->winner();
        $p2['stock'] = null;

        $v2 = \LTMS_Business_Dropi_Rules::evaluate($p2, $this->good_supplier(), ['mode' => 'estricto']);
        $this->assertFalse($v2['reglas']['R3']['ok']);
        $this->assertStringContainsString('desconocido', $v2['reglas']['R3']['motivo']);
    }

    /** @test */
    public function test_evaluate_r3_boundary_passes_with_51(): void
    {
        $p = $this->winner();
        $p['stock'] = 51;

        $v = \LTMS_Business_Dropi_Rules::evaluate($p, $this->good_supplier(), ['mode' => 'estricto']);
        $this->assertTrue($v['reglas']['R3']['ok']);
    }

    /** @test */
    public function test_evaluate_r2_rejects_garbage_pvp(): void
    {
        // 10 productos del ranking tienen precio_sugerido = 1 (basura de Dropi).
        $p = $this->winner();
        $p['pvp_dropi'] = 1;

        $v = \LTMS_Business_Dropi_Rules::evaluate($p, $this->good_supplier(), ['mode' => 'estricto']);

        $this->assertFalse($v['reglas']['R2']['ok']);
        $this->assertStringContainsString('pricing manual', $v['reglas']['R2']['motivo']);
    }

    /** @test */
    public function test_evaluate_r4_rejects_non_allowed_tier(): void
    {
        // Un producto C (sin ventas) no se publica aunque el margen sea bueno.
        $p = $this->winner();
        $p['tier'] = 'C';

        $v = \LTMS_Business_Dropi_Rules::evaluate($p, $this->good_supplier(), ['mode' => 'estricto']);

        $this->assertFalse($v['reglas']['R4']['ok']);
        $this->assertFalse($v['aprobado']);
    }

    /** @test */
    public function test_evaluate_r4_accepts_high_margin_tier_b(): void
    {
        // Decision 2026-11-11: B se admite — el piso real de calidad es R5 (margen).
        $p = $this->winner();
        $p['tier'] = 'B';

        $v = \LTMS_Business_Dropi_Rules::evaluate($p, $this->good_supplier(), ['mode' => 'estricto']);

        $this->assertTrue($v['reglas']['R4']['ok']);
        $this->assertTrue($v['aprobado'], 'Motivos: ' . implode(' | ', $v['motivos']));
    }

    /** @test */
    public function test_evaluate_reprecio_mode_republishes_fast_mover(): void
    {
        // RODILLERA en modo reprecio: PVP KACHE = max(15000, 9000+55000, 9000*2.5) = 64000
        // → 63900 con markup 7.1x > 3.0 → revisar (no publica, ni rechaza duro).
        $p = \LTMS_Business_Dropi_Rules::normalize_product([
            'id'               => 814947,
            'nombre'           => 'RODILLERA EXTRA LARGA',
            'precio_proveedor' => 9000,
            'precio_sugerido'  => 15000,
            'stock'            => 312,
            'tier'             => 'S',
            'vendidas_dia'     => 146,
            'proveedor_id'     => 2498,
            'imagenes'         => ['https://dropi.s3.amazonaws.com/colombia/x.jpg'],
        ]);

        $v = \LTMS_Business_Dropi_Rules::evaluate($p, ['id' => '2498', 'pedidos_mes' => 39682], ['mode' => 'reprecio']);

        $this->assertFalse($v['aprobado']);
        $this->assertTrue($v['revisar']);
        $this->assertStringContainsString('revisión manual', $v['reglas']['R5']['motivo']);
    }

    // ── Section 5: required_margin() ──────────────────────────────────────────

    /** @test */
    public function test_required_margin_portfolio_fast_s_gets_reduced_floor(): void
    {
        $p = \LTMS_Business_Dropi_Rules::normalize_product([
            'tier' => 'S', 'vendidas_dia' => 146,
        ]);

        $this->assertSame(
            5000.0,
            \LTMS_Business_Dropi_Rules::required_margin($p, \LTMS_Business_Dropi_Rules::config())
        );
    }

    /** @test */
    public function test_required_margin_portfolio_slow_s_keeps_full_margin(): void
    {
        $p = \LTMS_Business_Dropi_Rules::normalize_product([
            'tier' => 'S', 'vendidas_dia' => 79, // < 80 (umbral alta velocidad)
        ]);

        $this->assertSame(20000.0, \LTMS_Business_Dropi_Rules::required_margin($p, \LTMS_Business_Dropi_Rules::config()));
    }

    // ── Section 6: evaluate_supplier() ────────────────────────────────────────

    /** @test */
    public function test_supplier_whitelist_always_passes(): void
    {
        $cfg = \LTMS_Business_Dropi_Rules::config(['supplier_whitelist' => ['205895']]);

        $r = \LTMS_Business_Dropi_Rules::evaluate_supplier(
            ['id' => '205895', 'pedidos_mes' => 0],
            [],
            $cfg
        );

        $this->assertTrue($r['ok']);
    }

    /** @test */
    public function test_supplier_min_orders_threshold(): void
    {
        $cfg = \LTMS_Business_Dropi_Rules::config(['supplier_min_orders' => 1000]);

        $ok = \LTMS_Business_Dropi_Rules::evaluate_supplier(['id' => '1', 'pedidos_mes' => 1000], [], $cfg);
        $no = \LTMS_Business_Dropi_Rules::evaluate_supplier(['id' => '2', 'pedidos_mes' => 999], [], $cfg);

        $this->assertTrue($ok['ok']);
        $this->assertFalse($no['ok']);
    }

    /** @test */
    public function test_supplier_verified_with_sales_passes(): void
    {
        $r = \LTMS_Business_Dropi_Rules::evaluate_supplier(
            ['id' => '3', 'pedidos_mes' => 300, 'verified' => true],
            [],
            \LTMS_Business_Dropi_Rules::config()
        );

        $this->assertTrue($r['ok']);
    }

    /** @test */
    public function test_supplier_without_metrics_fails(): void
    {
        $r = \LTMS_Business_Dropi_Rules::evaluate_supplier(['id' => '4'], [], \LTMS_Business_Dropi_Rules::config());

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('sin métricas', $r['motivo']);
    }

    // ── Section 7: filter_candidates() ────────────────────────────────────────

    /** @test */
    public function test_filter_candidates_classifies_correctly(): void
    {
        $aprobable = $this->winner();
        $sin_foto  = array_merge($this->winner(), ['id' => 2, 'imagenes' => []]);
        $caro_demasiado = array_merge($this->winner(), ['id' => 3, 'precio_proveedor' => 9000, 'precio_sugerido' => 0, 'tier' => 'A']);

        $res = \LTMS_Business_Dropi_Rules::filter_candidates(
            [$aprobable, $sin_foto, $caro_demasiado],
            ['359739' => $this->good_supplier()],
            ['mode' => 'estricto']
        );

        $this->assertCount(1, $res['aprobados']);
        $this->assertCount(2, $res['rechazados']);
        $this->assertCount(0, $res['revision']);
    }

    // ── Section 8: compute_tier / percentile / looks_like_image ──────────────

    /** @test */
    public function test_compute_tier_semantics_match_report(): void
    {
        $this->assertSame('S', \LTMS_Business_Dropi_Rules::compute_tier(146, 40.0, 100.0, 60.0));
        $this->assertSame('A', \LTMS_Business_Dropi_Rules::compute_tier(65, 30.0, 100.0, 60.0));
        $this->assertSame('B', \LTMS_Business_Dropi_Rules::compute_tier(10, 10.0, 100.0, 60.0));
        $this->assertSame('C', \LTMS_Business_Dropi_Rules::compute_tier(0, 50.0, 100.0, 60.0));
        $this->assertSame('D', \LTMS_Business_Dropi_Rules::compute_tier(-1, 50.0, 100.0, 60.0));
    }

    /** @test */
    public function test_percentile_linear_interpolation(): void
    {
        $velocities = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];

        $this->assertSame(0.0, \LTMS_Business_Dropi_Rules::percentile([], 85));
        $this->assertSame(5.0, \LTMS_Business_Dropi_Rules::percentile([5], 85));
        $this->assertEqualsWithDelta(8.65, \LTMS_Business_Dropi_Rules::percentile($velocities, 85), 0.001);
        $this->assertEqualsWithDelta(6.4, \LTMS_Business_Dropi_Rules::percentile($velocities, 60), 0.001);
    }

    /** @test */
    public function test_looks_like_image_validation(): void
    {
        $this->assertTrue(\LTMS_Business_Dropi_Rules::looks_like_image('https://dropi.s3.amazonaws.com/colombia/user/1/img/a.jpg'));
        $this->assertTrue(\LTMS_Business_Dropi_Rules::looks_like_image('https://cdn.example.com/img/abc?format=webp'));
        $this->assertFalse(\LTMS_Business_Dropi_Rules::looks_like_image('https://example.com/not-image.pdf'));
        $this->assertFalse(\LTMS_Business_Dropi_Rules::looks_like_image('javascript:alert(1)'));
        $this->assertFalse(\LTMS_Business_Dropi_Rules::looks_like_image(''));
    }

    // ── Section 9: merge_feed_products() ─────────────────────────────────────

    /** @test */
    public function test_merge_feed_products_enriches_with_tier_from_rankings(): void
    {
        $decoded = [
            'productos' => [
                ['id' => 1, 'nombre' => 'A', 'precio_proveedor' => 100, 'serie' => [['d' => '2026-12-02', 's' => 10]]],
                ['id' => 2, 'nombre' => 'B'],
            ],
            'ranking_total' => [
                ['id' => 1, 'tier' => 'B', 'vendidas_dia' => 159, 'imagenes' => ['https://dropi.s3.amazonaws.com/x.jpg']],
            ],
        ];

        $merged = \LTMS_Business_Dropi_Rules::merge_feed_products($decoded);

        $this->assertCount(2, $merged);
        $this->assertSame('B', $merged[0]['tier']);
        $this->assertSame(159, $merged[0]['vendidas_dia']);
        $this->assertSame('A', $merged[0]['nombre']);          // conserva campos del catálogo
        $this->assertArrayHasKey('serie', $merged[0]);          // y la serie del catálogo
        $this->assertSame('B', $merged[1]['nombre']);
        $this->assertArrayNotHasKey('tier', $merged[1]);        // sin ranking: sin tier (R4 lo trata C)
    }

    /** @test */
    public function test_merge_feed_products_dedup_by_id_and_counts(): void
    {
        $decoded = [
            'productos'     => [['id' => 1], ['id' => 2]],
            'ranking_hoy'   => [['id' => 1]],
            'ranking_total' => [['id' => 1], ['id' => 3]],
        ];

        $merged = \LTMS_Business_Dropi_Rules::merge_feed_products($decoded);

        $this->assertCount(3, $merged);
        $this->assertSame([1, 2, 3], array_map('intval', array_column($merged, 'id')));
    }

    /** @test */
    public function test_merge_feed_products_flat_list_fallback(): void
    {
        $merged = \LTMS_Business_Dropi_Rules::merge_feed_products([
            ['id' => 10, 'nombre' => 'X'],
            ['id' => 11, 'nombre' => 'Y'],
        ]);

        $this->assertCount(2, $merged);
    }

    /** @test */
    public function test_merge_feed_products_ignores_invalid_rows(): void
    {
        $merged = \LTMS_Business_Dropi_Rules::merge_feed_products([
            'productos' => [['id' => 1], 'basura', ['sin_id' => true], ['id' => 2]],
        ]);

        $this->assertCount(2, $merged);
    }
}
