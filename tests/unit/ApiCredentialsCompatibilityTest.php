<?php
/**
 * Compatibilidad de credenciales externas plaintext/v1/v2.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

final class ApiCredentialsCompatibilityTest extends LTMS_Unit_Test_Case {
    protected function setUp(): void {
        parent::setUp();
        \Brain\Monkey\Functions\when( 'wp_parse_url' )->alias(
            static fn( string $url ): mixed => parse_url( $url, PHP_URL_HOST )
        );
    }

    private const CASES = [
        'siigo' => [
            'class' => \LTMS_Api_Siigo::class,
            'options' => [
                'ltms_siigo_username' => 'user@example.test',
                'ltms_siigo_access_key' => 'siigo-secret',
            ],
            'properties' => [ 'username' => 'user@example.test', 'access_key' => 'siigo-secret' ],
        ],
        'aveonline' => [
            'class' => \LTMS_Api_Aveonline::class,
            'options' => [
                'ltms_aveonline_usuario' => 'ave-user',
                'ltms_aveonline_clave' => 'ave-secret',
                'ltms_aveonline_clave_guia' => 'ave-guide-secret',
            ],
            'properties' => [ 'clave' => 'ave-secret', 'clave_guia' => 'ave-guide-secret' ],
        ],
        'backblaze' => [
            'class' => \LTMS_Api_Backblaze::class,
            'options' => [
                'ltms_backblaze_endpoint' => 'https://s3.example.com',
                'ltms_backblaze_key_id' => 'key-id',
                'ltms_backblaze_default_bucket' => 'bucket',
                'ltms_backblaze_private_bucket' => 'private',
                'ltms_backblaze_app_key' => 'b2-secret',
            ],
            'properties' => [ 'app_key' => 'b2-secret' ],
        ],
        'uber' => [
            'class' => \LTMS_Api_Uber::class,
            'options' => [
                'ltms_uber_direct_client_id' => 'client-id',
                'ltms_uber_direct_customer_id' => 'customer-id',
                'ltms_uber_direct_client_secret' => 'uber-secret',
            ],
            'properties' => [ 'client_secret' => 'uber-secret' ],
        ],
        'zapsign' => [
            'class' => \LTMS_Api_Zapsign::class,
            'options' => [ 'ltms_zapsign_api_token' => 'zap-secret' ],
            'properties' => [ 'api_token' => 'zap-secret' ],
        ],
        'tptc' => [
            'class' => \LTMS_Api_TPTC::class,
            'options' => [
                'ltms_tptc_api_key' => 'tptc-secret',
                'ltms_tptc_program_id' => 'program',
            ],
            'properties' => [ 'api_key' => 'tptc-secret' ],
        ],
        'xcover' => [
            'class' => \LTMS_Api_XCover::class,
            'options' => [
                'ltms_xcover_partner_code' => 'partner',
                'ltms_xcover_api_key' => 'xcover-secret',
            ],
            'properties' => [ 'api_key' => 'xcover-secret' ],
        ],
    ];

    /** @dataProvider credential_cases */
    public function test_plaintext_credentials_are_accepted( string $class, array $options, array $properties ): void {
        $this->mock_options( $options );
        $client = new $class();
        foreach ( $properties as $property => $expected ) {
            $this->assertSame( $expected, $this->read_property( $client, $property ) );
        }
    }

    /** @dataProvider credential_cases */
    public function test_v2_credentials_are_decrypted( string $class, array $options, array $properties ): void {
        $encrypted = [];
        foreach ( $options as $key => $value ) {
            $encrypted[ $key ] = \LTMS_Core_Security::encrypt( $value );
        }
        $this->mock_options( $encrypted );
        $client = new $class();
        foreach ( $properties as $property => $expected ) {
            $this->assertSame( $expected, $this->read_property( $client, $property ) );
        }
    }

    public static function credential_cases(): array {
        return self::CASES;
    }

    private function read_property( object $client, string $property ): mixed {
        $reflection = new \ReflectionProperty( $client, $property );
        $reflection->setAccessible( true );
        return $reflection->getValue( $client );
    }
}
