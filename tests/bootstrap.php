<?php
/**
 * Bootstrap para PHPUnit – LT Marketplace Suite
 *
 * Orden de carga CRÍTICO:
 * 1. Constantes mínimas (ANTES de Composer/Patchwork)
 * 2. Composer autoloader (vendor/autoload.php) – incluye Patchwork
 * 3. WordPress test suite (modo integración) o return (modo unit)
 *
 * Para tests UNITARIOS puros:
 *   LTMS_UNIT_ONLY=true vendor/bin/phpunit --testsuite=unit
 *
 * @package LTMS\Tests
 */

declare( strict_types=1 );

// ══════════════════════════════════════════════════════════════════════════════════
// PASO 1: Solo constantes PHP puras – NUNCA funciones WP aquí.
// Brain\Monkey registrará __(), apply_filters(), etc. en setUp() de cada test.
// ══════════════════════════════════════════════════════════════════════════════════

if ( ! defined( 'ABSPATH' ) ) {
    $ltms_is_integration = getenv( 'LTMS_UNIT_ONLY' ) !== 'true';
    if ( $ltms_is_integration ) {
        define( 'ABSPATH', rtrim( getenv( 'WP_CORE_DIR' ) ?: '/tmp/wordpress', '/' ) . '/' );
    } else {
        define( 'ABSPATH', dirname( __DIR__ ) . '/' );
    }
}

// ══════════════════════════════════════════════════════════════════════════════════
// PASO 1b: Clases LTMS reales inline – ANTES del autoloader de Composer.
// ══════════════════════════════════════════════════════════════════════════════════

defined( 'AUTH_SALT' )        || define( 'AUTH_SALT',        str_repeat( 'ltms_test_salt_', 4 ) );
defined( 'SECURE_AUTH_SALT' ) || define( 'SECURE_AUTH_SALT', str_repeat( 'ltms_sec_salt__', 4 ) );

if ( ! class_exists( 'LTMS_Core_Config', false ) ) {
    require_once dirname( __DIR__ ) . '/includes/core/class-ltms-config.php';
}

if ( ! class_exists( 'LTMS_Core_Security', false ) ) {
    require_once dirname( __DIR__ ) . '/includes/core/class-ltms-security.php';
}

// ── Stub LTMS_API_Client_Interface ─────────────────────────────────────────────
if ( ! interface_exists( 'LTMS_API_Client_Interface', false ) ) {
    interface LTMS_API_Client_Interface {
        public function health_check(): array;
        public function get_provider_slug(): string;
    }
}

// ── Implementación real del cliente API (DR2-P1-14) ───────────────────────────
if ( ! class_exists( 'LTMS_Abstract_API_Client', false ) ) {
    require_once dirname( __DIR__ ) . '/includes/api/class-ltms-abstract-api-client.php';
}

// ══════════════════════════════════════════════════════════════════════════════════
// PASO 2: Composer autoloader (incluye Patchwork + Brain\Monkey)
// ══════════════════════════════════════════════════════════════════════════════════
$ltms_composer_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! file_exists( $ltms_composer_autoload ) ) {
    echo "\n❌  ERROR: vendor/autoload.php no encontrado.\n";
    echo "   Ejecuta: composer install --ignore-platform-reqs\n\n";
    exit( 1 );
}

require_once $ltms_composer_autoload;

// ── FIX: flush cache estático de LTMS_Core_Config después de Composer ──────────
if ( class_exists( 'LTMS_Core_Config' ) ) {
    LTMS_Core_Config::flush_cache();
}

// ══════════════════════════════════════════════════════════════════════════════════
// PASO 3: Modo Unit Only vs Integración
// ══════════════════════════════════════════════════════════════════════════════════
$ltms_unit_only = getenv( 'LTMS_UNIT_ONLY' ) === 'true'
    || ( defined( 'LTMS_TESTS_UNIT_ONLY' ) && LTMS_TESTS_UNIT_ONLY );

if ( $ltms_unit_only ) {
    echo "\n[LTMS Test Bootstrap] Modo: UNIT ONLY (sin WordPress)\n";

    defined( 'ARRAY_A' )           || define( 'ARRAY_A',           'ARRAY_A' );
    defined( 'ARRAY_N' )           || define( 'ARRAY_N',           'ARRAY_N' );
    defined( 'OBJECT' )            || define( 'OBJECT',            'OBJECT' );
    defined( 'OBJECT_K' )          || define( 'OBJECT_K',          'OBJECT_K' );
    defined( 'DAY_IN_SECONDS' )    || define( 'DAY_IN_SECONDS',    86400 );
    defined( 'HOUR_IN_SECONDS' )   || define( 'HOUR_IN_SECONDS',   3600 );
    defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
    defined( 'WEEK_IN_SECONDS' )   || define( 'WEEK_IN_SECONDS',   604800 );
    defined( 'MONTH_IN_SECONDS' )  || define( 'MONTH_IN_SECONDS',  2592000 );
    defined( 'YEAR_IN_SECONDS' )   || define( 'YEAR_IN_SECONDS',   31536000 );
    defined( 'WP_CONTENT_DIR' )    || define( 'WP_CONTENT_DIR',    dirname( __DIR__ ) . '/wp-content' );
    defined( 'WP_PLUGIN_DIR' )     || define( 'WP_PLUGIN_DIR',     WP_CONTENT_DIR . '/plugins' );
    defined( 'WPINC' )             || define( 'WPINC',             'wp-includes' );
    defined( 'DB_HOST' )           || define( 'DB_HOST',           '127.0.0.1' );
    defined( 'DB_NAME' )           || define( 'DB_NAME',           'test' );
    defined( 'DB_USER' )           || define( 'DB_USER',           'root' );
    defined( 'DB_PASSWORD' )       || define( 'DB_PASSWORD',       '' );

    // ── Stub $wpdb global ──────────────────────────────────────────────────────
    // FIX CI-RED-BASELINE: exponer un constructor de mock $wpdb limpio para que
    // LTMS_Unit_Test_Case::setUp pueda resetear $GLOBALS['wpdb'] entre tests.
    // Sin esto, tests que setean $GLOBALS['wpdb'] con mocks custom sin tearDown
    // (ej. AdminKycApproveAuditTest) dejan un mock "sucio" que tests siguientes
    // heredan vía global — causando 48 errors + 25 failures falsos en la suite
    // completa (TaxEngine, BookingManager, MediaGuard, PaymentOrchestrator, etc.
    // leían get_var() contaminado y devolvían 1.0 en vez de las tasas reales).
    if ( ! function_exists( 'ltms_tests_make_clean_wpdb' ) ) {
        function ltms_tests_make_clean_wpdb(): object {
            return new class {
                public string $prefix = 'wp_';
                public string $last_error = '';
                public function get_var( mixed $query = null ): mixed { return null; }
                public function get_results( mixed $query = null, string $output = 'OBJECT' ): array { return []; }
                public function get_row( mixed $query = null, string $output = 'OBJECT', int $y = 0 ): mixed { return null; }
                public function prepare( string $query, mixed ...$args ): string { return $query; }
                public function query( string $query ): int|bool { return false; }
                public function insert( string $table, array $data, mixed $format = null ): int|bool { return false; }
                public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|bool { return false; }
                public function delete( string $table, array $where, mixed $where_format = null ): int|bool { return false; }
                public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
                public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
            };
        }
    }
    if ( ! isset( $GLOBALS['wpdb'] ) ) {
        $GLOBALS['wpdb'] = ltms_tests_make_clean_wpdb();
    }

    // ── Stub WP_Error ──────────────────────────────────────────────────────────
    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            private string $code;
            private string $message;
            private mixed  $data;
            public function __construct( string $code = '', string $message = '', mixed $data = '' ) {
                $this->code    = $code;
                $this->message = $message;
                $this->data    = $data;
            }
            public function get_error_code(): string    { return $this->code; }
            public function get_error_message(): string { return $this->message; }
            public function get_error_data(): mixed     { return $this->data; }
        }
    }

    // ── Cargar clases fiscales ─────────────────────────────────────────────────
    $ltms_base = dirname( __DIR__ ) . '/includes';

    require_once $ltms_base . '/core/interfaces/interface-ltms-tax-strategy.php';
    require_once $ltms_base . '/business/strategies/class-ltms-tax-strategy-colombia.php';
    require_once $ltms_base . '/business/strategies/class-ltms-tax-strategy-mexico.php';
    require_once $ltms_base . '/business/class-ltms-tax-engine.php';

    // ── Utilidades y Logger ────────────────────────────────────────────────────
    require_once $ltms_base . '/core/utils/class-ltms-utils.php';
    require_once $ltms_base . '/core/class-ltms-logger.php';

    // ── Cargar clases de negocio ───────────────────────────────────────────────
    require_once $ltms_base . '/business/class-ltms-wallet.php';

    if ( ! class_exists( 'LTMS_Wallet' ) && class_exists( 'LTMS_Business_Wallet' ) ) {
        class_alias( 'LTMS_Business_Wallet', 'LTMS_Wallet' );
    }

    require_once $ltms_base . '/business/class-ltms-shipping-mode.php';

    // ── Comisiones ─────────────────────────────────────────────────────────────
    require_once $ltms_base . '/core/traits/trait-ltms-logger-aware.php';
    require_once $ltms_base . '/business/class-ltms-commission-strategy.php';
    require_once $ltms_base . '/frontend/class-ltms-seo-manager.php';

    if ( ! class_exists( 'LTMS_Seo_Manager' ) && class_exists( 'LTMS_SEO_Manager' ) ) {
        class_alias( 'LTMS_SEO_Manager', 'LTMS_Seo_Manager' );
    }

    // ── API Factory ────────────────────────────────────────────────────────────
    if ( ! interface_exists( 'LTMS_API_Client_Interface', false ) ) {
        require_once $ltms_base . '/core/interfaces/interface-ltms-api-client.php';
    }
    require_once $ltms_base . '/api/factories/class-ltms-api-factory.php';

    // ── Payment Orchestrator ───────────────────────────────────────────────────
    require_once $ltms_base . '/business/class-ltms-payment-orchestrator.php';

    // ── Referral Tree & Order Split ────────────────────────────────────────────
    require_once $ltms_base . '/business/class-ltms-referral-tree.php';
    require_once $ltms_base . '/business/class-ltms-order-split.php';

    // ── Sales Booster (FIX 403-SOCIALPROOF: SalesBoosterTest) ──────────────────
    require_once $ltms_base . '/business/class-ltms-sales-booster.php';

    // ── Frontend Assets (FIX-403-NONCE: FrontendAssetsNonceRefreshTest) ────────
    require_once $ltms_base . '/frontend/class-ltms-frontend-assets.php';

    // ── Constantes del plugin ──────────────────────────────────────────────────
    $plugin_root = dirname( __DIR__ ) . DIRECTORY_SEPARATOR;
    defined( 'LTMS_VERSION' )         || define( 'LTMS_VERSION',         '2.0.0' );
    defined( 'LTMS_DB_VERSION' )      || define( 'LTMS_DB_VERSION',      '2.0.0' );
    defined( 'LTMS_MIN_PHP' )         || define( 'LTMS_MIN_PHP',         '8.1' );
    defined( 'LTMS_MIN_WP' )          || define( 'LTMS_MIN_WP',          '6.0' );
    defined( 'LTMS_MIN_WC' )          || define( 'LTMS_MIN_WC',          '7.0' );
    defined( 'LTMS_PLUGIN_FILE' )     || define( 'LTMS_PLUGIN_FILE',     $plugin_root . 'lt-marketplace-suite.php' );
    defined( 'LTMS_PLUGIN_DIR' )      || define( 'LTMS_PLUGIN_DIR',      $plugin_root );
    defined( 'LTMS_PLUGIN_URL' )      || define( 'LTMS_PLUGIN_URL',      'http://localhost/wp-content/plugins/lt-marketplace-suite/' );
    defined( 'LTMS_PLUGIN_BASENAME' ) || define( 'LTMS_PLUGIN_BASENAME', 'lt-marketplace-suite/lt-marketplace-suite.php' );
    defined( 'LTMS_INCLUDES_DIR' )    || define( 'LTMS_INCLUDES_DIR',    $plugin_root . 'includes' . DIRECTORY_SEPARATOR );
    defined( 'LTMS_ASSETS_URL' )      || define( 'LTMS_ASSETS_URL',      'http://localhost/wp-content/plugins/lt-marketplace-suite/assets/' );
    defined( 'LTMS_TEMPLATES_DIR' )   || define( 'LTMS_TEMPLATES_DIR',   $plugin_root . 'templates' . DIRECTORY_SEPARATOR );
    defined( 'LTMS_LOG_DIR' )         || define( 'LTMS_LOG_DIR',         sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ltms-logs' . DIRECTORY_SEPARATOR );
    defined( 'LTMS_ENVIRONMENT' )     || define( 'LTMS_ENVIRONMENT',     'test' );
    defined( 'LTMS_COUNTRY' )         || define( 'LTMS_COUNTRY',         'CO' );
    defined( 'LTMS_ENCRYPTION_KEY' )  || define( 'LTMS_ENCRYPTION_KEY',  str_repeat( 'x', 32 ) );

    // PANEL-E2E-007: helper global ltms_asset_url() espejo del real (el plugin
    // principal no se carga en UNIT_ONLY, pero enqueue_assets() de AdminTest y
    // los views lo invocan). Misma lógica: .min en producción si el archivo existe.
    if ( ! function_exists( 'ltms_asset_url' ) ) {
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

    // ── Stubs de funciones WordPress usadas por Logger/Config ──────────────────
    if ( ! function_exists( 'is_email' ) ) {
        function is_email( string $email ): bool { return (bool) filter_var( $email, FILTER_VALIDATE_EMAIL ); }
    }
    if ( ! function_exists( 'sanitize_textarea_field' ) ) {
        function sanitize_textarea_field( string $str ): string { return $str; }
    }
    if ( ! function_exists( 'sanitize_url' ) ) {
        function sanitize_url( string $url ): string { return $url; }
    }
    if ( ! function_exists( 'home_url' ) ) {
        function home_url( string $path = '' ): string { return 'http://localhost' . $path; }
    }
    if ( ! function_exists( 'get_current_user_id' ) ) {
        /**
         * Stub de get_current_user_id. Retorna 0 por defecto, pero si un test
         * setea $GLOBALS['__ltms_current_uid'] (int), se usa ese valor —
         * permite testear handlers que dependen del caller ID sin poder
         * re-stubear la función (Patchwork ya está cargado).
         *
         * Aditivo: los tests existentes que no usan el global siguen
         * obteniendo 0 (comportamiento legacy).
         */
        function get_current_user_id(): int {
            return isset( $GLOBALS['__ltms_current_uid'] ) && is_int( $GLOBALS['__ltms_current_uid'] )
                ? $GLOBALS['__ltms_current_uid']
                : 0;
        }
    }
    if ( ! function_exists( 'wp_mkdir_p' ) ) {
        function wp_mkdir_p( string $dir ): bool { return is_dir( $dir ) || mkdir( $dir, 0755, true ); }

    }


    // ── Autoloader mínimo ──────────────────────────────────────────────────────
    if ( ! function_exists( 'ltms_load_autoloader' ) ) {
        function ltms_load_autoloader(): void {
            spl_autoload_register( function( string $class_name ): void {
                if ( strpos( $class_name, 'LTMS_' ) !== 0 ) return;
                $class_file   = strtolower( str_replace( '_', '-', $class_name ) );
                $parts        = explode( '-', $class_file );
                $filename     = 'class-' . $class_file . '.php';
                $two_part_map = [
                    'ltms-config'   => 'core/class-ltms-config.php',
                    'ltms-logger'   => 'core/class-ltms-logger.php',
                    'ltms-security' => 'core/class-ltms-security.php',
                    'ltms-kernel'   => 'core/class-ltms-kernel.php',
                    'ltms-utils'    => 'core/utils/class-ltms-utils.php',
                    'ltms-wallet'   => 'business/class-ltms-wallet.php',
                    'ltms-roles'    => 'roles/class-ltms-roles.php',
                    'ltms-admin'    => 'admin/class-ltms-admin.php',
                ];
                $alias_map = [
                    'LTMS_Config'   => 'LTMS_Core_Config',
                    'LTMS_Logger'   => 'LTMS_Core_Logger',
                    'LTMS_Security' => 'LTMS_Core_Security',
                    'LTMS_Kernel'   => 'LTMS_Core_Kernel',
                    'LTMS_Wallet'   => 'LTMS_Business_Wallet',
                ];
                if ( isset( $alias_map[ $class_name ] ) ) {
                    $real = $alias_map[ $class_name ];
                    if ( ! class_exists( $real ) ) { spl_autoload_call( $real ); }
                    if ( class_exists( $real ) && ! class_exists( $class_name ) ) { class_alias( $real, $class_name ); }
                    return;
                }
                if ( isset( $two_part_map[ $class_file ] ) ) {
                    $path = LTMS_INCLUDES_DIR . $two_part_map[ $class_file ];
                    if ( file_exists( $path ) ) { require_once $path; return; }
                }
                if ( count( $parts ) === 2 ) {
                    foreach ( [ $parts[1], 'core', 'business', 'frontend', 'admin', 'roles', 'api', 'shipping', 'gateway' ] as $dir ) {
                        $path = LTMS_INCLUDES_DIR . $dir . '/' . $filename;
                        if ( file_exists( $path ) ) { require_once $path; return; }
                    }
                }
                if ( count( $parts ) >= 3 ) {
                    $path = LTMS_INCLUDES_DIR . $parts[1] . '/' . $filename;
                    if ( file_exists( $path ) ) { require_once $path; return; }
                    foreach ( [ 'core', 'business', 'frontend', 'admin', 'api', 'shipping', 'gateway', 'roles' ] as $dir ) {
                        $path = LTMS_INCLUDES_DIR . $dir . '/' . $filename;
                        if ( file_exists( $path ) ) { require_once $path; return; }
                    }
                }
            } );
        }
    }

    // ── Stub WC_Payment_Gateway ────────────────────────────────────────────────
    if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
        class WC_Payment_Gateway {
            public string $id                 = '';
            public string $icon               = '';
            public bool   $has_fields         = false;
            public string $method_title       = '';
            public string $method_description = '';
            public array  $supports           = [];
            public string $title              = '';
            public string $description        = '';
            public string $enabled            = 'yes';
            protected array $form_fields      = [];
            protected array $settings         = [];
            public function init_form_fields(): void {}
            public function init_settings(): void {}
            public function process_admin_options(): void {}
            public function get_option( string $key, mixed $default = '' ): mixed { return $this->settings[ $key ] ?? $default; }
            public function set_option( string $key, mixed $value ): void { $this->settings[ $key ] = $value; }
            public function update_option( string $key, mixed $value ): void { $this->settings[ $key ] = $value; }
        }
    }

    // ── Stub WC_Product ────────────────────────────────────────────────────────
    if ( ! class_exists( 'WC_Product' ) ) {
        class WC_Product {
            protected int    $id    = 0;
            protected string $name  = '';
            protected string $sku   = '';
            protected array  $props = [];
            public function get_id(): int              { return $this->id; }
            public function get_name(): string         { return $this->name; }
            public function get_sku(): string          { return $this->sku; }
            public function set_id( int $id ): void    { $this->id = $id; }
            public function set_status( string $s ): void {}
            public function set_date_created( mixed $d ): void {}
            public function set_date_modified( mixed $d ): void {}
            public function set_name( string $n ): void { $this->name = $n; }
            public function set_slug( string $s ): void {}
            public function save(): int { return $this->id > 0 ? $this->id : 1; }
            public function get_prop( string $prop, string $context = 'view' ): mixed { return $this->props[ $prop ] ?? null; }
            public function set_prop( string $prop, mixed $value ): void { $this->props[ $prop ] = $value; }
        }
    }

    // ── Stub WC_Order ──────────────────────────────────────────────────────────
    if ( ! class_exists( 'WC_Order' ) ) {
        class WC_Order {
            public function get_id(): int                    { return 1; }
            public function get_billing_email(): string      { return ''; }
            public function get_billing_first_name(): string { return ''; }
            public function get_billing_last_name(): string  { return ''; }
            public function get_billing_phone(): string      { return ''; }
            public function get_total(): float               { return 0.0; }
            public function get_currency(): string           { return 'COP'; }
            public function get_order_number(): string       { return '1'; }
            public function get_items(): array               { return []; }
            public function get_shipping_total(): float      { return 0.0; }
            public function get_meta( string $key, bool $single = true ): mixed { return ''; }
            public function add_order_note( string $note ): int { return 1; }
            public function update_meta_data( string $key, mixed $value ): void {}
            public function save(): int                      { return 1; }
            public function update_status( string $status, string $note = '' ): bool { return true; }
        }
    }

    // ── Stub LTMS_Utils ────────────────────────────────────────────────────────
    if ( ! class_exists( 'LTMS_Utils', false ) ) {
        class LTMS_Utils {
            public static function format_phone_e164( string $phone, string $country = 'CO' ): string {
                return $phone;
            }
            public static function now_utc(): string {
                return gmdate( 'Y-m-d\TH:i:s\Z' );
            }
            public static function format_price( float $amount, string $currency = 'COP' ): string {
                return number_format( $amount, 2 ) . ' ' . $currency;
            }
        }
    }

    // ── Clase base de tests unitarios ──────────────────────────────────────────
    require_once __DIR__ . '/unit/class-ltms-unit-test-case.php';

    // Brain\Monkey se inicializa en cada test via setUp()/tearDown()
    return;
}

// ══════════════════════════════════════════════════════════════════════════════════
// MODO INTEGRACIÓN (con WordPress real)
// ══════════════════════════════════════════════════════════════════════════════════
$ltms_wp_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $ltms_wp_tests_dir ) {
    $ltms_possible_dirs = [
        '/tmp/wordpress-tests-lib',
        getenv( 'HOME' ) . '/wordpress-tests-lib',
        sys_get_temp_dir() . '/wordpress-tests-lib',
    ];
    foreach ( $ltms_possible_dirs as $dir ) {
        if ( $dir && is_dir( $dir ) ) {
            $ltms_wp_tests_dir = $dir;
            break;
        }
    }
}

if ( ! $ltms_wp_tests_dir || ! is_dir( $ltms_wp_tests_dir ) ) {
    echo "\n❌  ERROR: WP Test Suite no encontrada.\n";
    echo "   Ejecuta primero:\n";
    echo "   bash bin/install-wp-tests.sh wordpress_test root root 127.0.0.1 latest\n";
    echo "   O exporta: export WP_TESTS_DIR=/ruta/a/wordpress-tests-lib\n\n";
    exit( 1 );
}

echo "\n[LTMS Test Bootstrap] WP Tests Dir: {$ltms_wp_tests_dir}\n";

$ltms_wp_tests_config = $ltms_wp_tests_dir . '/wp-tests-config.php';
if ( ! file_exists( $ltms_wp_tests_config ) ) {
    ltms_bootstrap_generate_wp_config( $ltms_wp_tests_dir );
}

// ── FIX: PHPUnit Polyfills – requerido por WP test suite ──────────────────────
$ltms_polyfills_autoload = dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
if ( file_exists( $ltms_polyfills_autoload ) ) {
    require_once $ltms_polyfills_autoload;
} else {
    defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' )
        || define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );
}

require_once $ltms_wp_tests_dir . '/includes/functions.php';
tests_add_filter( 'muplugins_loaded', 'ltms_bootstrap_load_plugin' );
require $ltms_wp_tests_dir . '/includes/bootstrap.php';

echo "[LTMS Test Bootstrap] WordPress cargado. Iniciando tests...\n\n";

// ── Cargar clase base de tests de integración ──────────────────────────────────
require_once __DIR__ . '/integration/class-ltms-integration-test-case.php';

function ltms_bootstrap_load_plugin(): void {
    $wc_plugin = ltms_bootstrap_find_woocommerce();
    if ( $wc_plugin ) {
        echo "[LTMS Bootstrap] Cargando WooCommerce desde: {$wc_plugin}\n";
        require_once $wc_plugin;
    } else {
        echo "[LTMS Bootstrap] ⚠     WooCommerce no encontrado.\n";
        ltms_bootstrap_stub_woocommerce();
    }
    $ltms_plugin_file = dirname( __DIR__ ) . '/lt-marketplace-suite.php';
    if ( ! file_exists( $ltms_plugin_file ) ) {
        echo "❌  ERROR: Plugin principal no encontrado: {$ltms_plugin_file}\n";
        exit( 1 );
    }
    if ( ! defined( 'ABSPATH' ) ) {
        define( 'ABSPATH', trailingslashit( getenv( 'WP_CORE_DIR' ) ?: '/tmp/wordpress' ) );
    }
    require_once $ltms_plugin_file;
    echo "[LTMS Bootstrap] Plugin LTMS cargado. v" . ( defined( 'LTMS_VERSION' ) ? LTMS_VERSION : '?' ) . "\n";
}

function ltms_bootstrap_find_woocommerce(): string|false {
    $wp_core = getenv( 'WP_CORE_DIR' ) ?: '/tmp/wordpress';
    foreach ( [
        $wp_core . '/wp-content/plugins/woocommerce/woocommerce.php',
        dirname( __DIR__, 3 ) . '/woocommerce/woocommerce.php',
        dirname( __DIR__ ) . '/vendor/woocommerce/woocommerce/woocommerce.php',
    ] as $path ) {
        if ( file_exists( $path ) ) { return $path; }
    }
    return false;
}

function ltms_bootstrap_stub_woocommerce(): void {
    if ( ! function_exists( 'WC' ) ) {
        function WC(): object {
            static $i = null;
            if ( null === $i ) { $i = new stdClass(); $i->version = '8.0.0-stub'; }
            return $i;
        }
    }
    defined( 'WC_VERSION' ) || define( 'WC_VERSION', '8.0.0-stub' );
    defined( 'WC_ABSPATH' ) || define( 'WC_ABSPATH', '/tmp/wc-stub/' );
}

function ltms_bootstrap_generate_wp_config( string $tests_dir ): void {
    $db_name   = getenv( 'WP_TESTS_DB_NAME' )      ?: 'wordpress_test';
    $db_user   = getenv( 'WP_TESTS_DB_USER' )      ?: 'root';
    $db_pass   = getenv( 'WP_TESTS_DB_PASS' )      ?: 'root';
    $db_host   = getenv( 'WP_TESTS_DB_HOST' )      ?: '127.0.0.1';
    $table_pfx = getenv( 'WP_TESTS_TABLE_PREFIX' ) ?: 'wptests_';
    $wp_core   = getenv( 'WP_CORE_DIR' )           ?: '/tmp/wordpress';
    $config    = "<?php\ndefine('ABSPATH','{$wp_core}/');\ndefine('DB_NAME','{$db_name}');\ndefine('DB_USER','{$db_user}');\ndefine('DB_PASSWORD','{$db_pass}');\ndefine('DB_HOST','{$db_host}');\ndefine('DB_CHARSET','utf8');\ndefine('DB_COLLATE','');\n\$table_prefix='{$table_pfx}';\ndefine('WP_TESTS_DOMAIN','example.org');\ndefine('WP_TESTS_EMAIL','admin@example.org');\ndefine('WP_TESTS_TITLE','LTMS Test Site');\ndefine('WP_PHP_BINARY','php');\ndefine('WPLANG','');\ndefine('WP_DEBUG',true);\n";
    file_put_contents( $tests_dir . '/wp-tests-config.php', $config );
    echo "[LTMS Bootstrap] wp-tests-config.php generado.\n";
}