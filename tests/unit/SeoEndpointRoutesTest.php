<?php

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;

/**
 * UIQA-FIX-001 — rutas SEO públicas: sitemap index, llms.txt, feeds amigables.
 *
 * @group uiqa-seo-routes
 */
final class SeoEndpointRoutesTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_public_query_vars_register_custom_endpoints(): void {
        $vars = \LTMS_SEO_Enhanced::add_public_query_vars( [ 'p' ] );

        $this->assertContains( 'p', $vars );
        foreach ( [ 'ltms_sitemap_index', 'ltms_llms_txt', 'ltms_city', 'ltms_vendor_slug', 'ltms_category' ] as $var ) {
            $this->assertContains( $var, $vars, "Falta query var público: {$var}" );
        }
    }

    public function test_sitemap_index_only_lists_existing_sitemap(): void {
        $captured_tag = '';
        Monkey\Functions\when( 'apply_filters' )->alias(
            static function ( string $tag, $value ) use ( &$captured_tag ) {
                $captured_tag = $tag;
                return $value;
            }
        );

        $entries = \LTMS_SEO_Enhanced::get_sitemap_index_entries();

        $this->assertSame( 'ltms_sitemap_index_entries', $captured_tag );
        $this->assertCount( 1, $entries );
        $this->assertSame( 'http://localhost/ltms-sitemap.xml', $entries[0]['loc'] );
        $this->assertSame( 'products', $entries[0]['type'] );
    }

    public function test_sitemap_index_accepts_registered_extra_entries(): void {
        Monkey\Functions\when( 'apply_filters' )->alias(
            static fn( string $tag, $value ): array => [
                [ 'loc' => 'http://localhost/sitemap-extra.xml', 'type' => 'extra' ],
            ]
        );

        $entries = \LTMS_SEO_Enhanced::get_sitemap_index_entries();

        $this->assertCount( 2, $entries );
        $this->assertSame( 'http://localhost/sitemap-extra.xml', $entries[1]['loc'] );
    }

    public function test_friendly_feed_rewrites_match_documented_urls(): void {
        $feeds = [];
        $rules = [];

        Monkey\Functions\when( 'add_feed' )->alias(
            static function ( string $name, $callback ) use ( &$feeds ): void {
                $feeds[] = $name;
            }
        );
        Monkey\Functions\when( 'add_rewrite_rule' )->alias(
            static function ( string $regex, string $query, string $after = 'bottom' ) use ( &$rules ): void {
                $rules[ $regex ] = $query;
            }
        );

        \LTMS_SEO_Enhanced::register_rss_feeds();

        $this->assertCount( 7, $feeds );
        $this->assertSame( 'index.php?feed=ltms-products-city&ltms_city=$matches[1]', $rules['^feed/productos/([^/]+)\.xml$'] );
        $this->assertSame( 'index.php?feed=ltms-vendor-products&ltms_vendor_slug=$matches[1]', $rules['^feed/vendedor/([^/]+)\.xml$'] );
        $this->assertSame( 'index.php?feed=ltms-category-products&ltms_category=$matches[1]', $rules['^feed/categoria/([^/]+)\.xml$'] );
        $this->assertSame( 'index.php?feed=ltms-new-products', $rules['^feed/nuevos-productos\.xml$'] );
        $this->assertSame( 'index.php?feed=ltms-offers', $rules['^feed/ofertas\.xml$'] );
        $this->assertSame( 'index.php?feed=ltms-new-vendors', $rules['^feed/vendedores-nuevos\.xml$'] );
        $this->assertSame( 'index.php?feed=ltms-city-category&ltms_city=$matches[1]&ltms_category=$matches[2]', $rules['^feed/([^/]+)/([^/]+)\.xml$'] );
    }

    public function test_rewrite_registrations_do_not_flush_before_wp_loaded(): void {
        $rules = [];
        Monkey\Functions\when( 'add_rewrite_rule' )->alias(
            static function ( string $regex, string $query, string $after = 'bottom' ) use ( &$rules ): void {
                $rules[ $regex ] = $query;
            }
        );
        Monkey\Functions\expect( 'flush_rewrite_rules' )->never();

        \LTMS_SEO_Enhanced::register_llms_txt_rewrite();
        \LTMS_SEO_Enhanced::register_sitemap_index_rewrite();

        $this->assertSame( 'index.php?ltms_llms_txt=1', $rules['^llms\.txt$'] );
        $this->assertSame( 'index.php?ltms_sitemap_index=1', $rules['^ltms-sitemap-index\.xml$'] );
    }

    public function test_robots_announces_index_and_main_sitemap(): void {
        $robots = \LTMS_SEO_Enhanced::enhance_robots_txt( '', true );

        $this->assertStringContainsString( 'Sitemap: http://localhost/ltms-sitemap-index.xml', $robots );
        $this->assertStringContainsString( 'Sitemap: http://localhost/ltms-sitemap.xml', $robots );
        $this->assertStringContainsString( 'Sitemap: http://localhost/feed/nuevos-productos.xml', $robots );
        $this->assertStringContainsString( 'Sitemap: http://localhost/feed/ofertas.xml', $robots );
    }
}
