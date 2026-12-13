<?php
/**
 * FeedSurfaceHposTest — FEED-COMMISSION-AUDIT-2026-12-12.
 * Resolver de pedidos del activity feed con HPOS autoritativo.
 */

declare(strict_types=1);

namespace Automattic\WooCommerce\Utilities;

if ( ! class_exists( OrderUtil::class ) ) {
    final class OrderUtil {
        public static bool $hpos_enabled = false;
        public static function custom_orders_table_usage_is_enabled(): bool {
            return self::$hpos_enabled;
        }
    }
}

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class FeedSurfaceHposTest extends LTMS_Unit_Test_Case {
    protected function setUp(): void {
        parent::setUp();
        require_once dirname( __DIR__, 2 ) . '/includes/frontend/class-ltms-dashboard-logic.php';
        \Automattic\WooCommerce\Utilities\OrderUtil::$hpos_enabled = true;
        Functions\stubs( [
            '__' => static fn( string $text ): string => $text,
        ] );
    }

    protected function tearDown(): void {
        \Automattic\WooCommerce\Utilities\OrderUtil::$hpos_enabled = false;
        parent::tearDown();
    }

    public function test_vendor_order_resolver_queries_hpos_tables_when_enabled(): void {
        $GLOBALS['__ltms_current_uid'] = 7;
        $response = null;
        $GLOBALS['wpdb'] = new FeedAuditWpdbStub();
        Functions\when( 'check_ajax_referer' )->justReturn( true );
        Functions\when( 'is_user_logged_in' )->justReturn( true );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'roles' => [ 'ltms_vendor' ] ] );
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
        $this->assertStringContainsString( 'wc_orders_meta', $sql );
        $this->assertStringContainsString( '_ltms_redi_origin_vendor_id', $sql );
        $this->assertStringNotContainsString( "p.post_type = 'shop_order'", $sql );
    }

    public function test_hpos_status_query_uses_meta_id_and_wc_status_prefix(): void {
        $GLOBALS['__ltms_current_uid'] = 7;
        $GLOBALS['wpdb'] = new class extends FeedAuditWpdbStub {
            public array $var_queries = [];
            public function get_col( mixed $query = null ): array { return [ 101 ]; }
            public function get_var( mixed $query = null ): mixed {
                $this->var_queries[] = (string) $query;
                return 0;
            }
        };
        Functions\when( 'wc_get_orders' )->justReturn( [] );
        $resolver = new \ReflectionMethod( \LTMS_Dashboard_Logic::class, 'get_vendor_orders' );
        $resolver->setAccessible( true );
        $resolver->invoke( new \LTMS_Dashboard_Logic(), 7, 1, 5, 'completed' );

        $sql = implode( '\n', $GLOBALS['wpdb']->var_queries );
        $this->assertStringContainsString( 'om1.id IS NOT NULL', $sql );
        $this->assertStringContainsString( 'o.status = %s', $sql );
        $this->assertStringNotContainsString( 'om1.meta_id', $sql );
    }
}
