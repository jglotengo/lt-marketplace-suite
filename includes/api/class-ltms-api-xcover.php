<?php
/**
 * LTMS API Client - XCover (Insurtech - Seguros de Productos)
 *
 * Integración con XCover para ofrecer seguros en el checkout:
 * - Consulta de opciones de seguro disponibles para un producto
 * - Creación de pólizas al momento de la compra
 * - Gestión de reclamaciones
 * - Cancelación y reembolso de pólizas
 *
 * @package    LTMS
 * @subpackage LTMS/includes/api
 * @version    1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Api_Xcover
 */
class LTMS_Api_XCover extends LTMS_Abstract_API_Client {

    const API_BASE_LIVE    = 'https://api.xcover.com/xcover';
    const API_BASE_SANDBOX = 'https://api.staging.xcover.com/xcover';

    /**
     * @var string Partner code de XCover.
     */
    private string $partner_code;

    /**
     * @var string API key de XCover.
     */
    private string $api_key;

    /**
     * Constructor.
     */
    public function __construct() {
        // AVE-ENV-01 (AVE-AUDIT 2026-11-27): mismo hardening que Aveonline —
        // entorno vía LTMS_Core_Config::is_production() (patrón canónico
        // AUDIT-API-ADDI-001; constante global directa = fatal latente para
        // loaders externos sin la constante).
        $this->api_url     = LTMS_Core_Config::is_production() ? self::API_BASE_LIVE : self::API_BASE_SANDBOX;
        $this->partner_code = LTMS_Core_Config::get( 'ltms_xcover_partner_code', '' );
        $this->api_key      = LTMS_Core_Security::maybe_decrypt( LTMS_Core_Config::get( 'ltms_xcover_api_key', '' ) );
        // INTEGRATIONS-AUDIT P1 FIX: set provider_slug so log_api_call() writes
        // provider='xcover' in lt_api_logs (previously '' empty).
        $this->provider_slug = 'xcover';
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    public function get_provider_slug(): string {
        return 'xcover';
    }

    /**
     * Obtiene cotizaciones de seguro para un producto.
     *
     * @param array $product_data Datos del producto a asegurar.
     * @return array Lista de opciones de cobertura con precios.
     */
    public function get_quotes( array $product_data ): array {
        // INTEGRATIONS-AUDIT P1 FIX: validate partner_code format to prevent
        // path traversal via /partners/{code}/quotes/.
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $this->partner_code ) ) {
            return [];
        }
        // AUDIT-API-XCOVER-001 (Ciclo 1.4 P1): validar price numérico positivo
        // antes de construir el payload. Antes el cast (float) silenciaba un
        // string como "1e308" o un valor negativo → cotización con valor
        // absurdo en checkout. Si product_data['price'] falta o es inválido,
        // retornar [] para no propagar la cotización inválida al caller.
        $price = $product_data['price'] ?? null;
        if ( ! is_numeric( $price ) || (float) $price < 0 || ! is_finite( (float) $price ) ) {
            return [];
        }
        $payload = [
            'partner_code' => $this->partner_code,
            'request'      => [[
                'policyType'     => $product_data['insurance_type'] ?? 'product_protection',
                'productName'    => $product_data['name'] ?? '',
                'productPrice'   => [
                    'amount'   => (float) $price,
                    'currency' => $product_data['currency'] ?? 'COP',
                ],
                'productCategory' => $product_data['category'] ?? 'general',
                'country'         => LTMS_Core_Config::get_country(),
                'policyEndDate'   => gmdate( 'Y-m-d', strtotime( '+1 year' ) ),
            ]],
        ];

        // INTEGRATIONS-AUDIT P1 FIX: idempotency key on get_quotes to prevent
        // duplicate quote creation on 5xx retry.
        $idem_key = 'ltms_quote_' . substr( md5( wp_json_encode( $payload ) ), 0, 32 );
        $response = $this->perform_request(
            'POST',
            '/partners/' . rawurlencode( $this->partner_code ) . '/quotes/',
            $payload,
            [ 'Idempotency-Key' => $idem_key ]
        );

        return $response['quotes'] ?? [];
    }

    /**
     * Crea una póliza al confirmar la compra.
     *
     * @param string $quote_id    ID de la cotización seleccionada.
     * @param array  $policy_data Datos del asegurado y cobertura.
     * @return array{success: bool, policy_id: string, policy_number: string}
     */
    public function create_policy( string $quote_id, array $policy_data ): array {
        $payload = [
            'quote_id'   => $quote_id,
            'holder'     => [
                'first_name'   => $policy_data['first_name'] ?? '',
                'last_name'    => $policy_data['last_name'] ?? '',
                'email'        => $policy_data['email'] ?? '',
                'phone'        => LTMS_Utils::format_phone_e164( $policy_data['phone'] ?? '' ),
                'country'      => LTMS_Core_Config::get_country(),
            ],
            'order_id'   => $policy_data['order_id'] ?? '',
            'purchase_date' => LTMS_Utils::now_utc(),
        ];

        // API-BUG-9 FIX: deterministic Idempotency-Key on POST prevents duplicate
        // policy creation if the abstract client retries after a 5xx whose response
        // was lost. The key is scoped to (operation, order_id) — same order retried
        // → same key → XCover dedupes the second request server-side.
        $entity_id       = $policy_data['order_id'] ?? $quote_id;
        $idempotency_key = 'ltms_policy_order_' . $entity_id;

        $response = $this->perform_request(
            'POST',
            '/partners/' . rawurlencode( $this->partner_code ) . '/policies/',
            $payload,
            [ 'Idempotency-Key' => $idempotency_key ]
        );

        return [
            'success'       => isset( $response['id'] ),
            'policy_id'     => $response['id'] ?? '',
            'policy_number' => $response['policyNumber'] ?? '',
            'certificate_url' => $response['certificateUrl'] ?? '',
        ];
    }

    /**
     * Consulta el estado de una póliza.
     *
     * @param string $policy_id ID de la póliza.
     * @return array
     */
    public function get_policy( string $policy_id ): array {
        // v2.9.121 INSURANCE-AUDIT P1-1 FIX: validate policy_id format.
        if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,128}$/', $policy_id ) ) {
            return [];
        }
        return $this->perform_request( 'GET', '/partners/' . $this->partner_code . '/policies/' . $policy_id . '/' );
    }

    /**
     * Cancela una póliza (dentro del período de desistimiento).
     *
     * @param string $policy_id ID de la póliza.
     * @param string $reason    Motivo de cancelación.
     * @return array{success: bool, refund_amount: float}
     */
    public function cancel_policy( string $policy_id, string $reason ): array {
        // v2.9.121 INSURANCE-AUDIT P1-2 FIX: validate policy_id format.
        // Before, $policy_id was used directly in the URL path without validation
        // — path traversal characters could access unintended API endpoints.
        if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,128}$/', $policy_id ) ) {
            return [
                'success'       => false,
                'refund_amount' => 0.0,
            ];
        }

        $payload  = [ 'reason' => sanitize_text_field( $reason ) ];
        $response = $this->perform_request(
            'DELETE',
            '/partners/' . rawurlencode( $this->partner_code ) . '/policies/' . $policy_id . '/',
            $payload,
            // INTEGRATIONS-AUDIT P1 FIX: idempotency on cancel — repeated
            // cancellation requests must be deduped by XCover.
            [ 'Idempotency-Key' => 'ltms_cancel_policy_' . $policy_id ]
        );

        return [
            'success'       => isset( $response['refundAmount'] ),
            'refund_amount' => (float) ( $response['refundAmount']['amount'] ?? 0 ),
        ];
    }

    /**
     * Files an insurance claim against an existing policy.
     *
     * CICLO19-P1-XP-048 FIX: el listener LTMS_XCover_Policy_Listener::on_file_claim
     * invoca este metodo cuando ConsumerProtection::maybe_trigger_insurance_claim
     * dispara el action ltms_xcover_file_claim (disputas damaged/lost). Antes
     * no existia — el listener caia en warning XCOVER_CLAIM_METHOD_MISSING y el
     * claim nunca se fileaba en XCover (feature incompleto end-to-end).
     *
     * @param array $claim_data {
     *     @type string $policy_id      XCover policy ID.
     *     @type string $reason         Motivo del claim (damaged|lost|...).
     *     @type string $description    Texto descriptivo del incidente.
     *     @type string $incident_date   Fecha UTC Y-m-d H:i:s.
     *     @type float  $amount         Monto reclamado.
     *     @type string $currency       ISO 4217 (COP).
     *     @type string $idempotency_key Clave dedup proveida por el listener.
     * }
     * @return array{success: bool, claim_id: string, claim_number: string}
     */
    public function file_claim( array $claim_data ): array {
        $policy_id = $claim_data['policy_id'] ?? '';

        // INTEGRATIONS-AUDIT P1 FIX / CICLO19-P1-XP-048: validar policy_id
        // antes de construir URL path (mismo patron que cancel_policy/get_policy).
        if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,128}$/', $policy_id ) ) {
            return [
                'success' => false,
                'claim_id'   => '',
                'claim_number' => '',
            ];
        }

        $payload = [
            'reason'         => sanitize_text_field( $claim_data['reason'] ?? '' ),
            'description'    => sanitize_textarea_field( $claim_data['description'] ?? '' ),
            'incidentDate'   => $claim_data['incident_date'] ?? LTMS_Utils::now_utc(),
            'amount'         => [
                'amount'   => (float) ( $claim_data['amount'] ?? 0 ),
                'currency' => $claim_data['currency'] ?? LTMS_Core_Config::get_currency(),
            ],
        ];

        // Idempotency-Key: priorizar la proveida por el listener
        // (ltms_claim_dispute_{D}_order_{O}) — dedupe server-side en 5xx retry.
        $idem_key = $claim_data['idempotency_key'] ?? 'ltms_claim_policy_' . $policy_id;

        $response = $this->perform_request(
            'POST',
            '/partners/' . rawurlencode( $this->partner_code ) . '/policies/' . $policy_id . '/claims/',
            $payload,
            [ 'Idempotency-Key' => $idem_key ]
        );

        return [
            'success'       => isset( $response['id'] ),
            'claim_id'       => $response['id'] ?? '',
            'claim_number'   => $response['claimNumber'] ?? '',
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function health_check(): array {
        try {
            // INTEGRATIONS-AUDIT P1 FIX: validate partner_code before URL build.
            if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $this->partner_code ) ) {
                return [
                    'status'  => 'error',
                    'message' => '[xcover] partner_code inválido.',
                ];
            }
            $response = $this->perform_request( 'GET', '/partners/' . rawurlencode( $this->partner_code ) . '/' );
            return [
                'status'  => isset( $response['partnerCode'] ) ? 'ok' : 'error',
                'message' => 'XCover API conectado',
            ];
        } catch ( \Throwable $e ) {
            return [ 'status' => 'error', 'message' => esc_html( $e->getMessage() ) ]; // EXCMSG-FIX (AUDIT-EXCMSG-API-001, P1)
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function get_default_headers(): array {
        return array_merge( parent::get_default_headers(), [
            'Authorization' => 'ApiKey ' . $this->partner_code . ':' . $this->api_key,
        ]);
    }
}
