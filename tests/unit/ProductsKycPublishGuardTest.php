<?php
/**
 * PROD-KYC-01 — publicación de productos y variaciones sin KYC aprobado.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class ProductsKycPublishGuardTest extends LTMS_Unit_Test_Case {
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['__ltms_current_uid'] = 141;
        Functions\when( 'check_ajax_referer' )->justReturn( true );
        Functions\when( 'is_user_logged_in' )->justReturn( true );
        Functions\when( 'wp_send_json_success' )->justReturn( null );
        Functions\when( 'sanitize_key' )->alias(
            static fn( string $key ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) )
        );
        Functions\when( 'sanitize_title' )->alias(
            static fn( string $title ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $title ) )
        );
        Functions\when( 'get_userdata' )->alias(
            static fn( $id ) => (object) [ 'roles' => [ 'ltms_vendor' ] ]
        );
        Functions\when( 'get_user_meta' )->justReturn( 'pending' );
        Functions\when( 'update_post_meta' )->justReturn( true );
        Functions\when( 'update_user_meta' )->justReturn( true );
        Functions\when( 'wp_update_post' )->justReturn( true );
        Functions\when( 'wp_set_object_terms' )->justReturn( true );
        Functions\when( 'wp_set_post_terms' )->justReturn( true );
        Functions\when( 'taxonomy_exists' )->justReturn( true );
        Functions\when( 'register_taxonomy' )->justReturn( true );
        Functions\when( 'wc_attribute_taxonomy_name' )->justReturn( 'pa_color' );
        Functions\when( 'wc_attribute_taxonomy_id_by_name' )->justReturn( 1 );
        Functions\when( 'wc_create_attribute' )->justReturn( 1 );
        Functions\when( 'get_term_by' )->justReturn( (object) [ 'term_id' => 1, 'slug' => 'red' ] );
        Functions\when( 'wp_insert_term' )->justReturn( [ 'term_id' => 1 ] );

        if ( ! class_exists( 'WC_Product_Variation' ) ) {
            eval( 'class WC_Product_Variation {
                public static array $statuses = [];
                public function __call( $name, $args ) { return $this; }
                public function set_status( string $status ): void { self::$statuses[] = $status; }
                public function save(): int { return 2001; }
            }' );
        }
        \WC_Product_Variation::$statuses = [];
        \WC_Product_Simple::$statuses = [];
    }

    private function make_product(): object {
        return new class {
            public string $status = 'publish';
            public array $data = [];
            public function get_post_data(): object { return (object) [ 'post_author' => 141 ]; }
            public function get_status(): string { return $this->status; }
            public function set_status( string $status ): void { $this->status = $status; }
            public function __call( string $name, array $args ) {
                if ( str_starts_with( $name, 'set_' ) ) {
                    $this->data[ substr( $name, 4 ) ] = $args[0] ?? null;
                }
                return $this;
            }
            public function save(): int { return 14537; }
        };
    }

    public function test_update_product_downgrades_publish_to_pending_without_kyc(): void {
        $product = $this->make_product();
        Functions\when( 'wc_get_product' )->justReturn( $product );
        // BT-001: el gate RNT en update lee el meta existente cuando el POST no
        // trae product_type — '' → tipo 'physical' → gate no aplica.
        Functions\when( 'get_post_meta' )->justReturn( '' );
        $_POST = [
            'name' => 'Producto test',
            'description' => 'Descripción',
            'price' => '10000',
            'status' => 'publish',
        ];

        ( new \LTMS_Products_Ajax() )->update_product();

        $this->assertSame( 'pending', $product->status );
    }

    public function test_variable_parent_is_pending_and_variations_remain_enabled_for_approval(): void {
        $product = $this->make_product();
        Functions\when( 'wc_get_product' )->justReturn( $product );
        $_POST = [
            'name' => 'Producto variable',
            'description' => 'Descripción',
            'price' => '10000',
            'status' => 'publish',
            'product_type' => 'variable',
            'variation_attributes' => json_encode( [
                [ 'name' => 'Color', 'values' => [ 'Rojo' ] ],
            ] ),
        ];

        ( new \LTMS_Products_Ajax() )->create_product();

        $this->assertSame( [ 'pending' ], \WC_Product_Simple::$statuses, 'El padre no debe publicarse sin KYC.' );
        $this->assertSame( [ 'publish' ], \WC_Product_Variation::$statuses, 'La variación debe seguir habilitada para cuando el padre se apruebe.' );
    }
}
