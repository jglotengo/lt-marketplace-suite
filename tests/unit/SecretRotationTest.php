<?php
/**
 * DR2-P0-01 — secretos fuera del repositorio y comparación constante.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

final class SecretRotationTest extends LTMS_Unit_Test_Case {
    /**
     * @dataProvider token_files
     */
    public function test_tokens_resolve_from_environment_without_literals( string $relative_path, string $constant ): void {
        $path = dirname( __DIR__, 2 ) . '/' . $relative_path;
        $this->assertFileExists( $path );
        $source = file_get_contents( $path );

        $this->assertStringContainsString( $constant, $source, 'El script debe resolver el token desde env/wp-config.' );
        $this->assertStringContainsString( 'hash_equals', $source, 'La comparación debe ser a tiempo constante.' );
        $this->assertDoesNotMatchRegularExpression(
            "/\\\$token\\s*=\\s*'ltms_|define\\(\\s*'SECRET'\\s*,\\s*'ltms_/",
            $source,
            'No debe haber un secreto hardcodeado en el archivo.'
        );
    }

    public static function token_files(): array {
        return [
            'root deploy webhook' => [ 'ltms-deploy-webhook.php', 'LTMS_DEPLOY_TOKEN' ],
            'opcache flush'       => [ 'deploy/ltms-opcache-flush.php', 'LTMS_OPCACHE_FLUSH_TOKEN' ],
            'force update'        => [ 'deploy/ltms-force-update.php', 'LTMS_FORCE_UPDATE_TOKEN' ],
            'qa kyc'              => [ 'ltms-qa-kyc.php', 'LTMS_QA_KYC_TOKEN' ],
        ];
    }

    public function test_security_settings_does_not_ship_default_token_and_uses_password_input(): void {
        $source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/views/settings/section-security.php' );

        $this->assertStringContainsString( "'type' => 'password'", $source );
        $this->assertStringContainsString( "'default' => ''", $source );
        $this->assertStringNotContainsString( 'ltms_deploy_2026_', $source );
    }

    public function test_webhook_cannot_recreate_legacy_qa_or_persist_github_token(): void {
        $source = file_get_contents( dirname( __DIR__, 2 ) . '/ltms-deploy-webhook.php' );

        $this->assertStringNotContainsString( '$qa_b64', $source );
        $this->assertStringNotContainsString( 'ltms_qa_2026', $source );
        $this->assertStringNotContainsString( 'remote set-url', $source );
        $this->assertStringContainsString( 'git reset --hard FETCH_HEAD', $source );
        $this->assertStringContainsString( "str_replace( \$gh_token, '***'", $source );
        $this->assertFileDoesNotExist( dirname( __DIR__, 2 ) . '/deploy/ltms-qa.php' );
    }

    public function test_standalone_scripts_resolve_wp_config_from_their_documented_locations(): void {
        $opcache = file_get_contents( dirname( __DIR__, 2 ) . '/deploy/ltms-opcache-flush.php' );
        $force   = file_get_contents( dirname( __DIR__, 2 ) . '/deploy/ltms-force-update.php' );

        $this->assertStringContainsString( "dirname( __DIR__, 4 ) . '/wp-config.php'", $opcache );
        $this->assertStringContainsString( "__DIR__ . '/wp-config.php'", $force );
        $this->assertStringNotContainsString( 'dirname(__DIR__, 3)', $opcache . $force );
    }
}
