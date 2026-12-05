<?php
/**
 * DR2-P1-08/09/10/14 — cifrado real v1/v2, PII y bootstrap fiel.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

final class EncryptionV2Test extends LTMS_Unit_Test_Case {
    public function test_real_gcm_roundtrip_is_idempotent_and_plaintext_passthrough(): void {
        $plaintext = 'ltms-secret-test';

        $encrypted = \LTMS_Core_Security::encrypt_if_plain( $plaintext );
        $this->assertStringStartsWith( 'v2:', $encrypted, 'La implementación real debe emitir AES-GCM v2.' );
        $this->assertSame( $encrypted, \LTMS_Core_Security::encrypt_if_plain( $encrypted ), 'No debe recifrar un ciphertext v2.' );
        $this->assertSame( $plaintext, \LTMS_Core_Security::maybe_decrypt( $encrypted ) );
        $this->assertSame( $plaintext, \LTMS_Core_Security::maybe_decrypt( $plaintext ) );
    }

    public function test_pii_update_uses_wordpress_metadata_api_with_ciphertext_and_prev_value(): void {
        $captured = [];
        \Brain\Monkey\Functions\stubs( [ 'remove_filter' => true, 'add_filter' => true ] );
        \Brain\Monkey\Functions\when( 'update_metadata' )->alias(
            static function( ...$args ) use ( &$captured ): bool {
                $captured = $args;
                return true;
            }
        );

        $result = \LTMS_Data_Protection_Compliance::encrypt_pii_on_save( null, 7, 'ltms_phone', '3001234567', '3000000000' );
        $this->assertTrue( $result );
        $this->assertSame( [ 'user', 7, 'ltms_phone' ], array_slice( $captured, 0, 3 ) );
        $this->assertSame( '3000000000', $captured[4], '$prev_value debe llegar intacto a WordPress.' );

        $encrypted = $captured[3];
        $this->assertMatchesRegularExpression( '/^v[12]:/', $encrypted );
        $read = \LTMS_Data_Protection_Compliance::decrypt_pii_on_read( [ $encrypted ], 7, 'ltms_phone', true, 'user' );
        $this->assertSame( [ '3001234567' ], $read );
    }

    public function test_pii_update_failure_returns_false_without_plaintext_fallback(): void {
        \Brain\Monkey\Functions\stubs( [ 'remove_filter' => true, 'add_filter' => true ] );
        \Brain\Monkey\Functions\when( 'update_metadata' )->justReturn( false );

        // null !== false: el filtro externo se detiene aquí y no guarda el original.
        $this->assertFalse( \LTMS_Data_Protection_Compliance::encrypt_pii_on_save( null, 7, 'ltms_phone', '3001234567', '' ) );
    }

    public function test_pii_add_preserves_non_unique_semantics_and_returns_meta_id(): void {
        $captured = [];
        \Brain\Monkey\Functions\stubs( [ 'remove_filter' => true, 'add_filter' => true ] );
        \Brain\Monkey\Functions\when( 'add_metadata' )->alias(
            static function( ...$args ) use ( &$captured ): int {
                $captured = $args;
                return 91;
            }
        );

        $result = \LTMS_Data_Protection_Compliance::encrypt_pii_on_add( null, 7, 'ltms_address', 'Calle 123', false );

        $this->assertSame( 91, $result );
        $this->assertFalse( $captured[4], 'add_user_meta(..., false) debe conservar $unique=false.' );
        $this->assertMatchesRegularExpression( '/^v[12]:/', $captured[3] );
        $this->assertSame( 'Calle 123', \LTMS_Core_Security::maybe_decrypt( $captured[3] ) );
    }

    public function test_payment_secret_fields_are_in_central_encryption_list_and_masks_cover_v2(): void {
        $settings = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ltms-admin-settings.php' );
        $payments = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/views/settings/section-payments.php' );
        $generic  = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/views/html-admin-settings.php' );

        foreach ( [ 'ltms_stripe_secret_key', 'ltms_stripe_webhook_secret', 'ltms_openpay_mx_priv_key', 'ltms_openpay_webhook_token' ] as $key ) {
            $this->assertStringContainsString( "'" . $key . "'", $settings );
        }
        $this->assertStringContainsString( 'encrypt_if_plain', $settings );
        $this->assertStringContainsString( "/^v[12]:/", $payments );
        $this->assertStringContainsString( "/^v[12]:/", $generic );
    }

    public function test_openpay_mx_gateway_decrypts_and_migrates_legacy_private_key(): void {
        $this->require_class( 'LTMS_Api_Gateway_Openpay_MX' );
        $updates = [];
        \Brain\Monkey\Functions\when( 'get_option' )->alias(
            static fn( string $key, mixed $default = null ): mixed => $default
        );
        \Brain\Monkey\Functions\when( 'update_option' )->alias(
            static function( string $key, mixed $value ) use ( &$updates ): bool {
                $updates[ $key ] = $value;
                return true;
            }
        );

        $reflection = new \ReflectionClass( \LTMS_Api_Gateway_Openpay_MX::class );
        $gateway    = $reflection->newInstanceWithoutConstructor();
        $gateway->set_option( 'private_key', 'sk_legacy_mx' );
        $method = $reflection->getMethod( 'get_private_key' );
        $method->setAccessible( true );

        $this->assertSame( 'sk_legacy_mx', $method->invoke( $gateway ) );
        $stored = $updates['woocommerce_ltms_openpay_mx_settings']['private_key'] ?? '';
        $this->assertStringStartsWith( 'v2:', $stored );
        $this->assertSame( 'sk_legacy_mx', \LTMS_Core_Security::maybe_decrypt( $stored ) );
    }

    public function test_stripe_webhook_and_all_deprisa_consumers_decrypt_secrets(): void {
        $root   = dirname( __DIR__, 2 ) . '/';
        $stripe = file_get_contents( $root . 'includes/api/webhooks/class-ltms-stripe-webhook-handler.php' );
        $this->assertSame( 3, substr_count( $stripe, 'LTMS_Core_Security::maybe_decrypt' ) );

        foreach ( [
            'includes/admin/class-ltms-deprisa-order-metabox.php',
            'includes/settings/class-ltms-settings-deprisa.php',
            'includes/deprisa/class-ltms-settings-deprisa.php',
        ] as $path ) {
            $source = file_get_contents( $root . $path );
            $this->assertStringContainsString(
                "LTMS_Core_Security::maybe_decrypt( (string) get_option( 'ltms_deprisa_password', '' ) )",
                $source,
                $path . ' debe descifrar la contraseña antes de construir el cliente.'
            );
        }

        foreach ( [ 'includes/settings/class-ltms-settings-deprisa.php', 'includes/deprisa/class-ltms-settings-deprisa.php' ] as $path ) {
            $source = file_get_contents( $root . $path );
            $this->assertStringContainsString( '$credenciales_ok = ! empty( $username ) && $password_configured;', $source );
        }
        $legacy = file_get_contents( $root . 'includes/deprisa/class-ltms-api-deprisa.php' );
        $this->assertStringContainsString( "LTMS_Core_Security::maybe_decrypt( (string) get_option( 'ltms_deprisa_password', '' ) )", $legacy );
    }

    public function test_admin_payment_save_syncs_real_gateway_option_keys(): void {
        $settings = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ltms-admin-settings.php' );

        foreach ( [
            'woocommerce_ltms_openpay_mx_settings',
            'woocommerce_ltms_stripe_settings',
            'ltms_openpay_MX_merchant_id',
            'ltms_openpay_MX_private_key',
        ] as $option ) {
            $this->assertStringContainsString( $option, $settings );
        }
    }

    public function test_bootstrap_loads_real_classes_not_cbc_stubs(): void {
        $bootstrap = file_get_contents( dirname( __DIR__, 2 ) . '/tests/bootstrap.php' );

        $this->assertStringContainsString( "require_once dirname( __DIR__ ) . '/includes/core/class-ltms-config.php'", $bootstrap );
        $this->assertStringContainsString( "require_once dirname( __DIR__ ) . '/includes/core/class-ltms-security.php'", $bootstrap );
        $this->assertStringContainsString( "require_once dirname( __DIR__ ) . '/includes/api/class-ltms-abstract-api-client.php'", $bootstrap );
    }
}
