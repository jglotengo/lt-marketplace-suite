<?php
/**
 * DropiSyncRefreshTest — DROPI-CRON-META-2026-12-09.
 *
 * Ejecuta el refresh real con un feed temporal y un producto Woo de prueba que
 * NO implementa set_meta(), igual que WC_Product. Antes del fix, las rutas de
 * stock bajo y margen roto abortaban con Error al despublicar.
 *
 * @package LTMS\Tests\Unit
 * @group dropi
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class DropiSyncRefreshProductStub {

	public array $meta;
	public int $save_calls = 0;
	private string $status = 'publish';
	private int $stock;
	private string $regular_price = '100000';

	public function __construct( string $dropi_id, int $stock ) {
		$this->meta  = [ '_ltms_dropi_id' => $dropi_id ];
		$this->stock = $stock;
	}

	public function get_meta( string $key ) {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( string $key, $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function get_id(): int { return 123; }
	public function get_status(): string { return $this->status; }
	public function set_status( string $status ): void { $this->status = $status; }
	public function get_stock_quantity(): int { return $this->stock; }
	public function set_stock_quantity( int $stock ): void { $this->stock = $stock; }
	public function get_regular_price(): string { return $this->regular_price; }
	public function set_regular_price( string $price ): void { $this->regular_price = $price; }
	public function save(): void { $this->save_calls++; }
}

final class DropiSyncRefreshTest extends LTMS_Unit_Test_Case {

	private string $feed_path = '';

	protected function setUp(): void {
		parent::setUp();
		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/business/class-ltms-business-dropi-brand.php';
		require_once $root . '/includes/business/class-ltms-business-dropi-rules.php';
		require_once $root . '/includes/api/class-ltms-api-dropi.php';
		require_once $root . '/includes/business/class-ltms-business-dropi-sync.php';
		Functions\when( 'taxonomy_exists' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( 'applied' );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'error_log' )->justReturn( true );
	}

	protected function tearDown(): void {
		if ( '' !== $this->feed_path && file_exists( $this->feed_path ) ) {
			unlink( $this->feed_path );
		}
		$this->reset_config();
		parent::tearDown();
	}

	private function reset_config(): void {
		$ref = new \ReflectionClass( \LTMS_Core_Config::class );
		foreach ( [ 'cache' => [], 'settings' => [], 'settings_loaded' => false ] as $name => $value ) {
			$prop = $ref->getProperty( $name );
			$prop->setAccessible( true );
			$prop->setValue( null, $value );
		}
	}

	private function refresh( array $raw_product, DropiSyncRefreshProductStub $product, array $options = [] ): array {
		$this->feed_path = (string) tempnam( sys_get_temp_dir(), 'ltms-dropi-refresh-' );
		$feed = [
			'productos'   => [ $raw_product ],
			'proveedores' => [ [ 'id' => 'sup1', 'pedidos_mes' => 5000 ] ],
		];
		file_put_contents( $this->feed_path, json_encode( $feed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		$this->reset_config();
		$feed_path = $this->feed_path;
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = null ) => 'ltms_dropi_feed_url' === $key ? $feed_path : ( $options[ $key ] ?? $default ) );
		Functions\when( 'wc_get_products' )->justReturn( [ $product ] );

		return \LTMS_Business_Dropi_Sync::refresh_existing();
	}

	private function raw_product( array $overrides = [] ): array {
		return array_merge( [
			'id'                => 'dropi-refresh-1',
			'nombre'            => 'Producto de prueba',
			'stock'             => 100,
			'precio_proveedor'  => 10000,
			'precio_sugerido'   => 100000,
			'tier'              => 'A',
			'imagenes'          => [ 'https://example.test/product.jpg' ],
			'proveedor_id'      => 'sup1',
		], $overrides );
	}

	public function test_low_stock_is_unpublished_with_wc_crud_meta_api(): void {
		$product = new DropiSyncRefreshProductStub( 'dropi-refresh-1', 100 );
		$result  = $this->refresh( $this->raw_product( [ 'stock' => 0 ] ), $product );

		$this->assertSame( [], $result['errores'] );
		$this->assertSame( 1, $result['despublicados'] );
		$this->assertSame( 0, $result['margen_roto'] );
		$this->assertSame( 'draft', $product->get_status() );
		$this->assertSame( 'stock_bajo', $product->meta['_ltms_dropi_despublicado_motivo'] );
		$this->assertGreaterThan( 0, $product->save_calls );
	}

	public function test_broken_margin_is_unpublished_with_wc_crud_meta_api(): void {
		$product = new DropiSyncRefreshProductStub( 'dropi-refresh-1', 100 );
		$result  = $this->refresh( $this->raw_product( [
			'precio_proveedor' => 100000,
			'precio_sugerido'  => 100001,
		] ), $product, [ 'ltms_dropi_mode' => 'estricto' ] );

		$this->assertSame( [], $result['errores'] );
		$this->assertSame( 1, $result['despublicados'] );
		$this->assertSame( 1, $result['margen_roto'] );
		$this->assertSame( 'draft', $product->get_status() );
		$this->assertSame( 'margen_roto', $product->meta['_ltms_dropi_despublicado_motivo'] );
		$this->assertGreaterThan( 0, $product->save_calls );
	}

	public function test_refresh_has_no_calls_to_nonexistent_set_meta(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-dropi-sync.php' );
		$this->assertStringNotContainsString( '->set_meta(', $src );
		$this->assertStringContainsString( 'DROPI-CRON-META-2026-12-09', $src );
	}
}
