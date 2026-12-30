<?php
/**
 * LTMS — Devoluciones vía 99Envios (gratuitas).
 *
 * ESTRATEGIA DE DEVOLUCIONES (diseño de industria):
 *
 * Las devoluciones se gestionan SIEMPRE con 99Envios porque NO cobra por
 * devoluciones (confirmado por el owner). Esto elimina el sobrecosto que
 * generaría una segunda guía con el carrier original (Aveonline cobra la
 * guía completa por devolución).
 *
 * Flujo de industria estándar:
 *   1. Cliente solicita devolución en la plataforma
 *   2. Admin aprueba → se genera guía prepagada de 99Envios (costo $0)
 *   3. El cliente recibe el PDF por email y lleva el paquete a cualquier
 *      punto de 99Envios/Servientrega/Inter Rapidísimo
 *   4. El vendedor recibe el producto en su dirección
 *   5. Admin verifica recepción → procesa reembolso
 *
 * El costo logístico de la devolución = $0 para la plataforma y para el
 * vendedor. El ledger NO registra entry de costo (no hay gasto).
 *
 * @package LTMS
 * @since   2.9.456
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Business_99Envios_Devoluciones {

    const META_KEY = '_ltms_99envios_devolucion';

    /* ── Generar devolución ──────────────────────────────────────────── */

    /**
     * Genera una guía de devolución vía 99Envios (GRATUITA) y envía el PDF
     * al cliente por email.
     *
     * El flujo invierte las direcciones: el comprador es el remitente y el
     * vendedor es el destinatario. 99Envios no cobra por devoluciones, así
     * que el costo logístico para la plataforma y para el vendedor es $0.
     *
     * @param \WC_Order $order   Pedido.
     * @param string    $motivo  Motivo de la devolución.
     * @return array|WP_Error { numguia, pdf_url, mensaje }
     */
    public static function generar( $order, string $motivo = '' ): array|\WP_Error {
        $order_id = $order->get_id();

        // Idempotencia: si ya existe devolución para este pedido, no duplicar.
        $existing = $order->get_meta( self::META_KEY );
        if ( ! empty( $existing ) ) {
            $num = is_array( $existing ) ? ( $existing['numguia'] ?? '' ) : (string) $existing;
            return new \WP_Error(
                'devolucion_exists',
                sprintf( 'Ya existe una devolución 99Envios para este pedido (guía #%s).', $num )
            );
        }

        // Datos del vendedor (destino de la devolución).
        $vendor_id      = (int) $order->get_meta( '_ltms_vendor_id' );
        $vendor_store   = $vendor_id ? ( get_user_meta( $vendor_id, 'ltms_store_name', true ) ?: 'Vendedor LTMS' ) : 'Lo Tengo';
        $vendor_address = $vendor_id ? ( get_user_meta( $vendor_id, 'billing_address_1', true ) ?: 'Dirección no disponible' ) : ( get_option( 'ltms_store_address', 'Bogotá' ) );
        $vendor_city    = $vendor_id ? ( get_user_meta( $vendor_id, 'billing_city', true ) ?: 'Bogotá' ) : 'Bogotá';
        $vendor_phone   = $vendor_id ? ( get_user_meta( $vendor_id, 'billing_phone', true ) ?: '' ) : get_option( 'admin_phone', '' );
        $vendor_email   = $vendor_id ? ( get_user_meta( $vendor_id, 'billing_email', true ) ?: '' ) : get_option( 'admin_email', '' );

        $buyer_name  = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
        $buyer_address = $order->get_shipping_address_1() . ( $order->get_shipping_address_2() ? ' ' . $order->get_shipping_address_2() : '' );
        $buyer_city    = $order->get_shipping_city() ?: 'Bogotá';
        $buyer_phone   = preg_replace( '/\D/', '', $order->get_billing_phone() ?: '' );
        $buyer_email   = $order->get_billing_email();

        try {
            /** @var \LTMS_Api_99Envios_Integration $api */
            $api = LTMS_Api_Factory::get( '99envios_integration' );

            $result = $api->create_guide( [
                'carrier'        => 'interrapidisimo',
                'weight_kg'      => 1,
                'length_cm'      => 30,
                'width_cm'       => 25,
                'height_cm'      => 15,
                'contents'       => 'DEVOLUCIÓN order #' . $order_id . ' — ' . $motivo,
                'declared_value' => 0,
                'contraentrega'  => false,
                'dest_name'      => $vendor_store,
                'dest_last_name' => '',
                'dest_doc_type'  => 'NIT',
                'dest_doc_number' => (string) $vendor_id,
                'dest_phone'     => $vendor_phone,
                'dest_address'   => $vendor_address,
                'dest_city'      => $vendor_city,
                'dest_email'     => $vendor_email,
            ] );

            $numguia = (string) ( $result['guia'] ?? $result['numeroGuia'] ?? $result['tracking_number'] ?? '' );
            if ( $numguia === '' ) {
                return new \WP_Error( '99envios_empty_guide', '99Envios preenvio no devolvió número de guía. Response keys: ' . implode( ', ', array_keys( $result ) ) );
            }

            // Generar PDF de la etiqueta para enviar al cliente.
            $pdf_url = '';
            try {
                $pdf_url = $api->get_pdf( $numguia, 2 );
            } catch ( \Throwable $e ) {
                // PDF no bloquea la devolución — la guía ya existe.
                LTMS_Core_Logger::warning( '99ENVIOS_DEV_PDF_FAILED', $e->getMessage() );
            }

            // Persistir en el pedido.
            $devolucion = [
                'numguia'     => $numguia,
                'motivo'      => sanitize_text_field( $motivo ),
                'pdf_url'     => $pdf_url,
                'carrier'     => '99envios',
                'costo'       => 0,
                'generated_at' => current_time( 'mysql' ),
                'generated_by' => get_current_user_id(),
            ];

            $order->update_meta_data( self::META_KEY, $devolucion );
            $order->add_order_note( sprintf(
                __( '↩️ Devolución 99Envios generada (GRATUITA): guía #%1$s. Motivo: %2$s. PDF enviado al cliente.', 'ltms' ),
                $numguia,
                $motivo
            ) );
            $order->save();

            // Enviar el PDF al cliente por email.
            if ( $buyer_email ) {
                self::send_label_email( $order, $buyer_email, $numguia, $pdf_url, $motivo );
            }

            // Notificar al vendedor.
            if ( $vendor_email && $vendor_email !== $buyer_email ) {
                wp_mail( $vendor_email,
                    sprintf( '[%s] Devolución 99Envios generada — pedido #%d', get_bloginfo( 'name' ), $order_id ),
                    sprintf( "Se generó una guía de devolución GRATUITA (99Envios) para el pedido #%d.\n\nGuía: %s\nMotivo: %s\n\nEl cliente recibirá el PDF por email y enviará el producto a tu dirección.\nCosto para ti: $0.", $order_id, $numguia, $motivo )
                );
            }

            return $devolucion;

        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::error( '99ENVIOS_DEVOLUCION_FAILED',
                sprintf( 'Order #%d: %s', $order_id, $e->getMessage() ) );
            return new \WP_Error( '99envios_devolucion_error', $e->getMessage() );
        }
    }

    /* ── Email al cliente con el PDF ──────────────────────────────────── */

    /**
     * Envía la etiqueta de devolución al cliente con instrucciones.
     */
    private static function send_label_email( $order, string $to, string $numguia, string $pdf_url, string $motivo ): void {
        $order_id = $order->get_id();
        $subject = sprintf( '[%s] Etiqueta de devolución — Pedido #%d', get_bloginfo( 'name' ), $order_id );

        $body = "Hola {$order->get_billing_first_name()},\n\n";
        $body .= "Tu solicitud de devolución para el pedido #{$order_id} ha sido aprobada.\n\n";
        $body .= "Instrucciones:\n";
        $body .= "1. Imprime la etiqueta adjunta (o muéstrala en tu teléfono).\n";
        $body .= "2. Empaqueta el producto en su empaque original si es posible.\n";
        $body .= "3. Lleva el paquete a cualquier punto de 99Envios, Servientrega o Inter Rapidísimo.\n";
        $body .= "4. El envío es GRATUITO — no pagas nada.\n\n";
        $body .= "Número de guía: {$numguia}\n";
        if ( $pdf_url ) {
            $body .= "Etiqueta PDF: {$pdf_url}\n";
        }
        $body .= "\nMotivo registrado: {$motivo}\n\n";
        $body .= "Una vez que recibamos el producto, procesaremos tu reembolso.\n\n";
        $body .= "Gracias por usar " . get_bloginfo( 'name' ) . ".\n";

        wp_mail( $to, $subject, $body );
    }

    /* ── Lectura ───────────────────────────────────────────────────────── */

    /**
     * Retorna la devolución de un pedido (o null si no existe).
     */
    public static function get_devolucion( $order ): ?array {
        $raw = $order->get_meta( self::META_KEY );
        if ( empty( $raw ) ) {
            return null;
        }
        return is_array( $raw ) ? $raw : ( json_decode( (string) $raw, true ) ?: null );
    }
}
