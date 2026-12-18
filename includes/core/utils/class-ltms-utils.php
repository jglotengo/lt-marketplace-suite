<?php
/**
 * LTMS Core Utils - Utilidades Generales
 *
 * Funciones helper de uso transversal en todo el plugin:
 * formato de moneda, fechas, strings, IPs, etc.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/core/utils
 * @version    1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Utils
 */
final class LTMS_Utils {

    /**
     * Formatea un monto monetario según el país de operación.
     *
     * @param float  $amount       Monto a formatear.
     * @param string $currency     Código ISO 4217 (COP, MXN, USD).
     * @param bool   $show_symbol  Mostrar símbolo de moneda.
     * @return string Monto formateado.
     */
    public static function format_money( float $amount, string $currency = '', bool $show_symbol = true ): string {
        if ( empty( $currency ) ) {
            $currency = LTMS_Core_Config::get_currency();
        }

        $formats = [
            'COP' => [ 'symbol' => '$', 'decimals' => 0,  'thousands' => '.', 'decimal' => ',' ],
            'MXN' => [ 'symbol' => '$', 'decimals' => 2,  'thousands' => ',', 'decimal' => '.' ],
            'USD' => [ 'symbol' => '$', 'decimals' => 2,  'thousands' => ',', 'decimal' => '.' ],
        ];

        $fmt      = $formats[ $currency ] ?? $formats['USD'];
        $number   = number_format( $amount, $fmt['decimals'], $fmt['decimal'], $fmt['thousands'] );
        $prefix   = $show_symbol ? $fmt['symbol'] : '';

        return $prefix . $number . ' ' . $currency;
    }

    /**
     * Convierte un monto major-unit a la minor unit exigida por Stripe.
     *
     * MONEY-E2E-STRIPE-COP-001: COP también usa dos decimales en Stripe.
     *
     * @see https://docs.stripe.com/currencies
     */
    public static function amount_to_stripe_units( float $amount, string $currency ): int {
        if ( ! is_finite( $amount ) ) {
            throw new \InvalidArgumentException( '[stripe] convert_amount: monto no finito.' );
        }
        if ( self::stripe_currency_is_zero_decimal( $currency ) ) {
            return (int) round( $amount );
        }
        return (int) round( $amount * 100 );
    }

    /**
     * Convierte un monto recibido en minor units de Stripe a major units.
     */
    public static function amount_from_stripe_units( mixed $amount, string $currency ): float {
        if ( ! is_numeric( $amount ) || ! is_finite( (float) $amount ) ) {
            throw new \InvalidArgumentException( '[stripe] convert_amount: monto no finito.' );
        }
        if ( self::stripe_currency_is_zero_decimal( $currency ) ) {
            return (float) $amount;
        }
        return round( (float) $amount / 100, 2 );
    }

    /**
     * Finaliza una captura Stripe bajo lock MySQL y una lectura autoritativa.
     *
     * MONEY-E2E-STRIPE-CAPTURE-FLAG-001: valida PI/monto/moneda dentro del
     * lock, bloquea estados terminales y verifica el pago persistido.
     *
     * @return string completed|already_paid|mismatch|terminal|retry
     */
    public static function finalize_stripe_capture(
        \WC_Order $order,
        string $payment_intent_id,
        mixed $amount_received = null,
        mixed $currency = null
    ): string {
        $order_id = (int) $order->get_id();
        if ( $order_id <= 0 || $payment_intent_id === '' ) {
            return 'retry';
        }

        $lock_name = self::acquire_stripe_order_lock( $order_id, $payment_intent_id );
        if ( $lock_name === '' ) {
            return 'retry';
        }

        try {
            $fresh_order = self::get_stripe_order_authoritative( $order_id );
            if ( ! $fresh_order ) {
                return 'retry';
            }
            if ( $fresh_order->is_paid() ) {
                return self::reconcile_stripe_paid_effects( $order_id ) ? 'already_paid' : 'retry';
            }
            if (
                is_callable( [ $fresh_order, 'has_status' ] )
                && $fresh_order->has_status( [ 'refunded', 'cancelled' ] )
            ) {
                return 'terminal';
            }
            if ( ! self::stripe_payment_intent_matches_order( $fresh_order, $payment_intent_id, $amount_received, $currency ) ) {
                return 'mismatch';
            }

            $already_captured = $fresh_order->get_meta( '_ltms_stripe_payment_captured', true );
            if ( 'yes' === $already_captured ) {
                $captured_at = (int) $fresh_order->get_meta( '_ltms_stripe_payment_captured_at', true );
                $modified_at = 0;
                if ( $captured_at <= 0 && is_callable( [ $fresh_order, 'get_date_modified' ] ) ) {
                    $modified = $fresh_order->get_date_modified();
                    $modified_at = $modified && is_callable( [ $modified, 'getTimestamp' ] ) ? $modified->getTimestamp() : 0;
                }
                if ( ! self::stripe_capture_recovery_due( $captured_at, $modified_at ) ) {
                    return 'retry';
                }
            }

            // Claim inicial o re-adquisición stale antes de cualquier efecto.
            $fresh_order->update_meta_data( '_ltms_stripe_payment_captured', 'yes' );
            $fresh_order->update_meta_data( '_ltms_stripe_payment_captured_at', time() );
            $fresh_order->update_meta_data( '_ltms_stripe_captured_intent_id', $payment_intent_id );
            $fresh_order->save();

            if ( $fresh_order->payment_complete( $payment_intent_id ) === false ) {
                return 'retry';
            }

            $verified_order = self::get_stripe_order_authoritative( $order_id );
            if ( ! $verified_order || ! $verified_order->is_paid() ) {
                return 'retry';
            }
            return self::reconcile_stripe_paid_effects( $order_id ) ? 'completed' : 'retry';
        } catch ( \Throwable $e ) {
            self::log_stripe_transition_error( 'STRIPE_CAPTURE_FINALIZE_ERROR', $order_id, $payment_intent_id, $e );
            return 'retry';
        } finally {
            self::release_stripe_order_lock( $lock_name );
        }
    }

    /**
     * Marca failed solo si la orden sigue esperando pago dentro del mismo lock.
     * Una captura completada concurrentemente nunca se degrada por un evento viejo.
     *
     * @return string completed|already_paid|retry
     */
    public static function fail_stripe_payment( \WC_Order $order, string $payment_intent_id, string $note ): string {
        $order_id = (int) $order->get_id();
        if ( $order_id <= 0 || $payment_intent_id === '' ) {
            return 'retry';
        }

        $lock_name = self::acquire_stripe_order_lock( $order_id, $payment_intent_id );
        if ( $lock_name === '' ) {
            return 'retry';
        }

        try {
            $fresh_order = self::get_stripe_order_authoritative( $order_id );
            if ( ! $fresh_order ) {
                return 'retry';
            }
            $on_hold = is_callable( [ $fresh_order, 'has_status' ] ) && $fresh_order->has_status( 'on-hold' );
            if ( ! $fresh_order->needs_payment() && ! $on_hold ) {
                return 'already_paid';
            }
            return $fresh_order->update_status( 'failed', $note ) === false ? 'retry' : 'completed';
        } catch ( \Throwable $e ) {
            self::log_stripe_transition_error( 'STRIPE_FAILURE_TRANSITION_ERROR', $order_id, $payment_intent_id, $e );
            return 'retry';
        } finally {
            self::release_stripe_order_lock( $lock_name );
        }
    }

    /**
     * Pagado en WC no equivale a listeners terminados. Reconcilia el pipeline
     * y exige su marcador durable antes de confirmar el webhook/proceso.
     */
    private static function reconcile_stripe_paid_effects( int $order_id ): bool {
        if ( ! class_exists( 'LTMS_Order_Paid_Listener' ) ) {
            return false;
        }
        LTMS_Order_Paid_Listener::on_order_paid( $order_id, 'woocommerce_payment_complete' );
        return LTMS_Order_Paid_Listener::is_order_processing_complete( $order_id );
    }

    /** Adquiere el lock compartido por cobro y fallo de una orden. */
    private static function acquire_stripe_order_lock( int $order_id, string $payment_intent_id ): string {
        global $wpdb;
        $lock_name = 'ltms_stripe_capture_' . $order_id;
        $locked    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
        if ( (int) $locked === 1 ) {
            return $lock_name;
        }
        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::critical(
                'STRIPE_PAYMENT_LOCK_FAILED',
                sprintf( 'No se pudo bloquear la transición Stripe del pedido #%d.', $order_id ),
                [ 'order_id' => $order_id, 'payment_intent' => $payment_intent_id ]
            );
        }
        return '';
    }

    /** Libera el lock en finally; la conexión también lo libera al morir. */
    private static function release_stripe_order_lock( string $lock_name ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
    }

    /**
     * Invalida las cachés CPT/meta/HPOS antes de releer dentro del lock.
     * Un objeto precargado por otro worker no es evidencia del estado vigente.
     */
    private static function get_stripe_order_authoritative( int $order_id ): ?\WC_Order {
        if ( function_exists( 'clean_post_cache' ) ) {
            clean_post_cache( $order_id );
        }
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( $order_id, 'order_meta' );
            wp_cache_delete( $order_id, 'orders' );
        }
        if (
            function_exists( 'wc_get_container' )
            && class_exists( \Automattic\WooCommerce\Caches\OrderCache::class )
        ) {
            try {
                wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
            } catch ( \Throwable $e ) {
                // Algunos integradores sustituyen el container; CPT/meta ya se
                // invalidaron y wc_get_order vuelve a construir la entidad.
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::warning(
                        'STRIPE_ORDER_CACHE_INVALIDATION_FALLBACK',
                        sprintf( 'OrderCache no disponible para pedido #%d; se usa invalidación CPT/meta.', $order_id ),
                        [ 'order_id' => $order_id ]
                    );
                }
            }
        }

        $order = wc_get_order( $order_id );
        return $order instanceof \WC_Order ? $order : null;
    }

    /** Compara identidad, cobro real y moneda contra la orden dentro del lock. */
    private static function stripe_payment_intent_matches_order(
        \WC_Order $order,
        string $payment_intent_id,
        mixed $amount_received,
        mixed $currency
    ): bool {
        $stored_intent = (string) $order->get_meta( '_ltms_stripe_payment_intent_id', true );
        if ( $stored_intent !== '' && ! hash_equals( $stored_intent, $payment_intent_id ) ) {
            return false;
        }
        $order_total = (float) $order->get_total();
        if (
            ! is_numeric( $amount_received )
            || ! is_finite( (float) $amount_received )
            || ! is_finite( $order_total )
            || ! is_string( $currency )
            || trim( $currency ) === ''
        ) {
            return false;
        }

        try {
            $display_amount = self::amount_from_stripe_units( $amount_received, $currency );
        } catch ( \Throwable $e ) {
            return false;
        }

        return strtoupper( trim( $currency ) ) === strtoupper( (string) $order->get_currency() )
            && abs( $display_amount - $order_total ) < 0.01;
    }

    /** Una captura impaga solo es recuperable tras la ventana de carrera. */
    private static function stripe_capture_recovery_due( int $captured_at, int $order_modified_at = 0 ): bool {
        $reference_time = $captured_at > 0 ? $captured_at : $order_modified_at;
        return $reference_time > 0 && time() - $reference_time >= 300;
    }

    private static function log_stripe_transition_error( string $event, int $order_id, string $payment_intent_id, \Throwable $error ): void {
        if ( ! class_exists( 'LTMS_Core_Logger' ) ) {
            return;
        }
        LTMS_Core_Logger::critical(
            $event,
            sprintf( 'Fallo en transición Stripe del pedido #%d: %s', $order_id, $error->getMessage() ),
            [ 'order_id' => $order_id, 'payment_intent' => $payment_intent_id, 'exception' => get_class( $error ) ]
        );
    }

    /**
     * Monedas cuyo cobro Stripe usa la unidad principal, sin multiplicar por 100.
     * ISK/UGX se excluyen deliberadamente: Stripe exige representarlas con dos
     * decimales por compatibilidad histórica.
     */
    private static function stripe_currency_is_zero_decimal( string $currency ): bool {
        return in_array(
            strtoupper( trim( $currency ) ),
            [ 'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' ],
            true
        );
    }

    /**
     * Obtiene la IP real del cliente.
     *
     * @return string
     */
    public static function get_ip(): string {
        $headers = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        ];

        foreach ( $headers as $header ) {
            if ( ! empty( $_SERVER[ $header ] ) ) {
                $ip = trim( sanitize_text_field( $_SERVER[ $header ] ) );
                if ( str_contains( $ip, ',' ) ) {
                    $ip = trim( explode( ',', $ip )[0] );
                }
                if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
                    return $ip;
                }
            }
        }

        return '0.0.0.0';
    }

    /**
     * Convierte un número de teléfono al formato internacional E.164.
     *
     * @param string $phone        Teléfono (puede tener o no el prefijo internacional).
     * @param string $country_code Código de país ('CO' o 'MX').
     * @return string Teléfono en formato E.164 (+573001234567).
     */
    /**
     * Sanitiza un número de teléfono eliminando todo excepto dígitos y el + inicial.
     * Útil para pasarelas de pago que requieren formato numérico limpio.
     *
     * @param string $phone Número de teléfono crudo.
     * @return string Teléfono con solo dígitos (máx 15 según E.164).
     */
    public static function sanitize_phone( string $phone ): string {
        // Conservar el + inicial si existe, luego solo dígitos
        $has_plus = str_starts_with( ltrim( $phone ), '+' );
        $clean    = preg_replace( '/[^0-9]/', '', $phone );
        $clean    = substr( $clean, 0, 15 ); // E.164 max
        return $has_plus ? '+' . $clean : $clean;
    }

    public static function format_phone_e164( string $phone, string $country_code = '' ): string {
        if ( empty( $country_code ) ) {
            $country_code = LTMS_Core_Config::get_country();
        }

        $clean  = preg_replace( '/[^0-9]/', '', $phone );
        $prefix = match ( strtoupper( $country_code ) ) {
            'MX'    => '52',
            default => '57', // Colombia
        };

        // Si ya tiene el prefijo internacional, retornar tal cual
        if ( str_starts_with( $clean, $prefix ) && strlen( $clean ) > 10 ) {
            return '+' . $clean;
        }

        return '+' . $prefix . $clean;
    }

    /**
     * Devuelve el código de marcado internacional (sin el '+') según el país de
     * operación. Usado para el addon de prefijo del teléfono en checkout y para
     * normalizar el billing_phone (CO=57, MX=52).
     *
     * @param string $country_code Código de país ('CO' o 'MX'); vacío = auto.
     * @return string Código de marcado (ej: '57', '52').
     */
    public static function phone_dial_code( string $country_code = '' ): string {
        if ( '' === $country_code ) {
            $country_code = class_exists( 'LTMS_Core_Config' ) ? LTMS_Core_Config::get_country() : 'CO';
        }
        return strtoupper( $country_code ) === 'MX' ? '52' : '57';
    }

    /**
     * Genera un número de referencia único para pedidos/transacciones.
     *
     * @param string $prefix Prefijo (ej: 'PAY', 'COMM', 'REF').
     * @return string Referencia única (ej: PAY-20250225-A1B2C3).
     */
    public static function generate_reference( string $prefix = 'LTMS' ): string {
        $date   = gmdate( 'ymd' ); // 250225
        $random = strtoupper( substr( bin2hex( random_bytes( 3 ) ), 0, 6 ) );
        return strtoupper( $prefix ) . '-' . $date . '-' . $random;
    }

    /**
     * Trunca un texto a un máximo de caracteres, añadiendo ellipsis.
     *
     * @param string $text      Texto original.
     * @param int    $max_length Longitud máxima.
     * @param string $suffix     Sufijo (por defecto '...').
     * @return string
     */
    public static function truncate( string $text, int $max_length = 100, string $suffix = '...' ): string {
        if ( mb_strlen( $text ) <= $max_length ) {
            return $text;
        }
        return mb_substr( $text, 0, $max_length - mb_strlen( $suffix ) ) . $suffix;
    }

    /**
     * Sanitiza un nombre de archivo para almacenamiento seguro.
     *
     * @param string $filename Nombre de archivo original.
     * @return string Nombre sanitizado.
     */
    public static function sanitize_filename( string $filename ): string {
        // Eliminar caracteres peligrosos
        $clean = preg_replace( '/[^a-zA-Z0-9\-_\.]/', '_', $filename );
        // Evitar path traversal
        $clean = str_replace( [ '..', '/', '\\' ], '_', $clean );
        // Limitar longitud
        return substr( $clean, 0, 255 );
    }

    /**
     * Verifica si una cadena es un JSON válido.
     *
     * @param string $string Cadena a verificar.
     * @return bool
     */
    public static function is_json( string $string ): bool {
        json_decode( $string );
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Convierte un monto de centavos a unidades decimales (para Openpay).
     *
     * @param int $cents Monto en centavos.
     * @return float Monto en unidades.
     */
    public static function cents_to_decimal( int $cents ): float {
        return round( $cents / 100, 2 );
    }

    /**
     * Convierte un monto decimal a centavos (para algunas APIs).
     *
     * @param float $amount Monto en unidades.
     * @return int Monto en centavos (entero).
     */
    public static function decimal_to_cents( float $amount ): int {
        return (int) round( $amount * 100 );
    }

    /**
     * Verifica si el usuario actual es un vendedor de LTMS.
     *
     * @param int|null $user_id ID del usuario (null = usuario actual).
     * @return bool
     */
    public static function is_ltms_vendor( ?int $user_id = null ): bool { // v2 — meta antes del gate
        if ( $user_id === null ) {
            $user_id = get_current_user_id();
        }
        if ( ! $user_id ) {
            return false;
        }
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return false;
        }
        $roles = (array) $user->roles;

        // Verificar rol vendor primero — path más rápido, sin DB.
        if ( in_array( 'ltms_vendor', $roles, true ) || in_array( 'ltms_vendor_premium', $roles, true ) ) {
            return true;
        }

        // Roles de sistema que nunca son vendor — gate temprano, antes de cualquier llamada a DB.
        // Esto garantiza que get_user_meta nunca se llama para admin/editor/etc.
        // (necesario también para que los unit tests no requieran mock de get_user_meta para non-vendors).
        $non_vendor_roles = [ 'administrator', 'editor', 'author', 'contributor', 'subscriber', 'shop_manager', 'customer' ];
        foreach ( $roles as $role ) {
            if ( in_array( $role, $non_vendor_roles, true ) ) {
                return false;
            }
        }

        // Meta flag para vendedores en migración o registro progresivo (rol subscriber/customer ya fue descartado arriba).
        if ( get_user_meta( $user_id, 'ltms_is_vendor', true ) ) {
            return true;
        }

        return false;
    }

    /**
     * Obtiene la fecha/hora actual en UTC formateada para MySQL.
     *
     * @return string Fecha en formato 'Y-m-d H:i:s'.
     */
    public static function now_utc(): string {
        return gmdate( 'Y-m-d H:i:s' );
    }

    /**
     * Calcula la diferencia en días entre dos fechas.
     *
     * @param string $date1 Fecha inicio (Y-m-d).
     * @param string $date2 Fecha fin (Y-m-d). Default = hoy.
     * @return int Diferencia en días.
     */
    public static function days_between( string $date1, string $date2 = '' ): int {
        if ( empty( $date2 ) ) {
            $date2 = gmdate( 'Y-m-d' );
        }
        $d1   = new \DateTime( $date1 );
        $d2   = new \DateTime( $date2 );
        $diff = $d1->diff( $d2 );
        return (int) $diff->days;
    }

    /**
     * Lista las categorías product_cat NORMALIZADAS (para dropdowns del panel
     * y filtros del storefront).
     *
     * CAT-NORM-002 (2026-09-29): reemplaza a get_deduped_product_categories()
     * (GROUP BY t.name que colapsaba case-variantes pero NO singular/plural
     * — "JUEGO DE MESA" y "JUEGOS DE MESA" se listaban por separado — y
     * devolvía MIN(term_id), que puede ser un término MUERTO count=0 creado
     * por syncs viejas). Normalización en dos capas:
     *
     *  1. Fingerprint (category_fingerprint): lowercase + sin acentos +
     *     singular/plural colapsado (trailing 's' de palabras >3 chars) +
     *     espacios colapsados. "JUEGO DE MESA" y "juegos de mesa" →
     *     "juego de mesa" (mismo grupo).
     *  2. Canónico del grupo: el término con MÁS productos asignados; empate
     *     → el que ya está en MAYÚSCULAS; luego el id más bajo. El name
     *     devuelto SIEMPRE va en MAYÚSCULAS (consistencia en toda superficie).
     *
     * @param bool $hide_empty true → solo conceptos con productos asignados
     *                         (filtros del storefront); false → todos
     *                         (dropdowns del panel de productos).
     * @return array<int, object{term_id: int, slug: string, name: string, count: int}>
     */
    public static function get_normalized_product_categories( bool $hide_empty = true ): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT t.term_id, t.name, t.slug, tt.count
              FROM {$wpdb->terms} t
              INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
              WHERE tt.taxonomy = 'product_cat'"
        );

        if ( ! is_array( $rows ) ) {
            return [];
        }

        // Agrupar por fingerprint (case/acento/singular-plural insensitive).
        $groups = [];
        foreach ( $rows as $row ) {
            $fp = self::category_fingerprint( (string) $row->name );
            if ( ! isset( $groups[ $fp ] ) ) {
                $groups[ $fp ] = [];
            }
            $groups[ $fp ][] = $row;
        }

        $normalized = [];
        foreach ( $groups as $terms ) {
            // Canonical: más productos; empate → MAYÚSCULAS; luego id más bajo.
            usort( $terms, static function ( $a, $b ) {
                if ( (int) $b->count !== (int) $a->count ) {
                    return ( (int) $b->count < (int) $a->count ) ? -1 : 1;
                }
                $a_upper = ( mb_strtoupper( (string) $a->name, 'UTF-8' ) === (string) $a->name ) ? 1 : 0;
                $b_upper = ( mb_strtoupper( (string) $b->name, 'UTF-8' ) === (string) $b->name ) ? 1 : 0;
                if ( $a_upper !== $b_upper ) {
                    return ( $a_upper > $b_upper ) ? -1 : 1;
                }
                return ( (int) $a->term_id < (int) $b->term_id ) ? -1 : 1;
            } );
            $canon = $terms[0];

            $total = 0;
            foreach ( $terms as $t ) {
                $total += (int) $t->count;
            }
            if ( $hide_empty && 0 === $total ) {
                continue;
            }

            $normalized[] = (object) [
                'term_id' => (int) $canon->term_id,
                'slug'    => (string) $canon->slug,
                'name'    => mb_strtoupper( (string) $canon->name, 'UTF-8' ),
                'count'   => $total,
            ];
        }

        // Filtros: ordenar por productos (los más usados primero).
        usort( $normalized, static function ( $a, $b ) {
            return ( (int) $b->count < (int) $a->count ) ? -1 : 1;
        } );

        return $normalized;
    }

    /**
     * ¿Es una categoría apta para la navegación pública del marketplace?
     *
     * PUBLIC-UX-POLISH-2026-12-09: centraliza la exclusión de artefactos de
     * sincronización. El slug canónico puede llevar sufijo numérico de WP y el
     * nombre era la única señal disponible en instalaciones legacy; por eso se
     * validan ambos. No se filtra el catálogo admin ni se borran términos.
     *
     * @param object $category Término con propiedades slug y/o name.
     * @return bool false para categorías técnicas; true para las navegables.
     */
    public static function is_public_product_category( object $category ): bool {
        $slug = mb_strtolower( trim( (string) ( $category->slug ?? '' ) ), 'UTF-8' );
        $name = trim( (string) ( $category->name ?? '' ) );

        if ( '' === $slug && '' === $name ) {
            return false;
        }

        if ( '' !== $slug && 1 === preg_match( '/^(?:no-aplica|uncategorized|sin-categoria)(?:-\d+)?$/', $slug ) ) {
            return false;
        }

        return ! in_array(
            self::category_fingerprint( $name ),
            [ 'no aplica', 'uncategorized', 'sin categoria' ],
            true
        );
    }

    /**
     * Fingerprint de un nombre de categoría para dedup: lowercase + sin
     * acentos (á/é/í/ó/ú/ü/ñ) + singular/plural colapsado (trailing 's' de
     * palabras de más de 3 chars — "JUEGOS"→"juego", "MESAS"→"mesa"; "DE" y
     * "TRES" cortas quedan intactas) + espacios colapsados.
     *
     * CAT-NORM-002 (2026-09-29): el fingerprint SOLO se usa para agrupar
     * variantes del mismo concepto — el nombre de display es el del término
     * canónico, no el fingerprint.
     *
     * @param string $name Nombre crudo del término.
     * @return string Fingerprint normalizado.
     */
    public static function category_fingerprint( string $name ): string {
        $n = mb_strtolower( trim( $name ), 'UTF-8' );
        $n = strtr( $n, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ü' => 'u', 'ñ' => 'n',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u',
            'Ü' => 'u', 'Ñ' => 'n',
        ] );
        $words = preg_split( '/\s+/u', $n, -1, PREG_SPLIT_NO_EMPTY );
        if ( ! is_array( $words ) ) {
            return $n;
        }
        $out = [];
        foreach ( $words as $w ) {
            if ( '' === $w ) {
                continue;
            }
            if ( mb_strlen( $w, 'UTF-8' ) > 3 && 's' === mb_substr( $w, -1, null, 'UTF-8' ) ) {
                $w = mb_substr( $w, 0, -1, 'UTF-8' );
            }
            $out[] = $w;
        }
        return implode( ' ', $out );
    }

    /**
     * Convierte un array a un formato de tabla HTML básico (para emails).
     *
     * @param array  $data    Array asociativo key => value.
     * @param string $caption Título de la tabla (opcional).
     * @return string HTML de la tabla.
     */
    public static function array_to_html_table( array $data, string $caption = '' ): string {
        if ( empty( $data ) ) {
            return '';
        }

        $html = '<table style="border-collapse:collapse;width:100%;">';
        if ( $caption ) {
            $html .= '<caption>' . esc_html( $caption ) . '</caption>';
        }
        foreach ( $data as $label => $value ) {
            $html .= '<tr>';
            $html .= '<th style="text-align:left;padding:6px 12px;border:1px solid #ddd;">' . esc_html( $label ) . '</th>';
            $html .= '<td style="padding:6px 12px;border:1px solid #ddd;">' . esc_html( (string) $value ) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</table>';

        return $html;
    }
}
