<?php
/**
 * DR2-P1-03 — política central de pago para listeners financieros.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;

final class OrderPaymentGuardTest extends LTMS_Unit_Test_Case {

    private function make_order( bool $paid, string $method ): \WC_Order {
        $order = Mockery::mock( \WC_Order::class );
        $order->shouldReceive( 'is_paid' )->andReturn( $paid );
        $order->shouldReceive( 'get_payment_method' )->andReturn( $method );
        return $order;
    }

    public function test_payment_complete_is_trusted_even_before_wc_marks_paid(): void {
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_payment_complete' );

        $this->assertTrue(
            \LTMS_Order_Paid_Listener::should_process_paid_order( $this->make_order( false, 'openpay_pse' ) )
        );
    }

    public function test_completed_requires_paid_for_online_gateway(): void {
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_order_status_completed' );

        $this->assertFalse(
            \LTMS_Order_Paid_Listener::should_process_paid_order( $this->make_order( false, 'openpay_pse' ) )
        );
        $this->assertTrue(
            \LTMS_Order_Paid_Listener::should_process_paid_order( $this->make_order( true, 'openpay_pse' ) )
        );
    }

    /**
     * @dataProvider offline_methods
     */
    public function test_completed_accepts_explicit_offline_method( string $method ): void {
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_order_status_completed' );

        $this->assertTrue(
            \LTMS_Order_Paid_Listener::should_process_paid_order( $this->make_order( false, $method ) )
        );
    }

    public static function offline_methods(): array {
        return [
            'cash on delivery' => [ 'cod' ],
            'bank transfer'    => [ 'bacs' ],
            'check'            => [ 'cheque' ],
        ];
    }

    public function test_unknown_hook_context_is_rejected_fail_closed(): void {
        Functions\when( 'current_filter' )->justReturn( 'some_third_party_status_hook' );

        $this->assertFalse(
            \LTMS_Order_Paid_Listener::should_process_paid_order( $this->make_order( false, 'openpay_pse' ) )
        );
    }

    public function test_redi_listener_returns_before_claim_for_unpaid_online_order(): void {
        Functions\when( 'current_filter' )->justReturn( 'woocommerce_order_status_completed' );
        Functions\when( 'wc_get_order' )->justReturn( $this->make_order( false, 'openpay_pse' ) );

        \LTMS_Redi_Order_Listener::on_order_paid( 123 );

        // Si el guard no retorna, el listener intenta leer items/claim y este
        // fixture incompleto falla. Llegar aquí verifica el corte previo a DB.
        $this->assertTrue( true );
    }

    /**
     * @dataProvider listener_paths
     */
    public function test_financial_listeners_use_central_guard( string $relative_path ): void {
        $source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative_path );

        $this->assertStringContainsString( 'should_process_paid_order', $source, $relative_path );
    }

    public static function listener_paths(): array {
        return [
            'redi'    => [ 'includes/business/listeners/class-ltms-redi-order-listener.php' ],
            'coupon'  => [ 'includes/business/listeners/class-ltms-coupon-attribution-listener.php' ],
            'tptc'    => [ 'includes/business/listeners/class-ltms-tptc-listener.php' ],
            'xcover'  => [ 'includes/business/listeners/class-ltms-xcover-policy-listener.php' ],
            'booking' => [ 'includes/booking/class-ltms-booking-manager.php' ],
            'alegra'  => [ 'includes/business/class-ltms-alegra-sync.php' ],
        ];
    }
}
