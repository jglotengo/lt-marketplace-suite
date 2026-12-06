<?php
/**
 * Sync Engine: PosGold → WooCommerce.
 *
 * Sincroniza los productos del catálogo PosGold de un vendor hacia su
 * catálogo de WooCommerce en el marketplace. Para cada producto PosGold:
 *
 * 1. Verifica si ya existe en WooCommerce (por SKU = código PosGold).
 * 2. Si no existe: crea un producto WC nuevo (tipo 'simple').
 * 3. Si existe: actualiza los campos sincronizados.
 * 4. Descarga la imagen del producto si existe URL.
 * 5. Mapea categorías PosGold (categoria/grupo/subgrupo) a categorías WC.
 * 6. Actualiza el stock desde la bodega configurada.
 *
 * @package LTMS
 * @version 2.9.31
 * @since 2.9.31
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class LTMS_PosGold_Sync {

    /**
     * Meta key que marca un producto WC como sincronizado desde PosGold.
     */
    const SYNC_META_KEY = '_ltms_posgold_synced';

    /**
     * Meta key que guarda el código PosGold original del producto.
     */
    const CODE_META_KEY = '_ltms_posgold_code';

    /**
     * POSGOLD-RECALC (2026-09-25): guarda el costo PosGold ORIGINAL del producto
     * (precio de la API antes de reglas) para que el endpoint
     * ltms_recalculate_posgold_prices pueda re-preciar el catálogo sin
     * re-descargar de la API (mismo patrón PRICE-RECALC de VTEX/_ltms_vtex_cost).
     */
    const COST_META_KEY = '_ltms_posgold_cost';

    /**
     * TAIWAN-MIRROR TM-7 (2026-11-10): meta de democión de lo publicado.
     * Se marca el producto que PosGold ya no reporta (ausente) o reporta
     * inactivo (desactivado), con timestamp|motivo, para observabilidad.
     */
    const MISSING_META_KEY = '_ltms_posgold_missing';

    /**
     * TAIWAN-MIRROR TM-7 (2026-11-10): ratio máximo de productos YA PUBLICADOS
     * que pueden desaparecer de la respuesta de PosGold antes de abortar la
     * sync completa. Espejo de la conciliación dura de Taiwan ("aborta SIN
     * tocar lo publicado"): una respuesta que oculta la mitad (o más) del
     * catálogo publicado es casi siempre una anomalía (paginación trunca,
     * bodegaid equivocada, auth a otra empresa) — ocultar en masa sería
     * catastrófico. Solo cuenta AUSENCIA (la desactivación explícita con
     * Activo=false es una señal autoritativa de la API y se demueve siempre).
     */
    const DEMOTION_ABORT_RATIO = 0.5;

    /**
     * v2.9.72 P3-11: Cron hook para sync en background.
     */
    const CRON_HOOK = 'ltms_posgold_sync_cron';

    /**
     * v2.9.72 P3-11: Registra el cron hook.
     */
    public static function init(): void {
        add_action( self::CRON_HOOK, [ __CLASS__, 'run_scheduled_sync' ] );
    }

    /**
     * v2.9.72 P3-11: Programa una sync en background via WP-Cron.
     * El vendor puede cerrar la pestaña y la sync continuará.
     *
     * @param int $vendor_id ID del vendedor.
     * @return array{success: bool, message: string}
     */
    public static function schedule_sync( int $vendor_id ): array {
        // Verificar que el vendor tenga credenciales configuradas.
        $creds = self::get_vendor_credentials( $vendor_id );
        if ( ! $creds['configured'] ) {
            return [
                'success' => false,
                'message' => __( 'No has configurado tus credenciales de PosGold.', 'ltms' ),
            ];
        }

        // Verificar si ya hay una sync en curso para este vendor.
        $in_progress = get_user_meta( $vendor_id, '_ltms_posgold_sync_in_progress', true );
        if ( $in_progress && ( time() - (int) $in_progress ) < 600 ) {
            return [
                'success' => false,
                'message' => __( 'Ya tienes una sincronización en curso. Espera a que termine.', 'ltms' ),
            ];
        }

        if ( wp_next_scheduled( self::CRON_HOOK, [ $vendor_id ] ) ) {
            return [
                'success' => false,
                'message' => __( 'Ya tienes una sincronización programada. Espera a que termine.', 'ltms' ),
            ];
        }

        // Marcar como en progreso.
        update_user_meta( $vendor_id, '_ltms_posgold_sync_in_progress', time() );

        // Programar el cron event (single event, se ejecuta en próximo cron tick).
        wp_schedule_single_event( time() + 5, self::CRON_HOOK, [ $vendor_id ] );

        return [
            'success' => true,
            'message' => __( 'Sincronización programada. Recibirás una notificación cuando termine. Puedes cerrar esta página.', 'ltms' ),
        ];
    }

    /**
     * v2.9.72 P3-11: Ejecuta la sync programada por WP-Cron.
     * Este método se ejecuta en background, sin conexión al navegador del vendor.
     */
    public static function run_scheduled_sync( int $vendor_id ): void {
        // Aumentar tiempo límite.
        $max_exec = (int) ini_get( 'max_execution_time' );
        $desired = $max_exec > 0 ? max( 30, $max_exec - 5 ) : 600;
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( $desired );
        }

        // Ejecutar sync y liberar el flag incluso si la API/proceso falla.
        try {
            $result = self::sync_vendor_products( $vendor_id );
        } catch ( \Throwable $e ) {
            $result = [
                'success' => false,
                'message' => $e->getMessage(),
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors'  => [ $e->getMessage() ],
            ];
        } finally {
            delete_user_meta( $vendor_id, '_ltms_posgold_sync_in_progress' );
        }

        // Guardar resultado para que el vendor lo vea.
        update_user_meta( $vendor_id, '_ltms_posgold_sync_last_result', [
            'completed_at' => current_time( 'mysql', true ),
            'success'      => $result['success'] ?? false,
            'created'      => $result['created'] ?? 0,
            'updated'      => $result['updated'] ?? 0,
            'skipped'      => $result['skipped'] ?? 0,
            'errors'       => $result['errors'] ?? [],
            'message'      => $result['message'] ?? '',
            // TAIWAN-MIRROR TM-2: novedades de omisión con motivo (qué no se
            // publicó y por qué) — alimenta el polling del panel.
            'skipped_products' => $result['skipped_products'] ?? [],
            'skipped_reasons'  => $result['skipped_reasons'] ?? [],
            // TAIWAN-MIRROR TM-7: ocultados por ausencia/desactivación.
            'hidden_products'  => $result['hidden_products'] ?? [],
            'hidden_reasons'   => $result['hidden_reasons'] ?? [],
        ] );

        // Enviar notificación al vendor.
        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'POSGOLD_SYNC_COMPLETE',
                sprintf( 'Vendor #%d sync completed: %d created, %d updated', $vendor_id, $result['created'] ?? 0, $result['updated'] ?? 0 )
            );
        }

        // Notificación in-dashboard.
        global $wpdb;
        $notifications_table = $wpdb->prefix . 'lt_notifications';
        if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $notifications_table ) ) === $notifications_table ) {
            $wpdb->insert(
                $notifications_table,
                [
                    'user_id'    => $vendor_id,
                    'type'       => 'posgold_sync',
                    'title'      => __( 'Sincronización PosGold completada', 'ltms' ),
                    'message'    => sprintf(
                        __( 'Sincronización completada: %d productos creados, %d actualizados, %d omitidos.', 'ltms' ),
                        $result['created'] ?? 0,
                        $result['updated'] ?? 0,
                        $result['skipped'] ?? 0
                    ) . self::novedades_summary( $result ),
                    'is_read'    => 0,
                    'created_at' => LTMS_Utils::now_utc(),
                ],
                [ '%d', '%s', '%s', '%s', '%d', '%s' ]
            );
        }
    }

    /**
     * Devuelve el estado actual de la sync de un vendor (para polling AJAX).
     *
     * POSGOLD-SYNC-BG FIX: la sync manual pasó de ejecutarse en el request AJAX
     * (mataba el request por timeout → "Error de red" con catálogos grandes) a
     * programarse en background vía WP-Cron (schedule_sync → CRON_HOOK →
     * run_scheduled_sync). Este método alimenta el polling del frontend: si hay
     * una sync en curso, el último resultado conocido y cuándo terminó la última.
     *
     * @param int $vendor_id ID del vendedor.
     * @return array{in_progress: bool, in_progress_since: int, last_result: array|null, last_sync: int, last_sync_count: int}
     */
    public static function get_sync_status( int $vendor_id ): array {
        $in_progress_raw = (int) get_user_meta( $vendor_id, '_ltms_posgold_sync_in_progress', true );
        $stale_cutoff    = 30 * MINUTE_IN_SECONDS;

        $last_result = get_user_meta( $vendor_id, '_ltms_posgold_sync_last_result', true );
        if ( ! is_array( $last_result ) ) {
            $last_result = null;
        }

        return [
            'in_progress'       => $in_progress_raw > 0 && ( time() - $in_progress_raw ) < $stale_cutoff,
            'in_progress_since' => $in_progress_raw > 0 ? $in_progress_raw : 0,
            'last_result'       => $last_result,
            'last_sync'         => (int) get_user_meta( $vendor_id, 'ltms_posgold_last_sync', true ),
            'last_sync_count'   => (int) get_user_meta( $vendor_id, 'ltms_posgold_last_sync_count', true ),
        ];
    }

    /**
     * Sincroniza todos los productos de PosGold hacia WooCommerce para un vendor.
     *
     * @param int $vendor_id ID del vendedor.
     * @return array{success: bool, message: string, created: int, updated: int, skipped: int, errors: array}
     */
    public static function sync_vendor_products( int $vendor_id ): array {
        // 1. Obtener credenciales del vendor.
        $creds = self::get_vendor_credentials( $vendor_id );
        if ( ! $creds['configured'] ) {
            return [
                'success' => false,
                'message' => __( 'No has configurado tus credenciales de PosGold. Ve a Configuración → PosGold.', 'ltms' ),
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors'  => [],
            ];
        }

        // 2. Rate limit: máximo 1 sync cada 2 minutos por vendor.
        $last_sync = (int) get_user_meta( $vendor_id, 'ltms_posgold_last_sync', true );
        $min_interval = 2 * MINUTE_IN_SECONDS;
        if ( $last_sync && ( time() - $last_sync ) < $min_interval ) {
            $remaining = $min_interval - ( time() - $last_sync );
            return [
                'success' => false,
                'message' => sprintf(
                    /* translators: %d: segundos restantes */
                    __( 'Debes esperar %d segundos antes de sincronizar nuevamente.', 'ltms' ),
                    $remaining
                ),
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors'  => [],
            ];
        }

        // 3. Llamar a la API de PosGold.
        $result = LTMS_Api_PosGold::get_products(
            $creds['subdomain'],
            $creds['token'],
            [
                'empresaid' => $creds['empresaid'],
                'usuarioid' => $creds['usuarioid'],
                'bodegaid'  => $creds['bodegaid'],
            ]
        );

        if ( ! $result['success'] ) {
            return [
                'success' => false,
                'message' => sprintf(
                    /* translators: %s: mensaje de error */
                    __( 'Error al conectar con PosGold: %s', 'ltms' ),
                    $result['error']
                ),
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors'  => [ $result['error'] ],
            ];
        }

        $products = $result['data'];

        // TAIWAN-MIRROR TM-7 (2026-11-10): códigos de los productos que este
        // vendor YA tiene publicados desde PosGold (base de la conciliación de
        // lo publicado: ausentes/desactivados se ocultan; una ausencia masiva
        // aborta la sync — ver DEMOTION_ABORT_RATIO).
        $published = self::get_vendor_synced_product_codes( $vendor_id );

        if ( empty( $products ) ) {
            // TAIWAN-MIRROR TM-7: respuesta vacía con catálogo publicado →
            // espejo de Taiwan ("ningun producto seleccionado; NO se toca el
            // catalogo"): aborta en vez de dejar el catálogo publicado como
            // está con datos muertos, para que el vendor vea el problema.
            if ( ! empty( $published ) ) {
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::error(
                        'POSGOLD_SYNC_CONTRACT',
                        sprintf( 'Vendor #%d: PosGold devolvió 0 productos pero tiene %d publicados. Sync abortada sin tocar el catálogo.', $vendor_id, count( $published ) ),
                        [ 'vendor_id' => $vendor_id, 'published' => count( $published ) ]
                    );
                }
                return [
                    'success'          => false,
                    'message'          => sprintf(
                        /* translators: %d: número de productos publicados */
                        __( 'PosGold devolvió un catálogo vacío pero tienes %d productos publicados desde PosGold. Sincronización abortada sin tocar tu catálogo (verifica tu subdominio/bodega).', 'ltms' ),
                        count( $published )
                    ),
                    'created'          => 0,
                    'updated'          => 0,
                    'skipped'          => 0,
                    'skipped_products' => [],
                    'skipped_reasons'  => [],
                    'hidden_products'  => [],
                    'hidden_reasons'   => [],
                    'errors'           => [ 'Respuesta de PosGold vacía con catálogo publicado (contrato de formato).' ],
                ];
            }
            // Marcar sync aunque no haya productos (vendor nuevo sin catálogo).
            update_user_meta( $vendor_id, 'ltms_posgold_last_sync', time() );
            update_user_meta( $vendor_id, 'ltms_posgold_last_sync_count', 0 );

            return [
                'success' => true,
                'message' => __( 'No se encontraron productos en tu catálogo PosGold.', 'ltms' ),
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors'  => [],
            ];
        }

        // 4. Normalizar todos los productos.
        $normalized = [];
        foreach ( $products as $raw_product ) {
            // POSGOLD-IMG-BASE FIX (2026-09-29): pasar el subdominio para que
            // los filenames desnudos de Imagenes se conviertan en URLs
            // absolutas (https://{subdomain}/Files/Images/{filename}) y el
            // sync pueda descargar/adjuntar la imagen destacada.
            $normalized[] = LTMS_Api_PosGold::normalize_product( $raw_product, $creds['subdomain'] );
        }

        // TAIWAN-MIRROR TM-2 (2026-11-10): novedades de omisión con motivo.
        // Espejo del reporte novedades_*.xlsx de Juguetería Taiwan ("lo que no
        // publica y por qué"): cada producto omitido viaja con su motivo en el
        // resultado, en el meta _ltms_posgold_sync_last_result y en la
        // notificación in-dashboard. La lista se capa a 50 entradas (el
        // resumen por motivo en skipped_reasons siempre queda completo).
        $skipped          = 0;
        $skipped_products = [];
        $skipped_reasons  = [];

        // TAIWAN-MIRROR TM-7 (2026-11-10): set de códigos vistos en la respuesta
        // COMPLETA (antes de cualquier filtro) + los presentes pero inactivos.
        // La conciliación de lo publicado se juzga contra la respuesta cruda:
        // un producto fuera de la selección de categorías del vendor SIGUE
        // estando en PosGold y NO se oculta (paridad con Taiwan regla 13: lo
        // ya publicado fuera de alcance no se toca).
        $seen_codes     = [];
        $inactive_codes = [];
        foreach ( $normalized as $seen_product ) {
            $seen_code = (string) ( $seen_product['codigo'] ?? '' );
            if ( '' === $seen_code ) {
                continue;
            }
            $seen_codes[ $seen_code ] = true;
            if ( ! self::is_posgold_active( $seen_product['activo'] ?? '' ) ) {
                $inactive_codes[ $seen_code ] = true;
            }
        }

        // TAIWAN-MIRROR TM-7: candidatos a democión — publicados que la
        // respuesta ya NO trae (ausente) o trae con Activo=false (desactivado).
        $hidden_candidates = [];
        foreach ( $published as $published_id => $published_code ) {
            if ( isset( $seen_codes[ $published_code ] ) && ! isset( $inactive_codes[ $published_code ] ) ) {
                continue;
            }
            $hidden_candidates[] = [
                (int) $published_id,
                $published_code,
                isset( $inactive_codes[ $published_code ] ) ? 'desactivado' : 'ausente',
            ];
        }

        // TAIWAN-MIRROR TM-7: guard anti-catastrofe — si la mitad (o más) de lo
        // publicado AUSENCIA de la respuesta, es anomalía de la API (respuesta
        // truncada, bodegaid equivocada, auth a otra empresa): aborta la sync
        // COMPLETA sin tocar nada ("aborta SIN tocar lo publicado"). La
        // desactivación explícita (Activo=false) es autoritativa y NO cuenta
        // para el guard — ocultarla es exactamente lo que pidió el vendor.
        $published_count = count( $published );
        $absent_count    = 0;
        foreach ( $hidden_candidates as $candidate ) {
            if ( 'ausente' === $candidate[2] ) {
                $absent_count++;
            }
        }
        if ( $published_count > 0 && ( $absent_count / $published_count ) >= self::DEMOTION_ABORT_RATIO ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::error(
                    'POSGOLD_SYNC_CONTRACT',
                    sprintf( 'Vendor #%d: PosGold dejó de reportar %d de %d productos publicados (>=50%%). Sync abortada sin tocar el catálogo.', $vendor_id, $absent_count, $published_count ),
                    [ 'vendor_id' => $vendor_id, 'absent' => $absent_count, 'published' => $published_count ]
                );
            }
            return [
                'success'          => false,
                'message'          => sprintf(
                    /* translators: 1: ausentes, 2: publicados */
                    __( 'PosGold dejó de reportar %1$d de tus %2$d productos publicados (posible respuesta truncada). Sincronización abortada sin tocar tu catálogo.', 'ltms' ),
                    $absent_count,
                    $published_count
                ),
                'created'          => 0,
                'updated'          => 0,
                'skipped'          => 0,
                    'skipped_products' => [],
                    'skipped_reasons'  => [],
                    'hidden_products'  => [],
                    'hidden_reasons'   => [],
                    'errors'           => [ 'Ausencia masiva en la respuesta de PosGold (contrato de formato).' ],
            ];
        }

        // TAIWAN-MIRROR TM-3 (2026-11-10) — guard de existencias (conciliación
        // dura). Espejo de "si el catálogo quedara sin existencias, aborta SIN
        // tocar lo publicado": si el payload normalizado viene 100% sin
        // ningún campo de existencias, es drift de esquema de la API y hoy
        // silenciaría TODOS los stocks a 0 → el visibility gate ocultaría el
        // catálogo entero del marketplace. Aborta la sync sin escribir nada.
        if ( ! empty( $normalized ) ) {
            $with_stock = 0;
            foreach ( $normalized as $normalized_product ) {
                if ( ! empty( $normalized_product['_stock_present'] ) ) {
                    $with_stock++;
                }
            }
            if ( 0 === $with_stock ) {
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::error(
                        'POSGOLD_SYNC_CONTRACT',
                        sprintf( 'Vendor #%d: la respuesta de PosGold no incluye existencias en %d productos (contrato de formato). Sync abortada sin tocar el catálogo.', $vendor_id, count( $normalized ) ),
                        [ 'vendor_id' => $vendor_id, 'total' => count( $normalized ) ]
                    );
                }
                return [
                    'success'          => false,
                    'message'          => __( 'La respuesta de PosGold no incluye existencias (contrato de formato). Sincronización abortada sin tocar tu catálogo.', 'ltms' ),
                    'created'          => 0,
                    'updated'          => 0,
                    'skipped'          => 0,
                    'skipped_products' => [],
                    'skipped_reasons'  => [],
                    'errors'           => [ 'Respuesta de PosGold sin campo de existencias (Stock/Disponible/Existencia) en todo el payload.' ],
                ];
            }
        }

        // TAIWAN-MIRROR TM-1 (2026-11-10) — filtro duro "activo".
        // Espejo de los filtros duros de Taiwan ("activo + existencias + foto +
        // ...") y de su conciliación "todos activos, sí o sí": la API V6 puede
        // devolver filas con Activo=false (verificado en la respuesta real) y
        // hoy se sincronizaban/publishaban igual. Un producto desactivado en
        // PosGold NO entra al marketplace; se reporta en las novedades.
        $active_normalized = [];
        foreach ( $normalized as $product ) {
            if ( ! self::is_posgold_active( $product['activo'] ?? '' ) ) {
                $skipped++;
                $skipped_products[] = [
                    'codigo' => (string) ( $product['codigo'] ?? '' ),
                    'motivo' => 'inactivo',
                ];
                $skipped_reasons['inactivo'] = ( $skipped_reasons['inactivo'] ?? 0 ) + 1;
                continue;
            }
            $active_normalized[] = $product;
        }
        $normalized = $active_normalized;

        // 5. Filtrar por categoriaid si el vendor configuró categorías.
        $category_filter = (string) get_user_meta( $vendor_id, 'ltms_posgold_category_ids', true );
        if ( ! empty( $category_filter ) && class_exists( 'LTMS_PosGold_Price_Calculator' ) ) {
            // POSGOLD-SYNC-BG FIX: el meta se guarda como JSON ("[8,4]") desde
            // ajax_save_posgold_categories, pero filter_by_category espera CSV.
            // Si no se normaliza, el filtro queda vacío y la sync trae TODO el
            // catálogo (o "0 productos" si el JS dependía de él). Mismo patrón
            // que el fix VTEX-SYNC-BG (parse_category_ids).
            $filter_ids = self::normalize_category_filter( $category_filter );
            $before_count = count( $normalized );
            $normalized = LTMS_PosGold_Price_Calculator::filter_by_category( $normalized, $filter_ids );
            $filtered_out = $before_count - count( $normalized );
        } else {
            $filtered_out = 0;
        }

        // 6. Depurar duplicados por SKU.
        $dedup_result = LTMS_PosGold_Price_Calculator::deduplicate_by_sku( $normalized );
        $normalized   = $dedup_result['unique'];
        $duplicates   = $dedup_result['duplicates'];

        // 7. Obtener reglas de precio del vendor.
        $price_rules = LTMS_PosGold_Price_Calculator::get_vendor_rules( $vendor_id );

        // 8. Obtener plantilla SEO del vendor.
        $seo_template = (string) get_user_meta( $vendor_id, 'ltms_posgold_seo_template', true );

        // 9. Sincronizar cada producto.
        $created         = 0;
        $updated         = 0;
        $skipped_incomplete = 0;
        $errors          = [];

        foreach ( $normalized as $product ) {
            // 9a. Validar completitud.
            $validation = LTMS_PosGold_Price_Calculator::validate_product_completeness( $product );
            if ( ! $validation['complete'] ) {
                $skipped++;
                $skipped_incomplete++;
                $skipped_products[] = [
                    'codigo' => (string) $product['codigo'],
                    'motivo' => 'incompleto: ' . implode( ',', $validation['missing'] ),
                ];
                $skipped_reasons[ 'incompleto: ' . implode( ',', $validation['missing'] ) ] = ( $skipped_reasons[ 'incompleto: ' . implode( ',', $validation['missing'] ) ] ?? 0 ) + 1;
                continue;
            }

            // 9b. Calcular precio final con reglas del vendor.
            // POSGOLD-RECALC: conservar el costo ORIGINAL en $product['_ltms_cost']
            // ANTES de sobreescribir regular_price — sync_single_product lo persiste
            // en el meta _ltms_posgold_cost para que el recálculo masivo pueda
            // re-preciar sin re-sincronizar (mismo patrón PRICE-RECALC de VTEX).
            $price_calc = LTMS_PosGold_Price_Calculator::calculate( (float) $product['regular_price'], $price_rules );

            // TAIWAN-MIRROR TM-4 (2026-11-10) — piso de precio del vendor.
            // Espejo de la regla 11 de Taiwan: por debajo del piso no se enlista.
            // El producto NO se sincroniza y queda reportado en las novedades.
            $min_price = (float) ( $price_rules['min_price'] ?? 0 );
            if ( $min_price > 0 && (float) $price_calc['price'] < $min_price ) {
                $skipped++;
                $skipped_products[] = [
                    'codigo' => (string) $product['codigo'],
                    'motivo' => 'precio_minimo',
                ];
                $skipped_reasons['precio_minimo'] = ( $skipped_reasons['precio_minimo'] ?? 0 ) + 1;
                continue;
            }

            $product['_ltms_cost'] = $price_calc['cost'];
            $product['regular_price'] = $price_calc['price'];

            // 9c. Generar título SEO.
            $product['name'] = LTMS_PosGold_Price_Calculator::generate_seo_title( $product, $seo_template );

            try {
                $sync_result = self::sync_single_product( $vendor_id, $product );
                if ( $sync_result === 'created' ) {
                    $created++;
                } elseif ( $sync_result === 'updated' ) {
                    $updated++;
                } else {
                    $skipped++;
                }
            } catch ( \Throwable $e ) {
                $errors[] = sprintf(
                    'Producto código %s: %s',
                    $product['codigo'],
                    $e->getMessage()
                );
            }
        }

        // TAIWAN-MIRROR TM-7: ejecutar la democión de lo publicado que PosGold
        // ya no reporta activo, y limpiar la marca de los que reaparecieron.
        $hidden_products = [];
        $hidden_reasons  = [];
        foreach ( $hidden_candidates as [ $hidden_id, $hidden_code, $hidden_motivo ] ) {
            self::demote_published_product( $hidden_id, $hidden_motivo );
            $hidden_products[] = [
                'codigo' => $hidden_code,
                'motivo' => $hidden_motivo,
            ];
            $hidden_reasons[ $hidden_motivo ] = ( $hidden_reasons[ $hidden_motivo ] ?? 0 ) + 1;
        }
        foreach ( $published as $published_id => $published_code ) {
            if ( isset( $seen_codes[ $published_code ] )
                && ! isset( $inactive_codes[ $published_code ] )
                && get_post_meta( (int) $published_id, self::MISSING_META_KEY, true ) ) {
                // Reapareció activo: la sync normal ya restauró stock/precio y
                // el visibility gate lo volvió a publicar; limpiar la marca.
                delete_post_meta( (int) $published_id, self::MISSING_META_KEY );
            }
        }

        // 10. Actualizar metadata de sync.
        update_user_meta( $vendor_id, 'ltms_posgold_last_sync', time() );
        update_user_meta( $vendor_id, 'ltms_posgold_last_sync_count', count( $normalized ) );

        // 11. Log.
        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'POSGOLD_SYNC',
                sprintf(
                    'Vendor #%d sync: %d created, %d updated, %d skipped (%d incomplete), %d duplicates, %d filtered, %d errors',
                    $vendor_id, $created, $updated, $skipped, $skipped_incomplete, count( $duplicates ), $filtered_out, count( $errors )
                ),
                [
                    'vendor_id'          => $vendor_id,
                    'total_raw'          => count( $products ),
                    'total_normalized'   => count( $normalized ),
                    'filtered_out'       => $filtered_out,
                    'duplicates'         => count( $duplicates ),
                    'created'            => $created,
                    'updated'            => $updated,
                    'skipped'            => $skipped,
                    'skipped_incomplete' => $skipped_incomplete,
                    'skipped_reasons'    => $skipped_reasons,
                    'hidden_reasons'     => $hidden_reasons,
                    'errors'             => $errors,
                ]
            );
        }

        // 12. Mensaje de resultado.
        $message_parts = [
            sprintf(
                /* translators: 1: created, 2: updated */
                __( '%1$d creados, %2$d actualizados', 'ltms' ),
                $created, $updated
            ),
        ];
        if ( $skipped > 0 ) {
            $message_parts[] = sprintf(
                /* translators: %d: skipped */
                __( '%d omitidos', 'ltms' ),
                $skipped
            );
        }
        if ( $duplicates ) {
            $message_parts[] = sprintf(
                /* translators: %d: duplicates */
                __( '%d duplicados', 'ltms' ),
                count( $duplicates )
            );
        }
        if ( $filtered_out > 0 ) {
            $message_parts[] = sprintf(
                /* translators: %d: filtered */
                __( '%d fuera de categoría', 'ltms' ),
                $filtered_out
            );
        }

        // TAIWAN-MIRROR TM-2: resumen de omisiones por motivo en el mensaje.
        if ( ! empty( $skipped_reasons ) ) {
            $reason_parts = [];
            foreach ( $skipped_reasons as $motivo => $count ) {
                $reason_parts[] = sprintf( '%d %s', $count, $motivo );
            }
            $message_parts[] = __( 'omisiones: ', 'ltms' ) . implode( ', ', $reason_parts );
        }

        // TAIWAN-MIRROR TM-7: resumen de ocultados por motivo en el mensaje.
        if ( ! empty( $hidden_reasons ) ) {
            $hidden_parts = [];
            foreach ( $hidden_reasons as $motivo => $count ) {
                $hidden_parts[] = sprintf( '%d %s', $count, $motivo );
            }
            $message_parts[] = __( 'ocultados: ', 'ltms' ) . implode( ', ', $hidden_parts );
        }

        return [
            'success' => true,
            'message' => __( 'Sincronización completa: ', 'ltms' ) . implode( ', ', $message_parts ) . '.',
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'duplicates'   => count( $duplicates ),
            'filtered_out' => $filtered_out,
            'skipped_products' => array_slice( $skipped_products, 0, 50, false ),
            'skipped_reasons'  => $skipped_reasons,
            'hidden_products'  => array_slice( $hidden_products, 0, 50, false ),
            'hidden_reasons'   => $hidden_reasons,
            'errors'  => $errors,
        ];
    }

    /**
     * Obtiene las credenciales PosGold de un vendor.
     *
     * @param int $vendor_id ID del vendedor.
     * @return array{configured: bool, subdomain: string, token: string, empresaid: int, usuarioid: int, bodegaid: int}
     */
    public static function get_vendor_credentials( int $vendor_id ): array {
        $subdomain  = (string) get_user_meta( $vendor_id, 'ltms_posgold_subdomain', true );
        $token      = (string) get_user_meta( $vendor_id, 'ltms_posgold_token', true );
        $empresaid  = (int)    get_user_meta( $vendor_id, 'ltms_posgold_empresaid', true ) ?: 1;
        $usuarioid  = (int)    get_user_meta( $vendor_id, 'ltms_posgold_usuarioid', true ) ?: 1;
        $bodegaid   = (int)    get_user_meta( $vendor_id, 'ltms_posgold_bodegaid',  true ) ?: 1;

        // Desencriptar token si está cifrado.
        // POSGOLD-001 FIX: try/catch — LTMS_Core_Security::decrypt() LANZA
        // InvalidArgumentException/RuntimeException si el valor no es ciphertext
        // válido (token corrupto o guardado en texto plano legacy). Sin el catch,
        // una sync con token plano/corrupto crasheaba en lugar de degradar al raw
        // (mismo patrón QA-VTEX aplicado a VTEX en VTEX-CREDS-AUDIT).
        if ( $token && class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'decrypt' ) ) {
            try {
                $decrypted = LTMS_Core_Security::decrypt( $token );
            } catch ( \Throwable $e ) {
                $decrypted = false;
            }
            if ( $decrypted ) {
                $token = $decrypted;
            }
        }

        $configured = ! empty( $subdomain ) && ! empty( $token );

        return [
            'configured' => $configured,
            'subdomain'  => $subdomain,
            'token'      => $token,
            'empresaid'  => $empresaid,
            'usuarioid'  => $usuarioid,
            'bodegaid'   => $bodegaid,
        ];
    }

    /**
     * TAIWAN-MIRROR TM-7 (2026-11-10): códigos de los productos que este
     * vendor ya tiene publicados desde PosGold (id WC => código PosGold).
     *
     * Base de la conciliación de lo publicado: solo productos con las metas de
     * sync (creados/actualizados por esta integración) del propio vendor —
     * jamás toca productos de otros vendors ni cargas manuales del panel.
     *
     * @param int $vendor_id ID del vendedor.
     * @return array<int, string>
     */
    private static function get_vendor_synced_product_codes( int $vendor_id ): array {
        $ids = get_posts( [
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'author'         => $vendor_id,
            'posts_per_page' => 10000,
            'fields'         => 'ids',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'     => self::SYNC_META_KEY,
                    'compare' => 'EXISTS',
                ],
                [
                    'key'     => self::CODE_META_KEY,
                    'compare' => 'EXISTS',
                ],
            ],
        ] );

        $codes = [];
        foreach ( (array) $ids as $product_id ) {
            $code = (string) get_post_meta( (int) $product_id, self::CODE_META_KEY, true );
            if ( '' !== $code ) {
                $codes[ (int) $product_id ] = $code;
            }
        }
        return $codes;
    }

    /**
     * TAIWAN-MIRROR TM-7 (2026-11-10): oculta un producto publicado que PosGold
     * ya no reporta (ausente) o reporta inactivo (desactivado).
     *
     * Mecanismo: stock a 0 → el Sync Visibility Gate lo oculta de TODO lo
     * público (catálogo, búsqueda, URL directa — guard_single_product) y lo
     * RESTAURA solo cuando la sync lo traiga de vuelta con existencias y
     * activo (update_product_fields refresca el stock y apply_gate republisha).
     * La marca MISSING_META_KEY (timestamp|motivo) queda para observabilidad y
     * se limpia cuando el producto reaparece activo.
     *
     * @param int    $product_id ID del producto WC.
     * @param string $motivo     'ausente' | 'desactivado'.
     * @return void
     */
    private static function demote_published_product( int $product_id, string $motivo ): void {
        $wc_product = wc_get_product( $product_id );
        if ( ! $wc_product ) {
            return;
        }

        $wc_product->set_manage_stock( true );
        $wc_product->set_stock_quantity( 0 );
        $wc_product->set_stock_status( 'outofstock' );
        $wc_product->save();

        update_post_meta( $product_id, self::MISSING_META_KEY, current_time( 'mysql', true ) . '|' . $motivo );

        // SYNC-VIS-GATE: ocultar de inmediato (el save ya dispara el hook, la
        // llamada explícita replica el patrón del sync tras adjuntar imagen).
        if ( class_exists( 'LTMS_Business_Sync_Visibility_Gate' ) ) {
            LTMS_Business_Sync_Visibility_Gate::apply_gate( $product_id );
        }
    }

    /**
     * TAIWAN-MIRROR TM-1 (2026-11-10): ¿el producto PosGold está activo?
     *
     * normalize_product entrega 'activo' como string (Activo=true → '1',
     * Activo=false → '', 'true'/'false' crudos → tal cual). Espejo estricto de
     * la conciliación de Taiwan ("it.get('Activo') is not True → violación"):
     * solo '1'/'true'/'yes'/'si' cuentan como activo; vacío o 'false' es
     * inactivo (fail-closed).
     *
     * @param mixed $activo Valor crudo del campo activo.
     * @return bool
     */
    private static function is_posgold_active( $activo ): bool {
        if ( is_bool( $activo ) ) {
            return $activo;
        }
        $value = strtolower( trim( (string) $activo ) );
        return in_array( $value, [ '1', 'true', 'yes', 'si', 'sí' ], true );
    }

    /**
     * TAIWAN-MIRROR TM-2 (2026-11-10): resumen legible de las novedades de
     * omisión ("5 sin precio, 3 inactivos, 2 piso de precio") para la
     * notificación in-dashboard. Vacío si no hubo omisiones con motivo.
     *
     * @param array $result Resultado de sync_vendor_products().
     * @return string
     */
    private static function novedades_summary( array $result ): string {
        $out = '';
        $reasons = $result['skipped_reasons'] ?? [];
        if ( is_array( $reasons ) && ! empty( $reasons ) ) {
            $parts = [];
            foreach ( $reasons as $motivo => $count ) {
                $parts[] = sprintf( '%d %s', (int) $count, (string) $motivo );
            }
            $out .= ' ' . __( 'Omisiones: ', 'ltms' ) . implode( ', ', $parts ) . '.';
        }

        // TAIWAN-MIRROR TM-7: ocultados por ausencia/desactivación.
        $hidden = $result['hidden_reasons'] ?? [];
        if ( is_array( $hidden ) && ! empty( $hidden ) ) {
            $parts = [];
            foreach ( $hidden as $motivo => $count ) {
                $parts[] = sprintf( '%d %s', (int) $count, (string) $motivo );
            }
            $out .= ' ' . __( 'Ocultados: ', 'ltms' ) . implode( ', ', $parts ) . '.';
        }
        return $out;
    }

    /**
     * Normaliza el filtro de categorías almacenado (CSV "8,4" o JSON "[8,4]")
     * a un array de strings numéricas para filter_by_category.
     *
     * POSGOLD-SYNC-BG FIX: ajax_save_posgold_categories guarda JSON en
     * ltms_posgold_category_ids, pero filter_by_category solo entiende CSV.
     *
     * @param string $raw Valor crudo del filtro.
     * @return string[]
     */
    private static function normalize_category_filter( string $raw ): array {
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
     * Sincroniza un solo producto PosGold hacia WooCommerce.
     *
     * @param int   $vendor_id ID del vendedor (autor del producto WC).
     * @param array $product   Producto normalizado de PosGold.
     * @return string 'created' | 'updated' | 'skipped'
     */
    private static function sync_single_product( int $vendor_id, array $product ): string {
        // 1. Buscar producto WC existente por SKU (código PosGold).
        $existing_id = wc_get_product_id_by_sku( $product['sku'] );

        if ( $existing_id ) {
            // Verificar que el producto pertenezca a este vendor.
            $post = get_post( $existing_id );
            if ( $post && (int) $post->post_author === $vendor_id ) {
                $wc_product = wc_get_product( $existing_id );
                self::update_product_fields( $wc_product, $product, $vendor_id );
                return 'updated';
            }
            // Si el SKU existe pero pertenece a otro vendor, omitir para no sobreescribir.
            return 'skipped';
        }

        // 2. Crear producto nuevo.
        self::create_product( $vendor_id, $product );
        return 'created';
    }

    /**
     * Crea un nuevo producto WooCommerce desde un producto PosGold.
     *
     * @param int   $vendor_id ID del vendedor.
     * @param array $product   Producto normalizado.
     * @return int ID del producto creado.
     */
    private static function create_product( int $vendor_id, array $product ): int {
        $wc_product = new \WC_Product_Simple();
        $wc_product->set_name( $product['name'] ?: 'Producto ' . $product['codigo'] );
        $wc_product->set_status( 'publish' );
        $wc_product->set_catalog_visibility( 'visible' );
        $wc_product->set_sku( $product['sku'] );
        $wc_product->set_regular_price( self::format_price( $product['regular_price'] ) );
        $wc_product->set_description( $product['descripcion'] ?? '' );
        $wc_product->set_short_description( $product['descripcion'] ?? '' );

        // Stock
        $wc_product->set_manage_stock( true );
        $wc_product->set_stock_quantity( $product['stock_quantity'] );
        $wc_product->set_stock_status( $product['stock_quantity'] > 0 ? 'instock' : 'outofstock' );

        // Barcode
        if ( ! empty( $product['barcode'] ) ) {
            $wc_product->set_global_unique_id( $product['barcode'] );
        }

        // Marcar como sincronizado desde PosGold.
        $wc_product->update_meta_data( self::SYNC_META_KEY, current_time( 'mysql', true ) );
        $wc_product->update_meta_data( self::CODE_META_KEY, $product['codigo'] );

        // POSGOLD-RECALC: persistir el costo original para el recálculo masivo.
        if ( isset( $product['_ltms_cost'] ) ) {
            $wc_product->update_meta_data( self::COST_META_KEY, (float) $product['_ltms_cost'] );
        }

        // Atributos (marca, modelo).
        self::set_product_attributes( $wc_product, $product );

        // Categorías.
        $category_ids = self::resolve_categories( $product );
        if ( ! empty( $category_ids ) ) {
            $wc_product->set_category_ids( $category_ids );
        }

        // El producto se asigna al vendor.
        $wc_product->save();

        // Asignar post_author al vendor (WooCommerce no lo hace por defecto).
        wp_update_post( [
            'ID'          => $wc_product->get_id(),
            'post_author' => $vendor_id,
        ] );

        // Descargar imagen (después de save para tener el ID).
        if ( ! empty( $product['imagen_url'] ) ) {
            self::download_and_attach_image( $product['imagen_url'], $wc_product->get_id() );
        }

        // SYNC-VIS-GATE: la imagen se adjunta POST-save (no dispara hooks de producto)
        // — evaluar la vendibilidad final DESPUÉS de la descarga. Sin stock, imagen o
        // precio el producto NO debe ser público (solo panel del vendedor).
        if ( class_exists( 'LTMS_Business_Sync_Visibility_Gate' ) ) {
            LTMS_Business_Sync_Visibility_Gate::apply_gate( $wc_product->get_id() );
        }

        return $wc_product->get_id();
    }

    /**
     * Actualiza los campos de un producto WC existente con datos de PosGold.
     *
     * @param \WC_Product $wc_product Producto WC existente.
     * @param array       $product    Producto PosGold normalizado.
     * @param int         $vendor_id  ID del vendor (para verificación).
     */
    private static function update_product_fields( \WC_Product $wc_product, array $product, int $vendor_id ): void {
        // Solo actualizar productos marcados como sincronizados desde PosGold,
        // o productos sin la meta (por si se actualizan productos preexistentes).
        $is_synced = $wc_product->get_meta( self::SYNC_META_KEY );

        // Nombre
        if ( ! empty( $product['name'] ) ) {
            $wc_product->set_name( $product['name'] );
        }

        // Precio
        if ( $product['regular_price'] > 0 ) {
            $wc_product->set_regular_price( self::format_price( $product['regular_price'] ) );
        }

        // Descripción
        if ( ! empty( $product['descripcion'] ) ) {
            $wc_product->set_description( $product['descripcion'] );
        }

        // Stock
        $wc_product->set_manage_stock( true );
        $wc_product->set_stock_quantity( $product['stock_quantity'] );
        $wc_product->set_stock_status( $product['stock_quantity'] > 0 ? 'instock' : 'outofstock' );

        // Barcode
        if ( ! empty( $product['barcode'] ) ) {
            $wc_product->set_global_unique_id( $product['barcode'] );
        }

        // Marcar sync actualizado.
        $wc_product->update_meta_data( self::SYNC_META_KEY, current_time( 'mysql', true ) );
        $wc_product->update_meta_data( self::CODE_META_KEY, $product['codigo'] );

        // POSGOLD-RECALC: persistir/actualizar el costo original para el recálculo masivo.
        if ( isset( $product['_ltms_cost'] ) ) {
            $wc_product->update_meta_data( self::COST_META_KEY, (float) $product['_ltms_cost'] );
        }

        // Atributos
        self::set_product_attributes( $wc_product, $product );

        // Categorías
        $category_ids = self::resolve_categories( $product );
        if ( ! empty( $category_ids ) ) {
            $wc_product->set_category_ids( $category_ids );
        }

        $wc_product->save();

        // Imagen: solo descargar si el producto no tiene imagen destacada.
        if ( ! empty( $product['imagen_url'] ) && ! has_post_thumbnail( $wc_product->get_id() ) ) {
            self::download_and_attach_image( $product['imagen_url'], $wc_product->get_id() );
        }

        // SYNC-VIS-GATE: evaluar vendibilidad final (stock/imagen/precio). Si falta
        // algo el producto se oculta de las páginas públicas; si recupera todo y el
        // gate lo había ocultado, se restaura.
        if ( class_exists( 'LTMS_Business_Sync_Visibility_Gate' ) ) {
            LTMS_Business_Sync_Visibility_Gate::apply_gate( $wc_product->get_id() );
        }
    }

    /**
     * Asigna atributos (marca, modelo) al producto WC.
     *
     * @param \WC_Product $wc_product Producto WC.
     * @param array       $product    Producto PosGold normalizado.
     */
    private static function set_product_attributes( \WC_Product $wc_product, array $product ): void {
        $attributes = [];

        if ( ! empty( $product['marca'] ) ) {
            $attr = new \WC_Product_Attribute();
            $attr->set_name( __( 'Marca', 'ltms' ) );
            $attr->set_options( [ $product['marca'] ] );
            $attr->set_position( 0 );
            $attr->set_visible( true );
            $attr->set_variation( false );
            $attributes[] = $attr;
        }

        if ( ! empty( $product['modelo'] ) ) {
            $attr = new \WC_Product_Attribute();
            $attr->set_name( __( 'Modelo', 'ltms' ) );
            $attr->set_options( [ $product['modelo'] ] );
            $attr->set_position( 1 );
            $attr->set_visible( true );
            $attr->set_variation( false );
            $attributes[] = $attr;
        }

        if ( ! empty( $attributes ) ) {
            $wc_product->set_attributes( $attributes );
        }
    }

    /**
     * Resuelve las categorías PosGold a IDs de categorías WooCommerce.
     *
     * Crea las categorías si no existen. Estructura jerárquica:
     *   Categoria > Grupo > Subgrupo
     *
     * @param array $product Producto PosGold normalizado.
     * @return array IDs de categorías WC.
     */
    private static function resolve_categories( array $product ): array {
        $cat_ids = [];

        // Categoría principal.
        if ( ! empty( $product['categoria'] ) ) {
            $cat_ids[] = self::get_or_create_category( $product['categoria'] );

            // Grupo (hijo de categoría).
            if ( ! empty( $product['grupo'] ) ) {
                $parent_id = end( $cat_ids );
                $cat_ids[] = self::get_or_create_category( $product['grupo'], $parent_id );

                // Subgrupo (hijo de grupo).
                if ( ! empty( $product['subgrupo'] ) ) {
                    $parent_id = end( $cat_ids );
                    $cat_ids[] = self::get_or_create_category( $product['subgrupo'], $parent_id );
                }
            }
        }

        return array_filter( $cat_ids );
    }

    /**
     * Obtiene o crea una categoría de WooCommerce por nombre y padre.
     *
     * @param string $name     Nombre de la categoría.
     * @param int    $parent_id ID de la categoría padre (0 para raíz).
     * @return int ID de la categoría.
     */
    private static function get_or_create_category( string $name, int $parent_id = 0 ): int {
        $name = trim( $name );
        if ( '' === $name ) {
            return 0;
        }
        $slug = sanitize_title( $name );

        // SF-CAT-DEDUP FIX (mismo bug que VTEX): el lookup por slug limpio fallaba
        // porque los términos se creaban con slug aleatorio ($slug.'-'.rand) →
        // cada sync creaba N duplicados del mismo nombre. Ahora busca por nombre
        // exacto, fallback a slug limpio, fallback a slug prefijado legacy, y solo
        // inserta con slug determinista cuando no existe ninguno.
        $by_name = get_terms( [
            'taxonomy'   => 'product_cat',
            'name'       => $name,
            'parent'     => $parent_id,
            'hide_empty' => false,
            'number'     => 1,
            'fields'     => 'ids',
        ] );
        if ( is_array( $by_name ) && ! empty( $by_name ) ) {
            return (int) $by_name[0];
        }

        $existing = get_term_by( 'slug', $slug, 'product_cat' );
        if ( $existing && (int) $existing->parent === $parent_id ) {
            return (int) $existing->term_id;
        }

        $prefix_terms = get_terms( [
            'taxonomy'   => 'product_cat',
            'slug'       => $slug . '-',
            'parent'     => $parent_id,
            'hide_empty' => false,
            'number'     => 1,
            'fields'     => 'ids',
        ] );
        if ( is_array( $prefix_terms ) && ! empty( $prefix_terms ) ) {
            return (int) $prefix_terms[0];
        }

        $result = wp_insert_term( $name, 'product_cat', [
            'slug'   => $slug,
            'parent' => $parent_id,
        ] );

        if ( is_wp_error( $result ) ) {
            $existing_id = (int) ( $result->error_data['term_exists'] ?? 0 );
            if ( $existing_id > 0 ) {
                return $existing_id;
            }
            return 0;
        }

        return (int) $result['term_id'];
    }

    /**
     * Descarga una imagen desde PosGold y la adjunta al producto WC.
     *
     * @param string $image_url   URL de la imagen en PosGold.
     * @param int    $product_id  ID del producto WC.
     * @return int|false Attachment ID o false si falla.
     */
    private static function download_and_attach_image( string $image_url, int $product_id ) {
        if ( empty( $image_url ) ) {
            return false;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp = download_url( $image_url );
        if ( is_wp_error( $tmp ) ) {
            return false;
        }

        // Determinar extensión y nombre del archivo.
        $url_path     = wp_parse_url( $image_url, PHP_URL_PATH );
        $file_name    = basename( $url_path ) ?: 'posgold-' . $product_id . '.jpg';
        $file_array   = [
            'name'     => sanitize_file_name( $file_name ),
            'tmp_name' => $tmp,
        ];

        // Validar tipo de archivo.
        $allowed_types = [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ];
        $ext = strtolower( pathinfo( $file_array['name'], PATHINFO_EXTENSION ) );
        if ( ! in_array( $ext, $allowed_types, true ) ) {
            $file_array['name'] .= '.jpg';
        }

        $attachment_id = media_handle_sideload( $file_array, $product_id, 'Imagen PosGold producto #' . $product_id );

        if ( is_wp_error( $attachment_id ) ) {
            @unlink( $tmp );
            return false;
        }

        // Asignar como imagen destacada del producto.
        set_post_thumbnail( $product_id, $attachment_id );

        return (int) $attachment_id;
    }

    /**
     * Formatea un precio para WooCommerce (string con 2 decimales).
     *
     * @param float $price Precio.
     * @return string
     */
    private static function format_price( float $price ): string {
        return number_format( max( 0, $price ), 2, '.', '' );
    }
}
