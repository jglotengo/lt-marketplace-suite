<?php
/**
 * VendorInvoicingE2EIntegrityTest — auditoría E2E de facturación de vendedores.
 *
 * @package LTMS\Tests\Unit
 * @group vendor-invoicing-e2e
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;
use ReflectionMethod;

class VendorInvoiceTestProduct {
    public function __construct( private string $sku = 'SKU-1' ) {}
    public function get_sku(): string { return $this->sku; }
}

class VendorInvoiceTestItem {
    public function __construct(
        private int $product_id,
        private string $name,
        private int $qty,
        private float $total,
        private float $subtotal,
        private float $tax_total,
        private ?VendorInvoiceTestProduct $product = null
    ) {}

    public function get_product_id(): int { return $this->product_id; }
    public function get_name(): string { return $this->name; }
    public function get_quantity(): int { return $this->qty; }
    public function get_total(): float { return $this->total; }
    public function get_subtotal(): float { return $this->subtotal; }
    public function get_taxes(): array { return [ 'total' => [ 1 => $this->tax_total ] ]; }
    public function get_product(): ?VendorInvoiceTestProduct { return $this->product; }
}

class VendorInvoiceTestOrder extends \WC_Order {
    public array $order_meta = [];
    public array $order_items = [];
    public string $billing_country = 'CO';
    public string $billing_email = 'compras@empresa.test';
    public string $billing_phone = '3001234567';
    public string $billing_address_1 = 'Calle 1 # 2-3';
    public string $billing_city = 'Bogotá';

    public function get_id(): int { return 9001; }
    public function get_order_number(): string { return '9001'; }
    public function get_meta( string $key, bool $single = true ): mixed { return $this->order_meta[ $key ] ?? ''; }
    public function get_items(): array { return $this->order_items; }
    public function get_billing_country(): string { return $this->billing_country; }
    public function get_billing_email(): string { return $this->billing_email; }
    public function get_billing_phone(): string { return $this->billing_phone; }
    public function get_billing_address_1(): string { return $this->billing_address_1; }
    public function get_billing_city(): string { return $this->billing_city; }
}

/**
 * @group vendor-invoicing-e2e
 */
class VendorInvoicingE2EIntegrityTest extends LTMS_Unit_Test_Case {

    protected function tearDown(): void {
        unset( $GLOBALS['__ltms_current_uid'] );
        parent::tearDown();
    }

    private function root_path(): string {
        return dirname( __DIR__, 2 );
    }

    private function load_classes(): void {
        foreach ( [
            'frontend/class-ltms-vendor-invoicing-generator.php',
            'frontend/class-ltms-vendor-invoicing-settings.php',
            'frontend/class-ltms-frontend-checkout-optional-invoice-fields.php',
            'api/class-ltms-api-siigo.php',
        ] as $relative ) {
            $path = $this->root_path() . '/includes/' . $relative;
            if ( file_exists( $path ) ) {
                require_once $path;
            }
        }
    }

    private function invoke_private( string $class, string $method, array $args = [] ) {
        $ref = new ReflectionMethod( $class, $method );
        $ref->setAccessible( true );
        return $ref->invokeArgs( null, $args );
    }

    private function make_order( bool $with_invoice = true ): VendorInvoiceTestOrder {
        $order = new VendorInvoiceTestOrder();
        if ( $with_invoice ) {
            $order->order_meta = [
                '_ltms_buyer_needs_invoice'          => '1',
                '_ltms_buyer_tax_id'                 => '890.900.608-9',
                '_ltms_buyer_company_name'           => 'Mi Empresa S.A.S.',
                '_ltms_buyer_is_gran_contribuyente'  => '1',
                '_ltms_buyer_is_autorretenedor'      => '0',
                '_ltms_buyer_cfdi_usage'             => 'G01',
                '_ltms_buyer_tax_regime'             => '601',
                '_ltms_buyer_fiscal_cp'              => '01000',
            ];
        }
        $order->order_items = [
            new VendorInvoiceTestItem( 101, 'Producto del vendor', 2, 1500.0, 2000.0, 380.0, new VendorInvoiceTestProduct( 'V-101' ) ),
            new VendorInvoiceTestItem( 202, 'Producto de otro vendor', 1, 9999.0, 9999.0, 1900.0, new VendorInvoiceTestProduct( 'OTHER' ) ),
        ];
        return $order;
    }

    private function stub_post_meta(): void {
        Functions\stubs( [
            'get_post_meta' => static function ( int $pid, string $key, bool $single = false ) {
                if ( $key === '_ltms_vendor_id' ) {
                    return $pid === 101 ? '7' : '99';
                }
                if ( $key === '_ltms_product_type' ) {
                    return 'physical';
                }
                return '';
            },
            'get_post_field' => static fn( string $field, int $pid ) => 7,
            'sanitize_key'   => static fn( $value ) => strtolower( trim( (string) $value ) ),
            'sanitize_email' => static fn( $value ) => trim( strip_tags( (string) $value ) ),
        ] );
    }

    private function stub_http( array $user_meta = [] ): void {
        Functions\stubs( [
            'is_wp_error'                      => false,
            'wp_remote_retrieve_response_code' => static fn( array $r ): int => (int) ( $r['code'] ?? 200 ),
            'wp_remote_retrieve_body'          => static fn( array $r ): string => (string) ( $r['body'] ?? '' ),
            'get_transient'                    => false,
            'set_transient'                    => true,
            'delete_transient'                 => true,
            'get_user_meta'                    => static fn( int $id, string $key, bool $single = false ) => $user_meta[ $key ] ?? '',
        ] );
    }

    private function configure_siigo_mx( array $overrides = [] ): void {
        $defaults = [
            'ltms_siigo_mx_application_id'       => 'LTMSTEST',
            'ltms_siigo_mx_document_id'          => '12',
            'ltms_siigo_mx_seller_id'            => '34',
            'ltms_siigo_mx_cfdi_use'             => 'G03',
            'ltms_siigo_mx_payment_method'       => 'PUE',
            'ltms_siigo_mx_payment_condition_id' => '56',
            'ltms_siigo_mx_payment_term_days'    => '0',
            'ltms_siigo_mx_fiscal_regime'        => '616',
            'ltms_mx_iva_general'                => '0.16',
            'ltms_mx_iva_frontera'               => '0.08',
        ];
        foreach ( array_merge( $defaults, $overrides ) as $key => $value ) {
            \LTMS_Core_Config::set( $key, $value );
        }
    }

    private function make_mx_order( bool $with_invoice = true ): VendorInvoiceTestOrder {
        $order                  = $this->make_order( $with_invoice );
        $order->billing_country = 'MX';
        if ( $with_invoice ) {
            $order->order_meta['_ltms_buyer_tax_id']                = 'ABC123456789';
            $order->order_meta['_ltms_buyer_company_name']          = 'Empresa MX S.A. de C.V.';
            $order->order_meta['_ltms_buyer_cfdi_usage']            = 'G01';
            $order->order_meta['_ltms_buyer_tax_regime']            = '601';
            $order->order_meta['_ltms_buyer_fiscal_cp']             = '01000';
            $order->order_meta['_ltms_buyer_is_gran_contribuyente'] = '0';
        }
        return $order;
    }

    public function test_authz_uses_vendor_role_and_not_edit_products(): void {
        $this->load_classes();
        $src = file_get_contents( $this->root_path() . '/includes/frontend/class-ltms-vendor-invoicing-settings.php' );
        $this->assertStringNotContainsString( "'edit_products'", $src );
        $this->assertStringContainsString( 'LTMS_Utils::is_ltms_vendor', $src );
        $this->assertSame( 3, substr_count( $src, 'self::can_manage_invoicing( $vendor_id )' ) );
    }

    public function test_save_credentials_validates_before_persisting_provider(): void {
        $this->load_classes();
        $GLOBALS['__ltms_current_uid'] = 42;
        $updates = [];
        Functions\stubs( [
            'check_ajax_referer'   => true,
            'is_user_logged_in'    => true,
            'user_can'             => true,
            'get_userdata'         => static fn( int $id ) => (object) [ 'ID' => $id, 'roles' => [ 'ltms_vendor' ] ],
            'sanitize_email'       => static fn( $value ) => trim( strip_tags( (string) $value ) ),
            'get_user_meta'        => static fn( int $id, string $key, bool $single = false ) => '',
            'update_user_meta'     => static function ( int $id, string $key, $value ) use ( &$updates ) {
                $updates[ $key ] = $value;
                return true;
            },
            'delete_user_meta'     => true,
            'delete_transient'     => true,
        ] );
        Functions\when( 'wp_send_json_error' )->alias( static function ( $data = null, int $status = 200 ) {
            throw new \RuntimeException( 'ERR:' . $status . ':' . ( is_array( $data ) ? ( $data['message'] ?? '' ) : (string) $data ) );
        } );

        $_POST = [ 'provider' => 'alegra', 'alegra_email' => '', 'alegra_token' => '' ];
        try {
            \LTMS_Vendor_Invoicing_Settings::ajax_save_credentials();
            $this->fail( 'Se esperaba wp_send_json_error' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringStartsWith( 'ERR:400:', $e->getMessage() );
        }
        $this->assertSame( [], $updates, 'Un guardado inválido no debe cambiar el proveedor.' );
    }

    public function test_save_siigo_encrypts_once_and_clears_token_cache(): void {
        $this->load_classes();
        $old_user = 'old@siigo.test';
        $meta = [
            'ltms_vendor_invoice_provider'  => 'siigo',
            'ltms_vendor_siigo_username'    => \LTMS_Core_Security::encrypt( $old_user ),
            'ltms_vendor_siigo_key'         => \LTMS_Core_Security::encrypt( 'old-key' ),
        ];
        $GLOBALS['__ltms_current_uid'] = 42;
        $updates   = [];
        $transients = [];
        Functions\stubs( [
            'check_ajax_referer'  => true,
            'is_user_logged_in'   => true,
            'user_can'            => true,
            'get_userdata'        => static fn( int $id ) => (object) [ 'ID' => $id, 'roles' => [ 'ltms_vendor' ] ],
            'get_user_meta'       => static fn( int $id, string $key, bool $single = false ) => $meta[ $key ] ?? '',
            'update_user_meta'    => static function ( int $id, string $key, $value ) use ( &$updates ) {
                $updates[ $key ] = $value;
                return true;
            },
            'delete_user_meta'    => true,
            'delete_transient'    => static function ( string $key ) use ( &$transients ) {
                $transients[] = $key;
                return true;
            },
        ] );
        Functions\when( 'wp_send_json_success' )->alias( static function ( $data = null ) {
            throw new \RuntimeException( 'OK' );
        } );

        $_POST = [ 'provider' => 'siigo', 'siigo_username' => 'new@siigo.test', 'siigo_key' => 'new-key-123' ];
        try {
            \LTMS_Vendor_Invoicing_Settings::ajax_save_credentials();
            $this->fail( 'Se esperaba wp_send_json_success' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'OK', $e->getMessage() );
        }
        $this->assertArrayHasKey( 'ltms_vendor_siigo_username', $updates );
        $this->assertNotSame( 'new@siigo.test', $updates['ltms_vendor_siigo_username'] );
        $this->assertSame( 'new@siigo.test', \LTMS_Core_Security::decrypt( $updates['ltms_vendor_siigo_username'] ) );
        $this->assertSame( 'new-key-123', \LTMS_Core_Security::decrypt( $updates['ltms_vendor_siigo_key'] ) );
        $this->assertContains( 'ltms_vendor_siigo_token_' . md5( $old_user ), $transients );
        $this->assertContains( 'ltms_vendor_siigo_token_' . md5( 'new@siigo.test' ), $transients );
        // BACKLOG-SIIGO-MX FIX: la limpieza de cache también invalida el token MX.
        $this->assertContains( 'ltms_vendor_siigo_mx_token_' . md5( $old_user ), $transients );
        $this->assertContains( 'ltms_vendor_siigo_mx_token_' . md5( 'new@siigo.test' ), $transients );
    }

    public function test_get_credentials_and_siigo_username_handle_corrupt_ciphertext(): void {
        $this->load_classes();
        $meta = [
            'ltms_vendor_invoice_provider' => 'siigo',
            'ltms_vendor_siigo_username'   => 'v2:corrupt:tag:cipher',
            'ltms_vendor_siigo_key'        => \LTMS_Core_Security::encrypt( 'valid-key' ),
        ];
        Functions\stubs( [
            'get_user_meta' => static fn( int $id, string $key, bool $single = false ) => $meta[ $key ] ?? '',
        ] );
        $this->assertSame( '', \LTMS_Vendor_Invoicing_Settings::get_siigo_username( 42 ) );
        $this->assertSame( [], \LTMS_Vendor_Invoicing_Settings::get_credentials( 42 ) );
        $this->assertFalse( \LTMS_Vendor_Invoicing_Settings::is_configured( 42 ) );
    }

    public function test_alegra_full_flow_uses_canonical_contact_invoice_tax_and_paid_price(): void {
        $this->load_classes();
        $this->stub_post_meta();
        $this->stub_http();
        $captured = [ 'get' => [], 'post' => [] ];

        Functions\when( 'wp_remote_get' )->alias( static function ( string $url, array $args ) use ( &$captured ): array {
            $captured['get'][] = [ $url, $args ];
            return [ 'code' => 200, 'body' => '[]' ];
        } );
        Functions\when( 'wp_remote_post' )->alias( static function ( string $url, array $args ) use ( &$captured ): array {
            $captured['post'][] = [ $url, $args ];
            if ( str_contains( $url, '/contacts' ) ) {
                return [ 'code' => 201, 'body' => '{"id":55}' ];
            }
            return [ 'code' => 201, 'body' => '{"id":77,"numberTemplate":{"fullNumber":"FE-77"}}' ];
        } );

        $result = \LTMS_Vendor_Invoicing_Generator::generate_alegra_invoice(
            7,
            $this->make_order(),
            [ 'email' => 'vendor@alegra.test', 'token' => 'token-123' ]
        );
        $this->assertTrue( $result['success'], $result['error'] ?? '' );
        $this->assertSame( 77, $result['invoice_id'] );
        $this->assertSame( 'FE-77', $result['invoice_number'] );

        $this->assertStringContainsString( 'query=', $captured['get'][0][0] );
        $this->assertStringNotContainsString( 'identification=', $captured['get'][0][0] );
        $this->assertTrue( $captured['get'][0][1]['sslverify'] );

        $contact_post = $captured['post'][0];
        $this->assertStringEndsWith( '/contacts', $contact_post[0] );
        $this->assertStringStartsWith( 'ltms_vendor_contact_7_', $contact_post[1]['headers']['Idempotency-Key'] );
        $contact = json_decode( $contact_post[1]['body'], true );
        $this->assertSame( [ 'client' ], $contact['type'] );
        $this->assertSame( 'Mi Empresa S.A.S.', $contact['name'] );
        $this->assertSame( '890900608', $contact['identificationObject']['number'] );
        $this->assertSame( '9', $contact['identificationObject']['dv'] );
        $this->assertSame( 'compras@empresa.test', $contact['email'] );
        $this->assertArrayNotHasKey( 'phone', $contact );
        $this->assertSame( '3001234567', $contact['phonePrimary'] );

        $invoice_post = $captured['post'][1];
        $this->assertStringEndsWith( '/invoices', $invoice_post[0] );
        $this->assertSame( 'ltms_vendor_invoice_9001_7', $invoice_post[1]['headers']['Idempotency-Key'] );
        $this->assertTrue( $invoice_post[1]['sslverify'] );
        $invoice = json_decode( $invoice_post[1]['body'], true );
        $this->assertSame( [ 'id' => 55 ], $invoice['client'] );
        $this->assertCount( 1, $invoice['items'] );
        $this->assertArrayNotHasKey( 'id', $invoice['items'][0] );
        $this->assertArrayNotHasKey( 'description', $invoice['items'][0] );
        $this->assertSame( 750.0, (float) $invoice['items'][0]['price'] );
        $this->assertSame( 2, $invoice['items'][0]['quantity'] );
        $this->assertSame( [ [ 'id' => 4 ] ], $invoice['items'][0]['tax'] );
    }

    public function test_generic_buyer_is_country_aware_and_carries_no_buyer_pii(): void {
        $this->load_classes();
        $class = 'LTMS_Vendor_Invoicing_Generator';

        $co = $this->invoke_private( $class, 'build_buyer_payload', [ $this->make_order( false ) ] );
        $this->assertSame( 'Consumidor Final', $co['name'] );
        $this->assertSame( '222222222222', $co['identification'] );
        $this->assertSame( 'NIT', $co['id_type'] );
        $this->assertSame( '', $co['email'] );
        $this->assertSame( '', $co['phone'] );
        $this->assertSame( '', $co['address'] );
        $this->assertFalse( $co['needs_invoice'] );

        $mx_order = $this->make_order( false );
        $mx_order->billing_country = 'MX';
        $mx = $this->invoke_private( $class, 'build_buyer_payload', [ $mx_order ] );
        $this->assertSame( 'Público en General', $mx['name'] );
        $this->assertSame( 'XAXX010101000', $mx['identification'] );
        $this->assertSame( 'RFC', $mx['id_type'] );
        $this->assertSame( '', $mx['email'] );

        $alegra_contact = $this->invoke_private( $class, 'build_alegra_contact_payload', [ $co ] );
        $this->assertArrayNotHasKey( 'email', $alegra_contact );
        $this->assertArrayNotHasKey( 'phonePrimary', $alegra_contact );
        $this->assertArrayNotHasKey( 'address', $alegra_contact );

        $siigo_customer = $this->invoke_private( $class, 'build_siigo_customer_payload', [ $co ] );
        $this->assertSame( 'Customer', $siigo_customer['type'] );
        $this->assertSame( '222222222222', $siigo_customer['identification'] );
        $this->assertArrayNotHasKey( 'contacts', $siigo_customer );
    }

    public function test_alegra_unconfigured_booking_rate_fails_explicitly(): void {
        $this->load_classes();
        $this->stub_post_meta();
        $this->stub_http();
        Functions\when( 'get_post_meta' )->alias( static function ( int $pid, string $key, bool $single = false ) {
            if ( $key === '_ltms_vendor_id' ) {
                return $pid === 101 ? '7' : '99';
            }
            if ( $key === '_ltms_product_type' ) {
                return 'booking';
            }
            return '';
        } );
        Functions\when( 'wp_remote_post' )->justReturn( [ 'code' => 201, 'body' => '{"id":55}' ] );

        $order = $this->make_order( false );
        $order->order_items = [ new VendorInvoiceTestItem( 101, 'Hospedaje', 1, 1000.0, 1000.0, 70.0 ) ];
        $result = \LTMS_Vendor_Invoicing_Generator::generate_alegra_invoice(
            7,
            $order,
            [ 'email' => 'vendor@alegra.test', 'token' => 'token-123' ]
        );
        $this->assertFalse( $result['success'] );
        $this->assertStringContainsString( 'ltms_alegra_tax_id_7', $result['error'] );
    }

    public function test_siigo_full_flow_uses_canonical_customer_tax_and_vendor_payment(): void {
        $this->load_classes();
        $this->stub_post_meta();
        $this->stub_http();
        Functions\when( 'get_transient' )->justReturn( 'jwt-token' );
        $captured = [ 'get' => [], 'post' => [] ];

        Functions\when( 'wp_remote_get' )->alias( static function ( string $url, array $args ) use ( &$captured ): array {
            $captured['get'][] = [ $url, $args ];
            return [ 'code' => 200, 'body' => '{"results":[]}' ];
        } );
        Functions\when( 'wp_remote_post' )->alias( static function ( string $url, array $args ) use ( &$captured ): array {
            $captured['post'][] = [ $url, $args ];
            if ( str_contains( $url, '/customers' ) ) {
                return [ 'code' => 201, 'body' => '{"id":"cust-9"}' ];
            }
            return [ 'code' => 201, 'body' => '{"id":"inv-1","number":"FE-1"}' ];
        } );

        $result = \LTMS_Vendor_Invoicing_Generator::generate_siigo_invoice(
            7,
            $this->make_order(),
            [ 'username' => 'vendor@siigo.test', 'key' => 'secret' ]
        );
        $this->assertTrue( $result['success'], $result['error'] ?? '' );
        $this->assertSame( 'inv-1', $result['invoice_id'] );

        $customer_post = $captured['post'][0];
        $this->assertStringEndsWith( '/customers', $customer_post[0] );
        $this->assertStringStartsWith( 'ltms_vendor_customer_7_', $customer_post[1]['headers']['Idempotency-Key'] );
        $customer = json_decode( $customer_post[1]['body'], true );
        $this->assertSame( 'Customer', $customer['type'] );
        $this->assertSame( 'Company', $customer['person_type'] );
        $this->assertSame( [ 'code' => '31' ], $customer['id_type'] );
        $this->assertSame( '890900608', $customer['identification'] );
        $this->assertContains( [ 'code' => 'O-13' ], $customer['fiscal_responsibilities'] );
        $this->assertSame( 'compras@empresa.test', $customer['contacts'][0]['email'] );

        $invoice_post = $captured['post'][1];
        $this->assertStringEndsWith( '/invoices', $invoice_post[0] );
        $this->assertSame( 'ltms_vendor_invoice_9001_7', $invoice_post[1]['headers']['Idempotency-Key'] );
        $this->assertTrue( $invoice_post[1]['sslverify'] );
        $invoice = json_decode( $invoice_post[1]['body'], true );
        $this->assertSame( [ 'id' => 'cust-9' ], $invoice['customer'] );
        $this->assertCount( 1, $invoice['items'] );
        $this->assertSame( 750.0, (float) $invoice['items'][0]['price'] );
        $this->assertSame( [ [ 'id' => 29 ] ], $invoice['items'][0]['taxes'] );
        $this->assertSame( 0, $invoice['items'][0]['discount'] );
        $this->assertSame( 1785.0, (float) $invoice['payments'][0]['value'] );
        $this->assertSame( [ 'send' => true ], $invoice['stamp'] );
        $this->assertTrue( $invoice['send_email'] );
    }

    public function test_siigo_exempt_product_resolves_no_tax(): void {
        $this->load_classes();
        $this->stub_post_meta();
        Functions\when( 'get_post_meta' )->alias( static function ( int $pid, string $key, bool $single = false ) {
            return $key === '_ltms_vendor_id' ? '7' : 'medicine';
        } );
        $order = $this->make_order( false );
        $order->order_items = [ new VendorInvoiceTestItem( 101, 'Medicamento', 1, 100.0, 100.0, 0.0 ) ];
        $items = $this->invoke_private( 'LTMS_Vendor_Invoicing_Generator', 'build_vendor_items_siigo', [ 7, $order ] );
        $this->assertSame( [], $items[0]['taxes'] );
    }

    public function test_siigo_mx_full_flow_authenticates_and_builds_mexico_payloads(): void {
        $this->load_classes();
        $this->configure_siigo_mx();
        $this->stub_post_meta();
        $this->stub_http( [
            'ltms_country'              => 'MX',
            'ltms_is_border_north_zone' => '',
        ] );
        $captured   = [ 'post' => [] ];
        $transients = [];
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'set_transient' )->alias( static function ( string $key, $value, int $ttl = 0 ) use ( &$transients ) {
            $transients[] = [ 'key' => $key, 'value' => $value, 'ttl' => $ttl ];
            return true;
        } );
        Functions\when( 'wp_remote_post' )->alias( static function ( string $url, array $args ) use ( &$captured ): array {
            $captured['post'][] = [ $url, $args ];
            if ( str_ends_with( $url, '/auth' ) ) {
                return [ 'code' => 200, 'body' => '{"access_token":"mx-token","expires_in":86400}' ];
            }
            if ( str_ends_with( $url, '/customers' ) ) {
                return [ 'code' => 201, 'body' => '{"id":"cust-mx"}' ];
            }
            return [ 'code' => 201, 'body' => '{"id":"inv-mx","number":"FX-1"}' ];
        } );

        $result = \LTMS_Vendor_Invoicing_Generator::generate_siigo_invoice(
            7,
            $this->make_mx_order(),
            [ 'username' => 'vendor@siigo.test', 'key' => 'secret' ]
        );
        $this->assertTrue( $result['success'], $result['error'] ?? '' );
        $this->assertSame( 'inv-mx', $result['invoice_id'] );
        $this->assertSame( 'FX-1', $result['invoice_number'] );
        $this->assertCount( 3, $captured['post'] );

        [ $auth_url, $auth_args ] = $captured['post'][0];
        $this->assertSame( 'https://api.siigo.mx/auth', $auth_url );
        $this->assertSame( 'LTMSTEST', $auth_args['headers']['SiigoAPI-Application-Id'] );
        $this->assertArrayNotHasKey( 'Authorization', $auth_args['headers'] );
        $this->assertTrue( $auth_args['sslverify'] );
        $this->assertSame(
            [ 'username' => 'vendor@siigo.test', 'access_key' => 'secret' ],
            json_decode( $auth_args['body'], true )
        );
        $this->assertSame( 'ltms_vendor_siigo_mx_token_' . md5( 'vendor@siigo.test' ), $transients[0]['key'] );
        $this->assertSame( 86100, $transients[0]['ttl'] );

        [ $customer_url, $customer_args ] = $captured['post'][1];
        $this->assertSame( 'https://api.siigo.mx/v1/customers', $customer_url );
        $this->assertSame( 'Bearer mx-token', $customer_args['headers']['Authorization'] );
        $this->assertSame( 'LTMSTEST', $customer_args['headers']['SiigoAPI-Application-Id'] );
        $this->assertStringStartsWith( 'ltms_vendor_customer_mx_7_', $customer_args['headers']['Idempotency-Key'] );
        $customer = json_decode( $customer_args['body'], true );
        $this->assertSame( 'Customer', $customer['type'] );
        $this->assertSame( 'Moral', $customer['person_type'] );
        $this->assertSame( 'ABC123456789', $customer['rfc_id'] );
        $this->assertSame( [ 'Empresa MX S.A. de C.V.' ], $customer['name'] );
        $this->assertSame( '601', $customer['fiscal_regime'] );
        $this->assertSame( 0, $customer['branch_office'] );
        $this->assertTrue( $customer['active'] );
        $this->assertSame( 'Calle 1 # 2-3', $customer['address']['address'] );
        $this->assertSame( '01000', $customer['address']['postal_code'] );
        $this->assertFalse( array_is_list( $customer['address'] ) );
        $this->assertSame( '3001234567', $customer['phones']['number'] );
        $this->assertFalse( array_is_list( $customer['phones'] ) );
        $this->assertSame( 'compras@empresa.test', $customer['contacts']['email'] );
        $this->assertFalse( array_is_list( $customer['contacts'] ) );
        $this->assertArrayNotHasKey( 'id_type', $customer );
        $this->assertArrayNotHasKey( 'identification', $customer );
        $this->assertArrayNotHasKey( 'fiscal_responsibilities', $customer );

        [ $invoice_url, $invoice_args ] = $captured['post'][2];
        $this->assertSame( 'https://api.siigo.mx/v1/invoices', $invoice_url );
        $this->assertSame( 'ltms_vendor_invoice_9001_7', $invoice_args['headers']['Idempotency-Key'] );
        $this->assertTrue( $invoice_args['sslverify'] );
        $invoice = json_decode( $invoice_args['body'], true );
        $this->assertSame( [ 'id' => 12 ], $invoice['document'] );
        $this->assertSame( [ 'rfc_id' => 'ABC123456789', 'branch_office' => 0 ], $invoice['customer'] );
        $this->assertSame( 34, $invoice['seller'] );
        $this->assertSame( 'G01', $invoice['use'] );
        $this->assertSame( [ 'send' => true ], $invoice['stamp'] );
        $this->assertSame( [ 'send' => true ], $invoice['mail'] );
        $this->assertCount( 1, $invoice['items'] );
        $this->assertArrayNotHasKey( 'taxes', $invoice['items'][0] );
        $this->assertSame( 750.0, (float) $invoice['items'][0]['price'] );
        $this->assertSame( 0, $invoice['items'][0]['discount'] );
        $this->assertSame( 'PUE', $invoice['payment']['method'] );
        $this->assertSame( 56, $invoice['payment']['conditions']['id'] );
        $this->assertSame( 1740.0, (float) $invoice['payment']['conditions']['value'] );
        $this->assertSame( gmdate( 'Y-m-d' ), $invoice['payment']['conditions']['due_date'] );
        $this->assertArrayNotHasKey( 'payments', $invoice );
        $this->assertArrayNotHasKey( 'date', $invoice );
        $this->assertArrayNotHasKey( 'number', $invoice );
    }

    public function test_siigo_mx_generic_buyer_and_existing_customer_are_supported(): void {
        $this->load_classes();
        $this->configure_siigo_mx( [
            'ltms_siigo_mx_cfdi_use'      => 'G03',
            'ltms_siigo_mx_fiscal_regime' => '601',
        ] );
        $this->stub_post_meta();
        $this->stub_http( [ 'ltms_country' => 'MX' ] );
        Functions\when( 'get_transient' )->justReturn( 'mx-token' );
        $captured = [ 'post' => [] ];
        Functions\when( 'wp_remote_post' )->alias( static function ( string $url, array $args ) use ( &$captured ): array {
            $captured['post'][] = [ $url, $args ];
            if ( str_ends_with( $url, '/customers' ) ) {
                return [
                    'code' => 400,
                    'body' => '{"Status":400,"Errors":[{"Code":"already_exists","Message":"El registro ya existe"}]}',
                ];
            }
            return [ 'code' => 201, 'body' => '{"id":"inv-mx-2"}' ];
        } );

        $result = \LTMS_Vendor_Invoicing_Generator::generate_siigo_invoice(
            7,
            $this->make_mx_order( false ),
            [ 'username' => 'vendor@siigo.test', 'key' => 'secret' ]
        );
        $this->assertTrue( $result['success'], $result['error'] ?? '' );
        $this->assertSame( 'inv-mx-2', $result['invoice_id'] );
        $this->assertCount( 2, $captured['post'] );

        [ $customer_url, $customer_args ] = $captured['post'][0];
        $this->assertSame( 'https://api.siigo.mx/v1/customers', $customer_url );
        $customer = json_decode( $customer_args['body'], true );
        $this->assertSame( 'Physical', $customer['person_type'] );
        $this->assertSame( 'XAXX010101000', $customer['rfc_id'] );
        $this->assertSame( [ 'Público', 'en General' ], $customer['name'] );
        $this->assertSame( '616', $customer['fiscal_regime'] );
        $this->assertSame( 'Domicilio no especificado', $customer['address']['address'] );
        $this->assertArrayNotHasKey( 'postal_code', $customer['address'] );
        $this->assertArrayNotHasKey( 'contacts', $customer );
        $this->assertArrayNotHasKey( 'phones', $customer );
        $customer_json = $customer_args['body'];
        $this->assertStringNotContainsString( 'compras@empresa.test', $customer_json );
        $this->assertStringNotContainsString( '3001234567', $customer_json );
        $this->assertStringNotContainsString( 'Calle 1', $customer_json );

        [ $invoice_url, $invoice_args ] = $captured['post'][1];
        $this->assertSame( 'https://api.siigo.mx/v1/invoices', $invoice_url );
        $invoice = json_decode( $invoice_args['body'], true );
        $this->assertSame( 'XAXX010101000', $invoice['customer']['rfc_id'] );
        $this->assertSame( 'S01', $invoice['use'] );
        $this->assertSame( [ 'send' => false ], $invoice['mail'] );
        $this->assertSame( 1740.0, (float) $invoice['payment']['conditions']['value'] );
    }

    public function test_siigo_mx_settings_validate_explicitly_and_fail_before_http(): void {
        $this->load_classes();
        $this->stub_post_meta();
        $buyer = [ 'cfdi_usage' => '', 'tax_regime' => '' ];
        $cases = [
            'application id inválido' => [ [ 'ltms_siigo_mx_application_id' => 'bad app' ], 'ltms_siigo_mx_application_id' ],
            'documento faltante'      => [ [ 'ltms_siigo_mx_document_id' => '0' ], 'ltms_siigo_mx_document_id' ],
            'vendedor faltante'       => [ [ 'ltms_siigo_mx_seller_id' => '0' ], 'ltms_siigo_mx_seller_id' ],
            'uso CFDI faltante'       => [ [ 'ltms_siigo_mx_cfdi_use' => '' ], 'ltms_siigo_mx_cfdi_use' ],
            'método inválido'         => [ [ 'ltms_siigo_mx_payment_method' => 'XYZ' ], 'ltms_siigo_mx_payment_method' ],
            'condición faltante'      => [ [ 'ltms_siigo_mx_payment_condition_id' => '0' ], 'ltms_siigo_mx_payment_condition_id' ],
            'régimen inválido'        => [ [ 'ltms_siigo_mx_fiscal_regime' => 'ABC' ], 'ltms_siigo_mx_fiscal_regime' ],
        ];
        foreach ( $cases as $label => [ $overrides, $needle ] ) {
            $this->configure_siigo_mx( $overrides );
            try {
                $this->invoke_private( 'LTMS_Vendor_Invoicing_Generator', 'siigo_mx_settings', [ $buyer ] );
                $this->fail( 'Se esperaba RuntimeException: ' . $label );
            } catch ( \RuntimeException $e ) {
                $this->assertStringContainsString( $needle, $e->getMessage(), $label );
            }
        }

        $this->configure_siigo_mx( [
            'ltms_siigo_mx_payment_method'    => 'PPD',
            'ltms_siigo_mx_payment_term_days' => '30',
        ] );
        $settings = $this->invoke_private( 'LTMS_Vendor_Invoicing_Generator', 'siigo_mx_settings', [
            [ 'cfdi_usage' => 'G01', 'tax_regime' => '601' ],
        ] );
        $this->assertSame( 'G01', $settings['cfdi_use'] );
        $this->assertSame( '601', $settings['fiscal_regime'] );
        $this->assertSame( 'PPD', $settings['payment_method'] );
        $this->assertSame( 30, $settings['payment_term_days'] );

        $this->configure_siigo_mx( [ 'ltms_siigo_mx_document_id' => '0' ] );
        $this->stub_http( [ 'ltms_country' => 'MX' ] );
        $calls = 0;
        Functions\when( 'wp_remote_post' )->alias( static function () use ( &$calls ): array {
            $calls++;
            return [ 'code' => 200, 'body' => '{}' ];
        } );
        $result = \LTMS_Vendor_Invoicing_Generator::generate_siigo_invoice(
            7,
            $this->make_mx_order(),
            [ 'username' => 'vendor@siigo.test', 'key' => 'secret' ]
        );
        $this->assertFalse( $result['success'] );
        $this->assertStringContainsString( 'ltms_siigo_mx_document_id', $result['error'] );
        $this->assertSame( 0, $calls );
    }

    public function test_siigo_mx_border_zone_exempt_tax_and_ppd_due_date(): void {
        $this->load_classes();
        $this->configure_siigo_mx( [
            'ltms_siigo_mx_payment_method'    => 'PPD',
            'ltms_siigo_mx_payment_term_days' => '30',
        ] );
        $this->stub_post_meta();
        $this->stub_http( [
            'ltms_country'              => 'MX',
            'ltms_is_border_north_zone' => 'yes',
        ] );
        $order = $this->make_mx_order();
        $total = $this->invoke_private( 'LTMS_Vendor_Invoicing_Generator', 'calculate_siigo_mx_vendor_total', [ 7, $order ] );
        $this->assertSame( 1620.0, $total );

        $buyer    = $this->invoke_private( 'LTMS_Vendor_Invoicing_Generator', 'build_buyer_payload', [ $order, 'MX' ] );
        $settings = $this->invoke_private( 'LTMS_Vendor_Invoicing_Generator', 'siigo_mx_settings', [ $buyer ] );
        $payload  = $this->invoke_private(
            'LTMS_Vendor_Invoicing_Generator',
            'build_siigo_mx_invoice_payload',
            [ 7, $order, $buyer, [ [ 'code' => 'V-101' ] ], $settings, $total ]
        );
        $this->assertSame( 'PPD', $payload['payment']['method'] );
        $this->assertSame( 1620.0, (float) $payload['payment']['conditions']['value'] );
        $this->assertSame( gmdate( 'Y-m-d', strtotime( '+30 days' ) ), $payload['payment']['conditions']['due_date'] );

        Functions\when( 'get_post_meta' )->alias( static function ( int $pid, string $key, bool $single = false ) {
            return $key === '_ltms_vendor_id' ? '7' : 'medicine';
        } );
        $exempt = $this->make_mx_order( false );
        $exempt->order_items = [ new VendorInvoiceTestItem( 101, 'Medicamento', 1, 100.0, 100.0, 0.0 ) ];
        $exempt_total = $this->invoke_private( 'LTMS_Vendor_Invoicing_Generator', 'calculate_siigo_mx_vendor_total', [ 7, $exempt ] );
        $this->assertSame( 100.0, $exempt_total );
    }

    public function test_siigo_mx_connection_test_and_ajax_route_by_vendor_country(): void {
        $this->load_classes();
        $this->configure_siigo_mx();
        $this->stub_http();
        $captured = [];
        Functions\when( 'wp_remote_post' )->alias( static function ( string $url, array $args ) use ( &$captured ): array {
            $captured[] = [ $url, $args ];
            return [ 'code' => 200, 'body' => '{"access_token":"tok"}' ];
        } );

        $mx = $this->invoke_private( 'LTMS_Vendor_Invoicing_Settings', 'test_siigo', [ 'vendor@siigo.test', 'secret', 'MX' ] );
        $this->assertTrue( $mx['success'] );
        $this->assertSame( 'https://api.siigo.mx/auth', $captured[0][0] );
        $this->assertSame( 'LTMSTEST', $captured[0][1]['headers']['SiigoAPI-Application-Id'] );
        $this->assertArrayNotHasKey( 'Partner-Id', $captured[0][1]['headers'] );
        $this->assertTrue( $captured[0][1]['sslverify'] );

        $co = $this->invoke_private( 'LTMS_Vendor_Invoicing_Settings', 'test_siigo', [ 'vendor@siigo.test', 'secret', 'CO' ] );
        $this->assertTrue( $co['success'] );
        $this->assertSame( 'https://api.siigo.com/auth/token-b2b/v1', $captured[1][0] );
        $this->assertSame( 'ltms', $captured[1][1]['headers']['Partner-Id'] );
        $this->assertArrayNotHasKey( 'SiigoAPI-Application-Id', $captured[1][1]['headers'] );

        $GLOBALS['__ltms_current_uid'] = 42;
        $meta = [
            'ltms_vendor_invoice_provider' => 'siigo',
            'ltms_vendor_siigo_username'   => \LTMS_Core_Security::encrypt( 'vendor@siigo.test' ),
            'ltms_vendor_siigo_key'        => \LTMS_Core_Security::encrypt( 'secret' ),
            'ltms_country'                 => 'MX',
        ];
        Functions\stubs( [
            'check_ajax_referer'               => true,
            'is_user_logged_in'                => true,
            'user_can'                         => true,
            'get_userdata'                     => static fn( int $id ) => (object) [ 'ID' => $id, 'roles' => [ 'ltms_vendor' ] ],
            'get_user_meta'                    => static fn( int $id, string $key, bool $single = false ) => $meta[ $key ] ?? '',
            'wp_remote_retrieve_response_code' => static fn( array $r ): int => (int) ( $r['code'] ?? 200 ),
            'wp_remote_retrieve_body'          => static fn( array $r ): string => (string) ( $r['body'] ?? '' ),
            'is_wp_error'                      => false,
        ] );
        Functions\when( 'wp_send_json_success' )->alias( static function ( $data = null ) {
            throw new \RuntimeException( 'OK' );
        } );
        Functions\when( 'wp_send_json_error' )->alias( static function ( $data = null, int $status = 200 ) {
            throw new \RuntimeException( 'ERR:' . $status . ':' . ( is_array( $data ) ? ( $data['message'] ?? '' ) : (string) $data ) );
        } );
        try {
            \LTMS_Vendor_Invoicing_Settings::ajax_test_connection();
            $this->fail( 'Se esperaba wp_send_json_success' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'OK', $e->getMessage() );
        }
        $this->assertCount( 3, $captured );
        $this->assertSame( 'https://api.siigo.mx/auth', $captured[2][0] );
        $this->assertSame( 'LTMSTEST', $captured[2][1]['headers']['SiigoAPI-Application-Id'] );
    }

    public function test_checkout_nit_dv_and_mx_validations(): void {
        $this->load_classes();
        $class = 'LTMS_Frontend_Checkout_Optional_Invoice_Fields';
        $self  = $this;
        $valid = static fn( string $id ): bool => (bool) $self->invoke_private( $class, 'is_valid_colombian_tax_id', [ $id ] );
        $this->assertTrue( $valid( '890.900.608-9' ) );
        $this->assertTrue( $valid( '900.123.456-8' ) );
        $this->assertFalse( $valid( '890.900.608-3' ) );
        $this->assertFalse( $valid( '900.123.456-7' ) );
        $this->assertTrue( $valid( '123456' ) );
        $this->assertFalse( $valid( 'abc' ) );

        $cp = static fn( string $v, float $total ): bool => (bool) $self->invoke_private( $class, 'is_valid_mx_fiscal_cp', [ $v, $total ] );
        $this->assertTrue( $cp( '', 1500.0 ) );
        $this->assertFalse( $cp( '', 2500.0 ) );
        $this->assertTrue( $cp( '01000', 2500.0 ) );
        $this->assertFalse( $cp( '1000', 1500.0 ) );
        $this->assertCount( 22, $class::MX_CFDI_USAGE_CODES );
        $this->assertCount( 20, $class::MX_TAX_REGIME_CODES );
    }

    public function test_js_and_minified_assets_are_in_sync(): void {
        $root = $this->root_path() . '/assets/js/';
        $dash = file_get_contents( $root . 'ltms-dashboard.js' );
        $dash_min = file_get_contents( $root . 'ltms-dashboard.min.js' );
        $settings = file_get_contents( $root . 'ltms-settings.js' );
        $settings_min = file_get_contents( $root . 'ltms-settings.min.js' );

        $this->assertStringNotContainsString( 'ltmsDashboard.ajaxUrl', $dash );
        $this->assertStringNotContainsString( 'ltmsDashboard.ajaxUrl', $dash_min );
        $this->assertStringContainsString( 'ltmsDashboard.ajax_url', $dash_min );
        $this->assertStringContainsString( 'xhr.responseJSON.data.message', $dash );
        $this->assertStringContainsString( 'responseJSON.data.message', $dash_min );
        $this->assertStringContainsString( 'can_invoice', $dash );
        $this->assertStringContainsString( 'can_invoice', $dash_min );
        $this->assertStringContainsString( 'xhr.responseJSON.data.message', $settings );
        $this->assertSame( 2, substr_count( $settings_min, 'arguments[0].responseJSON.data.message' ) );
    }

    public function test_dashboard_and_settings_view_pii_and_order_guards(): void {
        $root = $this->root_path() . '/includes/frontend/';
        $logic = file_get_contents( $root . 'class-ltms-dashboard-logic.php' );
        $view  = file_get_contents( $root . 'views/view-settings.php' );

        $detail_start = strpos( $logic, 'function ajax_get_order_detail' );
        $detail_end   = strpos( $logic, 'function get_allowed_status_transitions', $detail_start );
        $detail       = substr( $logic, $detail_start, $detail_end - $detail_start );
        $null_pos     = strpos( $detail, 'if ( ! $order )' );
        $meta_pos     = strpos( $detail, "get_meta( '_ltms_vendor_id' )" );
        $this->assertNotFalse( $null_pos );
        $this->assertNotFalse( $meta_pos );
        $this->assertLessThan( $meta_pos, $null_pos );

        // FUERA-DE-ALCANCE-DASH-001 (P2) FIX: null-check antes de get_meta() también
        // en ajax_update_order_status.
        $update_start = strpos( $logic, 'function ajax_update_order_status' );
        $update_end   = strpos( $logic, 'function get_wallet_transactions', $update_start );
        $update       = substr( $logic, $update_start, $update_end - $update_start );
        $update_null  = strpos( $update, 'if ( ! $order )' );
        $update_meta  = strpos( $update, "get_meta( '_ltms_vendor_id' )" );
        $this->assertNotFalse( $update_null );
        $this->assertNotFalse( $update_meta );
        $this->assertLessThan( $update_meta, $update_null );
        $this->assertStringContainsString( "'can_invoice'          => \$has_vendor_items", $logic );
        $this->assertStringContainsString( 'LTMS_Vendor_Invoicing_Generator::is_vendor_item', $logic );
        $this->assertStringContainsString( 'LTMS_Vendor_Invoicing_Settings::get_siigo_username', $view );
        $this->assertStringNotContainsString( "get_user_meta( \$vendor_id, 'ltms_vendor_siigo_username'", $view );
    }
}
