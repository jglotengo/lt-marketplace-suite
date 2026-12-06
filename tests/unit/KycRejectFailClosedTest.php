<?php
/**
 * KYC reject fail-closed cuando UPDATE de la fila falla.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class KycRejectFailClosedTest extends LTMS_Unit_Test_Case {
    public function test_reject_kyc_db_failure_does_not_update_meta_hooks_or_email(): void {
        Functions\when( 'current_user_can' )->justReturn( true );
        Functions\when( 'check_ajax_referer' )->justReturn( true );
        Functions\when( 'sanitize_key' )->alias(
            static fn( string $key ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) )
        );
        $_POST = [ 'kyc_id' => '42', 'reason' => 'Documento ilegible' ];

        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $last_error = 'simulated update failure';
            public function prepare( string $sql, mixed ...$args ): string { return $sql; }
            public function get_var( mixed $query = null ): mixed {
                $query = (string) $query;
                if ( str_contains( $query, 'SELECT status' ) ) { return 'pending'; }
                if ( str_contains( $query, 'SELECT notes' ) ) { return ''; }
                return 7;
            }
            public function update(): int { return 0; }
        };

        $meta_calls = 0;
        $actions = 0;
        $emails = 0;
        Functions\when( 'update_user_meta' )->alias( function() use ( &$meta_calls ): bool {
            $meta_calls++;
            return true;
        } );
        Functions\when( 'do_action' )->alias( function() use ( &$actions ): void {
            $actions++;
        } );
        Functions\when( 'wp_mail' )->alias( function() use ( &$emails ): bool {
            $emails++;
            return true;
        } );
        Functions\when( 'get_userdata' )->justReturn( (object) [ 'user_email' => 'vendor@example.test', 'display_name' => 'Vendor' ] );

        $status = null;
        $payload = null;
        Functions\when( 'wp_send_json_error' )->alias(
            function( mixed $data = null, int $code = null ) use ( &$status, &$payload ): void {
                $status = $code;
                $payload = $data;
                throw new \RuntimeException( 'json_error' );
            }
        );

        try {
            ( new \LTMS_Admin_Payouts() )->ajax_reject_kyc();
            $this->fail( 'Se esperaba wp_send_json_error por fallo DB.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'json_error', $e->getMessage() );
        }

        $this->assertSame( 500, $status );
        $this->assertSame( 0, $meta_calls );
        $this->assertSame( 0, $actions );
        $this->assertSame( 0, $emails );
        $this->assertNotNull( $payload );
    }
}
