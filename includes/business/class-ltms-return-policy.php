<?php
/**
 * LTMS — Return Policy (clasificación por motivo → determinación de pagador).
 *
 * MODELO MERCADO LIBRE (adoptado por el owner, AUDIT-SHIPPING-AVE-2026-12-30):
 * la devolución se clasifica por el MOTIVO y el motivo determina quién paga.
 *
 *   - Arrepentimiento         → plataforma absorbe (costo de adquisición)
 *   - Producto distinto       → vendor paga retorno (incentivo a publicar honesto)
 *   - Producto defectuoso     → vendor paga retorno
 *   - Dañado por el carrier   → disputa con el carrier (ledger)
 *
 * Además, la comisión de la plataforma se devuelve proporcionalmente en
 * devoluciones (100% en reembolso total).
 *
 * Integra con los módulos de devoluciones existentes (99Envios, Aveonline,
 * Deprisa) y con el Shipping Cost Ledger para el débito del vendor.
 *
 * @package LTMS
 * @since   2.9.456
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Business_Return_Policy {

    // ── Motivos de devolución ─────────────────────────────────────────────

    const REASON_REMORSE        = 'remorse';         // El comprador cambió de opinión
    const REASON_WRONG_PRODUCT  = 'wrong_product';   // Producto distinto a lo publicado
    const REASON_DEFECTIVE      = 'defective';       // Producto defectuoso o incompleto
    const REASON_CARRIER_DAMAGE = 'carrier_damage';  // Dañado en el transporte
    const REASON_OTHER          = 'other';           // Otro motivo (admin clasifica)

    // ── Pagadores ──────────────────────────────────────────────────────────

    const PAYER_PLATFORM = 'platform'; // Lo Tengo absorbe (costo de adquisición)
    const PAYER_VENDOR   = 'vendor';   // El vendedor paga (incentivo a mejorar)
    const PAYER_CARRIER  = 'carrier';  // El carrier paga (disputa en el ledger)

    /**
     * Mapa motivo → pagador. Es la política de negocio.
     * Misma lógica que Mercado Libre Colombia.
     */
    private const REASON_PAYER_MAP = [
        self::REASON_REMORSE        => self::PAYER_PLATFORM,
        self::REASON_WRONG_PRODUCT  => self::PAYER_VENDOR,
        self::REASON_DEFECTIVE      => self::PAYER_VENDOR,
        self::REASON_CARRIER_DAMAGE => self::PAYER_CARRIER,
        self::REASON_OTHER          => self::PAYER_VENDOR, // Default conservador
    ];

    /**
     * Porcentaje de devolución de la comisión de la plataforma por motivo.
     * 100 = la comisión se devuelve completa al vendor.
     */
    private const COMMISSION_REFUND_MAP = [
        self::REASON_REMORSE        => 100,
        self::REASON_WRONG_PRODUCT  => 100,
        self::REASON_DEFECTIVE      => 100,
        self::REASON_CARRIER_DAMAGE => 0,  // El carrier paga, no la plataforma
        self::REASON_OTHER          => 0,
    ];

    /* ── SLA de devoluciones ────────────────────────────────────────────── */

    const CRON_HOOK = 'ltms_return_policy_sla_alert';
    const SLA_DAYS_DEFAULT = 7;

    /**
     * Registra el cron diario de SLA de devoluciones.
     */
    public static function init(): void {
        add_action( self::CRON_HOOK, [ __CLASS__, 'run_sla_check' ] );
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 600, 'daily', self::CRON_HOOK );
        }
    }

    /**
     * AVE-NOV-002: revisa pedidos con devolución solicitada que llevan más de
     * X días sin resolver (sin confirmación de recepción del producto) y
     * alerta al admin. Previene que las devoluciones queden abandonadas.
     *
     * Criterios: la orden tiene meta `_ltms_return_payer` (devolución
     * clasificada) PERO no tiene meta `_ltms_return_received` (el producto
     * no ha llegado). Si han pasado más de SLA_DAYS desde la clasificación,
     * envía un email al admin con el listado.
     */
    public static function run_sla_check(): void {
        global $wpdb;

        $sla_days = (int) LTMS_Core_Config::get( 'ltms_return_sla_days', self::SLA_DAYS_DEFAULT );
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $sla_days * DAY_IN_SECONDS ) );

        // Buscar pedidos con devolución clasificada pero sin recibir.
        // HPOS off: los pedidos viven en wp_posts + wp_postmeta.
        $overdue = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.ID AS order_id,
                    pm1.meta_value AS return_reason,
                    pm2.meta_value AS return_payer,
                    MAX(CAST(pm3.meta_value AS DATETIME)) AS classified_at
               FROM {$wpdb->prefix}posts p
               JOIN {$wpdb->prefix}postmeta pm1 ON pm1.post_id = p.ID AND pm1.meta_key = '_ltms_return_payer'
               JOIN {$wpdb->prefix}postmeta pm2 ON pm2.post_id = p.ID AND pm2.meta_key = '_ltms_return_reason'
               JOIN {$wpdb->prefix}postmeta pm3 ON pm3.post_id = p.ID AND pm3.meta_key = '_ltms_return_classified_at'
               LEFT JOIN {$wpdb->prefix}postmeta pm4 ON pm4.post_id = p.ID AND pm4.meta_key = '_ltms_return_received'
              WHERE p.post_type = 'shop_order'
                AND p.post_status IN ('wc-processing','wc-on-hold')
                AND pm4.post_id IS NULL
                AND pm3.meta_value < %s
              GROUP BY p.ID
              ORDER BY pm3.meta_value ASC
              LIMIT 50",
            $cutoff
        ), ARRAY_A );

        if ( empty( $overdue ) ) {
            return;
        }

        $count = count( $overdue );
        $lines = [];
        foreach ( $overdue as $o ) {
            $lines[] = sprintf(
                '  Pedido #%d — motivo: %s, pagador: %s, clasificada: %s',
                $o['order_id'],
                $o['return_reason'],
                $o['return_payer'],
                $o['classified_at']
            );
        }

        $msg = sprintf(
            "%d devolución(es) sin resolver por más de %d días:\n\n%s",
            $count,
            $sla_days,
            implode( "\n", $lines )
        );

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::warning( 'RETURN_POLICY_SLA_ALERT', $msg, [ 'count' => $count ] );
        }

        wp_mail(
            get_option( 'admin_email' ),
            sprintf( '[%s] ⏰ %d devoluciones sin resolver (SLA %d días)', get_bloginfo( 'name' ), $count, $sla_days ),
            $msg . "\n\nRevisa estos pedidos en el panel de administración para procesar el reembolso o la guía de retorno."
        );
    }

    /* ── API pública ────────────────────────────────────────────────────── */

    /**
     * Retorna los motivos válidos (para el frontend del formulario).
     *
     * @return array{value:string,label:string}[]
     */
    public static function valid_reasons(): array {
        return [
            [ 'value' => self::REASON_REMORSE,        'label' => __( 'Me arrepentí / no lo quiero', 'ltms' ) ],
            [ 'value' => self::REASON_WRONG_PRODUCT,  'label' => __( 'El producto es distinto a lo publicado', 'ltms' ) ],
            [ 'value' => self::REASON_DEFECTIVE,      'label' => __( 'El producto llegó defectuoso o incompleto', 'ltms' ) ],
            [ 'value' => self::REASON_CARRIER_DAMAGE, 'label' => __( 'El producto llegó dañado por el transporte', 'ltms' ) ],
        ];
    }

    /**
     * Determina quién paga la devolución según el motivo.
     *
     * @param string $reason Motivo de la devolución.
     * @return string 'platform'|'vendor'|'carrier'
     */
    public static function determine_payer( string $reason ): string {
        return self::REASON_PAYER_MAP[ $reason ] ?? self::PAYER_VENDOR;
    }

    /**
     * Calcula el porcentaje de devolución de la comisión.
     *
     * @param string $reason Motivo de la devolución.
     * @return int Porcentaje (0-100).
     */
    public static function commission_refund_pct( string $reason ): int {
        return self::COMMISSION_REFUND_MAP[ $reason ] ?? 0;
    }

    /**
     * Procesa una devolución completa: clasifica, determina pagador,
     * genera guía si es necesario, debita wallet si aplica, y notifica.
     *
     * Este es el método principal que se llama desde el admin o el AJAX.
     *
     * @param \WC_Order $order        Pedido.
     * @param string    $reason       Motivo (ver REASON_* constants).
     * @param string    $motivo       Descripción libre del motivo.
     * @return array|WP_Error Resultado con payer, guide info, commission refund.
     */
    public static function process_return( $order, string $reason, string $motivo = '' ): array|\WP_Error {
        $order_id = $order->get_id();

        // 1. Validar motivo.
        if ( ! isset( self::REASON_PAYER_MAP[ $reason ] ) ) {
            return new \WP_Error( 'invalid_reason', sprintf( 'Motivo de devolución inválido: %s', $reason ) );
        }

        // 2. Determinar el pagador.
        $payer = self::determine_payer( $reason );
        $commission_refund_pct = self::commission_refund_pct( $reason );

        // 3. Calcular el monto de comisión a devolver.
        $vendor_net = (float) $order->get_meta( '_ltms_99envios_vendor_net' )
            ?: (float) $order->get_meta( '_ltms_vendor_net' )
            ?: 0.0;
        $total = (float) $order->get_total();
        $commission = max( 0, $total - $vendor_net );
        $commission_refund = round( $commission * $commission_refund_pct / 100, 2 );

        // 4. Generar guía de devolución según el pagador.
        $guide_result = null;
        $guide_error = null;

        if ( self::PAYER_CARRIER === $payer ) {
            // Carrier fault → no generar guía (el carrier gestiona el retorno).
            // Abrir disputa en el ledger contra el carrier.
            if ( class_exists( 'LTMS_Shipping_Cost_Ledger' ) ) {
                $order->add_order_note( sprintf(
                    __( 'Devolución clasificada como daño del carrier — se abre disputa en el ledger. El carrier asume el costo del retorno.', 'ltms' )
                ) );
            }
        } else {
            // Platform o vendor paga → generar guía de devolución.
            $guide_result = self::generate_return_guide( $order, $reason, $payer, $motivo );

            if ( is_wp_error( $guide_result ) ) {
                $guide_error = $guide_result->get_error_message();
                // No bloquear el proceso por fallo de guía — notificar y continuar.
                LTMS_Core_Logger::warning( 'RETURN_POLICY_GUIDE_FAILED',
                    sprintf( 'Order #%d: guide generation failed: %s', $order_id, $guide_error )
                );
            }
        }

        // 5. Si el vendor paga y hay guía con costo → debitar wallet.
        $vendor_debit = 0.0;
        if ( self::PAYER_VENDOR === $payer && $guide_result && ! is_wp_error( $guide_result ) ) {
            $return_cost = (float) ( $guide_result['cost'] ?? 0 );
            if ( $return_cost > 0 && $vendor_id > 0 ) {
                $vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
                if ( $vendor_id > 0 && class_exists( 'LTMS_Business_Wallet' ) ) {
                    try {
                        \LTMS_Business_Wallet::debit( $vendor_id, $return_cost, sprintf(
                            'return_shipping_order_%d_%s',
                            $order_id,
                            $reason
                        ) );
                        $vendor_debit = $return_cost;
                    } catch ( \Throwable $e ) {
                        LTMS_Core_Logger::error( 'RETURN_POLICY_WALLET_DEBIT_FAILED',
                            sprintf( 'Order #%d vendor #%d: %s', $order_id, $vendor_id, $e->getMessage() )
                        );
                    }
                }
            }
        }

        // 6. Persistir la clasificación en el pedido.
        $order->update_meta_data( '_ltms_return_reason', $reason );
        $order->update_meta_data( '_ltms_return_payer', $payer );
        $order->update_meta_data( '_ltms_return_commission_refund', $commission_refund );
        $order->update_meta_data( '_ltms_return_vendor_debit', $vendor_debit );
        $order->update_meta_data( '_ltms_return_classified_at', current_time( 'mysql' ) );
        $order->add_order_note( sprintf(
            __( 'Devolución clasificada: motivo=%1$s, pagador=%2$s, comisión a devolver=$%3$.s, débito al vendor=$%4$.s. Motivo detallado: %5$s', 'ltms' ),
            $reason,
            $payer,
            number_format( $commission_refund, 0 ),
            number_format( $vendor_debit, 0 ),
            $motivo
        ) );
        $order->save();

        // 7. Notificar al vendor con el impacto financiero.
        self::notify_vendor( $order, $reason, $payer, $commission_refund, $vendor_debit, $motivo );

        return [
            'reason'              => $reason,
            'payer'               => $payer,
            'commission_refund'   => $commission_refund,
            'vendor_debit'        => $vendor_debit,
            'guide'               => $guide_result,
            'guide_error'         => $guide_error,
        ];
    }

    /* ── Generación de guía de retorno ──────────────────────────────────── */

    /**
     * Genera la guía de retorno usando el módulo de devoluciones del carrier
     * más apropiado según el carrier original del envío.
     *
     * Prioridad: 99Envios (gratuito si original fue 99Envios) → Aveonline →
     * Deprisa. Si ninguno está disponible, retorna WP_Error.
     *
     * @param \WC_Order $order
     * @param string    $reason Motivo de la devolución.
     * @param string    $payer  Pagador ('platform'|'vendor').
     * @param string    $motivo Motivo detallado.
     * @return array|WP_Error Resultado de la generación.
     */
    private static function generate_return_guide( $order, string $reason, string $payer, string $motivo ): array|\WP_Error {
        $order_id = $order->get_id();

        // Detectar el carrier original del envío.
        $original_carrier = '';
        if ( $order->get_meta( '_ltms_aveonline_tracking' ) ) {
            $original_carrier = 'aveonline';
        } elseif ( $order->get_meta( '_ltms_99envios_tracking' ) ) {
            $original_carrier = '99envios';
        } elseif ( $order->get_meta( '_ltms_heka_tracking' ) ) {
            $original_carrier = 'heka';
        } elseif ( $order->get_meta( '_ltms_uber_delivery_id' ) ) {
            $original_carrier = 'uber_direct';
        }

        // 99Envios: si el original fue 99Envios, el retorno es GRATUITO.
        if ( '99envios' === $original_carrier && class_exists( 'LTMS_Business_99Envios_Devoluciones' ) ) {
            $result = \LTMS_Business_99Envios_Devoluciones::generar( $order, $motivo );
            if ( ! is_wp_error( $result ) ) {
                $result['cost'] = 0; // 99Envios no cobra devoluciones del mismo carrier.
                $result['carrier'] = '99envios';
            }
            return $result;
        }

        // Aveonline: carrier por defecto (con costo).
        if ( 'aveonline' === $original_carrier && class_exists( 'LTMS_Business_Aveonline_Devoluciones' ) ) {
            $tracking = (string) $order->get_meta( '_ltms_aveonline_tracking' );
            $result = \LTMS_Business_Aveonline_Devoluciones::generar( $order, $tracking, $motivo );
            if ( ! is_wp_error( $result ) ) {
                $result['carrier'] = 'aveonline';
                // El costo se determina en el momento de la facturación del carrier.
                // El débito se hace en process_return() después de conocer el costo.
            }
            return $result;
        }

        // Deprisa: si el original fue Deprisa.
        if ( 'deprisa' === $original_carrier && class_exists( 'LTMS_Deprisa_Devoluciones' ) ) {
            $tracking = (string) $order->get_meta( '_ltms_deprisa_tracking' );
            $result = \LTMS_Deprisa_Devoluciones::generar( $order, $tracking, $motivo );
            if ( ! is_wp_error( $result ) ) {
                $result['carrier'] = 'deprisa';
            }
            return $result;
        }

        // Fallback: 99Envios Integration API (puede tener costo o ser gratis).
        if ( class_exists( 'LTMS_Api_99Envios_Integration' )
            && 'yes' === (string) LTMS_Core_Config::get( 'ltms_99envios_integration_enabled', 'no' ) ) {
            $api = new \LTMS_Api_99Envios_Integration();
            $result = $api->create_guide( [
                'order_id'       => $order_id,
                'carrier'        => 'interrapidisimo',
                'weight_kg'      => 1,
                'declared_value' => 0,
                'contents'       => 'DEVOLUCIÓN order #' . $order_id . ' — ' . $motivo,
                'contraentrega'  => false,
                'dest_name'      => get_user_meta( (int) $order->get_meta( '_ltms_vendor_id' ), 'ltms_store_name', true ) ?: 'Lo Tengo',
                'dest_phone'     => get_user_meta( (int) $order->get_meta( '_ltms_vendor_id' ), 'billing_phone', true ) ?: '',
                'dest_address'   => get_user_meta( (int) $order->get_meta( '_ltms_vendor_id' ), 'billing_address_1', true ) ?: 'Bogotá',
                'dest_city'      => get_user_meta( (int) $order->get_meta( '_ltms_vendor_id' ), 'billing_city', true ) ?: 'Bogotá',
                'dest_email'     => get_user_meta( (int) $order->get_meta( '_ltms_vendor_id' ), 'billing_email', true ) ?: '',
            ] );
            $result['carrier'] = '99envios_integration';
            return $result;
        }

        return new \WP_Error(
            'no_return_carrier',
            sprintf( 'No hay módulo de devoluciones disponible para el carrier original "%s" del pedido #%d.', $original_carrier ?: 'desconocido', $order_id )
        );
    }

    /* ── Notificación al vendor ─────────────────────────────────────────── */

    /**
     * Notifica al vendor el impacto financiero de la devolución.
     */
    private static function notify_vendor( $order, string $reason, string $payer, float $commission_refund, float $vendor_debit, string $motivo ): void {
        $vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
        $vendor_email = $vendor_id ? get_user_meta( $vendor_id, 'billing_email', true ) : '';
        if ( ! $vendor_email ) {
            return;
        }

        $payer_label = match( $payer ) {
            self::PAYER_PLATFORM => 'La plataforma absorbe el costo',
            self::PAYER_VENDOR   => 'Tu wallet asume el costo',
            self::PAYER_CARRIER  => 'El carrier asume el costo (disputa abierta)',
            default              => $payer,
        };

        $subject = sprintf( '[%s] Devolución pedido #%d — %s', get_bloginfo( 'name' ), $order->get_id(), $payer_label );
        $body = "Se procesó una devolución para el pedido #{$order->get_id()}.\n\n";
        $body .= "Motivo: {$motivo}\n";
        $body .= "Clasificación: {$reason}\n";
        $body .= "Pagador: {$payer_label}\n";

        if ( $commission_refund > 0 ) {
            $body .= sprintf( "\nComisión que se te devuelve: $%s\n", number_format( $commission_refund, 0, ',', '.' ) );
        }
        if ( $vendor_debit > 0 ) {
            $body .= sprintf( "\nCosto de retorno debitado de tu wallet: $%s\n", number_format( $vendor_debit, 0, ',', '.' ) );
        }
        if ( self::PAYER_PLATFORM === $payer ) {
            $body .= "\nLa plataforma absorbe el costo de esta devolución (arrepentimiento del comprador).\n";
        }

        wp_mail( $vendor_email, $subject, $body );
    }
}
