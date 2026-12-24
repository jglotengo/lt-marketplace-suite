<?php
/**
 * PublicUxPolishTest — PUBLIC-UX-POLISH-2026-12-09.
 *
 * Regresiones del primer pase UX público: categorías técnicas fuera de la
 * navegación, contenedor responsive del shop, storefront resiliente a banners
 * rotos y wizard de registro alineado a la cascada/marca real.
 *
 * @package LTMS\Tests\Unit
 * @group public-ux
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

final class PublicUxPolishTest extends LTMS_Unit_Test_Case {

	private function path( string $relative ): string {
		return dirname( __DIR__, 2 ) . '/' . $relative;
	}

	private function src( string $relative ): string {
		return (string) file_get_contents( $this->path( $relative ) );
	}

	public function test_public_category_guard_rejects_technical_terms_and_suffixes(): void {
		$this->require_class( 'LTMS_Utils' );
		$cases = [
			[ 'no-aplica', 'NO APLICA' ],
			[ 'no-aplica-2', 'NO APLICA' ],
			[ 'cualquier-slug-canonico', 'No aplica' ],
			[ 'uncategorized', 'Uncategorized' ],
			[ 'uncategorized-15', 'UNCATEGORIZED' ],
			[ 'sin-categoria', 'Sin categoría' ],
			[ 'sin-categoria-3', 'SIN CATEGORIA' ],
		];

		foreach ( $cases as [ $slug, $name ] ) {
			$category = (object) [ 'slug' => $slug, 'name' => $name ];
			$this->assertFalse(
				\LTMS_Utils::is_public_product_category( $category ),
				"La categoría técnica {$name} ({$slug}) no debe aparecer en la navegación pública."
			);
		}
	}

	public function test_public_category_guard_preserves_real_catalog_terms(): void {
		$this->require_class( 'LTMS_Utils' );
		$cases = [
			[ 'belleza-y-salud-342', 'BELLEZA Y SALUD' ],
			[ 'juego-de-mesa', 'JUEGO DE MESA' ],
			[ 'didactico', 'DIDACTICO' ],
			[ 'aplicaciones', 'Aplicaciones' ],
		];

		foreach ( $cases as [ $slug, $name ] ) {
			$category = (object) [ 'slug' => $slug, 'name' => $name ];
			$this->assertTrue(
				\LTMS_Utils::is_public_product_category( $category ),
				"La categoría real {$name} debe seguir siendo navegable."
			);
		}
		$this->assertFalse( \LTMS_Utils::is_public_product_category( (object) [] ) );
	}

	public function test_all_public_category_consumers_use_the_shared_guard(): void {
		$guard = "[ LTMS_Utils::class, 'is_public_product_category' ]";
		foreach ( [
			'includes/frontend/templates/home.php',
			'includes/frontend/class-ltms-global-catbar.php',
			'includes/frontend/class-ltms-pv-header.php',
			'includes/frontend/templates/archive-product.php',
		] as $file ) {
			$this->assertStringContainsString( $guard, $this->src( $file ), "{$file} debe consumir el guard público compartido." );
		}
	}

	public function test_shop_has_centered_layout_responsive_density_and_touch_targets(): void {
		$layout = $this->src( 'assets/css/ltms-plaza-viva.css' );
		$cards  = $this->src( 'assets/css/ltms-homepage-fixes.css' );

		$this->assertMatchesRegularExpression(
			'/\.pv-scope\.pv-shop\{width:calc\(100% - 44px\);max-width:1600px;margin:0 auto;/',
			$layout,
			'El shop debe tener márgenes laterales y ancho máximo, no quedar pegado al viewport.'
		);
		$this->assertStringContainsString( 'grid-template-columns:260px minmax(0,1fr)', $layout );
		$this->assertMatchesRegularExpression(
			'/@media \(max-width: 900px\)\s*\{\s*\.pv-scope\.pv-shop ul\.products\s*\{\s*grid-template-columns: repeat\(2, 1fr\) !important;/',
			$cards,
			'Con sidebar en tablets pequeñas el grid debe bajar a dos columnas.'
		);
		$this->assertStringContainsString( 'min-height: 44px !important;', $cards, 'Los CTA de cards deben alcanzar 44px.' );
		$this->assertStringContainsString( 'max-width:1600px', $this->src( 'assets/css/ltms-plaza-viva.min.css' ) );
		$this->assertStringContainsString( 'max-width:900px', $this->src( 'assets/css/ltms-homepage-fixes.min.css' ) );
	}

	public function test_catbar_state_colors_survive_theme_anchor_rules(): void {
		$css = $this->src( 'assets/css/ltms-catbar.css' );
		$this->assertStringContainsString( 'PUBLIC-UX-POLISH-2026-12-09', $css );
		$this->assertStringContainsString( 'a.ltms-catbar__chip:not(.ltms-catbar__chip--all):not(.is-active){color:#222222;}', $css );
		$this->assertStringContainsString( 'a.ltms-catbar__chip--all{color:#ffffff;}', $css );
	}

	public function test_vendor_identity_does_not_depend_on_banner_and_broken_image_has_fallback(): void {
		$php = $this->src( 'includes/frontend/class-ltms-vendor-storefront.php' );
		$css = $this->src( 'assets/css/ltms-storefront.css' );
		$js  = $this->src( 'assets/js/ltms-storefront.js' );

		$this->assertStringContainsString( '<h1 class="ltms-sf-name" itemprop="name">', $php, 'El nombre del vendedor debe ser visible incluso con banner propio.' );
		$this->assertStringNotContainsString( 'ltms-sf-name<?php', $php, 'El H1 no debe volver a ocultarse condicionalmente.' );
		$this->assertStringContainsString( "ltms-sf-banner<?php echo \$vendor->banner ? '' : ' ltms-sf-banner--fallback'; ?>", $php, 'UIQA-FIX-001: sin banner el fallback debe activarse en servidor para que el overlay no desborde hacia el header sticky.' );
		$this->assertStringContainsString( 'body.ltms-storefront-page .ltms-sf-banner .ltms-sf-name { font-size: clamp(22px, 2.4vw, 30px) !important; line-height: 1.2 !important; }', $css, 'UIQA-FIX-001: el H1 debe conservar la escala del storefront y no la del tema.' );
		$this->assertStringContainsString( '.ltms-sf-banner-img.is-broken', $css );
		$this->assertStringContainsString( '.ltms-sf-banner--fallback .ltms-sf-banner-overlay', $css );
		$this->assertStringContainsString( 'body.ltms-storefront-page .ltms-sf-banner .ltms-sf-name { color: #FFFFFF !important; }', $css, 'El nombre debe conservar contraste AA sobre el fallback rojo.' );
		$this->assertStringContainsString( 'body.ltms-storefront-page .ltms-sf-banner .ltms-sf-count { color: rgba(255,255,255,0.92) !important; }', $css );
		$this->assertStringContainsString( 'color:#fff!important', $this->src( 'assets/css/ltms-storefront.min.css' ), 'El minificado debe conservar el contraste del nombre.' );
		$this->assertStringContainsString( 'PUBLIC-UX-POLISH-2026-12-09', $js );
		$this->assertStringContainsString( 'img.naturalWidth === 0', $js );
		$this->assertStringContainsString( "banner.classList.add('ltms-sf-banner--fallback')", $js );
		$this->assertStringContainsString( 'ltms-sf-banner--fallback', $this->src( 'assets/js/ltms-storefront.min.js' ) );
		$this->assertGreaterThanOrEqual( 4, substr_count( $php, 'min-height:44px!important' ), 'Los dos bloques críticos inline deben sincronizar el CTA de 44px.' );
	}

	public function test_registration_polish_lives_in_the_winning_stylesheet(): void {
		$css    = $this->src( 'assets/css/ltms-ux-enhancements.css' );
		$assets = $this->src( 'includes/frontend/class-ltms-frontend-assets.php' );
		$this->assertStringContainsString(
			"\$ux_deps = [ 'ltms-frontend', 'ltms-dashboard', 'ltms-login-register', 'ltms-header-nav' ];",
			$assets,
			'La capa UX debe cargar después de login-register; de lo contrario el override no ganaría la cascada.'
		);
		$this->assertStringContainsString( 'PUBLIC-UX-POLISH-2026-12-09', $css );
		$this->assertStringContainsString( '.ltms-auth-card .ltms-auth-logo .ltms-auth-logo-img', $css );
		$this->assertStringContainsString( 'height: 64px !important;', $css );
		$this->assertStringContainsString( '-webkit-text-fill-color: #242424;', $css );
		$this->assertStringContainsString( '.ltms-auth-card .ltms-step.active::before', $css );
		$this->assertStringContainsString( 'background: #E80001 !important;', $css );
		$this->assertStringContainsString( 'height:64px!important', $this->src( 'assets/css/ltms-ux-enhancements.min.css' ), 'El CSS minificado debe conservar el límite real del logo.' );
	}
}
