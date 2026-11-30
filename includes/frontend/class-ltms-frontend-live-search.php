<?php
class LTMS_Frontend_Live_Search {

    /**
     * Registra los hooks.
     *
     * @return void
     */
    public static function init(): void {
        $instance = new self();
        add_action( 'wp_ajax_ltms_live_search',        [ $instance, 'handle_search' ] );
        add_action( 'wp_ajax_nopriv_ltms_live_search', [ $instance, 'handle_search' ] );
    }

    /**
     * AJAX: ejecuta la búsqueda y devuelve resultados JSON.
     *
     * @return void
     */
    public function handle_search(): void {
        // v2.9.126 BATCH-AUDIT P1-2 FIX: rate limit public live search.
        // Before, bots could spam this endpoint → high DB load from wc_get_products.
        // Now capped at 30 per IP per minute.
        $ip = method_exists( 'LTMS_Core_Security', 'get_client_ip_safe' ) ? LTMS_Core_Security::get_client_ip_safe() : '0.0.0.0';
        $rl_key = 'ltms_search_rl_' . md5( $ip );
        $rl_count = (int) get_transient( $rl_key );
        if ( $rl_count > 30 ) {
            wp_send_json_error( 'Rate limit exceeded', 429 );
        }
        set_transient( $rl_key, $rl_count + 1, MINUTE_IN_SECONDS );

        // La búsqueda en vivo es pública (productos/vendedores) y también interna (pedidos del vendedor).
        // Para usuarios no autenticados usamos un nonce público; para autenticados el nonce del dashboard.
        if ( is_user_logged_in() ) {
            // E2E-BUYER-SEARCH-NONCE FIX (2026-11-20, P1): el JS del header envía el
            // nonce público ltms_plaza_viva, no ltms_dashboard_nonce — cada
            // sugerencia daba 403 para cualquier usuario logueado (compradores
            // incluidos). check_ajax_referer con $die=false: quien no traiga el
            // nonce de dashboard (vendedores buscando pedidos) cae al alcance
            // público (productos/vendedores) en vez de morir con 403.
            $dashboard_nonce_ok = (bool) check_ajax_referer( 'ltms_dashboard_nonce', 'nonce', false );
            if ( ! $dashboard_nonce_ok ) {
                $type_check = sanitize_key( $_POST['type'] ?? 'products' );
                if ( ! in_array( $type_check, [ 'products', 'vendors' ], true ) ) {
                    wp_send_json_error( 'Nonce inválido', 403 );
                }
            }
        } else {
            // Verificar nonce público para búsquedas anónimas (productos y vendedores).
            // Si no se provee nonce válido, limitamos a búsquedas de solo lectura (no pedidos).
            $nonce_ok = isset( $_POST['nonce'] ) && wp_verify_nonce(
                sanitize_text_field( wp_unslash( $_POST['nonce'] ) ),
                'ltms_public_search'
            );
            if ( ! $nonce_ok ) {
                // Sin nonce válido: solo permitimos búsqueda pública básica (no pedidos)
                $type_check = sanitize_key( $_POST['type'] ?? 'products' );
                if ( ! in_array( $type_check, [ 'products', 'vendors' ], true ) ) {
                    wp_send_json_error( 'Nonce inválido', 403 );
                }
            }
        }

        $query  = sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) );
        $type   = sanitize_key( $_POST['type'] ?? 'products' );
        $limit  = min( 20, absint( $_POST['limit'] ?? 10 ) );

        if ( mb_strlen( $query ) < 2 ) {
            wp_send_json_success( [ 'results' => [] ] );
        }

        $results = [];

        switch ( $type ) {
            case 'products':
                $results = $this->search_products( $query, $limit );
                break;
            case 'vendors':
                $results = $this->search_vendors( $query, $limit );
                break;
            case 'orders':
                if ( is_user_logged_in() ) {
                    $results = $this->search_orders( $query, $limit, get_current_user_id() );
                }
                break;
        }

        wp_send_json_success( [ 'results' => $results ] );
    }

    private function search_products( string $q, int $limit ): array {
        $products = wc_get_products( [
            'status' => 'publish',
            's'      => $q,
            'limit'  => $limit,
        ] );

        // SYNC-VIS-GATE (2026-09-28): excluir productos no visibles (sin stock/
        // imagen/precio → gate de vendibilidad los oculta) — el buscador en vivo
        // es una superficie pública y el query de arriba no filtra visibilidad.
        $products = array_values( array_filter( (array) $products, static function ( $p ) {
            return $p instanceof WC_Product && $p->is_visible();
        } ) );

        return array_map( fn( $p ) => [
            'id'    => $p->get_id(),
            'label' => $p->get_name(),
            'price' => wc_price( $p->get_price() ),
            'url'   => get_permalink( $p->get_id() ),
            'type'  => 'product',
        ], $products );
    }

    private function search_vendors( string $q, int $limit ): array {
        $users = get_users( [
            'role__in'   => [ 'ltms_vendor', 'ltms_vendor_premium' ],
            'search'     => '*' . esc_attr( $q ) . '*',
            'search_columns' => [ 'display_name', 'user_email' ],
            'number'     => 20,  // FASE8: limit search results
            'number'     => $limit,
        ] );

        return array_map( fn( $u ) => [
            'id'    => $u->ID,
            'label' => get_user_meta( $u->ID, 'ltms_store_name', true ) ?: $u->display_name,
            'url'   => '#',
            'type'  => 'vendor',
        ], $users );
    }

    private function search_orders( string $q, int $limit, int $vendor_id ): array {
        $orders = wc_get_orders( [
            'limit'      => $limit,
            'search'     => $q,
            // LOG-MQ FIX (2026-11-27): wc_get_orders en WC 11.3.1 IGNORA meta_query
            // (verificado en producción: un EXISTS de meta inexistente devolvía
            // todas las órdenes). El filtro por vendor se perdía silenciosamente
            // y un vendor veía pedidos de OTROS vendors en el live-search.
            // Args planos: sí filtran (sondeado).
            'meta_key'   => '_ltms_vendor_id',
            'meta_value' => (string) $vendor_id,
        ] );

        return array_map( fn( $o ) => [
            'id'     => $o->get_id(),
            'label'  => sprintf( '#%s — %s', $o->get_order_number(), $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
            'status' => $o->get_status(),
            'type'   => 'order',
        ], $orders );
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// VENDOR SETTINGS SAVER
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Class LTMS_Vendor_Settings_Saver
 *
 * Guarda la configuración del perfil del vendedor desde el dashboard frontend.
 * Acción AJAX: ltms_save_vendor_profile
 *
 * Nota: ltms_save_vendor_settings está registrada en LTMS_Dashboard_Logic.
 * Esta clase maneja ltms_save_vendor_profile para no generar conflicto.
 */
