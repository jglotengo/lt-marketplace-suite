<?php
/**
 * UIQA-FIX-001 — hallazgos de accesibilidad y jerarquía semántica pública.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

final class UiQaAccessibilityFixTest extends LTMS_Unit_Test_Case {

	private function src( string $relative ): string {
		$path = dirname( __DIR__, 2 ) . '/' . $relative;
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	public function test_auth_pages_use_h1_titles(): void {
		$this->assertStringContainsString( '<h1 class="ltms-auth-title"><?php esc_html_e( \'Panel de Vendedor\', \'ltms\' ); ?></h1>', $this->src( 'includes/frontend/views/vendor-parts/form-login.php' ) );
		$this->assertStringContainsString( '<h1 class="ltms-auth-title"><?php esc_html_e( \'Crear Cuenta de Vendedor\', \'ltms\' ); ?></h1>', $this->src( 'includes/frontend/views/vendor-parts/form-register.php' ) );
		$this->assertStringContainsString( '<h1 class="ltms-auth-title"><?php esc_html_e( \'Completa tu Perfil de Vendedor\', \'ltms\' ); ?></h1>', $this->src( 'includes/frontend/views/vendor-parts/form-register.php' ) );
		$this->assertStringContainsString( '<h1 class="ltms-auth-title"><?php esc_html_e( \'Recuperar contraseña\', \'ltms\' ); ?></h1>', $this->src( 'includes/frontend/views/vendor-parts/form-lost-password.php' ) );
	}

	public function test_dashboard_and_guest_account_have_h1(): void {
		$this->assertStringContainsString( '<h1 class="ltms-topbar-title">', $this->src( 'includes/frontend/views/dashboard-wrapper.php' ) );

		$account = $this->src( 'includes/frontend/templates/my-account.php' );
		$this->assertMatchesRegularExpression(
			'/pv-account__main--guest" role="main">\s*<h1 class="pv-visually-hidden">/',
			$account,
			'UIQA-FIX-001: la vista de invitado de /mi-cuenta/ debe tener H1.'
		);
	}

	public function test_help_center_has_main_landmark(): void {
		$help = $this->src( 'includes/frontend/templates/help-center.php' );
		$this->assertStringContainsString( '<main class="pv-help__main">', $help );
		$this->assertStringContainsString( "</main>\n</div><!-- /.pv-scope.pv-help -->", $help );
	}

	public function test_shop_price_inputs_and_newsletter_have_accessible_names(): void {
		$shop = $this->src( 'includes/frontend/templates/archive-product.php' );
		$this->assertStringContainsString( 'name="min_price"', $shop );
		$this->assertStringContainsString( 'aria-label="<?php esc_attr_e( \'Precio mínimo\', \'ltms\' ); ?>"', $shop );
		$this->assertStringContainsString( 'name="max_price"', $shop );
		$this->assertStringContainsString( 'aria-label="<?php esc_attr_e( \'Precio máximo\', \'ltms\' ); ?>"', $shop );
		$this->assertStringNotContainsString( '<h4 class="pv-shop__filter-title">', $shop );
		$this->assertSame( 3, substr_count( $shop, '<h3 class="pv-shop__filter-title">' ) );

		$booster = $this->src( 'includes/business/class-ltms-traffic-booster.php' );
		$this->assertMatchesRegularExpression(
			'/<input type="email" id="ltms-newsletter-email" aria-label="<\?php esc_attr_e\(/',
			$booster,
			'UIQA-FIX-001: el input del newsletter debe tener nombre accesible.'
		);
	}

	public function test_header_nav_does_not_emit_duplicate_id(): void {
		$js = $this->src( 'assets/js/ltms-header-nav.js' );
		$this->assertStringContainsString( 'var $wrap = $(\'<div class="ltms-header-access"></div>\');', $js );
		$this->assertStringNotContainsString( '<div class="ltms-header-access" id="ltms-header-access"></div>', $js );
	}

	public function test_stock_labels_use_singular_and_plural(): void {
		$single = $this->src( 'includes/frontend/templates/single-product.php' );
		$this->assertStringContainsString( "_n( '¡Solo queda %d unidad!', '¡Solo quedan %d unidades!', \$stock_qty, 'ltms' )", $single );
		$this->assertStringContainsString( "_n( 'Stock limitado (%d unidad)', 'Stock limitado (%d unidades)', \$stock_qty, 'ltms' )", $single );
		$this->assertStringContainsString( "_n( '%d unidad disponible', '%d unidades disponibles', \$stock_qty, 'ltms' )", $single );
	}

	public function test_uiqa_fix_002_drawer_addons_and_info_card_headings(): void {
		$drawer = $this->src( 'includes/frontend/class-ltms-cart-drawer.php' );
		$this->assertStringContainsString( 'UIQA-FIX-002', $drawer );
		$this->assertStringContainsString( '<h2 class="ltms-minicart__title">', $drawer );
		$this->assertStringContainsString( '<h3 class="ltms-minicart__upsells-title">', $drawer );
		$this->assertStringNotContainsString( '<h3 class="ltms-minicart__title">', $drawer );
		$this->assertStringNotContainsString( '<h4 class="ltms-minicart__upsells-title">', $drawer );

		$drawer_css = $this->src( 'assets/css/ltms-cart-drawer.css' );
		$this->assertStringContainsString( 'UIQA-FIX-002', $drawer_css );
		$this->assertStringContainsString( 'width:40px;height:40px;min-width:40px;min-height:40px;flex-shrink:0;', $drawer_css, 'UIQA-FIX-002: el botón cerrar del drawer debe tener target táctil de 40×40.' );
		$this->assertStringContainsString( '.ltms-minicart__close{', $this->src( 'assets/css/ltms-cart-drawer.min.css' ) );
		$this->assertStringContainsString( 'width:40px;height:40px', $this->src( 'assets/css/ltms-cart-drawer.min.css' ) );

		$amazon = $this->src( 'includes/frontend/class-ltms-amazon-enhancements.php' );
		$this->assertStringContainsString( 'UIQA-FIX-002', $amazon );
		$this->assertStringContainsString( '<h2 style="margin:0 0 12px;font-size:14px;font-weight:700;">', $amazon );
		$this->assertStringNotContainsString( '<h4 style="margin:0 0 12px;font-size:14px;font-weight:700;">', $amazon );

		$single = $this->src( 'includes/frontend/templates/single-product.php' );
		$this->assertStringContainsString( 'UIQA-FIX-002', $single );
		$this->assertStringContainsString( '<h3 class="pv-info-card__title">', $single );
		$this->assertStringNotContainsString( '<h4 class="pv-info-card__title">', $single );
	}

	public function test_uiqa_fix_002_vendor_storefront_main_landmark(): void {
		$storefront = $this->src( 'includes/frontend/class-ltms-vendor-storefront.php' );
		$this->assertStringContainsString( 'UIQA-FIX-002', $storefront );
		$this->assertStringContainsString( '<main class="ltms-storefront" itemscope itemtype="https://schema.org/Store">', $storefront );
		$this->assertStringContainsString( '</main><!-- .ltms-storefront -->', $storefront );
		$this->assertStringNotContainsString( '<div class="ltms-storefront" itemscope', $storefront );
	}

	public function test_uiqa_fix_002_home_h1_and_hero_link_fallback(): void {
		$home = $this->src( 'includes/frontend/templates/home.php' );
		$this->assertStringContainsString( 'UIQA-FIX-002', $home );
		$this->assertMatchesRegularExpression(
			'/<main id="pv-main">\s*(?:<\?php.*?\?>)?\s*<h1 class="pv-visually-hidden">/s',
			$home,
			'UIQA-FIX-002: la home debe exponer un H1 accesible oculto dentro del main.'
		);
		$this->assertStringContainsString( '<span class="pv-visually-hidden"><?php esc_html_e( \'Ver ofertas\', \'ltms\' ); ?></span>', $home );
		$this->assertStringContainsString( "empty( \$pv_hero_banner['title'] ) && empty( \$pv_hero_banner['cta_text'] )", $home );
	}

	public function test_uiqa_fix_002_shop_empty_state_cta_and_cookie_banner_mobile(): void {
		$shop = $this->src( 'includes/frontend/templates/archive-product.php' );
		$this->assertMatchesRegularExpression(
			'/class="pv-shop__empty">\s*<\?php do_action\( \'woocommerce_no_products_found\' \); \?>\s*<a class="pv-btn pv-btn--sm pv-shop__empty-cta"/',
			$shop,
			'UIQA-FIX-002: el CTA debe ir después del hook de WooCommerce, sin romper el wrapper .pv-shop__empty.'
		);

		$pv_css = $this->src( 'assets/css/ltms-plaza-viva.css' );
		$this->assertStringContainsString( 'UIQA-FIX-002', $pv_css );
		$this->assertStringContainsString( '.pv-shop__empty .pv-shop__empty-cta', $pv_css );
		$this->assertStringContainsString( '.pv-shop__empty-cta', $this->src( 'assets/css/ltms-plaza-viva.min.css' ) );

		$ux_css = $this->src( 'assets/css/ltms-ux-enhancements.css' );
		$this->assertStringContainsString( 'UIQA-FIX-002', $ux_css );
		$this->assertStringContainsString( 'grid-template-columns: repeat(3, minmax(0, 1fr));', $ux_css );
		$this->assertStringContainsString( 'min-height: 40px;', $ux_css );
		$ux_min = $this->src( 'assets/css/ltms-ux-enhancements.min.css' );
		$this->assertStringContainsString( 'repeat(3,minmax(0,1fr))', $ux_min, 'UIQA-FIX-002: el .min.css de UX debe estar regenerado.' );
	}
}
