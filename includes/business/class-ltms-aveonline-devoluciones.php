<?php
/**
 * LTMS — Devoluciones Aveonline (AVE-DEV-001)
 *
 * Genera guías de retorno usando `generarGuia2` con las direcciones
 * invertidas (comprador → vendedor). Idempotente por guía original.
 * El costo lo absorbe la wallet central (misma que guías normales).
 *
 * Antes, las devoluciones de Aveonline eran 100% manuales: el admin
 * generaba la guía de retorno en el panel de Aveonline por fuera del
 * sistema, sin trazabilidad ni notificación al ledger.
 *
 * @package LTMS
 * @since   2.9.456
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Business_Aveonline_Devoluciones {

    const META_DEVOLUCIONES = '_ltms_aveonline_devoluciones';
    const META_DEVOLUCION_GUIA = '_ltms_aveonline_devolucion_guia';

    /* ── Generar devolución ──────────────────────────────────────────── */

    /**
     * Genera una guía de devolución para un envío Aveonline existente.
     *
     * Idempotente: si ya existe una devolución para esta guía, retorna
     * WP_Error en lugar de crear una segunda guía facturada.
     *
     * @param \WC_Order $order        Pedido.
     * @param string    $numguia      Número de guía original.
     * @param string    $motivo       Motivo de la devolución.
     * @return array|WP_Error Datos de la devolución generada.
     */
    public static function generar( $order, string $numguia, string $motivo = '' ): array|\WP_Error {
        global $wpdb;
        $order_id = $order->get_id();

        // Idempotencia: si ya existe, no crear segunda guía.
        $existing = $order->get_meta( self::META_DEVOLUCION_GUIA . '_' . $numguia );
        if ( ! empty( $existing ) ) {
            return new \WP_Error(
                'devolucion_exists',
                sprintf( 'Ya existe una devolución para la guía %s (devolución #%s).', $numguia, $existing )
            );
        }

        // Recuperar la guía original del pedido.
        $guias_raw = $order->get_meta( '_ltms_aveonline_tracking' );
        if ( empty( $guias_raw ) || $guias_raw !== $numguia ) {
            return new \WP_Error( 'guia_not_found', "Guía {$numguia} no corresponde a este pedido." );
        }

        // Datos del vendedor (destino de la devolución).
        $vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
        $vendor_store = get_user_meta( $vendor_id, 'ltms_store_name', true ) ?: 'Vendedor LTMS';
        $vendor_address = get_user_meta( $vendor_id, 'billing_address_1', true ) ?: 'Dirección no disponible';
        $vendor_city = get_user_meta( $vendor_id, 'billing_city', true ) ?: 'Bogotá';
        $vendor_phone = get_user_meta( $vendor_id, 'billing_phone', true ) ?: '';
        $vendor_email = get_user_meta( $vendor_id, 'billing_email', true ) ?: '';

        // Construir payload de devolución: invertir comprador ↔ vendedor.
        $shipping_data = [
            'origin' => [
                'city'    => strtoupper( $order->get_shipping_city() ?: 'Bogotá' ),
                'address' => $order->get_shipping_address_1() . ( $order->get_shipping_address_2() ? ' ' . $order->get_shipping_address_2() : '' ),
                'name'    => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
                'phone'   => preg_replace( '/\D/', '', $order->get_billing_phone() ?: '' ),
                'email'   => $order->get_billing_email(),
                'nit'     => preg_replace( '/\D/', '', $order->get_billing_phone() ?: '0' ),
            ],
            'destination' => [
                'city'    => strtoupper( $vendor_city ),
                'address' => $vendor_address,
                'name'    => $vendor_store,
                'phone'   => preg_replace( '/\D/', '', $vendor_phone ?: '' ),
                'email'   => $vendor_email,
                'nit'     => '',
            ],
            'packages'       => [ [ 'nombre' => 'Devolución LTMS', 'peso' => 1, 'valor_declarado' => 0 ] ],
            'description'    => 'DEVOLUCIÓN: ' . $motivo,
            'dscontenido'    => 'Devolución order #' . $order_id,
            'valorrecaudo'   => 0,
            'contraentrega'  => 0,
            'idasumecosto'   => 0,
            'reference'      => 'RET-' . $numguia,
            'orden_compra'   => (string) $order_id,
        ];

        $api = new \LTMS_Api_Aveonline();
        $resultado = $api->create_shipment( $shipping_data );

        if ( is_wp_error( $resultado ) ) {
            return $resultado;
        }

        if ( empty( $resultado['success'] ) || empty( $resultado['tracking_number'] ) ) {
            $errores = $resultado['mensaje'] ?? 'Sin detalle del error.';
            return new \WP_Error( 'aveonline_error', "Error al generar devolución: {$errores}" );
        }

        $num_dev = (string) $resultado['tracking_number'];

        // Persistir en el pedido.
        $devoluciones = $order->get_meta( self::META_DEVOLUCIONES );
        $devoluciones = is_array( $devoluciones ) ? $devoluciones : [];
        $devoluciones[ $numguia ] = [
            'numero_envio_original'    => $numguia,
            'numero_envio_devolucion'  => $num_dev,
            'motivo'                   => sanitize_text_field( $motivo ),
            'generated_at'             => current_time( 'mysql' ),
            'generated_by'             => get_current_user_id(),
            'label_url'                => $resultado['label_url'] ?? '',
        ];

        $order->update_meta_data( self::META_DEVOLUCIONES, wp_json_encode( $devoluciones ) );
        $order->update_meta_data( self::META_DEVOLUCION_GUIA . '_' . $numguia, $num_dev );
        $order->add_order_note( sprintf(
            __( '↩️ Devolución Aveonline generada: guía #%1$s (origen: #%2$s). Motivo: %3$s', 'ltms' ),
            $num_dev,
            $numguia,
            $motivo
        ) );
        $order->save();

        return $devoluciones[ $numguia ];
    }

    /* ── Cancelar devolución ───────────────────────────────────────────── */

    /**
     * Elimina el registro local de devolución.
     * Nota: Aveonline no expone endpoint de cancelación de guías (v2) —
     * la anulación se gestiona desde el panel de Aveonline.
     *
     * @param \WC_Order $order
     * @param string    $numguia_original
     * @return bool|WP_Error
     */
    public static function cancelar( $order, string $numguia_original ): bool|\WP_Error {
        $devoluciones = $order->get_meta( self::META_DEVOLUCIONES );
        $devoluciones = is_array( $devoluciones ) ? $devoluciones : [];

        if ( ! isset( $devoluciones[ $numguia_original ] ) ) {
            return new \WP_Error( 'not_found', 'No existe devolución para esta guía.' );
        }

        $num_dev = $devoluciones[ $numguia_original ]['numero_envio_devolucion'] ?? '';

        $order->add_order_note( sprintf(
            __( '⚠️ Registro de devolución Aveonline eliminado para guía #%1$s (guía devolución #%2$s — anular manualmente en el panel de Aveonline si está activa).', 'ltms' ),
            $numguia_original,
            $num_dev
        ) );

        unset( $devoluciones[ $numguia_original ] );
        $order->update_meta_data( self::META_DEVOLUCIONES, wp_json_encode( $devoluciones ) );
        $order->delete_meta_data( self::META_DEVOLUCION_GUIA . '_' . $numguia_original );
        $order->save();

        return true;
    }

    /* ── Lectura ───────────────────────────────────────────────────────── */

    public static function get_devolucion( $order, string $numguia ): ?array {
        $all = $order->get_meta( self::META_DEVOLUCIONES );
        $all = is_array( $all ) ? $all : ( is_string( $all ) ? ( json_decode( $all, true ) ?: [] ) : [] );
        return $all[ $numguia ] ?? null;
    }
}
