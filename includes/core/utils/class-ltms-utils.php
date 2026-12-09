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
