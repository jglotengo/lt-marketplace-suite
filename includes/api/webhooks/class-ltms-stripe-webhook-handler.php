<?php
/**
 * LTMS Stripe Webhook Handler
 *
 * Procesa los eventos de webhook enviados por Stripe al endpoint REST.
 * Verifica la firma HMAC con el webhook secret de Stripe, despacha los
 * eventos relevantes a los pedidos de WooCommerce y registra todos los
 * eventos en la tabla lt_webhook_logs.
 *
 * Endpoint: POST /wp-json/ltms/v1/webhooks/stripe
 *
 * @package    LTMS
 * @subpackage LTMS/includes/api/webhooks
 * @version    1.5.0
 * @see        https://stripe.com/docs/webhooks
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Stripe_Webhook_Handler
 */
class LTMS_Stripe_Webhook_Handler {

    /**
     * Registra el endpoint REST y conecta el handler.
     *
     * @return void
     */
    public static function init(): void {
        add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
    }

    /**
     * Registra la ruta REST de Stripe Webhooks.
     *
     * @return void
     */
    public static function register_route(): void {
        register_rest_route(
            'ltms/v1',
            '/webhooks/stripe',
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle' ],
                // SEC-H2: '__return_true' is intentional — Stripe webhooks must be publicly reachable.
                // Authentication is enforced inside handle() via HMAC-SHA256 signature verification
                // using \Stripe\WebhookSignature::verifyHeader() with ltms_stripe_webhook_secret.
                // Requests with an invalid or missing Stripe-Signature header are rejected with HTTP 400.
                'permission_callback' => '__return_true',
            ]
        );
    }

    /**
     * Maneja la petición entrante desde Stripe.
     *
     * @param WP_REST_Request $request Petición REST de WordPress.
     * @return WP_REST_Response
     */
    public static function handle( WP_REST_Request $request ): WP_REST_Response {
        // API-BUG-19 FIX: per-IP rate limit (max 100 webhooks/min). Flood of invalid
        // webhooks previously hit the DB on every request (insert to lt_webhook_logs),
        // a DoS vector. Rate limit BEFORE any work to protect the DB.
        $rate_key = 'ltms_wh_rate_' . md5( self::client_ip() );
        $count    = (int) get_transient( $rate_key );
        if ( $count > 100 ) {
            return new WP_REST_Response( [ 'error' => 'Too many requests' ], 429 );
        }
        set_transient( $rate_key, $count + 1, MINUTE_IN_SECONDS );

        $body       = $request->get_body();
        $sig_header = $request->get_header( 'stripe_signature' ) ?: '';

        // Recuperar el webhook secret desde la configuración de la pasarela.
        $webhook_secret = self::get_webhook_secret();

        // Guard: reject immediately when the secret is not yet configured.
        // Without a secret the SDK would throw and silently drop every event,
        // leaving orders stuck in 'pending'.
        if ( empty( $webhook_secret ) ) {
            LTMS_Core_Logger::warning(
                'STRIPE_WEBHOOK_NO_SECRET',
                'Stripe webhook secret is not configured. Request rejected. Set webhook_secret in the ltms_stripe gateway settings.'
            );
            return new WP_REST_Response( [ 'error' => 'Webhook endpoint not configured' ], 401 );
        }

        // 1. Verificar firma con el SDK de Stripe.
        try {
            $event = \Stripe\Webhook::constructEvent( $body, $sig_header, $webhook_secret );
        } catch ( \Stripe\Exception\SignatureVerificationException $e ) {
            LTMS_Core_Logger::warning(
                'STRIPE_WEBHOOK_INVALID_SIG',
                'Firma de webhook de Stripe inválida.',
                [ 'sig_header' => substr( $sig_header, 0, 60 ) ]
            );
            return new WP_REST_Response( [ 'error' => 'Invalid signature' ], 400 );
        } catch ( \UnexpectedValueException $e ) {
            LTMS_Core_Logger::warning(
                'STRIPE_WEBHOOK_BAD_PAYLOAD',
                'Payload de webhook de Stripe malformado: ' . $e->getMessage()
            );
            return new WP_REST_Response( [ 'error' => 'Invalid payload' ], 400 );
        }

        // API-BUG-11 FIX: event_id idempotency. Stripe may deliver the same event
        // 2-3 times. El transient se escribe SOLO tras procesar con éxito: un crash
        // antes/durante dispatch no puede convertir el retry en un falso 200.
        // API-BUG-18 FIX: return 200 immediately if the event was already processed.
        $event_id = $event->id ?? ( $event->type ?? 'unknown' ) . '_' . md5( $body );
        $seen_key = 'ltms_wh_seen_stripe_' . md5( $event_id );
        if ( get_transient( $seen_key ) ) {
            LTMS_Core_Logger::info(
                'STRIPE_WEBHOOK_REPLAY',
                sprintf( 'Duplicate Stripe event %s ignored (already processed).', $event_id ),
                [ 'event_id' => $event_id ]
            );
            return new WP_REST_Response( [ 'message' => 'Already processed' ], 200 );
        }
        $event_type = $event->type ?? 'unknown';
        $event_data = $event->data->object ?? null;

        // 2. Registrar el evento en lt_webhook_logs antes de procesarlo.
        $log_id = self::log_webhook_event( $event_type, $body, $sig_header );

        // 3. Despachar el evento al manejador correspondiente.
        try {
            self::dispatch_event( $event_type, $event_data );

            // Marcar log y dedup SOLO tras procesar. Si PHP muere antes, el
            // reintento no encuentra un falso "Already processed" (MONEY-E2E).
            self::update_webhook_log( $log_id, 'processed' );
            set_transient( $seen_key, 1, HOUR_IN_SECONDS );

        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::error(
                'STRIPE_WEBHOOK_PROCESS_ERROR',
                $e->getMessage(),
                [ 'event_type' => $event_type, 'log_id' => $log_id ]
            );
            self::update_webhook_log( $log_id, 'failed', $e->getMessage() );

            // AUDIT-FUNNEL-PAY-11 FIX (P1): antes el catch tragaba el error y
            // respondía 200 → Stripe NO reintentaba → un fallo transitorio de DB
            // procesando payment_intent.succeeded = evento PERDIDO para siempre
            // (dinero cobrado, orden on-hold indefinida). Ahora: borrar el
            // transient de idempotencia (para que el reintento reprocese) y
            // responder 500 → Stripe re-entrega el evento (hasta 72h).
            delete_transient( $seen_key );
            return new WP_REST_Response(
                [ 'error' => 'Internal processing error' ],
                500
            );
        }

        return new WP_REST_Response( [ 'received' => true ], 200 );
    }

    /**
     * Despacha el evento de Stripe al manejador de negocio correspondiente.
     *
     * @param string     $event_type Tipo de evento Stripe (ej: 'payment_intent.succeeded').
     * @param mixed|null $data       Objeto de datos del evento (StripeObject).
     * @return void
     */
    private static function dispatch_event( string $event_type, mixed $data ): void {
        if ( null === $data ) {
            return;
        }

        switch ( $event_type ) {

            case 'payment_intent.succeeded':
                self::handle_payment_intent_succeeded( $data );
                break;

            case 'payment_intent.payment_failed':
                self::handle_payment_intent_failed( $data );
                break;

            case 'charge.refunded':
                self::handle_charge_refunded( $data );
                break;

            case 'account.updated':
                self::handle_account_updated( $data );
                break;

            case 'transfer.created':
                self::handle_transfer_created( $data );
                break;

            // POST-02 FIX (2026-11-27): disputas de gateway — auto-file en el
            // flujo lt_consumer_disputes con hold congelado (memo POST-01/02/03,
            // decisión de negocio). Resolución final humana (approve/reject).
            // 'charge.dispute.created' es el evento canónico de Stripe;
            // 'dispute.created' se mantiene como alias documentado.
            case 'charge.dispute.created':
            case 'dispute.created':
                self::handle_dispute_created( $data );
                break;

            default:
                LTMS_Core_Logger::info(
                    'STRIPE_WEBHOOK_UNHANDLED',
                    sprintf( 'Evento de Stripe no manejado: %s', $event_type )
                );
        }
    }

    /**
     * Maneja el evento payment_intent.succeeded.
     * Busca el pedido asociado y lo marca como pagado.
     *
     * @param mixed $intent Objeto PaymentIntent de Stripe.
     * @return void
     */
    private static function handle_payment_intent_succeeded( mixed $intent ): void {
        $pi_id = is_array( $intent ) ? ( $intent['id'] ?? '' ) : ( $intent->id ?? '' );
        if ( empty( $pi_id ) ) {
            return;
        }

        $order = self::find_order_by_payment_intent( $pi_id );
        if ( ! $order ) {
            $order = self::recover_order_from_intent_metadata( $intent, $pi_id );
        }
        if ( ! $order ) {
            LTMS_Core_Logger::critical(
                'STRIPE_WEBHOOK_ORDER_NOT_FOUND',
                sprintf( 'No se encontró pedido para PaymentIntent %s (succeeded); se requiere retry.', $pi_id ),
                [ 'payment_intent' => $pi_id ]
            );
            throw new \RuntimeException( 'STRIPE_WEBHOOK_ORDER_NOT_FOUND: order lookup requires retry.' );
        }

        $amount_raw = is_array( $intent ) ? ( $intent['amount_received'] ?? null ) : ( $intent->amount_received ?? null );
        $currency   = is_array( $intent ) ? ( $intent['currency'] ?? null ) : ( $intent->currency ?? null );
        $capture_result = LTMS_Utils::finalize_stripe_capture( $order, $pi_id, $amount_raw, $currency );

        if ( 'mismatch' === $capture_result ) {
            LTMS_Core_Logger::error(
                'STRIPE_PAYMENT_AMOUNT_MISMATCH',
                sprintf( 'Pedido #%d no marcado pagado: PaymentIntent %s no coincide en monto, moneda o identidad.', $order->get_id(), $pi_id ),
                [
                    'order_id' => $order->get_id(),
                    'payment_intent' => $pi_id,
                    'amount_received_minor_units' => is_scalar( $amount_raw ) ? (string) $amount_raw : null,
                    'currency' => is_scalar( $currency ) ? (string) $currency : null,
                ]
            );
            $order->add_order_note(
                __( 'Pago NO confirmado por Stripe webhook: el monto o la moneda del PaymentIntent no coincide con el pedido. Requiere conciliación manual.', 'ltms' )
            );
            return;
        }
        if ( 'terminal' === $capture_result ) {
            LTMS_Core_Logger::critical(
                'STRIPE_PAYMENT_TERMINAL_REPLAY',
                sprintf( 'Pedido #%d: succeeded histórico ignorado por estado reembolsado/cancelado. PI: %s', $order->get_id(), $pi_id ),
                [ 'order_id' => $order->get_id(), 'payment_intent' => $pi_id ]
            );
            return;
        }
        if ( 'retry' === $capture_result ) {
            throw new \RuntimeException( 'STRIPE_CAPTURE_FINALIZATION_PENDING: payment completion requires retry.' );
        }
        if ( 'completed' === $capture_result ) {
            $order->add_order_note(
                sprintf(
                    /* translators: %s: PaymentIntent ID */
                    __( 'Pago confirmado por Stripe webhook. PaymentIntent: %s', 'ltms' ),
                    $pi_id
                )
            );
        }

        LTMS_Core_Logger::info(
            'STRIPE_PAYMENT_SUCCEEDED',
            sprintf( 'Pedido #%d marcado como pagado. PI: %s', $order->get_id(), $pi_id )
        );
    }

    /**
     * Maneja el evento payment_intent.payment_failed.
     * Actualiza el estado del pedido a 'failed'.
     *
     * @param mixed $intent Objeto PaymentIntent de Stripe.
     * @return void
     */
    private static function handle_payment_intent_failed( mixed $intent ): void {
        $pi_id          = is_array( $intent ) ? ( $intent['id'] ?? '' ) : ( $intent->id ?? '' );
        $failure_message = is_array( $intent )
            ? ( $intent['last_payment_error']['message'] ?? __( 'Error de pago en Stripe', 'ltms' ) )
            : ( $intent->last_payment_error->message ?? __( 'Error de pago en Stripe', 'ltms' ) );

        if ( empty( $pi_id ) ) {
            return;
        }

        $order = self::find_order_by_payment_intent( $pi_id );
        if ( ! $order ) {
            return;
        }

        // MONEY-E2E-STRIPE-FAILED-001: revalidar bajo el mismo lock que la
        // captura para que un fallo viejo no pise un pago concurrente.
        $failure_result = LTMS_Utils::fail_stripe_payment(
            $order,
            $pi_id,
            sprintf(
                /* translators: 1: PaymentIntent ID, 2: failure message */
                __( 'Pago fallido en Stripe. PI: %1$s | Motivo: %2$s', 'ltms' ),
                $pi_id,
                $failure_message
            )
        );
        if ( 'retry' === $failure_result ) {
            throw new \RuntimeException( 'STRIPE_PAYMENT_FAILURE_PENDING: status transition requires retry.' );
        }
        if ( 'already_paid' === $failure_result ) {
            LTMS_Core_Logger::warning(
                'STRIPE_PAYMENT_FAILED_IGNORED',
                sprintf( 'Fallo tardío ignorado para pedido #%d: ya no requiere pago (status=%s).', $order->get_id(), $order->get_status() )
            );
            $order->add_order_note(
                __( 'Webhook Stripe: payment_intent.payment_failed ignorado porque el pedido ya no requiere pago.', 'ltms' )
            );
            return;
        }

        LTMS_Core_Logger::warning(
            'STRIPE_PAYMENT_FAILED',
            sprintf( 'Pedido #%d marcado como fallido. PI: %s | %s', $order->get_id(), $pi_id, $failure_message )
        );
    }

    /**
     * Maneja el evento charge.refunded.
     * Agrega una nota en el pedido registrando el reembolso.
     *
     * @param mixed $charge Objeto Charge de Stripe.
     * @return void
     */
    private static function handle_charge_refunded( mixed $charge ): void {
        $pi_id     = is_array( $charge ) ? ( $charge['payment_intent'] ?? '' ) : ( $charge->payment_intent ?? '' );
        $amount    = is_array( $charge ) ? ( $charge['amount_refunded'] ?? 0 ) : ( $charge->amount_refunded ?? 0 );
        $currency  = is_array( $charge ) ? ( $charge['currency'] ?? 'cop' ) : ( $charge->currency ?? 'cop' );

        if ( empty( $pi_id ) ) {
            return;
        }

        $order = self::find_order_by_payment_intent( (string) $pi_id );
        if ( ! $order ) {
            return;
        }

        // Convertir de unidad mínima Stripe a moneda local.
        // MONEY-E2E-STRIPE-COP-001: las notas usan la misma unidad que el cargo.
        $display_amount = LTMS_Utils::amount_from_stripe_units( $amount, (string) $currency );

        $order->add_order_note(
            sprintf(
                /* translators: 1: amount, 2: currency, 3: PaymentIntent ID */
                __( 'Reembolso de %1$s %2$s registrado por Stripe webhook. PI: %3$s', 'ltms' ),
                number_format( $display_amount, 0, ',', '.' ),
                strtoupper( $currency ),
                $pi_id
            )
        );

        LTMS_Core_Logger::info(
            'STRIPE_CHARGE_REFUNDED',
            sprintf( 'Reembolso registrado en pedido #%d. PI: %s', $order->get_id(), $pi_id )
        );
    }

    /**
     * POST-02 FIX (2026-11-27): disputa de gateway abierta por Stripe
     * (charge.dispute.created). Auto-file en el flujo lt_consumer_disputes
     * con hold congelado — resolución final humana (approve/reject).
     *
     * El objeto dispute de Stripe trae payment_intent (API actual); si viene
     * sin él, la orden no se puede vincular automáticamente → warning para
     * reconciliación manual (no se inventa lookup, lección #196).
     *
     * @param mixed $dispute Objeto Dispute de Stripe (stdClass o array).
     * @return void
     */
    private static function handle_dispute_created( mixed $dispute ): void {
        $pi_id      = is_array( $dispute ) ? ( $dispute['payment_intent'] ?? '' ) : ( $dispute->payment_intent ?? '' );
        $dispute_id = is_array( $dispute ) ? ( $dispute['id'] ?? '' ) : ( $dispute->id ?? '' );
        $reason     = is_array( $dispute ) ? ( $dispute['reason'] ?? '' ) : ( $dispute->reason ?? '' );
        $amount     = is_array( $dispute ) ? ( $dispute['amount'] ?? 0 ) : ( $dispute->amount ?? 0 );

        if ( empty( $pi_id ) ) {
            LTMS_Core_Logger::warning(
                'STRIPE_DISPUTE_NO_PAYMENT_INTENT',
                sprintf(
                    'Disputa %s sin payment_intent — no se puede vincular a una orden automáticamente. Reconciliar manualmente en el dashboard Stripe.',
                    (string) $dispute_id
                )
            );
            return;
        }

        $order = self::find_order_by_payment_intent( (string) $pi_id );
        if ( ! $order ) {
            LTMS_Core_Logger::warning(
                'STRIPE_DISPUTE_ORPHAN',
                sprintf(
                    'Disputa %s (PI %s) sin orden vinculada — reconciliar manualmente.',
                    (string) $dispute_id,
                    (string) $pi_id
                )
            );
            return;
        }

        if ( ! class_exists( 'LTMS_Business_Consumer_Protection' ) ) {
            LTMS_Core_Logger::error(
                'STRIPE_DISPUTE_CP_UNAVAILABLE',
                'LTMS_Business_Consumer_Protection no disponible — disputa no auto-creada.'
            );
            return;
        }

        LTMS_Business_Consumer_Protection::file_gateway_dispute(
            $order->get_id(),
            'stripe',
            [
                'id'     => (string) $dispute_id,
                'reason' => (string) $reason,
                'amount' => (float) $amount,
            ]
        );
    }

    /**
     * Maneja el evento account.updated.
     * Actualiza el estado de la cuenta Connect del vendedor en user meta.
     *
     * @param mixed $account Objeto Account de Stripe.
     * @return void
     */
    private static function handle_account_updated( mixed $account ): void {
        $account_id      = is_array( $account ) ? ( $account['id'] ?? '' ) : ( $account->id ?? '' );
        $charges_enabled = is_array( $account ) ? ( $account['charges_enabled'] ?? false ) : ( $account->charges_enabled ?? false );
        $payouts_enabled = is_array( $account ) ? ( $account['payouts_enabled'] ?? false ) : ( $account->payouts_enabled ?? false );

        if ( empty( $account_id ) ) {
            return;
        }

        // Buscar usuario con esta cuenta Connect vinculada.
        $users = get_users( [
            'meta_key'   => 'ltms_stripe_connect_account_id',
            'meta_value' => $account_id,
            'number'     => 1,
            'fields'     => 'ids',
        ] );

        if ( empty( $users ) ) {
            LTMS_Core_Logger::info(
                'STRIPE_ACCOUNT_UPDATED_NO_USER',
                sprintf( 'account.updated para acct %s sin usuario LTMS vinculado.', $account_id )
            );
            return;
        }

        $user_id = (int) $users[0];

        update_user_meta( $user_id, 'ltms_stripe_connect_status', $charges_enabled && $payouts_enabled ? 'active' : 'pending' );
        update_user_meta( $user_id, 'ltms_stripe_connect_charges_enabled', (int) $charges_enabled );
        update_user_meta( $user_id, 'ltms_stripe_connect_payouts_enabled', (int) $payouts_enabled );
        update_user_meta( $user_id, 'ltms_stripe_connect_updated_at', current_time( 'mysql', true ) );

        LTMS_Core_Logger::info(
            'STRIPE_ACCOUNT_UPDATED',
            sprintf(
                'Usuario #%d | acct: %s | charges: %s | payouts: %s',
                $user_id,
                $account_id,
                $charges_enabled ? 'yes' : 'no',
                $payouts_enabled ? 'yes' : 'no'
            )
        );
    }

    /**
     * Maneja el evento transfer.created.
     * Agrega una nota en el pedido con el ID de la transferencia.
     *
     * @param mixed $transfer Objeto Transfer de Stripe.
     * @return void
     */
    private static function handle_transfer_created( mixed $transfer ): void {
        $transfer_id     = is_array( $transfer ) ? ( $transfer['id'] ?? '' ) : ( $transfer->id ?? '' );
        $source_tx       = is_array( $transfer ) ? ( $transfer['source_transaction'] ?? '' ) : ( $transfer->source_transaction ?? '' );
        $destination     = is_array( $transfer ) ? ( $transfer['destination'] ?? '' ) : ( $transfer->destination ?? '' );
        $amount          = is_array( $transfer ) ? ( $transfer['amount'] ?? 0 ) : ( $transfer->amount ?? 0 );
        $currency        = is_array( $transfer ) ? ( $transfer['currency'] ?? 'cop' ) : ( $transfer->currency ?? 'cop' );

        if ( empty( $source_tx ) ) {
            return;
        }

        // Buscar el pedido por el PaymentIntent que originó la transferencia.
        // WH-AUDIT-006 FIX (AUDIT-WEBHOOKS-PAGOS-2026-12-28, P3): en Stripe,
        // transfer.source_transaction es el ID del CARGO (ch_...), no del
        // PaymentIntent (pi_...). El lookup por meta de PI solo matchea si el
        // origen es un pi_ — con ch_ la búsqueda fallaba EN SILENCIO y la nota
        // jamás se escribía (feature muerta). No se persiste mapeo charge→orden
        // (solo existe _ltms_stripe_payment_intent_id), así que no hay lookup
        // alternativo honesto: registrar el evento huérfano para visibilidad en
        // lugar de descartarlo calladamente (patrón OPENPAY_WEBHOOK_ORPHAN_EVENT).
        $order = self::find_order_by_payment_intent( (string) $source_tx );
        if ( ! $order ) {
            LTMS_Core_Logger::info(
                'STRIPE_TRANSFER_NO_ORDER',
                sprintf(
                    'Transfer %s (source_transaction %s) sin orden vinculada — el origen es un charge id sin mapeo charge→orden. Nota no registrada.',
                    (string) $transfer_id,
                    (string) $source_tx
                )
            );
            return;
        }

        // MONEY-E2E-STRIPE-COP-001: las notas usan la misma unidad que el cargo.
        $display_amount = LTMS_Utils::amount_from_stripe_units( $amount, (string) $currency );

        $order->add_order_note(
            sprintf(
                /* translators: 1: transfer ID, 2: amount, 3: currency, 4: destination */
                __( 'Transferencia Stripe Connect creada. ID: %1$s | %2$s %3$s → %4$s', 'ltms' ),
                $transfer_id,
                number_format( $display_amount, 0, ',', '.' ),
                strtoupper( $currency ),
                $destination
            )
        );

        LTMS_Core_Logger::info(
            'STRIPE_TRANSFER_CREATED',
            sprintf( 'Transfer %s creado para pedido #%d.', $transfer_id, $order->get_id() )
        );
    }

    /**
     * Recupera el vínculo PI→orden si el proceso murió tras confirmar el cobro
     * pero antes de guardar el meta. La metadata firmada por Stripe es la fuente.
     */
    private static function recover_order_from_intent_metadata( mixed $intent, string $pi_id ): ?WC_Order {
        $metadata = is_array( $intent ) ? ( $intent['metadata'] ?? [] ) : ( $intent->metadata ?? null );
        $order_id = is_array( $metadata ) ? (int) ( $metadata['order_id'] ?? 0 ) : (int) ( $metadata->order_id ?? 0 );
        if ( $order_id <= 0 ) {
            return null;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order instanceof WC_Order ) {
            return null;
        }

        $expected_key = is_array( $metadata ) ? (string) ( $metadata['order_key'] ?? '' ) : (string) ( $metadata->order_key ?? '' );
        if ( $expected_key === '' || ! is_callable( [ $order, 'get_order_key' ] ) || ! hash_equals( $expected_key, (string) $order->get_order_key() ) ) {
            LTMS_Core_Logger::critical(
                'STRIPE_METADATA_ORDER_KEY_MISMATCH',
                sprintf( 'PaymentIntent %s rechazado: order_key no coincide con pedido #%d.', $pi_id, $order_id ),
                [ 'order_id' => $order_id, 'payment_intent' => $pi_id ]
            );
            return null;
        }

        $order->update_meta_data( '_ltms_stripe_payment_intent_id', $pi_id );
        $order->save();
        LTMS_Core_Logger::warning(
            'STRIPE_ORDER_LINK_RECOVERED',
            sprintf( 'Vínculo PaymentIntent %s recuperado desde metadata para pedido #%d.', $pi_id, $order_id ),
            [ 'order_id' => $order_id, 'payment_intent' => $pi_id ]
        );
        return $order;
    }

    /**
     * Busca un pedido de WooCommerce por el ID de PaymentIntent de Stripe.
     *
     * @param string $pi_id ID del PaymentIntent (pi_...).
     * @return WC_Order|null
     */
    private static function find_order_by_payment_intent( string $pi_id ): ?WC_Order {
        if ( empty( $pi_id ) ) {
            return null;
        }

        $orders = wc_get_orders( [
            'meta_key'   => '_ltms_stripe_payment_intent_id',
            'meta_value' => $pi_id,
            'limit'      => 1,
            'return'     => 'objects',
        ] );

        if ( ! empty( $orders ) && $orders[0] instanceof WC_Order ) {
            return $orders[0];
        }

        return null;
    }

    /**
     * Inserta un registro en la tabla lt_webhook_logs.
     *
     * @param string $event_type Tipo de evento de Stripe.
     * @param string $body       Cuerpo raw del webhook (JSON).
     * @param string $signature  Header Stripe-Signature.
     * @return int ID del registro insertado (0 si falla).
     */
    private static function log_webhook_event( string $event_type, string $body, string $signature ): int {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->insert(
            $wpdb->prefix . 'lt_webhook_logs',
            [
                'provider'   => 'stripe',
                'event_type' => $event_type,
                'payload'    => $body,
                'signature'  => substr( $signature, 0, 255 ),
                'is_valid'   => 1,
                'status'     => 'processing',
                'order_id'   => null,
                'created_at' => class_exists( 'LTMS_Utils' ) ? LTMS_Utils::now_utc() : current_time( 'mysql', true ),
            ],
            [ '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' ]
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * Actualiza el estado de un registro de webhook en lt_webhook_logs.
     *
     * @param int    $log_id        ID del registro.
     * @param string $status        Nuevo estado: 'processed'|'failed'.
     * @param string $error_message Mensaje de error si aplica.
     * @return void
     */
    private static function update_webhook_log( int $log_id, string $status, string $error_message = '' ): void {
        if ( $log_id <= 0 ) {
            return;
        }

        global $wpdb;

        $data   = [ 'status' => $status, 'processed_at' => current_time( 'mysql', true ) ];
        $format = [ '%s', '%s' ];

        if ( ! empty( $error_message ) ) {
            $data['error_message'] = substr( $error_message, 0, 500 );
            $format[]              = '%s';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->update(
            $wpdb->prefix . 'lt_webhook_logs',
            $data,
            [ 'id' => $log_id ],
            $format,
            [ '%d' ]
        );
    }

    /**
     * Obtiene el webhook secret configurado en la pasarela WooCommerce.
     *
     * @return string
     */
    private static function get_webhook_secret(): string {
        // M-202: WC() puede no estar disponible en contextos tempranos (cron, WP-CLI,
        // antes de woocommerce_init). Guard defensivo para evitar fatal PHP.
        if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->payment_gateways ) {
            return LTMS_Core_Security::maybe_decrypt( (string) LTMS_Core_Config::get( 'ltms_stripe_webhook_secret', '' ) );
        }

        try {
            $gateways = WC()->payment_gateways()->payment_gateways();
            if ( isset( $gateways['ltms_stripe'] ) ) {
                return LTMS_Core_Security::maybe_decrypt( (string) $gateways['ltms_stripe']->get_option( 'webhook_secret', '' ) );
            }
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::warning(
                'STRIPE_WEBHOOK_SECRET_FETCH_FAIL',
                'Error al obtener webhook secret desde WC gateways: ' . $e->getMessage()
            );
        }

        // Fallback: leer desde LTMS_Core_Config.
        return LTMS_Core_Security::maybe_decrypt( (string) LTMS_Core_Config::get( 'ltms_stripe_webhook_secret', '' ) );
    }

    /**
     * Resuelve la IP del cliente para rate limiting (API-BUG-19).
     * Respeta la cabecera X-Forwarded-For si el request llega vía proxy/CDN.
     *
     * @return string
     */
    private static function client_ip(): string {
        // WH3 FIX (v2.8.9): delegar a LTMS_Core_Security::get_client_ip_safe()
        // que valida trusted proxies antes de confiar en X-Forwarded-For.
        if ( class_exists( 'LTMS_Core_Security' ) ) {
            return LTMS_Core_Security::get_client_ip_safe();
        }
        // Fallback defensivo.
        return sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' );
    }
}
