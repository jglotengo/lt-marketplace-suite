<?php
/**
 * LTMS — Vendor Shipments: vista "Mis Envíos" del dashboard del vendedor.
 *
 * VSHIP-001/002 (AUDIT-SHIPPING-AVE-2026-12-30): el vendor no podía ver el
 * tracking de sus pedidos ni solicitar devoluciones desde el dashboard.
 * Todos los datos existían en order meta (los crons los actualizan) pero
 * no había UI que los mostrara.
 *
 * AJAX:
 *   - ltms_vendor_shipments        — lista de envíos del vendor con tracking
 *   - ltms_vendor_request_return   — solicita devolución (motivo → Return Policy)
 *
 * @package LTMS
 * @since   2.9.456
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Vendor_Shipments {

    public static function init(): void {
        add_action( 'wp_ajax_ltms_vendor_shipments',       [ __CLASS__, 'ajax_get_shipments' ] );
        add_action( 'wp_ajax_ltms_vendor_request_return',  [ __CLASS__, 'ajax_request_return' ] );
    }

    /* ── Helpers ─────────────────────────────────────────────────────────── */

    /**
     * TRACKING-SYNC FIX (AUDIT-SHIPPING-AVE-2026-12-30, CRÍTICO): sincroniza
     * las metas GENÉRICAS que la página `/seguimiento/` del comprador lee.
     *
     * VERIFICADO: NADIE escribía `_ltms_tracking_number`, `_ltms_carrier`,
     * `_ltms_shipped_at` ni ninguna de las metas que el template
     * `order-tracking.php` lee. Las integraciones de carriers escriben
     * metas carrier-específicas (`_ltms_aveonline_tracking`, etc.) que el
     * buyer tracking NO lee → el comprador veía "sin información" para
     * TODOS los carriers. Este método es el adaptador: traduce los datos
     * carrier-específicos al formato genérico que el comprador necesita.
     *
     * Llamar DESPUÉS de cada actualización de tracking (crons, webhooks,
     * creación de envío).
     *
     * @param \WC_Order $order Pedido a sincronizar.
     */
    public static function sync_generic_tracking_metas( $order ): void {
        if ( ! $order instanceof \WC_Order ) {
            return;
        }

        $shipping = self::detect_shipping( $order );
        if ( empty( $shipping['tracking'] ) ) {
            return; // Sin guía — no escribir metas vacías.
        }

        $order_id = $order->get_id();
        $needs_save = false;

        // `_ltms_tracking_number`: el número de guía del carrier.
        $current_track = (string) $order->get_meta( '_ltms_tracking_number' );
        if ( $current_track !== $shipping['tracking'] ) {
            $order->update_meta_data( '_ltms_tracking_number', $shipping['tracking'] );
            $needs_save = true;
        }

        // `_ltms_carrier`: el nombre del carrier/plataforma.
        $current_carrier = (string) $order->get_meta( '_ltms_carrier' );
        if ( $current_carrier !== $shipping['carrier'] ) {
            $order->update_meta_data( '_ltms_carrier', $shipping['carrier'] );
            $needs_save = true;
        }

        // `_ltms_shipped_at`: timestamp cuando se generó la guía.
        $shipped_at = (int) $order->get_meta( '_ltms_shipped_at' );
        if ( ! $shipped_at ) {
            $order->update_meta_data( '_ltms_shipped_at', time() );
            $needs_save = true;
        }

        // `_ltms_in_transit_at`: cuando el carrier reporta tránsito.
        $status_lower = strtolower( $shipping['status'] );
        $in_transit = (int) $order->get_meta( '_ltms_in_transit_at' );
        if ( ! $in_transit && ( strpos( $status_lower, 'transit' ) !== false || strpos( $status_lower, 'reparto' ) !== false || strpos( $status_lower, 'camino' ) !== false ) ) {
            $order->update_meta_data( '_ltms_in_transit_at', time() );
            $needs_save = true;
        }

        // `_ltms_estimated_delivery`: del tracking del carrier (si disponible).
        $eta = '';
        if ( $shipping['carrier'] === 'aveonline' ) {
            // Aveonline: track_shipment retorna estimated_delivery.
            $eta = (string) $order->get_meta( '_ltms_aveonline_eta' );
        } elseif ( $shipping['carrier'] === '99envios' ) {
            $eta = (string) $order->get_meta( '_ltms_99envios_eta' );
        }
        if ( $eta ) {
            $current_eta = (string) $order->get_meta( '_ltms_estimated_delivery' );
            if ( $current_eta !== $eta ) {
                $order->update_meta_data( '_ltms_estimated_delivery', $eta );
                $needs_save = true;
            }
        }

        if ( $needs_save ) {
            $order->save();
            LTMS_Core_Logger::info( 'TRACKING_GENERIC_SYNC',
                sprintf( 'Order #%d: metas genéricas sincronizadas (carrier=%s, tracking=%s).',
                    $order_id, $shipping['carrier'], $shipping['tracking'] ),
                [ 'order_id' => $order_id, 'carrier' => $shipping['carrier'], 'tracking' => $shipping['tracking'] ]
            );
        }
    }
    private static function check_vendor(): int {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );
        $vendor_id = get_current_user_id();
        if ( ! $vendor_id || ! LTMS_Utils::is_ltms_vendor( $vendor_id ) ) {
            wp_send_json_error( [ 'message' => 'Acceso denegado.' ], 403 );
        }
        return $vendor_id;
    }

    /**
     * Detecta el carrier + tracking de un pedido (busca en los metas que
     * los crons y los listeners escriben).
     *
     * @param \WC_Order $order
     * @return array{carrier:string,tracking:string,status:string,novedad:string}
     */
    private static function detect_shipping( $order ): array {
        global $wpdb;
        $meta_checks = [
            // [meta_key, carrier]
            [ '_ltms_aveonline_tracking',  'aveonline' ],
            [ '_ltms_99envios_tracking',   '99envios' ],
            [ '_ltms_heka_tracking',       'heka' ],
            [ '_ltms_uber_delivery_id',    'uber_direct' ],
        ];

        foreach ( $meta_checks as [ $key, $carrier ] ) {
            $tracking = (string) $order->get_meta( $key );
            if ( $tracking !== '' ) {
                // Estado: buscar en los metas que los crons actualizan.
                $status = '';
                $novedad = '';
                $transportadora = $carrier; // Default: el carrier ES la transportadora.

                if ( 'aveonline' === $carrier ) {
                    $status = (string) $order->get_meta( '_ltms_aveonline_status' );
                    $novedad = (string) $order->get_meta( '_ltms_aveonline_novedad' );
                    // Aveonline es un AGREGADOR: la transportadora real (Servientrega,
                    // Inter Rapidísimo, etc.) está en la tabla lt_aveonline_guias.
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    $transportadora = (string) $wpdb->get_var( $wpdb->prepare(
                        "SELECT transportadora FROM {$wpdb->prefix}lt_aveonline_guias
                          WHERE order_id = %d AND numguia = %s LIMIT 1",
                        $order->get_id(), $tracking
                    ) ) ?: $transportadora;
                } elseif ( '99envios' === $carrier ) {
                    $status = (string) $order->get_meta( '_ltms_99envios_status' );
                    // 99Envios es multi-transportadora (TCC, Coordinadora, Inter
                    // Rapidísimo, Servientrega, Envía). La transportadora se
                    // selecciona en el preenvio y se almacena en la guía.
                    $transportadora = (string) $order->get_meta( '_ltms_99envios_transportadora' ) ?: '99envios';
                } elseif ( 'heka' === $carrier ) {
                    $status = (string) $order->get_meta( '_ltms_heka_status' );
                    // Heka también es agregador — el transportador se asigna en la guía.
                    $transportadora = (string) $order->get_meta( '_ltms_heka_transportadora' ) ?: 'heka';
                } elseif ( 'uber_direct' === $carrier ) {
                    $status = (string) $order->get_meta( '_ltms_uber_delivery_status' );
                    $transportadora = 'uber_direct';
                }

                return [
                    'carrier'        => $carrier,
                    'transportadora' => strtoupper( $transportadora ),
                    'tracking'       => $tracking,
                    'status'         => $status ?: 'Generada',
                    'novedad'        => $novedad,
                ];
            }
        }

        // Deprisa: las guías están en un array serializado.
        $deprisa_guias = $order->get_meta( '_ltms_deprisa_guias' );
        if ( is_array( $deprisa_guias ) ) {
            foreach ( $deprisa_guias as $g ) {
                if ( ! empty( $g['ok'] ) && ! empty( $g['numero_envio'] ) ) {
                    $track = (string) $g['numero_envio'];
                    $status = (string) $order->get_meta( '_ltms_deprisa_tracking_' . $track );
                    return [
                        'carrier'        => 'deprisa',
                        'transportadora' => 'DEPRISA',
                        'tracking'       => $track,
                        'status'         => $status ?: 'Generada',
                        'novedad'        => '',
                    ];
                }
            }
        }

        return [ 'carrier' => '', 'tracking' => '', 'status' => '', 'novedad' => '' ];
    }

    /* ── AJAX: Mis envíos ────────────────────────────────────────────────── */

    public static function ajax_get_shipments(): void {
        $vendor_id = self::check_vendor();

        // Pedidos del vendor con estado de envío activo o reciente.
        $orders = wc_get_orders( [
            'limit'      => 50,
            'orderby'    => 'date',
            'order'      => 'DESC',
            'meta_query' => [
                'relation' => 'OR',
                [ 'key' => '_ltms_vendor_id', 'value' => $vendor_id ],
            ],
        ] );

        $shipments = [];
        foreach ( $orders as $order ) {
            $shipping = self::detect_shipping( $order );
            if ( empty( $shipping['tracking'] ) ) {
                continue; // Sin envío — no mostrar.
            }

            // Información de devolución si existe.
            $return_reason = (string) $order->get_meta( '_ltms_return_reason' );
            $return_payer  = (string) $order->get_meta( '_ltms_return_payer' );

            // Costo de envío del ledger (si existe).
            $shipping_cost = 0.0;
            if ( class_exists( 'LTMS_Shipping_Cost_Ledger' ) ) {
                global $wpdb;
                $ledger_table = $wpdb->prefix . 'lt_shipping_cost_ledger';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $shipping_cost = (float) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COALESCE(real_cost, quote_cost, 0) FROM {$ledger_table} WHERE order_id = %d ORDER BY id DESC LIMIT 1",
                    $order->get_id()
                ) );
            }

            $shipments[] = [
                'order_id'       => $order->get_id(),
                'order_status'   => $order->get_status(),
                'total'          => (float) $order->get_total(),
                'date'           => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : '',
                'customer_name'  => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
                'dest_city'      => $order->get_shipping_city() ?: '',
                'carrier'        => $shipping['carrier'],
                'transportadora' => $shipping['transportadora'],
                'tracking'       => $shipping['tracking'],
                'shipping_status' => $shipping['status'],
                'novedad'        => $shipping['novedad'],
                'shipping_cost'  => $shipping_cost,
                'return_reason'  => $return_reason,
                'return_payer'   => $return_payer,
            ];
        }

        wp_send_json_success( [ 'shipments' => $shipments, 'count' => count( $shipments ) ] );
    }

    /* ── AJAX: Solicitar devolución ──────────────────────────────────────── */

    public static function ajax_request_return(): void {
        $vendor_id = self::check_vendor();

        $order_id = absint( $_POST['order_id'] ?? 0 );
        $reason   = sanitize_key( $_POST['reason'] ?? '' );
        $motivo   = sanitize_text_field( $_POST['motivo'] ?? '' );

        if ( ! $order_id || ! $reason ) {
            wp_send_json_error( [ 'message' => 'order_id y reason son obligatorios.' ] );
        }

        // Validar que el vendor es dueño del pedido.
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( [ 'message' => 'Pedido no encontrado.' ] );
        }
        if ( (int) $order->get_meta( '_ltms_vendor_id' ) !== $vendor_id ) {
            wp_send_json_error( [ 'message' => 'No autorizado sobre este pedido.' ], 403 );
        }

        // Verificar que no haya devolución ya procesada.
        $existing_reason = (string) $order->get_meta( '_ltms_return_reason' );
        if ( $existing_reason ) {
            wp_send_json_error( [ 'message' => 'Este pedido ya tiene una devolución clasificada (' . $existing_reason . ').' ] );
        }

        // Procesar vía Return Policy (modelo Mercado Libre).
        if ( ! class_exists( 'LTMS_Business_Return_Policy' ) ) {
            wp_send_json_error( [ 'message' => 'Return Policy no disponible.' ] );
        }

        $result = \LTMS_Business_Return_Policy::process_return( $order, $reason, $motivo );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        $payer_labels = [
            'platform' => '🏛️ Plataforma absorbe el costo (no te cuesta nada)',
            'vendor'   => '👤 Tu wallet asume el costo del retorno',
            'carrier'  => '🚚 El carrier asume (disputa abierta)',
        ];

        wp_send_json_success( [
            'message' => sprintf(
                'Devolución clasificada: %s. %s',
                $result['reason'],
                $payer_labels[ $result['payer'] ] ?? $result['payer']
            ),
            'payer'              => $result['payer'],
            'commission_refund'  => $result['commission_refund'],
            'vendor_debit'       => $result['vendor_debit'],
        ] );
    }
}
