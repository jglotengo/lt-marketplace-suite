<?php
/**
 * LTMS Native Templates — Plaza Viva Design System
 *
 * Reemplaza las plantillas de WooCommerce con templates nativos del plugin
 * que usan el design system "Plaza Viva", eludiendo Elementor en páginas
 * transaccionales para máximo control de UX y performance.
 *
 * @package LTMS
 * @version 2.9.183
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Native_Templates
 *
 * Intercepta template_include para servir plantillas nativas del plugin
 * en páginas de producto, tienda, carrito, checkout y páginas custom.
 */
class LTMS_Native_Templates {

    /**
     * Si el override está habilitado (configurable desde admin).
     *
     * @var bool
     */
    private static bool $enabled = true;

    /**
     * Directorio base de los templates nativos.
     *
     * @var string
     */
    private static string $template_dir = '';

    /**
     * Inicializa el sistema de templates nativos.
     */
    public static function init(): void {
        // Resolver la ruta del plugin de forma compatible (LTMS_PATH o LTMS_PLUGIN_DIR).
        $plugin_dir = defined( 'LTMS_PATH' ) ? LTMS_PATH : ( defined( 'LTMS_PLUGIN_DIR' ) ? LTMS_PLUGIN_DIR : dirname( __DIR__, 3 ) . '/' );
        self::$template_dir = $plugin_dir . 'includes/frontend/templates/';

        // Solo activar en frontend.
        // E2E-BUYER-QV-AJAX-GUARD (2026-11-24, P0): is_admin() es TRUE durante
        // admin-ajax.php — el return temprano impedía registrar los handlers AJAX
        // ltms_pv_quick_view y ltms_pv_product_vendor, y ambos endpoints
        // respondían '0' (unknown action) en producción desde v2.9.183 aunque el
        // nonce fuera válido. Verificado en vivo (POST admin-ajax con
        // wp_create_nonce server-side → '0'). Patrón estándar WP: permitir la
        // carga cuando la petición es AJAX (wp_doing_ajax) — el resto del wiring
        // (template overrides, enqueue) es inofensivo en admin-ajax.
        if ( is_admin() && ! wp_doing_ajax() ) {
            return;
        }

        // Config: permite desactivar desde admin (ltms_native_templates_enabled).
        self::$enabled = ( get_option( 'ltms_native_templates_enabled', 'yes' ) === 'yes' );

        if ( ! self::$enabled ) {
            return;
        }

        // Override template_include con prioridad alta (después de WC y Elementor).
        add_filter( 'template_include', [ __CLASS__, 'maybe_override' ], 99 );

        // SF-00 FIX: Override content-product.php en el loop de WC.
        // Antes estaba deshabilitado por fatal error, pero el problema era
        // que el filter woocommerce_locate_template interfería con TODOS
        // los templates de WC. Ahora usamos woocommerce_get_template_part
        // que es más específico y solo afecta content-product.
        //
        // HOME-MATRIX-FIX (2026-10-01, P0): el filtro registrado era
        // 'woocommerce_get_template_part' — NO EXISTE como filtro en WC core
        // (solo como FUNCIÓN deprecated en wc-deprecated-functions.php; verificado
        // en server, WC 11.1.2). El filtro REAL que aplica wc_get_template_part()
        // es 'wc_get_template_part' (wc-core-functions.php:288) — el override
        // NUNCA corría: los cards del home (trending) renderizaban el markup RAW
        // de WooCommerce (li.product + ATC inline display:inline sin estilo,
        // verificado en producción: 7 cards raw, 0 pv-product-card). Es el mismo
        // patrón de wiring muerto de LECCIONES #508 (action/filter sin consumidor).
        // Fix: registrar el filtro REAL con guard de contexto home en el callback —
        // en la home nativa sirve el card PV (content-product.php, una sola fuente
        // de verdad del UI de card); en las demás páginas devuelve el original
        // (shop/related/cross-sells conservan su markup exactamente como está —
        // alcance del rediseño: solo la home).
        add_filter( 'wc_get_template_part', [ __CLASS__, 'override_content_product' ], 10, 3 );

        // v2.9.211: Remove WC's default related products output to prevent
        // duplicate "Productos relacionados" sections. Our single-product.php
        // template calls woocommerce_related_products() explicitly with PV
        // design system wrapper. Elementor Theme Builder may also output its
        // own related products — those are deduped client-side via JS.
        add_action( 'init', [ __CLASS__, 'remove_default_related_products' ] );

        // Enqueue design system assets.
        add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 20 );

        // AJAX handlers para quick view y add-to-cart.
        add_action( 'wp_ajax_ltms_pv_quick_view', [ __CLASS__, 'ajax_quick_view' ] );
        add_action( 'wp_ajax_nopriv_ltms_pv_quick_view', [ __CLASS__, 'ajax_quick_view' ] );

        // VENDOR-CARD-NAME FIX: endpoint público para que el JS inyecte el
        // nombre REAL del vendedor en las cards de Elementor/WoodMart. Antes
        // el frontend hardcodeaba "Tienda Lo Tengo" en todas las tarjetas.
        add_action( 'wp_ajax_ltms_pv_product_vendor', [ __CLASS__, 'ajax_product_vendor' ] );
        add_action( 'wp_ajax_nopriv_ltms_pv_product_vendor', [ __CLASS__, 'ajax_product_vendor' ] );

        // Body class para scope CSS.
        add_filter( 'body_class', [ __CLASS__, 'body_class' ] );

        // SHOP-FILTERS FIX (2026-09-11): aplicar los filtros de /tienda/
        // (categoría, precio, stock) al query principal del catálogo.
        add_action( 'woocommerce_product_query', [ __CLASS__, 'apply_shop_filters' ], 10, 1 );

        // DEAD-CODE FIX (2026-09-10): las rewrite rules custom (seguimiento/ayuda)
        // + el query var 'ltms_page' + is_vendor_store_page() quedaron
        // deshabilitados desde 2026-07-18 ("causing shop page crash") y nunca se
        // re-habilitaron — eran wiring muerto. Se eliminaron los métodos
        // register_rewrites()/register_query_vars() y las ramas inalcanzables de
        // vendor-store.php en maybe_override(). Los templates order-tracking.php y
        // help-center.php se sirven vía is_page() (no via ltms_page). La plantilla
        // vendor-store.php (design system Plaza Viva, @since 3.0.0) queda
        // "declared, awaiting wiring" (sin runtime consumer; la vitrina viva es
        // LTMS_Vendor_Storefront en /vendedor/{slug}/). Ver LECCIONES #161.
    }

    /**
     * SHOP-FILTERS FIX (2026-09-11): aplica los filtros del sidebar de /tienda/
     * al query del catálogo. WC ya maneja `orderby` y `s`; aquí se añaden:
     *  - `product_cat` (tax query, solo en la shop page — las taxonomías ya
     *    filtran por su cuenta en is_product_taxonomy).
     *  - `min_price` / `max_price` (meta query NUMERIC sobre `_price`).
     *  - `instock` (meta query sobre `_stock_status` = instock).
     *  - `ltms_kache` (meta query EXISTS sobre `_ltms_dropi_id`, solo shop).
     * Se registra en init() vía woocommerce_product_query (prioridad 10).
     *
     * @param \WP_Query $q Query principal del loop de productos.
     */
    public static function apply_shop_filters( \WP_Query $q ): void {
        if ( is_admin() ) return;
        if ( ! $q->is_main_query() ) return;
        if ( ! ( is_shop() || is_product_taxonomy() ) ) return;
        if ( 'product' !== $q->get( 'post_type' ) ) return;

        $meta_query = (array) $q->get( 'meta_query' );
        $tax_query  = (array) $q->get( 'tax_query' );

        // Categoría (solo shop page con ?product_cat=).
        if ( is_shop() && ! empty( $_GET['product_cat'] ) ) {
            $cat_slug = sanitize_title( wp_unslash( $_GET['product_cat'] ) );
            if ( '' !== $cat_slug ) {
                $tax_query[] = [
                    'taxonomy' => 'product_cat',
                    'field'    => 'slug',
                    'terms'    => $cat_slug,
                ];
            }
        }

        // Precio (>= min, <= max).
        if ( isset( $_GET['min_price'] ) && '' !== $_GET['min_price'] ) {
            $min = (float) sanitize_text_field( wp_unslash( $_GET['min_price'] ) );
            $meta_query[] = [ 'key' => '_price', 'value' => $min, 'compare' => '>=', 'type' => 'NUMERIC' ];
        }
        if ( isset( $_GET['max_price'] ) && '' !== $_GET['max_price'] ) {
            $max = (float) sanitize_text_field( wp_unslash( $_GET['max_price'] ) );
            $meta_query[] = [ 'key' => '_price', 'value' => $max, 'compare' => '<=', 'type' => 'NUMERIC' ];
        }

        // Stock ("En stock").
        if ( ! empty( $_GET['instock'] ) ) {
            $meta_query[] = [ 'key' => '_stock_status', 'value' => 'instock' ];
        }

        // KACHE-CATALOG-2026-12-07 FIX: vitrina pública de la tienda propia.
        // El meta es la fuente de verdad porque estos productos tienen author=0.
        if ( is_shop() && ! empty( $_GET['ltms_kache'] ) ) {
            $meta_query[] = [ 'key' => '_ltms_dropi_id', 'compare' => 'EXISTS' ];
        }

        if ( ! empty( $meta_query ) ) {
            $q->set( 'meta_query', $meta_query );
        }
        if ( ! empty( $tax_query ) ) {
            $q->set( 'tax_query', $tax_query );
        }
    }

    /**
     * v2.9.211: Remove WC's default related products output hook.
     *
     * WC registers woocommerce_output_related on 'woocommerce_after_single_product_summary'
     * priority 20. Our single-product.php template calls woocommerce_related_products()
     * explicitly with PV design system wrapper. Removing the default hook prevents
     * duplicate "Productos relacionados" sections when both our template and the
     * WC default hook fire.
     *
     * Elementor Theme Builder may have its own related products widget — those are
     * deduped client-side via JS (see remove_duplicate_related_sections()).
     */
    /**
     * SF-00 FIX: Override content-product.php en el loop de WC.
     *
     * Intercepta woocommerce_get_template_part para reemplazar 'content-product'
     * con nuestro template nativo (pv-product-card con vendor, rating, favoritos,
     * quick view, discount badge, swatches, ATC AJAX).
     *
     * Solo afecta el template part 'content'/'product' — no interfiere con
     * otros templates de WC (emails, admin, etc.).
     */
    public static function override_content_product( $template, $slug, $name ) {
        // Solo interceptar content-product.
        if ( $slug === 'content' && $name === 'product' ) {
            // HOME-MATRIX-FIX (2026-10-01): solo la home nativa sirve el card
            // PV — el shop, related y cross-sells conservan el markup original
            // (alcance del rediseño: solo la home; el filtro real
            // wc_get_template_part dispara en todas las páginas, aquí se
            // acota al front page).
            if ( is_front_page() && is_page() ) {
                $native = self::$template_dir . 'wc-parts/content-product.php';
                if ( file_exists( $native ) ) {
                    return $native;
                }
            }
        }
        return $template;
    }

    public static function remove_default_related_products(): void {
        // WC default: add_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20 );
        remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20 );

        // v2.9.213: Also remove WC's default cart collaterals hooks that produce
        // DUPLICATE cart totals + Finalizar compra button + cross-sells on /cart.
        // Our cart.php template renders all of these manually with PV design system.
        // Without this, WC prints "Totales del carrito" + a 2nd "Finalizar compra"
        // button BELOW our custom summary column.
        remove_action( 'woocommerce_cart_collaterals', 'woocommerce_cross_sell_display' );
        remove_action( 'woocommerce_cart_collaterals', 'woocommerce_cart_totals' );
    }

    /**
     * Decide qué template nativo usar según el contexto de WC.
     *
     * @param string $template Template original.
     * @return string Template override o el original.
     */
    public static function maybe_override( string $template ): string {
        // HOME-WIRING-001 (2026-10-01): home nativa Plaza Viva (home.php) en la
        // página frontal, activada por la opción ltms_home_template_enabled
        // (default 'yes'). La rama corre ANTES del check de Elementor porque
        // is_front_page()+is_page() son condicionales básicos de WP que NO
        // disparan query setup de WC (el fatal histórico de las ramas
        // is_product()/is_shop() no aplica aquí) y porque el home con Elementor
        // activo cae al final de la rama Elementor sin override — sin esta rama
        // adelantada el template nativo nunca se serviría con Elementor activo.
        // El guard is_page() evita reemplazar el índice del blog cuando
        // show_on_front='posts' (is_front_page() también es true ahí, pero la
        // home del marketplace es una página estática con page_on_front).
        // Reversible: opción ltms_home_template_enabled='no' devuelve el control
        // a la página de Elementor (ID 30) sin tocar código.
        if ( get_option( 'ltms_home_template_enabled', 'yes' ) === 'yes'
            && is_front_page() && is_page() ) {
            $native = self::$template_dir . 'home.php';
            if ( file_exists( $native ) ) {
                return $native;
            }
        }

        // CRITICAL: If Elementor Pro Theme Builder is handling this page,
        // do NOT override. Elementor registers its own template_include
        // callback. Our priority 99 runs AFTER Elementor, but calling
        // is_product() / is_shop() etc. triggers WC query setup that
        // conflicts with Elementor's template loading, causing a fatal.
        // Only override on specific pages where we know it's safe.
        if ( did_action( 'elementor_pro/init' ) || did_action( 'elementor/loaded' ) ) {
            // Elementor is active — only override single product and cart/checkout.
            // Skip ALL archive/shop/category/tag overrides.
            if ( is_product() ) {
                $native = self::$template_dir . 'single-product.php';
                if ( file_exists( $native ) ) {
                    return $native;
                }
            }
            if ( is_cart() ) {
                $native = self::$template_dir . 'cart.php';
                if ( file_exists( $native ) ) {
                    return $native;
                }
            }
            if ( is_checkout() ) {
                $native = self::$template_dir . 'checkout.php';
                if ( file_exists( $native ) ) {
                    return $native;
                }
            }

            // AUDIT-FE-UIUX3-MA-08 FIX: Mi Cuenta nativa tambien con Elementor
            // activo. Misma clase segura que cart/checkout (pagina singular de
            // WC por shortcode, no archivo); el fatal historico era exclusivo
            // de los archivos de shop/categoria/tag.
            if ( function_exists( 'is_account_page' ) && is_account_page() ) {
                $native = self::$template_dir . 'my-account.php';
                if ( file_exists( $native ) ) {
                    return $native;
                }
            }

            /* SERVICE-PAGES-PQRS-2026-10-24: centro de ayuda y seguimiento
             * nativos TAMBIÉN con Elementor activo. Misma clase segura que
             * mi cuenta: páginas singulares detectadas por slug vía
             * is_page() (condicional básico de WP, sin query setup de WC —
             * el fatal histórico de Elementor era exclusivo de los archivos
             * de shop/categoría/tag). Antes de este fix las ramas
             * is_help_page()/is_order_tracking_page() vivían solo en el
             * camino sin Elementor (inalcanzable en producción): las
             * páginas /ayuda/ y /seguimiento/ recién creadas renderizaban
             * el page.php genérico del tema sin el design system PV. */
            if ( self::is_help_page() ) {
                $native = self::$template_dir . 'help-center.php';
                if ( file_exists( $native ) ) {
                    return $native;
                }
            }
            if ( self::is_order_tracking_page() ) {
                $native = self::$template_dir . 'order-tracking.php';
                if ( file_exists( $native ) ) {
                    return $native;
                }
            }

            // DEAD-CODE FIX (2026-09-10): la rama vendor-store.php (design system
            // Plaza Viva) fue eliminada — is_vendor_store_page() era siempre false
            // (CPT 'ltms_vendor_store' nunca registrado, query var 'ltms_page'
            // nunca registrado). La vitrina viva es LTMS_Vendor_Storefront en
            // /vendedor/{slug}/. Ver LECCIONES #161.

            // SHOP-ARCHIVE-EMPTY FIX (2026-09-05): el archive de productos
            // (/tienda/ y ?post_type=product) se renderizaba vacio porque el
            // override nativo estaba deshabilitado y el template de archivo de
            // Elementor no se aplicaba. Se re-habilita archive-product.php
            // (MINIMAL SAFE) SOLO para shop/archive de productos. El fatal de
            // memoria historico se corrigio en class-ltms-seo-enhanced.php
            // (inject_item_list_schema movido de woocommerce_shop_loop a
            // woocommerce_after_shop_loop + rewind).
            if ( is_shop() || is_product_taxonomy() ) {
                $native = self::$template_dir . 'archive-product.php';
                if ( file_exists( $native ) ) {
                    return $native;
                }
            }

            // For ALL other pages (shop, category, tag, account, etc.),
            // return the original template — let Elementor handle it.
            return $template;
        }

        // Non-Elementor: full override (all pages).
        if ( is_product() ) {
            $native = self::$template_dir . 'single-product.php';
            if ( file_exists( $native ) ) {
                return $native;
            }
        }

        // Shop / archive / category / tag.
        // DISABLED: even the minimal archive-product.php causes a critical error
        // on /tienda/. The issue is NOT in our template code but in how the
        // template_include override interacts with Elementor's shop page template.
        // Elementor registers its own template for the shop page at a higher
        // priority, and our override at priority 99 conflicts with it.
        // Falling through to Elementor's shop template.
        // if ( is_shop() || is_product_category() || is_product_tag() || is_product_taxonomy() ) {
        //     $native = self::$template_dir . 'archive-product.php';
        //     if ( file_exists( $native ) ) {
        //         return $native;
        //     }
        // }

        // Cart.
        if ( is_cart() ) {
            $native = self::$template_dir . 'cart.php';
            if ( file_exists( $native ) ) {
                return $native;
            }
        }

        // Checkout.
        if ( is_checkout() ) {
            $native = self::$template_dir . 'checkout.php';
            if ( file_exists( $native ) ) {
                return $native;
            }
        }

        // My Account.
        if ( function_exists( 'is_account_page' ) && is_account_page() ) {
            $native = self::$template_dir . 'my-account.php';
            if ( file_exists( $native ) ) {
                return $native;
            }
        }

        // Order tracking (custom page).
        if ( self::is_order_tracking_page() ) {
            $native = self::$template_dir . 'order-tracking.php';
            if ( file_exists( $native ) ) {
                return $native;
            }
        }

        // Vendor store (custom).
        // DEAD-CODE FIX (2026-09-10): rama eliminada — vendor-store.php no tiene
        // runtime consumer (ver comentario DEAD-CODE en init()). Se conserva la
        // plantilla física como "declared, awaiting wiring". Ver LECCIONES #161.

        // Help center (custom).
        if ( self::is_help_page() ) {
            $native = self::$template_dir . 'help-center.php';
            if ( file_exists( $native ) ) {
                return $native;
            }
        }

        return $template;
    }

    /**
     * Override de WC template parts (content-product.php, etc.).
     */
    public static function locate_wc_template( string $template, string $template_name, string $template_path ): string {
        $native = self::$template_dir . 'wc-parts/' . $template_name;
        if ( file_exists( $native ) ) {
            return $native;
        }
        return $template;
    }

    /**
     * Override del template loader de WC.
     */
    public static function template_loader_files( array $templates, string $default_file ): array {
        // Permitir que WC siga cargando su header/footer wrapper.
        return $templates;
    }

    /**
     * Encola el design system CSS + JS.
     */
    public static function enqueue_assets(): void {
        $ver = defined( 'LTMS_VERSION' ) ? LTMS_VERSION : '2.9.183';
        $url = defined( 'LTMS_ASSETS_URL' ) ? LTMS_ASSETS_URL : '';

        // Google Fonts: Albert Sans + Inter + JetBrains Mono.
        wp_enqueue_style(
            'ltms-pv-fonts',
            'https://fonts.googleapis.com/css2?family=Albert+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;600&display=swap',
            [],
            null
        );

        // Design system CSS.
        // HOME-WIRING-001 (2026-10-01): la versión solo depende de LTMS_VERSION
        // (cache-busting controlado por bump de versión). Antes usaba
        // $ver . '-b' . time() — la URL cambiaba en CADA request, invalidando
        // el cache del CSS en SiteGround Optimizer en cada visita.
        wp_enqueue_style( 'ltms-plaza-viva', $url . 'css/ltms-plaza-viva.css', [ 'ltms-pv-fonts' ], $ver );

        // AUDIT-FE-UIUX-BACKLOG-D32 FIX: los estilos scoped del carrito viven
        // en hoja dedicada (extraidos del template). Encolado condicional con
        // fallback is_page por la misma razon del guard de checkout
        // (is_cart puede no resolver aun a prioridad 20).
        if (
            function_exists( 'is_cart' )
            && (
                is_cart()
                || ( function_exists( 'wc_get_page_id' ) && is_page( wc_get_page_id( 'cart' ) ) )
            )
        ) {
            wp_enqueue_style( 'ltms-cart', $url . 'css/ltms-cart.css', [ 'ltms-plaza-viva' ], $ver );
        }

        // Design system JS (vanilla, no jQuery).
        // SG Optimizer strips query params and caches by filename.
        // Solution: use wp_add_inline_script to inject critical PV functions
        // directly in the HTML, bypassing SG JS cache entirely.
        //
        // HOME-SLOW-DEFER FIX (2026-09-13): este design system (~44KB min) se
        // descargaba/ejecutaba síncrono en TODA página (incluida la home), junto
        // con ltms-ux-enhancements. Se encola con strategy 'defer' (WP 6.3+) para
        // no bloquear parse/primer paint; ejecuta tras el parse. Los args-array
        // degradan a in_footer=true en WP < 6.3 (sin defer, sin romper nada).
        wp_enqueue_script( 'ltms-plaza-viva', ltms_asset_url( 'js/ltms-plaza-viva' ), [], $ver, [ 'in_footer' => true, 'strategy' => 'defer' ] );

        // v2.9.202 — Inline PV patch: inject critical functions that may not
        // be in the cached version of ltms-plaza-viva.js. This runs AFTER
        // the external JS file, adding any missing functions.
        add_action( 'wp_footer', [ __CLASS__, 'inject_pv_patch' ], 999 );

        // Localize para AJAX.
        wp_localize_script( 'ltms-plaza-viva', 'ltms_data', [
            'ajax_url'  => admin_url( 'admin-ajax.php' ),
            'nonce'     => wp_create_nonce( 'ltms_plaza_viva' ),
            'cart_url'  => wc_get_cart_url(),
            'checkout_url' => wc_get_checkout_url(),
            // AUDIT-FE-CKO-004 FIX (Fase 1.7): exponer el país al JS para que
            // el scope CHECKOUT migrado a ltms-plaza-viva.js pueda accesarlo
            // vía PV.config.country en vez de leer un valor PHP inyectado en
            // el script-tag inline (rompía CSP-compliance del JS). Antes el
            // template checkout.php:729 inyectaba el país con esc_js() DENTRO
            // del bloque script inline.
            'country'   => class_exists( 'LTMS_Core_Config' ) ? LTMS_Core_Config::get_country() : 'CO',
            // AUDIT-FE-SP-002 FIX (Fase 1.10): exponer el config de moneda de
            // WooCommerce al JS para que el scope PRODUCT migrado pueda
            // formatear el total del bundle en el cliente. Antes el template
            // single-product.php:880-891 declaraba `$pv_currency = array(...)`
            // y lo inyectaba via `wp_json_encode($pv_currency)` DENTRO del
            // script-tag inline (`window.ltms_pv_currency = ...;`) — rompía
            // CSP-compliance de la plantilla. Mismo patrón que el country del
            // AUDIT-FE-CKO-004:体外 al localize, NO inline. El JS lee
            // PV.config.pvCurrency (mapeo ltms_data.pv_currency → pvCurrency
            // se hace en el init de PV — ver bloque top de ltms-plaza-viva.js).
            'pv_currency' => [
                'symbol'       => html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
                'decimal'      => (string) get_option( 'woocommerce_price_decimal_sep', '.' ),
                'thousand'     => (string) get_option( 'woocommerce_price_thousand_sep', ',' ),
                'decimals'     => (int) get_option( 'woocommerce_price_num_decimals', 2 ),
                'position'     => (string) get_option( 'woocommerce_currency_pos', 'left' ),
                'price_format' => get_woocommerce_price_format(),
            ],
            'i18n'      => [
                'addedToCart'     => __( 'Producto añadido al carrito', 'ltms' ),
                'cartError'       => __( 'Error al añadir al carrito', 'ltms' ),
                'quickViewError'  => __( 'No se pudo cargar el producto', 'ltms' ),
                'loading'         => __( 'Cargando...', 'ltms' ),
                'outOfStock'      => __( 'Agotado', 'ltms' ),
                'onlyLeft'        => __( '¡Solo quedan %d!', 'ltms' ),
                'peopleViewing'   => __( '%d personas viendo esto', 'ltms' ),
                // AUDIT-FE-HC-005 FIX (Fase 1.9, RE-aplicación): los 3 strings
                // del scope HELP (ltms-plaza-viva.js scope HELP, líneas 1664-
                // 1665 + 1739) ya se declaran aquí. El fix previo PROMETÍA en
                // su comment "ya están expuestos por wp_localize_script" PERO
                // NO los declaraba — el JS caía al fallback `|| 'resultado'`
                // hardcodedo en español, rompiendo i18n del plugin (strings
                // que no pasaban por `__()`). Ver LECCIONES_APRENDIDAS #141.
                'faq_result_singular' => _n( 'resultado', 'resultado', 1, 'ltms' ),
                'faq_result_plural'   => _n( 'resultado', 'resultados', 2, 'ltms' ),
                'chat_unavailable'    => __( 'El chat no está disponible en este momento. Escríbenos por WhatsApp o email.', 'ltms' ),
                // AUDIT-FE-PV-DS-015 FIX (P2-3): acknowledgment inmediato al
                // aplicar cupón en el carrito (el resultado real lo imprime WC
                // tras el reload; este toast cubre la espera).
                'couponApplying'      => __( 'Aplicando cupón…', 'ltms' ),
                // AUDIT-FE-UIUX2-D12 FIX: headings del checkout renombrados via
                // JS (antes hack CSS font-size:0+::before con doble lectura en
                // lectores y string atrapado sin i18n).
                'billingHeading'      => __( 'Datos de entrega', 'ltms' ),
                'shippingHeadingAlt'  => __( 'Dirección de entrega alternativa', 'ltms' ),
            ],
        ] );
    }

    /**
     * Añade clase al body para scope CSS.
     */
    public static function body_class( array $classes ): array {
        $classes[] = 'pv-scope';
        $classes[] = 'ltms-native-template';
        // HOME-REDESIGN-002 (2026-10-01): clase de la home nativa — permite el
        // CSS defensivo body-scoped del template home.php (ocultar el header
        // del tema y el floating access de ltms-header-nav.js, excluidos por
        // el brief: la home nativa tiene su propio header con acciones).
        if ( is_front_page() && is_page() ) {
            $classes[] = 'pv-home-native';
        }
        return $classes;
    }

    /**
     * AJAX: Quick view de producto.
     */
    public static function ajax_quick_view(): void {
        check_ajax_referer( 'ltms_plaza_viva', 'nonce' );

        $product_id = (int) ( $_POST['product_id'] ?? 0 );
        if ( ! $product_id ) {
            wp_send_json_error( [ 'message' => 'Invalid product ID' ] );
        }

        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            wp_send_json_error( [ 'message' => 'Product not found' ] );
        }

        // E2E-BUYER-QV-VISGATE (SYNC-VIS-GATE, 2026-11-24): paridad con
        // ajax_quick_view de LTMS_Frontend_Checkout_Handler y content-product.php —
        // sin el gate, un producto oculto (sin stock/imagen/precio) era servible
        // por enumeración de ID en el modal PV.
        //
        // E2E-BUYER-QV-MANUAL-HIDE (2026-11-24, P2 residual): paridad completa con
        // las cards (content-product.php:42 usa $product->is_visible()) — vendible
        // pero oculto MANUALMENTE (catalog_visibility=hidden / draft/private)
        // también era servible por enumeración de ID. Variaciones: is_visible()
        // es false para ellas (post_status inherit) — ningún flujo vivo las pide.
        $pv_qv_hidden = ! $product->is_visible();
        $pv_qv_unsellable = class_exists( 'LTMS_Business_Sync_Visibility_Gate' ) && LTMS_Business_Sync_Visibility_Gate::is_unsellable( $product );
        if ( $pv_qv_hidden || $pv_qv_unsellable ) {
            wp_send_json_error( [ 'message' => 'Product not available' ] );
        }

        ob_start();
        self::render_quick_view( $product );
        $html = ob_get_clean();

        wp_send_json_success( [ 'html' => $html ] );
    }

    /**
     * VENDOR-CARD-NAME FIX: devuelve el nombre REAL del vendedor de un producto
     * para que el frontend lo pinte en las cards de catálogo.
     *
     * Antes el JS (ltms-plaza-viva.js enhanceElementorCards) inyectaba el
     * literal "Tienda Lo Tengo" en todas las tarjetas. Este endpoint resuelve
     * la cadena canónica: ltms_store_name → display_name → user_login (misma
     * lógica que content-product.php y single-product.php).
     *
     * Endpoint: wp_ajax_(nopriv_)ltms_pv_product_vendor
     */
    public static function ajax_product_vendor(): void {
        check_ajax_referer( 'ltms_plaza_viva', 'nonce' );

        $product_id = (int) ( $_POST['product_id'] ?? 0 );
        if ( ! $product_id ) {
            wp_send_json_error( [ 'message' => 'Invalid product ID' ] );
        }

        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            wp_send_json_error( [ 'message' => 'Product not found' ] );
        }

        $vendor_id = (int) get_post_field( 'post_author', $product_id );
        $vendor_name = '';

        if ( $vendor_id > 0 ) {
            $store_name = (string) get_user_meta( $vendor_id, 'ltms_store_name', true );
            if ( '' !== $store_name ) {
                $vendor_name = $store_name;
            } else {
                $vendor_user = get_userdata( $vendor_id );
                if ( $vendor_user ) {
                    $vendor_name = $vendor_user->display_name ?: $vendor_user->user_login;
                }
            }
        }

        if ( '' === $vendor_name ) {
            wp_send_json_error( [ 'message' => 'Vendor not found' ] );
        }

        $vendor_url = apply_filters( 'ltms_vendor_store_url', home_url( '/vendor/' . $vendor_id . '/' ), $vendor_id );

        wp_send_json_success( [
            'vendor_id'   => $vendor_id,
            'vendor_name' => $vendor_name,
            'vendor_url'  => esc_url_raw( $vendor_url ),
        ] );
    }

    /**
     * Renderiza el contenido del quick view.
     */
    private static function render_quick_view( \WC_Product $product ): void {
        $rating = $product->get_average_rating();
        $price = $product->get_price_html();
        ?>
        <div class="pv-quick-view">
            <div class="pv-quick-view__image">
                <?php echo $product->get_image( 'medium' ); ?>
            </div>
            <div class="pv-quick-view__info">
                <h3><?php echo esc_html( $product->get_name() ); ?></h3>
                <div class="pv-stars" data-rating="<?php echo esc_attr( $rating ); ?>">
                    <?php echo wc_get_rating_html( $rating ); ?>
                    <span>(<?php echo esc_html( $product->get_review_count() ); ?>)</span>
                </div>
                <div class="pv-quick-view__price"><?php echo $price; ?></div>
                <?php /* E2E-BUYER-QV-XSS-EXCERPT (2026-11-24): la short description la
                       controla el vendor y este HTML va a innerHTML del modal
                       (ltms-plaza-viva.js). Antes se imprimía cruda — strip + esc. */ ?>
                <p class="pv-quick-view__excerpt"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( (string) $product->get_short_description() ), 30 ) ); ?></p>
                <a href="<?php echo esc_url( $product->get_permalink() ); ?>" class="pv-btn pv-btn-primary">
                    <?php esc_html_e( 'Ver producto', 'ltms' ); ?>
                </a>
            </div>
        </div>
        <?php
    }

    /**
     * v2.9.202 — Inline PV patch: injects critical PV functions directly
     * in the HTML footer, bypassing SG Optimizer JS cache.
     * This ensures new functions are always available even if the
     * external JS file is cached with an older version.
     */
    public static function inject_pv_patch(): void {
        ?>
        <script id="ltms-pv-patch">
        (function(){
            if (!window.PV) window.PV = { version: '3.0.2' };

            // ALWAYS override functions (don't check if exists — the cached
            // external JS may have an OLD version with wrong selectors).
            PV.injectHeroHeadline = function() {
                if (!document.body.classList.contains('home')) return;
                if (document.querySelector('.ltms-hero-headline')) return;
                var hero = document.querySelector('.e-con') || document.querySelector('.e-flex') || document.querySelector('.elementor-section') || document.querySelector('[data-elementor-type]') || document.querySelector('main') || document.querySelector('.site-main');
                if (!hero) return;
                var h = document.createElement('div');
                h.className = 'ltms-hero-headline';
                h.innerHTML = '<h2 style="font-family:Albert Sans,sans-serif;font-size:clamp(24px,4vw,36px);font-weight:800;color:#fff;text-align:center;padding:12px 20px;background:linear-gradient(135deg,#E80001 0%,#B80001 100%);border-radius:14px;margin:0 auto;max-width:600px;box-shadow:0 4px 14px rgba(232,0,1,0.3);line-height:1.3;letter-spacing:-0.02em">Tu Marketplace de Confianza en Colombia</h2><p style="text-align:center;color:#565C66;font-size:14px;margin-top:8px;font-weight:500">Miles de productos de vendedores verificados · PSE · Nequi · Envío a todo el país</p>';
                hero.insertBefore(h, hero.firstChild);
            };

            PV.cleanShopPage = function() {
                if (!document.body.classList.contains('archive') && !document.body.classList.contains('post-type-archive-product') && !document.body.classList.contains('tax-product_cat')) return;
                var searches = document.querySelectorAll('.widget-area .woocommerce-product-search, .sidebar .woocommerce-product-search, .widget_product_search');
                for (var i = 0; i < searches.length; i++) {
                    var w = searches[i].closest('.widget');
                    if (w) w.style.display = 'none';
                    else searches[i].style.display = 'none';
                }
            };

            PV.enhancePriceDisplay = function() {
                if (!document.body.classList.contains('single-product')) return;
                // v2.9.211: Robust dedup — check both class AND data attribute.
                if (document.querySelector('.ltms-price-shipping-info, [data-ltms-shipping-info="1"]')) return;
                var price = document.querySelector('.single-product .price, .product .price, .price:not(.ltms-price-shipping-info)');
                if (!price) return;
                var info = document.createElement('div');
                info.className = 'ltms-price-shipping-info';
                info.setAttribute('data-ltms-shipping-info', '1');
                // PDP-HIERARCHY-001 FIX (2026-09-04): sin estilos inline apretados
                // (antes: font-size:13px;margin-top:4px; sin margin-bottom -> quedaba
                // pegado al precio y a la barra de stock sin jerarquia visual).
                // El estilo vive en ltms-plaza-viva.css (.ltms-price-shipping-info)
                // como pill de beneficio con margen inferior correcto.
                info.innerHTML = '<span class="ltms-price-shipping-info__icon">\uD83D\uDE9A</span><span class="ltms-price-shipping-info__text">Envío gratis incluido</span>';
                if (price.parentNode) price.parentNode.insertBefore(info, price.nextSibling);
            };

            PV.injectBuyNow = function() {
                var atc = document.querySelector('form.cart .single_add_to_cart_button, .elementor-add-to-cart .single_add_to_cart_button, button[name="add-to-cart"]');
                if (!atc) return;
                if (document.querySelector('.ltms-buy-now-btn')) return;
                var form = atc.closest('form.cart');
                var pid = '';
                if (form) { var hidden = form.querySelector('input[name="add-to-cart"]'); if (hidden) pid = hidden.value; }
                if (!pid && atc.name === 'add-to-cart') pid = atc.value;
                if (!pid) return;
                var checkoutUrl = (window.ltms_data && window.ltms_data.checkout_url) || '/checkout/';
                var bn = document.createElement('a');
                bn.href = checkoutUrl + '?buy_now=' + encodeURIComponent(pid);
                bn.className = 'ltms-buy-now-btn';
                bn.setAttribute('aria-label', 'Comprar ahora');
                bn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:middle;margin-right:6px"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z" stroke-linecap="round" stroke-linejoin="round"/></svg>Comprar ahora';
                if (atc.parentNode) atc.parentNode.insertBefore(bn, atc.nextSibling);
            };

            // v2.9.204 — Inject +/− buttons around quantity inputs on product page
            PV.injectQtySteppers = function() {
                if (!document.body.classList.contains('single-product')) return;
                var qtyInputs = document.querySelectorAll('form.cart .quantity input[type="number"], form.cart .qty, .quantity input.qty');
                for (var i = 0; i < qtyInputs.length; i++) {
                    var input = qtyInputs[i];
                    if (input.dataset.ltmsStepper) continue;
                    input.dataset.ltmsStepper = '1';

                    var wrapper = input.closest('.quantity');
                    if (!wrapper) {
                        wrapper = document.createElement('div');
                        wrapper.className = 'quantity ltms-qty-wrapper';
                        input.parentNode.insertBefore(wrapper, input);
                        wrapper.appendChild(input);
                    }

                    // Add wrapper class
                    wrapper.classList.add('ltms-qty-wrapper');
                    wrapper.style.cssText = 'display:inline-flex !important;align-items:center !important;border:2px solid #E5E7EB !important;border-radius:10px !important;overflow:hidden !important;height:48px !important';

                    // Minus button
                    var minus = document.createElement('button');
                    minus.type = 'button';
                    minus.className = 'ltms-qty-btn ltms-qty-minus';
                    minus.setAttribute('aria-label', 'Disminuir cantidad');
                    minus.style.cssText = 'width:44px;height:48px;border:none;background:#F6F5F8 !important;font-size:20px;font-weight:700;color:#565C66;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:background 0.15s';
                    minus.innerHTML = '\u2212';
                    minus.onmouseover = function() { this.style.background = '#E5E7EB'; };
                    minus.onmouseout = function() { this.style.background = '#F6F5F8'; };

                    // Plus button
                    var plus = document.createElement('button');
                    plus.type = 'button';
                    plus.className = 'ltms-qty-btn ltms-qty-plus';
                    plus.setAttribute('aria-label', 'Aumentar cantidad');
                    plus.style.cssText = 'width:44px;height:48px;border:none;background:#F6F5F8 !important;font-size:20px;font-weight:700;color:#565C66;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:background 0.15s';
                    plus.innerHTML = '+';
                    plus.onmouseover = function() { this.style.background = '#E5E7EB'; };
                    plus.onmouseout = function() { this.style.background = '#F6F5F8'; };

                    // Style input
                    input.style.cssText = 'border:none !important;text-align:center !important;width:56px !important;height:48px !important;font-size:16px !important;font-weight:600 !important;background:transparent !important;-moz-appearance:textfield !important;-webkit-appearance:none !important;box-shadow:none !important;outline:none !important;padding:0 4px !important';
                    input.setAttribute('readonly', 'readonly');

                    // Insert buttons
                    wrapper.insertBefore(minus, input);
                    if (input.nextSibling) {
                        wrapper.insertBefore(plus, input.nextSibling);
                    } else {
                        wrapper.appendChild(plus);
                    }

                    // Event handlers
                    var min = parseFloat(input.getAttribute('min')) || 1;
                    var max = parseFloat(input.getAttribute('max')) || 9999;
                    var step = parseFloat(input.getAttribute('step')) || 1;

                    function setVal(v) {
                        v = Math.max(min, Math.min(max, parseFloat(v) || min));
                        input.value = v;
                        minus.disabled = (v <= min);
                        plus.disabled = (v >= max);
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                    }

                    minus.onclick = function(e) { e.preventDefault(); setVal(parseFloat(input.value) - step); };
                    plus.onclick = function(e) { e.preventDefault(); setVal(parseFloat(input.value) + step); };
                    setVal(input.value);
                }
            };

            // v2.9.204 — Enhance cart page: add +/− buttons and remove buttons
            PV.enhanceCartPage = function() {
                var cartPage = document.body.classList.contains('woocommerce-cart') || document.body.classList.contains('woocommerce-checkout');
                if (!cartPage && !document.querySelector('table.cart, .cart-collaterals, .woocommerce-cart-form')) return;

                // Add +/− steppers to cart quantity inputs
                var cartQtys = document.querySelectorAll('input.qty, .product-quantity input[type="number"]');
                for (var i = 0; i < cartQtys.length; i++) {
                    var input = cartQtys[i];
                    if (input.dataset.ltmsStepper) continue;
                    input.dataset.ltmsStepper = '1';

                    var td = input.closest('td');
                    if (!td) continue;

                    var wrapper = document.createElement('div');
                    wrapper.className = 'ltms-qty-wrapper';
                    wrapper.style.cssText = 'display:inline-flex !important;align-items:center !important;border:2px solid #E5E7EB !important;border-radius:8px !important;overflow:hidden !important;height:40px !important';

                    var minus = document.createElement('button');
                    minus.type = 'button';
                    minus.style.cssText = 'width:36px;height:40px;border:none;background:#F6F5F8;font-size:18px;font-weight:700;color:#565C66;cursor:pointer';
                    minus.innerHTML = '\u2212';

                    var plus = document.createElement('button');
                    plus.type = 'button';
                    plus.style.cssText = 'width:36px;height:40px;border:none;background:#F6F5F8;font-size:18px;font-weight:700;color:#565C66;cursor:pointer';
                    plus.innerHTML = '+';

                    input.style.cssText = 'border:none !important;text-align:center !important;width:48px !important;height:40px !important;font-size:14px !important;font-weight:600 !important;background:transparent !important;-moz-appearance:textfield !important;-webkit-appearance:none !important;outline:none !important;padding:0 !important';

                    input.parentNode.insertBefore(wrapper, input);
                    wrapper.appendChild(minus);
                    wrapper.appendChild(input);
                    wrapper.appendChild(plus);

                    var min = parseFloat(input.getAttribute('min')) || 0;
                    var step = parseFloat(input.getAttribute('step')) || 1;

                    minus.onclick = function(e) {
                        e.preventDefault();
                        var v = Math.max(min, parseFloat(input.value) - step);
                        input.value = v;
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                        // Trigger update cart button if exists
                        var updateBtn = document.querySelector('[name="update_cart"]');
                        if (updateBtn) { updateBtn.disabled = false; updateBtn.click(); }
                    };
                    plus.onclick = function(e) {
                        e.preventDefault();
                        var v = parseFloat(input.value) + step;
                        input.value = v;
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                        var updateBtn = document.querySelector('[name="update_cart"]');
                        if (updateBtn) { updateBtn.disabled = false; updateBtn.click(); }
                    };
                }

                // Enhance remove buttons — make them more visible
                var removeBtns = document.querySelectorAll('.product-remove a.remove, td.product-remove a');
                for (var j = 0; j < removeBtns.length; j++) {
                    var rm = removeBtns[j];
                    rm.style.cssText = 'display:inline-flex !important;align-items:center !important;justify-content:center !important;width:32px !important;height:32px !important;border-radius:50% !important;background:#FEE2E2 !important;color:#DC2626 !important;font-size:16px !important;font-weight:700 !important;text-decoration:none !important;transition:all 0.15s !important';
                    rm.innerHTML = '\u00d7';
                    rm.title = 'Eliminar producto';
                    rm.onmouseover = function() { this.style.background = '#DC2626'; this.style.color = '#fff'; };
                    rm.onmouseout = function() { this.style.background = '#FEE2E2'; this.style.color = '#DC2626'; };
                }

                // Enhance add-to-cart buttons on homepage/shop (fly to cart)
                var shopAtcBtns = document.querySelectorAll('.product a.button, .product button.button, .product-type-simple a.ajax_add_to_cart');
                for (var k = 0; k < shopAtcBtns.length; k++) {
                    var btn = shopAtcBtns[k];
                    if (btn.dataset.ltmsEnhanced) continue;
                    btn.dataset.ltmsEnhanced = '1';
                    btn.style.cssText = 'display:block !important;width:100% !important;text-align:center !important;border-radius:8px !important;font-weight:600 !important;font-size:13px !important;padding:10px !important;margin-top:8px !important;background:#E80001 !important;color:#fff !important;border:none !important;transition:all 0.18s !important';
                    btn.onmouseover = function() { this.style.transform = 'translateY(-1px)'; this.style.boxShadow = '0 4px 12px rgba(232,0,1,0.25)'; };
                    btn.onmouseout = function() { this.style.transform = ''; this.style.boxShadow = ''; };
                }
            };

            // v2.9.211: Deduplicate "Productos relacionados" sections.
            // Both WC default hook and our explicit call may output them.
            // Also Elementor Theme Builder may add its own. Keep only the
            // FIRST one (which is our PV-styled section), hide the rest.
            PV.dedupRelatedProducts = function() {
                var sections = document.querySelectorAll('.related.products, .upsells.products, .pv-related');
                if (sections.length <= 1) return;
                // Keep the first one (our .pv-related if present, else first .related).
                var kept = null;
                // Prefer .pv-related (our PV-styled section)
                for (var i = 0; i < sections.length; i++) {
                    if (sections[i].classList.contains('pv-related')) { kept = sections[i]; break; }
                }
                if (!kept) kept = sections[0];
                // Hide all others
                for (var j = 0; j < sections.length; j++) {
                    if (sections[j] !== kept) sections[j].style.display = 'none';
                }
            };

            // v2.9.211: Enhance related product cards to match PV design system.
            // WC's default related products use ul.products > li.product markup,
            // which doesn't have PV card styling. Add CSS classes + fix image aspect.
            PV.enhanceRelatedCards = function() {
                var relatedProducts = document.querySelectorAll('.related.products ul.products > li.product, .pv-related ul.products > li.product');
                for (var i = 0; i < relatedProducts.length; i++) {
                    var card = relatedProducts[i];
                    if (card.dataset.ltmsEnhanced) continue;
                    card.dataset.ltmsEnhanced = '1';

                    // Match PV card aesthetic
                    card.style.cssText = 'position:relative;display:flex;flex-direction:column;background:#fff;border:1px solid #E7E5EC;border-radius:14px;overflow:hidden;box-shadow:0 2px 6px rgba(0,0,0,0.06);transition:transform .25s,box-shadow .25s,border-color .25s;break-inside:avoid';

                    // Image: use object-fit:contain (no crop), square aspect
                    var img = card.querySelector('img');
                    if (img) {
                        var imgWrap = img.parentNode;
                        if (imgWrap) {
                            imgWrap.style.cssText = 'position:relative;aspect-ratio:1/1;background:#F8F7FA;overflow:hidden;display:flex;align-items:center;justify-content:center;padding:12px';
                        }
                        img.style.cssText = 'width:100%;height:100%;object-fit:contain;transition:transform .4s cubic-bezier(.4,0,.2,1)';
                    }

                    // Card body (title, price)
                    var body = card.querySelector('.woocommerce-loop-product__title, h2');
                    if (body) {
                        body.style.cssText = 'font-family:Albert Sans,sans-serif;font-size:14px;font-weight:600;color:#1A1F2E;line-height:1.4;margin:10px 14px 4px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:38px';
                    }

                    // Price
                    var price = card.querySelector('.price');
                    if (price) {
                        price.style.cssText = 'font-family:Albert Sans,sans-serif;font-size:17px;font-weight:700;color:#1A1F2E;margin:4px 14px 12px;display:flex;align-items:baseline;gap:6px;flex-wrap:wrap';
                        var oldPrice = price.querySelector('del');
                        if (oldPrice) oldPrice.style.cssText = 'font-size:13px;color:#9CA3AF;text-decoration:line-through;font-weight:500';
                        var newPrice = price.querySelector('ins');
                        if (newPrice) newPrice.style.cssText = 'text-decoration:none;color:#0BA37F;font-weight:700';
                    }

                    // Button
                    var btn = card.querySelector('.button, .added_to_cart');
                    if (btn) {
                        btn.style.cssText = 'display:block;width:calc(100% - 24px);margin:0 12px 12px;padding:10px;border-radius:8px;font-size:13px;font-weight:600;text-align:center;background:#E80001;color:#fff;border:none;transition:all .18s';
                        btn.onmouseover = function() { this.style.transform = 'translateY(-1px)'; this.style.boxShadow = '0 4px 12px rgba(232,0,1,0.25)'; };
                        btn.onmouseout = function() { this.style.transform = ''; this.style.boxShadow = ''; };
                    }

                    // Hover lift on card
                    card.addEventListener('mouseenter', function() {
                        this.style.transform = 'translateY(-4px)';
                        this.style.boxShadow = '0 8px 24px rgba(0,0,0,0.10)';
                        this.style.borderColor = '#E80001';
                        var imgInner = this.querySelector('img');
                        if (imgInner) imgInner.style.transform = 'scale(1.06)';
                    });
                    card.addEventListener('mouseleave', function() {
                        this.style.transform = '';
                        this.style.boxShadow = '0 2px 6px rgba(0,0,0,0.06)';
                        this.style.borderColor = '#E7E5EC';
                        var imgInner = this.querySelector('img');
                        if (imgInner) imgInner.style.transform = '';
                    });
                }

                // Ensure the grid uses consistent columns
                var grids = document.querySelectorAll('.related.products ul.products, .pv-related ul.products');
                for (var k = 0; k < grids.length; k++) {
                    grids[k].style.cssText = 'display:grid !important;grid-template-columns:repeat(auto-fill,minmax(180px,1fr)) !important;gap:16px !important;list-style:none !important;padding:0 !important;margin:0 !important';
                }
            };

            // Execute all functions with delay for Elementor rendering
            setTimeout(function() {
                if (PV.injectHeroHeadline) PV.injectHeroHeadline();
                if (PV.cleanShopPage) PV.cleanShopPage();
                if (PV.enhancePriceDisplay) PV.enhancePriceDisplay();
                if (PV.injectBuyNow) PV.injectBuyNow();
                if (PV.injectQtySteppers) PV.injectQtySteppers();
                if (PV.enhanceCartPage) PV.enhanceCartPage();
                if (PV.dedupRelatedProducts) PV.dedupRelatedProducts();
                if (PV.enhanceRelatedCards) PV.enhanceRelatedCards();
            }, 500);
            // Re-run dedup + enhance after 2s for late-loading Elementor widgets
            setTimeout(function() {
                if (PV.dedupRelatedProducts) PV.dedupRelatedProducts();
                if (PV.enhanceRelatedCards) PV.enhanceRelatedCards();
            }, 2000);
        })();
        </script>
        <?php
    }

    /**
     * Resuelve la URL de una página de servicio por su key en la opción
     * ltms_installed_pages (fuente de verdad de las páginas reales), con
     * fallback a la URL de emergencia si no hay página registrada.
     *
     * SERVICE-PAGES-PQRS-2026-10-24: la sección "Legal" de la home enlazaba
     * a slugs que no existen (/terminos, /privacidad, /cookies,
     * /habeas-data → 404) y el canal PQRS no tenía entrada visible. Los
     * templates (home.php, help-center.php) usan este método para enlazar
     * a las páginas REALES (ltms-terms, ltms-privacy, ltms-cookies,
     * ltms-habeas-data, ltms-pqrs), registradas por
     * deploy/ltms-publish-service-pages-2026-10-24.php.
     *
     * @param string $key      Key en ltms_installed_pages (ej. ltms-terms).
     * @param string $fallback URL de emergencia si no hay página registrada.
     * @return string URL resuelta.
     */
    public static function service_page_url( string $key, string $fallback ): string {
        $installed = get_option( 'ltms_installed_pages', array() );
        $page_id   = ( is_array( $installed ) && ! empty( $installed[ $key ] ) ) ? (int) $installed[ $key ] : 0;
        if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
            $permalink = get_permalink( $page_id );
            if ( $permalink && ! is_wp_error( $permalink ) ) {
                return $permalink;
            }
        }
        return $fallback;
    }

    /**
     * Detecta si es la página de tracking de orden.
     */
    private static function is_order_tracking_page(): bool {
        // DEAD-CODE FIX (2026-09-10): la condición get_query_var('ltms_page')
        // era inalcanzable (query var nunca registrado). Solo is_page() resuelve.
        return is_page( 'seguimiento' ) || is_page( 'tracking' );
    }

    /**
     * Detecta si es la página de ayuda/soporte.
     */
    private static function is_help_page(): bool {
        // DEAD-CODE FIX (2026-09-10): la condición get_query_var('ltms_page')
        // era inalcanzable (query var nunca registrado). Solo is_page() resuelve.
        return is_page( 'ayuda' ) || is_page( 'help' );
    }
}

// Inicializar.
LTMS_Native_Templates::init();
