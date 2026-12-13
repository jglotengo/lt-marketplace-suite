<?php
/**
 * Aprovisionamiento de sub-clientes 99Envíos por vendedor (API B2B §12).
 *
 * 99ENVIOS-B2B-SUBCLIENTS-2026-12-12: Lo Tengo paga la operación logística
 * y cada vendedor recibe una API key aislada. La rotación y desactivación
 * usan los endpoints de team-members, nunca el modelo Empresa Aliada.
 *
 * @package LTMS
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class LTMS_Business_99Envios_Onboarding {

    public static function init(): void {
        add_action( 'wp_ajax_ltms_99envios_provision', [ __CLASS__, 'ajax_provision' ] );
        add_action( 'wp_ajax_ltms_99envios_rotate', [ __CLASS__, 'ajax_rotate' ] );
        add_action( 'wp_ajax_ltms_99envios_disconnect', [ __CLASS__, 'ajax_disconnect' ] );
    }

    public static function provision( int $vendor_id ): array {
        $state = \LTMS_Business_99Envios_Connections::get_state( $vendor_id );
        if ( $state['status'] === 'active' ) {
            return $state;
        }
        $environment = strtolower( (string) \LTMS_Core_Config::get( 'ltms_99envios_environment', 'sandbox' ) );
        $client = new \LTMS_Api_99Envios( [ 'environment' => $environment ] );
        if ( $state['member_user_id'] !== '' && $state['environment'] !== $environment ) {
            if ( ! in_array( $state['status'], [ 'disconnected', 'simulated' ], true ) ) {
                throw new \RuntimeException( 'La tienda tiene un sub-cliente en otro entorno. Desactívalo antes de cambiar de entorno.' );
            }
            // Un member sandbox no existe en producción; uno desactivado ya no debe reutilizarse.
            $state = [
                'status'         => 'disconnected',
                'member_user_id' => '',
                'api_key_id'     => '',
                'branch_id'      => '',
                'environment'    => $environment,
            ];
        }

        if ( $state['member_user_id'] === '' ) {
            $profile = self::vendor_profile( $vendor_id );
            $data = self::response_data( $client->create_team_member(
                $profile['email'],
                $profile['full_name'],
                $profile['phone'],
                $profile['branch_id']
            ) );
            $member_user_id = trim( (string) ( $data['user_id'] ?? $data['id'] ?? '' ) );
            if ( $member_user_id === '' ) {
                throw new \RuntimeException( '99Envíos no devolvió user_id para el sub-cliente.' );
            }
            try {
                \LTMS_Business_99Envios_Connections::save_member(
                    $vendor_id,
                    $member_user_id,
                    $profile['branch_id'],
                    $environment
                );
            } catch ( \Throwable $e ) {
                try {
                    $client->set_team_member_active( $member_user_id, false );
                } catch ( \Throwable $compensation_error ) {
                    // La excepción original conserva la causa del fallo de persistencia.
                }
                throw $e;
            }
            $state['member_user_id'] = $member_user_id;
            $state['branch_id'] = $profile['branch_id'];
        } elseif ( $state['status'] === 'disconnected' ) {
            self::response_data( $client->set_team_member_active( $state['member_user_id'], true ) );
        }

        $data = self::response_data( $client->create_team_member_api_key(
            $state['member_user_id'],
            sprintf( 'LTMS vendor %d - %s', $vendor_id, $environment )
        ) );
        if ( $environment === 'sandbox' ) {
            \LTMS_Business_99Envios_Connections::save_simulation(
                $vendor_id,
                $state['member_user_id'],
                $state['branch_id']
            );
            return \LTMS_Business_99Envios_Connections::get_state( $vendor_id );
        }
        $api_key_id = trim( (string) ( $data['api_key_id'] ?? $data['key_id'] ?? $data['id'] ?? '' ) );
        $api_key = trim( (string) ( $data['api_key'] ?? '' ) );
        if ( $api_key_id === '' || $api_key === '' ) {
            throw new \RuntimeException( '99Envíos no devolvió api_key_id y api_key para el vendedor.' );
        }
        try {
            \LTMS_Business_99Envios_Connections::activate(
                $vendor_id,
                $state['member_user_id'],
                $api_key_id,
                [
                    'api_key'     => $api_key,
                    'branch_id'   => $state['branch_id'],
                    'environment' => $environment,
                ]
            );
        } catch ( \Throwable $e ) {
            try {
                $client->revoke_team_member_api_key( $state['member_user_id'], $api_key_id );
            } catch ( \Throwable $compensation_error ) {
                // No reemplazar el error de persistencia por el fallo de compensación.
            }
            throw $e;
        }
        return \LTMS_Business_99Envios_Connections::get_state( $vendor_id );
    }

    public static function rotate( int $vendor_id ): array {
        $state = \LTMS_Business_99Envios_Connections::get_state( $vendor_id );
        if ( $state['status'] !== 'active' || $state['member_user_id'] === '' || $state['api_key_id'] === '' ) {
            throw new \RuntimeException( 'Primero debes activar la conexión 99Envíos.' );
        }
        $client = new \LTMS_Api_99Envios( [ 'environment' => $state['environment'] ] );
        $data = self::response_data( $client->regenerate_team_member_api_key(
            $state['member_user_id'],
            $state['api_key_id']
        ) );
        $api_key = trim( (string) ( $data['api_key'] ?? '' ) );
        if ( $api_key === '' ) {
            throw new \RuntimeException( '99Envíos no devolvió la nueva API key.' );
        }
        \LTMS_Business_99Envios_Connections::activate(
            $vendor_id,
            $state['member_user_id'],
            $state['api_key_id'],
            [
                'api_key'     => $api_key,
                'branch_id'   => $state['branch_id'],
                'environment' => $state['environment'],
            ]
        );
        return \LTMS_Business_99Envios_Connections::get_state( $vendor_id );
    }

    public static function disconnect( int $vendor_id ): array {
        $state = \LTMS_Business_99Envios_Connections::get_state( $vendor_id );
        if ( $state['member_user_id'] !== '' ) {
            $client = new \LTMS_Api_99Envios( [ 'environment' => $state['environment'] ] );
            self::response_data( $client->set_team_member_active( $state['member_user_id'], false ) );
        }
        \LTMS_Business_99Envios_Connections::mark_disconnected( $vendor_id );
        return [ 'status' => 'disconnected' ];
    }

    public static function ajax_provision(): void {
        $vendor_id = self::authorize_vendor();
        try {
            $result = self::provision( $vendor_id );
            $result['message'] = __( '99Envíos quedó activado para tu tienda.', 'ltms' );
            wp_send_json_success( $result );
        } catch ( \Throwable $e ) {
            self::send_error( $e, '99ENVIOS_PROVISION_FAILED', $vendor_id );
        }
    }

    public static function ajax_rotate(): void {
        $vendor_id = self::authorize_vendor();
        try {
            $result = self::rotate( $vendor_id );
            $result['message'] = __( 'La API key de 99Envíos fue rotada.', 'ltms' );
            wp_send_json_success( $result );
        } catch ( \Throwable $e ) {
            self::send_error( $e, '99ENVIOS_ROTATION_FAILED', $vendor_id );
        }
    }

    public static function ajax_disconnect(): void {
        $vendor_id = self::authorize_vendor();
        try {
            $result = self::disconnect( $vendor_id );
            $result['message'] = __( 'El sub-cliente y sus API keys de 99Envíos quedaron desactivados.', 'ltms' );
            wp_send_json_success( $result );
        } catch ( \Throwable $e ) {
            self::send_error( $e, '99ENVIOS_DISCONNECT_FAILED', $vendor_id );
        }
    }

    private static function vendor_profile( int $vendor_id ): array {
        $user = get_userdata( $vendor_id );
        if ( ! $user || ! is_email( (string) $user->user_email ) ) {
            throw new \RuntimeException( 'El vendedor necesita un email válido para activar 99Envíos.' );
        }
        $full_name = trim( (string) get_user_meta( $vendor_id, 'ltms_store_name', true ) );
        if ( $full_name === '' ) {
            $full_name = trim( (string) $user->display_name );
        }
        if ( $full_name === '' ) {
            $full_name = (string) $user->user_login;
        }
        $phone = (string) get_user_meta( $vendor_id, 'ltms_store_phone', true );
        if ( $phone === '' ) {
            $phone = (string) get_user_meta( $vendor_id, 'ltms_phone', true );
        }
        if ( $phone === '' ) {
            $phone = (string) get_user_meta( $vendor_id, 'billing_phone', true );
        }
        return [
            'email'      => (string) $user->user_email,
            'full_name'  => $full_name,
            'phone'      => $phone,
            'branch_id'  => (string) get_user_meta( $vendor_id, '_ltms_99envios_branch_id', true ),
        ];
    }

    private static function authorize_vendor(): int {
        check_ajax_referer( 'ltms_99envios_nonce', 'nonce' );
        $vendor_id = get_current_user_id();
        if ( $vendor_id <= 0 || ! \LTMS_Utils::is_ltms_vendor( $vendor_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Debes iniciar sesión como vendedor.', 'ltms' ) ], 403 );
        }
        return $vendor_id;
    }

    private static function response_data( array $response ): array {
        if ( array_key_exists( 'success', $response ) && ! $response['success'] ) {
            $message = sanitize_text_field( (string) ( $response['message'] ?? $response['error'] ?? 'La API rechazó la operación.' ) );
            throw new \RuntimeException( '99Envíos: ' . $message );
        }
        $data = $response['data'] ?? $response;
        if ( ! is_array( $data ) ) {
            throw new \RuntimeException( '99Envíos devolvió una respuesta inválida.' );
        }
        return $data;
    }

    private static function send_error( \Throwable $error, string $code, int $vendor_id ): void {
        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            \LTMS_Core_Logger::error( $code, $error->getMessage(), [ 'vendor_id' => $vendor_id ] );
        }
        wp_send_json_error( [ 'message' => esc_html( $error->getMessage() ) ], 400 );
    }
}
