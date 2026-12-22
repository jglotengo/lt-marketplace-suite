<?php
/**
 * LTMS API Client - TPTC (Red de Afiliados / MLM Network)
 *
 * Integración con TPTC para sincronización de la red MLM:
 * - Registro de nuevos afiliados en la red TPTC
 * - Sincronización de ventas para cálculo de puntos/comisiones
 * - Consulta de estado de afiliados
 * - Reporte de volumen de puntos por período
 *
 * @package    LTMS
 * @subpackage LTMS/includes/api
 * @version    1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Api_Tptc
 */
class LTMS_Api_TPTC extends LTMS_Abstract_API_Client {

    const API_BASE_LIVE    = 'https://api.tptc.com.co/v2';
    const API_BASE_SANDBOX = 'https://sandbox.api.tptc.com.co/v2';

    /**
     * @var string API key de TPTC.
     */
    private string $api_key;

    /**
     * @var string ID del programa de afiliados en TPTC.
     */
    private string $program_id;

    /**
     * Constructor.
     */
    public function __construct() {
        // AVE-ENV-01 (AVE-AUDIT 2026-11-27): mismo hardening que Aveonline —
        // entorno vía LTMS_Core_Config::is_production() (patrón canónico
        // AUDIT-API-ADDI-001; constante global directa = fatal latente para
        // loaders externos sin la constante).
        $this->api_url   = LTMS_Core_Config::is_production() ? self::API_BASE_LIVE : self::API_BASE_SANDBOX;
        $this->api_key    = LTMS_Core_Security::maybe_decrypt( LTMS_Core_Config::get( 'ltms_tptc_api_key', '' ) );
        $this->program_id = LTMS_Core_Config::get( 'ltms_tptc_program_id', '' );
        // INTEGRATIONS-AUDIT P1 FIX: set provider_slug so log_api_call() writes
        // provider='tptc' in lt_api_logs (previously '' empty).
        $this->provider_slug = 'tptc';
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    public function get_provider_slug(): string {
        return 'tptc';
    }

    /**
     * Registra un nuevo afiliado en la red TPTC.
     *
     * @param array $affiliate_data Datos del afiliado.
     * @return array{success: bool, affiliate_id: string, referral_code: string, message: string}
     */
    public function register_affiliate( array $affiliate_data ): array {
        $payload = [
            'program_id'   => $this->program_id,
            'external_id'  => 'ltms_' . $affiliate_data['vendor_id'],
            'first_name'   => $affiliate_data['first_name'] ?? '',
            'last_name'    => $affiliate_data['last_name'] ?? '',
            'email'        => $affiliate_data['email'] ?? '',
            'phone'        => LTMS_Utils::format_phone_e164( $affiliate_data['phone'] ?? '' ),
            'document'     => $affiliate_data['document'] ?? '',
            'document_type' => $affiliate_data['document_type'] ?? 'CC',
            'sponsor_code' => $affiliate_data['sponsor_code'] ?? '',
            'country'      => LTMS_Core_Config::get_country(),
        ];

        $response = $this->perform_request( 'POST', '/affiliates', $payload, [
            // INTEGRATIONS-AUDIT P1 FIX: idempotency on register_affiliate —
            // duplicate affiliate records are a financial impact.
            'Idempotency-Key' => 'ltms_register_' . substr( md5( (string) ( $affiliate_data['vendor_id'] ?? '' ) ), 0, 32 ),
        ] );

        if ( ! empty( $response['affiliate_id'] ) ) {
            // Guardar IDs de TPTC en el perfil del vendedor
            update_user_meta( $affiliate_data['vendor_id'], 'ltms_tptc_affiliate_id', $response['affiliate_id'] );
            // TPTC-E2E-005 FIX (AUDIT-TPTC-E2E-2026-12-22) P2: el referral_code
            // LOCAL (ltms_referral_code) lo genera LTMS_Affiliates y es la clave
            // del árbol MLM local + coupon attribution. El código que devuelve
            // TPTC pertenece a OTRA red (TPTC S.A.S.) y además venía con default
            // '' — un vendor sin código TPTC borraba su código local, rompiendo
            // get_vendor_by_code() (referidos futuros + atribución de cupones).
            // Se persiste en meta separada; el código local no se toca.
            if ( ! empty( $response['referral_code'] ) ) {
                update_user_meta( $affiliate_data['vendor_id'], 'ltms_tptc_referral_code', (string) $response['referral_code'] );
            }
        }

        return [
            'success'       => ! empty( $response['affiliate_id'] ),
            'affiliate_id'  => $response['affiliate_id'] ?? '',
            'referral_code' => $response['referral_code'] ?? '',
            // TPTC-E2E-001 (cont.): el caller (LTMS_Affiliates) necesita el
            // detalle del fallo de negocio para el log crítico de diagnóstico.
            'message'       => (string) ( $response['message'] ?? '' ),
        ];
    }

    /**
     * Sincroniza una venta realizada con TPTC para acreditación de puntos.
     *
     * @param array $sale_data Datos de la venta.
     * @return array{success: bool, points_credited: int}
     */
    public function sync_sale( array $sale_data ): array {
        $affiliate_id = get_user_meta( $sale_data['vendor_id'], 'ltms_tptc_affiliate_id', true );
        if ( ! $affiliate_id ) {
            return [ 'success' => false, 'points_credited' => 0, 'message' => 'Afiliado no registrado en TPTC' ];
        }

        $payload = [
            'program_id'   => $this->program_id,
            'affiliate_id' => $affiliate_id,
            'external_order_id' => 'ltms_order_' . $sale_data['order_id'],
            'amount'       => (float) $sale_data['amount'],
            'currency'     => $sale_data['currency'] ?? 'COP',
            'sale_date'    => $sale_data['sale_date'] ?? LTMS_Utils::now_utc(),
            'product_type' => $sale_data['product_type'] ?? 'physical',
        ];

        $response = $this->perform_request( 'POST', '/sales', $payload, [
            // INTEGRATIONS-AUDIT P1 FIX: idempotency on sync_sale — duplicate
            // point crediting is direct financial impact.
            'Idempotency-Key' => 'ltms_sale_' . substr( md5( (string) $sale_data['order_id'] ), 0, 32 ),
        ] );

        return [
            'success'         => isset( $response['transaction_id'] ),
            'points_credited' => (int) ( $response['points_credited'] ?? 0 ),
            'transaction_id'  => $response['transaction_id'] ?? '',
        ];
    }

    /**
     * Revierte una venta previamente sincronizada cuando el pedido es reembolsado.
     *
     * TPTC-BUG-2 FIX (regresión de LS-BUG-6 / Task 53-C): el método fue
     * documentado como añadido en Task 53-C pero no existía en el código actual.
     * Sin este método, reembolsar un pedido WC dejaba la venta activa en TPTC,
     * produciendo inconsistencia contable/compliance permanente.
     *
     * @param array $reversal_data {
     *     @type int    $vendor_id      ID del vendedor en LTMS.
     *     @type int    $order_id       ID del pedido WC.
     *     @type float  $amount         Monto a revertir.
     *     @type string $currency       Moneda (default COP).
     *     @type string $reason         Motivo de la reversión.
     *     @type string $reversal_date  Fecha ISO-8601 (default now UTC).
     * }
     * @return array{success: bool, points_reversed: int, transaction_id: string}
     */
    public function reverse_sale( array $reversal_data ): array {
        $affiliate_id = get_user_meta( $reversal_data['vendor_id'], 'ltms_tptc_affiliate_id', true );
        if ( ! $affiliate_id ) {
            return [
                'success'          => false,
                'points_reversed'  => 0,
                'transaction_id'   => '',
                'message'          => 'Afiliado no registrado en TPTC',
            ];
        }

        $payload = [
            'program_id'        => $this->program_id,
            'affiliate_id'      => $affiliate_id,
            'external_order_id' => 'ltms_order_' . $reversal_data['order_id'],
            'amount'            => (float) ( $reversal_data['amount'] ?? 0 ),
            'currency'          => $reversal_data['currency'] ?? 'COP',
            'reason'            => $reversal_data['reason'] ?? 'order_refunded',
            'reversal_date'     => $reversal_data['reversal_date'] ?? LTMS_Utils::now_utc(),
        ];

        $response = $this->perform_request( 'POST', '/sales/reverse', $payload, [
            // INTEGRATIONS-AUDIT P1 FIX: idempotency on reverse_sale.
            'Idempotency-Key' => 'ltms_reverse_' . substr( md5( (string) $reversal_data['order_id'] ), 0, 32 ),
        ] );

        return [
            'success'          => isset( $response['transaction_id'] ) || ( ( $response['reversed'] ?? false ) === true ),
            'points_reversed'  => (int) ( $response['points_reversed'] ?? $response['points_credited'] ?? 0 ),
            'transaction_id'   => $response['transaction_id'] ?? '',
        ];
    }

    /**
     * Consulta el estado y balance de puntos de un afiliado.
     *
     * @param int $vendor_id ID del vendedor en LTMS.
     * @return array{status: string, points: int, rank: string}
     */
    public function get_affiliate_status( int $vendor_id ): array {
        $affiliate_id = get_user_meta( $vendor_id, 'ltms_tptc_affiliate_id', true );
        if ( ! $affiliate_id ) {
            return [ 'status' => 'not_registered', 'points' => 0, 'rank' => '' ];
        }
        // INTEGRATIONS-AUDIT P1 FIX: validate affiliate_id format before URL build.
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $affiliate_id ) ) {
            return [ 'status' => 'error', 'points' => 0, 'rank' => '', 'error' => '[tptc] affiliate_id inválido.' ];
        }

        $response = $this->perform_request( 'GET', '/affiliates/' . rawurlencode( $affiliate_id ) . '/status' );

        return [
            'status' => $response['status'] ?? 'unknown',
            'points' => (int) ( $response['points_balance'] ?? 0 ),
            'rank'   => $response['current_rank'] ?? '',
            'downline_count' => (int) ( $response['downline_count'] ?? 0 ),
        ];
    }

    /**
     * Obtiene el reporte de volumen de un afiliado por período.
     *
     * @param int    $vendor_id  ID del vendedor.
     * @param string $period     Período (YYYY-MM o YYYY-QN).
     * @return array
     */
    public function get_volume_report( int $vendor_id, string $period ): array {
        $affiliate_id = get_user_meta( $vendor_id, 'ltms_tptc_affiliate_id', true );
        if ( ! $affiliate_id ) {
            return [];
        }
        // INTEGRATIONS-AUDIT P1 FIX: validate affiliate_id + period format.
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $affiliate_id ) ) {
            return [];
        }
        // Period must be YYYY-MM (monthly) or YYYY-QN (quarterly).
        if ( ! preg_match( '/^\\d{4}-(0[1-9]|1[0-2]|Q[1-4])$/', $period ) ) {
            return [];
        }

        return $this->perform_request( 'GET', '/affiliates/' . rawurlencode( $affiliate_id ) . '/volume/' . rawurlencode( $period ) );
    }

    /**
     * {@inheritdoc}
     */
    public function health_check(): array {
        try {
            $response = $this->perform_request( 'GET', '/health' );
            return [
                'status'  => ( $response['status'] ?? '' ) === 'ok' ? 'ok' : 'error',
                'message' => 'TPTC API conectado',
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
            'X-Api-Key' => $this->api_key,
        ]);
    }
}
