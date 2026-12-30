<?php
/**
 * LTMS — Metabox "Devolución" (modelo Mercado Libre).
 *
 * UI para el Return Policy: selector de motivo + botón "Procesar devolución"
 * + estado de la devolución clasificada. Usa el modelo Mercado Libre:
 * el motivo determina automáticamente quién paga.
 *
 * AVE-UI-001 (AUDIT-SHIPPING-AVE-2026-12-30): sin esto, el
 * LTMS_Business_Return_Policy es código muerto — el admin no tiene forma
 * de clasificar devoluciones desde el panel.
 *
 * @package LTMS
 * @since   2.9.456
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Return_Policy_Metabox {

    public static function register(): void {
        foreach ( [ 'shop_order', 'woocommerce_page_wc-orders' ] as $screen ) {
            add_meta_box( 'ltms_return_policy', '↩️ Devolución (Política)', [ self::class, 'render' ], $screen, 'normal', 'high' );
        }
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_scripts' ] );
        add_action( 'wp_ajax_ltms_process_return', [ self::class, 'ajax_process_return' ] );
        add_action( 'wp_ajax_ltms_recover_guide', [ self::class, 'ajax_recover_guide' ] );
    }

    public static function enqueue_scripts( string $hook ): void {
        if ( ! in_array( $hook, [ 'post.php', 'post-new.php', 'woocommerce_page_wc-orders' ], true ) ) {
            return;
        }

        $css = '
            .ltms-rp-metabox { font-size:13px; }
            .ltms-rp-metabox select, .ltms-rp-metabox input[type=text] { width:100%; max-width:400px; }
            .ltms-rp-metabox .ltms-rp-row { margin-bottom:10px; }
            .ltms-rp-metabox .ltms-rp-btn { display:inline-block; padding:5px 15px; font-size:13px; cursor:pointer; border-radius:4px; border:none; color:#fff; margin:2px 2px 0 0; }
            .ltms-rp-metabox .ltms-rp-btn-process { background:#d63638; }
            .ltms-rp-metabox .ltms-rp-btn-recover { background:#007cba; }
            .ltms-rp-metabox .ltms-rp-msg { margin-top:8px; padding:6px 10px; border-radius:4px; display:none; }
            .ltms-rp-metabox .ltms-rp-msg-ok { background:#d4edda; color:#155724; border:1px solid #c3e6cb; }
            .ltms-rp-metabox .ltms-rp-msg-err { background:#f8d7da; color:#721c24; border:1px solid #f5c6cb; }
            .ltms-rp-metabox .ltms-rp-classified { background:#e8f4fd; padding:10px; border-radius:4px; margin-top:8px; }
            .ltms-rp-metabox .ltms-rp-classified dt { font-weight:600; display:inline; }
            .ltms-rp-metabox .ltms-rp-classified dd { display:inline; margin-left:5px; }
        ';
        wp_add_inline_style( 'woocommerce_admin_styles', $css );

        $js = '
        jQuery(function($){
            function rp_ajax(action, data, $btn, $msg, reload) {
                $btn.prop("disabled", true);
                $.post(ajaxurl, $.extend({ action: action, nonce: $btn.data("nonce") }, data), function(r) {
                    $btn.prop("disabled", false);
                    $msg.removeClass("ltms-rp-msg-ok ltms-rp-msg-err")
                        .addClass("ltms-rp-msg " + (r.success ? "ltms-rp-msg-ok" : "ltms-rp-msg-err"))
                        .text(r.data && r.data.message ? r.data.message : (r.data && r.data.payer ? "Clasificado: " + r.data.payer : "Procesado."))
                        .show();
                    if (r.success && reload) setTimeout(function(){ location.reload(); }, 1800);
                }).fail(function(){
                    $btn.prop("disabled", false);
                    $msg.addClass("ltms-rp-msg ltms-rp-msg-err").text("Error de conexión.").show();
                });
            }

            $(document).on("click", ".ltms-rp-btn-process", function(){
                var $b = $(this), $box = $b.closest(".ltms-rp-metabox");
                var reason = $box.find(".ltms-rp-reason").val();
                var motivo = $box.find(".ltms-rp-motivo").val() || "";
                if (!reason) { alert("Selecciona el motivo de la devolución."); return; }
                rp_ajax("ltms_process_return", { order_id: $b.data("order-id"), reason: reason, motivo: motivo }, $b, $box.find(".ltms-rp-msg"), true);
            });

            $(document).on("click", ".ltms-rp-btn-recover", function(){
                var $b = $(this), $box = $b.closest(".ltms-rp-metabox");
                rp_ajax("ltms_recover_guide", { order_id: $b.data("order-id") }, $b, $box.find(".ltms-rp-msg"), true);
            });
        });
        ';
        wp_add_inline_script( 'jquery', $js );
    }

    public static function render( $post_or_order ): void {
        $order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
        if ( ! $order ) {
            echo '<p>Pedido no disponible.</p>';
            return;
        }

        $order_id   = $order->get_id();
        $reason     = $order->get_meta( '_ltms_return_reason' );
        $payer      = $order->get_meta( '_ltms_return_payer' );
        $commission = (float) $order->get_meta( '_ltms_return_commission_refund' );
        $debit      = (float) $order->get_meta( '_ltms_return_vendor_debit' );
        $classified = $order->get_meta( '_ltms_return_classified_at' );
        $nonce      = wp_create_nonce( 'ltms_return_policy' );
        $nonce_rec  = wp_create_nonce( 'ltms_aveonline_recover' );
        $reasons    = \LTMS_Business_Return_Policy::valid_reasons();

        echo '<div class="ltms-rp-metabox">';

        if ( $classified ) {
            // Ya clasificada — mostrar resultado.
            $payer_labels = [
                'platform' => '🏛️ Plataforma absorbe',
                'vendor'   => '👤 Vendedor paga',
                'carrier'  => '🚚 Carrier asume (disputa)',
            ];
            $reason_labels = array_column( \LTMS_Business_Return_Policy::valid_reasons(), 'label', 'value' );

            echo '<div class="ltms-rp-classified">';
            echo '<p><strong>Devolución clasificada</strong> (' . esc_html( $classified ) . ')</p>';
            echo '<dl>';
            echo '<dt>Motivo:</dt><dd>' . esc_html( $reason_labels[ $reason ] ?? $reason ) . '</dd><br>';
            echo '<dt>Pagador:</dt><dd>' . esc_html( $payer_labels[ $payer ] ?? $payer ) . '</dd><br>';
            if ( $commission > 0 ) {
                echo '<dt>Comisión a devolver:</dt><dd>$' . esc_html( number_format( $commission, 0, ',', '.' ) ) . '</dd><br>';
            }
            if ( $debit > 0 ) {
                echo '<dt>Débito al vendor:</dt><dd>$' . esc_html( number_format( $debit, 0, ',', '.' ) ) . '</dd><br>';
            }
            echo '</dl>';
            echo '</div>';
        } else {
            // Sin clasificar — mostrar el formulario.
            echo '<div class="ltms-rp-row">';
            echo '<label for="ltms-rp-reason"><strong>Motivo de la devolución:</strong></label><br>';
            echo '<select id="ltms-rp-reason" class="ltms-rp-reason">';
            echo '<option value="">— Selecciona —</option>';
            foreach ( $reasons as $r ) {
                echo '<option value="' . esc_attr( $r['value'] ) . '">' . esc_html( $r['label'] ) . '</option>';
            }
            echo '</select>';
            echo '</div>';

            echo '<div class="ltms-rp-row">';
            echo '<label for="ltms-rp-motivo"><strong>Motivo detallado (opcional):</strong></label><br>';
            echo '<input type="text" id="ltms-rp-motivo" class="ltms-rp-motivo" placeholder="Descripción adicional...">';
            echo '</div>';

            echo '<button type="button" class="ltms-rp-btn ltms-rp-btn-process" data-order-id="' . esc_attr( $order_id ) . '" data-nonce="' . esc_attr( $nonce ) . '">';
            echo '↩️ Procesar devolución</button>';
        }

        // Botón recuperar guía (siempre disponible).
        echo '<p style="margin-top:10px;">';
        echo '<button type="button" class="ltms-rp-btn ltms-rp-btn-recover" data-order-id="' . esc_attr( $order_id ) . '" data-nonce="' . esc_attr( $nonce_rec ) . '">';
        echo '🔍 Recuperar guía por pedido</button>';
        echo '<span style="color:#999;font-size:11px;margin-left:8px;">Busca la guía en el carrier por orden de compra.</span>';
        echo '</p>';

        echo '<div class="ltms-rp-msg"></div>';
        echo '</div>';
    }

    /* ── AJAX ───────────────────────────────────────────────────────────── */

    public static function ajax_process_return(): void {
        check_ajax_referer( 'ltms_return_policy', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'Sin permisos.' ], 403 );
        }

        $order_id = absint( $_POST['order_id'] ?? 0 );
        $reason   = sanitize_key( $_POST['reason'] ?? '' );
        $motivo   = sanitize_text_field( $_POST['motivo'] ?? '' );

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( [ 'message' => 'Pedido no encontrado.' ] );
        }

        $result = \LTMS_Business_Return_Policy::process_return( $order, $reason, $motivo );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        $payer_labels = [
            'platform' => 'Plataforma absorbe el costo',
            'vendor'   => 'Vendedor paga (wallet debitada)',
            'carrier'  => 'Carrier asume (disputa abierta)',
        ];

        wp_send_json_success( [
            'message' => sprintf(
                'Devolución clasificada: %s. %s',
                $result['reason'],
                $payer_labels[ $result['payer'] ] ?? $result['payer']
            ),
            'payer'   => $result['payer'],
            'guide'   => $result['guide'],
        ] );
    }

    public static function ajax_recover_guide(): void {
        check_ajax_referer( 'ltms_aveonline_recover', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => 'Sin permisos.' ], 403 );
        }

        $order_id = absint( $_POST['order_id'] ?? 0 );
        if ( ! $order_id ) {
            wp_send_json_error( [ 'message' => 'order_id requerido.' ] );
        }

        $result = \LTMS_Business_Aveonline_Guias::find_guide_by_order( $order_id );

        if ( ! $result['found'] ) {
            wp_send_json_error( [ 'message' => $result['message'] ] );
        }

        wp_send_json_success( [ 'message' => $result['message'], 'numguia' => $result['numguia'] ] );
    }
}
