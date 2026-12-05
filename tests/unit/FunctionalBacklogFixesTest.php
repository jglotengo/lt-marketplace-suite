<?php
/**
 * DR2-P1-12, DR2-P2-01..06 — invariantes funcionales y de hardening.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

final class FunctionalBacklogFixesTest extends LTMS_Unit_Test_Case {
    private function source( string $relative_path ): string {
        return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative_path );
    }

    public function test_public_product_paths_apply_visibility_and_unsellable_gates(): void {
        $rest = $this->source( 'includes/core/class-ltms-core-rest-controller.php' );
        $cart = $this->source( 'includes/frontend/class-ltms-frontend-checkout-handler.php' );

        $this->assertStringContainsString( '$product->is_visible()', $rest );
        $this->assertStringContainsString( 'is_unsellable', $rest );
        $this->assertStringContainsString( '$product->is_visible()', $cart );
        $this->assertStringContainsString( 'is_unsellable', $cart );
        $this->assertStringContainsString( 'is_purchasable', $cart );
        $this->assertStringContainsString( "in_array( \$product->get_backorders(), [ 'yes', 'notify' ], true )", $cart );
        $this->assertStringContainsString( '! $product->is_in_stock() && ! $backordered', $cart );
    }

    public function test_integrity_uses_valid_reversed_status_and_dashboard_does_not_double_subtract(): void {
        $cron = $this->source( 'includes/core/class-ltms-core-cron-manager.php' );
        $dashboard = $this->source( 'includes/frontend/class-ltms-dashboard-logic.php' );

        $this->assertStringContainsString( "[ 'status' => 'reversed' ]", $cron );
        $this->assertStringNotContainsString( "[ 'status' => 'cancelled' ]", $cron );
        $this->assertStringContainsString( "'available'    => (float) \$wallet['balance'],", $dashboard );
        $this->assertStringNotContainsString( "'available'    => (float) \$wallet['balance'] -", $dashboard );
    }

    public function test_uninstall_reads_pages_before_options_and_uses_db_prefix(): void {
        $source = $this->source( 'uninstall.php' );

        $this->assertStringContainsString( "\$installed_pages = get_option( 'ltms_installed_pages', [] );", $source );
        $this->assertStringContainsString( '$wpdb->prefix . \'lt_\'', $source );
        $this->assertStringContainsString( '$wpdb->esc_like( $wpdb->prefix . \'lt_\' )', $source );
        $this->assertStringNotContainsString( "SHOW TABLES LIKE 'lt\\_%'", $source );
    }

    public function test_csp_has_no_inline_onclick_and_external_registration_dismiss_handler(): void {
        $auth = $this->source( 'includes/frontend/class-ltms-public-auth-handler.php' );
        $js   = $this->source( 'assets/js/ltms-login-register.js' );
        $csp  = $this->source( 'includes/business/class-ltms-data-protection-compliance.php' );

        $this->assertStringNotContainsString( 'onclick=', $auth );
        $this->assertStringContainsString( 'data-ltms-dismiss-registration', $auth );
        $this->assertStringContainsString( 'data-ltms-dismiss-registration', $js );
        $this->assertStringContainsString( 'addEventListener', $js );
        $this->assertStringContainsString( 'CSP de compatibilidad con WordPress', $csp );
        $this->assertStringContainsString( "'unsafe-inline'", $csp );
    }

    public function test_boot_contains_no_legacy_self_writing_payload(): void {
        $boot = $this->source( 'lt-marketplace-suite.php' );

        $this->assertStringNotContainsString( 'KYC v3 one-shot patch', $boot );
        $this->assertStringNotContainsString( 'base64_decode', $boot );
        $this->assertStringNotContainsString( 'file_put_contents( $path, base64_decode', $boot );
        $this->assertStringNotContainsString( "require_once __DIR__ . '/ltms-boot-patch.php'", $boot );
        $this->assertFileDoesNotExist( dirname( __DIR__, 2 ) . '/ltms-boot-patch.php' );
    }

    public function test_contact_and_followers_have_ip_rate_limits(): void {
        $contact = $this->source( 'includes/frontend/class-ltms-vendor-storefront.php' );
        $followers = $this->source( 'includes/frontend/class-ltms-vendor-followers.php' );

        $this->assertStringContainsString( 'ltms_contact_vendor_rl_', $contact );
        $this->assertStringContainsString( 'ltms_follow_vendor_rl_', $followers );
        $this->assertStringContainsString( '429', $contact );
        $this->assertStringContainsString( '429', $followers );
        $this->assertStringContainsString( 'get_client_ip_safe', $contact );
        $this->assertStringContainsString( 'get_client_ip_safe', $followers );
    }

    public function test_version_and_license_metadata_are_aligned(): void {
        $readme = $this->source( 'README.txt' );
        $composer = $this->source( 'composer.json' );
        $package = $this->source( 'package.json' );
        $architecture = $this->source( 'docs/architecture/ARCHITECTURE.md' );

        $this->assertStringContainsString( 'Stable tag: 2.9.439', $readme );
        $this->assertStringContainsString( 'License: Proprietary', $readme );
        $this->assertStringContainsString( '"version": "2.9.439"', $composer );
        $this->assertStringContainsString( '"version": "2.9.439"', $package );
        $this->assertStringContainsString( '**Version:** 2.9.439', $architecture );
    }
}
