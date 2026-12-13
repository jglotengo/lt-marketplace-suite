<?php
/**
 * Envios99ApiTest — 99ENVIOS-B2B-SUBCLIENTS-2026-12-12.
 * Comercio único, HMAC compartido y una API key por vendedor.
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class Envios99WpdbStub {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $rows = [];
    public array $queries = [];
    public array $cache = [];
    public bool $fail_next_update = false;

    public function prepare( string $query, mixed ...$args ): string {
        $index = 0;
        return (string) preg_replace_callback(
            '/%[sdFf]/',
            static function ( array $matches ) use ( $args, &$index ): string {
                $arg = $args[ $index++ ] ?? '';
                return is_int( $arg ) || is_float( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            },
            $query
        );
    }
    public function get_charset_collate(): string { return 'utf8mb4'; }
    public function get_var( mixed $query = null ): mixed {
        $query = (string) $query;
        $this->queries[] = $query;
        if ( str_contains( $query, 'lt_aveonline_cities' ) ) {
            return '11001000';
        }
        if ( str_contains( $query, 'SELECT vendor_id' ) && str_contains( $query, 'member_user_id' ) ) {
            foreach ( $this->rows as $row ) {
                if ( $row->status === 'active' && $row->member_user_id !== '' && str_contains( $query, "'" . $row->member_user_id . "'" ) ) {
                    return $row->vendor_id;
                }
            }
            return null;
        }
        if ( preg_match( '/vendor_id = (\d+)/', $query, $matches ) ) {
            $vendor_id = (int) $matches[1];
            foreach ( $this->rows as $row ) {
                if ( $row->vendor_id === $vendor_id ) {
                    return $row->id;
                }
            }
        }
        return null;
    }
    public function get_row( mixed $query = null, string $output = OBJECT ): mixed {
        $query = (string) $query;
        $this->queries[] = $query;
        if ( str_contains( $query, 'lt_99envios_connections' ) && preg_match( '/vendor_id = (\d+)/', $query, $matches ) ) {
            $vendor_id = (int) $matches[1];
            foreach ( $this->rows as $row ) {
                $status_matches = ! str_contains( $query, "status = 'active'" ) || $row->status === 'active';
                if ( $row->vendor_id === $vendor_id && $status_matches ) {
                    return $row;
                }
            }
        }
        if ( str_contains( $query, 'lt_shipping_quotes_cache' ) && preg_match( "/cache_key = '([a-f0-9]+)'/", $query, $matches ) ) {
            $cached = $this->cache[ $matches[1] ] ?? null;
            return $cached ? (object) [ 'quote_data' => $cached['quote_data'] ] : null;
        }
        return null;
    }
    public function insert( string $table, array $data, mixed $formats = null ): int {
        if ( ! str_contains( $table, 'lt_99envios_connections' ) ) {
            return 1;
        }
        $this->insert_id++;
        $data['id'] = $this->insert_id;
        $this->rows[] = (object) array_merge( [
            'member_user_id' => '', 'api_key_id' => '', 'api_key' => '', 'branch_id' => '',
            'environment' => 'sandbox', 'status' => 'pending', 'last_error' => null,
            'last_rotated_at' => null, 'created_at' => '2026-12-12 00:00:00', 'updated_at' => '2026-12-12 00:00:00',
        ], $data );
        return 1;
    }
    public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int|bool {
        if ( $this->fail_next_update ) {
            $this->fail_next_update = false;
            return false;
        }
        foreach ( $this->rows as $row ) {
            if ( isset( $where['id'] ) && $row->id === (int) $where['id'] ) {
                foreach ( $data as $key => $value ) { $row->$key = $value; }
            }
            if ( isset( $where['vendor_id'] ) && $row->vendor_id === (int) $where['vendor_id'] ) {
                foreach ( $data as $key => $value ) { $row->$key = $value; }
            }
        }
        return 1;
    }
    public function replace( string $table, array $data, mixed $formats = null ): int {
        $this->cache[ $data['cache_key'] ] = $data;
        return 1;
    }
}

final class Envios99ApiTest extends LTMS_Unit_Test_Case {
    private Envios99WpdbStub $db;
    private object $original_wpdb;

    protected function setUp(): void {
        parent::setUp();
        require_once dirname( __DIR__, 2 ) . '/includes/api/class-ltms-api-99envios.php';
        require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-99envios-connections.php';
        require_once dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-99envios-onboarding.php';
        require_once __DIR__ . '/../stubs/wc-shipping-method-stub.php';
        require_once dirname( __DIR__, 2 ) . '/includes/shipping/class-ltms-shipping-method-99envios.php';
        require_once dirname( __DIR__, 2 ) . '/includes/shipping/class-ltms-shipping-parallel-quoter.php';
        $this->original_wpdb = $GLOBALS['wpdb'];
        $this->db = new Envios99WpdbStub();
        $GLOBALS['wpdb'] = $this->db;
        Functions\stubs( [
            'is_wp_error' => false,
            'get_transient' => false,
            'wp_remote_retrieve_response_code' => 200,
            'sanitize_key' => static fn( string $key ): string => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', $key ) ),
            'sanitize_email' => static fn( string $email ): string => trim( $email ),
        ] );
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = $this->original_wpdb;
        parent::tearDown();
    }

    private function client(): \LTMS_Api_99Envios {
        return new \LTMS_Api_99Envios( [
            'api_key' => 'commerce-key', 'hmac_secret' => 'shared-secret', 'environment' => 'sandbox',
        ] );
    }

    private function configure_commerce( string $environment = 'sandbox' ): void {
        \LTMS_Core_Config::set( 'ltms_99envios_api_key', 'commerce-key' );
        \LTMS_Core_Config::set( 'ltms_99envios_hmac_secret', 'shared-secret' );
        \LTMS_Core_Config::set( 'ltms_99envios_environment', $environment );
    }

    private function activate_vendor( string $environment = 'sandbox' ): void {
        \LTMS_Business_99Envios_Connections::activate( 7, 'member-7', 'key-id-7', [
            'api_key' => 'vendor-key-7', 'environment' => $environment,
        ] );
    }

    private function capture_response( array $response, array &$calls ): void {
        $this->capture_response_queue( [ $response ], $calls );
    }

    private function capture_response_queue( array $responses, array &$calls ): void {
        Functions\when( 'wp_remote_request' )->alias(
            static function ( string $url, array $args ) use ( &$calls, &$responses ): array {
                $calls[] = [ $url, $args ];
                $response = array_shift( $responses ) ?? [ 'success' => false, 'message' => 'Missing stub response' ];
                return [ 'body' => wp_json_encode( $response ) ];
            }
        );
        Functions\when( 'wp_remote_retrieve_body' )->alias(
            static fn( array $raw ): string => $raw['body']
        );
    }

    private function stub_vendor_profile(): void {
        Functions\when( 'get_userdata' )->alias( static function ( int $id ): object {
            return (object) [
                'ID' => $id,
                'user_email' => 'vendor7@example.com',
                'display_name' => 'Tienda Siete',
                'user_login' => 'tienda-siete',
            ];
        } );
        Functions\when( 'get_user_meta' )->alias(
            static fn( int $id, string $key, bool $single = false ): mixed => [
                'ltms_store_name' => 'Tienda Siete',
                'ltms_store_phone' => '3001234567',
                '_ltms_99envios_branch_id' => 'branch-7',
            ][ $key ] ?? ''
        );
    }

    public function test_hmac_signature_uses_exact_path_and_excludes_query(): void {
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [] ], $calls );
        $this->client()->get_branches();
        [$url, $args] = $calls[0];
        $timestamp = $args['headers']['X-Timestamp'];
        $expected = hash_hmac( 'sha256', $timestamp . '.GET./api/dev/v1/branches.', 'shared-secret' );
        $this->assertSame( $expected, $args['headers']['X-Signature'] );
        $this->assertSame( 'sandbox', $args['headers']['X-Environment'] );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/branches', $url );
    }

    public function test_query_string_is_transport_only_and_never_enters_hmac_path(): void {
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [] ], $calls );
        $client = $this->client();
        $request = new \ReflectionMethod( $client, 'signed_request' );
        $request->setAccessible( true );
        $request->invoke( $client, 'GET', '/quotes', null, [ 'page' => 2, 'page_size' => 50 ] );
        [$url, $args] = $calls[0];
        $timestamp = $args['headers']['X-Timestamp'];
        $expected = hash_hmac( 'sha256', $timestamp . '.GET./api/dev/v1/quotes.', 'shared-secret' );
        $this->assertSame( $expected, $args['headers']['X-Signature'] );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/quotes?page=2&page_size=50', $url );
        $this->assertArrayNotHasKey( 'body', $args );
    }

    public function test_quote_signature_uses_unmodified_raw_json_body(): void {
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [] ], $calls );
        $this->client()->get_rates( [ 'carrier_code' => 'all', 'declared_value' => 75000 ] );
        [$url, $args] = $calls[0];
        $body = $args['body'];
        $timestamp = $args['headers']['X-Timestamp'];
        $expected = hash_hmac( 'sha256', $timestamp . '.POST./api/dev/v1/quotes.' . $body, 'shared-secret' );
        $this->assertSame( $expected, $args['headers']['X-Signature'] );
        $this->assertSame( 'application/json', $args['headers']['Content-Type'] );
    }

    public function test_team_member_endpoints_use_commerce_key_and_shared_secret(): void {
        $calls = [];
        $this->capture_response_queue( [
            [ 'success' => true, 'data' => [ 'user_id' => 'member-7' ] ],
            [ 'success' => true, 'data' => [ 'id' => 'key-id-7', 'api_key' => 'vendor-key-7' ] ],
        ], $calls );
        $client = $this->client();
        $client->create_team_member( 'vendor7@example.com', 'Tienda Siete', '3001234567', 'branch-7' );
        $client->create_team_member_api_key( 'member-7', 'LTMS vendor 7 - sandbox' );
        $this->assertCount( 2, $calls );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members', $calls[0][0] );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members/member-7/api-keys', $calls[1][0] );
        $member_body = json_decode( $calls[0][1]['body'], true );
        $this->assertSame( 'vendor7@example.com', $member_body['email'] );
        $this->assertSame( 'branch-7', $member_body['branch_id'] );
        $this->assertFalse( $member_body['send_credentials_email'] );
        $this->assertSame( 'commerce-key', $calls[0][1]['headers']['X-API-Key'] );
        $this->assertSame( 'commerce-key', $calls[1][1]['headers']['X-API-Key'] );
    }

    public function test_commerce_credentials_are_decrypted_when_loaded_from_config(): void {
        \LTMS_Core_Config::set( 'ltms_99envios_api_key', \LTMS_Core_Security::encrypt( 'commerce-key' ) );
        \LTMS_Core_Config::set( 'ltms_99envios_hmac_secret', \LTMS_Core_Security::encrypt( 'shared-secret' ) );
        $client = new \LTMS_Api_99Envios();
        $api_key = new \ReflectionProperty( \LTMS_Api_99Envios::class, 'api_key' );
        $api_key->setAccessible( true );
        $secret = new \ReflectionProperty( \LTMS_Api_99Envios::class, 'hmac_secret' );
        $secret->setAccessible( true );
        $this->assertSame( 'commerce-key', $api_key->getValue( $client ) );
        $this->assertSame( 'shared-secret', $secret->getValue( $client ) );
    }

    public function test_connection_schema_enforces_vendor_isolation(): void {
        $captured = '';
        Functions\when( 'dbDelta' )->alias( static function( string $sql ) use ( &$captured ): array {
            $captured = $sql;
            return [];
        } );
        \LTMS_Business_99Envios_Connections::create_table();
        $this->assertStringContainsString( 'UNIQUE KEY udx_vendor (vendor_id)', $captured );
        $this->assertStringContainsString( 'KEY idx_member (member_user_id)', $captured );
        $this->assertStringContainsString( 'KEY idx_api_key (api_key_id)', $captured );
        $this->assertStringNotContainsString( 'hmac_secret', $captured );
        $this->assertStringNotContainsString( 'enterprise', $captured );
    }

    public function test_activate_fails_when_connection_update_fails(): void {
        \LTMS_Business_99Envios_Connections::save_member( 7, 'member-7' );
        $this->db->fail_next_update = true;
        $this->expectException( \RuntimeException::class );
        \LTMS_Business_99Envios_Connections::activate( 7, 'member-7', 'key-id-7', [ 'api_key' => 'vendor-key-7' ] );
    }

    public function test_provision_creates_member_and_key_with_encrypted_persistence(): void {
        $this->configure_commerce( 'production' );
        $this->stub_vendor_profile();
        $calls = [];
        $this->capture_response_queue( [
            [ 'success' => true, 'data' => [ 'user_id' => 'member-7' ] ],
            [ 'success' => true, 'data' => [ 'id' => 'key-id-7', 'api_key' => 'vendor-key-7' ] ],
        ], $calls );
        $state = \LTMS_Business_99Envios_Onboarding::provision( 7 );
        $this->assertSame( 'active', $state['status'] );
        $this->assertSame( 'member-7', $state['member_user_id'] );
        $this->assertSame( 'branch-7', $state['branch_id'] );
        $credentials = \LTMS_Business_99Envios_Connections::get_credentials( 7 );
        $this->assertSame( 'vendor-key-7', $credentials['api_key'] );
        $this->assertSame( 'production', $credentials['environment'] );
        $this->assertStringStartsWith( 'v2:', $this->db->rows[0]->api_key );
        $this->assertArrayNotHasKey( 'hmac_secret', (array) $this->db->rows[0] );
        $this->assertCount( 2, $calls );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members', $calls[0][0] );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members/member-7/api-keys', $calls[1][0] );
        $this->assertSame( 'production', $calls[0][1]['headers']['X-Environment'] );
    }

    public function test_provision_retry_does_not_duplicate_existing_member(): void {
        $this->configure_commerce();
        \LTMS_Business_99Envios_Connections::save_member( 7, 'member-7', 'branch-7' );
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [ 'id' => 'key-id-7', 'api_key' => 'vendor-key-7' ] ], $calls );
        $state = \LTMS_Business_99Envios_Onboarding::provision( 7 );
        $this->assertSame( 'simulated', $state['status'] );
        $this->assertSame( '', $this->db->rows[0]->api_key, 'Sandbox no debe persistir una key simulada que no autentica peticiones.' );
        $this->assertCount( 1, $calls );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members/member-7/api-keys', $calls[0][0] );
    }

    public function test_production_provision_does_not_reuse_sandbox_member(): void {
        $this->configure_commerce( 'production' );
        \LTMS_Business_99Envios_Connections::save_simulation( 7, 'member-simulated', 'branch-7' );
        $this->stub_vendor_profile();
        $calls = [];
        $this->capture_response_queue( [
            [ 'success' => true, 'data' => [ 'user_id' => 'member-real' ] ],
            [ 'success' => true, 'data' => [ 'id' => 'key-id-real', 'api_key' => 'vendor-key-real' ] ],
        ], $calls );
        $state = \LTMS_Business_99Envios_Onboarding::provision( 7 );
        $this->assertSame( 'active', $state['status'] );
        $this->assertSame( 'member-real', $state['member_user_id'] );
        $this->assertSame( 'vendor-key-real', \LTMS_Business_99Envios_Connections::get_credentials( 7 )['api_key'] );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members', $calls[0][0] );
        $this->assertCount( 2, $calls );
    }

    public function test_reconnect_reactivates_member_and_issues_new_key(): void {
        $this->configure_commerce( 'production' );
        $this->activate_vendor( 'production' );
        \LTMS_Business_99Envios_Connections::mark_disconnected( 7 );
        $calls = [];
        $this->capture_response_queue( [
            [ 'success' => true, 'data' => [ 'is_active' => true ] ],
            [ 'success' => true, 'data' => [ 'id' => 'key-id-new', 'api_key' => 'vendor-key-new' ] ],
        ], $calls );
        $state = \LTMS_Business_99Envios_Onboarding::provision( 7 );
        $this->assertSame( 'active', $state['status'] );
        $this->assertSame( 'key-id-new', $state['api_key_id'] );
        $this->assertSame( 'vendor-key-new', \LTMS_Business_99Envios_Connections::get_credentials( 7 )['api_key'] );
        $this->assertSame( 'PATCH', $calls[0][1]['method'] );
        $this->assertTrue( json_decode( $calls[0][1]['body'], true )['is_active'] );
        $this->assertSame( 'POST', $calls[1][1]['method'] );
    }

    public function test_failed_key_persistence_revokes_new_remote_key(): void {
        $this->configure_commerce( 'production' );
        \LTMS_Business_99Envios_Connections::save_member( 7, 'member-7', 'branch-7', 'production' );
        $this->db->fail_next_update = true;
        $calls = [];
        $this->capture_response_queue( [
            [ 'success' => true, 'data' => [ 'id' => 'key-id-7', 'api_key' => 'vendor-key-7' ] ],
            [ 'success' => true, 'data' => [] ],
        ], $calls );
        try {
            \LTMS_Business_99Envios_Onboarding::provision( 7 );
            $this->fail( 'El fallo local debía propagarse.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringContainsString( 'No se pudo activar', $e->getMessage() );
        }
        $this->assertCount( 2, $calls );
        $this->assertSame( 'DELETE', $calls[1][1]['method'] );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members/member-7/api-keys/key-id-7', $calls[1][0] );
        $this->assertSame( 'pending', \LTMS_Business_99Envios_Connections::get_state( 7 )['status'] );
    }

    public function test_rotation_preserves_member_and_replaces_encrypted_key(): void {
        $this->configure_commerce();
        $this->activate_vendor();
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [ 'api_key' => 'vendor-key-new' ] ], $calls );
        $state = \LTMS_Business_99Envios_Onboarding::rotate( 7 );
        $this->assertSame( 'member-7', $state['member_user_id'] );
        $this->assertSame( 'key-id-7', $state['api_key_id'] );
        $this->assertSame( 'vendor-key-new', \LTMS_Business_99Envios_Connections::get_credentials( 7 )['api_key'] );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members/member-7/api-keys/key-id-7/regenerate', $calls[0][0] );
        $this->assertSame( 'POST', $calls[0][1]['method'] );
        $this->assertStringStartsWith( 'v2:', $this->db->rows[0]->api_key );
    }

    public function test_disconnect_failure_preserves_active_local_credentials(): void {
        $this->configure_commerce();
        $this->activate_vendor();
        $calls = [];
        $this->capture_response( [ 'success' => false, 'message' => 'Remote unavailable' ], $calls );
        try {
            \LTMS_Business_99Envios_Onboarding::disconnect( 7 );
            $this->fail( 'La desactivación debía fallar cuando 99Envíos la rechaza.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringContainsString( 'Remote unavailable', $e->getMessage() );
        }
        $this->assertSame( 'active', \LTMS_Business_99Envios_Connections::get_state( 7 )['status'] );
        $this->assertSame( 'vendor-key-7', \LTMS_Business_99Envios_Connections::get_credentials( 7 )['api_key'] );
    }

    public function test_disconnect_deactivates_member_before_purging_credentials(): void {
        $this->configure_commerce();
        $this->activate_vendor();
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [ 'is_active' => false ] ], $calls );
        $result = \LTMS_Business_99Envios_Onboarding::disconnect( 7 );
        $this->assertSame( 'disconnected', $result['status'] );
        $this->assertSame( 'PATCH', $calls[0][1]['method'] );
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/team-members/member-7', $calls[0][0] );
        $this->assertFalse( json_decode( $calls[0][1]['body'], true )['is_active'] );
        $this->assertSame( '', $this->db->rows[0]->api_key );
    }

    public function test_ajax_provision_checks_nonce_and_rejects_anonymous_users(): void {
        $nonce_action = '';
        $status = 0;
        $GLOBALS['__ltms_current_uid'] = 0;
        Functions\when( 'check_ajax_referer' )->alias(
            static function ( string $action, string $field ) use ( &$nonce_action ): bool {
                $nonce_action = $action . ':' . $field;
                return true;
            }
        );
        Functions\when( 'wp_send_json_error' )->alias(
            static function ( array $payload, int $code ) use ( &$status ): void {
                $status = $code;
                throw new \RuntimeException( (string) $payload['message'] );
            }
        );
        try {
            \LTMS_Business_99Envios_Onboarding::ajax_provision();
            $this->fail( 'Un usuario anónimo no debe crear sub-clientes.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringContainsString( 'vendedor', $e->getMessage() );
        } finally {
            unset( $GLOBALS['__ltms_current_uid'] );
        }
        $this->assertSame( 'ltms_99envios_nonce:nonce', $nonce_action );
        $this->assertSame( 403, $status );
        $this->assertSame( [], $this->db->rows );
    }

    private function package( int $second_vendor = 0 ): array {
        $items = [ $this->line_item( 20, 'Producto A', 2, 50000.0, 1.5 ) ];
        if ( $second_vendor > 0 ) {
            $items[] = $this->line_item( 21, 'Producto B', 1, 25000.0, 1.0 );
        }
        return [
            'contents' => $items,
            'destination' => [
                'city' => 'BOGOTA(CUNDINAMARCA)', 'first_name' => 'Laura', 'last_name' => 'Gómez',
                'phone' => '3001234567', 'address_1' => 'Calle 85 # 15-30', 'address_2' => 'Apto 401', 'email' => 'laura@example.com',
            ],
        ];
    }

    private function line_item( int $product_id, string $name, int $quantity, float $total, float $weight ): array {
        return [
            'product_id' => $product_id, 'name' => $name, 'quantity' => $quantity, 'line_total' => $total,
            'data' => new class( $product_id, $name, $weight ) {
                public function __construct( private int $id, private string $name, private float $weight ) {}
                public function get_id(): int { return $this->id; }
                public function get_name(): string { return $this->name; }
                public function get_weight(): float { return $this->weight; }
            },
        ];
    }

    public function test_quote_payload_uses_dane_items_and_declared_total(): void {
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $id, string $key ): mixed => '_ltms_vendor_id' === $key ? 7 : ''
        );
        Functions\when( 'get_post_field' )->justReturn( 0 );
        $quote = \LTMS_Shipping_Method_99Envios::build_quote_payload( $this->package() );
        $this->assertSame( 'all', $quote['carrier_code'] );
        $this->assertSame( '11001000', $quote['destination_city_code'] );
        $this->assertSame( 50000.0, $quote['declared_value'] );
        $this->assertSame( 25000.0, $quote['items'][0]['unit_price'] );
        $this->assertSame( 3.0, $quote['dimensions']['weight_kg'] );
        $this->assertFalse( $quote['applies_cod'] );
        $this->assertSame( 'NONE', $quote['insurance_type'] );
    }

    public function test_multi_vendor_package_is_rejected_and_single_vendor_quote_uses_subclient_key(): void {
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $id, string $key ): mixed => '_ltms_vendor_id' === $key ? ( 20 === $id ? 7 : 8 ) : ''
        );
        Functions\when( 'get_post_field' )->justReturn( 0 );
        $method = new \LTMS_Shipping_Method_99Envios();
        $this->assertSame( 0, \LTMS_Shipping_Method_99Envios::resolve_vendor_id( $this->package( 8 ) ) );

        $this->configure_commerce( 'production' );
        $this->activate_vendor( 'production' );
        \LTMS_Core_Config::set( 'ltms_99envios_enabled', 'yes' );
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [[
            'carrier' => 'Inter Rapidísimo', 'carrier_code' => 'interrapidisimo', 'total_value' => 17200.0, 'estimated_days' => 2,
        ]] ], $calls );
        $method->calculate_shipping( $this->package() );
        $rates = $method->get_rates_for_package( $this->package() );
        $this->assertCount( 1, $rates );
        $rate = reset( $rates );
        $this->assertSame( 17200.0, $rate->get_cost() );
        $this->assertSame( 7, $rate->get_meta_data()['ltms_99envios_vendor_id'] );
        $this->assertSame( 'vendor-key-7', $calls[0][1]['headers']['X-API-Key'] );
        $timestamp = $calls[0][1]['headers']['X-Timestamp'];
        $expected = hash_hmac( 'sha256', $timestamp . '.POST./api/dev/v1/quotes.' . $calls[0][1]['body'], 'shared-secret' );
        $this->assertSame( $expected, $calls[0][1]['headers']['X-Signature'] );
    }

    public function test_parallel_quoter_builds_signed_subclient_request_and_selects_cheapest_rate(): void {
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $id, string $key ): mixed => '_ltms_vendor_id' === $key ? 7 : ''
        );
        Functions\when( 'get_post_field' )->justReturn( 0 );
        $this->configure_commerce( 'production' );
        $this->activate_vendor( 'production' );
        \LTMS_Core_Config::set( 'ltms_99envios_enabled', 'yes' );
        $build = new \ReflectionMethod( \LTMS_Shipping_Parallel_Quoter::class, 'build_requests' );
        $build->setAccessible( true );
        $requests = $build->invoke( null, 3.0, $this->package()['destination'], 'CO', $this->package() );
        $this->assertArrayHasKey( '99envios', $requests );
        $options = $requests['99envios'];
        $this->assertSame( 'https://api.99envios.co/api/dev/v1/quotes', $options[CURLOPT_URL] );
        $headers = $options[CURLOPT_HTTPHEADER];
        $this->assertContains( 'X-API-Key: vendor-key-7', $headers );
        $timestamp = '';
        $signature = '';
        foreach ( $headers as $header ) {
            if ( str_starts_with( $header, 'X-Timestamp: ' ) ) $timestamp = substr( $header, 13 );
            if ( str_starts_with( $header, 'X-Signature: ' ) ) $signature = substr( $header, 13 );
        }
        $expected = hash_hmac( 'sha256', $timestamp . '.POST./api/dev/v1/quotes.' . $options[CURLOPT_POSTFIELDS], 'shared-secret' );
        $this->assertSame( $expected, $signature );

        $parse = new \ReflectionMethod( \LTMS_Shipping_Parallel_Quoter::class, 'parse_response' );
        $parse->setAccessible( true );
        $rate = $parse->invoke( null, '99envios', wp_json_encode( [ 'success' => true, 'data' => [
            [ 'carrier' => 'Costosa', 'total_value' => 20000, 'estimated_days' => 1 ],
            [ 'carrier' => 'Económica', 'total_value' => 15500, 'estimated_days' => 2 ],
        ] ] ), 200 );
        $this->assertSame( '99envios', $rate['provider'] );
        $this->assertSame( 15500.0, $rate['cost'] );
        $this->assertSame( 2, $rate['estimated_days'] );
    }

    public function test_parallel_quote_cache_is_invalidated_when_connection_changes(): void {
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $id, string $key ): mixed => '_ltms_vendor_id' === $key ? 7 : ''
        );
        Functions\when( 'get_post_field' )->justReturn( 0 );
        $this->configure_commerce();
        $this->activate_vendor();
        \LTMS_Core_Config::set( 'ltms_99envios_enabled', 'yes' );
        $cache = new \ReflectionMethod( \LTMS_Shipping_Parallel_Quoter::class, 'get_cache_key' );
        $cache->setAccessible( true );
        $active_key = $cache->invoke( null, $this->package() );
        \LTMS_Business_99Envios_Connections::mark_disconnected( 7 );
        $disconnected_key = $cache->invoke( null, $this->package() );
        $this->assertNotSame( $active_key, $disconnected_key );
        $build = new \ReflectionMethod( \LTMS_Shipping_Parallel_Quoter::class, 'build_requests' );
        $build->setAccessible( true );
        $requests = $build->invoke( null, 3.0, $this->package()['destination'], 'CO', $this->package() );
        $this->assertArrayNotHasKey( '99envios', $requests );
    }

    public function test_sandbox_simulation_quotes_with_commerce_key_not_fake_subclient_key(): void {
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $id, string $key ): mixed => '_ltms_vendor_id' === $key ? 7 : ''
        );
        Functions\when( 'get_post_field' )->justReturn( 0 );
        $this->configure_commerce();
        \LTMS_Business_99Envios_Connections::save_simulation( 7, 'member-simulated', 'branch-7' );
        \LTMS_Core_Config::set( 'ltms_99envios_enabled', 'yes' );
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [[
            'carrier' => 'Inter Rapidísimo', 'carrier_code' => 'interrapidisimo', 'total_value' => 15500.0,
        ]] ], $calls );
        $method = new \LTMS_Shipping_Method_99Envios();
        $method->calculate_shipping( $this->package() );
        $this->assertCount( 1, $method->get_rates_for_package( $this->package() ) );
        $this->assertSame( 'commerce-key', $calls[0][1]['headers']['X-API-Key'] );
        $this->assertSame( 'sandbox', $calls[0][1]['headers']['X-Environment'] );
        $this->assertSame( '', \LTMS_Business_99Envios_Connections::get_state( 7 )['api_key_id'] );
    }

    public function test_disabled_or_disconnected_connection_never_requests_rates(): void {
        Functions\when( 'get_post_meta' )->alias(
            static fn( int $id, string $key ): mixed => '_ltms_vendor_id' === $key ? 7 : ''
        );
        Functions\when( 'get_post_field' )->justReturn( 0 );
        $calls = [];
        $this->capture_response( [ 'success' => true, 'data' => [] ], $calls );
        $method = new \LTMS_Shipping_Method_99Envios();
        \LTMS_Core_Config::set( 'ltms_99envios_enabled', 'no' );
        $method->calculate_shipping( $this->package() );
        $this->assertSame( [], $method->get_rates_for_package( $this->package() ) );

        $this->activate_vendor();
        \LTMS_Business_99Envios_Connections::mark_disconnected( 7 );
        \LTMS_Core_Config::set( 'ltms_99envios_enabled', 'yes' );
        $method->calculate_shipping( $this->package() );
        $this->assertSame( [], $method->get_rates_for_package( $this->package() ) );
        $this->assertCount( 0, $calls );
    }
}
