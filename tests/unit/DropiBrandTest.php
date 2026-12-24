<?php
/**
 * DropiBrandTest — Tests unitarios para LTMS_Business_Dropi_Brand
 *
 * Cubre:
 *   1. config() — defaults de marca, overrides y sanidad (sin HTML, prefijo alfanumérico)
 *   2. sku() — formato {PREFIJO}-{id}, sanitización, fallback DRP, vacío sin ID
 *   3. description_html() — voz de marca KACHÉ, categorías, envío, retracto,
 *      escape de HTML dinámico y tolerancia a datos faltantes
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

use LTMS_Business_Dropi_Brand;

/**
 * @covers LTMS_Business_Dropi_Brand
 */
class DropiBrandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\stubs([
            'get_option'    => static fn(string $k, mixed $d = false): mixed => $d,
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

    /** Producto normalizado tipo EDREDON. */
    private function producto(): array
    {
        return [
            'id'               => '88001',
            'nombre'           => 'EDREDON UNICOLOR OVEJERO CAMA DOBLE 5PZ',
            'tipo'             => 'SIMPLE',
            'costo'            => 100000.0,
            'pvp_dropi'        => 170000.0,
            'stock'            => 221,
            'imagenes'         => ['https://dropi.s3.amazonaws.com/colombia/user/359739/img/edredon.jpg'],
            'imagenes_bloqueadas' => [],
            'tier'             => 'A',
            'vendidas_dia'     => 10.0,
            'proveedor_id'     => '359739',
            'proveedor_nombre' => 'LAS VEGAS HOME',
            'categorias'       => ['Hogar', 'Dormitorio'],
        ];
    }

    // ── Section 1: config() ───────────────────────────────────────────────────

    /** @test */
    public function test_config_defaults_match_brand(): void
    {
        $cfg = LTMS_Business_Dropi_Brand::config();

        $this->assertSame('KACHÉ', $cfg['brand_name']);
        $this->assertSame('Más marcas, más ahorro', $cfg['tagline']);
        $this->assertSame('KCH', $cfg['sku_prefix']);
    }

    /** @test */
    public function test_config_overrides_and_sanitization(): void
    {
        $cfg = LTMS_Business_Dropi_Brand::config([
            'brand_name' => '<b>Kache</b>  Store ',   // sin HTML ni espacios dobles
            'tagline'    => "  Más   ahorro\t\t",      // espacios normalizados
            'sku_prefix' => 'kch-01!',                  // solo alfanumérico, mayúsculas
        ]);

        $this->assertSame('Kache Store', $cfg['brand_name']);
        $this->assertSame('Más ahorro', $cfg['tagline']);
        $this->assertSame('KCH01', $cfg['sku_prefix']);
    }

    /** @test */
    public function test_config_empty_prefix_falls_back_to_drp(): void
    {
        $cfg = LTMS_Business_Dropi_Brand::config(['sku_prefix' => '***']);

        $this->assertSame('DRP', $cfg['sku_prefix']);
    }

    // ── Section 2: sku() ──────────────────────────────────────────────────────

    /** @test */
    public function test_sku_basic_format(): void
    {
        $this->assertSame('KCH-88001', LTMS_Business_Dropi_Brand::sku('88001'));
    }

    /** @test */
    public function test_sku_empty_id_returns_empty(): void
    {
        $this->assertSame('', LTMS_Business_Dropi_Brand::sku(''));
        $this->assertSame('', LTMS_Business_Dropi_Brand::sku('   '));
    }

    /** @test */
    public function test_sku_sanitizes_id(): void
    {
        $this->assertSame('KCH-88001a', LTMS_Business_Dropi_Brand::sku(' 88 001!!a '));
        $this->assertSame('KCH-88.001-A', LTMS_Business_Dropi_Brand::sku('88.001-A'));
    }

    /** @test */
    public function test_sku_uses_custom_prefix(): void
    {
        $this->assertSame('DRP-88001', LTMS_Business_Dropi_Brand::sku('88001', ['sku_prefix' => '']));
    }

    // ── Section 3: description_html() ─────────────────────────────────────────

    /** @test */
    public function test_description_contains_brand_elements(): void
    {
        $html = LTMS_Business_Dropi_Brand::description_html($this->producto());

        $this->assertStringContainsString('¡KACHÉ!', $html);
        $this->assertStringContainsString('Más marcas, más ahorro', $html);
        $this->assertStringContainsString('EDREDON UNICOLOR OVEJERO CAMA DOBLE 5PZ', $html);
        $this->assertStringContainsString('Hogar, Dormitorio', $html);
        $this->assertStringContainsString('guía de rastreo', $html);
        $this->assertStringContainsString('garantía KACHÉ', $html);
        $this->assertStringContainsString('5 días hábiles', $html);
        $this->assertStringContainsString('Ley 1480 de 2011', $html);
        $this->assertStringContainsString('<h3>Envíos y entregas</h3>', $html, 'UIQA-FIX-002: las secciones de la ficha deben ser H3, no H4.' );
        $this->assertStringContainsString('<h3>Garantía y soporte</h3>', $html, 'UIQA-FIX-002: las secciones de la ficha deben ser H3, no H4.' );
        $this->assertStringNotContainsString('<h4>', $html, 'UIQA-FIX-002: la ficha no debe emitir H4 bajo el H2 de descripción.' );
    }

    /** @test */
    public function test_description_never_reveals_supplier_name(): void
    {
        $html = LTMS_Business_Dropi_Brand::description_html($this->producto());

        $this->assertStringNotContainsString('LAS VEGAS HOME', $html);
        $this->assertStringContainsString('proveedor aliado verificado.', $html);
    }

    /** @test */
    public function test_description_escapes_dynamic_html(): void
    {
        $producto               = $this->producto();
        $producto['nombre']     = 'Producto <script>alert(1)</script> X';
        $producto['proveedor_nombre'] = 'Prov <img src=x onerror=alert(2)>';

        $html = LTMS_Business_Dropi_Brand::description_html($producto);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img ', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    /** @test */
    public function test_description_without_categories_and_supplier(): void
    {
        $producto = $this->producto();
        unset($producto['categorias'], $producto['proveedor_nombre']);

        $html = LTMS_Business_Dropi_Brand::description_html($producto);

        $this->assertStringNotContainsString('Categoría', $html);
        $this->assertStringContainsString('proveedor aliado verificado.', $html);
    }

    /** @test */
    public function test_description_accepts_raw_feed_keys(): void
    {
        $html = LTMS_Business_Dropi_Brand::description_html([
            'name'      => 'PROTECTOR OFERTA + cob NAVIDAD',
            'supplier'  => 'LAS VEGAS HOME',
            'categories'=> ['Hogar'],
        ]);

        $this->assertStringContainsString('PROTECTOR OFERTA + cob NAVIDAD', $html);
        $this->assertStringContainsString('Hogar', $html);
    }

    /** @test */
    public function test_description_limits_categories_to_three(): void
    {
        $producto             = $this->producto();
        $producto['categorias'] = ['Hogar', 'Dormitorio', 'Textil', 'Navidad', 'Extras'];

        $html = LTMS_Business_Dropi_Brand::description_html($producto);

        $this->assertStringContainsString('Hogar, Dormitorio, Textil', $html);
        $this->assertStringNotContainsString('Navidad', $html);
    }
}
