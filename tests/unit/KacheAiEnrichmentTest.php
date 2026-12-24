<?php
/**
 * KacheAiEnrichmentTest — regresión KACHE-AI-2026-12-07.
 * Offline: HTTP y WordPress se simulan; ejerce las clases reales.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class KacheAiEnrichmentTest extends LTMS_Unit_Test_Case {

	private array $options = [];
	private array $meta = [];
	private array $terms = [];
	private array $term_map = [];
	private array $http = [];
	private $product;

	protected function setUp(): void {
		parent::setUp();
		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/business/class-ltms-business-dropi-brand.php';
		require_once $root . '/includes/business/class-ltms-business-dropi-sync.php';
		require_once $root . '/includes/business/class-ltms-business-kache-ai.php';

		$this->options = [
			'ltms_openrouter_api_key' => 'sk-test-offline',
			'ltms_kache_ai_min_confidence' => 0.85,
			'ltms_kache_ai_allow_new_categories' => '1',
			'default_product_cat' => 15,
		];
		$this->meta = [];
		$this->http = [ 'post_count' => 0, 'get_count' => 0, 'set_terms_count' => 0 ];
		$this->terms = [ 123 => [ 70 ] ];
		$this->term_map = [
			'kache' => (object) [ 'term_id' => 70, 'slug' => 'kache', 'name' => 'KACHÉ' ],
			'hogar' => (object) [ 'term_id' => 51, 'slug' => 'hogar', 'name' => 'Hogar' ],
			'jardin-exterior' => (object) [ 'term_id' => 501, 'slug' => 'jardin-exterior', 'name' => 'Jardín y Exterior' ],
			'uncategorized-2' => (object) [ 'term_id' => 15, 'slug' => 'uncategorized-2', 'name' => 'Uncategorized' ],
		];
		$this->product = new class extends \WC_Product {
			public array $meta = [];
			public string $description = 'Descripción genérica anterior.';
			public int $save_count = 0;
			public function __construct() {
				$this->set_id( 123 );
				$this->set_name( 'FUENTE SOLAR JARDIN AUTOMATICA MMM' );
				$this->meta[ \LTMS_Business_Dropi_Sync::META_DROPI_ID ] = '2191818';
				$this->meta['_ltms_dropi_supplier_name'] = 'Proveedor Privado';
			}
			public function get_meta( string $key, bool $single = true ) { return $this->meta[ $key ] ?? ''; }
			public function get_description( $context = 'view' ): string { return $this->description; }
			public function set_description( string $description ): void { $this->description = $description; }
			public function get_image_id( $context = 'view' ): int { return 55; }
			public function save(): int { $this->save_count++; return $this->get_id(); }
		};

		Functions\when( 'get_option' )->alias( fn( string $key, $default = null ) => $this->options[ $key ] ?? $default );
		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key, bool $single = true ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias( function ( int $id, string $key, $value ): bool { $this->meta[ $id ][ $key ] = $value; return true; } );
		Functions\when( 'wc_get_product' )->alias( fn( $id ) => 123 === (int) $id ? $this->product : null );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $value ): bool => $value instanceof \WP_Error );
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://img.test/fuente.jpg' );
		Functions\when( 'wp_get_object_terms' )->alias( function ( int $id, string $taxonomy, array $args = [] ) {
			$objects = array_map( fn( int $term_id ) => $this->term_by_id( $term_id ), $this->terms[ $id ] ?? [] );
			return ( $args['fields'] ?? '' ) === 'ids' ? array_values( $this->terms[ $id ] ?? [] ) : $objects;
		} );
		Functions\when( 'get_term_by' )->alias( fn( string $field, string $slug, string $taxonomy ) => $this->term_map[ $slug ] ?? null );
		Functions\when( 'term_exists' )->alias( function ( string $name ) {
			foreach ( $this->term_map as $term ) {
				if ( $term->name === $name ) return [ 'term_id' => $term->term_id ];
			}
			return null;
		} );
		Functions\when( 'wp_insert_term' )->alias( function ( string $name, string $taxonomy, array $args = [] ) {
			$slug = $args['slug'] ?? strtolower( str_replace( ' ', '-', $name ) );
			$id = 1000 + count( $this->term_map );
			$this->term_map[ $slug ] = (object) [ 'term_id' => $id, 'slug' => $slug, 'name' => $name ];
			return [ 'term_id' => $id ];
		} );
		Functions\when( 'wp_set_object_terms' )->alias( function ( int $id, $term_ids, string $taxonomy, bool $append = false ) {
			$this->http['set_terms_count']++;
			$this->http['last_set_terms'] = [ $id, $term_ids, $taxonomy, $append ];
			$this->terms[ $id ] = $append ? array_values( array_unique( array_merge( $this->terms[ $id ] ?? [], array_map( 'intval', (array) $term_ids ) ) ) ) : array_map( 'intval', (array) $term_ids );
			return $term_ids;
		} );
		Functions\when( 'wp_remove_object_terms' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->alias( function (): array {
			$this->http['get_count']++;
			return [ 'response' => [ 'code' => 200 ], 'headers' => [ 'content-type' => 'image/jpeg' ], 'body' => 'image-bytes' ];
		} );
		Functions\when( 'wp_remote_post' )->alias( function ( string $url, array $args ): array {
			$this->http['post_count']++;
			$this->http['post'] = [ $url, $args ];
			return $this->http['response'];
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( array $response ): int => (int) ( $response['response']['code'] ?? 0 ) );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $response ): string => (string) ( $response['body'] ?? '' ) );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( array $response, string $header ): string => (string) ( $response['headers'][ $header ] ?? '' ) );
		$this->http['response'] = $this->api_response( $this->valid_proposal() );
	}

	private function term_by_id( int $id ): object {
		foreach ( $this->term_map as $term ) {
			if ( (int) $term->term_id === $id ) return $term;
		}
		return (object) [ 'term_id' => $id, 'slug' => 'custom-' . $id, 'name' => 'Custom ' . $id ];
	}

	private function valid_proposal(): array {
		return [
			'title' => 'Fuente solar para jardín automática',
			'description' => 'Fuente decorativa para crear un ambiente agradable en el jardín. Su presentación permite integrarla en espacios exteriores y disfrutar del movimiento del agua. La imagen muestra una estructura compacta y acabados visibles que ayudan a combinarla con otros elementos del exterior.',
			'features' => [ 'Funciona con energía solar', 'Diseño para uso en exteriores' ],
			'category_slug' => 'jardin-exterior',
			'confidence' => 0.93,
			'reason' => 'La foto muestra una fuente solar de jardín.',
		];
	}

	private function api_response( array $proposal ): array {
		return [
			'response' => [ 'code' => 200 ],
			'headers' => [ 'content-type' => 'application/json' ],
			'body' => json_encode( [ 'choices' => [ [ 'message' => [ 'content' => json_encode( $proposal, JSON_UNESCAPED_UNICODE ) ] ] ] ] ),
		];
	}

	public function test_taxonomy_is_closed_unique_and_covers_new_kache_roots(): void {
		$taxonomy = \LTMS_Business_Kache_AI::taxonomy();
		$this->assertSame( count( $taxonomy ), count( array_unique( array_keys( $taxonomy ) ) ) );
		foreach ( [ 'hogar-organizacion', 'tecnologia-electronica', 'automotriz', 'herramientas-ferreteria', 'jardin-exterior' ] as $slug ) {
			$this->assertArrayHasKey( $slug, $taxonomy );
			$this->assertTrue( $taxonomy[ $slug ]['create'] );
		}
		$this->assertArrayNotHasKey( 'automotriz-herramientas', $taxonomy, 'KACHE-CAT-SPLIT: automóvil y reparación doméstica no pueden compartir rama.' );
		$this->assertStringContainsString( 'plomería', $taxonomy['herramientas-ferreteria']['note'] );
		$this->assertStringContainsString( 'NO usar para plomería', $taxonomy['automotriz']['note'] );
	}

	public function test_validate_response_accepts_real_json_shape(): void {
		$proposal = $this->valid_proposal();
		$proposal['title'] = 'fuente solar para jardín automática';
		$result = \LTMS_Business_Kache_AI::validate_ai_response( json_encode( $proposal, JSON_UNESCAPED_UNICODE ), $this->product );
		$this->assertIsArray( $result );
		$this->assertSame( 'Fuente solar para jardín automática', $result['title'], 'KACHE-AI-TITLE-CASE: normaliza la inicial sin cambiar el resto.' );
		$this->assertSame( 'jardin-exterior', $result['category_slug'] );
		$this->assertSame( 0.93, $result['confidence'] );
		$this->assertCount( 2, $result['features'] );
	}

	public function test_validate_response_rejects_unknown_category(): void {
		$proposal = $this->valid_proposal();
		$proposal['category_slug'] = 'categoria-inventada';
		$result = \LTMS_Business_Kache_AI::validate_ai_response( $proposal, $this->product );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'kache_ai_category', $result->get_error_code() );
	}

	public function test_validate_response_rejects_uppercase_title_and_supplier(): void {
		$proposal = $this->valid_proposal();
		$proposal['title'] = 'FUENTE SOLAR PARA JARDÍN AUTOMÁTICA';
		$this->assertInstanceOf( \WP_Error::class, \LTMS_Business_Kache_AI::validate_ai_response( $proposal, $this->product ) );
		$proposal = $this->valid_proposal();
		$proposal['description'] .= ' Producto de Proveedor Privado.';
		$this->assertSame( 'kache_ai_content', \LTMS_Business_Kache_AI::validate_ai_response( $proposal, $this->product )->get_error_code() );
	}

	public function test_description_html_escapes_generated_text_and_adds_server_footer(): void {
		$proposal = $this->valid_proposal();
		$proposal['description'] = 'Texto <script>alert(1)</script> seguro.';
		$html = \LTMS_Business_Kache_AI::build_description_html( $proposal );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringContainsString( 'Envíos y entregas', $html );
		$this->assertStringContainsString( '<h3>Envíos y entregas</h3>', $html, 'UIQA-FIX-002: las secciones de la ficha deben ser H3, no H4.' );
		$this->assertStringContainsString( '<h3>Garantía y soporte</h3>', $html, 'UIQA-FIX-002: las secciones de la ficha deben ser H3, no H4.' );
		$this->assertStringNotContainsString( '<h4>', $html, 'UIQA-FIX-002: la ficha no debe emitir H4 bajo el H2 de descripción.' );
		$this->assertStringNotContainsString( 'Proveedor Privado', $html );
	}

	public function test_preview_then_apply_reuses_proposal_without_second_api_call(): void {
		$original_name = $this->product->get_name();
		$preview = \LTMS_Business_Kache_AI::enrich_product( 123, false );
		$this->assertSame( 'preview', $preview['status'] );
		$this->assertSame( $original_name, $this->product->get_name() );
		$this->assertSame( 1, $this->http['post_count'] );
		[, $request] = $this->http['post'];
		$payload = json_decode( $request['body'], true );
		$this->assertSame( \LTMS_Business_Kache_AI::MODEL, $payload['model'] );
		$this->assertFalse( $payload['stream'] );
		$this->assertSame( 'Bearer sk-test-offline', $request['headers']['Authorization'] );

		$applied = \LTMS_Business_Kache_AI::enrich_product( 123, true );
		$this->assertSame( 'applied', $applied['status'] );
		$this->assertSame( 1, $this->http['post_count'], 'Aplicar preview no debe repetir la llamada IA.' );
		$this->assertSame( 'Fuente solar para jardín automática', $this->product->get_name() );
		$this->assertStringContainsString( 'Envíos y entregas', $this->product->get_description() );
		$this->assertSame( [ 123, [ 501 ], 'product_cat', false ], $this->http['last_set_terms'] );
	}

	public function test_apply_existing_preview_normalizes_lowercase_initial_without_api(): void {
		$proposal = $this->valid_proposal();
		$proposal['title'] = 'reloj inteligente d13 con correas adicionales';
		$this->meta[123]['_ltms_kache_ai_status'] = 'preview';
		$this->meta[123]['_ltms_kache_ai_result'] = $proposal;
		$result = \LTMS_Business_Kache_AI::approve_product( 123 );
		$this->assertSame( 'applied', $result['status'] );
		$this->assertSame( 'Reloj inteligente d13 con correas adicionales', $this->product->get_name() );
		$this->assertSame( 0, $this->http['post_count'] );
	}

	public function test_low_confidence_stays_in_review_without_applying(): void {
		$proposal = $this->valid_proposal();
		$proposal['confidence'] = 0.40;
		$this->http['response'] = $this->api_response( $proposal );
		$original_name = $this->product->get_name();
		$result = \LTMS_Business_Kache_AI::enrich_product( 123, true );
		$this->assertSame( 'review', $result['status'] );
		$this->assertSame( $original_name, $this->product->get_name() );
		$this->assertSame( 0, $this->http['set_terms_count'] );
	}

	public function test_missing_api_key_blocks_before_any_http_call(): void {
		$this->options['ltms_openrouter_api_key'] = '';
		\LTMS_Core_Config::flush_cache();
		$result = \LTMS_Business_Kache_AI::enrich_product( 123, true );
		$this->assertSame( 'missing_api_key', $result['status'] );
		$this->assertSame( 0, $this->http['post_count'] );
		$this->assertSame( 0, $this->http['get_count'] );
	}

	public function test_manual_edit_locks_product_and_avoids_http(): void {
		$this->meta[123]['_ltms_kache_ai_applied'] = [ 'title' => 'Título editado por otra persona', 'description_html' => 'Otra descripción', 'category_id' => 501 ];
		$result = \LTMS_Business_Kache_AI::enrich_product( 123, true );
		$this->assertSame( 'locked', $result['status'] );
		$this->assertSame( 0, $this->http['post_count'] );
	}

	public function test_existing_specific_category_blocks_first_ai_run(): void {
		$this->terms[123] = [ 501 ];
		$result = \LTMS_Business_Kache_AI::enrich_product( 123, true );
		$this->assertSame( 'locked', $result['status'] );
		$this->assertSame( 0, $this->http['post_count'] );
	}

	public function test_human_can_approve_review_without_second_api_call(): void {
		$proposal = $this->valid_proposal();
		$proposal['confidence'] = 0.40;
		$this->http['response'] = $this->api_response( $proposal );
		$this->assertSame( 'review', \LTMS_Business_Kache_AI::enrich_product( 123, false )['status'] );
		$this->assertSame( 1, $this->http['post_count'] );
		$result = \LTMS_Business_Kache_AI::approve_product( 123 );
		$this->assertSame( 'applied', $result['status'] );
		$this->assertSame( 1, $this->http['post_count'] );
		$this->assertSame( 'Fuente solar para jardín automática', $this->product->get_name() );
	}

	public function test_dropi_sync_does_not_reinsert_kache_with_specific_category(): void {
		$this->terms[123] = [ 501 ];
		\LTMS_Business_Dropi_Sync::assign_categories( 123, [] );
		$this->assertSame( 0, $this->http['set_terms_count'] );
	}

	public function test_dropi_sync_respects_applied_ai_status(): void {
		$this->meta[123]['_ltms_kache_ai_status'] = 'applied';
		\LTMS_Business_Dropi_Sync::assign_categories( 123, [] );
		$this->assertSame( 0, $this->http['set_terms_count'] );
	}

	public function test_dropi_sync_uses_raw_categories_without_brand_fallback(): void {
		\LTMS_Business_Dropi_Sync::assign_categories( 123, [ 'Hogar' ] );
		$this->assertSame( [ 123, [ 51 ], 'product_cat', true ], $this->http['last_set_terms'] );
	}

	public function test_kernel_settings_and_unschedule_are_wired(): void {
		$root = dirname( __DIR__, 2 );
		$kernel = file_get_contents( $root . '/includes/core/class-ltms-kernel.php' );
		$settings = file_get_contents( $root . '/includes/admin/class-ltms-admin-settings.php' );
		$deactivator = file_get_contents( $root . '/includes/core/services/class-ltms-deactivator.php' );
		$this->assertStringContainsString( 'LTMS_Business_Kache_AI::init()', $kernel );
		$this->assertStringContainsString( "'ltms_openrouter_api_key'", $settings );
		$this->assertStringContainsString( "'ltms_kache_ai_enrich'", $deactivator );
	}
}
