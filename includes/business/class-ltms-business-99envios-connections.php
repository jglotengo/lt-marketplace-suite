<?php
/**
 * Persistencia cifrada de sub-clientes 99Envíos por vendedor.
 *
 * 99ENVIOS-B2B-SUBCLIENTS-2026-12-12: member_user_id/api_key_id aíslan
 * cada cuenta operativa. El Secret HMAC es único del comercio y nunca se
 * duplica en esta tabla ni se devuelve al frontend.
 *
 * @package LTMS
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class LTMS_Business_99Envios_Connections {

    public const TABLE = 'lt_99envios_connections';

    public static function create_table(): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();
        if ( ! function_exists( 'dbDelta' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        $sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            vendor_id BIGINT UNSIGNED NOT NULL,
            member_user_id VARCHAR(64) NOT NULL DEFAULT '',
            api_key_id VARCHAR(64) NOT NULL DEFAULT '',
            api_key TEXT NOT NULL,
            branch_id VARCHAR(64) NOT NULL DEFAULT '',
            environment VARCHAR(16) NOT NULL DEFAULT 'sandbox',
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            last_error TEXT DEFAULT NULL,
            last_rotated_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY udx_vendor (vendor_id),
            KEY idx_member (member_user_id),
            KEY idx_api_key (api_key_id),
            KEY idx_branch (branch_id),
            KEY idx_status (status)
        ) {$charset};";
        dbDelta( $sql );
    }

    public static function save_member( int $vendor_id, string $member_user_id, string $branch_id = '', string $environment = 'sandbox' ): void {
        self::validate_ids( $vendor_id, $member_user_id );
        $environment = self::normalize_environment( $environment );
        if ( strlen( $branch_id ) > 64 ) {
            throw new \InvalidArgumentException( 'branch_id inválido.' );
        }
        $data = [
            'member_user_id'  => sanitize_text_field( $member_user_id ),
            'api_key_id'      => '',
            'api_key'         => '',
            'branch_id'       => sanitize_text_field( $branch_id ),
            'environment'     => $environment,
            'status'          => 'pending',
            'last_rotated_at' => null,
            'updated_at'      => LTMS_Utils::now_utc(),
        ];
        self::upsert( $vendor_id, $data, 'No se pudo guardar el sub-cliente 99Envíos' );
    }

    public static function save_simulation( int $vendor_id, string $member_user_id, string $branch_id = '' ): void {
        self::validate_ids( $vendor_id, $member_user_id );
        if ( strlen( $branch_id ) > 64 ) {
            throw new \InvalidArgumentException( 'branch_id inválido.' );
        }
        $data = [
            'member_user_id'  => sanitize_text_field( $member_user_id ),
            'api_key_id'      => '',
            'api_key'         => '',
            'branch_id'       => sanitize_text_field( $branch_id ),
            'environment'     => 'sandbox',
            'status'          => 'simulated',
            'last_error'      => null,
            'last_rotated_at' => null,
            'updated_at'      => LTMS_Utils::now_utc(),
        ];
        self::upsert( $vendor_id, $data, 'No se pudo guardar la simulación 99Envíos' );
    }

    public static function activate( int $vendor_id, string $member_user_id, string $api_key_id, array $credentials ): void {
        self::validate_ids( $vendor_id, $member_user_id );
        $api_key = trim( (string) ( $credentials['api_key'] ?? '' ) );
        $branch_id = (string) ( $credentials['branch_id'] ?? '' );
        if ( trim( $api_key_id ) === '' || strlen( $api_key_id ) > 64 || $api_key === '' || strlen( $branch_id ) > 64 ) {
            throw new \InvalidArgumentException( 'API key o datos del sub-cliente incompletos.' );
        }
        $environment = self::normalize_environment( (string) ( $credentials['environment'] ?? 'sandbox' ) );
        $data = [
            'member_user_id'  => sanitize_text_field( $member_user_id ),
            'api_key_id'      => sanitize_text_field( $api_key_id ),
            'api_key'         => LTMS_Core_Security::encrypt( $api_key ),
            'branch_id'       => sanitize_text_field( $branch_id ),
            'environment'     => $environment,
            'status'          => 'active',
            'last_error'      => null,
            'last_rotated_at' => LTMS_Utils::now_utc(),
            'updated_at'      => LTMS_Utils::now_utc(),
        ];
        self::upsert( $vendor_id, $data, 'No se pudo activar la conexión 99Envíos' );
    }

    /**
     * Estado operativo seguro para onboarding/UI. Nunca incluye la API key.
     *
     * @return array{status:string,member_user_id:string,api_key_id:string,branch_id:string,environment:string}
     */
    public static function get_state( int $vendor_id ): array {
        global $wpdb;
        $default = [
            'status'         => 'disconnected',
            'member_user_id' => '',
            'api_key_id'     => '',
            'branch_id'      => '',
            'environment'    => 'sandbox',
        ];
        if ( $vendor_id <= 0 ) {
            return $default;
        }
        $table = $wpdb->prefix . self::TABLE;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT status, member_user_id, api_key_id, branch_id, environment FROM `{$table}` WHERE vendor_id = %d LIMIT 1",
            $vendor_id
        ) );
        if ( ! $row ) {
            return $default;
        }
        return [
            'status'         => sanitize_key( (string) $row->status ),
            'member_user_id' => (string) $row->member_user_id,
            'api_key_id'     => (string) $row->api_key_id,
            'branch_id'      => (string) $row->branch_id,
            'environment'    => sanitize_key( (string) $row->environment ),
        ];
    }

    public static function get_credentials( int $vendor_id ): array {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM `{$table}` WHERE vendor_id = %d AND status = 'active' LIMIT 1",
            $vendor_id
        ) );
        if ( ! $row ) {
            throw new \RuntimeException( 'El vendedor no tiene una conexión 99Envíos activa.' );
        }
        return [
            'api_key'        => LTMS_Core_Security::maybe_decrypt( (string) $row->api_key ),
            'environment'    => (string) $row->environment,
            'member_user_id' => (string) $row->member_user_id,
            'api_key_id'     => (string) $row->api_key_id,
            'branch_id'      => (string) $row->branch_id,
        ];
    }

    public static function get_client( int $vendor_id ): \LTMS_Api_99Envios {
        $state = self::get_state( $vendor_id );
        if ( $state['status'] === 'simulated' && $state['environment'] === 'sandbox' ) {
            // Las keys emitidas por sandbox no autentican llamadas posteriores (§12.3).
            return new \LTMS_Api_99Envios( [ 'environment' => 'sandbox' ] );
        }
        return new \LTMS_Api_99Envios( self::get_credentials( $vendor_id ) );
    }

    public static function get_vendor_for_member( string $member_user_id ): ?int {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $vendor_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT vendor_id FROM `{$table}` WHERE member_user_id = %s AND status = 'active' LIMIT 1",
            $member_user_id
        ) );
        return $vendor_id ? (int) $vendor_id : null;
    }

    public static function mark_disconnected( int $vendor_id ): void {
        global $wpdb;
        if ( $vendor_id <= 0 ) {
            throw new \InvalidArgumentException( 'vendor_id inválido.' );
        }
        $table = $wpdb->prefix . self::TABLE;
        $updated = $wpdb->update(
            $table,
            [
                'status'     => 'disconnected',
                'api_key'    => '',
                'updated_at' => LTMS_Utils::now_utc(),
            ],
            [ 'vendor_id' => $vendor_id ],
            [ '%s', '%s', '%s' ],
            [ '%d' ]
        );
        if ( false === $updated ) {
            throw new \RuntimeException( 'No se pudo desactivar 99Envíos: ' . $wpdb->last_error );
        }
    }

    public static function record_error( int $vendor_id, string $message ): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->update(
            $table,
            [ 'status' => 'error', 'last_error' => $message, 'updated_at' => LTMS_Utils::now_utc() ],
            [ 'vendor_id' => $vendor_id ],
            [ '%s', '%s', '%s' ],
            [ '%d' ]
        );
    }

    private static function upsert( int $vendor_id, array $data, string $error_prefix ): void {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $existing = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM `{$table}` WHERE vendor_id = %d",
            $vendor_id
        ) );
        if ( $existing > 0 ) {
            $updated = $wpdb->update( $table, $data, [ 'id' => $existing ], null, [ '%d' ] );
            if ( false === $updated ) {
                throw new \RuntimeException( $error_prefix . ': ' . $wpdb->last_error );
            }
            return;
        }
        $data['vendor_id'] = $vendor_id;
        $inserted = $wpdb->insert( $table, $data );
        if ( false === $inserted ) {
            throw new \RuntimeException( $error_prefix . ': ' . $wpdb->last_error );
        }
    }

    private static function validate_ids( int $vendor_id, string $member_user_id ): void {
        if ( $vendor_id <= 0 || trim( $member_user_id ) === '' || strlen( $member_user_id ) > 64 ) {
            throw new \InvalidArgumentException( 'Vendedor o member_user_id inválido.' );
        }
    }

    private static function normalize_environment( string $environment ): string {
        $environment = strtolower( trim( $environment ) );
        if ( ! in_array( $environment, [ 'production', 'prod', 'sandbox' ], true ) ) {
            throw new \InvalidArgumentException( 'Entorno 99Envíos inválido.' );
        }
        return $environment;
    }
}
