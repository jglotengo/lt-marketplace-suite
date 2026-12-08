<?php
/**
 * DropiCatalogPresentationTest — regresión KACHE-CATALOG-2026-12-07.
 *
 * Verifica con la clase real que todo producto Dropi recibe una categoría
 * útil aun cuando el feed no trae categorías, y que las superficies públicas
 * consumen el meta `_ltms_dropi_id` para tienda, cards y home.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class DropiCatalogPresentationTest extends LTMS_Unit_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/business/class-ltms-business-dropi-brand.php';
		require_once $root . '/includes/business/class-ltms-business-dropi-sync.php';
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_get_object_terms' )->justReturn( [] );
	}

	private function source( string $relative ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative );
	}

	public function test_assign_categories_adds_kache_fallback_and_removes_uncategorized(): void {
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'term_exists' )->alias( static fn( string $name ) => 'KACHÉ' === $name ? [ 'term_id' => 70 ] : null );
		Functions\when( 'get_option' )->alias( static fn( string $key, $default = null ) => 'default_product_cat' === $key ? 15 : $default );
		Functions\expect( 'wp_set_object_terms' )->once()->with( 123, [ 70 ], 'product_cat', true );
		Functions\expect( 'wp_remove_object_terms' )->once()->with( 123, 15, 'product_cat' );

		\LTMS_Business_Dropi_Sync::assign_categories( 123, [] );
	}

	public function test_assign_categories_uses_feed_categories_without_brand_fallback(): void {
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'term_exists' )->alias( static fn( string $name ) => [ 'term_id' => 'KACHÉ' === $name ? 70 : 51 ] );
		Functions\expect( 'wp_set_object_terms' )->once()->with( 123, [ 51 ], 'product_cat', true );
		Functions\expect( 'wp_remove_object_terms' )->never();

		\LTMS_Business_Dropi_Sync::assign_categories( 123, [ 'Hogar' ] );
	}

	public function test_assign_categories_creates_missing_feed_term(): void {
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'term_exists' )->alias( static fn( string $name ) => 'KACHÉ' === $name ? [ 'term_id' => 70 ] : null );
		Functions\expect( 'wp_insert_term' )->once()->with( 'Hogar', 'product_cat' )->andReturn( [ 'term_id' => 51 ] );
		Functions\expect( 'wp_set_object_terms' )->once()->with( 123, [ 51 ], 'product_cat', true );

		\LTMS_Business_Dropi_Sync::assign_categories( 123, [ 'Hogar' ] );
	}

	public function test_assign_categories_is_safe_without_product_cat_taxonomy(): void {
		Functions\when( 'taxonomy_exists' )->justReturn( false );
		Functions\expect( 'wp_set_object_terms' )->never();

		\LTMS_Business_Dropi_Sync::assign_categories( 123, [] );
		$this->assertTrue( true );
	}

	public function test_sync_repairs_categories_on_create_existing_and_refresh_paths(): void {
		$src = $this->source( 'includes/business/class-ltms-business-dropi-sync.php' );

		$this->assertSame( 3, substr_count( $src, 'self::assign_categories(' ), 'La asignación debe ejecutarse al crear, reactivar y refrescar.' );
		$this->assertStringContainsString( 'KACHE-CATALOG-2026-12-07 FIX', $src );
		$this->assertMatchesRegularExpression( '/if \( null !== \$existente \) \{.*?self::assign_categories\(.*?return null;/s', $src, 'El early-return idempotente debe reparar categorías.' );
	}

	public function test_single_product_and_cards_expose_kache_store_without_fake_vendor(): void {
		$single = $this->source( 'includes/frontend/templates/single-product.php' );
		$card   = $this->source( 'includes/frontend/templates/wc-parts/content-product.php' );

		foreach ( [ $single, $card ] as $src ) {
			$this->assertStringContainsString( "'_ltms_dropi_id'", $src );
			$this->assertStringContainsString( "'ltms_kache'", $src );
			$this->assertStringContainsString( 'LTMS_Business_Dropi_Brand::config()', $src );
		}
		$this->assertStringContainsString( 'if ( $vendor_id > 0 || $is_kache_product )', $single, 'La mini-card KACHÉ no debe depender de post_author.' );
		$this->assertStringContainsString( 'Ver tienda', $single );
		$this->assertStringNotContainsString( "'post_author' =>", $this->source( 'includes/business/class-ltms-business-dropi-sync.php' ), 'No se debe asignar un vendor financiero ficticio.' );
	}

	public function test_home_and_shop_query_kache_products_by_dropi_meta(): void {
		$home    = $this->source( 'includes/frontend/templates/home.php' );
		$native  = $this->source( 'includes/frontend/class-ltms-native-templates.php' );
		$archive = $this->source( 'includes/frontend/templates/archive-product.php' );

		$this->assertStringContainsString( '$pv_kache_query = new WP_Query(', $home );
		$this->assertStringContainsString( "array_unshift( \$pv_cat_carousels", $home, 'La vitrina KACHÉ debe existir aunque su categoría no esté en el top 8.' );
		$this->assertStringContainsString( "'key'     => '_ltms_dropi_id'", $home );
		$this->assertStringContainsString( "add_query_arg( 'ltms_kache', '1', \$pv_shop_url )", $home );
		$this->assertStringContainsString( "is_shop() && ! empty( \$_GET['ltms_kache'] )", $native );
		$this->assertStringContainsString( "[ 'key' => '_ltms_dropi_id', 'compare' => 'EXISTS' ]", $native );
		$this->assertStringContainsString( "'ltms_kache'", $archive, 'El archivo debe conservar el filtro KACHÉ en sus enlaces/formularios.' );
		$this->assertStringContainsString( '$pv_is_kache', $archive );
	}
}
