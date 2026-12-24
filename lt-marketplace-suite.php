<?php
/**
 * Plugin Name:       LT Marketplace Suite (LTMS)
 * Plugin URI:        https://ltmarketplace.co
 * Description:       Plataforma Enterprise Multi-Vendor para WooCommerce. Marketplace, MLM, Fintech, Insurtech, Logística y Cumplimiento Fiscal para Colombia y México.
 * Version:           2.9.455
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            LT Marketplace Team
 * Author URI:        https://ltmarketplace.co
 * License:           Proprietary
 * License URI:       https://ltmarketplace.co/eula
 * Text Domain:       ltms
 * Domain Path:       /languages
 * WC requires at least: 7.0
 * WC tested up to:      8.9
 * Requires Plugins:     woocommerce
 *
 * @package LTMS
 * @version 2.9.455
 */

// DR2-P1-13: legacy ltms-boot-patch.php eliminado del arranque; no auto-escritura de código.

// SEGURIDAD: Bloqueo de acceso directo (Abortamos si no es WP)
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Guard: prevenir carga doble si hay dos copias del plugin activas simultáneamente.
// Sin este guard, PHP lanza "Cannot redeclare function ltms_run()" — error crítico.
if ( defined( 'LTMS_LOADED' ) ) {
    return;
}
define( 'LTMS_LOADED', true );

// CONSTANTES GLOBALES DEL PLUGIN
// CHECKOUT-CTA-VISIBLE (2026-09-14): bump a 2.9.380 para forzar cache-busting
// de assets (CSS/JS) tras el fix del checkout y el split del monolito UX.
// CICLO33-P1-CACHEBUST (2026-09-22): bump a 2.9.390. Los fixes de CSS mobile
// (460c9c14 MOB-001 + 337d5faf envios/booking) NO bumpearon version — los
// visitantes recurrentes con ltms-dashboard.css?ver=2.9.389 cacheado recibian
// el CSS viejo. Bump fuerza cache-busting en todos los assets con LTMS_VERSION.
// CICLO33-P1-BOOKING-FILTERS + SS-TABLES + MINICART-WIDTH (2026-09-22): bump a
// 2.9.391 — fixes responsive del operador (reservas/fletes + minicart).
// HOME-SLIDER-MOBILE-CSS-FIX (2026-09-24): bump a 2.9.393 — breakpoint móvil del
// Home Slider responsivo a la imagen (aspect-ratio auto + img height:auto).
// POSGOLD-RECALC (2026-09-25): bump a 2.9.394 — recálculo masivo de precios
// PosGold desde el costo persistido + cache-busting del JS del panel.
// P2-HS-AUTOPLAY (2026-09-25): bump a 2.9.395 — autoplay editable desde la UI
// admin del Home Slider (input + save JS + update_option) + cache-busting.
// POSGOLD-RULES-PARITY (2026-09-26): bump a 2.9.396 — reglas PosGold idénticas
// a VTEX (transporte/publicidad monto fijo COP/MXN, comisión Lo Tengo 12) +
// cache-busting del JS del panel.
// HOME-WIRING/REDESIGN (2026-10-01): bump a 2.9.405 — home nativa Plaza Viva
// (wiring + rediseño por secciones: header Amazon, barra categorías, hero
// banners, trust, productos, vende con nosotros, footer) + cache-busting
// CSS/JS de la home (plaza-viva, homepage-fixes, live search).
// HOME-REDESIGN-007 (2026-10-01): bump a 2.9.406 — popups excluidos de la
// home nativa (newsletter del módulo ux-enhancements + prompt push del
// Sales Booster, confirmado por el operador) + cache-busting del JS.
// HOME-REDESIGN-007b (2026-10-02): bump a 2.9.407 — guard del newsletter en
// ltms-ux-storefront.js (la copia del módulo que SÍ corre en la home) y bar
// del traffic-booster excluido; cache-busting del JS.
// HOME-UX3 (2026-10-02): bump a 2.9.410 — ronda de hallazgos post-UX2 del
// operador: (a) wishlist end-to-end reparado (el corazón persistía pero NO
// restauraba estado inicial al recargar — el legacy que se suprimió era el
// único que consultaba is_in_wishlist; el badge del header nunca se movía —
// el filtro ltms_wishlist_count no tenía implementación y el evento
// wishlist-toggle se disparaba "que nadie escucha"; y la página /favoritos
// enlazada era un 404 — creada ahora con el shortcode [ltms_wishlist]);
// (b) imágenes del footer restauradas (pagos incl. OpenPay, Fundación
// Cardioinfantil LaCardio, CCC y CCCE — los assets reales del footer del
// tema) en reemplazo de los badges de texto inventados; (c) título
// DUPLICADO en la card (el h2 core de WC se colaba: el template suprimía
// rating/price/ATC pero olvidaba woocommerce_template_loop_product_title)
// + especificidad del h3 del título bumpada contra el kit de Elementor que
// lo pisaba a 20px/700 (design: 14.5px/600). Cache-busting JS+CSS.
// HOME-UX4-001 (2026-10-03): bump a 2.9.411 — visibilidad de la barra de
// categorías de la home (el operador reportó que la sección no se percibe):
// head con título "Explora por categorías" + "Ver todas" arriba, contenedor
// --pv-maxw (antes edge-to-edge con la primera card pegada al borde del
// viewport), cards tintadas --primary-50/--primary-100 con hover que invierte
// a blanco (las blancas no se distinguían del fondo), tipografía 12.5px/700
// e ícono 28px. CSS inline de la home — purga de page cache en el deploy.
// HOME-CATBAR-2026 (2026-10-15): bump 2.9.413 → 2.9.414 — cache-busting del
// CSS inline de la home (grid categorías minmax 3-col, banner natural, chips
// fila única), plaza-viva.js regenerado (initChipsFade) y assets nuevos de la
// barra global de categorías (ltms-catbar.css/js).
// UIUX-BATCH-2026-10-25b: bump 2.9.431 → 2.9.432 — corrección del lote: hero
// de fallback del home eliminado (el bloque que el operador veía), label de
// cuenta visible en 768-1279px, form.cart con todos sus hijos organizados,
// addons "+Añadir" llevan al carrito, upsells del minicart con tamaño
// anterior + pill de agregar.
// TAIWAN-MIRROR-2026-11-10: bump 2.9.434 → 2.9.435 — TM-7 conciliación de lo
// publicado: el producto publicado que desaparece de PosGold (ausente) o se
// desactiva (Activo=false) se oculta vía stock 0 + visibility gate; ≥50% de
// ausencias aborta la sync sin ocultar nada (Taiwan: "aborta SIN tocar lo
// publicado"); respuesta vacía con catálogo publicado aborta. VTEX: solo
// 'ausente' (sin 'desactivado' — IsAvailable es disponibilidad).
// KACHE-CATALOG-2026-12-07: bump 2.9.440 → 2.9.441 — categoría fallback,
// vitrina del home y enlace de tienda para el catálogo propio Dropi/KACHÉ.
// KACHE-AI-2026-12-07: bump 2.9.441 → 2.9.442 — enriquecimiento cloud con
// OpenRouter Nemotron free, taxonomía controlada y piloto de 3 productos.
// KACHE-AI-TITLE-CASE: bump 2.9.442 → 2.9.443 — inicial natural en títulos IA.
// KACHE-VENDOR-CAT-LIVE: bump 2.9.443 → 2.9.444 — refresco AJAX de categorías.
// SUPPORT-WHATSAPP-2026-12-08: bump 2.9.444 → 2.9.445 — número real de soporte.
// FOOTER-CARDIO-2026-12-08: bump 2.9.445 → 2.9.446 — logo correcto del footer.
// KACHE-CAT-SPLIT-2026-12-08: bump 2.9.446 → 2.9.447 — separa auto/ferretería.
// VENDOR-CAT-SCOPE-2026-12-08: bump 2.9.447 → 2.9.448 — filtra por vendedor.
// REG-FRICTION-2026-12-08: bump 2.9.448 → 2.9.449 — avisos y acceso confiables.
// PUBLIC-UX-POLISH-2026-12-09: bump 2.9.449 → 2.9.450 — jerarquía responsive,
// categorías públicas limpias, banner vendedor resiliente y registro de marca.
// PUBLIC-UX-POLISH-2026-12-09b: bump 2.9.450 → 2.9.451 — mismo guard en el
// desplegable de categorías del header compartido (re-auditoría live).
// PUBLIC-UX-POLISH-2026-12-09c: bump 2.9.451 → 2.9.452 — contraste AA del
// nombre/contador del vendedor sobre banner y fallback rojo (captura live).
// DROPI-CRON-META + PRIVACY-SCHEMA-2026-12-09: bump 2.9.452 → 2.9.453 —
// repara refresh Dropi y alinea retención/borrado/exportación al esquema real.
// RETENTION-LOG-SWEPT-AT-2026-12-09: bump 2.9.453 → 2.9.454 — migra el log
// legacy con backfill desde created_at, default e índice de swept_at.
// UIQA-FIX-001/002: bump 2.9.454 → 2.9.455 — accesibilidad pública (H1, landmarks,
// jerarquía de encabezados, labels, tracking, sitemap/SEO, estado vacío y cookies).
define( 'LTMS_VERSION', '2.9.455' );


define( 'LTMS_DB_VERSION',       '2.0.0' );
define( 'LTMS_MIN_PHP',          '8.1' );
define( 'LTMS_MIN_WP',           '6.0' );
define( 'LTMS_MIN_WC',           '7.0' );
define( 'LTMS_PLUGIN_FILE',      __FILE__ );
define( 'LTMS_PLUGIN_DIR',       plugin_dir_path( __FILE__ ) );
define( 'LTMS_PLUGIN_URL',       plugin_dir_url( __FILE__ ) );
define( 'LTMS_PLUGIN_BASENAME',  plugin_basename( __FILE__ ) );
define( 'LTMS_INCLUDES_DIR',     LTMS_PLUGIN_DIR . 'includes/' );
define( 'LTMS_ASSETS_URL',       LTMS_PLUGIN_URL . 'assets/' );
define( 'LTMS_ASSETS_DIR',       LTMS_PLUGIN_DIR . 'assets/' ); // v2.9.99: needed for file_exists checks in get_suffix()
define( 'LTMS_TEMPLATES_DIR',    LTMS_PLUGIN_DIR . 'templates/' );
define( 'LTMS_LANGUAGES_DIR',    LTMS_PLUGIN_DIR . 'languages/' );
define( 'LTMS_LOG_DIR',          WP_CONTENT_DIR . '/uploads/ltms-logs/' );
define( 'LTMS_VAULT_DIR',        WP_CONTENT_DIR . '/uploads/ltms-secure-vault/' );

// Tabla prefixes (usamos constantes para facilitar búsquedas en código)
define( 'LTMS_TABLE_PREFIX',     'lt_' );

// PERM-1 (Task 57-E): File editor policy.
// LT Marketplace Suite does NOT define `DISALLOW_FILE_EDIT` or
// `DISALLOW_FILE_MODS` — the administrator can edit plugin/theme files
// via the WordPress admin editor (Appearance > Theme File Editor,
// Plugins > Plugin File Editor) by default.
//
// If your wp-config.php defines these constants as `true` and you want
// to use the admin editor, comment them out or set them to `false`:
//   // define( 'DISALLOW_FILE_EDIT', true );
//   // define( 'DISALLOW_FILE_MODS', true );
//
// Recommended file permissions for the plugin's folders so the web
// server AND the admin can read+write (admin edits via the editor
// require write access on the PHP files being edited):
//   Directories: 0755 (rwxr-xr-x)
//   PHP/CSS/JS:  0644 (rw-r--r--)
//   Generated files (logs, contracts): 0664 (rw-rw-r--)
// The activator enforces these on the directories it creates.

// Entorno de ejecución (puede sobreescribirse en wp-config.php)
if ( ! defined( 'LTMS_ENVIRONMENT' ) ) {
    define( 'LTMS_ENVIRONMENT', 'production' ); // 'production' | 'staging' | 'development'
}

// País de operación primaria (puede sobreescribirse en wp-config.php)
if ( ! defined( 'LTMS_COUNTRY' ) ) {
    define( 'LTMS_COUNTRY', 'CO' ); // 'CO' (Colombia) | 'MX' (México)
}

// Cifrado AES-256: Salt secundaria (la primaria viene de wp-config.php via LTMS_ENCRYPTION_KEY)
if ( ! defined( 'LTMS_CIPHER_ALGO' ) ) {
    define( 'LTMS_CIPHER_ALGO', 'aes-256-cbc' );
}

// v2.9.99: AJAX FRONTEND BYPASS — evita SiteGround anti-bot en /wp-admin/
// SiteGround bloquea /wp-admin/admin-ajax.php con 403 cuando la request
// viene de un browser UA (anti-bot protection). Esto rompe TODO el panel
// del vendedor. La solución es rutear las llamadas AJAX a través del
// frontend (index.php) en lugar de wp-admin/admin-ajax.php.
//
// En lugar de POST a /wp-admin/admin-ajax.php, el JS hace POST a
// /?ltms_ajax=1 que va a index.php (frontend) y es procesado en 'init'.
// Esto bypasa completamente el bloqueo de SiteGround.

if ( ! function_exists( 'ltms_ajax_url' ) ) {
    /**
     * Devuelve la URL de AJAX del frontend (bypass de wp-admin/admin-ajax.php).
     * Usa home_url('/?ltms_ajax=1') en lugar de admin_url('admin-ajax.php')
     * para evitar el bloqueo anti-bot de SiteGround en /wp-admin/.
     *
     * @return string
     */
    function ltms_ajax_url(): string {
        return home_url( '/?ltms_ajax=1' );
    }
}

// PANEL-E2E-007 (P1) FIX: helper de asset con sufijo .min desacoplado de
// LTMS_ENVIRONMENT. Antes, la mayoría de los views hardcodeaban
// LTMS_ASSETS_URL . 'js/ltms-XXX.js' (sin minificar) y solo enqueue_ux_enhancements
// miraba el flag de entorno — si producción corre con LTMS_ENVIRONMENT != 'production'
// (caso real: 'staging' en wp-config), el panel servía ~1.4MB de JS no-min, abriendo
// la ventana a los fallos de red "net::ERR_NETWORK_IO_SUSPENDED" que dejan submenús
// sin datos. Ahora el sufijo .min se decide por SCRIPT_DEBUG (estándar WP) + existencia
// real del archivo, sin importar el entorno de pago.
if ( ! function_exists( 'ltms_asset_url' ) ) {
    /**
     * Devuelve la URL de un asset JS de LTMS aplicando el sufijo .min en producción
     * (SCRIPT_DEBUG off) si el archivo .min existe.
     *
     * @param string $relative_base Ruta relativa SIN extensión (ej: 'js/ltms-wallet').
     * @return string URL completa con .min o sin él.
     */
    function ltms_asset_url( string $relative_base ): string {
        if ( ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ) {
            $min_path = LTMS_PLUGIN_DIR . 'assets/' . $relative_base . '.min.js';
            if ( file_exists( $min_path ) ) {
                return LTMS_ASSETS_URL . $relative_base . '.min.js';
            }
        }
        return LTMS_ASSETS_URL . $relative_base . '.js';
    }
}

// Handler que procesa las requests AJAX del frontend.
// Se ejecuta en 'wp_loaded' (DESPUÉS de que WordPress procese auth,
// cookies, y todos los handlers wp_ajax_* se registren).
add_action( 'wp_loaded', function() {
    // Solo procesar si es una request ltms_ajax.
    if ( ! isset( $_REQUEST['ltms_ajax'] ) ) {
        return;
    }

    // Simular el entorno de admin-ajax.php.
    if ( ! defined( 'DOING_AJAX' ) ) {
        define( 'DOING_AJAX', true );
    }

    // WordPress usa este header para identificar requests AJAX.
    if ( ! isset( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) {
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }

    $action = sanitize_key( $_REQUEST['action'] ?? '' );

    if ( ! $action ) {
        wp_die( '0' );
    }

    // Verificar que el handler esté registrado antes de dispararlo.
    $hook_name = "wp_ajax_{$action}";
    if ( ! has_action( $hook_name ) ) {
        wp_send_json_error( [ 'message' => "Unknown action: {$action}" ], 400 );
    }

    // Disparar el mismo hook que admin-ajax.php dispararía.
    do_action( $hook_name );

    // Si el handler no hizo wp_die/wp_send_json, morir con 0.
    wp_die( '0' );
} );

// v2.9.99: Filtro para que admin_url('admin-ajax.php') devuelva la URL del
// frontend cuando se use en contexto frontend. Esto permite que TODAS las
// llamadas existentes admin_url('admin-ajax.php') en localize_script se
// redirijan automáticamente al bypass del frontend.
// IMPORTANTE: Solo se aplica cuando NO estamos en admin real (is_admin() = false)
// y NO estamos procesando un AJAX real (para no romper handlers internos).
add_filter( 'admin_url', function( $url, $path, $blog_id ) {
    // Solo interceptar admin-ajax.php.
    if ( $path !== 'admin-ajax.php' ) {
        return $url;
    }
    // No interceptar si estamos en admin real.
    if ( is_admin() ) {
        return $url;
    }
    // v2.9.102 FIX: remover check DOING_AJAX — interfiere con localize_script
    // porque DOING_AJAX se define en init priority 100, ANTES de wp_enqueue_scripts.
    // Esto hacía que el filtro NO redirigiera a ltms_ajax_url, y el JS recibía
    // la URL original /wp-admin/admin-ajax.php (que SiteGround bloquea con 403).
    // El bypass handler no llama admin_url(), así que no hay riesgo de recursión.
    // No interceptar si estamos haciendo cron o CLI.
    if ( defined( 'DOING_CRON' ) || defined( 'WP_CLI' ) ) {
        return $url;
    }
    // En contexto frontend, devolver la URL del bypass.
    return ltms_ajax_url();
}, 10, 3 );

// CAPTURA DE ERRORES FATALES — Diagnóstico sin email
// Registrado lo antes posible para capturar cualquier fatal PHP.
// El resultado se muestra en la siguiente carga de wp-admin.
register_shutdown_function( static function() {
    $error = error_get_last();
    if ( ! $error ) {
        return;
    }
    $fatal_types = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ];
    if ( ! in_array( $error['type'], $fatal_types, true ) ) {
        return;
    }
    $content = sprintf(
        "[%s] %s\nArchivo: %s línea %d\n",
        gmdate( 'Y-m-d H:i:s' ),
        $error['message'],
        $error['file'],
        (int) $error['line']
    );
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    file_put_contents( __DIR__ . '/ltms-fatal-debug.txt', $content, LOCK_EX );
} );

// VERIFICACIÓN DE COMPATIBILIDAD PRE-ARRANQUE
/**
 * Verifica los requisitos mínimos antes de arrancar el plugin.
 * Si no se cumplen, muestra un aviso admin y NO carga el plugin.
 */
function ltms_check_requirements(): bool {
    if ( version_compare( PHP_VERSION, LTMS_MIN_PHP, '<' ) ) {
        add_action( 'admin_notices', function() {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                sprintf(
                    /* translators: 1: PHP version required, 2: current PHP version */
                    esc_html__( 'LT Marketplace Suite requiere PHP %1$s o superior. Versión actual: %2$s. Por favor, actualiza PHP.', 'ltms' ),
                    esc_html( LTMS_MIN_PHP ),
                    esc_html( PHP_VERSION )
                )
            );
        });
        return false;
    }

    if ( ! function_exists( 'WC' ) ) {
        add_action( 'admin_notices', function() {
            echo '<div class="notice notice-error"><p>' .
                 esc_html__( 'LT Marketplace Suite requiere WooCommerce activo para funcionar.', 'ltms' ) .
                 '</p></div>';
        });
        return false;
    }

    return true;
}

// AUTOLOADER PSR-4 (Composer + Fallback Manual)
/**
 * Carga el autoloader de Composer si existe.
 * Si no, usa un autoloader manual como fallback de emergencia.
 */
function ltms_load_autoloader(): void {
    $composer_autoload = LTMS_PLUGIN_DIR . 'vendor/autoload.php';

    if ( file_exists( $composer_autoload ) ) {
        require_once $composer_autoload;
        // No retornar — Composer maneja vendor packages pero su classmap NO incluye
        // las clases LTMS_* (nombres con guion-bajo, sin namespace PSR-4).
        // El fallback SPL a continuación cubre todas las clases LTMS_*.
    }

    // Fallback: cargar traits e interfaces de forma eager antes del autoloader.
    // El autoloader SPL solo maneja clases; los traits/interfaces tienen prefijo
    // 'trait-' o 'interface-' y no se encuentran con la convención 'class-*'.
    // Sin estas cargas tempranas, cualquier clase que use LTMS_Logger_Aware
    // provoca un fatal en boot() que queda silenciado en producción.
    $eager_files = [
        LTMS_INCLUDES_DIR . 'core/traits/trait-ltms-logger-aware.php',
        LTMS_INCLUDES_DIR . 'core/traits/trait-ltms-singleton.php',
        LTMS_INCLUDES_DIR . 'core/interfaces/interface-ltms-api-client.php',
        LTMS_INCLUDES_DIR . 'core/interfaces/interface-ltms-tax-strategy.php',
    ];
    foreach ( $eager_files as $file ) {
        if ( file_exists( $file ) ) {
            require_once $file;
        }
    }

    // Eager load de gateways (archivos que no siguen convención de nombre)
    foreach ( [
        'api/gateways/class-ltms-api-gateways.php',
        'api/gateways/class-ltms-api-gateway-openpay-mx.php',
    ] as $_ltms_gw_file ) {
        $_ltms_gw_path = LTMS_INCLUDES_DIR . $_ltms_gw_file;
        if ( file_exists( $_ltms_gw_path ) ) {
            require_once $_ltms_gw_path;
        }
    }
    unset( $_ltms_gw_file, $_ltms_gw_path );

    // Fallback: Autoloader manual basado en convención de nombres LTMS_*
    spl_autoload_register( function( string $class_name ): void {
        // Solo procesar clases LTMS_*
        if ( strpos( $class_name, 'LTMS_' ) !== 0 ) {
            return;
        }

        // Convertir nombre de clase a ruta de archivo:
        // LTMS_Core_Security => includes/core/class-ltms-core-security.php
        $class_file = strtolower( str_replace( '_', '-', $class_name ) );
        $parts      = explode( '-', $class_file );
        $filename   = 'class-' . $class_file . '.php';

        // ── Clases de 2 partes (ej: LTMS_Admin, LTMS_Roles, LTMS_Utils) ──
        // El guard original `count >= 3` las excluía silenciosamente, causando
        // que add_menu_page nunca se registrara sin Composer instalado.
        if ( count( $parts ) === 2 ) {
            $subdir   = $parts[1];

            // Ruta estándar: includes/{subdir}/class-ltms-{subdir}.php
            // Cubre: LTMS_Admin → admin/, LTMS_Roles → roles/
            $filepath = LTMS_INCLUDES_DIR . $subdir . '/' . $filename;
            if ( file_exists( $filepath ) ) {
                require_once $filepath;
                return;
            }

            // Rutas no estándar: clases cuyo directorio no coincide con su nombre
            $two_part_exceptions = [
                'ltms-wallet'     => 'business/class-ltms-wallet.php',
                'ltms-utils'      => 'core/utils/class-ltms-utils.php',
                'ltms-activator'  => 'core/services/class-ltms-activator.php',
                'ltms-deactivator'=> 'core/services/class-ltms-deactivator.php',
                'ltms-vendor-cleanup' => 'core/services/class-ltms-vendor-cleanup.php',
                'ltms-config'     => 'core/class-ltms-config.php',
                'ltms-kernel'     => 'core/class-ltms-kernel.php',
                'ltms-logger'     => 'core/class-ltms-logger.php',
                'ltms-security'   => 'core/class-ltms-security.php',
                'ltms-firewall'   => 'core/class-ltms-firewall.php',
                'ltms-affiliates'   => 'business/class-ltms-affiliates.php',
                'ltms-google-oauth' => 'frontend/class-ltms-google-oauth.php',
            ];

            if ( isset( $two_part_exceptions[ $class_file ] ) ) {
                $filepath = LTMS_INCLUDES_DIR . $two_part_exceptions[ $class_file ];
                if ( file_exists( $filepath ) ) {
                    require_once $filepath;
                }
            }

            return; // Clase de 2 partes procesada (encontrada o no)
        }

        // ── Clases de 3+ partes (ej: LTMS_Core_Security, LTMS_Admin_Settings) ──
        // Detectar subdirectorio (segundo segmento después de "ltms")
        // Ej: ltms-core-security => includes/core/class-ltms-core-security.php
        // Ej: ltms-api-siigo     => includes/api/class-ltms-api-siigo.php
        if ( count( $parts ) >= 3 ) {
            $subdir   = $parts[1]; // core, api, business, admin, frontend, roles
            $filepath = LTMS_INCLUDES_DIR . $subdir . '/' . $filename;

            if ( file_exists( $filepath ) ) {
                require_once $filepath;
                return;
            }

            // Buscar en subdirectorios de segundo nivel
            $subdirs_map = [
                'core'     => [ 'adapters', 'commands', 'dto', 'interfaces', 'migrations', 'repositories', 'services', 'traits', 'utils', 'value-objects' ],
                'api'      => [ 'builders', 'factories', 'gateways', 'payloads', 'webhooks' ],
                'business' => [ 'events', 'listeners', 'strategies' ],
                'frontend' => [ 'data', 'views', 'views/vendor-parts' ],
                'admin'    => [ 'views' ],
                'shipping' => [],
                'gateway'  => [],
                'booking'  => [ 'policies', 'seasons', 'handlers' ],
                'wc-types' => [],
            ];

            if ( isset( $subdirs_map[ $subdir ] ) ) {
                foreach ( $subdirs_map[ $subdir ] as $deep_dir ) {
                    $filepath = LTMS_INCLUDES_DIR . $subdir . '/' . $deep_dir . '/' . $filename;
                    if ( file_exists( $filepath ) ) {
                        require_once $filepath;
                        return;
                    }
                }
            }

            // ── Excepciones 3+ partes ────────────────────────────────────────
            // Clases cuyo archivo OMITE el subpaquete en el nombre:
            // LTMS_Core_Kernel → class-ltms-kernel.php (no class-ltms-core-kernel.php)
            // Sin este mapa el Kernel nunca se carga → cero menús en wp-admin.
            $exceptions_npart = [
                // Core — archivo no incluye 'core-' en el nombre
                'ltms-core-kernel'              => 'core/class-ltms-kernel.php',
                'ltms-core-config'              => 'core/class-ltms-config.php',
                'ltms-core-logger'              => 'core/class-ltms-logger.php',
                'ltms-core-security'            => 'core/class-ltms-security.php',
                // Frontend — Google OAuth vive en frontend/ con nombre que incluye 'google-'
                'ltms-google-oauth'             => 'frontend/class-ltms-google-oauth.php',
                // Business — generador dinámico de PDF (DOMPDF)
                'ltms-contract-pdf-generator'   => 'business/class-ltms-contract-pdf-generator.php',
                'ltms-core-firewall'            => 'core/class-ltms-firewall.php',
                'ltms-core-activator'           => 'core/services/class-ltms-activator.php',
                'ltms-core-deactivator'         => 'core/services/class-ltms-deactivator.php',
                // Business — archivo no incluye 'business-'
                'ltms-business-wallet'          => 'business/class-ltms-wallet.php',
                // F-05: Depósitos manuales (PSE/Nequi/Transferencia)
                'ltms-deposit'                          => 'business/class-ltms-deposit.php',
                'ltms-admin-deposits'                   => 'admin/class-ltms-admin-deposits.php',
                'ltms-frontend-deposit-handler'         => 'frontend/class-ltms-frontend-deposit-handler.php',
                'ltms-business-order-split'     => 'business/class-ltms-order-split.php',
                // Business — subdir derivado de la clase no existe; archivo en business/
                'ltms-commission-strategy'          => 'business/class-ltms-commission-strategy.php',
                'ltms-business-commission-strategy' => 'business/class-ltms-commission-strategy.php',
                'ltms-tax-engine'               => 'business/class-ltms-tax-engine.php',
                'ltms-referral-tree'            => 'business/class-ltms-referral-tree.php',
                'ltms-payout-scheduler'         => 'business/class-ltms-payout-scheduler.php',
                'ltms-retention-cron'           => 'core/class-ltms-retention-cron.php',
                'ltms-gdpr-eraser'              => 'core/class-ltms-gdpr-eraser.php',
                'ltms-forensic-log'             => 'core/class-ltms-forensic-log.php',
                'ltms-auditor-export'           => 'admin/class-ltms-auditor-export.php',
                'ltms-auditor-panel'            => 'admin/class-ltms-auditor-panel.php',
                'ltms-payment-orchestrator'     => 'business/class-ltms-payment-orchestrator.php',
                'ltms-media-guard'              => 'business/class-ltms-media-guard.php',
                'ltms-xcover-checkout-handler'      => 'business/class-ltms-xcover-checkout-handler.php',
                // M-14: handler de checkout AJAX (endpoints vivos: ltms_get_cart, etc.)
                // CHECKOUT-LEGACY-REMOVAL-2026-11-18: ltms_process_checkout eliminado (sin consumidores).
                // E2E-BUYER-PSE-REMOVAL-2026-11-24: ltms_get_pse_banks eliminado (sin consumers desde E2EFIX-04).
                'ltms-frontend-checkout-handler'    => 'frontend/class-ltms-frontend-checkout-handler.php',
                // L-1 to L-8: Cumplimiento legal (Ley 1581/2012, Ley 1480/2011, SAGRILAFT)
                'ltms-legal-compliance'                 => 'business/class-ltms-legal-compliance.php',
                // M-20: handler de checkout México (OXXO, SPEI, MSI)
                'ltms-frontend-checkout-mexico-handler' => 'frontend/class-ltms-frontend-checkout-mexico-handler.php',
                // M-114: handler AJAX para módulo de domiciliarios
                'ltms-driver-ajax'                  => 'frontend/class-ltms-driver-ajax.php',
                // M-40: handler AJAX de productos del vendor (get_products_data, create_product, etc.)
                'ltms-products-ajax'                => 'frontend/class-ltms-products-ajax.php',
                // Live search AJAX (public + authenticated)
                'ltms-frontend-live-search'         => 'frontend/class-ltms-frontend-live-search.php',
                // Business listeners
                'ltms-order-paid-listener'      => 'business/listeners/class-ltms-order-paid-listener.php',
                'ltms-redi-order-listener'      => 'business/listeners/class-ltms-redi-order-listener.php',
                'ltms-xcover-policy-listener'   => 'business/listeners/class-ltms-xcover-policy-listener.php',
                // Business strategies
                'ltms-tax-strategy-colombia'    => 'business/strategies/class-ltms-tax-strategy-colombia.php',
                'ltms-tax-strategy-mexico'      => 'business/strategies/class-ltms-tax-strategy-mexico.php',
                // API — clase base abstracta (subdir 'abstract' no existe)
                'ltms-abstract-api-client'      => 'api/class-ltms-abstract-api-client.php',
                // API webhooks — subdir 'stripe'/'uber' no existe; archivo en api/webhooks/
                'ltms-stripe-webhook-handler'       => 'api/webhooks/class-ltms-stripe-webhook-handler.php',
                'ltms-uber-direct-webhook-handler'  => 'api/webhooks/class-ltms-uber-direct-webhook-handler.php',
                // API webhooks v1.7.4 -- handlers individuales
                'ltms-addi-webhook-handler'         => 'api/webhooks/class-ltms-addi-webhook-handler.php',
                'ltms-openpay-webhook-handler'      => 'api/webhooks/class-ltms-openpay-webhook-handler.php',
                'ltms-siigo-webhook-handler'        => 'api/webhooks/class-ltms-siigo-webhook-handler.php',
                'ltms-aveonline-webhook-handler'    => 'api/webhooks/class-ltms-aveonline-webhook-handler.php',
                'ltms-zapsign-webhook-handler'      => 'api/webhooks/class-ltms-zapsign-webhook-handler.php',
                // API gateways v1.7.4
                'ltms-api-gateway-openpay'          => 'api/gateways/class-ltms-api-gateways.php',
                'ltms-api-gateway-addi'             => 'api/gateways/class-ltms-api-gateways.php',
                'ltms-api-gateway-pse'               => 'api/gateways/class-ltms-api-gateways.php',
                'ltms-api-gateway-openpay-mx'         => 'api/gateways/class-ltms-api-gateway-openpay-mx.php',
                // Business listeners v1.7.4
                'ltms-tptc-listener'                => 'business/listeners/class-ltms-tptc-listener.php',
                'ltms-coupon-attribution-listener'  => 'business/listeners/class-ltms-coupon-attribution-listener.php',
                // v2.9.132: Audit listeners
                'ltms-audit-listeners'              => 'business/listeners/class-ltms-audit-listeners.php',
                // v2.9.135 AUTOLOADER-AUDIT: Safety net — classes only in Composer classmap or
                // found via subdir search. Adding to SPL exceptions ensures loading without Composer.
                'ltms-product-bookable'             => 'wc-types/class-ltms-product-bookable.php',
                'ltms-sitemap'                      => 'frontend/class-ltms-sitemap.php',
                'ltms-geo-detector'                 => 'frontend/class-ltms-geo-detector.php',
                'ltms-seo-manager'                  => 'frontend/class-ltms-seo-manager.php',
                'ltms-analytics-manager'            => 'frontend/class-ltms-analytics-manager.php',
                'ltms-api-webhook-router'           => 'api/webhooks/class-ltms-api-webhook-router.php',
                'ltms-api-factory'                  => 'api/factories/class-ltms-api-factory.php',
                'ltms-fiscal-exporter'              => 'admin/class-ltms-fiscal-exporter.php',
                'ltms-shipping-mode'                => 'business/class-ltms-shipping-mode.php',
                // v2.9.135: Classes from audit cycle not yet in classmap
                'ltms-frontend-notifications'       => 'frontend/class-ltms-frontend-notifications.php',
                'ltms-frontend-customer-bookings'   => 'frontend/class-ltms-frontend-customer-bookings.php',
                'ltms-frontend-booking-handler'     => 'frontend/class-ltms-frontend-booking-handler.php',
                'ltms-frontend-checkout-aveonline-office' => 'frontend/class-ltms-frontend-checkout-aveonline-office.php',
                'ltms-frontend-checkout-municipality-field' => 'frontend/class-ltms-frontend-checkout-municipality-field.php',
                'ltms-frontend-checkout-field-labels' => 'frontend/class-ltms-frontend-checkout-field-labels.php',
                'ltms-frontend-checkout-script-injector' => 'frontend/class-ltms-frontend-checkout-script-injector.php',
                'ltms-frontend-checkout-optional-invoice-fields' => 'frontend/class-ltms-frontend-checkout-optional-invoice-fields.php',
                'ltms-vendor-invoicing-settings'    => 'frontend/class-ltms-vendor-invoicing-settings.php',
                'ltms-vendor-invoicing-generator'   => 'frontend/class-ltms-vendor-invoicing-generator.php',
                'ltms-frontend-payout-handler'      => 'frontend/class-ltms-frontend-payout-handler.php',
                'ltms-admin-bookable-meta'          => 'admin/class-ltms-admin-bookable-meta.php',
                'ltms-admin-bookings'               => 'admin/class-ltms-admin-bookings.php',
                'ltms-admin-marketing-manager'      => 'admin/class-ltms-admin-marketing-manager.php',
                'ltms-admin-product-meta'           => 'admin/class-ltms-admin-product-meta.php',
                'ltms-admin-redi'                   => 'admin/class-ltms-admin-redi.php',
                'ltms-admin-sat-report'             => 'admin/class-ltms-admin-sat-report.php',
                'ltms-api-addi'                     => 'api/class-ltms-api-addi.php',
                'ltms-api-alegra'                   => 'api/class-ltms-api-alegra.php',
                'ltms-api-aveonline-hub'            => 'api/class-ltms-api-aveonline-hub.php',
                'ltms-api-backblaze'                => 'api/class-ltms-api-backblaze.php',
                'ltms-api-heka'                     => 'api/class-ltms-api-heka.php',
                'ltms-api-openpay'                  => 'api/class-ltms-api-openpay.php',
                'ltms-api-stripe'                   => 'api/class-ltms-api-stripe.php',
                'ltms-api-tptc'                     => 'api/class-ltms-api-tptc.php',
                'ltms-api-uber'                     => 'api/class-ltms-api-uber.php',
                'ltms-api-xcover'                   => 'api/class-ltms-api-xcover.php',
                'ltms-api-zapsign'                  => 'api/class-ltms-api-zapsign.php',
                'ltms-booking-calendar'             => 'booking/class-ltms-booking-calendar.php',
                'ltms-booking-manager'              => 'booking/class-ltms-booking-manager.php',
                'ltms-booking-notifications'        => 'booking/class-ltms-booking-notifications.php',
                'ltms-booking-policy-handler'       => 'booking/class-ltms-booking-policy-handler.php',
                'ltms-booking-season-manager'       => 'booking/class-ltms-booking-season-manager.php',
                'ltms-business-aveonline-agents'    => 'business/class-ltms-business-aveonline-agents.php',
                'ltms-business-aveonline-carriers'  => 'business/class-ltms-business-aveonline-carriers.php',
                'ltms-business-aveonline-cities'    => 'business/class-ltms-business-aveonline-cities.php',
                'ltms-business-aveonline-guias'     => 'business/class-ltms-business-aveonline-guias.php',
                'ltms-business-aveonline-hub-log'   => 'business/class-ltms-business-aveonline-hub-log.php',
                'ltms-business-aveonline-offices'   => 'business/class-ltms-business-aveonline-offices.php',
                'ltms-business-aveonline-sandbox'   => 'business/class-ltms-business-aveonline-sandbox.php',
                'ltms-business-consumer-protection' => 'business/class-ltms-business-consumer-protection.php',
                'ltms-business-pickup-handler'      => 'business/class-ltms-business-pickup-handler.php',
                'ltms-business-redi-manager'        => 'business/class-ltms-business-redi-manager.php',
                'ltms-business-redi-order-split'    => 'business/class-ltms-business-redi-order-split.php',
                'ltms-business-tourism-compliance'  => 'business/class-ltms-business-tourism-compliance.php',
                'ltms-core-cache-manager'           => 'core/class-ltms-core-cache-manager.php',
                'ltms-core-cron-manager'            => 'core/class-ltms-core-cron-manager.php',
                'ltms-core-hpos-compat'             => 'core/class-ltms-core-hpos-compat.php',
                'ltms-core-rest-controller'         => 'core/class-ltms-core-rest-controller.php',
                'ltms-roles'                        => 'roles/class-ltms-roles.php',
                'ltms-shipping-method-aveonline'    => 'shipping/class-ltms-shipping-method-aveonline.php',
                'ltms-shipping-method-free-absorbed'=> 'shipping/class-ltms-shipping-method-free-absorbed.php',
                'ltms-shipping-method-heka'         => 'shipping/class-ltms-shipping-method-heka.php',
                'ltms-shipping-method-own-delivery' => 'shipping/class-ltms-shipping-method-own-delivery.php',
                'ltms-shipping-method-pickup'       => 'shipping/class-ltms-shipping-method-pickup.php',
                'ltms-shipping-method-uber-direct'  => 'shipping/class-ltms-shipping-method-uber-direct.php',
                'ltms-shipping-parallel-quoter'     => 'shipping/class-ltms-shipping-parallel-quoter.php',
                'ltms-gateway-stripe'               => 'gateway/class-ltms-gateway-stripe.php',
                // Frontend v1.7.4
                'ltms-kitchen-ajax'                 => 'frontend/class-ltms-kitchen-ajax.php',
                'ltms-vendor-settings-saver'        => 'frontend/class-ltms-vendor-settings-saver.php',
                'ltms-secure-downloads'             => 'frontend/class-ltms-secure-downloads.php',
                // Admin v1.7.4
                'ltms-bank-reconciler'              => 'admin/class-ltms-bank-reconciler.php',
                'ltms-legal-evidence-handler'       => 'admin/class-ltms-legal-evidence-handler.php',
                // Frontend — subdir derivado ('dashboard', 'public') no coincide con 'frontend/'
                'ltms-dashboard-logic'          => 'frontend/class-ltms-dashboard-logic.php',
                'ltms-public-auth-handler'      => 'frontend/class-ltms-public-auth-handler.php',
                // Roles — subdir derivado ('external') no existe; archivo en roles/
                'ltms-external-auditor-role'    => 'roles/class-ltms-external-auditor-role.php',
                // Data/DB — subdir incorrecto en nombre de clase
                'ltms-data-masking'             => 'core/class-ltms-data-masking.php',
                'ltms-db-migrations'            => 'core/migrations/class-ltms-db-migrations.php',
                // v2.1.0 — Alegra (subdir 'alegra/' no existe; archivo en business/ y api/webhooks/)
                'ltms-alegra-sync'              => 'business/class-ltms-alegra-sync.php',
                'ltms-alegra-webhook-handler'   => 'api/webhooks/class-ltms-alegra-webhook-handler.php',
                'ltms-api-deprisa'              => 'api/class-ltms-api-deprisa.php',
                'ltms-deprisa-shipping'         => 'business/class-ltms-deprisa-shipping.php',
                'ltms-settings-deprisa'            => 'settings/class-ltms-settings-deprisa.php',
                'ltms-deprisa-order-metabox'       => 'admin/class-ltms-deprisa-order-metabox.php',
                'ltms-deprisa-shipping-method'     => 'shipping/class-ltms-deprisa-shipping-method.php',
                // v2.9.2 — Ave-Hub: listener genérico de reporte de estados (envíos propios)
                'ltms-aveonline-hub-listener'      => 'business/listeners/class-ltms-aveonline-hub-listener.php',
                // v2.8 — Aveonline: relaciones de envío y órdenes de compra
                // Keys = resultado de strtolower(str_replace('_','-', className))
                'ltms-business-aveonline-shipmentrelations' => 'business/class-ltms-business-aveonline-shipment-relations.php',
                'ltms-business-aveonline-ordencompra'       => 'business/class-ltms-business-aveonline-orden-compra.php',
                // v2.9 — Aveonline Onboarding (registro de vendedores)
                'ltms-api-aveonline-onboarding'          => 'api/class-ltms-api-aveonline-onboarding.php',
                'ltms-aveonline-onboarding-ajax'         => 'business/class-ltms-aveonline-onboarding-ajax.php',
                // v2.8.0 — Vitrina pública del vendedor (/vendedores/{slug})
                'ltms-vendor-storefront'                 => 'frontend/class-ltms-vendor-storefront.php',
                // ZapSign Manager vive en business/ (subdir 'zapsign' no existe)
                'ltms-zapsign-manager'                   => 'business/class-ltms-zapsign-manager.php',
                // AUDIT-REDI-UX-GAPS GAP-9 FIX: Incident Manager para el modelo ReDi.
                'ltms-business-redi-incident'            => 'business/class-ltms-business-redi-incident.php',
                // v2.9.31 — Compliance modules (Art. 30-B CFF, SAGRILAFT, Ley 1581/2012).
                'ltms-accounting-compliance'             => 'business/class-ltms-accounting-compliance.php',
                'ltms-authorities-compliance'            => 'business/class-ltms-authorities-compliance.php',
                'ltms-compliance-guardian'               => 'business/class-ltms-compliance-guardian.php',
                'ltms-cross-border-compliance'           => 'business/class-ltms-cross-border-compliance.php',
                'ltms-currency-manager'                  => 'business/class-ltms-currency-manager.php',
                'ltms-customs-calculator'                => 'business/class-ltms-customs-calculator.php',
                'ltms-data-protection-compliance'        => 'business/class-ltms-data-protection-compliance.php',
                'ltms-fintech-compliance'                => 'business/class-ltms-fintech-compliance.php',
                'ltms-fiscal-annual-close'               => 'business/class-ltms-fiscal-annual-close.php',
                'ltms-foundation-compliance'             => 'business/class-ltms-foundation-compliance.php',
                'ltms-fx-rate-provider'                  => 'business/class-ltms-fx-rate-provider.php',
                'ltms-jurisprudence-compliance'          => 'business/class-ltms-jurisprudence-compliance.php',
                'ltms-logistics-compliance'              => 'business/class-ltms-logistics-compliance.php',
                'ltms-mlm-compliance-guardian'           => 'business/class-ltms-mlm-compliance-guardian.php',
                'ltms-physical-products-compliance'      => 'business/class-ltms-physical-products-compliance.php',
                'ltms-privacy-toolkit'                   => 'business/class-ltms-privacy-toolkit.php',
                'ltms-restaurant-compliance'             => 'business/class-ltms-restaurant-compliance.php',
                'ltms-tourism-compliance-ext'            => 'business/class-ltms-tourism-compliance-ext.php',
                // v2.9.31 — Marketing & sales modules.
                'ltms-product-bundles'                   => 'business/class-ltms-product-bundles.php',
                'ltms-sales-booster'                     => 'business/class-ltms-sales-booster.php',
                'ltms-shipping-cost-ledger'              => 'business/class-ltms-shipping-cost-ledger.php',
                'ltms-traffic-booster'                   => 'business/class-ltms-traffic-booster.php',
                // v2.9.31 — Donations (Fundación Cardio Infantil).
                'ltms-donation-calculator'               => 'business/class-ltms-donation-calculator.php',
                'ltms-donation-certificate'              => 'business/class-ltms-donation-certificate.php',
                'ltms-donation-manager'                  => 'business/class-ltms-donation-manager.php',
                // v2.9.31 — Admin panels for new modules.
                'ltms-admin-cross-border'                => 'admin/class-ltms-admin-cross-border.php',
                'ltms-admin-donations'                   => 'admin/class-ltms-admin-donations.php',
                'ltms-admin-shipping-ledger'             => 'admin/class-ltms-admin-shipping-ledger.php',
                'ltms-admin-ux-status'                   => 'admin/class-ltms-admin-ux-status.php',
                'ltms-fiscal-online-access'              => 'admin/class-ltms-fiscal-online-access.php',
                // v2.9.31 — Core: TOTP 2FA.
                'ltms-totp-2fa'                          => 'core/class-ltms-totp-2fa.php',
                // v2.9.31 — Tax strategies (BR/EU/US for cross-border).
                'ltms-tax-strategy-br'                   => 'business/strategies/class-ltms-tax-strategy-br.php',
                'ltms-tax-strategy-eu'                   => 'business/strategies/class-ltms-tax-strategy-eu.php',
                'ltms-tax-strategy-us'                   => 'business/strategies/class-ltms-tax-strategy-us.php',
                // v2.9.31 — Frontend UX enhancements.
                'ltms-amazon-enhancements'               => 'frontend/class-ltms-amazon-enhancements.php',
                'ltms-branding-engine'                   => 'frontend/class-ltms-branding-engine.php',
                'ltms-cart-drawer'                       => 'frontend/class-ltms-cart-drawer.php',
                'ltms-wishlist'                          => 'frontend/class-ltms-wishlist.php',
                'ltms-vendor-followers'                   => 'frontend/class-ltms-vendor-followers.php',
                'ltms-quick-view'                        => 'frontend/class-ltms-quick-view.php',
                'ltms-comparison-table'                  => 'frontend/class-ltms-comparison-table.php',
                'ltms-product-tabs'                      => 'frontend/class-ltms-product-tabs.php',
                'ltms-product-video'                     => 'frontend/class-ltms-product-video.php',
                'ltms-rating-summary'                    => 'frontend/class-ltms-rating-summary.php',
                'ltms-trust-badges'                      => 'frontend/class-ltms-trust-badges.php',
                'ltms-seo-enhanced'                      => 'frontend/class-ltms-seo-enhanced.php',
                // v2.9.31 — PosGold integration (POS/inventarios colombiano).
                'ltms-api-posgold'                       => 'api/class-ltms-api-posgold.php',
                'ltms-posgold-sync'                      => 'business/class-ltms-posgold-sync.php',
                'ltms-posgold-price-calculator'          => 'business/class-ltms-posgold-price-calculator.php',
                // v2.9.323 — VTEX integration (Catalog + Pricing + Inventory).
                'ltms-api-vtex'                          => 'api/class-ltms-api-vtex.php',
                'ltms-vtex-sync'                         => 'business/class-ltms-vtex-sync.php',
                'ltms-vtex-price-calculator'             => 'business/class-ltms-vtex-price-calculator.php',
                // v2.9.204 — Native Templates (Plaza Viva design system).
                'ltms-native-templates'                  => 'frontend/class-ltms-native-templates.php',
                // v2.9.414 — Global Catbar (HOME-CATBAR-2026-004): barra global
                // de categorías sticky. Subdir derivado 'global/' no existe —
                // la clase vive en frontend/ como el resto de módulos públicos.
	'ltms-global-catbar'                     => 'frontend/class-ltms-global-catbar.php',
	'ltms-pv-header'                         => 'frontend/class-ltms-pv-header.php',
	// FOOTER-GLOBAL-2026-10-24 — PV Footer compartido (wp_footer, TODAS las
	// páginas públicas — decisión del operador: "todas sin excepción").
	'ltms-pv-footer'                         => 'frontend/class-ltms-pv-footer.php',
            ];

            if ( isset( $exceptions_npart[ $class_file ] ) ) {
                $filepath = LTMS_INCLUDES_DIR . $exceptions_npart[ $class_file ];
                if ( file_exists( $filepath ) ) {
                    require_once $filepath;
                }
            }
        }
    });
}

// HOOKS DE CICLO DE VIDA DEL PLUGIN
register_activation_hook( LTMS_PLUGIN_FILE,   'ltms_on_activation' );
register_deactivation_hook( LTMS_PLUGIN_FILE, 'ltms_on_deactivation' );

/**
 * Hook de Activación: Instala tablas DB, roles, páginas y cron jobs.
 */
function ltms_on_activation(): void {
    if ( ! ltms_check_requirements() ) {
        wp_die(
            esc_html__( 'No se pudo activar LT Marketplace Suite: no se cumplen los requisitos mínimos.', 'ltms' ),
            esc_html__( 'Error de Activación', 'ltms' ),
            [ 'back_link' => true ]
        );
    }

    ltms_load_autoloader();

    try {
        if ( class_exists( 'LTMS_Core_Activator' ) ) {
            LTMS_Core_Activator::activate();
        }
    } catch ( \Throwable $e ) {
        wp_die(
            '<p><strong>LT Marketplace Suite — Error de Activación</strong></p>' .
            '<p>' . esc_html( $e->getMessage() ) . '</p>' .
            '<p>Archivo: <code>' . esc_html( $e->getFile() ) . ':' . (int) $e->getLine() . '</code></p>' .
            '<p><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">&larr; Volver a Plugins</a></p>',
            'Error de Activación LTMS',
            [ 'response' => 500 ]
        );
    }

    // Flush rewrite rules para nuevos endpoints
    flush_rewrite_rules();
}

/**
 * Hook de Desactivación: Elimina cron jobs y limpia transients.
 * NO elimina datos (eso lo hace uninstall.php).
 */
function ltms_on_deactivation(): void {
    if ( class_exists( 'LTMS_Core_Deactivator' ) ) {
        LTMS_Core_Deactivator::deactivate();
    if ( class_exists( 'LTMS_Retention_Cron' ) ) {
        LTMS_Retention_Cron::deactivate();
    }
    }
    flush_rewrite_rules();
}

// ARRANQUE PRINCIPAL
/**
 * Función principal de arranque del plugin.
 * Se ejecuta en el hook 'plugins_loaded' para garantizar que
 * WooCommerce y WordPress estén completamente inicializados.
 */
function ltms_run(): void {
    // Autoloader SIEMPRE primero — necesario incluso para mostrar avisos admin.
    ltms_load_autoloader();
    require_once LTMS_PLUGIN_DIR . 'includes/deprisa/ltms-deprisa-loader.php'; // v1.9.0 — multi-origen

    // Mostrar en admin cualquier fatal PHP capturado del request anterior.
    $ltms_fatal_file = LTMS_PLUGIN_DIR . 'ltms-fatal-debug.txt';
    if ( is_admin() && file_exists( $ltms_fatal_file ) ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $ltms_fatal_msg = (string) file_get_contents( $ltms_fatal_file );
        @unlink( $ltms_fatal_file ); // borrar para no repetir el aviso
        add_action( 'admin_notices', static function() use ( $ltms_fatal_msg ) {
            echo '<div class="notice notice-error"><p>';
            echo '<strong>⚠ LTMS — Error PHP fatal capturado (request anterior):</strong><br>';
            echo '<code style="display:block;white-space:pre-wrap;background:#f1f1f1;padding:8px;margin-top:6px">'
                . esc_html( $ltms_fatal_msg )
                . '</code>';
            echo '</p></div>';
        } );
    }

    // ── Garantías de arranque ─────────────────────────────────────────────────
    // Registradas aquí, fuera del Kernel, para que funcionen aunque el boot
    // falle por cualquier causa (WooCommerce ausente, excepción silenciada,
    // clases no encontradas, etc.)
    //
    // 1. Caps: asegurar que el rol administrator tenga todas las caps LTMS.
    //    Se ejecuta en init@1 (antes de admin_menu) en cada request hasta que
    //    las caps estén todas guardadas en la BD.
    add_action( 'init', 'ltms_direct_ensure_caps', 1 );
    // v2.8 — Aveonline: relaciones de envío y órdenes de compra (AJAX vendor)
    // require_once explícito porque el autoloader no resuelve nombres CamelCase compuestos
    $ltms_sr_file = LTMS_INCLUDES_DIR . 'business/class-ltms-business-aveonline-shipment-relations.php';
    $ltms_oc_file = LTMS_INCLUDES_DIR . 'business/class-ltms-business-aveonline-orden-compra.php';
    if ( file_exists( $ltms_sr_file ) ) {
        require_once $ltms_sr_file;
        LTMS_Business_Aveonline_ShipmentRelations::init();
    }
    if ( file_exists( $ltms_oc_file ) ) {
        require_once $ltms_oc_file;
        LTMS_Business_Aveonline_OrdenCompra::init();
    }
    unset( $ltms_sr_file, $ltms_oc_file );
    // v2.9 — Aveonline Onboarding
    // require_once individuales para evitar que un fatal en la API aborte la carga del AJAX
    $ltms_ob_api  = LTMS_INCLUDES_DIR . 'api/class-ltms-api-aveonline-onboarding.php';
    $ltms_ob_ajax = LTMS_INCLUDES_DIR . 'business/class-ltms-aveonline-onboarding-ajax.php';
    if ( file_exists( $ltms_ob_api ) ) {
        require_once $ltms_ob_api;
    }
    if ( file_exists( $ltms_ob_ajax ) ) {
        // Forzar carga aunque require_once ya lo haya incluido previamente
        // (el autoloader SPL puede haberlo requerido antes sin registrar la clase)
        if ( ! class_exists( 'LTMS_Aveonline_Onboarding_Ajax', false ) ) {
            // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
            include_once $ltms_ob_ajax;
        }
        if ( class_exists( 'LTMS_Aveonline_Onboarding_Ajax' ) ) {
            LTMS_Aveonline_Onboarding_Ajax::init();
        }
    }
    unset( $ltms_ob_api, $ltms_ob_ajax );
    // SAGRILAFT Retention Cron — barrido diario de datos KYC
    if ( class_exists( 'LTMS_Retention_Cron' ) ) {
        LTMS_Retention_Cron::init();
        if ( class_exists( 'LTMS_Auditor_Panel' ) ) LTMS_Auditor_Panel::init();
    if ( class_exists( 'LTMS_GDPR_Eraser' ) ) {
        LTMS_GDPR_Eraser::init();
    }
    }
    //
    // 1b. Filtro dinámico de caps: WordPress cachea $allcaps del usuario ANTES
    //     de que init@1 agregue las caps al rol en la BD. Si el cache aún no
    //     tiene 'ltms_access_dashboard', add_menu_page() retorna false y el
    //     menú real nunca se registra. Este filtro concede todas las caps ltms_*
    //     a administrators en tiempo real, sin depender del cache de roles.
    add_filter( 'user_has_cap', static function ( array $allcaps, array $caps, array $args ): array {
        if ( ! empty( $allcaps['manage_options'] ) ) {
            foreach ( $caps as $cap ) {
                if ( str_starts_with( (string) $cap, 'ltms_' ) || in_array( $cap, [ 'erase_others_personal_data', 'export_others_personal_data' ], true ) ) {
                    $allcaps[ $cap ] = true;
                }
            }
        }
        return $allcaps;
    }, 1, 3 );
    //
    // 2. Menú de emergencia: si el Kernel falló y LTMS_Admin no registró el
    //    menú principal, este fallback lo registra en admin_menu@99 con
    //    manage_options para que siempre sea visible al administrador.
    //    IMPORTANTE: NO hay return aquí — el Kernel debe arrancar siempre,
    //    incluso en el admin. El fallback solo actúa si el menú real no existe.
    if ( is_admin() ) {
        add_action( 'admin_menu', 'ltms_emergency_menu_fallback', 99 );
    }

    // Cargar traducciones antes de cualquier otra cosa
    load_plugin_textdomain(
        'ltms',
        false,
        dirname( LTMS_PLUGIN_BASENAME ) . '/languages/'
    );

    // Declarar compatibilidad HPOS (High-Performance Order Storage) de WooCommerce
    add_action( 'before_woocommerce_init', function() {
        if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'custom_order_tables',
                LTMS_PLUGIN_FILE,
                true
            );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'cart_checkout_blocks',
                LTMS_PLUGIN_FILE,
                true
            );
        }
    });

    // Nota: class-ltms-products-ajax.php es cargado por el autoloader del Kernel en boot_frontend().
    // El require_once explícito aquí causaba una tercera instanciación de LTMS_Products_Ajax.


// Bloquear redirect WooCommerce para vendedores con edit_products
add_filter( 'woocommerce_prevent_admin_access', function( $prevent ) {
    if ( current_user_can( 'edit_products' ) ) {
        return false;
    }
    return $prevent;
}, 999 );

    // Permitir acceso wp-admin a vendedores solo para crear/editar productos
    add_action( 'admin_init', function() {
        if ( ! is_user_logged_in() ) return;
        if ( current_user_can( 'manage_options' ) ) return;
        if ( ! current_user_can( 'edit_products' ) ) return;
        // Permitir solo post-new.php y post.php para productos
        $script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( $_SERVER['SCRIPT_NAME'] ) : '';
        $post_type = isset( $_GET['post_type'] ) ? $_GET['post_type'] : '';
        $allowed = ( $script === 'post-new.php' && $post_type === 'product' )
                || ( $script === 'post.php' )
                || ( $script === 'admin-ajax.php' )
                || ( $script === 'async-upload.php' );
        if ( ! $allowed ) {
            wp_safe_redirect( home_url( '/panel-vendedor/' ) );
            exit;
        }
    }, 1 );


    // VERIFICAR WC DISPONIBLE — fix WC-ORDER-LOAD-ERR (PHP Fatal: Class "WC_Payment_Gateway" not found)
    // Si WooCommerce no está cargado (plugin desactivado o en orden incorrecto),
    // no intentamos registrar gateways ni usar clases de WC. Esto previene fatal.
    if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
        error_log( 'LTMS: WooCommerce no está cargado. Skipping initialization. Activa WooCommerce ANTES que LTMS.' );
        return;
    }

    // Inicializar el Kernel principal
    if ( class_exists( 'LTMS_Core_Kernel' ) ) {
        try {
            LTMS_Core_Kernel::get_instance()->boot();
        } catch ( \Throwable $e ) {
            // Capa de seguridad externa: si el catch del Kernel falla por cualquier
            // razón, este catch previene que la excepción escape a plugins_loaded
            // (lo que causaría WordPress recovery mode y tumbaría el sitio).
            error_log( 'LTMS UNCAUGHT KERNEL ERROR: ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine() );
        }
    }

    // v2.9.204 — Inicializar Native Templates (Plaza Viva design system).
    // try-catch para evitar que un error en la clase tumbe el sitio.
    try {
        if ( ! class_exists( 'LTMS_Native_Templates' ) ) {
            $pv_file = LTMS_PLUGIN_DIR . 'includes/frontend/class-ltms-native-templates.php';
            if ( file_exists( $pv_file ) ) {
                require_once $pv_file;
            }
        }
        if ( class_exists( 'LTMS_Native_Templates' ) ) {
            LTMS_Native_Templates::init();
        }
    } catch ( \Throwable $e ) {
        error_log( 'LTMS Native Templates init failed: ' . $e->getMessage() );
    }

    // Aliases de compatibilidad — usados en smoke-tests, docs y código de terceros.
    // LTMS_Encryption apunta a LTMS_Core_Security (la clase real de cifrado).
    // LTMS_Firewall apunta a LTMS_Core_Firewall (la clase real del WAF — NO a Security).
    if ( class_exists( 'LTMS_Core_Security' ) && ! class_exists( 'LTMS_Encryption', false ) ) {
        class_alias( 'LTMS_Core_Security', 'LTMS_Encryption' );
    }
    if ( class_exists( 'LTMS_Core_Firewall' ) && ! class_exists( 'LTMS_Firewall', false ) ) {
        class_alias( 'LTMS_Core_Firewall', 'LTMS_Firewall' );
    }
}

// Arrancar en 'plugins_loaded' con prioridad 15 (después de WooCommerce @ 10)
add_action( 'plugins_loaded', 'ltms_run', 15 );

// GARANTÍAS DIRECTAS — sin depender del Kernel ni de clases

/**
 * Asegura que el rol administrator tenga todas las caps LTMS.
 * Corre en init@1 en cada request; la escritura en BD ocurre solo cuando
 * falta alguna cap (después de eso los has_cap() devuelven true y no escribe).
 */
function ltms_direct_ensure_caps(): void {
    $role = get_role( 'administrator' );
    if ( ! $role ) {
        return;
    }

    $required = [
        'ltms_access_dashboard',
        'ltms_manage_all_vendors',
        'ltms_approve_payouts',
        'ltms_manage_platform_settings',
        'ltms_view_tax_reports',
        'ltms_view_wallet_ledger',
        'ltms_view_all_orders',
        'ltms_manage_kyc',
        'ltms_view_security_logs',
        'ltms_view_audit_log',
        'ltms_view_compliance_logs',
        'ltms_export_reports',
        'ltms_compliance',
        'ltms_manage_roles',
        'ltms_freeze_wallets',
        'ltms_generate_legal_evidence',
    ];

    foreach ( $required as $cap ) {
        if ( ! $role->has_cap( $cap ) ) {
            $role->add_cap( $cap, true );
        }
    }
}

/**
 * Red de seguridad: registra el menú LT Marketplace con manage_options si
 * LTMS_Admin::register_menus() no lo hizo (el Kernel falló).
 * Corre en admin_menu@99 — después de que LTMS_Admin habría corrido en @10.
 */
function ltms_emergency_menu_fallback(): void {
    global $menu;
    foreach ( (array) $menu as $item ) {
        if ( isset( $item[2] ) && 'ltms-dashboard' === $item[2] ) {
            return; // LTMS_Admin ya registró el menú — nada que hacer
        }
    }

    // El Kernel no cargó. Registrar menú de emergencia con manage_options.
    add_menu_page(
        'LT Marketplace Suite',
        'LT Marketplace',
        'manage_options',
        'ltms-dashboard',
        'ltms_emergency_dashboard_page',
        'dashicons-store',
        30
    );
}

/**
 * Página de emergencia — solo visible si el Kernel no pudo cargar.
 * Intenta arrancar el Kernel de nuevo para capturar y mostrar el error exacto.
 */
function ltms_emergency_dashboard_page(): void {
    echo '<div class="wrap">';
    echo '<h1>LT Marketplace Suite v' . esc_html( LTMS_VERSION ) . '</h1>';

    // ── Diagnóstico inline: intentar boot y capturar excepción ───────────────
    $boot_error   = null;
    $boot_success = false;

    // Verificaciones previas al boot
    $checks = [];
    $checks['PHP ' . PHP_VERSION . ' >= 8.1']  = version_compare( PHP_VERSION, '8.1', '>=' );
    $checks['WooCommerce activo']               = function_exists( 'WC' );
    $checks['LTMS_Core_Kernel cargada']         = class_exists( 'LTMS_Core_Kernel' );
    $checks['vendor/autoload.php existe']       = file_exists( LTMS_PLUGIN_DIR . 'vendor/autoload.php' );

    // Rutas clave
    echo '<h3>Rutas del plugin</h3>';
    echo '<pre style="background:#f0f0f0;padding:8px;font-size:12px">';
    echo 'LTMS_PLUGIN_DIR  = ' . esc_html( LTMS_PLUGIN_DIR ) . "\n";
    echo 'LTMS_INCLUDES_DIR= ' . esc_html( LTMS_INCLUDES_DIR ) . "\n";
    echo 'kernel file      = ' . esc_html( LTMS_INCLUDES_DIR . 'core/class-ltms-kernel.php' ) . "\n";
    echo 'kernel exists    = ' . ( file_exists( LTMS_INCLUDES_DIR . 'core/class-ltms-kernel.php' ) ? 'SI' : 'NO' ) . "\n";
    echo 'includes/ exists = ' . ( is_dir( LTMS_INCLUDES_DIR ) ? 'SI' : 'NO' ) . "\n";
    echo 'vendor/ exists   = ' . ( is_dir( LTMS_PLUGIN_DIR . 'vendor' ) ? 'SI' : 'NO' ) . "\n";
    // Listar archivos en la carpeta raíz del plugin
    $root_files = @scandir( LTMS_PLUGIN_DIR );
    echo 'Archivos en raíz = ' . ( $root_files ? esc_html( implode( ', ', array_diff( $root_files, ['.', '..'] ) ) ) : '(error leyendo directorio)' ) . "\n";
    echo '</pre>';

    echo '<table class="widefat" style="margin:12px 0;max-width:600px"><tbody>';
    foreach ( $checks as $label => $ok ) {
        $icon = $ok ? '✅' : '❌';
        echo '<tr><td>' . esc_html( $icon . ' ' . $label ) . '</td></tr>';
    }
    echo '</tbody></table>';

    if ( $checks['LTMS_Core_Kernel cargada'] ) {
        try {
            // Forzar un boot fresh (el singleton ya está marcado como no-booted
            // porque falló antes — si no, usamos reflexión para resetear)
            $kernel = LTMS_Core_Kernel::get_instance();
            $ref    = new ReflectionClass( $kernel );
            $prop   = $ref->getProperty( 'booted' );
            $prop->setAccessible( true );
            $prop->setValue( $kernel, false ); // reset para poder re-intentar

            $kernel->boot();
            $boot_success = true;
        } catch ( \Throwable $e ) {
            $boot_error = $e;
        }
    }

    if ( $boot_success ) {
        echo '<div class="notice notice-success inline"><p>';
        echo '<strong>✅ Boot exitoso en el segundo intento.</strong> Recarga la página.';
        echo '</p></div>';
    } elseif ( $boot_error ) {
        echo '<div class="notice notice-error inline" style="padding:12px">';
        echo '<p><strong>❌ Excepción durante Kernel::boot():</strong></p>';
        echo '<pre style="background:#1d2327;color:#f0f0f1;padding:12px;overflow:auto;border-radius:4px">';
        echo esc_html( get_class( $boot_error ) . ': ' . $boot_error->getMessage() );
        echo "\n\n" . esc_html( $boot_error->getFile() . ':' . $boot_error->getLine() );
        echo "\n\nTrace:\n" . esc_html( $boot_error->getTraceAsString() );
        echo '</pre>';
        echo '</div>';
    } else {
        echo '<div class="notice notice-warning inline"><p>';
        echo '<strong>El Kernel no pudo inicializar</strong> — la clase LTMS_Core_Kernel no se cargó. ';
        echo 'El autoloader no puede encontrar el archivo. ';
        echo 'Verifica que el ZIP se descomprimió completo en el servidor.';
        echo '</p></div>';
    }

    echo '</div>';
}

require_once plugin_dir_path(__FILE__).'includes/admin/class-ltms-commission-writer.php';
require_once plugin_dir_path(__FILE__).'includes/admin/class-ltms-backfill-kyc.php';
// v2.8.0 — Panel admin de estado de módulos UX (submenú "Estado UX" bajo LTMS)
require_once plugin_dir_path(__FILE__).'includes/admin/class-ltms-admin-ux-status.php';
// v2.8.0 — Aveonline Onboarding Trigger (auto-registro + dashboard wizard)
require_once plugin_dir_path(__FILE__).'includes/business/class-ltms-aveonline-onboarding-trigger.php';
// v2.8.0 — Vitrina pública del vendedor — cargado directamente para sobrevivir
// si el kernel lanza excepción antes de llegar a boot_frontend().
require_once plugin_dir_path(__FILE__).'includes/frontend/class-ltms-vendor-storefront.php';

// Registrar el rewrite rule de /vendedor/{slug}/ desde aquí (a nivel del archivo
// principal del plugin) para que funcione incluso si el kernel falla por OPcache.
// El guard class_exists evita duplicación si la clase ya lo registró por su cuenta.
add_action( 'init', static function() {
    if ( ! defined( 'LTMS_VENDOR_REWRITE_REGISTERED' ) ) {
        define( 'LTMS_VENDOR_REWRITE_REGISTERED', true );
        add_rewrite_rule( '^vendedor/([\w-]+)/?$', 'index.php?ltms_vendor_slug=$matches[1]', 'top' );
    }
}, 5 ); // prioridad 5 — antes de que WooCommerce registre sus propias reglas (10)
add_filter( 'query_vars', static function( array $vars ): array {
    if ( ! in_array( 'ltms_vendor_slug', $vars, true ) ) {
        $vars[] = 'ltms_vendor_slug';
    }
    return $vars;
} );

// FIX UX-01: Ocultar admin bar en el frontend para no-admins
// La barra de herramientas de WordPress contamina visualmente
// la UI pública del marketplace para administradores logueados.
// Se oculta para todos excepto el rol administrator.
add_filter( 'show_admin_bar', function( bool $show ): bool {
    if ( is_admin() ) {
        return $show; // No tocar el admin real
    }
    if ( current_user_can( 'manage_options' ) ) {
        return false; // Admins tampoco la ven en el frontend
    }
    return false;
}, 999 );

// FIX UX-02: Excluir productos QA/prueba de las consultas públicas
// Cualquier producto con "QA" o "qa test" en el título, o con
// "_ltms_qa_product" en meta, queda invisible en tienda y homepage.
add_action( 'pre_get_posts', function( \WP_Query $q ): void {
    // Solo afectar queries de frontend, no el admin ni búsquedas internas
    if ( is_admin() || ! $q->is_main_query() ) {
        return;
    }
    if ( ! in_array( $q->get( 'post_type' ), [ 'product', '', false, null ], true )
        && ! $q->is_search() ) {
        return;
    }

    // Excluir productos marcados como QA via meta
    $meta_query = (array) $q->get( 'meta_query' );
    $meta_query[] = [
        'relation' => 'OR',
        [
            'key'     => '_ltms_qa_product',
            'compare' => 'NOT EXISTS',
        ],
        [
            'key'     => '_ltms_qa_product',
            'value'   => 'yes',
            'compare' => '!=',
        ],
    ];
    $q->set( 'meta_query', $meta_query );
} );

// Marcar productos QA automáticamente al guardar si el título contiene "QA"
add_action( 'save_post_product', function( int $post_id ): void {
    if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
        return;
    }
    $title = get_the_title( $post_id );
    if ( stripos( $title, 'qa ' ) !== false
        || stripos( $title, 'qa test' ) !== false
        || stripos( $title, 'test product' ) !== false ) {
        update_post_meta( $post_id, '_ltms_qa_product', 'yes' );
        // Forzar visibilidad privada en productos QA
        wp_update_post( [
            'ID'          => $post_id,
            'post_status' => 'private',
        ] );
    }
} );

// FIX UX-03: Excluir productos en "Uncategorized" de homepage
// Los productos sin categoría (sin asignar) no deben aparecer
// en listas públicas — solo en búsqueda directa por ID.
add_action( 'pre_get_posts', function( \WP_Query $q ): void {
    if ( is_admin() || ! $q->is_main_query() ) {
        return;
    }
    if ( ! is_front_page() && ! is_shop() && ! $q->is_search() ) {
        return;
    }
    if ( $q->get( 'post_type' ) !== 'product' && ! is_shop() ) {
        return;
    }

    // Excluir la categoría "Uncategorized" / "Sin categoría" de WooCommerce
    $tax_query = (array) $q->get( 'tax_query' );
    $tax_query[] = [
        'taxonomy' => 'product_cat',
        'field'    => 'slug',
        'terms'    => [ 'uncategorized', 'sin-categoria', 'sin-categoría' ],
        'operator' => 'NOT IN',
    ];
    $q->set( 'tax_query', $tax_query );
}, 20 );

// FIX SEO-01: Actualizar og:site_name en tiempo real si está vacío
// (Cubre instancias ya activas que no corrieron el activador v2.7+)
add_action( 'init', function(): void {
    $val = get_option( 'ltms_og_site_name', '' );
    if ( empty( $val ) ) {
        update_option( 'ltms_og_site_name', 'Lo Tengo Colombia' );
    }
}, 99 );

// FIX LEGAL-01: Corregir URLs de políticas si apuntan a dominio ajeno
// Si ltms_terms_url o ltms_privacy_url apuntan a un dominio que no
// es lo-tengo.com.co / lotengo.market, los redirigimos al dominio correcto.
add_action( 'init', function(): void {
    $home = home_url();
    $bad_domains = [ 'soycontracultura.com', 'contracultura.com' ];

    foreach ( [ 'ltms_terms_url', 'ltms_privacy_url', 'ltms_devoluciones_url' ] as $opt ) {
        $url = get_option( $opt, '' );
        if ( empty( $url ) ) continue;
        foreach ( $bad_domains as $bad ) {
            if ( stripos( $url, $bad ) !== false ) {
                // Reconstruir con el dominio correcto conservando el path
                $path    = wp_parse_url( $url, PHP_URL_PATH ) ?: '/';
                $new_url = trailingslashit( $home ) . ltrim( $path, '/' );
                update_option( $opt, $new_url );
                error_log( "LTMS LEGAL-01: URL de {$opt} corregida de {$url} a {$new_url}" );
                break;
            }
        }
    }
}, 100 );

// FIX PROD-01: Auto-publicar productos de vendedores
// Si ltms_vendor_product_auto_publish = 'yes', los productos
// creados/guardados por vendedores (no admin) se publican
// directamente en lugar de quedar en 'pending'.
add_filter( 'wp_insert_post_data', function( array $data, array $postarr ): array {
    // Solo aplica a productos WooCommerce
    if ( ( $data['post_type'] ?? '' ) !== 'product' ) {
        return $data;
    }
    // Solo si la opción está activada
    if ( get_option( 'ltms_vendor_product_auto_publish', 'no' ) !== 'yes' ) {
        return $data;
    }
    // Solo afecta a vendedores (no al administrador ni al propio sistema)
    if ( current_user_can( 'manage_options' ) ) {
        return $data;
    }
    $user = wp_get_current_user();
    if ( ! $user || ! $user->exists() ) {
        return $data;
    }
    $is_vendor = in_array( 'ltms_vendor', (array) $user->roles, true )
              || in_array( 'ltms_vendor_premium', (array) $user->roles, true );
    if ( ! $is_vendor ) {
        return $data;
    }
    // Forzar publicación directa
    if ( in_array( $data['post_status'], [ 'pending', 'draft' ], true ) ) {
        $data['post_status'] = 'publish';
    }
    return $data;
}, 10, 2 );

// FIX PROD-02d: Re-bind del boton "Editar" de estado en post.php
// Usa admin_enqueue_scripts para garantizar ejecucion en todos
// los viewports y contextos del admin de WordPress.
add_action( 'admin_enqueue_scripts', function( $hook ) {
    if ( $hook !== 'post.php' ) {
        return;
    }
    $screen = get_current_screen();
    if ( ! $screen || $screen->post_type !== 'product' ) {
        return;
    }
    $js = <<<'JS'
jQuery(document).ready(function($) {
    function ltmsBindStatusEdit() {
        var jSel = $('#post-status-select');
        var jLnk = $('a.edit-post-status');
        if ( !jSel.length || !jLnk.length ) { return; }

        // Agregar opcion "Publicada" si no existe (productos pending/draft no la tienen)
        var jSelect = jSel.find('select#post_status');
        if ( jSelect.length && jSelect.find('option[value="publish"]').length === 0 ) {
            jSelect.prepend('<option value="publish">Publicada</option>');
        }

        jLnk.off('click.ltmsFix').on('click.ltmsFix', function(e) {
            e.preventDefault();
            if ( jSel.is(':hidden') ) {
                jSel.slideDown('fast', function() { jSel.find('select').trigger('focus'); });
                jLnk.hide();
            }
        });
        jSel.find('.save-post-status').off('click.ltmsFix').on('click.ltmsFix', function(e) {
            e.preventDefault();
            var val = jSel.find('select').val();
            var txt = jSel.find('select option:selected').text();
            $('#post-status-display').text(txt);
            $('#hidden_post_status').val(val);
            jSel.slideUp('fast');
            jLnk.show().trigger('focus');
        });
        jSel.find('.cancel-post-status').off('click.ltmsFix').on('click.ltmsFix', function(e) {
            e.preventDefault();
            jSel.slideUp('fast');
            jLnk.show().trigger('focus');
        });
    }
    ltmsBindStatusEdit();
    // Re-bind tras 1s por si postboxes.js corre tarde
    setTimeout(ltmsBindStatusEdit, 1000);
});
JS;
    wp_add_inline_script( 'jquery', $js );
} );


