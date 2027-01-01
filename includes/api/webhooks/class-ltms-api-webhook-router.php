<?php
/**
 * LTMS API Webhook Router
 *
 * Registra el endpoint REST genérico de webhooks y despacha las
 * peticiones entrantes al handler específico según el proveedor.
 *
 * Endpoint: POST /wp-json/ltms/v1/webhooks/{provider}
 * Providers soportados: addi, openpay, siigo, aveonline, zapsign, alegra,
 * stripe, uber-direct, uber-refund
 *
 * Stripe y Uber Direct además registran rutas dedicadas propias (alias): el
 * mapa de este router es la fuente de despacho canónica porque su regex
 * genérico matchea ANTES (ver WH-AUDIT-001 FIX en $handlers).
 *
 * @package    LTMS
 * @subpackage LTMS/includes/api/webhooks
 * @version    1.7.3
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Api_Webhook_Router
 */
final class LTMS_Api_Webhook_Router {

    /**
     * Mapa provider → clase handler.
     *
     * @var array<string,string>
     */
    private static array $handlers = [
        'addi'        => 'LTMS_Addi_Webhook_Handler',
        'openpay'     => 'LTMS_Openpay_Webhook_Handler',
        'siigo'       => 'LTMS_Siigo_Webhook_Handler',
        'aveonline'   => 'LTMS_Aveonline_Webhook_Handler',
        'zapsign'     => 'LTMS_Zapsign_Webhook_Handler',
        'alegra'      => 'LTMS_Alegra_Webhook_Handler',
        // WH-AUDIT-001 FIX (AUDIT-WEBHOOKS-PAGOS-2026-12-28, P1): el regex
        // genérico de este router se registra ANTES que las rutas dedicadas de
        // cada handler (orden en LTMS_Kernel::boot_api_integrations()) y WP
        // REST despacha al PRIMER patrón que matchea (WP_REST_Server
        // ::find_handler_for_request itera los endpoints en orden de registro,
        // sin sort por especificidad). Sin estas entradas, POST /webhooks/stripe
        // y /webhooks/uber-direct matcheaban ESTA ruta, caían en "Unknown
        // provider" y respondían 404 SIN log — verificado en producción
        // (2026-12-28: HTTP 404 y cero filas en lt_webhook_logs para ambos).
        // Stripe es gateway de pago (payment_intent.succeeded) y Uber Direct
        // dispara ltms_shipping_delivered (liberación de holds): un 404
        // silencioso perdía confirmaciones de pago y retenciones de fondos.
        // Las rutas dedicadas de ambos handlers siguen registradas como alias;
        // ambas vías despachan al mismo handle().
        'stripe'      => 'LTMS_Stripe_Webhook_Handler',
        'uber-direct' => 'LTMS_Uber_Direct_Webhook_Handler',
        // UBR-004 FIX (verificación prod 2027-01-01, P1): UBR-003 registró la
        // ruta dedicada '/webhooks/uber-refund' pero el regex genérico de este
        // router matchea ANTES (misma mecánica WH-AUDIT-001) y 'uber-refund'
        // no estaba en el mapa → POST /webhooks/uber-refund respondía
        // 404 "Unknown provider" (verificado en producción: HTTP 404). El
        // handler del refund no es handle() sino handle_refund_request() —
        // ver $handler_methods.
        'uber-refund' => 'LTMS_Uber_Direct_Webhook_Handler',
    ];

    /**
     * Método handler por provider cuando no es handle().
     *
     * @var array<string,string>
     */
    private static array $handler_methods = [
        'uber-refund' => 'handle_refund_request',
    ];

    /**
     * Registra la ruta REST genérica.
     *
     * @return void
     */
    public static function init(): void {
        add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
    }

    /**
     * Registra el endpoint de webhooks.
     *
     * @return void
     */
    public static function register_route(): void {
        register_rest_route( 'ltms/v1', '/webhooks/(?P<provider>[a-z0-9_\-]+)', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'dispatch' ],
            // SEC-H3: autenticación delegada a cada handler (HMAC/token propio de cada proveedor)
            'permission_callback' => '__return_true',
            'args'                => [
                'provider' => [
                    'validate_callback' => fn( $v ) => preg_match( '/^[a-z0-9_\-]+$/', $v ),
                    'sanitize_callback' => 'sanitize_key',
                ],
            ],
        ] );
    }

    /**
     * Despacha la petición al handler correspondiente.
     *
     * @param WP_REST_Request $request Petición REST entrante.
     * @return WP_REST_Response
     */
    public static function dispatch( WP_REST_Request $request ): WP_REST_Response {
        $provider = sanitize_key( $request->get_param( 'provider' ) );

        if ( ! isset( self::$handlers[ $provider ] ) ) {
            // WH-AUDIT-001 FIX: los providers desconocidos no dejaban rastro
            // (ni log ni lt_webhook_logs) — un gap de routing era invisible
            // hasta que un proveedor real reportaba eventos perdidos. Se
            // registra warning con dedup por IP/minuto para no inundar el
            // error_log ante floods al endpoint (el rate limit per-IP vive en
            // cada handler, no a nivel de router).
            $dedup_key = 'ltms_wh_unknown_' . md5( self::client_ip() );
            if ( ! get_transient( $dedup_key ) ) {
                set_transient( $dedup_key, 1, MINUTE_IN_SECONDS );
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::warning(
                        'WEBHOOK_UNKNOWN_PROVIDER',
                        sprintf(
                            'Webhook para provider desconocido "%s" rechazado con 404 (posible recon o gap de routing).',
                            $provider
                        )
                    );
                }
            }
            return new WP_REST_Response( [ 'error' => 'Unknown provider' ], 404 );
        }

        $class  = self::$handlers[ $provider ];
        // UBR-004 FIX: resolve el método específico del handler — los providers
        // despachan por handle() salvo entrada en $handler_methods.
        $method = self::$handler_methods[ $provider ] ?? 'handle';

        if ( ! class_exists( $class ) || ! method_exists( $class, $method ) ) {
            return new WP_REST_Response( [ 'error' => 'Handler unavailable' ], 503 );
        }

        // Registrar recepción antes de procesar
        self::log_incoming( $provider, $request );

        try {
            return $class::$method( $request );
        } catch ( \Throwable $e ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::error(
                    'WEBHOOK_DISPATCH_ERROR',
                    sprintf( 'Error procesando webhook de %s: %s', $provider, $e->getMessage() )
                );
            }
            return new WP_REST_Response( [ 'error' => 'Internal error' ], 500 );
        }
    }

    /**
     * Registra el webhook entrante en la tabla de logs.
     *
     * @param string          $provider Proveedor.
     * @param WP_REST_Request $request  Petición.
     * @return void
     */
    private static function log_incoming( string $provider, WP_REST_Request $request ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_webhook_logs';
        if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
            return;
        }
        // CICLO25-P2-AD-GAP-004 FIX: delegar resolucion de IP a get_client_ip_safe()
        // (consistencia con handlers). Antes usaba $_SERVER['REMOTE_ADDR'] directo,
        // que ofrece la IP del proxy (no del cliente real) cuando hay reverse proxy
        // — inutil para forensic/audit tras un webhook malicioso desde un cliente
        // real escondido detras del proxy. get_client_ip_safe() valida trusted
        // proxies y resuelve el X-Forwarded-For solo si REMOTE_ADDR es un proxy
        // confiable declarado en ltms_trusted_proxies.
        $ip_address = class_exists( 'LTMS_Core_Security' )
            ? LTMS_Core_Security::get_client_ip_safe()
            : sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->insert( $table, [
            'provider'   => $provider,
            'event_type' => sanitize_text_field( $request->get_header( 'x-event-type' ) ?: 'unknown' ),
            'payload'    => wp_json_encode( $request->get_params() ),
            'ip_address' => $ip_address,
            'status'     => 'received',
            'created_at' => gmdate( 'Y-m-d H:i:s' ),
        ], [ '%s', '%s', '%s', '%s', '%s', '%s' ] );
    }

    /**
     * Resuelve la IP del cliente (patrón transversal C25: delegar a
     * Core_Security para respetar ltms_trusted_proxies). Usada por el dedup
     * del log de providers desconocidos.
     *
     * @return string
     */
    private static function client_ip(): string {
        if ( class_exists( 'LTMS_Core_Security' ) ) {
            return LTMS_Core_Security::get_client_ip_safe();
        }
        return sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' );
    }

    /** Prevenir instanciación */
    private function __construct() {}
}
