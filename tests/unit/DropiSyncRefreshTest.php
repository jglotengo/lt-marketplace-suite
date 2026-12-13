<?php
/**
 * DropiSyncRefreshTest â€” DROPI-CRON-META-2026-12-09.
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

	public function test_empty_feed_is_rejected_without_incrementing_absences(): void {
		$this->feed_path = (string) tempnam( sys_get_temp_dir(), 'ltms-dropi-empty-' );
		file_put_contents( $this->feed_path, '{"productos":[],"proveedores":[]}' );
		$product = new DropiSyncRefreshProductStub( 'dropi-refresh-1', 100 );
		$feed_path = $this->feed_path;
		$this->reset_config();
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = null ) => 'ltms_dropi_feed_url' === $key ? $feed_path : $default );
		Functions\when( 'wc_get_products' )->justReturn( [ $product ] );

		$result = \LTMS_Business_Dropi_Sync::refresh_existing();

		$this->assertNotSame( [], $result['errores'], 'Un feed vacÃ­o debe abortar, no tratarse como catÃ¡logo eliminado.' );
		$this->assertSame( 0, $result['despublicados'] );
		$this->assertSame( 0, $product->save_calls, 'El producto no debe tocarse con una fuente vacÃ­a.' );
		$this->assertArrayNotHasKey( '_ltms_dropi_ausencias', $product->meta );
	}

	public function test_ranking_only_feed_is_rejected_without_counting_absences(): void {
		$this->feed_path = (string) tempnam( sys_get_temp_dir(), 'ltms-dropi-rank-' );
		file_put_contents( $this->feed_path, '{"productos":[],"ranking_total":[{"id":"dropi-ranking"}]}' );
		$product = new DropiSyncRefreshProductStub( 'dropi-refresh-1', 100 );
		$feed_path = $this->feed_path;
		$this->reset_config();
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = null ) => 'ltms_dropi_feed_url' === $key ? $feed_path : $default );
		Functions\when( 'wc_get_products' )->justReturn( [ $product ] );

		$result = \LTMS_Business_Dropi_Sync::refresh_existing();

		$this->assertNotSame( [], $result['errores'] );
		$this->assertSame( 0, $result['despublicados'] );
		$this->assertSame( 0, $product->save_calls );
		$this->assertArrayNotHasKey( '_ltms_dropi_ausencias', $product->meta );
	}

	public function test_failed_provider_is_isolated_and_healthy_provider_refreshes(): void {
		$healthy = new DropiSyncRefreshProductStub( 'dropi-refresh-1', 100 );
		$healthy->meta['_ltms_dropi_supplier_id'] = '1';
		$failed = new DropiSyncRefreshProductStub( 'dropi-refresh-failed', 100 );
		$failed->meta['_ltms_dropi_supplier_id'] = '2';
		$this->reset_config();
		\LTMS_Core_Config::set( 'ltms_dropi_feed_url', '' );
		\LTMS_Core_Config::set( 'ltms_dropi_suppliers', '1,2' );
		\LTMS_Core_Config::set( 'ltms_dropi_bff_token', 'token' );
		\LTMS_Core_Config::set( 'ltms_api_max_retries', 1 );
		\LTMS_Core_Config::set( 'ltms_api_retry_delay_seconds', 0 );
		Functions\when( 'wc_get_products' )->justReturn( [ $healthy, $failed ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static fn( $raw ): int => $raw instanceof \WP_Error ? 500 : 200
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static fn( $raw ): string => $raw instanceof \WP_Error ? '' : $raw['body']
		);
		$http_calls = [];
		Functions\when( 'wp_remote_request' )->alias(
			static function ( string $url, array $args = [] ) use ( &$http_calls ) {
				$http_calls[] = $url . '|' . (string) ( $args['body'] ?? '' );
				$supplier_id = '';
				if ( str_contains( $url, '/metrics' ) && preg_match( '#supplier/([^/]+)/metrics#', $url, $matches ) ) {
					$supplier_id = $matches[1];
				} elseif ( ! empty( $args['body'] ) ) {
					$payload = json_decode( (string) $args['body'], true );
					$supplier_id = (string) ( $payload['supplierId'] ?? '' );
				}
				if ( '2' === $supplier_id ) {
					return new \WP_Error( 'timeout', 'Provider unavailable' );
				}
				$body = str_contains( $url, '/metrics' )
					? [ 'success' => true, 'data' => [ 'total_monthly_orders' => 5000 ] ]
					: [ 'success' => true, 'data' => [ 'items' => [ [
						'id' => 'dropi-refresh-1', 'nombre' => 'Producto sano', 'stock' => 90,
						'precio_proveedor' => 40000, 'precio_sugerido' => 100000, 'tier' => 'A',
						'imagenes' => [ 'https://example.test/product.jpg' ], 'proveedor_id' => '1',
					] ] ] ];
				return [ 'body' => wp_json_encode( $body ) ];
			}
		);
		Functions\when( 'is_wp_error' )->alias( static fn( $value ): bool => $value instanceof \WP_Error );

		$result = \LTMS_Business_Dropi_Sync::refresh_existing();

		$this->assertNotSame( [], $result['errores'], 'El fallo del proveedor 2 debe quedar registrado.' );
		$this->assertNotEmpty(
			array_filter( $http_calls, static fn( string $call ): bool => str_contains( $call, '"supplierId":2' ) ),
			'La prueba debe intentar realmente el proveedor caído.'
		);
		$this->assertContains( '2', $result['failed_suppliers'] );
		$this->assertGreaterThan( 0, $healthy->save_calls, 'El proveedor sano debe poder refrescar.' );
		$this->assertSame( 90, $healthy->get_stock_quantity(), 'Debe actualizar el stock del proveedor sano.' );
		$this->assertArrayNotHasKey( '_ltms_dropi_ausencias', $failed->meta, 'El proveedor caÃ­do no cuenta ausencias.' );
		$this->assertSame( 0, $failed->save_calls, 'El producto del proveedor caÃ­do no debe tocarse.' );
	}

	public function test_bff_refresh_paginates_beyond_first_page(): void {
		$product = new DropiSyncRefreshProductStub( 'dropi-page2', 110 );
		$product->meta['_ltms_dropi_supplier_id'] = '1';
		$this->reset_config();
		\LTMS_Core_Config::set( 'ltms_dropi_feed_url', '' );
		\LTMS_Core_Config::set( 'ltms_dropi_suppliers', '1' );
		\LTMS_Core_Config::set( 'ltms_dropi_bff_token', 'token' );
		\LTMS_Core_Config::set( 'ltms_api_max_retries', 1 );
		\LTMS_Core_Config::set( 'ltms_api_retry_delay_seconds', 0 );
		Functions\when( 'wc_get_products' )->justReturn( [ $product ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $raw ): string => $raw['body'] );
		Functions\when( 'wp_remote_request' )->alias(
			static function ( string $url, array $args = [] ): array {
				$payload = json_decode( (string) ( $args['body'] ?? '' ), true );
				$page = (int) ( $payload['page'] ?? 1 );
				$items = $page === 1
					? array_map(
						static fn( int $i ): array => [
							'id' => "page1-$i", 'nombre' => "Producto p1-$i", 'stock' => 10,
							'precio_proveedor' => 1000, 'precio_sugerido' => 2000, 'tier' => 'A',
							'imagenes' => [ 'https://example.test/p1.jpg' ], 'proveedor_id' => '1',
						],
						range( 1, 100 )
					)
					: [ [
						'id' => 'dropi-page2', 'nombre' => 'Producto pagina 2', 'stock' => 100,
						'precio_proveedor' => 40000, 'precio_sugerido' => 100000, 'tier' => 'A',
						'imagenes' => [ 'https://example.test/p2.jpg' ], 'proveedor_id' => '1',
					] ];
				return [ 'body' => wp_json_encode( [ 'success' => true, 'data' => [ 'items' => $items ] ] ) ];
			}
		);

		$result = \LTMS_Business_Dropi_Sync::refresh_existing();

		$this->assertSame( [], $result['errores'] );
		$this->assertSame( 1, $result['actualizados'] );
		$this->assertSame( 0, $result['despublicados'] );
		$this->assertSame( 100, $product->get_stock_quantity(), 'El producto de la página 2 no debe tratarse como ausente.' );
		$this->assertGreaterThan( 0, $product->save_calls );
	}

	public function test_provider_errors_abort_refresh_without_unpublishing_catalog(): void {
		$product = new DropiSyncRefreshProductStub( 'dropi-refresh-1', 100 );
		$this->reset_config();
		\LTMS_Core_Config::set( 'ltms_dropi_feed_url', '' );
		\LTMS_Core_Config::set( 'ltms_dropi_suppliers', 'sup1' );
		\LTMS_Core_Config::set( 'ltms_dropi_bff_token', 'token' );
		\LTMS_Core_Config::set( 'ltms_api_max_retries', 1 );
		\LTMS_Core_Config::set( 'ltms_api_retry_delay_seconds', 0 );
		Functions\when( 'wc_get_products' )->justReturn( [ $product ] );
		Functions\when( 'wp_remote_request' )->justReturn( new \WP_Error( 'timeout', 'Provider unavailable' ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $value ): bool => $value instanceof \WP_Error );

		$result = \LTMS_Business_Dropi_Sync::refresh_existing();

		$this->assertNotSame( [], $result['errores'] );
		$this->assertSame( 0, $result['despublicados'] );
		$this->assertSame( 0, $product->save_calls, 'Una fuente con errores no puede contar como ausencia del producto.' );
		$this->assertArrayNotHasKey( '_ltms_dropi_ausencias', $product->meta );
	}
}
