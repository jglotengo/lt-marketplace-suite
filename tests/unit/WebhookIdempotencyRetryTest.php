<?php
/**
 * Webhooks: liberar idempotencia tras error para permitir retry.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class WebhookIdempotencyRetryTest extends LTMS_Unit_Test_Case {
    private array $transients = [];

    protected function setUp(): void {
        parent::setUp();
        $this->transients = [];
        Functions\when( 'sanitize_key' )->alias(
            static fn( string $key ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) )
        );
        Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
        Functions\when( 'set_transient' )->alias( function( string $key, mixed $value ): bool {
            $this->transients[ $key ] = $value;
            return true;
        } );
        Functions\when( 'delete_transient' )->alias( function( string $key ): bool {
            unset( $this->transients[ $key ] );
            return true;
        } );
        Functions\when( 'update_user_meta' )->justReturn( true );
    }

    public function test_alegra_invalid_invoice_response_releases_seen_key(): void {
        $this->mock_options( [ 'ltms_alegra_webhook_secret' => 'shared-secret' ] );
        $request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/alegra' );
        $request->set_body( (string) json_encode( [ 'action' => 'new-invoice', 'data' => [ 'id' => 0 ] ] ) );
        $request->set_header( 'x-alegra-secret', 'shared-secret' );

        $response = \LTMS_Alegra_Webhook_Handler::handle( $request );

        $this->assertSame( 400, $response->get_status() );
        $this->assertSame( [], $this->seen_keys(), 'El 400 debe liberar la marca para permitir reintento.' );
    }

    public function test_zapsign_processing_exception_releases_seen_key(): void {
        $this->mock_options( [ 'ltms_zapsign_api_token' => 'zap-secret' ] );
        Functions\when( 'get_user_meta' )->justReturn( 'pending' );
        Functions\when( 'do_action' )->alias( function(): void {
            throw new \RuntimeException( 'approval listener failed' );
        } );
        $request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/zapsign' );
        $request->set_body( (string) json_encode( [
            'token' => 'doc-1',
            'event_type' => 'doc_signed',
            'document_type' => 'vendor_contract',
            'signer' => [ 'external_id' => 7 ],
        ] ) );
        $request->set_header( 'x-zapsign-token', 'zap-secret' );

        try {
            \LTMS_Zapsign_Webhook_Handler::handle( $request );
            $this->fail( 'Se esperaba la excepción del listener de aprobación.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'approval listener failed', $e->getMessage() );
        }

        $this->assertSame( [], $this->seen_keys(), 'La excepción debe liberar la marca para permitir reintento.' );
    }

    public function test_alegra_success_persists_seen_key_after_dispatch(): void {
        // AC-002 (AUDIT-CONTABLE-2026-12-18): la marca de idempotencia se
        // persiste SOLO tras procesar con éxito (patrón Stripe/Addi) — un crash
        // a mitad del dispatch deja el evento reintentable por Alegra.
        $this->mock_options( [ 'ltms_alegra_webhook_secret' => 'shared-secret' ] );

        // wpdb mínimo con postmeta para find_order_by_alegra_invoice (el pedido
        // no existe → order_id 0 → el handler responde 200 y marca el evento).
        $GLOBALS['wpdb'] = new class {
            public string $prefix    = 'wp_';
            public string $postmeta  = 'wp_postmeta';
            public string $last_error = '';
            public function prepare( string $sql, ...$args ): string { return $sql; }
            public function get_var( $sql = null ): mixed { return null; }
        };

        $request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/alegra' );
        $request->set_body( (string) json_encode( [ 'action' => 'new-invoice', 'data' => [ 'id' => 777, 'status' => 'open' ] ] ) );
        $request->set_header( 'x-alegra-secret', 'shared-secret' );

        $response = \LTMS_Alegra_Webhook_Handler::handle( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertCount( 1, $this->seen_keys(), 'El éxito debe persistir la marca de idempotencia post-dispatch.' );
    }

    private function seen_keys(): array {
        return array_values( array_filter(
            array_keys( $this->transients ),
            static fn( string $key ): bool => str_starts_with( $key, 'ltms_wh_seen_' )
        ) );
    }
}
