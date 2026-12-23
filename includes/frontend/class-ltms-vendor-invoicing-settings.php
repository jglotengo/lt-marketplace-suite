<?php
/**
 * LTMS Vendor Invoicing Settings
 *
 * v2.9.222: Permite a cada vendedor configurar sus propias credenciales
 * de Alegra o Siigo para emitir facturas electrónicas directamente desde
 * su panel del marketplace.
 *
 * Las credenciales se guardan CIFRADAS en user_meta (ltms_vendor_alegra_email,
 * ltms_vendor_alegra_token, ltms_vendor_siigo_username, ltms_vendor_siigo_key)
 * usando LTMS_Core_Security::encrypt().
 *
 * @package    LTMS
 * @subpackage LTMS/includes/frontend
 * @version    2.9.222
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Vendor_Invoicing_Settings {

    public static function init(): void {
        // AJAX endpoints (vendor dashboard).
        add_action( 'wp_ajax_ltms_vendor_save_invoicing_creds', [ __CLASS__, 'ajax_save_credentials' ] );
        add_action( 'wp_ajax_ltms_vendor_test_invoicing_connection', [ __CLASS__, 'ajax_test_connection' ] );
        add_action( 'wp_ajax_ltms_vendor_generate_invoice', [ __CLASS__, 'ajax_generate_invoice' ] );
    }

    /**
     * Obtiene el proveedor de facturación configurado por el vendor.
     *
     * @param int $vendor_id ID del usuario vendedor.
     * @return string 'alegra' | 'siigo' | ''
     */
    public static function get_provider( int $vendor_id ): string {
        return (string) get_user_meta( $vendor_id, 'ltms_vendor_invoice_provider', true );
    }

    /**
     * VENDOR-INV-E2E-009 (P1) FIX: descifrado seguro; meta corrupta o vacía
     * devuelve cadena vacía sin lanzar excepciones al panel.
     */
    private static function safe_decrypt( string $value ): string {
        if ( $value === '' ) {
            return '';
        }
        if ( ! class_exists( 'LTMS_Core_Security' ) ) {
            return $value;
        }
        try {
            return (string) LTMS_Core_Security::decrypt( $value );
        } catch ( \Throwable $e ) {
            return '';
        }
    }

    private static function safe_encrypt( string $value ): string {
        if ( ! class_exists( 'LTMS_Core_Security' ) ) {
            return $value;
        }
        try {
            return (string) LTMS_Core_Security::encrypt( $value );
        } catch ( \Throwable $e ) {
            throw new \RuntimeException( __( 'No se pudieron cifrar las credenciales.', 'ltms' ), 0, $e );
        }
    }

    /**
     * VENDOR-INV-E2E-008 (P1) FIX: username Siigo descifrado para la vista.
     */
    public static function get_siigo_username( int $vendor_id ): string {
        return self::safe_decrypt( (string) get_user_meta( $vendor_id, 'ltms_vendor_siigo_username', true ) );
    }

    /**
     * Obtiene las credenciales descifradas del vendor.
     *
     * @param int $vendor_id ID del usuario vendedor.
     * @return array{email:string,token:string}|array{username:string,key:string}|array{}
     */
    public static function get_credentials( int $vendor_id ): array {
        $provider = self::get_provider( $vendor_id );
        if ( $provider === 'alegra' ) {
            $email = (string) get_user_meta( $vendor_id, 'ltms_vendor_alegra_email', true );
            $enc   = (string) get_user_meta( $vendor_id, 'ltms_vendor_alegra_token', true );
            if ( empty( $email ) || empty( $enc ) ) {
                return [];
            }
            $token = self::safe_decrypt( $enc );
            if ( $token === '' ) {
                return [];
            }
            return [ 'email' => $email, 'token' => $token ];
        }
        if ( $provider === 'siigo' ) {
            $u = self::safe_decrypt( (string) get_user_meta( $vendor_id, 'ltms_vendor_siigo_username', true ) );
            $k = self::safe_decrypt( (string) get_user_meta( $vendor_id, 'ltms_vendor_siigo_key', true ) );
            if ( $u === '' || $k === '' ) {
                return [];
            }
            return [ 'username' => $u, 'key' => $k ];
        }
        return [];
    }

    /**
     * ¿El vendor tiene credenciales configuradas?
     */
    public static function is_configured( int $vendor_id ): bool {
        return ! empty( self::get_credentials( $vendor_id ) );
    }

    /**
     * VENDOR-INV-E2E-001 (P0) FIX: los roles ltms_vendor / ltms_vendor_premium
     * NO tienen edit_products. Los endpoints de facturación se gobiernan por
     * LTMS_Utils::is_ltms_vendor(), igual que el resto del SPA del vendor.
     */
    private static function can_manage_invoicing( int $vendor_id ): bool {
        if ( class_exists( 'LTMS_Utils' ) && is_callable( [ 'LTMS_Utils', 'is_ltms_vendor' ] ) ) {
            return LTMS_Utils::is_ltms_vendor( $vendor_id );
        }
        return user_can( $vendor_id, 'ltms_manage_own_settings' );
    }

    private static function delete_credential_meta( int $vendor_id, array $keys ): void {
        foreach ( $keys as $key ) {
            if ( function_exists( 'delete_user_meta' ) ) {
                delete_user_meta( $vendor_id, $key );
            } else {
                update_user_meta( $vendor_id, $key, '' );
            }
        }
    }

    private static function clear_siigo_token_cache( string $username ): void {
        if ( $username !== '' ) {
            delete_transient( 'ltms_vendor_siigo_token_' . md5( $username ) );
            // BACKLOG-SIIGO-MX FIX: el token MX usa una clave separada del CO.
            delete_transient( 'ltms_vendor_siigo_mx_token_' . md5( $username ) );
        }
    }

    /**
     * BACKLOG-SIIGO-MX FIX: país del vendor para elegir el auth de Siigo (CO/MX).
     */
    private static function get_vendor_country( int $vendor_id ): string {
        $country = strtoupper( trim( (string) get_user_meta( $vendor_id, 'ltms_country', true ) ) );
        if ( ! in_array( $country, [ 'CO', 'MX' ], true ) ) {
            $country = class_exists( 'LTMS_Core_Config' )
                ? strtoupper( trim( (string) LTMS_Core_Config::get_country() ) )
                : 'CO';
        }
        return in_array( $country, [ 'CO', 'MX' ], true ) ? $country : 'CO';
    }

    /**
     * AJAX: guarda las credenciales del vendor (cifradas).
     */
    public static function ajax_save_credentials(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Debes iniciar sesión.', 'ltms' ) ], 401 );
        }

        $vendor_id = get_current_user_id();
        if ( ! self::can_manage_invoicing( $vendor_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Sin permisos.', 'ltms' ) ], 403 );
        }

        $provider = sanitize_text_field( $_POST['provider'] ?? '' );
        if ( ! in_array( $provider, [ 'alegra', 'siigo', '' ], true ) ) {
            wp_send_json_error( [ 'message' => __( 'Proveedor inválido.', 'ltms' ) ], 400 );
        }

        $old_provider = self::get_provider( $vendor_id );
        $old_creds    = self::get_credentials( $vendor_id );

        // VENDOR-INV-E2E-010 (P2) FIX: validar y cifrar TODO antes de persistir
        // el proveedor o cualquier credencial.
        $updates = [];
        if ( $provider === 'alegra' ) {
            $email = sanitize_email( $_POST['alegra_email'] ?? '' );
            $token = sanitize_text_field( $_POST['alegra_token'] ?? '' );
            if ( empty( $email ) || empty( $token ) ) {
                wp_send_json_error( [ 'message' => __( 'Email y token son obligatorios.', 'ltms' ) ], 400 );
            }
            try {
                $updates['ltms_vendor_alegra_email'] = $email;
                $updates['ltms_vendor_alegra_token'] = self::safe_encrypt( $token );
            } catch ( \Throwable $e ) {
                wp_send_json_error( [ 'message' => $e->getMessage() ], 500 );
            }
        } elseif ( $provider === 'siigo' ) {
            $username = sanitize_text_field( $_POST['siigo_username'] ?? '' );
            $key      = sanitize_text_field( $_POST['siigo_key'] ?? '' );
            if ( empty( $username ) || empty( $key ) ) {
                wp_send_json_error( [ 'message' => __( 'Username y access key son obligatorios.', 'ltms' ) ], 400 );
            }
            try {
                $updates['ltms_vendor_siigo_username'] = self::safe_encrypt( $username );
                $updates['ltms_vendor_siigo_key']      = self::safe_encrypt( $key );
            } catch ( \Throwable $e ) {
                wp_send_json_error( [ 'message' => $e->getMessage() ], 500 );
            }
        }

        foreach ( $updates as $meta_key => $meta_value ) {
            update_user_meta( $vendor_id, $meta_key, $meta_value );
        }
        update_user_meta( $vendor_id, 'ltms_vendor_invoice_provider', $provider );

        // Limpiar credenciales del proveedor abandonado y JWT cacheado.
        if ( $old_provider === 'siigo' && $provider !== 'siigo' ) {
            self::delete_credential_meta( $vendor_id, [ 'ltms_vendor_siigo_username', 'ltms_vendor_siigo_key' ] );
        }
        if ( $old_provider === 'alegra' && $provider !== 'alegra' ) {
            self::delete_credential_meta( $vendor_id, [ 'ltms_vendor_alegra_email', 'ltms_vendor_alegra_token' ] );
        }
        if ( $provider === '' ) {
            self::delete_credential_meta( $vendor_id, [
                'ltms_vendor_alegra_email',
                'ltms_vendor_alegra_token',
                'ltms_vendor_siigo_username',
                'ltms_vendor_siigo_key',
            ] );
        }
        if ( ! empty( $old_creds['username'] ) ) {
            self::clear_siigo_token_cache( (string) $old_creds['username'] );
        }
        if ( $provider === 'siigo' ) {
            self::clear_siigo_token_cache( $username );
        }

        wp_send_json_success( [
            'message' => __( 'Credenciales guardadas correctamente.', 'ltms' ),
        ] );
    }

    /**
     * AJAX: prueba la conexión con las credenciales configuradas.
     */
    public static function ajax_test_connection(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Debes iniciar sesión.', 'ltms' ) ], 401 );
        }

        $vendor_id = get_current_user_id();
        if ( ! self::can_manage_invoicing( $vendor_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Sin permisos.', 'ltms' ) ], 403 );
        }
        $provider  = self::get_provider( $vendor_id );
        $creds     = self::get_credentials( $vendor_id );

        if ( empty( $provider ) || empty( $creds ) ) {
            wp_send_json_error( [ 'message' => __( 'Configura credenciales primero.', 'ltms' ) ], 400 );
        }

        if ( $provider === 'alegra' ) {
            $result = self::test_alegra( $creds['email'], $creds['token'] );
        } else {
            // BACKLOG-SIIGO-MX FIX: probar el auth del país real del vendor.
            $result = self::test_siigo( $creds['username'], $creds['key'], self::get_vendor_country( $vendor_id ) );
        }

        if ( $result['success'] ) {
            wp_send_json_success( [
                'message' => sprintf(
                    /* translators: %s: nombre de la empresa desde la API */
                    __( '✅ Conectado a %s', 'ltms' ),
                    $result['company'] ?? $provider
                ),
            ] );
        } else {
            wp_send_json_error( [
                'message' => sprintf(
                    /* translators: %s: mensaje de error de la API */
                    __( '❌ Error: %s', 'ltms' ),
                    $result['error']
                ),
            ], 400 );
        }
    }

    /**
     * AJAX: genera factura para un pedido usando las credenciales del vendor.
     */
    public static function ajax_generate_invoice(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Debes iniciar sesión.', 'ltms' ) ], 401 );
        }

        $vendor_id = get_current_user_id();
        if ( ! self::can_manage_invoicing( $vendor_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Sin permisos.', 'ltms' ) ], 403 );
        }
        $order_id  = (int) ( $_POST['order_id'] ?? 0 );
        if ( ! $order_id ) {
            wp_send_json_error( [ 'message' => __( 'Pedido inválido.', 'ltms' ) ], 400 );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( [ 'message' => __( 'Pedido no encontrado.', 'ltms' ) ], 404 );
        }

        // Verificar que el vendor tiene items en este pedido.
        $has_items = false;
        foreach ( $order->get_items() as $item ) {
            $pid = (int) $item->get_product_id();
            $vid = (int) get_post_meta( $pid, '_ltms_vendor_id', true );
            if ( ! $vid ) {
                $vid = (int) get_post_field( 'post_author', $pid );
            }
            if ( $vid === $vendor_id ) {
                $has_items = true;
                break;
            }
        }
        if ( ! $has_items ) {
            wp_send_json_error( [ 'message' => __( 'No tienes productos en este pedido.', 'ltms' ) ], 403 );
        }

        // Verificar que no se haya generado ya factura.
        $existing = $order->get_meta( '_ltms_vendor_invoice_' . $vendor_id );
        if ( ! empty( $existing ) ) {
            wp_send_json_error( [
                'message' => __( 'Ya generaste una factura para este pedido.', 'ltms' ),
                'invoice' => $existing,
            ], 409 );
        }

        $provider = self::get_provider( $vendor_id );
        $creds    = self::get_credentials( $vendor_id );
        if ( empty( $provider ) || empty( $creds ) ) {
            wp_send_json_error( [
                'message' => __( 'Configura tus credenciales de facturación primero.', 'ltms' ),
            ], 400 );
        }

        if ( ! class_exists( 'LTMS_Vendor_Invoicing_Generator' ) ) {
            wp_send_json_error( [ 'message' => __( 'Generador de facturas no disponible.', 'ltms' ) ], 500 );
        }

        // Generar factura.
        try {
            if ( $provider === 'alegra' ) {
                $result = LTMS_Vendor_Invoicing_Generator::generate_alegra_invoice( $vendor_id, $order, $creds );
            } else {
                $result = LTMS_Vendor_Invoicing_Generator::generate_siigo_invoice( $vendor_id, $order, $creds );
            }
        } catch ( \Throwable $e ) {
            wp_send_json_error( [
                'message' => sprintf( __( 'Error al generar factura: %s', 'ltms' ), $e->getMessage() ),
            ], 500 );
        }

        if ( $result['success'] ) {
            // Guardar referencia en order meta.
            $order->update_meta_data( '_ltms_vendor_invoice_' . $vendor_id, [
                'provider'       => $provider,
                'invoice_id'     => $result['invoice_id'],
                'invoice_number' => $result['invoice_number'],
                'generated_at'   => gmdate( 'Y-m-d H:i:s' ),
            ] );
            $order->add_order_note( sprintf(
                /* translators: 1: proveedor, 2: número de factura */
                __( '📄 Factura %1$s generada por el vendedor: %2$s', 'ltms' ),
                strtoupper( $provider ),
                $result['invoice_number']
            ) );
            $order->save();

            wp_send_json_success( [
                'message'        => __( 'Factura generada correctamente.', 'ltms' ),
                'invoice_id'     => $result['invoice_id'],
                'invoice_number' => $result['invoice_number'],
                'provider'       => $provider,
            ] );
        } else {
            wp_send_json_error( [
                'message' => sprintf( __( 'Error al generar factura: %s', 'ltms' ), $result['error'] ),
            ], 500 );
        }
    }

    private static function decode_response_body( $response ): array {
        $raw = wp_remote_retrieve_body( $response );
        if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
            return [];
        }
        $decoded = json_decode( $raw, true );
        return is_array( $decoded ) ? $decoded : [];
    }

    /**
     * Prueba conexión con Alegra (GET /api/v1/company).
     */
    private static function test_alegra( string $email, string $token ): array {
        // CICLO33-P1-SSL-ALEGRA-TEST FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). Test de conexion envia Basic Auth;
        // un MITM podia interceptar creds. Patron canonico con override.
        $response = wp_remote_get( 'https://api.alegra.com/api/v1/company', [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode( $email . ':' . $token ),
                'Accept'        => 'application/json',
            ],
            'timeout'   => 20,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'success' => false, 'error' => $response->get_error_message() ];
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = self::decode_response_body( $response );
        if ( $code !== 200 ) {
            $msg = $body['message'] ?? $body['error'] ?? __( 'HTTP ', 'ltms' ) . $code;
            return [ 'success' => false, 'error' => is_scalar( $msg ) ? (string) $msg : __( 'HTTP ', 'ltms' ) . $code ];
        }
        return [
            'success' => true,
            'company' => $body['name'] ?? $body['company']['name'] ?? 'Alegra',
        ];
    }

    /**
     * Prueba conexión con Siigo (CO: /auth/token-b2b/v1, MX: /auth).
     */
    private static function test_siigo( string $username, string $key, string $country = 'CO' ): array {
        $is_mx = 'MX' === $country;
        if ( $is_mx ) {
            $application_id = trim( (string) LTMS_Core_Config::get( 'ltms_siigo_mx_application_id', 'ltms' ) );
            if ( '' === $application_id ) {
                $application_id = 'ltms';
            }
            if ( ! preg_match( '/^[A-Za-z0-9]{3,100}$/', $application_id ) ) {
                return [ 'success' => false, 'error' => __( 'Siigo MX: Application ID inválido (ltms_siigo_mx_application_id).', 'ltms' ) ];
            }
            $url     = 'https://api.siigo.mx/auth';
            $headers = [
                'Content-Type'            => 'application/json',
                'Accept'                  => 'application/json',
                'SiigoAPI-Application-Id' => $application_id,
            ];
        } else {
            $url     = 'https://api.siigo.com/auth/token-b2b/v1';
            $headers = [
                'Content-Type' => 'application/json',
                'Partner-Id'   => 'ltms',
            ];
        }
        // CICLO33-P1-SSL-SIIGO-TEST FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). Test de conexion envia access_key;
        // un MITM podia interceptar la key. Patron canonico con override.
        $response = wp_remote_post( $url, [
            'headers' => $headers,
            'body' => wp_json_encode( [
                'username'   => $username,
                'access_key' => $key,
            ] ),
            'timeout'   => 20,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'success' => false, 'error' => $response->get_error_message() ];
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = self::decode_response_body( $response );
        $accepted_codes = $is_mx ? [ 200, 201 ] : [ 200 ];
        if ( ! in_array( $code, $accepted_codes, true ) || empty( $body['access_token'] ) ) {
            $msg = '';
            if ( $is_mx && isset( $body['Errors'] ) && is_array( $body['Errors'] ) && isset( $body['Errors'][0] ) && is_array( $body['Errors'][0] ) ) {
                $first = $body['Errors'][0];
                $err_code = (string) ( $first['Code'] ?? '' );
                $err_msg  = (string) ( $first['Message'] ?? $first['Detail'] ?? '' );
                $msg      = '' !== $err_msg ? ( '' !== $err_code ? $err_code . ': ' . $err_msg : $err_msg ) : $err_code;
            }
            if ( '' === $msg ) {
                $msg = $body['message'] ?? $body['Message'] ?? $body['error'] ?? __( 'HTTP ', 'ltms' ) . $code;
            }
            return [ 'success' => false, 'error' => is_scalar( $msg ) ? (string) $msg : __( 'HTTP ', 'ltms' ) . $code ];
        }
        return [ 'success' => true, 'company' => 'Siigo' ];
    }
}
