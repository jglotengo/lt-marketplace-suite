<?php
/**
 * LTMS API Gateway Openpay MX
 * @package LTMS
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}



// ─────────────────────────────────────────────────────────────────────────────
// OPENPAY MX GATEWAY  (v1.7.5)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Class LTMS_Api_Gateway_Openpay_MX
 *
 * Pasarela Openpay para México (MXN).
 * Soporta: tarjeta, OXXO y SPEI.
 */
class LTMS_Api_Gateway_Openpay_MX extends WC_Payment_Gateway {

    public function __construct() {
        $this->id                 = 'ltms_openpay_mx';
        $this->has_fields         = true;
        $this->method_title       = __( 'Openpay México — LT Marketplace', 'ltms' );
        $this->method_description = __( 'Pago con tarjeta, OXXO y SPEI vía Openpay México (MXN).', 'ltms' );
        $this->supports           = [ 'products', 'refunds' ];
        $this->init_form_fields();
        $this->init_settings();
        $this->title       = $this->get_option( 'title', __( 'Pago con tarjeta / OXXO / SPEI (Openpay MX)', 'ltms' ) );
        $this->description = $this->get_option( 'description', __( 'Paga de forma segura con Openpay México.', 'ltms' ) );
        $this->enabled     = $this->get_option( 'enabled', 'yes' );
        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_checkout_scripts' ] );
        if ( is_admin() && 'yes' === $this->enabled ) {
            add_action( 'admin_notices', [ $this, 'maybe_show_credentials_notice' ] );
        }
    }

    /**
     * Lee y, si hace falta, migra la private key del gateway a ciphertext.
     * Así una credencial creada desde WooCommerce no queda en claro aunque
     * nunca se pase por la pantalla central LTMS.
     */
    private function get_private_key(): string {
        $raw = (string) $this->get_option( 'private_key', '' );
        if ( '' === $raw ) { return ''; }

        $encrypted = LTMS_Core_Security::encrypt_if_plain( $raw );
        if ( $encrypted !== $raw ) {
            $settings = get_option( 'woocommerce_ltms_openpay_mx_settings', [] );
            $settings = is_array( $settings ) ? $settings : [];
            $settings['private_key'] = $encrypted;
            update_option( 'woocommerce_ltms_openpay_mx_settings', $settings );
        }

        return LTMS_Core_Security::maybe_decrypt( $encrypted );
    }

    public function maybe_show_credentials_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
        $merchant_id = $this->get_option( 'merchant_id', '' );
        $private_key = $this->get_private_key();
        if ( empty( $merchant_id ) || empty( $private_key ) ) {
            $url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=ltms_openpay_mx' );
            echo '<div class="notice notice-error is-dismissible"><p>' .
                 sprintf( wp_kses( __( '<strong>LTMS Openpay MX:</strong> Gateway activo sin credenciales. <a href="%s">Configurar</a>.', 'ltms' ), [ 'strong' => [], 'a' => [ 'href' => [] ] ] ), esc_url( $url ) ) .
                 '</p></div>';
        }
    }

    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled'        => [ 'title' => __( 'Habilitar', 'ltms' ), 'type' => 'checkbox', 'label' => __( 'Habilitar Openpay México', 'ltms' ), 'default' => 'yes' ],
            'title'          => [ 'title' => __( 'Título', 'ltms' ), 'type' => 'text', 'default' => __( 'Pago con tarjeta / OXXO / SPEI (Openpay MX)', 'ltms' ), 'desc_tip' => true ],
            'description'    => [ 'title' => __( 'Descripción', 'ltms' ), 'type' => 'textarea', 'default' => __( 'Paga con Openpay México.', 'ltms' ) ],
            'testmode'       => [ 'title' => __( 'Sandbox', 'ltms' ), 'type' => 'checkbox', 'label' => __( 'Modo de pruebas', 'ltms' ), 'default' => 'yes', 'desc_tip' => true ],
            'merchant_id'    => [ 'title' => __( 'Merchant ID (MX)', 'ltms' ), 'type' => 'text', 'description' => __( 'Merchant ID de dashboard.openpay.mx', 'ltms' ), 'default' => '', 'desc_tip' => true ],
            'public_key'     => [ 'title' => __( 'Clave Pública (MX)', 'ltms' ), 'type' => 'text', 'description' => __( 'pk_... de Openpay MX', 'ltms' ), 'default' => '', 'desc_tip' => true ],
            'private_key'    => [ 'title' => __( 'Clave Privada (MX)', 'ltms' ), 'type' => 'password', 'description' => __( 'sk_... de Openpay MX', 'ltms' ), 'default' => '', 'desc_tip' => true ],
            'payment_method' => [ 'title' => __( 'Método', 'ltms' ), 'type' => 'select', 'options' => [ 'card' => __( 'Tarjeta', 'ltms' ), 'oxxo' => 'OXXO', 'spei' => 'SPEI' ], 'default' => 'card' ],
        ];
    }

    public function payment_fields(): void {
        if ( $this->description ) { echo '<p>' . esc_html( $this->description ) . '</p>'; }
        $method = $this->get_option( 'payment_method', 'card' );
        echo '<input type="hidden" name="_ltms_openpay_mx_method" value="' . esc_attr( $method ) . '" />';
        if ( 'card' === $method ) {
            echo '<fieldset id="ltms-openpay-mx-fields" style="border:0;padding:0;margin:0;">';
            echo '<div id="ltms-openpay-mx-card" style="padding:10px;border:1px solid #ccc;border-radius:4px;background:#fff;min-height:40px;"></div>';
            echo '<input type="hidden" name="openpay_mx_token" id="ltms_openpay_mx_token" value="" />';
            echo '<input type="hidden" name="openpay_mx_device_session_id" id="ltms_openpay_mx_device" value="" />';
            echo '</fieldset>';
        } elseif ( 'oxxo' === $method ) {
            echo '<p>' . esc_html__( 'Se generará una referencia OXXO al confirmar el pedido.', 'ltms' ) . '</p>';
        } else {
            echo '<p>' . esc_html__( 'Se generará una CLABE SPEI para transferencia bancaria.', 'ltms' ) . '</p>';
        }
    }

    public function validate_fields(): bool {
        $method = sanitize_text_field( wp_unslash( $_POST['_ltms_openpay_mx_method'] ?? 'card' ) );
        if ( 'card' === $method && empty( sanitize_text_field( wp_unslash( $_POST['openpay_mx_token'] ?? '' ) ) ) ) {
            wc_add_notice( __( 'Por favor completa los datos de tu tarjeta.', 'ltms' ), 'error' );
            return false;
        }
        return true;
    }

    public function process_payment( $order_id ): array {
        $order = wc_get_order( $order_id );
        if ( ! $order ) { wc_add_notice( __( 'Pedido no encontrado.', 'ltms' ), 'error' ); return [ 'result' => 'fail' ]; }
        $merchant_id = $this->get_option( 'merchant_id', '' );
        $private_key = $this->get_private_key();
        if ( empty( $merchant_id ) || empty( $private_key ) ) {
            wc_add_notice( __( 'Openpay MX no está configurado.', 'ltms' ), 'error' );
            return [ 'result' => 'fail' ];
        }
        $method = sanitize_text_field( wp_unslash( $_POST['_ltms_openpay_mx_method'] ?? 'card' ) );

        // AUDIT-FUNNEL-PAY-07 FIX (P0 MX): antes instanciaba
        // `new LTMS_Api_Openpay( $merchant_id, $private_key, $public_key, 'MX', $sandbox )`
        // pero la firma real del constructor es `__construct( ?string $country_override )`
        // → el merchant_id llegaba como $country_override →
        // InvalidArgumentException('País no soportado: mABC123...') en TODO intento.
        // Además create_charge() se llamaba con array (firma real: 7 args
        // posicionales), create_oxxo_charge() con $nombre string donde espera
        // array $customer, y SPEI vía create_pse_charge() (Colombia-only, lanza
        // 'PSE solo disponible en Colombia' — bug M-114 solo corregido en el
        // checkout MX custom, no aquí). Ahora: sync de credenciales al patrón
        // de opciones del kernel + factory (igual que el gateway CO) y firmas
        // reales de cada método.
        try {
            $encrypted_key = LTMS_Core_Security::encrypt_if_plain( $private_key );
            update_option( 'ltms_openpay_MX_merchant_id', $merchant_id );
            update_option( 'ltms_openpay_MX_private_key', $encrypted_key );
            update_option( 'ltms_openpay_mx_merchant', $merchant_id );
            update_option( 'ltms_openpay_mx_priv_key', $encrypted_key );
            LTMS_Api_Factory::reset( 'openpay' );
            /** @var LTMS_Api_Openpay $openpay */
            $openpay = LTMS_Api_Factory::get( 'openpay' );
        } catch ( \Throwable $e ) {
            wc_add_notice( esc_html( $e->getMessage() ), 'error' );
            return [ 'result' => 'fail' ];
        }

        $amount = (float) $order->get_total();
        // phpcs:disable WordPress.Security.NonceVerification
        $card_token = sanitize_text_field( wp_unslash( $_POST['openpay_mx_token'] ?? '' ) );
        $device_id  = sanitize_text_field( wp_unslash( $_POST['openpay_mx_device_session_id'] ?? '' ) );
        // phpcs:enable
        $customer = [
            'name'  => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
            'email' => $order->get_billing_email(),
        ];
        $description = sprintf( __( 'Pedido #%d — lo-tengo.com.co', 'ltms' ), $order_id );

        try {
            if ( 'card' === $method ) {
                $result = $openpay->create_charge(
                    $card_token,
                    $amount,
                    $description,
                    array_merge( $customer, [ 'phone_number' => $order->get_billing_phone() ?: '0000000000' ] ),
                    (string) $order_id,
                    $device_id,
                    true
                );
            } elseif ( 'oxxo' === $method ) {
                $result = $openpay->create_oxxo_charge( $amount, $description, $customer, (string) $order_id );
            } else {
                $result = $openpay->create_spei_reference( $amount, $description, $customer, (string) $order_id );
            }
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::error( 'OPENPAY_MX_PROCESS_FAIL', $e->getMessage(), [ 'order_id' => $order_id ] );
            wc_add_notice( esc_html( $e->getMessage() ), 'error' );
            return [ 'result' => 'fail' ];
        }
        $charge_id = (string) ( $result['id'] ?? '' );
        if ( '' === $charge_id ) {
            wc_add_notice( esc_html( $result['error_message'] ?? $result['error'] ?? __( 'Error en Openpay MX.', 'ltms' ) ), 'error' );
            return [ 'result' => 'fail' ];
        }
        $order->update_meta_data( '_ltms_openpay_mx_charge_id', $charge_id );
        $order->update_meta_data( '_ltms_openpay_mx_method', $method );
        if ( 'card' === $method ) {
            // AUDIT-FUNNEL-PAY-04 FIX (mismo patrón que gateway CO): no llamar
            // payment_complete() sin validar status — in_progress (3DS) debe
            // quedar on-hold con redirect a payment_method.url.
            $charge_status = $result['status'] ?? '';
            if ( 'completed' !== $charge_status ) {
                $redirect_url = $result['raw']['payment_method']['url'] ?? '';
                if ( in_array( $charge_status, [ 'in_progress', 'charge_pending' ], true ) && ! empty( $redirect_url ) ) {
                    $order->update_status( 'on-hold', sprintf( __( 'Autenticación 3DS requerida por Openpay MX. Charge: %s', 'ltms' ), $charge_id ) );
                    $order->save();
                    return [ 'result' => 'success', 'redirect' => $redirect_url ];
                }
                wc_add_notice( __( 'El pago no se completó. Verifica tus datos e intenta de nuevo.', 'ltms' ), 'error' );
                return [ 'result' => 'fail' ];
            }
            $order->payment_complete( $charge_id );
            $order->add_order_note( sprintf( __( 'Pago tarjeta Openpay MX. Charge: %s', 'ltms' ), $charge_id ) );
        } else {
            $ref = $result['payment_method']['barcode_url'] ?? $result['payment_method']['clabe'] ?? $charge_id;
            $order->update_status( 'on-hold', sprintf( __( 'Esperando pago %s. Ref: %s', 'ltms' ), strtoupper( $method ), $ref ) );
            $order->update_meta_data( '_ltms_openpay_mx_reference', $ref );
        }
        $order->save();
        WC()->cart->empty_cart();
        return [ 'result' => 'success', 'redirect' => $order->get_checkout_order_received_url() ];
    }

    public function process_refund( $order_id, $amount = null, $reason = '' ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) { return new WP_Error( 'ltms_openpay_mx_refund', __( 'Pedido no encontrado.', 'ltms' ) ); }
        $charge_id = $order->get_meta( '_ltms_openpay_mx_charge_id', true );
        if ( empty( $charge_id ) ) { return new WP_Error( 'ltms_openpay_mx_refund', __( 'No se encontró el cargo de Openpay MX.', 'ltms' ) ); }
        // AUDIT-FUNNEL-PAY-07 FIX: misma instanciación correcta que process_payment.
        $operation_id = '';
        $wc_refunds   = is_callable( [ $order, 'get_refunds' ] ) ? $order->get_refunds() : [];
        if ( ! empty( $wc_refunds ) ) {
            $latest_refund = end( $wc_refunds );
            if ( is_object( $latest_refund ) && is_callable( [ $latest_refund, 'get_id' ] ) ) {
                $operation_id = (string) $latest_refund->get_id();
            }
        }
        try {
            $openpay = LTMS_Api_Factory::get( 'openpay' );
            $result = $openpay->create_refund( $charge_id, $amount ?? (float) $order->get_total(), $reason ?: 'Reembolso solicitado', $operation_id );
        } catch ( \Throwable $e ) {
            return new WP_Error( 'ltms_openpay_mx_refund', esc_html( $e->getMessage() ) );
        }
        if ( empty( $result['id'] ) && empty( $result['success'] ) ) {
            return new WP_Error( 'ltms_openpay_mx_refund', esc_html( $result['error_message'] ?? $result['error'] ?? 'Error' ) );
        }

        // E2E-BUYER-REFUND-RECORD (2026-11-20): registrar el id del refund Openpay
        // en meta — el webhook charge.refunded lo consulta para NO crear un refund
        // WC duplicado por dinero que el admin YA registró (el refund WC ya existe
        // en la ruta admin; el loop admin→webhook duplicaba el registro).
        if ( ! empty( $result['id'] ) ) {
            $processed   = $order->get_meta( '_ltms_openpay_refund_events' );
            $processed   = is_array( $processed ) ? $processed : [];
            $processed[] = (string) $result['id'];
            $order->update_meta_data( '_ltms_openpay_refund_events', $processed );
            $order->save_meta_data();
        }

        $order->add_order_note( sprintf( __( 'Reembolso Openpay MX. Monto: %s | Motivo: %s', 'ltms' ), wc_price( $amount ?? (float) $order->get_total() ), $reason ?: __( 'No especificado', 'ltms' ) ) );
        return true;
    }

    public function enqueue_checkout_scripts(): void {
        if ( ! is_checkout() || $this->enabled !== 'yes' ) { return; }
        $sandbox     = $this->get_option( 'testmode', 'yes' ) === 'yes';
        $merchant_id = $this->get_option( 'merchant_id', '' );
        $public_key  = $this->get_option( 'public_key', '' );
        if ( empty( $merchant_id ) || empty( $public_key ) ) { return; }
        $base = $sandbox ? 'https://sandbox-js.openpay.mx/v1.0/' : 'https://js.openpay.mx/';
        wp_enqueue_script( 'openpay-mx-js',   $base . 'openpay.v1.min.js',      [], null, true );
        wp_enqueue_script( 'openpay-mx-data', $base . 'openpay-data.v1.min.js', [ 'openpay-mx-js' ], null, true );
        wp_enqueue_script( 'ltms-openpay-mx', LTMS_ASSETS_URL . 'js/ltms-openpay-mx.js', [ 'jquery', 'openpay-mx-js', 'openpay-mx-data' ], defined( 'LTMS_VERSION' ) ? LTMS_VERSION : '1.7.5', true );
        wp_localize_script( 'ltms-openpay-mx', 'ltmsOpenpayMX', [
            'merchant_id' => $merchant_id,
            'public_key'  => $public_key,
            'sandbox'     => $sandbox,
            'method'      => $this->get_option( 'payment_method', 'card' ),
            'i18n'        => [
                'fill_all_fields'    => __( 'Completa todos los datos de tu tarjeta.', 'ltms' ),
                'invalid_card'       => __( 'Número de tarjeta inválido.', 'ltms' ),
                'card_declined'      => __( 'La tarjeta fue rechazada.', 'ltms' ),
                'card_expired'       => __( 'La tarjeta está expirada.', 'ltms' ),
                'insufficient_funds' => __( 'Fondos insuficientes.', 'ltms' ),
                'card_blocked'       => __( 'La tarjeta está bloqueada.', 'ltms' ),
                'card_error'         => __( 'No pudimos procesar tu tarjeta. Intenta de nuevo.', 'ltms' ),
                'sdk_unavailable'    => __( 'El módulo de pago no está disponible. Recarga la página.', 'ltms' ),
            ],
        ] );
    }
}

// Auto-registro en WooCommerce
add_filter( 'woocommerce_payment_gateways', static function( array $gateways ): array {
    if ( ! in_array( 'LTMS_Api_Gateway_Openpay_MX', $gateways, true ) ) {
        $gateways[] = 'LTMS_Api_Gateway_Openpay_MX';
    }
    return $gateways;
} );
