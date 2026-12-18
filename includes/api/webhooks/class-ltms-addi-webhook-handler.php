<?php
class LTMS_Addi_Webhook_Handler {

    public static function init(): void {
        add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
    }

    public static function register_route(): void {
        register_rest_route(
            'ltms/v1',
            '/webhooks/addi',
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle' ],
                'permission_callback' => '__return_true',
            ]
        );
    }

    /**
     * Maneja la petición entrante de Addi.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function handle( WP_REST_Request $request ): WP_REST_Response {
        $rate_key = 'ltms_wh_rate_' . md5( self::client_ip() );
        $count    = (int) get_transient( $rate_key );
        if ( $count > 100 ) {
            return new WP_REST_Response( [ 'error' => 'Too many requests' ], 429 );
        }
        set_transient( $rate_key, $count + 1, MINUTE_IN_SECONDS );

        $body = $request->get_json_params();
        if ( empty( $body['orderId'] ) || empty( $body['status'] ) ) {
            return new WP_REST_Response( [ 'error' => 'Invalid payload' ], 400 );
        }

        $order_id = absint( $body['orderId'] );
        $status   = sanitize_key( $body['status'] );
        $token    = $request->get_header( 'x-addi-signature' ) ?: '';
        $expected_token = LTMS_Core_Config::get( 'ltms_addi_webhook_token', '' );

        if ( empty( $expected_token ) ) {
            LTMS_Core_Logger::warning( 'ADDI_WEBHOOK_NO_TOKEN', 'Addi webhook token no configurado. Webhook rechazado (fail-closed).' );
            return new WP_REST_Response( [ 'error' => 'Webhook endpoint not configured' ], 401 );
        }
        if ( ! hash_equals( $expected_token, $token ) ) {
            LTMS_Core_Logger::warning( 'ADDI_WEBHOOK_INVALID_TOKEN', 'Token de webhook Addi inválido.' );
            return new WP_REST_Response( [ 'error' => 'Invalid signature' ], 401 );
        }

        $txn_id = sanitize_text_field( $body['transactionId'] ?? '' );
        if ( strtolower( $status ) === 'approved' && $txn_id === '' ) {
            return new WP_REST_Response( [ 'error' => 'transactionId is required for approval' ], 400 );
        }

        $event_id = 'addi_' . $order_id . '_' . $status . '_' . $txn_id;
        $seen_key = 'ltms_wh_seen_addi_' . md5( $event_id );
        if ( get_transient( $seen_key ) ) {
            return new WP_REST_Response( [ 'message' => 'Already processed' ], 200 );
        }

        try {
            $order = wc_get_order( $order_id );
            if ( ! $order instanceof WC_Order ) {
                return new WP_REST_Response( [ 'error' => 'Order not found' ], 404 );
            }
            if ( (string) $order->get_payment_method() !== 'ltms_addi' ) {
                return new WP_REST_Response( [ 'error' => 'Order gateway mismatch' ], 409 );
            }

            $application_id = (string) $order->get_meta( '_ltms_addi_application_id', true );
            if ( $application_id === '' ) {
                return new WP_REST_Response( [ 'error' => 'Missing Addi application binding' ], 409 );
            }

            // AUDIT-FUNNEL-PAY-05 FIX: sanitize_key normaliza APPROVED a minúsculas;
            // los estados se comparan también en minúsculas en este switch.
            $status_lower = strtolower( trim( $status ) );
            switch ( $status_lower ) {
                case 'approved':
                    if ( ! $order->is_paid() ) {
                        $verification = self::verify_application( $order, $application_id, 'APPROVED' );
                        if ( ! $verification['valid'] ) {
                            return new WP_REST_Response( [ 'error' => $verification['error'] ], 409 );
                        }
                        // Releer tras la llamada remota: otra entrega pudo ganar la carrera.
                        $order = wc_get_order( $order_id );
                        if ( ! $order->is_paid() && $order->payment_complete( $txn_id ) === false ) {
                            return new WP_REST_Response( [ 'error' => 'Payment completion failed' ], 500 );
                        }
                        $order->add_order_note( __( 'Pago Addi aprobado vía webhook.', 'ltms' ) );
                    }
                    break;

                case 'rejected':
                case 'cancelled':
                    if ( ! $order->is_paid() && ( $order->needs_payment() || $order->has_status( 'on-hold' ) ) ) {
                        $verification = self::verify_application( $order, $application_id, strtoupper( $status_lower ) );
                        if ( ! $verification['valid'] ) {
                            return new WP_REST_Response( [ 'error' => $verification['error'] ], 409 );
                        }
                        if ( $order->update_status( 'cancelled', __( 'Pago Addi rechazado/cancelado vía webhook.', 'ltms' ) ) === false ) {
                            return new WP_REST_Response( [ 'error' => 'Status update failed' ], 500 );
                        }
                    }
                    break;
            }

            // MONEY-E2E-ADDI-001: pagado en WC no certifica split/efectos. Solo
            // después de reconciliarlos se persiste el replay y se devuelve 200.
            if ( $order->is_paid() && ! self::reconcile_paid_effects( $order_id ) ) {
                return new WP_REST_Response( [ 'error' => 'Paid effects reconciliation pending' ], 500 );
            }

            set_transient( $seen_key, 1, HOUR_IN_SECONDS );
            LTMS_Core_Logger::info( 'ADDI_WEBHOOK', "Pedido #{$order_id} → status={$status}" );
            return new WP_REST_Response( [ 'received' => true ], 200 );
        } catch ( \Throwable $e ) {
            delete_transient( $seen_key );
            LTMS_Core_Logger::error(
                'ADDI_WEBHOOK_PROCESS_ERROR',
                $e->getMessage(),
                [ 'order_id' => $order_id, 'status' => $status ]
            );
            return new WP_REST_Response( [ 'error' => 'Internal processing error' ], 500 );
        }
    }

    /** Verifica aplicación, orden, estado, total y moneda contra Addi. */
    private static function verify_application( WC_Order $order, string $application_id, string $expected_status ): array {
        $application = LTMS_Api_Factory::get( 'addi' )->get_application_status( $application_id );

        if ( strtoupper( (string) ( $application['status'] ?? '' ) ) !== $expected_status ) {
            return [ 'valid' => false, 'error' => 'Addi application status mismatch' ];
        }
        if ( (string) ( $application['application_id'] ?? '' ) !== $application_id ) {
            return [ 'valid' => false, 'error' => 'Addi application identity mismatch' ];
        }
        if ( (string) ( $application['order_id'] ?? '' ) !== (string) $order->get_id() ) {
            return [ 'valid' => false, 'error' => 'Addi application order mismatch' ];
        }

        if ( $expected_status === 'APPROVED' ) {
            $approved_amount = $application['approved_amount'] ?? null;
            $currency        = $application['currency'] ?? null;
            if (
                ! is_numeric( $approved_amount )
                || ! is_finite( (float) $approved_amount )
                || abs( (float) $approved_amount - (float) $order->get_total() ) >= 0.01
            ) {
                return [ 'valid' => false, 'error' => 'Addi approved amount mismatch' ];
            }
            if ( ! is_string( $currency ) || strtoupper( $currency ) !== strtoupper( (string) $order->get_currency() ) ) {
                return [ 'valid' => false, 'error' => 'Addi currency mismatch' ];
            }
        }

        return [ 'valid' => true, 'error' => '' ];
    }

    /** Exige que split y efectos del pago estén realmente terminados. */
    private static function reconcile_paid_effects( int $order_id ): bool {
        if ( ! class_exists( 'LTMS_Order_Paid_Listener' ) ) {
            return false;
        }
        LTMS_Order_Paid_Listener::on_order_paid( $order_id, 'woocommerce_payment_complete' );
        return LTMS_Order_Paid_Listener::is_order_processing_complete( $order_id );
    }

    /**
     * Resuelve la IP del cliente para rate limiting (API-BUG-19).
     *
     * WH3 FIX (v2.8.9): delegar a LTMS_Core_Security::get_client_ip_safe()
     * que valida trusted proxies antes de confiar en X-Forwarded-For.
     *
     * @return string
     */
    private static function client_ip(): string {
        if ( class_exists( 'LTMS_Core_Security' ) ) {
            return LTMS_Core_Security::get_client_ip_safe();
        }
        return sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' );
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// OPENPAY
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Class LTMS_Openpay_Webhook_Handler
 *
 * Procesa notificaciones de Openpay (charge.succeeded, charge.failed, refund.*).
 */
