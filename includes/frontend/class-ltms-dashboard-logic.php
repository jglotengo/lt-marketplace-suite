<?php
/**
 * LTMS Dashboard Logic - Lógica del Panel de Vendedor
 *
 * Maneja toda la lógica PHP del dashboard SPA del vendedor:
 * - Renderizado del wrapper principal
 * - Handlers AJAX para las vistas del SPA
 * - Shortcode [ltms_vendor_dashboard]
 * - Handlers de formularios (producto, retiro, configuración)
 * - Endpoints REST para el panel
 *
 * @package    LTMS
 * @subpackage LTMS/includes/frontend
 * @version    1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Dashboard_Logic
 */
final class LTMS_Dashboard_Logic {

    use LTMS_Logger_Aware;

    /**
     * Registra los hooks de WordPress.
     *
     * @return void
     */
    public static function init(): void {
        $instance = new self();

        // Shortcode del dashboard
        add_shortcode( 'ltms_vendor_dashboard', [ $instance, 'render_dashboard_shortcode' ] );
        add_shortcode( 'ltms_vendor_store',     [ $instance, 'render_store_shortcode' ] );
        add_shortcode( 'ltms_vendor_orders',    [ $instance, 'render_orders_shortcode' ] );
        add_shortcode( 'ltms_vendor_wallet',    [ $instance, 'render_wallet_shortcode' ] );
        add_shortcode( 'ltms_vendor_kyc',       [ $instance, 'render_kyc_shortcode' ] );
        add_shortcode( 'ltms_vendor_insurance', [ $instance, 'render_insurance_shortcode' ] );
        add_shortcode( 'ltms_vendor_bookings',  [ $instance, 'render_bookings_shortcode' ] );  // M-QA-PAGES-01
        add_shortcode( 'ltms_vendor_rnt',       [ $instance, 'render_rnt_shortcode' ] );       // M-QA-PAGES-01
        add_shortcode( 'ltms_vendor_drivers',   [ $instance, 'render_drivers_shortcode' ] );   // v2.9.98

        // AJAX handlers autenticados
        add_action( 'wp_ajax_ltms_get_dashboard_data',    [ $instance, 'ajax_get_dashboard_data' ] );
        add_action( 'wp_ajax_ltms_get_orders_data',       [ $instance, 'ajax_get_orders_data' ] );
        add_action( 'wp_ajax_ltms_get_order_detail',      [ $instance, 'ajax_get_order_detail' ] );
        add_action( 'wp_ajax_ltms_update_order_status',   [ $instance, 'ajax_update_order_status' ] );
        // NOTE M-6 FIX: ltms_get_wallet_data y ltms_request_payout ya están registrados
        // en LTMS_Frontend_Payout_Handler (handler completo). Eliminados aquí para evitar conflicto.
        add_action( 'wp_ajax_ltms_get_notifications',     [ $instance, 'ajax_get_notifications' ] );
        add_action( 'wp_ajax_ltms_mark_notification_read', [ $instance, 'ajax_mark_notification_read' ] );
        add_action( 'wp_ajax_ltms_get_analytics_data',    [ $instance, 'ajax_get_analytics_data' ] );
        add_action( 'wp_ajax_ltms_submit_kyc',            [ $instance, 'ajax_submit_kyc' ] );
        // v2.9.114 KYC-AUDIT P0-9 FIX: do NOT register ajax_upload_kyc_document here.
        // LTMS_Media_Guard::init() (called earlier in kernel) already registers the same
        // action 'wp_ajax_ltms_upload_kyc_document' → handle_kyc_upload_ajax(). Both handlers
        // were running on every upload, with Media Guard winning (registered first) and the
        // Dashboard_Logic handler never executing. Worse: if Media Guard failed, Dashboard_Logic
        // would attempt to upload the file AGAIN (duplicate B2 upload). Removing this duplicate
        // registration eliminates the double-handler race and the dead code below.
        // ajax_upload_kyc_document() is kept for backward compat but is now dead code.

        // v1.6.0 — Nuevos módulos enterprise
        add_action( 'wp_ajax_ltms_get_insurance_data',    [ $instance, 'ajax_get_insurance_data' ] );
        add_action( 'wp_ajax_ltms_get_redi_data',         [ $instance, 'ajax_get_redi_data' ] );
        add_action( 'wp_ajax_ltms_adopt_redi_product',    [ $instance, 'ajax_adopt_redi_product' ] );
        add_action( 'wp_ajax_ltms_get_shipping_quotes',   [ $instance, 'ajax_get_shipping_quotes' ] );
        add_action( 'wp_ajax_nopriv_ltms_get_shipping_quotes', [ $instance, 'ajax_get_shipping_quotes' ] );

        // v2.9.31: Marketing — tracking de descargas de banners promocionales.
        add_action( 'wp_ajax_ltms_track_banner_download', [ $instance, 'ajax_track_banner_download' ] );

        // v2.9.31: PosGold — sincronización de catálogo.
        add_action( 'wp_ajax_ltms_save_posgold_credentials',   [ $instance, 'ajax_save_posgold_credentials' ] );
        add_action( 'wp_ajax_ltms_test_posgold_connection',     [ $instance, 'ajax_test_posgold_connection' ] );
        add_action( 'wp_ajax_ltms_sync_posgold_products',       [ $instance, 'ajax_sync_posgold_products' ] );
        add_action( 'wp_ajax_ltms_get_posgold_sync_status',     [ $instance, 'ajax_get_posgold_sync_status' ] );
        add_action( 'wp_ajax_ltms_save_posgold_categories',     [ $instance, 'ajax_save_posgold_categories' ] );
        add_action( 'wp_ajax_ltms_save_posgold_rules',          [ $instance, 'ajax_save_posgold_rules' ] );
        add_action( 'wp_ajax_ltms_save_posgold_seo',            [ $instance, 'ajax_save_posgold_seo' ] );
        add_action( 'wp_ajax_ltms_get_posgold_categories',      [ $instance, 'ajax_get_posgold_categories' ] );
        // POSGOLD-RECALC (2026-09-25): recálculo masivo de precios PosGold desde
        // el costo persistido en _ltms_posgold_cost (paridad PRICE-RECALC VTEX).
        add_action( 'wp_ajax_ltms_recalculate_posgold_prices', [ $instance, 'ajax_recalculate_posgold_prices' ] );

        // v2.9.323: VTEX — sincronización de catálogo (Catalog + Pricing + Inventory).
        add_action( 'wp_ajax_ltms_save_vtex_credentials',   [ $instance, 'ajax_save_vtex_credentials' ] );
        add_action( 'wp_ajax_ltms_test_vtex_connection',     [ $instance, 'ajax_test_vtex_connection' ] );
        add_action( 'wp_ajax_ltms_sync_vtex_products',       [ $instance, 'ajax_sync_vtex_products' ] );
        add_action( 'wp_ajax_ltms_get_vtex_sync_status',     [ $instance, 'ajax_get_vtex_sync_status' ] );
        add_action( 'wp_ajax_ltms_save_vtex_categories',     [ $instance, 'ajax_save_vtex_categories' ] );
        add_action( 'wp_ajax_ltms_save_vtex_rules',          [ $instance, 'ajax_save_vtex_rules' ] );
        add_action( 'wp_ajax_ltms_recalculate_vtex_prices',  [ $instance, 'ajax_recalculate_vtex_prices' ] );
        add_action( 'wp_ajax_ltms_save_vtex_seo',            [ $instance, 'ajax_save_vtex_seo' ] );
        add_action( 'wp_ajax_ltms_get_vtex_categories',      [ $instance, 'ajax_get_vtex_categories' ] );

        // v2.9.31: Activity Feed — endpoint faltante que causaba error AJAX en home del vendor.
        add_action( 'wp_ajax_ltms_get_activity_feed',           [ $instance, 'ajax_get_activity_feed' ] );

        // v2.9.31: Endpoints faltantes que causaban error "Algo salió mal" en el storefront.
        add_action( 'wp_ajax_ltms_backorder_notify',            [ $instance, 'ajax_backorder_notify' ] );
        add_action( 'wp_ajax_nopriv_ltms_backorder_notify',     [ $instance, 'ajax_backorder_notify' ] );
        add_action( 'wp_ajax_ltms_get_invoices',                [ $instance, 'ajax_get_invoices' ] );
        add_action( 'wp_ajax_ltms_review_helpful',              [ $instance, 'ajax_review_helpful' ] );
        add_action( 'wp_ajax_nopriv_ltms_review_helpful',       [ $instance, 'ajax_review_helpful' ] );
        add_action( 'wp_ajax_ltms_save_push_subscription',      [ $instance, 'ajax_save_push_subscription' ] );
        // v2.9.62 P2-22: Removido nopriv — push subscriptions requieren login.
        add_action( 'wp_ajax_ltms_submit_question',             [ $instance, 'ajax_submit_question' ] );
        add_action( 'wp_ajax_nopriv_ltms_submit_question',      [ $instance, 'ajax_submit_question' ] );
        add_action( 'wp_ajax_ltms_submit_return',               [ $instance, 'ajax_submit_return' ] );
        // v2.9.62 DEEP-AUDIT-002 P3-8: Removido wp_ajax_nopriv_ltms_submit_return (dead code).
        // ajax_submit_return() verifica get_current_user_id() — guests no pueden tener orders.

        // REST API endpoints del vendor dashboard
        add_action( 'rest_api_init', [ $instance, 'register_rest_routes' ] );

        // v2.9.72 P3-11: Inicializar PosGold Sync cron hook.
        if ( class_exists( 'LTMS_PosGold_Sync' ) && method_exists( 'LTMS_PosGold_Sync', 'init' ) ) {
            LTMS_PosGold_Sync::init();
        }

        // v2.9.323: Inicializar VTEX Sync cron hook.
        if ( class_exists( 'LTMS_Vtex_Sync' ) && method_exists( 'LTMS_Vtex_Sync', 'init' ) ) {
            LTMS_Vtex_Sync::init();
        }
    }

    /**
     * Renderiza el shortcode del dashboard.
     *
     * @param array $atts Atributos del shortcode.
     * @return string HTML del dashboard.
     */

    public function render_store_shortcode( array $atts = [] ): string {
        if ( ! is_user_logged_in() ) return $this->render_login_redirect();
        if ( ! LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) return $this->render_not_vendor_notice();
        ob_start();
        $view_path = LTMS_INCLUDES_DIR . 'frontend/views/view-home.php';
        if ( file_exists( $view_path ) ) include $view_path;
        return ob_get_clean();
    }

    public function render_orders_shortcode( array $atts = [] ): string {
        if ( ! is_user_logged_in() ) return $this->render_login_redirect();
        if ( ! LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) return $this->render_not_vendor_notice();
        ob_start();
        $view_path = LTMS_INCLUDES_DIR . 'frontend/views/view-orders.php';
        if ( file_exists( $view_path ) ) include $view_path;
        return ob_get_clean();
    }

    public function render_wallet_shortcode( array $atts = [] ): string {
        if ( ! is_user_logged_in() ) return $this->render_login_redirect();
        if ( ! LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) return $this->render_not_vendor_notice();
        ob_start();
        $view_path = LTMS_INCLUDES_DIR . 'frontend/views/view-wallet.php';
        if ( file_exists( $view_path ) ) include $view_path;
        return ob_get_clean();
    }

    public function render_kyc_shortcode( array $atts = [] ): string {
        if ( ! is_user_logged_in() ) return $this->render_login_redirect();
        if ( ! LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) return $this->render_not_vendor_notice();
        ob_start();
        $view_path = LTMS_INCLUDES_DIR . 'frontend/views/view-kyc.php';
        if ( file_exists( $view_path ) ) include $view_path;
        return ob_get_clean();
    }

    public function render_insurance_shortcode( array $atts = [] ): string {
        if ( ! is_user_logged_in() ) return $this->render_login_redirect();
        if ( ! LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) return $this->render_not_vendor_notice();
        ob_start();
        $view_path = LTMS_INCLUDES_DIR . 'frontend/views/view-insurance.php';
        if ( file_exists( $view_path ) ) include $view_path;
        return ob_get_clean();
    }
    /**
     * Shortcode [ltms_vendor_bookings] — M-QA-PAGES-01
     * Renderiza view-bookings.php directamente (sin pasar por el SPA del dashboard).
     * Útil si el admin crea una página con este shortcode como acceso directo.
     */
    public function render_bookings_shortcode( array $atts = [] ): string {
        if ( ! is_user_logged_in() ) return $this->render_login_redirect();
        if ( ! LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) return $this->render_not_vendor_notice();
        ob_start();
        $view_path = LTMS_INCLUDES_DIR . 'frontend/views/view-bookings.php';
        if ( file_exists( $view_path ) ) include $view_path;
        return ob_get_clean();
    }

    /**
     * Shortcode [ltms_vendor_drivers] — v2.9.98
     * Renderiza view-drivers.php directamente (sin pasar por el SPA del dashboard).
     * Útil si el admin crea una página con este shortcode como acceso directo
     * a la gestión de domiciliarios propios del vendedor.
     */
    public function render_drivers_shortcode( array $atts = [] ): string {
        if ( ! is_user_logged_in() ) return $this->render_login_redirect();
        if ( ! LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) return $this->render_not_vendor_notice();
        ob_start();
        $view_path = LTMS_INCLUDES_DIR . 'frontend/views/view-drivers.php';
        if ( file_exists( $view_path ) ) include $view_path;
        return ob_get_clean();
    }

    /**
     * Shortcode [ltms_vendor_rnt] — M-QA-PAGES-01
     * Renderiza el formulario RNT/SECTUR de LTMS_Business_Tourism_Compliance.
     */
    public function render_rnt_shortcode( array $atts = [] ): string {
        if ( ! is_user_logged_in() ) return $this->render_login_redirect();
        if ( ! LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) return $this->render_not_vendor_notice();
        ob_start();
        if ( class_exists( 'LTMS_Business_Tourism_Compliance' ) ) {
            LTMS_Business_Tourism_Compliance::render_account_rnt_form();
        }
        return ob_get_clean();
    }

    public function render_dashboard_shortcode( array $atts = [] ): string {
        // Verificar que el usuario esté autenticado y sea vendedor
        if ( ! is_user_logged_in() ) {
            return $this->render_login_redirect();
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            return $this->render_not_vendor_notice();
        }

        ob_start();
        $view_path = LTMS_INCLUDES_DIR . 'frontend/views/dashboard-wrapper.php';
        if ( file_exists( $view_path ) ) {
            include $view_path;
        }
        return ob_get_clean();
    }

    /**
     * AJAX: Datos del Home del dashboard (métricas, ventas recientes).
     *
     * @return void
     */
    public function ajax_get_dashboard_data(): void {
                // SEC-4 FIX (v2.9.26): auth required.
                if ( ! is_user_logged_in() ) { wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 ); }
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        // v2.9.60 UX-06: Si el perfil está incompleto (Google OAuth path),
        // devolver flag para que el JS redirija al wizard de completado.
        $profile_incomplete = get_user_meta( $user_id, 'ltms_profile_incomplete', true );
        if ( $profile_incomplete ) {
            wp_send_json_success( [
                'profile_incomplete' => true,
                'message' => __( 'Debes completar tu perfil antes de continuar.', 'ltms' ),
                'redirect' => home_url( '/registro-vendedor/?complete_profile=1' ),
            ] );
        }

        $data = $this->get_vendor_home_metrics( $user_id );
        wp_send_json_success( $data );
    }

    /**
     * AJAX: Datos de pedidos del vendedor con paginación.
     *
     * @return void
     */
    public function ajax_get_orders_data(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        $page     = max( 1, (int) ( $_POST['page'] ?? 1 ) ); // phpcs:ignore
        $per_page = min( 50, max( 10, (int) ( $_POST['per_page'] ?? 20 ) ) ); // phpcs:ignore
        $status   = sanitize_text_field( $_POST['status'] ?? '' ); // phpcs:ignore
        // v2.9.89 P2: Date range filter + search
        $date_filter = sanitize_text_field( $_POST['date_filter'] ?? '' ); // phpcs:ignore
        $search   = sanitize_text_field( $_POST['search'] ?? '' ); // phpcs:ignore

        $orders = $this->get_vendor_orders( $user_id, $page, $per_page, $status, $date_filter, $search );
        wp_send_json_success( $orders );
    }

    /**
     * AJAX: Datos de la billetera y movimientos.
     *
     * @return void
     */
    public function ajax_get_wallet_data(): void {
                // SEC-4 FIX (v2.9.26): auth required.
                if ( ! is_user_logged_in() ) { wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 ); }
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        $wallet       = LTMS_Business_Wallet::get_or_create( $user_id );
        $transactions = $this->get_wallet_transactions( $user_id );

        wp_send_json_success([
            'balance'      => (float) $wallet['balance'],
            'held'         => (float) ( $wallet['balance_pending'] ?? $wallet['balance_reserved'] ?? 0 ),
            // DR2-P2-02: balance ya es disponible tras hold(); no restar pending dos veces.
            'available'    => (float) $wallet['balance'],
            'currency'     => LTMS_Core_Config::get_currency(),
            'formatted'    => LTMS_Utils::format_money( (float) $wallet['balance'] ),
            'transactions' => $transactions,
        ]);
    }

    /**
     * AJAX: Solicitar retiro de fondos.
     *
     * @return void
     */
    public function ajax_request_payout(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $user_id    = get_current_user_id();
        $amount     = (float) ( $_POST['amount'] ?? 0 ); // phpcs:ignore
        $account_id = sanitize_text_field( $_POST['bank_account_id'] ?? '' ); // phpcs:ignore
        $method     = sanitize_text_field( $_POST['method'] ?? 'bank_transfer' ); // phpcs:ignore
        $request_id = sanitize_text_field( $_POST['request_id'] ?? '' ); // phpcs:ignore

        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) || $amount <= 0 ) {
            wp_send_json_error( __( 'Datos inválidos.', 'ltms' ) );
        }

        $result = LTMS_Payout_Scheduler::create_request( $user_id, $amount, $account_id, $method, $request_id );
        wp_send_json( $result );
    }

    /**
     * AJAX: Obtener notificaciones no leídas.
     *
     * @return void
     */
    public function ajax_get_notifications(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        // HI-8 FIX: capability check — notifications are vendor-only data.
        // Without this, any logged-in user could read the notification stream
        // for their own user_id (even if they are not a vendor) and pollute
        // the notifications table via other endpoints.
        if ( ! ( class_exists( 'LTMS_Utils' ) && LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) && ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions', 'ltms' ) ], 403 );
        }

        $user_id = get_current_user_id();
        $since   = sanitize_text_field( $_POST['since'] ?? '' ); // phpcs:ignore

        global $wpdb;
        $table = $wpdb->prefix . 'lt_notifications';

        $where_sql = 'WHERE user_id = %d AND is_read = 0';
        $args      = [ $user_id ];

        if ( $since ) {
            $where_sql .= ' AND created_at > %s';
            $args[]     = $since;
        }

        $args[] = 20; // LIMIT placeholder

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $notifications = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, type, title, message, data, created_at FROM `{$table}` {$where_sql} ORDER BY created_at DESC LIMIT %d",
                ...$args
            ),
            ARRAY_A
        );

        // M-15 FIX: devolver el total REAL de no leídas (sin filtro `since`) para que el badge
        // del topbar siempre refleje el número correcto y se ponga en 0 cuando no hay ninguna.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $total_unread = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE user_id = %d AND is_read = 0",
                $user_id
            )
        );

        wp_send_json_success([
            'notifications' => $notifications,
            'count'         => $total_unread,    // Total real para el badge del topbar
            'new_count'     => count( $notifications ), // Nuevas desde `since` para renderizar
        ]);
    }

    /**
     * AJAX: Marcar notificación como leída.
     *
     * @return void
     */
    public function ajax_mark_notification_read(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        // HI-8 FIX: capability check — marking notifications as read is a
        // vendor-only action.
        if ( ! ( class_exists( 'LTMS_Utils' ) && LTMS_Utils::is_ltms_vendor( get_current_user_id() ) ) && ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions', 'ltms' ) ], 403 );
        }

        $user_id         = get_current_user_id();
        $notification_id = (int) ( $_POST['notification_id'] ?? 0 ); // phpcs:ignore

        if ( ! $notification_id ) {
            wp_send_json_error( [ 'message' => __( 'ID de notificación inválido.', 'ltms' ) ] );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_notifications';

        // v2.9.119 NOTIFICATIONS-AUDIT P1-2 FIX: verify the notification belongs to the user.
        // Before, the WHERE clause included user_id (so 0 rows affected if mismatch), but
        // the handler returned success regardless — the frontend would think it was marked
        // read when it wasn't. Now we check affected rows and return error if 0.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $updated = $wpdb->update(
            $table,
            [ 'is_read' => 1, 'read_at' => LTMS_Utils::now_utc() ],
            [ 'id' => $notification_id, 'user_id' => $user_id, 'is_read' => 0 ],
            [ '%d', '%s' ],
            [ '%d', '%d', '%d' ]
        );

        if ( false === $updated ) {
            wp_send_json_error( [ 'message' => __( 'Error al marcar la notificación.', 'ltms' ) ] );
        }
        if ( 0 === $updated ) {
            // Either the notification doesn't exist, belongs to another user, or was already read.
            wp_send_json_error( [ 'message' => __( 'Notificación no encontrada o ya leída.', 'ltms' ) ] );
        }

        wp_send_json_success();
    }


    /**
     * AJAX: Envía la solicitud de verificación KYC del vendedor.
     *
     * Inserta o actualiza el registro en lt_vendor_kyc y actualiza
     * el user meta ltms_kyc_status a 'pending'.
     *
     * @return void
     */
    /**
     * AJAX: Sube un documento KYC a Backblaze B2 (bucket lotengo-kyc-docs, privado).
     *
     * El JS llama a este endpoint ANTES de ltms_submit_kyc para obtener las rutas
     * de los archivos en el vault. Valida tipo/tamaño, sube con firma AWS Sig V4
     * y devuelve la ruta en el bucket para que el frontend la adjunte al submit.
     *
     * Bucket:  lotengo-kyc-docs (privado, endpoint s3.us-east-005.backblazeb2.com)
     * Key:     kyc/{vendor_id}/{timestamp}_{original_sanitized_name}
     * Acceso:  sólo vía URL pre-firmada (1 hora) — nunca URL pública directa.
     *
     * @return void  Responde con wp_send_json_success/error.
     */
    public function ajax_upload_kyc_document(): void {
                // SEC-4 FIX (v2.9.26): auth required.
                if ( ! is_user_logged_in() ) { wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 ); }
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $vendor_id = get_current_user_id();
        if ( ! $vendor_id || ! LTMS_Utils::is_ltms_vendor( $vendor_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        // ── Validar archivo recibido ──────────────────────────────────────────
        if ( empty( $_FILES['kyc_doc'] ) || UPLOAD_ERR_OK !== $_FILES['kyc_doc']['error'] ) { // phpcs:ignore
            $upload_err = $_FILES['kyc_doc']['error'] ?? -1; // phpcs:ignore
            $err_map = [
                UPLOAD_ERR_INI_SIZE   => 'El archivo supera el límite del servidor.',
                UPLOAD_ERR_FORM_SIZE  => 'El archivo supera el límite del formulario.',
                UPLOAD_ERR_NO_FILE    => 'No se recibió ningún archivo.',
            ];
            wp_send_json_error( $err_map[ $upload_err ] ?? 'Error al recibir el archivo (código ' . $upload_err . ').' );
        }

        $tmp_path  = $_FILES['kyc_doc']['tmp_name']; // phpcs:ignore
        $orig_name = sanitize_file_name( $_FILES['kyc_doc']['name'] ); // phpcs:ignore
        $file_size = (int) $_FILES['kyc_doc']['size']; // phpcs:ignore

        // Máx 10 MB
        if ( $file_size > 10 * 1024 * 1024 ) {
            wp_send_json_error( __( 'El archivo supera el límite de 10 MB.', 'ltms' ) );
        }

        // Tipos permitidos: imagen o PDF
        $allowed_mimes = [ 'image/jpeg', 'image/png', 'image/webp', 'application/pdf' ];
        $mime          = mime_content_type( $tmp_path );
        if ( ! in_array( $mime, $allowed_mimes, true ) ) {
            wp_send_json_error( __( 'Tipo de archivo no permitido. Solo JPG, PNG, WEBP o PDF.', 'ltms' ) );
        }

        // ── Leer contenido binario ────────────────────────────────────────────
        $content = file_get_contents( $tmp_path ); // phpcs:ignore
        if ( false === $content ) {
            wp_send_json_error( __( 'No se pudo leer el archivo temporal.', 'ltms' ) );
        }

        // ── Construir clave en el bucket ──────────────────────────────────────
        // v2.9.63 DEEP-AUDIT-002 P2-8: Añadir sufijo random para evitar colisiones
        // cuando se suben múltiples archivos en el mismo segundo.
        $ext       = pathinfo( $orig_name, PATHINFO_EXTENSION );
        $safe_name = preg_replace( '/[^a-zA-Z0-9_\-]/', '_', pathinfo( $orig_name, PATHINFO_FILENAME ) );
        $random_suffix = wp_generate_password( 6, false );
        $key       = sprintf( 'kyc/%d/%d_%s_%s.%s', $vendor_id, time(), $random_suffix, $safe_name, $ext );

        // ── Subir a Backblaze B2 ──────────────────────────────────────────────
        try {
            $b2 = new LTMS_Api_Backblaze();

            // Bucket KYC privado — lotengo-kyc-docs
            $kyc_bucket = LTMS_Core_Config::get( 'ltms_backblaze_kyc_bucket', 'lotengo-kyc-docs' );

            $result = $b2->upload_file(
                $kyc_bucket,
                $key,
                $content,
                $mime,
                [
                    'vendor-id'   => (string) $vendor_id,
                    'doc-type'    => 'kyc',
                    'upload-date' => gmdate( 'Y-m-d' ),
                ]
            );

            // Log vault de acceso
            if ( class_exists( 'LTMS_Legal_Compliance' ) ) {
                LTMS_Legal_Compliance::log_vault_access(
                    $vendor_id,
                    $vendor_id,
                    'kyc_document_upload',
                    LTMS_Legal_Compliance::VAULT_OP_UPLOAD,
                    'ajax_upload_kyc_document'
                );
            }

            wp_send_json_success( [
                'file_path' => $result['Key'],
                'vault_url' => $result['Location'],
                'bucket'    => $result['Bucket'],
                'mime'      => $mime,
                'size'      => $file_size,
            ] );

        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::error(
                'KYC_UPLOAD_FAILED',
                sprintf( 'Error subiendo doc KYC para vendor #%d: %s', $vendor_id, $e->getMessage() ),
                [ 'vendor_id' => $vendor_id, 'key' => $key ]
            );
            wp_send_json_error(
                __( 'Error al almacenar el documento. Por favor intenta de nuevo.', 'ltms' ) .
                ( defined( 'WP_DEBUG' ) && WP_DEBUG ? ' (' . esc_html( $e->getMessage() ) . ')' : '' ) // EXCMSG-FIX (AUDIT-EXCMSG-FRONTEND-001, P1)
            );
        }
    }

    public function ajax_submit_kyc(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $vendor_id = get_current_user_id();
        if ( ! $vendor_id || ! LTMS_Utils::is_ltms_vendor( $vendor_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_vendor_kyc';

        // v2.9.114 KYC-AUDIT P0-8: country from vendor meta (not site-wide constant).
        // Vendor may be MX registering on CO site; KYC record must reflect their country.
        $vendor_country = strtoupper( (string) get_user_meta( $vendor_id, 'ltms_country', true ) );
        if ( ! in_array( $vendor_country, [ 'CO', 'MX' ], true ) ) {
            $vendor_country = strtoupper( LTMS_Core_Config::get_country() );
        }
        $is_mx = ( 'MX' === $vendor_country );

        // Sanitise inputs
        $full_name       = sanitize_text_field( wp_unslash( $_POST['full_name']       ?? '' ) ); // phpcs:ignore
        $document_type   = sanitize_key(        $_POST['document_type']   ?? 'cc' );             // phpcs:ignore
        $document_number = sanitize_text_field( wp_unslash( $_POST['document_number'] ?? '' ) ); // phpcs:ignore
        $file_path        = sanitize_text_field( wp_unslash( $_POST['file_path']        ?? '' ) ); // phpcs:ignore
        $file_path_rut    = sanitize_text_field( wp_unslash( $_POST['file_path_rut']    ?? '' ) ); // phpcs:ignore
        $file_path_camara = sanitize_text_field( wp_unslash( $_POST['file_path_camara'] ?? '' ) ); // phpcs:ignore
        $file_path_banco  = sanitize_text_field( wp_unslash( $_POST['file_path_banco']  ?? '' ) ); // phpcs:ignore

        // KYC-CAMARA-PN-EXEMPT-2026-08-03: número + vencimiento matrícula
        // Cámara de Comercio. Solo para persona jurídica (NIT). La UI
        // (view-kyc.php) solo los envía si document_type='nit'.
        $camara_comercio_number  = sanitize_text_field( wp_unslash( $_POST['camara_comercio_number']  ?? '' ) ); // phpcs:ignore
        $camara_comercio_expires = sanitize_text_field( wp_unslash( $_POST['camara_comercio_expires'] ?? '' ) ); // phpcs:ignore
        if ( ! empty( $camara_comercio_expires ) ) {
            $camara_comercio_expires = gmdate( 'Y-m-d', strtotime( $camara_comercio_expires ) );
        }

        // v2.9.114 KYC-AUDIT P0-7: cédula/ID file_path is mandatory.
        // Before, the JS only blocked submit if banco (bank cert) was missing. The PHP
        // handler did not check $file_path at all, so a vendor could submit KYC without
        // uploading any ID document. Now we enforce it server-side.
        if ( empty( $file_path ) ) {
            wp_send_json_error( __( 'Debes subir tu documento de identidad (cédula/INE/pasaporte).', 'ltms' ) );
        }

        // v2.9.114 KYC-AUDIT P0-1 FIX: IDOR path check must accept both bare B2 keys
        // ('kyc/{vid}/uuid.pdf') AND vault URLs ('https://site/ltms-vault/kyc/{vid}/uuid.pdf').
        // Before, only bare keys passed validation, but the upload handler returns vault URLs,
        // so EVERY submit was blocked with "Error de seguridad: archivo no válido".
        $expected_segment = 'kyc/' . $vendor_id . '/';
        $paths_to_check = [ $file_path, $file_path_rut, $file_path_camara, $file_path_banco ];
        foreach ( $paths_to_check as $path ) {
            if ( ! empty( $path ) && strpos( $path, $expected_segment ) === false ) {
                LTMS_Core_Logger::security(
                    'KYC_IDOR_ATTEMPT',
                    sprintf( 'Vendor #%d intentó usar path que no le pertenece: %s', $vendor_id, $path )
                );
                wp_send_json_error( __( 'Error de seguridad: archivo no válido.', 'ltms' ), 403 );
            }
        }

        // KYC-BANCO-1: Certificación bancaria — representante legal
        $bank_rep_legal_name = sanitize_text_field( wp_unslash( $_POST['bank_rep_legal_name'] ?? '' ) ); // phpcs:ignore
        $bank_name           = sanitize_text_field( wp_unslash( $_POST['bank_name']           ?? '' ) ); // phpcs:ignore
        $bank_account_number = sanitize_text_field( wp_unslash( $_POST['bank_account_number'] ?? '' ) ); // phpcs:ignore
        // v2.9.114 KYC-AUDIT P1-3: Bank account type (savings/checking/clabe).
        $bank_account_type = sanitize_key( $_POST['bank_account_type'] ?? '' ); // phpcs:ignore
        if ( ! in_array( $bank_account_type, [ 'ahorros', 'corriente', 'clabe', 'otro' ], true ) ) {
            $bank_account_type = $is_mx ? 'clabe' : 'ahorros';
        }

        // v2.9.114 KYC-AUDIT P0-6 FIX: Country-aware document type whitelist.
        // Before, allowed_types was always [cc,ce,nit,passport]; MX vendors sending
        // 'rfc' or 'curp' had their type silently overwritten to 'cc' (Colombian),
        // which then failed the CC regex and blocked all MX submissions.
        $co_types = [ 'cc', 'ce', 'nit', 'passport' ];
        $mx_types = [ 'rfc', 'curp', 'passport' ];
        $allowed_types = $is_mx ? $mx_types : $co_types;
        if ( ! in_array( $document_type, $allowed_types, true ) ) {
            $document_type = $is_mx ? 'rfc' : 'cc';
        }

        if ( empty( $full_name ) || empty( $document_number ) ) {
            wp_send_json_error( __( 'El nombre completo y número de documento son obligatorios.', 'ltms' ) );
        }

        // v2.9.114 KYC-AUDIT P0-6/P0-7 FIX: Document number validation by type AND country.
        // Added MX types (RFC 12-13 alnum, CURP 18 alnum) which were missing entirely.
        $doc_clean = preg_replace( '/[\s\-\.]/', '', $document_number );
        $doc_valid = true;
        switch ( $document_type ) {
            case 'cc':       // Cédula de Ciudadanía Colombia: 6-10 dígitos
            case 'ce':       // Cédula de Extranjería: 6-12 dígitos
                $doc_valid = (bool) preg_match( '/^\d{6,12}$/', $doc_clean );
                break;
            case 'nit':      // NIT: 8-11 dígitos + posible dígito de verificación
                $doc_valid = (bool) preg_match( '/^\d{8,11}$/', $doc_clean );
                break;
            case 'passport': // Pasaporte: 6-20 alfanuméricos
                $doc_valid = (bool) preg_match( '/^[A-Z0-9]{6,20}$/i', $doc_clean );
                break;
            case 'rfc':      // MX RFC: 12 (PF) o 13 (PM) alfanuméricos
                $doc_valid = (bool) preg_match( '/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/i', $document_number );
                break;
            case 'curp':     // MX CURP: 18 alfanuméricos
                $doc_valid = (bool) preg_match( '/^[A-Z]{4}\d{6}[HM][A-Z]{5}[A-Z0-9]{2}$/i', $document_number );
                break;
        }
        if ( ! $doc_valid ) {
            wp_send_json_error( sprintf(
                /* translators: %s: tipo de documento */
                __( 'Número de documento inválido para el tipo %s. Verifica el formato.', 'ltms' ),
                strtoupper( $document_type )
            ) );
        }

        // v2.9.114 KYC-AUDIT P1-9 FIX: MX CLABE must be exactly 18 digits.
        // Before, the regex was /^\d{6,20}$/ which accepted any 6-20 digit number,
        // allowing malformed CLABEs that would fail at the bank.
        $bank_acc_clean = preg_replace( '/[\s\-]/', '', $bank_account_number );
        if ( $is_mx ) {
            if ( ! preg_match( '/^\d{18}$/', $bank_acc_clean ) ) {
                wp_send_json_error( __( 'CLABE interbancaria inválida. Debe tener exactamente 18 dígitos.', 'ltms' ) );
            }
        } else {
            if ( ! preg_match( '/^\d{6,20}$/', $bank_acc_clean ) ) {
                wp_send_json_error( __( 'Número de cuenta bancaria inválido. Debe tener entre 6 y 20 dígitos.', 'ltms' ) );
            }
        }

        // KYC-BANCO-1: Validar datos bancarios obligatorios (certificación representante legal)
        if ( empty( $bank_rep_legal_name ) || empty( $bank_name ) || empty( $bank_account_number ) || empty( $file_path_banco ) ) {
            wp_send_json_error( __( 'La certificación bancaria es obligatoria: nombre del representante legal, entidad bancaria, número de cuenta y archivo del certificado.', 'ltms' ) );
        }

        // v2.9.114 KYC-AUDIT P0-2 FIX: Persist sanitary registration fields submitted via JS.
        // The render_sanitary_registration_fields() listener adds INVIMA/COFEPRIS inputs to
        // the form, but the JS submit was not sending them, so validate_sanitary_registration()
        // always returned false → no restaurant could ever get KYC approved.
        $is_restaurant = get_user_meta( $vendor_id, 'ltms_is_restaurant', true ) === 'yes';
        if ( $is_restaurant ) {
            $sanitary_reg      = sanitize_text_field( wp_unslash( $_POST['sanitary_registration'] ?? '' ) ); // phpcs:ignore
            $sanitary_expires  = sanitize_text_field( wp_unslash( $_POST['sanitary_registration_expires'] ?? '' ) ); // phpcs:ignore
            if ( empty( $sanitary_reg ) || empty( $sanitary_expires ) ) {
                wp_send_json_error( __( 'El registro sanitario (INVIMA/COFEPRIS) y su fecha de vencimiento son obligatorios para restaurantes.', 'ltms' ) );
            }
            // Validate date format and not expired.
            $exp_ts = strtotime( $sanitary_expires );
            if ( ! $exp_ts || $exp_ts < time() ) {
                wp_send_json_error( __( 'La fecha de vencimiento del registro sanitario es inválida o ya está vencida.', 'ltms' ) );
            }
            update_user_meta( $vendor_id, 'ltms_sanitary_registration',          $sanitary_reg );
            update_user_meta( $vendor_id, 'ltms_sanitary_registration_expires',  $sanitary_expires );
        }

        // v2.9.68 DEEP-AUDIT-002 P1-12: Flag mismatch entre rep_legal_name y nombre del vendor.
        // No bloquear el submit, pero registrar como 'notes' para que el admin lo revise.
        $vendor_user = get_userdata( $vendor_id );
        $vendor_full_name = trim( ( $vendor_user->first_name ?? '' ) . ' ' . ( $vendor_user->last_name ?? '' ) );
        $name_mismatch_note = '';
        if ( ! empty( $vendor_full_name ) && ! empty( $bank_rep_legal_name ) ) {
            // Comparación case-insensitive, ignorando acentos.
            $name1 = strtolower( $this->remove_accents( $vendor_full_name ) );
            $name2 = strtolower( $this->remove_accents( $bank_rep_legal_name ) );
            if ( $name1 !== $name2 && strpos( $name1, $name2 ) === false && strpos( $name2, $name1 ) === false ) {
                $name_mismatch_note = sprintf(
                    __( 'ATENCIÓN: El nombre del representante legal (%s) no coincide con el nombre registrado del vendedor (%s). Verificar identidad.', 'ltms' ),
                    $bank_rep_legal_name,
                    $vendor_full_name
                );
            }
        }

        // Block re-submission if already approved or pending
        $existing = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, status FROM `{$table}` WHERE vendor_id = %d ORDER BY id DESC LIMIT 1",
            $vendor_id
        ) );

        if ( $existing && in_array( $existing->status, [ 'approved', 'pending' ], true ) ) {
            $msg = 'pending' === $existing->status
                ? __( 'Ya tienes una solicitud en revisión.', 'ltms' )
                : __( 'Tu identidad ya fue verificada.', 'ltms' );
            wp_send_json_error( $msg );
        }

        // Insert KYC record
        // v2.9.68 P1-12: Incluir notes con mismatch flag si existe.
        // v2.9.114 KYC-AUDIT P0-4 FIX: persist ALL KYC table fields (bank_name, bank_account_number,
        // bank_account_type, tax_regime, ciiu_code, etc.) so the table is the single source of
        // truth. Before, only the cédula file_path and basic fields were saved; bank data went
        // only to user_meta, causing ajax_approve_kyc() to read null values and skip bank sync.
        $kyc_notes = $name_mismatch_note ?: '';

        // v2.9.298 FIX intentó resolver overflow VARCHAR(50) del ciphertext AES-256-GCM
        // guardando plaintext en la tabla y el ciphertext en user_meta
        // `ltms_kyc_bank_account_encrypted`. PERO eso rompió el contrato del handler
        // `approve_kyc` (copia la tabla → `ltms_bank_account_number` user_meta) que
        // TODOS los consumers esperan CIFrada. Resultado: PII en plaintext en user_meta
        // (violación Ley 1581 art. 11) y `decrypt(plaintext)` fallando en silencio en
        // payout-scheduler / commission-writer / view-wallet / view-settings.
        //
        // v2.9.316 FIX (KYC-AUDIT2-01): ALTER TABLE VARCHAR(80) permite guardar el
        // ciphertext directamente en la tabla — single source of truth restaurado.
        // El user_meta `ltms_kyc_bank_account_encrypted` queda obsoleto (mantenido
        // para back-compat con cualquier script externo que lo lea).
        $bank_account_to_store = $bank_account_number; // default: plaintext si encrypt no disponible
        if ( class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'encrypt' ) ) {
            $encrypted_acc = LTMS_Core_Security::encrypt( $bank_account_number );
            if ( $encrypted_acc ) {
                $bank_account_to_store = $encrypted_acc; // ciphertext → tabla
                // Mantener user_meta legacy por back-compat (sólo lectura externa).
                update_user_meta( $vendor_id, 'ltms_kyc_bank_account_encrypted', $encrypted_acc );
            }
        }

        // Compute file hash for dedup / forensic matching.
        // v2.9.114 P0-4: file_hash is best-effort. We read from lt_media_files
        // (populated by LTMS_Media_Guard::handle_kyc_upload at upload time). If the
        // record isn't found (e.g. legacy file from before media-guard existed), we
        // leave file_hash as NULL — the KYC submit is not blocked.
        $file_hash = '';
        if ( ! empty( $file_path ) ) {
            $media_table = $wpdb->prefix . 'lt_media_files';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $file_hash = (string) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT file_hash FROM `{$media_table}` WHERE file_key = %s LIMIT 1",
                    $this->extract_b2_key_from_path( $file_path )
                )
            );
        }

        $insert_data = [
            'vendor_id'           => $vendor_id,
            'document_type'       => $document_type,
            'document_number'     => $document_number,
            'full_name'           => $full_name,
            'file_path'           => $file_path,
            'file_hash'           => $file_hash ?: null,
            'status'              => 'pending',
            'submitted_at'        => current_time( 'mysql' ),
            'country_code'        => $vendor_country,
            'notes'               => $kyc_notes,
            // v2.9.114 P0-4: bank fields persisted to KYC table.
            'bank_name'           => $bank_name,
            'bank_account_type'   => $bank_account_type,
            'bank_account_number' => $bank_account_to_store,
        ];
        $insert_format = [ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ];

        // MX-specific fields (RFC/CURP/CLABE/domicilio fiscal).
        if ( $is_mx ) {
            $insert_data['rfc_mx']              = ( 'rfc' === $document_type )      ? $document_number : '';
            $insert_data['curp_mx']             = ( 'curp' === $document_type )     ? $document_number : '';
            $insert_data['clabe_mx']            = $bank_acc_clean;
            $insert_data['fiscal_regime_mx']    = sanitize_text_field( wp_unslash( $_POST['fiscal_regime_mx'] ?? '' ) ); // phpcs:ignore
            $insert_data['domicilio_fiscal_mx'] = sanitize_text_field( wp_unslash( $_POST['domicilio_fiscal_mx'] ?? '' ) ); // phpcs:ignore
            $insert_format[] = '%s';
            $insert_format[] = '%s';
            $insert_format[] = '%s';
            $insert_format[] = '%s';
            $insert_format[] = '%s';
        }

        $inserted = $wpdb->insert( $table, $insert_data, $insert_format );

        if ( false === $inserted ) {
            // v2.9.297: Log del error exacto de MySQL para diagnosticar.
            // Antes, el error era silencioso — el usuario solo veía 'Error al guardar'.
            $db_error = $wpdb->last_error;
            LTMS_Core_Logger::error(
                'KYC_SUBMIT_DB_ERROR',
                sprintf(
                    'Vendor #%d KYC insert failed. DB error: %s. Data keys: %s. Format count: %d. Data count: %d.',
                    $vendor_id,
                    $db_error ?: '(empty)',
                    implode( ',', array_keys( $insert_data ) ),
                    count( $insert_format ),
                    count( $insert_data )
                )
            );

            // v2.9.297: Si el error es por columnas faltantes, intentar insertar
            // solo las columnas que existen en la tabla.
            $existing_cols = $wpdb->get_col( "DESCRIBE `{$table}`", 0 );
            if ( ! empty( $existing_cols ) ) {
                $filtered_data  = [];
                $filtered_format = [];
                foreach ( $insert_data as $key => $val ) {
                    if ( in_array( $key, $existing_cols, true ) ) {
                        $filtered_data[ $key ]  = $val;
                        $filtered_format[]      = $insert_format[ array_search( $key, array_keys( $insert_data ), true ) ];
                    }
                }
                if ( count( $filtered_data ) < count( $insert_data ) ) {
                    LTMS_Core_Logger::info(
                        'KYC_SUBMIT_RETRY',
                        sprintf(
                            'Retrying with %d columns (original: %d). Missing: %s',
                            count( $filtered_data ),
                            count( $insert_data ),
                            implode( ',', array_diff( array_keys( $insert_data ), $existing_cols ) )
                        )
                    );
                    $inserted = $wpdb->insert( $table, $filtered_data, $filtered_format );
                }
            }

            if ( false === $inserted ) {
                wp_send_json_error(
                    sprintf(
                        /* translators: %s: database error message */
                        __( 'Error al guardar la solicitud: %s. Contacta soporte si el problema persiste.', 'ltms' ),
                        $db_error ?: 'error desconocido'
                    )
                );
            }
        }

        // Sync user meta so dashboard/settings show correct status immediately
        update_user_meta( $vendor_id, 'ltms_kyc_status', 'pending' );
        update_user_meta( $vendor_id, 'ltms_full_name',   $full_name );
        // v2.9.114 P0-4: also sync document_type so admin modal and downstream consumers see it.
        update_user_meta( $vendor_id, 'ltms_document_type', $document_type );
        update_user_meta( $vendor_id, 'ltms_country',        $vendor_country );
        // TRIB-E2E-2026-12-09-01 FIX: sincronizar el régimen SAT capturado en
        // KYC con la frontera fiscal del Order Split. Antes solo quedaba en la
        // tabla KYC y get_vendor_data() caía al default CO "simplified".
        if ( $is_mx && ! empty( $insert_data['fiscal_regime_mx'] ) ) {
            update_user_meta( $vendor_id, 'ltms_tax_regime', $insert_data['fiscal_regime_mx'] );
        }

        // v2.9.299 FIX: Guardar documentos en user_meta INMEDIATAMENTE después del insert
        // (antes estaban después y si el insert fallaba, los paths se perdían).
        // RUT, Cámara, Banco ya fueron leídos arriba (lines 582-583, 588).
        if ( $file_path_rut )    update_user_meta( $vendor_id, 'ltms_kyc_file_rut',    $file_path_rut );
        if ( $file_path_camara ) update_user_meta( $vendor_id, 'ltms_kyc_file_camara', $file_path_camara );

        // KYC-CAMARA-PN-EXEMPT-2026-08-03: persistir número + vencimiento
        // matrícula Cámara de Comercio (solo persona jurídica NIT). Antes
        // el backend los exigía en validate_rut_and_camara_comercio() pero
        // el handler nunca los escribía → la matrícula siempre quedaba vacía
        // y todo KYC de persona jurídica se bloqueaba con ac_cc_missing.
        if ( 'nit' === strtolower( (string) $document_type ) ) {
            update_user_meta( $vendor_id, 'ltms_camara_comercio_number',  $camara_comercio_number );
            update_user_meta( $vendor_id, 'ltms_camara_comercio_expires', $camara_comercio_expires );
        } else {
            // Persona natural: limpiar por si acaso quedó de un cambio
            // de document_type posterior (ej. vendor que antes era NIT
            // y cambió a CC). El backend no los exige pero no dejamos
            // datos residuales obsoletos.
            delete_user_meta( $vendor_id, 'ltms_camara_comercio_number' );
            delete_user_meta( $vendor_id, 'ltms_camara_comercio_expires' );
        }

        if ( $file_path_banco )     update_user_meta( $vendor_id, 'ltms_kyc_file_banco',         $file_path_banco );
        if ( $bank_rep_legal_name ) update_user_meta( $vendor_id, 'ltms_kyc_bank_rep_legal',     $bank_rep_legal_name );
        if ( $bank_name )           update_user_meta( $vendor_id, 'ltms_kyc_bank_name',          $bank_name );
        if ( $bank_account_number ) update_user_meta( $vendor_id, 'ltms_kyc_bank_account',       $bank_account_number );
        update_user_meta( $vendor_id, 'ltms_kyc_bank_verified_at', current_time( 'mysql', true ) );

        // L-8: registrar consentimiento de Habeas Data con timestamp e IP (trazabilidad legal)
        // v2.9.114 KYC-AUDIT P1-12 FIX: use LTMS_Legal_Compliance::log_kyc_consent() which sets
        // ltms_kyc_consent_at (the key read by ajax_get_kyc_details). Before, this code set
        // ltms_kyc_consent_date (wrong key) so admin always saw empty consent timestamp.
        $privacy_consent = sanitize_text_field( wp_unslash( $_POST['privacy_consent'] ?? '' ) ); // phpcs:ignore
        if ( '1' === $privacy_consent ) {
            update_user_meta( $vendor_id, 'ltms_kyc_consent', '1' );
            if ( class_exists( 'LTMS_Legal_Compliance' ) && method_exists( 'LTMS_Legal_Compliance', 'log_kyc_consent' ) ) {
                LTMS_Legal_Compliance::log_kyc_consent( $vendor_id );
            } else {
                // Fallback: write the keys log_kyc_consent() would have written.
                update_user_meta( $vendor_id, 'ltms_kyc_consent_at',     gmdate( 'Y-m-d H:i:s' ) );
                update_user_meta( $vendor_id, 'ltms_kyc_consent_ip',     sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore
                update_user_meta( $vendor_id, 'ltms_kyc_data_version',   '1581-2012-v1' );
            }
        }


        // L-1/L-6/L-8 FIX: Log de vault (Habeas Data) + consentimiento KYC.
        // Ley 1581/2012, arts. 9 y 15 — trazabilidad de acceso a datos sensibles y
        // registro del consentimiento explícito de tratamiento de datos personales.
        if ( class_exists( 'LTMS_Legal_Compliance' ) ) {
            $vendor_id_for_log = $vendor_id ?? get_current_user_id();
            // K-03 FIX: firma correcta = log_vault_access(user_id, accessor_id, document, action, context).
            // Antes: (vendor_id, 'cedula', VAULT_OP_UPLOAD, vendor_id) → 2° arg era string, no int.
            LTMS_Legal_Compliance::log_vault_access( $vendor_id_for_log, $vendor_id_for_log, 'cedula', LTMS_Legal_Compliance::VAULT_OP_UPLOAD, 'kyc_submit' );
            if ( ! empty( $file_path_rut ) ) {
                LTMS_Legal_Compliance::log_vault_access( $vendor_id_for_log, $vendor_id_for_log, 'rut', LTMS_Legal_Compliance::VAULT_OP_UPLOAD, 'kyc_submit' );
            }
            if ( ! empty( $file_path_camara ) ) {
                LTMS_Legal_Compliance::log_vault_access( $vendor_id_for_log, $vendor_id_for_log, 'camara_comercio', LTMS_Legal_Compliance::VAULT_OP_UPLOAD, 'kyc_submit' );
            }
            if ( ! empty( $file_path_banco ) ) {
                LTMS_Legal_Compliance::log_vault_access( $vendor_id_for_log, $vendor_id_for_log, 'certificacion_bancaria', LTMS_Legal_Compliance::VAULT_OP_UPLOAD, 'kyc_submit' );
            }
            LTMS_Legal_Compliance::log_consent(
                $vendor_id_for_log,
                LTMS_Legal_Compliance::PURPOSE_KYC,
                'KYC submission — vendor dashboard — ' . LTMS_Utils::now_utc(),
                true
            );
        }

        wp_send_json_success( [ 'message' => __( 'Solicitud enviada. Recibirás una respuesta en 1-2 días hábiles.', 'ltms' ) ] );
    }

    /**
     * v2.9.114 KYC-AUDIT P0-1 helper: extract the bare B2 key from a vault URL or path.
     *
     * Accepts both:
     *   - 'https://site.com/ltms-vault/kyc/168/uuid.pdf'  (vault URL)
     *   - 'kyc/168/uuid.pdf'                              (bare B2 key)
     *
     * Returns the bare B2 key (kyc/168/uuid.pdf).
     *
     * @param string $path The path/URL to normalize.
     * @return string
     */
    private function extract_b2_key_from_path( string $path ): string {
        if ( empty( $path ) ) return '';
        if ( str_starts_with( $path, 'http' ) && str_contains( $path, '/ltms-vault/' ) ) {
            return preg_replace( '#^.*/ltms-vault/#', '', $path );
        }
        return $path;
    }

    /**
     * AJAX: Datos analíticos del vendedor (gráficas).
     *
     * @return void
     */
    public function ajax_get_analytics_data(): void {
                // SEC-4 FIX (v2.9.26): auth required.
                if ( ! is_user_logged_in() ) { wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 ); }
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $user_id = get_current_user_id();
        $period  = sanitize_text_field( $_POST['period'] ?? 'month' ); // phpcs:ignore

        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        $data = $this->build_analytics_chart_data( $user_id, $period );
        wp_send_json_success( $data );
    }

    /**
     * Registra los endpoints REST del dashboard del vendedor.
     *
     * @return void
     */
    public function register_rest_routes(): void {
        register_rest_route( 'ltms/v1', '/vendor/metrics', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'rest_get_metrics' ],
            'permission_callback' => fn() => LTMS_Utils::is_ltms_vendor( get_current_user_id() ),
        ]);
    }

    /**
     * REST: Métricas del vendedor.
     *
     * @param \WP_REST_Request $request Request.
     * @return \WP_REST_Response
     */
    public function rest_get_metrics( \WP_REST_Request $request ): \WP_REST_Response {
        $user_id = get_current_user_id();
        $data    = $this->get_vendor_home_metrics( $user_id );
        return new \WP_REST_Response( $data, 200 );
    }

    // ── Helpers privados de datos ──────────────────────────────────

    /**
     * Construye las métricas de la home del dashboard.
     *
     * @param int $vendor_id ID del vendedor.
     * @return array
     */
    private function get_vendor_home_metrics( int $vendor_id ): array {
        global $wpdb;

        $commissions_table = $wpdb->prefix . 'lt_commissions';
        $now               = LTMS_Utils::now_utc();
        $month_start       = gmdate( 'Y-m-01 00:00:00' );

        // Ventas del mes
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $monthly_sales = (float) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUM(gross_amount) FROM `{$commissions_table}` WHERE vendor_id = %d AND created_at >= %s",
                $vendor_id, $month_start
            )
        );

        // Total de pedidos del mes
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $monthly_orders = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT CASE WHEN type = 'refund_adjustment' THEN NULL ELSE order_id END)
                 FROM `{$commissions_table}` WHERE vendor_id = %d AND created_at >= %s",
                $vendor_id, $month_start
            )
        );

        // Comisiones del mes
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $monthly_commissions = (float) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUM(vendor_amount) FROM `{$commissions_table}` WHERE vendor_id = %d AND created_at >= %s",
                $vendor_id, $month_start
            )
        );

        // Billetera
        $wallet = LTMS_Business_Wallet::get_or_create( $vendor_id );

        return [
            'monthly_sales'       => $monthly_sales,
            'monthly_orders'      => $monthly_orders,
            'monthly_commissions' => $monthly_commissions,
            'wallet_balance'      => (float) $wallet['balance'],
            'wallet_held'         => (float) ( $wallet['balance_pending'] ?? $wallet['balance_reserved'] ?? 0 ),
            'currency'            => LTMS_Core_Config::get_currency(),
            'commission_rate_summary' => class_exists( 'LTMS_Commission_Strategy' )
                ? LTMS_Commission_Strategy::get_rate_summary( $vendor_id )
                : [],
            'onboarding'          => $this->get_onboarding_status( $vendor_id ),
        ];
    }

    /**
     * M-AUDIT-REG-07: estado de onboarding del vendedor para el banner
     * informativo del home. Puramente de lectura — no bloquea nada.
     *
     * @param int $vendor_id ID del vendedor.
     * @return array{
     *     email_verified: bool,
     *     kyc_status: string,
     *     kyc_url: string,
     *     has_products: bool,
     *     all_done: bool
     * }
     */
    private function get_onboarding_status( int $vendor_id ): array {
        global $wpdb;

        $email_verified = (bool) get_user_meta( $vendor_id, 'ltms_email_verified', true );

        $kyc_table = $wpdb->prefix . 'lt_vendor_kyc';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $kyc_status = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT status FROM `{$kyc_table}` WHERE vendor_id = %d ORDER BY id DESC LIMIT 1",
                $vendor_id
            )
        );
        $kyc_status = $kyc_status ?: 'none';

        // v2.9.294 FIX: Si el status es 'rejected' pero no fue revisado por nadie,
        // tratarlo como 'none'. Evita que vendedores vean "Rechazado" sin razón.
        if ( 'rejected' === $kyc_status ) {
            $kyc_reviewer = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT reviewed_by FROM `{$kyc_table}` WHERE vendor_id = %d ORDER BY id DESC LIMIT 1",
                $vendor_id
            ) );
            if ( empty( $kyc_reviewer ) ) {
                $kyc_status = 'none';
                // Corregir user_meta
                $meta_status = get_user_meta( $vendor_id, 'ltms_kyc_status', true );
                if ( 'rejected' === $meta_status ) {
                    update_user_meta( $vendor_id, 'ltms_kyc_status', 'none' );
                }
            }
        }

        $has_products = (bool) count_user_posts( $vendor_id, 'product', true );

        // v2.9.71 P3-1: Verificar si la tienda esta configurada (nombre + descripcion).
        $store_name = get_user_meta( $vendor_id, 'ltms_store_name', true );
        $store_desc = get_user_meta( $vendor_id, 'ltms_store_description', true );
        $store_configured = ! empty( $store_name ) && ! empty( $store_desc );

        // v2.9.310 UX-STORE-DRIFT FIX: sincronizar el meta ltms_store_configured
        // con el calculo en runtime. Antes, este metodo recalculaba $store_configured
        // en runtime pero el meta inicializado en 0 (auth-handler.php:699) jamas se
        // actualizaba aqui. Otros modulos que leen el meta directamente veian 0
        // aunque el checklist mostrara "Tienda configurada" — generando estado
        // inconsistente para el vendor. Ahora, si el runtime dice configurado y el
        // meta dice 0, lo sincronizamos. Si el runtime dice no-configurado pero el
        // meta dice 1 (por ejemplo, el vendor borro la descripcion), tambien lo
        // corregimos. Convergencia en cada llamada al checklist.
        $meta_store_configured = (int) get_user_meta( $vendor_id, 'ltms_store_configured', true );
        $runtime_int = $store_configured ? 1 : 0;
        if ( $meta_store_configured !== $runtime_int ) {
            update_user_meta( $vendor_id, 'ltms_store_configured', $runtime_int );
        }

        $pages   = get_option( 'ltms_installed_pages', [] );
        $kyc_url = ! empty( $pages['ltms-kyc'] )
            ? get_permalink( $pages['ltms-kyc'] )
            : wc_get_account_endpoint_url( 'ltms-kyc' );

        // v2.9.71 P3-1: all_done ahora incluye store_configured.
        $all_done = $email_verified && 'approved' === $kyc_status && $store_configured && $has_products;

        // REG-AUDIT-002 F5: URLs para los CTA del checklist de onboarding. Cada
        // paso del checklist en view-home debe tener su botón "Empezar" apuntando
        // a la sección correcta del panel.
        $store_settings_url = ! empty( $pages['ltms-dashboard'] )
            ? add_query_arg( 'ltms_section', 'settings', get_permalink( $pages['ltms-dashboard'] ) )
            : home_url( '/panel-vendedor/?ltms_section=settings' );
        $add_product_url    = admin_url( 'post-new.php?post_type=product' );
        $wallet_url         = ! empty( $pages['ltms-dashboard'] )
            ? add_query_arg( 'ltms_section', 'wallet', get_permalink( $pages['ltms-dashboard'] ) )
            : home_url( '/panel-vendedor/?ltms_section=wallet' );

        return [
            'email_verified'   => $email_verified,
            'kyc_status'       => $kyc_status,
            'kyc_url'          => $kyc_url,
            'has_products'     => $has_products,
            'store_configured' => $store_configured,
            'all_done'         => $all_done,
            'store_settings_url' => $store_settings_url,
            'add_product_url'    => $add_product_url,
            'wallet_url'         => $wallet_url,
        ];
    }

    /**
     * Obtiene los pedidos del vendedor paginados.
     *
     * @param int    $vendor_id ID del vendedor.
     * @param int    $page      Página.
     * @param int    $per_page  Items por página.
     * @param string $status    Filtro de estado.
     * @param string $date_filter Filtro de rango de fecha (today/7days/30days/90days/thisyear).
     * @param string $search    Búsqueda por número de pedido o cliente.
     * @return array
     */
    private function get_vendor_orders( int $vendor_id, int $page, int $per_page, string $status, string $date_filter = '', string $search = '' ): array {
        // v2.9.76 FIX: Filtrar pedidos por vendor de forma robusta.
        //
        // PROBLEMA: _ltms_vendor_id solo se guarda en pedidos single-vendor.
        // Para multi-vendor, el vendor se identifica por los items (productos
        // que tienen _ltms_vendor_id en post_meta). La query anterior con
        // meta_query no encontraba pedidos multi-vendor.
        //
        // SOLUCIÓN: SQL directo que busca en 3 lugares:
        // 1. _ltms_vendor_id en el meta del pedido (single-vendor)
        // 2. _ltms_redi_origin_vendor_id en el meta del pedido (ReDi origin)
        // 3. _ltms_vendor_id o _ltms_redi_origin_vendor_id en productos de los items (multi-vendor/ReDi)
        // FEED-COMMISSION-AUDIT-2026-12-12: soporta HPOS y todos los orígenes ReDi.
        global $wpdb;
        $hpos = self::is_hpos_order_storage_enabled();
        $order_alias = $hpos ? 'o.id' : 'p.ID';
        $order_meta_table = $hpos ? "{$wpdb->prefix}wc_orders_meta" : "{$wpdb->postmeta}";
        $order_meta_id_field = $hpos ? 'id' : 'meta_id';
        $order_date_field = $hpos ? 'o.date_created_gmt' : 'p.post_date';

        $from_sql = $hpos
            ? "FROM {$wpdb->prefix}wc_orders o
                 LEFT JOIN {$order_meta_table} om1 ON o.id = om1.order_id AND om1.meta_key = '_ltms_vendor_id' AND om1.meta_value = %d
                 LEFT JOIN {$order_meta_table} om2 ON o.id = om2.order_id AND om2.meta_key = '_ltms_redi_origin_vendor_id' AND om2.meta_value = %d
                 LEFT JOIN {$wpdb->prefix}woocommerce_order_items oi ON o.id = oi.order_id
                 LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id AND oim.meta_key = '_product_id'
                 LEFT JOIN {$wpdb->postmeta} pm3 ON oim.meta_value = pm3.post_id
                     AND ((pm3.meta_key = '_ltms_vendor_id' AND pm3.meta_value = %d)
                        OR (pm3.meta_key = '_ltms_redi_origin_vendor_id' AND pm3.meta_value = %d))"
            : "FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm1 ON p.ID = pm1.post_id AND pm1.meta_key = '_ltms_vendor_id' AND pm1.meta_value = %d
                 LEFT JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id AND pm2.meta_key = '_ltms_redi_origin_vendor_id' AND pm2.meta_value = %d
                 LEFT JOIN {$wpdb->prefix}woocommerce_order_items oi ON p.ID = oi.order_id
                 LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id AND oim.meta_key = '_product_id'
                 LEFT JOIN {$wpdb->postmeta} pm3 ON oim.meta_value = pm3.post_id
                     AND ((pm3.meta_key = '_ltms_vendor_id' AND pm3.meta_value = %d)
                        OR (pm3.meta_key = '_ltms_redi_origin_vendor_id' AND pm3.meta_value = %d))";
        $where_base = $hpos
            ? "WHERE (om1.{$order_meta_id_field} IS NOT NULL OR om2.{$order_meta_id_field} IS NOT NULL OR pm3.meta_id IS NOT NULL)"
            : "WHERE p.post_type = 'shop_order'
                  AND (pm1.{$order_meta_id_field} IS NOT NULL OR pm2.{$order_meta_id_field} IS NOT NULL OR pm3.meta_id IS NOT NULL)";

        // Construir cláusula WHERE para status si se especificó.
        $status_clause = '';
        $status_args = [];
        if ( $status ) {
            $status_clause = $hpos ? "AND o.status = %s" : "AND p.post_status = %s";
            $status_args[] = 'wc-' . sanitize_text_field( $status );
        }

        // v2.9.89 P2: Date range filter
        $date_clause = '';
        $date_args = [];
        if ( $date_filter ) {
            $now = current_time( 'timestamp' );
            switch ( $date_filter ) {
                case 'today':
                    $start = gmdate( 'Y-m-d 00:00:00', $now );
                    break;
                case '7days':
                    $start = gmdate( 'Y-m-d 00:00:00', $now - 7 * DAY_IN_SECONDS );
                    break;
                case '30days':
                    $start = gmdate( 'Y-m-d 00:00:00', $now - 30 * DAY_IN_SECONDS );
                    break;
                case '90days':
                    $start = gmdate( 'Y-m-d 00:00:00', $now - 90 * DAY_IN_SECONDS );
                    break;
                case 'thisyear':
                    $start = gmdate( 'Y-01-01 00:00:00', $now );
                    break;
                default:
                    $start = '';
            }
            if ( $start !== '' ) {
                $date_clause = "AND {$order_date_field} >= %s";
                $date_args[] = $start;
            }
        }

        // v2.9.89 P2: Search filter
        $search_clause = '';
        $search_args = [];
        if ( $search ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            if ( $hpos ) {
                $search_clause = "AND (o.billing_first_name LIKE %s OR o.billing_last_name LIKE %s OR o.id LIKE %s)";
            } else {
                $search_clause = "AND ({$order_alias} IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_billing_first_name' AND meta_value LIKE %s) OR {$order_alias} IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_billing_last_name' AND meta_value LIKE %s) OR {$order_alias} LIKE %s)";
            }
            $search_args[] = $like;
            $search_args[] = $like;
            $search_args[] = $like;
        }

        // 1. Encontrar IDs de pedidos del vendor con paginación.
        $sql = "SELECT DISTINCT {$order_alias}
             {$from_sql}
             {$where_base}
             {$status_clause}
             {$date_clause}
             {$search_clause}
             ORDER BY {$order_date_field} DESC
             LIMIT %d OFFSET %d";

        $order_ids = $wpdb->get_col( $wpdb->prepare(
            $sql,
            array_merge( [ $vendor_id, $vendor_id, $vendor_id, $vendor_id ], $status_args, $date_args, $search_args, [ $per_page, ( $page - 1 ) * $per_page ] )
        ) );

        if ( empty( $order_ids ) ) {
            return [
                'orders'      => [],
                'total'       => 0,
                'total_pages' => 0,
                'page'        => $page,
            ];
        }

        // 2. Contar total.
        $count_sql = "SELECT COUNT(DISTINCT {$order_alias})
             {$from_sql}
             {$where_base}
             {$status_clause}
             {$date_clause}
             {$search_clause}";

        $total = (int) $wpdb->get_var( $wpdb->prepare(
            $count_sql,
            array_merge( [ $vendor_id, $vendor_id, $vendor_id, $vendor_id ], $status_args, $date_args, $search_args )
        ) );

        // 3. Obtener los objetos WC_Order.
        $orders_query = wc_get_orders( [
            'orderby'  => 'date',
            'order'    => 'DESC',
            'type'     => 'shop_order',
            'include'  => $order_ids,
            'limit'    => $per_page,
        ] );

        $orders       = [];

        foreach ( $orders_query as $order ) {
            // P-01: detectar si el método de envío es pickup para mostrar icono y datos de tienda.
            $is_pickup       = false;
            $shipping_label  = '';
            foreach ( $order->get_shipping_methods() as $method ) {
                if ( str_contains( $method->get_method_id(), 'ltms_pickup' ) ) {
                    $is_pickup      = true;
                    $shipping_label = __( 'Recogida en Tienda', 'ltms' );
                    break;
                }
                $shipping_label = $method->get_name();
            }

            $order_vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
            $store_info      = ( $is_pickup && $order_vendor_id )
                ? LTMS_Business_Pickup_Handler::get_vendor_store_info( $order_vendor_id )
                : [];

            $customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

            // AUDIT-REDI-UX-GAPS GAP-7: determinar el rol ReDi del vendor
            // en este pedido (origin, reseller, o null si no es ReDi).
            $redi_origin_id = (int) $order->get_meta( '_ltms_redi_origin_vendor_id' );
            $redi_role      = null;
            $is_redi        = false;
            if ( $redi_origin_id > 0 ) {
                $is_redi = true;
                if ( $redi_origin_id === $vendor_id ) {
                    $redi_role = 'origin';
                } elseif ( $order_vendor_id === $vendor_id ) {
                    $redi_role = 'reseller';
                }
            }

            // AUDIT-REDI-UX-GAPS GAP-7: PII masking para el reseller.
            // El reseller NO necesita la dirección completa del cliente
            // (el origin vendor envía directamente). El reseller solo ve
            // nombre + ciudad. El origin vendor ve la dirección completa.
            $customer_city = $order->get_billing_city();
            $masked_customer = $customer_name;
            if ( $redi_role === 'reseller' && $customer_city ) {
                $masked_customer .= ' (' . $customer_city . ')';
            }

            // FEED-COMMISSION-AUDIT-2026-12-12: bruto de los items de este vendor,
            // no el total del pedido compartido con otros vendors/impuestos/envío.
            $vendor_gross = 0.0;
            foreach ( $order->get_items() as $order_item ) {
                $item_product_id = (int) $order_item->get_product_id();
                $item_vendor = (int) get_post_meta( $item_product_id, '_ltms_vendor_id', true );
                $item_origin = (int) get_post_meta( $item_product_id, '_ltms_redi_origin_vendor_id', true );
                if ( $item_vendor <= 0 ) {
                    $item_vendor = (int) get_post_field( 'post_author', $item_product_id );
                }
                if ( $item_vendor === $vendor_id || $item_origin === $vendor_id ) {
                    $vendor_gross += (float) $order_item->get_total();
                }
            }
            $created_at = $order->get_date_created();

            $orders[] = [
                'id'             => $order->get_id(),
                'number'         => $order->get_order_number(),
                'status'         => $order->get_status(),
                'total'          => (float) $order->get_total(),
                'formatted'      => LTMS_Utils::format_money( (float) $order->get_total() ),
                'vendor_gross'   => round( $vendor_gross, 2 ),
                'vendor_formatted' => LTMS_Utils::format_money( round( $vendor_gross, 2 ) ),
                'customer'       => $masked_customer !== '' ? $masked_customer : __( 'Cliente sin nombre', 'ltms' ),
                'date'           => $created_at ? $created_at->date( 'Y-m-d H:i' ) : '',
                'timestamp'      => $created_at ? $created_at->getTimestamp() : 0,
                'items_count'    => count( $order->get_items() ),
                'is_pickup'      => $is_pickup,
                'shipping_label' => $shipping_label ?: __( 'Envío estándar', 'ltms' ),
                'store_info'     => $store_info,
                // AUDIT-REDI-UX-GAPS GAP-7: campos ReDi para el frontend.
                'is_redi'        => $is_redi,
                'redi_role'      => $redi_role,
                'redi_origin_id' => $redi_origin_id,
                'redi_reseller_id' => $order_vendor_id,
            ];
        }

        // v2.9.76: Usar $total calculado con SQL en vez de $result->total.
        return [
            'orders'        => $orders,
            'total'         => $total,
            'page'          => $page,
            'per_page'      => $per_page,
            'total_pages'   => max( 1, (int) ceil( $total / max( 1, $per_page ) ) ),
        ];
    }

    /**
     * FEED-COMMISSION-AUDIT-2026-12-12: detecta storage autoritativo HPOS.
     */
    private function is_hpos_order_storage_enabled(): bool {
        if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
            && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
            return (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        }
        return false;
    }

    /**
     * AJAX: Detalle completo de un pedido del vendedor (para el modal de detalle).
     *
     * Verifica ownership (el pedido debe pertenecer al vendedor autenticado)
     * antes de devolver ítems, direcciones, totales y notas.
     *
     * @return void
     */
    public function ajax_get_order_detail(): void {
                // SEC-4 FIX (v2.9.26): auth required.
                if ( ! is_user_logged_in() ) { wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 ); }
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $user_id  = get_current_user_id();
        $order_id = absint( $_POST['order_id'] ?? 0 ); // phpcs:ignore

        if ( ! $order_id || ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        $order = wc_get_order( $order_id );
        // VENDOR-INV-E2E-015 (P2) FIX: validar $order antes de desreferenciarlo.
        if ( ! $order ) {
            wp_send_json_error( __( 'Pedido no encontrado o no te pertenece.', 'ltms' ), 404 );
        }
        // AUDIT-REDI-UX-GAPS GAP-7 FIX: permitir acceso al origin vendor
        // además del reseller. Antes solo `_ltms_vendor_id === user_id`
        // bloqueaba al origin vendor de ver el detalle del pedido ReDi.
        $order_vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
        $redi_origin_id  = (int) $order->get_meta( '_ltms_redi_origin_vendor_id' );
        if ( $order_vendor_id !== $user_id && $redi_origin_id !== $user_id ) {
            wp_send_json_error( __( 'Pedido no encontrado o no te pertenece.', 'ltms' ), 404 );
        }

        // AUDIT-REDI-UX-GAPS GAP-7: determinar rol ReDi para PII masking.
        $redi_role = null;
        if ( $redi_origin_id > 0 ) {
            if ( $redi_origin_id === $user_id ) {
                $redi_role = 'origin';
            } elseif ( $order_vendor_id === $user_id ) {
                $redi_role = 'reseller';
            }
        }

        $items            = [];
        $has_vendor_items = false;
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            if ( class_exists( 'LTMS_Vendor_Invoicing_Generator' ) ) {
                $owns_item = LTMS_Vendor_Invoicing_Generator::is_vendor_item( $user_id, $item );
            } else {
                $pid = (int) $item->get_product_id();
                $vid = (int) get_post_meta( $pid, '_ltms_vendor_id', true );
                if ( ! $vid ) {
                    $vid = (int) get_post_field( 'post_author', $pid );
                }
                $owns_item = $vid === $user_id;
            }
            if ( $owns_item ) {
                $has_vendor_items = true;
            }
            $items[] = [
                'name'     => $item->get_name(),
                'qty'      => $item->get_quantity(),
                'subtotal' => LTMS_Utils::format_money( (float) $item->get_subtotal() ),
                'total'    => LTMS_Utils::format_money( (float) $item->get_total() ),
                'sku'      => $product ? $product->get_sku() : '',
            ];
        }

        $is_pickup      = false;
        $shipping_label = '';
        foreach ( $order->get_shipping_methods() as $method ) {
            if ( str_contains( $method->get_method_id(), 'ltms_pickup' ) ) {
                $is_pickup      = true;
                $shipping_label = __( 'Recogida en Tienda', 'ltms' );
                break;
            }
            $shipping_label = $method->get_name();
        }
        $store_info = $is_pickup ? LTMS_Business_Pickup_Handler::get_vendor_store_info( $user_id ) : [];

        $customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

        // AUDIT-REDI-UX-GAPS GAP-7: PII masking para el reseller en el detalle.
        // El reseller NO ve la dirección de envío completa, email ni teléfono
        // del cliente (el origin vendor envía directamente). Solo ve nombre
        // + ciudad. El origin vendor ve TODO.
        $billing_address   = trim( $order->get_formatted_billing_address() ?: '' );
        $shipping_address  = trim( $order->get_formatted_shipping_address() ?: '' );
        $customer_email    = $order->get_billing_email();
        $customer_phone    = $order->get_billing_phone();

        if ( $redi_role === 'reseller' ) {
            $billing_address  = $order->get_billing_city() ?: '';
            $shipping_address = $order->get_shipping_city() ?: '';
            $customer_email   = '';
            $customer_phone   = '';
            if ( $customer_name && $billing_address ) {
                $customer_name .= ' (' . $billing_address . ')';
            }
        }

        // Notas del pedido visibles al cliente (no las internas/privadas del admin).
        $notes = [];
        foreach ( wc_get_order_notes( [ 'order_id' => $order_id, 'type' => 'customer' ] ) as $note ) {
            $notes[] = [
                'content' => $note->content,
                'date'    => $note->date_created ? $note->date_created->date( 'Y-m-d H:i' ) : '',
            ];
        }

        wp_send_json_success( [
            'id'              => $order->get_id(),
            'number'          => $order->get_order_number(),
            'status'          => $order->get_status(),
            'status_label'    => wc_get_order_status_name( $order->get_status() ),
            'date'            => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i' ) : '',
            'customer'        => $customer_name !== '' ? $customer_name : __( 'Cliente sin nombre', 'ltms' ),
            'customer_email'  => $customer_email,
            'customer_phone'  => $customer_phone,
            'billing_address' => $billing_address,
            'shipping_address'=> $shipping_address,
            'is_pickup'       => $is_pickup,
            'shipping_label'  => $shipping_label ?: __( 'Envío estándar', 'ltms' ),
            'store_info'      => $store_info,
            'items'           => $items,
            'subtotal'        => LTMS_Utils::format_money( (float) $order->get_subtotal() ),
            'shipping_total'  => LTMS_Utils::format_money( (float) $order->get_shipping_total() ),
            'total'           => LTMS_Utils::format_money( (float) $order->get_total() ),
            'customer_note'   => $order->get_customer_note(),
            'notes'           => $notes,
            // AUDIT-REDI-UX-GAPS GAP-7: campos ReDi para el frontend.
            'is_redi'         => $redi_origin_id > 0,
            'redi_role'       => $redi_role,
            'allowed_transitions' => $this->get_allowed_status_transitions( $order->get_status() ),
            'edit_url'        => $order->get_edit_order_url(),
            // VENDOR-INV-E2E-015 (P2) FIX: can_invoice/ownership del item;
            // datos fiscales del comprador solo para quien factura el item.
            'invoice_data'    => [
                'can_invoice'          => $has_vendor_items,
                'has_credentials'      => $has_vendor_items && class_exists( 'LTMS_Vendor_Invoicing_Settings' )
                    ? LTMS_Vendor_Invoicing_Settings::is_configured( $user_id )
                    : false,
                'provider'             => $has_vendor_items && class_exists( 'LTMS_Vendor_Invoicing_Settings' )
                    ? LTMS_Vendor_Invoicing_Settings::get_provider( $user_id )
                    : '',
                'buyer_needs_invoice'  => $has_vendor_items && $order->get_meta( '_ltms_buyer_needs_invoice' ) === '1',
                'buyer_tax_id'         => $has_vendor_items ? (string) $order->get_meta( '_ltms_buyer_tax_id' ) : '',
                'buyer_company_name'   => $has_vendor_items ? (string) $order->get_meta( '_ltms_buyer_company_name' ) : '',
                'existing_invoice'     => $has_vendor_items ? $order->get_meta( '_ltms_vendor_invoice_' . $user_id ) : null,
            ],
        ] );
    }

    /**
     * Transiciones de estado que un vendedor puede aplicar manualmente desde el panel.
     * Whitelist intencionalmente conservadora: nunca permite saltar a 'refunded' ni
     * reabrir un pedido 'completed'/'cancelled' (eso requiere flujo de reembolso aparte).
     *
     * @param string $current_status Estado actual del pedido (sin prefijo 'wc-').
     * @return array<string> Estados destino permitidos.
     */
    private function get_allowed_status_transitions( string $current_status ): array {
        $map = [
            'pending'           => [ 'processing', 'cancelled' ],
            'on-hold'           => [ 'processing', 'cancelled' ],
            'processing'        => [ 'completed', 'cancelled' ],
            'ready-for-pickup'  => [ 'completed', 'cancelled' ],
        ];

        return $map[ $current_status ] ?? [];
    }

    /**
     * AJAX: Cambiar el estado de un pedido propio, respetando la whitelist
     * de transiciones permitidas (ver get_allowed_status_transitions()).
     *
     * @return void
     */
    public function ajax_update_order_status(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        $user_id    = get_current_user_id();
        $order_id   = absint( $_POST['order_id'] ?? 0 );    // phpcs:ignore
        $new_status = sanitize_text_field( $_POST['status'] ?? '' ); // phpcs:ignore

        if ( ! $order_id || ! $new_status || ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( __( 'Datos inválidos.', 'ltms' ) );
        }

        $order = wc_get_order( $order_id );
        // FUERA-DE-ALCANCE-DASH-001 (P2) FIX: validar $order antes de desreferenciarlo.
        if ( ! $order ) {
            wp_send_json_error( __( 'Pedido no encontrado o no te pertenece.', 'ltms' ), 404 );
        }
        // AUDIT-REDI-UX-GAPS GAP-7 FIX: permitir al origin vendor cambiar
        // estado del pedido ReDi (ej: marcar como completado cuando envía).
        $order_vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
        $redi_origin_id  = (int) $order->get_meta( '_ltms_redi_origin_vendor_id' );
        if ( $order_vendor_id !== $user_id && $redi_origin_id !== $user_id ) {
            wp_send_json_error( __( 'Pedido no encontrado o no te pertenece.', 'ltms' ), 404 );
        }

        $allowed = $this->get_allowed_status_transitions( $order->get_status() );
        if ( ! in_array( $new_status, $allowed, true ) ) {
            wp_send_json_error( __( 'Esa transición de estado no está permitida desde el estado actual.', 'ltms' ) );
        }

        // AUDIT-FUNNEL-POST-05 FIX (P0 — fraude vendor): un vendedor podía pasar
        // un pedido on-hold/pending (impago) a 'processing' → 'completed' desde su
        // panel; 'completed' dispara el listener de comisiones → acreditación de
        // dinero que nunca entró (el pago del gateway nunca se confirmó) → con
        // producto digital el hold se libera a los 5 días y es retirable.
        // Bloquear processing/completed sobre pedidos impagos con pasarela ONLINE
        // (los métodos offline cod/bacs/cheque SÍ se marcan manualmente por
        // diseño de WooCommerce — el admin confirma la recepción del dinero).
        // Los administradores quedan exentos (current_user_can manage_woocommerce).
        if ( in_array( $new_status, [ 'processing', 'completed' ], true )
             && ! $order->is_paid()
             && ! in_array( (string) $order->get_payment_method(), [ 'cod', 'bacs', 'cheque' ], true )
             && ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error(
                __( 'No puedes marcar como en proceso o completado un pedido que aún no ha sido pagado. Espera la confirmación del pago.', 'ltms' ),
                403
            );
        }

        $order->update_status( $new_status, __( 'Cambiado por el vendedor desde el panel.', 'ltms' ) );

        wp_send_json_success( [
            'message'      => __( 'Estado actualizado.', 'ltms' ),
            'status'       => $order->get_status(),
            'status_label' => wc_get_order_status_name( $order->get_status() ),
        ] );
    }

    /**
     * Obtiene los movimientos de la billetera del vendedor.
     *
     * @param int $vendor_id ID del vendedor.
     * @return array
     */
    private function get_wallet_transactions( int $vendor_id ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_wallet_transactions';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, type, amount, description, created_at FROM `{$table}` WHERE vendor_id = %d ORDER BY created_at DESC LIMIT 50",
                $vendor_id
            ),
            ARRAY_A
        );

        foreach ( $rows as &$row ) {
            $row['formatted_amount'] = LTMS_Utils::format_money( (float) $row['amount'] );
        }

        return $rows;
    }

    /**
     * Construye los datos para gráficas del vendedor.
     *
     * @param int    $vendor_id ID del vendedor.
     * @param string $period    Período.
     * @return array
     */
    private function build_analytics_chart_data( int $vendor_id, string $period ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_commissions';

        // Últimos 12 meses o últimas 4 semanas
        $labels = [];
        $sales  = [];
        $commissions = [];

        if ( $period === 'month' ) {
            for ( $i = 11; $i >= 0; $i-- ) {
                $date    = gmdate( 'Y-m', strtotime( "-{$i} months" ) );
                $labels[] = $date;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $sales[]  = (float) $wpdb->get_var( $wpdb->prepare(
                    "SELECT SUM(gross_amount) FROM `{$table}` WHERE vendor_id = %d AND DATE_FORMAT(created_at, '%%Y-%%m') = %s",
                    $vendor_id, $date
                ));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $commissions[] = (float) $wpdb->get_var( $wpdb->prepare(
                    "SELECT SUM(vendor_amount) FROM `{$table}` WHERE vendor_id = %d AND DATE_FORMAT(created_at, '%%Y-%%m') = %s",
                    $vendor_id, $date
                ));
            }
        }

        return [
            'labels'      => $labels,
            'sales'       => $sales,
            'commissions' => $commissions,
        ];
    }

    // ── v1.6.0 AJAX handlers ──────────────────────────────────────

    /**
     * AJAX: Datos de pólizas de seguro del vendedor.
     *
     * @return void
     */
    public function ajax_get_insurance_data(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );
        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_insurance_policies';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $policies = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, order_id, policy_id, policy_number, certificate_url, insurance_type, premium_amount, currency, status, created_at FROM `{$table}` WHERE vendor_id = %d ORDER BY created_at DESC LIMIT 20",
                $user_id
            ),
            ARRAY_A
        );

        wp_send_json_success( [ 'policies' => $policies ] );
    }

    /**
     * AJAX: Datos ReDi del vendedor (acuerdos + comisiones).
     *
     * @return void
     */
    public function ajax_get_redi_data(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );
        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( __( 'Acceso denegado.', 'ltms' ), 403 );
        }

        global $wpdb;
        // My active ReDi agreements (as reseller)
        $agreements = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "SELECT a.*, p.post_title AS origin_product_name FROM `{$wpdb->prefix}lt_redi_agreements` a LEFT JOIN `{$wpdb->posts}` p ON a.origin_product_id = p.ID WHERE a.reseller_vendor_id = %d AND a.status = 'active' LIMIT 50",
                $user_id
            ),
            ARRAY_A
        );

        // Origin products available for ReDi adoption
        $available = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT p.ID, p.post_title, pm.meta_value AS redi_rate FROM `{$wpdb->posts}` p INNER JOIN `{$wpdb->postmeta}` pm ON p.ID = pm.post_id AND pm.meta_key = '_ltms_redi_rate' WHERE p.post_type = 'product' AND p.post_status = 'publish' AND pm.meta_value != '' LIMIT 50",
            ARRAY_A
        );

        wp_send_json_success( [ 'agreements' => $agreements, 'available_products' => $available ] );
    }

    /**
     * AJAX: Adoptar un producto ReDi (como revendedor).
     *
     * @return void
     */
    public function ajax_adopt_redi_product(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );
        $user_id    = get_current_user_id();
        $product_id = absint( $_POST['origin_product_id'] ?? 0 ); // phpcs:ignore

        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) || ! $product_id ) {
            wp_send_json_error( __( 'Datos inválidos.', 'ltms' ) );
        }

        if ( ! class_exists( 'LTMS_Business_Redi_Manager' ) ) {
            wp_send_json_error( __( 'Módulo ReDi no disponible.', 'ltms' ) );
        }

        try {
            $new_pid = LTMS_Business_Redi_Manager::adopt_product( $user_id, $product_id );
            wp_send_json_success( [
                'product_id' => $new_pid,
                'message'    => __( 'Producto adoptado como ReDi exitosamente.', 'ltms' ),
            ] );
        } catch ( \Throwable $e ) {
            // HI-9 FIX: do not leak the raw exception message to the client.
            // The real error is logged via LTMS_Core_Logger with full context.
            LTMS_Core_Logger::error(
                'REDI_ADOPT_FAILED',
                $e->getMessage(),
                [ 'user_id' => $user_id, 'product_id' => $product_id, 'trace' => $e->getTraceAsString() ]
            );
            wp_send_json_error(
                [ 'message' => __( 'An error occurred. Please try again.', 'ltms' ) ],
                500
            );
        }
    }

    /**
     * AJAX: Cotizaciones de envío para comparación en checkout.
     *
     * @return void
     */
    public function ajax_get_shipping_quotes(): void {
        // v2.9.72 P3-5: Aceptar ltms_dashboard_nonce además de ltms_shipping_nonce.
        $nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : ''; // phpcs:ignore
        if ( ! wp_verify_nonce( $nonce, 'ltms_shipping_nonce' ) && ! wp_verify_nonce( $nonce, 'ltms_dashboard_nonce' ) && ! wp_verify_nonce( $nonce, 'ltms_ux_nonce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Token inválido.', 'ltms' ) ], 403 );
        }

        $cart    = WC()->cart;
        $session = WC()->session;
        if ( ! $cart || ! $session ) {
            wp_send_json_error( __( 'Carrito no disponible.', 'ltms' ) );
        }

        $packages  = $cart->get_shipping_packages();
        $package   = reset( $packages );
        $quotes    = [];
        $providers = [
            'uber'      => [ 'class' => 'LTMS_Shipping_Method_Uber_Direct', 'label' => 'Uber Direct' ],
            'aveonline' => [ 'class' => 'LTMS_Shipping_Method_Aveonline',   'label' => 'Aveonline' ],
            'heka'      => [ 'class' => 'LTMS_Shipping_Method_Heka',        'label' => 'Heka Entrega' ],
            'pickup'    => [ 'class' => 'LTMS_Shipping_Method_Pickup',      'label' => 'Recogida en Tienda' ],
        ];

        foreach ( $providers as $slug => $info ) {
            if ( ! class_exists( $info['class'] ) ) continue;
            try {
                $method = new $info['class']();
                $method->calculate_shipping( $package ?? [] );
                $rates  = $method->get_rates_for_package( $package ?? [] );
                $rate   = reset( $rates );
                if ( $rate ) {
                    $quotes[ $slug ] = [
                        'price'         => (float) $rate->get_cost(),
                        'price_display' => LTMS_Utils::format_money( (float) $rate->get_cost() ),
                        'label'         => $rate->get_label(),
                        'rate_id'       => $rate->get_id(),
                    ];
                }
            } catch ( \Throwable $e ) {
                // Provider unavailable — skip silently
            }
        }

        // Pickup always available at $0
        if ( ! isset( $quotes['pickup'] ) ) {
            $quotes['pickup'] = [
                'price'         => 0,
                'price_display' => __( 'Gratis', 'ltms' ),
                'label'         => __( 'Recogida en Tienda', 'ltms' ),
                'rate_id'       => 'ltms_pickup',
            ];
        }

        wp_send_json_success( $quotes );
    }

    /**
     * Renderiza un mensaje de redirección al login.
     *
     * @return string
     */
    private function render_login_redirect(): string {
        $pages    = get_option( 'ltms_installed_pages', [] );
        $login_id = $pages['ltms-login'] ?? 0;
        $login_url = $login_id ? get_permalink( $login_id ) : wp_login_url( get_permalink() );

        // VLM-01 FIX: empty state visualmente pobre. Antes era un <div class="ltms-notice">
        // pequeño alineado a la izquierda que se perdía en el espacio blanco del panel.
        // El CTA "Iniciar sesión" era solo texto subrayado, no un botón prominente.
        // Ahora: tarjeta centrada con icono, mensaje claro, y botón CTA sólido.
        return sprintf(
            '<div class="ltms-empty-state ltms-empty-state-login" style="display:flex;flex-direction:column;align-items:center;justify-content:center;min-height:60vh;text-align:center;padding:48px 24px;">
                <div style="font-size:4rem;margin-bottom:16px;" aria-hidden="true">🔒</div>
                <h2 style="margin:0 0 12px;font-size:1.5rem;font-weight:700;color:#111827;">%s</h2>
                <p style="margin:0 0 24px;font-size:1rem;color:#6b7280;max-width:400px;">%s</p>
                <a href="%s" style="display:inline-block;padding:14px 32px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;font-size:1rem;transition:background 0.2s;">%s</a>
            </div>',
            esc_html__( 'Acceso restringido', 'ltms' ),
            esc_html__( 'Debes iniciar sesión como vendedor para acceder a tu panel de control.', 'ltms' ),
            esc_url( $login_url ),
            esc_html__( 'Iniciar sesión', 'ltms' )
        );
    }

    /**
     * Renderiza un aviso para usuarios que no son vendedores.
     *
     * @return string
     */
    private function render_not_vendor_notice(): string {
        $current_user = wp_get_current_user();
        $user_roles   = (array) $current_user->roles;
        $is_admin     = in_array( 'administrator', $user_roles, true )
                     || in_array( 'editor', $user_roles, true );

        // Si es admin, mostrar mensaje contextual y link al WP-admin, no "regístrate"
        if ( $is_admin ) {
            return '<div class="ltms-notice ltms-notice-info" style="max-width:560px;margin:40px auto;padding:20px 24px;background:#f0f6fc;border-left:4px solid #0073aa;border-radius:6px;">'
                . '<p style="font-size:15px;margin:0 0 10px;font-weight:600;">👋 Hola, administrador</p>'
                . '<p style="margin:0 0 12px;">Estás viendo el panel del vendedor como administrador. '
                . 'Este panel es exclusivo para usuarios con rol <strong>ltms_vendor</strong> o <strong>ltms_vendor_premium</strong>.</p>'
                . '<p style="margin:0;"><a href="' . esc_url( admin_url( 'admin.php?page=ltms-dashboard' ) ) . '" class="button" style="margin-right:8px;">← Ir al Admin</a>'
                . '<a href="' . esc_url( admin_url( 'admin.php?page=ltms-vendors' ) ) . '" class="button button-primary">Ver Vendedores</a></p>'
                . '</div>';
        }

        $pages        = get_option( 'ltms_installed_pages', [] );
        $register_id  = $pages['ltms-vendor-register'] ?? 0;
        $register_url = $register_id ? get_permalink( $register_id ) : '';

        $msg = esc_html__( 'Esta página es exclusiva para vendedores registrados.', 'ltms' );
        if ( $register_url ) {
            $msg .= sprintf(
                ' <a href="%s">%s</a>',
                esc_url( $register_url ),
                esc_html__( 'Regístrate como vendedor', 'ltms' )
            );
        }

        return '<div class="ltms-notice ltms-notice-warning"><p>' . $msg . '</p></div>';
    }

    /**
     * v2.9.31 — AJAX: Track vendor download of promotional banner.
     *
     * Incrementa el contador download_count en lt_marketing_banners cuando
     * un vendedor descarga material promocional desde su dashboard.
     *
     * @return void
     */
    public function ajax_track_banner_download(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) && ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        $banner_id = absint( $_POST['banner_id'] ?? 0 );
        if ( ! $banner_id ) {
            wp_send_json_error( [ 'message' => __( 'Banner ID inválido.', 'ltms' ) ], 400 );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_marketing_banners';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE `{$table}` SET download_count = download_count + 1 WHERE id = %d",
                $banner_id
            )
        );
        // phpcs:enable

        wp_send_json_success( [ 'message' => __( 'Descarga registrada.', 'ltms' ) ] );
    }

    /**
     * v2.9.31 — AJAX: Guardar credenciales PosGold del vendor.
     */
    public function ajax_save_posgold_credentials(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        $subdomain = sanitize_text_field( wp_unslash( $_POST['subdomain'] ?? '' ) );
        $token     = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
        $empresaid = absint( $_POST['empresaid'] ?? 1 ) ?: 1;
        $usuarioid = absint( $_POST['usuarioid'] ?? 1 ) ?: 1;
        $bodegaid  = absint( $_POST['bodegaid']  ?? 1 ) ?: 1;

        // LTMS-SAVE-CREDS-FIX (2026-09-27): la vista OCULTA el campo de token
        // dentro de un <details> colapsado ("Actualizar token") cuando ya hay
        // token configurado — re-guardar credenciales (para actualizar
        // subdominio/IDs) enviaba token='' → 400 "Subdominio y Token son
        // obligatorios." → el .fail() de jQuery ignoraba el JSON del 4xx y el
        // vendor veía "Error de red." (verificado end-to-end en producción con
        // sesión real del vendor: HTTP 400 JSON). persist_posgold_credentials
        // YA conserva el valor guardado cuando un campo viene vacío — la
        // validación solo debe rechazar cuando NO hay nada configurado Y el
        // campo está vacío.
        $has_saved_subdomain = (string) get_user_meta( $user_id, 'ltms_posgold_subdomain', true ) !== '';
        $has_saved_token     = (string) get_user_meta( $user_id, 'ltms_posgold_token', true ) !== '';

        if ( ( empty( $subdomain ) && ! $has_saved_subdomain ) || ( empty( $token ) && ! $has_saved_token ) ) {
            wp_send_json_error( [ 'message' => __( 'Subdominio y Token son obligatorios.', 'ltms' ) ], 400 );
        }

        $persisted = $this->persist_posgold_credentials( $user_id, [
            'subdomain' => $subdomain,
            'token'     => $token,
            'empresaid' => $empresaid,
            'usuarioid' => $usuarioid,
            'bodegaid'  => $bodegaid,
        ] );
        if ( is_wp_error( $persisted ) ) {
            wp_send_json_error( [ 'message' => $persisted->get_error_message() ], 400 );
        }

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info( 'POSGOLD_CREDENTIALS_SAVED', sprintf( 'Vendor #%d guardó credenciales PosGold (subdomain=%s)', $user_id, $subdomain ) );
        }

        wp_send_json_success( [ 'message' => __( 'Credenciales guardadas correctamente.', 'ltms' ) ] );
    }

    /**
     * Persiste credenciales PosGold de un vendor con validación y normalización.
     *
     * POSGOLD-004 FIX: normaliza el subdomain (URL completa / dominio goldpos.com.co
     * → subdominio corto) antes de validar y guardar, y rechaza con mensaje claro
     * los emails. El token se cifra con LTMS_Core_Security y se guarda en user_meta
     * (nunca texto plano). Si un campo no viene en el formulario se conserva el
     * valor ya guardado.
     *
     * POSGOLD-002: "Probar conexión" también usa este método, de modo que las
     * credenciales del formulario se persisten antes de probar (mismo patrón
     * VTEX-CONN-001).
     *
     * @param int   $user_id ID del vendor.
     * @param array $form    Campos saneados: subdomain, token, empresaid, usuarioid, bodegaid.
     * @return true|\WP_Error
     */
    private function persist_posgold_credentials( int $user_id, array $form ) {
        $subdomain = (string) ( $form['subdomain'] ?? '' );
        $token     = (string) ( $form['token'] ?? '' );
        $empresaid = (int) ( $form['empresaid'] ?? 1 ) ?: 1;
        $usuarioid = (int) ( $form['usuarioid'] ?? 1 ) ?: 1;
        $bodegaid  = (int) ( $form['bodegaid'] ?? 1 ) ?: 1;

        // Normalizar subdomain (URL/dominio → subdominio corto).
        if ( '' !== $subdomain && class_exists( 'LTMS_Api_PosGold' ) && method_exists( 'LTMS_Api_PosGold', 'normalize_subdomain' ) ) {
            $normalized   = LTMS_Api_PosGold::normalize_subdomain( $subdomain );
            $subdomain = '' !== $normalized ? $normalized : $subdomain;
        }
        if ( '' !== $subdomain && ! preg_match( '/^[a-z0-9][a-z0-9\-]{0,62}[a-z0-9]$/', $subdomain ) ) {
            return new \WP_Error(
                'ltms_posgold_invalid_subdomain',
                __( 'Subdominio inválido. Ingresa solo el nombre corto de tu tienda PosGold (ej. jugueteriataiwan), no la URL completa ni un email.', 'ltms' )
            );
        }

        if ( '' !== $subdomain ) {
            update_user_meta( $user_id, 'ltms_posgold_subdomain', $subdomain );
        }

        if ( '' !== $token ) {
            $token_to_save = $token;
            if ( class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'encrypt' ) ) {
                $encrypted = LTMS_Core_Security::encrypt( $token );
                if ( $encrypted ) {
                    $token_to_save = $encrypted;
                }
            }
            update_user_meta( $user_id, 'ltms_posgold_token', $token_to_save );
        }

        update_user_meta( $user_id, 'ltms_posgold_empresaid', $empresaid );
        update_user_meta( $user_id, 'ltms_posgold_usuarioid', $usuarioid );
        update_user_meta( $user_id, 'ltms_posgold_bodegaid',  $bodegaid );

        return true;
    }

    /**
     * v2.9.31 — AJAX: Probar conexión PosGold del vendor.
     */
    public function ajax_test_posgold_connection(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_PosGold_Sync' ) || ! class_exists( 'LTMS_Api_PosGold' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo PosGold no disponible.', 'ltms' ) ], 500 );
        }

        // POSGOLD-002 FIX: "Probar conexión" acepta las credenciales del formulario
        // y las persiste antes de probar (mismo patrón VTEX-CONN-001). Antes solo
        // leía de la DB: un vendor que acababa de escribir sus credenciales recibía
        // "No has configurado tus credenciales." porque nunca se habían guardado.
        $form = [
            'subdomain' => sanitize_text_field( wp_unslash( $_POST['subdomain'] ?? '' ) ),
            'token'     => sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) ),
            'empresaid' => absint( $_POST['empresaid'] ?? 1 ) ?: 1,
            'usuarioid' => absint( $_POST['usuarioid'] ?? 1 ) ?: 1,
            'bodegaid'  => absint( $_POST['bodegaid'] ?? 1 ) ?: 1,
        ];
        $has_form_values = '' !== $form['subdomain'] || '' !== $form['token'];

        if ( $has_form_values ) {
            $persisted = $this->persist_posgold_credentials( $user_id, $form );
            if ( is_wp_error( $persisted ) ) {
                wp_send_json_error( [ 'message' => $persisted->get_error_message() ], 400 );
            }
        }

        $creds = LTMS_PosGold_Sync::get_vendor_credentials( $user_id );
        if ( ! $creds['configured'] ) {
            wp_send_json_error( [ 'message' => __( 'No has configurado tus credenciales PosGold. Completa el formulario y pulsa "Guardar credenciales".', 'ltms' ) ], 400 );
        }

        $result = LTMS_Api_PosGold::test_connection(
            $creds['subdomain'],
            $creds['token'],
            $creds['empresaid'],
            $creds['usuarioid']
        );

        if ( $result['success'] ) {
            wp_send_json_success( [ 'message' => $result['message'] ] );
        } else {
            wp_send_json_error( [ 'message' => $result['message'] ] );
        }
    }

    /**
     * v2.9.31 — AJAX: Sincronizar productos PosGold → WooCommerce.
     *
     * POSGOLD-SYNC-BG FIX: antes este handler ejecutaba sync_vendor_products()
     * en el MISMO request AJAX. Con catálogos grandes el request superaba el
     * max_execution_time/timeout del hosting (SiteGround) y el navegador
     * mostraba "Error de red." después de varios minutos. Ahora:
     *   1. Persiste el filtro de categorías ACTUAL del formulario (lo que el
     *      vendor ve marcado se sincroniza — evita "0 productos" por un filtro
     *      viejo/no guardado).
     *   2. Programa la sync en background vía WP-Cron (LTMS_PosGold_Sync::schedule_sync)
     *      y devuelve de inmediato. El frontend hace polling a
     *      ltms_get_posgold_sync_status hasta que termine.
     */
    public function ajax_sync_posgold_products(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_PosGold_Sync' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo PosGold no disponible.', 'ltms' ) ], 500 );
        }

        // 1. Persistir el filtro de categorías actual (CSV o JSON) antes de
        //    programar, para que la sync use exactamente lo que el vendor ve.
        //    El JS NUEVO siempre envía category_ids (incluso vacío → deseleccionó
        //    todas → sincronizar TODO). El JS viejo no lo envía: se respeta el
        //    filtro guardado para no limpiarlo por error.
        $has_filter_param = isset( $_POST['category_ids'] );
        $category_csv     = sanitize_text_field( wp_unslash( $_POST['category_ids'] ?? '' ) );
        if ( $has_filter_param ) {
            $ids = $this->parse_category_ids( $category_csv );
            update_user_meta( $user_id, 'ltms_posgold_category_ids', wp_json_encode( $ids ) );
            update_user_meta( $user_id, 'ltms_posgold_category_ids_csv', implode( ',', $ids ) );
        }

        // 2. Programar en background.
        $result = LTMS_PosGold_Sync::schedule_sync( $user_id );

        if ( ! $result['success'] ) {
            wp_send_json_error( [ 'message' => $result['message'] ] );
        }

        // Baseline del último resultado para que el polling detecte el resultado
        // NUEVO de esta sync (completed_at distinto al que ya existía).
        $status = LTMS_PosGold_Sync::get_sync_status( $user_id );

        wp_send_json_success( [
            'message'      => $result['message'],
            'scheduled'    => true,
            'baseline'     => isset( $status['last_result']['completed_at'] ) ? $status['last_result']['completed_at'] : null,
            'category_csv' => $category_csv,
        ] );
    }

    /**
     * v2.9.31 — AJAX: Estado de la sync PosGold en background (polling).
     */
    public function ajax_get_posgold_sync_status(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_PosGold_Sync' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo PosGold no disponible.', 'ltms' ) ], 500 );
        }

        wp_send_json_success( LTMS_PosGold_Sync::get_sync_status( $user_id ) );
    }

    /**
     * v2.9.31 — AJAX: Guardar filtro de categorías PosGold del vendor.
     */
    public function ajax_save_posgold_categories(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        // v2.9.70 P3-9: Guardar como JSON en vez de CSV (más robusto).
        // Mantener backward compatibility: si llega CSV, convertir a JSON.
        // POSGOLD-SYNC-BG: aceptar también JSON (JS viejo cacheado podía enviarlo).
        $raw = sanitize_text_field( $_POST['category_ids'] ?? '' ); // phpcs:ignore
        $sanitized = $this->parse_category_ids( $raw );
        // Guardar como JSON.
        $clean_json = wp_json_encode( $sanitized );
        update_user_meta( $user_id, 'ltms_posgold_category_ids', $clean_json );

        // También guardar versión CSV para backward compatibility con sync engine.
        $clean_csv = implode( ',', $sanitized );
        update_user_meta( $user_id, 'ltms_posgold_category_ids_csv', $clean_csv );

        wp_send_json_success( [
            'message'      => __( 'Categorías guardadas correctamente.', 'ltms' ),
            'category_ids' => $clean_csv, // Response sigue siendo CSV para el JS.
        ] );
    }

    /**
     * v2.9.31 — AJAX: Guardar reglas de precio PosGold del vendor.
     */
    public function ajax_save_posgold_rules(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_PosGold_Price_Calculator' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo PosGold no disponible.', 'ltms' ) ], 500 );
        }

        // POSGOLD-RULES-PARITY (2026-09-26): transporte y gasto publicitario como
        // MONTO FIJO (COP/MXN) — paridad 1:1 con ajax_save_vtex_rules
        // (VTEX-RULES-FIX). Los % legacy ya no se aceptan: los metas viejos
        // ltms_posgold_price_*_pct quedan huérfanos en DB (mismo criterio que
        // VTEX). Comisión Lo Tengo default 12 (antes 10 heredado de PosGold).
        $rules = [
            'is_redi'                => sanitize_text_field( wp_unslash( $_POST['is_redi'] ?? 'no' ) ) === 'yes',
            'transport_amount'       => (float) ( $_POST['transport_amount'] ?? 0 ),
            'advertising_amount'     => (float) ( $_POST['advertising_amount'] ?? 0 ),
            'returns_pct'            => (float) ( $_POST['returns_pct'] ?? 0 ),
            'margin_pct'             => (float) ( $_POST['margin_pct'] ?? 30 ),
            'lotengo_commission_pct' => (float) ( $_POST['lotengo_commission_pct'] ?? 12 ),
            'iva_pct'                => (float) ( $_POST['iva_pct'] ?? 19 ),
            'redi_cost_pct'          => (float) ( $_POST['redi_cost_pct'] ?? 0 ),
            'round_multiple'         => (int)   ( $_POST['round_multiple'] ?? 1000 ),
            // TAIWAN-MIRROR TM-4 (2026-11-10): piso de precio del vendor
            // (regla 11 de Taiwan). 0 = deshabilitado.
            'min_price'              => (float) ( $_POST['min_price'] ?? 0 ),
        ];

        // Validar rangos (mismos topes que VTEX: montos hasta 10M, no cap 100).
        $rules['transport_amount']       = max( 0, min( 10000000, $rules['transport_amount'] ) );
        $rules['advertising_amount']     = max( 0, min( 10000000, $rules['advertising_amount'] ) );
        $rules['returns_pct']            = max( 0, min( 100, $rules['returns_pct'] ) );
        $rules['margin_pct']             = max( 0, min( 500, $rules['margin_pct'] ) );
        $rules['lotengo_commission_pct'] = max( 0, min( 50, $rules['lotengo_commission_pct'] ) );
        $rules['redi_cost_pct']          = max( 0, min( 100, $rules['redi_cost_pct'] ) );
        $rules['round_multiple']         = max( 1, $rules['round_multiple'] );
        $rules['min_price']              = max( 0, min( 10000000, $rules['min_price'] ) );

        LTMS_PosGold_Price_Calculator::save_vendor_rules( $user_id, $rules );

        wp_send_json_success( [ 'message' => __( 'Reglas de precio guardadas correctamente.', 'ltms' ) ] );
    }

    /**
     * v2.9.31 — AJAX: Guardar plantilla SEO PosGold del vendor.
     */
    public function ajax_save_posgold_seo(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        $template = sanitize_text_field( $_POST['seo_template'] ?? '' );
        if ( empty( $template ) ) {
            $template = '{nombre} {marca} {categoria}';
        }

        // Validar que solo contenga placeholders permitidos y texto plano.
        $allowed_placeholders = [ '{nombre}', '{marca}', '{categoria}', '{modelo}', '{codigo}' ];
        $check                = $template;
        foreach ( $allowed_placeholders as $ph ) {
            $check = str_replace( $ph, '', $check );
        }
        // Si después de quitar placeholders quedan caracteres raros, rechazar.
        if ( preg_match( '/[<>{}]/', $check ) ) {
            wp_send_json_error( [ 'message' => __( 'Plantilla inválida. Solo se permiten los placeholders {nombre}, {marca}, {categoria}, {modelo}, {codigo} y texto plano.', 'ltms' ) ], 400 );
        }

        update_user_meta( $user_id, 'ltms_posgold_seo_template', $template );

        wp_send_json_success( [ 'message' => __( 'Plantilla SEO guardada correctamente.', 'ltms' ) ] );
    }

    /**
     * v2.9.31 — AJAX: Obtener categorías PosGold del vendor (para dropdown).
     *
     * Llama a LTMS_Api_PosGold::get_categories() que intenta primero el
     * endpoint dedicado /apiGold/CategoriaApi/GetCategoria y hace fallback
     * extrayendo categorías de los productos si aquel no existe.
     *
     * Cachea el resultado 1 hora para no llamar a la API en cada render.
     *
     * @return void
     */
    public function ajax_get_posgold_categories(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_PosGold_Sync' ) || ! class_exists( 'LTMS_Api_PosGold' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo PosGold no disponible.', 'ltms' ) ], 500 );
        }

        $creds = LTMS_PosGold_Sync::get_vendor_credentials( $user_id );
        if ( ! $creds['configured'] ) {
            wp_send_json_error( [ 'message' => __( 'No has configurado tus credenciales PosGold.', 'ltms' ) ], 400 );
        }

        // Cache transitorio (1 hora) — las categorías no cambian frecuentemente.
        $cache_key = 'ltms_posgold_cats_' . $user_id;
        $cached    = get_transient( $cache_key );
        if ( is_array( $cached ) && ! empty( $cached ) ) {
            wp_send_json_success( [
                'categories' => $cached,
                'source'     => 'cache',
                'message'    => __( 'Categorías cargadas desde cache.', 'ltms' ),
            ] );
        }

        // Forzar refresco si se pidió.
        $force_refresh = sanitize_text_field( $_POST['force_refresh'] ?? 'no' ) === 'yes';

        if ( ! $force_refresh ) {
            $result = LTMS_Api_PosGold::get_categories(
                $creds['subdomain'],
                $creds['token'],
                $creds['empresaid'],
                $creds['usuarioid']
            );
        } else {
            // En refresco forzado, bypasear el cache del endpoint de categorías
            // yendo directo al fallback (productos) para datos frescos.
            $result = LTMS_Api_PosGold::get_categories(
                $creds['subdomain'],
                $creds['token'],
                $creds['empresaid'],
                $creds['usuarioid']
            );
        }

        if ( ! $result['success'] ) {
            wp_send_json_error( [ 'message' => $result['error'] ] );
        }

        // Cachear 1 hora.
        set_transient( $cache_key, $result['categories'], HOUR_IN_SECONDS );

        wp_send_json_success( [
            'categories' => $result['categories'],
            'source'     => $result['source'] ?? 'endpoint',
            'message'    => sprintf(
                /* translators: %d: número de categorías */
                _n( '%d categoría encontrada.', '%d categorías encontradas.', count( $result['categories'] ), 'ltms' ),
                count( $result['categories'] )
            ),
        ] );
    }

    /**
     * POSGOLD-RECALC (2026-09-25): re-aplica las reglas de precio ACTUALES del
     * vendor a todos sus productos sincronizados de PosGold, usando el costo
     * original persistido en el meta _ltms_posgold_cost (precio de la API
     * PosGold antes de reglas). Permite al vendedor ajustar reglas y re-preciar
     * el catálogo SIN re-descargar de la API ni tocar cada producto a mano
     * (paridad con ajax_recalculate_vtex_prices / PRICE-RECALC).
     *
     * Procesa en lotes de 100 (offset vía $_POST['offset']) para no exceder
     * el tiempo del request; el JS encadena llamadas hasta que
     * remaining = 0.
     */
    public function ajax_recalculate_posgold_prices(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_PosGold_Price_Calculator' ) || ! class_exists( 'LTMS_PosGold_Sync' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo PosGold no disponible.', 'ltms' ) ], 500 );
        }

        $offset    = max( 0, (int) ( $_POST['offset'] ?? 0 ) );
        $batch     = 100;
        $rules     = LTMS_PosGold_Price_Calculator::get_vendor_rules( $user_id );
        $total     = 0;
        $processed = 0;
        $updated   = 0;
        $errors    = [];

        $query = new \WP_Query( [
            'post_type'      => 'product',
            'post_status'    => [ 'publish', 'draft', 'pending' ],
            'author'         => $user_id,
            'posts_per_page' => $batch,
            'offset'         => $offset,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'meta_query'     => [
                [
                    'key'     => LTMS_PosGold_Sync::SYNC_META_KEY,
                    'compare' => 'EXISTS',
                ],
            ],
            'no_found_rows'  => false,
        ] );

        $total = (int) $query->found_posts;

        foreach ( $query->posts as $post ) {
            $product = wc_get_product( $post->ID );
            if ( ! $product ) {
                $errors[] = sprintf( 'Producto #%d no encontrado', $post->ID );
                $processed++;
                continue;
            }

            $cost = (float) get_post_meta( $post->ID, LTMS_PosGold_Sync::COST_META_KEY, true );
            if ( $cost <= 0 ) {
                // Sin costo persistido: no se puede recalcular (se necesita 1
                // re-sync para backfill del costo — productos sincronizados
                // antes de POSGOLD-RECALC no tienen el meta).
                $errors[] = sprintf( 'Producto #%d sin costo (_ltms_posgold_cost)', $post->ID );
                $processed++;
                continue;
            }

            $price_calc = LTMS_PosGold_Price_Calculator::calculate( $cost, $rules );
            $new_price  = (float) $price_calc['price'];

            $product->set_regular_price( number_format( max( 0, $new_price ), 2, '.', '' ) );
            $product->save();

            $updated++;
            $processed++;
        }
        wp_reset_postdata();

        $processed_so_far = $offset + $processed;
        $remaining        = max( 0, $total - $processed_so_far );

        if ( ! empty( $errors ) && $processed === count( $errors ) && $updated === 0 && $remaining === 0 ) {
            // Todos los productos del lote fallaron y no queda ninguno.
            wp_send_json_error( [
                'message'    => __( 'No se pudo recalcular: los productos no tienen costo persistido (_ltms_posgold_cost). Ejecuta una sincronización primero para guardar el costo.', 'ltms' ),
                'errors'     => array_slice( $errors, 0, 10 ),
                'total'      => $total,
                'updated'    => $updated,
                'remaining'  => $remaining,
                'offset'     => $processed_so_far,
            ], 400 );
        }

        wp_send_json_success( [
            'message'   => sprintf(
                /* translators: %d: productos recalculados */
                __( 'Precios recalculados: %d productos actualizados.', 'ltms' ),
                $updated
            ),
            'total'     => $total,
            'processed' => $processed_so_far,
            'updated'   => $updated,
            'remaining' => $remaining,
            'offset'    => $processed_so_far,
            'errors'    => array_slice( $errors, 0, 10 ),
        ] );
    }

    /**
     * v2.9.323 — AJAX: Guardar credenciales VTEX del vendor.
     */
    public function ajax_save_vtex_credentials(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_Vtex_Sync' ) || ! class_exists( 'LTMS_Api_Vtex' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo VTEX no disponible.', 'ltms' ) ], 500 );
        }

        $form = [
            'account_name' => sanitize_text_field( wp_unslash( $_POST['account_name'] ?? '' ) ),
            'environment'  => sanitize_text_field( wp_unslash( $_POST['environment'] ?? '' ) ),
            'app_key'      => sanitize_text_field( wp_unslash( $_POST['app_key'] ?? '' ) ),
            'app_token'    => sanitize_text_field( wp_unslash( $_POST['app_token'] ?? '' ) ),
        ];

        $persisted = $this->persist_vtex_credentials( $user_id, $form );
        if ( is_wp_error( $persisted ) ) {
            wp_send_json_error( [ 'message' => $persisted->get_error_message() ], 400 );
        }

        // Requisito del guardado: configuración completa (account + key + token).
        $creds = LTMS_Vtex_Sync::get_vendor_credentials( $user_id );
        if ( ! $creds['configured'] ) {
            wp_send_json_error( [ 'message' => __( 'Account name, AppKey y AppToken son obligatorios.', 'ltms' ) ], 400 );
        }

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info( 'VTEX_CREDENTIALS_SAVED', sprintf( 'Vendor #%d guardó credenciales VTEX (account=%s)', $user_id, $creds['account_name'] ) );
        }

        wp_send_json_success( [ 'message' => __( 'Credenciales guardadas correctamente.', 'ltms' ) ] );
    }

    /**
     * Persiste credenciales VTEX de un vendor con validación y normalización.
     *
     * VTEX-CONN-003 FIX: normaliza el accountName (URL completa / dominio myvtex
     * → subdominio corto) antes de validar y guardar, y rechaza con mensaje claro
     * los emails. AppKey/AppToken se cifran con LTMS_Core_Security y se guardan
     * en user_meta (nunca texto plano). Si un campo no viene en el formulario se
     * conserva el valor ya guardado.
     *
     * @param int   $user_id ID del vendor.
     * @param array $form    Campos saneados: account_name, environment, app_key, app_token.
     * @return true|\WP_Error
     */
    private function persist_vtex_credentials( int $user_id, array $form ) {
        $account_name = (string) ( $form['account_name'] ?? '' );
        $environment  = (string) ( $form['environment'] ?? '' );
        $app_key      = (string) ( $form['app_key'] ?? '' );
        $app_token    = (string) ( $form['app_token'] ?? '' );

        // Normalizar accountName (URL/dominio → subdominio corto de la cuenta).
        if ( '' !== $account_name && class_exists( 'LTMS_Api_Vtex' ) ) {
            $normalized   = LTMS_Api_Vtex::normalize_account_name( $account_name );
            $account_name = '' !== $normalized ? $normalized : $account_name;
        }
        if ( '' !== $account_name && ! preg_match( '/^[a-z0-9][a-z0-9\-]{0,62}[a-z0-9]$/', $account_name ) ) {
            return new \WP_Error(
                'ltms_vtex_invalid_account',
                __( 'Account name inválido. Ingresa solo el nombre corto de tu cuenta VTEX (ej. mistienda), no la URL completa ni un email.', 'ltms' )
            );
        }
        if ( '' !== $environment && ! preg_match( '/^[a-z0-9][a-z0-9\-]{0,62}[a-z0-9]$/', $environment ) ) {
            return new \WP_Error(
                'ltms_vtex_invalid_environment',
                __( 'Environment inválido. Usa solo letras, números y guiones.', 'ltms' )
            );
        }

        // AppKey + AppToken siempre juntos.
        $has_key   = '' !== $app_key;
        $has_token = '' !== $app_token;
        if ( $has_key !== $has_token ) {
            return new \WP_Error(
                'ltms_vtex_incomplete_creds',
                __( 'AppKey y AppToken deben pegarse juntos. Si solo cambias uno, vuelve a pegar ambos desde tu admin VTEX.', 'ltms' )
            );
        }

        if ( '' !== $account_name ) {
            update_user_meta( $user_id, 'ltms_vtex_account_name', $account_name );
        }
        if ( '' !== $environment ) {
            update_user_meta( $user_id, 'ltms_vtex_environment', $environment );
        }

        if ( $has_key ) {
            $key_to_save   = $app_key;
            $token_to_save = $app_token;
            if ( class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'encrypt' ) ) {
                $enc_key   = LTMS_Core_Security::encrypt( $app_key );
                $enc_token = LTMS_Core_Security::encrypt( $app_token );
                if ( $enc_key )   { $key_to_save = $enc_key; }
                if ( $enc_token ) { $token_to_save = $enc_token; }
            }
            update_user_meta( $user_id, 'ltms_vtex_app_key',   $key_to_save );
            update_user_meta( $user_id, 'ltms_vtex_app_token', $token_to_save );
        }

        return true;
    }

    /**
     * v2.9.323 — AJAX: Probar conexión VTEX del vendor.
     */
    public function ajax_test_vtex_connection(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_Vtex_Sync' ) || ! class_exists( 'LTMS_Api_Vtex' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo VTEX no disponible.', 'ltms' ) ], 500 );
        }

        // VTEX-CONN-001 FIX: "Probar conexión" acepta las credenciales del
        // formulario y las persiste antes de probar. Antes solo leía de la DB:
        // un vendor que acababa de escribir sus credenciales recibía
        // "No has configurado tus credenciales VTEX." porque nunca se habían
        // guardado (el caso real de kosmetic — 0 credenciales en user_meta).
        $form = [
            'account_name' => sanitize_text_field( wp_unslash( $_POST['account_name'] ?? '' ) ),
            'environment'  => sanitize_text_field( wp_unslash( $_POST['environment'] ?? '' ) ),
            'app_key'      => sanitize_text_field( wp_unslash( $_POST['app_key'] ?? '' ) ),
            'app_token'    => sanitize_text_field( wp_unslash( $_POST['app_token'] ?? '' ) ),
        ];
        $has_form_values = '' !== $form['account_name'] || '' !== $form['app_key'] || '' !== $form['app_token'];

        if ( $has_form_values ) {
            $persisted = $this->persist_vtex_credentials( $user_id, $form );
            if ( is_wp_error( $persisted ) ) {
                wp_send_json_error( [ 'message' => $persisted->get_error_message() ], 400 );
            }
        }

        $creds = LTMS_Vtex_Sync::get_vendor_credentials( $user_id );
        if ( ! $creds['configured'] ) {
            wp_send_json_error( [ 'message' => __( 'No has configurado tus credenciales VTEX. Completa el formulario y pulsa "Guardar credenciales".', 'ltms' ) ], 400 );
        }

        $result = LTMS_Api_Vtex::test_connection(
            $creds['account_name'],
            $creds['app_key'],
            $creds['app_token'],
            $creds['environment']
        );

        if ( $result['success'] ) {
            wp_send_json_success( [
                'message'        => $result['message'],
                'products_count' => $result['products_count'] ?? 0,
            ] );
        } else {
            wp_send_json_error( [ 'message' => $result['message'] ] );
        }
    }

    /**
     * v2.9.323 — AJAX: Programar sincronización VTEX → WooCommerce (background).
     *
     * VTEX-SYNC-BG FIX: antes este handler ejecutaba sync_vendor_products() en
     * el MISMO request AJAX. Con catálogos medianos el request superaba el
     * max_execution_time/timeout del hosting (SiteGround) y el navegador
     * mostraba "Error de red." después de varios minutos. Ahora:
     *   1. Persiste el filtro de categorías ACTUAL del formulario (lo que el
     *      vendor ve marcado se sincroniza — evita "0 productos" por un filtro
     *      viejo/no guardado).
     *   2. Programa la sync en background vía WP-Cron (LTMS_Vtex_Sync::schedule_sync)
     *      y devuelve de inmediato. El frontend hace polling a
     *      ltms_get_vtex_sync_status hasta que termine.
     */
    public function ajax_sync_vtex_products(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_Vtex_Sync' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo VTEX no disponible.', 'ltms' ) ], 500 );
        }

        // 1. Persistir el filtro de categorías actual (CSV o JSON) antes de
        //    programar, para que la sync use exactamente lo que el vendor ve.
        //    El JS NUEVO siempre envía category_ids (incluso vacío → deseleccionó
        //    todas → sincronizar TODO). El JS viejo no lo envía: se respeta el
        //    filtro guardado para no limpiarlo por error.
        $has_filter_param = isset( $_POST['category_ids'] );
        $category_csv     = sanitize_text_field( wp_unslash( $_POST['category_ids'] ?? '' ) );
        if ( $has_filter_param ) {
            $ids = $this->parse_category_ids( $category_csv );
            update_user_meta( $user_id, 'ltms_vtex_category_ids', wp_json_encode( $ids ) );
            update_user_meta( $user_id, 'ltms_vtex_category_ids_csv', implode( ',', $ids ) );
        }

        // 2. Programar en background.
        $result = LTMS_Vtex_Sync::schedule_sync( $user_id );

        if ( ! $result['success'] ) {
            wp_send_json_error( [ 'message' => $result['message'] ] );
        }

        // Baseline del último resultado para que el polling detecte el resultado
        // NUEVO de esta sync (completed_at distinto al que ya existía).
        $status = LTMS_Vtex_Sync::get_sync_status( $user_id );

        wp_send_json_success( [
            'message'      => $result['message'],
            'scheduled'    => true,
            'baseline'     => isset( $status['last_result']['completed_at'] ) ? $status['last_result']['completed_at'] : null,
            'category_csv' => $category_csv,
        ] );
    }

    /**
     * v2.9.323 — AJAX: Estado de la sync VTEX en background (polling).
     */
    public function ajax_get_vtex_sync_status(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_Vtex_Sync' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo VTEX no disponible.', 'ltms' ) ], 500 );
        }

        wp_send_json_success( LTMS_Vtex_Sync::get_sync_status( $user_id ) );
    }

    /**
     * Parsea una lista de ids de categoría que puede venir como CSV ("1,2") o
     * como JSON (["1","2"]) y la normaliza a un array de strings numéricas.
     *
     * @param string $raw Valor crudo del campo category_ids.
     * @return string[]
     */
    private function parse_category_ids( string $raw ): array {
        $raw = trim( $raw );
        if ( '' === $raw ) {
            return [];
        }

        $parts = [];
        if ( str_starts_with( $raw, '[' ) ) {
            $decoded = json_decode( $raw, true );
            if ( is_array( $decoded ) ) {
                foreach ( $decoded as $id ) {
                    $parts[] = (string) $id;
                }
            }
        } else {
            $parts = array_map( 'trim', explode( ',', $raw ) );
        }

        $sanitized = [];
        foreach ( $parts as $id ) {
            if ( is_numeric( $id ) ) {
                $sanitized[] = (string) absint( $id );
            }
        }
        return $sanitized;
    }

    /**
     * v2.9.323 — AJAX: Guardar filtro de categorías VTEX del vendor.
     */
    public function ajax_save_vtex_categories(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        $raw  = sanitize_text_field( wp_unslash( $_POST['category_ids'] ?? '' ) );
        $sanitized = $this->parse_category_ids( $raw );

        $clean_json = wp_json_encode( $sanitized );
        update_user_meta( $user_id, 'ltms_vtex_category_ids', $clean_json );

        $clean_csv = implode( ',', $sanitized );
        update_user_meta( $user_id, 'ltms_vtex_category_ids_csv', $clean_csv );

        wp_send_json_success( [
            'message'      => __( 'Categorías guardadas correctamente.', 'ltms' ),
            'category_ids' => $clean_csv,
        ] );
    }

    /**
     * v2.9.323 — AJAX: Guardar reglas de precio VTEX del vendor.
     *
     * VTEX-RULES-FIX (2026-09-23):
     * - Comisión Lo Tengo default 12 (antes 10) cuando el POST no la envía.
     * - Transporte y gasto publicitario como MONTO FIJO (transport_amount /
     *   advertising_amount, COP/MXN según país del vendor) — antes % del costo
     *   base (transport_pct/advertising_pct, keys removidas). Los montos NO se
     *   limitan a 0-100: se validan contra un tope de 10.000.000.
     */
    public function ajax_save_vtex_rules(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_Vtex_Price_Calculator' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo VTEX no disponible.', 'ltms' ) ], 500 );
        }

        $rules = [
            'is_redi'                => sanitize_text_field( wp_unslash( $_POST['is_redi'] ?? 'no' ) ) === 'yes',
            'transport_amount'       => (float) ( $_POST['transport_amount'] ?? 0 ),
            'advertising_amount'     => (float) ( $_POST['advertising_amount'] ?? 0 ),
            'returns_pct'            => (float) ( $_POST['returns_pct'] ?? 0 ),
            'margin_pct'             => (float) ( $_POST['margin_pct'] ?? 30 ),
            'lotengo_commission_pct' => (float) ( $_POST['lotengo_commission_pct'] ?? 12 ),
            'iva_pct'                => (float) ( $_POST['iva_pct'] ?? 19 ),
            'redi_cost_pct'          => (float) ( $_POST['redi_cost_pct'] ?? 0 ),
            'round_multiple'         => (int)   ( $_POST['round_multiple'] ?? 1000 ),
            // TAIWAN-MIRROR TM-4 (2026-11-10): piso de precio del vendor
            // (regla 11 de Taiwan). 0 = deshabilitado. Paridad con PosGold.
            'min_price'              => (float) ( $_POST['min_price'] ?? 0 ),
        ];

        $rules['transport_amount']       = max( 0, min( 10000000, $rules['transport_amount'] ) );
        $rules['advertising_amount']     = max( 0, min( 10000000, $rules['advertising_amount'] ) );
        $rules['returns_pct']            = max( 0, min( 100, $rules['returns_pct'] ) );
        $rules['margin_pct']             = max( 0, min( 500, $rules['margin_pct'] ) );
        $rules['lotengo_commission_pct'] = max( 0, min( 50, $rules['lotengo_commission_pct'] ) );
        $rules['redi_cost_pct']          = max( 0, min( 100, $rules['redi_cost_pct'] ) );
        $rules['round_multiple']         = max( 1, $rules['round_multiple'] );
        $rules['min_price']              = max( 0, min( 10000000, $rules['min_price'] ) );

        LTMS_Vtex_Price_Calculator::save_vendor_rules( $user_id, $rules );

        wp_send_json_success( [ 'message' => __( 'Reglas de precio guardadas correctamente.', 'ltms' ) ] );
    }

    /**
     * v2.9.332 — AJAX: Recalcular precios de los productos VTEX existentes.
     *
     * PRICE-RECALC FIX: re-aplica las reglas de precio ACTUALES del vendor a
     * todos sus productos sincronizados de VTEX, usando el costo original
     * persistido en el meta _ltms_vtex_cost (precio VTEX antes de reglas).
     * Permite al vendedor ajustar reglas y re-preciar el catálogo SIN
     * re-descargar de la API ni tocar cada producto a mano.
     *
     * Procesa en lotes de 100 (offset vía $_POST['offset']) para no exceder
     * el tiempo del request; el JS encadena llamadas hasta que
     * remaining = 0.
     */
    public function ajax_recalculate_vtex_prices(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_Vtex_Price_Calculator' ) || ! class_exists( 'LTMS_Vtex_Sync' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo VTEX no disponible.', 'ltms' ) ], 500 );
        }

        $offset    = max( 0, (int) ( $_POST['offset'] ?? 0 ) );
        $batch     = 100;
        $rules     = LTMS_Vtex_Price_Calculator::get_vendor_rules( $user_id );
        $total     = 0;
        $processed = 0;
        $updated   = 0;
        $errors    = [];

        $query = new \WP_Query( [
            'post_type'      => 'product',
            'post_status'    => [ 'publish', 'draft', 'pending' ],
            'author'         => $user_id,
            'posts_per_page' => $batch,
            'offset'         => $offset,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'meta_query'     => [
                [
                    'key'     => '_ltms_vtex_synced',
                    'compare' => 'EXISTS',
                ],
            ],
            'no_found_rows'  => false,
        ] );

        $total = (int) $query->found_posts;

        foreach ( $query->posts as $post ) {
            $product = wc_get_product( $post->ID );
            if ( ! $product ) {
                $errors[] = sprintf( 'Producto #%d no encontrado', $post->ID );
                $processed++;
                continue;
            }

            $cost = (float) get_post_meta( $post->ID, '_ltms_vtex_cost', true );
            if ( $cost <= 0 ) {
                // Sin costo persistido: no se puede recalcular (se necesita 1
                // re-sync para backfill del costo).
                $errors[] = sprintf( 'Producto #%d sin costo (_ltms_vtex_cost)', $post->ID );
                $processed++;
                continue;
            }

            $price_calc = LTMS_Vtex_Price_Calculator::calculate( $cost, $rules );
            $new_price  = (float) $price_calc['price'];

            $product->set_regular_price( number_format( max( 0, $new_price ), 2, '.', '' ) );
            $product->save();

            $updated++;
            $processed++;
        }
        wp_reset_postdata();

        $processed_so_far = $offset + $processed;
        $remaining        = max( 0, $total - $processed_so_far );

        if ( ! empty( $errors ) && $processed === count( $errors ) && $updated === 0 && $remaining === 0 ) {
            // Todos los productos del lote fallaron y no queda ninguno.
            wp_send_json_error( [
                'message'    => __( 'No se pudo recalcular: los productos no tienen costo persistido (_ltms_vtex_cost). Ejecuta una sincronización primero para guardar el costo.', 'ltms' ),
                'errors'     => array_slice( $errors, 0, 10 ),
                'total'      => $total,
                'updated'    => $updated,
                'remaining'  => $remaining,
                'offset'     => $processed_so_far,
            ], 400 );
        }

        wp_send_json_success( [
            'message'   => sprintf(
                /* translators: %d: productos recalculados */
                __( 'Precios recalculados: %d productos actualizados.', 'ltms' ),
                $updated
            ),
            'total'     => $total,
            'processed' => $processed_so_far,
            'updated'   => $updated,
            'remaining' => $remaining,
            'offset'    => $processed_so_far,
            'errors'    => array_slice( $errors, 0, 10 ),
        ] );
    }

    /**
     * v2.9.323 — AJAX: Guardar plantilla SEO VTEX del vendor.
     */
    public function ajax_save_vtex_seo(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        $template = sanitize_text_field( wp_unslash( $_POST['seo_template'] ?? '' ) );
        if ( empty( $template ) ) {
            $template = '{nombre} {marca} {categoria}';
        }

        $allowed_placeholders = [ '{nombre}', '{marca}', '{categoria}', '{modelo}', '{codigo}' ];
        $check = $template;
        foreach ( $allowed_placeholders as $ph ) {
            $check = str_replace( $ph, '', $check );
        }
        if ( preg_match( '/[<>{}]/', $check ) ) {
            wp_send_json_error( [ 'message' => __( 'Plantilla inválida. Solo se permiten los placeholders {nombre}, {marca}, {categoria}, {modelo}, {codigo} y texto plano.', 'ltms' ) ], 400 );
        }

        update_user_meta( $user_id, 'ltms_vtex_seo_template', $template );

        wp_send_json_success( [ 'message' => __( 'Plantilla SEO guardada correctamente.', 'ltms' ) ] );
    }

    /**
     * v2.9.323 — AJAX: Obtener categorías VTEX del vendor (árbol → lista plana).
     */
    public function ajax_get_vtex_categories(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        if ( ! class_exists( 'LTMS_Vtex_Sync' ) || ! class_exists( 'LTMS_Api_Vtex' ) ) {
            wp_send_json_error( [ 'message' => __( 'Módulo VTEX no disponible.', 'ltms' ) ], 500 );
        }

        $creds = LTMS_Vtex_Sync::get_vendor_credentials( $user_id );
        if ( ! $creds['configured'] ) {
            wp_send_json_error( [ 'message' => __( 'No has configurado tus credenciales VTEX.', 'ltms' ) ], 400 );
        }

        // Cache transitorio (1 hora).
        $cache_key = 'ltms_vtex_cats_' . $user_id;
        $force_refresh = sanitize_text_field( wp_unslash( $_POST['force_refresh'] ?? 'no' ) ) === 'yes';
        if ( ! $force_refresh ) {
            $cached = get_transient( $cache_key );
            if ( is_array( $cached ) && ! empty( $cached ) ) {
                wp_send_json_success( [
                    'categories' => $cached,
                    'source'     => 'cache',
                    'message'    => __( 'Categorías cargadas desde cache.', 'ltms' ),
                ] );
            }
        }

        $result = LTMS_Api_Vtex::get_category_tree(
            $creds['account_name'],
            $creds['app_key'],
            $creds['app_token'],
            4,
            $creds['environment']
        );

        if ( ! $result['success'] ) {
            wp_send_json_error( [ 'message' => $result['error'] ] );
        }

        $categories = LTMS_Api_Vtex::flatten_categories( $result['data'] );
        set_transient( $cache_key, $categories, HOUR_IN_SECONDS );

        wp_send_json_success( [
            'categories' => $categories,
            'source'     => 'endpoint',
            'message'    => sprintf(
                /* translators: %d: número de categorías */
                _n( '%d categoría encontrada.', '%d categorías encontradas.', count( $categories ), 'ltms' ),
                count( $categories )
            ),
        ] );
    }

    /**
     * v2.9.31 — AJAX: Activity Feed del vendor (home dashboard).
     *
     * El JS ltms-ux-enhancements.js llama a este endpoint para mostrar
     * actividad reciente en el home del vendor. Antes no existía y causaba
     * error AJAX "Algo salió mal".
     *
     * @return void
     */
    public function ajax_get_activity_feed(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        $limit = min( 50, max( 5, (int) ( $_POST['limit'] ?? 10 ) ) );

        // Construir feed de actividad desde múltiples fuentes.
        $activities = [];

        // 1. Pedidos recientes del vendor. FEED-COMMISSION-AUDIT-2026-12-12:
        // reutilizar el resolver canónico (single, multi-vendor y ReDi), no la
        // meta inexistente '_vendor_id' que dejaba el activity feed vacío.
        $order_result = $this->get_vendor_orders( $user_id, 1, $limit, '' );
        foreach ( $order_result['orders'] as $order ) {
            // FEED-COMMISSION-AUDIT-2026-12-12: estados no cobrados no son ingreso.
            if ( ! in_array( $order['status'], [ 'processing', 'completed', 'on-hold' ], true ) ) {
                continue;
            }
            $timestamp = (int) ( $order['timestamp'] ?? 0 );
            $activities[] = [
                'type'        => 'order',
                'title'       => sprintf(
                    /* translators: %s: número de pedido */
                    __( 'Pedido #%s', 'ltms' ),
                    $order['number']
                ),
                'description' => sprintf(
                    /* translators: %s: nombre del cliente */
                    __( 'Cliente: %s', 'ltms' ),
                    $order['customer'] ?: __( 'Invitado', 'ltms' )
                ),
                'time'        => $timestamp > 0 ? human_time_diff( $timestamp, current_time( 'timestamp' ) ) . ' ' . __( 'atrás', 'ltms' ) : '',
                'amount'      => '+' . wp_strip_all_tags( $order['vendor_formatted'] ?? $order['formatted'] ),
                'amountType'  => 'positive',
                'timestamp'   => $timestamp,
            ];
        }

        // 2. Transacciones de billetera recientes.
        if ( class_exists( 'LTMS_Business_Wallet' ) ) {
            $wallet_txs = $this->get_wallet_transactions( $user_id );
            $count = 0;
            foreach ( $wallet_txs as $tx ) {
                if ( $count >= $limit ) break;
                $is_positive = in_array( $tx['type'] ?? '', [ 'credit', 'release', 'reversal' ], true );
                $activities[] = [
                    'type'        => $tx['type'] === 'payout' ? 'payout' : 'payment',
                    'title'       => $tx['description'] ?? __( 'Transacción de billetera', 'ltms' ),
                    'description' => '',
                    'time'        => isset( $tx['created_at'] ) ? human_time_diff( strtotime( $tx['created_at'] ), current_time( 'timestamp' ) ) . ' ' . __( 'atrás', 'ltms' ) : '',
                    'amount'      => ( $is_positive ? '+' : '-' ) . LTMS_Utils::format_money( (float) ( $tx['amount'] ?? 0 ) ),
                    'amountType'  => $is_positive ? 'positive' : 'negative',
                    'timestamp'   => isset( $tx['created_at'] ) ? strtotime( $tx['created_at'] ) : 0,
                ];
                $count++;
            }
        }

        // 3. Notificaciones recientes.
        global $wpdb;
        $notif_table = $wpdb->prefix . 'lt_notifications';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
        $notifs = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM `{$notif_table}` WHERE user_id = %d ORDER BY created_at DESC LIMIT %d",
            $user_id, $limit
        ), ARRAY_A );

        foreach ( $notifs as $notif ) {
            $activities[] = [
                'type'        => 'kyc',
                'title'       => $notif['title'] ?? __( 'Notificación', 'ltms' ),
                'description' => $notif['message'] ?? '',
                'time'        => human_time_diff( strtotime( $notif['created_at'] ), current_time( 'timestamp' ) ) . ' ' . __( 'atrás', 'ltms' ),
                'amount'      => '',
                'amountType'  => '',
                'timestamp'   => strtotime( $notif['created_at'] ),
            ];
        }

        // Ordenar por timestamp descendente y limitar.
        usort( $activities, static fn( $a, $b ) => ( $b['timestamp'] ?? 0 ) <=> ( $a['timestamp'] ?? 0 ) );
        $activities = array_slice( $activities, 0, $limit );

        wp_send_json_success( [ 'activities' => $activities ] );
    }

    /**
     * v2.9.31 — AJAX: Notificar cuando un producto está agotado (backorder).
     * El usuario se suscribe para ser notificado cuando el producto vuelva a tener stock.
     */
    public function ajax_backorder_notify(): void {
        check_ajax_referer( 'ltms_ux_nonce', 'nonce' );

        // FASE2 P0 FIX: missing global $wpdb — every call crashed with
        // "Call to a member function prefix() on null".
        global $wpdb;

        // v2.9.61 DEEP-AUDIT-002 P1 FIX: Rate limit para prevenir abuso de wp_options.
        $ip = LTMS_Core_Security::get_client_ip_safe(); // CICLO31-P2-CG-28-P2-6 FIX: Leccion 25.1
        $throttle_key = 'ltms_backorder_' . md5( $ip );
        $attempts = (int) get_transient( $throttle_key );
        if ( $attempts >= 10 ) {
            wp_send_json_error( [ 'message' => __( 'Demasiadas solicitudes. Espera una hora.', 'ltms' ) ], 429 );
        }
        set_transient( $throttle_key, $attempts + 1, HOUR_IN_SECONDS );

        $product_id = absint( $_POST['product_id'] ?? 0 );
        $email      = sanitize_email( $_POST['email'] ?? '' );

        if ( ! $product_id || ! is_email( $email ) ) {
            wp_send_json_error( [ 'message' => __( 'Datos inválidos.', 'ltms' ) ], 400 );
        }

        // v2.9.69 DEEP-AUDIT-002 P2-24: Usar custom table en vez de wp_options.
        // UNIQUE KEY (product_id, email) previene duplicados a nivel de DB.
        $table = $wpdb->prefix . 'lt_backorder_subscriptions';
        $user_id = get_current_user_id();

        // Verificar si la tabla existe (puede no estar migrada aún).
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) === $table ) {
            // Usar custom table.
            $exists = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM `{$table}` WHERE product_id = %d AND email = %s LIMIT 1",
                $product_id,
                $email
            ) );
            if ( $exists ) {
                wp_send_json_success( [ 'message' => __( 'Ya estás suscrito a este producto.', 'ltms' ) ] );
            }

            $wpdb->insert(
                $table,
                [
                    'product_id' => $product_id,
                    'email'      => $email,
                    'user_id'    => $user_id,
                    'ip_address' => $ip,
                    'created_at' => current_time( 'mysql', true ),
                    'status'     => 'pending',
                ],
                [ '%d', '%s', '%d', '%s', '%s', '%s' ]
            );
        } else {
            // Fallback: wp_options (backward compatibility).
            $subscriptions = get_option( 'ltms_backorder_subscriptions', [] );
            if ( ! is_array( $subscriptions ) ) $subscriptions = [];
            foreach ( $subscriptions as $sub ) {
                if ( $sub['product_id'] === $product_id && $sub['email'] === $email ) {
                    wp_send_json_success( [ 'message' => __( 'Ya estás suscrito a este producto.', 'ltms' ) ] );
                }
            }
            if ( count( $subscriptions ) > 1000 ) {
                $subscriptions = array_slice( $subscriptions, -1000 );
            }
            $subscriptions[] = [
                'product_id' => $product_id,
                'email'      => $email,
                'created_at' => current_time( 'mysql', true ),
            ];
            update_option( 'ltms_backorder_subscriptions', $subscriptions );
        }

        wp_send_json_success( [ 'message' => __( 'Te notificaremos cuando el producto vuelva a estar disponible.', 'ltms' ) ] );
    }

    /**
     * v2.9.31 — AJAX: Obtener facturas del vendor (shipping ledger invoices).
     */
    public function ajax_get_invoices(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $user_id = get_current_user_id();
        if ( ! LTMS_Utils::is_ltms_vendor( $user_id ) ) {
            wp_send_json_error( [ 'message' => __( 'Acceso denegado.', 'ltms' ) ], 403 );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_carrier_invoices';
        $invoices = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM `{$table}` WHERE vendor_id = %d ORDER BY created_at DESC LIMIT 50",
            $user_id
        ), ARRAY_A );

        wp_send_json_success( [ 'invoices' => $invoices ?: [] ] );
    }

    /**
     * v2.9.31 — AJAX: Marcar una reseña como útil (helpful).
     */
    public function ajax_review_helpful(): void {
        check_ajax_referer( 'ltms_ux_nonce', 'nonce' );
        global $wpdb;

        $review_id = absint( $_POST['review_id'] ?? 0 );
        if ( ! $review_id ) {
            wp_send_json_error( [ 'message' => __( 'Reseña inválida.', 'ltms' ) ], 400 );
        }

        // v2.9.120 REVIEWS-AUDIT P1-4 FIX: use LTMS_Core_Security::get_client_ip_safe() for IP.
        // Before, LTMS_Utils::get_ip() was used which may trust X-Forwarded-For headers
        // that can be spoofed by the client. Now uses the safe method that validates
        // against trusted proxy headers only.
        if ( class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'get_client_ip_safe' ) ) {
            $ip = LTMS_Core_Security::get_client_ip_safe();
        } else {
            $ip = LTMS_Utils::get_ip();
        }
        $user_id = get_current_user_id();

        // v2.9.69 DEEP-AUDIT-002 P2-25: Usar custom table para dedup atómica.
        $votes_table = $wpdb->prefix . 'lt_review_votes';

        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $votes_table ) ) === $votes_table ) {
            // Usar custom table con UNIQUE KEY (comment_id, ip_address).
            // INSERT ignorará si ya existe (dedup atómica a nivel de DB).
            $inserted = $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO `{$votes_table}` (comment_id, user_id, ip_address, vote_type, created_at)
                 VALUES (%d, %d, %s, 'helpful', %s)",
                $review_id,
                $user_id,
                $ip,
                current_time( 'mysql', true )
            ) );

            if ( ! $inserted ) {
                // Ya votó — no incrementar.
                $helpful_count = (int) get_comment_meta( $review_id, 'ltms_helpful_count', true );
                wp_send_json_success( [ 'count' => $helpful_count, 'already_voted' => true ] );
            }

            // Incrementar contador en comment_meta.
            $helpful_count = (int) get_comment_meta( $review_id, 'ltms_helpful_count', true );
            $helpful_count++;
            update_comment_meta( $review_id, 'ltms_helpful_count', $helpful_count );
        } else {
            // Fallback: cookie + transient (backward compatibility).
            $voter_key = 'ltms_voted_' . md5( $ip . '_' . $review_id );
            if ( isset( $_COOKIE[ 'ltms_voted_' . $review_id ] ) || get_transient( $voter_key ) ) {
                $helpful_count = (int) get_comment_meta( $review_id, 'ltms_helpful_count', true );
                wp_send_json_success( [ 'count' => $helpful_count, 'already_voted' => true ] );
            }
            set_transient( $voter_key, 1, 30 * DAY_IN_SECONDS );
            $helpful_count = (int) get_comment_meta( $review_id, 'ltms_helpful_count', true );
            $helpful_count++;
            update_comment_meta( $review_id, 'ltms_helpful_count', $helpful_count );
            setcookie( 'ltms_voted_' . $review_id, '1', time() + 30 * DAY_IN_SECONDS, '/' );
        }

        wp_send_json_success( [ 'count' => $helpful_count ] );
    }

    /**
     * v2.9.31 — AJAX: Guardar suscripción a push notifications (web push).
     */
    public function ajax_save_push_subscription(): void {
        check_ajax_referer( 'ltms_ux_nonce', 'nonce' );

        // v2.9.62 DEEP-AUDIT-002 P2-22: Requerir login para push subscriptions.
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( [ 'message' => __( 'Login requerido.', 'ltms' ) ], 401 );
        }

        $endpoint = sanitize_text_field( $_POST['endpoint'] ?? '' );
        $keys_raw = $_POST['keys'] ?? [];

        if ( empty( $endpoint ) ) {
            wp_send_json_error( [ 'message' => __( 'Endpoint inválido.', 'ltms' ) ], 400 );
        }

        // v2.9.62 P2-22: Validar que el endpoint sea HTTPS (evita SSRF).
        if ( ! preg_match( '/^https:\/\/[a-z0-9.\-]+\/.+/i', $endpoint ) ) {
            wp_send_json_error( [ 'message' => __( 'Endpoint debe ser HTTPS.', 'ltms' ) ], 400 );
        }

        // Sanitizar keys (p256dh + auth).
        $keys = [];
        if ( is_array( $keys_raw ) ) {
            if ( isset( $keys_raw['p256dh'] ) ) {
                $keys['p256dh'] = sanitize_text_field( $keys_raw['p256dh'] );
            }
            if ( isset( $keys_raw['auth'] ) ) {
                $keys['auth'] = sanitize_text_field( $keys_raw['auth'] );
            }
        }

        // Guardar suscripción en user_meta.
        $user_id = get_current_user_id();
        if ( $user_id ) {
            update_user_meta( $user_id, 'ltms_push_endpoint', $endpoint );
            update_user_meta( $user_id, 'ltms_push_keys', $keys );
        }

        wp_send_json_success( [ 'message' => __( 'Suscripción guardada.', 'ltms' ) ] );
    }

    /**
     * v2.9.31 — AJAX: Enviar pregunta sobre un producto (Q&A).
     */
    public function ajax_submit_question(): void {
        check_ajax_referer( 'ltms_ux_nonce', 'nonce' );

        // v2.9.61 DEEP-AUDIT-002 P1 FIX: Rate limit para prevenir spam de preguntas.
        $ip = LTMS_Core_Security::get_client_ip_safe(); // CICLO31-P2-CG-28-P2-6 FIX: Leccion 25.1
        $throttle_key = 'ltms_question_' . md5( $ip );
        $attempts = (int) get_transient( $throttle_key );
        if ( $attempts >= 5 ) {
            wp_send_json_error( [ 'message' => __( 'Demasiadas preguntas. Espera una hora.', 'ltms' ) ], 429 );
        }
        set_transient( $throttle_key, $attempts + 1, HOUR_IN_SECONDS );

        $product_id = absint( $_POST['product_id'] ?? 0 );
        $question   = sanitize_textarea_field( $_POST['question'] ?? '' );
        $name       = sanitize_text_field( $_POST['name'] ?? '' );
        $email      = sanitize_email( $_POST['email'] ?? '' );

        if ( ! $product_id || empty( $question ) || ! is_email( $email ) ) {
            wp_send_json_error( [ 'message' => __( 'Datos inválidos.', 'ltms' ) ], 400 );
        }

        // v2.9.61 FIX: Validar longitud mínima de pregunta.
        if ( strlen( $question ) < 10 ) {
            wp_send_json_error( [ 'message' => __( 'La pregunta debe tener al menos 10 caracteres.', 'ltms' ) ], 400 );
        }

        // Guardar la pregunta como comentario pendiente.
        $comment_data = [
            'comment_post_ID'      => $product_id,
            'comment_author'       => $name ?: __( 'Anónimo', 'ltms' ),
            'comment_author_email' => $email,
            'comment_content'      => $question,
            'comment_type'         => 'ltms_question',
            'comment_approved'     => 0,
        ];
        $comment_id = wp_insert_comment( $comment_data );

        if ( ! $comment_id ) {
            wp_send_json_error( [ 'message' => __( 'Error al guardar la pregunta.', 'ltms' ) ], 500 );
        }

        wp_send_json_success( [ 'message' => __( 'Tu pregunta fue enviada. Te notificaremos cuando el vendedor responda.', 'ltms' ) ] );
    }

    /**
     * v2.9.31 — AJAX: Solicitar devolución de un producto.
     */
    public function ajax_submit_return(): void {
        check_ajax_referer( 'ltms_ux_nonce', 'nonce' );

        $order_id   = absint( $_POST['order_id'] ?? 0 );
        $product_id = absint( $_POST['product_id'] ?? 0 );
        $reason     = sanitize_textarea_field( $_POST['reason'] ?? '' );
        $type       = sanitize_text_field( $_POST['type'] ?? 'refund' );

        if ( ! $order_id || ! $product_id || empty( $reason ) ) {
            wp_send_json_error( [ 'message' => __( 'Datos inválidos.', 'ltms' ) ], 400 );
        }

        // Verificar que el pedido pertenece al usuario.
        $order = wc_get_order( $order_id );
        if ( ! $order || (int) $order->get_customer_id() !== get_current_user_id() ) {
            wp_send_json_error( [ 'message' => __( 'Pedido no encontrado.', 'ltms' ) ], 404 );
        }

        // Guardar la solicitud de devolución.
        global $wpdb;
        $table = $wpdb->prefix . 'lt_returns';
        $wpdb->insert( $table, [
            'order_id'   => $order_id,
            'product_id' => $product_id,
            'user_id'    => get_current_user_id(),
            'reason'     => $reason,
            'type'       => $type,
            'status'     => 'pending',
            'created_at' => current_time( 'mysql', true ),
        ], [ '%d', '%d', '%d', '%s', '%s', '%s', '%s' ] );

        wp_send_json_success( [ 'message' => __( 'Solicitud de devolución enviada. Te contactaremos pronto.', 'ltms' ) ] );
    }

    /**
     * v2.9.68 DEEP-AUDIT-002 P1-12: Remueve acentos de un string para comparación.
     */
    private function remove_accents( string $str ): string {
        if ( function_exists( 'remove_accents' ) ) {
            return remove_accents( $str );
        }
        // Fallback si la función de WP no está disponible (ej: en tests).
        $map = [
            'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n',
            'Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ñ'=>'N',
            'ü'=>'u','Ü'=>'U',
        ];
        return strtr( $str, $map );
    }
}
