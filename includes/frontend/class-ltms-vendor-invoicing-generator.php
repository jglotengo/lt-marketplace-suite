<?php
/**
 * LTMS Vendor Invoicing Generator
 *
 * v2.9.222: Genera facturas electrónicas en Alegra o Siigo usando las
 * credenciales del vendedor (no las del marketplace).
 *
 * Solo factura los items del pedido que pertenecen al vendor_id dado.
 * Si el comprador NO marcó "Necesito factura", genera una factura
 * genérica (Consumidor Final / Venta al público en general).
 *
 * @package    LTMS
 * @subpackage LTMS/includes/frontend
 * @version    2.9.222
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Vendor_Invoicing_Generator {

    private const ALEGRA_TAX_MAP_CO = [
        19 => 4,
        5  => 2,
        0  => 1,
    ];

    private const ALEGRA_TAX_MAP_MX = [
        16 => 5,
        8  => 6,
        0  => 4,
    ];

    /**
     * VENDOR-INV-E2E-004 (P1) FIX (AUDIT-VENDOR-INVOICING-E2E-2026-12-22):
     * mapa de tasas alineado con LTMS_Alegra_Sync::TAX_MAP_CO / TAX_MAP_MX.
     */
    public static function is_vendor_item( int $vendor_id, $item ): bool {
        $pid = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
        if ( ! $pid ) {
            return false;
        }
        $vid = (int) get_post_meta( $pid, '_ltms_vendor_id', true );
        if ( ! $vid ) {
            $vid = (int) get_post_field( 'post_author', $pid );
        }
        return $vid === $vendor_id;
    }

    /**
     * Genera factura en Alegra usando credenciales del vendor.
     *
     * @param int       $vendor_id ID del vendedor.
     * @param \WC_Order $order     Pedido WooCommerce.
     * @param array     $creds     Credenciales {email, token}.
     * @return array{success:bool, invoice_id?:int, invoice_number?:string, error?:string}
     */
    public static function generate_alegra_invoice( int $vendor_id, \WC_Order $order, array $creds ): array {
        // 1. Construir payload del cliente (receptor de la factura).
        $buyer = self::build_buyer_payload( $order );

        // 2. Construir items (solo los del vendor).
        try {
            $items = self::build_vendor_items( $vendor_id, $order );
        } catch ( \Throwable $e ) {
            return [ 'success' => false, 'error' => $e->getMessage() ];
        }
        if ( empty( $items ) ) {
            return [ 'success' => false, 'error' => __( 'No se encontraron items del vendedor en el pedido.', 'ltms' ) ];
        }

        // 3. Crear o recuperar contacto en Alegra.
        $contact_id = self::alegra_get_or_create_contact( $vendor_id, $creds, $buyer );
        if ( ! $contact_id ) {
            return [ 'success' => false, 'error' => __( 'No se pudo crear el contacto en Alegra.', 'ltms' ) ];
        }

        // 4. Construir payload de factura.
        // VENDOR-INV-E2E-003 (P1) FIX: client debe ser ['id' => contact_id];
        // se eliminan id=>1 y description no canónicos.
        $payload = [
            'client'        => [ 'id' => (int) $contact_id ],
            'items'         => $items,
            'date'          => gmdate( 'Y-m-d' ),
            'dueDate'       => gmdate( 'Y-m-d', strtotime( '+30 days' ) ),
            'observations'  => sprintf(
                'Pedido Lo Tengo #%s — Vendor #%d',
                $order->get_order_number(),
                $vendor_id
            ),
            'anotation'     => 'WC-' . $order->get_order_number() . '-V' . $vendor_id,
        ];

        $headers = self::alegra_headers( $creds );
        $headers['Idempotency-Key'] = self::invoice_idempotency_key( $vendor_id, $order );

        // 5. Llamar a POST /api/v1/invoices.
        // CICLO33-P1-SSL-ALEGRA-INVOICE FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). La peticion envia Basic Auth con
        // creds del vendor + JSON con items de factura; un MITM podia interceptar creds o inyectar
        // response falseada con invoice_id invalido. Patron canonico con override.
        // VENDOR-INV-E2E-012 (P2) FIX: Idempotency-Key determinista.
        $response = wp_remote_post( 'https://api.alegra.com/api/v1/invoices', [
            'headers'   => $headers,
            'body'      => wp_json_encode( $payload ),
            'timeout'   => 30,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'success' => false, 'error' => $response->get_error_message() ];
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = self::decode_response_body( $response );

        if ( ! in_array( (int) $code, [ 200, 201 ], true ) || empty( $body['id'] ) ) {
            return [
                'success' => false,
                'error'   => self::extract_api_error( $body, (int) $code, 'errors', [ 'message', 'error' ], 'message' ),
            ];
        }

        return [
            'success'        => true,
            'invoice_id'     => (int) $body['id'],
            'invoice_number' => $body['numberTemplate']['fullNumber'] ?? (string) $body['id'],
        ];
    }

    /**
     * Genera factura en Siigo usando credenciales del vendor.
     *
     * @param int       $vendor_id ID del vendedor.
     * @param \WC_Order $order     Pedido WooCommerce.
     * @param array     $creds     Credenciales {username, key}.
     * @return array{success:bool, invoice_id?:string, invoice_number?:string, error?:string}
     */
    public static function generate_siigo_invoice( int $vendor_id, \WC_Order $order, array $creds ): array {
        // BACKLOG-SIIGO-MX FIX: el país del vendor decide el Siigo (host/API MX vs CO).
        if ( 'MX' === self::vendor_country( $vendor_id ) ) {
            return self::generate_siigo_mx_invoice( $vendor_id, $order, $creds );
        }

        // 1. Autenticar y obtener JWT.
        $token = self::siigo_authenticate( $creds['username'], $creds['key'] );
        if ( empty( $token ) ) {
            return [ 'success' => false, 'error' => __( 'No se pudo autenticar con Siigo.', 'ltms' ) ];
        }

        // 2. Construir payload del cliente.
        $buyer = self::build_buyer_payload( $order );

        // 3. Crear o recuperar customer en Siigo.
        $customer_id = self::siigo_get_or_create_customer( $vendor_id, $token, $buyer );
        if ( empty( $customer_id ) ) {
            return [ 'success' => false, 'error' => __( 'No se pudo crear el cliente en Siigo.', 'ltms' ) ];
        }

        // 4. Construir items (solo los del vendor).
        try {
            $items = self::build_vendor_items_siigo( $vendor_id, $order );
        } catch ( \Throwable $e ) {
            return [ 'success' => false, 'error' => $e->getMessage() ];
        }
        if ( empty( $items ) ) {
            return [ 'success' => false, 'error' => __( 'No se encontraron items del vendedor en el pedido.', 'ltms' ) ];
        }

        // 5. Construir payload de factura.
        // VENDOR-INV-E2E-005 (P1) FIX: el pago cubre solo los items del vendor
        // más los impuestos declarados en esos items, no el total multi-vendor.
        $vendor_total = self::calculate_siigo_vendor_total( $vendor_id, $order );
        $payload = [
            'customer'   => [ 'id' => $customer_id ],
            'document'   => [ 'id' => (int) LTMS_Core_Config::get( 'ltms_siigo_invoice_document_id', 1 ) ],
            'date'       => gmdate( 'Y-m-d' ),
            'items'      => $items,
            'payments'   => [
                [
                    'id'       => (int) LTMS_Core_Config::get( 'ltms_siigo_payment_method_id', 1 ),
                    'value'    => $vendor_total,
                    'due_date' => gmdate( 'Y-m-d' ),
                ],
            ],
            'stamp'      => [ 'send' => true ],
            'send_email' => $buyer['email'] !== '',
            'observations' => sprintf(
                'Pedido Lo Tengo #%s — Vendor #%d',
                $order->get_order_number(),
                $vendor_id
            ),
        ];

        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
            'Partner-Id'    => 'ltms',
            'Idempotency-Key' => self::invoice_idempotency_key( $vendor_id, $order ),
        ];

        // 6. Llamar a POST /v1/invoices.
        // CICLO33-P1-SSL-SIIGO-INVOICE FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). Patron canonico con override.
        // VENDOR-INV-E2E-012 (P2) FIX: Idempotency-Key determinista.
        $response = wp_remote_post( 'https://api.siigo.com/v1/invoices', [
            'headers'   => $headers,
            'body'      => wp_json_encode( $payload ),
            'timeout'   => 60,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'success' => false, 'error' => $response->get_error_message() ];
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = self::decode_response_body( $response );

        if ( ! in_array( (int) $code, [ 200, 201 ], true ) || empty( $body['id'] ) ) {
            return [
                'success' => false,
                'error'   => self::extract_api_error( $body, (int) $code, 'errors', [ 'message', 'error' ], 'detail' ),
            ];
        }

        return [
            'success'        => true,
            'invoice_id'     => (string) $body['id'],
            'invoice_number' => $body['number'] ?? $body['id'],
        ];
    }

    /**
     * BACKLOG-SIIGO-MX FIX: emisión de factura con Siigo México.
     *
     * Sigue la documentación oficial MX: auth en api.siigo.mx/auth, header
     * SiigoAPI-Application-Id, cliente con person_type Moral/Physical y RFC,
     * factura con use CFDI + payment{method,conditions} y sin items.taxes
     * (los impuestos los aplica Siigo desde la configuración del producto).
     *
     * @param int       $vendor_id ID del vendedor.
     * @param \WC_Order $order     Pedido WooCommerce.
     * @param array     $creds     Credenciales {username, key}.
     * @return array{success:bool, invoice_id?:string, invoice_number?:string, error?:string}
     */
    private static function generate_siigo_mx_invoice( int $vendor_id, \WC_Order $order, array $creds ): array {
        $buyer = self::build_buyer_payload( $order, 'MX' );
        try {
            $items = self::build_vendor_items_siigo( $vendor_id, $order, 'MX' );
            if ( empty( $items ) ) {
                return [ 'success' => false, 'error' => __( 'No se encontraron items del vendedor en el pedido.', 'ltms' ) ];
            }
            $settings = self::siigo_mx_settings( $buyer );
        } catch ( \Throwable $e ) {
            return [ 'success' => false, 'error' => $e->getMessage() ];
        }

        $token = self::siigo_authenticate(
            (string) ( $creds['username'] ?? '' ),
            (string) ( $creds['key'] ?? '' ),
            'MX'
        );
        if ( empty( $token ) ) {
            return [ 'success' => false, 'error' => __( 'No se pudo autenticar con Siigo MX.', 'ltms' ) ];
        }

        $customer = self::siigo_mx_ensure_customer( $vendor_id, $token, $buyer, $settings );
        if ( ! $customer['ok'] ) {
            return [
                'success' => false,
                'error'   => $customer['error'] !== ''
                    ? $customer['error']
                    : __( 'No se pudo crear el cliente en Siigo MX.', 'ltms' ),
            ];
        }

        $vendor_total = self::calculate_siigo_mx_vendor_total( $vendor_id, $order );
        $payload      = self::build_siigo_mx_invoice_payload( $vendor_id, $order, $buyer, $items, $settings, $vendor_total );
        $headers      = self::siigo_mx_headers( $token, (string) $settings['application_id'] );
        $headers['Idempotency-Key'] = self::invoice_idempotency_key( $vendor_id, $order );

        // BACKLOG-SIIGO-MX FIX: sslverify explícito. Invariante INTEGRATIONS-AUDIT P1
        // (C18/C32/C33 regla #3): la petición lleva datos fiscales del comprador y del
        // vendor; un MITM podía leerlos o inyectar una respuesta de factura falsa.
        $response = wp_remote_post( 'https://api.siigo.mx/v1/invoices', [
            'headers'   => $headers,
            'body'      => wp_json_encode( $payload ),
            'timeout'   => 60,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );

        if ( is_wp_error( $response ) ) {
            return [ 'success' => false, 'error' => $response->get_error_message() ];
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = self::decode_response_body( $response );

        if ( ! in_array( $code, [ 200, 201 ], true ) || empty( $body['id'] ) ) {
            return [ 'success' => false, 'error' => self::extract_siigo_mx_error( $body, $code ) ];
        }

        return [
            'success'        => true,
            'invoice_id'     => (string) $body['id'],
            'invoice_number' => (string) ( $body['number'] ?? $body['id'] ),
        ];
    }

    // ── HELPERS ──────────────────────────────────────────────────────────

    /**
     * BACKLOG-SIIGO-MX FIX: país de facturación del vendor (meta ltms_country,
     * fallback país de operación). Determina host/API Siigo (CO vs MX).
     */
    public static function vendor_country( int $vendor_id ): string {
        $country = strtoupper( trim( (string) get_user_meta( $vendor_id, 'ltms_country', true ) ) );
        if ( ! in_array( $country, [ 'CO', 'MX' ], true ) ) {
            $country = strtoupper( trim( (string) LTMS_Core_Config::get_country() ) );
        }
        return in_array( $country, [ 'CO', 'MX' ], true ) ? $country : 'CO';
    }

    private static function invoice_idempotency_key( int $vendor_id, \WC_Order $order ): string {
        return 'ltms_vendor_invoice_' . (int) $order->get_id() . '_' . $vendor_id;
    }

    private static function alegra_headers( array $creds ): array {
        return [
            'Authorization' => 'Basic ' . base64_encode( $creds['email'] . ':' . $creds['token'] ),
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ];
    }

    private static function decode_response_body( $response ): array {
        $raw = wp_remote_retrieve_body( $response );
        if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
            return [];
        }
        $decoded = json_decode( $raw, true );
        return is_array( $decoded ) ? $decoded : [];
    }

    private static function extract_api_error( array $body, int $code, string $list_key, array $text_keys, string $detail_key ): string {
        $msg = __( 'HTTP ', 'ltms' ) . $code;
        foreach ( $text_keys as $key ) {
            if ( isset( $body[ $key ] ) && is_scalar( $body[ $key ] ) && (string) $body[ $key ] !== '' ) {
                $msg = (string) $body[ $key ];
                break;
            }
        }
        if ( ! empty( $body[ $list_key ] ) && is_array( $body[ $list_key ] ) ) {
            $details = [];
            foreach ( $body[ $list_key ] as $err ) {
                if ( is_array( $err ) ) {
                    $details[] = (string) ( $err['message'] ?? $err['error'] ?? $err[ $detail_key ] ?? wp_json_encode( $err ) );
                } elseif ( is_scalar( $err ) ) {
                    $details[] = (string) $err;
                }
            }
            if ( ! empty( $details ) ) {
                $msg .= ' — ' . implode( '; ', $details );
            }
        }
        return $msg;
    }

    private static function order_country( \WC_Order $order ): string {
        $country = method_exists( $order, 'get_billing_country' )
            ? strtoupper( trim( (string) $order->get_billing_country() ) )
            : '';
        if ( ! in_array( $country, [ 'CO', 'MX' ], true ) ) {
            $country = strtoupper( (string) LTMS_Core_Config::get_country() );
        }
        return in_array( $country, [ 'CO', 'MX' ], true ) ? $country : 'CO';
    }

    /**
     * VENDOR-INV-E2E-006 (P1) FIX: construye receptor country-aware sin
     * reutilizar PII del comprador en facturas genéricas.
     */
    private static function build_buyer_payload( \WC_Order $order, string $country_override = '' ): array {
        $country       = in_array( $country_override, [ 'CO', 'MX' ], true )
            ? $country_override
            : self::order_country( $order );
        $needs_invoice = $order->get_meta( '_ltms_buyer_needs_invoice' ) === '1';
        $tax_id        = trim( (string) $order->get_meta( '_ltms_buyer_tax_id' ) );
        $company       = trim( (string) $order->get_meta( '_ltms_buyer_company_name' ) );
        $has_real      = $needs_invoice && $tax_id !== '' && $company !== '';

        $payload = [
            'name'              => 'CO' === $country ? 'Consumidor Final' : 'Público en General',
            'identification'    => 'CO' === $country ? '222222222222' : 'XAXX010101000',
            'id_type'           => 'CO' === $country ? 'NIT' : 'RFC',
            'dv'                => null,
            'person_type'       => 'Company',
            'kind_of_person'    => 'COMPANY',
            'regime'            => 'SIMPLIFIED_REGIME',
            'email'             => '',
            'phone'             => '',
            'address'           => '',
            'city'              => '',
            'city_code'         => (string) ( $order->get_meta( '_billing_siigo_city_code' ) ?: '11001' ),
            'country'           => $country,
            'needs_invoice'     => false,
            'gran_contribuyente' => false,
            'autorretenedor'     => false,
            'cfdi_usage'        => '',
            'tax_regime'        => '',
            'fiscal_cp'         => '',
        ];

        if ( ! $has_real ) {
            return $payload;
        }

        $payload['needs_invoice']      = true;
        $payload['name']               = sanitize_text_field( $company );
        $payload['gran_contribuyente'] = $order->get_meta( '_ltms_buyer_is_gran_contribuyente' ) === '1';
        $payload['autorretenedor']     = $order->get_meta( '_ltms_buyer_is_autorretenedor' ) === '1';
        $payload['cfdi_usage']         = sanitize_text_field( (string) $order->get_meta( '_ltms_buyer_cfdi_usage' ) );
        $payload['tax_regime']         = sanitize_text_field( (string) $order->get_meta( '_ltms_buyer_tax_regime' ) );
        $payload['fiscal_cp']          = sanitize_text_field( (string) $order->get_meta( '_ltms_buyer_fiscal_cp' ) );

        if ( 'MX' === $country ) {
            $rfc = strtoupper( preg_replace( '/\s/', '', $tax_id ) );
            $payload['identification'] = $rfc;
            $payload['id_type']        = 'RFC';
            $payload['person_type']    = strlen( $rfc ) === 12 ? 'Company' : 'Person';
            $payload['kind_of_person'] = 'Company' === $payload['person_type'] ? 'COMPANY' : 'PERSON_ENTITY';
        } else {
            $parsed = self::parse_co_identification( $tax_id );
            $payload['identification']  = $parsed['identification'];
            $payload['id_type']         = $parsed['id_type'];
            $payload['dv']              = $parsed['dv'];
            $payload['person_type']     = 'NIT' === $parsed['id_type'] ? 'Company' : 'Person';
            $payload['kind_of_person']  = 'NIT' === $parsed['id_type'] ? 'COMPANY' : 'PERSON_ENTITY';
        }
        $payload['regime'] = ( $payload['gran_contribuyente'] || $payload['autorretenedor'] )
            ? 'COMMON_REGIME'
            : 'SIMPLIFIED_REGIME';

        if ( method_exists( $order, 'get_billing_email' ) ) {
            $payload['email'] = sanitize_email( (string) $order->get_billing_email() );
        }
        if ( method_exists( $order, 'get_billing_phone' ) ) {
            $payload['phone'] = sanitize_text_field( (string) $order->get_billing_phone() );
        }
        if ( method_exists( $order, 'get_billing_address_1' ) ) {
            $payload['address'] = sanitize_text_field( (string) $order->get_billing_address_1() );
        }
        if ( method_exists( $order, 'get_billing_city' ) ) {
            $payload['city'] = sanitize_text_field( (string) $order->get_billing_city() );
        }

        return $payload;
    }

    private static function parse_co_identification( string $raw ): array {
        $digits = preg_replace( '/\D/', '', $raw );
        $looks_nit = str_contains( $raw, '.' ) || str_contains( $raw, '-' ) || strlen( $digits ) >= 11;
        if ( $looks_nit && strlen( $digits ) >= 9 ) {
            return [
                'id_type'       => 'NIT',
                'identification'=> substr( $digits, 0, -1 ),
                'dv'            => substr( $digits, -1 ),
            ];
        }
        return [
            'id_type'       => 'CC',
            'identification'=> $digits,
            'dv'            => null,
        ];
    }

    private static function normalize_identification( string $value ): string {
        $value = trim( $value );
        $digits = preg_replace( '/\D/', '', $value );
        if ( $digits !== '' && ctype_digit( $digits ) && strlen( $digits ) >= 6 ) {
            return ltrim( $digits, '0' );
        }
        return strtoupper( preg_replace( '/\s/', '', $value ) );
    }

    private static function compute_dian_dv( string $nit ): int {
        if ( ! ctype_digit( $nit ) || strlen( $nit ) < 8 ) {
            return 0;
        }
        $weights = [ 41, 37, 29, 23, 19, 17, 13, 7, 3 ];
        $len     = strlen( $nit );
        $sum     = 0;
        for ( $i = 0; $i < $len; $i++ ) {
            $w_index = max( 0, $i - ( $len - count( $weights ) ) );
            $sum    += (int) $nit[ $i ] * $weights[ $w_index ];
        }
        $residue = $sum % 11;
        return $residue <= 1 ? $residue : 11 - $residue;
    }

    private static function item_tax_total( $item ): float {
        if ( ! method_exists( $item, 'get_taxes' ) ) {
            return 0.0;
        }
        $taxes = $item->get_taxes();
        if ( ! is_array( $taxes ) || ! isset( $taxes['total'] ) || ! is_array( $taxes['total'] ) ) {
            return 0.0;
        }
        return (float) array_sum( $taxes['total'] );
    }

    /**
     * VENDOR-INV-E2E-004 (P1) FIX: resuelve el tax ID de Alegra según la tasa
     * real de línea y el país del pedido; nunca envía tax=>1 (exento) a ciegas.
     */
    private static function resolve_alegra_tax_id( $item, string $country ): int {
        $map          = 'MX' === $country ? self::ALEGRA_TAX_MAP_MX : self::ALEGRA_TAX_MAP_CO;
        $product_type = (string) get_post_meta( (int) $item->get_product_id(), '_ltms_product_type', true );
        $subtotal     = (float) $item->get_subtotal();
        $total        = (float) $item->get_total();
        $base         = $subtotal > 0 ? $subtotal : $total;
        $tax_total    = self::item_tax_total( $item );
        $rate         = $base > 0 ? (int) round( ( $tax_total / $base ) * 100 ) : 0;

        if ( isset( $map[ $rate ] ) ) {
            return $map[ $rate ];
        }
        if ( 'booking' === $product_type && 'CO' === $country ) {
            $tax_7 = (int) LTMS_Core_Config::get( 'ltms_alegra_tax_id_7', 0 );
            if ( $tax_7 > 0 ) {
                return $tax_7;
            }
            throw new \RuntimeException( 'Alegra: tasa de IVA 7% sin ID de impuesto configurado (ltms_alegra_tax_id_7).' );
        }
        if ( $tax_total <= 0 ) {
            return $map[0];
        }

        $positive = array_values( array_filter( array_keys( $map ), static fn( $r ) => $r > 0 ) );
        sort( $positive, SORT_NUMERIC );
        if ( $rate > 0 && $rate < min( $positive ) ) {
            throw new \RuntimeException( 'Alegra: tasa de impuesto ' . $rate . '% sin ID configurado para ' . $country . '.' );
        }
        $candidates = array_filter( $positive, static fn( $r ) => $r <= $rate );
        return $map[ ! empty( $candidates ) ? max( $candidates ) : 0 ];
    }

    /**
     * VENDOR-INV-E2E-005 (P1) FIX: precio unitario desde el total pagado
     * (incluye descuentos/cupones) en lugar del precio de catálogo actual.
     */
    private static function build_vendor_items( int $vendor_id, \WC_Order $order ): array {
        $items   = [];
        $country = self::order_country( $order );
        foreach ( $order->get_items() as $item ) {
            if ( ! self::is_vendor_item( $vendor_id, $item ) ) {
                continue;
            }
            $qty   = max( 1, (int) $item->get_quantity() );
            $items[] = [
                'name'     => substr( sanitize_text_field( $item->get_name() ), 0, 150 ),
                'quantity' => $qty,
                'price'    => round( (float) $item->get_total() / $qty, 2 ),
                'tax'      => [ [ 'id' => self::resolve_alegra_tax_id( $item, $country ) ] ],
            ];
        }
        return $items;
    }

    /**
     * VENDOR-INV-E2E-004/005 (P1) FIX: Taxes resueltos por tipo de producto
     * y precio unitario desde el total pagado; sin 11856 hardcodeado.
     * BACKLOG-SIIGO-MX FIX: la factura MX no recibe items.taxes (los impuestos
     * se configuran en Siigo Nube por producto).
     */
    private static function build_vendor_items_siigo( int $vendor_id, \WC_Order $order, string $country = 'CO' ): array {
        $items = [];
        $is_mx = 'MX' === $country;
        foreach ( $order->get_items() as $item ) {
            if ( ! self::is_vendor_item( $vendor_id, $item ) ) {
                continue;
            }
            $product      = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
            $pid          = (int) $item->get_product_id();
            $product_type = (string) get_post_meta( $pid, '_ltms_product_type', true );
            $qty          = max( 1, (int) $item->get_quantity() );
            $item_payload = [
                'code'        => $product && method_exists( $product, 'get_sku' ) && $product->get_sku() ? $product->get_sku() : 'LTMS-PROD-' . $pid,
                'description' => substr( sanitize_text_field( $item->get_name() ), 0, 80 ),
                'quantity'    => $qty,
                'price'       => round( (float) $item->get_total() / $qty, 2 ),
                'discount'    => 0,
            ];
            if ( ! $is_mx ) {
                $item_payload['taxes'] = class_exists( 'LTMS_Api_Siigo' )
                    ? LTMS_Api_Siigo::resolve_item_tax_ids( $product_type )
                    : [ [ 'id' => (int) LTMS_Core_Config::get( 'ltms_siigo_tax_id', 29 ) ] ];
            }
            $items[] = $item_payload;
        }
        return $items;
    }

    /**
     * VENDOR-INV-E2E-005 (P1) FIX: el total del payment coincide con la suma
     * de price*quantity + impuestos DECLARADOS en los items emitidos.
     * BACKLOG-SIIGO-MX FIX: la factura MX no declara impuestos por ítem; el
     * valor de pago se calcula con la tasa MX (general/frontera/exentos).
     */
    private static function calculate_siigo_mx_vendor_total( int $vendor_id, \WC_Order $order ): float {
        $total = 0.0;
        foreach ( $order->get_items() as $item ) {
            if ( ! self::is_vendor_item( $vendor_id, $item ) ) {
                continue;
            }
            $qty          = max( 1, (int) $item->get_quantity() );
            $price        = round( (float) $item->get_total() / $qty, 2 );
            $base         = round( $qty * $price, 2 );
            $product_type = (string) get_post_meta( (int) $item->get_product_id(), '_ltms_product_type', true );
            $iva          = round( $base * self::resolve_siigo_tax_rate( $product_type, 'MX', $vendor_id ), 2 );
            $total       += round( $base + $iva, 2 );
        }
        return round( $total, 2 );
    }

    /**
     * VENDOR-INV-E2E-005 (P1) FIX: total CO desde items + impuestos declarados.
     * MX usa calculate_siigo_mx_vendor_total() porque no envía items.taxes.
     */
    private static function calculate_siigo_vendor_total( int $vendor_id, \WC_Order $order ): float {
        $total = 0.0;
        foreach ( $order->get_items() as $item ) {
            if ( ! self::is_vendor_item( $vendor_id, $item ) ) {
                continue;
            }
            $qty          = max( 1, (int) $item->get_quantity() );
            $line_total   = round( (float) $item->get_total() / $qty, 2 ) * $qty;
            $product_type = (string) get_post_meta( (int) $item->get_product_id(), '_ltms_product_type', true );
            $total       += $line_total * ( 1 + self::resolve_siigo_tax_rate( $product_type ) );
        }
        return round( $total, 2 );
    }

    private static function resolve_siigo_tax_rate( string $product_type, string $country = 'CO', int $vendor_id = 0 ): float {
        $type = sanitize_key( $product_type );
        if ( 'MX' === $country ) {
            if ( in_array( $type, [ 'basic_food', 'medicine', 'baby_food', 'tortillas', 'masa', 'tamales' ], true ) ) {
                return 0.0;
            }
            $is_border = in_array(
                strtolower( (string) get_user_meta( $vendor_id, 'ltms_is_border_north_zone', true ) ),
                [ '1', 'yes', 'true', 'on' ],
                true
            );
            return $is_border
                ? (float) LTMS_Core_Config::get( 'ltms_mx_iva_frontera', 0.08 )
                : (float) LTMS_Core_Config::get( 'ltms_mx_iva_general', 0.16 );
        }
        if ( in_array( $type, [ 'basic_food', 'medicine', 'health_service', 'education', 'agricultural_basic' ], true ) ) {
            return 0.0;
        }
        if ( 'booking' === $type ) {
            return (int) LTMS_Core_Config::get( 'ltms_siigo_tax_id_7', 0 ) > 0
                ? (float) LTMS_Core_Config::get( 'ltms_iva_turismo_co', 0.07 )
                : 0.0;
        }
        if ( in_array( $type, [ 'coffee', 'cacao', 'eggs_retail', 'sanitary_supplies', 'agricultural_machinery' ], true ) ) {
            return (int) LTMS_Core_Config::get( 'ltms_siigo_tax_id_5', 0 ) > 0
                ? (float) LTMS_Core_Config::get( 'ltms_iva_reducido', 0.05 )
                : 0.0;
        }
        return (int) LTMS_Core_Config::get( 'ltms_siigo_tax_id', 29 ) > 0
            ? (float) LTMS_Core_Config::get( 'ltms_iva_general', 0.19 )
            : 0.0;
    }

    /**
     * VENDOR-INV-E2E-002 (P1) FIX: búsqueda paginada por query/scan con
     * comparación exacta de identificación; nunca toma $body[0] a ciegas.
     */
    private static function alegra_find_contact_id( int $vendor_id, array $creds, array $buyer ): ?int {
        $needle = self::normalize_identification( $buyer['identification'] );
        if ( $needle === '' ) {
            return null;
        }
        $headers = [
            'Authorization' => 'Basic ' . base64_encode( $creds['email'] . ':' . $creds['token'] ),
            'Accept'        => 'application/json',
        ];
        // CICLO33-P1-SSL-ALEGRA-CONTACT-GET FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). Patron canonico con override.
        $requests = [
            'https://api.alegra.com/api/v1/contacts?' . http_build_query( [ 'query' => $needle, 'limit' => 50, 'start' => 0 ] ),
        ];
        for ( $page = 0; $page < 5; $page++ ) {
            $requests[] = 'https://api.alegra.com/api/v1/contacts?' . http_build_query( [ 'start' => $page * 50, 'limit' => 50 ] );
        }
        foreach ( $requests as $url ) {
            $response = wp_remote_get( $url, [
                'headers'   => $headers,
                'timeout'   => 20,
                'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
            ] );
            if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
                continue;
            }
            $body     = self::decode_response_body( $response );
            $contacts = is_array( $body['data'] ?? null ) ? $body['data'] : $body;
            if ( ! is_array( $contacts ) || empty( $contacts ) ) {
                break;
            }
            foreach ( $contacts as $contact ) {
                if ( ! is_array( $contact ) || empty( $contact['id'] ) ) {
                    continue;
                }
                $candidate = (string) ( $contact['identification'] ?? $contact['identificationObject']['number'] ?? '' );
                if ( self::normalize_identification( $candidate ) === $needle ) {
                    return (int) $contact['id'];
                }
            }
            if ( str_contains( $url, 'query=' ) ) {
                continue;
            }
            if ( count( $contacts ) < 50 ) {
                break;
            }
        }
        return null;
    }

    private static function build_alegra_contact_payload( array $buyer ): array {
        $name       = $buyer['name'];
        $name_parts = explode( ' ', trim( $name ), 2 );
        $first      = $name_parts[0] ?? $name;
        $id_type    = $buyer['id_type'];
        $dv         = $buyer['dv'];
        if ( 'NIT' === $id_type && null === $dv && ctype_digit( $buyer['identification'] ) ) {
            $dv = (string) self::compute_dian_dv( $buyer['identification'] );
        }
        $payload = [
            'name'         => $name,
            'nameObject'   => [
                'firstName'      => $first,
                'secondName'     => null,
                'lastName'       => $name_parts[1] ?? $first,
                'secondLastName' => null,
            ],
            'type'         => [ 'client' ],
            'kindOfPerson' => in_array( $buyer['kind_of_person'], [ 'PERSON_ENTITY', 'COMPANY', 'FOREIGNER' ], true )
                ? $buyer['kind_of_person']
                : 'PERSON_ENTITY',
            'regime'       => in_array( $buyer['regime'], [ 'SIMPLIFIED_REGIME', 'COMMON_REGIME', 'SIMPLIFIED_TAXATION_REGIME' ], true )
                ? $buyer['regime']
                : 'SIMPLIFIED_REGIME',
            'identification'       => $buyer['identification'],
            'identificationType'   => $id_type,
            'identificationObject' => [
                'type'   => $id_type,
                'number' => $buyer['identification'],
                'dv'     => $dv,
            ],
        ];
        if ( $buyer['email'] !== '' ) {
            $payload['email'] = $buyer['email'];
        }
        $phone_digits = preg_replace( '/\D/', '', $buyer['phone'] );
        if ( strlen( $phone_digits ) >= 7 ) {
            $payload['phonePrimary'] = substr( $phone_digits, 0, 10 );
        }
        if ( $buyer['address'] !== '' ) {
            $payload['address'] = [
                'address' => $buyer['address'],
                'city'    => $buyer['city'],
            ];
        }
        return $payload;
    }

    private static function alegra_get_or_create_contact( int $vendor_id, array $creds, array $buyer ): ?int {
        $found = self::alegra_find_contact_id( $vendor_id, $creds, $buyer );
        if ( $found ) {
            return $found;
        }

        $headers = self::alegra_headers( $creds );
        $headers['Idempotency-Key'] = 'ltms_vendor_contact_' . $vendor_id . '_' . md5( $creds['email'] . '|' . $buyer['identification'] );
        // CICLO33-P1-SSL-ALEGRA-CONTACT-POST FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). Patron canonico con override.
        $response = wp_remote_post( 'https://api.alegra.com/api/v1/contacts', [
            'headers'   => $headers,
            'body'      => wp_json_encode( self::build_alegra_contact_payload( $buyer ) ),
            'timeout'   => 30,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );
        if ( is_wp_error( $response ) ) {
            return null;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = self::decode_response_body( $response );
        if ( in_array( $code, [ 200, 201 ], true ) && ! empty( $body['id'] ) ) {
            return (int) $body['id'];
        }
        $msg = strtolower( self::extract_api_error( $body, $code, 'errors', [ 'message', 'error' ], 'message' ) );
        if ( in_array( $code, [ 400, 409, 422 ], true ) || str_contains( $msg, 'existe' ) || str_contains( $msg, 'exist' ) || str_contains( $msg, '905' ) ) {
            return self::alegra_find_contact_id( $vendor_id, $creds, $buyer );
        }
        return null;
    }

    private static function siigo_authenticate( string $username, string $key, string $country = 'CO' ): string {
        $is_mx     = 'MX' === $country;
        $cache_key = ( $is_mx ? 'ltms_vendor_siigo_mx_token_' : 'ltms_vendor_siigo_token_' ) . md5( $username );
        $cached = get_transient( $cache_key );
        if ( is_string( $cached ) && $cached !== '' ) {
            return $cached;
        }
        if ( $is_mx ) {
            // BACKLOG-SIIGO-MX FIX: auth oficial MX (POST /auth + SiigoAPI-Application-Id).
            $url = 'https://api.siigo.mx/auth';
            $headers = [
                'Content-Type'            => 'application/json',
                'Accept'                  => 'application/json',
                'SiigoAPI-Application-Id' => self::siigo_mx_application_id(),
            ];
        } else {
            $url = 'https://api.siigo.com/auth/token-b2b/v1';
            $headers = [
                'Content-Type' => 'application/json',
                'Partner-Id'   => 'ltms',
            ];
        }
        // CICLO33-P1-SSL-SIIGO-AUTH FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). Patron canonico con override.
        $response = wp_remote_post( $url, [
            'headers' => $headers,
            'body' => wp_json_encode( [
                'username'   => $username,
                'access_key' => $key,
            ] ),
            'timeout'   => 30,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );
        $accepted_codes = $is_mx ? [ 200, 201 ] : [ 200 ];
        if ( is_wp_error( $response ) || ! in_array( (int) wp_remote_retrieve_response_code( $response ), $accepted_codes, true ) ) {
            return '';
        }
        $body  = self::decode_response_body( $response );
        $token = isset( $body['access_token'] ) && is_string( $body['access_token'] ) ? $body['access_token'] : '';
        if ( $token ) {
            $ttl = max( 300, (int) ( $body['expires_in'] ?? 3600 ) - 300 );
            set_transient( $cache_key, $token, $ttl );
        }
        return $token;
    }

    /**
     * BACKLOG-SIIGO-MX FIX: valida y resuelve la configuración obligatoria de
     * facturación MX. Falla explícitamente (sin llamar a la API) si falta algo.
     *
     * @param array $buyer Buyer payload del pedido.
     * @return array<string, mixed>
     * @throws \RuntimeException Si falta o es inválida una configuración.
     */
    private static function siigo_mx_settings( array $buyer ): array {
        $application_id = trim( (string) LTMS_Core_Config::get( 'ltms_siigo_mx_application_id', 'ltms' ) );
        if ( '' === $application_id ) {
            $application_id = 'ltms';
        }
        if ( ! preg_match( '/^[A-Za-z0-9]{3,100}$/', $application_id ) ) {
            throw new \RuntimeException( 'Siigo MX: Application ID inválido (ltms_siigo_mx_application_id debe ser alfanumérico de 3 a 100 caracteres, sin espacios).' );
        }
        $document_id = (int) LTMS_Core_Config::get( 'ltms_siigo_mx_document_id', 0 );
        if ( $document_id <= 0 ) {
            throw new \RuntimeException( 'Siigo MX: falta configurar el ID del documento de factura (ltms_siigo_mx_document_id).' );
        }
        $seller_id = (int) LTMS_Core_Config::get( 'ltms_siigo_mx_seller_id', 0 );
        if ( $seller_id <= 0 ) {
            throw new \RuntimeException( 'Siigo MX: falta configurar el ID del vendedor (ltms_siigo_mx_seller_id).' );
        }
        $rfc        = strtoupper( trim( (string) ( $buyer['identification'] ?? '' ) ) );
        $is_generic = in_array( $rfc, [ 'XAXX010101000', 'XEXX010101000' ], true );
        $cfdi_use   = strtoupper( trim( (string) ( $buyer['cfdi_usage'] ?? '' ) ) );
        if ( $is_generic ) {
            // SAT: público en general / extranjero genérico exige S01 + régimen 616.
            $cfdi_use = 'S01';
        } else {
            if ( '' === $cfdi_use ) {
                $cfdi_use = strtoupper( trim( (string) LTMS_Core_Config::get( 'ltms_siigo_mx_cfdi_use', '' ) ) );
            }
            if ( ! preg_match( '/^[A-Z][A-Z0-9]{1,3}$/', $cfdi_use ) ) {
                throw new \RuntimeException( 'Siigo MX: falta un uso de CFDI válido (captúralo en el checkout o configura ltms_siigo_mx_cfdi_use).' );
            }
        }
        $payment_method = strtoupper( trim( (string) LTMS_Core_Config::get( 'ltms_siigo_mx_payment_method', 'PUE' ) ) );
        if ( '' === $payment_method ) {
            $payment_method = 'PUE';
        }
        if ( ! in_array( $payment_method, [ 'PUE', 'PPD' ], true ) ) {
            throw new \RuntimeException( 'Siigo MX: método de pago inválido (ltms_siigo_mx_payment_method debe ser PUE o PPD).' );
        }
        $payment_condition_id = (int) LTMS_Core_Config::get( 'ltms_siigo_mx_payment_condition_id', 0 );
        if ( $payment_condition_id <= 0 ) {
            throw new \RuntimeException( 'Siigo MX: falta configurar la condición de pago (ltms_siigo_mx_payment_condition_id).' );
        }
        $term_days = (int) LTMS_Core_Config::get( 'ltms_siigo_mx_payment_term_days', 0 );
        $term_days = max( 0, min( 365, $term_days ) );
        if ( $is_generic ) {
            $fiscal_regime = '616';
        } else {
            $fiscal_regime = trim( (string) ( $buyer['tax_regime'] ?? '' ) );
            if ( '' === $fiscal_regime ) {
                $fiscal_regime = trim( (string) LTMS_Core_Config::get( 'ltms_siigo_mx_fiscal_regime', '616' ) );
            }
            if ( '' === $fiscal_regime ) {
                $fiscal_regime = '616';
            }
            if ( ! preg_match( '/^\d{3}$/', $fiscal_regime ) ) {
                throw new \RuntimeException( 'Siigo MX: régimen fiscal inválido (ltms_siigo_mx_fiscal_regime debe ser un código SAT de 3 dígitos).' );
            }
        }
        return [
            'application_id'       => $application_id,
            'document_id'          => $document_id,
            'seller_id'            => $seller_id,
            'cfdi_use'             => $cfdi_use,
            'payment_method'       => $payment_method,
            'payment_condition_id' => $payment_condition_id,
            'payment_term_days'    => $term_days,
            'fiscal_regime'        => $fiscal_regime,
        ];
    }

    private static function siigo_mx_application_id(): string {
        $application_id = trim( (string) LTMS_Core_Config::get( 'ltms_siigo_mx_application_id', 'ltms' ) );
        return '' === $application_id ? 'ltms' : $application_id;
    }

    private static function siigo_mx_headers( string $token, string $application_id = '' ): array {
        if ( '' === $application_id ) {
            $application_id = self::siigo_mx_application_id();
        }
        return [
            'Authorization'           => 'Bearer ' . $token,
            'Content-Type'            => 'application/json',
            'Accept'                  => 'application/json',
            'SiigoAPI-Application-Id' => $application_id,
        ];
    }

    private static function truncate_mx_field( string $value, int $limit ): string {
        $value = trim( $value );
        return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $limit, 'UTF-8' ) : substr( $value, 0, $limit );
    }

    /**
     * BACKLOG-SIIGO-MX FIX: payload canónico de cliente Siigo MX (person_type
     * Moral/Physical, RFC, régimen, address con postal_code; contacts/phones
     * son objetos singulares, no arrays como en CO).
     */
    private static function build_siigo_mx_customer_payload( array $buyer, array $settings = [] ): array {
        $rfc         = strtoupper( trim( (string) ( $buyer['identification'] ?? '' ) ) );
        $name        = trim( (string) ( $buyer['name'] ?? '' ) );
        $person_type = 12 === strlen( $rfc ) ? 'Moral' : 'Physical';
        $fiscal_regime = (string) ( $settings['fiscal_regime'] ?? '' );
        if ( '' === $fiscal_regime ) {
            $fiscal_regime = trim( (string) ( $buyer['tax_regime'] ?? '' ) );
        }
        if ( '' === $fiscal_regime ) {
            $fiscal_regime = '616';
        }

        if ( 'Physical' === $person_type ) {
            $name_parts = preg_split( '/\s+/', $name, 2 );
            $name_value = [ self::truncate_mx_field( (string) ( $name_parts[0] ?? $name ), 100 ) ];
            if ( ! empty( $name_parts[1] ) ) {
                $name_value[] = self::truncate_mx_field( (string) $name_parts[1], 100 );
            }
        } else {
            $name_value = [ self::truncate_mx_field( $name, 100 ) ];
        }

        $address_text = trim( (string) ( $buyer['address'] ?? '' ) );
        if ( '' === $address_text ) {
            $address_text = 'Domicilio no especificado';
        }
        $address = [ 'address' => self::truncate_mx_field( $address_text, 256 ) ];
        $postal  = trim( (string) ( $buyer['fiscal_cp'] ?? '' ) );
        if ( preg_match( '/^\d{5}$/', $postal ) ) {
            $address['postal_code'] = $postal;
        }

        $payload = [
            'type'          => 'Customer',
            'person_type'   => $person_type,
            'rfc_id'        => $rfc,
            'name'          => $name_value,
            'branch_office' => 0,
            'fiscal_regime' => $fiscal_regime,
            'active'        => true,
            'address'       => $address,
        ];

        $phone_digits = preg_replace( '/\D/', '', (string) ( $buyer['phone'] ?? '' ) );
        $phone_number = substr( $phone_digits, -10 );
        $has_phone    = strlen( $phone_number ) >= 7;
        if ( $has_phone ) {
            $payload['phones'] = [ 'number' => $phone_number ];
        }
        $email = trim( (string) ( $buyer['email'] ?? '' ) );
        if ( '' !== $email || $has_phone ) {
            $contact = [ 'first_name' => self::truncate_mx_field( $name !== '' ? $name : $rfc, 50 ) ];
            if ( '' !== $email ) {
                $contact['email'] = self::truncate_mx_field( $email, 100 );
            }
            if ( $has_phone ) {
                $contact['phone'] = [ 'number' => $phone_number ];
            }
            $payload['contacts'] = $contact;
        }
        return $payload;
    }

    private static function siigo_mx_error_code( array $body ): string {
        $errors = $body['Errors'] ?? $body['errors'] ?? [];
        if ( is_array( $errors ) && isset( $errors[0] ) && is_array( $errors[0] ) ) {
            return strtolower( (string) ( $errors[0]['Code'] ?? $errors[0]['code'] ?? '' ) );
        }
        return '';
    }

    private static function extract_siigo_mx_error( array $body, int $code ): string {
        $msg    = __( 'HTTP ', 'ltms' ) . $code;
        $errors = $body['Errors'] ?? $body['errors'] ?? null;
        if ( is_array( $errors ) && ! empty( $errors ) ) {
            $details = [];
            foreach ( $errors as $err ) {
                if ( is_array( $err ) ) {
                    $err_code = (string) ( $err['Code'] ?? $err['code'] ?? '' );
                    $err_msg  = (string) ( $err['Message'] ?? $err['message'] ?? '' );
                    $err_det  = (string) ( $err['Detail'] ?? $err['detail'] ?? '' );
                    $text     = '' !== $err_msg ? $err_msg : $err_det;
                    if ( '' !== $err_code && '' !== $text ) {
                        $text = $err_code . ': ' . $text;
                    } elseif ( '' === $text ) {
                        $text = $err_code;
                    }
                    if ( '' !== $text ) {
                        $details[] = $text;
                    }
                } elseif ( is_scalar( $err ) ) {
                    $details[] = (string) $err;
                }
            }
            if ( ! empty( $details ) ) {
                return $msg . ' — ' . implode( '; ', $details );
            }
        }
        foreach ( [ 'Message', 'message', 'error' ] as $key ) {
            if ( isset( $body[ $key ] ) && is_scalar( $body[ $key ] ) && (string) $body[ $key ] !== '' ) {
                return (string) $body[ $key ];
            }
        }
        return $msg;
    }

    /**
     * BACKLOG-SIIGO-MX FIX: asegura el cliente en Siigo MX. La factura solo
     * referencia customer.rfc_id; un already_exists significa que el RFC ya
     * existe en Siigo Nube y permite continuar con la factura.
     *
     * @return array{ok:bool,error:string}
     */
    private static function siigo_mx_ensure_customer( int $vendor_id, string $token, array $buyer, array $settings ): array {
        $headers = self::siigo_mx_headers( $token, (string) $settings['application_id'] );
        $headers['Idempotency-Key'] = 'ltms_vendor_customer_mx_' . $vendor_id . '_' . md5( (string) $buyer['identification'] );
        // BACKLOG-SIIGO-MX FIX: sslverify explícito. Invariante INTEGRATIONS-AUDIT P1.
        $response = wp_remote_post( 'https://api.siigo.mx/v1/customers', [
            'headers'   => $headers,
            'body'      => wp_json_encode( self::build_siigo_mx_customer_payload( $buyer, $settings ) ),
            'timeout'   => 30,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );
        if ( is_wp_error( $response ) ) {
            return [ 'ok' => false, 'error' => $response->get_error_message() ];
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = self::decode_response_body( $response );
        if ( in_array( $code, [ 200, 201 ], true ) ) {
            return [ 'ok' => true, 'error' => '' ];
        }
        $err_code = self::siigo_mx_error_code( $body );
        $err_msg  = self::extract_siigo_mx_error( $body, $code );
        if ( in_array( $code, [ 400, 409, 422 ], true ) ) {
            $haystack = strtolower( $err_code . ' ' . $err_msg );
            if ( 'already_exists' === $err_code
                || str_contains( $haystack, 'already_exists' )
                || str_contains( $haystack, 'already exists' )
                || str_contains( $haystack, 'ya existe' ) ) {
                return [ 'ok' => true, 'error' => '' ];
            }
        }
        return [ 'ok' => false, 'error' => $err_msg ];
    }

    /**
     * BACKLOG-SIIGO-MX FIX: payload de factura MX según docs oficiales.
     */
    private static function build_siigo_mx_invoice_payload( int $vendor_id, \WC_Order $order, array $buyer, array $items, array $settings, float $vendor_total ): array {
        $term_days = 'PPD' === $settings['payment_method'] ? (int) $settings['payment_term_days'] : 0;
        $due_date  = gmdate( 'Y-m-d', strtotime( '+' . $term_days . ' days' ) );
        return [
            'document'     => [ 'id' => (int) $settings['document_id'] ],
            'customer'     => [
                'rfc_id'        => (string) $buyer['identification'],
                'branch_office' => 0,
            ],
            'seller'       => (int) $settings['seller_id'],
            'observations' => sprintf(
                'Pedido Lo Tengo #%s — Vendor #%d',
                $order->get_order_number(),
                $vendor_id
            ),
            'use'          => (string) $settings['cfdi_use'],
            'items'        => $items,
            'stamp'        => [ 'send' => true ],
            'mail'         => [ 'send' => '' !== (string) ( $buyer['email'] ?? '' ) ],
            'payment'      => [
                'method'     => (string) $settings['payment_method'],
                'conditions' => [
                    'id'       => (int) $settings['payment_condition_id'],
                    'value'    => $vendor_total,
                    'due_date' => $due_date,
                ],
            ],
        ];
    }

    private static function build_siigo_customer_payload( array $buyer ): array {
        $name_parts = explode( ' ', trim( $buyer['name'] ), 2 );
        $first      = $name_parts[0] ?? $buyer['name'];
        $last       = $name_parts[1] ?? '';
        $is_co      = 'CO' === $buyer['country'];
        $payload    = [
            'type'        => 'Customer',
            'person_type' => $buyer['person_type'],
            'name'        => [ $buyer['name'] ],
        ];
        if ( $is_co ) {
            $payload['id_type'] = [ 'code' => 'NIT' === $buyer['id_type'] ? '31' : '13' ];
        }
        $payload['identification'] = $buyer['identification'];
        if ( $is_co ) {
            $responsibilities = [];
            if ( $buyer['gran_contribuyente'] ) {
                $responsibilities[] = [ 'code' => 'O-13' ];
            }
            if ( $buyer['autorretenedor'] ) {
                $responsibilities[] = [ 'code' => 'O-15' ];
            }
            if ( empty( $responsibilities ) ) {
                $responsibilities[] = [ 'code' => 'R-99-PN' ];
            }
            $payload['fiscal_responsibilities'] = $responsibilities;
        }

        $phone_digits = preg_replace( '/\D/', '', $buyer['phone'] );
        if ( $buyer['email'] !== '' || strlen( $phone_digits ) >= 7 ) {
            $contact = [
                'first_name' => $first,
                'last_name'  => $last,
            ];
            if ( $buyer['email'] !== '' ) {
                $contact['email'] = $buyer['email'];
            }
            if ( strlen( $phone_digits ) >= 7 ) {
                $contact['phone'] = [ [ 'number' => substr( $phone_digits, 0, 10 ) ] ];
            }
            $payload['contacts'] = [ $contact ];
            $payload['phones']   = [ [ 'number' => substr( $phone_digits, 0, 10 ) ] ];
        }
        if ( $buyer['address'] !== '' ) {
            $address = [
                'address' => $buyer['address'],
                'country' => [ 'code' => ucfirst( strtolower( $buyer['country'] ) ) ],
            ];
            if ( $is_co ) {
                $address['city'] = [ 'code' => $buyer['city_code'] ?: '11001' ];
            }
            $payload['address'] = $address;
        }
        return $payload;
    }

    /**
     * VENDOR-INV-E2E-007 (P1) FIX: payload de customer canónico, sin arrays
     * en type/person_type y con id_type/responsabilidades fiscales.
     */
    private static function siigo_get_or_create_customer( int $vendor_id, string $token, array $buyer ): ?string {
        $needle = self::normalize_identification( $buyer['identification'] );
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Accept'        => 'application/json',
            'Partner-Id'    => 'ltms',
        ];
        $search_url = 'https://api.siigo.com/v1/customers?' . http_build_query( [
            'identification' => $buyer['identification'],
            'page'           => 1,
            'page_size'      => 20,
        ] );
        // CICLO33-P1-SSL-SIIGO-CUSTOMER-GET FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). Patron canonico con override.
        $find = static function () use ( $search_url, $headers, $needle ): ?string {
            $response = wp_remote_get( $search_url, [
                'headers'   => $headers,
                'timeout'   => 30,
                'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
            ] );
            if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
                return null;
            }
            $body = self::decode_response_body( $response );
            $rows = is_array( $body['results'] ?? null ) ? $body['results'] : [];
            foreach ( $rows as $row ) {
                if ( ! is_array( $row ) || empty( $row['id'] ) ) {
                    continue;
                }
                $candidate = (string) ( $row['identification'] ?? '' );
                if ( self::normalize_identification( $candidate ) === $needle ) {
                    return (string) $row['id'];
                }
            }
            return null;
        };

        $found = $find();
        if ( $found ) {
            return $found;
        }

        $headers['Idempotency-Key'] = 'ltms_vendor_customer_' . $vendor_id . '_' . md5( $buyer['identification'] );
        // CICLO33-P1-SSL-SIIGO-CUSTOMER-POST FIX: sslverify explicito. Invariante INTEGRATIONS-AUDIT P1
        // (establecida C18, extendida C32 Leccion 32.1 regla #3). Patron canonico con override.
        $response = wp_remote_post( 'https://api.siigo.com/v1/customers', [
            'headers'   => $headers,
            'body'      => wp_json_encode( self::build_siigo_customer_payload( $buyer ) ),
            'timeout'   => 30,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );
        if ( is_wp_error( $response ) ) {
            return null;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = self::decode_response_body( $response );
        if ( in_array( $code, [ 200, 201 ], true ) && ! empty( $body['id'] ) ) {
            return (string) $body['id'];
        }
        if ( in_array( $code, [ 400, 409, 422 ], true ) ) {
            return $find();
        }
        return null;
    }
}
