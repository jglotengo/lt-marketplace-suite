<?php
/**
 * VendorStorefrontCategoryScopeTest — VENDOR-CAT-SCOPE-2026-12-08.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

final class VendorStorefrontCategoryScopeTest extends LTMS_Unit_Test_Case {

	public array $rows = [];
	public string $last_query = '';

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/includes/frontend/class-ltms-vendor-storefront.php';
		$this->rows = [];
		$this->last_query = '';
		$GLOBALS['wpdb'] = new class($this) {
			private $test;
			public string $terms = 'bkr_terms';
			public string $term_taxonomy = 'bkr_term_taxonomy';
			public string $term_relationships = 'bkr_term_relationships';
			public string $posts = 'bkr_posts';
			public function __construct( $test ) { $this->test = $test; }
			public function prepare( string $query, ...$args ): string { return $query; }
			public function get_results( $query ): array {
				$this->test->last_query = $query;
				return $this->test->rows;
			}
		};
	}

	private function invoke( int $vendor_id = 168 ): array {
		$method = new \ReflectionMethod( 'LTMS_Vendor_Storefront', 'get_vendor_categories' );
		$method->setAccessible( true );
		return $method->invoke( null, $vendor_id );
	}

	private function row( int $id, string $name, string $slug, int $count ): object {
		return (object) [ 'term_id' => $id, 'name' => $name, 'slug' => $slug, 'product_count' => $count ];
	}

	public function test_excludes_no_aplica_and_aggregates_only_assigned_canonical(): void {
		$this->rows = [
			$this->row( 8412, 'JUEGO DE MESA', 'juego-de-mesa-2', 2 ),
			$this->row( 8401, 'Juegos de Mesa', 'juego-de-mesa', 3 ),
			$this->row( 8413, 'NO APLICA', 'no-aplica-juego-de-mesa-2', 4 ),
			$this->row( 8411, 'NO APLICA', 'no-aplica', 6 ),
			$this->row( 8414, 'ANIMALES DE GRANJA', 'animales-de-granja', 1 ),
		];
		$result = $this->invoke();
		$this->assertCount( 2, $result );
		$this->assertSame( 'juego-de-mesa', $result[0]->slug, 'El canónico debe ser un término realmente asignado al vendor.' );
		$this->assertSame( 5, $result[0]->count );
		$this->assertSame( 'animales-de-granja', $result[1]->slug );
		foreach ( $result as $term ) {
			$this->assertStringNotContainsString( 'no-aplica', $term->slug );
		}
	}

	public function test_canonical_uses_product_count_not_lowest_term_id(): void {
		$this->rows = [
			$this->row( 99, 'JUEGO DE MESA', 'juego-de-mesa', 1 ),
			$this->row( 200, 'JUEGO DE MESA', 'juego-de-mesa-real', 7 ),
		];
		$result = $this->invoke();
		$this->assertCount( 1, $result );
		$this->assertSame( 200, $result[0]->term_id );
		$this->assertSame( 'juego-de-mesa-real', $result[0]->slug );
		$this->assertSame( 8, $result[0]->count );
	}

	public function test_query_is_scoped_to_published_products_of_vendor(): void {
		$this->rows = [ $this->row( 1, 'JUEGO DE MESA', 'juego-de-mesa', 1 ) ];
		$this->invoke( 168 );
		$this->assertStringContainsString( "p.post_status = 'publish'", $this->last_query );
		$this->assertStringContainsString( 'p.post_author = %d', $this->last_query );
		$this->assertStringContainsString( 'GROUP BY t.term_id', $this->last_query );
		$this->assertStringNotContainsString( 'MIN(t.slug)', $this->last_query, 'No se debe elegir un slug arbitrario que pueda estar muerto.' );
	}

	public function test_no_results_or_only_no_aplica_returns_empty(): void {
		$this->assertSame( [], $this->invoke() );
		$this->rows = [ $this->row( 1, 'NO APLICA', 'no-aplica', 5 ) ];
		$this->assertSame( [], $this->invoke() );
	}
}
