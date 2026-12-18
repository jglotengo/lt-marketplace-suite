<?php
/**
 * LTMS API Openpay - Cliente de Pasarela de Pago
 *
 * Integración completa con la API de Openpay para Colombia y México.
 * Soporta: Cobros con tarjeta (tokenización), PSE (Colombia), OXXO (México),
 * reembolsos, consulta de transacciones y webhooks.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/api
 * @version    1.5.0
 * @see        https://documents.openpay.co/api/
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Api_Openpay
 */
final class LTMS_Api_Openpay extends LTMS_Abstract_API_Client {

    /**
     * ID de la cuenta Openpay.
     *
     * @var string
     */
    private string $merchant_id;

    /**
     * Clave privada de la API.
     *
     * @var string
     */
    private string $private_key;

    /**
     * País de operación (CO|MX).
     *
     * @var string
     */
    private string $country;

    /**
     * Entorno de operación resuelto ('sandbox'|'live').
     *
     * @var string
     */
    private string $environment;

    /**
     * Constructor.
     *
     * @param string|null $country_override     País ('CO'|'MX'); default config global.
     * @param string|null $environment_override 'sandbox'|'live'; default = testmode
     *                                          del gateway WooCommerce correspondiente
     *                                          (fuente única de verdad, ver PAY-13).
     * @throws \RuntimeException Si las credenciales no están configuradas.
     */
    public function __construct( ?string $country_override = null, ?string $environment_override = null ) {
        $this->provider_slug = 'openpay';
        $this->country       = $country_override
                             ?? LTMS_Core_Config::get_country();

        // AUDIT-API-OPENPAY-001 (Ciclo 1.4 P1): validar country_override contra
        // allowlist ['CO','MX']. Antes se aceptaba cualquier string — 'US' o ''
        // caía al else (Colombia) pero $this->country quedaba 'US' y rompía
        // lasAssertions internas (format_amount, currency, etc.). Lanzar
        // excepción temprano con mensaje accionable.
        $allowed_countries = [ 'CO', 'MX' ];
        if ( ! in_array( strtoupper( $this->country ), $allowed_countries, true ) ) {
            throw new \InvalidArgumentException(
                sprintf(
                    '[openpay] País no soportado: %s. Países válidos: %s.',
                    $this->country,
                    implode( ', ', $allowed_countries )
                )
            );
        }
        $this->country = strtoupper( $this->country );

        $this->timeout       = 45; // Openpay puede tomar hasta 30s

        // AUDIT-FUNNEL-PAY-13 FIX (P1, triple verdad del testmode): antes la URL
        // (sandbox vs producción) dependía SOLO de LTMS_Core_Config::is_production(),
        // mientras el SDK JavaScript del checkout se inicializa con el testmode del
        // gateway WooCommerce (`is_sandbox`). Si ambos flags discrepaban (default de
        // fábrica: testmode=yes en gateway + LTMS_ENVIRONMENT=production), el cliente
        // tokenizaba la tarjeta contra sandbox y el servidor cobraba contra producción
        // → el token no existe en esa cuenta → todo cobro falla. Ahora la fuente
        // única es el testmode del gateway WC (mismo flag que usa el JS), con
        // override explícito del caller y fallback al flag global solo si el
        // gateway no tiene settings guardados.
        $this->environment = $this->resolve_environment( $environment_override );

        // URLs según país y entorno
        if ( $this->country === 'MX' ) {
            $this->api_url = $this->environment === 'live'
                ? 'https://api.openpay.mx/v1'
                : 'https://sandbox-api.openpay.mx/v1';
        } else {
            // Colombia
            $this->api_url = $this->environment === 'live'
                ? 'https://api.openpay.co/v1'
                : 'https://sandbox-api.openpay.co/v1';
        }

        // Buscar primero por clave con país (ltms_openpay_CO_*), luego genérica (ltms_openpay_*)
        $merchant_raw = LTMS_Core_Config::get( "ltms_openpay_{$this->country}_merchant_id" )
                     ?: LTMS_Core_Config::get( 'ltms_openpay_merchant_id' );
        $private_raw  = LTMS_Core_Config::get( "ltms_openpay_{$this->country}_private_key" )
                     ?: LTMS_Core_Config::get( 'ltms_openpay_private_key' );

        if ( empty( $merchant_raw ) || empty( $private_raw ) ) {
            throw new \RuntimeException(
                sprintf( 'LTMS Openpay: Credenciales no configuradas para país %s.', $this->country )
            );
        }

        // merchant_id no se cifra; private_key puede llegar cifrada (LTMS Admin
        // Settings, formatos v1/v2) o en texto plano (settings WC del gateway).
        // AUDIT-FUNNEL-PAY-03 FIX: el guard anterior solo cubría 'v1:' e ignoraba
        // el formato v2/GCM que emite encrypt() → key v2 tratada como plaintext
        // → Basic Auth con basura → 401 en todos los cobros. Helper centralizado.
        $this->merchant_id = (string) $merchant_raw;
        $this->private_key = LTMS_Core_Security::maybe_decrypt( (string) $private_raw );

        // INTEGRATIONS-AUDIT P1 FIX: call parent::__construct() so the admin-
        // configurable timeout / retries / retry_delay apply. Re-apply the
        // Openpay-specific 45s timeout afterwards (parent may reset to 30s).
        parent::__construct();
        $this->timeout = 45;
    }

    /**
     * Resuelve el entorno operativo de forma determinista (AUDIT-FUNNEL-PAY-13).
     *
     * Orden de precedencia:
     *   1. Override explícito del caller ('sandbox'|'live').
     *   2. testmode del gateway WooCommerce del país (mismo flag que inicializa
     *      el SDK JS que tokeniza la tarjeta → garantiza que token y cobro
     *      apuntan al MISMO entorno).
     *   3. LTMS_Core_Config::is_production() (fallback legado).
     *
     * @param string|null $override Entorno explícito.
     * @return string 'sandbox'|'live'
     */
    private function resolve_environment( ?string $override ): string {
        if ( null !== $override && '' !== $override ) {
            return strtolower( $override ) === 'live' ? 'live' : 'sandbox';
        }

        if ( function_exists( 'get_option' ) ) {
            $settings_option = $this->country === 'MX'
                ? 'woocommerce_ltms_openpay_mx_settings'
                : 'woocommerce_ltms_openpay_settings';

            $settings = get_option( $settings_option, [] );
            if ( is_array( $settings ) && array_key_exists( 'testmode', $settings ) ) {
                return ( 'yes' === $settings['testmode'] ) ? 'sandbox' : 'live';
            }
        }

        return LTMS_Core_Config::is_production() ? 'live' : 'sandbox';
    }

    /**
     * Entorno operativo resuelto ('sandbox'|'live').
     *
     * @return string
     */
    public function get_environment(): string {
        return $this->environment;
    }

    /**
     * Realiza un cobro con token de tarjeta de crédito/débito.
     *
     * @param string $token_id     Token de la tarjeta (generado por JS de Openpay).
     * @param float  $amount       Monto en la moneda local (COP o MXN).
     * @param string $description  Descripción del cobro.
     * @param array  $customer     Datos del cliente [name, email, phone_number].
     * @param string $order_id     ID de referencia interna del pedido.
     * @param string $device_id    ID del dispositivo (anti-fraude).
     * @param bool   $capture      true=captura inmediata, false=preautorización.
     * @return array{id: string, status: string, amount: float, authorization: string}
     * @throws \RuntimeException Si el cobro falla.
     */
    public function create_charge(
        string $token_id,
        float  $amount,
        string $description,
        array  $customer,
        string $order_id,
        string $device_id = '',
        bool   $capture   = true
    ): array {
        // INTEGRATIONS-AUDIT P1 FIX: validate amount (reject NaN/INF/negative).
        if ( ! is_finite( $amount ) || $amount <= 0 ) {
            throw new \InvalidArgumentException( '[openpay] Monto inválido para cargo.' );
        }
        // INTEGRATIONS-AUDIT P1 FIX: sanitize token_id and order_id.
        $token_id_safe = sanitize_text_field( $token_id );
        $order_id_safe = sanitize_text_field( $order_id );
        if ( '' === $token_id_safe ) {
            throw new \InvalidArgumentException( '[openpay] token_id vacío.' );
        }

        $payload = [
            'method'        => 'card',
            'source_id'     => $token_id_safe,
            'amount'        => $this->format_amount( $amount ),
            'currency'      => $this->country === 'MX' ? 'MXN' : 'COP',
            'description'   => substr( sanitize_text_field( $description ), 0, 250 ),
            'order_id'      => $order_id_safe,
            'capture'       => $capture,
            'customer'      => [
                'name'         => sanitize_text_field( $customer['name'] ?? '' ),
                'email'        => sanitize_email( $customer['email'] ?? '' ),
                // OPENPAY-PHONE-CONTRACT FIX (E2E-BUYER-2026-11-20, P1): los gateways
                // CO/MX envían 'phone_number' (nombre del campo Openpay) pero aquí se
                // leía 'phone' — cada cargo de tarjeta salía con phone_number vacío
                // (antifraude Openpay ciego). Leer ambas keys, priorizando phone_number.
                'phone_number' => LTMS_Utils::sanitize_phone( (string) ( $customer['phone_number'] ?? $customer['phone'] ?? '' ) ),
            ],
        ];

        if ( ! empty( $device_id ) ) {
            $payload['device_session_id'] = sanitize_text_field( $device_id );
        }

        // OPENPAY-DOCS-ALIGN: 'Idempotency-Key' NO está documentado por Openpay
        // (la referencia oficial de /charges no lo menciona). Se mantiene como
        // best-effort, pero NO se asume dedupe server-side: la protección real
        // contra duplicados es no reintentar POST /charges (ver E2EFIX-01 abajo).
        // E2EFIX-01 (AUDIT-E2E-PAY-2026-11-17, P1): el source_id (token de tarjeta)
        // es de UN solo uso. Si el 1er intento llega a Openpay y la respuesta se
        // pierde (5xx/timeout), el cargo ya existe y el token ya fue consumido —
        // el reintento automático del cliente responde 422 "This source_id was
        // already used" y enmascara el estado real (cargo vivo + orden pending +
        // cliente que reintenta). POST /charges NO es reintentable: un 5xx se
        // propaga tal cual y la recuperación es manual/por webhook.
        $response = $this->perform_request(
            'POST',
            "/" . rawurlencode( $this->merchant_id ) . "/charges",
            $payload,
            [ 'Idempotency-Key' => 'ltms_charge_' . $order_id_safe ],
            false
        );

        return [
            'id'            => $response['id'] ?? '',
            'status'        => $response['status'] ?? '',
            'amount'        => (float) ( $response['amount'] ?? 0 ),
            'authorization' => $response['authorization'] ?? '',
            'raw'           => $response,
        ];
    }

    /**
     * Crea un cargo por PSE (Colombia) - Débito bancario directo.
     *
     * @param float  $amount       Monto en COP.
     * @param string $description  Descripción.
     * @param array  $customer     Datos del cliente.
     * @param string $bank_code    Código del banco (ej: '1022' = Bancolombia).
     * @param string $redirect_url URL de retorno después del pago.
     * @param string $order_id     ID de referencia.
     * @return array{id: string, payment_method: array, status: string}
     */
    public function create_pse_charge(
        float  $amount,
        string $description,
        array  $customer,
        string $bank_code,
        string $redirect_url,
        string $order_id
    ): array {
        if ( $this->country !== 'CO' ) {
            throw new \RuntimeException( 'PSE solo disponible en Colombia.' );
        }

        $payload = [
            'method'       => 'bank_account',
            'amount'       => $this->format_amount( $amount ),
            'currency'     => 'COP',
            'description'  => substr( $description, 0, 250 ),
            'order_id'     => $order_id,
            'redirect_url' => esc_url_raw( $redirect_url ),
            'customer'     => [
                'name'    => sanitize_text_field( $customer['name'] ?? '' ),
                'email'   => sanitize_email( $customer['email'] ?? '' ),
                'address' => [
                    'city'         => sanitize_text_field( $customer['city'] ?? 'Bogotá' ),
                    'country_code' => 'CO',
                ],
            ],
            'payment_method' => [
                'type'      => 'bank_transfer',
                'bank_code' => $bank_code,
            ],
        ];

        // E2EFIX-01 (AUDIT-E2E-PAY-2026-11-17, P1): cargo PSE no reintentable —
        // si el 1er intento creó la referencia y la respuesta se perdió (5xx),
        // el reintento con el mismo order_id choca con el dedup de Openpay
        // (error "order_id ya existe") y enmascara la referencia real ya emitida.
        return $this->perform_request(
            'POST',
            "/{$this->merchant_id}/charges",
            $payload,
            [],
            false
        );
    }

    /**
     * Crea una referencia SPEI para México (transferencia bancaria).
     * M-114: el checkout México usaba create_pse_charge() (Colombia) incorrectamente.
     *
     * @param float  $amount      Monto en MXN.
     * @param string $description Descripción.
     * @param array  $customer    Datos del cliente.
     * @param string $order_id    ID de referencia.
     * @return array{id: string, payment_method: array{clabe: string, name: string}}
     */
    public function create_spei_reference(
        float  $amount,
        string $description,
        array  $customer,
        string $order_id
    ): array {
        if ( $this->country !== 'MX' ) {
            throw new \RuntimeException( 'SPEI solo disponible en México.' );
        }

        $payload = [
            'method'      => 'bank_account',
            'amount'      => $this->format_amount( $amount ),
            'currency'    => 'MXN',
            'description' => substr( $description, 0, 250 ),
            'order_id'    => $order_id,
            'customer'    => [
                'name'  => sanitize_text_field( $customer['name'] ?? '' ),
                'email' => sanitize_email( $customer['email'] ?? '' ),
            ],
        ];

        // E2EFIX-01: cargo SPEI no reintentable — mismo motivo que PSE (E2EFIX-01):
        // un reintento tras 5xx con la referencia ya creada enmascara el estado real.
        return $this->perform_request( 'POST', "/{$this->merchant_id}/charges", $payload, [], false );
    }

    /**
     * Crea un cargo por OXXO (México).
     *
     * @param float  $amount      Monto en MXN.
     * @param string $description Descripción.
     * @param array  $customer    Datos del cliente.
     * @param string $order_id    ID de referencia.
     * @return array{id: string, payment_method: array{reference: string, barcode_url: string}}
     */
    public function create_oxxo_charge(
        float  $amount,
        string $description,
        array  $customer,
        string $order_id
    ): array {
        if ( $this->country !== 'MX' ) {
            throw new \RuntimeException( 'OXXO solo disponible en México.' );
        }

        $payload = [
            'method'      => 'store',
            'amount'      => $this->format_amount( $amount ),
            'currency'    => 'MXN',
            'description' => substr( $description, 0, 250 ),
            'order_id'    => $order_id,
            'customer'    => [
                'name'  => sanitize_text_field( $customer['name'] ?? '' ),
                'email' => sanitize_email( $customer['email'] ?? '' ),
            ],
        ];

        // E2EFIX-01: cargo OXXO no reintentable — un reintento tras 5xx puede
        // emitir una segunda referencia para la misma orden (dinero real).
        return $this->perform_request(
            'POST',
            "/{$this->merchant_id}/charges",
            $payload,
            [],
            false
        );
    }

    /**
     * Procesa un reembolso total o parcial.
     *
     * @param string $charge_id   ID del cobro original en Openpay.
     * @param float  $amount      Monto a reembolsar (0 = reembolso total).
     * @param string $description Motivo del reembolso.
     * @return array
     * @throws \RuntimeException Si el reembolso falla.
     */
    public function create_refund( string $charge_id, float $amount = 0.0, string $description = '', string $operation_id = '' ): array {
        // INTEGRATIONS-AUDIT P1 FIX: validate charge_id format (Openpay uses
        // tr_[a-z0-9]+ pattern) to prevent path traversal via /charges/{id}/refund.
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $charge_id ) ) {
            return [
                'success' => false,
                'error'   => '[openpay] charge_id inválido.',
            ];
        }
        // INTEGRATIONS-AUDIT P1 FIX: validate amount (reject NaN/INF/negative).
        if ( ! is_finite( $amount ) || $amount < 0 ) {
            throw new \InvalidArgumentException( '[openpay] Monto de reembolso inválido.' );
        }
        $payload = [ 'description' => substr( $description ?: 'Reembolso', 0, 250 ) ];

        if ( $amount > 0 ) {
            $payload['amount'] = $this->format_amount( $amount );
        }

        // INTEGRATIONS-AUDIT P0 FIX: Idempotency-Key on refund — duplicate
        // refunds are a direct financial loss.
        // E2EFIX-01 (AUDIT-E2E-PAY-2026-11-17, P1): reembolso NO reintentable —
        // si el 1er intento reembolsó y la respuesta se perdió (5xx), un
        // reintento automático puede emitir un SEGUNDO reembolso (Openpay
        // permite reembolsos parciales repetidos hasta agotar el saldo del
        // cargo = pérdida directa). Recuperación: reintento manual del admin.
        return $this->perform_request(
            'POST',
            "/" . rawurlencode( $this->merchant_id ) . "/charges/" . $charge_id . "/refund",
            $payload,
            // MONEY-E2E-OPENPAY-REFUND-IDEMPOTENCY-001: operaciones distintas
            // del mismo importe no colisionan; sin operation_id se conserva legacy.
            [ 'Idempotency-Key' => 'ltms_refund_' . $charge_id . '_' . ( $operation_id !== '' ? $operation_id : ( $amount > 0 ? (string) $amount : 'full' ) ) ],
            false
        );
    }

    /**
     * Consulta el estado de un cobro por su ID.
     *
     * @param string $charge_id ID del cobro en Openpay.
     * @return array
     */
    public function get_charge( string $charge_id ): array {
        // INTEGRATIONS-AUDIT P1 FIX: validate charge_id format.
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $charge_id ) ) {
            return [ 'error' => '[openpay] charge_id inválido.' ];
        }
        return $this->perform_request(
            'GET',
            "/" . rawurlencode( $this->merchant_id ) . "/charges/" . $charge_id
        );
    }

    /**
     * Verifica la salud de la conexión con Openpay.
     *
     * @return array{status: string, message: string, latency_ms?: int}
     */
    /**
     * Obtiene la lista de bancos disponibles para PSE (Colombia).
     * Cachea el resultado 6 horas en un transient de WordPress.
     *
     * @return array Lista de bancos [ ['name' => ..., 'code' => ...] ]
     */
    public function get_pse_banks(): array {
        // AUDIT-FUNNEL-PAY-13: el entorno forma parte del cache key — antes un
        // cambio sandbox↔live servía hasta 6h la lista del entorno anterior.
        $cache_key = 'ltms_pse_banks_' . strtolower( $this->country ) . '_' . $this->environment;
        $cached    = get_transient( $cache_key );
        if ( is_array( $cached ) && ! empty( $cached ) ) {
            return $cached;
        }

        try {
            $result = $this->perform_request( 'GET', "/{$this->merchant_id}/pse/banks", [], [], false );
            if ( ! empty( $result ) && is_array( $result ) ) {
                set_transient( $cache_key, $result, 6 * HOUR_IN_SECONDS );
                return $result;
            }
        } catch ( \Throwable $e ) {
            // Silencioso — retornar lista vacía
        }

        return [];
    }

    public function health_check(): array {
        $start = microtime( true );

        try {
            $response = $this->perform_request(
                'GET',
                "/{$this->merchant_id}/charges",
                [],
                [],
                false
            );
            $latency = (int) round( ( microtime( true ) - $start ) * 1000 );

            return [
                'status'     => 'ok',
                'message'    => 'Openpay conectado correctamente',
                'latency_ms' => $latency,
                'country'    => $this->country,
            ];
        } catch ( \Throwable $e ) {
            return [
                'status'  => 'error',
                'message' => esc_html( 'Error conectando a Openpay: ' . $e->getMessage() ), // EXCMSG-FIX (AUDIT-EXCMSG-API-001, P1)
            ];
        }
    }


    /**
     * Crea un desembolso (payout) a la cuenta bancaria de un vendedor.
     *
     * Openpay soporta payouts a cuentas CLABE (MX) y cuentas bancarias CO.
     * Endpoint: POST /{merchant_id}/payouts
     *
     * @param float  $amount         Monto a desembolsar.
     * @param string $bank_account   Número de cuenta / CLABE del vendedor.
     * @param string $bank_code      Código del banco (CO: NIT banco, MX: no requerido para CLABE).
     * @param string $holder_name    Nombre del titular de la cuenta.
     * @param string $description    Descripción del pago.
     * @param string $order_id       Referencia interna (payout_id).
     * @return array{id: string, status: string, amount: float}
     * @throws \RuntimeException Si el desembolso falla.
     */
    public function create_disbursement(
        float  $amount,
        string $bank_account,
        string $bank_code,
        string $holder_name,
        string $description,
        string $order_id
    ): array {
        // INTEGRATIONS-AUDIT P1 FIX: validate amount, bank_account, bank_code.
        if ( ! is_finite( $amount ) || $amount <= 0 ) {
            throw new \InvalidArgumentException( '[openpay] Monto inválido para desembolso.' );
        }
        $bank_account_safe = preg_replace( '/\D/', '', $bank_account );
        $bank_code_safe    = preg_replace( '/\D/', '', $bank_code );
        // CLABE (MX) = 18 digits, account (CO) = 11-17 digits.
        if ( strlen( $bank_account_safe ) < 8 || strlen( $bank_account_safe ) > 20 ) {
            throw new \InvalidArgumentException( '[openpay] Cuenta bancaria inválida.' );
        }
        if ( strlen( $bank_code_safe ) < 2 || strlen( $bank_code_safe ) > 5 ) {
            throw new \InvalidArgumentException( '[openpay] Código de banco inválido.' );
        }
        $order_id_safe = sanitize_text_field( $order_id );

        $currency = $this->country === 'MX' ? 'MXN' : 'COP';

        $payload = [
            'method'      => 'bank_account',
            'amount'      => $this->format_amount( $amount ),
            'currency'    => $currency,
            'description' => substr( sanitize_text_field( $description ), 0, 250 ),
            'order_id'    => $order_id_safe,
            'bank_account' => [
                'clabe'        => $bank_account_safe,
                'bank_code'    => $bank_code_safe,
                'holder_name'  => sanitize_text_field( $holder_name ),
            ],
        ];

        // INTEGRATIONS-AUDIT P0 FIX: Idempotency-Key on payout.
        $response = $this->perform_request(
            'POST',
            "/" . rawurlencode( $this->merchant_id ) . "/payouts",
            $payload,
            [ 'Idempotency-Key' => 'ltms_payout_' . $order_id_safe ]
        );

        if ( empty( $response['id'] ) ) {
            throw new \RuntimeException(
                sprintf( 'Openpay disbursement falló para orden %s: %s',
                    $order_id,
                    $response['description'] ?? 'Error desconocido'
                )
            );
        }

        LTMS_Core_Logger::info(
            'OPENPAY_DISBURSEMENT',
            sprintf( 'Desembolso Openpay #%s — %s %s — vendedor: %s',
                $response['id'],
                $currency,
                $amount,
                $holder_name
            ),
            [ 'openpay_id' => $response['id'], 'order_id' => $order_id, 'amount' => $amount ]
        );

        return [
            'id'     => $response['id'],
            'status' => $response['status'] ?? 'in_progress',
            'amount' => (float) ( $response['amount'] ?? $amount ),
            'raw'    => $response,
        ];
    }

    /**
     * Alias para compatibilidad con WC_Payment_Gateway::process_payment().
     * Acepta array de parámetros y delega a create_charge().
     *
     * @param array $params [source_id, amount, description, customer, order_id, device_session_id].
     * @return array
     */
    public function charge( array $params ): array {
        return $this->create_charge(
            $params['source_id']          ?? '',
            (float) ( $params['amount']   ?? 0 ),
            $params['description']        ?? '',
            $params['customer']           ?? [],
            (string) ( $params['order_id'] ?? '' ),
            $params['device_session_id']  ?? '',
            true
        );
    }

    /**
     * Alias para compatibilidad con WC_Payment_Gateway::process_refund().
     *
     * @param string $charge_id   ID del cobro Openpay.
     * @param float  $amount      Monto a reembolsar (0 = total).
     * @param string $description Motivo.
     * @return array
     */
    public function refund( string $charge_id, float $amount = 0.0, string $description = '', string $operation_id = '' ): array {
        return $this->create_refund( $charge_id, $amount, $description, $operation_id );
    }

    /**
     * Sobrescribe perform_request para agregar autenticación HTTP Basic.
     *
     * @inheritDoc
     */
    public function perform_request(
        string $method,
        string $endpoint,
        array  $data    = [],
        array  $headers = [],
        bool   $retry   = true
    ): array {
        // Openpay usa HTTP Basic Auth: private_key como usuario, sin contraseña
        $auth_header = 'Basic ' . base64_encode( $this->private_key . ':' );
        $headers['Authorization'] = $auth_header;

        return parent::perform_request( $method, $endpoint, $data, $headers, $retry );
    }

    /**
     * Formatea el monto según los requisitos de Openpay.
     * Colombia: monto en pesos (sin decimales para COP). México: decimales.
     *
     * @param float $amount Monto.
     * @return float|int
     */
    private function format_amount( float $amount ): float|int {
        // INTEGRATIONS-AUDIT P1 FIX: guard against NaN/INF (caller should have
        // validated, but defense-in-depth). round(NAN) returns NAN which wp_json_encode
        // serializes as 0 → silent zero-peso charge.
        if ( ! is_finite( $amount ) ) {
            throw new \InvalidArgumentException( '[openpay] format_amount: monto no finito.' );
        }
        return $this->country === 'CO'
            ? (int) round( $amount ) // COP sin decimales
            : round( $amount, 2 );   // MXN con 2 decimales
    }
}
