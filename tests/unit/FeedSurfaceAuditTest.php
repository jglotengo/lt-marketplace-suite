<?php
/**
 * FeedSurfaceAuditTest — regresiones para feeds RSS y activity feed.
 *
 * FEED-COMMISSION-AUDIT-2026-12-12.
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class FeedAuditOrderItemStub {
    public function __construct( private int $product_id, private float $total ) {}
    public function get_product_id(): int { return $this->product_id; }
    public function get_total(): float { return $this->total; }
}

final class FeedAuditDateStub {
    public function __construct( private string $date, private int $timestamp ) {}
    public function date( string $format ): string { return $this->date; }
    public function getTimestamp(): int { return $this->timestamp; }
}

final class FeedAuditProductStub extends \WC_Product {
    public function __construct( private string $description ) {}
    public function get_id(): int { return 20; }
    public function get_name( $context = 'view' ): string { return 'Producto feed'; }
    public function get_image_id( $context = 'view' ): int { return 0; }
    public function get_short_description( $context = 'view' ): string { return $this->description; }
    public function get_description( $context = 'view' ): string { return $this->description; }
    public function get_permalink(): string { return 'https://example.com/producto/feed'; }
    public function get_date_created( $context = 'view' ): string { return '2026-12-14 00:00:00'; }
    public function get_price( $context = 'view' ): string { return '100000'; }
    public function is_in_stock(): bool { return true; }
}

final class FeedAuditOrderStub {
    public function __construct(
        private int $id,
        private string $status,
        private array $items,
        private int $timestamp,
        private float $total
    ) {}
    public function get_id(): int { return $this->id; }
    public function get_order_number(): string { return (string) $this->id; }
    public function get_status(): string { return $this->status; }
    public function get_total(): float { return $this->total; }
    public function get_date_created(): FeedAuditDateStub { return new FeedAuditDateStub( gmdate( 'Y-m-d H:i', $this->timestamp ), $this->timestamp ); }
    public function get_meta( string $key ): mixed { return ''; }
    public function get_shipping_methods(): array { return []; }
    public function get_billing_first_name(): string { return 'Laura'; }
    public function get_billing_last_name(): string { return 'Gómez'; }
    public function get_billing_city(): string { return 'BOGOTA'; }
    public function get_items(): array { return $this->items; }
}

class FeedAuditWpdbStub {
    public string $prefix = 'wp_';
    public string $postmeta = 'wp_postmeta';
    public string $posts = 'wp_posts';
    public array $queries = [];
    public function prepare( string $query, mixed ...$args ): string { return $query; }
    public function get_col( mixed $query = null ): array {
        $this->queries[] = (string) $query;
        return [];
    }
    public function get_var( mixed $query = null ): mixed { return 0; }
    public function get_results( mixed $query = null, string $output = 'OBJECT' ): array { return []; }
    public function esc_like( string $text ): string { return $text; }
}

final class FeedSurfaceAuditTest extends LTMS_Unit_Test_Case {
    protected function setUp(): void {
        parent::setUp();
        require_once dirname( __DIR__, 2 ) . '/includes/frontend/class-ltms-seo-enhanced.php';
        require_once dirname( __DIR__, 2 ) . '/includes/frontend/class-ltms-dashboard-logic.php';
        Functions\stubs( [
            'get_bloginfo' => 'LTMS Test',
            'esc_html__' => static fn( string $text ): string => $text,
            '__' => static fn( string $text ): string => $text,
        ] );
    }

    public function test_new_vendors_feed_queries_ltms_vendor_roles(): void {
        $args = [];
        Functions\when( 'get_users' )->alias(
            static function ( array $query ) use ( &$args ): array {
                $args = $query;
                return [];
            }
        );
        ob_start();
        @\LTMS_SEO_Enhanced::render_new_vendors_feed();
        ob_end_clean();

        $this->assertArrayHasKey( 'role__in', $args );
        $this->assertSame( [ 'ltms_vendor', 'ltms_vendor_premium' ], $args['role__in'] );
        $this->assertArrayNotHasKey( 'role', $args, 'El rol inexistente vendor deja el feed vacío.' );
    }

    public function test_activity_feed_uses_vendor_orders_resolver_with_canonical_meta_and_items(): void {
        $GLOBALS['__ltms_current_uid'] = 7;
        $response = null;
        $GLOBALS['wpdb'] = new FeedAuditWpdbStub();
        Functions\when( 'check_ajax_referer' )->justReturn( true );
        Functions\when( 'is_user_logged_in' )->justReturn( true );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'roles' => [ 'ltms_vendor' ] ] );
        Functions\when( 'wc_get_orders' )->justReturn( [] );
        Functions\when( 'wp_send_json_success' )->alias(
            static function ( array $payload ) use ( &$response ): void {
                $response = $payload;
                throw new \RuntimeException( 'json-response' );
            }
        );
        $_POST['limit'] = 5;

        try {
            ( new \LTMS_Dashboard_Logic() )->ajax_get_activity_feed();
            $this->fail( 'El stub de respuesta JSON debe detener el handler.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'json-response', $e->getMessage() );
        } finally {
            unset( $GLOBALS['__ltms_current_uid'], $_POST['limit'] );
        }

        $this->assertNotNull( $response );
        $sql = implode( '\n', $GLOBALS['wpdb']->queries );
        $this->assertStringContainsString( "_ltms_vendor_id", $sql );
        $this->assertStringContainsString( 'woocommerce_order_itemmeta', $sql, 'Debe incluir items multi-vendor, no solo la meta del pedido.' );
        $this->assertStringNotContainsString( "meta_key = '_vendor_id'", $sql );
    }

    public function test_activity_feed_uses_vendor_items_and_ignores_uncollected_orders(): void {
        $GLOBALS['__ltms_current_uid'] = 7;
        $response = null;
        $GLOBALS['wpdb'] = new class extends FeedAuditWpdbStub {
            public function get_col( mixed $query = null ): array { return [ 101, 102 ]; }
            public function get_var( mixed $query = null ): mixed { return 2; }
        };
        $completed = new FeedAuditOrderStub( 101, 'completed', [
            new FeedAuditOrderItemStub( 20, 50.0 ),
            new FeedAuditOrderItemStub( 30, 70.0 ),
        ], 1770000000, 200.0 );
        $cancelled = new FeedAuditOrderStub( 102, 'cancelled', [
            new FeedAuditOrderItemStub( 20, 90.0 ),
        ], 1770001000, 90.0 );
        Functions\when( 'check_ajax_referer' )->justReturn( true );
        Functions\when( 'is_user_logged_in' )->justReturn( true );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'roles' => [ 'ltms_vendor' ] ] );
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $pid, string $key ): mixed => '_ltms_vendor_id' === $key ? ( $pid === 20 ? 7 : 8 ) : ''
        );
        Functions\when( 'get_post_field' )->justReturn( 0 );
        Functions\when( 'human_time_diff' )->justReturn( '1 hora' );
        Functions\when( 'wp_strip_all_tags' )->alias( static fn( string $text ): string => strip_tags( $text ) );
        Functions\when( 'wc_get_orders' )->alias( static fn( array $args ): array => [ $completed, $cancelled ] );
        Functions\when( 'wp_send_json_success' )->alias(
            static function ( array $payload ) use ( &$response ): void {
                $response = $payload;
                throw new \RuntimeException( 'json-response' );
            }
        );
        $_POST['limit'] = 10;
        try {
            ( new \LTMS_Dashboard_Logic() )->ajax_get_activity_feed();
            $this->fail( 'El stub de respuesta JSON debe detener el handler.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'json-response', $e->getMessage() );
        } finally {
            unset( $GLOBALS['__ltms_current_uid'], $_POST['limit'] );
        }

        $this->assertNotNull( $response );
        $order_activities = array_values( array_filter( $response['activities'], static fn( array $a ): bool => 'order' === $a['type'] ) );
        $this->assertCount( 1, $order_activities, 'Los pedidos cancelados no deben mostrarse como ingreso.' );
        $this->assertSame( '+$50 COP', $order_activities[0]['amount'] );
        $this->assertSame( 1770000000, $order_activities[0]['timestamp'] );
    }

    public function test_product_rss_cdata_terminators_cannot_break_xml(): void {
        // FEED-XML-CDATA-001: el contenido debe dividir CDATA, nunca cerrarlo antes de tiempo.
        $product = new FeedAuditProductStub( 'Texto ]]> después' );
        Functions\when( 'get_post_meta' )->justReturn( '' );
        Functions\when( 'wp_get_attachment_url' )->justReturn( false );
        Functions\when( 'wp_get_post_terms' )->justReturn( [] );
        Functions\when( 'wp_strip_all_tags' )->alias( static fn( string $text ): string => strip_tags( $text ) );
        Functions\when( 'get_woocommerce_currency' )->justReturn( 'COP' );

        $method = new \ReflectionMethod( \LTMS_SEO_Enhanced::class, 'render_product_rss_item' );
        $method->setAccessible( true );
        ob_start();
        $method->invoke( null, $product );
        $xml = (string) ob_get_clean();

        $this->assertSame( 2, substr_count( $xml, 'Texto ]]]]><![CDATA[> después' ) );
        if ( class_exists( \DOMDocument::class ) ) {
            $previous = libxml_use_internal_errors( true );
            $document = new \DOMDocument();
            $loaded = $document->loadXML( '<rss xmlns:g="http://base.google.com/ns/1.0">' . $xml . '</rss>' );
            libxml_clear_errors();
            libxml_use_internal_errors( $previous );
            $this->assertTrue( $loaded, 'El item RSS debe seguir siendo XML válido con terminadores CDATA en la descripción.' );
        }
    }

    public function test_shopping_feed_shipping_reflects_free_and_free_absorbed_modes(): void {
        // SHOPPING-FEED-SHIPPING-001: envío gratis real no puede anunciarse como tarifa paga.
        require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-traffic-booster.php';
        Functions\when( 'get_woocommerce_currency' )->justReturn( 'COP' );
        Functions\when( 'wp_get_post_terms' )->justReturn( [] );
        Functions\when( 'get_post_field' )->justReturn( 7 );
        Functions\when( 'get_user_meta' )->justReturn( '' );

        $method = new \ReflectionMethod( \LTMS_Traffic_Booster::class, 'get_product_shipping_info' );
        $method->setAccessible( true );
        $product = new FeedAuditProductStub( 'Producto con envío gratis' );

        foreach ( [ 'free', 'free_absorbed' ] as $mode ) {
            \LTMS_Core_Config::set( 'ltms_shipping_mode', $mode );
            $shipping = (string) $method->invoke( null, $product );
            $this->assertStringContainsString( '<g:price>0 COP</g:price>', $shipping, "Modo {$mode}" );
        }

        \LTMS_Core_Config::set( 'ltms_shipping_mode', 'quoted' );
        $shipping = (string) $method->invoke( null, $product );
        $this->assertStringContainsString( '<g:price>8000 COP</g:price>', $shipping, 'El fallback de modos pagos debe conservarse.' );
    }

    public function test_shopping_feed_registers_public_query_var(): void {
        // SHOPPING-FEED-ROUTE-001: la rewrite no funciona si WP descarta el query var.
        require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-traffic-booster.php';
        $registered_callback = null;
        Functions\when( 'add_filter' )->alias(
            static function ( string $hook, $callback ) use ( &$registered_callback ): bool {
                if ( $hook === 'query_vars' ) {
                    $registered_callback = $callback;
                }
                return true;
            }
        );

        \LTMS_Traffic_Booster::init();

        $this->assertSame( [ \LTMS_Traffic_Booster::class, 'register_shopping_feed_query_var' ], $registered_callback );
        $vars = \LTMS_Traffic_Booster::register_shopping_feed_query_var( [ 'existing_var' ] );
        $this->assertSame( [ 'existing_var', 'ltms_shopping_feed' ], $vars );
        $this->assertSame( $vars, \LTMS_Traffic_Booster::register_shopping_feed_query_var( $vars ), 'El registro debe ser idempotente.' );
    }
}
