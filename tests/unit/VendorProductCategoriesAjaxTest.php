<?php
/**
 * VendorProductCategoriesAjaxTest — KACHE-VENDOR-CAT-LIVE.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class VendorProductCategoriesAjaxTest extends LTMS_Unit_Test_Case {

	private ?array $json_success = null;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/frontend/class-ltms-products-ajax.php';
		$this->json_success = null;
		$GLOBALS['__ltms_current_uid'] = 168;
		$GLOBALS['wpdb'] = new class {
			public string $terms = 'bkr_terms';
			public string $term_taxonomy = 'bkr_term_taxonomy';
			public function get_results( $query ) {
				return [
					(object) [ 'term_id' => 70, 'name' => 'KACHÉ', 'slug' => 'kache', 'count' => 5 ],
					(object) [ 'term_id' => 8416, 'name' => 'Jardín y Exterior', 'slug' => 'jardin-exterior', 'count' => 2 ],
					(object) [ 'term_id' => 8417, 'name' => 'Tecnología y Electrónica', 'slug' => 'tecnologia-electronica', 'count' => 3 ],
				];
			}
		};
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_userdata' )->alias( static fn( $id ) => (object) [ 'roles' => [ 'ltms_vendor' ] ] );
		Functions\when( 'wp_send_json_success' )->alias( function ( $data ): void {
			$this->json_success = $data;
		} );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__ltms_current_uid'] );
		parent::tearDown();
	}

	public function test_endpoint_returns_live_normalized_categories(): void {
		( new \LTMS_Products_Ajax() )->get_product_categories();

		$this->assertIsArray( $this->json_success );
		$this->assertArrayHasKey( 'categories', $this->json_success );
		$categories = $this->json_success['categories'];
		$this->assertCount( 3, $categories );
		$by_slug = [];
		foreach ( $categories as $category ) {
			$by_slug[ $category['slug'] ] = $category;
		}
		$this->assertSame( 8416, $by_slug['jardin-exterior']['term_id'] );
		$this->assertSame( 'JARDÍN Y EXTERIOR', $by_slug['jardin-exterior']['name'] );
		$this->assertSame( 2, $by_slug['jardin-exterior']['count'] );
		$this->assertSame( 'TECNOLOGÍA Y ELECTRÓNICA', $by_slug['tecnologia-electronica']['name'] );
	}

	public function test_endpoint_is_registered_with_vendor_permissions(): void {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/includes/frontend/class-ltms-products-ajax.php' );
		$this->assertStringContainsString( "wp_ajax_ltms_get_product_categories", $src );
		$this->assertStringContainsString( '$this->check_nonce();', $src );
		$this->assertStringContainsString( 'get_normalized_product_categories( false )', $src );
	}

	public function test_js_refreshes_both_selects_and_preserves_selection(): void {
		$js = file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/ltms-products.js' );
		$this->assertStringContainsString( "action: 'ltms_get_product_categories'", $js );
		$this->assertStringContainsString( "['#ltms-np-category', '#ltms-ep-category']", $js );
		$this->assertStringContainsString( 'var selected = $select.val();', $js );
		$this->assertStringContainsString( '$select.val(selected);', $js );
		$this->assertStringContainsString( 'data-view="products"', $js );
		$this->assertStringContainsString( 'categoriesRequest.always', $js, 'Editar debe esperar el refresco antes de asignar category_id.' );
	}

	public function test_minified_js_contains_live_refresh(): void {
		$min = file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/ltms-products.min.js' );
		$this->assertStringContainsString( 'ltms_get_product_categories', $min );
		$this->assertStringContainsString( '.always(', $min, 'El minificado debe conservar la sincronización de Editar.' );
	}
}
