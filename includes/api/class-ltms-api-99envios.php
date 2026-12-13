<?php
/**
 * LTMS API Client - 99Envíos B2B (comercio y sub-clientes).
 *
 * 99ENVIOS-B2B-SUBCLIENTS-2026-12-12: una sola cuenta de comercio,
 * un Secret HMAC compartido y una API key por vendedor (documentación §12).
 *
 * @package LTMS
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LTMS_Api_99Envios extends LTMS_Abstract_API_Client {

    private const API_PREFIX = '/api/dev/v1';
    private const API_BASE   = 'https://api.99envios.co';

    private string $api_key = '';
    private string $hmac_secret = '';
    private string $environment = 'sandbox';

    public function __construct( array $credentials = [] ) {
        $this->api_url     = self::API_BASE;
        $api_key_raw       = $credentials['api_key'] ?? LTMS_Core_Config::get( 'ltms_99envios_api_key', '' );
        $secret            = $credentials['hmac_secret'] ?? LTMS_Core_Config::get( 'ltms_99envios_hmac_secret', '' );
        $this->api_key     = LTMS_Core_Security::maybe_decrypt( (string) $api_key_raw );
        $this->hmac_secret = LTMS_Core_Security::maybe_decrypt( (string) $secret );
        $environment       = strtolower( (string) ( $credentials['environment'] ?? LTMS_Core_Config::get( 'ltms_99envios_environment', 'sandbox' ) ) );
        $this->environment = in_array( $environment, [ 'production', 'prod', 'sandbox' ], true ) ? $environment : 'sandbox';
        parent::__construct();
    }

    public function get_provider_slug(): string {
        return '99envios';
    }

    public function health_check(): array {
        try {
            $response = $this->get_branches();
            $connected = ( $response['success'] ?? false ) === true;
            return [
                'status'  => $connected ? 'ok' : 'error',
                'message' => $connected ? '99Envíos B2B conectado' : ( $response['message'] ?? 'Error de conexión' ),
            ];
        } catch ( \Throwable $e ) {
            return [ 'status' => 'error', 'message' => esc_html( $e->getMessage() ) ];
        }
    }

    public function create_team_member( string $email, string $full_name, string $phone = '', string $branch_id = '' ): array {
        $email = sanitize_email( trim( $email ) );
        $full_name = trim( $full_name );
        if ( ! is_email( $email ) || $full_name === '' ) {
            throw new \InvalidArgumentException( 'Email y nombre del vendedor son obligatorios.' );
        }
        $payload = [
            'email'                  => $email,
            'full_name'              => $full_name,
            'send_credentials_email' => false,
        ];
        if ( trim( $phone ) !== '' ) {
            $payload['phone'] = trim( $phone );
        }
        if ( trim( $branch_id ) !== '' ) {
            $payload['branch_id'] = trim( $branch_id );
        }
        return $this->signed_request( 'POST', '/team-members', $payload );
    }

    public function create_team_member_api_key( string $member_user_id, string $name ): array {
        $this->validate_member_id( $member_user_id );
        if ( trim( $name ) === '' || strlen( $name ) > 255 ) {
            throw new \InvalidArgumentException( 'El nombre de la API key es inválido.' );
        }
        return $this->signed_request(
            'POST',
            '/team-members/' . rawurlencode( $member_user_id ) . '/api-keys',
            [ 'name' => trim( $name ) ]
        );
    }

    public function regenerate_team_member_api_key( string $member_user_id, string $api_key_id ): array {
        $this->validate_member_id( $member_user_id );
        $this->validate_member_id( $api_key_id );
        return $this->signed_request(
            'POST',
            '/team-members/' . rawurlencode( $member_user_id ) . '/api-keys/' . rawurlencode( $api_key_id ) . '/regenerate'
        );
    }

    public function revoke_team_member_api_key( string $member_user_id, string $api_key_id ): array {
        $this->validate_member_id( $member_user_id );
        $this->validate_member_id( $api_key_id );
        return $this->signed_request(
            'DELETE',
            '/team-members/' . rawurlencode( $member_user_id ) . '/api-keys/' . rawurlencode( $api_key_id )
        );
    }

    public function set_team_member_active( string $member_user_id, bool $active ): array {
        $this->validate_member_id( $member_user_id );
        return $this->signed_request(
            'PATCH',
            '/team-members/' . rawurlencode( $member_user_id ),
            [ 'is_active' => $active ]
        );
    }

    public function get_branches(): array {
        return $this->signed_request( 'GET', '/branches' );
    }

    public function get_carriers(): array {
        return $this->signed_request( 'GET', '/carriers' );
    }

    public function get_shipment_statuses(): array {
        return $this->signed_request( 'GET', '/shipment-statuses' );
    }

    public function get_rates( array $quote ): array {
        return $this->signed_request( 'POST', '/quotes', $quote );
    }

    /**
     * Mensaje firmado reutilizable por el cotizador paralelo (mismo body HMAC/HTTP).
     *
     * @return array{url:string,headers:array<string,string>,body:string}
     */
    public function get_quote_http_request( array $quote ): array {
        $message = $this->build_signed_message( 'POST', '/quotes', $quote );
        return [
            'url'     => $message['url'],
            'headers' => $message['headers'],
            'body'    => $message['body'],
        ];
    }

    /**
     * Ejecuta una petición firmada sin incluir el query string en la ruta HMAC.
     */
    private function signed_request( string $method, string $path, ?array $payload = null, array $query = [], string $idempotency_key = '' ): array {
        $message = $this->build_signed_message( $method, $path, $payload, $query, $idempotency_key );
        return $this->perform_request( $message['method'], $message['endpoint'], $payload ?? [], $message['headers'] );
    }

    /**
     * @return array{method:string,endpoint:string,url:string,headers:array<string,string>,body:string}
     */
    private function build_signed_message( string $method, string $path, ?array $payload = null, array $query = [], string $idempotency_key = '' ): array {
        if ( $this->api_key === '' || $this->hmac_secret === '' ) {
            throw new \RuntimeException( '99Envíos: credenciales incompletas.' );
        }
        $method = strtoupper( $method );
        $path   = '/' . ltrim( $path, '/' );
        if ( ! str_starts_with( $path, self::API_PREFIX . '/' ) ) {
            $path = self::API_PREFIX . $path;
        }
        $endpoint = $path . ( $query ? '?' . http_build_query( $query ) : '' );
        $body      = null !== $payload ? wp_json_encode( $payload ) : '';
        $timestamp = (string) time();
        $headers  = [
            'X-API-Key'     => $this->api_key,
            'X-Timestamp'   => $timestamp,
            'X-Signature'   => $this->sign( $method, $path, $body, $timestamp ),
            'X-Environment' => $this->environment,
        ];
        if ( null !== $payload ) {
            $headers['Content-Type'] = 'application/json';
        }
        if ( $idempotency_key !== '' ) {
            $headers['Idempotency-Key'] = substr( $idempotency_key, 0, 128 );
        }
        return [
            'method'   => $method,
            'endpoint' => $endpoint,
            'url'      => rtrim( $this->api_url, '/' ) . '/' . ltrim( $endpoint, '/' ),
            'headers'  => $headers,
            'body'     => $body,
        ];
    }

    private function sign( string $method, string $path, string $body, string $timestamp ): string {
        return hash_hmac( 'sha256', $timestamp . '.' . $method . '.' . $path . '.' . $body, $this->hmac_secret );
    }

    private function validate_member_id( string $value ): void {
        if ( trim( $value ) === '' || strlen( $value ) > 64 ) {
            throw new \InvalidArgumentException( 'Identificador 99Envíos inválido.' );
        }
    }
}
