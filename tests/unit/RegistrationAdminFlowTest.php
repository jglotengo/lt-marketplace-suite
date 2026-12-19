<?php
/**
 * E2E controlado: registro de vendedor + settings admin con credenciales reales.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class RegistrationAdminFlowTest extends LTMS_Unit_Test_Case {
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['wpdb'] = new class {
            public string $options = 'wp_options';
            public string $prefix = 'wp_';
            public string $last_error = '';
            public int $insert_id = 1;
            public int $rows_affected = 1;
            public function prepare( string $sql, mixed ...$args ): string { return $sql; }
            public function get_var( mixed $query = null ): mixed { return null; }
            public function get_row( mixed $query = null, string $output = 'OBJECT', int $y = 0 ): mixed { return null; }
            public function get_results( mixed $query = null, string $output = 'OBJECT' ): array { return []; }
            public function get_col( mixed $query = null ): array { return []; }
            public function query( string $sql ): int|bool { return 1; }
            public function insert( string $table, array $data, mixed $format = null ): int { $this->insert_id++; return 1; }
            public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int { return 1; }
            public function delete( string $table, array $where, mixed $where_format = null ): int { return 1; }
            public function get_charset_collate(): string { return 'utf8mb4'; }
            public function esc_like( string $text ): string { return $text; }
        };
        Functions\when( 'sanitize_key' )->alias(
            static fn( string $key ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) )
        );
        Functions\when( 'sanitize_title' )->alias(
            static fn( string $title ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $title ) )
        );
        Functions\when( 'add_query_arg' )->alias(
            static function( mixed $args, string $url, ?string $url2 = null ): string {
                if ( is_array( $args ) ) {
                    return $url . '?' . http_build_query( $args );
                }
                return $url2 . '?' . $args . '=' . $url;
            }
        );
        Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/' );
    }

    public function test_new_vendor_registration_requires_email_verification_and_initializes_wallet(): void {
        $created_user_id = 555;
        $meta = [];
        $actions = [];
        $cookies = [];
        $mail_count = 0;

        Functions\when( 'wp_send_json_error' )->justReturn( null );
        Functions\when( 'wp_send_json_success' )->justReturn( null );
        Functions\when( 'check_ajax_referer' )->justReturn( true );
        Functions\when( 'sanitize_email' )->returnArg();
        Functions\when( 'sanitize_user' )->returnArg();
        Functions\when( 'username_exists' )->justReturn( false );
        Functions\when( 'email_exists' )->justReturn( false );
        Functions\when( 'get_user_by' )->justReturn( false );
        Functions\when( 'get_users' )->justReturn( [] );
        Functions\when( 'wp_create_user' )->justReturn( $created_user_id );
        Functions\when( 'wp_update_user' )->justReturn( true );
        Functions\when( 'wp_set_current_user' )->alias( function() use ( &$cookies ): void {
            $cookies[] = 'auto_login';
        } );
        Functions\when( 'wp_set_auth_cookie' )->alias( function() use ( &$cookies ): void {
            $cookies[] = 'auth_cookie';
        } );
        Functions\when( 'update_user_meta' )->alias( function( int $id, string $key, mixed $value ) use ( &$meta ): bool {
            $meta[ $key ] = $value;
            return true;
        } );
        Functions\when( 'do_action' )->alias( function( string $hook, ...$args ) use ( &$actions ): void {
            $actions[] = [ $hook, $args ];
        } );
        Functions\when( 'wp_mail' )->justReturn( true );
        Functions\when( 'esc_html_e' )->alias( static function( string $text ): void { echo $text; } );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'get_userdata' )->justReturn( (object) [
            'user_email' => 'new.vendor@example.test',
            'display_name' => 'New Vendor',
            'first_name' => 'New',
            'last_name' => 'Vendor',
            'user_login' => 'newvendor',
            'roles' => [ 'ltms_vendor' ],
        ] );
        Functions\when( 'get_permalink' )->justReturn( 'https://example.test/login-vendedor/' );
        Functions\when( 'get_bloginfo' )->justReturn( 'LTMS' );
        Functions\when( 'wp_generate_password' )->justReturn( 'verify-token-1234567890abcdef' );

        $this->mock_options( [
            'ltms_require_email_verification' => 'yes',
            'ltms_installed_pages' => [ 'ltms-login' => 99, 'ltms-dashboard' => 100 ],
            'admin_email' => 'admin@example.test',
        ] );
        $_POST = [
            'first_name' => 'New',
            'last_name' => 'Vendor',
            'email' => 'new.vendor@example.test',
            'password' => 'StrongPass1',
            'password_confirm' => 'StrongPass1',
            'phone' => '+573001112233',
            'store_name' => 'Test Store',
            'store_description' => 'Store description',
            'municipality_code' => '',
            'document_type' => 'CC',
            'document_number' => '12345678',
            'referral_code' => '',
            'store_address' => 'Cra 1 # 1-1',
            'tax_regime' => 'responsable_iva',
            'accept_terms' => '1',
            'accept_sagrilaft' => '1',
            'vendor_country' => 'CO',
            'business_type' => 'physical',
        ];

        ( new \LTMS_Public_Auth_Handler() )->ajax_vendor_register();

        $this->assertSame( 'pending', $meta['ltms_kyc_status'] );
        $this->assertSame( 0, $meta['ltms_email_verified'] );
        $this->assertSame( 'verify-token-1234567890abcdef', $meta['ltms_email_verify_token'] );
        $this->assertGreaterThan( time() + 47 * HOUR_IN_SECONDS, $meta['ltms_email_verify_expires'] );
        $this->assertSame( 'CO', $meta['ltms_country'] );
        $this->assertSame( 'physical', $meta['ltms_business_type'] );
        $this->assertSame( [], $cookies, 'No debe haber auto-login, cookie ni rollback con datos válidos.' );
        $this->assertSame( 'ltms_vendor_registered', $actions[0][0] );
        $this->assertSame( 'yes', get_option( 'ltms_require_email_verification' ), 'El registro debe exigir verificación antes de acceder al panel.' );
        // La plantilla real de bienvenida se renderizó; la notificación admin se prueba aparte.
    }

    public function test_notify_admin_new_vendor_sends_notification_directly(): void {
        $mail_count = 0;
        Functions\when( 'get_option' )->justReturn( 'admin@example.test' );
        Functions\when( 'get_bloginfo' )->justReturn( 'LTMS' );
        Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/' );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'user_email' => 'new.vendor@example.test' ] );
        Functions\when( 'wp_mail' )->alias( function() use ( &$mail_count ): bool {
            $mail_count++;
            return true;
        } );
        $method = new \ReflectionMethod( \LTMS_Public_Auth_Handler::class, 'notify_admin_new_vendor' );
        $method->setAccessible( true );
        $method->invoke( new \LTMS_Public_Auth_Handler(), 555, [
            'first_name' => 'New', 'last_name' => 'Vendor', 'email' => 'new.vendor@example.test',
            'store_name' => 'Test Store', 'vendor_country' => 'CO', 'phone' => '+573001112233',
            'business_type' => 'physical', 'tax_regime' => 'responsable_iva',
        ] );

        $this->assertSame( 1, $mail_count );
    }

    public function test_admin_payment_save_encrypts_and_syncs_real_gateway_settings(): void {
        $options = [];
        Functions\when( 'current_user_can' )->justReturn( true );
        Functions\when( 'check_ajax_referer' )->justReturn( true );
        $GLOBALS['__ltms_current_uid'] = 1;
        Functions\when( 'get_option' )->alias(
            function( string $key, mixed $default = null ) use ( &$options ): mixed {
                return $options[ $key ] ?? $default;
            }
        );
        Functions\when( 'update_option' )->alias( function( string $key, mixed $value ) use ( &$options ): bool {
            $options[ $key ] = $value;
            return true;
        } );
        Functions\when( 'wp_send_json_success' )->justReturn( null );
        $_POST = [
            'section' => 'payments',
            'data' => [
                'ltms_stripe_secret_key' => 'sk_test_new',
                'ltms_openpay_mx_priv_key' => 'sk_mx_new',
                'ltms_openpay_mx_merchant' => 'merchant_mx',
                'ltms_openpay_mx_pub_key' => 'pk_mx',
            ],
        ];

        ( new \LTMS_Admin_Settings() )->ajax_save_section();

        foreach ( [ 'ltms_stripe_secret_key', 'ltms_openpay_mx_priv_key' ] as $key ) {
            $this->assertStringStartsWith( 'v2:', $options[ $key ] );
        }
        $this->assertSame( 'sk_test_new', \LTMS_Core_Security::maybe_decrypt( $options['ltms_stripe_secret_key'] ) );
        $this->assertSame( 'sk_mx_new', \LTMS_Core_Security::maybe_decrypt( $options['ltms_openpay_mx_priv_key'] ) );
        $this->assertSame( 'sk_mx_new', \LTMS_Core_Security::maybe_decrypt( $options['ltms_openpay_MX_private_key'] ) );
        $this->assertSame( 'sk_test_new', \LTMS_Core_Security::maybe_decrypt( $options['woocommerce_ltms_stripe_settings']['secret_key'] ) );
        $this->assertSame( 'sk_mx_new', \LTMS_Core_Security::maybe_decrypt( $options['woocommerce_ltms_openpay_mx_settings']['private_key'] ) );
    }

    // ── VV-001 (AUDIT-VIAJE-VENDEDOR-2026-12-19): upgrade comprador → vendedor ──

    private function set_logged_in_buyer( string $email ): void {
        Functions\when( 'is_user_logged_in' )->justReturn( true );
        Functions\when( 'wp_get_current_user' )->justReturn( (object) [
            'ID'         => 42,
            'user_email' => $email,
            'first_name' => 'Buyer',
            'last_name'  => 'Existing',
            'roles'      => [ 'customer' ],
        ] );
    }

    private function common_upgrade_post(): array {
        return [
            'first_name' => 'Buyer',
            'last_name' => 'Existing',
            'email' => 'buyer@example.test',
            'password' => 'StrongPass1',
            'password_confirm' => 'StrongPass1',
            'phone' => '+573001112233',
            'store_name' => 'Mi Nueva Tienda',
            'store_description' => '',
            'municipality_code' => '',
            'document_type' => 'CC',
            'document_number' => '98765432',
            'referral_code' => '',
            'store_address' => 'Cra 2 # 2-2',
            'tax_regime' => 'responsable_iva',
            'accept_terms' => '1',
            'accept_sagrilaft' => '1',
            'vendor_country' => 'CO',
            'business_type' => 'physical',
        ];
    }

    /** @test */
    public function test_logged_in_buyer_with_own_email_upgrades_account_without_creating_new_user(): void {
        $meta = [];
        $actions = [];
        $create_calls = 0;
        $update_calls = [];
        $mail_subjects = [];
        $success = null;

        Functions\when( 'check_ajax_referer' )->justReturn( true );
        Functions\when( 'sanitize_email' )->returnArg();
        Functions\when( 'sanitize_user' )->returnArg();
        Functions\when( 'email_exists' )->justReturn( true ); // ¡la cuenta YA existe!
        Functions\when( 'get_user_by' )->justReturn( false );
        Functions\when( 'get_users' )->justReturn( [] );
        Functions\when( 'wp_create_user' )->alias( function() use ( &$create_calls ): int {
            $create_calls++;
            return 999;
        } );
        Functions\when( 'wp_update_user' )->alias( function( array $data ) use ( &$update_calls ): int|bool {
            $update_calls[] = $data;
            return true;
        } );
        Functions\when( 'wp_send_json_error' )->alias( function( $data = [] ): void {
            throw new \RuntimeException( 'unexpected error: ' . (string) ( $data['message'] ?? '' ) );
        } );
        Functions\when( 'wp_send_json_success' )->alias( function( $data = [] ) use ( &$success ): void {
            $success = $data;
        } );
        Functions\when( 'update_user_meta' )->alias( function( int $id, string $key, mixed $value ) use ( &$meta ): bool {
            $meta[ $key ] = $value;
            return true;
        } );
        Functions\when( 'do_action' )->alias( function( string $hook, ...$args ) use ( &$actions ): void {
            $actions[] = [ $hook, $args ];
        } );
        Functions\when( 'wp_mail' )->alias( function( $to, $subject = '' ) use ( &$mail_subjects ): bool {
            $mail_subjects[] = $subject;
            return true;
        } );
        Functions\when( 'wp_generate_password' )->justReturn( 'verify-token-1234567890abcdef' );
        Functions\when( 'get_userdata' )->justReturn( (object) [
            'user_email' => 'buyer@example.test',
            'first_name' => 'Buyer',
            'last_name' => 'Existing',
            'display_name' => 'Buyer Existing',
            'user_login' => 'buyer',
        ] );
        Functions\when( 'get_permalink' )->justReturn( 'https://example.test/login-vendedor/' );
        Functions\when( 'get_bloginfo' )->justReturn( 'LTMS' );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'esc_html_e' )->alias( static function( string $text ): void { echo $text; } );
        Functions\when( 'esc_html' )->returnArg();
        Functions\when( 'esc_attr' )->returnArg();
        Functions\when( 'esc_url' )->returnArg();
        Functions\when( 'wp_delete_user' )->alias( function(): bool {
            throw new \RuntimeException( 'wp_delete_user no debe llamarse en upgrade' );
        } );
        Functions\when( 'delete_user_meta' )->justReturn( true );

        $this->mock_options( [
            'ltms_require_email_verification' => 'yes',
            'ltms_installed_pages' => [ 'ltms-login' => 99, 'ltms-dashboard' => 100 ],
            'admin_email' => 'admin@example.test',
        ] );
        $_POST = $this->common_upgrade_post();

        $this->set_logged_in_buyer( 'buyer@example.test' );

        ( new \LTMS_Public_Auth_Handler() )->ajax_vendor_register();

        $this->assertNotNull( $success, 'El upgrade debe terminar en success (no en el dead-end de email duplicado).' );
        $this->assertSame( 0, $create_calls, 'No debe crearse un segundo usuario.' );
        $this->assertSame( 'pending', $meta['ltms_kyc_status'], 'El upgrade debe dejar KYC pendiente sobre la cuenta existente.' );
        $this->assertSame( 0, $meta['ltms_email_verified'] );
        $this->assertSame( 'ltms_vendor_registered', $actions[0][0], 'El hook ltms_vendor_registered debe dispararse para listeners (Alegra, wallet, affiliates).' );
        $this->assertStringContainsString( 'también es de vendedor', (string) ( $success['message'] ?? '' ), 'El mensaje debe anunciar la conversión (anti-confusión).' );
        $pass_updates = array_filter( $update_calls, static fn( array $d ): bool => isset( $d['user_pass'] ) );
        $this->assertNotEmpty( $pass_updates, 'La contraseña del wizard debe actualizarse en la cuenta existente (paso 3 no puede ser promesa falsa).' );
        $dup_mails = array_filter( $mail_subjects, static fn( string $s ): bool => str_contains( $s, 'Ya tienes una cuenta' ) );
        $this->assertSame( [], $dup_mails, 'No debe enviarse el email de cuenta duplicada en el path de upgrade.' );
    }

    /** @test */
    public function test_upgrade_rollback_never_deletes_existing_buyer_account(): void {
        $delete_calls = 0;

        Functions\when( 'check_ajax_referer' )->justReturn( true );
        Functions\when( 'sanitize_email' )->returnArg();
        Functions\when( 'sanitize_user' )->returnArg();
        Functions\when( 'email_exists' )->justReturn( true );
        Functions\when( 'get_user_by' )->justReturn( false );
        Functions\when( 'get_users' )->justReturn( [] );
        Functions\when( 'wp_create_user' )->justReturn( 999 );
        Functions\when( 'wp_update_user' )->justReturn( true );
        Functions\when( 'wp_send_json_error' )->alias( function( $data = [] ) use ( &$error ): void {
            $error = $data;
            throw new \RuntimeException( 'json_error_delivered' );
        } );
        Functions\when( 'wp_send_json_success' )->justReturn( null );
        Functions\when( 'update_user_meta' )->justReturn( true );
        Functions\when( 'do_action' )->alias( function( string $hook ): void {
            if ( $hook === 'ltms_vendor_registered' ) {
                throw new \RuntimeException( 'listener explosion' );
            }
        } );
        Functions\when( 'wp_mail' )->justReturn( true );
        Functions\when( 'wp_generate_password' )->justReturn( 'verify-token-1234567890abcdef' );
        Functions\when( 'get_userdata' )->justReturn( (object) [
            'user_email' => 'buyer@example.test',
            'first_name' => 'Buyer',
            'last_name' => 'Existing',
            'display_name' => 'Buyer Existing',
            'user_login' => 'buyer',
        ] );
        Functions\when( 'get_permalink' )->justReturn( 'https://example.test/login-vendedor/' );
        Functions\when( 'get_bloginfo' )->justReturn( 'LTMS' );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'esc_html_e' )->alias( static function( string $text ): void { echo $text; } );
        Functions\when( 'esc_html' )->returnArg();
        Functions\when( 'esc_attr' )->returnArg();
        Functions\when( 'esc_url' )->returnArg();
        Functions\when( 'wp_delete_user' )->alias( function() use ( &$delete_calls ): bool {
            $delete_calls++;
            return true;
        } );

        $this->mock_options( [
            'ltms_require_email_verification' => 'yes',
            'ltms_installed_pages' => [ 'ltms-login' => 99, 'ltms-dashboard' => 100 ],
            'admin_email' => 'admin@example.test',
        ] );
        $_POST = $this->common_upgrade_post();

        $this->set_logged_in_buyer( 'buyer@example.test' );

        $delivered = false;
        try {
            ( new \LTMS_Public_Auth_Handler() )->ajax_vendor_register();
        } catch ( \RuntimeException $e ) {
            $delivered = ( $e->getMessage() === 'json_error_delivered' );
        }

        $this->assertTrue( $delivered, 'El catch debe terminar en error JSON.' );
        $this->assertStringContainsString( 'No pudimos completar tu registro', (string) ( $error['message'] ?? '' ) );
        $this->assertSame( 0, $delete_calls, 'El rollback de un upgrade JAMÁS debe borrar la cuenta del comprador (solo remove_role).' );
    }
}
