<?php
/**
 * DropiFeedIngestTest — Tests unitarios para LTMS_Business_Dropi_Feed_Ingest
 *
 * Cubre la lógica pura (sin WordPress):
 *   1. check_token()  — token de option, fail-closed, comparación constante
 *   2. parse_feed()   — JSON plano, envoltorio DASH_DATA (data.js), BOM, inválido
 *   3. feed_summary() — conteos tolerantes por formato
 *   4. persist()      — escritura atómica en directorio temporal
 *   5. ensure_feed_url_option() — autoconfigura solo si está vacía
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

use LTMS_Business_Dropi_Feed_Ingest;

/**
 * @covers LTMS_Business_Dropi_Feed_Ingest
 */
class DropiFeedIngestTest extends TestCase
{
    /** Token usado en los tests. */
    private const TOKEN = 'token-secreto-123';

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        // La option del token tiene valor; el feed_url empieza vacío.
        Functions\stubs([
            'get_option' => static fn(string $k, mixed $d = false): mixed
                => 'ltms_dropi_feed_token' === $k ? self::TOKEN : $d,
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

    // ── 1. check_token() ──────────────────────────────────────────────────────

    /** @test */
    public function test_check_token_accepts_valid_token(): void
    {
        $this->assertTrue(LTMS_Business_Dropi_Feed_Ingest::check_token(self::TOKEN));
    }

    /** @test */
    public function test_check_token_rejects_wrong_token(): void
    {
        $this->assertFalse(LTMS_Business_Dropi_Feed_Ingest::check_token('otro-token'));
    }

    /** @test */
    public function test_check_token_fails_closed_without_header(): void
    {
        $this->assertFalse(LTMS_Business_Dropi_Feed_Ingest::check_token(null));
        $this->assertFalse(LTMS_Business_Dropi_Feed_Ingest::check_token(''));
    }

    /** @test */
    public function test_check_token_fails_closed_without_configured_token(): void
    {
        $this->assertFalse(LTMS_Business_Dropi_Feed_Ingest::check_token(self::TOKEN, ['token' => '']));
    }

    /** @test */
    public function test_check_token_override_takes_precedence(): void
    {
        $this->assertTrue(LTMS_Business_Dropi_Feed_Ingest::check_token('otro', ['token' => 'otro']));
        $this->assertFalse(LTMS_Business_Dropi_Feed_Ingest::check_token(self::TOKEN, ['token' => 'otro']));
    }

    // ── 2. parse_feed() ───────────────────────────────────────────────────────

    /** @test */
    public function test_parse_feed_plain_json(): void
    {
        $feed = LTMS_Business_Dropi_Feed_Ingest::parse_feed('{"fecha":"2026-12-01","productos":[{"id":1}]}');

        $this->assertSame('2026-12-01', $feed['fecha']);
        $this->assertCount(1, $feed['productos']);
    }

    /** @test */
    public function test_parse_feed_tolerates_dash_data_wrapper(): void
    {
        $raw = "const DASH_DATA = {\"fecha\":\"2026-12-01\",\"productos\":[1,2,3]};";
        $feed = LTMS_Business_Dropi_Feed_Ingest::parse_feed($raw);

        $this->assertSame('2026-12-01', $feed['fecha']);
        $this->assertCount(3, $feed['productos']);
    }

    /** @test */
    public function test_parse_feed_strips_bom_and_whitespace(): void
    {
        $raw = "\xEF\xBB\xBF  \r\n{\"fecha\":\"x\",\"productos\":[]}  \n";
        $feed = LTMS_Business_Dropi_Feed_Ingest::parse_feed($raw);

        $this->assertSame('x', $feed['fecha']);
    }

    /** @test */
    public function test_parse_feed_rejects_non_json(): void
    {
        $this->expectException(\RuntimeException::class);
        LTMS_Business_Dropi_Feed_Ingest::parse_feed('esto no es json');
    }

    /** @test */
    public function test_parse_feed_rejects_empty_body(): void
    {
        $this->expectException(\RuntimeException::class);
        LTMS_Business_Dropi_Feed_Ingest::parse_feed('   ');
    }

    // ── 3. feed_summary() ─────────────────────────────────────────────────────

    /** @test */
    public function test_feed_summary_counts_productos_and_proveedores(): void
    {
        $resumen = LTMS_Business_Dropi_Feed_Ingest::feed_summary([
            'fecha'       => '2026-12-01',
            'productos'   => array_fill(0, 7, ['id' => 1]),
            'proveedores' => [['id' => 'a'], ['id' => 'b']],
        ]);

        $this->assertSame(7, $resumen['productos']);
        $this->assertSame(2, $resumen['proveedores']);
        $this->assertSame('2026-12-01', $resumen['fecha']);
    }

    /** @test */
    public function test_feed_summary_supports_alternative_keys(): void
    {
        $resumen = LTMS_Business_Dropi_Feed_Ingest::feed_summary([
            'ranking_total' => array_fill(0, 5, []),
            'suppliers'     => [['id' => 'x']],
        ]);

        $this->assertSame(5, $resumen['productos']);
        $this->assertSame(1, $resumen['proveedores']);
        $this->assertSame('', $resumen['fecha']);
    }

    // ── 4. persist() ──────────────────────────────────────────────────────────

    /** @test */
    public function test_persist_writes_file_atomically_and_returns_summary(): void
    {
        $dir = sys_get_temp_dir() . '/ltms-dropi-test-' . getmypid();

        $feed = [
            'fecha'       => '2026-12-01',
            'productos'   => [['id' => 88001, 'nombre' => 'EDREDON ñ á <ok>']],
            'proveedores' => [['id' => '359739']],
        ];

        $guardado = LTMS_Business_Dropi_Feed_Ingest::persist($feed, $dir);

        $this->assertFileExists($guardado['path']);
        $this->assertSame(1, $guardado['productos']);
        $this->assertSame(1, $guardado['proveedores']);
        $this->assertStringEndsWith('ltms-dropi/feed.json', str_replace('\\', '/', $guardado['path']));

        $contenido = (string) file_get_contents($guardado['path']);
        $this->assertStringContainsString('EDREDON', $contenido);

        $decodificado = json_decode($contenido, true);
        $this->assertIsArray($decodificado);
        $this->assertSame('EDREDON ñ á <ok>', $decodificado['productos'][0]['nombre']);

        // Sin .tmp residuales
        $residuales = glob($dir . '/ltms-dropi/*.tmp-*');
        $this->assertSame([], $residuales ?: []);

        // Limpieza
        @unlink($guardado['path']);
        @rmdir(dirname($guardado['path']));
        @rmdir($dir);
    }

    /** @test */
    public function test_persist_creates_missing_directory(): void
    {
        $dir = sys_get_temp_dir() . '/ltms-dropi-test-nested-' . getmypid() . '/a/b';

        $guardado = LTMS_Business_Dropi_Feed_Ingest::persist(['productos' => []], $dir);

        $this->assertFileExists($guardado['path']);

        @unlink($guardado['path']);
        @rmdir(dirname($guardado['path']));
        @rmdir($dir . '/a');
        @rmdir($dir);
    }

    /** @test */
    public function test_check_token_accepts_v2_encrypted_token(): void
    {
        $ciphertext = \LTMS_Core_Security::encrypt(self::TOKEN);
        $this->assertStringStartsWith('v2:', $ciphertext);
        Functions\when('get_option')->alias(
            static fn(string $key, mixed $default = false): mixed => 'ltms_dropi_feed_token' === $key ? $ciphertext : $default
        );
        \LTMS_Core_Config::flush_cache();

        $this->assertTrue(LTMS_Business_Dropi_Feed_Ingest::check_token(self::TOKEN));
    }

    /** @test */
    public function test_ensure_feed_url_option_updates_group_and_individual_option(): void
    {
        $path = '/ruta/uploads/ltms-dropi/feed.json';
        $writes = [];
        Functions\when('get_option')->alias(
            static function (string $key, mixed $default = null) use (&$writes): mixed {
                if ('ltms_settings' === $key) {
                    return $writes['ltms_settings'] ?? ['ltms_dropi_feed_url' => ''];
                }
                if ('ltms_dropi_feed_url' === $key) {
                    return $writes[$key] ?? null;
                }
                return $default;
            }
        );
        Functions\when('update_option')->alias(
            static function (string $key, mixed $value) use (&$writes): bool {
                $writes[$key] = $value;
                return true;
            }
        );
        \LTMS_Core_Config::flush_cache();

        $this->assertTrue(LTMS_Business_Dropi_Feed_Ingest::ensure_feed_url_option($path));
        \LTMS_Core_Config::flush_cache();
        $this->assertSame($path, \LTMS_Core_Config::get('ltms_dropi_feed_url'));
        $this->assertSame($path, $writes['ltms_dropi_feed_url']);
        $this->assertSame($path, $writes['ltms_settings']['ltms_dropi_feed_url']);
    }

    /** @test */
    public function test_ensure_feed_url_option_reports_failed_group_write(): void
    {
        Functions\when('get_option')->alias(
            static fn(string $key, mixed $default = null): mixed => 'ltms_settings' === $key
                ? ['ltms_dropi_feed_url' => '']
                : $default
        );
        Functions\when('update_option')->alias(
            static fn(string $key, mixed $value): bool => 'ltms_dropi_feed_url' === $key
        );
        \LTMS_Core_Config::flush_cache();

        $this->assertFalse(
            LTMS_Business_Dropi_Feed_Ingest::ensure_feed_url_option('/ruta/feed.json'),
            'No debe reportar autoconfiguración exitosa si ltms_settings no se actualiza.'
        );
        \LTMS_Core_Config::flush_cache();
        $this->assertSame('', \LTMS_Core_Config::get('ltms_dropi_feed_url'));
    }

    // ── 5. ensure_feed_url_option() ───────────────────────────────────────────

    /** @test */
    public function test_ensure_feed_url_option_sets_when_empty(): void
    {
        $llamadas = [];
        Functions\stubs([
            'update_option' => function ( string $k, mixed $v ) use ( &$llamadas ): bool {
                $llamadas[] = [ $k, $v ];
                return true;
            },
        ]);

        $this->assertTrue(LTMS_Business_Dropi_Feed_Ingest::ensure_feed_url_option('/ruta/uploads/ltms-dropi/feed.json'));
        $this->assertSame([
            ['ltms_settings', ['ltms_dropi_feed_url' => '/ruta/uploads/ltms-dropi/feed.json']],
            ['ltms_dropi_feed_url', '/ruta/uploads/ltms-dropi/feed.json'],
        ], $llamadas);
    }

    /** @test */
    public function test_ensure_feed_url_option_respects_existing_value(): void
    {
        $llamadas = [];
        Functions\stubs([
            'update_option' => function ( string $k, mixed $v ) use ( &$llamadas ): bool {
                $llamadas[] = [ $k, $v ];
                return true;
            },
        ]);

        $this->assertFalse(
            LTMS_Business_Dropi_Feed_Ingest::ensure_feed_url_option('/otra/ruta/feed.json', ['feed_url' => 'https://ya/configurada'])
        );
        $this->assertSame([], $llamadas);
    }
}
