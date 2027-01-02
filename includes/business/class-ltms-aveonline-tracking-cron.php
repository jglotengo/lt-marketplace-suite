<?php
/**
 * LTMS — Cron de tracking y facturación Aveonline (AVW-002)
 *
 * Red de seguridad del webhook de Aveonline: consulta el estado de las guías
 * activas (pedidos con `_ltms_aveonline_tracking` aún no entregados) y:
 *
 *   1. Detecta entregas que el webhook pudo perder (auto-sanación) → marca
 *      el pedido `completed` + dispara `ltms_shipping_delivered` (con
 *      idempotencia `_ltms_shipping_delivered_fired`, mismo patrón del
 *      webhook y del cron Deprisa).
 *   2. Captura la FACTURACIÓN por guía desde la consulta de estado
 *      (`factura_ave_tn` presente = el carrier ya facturó) → guarda las
 *      referencias en el pedido y marca el entry del Shipping Cost Ledger
 *      como `invoiced` con el costo real (`totalflete`) — AVW-002/AVL-003.
 *
 * La consulta de estado admite buscar por `ordencompra` además de `guia`
 * (doc oficial /docs/nacional/estadoGuia), lo que también permite recuperar
 * guías cuya respuesta de creación se perdió (ver find_guide_by_order()).
 *
 * Gate estricto: `ltms_aveonline_enabled` acepta solo 'yes'/'1'/true — el
 * cast `(bool)` trataría strings arbitrarios como habilitados (lección
 * DP-E2E-001 del ciclo AUDIT-DEPRISA-2026-12-28).
 *
 * @package LTMS
 * @since   2.9.456
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Aveonline_Tracking_Cron {

    const CRON_HOOK  = 'ltms_aveonline_tracking_cron';
    const META_LAST  = '_ltms_aveonline_tracking_last';
    const META_FACTURA_TN       = '_ltms_aveonline_factura_tn';
    const META_FACTURA_TN_FECHA = '_ltms_aveonline_factura_tn_fecha';
    const META_FACTURA_REC      = '_ltms_aveonline_factura_rec';
    const LOCK_KEY = 'ltms_aveonline_tracking_lock';

    public static function activate(): void {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
        }
    }

    public static function deactivate(): void {
        $ts = wp_next_scheduled( self::CRON_HOOK );
        if ( $ts ) {
            wp_unschedule_event( $ts, self::CRON_HOOK );
        }
    }

    public static function register(): void {
        add_action( self::CRON_HOOK, [ self::class, 'run' ] );
        // UI-COVERAGE-009: el trigger AJAX manual fue DESPUBLICADO (sin UI que
        // lo consuma; el cron corre hourly como red de seguridad del webhook).
        // NO re-registrar sin nueva decisión de producto.
        self::activate();
    }

    /** Gate estricto de habilitación (lección DP-E2E-001: 'no' es truthy). */
    private static function is_enabled(): bool {
        $v = get_option( 'ltms_aveonline_enabled', false );
        return $v === true || $v === 1 || $v === '1' || $v === 'yes';
    }

    /**
     * Ejecución del cron: recorre las guías activas por lotes.
     */
    public static function run(): void {
        if ( ! self::is_enabled() ) {
            return;
        }

        // Lock atómico (mismo patrón que el cron Deprisa, DP-BUG-9).
        if ( ! \LTMS_Core_Cron_Manager::atomic_lock_acquire( self::LOCK_KEY, 30 * MINUTE_IN_SECONDS ) ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::debug( 'AVE_TRACKING_SKIP', 'Cron ya en ejecución (lock activo).' );
            }
            return;
        }

        try {
            $api = null;
            $batch_size  = 50;
            $offset      = 0;
            $max_batches = 100;

            for ( $i = 0; $i < $max_batches; $i++ ) {
                $orders = wc_get_orders( [
                    'status'   => [ 'processing', 'on-hold', 'wc-shipped' ],
                    'limit'    => $batch_size,
                    'offset'   => $offset,
                    // LOG-MQ FIX: arg plano meta_key sí filtra en WC 11.3.1.
                    'meta_key' => '_ltms_aveonline_tracking',
                ] );

                if ( empty( $orders ) ) {
                    break;
                }

                foreach ( $orders as $order ) {
                    self::update_order_tracking( $order, $api );
                }

                $offset += $batch_size;
                if ( count( $orders ) < $batch_size ) {
                    break;
                }
            }
        } finally {
            \LTMS_Core_Cron_Manager::atomic_lock_release( self::LOCK_KEY );
        }
    }

    /**
     * Actualiza tracking + facturación de un pedido con guía Aveonline.
     *
     * @param WC_Order $order Pedido con meta _ltms_aveonline_tracking.
     * @param object|null $api Cliente API (inyectable para tests; si null se
     *                        instancia LTMS_Api_Aveonline).
     * @return array Resumen por guía.
     */
    public static function update_order_tracking( $order, $api = null ): array {
        $updated = [];

        if ( $order instanceof \WC_Order ) {
            $order_id = (int) $order->get_id();
        } else {
            $order_id = (int) $order;
            $order    = wc_get_order( $order_id );
            if ( ! $order ) {
                return $updated;
            }
        }

        $numguia = (string) $order->get_meta( '_ltms_aveonline_tracking' );
        if ( $numguia === '' ) {
            return $updated;
        }

        if ( ! $api ) {
            $api = new LTMS_Api_Aveonline();
        }

        $response = $api->track_shipment( $numguia );

        if ( ! is_array( $response ) || empty( $response['status'] ) || $response['status'] === 'error' ) {
            $updated[] = [ 'numero_envio' => $numguia, 'error' => $response['message'] ?? 'sin respuesta' ];
            return $updated;
        }

        $now = current_time( 'mysql' );
        $estado = (string) $response['status'];

        // 1. Facturación: factura_ave_tn presente = el carrier ya facturó.
        $billing = $response['billing'] ?? [];
        $factura_tn = (string) ( $billing['factura_tn'] ?? '' );
        $totalflete = (float) ( $billing['totalflete'] ?? 0 );

        if ( $factura_tn !== '' && $totalflete > 0 ) {
            $order->update_meta_data( self::META_FACTURA_TN, $factura_tn );
            if ( ! empty( $billing['factura_tn_fecha'] ) ) {
                $order->update_meta_data( self::META_FACTURA_TN_FECHA, (string) $billing['factura_tn_fecha'] );
            }
            if ( ! empty( $billing['factura_rec'] ) ) {
                $order->update_meta_data( self::META_FACTURA_REC, (string) $billing['factura_rec'] );
            }

            // AVL-003: marcar el entry del ledger como invoiced con el costo real.
            if ( class_exists( 'LTMS_Shipping_Cost_Ledger' ) ) {
                LTMS_Shipping_Cost_Ledger::mark_invoiced_from_carrier( $order_id, $totalflete, $factura_tn );
            }
        }

        // 2. Entrega (auto-sanación del webhook): estado con 'ENTREG' (doc:
        //    código homologado 12 = Entregada; nombres: ENTREGADA/ENTREGADO).
        $is_delivered = stripos( $estado, 'entreg' ) !== false;

        if ( $is_delivered ) {
            $current_status = $order->get_status();
            if ( in_array( $current_status, [ 'processing', 'on-hold', 'wc-shipped', 'shipped' ], true ) ) {
                $order->update_status( 'completed', __( 'Entregado según tracking Aveonline (cron).', 'ltms' ) );
            }

            // Idempotencia: mismo guard que el webhook de Aveonline.
            if ( ! $order->get_meta( '_ltms_shipping_delivered_fired' ) ) {
                $order->update_meta_data( '_ltms_shipping_delivered_fired', 1 );
                $order->update_meta_data( '_ltms_delivered_at', gmdate( 'Y-m-d H:i:s' ) );
                $order->save();
                do_action( 'ltms_shipping_delivered', $order_id );
            }
        }

        $order->update_meta_data( self::META_LAST, $now );
        $order->save();

        // TRACKING-SYNC: actualizar metas genéricas para el buyer tracking.
        if ( class_exists( 'LTMS_Vendor_Shipments' ) ) {
            LTMS_Vendor_Shipments::sync_generic_tracking_metas( $order );
        }

        $updated[] = [
            'numero_envio' => $numguia,
            'estado'       => $estado,
            'entregado'    => $is_delivered,
            'facturado'    => $factura_tn !== '',
            'totalflete'   => $totalflete,
        ];

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info( 'AVE_TRACKING_UPDATED',
                sprintf( 'Order #%d guía %s: estado=%s, entregado=%s, facturado=%s (totalflete=%.2f).',
                    $order_id, $numguia, $estado, $is_delivered ? 'si' : 'no', $factura_tn !== '' ? 'si' : 'no', $totalflete ),
                [ 'order_id' => $order_id, 'numguia' => $numguia ]
            );
        }

        return $updated;
    }

    /**
     * AJAX manual desde el admin (misma capacidad que el cron, para un pedido).
     */
    public static function ajax_tracking_manual(): void {
        check_ajax_referer( 'ltms_aveonline_tracking', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'Sin permisos.' ], 403 );
        }

        $order_id = absint( $_POST['order_id'] ?? 0 );
        $order    = wc_get_order( $order_id );

        if ( ! $order ) {
            wp_send_json_error( [ 'message' => 'Pedido no encontrado.' ] );
        }

        $updated = self::update_order_tracking( $order );

        if ( empty( $updated ) ) {
            wp_send_json_error( [ 'message' => 'El pedido no tiene guía Aveonline para consultar.' ] );
        }

        $u = $updated[0];
        wp_send_json_success( [
            'message' => sprintf(
                'Guía %s — estado: %s%s%s',
                $u['numero_envio'],
                $u['estado'],
                ! empty( $u['entregado'] ) ? ' (ENTREGADO)' : '',
                ! empty( $u['facturado'] ) ? sprintf( ' — facturada ($%.2f)', (float) $u['totalflete'] ) : ''
            ),
            'detalle' => $u,
        ] );
    }
}
