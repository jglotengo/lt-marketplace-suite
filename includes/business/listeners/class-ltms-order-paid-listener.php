<?php
/**
 * LTMS Order Paid Listener - Orquestador Principal de Ventas
 *
 * Escucha el evento woocommerce_payment_complete y coordina:
 * 1. Cálculo y acreditación de comisiones al vendedor
 * 2. Sincronización con Siigo (factura electrónica)
 * 3. Notificación al vendedor
 * 4. Registro de la venta en la red de referidos
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business/listeners
 * @version    1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Order_Paid_Listener
 */
final class LTMS_Order_Paid_Listener {

    use LTMS_Logger_Aware;

    /**
     * Registra los hooks del listener.
     *
     * @return void
     */
    public static function init(): void {
        add_action( 'woocommerce_payment_complete', [ __CLASS__, 'on_order_paid' ], 10, 1 );
        add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'on_order_paid' ], 10, 1 );
        add_action( 'woocommerce_checkout_order_created', [ __CLASS__, 'save_absorbed_shipping_quote' ] );

        // v2.8.4: persistir cotización SHARED (cliente paga %, vendor absorbe resto).
        add_action( 'woocommerce_checkout_order_created', [ __CLASS__, 'save_shared_shipping_quote' ] );

        // AUDIT-SHIPPING-ENGINE #12 FIX: persistir Uber quote_id en el order
        // al crear el pedido (no solo en sesión que se pierde en redirects PSE).
        add_action( 'woocommerce_checkout_order_created', [ __CLASS__, 'persist_uber_quote_id' ] );
    }

    /**
     * DR2-P1-03: política única para todos los listeners financieros.
     * payment_complete certifica el pago; status_completed exige is_paid() salvo
     * métodos offline cuya transición manual del admin confirma el cobro.
     */
    public static function should_process_paid_order( \WC_Order $order, string $hook = '' ): bool {
        if ( $hook === '' && function_exists( 'current_filter' ) ) {
            $hook = (string) current_filter();
        }
        if ( $hook === 'woocommerce_payment_complete' ) {
            return true;
        }
        if ( $hook !== 'woocommerce_order_status_completed' ) {
            return false; // DR2-REVIEW-P2: contexto desconocido = fail-closed.
        }
        if ( $order->is_paid() ) {
            return true;
        }
        return in_array( (string) $order->get_payment_method(), [ 'cod', 'bacs', 'cheque' ], true );
    }

    /** Indica si split y todos los efectos posteriores terminaron. */
    public static function is_order_processing_complete( int $order_id ): bool {
        return get_post_meta( $order_id, '_ltms_order_paid_effects_completed', true ) === 'yes';
    }

    /**
     * Evidencia durable de split/crédito. Cualquier fila o error de consulta
     * bloquea el reclaim stale: la ausencia de prueba nunca habilita dinero nuevo.
     */
    private static function stale_claim_has_financial_evidence( int $order_id ): bool {
        global $wpdb;

        $wallet_evidence = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
             WHERE order_id = %d AND status = 'completed'
               AND (reference LIKE %s OR reference LIKE %s OR reference LIKE %s OR reference = %s)
             LIMIT 1",
            $order_id,
            'os_credit_o' . $order_id . '_v%',
            'cp_hold_credit_o' . $order_id . '_v%',
            'cp_hold_hold_o' . $order_id . '_v%',
            'cp_hold_credit_o' . $order_id
        ) );
        if ( $wallet_evidence > 0 || (string) ( $wpdb->last_error ?? '' ) !== '' ) {
            return true;
        }

        $commission_evidence = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM `{$wpdb->prefix}lt_commissions`
             WHERE order_id = %d AND status IN ('paid','approved') AND type != 'refund_adjustment'
             ORDER BY id ASC LIMIT 1",
            $order_id
        ) );
        return $commission_evidence > 0 || (string) ( $wpdb->last_error ?? '' ) !== '';
    }

    /**
     * Manejador principal del pago completado.
     *
     * @param int $order_id ID del pedido de WooCommerce.
     * @return void
     */
    public static function on_order_paid( int $order_id, string $hook = '' ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order instanceof \WC_Order ) {
            return;
        }

        // AUDIT-FUNNEL-POST-05 FIX (P0 — fuga de dinero): este listener se dispara
        // tanto por woocommerce_payment_complete (confianza: el gateway confirmó)
        // como por woocommerce_order_status_completed (cualquier proceso puede
        // forzar la transición: vendor desde el panel de dashboard-logic, crons
        // de tracking, webhooks de carriers). Antes, una orden IMPAGA marcada
        // 'completed' acreditaba comisiones + creaba hold → con producto digital
        // el hold se libera a los 5 días → retirable → fraude directo del vendor.
        // Regla: en el path status_completed, solo procesar si el pedido está
        // pagado O usa un método offline legítimo (cod/bacs/cheque) cuyo flujo WC
        // estándar ES marcar manualmente (el admin confirma la entrega del dinero).
        // El check corre ANTES del claim atómico: si bloquea, el flag queda en '0'
        // y el trigger legítimo posterior (webhook → payment_complete) procesa.
        if ( ! self::should_process_paid_order( $order, $hook ) ) {
            LTMS_Core_Logger::critical(
                'ORDER_PAID_UNPAID_ORDER_BLOCKED',
                sprintf(
                    'Pedido #%s marcado completed SIN pago (método: %s) — split de comisiones BLOQUEADO para prevenir acreditación sobre dinero no recibido.',
                    $order->get_order_number(),
                    (string) $order->get_payment_method() ?: '(none)'
                ),
                [ 'order_id' => $order_id ]
            );
            return;
        }

        // MONEY-E2E-PAID-EFFECTS-001: un replay ya finalizado es no-op. Un
        // COMMIT indeterminado exige conciliación y nunca se reintenta ciego.
        if ( self::is_order_processing_complete( $order_id ) ) {
            return;
        }
        if ( get_post_meta( $order_id, '_ltms_commissions_processed', true ) === 'indeterminate' ) {
            return;
        }

        // H-4 FIX: atomic SQL claim to prevent double-processing race condition.
        // The previous get_post_meta() + update_meta_data() pattern was
        // non-atomic: two concurrent processes (e.g. woocommerce_payment_complete
        // + woocommerce_order_status_completed firing in parallel, or a cron +
        // a webhook) could both read '0', both proceed past the guard, and both
        // credit commissions → double payouts / double Siigo invoices.
        //
        // We ensure the meta row exists (add_post_meta with unique=true is a
        // no-op if it already exists), then atomically flip it from '0' to '1'
        // via a conditional UPDATE. The UPDATE is serialized at the row level
        // by InnoDB, so only ONE concurrent process gets a non-zero affected
        // row count; the others see 0 and bail.
        global $wpdb;
        add_post_meta( $order_id, '_ltms_commissions_processed', '0', true );

        // Un worker vivo conserva el lock aunque supere 300s. Solo un crash
        // (que libera la conexión) permite recuperar su claim stale.
        $lock_name = 'ltms_order_paid_' . $order_id;
        $locked    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
        if ( (int) $locked !== 1 ) {
            LTMS_Core_Logger::critical(
                'ORDER_PAID_LOCK_FAILED',
                sprintf( 'Pedido #%d: no se pudo adquirir el lock del pipeline de efectos.', $order_id ),
                [ 'order_id' => $order_id ]
            );
            return;
        }

        try {
        if ( self::is_order_processing_complete( $order_id ) ) {
            return;
        }
        // Lectura autoritativa bajo lock: post_meta cache puede conservar '0'
        // mientras DB ya contiene un token stale recuperable.
        $existing_claim = $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
            $order_id,
            '_ltms_commissions_processed'
        ) );
        if ( null === $existing_claim && (string) ( $wpdb->last_error ?? '' ) !== '' ) {
            LTMS_Core_Logger::critical(
                'ORDER_PAID_CLAIM_READ_FAILED',
                sprintf( 'Pedido #%d: no se pudo leer el claim autoritativo. last_error=%s', $order_id, $wpdb->last_error ),
                [ 'order_id' => $order_id ]
            );
            return;
        }
        $existing_claim = null === $existing_claim ? '0' : (string) $existing_claim;
        if ( $existing_claim === 'indeterminate' ) {
            return;
        }
        if ( $existing_claim === '1' ) {
            $claim_protocol = $wpdb->get_var( $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
                $order_id,
                '_ltms_order_paid_claim_protocol'
            ) );
            if ( null === $claim_protocol && (string) ( $wpdb->last_error ?? '' ) !== '' ) {
                LTMS_Core_Logger::critical(
                    'ORDER_PAID_PROTOCOL_READ_FAILED',
                    sprintf( 'Pedido #%d: no se pudo leer el protocolo del claim.', $order_id ),
                    [ 'order_id' => $order_id ]
                );
                return;
            }
            if ( $claim_protocol === 'v2' ) {
                // Protocolo nuevo: claim=1 se escribió tras TODO el pipeline.
                update_post_meta( $order_id, '_ltms_order_paid_effects_completed', 'yes' );
                return;
            }
            // Legacy: claim=1 se escribía ANTES del split. No hay evidencia
            // suficiente para marcarlo completo ni para reejecutarlo a ciegas.
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = 'indeterminate' WHERE post_id = %d AND meta_key = %s AND meta_value = '1'",
                $order_id,
                '_ltms_commissions_processed'
            ) );
            LTMS_Core_Logger::critical(
                'ORDER_PAID_LEGACY_CLAIM_NEEDS_RECONCILIATION',
                sprintf( 'Pedido #%d: claim=1 heredado sin protocolo v2 ni marcador de efectos. Revisión manual obligatoria.', $order_id ),
                [ 'order_id' => $order_id ]
            );
            return;
        }

        $claim_token  = (int) floor( microtime( true ) * 1000000 );
        $stale_before = (int) floor( ( microtime( true ) - 300 ) * 1000000 );
        if (
            is_numeric( $existing_claim )
            && (int) $existing_claim > 1
            && (int) $existing_claim < $stale_before
            && self::stale_claim_has_financial_evidence( $order_id )
        ) {
            // Un COMMIT_UNKNOWN que dejó evidencia, o evidencia parcial, jamás
            // se reintenta: solo ausencia total de split permite reclaim automático.
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = 'indeterminate' WHERE post_id = %d AND meta_key = %s AND meta_value = %d",
                $order_id,
                '_ltms_commissions_processed',
                (int) $existing_claim
            ) );
            LTMS_Core_Logger::critical(
                'ORDER_PAID_STALE_EVIDENCE_NEEDS_RECONCILIATION',
                sprintf( 'Pedido #%d: claim stale con evidencia financiera persistida. Retry automático bloqueado.', $order_id ),
                [ 'order_id' => $order_id ]
            );
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $claimed = $wpdb->query( $wpdb->prepare(
            // MONEY-E2E-PAID-EFFECTS-001: token propietario = procesamiento.
            "UPDATE {$wpdb->postmeta} SET meta_value = %d WHERE post_id = %d AND meta_key = %s AND (meta_value IS NULL OR meta_value = '0' OR (meta_value NOT IN ('1','indeterminate') AND CAST(meta_value AS UNSIGNED) > 0 AND CAST(meta_value AS UNSIGNED) < %d))",
            $claim_token,
            $order_id,
            '_ltms_commissions_processed',
            $stale_before
        ) );
        // CICLO17-P1-OP-046 FIX: el check `if ( ! $claimed )` original
        // no distinguia entre 0 (filas afectadas = ya reclamado por otro
        // proceso, OK) y false (error DB con last_error). Si $wpdb->query
        // retorna false (DB timeout, deadlock, replica lag, etc.), se
        // hacia return silencioso -> el pedido NUNCA se procesa (no
        // comisiones, no Siigo, no notif al vendor, no shipping, no
        // ledger) y el admin no se entera del fallo transitorio -> el
        // pedido queda en limbo sin facturacion electronica DIAN/SAT
        // (requisito regulatorio) ni acreditacion al vendor (dinero
        // perdido). Patron recurrente Ciclos 5-16.
        // Fix: distinguir false (error DB -> log critico + return) de
        // 0 (ya reclamado -> return silencioso, OK). Log critico
        // ORDER_PAID_ATOMIC_CLAIM_DB_FAILED con SQL de reconciliacion
        // manual para que el admin pueda reintentar el pedido a mano.
        if ( false === $claimed ) {
            LTMS_Core_Logger::critical(
                'ORDER_PAID_ATOMIC_CLAIM_DB_FAILED',
                sprintf(
                    'Order #%d: atomic claim UPDATE failed (DB error). last_error=%s. El pedido NO se procesa -> sin comisiones, sin Siigo, sin notif, sin shipping, sin ledger. Reconciliacion manual: UPDATE %spostmeta SET meta_value=\'0\' WHERE post_id=%d AND meta_key=\'_ltms_commissions_processed\' (reset flag) + disparar on_order_paid(%d) via wp-cli: wp eval "do_action(woocommerce_payment_complete, %d);".',
                    $order_id,
                    $wpdb->last_error ?: '(no error)',
                    $wpdb->prefix,
                    $order_id,
                    $order_id,
                    $order_id
                ),
                [
                    'order_id'   => $order_id,
                    'last_error' => $wpdb->last_error ?: '(no error)',
                    'claimed'    => var_export( $claimed, true ),
                ]
            );
            return; // No procesar - error DB, retry manual necesario
        }
        if ( 0 === (int) $claimed ) {
            return; // Already claimed by another process (0 filas afectadas)
        }

        // DR2-P0-05: si el split transaccional falla, permitir retry y NO
        // ejecutar facturación, notificaciones, envíos ni ledger como si hubiera
        // comisiones comprometidas. Los errores post-commit no resetean el claim.
        $commission_result = self::process_commissions( $order );
        if ( $commission_result === null ) {
            // COMMIT/ROLLBACK indeterminado: solo el propietario puede marcarlo
            // y el estado debe verificarse para no ocultar un fallo de escritura.
            $indeterminate = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = 'indeterminate' WHERE post_id = %d AND meta_key = %s AND meta_value = %d",
                $order_id,
                '_ltms_commissions_processed',
                $claim_token
            ) );
            if ( false === $indeterminate || ( 0 === (int) $indeterminate && get_post_meta( $order_id, '_ltms_commissions_processed', true ) !== 'indeterminate' ) ) {
                LTMS_Core_Logger::critical(
                    'ORDER_PAID_INDETERMINATE_MARK_FAILED',
                    sprintf( 'Pedido #%d: no se pudo persistir indeterminate. NO reintentar automáticamente; reconciliación manual urgente.', $order_id ),
                    [ 'order_id' => $order_id, 'last_error' => $wpdb->last_error ?: '(sin error)' ]
                );
            }
            return;
        }
        if ( $commission_result === false ) {
            $reset = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = '0' WHERE post_id = %d AND meta_key = %s AND meta_value = %d",
                $order_id,
                '_ltms_commissions_processed',
                $claim_token
            ) );
            if ( false === $reset || 0 === (int) $reset ) {
                LTMS_Core_Logger::critical(
                    'COMMISSION_CLAIM_RESET_FAILED',
                    sprintf( 'Order #%d: split falló y el claim no pudo restablecerse. Reconciliación manual requerida. last_error=%s', $order_id, $wpdb->last_error ?: '(sin error)' ),
                    [ 'order_id' => $order_id, 'reset' => $reset ]
                );
            }
            return;
        }

        self::schedule_invoice_sync( $order );
        self::notify_vendor( $order );
        self::debit_absorbed_shipping( $order );

        // AUDIT-SHIPPING-ENGINE #4 FIX: crear envíos Heka/Uber automáticamente
        // cuando el pedido se paga y el método de envío corresponde.
        self::auto_create_shipments( $order );

        // AUDIT-SHIPPING-FINANCE FIX: registrar el costo logístico del carrier
        // en el ledger del marketplace (Lo Tengo) para conciliación.
        self::record_carrier_shipping_cost( $order );

        // Marcar completado solo después de TODO el pipeline. v2 distingue los
        // claims nuevos de los 1 heredados que se escribían antes del split.
        $protocol_written = update_post_meta( $order_id, '_ltms_order_paid_claim_protocol', 'v2' );
        if ( false === $protocol_written ) {
            LTMS_Core_Logger::critical(
                'ORDER_PAID_PROTOCOL_MARK_FAILED',
                sprintf( 'Pedido #%d: no se pudo persistir el protocolo v2 del claim.', $order_id ),
                [ 'order_id' => $order_id ]
            );
            return;
        }
        $completed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->postmeta} SET meta_value = '1' WHERE post_id = %d AND meta_key = %s AND meta_value = %d",
            $order_id,
            '_ltms_commissions_processed',
            $claim_token
        ) );
        if ( false === $completed || ( 0 === (int) $completed && get_post_meta( $order_id, '_ltms_commissions_processed', true ) !== '1' ) ) {
            LTMS_Core_Logger::critical(
                'ORDER_PAID_COMPLETION_CLAIM_FAILED',
                sprintf( 'Pedido #%d: pipeline ejecutado pero no se pudo marcar el claim como completado. Retry requerido.', $order_id ),
                [ 'order_id' => $order_id, 'last_error' => $wpdb->last_error ?: '(sin error)' ]
            );
            return;
        }
        $effects_written = update_post_meta( $order_id, '_ltms_order_paid_effects_completed', 'yes' );
        if ( false === $effects_written && ! self::is_order_processing_complete( $order_id ) ) {
            LTMS_Core_Logger::critical(
                'ORDER_PAID_EFFECTS_MARK_FAILED',
                sprintf( 'Pedido #%d: no se pudo persistir el marcador de efectos completos.', $order_id ),
                [ 'order_id' => $order_id ]
            );
            return;
        }

        LTMS_Core_Logger::info(
            'ORDER_PAID_PROCESSED',
            sprintf( 'Pedido #%s procesado por LTMS', $order->get_order_number() ),
            [ 'order_id' => $order_id, 'total' => $order->get_total() ]
        );
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    /**
     * Calcula y acredita comisiones en las billeteras de los vendedores.
     *
     * @param \WC_Order $order Pedido pagado.
     * @return bool|null false=retry, null=estado indeterminado que exige reconciliación.
     */
    private static function process_commissions( \WC_Order $order ): ?bool {
        if ( ! class_exists( 'LTMS_Business_Order_Split' ) ) {
            LTMS_Core_Logger::critical(
                'COMMISSION_PROCESSOR_UNAVAILABLE',
                sprintf( 'Order Split no disponible para pedido #%d.', $order->get_id() )
            );
            return false;
        }

        try {
            LTMS_Business_Order_Split::process( $order );
            return true;
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::error(
                'COMMISSION_PROCESS_FAILED',
                sprintf( 'Error procesando comisiones del pedido #%d: %s', $order->get_id(), $e->getMessage() ),
                [ 'order_id' => $order->get_id() ]
            );
            if ( str_starts_with( $e->getMessage(), 'ORDER_SPLIT_COMMIT_UNKNOWN:' ) || str_starts_with( $e->getMessage(), 'ORDER_SPLIT_ROLLBACK_FAILED:' ) ) {
                LTMS_Core_Logger::critical(
                    'COMMISSION_TRANSACTION_INDETERMINATE',
                    sprintf( 'Pedido #%d: transacción indeterminada. Sin reset ni efectos posteriores; reconciliación manual obligatoria: %s', $order->get_id(), $e->getMessage() ),
                    [ 'order_id' => $order->get_id() ]
                );
                return null;
            }

            if ( str_starts_with( $e->getMessage(), 'ORDER_SPLIT_POST_COMMIT_FAILED:' ) ) {
                // El split ya es idempotente; NO marcar efectos completos si una
                // fase posterior falló. Reset del token propio para retry controlado.
                LTMS_Core_Logger::critical(
                    'COMMISSION_POST_COMMIT_ERROR',
                    sprintf( 'Pedido #%d: error posterior al COMMIT del split: %s', $order->get_id(), $e->getMessage() ),
                    [ 'order_id' => $order_id ]
                );
                return false;
            }

            // TX_FAILED y cualquier excepción previa a esa frontera permiten retry.
            return false;
        }
    }

    /**
     * Programa la sincronización con Siigo en la cola de trabajos (async).
     *
     * @param \WC_Order $order Pedido pagado.
     * @return void
     */
    private static function schedule_invoice_sync( \WC_Order $order ): void {
        $siigo_enabled = LTMS_Core_Config::get( 'ltms_siigo_enabled', 'no' );
        if ( $siigo_enabled !== 'yes' ) {
            return;
        }

        // Programar async para no bloquear el proceso de pago
        if ( function_exists( 'as_schedule_single_action' ) ) {
            as_schedule_single_action(
                time() + 30, // 30 segundos de delay para que el pedido se guarde completamente
                'ltms_sync_siigo_invoice',
                [ 'order_id' => $order->get_id() ],
                'ltms-siigo'
            );
        } else {
            // Fallback: agregar a la cola propia de LTMS
            // CICLO17-P1-OP-049 FIX: el INSERT en lt_job_queue NO se
            // verificaba. Si fallaba silenciosamente (false = error DB
            // con last_error), no se agendaba la factura Siigo Y no se
            // logueaba critico -> el admin no se entera de que falló la
            // sync -> la factura electronica (requisito regulatorio
            // DIAN/SAT - Art. 30-B CFF / E.T. 437-2 CO, Res. DIAN
            // 167/2023 - PU) no se emite -> sancion regulatoria +
            // reproceso manual tardío en cierre contable. Patron
            // recurrente Ciclos 5-16. Fix: capturar $inserted_queue +
            // log critico SIIGO_INVOICE_QUEUE_INSERT_FAILED con SQL de
            // reconciliacion manual.
            global $wpdb;
            $table = $wpdb->prefix . 'lt_job_queue';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $inserted_queue = $wpdb->insert( $table, [
                'hook'         => 'ltms_sync_siigo_invoice',
                'args'         => wp_json_encode( [ 'order_id' => $order->get_id() ] ),
                'priority'     => 10,
                'status'       => 'pending',
                'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 30 ),
                'created_at'   => LTMS_Utils::now_utc(),
            ], [ '%s', '%s', '%d', '%s', '%s', '%s' ] );

            if ( false === $inserted_queue && class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical(
                    'SIIGO_INVOICE_QUEUE_INSERT_FAILED',
                    sprintf(
                        'Order #%d: failed to insert into lt_job_queue (fallback path, ActionScheduler no disponible). last_error=%s. La factura electronica Siigo NO se agendo -> posible omision regulatoria DIAN/SAT (Art. 30-B CFF / E.T. 437-2). Reconciliacion manual: INSERT INTO %slt_job_queue (hook, args, priority, status, scheduled_at, created_at) VALUES (\'ltms_sync_siigo_invoice\', %s, 10, \'pending\', \'%s\', UTC_TIMESTAMP()) + disparar el hook via wp-cli: wp eval "do_action(\'ltms_sync_siigo_invoice\', %d);".',
                        $order->get_id(),
                        $wpdb->last_error ?: '(no error)',
                        $wpdb->prefix,
                        wp_json_encode( [ 'order_id' => $order->get_id() ] ),
                        gmdate( 'Y-m-d H:i:s', time() + 30 ),
                        $order->get_id()
                    ),
                    [
                        'order_id'   => $order->get_id(),
                        'last_error' => $wpdb->last_error ?: '(no error)',
                        'inserted'   => var_export( $inserted_queue, true ),
                    ]
                );
            }
        }
    }

    /**
     * Guarda la cotización de envío absorbido en la meta del pedido.
     *
     * @param \WC_Order $order
     */
    public static function save_absorbed_shipping_quote( \WC_Order $order ): void {
        try {
            $quote = WC()->session ? WC()->session->get( 'ltms_absorbed_shipping_quote' ) : null;
            if ( ! $quote ) return;
            $order->update_meta_data( '_ltms_absorbed_shipping_cost',     (float) ( $quote['cost']     ?? 0 ) );
            $order->update_meta_data( '_ltms_absorbed_shipping_provider', sanitize_text_field( $quote['provider'] ?? '' ) );
            $order->save();
            WC()->session->__unset( 'ltms_absorbed_shipping_quote' );
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::warning( 'SHIPPING_QUOTE_SAVE_FAILED', 'save_absorbed_shipping_quote: ' . $e->getMessage() );
        }
    }

    /**
     * v2.8.4: Guarda la cotización de envío SHARED (cliente paga %, vendor absorbe resto).
     *
     * Persiste en el order meta:
     *  - _ltms_shared_shipping_cost:        costo total cotizado del carrier.
     *  - _ltms_shared_customer_pays:        monto que pagó el cliente (shipping_total).
     *  - _ltms_shared_vendor_pays:          monto que el vendor debe absorber.
     *  - _ltms_shared_pct:                  % que pagó el cliente.
     *  - _ltms_shared_provider:             carrier usado.
     *
     * El débito al vendor se realiza en record_carrier_shipping_cost() →
     * record_shipping_entry() del nuevo Shipping Cost Ledger.
     *
     * @param \WC_Order $order
     */
    public static function save_shared_shipping_quote( \WC_Order $order ): void {
        try {
            $quote = WC()->session ? WC()->session->get( 'ltms_shared_shipping_quote' ) : null;
            if ( ! $quote ) return;

            $order->update_meta_data( '_ltms_shared_shipping_cost',  (float) ( $quote['cost']          ?? 0 ) );
            $order->update_meta_data( '_ltms_shared_customer_pays',  (float) ( $quote['customer_pays'] ?? 0 ) );
            $order->update_meta_data( '_ltms_shared_vendor_pays',    (float) ( $quote['vendor_pays']   ?? 0 ) );
            $order->update_meta_data( '_ltms_shared_pct',            (float) ( $quote['share_pct']     ?? 60 ) );
            $order->update_meta_data( '_ltms_shared_provider',       sanitize_text_field( $quote['provider'] ?? '' ) );
            $order->save();

            WC()->session->__unset( 'ltms_shared_shipping_quote' );
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::warning( 'SHIPPING_SHARED_SAVE_FAILED', 'save_shared_shipping_quote: ' . $e->getMessage() );
        }
    }

    /**
     * Debita el costo de envío absorbido de la billetera del vendedor.
     *
     * B-11 FIX (v2.8.3): si LTMS_Shipping_Cost_Ledger está activo, el débito
     * lo realiza record_carrier_shipping_cost() → record_shipping_entry() →
     * debit_vendor_for_shipping() con idempotency_key. Este método legacy se
     * conserva solo como fallback para evitar doble débito cuando el nuevo
     * ledger no está cargado.
     *
     * @param \WC_Order $order
     */
    private static function debit_absorbed_shipping( \WC_Order $order ): void {
        // Si el nuevo ledger está activo, el débito lo hace él (con idempotency
        // key y multi-vendor correcto). Salir sin hacer nada aquí.
        if ( class_exists( 'LTMS_Shipping_Cost_Ledger' ) ) {
            return;
        }

        try {
            $cost = (float) $order->get_meta( '_ltms_absorbed_shipping_cost' );
            if ( $cost <= 0 ) return;

            $vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
            if ( ! $vendor_id ) return;

            // AUDIT-LISTENERS-001 P1-1 FIX (Ciclo 1.5): race condition en
            // _ltms_shipping_debited. Antes, get_meta() + update_meta_data()
            // era no atómico — dos procesos concurrentes (ej. webhook +
            // woocommerce_order_status_completed, o cron retry) pueden ambos
            // leer 'false', ambos pasar el guard, ambos debitar al vendor.
            // Ahora: add_post_meta(unique=true) asegura la fila existe, y
            // un UPDATE condicional atomiza el claim (mismo patrón que el
            // H-4 FIX de on_order_paid arriba).
            global $wpdb;
            add_post_meta( $order->get_id(), '_ltms_shipping_debited', '0', true );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $shipping_claimed = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = '1' WHERE post_id = %d AND meta_key = %s AND (meta_value IS NULL OR meta_value != '1')",
                $order->get_id(), '_ltms_shipping_debited'
            ) );
            // CICLO17-P1-OP-047 FIX: mismo patron que P1-OP-046.
            // `if ( ! $shipping_claimed )` no distinguia 0 (ya
            // debited por otro proceso, OK) de false (error DB). Si
            // false, se hacia return silencioso -> no hay debito al
            // vendor Y no hay log critico -> el admin no se entera
            // del fallo transitorio (DB timeout, deadlock). Ademas
            // el flag NO se flipea a '1' (sigue en '0') -> en la
            // proxima ejecucion reintentara, pero si el error DB
            // persiste, ciclo infinito silencioso (warning nunca
            // se loguea porque no se alcanza el path de error, solo
            // el path de "ya reclamado"). Patron recurrente Ciclos
            // 5-16.
            // Fix: distinguir false (error DB -> log critico +
            // return, NO procesar el debito) de 0 (ya reclamado ->
            // return silencioso, OK). Log critico
            // SHIPPING_DEBIT_ATOMIC_CLAIM_DB_FAILED.
            if ( false === $shipping_claimed ) {
                LTMS_Core_Logger::critical(
                    'SHIPPING_DEBIT_ATOMIC_CLAIM_DB_FAILED',
                    sprintf(
                        'Order #%d: atomic claim UPDATE for shipping_debited failed (DB error). last_error=%s. No se debita el shipping absorb al vendor #%d. Reconciliacion manual: UPDATE %spostmeta SET meta_value=\'0\' WHERE post_id=%d AND meta_key=\'_ltms_shipping_debited\' + disparar debit_absorbed_shipping via wp-cli.',
                        $order->get_id(),
                        $wpdb->last_error ?: '(no error)',
                        $vendor_id,
                        $wpdb->prefix,
                        $order->get_id()
                    ),
                    [
                        'order_id'   => $order->get_id(),
                        'vendor_id'  => $vendor_id,
                        'last_error' => $wpdb->last_error ?: '(no error)',
                        'claimed'    => var_export( $shipping_claimed, true ),
                    ]
                );
                return; // No debitar - error DB, no continuar
            }
            if ( 0 === (int) $shipping_claimed ) {
                return; // Already debited by another process
            }

            if ( class_exists( 'LTMS_Business_Wallet' ) ) {
                // AUDIT-LISTENERS-001 P1-1 FIX (Ciclo 1.5): añadir
                // $currency + $idempotency_key (faltantes en M-103). Sin
                // idempotency_key, Wallet::execute_transaction() NO dedup
                // por referencia — re-ejecuciones del handler (post-meta
                // reset por retry, race ganada por procesoAlternativo, etc.)
                // generan débitos duplicados al vendor. La firma completa
                // es debit(vendor_id, amount, description, metadata,
                // order_id, currency, idempotency_key) — ver
                // includes/business/class-ltms-wallet.php:160.
                $order_currency = strtolower( $order->get_currency() ?: 'COP' );
                LTMS_Business_Wallet::debit(
                    $vendor_id,
                    $cost,
                    sprintf( __( 'Envío absorbido — Pedido #%d', 'ltms' ), $order->get_id() ),
                    [ 'type' => 'shipping_absorbed', 'order_id' => $order->get_id() ],
                    $order->get_id(),
                    $order_currency,
                    sprintf( 'shipping_absorbed_o%d', $order->get_id() )
                );
            }
        } catch ( \Throwable $e ) {
            // AUDIT-LISTENERS-001 P1-1 FIX (Ciclo 1.5): si el débito falla
            // tras el atomic claim, resetear el flag a '0' para permitir
            // retry en la próxima ejecución del handler. Sin este reset,
            // el flag quedaba en '1' permanentemente → no había path de
            // retry ante fallo transitorio (saldo insuficiente temporal,
            // DB timeout, etc.).
            global $wpdb;
            // CICLO17-P1-OP-048 FIX: el reset del flag NO se verificaba.
            // Si $wpdb->query retorna false (error DB secundario dentro
            // del catch de un error primario), el flag queda en '1' ->
            // no hay retry path: la proxima ejecucion del handler lee
            // '1' y baila -> el vendor absorb nunca se debita (dinero
            // perdido para la plataforma que absorbe el flete
            // silenciosamente). Patron recurrente Ciclos 5-16.
            // Fix: capturar $reset + check false === + log critico
            // SHIPPING_DEBIT_FLAG_RESET_FAILED (en vez de warning) con
            // SQL de reconciliacion manual para que el admin pueda
            // resetear el flag a mano.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $reset = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = '0' WHERE post_id = %d AND meta_key = %s",
                $order->get_id(), '_ltms_shipping_debited'
            ) );
            if ( false === $reset && class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical(
                    'SHIPPING_DEBIT_FLAG_RESET_FAILED',
                    sprintf(
                        'Order #%d: reset flag _ltms_shipping_debited=0 failed (DB error secundario en catch). last_error=%s. El flag sigue en \'1\' -> no hay retry path para debitar el shipping absorb al vendor #%d. Reconciliacion manual: UPDATE %spostmeta SET meta_value=\'0\' WHERE post_id=%d AND meta_key=\'_ltms_shipping_debited\' + disparar debit_absorbed_shipping via wp-cli.',
                        $order->get_id(),
                        $wpdb->last_error ?: '(no error)',
                        $order->get_meta( '_ltms_vendor_id' ) ?: 0,
                        $wpdb->prefix,
                        $order->get_id()
                    ),
                    [
                        'order_id'   => $order->get_id(),
                        'vendor_id'  => $order->get_meta( '_ltms_vendor_id' ) ?: 0,
                        'last_error' => $wpdb->last_error ?: '(no error)',
                        'reset'      => var_export( $reset, true ),
                    ]
                );
            }
            LTMS_Core_Logger::warning( 'SHIPPING_DEBIT_FAILED', 'debit_absorbed_shipping order #' . $order->get_id() . ': ' . $e->getMessage() );
        }
    }

    /**
     * AUDIT-SHIPPING-ENGINE #4 FIX: crea envíos Heka/Uber automáticamente
     * cuando el pedido se paga y el método de envío corresponde.
     *
     * Antes las APIs create_shipment (Heka) y create_delivery (Uber)
     * nunca eran llamadas desde código de producción — los clientes
     * pagaban pero no se generaba el envío real.
     *
     * @param \WC_Order $order
     * @return void
     */
    private static function auto_create_shipments( \WC_Order $order ): void {
        foreach ( $order->get_shipping_methods() as $method ) {
            $method_id = $method->get_method_id();
            $vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );

            // ── Heka ──────────────────────────────────────────────────
            if ( strpos( $method_id, 'heka' ) !== false && class_exists( 'LTMS_Api_Heka' ) ) {
                try {
                    $api_key_raw = LTMS_Core_Config::get( 'ltms_heka_api_key', '' );
                    $api_key = class_exists( 'LTMS_Core_Security' )
                        ? LTMS_Core_Security::maybe_decrypt( $api_key_raw ) : $api_key_raw;

                    if ( empty( $api_key ) ) {
                        LTMS_Core_Logger::warning( 'HEKA_AUTO_CREATE_SKIP', 'API key not configured' );
                        continue;
                    }

                    $api = new LTMS_Api_Heka( $api_key );
                    $result = $api->create_shipment( [
                        'order_id'    => $order->get_id(),
                        'vendor_id'   => $vendor_id,
                        'customer'    => [
                            'name'    => $order->get_formatted_billing_full_name(),
                            'phone'   => $order->get_billing_phone(),
                            'email'   => $order->get_billing_email(),
                        ],
                        'destination' => [
                            'address' => $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2(),
                            'city'    => $order->get_shipping_city(),
                            'state'   => $order->get_shipping_state(),
                            'postcode'=> $order->get_shipping_postcode(),
                            'country' => $order->get_shipping_country(),
                        ],
                        'items'       => self::build_shipment_items( $order ),
                    ] );

                    if ( ! empty( $result['tracking_number'] ) || ! empty( $result['guia'] ) ) {
                        $tracking = $result['tracking_number'] ?? $result['guia'] ?? '';
                        $order->update_meta_data( '_ltms_heka_tracking', $tracking );
                        $order->update_meta_data( '_ltms_heka_status', 'created' );
                        $order->save();

                        // SHP-LEDGER-HEK-001 FIX: notificar al Shipping Cost
                        // Ledger que la guía Heka fue creada — el entry pasa de
                        // 'quoted' a 'shipped' con tracking. Sin esto el ledger
                        // quedaba en quoted y la conciliación no avanzaba.
                        do_action( 'ltms_shipment_created', $order->get_id(), $tracking, 'heka' );

                        // TRACKING-SYNC: actualizar metas genéricas para buyer tracking.
                        if ( class_exists( 'LTMS_Vendor_Shipments' ) ) {
                            LTMS_Vendor_Shipments::sync_generic_tracking_metas( $order );
                        }

                        LTMS_Core_Logger::info( 'HEKA_SHIPMENT_CREATED',
                            sprintf( 'Order #%d: Heka shipment created (tracking: %s)', $order->get_id(), $tracking ) );
                    }
                } catch ( \Throwable $e ) {
                    LTMS_Core_Logger::error( 'HEKA_AUTO_CREATE_FAILED',
                        sprintf( 'Order #%d: %s', $order->get_id(), $e->getMessage() ) );
                }
                continue;
            }

            // ── Uber Direct ───────────────────────────────────────────
            if ( strpos( $method_id, 'uber' ) !== false && class_exists( 'LTMS_Api_Uber' ) ) {
                try {
                    // AUDIT-SHIPPING-ENGINE #12 FIX: recuperar quote_id del order meta.
                    $quote_id = $order->get_meta( '_ltms_uber_quote_id' );
                    if ( empty( $quote_id ) ) {
                        LTMS_Core_Logger::warning( 'UBER_AUTO_CREATE_SKIP',
                            sprintf( 'Order #%d: no quote_id stored — cannot create delivery', $order->get_id() ) );
                        continue;
                    }

                    $api = LTMS_Api_Factory::get( 'uber' );
                    $result = $api->create_delivery( $quote_id, [
                        'order_id'    => $order->get_id(),
                        'external_id' => (string) $order->get_id(),
                    ] );

                    if ( ! empty( $result['id'] ) ) {
                        $order->update_meta_data( '_ltms_uber_delivery_id', $result['id'] );
                        $order->update_meta_data( '_ltms_uber_status', 'created' );
                        $order->save();

                        // SHP-LEDGER-UBR-001 FIX: notificar al Shipping Cost
                        // Ledger que el delivery Uber fue creado — el entry
                        // pasa de 'quoted' a 'shipped' con tracking. Sin esto
                        // el ledger quedaba en quoted y no conciliaba.
                        do_action( 'ltms_shipment_created', $order->get_id(), (string) $result['id'], 'uber_direct' );

                        LTMS_Core_Logger::info( 'UBER_DELIVERY_CREATED',
                            sprintf( 'Order #%d: Uber delivery created (id: %s)', $order->get_id(), $result['id'] ) );
                    }
                } catch ( \Throwable $e ) {
                    LTMS_Core_Logger::error( 'UBER_AUTO_CREATE_FAILED',
                        sprintf( 'Order #%d: %s', $order->get_id(), $e->getMessage() ) );
                }
                continue;
            }

            // ── 99Envios Integration ─────────────────────────────────────────
            // AVW-004 (AUDIT-SHIPPING-AVE-2026-12-28/30): generación de guía
            // 99Envios vía la API de integración (preenvio) — requiere que
            // `ltms_99envios_integration_enabled` sea 'yes' y que las
            // credenciales JWT (email + password) estén configuradas.
            if ( strpos( $method_id, '99envios' ) !== false
                && 'yes' === (string) LTMS_Core_Config::get( 'ltms_99envios_integration_enabled', 'no' )
                && class_exists( 'LTMS_Api_99Envios_Integration' ) ) {
                try {
                    /** @var \LTMS_Api_99Envios_Integration $api */
                    $api = LTMS_Api_Factory::get( '99envios_integration' );
                    $result = $api->create_guide( [
                        'order_id'        => $order->get_id(),
                        'carrier'         => 'interrapidisimo',
                        'weight_kg'       => array_sum( array_map( fn( $i ) => ( $i['data'] ? (float) $i['data']->get_weight() : 0.5 ) * $i['quantity'], $order->get_items() ) ) ?: 1,
                        'declared_value'  => (float) $order->get_total(),
                        'contents'        => 'Productos LTMS order #' . $order->get_id(),
                        'contraentrega'   => false,
                        'dest_name'       => $order->get_shipping_first_name(),
                        'dest_last_name'  => $order->get_shipping_last_name(),
                        'dest_doc_type'   => 'CC',
                        'dest_doc_number' => preg_replace( '/\D/', '', $order->get_billing_phone() ?: '0' ),
                        'dest_phone'      => $order->get_billing_phone(),
                        'dest_address'    => $order->get_shipping_address_1() . ( $order->get_shipping_address_2() ? ' ' . $order->get_shipping_address_2() : '' ),
                        'dest_city'       => $order->get_shipping_city() ?: 'Bogotá',
                        'dest_email'      => $order->get_billing_email(),
                    ] );

                    $numguia = (string) ( $result['guia'] ?? $result['numeroGuia'] ?? $result['tracking_number'] ?? '' );
                    if ( $numguia !== '' ) {
                        $order->update_meta_data( '_ltms_99envios_tracking', $numguia );
                        $order->update_meta_data( '_ltms_99envios_status', 'created' );
                        $order->save();

                        // SHP-LEDGER-99V-001: notificar al ledger.
                        do_action( 'ltms_shipment_created', $order->get_id(), $numguia, '99envios' );

                        LTMS_Core_Logger::info( '99ENVIOS_GUIDE_CREATED',
                            sprintf( 'Order #%d: 99Envios guide created (numguia: %s)', $order->get_id(), $numguia ) );
                    } else {
                        LTMS_Core_Logger::warning( '99ENVIOS_GUIDE_EMPTY',
                            sprintf( 'Order #%d: preenvio succeeded but no guide number in response: %s', $order->get_id(), wp_json_encode( array_keys( $result ) ) ) );
                    }
                } catch ( \Throwable $e ) {
                    LTMS_Core_Logger::error( '99ENVIOS_AUTO_CREATE_FAILED',
                        sprintf( 'Order #%d: %s', $order->get_id(), $e->getMessage() ) );
                }
                continue;
            }
        }
    }

    /**
     * AUDIT-SHIPPING-ENGINE #12 FIX: persiste el Uber quote_id del carrito
     * al order meta. Antes el quote_id solo vivía en WC()->session y se
     * perdía en redirects PSE/bank transfer/OXXO → create_delivery fallaba.
     *
     * @param \WC_Order $order
     * @return void
     */
    public static function persist_uber_quote_id( \WC_Order $order ): void {
        try {
            $session = WC()->session;
            if ( ! $session ) return;

            $quote_id = $session->get( 'ltms_uber_quote_id' );
            if ( $quote_id ) {
                $order->update_meta_data( '_ltms_uber_quote_id', sanitize_text_field( $quote_id ) );
                $order->save();
            }
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::warning( 'UBER_QUOTE_PERSIST_FAILED', $e->getMessage() );
        }
    }

    /**
     * Helper: construye array de items para create_shipment.
     *
     * @param \WC_Order $order
     * @return array
     */
    private static function build_shipment_items( \WC_Order $order ): array {
        $items = [];
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            $items[] = [
                'name'     => $item->get_name(),
                'quantity' => $item->get_quantity(),
                'weight'   => $product ? (float) $product->get_weight() : 0,
                'price'    => (float) $item->get_total(),
            ];
        }
        return $items;
    }

    /**
     * AUDIT-SHIPPING-FINANCE v2 FIX (B-01..B-12): delega al Shipping Cost Ledger
     * centralizado para registro, conciliación y control de costos logísticos.
     *
     * PROBLEMA IDENTIFICADO (brechas críticas B-01..B-12):
     * - B-01: `defined('FOUNDATION_VENDOR_ID')` retornaba false (constante de
     *   clase, no global) → el ledger de la plataforma NUNCA se escribía.
     * - B-02: Sin tabla dedicada → imposible conciliar.
     * - B-03: Multi-vendor: se debitaba todo al `_ltms_vendor_id` del pedido,
     *   pero pedidos multi-vendor tienen varias líneas de envío con distintos
     *   vendedores → vendor equivocado paga.
     * - B-04: Sin captura del costo REAL del carrier (solo cotización).
     * - B-05: Sin import de facturas del carrier → sin conciliación.
     * - B-06: Sin presupuestos por vendedor → vendor puede absorber fletes
     *   infinitos y generar deuda incobrable.
     * - B-07: Sin verificación pre-checkout → vendor con wallet vacío sigue
     *   generando envíos absorbed.
     * - B-08: Sin workflow de disputas cuando carrier cobra de más.
     * - B-09: Sin alertas (vendor sobre presupuesto, varianza, SLA disputas).
     * - B-10: Vendor no ve estado de cuenta de fletes.
     * - B-11: Sin idempotency key → doble registro en retries de cron.
     * - B-12: Sin tracking de costo real vs cotización por carrier (sin
     *   inteligencia comercial para renegociar tarifas).
     *
     * SOLUCIÓN: delegar al nuevo `LTMS_Shipping_Cost_Ledger` que:
     *  - Usa tabla dedicada `lt_shipping_cost_ledger` (1 fila por servicio).
     *  - Soporta multi-vendor (1 entry por shipping line).
     *  - Aplica idempotency_key (re-ejecuciones no duplican).
     *  - Usa correctamente FOUNDATION_VENDOR_ID como class constant.
     *  - Captura costo REAL cuando llega la factura del carrier (import CSV).
     *  - Calcula varianza automática (real - quote).
     *  - Abre disputas automáticas cuando varianza > tolerancia.
     *  - Ajusta el cargo al vendor cuando real ≠ quote.
     *  - Verifica presupuesto del vendor pre-checkout.
     *
     * @param \WC_Order $order
     * @return void
     */
    private static function record_carrier_shipping_cost( \WC_Order $order ): void {
        if ( ! class_exists( 'LTMS_Shipping_Cost_Ledger' ) ) {
            // Fallback al método legacy si la nueva clase no está cargada
            // (no debería pasar, pero defensive).
            self::record_carrier_shipping_cost_legacy( $order );
            return;
        }

        try {
            $entries = LTMS_Shipping_Cost_Ledger::record_shipping_entry( $order );

            // Migrar el comportamiento del debit_absorbed_shipping legacy:
            // si el nuevo ledger ya debitó (dentro de record_shipping_entry),
            // marcar el flag legacy para que el método antiguo no lo duplique.
            if ( ! empty( $entries ) ) {
                $order->update_meta_data( '_ltms_shipping_debited', 1 );
                $order->save();
            }

            LTMS_Core_Logger::info(
                'SHIPPING_COST_RECORDED_V2',
                sprintf(
                    'Order #%d: %d ledger entries creados.',
                    $order->get_id(),
                    count( $entries )
                ),
                [ 'order_id' => $order->get_id(), 'entries' => $entries ]
            );
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::warning(
                'SHIPPING_COST_RECORD_FAILED',
                sprintf( 'Order #%d: %s', $order->get_id(), $e->getMessage() )
            );
        }
    }

    /**
     * Método legacy (pre-v2.8.3) conservado como fallback defensivo.
     * Solo se ejecuta si LTMS_Shipping_Cost_Ledger no está cargada.
     *
     * @param \WC_Order $order
     * @return void
     */
    private static function record_carrier_shipping_cost_legacy( \WC_Order $order ): void {
        try {
            $shipping_total  = (float) $order->get_shipping_total();
            $shipping_tax    = (float) $order->get_shipping_tax();
            $shipping_total_with_tax = $shipping_total + $shipping_tax;
            $vendor_id       = (int) $order->get_meta( '_ltms_vendor_id' );
            $absorbed_cost   = (float) $order->get_meta( '_ltms_absorbed_shipping_cost' );
            $absorbed_provider = (string) $order->get_meta( '_ltms_absorbed_shipping_provider' );

            // Determinar el carrier.
            $carrier = 'unknown';
            foreach ( $order->get_shipping_methods() as $method ) {
                $method_id = $method->get_method_id();
                if ( strpos( $method_id, 'deprisa' ) !== false ) $carrier = 'deprisa';
                elseif ( strpos( $method_id, 'aveonline' ) !== false ) $carrier = 'aveonline';
                elseif ( strpos( $method_id, 'heka' ) !== false ) $carrier = 'heka';
                elseif ( strpos( $method_id, 'uber' ) !== false ) $carrier = 'uber';
                elseif ( strpos( $method_id, 'pickup' ) !== false ) $carrier = 'pickup';
                elseif ( strpos( $method_id, 'own' ) !== false ) $carrier = 'own_delivery';
                elseif ( strpos( $method_id, 'free_absorbed' ) !== false ) $carrier = $absorbed_provider ?: 'free_absorbed';
            }

            $carrier_cost = $absorbed_cost > 0
                ? $absorbed_cost
                : ( $shipping_total > 0 && ! in_array( $carrier, [ 'own_delivery', 'pickup' ], true ) ? $shipping_total : 0.0 );

            $order->update_meta_data( '_ltms_shipping_collected_from_buyer', $shipping_total_with_tax );
            $order->update_meta_data( '_ltms_shipping_charged_to_vendor', $absorbed_cost );
            $order->update_meta_data( '_ltms_shipping_carrier', $carrier );
            $order->update_meta_data( '_ltms_shipping_carrier_cost', $carrier_cost );
            $order->update_meta_data( '_ltms_shipping_vendor_id', $vendor_id );
            $order->update_meta_data( '_ltms_shipping_reconciled', 0 );
            $order->save();

            // B-01 FIX: usar class constant en lugar de defined() global.
            if ( $carrier_cost > 0 && class_exists( 'LTMS_Business_Wallet' ) && class_exists( 'LTMS_Donation_Manager' ) ) {
                try {
                    LTMS_Business_Wallet::execute_transaction(
                        LTMS_Donation_Manager::FOUNDATION_VENDOR_ID,
                        'fee',
                        $carrier_cost,
                        sprintf(
                            'Costo logístico carrier (%s) — Pedido #%d, Vendor #%d',
                            $carrier, $order->get_id(), $vendor_id
                        ),
                        [
                            'type'           => 'shipping_carrier_cost',
                            'order_id'       => $order->get_id(),
                            'vendor_id'      => $vendor_id,
                            'carrier'        => $carrier,
                            'buyer_paid'     => $shipping_total_with_tax,
                            'vendor_charged' => $absorbed_cost,
                            'carrier_cost'   => $carrier_cost,
                        ],
                        $order->get_id(),
                        '',
                        sprintf( 'platform_shipping_o%d', $order->get_id() ) // idempotency_key B-11 FIX
                    );
                } catch ( \Throwable $e ) {
                    LTMS_Core_Logger::warning( 'SHIPPING_LEDGER_ENTRY_FAILED',
                        sprintf( 'Order #%d: %s', $order->get_id(), $e->getMessage() ) );
                }
            }
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::warning( 'SHIPPING_COST_RECORD_FAILED',
                sprintf( 'Order #%d: %s', $order->get_id(), $e->getMessage() ) );
        }
    }

    /**
     * Envía notificación al vendedor del nuevo pedido.
     *
     * @param \WC_Order $order Pedido pagado.
     * @return void
     */
    private static function notify_vendor( \WC_Order $order ): void {
        $vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
        if ( ! $vendor_id ) {
            return;
        }

        try {
            global $wpdb;
            $table = $wpdb->prefix . 'lt_notifications';

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            // CICLO17-P1-OP-050 FIX: el INSERT en lt_notifications NO
            // se verificaba explicitamente (solo estaba envuelto en
            // try/catch general). Si el INSERT fallaba, el catch lo
            // logueaba como NOTIFICATION_FAILED (warning) PERO: 
            // (a) no distinguiaba entre INSERT fallido vs wp_mail
            // fallido (ambos terminaban en el mismo catch -> diagnostico
            // impreciso); (b) no habia SQL de reconciliacion para
            // reinsertar la notif in-app manualmente. El email (canal
            // secundario) si se enviaba abajo, pero el registro in-app
            // desaparecia -> el vendor que mira la plataforma sin
            // checkear email no se entera del pedido nuevo. Patron
            // recurrente Ciclos 5-16. Fix: capturar $inserted_notif
            // + check false === + log critico especifico
            // VENDOR_NOTIF_INAPP_INSERT_FAILED (distinguido de
            // NOTIFICATION_FAILED generico del catch) con SQL de
            // reconciliacion manual. No se aborta el notify (email
            // canal secundario sigue abajo) - solo loguea critico.
            $inserted_notif = $wpdb->insert( $table, [
                'user_id'    => $vendor_id,
                'type'       => 'order_new',
                'channel'    => 'inapp',
                'title'      => __( 'Nuevo Pedido', 'ltms' ),
                'message'    => sprintf(
                    /* translators: %1$s: número de pedido, %2$s: total del pedido */
                    __( 'Tienes un nuevo pedido #%1$s por %2$s', 'ltms' ),
                    $order->get_order_number(),
                    LTMS_Utils::format_money( (float) $order->get_total() )
                ),
                'data'       => wp_json_encode( [
                    'order_id'     => $order->get_id(),
                    'order_number' => $order->get_order_number(),
                    'amount'       => $order->get_total(),
                ]),
                'is_read'    => 0,
                'created_at' => LTMS_Utils::now_utc(),
            ], [ '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ] );

            if ( false === $inserted_notif && class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical(
                    'VENDOR_NOTIF_INAPP_INSERT_FAILED',
                    sprintf(
                        'Order #%d: failed to insert lt_notifications (order_new inapp) for vendor #%d. last_error=%s. El vendor no recibira alerta in-app del pedido nuevo (email canal secundario se enviara abajo si ltms_email_new_order=yes). Reconciliacion manual: INSERT INTO %slt_notifications (user_id, type, channel, title, message, data, is_read, created_at) VALUES (%d, \'order_new\', \'inapp\', \'Nuevo Pedido\', %s, %s, 0, UTC_TIMESTAMP()).',
                        $order->get_id(),
                        $vendor_id,
                        $wpdb->last_error ?: '(no error)',
                        $wpdb->prefix,
                        $vendor_id,
                        var_export( sprintf( 'Tienes un nuevo pedido #%s por %s', $order->get_order_number(), LTMS_Utils::format_money( (float) $order->get_total() ) ), true ),
                        wp_json_encode( [ 'order_id' => $order->get_id(), 'order_number' => $order->get_order_number(), 'amount' => $order->get_total() ] )
                    ),
                    [
                        'order_id'   => $order->get_id(),
                        'vendor_id'  => $vendor_id,
                        'last_error' => $wpdb->last_error ?: '(no error)',
                        'inserted'   => var_export( $inserted_notif, true ),
                    ]
                );
            }

            // E-11 FIX: respetar el flag ltms_email_new_order para notificación por email al vendedor.
            if ( get_option( 'ltms_email_new_order', 'yes' ) === 'yes' ) {
                $vendor_user = get_userdata( $vendor_id );
                if ( $vendor_user && $vendor_user->user_email ) {
                    $email_subject = sprintf(
                        /* translators: %s: número de pedido */
                        __( '[Lo Tengo] Nuevo pedido #%s recibido', 'ltms' ),
                        $order->get_order_number()
                    );
                    $email_body = sprintf(
                        /* translators: 1: nombre, 2: número de pedido, 3: total, 4: URL panel */
                        __( "Hola %1\$s,

Tienes un nuevo pedido #%2\$s por %3\$s.

Revísalo en tu panel de vendedor:
%4\$s

Gracias por vender en Lo Tengo.", 'ltms' ),
                        $vendor_user->display_name,
                        $order->get_order_number(),
                        LTMS_Utils::format_money( (float) $order->get_total() ),
                        home_url( '/panel-vendedor/pedidos/' )
                    );
                    wp_mail( $vendor_user->user_email, $email_subject, $email_body );
                }
            }
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::warning(
                'NOTIFICATION_FAILED',
                sprintf( 'No se pudo notificar al vendedor #%d: %s', $vendor_id, $e->getMessage() )
            );
        }
    }
}
