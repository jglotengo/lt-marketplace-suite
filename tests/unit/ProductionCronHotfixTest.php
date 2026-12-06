<?php
/**
 * Regresiones de cron detectadas en logs reales de SiteGround.
 * PROD-CRON-HOTFIX-2026-12-06
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class ProductionCronHotfixTest extends LTMS_Unit_Test_Case {
    protected function setUp(): void {
        parent::setUp();
        if ( ! class_exists( 'WC_Coupon' ) ) {
            eval( 'class WC_Coupon {
                public static $date_expires = null;
                public static $saved = 0;
                public function set_code( $value ): void {}
                public function set_discount_type( $value ): void {}
                public function set_amount( $value ): void {}
                public function set_individual_use( $value ): void {}
                public function set_usage_limit( $value ): void {}
                public function set_date_expires( $value ): void { self::$date_expires = $value; }
                public function save(): int { self::$saved++; return 123; }
            }' );
        }
        \WC_Coupon::$date_expires = null;
        \WC_Coupon::$saved = 0;
    }

    public function test_cart_recovery_uses_real_wc_coupon_expiry_api(): void {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'bkr_';
            public function update(): int { return 1; }
        };
        Functions\when( 'wc_get_coupon_id_by_code' )->justReturn( 0 );
        Functions\when( 'wc_get_checkout_url' )->justReturn( 'https://example.test/checkout/' );
        Functions\when( 'add_query_arg' )->alias(
            static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args )
        );
        $mail_count = 0;
        Functions\when( 'wp_mail' )->alias( function() use ( &$mail_count ): bool {
            $mail_count++;
            return true;
        } );
        $cart = [
            'id' => 7,
            'email' => 'buyer@example.test',
            'phone' => '',
            'cart_contents' => (string) json_encode( [ 'items' => [ [
                'image' => 'https://example.test/product.jpg',
                'name' => 'Producto',
                'qty' => 1,
                'price' => 10000,
            ] ] ] ),
        ];

        $method = new \ReflectionMethod( \LTMS_Sales_Booster::class, 'send_recovery_email' );
        $method->setAccessible( true );
        $method->invoke( null, $cart, 1 );

        $this->assertSame( 1, \WC_Coupon::$saved );
        $this->assertSame( gmdate( 'Y-m-d', time() + ( 7 * DAY_IN_SECONDS ) ), \WC_Coupon::$date_expires );
        $this->assertSame( 1, $mail_count );
    }

    public function test_retention_queries_do_not_compare_datetime_with_empty_string(): void {
        Functions\when( 'get_users' )->justReturn( [] );
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'bkr_';
            public array $queries = [];
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function get_var( mixed $query = null ): int { return 1; }
            public function query( string $query ): int {
                $this->queries[] = $query;
                return 0;
            }
        };

        \LTMS_Privacy_Toolkit::run_retention_policy();

        $updates = array_values( array_filter(
            $GLOBALS['wpdb']->queries,
            static fn( string $query ): bool => str_starts_with( $query, 'UPDATE `bkr_lt_' )
                && str_contains( $query, 'retention_anonymized_at' )
        ) );
        $this->assertCount( 5, $updates );
        foreach ( $updates as $query ) {
            $this->assertStringContainsString( 'retention_anonymized_at` IS NULL', $query );
            $this->assertStringNotContainsString( "retention_anonymized_at` = ''", $query );
        }
    }

    public function test_kyc_expiry_query_does_not_compare_date_with_empty_string(): void {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'bkr_';
            public array $queries = [];
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function get_var( mixed $query = null ): string { return 'bkr_lt_vendor_kyc'; }
            public function get_results( mixed $query = null ): array {
                $this->queries[] = (string) $query;
                return [];
            }
        };

        \LTMS_KYC_Guard::expire_overdue_kycs();

        $this->assertCount( 1, $GLOBALS['wpdb']->queries );
        $query = $GLOBALS['wpdb']->queries[0];
        $this->assertStringContainsString( 'expires_at IS NOT NULL', $query );
        $this->assertStringNotContainsString( "expires_at != ''", $query );
    }

    public function test_newsletter_skips_when_subscriber_table_is_missing(): void {
        $this->mock_options( [ 'ltms_newsletter_last_sent' => 0 ] );
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'bkr_';
            public int $subscriber_reads = 0;
            public int $table_checks = 0;
            public function prepare( string $query, mixed ...$args ): string { return $query; }
            public function get_var( mixed $query = null ): mixed {
                $this->table_checks++;
                return null;
            }
            public function get_col( mixed $query = null ): array {
                $this->subscriber_reads++;
                return [];
            }
        };

        \LTMS_Traffic_Booster::maybe_send_weekly_newsletter();

        $this->assertSame( 1, $GLOBALS['wpdb']->table_checks );
        $this->assertSame( 0, $GLOBALS['wpdb']->subscriber_reads );
    }
}
