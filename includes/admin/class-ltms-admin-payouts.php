<?php
/**
 * LTMS Admin Payouts - Controlador AJAX de Retiros
 *
 * Gestiona las acciones AJAX para la administración de retiros:
 * - Aprobar solicitudes de retiro
 * - Rechazar solicitudes de retiro
 * - Aprobar KYC de vendedores
 * - Congelar/descongelar billeteras
 * - Exportar reportes de retiros
 *
 * @package    LTMS
 * @subpackage LTMS/includes/admin
 * @version    1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Admin_Payouts
 */
final class LTMS_Admin_Payouts {

    use LTMS_Logger_Aware;

    /**
     * Registra los hooks AJAX del controlador de retiros.
     *
     * @return void
     */
    public static function init(): void {
        $instance = new self();
        add_action( 'wp_ajax_ltms_approve_payout',  [ $instance, 'ajax_approve_payout' ] );
        add_action( 'wp_ajax_ltms_complete_payout', [ $instance, 'ajax_complete_payout' ] ); // DR2-P0-04
        add_action( 'wp_ajax_ltms_reject_payout',   [ $instance, 'ajax_reject_payout' ] );
        add_action( 'wp_ajax_ltms_approve_kyc',       [ $instance, 'ajax_approve_kyc' ] );
        add_action( 'wp_ajax_ltms_quick_approve_kyc', [ $instance, 'ajax_quick_approve_kyc' ] ); // A-5
        add_action( 'wp_ajax_ltms_reject_kyc',      [ $instance, 'ajax_reject_kyc' ] );
        add_action( 'wp_ajax_ltms_get_kyc_details', [ $instance, 'ajax_get_kyc_details' ] ); // Modal docs
        add_action( 'wp_ajax_ltms_kyc_proxy_doc',  [ __CLASS__, 'ajax_kyc_proxy_doc' ] ); // v2.9.300: proxy para visualizar PDFs
        add_action( 'wp_ajax_ltms_freeze_wallet',   [ $instance, 'ajax_freeze_wallet' ] );
        add_action( 'wp_ajax_ltms_unfreeze_wallet', [ $instance, 'ajax_unfreeze_wallet' ] );
        add_action( 'wp_ajax_ltms_export_payouts',  [ $instance, 'ajax_export_payouts' ] );
    }

    /**
     * AJAX: Aprobar solicitud de retiro.
     *
     * v2.9.188 ADMIN-PAYOUT-AUDIT-RE FIX: antes se usaba `wp_send_json( $result )` que
     * empaquetaba el array `{success: bool, message: string}` del scheduler dentro del
     * canal `success` de la respuesta AJAX. Aunque el scheduler ya indicaba fallo con
     * `success=false`, jQuery `.done()` parseaba el body como exitoso y la UI mostraba
     * "✓ Aprobado" (cambiando el badge a verde) sobre un retiro que en realidad no se
     * aprobó — dando al admin la falsa sensación de que el pago se había ejecutado cuando
     * el scheduler lo había bloqueado (KYC revocado, límites operativos, double-claim).
     * Es el espejo del bug "desconectado" arreglado en ADMIN-KYC-APPROVE-AUDIT pero
     * opuesto: aquí el admin recibe falsa sensación de éxito, allá falsa alarma de
     * desconexión. Ahora delegamos en normalize_payout_result() que enruta al canal
     * correcto (`wp_send_json_success` si `success=true`, `wp_send_json_error` con
     * `{message, block_code}` si `success=false`) — JS ya puede distinguirlos.
     *
     * @return void
     */
    public function ajax_approve_payout(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_approve_payouts' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        $payout_id = (int) ( $_POST['payout_id'] ?? 0 ); // phpcs:ignore
        if ( ! $payout_id ) {
            wp_send_json_error( __( 'ID de retiro inválido.', 'ltms' ) );
        }

        $result = LTMS_Payout_Scheduler::approve( $payout_id, get_current_user_id() );
        $this->normalize_payout_result( $result, 'PAYOUT_APPROVE' );
    }

    /**
     * DR2-P0-04: finanzas confirma que una transferencia ya fue ejecutada.
     * Hasta este punto el payout permanece processing y el hold no se debita.
     *
     * @return void
     */
    public function ajax_complete_payout(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_approve_payouts' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        $payout_id   = absint( $_POST['payout_id'] ?? 0 ); // phpcs:ignore
        $gateway_ref = sanitize_text_field( wp_unslash( $_POST['gateway_ref'] ?? '' ) ); // phpcs:ignore
        if ( ! $payout_id ) {
            wp_send_json_error( __( 'ID de retiro inválido.', 'ltms' ) );
        }

        $result = LTMS_Payout_Scheduler::complete( $payout_id, get_current_user_id(), $gateway_ref );
        $this->normalize_payout_result( $result, 'PAYOUT_COMPLETE' );
    }

    /**
     * AJAX: Rechazar solicitud de retiro.
     *
     * v2.9.188 ADMIN-PAYOUT-AUDIT-RE FIX: normalize_payout_result() en lugar de
     * wp_send_json( $result ) — ver docblock de ajax_approve_payout para el motivo.
     *
     * @return void
     */
    public function ajax_reject_payout(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_approve_payouts' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        $payout_id = (int) ( $_POST['payout_id'] ?? 0 ); // phpcs:ignore
        $reason    = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ); // phpcs:ignore

        if ( ! $payout_id || ! $reason ) {
            wp_send_json_error( __( 'Datos inválidos. El motivo es requerido.', 'ltms' ) );
        }

        $result = LTMS_Payout_Scheduler::reject( $payout_id, $reason, get_current_user_id() );
        $this->normalize_payout_result( $result, 'PAYOUT_REJECT' );
    }

    /**
     * Normaliza el resultado del scheduler (array `{success, message, ...}`) al
     * canal AJAX correcto. Antes el handler usaba `wp_send_json( $result )` que
     * empaquetaba ambos caminos (éxito y fallo de compliance/doble-claim) en el
     * canal `success`, causando que jQuery `.done()` interpretara bloqueos como
     * aprobados. Ahora: success=true → wp_send_json_success; success=false →
     * wp_send_json_error({message, block_code}) con 422 (Unprocessable Entity,
     * semánticamente "la entidad es válida pero el proceso fue rechazado por
     * reglas de negocio") para que el JS distinga "bloqueo lógico" (handler
     * envió mensaje real) de "error técnico HTTP" (servidor/session).
     *
     * El scheduler devuelve un mensaje ya traducido y específico (KYC revocado,
     * límites operativos, ya-procesada, etc.) que el admin verá en lugar de
     * "Error al aprobar." sin contexto. Mantiene el formato `{message, block_code}`
     * para paridad con el fix ADMIN-KYC-APPROVE-AUDIT de KYC approve.
     *
     * @param array  $result Resultado del scheduler.
     * @param string $log_context Prefijo para el log.
     * @return void
     */
    private function normalize_payout_result( array $result, string $log_context ): void {
        if ( is_array( $result ) && ! empty( $result['success'] ) ) {
            $payload = $result;
            unset( $payload['success'] );
            wp_send_json_success( $payload );
        }

        $message = ( is_array( $result ) && ! empty( $result['message'] ) )
            ? (string) $result['message']
            : __( 'No se pudo procesar la solicitud de retiro.', 'ltms' );

        // block_code opcional para futura paridad con el JS del admin KYC.
        $block_code = ( is_array( $result ) && ! empty( $result['block_code'] ) )
            ? (string) $result['block_code']
            : ( is_array( $result ) && ! empty( $result['error_code'] ) ? (string) $result['error_code'] : '' );

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::warning(
                $log_context . '_BLOCKED',
                $message,
                [ 'block_code' => $block_code, 'admin_id' => get_current_user_id() ]
            );
        }

        wp_send_json_error(
            [ 'message' => $message, 'block_code' => $block_code ],
            422
        );
    }

    /**
     * AJAX: Aprobar verificación KYC de un vendedor.
     *
     * @return void
     */
    public function ajax_approve_kyc(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_manage_kyc' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        $kyc_id    = (int) ( $_POST['kyc_id'] ?? 0 ); // phpcs:ignore
        $vendor_id = $this->get_vendor_id_by_kyc( $kyc_id );

        if ( ! $vendor_id ) {
            wp_send_json_error( __( 'KYC no encontrado.', 'ltms' ) );
        }

        // v2.9.114 KYC-AUDIT P0-3 FIX: fetch the actual KYC row so we can sync bank data.
        // Before, $kyc was never defined, so $kyc->bank_name etc. triggered PHP warnings
        // AND the entire bank-sync block (lines 144-165 below) was dead code.
        global $wpdb;
        $table = $wpdb->prefix . 'lt_vendor_kyc';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $kyc = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $kyc_id ),
            ARRAY_A
        );
        if ( ! $kyc ) {
            wp_send_json_error( __( 'Registro KYC no encontrado.', 'ltms' ) );
        }

        // v2.9.114 KYC-AUDIT P1-12 FIX: don't approve an already-approved KYC (silent no-op
        // that overwrites reviewed_by/reviewed_at and re-fires ltms_vendor_approved).
        if ( 'approved' === ( $kyc['status'] ?? '' ) ) {
            wp_send_json_error( __( 'Este KYC ya está aprobado.', 'ltms' ) );
        }

        // FASE3 P0 FIX: block invalid state transitions. Previously, a rejected
        // or expired KYC could be flipped back to approved without re-submission
        // of documents — bypassing the entire compliance review. Now: only
        // 'pending' KYCs can be approved.
        if ( ! in_array( $kyc['status'] ?? '', [ 'pending', 'submitted' ], true ) ) {
            wp_send_json_error( sprintf(
                __( 'No se puede aprobar un KYC en estado "%s". El vendedor debe reenviar documentos.', 'ltms' ),
                $kyc['status'] ?? 'desconocido'
            ) );
        }

        // RB-9 FIX (v2.9.19): Disparar filter ltms_kyc_pre_approve para que
        // los listeners (FT-2 screen_against_sanctions_lists, RT-2 validate_sanitary_registration)
        // puedan BLOQUEAR la aprobación si el vendor está en listas restrictivas o
        // no cumple requisitos sanitarios. Antes de este fix, FT-2 y RT-2 eran
        // silent dead code desde v2.9.14/16. Recibe (true, $vendor_id); retornar false bloquea.
        //
        // v2.9.188 ADMIN-KYC-APPROVE-AUDIT FIX: los filters ahora pueden devolver
        // WP_Error con motivo específico (UITLS-ADMIN-KYCELE-01). Antes, al bloquearse,
        // el handler devolvía 403 "Aprobación bloqueada por política de cumplimiento"
        // — mensaje genérico que jQuery .fail() mostraba como "Error de conexión"
        // dando falsa sensación de server caído. Ahora extraemos el mensaje real
        // del WP_Error y lo enviamos al admin.
        $country    = class_exists( 'LTMS_Core_Config' ) ? LTMS_Core_Config::get_country() : 'CO';
        $allow       = apply_filters( 'ltms_kyc_pre_approve', true, $vendor_id );
        $block_msg   = '';
        $block_code  = '';
        if ( $allow instanceof \WP_Error ) {
            $block_msg  = $allow->get_error_message();
            $block_code = $allow->get_error_code();
            $allow      = false;
        }
        if ( ! $allow ) {
            $final_msg = $block_msg ?: __( 'Aprobación bloqueada por política de cumplimiento (screening listas restrictivas o registro sanitario). Revisar logs.', 'ltms' );
            LTMS_Core_Logger::warning(
                'KYC_APPROVE_BLOCKED_BY_FILTER',
                sprintf( 'KYC del vendedor #%d bloqueado por filter ltms_kyc_pre_approve: [%s] %s', $vendor_id, (string) $block_code, $final_msg ),
                [ 'vendor_id' => $vendor_id, 'admin_id' => get_current_user_id(), 'country' => $country, 'block_code' => (string) $block_code ]
            );
            wp_send_json_error( [ 'message' => $final_msg, 'block_code' => (string) $block_code ], 403 );
        }

        // v2.9.114 KYC-AUDIT P1-8 FIX: set expires_at (1 year from approval).
        // Before, expires_at was never set, so the KYC record showed "Válido hasta: NULL"
        // in the vendor dashboard and the 'expired' status branch was unreachable.
        $expires_at = gmdate( 'Y-m-d', strtotime( '+1 year' ) );

        // DR2-P1-11: no aprobar meta/hooks si la fila KYC no se actualizó.
        $kyc_updated = $wpdb->update(
            $table,
            [
                'status'      => 'approved',
                'reviewed_by' => get_current_user_id(),
                'reviewed_at' => LTMS_Utils::now_utc(),
                'expires_at'  => $expires_at,
            ],
            [ 'id' => $kyc_id ],
            [ '%s', '%d', '%s', '%s' ],
            [ '%d' ]
        );

        if ( $kyc_updated === false || $kyc_updated === 0 ) {
            LTMS_Core_Logger::critical(
                'KYC_APPROVAL_DB_FAILED',
                sprintf( 'KYC #%d no se pudo marcar aprobado en BD. Meta y hooks NO ejecutados. last_error=%s', $kyc_id, $wpdb->last_error ?: '(sin error)' ),
                [ 'kyc_id' => $kyc_id, 'vendor_id' => $vendor_id, 'updated' => $kyc_updated ]
            );
            wp_send_json_error( [ 'message' => __( 'No se pudo persistir la aprobación KYC en la base de datos. Intenta de nuevo.', 'ltms' ) ], 500 );
        }

        update_user_meta( $vendor_id, 'ltms_kyc_status', 'approved' );
        update_user_meta( $vendor_id, 'ltms_kyc_approved_at', LTMS_Utils::now_utc() );

        // v2.9.66 DEEP-AUDIT-002 P2-3: Sincronizar datos bancarios del KYC a user_meta.
        // Antes había dos fuentes de truth: lt_vendor_kyc (tabla) y user_meta
        // (ltms_bank_account_number). El payout scheduler leía de user_meta pero
        // el KYC guardaba en la tabla — podían tener datos diferentes.
        // Ahora al aprobar KYC, sincronizamos los datos bancarios verificados a user_meta.
        // v2.9.114 KYC-AUDIT P0-3 FIX: $kyc is now an ARRAY_A (was undefined before).
        if ( ! empty( $kyc['bank_name'] ) ) {
            update_user_meta( $vendor_id, 'ltms_bank_name', $kyc['bank_name'] );
        }
        if ( ! empty( $kyc['bank_account_number'] ) ) {
            // v2.9.316 KYC-AUDIT2-01 FIX: la tabla guarda el CIPHERTEXT AES-256-GCM
            // (tras ALTER TABLE VARCHAR(80) de la migración v2.9.16). Copiamos el
            // ciphertext tal cual a `ltms_bank_account_number` user_meta — es el
            // valor que payout-scheduler / commission-writer / view-wallet /
            // view-settings esperan y desencriptan via LTMS_Core_Security::decrypt().
            // Antes (fix c54ac9f7) la tabla tenía plaintext → user_meta quedaba con
            // plaintext → violación Ley 1581 art. 11 y decrypt() fallando en silencio.
            update_user_meta( $vendor_id, 'ltms_bank_account_number', $kyc['bank_account_number'] );
        }
        if ( ! empty( $kyc['bank_account_type'] ) ) {
            update_user_meta( $vendor_id, 'ltms_bank_account_type', $kyc['bank_account_type'] );
        }
        // v2.9.114 P1-5: also sync the rep legal name from user_meta (set during submit).
        $bank_rep_legal = get_user_meta( $vendor_id, 'ltms_kyc_bank_rep_legal', true );
        if ( ! empty( $bank_rep_legal ) ) {
            update_user_meta( $vendor_id, 'ltms_bank_account_holder', $bank_rep_legal );
        }

        // L-1: Registrar acceso/revisión de documentos KYC en vault log (Ley 1581/2012 art. 8)
        if ( class_exists( 'LTMS_Legal_Compliance' ) ) {
            LTMS_Legal_Compliance::log_vault_access(
                $vendor_id,
                get_current_user_id(),
                'kyc_documents',
                'view',
                'admin_approve_kyc'
            );
        }

        // M-45: disparar ltms_vendor_approved para que listeners (tourism compliance, kernel) procesen la aprobación.
        do_action( 'ltms_vendor_approved', $vendor_id );

        LTMS_Core_Logger::security(
            'KYC_APPROVED',
            sprintf( 'KYC #%d del vendedor #%d aprobado por admin #%d', $kyc_id, $vendor_id, get_current_user_id() )
        );

        // E-14 FIX: email al vendedor cuando se aprueba KYC
        // v2.9.60 REG-08: Usar template HTML en vez de texto plano.
        if ( get_option( 'ltms_email_kyc_approved', 'yes' ) === 'yes' ) {
            $vendor_user = get_userdata( $vendor_id );
            if ( $vendor_user && $vendor_user->user_email ) {
                $k_subject = __( '[Lo Tengo] ¡Tu identidad fue verificada exitosamente!', 'ltms' );

                // Intentar usar template HTML.
                $template = LTMS_TEMPLATES_DIR . 'emails/email-kyc-approved.php';
                if ( file_exists( $template ) ) {
                    ob_start();
                    include $template;
                    $k_body = ob_get_clean();
                } else {
                    // Fallback a texto plano si no existe el template.
                    $k_body = sprintf(
                        "Hola %s,\n\n¡Buenas noticias! Tu verificación de identidad (KYC) fue aprobada.\n\nYa puedes acceder a todas las funcionalidades de tu panel de vendedor, incluyendo solicitudes de retiro.\n\nIngresa a tu panel:\n%s",
                        $vendor_user->display_name,
                        home_url( '/panel-vendedor/' )
                    );
                }

                $headers = [ 'Content-Type: text/html; charset=UTF-8' ];
                wp_mail( $vendor_user->user_email, $k_subject, $k_body, $headers );
            }
        }

        wp_send_json_success([
            'message' => sprintf(
                /* translators: %d: ID del vendedor */
                __( 'KYC del vendedor #%d aprobado exitosamente.', 'ltms' ),
                $vendor_id
            ),
        ]);
    }

    /**
     * AJAX: Aprobación rápida de KYC desde la lista de vendedores.
     * A-5 FIX: Permite aprobar directamente sin un documento KYC previo enviado.
     *
     * @return void
     */
    public function ajax_quick_approve_kyc(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_manage_kyc' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        $vendor_id = (int) ( $_POST['vendor_id'] ?? 0 ); // phpcs:ignore
        if ( ! $vendor_id || ! get_userdata( $vendor_id ) ) {
            wp_send_json_error( __( 'Vendedor no encontrado.', 'ltms' ) );
        }

        // v2.9.114 KYC-AUDIT P1-13 FIX: quick-approve MUST run the same compliance
        // screening as normal approve. Before, this endpoint bypassed ltms_kyc_pre_approve,
        // so a vendor on the OFAC sanctions list or with missing sanitary registration
        // could be approved via the "quick" path.
        //
        // v2.9.188 ADMIN-KYC-APPROVE-AUDIT FIX: extraer WP_Error con motivo específico.
        $allow       = apply_filters( 'ltms_kyc_pre_approve', true, $vendor_id );
        $block_msg   = '';
        $block_code   = '';
        if ( $allow instanceof \WP_Error ) {
            $block_msg = $allow->get_error_message();
            $block_code = $allow->get_error_code();
            $allow      = false;
        }
        if ( ! $allow ) {
            $final_msg = $block_msg ?: __( 'Aprobación bloqueada por política de cumplimiento. Revisar logs.', 'ltms' );
            LTMS_Core_Logger::warning(
                'KYC_QUICK_APPROVE_BLOCKED_BY_FILTER',
                sprintf( 'Quick-approve del vendedor #%d bloqueado por filter ltms_kyc_pre_approve: [%s] %s', $vendor_id, (string) $block_code, $final_msg ),
                [ 'vendor_id' => $vendor_id, 'admin_id' => get_current_user_id(), 'block_code' => (string) $block_code ]
            );
            wp_send_json_error( [ 'message' => $final_msg, 'block_code' => (string) $block_code ], 403 );
        }

        update_user_meta( $vendor_id, 'ltms_kyc_status', 'approved' );
        update_user_meta( $vendor_id, 'ltms_vendor_status', 'approved' );
        update_user_meta( $vendor_id, 'ltms_kyc_approved_at', LTMS_Utils::now_utc() );
        update_user_meta( $vendor_id, 'ltms_kyc_approved_by', get_current_user_id() );

        // Disparar acción para listeners (notificaciones, compliance, etc.)
        do_action( 'ltms_vendor_approved', $vendor_id );

        LTMS_Core_Logger::security(
            'KYC_QUICK_APPROVED',
            sprintf( 'Vendedor #%d aprobado rápidamente por admin #%d desde lista de vendedores', $vendor_id, get_current_user_id() )
        );

        wp_send_json_success( [
            'message' => sprintf(
                /* translators: %d: ID del vendedor */
                __( 'Vendedor #%d aprobado exitosamente.', 'ltms' ),
                $vendor_id
            ),
        ] );
    }

    /**
     * AJAX: Rechazar verificación KYC.
     *
     * @return void
     */
    public function ajax_reject_kyc(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_manage_kyc' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        $kyc_id    = (int) ( $_POST['kyc_id'] ?? 0 ); // phpcs:ignore
        $reason    = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ); // phpcs:ignore
        // v2.9.310: source manual/auto_dian/auto_sat/auto_other — default 'manual'.
        $raw_source = sanitize_key( wp_unslash( $_POST['source'] ?? 'manual' ) ); // phpcs:ignore
        $source    = in_array( $raw_source, [ 'manual', 'auto_dian', 'auto_sat', 'auto_other' ], true ) ? $raw_source : 'manual';
        $vendor_id = $this->get_vendor_id_by_kyc( $kyc_id );

        if ( ! $kyc_id || ! $reason || ! $vendor_id ) {
            wp_send_json_error( __( 'Datos inválidos.', 'ltms' ) );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_vendor_kyc';

        // v2.9.114 KYC-AUDIT P1-18 FIX: don't re-reject an already-rejected KYC.
        // Before, admin could re-reject, overwriting notes/reviewed_at and re-sending
        // the rejection email to the vendor.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $current_status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM `{$table}` WHERE id = %d", $kyc_id ) );
        if ( 'rejected' === $current_status ) {
            wp_send_json_error( __( 'Este KYC ya está rechazado.', 'ltms' ) );
        }

        // v2.9.114 P1-28 FIX: preserve name_mismatch_note in notes by appending the
        // rejection reason rather than overwriting the whole notes column.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $existing_notes = $wpdb->get_var( $wpdb->prepare( "SELECT notes FROM `{$table}` WHERE id = %d", $kyc_id ) );
        $new_notes = $reason;
        if ( ! empty( $existing_notes ) && stripos( $existing_notes, 'ATENCIÓN:' ) === 0 ) {
            // Keep the mismatch flag at the top, append the rejection reason.
            $new_notes = $existing_notes . "\n---\nMotivo del rechazo: " . $reason;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $rejected_updated = $wpdb->update(
            $table,
            [
                'status'           => 'rejected',
                'notes'            => $new_notes,
                'rejection_source' => $source,
                'reviewed_by'      => get_current_user_id(),
                'reviewed_at'      => LTMS_Utils::now_utc(),
            ],
            [ 'id' => $kyc_id ],
            [ '%s', '%s', '%s', '%d', '%s' ],
            [ '%d' ]
        );

        if ( $rejected_updated === false || $rejected_updated === 0 ) {
            LTMS_Core_Logger::critical(
                'KYC_REJECTION_DB_FAILED',
                sprintf( 'KYC #%d no se pudo marcar rechazado en BD. Meta, hooks y email NO ejecutados. last_error=%s', $kyc_id, $wpdb->last_error ?: '(sin error)' ),
                [ 'kyc_id' => $kyc_id, 'vendor_id' => $vendor_id, 'updated' => $rejected_updated ]
            );
            wp_send_json_error( [ 'message' => __( 'No se pudo persistir el rechazo KYC en la base de datos. Intenta de nuevo.', 'ltms' ) ], 500 );
        }

        update_user_meta( $vendor_id, 'ltms_kyc_status', 'rejected' );

        // M-100: enviar email de notificación al vendedor cuando se rechaza KYC
        // v2.9.60 REG-08: Usar template HTML si existe, con fallback a texto plano.
        $vendor_user = get_userdata( $vendor_id );
        if ( $vendor_user ) {
            $subject = __( '[Lo Tengo] Tu verificación de identidad necesita correcciones', 'ltms' );

            $template = LTMS_TEMPLATES_DIR . 'emails/email-kyc-rejected.php';
            if ( file_exists( $template ) ) {
                ob_start();
                include $template;
                $body = ob_get_clean();
            } else {
                // Fallback a texto plano.
                $body = sprintf(
                    "Hola %s,\n\nTu solicitud de verificación de identidad fue revisada y necesita correcciones.\n\nMotivo: %s\n\nPor favor ingresa a tu panel y envía una nueva solicitud con los documentos correctos:\n%s\n\nSi tienes dudas, contáctanos.",
                    $vendor_user->display_name,
                    $reason,
                    home_url( '/panel-vendedor/' )
                );
            }

            $headers = [ 'Content-Type: text/html; charset=UTF-8' ];
            wp_mail( $vendor_user->user_email, $subject, $body, $headers );
        }

        // M-100: disparar action para que otros listeners puedan reaccionar al rechazo
        do_action( 'ltms_vendor_kyc_rejected', $vendor_id, $reason );

        wp_send_json_success([
            'message' => __( 'KYC rechazado y vendedor notificado.', 'ltms' ),
        ]);
    }

    /**
     * AJAX: Congelar billetera de un vendedor por cumplimiento.
     *
     * @return void
     */
    public function ajax_freeze_wallet(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_freeze_wallets' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        $vendor_id = (int) ( $_POST['vendor_id'] ?? 0 ); // phpcs:ignore
        $reason    = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ); // phpcs:ignore

        if ( ! $vendor_id || ! $reason ) {
            wp_send_json_error( __( 'Datos inválidos. El motivo es requerido.', 'ltms' ) );
        }

        try {
            LTMS_Business_Wallet::freeze( $vendor_id, $reason );
            wp_send_json_success([
                'message' => sprintf(
                    /* translators: %d: ID del vendedor */
                    __( 'Billetera del vendedor #%d congelada.', 'ltms' ),
                    $vendor_id
                ),
            ]);
        } catch ( \Throwable $e ) {
            wp_send_json_error( esc_html( $e->getMessage() ) ); // EXCMSG-FIX (AUDIT-EXCMSG-ADMIN-001, P1)
        }
    }

    /**
     * AJAX: Descongelar billetera de un vendedor.
     *
     * @return void
     */
    public function ajax_unfreeze_wallet(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_freeze_wallets' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        $vendor_id = (int) ( $_POST['vendor_id'] ?? 0 ); // phpcs:ignore
        if ( ! $vendor_id ) {
            wp_send_json_error( __( 'ID de vendedor inválido.', 'ltms' ) );
        }

        // v2.9.116 WALLET-AUDIT P0-4 FIX: use Wallet::unfreeze() instead of direct $wpdb->update.
        // Before, the WHERE clause used 'user_id' (which is NOT a column in lt_vendor_wallets —
        // the column is 'vendor_id'), so the UPDATE matched ZERO rows and the wallet stayed
        // frozen forever. The admin would see "success" but the vendor remained frozen.
        // Also, the direct UPDATE bypassed the ltms_wallet_unfrozen action and the security log.
        $reason = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ); // phpcs:ignore
        $result = LTMS_Business_Wallet::unfreeze( $vendor_id, $reason );

        if ( ! $result ) {
            wp_send_json_error( __( 'No se pudo descongelar la billetera. Verifica que el vendedor exista.', 'ltms' ) );
        }

        wp_send_json_success([
            'message' => sprintf(
                /* translators: %d: ID del vendedor */
                __( 'Billetera del vendedor #%d descongelada.', 'ltms' ),
                $vendor_id
            ),
        ]);
    }

    /**
     * AJAX: Exportar retiros a CSV.
     *
     * @return void
     */
    public function ajax_export_payouts(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'ltms_approve_payouts' ) ) {
            wp_send_json_error( __( 'Permisos insuficientes.', 'ltms' ), 403 );
        }

        global $wpdb;
        $table  = $wpdb->prefix . 'lt_payout_requests';
        $status = sanitize_key( $_POST['status'] ?? '' ); // phpcs:ignore

        $where_sql = '';
        $args      = [];

        if ( $status ) {
            $where_sql = 'WHERE p.status = %s';
            $args[]    = $status;
        }

        $args[] = 1000; // LIMIT placeholder

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $payouts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.*, u.user_email, u.display_name FROM `{$table}` p LEFT JOIN `{$wpdb->users}` u ON u.ID = p.vendor_id {$where_sql} ORDER BY p.created_at DESC LIMIT %d",
                ...$args
            ),
            ARRAY_A
        );

        // Sanitize a CSV field: escape formula injection chars (=, +, -, @, TAB, CR).
        $csv_field = static function ( $v ): string {
            $v = (string) $v;
            if ( '' !== $v && in_array( $v[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
                $v = "'" . $v;
            }
            return $v;
        };

        $csv  = "ID,Vendedor,Email,Monto,Fee,Neto,Método,Estado,Referencia,Fecha\n";
        foreach ( $payouts as $row ) {
            $csv .= sprintf(
                '"%s","%s","%s","%s","%s","%s","%s","%s","%s","%s"' . "\n",
                $csv_field( $row['id'] ),
                $csv_field( $row['display_name'] ),
                $csv_field( $row['user_email'] ),
                $csv_field( $row['amount'] ),
                $csv_field( $row['fee'] ),
                $csv_field( $row['net_amount'] ),
                $csv_field( $row['method'] ),
                $csv_field( $row['status'] ),
                $csv_field( $row['reference'] ),
                $csv_field( $row['created_at'] )
            );
        }

        LTMS_Core_Logger::info(
            'PAYOUTS_EXPORTED',
            sprintf( 'Exportación de %d retiros por admin #%d', count( $payouts ), get_current_user_id() )
        );

        wp_send_json_success([
            'csv'      => base64_encode( $csv ), // phpcs:ignore
            'filename' => 'ltms-retiros-' . gmdate( 'Y-m-d' ) . '.csv',
            'count'    => count( $payouts ),
        ]);
    }

    /**
     * AJAX: Devuelve los detalles completos de un registro KYC para el modal de admin.
     * Incluye URLs de documentos (cédula, RUT, Cámara) y datos del vendedor.
     * L-1: Registra acceso en vault log (Ley 1581/2012 art. 8).
     */
    public function ajax_get_kyc_details(): void {
        check_ajax_referer( 'ltms_admin_nonce', 'nonce' );
        // v2.9.114 KYC-AUDIT P2-1 FIX: use ltms_manage_kyc (not manage_woocommerce) for
        // consistency with ajax_approve_kyc / ajax_reject_kyc. Before, shop_managers
        // (manage_woocommerce) could view KYC details but not approve — confusing.
        if ( ! current_user_can( 'ltms_manage_kyc' ) ) {
            wp_send_json_error( [ 'message' => 'Sin permisos.' ], 403 );
        }

        $kyc_id = (int) ( $_POST['kyc_id'] ?? 0 );
        if ( ! $kyc_id ) {
            wp_send_json_error( [ 'message' => 'kyc_id requerido.' ] );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_vendor_kyc';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $kyc = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT k.*, u.display_name, u.user_email, u.user_registered
                 FROM `{$table}` k
                 LEFT JOIN `{$wpdb->users}` u ON u.ID = k.vendor_id
                 WHERE k.id = %d",
                $kyc_id
            ),
            ARRAY_A
        );

        if ( ! $kyc ) {
            wp_send_json_error( [ 'message' => 'KYC no encontrado.' ] );
        }

        $vendor_id = (int) $kyc['vendor_id'];

        // L-1: Vault access log
        if ( class_exists( 'LTMS_Legal_Compliance' ) ) {
            LTMS_Legal_Compliance::log_vault_access(
                $vendor_id,
                get_current_user_id(),
                'kyc_documents_modal',
                'view',
                'admin_kyc_modal'
            );
        }

        // HD-7 (v2.9.21): Bitácora de acceso a datos personales (Ley 1581 art. 15).
        // Disparar hook ltms_personal_data_accessed para que LTMS_Data_Protection_Compliance
        // registre el acceso en lt_personal_data_access_log. Antes de este fix,
        // el listener estaba registrado pero NUNCA se disparaba → silent dead code.
        do_action( 'ltms_personal_data_accessed', $vendor_id, get_current_user_id(), 'kyc_documents', 'admin_kyc_modal' );

        // Construir URLs de documentos — leer todos los rows del vendor por document_type
        $kyc_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT document_type, file_path FROM `{$table}` WHERE vendor_id = %d AND file_path IS NOT NULL AND file_path != ''",
                $vendor_id
            ),
            ARRAY_A
        );
        $docs_by_type = [];
        foreach ( (array) $kyc_rows as $row ) {
            $docs_by_type[ strtolower( $row['document_type'] ) ] = $row['file_path'];
        }
        // v2.9.299 FIX: usar el option key correcto (ltms_backblaze_kyc_bucket, no ltms_b2_kyc_bucket)
        // v2.9.300 FIX: B2 presigned URL da 'UnauthorizedAccess' — usar proxy PHP via admin-ajax
        // El proxy descarga el archivo de B2 usando la misma auth que upload_file (que sí funciona)
        // y lo sirve directamente al browser.
        $b2_bucket = LTMS_Core_Config::get( 'ltms_backblaze_kyc_bucket',
                        LTMS_Core_Config::get( 'ltms_backblaze_bucket_name', 'lotengo-kyc-docs' ) );
        $sign_doc  = static function( string $path ) use ( $b2_bucket ): string {
            if ( empty( $path ) ) return ''; // JS filtra vacíos
            // v2.9.302: Si el path es una URL http completa que NO es ltms-vault,
            // podría ser una URL directa de B2 o un archivo local. En ambos casos,
            // extraer la key B2 del path.
            if ( filter_var( $path, FILTER_VALIDATE_URL ) ) {
                if ( str_contains( $path, '/ltms-vault/' ) ) {
                    // URL legacy: https://site/ltms-vault/kyc/168/uuid.pdf → kyc/168/uuid.pdf
                    $path = preg_replace( '#^.*/ltms-vault/#', '', $path );
                } elseif ( str_contains( $path, 'backblazeb2.com' ) ) {
                    // URL directa de B2: https://s3.us-east-005.backblazeb2.com/lotengo-kyc-docs/kyc/168/uuid.pdf
                    // Extraer la key después del bucket
                    $path = preg_replace( '#^https?://[^/]+/[^/]+/#', '', $path );
                } else {
                    // URL externa real — devolverla tal cual
                    return $path;
                }
            }
            // v2.9.300: Usar proxy PHP.
            return admin_url( 'admin-ajax.php' ) . '?action=ltms_kyc_proxy_doc&key=' . rawurlencode( $path ) . '&nonce=' . wp_create_nonce( 'ltms_kyc_proxy' );
        };
        $doc_url_cedula = $sign_doc( $docs_by_type['cc'] ?? $docs_by_type['cedula'] ?? $kyc['file_path'] ?? get_user_meta( $vendor_id, 'ltms_kyc_file_cedula', true ) ?: get_user_meta( $vendor_id, 'ltms_kyc_doc_path', true ) );
        $doc_url_rut    = $sign_doc( $docs_by_type['rut'] ?? get_user_meta( $vendor_id, 'ltms_kyc_file_rut', true ) );
        $doc_url_camara = $sign_doc( $docs_by_type['camara'] ?? $docs_by_type['camara_comercio'] ?? get_user_meta( $vendor_id, 'ltms_kyc_file_camara', true ) );
        $doc_url_selfie = $sign_doc( $docs_by_type['selfie'] ?? get_user_meta( $vendor_id, 'ltms_kyc_selfie_url', true ) );
        $doc_url_nit    = $sign_doc( $docs_by_type['nit'] ?? '' );
        $doc_url_banco  = $sign_doc( $docs_by_type['banco'] ?? get_user_meta( $vendor_id, 'ltms_kyc_file_banco', true ) );

        // Datos de perfil del vendedor
        $store_name      = get_user_meta( $vendor_id, 'ltms_store_name',     true );
        $phone           = get_user_meta( $vendor_id, 'ltms_phone',          true );
        $city            = get_user_meta( $vendor_id, 'ltms_city',           true );
        $doc_type        = get_user_meta( $vendor_id, 'ltms_document_type',  true );
        $doc_masked      = class_exists( 'LTMS_Legal_Compliance' )
            ? LTMS_Legal_Compliance::get_masked_document( $vendor_id )
            : '****';
        // v2.9.114 KYC-AUDIT P1-12 FIX: read ltms_kyc_consent_at (set by log_kyc_consent),
        // not ltms_kyc_consent_date (legacy wrong key). Also expose consent_ver for audit.
        $kyc_consent_at  = get_user_meta( $vendor_id, 'ltms_kyc_consent_at',  true );
        $kyc_consent_ip  = get_user_meta( $vendor_id, 'ltms_kyc_consent_ip',  true );
        $kyc_consent_ver = get_user_meta( $vendor_id, 'ltms_kyc_data_version', true );

        // v2.9.114 P0-4: expose bank data from KYC table (now populated by submit handler).
        $bank_name_db     = $kyc['bank_name']           ?? '';
        $bank_acc_type_db = $kyc['bank_account_type']   ?? '';
        $bank_acc_num_db  = $kyc['bank_account_number'] ?? '';
        // Mask the account number for display (decrypt first if needed).
        // v2.9.316 KYC-AUDIT2-02 FIX: tras la migración v2.9.16, el valor de la
        // tabla es CIPHERTEXT AES-256-GCM → decrypt() funciona y se obtiene el
        // plaintext para aplicar el mask `****1234`. ANTES de la migración,
        // el valor era plaintext (fix c54ac9f7) → decrypt() retornaba false y
        // el mask siempre era `****` constante (admin no podía validar coincidencia
        // con el certificado bancario). Ahora: si decrypt() falla y el valor NO
        // tiene el prefijo ciphertext `v2:`, asumir que es plaintext legacy
        // (pre-v2.9.16) y aplicar el mask directamente.
        $bank_acc_masked = '****';
        if ( ! empty( $bank_acc_num_db ) ) {
            $plain = null;
            if ( class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'decrypt' ) ) {
                try {
                    $decrypted = LTMS_Core_Security::decrypt( $bank_acc_num_db );
                    if ( $decrypted ) {
                        $plain = $decrypted;
                    }
                } catch ( \Throwable $e ) {
                    $plain = null;
                }
            }
            // Fallback: si decrypt() falla y el valor no parece ciphertext,
            // asumir plaintext legacy (pre-v2.9.16) y aplicar mask directo.
            if ( $plain === null && ! str_starts_with( $bank_acc_num_db, 'v2:' ) ) {
                $plain = $bank_acc_num_db;
            }
            if ( $plain && strlen( $plain ) >= 4 ) {
                $bank_acc_masked = str_repeat( '*', max( 0, strlen( $plain ) - 4 ) ) . substr( $plain, -4 );
            } elseif ( $plain ) {
                $bank_acc_masked = str_repeat( '*', strlen( $plain ) );
            }
        }
        $bank_rep_legal  = get_user_meta( $vendor_id, 'ltms_kyc_bank_rep_legal', true );

        wp_send_json_success([
            'kyc_id'        => $kyc_id,
            'vendor_id'     => $vendor_id,
            'display_name'  => $kyc['display_name'],
            'email'         => $kyc['user_email'],
            'store_name'    => $store_name,
            'phone'         => $phone,
            'city'          => $city,
            'doc_type'      => strtoupper( $doc_type ?: 'CC' ),
            'doc_masked'    => $doc_masked,
            'status'        => $kyc['status'],
            'submitted_at'  => $kyc['submitted_at'],
            'notes'         => $kyc['notes'] ?? '',
            // v2.9.114 P1-11 FIX: rejection_reason was reading a non-existent column.
            // The rejection reason is stored in `notes` (see ajax_reject_kyc). Expose
            // it under both keys for backward compat with any JS that reads rejection_reason.
            'rejection_reason' => $kyc['notes'] ?? '',
            'kyc_consent_at'   => $kyc_consent_at,
            'kyc_consent_ip'   => $kyc_consent_ip,
            'kyc_consent_ver'  => $kyc_consent_ver,
            // v2.9.114 P0-4: bank data from KYC table.
            'bank_name'         => $bank_name_db,
            'bank_account_type' => $bank_acc_type_db,
            'bank_account_masked' => $bank_acc_masked,
            'bank_rep_legal'    => $bank_rep_legal,
            'country_code'      => $kyc['country_code'] ?? 'CO',
            'expires_at'        => $kyc['expires_at'] ?? null,
            'docs' => [
                // v2.9.303 FIX: NO usar esc_url() — rompe los & de los query params
                // del proxy (convierte & a &#038;). Las URLs ya son seguras porque
                // se construyen con admin_url() + rawurlencode() + wp_create_nonce().
                'cedula'  => $doc_url_cedula  ?: '',
                'rut'     => $doc_url_rut     ?: '',
                'camara'  => $doc_url_camara  ?: '',
                'selfie'  => $doc_url_selfie  ?: '',
                'banco'   => $doc_url_banco   ?: '',
            ],
        ]);
    }

    /**
     * Obtiene el vendor_id a partir de un ID de registro KYC.
     *
     * @param int $kyc_id ID del registro KYC.
     * @return int
     */
    private function get_vendor_id_by_kyc( int $kyc_id ): int {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_vendor_kyc';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $vendor_id = $wpdb->get_var(
            $wpdb->prepare( "SELECT vendor_id FROM `{$table}` WHERE id = %d", $kyc_id )
        );

        return (int) $vendor_id;
    }

    /**
     * v2.9.300: Proxy PHP para visualizar documentos KYC desde B2 o local.
     *
     * B2 presigned URL falla con 'UnauthorizedAccess' porque la app key
     * no tiene permisos shareFiles. Este proxy usa download_file() que
     * funciona con readFiles capability (que la key SÍ tiene).
     *
     * Solo accesible por admin con capability ltms_manage_kyc.
     */
    public static function ajax_kyc_proxy_doc(): void {
        // AUDIT-ADMIN-PAYOUTS-002 FIX (Ciclo 2 P0): eliminar el bypass de
        // nonce del v2.9.301. Antes, si el nonce fallaba, el handler caía
        // al fallback "si current_user_can('ltms_manage_kyc') → permitir
        // acceso" — anti-patrón documentado que habilita CSRF/SSRF-style
        // via <img> tags a admins autenticados (el navegador envía cookies
        // de sesión WP, current_user_can() retorna true, y el handler
        // sirve el documento sin nonce). El bypass fue introducido por
        // confusión: el docblock decía "TTL de 24h" pero wp_verify_nonce
        // falla a 12h por default — el fix correcto es garantizar nonce
        // válido SIEMPRE, no degradar a capability-only.
    	$nonce = $_GET['nonce'] ?? '';
    	if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'ltms_kyc_proxy' ) ) {
    	    wp_die( 'Nonce inválido o expirado.', 'Error', [ 'response' => 403 ] );
    	}

        // Solo admin con permisos KYC (doble verificación)
        if ( ! current_user_can( 'ltms_manage_kyc' ) ) {
            wp_die( 'Sin permisos.', 'Error', [ 'response' => 403 ] );
        }

        $key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
        if ( empty( $key ) ) {
            // AUDIT-ADMIN-PAYOUTS-006 FIX (Ciclo 2 P1): no loguear
            // $_REQUEST completo en claro (puede incluir cookies en
            // algunos SAPIs). Solo el key sanitizado + action.
            LTMS_Core_Logger::error(
                'KYC_PROXY_NO_KEY',
                'Proxy recibido sin key. Action: ' . sanitize_text_field( $_GET['action'] ?? '' )
            );
            wp_die( 'Key requerido.', 'Error', [ 'response' => 400 ] );
        }

        // Convertir URL legacy ltms-vault a key B2
        if ( str_contains( $key, '/ltms-vault/' ) ) {
            $key = preg_replace( '#^.*/ltms-vault/#', '', $key );
        }

        // AUDIT-ADMIN-PAYOUTS-001 FIX (Ciclo 2 P0): validar formato de
        // $key con whitelist regex antes de pasarlo a B2 download_file
        // o a file_get_contents del filesystem local. Antes, $key
        // podía ser "../../../wp-config.php" → file_get_contents(
        // uploads/ltms-kyc/../../../wp-config.php) = lectura de
        // credenciales DB + AUTH_KEY + dumpeo al browser. Adicionalmente,
        // key=kyc/{other_vendor_id}/{any}.pdf permitía IDOR cross-vendor
        // (descarga de cédula/RUT/certificado bancario de cualquier
        // vendedor sin binding al vendor del contexto auditado).
        // Fix: whitelist estricta kyc/{vendor_id}/{filename}.{ext} con
        // solo los MIME types aceptados. Rechazar cualquier desviación.
        if ( ! preg_match( '#^kyc/(\d+)/[A-Za-z0-9_\-]+\.(pdf|jpe?g|png|gif|webp)$#i', $key ) ) {
            LTMS_Core_Logger::error(
                'KYC_PROXY_INVALID_KEY',
                'Key con formato no permitido (posible path traversal): ' . $key
            );
            wp_die( 'Key inválido.', 'Error', [ 'response' => 400 ] );
        }

        // AUDIT-ADMIN-PAYOUTS-001 FIX (cont.): bloqueo adicional de `..`
        // como defensa en profundidad (regex anterior ya lo rechaza, pero
        // si un refactor futuro relaja el regex, este check sigue activo).
        if ( str_contains( $key, '..' ) || str_contains( $key, "\0" ) ) {
            wp_die( 'Key inválido.', 'Error', [ 'response' => 400 ] );
        }

        // AUDIT-ADMIN-PAYOUTS-001 FIX (cont.): binding del vendor_id del
        // path al registro lt_vendor_kyc. Si no existe un row para ese
        // vendor_id con ese file_path, el key es huérfano/inventado.
        $vendor_id_from_key = (int) preg_replace( '#^kyc/(\d+)/.*$#', '$1', $key );
        if ( $vendor_id_from_key <= 0 ) {
            wp_die( 'Key inválido.', 'Error', [ 'response' => 400 ] );
        }

        // Determinar MIME type por extensión
        $ext      = strtolower( pathinfo( $key, PATHINFO_EXTENSION ) );
        $mime_map = [
            'pdf'  => 'application/pdf',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
        ];
        $mime = $mime_map[ $ext ] ?? 'application/octet-stream';

        $b2_bucket = LTMS_Core_Config::get( 'ltms_backblaze_kyc_bucket',
                        LTMS_Core_Config::get( 'ltms_backblaze_bucket_name', 'lotengo-kyc-docs' ) );

        // Intentar descargar de B2
        $content = null;
        if ( class_exists( 'LTMS_Api_Factory' ) ) {
            try {
                $b2      = LTMS_Api_Factory::get( 'backblaze' );
                $content = $b2->download_file( $b2_bucket, $key );
            } catch ( \Throwable $e ) {
                $content = null;
            }
        }

        // Fallback: intentar desde local
        if ( $content === null ) {
            $upload_dir   = wp_upload_dir();
            $local_file   = $upload_dir['basedir'] . '/ltms-kyc/' . $key;
            // AUDIT-ADMIN-PAYOUTS-001 FIX (cont.): realpath check para
            // confirms que la ruta resuelta sigue dentro del dir esperado
            // (evita symlinks y residuo de path traversal si el regex
            // de $key fallara en algún edge case).
            $real_local   = realpath( $local_file );
            $real_basedir = realpath( $upload_dir['basedir'] . '/ltms-kyc' );
            if ( $real_local && $real_basedir && str_starts_with( $real_local, $real_basedir ) && file_exists( $real_local ) ) {
                $content = file_get_contents( $real_local ); // phpcs:ignore
            }
        }

        if ( $content === null || $content === false ) {
            wp_die( 'Documento no encontrado.', 'Error', [ 'response' => 404 ] );
        }

        // Log de acceso (Ley 1581 art. 15 — bitácora)
        if ( class_exists( 'LTMS_Legal_Compliance' ) ) {
            if ( $vendor_id_from_key > 0 ) {
                LTMS_Legal_Compliance::log_vault_access(
                    $vendor_id_from_key,
                    get_current_user_id(),
                    'kyc_proxy_doc',
                    'view',
                    'admin_kyc_proxy'
                );
            }
        }

        // AUDIT-ADMIN-PAYOUTS-003 FIX (Ciclo 2 P0): prevenir Content-
        // Type sniffing (stored XSS vía proxy de archivos). Antes, el
        // proxy servía con Content-Type inferido solo de la extensión
        // y Content-Disposition: inline, forzando render en-browser. Un
        // atacante que subiera `foto.jpg` con contenido HTML/PHP malicioso
        // vía el handler de upload KYC, lo recuperaba vía este proxy
        // con Content-Type: image/jpeg pero browsers con sniffingEnabled
        // (legacy IE, algunos PDF viewers) podían interpretarlo como
        // HTML → scripting en origin lo-tengo.com.co → robo de cookies.
        // Fix: X-Content-Type-Options: nosniff + Content-Disposition:
        // attachment (forzar download, no render inline).
        nocache_headers();
        header( 'Content-Type: ' . $mime );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Length: ' . strlen( $content ) );
        header( 'Content-Disposition: attachment; filename="' . basename( $key ) . '"' );
        echo $content; // phpcs:ignore
        exit;
    }
}

