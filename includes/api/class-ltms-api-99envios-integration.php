<?php
/**
 * LTMS API Client — 99Envios Integration API (integration.99envios.app).
 *
 * AVW-004 (AUDIT-SHIPPING-AVE-2026-12-28/30): integración completa con la
 * API de integración de 99Envios para generación de guías (`preenvio`),
 * PDF de etiqueta y tracking por novedades. Complementa el client B2B
 * existente (api.99envios.co, solo cotización + team management).
 *
 * Auth: JWT Bearer — POST /api/integration/v1/login con email + password →
 * token que se cachea en transient (TTL 11h, renovación transparente).
 *
 * DANE: el campo `idLocalidad` del preenvío exige el código DANE de 8
 * dígitos del destinatario. Se resuelve con: meta del pedido → config por
 * ciudad → fallback Bogotá (11001000).
 *
 * Docs: https://integration.99envios.app/api-docs
 *
 * @package LTMS
 * @since   2.9.456
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Api_99Envios_Integration {

    private const API_BASE  = 'https://integration.99envios.app';
    private const TOKEN_TTL = 39600; // 11 horas.

    private string $email    = '';
    private string $password = '';
    private string $base_url;

    public function __construct() {
        $this->base_url  = self::API_BASE;
        $email_raw       = LTMS_Core_Config::get( 'ltms_99envios_integration_email', '' );
        $pass_raw        = LTMS_Core_Config::get( 'ltms_99envios_integration_password', '' );
        $this->email     = (string) $email_raw;
        $this->password  = class_exists( 'LTMS_Core_Security' )
            ? LTMS_Core_Security::maybe_decrypt( (string) $pass_raw )
            : (string) $pass_raw;
    }

    // ── Autenticación ─────────────────────────────────────────────────────

    /**
     * Obtiene el token JWT, usando el cache de transient si está vigente.
     *
     * @return string Token JWT.
     * @throws \RuntimeException Si el login falla o las credenciales están vacías.
     */
    private function get_token(): string {
        $cached = get_transient( 'ltms_99envios_integration_jwt' );
        if ( ! empty( $cached ) ) {
            return (string) $cached;
        }

        if ( $this->email === '' || $this->password === '' ) {
            throw new \RuntimeException( '99Envios Integration: email o contraseña no configurados.' );
        }

        $response = $this->post( '/api/integration/v1/login', [
            'email'    => $this->email,
            'password' => $this->password,
        ] );

        $token = (string) ( $response['token'] ?? '' );
        if ( $token === '' ) {
            throw new \RuntimeException( '99Envios Integration: login no devolvió token.' );
        }

        set_transient( 'ltms_99envios_integration_jwt', $token, self::TOKEN_TTL );
        return $token;
    }

    /**
     * Invalida el token cacheado (para re-login tras un 401).
     */
    private function invalidate_token(): void {
        delete_transient( 'ltms_99envios_integration_jwt' );
    }

    // ── Generación de guía (preenvío) ────────────────────────────────────

    /**
     * Genera una guía de envío (preenvío) en 99Envios.
     *
     * AVW-004: el endpoint requiere código DANE de 8 dígitos del
     * destinatario. Resolución: config ltms_99envios_dane_mapping (JSON
     * {ciudad_lower: dane_code}) → fallback Bogotá 11001000.
     *
     * @param array $data {
     *     @type int    $order_id         ID del pedido WC.
     *     @type string $carrier          Nombre de la transportadora (ej: interrapidisimo).
     *     @type float  $weight_kg        Peso en kg.
     *     @type float  $length_cm        Largo en cm.
     *     @type float  $width_cm         Ancho en cm.
     *     @type float  $height_cm        Alto en cm.
     *     @type string $contents         diceContener.
     *     @type float  $declared_value   valorDeclarado.
     *     @type bool   $contraentrega    AplicaContrapago.
     *     @type string $dest_name        Nombre del destinatario.
     *     @type string $dest_last_name   Primer apellido.
     *     @type string $dest_doc_type    Tipo de documento (CC, CE, NIT...).
     *     @type string $dest_doc_number  Número de documento.
     *     @type string $dest_phone       Teléfono.
     *     @type string $dest_address     Dirección.
     *     @type string $dest_city        Ciudad (nombre).
     *     @type string $dest_email       Email.
     * }
     * @return array Respuesta cruda del preenvío (guía, PDF URL, etc.).
     * @throws \RuntimeException Si la generación falla.
     */
    public function create_guide( array $data ): array {
        $token = $this->get_token();

        $payload = [
            'IdTipoEntrega'    => 1,
            'IdServicio'       => 1,
            'AplicaContrapago' => ! empty( $data['contraentrega'] ),
            'peso'             => max( 0.1, (float) ( $data['weight_kg'] ?? 1 ) ),
            'largo'            => max( 1, (float) ( $data['length_cm'] ?? 30 ) ),
            'ancho'            => max( 1, (float) ( $data['width_cm'] ?? 25 ) ),
            'alto'             => max( 1, (float) ( $data['height_cm'] ?? 15 ) ),
            'diceContener'     => (string) ( $data['contents'] ?? 'Productos LTMS' ),
            'valorDeclarado'   => max( 0, (float) ( $data['declared_value'] ?? 0 ) ),
            'Destinatario'     => [
                'tipoDocumento'    => (string) ( $data['dest_doc_type'] ?? 'CC' ),
                'numeroDocumento'  => (string) ( $data['dest_doc_number'] ?? '' ),
                'nombre'           => (string) ( $data['dest_name'] ?? '' ),
                'primerApellido'   => (string) ( $data['dest_last_name'] ?? '' ),
                'telefono'         => (string) ( $data['dest_phone'] ?? '' ),
                'direccion'        => (string) ( $data['dest_address'] ?? '' ),
                'idLocalidad'      => self::resolve_dane_code( (string) ( $data['dest_city'] ?? 'Bogotá' ) ),
                'correo'           => (string) ( $data['dest_email'] ?? '' ),
            ],
            'transportadora'   => [
                'pais'   => 'colombia',
                'nombre' => (string) ( $data['carrier'] ?? 'interrapidisimo' ),
            ],
            'origenCreacion'   => 1,
        ];

        $response = $this->post( '/api/integration/v1/preenvio', $payload, $token );

        return $response;
    }

    /**
     * Genera el PDF de una guía de transporte.
     *
     * @param string $guia       Número de guía.
     * @param int    $tipo_pdf   1 = sticker, 2 = normal (default).
     * @return string URL del PDF.
     * @throws \RuntimeException Si la generación falla.
     */
    public function get_pdf( string $guia, int $tipo_pdf = 2 ): string {
        $token = $this->get_token();
        $response = $this->post( "/api/integration/v1/pdf/{$tipo_pdf}", [
            'guia' => $guia,
        ], $token );

        return (string) ( $response['url'] ?? $response['ruta'] ?? '' );
    }

    // ── Tracking (novedades) ──────────────────────────────────────────────

    /**
     * Consulta las novedades de una sucursal (tracking).
     *
     * @param string $codigo_sucursal Código de la sucursal.
     * @return array Lista de novedades.
     * @throws \RuntimeException Si la consulta falla.
     */
    public function get_novedades( string $codigo_sucursal ): array {
        $token = $this->get_token();

        $response = $this->get( "/api/integration/sucursal/novedades/" . rawurlencode( $codigo_sucursal ), $token );

        return is_array( $response ) ? $response : [];
    }

    // ── DANE resolution ───────────────────────────────────────────────────

    /**
     * Resuelve el código DANE de 8 dígitos para una ciudad.
     *
     * Resolución: config ltms_99envios_dane_mapping (JSON) → fallback
     * ciudades principales → fallback Bogotá.
     *
     * @param string $city Nombre de la ciudad.
     * @return string Código DANE de 8 dígitos.
     */
    public static function resolve_dane_code( string $city ): string {
        $city_lower = strtolower( trim( $city ) );

        // 1. Config custom (JSON {ciudad: dane_code}).
        $mapping_raw = LTMS_Core_Config::get( 'ltms_99envios_dane_mapping', '' );
        if ( ! empty( $mapping_raw ) ) {
            $mapping = json_decode( (string) $mapping_raw, true );
            if ( is_array( $mapping ) && isset( $mapping[ $city_lower ] ) ) {
                return (string) $mapping[ $city_lower ];
            }
        }

        // 2. Ciudades principales de Colombia (hardcoded).
        $defaults = [
            'bogota'       => '11001000',
            'bogotá'       => '11001000',
            'medellin'     => '05001000',
            'medellín'     => '05001000',
            'cali'         => '76001000',
            'barranquilla' => '08001000',
            'cartagena'    => '13001000',
            'bucaramanga'  => '68001000',
            'pereira'      => '66001000',
            'manizales'    => '17001000',
            'cucuta'       => '54001000',
            'cúcuta'       => '54001000',
            'ibague'       => '73001000',
            'ibagué'       => '73001000',
            'villavicencio' => '50001000',
            'santa marta'  => '47001000',
            'neiva'        => '41001000',
            'armenia'      => '63001000',
            'popayan'      => '19001000',
            'popayán'      => '19001000',
            'tunja'        => '15001000',
            'florencia'    => '18001000',
            'sincelejo'    => '70001000',
            'valledupar'   => '20001000',
            'monteria'     => '23001000',
            'montería'     => '23001000',
            'pasto'        => '52001000',
            'quibdo'       => '27001000',
            'quibdó'       => '27001000',
            'rioacha'      => '44001000',
            'riohacha'     => '44001000',
            'yopal'        => '85001000',
            'mocoa'        => '86001000',
            'inirida'      => '94001000',
            'letricia'     => '97001000',
            'leticia'      => '97001000',
            'san jose'     => '91001000',
            'san josé'     => '91001000',
            'arauca'       => '81001000',
            'puerto carreño' => '99001000',
        ];

        if ( isset( $defaults[ $city_lower ] ) ) {
            return $defaults[ $city_lower ];
        }

        // 3. Fallback: Bogotá (el carrier ajusta la cobertura).
        return '11001000';
    }

    // ── HTTP helpers ──────────────────────────────────────────────────────

    /**
     * POST con JWT Bearer (sin token para login).
     *
     * @param string $path     Ruta relativa.
     * @param array  $payload  Body JSON.
     * @param string $token    JWT Bearer (vacío = sin auth).
     * @param bool   $retry    Si true, re-intenta tras invalidar token en 401.
     * @return array Respuesta decodificada.
     * @throws \RuntimeException Si la petición falla o el status code es >= 400.
     */
    private function post( string $path, array $payload, string $token = '', bool $retry = true ): array {
        $headers = [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ];
        if ( $token !== '' ) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $response = wp_remote_post( $this->base_url . $path, [
            'headers'   => $headers,
            'body'      => wp_json_encode( $payload ),
            'timeout'   => 30,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );

        return $this->handle_response( $response, $path, $payload, $token, $retry, 'POST' );
    }

    /**
     * GET con JWT Bearer.
     */
    private function get( string $path, string $token = '' ): array {
        $response = wp_remote_get( $this->base_url . $path, [
            'headers'   => [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ],
            'timeout'   => 30,
            'sslverify' => ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY ),
        ] );

        return $this->handle_response( $response, $path, [], $token, true, 'GET' );
    }

    /**
     * Procesa la respuesta HTTP: decodifica JSON, maneja 401 (re-login) y 4xx/5xx.
     *
     * @param \WP_Error|array $response    Respuesta de wp_remote_post/get.
     * @param string          $path        Ruta (para logs).
     * @param array           $payload     Body original (para retry).
     * @param string          $token       Token usado (para invalidar en 401).
     * @param bool            $retry       Si permitir retry tras 401.
     * @param string          $method      HTTP method (para retry).
     * @return array
     * @throws \RuntimeException
     */
    private function handle_response( $response, string $path, array $payload, string $token, bool $retry, string $method ): array {
        if ( is_wp_error( $response ) ) {
            throw new \RuntimeException( '99Envios Integration HTTP error: ' . $response->get_error_message() );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        // 401 → token expirado → re-login + retry (una sola vez).
        if ( 401 === $code && $retry && $token !== '' ) {
            $this->invalidate_token();
            $new_token = $this->get_token();
            if ( 'POST' === $method ) {
                return $this->post( $path, $payload, $new_token, false );
            }
            return $this->get( $path, $new_token );
        }

        if ( $code >= 400 ) {
            $msg = is_array( $data ) ? ( $data['message'] ?? $data['error'] ?? "HTTP {$code}" ) : "HTTP {$code}";
            throw new \RuntimeException( "99Envios Integration [{$path}]: {$msg} (HTTP {$code})" );
        }

        return is_array( $data ) ? $data : [];
    }
}
