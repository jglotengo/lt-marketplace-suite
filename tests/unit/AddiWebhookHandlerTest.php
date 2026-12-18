<?php
/**
 * MONEY-E2E-ADDI-001 — validación financiera y replay del webhook Addi.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once __DIR__ . '/../stubs/wp-rest-api-stubs.php';
require_once dirname( __DIR__, 2 ) . '/includes/api/webhooks/class-ltms-addi-webhook-handler.php';

final class AddiWebhookHandlerTest extends LTMS_Unit_Test_Case {
    private array $transients = [];

    protected function setUp(): void {
        parent::setUp();
        $this->transients = [];
        \LTMS_Core_Config::set( 'ltms_addi_webhook_token', 'addi-test-token' );

        Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
        Functions\when( 'set_transient' )->alias( function( string $key, mixed $value ): bool {
            $this->transients[ $key ] = $value;
            return true;
        } );
        Functions\when( 'delete_transient' )->alias( function( string $key ): bool {
            unset( $this->transients[ $key ] );
            return true;
        } );
        Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
        Functions\when( 'get_post_meta' )->justReturn( 'yes' );
        Functions\when( 'sanitize_key' )->alias(
            static fn( string $key ): string => strtolower( $key )
        );
    }

    protected function tearDown(): void {
        \LTMS_Api_Factory::reset_all();
        parent::tearDown();
    }

    private function make_request( array $payload ): \WP_REST_Request {
        $request = new \WP_REST_Request( 'POST', '/ltms/v1/webhooks/addi' );
        $request->set_body( (string) json_encode( $payload ) );
        $request->set_header( 'x-addi-signature', 'addi-test-token' );
        return $request;
    }

    private function make_order( string $payment_method = 'ltms_addi' ): \WC_Order {
        return new class( $payment_method ) extends \WC_Order {
            public string $status = 'pending';
            public bool $paid = false;
            public int $payment_complete_calls = 0;
            public bool $fail_payment = false;
            public function __construct( private string $payment_method ) {}
            public function get_id(): int { return 123; }
            public function get_payment_method(): string { return $this->payment_method; }
            public function get_total(): float { return 100.0; }
            public function get_currency(): string { return 'COP'; }
            public function get_meta( string $key, bool $single = true ): mixed {
                return $key === '_ltms_addi_application_id' ? 'APP-A' : '';
            }
            public function needs_payment(): bool { return ! $this->paid; }
            public function is_paid(): bool { return $this->paid; }
            public function has_status( $status ): bool { return in_array( $this->status, (array) $status, true ); }
            public function payment_complete( $transaction_id = '' ): bool {
                if ( $this->fail_payment ) {
                    throw new \RuntimeException( 'simulated payment failure' );
                }
                $this->payment_complete_calls++;
                $this->paid = true;
                $this->status = 'processing';
                return true;
            }
            public function add_order_note( string $note, int $is_customer = 0 ): int { return 1; }
            public function update_status( string $status, string $note = '' ): bool {
                $this->status = $status;
                return true;
            }
        };
    }

    private function stub_api( array $response = [] ): object {
        $client = new class( $response ) extends \LTMS_Abstract_API_Client {
            public int $calls = 0;
            public function __construct( private array $response ) {}
            public function get_application_status( string $application_id ): array {
                $this->calls++;
                if ( isset( $this->response['exception'] ) ) {
                    throw new \RuntimeException( $this->response['exception'] );
                }
                return $this->response + [
                    'status' => 'APPROVED',
                    'approved_amount' => 100.0,
                    'currency' => 'COP',
                    'order_id' => '123',
                    'application_id' => 'APP-A',
                    'installments' => 6,
                ];
            }
            public function health_check(): array { return [ 'status' => 'ok' ]; }
            public function get_provider_slug(): string { return 'addi'; }
        };
        $property = new \ReflectionProperty( \LTMS_Api_Factory::class, 'instances' );
        $property->setAccessible( true );
        $property->setValue( null, [ 'addi' => $client ] );
        return $client;
    }

    private function approved_payload( array $overrides = [] ): array {
        return $overrides + [
            'orderId' => 123,
            'status' => 'APPROVED',
            'transactionId' => 'TXN-A',
        ];
    }

    private function seen_addi_keys(): array {
        return array_values( array_filter(
            array_keys( $this->transients ),
            static fn( string $key ): bool => str_starts_with( $key, 'ltms_wh_seen_addi_' )
        ) );
    }

    public function test_valid_approval_completes_once_and_marks_seen(): void {
        $order = $this->make_order();
        $this->stub_api();
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 1, $order->payment_complete_calls, var_export( [ $response->get_data(), $order->needs_payment(), $order->status ], true ) );
        $this->assertCount( 1, $this->seen_addi_keys() );

        $replay = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );
        $this->assertSame( [ 'message' => 'Already processed' ], $replay->get_data() );
        $this->assertSame( 1, $order->payment_complete_calls );
    }

    public function test_approval_for_other_order_does_not_complete(): void {
        $order = $this->make_order();
        $this->stub_api( [ 'order_id' => '999' ] );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );

        $this->assertSame( 409, $response->get_status() );
        $this->assertSame( 0, $order->payment_complete_calls );
        $this->assertSame( [], $this->seen_addi_keys() );
    }

    public function test_partial_approval_does_not_complete(): void {
        $order = $this->make_order();
        $this->stub_api( [ 'approved_amount' => 50.0 ] );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );

        $this->assertSame( 409, $response->get_status() );
        $this->assertSame( 0, $order->payment_complete_calls );
    }

    public function test_currency_mismatch_does_not_complete(): void {
        $order = $this->make_order();
        $this->stub_api( [ 'currency' => 'USD' ] );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );

        $this->assertSame( 409, $response->get_status() );
        $this->assertSame( 0, $order->payment_complete_calls );
    }

    public function test_approval_requires_transaction_id(): void {
        $order = $this->make_order();
        $api = $this->stub_api();
        Functions\when( 'wc_get_order' )->justReturn( $order );
        $payload = $this->approved_payload();
        unset( $payload['transactionId'] );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $payload ) );

        $this->assertSame( 400, $response->get_status() );
        $this->assertSame( 0, $order->payment_complete_calls );
        $this->assertSame( 0, $api->calls );
    }

    public function test_approval_rejects_order_from_other_gateway(): void {
        $order = $this->make_order( 'ltms_stripe' );
        $this->stub_api();
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );

        $this->assertSame( 409, $response->get_status() );
        $this->assertSame( 0, $order->payment_complete_calls );
    }

    public function test_rejected_event_does_not_cancel_paid_order(): void {
        $order = $this->make_order();
        $order->paid = true;
        $order->status = 'processing';
        $this->stub_api( [ 'status' => 'REJECTED' ] );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( [
            'orderId' => 123,
            'status' => 'REJECTED',
            'transactionId' => 'TXN-A',
        ] ) );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 'processing', $order->status );
    }

    public function test_not_found_then_retry_processes_without_false_seen(): void {
        $order = $this->make_order();
        $this->stub_api();
        Functions\when( 'wc_get_order' )->justReturn( false );

        $first = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );
        $this->assertSame( 404, $first->get_status() );
        $this->assertSame( [], $this->seen_addi_keys() );

        Functions\when( 'wc_get_order' )->justReturn( $order );
        $retry = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );

        $this->assertSame( 200, $retry->get_status() );
        $this->assertSame( 1, $order->payment_complete_calls );
        $this->assertCount( 1, $this->seen_addi_keys() );
    }

    public function test_payment_exception_returns_500_and_allows_retry(): void {
        $order = $this->make_order();
        $order->fail_payment = true;
        $this->stub_api();
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );

        $this->assertSame( 500, $response->get_status() );
        $this->assertSame( [], $this->seen_addi_keys() );
    }

    public function test_verification_exception_returns_500_without_seen(): void {
        $order = $this->make_order();
        $this->stub_api( [ 'exception' => 'addi unavailable' ] );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( $this->approved_payload() ) );

        $this->assertSame( 500, $response->get_status() );
        $this->assertSame( 0, $order->payment_complete_calls );
        $this->assertSame( [], $this->seen_addi_keys() );
    }

    public function test_valid_cancellation_cancels_unpaid_order(): void {
        $order = $this->make_order();
        $this->stub_api( [ 'status' => 'CANCELLED', 'approved_amount' => 0.0 ] );
        Functions\when( 'wc_get_order' )->justReturn( $order );

        $response = \LTMS_Addi_Webhook_Handler::handle( $this->make_request( [
            'orderId' => 123,
            'status' => 'CANCELLED',
            'transactionId' => 'TXN-A',
        ] ) );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 'cancelled', $order->status );
        $this->assertSame( 0, $order->payment_complete_calls );
        $this->assertCount( 1, $this->seen_addi_keys() );
    }
}
