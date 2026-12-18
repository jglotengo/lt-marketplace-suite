<?php
/**
 * LTMS API Gateways — Openpay y Addi (WC_Payment_Gateway)
 *
 * Integra Openpay y Addi como pasarelas de pago nativas en WooCommerce.
 * Son registradas por LTMS_Core_Kernel::register_payment_gateways().
 *
 * @package    LTMS
 * @subpackage LTMS/includes/api/gateways
 * @version    1.7.1
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// OPENPAY GATEWAY
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Class LTMS_Api_Gateway_Openpay
 *
 * Pasarela de pago Openpay para Colombia y México.
 * Soporta: tarjetas de crédito/débito, PSE, efectivo (Bancolombia, OXXO).
 */
class LTMS_Api_Gateway_Openpay extends WC_Payment_Gateway {

    public function __construct() {
        $this->id                 = 'ltms_openpay';
        $this->has_fields         = true;
        $this->method_title       = __( 'Openpay — LT Marketplace', 'ltms' );
        $this->method_description = __( 'Pago con tarjeta, PSE y efectivo vía Openpay.', 'ltms' );
        $this->supports           = [ 'products', 'refunds' ];

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option( 'title', __( 'Pago con tarjeta / PSE (Openpay)', 'ltms' ) );
        $this->description = $this->get_option( 'description', __( 'Paga de forma segura con Openpay.', 'ltms' ) );
        $this->enabled     = $this->get_option( 'enabled', 'yes' );

        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_checkout_scripts' ] );

        // A-9 FIX: Aviso en wp-admin si el gateway está activo pero sin credenciales
        if ( is_admin() && 'yes' === $this->enabled ) {
            add_action( 'admin_notices', [ $this, 'maybe_show_credentials_notice' ] );
        }
    }

    /**
     * Muestra un aviso en wp-admin si Openpay está activo pero sin credenciales configuradas.
     *
     * @return void
     */
    public function maybe_show_credentials_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        $merchant_id = $this->get_option( 'merchant_id', '' );
        $private_key = $this->get_option( 'private_key', '' );

        if ( empty( $merchant_id ) || empty( $private_key ) ) {
            $config_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=ltms_openpay' );
            echo '<div class="notice notice-error is-dismissible"><p>' .
                 sprintf(
                     // translators: %s: URL de configuración
                     wp_kses(
                         __( '<strong>LTMS Openpay:</strong> El gateway de pago está activo pero las credenciales no están configuradas. Los compradores verán un mensaje de "método no disponible". <a href="%s">Configura las credenciales aquí</a>.', 'ltms' ),
                         [ 'strong' => [], 'a' => [ 'href' => [] ] ]
                     ),
                     esc_url( $config_url )
                 ) .
                 '</p></div>';
        }
    }

    /**
     * Saves WC gateway settings AND syncs credentials to LTMS config options
     * so that LTMS_Api_Openpay (which reads from LTMS_Core_Config) finds them.
     *
     * @return void
     */
    public function process_admin_options(): void {
        parent::process_admin_options();

        $country = LTMS_Core_Config::get_country();
        // AUDIT-FUNNEL-PAY-03 FIX (lado escritor): cifrar la private key al
        // persistirla en options — antes se guardaba en TEXTO PLANO y cualquier
        // lector estricto (decrypt() del webhook) reventaba; el valor cifrado
        // v1/v2 es leído correctamente por LTMS_Core_Security::maybe_decrypt().
        update_option( "ltms_openpay_{$country}_merchant_id", $this->get_option( 'merchant_id', '' ) );
        update_option( "ltms_openpay_{$country}_private_key",  LTMS_Core_Security::encrypt_if_plain( $this->get_option( 'private_key', '' ) ) );
        update_option( 'ltms_openpay_merchant_id', $this->get_option( 'merchant_id', '' ) );
        update_option( 'ltms_openpay_private_key',  LTMS_Core_Security::encrypt_if_plain( $this->get_option( 'private_key', '' ) ) );
        update_option( 'ltms_openpay_public_key',   $this->get_option( 'public_key', '' ) );
    }

    /**
     * Encola Openpay.js y el script de tokenización en el checkout.
     *
     * @return void
     */
    public function enqueue_checkout_scripts(): void {
        if ( ! is_checkout() || $this->enabled !== 'yes' ) {
            return;
        }

        $country = LTMS_Core_Config::get_country();
        $sdk_url = $country === 'MX' ? 'https://js.openpay.mx/' : 'https://resources.openpay.co/';

        if ( ! wp_script_is( 'openpay-js', 'enqueued' ) ) {
            wp_enqueue_script( 'openpay-js',   $sdk_url . 'openpay.v1.min.js',      [], '1.0', true );
            wp_enqueue_script( 'openpay-data', $sdk_url . 'openpay-data.v1.min.js', [ 'openpay-js' ], '1.0', true );
        }

        wp_enqueue_script(
            'ltms-openpay-gateway',
            ltms_asset_url( 'js/ltms-openpay-gateway' ),
            [ 'jquery', 'openpay-data' ],
            LTMS_VERSION,
            true
        );

        wp_localize_script( 'ltms-openpay-gateway', 'ltmsOpenpay', [
            'merchant_id' => $this->get_option( 'merchant_id', '' ),
            'public_key'  => $this->get_option( 'public_key', '' ),
            'is_sandbox'  => $this->get_option( 'testmode', 'yes' ) === 'yes',
            'i18n'        => [
                'fill_all_fields'    => __( 'Por favor completa todos los datos de la tarjeta.', 'ltms' ),
                'card_error'         => __( 'Error al procesar la tarjeta. Verifica los datos.', 'ltms' ),
                'sdk_unavailable'    => __( 'El módulo de pago no está disponible. Recarga la página.', 'ltms' ),
                'invalid_card'       => __( 'Número de tarjeta inválido.', 'ltms' ),
                'card_declined'      => __( 'La tarjeta fue rechazada.', 'ltms' ),
                'card_expired'       => __( 'La tarjeta ha vencido.', 'ltms' ),
                'insufficient_funds' => __( 'Fondos insuficientes.', 'ltms' ),
                'card_blocked'       => __( 'Tarjeta bloqueada por sospecha de fraude.', 'ltms' ),
            ],
        ] );
    }

    /**
     * Renderiza el formulario de tarjeta de crédito en el checkout de WooCommerce.
     *
     * @return void
     */
    public function payment_fields(): void {
        // A-9 FIX: Mostrar aviso de credenciales faltantes solo a admins, no al comprador.
        // Antes el error del constructor (RuntimeException) llegaba al wc_add_notice y el
        // comprador veía "Credenciales no configuradas para país CO" en el checkout.
        $merchant_id = $this->get_option( 'merchant_id', '' );
        $private_key = $this->get_option( 'private_key', '' );

        if ( empty( $merchant_id ) || empty( $private_key ) ) {
            if ( current_user_can( 'manage_woocommerce' ) ) {
                echo '<div class="woocommerce-info">' .
                     '<strong>LTMS Admin:</strong> ' .
                     esc_html__( 'Las credenciales de Openpay no están configuradas. Ve a WooCommerce → Pagos → LTMS Openpay → Configurar.', 'ltms' ) .
                     '</div>';
            } else {
                // Al comprador: mostrar mensaje amigable sin detalles técnicos
                echo '<p class="woocommerce-info">' .
                     esc_html__( 'Este método de pago no está disponible en este momento. Por favor selecciona otro método.', 'ltms' ) .
                     '</p>';
            }
            return;
        }

        if ( $this->description ) {
            echo '<p>' . wp_kses_post( $this->description ) . '</p>';
        }
        ?>
        <fieldset id="ltms-openpay-fields" style="border:0;padding:0;margin:0;">
            <p class="form-row form-row-wide">
                <label for="ltms-card-number"><?php esc_html_e( 'Número de tarjeta', 'ltms' ); ?> <span class="required">*</span></label>
                <input
                    id="ltms-card-number"
                    type="text"
                    class="input-text"
                    maxlength="19"
                    placeholder="1234 5678 9012 3456"
                    autocomplete="cc-number"
                    inputmode="numeric"
                />
            </p>
            <p class="form-row form-row-wide">
                <label for="ltms-card-name"><?php esc_html_e( 'Nombre del titular', 'ltms' ); ?> <span class="required">*</span></label>
                <input
                    id="ltms-card-name"
                    type="text"
                    class="input-text"
                    placeholder="<?php esc_attr_e( 'Como aparece en la tarjeta', 'ltms' ); ?>"
                    autocomplete="cc-name"
                />
            </p>
            <p class="form-row form-row-first">
                <label for="ltms-card-expiry"><?php esc_html_e( 'Vencimiento (MM/AA)', 'ltms' ); ?> <span class="required">*</span></label>
                <input
                    id="ltms-card-expiry"
                    type="text"
                    class="input-text"
                    maxlength="5"
                    placeholder="MM/AA"
                    autocomplete="cc-exp"
                    inputmode="numeric"
                />
            </p>
            <p class="form-row form-row-last">
                <label for="ltms-card-cvv"><?php esc_html_e( 'CVV', 'ltms' ); ?> <span class="required">*</span></label>
                <input
                    id="ltms-card-cvv"
                    type="password"
                    class="input-text"
                    maxlength="4"
                    placeholder="•••"
                    autocomplete="cc-csc"
                    inputmode="numeric"
                />
            </p>
            <div id="ltms-openpay-card-errors" role="alert" style="display:none;color:#dc3232;padding:8px;margin-top:4px;font-size:13px;background:#fbeaea;border-radius:3px;"></div>
            <input type="hidden" name="openpay_token" id="ltms_openpay_token" value="" />
            <input type="hidden" name="openpay_device_session_id" id="ltms_openpay_device" value="" />
        </fieldset>
        <?php
    }

    /**
     * Valida que el token de Openpay fue generado antes de continuar.
     *
     * v2.9.220: Mensaje más claro y específico sobre qué falta.
     *
     * @return bool
     */
    public function validate_fields(): bool {
        $token = isset( $_POST['openpay_token'] )
            ? sanitize_text_field( wp_unslash( $_POST['openpay_token'] ) )
            : '';

        if ( empty( $token ) ) {
            // v2.9.220: Mensaje más actionable.
            wc_add_notice(
                __( 'Completa todos los datos de tu tarjeta (número, titular, vencimiento y CVV) y espera 2 segundos antes de confirmar. Si el problema persiste, recarga la página.', 'ltms' ),
                'error'
            );
            return false;
        }

        return true;
    }

    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled'    => [
                'title'   => __( 'Habilitar', 'ltms' ),
                'type'    => 'checkbox',
                'label'   => __( 'Habilitar Openpay', 'ltms' ),
                'default' => 'yes',
            ],
            'title'      => [
                'title'   => __( 'Título', 'ltms' ),
                'type'    => 'text',
                'default' => __( 'Pago con tarjeta / PSE (Openpay)', 'ltms' ),
            ],
            'description' => [
                'title'   => __( 'Descripción', 'ltms' ),
                'type'    => 'textarea',
                'default' => __( 'Paga de forma segura con Openpay.', 'ltms' ),
            ],
            'testmode'   => [
                'title'   => __( 'Modo sandbox', 'ltms' ),
                'type'    => 'checkbox',
                'label'   => __( 'Activar sandbox', 'ltms' ),
                'default' => 'yes',
            ],
            'merchant_id' => [
                'title'   => __( 'Merchant ID', 'ltms' ),
                'type'    => 'text',
                'default' => '',
            ],
            'public_key' => [
                'title'   => __( 'Llave Pública', 'ltms' ),
                'type'    => 'text',
                'default' => '',
            ],
            'private_key' => [
                'title'   => __( 'Llave Privada', 'ltms' ),
                'type'    => 'password',
                'default' => '',
            ],
        ];
    }

    /**
     * Procesa el pago de un pedido.
     *
     * @param int $order_id
     * @return array{result:string, redirect:string}
     */
    public function process_payment( $order_id ): array {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wc_add_notice( __( 'Pedido no encontrado.', 'ltms' ), 'error' );
            return [ 'result' => 'failure', 'redirect' => '' ];
        }

        try {
            if ( ! class_exists( 'LTMS_Api_Openpay' ) ) {
                throw new \RuntimeException( __( 'Módulo Openpay no disponible.', 'ltms' ) );
            }

            // Sync gateway credentials to LTMS_Core_Config options so LTMS_Api_Openpay finds them.
            // The factory caches instances, so reset it to force fresh instantiation with new creds.
            // AUDIT-FUNNEL-PAY-03 FIX: cifrar la private key al persistir (antes
            // en texto plano) — el hot-path reescribía la versión cifrada que
            // guardó LTMS Admin Settings, pisándola con plaintext en cada compra.
            $country = LTMS_Core_Config::get_country();
            update_option( "ltms_openpay_{$country}_merchant_id", $this->get_option( 'merchant_id', '' ) );
            update_option( "ltms_openpay_{$country}_private_key",  LTMS_Core_Security::encrypt_if_plain( $this->get_option( 'private_key', '' ) ) );
            update_option( 'ltms_openpay_merchant_id', $this->get_option( 'merchant_id', '' ) );
            update_option( 'ltms_openpay_private_key',  LTMS_Core_Security::encrypt_if_plain( $this->get_option( 'private_key', '' ) ) );
            LTMS_Api_Factory::reset( 'openpay' );

            $client  = LTMS_Api_Factory::get( 'openpay' );

            // MONEY-E2E-OPENPAY-CHARGE-001: jamás cobrar dos veces una orden.
            if ( $order->is_paid() ) {
                return [
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                ];
            }

            $existing_txn_id = (string) $order->get_meta( '_openpay_transaction_id' );
            if ( $existing_txn_id !== '' ) {
                try {
                    $existing_charge = $client->get_charge( $existing_txn_id );
                    if ( ( $existing_charge['status'] ?? '' ) === 'completed' && $order->needs_payment() ) {
                        $order->payment_complete( $existing_txn_id );
                    }
                } catch ( \Throwable $e ) {
                    // Sin respuesta del proveedor no se emite otro cargo: queda on-hold.
                }
                if ( $order->needs_payment() ) {
                    $order->update_status( 'on-hold', __( 'Cargo Openpay previo pendiente de conciliación; no se emitió otro cobro.', 'ltms' ) );
                }
                return [
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                ];
            }

            // phpcs:ignore WordPress.Security.NonceVerification
            $token   = sanitize_text_field( wp_unslash( $_POST['openpay_token'] ?? '' ) );
            // phpcs:ignore WordPress.Security.NonceVerification
            $device  = sanitize_text_field( wp_unslash( $_POST['openpay_device_session_id'] ?? '' ) );

            // AUDIT-FUNNEL-PAY-15 FIX (P1): si el SDK JS no pudo crear la device
            // session (script bloqueado/adblock/error de red), antes se enviaba el
            // cargo SIN device_session_id de forma totalmente silenciosa y Openpay
            // lo rechazaba con un error opaco para el comprador. Ahora queda
            // registrado en el log estructurado para diagnóstico/soporte.
            // E2EFIX-03 (AUDIT-E2E-PAY-2026-11-17, P2): Openpay RECHAZA el cargo sin
            // device_session_id con 400 error 1001 "Attribute device_session_id is
            // required" (verificado en sandbox el 2026-11-17 — ya no es opcional).
            // Enviarlo = error opaco con el token posiblemente consumido. Bloquear
            // ANTES del charge con mensaje accionable para el comprador.
            if ( '' === $device ) {
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::warning(
                        'OPENPAY_DEVICE_SESSION_MISSING',
                        sprintf(
                            'Cargo de tarjeta sin device_session_id (order=%s). El SDK JS no generó la sesión de dispositivo — cargo bloqueado (E2EFIX-03).',
                            $order->get_order_number()
                        )
                    );
                }
                wc_add_notice(
                    __( 'No pudimos iniciar la verificación antifraude de tu banco (puede estar bloqueada por tu navegador). Recarga la página e intenta de nuevo.', 'ltms' ),
                    'error'
                );
                return [ 'result' => 'failure', 'redirect' => '' ];
            }

            // Claim único por orden antes del POST. Si otro proceso ya lo tomó,
            // este checkout queda pendiente de la misma operación, nunca de otra.
            $claim_added = add_post_meta( $order_id, '_ltms_openpay_charge_in_progress', time(), true );
            if ( ! $claim_added ) {
                if ( $order->needs_payment() ) {
                    $order->update_status( 'on-hold', __( 'Ya existe un cargo Openpay en curso para este pedido.', 'ltms' ) );
                }
                return [
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                ];
            }

            $result = $client->charge( [
                'order_id'         => $order_id,
                'amount'           => $order->get_total(),
                'currency'         => (string) $order->get_currency(),
                'source_id'        => $token,
                'device_session_id'=> $device,
                'description'      => sprintf( __( 'Pedido #%s', 'ltms' ), $order->get_order_number() ),
                'customer'         => [
                    'name'         => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                    'email'        => $order->get_billing_email(),
                    'phone_number' => $order->get_billing_phone(),
                ],
            ] );

            // AUDIT-FUNNEL-PAY-04 FIX (P0): antes se llamaba payment_complete()
            // SIN validar $result['status']. Openpay responde HTTP 200 con
            // status='in_progress' cuando el cargo requiere 3DS o queda en revisión
            // antifraude → la orden se marcaba pagada (carrito vaciado, producto
            // liberado) con un cargo que NUNCA se completó. Ahora:
            //   - 'completed'              → payment_complete (única vía legítima)
            //   - in_progress/charge_pending con URL de 3DS → on-hold + redirect
            //     (mismo patrón que el gateway Stripe, gateway-stripe.php:294-311)
            //   - cualquier otro estado     → error (no payment_complete)
            $charge_status = $result['status'] ?? '';
            $charge_id     = (string) ( $result['id'] ?? '' );

            // Persistir el vínculo ANTES de payment_complete/listeners. Una
            // excepción posterior ya no puede habilitar un segundo cargo.
            if ( $charge_id !== '' ) {
                $order->update_meta_data( '_openpay_transaction_id', $charge_id );
                $order->save();
            }

            if ( 'completed' !== $charge_status ) {
                $redirect_url = $result['raw']['payment_method']['url'] ?? '';
                if ( in_array( $charge_status, [ 'in_progress', 'charge_pending' ], true ) && ! empty( $redirect_url ) ) {
                    $order->update_status(
                        'on-hold',
                        sprintf(
                            /* translators: %s: charge ID */
                            __( 'Autenticación 3DS requerida por Openpay. Charge: %s', 'ltms' ),
                            $charge_id
                        )
                    );
                    $order->update_meta_data( '_openpay_transaction_id', $charge_id );
                    $order->save();
                    delete_post_meta( $order_id, '_ltms_openpay_charge_in_progress' );

                    return [
                        'result'   => 'success',
                        'redirect' => $redirect_url,
                    ];
                }
                throw new \RuntimeException(
                    sprintf(
                        /* translators: %s: estado del cargo */
                        __( 'El pago no se completó (estado: %s). Verifica tus datos e intenta de nuevo.', 'ltms' ),
                        $charge_status ?: 'desconocido'
                    )
                );
            }

            if ( $order->payment_complete( $charge_id ) === false ) {
                throw new \RuntimeException( __( 'El cobro fue recibido, pero no se pudo finalizar el pedido. Requiere conciliación.', 'ltms' ) );
            }
            delete_post_meta( $order_id, '_ltms_openpay_charge_in_progress' );

            WC()->cart->empty_cart();

            return [
                'result'   => 'success',
                'redirect' => $this->get_return_url( $order ),
            ];

        } catch ( \Throwable $e ) {
            wc_add_notice( esc_html( $e->getMessage() ), 'error' ); // EXCMSG-FIX (AUDIT-EXCMSG-API-001, P0)
            if ( empty( $claim_added ) ) {
                return [ 'result' => 'failure', 'redirect' => '' ];
            }

            $captured_id = (string) $order->get_meta( '_openpay_transaction_id' );
            if ( $captured_id !== '' ) {
                delete_post_meta( $order_id, '_ltms_openpay_charge_in_progress' );
            }
            // Sin ID la respuesta es indeterminada: conservar el claim bloquea
            // un retry ciego. Con ID, el vínculo ya permite reconciliar sin recargar.
            if ( $order->needs_payment() ) {
                $order->update_status(
                    'on-hold',
                    sprintf( __( 'Cargo Openpay pendiente de conciliación: %s', 'ltms' ), $e->getMessage() )
                );
            }
            return [
                'result'   => 'success',
                'redirect' => $this->get_return_url( $order ),
            ];
        }
    }

    /**
     * Procesa un reembolso.
     *
     * @param int    $order_id
     * @param float  $amount
     * @param string $reason
     * @return bool|WP_Error
     */
    public function process_refund( $order_id, $amount = null, $reason = '' ) {
        $order  = wc_get_order( $order_id );
        $txn_id = $order ? $order->get_meta( '_openpay_transaction_id' ) : '';

        if ( ! $txn_id ) {
            return new WP_Error( 'no_txn', __( 'No se encontró la transacción Openpay para reembolsar.', 'ltms' ) );
        }

        $operation_id = '';
        $wc_refunds   = $order && is_callable( [ $order, 'get_refunds' ] ) ? $order->get_refunds() : [];
        if ( ! empty( $wc_refunds ) ) {
            $latest_refund = end( $wc_refunds );
            if ( is_object( $latest_refund ) && is_callable( [ $latest_refund, 'get_id' ] ) ) {
                $operation_id = (string) $latest_refund->get_id();
            }
        }

        try {
            $client = LTMS_Api_Factory::get( 'openpay' );
            $resp   = $client->refund( $txn_id, (float) $amount, $reason, $operation_id );

            // MONEY-E2E-OPENPAY-REFUND-001: success=false o una respuesta sin
            // id no prueba un reembolso; jamás devolver true a WooCommerce.
            if ( ! is_array( $resp ) || ( array_key_exists( 'success', $resp ) && ! $resp['success'] ) || empty( $resp['id'] ) ) {
                $error = is_array( $resp ) && ! empty( $resp['error'] )
                    ? (string) $resp['error']
                    : __( 'Openpay no confirmó el reembolso.', 'ltms' );
                return new WP_Error( 'refund_failed', esc_html( $error ) );
            }

            // E2E-BUYER-REFUND-RECORD (2026-11-20): registrar el id del refund
            // Openpay en meta — el webhook charge.refunded lo consulta para NO
            // crear un refund WC duplicado por dinero que el admin YA registró
            // (el loop admin→webhook duplicaba el refund y podía marcar el
            // pedido refunded con solo una parte realmente devuelta).
            $refund_id = (string) $resp['id'];
            if ( $refund_id !== '' && $order ) {
                $processed   = $order->get_meta( '_ltms_openpay_refund_events' );
                $processed   = is_array( $processed ) ? $processed : [];
                $processed[] = $refund_id;
                $order->update_meta_data( '_ltms_openpay_refund_events', $processed );
                $order->save_meta_data();
            }

            return true;
        } catch ( \Throwable $e ) {
            return new WP_Error( 'refund_failed', esc_html( $e->getMessage() ) ); // EXCMSG-FIX (AUDIT-EXCMSG-API-001, P1)
        }
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// ADDI GATEWAY
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Class LTMS_Api_Gateway_Addi
 *
 * Pasarela BNPL (Buy Now Pay Later) de Addi para Colombia.
 * Redirige al cliente al flujo de Addi y recibe confirmación por webhook.
 */
class LTMS_Api_Gateway_Addi extends WC_Payment_Gateway {

    public function __construct() {
        $this->id                 = 'ltms_addi';
        $this->has_fields         = false;
        $this->method_title       = __( 'Addi — Compra ahora, paga después', 'ltms' );
        $this->method_description = __( 'Permite a tus clientes financiar sus compras con Addi.', 'ltms' );
        $this->supports           = [ 'products' ];

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option( 'title', __( 'Paga en cuotas con Addi', 'ltms' ) );
        $this->description = $this->get_option( 'description', __( 'Financia tu compra sin tarjeta de crédito.', 'ltms' ) );
        $this->enabled     = $this->get_option( 'enabled', 'yes' );

        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
        add_action( 'admin_notices', [ $this, 'maybe_show_credentials_notice' ] );
    }

    /**
     * Aviso de admin si faltan las credenciales de Addi.
     */
    public function maybe_show_credentials_notice(): void {
        if ( 'yes' !== $this->enabled ) {
            return;
        }
        if ( empty( $this->get_option( 'client_id' ) ) || empty( $this->get_option( 'client_secret' ) ) ) {
            $url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $this->id );
            echo '<div class="notice notice-error"><p>';
            printf(
                /* translators: %s URL */
                wp_kses_post( __( '<strong>LTMS — Addi:</strong> Faltan las credenciales (Client ID / Secret). <a href="%s">Configurar ahora →</a>', 'ltms' ) ),
                esc_url( $url )
            );
            echo '</p></div>';
        }
    }

    /**
     * Saves WC gateway settings AND syncs credentials to LTMS config options.
     *
     * AUDIT-FUNNEL-PAY-06 FIX: el form WC guarda en
     * woocommerce_ltms_addi_settings, pero LTMS_Api_Addi lee
     * ltms_addi_client_id/secret y el webhook handler lee ltms_addi_webhook_token
     * — opciones que NADIE escribía desde este form → credenciales configuradas
     * aquí jamás llegaban al cliente API. Mismo patrón de sync del gateway
     * Openpay (process_admin_options). client_secret se cifra; client_id y
     * webhook_token van tal cual (no son secretos de autenticación mutua,
     * coincide con $encrypted_fields del admin LTMS que solo cifra el secret).
     */
    public function process_admin_options(): void {
        parent::process_admin_options();

        update_option( 'ltms_addi_client_id',     $this->get_option( 'client_id', '' ) );
        update_option( 'ltms_addi_client_secret', LTMS_Core_Security::encrypt_if_plain( $this->get_option( 'client_secret', '' ) ) );
        update_option( 'ltms_addi_webhook_token', $this->get_option( 'webhook_token', '' ) );
        if ( class_exists( 'LTMS_Api_Factory' ) ) {
            LTMS_Api_Factory::reset( 'addi' );
        }
    }

    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled'       => [
                'title'   => __( 'Habilitar', 'ltms' ),
                'type'    => 'checkbox',
                'label'   => __( 'Habilitar Addi BNPL', 'ltms' ),
                'default' => 'yes',
            ],
            'title'         => [
                'title'   => __( 'Título', 'ltms' ),
                'type'    => 'text',
                'default' => __( 'Paga en cuotas con Addi', 'ltms' ),
            ],
            'description'   => [
                'title'   => __( 'Descripción', 'ltms' ),
                'type'    => 'textarea',
                'default' => __( 'Financia tu compra sin tarjeta de crédito.', 'ltms' ),
            ],
            'testmode'      => [
                'title'   => __( 'Modo sandbox', 'ltms' ),
                'type'    => 'checkbox',
                'label'   => __( 'Activar sandbox', 'ltms' ),
                'default' => 'yes',
            ],
            'client_id'     => [
                'title'   => __( 'Client ID', 'ltms' ),
                'type'    => 'text',
                'default' => '',
            ],
            'client_secret' => [
                'title'   => __( 'Client Secret', 'ltms' ),
                'type'    => 'password',
                'default' => '',
            ],
            'webhook_token' => [
                'title'       => __( 'Webhook Token', 'ltms' ),
                'type'        => 'text',
                'description' => __( 'Token para verificar los webhooks de Addi.', 'ltms' ),
                'default'     => wp_generate_password( 32, false ),
            ],
        ];
    }

    /**
     * Procesa el pago: crea la sesión de Addi y redirige al cliente.
     *
     * @param int $order_id
     * @return array
     */
    public function process_payment( $order_id ): array {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wc_add_notice( __( 'Pedido no encontrado.', 'ltms' ), 'error' );
            return [ 'result' => 'failure', 'redirect' => '' ];
        }

        try {
            if ( ! class_exists( 'LTMS_Api_Addi' ) ) {
                throw new \RuntimeException( __( 'Módulo Addi no disponible.', 'ltms' ) );
            }

            $client  = LTMS_Api_Factory::get( 'addi' );
            // AUDIT-FUNNEL-PAY-06 FIX (P0): el contrato estaba desalineado en AMBAS
            // direcciones con LTMS_Api_Addi::create_application():
            //  - IDA: el gateway enviaba keys que la API no lee ('orderId',
            //    'totalAmount', 'client.firstName/lastName/cellphone',
            //    'redirectUrl', 'webhookUrl') → payload a Addi con orderId=null,
            //    value=0.0, cliente vacío y callbacks vacíos.
            //  - VUELTA: el gateway leía 'applicationId'/'url' pero la API
            //    retorna 'application_id'/'checkout_url' → redirect caía al
            //    fallback order-received y el cliente NUNCA pasaba por Addi.
            // Ahora se envían/leen las keys reales (mismo contrato que el
            // handler AJAX process_addi_payment, checkout-handler:875-916).
            $items = [];
            foreach ( $order->get_items() as $item ) {
                $product     = $item->get_product();
                $qty         = max( 1, $item->get_quantity() );
                $items[]     = [
                    'sku'      => (string) ( $product ? ( $product->get_sku() ?: $item->get_product_id() ) : $item->get_product_id() ),
                    'name'     => $item->get_name(),
                    'quantity' => $item->get_quantity(),
                    // Precio unitario = total de línea / cantidad (sin usar
                    // get_item_total(), que requiere WC_Order_Item tipado).
                    'price'    => (float) ( (float) $item['total'] / $qty ),
                ];
            }

            $document = '';
            // phpcs:disable WordPress.Security.NonceVerification
            if ( ! empty( $_POST['document_number'] ) ) {
                $document = sanitize_text_field( wp_unslash( $_POST['document_number'] ) );
            } elseif ( ! empty( $_POST['ltms_pse_doc_number'] ) ) {
                $document = sanitize_text_field( wp_unslash( $_POST['ltms_pse_doc_number'] ) );
            }
            // phpcs:enable

            $session = $client->create_application( [
                'order_id'           => (string) $order_id,
                'amount'             => (float) $order->get_total(),
                'currency'           => (string) $order->get_currency(),
                'items'              => $items,
                'client'             => [
                    'first_name' => $order->get_billing_first_name(),
                    'last_name'  => $order->get_billing_last_name(),
                    'email'      => $order->get_billing_email(),
                    'phone'      => $order->get_billing_phone(),
                    'document'   => $document,
                ],
                'callback_approved'  => add_query_arg( [ 'addi_status' => 'approved', 'order_id' => $order_id ], $order->get_checkout_order_received_url() ),
                'callback_rejected'  => add_query_arg( [ 'addi_status' => 'rejected' ], wc_get_checkout_url() ),
                'callback_cancelled' => add_query_arg( [ 'addi_status' => 'cancelled' ], wc_get_checkout_url() ),
            ] );

            if ( empty( $session['checkout_url'] ) ) {
                throw new \RuntimeException( __( 'No se pudo iniciar el flujo Addi. Intenta de nuevo.', 'ltms' ) );
            }

            // Marcar como pendiente en WooCommerce
            $order->update_status( 'pending', __( 'Esperando confirmación de Addi.', 'ltms' ) );
            $order->update_meta_data( '_ltms_addi_application_id', $session['application_id'] ?? '' );
            $order->save();

            return [
                'result'   => 'success',
                'redirect' => $session['checkout_url'],
            ];

        } catch ( \Throwable $e ) {
            wc_add_notice( esc_html( $e->getMessage() ), 'error' ); // EXCMSG-FIX (AUDIT-EXCMSG-API-001, P0)
            return [ 'result' => 'failure', 'redirect' => '' ];
        }
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// PSE GATEWAY (Openpay CO — débito bancario)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Class LTMS_Api_Gateway_PSE
 *
 * Pasarela PSE (Pagos Seguros en Línea) vía Openpay Colombia.
 * Redirige al cliente al banco seleccionado y recibe confirmación por webhook.
 *
 * @extends WC_Payment_Gateway
 * @version 1.0.0
 */
class LTMS_Api_Gateway_PSE extends WC_Payment_Gateway {

    public function __construct() {
        $this->id                 = 'ltms_pse';
        $this->has_fields         = true;
        $this->method_title       = __( 'PSE — Débito bancario', 'ltms' );
        $this->method_description = __( 'Pago directo desde tu cuenta bancaria mediante PSE (Openpay).', 'ltms' );
        $this->supports           = [ 'products' ];

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option( 'title', __( 'PSE — Débito bancario', 'ltms' ) );
        $this->description = $this->get_option( 'description', __( 'Paga directamente desde tu cuenta bancaria en Colombia.', 'ltms' ) );
        $this->enabled     = $this->get_option( 'enabled', 'no' );

        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_checkout_scripts' ] );
    }

    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled' => [
                'title'   => __( 'Habilitar', 'ltms' ),
                'type'    => 'checkbox',
                'label'   => __( 'Habilitar PSE (Openpay)', 'ltms' ),
                'default' => 'no',
            ],
            'title' => [
                'title'   => __( 'Título', 'ltms' ),
                'type'    => 'text',
                'default' => __( 'PSE — Débito bancario', 'ltms' ),
            ],
            'description' => [
                'title'   => __( 'Descripción', 'ltms' ),
                'type'    => 'textarea',
                'default' => __( 'Paga directamente desde tu cuenta bancaria en Colombia.', 'ltms' ),
            ],
            'testmode' => [
                'title'   => __( 'Modo sandbox', 'ltms' ),
                'type'    => 'checkbox',
                'label'   => __( 'Activar sandbox', 'ltms' ),
                'default' => 'yes',
            ],
        ];
    }

    /**
     * Renderiza selector de banco y tipo de persona en el checkout.
     */
    public function payment_fields(): void {
        if ( $this->description ) {
            echo '<p>' . wp_kses_post( $this->description ) . '</p>';
        }

        // Obtener lista de bancos desde Openpay
        $banks = $this->get_pse_banks();
        ?>
        <fieldset id="ltms-pse-fields" style="border:0;padding:0;margin:0;">
            <p class="form-row form-row-wide">
                <label for="ltms_pse_bank"><?php esc_html_e( 'Banco', 'ltms' ); ?> <span class="required">*</span></label>
                <select id="ltms_pse_bank" name="ltms_pse_bank_code" class="input-text" style="width:100%;">
                    <option value=""><?php esc_html_e( '— Selecciona tu banco —', 'ltms' ); ?></option>
                    <?php foreach ( $banks as $bank ) : ?>
                        <option value="<?php echo esc_attr( $bank['bankCode'] ?? $bank['id'] ?? '' ); ?>">
                            <?php echo esc_html( $bank['name'] ?? $bank['bankName'] ?? '' ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p class="form-row form-row-wide">
                <label for="ltms_pse_person_type"><?php esc_html_e( 'Tipo de persona', 'ltms' ); ?> <span class="required">*</span></label>
                <select id="ltms_pse_person_type" name="ltms_pse_person_type" class="input-text" style="width:100%;">
                    <option value=""><?php esc_html_e( '— Selecciona —', 'ltms' ); ?></option>
                    <option value="1"><?php esc_html_e( 'Natural', 'ltms' ); ?></option>
                    <option value="2"><?php esc_html_e( 'Jurídica', 'ltms' ); ?></option>
                </select>
            </p>
            <p class="form-row form-row-wide">
                <label for="ltms_pse_doc_type"><?php esc_html_e( 'Tipo de documento', 'ltms' ); ?> <span class="required">*</span></label>
                <select id="ltms_pse_doc_type" name="ltms_pse_doc_type" class="input-text" style="width:100%;">
                    <option value=""><?php esc_html_e( '— Selecciona —', 'ltms' ); ?></option>
                    <option value="CC"><?php esc_html_e( 'Cédula de ciudadanía', 'ltms' ); ?></option>
                    <option value="CE"><?php esc_html_e( 'Cédula de extranjería', 'ltms' ); ?></option>
                    <option value="NIT"><?php esc_html_e( 'NIT', 'ltms' ); ?></option>
                    <option value="TI"><?php esc_html_e( 'Tarjeta de identidad', 'ltms' ); ?></option>
                    <option value="PP"><?php esc_html_e( 'Pasaporte', 'ltms' ); ?></option>
                </select>
            </p>
            <p class="form-row form-row-wide">
                <label for="ltms_pse_doc_number"><?php esc_html_e( 'Número de documento', 'ltms' ); ?> <span class="required">*</span></label>
                <input
                    id="ltms_pse_doc_number"
                    type="text"
                    name="ltms_pse_doc_number"
                    class="input-text"
                    placeholder="<?php esc_attr_e( 'Ej: 123456789', 'ltms' ); ?>"
                    inputmode="numeric"
                />
            </p>
        </fieldset>
        <?php
    }

    public function validate_fields(): bool {
        // phpcs:disable WordPress.Security.NonceVerification
        $bank        = sanitize_text_field( wp_unslash( $_POST['ltms_pse_bank_code']   ?? '' ) );
        $person_type = sanitize_text_field( wp_unslash( $_POST['ltms_pse_person_type'] ?? '' ) );
        $doc_type    = sanitize_text_field( wp_unslash( $_POST['ltms_pse_doc_type']    ?? '' ) );
        $doc_number  = sanitize_text_field( wp_unslash( $_POST['ltms_pse_doc_number']  ?? '' ) );
        // phpcs:enable

        $errors = [];
        if ( empty( $bank ) )        $errors[] = __( 'Selecciona tu banco.', 'ltms' );
        if ( empty( $person_type ) ) $errors[] = __( 'Selecciona el tipo de persona.', 'ltms' );
        if ( empty( $doc_type ) )    $errors[] = __( 'Selecciona el tipo de documento.', 'ltms' );
        if ( empty( $doc_number ) )  $errors[] = __( 'Ingresa tu número de documento.', 'ltms' );

        foreach ( $errors as $err ) {
            wc_add_notice( $err, 'error' );
        }

        return empty( $errors );
    }

    /**
     * Procesa el pago PSE: crea la transacción en Openpay y redirige al banco.
     */
    public function process_payment( $order_id ): array {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wc_add_notice( __( 'Pedido no encontrado.', 'ltms' ), 'error' );
            return [ 'result' => 'failure', 'redirect' => '' ];
        }

        try {
            if ( ! class_exists( 'LTMS_Api_Openpay' ) ) {
                throw new \RuntimeException( __( 'Módulo Openpay no disponible.', 'ltms' ) );
            }

            // Sync credenciales
            $openpay_gw = new LTMS_Api_Gateway_Openpay();
            $country    = LTMS_Core_Config::get_country();
            // AUDIT-FUNNEL-PAY-03 FIX: cifrar private key al persistir (helper
            // centralizado de LTMS_Core_Security).
            update_option( "ltms_openpay_{$country}_merchant_id", $openpay_gw->get_option( 'merchant_id', '' ) );
            update_option( "ltms_openpay_{$country}_private_key",  LTMS_Core_Security::encrypt_if_plain( $openpay_gw->get_option( 'private_key', '' ) ) );
            LTMS_Api_Factory::reset( 'openpay' );

            $client = LTMS_Api_Factory::get( 'openpay' );

            // phpcs:disable WordPress.Security.NonceVerification
            $bank_code   = sanitize_text_field( wp_unslash( $_POST['ltms_pse_bank_code']   ?? '' ) );
            $person_type = sanitize_text_field( wp_unslash( $_POST['ltms_pse_person_type'] ?? '' ) );
            $doc_type    = sanitize_text_field( wp_unslash( $_POST['ltms_pse_doc_type']    ?? '' ) );
            $doc_number  = sanitize_text_field( wp_unslash( $_POST['ltms_pse_doc_number']  ?? '' ) );
            // phpcs:enable

            $result = $client->create_pse_charge(
                (float) $order->get_total(),
                sprintf( __( 'Pedido #%s', 'ltms' ), $order->get_order_number() ),
                [
                    'name'  => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                    'email' => $order->get_billing_email(),
                    'city'  => $order->get_billing_city() ?: 'Bogotá',
                ],
                $bank_code,
                $this->get_return_url( $order ),
                (string) $order_id
            );

            $order->update_status( 'pending', __( 'Esperando confirmación PSE.', 'ltms' ) );
            $order->update_meta_data( '_ltms_openpay_pse_transaction_id', $result['id'] ?? '' );
            $order->update_meta_data( '_ltms_openpay_pse_redirect_url',   $result['payment_method']['url'] ?? '' );
            $order->save();

            WC()->cart->empty_cart();

            // Redirigir al portal PSE del banco
            $redirect = $result['payment_method']['url'] ?? $this->get_return_url( $order );

            return [
                'result'   => 'success',
                'redirect' => $redirect,
            ];

        } catch ( \Throwable $e ) {
            wc_add_notice( esc_html( $e->getMessage() ), 'error' ); // EXCMSG-FIX (AUDIT-EXCMSG-API-001, P0)
            return [ 'result' => 'failure', 'redirect' => '' ];
        }
    }

    /**
     * Encola el JS de Openpay en el checkout.
     */
    public function enqueue_checkout_scripts(): void {
        if ( ! is_checkout() || $this->enabled !== 'yes' ) {
            return;
        }

        if ( ! wp_script_is( 'openpay-js', 'enqueued' ) ) {
            wp_enqueue_script( 'openpay-js',   'https://resources.openpay.co/openpay.v1.min.js',      [], '1.0', true );
            wp_enqueue_script( 'openpay-data', 'https://resources.openpay.co/openpay-data.v1.min.js', [ 'openpay-js' ], '1.0', true );
        }
    }

    /**
     * Obtiene la lista de bancos PSE disponibles desde Openpay.
     *
     * CICLO33-P1-SSL-OPENPAY-PSE FIX (preservado por AUDIT-FUNNEL-PAY-12):
     * la invariante INTEGRATIONS-AUDIT P1 sslverify se mantiene — la llamada
     * wp_remote_get directa (con patron canonico
     * `! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY )`)
     * fue reemplazada por una delegación a LTMS_Api_Openpay::get_pse_banks(),
     * cuyo perform_request() implementa el MISMO patron canonico sslverify
     * (establecido C18 en class-ltms-abstract-api-client.php) más Basic Auth.
     *
     * AUDIT-FUNNEL-PAY-12 FIX (P1): antes hacía wp_remote_get directo a
     * https://api.openpay.co/v1/{merchant}/pseBanks — URL de PRODUCCIÓN
     * hardcodeada (sin rama sandbox) y endpoint distinto al que usa el cliente
     * API (/pse/banks). Con credenciales sandbox contra el host de producción,
     * Openpay respondía 401 → select de bancos vacío → PSE no operable en
     * sandbox (prueba E2E imposible). Ahora delega en el cliente API, que
     * resuelve la URL correcta según entorno (sandbox/producción), añade
     * Basic Auth y cachea 6h.
     *
     * @return array<int, array<string, string>>
     */
    private function get_pse_banks(): array {
        try {
            if ( ! class_exists( 'LTMS_Api_Openpay' ) || ! class_exists( 'LTMS_Api_Factory' ) ) {
                return [];
            }
            $client = LTMS_Api_Factory::get( 'openpay' );
            $banks  = $client->get_pse_banks();
            return is_array( $banks ) ? $banks : [];
        } catch ( \Throwable $e ) {
            // Silencioso — retornar lista vacía (credenciales sin configurar).
            return [];
        }
    }
}

