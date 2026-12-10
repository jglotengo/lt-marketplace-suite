<?php
/**
 * PHPStan bootstrap — define stubs for WP/WC constants.
 */

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', '/tmp/wordpress/' );
if ( ! defined( 'LTMS_PLUGIN_DIR' ) ) define( 'LTMS_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
if ( ! defined( 'LTMS_PLUGIN_URL' ) ) define( 'LTMS_PLUGIN_URL', 'https://example.com/wp-content/plugins/lt-marketplace-suite/' );
if ( ! defined( 'LTMS_VERSION' ) ) define( 'LTMS_VERSION', '2.0.0' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) define( 'MINUTE_IN_SECONDS', 60 );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );
if ( ! defined( 'EP_ROOT' ) ) define( 'EP_ROOT', 1 );
if ( ! defined( 'EP_PAGES' ) ) define( 'EP_PAGES', 64 );

// PHPStan QA-2026-12-10: WooCommerce no forma parte de phpstan-wordpress.
// Cargar sus clases/funciones evita falsos positivos WC_Order/WC_Shipping_Method/wc_*.
$ltms_wc_stubs = dirname( __DIR__ ) . '/vendor/php-stubs/woocommerce-stubs/woocommerce-stubs.php';
if ( file_exists( $ltms_wc_stubs ) ) {
    require_once $ltms_wc_stubs;
}
