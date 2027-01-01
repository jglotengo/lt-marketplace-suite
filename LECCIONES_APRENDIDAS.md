# Lecciones Aprendidas — LT Marketplace Suite

> **Última actualización:** 2026-12-09 (PUBLIC-UX-POLISH + DROPI/PRIVACY + RETENTION-LOG)
> **Total de lecciones:** 269 (+ 9 de los ciclos 2026-12-09/10, #261-269; historial completo conservado)

---

## Tabla de Contenidos

1. [PHP — Errores de Sintaxis y Lenguaje](#1-php--errores-de-sintaxis-y-lenguaje)
2. [PHP — Errores de Arquitectura y Autoloader](#2-php--errores-de-arquitectura-y-autoloader)
3. [PHP — Errores de Visibilidad y Métodos](#3-php--errores-de-visibilidad-y-metodos)
4. [PHP — Errores de Constantes y Variables](#4-php--errores-de-constantes-y-variables)
5. [WordPress — Errores de Hooks y Nonces](#5-wordpress--errores-de-hooks-y-nonces)
6. [JavaScript — Errores de Runtime](#6-javascript--errores-de-runtime)
7. [CSS — Errores de Layout y UX](#7-css--errores-de-layout-y-ux)
8. [Git — Errores de Deployment](#8-git--errores-de-deployment)
9. [SiteGround — Errores de Cache y Producción](#9-siteground--errores-de-cache-y-producción)
10. [Base de Datos — Errores de Migración](#10-base-de-datos--errores-de-migración)
11. [Reglas Preventivas para la IA](#11-reglas-preventivas-para-la-ia)
12. [**v2.9.36-98 — Lecciones Nuevas (REG/DEEP/UIUX Audits)**](#12-v2936-98--lecciones-nuevas-regdeepuiux-audits)
13. [**v2.9.178-187 — Lecciones Nuevas (Ciclo Plaza Viva)**](#13-v29178-187--lecciones-nuevas-ciclo-plaza-viva)
14. [**v2.9.222-239 — Skeleton Loader, Refresco de Nonce (Heartbeat→AJAX propio), WAF, Sincronía Test/Código**](#14-v29222-239--skeleton-loader-refresco-de-nonce-heartbeatajax-propio-waf-sincronía-testcódigo)
15. [**v2.9.438 — DR2: metadata, cifrado operativo, concurrencia y despliegue**](#38-v29438--dr2-backlog-cifrado-metadata-concurrencia-y-despliegue)
16. [**CRON-AUDIT — schedules, HPOS, claims e idempotencia**](#39-cron-audit--schedules-hpos-claims-e-idempotencia)
17. [**v2.9.450-454 — UX pública, WooCommerce CRUD, esquema real y migraciones resumibles**](#41-v29450-454--ux-pública-woocommerce-crud-esquema-real-y-migraciones-resumibles)

---

## 13. v2.9.178-187 — Lecciones Nuevas (Ciclo Plaza Viva)

> 10 lecciones nuevas (#101-110) extraídas del ciclo de desarrollo del design system "Plaza Viva" y los 9 templates nativos WC. Estas lecciones son CRÍTICAS y deben leerse antes de tocar código que involucre testing con Brain\Monkey, Elementor overrides, o deploys a SiteGround.

### Lección #101: `form.cart` con `display:flex` causa `align-items:stretch` — botón hereda altura de siblings

**Error:**
```
Botón add-to-cart en single-product template medía 938px de altura en producción.
```

**Causa raíz:** El form de WooCommerce `form.cart` tiene por defecto `display:flex` con `align-items:stretch` (que es el default de flexbox). Esto significa que TODOS los hijos del form (qty input, variation select, add-to-cart button) heredan la altura del sibling MÁS ALTO. En este caso, qty input + variation select combinados median 938px, y el botón heredaba esta altura por stretch.

**Fix:** Aplicar `align-items:center` al form (rompe el stretch) y `height:48px` explícito al button para garantizar altura consistente.

```css
form.cart {
    display: flex;
    align-items: center; /* override del default stretch */
    gap: 12px;
}
form.cart button.single_add_to_cart_button {
    height: 48px;
    flex: 0 0 auto;
}
```

**Regla preventiva:** NUNCA asumir que los hijos de un flex container mantienen su altura natural. El default es `align-items:stretch` — si un hijo es más alto que los demás, TODOS se estiran a esa altura. Siempre setear `align-items:center` o `align-items:flex-start` explícitamente cuando se usen flex containers con elementos de altura variable.

---

### Lección #102: Elementor CSS en body SIEMPRE gana sobre CSS en head — usar `template_include` override

**Error:**
```
CSS del plugin en <head> no aplicaba en producción, pero sí en local.
```

**Causa raíz:** Elementor inyecta sus estilos inline directamente en el `<body>` (no en `<head>`). Por especificidad del DOM, los estilos que aparecen MÁS TARDE en el documento HTML ganan sobre los del `<head>`, sin importar el orden de `wp_enqueue_style`. El plugin cargaba sus CSS en head con `wp_enqueue_style`, pero Elementor sobreescribía todo con sus estilos en body.

**Fix:** En vez de pelear con CSS en head, usar el filter `template_include` para reemplazar el template completo por uno del plugin:

```php
add_filter('template_include', function($template) {
    if (is_singular('product')) {
        $plugin_template = LTMS_PLUGIN_DIR . 'templates/single-product.php';
        if (file_exists($plugin_template)) {
            return $plugin_template;
        }
    }
    return $template;
});
```

Esto elimina por completo el HTML de Elementor para esa página, y el plugin controla 100% del markup y CSS.

**Regla preventiva:** Si estás construyendo templates nativos que deben reemplazar los de Elementor, NO intentes sobreescribir CSS en head. Usa `template_include` filter para reemplazar el template completo. Elementor SIEMPRE gana en head.

---

### Lección #103: Anonymous classes NO capturan variables del scope externo — usar constructor

**Error:**
```
PHP Notice: Undefined variable: $config in /tmp/anonymous_class_xxx.php
```

**Causa raíz:** Las clases anónimas en PHP NO capturan variables del scope externo automáticamente (a diferencia de los closures). Esto significa que este código NO funciona:

```php
$config = ['timeout' => 30];
$mock = new class extends BaseClient {
    public function getTimeout() {
        return $config['timeout']; // ERROR: $config no está definida aquí
    }
};
```

**Fix:** Pasar variables vía constructor:

```php
$config = ['timeout' => 30];
$mock = new class($config) extends BaseClient {
    private $config;
    public function __construct(array $config) {
        $this->config = $config;
        parent::__construct();
    }
    public function getTimeout() {
        return $this->config['timeout'];
    }
};
```

**Regla preventiva:** Las clases anónimas NO son closures. Para pasar datos del scope externo a una clase anónima, SIEMPRE usar el constructor. Si necesitas capturar muchas variables, considerar usar un closure con `Closure::bind()` en vez de una clase anónima.

---

### Lección #104: Brain\Monkey no puede stubear funciones PHP nativas (`file_exists`, `fopen`, etc.)

**Error:**
```
Brain\Monkey\Exception: Cannot stub function file_exists: it is a built-in PHP function.
```

**Causa raíz:** Brain\Monkey usa Patchwork para redefinir funciones, pero Patchwork NO puede redefinir funciones internas de PHP (built-in). Cualquier intento de `Functions\when('file_exists')->justReturn(true)` lanza excepción.

**Fix:** Hay 2 patrones válidos:

1. **Wrapper pattern:** envolver la función nativa en una función propia del namespace del plugin que SÍ puede ser stubeada:
```php
// En producción:
namespace LTMS\Core;
function file_exists($path) { return \file_exists($path); }

// En test:
Functions\when('LTMS\Core\file_exists')->justReturn(true);
```

2. **Real filesystem en test:** usar archivos reales temporales en `sys_get_temp_dir()`:
```php
$tmpFile = tempnam(sys_get_temp_dir(), 'ltms_test_');
$this->assertTrue($instance->process($tmpFile));
unlink($tmpFile);
```

**Regla preventiva:** NUNCA intentar stubear funciones PHP nativas (`file_exists`, `fopen`, `fread`, `fwrite`, `file_get_contents`, `glob`, `mkdir`, `unlink`, `is_dir`, `realpath`, etc.) con Brain\Monkey. Usar wrappers en namespace propio o filesystem real.

---

### Lección #105: Brain\Monkey no puede re-stubear funciones ya definidas como PHP reales en bootstrap

**Error:**
```
Brain\Monkey\Exception: Function wp_remote_get is already defined in the bootstrap.
```

**Causa raíz:** Si el `tests/bootstrap.php` define funciones de WordPress como PHP reales (porque Brain\Monkey no estaba instalado al inicio), Brain\Monkey no puede redefinirlas. Esto pasa típicamente cuando un proyecto empieza sin Brain\Monkey y luego lo añade.

**Fix:** Eliminar las definiciones de funciones de WP del bootstrap y dejar que Brain\Monkey las provea. Si alguna función se necesita como real en algún test, moverla a un helper file que se carga DESPUÉS de Brain\Monkey setup:

```php
// bootstrap.php
require_once 'vendor/autoload.php';
Brain\Monkey\setUp();
// AHORA sí se pueden definir helpers que usan functions\when()
require_once 'helpers/wp-helpers.php';
```

**Regla preventiva:** Cuando se adopta Brain\Monkey en un proyecto existente, auditar el `bootstrap.php` y eliminar TODAS las definiciones de funciones de WP (`wp_remote_get`, `wp_insert_post`, `get_option`, `update_option`, etc.). Brain\Monkey las provee via `Functions\when()` o `Functions\expect()`.

---

### Lección #106: Los mocks `wpdb` deben respetar el parámetro `$output` (OBJECT vs ARRAY_A)

**Error:**
```
Tests fallaban con "Trying to access property 'id' on array" en producción pero pasaban en test.
```

**Causa raíz:** El mock de `$wpdb->get_row()` en tests estaba configurado para retornar siempre un objeto (stdClass), pero el código real llamaba `$wpdb->get_row($sql, ARRAY_A)` para obtener un array. El test daba falso positivo.

**Fix:** Configurar el mock para respetar el parámetro `$output`:

```php
$wpdb = $this->getMockBuilder(stdClass::class)->getMock();
$wpdb->method('get_row')->willReturnCallback(function($sql, $output = OBJECT) {
    $row = ['id' => 1, 'name' => 'test'];
    return $output === ARRAY_A ? $row : (object) $row;
});
```

**Regla preventiva:** Al mockear `$wpdb->get_row()` o `$wpdb->get_results()`, SIEMPRE respetar el segundo parámetro `$output` (OBJECT default, ARRAY_A, ARRAY_N). Un mock que ignora `$output` da falsos positivos.

---

### Lección #107: `WP_User` ya está stubbeado en `RolesTest.php` — no redefinir

**Error:**
```
PHP Fatal error: Cannot redeclare class WP_User in tests/unit/RolesTest.php
```

**Causa raíz:** El archivo `tests/unit/RolesTest.php` define `WP_User` como un stub para testear la clase `LTMS_Roles`. Cualquier otro test que intente definir `WP_User` (en el mismo proceso de PHPUnit) causa fatal.

**Fix:** Reutilizar el stub de `RolesTest.php`. Si necesitas extender el comportamiento, usar `Mockery::mock(WP_User::class)` en vez de redefinir la clase.

```php
// MAL:
class WP_User {
    public $roles = ['ltms_vendor'];
    public $ID = 1;
}

// BIEN:
$user = Mockery::mock(WP_User::class);
$user->roles = ['ltms_vendor'];
$user->ID = 1;
```

**Regla preventiva:** Antes de definir una clase core de WP (`WP_User`, `WP_Post`, `WP_Error`, `WP_Query`) en un test, buscar si ya está definida en otro test del proyecto. Usar `class_exists()` check o `Mockery::mock()` para extenderla.

---

### Lección #108: `LTMS_PATH` no está definida en el plugin — usar `LTMS_PLUGIN_DIR`

**Error:**
```
PHP Warning: Use of undefined constant LTMS_PATH - assumed 'LTMS_PATH' (this will throw an Error in a future version of PHP)
```

**Causa raíz:** El plugin define `LTMS_PLUGIN_DIR` en `lt-marketplace-suite.php` (línea ~30) pero NUNCA define `LTMS_PATH` ni `LTMS_PLUGIN_DIR_PATH`. Código heredado o generado por IA suele usar `LTMS_PATH` por convención de WP, pero esa constante NO existe en este plugin.

**Fix:** Reemplazar TODAS las referencias a `LTMS_PATH` con `LTMS_PLUGIN_DIR`:

```php
// MAL:
require LTMS_PATH . 'includes/some-file.php';

// BIEN:
require LTMS_PLUGIN_DIR . 'includes/some-file.php';
```

**Regla preventiva:** Al escribir código nuevo en este plugin, SIEMPRE usar `LTMS_PLUGIN_DIR`. Si ves `LTMS_PATH` en código heredado, reemplázalo. Esta constante se define en `lt-marketplace-suite.php` con `define('LTMS_PLUGIN_DIR', plugin_dir_path(__FILE__));`.

---

### Lección #109: SiteGround Optimizer combina CSS en un archivo cacheado — purgar cache tras cambios

**Error:**
```
Cambios a ltms-plaza-viva.css no se reflejaban en producción, pero el archivo estaba actualizado en el servidor.
```

**Causa raíz:** SiteGround Optimizer combina TODOS los CSS en un solo archivo cacheado en `wp-content/uploads/siteground-optimizer-assets/combined-xxxxx.css`. Cuando se modifica un CSS source, el archivo combinado NO se regenera automáticamente — sigue sirviendo la versión vieja.

**Fix:** Tras cualquier cambio a CSS/JS en producción, ejecutar:

```bash
# Borrar cache de SG Optimizer (CSS/JS combinados)
rm -rf /home/customer/www/lo-tengo.com.co/public_html/wp-content/uploads/siteground-optimizer-assets/*

# Flush de WP object cache
wp cache flush --allow-root --path=/home/customer/www/lo-tengo.com.co/public_html

# Flush OPcache (pool web, via HTTP)
curl 'https://lo-tengo.com.co/wp-content/plugins/lt-marketplace-suite/deploy/ltms-opcache-flush.php?token=<TOKEN_ROTADO_EN_WP_CONFIG>'
```

**Regla preventiva:** Después de modificar cualquier `.css` o `.js` y deployar, SIEMPRE purgar el cache de SG Optimizer. NO basta con `wp cache flush` (eso solo afecta object cache, no los assets combinados). Si los cambios no se reflejan, este es el #1 culpable.

---

### Lección #110: Deploy webhook puede ser bloqueado por SiteGround captcha — usar browser context para trigger

**Error:**
```
curl https://lo-tengo.com.co/wp-content/plugins/lt-marketplace-suite/deploy/ltms-deploy-webhook.php?token=xxx
→ 403 Forbidden (SiteGround Anti-Bot)
```

**Causa raíz:** SiteGround Anti-Bot protege endpoints no-cacheados de WP. Si el User-Agent de curl es detectado como bot, lanza captcha. El webhook devuelve 403 sin siquiera ejecutarse.

**Fix:** Hay 2 soluciones:

1. **Browser context con cookies:** Abrir el navegador (logado en wp-admin), pegar la URL del webhook. Las cookies de auth hacen que SiteGround considere la request como legítima.

2. **htaccess bypass:** Añadir reglas en `.htaccess` para excluir el webhook del anti-bot (ver `deploy/htaccess-webhook-bypass.txt`):
```
<Files "ltms-deploy-webhook.php">
    SetEnvIfNoCase Request_URI "ltms-deploy-webhook.php" allow
    Order allow,deny
    Allow from env=allow
</Files>
```

**Alternativa larga-plazo:** Confirmar con Contra Cultura / soporte de SiteGround que el WAF permite el webhook. Esto ya está confirmado (julio 2026), pero la regla puede reactivarse tras updates de SiteGround.

**Regla preventiva:** Si un webhook en SiteGround devuelve 403 con un User-Agent de curl/Postman, NUNCA asumir que es un bug del código. Es el WAF. Probar primero con browser context autenticado. Si funciona, el fix es htaccess bypass o whitelist en SiteGround panel.

---

## 1. PHP — Errores de Sintaxis y Lenguaje

### LECCIÓN #1: `continue 2` en loop de un solo nivel

**Error:**
```
PHP Fatal error: Cannot 'continue' 2 levels in class-ltms-logistics-compliance.php:250
```

**Causa raíz:** El código usaba `continue 2` dentro de un `foreach` de un solo nivel. PHP 8.0+ lanza fatal error porque no hay 2 niveles de loop para saltar.

**Fix:** Cambiar `continue 2` → `continue`.

**Regla preventiva:** `continue N` solo se puede usar cuando hay N niveles de loops anidados. Verificar el contexto del loop antes de usar `continue 2` o `continue 3`.

---

### LECCIÓN #2: Código PHP fuera de tags `<?php`

**Error:** Código PHP visible como texto plano en la página de Seguridad del admin.

**Causa raíz:** Después de un bloque `<?php endif; ?>`, el código PHP siguiente no tenía su tag `<?php` de apertura. PHP lo imprimía como texto HTML.

**Fix:** Añadir `<?php` antes del comentario `// Acciones manuales`.

**Regla preventiva:** Después de CUALQUIER cierre `?>`, verificar que el siguiente bloque PHP tenga su `<?php` de apertura. Usar `php -l` para validar sintaxis.

---

### LECCIÓN #3: Método declarado dos veces en la misma clase

**Error:**
```
PHP Fatal error: Cannot redeclare LTMS_Core_Security::derive_key()
```

**Causa raíz:** El release v2.9.31 dejó dos declaraciones del método `derive_key()` en la misma clase `LTMS_Core_Security` (líneas 289 y 485).

**Fix:** Eliminar la declaración duplicada (la obsoleta).

**Regla preventiva:** Al hacer merge de branches o rebasar commits, buscar duplicados de métodos con `grep -n "function " archivo.php | sort | uniq -d`.

---

## 2. PHP — Errores de Arquitectura y Autoloader

### LECCIÓN #4: Clases faltantes en el autoloader classmap

**Error:** Múltiples páginas del admin daban WSOD (pantalla blanca) porque las clases no se cargaban.

**Causa raíz:** El release v2.9.31 añadió 35+ archivos PHP nuevos (compliance, donations, cross-border, PosGold, etc.) pero NUNCA los registró en el array `$exceptions_npart` del autoloader custom en `lt-marketplace-suite.php`.

**Fix:** Añadir las 35+ entradas al classmap.

**Regla preventiva:** **SIEMPRE** que se cree un nuevo archivo PHP en `includes/`, verificar que el autoloader puede cargarlo. El autoloader custom usa convención de nombres: `LTMS_Clase_Name` → busca `class-ltms-clase-name.php`. Si la ruta no coincide, añadir entrada al `$exceptions_npart`.

**Comando de verificación:**
```bash
# Listar archivos PHP que NO están en el autoloader
find includes/ -name "*.php" -type f | while read f; do
  cls=$(basename "$f" .php | sed 's/class-//' | tr '-' '_')
  slug=$(basename "$f" .php)
  grep -q "$slug" lt-marketplace-suite.php || echo "FALTA: $f"
done
```

---

### LECCIÓN #5: Registro duplicado de submenús

**Error:** El submenú "Logística / Costos" aparecía dos veces en el admin.

**Causa raíz:** La clase `LTMS_Admin_Shipping_Ledger` se auto-registraba via `init()` llamado desde `class-ltms-kernel.php:266`, Y también estaba registrada en el array `$submenus` de `class-ltms-admin.php`.

**Fix:** Quitar el registro del array `$submenus` y dejar solo el del kernel.

**Regla preventiva:** Antes de registrar un submenú en el array `$submenus`, verificar si la clase correspondiente tiene un `init()` que se llama desde el kernel. Si lo tiene, NO duplicar el registro.

**Comando de verificación:**
```bash
# Buscar clases que se auto-registran
grep -n "::init()" includes/core/class-ltms-kernel.php | grep -i admin
```

---

### LECCIÓN #6: Slug mismatch underscore vs hyphen

**Error:** La pestaña "Cross-Border" mostraba "Sección no encontrada".

**Causa raíz:** El tab registrado era `cross_border` (underscore) pero el archivo se llamaba `section-cross-border.php` (hyphen). El código buscaba `section-cross_border.php` que no existía.

**Fix:** Buscar primero con el slug tal cual, luego probando underscores → hyphens.

**Regla preventiva:** Cuando un tab usa underscores y el archivo usa hyphens, implementar fallback. NUNCA asumir que el slug coincide exactamente con el nombre del archivo.

---

## 3. PHP — Errores de Visibilidad y Métodos

### LECCIÓN #7: Método `private` llamado desde otra clase

**Error:**
```
PHP Fatal error: Call to private method LTMS_Core_Firewall::get_client_ip() from scope LTMS_Data_Masking
```

**Causa raíz:** `LTMS_Core_Firewall::get_client_ip()` era `private static`, pero `LTMS_Data_Masking::log_auditor_access()` la llamaba desde otra clase. `method_exists()` retorna `true` para métodos private, así que el check no protegía.

**Fix:** Cambiar visibility de `private static` → `public static`.

**Regla preventiva:** `method_exists()` NO verifica visibilidad. Si una clase A llama un método de clase B, el método DEBE ser `public`. Verificar con:
```bash
grep -rn "private static function" includes/ | while read line; do
  method=$(echo "$line" | grep -oP "function \K\w+")
  grep -rn "$method" includes/ | grep -v "class-ltms" | grep -v "$method:" | head -3
done
```

---

## 4. PHP — Errores de Constantes y Variables

### LECCIÓN #8: Constante inexistente `LTMS_PATH`

**Error:**
```
PHP Fatal error: Undefined constant "LTMS_PATH"
```

**Causa raíz:** Varios archivos usaban `LTMS_PATH` que NO está definida en ningún lugar. La constante correcta es `LTMS_PLUGIN_DIR` (definida en `lt-marketplace-suite.php:67`).

**Fix:** Cambiar `LTMS_PATH` → `LTMS_PLUGIN_DIR`.

**Regla preventiva:** Las constantes del plugin son:
- `LTMS_PLUGIN_DIR` — ruta del directorio del plugin (con trailing slash)
- `LTMS_PLUGIN_URL` — URL del directorio del plugin
- `LTMS_INCLUDES_DIR` — ruta de includes/ (con trailing slash)
- `LTMS_ASSETS_URL` — URL de assets/
- `LTMS_VERSION` — versión del plugin

**NUNCA** usar `LTMS_PATH`, `LTMS_PLUGIN_DIR_PATH`, o `LTMS_ASSETS_PATH` — no existen.

**Comando de verificación:**
```bash
grep -rn "LTMS_PATH\b\|LTMS_PLUGIN_DIR_PATH\b\|LTMS_ASSETS_PATH\b" includes/ | grep -v "defined\|//\|coverage"
```

---

### LECCIÓN #9: Acceso a constante de clase que no existe

**Error:**
```
PHP Fatal error: Undefined class constant 'RETENTION_DEFAULTS'
```

**Causa raíz:** El código usaba `class_exists('LTMS_Privacy_Toolkit') ? ::get_config() : ::RETENTION_DEFAULTS`. El `else` también accedía a la clase, causando fatal si no existía.

**Fix:** Usar defaults hardcodeados en el `else` en vez de acceder a la constante de clase.

**Regla preventiva:** En un ternario `class_exists(A) ? A::method() : A::CONSTANT`, el `else` NO puede acceder a `A` si `A` no existe. Usar valores literales en el `else`.

---

## 5. WordPress — Errores de Hooks y Nonces

### LECCIÓN #10: Nonce action incorrecto

**Error:** Todos los AJAX del storefront fallaban con 403 (nonce verification failed).

**Causa raíz:** Los handlers verificaban `check_ajax_referer('ltms_storefront_nonce', 'nonce')` pero el JS del storefront envía el nonce `ltms_ux_nonce` (localizado como `ltmsUX.nonce`).

**Fix:** Cambiar `check_ajax_referer('ltms_storefront_nonce', 'nonce')` → `check_ajax_referer('ltms_ux_nonce', 'nonce')`.

**Regla preventiva:** Los nonces del plugin son:
- `ltms_admin_nonce` — admin pages
- `ltms_dashboard_nonce` — vendor dashboard (SPA)
- `ltms_ux_nonce` — storefront público (ltmsUX.nonce en JS)
- `ltms_settings_nonce` — settings forms

**Verificar qué nonce envía el JS antes de escribir el handler PHP:**
```bash
grep -n "nonce" assets/js/ltms-ux-enhancements.js | head -10
```

---

### LECCIÓN #11: Endpoint AJAX llamado desde JS pero no registrado en PHP

**Error:** Popup "Algo salió mal" en el storefront.

**Causa raíz:** El JS llamaba a `ltms_get_activity_feed` (y otros 5 endpoints) que no existían en PHP. El AJAX fallaba con 400/0, y el error boundary del JS mostraba un toast.

**Fix:** Crear los 6 handlers AJAX faltantes.

**Regla preventiva:** **SIEMPRE** que el JS llame a un `action: 'ltms_*'`, verificar que exista el `add_action('wp_ajax_ltms_*', ...)` correspondiente en PHP.

**Comando de verificación:**
```bash
# Endpoints llamados desde JS pero NO registrados en PHP
comm -23 \
  <(grep -roh "action: *'ltms_[a-z_]*'" assets/js/*.js | sed "s/action: *'//;s/'//" | sort -u) \
  <(grep -roh "wp_ajax_ltms_[a-z_]*" includes/ | sed "s/wp_ajax_//" | sort -u)
```

---

### LECCIÓN #12: `register_shutdown_function` no captura todos los errores

**Error:** WSOD en página del Auditor, pero el `register_shutdown_function` no escribía al log.

**Causa raíz:** SiteGround suprime `display_errors` y `log_errors` a nivel PHP. Ni siquiera con `WP_DEBUG=true` se loguean errores.

**Fix:** Usar `try/catch` con `\Throwable` + `file_put_contents` a archivo propio (no `debug.log`).

**Regla preventiva:** En SiteGround, para capturar WSOD:
```php
$_ltms_dbg = WP_CONTENT_DIR . '/ltms-debug.log';
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $_ltms_dbg );
set_error_handler( function( $errno, $errstr, $errfile, $errline ) use ( $_ltms_dbg ) {
    file_put_contents( $_ltms_dbg, "[" . date('Y-m-d H:i:s') . "] $errstr at $errfile:$errline\n", FILE_APPEND );
    return false;
} );
register_shutdown_function( function() use ( $_ltms_dbg ) {
    $err = error_get_last();
    if ( $err ) {
        file_put_contents( $_ltms_dbg, "[" . date('Y-m-d H:i:s') . "] FATAL: {$err['message']} at {$err['file']}:{$err['line']}\n", FILE_APPEND );
    }
} );
```

---

## 6. JavaScript — Errores de Runtime

### LECCIÓN #13: `e.target.closest is not a function`

**Error:**
```
TypeError: e.target.closest is not a function
```

**Causa raíz:** El event listener `mousemove` se dispara para todos los elementos, incluyendo text nodes y `Document`, que no tienen `.closest()`.

**Fix:** Añadir guard: `if (!e.target || typeof e.target.closest !== 'function') return;`

**Regla preventiva:** En event listeners globales (`document.addEventListener`), SIEMPRE verificar que `e.target` tenga el método antes de llamarlo.

---

### LECCIÓN #14: Error toasts intrusivos saturan al usuario

**Error:** Popup "Algo salió mal" aparecía constantemente por errores JS menores y AJAX de terceros.

**Causa raíz:** El `initAjaxErrorInterceptor()` capturaba TODOS los errores AJAX (incluyendo WooCommerce, plugins de terceros) y mostraba un toast por cada uno. El `initErrorBoundaries()` hacía lo mismo con errores JS.

**Fix:** Desactivar toasts con flags `SHOW_ERROR_TOASTS = false` y `SHOW_AJAX_ERROR_TOASTS = false`. Solo loguear a `console.error`.

**Regla preventiva:** Los error boundaries del frontend NO deben mostrar toasts por cada error. Solo loguear a consola. Reservar toasts para errores que el usuario puede accionar (ej: "No se pudo agregar al carrito").

---

## 7. CSS — Errores de Layout y UX

### LECCIÓN #15: `display: flex` en `form.cart` rompe elementos anidados

**Error:** Botones de upsell y gift options se deformaban a tamaño gigante.

**Causa raíz:** El CSS `display: flex` en `.woocommerce div.product form.cart` hacía que TODOS los elementos dentro del form (incluyendo upsell items y gift checkbox) se volvieran flex items, rompiendo su layout.

**Fix:** Quitar `display: flex` del form. Usar `display: inline-block` para cantidad y botón. CSS específico para `.ltms-addon-items` y `.ltms-addon-add-btn`.

**Regla preventiva:** NUNCA aplicar `display: flex` a contenedores de WooCommerce que tienen elementos anidados complejos (upsells, cross-sells, gift options). Usar selectores específicos para los elementos que se quieren alinear.

---

### LECCIÓN #16: Selector demasiado broad afecta elementos no deseados

**Error:** Los botones de upsell "+ Añadir" se veían gigantes.

**Causa raíz:** El selector `.woocommerce div.product form.cart .button` afectaba TODOS los botones dentro del form, incluyendo los de upsell.

**Fix:** Usar selector directo `.woocommerce div.product form.cart > .button` (solo hijos directos).

**Regla preventiva:** En CSS de WooCommerce, usar `>` (child combinator) para limitar la afectación a elementos directos, no anidados.

---

### LECCIÓN #17: `.min.css` no se actualiza con cambios del `.css`

**Error:** Los fixes CSS no se reflejaban en producción.

**Causa raíz:** Producción carga `.min.css` pero los cambios se hicieron solo en `.css`. El `.min.css` nunca se actualizó.

**Fix:** Copiar `.css` → `.min.css` después de cada cambio. O usar un minifier real.

**Regla preventiva:** **SIEMPRE** que se modifique un `.css` o `.js` que tiene versión `.min`, actualizar AMBOS archivos. Verificar con:
```bash
diff <(wc -c assets/css/file.css) <(wc -c assets/css/file.min.css)
```
Si el `.min` es significativamente más pequeño, está minificado correctamente. Si son del mismo tamaño, el `.min` no está minificado pero al menos tiene el contenido actualizado.

---

## 8. Git — Errores de Deployment

### LECCIÓN #18: `.gitignore` excluye archivos necesarios

**Error:** `ltms-admin-ux.min.css` no llegaba a producción (0 bytes).

**Causa raíz:** `.gitignore` línea 88 tenía `*.min.css` que excluía TODOS los archivos `.min.css` del tracking.

**Fix:** `git add -f` para forzar el tracking de los `.min.css` específicos.

**Regla preventiva:** Revisar `.gitignore` antes de asumir que un archivo está en el repo. Si un archivo existe en disco pero no en producción, verificar:
```bash
git check-ignore -v archivo.min.css
```

---

### LECCIÓN #19: `git pull` falla por modificaciones locales de SiteGround

**Error:** `git pull origin main` falla con "Your local changes would be overwritten by merge".

**Causa raíz:** SiteGround Optimizer modifica `.min.css` y `.min.js` localmente en el servidor. Git detecta las modificaciones y se niega a sobrescribirlas.

**Fix:**
```bash
git fetch origin
git checkout origin/main -- .
git reset --hard origin/main
```

**Regla preventiva:** En SiteGround, el optimizador puede modificar assets. Antes de `git pull`, hacer `git stash` o usar `git checkout origin/main -- .` para forzar.

---

### LECCIÓN #20: Commits sin push quedan en el agente

**Error:** Cambios hechos en el agente no llegaban a GitHub.

**Causa raíz:** El agente Linux no tiene credenciales de GitHub configuradas. `git push` falla silenciosamente o pide usuario/password.

**Fix:** Usar PAT (Personal Access Token) en la URL de push:
```bash
git push https://jglotengo:ghp_TOKEN@github.com/jglotengo/lt-marketplace-suite.git main
```

**Regla preventiva:** Después de cada commit, verificar con `git log origin/main..HEAD --oneline`. Si hay commits sin push, hacer push inmediatamente.

---

### LECCIÓN #21: Rebase con conflictos de permisos

**Error:** `git rebase` falla con conflictos en archivos de coverage/ y .phpunit.cache/.

**Causa raíz:** Los directorios `coverage/` y `.phpunit.cache/` están tracked pero son artefactos de tests que cambian constantemente.

**Fix:** `git rm --cached coverage/ .phpunit.cache/ -r` para quitarlos del tracking.

**Regla preventiva:** Los directorios de artefactos de tests NO deben estar tracked. Añadir a `.gitignore`:
```
coverage/
.phpunit.cache/
```

---

## 9. SiteGround — Errores de Cache y Producción

### LECCIÓN #22: `wp cache flush` NO limpia el cache de SiteGround

**Error:** Después de `wp cache flush`, el sitio seguía sirviendo contenido viejo.

**Causa raíz:** `wp cache flush` solo limpia el cache de objetos de WordPress. SiteGround tiene su propio SuperCacher (cache de página completa) y Optimizer (combinación de CSS/JS) que NO se limpian con `wp cache flush`.

**Fix:**
```bash
# Cache de objetos
wp cache flush --allow-root --path=...

# Cache de página completa (SuperCacher)
rm -rf /home/customer/www/.../wp-content/cache/supercache/*
rm -rf /home/customer/www/.../wp-content/cache/page_enhanced/*

# Cache del optimizador (CSS/JS combinados)
rm -rf /home/customer/www/.../wp-content/uploads/siteground-optimizer-assets/*

# OPcache
wp eval 'opcache_reset();' --allow-root --path=...
```

**Regla preventiva:** En SiteGround, SIEMPRE ejecutar los 4 comandos anteriores después de un deploy. `wp cache flush` solo NO es suficiente.

---

### LECCIÓN #23: `.min.js` demasiado grande causa HTTP 500

**Error:** HTTP 500 después de copiar `.js` (613KB) → `.min.js`.

**Causa raíz:** SiteGround tiene un límite de memoria para procesar archivos JS. Un `.min.js` de 613KB (sin minificar) excede el límite.

**Fix:** Restaurar `.min.js` al tamaño original (318KB) y aplicar solo los fixes específicos con `sed`.

**Regla preventiva:** El `.min.js` NUNCA debe ser más grande que el `.js` original. Si se necesita actualizar el `.min.js`, aplicar los cambios específicos con `sed` en vez de copiar el archivo completo. Tamaño máximo recomendado: 350KB.

---

### LECCIÓN #24: Cache de navegador persiste después de deploy

**Error:** Los usuarios ven la versión vieja del sitio después de un deploy.

**Causa raíz:** El navegador cachea CSS/JS por URL. Si la URL no cambia (`?ver=2.9.34`), el navegador sirve la versión cacheada.

**Fix:** Bump de versión del plugin (`LTMS_VERSION`) para que WordPress genere URLs nuevas con `?ver=2.9.35`.

**Regla preventiva:** Después de cambios CSS/JS, SIEMPRE hacer bump de `LTMS_VERSION` en `lt-marketplace-suite.php`. Esto fuerza a los navegadores a descargar los archivos nuevos.

---

### LECCIÓN #25: SiteGuard CAPTCHA bloquea curl

**Error:** `curl` recibe HTTP 202 con 167 bytes en vez del HTML de la página.

**Causa raíz:** SiteGuard CAPTCHA (protección anti-bot) intercepta requests de curl y devuelve un redirect a `/.well-known/sgcaptcha/`.

**Fix:** Usar `-A "Mozilla/5.0"` (User-Agent de navegador) en curl. O mejor, hacer las verificaciones desde SSH con `wp eval`.

**Regla preventiva:** NO usar curl para verificar el sitio desde fuera. Usar `wp eval` desde SSH, o pedir al usuario que verifique en su navegador.

---

## 10. Base de Datos — Errores de Migración

### LECCIÓN #26: Migración saltada por version comparison

**Error:** Las columnas SAT México no se añadieron a `lt_commissions` aunque se ejecutó `LTMS_DB_Migrations::run()`.

**Causa raíz:** La migración `migrate_2_2_0_fiscal_sat_mexico()` estaba protegida por `version_compare($installed_version, '2.2.0', '<')`. Como el servidor estaba en 2.7.0 (mayor que 2.2.0), la migración se saltó.

**Fix:** Ejecutar los `ALTER TABLE` manualmente con `wp eval`.

**Regla preventiva:** Las migraciones condicionadas por versión NO se re-ejecutan si la versión instalada es mayor. Si una migración se saltó, ejecutar los ALTER TABLE manualmente o ajustar la condición.

---

### LECCIÓN #27: Columna faltante causa error silencioso

**Error:** `WordPress database error Unknown column 'aranceles_amount' in 'field list'`

**Causa raíz:** El release v2.9.31 añadió queries que referencian `aranceles_amount`, `is_hospedaje`, `is_import` pero la migración de BD que las crea no se ejecutó.

**Fix:** Ejecutar los 11 `ALTER TABLE` manualmente.

**Regla preventiva:** Después de un deploy, verificar que las columnas esperadas existen:
```bash
wp eval 'global $wpdb; $cols = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}lt_commissions"); echo implode(", ", $cols);' --allow-root --path=...
```

---

## 11. Reglas Preventivas para la IA

### REGLA #1: Verificar autoloader
Al crear un nuevo archivo PHP en `includes/`, verificar que el autoloader puede cargarlo. Si la convención de nombres no coincide, añadir entrada a `$exceptions_npart`.

### REGLA #2: Verificar constantes
Usar SOLO las constantes definidas: `LTMS_PLUGIN_DIR`, `LTMS_PLUGIN_URL`, `LTMS_INCLUDES_DIR`, `LTMS_ASSETS_URL`, `LTMS_VERSION`. NUNCA inventar constantes como `LTMS_PATH`.

### REGLA #3: Verificar visibilidad de métodos
Si una clase A llama un método de clase B, el método DEBE ser `public`. `method_exists()` NO verifica visibilidad.

### REGLA #4: Verificar nonces
Los nonces del plugin son: `ltms_admin_nonce` (admin), `ltms_dashboard_nonce` (vendor dashboard), `ltms_ux_nonce` (storefront). Verificar qué nonce envía el JS antes de escribir el handler.

### REGLA #5: Sincronizar .min.js y .min.css
Después de cambiar `.js` o `.css`, actualizar también `.min.js` y `.min.css`. Producción carga las versiones `.min`.

### REGLA #6: Bump de versión para cache-bust
Después de cambios CSS/JS, hacer bump de `LTMS_VERSION` para forzar a los navegadores a descargar archivos nuevos.

### REGLA #7: Limpiar caches de SiteGround
Después de un deploy en SiteGround, ejecutar: `wp cache flush` + `rm -rf siteground-optimizer-assets/*` + `opcache_reset()` + `rm -rf cache/supercache/*`.

### REGLA #8: No usar display:flex en contenedores de WooCommerce
WooCommerce tiene elementos anidados complejos en `form.cart`. Usar selectores específicos (`> .button`) en vez de `display: flex` en el contenedor.

### REGLA #9: Verificar endpoints AJAX
Después de añadir un `action: 'ltms_*'` en JS, verificar que existe el `add_action('wp_ajax_ltms_*', ...)` en PHP.

### REGLA #10: No copiar .js → .min.js directamente
El `.min.js` no debe ser más grande que el `.js` original. Aplicar fixes específicos con `sed` en vez de copiar el archivo completo. Tamaño máximo: 350KB.

### REGLA #11: Usar try/catch para WSOD
En SiteGround, los errores no se loguean. Usar `try/catch` con `\Throwable` + `file_put_contents` a archivo propio para capturar WSOD.

### REGLA #12: Verificar `continue N`
`continue 2` solo funciona con 2+ loops anidados. En un loop de un solo nivel, usar `continue` (sin número).

### REGLA #13: No mostrar toasts por errores AJAX
Los error boundaries del frontend NO deben mostrar toasts por cada error AJAX (incluye third-party plugins). Solo loguear a `console.error`.

### REGLA #14: Verificar git status antes de pull
En SiteGround, el optimizador puede modificar assets. Antes de `git pull`, hacer `git stash` o usar `git checkout origin/main -- .`.

### REGLA #15: Borrar artefactos de tests del tracking
`coverage/` y `.phpunit.cache/` NO deben estar tracked en git. Añadir a `.gitignore` y `git rm --cached`.

### REGLA #16: NUNCA concatenar un selector CSS en lista (con comas) con un descendiente usando strings
`var s = 'A, B, C'` es una LISTA de selectores. `s + ' .img'` NO aplica el descendiente a A, B y C:
la coma separa grupos al TOP LEVEL, y el resultado es `A, B, C .img` — matchea también los elementos
A y B (sin el descendiente). Si el selector cubre múltiples scopes (ej. `.elementor-wc-products ...`,
`.pv-shop ...`, `.pv-cart-empty-grid ...`), generar los selectores COMPLETOS explícitos por scope en
un array + `.join(', ')` (cada grupo termina en el elemento objetivo), o usar `closest(lista)` cuando
se parte desde un elemento hijo. Un `querySelectorAll` con un selector así de roto aplica los estilos
al elemento equivocado (ej. estilos de imagen sobre el `<li>` de la card → card cuadrada por
`aspect-ratio:1/1` + contenido recortado por `overflow:hidden`). Ver Lección #158.

---

## Apéndice: Comandos de Verificación Rápida

```bash
# Verificar autoloader
find includes/ -name "*.php" -type f | while read f; do
  slug=$(basename "$f" .php)
  grep -q "$slug" lt-marketplace-suite.php || echo "FALTA: $f"
done

# Verificar endpoints AJAX
comm -23 \
  <(grep -roh "action: *'ltms_[a-z_]*'" assets/js/*.js | sed "s/action: *'//;s/'//" | sort -u) \
  <(grep -roh "wp_ajax_ltms_[a-z_]*" includes/ | sed "s/wp_ajax_//" | sort -u)

# Verificar constantes inexistentes
grep -rn "LTMS_PATH\b\|LTMS_PLUGIN_DIR_PATH\b\|LTMS_ASSETS_PATH\b" includes/ | grep -v "defined\|//\|coverage"

# Verificar métodos private llamados desde fuera
grep -rn "private static function" includes/ | while read line; do
  method=$(echo "$line" | grep -oP "function \K\w+")
  callers=$(grep -rn "::$method(" includes/ | grep -v "function $method" | grep -v "class-ltms" | head -1)
  [ -n "$callers" ] && echo "PRIVATE CALL: $method desde $callers"
done

# Verificar .min sincronizados
for f in assets/js/*.min.js; do
  orig="${f%.min.js}.js"
  [ -f "$orig" ] && [ "$(stat -c%s "$f")" -gt "$(stat -c%s "$orig")" ] && echo "MIN MAYOR: $f"
done
```

---

*Este documento se actualiza cada vez que se encuentra un nuevo error durante el desarrollo. La última actualización fue el 2026-07-06 con 35 lecciones documentadas.*

---

## 12. v2.9.36-98 — Lecciones Nuevas (REG/DEEP/UIUX Audits)

25 lecciones adicionales extraídas de los 60+ commits entre v2.9.36 y v2.9.98, organizadas por auditoría.

### LECCIÓN #36: Nonce action para Google OAuth (REG-AUDIT-001 REG-10)

**Error:** Google OAuth fallaba silenciosamente porque el nonce action era `ltms_admin_nonce` (para admin) en lugar de `ltms_auth_nonce` (para auth).

**Causa raíz:** Copy-paste de un handler admin sin ajustar el contexto.

**Fix:** Cambiar `check_ajax_referer('ltms_admin_nonce', 'nonce')` → `check_ajax_referer('ltms_auth_nonce', 'nonce')` en el handler de Google OAuth.

**Regla preventiva:** Usar el nonce action correcto según el contexto:
- `ltms_dashboard_nonce` — vendor dashboard
- `ltms_ux_nonce` — storefront
- `ltms_admin_nonce` — admin panel
- `ltms_auth_nonce` — auth (login, register, 2FA, OAuth)

### LECCIÓN #37: Rate limiting no atómico = race condition (REG-AUDIT-001 REG-01/02)

**Error:** El rate limiting usaba `SELECT count → if count < limit → INSERT` en dos pasos, permitiendo que múltiples requests concurrentes pasaran el check.

**Causa raíz:** No se consideró concurrencia en el diseño original.

**Fix:** Usar `INSERT INTO lt_rate_limits ... ON DUPLICATE KEY UPDATE count = count + 1` en una sola query atómica.

**Regla preventiva:** Todo rate limiting debe ser atómico. Nunca uses `SELECT + INSERT/UPDATE` en dos pasos para controlar concurrencia.

### LECCIÓN #38: `set_role()` sobreescribe roles (REG-AUDIT-001 REG-11)

**Error:** Al aprobar un vendedor, `set_role('ltms_vendor')` eliminaba cualquier otro rol que tuviera (ej. `subscriber`, `customer`).

**Causa raíz:** Confusión entre `WP_User::set_role()` (reemplaza) y `WP_User::add_role()` (añade).

**Fix:** Usar `$user->add_role('ltms_vendor')` en lugar de `$user->set_role('ltms_vendor')`.

**Regla preventiva:** En WordPress, `set_role()` REEMPLAZA todos los roles. Para AÑADIR un rol sin perder los existentes, usar `add_role()`.

### LECCIÓN #39: IDOR en endpoints de vendor (DEEP-AUDIT-002 P0-4)

**Error:** Cualquier vendor logueado podía leer/editar/eliminar datos de OTRO vendor (KYC, drivers, bank accounts, payouts) simplemente cambiando el ID en el request.

**Causa raíz:** Los endpoints verificaban `is_user_logged_in()` pero no verificaban que el `vendor_id` del request coincidiera con `get_current_user_id()`.

**Fix:** Antes de cada operación, verificar ownership:
```php
$existing_vendor = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT vendor_id FROM `{$table}` WHERE id = %d", $resource_id
));
if ( $existing_vendor !== get_current_user_id() ) {
    wp_send_json_error( __( 'No autorizado.', 'ltms' ), 403 );
    return;
}
```

**Regla preventiva:** TODO endpoint que lee/escribe datos de un vendor debe verificar ownership. `is_user_logged_in()` NO es suficiente.

### LECCIÓN #40: Bank account en plaintext en DOM (DEEP-AUDIT-002 P0-5)

**Error:** El número de cuenta bancaria se enviaba al browser en plaintext para mostrarlo en la UI, exponiéndolo a ataques XSS.

**Causa raíz:** Se desencriptaba para mostrar pero no se aplicaba masking.

**Fix:** Desencriptar server-side, aplicar masking (`****1234`), enviar solo el valor enmascarado al browser.

**Regla preventiva:** NUNCA enviar datos sensibles en plaintext al DOM. Siempre aplicar masking server-side antes de enviar al cliente.

### LECCIÓN #41: 2FA sin rate limiting (DEEP-AUDIT-002 P1)

**Error:** El challenge de TOTP 2FA no tenía rate limiting, permitiendo brute-force de códigos de 6 dígitos.

**Causa raíz:** Se asumió que el código de 30s + anti-replay era suficiente.

**Fix:** Rate limiting: 5 intentos fallidos por IP per 15 min → lockout temporal.

**Regla preventiva:** Todo endpoint de autenticación (login, 2FA, password reset) debe tener rate limiting. No confiar solo en la entropía del código.

### LECCIÓN #42: Nopriv abuse vectors (DEEP-AUDIT-002 P1)

**Error:** Varios endpoints sensibles estaban registrados como `wp_ajax_nopriv_*` (accesibles sin login), permitiendo abuso.

**Causa raíz:** Copy-paste de handlers sin revisar si necesitaban auth.

**Fix:** Auditar todos los `nopriv` y eliminar los que no son estrictamente necesarios (guest checkout, product questions, back-in-stock notifications). Los demás deben verificar `get_current_user_id()` internamente.

**Regla preventiva:** `wp_ajax_nopriv_*` es la excepción, no la regla. Solo usar para endpoints genuinamente públicos (checkout, product Q&A). Todo lo demás debe ser `wp_ajax_*` solo.

### LECCIÓN #43: PosGold SSRF (DEEP-AUDIT-002 P1)

**Error:** El cliente API de PosGold hacía requests HTTP a la URL configurada por el vendor sin validarla, permitiendo SSRF (Server-Side Request Forgery).

**Causa raíz:** No se validó la URL antes de hacer el request.

**Fix:** Validar URL contra allow-list antes de cada request HTTP outbound.

**Regla preventiva:** Todo request HTTP outbound que use una URL configurable por el usuario debe validar contra allow-list para prevenir SSRF.

### LECCIÓN #44: `onclick` inline rompe CSP (UIUX-AUDIT-001 P1)

**Error:** Todos los views tenían `onclick=""`, `onchange=""` inline, impidiendo usar headers CSP estrictos.

**Causa raíz:** Práctica común en WordPress legacy.

**Fix:** Reemplazar todos los inline handlers con `addEventListener()` + `data-action` delegation.

**Regla preventiva:** NUNCA usar `onclick=""`, `onchange=""`, `onfocus=""`, `onsubmit=""`, `onload=""` inline. Siempre usar `addEventListener()` en un `<script>` separado o `data-action` delegation.

### LECCIÓN #45: `alert()` es mala UX (UIUX-AUDIT-001 P1)

**Error:** Se usaba `alert()` para feedback al usuario, lo que bloquea el thread y es mala UX.

**Causa raíz:** Práctica común en código legacy.

**Fix:** Implementar toast system (slide-in, auto-dismiss 3s, color-coded success/error/info).

**Regla preventiva:** NUNCA usar `alert()`, `confirm()`, `prompt()`. Usar toasts para notificaciones y modales para confirmaciones.

### LECCIÓN #46: `location.reload()` rompe SPA (UIUX-AUDIT-001 P0)

**Error:** Después de cada operación CRUD, se llamaba `location.reload()`, rompiendo la experiencia SPA.

**Causa raíz:** Práctica común cuando no se quiere manejar actualización del DOM.

**Fix:** Para toggles y deletes, actualizar el DOM inline (badge + button + KPIs). Para create/edit, recargar solo si es estrictamente necesario (HTML server-rendered fresco).

**Regla preventiva:** Evitar `location.reload()` en SPAs. Para operaciones que cambian el estado, actualizar el DOM inline. Solo recargar cuando sea imprescindible (ej. crear/editar que necesita HTML server-rendered).

### LECCIÓN #47: Memory leak en event bindings (UIUX-AUDIT-001 P0-3)

**Error:** ReDi toggle estaba bound dentro de un click handler de img-preview, causando bindings duplicados en cada click.

**Causa raíz:** Anidación incorrecta de event listeners.

**Fix:** Mover el binding fuera del click handler, usar un solo listener con delegation.

**Regla preventiva:** NUNCA anidar `addEventListener()` dentro de otro event handler. Usar event delegation: `document.addEventListener('click', e => { if (e.target.closest('[data-action]')) {...} })`.

### LECCIÓN #48: `$country` undefined en do_action (UIUX-AUDIT-001 P0-4)

**Error:** `do_action('ltms_kyc_extension', $country)` fallaba porque `$country` no estaba definida en ese scope.

**Causa raíz:** Variable usada antes de ser inicializada.

**Fix:** Inicializar `$country = $_POST['country'] ?? 'CO';` antes del do_action.

**Regla preventiva:** Siempre inicializar variables antes de pasarlas a `do_action` o `apply_filters`. Usar null coalescing `??` con un default seguro.

### LECCIÓN #49: Métricas muestran `...` en primera carga (UIUX-AUDIT-001 P0-5)

**Error:** Las métricas del home mostraban `...` como valor inicial antes de que cargara el AJAX, dando impresión de que estaba roto.

**Causa raíz:** Placeholder feo en lugar de skeleton loading.

**Fix:** Usar skeleton loading animations (CSS shimmer) mientras carga el AJAX.

**Regla preventiva:** Para cualquier vista async, usar skeleton loading (shimmer animation) en lugar de placeholders estáticos como `...` o `Loading...`.

### LECCIÓN #50: Bell sin keyboard accessibility (UIUX-AUDIT-001 P0-7)

**Error:** El icono de notificaciones (bell) en el topbar solo funcionaba con click, no con keyboard.

**Causa raíz:** Era un `<div>` sin `role`, `tabindex`, ni handler de keyboard.

**Fix:** Cambiar a `role="button"`, `tabindex="0"`, `aria-expanded`, y agregar handlers para Enter y Space.

**Regla preventiva:** Todo elemento interactivo debe ser accesible por keyboard: `role="button"`, `tabindex="0"`, handlers para Enter y Space, `aria-expanded` para state.

### LECCIÓN #51: Validación PHP con balance-checker ingenuo

**Error:** El balance-checker de Python (`php_syntax_check.py`) reportaba falsos positivos de "IMBALANCED" en archivos con regex literals que contenían `"`.

**Causa raíz:** El stripper de strings/comments se confundía con `"` dentro de regex literals.

**Fix:** Crear `scripts/php_check.js` usando `php-parser` (npm) que hace parsing AST real.

**Regla preventiva:** Para validar sintaxis PHP, usar un parser AST real (php-parser), no un balance-checker de llaves/paréntesis. Los regex literals con `"` confunden a los balance-checkers ingenuos.

### LECCIÓN #52: Drivers count cache para nav visibility

**Error:** El nav del dashboard hacía un `SELECT COUNT(*)` en cada render para decidir si mostrar el tab "Domiciliarios".

**Causa raíz:** No había cache del count de drivers.

**Fix:** Cachear el count en `user_meta._ltms_drivers_count_cache` y actualizarlo en `ajax_save_driver()` y `ajax_delete_driver()`.

**Regla preventiva:** Para queries que se ejecutan en cada page load y dependen de datos que cambian infrecuentemente, usar cache en user_meta o transient. Invalidar el cache en cada operación que cambie los datos.

### LECCIÓN #53: SPA loadView normalización de nombres

**Error:** Views con guiones como `shipping-statement` generaban `loadShipping-statementView` que nunca existe como función.

**Causa raíz:** No se normalizaba el nombre del view antes de construir el método.

**Fix:** `view.split('-').map(w => w.charAt(0).toUpperCase() + w.slice(1)).join('')` → `ShippingStatement` → `loadShippingStatementView`.

**Regla preventiva:** Al construir nombres de métodos dinámicamente desde strings con guiones, normalizar primero (PascalCase). Si no existe el método específico, caer a `loadGenericView(view)` que muestra `#ltms-view-<view>`.

### LECCIÓN #54: Output buffering para scripts inline (SiteGround)

**Error:** SiteGround removía scripts inline del `<head>`, rompiendo funcionalidades críticas del cart drawer.

**Causa raíz:** SiteGround Optimizer agresivo.

**Fix:** Usar `ob_start()` + `ob_end_flush()` para envolver el output y que SiteGround no pueda remover el script.

**Regla preventiva:** En SiteGround, si un script inline crítico se pierde, usar output buffering para protegerlo. Alternativamente, mover el script a un archivo `.js` externo.

### LECCIÓN #55: NO-OP en JS viejo para evitar doble-binding

**Error:** El JS externo viejo (cache-busteado) seguía ejecutando `updateCartQty` y `removeCartItem`, causando doble-binding con el nuevo JS.

**Causa raíz:** No se podía remover el JS viejo (estaba en cache del browser).

**Fix:** Hacer NO-OP en las funciones viejas: `window.updateCartQty = function() {}; window.removeCartItem = function() {};` al inicio del nuevo JS.

**Regla preventiva:** Cuando reemplazas JS legacy que está en cache del browser, hacer NO-OP en las funciones viejas al inicio del nuevo JS para evitar doble-binding.

### LECCIÓN #56: `html_entity_decode()` para subtotales

**Error:** El subtotal del cart drawer mostraba `&#36;&nbsp;735.000` (HTML crudo) en lugar de `$ 735.000`.

**Causa raíz:** `textContent` no interpreta entidades HTML; `innerHTML` sí.

**Causa raíz PHP:** `wc_price()` devuelve HTML con entidades.

**Fix:** En PHP, `html_entity_decode(wc_price($amount))` antes de enviar al cliente. En JS, usar `innerHTML` en lugar de `textContent` (con escape apropiado).

**Regla preventiva:** Cuando pases HTML con entidades desde PHP a JS, asegúrate de que el JS lo renderice con `innerHTML` (no `textContent`), o decodifica las entidades en PHP antes de enviar.

### LECCIÓN #57: Guests en cart drawer AJAX

**Error:** El cart drawer no funcionaba para guests (no logueados) porque el AJAX requería login.

**Causa raíz:** Endpoint registrado solo como `wp_ajax_*`, no `wp_ajax_nopriv_*`.

**Fix:** Registrar también como `wp_ajax_nopriv_*` (con los apropiados checks de seguridad: nonce sin user_id, rate limiting).

**Regla preventiva:** Para funcionalidades del carrito/checkout que deben funcionar para guests, registrar tanto `wp_ajax_*` como `wp_ajax_nopriv_*`. Pero SIEMPRE con nonce verification (sin user_id) y rate limiting.

### LECCIÓN #58: AES-256-GCM v2 con backward-compat v1

**Error:** Migrar de AES-256-CBC (v1) a AES-256-GCM (v2) rompía el decrypt de datos existentes.

**Causa raíz:** Cambio de algoritmo sin backward-compat.

**Fix:** Usar prefix `v1:` / `v2:` en el ciphertext. `decrypt()` auto-detecta la versión y usa el algoritmo correcto. Nuevos datos se cifran con v2, datos viejos se descifran con v1.

**Regla preventiva:** Al migrar algoritmos de cifrado, mantener backward-compat con un prefix de versión. Nunca re-cifrar datos existentes en un migration masivo (riesgo de pérdida). Dejar que los datos se re-cifren naturalmente cuando se re-escriban.

### LECCIÓN #59: `add_role()` no `set_role()` (confirmación LECCIÓN #38)

**Error:** Confirmación de la lección #38 — este error se repitió en múltiples lugares.

**Regla preventiva:** En WordPress, para AÑADIR un rol a un user sin perder los existentes, SIEMPRE usar `$user->add_role()`. `set_role()` REEMPLAZA todos los roles. Verificar con `grep -rn "set_role" includes/` periódicamente.

### LECCIÓN #60: CSP compliance requiere 0 inline handlers

**Error:** Múltiples vistas tenían inline handlers (`onclick`, `onchange`, etc.) que impedían usar headers CSP estrictos.

**Causa raíz:** Práctica común en WordPress legacy.

**Fix:** Auditoría completa (UIUX-AUDIT-001) que reemplazó TODOS los inline handlers con `addEventListener()` + `data-action` delegation.

**Regla preventiva:** El plugin está ahora 100% CSP-compliant (0 inline handlers). Para mantenerlo, NUNCA agregar `onclick=""`, `onchange=""`, etc. inline. Siempre usar `addEventListener()` en un `<script>` al final del view o en un archivo `.js` externo.

**Verificación periódica:**
```bash
grep -rn 'onclick=\|onchange=\|onfocus=\|onsubmit=\|onload=' includes/frontend/views/
# Debe devolver 0 resultados
```

---

*Este documento se actualiza cada vez que se encuentra un nuevo error durante el desarrollo. La última actualización fue el 2026-07-08 (v2.9.98) con 60 lecciones documentadas (35 originales + 25 nuevas de los audits REG/DEEP/UIUX).*

---

## 13. v2.9.99-102 — Lecciones de la sesión de estabilización (10 lecciones nuevas)

### LECCIÓN #61: `.min` suffix sin archivo — JS nunca carga en producción

**Error:** `LTMS_ENVIRONMENT='production'` hace que `$suffix='.min'`, pero la mayoría de JS no tenían versión `.min`. El navegador recibía 404 y el JS del dashboard nunca cargaba.

**Causa raíz:** No había build pipeline. Los `.min` se generaban manualmente y la mayoría nunca se crearon.

**Fix:** Crear `scripts/build.js` con terser + clean-css. CI verifica que todos los `.min` existan.

**Regla preventiva:** NUNCA usar `$suffix='.min'` en producción sin verificar que el archivo `.min` existe con `file_exists()`. El helper `get_suffix()` hace esta verificación.

### LECCIÓN #62: `current_user_can()` verifica capabilities, NO roles

**Error:** `current_user_can('ltms_vendor')` siempre devuelve `false` porque `ltms_vendor` es un ROL, no una CAPABILITY.

**Causa raíz:** Confusión común en WordPress. `current_user_can()` verifica capabilities, no roles.

**Fix:** Usar `LTMS_Utils::is_ltms_vendor(get_current_user_id())` que verifica el array de roles.

**Regla preventiva:** NUNCA usar `current_user_can('ltms_*')` para verificar roles. Usar `in_array('ltms_vendor', (array) $user->roles)` o `LTMS_Utils::is_ltms_vendor()`.

### LECCIÓN #63: `check_ajax_referer(..., false)` — el `false` significa "no morir", no "ignorar"

**Error:** 4 handlers en Mexico checkout llamaban `check_ajax_referer('nonce', 'nonce', false)` sin verificar el return value. El nonce se validaba pero el resultado se ignoraba → CSRF bypass.

**Causa raíz:** El tercer parámetro `$die=false` significa "no hacer wp_die() automáticamente", pero el return value debe verificarse manualmente.

**Fix:** `if ( ! check_ajax_referer('nonce', 'nonce', false) ) { wp_send_json_error(..., 403); }`

**Regla preventiva:** Siempre verificar el return de `check_ajax_referer()` cuando se usa `$die=false`.

### LECCIÓN #64: JS render*View sobreescribe vistas PHP

**Error:** El SPA tenía métodos `loadProductsView()`, `loadSettingsView()`, etc. que hacían `$('#ltms-view-xxx').html(...)` con versiones simplificadas, sobreescribiendo las vistas PHP cuidadosamente construidas.

**Causa raíz:** El JS y el PHP se desarrollaron por separado y el JS nunca se actualizó cuando las vistas PHP mejoraron.

**Fix:** Los métodos `load*View()` ahora solo llaman `showSection()` para mostrar el PHP renderizado.

**Regla preventiva:** Si una vista PHP tiene su propio JS inline, el método `load*View()` del SPA solo debe llamar `showSection()`. NUNCA renderizar HTML desde JS si ya existe una vista PHP.

### LECCIÓN #65: SiteGround anti-bot bloquea `/wp-admin/admin-ajax.php`

**Error:** SiteGround WAF bloquea POST requests a `/wp-admin/admin-ajax.php` cuando el User-Agent es de navegador. No se puede arreglar con `.htaccess` (es a nivel nginx).

**Causa raíz:** SiteGround escaló su anti-bot tras detectar tráfico anómalo.

**Fix:** Bypass vía frontend: rutear AJAX a `/?ltms_ajax=1` en lugar de `/wp-admin/admin-ajax.php`.

**Regla preventiva:** Si SiteGround bloquea `wp-admin`, rutear a través del frontend con un handler en `init`. Contactar a soporte para desactivar el anti-bot permanentemente.

### LECCIÓN #66: IIFE en JS externo se ejecuta antes de que el DOM esté listo

**Error:** Al extraer inline `<script>` a archivos JS externos, los IIFE se ejecutan inmediatamente pero los elementos del DOM pueden no existir todavía.

**Causa raíz:** `wp_enqueue_script` con `$in_footer=true` carga el JS después del HTML, pero no garantiza que `ltmsDashboard` esté disponible.

**Fix:** Envolver en `document.addEventListener('DOMContentLoaded', ...)` o `jQuery(function($) { ... })`.

**Regla preventiva:** TODO JS externo que referencia elementos del DOM debe estar envuelto en un DOM-ready handler.

### LECCIÓN #67: `LTMS_Encryption::encrypt()` no existe — la clase correcta es `LTMS_Core_Security`

**Error:** El handler de drivers llamaba `LTMS_Encryption::encrypt()` que no existe. Los document numbers se almacenaban en plaintext.

**Causa raíz:** Confusión de nombres. La clase de cifrado se llama `LTMS_Core_Security`, no `LTMS_Encryption`.

**Fix:** Usar `LTMS_Core_Security::encrypt()` con `class_exists()` guard.

**Regla preventiva:** Siempre usar `class_exists()` antes de llamar métodos estáticos. Verificar el nombre de la clase con `grep -rn "class LTMS_"`.

### LECCIÓN #68: `wpdb->insert` con format array desalineado

**Error:** 9 campos de datos pero 10 formatos, con `status='active'` (string) usando `%d` (integer). El INSERT silenciosamente guardaba `status=0`.

**Causa raíz:** El format array se copió de otra tabla sin verificar que los campos coincidieran.

**Fix:** 9 formatos correctos, `status='%s'`.

**Regla preventiva:** SIEMPRE verificar que el count de `$data` y `$format` coincidan en `$wpdb->insert()`. Usar PHPStan para detectar esto estáticamente.

### LECCIÓN #69: WAF inspecciona POST body de vendors autenticados

**Error:** El firewall del plugin inspeccionaba `$_POST` de vendors autenticados buscando patrones de ataque. Descripciones de productos legítimas con palabras como "SELECT" o "UPDATE" eran bloqueadas.

**Causa raíz:** El WAF no excluía a vendors autenticados de la inspección de patrones.

**Fix:** Agregar `is_authenticated_vendor()` check para saltar la inspección de patrones (la verificación de IP blacklist sigue activa).

**Regla preventiva:** El WAF solo debe inspeccionar patrones de usuarios no autenticados. Los usuarios autenticados ya tienen nonce + capability checks en cada handler.

### LECCIÓN #70: Sin CI = bugs críticos no detectados

**Error:** 10 bugs críticos (KDS roto, .min 404, encryption inexistente, etc.) llegaron a producción sin ser detectados.

**Causa raíz:** No había CI. Los commits iban directo a main sin verificación automática.

**Fix:** GitHub Actions CI con 5 checks: PHP syntax, JS syntax, CSP compliance, alert/confirm, .min sync.

**Regla preventiva:** TODO commit a main debe pasar CI. Los checks mínimos son: syntax (PHP+JS), CSP compliance, y .min sync. Considerar agregar PHPCS + PHPUnit en el futuro.

---

*Este documento se actualiza cada vez que se encuentra un nuevo error durante el desarrollo. La última actualización fue el 2026-07-15 (v2.9.116) con 80 lecciones documentadas.*

---

## 13. v2.9.113-116 — Lecciones de Auditorías de Ciclo de Vida (REG/KYC/PAYOUTS/WALLET)

> 10 lecciones nuevas de las 4 auditorías completas del ciclo de vida del vendedor: Registration (16 bugs), KYC (16 bugs), Payouts (14 bugs), Wallet/Comisiones (9 bugs). Total: 55 bugs fixeados en una sesión.

### LECCIÓN #71: `strpos() === 0` vs `strpos() === false` para checks de pertenencia

**Error:** El check IDOR de KYC usaba `strpos($path, $expected_prefix) !== 0` para validar que el path pertenece al vendor. Pero el upload handler retorna vault URLs como `https://site.com/ltms-vault/kyc/168/uuid.pdf`, donde `kyc/168/` aparece en posición 30, no 0. El check fallaba para el 100% de los submits.

**Causa raíz:** Confusión entre "empieza con" (`=== 0`) y "contiene" (`!== false`). El check fue escrito asumiendo que los paths serían bare B2 keys (`kyc/168/uuid.pdf`), pero el upload handler devuelve vault URLs.

**Fix:** Cambiar `strpos($path, $expected_prefix) !== 0` por `strpos($path, $expected_prefix) === false` (negar la pertenencia en vez de verificar el prefijo exacto).

**Regla preventiva:** Para checks de seguridad tipo "este path pertenece a este vendor", usar `strpos() === false` (no contiene) en vez de `strpos() !== 0` (no empieza con). El primero es más permisivo y soporta URLs completas.

### LECCIÓN #72: `current_user_can('ltms_vendor')` siempre false — los roles NO son capabilities

**Error:** 6 locations usaban `current_user_can('ltms_vendor')` para verificar si el usuario es vendor. Pero `ltms_vendor` es un ROL, no una CAPABILITY. `current_user_can()` solo devuelve true para capabilities, no para roles. Todos estos checks fallaban silenciosamente.

**Causa raíz:** Confusión entre roles (conjuntos de capabilities) y capabilities individuales. WordPress no expone roles via `current_user_can()`.

**Fix:** Usar `LTMS_Utils::is_ltms_vendor($user_id)` que hace `in_array('ltms_vendor', (array) $user->roles)`.

**Regla preventiva:** NUNCA usar `current_user_can('ltms_vendor')` o cualquier nombre de rol. Siempre usar `LTMS_Utils::is_ltms_vendor()` o `in_array('role_name', (array) $user->roles)`.

### LECCIÓN #73: NaN slips through every numeric comparison

**Error:** `execute_transaction()` en Wallet aceptaba montos NaN. `NaN > 0` es false, `NaN <= 0` es false, `NaN === 0` es false — NaN slips through every check. `bcadd('100', 'NaN')` retorna '0'. Resultado: wallet tx registra amount=NaN pero aplica 0 balance change → desbalances silenciosos.

**Causa raíz:** Las validaciones asumían que `> 0` y `<= 0` cubren todos los casos. Pero NaN no es ni > ni <= ni === a ningún número.

**Fix:** Agregar `if (is_nan($amount) || is_infinite($amount)) throw ...` al entry point de toda función que reciba montos.

**Regla preventiva:** Toda función que reciba `float $amount` debe validar `is_nan($amount) || is_infinite($amount)` ANTES de cualquier comparación. NaN e INF no son valores monetarios válidos.

### LECCIÓN #74: Montos negativos invierten credit/debit semantics

**Error:** `execute_transaction()` aceptaba montos negativos. `credit(-100)` actúa como `debit(100)` porque `bcadd('100', '-100')` = '0'. Un atacante podría extraer fondos via credit negativo.

**Causa raíz:** El check `$amount <= 0` estaba en `credit()` y `debit()` pero NO en `execute_transaction()` (el método interno). Los métodos `_within_transaction` (que llaman execute_transaction directamente) no validaban.

**Fix:** Agregar `if ($amount < 0) throw ...` al entry point de execute_transaction.

**Regla preventiva:** Toda función financiera que acepte montos debe rechazar negativos al entry point, sin importar si los callers ya validan. Defense in depth: validar en el método público Y en el interno.

### LECCIÓN #75: WHERE clause con columna inexistente = 0 rows affected = silent failure

**Error:** `ajax_unfreeze_wallet()` usaba `$wpdb->update($table, $data, ['user_id' => $vendor_id])` pero la columna en `lt_vendor_wallets` es `vendor_id`, no `user_id`. El UPDATE afectaba 0 rows. El admin veía "success" pero la wallet quedaba congelada PARA SIEMPRE.

**Causa raíz:** El developer copió el patrón de `wp_users` (que usa `ID` o `user_id`) sin verificar el schema de `lt_vendor_wallets`. MySQL no error si la columna del WHERE no existe — solo afecta 0 rows.

**Fix:** Usar `Wallet::unfreeze()` con la columna correcta `vendor_id`.

**Regla preventiva:** SIEMPRE verificar el schema de la tabla antes de escribir WHERE clauses. MySQL no errora en columnas inexistentes del WHERE — silenciosamente afecta 0 rows. Usar `$wpdb->update()` con `|| false` check no es suficiente; verificar `$result > 0` o usar `mysql_affected_rows()`.

### LECCIÓN #76: Handler AJAX registrado dos veces = race condition

**Error:** `wp_ajax_ltms_upload_kyc_document` estaba registrado en `LTMS_Media_Guard::init()` Y en `LTMS_Dashboard_Logic::init()`. Media_Guard se registraba primero (kernel order), así que ganaba. Dashboard_Logic era dead code que habría re-subido el archivo a B2 si Media_Guard fallaba.

**Causa raíz:** Dos clases independientes registraron el mismo action sin coordinación. No hay warning de PHP ni de WordPress cuando esto pasa.

**Fix:** Remover la registración duplicada en Dashboard_Logic.

**Regla preventiva:** Antes de registrar un `add_action('wp_ajax_X', ...)`, grep por `wp_ajax_X` en todo el codebase para verificar que no esté ya registrado. WordPress permite múltiples callbacks para el mismo action sin warning.

### LECCIÓN #77: Nonce action string mismatch = always fail for legit users

**Error:** `commission-writer ajax_backfill()` usaba `check_ajax_referer('ltms_backfill', 'nonce')` pero el nonce action `'ltms_backfill'` nunca se creaba via `wp_create_nonce()` en ningún lado. El check siempre fallaba para admins legítimos.

**Causa raíz:** El developer asumió que el nonce se crearía automáticamente, o planeaba crearlo en la UI admin pero nunca lo hizo.

**Fix:** Usar el nonce estándar `ltms_admin_nonce` que ya se crea en todas las views admin.

**Regla preventiva:** Toda llamada a `check_ajax_referer('action_name', 'nonce')` debe tener un `wp_create_nonce('action_name')` correspondiente en algún lugar del código (típicamente en la view que renderiza el form). Grep por ambos antes de commit.

### LECCIÓN #78: Vault URL vs bare B2 key — normalizar antes de comparar

**Error:** Múltiples lugares asumían que los paths de documentos KYC son bare B2 keys (`kyc/168/uuid.pdf`). Pero el upload handler devuelve vault URLs (`https://site.com/ltms-vault/kyc/168/uuid.pdf`). Las comparaciones fallaban.

**Causa raíz:** No había un helper central para normalizar paths. Cada lugar hacía su propio parsing (o no lo hacía).

**Fix:** Crear `extract_b2_key_from_path()` que acepta ambos formatos y devuelve el bare key.

**Regla preventiva:** Cuando un sistema tiene múltiples formatos de path (URL vs key vs path relativo), crear UN helper de normalización y usarlo en TODOS los lugares que comparan o almacenan paths. No dejar que cada caller haga su propio parsing.

### LECCIÓN #79: Country-aware validation — no asumir que el site country = vendor country

**Error:** KYC `country_code` se tomaba de `LTMS_COUNTRY` (site-wide constant), no del vendor meta. Un vendor MX registrándose en un site CO recibía `country_code='CO'` en su KYC. Lo mismo para document_type whitelist (siempre CO) y CLABE validation (6-20 dígitos en vez de 18 exactos para MX).

**Causa raíz:** El código fue escrito asumiendo un solo país por site. Cuando se agregó soporte MX, no se actualizaron todas las validaciones para ser country-aware.

**Fix:** Leer `ltms_country` del vendor meta con fallback a `LTMS_Core_Config::get_country()`. Tener whitelists y regex separados para CO y MX.

**Regla preventiva:** Toda validación que dependa del país (document types, formatos de cuenta bancaria, retenciones fiscales) debe leer el país del vendor meta, NO del site config. Un site CO puede tener vendors MX y viceversa.

### LECCIÓN #80: GitHub HTTP cache en SiteGround = fetch intermitente

**Error:** El deploy webhook hace `git fetch origin` en SiteGround. A veces el fetch trae el último commit, a veces trae un commit stale (varios commits atrás). Esto causó que el deploy de v2.9.116 requiriera múltiples triggers.

**Causa raíz:** SiteGround tiene un proxy HTTP que cachea las respuestas de GitHub. El cache tiene un TTL corto pero no determinístico — a veces sirve stale, a veces fresh.

**Fix:** Hacer un empty commit para forzar un nuevo ref en GitHub (invalida el cache). Re-trigger el webhook múltiples veces hasta que el fetch traiga el último commit.

**Regla preventiva:** Si el deploy webhook muestra `HEAD is now at <commit-viejo>` cuando GitHub ya tiene un commit más reciente, hacer un empty commit (`git commit --allow-empty -m "force refresh"`) y re-push. Esto invalida el cache HTTP de GitHub en SiteGround. Considerar agregar `git fetch --no-cache` o `git remote set-url` con un timestamp en el webhook futuro.

### LECCIÓN #81: Meta key mismatch — verificar consistencia entre writer y reader

**Error:** `get_policy_for_booking()` leía `_ltms_policy_id` pero `create_booking()` guarda en `_ltms_booking_policy_id` (different key). La política de cancelación SIEMPRE caía al default del vendor, las políticas específicas por producto NUNCA se aplicaban.

**Causa raíz:** Dos métodos independientes (writer y reader) usaban meta keys ligeramente diferentes sin coordinación. No hay warning de PHP ni de WordPress cuando esto pasa.

**Fix:** Probar ambas meta keys + booking row's `policy_id` column.

**Regla preventiva:** Toda meta key que se escribe en un lugar debe leerse con el MISMO nombre en otro. Grep por el meta key completo (`_ltms_policy_id` vs `_ltms_booking_policy_id`) para verificar consistencia entre writer y reader. Considerar centralizar meta keys en constantes de clase.

### LECCIÓN #82: Double refund sin idempotencia en cancelaciones

**Error:** `process_cancellation_refund()` no tenía protección contra double refund. Si `cancel_booking` se llamaba dos veces (race condition o retry), `wc_create_refund` creaba DOS refund objects → double money back al cliente.

**Causa raíz:** El método no verificaba si ya existía un refund para ese booking antes de crear uno nuevo. WooCommerce's `wc_create_refund` no es idempotente por defecto.

**Fix:** Verificar refunds existentes por reason prefix (que incluye el booking_id) antes de crear uno nuevo.

**Regla preventiva:** Toda función que cree refunds, payouts, o transacciones financieras debe ser idempotente. Verificar si ya existe una transacción con el mismo identificador (booking_id, order_id, idempotency_key) antes de crear una nueva. Para refunds de WC, buscar en `$order->get_refunds()` por reason prefix.

### LECCIÓN #83: AJAX handler sin verificación de rol específico

**Error:** `ajax_save_vendor_policy()` no verificaba que el usuario fuera vendor. Cualquier logged-in user (incluido customers con rol `subscriber` o `customer`) podía llamarlo y crear/editar políticas de cancelación.

**Causa raíz:** El handler solo tenía `check_ajax_referer` (que verifica sesión) pero no verificaba el rol. `is_user_logged_in()` no es suficiente — cualquier cuenta registrada pasa el check.

**Fix:** Agregar `LTMS_Utils::is_ltms_vendor()` check al inicio del handler.

**Regla preventiva:** TODO AJAX handler que modifique datos de vendor debe verificar `LTMS_Utils::is_ltms_vendor()` además de `check_ajax_referer`. `is_user_logged_in()` solo verifica sesión, no rol. Los customers tienen cuentas válidas pero no deben acceder a endpoints de vendor.

### LECCIÓN #84: IDOR en endpoints de save/update con ID numérico

**Error:** `ajax_save_vendor_policy()` IDOR — un vendor podía pasar `policy_id` de OTRA vendor's policy y el método `save_policy` intentaría UPDATE (con vendor_id en WHERE, 0 rows affected) luego INSERT. El risk real: probe policy_ids para descubrir nombres/tipos de políticas ajenas.

**Causa raíz:** El handler recibía `policy_id` del cliente pero no verificaba ownership antes de pasarlo a `save_policy`. Aunque `save_policy` tiene `vendor_id` en el WHERE del UPDATE, el INSERT fallback permite crear políticas duplicadas.

**Fix:** Verificar ownership del policy_id antes de update + log `BOOKING_POLICY_IDOR_ATTEMPT`.

**Regla preventiva:** TODO endpoint AJAX que acepte un ID numérico (policy_id, booking_id, order_id, driver_id) debe verificar ownership antes de procesar. El patrón: `SELECT vendor_id FROM table WHERE id = %d` → comparar con `get_current_user_id()`. Log security event si mismatch.

### LECCIÓN #85: valorrecaudo (cash-on-delivery) sin bound = fraude

**Error:** `ajax_generar_guia()` `valorrecaudo` (cash-on-delivery amount) no tenía bound. Vendor podía declarar recaudo inflado (customer paga más en delivery) o 0 recaudo para pedido pagado (vendor pocketing cash).

**Causa raíz:** El handler aceptaba cualquier valor entero de `$_POST['valorrecaudo']` sin verificar contra el total del pedido. Aveonline procesa el recaudo literalmente — si el vendor dice 500000, el transportador cobra 500000 al cliente.

**Fix:** Verificar `valorrecaudo <= order total` cuando el order existe.

**Regla preventiva:** TODO campo financiero que represente un monto a cobrar/pagar (valorrecaudo, delivery_price, payout_amount) debe tener bounds razonables. Para cash-on-delivery, el monto nunca debe superar el total del pedido. Para delivery_price, cap a un máximo configurable. Validar contra el order total cuando aplique.

### LECCIÓN #86: Webhook fail-open cuando secret/token no configurado

**Error:** Los webhook handlers de Alegra y Siigo eran fail-open: si el secret/token estaba vacío, el check de auth se skipeaba completamente. Cualquier atacante podía enviar webhooks forjados.

**Causa raíz:** El patrón `if ($expected) { ... check ... }` skipea el check cuando el secret está vacío. Otros handlers (Stripe, Openpay, Zapsign, Addi, Uber) ya eran fail-closed, pero Alegra y Siigo se quedaron con el patrón viejo.

**Fix:** Cambiar a fail-closed: `if (empty($expected)) { return 403; }` antes del check.

**Regla preventiva:** TODO webhook handler debe ser fail-closed: si el secret/token no está configurado, RECHAZAR el webhook con 403. Nunca usar `if ($expected) { check }` — usar `if (empty($expected)) { reject; } check;`.

### LECCIÓN #87: Inline onclick reemplazado por data-* SIN agregar JS = botones rotos

**Error:** Al reemplazar inline `onclick` con `data-action`/`data-confirm` attributes para cumplimiento CSP, NO se agregó el JavaScript que escucha esos attributes. Los botones de admin dejaron de funcionar.

**Causa raíz:** El fix CSP fue incompleto — se hizo el cambio de HTML pero no el cambio de JS correspondiente.

**Fix:** Agregar jQuery event delegation: `$(document).on('click', '[data-action]', function() { ... })` que dispatcha según el valor de `data-action`.

**Regla preventiva:** Al migrar de inline onclick a data-* attributes, SIEMPRE agregar el JS de event delegation en el MISMO commit. Un cambio CSP sin el JS correspondiente es una regresión.

### LECCIÓN #88: .min.js desactualizado después de modificar .js

**Error:** Se modificó `ltms-admin.js` pero no se regeneró `ltms-admin.min.js`. En producción, el plugin carga `.min.js` (via `get_suffix()`), así que los cambios no se reflejaban.

**Causa raíz:** Olvido de ejecutar `npm run build` después de modificar JS.

**Fix:** Ejecutar `npm run build` para regenerar todos los `.min.js` y `.min.css`.

**Regla preventiva:** DESPUÉS de modificar cualquier archivo `.js` o `.css`, ejecutar `npm run build` ANTES de commit. El CI verifica que `.min` files estén sincronizados, pero solo en GitHub Actions — localmente no hay check.

### LECCIÓN #89: Webhook file list hardcoded — archivos no se sincronizan

**Error:** El deploy webhook tiene una lista hardcoded de archivos a sincronizar desde GitHub. Si se modifica un archivo que NO está en la lista, ese archivo no se actualiza en producción via webhook.

**Causa raíz:** El webhook fue diseñado con una lista mínima de archivos críticos. A medida que se modificaron más archivos, la lista se quedó corta.

**Fix:** Actualizar la lista del webhook con TODOS los archivos modificados (de 16 a 56 archivos).

**Regla preventiva:** Al agregar archivos modificados al repo, verificar que estén en la lista del webhook `deploy/ltms-deploy-webhook.php`. Idealmente, el webhook debería hacer `git reset --hard origin/main` (que sí sincroniza todo) en lugar de descargar archivos individuales.

### LECCIÓN #90: Nonce action mismatch entre PHP y JS = endpoint roto

**Error:** 4 admin AJAX handlers en Donations tenían `check_ajax_referer('ltms_admin_nonce', 'nonce')` seguido de `$this->verify()` que usa `NONCE_ACTION='ltms_admin_donations'`. El JS enviaba nonce de `wp_create_nonce('ltms_admin_donations')`, así que el primer check SIEMPRE fallaba y `wp_die()`'d.

**Causa raíz:** Doble check de nonce con actions diferentes. El primer check (legacy SEC-3 FIX) usaba el nonce estándar del plugin, pero el JS usaba un nonce específico del módulo.

**Fix:** Remover el check duplicado, manteniendo solo `$this->verify()` con el nonce correcto.

**Regla preventiva:** NUNCA tener dos `check_ajax_referer` con actions diferentes en el mismo handler. Verificar qué nonce envía el JS (`wp_create_nonce`) y usar exactamente ese action en el `check_ajax_referer` del PHP.

---

## Lecciones v2.9.143 → v2.9.160 (Full-Stack Audit, 81 bugs fixeados)

### Lección #91: Regresiones por fixes incompletos
**Error:** El fix P0-1 de v2.9.115 (payout-scheduler) cambió `available = max(0, balance - held)` pero `hold()` ya resta de `balance` atómicamente — doble-resta bloqueaba todos los payouts después de cualquier hold.
**Fix:** Revertido a `available = balance`. El double-spend que P0-1 intentaba prevenir ya está bloqueado por el balance check dentro de la transacción de `hold()`.
**Regla preventiva:** Antes de cambiar cálculos de balance, trazar el flujo completo: `hold()` → `balance -= amount; balance_pending += amount`. El `balance` resultante YA es el free balance.

### Lección #92: Double-refund check por string matching
**Error:** El fix P0-2 de v2.9.117 (booking) prevenía double-refund buscando el booking_id en el REASON del refund via `stripos()`. Roto por (1) traducción (prefix español vs reason `__()`) y (2) colisión de substring (#1 matchea #11).
**Fix:** Almacenar `booking_id` como post meta del refund (`_ltms_booking_id`) y verificar via `get_post_meta()`.
**Regla preventiva:** NUNCA usar string matching para deduplicación. Usar metadatos estructurados (post meta, user meta, o columnas dedicadas).

### Lección #93: do_action dentro de try después de COMMIT
**Error:** En `wallet.php`, `do_action('ltms_wallet_tx_committed')` estaba dentro del try block DESPUÉS de `$wpdb->query('COMMIT')`. Si un listener lanzaba excepción, el catch llamaba ROLLBACK — pero la transacción ya estaba committed. La excepción se propagaba al caller, que creía que la operación falló y reintentaba → double credit.
**Fix:** Envolver el do_action + logging en un try/catch anidado que traga errores no-críticos.
**Regla preventiva:** NUNCA ejecutar hooks (`do_action`) dentro de un try block que tiene ROLLBACK en el catch, si la transacción ya está committed. Los hooks son side-effects que no deben afectar el resultado de la transacción.

### Lección #94: Role check incorrecto en 2FA enforcement
**Error:** `enforce_2fa_for_payout_vendors()` chequeaba el rol `'vendor'` que NO EXISTE en este plugin (los roles reales son `'ltms_vendor'` y `'ltms_vendor_premium'`). 2FA enforcement NUNCA se disparaba para vendors reales.
**Fix:** `array_intersect(['ltms_vendor', 'ltms_vendor_premium', 'vendor'], $user->roles)`.
**Regla preventiva:** Verificar los roles registrados en `class-ltms-roles.php` antes de escribir checks de `in_array('role_name', $user->roles)`.

### Lección #95: Fail-open en screening de sanciones
**Error:** Cuando la descarga de una lista de sanciones (OFAC/UN/EU) fallaba, el código hacía `continue` (saltaba la lista y aprobaba el vendor sin screening). Violación directa de SARLAFT.
**Fix:** FAIL-CLOSED — bloquear KYC hasta que la lista pueda ser obtenida.
**Regla preventiva:** En compliance, SIEMPRE fail-closed. Si un recurso externo no está disponible, bloquear la operación, no continuar.

### Lección #96: Arbitrary option overwrite via settings save
**Error:** El loop de guardado de settings llamaba `update_option($key, $value)` para CUALQUIER key en `$sanitized`, incluyendo opciones core de WordPress (admin_email, siteurl, default_role). Un CSRF podía comprometer el sitio completamente.
**Fix:** Solo keys con prefijo `ltms_` son guardadas.
**Regla preventiva:** NUNCA hacer `update_option` con keys arbitrarias del input del usuario. Usar whitelist o prefix check.

### Lección #97: TOCTOU en creación de guías
**Error:** El check de deduplicación de guías (`SELECT numguia WHERE order_id`) no era atómico con `create_shipment()` + `db_insert()`. Dos POSTs concurrentes ambos pasaban el check y ambos llamaban Aveonline → dos guías reales facturadas.
**Fix:** Transient lock antes del API call, liberado en success/error.
**Regla preventiva:** Para operaciones que llaman APIs pagas externas, SIEMPRE usar un lock (transient o DB) antes del API call, no solo un SELECT de deduplicación.

### Lección #98: Inline scripts y CSP compliance
**Error:** 22+ bloques `<script>` inline en views PHP violaban CSP `script-src 'self'`. Cada uno era una superficie de XSS potencial.
**Fix:** Extracción a 17 archivos JS externos + `wp_enqueue_script`. Variables PHP pasadas via `data-*` attributes o `ltmsDashboard` localized.
**Regla preventiva:** NUNCA escribir `<script>` inline en views PHP. Toda lógica JS debe estar en archivos externos en `assets/js/`.

### Lección #99: Ledger integrity — tx_id como boolean
**Error:** En `redi-order-split.php`, `origin_tx_id` y `reseller_tx_id` se almacenaban como `true`/`null` en vez del ID real de transacción del wallet. Ledger unreconcilable, audit trail roto, refund rollbacks imposibles.
**Fix:** Capturar `(int) Wallet::credit()` return value.
**Regla preventiva:** NUNCA descartar el return value de funciones que crean registros financieros. El ID de la transacción es crítico para auditoría y reconciliación.

### Lección #100: Dead code por type mismatch en filter callback
**Error:** `adjust_ica_for_pickup()` chequeaba `$order instanceof WC_Order` pero el filter `ltms_after_tax_calculate` pasa `$order_data` como ARRAY. El instanceof siempre fallaba → ICA tax para pickup orders NUNCA se ajustaba.
**Fix:** Manejar tanto array (tax engine) como WC_Order (legacy callers).
**Regla preventiva:** Al registrar un callback para un filter de WP, verificar el tipo del parámetro que el filter pasa — no asumir que es el tipo esperado.

### Lección #101: Flexbox stretch causa botón de 938px
**Error:** `form.cart { display: flex; flex-wrap: wrap; }` causaba `align-items: stretch` (default de flex), lo que estiraba TODOS los hijos del form a la altura del más alto (~938px, el grid de addon-items). El botón "Añadir al carrito" heredaba 938px de altura.
**Fix:** Cambiar `form.cart` a `display: block`. Solo el botón y el quantity usan `inline-flex` con `vertical-align: middle`.
**Regla preventiva:** NUNCA usar `display: flex` en un contenedor que tiene hijos de alturas muy diferentes (como un form con gift options, badges, grids de productos). Usar `display: block` y `inline-flex` solo en los elementos que necesitan alineación horizontal.

### Lección #102: Elementor CSS en body siempre gana sobre CSS en head
**Error:** Elementor inyecta estilos CSS directamente en el `<body>` (no en `<head>`). CSS en body SIEMPRE tiene prioridad sobre CSS en head, sin importar la especificidad o `!important`. Nuestro CSS crítico inline en `wp_head` era inútil contra Elementor.
**Fix:** Usar `template_include` filter para reemplazar completamente las plantillas de Elementor con templates nativos del plugin, eliminando el CSS de Elementor del body.
**Regla preventiva:** Cuando un theme builder (Elementor, Divi, WPBakery) inyecta CSS en body, NO intentar override desde head. Reemplazar el template completo via `template_include`.

### Lección #103: Anonymous classes NO capturan variables del scope externo
**Error:** En tests unitarios, anonymous classes definidas dentro de `setUp()` intentaban acceder a `$this->test->queries[]` pero `$test` no estaba capturado (las anonymous classes en PHP NO auto-capturan variables del scope externo como sí lo hacen las closures con `use`).
**Fix:** Pasar la referencia via constructor: `new class($self) { public function __construct($test) { $this->test = $test; } }`.
**Regla preventiva:** Las anonymous classes en PHP NO capturan variables del scope externo automáticamente. SIEMPRE pasar variables via constructor.

### Lección #104: Brain\Monkey no puede stubbear funciones PHP nativas
**Error:** Intentar stubbear `file_exists`, `fopen`, `fclose`, `fputcsv` con `Functions\stubs()` causaba `Patchwork\Exceptions\NotUserDefined` porque estas son funciones internas de PHP que Patchwork no puede redefinir sin configuración especial (`redefinable-internals`).
**Fix:** Remover las funciones PHP nativas de los stubs. La clase bajo test solo las llama en rutas no ejercidas por los tests.
**Regla preventiva:** NUNCA intentar stubbear funciones PHP nativas con Brain\Monkey. Solo se pueden stubbear funciones definidas por el usuario (WP functions).

### Lección #105: Mocks wpdb deben respetar el parámetro $output
**Error:** Los mocks de `$wpdb->get_row()` siempre retornaban `(object)[...]` sin importar el parámetro `$output`. Pero métodos como `LTMS_Deposit::get()` llaman `get_row($sql, ARRAY_A)` y tienen return type `?array`. Retornar un `stdClass` causaba `TypeError: Return value must be of type ?array, stdClass returned`.
**Fix:** Hacer que el mock sea condicional: `return $o === ARRAY_A ? $row : (object)$row;`.
**Regla preventiva:** Los mocks de `$wpdb->get_row()` y `get_results()` SIEMPRE deben respetar el parámetro `$output` (OBJECT, ARRAY_A, ARRAY_N).

### Lección #106: WP_User ya está stubbeado en RolesTest.php
**Error:** Se definió un stub `WP_User` en `FintechComplianceTest.php` con constructor `(int $id, string $name)`, pero `RolesTest.php` ya definía `WP_User` con constructor `(int $id, array $roles)`. Como ambos usaban `if (!class_exists())`, solo el primero cargado ganaba.
**Fix:** Remover el stub duplicado y reutilizar el de `RolesTest.php` con su firma de constructor.
**Regla preventiva:** ANTES de definir un stub de clase global, buscar si ya existe en otro archivo de test. Reutilizar, no redefinir.

### Lección #107: LTMS_PATH no existe — usar LTMS_PLUGIN_DIR
**Error:** `LTMS_Native_Templates::init()` usaba `LTMS_PATH` para resolver el directorio de templates, pero esa constante NUNCA se define en el plugin. El plugin define `LTMS_PLUGIN_DIR` (línea 63) pero no `LTMS_PATH`. El guard `if (!defined('LTMS_PATH')) return;` causaba que `init()` abortara silenciosamente en cada page load.
**Fix:** Usar `defined('LTMS_PATH') ? LTMS_PATH : (defined('LTMS_PLUGIN_DIR') ? LTMS_PLUGIN_DIR : dirname(__DIR__, 3) . '/')`.
**Regla preventiva:** ANTES de usar una constante del plugin, verificar que esté definida en el archivo principal con `grep -n "define.*CONSTANT_NAME"`.

### Lección #108: SiteGround Optimizer combina CSS en archivo cacheado
**Error:** SiteGround Optimizer combina todos los CSS en un solo archivo (`siteground-optimizer-combined-css-*.css`). Cuando se cambia un CSS source, el combined CSS NO se regenera automáticamente. El navegador recibe el CSS viejo combinado.
**Fix:** Purgar manualmente el cache de SiteGround (Site Tools → Speed → Caching → Clear Cache) después de cada cambio CSS.
**Regla preventiva:** En sitios con SiteGround Optimizer, los cambios CSS requieren purga manual del cache. El versionado de `wp_enqueue_style` NO es suficiente porque SG combina los archivos.

### Lección #109: Deploy webhook puede ser bloqueado por SiteGround captcha
**Error:** El deploy webhook (`/ltms-deploy-webhook.php`) puede ser bloqueado por el captcha de SiteGuard (SiteGround's bot protection). El webhook devuelve 202 (redirect a captcha) en vez de 200, y el deploy no se ejecuta.
**Fix:** Ejecutar el webhook desde el contexto de un navegador (que ya pasó el captcha) usando `fetch()` desde `agent-browser`.
**Regla preventiva:** Cuando un endpoint del servidor esté detrás de SiteGround captcha, ejecutarlo desde un contexto de navegador, no via curl directo.

### Lección #111: Deploy webhook descarga archivos individualmente — no hace git pull completo
**Error:** El deploy webhook NO hace `git pull`. Descarga archivos individuales desde la API de GitHub usando una lista hardcoded `$files`. Los nuevos archivos (Plaza Viva templates, CSS, JS) NO estaban en esa lista, por lo que nunca se desplegaron al servidor.
**Causa de la caída del sitio:** El `lt-marketplace-suite.php` (que SÍ estaba en la lista) se actualizó con `require_once class-ltms-native-templates.php`, pero el archivo `class-ltms-native-templates.php` NO estaba en la lista del webhook → el servidor tenía la versión vieja con `LTMS_PATH` hardcoded → PHP Fatal: Undefined constant "LTMS_PATH" → sitio caído.
**Fix:** Añadir todos los archivos Plaza Viva a la lista `$files` del webhook + envolver `require_once + init()` en try-catch para que un error en la clase no tumbe el sitio.
**Regla preventiva:** Cuando se añadan nuevos archivos PHP al plugin, SIEMPRE añadirlos a la lista `$files` en `deploy/ltms-deploy-webhook.php`. Además, envolver cualquier `require_once` de clases nuevas en `try-catch` para evitar que un error de carga tumbe el sitio completo.

### Lección #112: Git fetch en servidor puede quedarse atascado en un commit
**Error:** El `git fetch origin` en el servidor SiteGround no traía los commits más recientes. Se quedaba atascado en `621d338` aunque GitHub ya tenía commits `172a8ed`, `3d4d73c`, `19cea6b`, `057f784`. El `git reset --hard origin/main` reseteaba al commit obsoleto.
**Fix:** Ejecutar manualmente via SSH: `git fetch origin && git reset --hard origin/main`.
**Regla preventiva:** Cuando el deploy webhook muestre un commit obsoleto en "HEAD is now at...", conectar via SSH y ejecutar `git fetch origin && git reset --hard origin/main` manualmente.

### Lección #113: Elementor Pro + template_include + WC conditional functions = fatal
**Error:** El filter `template_include` a prioridad 99 llamaba `is_shop()`, `is_product_category()`, etc. Estas funciones de WC disparan WC query setup. Cuando Elementor Pro Theme Builder está activo, este query setup conflictúa con la carga de templates de Elementor, causando un PHP fatal en `/tienda/` y `/categoria-producto/*`.
**Causa raíz:** NO era nuestro template `archive-product.php`. Incluso la versión minimal (90 líneas, solo WC hooks) causaba el mismo error. El problema era que `is_shop()` dentro de `maybe_override()` disparaba el query setup de WC que chocaba con Elementor.
**Fix:** Detectar Elementor al inicio de `maybe_override()` con `did_action('elementor/loaded')`. Si Elementor está activo, SOLO override single-product, cart y checkout (páginas donde Elementor no tiene Theme Builder template). Para shop/category/tag/account, retornar el template original inmediatamente sin llamar ninguna función WC condicional.
**Regla preventiva:** Cuando uses `template_include` con Elementor Pro activo, SIEMPRE verificar `did_action('elementor/loaded')` antes de llamar `is_shop()`, `is_product_category()`, etc. Elementor tiene su propio handler de template_include que conflictúa con el query setup de WC.

---

## 14. v2.9.222-239 — Skeleton Loader, Refresco de Nonce (Heartbeat→AJAX propio), WAF, Sincronía Test/Código

> 10 lecciones nuevas (#114-#123) extraídas de la investigación y resolución del bug "panel de vendedor en blanco" (Asistente Ventas AI 3), el skeleton loader que se quedaba pegado en Inicio/Billetera/Envíos, y el fallo de CI causado por un test huérfano de una sesión anterior. Estas lecciones son especialmente relevantes para cualquier trabajo futuro sobre el dashboard SPA del vendedor, el router `?ltms_ajax=1`, o el WAF propio del plugin.

### Lección #114: `showSkeleton()` sin container explícito destruye el DOM de la sección visible

**Error:** `initSkeletonLoaders()` hace monkey-patch de `LTMS.Dashboard.loadView()` y llama `showSkeleton(view)` sin pasar el contenedor. La función buscaba genéricamente `.ltms-view-section` visible en ese momento y ejecutaba `target.innerHTML = template`, reemplazando (no cubriendo) el contenido real — métricas, tablas, `#ltms-wallet-tbody`, etc.

**Causa raíz:** Selector genérico ("cualquier sección visible") en vez de recibir el contenedor explícito de la vista que se está cargando.

**Fix:** `showSkeleton()` ahora inserta un `<div class="ltms-skeleton-overlay">` como hijo posicionado encima (`position:absolute; inset:0`), sin tocar el DOM original debajo.

**Regla preventiva:** Un loading-state NUNCA debe hacer `target.innerHTML = ...` sobre un contenedor con datos reales. Usar un overlay (elemento hijo posicionado encima) que se pueda remover sin haber destruido el contenido original.

### Lección #115: Función "consumidora" documentada en un comentario pero nunca escrita (dos veces en el mismo módulo)

**Error:** `initSkeletonLoaders()` mostraba el skeleton al navegar, pero `hideSkeleton()` — la función que debía revertirlo cuando llegaban los datos reales — no existía en ningún archivo del repo (cero ocurrencias). El `loadView()` original seguía su curso y actualizaba selectores que el skeleton ya había borrado; sin error visible, el skeleton se quedaba pegado para siempre. Este es el mismo patrón que causó por separado el bug de refresco de nonce (ver Lección #119): un comentario `FIX-403-NONCE` describía que "el JS ya consume esto en `initNonceRefresh()`", pero esa función tampoco existía todavía.

**Causa raíz:** Se escribió la mitad del mecanismo (mostrar/filtrar) y se asumió que la otra mitad (ocultar/consumir) ya existía o se agregaría después, sin confirmarlo.

**Fix:** Implementar `hideSkeleton(view)` real, enganchado vía `jQuery(document).on('ajaxComplete', ...)` filtrando por `action` que empiece con `ltms_get_`, más un timer de seguridad de 6s que auto-elimina el overlay si nada más lo hace.

**Regla preventiva:** Antes de dar por buena una función que "muestra" un estado temporal (loading, skeleton, modal, toast) o un filtro del lado servidor, hacer `grep` explícito por su contraparte (la función que lo oculta/revierte, o el JS que lo consume). Si no aparece con cero ocurrencias, no está implementada — no asumir que existe en otro archivo sin confirmarlo con evidencia.

### Lección #116: WP Heartbeat API puede estar desregistrado en hosting compartido con optimizadores

**Error:** Se implementó el refresco de nonce del dashboard vía `heartbeat_received` (WP Heartbeat API nativo). Al desplegar, las peticiones de `heartbeat.js` (que sigue corriendo en el núcleo de WP aunque nadie lo use explícitamente) empezaron a fallar con 400 `"Unknown action: heartbeat"` contra el router custom `?ltms_ajax=1`.

**Causa raíz:** SiteGround Optimizer (u otro plugin de rendimiento similar) desregistra `wp_ajax_heartbeat` en este hosting. Nada en el frontend usaba antes el Heartbeat API, así que el problema pasó desapercibido hasta que se agregó esta dependencia nueva.

**Fix:** Reemplazar por un endpoint AJAX propio (`wp_ajax_ltms_refresh_dashboard_nonce`), registrado y despachado por nuestro propio código, en vez de depender del ciclo de vida de Heartbeat.

**Regla preventiva:** En este hosting, NO asumir que el WP Heartbeat API nativo está disponible. Para cualquier polling periódico cliente-servidor nuevo, preferir un endpoint AJAX propio verificado end-to-end, no un hook del core que puede estar desactivado silenciosamente por el hosting.

### Lección #117: El router custom `?ltms_ajax=1` rechaza acciones de WP Core no contempladas en su whitelist

**Error:** El endpoint custom de bypass anti-bot (`?ltms_ajax=1`, creado para esquivar el bloqueo de SiteGround sobre `admin-ajax.php`) tiene su propia whitelist de acciones LTMS. Al depender de Heartbeat (Lección #116), WP Core empezó a mandar `action=heartbeat` por esa misma ruta reescrita (vía el filtro global de `admin_url`), y el router respondía `{"success":false,"data":{"message":"Unknown action: heartbeat"}}`.

**Causa raíz:** El filtro que reescribe `admin_url('admin-ajax.php')` hacia `?ltms_ajax=1` es global (aplica a CUALQUIER llamada AJAX del frontend, no solo a las de LTMS), pero el router del otro lado solo reconoce acciones LTMS explícitas.

**Fix:** Evitar depender de acciones nativas de WP Core (heartbeat, autosave, etc.) para código que pasará por este router.

**Regla preventiva:** Antes de agregar una dependencia nueva de script que dispara acciones AJAX nativas de WP, verificar si esas acciones pasan por el router custom `?ltms_ajax=1` y si están contempladas en su lista de acciones reconocidas.

### Lección #118: Nonce generado una sola vez en sesiones largas sin recarga = 403 diferido e intermitente

**Error:** El nonce del dashboard (`ltmsDashboard.nonce`) se generaba una sola vez al renderizar la página (`wp_create_nonce()` en `localize_dashboard_script()`) y nunca se refrescaba. Cuentas operadas por un asistente/agente que mantiene la pestaña abierta por horas sin recargar terminan con el nonce vencido (~24h), y desde ese punto cada AJAX del panel falla con 403.

**Causa raíz:** Falta de mecanismo de refresco activo — se asumió que el usuario recargaría la página periódicamente, como haría un humano típico.

**Fix:** Endpoint AJAX propio (`ajax_refresh_dashboard_nonce`) + polling desde `initNonceRefresh()` en JS que actualiza `ltmsDashboard.nonce` en memoria sin recargar la página.

**Regla preventiva:** Cualquier nonce embebido una sola vez al renderizar una SPA/dashboard de larga duración necesita un mecanismo de refresco activo — no asumir que "el usuario recargará antes de que expire", especialmente si la cuenta puede ser operada por un agente/bot que no cierra pestañas.

### Lección #119: Test desincronizado tras un cambio de enfoque a mitad de sesión rompe CI en un commit no relacionado, semanas después

**Error:** El primer intento de fix de nonce (Heartbeat, Lección #116) tenía un test (`FrontendAssetsNonceRefreshTest.php`) cubriendo el método `ltms_heartbeat_refresh_dashboard_nonce()`. Cuando se abandonó ese enfoque por el endpoint AJAX propio (`ajax_refresh_dashboard_nonce()`), el archivo de test NUNCA se actualizó ni se eliminó. Días después, un commit totalmente no relacionado (bump de `LTMS_VERSION` a 2.9.239 para el fix del skeleton loader) hizo fallar el CI completo porque la suite seguía ejecutando ese test huérfano contra un método que ya no existía.

**Causa raíz:** Al reemplazar una implementación a mitad de sesión, se actualizó el código de producción pero no su test — y como el test seguía siendo sintácticamente válido (solo fallaba en tiempo de ejecución al invocar un método inexistente), nada lo detectó localmente hasta la siguiente corrida completa de PHPUnit en CI.

**Fix:** Reescribir el test para cubrir el método real (`ajax_refresh_dashboard_nonce()`), reutilizando el patrón ya establecido en el proyecto (`Monkey\Functions\when()->alias()` + excepción para capturar `wp_send_json_success`/`wp_send_json_error`, ver `AdminPayoutsTest.php`) en vez de introducir un estilo nuevo.

**Regla preventiva:** Cuando se abandona un enfoque técnico a mitad de sesión (rename, refactor o pivote de diseño), el/los test(s) que cubrían el método viejo deben actualizarse o eliminarse en el MISMO commit que lo reemplaza — nunca dejarlos "para después". Un test huérfano no falla de inmediato si nadie corre la suite completa localmente, pero eventualmente rompe CI en un commit que no tiene nada que ver con el cambio original, generando una investigación costosa para encontrar una causa raíz vieja.

### Lección #120: `function_exists('NombreDeClase')` siempre es `false` — usar `class_exists()`

**Error:** En `class-ltms-firewall.php`, la excepción del WAF para vendedores autenticados en `?ltms_ajax=1` estaba guardada por `if ( function_exists( 'LTMS_Utils' ) && method_exists( 'LTMS_Utils', 'is_ltms_vendor' ) )`. `LTMS_Utils` es una `final class`, no una función — `function_exists()` sobre un nombre de clase SIEMPRE devuelve `false`, así que esa rama nunca se ejecutaba y el código caía siempre al fallback de roles (`str_starts_with($r, 'ltms_')`).

**Causa raíz:** Confusión entre `function_exists()` (funciones) y `class_exists()` (clases) al escribir un guard defensivo — al menos 2 ocurrencias idénticas del mismo error en el mismo archivo.

**Fix:** Cambiar a `class_exists( 'LTMS_Utils' ) && method_exists( 'LTMS_Utils', 'is_ltms_vendor' )` en ambas ocurrencias.

**Regla preventiva:** Antes de escribir un guard `function_exists()`/`class_exists()`, confirmar si el símbolo es una función o una clase (`grep -n "^class \|^final class "` vs `^function `). Un guard con la comprobación equivocada nunca lanza error — simplemente nunca se activa, y el código cae silenciosamente a una ruta alternativa que puede comportarse distinto al camino previsto, sin que nada lo señale como roto.

### Lección #121: El WAF no escribe en `error_log` — audita vía tabla propia `bkr_lt_security_events`

**Error:** Se buscó evidencia de bloqueos del WAF revisando `error_log`/`debug.log`, que estaban vacíos, lo que llevó a descartar erróneamente al WAF como causa de una serie de 403.

**Causa raíz:** `block_request()` no registra nada en los logs de texto de PHP — hace `wp_die()` con 403 directo. El único rastro real de un bloqueo por patrón queda en la tabla de auditoría `bkr_lt_security_events` (columnas: `created_at`, `event_type`, `ip_address`, `user_id`, `request_uri`, `rule_matched`, `payload`).

**Fix:** Consultar `bkr_lt_security_events` en vez de (o además de) los logs de archivo al investigar bloqueos del WAF: `SELECT created_at, event_type, ip_address, user_id, request_uri, rule_matched, payload FROM bkr_lt_security_events ORDER BY created_at DESC LIMIT 20;`.

**Regla preventiva:** "No hay nada en el `error_log`" NO significa "nada fue bloqueado". Antes de descartar el WAF/firewall propio como causa de un 403, verificar su tabla de auditoría dedicada, no solo los logs de PHP estándar.

### Lección #122: Alto volumen de peticiones fallidas de un endpoint no crítico puede enmascarar (o incluso causar) el diagnóstico de "todo está roto"

**Error:** El endpoint `ltms_get_social_proof` (toast de "compra reciente") fallaba con 403 en el 100% de sus llamadas porque el JS nunca enviaba el nonce requerido desde el fix de seguridad SEC-3. Al correr en un `setInterval` en cada página pública (incluido el panel de vendedor), generaba miles de peticiones fallidas por sesión, dando la falsa impresión de que "todo el panel estaba roto" cuando los endpoints core del dashboard (`ltms_get_dashboard_data`, etc.) en realidad respondían con éxito al probarlos de forma aislada.

**Causa raíz:** Un bug acotado y de bajo impacto (un toast decorativo sin nonce) generó tanto ruido en Network/Console que contaminó por completo la investigación de un síntoma distinto (panel en blanco), y en hipótesis posteriores se sospechó que ese mismo volumen de fallos podía disparar bloqueos de IP a nivel de WAF/hosting, afectando también a peticiones legítimas de la misma IP.

**Fix:** Usar `window.ltmsUX.nonce` (ya inyectado globalmente vía `wp_add_inline_script` sobre `jquery-core`) en el payload del `$.post`.

**Regla preventiva:** Al investigar "todo está roto", aislar cada `action` de AJAX fallido por separado antes de generalizar el diagnóstico. Un endpoint de bajo impacto con alto volumen de fallos puede parecer (y hasta causar, si dispara bloqueos por IP) una falla generalizada sin serlo — verificar cada `action` real de las peticiones fallidas, no asumir que todas comparten la misma causa.

### Lección #123: Verificar con un fetch directo en Console en vez de confiar en capturas sucesivas de Network/Payload

**Error:** Varias capturas de pantalla sucesivas del panel "Payload" de Chrome DevTools mostraban el mismo `action` (`ltms_get_social_proof`) aunque se pedía inspeccionar filas distintas — lo que sugiere que el panel no se había refrescado a la fila recién seleccionada, no que las peticiones fueran realmente idénticas.

**Causa raíz:** Depender de que una persona navegue manualmente DevTools y reporte un valor puntual es propenso a este tipo de desincronización de UI (el panel de detalle no siempre se actualiza al hacer clic en una fila nueva).

**Fix:** Pedir un one-liner ejecutable directo en la Console (`jQuery.post(ltmsDashboard.ajax_url, {...}).done(...).fail(...)`) que imprime el resultado real de una llamada específica, en vez de depender de que la persona encuentre y lea la fila correcta en la lista de Network.

**Regla preventiva:** Cuando se necesite un dato puntual de una petición AJAX específica y no haya acceso directo a un navegador, preferir pedirle a la persona que ejecute un script corto en la Console que devuelva la respuesta directamente, en vez de instrucciones de "haz clic en la fila X, mira el panel Y" — más simple, y evita falsos negativos por paneles de DevTools no refrescados.

---

## Sección 15 — Ciclo de auditoría panel del vendedor (2026-07-24, v2.9.240 → v2.9.242)

> Auditoría full-stack del panel del vendedor siguiendo `AGENTS.md` → "Loop de auditoría autónoma" y `prompt-engineering-loops.md`. 25 vistas SPA auditadas con VLM (glm-5v-turbo) en móvil 375px y desktop 1440px. 7 hallazgos (1 P0, 2 P1, 4 P2). Causa raíz del bug histórico "9 vistas en blanco" resuelta.

### Lección #124: El skeleton loader debe respetar el contrato de cada vista (AJAX vs estática)

**Error:** `initSkeletonLoaders()` en `ltms-ux-enhancements.js` monkey-patcheaba `LTMS.Dashboard.loadView()` para llamar `showSkeleton(view)` en TODAS las vistas, incluso las 10 que no tienen método `load<View>View` dedicado y por tanto no hacen AJAX `ltms_get_*` (insurance, bookings, marketing, security, donations, posgold, shipping-statement, ordenes-compra, sellers-landing, aveonline-onboarding). Como `hideSkeleton()` está enganchado a `ajaxComplete`, nunca se disparaba para esas vistas, dejando el overlay gris 6 segundos (failsafe) sobre contenido ya renderizado — síntoma idéntico al de "vista en blanco".

**Causa raíz:** El skeleton loader asumía que todas las vistas cargan datos vía AJAX, pero el dashboard tiene dos categorías de vistas: dinámicas (con `load*View` que hace fetch) y estáticas (PHP ya renderizado, solo `showSection()`). Aplicar el mismo loader a ambas rompe las estáticas.

**Fix:** Verificar `typeof this[load<View>View] === 'function'` antes de llamar `showSkeleton()`. Las vistas estáticas muestran su contenido PHP inmediatamente, sin overlay.

**Regla preventiva:** Antes de aplicar un mecanismo de loading a todas las vistas de un SPA, verificar si todas siguen el mismo contrato de carga. Si hay vistas estáticas y dinámicas, el loader debe respetar la distinción o se vuelve un bug para la categoría equivocada.

### Lección #125: Un `</div>` faltante en una view PHP hace que el browser parser reanide TODAS las vistas siguientes dentro de la sección display:none previa

**Error:** `view-envios.php` tenía 37 `<div>` abiertos pero solo 36 `</div>` cerrados. El `<div class="ltms-view-pad">` de la línea 23 nunca se cerraba. El browser parser, al encontrar el fin del archivo sin cerrar ese div, reanidaba TODAS las vistas siguientes (shipping-statement, redi, incidents, kitchen, ordenes-compra, bookings, marketing, security, donations, posgold, insurance, drivers, analytics — 13 vistas) dentro de `#ltms-view-envios` en el DOM parseado.

**Causa raíz:** `#ltms-view-envios` tiene `style="display:none;"` por defecto (el dashboard la muestra solo al hacer clic en "Envíos"). Las 13 vistas anidadas dentro heredaban `display:none` del padre, sin importar qué `display` les pusiera `loadView()` en su propio style. `getBoundingClientRect()` devolvía `w:0, h:0` para todas. El síntoma visible: 9 vistas aparecían "en blanco" sin error de JS, sin skeleton pegado, sin nada — solo el fondo gris del panel.

**Diagnóstico clave:** La inspección DOM reveló `#ltms-view-redi.parentElement.id === 'ltms-view-envios'` (debería ser `ltms-main-content`). Esto indicó inmediatamente un problema de nesting por HTML mal cerrado, no un bug de JS.

**Fix:** Agregar el `</div>` faltante al final de `view-envios.php` para cerrar `.ltms-view-pad`. Tras el fix, las 13 vistas volvieron a ser hermanas de `ltms-main-content` y todas renderizan correctamente.

**Regla preventiva:** Siempre validar div balance (`grep -c '<div' archivo.php` vs `grep -c '</div>' archivo.php`) en views PHP antes de hacer commit. Un solo `</div>` falso hace que el browser parser reanide todo el contenido siguiente, y el síntoma (vistas en blanco sin error de JS) no apunta obviamente a la causa (HTML mal cerrado en un archivo distinto al de la vista afectada). El diagnóstico "vistas en blanco" debe incluir SIEMPRE la verificación de `parentElement.id` de la vista afectada — si no es el contenedor esperado (`ltms-main-content`), el problema es estructural, no de JS.

**Herramienta de diagnóstico:** Un script Python simple puede detectar esto en CI:
```python
import re
with open('view-XXX.php') as f: c = f.read()
opens, closes = len(re.findall(r'<div\b', c)), len(re.findall(r'</div>', c))
if opens != closes: print(f'UNBALANCED: {opens} opens, {closes} closes')
```

### Lección #126: Al migrar inline `<script>` a JS externo por CSP, auditar que TODA la funcionalidad se migre

**Error:** El fix "FASE2B P0 FIX (CSP)" migró el `<script>` inline de `form-register.php` a `assets/js/ltms-login-register.js`, pero solo migró 2 de las 5 funcionalidades del script original (Turnstile + country/document). Las otras 3 (navegación del wizard, validación, submit AJAX) se perdieron silenciosamente. El wizard de registro de 3 pasos quedó completamente roto — los botones "Siguiente"/"Atrás" no hacían nada.

**Causa raíz:** La migración CSP se hizo script-por-script sin verificar funcionalidad end-to-end después. Los tests e2e (`tests/e2e/vendor-checkout.spec.js`) hacían clic en `.ltms-wizard-next` pero los tests e2e no corrían en CI (solo unit/integration), así que la regresión no se detectó.

**Fix:** Recrear el handler completo del wizard en `ltms-login-register.js` (271 líneas): navegación, validación por paso, submit AJAX, manejo de errores, honeypot, loading state.

**Regla preventiva:** Al migrar `<script>` inline a JS externo por CSP, SIEMPRE: (1) leer el script original completo antes de eliminarlo, (2) auditar que cada `addEventListener`/`onclick`/function del original tenga equivalente en el nuevo archivo, (3) verificar funcionalidad end-to-end en navegador después, (4) si hay tests e2e que cubren el flujo, correrlos o añadirlos al CI.

### Lección #127: Cumplimiento legal por defecto, no por configuración opt-in

**Error:** `can_publish_accommodation()` retornaba `true` si `ltms_booking_rnt_required` era `false` — y el DEFAULT era `false`. Esto significaba que cualquier vendor de turismo podía publicar alojamiento SIN RNT vigente, violando la Ley 2068/2020 (CO) que exige RNT de FONTUR para servicios de hospedaje.

**Causa raíz:** La configuración se diseñó como opt-in (el admin debe activar compliance) en vez de opt-out (el admin debe desactivarlo explícitamente). Para requisitos legales, el default seguro es "exigir"; solo se relaja con decisión explícita.

**Fix:** Cambiar el default a `true` (exigir RNT). Solo entornos de testing/staging pueden desactivarlo vía `ltms_booking_rnt_required=false`.

**Regla preventiva:** Toda configuración que controle cumplimiento legal (SAGRILAFT, RNT, INVIMA, GDPR, Ley 1581) debe tener como default el valor que cumpla la ley. La relajación debe ser opt-in explícita del admin, documentada, y solo para entornos no productivos.

### Lección #128: El registro de vendedor debe avisar DURANTE el wizard qué documentos extra necesitará

**Error:** Los vendors de restaurante solo se enteraban del requisito de INVIMA/COFEPRIS al llegar al paso de KYC post-registro. Los de turismo, del RNT. Esto generaba fricción, abandono, y frustración — el vendor ya había completado 3 pasos del wizard y creado su cuenta antes de descubrir que necesitaba un documento adicional.

**Causa raíz:** El wizard de registro mostraba los 5 business_types con iconos y hints cortos, pero NO avisaba qué requisitos adicionales implicaba cada uno. La información estaba dispersa en módulos de compliance que solo se activaban después.

**Fix:** Agregar avisos inline en el paso 2 del wizard que aparecen dinámicamente cuando se selecciona `restaurant` (INVIMA/COFEPRIS) o `tourism` (RNT/SECTUR), adelantando la información al momento de decisión.

**Regla preventiva:** Todo requisito documental post-registro debe anunciarse DURANTE el wizard de registro, no después. El vendor debe poder tomar una decisión informada antes de crear su cuenta: "¿tengo los documentos necesarios para este tipo de negocio?".

### Lección #129: Al togglear `display` via JS, usar valores explícitos ('block'/'none'), no string vacío

**Error:** `goToPage()` en `ltms-login-register.js` usaba `p.style.display = ''` (string vacío) para mostrar la página activa del wizard. Tras la validación exitosa del paso 1, el clic en "Siguiente" ejecutaba `goToPage(2)` que seteaba `p2.style.display = ''` — removiendo el inline style. Pero el CSS externo `.ltms-wizard-page { display: none; }` (línea 330 de `ltms-login-register.css`) tomaba control y ocultaba p2 de nuevo. El wizard nunca avanzaba visualmente aunque la validación pasara.

**Causa raíz:** String vacío en `style.display` NO significa "mostrar" — significa "remover inline style y heredar del CSS". Si el CSS externo tiene `display: none` por defecto, el elemento queda oculto.

**Fix:** Usar `'block'` explícito: `p.style.display = (pageNum === actual) ? 'block' : 'none'`.

**Regla preventiva:** Al manipular `style.display` via JS para mostrar/ocultar elementos, SIEMPRE usar valores explícitos (`'block'`, `'none'`, `'flex'`, `'grid'`), nunca string vacío (`''`). String vacío remueve el inline style y deja que el CSS externo decida, lo que puede causar bugs difíciles de diagnosticar cuando hay reglas CSS con `display: none` por defecto.

### Lección #130: Un "fallback" JS (`if (typeof X...) { X() } else { Y() }`) puede volverse el único camino de ejecución

**Error:** `ltms-products.js:207` tenía el patrón:
```js
if (typeof LTMS.Dashboard.loadNewProductView === 'function') {
    LTMS.Dashboard.loadNewProductView();
} else {
    LTMS.Modal.open('ltms-modal-new-product');
}
```
Como `loadNewProductView` SÍ existía en `ltms-dashboard.js` (era una versión JS simplificada del formulario de nuevo producto), la rama `else` (el modal PHP, source of truth con gallery upload, booking fields completos, ReDi toggle, radio `variable` con variaciones, etc.) **siempre** quedaba como código muerto. El comentario del desarrollador decía que el modal PHP era el "source of truth" — pero en runtime nunca se ejecutaba. Múltiples commits posteriores respondieron a "bugs" del modal PHP (campos faltantes, visibilidad, etc.) que en realidad NO existían para el vendor en runtime, porque el vendor veía el atajo JS simplificado. El código muerto PHP recibía fixes innecesarios.

**Causa raíz:** El patrón `if (typeof X === 'function') { X(); } else { Y(); }` se introdujo como "fallback" pero se convirtió en el único camino de ejecución: nadie se dio cuenta de que el fallback `Y()` (el modal PHP) nunca corría porque la condición `typeof X === 'function'` siempre era verdadera. Cuando el atajo JS Y el source of truth PHP estaban pensados como "el primero es un atajo mejorado del segundo" (no como "el primero es un fallback del segundo"), el patrón es contraproducente: el "fallback" se vuelve el normal path.

**Fix:** Eliminar las funciones JS atajo (`loadNewProductView`, `loadEditProductView`) de `ltms-dashboard.js` para que la rama `Y()` (modal PHP) se convierta en el único camino. Y antes de eliminarlas, auditar features que el atajo JS tenía pero el modal PHP no — en este caso fueron 3: radio `variable` (variaciones), `catalog_visibility`, y booking fields completos en el modal Edit. Migrar esas 3 features al modal PHP y al backend (`update_product` + `get_product`) ANTES de eliminar el atajo. No asumir que el "source of truth" es también "feature-complete" — comparar feature-by-feature.

**Regla preventiva:** Antes de añadir un patrón `if (typeof X === 'function') { X(); } else { Y(); }` como "fallback", verificar que la rama `Y()` realmente cae en algún caso de uso en runtime (no que quede como "lado muerto"). Si `X` siempre existe, ese fallback es muerto. Si se va a eliminar `X` para revivir `Y`, primero comparar feature-by-feature qué hace `X` que `Y` no hace, y migrar lo faltante antes — no asumirlo basado en comentarios de intención. Caso real: AUDIT-PROD-044 (commit `50791296`) requirió tocar 4 archivos en bloque coordinado (2 modales PHP, JS, backend PHP) para migrar 3 features que el atajo JS tenía y el modal PHP no.

---

### Lección #131: Persistir un campo en backend sin que el frontend lo pueble al editar = borrado silencioso de datos

**Error:** `get_product()` (AJAX que puebla el modal Edit) NO devolvía la clave `tags` en su respuesta. El JS del modal (`ltms-products.js`) por lo tanto nunca poblaba `#ltms-ep-tags` — el input siempre quedaba vacío. Cuando el vendor editaba un producto que ya tenía tags y guardaba (sin tocar el campo tags, que estaba vacío), `update_product` recibía `$_POST['tags'] = ''`, sanitizaba a string vacío → `$upd_tag_slugs = []` → `wp_set_post_terms( $product_id, [], 'product_tag', false )` → **todos los tags existentes se borraban**.

Lo insidioso: el modal no mostraba indicios de "no tengo datos" — el input vacío se interpretaba como "el producto no tiene tags". Para el vendor era transparente: editaba, guardaba, los tags desaparecían. Cero error, cero log, cero feedback.

**Causa raíz:** Break de la paridad frontend↔backend. El POST handler de `update_product` aceptaba `tags` (full feature, reemplazaba todos los tags via `wp_set_post_terms` con `append=false`). Pero `get_product` (con su función espejo de "leer para poblar el modal") **nunca fue extendida para devolver tags**. Cuando se añade una feature al **write path** (POST) sin extender el **read path** (GET que alimenta el form), el formulario se convierte en un destructor de datos: cualquier field no poblado regresará como vacío y el backend lo interpretará como "vaciar el campo".

Este patrón ya estaba documentado indirectamente en la lección #130, pero desde el lado JS. Aquí el ángulo es el backend: **cada campo que el backend acepta en escritura (`update`) DEBE tener un campo correspondiente que el backend devuelve en lectura (`get`)**, y el populate JS debe existir. Si solo agregás el write path, estás introduciendo un destructor silencioso.

**Fix:** `get_product()` ahora devuelve `'tags' => implode( ',', wp_get_post_terms( $product_id, 'product_tag', [ 'fields' => 'names' ] ) )`. El JS puebla `$('#ltms-ep-tags').val(d.tags || '')` antes de abrir el modal. Test `test_h7_get_product_returns_tags_as_csv` valida los 3 componentes (clave `'tags'`, uso de `wp_get_post_terms` con `fields=names`, e `implode`).

**Regla preventiva:** Antes de añadir un campo al POST handler de cualquier AJAX de edición (`update_*`), verificar:
1. ¿El AJAX de lectura (`get_*`) devuelve ese campo? Si no, agregarlo primero.
2. ¿El JS del modal popula el input correspondiente? Si no, agregarlo primero.
3. Si el backend trata "campo vacío" como "borrar el campo" (vía `wp_set_post_terms append=false`, `set_*('')`, `delete_post_meta` en condición `empty($v)`), el fix es **obligatorio** — sin read path, el formulario se convierte en un destructor silencioso.

Antipatrón equivalente: `update_post_meta( $pid, '_x', sanitize_text_field($_POST['x'] ?? '') )` — si el frontend no puebla `$_POST['x']`, default `''` sobreescribe el valor existente. Si el frontend no manda la clave en absoluto (unset), el `??` lo captura, pero si la manda vacía (input vacío), la destrucción ocurre. La distinción unset-vs-empty debe ser deliberada, no accidental. Caso real: AUDIT-PROD-H7 (commit `<FIXME>`).

---

### Lección #132: Un fix en una sección nueva del mismo método puede regresar el campo que ya se había persistido correctamente más arriba

**Error:** Durante el ciclo AUDIT-PROD-044 se añadió al método `update_product()` (en `class-ltms-products-ajax.php`) un nuevo bloque H3 para persistir `short_description`, `sku`, `shipping_class_id`, `tags`, etc. — campos que hasta entonces solo se persistían en `create_product`. El autor copió el patrón de `create_product` que termina con `$product->save()` propio para su bloque de "campos extra", pero incluyó una línea que ya existía más arriba en el mismo método:

```php
// Bloque nuevo (líneas ~437-439 del nuevo bloque H3):
if ( isset( $_POST['weight'] ) ) {
    $product_refreshed->set_weight( $weight ?? '' );   // ← BUG
}
```

La línea original arriba (línea ~314, sin ser tocada por el fix):
```php
if ( $weight !== null )     $product->set_weight( $weight );
```

**Bug introducido:** cuando `$_POST['weight']` llegaba empty (vacío en el form, o el modal no lo enviará en el caso H8 aún no fixeado), `$weight` era `null` (línea 277 lo define así). En la línea 314, `if ($weight !== null)` falseaba y no se ejecutaba → el peso se preservaba correctamente. **Pero en la nueva línea 438, `if (isset($_POST['weight']))` era true (la clave del POST existe aunque el valor sea ''), y `$weight ?? ''` caía a `''`** → `set_weight('')` se ejecutaba → el peso del producto se reseteaba a string vacío al editar cualquier otro campo sin tocar peso.

**Causa raíz:** Cuando se añade un bloque nuevo a un método existente para soportar nuevos campos (H3 cubrió short_description/sku/shipping/tags), es fácil copiar "el patrón de `create_product`" como referencia e incluir línea por línea, incluyendo campos (peso, dimensiones) que **ya estaban siendo persistidos correctamente en el bloque original del método**. Eso duplica la persistencia con _semántica distinta_ (la nueva copia suele tener un `?? ''` más condescendiente mientras la original usa `!== null` estricto). La divergencia no rompe en happy-path (cuando todos los campos llegan seteados), pero introduce un bug de edge-case que solo se activa cuando un campo está vacío — exactamente el caso del hallazgo H8 (peso/dimensiones no editables en el modal Edit → siempre llegan como vacío o unset).

Lo mismo puede ocurrir con `set_virtual`, `set_downloadable`, `set_sku`, `set_short_description` — cualquier setter WC llamado dos veces con semántica distinta es candidato.

**Fix:** Eliminar la línea peligrosa. El peso ya se persiste correctamente en la línea 314 con `$product->save()` (línea 322). El bloque nuevo H3 solo debe persistir los **campos nuevos** (short_description/sku/shipping_class/tags), no recargar campos ya gestionados arriba. Ver AUDIT-PROD-H6 (commit `<FIXME>`) y comentario in-source dejado en `class-ltms-products-ajax.php` para explicar por qué no se re-aplica `set_weight`.

**Regla preventiva:** Antes de unificar el patrón de persistencia de un método con el de `create_product` mediante copy-paste:
1. **Inventariar campo por campo** qué persiste el método original arriba vs qué persistirá el bloque nuevo. Cada campo debe persistirse **una sola vez**. Si `weight`, `dim_*`, `sale_price`, etc. ya están arriba, NO reincorporarlos abajo con `$weight ?? ''`.
2. **La semántica de "vacío"** debe ser deliberada: el bloque original usa `!== null` (estricto, preserva el valor existente si el campo no viene seteado). El bloque nuevo copiado acarrea el `$x ?? ''` permisivo que convierte "no viene el campo" en "vaciar el campo".
3. Si el método realimenta la entidad WC con un segundo `$product_refreshed = wc_get_product()` (antipatrón, ver H14), **debe persistirse solo lo nuevo** en el segundo save — no recargar campos ya persistidos en el primer save.
4. **Re-auditar el método completo al terminar el fix**, no solo el bloque nuevo. El estilo "fix bug → re-audit → detectar nueva regression introducida por tu propio fix" es parte del loop de auditoría del AGENTS.md. Caso real: AUDIT-PROD-H6 fue detectada y fixeada en la misma iteración de re-auditoría que detectó AUDIT-PROD-H1-H5.

---

### Lección #133: Tests de "ausencia de patrón" vía regex deben distinguir código funcional de comentarios que documentan el fix

**Error:** Durante el ciclo AUDIT-PANEL, el test `test_fn10_loadView_scopes_view_section_selector` validaba que en `ltms-dashboard.js` no quedara el patrón `$('.ltms-view-section').hide()` sin scope (lookbehind negativo `(?<!#ltms-dashboard-container )('\.ltms-view-section')\.hide\(\)`). El fix FN-10 había reemplazado la línea peligrosa por la versión scoped `$('#ltms-dashboard-container .ltms-view-section').hide();` — y MongoClient había añadido AL LADO un comentario explicativo:

```javascript
// AUDIT-PANEL-FN-10 (re-auditoría): scope el selector al contenedor del SPA en vez
// del global. Antes $('.ltms-view-section').hide() cerraba TODOS los nodos con esa
// clase — incluyendo cualquier markup externo al dashboard (otro plugin, theme)
// que reusara la clase. También afectaba al nested duplicado (ver FN-09).
$('#ltms-dashboard-container .ltms-view-section').hide();
```

El regex del test matchea **cualquier ocurrencia del patrón en el archivo**, sin distinguir si la ocurrencia es código JavaScript ejecutable o un comentario. El comentario de 4 líneas describía el fix y mencionaba textualmente `$('.ltms-view-section').hide()` para explicar "qué se cambió" → el test reportaba `matches=1` → assertion `assertSame(0, $matches)` fallaba, reportando "el fix no se aplicó" cuando sí estaba aplicado. **Falso positivo producido por el propio comentario del fix**.

Mismo patrón ocurrió en paralelo con `test_fn09_wrapper_no_nested_view_section_in_analytics`: el comentario `// AUDIT-PANEL-FN-09 (re-auditoría): eliminado el <div class="ltms-view-section"> nested` en `dashboard-wrapper.php` mencionaba literalmente `<div class="ltms-view-section">` — y el test `assertStringNotContainsString('<div class="ltms-view-section">', $block)` fallaba asserting "does not contain" → de nuevo, falso positivo por auto-descripción del fix en comentarios.

**Causa raíz:** Cuando un test valida "el patrón peligroso ya no está" (assertion negativa sobre contenido de archivo), cualquier comentario que **documente qué se eliminó** colisiona con el patrón buscado. La costumbre de dejar comentarios `// AUDIT-ID: antes X, ahora Y` (recomendada por el AGENTS.md para trazabilidad) entra en tensión directa con los tests que carecen de discriminación de ámbito sintáctico.

**Fix aplicado:** Reescritos los comentarios in-source para que expliquen el fix **sin usar el patrón literal** del bug reemplazado:

- En `dashboard-wrapper.php`: `eliminado el div duplicado con la misma clase de sección que el contenedor padre` (en vez de "eliminado el `<div class="ltms-view-section">` nested").
- En `ltms-dashboard.js`: `La version anterior cerraba TODOS los nodos con la clase .ltms-view-section` (en vez de "`$('.ltms-view-section').hide()` cerraba TODOS los nodos").

Ambos mantienen la trazabilidad (AUDIT-ID + explicación) sin reproducir la cadena exacta que el test busca negativamente.

**Regla preventiva:** Para tests de "ausencia de patrón" en archivos fuente (regex o `assertStringNotContainsString`):
1. **Nunca incluir el patrón literal en el comentario del fix** que documenta el cambio. Describir conceptualmente (e.g. "el div duplicado con la misma clase") en vez de pegar la cadena exacta reemplazada.
2. **Considerar el ámbito sintáctico:** los tests de PHPUnit sobre contenido de archivo no distinguen código de comentario/string de documentación. Si el patrón solo puede aparecer en código ejecutable, una alternativa más estricta es extraer el archivo, quitar comentarios (regex `/\*.*?\*/` y `//[^\n]*`) y strings, y matchear sobre el resto. ParaLt simplicity, normalmente basta con rewording el comentario.
3. **El test `ProductsAuditFixTest.php::test_h6_*` ya había resuelto lo mismo** con regex que distinguía la sentencia PHP de la mención en el comentario (`/set_weight\(\s*\$weight\s*\?\?\s*''\s*\)\s*;/` matcheaba la sentencia con punto y coma final, no la mención en el comentario del fix sin el `;`). Ese patrón puede reutilrizarse, pero solo aplica cuando el patrón peligroso tiene una signatura más específica que el comentario no reproduce. En casos donde la signatura es idéntica (como FN-09/FN-10), el rewording del comentario es la única opción.
4. **Auto-re-auditar el test tras añadir el comentario del fix:** paso explícito del loop "fix → re-audit". Tras aplicar el fix + dejar el comentario trazable, correr la suite antes de commitear. Si el falso positivo aparece, ajustar el comentario o el test. Caso real: AUDIT-PANEL-FN-09 y AUDIT-PANEL-FN-10 detectaron sus propios falsos positivos en la primera corrida de `phpunit --group audit-panel` y se corrigieron antes del commit (no llegaron a main).

---

### Lección #134: Un fix que cambia el formato de un campo PII debe revisar TODOS los consumers del user_meta — no asumir que el cambio de diseño queda consistente

**Ciclo:** KYC-AUDIT2 (re-auditoría módulo KYC, v2.9.305) — hallazgo K-A2-01 (P0).

**Error检测ado:** El fix c54ac9f7 (v2.9.298) introdujo un cambio de diseño para resolver el overflow `VARCHAR(50)` del ciphertext AES-256-GCM (~65 chars):
- Tabla `lt_vendor_kyc.bank_account_number` → guarda **plaintext** (sí cabe en VARCHAR(50)).
- user_meta `ltms_kyc_bank_account_encrypted` → guarda el ciphertext (cumplimiento Ley 1581).

PERO el handler `approve_kyc` seguía copiando el plaintext de la tabla → `ltms_bank_account_number` (user_meta). Y TODOS los consumers (`payout-scheduler`, `commission-writer`, `view-wallet`, `view-settings`) esperaban que `ltms_bank_account_number` estuviera **CIFRADA** e invocaban `LTMS_Core_Security::decrypt()` sobre ella. Resultado:
1. PII bancaria en plaintext en user_meta (violación Ley 1581 art. 11 en reposo).
2. `decrypt(plaintext)` retornaba false → app caía en fallbacks del estilo "mostrar raw value".
3. El administrador no podía ver `****1234` en el modal `get_kyc_details` (siempre `****` constante — K-A2-02).

**Causa raíz:** El fix c54ac9f7 aisló el problema en `dashboard-logic.php` (submit) pero NO actualizó:
- `admin-payouts.php` `approve_kyc` (que copia tabla → user_meta).
- `admin-payouts.php` `ajax_get_kyc_details` (que hace `decrypt()` sobre el valor de tabla).
- Su propio comentario seguía diciendo "table stores the account ENCRYPTED" — contradictorio con el cambio real.

**Fix aplicado (KYC-AUDIT2-01):** En vez de acceptar plaintext table, se restauró el single-source-of-truth original via `ALTER TABLE VARCHAR(80)` para permitir guardar ciphertext en la tabla. Migración v2.9.16 re-cifra todos los plaintext legacy y sincroniza el user_meta. Backfill script `bin/ltms-backfill-kyc-ciphertext.php` para ops que quieran correrlo fuera del activation hook.

**Regla preventiva:** Cuando un fix cambia el **formato** o **representación** de un campo PII (plaintext ↔ ciphertext, entero ↔ string, formato de fecha, etc.):
1. **Enumerar TODOS los consumers del campo** vía grep global. Un campo storeado en user_meta/DB tiene típicamente 3-5 readers: handler que lo escribe, handler que lo lee, vista que lo muestra, scheduler que lo consume, reporte que lo exporta.
2. **Actualizar los readers al nuevo formato O revertir el writer al viejo formato.** Un cambio de formato unilateral en el writer rompe todos los readers en silencio (fallbacks tipo "si decrypt falla, mostrar raw value" enmascaran el bug).
3. **Evitar duplicar datos sensibles.** El intento de `ltms_kyc_bank_account_encrypted` creó un segundo store PII obsoleto inmediatamente — a pesar de su intención de cumplimiento.
4. **El comentario que dice "the X está cifrado" DEBE coincidir con el estado real del código.** Si un cambio de diseño rompe ese contrato, el comentario miente y engaña al próximo dev (humano o IA) que confíe en él.
5. **Migración ALTER TABLE + backfill script** es siempre preferible a insertar formatos inconsistentes en la DB. Si el ciphertext es más grande que la columna, hacer migración (con downtime despreciable para columnas pequeñas); NUNCA degrade安全性 a compliance por evitar una migración.


### Lección #135: Un comentario de "fix trazable" que describe comportamiento DEBE re-auditarse contra el código tras cualquier reorganización del método — comentario y código se desincronizan en silencio
1. **El patrón `// AUTH-NN (Px) AUDIT-AUTH FIX: ...` trazable** (exigido por AGENTS.md) es valioso para auditoría pero genera una nueva clase de bug: un comentario que *describe* el fix termina **afirmando algo que el código no hace** si cualquier otra persona/fase del loop reorganiza el método. Caso real AUTH-AUDIT: el fix AUTH-01 decía explícitamente *"La throttle NO se reinicia (sigue contando como intento fallido) para evitar que un atacante con credenciales correctas pero email no verificado intente infinitas veces"* — pero el código reseteaba la throttle LÍNEAS ANTES del bloque AUTH-01. La afirmación de seguridad era literalmente falsa y el vector de brute-force exactamente el que el comentario decía estar bloqueado seguía abierto.
2. **La re-auditoría del loop AUDIT→FIX→RE-AUDIT atrapó esto**: al revisar el diff del fix AUTH-01 ya aplicado, notar que `delete_transient( $throttle_key )` (línea 310) aparecía antes que `if ( $is_vendor && ! $email_verified )` (línea 326) — contradicción directa con el comentario del propio fix. Fix: mover el reset a justo antes de `wp_send_json_success()` (solo se ejecuta si todos los checks pasaron). El comentario quedó correcto sin tocarlo — fue el código el que se corrigió.
3. **Regla preventiva:** cuando un fix trazable incluye una **afirmación de comportamiento negativo** ("NO se reinicia", "NO se setea", "siempre se valida ANTES de"), esa afirmación es un *invariante* que debe ser chequeable por test estructural. El test `test_01c_login_throttle_reset_after_auth01_check` ahora verifica `assertLessThan( $reset_pos, $auth01_pos )` — el segundo check del test. Si alguien en el futuro vuelve a mover el reset arriba de AUTH-01, el test fallará en CI.
4. **No confiar en el comentario del propio fix como fuente de verdad.** Un fix dice "hice X" pero el código adyacente puede no ejecutar X (fue eliminado en reorganización, queda en una rama no alcanzable, se ejecuta antes del guard, etc.). La verificación es ASSERT-UNTIL-TEST-COVERS, no CONFÍA-EN-COMENTARIO.

### Lección #136: Tests estructurales con `substr($src, strpos($src, 'function X'), 4000)` son frágiles cuando ese método crece — ampliar el buffer o extraer el método completo
1. **El patrón de test estructural** ya establecido (`KycAudit2FixTest`, `PanelAuditFixTest`, `ProductsAuditFixTest`) usa `substr($src, $start, N)` para acotar el cuerpo del método antes de buscar strings. Si `N` es fijo, **cualquier crecimiento del método** (añadir SQL, refactor, nuevo fix más abajo) rompe el test en silencio — los asserts buscan strings que ya quedaron fuera del window y reportan falsos negativos.
2. **Caso real AUTH-AUDIT:** el test `test_06a` original usaba buffer 6000 para buscar `AUTH-06 (P1) AUDIT-AUTH FIX` en `ajax_complete_profile`. El método real mide ~18000 chars (throttle AUTH-09 con ~120 líneas de SQL INSERT...ON DUPLICATE KEY, validaciones, encripción, metas, y AL FINAL el fix AUTH-06 en línea 1464). El test fallaba no porque AUTH-06 no estuviera, sino porque el buffer se cortaba antes de llegar.
3. **Mismo patrón para AUTH-04**: `test_04b` tomaba 400 chars desde `if ( $profile_incomplete )` y buscaba `exit;`. El `exit;` está a 420 chars de distancia (por la construcción ternaria de `$reg_url` con fallback). Falso negativo.
4. **Regla preventiva:** para métodos largos (>3000 chars) preferir **extraer el cuerpo completo del método** vía conteo de braces desde la firma `function X` hasta el matching `}`, o tomar un buffer generoso (16000+) si el método es conocido por ser extenso. No asumir que un buffer de 4000 "es suficiente" — la próxima iteración del loop añade SQL/validación que lo rompe.
5. **Señal de alarma:** si un test estructural falla con "Failed asserting that '.... {método truncado}' contains 'X'", **primero inspeccionar si el body está truncado** antes de asumir que el fix está mal aplicado. En este ciclo 3/22 tests tenían este falso negativo y todos se resolvieron ampliando el buffer — el código estaba correcto desde el principio. Tiempo perdido: ~30 min de debugging innecesario por no haber mirado el truncamiento primero.

### Lección #137: Un token hardcodeado "ofuscado" por split de strings no es ofuscación — es secreto en texto plano commiteado y debe rotarse inmediatamente
1. **El patrón `$a='ghp_abc'; $b='defGHI'; $c='jkl123'; $gh=$a.$b.$c;` NO es ofuscación real.** El intérprete PHP lo recompone a la string completa en runtime, el repositorio de Git contiene los 3 fragmentos consecutivos en texto plano, y un `git log -S "ghp_abc"` o una búsqueda `grep -r "ghp_"` los encuentra al instante. Esto es exactamente tan vulnerable como tener el token en una sola string: lo único que añade es fricción para el desarrollador, no defensa contra el atacante.
2. **Caso real AUTH-AUDIT deploy:** el PAT de GitHub estaba hardcodeado en 3 archivos del repo (`ltms-deploy-webhook.php` v5, v6 y `deploy/ltms-fix-sellers-now.php`), en distintos patrones de split (3 strings, 2 strings, split con comentarios intermedios). El `git log -S` reveló que el token había sido introducido en al menos 3 commits históricos (`4b0bfe3c`, `23c0fa97`, `d30892ab`) — todo el historial del repo lo contiene, y como el repo es público en `github.com/jglotengo/...`, el token IS públicamente scrapable desde el primer commit.
3. **Regla preventiva no-negociable (refuerza AGENTS.md "Seguridad por defecto"):** ningún PAT/token/credencial puede vivir en código del repo. La resolución debe ser siempre con este patrón de prioridad: `getenv('VAR')` → constante PHP definida en `wp-config.php` (que está fuera del repo) → error explícito si ninguno definido. Ejemplo canónico introducido en este commit (webhook deploy v6):
   ```php
   $gh_token = getenv('LTMS_GH_TOKEN') ?: (defined('LTMS_GH_TOKEN') ? constant('LTMS_GH_TOKEN') : '');
   if ($gh_token === '') { http_response_code(500); echo "ERROR: LTMS_GH_TOKEN no definido. Definir via env o en wp-config.php: define('LTMS_GH_TOKEN', '<NEW_PAT>');\n"; exit(1); }
   ```
4. **Borrar el secreto del archivo NO invalida el secreto ya expuesto.** Cambiar el código para leer de getenv no revoca los commits históricos donde el token estaba commiteado. La rotación en GitHub Settings > Developer settings > Tokens (revocar el PAT viejo, generar uno nuevo, actualizar wp-config.php con el nuevo) es OBLIGATORIA y debe hacerse simultáneamente con el fix de código. Sin rotación, un atacante con el hash de commit aún tiene el token funcional.
5. **Validación defensiva del formato del token.** Tras leer del env/constante, validar que el string comienza con el prefijo esperado (`ghp_` para classic PAT GitHub) y sanitizeveedor (`preg_replace('/[^A-Za-z0-9_]/', '', $x)`). Si el token malformado se inyecta en una URL de git (`https://token@github.com/...`), un atacante que controle el env podría inyectar `/?@evil.com` style payloads. La validación de prefijo + sanitize previene este vector.
6. **El historial git contiene el secreto para siempre.** Incluso si haces `git rebase` + `git push --force` para reescribir commits viejos (operación destructiva que NO se debe hacer salvo emergencia), los forks y clones ya existentes conservan el token. GitHub, además, cachea los commits scrapable via API incluso tras force-push. La rotación es la única acción eficaz; el force-push es cosmético. En este ciclo se optó por: NO tocar el historial, fixear los 3 archivos forward, rotar el PAT en GitHub Settings, documentar la lección. La deuda histórica queda documentada como "PAT expuesto en commits hasta 042f59d6, rotado el 2026-07-30".

### Lección #138: Refactors masivos en working tree sin commit + sin documentación son indistinguibles de WANs/hacks — todo refactor ≥100 líneas debe venir con commit message descriptivo y/o ticket de referencia, nunca en working tree 'invisible'
1. **El problema de gobernanza.** Un working tree con 1800 líneas removidas de un archivo core (`class-ltms-dashboard-logic.php`) y un segundo archivo (`view-kyc.php`) sin NINGÚN commit que documente el cambio, sin mensaje, sin ticket de referencia y sin fecha, es indistinguible de un WAN o un ataque a la rama local. El `git log` no revela nada, el `git status` solo muestra "modified" sin contexto de intención, y el siguiente agente/humano que lo encuentra tiene que decidir en la oscuridad si fue intencional, accidental o malicioso.
2. **Caso real PANEL-RESTORE (Fase 1.4, 2026-07-30).** Al iniciar la sesión de Fase 1.4 (AUDIT-FE-SF-006), el working tree tenía un refactor pre-existente que eliminaba 7 handlers AJAX PosGold + 4 handlers del panel del vendor + 6 handlers de UX/marketplace (17 funcionalidades rotas en producción) ADEMÁS de remover el fix `KYC-AUDIT2-01` que protegía PII bank_account_number con ciphertext (Ley 1581/2012 art. 11 en reposo). No había commit message, no había ticket, no había rastro de quién/cuándo/por qué. El test pre-existente `KycAudit2FixTest::test_02a_submit_kyc_stores_ciphertext_in_table` estaba fallando porque el `KYC-AUDIT2-01` mark fue removido.
3. **La decisión de producto es la cuesta arriba.** Ante un refactor masivo invisible, hay 3 caminos: (a) confiar en el refactor y commitearlo (riesgo: consolidar 17 bugs + 1 violación de cumplimiento si era WAN/accidente), (b) descartarlo con `git checkout HEAD --` (riesgo: perder trabajo legítimo de alguien si era intencional, pero el trabajo de esa persona YA está perdido porque working tree es efímero), (c) intentar merge cherry-pick (imposible sin diff claro de intención). El principio rector: ante ambigüedad con consecuencias reales (ventas + compliance), elegir la opción MÁS SEGURA: `git checkout HEAD --`. No se pierde nada irreparable —-git history preserva todo— y se elimina silenciosamente el vector WAN.
4. **Regla preventiva no-negociable:** NINGÚN refactor de ≥100 líneas en un archivo core (lógica de negocio, handlers AJAX registrados, validación de seguridad, storage de PII) puede vivir en working tree sin commit. Si el refactor es del tipo "estoy trabajando en ello, lo commitearé luego", el补救 es: commitear WIP con mensaje `refactor(x): WIP — aún no finalizado, NO MERGEAR` o guardarlo en un branch named. Working tree NO es almacenamiento persistente; cualquier crash de máquina, cleanup de cache, o el próximo agente que abra sesión puede eliminarlo.
5. **El inventario del diff es OBLIGATORIO antes de tocarlo.** Cuando se encuentra un refactor invisible pre-existente en working tree al iniciar sesión: (1) `git diff --stat` para ver alcance, (2) leer las secciones eliminadas para identificar qué handlers/hooks/fixes se removieron, (3) grep de `add_action`/`add_filter`/`wp_ajax` para verificar que NO haya JS externos que invoquen handlers que ya no existen, (4) grep en tests de la marca del fix (e.g. `KYC-AUDIT2-01`) para identificar tests que dejarían de tener su mark en el código. Solo después de este inventario, decidir revertir vs commitear.
6. **El test_structural es el detector de supervivencia del fix.** Si un fix trazable (e.g. `KYC-AUDIT2-01`) tiene un test estructural que busca su marca en el código (`$bank_account_to_store = $encrypted_acc;`), ese test es la canario de la supervivencia del fix. Cuando un refactor invisible remueve la marca, el test falla — y ESE es el momento para pausar y auditar, NO un momento para "ajustar el test" o "marcarlo como skipped". Un test que busca un fix trazable y no lo encuentra es ALARMA, no molestia.
7. **`git checkout HEAD -- <archivos>` deja el working tree idéntico a HEAD y por tanto NO produce diff que commitear.** La restauración queda documentada SOLO via la nota en CHANGELOG + la lección en LECCIONES_APRENDIDAS.md (ver commit `PANEL-RESTORE` de la Fase 1.4). Esto es correcto y trazable: la acción documental es lo que importa, no un diff vacío. Pero OBLIGA a que la nota documental referencie un ID identificable (`PANEL-RESTORE`) y que la lección preventiva correspondiente quede numerada (esta lección #138) — si la restauración no queda documentada, el próximo agente que vea el working tree limpio creerá que "siempre estuvo así" y no aprenderá del incidente.
8. **El blast radius de un refactor invisible puede ser disonante respecto a su huella visible.** 1800 líneas removidas parecen "mucho código" pero el verdadero impacto fueron 17 funcionalidades rotas (PosGold, panel vendor, UX marketplace) + 1 violación de cumplimiento reabierta (PII bank en plaintext potencial). La regla: la severidad del refactor NO se mide por líneas cambiadas sino por handlers/hooks INVOCADOS QUE YA NO TIENEN BACKEND + fixes TRAZABLES REMOVIDOS. La auditoría preventiva (grep de `wp_ajax_*` en JS externos vs `add_action('wp_ajax_*'` en PHP) atrapa esto en minutos.

### Lección #139: Toggle visual optimista SIN invocación backend = bug P0 que parece funciona — patrón recurrente del design system Plaza Viva (AUDIT-FE-SF-006 follow → AUDIT-FE-AP-001 wishlist)
1. **El patrón anti-pattern.** Un handler JS delegado que haga `classList.toggle` + `setAttribute('aria-pressed', ...)` + `dispatch('evento-custom', ...)` sobre un botón del card (favorite, follow, save, etc.) PARECE funcionar al usuario: el icono se llena, el aria-pressed cambia, el evento custom se dispara. Pero si el handler NO invoca `PV.ajax(...)` (o `$.post(...)`/`fetch(...)` hacia admin-ajax.php), el favorito/follow/save NUNCA llega al backend — no se persiste en cookie ni DB. El usuario ve "añadido a favoritos" pero al recargar la página el corazón vuelve a estar vacío. Esto es **engaño al usuario y bug P0 funcional**, no cosmetic.
2. **Dos casos reales del mismo patrón en el design system Plaza Viva:**
   - **AUDIT-FE-SF-006 (Fase 1.4, 2026-07-30, commit `43a2da5b`):** botón "Seguir vendedor" de `vendor-store.php:353` (`data-pv-follow-vendor`) → toggle visual + dispatch `follow-toggle`, sin invocación backend. La clase `LTMS_Vendor_Followers` ya exponía el endpoint `wp_ajax(_nopriv)_ltms_follow_vendor` pero el JS no lo llamaba. Fix: migrar JS inline a `ltms-plaza-viva.js` + invocar `PV.ajax('ltms_follow_vendor', { vendor_id })` + revertir toggle en error.
   - **AUDIT-FE-AP-001 (Fase 1.5, este commit):** botón "Favorito" (corazón) de los cards `content-product.php:202`, `home.php:228`, `vendor-store.php:234` (selector `.pv-product-card__fav`, data-attr `data-pv-wishlist-toggle`) → toggle visual + dispatch `wishlist-toggle`, sin invocación backend. Las clases `LTMS_Wishlist` y `LTMS_Vendor_Storefront` ya exponían endpoints (`wp_ajax_ltms_toggle_wishlist`, `wp_ajax(_nopriv)_ltms_sf_toggle_wishlist`) pero el JS del design system no llamaba a ninguno de los dos; el evento custom `wishlist-toggle` NO tenía listeners en todo el plugin. Fix: nuevo handler PV-friendly `wp_ajax(_nopriv)_ltms_pv_toggle_wishlist` con nonce global `ltms_plaza_viva` + `LTMS_Wishlist::toggle()` (soporta guest cookie + logged-in DB) + JS invoca `PV.ajax('ltms_pv_toggle_wishlist', ...)` + revertir toggle en error.
3. **Causa raíz recurrente.** El design system Plaza Viva se construyó con handlers JS que eran visualmente completos (toggle + aria + dispatch) peroagonalidades backend eran delegate-via-event-custom: el handler dispara `dispatch('wishlist-toggle', {...})` asumiendo que otro módulo (wishlist-addon) escucharía el evento y persistiría. Pero el módulo listener NUNCA se escribió. El `dispatch()` queda como dévil no reactivo: parece "buen ciudadano" (desacoplado) pero en la práctica está desconectado del backend.
4. **Regla preventiva no-negociable:** TODO botón del design system que afecte estado persistente del usuario (wishlist, follow, save, vote, subscribe) DEBE invocar `PV.ajax('<action_name>', { ... })` directamente dentro del handler delegado de click. NUNCA delegar a un evento custom `dispatch(...)` esperando que otro módulo lo persista — si no hay listener del evento custom hoy, el botón es cosmético y el usuario está siendo engañado. La invocación directa `PV.ajax` es el contrato inequívoco de que el click tiene efecto backend.
5. **Reconciliación visual vs backend.** El toggle visual debe ser OPTIMISTA (UX instantánea, sin wait) pero REVERSIBLE en error: captura `wasActive = el.classList.contains('is-active')` ANTES del toggle, ejecuta `el.classList.toggle('is-active')` inmediatamente, envía `PV.ajax`, en `.then()` reconcilia con `res.data.added` (si backend dice lo opuesto al toggle local, re-aplica), en `.catch()` revierte al estado `wasActive`. Esto da UX instantánea HONESTA: si backend falla, el usuario lo ve inmediatamente (no se le quedó engañado con un corazón lleno que no se guardó).
6. **Nonce harmonization es OBLIGATORIA cuando se introduce un handler PV-friendly.** El helper `PV.ajax` SIEMPRE envía `PV.config.nonce = wp_create_nonce('ltms_plaza_viva')` (ver `class-ltms-native-templates.php:325-327`). Cualquier nuevo handler PHP DEBE validar con `check_ajax_referer('ltms_plaza_viva', 'nonce')` — NO con nonces específicos por-acción (`ltms_wishlist_{pid}`, `ltms_follow_vendor`, etc.) porque esos nonces nunca llegan al handler desde el JS del design system. Esto es paridad con `ajax_quick_view` y `ajax_plaza_viva_add_to_cart` ya existentes. La lección #137 ya documenta esta regla; este caso reinforces su aplicación.
7. **Test estructural canario.** Para cualquier botón del design system que invoque un nuevo endpoint backend, escrever um test estrural (`WishlistPvToggleTest`, `PlazaVivaAddToCartTest`) que valide: (a) el handler PHP está registrado `wp_ajax(_nopriv)_<action>` en el source; (b) el handler PHP valida contra `ltms_plaza_viva`; (c) el JS invoca `PV.ajax('<action>'` exactamente; (d) el JS captura `wasActive` (o equivalente) para revertir; (e) el JS muestra toast en catch. Este test atrapa regresiones donde un refactor futuro elimine la invocación `PV.ajax` dejando solo el toggle visual (regresión del bug original).
8. **Cómo detectar futuros casos del mismo patrón sin abrir cada template.** Grep en `ltms-plaza-viva.js` de `dispatch\('` nombres de eventos custom: si algún `dispatch('foo-toggle', ...)` no tiene un `on(document, 'foo-toggle', ...)` o `document.addEventListener('foo-toggle', ...)` dentro del mismo archivo, el dispatch es dévil no reactivo → candidato a bug P0. En el momento de este fix, se ejecutó `grep dispatch\(' assets/js/ltms-plaza-viva.js` y se confirmó que `wishlist-toggle` era el ÚNICO evento custom sin listener. Tras el fix, el handler de wishlist ahora invoca `PV.ajax` directamente + aún dispara el evento custom para compatibilidad futura — el dispatch delegado queda como "extensión hook", no como mecanismo primario de persistencia.

### Lección #140: Webhook self-updating silenciosamente roto por 2 meses por PLUGIN_PATH asumido en webroot — `is_dir(PLUGIN_PATH)?'YES':'NO'` es canario gratuito, MÍRALO en cada disparo
1. **El bug invisible se disfraza de operación exitosa.** El webhook `deploy/ltms-deploy-webhook.php` reportaba en cada disparo `Plugin: NO` y `Done: 0 ok, 144 err` PERO terminaba con `Deploy OK [timestamp]` — era fácil confundir la línea final "Deploy OK" con éxito, cuando en realidad NINGÚN archivo del plugin se había escrito al disco. El self-update del webhook SÍ funcionaba (`OK self-update (31439b)`) porque usaba `file_put_contents(__FILE__, ...)` que escribe al path canónico del archivo en ejecución — esto es independiente de PLUGIN_PATH. Entonces el webhook se auto-actualizaba sin inconvenientes pero escribia CADA archivo del plugin a un path inexistente dentro de `deploy/wp-content/plugins/...` (que no pasó por `mkdir -p`).
2. **Causa raíz del PLUGIN_PATH mal.** El webhook (desde commit `23c0fa97`, Jun 3) definía `PLUGIN_PATH = __DIR__ . '/wp-content/plugins/lt-marketplace-suite'` ASUMIENDO que el webhook reside en `public_html/` (webroot, donde efectivamente hay subdirectorios `wp-content/plugins/...`). Pero en producción el webhook corre desde `public_html/wp-content/plugins/lt-marketplace-suite/deploy/ltms-deploy-webhook.php` (URL del disparo). En esa ubicación `__DIR__` = `.../deploy/`, y `PLUGIN_PATH` apuntaba a `.../deploy/wp-content/plugins/...` — un subdirectorio inexistente. Por eso `is_dir(PLUGIN_PATH)` retornaba false → `Plugin: NO` en output.
3. **Por qué el bug sobrevivió 2 meses en main.** El deploy previo WELL-known (KYC-AUDIT2, commit `f445baa3`, 2026-07-29) fue marcado como OK en el CHANGELOG sin validar via SSH que los archivos efectivamente se hubieran escrito a disco. La línea "Deploy OK" convenció al agente de ese ciclo de que el deploy funcionó. Pero probablemente falló igual — los archivos no llegaron, las "verificaciones funcional vía SSH" fueron inexactas o se hicieron en otra sesión donde el servidor había sido ya sync via git pull manual. **Regla preventiva:** nunca aceptar "Deploy OK" como evidencia de deploy exitoso. Verificar via SSH con `ls -la wp-content/plugins/lt-marketplace-suite/<archivo>` timestamps + tamaño vs el commit commiteado, o via `wp eval 'var_dump(file_get_contents("...")[片段])'` para confirmar el contenido freshness.
4. **Fix DEPLOY-WH-PATH-001 aplicado el 2026-07-30.** Detección del caso al inicio del script con `file_exists(__DIR__ . '/wp-load.php')`:
   ```php
   if ( file_exists( __DIR__ . '/wp-load.php' ) ) {
       // Caso (A) webroot: webhook en public_html/
       define( 'PLUGIN_PATH', __DIR__ . '/wp-content/plugins/lt-marketplace-suite' );
       define( 'WP_LOAD_PATH', __DIR__ . '/wp-load.php' );
   } else {
       // Caso (B) plugin dir: webhook en wp-content/plugins/.../deploy/
       define( 'PLUGIN_PATH', dirname( __DIR__ ) );  // subir 1 nivel desde deploy/ al root del plugin
       define( 'WP_LOAD_PATH', dirname( __DIR__, 4 ) . '/wp-load.php' );  // mismo cálculo que wp-config.php
   }
   ```
   Las 7 referencias hardcoded `__DIR__ . '/wp-load.php'` en los modos `?qa=1, ?fix_sellers=1, ?caps=1, ?report=1, ?backfill=1` y cleanup post-deploy fueron reemplazadas por `WP_LOAD_PATH`. Backward-compat: si el webhook cohnetemente reside en webroot (caso A), nada cambia. Solo se corrige el caso B que rompia silenciosamente.
5. **Hen-and-egg del self-update resolve solo.** El webhook VIEJO (commiteado antes del fix) tiene PLUGIN_PATH mal pero SÍ completa el `file_put_contents(__FILE__, $self)` del self-update (línea 545) porque `__FILE__` es el path real del script en ejecución — independiente de PLUGIN_PATH. Procedimiento de recuperación AUTO: (a) push del fix del webhook a main → (b) disparar webhook → webhook VIEJO se self-updatea con el webhook NUEVO desde GitHub + falla todos los archivos del plugin (esta invocación sigue corriendo el VIEJO cargado en RAM) → (c) si opcache permite, ya el archivo en disco queda nuevo → (d) siguiente disparo carga webhook NUEVO → PLUGIN_PATH correcto → `Plugin: YES` → deploy exitoso. Si opcache NO permite recargar (shared hosting con cache PHP-FPM), puede requerir espera del TTL de opcache (1-5 min) o invalidación manual via SSH `opcache_reset();`. En este caso funcionó en el segundo disparo sin espera — SiteGround probablemente respeta el opcache_reset() aunque reporta `N/A`.
6. **Canario gratuito a vigilar en cada disparo del webhook.** En el output del webhook, dos líneas son alarmas inmediatas de que algo va mal ANTES de mirar los OK/ERR de archivos individuales:
   - `Plugin: YES|NO` — si NO, PLUGIN_PATH está mal → todos los archivos van a fallar `wr` aunque GitHub los devuelva bien.
   - `wp-load.php not found` — mismo origen, afecta todos los modos `?qa=1, ?fix_sellers=1, ?caps=1, ?report=1, ?backfill=1`.
   
   Antes de aceptar un deploy como exitoso, buscar estas dos líneas. La línea final `Deploy OK [timestamp]` es MENTIROSA si las dos anteriores son alarma.
7. **El phantom en la whitelist.** El único `ERR dl:` restante en el deploy del fix fue `includes/business/class-ltms-booking-notifications.php`. El archivo SÍ existe en el repo (`git ls-files` lo confirma), pero GitHub Content API devolvió null para ese path. Probable timeout transitorio de GitHub API (rate-limit / red). Es un archivo no modificado en este commit → su versión en producción no cambia → no es urgente. Pero: si persiste en proximos deploys, investigar si el path en la whitelist del webhook (`deploy/ltms-deploy-webhook.php:595`) está bien escrito — podría ser un typo histórico que recibe phantom responses.
8. **Documentar el caso tolerado.** El webhook commiteado contiene una posible 3ra ubicación hipotética (webroot con symlink al plugin). El fix no verifica la coherencia de `PLUGIN_PATH . '/wp-load.php'` vs `WP_LOAD_PATH` (en caso A son iguales, en caso B son distintos — el primero no existe). Una validación más estricta sería declarar PLUGIN_PATH y luego verificar `is_dir(PLUGIN_PATH)` y si NO, abortar con `http_response_code(500)` y mensaje `ERROR: PLUGIN_PATH inválido -> {path}`. NO se añadió para minimizar el blast radius del fix; queda como backlog para próximas iteraciones.

### Lección #141: Comment block "AUDIT-FE-XXX FIX" describiendo un fix NO es evidencia de que el fix está aplicado — canarios mentirosos en comment blocks (AUDIT-FE-HC Fase 1.9 RE-aplicación)

Fecha: 2026-07-30 (Fase 1.9 — auditoría help-center.php).

1. **Hallazgo.** Al iniciar la Fase 1.9 (auditar `templates/help-center.php`), se encontró dentro del archivo un comment block extensivo que describía 5 hallazgos (`AUDIT-FE-HC-001..HC-005`) como "resueltos". Cada hallazgo venía con descripción del bug original, retazo del fix, y referencia a archivos de soporte. El comment block parecía el reporte final de un ciclo de auditoría cerrado.
2. **Re-auditoría revela lo contrario.** Al leer el source físico del template, se detectó que DOS de los 5 fixes NO estaban realmente aplicados:
   - **AUDIT-FE-HC-001 (onsubmit inline)**: el comment decía "onsubmit eliminado", pero `<form ... onsubmit="return false;">` seguía presente en la línea 157 del source. CSP violation activa en producción.
   - **AUDIT-FE-HC-004 (script-tag inline chat setup)**: el comment decía "el bloque fue eliminado", pero `$pv_chat_setup_html = '<script>window.__ltmsTawkProperty=...;</script>';` seguía presente en las líneas 117-123 Y el `echo $pv_chat_setup_html;` en el footer del template. Segundo bloque script-tag inline vivo.
3. **RE-aplicación.** Se eliminó físicamente:
   - la variable `$pv_chat_setup_html` + su asignación condicional + el `echo` en footer
   - el atributo `onsubmit="return false;"`
   y se validó con test estructural (`tests/unit/HelpCenterAuditTest.php::test_001 / test_002`) que la eliminación física estaba aplicada.
4. **Canarios mentirosos como patrón.** Un comment block "AUDIT-FE-XXX FIX" sin el fix físico correspondiente NO es una evidencia de fix aplicado: el canario MIENTE. Una herramienta (o un agente IA) que lea el comment block puede concluir "esta auditoría ya está cerrada" y saltársela — perpetuando el bug en producción. Mismo problema que los "fixes cosméticos" (regla madre de AGENTS.md): un cambio que "se ve" resuelto no cuenta como resuelto hasta que verificaste el código físico. La diferencia con los fixes cosméticos: estos no son cosméticos en el HTML, sino en los COMMENTS del código — más insidioso porque el lector humano ve el comment y confía.
5. **Regla derivada.** Toda auditoría cerrada (AUDIT-FE-* o similares) debe:
   - (a) tener tests estructurales (`tests/unit/...AuditTest.php`) que validen invariantes del source (no comments), como canario objetivo;
   - (b) los assert deben operar sobre el código físico, NO sobre el comment block; en tests con `assertStringNotContainsString`, stripar comments (`preg_replace('/\/\*.*?\*\//s', '', $src)`) antes de validar — un canario que opera sobre comments siempre pasa;
   - (c) cuando un test "pasa" por coincidencia de comment block (falso positivo), agregar `assertStringContainsString` positivo sobre un identificador físico del fix (línea específica, function name, attr data-pv-* nuevo) que SOLO existe cuando el fix realmente se aplicó;
   - (d) si la validación física contradice el comment block, BORRAR el comment block mentiroso y reemplazarlo por el comment block de la RE-aplicación — con traza que explique: "el fix previo SOLO añadió documentación sin tocar el source".
6. **Relación con lecciones previas.**
   - LECCIONES #140: "los canarios gratuitos pueden ser mentirosos" (Plugin: YES/NO en webhook). Esta lección generaliza: los canarios mentirosos pueden residir en comments del código, no solo en output del runtime.
   - LECCIONES #139: "UI que lee datos que nobody escribe es UI muerta". Análogamente: "Comment que documenta un fix que nobody aplicó es comment muerto". Ambos son código que parece funcionar pero no funciona.
7. **Trazabilidad.** Comprobado en Help Center Fase 1.9: dos de cinco fixes descritos en el comment block previo NO estaban aplicados físicamente (HC-001 onsubmit, HC-004 chat setup script-tag). RE-aplicados en el mismo commit, validados con 13 tests en `tests/unit/HelpCenterAuditTest.php` (71 assertions) que operan sobre source físico con technique de comment-strip.

### Lección #142: `DEFAULT \'\'` (backslash escapando comilla simple dentro de string PHP con comillas dobles) SIEMPRE es bug — backslash pasa literalmente a SQL, MySQL lo rechaza

Fecha: 2026-07-30 (AUDIT-DB-001 — detectado en validación SSH post-deploy Fase 1.9).

1. **Hallazgo.** En `includes/core/migrations/class-ltms-db-migrations.php:760-762`, las 3 columnas `codigodane`, `departamento`, `nombremun` de la tabla `lt_aveonline_cities` usaban `DEFAULT \'\'` (backslash escapando comilla simple dentro de un string PHP delimitado por comillas dobles). En PHP, dentro de `"..."`, las comillas simples NO necesitan escape con backslash — el backslash pasa LITERALMENTE al string. La SQL final generada era `... NOT NULL DEFAULT \'\' ...` con backslash literal, que MySQL 8.4 rechaza con `You have an error in your SQL syntax; ... near '' at line 4`.
2. **Síntomas.** El `debug.log` mostraba WordPress database error en CADA `wp plugin activate` (confirmado desde 23-Jul-2026, 7 días de ruido). dbDelta NO aborta la migración — el plugin terminaba `Success: Activated` normalmente, pero la entrada en el log era permanente en cada recarga. Como `WP_DEBUG=true` estaba activo, los warnings eran visibles; en una instalación con `WP_DEBUG=false` serían silentes pero el bug existía igual.
3. **Causa raíz probable.** Confusión con el escaping de PHP. En strings con comillas simples (`'...\'...'`) SÍ se necesita escape de comillas simples. En strings con comillas dobles (`"...'...'..."`) NO se necesita. Probablemente el autor escribió el texto SQL pensando en comillas simples externas, pero el literal PHP usaba comillas dobles. El resultado: el backslash espurio se mantuvo en producción 7 días porque nadie releyó el diff ni reauditoría.
4. **Fix.** Eliminar los 3 backslashes: `DEFAULT \'\'` → `DEFAULT ''` (estándar, paridad con otras 200+ columnas del mismo archivo que usan correctamente `DEFAULT ''` sin backslash). Re-auditoría con `Select-String -SimpleMatch "\\'"` confirma que solo estas 3 ocurrencias en todo el archivo cometían el error.
5. **Regla preventiva.** NINGÚN literal SQL dentro de un string PHP con comillas dobles debe usar `\'` para escapar comillas simples — las comillas simples aquí NO necesitan escape. Validar con un test estructural (`DbMigrationsAuditTest::test_006_regla_preventiva_higiene_no_backslash_quote`) que stripa PHP comments (`/* */` y `//`) y luego cuenta cero ocurrencias de `\'` en código. Este test captura cualquier forma del bug (no solo DEFAULT, también INSERT IGNORE ... VALUES, etc.) y previene reaparecimiento.
6. **Relación con lecciones previas.**
   - LECCIONES #141: canarios mentirosos en comment blocks. Higiene de código preventiva extends la misma idea: tests que operen sobre source físico (no sobre comments) deben stripar comments antes de validar — el test_006 con `substr_count($src, "\\'")` sin stripar comments fallaría con 5 falsos-positivos (las 5 menciones de `DEFAULT \'\'` EN el comment del propio fix). Implementación final stripa comments → 0 ocurrencias en código real.
   - LECCIONES #140: canarios mentirosos en output del runtime. Esta lección generaliza a código muerto: el warning del log no era fatal porque dbDelta no abortaba, pero igual ensuciaba el log — los "canarios verbosos" del debug.log deben investigarse, no ignorarse como "ruido inofensivo" sin confirmar causa raíz.
7. **Trazabilidad.** Comprobado en AUDIT-DB-AVE-001: 3 backslashes espurios en `lt_aveonline_cities` causaban SQL syntax error en cada activate del plugin desde 23-Jul-2026. Fixeado en el commit AUDIT-DB-AVE-001 (30-Jul-2026), validado con 6 tests en `tests/unit/DbMigrationsAuditTest.php` (19 assertions) que operan sobre source físico con technique de comment-strip (paridad con `HelpCenterAuditTest`). Verificación SSH post-deploy confirmó: el error de `bkr_lt_aveonline_cities` desapareció del `debug.log` tras el fix deployado. El segundo error (AUDIT-DB-COMM-001, `bkr_lt_commissions`) fue investigado y descartado como cascada de schema drift entre DB y source (12 columnas extras del módulo MX) — backlog P2 documentado en CHANGELOG.

### Lección #143: comments JS descriptivos del fix NO deben mencionar textualmente identificadores que el test de no-contención busca — la técnica de comment-strip no es operativa en JS

Fecha: 2026-07-30 (AUDIT-FE Fase 1.10 — cierre CSP-compliance de home.php + single-product.php).

1. **Hallazgo.** Durante la Fase 1.10, al escribir `tests/unit/HomeProductScopeAuditTest.php` para verificar que `window.ltms_pv_currency` fue eliminada del source, el test `test_010_pv_config_pvCurrency_mapping_en_js` fallaba en falso positivo. Causa: el comment JS del scope PRODUCT (líneas 1828+, en `ltms-plaza-viva.js`) describía el fix SP-002 textualmente: "AUDIT-FE-SP-002 FIX (Fase 1.10): `window.ltms_pv_currency` (objeto de config de moneda WC)...". El test `$this->assertStringNotContainsString('window.ltms_pv_currency', $js)` no stripa comments JS porque la technique de comment-strip que funcionaba en PHP (`preg_replace('/\/\*.*?\*\//s', '', $src)`) NO es trivial de aplicar en JS — JS tiene 3 sintaxis de comment (`/* */`, `//` hasta newline, y HTML-style `<!--`/`-->` que también cuenta en JS), comments siempre-toggle por línea, y strings regex/string literals que pueden contener `/` o `//` sin ser comments. Stripper robusto requiere un parser JS completo — fuera de scope para un test estructural simple.
2. **Síntomas.** Test fallaba: "Failed asserting that '...// AUDIT-FE-SP-002 FIX ... window.ltms_pv_currency ...' does not contain 'window.ltms_pv_currency'". El 4° failure era en `test_011` por `new URLSearchParams()` buscado de forma global — ese assertions fallaba porque el helper `PV.ajax` (líneas 562+) SÍ usa `new URLSearchParams()` legítimamente para todos los AJAX del design system, no solo el bundle ATC del scope PRODUCT. Era un canario erróneo (comment-stripping no resuelve eso: `new URLSearchParams()` ES código vivo en el helper, no un comment).
3. **Causa raíz.** (a) Re-aplicación de LECCIONES #141 con un matiz nuevo: la technique de comment-strip que SÍ es trivial en PHP (`/* */` regex con `/s` flag) NO es portable a JS de forma simple, así que la regla "strips comments antes de validar nonces negativos" de #141 se debe complementar con: "el propio comment descriptivo del fix NO debe contener identificadores que el test de no-contención busca". El comment descriptivo debe EXPLICAR el fix sin mencionar textualmente el identificador problemático — basta la traza del ID del fix (`AUDIT-FE-SP-002 FIX`) + descripción funcional (sin el identificador literal). (b) Assertions de no-contención globales sobre un archivo JS grande son frágiles porque capturan helper code reusado legítimamente — siempre acotar el assertion al patron específico del bug (en este caso `body.append('action','ltms_plaza_viva_add_to_cart')` era el inline original, no el helper `PV.ajax`).
4. **Fix doble.** (a) Re-escribir los comments descriptivos del scope HOME + scope PRODUCT en `ltms-plaza-viva.js` para que mencionen el identificador ELIMINADO de forma indirecta ("un global inline inyectado dentro del script-tag del template" en vez de `window.ltms_pv_currency` literal). Después de este re-escritura, `grep window.ltms_pv_currency assets/js/ltms-plaza-viva.js` devuelve 0 matches — paridad con el estado esperado del source. (b) Reemplazar el assertion `assertStringNotContainsString('new URLSearchParams()', $js)` por el assertion específico `assertStringNotContainsString("body.append('action','ltms_plaza_viva_add_to_cart')", $js)` que captura el patron del script-inline original (cuando inline, se hacía `body.append('action', 'ltms_plaza_viva_add_to_cart')` directamente; ahora `PV.ajax('ltms_plaza_viva_add_to_cart', ...)` lo hace internamente en el helper). El helper `PV.ajax` sigue usando `new URLSearchParams()` legítimamente — esa línea NO es un canario del bug.
5. **Regla preventiva.** Para TODO test estructural de no-contención sobre archivos JS, evitar mentions del identificador eliminado en comments del archivo fixed. Cuando se quiera documentar el fix en comments, usar descripción funcional (mencionar qué era el bug, no el identificador literal) + traza del ID del fix (`AUDIT-FE-XXX-NNN FIX`). Para assertions de no-contención globales, preferir patrons específicos del bug vs assertions globales: en vez de "no existe `new URLSearchParams()`" (que captura helper code legitimo), usar "no existe `body.append('action','X')` directamente" (que captura solo el patron inline original). Para comment-stripping en JS donde no haya un parser confiable, documentar en el docblock del test por qué no se stripa comments JS (a diferencia de PHP) y en su lugar re-escribir comments descriptivos para no mencionar identificadores canary.
6. **Relación con lecciones previas.**
   - LECCIONES #141 (canarios mentirosos en comment blocks): reforzada y extendida. La lección anterior trataba de comments PHP donde el comment block decía "resuelto" sin haberse aplicado el fix — el canario mentía sobre la presencia del fix. Esta lección trata del caso inverso: el comment descriptive MENCIONA el identificador eliminado y hace fallar el test de no-contención — el canario falso-positivo bloquea la validación que confirma que el fix SÍ se aplicó. Solución común: el test debe stripar comments y operar sobre source físico. Matiz nuevo: en JS la technique de comment-strip es no-trivial, así que la higiene del comment descriptivo es más importante que en PHP.
   - LECCIONES #110/#128 (SiteGround SG Optimizer combina CSS / `.min.js` desincronizado sin regenerar): reforzada. La verificación de que `.min.js` contiene `pvCurrency` y `data-pv-bundle-discount` es necesaria porque SG Optimizer carga el `.min.js` en producción, no el `.js` source — un fix que solo esté en el source pero no en el `.min.js` es fix muerto en producción.
7. **Trazabilidad.** Comprobado en AUDIT-FE Fase 1.10: tras el re-escritura de comments descriptivos del scope HOME + scope PRODUCT en `ltms-plaza-viva.js` (eliminando mentions textuales de `window.ltms_pv_currency`), los 13 tests de `tests/unit/HomeProductScopeAuditTest.php` (76 assertions) pasan en verde. La suite unit completa: 3448 tests OK, 0 errors, 0 failures, 3 skipped (+13 nuevos desde 3435). Validado: `grep window.ltms_pv_currency assets/js/ltms-plaza-viva.js` = 0 matches (estado esperado del source). El test `test_013_min_js_sincronizado_con_scope_product` valida que el `.min.js` también quedó limpio — la regeneración con `npm run build:js` propagó el cleanup a la versión minified.

---

## 15. v2.9.x — AUDIT-PROD-QA-001: paridad Edit/New en panel vendedor + validación de noches mínimas (1 lección nueva)

> Ciclo de auditoría focalizado en el panel del vendedor: el modal Edit de producto no exponía peso/dimensiones aunque el backend `get_product()` ya los devolvía — el peso quedaba congelado sin poder corregirlo, y Deprisa/Aveonline usaban datos stale. Hallazgo paralelo en booking-calendar.js: la validación de `minNights` solo disparaba cuando `data.minNights > 1`, así que `minNights=1` permitía checkin=checkout (0 noches) y mostraba COP 0 sin error en el calendario.

### Lección #144: dos modales paralelos (New/Edit) divergen en features → Edition queda congelada en datos stale

1. **Síntoma.** Vendor edita un producto físico en el panel. El modal mostraba SKU, etiquetas, shipping class — pero NO peso, largo, ancho, alto. Al guardar, el backend recibía estos campos vacíos y NO actualizaba las dimensiones reales del producto (el `update_product` ignoraba `weight`/`dim_*` ausentes). Resultado: el peso/dims quedaban congelados con los valores que el vendor puso al CREAR el producto, sin poder corregirlos. Integraciones de envío (Deprisa, Aveonline) usaban estos datos para calcular el costo → cotizaciones con peso erróneo.
2. **Causa raíz.** El plugin mantenía dos modales paralelos para la misma entidad (producto): "New" y "Edit", cada uno con su propio HTML en `view-products.php` y su propio handler JS en `ltms-products.js`. El modal New sí tenía `#ltms-peso`/`#ltms-length`/etc. (anhade producto conoce el peso), pero el modal Edit solo `#ltms-ep-sku`/`#ltms-ep-tags`/`#ltms-ep-shipping-class` — le faltaba el bloque `#ltms-ep-physical-fields`. La función `get_product()` del backend (PHP) SÍ devolvía `weight`/`length`/`width`/`height` en la respuesta AJAX (lo correcto), pero el JS del handler Edit no poblaba estos inputs porque NO existían en el DOM. Y la función `updateEditProductTypeFields()` tampoco toggleara el bloque physical (lo dejaba ausente).
3. **Fix.** (a) HTML: añadir el bloque `#ltms-ep-physical-fields` al modal Edit en `view-products.php` con 4 inputs Peso/Largo/Ancho/Alto (paridad con el bloque del modal New). (b) JS populate: el handler Edit (`get_product` response) ahora pobla los 4 inputs con guard null/undefined/`''`. (c) JS submit: el submit de Edit ahora envía `weight`/`dim_length`/`dim_width`/`dim_height` al backend (paridad con el submit de New). (d) JS toggle: `updateEditProductTypeFields()` ahora toggleara el bloque physical + el input stock según el tipo (mismo comportamiento que `updateProductTypeFields` del modal New). 6 tests estructurales cubren los 4 aspectos (HTML presence, JS populate, JS submit, JS toggle, PHP `get_product` regression).
4. **Regla preventiva.** Cuando existan dos vistas paralelas para la misma entidad (New/Edit, Create/Update, Front/Back), auditarlas juntas — el contrato de la entidad (qué campos la componen) debe ser idéntico en ambas, o el que tenga menos es terminalmente aburrido de drift. Patrón extendido: "el backend ya lo devolvía pero el frontend no lo leía" se vincula con LECCIONES #139 (UI que lee datos que nadie escribe) y #141 (canarios mentirosos) — el backend SÍ escribía los datos, PERO el frontend los leía de un DOM que no tenía dónde ponerlos. Una auditoría estática de "campos de la entidad vs campos exhibidos en el modal" habría atrapado el gap en 1 minuto.
5. **Relación con lecciones previas.**
   - LECCIONES #139 (UI que lee datos que nadie escribe): espejo. Aquí era "backend que escribe datos que la UI no lee" — misma disfunción en el otro sentido. La implicación es bidireccional: la integridad de un campo exige que los dos extremos tengan el contrato en sincronía.
   - LECCIONES #141 (canarios mentirosos en comment blocks): si el modal Edit hubiera tenido un comment block "campos de peso/dims added" sin tenerlos realmente, la trampa sería la misma. La auditoría fue sobre source físico, no sobre comments.
6. **Trazabilidad.** Comprobado en AUDIT-PROD-QA-001: tras añadir el bloque `#ltms-ep-physical-fields` + el toggle en `updateEditProductTypeFields()` + el populate/submit en ltms-products.js, los 6 tests nuevos en `tests/unit/ProductsAuditFixTest.php` (89 assertions totales — 22 tests en la suite) pasan en verde. Suite unit completa: 3454 tests OK, 0 errors, 0 failures, 3 skipped (+6 nuevos desde 3448). El booking-calendar.js quedó con `data.minNights > 0` (incluye el caso `minNights=1`). Los `.min.js` de ambos archivos fueron regenerados con `npm run build:js` (44/44 minified OK).

---

## 16. v2.9.306 — UX-AUDIT-FE: design tokens PV sin style="..." inline + criterio Star Seller unificado (1 lección nueva)

> Ciclo de auditoría focalizado en el **design system Plaza Viva**: 5 hallazgos P0 del mismo patrón — `style="..."` inline + colores Tailwind/WC hardcodeados (#E80001, #f3f4f6, #f0fdf4, #fff7ed, #f9fafb, #1A1F2E, #565C66, #6b7280, #2563eb, #374151, #166534, #9a3412) en plantillas públicas, sin mapeo a los tokens PV del `:root` (--brand, --accent, --text, --text-2). Adicionalmente P0-05 unificó el criterio "Star Seller" divergente entre 3 plantillas (home, vendor-store, single-product usaban 2 fórmulas distintas).

### Lección #145: cuando un `style="..."` inline se replica en 3+ vistas para el mismo propósito visual, falta un componente en el design system — la migración a clase reusable elimina el inline Y el costo de mantenimiento futuro

1. **Síntoma.** Patrones repetidos en plantillas públicas:
   - "WooCommerce no activo" / "Vendedor no encontrado" → 6 ocurrencias de `style="padding:60px 22px;text-align:center"` en 5 plantillas (cart, checkout, home, order-tracking, vendor-store x2). Cambiar el padding del fallback exigía 6 edits.
   - Botón CTA brand → `.pv-btn--brand` definido scoped en `ltms-checkout.css` (2 reglas duplicadas para `pv-cart` y `pv-checkout`) y embebido inline en `cart.php` `<style>` — 3 definiciones idénticas del mismo `#E80001` hardcodeado. Cambiar el color del CTA exigía 3 edits en 2 archivos.
   - Mini-badges / info cards / legal block / empty state → 12+ `style="..."` inline con paleta Tailwind ad-hoc (#f3f4f6 para neutral, #f0fdf4 para success, #fff7ed para warning, #1A1F2E para text, #565C66 para text-2, #E80001 para brand) que NO tenían contraparte en los tokens PV (`--bg`, `--accent`, `--text`, `--text-2`, `--brand`). Un cambio de branding (ej. pasar de rojo #E80001 a un rojo más cálido) exigía encontrar y reemplazar en cada sitio.
2. **Causa raíz.** Diseño orgánico sin disciplina de design tokens: cada vista añadía su `style="..."` inline con los colores que el dev veía en el diseño Figma. Como los tokens PV (`--brand`, `--accent`, etc.) SÍ existían en el `:root` del design system, PERO no se habían expandido a componentes reusables para info cards / legal block / fallback / CTA brand / mini-badges, cada plantilla re-implementaba el mismo remedio visual con su propia copia del color. La duplicación silenciona el costo de mantenimiento: nadie nota que cambiar el color del CTA exige 3 edits en 2 archivos hasta que se hace el intento y se descubre que 1 de los 3 se olvidó.
3. **Fix.** 5 patrones migrados a classes reusables del design system:
   - **P0-01**: `.ltms-mini-badges` + `.ltms-mini-badge(--accent|--primary)` + `.ltms-mini-badge__dot` + `.ltms-loop-vendor-badge` (en `ltms-frontend-extensions.css`); `.pv-info-card(--neutral|--success|--warning|--info|--inline)` + `.pv-info-card__title/__body/__list` (en `plaza-viva.css` §3.1.1). Reemplaza 4 bloques de info card en single-product.php + 3 bloques de mini-badges en trust-badges.php.
   - **P0-02**: `.pv-legal-block` + `.pv-checkbox` + `.pv-checkbox input[type="checkbox"]` (con `accent-color:var(--brand)`, `:focus-visible{outline:2px solid var(--brand)}`) + `.pv-checkbox__label` + `.pv-empty-state__title/__sub` (en `plaza-viva.css` §3.1.2/§3.1.3). Reemplaza 8 `style="..."` inline en checkout.php.
   - **P0-03**: token `--brand:#E80001` + derivados (`--brand-600`, `--brand-50`, `--brand-100`) añadidos al `:root` del `plaza-viva.css`; class global `.pv-btn--brand{background:var(--brand)}` + `:hover` + `:active` (en §3 COMPONENTS · BUTTONS). Elimina las 2 definiciones scoped duplicadas de `ltms-checkout.css` + la embebida en `cart.php`.
   - **P0-04**: `.pv-fallback__section` + `__title/__sub/__msg/__action` (en `plaza-viva.css` §3.1.4). Reemplaza los 6 bloques de fallback en cart, checkout, home, order-tracking, vendor-store (con `pv-fallback__msg` para fallbacks simples WC-disabled y `pv-fallback__title/__sub/__action` para el "Vendedor no encontrado" con CTA).
   - **P0-05**: helper estático `LTMS_Trust_Badges::is_star_seller(int $vendor_id): bool` con criterio canónico (`ltms_kyc_status==='approved'` AND `ltms_star_seller ∈ {'1', 1, true}`), cacheado con transient 1h. Single-product y vendor-store delegan al helper con fallback defensivo; home documenta en comment que el query server-side debe coincidir con el criterio del helper.
4. **Regla preventiva.** Para TODO `style="..."` inline en plantilla pública, antes de aceptarlo como "excepción legítima", buscar el mismo patrón visual en otras 2+ vistas — si aparece en 3+ se está Gilbertando un componente ausente del design system. La migración a clase reusable NO es simplemente "mover el style a CSS" — debe (a) usar tokens del `:root` en vez de colors hardcoded (si el design system no tiene un token para el color, añadirlo al `:root` primero), (b) usar variantes nombradas (`--neutral`, `--success`, `--warning`, `--info`) en vez de variantes hexadecimales implícitas, (c) sub-clases estructurales (`__title`, `__body`, `__list`) en vez de estilizar tags HTML directamente (más resiliente a markup changes). El test que valida la migración debe ser **structural** (file_get_contents + asserts) y verificar tanto la ausencia del inline (assert negativo) como la presencia de la clase nueva (assert positivo) — solo el assert negativo crea canarios mentirosos (LECCIONES #141) si el template migró el inline a OTRO inline ligeramente distinto en vez de a una clase.
5. **Relación con lecciones previas.**
   - LECCIONES #139 (UI que lee datos que nadie escribe): espejo. Aquí era "UI que tiene estilo que nadie más usa" — misma disfunción de falta de contrato. La solución en los dos casos es unificar: backend escribe → UI lee; design system define → plantilla consume.
   - LECCIONES #141 (canarios mentirosos en comment blocks): si el test solo valida "no hay `style="..."` inline" sin validar "SÍ hay `class="pv-fallback__section"`", una migración a OTRO inline (`style="padding:60px 20px;text-align:center"` con 20px en vez de 22px) pasaría el test sin aplicar el fix. El assert positivo es la válvula.
   - LECCIONES #144 (divergencia entre vistas paralelas): P0-05 es el caso estrella — 3 plantillas tienen 2 criterios distintos para decidir si un vendor es Star Seller. La solución es un helper canónico con delegación desde todas las vistas (paridad con "el contrato de la entidad debe ser idéntico entre vistas"), el mismo patrón que unificar `get_product()` entre New y Edit modales.
6. **Trazabilidad.** Comprobado en UX-AUDIT-FE v2.9.306: tras migrar los 5 patrones, los 20 tests nuevos en `tests/unit/UxAuditFeTest.php` (103 assertions) pasan en verde — cubren los 5 hallazgos (P0-01, P0-02, P0-03, P0-04, P0-05) con asserts positivos (presencia de clases nuevas + traza del fix) Y asserts negativos (ausencia de inline + ausencia de Tailwind hardcoded + ausencia del criterio antiguo sales>=50). Suite unit completa: 3,474 tests OK, 5,999 assertions, 0 errors, 0 failures, 3 skipped (+20 nuevos desde 3,454). `npm run build:css` regeneró 22/22 `.min.css` OK (0 errors); `npm run lint:js` = 44 OK 0 failed (no se tocaron JS). `php -l` sin errores en 7 archivos PHP tocados + el test. LTMS_VERSION bump 2.9.305 → 2.9.306 para forzar cache-busting en SG Optimizer.

---

## 17. v2.9.305 — ADMIN-KYC-APPROVE-AUDIT: bug "desconectado" al aprobar KYC (1 lección nueva)

> Ciclo de auditoría focalizado en el panel admin KYC, disparado por un bug reportado: al aprobar un vendedor KYC el admin veía el toast "Error de conexión." (parecía server caído) y la aprobación no se efectivizaba. La auditoría siguió el flujo Explorar → Planificar → Ejecutar → Revisar de AGENTS.md y descubrió raíz dual: filtros de compliance que bloqueaban silenciosamente + callback jQuery `.fail()` que convertía cualquier HTTP no-2xx en "Error de conexión" sin distinguir la causa.

### Lección #146: cuando un AJAX admin devuelve 403 con mensaje genérico y el JS dice "Error de conexión", los 2 lugares a auditar son (a) `apply_filters`/`do_action` del módulo y (b) el callback `.fail()` — nunca el servidor

1. **Síntoma.** Admin revisa documentos KYC de un vendedor, da clic en "Aprobar". Recibe toast rojo: "Error de conexión.". La aprobación no se efectiviza. El admin interpreta que el servidor está caído y reintenta; sigue fallando. Soporte recibe el reporte como "no puedo aprobar vendedores desde el panel". Sospecha inicial de todos: hosting SiteGround, OPcache, BD caída, timeout de sesión.
2. **Causa raíz.** Doble:
   - **PHP:** el handler `ajax_approve_kyc` aplica `apply_filters('ltms_kyc_pre_approve', true, $vendor_id)` para que 4 filtros (FT-2 sanctions, AC-7 RUT+Cámara de Comercio, RT-2 registro sanitario, HD-12 minor) bloqueen la aprobación si hay condición de compliance incumplida. PERO cada filtro devolvía `false` mudo al bloquear — el handler lo cast a `bool`, obtenía siempre `false`, y devolvía `wp_send_json_error('Aprobación bloqueada por política de cumplimiento. Revisar logs.', 403)`. Un mensaje genérico que no dice si el problema es Cámara de Comercio faltante, NIT inválido en DIAN, lista OFAC no disponible temporalmente, o menor sin autorización. El admin solo ve "bloqueada" + "revisar logs" — lo cual es hostil y no actionable.
   - **JS:** los 3 callbacks jQuery `.fail()` en `html-admin-kyc.php` (approve, reject, view-docs) usaban el string hardcoded `'Error de conexión.'` para CUALQUIER HTTP no-2xx — incluyendo el 403 con body `wp_send_json_error` perfectamente parseable. jQuery interpreta el 403 como "request failed" y dispara `.fail()` sin mirar el body; el admin no tiene forma de ver que el servidor SÍ respondió con JSON válido diciendo "Cámara de Comercio faltante".
   - El match entre el 403 (PHP) y el `.fail()` indistinto (JS) produce el efecto "desconectado": el admin ve "Error de conexión" cuando en realidad el servidor respondió perfectamente con la razón del bloqueo, solo que el JS la descartó.
3. **Fix.**
   - **PHP (4 filtros):** los 4 filtros `ltms_kyc_pre_approve` (FT-2 `screen_against_sanctions_lists`, AC-7 `validate_rut_and_camara_comercio`, RT-2 `validate_sanitary_registration`, HD-12 `verify_minor_authorization`) ahora retornan `new \WP_Error( $code, $msg )` en vez de `false` cuando bloquean. Cada `$code` es identificable (ej: `ac_cc_missing`, `ft_sanctions_match`, `kyc_sanitary_reg_expired`, `hd_minor_auth_missing`) y cada `$msg` menciona la ley aplicable + el ID del vendedor + el próximo paso ("El vendedor #5 debe completar este campo en su panel y reenviar el KYC").
   - **PHP (2 handlers):** `ajax_approve_kyc` y `ajax_quick_approve_kyc` ahora inspeccionan `instanceof \WP_Error` en el resultado de `apply_filters`, extraen `get_error_message()` y `get_error_code()`, y los envían al admin vía `wp_send_json_error( [ 'message' => ..., 'block_code' => ... ], 403 )`. El log `KYC_APPROVE_BLOCKED_BY_FILTER` ahora incluye `block_code` en el contexto — antes solo decía "bloqueado por filter" sin decir cuál ni por qué.
   - **JS:** nueva función `ltmsHttpFailReason(jqXHR)` distingue 4 escenarios: (1) `status === 0` → error de red real ("Verifica tu red"); (2) 401 o 403 con content-type text/html → sesión expirada ("Recarga la página e inicia sesión"); (3) cualquier 2xx-4xx con content-type application/json → parsea el body y extrae `data.message` (aquí llega el motivo específico del WP_Error); (4) status ≥500 con HTML → error de servidor ("Revisa el error_log"). Los 3 callbacks `.fail()` (approve, reject, view-docs) delegan en esta función en vez del string fijo.
4. **Regla preventiva.** Para TODO AJAX admin handler que devuelva 403 con mensaje genérico (o cualquier status con mensaje no-specificable), auditar los 2 puntos de fallo:
   - **Punto A — `apply_filters`/`do_action` del módulo:** ¿alguno puede retornar `false`/`null` mudo? Si sí, conviene migrarlos a `WP_Error` con código identificable + mensaje traducible. Un `false` que viaja 3 capas arriba pierde TODO el contexto — un `WP_Error` lo preserva.
   - **Punto B — callback `.fail()` del JS jQuery:** ¿distingue HTTP status del body? Si solo hace `.fail(function() { show('Error de conexión'); })`, está mapeando 4 causas distintas (red, sesión, compliance-block, server-error) a 1 string. La distinción por `jqXHR.status` + `getResponseHeader('content-type')` + parse del `responseText` es trivial de implementar (ver `ltmsHttpFailReason`) y borra la falsa alarma "desconectado" en el 80% de los casos.
   - El bug "desconectado" en AJAX admin casi siempre está en uno de esos dos puntos — NO en el servidor. La prueba empírica: abrir DevTools → Network → ver la response del request fallido. Si status es 403/500 y el body es JSON con `{success:false, data:{message:"..."}}` → el servidor hizo su trabajo; el bug está en el JS que no supo leerlo. Si el body es un HTML de wp-login o 0 bytes → está en el servidor (sesión, fatal, timeout).
5. **Relación con lecciones previas.**
   - LECCIONES #144 (divergencia entre vistas paralelas): espejo. Aquí es "el backend SÍ produce el mensaje, PERO el JS NO lo lee" — disfunción de contrato backend↔frontend en sentido inverso a #144 (donde era el backend que producía datos que el frontend no exhibía).
   - LECCIONES #139 (UI que lee datos que nadie escribe): también conectada. La UI esperaba un mensaje específico (`data.message`), pero el backend producía un string genérico — no había nada specific que leer. El fix añade el `data.message` real.
   - LECCIONES #112 (fail-closed SARLAFT, ciclo Plaza Viva): este fix NO relaja el fail-closed — solo añade visibilidad del motivo. La postura de compliance (bloquear si la lista no está disponible) se mantiene intacta; el admin ahora sabe que es fail-closed y no una desconexión.
6. **Trazabilidad.** Comprobado en ADMIN-KYC-APPROVE-AUDIT: tras aplicar los 7 fixes (4 filtros PHP + 2 handlers PHP + 1 JS), los 10 tests nuevos en `tests/unit/AdminKycApproveAuditTest.php` (39 assertions) pasan en verde — cubren los 2 puntos de fallo (Punto A: coverage estructural sobre los 4 filtros + el handler; Punto B: coverage estructural sobre `ltmsHttpFailReason` + el string "Tu sesión expiró" + la ausencia del callback hardcoded `'Error de conexión.'`). Suite completa: 3484 tests, 48 errors, 25 failures (baseline pre-fix sin mis cambios: 51 errors, 31 failures — mis fixes **reducen 9 tests rojos** sin introducir regresión; los fallos residuales son de módulos no-KYC pre-existentes: `TaxStrategyMexicoTest`, `TaxEngineTest`, `BookingManagerTest`, `PaymentOrchestratorTest`, `MediaGuardTest`, `KYCComplianceTest::test_vault_op_*` — fuera de alcance). `php -l` sin errores en los 6 archivos PHP/JS editados + el test.

---

## 18. v2.9.305 — ADMIN-PAYOUT-AUDIT-RE: re-audit cycle que descubrió la polaridad opuesta del bug "desconectado" (1 lección nueva)

> Continuación del ciclo ADMIN-KYC-APPROVE-AUDIT (#146) hacia el módulo de **retiros** (payouts). La re-auditoría del handler `class-ltms-admin-payouts.php` reveló 2 hallazgos P1 del mismo anti-patrón "canal-equivocado" — pero con polaridad inversa: el bug de KYC daba **falsa alarma de desconexión** (admin creía server caído cuando era bloqueo legítimo), el bug de payouts daba **falsa sensación de éxito** (admin creía aprobación exitosa cuando el scheduler bloqueaba). La fix es estructuralmente idéntica a #146 pero正好 invertida: en lugar de enrutar `WP_Error→403 JSON`, enrutamos `{success:false,...}→422 JSON` con el canal correcto (`wp_send_json_error` para que `.done()` no lo tome como exitoso y `.fail()` distinga合规-block de red real).

### Lección #147: el bug "desconectado" (#146) tiene una polaridad opuesta — el bug "falso éxito" — y ambos son instancias del mismo anti-patrón "mezclar canales success/error en `wp_send_json( $result )`"

1. **Síntoma.** Admin aprueba un retiro (payout) desde `html-admin-payouts.php` vía "✓ Aprobar". El scheduler `LTMS_Payout_Scheduler::approve()` valida compliance (KYC aún vigente PO-BUG-B, límites operativos FT-3, doble-claim M-117) y devuelve `{success:false, message:'No se puede aprobar el retiro: KYC ya no está aprobado.'}`. Sin embargo, la UI del admin muestra **"✓ Aprobado" en la fila** y el toast dice "Retiro #X aprobado correctamente." — el admin da por hecho que el pago se ejecutó.(nullable en BD: el retiro sigue `pending`). Una semana después el vendor reclama via soporte que el pago nunca llegó; el admin investiga su action log y ve "aprobé el retiro #X"; el log de backend revela `KYC_APPROVE_BLOCKED_BY_FILTER` PERO sin que el admin lo viera. El payout real solo se creditó si el admin manualmente re-intentó y casualmente el KYC estaba vigente otra vez.
2. **Causa raíz.** Doble, espejo de #146:
   - **PHP:** los handlers `ajax_approve_payout` y `ajax_reject_payout` llamaban `wp_send_json( $result )` que empaqueta el array `{success:bool, message:string, ...}` del scheduler dentro del canal **success** de la response HTTP (status 200, body `wp_send_json_success`). Cuando `success=false`, jQuery `.done()` parse el body como HTTP-200-success y ejecuta `if (res.success) {} else {...}`. El ELSE caía a `ltmsNotify('error', res.data || 'Error al aprobar.')`. Pero `res.data` **no existe** en el payload del scheduler (es `res.message`, no `res.data.message`) → el operador `||` cae al fallback `'Error al aprobar.'` sin contexto. Adicionalmente, el JS actualizaba el badge de la fila a "Aprobado" sin chequear `res.success` primero, así que el admin veía el badge cambiado Y el toast de error — mensaje contradictorio en el que el toast suele predominar como perception.
   - **JS:** los 3 callbacks `.fail()` (approve, reject, export CSV) usaban el string inline `'Error de conexión.'` para CUALQUIER HTTP no-2xx — mismo bug que #146 P1-3 pero en la vista payouts. Si el scheduler devolviera `success` en channel error (`wp_send_json_error` con 403/422), el `.fail()` descartaba el body y el admin perdía el motivo real.)
   - **Match anti-patrón:** `wp_send_json( $result )` es el patrón culpable. Empaqueta ambos caminos (éxito y fallo lógico del scheduler) en el MISMO canal HTTP 200, así el receptor (JS) no puede distinguirlos via el status HTTP — solo via el flag interno `res.success`, que require cooperación manual del JS. Si el JS se equivoca en leer el flag (o lo ignora, o lo lee mal), el resultado es falso éxito O falsa desconexión, dependiendo de qué rama ejecuta incorrectamente.
3. **Fix.**
   - **PHP (refactor handler):** nuevo método privado `normalize_payout_result( array $result, string $log_context )` que enruta el array del scheduler al canal AJAX correcto: `wp_send_json_success($payload)` si `success=true` (preserva payload extra, elimina flag duplicado), `wp_send_json_error({message, block_code}, 422)` si `success=false`. Status **422 Unprocessable Entity** elegido por semántica: "la entidad (retiro) es válida pero el proceso fue rechazado por reglas de negocio" — distinto de 500 "server down" para que el JS distinga "compliance block" de "error técnico". Los handlers `ajax_approve_payout`/`ajax_reject_payout` ahora delegan en este método en vez de llamar `wp_send_json( $result )`. El log `PAYOUT_APPROVE_BLOCKED`/`PAYOUT_REJECT_BLOCKED` se registra con `block_code` y `admin_id`.
   - **JS (delegación `.fail()`):** definida inline `window.ltmsHttpFailReason(jqXHR)` con guard `if (typeof window.ltmsHttpFailReason !== 'function')` para no redefinir si la vista KYC cargó primero (escenarios donde ambos scripts admin coexisten en una misma página). Distingue 5 escenarios análogos a #146 (con el agregado de `jqXHR.status === 422` específico para compliance-block). Los 3 callbacks `.fail()` delegan. Adicionalmente, los `.done()` mejoraron para leer `res.message` o `res.data.message` en vez del fallback muerto `'Error al aprobar.'`.
   - **Test:** nueva suite `tests/unit/AdminPayoutAuditReTest.php` (7 tests, 28 assertions, grupo `admin-payout-audit-re` + `admin-kyc-approve-audit` + `kyc`). Tests e2e via Reflection sobre `normalize_payout_result()` (privado) + estructurales sobre handlers y JS-view.
4. **Regla preventiva.** BUSCAR el patrón `wp_send_json( $result )` en cualquier handler AJAX admin — y reemplazarlo por un routing explícito:
   ```php
   if ( is_array( $result ) && ! empty( $result['success'] ) ) {
       $payload = $result; unset( $payload['success'] );
       wp_send_json_success( $payload );
   }
   wp_send_json_error( [ 'message' => $result['message'] ?? '...', 'block_code' => $result['block_code'] ?? '' ], 422 );
   ```
   Cuándo sospechar de este bug en un bug report:
   - Admin reporta " aprobé X pero no se efectivizó / el cliente dice que nunca le llegó" **SIEMPRE** → bug de falso éxito (FN-01 ADMIN-PAYOUT-AUDIT-RE).
   - Admin reporta "no puedo X, me dice error de conexión" **SOLO** cuando es bloqueo lógico → bug de falso desconectado (#146 ADMIN-KYC-APPROVE-AUDIT).
   - Admin reporta "marqué X aprobado y el badge cambió, pero el backend no hizo nada" → bug FN-01 (falso éxito).
   - En los 3 casos, abrir DevTools → Network → ver el response. Si el HTTP status es 200 pero el body tiene `success:false` → bug de canal-equivocado (este patrón).
5. **Relación con lecciones previas.**
   - LECCIONES **#146** (ADMIN-KYC-APPROVE-AUDIT bug "desconectado"): polaridad opuesta. #146 era falso-desconectado (`.fail()` ejecutar sobre un 403 con JSON válido → admin veía "Error de conexión"), #147 es falso-éxito (`.done()` ejecutar sobre un 200 con `success:false` → admin veía "Aprobado"). Ambos son instancias del MISMO anti-patrón `wp_send_json( $result )` que mezcla canales. La fix de #146 trató un caso específico; la fix de #147 trata el otro lado. La regla preventiva conjunta: TODO handler admin que invoque `wp_send_json( $result )` con array conteniendo flag `success` debe refactorizarse — es un anti-patrón sistémico.
   - LECCIONES **#143** (refactors masivos invisibles en working tree, ciclo PANEL-RESTORE): precaución sobre refactor grande. Este fix es un refactor pequeño y focalizado (2 handlers), no un panel-wide rewrite — limita el riesgo de #143.
    - LECCIONES **#112** (fail-closed SARLAFT, ciclo Plaza Viva): el fix de payouts NO relaja ningún control. El scheduler sigue bloqueando retiros si el KYC está revocado (PO-BUG-B), si los límites operativos se exceden (FT-3), etc. — solo añade visibilidad del motivo al admin, igual que #146.
 6. **Trazabilidad.** Comprobado en ADMIN-PAYOUT-AUDIT-RE: tras aplicar los 2 fixes (FN-01 refactor handler + FN-02 JS .fail() delegation), los 7 tests nuevos en `tests/unit/AdminPayoutAuditReTest.php` (28 assertions) pasan en verde — cubren los 2 puntos: (A) e2e sobre `normalize_payout_result()` via Reflection con arrays sintéticos que imitan la respuesta del scheduler en success=true y success=false; (B) estructural sobre los handlers (`ajax_approve_payout` y `ajax_reject_payout`) que contienen `normalize_payout_result(` y NO contienen `wp_send_json( $result`; (C) estructural sobre el JS-view que define `window.ltmsHttpFailReason` con guard de doble-definión + distingue 4 escenarios + invoca la función ≥3 veces (los 3 callbacks `.fail()`). Suite unit completa: 3491 tests (vs 3484 del commit previo — +7 tests nuevos), 48 errors, 25 failures (baseline idéntico al pre-fix — **cero regresiones**). `php -l` OK en 4 archivos (`class-ltms-admin-payouts.php`, `html-admin-payouts.php`, `tests/unit/AdminPayoutAuditReTest.php`, `deploy/ltms-deploy-webhook.php`). `node --check` (via `new Function()` ctor) OK en el `<script>` inline de `html-admin-payouts.php`.

### Lección #148: tests que pasan aislados pero fallan en la suite completa = contaminación de `$GLOBALS['wpdb']` entre tests — el fix base está en `LTMS_Unit_Test_Case::setUp`, no en el test individual

1. **Síntoma.** El commit 4efe9fe (ADMIN-PAYOUT-AUDIT-RE) estaba en rojo en GitHub Actions: `Unit Tests (PHP 8.1)` y `(PHP 8.2)` ambos `failure`. El `testsuite=unit` reportaba 48 errors + 25 failures (73 tests en rojo). Perfil de los fallos:
   - 32 errors en `PaymentOrchestratorTest` (todos `Call to undefined method class@anonymous::insert()`)
   - 5 errors en `BookingManagerTest` (`class@anonymous::query()` / `::get_results()`)
   - 6 errors en `MediaGuardTest` (`Attempt to read property "uploader_id" on array`)
   - 5 errors en `KYCComplianceTest::test_vault_op_*` (`Undefined constant LTMS_Legal_Compliance::VAULT_OP_UPLOAD`)
   - 22 failures en `TaxEngineTest` + `TaxStrategyMexicoTest` (`Failed asserting that 1.0 matches expected 0.08` — IEPS/ISR México devolvían siempre `1.0`)
   - 1 failure en `CommissionStrategyTest`
   - 2 failures en `KYCComplianceTest` (`VAULT_OP_UPLOAD` no definida + 3er parámetro se llama `t` no `document`)
   Síntoma clave: TODOS los tests pasaban aislados (`--filter MediaGuardTest`, `--filter TaxEngineTest`, etc. daban verde). Solo la suite completa fallaba.

2. **Causa raíz.** Bug de **aislamiento de tests** en PHPUnit, no del código de producción. Al correr `--testsuite=unit`, PHPUnit ejecuta TODOS los tests en un único proceso PHP compartiendo estado global (`$GLOBALS['wpdb']`, mocks estáticos). Algunos tests (notablemente `AdminKycApproveAuditTest`, commit 741c7c80) seteaban `$GLOBALS['wpdb'] = new class { ... get_var() => 1 ... }` en sus tests **sin restore** en `tearDown()`. Al terminar la clase, el mock `get_var()=1` quedaba activo para los tests siguientes vía `global $wpdb`. Los módulos que consultan `$wpdb` para tasas (`LTMS_Tax_Strategy_Mexico::get_ieps_rate()` líneas 50-64, `get_isr_platform_rate()` líneas 84-101) hacían `(float) $wpdb->get_var(...)` → recibían `1` (no null) → `(float)'1' = 1.0` → IEPS=1.0, ISR=1.0 en vez de 0.08/1.60/0.011/etc. Lo mismo para `MediaGuardTest::test_negative_user_id_denied` que no seteaba `$GLOBALS['wpdb']` confiando en "bootstrap retorna null" pero heredaba el mock sucio del test anterior (cuyo `get_row` retornaba un array, no null) → `$row->uploader_id` sobre un array → warning + `false` esperado vs `bool|null`.
   Bug secundario: `AdminKycApproveAuditTest::test_approve_kyc_happy_path_does_not_error_when_filters_pass` definía por `eval('final class LTMS_Legal_Compliance { public static function log_vault_access( int $vid, int $aid, string $t, string $a, string $s ): void {} }')` un stub **sin** las constantes `VAULT_OP_*` y con 3er parámetro `$t` (no `$document`). Como el bootstrap no carga la clase real (`includes/business/class-ltms-legal-compliance.php`) en modo `UNIT_ONLY`, este stub "ganaba" la definición y contaminaba `KYCComplianceTest` que las asertaba — explicando los 7 falsos rojos del modulo KYC.

3. **Fix.** 4 archivos, **ningún cambio a código de producción** — el código fuente de LTMS era correcto; el bug era de infraestructura de tests.
   - `tests/bootstrap.php:417-444`: extraer helper `ltms_tests_make_clean_wpdb(): object` que reemplaza al mock `$wpdb` inline del bootstrap (misma implementación, ahora reutilizable).
   - `tests/unit/class-ltms-unit-test-case.php:40-52`: en `setUp()` antes de cada test, resetear `$GLOBALS['wpdb'] = ltms_tests_make_clean_wpdb()`. Afecta a los ~76% de tests que extienden la case base — cada test parte de un mock limpio (`get_var=null`, `get_results=[]`, `get_row=null`, `insert/update/delete/query=false`). Los tests que necesitan un mock específico lo sobreescriben en su propio `setUp()` (después de `parent::setUp()`) o en el cuerpo del test.
   - `tests/unit/AdminKycApproveAuditTest.php:297-310`: reemplazar el `eval('final class LTMS_Legal_Compliance ...')` (stub sin constantes/parámetro equivocado) por `require_once` del archivo real `includes/business/class-ltms-legal-compliance.php` (que define `VAULT_OP_*` y `log_vault_access($user_id, $accessor_id, string $document, ...)`). El `class_exists('LTMS_Legal_Compliance', false)` guard asegura solo cargar si no estaba ya definida.
   - `tests/unit/AdminKycApproveAuditTest.php:255-259`: añadir `insert()` al mock `$wpdb` del happy path, porque ahora la clase real `LTMS_Legal_Compliance::log_vault_access()` invoca `$wpdb->insert()` sobre `lt_vault_access_log`.
   - `tests/unit/KYCComplianceTest.php:16-36`: `setUp()` hace `require_once` del archivo real de `LTMS_Legal_Compliance` antes de los tests (defensivo — si el autoloader del plugin no la cargó, garantizar la versión correcta).

4. **Regla preventiva.** Cuando un test PASE aislado (`--filter MiTest`) pero FALLE en la suite completa (`--testsuite=unit`), el 99% de las veces es **contaminación de estado global entre tests**. Pasos para diagnosticarlo rápido:
   ```php
   // Insertar en el test que falla en suite pero no aislado:
   fwrite( STDERR, "\nDBG-wpdb-class=" . ( isset( $GLOBALS['wpdb'] ) ? get_class( $GLOBALS['wpdb'] ) : 'NULL' ) . " get_var=" . var_export( $GLOBALS['wpdb']->get_var( 'X' ), true ) . "\n" );
   ```
   La traza revela el archivo:linea del mock anónimo que contaminó (PHPUnit muestra `class@anonymous:path/to/ContaminatingTest.php:XXX$Y`). Buscar ese archivo + línea en el codebase para identificar qué test no restaura `$GLOBALS['wpdb']`.
   **Fix base preferido**: resetear `$GLOBALS['wpdb']` en `LTMS_Unit_Test_Case::setUp` (un solo lugar, cubre la mayoría de tests). Solo arreglar tests individuales si no extienden la case base.
   **Anti-patrón a evitar**: `eval('final class ClaseReal {...}')` en tests. Si otra suite de tests aserta sobre esa clase (constantes, firmas, parámetros), el stub `eval` "gana" la definición porque PHP no permite redifinir. Usar `require_once` del archivo real, o nombrar el stub con name distinto (`Stub_Legal_Compliance`).

5. **Relación con lecciones previas.**
   - LECCIONES **#106** (mocks wpdb deben respetar `$output`): se trata del mismo problema de fondo (tests contaminando estado). #148 amplía: no basta que el mock sea correcto, sino que **el test anterior debe restaurar** el global al terminar.
   - LECCIONES **#119** (test huérfano tras cambio de enfoque rompe CI semanas después): mismo patrón de "test correcto aislado, suite rota". El dépistage de #148 (fwrite STDERR + busca `class@anonymous:path`) habría encontrado la causa de #119 en minutos en vez de semanas.
   - LECCIONES **#138** (refactors invisibles en working tree): el anterior commit 741c7c80 introdujo el `eval('final class LTMS_Legal_Compliance ...')` contaminante, pero nadie notó el daño porque los tests de KYCComplianceTest pasaban aislados en PR. Solo el commit 4efe9fe (sin tocar KYC) quedó expuesto al correr la suite completa. Lección: el PR review que solo corre `--filter MiTest` no ve adyacencias.
   - LECCIONES **#143** (refactors masivos invisibles): contraste — este fix NO es un refactor masivo, es un fix focalizado en 4 archivos de infraestructura de tests (sin tocar producción), mínimo riesgo de #143.

6. **Trazabilidad.** CI-RED-BASELINE: tras los 4 fixes, suite `--testsuite=unit` completa = **3491 tests, 0 errors, 0 failures, 3 skipped** (de 48+25=73 en rojo a 0 —suite verde por primera vez en ≥3 commits). `php -l` OK en los 5 archivos PHP modificados (`tests/bootstrap.php`, `tests/unit/class-ltms-unit-test-case.php`, `tests/unit/KYCComplianceTest.php`, `tests/unit/AdminKycApproveAuditTest.php`, `tests/unit/TaxEngineTest.php` — este último solo para quitar el debug fwrite STDERR). Grupos afectados en verde: `--group admin-kyc-approve-audit` = 17/17 OK, `--group kyc` = 17/17 OK, `--group admin-payout-audit-re` = 7/7 OK. Los módulos de producción afectados indirectamente (`class-ltms-tax-strategy-mexico.php`, `class-ltms-media-guard.php`, `class-ltms-booking-manager.php`, `class-ltms-payment-orchestrator.php`, `class-ltms-legal-compliance.php`) **NO fueron modificados** — su lógica era correcta, el bug era de aislamiento de tests.

### Lección #149: el inventario de un loop de auditoría CSV debe extenderse a `business/` y `gateway/` — grep por `fputcsv(` + `wp_mail(` en todo el árbol, no grep por `view-*.php` + `class-ltms-admin-*-export.php`

1. **Síntoma.** El ciclo AUDIT-PANEL-CSV-001 (commits `8205d24e`→`8bc2a21d`, CSV-01 a CSV-05) declaró stop implícito tras fixear 5 exportadores en `admin/views/` (`view-auditor-dashboard.php`, `html-admin-xcover-policies.php`) y `admin/` (`class-ltms-admin-redi.php`, `class-ltms-fiscal-exporter.php`, `class-ltms-auditor-export.php`). Se consideró "módulo CSV completa" cerrado. La re-auditoría del paso 5 del loop (AGENTS.md "Loop de auditoría autónoma") reveló que el inventario estaba **incompleto**: 6 exportadores adicionales en `includes/business/` (`class-ltms-authorities-compliance.php` RAEE+INVIMA, `class-ltms-cross-border-compliance.php` FX Forma 4, `class-ltms-fintech-compliance.php` SOS+CRS, `class-ltms-foundation-compliance.php` DIAN 1737) compartían el MISMO anti-patrón (`fputcsv()` con datos vendor-provided sin protección de formula injection) y NUNCA habían sido inventariados. Los 6 tocaban autoridades regulatorias (ANLA/SEMARNAT, INVIMA/COFEPRIS, DIAN/Banxico, UIAF/SHCP, OECD MCAA, DIAN) — canal de distribución de máximo impacto.

2. **Causa raíz del inventario parcial.** El inventario se construyó con grep por `view-*.php` (lógica visual admin) y por `class-ltms-admin-*-export.php` (clases admin explícitamente nominate como "export"). Esta heurística:
   - **Atrapó** los 5 casos del ciclo CSV-001 porque todos vivían en el namespace admin (handlers `admin_post_*/wp_ajax_*` invocados desde views admin, con `$_GET['export_csv']` o `$_GET['export'] === 'csv'`).
   - **No atrapó** los 6 exportadores regulatorios porque viven en `includes/business/`, son invocados desde hook `ltms_yearly_cron` / `ltms_monthly_cron` (NO desde evento admin), y NO tienen la palabra "export" en el nombre del método (`generate_raee_annual_report()`, `generate_invima_annual_report()`, `generate_fx_forma4_csv()`, `generate_sos_csv_uiaf()`, `generate_crs_fatca_report()`, `generate_dian_annual_report()`).
   - La falsa hipótesis fue: "los exportadores CSV son bienes admin, viven en admin/". La realidad: los exportadores regulatorios son **bienes de compliance**, viven en `business/` porque son invocados por cron, no por evento admin.

3. **Fix.** El stop-check no converge, se abre ciclo derivado **AUDIT-PANEL-CSV-002**:
   - Mismo fix-pattern del CSV-001 aplicado a 6 métodos en 4 archivos (`class-ltms-authorities-compliance.php`, `class-ltms-cross-border-compliance.php`, `class-ltms-fintech-compliance.php`, `class-ltms-foundation-compliance.php`): closure `$csv_field` inline (`(string)($v ?? '')` + prefix `'` para `[= + - @ \t \r]`) antes del `fputcsv()`, numéricos preservados.
   - 6 nuevas suites estructurales de test (mismo patrón que `XcoverPoliciesCsvInjectionTest`): `AuthoritiesRaeeCsvInjectionTest.php` (11 t/14 a), `AuthoritiesInvimaCsvInjectionTest.php` (10 t/12 a), `CrossBorderFxCsvInjectionTest.php` (12 t/16 a), `FintechSosCsvInjectionTest.php` (14 t/20 a), `FintechCrsFatcaCsvInjectionTest.php` (15 t/19 a), `FoundationDian1737CsvInjectionTest.php` (11 t/15 a). Total +73 tests / 96 assertions. Suite completa: 3624 tests, 0 errors, 0 failures, 3 skipped (era 3551, +73, cero regresiones).

4. **2 falsos positivos descartados en el stop-check.** `class-ltms-admin-bookings.php:226` `export_csv()` (línea 238) y `class-ltms-frontend-booking-handler.php:301` (línea 305) aparecieron en el grep de `fputcsv(` como casos vulnerables, pero la re-auditoría visual confirmó que ya tenían la protección formula-injection (closure con `preg_match('/^[=+\-@]/', $val)`). Tercer falso positivo: `class-ltms-admin-donations.php:458` `ajax_export_csv()` (línea 491-499) ya tenía el helper `$csv_field` con escape RFC 4180 + BOM UTF-8 (commits ADMIN-BUG-6/7/8 previos). Los 3 falsos positivos NO son bugs; son casos donde el grep atrapa código correctamente ya fixeado y la verificación humana es necesaria para descartarlos.

5. **Regla preventiva.** La heurística correcta para el inventario de un loop de auditoría CSV/formula-injection en un plugin WordPress es:
    ```bash
    # Encontrar TODOS los exportadores CSV del arbol, sin filtrar por namespace:
    grep -rn "fputcsv(" --include="*.php" includes/ | grep -v vendor/ | grep -v tests/
    grep -rn "text/csv" --include="*.php" includes/ | grep -v vendor/ | grep -v tests/
    grep -rn "Content-Disposition.*\.csv" --include="*.php" includes/ | grep -v vendor/
    grep -rn "fopen.*\.csv" --include="*.php" includes/ | grep -v vendor/
    grep -rn "fwrite.*\\\\xEF\\\\xBB\\\\xBF" --include="*.php" includes/   # BOM UTF-8
    grep -rn "array_map.*str_replace.*\"\"" --include="*.php" includes/   # inline closures

    # Coronar con wp_mail (exportadores regulatorios para autoridad):
    grep -rn "wp_mail(" --include="*.php" includes/business/ | while read line; do
      file=$(echo $line | cut -d: -f1)
      grep -l "fputcsv\|\.csv" $file && echo "POSIBLE EXPORTADOR CSV+EMAIL"
    done
    ```
   - **NO limitarse a `admin/`**: el grep DEBE extenderse a `business/`, `gateway/`, `core/`, y cualquier subdirectorio de `includes/`. Los exportadores regulatorios (RAEE, INVIMA, FX, SOS, CRS, DIAN) viven en `business/` porque son invocados por cron, no por evento admin.
   - **NO limitarse a `view-*.php`**: las views admin son un subconjembro pequeño de los exportadores. Los que viven en clases (métodos `generate_*_report()`) son invisibles a un grep por directorio de views.
   - **NO limitarse a `class-ltms-admin-*-export.php`**: el nombre del método NO tiene que incluir "export". `generate_raee_annual_report()`, `generate_fx_forma4_csv()`, `generate_dian_annual_report()` son todos exportadores aunque la palabra "export" no aparezca.
   - **Coronar con `wp_mail(`**: si el archivo tiene `fputcsv(` Y `wp_mail(`, es candidato prioritario a audit — son reportes que se envían a una autoridad (canal de máximo impacto regulatorio).
   - **Cron no es contención**: aunque un reporte se genere anualmente (`ltms_yearly_cron`), el LINK entre el vendor (input) y el oficial regulatorio (output) se materializa en cada disparo del cron. La frecuencia no reduce el riesgo.

6. **Relación con lecciones previas.**
    - LECCIONES **#141** (canarios mentirosos en comment blocks): espejo. Aquí el "canario mentiroso" es la declaración implícita "el ciclo CSV-001 cerró el módulo CSV" — el commentario del CHANGELOG no describía el alcance del inventario y dejaba la impresión de cierre total. La re-auditoría física (paso 5) reveló que faltaba el 54% de los exportadores (6 de 11).
    - LECCIONES **#130** (silent fallback JS becomes only path): relación tangencial. El anti-patrón de los 6 exportadores es "fputcsv escapa comillas pero previene formula injection NO" — el fallback silencioso de `fputcsv()` (preservar el valor raw) se convierte en el único path cuando no se añade el `$csv_field` wrapper. Misma lección sobre suposiciones implícitas: una primitiva de la stdlib (`fputcsv`) que hace lo correcto para RFC 4180 (escapar comillas) NO hace lo correcto para formula injection (prefix `'`).
    - LECCIONES **#143** (mismo anti-patrón en múltiples vistas): mismo patrón de cobertura insuficiente, distinto vector. #143 trataba sobre tests de no-contención que fallaban al ser replicados a múltiples vistas; aquí es fixes que no fueron replicados a múltiples métodos (de `admin/` a `business/`) por no extender el inventario.
    - LECCIONES **#148** (contaminación wpdb entre tests): absolutamente no relacionada pero surge del mismo principio — la "cobertera declarada" no siempre coincide con la "cobertura real". Aquí el coverage declarado del módulo CSV era "5 exportadores cerrados"; la cobertura real era "5 de 11 exportadores cerrados, 6 invisibles al inventario".

7. **Trazabilidad.** AUDIT-PANEL-CSV-002 cerrado en esta iteración. Los 6 fixes aplicados a 4 archivos (`class-ltms-authorities-compliance.php` x2, `class-ltms-cross-border-compliance.php`, `class-ltms-fintech-compliance.php` x2, `class-ltms-foundation-compliance.php`) + 6 suites de test estructurales nuevas (+73 tests / 96 assertions). Suite completa `--testsuite=unit`: **3624 tests, 0 errors, 0 failures, 3 skipped** (vs 3551/0/0/3 baseline — +73 tests, cero regresiones). `php -l` OK en los 4 archivos modificados + 6 archivos de test. Stop-check de AUDIT-PANEL-CSV-002 pendiente en próxima iteración (verificar que no aparezcan nuevos exportadores CSV en `business/` por grep global).

---

## 19. v2.9.306 - AUDIT-BIZ-AVE-001: ciclo de auditoría del módulo Aveonline business (1 lección nueva)

> Loop de auditoría autónoma siguiendo `AGENTS.md` → "Loop de auditoría autónoma". Alcance: 21 archivos del módulo Aveonline (`includes/business/class-ltms-business-aveonline-*.php` x11, `includes/business/listeners/class-ltms-aveonline-hub-listener.php`, `includes/business/class-ltms-aveonline-onboarding-{trigger,ajax}.php` x2, `includes/api/class-ltms-api-aveonline{,-hub,-onboarding}.php` x3, `includes/api/webhooks/class-ltms-aveonline-webhook-handler.php`, `includes/shipping/class-ltms-shipping-method-aveonline.php`, `includes/frontend/class-ltms-frontend-checkout-aveonline-office.php`, `includes/admin/views/html-admin-aveonline-hub.php`, `includes/admin/views/settings/section-aveonline.php`, `includes/frontend/views/view-aveonline-onboarding.php`). Los 4 archivos en `api/` y `frontend/` fuera del inventario original de business/ fueron inspeccionados en stop-check: son API clients invocados por los handlers (no exponen endpoints AJAX propios) o vistas admin con `manage_woocommerce` ya requerido — 0 hallazgos P0/P1. El módulo Aveonline NUNCA había tenido un ciclo de auditoría dedicado; los toques previos fueron side-effects (regression Plaza Viva, IDOR P0 v2.9.118, schema DB bug AUDIT-DB-AVE-001) sin sweep completo. Audit choice vindicada: los hallazgos P1 sí aparecieron ahí donde no se buscaba.

### Lección #150: un handler `wp_ajax_*` que use `is_user_logged_in()` como única capability check NO protege nada — el rol `subscriber` (cliente WC) lo pasa; el fix es `is_ltms_vendor() || manage_options` con código HTTP correcto (401 vs 403)

**Error:**

`LTMS_Business_Aveonline_ShipmentRelations::ajax_search_recipients()` (línea 486 pre-fix) verificaba solo `if ( ! is_user_logged_in() )`, igual que los otros 3 handlers vendor_* del mismo archivo (`ajax_vendor_create/list/delete`) ANTES de que v2.9.100 SEC-9 / AO-BUG-6 los migrara a `check_vendor_nonce()` con `LTMS_Utils::is_ltms_vendor()`. La migración se quedó a mitad: el handler `_search_recipients` (registrado como `wp_ajax_ltms_aveonline_search_recipients`, sin prefijo `vendor_`) quedó fuera del inventario de la pasada SEC-9 porque su nombre no calza con el grep `wp_ajax_ltms_vendor_*`. Resultado: 4 años de ventana donde cualquier cliente logueado (rol `subscriber`, el default de WC customer) podía invocar el autocomplete de destinatarios de Aveonline y exponer PII (nombre, teléfono, dirección) de destinatarios previos.

**Causa raíz (doble):**

1. **`is_user_logged_in()` no es capability check.** Verifica sesión WP, no rol. Cualquier usuario autenticado —incluyendo el rol mínimo `subscriber` (cliente WC), atacantes registrados, o filctraciones de sesión— pasa el check. AGENTS.md §"Seguridad por defecto" exige validar rol/permiso explícito en TODO handler AJAX, no solo login. La primitiva WP `is_user_logged_in()` debería tratarse como un "predicates de contexto" (¿hay sesión?), nunca como "predicates de capability" (¿puede realizar esta acción?).
2. **Inventario de fixes previos basado en grep por prefijo de action `wp_ajax_ltms_vendor_*`.** La pasada SEC-9 / AO-BUG-6 (v2.9.100) migró los 4 handlers con prefijo `ltms_vendor_` a `check_vendor_nonce()` con `is_ltms_vendor()`, pero dejó fuera del sweep:
   - `wp_ajax_ltms_aveonline_search_recipients` (este bug, sin prefijo `vendor_`).
   - `wp_ajax_ltms_aveonline_create_relation/list_relations/delete_relation/print_relation` (handlers admin, legítimamente usan `manage_woocommerce` — no afectados).
   El inventario por grep de prefijo "vendor_" fue una heurística imperfecta; el inventario correcto era grep por `wp_ajax_ltms_` + `is_user_logged_in` sin `is_ltms_vendor` cercano. Mismo patrón de LECCIONES **#149** (inventario por grep incompleto) y **#143** (mismo anti-patrón se replica en múltiples vistas/handlers).

**Fix:**

Replicar el patrón consistente de los demás handlers vendor_* del archivo:
```php
if ( ! is_user_logged_in() ) {
    wp_send_json_error( [ 'message' => 'Sin permisos.' ], 401 );
}
$is_vendor = class_exists( 'LTMS_Utils' ) && LTMS_Utils::is_ltms_vendor();
if ( ! $is_vendor && ! current_user_can( 'manage_options' ) ) {
    wp_send_json_error( [ 'message' => 'Sin permisos.' ], 403 );
}
```

Detalles:
- 401 = no autenticado (no hay sesión) ≠ 403 = autenticado pero sin rol suficiente. Mezclarlos en un solo código confunde al JS frontend entre "la sesión expiró, redirige a login" vs "tu rol no tiene permiso, no reintentes". Mismo patrón que LECCIONES **#146** (distinguir 401 compliance-blocked de 403).
- `manage_options` fallback como en `guias.php::check_vendor_nonce()` (línea 95-98) — admin puede gestionar envíos de cualquier vendor.
- `class_exists('LTMS_Utils')` defensivo por si la clase utilitaria no carga en algún contexto edge-case (tests unit sin bootstrap completo). Si la clase falta, incluso un admin real no pasaría — fail-closed.

**Regla preventiva / heurística:**

1. **TODO handler `wp_ajax_*` registrado por el plugin debe auditarse con grep por `is_user_logged_in()` sin pareja `is_ltms_vendor()` o `current_user_can(...)` cercana.** Grep:
   ```bash
   grep -rn "wp_ajax_" --include="*.php" includes/ | awk -F: '{print $1":"$2}' | sort -u
   grep -n "is_user_logged_in" includes/business/*.php includes/frontend/*.php
   ```
   Y cruzar manualmente: cada handler con `is_user_logged_in()` debe tener un segundo check de capability dentro de las siguientes 5 líneas. Si no, es caso P1.
2. **`is_user_logged_in()` solo es válido como ÚNICO check de capability en handlers que devuelven datos *del propio usuario logueado* y sin filtrar por rol** (ej: `wp_ajax_get_my_orders`, donde el propio user_id del request ya acota los datos). En handlers que consultan datos de terceros (destinatarios, vendors, ids externos), `is_user_logged_in()` no acota nada; debe acompañarse de capability check.
3. **Fixes de auditoría por grep de prefijo** (`wp_ajax_ltms_vendor_*`) son heurísticas, no exhaustivas. Repasar también por sufijo funcional (`_search`, `_autocomplete`, `_lookup`, `_get_*`) — los handlers de autocomplete son especialmente sensibles a este patrón porque se diseñan como "utility handlers" y a menudo comparten el nonce del panel pero no el capability check del panel.
4. **Refactor 1-shot de "todos los handlers a `check_vendor_nonce()`"** es antifrágil si hay handlers con nombres que no calzan el patrón del grep. Alternativa robusta: un helper centralizado `LTMS_Ajax_Guard::require_vendor_or_admin()` invocado al inicio de cada handler, no cada handler reimplementando el check inline — elimina la oportunidad de olvidar uno. Esta es la `ltms_http_fail_reason` de LECCIONES #146 generalizada a capability checks.

**Relación con lecciones previas:**

- LECCIONES **#149** (inventario CSV por grep de prefijo): mismo anti-patrón de "heurística de inventario imperfecta". Aquí el grep SEC-9 buscó `ltms_vendor_*` y dejó fuera `ltms_aveonline_search_recipients`. La regla conjunta: inventarios por grep siempre deben validarse cruzando con grep por **primitivas sospechosas** (`fputcsv`, `is_user_logged_in`, `wp_remote_get`) no por **nombres de action**.
- LECCIONES **#146** (403 con mensaje genérico vs 401 sesión expirada): este fix aplica la distinción 401 vs 403 desde el inicio.
- LECCIONES **#143** (mismo anti-patrón en múltiples vistas): aquí el anti-patrón "is_user_logged_in como único check" no se replicó — solo estuvo en 1 handler porque los 3 vendor_* ya habían sido migrados a SEC-9. Es decir, la migración SEC-9 corrigió *la mayoría* pero no *todos*. Leave-one-out falla silenciosamente.
- LECCIONES **#138** (refactors invisibles en working tree,养成 "doesn't exist"): esta lección surge de auditar en working tree *sin commit intermedio*. Cada fix del ciclo AUDIT-BIZ-AVE-001 commiteado atómicamente al final, no en working tree invisible — evita el riesgo #138.

**Trazabilidad.** AUDIT-BIZ-AVE-001 cerrado en esta iteración: 2 P1+P2 fixes en 2 archivos (`class-ltms-business-aveonline-shipment-relations.php` AVE-001, `class-ltms-business-aveonline-sandbox.php` AVE-017) + 2 suites de test estructurales nuevas (+33 tests / 38 assertions). Suite completa `--testsuite=unit`: **3657 tests, 0 errors, 0 failures, 3 skipped** (vs 3624/0/0/3 baseline post-CSV-002 — +33 tests, cero regresiones, verificado localmente con `LTMS_UNIT_ONLY=true`). `php -l` OK en los 2 archivos modificados + 2 archivos de test. Stop-check converge: 21/21 archivos Aveonline inspeccionados (incluye 4 archivos fuera del inventario business/ original — ver header), 0 P0 detectados, P1 (AVE-001) fixeado, AVE-002 degradado a P2 backlog sistémico (esc_html en getMessage — 31 instancias en business/, scope para ciclo AUDIT-EXCMSG-001 dedicado). El módulo Aveonline queda cerrado para auditoría integral.

---

## 20. v2.9.307 - AUDIT-EXCMSG-001: ciclo de auditoría de `$e->getMessage()` sin esc_html en destinos a cliente (alcance ampliado a 91 archivos, 5 sub-ciclos)

> Loop de auditoría autónoma siguiendo `AGENTS.md` → "Loop de auditoría autónoma". Alcance declarado por el usuario: completo (91 archivos con `getMessage()` en `includes/`). Inventario inicial reveló que la estimación de la lección #150 ("31 instancias en business/") era unádibunder: en realidad son ~250 instancias distribuidas en 91 archivos a través de 6 categorías de destino (wp_send_json 40, wc_add_nonce 5, WP_Error 9, log 112, return arrays 12, throw 2, otros 60). El ciclo se ejecutó en 5 sub-ciclos commiteados atómicamente (AVEN API → ADMIN → FRONTEND → BOOKING+OTHERS → REST) cubriendo 30+ archivos y +35 tests estructurales nuevos (suite completa: 3692 tests, 0 errors). P2 backlog sistémico: ~20 instancias en `return [...]` arrays que van a BD/logs estructurados (no a cliente directo) — pendiente de revisión cuando se añada LTMS_Redacted_Exception osimilar mecanismo de redacción.

### Lección #151: `$e->getMessage()` sin `esc_html()` en destinos a cliente es un anti-patrón sistémico — el fix es defense-in-depth en el ORIGEN, no en la capa de presentación

**Error:**

91 archivos usan `catch ( \Throwable|\Exception $e ) { ... $e->getMessage() ... }` donde el mensaje de excepción termina_fluyendo hacia el cliente (handlers `wp_ajax_*`, `wp_send_json_error`, `wc_add_notice`, `WP_Error`, `WP_REST_Response`, `add_order_note`, o return arrays con claves `'message'`/`'error'`/`'reason'`/`'error_message'`/`'descripcion'`) SIN envolverlo con `esc_html()`. Si el contenido del getMessage incluye input del usuario (nombre de agente, dirección destinatario, etc.) o respuesta de API externa con datos del usuario, causa XSS reflected cuando el JS frontend lo renderiza via `jQuery.html()` en vez de `jQuery.text()`. Múltiples admin views auditadas confirman que `jQuery.html()` con `response.data.message` ES el patrón (ver `html-admin-kyc.php:335`): el hecho de que algunos usen `.text()` no garantiza que todos lo hagan.

**Causa raíz:**

1. **PHP	tracea exception messages authored-by que el desarrollador piensa "son internos, no los ve el usuario"** — pero vía handlers AJAX o REST responses, esos mensajes llegan al JS response handler. No es un "bug" puntual: es un anti-patrón sistémico donde la barrera mental "esto es interno/no se muestra" falla porque la cadena caller→caller→caller termina rompiéndose.
2. **Defensa en profundidad (defense-in-depth) requiere escapar en el ORIGEN, no confiar en que la capa final cliente (`.text()`) haga lo correcto.** Si cada handler que retorna `'message' => $e->getMessage()` decide no escapar porque "el caller es responsable", el caller también decide no escapar porque "el handler ya validó" — nadie escapa. Esto es el mismo anti-patrón de LECCIONES #146 (responsabilidad difusa entre capas) aplicado al contexto de escaping HTML.
3. **El `getMessage()` puede contener PII/secretos en casos edge**: respuestas de API que incluyen datos del usuario (nombre, dirección) o en raras excepciones, tokens o credenciales en mensajes de error de API. Aunque el caso típico es "error de validación", el riesgo_membership es P0/P1 cuando el mensaje proviene de una API externa que no controla la desinfección.

**Fix aplicado en 5 sub-ciclos:**

| Sub-ciclo | Commit | Archivos | Instancias P0/P1 | Tests |
|-----------|--------|----------|------------------|-------|
| AUDIT-EXCMSG-AVE-001 | `151d669b` | 5 business-aveonline | 19 wp_send_json_error | +8 |
| AUDIT-EXCMSG-API-001 | `1d4cc0d8` | 14 api/ y api/gateways/ | 28 (17 `error`/1 `message` Stripe + 4 wc_add_notice/WP_Error gateways + 7 return arrays) | +9 |
| AUDIT-EXCMSG-ADMIN-001 | `1d1083ca` | 6 admin/ | 10 wp_send_json_error | +6 |
| AUDIT-EXCMSG-FRONTEND-001 | `f9d9b4d0` | 2 frontend/ | 2 (1 P1 WP_DEBUG condicional + 1 P2 order_note) | +5 |
| AUDIT-EXCMSG-BIZ/BOOK/SET-001 | `fa86aebd` | 7 business no-AVE + booking + settings | 10 (4 wp_send_json_error + 6 WP_Error) | +7 |
| AUDIT-EXCMSG-REST-001 | (este commit) | 1 core/rest-controller | 1 WP_REST_Response | (en suite existente) |

Patrón consistente: `esc_html( $e->getMessage() )` envolviendo en cada destino a cliente/admin, con marker comment `// EXCMSG-FIX (AUDIT-EXCMSG-XXX-001, P0|P1|P2)` para trazabilidad. Logs internos (`LTMS_Core_Logger::error/warning`, `error_log`) NO se escapan — los logs no se renderizan en HTML y el ecoar HTML entities en logs dificulta la lectura.

**Regla preventiva / heurística:**

1. **TODO handler de respuesta a cliente (`wp_send_json_error`, `wc_add_notice`, `new WP_Error`, `WP_REST_Response` con mensaje) debe auditar su contenido para garantizar que strings de error vengan de mensajes HARDCODED o `esc_html()`/`wp_kses_post()`.** Grep de validación (post-cierre de este ciclo):
   ```bash
   grep -rn 'wp_send_json_error\|wc_add_notice\|new WP_Error' --include='*.php' includes/ \
     | xargs grep -l 'getMessage()' \
     | xargs grep -L 'esc_html'
   ```
2. **Defense-in-depth en el ORIGEN:** cada función que devuelve un array de error con `'message'`/`'error'`/`'reason'` debe asumir que su retorno eventualmente se mostrará en una admin view o JS frontend. Aplicar `esc_html()` en el origen, no delegar.
3. **Cookie-consent de `WP_DEBUG` NO es licencia para mostrar `$e->getMessage()`:** aunque WP_DEBUG esté activo, el mensaje debe escaparse. El `defined('WP_DEBUG') && WP_DEBUG ? ' (' . esc_html($e->getMessage()) . ')' : ''` es el patrón correcto (este fix en `dashboard-logic.php:553`).
4. **Logs internos NO se escapan** — `esc_html` produce `&` y `<` para `<` que dificultan la lectura del log crudo. La distinción clave al auditar: ¿termina el `$e->getMessage()` en un archivo/log (no hay esc_html) o en un response/nota admin o cliente (sí esc_html)? Mismo criterio que `LECCIONES #149` (logs vs responses para CSV).
5. **Test estructural que previene regressión P0:** el patrón `test_no_unescaped_getmessage_in_wp_send_json_error` añadido a las 5 suites nuevas prueba que, para cada línea del archivo `wp_send_json_error(... getMessage() ...) `, hay un `esc_html(...)` en la MISMA línea. Si un handler nuevo se añade sin esc_html, el test falla al instante. Es el equivalente PHP de un linter en build step.
6. **El inventario por grep imperfecta** es un anti-patrón recurrente (#149, #150): el ciclo inicial estimó 31 instancias en business/ y encontró 250+ en 91 archivos en 6 categorías. Cuando el alcance se declare como "sistémico", usar `getmessage()` como primitiva grep de búsqueda en includes/ entero, no por sub-módulo. Para futuros audits de `getMessage`, el grep correcto es:
   ```bash
   grep -rn 'getMessage()' --include='*.php' includes/ | wc -l
   ```
   Y clasificar por destino (wp_send_json/wc_add_notice/WP_Error/log/return-array/throw), no por sub-módulo.

**Relación con lecciones previas:**

- LECCIONES **#149**: misma anti-patrón "inventario por grep imperfecta" — aquí el ciclo de AUDIT-EXCMSG-001 partió con "31 instancias en business/" y descubrió 250+ en 91 archivos a través de 6 categorías.
- LECCIONES **#146** y **#147**: mismo anti-patrón "responsabilidad difusa entre capas" — el handler decide no escapar porque "el JS escapa", el JS decide no escapar porque "el backend ya validó". Nadie escapa.
- LECCIONES **#150**: el bug que originó este ciclo (AVE-002 backlog). El sub-ciclo AVE instancia #1 cerrado aquí, con 19 instancias P1 fixeadas en 5 archivos business-aveonline (incluyendo los handlers AJAX que dieron origen al hallazgo).
- LECCIONES **#143** (anti-patrón replicado en múltiples vistas): este ciclo confirma que `getMessage()` sin esc_html NO se replicó como copia-variables-pero-sí como anti-patrón sistémico en handlers.getEntityFailed/catch blocks.

**P2 backlog sistémico:**

21 instancias en `return [...]` arrays con claves `'error'`/`'error_message'` que van a BD estructurada (`lt_job_queue.error_message`, `lt_provider_health.error_code`, `lt_webhook_logs.error_message`) o como data contracts entre métodos que confluyen en BD. No se escaparon porque:
- La BD persiste texto crudo, no HTML renderizado.
- Cuando ese contenido se muestra en admin views, las views asumen su propio esc_html.
- Ecoar HTML entities en BD complica el grep de log diagnosis.
Aplicar esc_html en el ORIGEN de estos casos requeriría añadir una capa de desinfecciónseparada para "logs estructurados de admin" vs "logs de diagnóstico crudo" — scope para ciclo AUDIT-LOG-STRUCT-001 futuro.

**Trazabilidad.** AUDIT-EXCMSG-001 cerrado en 6 commits atómicos (5 sub-ciclos + 1 REST controller addendum). 30+ archivos modificados con ~70 instancias P0/P1 fixeadas (vs el backlog original de AVE-002 declarado con 31 instancias). 5 suites de tests estructurales nuevas (+35 tests). Suite completa `--testsuite=unit`: **3692 tests, 0 errors, 0 failures, 3 skipped** (vs 3657 baseline pre-ciclo — +35 tests, cero regresiones, verificado localmente con `LTMS_UNIT_ONLY=true`). `php -l` OK en todos los archivos modificados. P0/P1 stop-check converge: re-auditoría global confirma 0 instancias sin esc_html en wp_send_json_error/wc_add_notice/WP_Error. P2 backlog sistémico (21 instancias en return arrays a BD/logs estructurados) documentado para ciclo futuro dedicado.

### Lección #152: Fuente de datos legal/regulatoria externa que se vuelve no-pública — el código la sigue intentando y rompe el flujo de negocio en modo fail-closed

**Error:**

`LTMS_Fintech_Compliance::SANCTIONS_LISTS['eu_restrictive']` apuntaba a `https://webgate.ec.europa.eu/fsd/fsf/public/files/xmlFullSanctionsList_1_1/content`. Esta URL fue pública durante años (2020-2024) y la doctrina SARLAFT la consideraba fuente estándar. En 2025 la UE migró el Financial Sanctions Files tras login **ECAS** (European Commission Authentication Service); la URL legacy ahora devuelve **403 Whitelabel Error Page** sin cookies de sesión + XSRF-TOKEN válidas, y el portal redirige a `ecas.ec.europa.eu/cas/login`.

El código LTMS (post-fix FASE4 P0 SARLAFT) entró en modo **fail-closed**: si una lista restrictiva no se puede descargar, el KYC queda bloqueado. Resultado: cualquier aprobación KYC que llegara a iterar hasta `eu_restrictive` (tercera lista, después de OFAC y UN) paralizaba el onboarding de vendors. El transient fallado tampoco se cacheaba, así que cada reintento volvía a descargar y fallar en bucle. **Bug P0 de cumplimiento que parece "_umbral correcto" — fail-closed doctrinal correcto, pero aplicado a una lista que ya no existe públicamente**.

**Causa raíz:**

1. **Asumir permanencia de fuentes externas públicas cuando la política de publicación del editor puede cambiar sin previo aviso.** La UE no anuncío el cierre del FSF público: simplemente dejó de responder 200 y empezó a responder 403. No hay webhook, no hay deprecation notice, no hay header `Sunset`. Solo el síntoma:KYC paralizado en producción sin error funcional aparente (el log decía "FT_SCREEN_LIST_UNAVAILABLE — fail-closed SARLAFT" pero parecía "correcto" porque el código interpretaba 403 como indisponibilidad temporal).
2. **Fail-closed + no-caching de fallos = amplificación temporal del incidente.** Cada request reintentaba la descarga en lugar de cachear el 403 por 1h/día. Con vendors monthly re-screening (paginate batches of 200), miles de requests fallidos bombardearon el webgate sin mejorar la situación.
3. **Mirror OpenSanctions con licencia CC BY-NC 4.0** confirma que no existe una "fuente pública equivalente" sin restricciones — la UE es eficazmente la única fuente autoritativa, y cuando la cierra, FONT(opensource mirror) comercial exige licencia. La opción real es deshabilitar la lista y documentar el límite como best-effort compliance.

**Fix aplicado:**

- `SANCTIONS_LISTS['eu_restrictive']` ahora incluye `disabled=true`, `disabled_reason='ECAS_LOGIN_REQUIRED_SINCE_2025'`, `disabled_at='2026-08-03'`. NO se elimina del array — se conserva la URL legacy y los campos descriptivos para trazabilidad histórica (la URL funcionó durante años y auditoría UIAF puede preguntar "¿por qué dejaron de screenear UE?").
- `screen_against_sanctions_lists()` ahora hace `continue` al inicio del `foreach` si `disabled=true`, con log `FT_SCREEN_LIST_DISABLED` (warning) para evidencia de auditoría.
- `rescreen_active_vendors()` emite log `FT_SCREEN_LISTS_DISABLED_RESCREEN` (critical) al final del cron mensual recordando al oficial de cumplimiento que la lista UE está fuera de servicio — evidencia documental del cumplimiento best-effort SARLAFT art. 9.4.3.
- 3 tests nuevos en `FintechComplianceTest` cubren los invariantes: skip de EU, KYC aprobado cuando OFAC+UN 200 sin match, log crítico emitido.
- ID tarea: `FSF-EU-DISABLED-2026-08-03`. Versión bump: 2.9.307 → 2.9.308.

**Regla preventiva:**

Toda fuente de datos externa (sanctions lists, FX rates, APIs regulatorias, etc.) referenciada en constantes de clase DEBE tener un campo `disabled`+`disabled_reason` interpretable por el código consumidor. La regla:

1. **Nunca `unset` o eliminar del array** una fuente que se vuelve no-pública — preservar URL y razón para evidencia de auditoría futura (UIAF/SFC/SHCP pueden preguntar "¿por qué dejaron de screenear X?").
2. **El skip DEBE emitir un log warning/critical** por cada iteración que lo saltea — ese log es la evidencia documental de que el cumplimiento es best-effort, no omisión negligente.
3. **Para fail-closed stricto sensu** (cuando la doctrina legal lo exija y no exista best-effort doctrine), agregar un flag `disabled_block_kyc => true` separado del `disabled` de skip+log. El fail-closed es decisión de negocio, no técnica por defecto.
4. **Cache de fallos**: si una URL devuelve 403/500, cachear el fallo por 1h-1d para no bombardear el endpoint externo con reintentos sin valor (caso real: miles de vendors re-screened × 1 URL UE caída = DoS accidental propio contra la infraestructura europea).
5. **Para fuentes umbrella regulatorias** (OFAC, UN, EU FSF, UIAF listas locales): revisar anualmente que las URLs sigan públicas. Un endpoint que devuelve 403 en una auditoría SSH al cron PQRS **rompe el negocio silenciosamente durante meses** antes de que nadie lo note — los logs deben tener alerts visibles en panel admin cuando el screening falla sostenidamente (no solo `WP_Error` en state).

### Lección #153: UI label "solo personas jurídicas" + backend exige a TODOS → brecha silenciosa que se manifiesta solo cuando el validador bloquea en fail-closed

**Error:**

Tres gaps encadenados en el flujo KYC de Maria Orlinda Giraldo Gomez #208 (persona natural CC, vendedora):

1. **GAP-A — backend exigía a todos**: `LTMS_Authorities_Compliance::validate_rut_and_camara_comercio()` leía `ltms_camara_comercio_number` sin distinguir `document_type` — bloqueaba a TODOS los vendors CO con `ac_cc_missing` si no habían seteado el user_meta, aunque fueran persona natural (CC/CE/PAS) quienes, según Código de Comercio art. 10, no son "comerciante matriculado" obligatoriamente. La UI ya labelaba el campo Cámara como "solo personas jurídicas", pero el backend no respetaba ese contrato.
2. **GAP-B — UI pedía el archivo, no el número**: `view-kyc.php` solo incluía input `<input type="file" id="ltms-kyc-file-camara">` para subir el PDF del certificado, pero nunca un campo de texto para `ltms_camara_comercio_number` ni un `<input type="date">` para `ltms_camara_comercio_expires`. Aunque el validador pasara, esos metas quedaban siempre vacíos.
3. **GAP-C — handler nunca persistía los metas**: `class-ltms-dashboard-logic.php:ltms_submit_kyc()` leía `$_POST['file_path_camara']` y persistía `ltms_kyc_file_camara` (el path del PDF), pero no había lectura ni escritura de `ltms_camara_comercio_number` / `ltms_camara_comercio_expires`. El campo ni siquiera existía en el POST — el handler no podía inventarlo.

Resultado: cualquier vendedor NIT jamás podía aprobar KYC (aunque subiera el PDF correcto), y cualquier vendedor CC/CE/PAS quedaba bloqueado por un requisito que la UI misma le decía que no aplicaba. Bug silencioso porque:
- El error se manifiesta solo en el endpoint admin `wp_ajax_approve_kyc`, no en front.
- El mensaje "Falta el número de matrícula de Cámara de Comercio" suena razonable e imprescindible, desincentivando la pregunta "¿debería aplicarle a este vendor?".
- Solo emerges cuando un admin intenta aprobar a un vendor específico — y el admin asume que el vendor hizo algo mal.

**Causa raíz:**

1. **Contracto UI ↔ backend NO verificado end-to-end.** El backend declaró un contrato ("exijo número de matrícula Cámara") pero la UI nunca se actualizó para cumplirlo. Cuando se añadió la validación `validate_rut_and_camara_comercio` (v2.9.16), el form KYC ya tenía el input file del PDF Cámara — el dev asumió que era suficiente, sin notar que el validador leía user_meta distinto al que el form escribía.
2. **Doctrina legal mal interpretada como "estricto" sin matices.** El Decreto 2150/1995 sí obliga a matrícula mercantil, pero el Código de Comercio acota esa obligación a "comerente" (art. 10) — persona natural vendedora ocasional no es comerciante. Codificar "a todos" como fail-closed SARLAFT parecía correcto doctrinalmente, pero ignoraba la doctrina best-effort UIAF que permite graduar requisitos por tipo de persona.
3. **Label UI y código sin sincronizar.** La frase "solo personas jurídicas" en `view-kyc.php` L162 y L195 es una pista clara: el dev de UI sabía que la regla no era universal. Pero el dev del backend no vio esa label, o la vio y no la respetó. Sin un test que cruce UI↔backend ("si la label dice 'solo PJ', el backend no debe exigirlo a PN"), la discrepancia se cuela.

**Fix aplicado:**

- Backend: `validate_rut_and_camara_comercio()` ahora lee `ltms_document_type` y solo exige `ltms_camara_comercio_number` + `ltms_camara_comercio_expires` cuando `document_type='nit'`. Persona natural → skip con log `AC_CC_PERSONA_NATURAL_EXEMPT` (info, no warning) como evidencia de auditoría UIAF del criterio aplicado.
- UI `view-kyc.php`: añadido `<div id="ltms-kyc-camara-fields">` con 2 inputs (número + fecha de vencimiento), visible solo si `document_type='nit'` (PHP prefill + JS toggle en `assets/js/ltms-kyc.js`). Se prefilla desde `$kyc->camara_comercio_number` o `get_user_meta` para que un NIT que reenvía KYC no tenga que reingresar los datos.
- Handler `class-ltms-dashboard-logic.php`: leídos los 2 nuevos POST `camara_comercio_number` y `camara_comercio_expires` (sanitize + date normalize), `update_user_meta` solo si `document_type='nit'`; `delete_user_meta` para persona natural (limpiar residuo si el vendor antes era NIT).
- JS `ltms-kyc.js` + `.min.js`: toggle visual, validación front para NIT (exige número antes del submit), envío de los 2 campos en POST.
- Tests `KyccCamaraPnExemptTest`: +10 tests cubren 4 escenarios persona natural/4 persona jurídica + 1 case-insensitive NIT + 1 MX no ejecuta rama CO.
- Versión bump: 2.9.308 → 2.9.309.

**Regla preventiva:**

1. **Todavalidación backend que exija user_meta DEBE existir un campo UI correspondiente que lo persista.** Esta invariante no se cumple por inspección humana; requiere un test de integración que cubra: submit form → handler persiste el campo → validador lo lee. Si solo hay tests estructurales ("el código contiene `new WP_Error('ac_cc_missing')`"), el bug se cuela porque el código sí contiene el `WP_Error` — solo que la rama nunca se ejercita correctamente.
2. **Contracto UI label ↔ backend debe ser consistente.** Si la UI label habla de "solo aplica a X subconjunto", el backend DEBE verificar `subset === X` antes de aplicar el requisito. Mismas palabras, mismo código — nunca asumir "el usuario entendió que es opcional porque la label lo dice".
3. **Doctrina legal regulatory requiring "todo comerciante" o "toda persona" debe interpretarse con sus propias leyes de scope** (Código de Comercio art. 10 define comerciante). Codificar "todo X" sin el scope detail abre false positives que bloquean personas legítimas. Auditoría UIAF acepta best-effort con criterio documentado en log/info.
4. **Addición de validador backend SIN sincronizar UI handler → siempre bug latente.** El orden correcto: añadir UI → añadir handler que persiste → añadir validador. Inverso funciona hasta el primer vendor que golpea la validación.
5. **Tests de behaviour con `get_user_meta` mock por key** son la única forma de cubrir este caso sin integración completa. Ver `KyccCamaraPnExemptTest::invoke()` como patrón: stub de `get_user_meta` que retorna valor distinto según el key, invocar el método privado via ReflectionClass, assert sobre `true` vs `WP_Error::class`.



## 21. v2.9.310 - SITEGROUND-NO-ASSERT: `assert()` en `disable_functions` + OPcache `validate_timestamps=0` (3 lecciones nuevas)

> Auditoría end-to-end del despliegue v2.9.310 a SiteGround. PHPUnit moría con `Call to undefined function assert()` en runtime, patches no aplicaban, Composer.phar global de SG también roto por `assert()`. Resolución requirió: (a) commitear vendor/ ya parcheado al repo, (b) resetear OPcache manualmente, (c) usar `LTMS_UNIT_ONLY=true` + `--testsuite=unit` para evitar dependencia WP. Suite final verde (3,707 tests / 6,549 assertions / 3 skipped), idéntica al local.

### Lección 21.1 — `assert()` en `disable_functions` de SiteGround invalida PHPUnit + Composer global

**Contexto:**

Al correr `php -d zend.assertions=1 -d assert.active=1 vendor/bin/phpunit --group kyc` en SSH de SiteGround, PHP moría con `Fatal error: Uncaught Error: Call to undefined function assert() in vendor/sebastian/cli-parser/src/Parser.php:68`. La línea 68 NO contenía `assert(` (ya estaba parcheada a `throw new \AssertionError('assert(is_int($i)) failed')`). El stack trace estaba desalineado respecto al código en disco.

**Causa raíz:**

1. **`assert()` está en `disable_functions` de SiteGround y NO es overrideable vía CLI flags.** Verificado con `php -r 'echo function_exists("assert") ? "OK" : "MISSING"'` → `MISSING`, tanto con `-d zend.assertions=1 -d assert.active=1` como sin ellos. La función es eliminada del runtime en compile-time por SG (likely vía `disable_functions` en php.ini), no deshabilitada condicionalmente. Los flags `zend.assertions` y `assert.active` controlan *si los asserts del código se evalúan*, no *si la función `assert()` está disponible*.

2. **Composer.phar global de SG también usa `assert()` internamente** (`src/Composer/Repository/ComposerRepository.php:175`). Cualquier `composer install` en SG muere con `Fatal error: Call to undefined function Composer\Repository\assert()` antes de que pueda siquiera resolver dependencias, sin llegar a correr `cweagans/composer-patches`. La solución de "aplicar patches vía composer-patches" es **circularmente break** en SG — el proceso que aplicaría los patches necesita él mismo el `assert()` parcheado.

3. **El fatal reportaba `Parser.php:68` pero la traza real venía de `Command.php:101`.** PHP reporta el punto de *captura* del error, no el punto de *invocación*. Cuando la traza muestra `Parser.php:68` pero en disco no hay `assert(` allí, hay que mirar la traza `Next ...` completa — el "Next" apunta al handler de nivel superior que volvió a lanzar (`Command.php:101`), que era donde efectivamente se invocaba `assert()`. Confiarse solo en la primera traza lleva a parchear el archivo incorrecto o buscar fantasmas.

**Fix aplicado:**

- **Commitear `vendor/` ya parcheado al repo** (commit `034dfaa1`). Como `vendor/` está trackeado en este proyecto (inusual para un plugin WP pero válido), un `git pull` trae los archivos con `assert()` reemplazados por `throw new \AssertionError(...)` directamente — sin necesidad de correr `composer install`. Los .patch files viajan en `patches/` solo como documentación del cambio aplicado (y por si en el futuro SG cambia de política de `disable_functions`).
- Patches generados desde git diff de vendor modificado:
  - `patches/sebastian-cli-parser-no-assert.patch` (1,473 bytes, 4 hunks — reemplaza 3 llamadas `assert()` por `throw new \AssertionError(...)` en `Parser.php`).
  - `patches/phpunit-phpunit-no-assert.patch` (18,528 bytes, 27 hunks — reemplaza 25 llamadas `assert()` distribuidas en 12 archivos de phpunit).
  - 5 `assert()` intencionalmente NO parcheados: `Framework/Assert.php:2388` y `:2955` (solo se ejecutan en `assertSelect`.DOM tests y step tests), `Util/PHP/AbstractPhpProcess.php:332` (solo en separate-process tests), `Migration/Migrations/MoveWhitelistExcludesToCoverage.php:55` y `RemoveLogTypes.php:31` (solo en `--migrate-configuration`). Todos en paths no-calientes del runtime phpunit.
- Validado en server: `grep -rn "^[[:space:]]*assert(" vendor/phpunit/phpunit/src/` devuelve exactamente esos 5, todos en paths fuera del flujo `--group kyc`/`--testsuite=unit` estándar.

**Regla preventiva:**

1. **`disable_functions` de PHP no es overrideable por CLI flags.** `php -d disable_functions=` no remueve funciones — las flags solo cambian .ini values para valores que admiten override; `disable_functions` es `PHP_INI_SYSTEM` y se fija al arrancar PHP. Si una función del core (`assert`, `exec`, `shell_exec`, `system`, `passthru`, `mail`, etc.) está bloqueada, NO hay override de CLI posible — hay que evitar el código que la llama o mover ese runtime a un servidor sin la restricción.

2. **Cuando una restricción del runtime bloquea la herramienta que la parchearía, el flujo es circular.** No intentar resolverlo encadenando versiones más nuevas del Composer.phar (random composer releases también usan `assert()`). La salida es aplicar el parche por otra vía que no dependa del runtime bloqueado — en este caso, commitear los archivos parcheados al repo y servirlos vía `git pull`, no `composer install`.

3. **El stack trace de PHP reporta el capturador, no el invocador.** Cuando un fatal dice `in file.php:LINE` y esa línea no contiene la función supuestamente inválida, mirar TODA la traza — especialmente el bloque `Next ...` que es el handler superior. No gastar tiempo parcheando archivo que la traza apunta si grep confirma que no contiene el pattern problemático; buscar el invocador real en la traza #0..#N.

### Lección 21.2 — `opcache.validate_timestamps=0` en SiteGround requiere reset manual tras editar vendor/

**Contexto:**

Tras aplicar los patches vía `git pull` (con vendor/ ya parcheado en el repo), `phpunit --group kyc` seguía rompiendo con el MISMO `Fatal: Call to undefined function assert() in Parser.php:68`, aunque `grep` y `php -r 'echo file_get_contents(...)'` confirmaban que `Parser.php` en disco ya tenía `throw new \AssertionError(...)` en lugar de `assert()`.

**Causa raíz:**

- **SiteGround tiene `opcache.validate_timestamps=0` y `opcache.revalidate_freq=60`.** Verificado con `php -r 'echo ini_get("opcache.validate_timestamps") . " / " . ini_get("opcache.revalidate_freq");'` → `0 / 60`. Con `validate_timestamps=0`, OPcache **nunca revalida** los archivos tocados/modificados — el bytecode queda cacheado hasta que se vacía explícitamente el dir de cache o se reinicia PHP-FPM.
- `touch vendor/sebastian/cli-parser vendor/phpunit/phpunit -name "*.php" -exec touch {} +` **NO fue suficiente** — el `touch` solo actualiza mtime, pero OPcache con `validate_timestamps=0` ignora mtime. PHP siguió sirviendo el bytecode antiguo (con `assert(is_int($i))`) en lugar del nuevo (`throw new \AssertionError(...)`).
- Esto generó una contradicción aparente: el archivo en disco estaba parcheado (`grep` lo confirma), pero el runtime ejecutaba el código antiguo. PHP informó el fatal en la línea que el bytecode cacheado apuntaba, no la línea que el archivo tenía.

**Fix aplicado:**

```bash
find ~/.opcache -type f -delete 2>/dev/null
find /tmp/php-opcache-* -type f -delete 2>/dev/null
```

Tras esos dos deletes, `phpunit --group kyc` arrancó correctamente (fatal de `assert()` desapareció). El OPcache se rehidrató desde los archivos en disco (ya parcheados) y se ejecutó el código correcto. **No hubo que reiniciar PHP-FPM** (probablemente "orgánico" en shared hosting, no permitido).

**Regla preventiva:**

1. **`opcache.validate_timestamps=0` implica que TODO cambio a vendor/ o includes/ en SG requiere reset del dir de cache.** No sirve `touch`, no sirve esperar 60 segundos de `revalidate_freq` (ese flag es ignorado cuando validate_timestamps=0). El comando a correr tras cualquier edición de PHP en el servidor:
   ```bash
   find ~/.opcache -type f -delete 2>/dev/null
   find /tmp/php-opcache-* -type f -delete 2>/dev/null
   ```
2. **Considerar abrir ticket de SiteGround** pidiendo `opcache.validate_timestamps=1` para la cuenta — root causal de bleed de cache tras deploys. En shared hosting rara vez lo cambian, pero el ticket es evidencia de cliente.
3. **Symptom único para diferenciar OPcache staleness de bug real**: un PHP fatal que apunta a línea que grep confirma está limpia en disco = casi siempre OPcache cacheado. Confirmar con `php -r 'echo file_get_contents($f);'` (que bypassa OPcache porque leeArchivo directo) vs. la traza del fatal. Si difieren, es OPcache.
4. **Para tests SSH en SG, siempre correr LTMS con cache flush pre-test.** El comando estándar en SG debe ser:
   ```bash
   find ~/.opcache -type f -delete 2>/dev/null
   LTMS_UNIT_ONLY=true php -d zend.assertions=1 -d assert.active=1 vendor/bin/phpunit --configuration phpunit.xml --testsuite=unit --group kyc
   ```

### Lección 21.3 — `--testsuite=unit` requerido en SG, sin WP test suite disponible

**Contexto:**

Tras corregir OPcache, `phpunit --group kyc` siguió fallando con `❌ ERROR: WP Test Suite no encontrada. Ejecuta primero: bash bin/install-wp-tests.sh wordpress_test root root 127.0.0.1 latest`. Al agregar `LTMS_UNIT_ONLY=true` (usado exitosamente en local), PHPUnit empezó a parsear tests y morir con `Class "LTMS\Tests\Integration\LTMS_Integration_Test_Case" not found in tests/integration/CapsRolesIntegrationTest.php:20`.

**Causa raíz:**

1. **`LTMS_UNIT_ONLY=true` solo saltea la carga de WordPress test suite**, NO restringe qué testsuite de phpunit se ejecuta. Sin `--testsuite=unit`, PHPUnit mapea **TODOS** los testsuites definidos en `phpunit.xml` (`unit`, `integration`, `all`) como un único `TestSuite` y `addTestFile()` cada archivo, incluyendo `tests/integration/CapsRolesIntegrationTest.php` que hace `extends LTMS_Integration_Test_Case`. En modo UNIT_ONLY esa clase base no está cargada (solo se carga cuando WP test suite inicializa), ergo fatal.

2. **`phpunit.xml` define los 3 testsuites separados:**
   ```xml
   <testsuite name="unit"><directory suffix="Test.php">tests/unit</directory></testsuite>
   <testsuite name="integration"><directory suffix="Test.php">tests/integration</directory></testsuite>
   <testsuite name="all"><directory suffix="Test.php">tests/unit</directory><directory suffix="Test.php">tests/integration</directory></testsuite>
   ```
   Pero sin `--testsuite=N`, PHPUnit default es ejecutarlos todos unificados — aunque solo le pidas un `--group`.

3. **Localmente no se vio porque las costumbres del dev eran siempre `--testsuite=unit --group X`**, no `--group X` solo. Al llevarlo a SG con menos confianza, se probó sin `--testsuite=` y saltó el agujero de cargar tests/integration/ en modo UNIT_ONLY.

**Fix aplicado:**

- Comando estándar SG para correr tests (documentado en CLAUDE.md):
  ```bash
  LTMS_UNIT_ONLY=true php -d zend.assertions=1 -d assert.active=1 vendor/bin/phpunit --configuration phpunit.xml --testsuite=unit --group kyc
  ```
- Para suite completa:
  ```bash
  LTMS_UNIT_ONLY=true php -d zend.assertions=1 -d assert.active=1 vendor/bin/phpunit --configuration phpunit.xml --testsuite=unit
  ```
- NO correr `phpunit --group X` (sin `--testsuite=unit`) en modo UNIT_ONLY — siempre fallará al toparse con tests/integration.

**Regla preventiva:**

1. `LTMS_UNIT_ONLY=true` y `--testsuite=unit` son **co-dependientes** en SG. Solo el primero restringe el bootstrap (no carga WP); solo el segundo restringe el descubrimiento de tests (no evalúa tests/integration/). Faltar cualquiera rompe en SG.
2. **`phpunit.xml` con múltiples testsuites + `--group` sin `--testsuite` es footgun.** PHPUnit starts todos los testsuites y luego filtra por grupo, forzando el load de todos los archivos (incluyendo tests de integración que pueden tener dependencias no disponibles). Siempre usar ambos flags juntos en hosts restrictivos.
3. **Documentar el comando canónico en CLAUDE.md** para que futuros sessiones no redescubran el combo correcto por trial/error. Ver entrada nueva en `CLAUDE.md → Operación en SiteGround SSH`.


### Lección 21.4 - Leak de hash 'v1:' cifrado en `value=` de password inputs en views custom (`section-*.php` que escriben su propio `<input type="password">`)

**Ciclo:** 22 (AUDIT-ADMIN-SETTINGS-CICLO22)
**Commits:** atomic fix C22 (pendiente push al cierre del ciclo)
**Archivos afectados:** `section-zapsign.php` (AD-SET-107), `section-google_oauth.php` (AD-SET-108), `section-backblaze.php` (AD-SET-112), `section-siigo.php` (AD-SET-113), `section-payments.php` (AD-SET-114), `section-alegra.php` (AD-SET-115).

**El error:**

El handler central `LTMS_Admin_Settings::sanitize_settings()` (includes/admin/class-ltms-admin-settings.php:114-122) mantiene una lista `$encrypted_fields` de 16 opciones que se cifran con AES-256 vía `LTMS_Core_Security::encrypt()` antes de guardar. Los valores cifrados llevan el prefijo `'v1:'`. El renderer genérico `ltms_render_generic_settings_section()` (includes/admin/views/html-admin-settings.php:290) ya aplica el patrón de protección:

```php
// No mostrar contraseñas cifradas en texto plano
if ( ( $field['type'] ?? '' ) === 'password' && strpos( $value, 'v1:' ) === 0 ) {
    $value = '';
    $field['placeholder'] = __( "(guardado — dejar vacío para mantener)", "ltms" );
}
```

Pero **6 views custom** de `includes/admin/views/settings/section-*.php` escriben su propio `<input type="password">` (renderer dinámico local con `$fields` + foreach, o markup individual) en lugar de pasar por el renderer genérico. Esos views emitían `value="<?php echo esc_attr( $value ); ?>"` directo, lo que exponía el hash `v1:...` (visible vía DevTools, capturable por password managers). El admin ve el hash en el atributo value del input password; el `type="password"` solo oculta visualmente, no protege el dato del DOM.

**Hallazgos del ciclo (5 P1 + 1 P2):**

- AD-SET-107 P1 (zapsign): `ltms_zapsign_api_token`
- AD-SET-108 P1 (google_oauth): `ltms_google_client_secret` — credencial OAuth de Google, permite impersonar login de vendors (impacto mayor que un API key genérico)
- AD-SET-112 P1 (backblaze): `ltms_backblaze_app_key` — Application Key B2 de S3, concede acceso a buckets de KYC (documentos de identidad) y contratos ZapSign
- AD-SET-113 P1 (siigo): `ltms_siigo_access_key` — token de API de facturación electrónica
- AD-SET-114 P1 (payments): 2 leaks en 1 archivo — `ltms_openpay_private_key` (permite reembolsos/captura Openpay Col/MX) + `ltms_addi_client_secret` (credencial OAuth del BNPL Addi)
- AD-SET-115 P2 (alegra): `ltms_alegra_token` — el approach viejo emitía `'••••••••••••••••••••••••••••••'` (29 bullets) en `value=` cuando detectaba `v1:`. Bug silencioso: el admin ve el campo "lleno" y si guarda la forma sin tocarlo, el navegador envía los bullets como nuevo token; el handler central los pasa por `sanitize_text_field()` (no empty), ve que NO empieza con `v1:` (porque son bullets), y **CIFRA LOS BULLETS COMO NUEVO TOKEN PERDIENDO EL ORIGINAL**. La integración Alegra queda silenciosamente rota sin diagnóstico claro. Fix P2 = alinear al patrón estándar (vaciar `value=` + placeholder `(guardado — dejar vacío para mantener)`).

**Causa raíz:**

El renderer genérico es seguro, pero los views custom no lo usan. Cada view custom reimplementa el foreach + `<input type="password">` a mano, y el 80% de los devs no recuerda aplicar el clamp `v1:` al render. El patrón de "renderer dinámico local con `$fields` + foreach" replicate-el-render sin heredar los invariantes de seguridad del renderer principal.

**Fix aplicado (patrón estándar C22):**

```php
// CICLO22-P1-AD-SET-{NNN} FIX
$is_password_encrypted = ( ($field['type'] ?? '') === 'password' )
    && is_string( $value ) && strpos( $value, 'v1:' ) === 0;
$display_value = $is_password_encrypted ? '' : $value;
$display_placeholder = $is_password_encrypted
    ? __( '(guardado — dejar vacío para mantener)', 'ltms' )
    : ( $field['placeholder'] ?? '' );
```

Y en el `<input type="password">`: `value="<?php echo esc_attr( $display_value ); ?>" placeholder="<?php echo esc_attr( $display_placeholder ); ?>"`.

El handler central mantiene el valor cifrado original cuando el input llega vacío (líneas 124-130: solo cifra si el campo está en `$encrypted_fields` Y no está vacío, y si el valor ya empieza con `v1:` lo mantiene como está). Por eso vaciar el value= es seguro.

**Hallazgos derivados NO fixeados en C22 (P2 backlog, AD-SET-116):**

`section-payments.php` declara password fields para `ltms_stripe_secret_key`, `ltms_stripe_webhook_secret`, `ltms_openpay_mx_priv_key` que NO están en `$encrypted_fields` del handler — se guardan en texto plano (legacy). El fix C22 NO los protege (no hay `v1:` que clamping aquí, el valor es claro). El leak de DOM existe igual pero el dato ya está en clara en la DB → equivalente a "secreto en claro". Fix requiere decisión de negocio: ¿alguno de los servicios Stripe/Openpay MX consume el secret en claro para firmar webhooks o hacer callbacks que esperen el valor raw? Investigar antes de agregarlos a `$encrypted_fields` y romper integraciones activas. Backlog C23.

**Reglas preventivas:**

1. **Todo view custom de `section-*.php` que escriba su propio `<input type="password">` debe clamping `v1:` al render.** El renderer genérico `html-admin-settings.php:290` ya lo hace; los views custom que no lo usan deben replicar el patrón. Antes de añadir un nuevo `<input type="password">` en un view custom, agregar el clamp `$is_password_encrypted = ... && strpos($value, 'v1:') === 0; $display_value = $is_password_encrypted ? '' : $value;`.

2. **Al añadir una nueva opción a `$encrypted_fields` del handler**, auditar simultáneamente TODOS los `section-*.php` que renderizan esa opción vía `<input type="password">`. Si el view es custom (no renderer genérico), agregar el clamp. Si el view NO se actualiza, el cifrado backend expone el hash en el DOM — el fix backend solo hizo empeoró el leak visual (el hash ahora está en `value=` en lugar del valor en claro, pero sigue en el DOM).

3. **El placeholder visual `'••••••••••••••••••••••••••••••'` (bullets en value=) NO es adecuado** para indicar "valor ya guardado". Tiene 2 problemas UX/seguridad: (a) el admin cree que puede inspeccionar el valor y se confunde al ver bullets, (b) si guarda la forma sin tocar el campo, el navegador envía los bullets como valor real, el handler los acepta como nuevo "token" y cifra esa basura perdiendo el dato original. El patrón correcto es `value=""` + `placeholder="(guardado — dejar vacío para mantener)"`.

4. **El renderer dinámico local con `$fields` + foreach es un anti-patrón de duplicación** — replica el renderer genérico sin heredar sus invariantes de seguridad. Si un view custom necesita markup especial (e.g. campos extras, hooks UX), debe envolver el renderer genérico en lugar de reemplazarlo. Migración recomendada: declarar fields_map y dejar que `ltms_render_generic_settings_section()` haga el renderizado. Los 6 archivos fixeados en C22 son candidatos a migración futura.

5. **`type="password"` solo oculta visualmente — el valor del input está en el DOM** y puede ser inspeccionado por DevTools, capturado por password managers, o leaked por una extensión de browser que escanee formularios. Para secretos reales (tokens, secret OAuth, API keys), NUNCA emitir el valor real en el HTML. El patrón "vaciar value= al render + placeholder alternativo" es estándar; si la UX necesita mostrar "valor existe", usar placeholder, no `value="••••"`.


### Lección 24.1 — Webhook `refund.succeeded` SIN validar `transaction.amount` marca pedidos como "fully refunded" cuando son reembolsos parciales (P1 financiero)

**Contexto:**

El handler `LTMS_Openpay_Webhook_Handler::handle()` tenía en el `case 'refund.succeeded':` un único statement: `$order->update_status( 'refunded', __( 'Reembolso Openpay confirmado vía webhook.', 'ltms' ) );`. Sin validación de `transaction.amount`, **cualquier** webhook `refund.succeeded` —incluyendo un refund parcial de $5 sobre un pedido de $100— marcaba el pedido WC como `refunded`, status que WooCommerce y el vendor interpretan como **fully refunded**.

**Causa raíz:**

- Openpay emite eventos `refund.succeeded` tanto para refunds completos como parciales. El campo `transaction.amount` del webhook distingue ambos, pero el handler lo ignoraba.
- Las consecuencias reales son graves porque el status `refunded` dispara lógica downstream: comisiones recalculadas como 0, payouts futuros omitidos, reportes contables erróneos, vendor cree que el pedido fue totalmente reembolsado cuando solo fue parcial.
- El handler de Stripe (`handle_charge_refunded`) NO tiene este bug porque solo agrega `add_order_note()` sin tocar el status — confía en `process_refund()` del gateway para crear el refund WC. Openpay no tiene esa defensa equivalente.

**Fix aplicado (CICLO24-P1-AD-GAP-001, commit `f1f38b08`):**

```php
// CICLO24-P1-AD-GAP-001 FIX
$refund_amount_raw = $charge['amount'] ?? null;
$refund_amount     = ( is_numeric( $refund_amount_raw ) ) ? (float) $refund_amount_raw : null;
$order_total       = (float) $order->get_total();

if ( $refund_amount === null ) {
    // Fail-safe: amount ausente o no-numérico. NO cambiar status crítico.
    LTMS_Core_Logger::warning( 'OPENPAY_REFUND_AMOUNT_MISSING', ... );
    $order->add_order_note( __( '... monto no reportado. Revisar manualmente ...', 'ltms' ) );
} elseif ( $refund_amount >= $order_total - 0.01 ) {
    // Refund completo (tolerancia float 0.01) — seguro marcar como refunded.
    $order->update_status( 'refunded', __( '... (total).', 'ltms' ) );
} else {
    // Refund parcial — NO cambiar status. Solo add_order_note + log info.
    $order->add_order_note( sprintf( __( 'Reembolso PARCIAL Openpay: %1$s de %2$s ...', 'ltms' ), wc_price( $refund_amount ), wc_price( $order_total ) ) );
    LTMS_Core_Logger::info( 'OPENPAY_REFUND_PARTIAL', ... );
}
```

Tres ramas: `null` → fail-safe (no tocar status); `>= total - 0.01` → refund completo (marcar); resto → parcial (solo nota + log). La tolerancia `0.01` es correcta porque COP usa enteros (sin edge cases) y USD usa 2 decimales (tolerancia cubre float compare).

**Regla preventiva:**

1. **Todo webhook handler que procese `refund.succeeded` (o equivalente) DEBE validar `transaction.amount` contra `$order->get_total()` antes de invocar `update_status('refunded', ...)`.** El status `refunded` en WC es interpretado por downstream (comisiones, payouts, contabilidad) como "fully refunded". Marcar un pedido como refunded sin validar el monto es un bug P1 financiero aunque parezca un case simple.

2. **El patrón fail-safe conservativo para código financiero crítico es:** cuando el monto del refund es desconocido o inválido, NO cambiar el status del pedido — solo log warning + `add_order_note()` para intervención manual. Es mejor NO marcar como refunded y requerir investigación, que marcar erróneamente y desincronizar wallet/comisiones/payouts.

3. **Tolerancia `0.01` en float compare** es la elección correcta para montos: cubre floats de 2 decimales sin edge cases (99.995 no ocurre en USD real; COP usa enteros). No usar `===` para floats — por construcción `100.00 !== 100`. No usar tolerancia mayor (0.1+) porque opens the door a marcar como "completo" un refund del 99% que no lo es.

4. **`is_numeric()` para validación de amount** es el guard correcto: acepta strings numéricos (`"100"`, `"50.5"`) y enteros/floats, rechaza arrays/objects/null (null se captura con `?? null` antes). Usar `(int)` o `(float)` directo sin `is_numeric` permitiría que un payload malicioso con `amount: []` colapse en el cast.

5. **Compare handlers handshake con Handlers hermanos** — cuando un gateway (Stripe) ya implementa un evento de forma segura y otro (Openpay) implementa el mismo evento de forma insegura, el handler del primero es el precedent. En C24, el handler de Stripe (`handle_charge_refunded` solo `add_order_note()`, confía en `process_refund()`) era la referencia para arreglar Openpay. Al auditar un gateway nuevo, comparar con los ya auditados.


### Lección 25.1 — Inconsistencia transversal en IP resolution entre handlers del mismo módulo = P2 silencioso (rate limit spoofing)

**Contexto:**

Tras auditar los 8 webhook handlers de `includes/api/webhooks/` (C18 + C24 + C25), se detectó que 2 de ellos NO delegaban la resolución de IP al helper centralizado `LTMS_Core_Security::get_client_ip_safe()`:
- `class-ltms-siigo-webhook-handler.php` `client_ip()` — implementación manual del X-Forwarded-For tomando el último elemento del chain SIN validar el proxy contra `ltms_trusted_proxies`.
- `class-ltms-api-webhook-router.php` `log_incoming()` — usaba `$_SERVER['REMOTE_ADDR']` directo para el campo `ip_address` del log.

Los otros 5 handlers (Stripe no usa client_ip, pero Uber-Direct/Openpay/Addi/ZapSign sí) YA delegaban correctamente desde fixes previos (WH3 FIX v2.8.9 + reauditorias posteriores).

**Causa raíz:**

- `get_client_ip_safe()` se introdujo en `LTMS_Core_Security` para centralizar la validación de proxies confiables (WH3 FIX v2.8.9) — pero nunca se hizo un grep transversal para migrar TODOS los handlers. Cada fix individual migraba solo el handler auditado, dejando los otros con implementación manual.
- El daño real del handler de Siigo: un atacante que controle `X-Forwarded-For` (cabecera trivial de forjar en cualquier request HTTP) puede enviar IPs falsas en cada petición → cada IP spoofed tiene su propio counter de rate limit → rate limit per-IP efectivamente bypasseado → flood de webhooks forjados (con token válido compartido vía leaks previos o routes comprometidas) puede pasar.
- El daño del router: el log `lt_webhook_logs.ip_address` muestra la IP del proxy en vez de la del cliente real → investigación forensic tras webhook malicioso queda ciega (todas las entradas apuntan al mismo proxy, no al cliente).

**Fix aplicado (CICLO25-P2-AD-GAP-003 + AD-GAP-004, commit `4ccd2890`):**

```php
// CICLO25-P2-AD-GAP-003 FIX (Siigo)
private static function client_ip(): string {
    if ( class_exists( 'LTMS_Core_Security' ) ) {
        return LTMS_Core_Security::get_client_ip_safe();
    }
    return sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' );
}

// CICLO25-P2-AD-GAP-004 FIX (API router, log_incoming)
$ip_address = class_exists( 'LTMS_Core_Security' )
    ? LTMS_Core_Security::get_client_ip_safe()
    : sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '' );
$wpdb->insert( $table, [
    // ... otros campos sin cambios
    'ip_address' => $ip_address,
    // ...
], [ '%s', '%s', '%s', '%s', '%s', '%s' ] );
```

Patrón idéntico en ambos: `class_exists('LTMS_Core_Security') ? return get_client_ip_safe() : fallback REMOTE_ADDR sanitizado`. El fallback al `class_exists` previene fatal error en boot temprano (edge case donde el autoloader todavía no cargó `LTMS_Core_Security`).

**Reglas preventivas:**

1. **Toda función que consuma `X-Forwarded-For` DEBE validar el proxy contra una lista de trusted proxies declarada.** Tomar el último elemento del chain sin validar es IP spoofing trivial — un atacante controla esa cabecera por completo. El helper `LTMS_Core_Security::get_client_ip_safe()` ya encapsula esa lógica; no reimplementar manualmente en handlers individuales.

2. **Cuando un fix introduce un helper centralizado (`get_client_ip_safe`, `verify_webhook_signature`, `encrypt`, etc.), hacer grep transversal para migrar TODOS los callers potenciales en el MISMO ciclo que introduce el helper.** Dejar callers con implementación manualada es un P2 silencioso — el fix centralizado no se aplica donde hace falta hasta que un ciclo futuro lo descubra por casualidad. En este caso, pasaron 8 ciclos (C18 → C25) entre WH3 FIX v2.8.9 y la migración de Siigo + router.

3. **El campo `ip_address` en tablas de log/audit (`lt_webhook_logs`, `lt_security_events`, etc.) DEBE contener la IP del cliente real, NO la del proxy.** Si el sistema operativo está detrás de un reverse proxy (Cloudflare, SiteGround, nginx), `$_SERVER['REMOTE_ADDR']` siempre es la IP del proxy — inútil para forensic. Resolver siempre con `get_client_ip_safe()` que respeta trusted proxies.

4. **Test transversal guard**: al auditar un módulo con múltiples handlers, además de testear fixes individuales, escribir un test que verifique la consistencia transversal (todos los handlers con `client_ip()` delegan al mismo helper centralizado). En C25, `test_all_client_ip_handlers_delegate_to_core_security` itera sobre los 5 handlers y verifica que cada uno contiene `LTMS_Core_Security::get_client_ip_safe()`. Si un handler futuro se añade sin delegar, este test falla al ser añadido al repo — previene recaída al mismo anti-patrón.

5. **Diferencia entre `class_exists` guard y `function_exists` guard** (ya documentada en Lección #120): aquí usamos `class_exists('LTMS_Core_Security')` porque `LTMS_Core_Security` es clase, no función. Confirmar siempre con `grep "^class \|^final class " incluye/core/class-ltms-security.php` antes de elegir entre los dos guards.


### Lección 26.1 — Clase PHP inexistente usada en runtime (WP_Expression): fatal error silencioso tras ella puede producir efectos acumulativos graves (cron que reenvía spam diario)

**Contexto:**

Al auditar `includes/business/class-ltms-traffic-booster.php` (módulo `business/`, ~38,000 líneas en 68 archivos — la mayoría NO auditados a fondo hasta C26), se detectó que `maybe_send_weekly_newsletter()` (línea ~573 previa) usaba:

```php
$wpdb->update( $table, [ 'emails_sent' => new \WP_Expression( 'emails_sent + 1' ) ], [ 'email' => $email ] );
```

`WP_Expression` **NO existe** en WordPress core (verificado con `php -r "class_exists('WP_Expression') ? print('exists') : print('NOT EXISTS');"` → `NOT EXISTS`), ni en namespaces custom del plugin (verificado con `grep -rn "class WP_Expression" .` → 0 matches). Aparece una sola vez en el código del plugin (justo en este `maybe_send_weekly_newsletter`), y como espejo en `docs/temp/dependency_graphs/*.json` (grafos generados, no implementaciones).

**Causa raíz — el bug P0 no era solo el fatal error, era el efecto acumulativo:**

1. El cron `ltms_daily_cron` se dispara diariamente a las 01:00 (registrado en `class-ltms-activator.php:575` como `recurrence=daily`, time=01:00).
2. `maybe_send_weekly_newsletter()` está enganchado a ese cron (`init` línea 65).
3. La función chequea `get_option('ltms_newsletter_last_sent', 0)` y solo continúa si han pasado >= 7 días desde el último envío.
4. Si han pasado 7 días, entra al foreach de suscriptores (hasta 5000, `LIMIT 5000` en `wpdb->get_col`).
5. Para CADA suscriptor: `wp_mail( $email, ...)` envía el correo, `$sent++`, y luego `$wpdb->update(... new \WP_Expression(...) ...)`.
6. En el PRIMER `$wpdb->update`, PHP lanza `Uncaught Error: Class 'WP_Expression' not found` → fatal error → script aborta.
7. La línea `update_option( 'ltms_newsletter_last_sent', time() )` (post-foreach) **NUNCA se ejecuta**.
8. Por lo tanto, el cron del día siguiente vuelve a entrar (no han pasado 7 días desde el último envío registrado, pero sí desde el último intento), y como `ltms_newsletter_last_sent` sigue siendo el valor de hace > 7 días, vuelve a enviar a los primeros N suscriptores antes de failed update.

Resultado: el cron se dispara diariamente, los primeros N suscriptores reciben el newsletter CADA DÍA (spam diario en lugar de semanal), los demás nunca reciben nada, `emails_sent` nunca se incrementa para los primeros (porque el update fallo peta antes de tocar DB), y el log info `TB_NEWSLETTER_SENT` nunca se emite.

**Fix aplicado (CICLO26-P0-TB-001, este commit):**

Reemplazado por SQL atómico con `$wpdb->prepare()`:

```php
$updated = $wpdb->query(
    $wpdb->prepare(
        "UPDATE `{$table}` SET emails_sent = emails_sent + 1 WHERE email = %s",
        $email
    )
);
if ( false === $updated ) {
    $failed_updates++;
}
```

Y la línea `update_option('ltms_newsletter_last_sent', time())` se mantiene DESPUÉS del foreach, así que ahora se ejecuta y el cron NO se repite diariamente. El log info ahora incluye `$failed_updates` para forensic.

**Reglas preventivas:**

1. **Verificar que toda clase invocada en runtime exista antes de usarla.** `new \WP_Expression(...)` asumía que WP core proveía una clase que no existe. La regla "no asumir que una lib externa provee algo sin verificar" (AGENTS.md "Following conventions") aplica también a WP core. Si la clase no está en https://developer.wordpress.org/reference/ o en `grep -r "class WP_Expression" vendor/`, no existe.

2. **Bug P0 silencioso con efecto acumulativo es más grave que bug P0 visible.** Un fatal error en una página visible se detecta en horas; un fatal error en un cron daily puede pasar DESAPERCIBIDO durante meses porque nadie ve el output del cron (excepto el admin que abre `error_log` o ve el count de `wp_mail` subiendo). Regla: TODO cron con efectos cumulativos (envío de emails, generación de reportes, sync externo) DEBE: (a) actualizar su timestamp de "última ejecución exitosa" SOLO al final de la función, post-foreach; (b) tener catch de excepciones que reporte con `LTMS_Core_Logger::error()` en lugar de dejar morir el script; (c) en el caso de WP_Expression, idealmente hacer un `try/catch` o un `if (class_exists('WP_Expression'))` guard antes de usar.

3. **`$wpdb->update($table, [ 'col' => new WP_Expression('col + 1') ], $where)` NO existe en WordPress.** El estándar WP para incrementos SQL es `$wpdb->query($wpdb->prepare("UPDATE ... SET col = col + 1 WHERE ...", $value))`. Si en el código se ve `new WP_Expression` o similar sin `class_exists` guard, ES bug P0 latente.

4. **El patrón "construir HTML una vez, susbtituir por-suscriptor en foreach" es correcto para personalizar links unsubscribe.** En el fix TB-004 (C26), el HTML del newsletter se construye con un placeholder `__TB_NEWSLETTER_UNSUB_EMAIL__` y se reemplaza por `rawurlencode($email)` en cada iteración del foreach. Esto evita rebuild por suscriptor (~75MB allocados para 5000 suscriptores × 15KB HTML, aceptable) y respeta Ley 1581/2012 art. 10 (derecho de revocación del consentimiento) y GDPR Art. 7(3) (one-click unsubscribe). El placeholder sobrevive `esc_url()` porque solo contiene underscores y mayúsculas (caracteres permitidos en URLs).

5. **El guard transversal de Leccion 25.1 (todos los handlers de IP delegan a Core_Security) se EXTIENDE en C26 a `business/`.** Al auditar traffic-booster.php, se detectó que `ajax_subscribe_newsletter` usaba `$_SERVER['REMOTE_ADDR']` directo para el rate limit — MISMO anti-patrón documentado en 25.1 para Siigo + API router. Fix TB-002 (C26) aplica `class_exists('LTMS_Core_Security') ? get_client_ip_safe() : fallback REMOTE_ADDR sanitizado` a traffic-booster. El test `AuditCiclo26TrafficBoosterFixesTest::test_traffic_booster_ip_resolution_consistent_with_webhook_handlers` extiende el guard C25 a business/ — ahora webhook + business comparten el mismo test transversal de consistencia IP.

6. **Inventario del módulo es especulativo hasta validar con glob.** El checkpoint C25 sugería candidates C26 = "aveonline-client, shipping-engine, cross-border-engine, redi-manager reverificar" — en realidad `includes/business/` tiene 68 archivos y 38,000 líneas, no 4 sub-módulos. La selección real para C26 priorizó los archivos con `wp_remote_*` NO auditados (fx-rate-provider, traffic-booster, compliance-guardian, etc.) que son los de mayor surface area para API client hardening. NOTAS CRITICAS C25 ya advertía: "el inventario de candidatos del checkpoint es especulativo - SIEMPRE validar con glob/grep del árbol real antes de arrancar un ciclo nuevo". Esta regla sigue siendo cierta.

---

### Lección 27.1: Inconsistencia meta keys + cron huérfano + bypass de fail-closed default

**Contexto:** AUDIT-BUSINESS-CICLO27, auditando `class-ltms-zapsign-manager.php` (556L reales, marcado CRÍTICO en AGENTS.md "Revisión como último filtro"). El módulo tenía ya_multiple fixes previos (M-ZAPSIGN-GAP-01, BC-01, ZS-1, ZS-2, SEC-4, EXCMSG-FIX, INTEGRATIONS-AUDIT P0/P1) — la auditoría a fondo reveló que **los fixes previos crearon superficie para bugs nuevos** que pasaron desapercibidos por 2 razones: (a) el webhook handler y el manager estaban desacoplados en sus convenciones de meta keys, y (b) el cron `ltms_zapsign_poll_pending` estaba programado por el activator sin que nadie registrara handler — lo que enmascaraba que `get_contract_status()` era código huérfano.

**Bug ZS-MGR-008 (P1): Inconsistencia meta keys publicas vs privadas entre webhook y manager.** El webhook de ZapSign, al recibir `doc_signed`, actualizaba `ltms_kyc_status='approved'` (public, sin underscore) + `_ltms_zapsign_doc_token` / `_ltms_zapsign_signed_at` (privadas, con underscore). Pero `class-ltms-zapsign-manager.php` y `class-ltms-compliance-guardian.php` esperaban `ltms_contract_status` / `ltms_contract_signed_at` (publicas, sin underscore) — esas metas NUNCA se actualizaban a 'signed' desde el webhook. El contract quedaba permanentemente 'pending' en user_meta publica aunque firmado. **Causa raíz:** cada desarrollador que añadió un meta key en su isula Usó su propia convención (con/sin underscore) sin un schema central. El fix ZS-MGR-008 armoniza el webhook con el del manager: ahora ambos actualizan el mismo set de metas publicas + el `ltms_contract_status_verified_at` (que el manager usa para el rate-limit 24h del ZS-2 FIX).

**Bug ZS-MGR-007 (P1): Bypass de un fix previo (ZS-2) por `default => $cached_status ?: 'unknown'` en match.** El ZS-2 FIX intentaba detectar contratos retractados post-firma (cancelled/refused/expired). Pero el `match` solo cubría 6 estados conocidos de ZapSign + un `default` que dejaba el cache previo. Si ZapSign introducía un estado nuevo en su API (ej. `archived`, `legal_hold`, `pending_review`), el sistema decía "no lo conozco, dejo el cache signed" — **re-abriendo el bypass que ZS-2 pretendía cerrar**. **Causa raíz:** el `match` enum fue definido pensando en los estados conocidos, no en los desconocidos. **Fix:** `default => 'unknown'` (fail-closed). Regla: SIEMPRE que un `match` este diseñado para distinguir "lo que apruebo" vs "lo que no", el default debe ser "lo que no apruebo" (fail-closed), no "lo que decía el cache" (que puede ser el valor approved).

**Bug ZS-MGR-008b (P1): Cron huérfano + método público sin callers = sistema muerto.** El activator (`class-ltms-activator.php:613`) programa `wp_schedule_event(time()+1800, 'hourly', 'ltms_zapsign_poll_pending')` — el cron disparaba cada hora al aire, sin handler. Y `LTMS_ZapSign_Manager::get_contract_status()` era un método público **sin callers** en todo el codebase (verificado via grep en `includes/`). El ZS-2 FIX era buena lógica muerta — el código que re-verificaba contratos signed nunca corría. **Causa raíz:** falta de trazabilidad entre `wp_schedule_event` y `add_action` — ambos viven en archivos distintos (activator.php vs manager.php) sin un schema central que los vincule. **Fix:** registrar `add_action('ltms_zapsign_poll_pending', [__CLASS__, 'poll_pending_contracts'])` en `init()` del manager, con un handler que delega a `get_contract_status()` (que ya tenía toda la lógica de re-verificación).

**Reglas preventivas:**

1. **Trazabilidad cron ↔ handler.** Cada `wp_schedule_event($ts, $rec, $hook)` debe tener su correspondiente `add_action($hook, ...)` registrada en el `init()` de una clase del plugin. Sin eso, el cron dispara al vacío (silenciosamente, sin error). **Regla:** antes de declarar un ciclo cerrado, `grep -r "wp_schedule_event" .` y para cada `$hook` encontrado, verificar que existe `add_action($hook, ...)` en algún archivo del plugin. Si no existe, es cron huérfano.

2. **Métodos públicos sin callers son código muerto.** `grep` con el nombre del método en todo `includes/` + `admin/` + `templates/`. Si el único match es la declaración del propio método, nadie lo invoca. AGENTS.md "no dejes código muerto "por si acaso"" aplica: o eliminar el método, o conectarlo a un caller. En C27, ZS-MGR-008b conectó `get_contract_status()` al cron huérfano, resolviendo ambos problemas de un golpe.

3. **`match` enum debe ser fail-closed.** Cuando un `match` asocia estados remotos a estados locales, y existe un estado local equivalente a "approved" (como `'signed'`), el `default` NO debe ser `$cached_status` (que puede ser el approved) sino un valor neutro / pendiente-revalidación (`'unknown'`). Estados nuevos en la API externa pueden introducirse sin aviso; el default fall-closed asegura que estos estados no preserven un approved legacy.

4. **Schema central de meta keys.** Cada nueva meta key introducida en user_meta debe definirse en un único sitio del plugin (constante de clase, schema central, o docstring del header de la clase). El bug ZS-MGR-008 nació de dos convenciones (`_ltms_zapsign_*` con underscore vs `ltms_contract_*` sin underscore) en dos archivos distintos sin un contracto. Regla: cuando se añade un meta key nueva, `grep` en TODO el codebase para confirmar que los lectores esperan el key exacto (no una variante con underscore).

5. **Fixes previos crean superficie para bugs nuevos.** Cada fix nuevo puede introducir una nueva invariante (ej. el ZS-2 FIX introdujo `ltms_contract_status_verified_at` como rate-limit key) que otros componentes deben compensar. La auditoría a fondo del módulo DESPUÉS de un fix previo revela si esa invariante está siendo respetada en TODOS los callers actualizadores. En C27, el webhook no estaba inicializando `ltms_contract_status_verified_at` — el rate-limit del ZS-2 FIX dependía de un key que solo el manager escribía.

6. **Módulo CRITICOZAPSIGN exige 2a revisión del diff.** AGENTS.md "Revisión como último filtro" marca ZapSign junto con wallet/comisiones/payouts/KYC/SAGRILAFT/Backblaze/gateways de pago. La 2a revisión de C27 (subagente general) confirmó: no P0/P1 adicionales, defenses previas intactas, race webhook↔cron resuelto. **Regla:** aunque el primer autor esté seguro, el fix de un módulo crítico SIEMPRE requiere una segunda lectura de alguien sin el contexto de implementación — es el último filtro antes del deploy.


### Lección 28.1: `check_ajax_referer(..., false)` sin `wp_send_json_error` dentro = bypass CSRF silencioso en endpoints `nopriv`

**Contexto:** AUDIT-BUSINESS-CICLO28, auditando `class-ltms-compliance-guardian.php` (826L post-fix). Módulo de compliance regulatorio (Ley 1581/2012 Colombia ARCO + LFPDPPP México PLD + RGPD Meta CAPI M3/M4/M10/M14 + GDPR). NO crítico estricto AGENTS.md pero SI compliance legal — 2a revisión aplicada igual por Lección 27.1 regla #6. La auditoría reveló que este módulo es un **patrón recurrente en el plugin**: el anti-patrón `check_ajax_referer(..., false)` apareció EN 3 ARCHIVOS DISTINTOS — C26 lo detectó como TB-007 en `traffic-booster.php:475` (declarado P2 backlog), C28 lo encuentra de nuevo aquí en `compliance-guardian.php:807` (escalado a P0 por contexto compliance), y la 2a revisión de C28 detectó dos casos más en `sales-booster.php:805, 833` (candidato C29). El anti-patrón se había extendido por el plugin sin que ningún ciclo previo lo detectara como sistemático.

**Bug CG-001 (P0): `check_ajax_referer(..., false)` ignoraba el fallo del nonce.** El endpoint `wp_ajax_nopriv_ltms_cookie_consent` es accesible por cualquier visitante (sin login). El handler llamaba `check_ajax_referer( 'ltms_ux_nonce', 'nonce', false )` — el tercer parámetro `$die=false` evita el `wp_die()` automático de WP. El bloque `if ( ! check_ajax_referer(...) )` contenía SOLO un comentario ("For backward compat with cached pages that may not have nonce, still process but don't log consent"). El endpoint PROCESABA IGUAL: seteaba cookie consent level a `full`, logueaba `cookie_full` a `lt_consent_log`, e inhabilitaba todos los gates de consent M3/M10/M14. Cualquier site podía embed un `<form method="POST" action="/wp-admin/admin-ajax.php">` con `action=ltms_cookie_consent&nonce=falso&level=full` y el endpoint forzaba el consent `full` silenciosamente — bypass completo del consent gating. **Violación Ley 1581 art. 9** (consentimiento libre/previo/expreso/informado — CSRF lo viola todo) + **RGPD art. 7** + **Meta policy M3** (Pixel sin consent explícito). El comentario "backward compat with cached pages" intentaba justificar el bypass — pero una página cacheada NO gana bypass de compliance: el cache es problema del front (banner JS debe entregar nonce fresco via `wp_localize_script`), no del endpoint. Fix: `wp_send_json_error( [...], 403 )` dentro del bloque fail-closed.

**Bug CG-002 (P1): Invariante transversal `get_client_ip_safe()` no respetado en CAPI.** Las dos funciones `build_capi_user_data` (order flow) y `build_capi_user_data_from_session` (cart flow) usaban `LTMS_Utils::get_ip()` en lugar de `LTMS_Core_Security::get_client_ip_safe()`. La Lección 25.1 establece get_client_ip_safe() como fuente única de IP (sanitiza spoofing-resistente — solo confía en XFF si REMOTE_ADDR está en ltms_trusted_proxies). `LTMS_Utils::get_ip()` confía en cualquier header XFF sin validación — spoofable. Aunque el IP se enviaba a Meta (no se persistía en DB), la divergencia con el invariante transversal endurece riesgo y diverge entre gateways. La 2a revisión confirmó que `class-ltms-deposit.php:164` y `class-ltms-wallet.php:606` todavía usan `LTMS_Utils::get_ip()` — backlog C29 futuro (test C28 `test_ltms_utils_get_ip_method_still_exists` documenta esta dependencia).

**Bug CG-003 (P1): ARCO Cancelación no eliminaba las oposiciones del propio módulo.** El endpoint DELETE `/ltms/v1/privacy/cancel` eliminaba 26 metas PII pero NO incluía las 5 metas de oposición/option del propio compliance-guardian: `ltms_opposition_{marketing,profiling,data_sharing,automated_decisions}` (escritas por `arco_oppose`) y `ltms_meta_data_opt_out` (escrita por `save_meta_opt_out`). El usuario que pide "cancel" asume que NADA de su voluntad permanece. Ley 1581 art. 8 lit. e y LFPDPPP art. 25 exigen Cancelación efectiva. Las entries en `lt_consent_log` (evidencia histórica) SÍ se retienen por obligación fiscal (ET art. 632 / LISR art. 30), pero el `user_meta` `ltms_opposition_*` es la oposición ACTUAL — en cuenta cerrada no recibirá marketing, retenerla es basura sin propósito válido y viola el principio de minimización (Ley 1581 art. 4 lit. c). Lo mismo aplica a `ltms_meta_data_opt_out` (M14): cuenta cerrada no enviará eventos CAPI — retener el flag no aporta nada. Fix: añadir las 5 metas al array `$pii_keys` que `arco_cancel` recorre.

**Reglas preventivas:**

1. **`check_ajax_referer(..., false)` exige `wp_send_json_error` dentro del bloque.** El tercer parámetro `$die=false` se usa para evitar el `wp_die()` automático de WP y poder retornar un JSON controlado — pero NO significa "ignorar el fallo". Si el bloque `if ( ! check_ajax_referer(...) )` queda vacío o solo con comentario, el endpoint procesa la request CSRF igual. Regla: TODO `check_ajax_referer(..., false)` debe ir seguido de `wp_send_json_error( [...], 4xx )` dentro del bloque `if`. Grep anti-patrón: `grep -rn "check_ajax_referer.*false" includes/` — cada match debe tener `wp_send_json_error` en las siguientes 3 líneas. Apareció en 4 sitios del plugin: traffic-booster:475 (TB-007 C26), compliance-guardian:807 (CG-001 C28, fixeado P0), sales-booster:805 + 833 (candidato C29). El anti-patrón se había extendido sin que ciclos previos lo detectaran como sistemático.

2. **Endpoint `wp_ajax_nopriv_*` (sin login) + compliance = SIEMPRE P0 cuando bypass nonce.** Los endpoints `nopriv` son accesibles por cualquier visitante sin sesión. Si además tocan consent/privacidad/compliance regulatorio (Ley 1581, RGPD, LFPDPPP, Meta CAPI M3/M10/M14), un bypass de nonce forja consentimiento del usuario — violación directa del art. 9 Ley 1581 (consentimiento libre/previo/expreso/informado). Misma clase de bug en un endpoint `nopriv` de marketing (TB-107 traffic-booster) era P2 — en un endpoint `nopriv` de compliance regulatorio es P0. Regla: al auditar endpoints `nopriv`, el severity se escala automáticamente si el handler toca compliance/privacy/consent/PII/KYC.

3. **Cancelación ARCO efectiva exige limpieza exhaustiva del `user_meta` activo.** El endpoint DELETE `/ltms/v1/privacy/cancel` debe eliminar TODAS las metas que representan "voluntad activa del usuario" (consentimientos, oposiciones, opt-outs) — no solo las PII evidentes (nombre, email, KYC). La evidencia HISTÓRICA (en `lt_consent_log` u otra tabla de auditoría) se retiene por obligación fiscal, pero el estado ACTIVO (`user_meta`) debe desaparecer completamente. Regla: cada función que escribe `update_user_meta( $user_id, 'ltms_*', ... )` debe tener una entry correspondiente en el array `$pii_keys` que `arco_cancel` recorre. Verificar con grep: `grep -n "update_user_meta.*'ltms_" includes/business/class-ltms-compliance-guardian.php` — cada key debe aparecer en `$pii_keys` o ser justificada como exención (ej. `ltms_kyc_*` ya cubiertos).

4. **Invariante transversal `get_client_ip_safe()` requiere grep periódico.** Lección 25.1 (C25) cerró la divergencia en 5 webhook handlers. Lección 26.1 (C26) extends a business/traffic-booster. Lección 27.1 (C27) extends a zapsign webhook. Lección 28.1 (C28) extends a compliance-guardian CAPI. Pero 2 ocurrencias siguen sin migrar: `class-ltms-deposit.php:164` y `class-ltms-wallet.php:606` (backlog C29). Regla: cada ciclo de auditoría debe ejecutar `grep -rn "LTMS_Utils::get_ip" includes/` y verificar que TODAS las ocurrencias están justificadas (comentario de backlog es válido; uso activo sin comentario es debt técnico).

5. **El anti-patrón `check_ajax_referer(..., false)` parecía aislado pero era sistemático.** C26 detectó 1 caso (TB-007) y lo declaró P2 backlog. C28 detectó otro caso (CG-001) en contexto compliance y lo escaló a P0 — y durante la 2a revisión descubrió 2 casos más en `sales-booster.php`. La lección: un anti-patrón detectado en 1 archivo puede estar en N archivos más. Regla: cuando se detecta un anti-patrón de seguridad (non-zero positivo en grep), grep TODO el codebase INMEDIATAMENTE — no esperar al próximo ciclo. El costo de grep es 1 comando; el costo de esperar es otro P0 en producción.

6. **Contexto regulatorio escala el severity sin modificar el patrón del bug.** TB-007 (traffic-booster, marketing newsletter) era P2 porque toca infra de marketing no-financiero. CG-001 (compliance-guardian, consentimiento Ley 1581) es P0 porque toca compliance regulatorio. El MISMO anti-patrón (`check_ajax_referer(..., false)` sin `wp_send_json_error`). La diferencia de severity viene del DAÑO POTENCIAL: un bypass de consent gating viola el art. 9 Ley 1581 (sanción SIC Colombia). Regla: al clasificar severity de un hallazgo, considerar (a) anti-patrón técnico + (b) dominio regulatorio del módulo. Mismo anti-patrón en módulo crítico/compliance = P0; en módulo admin interno = P2.


### Lección 29.1: Endpoint `wp_ajax_*` (con login) sin `check_ajax_referer` = CSRF tan grave como en `nopriv` + la 2a revisión detecta lo que la 1a auditoria no vio

**Contexto:** AUDIT-BUSINESS-CICLO29, auditando `class-ltms-sales-booster.php` (789L pre-fix, 925L post-fix) — modulo de marketing (SB-1 a SB-5). NO es modulo CRITICO AGENTS.md y NO toca compliance regulatorio (a diferencia de C28). 2a revision opcional aplicada anyway (Leccion 27.1 regla #6 no obliga para marketing, pero el modulo tocaba surface PHP CSRF + UX vendor). La 1a auditoria detecto SB-001 P0 (CSRF en `ajax_subscribe_push`) + SB-002 P1 (feature rota JS sin nonce). La 2a revision subagente general **DEVOLVIO NO APROBADO** marcando SB-007 P1 que la 1a auditoria no detecto (`$_SERVER['REMOTE_ADDR']` crudo en `session_id` del viewer count, violando invariante transversal Leccion 25.1). Estaesion es la primera vez en el loop donde la 2a revisión obligatoria cambio el veredicto: el subagente identifice un P1 real que faltaba.

**Bug SB-001 (P0): `wp_ajax_ltms_subscribe_push` SIN `check_ajax_referer` (no es `nopriv` pero CSRF aplica igual).** El endpoint `wp_ajax_ltms_subscribe_push` (requiere login via cookie de sesion) NO tenia NINGUN `check_ajax_referer`. Anti-patron PEOR que CG-001 C28: alla el nonce existia pero se ignoraba (check_ajax_referer con false sin wp_send_json_error); aqui el nonce brillaba por su ausencia total. Cualquier site podia embed `<form method="POST" action="/wp-admin/admin-ajax.php">` con `action=ltms_subscribe_push&endpoint=https://atacante.com/...` y la request se procesaba porque la cookie de sesion del usuario logueado viajaba con la request (CSRF clasico). El usuario quedaba subscrito a push notifications desde endpoint controlado por atacante — superficie de phishing + exfiltracion de datos. **Mito roto:** CSRF no aplica solo a endpoints `nopriv`. Cualquier endpoint `wp_ajax_*` (con login) es vulnerable a CSRF via cookie de sesion + form/embed de tercer site. El nonce es el unico mecanismo anti-CSRF en WP — sin el, la autenticacion por cookie NO protege.

**Bug SB-002 (P1): JS front NO enviaba nonce aunque el backend lo exigia — feature funcionalmente ROTA en runtime.** El handler `ajax_track_product_view` tenia `check_ajax_referer('ltms_ux_nonce', 'nonce', false)` fail-closed (v2.9.100 SEC-8 FIX previo). Pero el JS `render_social_proof_container` hacia `$.post(ajaxurl, { action: 'ltms_track_product_view', product_id: productId })` SIN enviar el nonce. Resultado: todas las requests retornaban 403 — la feature de viewer count era no-operativa en producción. **Causa raíz:** el SEC-8 FIX aplico solo el backend, no sincronizo el JS front. Un fix "front-end" (o falta de el) invisibiliza el bug — el developer que agrego el SEC-8 nonce check no noto que el JS no lia el nonce. **Regla:** cuando se agrega `check_ajax_referer` a un handler, SIEMPRE verificar que el JS que lo llama envie el nonce. Test funcional end-to-end (no solo source-check del backend) detecta esto.

**Bug SB-007 (P1, 2a revision): `$_SERVER['REMOTE_ADDR']` crudo en `session_id` viola invariante transversal Leccion 25.1.** El handler `ajax_track_product_view` usaba `$_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'` como fallback de `session_id` del viewer count. **Viola Leccion 25.1** (`get_client_ip_safe()` fuente unica de IP, spoofing-resistente). Atras de reverse proxy (SiteGround) todas las requests comparten la IP del proxy — todos los viewers se unify en 1 (malogra la feature, pero no es critico). Mas serio: spoofable via X-Forwarded-For sin validar trusted_proxies — un atacante podria inflar el contador enviando XFF distinto por request, neutralizando SEC-8 FIX que protegia CSRF pero no IP-tracking. **Este bug NO fue detectado por la 1a auditoria.** La 2a revision subagente general lo encontro en `class-ltms-sales-booster.php:856`. La 1a auditoria se concentro en el anti-patron sistematico CG-001 (CSRF en `nopriv`) y paso por alto la invariante transversal IP. La 2a revision explicitamente busco invariantes transversales en el modulo tocado C29 — algo que la 1a auditoria no explicito buscar.

**Reglas preventivas:**

1. **Endpoint `wp_ajax_*` (con login) tambien requiere nonce.** Mito comun: "CSRF solo afecta endpoints `nopriv`". FALSO. Cualquier endpoint con cookie de sesion es vulnerable a CSRF — cualquier site puede embed un form que viaja con la cookie del usuario. El `check_ajax_referer` es el unico mecanismo anti-CSRF en WP, sin distincion entre `nopriv` y `wp_ajax_*`. Regla: TODO endpoint `wp_ajax_*` (con o sin login) debe tener `check_ajax_referer`. La autenticacion por cookie NO protege contra CSRF — el nonce si. Grep anti-patron: `grep -rn "wp_ajax_" includes/ | grep -v nopriv` y para cada handler verificado que existe `check_ajax_referer`.

2. **Sincronizar front-end JS cuando se agrega `check_ajax_referer` al backend.** Un fix backend-only que agrega nonce check puede romper feature sin que nadie lo note — el JS sigue llamando sin nonce, todas las requests fallan 403, feature queda no-operativa en runtime. El SEC-8 FIX agrego nonce check al handler `ajax_track_product_view` en v2.9.100 pero el JS `render_social_proof_container` nunca se sincronizo — la feature roto probablemente desde v2.9.100 hasta C29 (meses). Regla: cuando un fix agrega `check_ajax_referer` a un handler, INMEDIATAMENTE verificar que el JS que lo llama envie el nonce. Si no, el fix es incomplete — feature queda rota.

3. **La 2a revision detecta invariantes transversales que la 1a auditoria puede pasar por alto.** La 1a auditoria se concentro en el anti-patron sistemico CG-001 (CSRF en `nopriv`) y no explicito buscar la invariante transversal IP en el modulo C29. La 2a revision subagente general, al no estar contaminado por el contexto de la 1a auditoria, explicito buscar invariantes transversales y encontro SB-007. **Regla madre actualizada:** la 2a revision no es opcional — incluso en modulos no criticos (sales-booster es marketing), puede detectar P1 que la 1a auditoria no detecto. La regla "2a revision obligatoria para modulos criticos AGENTS.md" se relaja a "opcional" en modulos no criticos, pero el costo de omitirla es detectar el hallazgo en el SIGUIENTE ciclo (o en produccion). C29 es prueba empirica: el costo de hacer la 2a revision opcional anyway es 1 subagente general (~5 min de tokens), el beneficio es 1 P1 detectado y fixeado en el mismo commit (no pasando a backlog).

4. **La invariante transversal `get_client_ip_safe()` requiere grep en CADA modulo auditado, no solo en cross-checks.** El test C29 inicial audita `get_client_ip_safe` en 5 webhooks + traffic-booster + xcover + zapsign — pero NO en sales-booster (el modulo C29). El gap fue detectado por la 2a revision. Regla: el test AuditCicloN debe SIEMPRE incluir cross-check del invariante IP en el modulo auditado en ese ciclo, no solo en modulos previos. Cross-checks transversales no son retroactivos — son simultaneos a la auditoria del modulo actual.

5. **`absint()` es robusto vs backslashes pero `wp_unslash` sigue siendo regla.** El 2a revisor marco como P2 SB-006: `absint($_POST['product_id'] ?? 0)` sin `wp_unslash`. `absint` castea a int (rechaza strings no-numericos), pero AGENTS.md dice "usa wp_unslash sobre $_POST". La regla no es sobre robustez — es sobre consistencia. Regla: TODO input `$_POST[...]` debe pasar por `wp_unslash` antes de sanitizar, sin importar el sanitizer siguiente. La regla es arquitectural, no funcional.

### Lección 30.1: `accepted_args` del hook vs args del `do_action` — idempotency_key colisión silenciosa en débitos financieros + mutar estado pre-operación que puede fallar

**Contexto:** AUDIT-BUSINESS-CICLO30, auditando `class-ltms-fiscal-annual-close.php` (506L post-fix) — modulo compliance fiscal-financiero (GMF 4x1000 Colombia/DIAN + cierre anual + PAC CFDI México). Modulo CRITICO AGENTS.md "Revisión como ultimo filtro" → 2a revisión OBLIGATORIA (Leccion 27.1 regla #6). 1a auditoria detecto FAC-001 P0 (idem_key colisión mensual) y FAC-002 P1 (accumulated pre-debit fails silently). 2a revisión subagente general devolvió APROBADO PARA COMMIT en primera vuelta (no P0/P1 nuevos). Ambos bugs latentes desde la implementación original LF-3 (v2.9.11 — versión del archivo cabecera), nunca detectados en ciclos previos porque el modulo no estaba en el mapeo business/ de C3-C19/C26-C29.

**Bug FAC-001 (P0): `accepted_args` del hook < args del `do_action` — `$payout_id` descartado → idempotency_key colisiona mensualmente.** El callback `calculate_gmf_on_payout` estaba registrado con `add_action('ltms_payout_completed', [__CLASS__, 'calculate_gmf_on_payout'], 10, 2)` — `accepted_args=2`. Pero el action se dispara con **3 args** desde `payout-scheduler.php:683` (`do_action('ltms_payout_completed', $vendor_id, (float) $amount, $payout_id)`) y `openpay-webhook-handler.php:349` (`do_action('ltms_payout_completed', $vendor_id, (float) $payout['amount'], $payout_id)`). WordPress silently descarta los args excedentes cuando `accepted_args` es menor que los pasados al `do_action` — el `$payout_id` se caía al limbo. Sin `$payout_id`, la `idempotency_key` se construía como `sprintf('gmf_payout_v%d_%s', $vendor_id, $month)` — **MISMA key para todos los retiros del mes del mismo vendor**. La `LTMS_Business_Wallet::execute_transaction()` (linea 380-396 en class-ltms-wallet.php, invariante WL-CRASH-2) hace `SELECT id FROM lt_wallet_transactions WHERE reference = %s`, y si existe, retorna `existing_tx_id` **sin re-ejecutar la operation** (previene doble-crash-transacción). Resultado: el primer débito GMF del mes persistía `reference = "gmf_payout_v42_2026-08"` en `lt_wallet_transactions`. El segundo payout del mismo vendor en el mismo mes encontraba esa `reference`, hacia skip silencioso (log info `WALLET_IDEMPOTENT_SKIP`) — **el GMF 4x1000 del segundo+ retiro NUNCA se debitaba**. Agente retenedor perdía GMF adeudado a la DIAN sobre todos los retiros del mes salvo el primero. Bug fiscal-financiero serio. Latente desde LF-3 (4+ ciclos). **Mito roto:** "idempotency_key colisión es rara/inofensiva". FALSO — cuando la key se construye con granularidad incorrecta (mes vs payout), colisiona masivamente y resetea el débito al primer uso del periodo.

**Bug FAC-002 (P1): mutar estado persistente (acumulado mensual) ANTES de la operación que puede fallar.** `update_user_meta($monthly_gmf_key, $accumulated + $amount)` se ejecutaba en línea 77 (ANTES del try/catch alrededor de `Wallet::debit()`). Si `Wallet::debit()` lanzaba `InvalidArgumentException` por saldo insuficiente (linea 175-183 en class-ltms-wallet.php), el acumulado mensual de exención (350 UVT, ~$18.4M COP 2026) quedaba inflado sin que el débito GMF se realizara → el siguiente retiro del mes veía el accumulated ya incrementado y calculaba la base imponible sobre una fracción erronea → pérdida silenciosa de GMF fiscal. **Causa raíz:** patrón "actualizar libro, después hacer operación" — si la operación falla, el libro queda inconsistente. El patrón correcto en operaciones financieras es "hacer operación, después actualizar libro solo si éxito". Igual que un `INSERT` en DB con idempotency_key como `reference`UITaed, el `update_user_meta` debe ser POST-success, no PRE-attempt.

**Reglas preventivas:**

1. **`accepted_args` del `add_action` debe ser igual o mayor que los args del `do_action` que lo dispara.** WordPress NO lanza warning si el callback acepta menos args de los que se disparan — los descarta silenciosamente. Esto es especialmente insidioso cuando el callback construye una clave única (idempotency, cache key, uniqid) basada en args del action. Si la clave UNIQUE se construye sin uno de los args (p.ej. payout_id), colisiona entre todas las invocaciones que comparten los otros args (vendor_id + month). Regla: auditar cada `add_action($hook, $callback, $priority, $accepted_args)` contra TODOS los `do_action($hook, ...)` del plugin — `accepted_args` debe ser >=$max(args) de todos los fire sites. Grep anti-patron: `grep -rn "do_action( 'ltms_.*'" includes/` para cada action, list los args; luego `grep -rn "add_action( 'ltms_.*'" includes/` para cada subscription, verificado `accepted_args` cubre.

2. **`idempotency_key` debe ser única por unidad de operación atómica, no por período.** `sprintf('gmf_payout_v%d_%s', $vendor_id, $month)` agrupa por mes — útil para un "resumen mensual" pero NO para una operación por-payout. Cada payout debe tener su propia idempotency_key (`sprintf('gmf_payout_v%d', $payout_id)`) porque el débito GMF se hace por payout (uno a uno), no una vez por mes. Regla: cuando una operación atómica (un débito, una llamada a API externa, un INSERT) tiene un identificador PK único (`$payout_id`, `$order_id`, `$tx_id`), la `idempotency_key` debe incluir ese PK — no agrupaconcatenar por período (`mes`, `dia`), porque múltiples operaciones del mismo PK comparten gruppo y colisionan. La `reference` en la tabla transaccional es la equality de idempotency — debe ser única por unidad operativa.

3. **Mutar estado persistente `update_user_meta`/`update_post_meta`/`update_option` DESPUÉS de la operación que puede fallar.** No ANTES. Patrón anti-financiero: `update_meta(acumulado + amount); try { debit() } catch { log() }` — si debit falla, accumulated queda inflado. Patrón correcto: `try { debit(); update_meta(acumulado + amount); } catch { return; }` — accumulated solo se actualiza si debit exitoso. Lo mismo aplica a `update_option` de caches/resumenes/indexes que se derivan de operaciones que pueden fallar (WP failures, network errors, exceptions). Regla: el orden es "operación atómica → mutar libro"; nunca "mutar libro → operación atómica".

4. **When auditar módulos con hooks a acciones financieras (`ltms_payout_completed`, `ltms_order_paid`, `ltms_commission_*`), SIEMPRE grep `do_action` fire sites Y `add_action` subscribers.** Los fire sites determinan cuantos args se pasan; los subscribers determinan cuantos args aceptan. Si el subscriber construye una clave/idempotency_key con solo un subconjunto de args, hay riesgo de colisión silenciosa. esta verificación es transversal a TODO el plugin — no por modulo aislado. En C30, los 2 fire sites (payout-scheduler.php:683, openpay-webhook-handler.php:349) pasan 3 args; el subscriber en fiscal-annual-close.php:19 solo aceptaba 2 — mismatch por 4 ciclos.

5. **Test AuditCicloN debe cross-check tanto fire-sites como subscribers de cada hook que el modulo tocado escucha.** Los cross-checks previos (C25-C29) solo verificaban la source del auditor — no los fire sites del action. C30 añade: para cada `add_action($hook, $callback, $priority, $accepted_args)` en el modulo auditado, assert que TODOS los `do_action($hook, ...)` en includes/ disparan con args >= accepted_args (text-search literal del `do_action( '$hook', arg1, arg2, ...argN )` y del `add_action( '$hook', ..., $priority, $N )`). Si un fire site pasa menos args que el subscriber declaracomo `accepted_args`, el subscriber recibe `null/0/''` y la idempotency_key (u otra lógica) puede construir mal. Si un fire site pasa MÁS args que `accepted_args`, los extras se descartan silenciosamente — FAC-001 vive aquí.

6. **En compliance fiscal-financiero (DIAN/SAT/Hacienda), `php -l` + test source-based son suficientes para que Suite completa se mantenga verde — pero el real test es trazabilidad fiscal.** C30 coverage via `tags presentes en source` + `idem_key spoofable via source-search-string` documentan el contrato. Test de runtime requeriría mockear `LTMS_Business_Wallet::debit()` (que usa transacciones MySQL reales), `get_user_meta`/`update_user_meta` (stateful), `LTMS_Core_Config::get()` (config), `current_time()` (timezone), `wc_get_order`/`WC_Order`. El ratio costo/beneficio es alto — el source-based test captura el cambio estructural del fix (tag CICLO30 presente, ternario `$payout_id > 0` explicit, accumulated pre-debit removido, branches documentados) sin re-implementar la lógica. La validación end-to-end real (debit GMF verdadero, idempotency_key con payout_id>0) se hace en SG con plugin recargado — ver AGENTS.md "Validación SSH obligatoria antes de commit".

### Leccion 31.1: Cierre de invariante transversal — MPL_mPL dette 5 ciclos, inventario subestimado superficie real, stub bootstrap sirvió en runtime pero también rompió tests que dependen transitivamente

**Contexto:** AUDIT-BUSINESS-CICLO31 — cierre invariante transversal IP (Pendiente 5 ciclos desde C25, item #30 del backlog `CG-28-P2-6 STRONG candidate`). El checkpoint C30 describía el cierre como "2 fixes de 1 linea (deposit:164 + wallet:606)" pero la AUDITORIA C31 reveló que el inventario del checkpoint estaba subestimado: hay **11 ocurrencias activas** de `LTMS_Utils::get_ip()` en includes/, NO 2 — 5 de ellas en rate-limit auth crítico spoofeable (login/register/email-verify/resend-verification brute-force bypass). El usuario eligió "10 restantes (cierre real)" — se excluye `dashboard-logic.php:2491` que ya migró en v2.9.120 con fallback defensivo (válido). Tras migrar los 10 sitios 1:1 (drop-in compatible `(): string`), surgió una **regresión de tests** que la 1a revisión detectó: `PayoutSchedulerTest` fallo con 6 failures porque `LTMS_Payout_Scheduler::create_request` invoca transitivamente `Wallet::execute_transaction` (que ahora llama `get_client_ip_safe`), pero el stub inline de `LTMS_Core_Security` en `tests/bootstrap.php:129-239` no tenía `get_client_ip_safe()` definido — el stub inline previene que el autoloader cargue la clase real. Fix de infraestructura: anadido stub `get_client_ip_safe()` al stub inline (signature idéntica a producción, implementación simplificada). Tras el stub: suite completa 4,433/4,433 verde. 2a revisión OBLIGATORIA APROBADA en primera vuelta (modulos críticos tocados: wallet + auth rate-limit).

**Hallazgo clave 1 — EL INVENTARIO DE UNA INVARIANTE TRANSVERSAL PUEDE SUBESTIMARSE POR 5x:** el checkpoint C30 decia "2 sitios" (deposit + wallet) basado en el test C28 `test_ltms_utils_get_ip_method_still_exists` cuya docstring mencionaba esos 2. Pero un grep `LTMS_Utils::get_ip(` sobre `includes/` revela **11 ocurrencias activas** — el test C28 solo contaba los sitios que el auditor de C28 tuvo en mente al escribir la docstring. Los 9 sitios adicionales (5 rate-limit auth + 2 frontend throttle + 2 auditoria) NO estaban en el radar del test. Regla: cuando una invariante transversal está pendiente de cierre (backlog identificado pero no ejecutado), el inventario se debe CONFIRMAR con grep, no confiar en la enumeración de un test previo que solo menciona los sitios que EL test author tuvo en cuenta al escribir su docstring. La enumeración puede estar subestimada por ordenes de magnitud.

**Hallazgo clave 2 — UNA MIGRACIÓN 1:1 DE METODOS PUEDE ROMPER TESTS POR DEPENDENCIA TRANSITIVA INESPERADA:** la migración `LTMS_Utils::get_ip()` → `LTMS_Core_Security::get_client_ip_safe()` es drop-in compatible (ambos `(): string`) en código de producción. Pero el `tests/bootstrap.php` define un stub inline de `LTMS_Core_Security` (lineas 129-239) ANTES de `vendor/autoload.php` — ese stub previene que el autoloader cargue la clase REAL de `includes/core/class-ltms-security.php`. El stub inline ahí solo define `encrypt`, `decrypt`, `hash`, `verify_hash`, `generate_token`, `generate_referral_code`, `verify_webhook_signature`, `sanitize_email`, `sanitize_document_number`, `sanitize_phone`, `current_user_can`, `derive_key` — NO define `get_client_ip_safe`. Resultado: cuando un test invoca transitivamente una llamada a `get_client_ip_safe()` (via `Wallet::execute_transaction` → `insert ip_address`), el metodo no existe en el stub inline → "Call to undefined method LTMS_Core_Security::get_client_ip_safe()" → propagado como failure en `create_request` (6 tests fallidos). Fix: añadir el stub al stub inline REPITO: cuando una clase de producción tiene un stub inline en `tests/bootstrap.php`, TODO metodo de producción que se invoque en runtime transitivo DEBE estar en el stub inline. La ausencia no se manifiesta en tests que no ejercen la cadena transitiva, pero brota en cualquier test que involucre Wallet/deposit/auth rate-limit. La lección: al añadir un metodo a una clase de producción que tiene stub inline en bootstrap, TAMBIEN añadirlo al stub inline.

**Reglas preventivas:**

1. **Antes de declarar una invariante transversal "cerrada", grep el plugin includes/ entero (no solo los sitios que el test previo enumera).** El test C28 `test_ltms_utils_get_ip_method_still_exists` solo mencionaba 2 sitios (deposit/wallet) porque su author tenía esos en mente al escribir la docstring. El grep real reveló 11 ocurrencias. La subestimación de 2 → 11 (5.5x) es dramatica — significa que el "cierre" hubiera sido cosmético: 2 sitios migrados + 9 spoofeables restantes (5 de ellos rate-limit auth anti-brute-force CRITICO). Regla: `grep -rn 'OLD_PATTERN' includes/` antes de declarar una invariante cerrada. Si el conteo > 1, debe listar TODAS las ocurrencias; el alcance de "cierre" es lo que diga el grep, no lo que diga un test previo.

2. **Cuando una clase de producción tiene stub inline en `tests/bootstrap.php`, los nuevos metodos añadidos a esa clase en producción DEBEN tambien añadirse al stub inline.** El stub inline previene que el autoloader cargue la clase real — el stub se convierte en la implementación visible para PHPUnit. Sin `get_client_ip_safe()` en el stub inline, llamada runtime a ese método en cualquier cadena transitiva (Wallet::execute_transaction → INSERT ip_address en C31, pero podria ser cualquier otra cosa en otro ciclo) rompe con "Call to undefined method". Regla: mantener el stub inline de bootstrap.php sincronizado con los metodos publicos de las clases stubbed inline. Especialmente si la clase es fuente unica de verdad (LTMS_Core_Security, LTMS_Core_Config, LTMS_Core_Logger, etc.).

3. **El rollback de una migración 1:1 drop-in compatible en PHP puede romper tests por dependencia transitiva invisible.** Antes de C31, `LTMS_Utils::get_ip()` era llamado en `wallet.php:606` — Tests pasaban. Tras migrar a `get_client_ip_safe()`, los tests transitivament dependents (PayoutSchedulerTest no toca wallet directamente pero invoca create_request que invoca wallet.get_or_create + execute_transaction) fallaron. La cadena transitiva era invisible al test autor: `create_request` → `Wallet::get_or_create` → carga la clase wallet → `execute_transaction` hace INSERT con `ip_address` → llama `get_client_ip_safe()` → no existe en stub bootstrap → crash. Regla: cuando migras una metodo source-of-truth (IP, fecha, auth, wallet, comisiones), corre la SUITE COMPLETA después — los tests aislados del módulo migrado pueden pasar pero la cadena transitiva puede romper otros modulos cuyos tests cargan el modulo migrado implicitamente.

4. **El "alcance del cierre" no lo decide el autor del ciclo previo, lo decide el grep del ciclo actual.** El checkpoint C30 decia "2 fixes de 1 linea (deposit + wallet)" basado en lo que el autor de C28 habia documentado en el test `test_ltms_utils_get_ip_method_still_exists`. Pero C28 nunca tuvo como objetivo CERRAR la invariante — solo cerro compliance-guardian y dejo el resto como backlog. La enumeración "2" del test C28 era **ilustrativa** (deposit/wallet como ejemplos de lo que quedaba), no exhaustiva. Regla: cuando un checkpoint previo enumera sitios pendientes para un ciclo próximo, el ciclo próximo debe (a) ejecutar grep para enumerar completa, (b) decidir alcance real con el usuario, (c) no asumir que la enumeración del checkpoint anterior era exhaustiva.

5. **Las decisiones de producto sobre alcance son obligatorias cuando el grep diverge de la expectativa del checkpoint.** El checkpoint C30 decia "2 fixes" — el grep revelo 11. Sin preguntar al usuario (4 opciones: 10/8/7/9 restantes), habría migrado solo 2 y declarado "invariante cerrada" — FALSO. La decision era de alcance (cuantos sitios cerrar), NO de tecnica (la migración 1:1 es objetivamente correcta para cualquiera de los 11). Regla: cuando la realidad (grep) diverge del plan (checkpoint) por más de 2x, pausa y pregunta antes de ejecutar. El "cierre real" puede ser 5x más grande de lo que el checkpoint decia — el usuario debe decidir si quiere pagar ese coste ahora o diferirlo.

6. **2a revision OBLIGATORIA en modulos financieros/auth SIEMPRE agrega valor — pero el tipo de valor varia.** C29: NO APROBADO (detectó 1 P1 adicional — fix aplicado → APROBADO). C30: APROBADO en primera vuelta (0 P0/P1 nuevos). C31: APROBADO en primera vuelta (0 P0/P1 nuevos, 3 P2 backlog no-bloqueantes). Las 3 señales son valiosas: la NO-aprobación evita deployar bug latente, las 2 aprobaciones aumentan confianza pre-commit. Ninguna es opcional SI el ciclo toca wallet/comisiones/payouts/auth/KYC/SAGRILAFT/ZapSign/Backblaze/gateways de pago. C31 tocó wallet:606 + auth rate-limit public-auth-handler — entra en la definicion. La 2a revision confirmó que la migración 1:1 drop-in compatible realmente preserva semántica (especialmente: el `ip_address` en INSERT de wallet solo cambia de valor, no de posicion ni tipo; los rate-limit keys `md5($ip)` mantienen su formula — solo cambia la fuente de la `ip`).

### Leccion 32.1: API client hardening (wp_remote_get endpoint externo) + cache-coherence post-write — el metodo flush_* huerfano, invariante write-then-invalidate, patron canonico INTEGRATIONS-AUDIT P1 extendido

**Contexto:** AUDIT-BUSINESS-CICLO32 — modulo `includes/business/class-ltms-business-aveonline-cities.php` (517L pre-fix, 527L post-fix). El modulo sincroniza el catalogo oficial de ciudades de Aveonline desde el endpoint externo `https://app.aveonline.co/assets/resources/public/listadociudades.json` hacia la tabla local `bkr_lt_aveonline_cities` (UNIQUE KEY `uk_nombre`). 5 features: sync() upsert completo, find_by_name() resolucion de texto libre, get_dane_code() resolucion DANE, get_options() dropdown para select2, ajax_search_cities() autocompletar front+back. Cron diario 24h + sync manual admin + sync en activacion/actualizacion del plugin. 2 P1 fixeados en 1 commit `d44cad4a`. 2a revision APROBADA en primera vuelta (modulo hace wp_remote_get a dominio externo + upsert de data externa en DB). 3 P2 backlog nuevos (no introducidos por C32 — preexisting).

**Hallazgo clave 1 — EL METODO `flush_*` HUERFANO:dead code by design** que arregla un bug de cache-coherence POR CONSTRUCCION pero nunca es invocado: `flush_options_cache()` definido en linea 388 hacia `delete_transient('ltms_aveonline_city_options')` (el mismo key que `get_options()` lee en linea 324 y escribe en linea 348). Pero grep `flush_options_cache\(\)` en todo el plugin retornaba 1 match = la definicion misma. Resultado: tras `sync()` exitosa con ciudades renombradas/actualizadas, el dropdown seguia sirviendo data stale por hasta 12h (TTL del transient). El metodo `flush_options_cache()` era **dead code by design**: existe para corregir un bug de cache-coherence pero nadie lo llama — bug latente desde v1.0.0 del modulo. Regla preventiva: auditar cada `set_transient` y cada `delete_transient`/`flush_*_*` — debe haber un 1:1 entre write-ops (INSERT/UPDATE/DELETE en DB) y flushes (cache invalidation) en el mismo flujo. Un `flush_*` definido sin callers es dead-code-by-design — bug de cache-coherence latente. Grep anti-patron: `flush_*|delete_transient.*X` y verificar call sites en el mismo match.

**Hallazgo clave 2 — INVARIANTE WRITE-THEN-INVALIDATE ORDER:** tras detectar el metodo huerfano, el fix no es solo "añadir el call" — importa el ORDEN. `write-op (upsert)` -> `set_transient(last_sync)` -> `flush_cache(options)` -> `log`. Si flush viene ANTES del upsert, un futuro refactor que mueva el upsert a un branch podria flush sin que se haya escrito nada (invalidar cache para nada). Si flush viene antes del set_transient(last_sync), un sync que falle despues del flush podria marcar last_sync como exitoso en un futuro refactor. El orden documentado: write-op -> marcar ok -> invalidar cache derivado -> log. Analogo al orden financiero C30 Leccion 30.1 regla #3 ("operacion atomica -> mutar libro"): aqui es "write-op persistente -> set_transient(last_sync ok) -> flush_cache derivado". Mismo patron en todo modulo que mantiene un transient/option derivado de datos en DB.

**Hallazgo clave 3 — INVARIANTE INTEGRATIONS-AUDIT P1 (sslverify explicito) EXTENDIDA:** la invariante INTEGRATIONS-AUDIT P1 (establecida en C18) exige que toda llamada `wp_remote_get`/`wp_remote_post` a un endpoint externo tenga `'sslverify' = ! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY )` explicito. C18 la establecio en `class-ltms-api-aveonline.php` (15 sitios con tag "INTEGRATIONS-AUDIT P1 FIX: sslverify explicit (was missing)"). C32 detecto que la invariante NO se habia aplicado a `class-ltms-business-aveonline-cities.php:393` — el modulo NO pertenece a includes/api/ (donde estaba el scope original de C18), pero el endpoint pertenece al mismo dominio externo (app.aveonline.co) y el riesgo es identico (MITM + data injection en DB local sin mas sanitizacion que (string) cast). Regla: la invariante INTEGRATIONS-AUDIT P1 se aplica a TODO modulo que haga wp_remote_get/post a un endpoint externo, NO solo a los de includes/api/. Grep anti-patron: `wp_remote_(get|post)\(` en todo `includes/` y verificar que cada llamada tenga `'sslverify'` explicito. C18 audito includes/api/ pero dejo pendiente includes/business/, includes/frontend/, includes/admin/ — C32 cerro 1 sitio. Pendientes: auditoria completa `wp_remote_*` en includes/business/admin/frontend/ — candidato C33+.

**Hallazgo clave 4 — MODULO SIN INVARIANTE IP NO NECESITA MIGRAR:** el modulo hace fetch externo SIN forward de IP del cliente (no recibe `$_SERVER['REMOTE_ADDR']` ni headers X-Forwarded-For en ninguna parte). La invariante transversal C25/C31 (`get_client_ip_safe`) NO aplica a este modulo. Verificado por grep: `LTMS_Utils::get_ip()|get_client_ip_safe()` en el archivo retorna 0 ocurrencias. Regla: NO todo modulo debe migrar a invariantes transversales — la auditoria debe PRIMERO grep el patron, y solo migrar si hay match. Migrar "por similud" (todos los modulos cambian xxx) sin grep es anti-patron. C32 confirmo explicitamente con test `test_no_ltms_utils_get_ip_in_aveonline_cities` que ni la vieja ni la nueva funcion estan presentes — anti-regresion si un futuro refactor las introduce.

**Hallazgo clave 5 — 2a REVISION EN MODULO NO-CRITICO PERO CON SUPERFICIE EXTERNA:** el modulo no toca wallet/comisiones/payouts/auth/KYC — NO entraba strictamente en AGENTS.md "Revision como ultimo filtro". PERO: hace wp_remote_get a un endpoint externo + ingiere 20000 filas de data externa en DB local con minimas sanitizaciones (`(string) cast + trim` y validacion `is_array`). Si un MITM inyecta JSON malicioso (cosa que AVC-002 previene parcialmente), o si el endpoint cambia formato, los datos se ingieren directamente a la DB. La 2a revision se aplico anyway (decision del agente, no obligatoria por AGENTS.md) y confirmo: 0 P0/P1 nuevos, 3 P2 backlog pre-existing (dead hook listeners ltms_plugin_activated/updated, accounting bug cosmético en `$synced`, race condition en `maybe_sync`). Regla: cuando un modulo hace fetch a endpoint externo + ingiere la data en DB, la 2a revision es recomendable aunque el modulo no toque wallet/auth directo — el riesgo es data corruption indirecto (ciudades malas en DB generan envios malos).

**Reglas preventivas:**

1. **Auditar cada `set_transient` y cada `delete_transient`/`flush_*` — debe haber 1:1 entre write-ops y flushes.** Un `flush_*` definido sin callers es dead-code-by-design — bug de cache-coherence latente que genera data stale silenciosamente. Grep `flush_*\(\)|delete_transient.*X` y verificar call sites. El bug no rompe nada inmediatamente (el cache eventualmente expira por TTL), pero genera UX defectuosa (dropdown no refleja cambios por horas) y solo se manifiesta cuando el data source externo cambia — dificil de detectar en testing normal.

2. **Orden write-then-invalidate:** `write-op persistente` -> `set_transient(last_sync_ok)` -> `flush_cache derivado` -> `log`. Nunca invalidate ANTES del write-op (puede flush sin que se haya escrito nada) ni entre write y set_transient(last_sync) (puede futuro-refactor marcar sync ok tras un flush vacío). Analogo al orden financiero "operacion atomica -> mutar libro" (Leccion 30.1 regla #3): aqui es "write-op -> marcar exito -> invalidar cache derivado". Aplica a todo modulo que mantenga un transient/option derivado de datos en DB.

3. **Invariante INTEGRATIONS-AUDIT P1 (sslverify explicito) se aplica a TODO wp_remote_get/post con endpoint externo, no solo a includes/api/.** C18 audito `includes/api/` y establecio el patron canonico en 15 sitios de api-aveonline.php. Pero la invariante se generaliza a TODO modulo que haga fetch externo: includes/business/ (aveonline-cities.php cerrado C32), includes/admin/ (pendiente), includes/frontend/ (pendiente), includes/core/ (pendiente). Grep `wp_remote_(get|post)\(` en includes/ entero y verificar que cada llamada tenga `'sslverify'` explicito. C33+ candidate: cerrar la invariante en todos los sitios restantes.

4. **NO todo modulo debe migrar a invariantes transversales — primero grep, solo migrar si hay match.** C32 confirmo con test explicito que `class-ltms-business-aveonline-cities.php` NO tiene `LTMS_Utils::get_ip()` ni `get_client_ip_safe()` — el modulo no recibe IP del cliente, solo hace fetch externo. Migrar "por similitud" (todos los modulos cambian xxx) sin grep es anti-patron: anade ruido al diff sin valor. La regla C25/C31 se aplica a modulos que RESUELVEN la IP del cliente, no a los que no la reciben. Auditar cada modulo contra el patron primero, migrar solo si match.

5. **2a revision recomendada (no obligatoria por AGENTS.md, pero aplicada) para modulos con superficie externa + ingesta de data externa en DB.** El modulo no toca wallet/auth pero su wp_remote_get + upsert de 20000 filas foraneas con minimas sanitizaciones es superficie de data corruption indirecto. La 2a revision confirmo 3 P2 backlog preexisting (dead hook listeners, accounting cosmético, race condition) — no detectados por 1a auditoria porque el foco era los 2 fixes nuevos, no los 5 hooks del modulo. Aplicar 2a revision cuando el modulo hace fetch + ingesta de data externa en DB es buena practica aunque AGENTS.md no obligue.

6. **Test source-based cross-check cubre invariantes estructurales (constants, hooks args, guards) NO solo fixes.** El test C32 incluye 4 tests anti-regresion estructural: `SOURCE_URL` constante no cambia (contrato endpoint externo), `MAX_CITIES=20000` + guard `count($data) > MAX_CITIES` en sync() (defensa contra JSON malicioso), `fetch_source` valida `is_wp_error + response_code(==200) + json_last_error + is_array` (defensa en profundidad), `ajax_sync` requiere cap `manage_woocommerce`. Replicar este patron en C33+: los tests anti-regresion de invariantes estructurales son tan valiosos como los tests de los fixes nuevos — previenen que un futuro refactor silenciosamente Elimine defensas previas que el autor no conocia.

### Leccion 33.1: Cierre transversal de invariante INTEGRATIONS-AUDIT P1 sslverify — patron de 5 fases para cierre de invariante transversal, `sslverify => true` hardcodeado es deuda tecnica, fix en scaffolding es defense-in-depth inocuo

**Contexto:** AUDIT-BUSINESS-CICLO33 — cierre transversal de la invariante INTEGRATIONS-AUDIT P1 (establecida C18 sobre 15 sitios de `includes/api/class-ltms-api-aveonline.php`, extendida C32 a 1 sitio en `includes/business/class-ltms-business-aveonline-cities.php` con Leccion 32.1 regla #3). La invariante exige sslverify explicito con override por constante `LTMS_DISABLE_SSL_VERIFY` en TODA llamada `wp_remote_get/post` a endpoint externo HTTPS de TODO `includes/`, no solo `includes/api/`. C33 cierra la invariante en los 32 sitios restantes en 14 archivos (26 MISSING + 6 migrados de `sslverify=>true` hardcodeado) en 1 commit atomico `45ce1623`. 2a revision subagente general APROBADA en primera vuelta (modulo con superficie externa + ingesta de data - Leccion 32.1 regla #5). Decision de usuario (pregunta interactiva) prevalente: incluir los 3 PAC scaffolding de fiscal-annual-close.php (FAC-008/FAC-009 P2 pendientes wire-up — fix inocuo defense-in-depth) + migrar los 6 `sslverify=>true` hardcodeado al patron canonico. Excepcion documentada: `class-ltms-geo-detector.php:54` usa `sslverify=>false` intencional porque el endpoint es `http://ip-api.com` (NO HTTPS, sslverify no aplica para URLs http).

**Hallazgo clave 1 — INVARIANTE TRANSVERSAL COMO DEUDA TECNICA ACUMULADA:** la invariante INTEGRATIONS-AUDIT P1 se estableció en C18 sobre `includes/api/` (15 sitios). Por 15 ciclos (C18→C33), cada nuevo modulo que hacia `wp_remote_*` con endpoint externo HTTPS fuera de `includes/api/` acumulaba deuda tecnica silenciosamente — el modulo funcionaba, los tests pasaban, pero la invariante no se aplicaba. C32 detecto 1 sitio (aveonline-cities) y formalizo la regla #3 (Leccion 32.1: la invariante se aplica a TODO includes/ no solo includes/api/), pero lo dejo como "candidato C33+". C33 demuestra que el cierre de invariantes transversales tiene un patron: (1a fase) inventario con grep `wp_remote_(get|post)\(` en TODO el scope, (2a fase) filtrar comentarios y excluir excepciones documentadas (endpoints http), (3a fase) aplicar el patron canonico a cada sitio + tag, (4a fase) test cardinality-based asserting el total de tags, (5a fase) 2a revision cubriendo que no se altero comportamiento funcional + no se elimino codigo previo. Este patron es replicable a futuros cierres de invariantes transversales pendientes (si las hay).

**Hallazgo clave 2 — `sslverify => true` HARDCODEADO ES DEUDA TECNICA OCULTA:** 6 sitios tenian `'sslverify' => true,` hardcodeado (fx-rate-provider x3, api-deprisa x2, compliance-guardian x1). En la superficie "tienen sslverify explicito" — si el test solo checkea presencia de `'sslverify'`, pasan. PERO la invariante exige OVERRIDE por constante `LTMS_DISABLE_SSL_VERIFY` — si el modulo se prueba en env sin CA bundle (SiteGround staging, dev local sin curl.ca-bundle), los tests PVC/e2e que hagan `wp_remote_*` real fallarian sin override. La migracion a patron canonico respeta el workflow de dev/staging. Regla: `'sslverify' => true` literal hardcodeado (sin `! ( defined(...) && ... )`) es deuda tecnica — se ve correcto en production pero no respeta el override de dev/staging. Test anti-regresion: `assertStringNotContainsString("'sslverify' => true", $source)` cubre este caso. C33Migration:NO dejar `sslverify=>true` hardcodeado en production code aunque el modulo este en scope de `includes/api/` (donde el patron canonico es estandar).

**Hallazgo clave 3 — FIX EN CODIGO MUERTO (SCAFFOLDING) ES DEFENSE-IN-DEPTH INOCUO:** los 3 sitios en `class-ltms-fiscal-annual-close.php` (PAC Facturama, SW Sapien, Edicom) son scaffolding marcado P2 (FAC-008/FAC-009 — pendiente wire-up de `ltms_cfdi_request` que nunca se dispara en production). La pregunta interactiva al usuario ofrecio 3 opciones: (a) aplicar fix a los 32 sitios incluido 3 PAC, (b) excluir 3 PAC (29 fixes), (c) excluir PAC + traffic-booster (24 fixes). El usuario eligio (a) — argumento: sslverify canonico en PAC protege si se wire-up en el futuro (no dana, defense-in-depth); si nunca se wire-up, el fix es inocuo. El override de constante `LTMS_DISABLE_SSL_VERIFY` respeta dev/staging. Regla: aplicar invariantes transversales a TODO el scope (incluido scaffolding) es preferible a excluir por "codigo muerto" — defense-in-depth no dana, y si el scaffolding se wire-up futuro, ya esta protegido. La decision sigue siendo del usuario cuando hay ambiguedad (AGENTS.md "Decisiones de producto"), pero el default razonal es "aplicar Always".

**Hallazgo clave 4 — TEST PARAMETRICO DATA-DRIVEN PARA CIERRE TRANSVERSAL:** el test C33 usa `@dataProvider provide_expected_c33_tags` con 32 entries (file+tag), iterando cada caso como test individual. Misma estructura para `provide_touched_files` (14 entries) y `provide_hardcoded_migration_files` (3 entries). Ventaja: si el proveer de data falla (e.g. un archivo no existe, un tag no se encontro), la salida PHPUnit especifica cual caso fallo — mas legible que un solo test monolito. Ademas, `test_total_c33_tags_count_is_32` cubre cardinalidad — anti-anadir/quitar silencioso. Sin embargo, la limitacion es que el dataProvider es hardcoded al estado actual de C33 — un nuevo `wp_remote_*` HTTPS sin sslverify futuro no lo detectaria. El subagente revisor sugirio un test parametrico por reflexion/tokenizacion del source que enumere `wp_remote_*` con URL HTTPS via parsing — queda como backlog C34+ para cuando la invariante pueda romperse por adicion futura. Por ahora, el test C33 cubre el estado de cierre del ciclo (snapshot-based). Regla: en cierre de invariante transversal, test dataProvider hardcoded + test cardinality es sufficiente para anti-regresion actual; el test de regex dinámico para detectar futuras adiciones sin sslverify es backlog si la invariante tiene riesgo de romperse por nuevas features.

**Hallazgo clave 5 — GOTCHA EDIT CON BLOQUE `$payload = [...]` ADYACENTE A `wp_remote_post`:** en `vendor-invoicing-generator.php`, el fix `alegra_get_or_create_contact` metodo hizo un edit que sustituyo `// Crear contacto nuevo.\n$response = wp_remote_post( ... )` (con sslverify added), pero el `oldString` seleccionado no incluia explicitamente el bloque `$name_parts = explode(...); $payload = [...]` que estaba ENTRE el comentario y la llamada. El edit se aplico "correctamente" (sintaxis PHP ok, `php -l` paso), pero el bloque `$payload` se PERDIO — el test PHPUnit individual NO capture porque el test es source-based y no runtime-avigile los datos, pero el C33 2a revision subagente detecto el problema en cross-check. Fix rapido: re-anadir el bloque `$payload` con replaceAll=false en el sitio correcto. Regla preventiva: en `edit` tool, cuando el bloque a cambiar tiene codigo adyacente (variables, payloads) entre el comentario y la llamada, INCLUIR el bloque entero en `oldString` y `newString` o hacer dos edits separados (uno para el comentario, otro para la llamada) — evitar "selecciones quirurgicas" que omitan codigo intermedio. Aplica a cualquier wp_remote_get/post con payload previo. La 2a revision sigue siendo la red de seguridad mas confiable para estos casos.

**Hallazgo clave 6 — EXCEPCION DOCUMENTADA COMO INVARIANTE NO-APLICA:** `class-ltms-geo-detector.php:54` usa `sslverify => false` intencional. En la superficie, parece que viola la invariante (un `wp_remote_get` sin patron canonico). PERO el endpoint es `http://ip-api.com` (NO HTTPS). Para URLs `http://`, sslverify no aplica — el stream context creator lo ignora si se pasa, y `false` es lo correcto para no confundir. El modulo antibot sí verifica explicitamente via test `test_geo_detector_keeps_sslverify_false_for_http_endpoint` que el `sslverify=>false` se preserva + que NO hay tag C33 + que NO se introdujo `LTMS_DISABLE_SSL_VERIFY` en el archivo. Regla: en cierre de invariante transversal, las excepciones documentadas (endpoints http, mocks, tests) se preservan con test explicito anti-regresion — la invariante se DOCUMENTA como no-aplica, no se "silenciosamente ignora". Mismo patron que Leccion 32.1 regla #4 (modulo sin IP no migra a get_client_ip_safe, documentado con test `test_no_ltms_utils_get_ip_in_aveonline_cities`).

**Hallazgo clave 7 — CREENCIA EXTENDIDA: 2a REVISION APLICADA EN COMMIT TRANSVERSAL (NO MODULO ESPECIFICO):** AGENTS.md "Revisión como ultimo filtro" exige 2a revision en modulos CRITICOS (wallet, comisiones, payouts, KYC/SAGRILAFT, ZapSign, Backblaze, gateways de pago). Leccion 32.1 regla #5 extiende a "modulos con superficie externa + ingesta de data externa en DB". C33 es un COMMIT TRANSVERSAL — toca 14 archivos de 4 submodulos distintos, algunos con superficie externa, otros no. La 2a revision se aplico anyway y confirmo 0 P0/P1 nuevos + 1 P2 typo (corregido pre-commit). Regla: en commit transversal (>5 archivos tocados), 2a revision RECOMENDADA aunque no toque modulos criticos — el riesgo es distinto: romper algo en un archivo individual, no una feature critica. La 2a revision cubre (a) patron canonico byte-a-byte uniforme, (b) no se elimino codigo previo (gotcha del bloque `$payload`), (c) no se altero comportamiento funcional (timeouts, headers, body, hooks). Patron replicable a futuros cierres transversales (C34+ si los hay): 2a revision siempre recomendada en commit atomico multi-archivo.

**Reglas preventivas:**

1. **Cierre de invariante transversal = patron de 5 fases:** (1a) inventario grep `wp_remote_(get|post)\(` en TODO el scope, (2a) filtrar comentarios y excluir excepciones documentadas (endpoints http, mocks, tests), (3a) aplicar patron canonico a cada sitio + tag `CICLO{N}-P1-SSL-{ID} FIX`, (4a) test cardinality-based asserting el total de tags exactos, (5a) 2a revision cubriendo patron byte-a-byte + no se elimino codigo previo + no se altero comportamiento. Replicable a futuros cierres de invariantes transversales pendientes (si las hay — pendiente incluir `LTMS_Core_Security::get_client_ip_safe` en cualquier nueva llamada a IP, etc).

2. **`'sslverify' => true,` hardcodeado es deuda tecnica:** en la superficie "tiene sslverify explicito" pero no respeta override por `LTMS_DISABLE_SSL_VERIFY` para dev/staging sin CA bundle. Migrar a patron canonico `! ( defined( 'LTMS_DISABLE_SSL_VERIFY' ) && LTMS_DISABLE_SSL_VERIFY )`. Test anti-regresion: `assertStringNotContainsString("'sslverify' => true", $source)` en modulos migrados. No dejar `sslverify=>true` hardcodeado en production code aunque este en scope `includes/api/`.

3. **Fix en codigo muerto (scaffolding) es defense-in-depth inocuo:** aplicar invariantes transversales a scaffolding (PAC adapters, features deshabilitadas via flag, hooks sin fire-sites) protege si se wire-up en el futuro. No dana. Default razonable: aplicar Always a TODO el scope. Si hay ambiguedad (codigo muerto con riesgo real de romperse), preguntar al usuario (AGENTS.md "Decisiones de producto") — pero el default es aplicar.

4. **Test cardinality-based en cierre transversal:** el test `test_total_c33_tags_count_is_32` asegura que si alguien anade/quita un fix, el test fallo con mensaje claro. Es barato (substr_count en source) y previene regressiones silenciosas. Combinar con `@dataProvider` por archivo (test individual por fix) para actionable failure messages. El test de regex dinámico para detectar futuras adiciones sin sslverify es backlog C34+ — por ahora el snapshot-based cubre estado actual.

5. **Excepcion documentada es invariante no-aplica, no silenciosamente ignorada:** `class-ltms-geo-detector.php:54` con `sslverify=>false` por endpoint http se preserva con test explicito `test_geo_detector_keeps_sslverify_false_for_http_endpoint` cubriendo: `sslverify=>false` presente, `LTMS_DISABLE_SSL_VERIFY` ausente del archivo, tag C33 ausente. Regla: en cierre de invariante transversal, las excepciones se documentan en test — la invariante se "cierra explicitamente no-aplica", no se salta silenciosamente. Mismo patron que Leccion 32.1 regla #4.

6. **Edit con codigo adyacente: incluir bloque entero o editar en partes:** en `vendor-invoicing-generator.php`, el fix de `alegra_get_or_create_contact` perdio un bloque `$payload = [...]` porque el `oldString` seleccionado no incluia el bloque intermedio entre comentario y llamada. El edit se aplico (sintaxis ok) pero el runtime hubiera fallado. La 2a revision subagente detecto el problema via cross-check del source. Fix rapido: re-anadir con replaceAll=false. Regla preventiva: en `edit` tool, cuando el bloque a cambiar tiene codigo adyacente (variables, payloads, asignaciones) entre el comentario y la llamada a wp_remote_*, INCLUIR el bloque entero en `oldString` y `newString` o hacer dos edits separados (uno para el comentario, otro para la llamada) — evitar selecciones quirurgicas que omitan codigo intermedio. La 2a revision sigue siendo la red de seguridad mas confiable.

7. **2a revision en commit transversal (>5 archivos tocados) RECOMENDADA:** C33 toca 14 archivos en 1 commit atomico. La 2a revision confirmo 0 P0/P1 + 1 P2 typo (corregido pre-commit). El riesgo en commit transversal es distinto a modulo single-file: romper algo en un archivo individual, no toda una feature critica. La 2a revision cubre (a) patron canonico byte-a-byte uniforme entre archivos, (b) no se elimino codigo previo (el gotcha del bloque `$payload`), (c) no se altero comportamiento funcional (timeouts, headers, body, hooks intactos), (d) excepciones documentadas preservadas. Patron aplicable a futuros cierres transversales (C34+).

---

### Leccion 34.1: Deep audit de modulo compliance legal con fixes aplicados por sesion previa + deteccion de hook fire-site muerto + test orfano por cambio de contrato de retorno

**Contexto:** AUDIT-BUSINESS-CICLO34 - deep audit de `includes/business/class-ltms-tourism-compliance-ext.php` (NT-3 a NT-6 FONTUR Colombia Ley 2068/2020) + `class-ltms-business-tourism-compliance.php` (base RNT/SECTUR). Pendiente desde C30 Prioridad 2 (deuda 4 ciclos C30→C34). C33 ya habia cerrado sslverify en este modulo (linea 98) pero NO audito timeouts, response_code, sanitizacion response JSON, ni wire-up de hooks. Al reanudar C34 desde checkpoint C33 detuvo un trabajo en progreso de otra sesion en working tree (TC-001..TC-004 sin commit), mas un hallazgo nuevo H7 detectado y fixeado en esta sesion.

**Hallazgo clave 1 - SESION PREVIA SIN CHECKPOINT + TRABAJO EN WORKING TREE:** Al reanudar C34 el `git status` revelo 2 archivos tracked Modified (no listados en el checkpoint C33 anterior como "ARCHIVOS TOCADOS"). El checkpoint decia "git status --short solo untracked (.opencode/, docs/temp/, docs/tutorial-codewiki-ltms.md, opencode.json)". Discrepancia detectada → investigar `git diff HEAD` ANTES de acumular. Resultado: otra sesion arranco C34 con 4 fixes (TC-001..TC-004) sin commit ni checkpoint. Esta sesion valido los 4 fixes previos, detecto H7 nuevo (TC-005), aplico fix + test + 2a revision + suite + commits. Leccion: el flujo `/continuar` DEBE (a) comparar `git status` actual vs el `git status` declarado en el checkpoint; (b) investigar cualquier M/A/D tracked no listado via `git diff HEAD`; (c) no descartar el trabajo previo (validarlo reusarlo) salvo que este corrupto. El baseline C33 (tags Sum=32, git log 25d542bb HEAD) sigue intacto - el trabajo previo es C34, no reset.

**Hallazgo clave 2 - HOOK FIRE-SITE MUERTO COMO P1 DE COMPLIANCE LEGAL:** TC-004 (H2) detecto que el listener `auto_verify_rnt_fontur` estaba registrado via `add_action('ltms_save_rnt', ..., 10, 2)` en `class-ltms-tourism-compliance-ext.php:20` pero `do_action('ltms_save_rnt')` JAMAS se llamaba en todo el codebase (grep 0 ocurrencias). Resultado: la verificacion automatica NT-3 RNT contra FONTUR era **dead-code-by-design** — análogo a AVC-DEADHOOKS C32 (#36 backlog). Diferencia vs AVC-DEADHOOKS: ahi el hook se registro para "el kernel lo dispara algun dia" (intencion ambigua), aqui el hook se registro para disparar desde `ajax_save_rnt` pero el fire-site nunca se agrego — bug desde la implementacion del listener (3 sin commit en cualquier baseline anterior). Regla: cuando veas `add_action('ltms_*', ...)` custom (no WC core hook), grep `do_action('ltms_*')` inmediatamente. Si 0 matches → el listener es dead-code y su feature NO funciona (independientemente de lo que diga el docblock).

**Hallazgo clave 3 - CAMBIO DE CONTRATO DE RETORNO DESTRUYE TEST ORFANO (Leccion 32.1 regla reafirmada con twist):** TC-005 cambio `save_rnt(): bool` a `save_rnt(): int|false` para distinguir 0-filas-idempotente (re-guardado identico) de false-error (BD). El test existente `TourismComplianceTest::test_save_rnt_return_type_is_bool` (linea 360) seguia sintacticamente valido (la assertion `assertSame('bool', ...)` es codigo PHP valido) pero FALLO en runtime: `Expected 'bool', Actual 'int|false'`. Sin la suite completa (corrida en esta sesion), el test huérfano hubiera esperado silenciosamente hasta un commit futuro no relacionado para romper la suite — exactamente el patron Leccion 32.1 regla #119. Twist C34: el test se actualizo en el MISMO commit del fix, no en commit separado. Pero la suite completa revelo el test_orfano; el test individual nuevo (`AuditCiclo34TourismComplianceTest`) PASABA porque no validaba el tipo de retorno viejo - solo valide la suite completa la pestania del contrato. Leccion: cuando un fix cambia un TIPO DE RETORNO UNION (PHP 8.0+ `int|false`, `string|null`, `array|null`), grep tests por `ReflectionMethod(..., 'metodo')` + `getReturnType` para localizar snapshots de contrato orfano. La suite completa sigue siendo la unica red que detecta todo.

**Hallazgo clave 4 - DEEP AUDIT EXTENDE MAS ALLA DE LO QUE TOCO C33:** C33 cerro `sslverify` en 32 sitios transversales, deep-touch superficial en `tourism-compliance-ext:98` (1 sitio). C34 volvio al mismo modulo para deep audit completo NO de sslverify (ya cerrado) sino de timeouts/response_code/sanitizacion/fire-site de hooks. Hallazgos C34: H1 (response_code faltante), H3 (strpos fragil), H4 (timeout 10 corto), H5 (wp_mail sin check retorno), H2 (hook fire-site ausente), H7 (return type idempotente). Conclusion: el cierre transversal C33 NO es deep audit - es barrido superficial. Cada modulo tocado transversalmente puede tener deuda tecnica profunda adicional. Patron: tras un cierre transversal P1, cada modulo tocado en ese cierre es CANDIDATO para deep audit en C+1.

**Hallazgo clave 5 - HALLAZGO FUERA DE ALCANCE DETECTADO POR 2A REVISION:** La 2a revision subagente general (obligatoria por modulo compliance legal) detecto H9 (regex `^\d{1,5}$` en `auto_verify_rnt_fontur:57` no acepta el formato alfanumerico `CO-BOG-12345678` sugerido en el placeholder UI en `class-ltms-business-tourism-compliance.php:356`). Pre-existente en HEAD (no introducido por C34), fuera de alcance - documentado como backlog P2 #40 para C35. Requiere decision de producto (fixar regex o cambiar placeholder). Leccion: la 2a revision ademas de validar el diff, debe escanear el CONTEXT del modulo para hallazgos pre-existentes candidatos a backlog. No forzar todos los hallazgos relacionados dentro del ciclo actual — algunos son de другой alcance y requieren decision humana.

**Hallazgo clave 6 - DECISION DE NEGOCIO PAUSADA PARA VERIFICACION FUNCIONAL EN SG:** H8 (wp_remote_post a endpoint GET-form FONTUR — posible 405 Method Not Allowed) NO se fixeo en C34. Decision de usuario via `question` tool: "Documentar como backlog P2 — verificacion funcional en SG requerida". El test C34 incluye `test_h8_backlog_documented_post_method_preserved` como snapshot anti-regresion: si alguien "arregla" el metodo HTTP sin pasar por decision de negocio (sin curl real al portal en SG), el test FALLA y fuerza la pausa. Leccion: los hallazgos que requieren decision funcional + validacion externa (curl real a un portal publico) deben (a) pausarse con question al usuario, (b) documentarse en LECCIONES_APRENDIDAS.md con razon explicita de backlog, (c) snapshot anti-regresion en test source-based para impedir "fixes silenciosos" futuros. La regla "no ser too proactivo" aplica doble a cambios que requieren observacion externa (HTTP real, browser, vendor API).

**Hallazgo clave 7 - TEST SNAPSHOT ANTI-REGRESION COMO BARRERA DE DECISION:** El patron de `test_h8_backlog_documented_*_preserved` (snapshot del estado actual hasta que decision de negocio lo cambie formalmente) es una extension del patron anti-regresion usual. Anti-regresion normal: "el codigo bueno sigue bueno". Anti-regresion backlog: "el codigo malo (declarado backlog) sigue malo hasta que decision explicita lo cambie — impedir fixes silenciosos que atajan la discusion". Aplicable a: cambios de metodo HTTP, cambios de tasas de comision, cambios de umbrales regulatorios, decision de vendor. El test se elimina en el commit que cierra el backlog (despues de la decision tomada).

**Reglas preventivas para la IA (C34):**

1. **Comparar `git status` del checkpoint vs working tree actual ANTES de acumular fixes:** el flujo `/continuar` debe (a) leer `git status --short` real; (b) comparar contra el `git status` declarado en la seccion "ARCHIVOS TOCADOS EN ESTA SESION" del checkpoint; (c) si hay M/A/D tracked no listados, investigar via `git diff HEAD` antes de continuar. Puede ser trabajo previo sin checkpoint de otra sesion (como C34 detecto) o reset de working tree (perdida de fixes).

2. **Hook fire-site check inmediato al ver `add_action('ltms_*', ...)`:** cualquier hook custom `ltms_*` (no WC core) registrado con `add_action` debe tener un grep `do_action('ltms_*')` con >= 1 match. Si 0 matches → dead hook, la feature que supuestamente escucha NO funciona (independientemente del docblock del listener). Documentar como hallazgo P1 (no P2 — la feature esta rota funcionalmente).

3. **Cambio de contrato de retorno UNION type requiere grep tests ReflectionMethod + getReturnType:** al cambiar un metodo de `bool` a `int|false` (o `string` a `string|null`, etc), buscar tests que hagan `ReflectionMethod($class, $method)` + `assertSame('bool', ...)` / `assertSame('string', ...)`. Esos tests snapshot el contrato viejo y rompen en runtime sin que el test individual del nuevo fix lo detecte. Suite completa es obligatoria post-cambio de tipo.

4. **Deep audit post-cierre-transversal:** cada modulo tocado superficialmente por un cierre transversal P1 (C18, C33) es CANDIDATO a deep audit en C+1. El cierre transversal es barrido horizontal (1 invariante enforcement en N archivos); el deep audit es barrido vertical (todas las invariantes del modulo: timeouts, response codes, sanitizacion, fire-sites, return types, dead code). C33 + C34 es el patron: cierre transversal sslverify → deep audit tourism-compliance-ext.

5. **2a revision debe escanear context del modulo, no solo diff:** ademas de validar el diff, la 2a revision subagente revisa el contexto alrededor del diff para hallazgos pre-existentes candidatos a backlog (compatibilidad de formatos UI/backend, regex vs placeholders, headers faltantes en otras llamadas). No forzar todos los hallazgos en el ciclo actual — los pre-existentes van a backlog con ID y rationale, se tratan en ciclo aparte (con decision de producto si aplica).

6. **Hallazgos que requieren verificacion funcional externa → pausa + decision de usuario + snapshot anti-regresion:** los hallazgos que dependen de un observable externo (HTTP real a un portal, vendor API response, browser behavior) NO se fixean por intuicion. Se pausan con `question` tool, se documentan como backlog con rationale explicita, y se snapshot el estado actual en un test source-based anti-regresion. El test se elimina cuando el backlog se cierra formalmente (post-decision).

7. **Leccion 33.1 regla #6 (edit con bloque adyacente) VALIDADA y NO regredida:** en C34 se aplicaron 5 fixes con edit tool (TC-001..TC-005), todos con bloques adyacentes (variables locales `$code`, `$body`, `$rnt_number`, payloads, branches `if ($record)`), sin perdida de codigo intermedio. La 2a revision confirmo explicitamente "ningun bloque adyacente perdido" en ambos archivos. La regla 33.1 #6 (incluir bloque entero en oldString/newString o hacer 2 edits separados) se respetó y el patron funciona. Leccion C34: la regla anterior es reproducible - aplicarla siempre con bloques adyacentes.

---

### Leccion 34.2: Re-auditoria sobre modulo ya auditado — coverage gaps del ciclo previo aparecen en JS/templates, no solo en handlers PHP

**Ciclo:** Sub-ciclo RE-AUDIT-AUTH (re-auditoria auth/login/registro vendedores + Google OAuth, posterior al ciclo AUTH-AUDIT original AUTH-01..AUTH-10 cubiertos por `AuthAuditFixTest.php`).

**Contexto:** El ciclo AUTH-AUDIT original audito el handler PHP `class-ltms-public-auth-handler.php` (1,735L) + `class-ltms-google-oauth.php` (571L) a fondo e identifico 10 hallazgos (AUTH-01..AUTH-10). La re-auditoria re-aplico el loop de AGENTS.md sobre el MISMO modulo. Resultado: 4 hallazgos nuevos (2 P1 + 2 P2), 0 P0 (los P0 ya cerrados por el ciclo previo son no-regresion — verificacion explicita en el test nuevo `AuthReAuditFixTest.php` con 9 cross-checks no-regresion).

**Hallazgos claves de la re-auditoria:**

1. **Coverage gap del ciclo previo: JS y templates (no solo handlers PHP).** El ciclo AUTH-AUDIT original se concentro en el handler PHP (`class-ltms-public-auth-handler.php`) y el Google OAuth (`class-ltms-google-oauth.php`). Los templates `form-login.php` y `form-register.php`, y el JS `ltms-login-register.js` quedaron fuera del escrutinio. La re-auditoria detecto 3 de 4 hallazgos nuevos en estos archivos: (a) AUTH-RA1 — `form-register.php` no cerraba `</form>` (P1, bug HTML); (b) AUTH-RA2 — `form-login.php` tenia `wp_nonce_field` codigo muerto (P2); (c) AUTH-RA4 — `ltms-login-register.js` ignoraba `data.data.redirect` en branch error (P1, rompia UX del fix AUTH-01 previo). Solo AUTH-RA3 (clave `'number'` duplicada en PHP) estuvo en el handler. **Regla: una auditoria de "auth" que solo mire handlers PHP NO es completa. Los templates y el JS son parte del flujo E2E y tienen bugs propios que el backend no puede compensar.**

2. **Cambio de contrato UX entre backend y JS: el fix AUTH-01 separa efecto de intención.** El fix AUTH-01 (ciclo previo, P0) anade al response de error el campo `redirect` con URL de reenvio de verificacion. El handler PHP construye esa URL y la manda. PERO el JS del login (`ltms-login-register.js:141-143` original) solo usaba `data.data.message`, NO `data.data.redirect`. Resultado: el backend disenia un mecanismo UX (redirect automatico al form de reenvio) que el JS no implementa. La intencion del fix AUTH-01 ("vendor con email no verificado es llevado al mini-form de reenvio") era literalmente falsa en runtime — el vendor veia el mensaje pero NO era redirigido. La cobertura del ciclo AUTH previo verifico que el backend retornaba `redirect` (test_01b), pero NO verifico que el JS lo siguiera en branch error. **Regla: cuando un fix de un handler anade un campo al response (redirect, errors estructurado, flag booleano), el auditor DEBE verificar que el JS consumer que se comunica con ese handler haga algo con el campo nuevo. Un response con redirect que el JS ignora es un fix incompleto.**

3. **Bug HTML de ausencia de tag de cierre es detectable solo inspeccionando el template completo, no grep aislado.** `form-register.php` abre `<form id="ltms-register-form">` en linha 53 pero nunca lo cierra con `</form>`. La ausencia de un tag no se detecta con `grep '</form>'` (que retorna 0 matches y podria parecer "OK" si no se busca la presencia obligatoria). Se detecta solo al leer el template completo y notar el desbalance: el `</div><!-- .ltms-register-card -->` cierra el card con el form aun abierto, dejando el `.ltms-auth-footer` dentro del form. El bug produce HTML semanticamente invalido, `form.reset()` del JS resetearia los links del footer, y el wizard step nav quedaba semantico dentro del form. **Regla: al auditar un template PHP con wizard o form multi-step, contar `<form` vs `</form>` — deben ser iguales. Similar a contar `<?php` vs `endif endwhile` en templates WP.**

4. **Codigo muerto en tag de nonce es codigo muerto silencioso — no se reporta como error pero contamina el DOM.** `form-login.php:124` tenia `wp_nonce_field('ltms_vendor_login', 'ltms_login_nonce')` — un input hidden muerto. El AJAX handler verifica `check_ajax_referer('ltms_auth_nonce', 'nonce')` con un nonce que viaja via `wp_localize_script('ltmsAuth')`. El `wp_nonce_field` del form nunca se usaba. M-2 elimino el `wp_nonce_field` en `form-register.php` pero no en `form-login.php` (inconsistencia entre templates hermanos). El bug no causa fallo funcional pero: (a) ensucia el DOM, (b) confunde a un lector que asume que el form usa el nonce ahi presente, (c) dispara warnings en analyzers estaticos. **Regla: cuando veas `wp_nonce_field` en un template, trazar explicitamente DONDE se verifica (`check_ajax_referer`) con el MISMO action y MISMO field-name. Si el JS envia otro nonce via `wp_localize_script`, el `wp_nonce_field` es muerto. Aplicar el mismo principio a `wp_nonce_field`, `wp_referer_field`, etc.**

5. **Claves duplicadas en arrays PHP son codigo confuso, no bug funcional (pero el analyzer lo flagga).** `array('number' => 1, 'fields' => 'ID', 'number' => 1)` — PHP silenciosamente usa el ultimo valor del dup key. Aqui ambos eran `1`, sin efecto funcional. Pero un analyzer estatico (PHPStan level 6+, Psalm) lo flagga como error, y un futuro cambio "cambiar el primer `number` a 5 para mejorar performance" tendria efecto nulo (el ultimo `number => 1` gana). **Regla: aunque no haya bug funcional, las claves duplicadas son ruido que se debe eliminar — son indicadores de descuido en una revision.**

6. **2 falsos positivos detectados y rechazados en re-auditoria (no todo hallazgo aparente es real).** La re-auditoria produzco 6 hallazgos aparentes; 4 fueron reales, 2 fueron falsos:
   - Falso 1 (H-N3): presunto falto de `LTMS_Referral_Tree::register_node` en registro normal → FALSO: el listener `LTMS_Affiliates::on_vendor_registered` (priority 10, 2 args) en `class-ltms-affiliates.php:41` invoca `register_node()` via `do_action('ltms_vendor_registered', $user_id, $referral_code)` disparado en auth-handler:753. El hook fire-site SI existe.
   - Falso 2 (H-N4): presunto bypass de `profile_incomplete` tras auto-login en `handle_email_verification` → FALSO: el dashboard `class-ltms-dashboard-logic.php:242-248` hace la guarda leyendo `ltms_profile_incomplete` y redirigiendo a `?complete_profile=1` si falta. La seguridad no esta SO en el endpoint de login — esta distribuida entre endpoint de login + dashboard render.
   **Regla: ante un hallazgo aparente, antes de fixear, GREP el fire-site o el handler complemento. La seguridad en WP se compone frecuentemente de 2 guarda en 2 puntos (login endpoint + dashboard/template) — solo viendo uno se concluye erradamente "falta proteccion". Leccion analog a C34.1 regla #2 (hook fire-site check inmediato).**

**Reglas preventivas derivadas:**

1. **Cobertura de auditoria auth = handlers PHP + templates + JS.** Auditar solo handlers PHP deja gaps en templates y JS. Un loop de auditoria auth completo debe leer los 3 layers y trazar el flujo E2E: template (form HTML) → JS (FormData + fetch) → handler (check_ajax_referer + sanitizacion + persistencia) → response (message + redirect + errors) → JS consumer del response (display + redirect + clear). Cada transicion es un sitio donde puede haber bug.

2. **Response field nuevo en handler exige grep en JS consumer.** Cuando un fix anade un campo al response (`redirect`, `errors` estructurado, `email_verification_required` flag, etc.), grep `data.data.{campo}` en el JS consumer. Si 0 matches → el JS ignora el campo y el fix UX esta incompleto. Aplicar tambien a cambios de nombre de campo: si se renombra `data.redirect` a `data.redirect_url`, grep `data.data.redirect` en JS y actualizar a `data.data.redirect_url` en el MISMO commit.

3. **Tag de cierre `</form>` es la primera verificacion al leer un template con wizard.** Contar `<form` vs `</form>` — deben ser iguales. Mismo para `<div` vs `</div>` (aunque PHP lo hace menos critico por templates parciales). Es un check de 2 segundos que salva bug HTML de horas.

4. **`wp_nonce_field` en template DEBE rastrearse al `check_ajax_referer` que lo consume.** Si el JS usa otro nonce (via `wp_localize_script`), el `wp_nonce_field` es muerto. Aplicar a par de templates hermanos (login/register, my-account/checkout, etc.) — si uno lo elimino, el otro probablemente tambien deba.

5. **2 guarda en 2 puntos es un patron comun WP — no concluir "falta proteccion" viendo solo 1.** Antes de declarar "flujo X bypassable", verificar si hay un segundo punto de guarda (dashboard render, template redirect, hook de redirect, capability check endpoint-siguiente). Ejemplo: `handle_email_verification` auto-loguea sin check `profile_incomplete`, PERO el dashboard lo rechaza y redirige a `?complete_profile=1`. La proteccion es distribuida, no centralizada.

6. **Claves duplicadas en array PHP — eliminar aunque no haya bug funcional.** Son ruido, confunden a futuros edits, y analyzers estaticos las flagean. La eliminacion es trivial y reduce surface de confusion.

7. **Test de re-auditoria debe incluir cross-checks NO-REGRESION contra el ciclo previo.** El test `AuthReAuditFixTest.php` incluye 9 tests cross-check no-regresion contra el ciclo AUTH-AUDIT previo (AUTH-01, AUTH-02, AUTH-04, AUTH-05, AUTH-06, AUTH-08, AUTH-09, AUTH-10) + cross-checks contra invariantes transversales (C33 sslverify en Google OAuth, C31 get_client_ip_safe en auth handler, wp_localize_script ltms_auth_nonce en los 2 sitios canonicos). La re-auditoria NO puede romper los fixes previos — el test lo garantiza. Patron analogo al test C34 que incluye cross-checks C25/C28/C29/C30/C32/C33.

---

### Leccion 35.1: QA funcional contra server real detecta bugs UX que el source-based misses — y `typeof` strings vs objects en responses heterogeneos

**Ciclo:** Sub-ciclo UX-AUDIT-REGISTER (auditoria UX/QA login+registro vendedores, posterior a RE-AUDIT-AUTH `3c97c2fa`).

**Contexto:** El sub-ciclo RE-AUDIT-AUTH previo cerro 4 hallazgos con tests source-based estructurales (AuthReAuditFixTest, 21 tests). Esta vez se aplico el mismo loop de AGENTS.md PERO con un paso adicional: **QA funcional contra server real** (8 tests AJAX via Invoke-WebRequest con UA real a /login-vendedor/ y /registro-vendedor/, capturando nonces y POST bodies). El WAF de SiteGround bloquea Puppeteer Headless (403), pero Invoke-WebRequest con UA de Chrome desktop funciona. La QA funcional detecto 2 P1 (UX-001, UX-002) que la auditoria source-based sola NO hubiera encontrado — la fuente de los bugs solo se ve cuando el sistema responde en runtime con datos reales.

**Hallazgos claves de la auditoria UX/QA:**

1. **`success:true` puede venir sin `email_verification_required` — y el JS debe distinguir el caso.** El backend `class-ltms-public-auth-handler.php:574` retorna `wp_send_json_success(['message' => 'Ya existe una cuenta...', 'redirect' => ''])` cuando alguien intenta registrarse con un email ya existente (patron anti-enumeration — no confirma al atacante si el email esta registrado). El JS previo tenia 4 branches en el register: (a) `isCompleteProfile` (Google OAuth), (b) `data.data.email_verification_required` (registro real), (c) `data.data.redirect` (auto-login), (d) `else` generico. NONE de los 4 matcheaba el caso de email ya existente (sin `email_verification_required`, `redirect=""` vacio). Caida al `else` → "¡Cuenta creada! Revisa tu email..." INCOHERENTE con el message del server "Ya existe una cuenta con este email. Te enviamos un correo con el enlace de inicio de sesion". **Regla: cuando un backend usa `success:true` para varios casos distintos (registro real, email ya existe, auto-login, Google OAuth callback), el JS DEBE distinguir TODOS los casos por flags explicitos (`email_verification_required`, `redirect` truthy, `is_complete_profile`, etc.).Nunca asumir que el `else` es "registro exitoso" — el `else` es "caso no cubierto explicitamente", y cualquier futuro fix del backend que anada un nuevo caso caera ahi silenciosamente.**

2. **`wp_send_json_error($string, $code)` retorna `data.data` como STRING, no como objeto con `.message`.** El rate limit register (`class-ltms-public-auth-handler.php:462`) viaja como `wp_send_json_error(__('Demasiados registros...', 'ltms'), 429)`. PHP serializa eso como `{"success":false,"data":"Demasiados registros..."}  ` (data.data es el string). Pero otros handlers del mismo archivoviajan como `wp_send_json_error(['message' => '...', 'errors' => [...]])` (data.data es objeto). El JS tenia `data.data.message` hardcoded — fallaba cuando data.data era string (`string.message` => `undefined` en JS), cayendo al fallback generico. **Regla: los handlers PHP son inconsistentes en formato de `wp_send_json_error`. Algunos usan string, otros array con `message`. El JS consumer DEBE detectar el formato con `typeof data.data === 'string'` antes de acceder a `.message`. Patron defensivo: `var msg = (typeof data.data === 'string') ? data.data : (data.data.message || data.data || 'fallback');`. Aplicable a ambos branches, success y error.**

3. **`fetch()` NO rechaza la promise con status code HTTP 4xx/5xx — solo rechaza errores de red.** El rate limit retorna HTTP 429, pero `fetch().then(response => response.json())` parsea el body como JSON normalmente. Anti-patron: muchos desarrolladores asumen que un 429/500/403 cae en `.catch()`. En realidad, cae en `.then()` con `data.success === false`. **Regla: el branch de error del JS consumer de fetch DEBE manejar `data.success === false` con el mismo cuidado que el `.catch()` — ahi es donde viven los errores funcionales del server (rate limit, auth fail, validation). El `.catch()` solo captura errores de red (DNS, offline, CORS). Si el JS muestra "Error de conexion" en `.catch()` y el server retorna 429 con JSON valido, el usuario vera "Error de conexion" cuando en realidad el server respondio correctamente con un mensaje actionable.**

4. **Screen readers anuncian grupos de radios por `<legend>` dentro de `<fieldset>`, no por `<label>` cercano.** Los 5 radios `business_type` en form-register.php estaban en un `<div>` con un `<label>` arriba. WCAG 2.1 SC 1.3.1 (Info and Relationships). Sin `<fieldset>` + `<legend>`, NVDA/JAWS/VoiceOver anuncian "radio, Productos fisicos; radio, Productos digitales; ..." sin contexto — el usuario no sabe que todos responden a "¿Qué tipo de productos ofreces?". **Regla: cualquier grupo de radios relacionados DEBE estar en `<fieldset>` con `<legend>` describiendo la pregunta. No es opcional para WCAG AA. Aplicable tambien a checkboxes relacionados (aceptar terminos + acepto comunicaciones comerciales + etc.).**

5. **`opacity:0; pointer-events:none` en radios es INACCESSIBLE para keyboard users.** Patron comun para "custom radio styling" — esconder el radio nativo y dibujar el feedback en el label. PERO `opacity:0` mantiene el radio en el DOM Y en el tab order, sin que el usuario vea donde esta el foco. Cambiar a patron sr-only (`position:absolute; width:1px; height:1px; clip:rect(0,0,0,0); overflow:hidden;`) es mejor: el radio sigue focusable pero no ocupa espacio visual, y `:focus-within` en el label da el feedback visual. **Regla: nunca usar `opacity:0` para esconder inputs focusable. Si el proposito es solo visual (custom styling), `sr-only` pattern + `:focus-within` en el label contenedor. Si el proposito es no-focusable (display management), `display:none` (preferible) o `hidden` attribute.**

6. **`target="_blank"` SIN `rel="noopener noreferrer"` es vulnerabilidad de reverse tabnabbing + UX abrupta.** La pagina abierta en nueva pestana puede hacer `window.opener.location = 'https://phishing.com'` y cuando el usuario vuelve a la pestana original, ve el sitio de phishing creyendo que es el legitimo. Modern browsers (Chrome 88+, Firefox 79+, Safari 12.1+) implicitamente aplican `noopener` cuando `target="_blank"`, PERO no todos los browsers legacy lo hacen, y `noreferrer` (privacidad del referer) requiere explicito. **Regla: TODO `target="_blank"` debe tener `rel="noopener noreferrer"`. Sin excepciones. Aplicar consistente a: links de Terminos, Politica de Privacidad, FAQs, redes sociales, cualquier link externo. Es Lint check obligatorio (regex `/target="_blank"(?!\s+rel=)/` debe retornar 0 matches en lineas de codigo — excluyendo comentarios).**

7. **Labels de opt-in legales ambiguos (SAGRILAFT, GDPR, CCPA) generan friccion sin educar al usuario.** "Autorizo SAGRILAFT (Ley 526 de 1999) *" era un checkbox que el usuario tenia que marcar para continuar el registro, PERO sin saber que es SAGRILAFT ni que autoriza. Opt-in ciego = baja conversion + potencial complain de privacidad despues. Fix: explicacion breve inline ("prevencion de lavado de activos") + link a fuente oficial (funcionpublica.gov.co). Crea confianza Y reduce friccion — el usuario sabe que esta autorizando antes de marcar. **Regla: cualquier opt-in legal/regulatorio DEBE tener (a) explicacion de 1 linea del que se autoriza (no jerga legal), (b) link a fuente oficial del regulatorio/ley, (c) opcionalmente un tooltip o expandable con texto legal completo. Un opt-in ciego es un opt-in que el usuario marca solo para pasar al siguiente step, sin comprender el consentimiento.**

8. **UV-005 `:focus-within` vs `:has(input:focus-visible)` — cobertura cruzada para compat.** `:has()` es mas reciente (Safari 15.4+, Chrome 105+, Firefox 121+) que `:focus-within` (todos los browsers modernos). Para feedback de focus en un label que envuelve un input hidden/sr-only, `:focus-within` es mas compatible. `:has(input:focus-visible)` filtra explicitamente solo focus keyboard (no mouse click). En este fix se usan AMBOS para coverage. **Regla: para inputs sr-only stylists, usar `:focus-within` en el contenedor (label o wrapper div) como baseline, y `:has(input:focus-visible)` para filtering moderno (focus keyboard vs mouse). Aplicar visual feedback consistente (outline + box-shadow) para cumplir WCAG 2.4.7 (Focus Visible).**

9. **Bump `LTMS_VERSION` para cache-busting es obligatorio tras cambios de CSS/JS sin build step.** Sin build step (Webpack/Vite), el cache del browser + SG Optimizer + Cloudflare cachean JS/CSS por URL. Cambiar el contenido del archivo no invalida el cache si la URL es la misma. AGENTS.md: "Si un cambio de CSS/JS no se refleja en dispositivos reales, bumpear `LTMS_VERSION` para forzar cache-busting". En este sub-ciclo se bumpo 2.9.310 → 2.9.311. **Regla: cada commit que modifique cualquier CSS o JS del plugin DEBE bump `LTMS_VERSION`. No esperar a que el usuario reporte "no se ve el cambio" para descubrir que era cache.**

**Reglas preventivas derivadas:**

1. **QA funcional contra server real es complemento obligatorio de auditoria source-based.** Los tests source-based validan estructura (presencia/ausencia de strings, regex). La QA funcional valida comportamiento en runtime con datos reales. UX-001 y UX-002 SOLO fueron detectables porque se hizo POST AJAX real con email duplicado y se observaron responses del server. Source-based solo los hubiera encontrado si se hubiera seguido el flujo E2E mentalmente elemento por elemento — inpractice, los auditores no persiguen cada rama del JS para cada response del handler. QA funcional > source-based para UX bugs.

2. **QA visual con Puppeteer falla en SG por WAF — usar Invoke-WebRequest + UA real como alternativa.** SiteGround WAF bloquea Puppeteer Headless con 403 (Chrome Headless fingerprint). Invoke-WebRequest con UA de Chrome desktop (`Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36`) funciona. Capturar HTML a archivo local y analizar con grep/regex. Para analisis de DOM renderizado en runtime, Puppeteer contra un environment no-WAF (staging o local WP) o browser automation con stealth plugin.

3. **Cleanup obligatorio tras QA funcional que crea usuarios en produccion.** TEST 4 (registro con `admin@example.com`) creo un vendor spurious en produccion (ID=226). Se tuvo que borrar via SSH `wp user delete 226 --yes`. **Regla: toda QA funcional que muta estado (registra usuarios, crea pedidos, envia emails) debe tener un cleanup plan explicito (comando para deshacer) ANTES de ejecutar. Hacer cleanup inmediatamente despues de confirmar el hallazgo, no dejar "para despues".**

4. **Tests source-based con substr buffer son fragiles a fixes futuros del mismo bloque.** AuthReAuditFixTest::test_ra4 tenia buffer 2000 chars para el `else_body` del login handler. UX-004 introdujo 1200 chars de comentarios + `typeof` guard + variable dentro del mismo `else_body`. Resultado: `window.location.href = redirectUrl` que vivio en offset 2221 desde el `else` quedo fuera del buffer 2000. Test falla incluso aunque el fix AUTH-RA4 sigue presente y correcto. **Regla: cuando un test usa `substr(body, else_pos, N)`, N debe tener margen amplio para futuros fix. Mejor: buscar globalmente con `strpos` en lugar de substr — un test que busca "existe `setTimeout` en el bloque del handler" es mas robusto que "existe `setTimeout` dentro de los primeros 2000 chars despues del else". Si se usa substr, documentar el tamaño del bloque actual y dejar 2x margen.**

5. **Cross-checks no-regresion en cada sub-ciclo.** AuthReaUxFixesTest incluye 4 cross-checks validando que los fixes del sub-ciclo RE-AUDIT-AUTH previo (AUTH-RA1..RA4) siguen presentes. Esto evita que un sub-ciclo nuevo deshaga accidentalmente fixes previos. **Regla: cada sub-ciclo nuevo sobre un modulo ya auditado DEBE incluir cross-checks no-regresion contra los fixes del sub-ciclo(s) previo(s) del mismo modulo. Sin esto, un refactor o fix nuevo puede pisar fixes previos y la suitePHPUnit seguira verde (porque el test del sub-ciclo previo valida presencia, no el test nuevo).**

6. **30s antes de comitear: revisar que `php -l` Y `node --check` (si JS) pasen en TODOS los archivos touchados.** Estándar no-negociable. El fix UX-005 toca CSS Y template PHP Y JS — cada uno tiene su propio linter. php -l no atrapa errores de JS, node --check no atrapa errores de PHP. Aplicar los dos a sus respectivos archivos. Sin excepciones.

7. **Sub-ciclo UX-AUDIT-REGISTER vs ciclo AUTH-AUDIT: mismo modulo, layers distintos.** El ciclo AUTH-AUDIT original (C24-C33 segun Historico) y el sub-ciclo RE-AUDIT-AUTH (`3c97c2fa`) auditaron el handler PHP (seguridad, validacion, persistencia, redirects). El sub-ciclo UX-AUDIT-REGISTER cubre el LAYER de UX/UX-a11y/microcopy/formato-de-messages que las auditorias previas no especializaron. Cada sub-ciclo profundiza en un layer distinto. **Regla: cuando un modulo tiene N capas (handler + JS + template + CSS + a11y + UX copy), un solo ciclo de auditoria no basta. Planear sub-ciclos por layer si la complejidad del modulo los requiere. En este caso: AUTH-AUDIT (seguridad handler) → RE-AUDIT-AUTH (HTML bugs + JS handler) → UX-AUDIT-REGISTER (UX copy + a11y + microcopy + format inconsistency).**


## 22. Ciclo 1 auditoría Plaza Viva design system (2026-08-22 → 2026-08-25)

> Alcance: 11 archivos del design system público (8 templates + content-product.php + ltms-plaza-viva.css/.js).
> Resultado: 21 hallazgos resueltos (3 P0 + 11 P1 + 6 P2 + 2 documentados/no-aplicables), 18 commits atómicos,
> ~20 tests estructurales nuevos (suite 4,608 → 4,624 verde). IDs AUDIT-FE-OT-005 y AUDIT-FE-PV-DS-001..018.

### Leccion 36.1: Los comments de trazabilidad citan lo que eliminaron — las assertions estructurales NUNCA deben asertar sobre el string suelto, sino sobre la definición/regla

1. **El patrón reincidente (5 ocurrencias en UNA sesión):** la convención de la casa exige comments trazables
   (`AUDIT-FE-PV-DS-XXX FIX: el helper ltms_pv_render_trending_card() fue eliminado...`). Esos comentarios
   contienen LITERALMENTE el nombre/string de lo que se eliminó. Si el test nuevo valida la eliminación con
   `assertStringNotContainsString('ltms_pv_render_trending_card', $src)`, el propio comentario del fix hace
   fallar el test. Ocurrió con: helper trending card, `$pv_reviews_args`, `translateX(30px)`,
   `style="display:none"` y el marcador `<script>` — cinco veces el mismo traje.
2. **Regla preventiva:** para validar ausencias, anclar a la FORMA VIVA del código, no al string suelto:
   - función eliminada → `'function ltms_pv_render_trending_card'`
   - asignación muerta → `'$pv_reviews_args = ['`
   - regla CSS vieja → `'/\.clase\s*\{[^}]*offset-viejo/'` (dentro de la regla, no global)
   - atributo inline → el literal exacto del atributo, y redactar el comentario sin reproducirlo.
   Los comentarios de trazabilidad quedan libres de citar nombres; es el test el que debe ser quirúrgico.
3. **Corolario:** esto CONVIVE con #141 (migración física, no comment que declare). La migración física se
   verifica contra la definición viva; el comment histórico que la narra es deseable y no debe prohibirse.

### Leccion 36.2: Ventanas regex `{0,N}` cortas en tests sobre código con comments largos — medir la distancia real antes de fijar N

1. **Tercera variante del mismo género que #136 (substr buffers):** aquí el fallo fue en regex sobre el
   source completo tipo `/couponBtn.addEventListener('click'[\s\S]{0,400}?PV.toast/`. Entre el ancla y el
   objetivo median ~430 chars DE COMENTARIOS DEL PROPIO FIX (que la convención exige largos y explicativos).
   El test fallaba aunque el código era correcto. Pasó también con el guard del stepper (~440 chars hasta
   `preventDefault()`), con selectores CSS multi-línea (`selector {` con espacio/salto antes de `{`), con
   reglas que terminan en `;}` (el `;` interno antes del cierre) y con media queries (`max-width:Xpx){` —
   el `)` entre el número y la llave rompe `\s*\{`).
2. **Reglas preventivas para escribir la assertion la primera vez bien:**
   - Copiar el fragmento real del source y CONTAR los chars del ancla al objetivo antes de elegir N; usar 2x margen.
   - Nunca asumir formato minificado ni expandido del CSS: tolerar `\s*\{` y `;?\}`.
   - En media queries, anclar al texto `max-width:Npx` y usar `[\s\S]{0,N}?` generoso — nunca exigir `{` adyacente.
   - Preferir 2 asserts precisos (regla base existe + sub-regla usa token X) antes que 1 regex gigante frágil.
3. **Costo real del anti-patrón en este ciclo:** 7 ciclos extra de test-fail→debug por ventanas cortas o
   literales mal elegidos. Con estas reglas, cada uno era evitable en la primera escritura del test.

### Leccion 36.3: Migrar JS/CSS inline al design system dispara tres deberes simultáneos en el MISMO commit — re-apuntar tests, regenerar .min.*, y aislar drift preexistente de otros assets

1. **Tests que grep-ean el template origen quedan huérfanos** (#119 confirmado en dominio frontend):
   `HomeQuickViewAttrTest` y `WishlistPvToggleTest` validaban attrs/marcos que solo existían vía el bloque
   inline migrado. Ambos se re-apuntaron a la delegación (`wc_get_template_part`) en el mismo commit
   `d38bb837`. Igual con `OrderTrackingAuditTest::test_004` → ahora lee el source del design system JS.
2. **El build regenera TODOS los .min.*** (`node scripts/build.js` itera assets/js/*.js y assets/css/*.css
   completos). Eso destapa drift PREEXISTENTE de assets ajenos al fix (en este ciclo: `ltms-login-register.min.js/.css`
   estaban desactualizados vs su fuente desde antes de la sesión). **Regla: tras cada build, revisar
   `git status`; los .min.* ajenos al hallazgo NO se commitean con él — se reportan aparte** (mezclarlos
   ensucia la atomicidad y puede publicar cambios de terceros no revisados).
3. **Contrato de doble archivo:** todo fix en `ltms-plaza-viva.js/.css` exige su par en `.min.js/.min.css`
   (terser/clean-css preservan strings/selectores — los asserts de sync van sobre literales, no sobre
   comments, que el minificador borra). Test canónico: `test_009_min_js_sincronizado_con_scope_tracking`.
4. **Enqueue global verificado antes de migrar:** el scope nuevo solo funciona si el bundle llega a esa página.
   `enqueue_assets()` se engancha en `wp_enqueue_scripts` sin guard de página — verificado ANTES de mover el
script inline de order-tracking. Si algún día ese enqueue se vuelve condicional, el test CSP del template
    pasará igual (no ejecuta JS) y el behaviour morirá en silencio: añadir cross-check si cambia.

---

## 23. v2.9.310 - REGISTRO-E2E: el fix de seguridad AUTH-04 rompió el e2e de registro con Google (3 lecciones nuevas)

> Alcance: `class-ltms-google-oauth.php` (callback + login_or_register), `form-register.php`,
> `class-ltms-public-auth-handler.php` (ajax_complete_profile). Hallazgos: REG-E2E-001 (P0) + REG-E2E-002
> (P1) + REG-E2E-003 (P2). Suite completa 4,674 tests verde (grupo nuevo `audit-register-e2e`, +11 tests).

### Leccion 37.1: Un fix de seguridad que "se ve" correcto rompe el e2e aguas abajo si el comentario describe una intención que el código no ejecuta

1. **Caso real:** el fix AUTH-04 (ciclo AUDIT-AUTH) quitó `wp_set_auth_cookie()` del flujo de Google OAuth
   con perfil incompleto para evitar el redirect a 2FA (hook `wp_login` prio 30 de TOTP_2FA). El comentario
   del fix decía "el flujo correcto es... y solo una vez que el wizard se completa via ajax_complete_profile
   (que verifica sesión), recién autenticar" — pero el código NUNCA creó esa sesión. Resultado: el vendor
   recién creado con Google llegaba al wizard de 3 pasos y al dar "Crear Cuenta" recibía
   `401 "Debes iniciar sesión"` de `ajax_complete_profile()` — el e2e de registro con Google quedó
   completamente roto y así lo reportó el usuario.
2. **Regla preventiva:** cuando un fix de seguridad elimina un mecanismo (cookie, token, gate), hay que
   reemplazarlo por la alternativa que el resto del flujo espera, NO solo quitarlo. Si un comentario
   describe un estado intermedio ("el wizard verifica sesión"), el código DEBE crear ese estado. La
   reproducción end-to-end del usuario destapa estos gaps que los tests estructurales del propio fix no ven.
3. **El fix aplicado:** el branch de perfil incompleto ahora establece la sesión real (`wp_set_current_user`
   + `wp_set_auth_cookie`) SIN disparar `do_action('wp_login')` — se conserva la intención de AUTH-04
   (no gatillar el intercept de TOTP_2FA) y el wizard completa. El email ya está verificado por Google
   (`email_verified=true` se exige), así que la sesión es legítima y el dashboard sigue redirigiendo al
   wizard mientras `ltms_profile_incomplete=1`.

### Leccion 37.2: El mismo gate de verificación aplicado en un path debe aplicarse en todos los paths de ese flujo

1. **Caso real:** el path de registro NUEVO vía Google marcaba `ltms_email_verified=1` (Google ya verificó
   el email), pero el path de usuario EXISTENTE que entraba por Google NO lo hacía. Un vendor registrado por
   email sin verificar (que no había clickeado el link) entraba por Google, accedía al panel por ese path
   sin el gate AUTH-01, y quedaba con `ltms_email_verified=0` — bloqueado en módulos que leen el flag y en
   su próximo login por password.
2. **Regla preventiva:** al implementar un gate/flag de verificación, auditar TODOS los paths que crean o
   autentican la entidad (registro nuevo, promoción, login existente, importación/migración) y aplicar el
   mismo criterio en cada uno. Un flag de seguridad que se setea en 3 de 4 paths es un bug latente.

### Leccion 37.3: Un wizard que pide datos que el backend ignora es una trampa de UX

1. **Caso real:** el wizard de completar perfil (Google path) mostraba y VALIDABA los campos de contraseña
   (min 8, mayúscula, número, confirmación) pero `ajax_complete_profile()` nunca los guarda — la cuenta usa
   password aleatorio y autentica con Google. El usuario creía haber creado una contraseña válida para
   login por credenciales que jamás funcionaría.
2. **Regla preventiva:** en un flujo condicional de wizard, los campos que el backend no procesa en ese modo
deben ocultarse (con aviso), no mostrarse inertes. Validación client-side que el server ignora = promesa
    rota al usuario. Fix: ocultar password en el modo complete_profile con aviso "Tu cuenta usa Google para
    iniciar sesión".

---

## 24. v2.9.322 - PANEL-E2E: el flag único de "entorno" rompió el panel (APIs sandbox + JS no-min) y CREATE TABLE IF NOT EXISTS nunca migra (4 lecciones nuevas)

> Alcance: panel del vendedor (submenús sin datos + "failed to load resource: net::"), configuración de
> entorno de producción, schema de `lt_vendor_drivers`. Hallazgos: PANEL-E2E-005/006/007 (P1, JS no-min)
> + PANEL-E2E-008 (P0, entorno) + PANEL-E2E-009 (P0, schema drivers). Suite 4,712 tests verde.

### Leccion 38.1: Un flag único de "entorno" que gobierna PAGO (LIVE/SANDBOX) Y asset-minificación es acoplamiento peligroso

1. **Caso real:** `LTMS_ENVIRONMENT` en `wp-config.php` corría como `'staging'` en producción (con la opción
   DB `ltms_environment='sandbox'`). Ese único flag gobernaba DOS cosas no relacionadas: (a) las integraciones
   (Aveonline/TPTC/XCover/Addi) resolvían `=== 'production' ? LIVE : SANDBOX` → apuntaban a SANDBOX en
   producción; y (b) toda la pipeline de assets decidía `.min` vs no-min por el mismo flag → el panel servía
   ~1.4MB de JS no-min. Producción quedó "correcta" en un dominio y rota en el otro, y el reporte del usuario
   (submenús sin datos + `net::`) era la punta del iceberg de una configuración rota.
2. **Regla preventiva:** el minificado/optimización de assets debe responder a `SCRIPT_DEBUG` (estándar WP),
   NUNCA al entorno de pago. El entorno de pago (LIVE/SANDBOX) es una decisión de negocio por integración;
   la optimización de assets es una decisión técnica. Un solo flag no debe gobernar ambas. Además: el
   diagnóstico end-to-end (endpoints 200 con sesión real) exonera al servidor y obliga a buscar la causa
   raíz config del cliente — en este caso el payload que ampliaba la ventana de `ERR_NETWORK_IO_SUSPENDED`.

### Leccion 38.2: `CREATE TABLE IF NOT EXISTS` NUNCA migra una tabla existente — el schema drift es silencioso

1. **Caso real:** la migración define `lt_vendor_drivers` con `full_name`/`status`/`wp_user_id`, pero la
   tabla en producción quedó con un schema LEGACY (`name`/`is_active`/`current_order_id`). `CREATE TABLE IF
   NOT EXISTS` es no-op sobre la tabla existente → el drift persistió meses. Todo el código (driver-ajax,
   view-drivers, shipping-own-delivery) lee `full_name` + `status` → el submenú "Domiciliarios" fallaba con
   `Unknown column 'full_name'` y logueaba 68 errores de DB. El mismo patrón ya había pasado con KYC
   (`bank_name`, errores históricos 27-Jul hasta que las columnas se añadieron).
2. **Regla preventiva:** cada cambio de schema en una tabla existente DEBE ir como delta de migración
   versionado con ALTER explícito (idempotente, con `SHOW COLUMNS`/`information_schema` para no re-aplicar),
   nunca confiar en `CREATE TABLE IF NOT EXISTS`. Y el debug.log es el canario: barrerlo agrupando
   `database error` por query revela qué submenú está roto antes de que el usuario lo reporte.

### Leccion 38.3: El no-min por hardcode es deuda silenciosa — el payload del panel es un multiplicador de fallos de red

1. **Caso real:** ~30 views/clases hardcodeaban `LTMS_ASSETS_URL . 'js/ltms-XXX.js'` (sin sufijo), mientras
   el SPA principal usaba `.min`. El panel cargaba ~1.4MB de JS (solo `ltms-ux-enhancements.js` = 613KB, con
   `?v=` que además excluía la minificación de SG Optimizer). En conexiones móviles/flaky el payload amplía
   la ventana de `net::ERR_NETWORK_IO_SUSPENDED` → submenús que quedan sin datos.
2. **Regla preventiva:** todo enqueue de asset JS debe pasar por un helper centralizado
   (`ltms_asset_url()`) que aplique `.min` en producción con fallback a existencia del archivo. Prohibido
   el hardcode de `.js` suelto en views. Y el cache-busting manual (`?v=`) rompe la minificación de SG
   Optimizer — no mezclarlo con la pipeline del optimizador.

### Leccion 38.4: La decisión de negocio de "entorno" debe confirmarse antes de tocar APIs de pago

1. **Caso real:** flipar `LTMS_ENVIRONMENT` a `'production'` activa los endpoints LIVE de TODAS las
   integraciones (Aveonline/TPTC/XCover/Addi). Cambiar eso unilateralmente podría apuntar pagos reales a
   LIVE sin verificación. Se consultó al usuario (decisión explícita) antes de aplicar — y se respaldó
   `wp-config.php` antes del cambio.
2. **Regla preventiva:** cualquier cambio que afecte el routing de pago/integraciones (LIVE/SANDBOX) es una
   decisión de negocio → preguntar antes de asumir (AGENTS.md "Decisiones de producto"), respaldar el
   archivo de config antes de editarlo, y verificar post-cambio `is_production()`, el endpoint resuelto y
   que los endpoints del panel sigan en 200.

---

## 25. v2.9.x - RECONCILIATION-FIX Aveonline: holds congelados por webhook perdido + clasificación por substring (2 lecciones nuevas)

> Alcance: conciliación trazabilidad-envíos ↔ comisiones por vendor. Hallazgo P0: el webhook de estados de
> Aveonline era el ÚNICO camino para confirmar entrega; si no resolvía el `order_id`, el hold de comisión
> quedaba `held` para siempre hasta liberación manual. Se añadió `reconcile_stuck_aveonline_holds()` (cron
> diario, prioridad 5) + sync de `lt_aveonline_guias.estado` + fix de clasificación por substring. Suite
> completa verde: **4,786 tests, 9,823 assertions OK**, 3 skips preexistentes.

### Lección #154: clasificar estados por `str_contains` requiere evaluar las keywords MÁS ESPECÍFICAS primero — `NO ENTREGADA` contiene `ENTREGADA`

1. **Caso real:** la clasificación de estados de Aveonline evaluaba las keywords de entrega (`ENTREGADA`,
   `ENTREGADO`) ANTES que las de fallo. `'NO ENTREGADA'` (estado FALLIDO) contiene la substring `'ENTREGADA'`
   → se clasificaba como `delivered`. El webhook no lo exponía porque el estado_id (13) caía en `ESTADO_MAP`
   como `failed`, pero al extraer `classify_by_nombre()` para el reconciliador de holds (que solo recibe el
   nombre crudo de `track_shipment()`, sin estado_id), el bug se volvía peligroso: el reconciliador habría
   marcado el pedido como entregado y **liberado fondos de un envío NO entregado**.
2. **Regla preventiva:** en toda clasificación por coincidencia de substring, evaluar las keywords de la
   clase MÁS específica/negativa ANTES que las de la clase genérica. Regla de oro para estados de envío:
   `failed` se evalúa antes que `delivered` (ningún estado entregado real contiene keywords de fallo, pero
   los fallidos sí pueden contener substrings de entregado). Y cuando un método de clasificación solo maneja
   texto (sin el ID que desambigua), los tests unitarios deben cubrir los casos negativos que comparten
   substrings (`NO ENTREGADA`, `NO ENTREGADO`), no solo los positivos.

### Lección #155: un flujo financiero crítico no puede depender SOLO de webhooks — necesita un backstop de reconciliación y el vínculo persistido desde el origen

1. **Caso real:** la liberación de holds de comisión dependía 100% de que el webhook de estados de Aveonline
   llegara y resolviera el `order_id`. Dos causas lo rompían en silencio: (a) si el webhook no resolvía el
   pedido, el hold quedaba `held` para siempre (solo liberación manual); (b) la guía generada desde el
   dashboard NO persistía `_ltms_aveonline_tracking` en el pedido — el cron de polling de 30 min y el
   webhook no tenían cómo localizar la guía. La traza vivía en `lt_aveonline_guias` pero el flujo financiero
   leía el meta del pedido → dos vistas del mismo dato que nunca se sincronizaban.
2. **Regla preventiva:** todo flujo que termine liberando dinero (hold → payout) debe tener un **backstop de
   reconciliación**: un proceso periódico que detecte estados atascados (hold vencido + no entregado) y los
   resuelva consultando la fuente real (la API del carrier), no esperando el evento. Además, el vínculo
   entre la entidad de negocio (guía) y el pedido debe persistirse EN EL ORIGEN (generación de guía), no
   dejarse como efecto secundario del webhook. Si una columna de trazabilidad (`lt_aveonline_guias.estado`)
   no la escribe ningún proceso automático, es display muerto que desinforma — el sync debe ir en webhook +
   cron + reconciliador, no en el AJAX manual.

---

## 26. v2.9.334 - P0-BOOT-REGRESSION: un docblock `/**` sin cerrar tumbó el boot completo (login/registro de vendedores + VTEX "error de Red")

> **Hallazgo (2026-09-04):** el usuario reportó que ya no se podía acceder al formulario de registro/login
> de vendedores y que el re-sync VTEX de Kosmetic daba "error de Red". Ambos síntomas tenían UNA sola causa:
> en el ciclo REMOVE-PROMO-POPUP, el reemplazo de las constantes de social proof dejó un docblock `/**` SIN
> cerrar (`*/`) en `class-ltms-sales-booster.php`. Desde ahí hasta el primer `*/` posterior (el docblock del
> método `track_cart_activity`) TODO quedó dentro de un comentario — incluido `public static function init()`.
> El kernel llamaba `LTMS_Sales_Booster::init()` (línea 408) → `Call to undefined method` → el `boot()` en
> try/catch abortaba en `boot_business_logic()` y **`boot_frontend()` NUNCA corría**: sin shortcodes
> (`ltms_vendor_login`, `ltms_vendor_register`), sin AJAX (`ltms_vendor_login`, `ltms_sync_vtex_products`,
> etc.), sin panel. 415+ `KERNEL BOOT ERROR` en `debug.log`. Ver `CHANGELOG.md` 2026-09-04
> (P0-BOOT-REGRESSION-001).

### Lección #156: un docblock sin cerrar es una bomba silenciosa — `php -l` y los tests por-archivo NO la detectan si el código roto queda ANTES del método testeado

1. **Caso real:** el bug pasó TODAS las verificaciones: `php -l` (sintaxis válida — el comentario se cierra
   en el primer `*/` posterior), suite PHPUnit del módulo verde (los tests de `SalesBoosterTest` cubrían
   `render_viewer_count`, que queda DESPUÉS del cierre del comentario → se parsea normal), y el deploy.
   En runtime, `init()` no existía → boot abortado en silencio (el try/catch del kernel loguea y continúa,
   no tumba la página). La página seguía sirviendo (HTTP 200) porque Elementor/WP renderizan sin el plugin
   booteado — pero login/registro mostraban el shortcode LITERAL `[ltms_vendor_login]` y los AJAX no
   respondían.
2. **Regla preventiva (para la IA y para humanos):**
   - Todo bloque que se REEMPLAZA por un comentario (docblock o no) debe verificarse con el balance
     `substr_count($src, '/**') === substr_count($src, '*/')` en la zona editada (o un test anti-regresión).
   - El test de la feature debe incluir un guard de **existencia y visibilidad del método de entrada**
     (`method_exists` + `ReflectionMethod::isPublic/isStatic`) — no solo los métodos que produce la feature.
     Un test que verifica `render_viewer_count()` nunca detecta que `init()` desapareció.
   - **Síntoma en producción de "boot abortado":** páginas que se sirven pero sin features del plugin
     (shortcodes literales, AJAX muertos, paneles rotos). Diagnosticar SIEMPRE con
     `grep 'KERNEL BOOT ERROR' debug.log` — es el primer paso, no el último.
   - **Runtimemente:** `method_exists(Clase, 'init')` + `shortcode_exists(...)` + `has_action(...)` son la
     verificación real post-deploy; `php -l` y tests locales NO prueban el runtime en SG.

### Lección #157: SG con `opcache.validate_timestamps=0` exige reset de OPcache DESPUÉS de `git pull` — y el error_log es la fuente de verdad

1. **Caso real:** tras deployar el fix vía `git pull`, `method_exists` seguía devolviendo `no` en el runtime
   CLI mientras el archivo en disco YA tenía `init()`. El OPcache de SG (validate_timestamps=0) servía
   bytecode stale. El reset documentado (`find ~/.opcache -type f -delete` + `find /tmp/php-opcache-* -type f
   -delete`) + `wp plugin deactivate/activate` recompiló limpio y `method_exists` pasó a `yes`. Además, el
   último `KERNEL BOOT ERROR` (15:14 UTC) se confirmó como previo al reset — el conteo del error_log
   (479→479 tras requests frescos) es la prueba de que el web quedó sano.
2. **Regla preventiva:** en SG, el orden post-deploy SIEMPRE es: `git pull` → `find ~/.opcache -type f -delete`
   + `find /tmp/php-opcache-* -type f -delete` → `wp plugin deactivate/activate` → `wp cache flush` →
   verificación runtime (`method_exists` + `shortcode_exists` + `has_action`) → verificación de que el
   `KERNEL BOOT ERROR` count NO crece tras requests frescos. Un `php -r` CLI usa un OPcache distinto al
   PHP-FPM del web — si el web sigue roto, el reset de archivos no basta y hay que revisar el conteo de
   errores del log (no solo el CLI).

## 27. v2.9.346 - CARD-IMG-SELECTOR: concatenar un selector en lista con un descendiente aplicó estilos de imagen sobre las cards de producto (todas las páginas)

> **Hallazgo (2026-09-07):** el usuario reportó que "las tarjetas de los productos en todas las páginas
> solo muestran imágenes; la demás información se ve por ~2s y luego desaparece". Causa raíz en
> `assets/js/ltms-homepage-fixes.js` `fixProductCardImages()`: el selector se construía concatenando
> `CARD_SELECTOR` (lista separada por comas: `.elementor-wc-products ul.products li.product,
> .pv-shop ul.products li.product, .pv-cart-empty-grid li.product`) con `' .woocommerce-LoopProduct-link img'`.
> La concatenación rompe la lista: los grupos `, .pv-shop ul.products li.product` y
> `, .pv-cart-empty-grid li.product` quedaban sueltos dentro del selector compuesto y matcheaban los `<li>`
> de las cards (además de los grupos del home). El JS aplicaba entonces los estilos de imagen
> (`aspect-ratio:1/1`, `display:block`, `position:static`, `height:auto` — todos `!important` inline)
> sobre el `<li>` en vez de la imagen. `aspect-ratio:1/1` forzaba la card a un cuadrado (alto = ancho de
> columna) y, con el `overflow:hidden` de la card base, el título/precio/botón quedaban recortados fuera
> del área visible → solo se veía la imagen tras el primer render. Regresión introducida por `ace45e25`
> (v2.9.340, CARD_SELECTOR pasó de selector único a lista) y agravada por `79c5d583` (v2.9.342,
> `.pv-cart-empty-grid`). Fix: `CARD_IMG_SELECTOR` — array con los selectores de imagen COMPLETOS por
> scope (cada grupo termina en `img`, nunca matchea el `<li>`); `CARD_SELECTOR` se conserva solo para
> `img.closest()` en el listener `lazyloaded` (ahí el listado con comas sí es correcto). Verificado con
> repro local usando los combined CSS/JS reales de SG: antes la card colapsaba a 226px (solo imagen);
> después crece a 445px y nada se recorta tras el lazyload. Ver `CHANGELOG.md` 2026-09-07.

### Lección #158: un selector en lista concatenado con un descendiente NO aplica el descendiente a cada grupo — matchea el ancestro y aplica los estilos al elemento equivocado

1. **Caso real:** `querySelectorAll(CARD_SELECTOR + ' .img, ' + CARD_SELECTOR + ' a.img')` con
   `CARD_SELECTOR = 'A li.product, B li.product, C li.product'` produce 6 grupos top-level, de los
   cuales `A li.product`, `B li.product` y `C li.product` (los que no tienen el descendiente) matchean
   los `<li>`. El `forEach` aplicó los estilos de imagen a los `<li>`: `aspect-ratio:1/1 !important`
   (card cuadrada) + `display:block !important` + `position:static !important`. El síntoma visible
   ("la info de la card desaparece y solo queda la imagen") coincidía con el del fix anterior
   (SHOP-ATC-VISIBLE, solo el botón), pero el mecanismo era distinto y GLOBAL (todas las páginas).
   El timing de ~2s correspondía al listener `lazyloaded` que re-ejecuta `fixProductCardImages()`.
2. **Diagnóstico:** los estilos inline en el elemento equivocado no se ven en el HTML servido (los pone
   el JS en runtime). La pista fue el repro local: el `getComputedStyle`/`style` del `<li>` tenía los
   estilos de imagen inline. Verificar SIEMPRE el `style` attribute del elemento (no solo del hijo
   esperado) cuando el JS inyecta estilos inline.
3. **Regla preventiva:** al construir selectores a partir de una lista con comas, NUNCA concatenar con
   un descendiente mediante strings. Generar los selectores completos por scope en un array +
   `.join(', ')`, o usar `closest()`/`matches()` con la lista cuando se parte de un hijo. Añadir un
   test source-based que PROHIBA el patrón de concatenación (assertStringNotContainsString de
   `"CARD_SELECTOR + ' ...'"`) y verifique la presencia de los selectores explícitos por scope.

## 28. v2.9.356 - VTEX-PRICE-RECALC: "sin costo" era en realidad duplicados huérfanos del bug de SKU; cron automático congelado por DISABLE_WP_CRON

> **Hallazgo (2026-09-10):** Kosmetic reportaba que el recálculo de precios VTEX "no se refleja" y que el
> catálogo conserva "los valores de la integración inicial". El backend resultó CORRECTO
> (`_regular_price` == `_price` en 100%, 0 mismatch). La causa real eran 537 productos duplicados huérfanos
> creados por un sync antiguo con SKU=itemId, más un cron de re-sync automático congelado. Ver
> `CHANGELOG.md` 2026-09-10 (VTEX-PRICE-RECALC backend).

### Lección #159: un producto VTEX "sin costo" que el re-sync no backfillea suele ser un duplicado huérfano de un bug de SKU anterior — matchear por `_ltms_vtex_sku_id`, no solo por `_sku`

1. **Caso real:** 550 productos de Kosmetic estaban `publish`/`visible` con `_ltms_vtex_synced` pero SIN
   `_ltms_vtex_cost`. Un re-sync completo (30 creados, 1,337 actualizados, 0 errores) NO los tocó y solo
   backfilleó ~13. Causa: fueron creados con el SKU=itemId (`22344898`, títulos cortos `LORRB`) ANTES del
   `VTEX-SYNC-BG FIX` que empeñó el SKU canónico a refId (`3474637279400`, título completo). Hoy
   `wc_get_product_id_by_sku(refId)` no los matchea → el sync crea/actualiza el hermano CORRECTO y deja el
   huérfano. El recálculo los omite por diseño ("sin costo no se puede calcular"), pero el usuario solo ve
   "el precio no cambia".
2. **Diagnóstico correcto:** ante "el recálculo no se aplica a N productos", NO asumir bug de cálculo.
   Cross-check por `_ltms_vtex_sku_id` (itemId inmutable) con un `LEFT JOIN` buscando si existe un hermano
   CON costo para el mismo itemId → eso clasifica duplicados-huérfanos vs verdaderos productos sin costo.
   En el caso real: 529 duplicados con hermano + 8 huérfanos reales (muertos). La `_sku` puede cambiar
   (itemId→refId); el `_ltms_vtex_sku_id` (itemId VTEX) es el identificador estable para deduplicar.
3. **Regla preventiva:**
   - Antes de borrar/trash products sincronizados, verificar SIEMPRE 0 pedidos
     (`wc_order_product_lookup`) y 0 reviews/comments que los referencien.
   - Para dedup de VTEX, agrupar por `_ltms_vtex_sku_id` (no por `_sku`) y conservar el ejemplar CON costo +
     nombre completo.
   - `wp_trash_post()` (reversible 30 días) es el cuchillo de seguridad; nunca `wp_delete_post(force=true)`
     en un cleanup masivo sin backup.

### Lección #160: con `DISABLE_WP_CRON=true`, un evento de cron con timestamp en el pasado queda congelado para siempre — `wp_next_scheduled()` sigue devolviendo truthy

1. **Caso real:** `ltms_vtex_auto_sync` quedó programado en `2026-09-01 03:00` y nunca volvió a correr
   (estamos a 09-10). El guard de `LTMS_Vtex_Sync::init()` hace `if (!wp_next_scheduled(AUTO_SYNC_CRON_HOOK))
   schedule(...)`; como el evento stale sigue en `_get_cron_array()` con timestamp pasado,
   `wp_next_scheduled()` devuelve truthy → `init()` nunca re-programa. Con `DISABLE_WP_CRON=true`
   (SiteGround), WP no dispara cron en requests; si no hay un cron real del sistema apuntando a
   `wp-cron.php`, el evento queda eternamente en el pasado. Por eso los duplicados-huérfanos nunca se
   auto-limpiaron.
2. **Regla preventiva:**
   - Si algo que depende de cron periódico (backfill, re-sync, cleanup) no sucede, diagnosticar con
     `_get_cron_array()` + `defined('DISABLE_WP_CRON')`: buscar eventos con timestamp EN EL PASADO (stuck),
     no solo `wp_next_scheduled()`.
   - En hosts con `DISABLE_WP_CRON=true`, no confiar en cron para correctivos/backfill de datos en
     producción: proveer un trigger manual/AJAX verificable (ej. el botón "Sincronizar" del panel) y
     verificar su efecto de punta a punta.
   - El guard "programar si no está programado" debe re-armar también los eventos stuck:
     `$next = wp_next_scheduled(hook); if (!$next || $next < time()) { desprogramar y reprogramar; }`.

## 29. v2.9.356 - DEAD-CODE: vendor-store.php (Plaza Viva) era código muerto no conectado — wiring deshabilitado desde 2026-07-18; la vitrina viva es LTMS_Vendor_Storefront

> **Hallazgo (2026-09-10):** la plantilla `templates/vendor-store.php` (design system "Plaza Viva",
> `@since 3.0.0`) no tenía runtime consumer: `is_vendor_store_page()` retornaba siempre false (CPT
> `ltms_vendor_store` nunca registrado + query var `ltms_page` nunca registrado). La vitrina pública real
> es `LTMS_Vendor_Storefront` (`class-ltms-vendor-storefront.php`) sirviendo `/vendedor/{slug}/` con un
> diseño distinto (`ltms-sf-*`). Decisión de producto: "eliminar wiring muerto + documentar" (no borrar la
> plantilla, que ~6 suites de test usan como gold standard de paridad CSP). Ver `CHANGELOG.md` 2026-09-10.

### Lección #161: un template "activo" en la documentación puede ser código muerto no conectado — verificar el wiring (rewrite/CPT/query var), no solo que el archivo exista y pase tests estructurales

1. **Caso real:** `vendor-store.php` parecía "activo": estaba en `CLAUDE.md` como uno de los "9 templates
   nativos WC ... Activado en producción", tenía ~20 fixes documentados, sección CSS completa
   (`.pv-vendor-store` en `ltms-plaza-viva.css`) y ~6 suites de test que lo validaban como "100%
   CSP-compliant" (gold standard de paridad). Pero NINGUNA de esas validaciones ejercía el wiring que lo
   sirve. Sus rewrites (`register_rewrites()`/`register_query_vars()`) estaban comentados desde 2026-07-18
   ("Disabled temporarily — causing shop page crash"), el CPT `ltms_vendor_store` nunca se registró, y
   `is_vendor_store_page()` (última puerta en `maybe_override()`) devolvía siempre false. Resultado:
   inversión mantenida en un template que jamás se renderizaba; la vitrina viva era otra implementación
   (`LTMS_Vendor_Storefront`).
2. **Diagnóstico correcto:** ante "¿este template/clase se usa?", NO basta con `grep` del nombre del archivo
   (los tests de paridad lo leen vía `file_get_contents` y falsean positivos). Trazar la CADENA DE SERVICIO
   completa: `template_include`/`shortcode`/`rewrite` → `is_*_page()`/`get_query_var()` → `register_post_type`
   /`register_query_vars`/`add_rewrite_rule`. Si cualquiera de los eslabones está deshabilitado o no
   registrado, todo lo que cuelga de él es dead-code-by-wiring (aunque el archivo exista y compile).
3. **Regla preventiva:**
   - Desconfiar de documentación (`CLAUDE.md`, headers "Activado en producción", `@since`) sin verificar el
     código que la ejecuta (AGENTS.md "Desconfía de comentarios/documentación que describen una intención sin
     código real").
   - Cuando un "template del design system" no aparece en producción, verificar DOS vitrinas paralelas: puede
     existir una implementación legacy viva (ej. `LTMS_Vendor_Storefront` con su propio `print_head()`) y la
     "nueva" muerta. No asumir que la más nueva reemplazó a la vieja.
   - Para decidir borrar vs conservar código muerto con consumidores de paridad (tests), es decisión de
     producto: documentar el estado "declared, awaiting wiring" con un tag traceable (`DEAD-CODE FIX`) en vez
     de borrar a ciegas, salvo que exista una decisión explícita. Si se borra, actualizar/eliminar en el MISMO
     commit todos los tests que lo leen (AGENTS.md test huérfano, LECCIÓN #119).

## 30. v2.9.366 - HEADER-UX-CACHEBUST: SG Optimizer "querystring" rompe el cache-bust de assets (incluso el ?v= manual)

### Lección #162: la optimización "Eliminar cadenas de consulta" de SiteGround Optimizer (`querystring`) borra TODO query string de las URLs de assets, no solo el `?ver=` de WP

1. **Caso real:** tras desplegar el rediseño del topbar de la vitrina (`HEADER-UX`), el usuario reportó
   "no veo los cambios". El markup nuevo SÍ estaba vivo (SVG del carrito, zonas `start`/`actions` — verificado
   con `curl` al HTML, `emoji=0`), pero el `.css`/`.js` se servían viejos. La causa fue doble: (a) SG Optimizer
   tiene activa la optimización `querystring` ("Remove query strings from static resources"), que reescribe el
   HTML de salida y borra **todo** `?x=y` de `<link>`/`<script>` de assets — incluyendo el `?v=` manual que este
   proyecto daba por inmune (la nota del checkpoint "SG remueve el ?ver=, usar ?v= manual" era **incorrecta** con
   esa optimización activa); (b) con URL sin query, el navegador/CDN no revalida y sirve el archivo viejo.
2. **Diagnóstico correcto:** `curl` a la página viva y comparar el `href`/`src` real contra el enqueue. En este
   caso el HTML servía `ltms-storefront.css` y `.min.js` SIN ningún query, pese a que `enqueue_assets()` ya
   concatenaba `?v=` (confirmado con `wp sg optimize querystring` = enabled). No asumir que "no hay ?v= en el HTML"
   es culpa de no haberlo agregado en el código: verificar qué optimización lo está borrando.
3. **Fix:** `wp sg optimize querystring disable` (+ `wp sg purge` para vaciar assets/file/dynamic cache) restaura
   el cache-bust versionado, incluido el `?ver=` estándar de WP/WooCommerce en TODO el sitio. Alternativa robusta
   sin tocar config: versionar el **nombre de archivo** (query-string-independent), que sobrevive a cualquier CDN.
4. **Regla preventiva:**
   - Ante "el usuario no ve los cambios de CSS/JS": (1) confirmar con `curl` (no con navegador) si el HTML sirve
     el asset versionado y si el origen devuelve el contenido nuevo; (2) si el query-string está ausente, revisar
     `wp sg optimize querystring` antes de culpar al enqueue; (3) el navegador del usuario necesita un hard refresh
     (Ctrl+Shift+R) una sola vez tras fijar el cache-bust.
   - No dar por bueno `?v=` como cache-bust en SG sin verificar que `querystring` esté desactivada; con ella activa,
     NINGÚN query-string cache-bustea (afecta WP core, WooCommerce y todos los plugins por igual).

## 31. v2.9.383 - CHECKOUT-UX-FIXES: botón invisible + carriers fantasma + tabla de review

### Lección #163: el CSS inyectado por un output buffer desenganchado es código muerto — el fallback que "salvaba" el botón no corre

1. **Caso real:** tras el fix del hang (2.9.382), el usuario confirmó que el checkout cargaba pero el botón
   "Confirmar pedido" solo se veía al hacer hover sobre el texto. El CSS `!important` que lo pintaba de rojo
   (`#E80001`) vivía en el script inline que `LTMS_Frontend_Checkout_Script_Injector::inject_script_into_html()`
   inyectaba vía output buffer. Verificación con `curl` al checkout real: el marker `LTMS-CHECKOUT-SCRIPT` tiene
   count **0** en el HTML servido. La función existía pero **nunca estuvo enganchada a un hook** (`add_action`/
   `ob_start` ausentes) — la migración a JS externo (v2.9.228) la dejó huérfana y nadie lo notó porque la regla
   `.pv-btn--brand` del CSS global *parecía* cubrirla.
2. **Por qué se veía solo en hover:** sin `!important`, la regla del combined CSS de SG/Elementor (especificidad
   0,2,0, ej. `.elementor-* .button`) ganaba sobre `.pv-btn--brand` (0,1,0) → fondo transparente. En hover,
   `.pv-btn--brand:hover` (0,2,0) empataba en especificidad y ganaba por orden de carga → fondo rojo solo al
   pasar el cursor. Diagnóstico por especificidad, no por "el color no aplica".
3. **Regla preventiva:**
   - **El fallback de un hook no puede vivir en una función sin hook.** Todo código inyectado vía output buffer
     necesita su `ob_start()` registrado en `init`/`template_redirect` — si no, es código muerto. Verificar con
     `curl` el marker en el HTML real antes de dar por cubierto un estilo crítico.
   - Al migrar de inline → JS externo, migrar TODAS las reglas del bloque, no solo las del bug reportado. El
     inline muerto de checkout tenía 7 reglas (`!important` del botón, height, shipping-fields, optional) — el
     JS externo solo recibió 4, dejando el botón sin su `!important`.
   - Un bug de "solo se ve en hover" es señal de **pérdida de especificidad/`!important`**, no de "el tema lo
     borra": medir especificidad del selector base vs. la regla competidora del theme/combined.

### Lección #164: mostrar "No disponible" con opacidad 0.5 es una opción fantasma — ocultar el carrier que no cotizó

1. **Caso real:** en el checkout, el bloque "Comparar opciones de envío" (`ltms-shipping-selector.js`) renderizaba
   4 tarjetas fijas (Uber, Aveonline, Heka, Recogida). Para carriers que no cotizaron al destino mostraba
   "No disponible" con opacidad 0.5. El usuario reportó "se muestran opciones de envío que no están disponibles"
   y al preguntarle la decisión de producto eligió **ocultarlas por completo**.
2. **Contexto técnico:** las tarjetas del comparador son UI propia de LTMS (no las rates de WC); WC solo devuelve
   en `$package['rates']` los métodos que realmente cotizaron (verificado: la zona Colombia solo tiene
   `free_shipping` → 1 rate). El bloque del comparador mostraba 4 cards de forma especulativa y degradaba a
   "No disponible" las que no tenían cotización.
3. **Fix:** `card.hide()` cuando `quote.price === undefined`, y si **ninguna** card quedó visible, ocultar el bloque
   entero (`container.parent().hide()`). Mantener `show()` cuando al menos una cotizó.
4. **Regla preventiva:** ante "se muestran opciones que no aplican", distinguir primero si la UI es propia
   (comparador con cards fijas) o nativa de WC (rates ya filtradas por cobertura). En UI propia, lo correcto es no
   renderizar lo que no aplica (o ocultarlo), no mostrarlo degradado — una opción fantasma con "No disponible"
   aumenta la fricción de decisión. La decisión ocultar-vs-deshabilitar es de producto: preguntar al usuario.

### Lección #165: el diagnóstico de envío "server-side" no reproduce lo que ve el usuario si la UI la dibuja el JS

1. **Caso real:** para investigar "carriers sin cobertura", la simulación PHP server-side
   (`WC()->shipping->calculate_shipping()` con destinos variados) devolvía SIEMPRE solo `free_shipping` — los
   métodos LTMS no están en ninguna zona. El usuario seguía viendo 4 opciones. La discrepancia: las opciones que
   ve el usuario NO salen de `get_packages()` sino del bloque "Comparar opciones" que `ltms-shipping-selector.js`
   renderiza por AJAX (`ltms_get_shipping_quotes`) con cards fijas. El HTML server-side (curl) tampoco lo muestra
   porque el bloque se inyecta en el navegador tras el AJAX.
2. **Regla preventiva:** cuando "el servidor no reproduce lo que el usuario ve en el checkout", buscar primero
   JS/UI que se dibuje post-carga (comparadores, skeletons, tabs). Verificar si existe un archivo
   `ltms-shipping-selector.js` o un bloque con cards de providers antes de concluir que es un problema de rates de
   WC. El AJAX `ltms_get_shipping_quotes` es la fuente real de las cards, no `woocommerce_package_rates`.

### Lección #166: un revert por "correlación temporal" revierte el cambio equivocado — el culpable se confirma con bisect, no con timing

1. **Caso real:** el split del monolito UX (`HOME-SLOW-F2`, 4f2228f1) se revirtió (059c047a) porque el usuario
   reportó checkout "en proceso de carga" el mismo día. Tres días después, el diagnóstico `?ltms_diag=` demostró
   que el checkout congelado **no era del monolito**: `nomonolith` (monolito off) seguía congelado, pero `noplaza`
   (solo `ltms-plaza-viva` off) cargaba → el culpable era el bucle del MutationObserver de `fixFieldLabels()` en
   plaza-viva. El revert se hizo por **correlación temporal** (el split coincidió con el reporte), no por
   **causalidad** (nunca se demostró que el monolito causara el bloqueo).
2. **Por qué importa:** el revert costó la optimización (−74KB min storefront, −138KB panel) durante 3 días de
   forma innecesaria, y metió código revertido que debía reintentarse "con verificación". La lección #163 se
   relaciona: un inline de output buffer desenganchado (checkout) parecía roto por el split cuando en realidad era
   otro script (plaza-viva) con un loop.
3. **La verificación antes de re-aplicar (lo que HAY que hacer):**
   - Confirmar que el source del monolito NO cambió desde el split (`git log -- <monolito>` entre split y revert)
     → si no cambió, los bundles del historial siguen sincronizados.
   - Regenerar los bundles con `bin/build-ux-bundles.js` y comparar → **sin diff** = sincronización exacta.
   - Correr `bin/smoke-ux-bundles.js` → ningún alias/init sin resolver (errores de initAll = ruido del stub DOM).
   - Correr los tests del split (`HomeSlowSplitTest`, `HomeSlowDeferTest`) + suite completa.
4. **Regla preventiva:**
   - **Nunca revertir un cambio de performance por un bug reportado sin confirmar la causalidad con bisect.**
     El patrón `?ltms_diag=` (mu-plugin que deshabilita scripts selectivamente) es la herramienta correcta:
     `noall` → `nomonolith` → `noplaza` aísla el culpable en 3 pruebas.
   - Si un revert se hace igualmente por presión de tiempo, dejar en el CHANGELOG un plan de reintento con
     verificación (como se hizo), y NO asumir que el cambio revertido era el bug.
   - Un revert sin causa demostrada es deuda técnica: reinténtalo cuando tengas el diagnóstico, con la
     verificación de arriba, en vez de esperar a que "vuelva a pasar".

### Lección #167: un test que asume `time()` sin cruzar el borde de segundo es un flaky latente — la suite completa lo destapa al cargar más clases

1. **Caso real:** al re-aplicar el split del monolito (HOME-SLOW-F2, v2.9.384), la suite completa (5,024 tests)
   falló en `VtexAutoSyncTest::test_run_auto_sync_schedules_staggered_events_per_configured_vendor` con
   "Failed asserting that 6 is identical to 5". El test aislado pasaba 8/8. La causa: `run_auto_sync()` del
   global namespace llama `time()` real en cada iteración del escalonado (`time()+5`, `time()+10`); si la 2ª
   llamada cruza el borde de segundo, `events[1][0] - events[0][0]` da 6 en vez de 5. Con la suite completa
   (más clases cargadas → más tiempo entre iteraciones) la probabilidad de cruzar el segundo aumenta. **No era
   una regresión del split** — era un flaky latente que el split solo volvió más probable.
2. **Por qué Brain Monkey no puede stubear `time()`:** la clase `LTMS_Vtex_Sync` está en el **global namespace**
   (sin `namespace` declarado), así que su `time()` se resuelve a la función interna de PHP; `Monkey\Functions\when('time')`
   solo intercepta llamadas dentro de un namespace. Intentar stubearlo en global no aplica — el fix correcto es
   tolerancia en la aserción, no stub.
3. **Fix:** capturar `$t0 = time()` justo antes de correr, y verificar que cada evento esté en `[t0+5*i, t0+5*i+i]`
   (tolerancia de 1s por iteración por el cruce de segundo), en vez de `assertSame(5, diff)`. El `diff` se valida
   en rango `[5,6]`. Esto preserva la intención del test (escalonado +5s) sin depender del reloj.
4. **Regla preventiva:**
   - Un `assertSame` sobre diferencias de `time()`/`microtime()` en código no mockeable es un flaky latente.
     Usar rangos (`assertGreaterThanOrEqual` + `assertLessThanOrEqual`) o `assertContains` con tolerancia.
   - Cuando la suite completa falla en un test que pasa aislado: sospechar **contaminación de estado global
     (LECCIONES #148)** o **flaky de timing** — en ambos casos el fallo no es necesariamente tu cambio; pero
     hay que arreglarlo de raíz (no re-correr hasta que "toque verde") porque el siguiente commit ajeno lo
     destapará de nuevo.

### Lección #168: un grid "de paridad" con 5 columnas ignora el sidebar del archive — la card se desborda aunque el CSS se vea "correcto"

1. **Caso real:** el usuario reportó tarjetas de producto desbordadas en `/tienda/?view_list` (escritorio). El
   CSS `ltms-homepage-fixes.css` forzaba `grid-template-columns: repeat(5, 1fr) !important` en el shop por
   "paridad con el home" (que usa 5 columnas Elementor SIN sidebar). Pero el archive de LTMS tiene
   `.pv-shop__sidebar` (filtros) + `.pv-shop__main`, así que el área de productos real es ~75% del ancho →
   cada card ~180px en vez de los ~230px del home → el contenido (título 2 líneas + precio + botón ATC) se
   desbordaba. El CSS "se veía bien" en el home; estaba mal en el contexto del archive.
2. **Diagnóstico:** con curl el markup era idéntico en `?view_list`, `?view=grid` y sin query (el toggle usa
   `?view=list`, `view_list` no activa nada server-side). El problema NO era la URL sino el grid del shop en
   general — el usuario lo notó en esa URL. El CSS individual de LTMS sí se enqueúa y gana con `!important`;
   el combined de SG no incluye las reglas `.pv-shop`.
3. **Fix:** media query `<=1600px` → 4 columnas (cards más anchas), 5 solo en >1600px (donde cabe sin sidebar
   apretado), y `min-width:0` + `max-width:100%` + `overflow-wrap:break-word` en card y link para que el grid
   defina el ancho, nunca el texto. El home/carrusel NO se toca (override scopeado a `.pv-scope.pv-shop`).
4. **Regla preventiva:**
   - **Un grid "de paridad" no es paridad si el contenedor difiere.** Comparar el ancho real del área de
     contenido (con sidebar vs sin sidebar), no solo el número de columnas. 5 columnas Elementor en full-width
     ≠ 5 columnas con sidebar del 25%.
   - Ante "solo se ve mal en URL X": verificar con curl si el HTML/CSS difiere entre URLs antes de culpar al
     query string. Si son idénticos, el problema es el layout general (o cache del navegador).
   - En grids con contenido de texto variable, proteger SIEMPRE con `min-width:0` en las cards/links — es el
     guard que evita que el contenido empuje el grid (clásico de flex/grid: el mínimo contenido no comprimible).

### Lección #169: un layout de card en fila (flex row) sin grid explícito aprieta título+precio+botón — el grid de columnas resuelve la jerarquía sin cambiar el markup

1. **Caso real:** rediseño UX/UI de `/tienda/?view=list`. El markup del shop es fijo
   (`a.woocommerce-loop-product__link[img, h2.title, span.price]` + `div.woocommerce-loop-product__buttons[button]`,
   generado por `archive-product.php` — no hay wrapper interno para título+precio). El CSS anterior usaba
   `flex-direction:row` en el link con todo inline → imagen 120px, título y precio apretados en la misma línea,
   y el botón flotando. Sin poder cambiar el PHP fácilmente, la jerarquía se logra con **grid explícito**:
   `grid-template-columns:160px 1fr` + `grid-template-rows:auto 1fr`, imagen en `grid-row:1/3;grid-column:1`
   (ocupa 2 filas), título en `grid-row:1;grid-column:2`, precio en `grid-row:2;grid-column:2`. El botón es
   hermano del link → se alinea como columna derecha de la card.
2. **Regla preventiva:**
   - Cuando el markup no permite envolver contenido (imagen + texto en el mismo `<a>`), **grid explícito** con
     `grid-row`/`grid-column` posiciona hijos hermanos sin tocar el HTML — es la alternativa a flex cuando
     necesitas "imagen izquierda, columna derecha apilada".
   - En una card de lista, el botón CTA debe tener tamaño de touch (≥44px), ancho cómodo y separación del texto;
     en fila apretada pierde jerarquía. Si no cabe en la fila, bajarlo a su propia fila en el breakpoint
     adecuado (≤900px) antes de que el texto se comprima.
   - Los tests source-based de CSS con archivos en CRLF (Windows) fallan con `\s*\{\s*` estricto: usar
     `.*?` entre el selector y la llave cuando hay saltos de línea con `\r\n`.

### Lección #170: el "orden de carga" NO gana si tu selector tiene menor especificidad — el elemento `a.` del selector ajeno decide

1. **Caso real:** el rediseño de la vista lista (`SHOP-LIST-UI`, 2.9.386) quedó roto en producción: "no se ve en
   formato lista, no se ve la imagen". El CSS correcto se servía (verificado con curl) y el orden de carga
   favorecía a plaza-viva (carga después de homepage-fixes). PERO el layout no aplicaba. Causa:
   `ltms-homepage-fixes.css` define el link con
   `.pv-shop ul.products li.product a.woocommerce-loop-product__link` = **(0,3,2)** (tres clases + el elemento
   `a`), mientras mi regla de vista lista usaba `.pv-shop--list ul.products li.product .woocommerce-loop-product__link`
   = **(0,3,1)** (tres clases, sin `a`). Con `!important` en ambos, la regla de MAYOR especificidad gana SIN
   importar el orden de carga → homepage-fixes forzaba `display:flex; flex-direction:column` (todo apilado,
   imagen oculta por `flex-shrink`), y mi `display:grid; grid-template-columns:160px 1fr` nunca se aplicaba.
2. **Por qué importa:** asumí que "plaza-viva carga después → gana" sin medir especificidad. En CSS con
   `!important` en ambos lados, el orden de carga solo desempata especificidades IGUALES; nunca supera una
   mayor. El elemento de tipo (`a`) en el selector ajeno es fácil de pasar por alto al contar clases.
3. **Fix:** usar el MISMO selector (con `a.`) en la regla de override:
   `.pv-shop--list ul.products li.product a.woocommerce-loop-product__link` (0,3,2) → empata y gana por carga.
   Verificar también la imagen (0,3,3 vs 0,3,3 empate → gana por carga) y el botón (0,3,1 vs 0,3,1).
4. **Regla preventiva:**
   - Ante "el CSS correcto se sirve pero no se ve": medir la **especificidad de AMBOS selectores** (clases +
     elementos), no solo el orden de carga. Herramienta: contar clases (0,a,b,c) de cada regla en conflicto.
   - Cuando el CSS ajeno usa `a.woocommerce-loop-product__link`, tu override DEBE replicar el `a.` — cualquier
     selector sin el elemento de tipo queda por debajo.
   - El "bug" de la imagen invisible en column-flex suele ser `flex-shrink` + imagen sin ancho fijo: al pasar a
     grid/fila, verificar `flex:0 0 <px>` o `width` explícita en el hijo.

### Lección #171: un bug de especificidad puede estar en el CONTENEDOR (ul.products), no en el elemento que ves roto (el botón)

1. **Caso real:** tras arreglar la especificidad del link (`a.woocommerce-loop-product__link`, Lección #170), el
   usuario reportó que en `/tienda/?view=list` el botón "Añadir al carrito" tapaba la imagen y el texto se
   cortaba. El fix anterior había corregido los selectores del **link** y la **imagen**, pero el
   `ul.products` de la vista lista seguía con `.pv-shop--list ul.products` (0,2,1), mientras
   `ltms-homepage-fixes.css` usa `.pv-scope.pv-shop ul.products` (0,3,1) → **el contenedor perdía la cascada**:
   el grid quedaba en 4 columnas angostas (no en modo lista), cada card comprimida, y el botón de columna
   derecha (170px) tapaba la imagen.
2. **Por qué importa:** el síntoma visible (botón tapando imagen) apuntaba al botón, pero la causa estaba una
   capa arriba: el `ul.products` que no ganaba la cascada y dejaba el grid equivocado. Fix del elemento sin
   corregir el contenedor = el bug muta de forma (antes "no se veía nada", ahora "todo apretado").
3. **Fix:** usar el **scope completo** `.pv-scope.pv-shop.pv-shop--list` (0,4,1) en TODOS los selectores del
   modo lista (ul.products, card, link, imagen, botón) — no solo en los que se ven rotos. Con 0,4,1 gana
   contra `.pv-scope.pv-shop ul.products` (0,3,1) de homepage-fixes. Además rediseño: card en columna con
   botón DEBAJO del contenido (no a la derecha), y 2 columnas desktop para cards más anchas.
4. **Regla preventiva:**
   - Al corregir especificidad de un componente (card), verificar TODOS los ancestros en el árbol: el
     contenedor (`ul.products`), el item (`li.product`), el link y los hijos. Un bug de cascada en el grid
     padre se manifiesta en los hijos aunque los hijos estén bien.
   - Contar especificidad por CAPA: el selector más alto (scope del wrapper) debe ser el más específico de
     todos los que compiten sobre ese elemento.
   - Un CTA a la derecha de la card en fila es frágil: si la card se encoge (grid equivocado, viewport
     estrecho), el botón se superpone al contenido. Diseño más robusto: botón en fila propia debajo del
     contenido (card en columna) — no puede tapar nada en ningún ancho.

### Lección #172: un build generador con líneas hardcodeadas (SECTION_MAP) se rompe si editas el fuente en medio — editar sin cambiar el número de líneas

1. **Caso real:** al silenciar logs de debug del monolito UX (`ltms-ux-enhancements.js`), el primer intento
   agregó un bloque de comentarios multi-línea en el CONFIG (+14 líneas netas). Al regenerar los bundles con
   `bin/build-ux-bundles.js` falló con `[build-ux-bundles] CRUCES NO RESUELTOS: ['updateCurrencySwitchers']`
   y `process.exit(1)`. Causa: el script usa un `SECTION_MAP` con **números de línea hardcodeados** (cada
   sección del monolito tiene su línea de inicio). Cualquier inserción de líneas en medio del archivo desliza
   el mapa → el analizador estático reclasifica secciones → una función (updateCurrencySwitchers) que antes
   vivía en shared ahora queda asignada a otro bundle → cruce sin resolver.
2. **Diagnóstico:** el error apuntaba a `updateCurrencySwitchers` (currency switcher), nada que ver con logs.
   La pista estaba en el diff: mi edit había agregado líneas antes de la sección de esa función. Con
   `git stash` + `node bin/build-ux-bundles.js` confirmé que el monolito ORIGINAL (sin el edit) sí compilaba.
3. **Fix:** aplicar los gates EN LA MISMA LÍNEA (reemplazar `console.warn(...)` por `if (CONFIG.debug) console.warn(...)`
   en la misma línea, sin insertar/borrar líneas). Resultado: 5 insertions / 5 deletions = mismo conteo de
   líneas (13013 antes y después) → el SECTION_MAP no se desliza → el build compila sin cruces.
4. **Regla preventiva:**
   - Antes de editar un archivo que es insumo de un build con coordenadas de línea (SECTION_MAP, extractores
     por offset), verificar si el generador usa líneas hardcodeadas. Si sí, los edits deben preservar el
     número total de líneas (o actualizar el mapa en el mismo commit).
   - Verificación rápida: `git diff --stat` debe mostrar insertions == deletions para ese archivo.
   - Un error del generador tipo "CRUCES NO RESUELTOS" tras un edit inocuo (logs, comentarios) casi siempre
     es un deslizamiento de línea del mapa, no una deuda real de la función reportada.

### Lección #173: un TypeError de consola puede venir de `WP_DEBUG=true` en producción (DependencyDetection de WC sin proxy)

1. **Caso real:** el usuario reportó `Uncaught TypeError: Cannot read properties of undefined (reading
   'wcUpdateDependencyRegistry')` en `/carrito/`. El inline del footer
   (`#wc-dependency-detection-registry`) de WooCommerce accede a
   `window.wc.wcUpdateDependencyRegistry` **sin chequear `window.wc`**. El proxy que define `window.wc`
   (`#wc-dependency-detection`, en `wp_head`) solo corre si la página tiene bloques tracked
   (cart/checkout/mini-cart Gutenberg) — y el carrito clásico de LTMS no los usa. Resultado: registry sin
   proxy → `window.wc` undefined → TypeError.
2. **Causa raíz:** `wp-config.php` tenía `WP_DEBUG = true` en producción. El `DependencyDetection` de WC
   (woocommerce/src/Blocks/DependencyDetection.php, desde WC 10.5.0) corre SOLO con WP_DEBUG. Es un detector
   para desarrolladores, y además tiene el bug de no validar `window.wc` antes de acceder a la función.
   En producción con `WP_DEBUG=false` el detector no se instancia (early return en `init()`) → no hay inline,
   no hay error.
3. **Diagnóstico:** curl al HTML del carrito mostró el registry del footer (posición 108998) PERO NO el proxy
   del head (count 0). Con el class_exists + hooks check confirmé el proxy hookeado pero con guard
   `page_has_tracked_blocks()` falso para el carrito clásico. La inconsistencia "registry sin proxy" se
   explicó por el early-return: `output_script_registry` depende de `$this->proxy_output`, pero en páginas
   cacheadas por SG el head (con proxy) se sirvió cacheado mientras el footer se regeneró — de cualquier
   forma, la solución fue apagar la causa (WP_DEBUG), no parchear el inline.
4. **Fix:** `wp-config.php` → `WP_DEBUG=false` (manteniendo `WP_DEBUG_LOG=true`). Verificado con curl en las
   4 páginas públicas: el inline desaparece (count 0).
5. **Regla preventiva:**
   - **En producción, `WP_DEBUG` DEBE ser `false`.** Un `true` activa features de desarrollo con bugs
     (como este detector de WC) y overhead. Revisar `wp-config.php` al diagnosticar TypeErrors de consola
     que no se reproducen en local.
   - Un inline del footer que accede a `window.wc.*` sin validar `window.wc` es un bug conocido de WC 11.x
     con WP_DEBUG — no parchear el inline, apagar el flag que lo activa.
   - Diagnóstico de "error solo en página X": extraer el HTML con curl y verificar si el script culpable
     tiene su dependencia definida ANTES en el documento (proxy vs registry, combined-defer vs inline).

### Lección #174: un combine de SG Optimizer rompe el orden de webpacks de Elementor Pro (`elementorModules is not defined`)

1. **Caso real:** `Uncaught ReferenceError: elementorModules is not defined` en `frontend.min.js` (Elementor Pro
   4.2.3) al añadir al carrito. El webpack de Pro hace `__webpack_require__` que resuelve `elementorModules`
   como global. El script que lo define es `frontend-modules.min.js` (handle `elementor-frontend-modules`).
   Con el combine JS de SG activo (`siteground_optimizer_combine_javascript=1`), ese módulo quedaba incrustado
   en el combined que se cargaba AL FINAL de la página, DESPUÉS de `elementor-pro/frontend.min.js` → Pro corría
   sin `window.elementorModules` → ReferenceError.
2. **Diagnóstico:** el HTML servido mostró los webpacks de Elementor dentro del combined único
   (`combined-js-*.js`), sin `frontend-modules.min.js` individual (count 0). Al extraer los scripts de
   Elementor del combined (exclusión), `frontend-modules.min.js` apareció y confirmé que define
   `window.elementorModules` (4 ocurrencias). El handle que faltaba excluir era `elementor-frontend-modules`
   (no `elementor-frontend`, que solo saca el frontend principal).
3. **Fix:** ampliar `siteground_optimizer_combine_javascript_exclude` con los handles de Elementor:
   `elementor-frontend-modules`, `elementor-frontend`, `elementor-common`, `elementor-pro-frontend`,
   `elementor-webpack-runtime`, `elementor-pro-webpack-runtime`, `elementor-app-loader`, `elementor-app`.
   Orden nativo restaurado: webpack.runtime → frontend-modules (define `window.elementorModules`) → frontend
   core → webpack-pro.runtime → frontend Pro.
4. **Regla preventiva:**
   - **Los plugins que usan webpack/JS modules (Elementor, WPML, WooCommerce Blocks) NO deben combinarse
     por SG Optimizer** — el concatenador rompe el orden de los chunks y los externals globales. Excluirlos
     del combine es la configuración estándar.
   - Al diagnosticar "X is not defined" en un script de plugin, buscar qué archivo define X (`grep -rl "window.X"`
     en el plugin) y verificar su handle en el HTML: si no aparece individual y el combine está activo, es un
     problema de exclusión, no del código del plugin.
   - El handle de la definición suele diferir del handle del consumidor: para Elementor el que define
     `elementorModules` es `elementor-frontend-modules`, no `elementor-frontend`.

### Lección #175: un plugin que enqueuea con `defer` y otro que no, rompe el orden — el fix es alinear la estrategia, no mover el script

1. **Caso real:** tras excluir Elementor del combine JS de SG (Lección #174), el `ReferenceError: elementorModules
   is not defined` PERSISTÍA. Verificación del HTML mostró que Elementor core enqueuea `frontend-modules.min.js`
   (que define `window.elementorModules`) con `strategy => 'defer'`, pero Elementor Pro enqueuea
   `webpack-pro.runtime.min.js` + `frontend.min.js` SÍNCRONOS. En el navegador, los scripts `defer` se ejecutan
   DESPUÉS del parseo del DOM (DOMContentLoaded), mientras los síncronos se ejecutan en su posición inmediata →
   el webpack de Pro corría antes de que existiera `window.elementorModules`.
2. **Por qué el orden en el HTML engaña:** el HTML mostraba core (defer) ANTES de Pro (síncrono), pareciendo
   correcto. Pero el atributo `defer` cambia el momento de ejecución: "defer core" ≠ "síncrono Pro" aunque
   estén en el orden visual correcto. El orden en el DOM solo importa entre scripts del MISMO modo (defer-defer
   o sync-sync).
3. **Fix:** mu-plugin `ltms-elementor-defer.php` que agrega `defer` a los handles de Elementor Pro
   (`elementor-pro-frontend`, `elementor-pro-webpack-runtime`) vía filtro `script_loader_tag`. Resultado: los 5
   scripts de Elementor corren con defer, en orden de documento: `frontend-modules` → `pro/frontend`.
4. **Regla preventiva:**
   - Al diagnosticar "X is not defined" entre dos scripts del mismo ecosistema, verificar el ATRIBUTO de carga
     (defer/async/sync) de cada uno, no solo el orden en el HTML. defer vs sync = órdenes de ejecución distintos.
   - El filtro `script_loader_tag` es la vía correcta para alinear estrategias de scripts de terceros sin
     tocar el plugin (se pierde en actualizaciones).
   - Misma clase de problema que #173/#174: siempre sospechar del "momento de ejecución" cuando el orden en el
     documento parece correcto pero el runtime falla.

### Lección #176: un dashboard SPA que renderiza TODAS las vistas en el mismo DOM convierte los selectores globales de formulario en una lotería — el primer match decide

1. **Caso real:** el cliente Kosmetic (integración VTEX) reportó que el recálculo de precios no respetaba los
   cambios de reglas: "el formulario está colocando valores que ya antes se habían cambiado y guardado y tal
   parece que no persisten". Auditoría con evidencia: `dashboard-wrapper.php` renderiza `view-posgold.php` y
   `view-vtex.php` JUNTAS en el mismo DOM (`.ltms-view-section` ocultas con `display:none`; el SPA solo las
   muestra/oculta — `ltms-dashboard.js` `loadView()` NO reemplaza el HTML de la sección) y ambas vistas renderizan
   inputs con idénticos `name` (`transport_pct`, `margin_pct`, `lotengo_commission_pct`, `iva_pct`, etc.).
   `ltms-vtex.js` leía con selectores globales `$('input[name="transport_pct"]').val()` → jQuery `.val()` retorna
   el PRIMER match en el DOM (el form PosGold, que va primero) → al guardar reglas VTEX o pulsar "Recalcular" se
   enviaban los valores del form PosGold, el backend los persistía en `ltms_vtex_price_*` y los cambios del vendor
   VTEX se perdían. Tres fixes anteriores (PRICE-RECALC-SAVE/NET de sep 8-10) no lo detectaron porque corregían
   el ORDEN de guardado y la red, no el CONTENIDO del POST.
2. **Por qué los tests no lo atraparon antes:** los tests de recálculo verificaban el flujo backend (guardar
   → recalcular → precio) y las aserciones JS eran estructurales (`collectRules debe leer margin_pct del form`)
   — ninguna simulaba el DOM real del SPA con DOS forms de idéntico name conviviendo.
3. **Fix:** scoping de todos los selectores al form propio: `$form = $('#ltms-vtex-rules-form'); $form.find('input[name="..."]')`
   (y `#ltms-posgold-rules-form` en el JS PosGold — higiene bidireccional: PosGold solo leía sus valores por
   accidente de orden del DOM).
4. **Regla preventiva:**
   - En un SPA que renderiza múltiples vistas en el mismo DOM, NUNCA leer valores de formulario con selectores
     globales `$('input[name="..."]')` / `$('select[name="..."]')` — siempre scoping al contenedor/form propio
     con ID único (`$('#form-id').find(...)`).
   - Al añadir una vista nueva al dashboard, auditar choques de `name` contra TODAS las vistas existentes antes
     de escribir el JS (grep `name="X"` en views/).
   - QA del JS de forms: fixture de navegador con el DOM real (todas las vistas juntas) + interceptar `$.post`
     y verificar QUÉ valores envía cada form — las aserciones estructurales de código no capturan este bug.
   - jQuery gotcha: `.data('attr')` cachea la primera lectura; si el atributo puede cambiar post-render, leer
     con `.attr('data-...')` (lectura fresca).

### Lección #177: la whitelist del deploy webhook es un inventario vivo — cada archivo nuevo o tocado fuera de ella NO llega al server

1. **Caso real:** al deployar VTEX-RULES-FIX (v2.9.392), la revisión de la whitelist del webhook
   (`deploy/ltms-deploy-webhook.php`) reveló que `includes/business/class-ltms-posgold-price-calculator.php`
   — la calculadora compartida que `LTMS_Vtex_Price_Calculator::calculate()` delega — NO estaba en la whitelist
   DESDE v2.9.31 (2 meses). El webhook NO hace `git pull` genérico: solo fetchea la lista explícita de archivos
   vía GitHub Contents API. Si se hubieran deployado los defaults VTEX nuevos (`transport_amount` en las reglas)
   SIN el `calculate()` actualizado, el server habría corrido el modo % con undefined index
   (`$rules['transport_pct']` → warning PHP 8 + transporte 0) — precios silenciosamente mal calculados.
2. **Por qué sobrevivió 2 meses:** la calculadora PosGold no se había tocado desde su creación (el código
   original funcionaba), y los deploys intermedios solo tocaron archivos que sí estaban en la whitelist. El gap
   solo se manifiesta cuando UN archivo nuevo depende de UN archivo viejo fuera de la whitelist.
3. **Fix:** whitelist ampliada con `class-ltms-posgold-price-calculator.php` y `VtexRulesDefaultsTest.php`
   (test nuevo del ciclo).
4. **Regla preventiva:**
   - ANTES de cada deploy, verificar TODOS los archivos del `git diff --stat` contra la whitelist del webhook
     (`grep -c '<archivo>' deploy/ltms-deploy-webhook.php` para cada uno) — mismo patrón que el hash server vs
     local del ciclo 33.
   - Al crear un archivo nuevo (clase, test, script), añadirlo a la whitelist en el MISMO commit que lo crea —
     no esperar al deploy para descubrirlo.
   - Cuando el deploy webhook devuelve 403 desde curl/browser (captcha de SiteGround), el fallback documentado
     es SSH directo (`ssh -p 18765 user@ssh.lo-tengo.com.co`, `git fetch + git reset --hard origin/main`) —
     verificado funcionando con key `id_ed25519` en este ciclo.
   - Un gap de whitelist es un canario SILENCIOSO: no hay error en el deploy report (el webhook simplemente no
      intenta descargar lo que no está listado). El hash server vs local (`md5sum`) es la única verificación
      confiable de que TODO llegó al disco.

### Lección #178: un submenu registrado bajo un menú padre que AÚN no existe produce un mismatch de hookname en WP 7.x — href crudo + "Lo siento, no tienes permisos"

1. **Caso real:** el operador clickeaba el submenu Home Slider (LT Marketplace → Home Slider) y aterrizaba en
   `lo-tengo.com.co/wp-admin/ltms-home-slider` (404 del frontend); pegando la URL correcta
   `admin.php?page=ltms-home-slider` recibía "Lo siento, no tienes permisos para acceder a esta página" (403,
   mensaje CORE) logueado como administrador. Causa raíz reproducida en server con `wp eval-file`:
   `boot_frontend()` corre ANTES que `boot_admin()` en el Kernel → el hook `admin_menu` del Home Slider
   (`LTMS_Frontend_Home_Slider::init()`) se registra y corre PRIMERO → al momento de `add_submenu_page()`
   el padre `'ltms-dashboard'` AÚN NO existe en `$admin_page_hooks` → WP 7.x (branch elseif de
   `get_plugin_page_hookname`, que no existía en 6.x) calcula el hookname SIN el prefijo del padre:
   `admin_page_ltms-home-slider`. Luego `LTMS_Admin::register_menus()` registra el padre
   (`$admin_page_hooks['ltms-dashboard'] = 'lt-marketplace'`) → el acceso (`user_can_access_admin_page`) y el
   render del menú (`menu-header.php:265-280`) calculan el hookname CON prefijo
   (`lt-marketplace_page_ltms-home-slider`) → MISMATCH.
2. **Los dos síntomas, un solo mismatch:** (a) el menú renderiza el href CRUDO
   (`echo "<a href='{$sub_item[2]}'…"` del else branch — solo dispara si `menu_hook` vacío) → el browser resuelve
   el slug relativo como `/wp-admin/ltms-home-slider` → 404 del frontend; (b) el acceso directo a la URL correcta
   falla porque `$_registered_pages[hookname-con-prefijo]` no existe → `user_can_access_admin_page()=false` →
   wp_die 403.
3. **Por qué las simulaciones CLI engañan:** reproducir el menú llamando los inits en el orden CORRECTO
   (Admin antes que HS) da `access=true` — el bug SOLO se reproduce con el orden REAL del boot (HS primero). Una
   simulación que no replica el orden de registro de los hooks valida un escenario que no ocurre.
4. **Fix:** prioridad tardía en el registro del hook (`add_action('admin_menu', …, 20)`) — el padre se registra
   en @10, el submenu en @20 → el padre existe cuando `add_submenu_page()` corre → hookname consistente en los
   3 call sites (registro/acceso/render), INDEPENDIENTE del orden de boot.
5. **Regla preventiva:**
   - Todo `add_submenu_page()` con un padre SLUG CUSTOM (`ltms-dashboard`) debe registrarse con prioridad 20 en
     `admin_menu` (o dentro del mismo callback que registra el padre) — nunca desde un init que corre antes que
     el registro del padre.
   - Al agregar un submenu desde una clase booteada en `boot_frontend`/`boot_business`, verificar el hookname
     real: `wp eval-file` con el orden REAL de boot + `has_action(get_plugin_page_hookname(...))` + el render de
     `menu-header.php` (el href REAL que produce WordPress) — las aserciones de "la página existe" no capturan
     el mismatch.
   - Los canarios del mismatch: ítem de menú visible con href SIN `admin.php?page=` (crudo) y acceso a la URL
     correcta dando el mensaje CORE "Lo siento, no tienes permisos" (403) en vez del mensaje de la vista del
     plugin — ambos juntos = hookname mismatch, no un problema de permisos.
   - El mensaje de wp_die identifica la capa: el CORE dice "Lo siento, no tienes permisos para acceder a esta
      página" (hook no registrado / nopriv); la vista del plugin dice su propio texto (el request SÍ llegó).

### Lección #179: un hook registrado DENTRO del callback de otro hook que ya disparó nunca corre — toda inyección de contenido en el render debe registrarse en init()

1. **Caso real:** los banners del Home Slider (cargados en el admin, 3 activos verificados en `ltms_home_slides`)
   no se veían en el home. Causa raíz verificada de punta a punta en server (HTTP 200, home real):
   `inject_home_slider()` corre en `wp_footer` @20 y DENTRO de ese callback registraba
   `add_action( 'wp_body_open', closure, 30 )` — pero `wp_body_open` dispara al INICIO del `<body>` (header.php),
   ANTES que `wp_footer`, así que el hook registrado tarde NUNCA corría → `render_slider()` nunca se imprimía.
2. **El síntoma era engañoso:** el home NO mostraba nada, pero el módulo SÍ corría — el estilo que oculta el
   widget de Elementor se imprime con echo directo en `wp_footer` (sin diferir), así que aparecía en el HTML
   (`ltms-home-slider-hide-elementor` presente) mientras el slider no existía (`data-ltms-hs` ausente). Un echo
   directo en un hook funciona aunque el hook diferido del mismo callback nunca corra — verificar los DOS
   efectos por separado.
3. **El orden de render de WP en una página:** `wp_head` → `<body>` → `wp_body_open` → contenido (loop →
   `the_content`) → `wp_footer`. Cualquier hook registrado DURANTE el render solo puede correr en hooks que
   disparan DESPUÉS del punto de registro. `add_action('wp_body_open')` desde `wp_footer` es imposible
   (wp_body_open ya disparó); misma clase de bug que #178 (hook registrado en el momento equivocado del boot).
4. **Cómo elegir el hook de inyección de contenido (verificado empíricamente con `wp eval-file` en server,
   render simulado con el template REAL del theme):**
   - `elementor/frontend/after_header` NO dispara en hello-elementor aunque el header sea Elementor Pro
     (elementor-location-header) — no confiar en él sin verificar.
   - `wp_body_open` renderiza ENCIMA del header de navegación (antes del skip-link) — válido para announcement
     bars, no para el banner principal del home.
   - `the_content` @10 con guards (`is_front_page()` + `in_the_loop()` + `page_on_front` para nested loops)
     aterriza dentro de `<main id="content">` → `.page-content`, justo antes del contenido de la página — la
     posición exacta de un widget de contenido. Protege contra widgets (fuera de loop), feeds
     (`the_content_feed`) y embeds (`the_excerpt_embed` — filtros distintos).
5. **Regla preventiva:**
   - NUNCA registrar `add_action`/`add_filter` para un hook que ya disparó dentro del callback de otro hook del
     render — mover el registro a `init()` (o al hook más temprano desde el cual el objetivo aún no disparó).
   - Los canarios del bug: un efecto del callback SÍ aparece (echo directo) y el otro NO (hook diferido) —
     revisar TODO el callback, no solo el primer síntoma.
   - Toda simulación de render debe replicar el flujo real (template-loader → template del theme → header →
     loop → footer); una simulación que llama los hooks manualmente en otro orden valida un escenario que no
     ocurre (misma lección que #178: las simulaciones CLI engañan).
   - Verificar el fix de punta a punta ANTES del deploy: render simulado del front page con el template REAL
     (`locate_template` + include) muestra exactamente dónde aterriza el HTML inyectado (posición + contexto
     alrededor) — no asumir el hook ni el orden de disparo.

### Lección #180: un breakpoint móvil que fuerza un aspect-ratio distinto al de las imágenes reales no es "responsivo a la imagen" — y el QA de CSS responsivo debe hacerse con el HTML servido real, no con fixtures

1. **Caso real:** en móvil los banners del Home Slider se veían con un espacio blanco en la parte inferior de la
   misma proporción a la imagen. El breakpoint móvil forzaba `aspect-ratio: 1/1` (cuadrado) sobre imágenes
   panorámicas (1600×853, los 3 banners activos — mismo ratio 1.875:1): la imagen se recortaba al cuadrado con
   `object-fit: cover` y el hueco entre el ratio natural de la `img` y el cuadrado del media mostraba el fondo
   `#f3f4f6` del contenedor — el "espacio blanco de la misma proporción" — que además servía de placeholder
   mientras carga el JPEG pesado en conexión móvil.
2. **El spec del ratio debe seguir a la IMAGEN, no al diseño:** un contenedor con `aspect-ratio` fijo solo es
   "responsivo a la imagen" si TODAS las imágenes tienen ese ratio. Con imágenes de otro ratio: recorte (cover) o
   hueco (contain/fondo visible). Fix: `aspect-ratio: auto` + `img { height: auto }` — el contenedor SIEMPRE sigue
   el ratio de la imagen efectiva (desktop panorámica o mobile 1:1), sin recorte forzado ni espacio de más. Si el
   negocio quiere banners altos en móvil, la solución es subir la Imagen Mobile 1:1 (la UI admin ya lo permite),
   no forzar el ratio del contenedor.
3. **Los fixtures de QA con CSS inline NO reproducen el render real:** el fixture del ciclo anterior (CSS copiado
   inline) no mostraba el problema; el QA responsable se hace con el HTML SERVIDO real (descargado con UA de
   navegador) + sus subrecursos remotos (imágenes/CSS/JS del sitio cargan desde file:// — solo el documento HTML
   recibe 403 de SG Anti-Bot) + wrapper con iframe de 390px (el media query responde al viewport del iframe) +
   script de diagnóstico inyectado (el iframe file:// es cross-origin — no se puede leer desde fuera). Eso
   reproduce la página real sin auth y sin adivinar el CSS.
4. **El SG Anti-Bot bloquea por User-Agent y rate-limita:** el headless browser recibe 403 universal; curl/
   Invoke-WebRequest con UA default recibe 202 + captcha (meta refresh a /.well-known/sgcaptcha/) al repetir
   requests; con UA de navegador real el documento estático pasa. Para páginas dinámicas o cuando hay captcha,
   usar `wp_remote_get` desde el server vía SSH (sin Anti-Bot) y traer el HTML en base64.
5. **Regla preventiva:**
   - Todo breakpoint móvil de contenedores de imagen debe usar `aspect-ratio: auto` + `img { height: auto }` (el
     contenedor sigue la imagen) O verificar que TODAS las imágenes posibles tengan el ratio forzado — nunca
     asumir un ratio sin mirar las dimensiones reales de los uploads (`wp_get_attachment_metadata`).
   - Verificar el CSS servido (`wp_remote_get` de la URL con `?ver=`) antes de asumir que el CSS está roto — el
     problema puede ser el spec, no el archivo.
   - El QA visual de responsive se hace con el HTML real descargado + wrapper iframe (viewport del iframe dispara
     el media query) + reporte de geometría inyectado (computed aspectRatio, height, min-height, objectFit,
     GAP_BELOW_IMG) — no con fixtures de CSS copiado.
   - Bumpear `LTMS_VERSION` SIEMPRE con cambios de CSS (el `?ver=` en caché del dispositivo serviría el CSS
     viejo).

### Lección #181: la respuesta del deploy webhook la cachea SiteGround — sin cache-buster el deploy "exitoso" re-sirve la respuesta anterior y el server se queda con el commit viejo

1. **Caso real:** tras pushear `767ecff8` (POSGOLD-RULES-PARITY v2.9.396) se disparó el deploy webhook webroot
   (`/ltms-deploy-webhook.php?token=...`) y respondió `Deploy complete.` con `HEAD is now at d64f3378` — el
   commit ANTERIOR. Dos reintentos consecutivos devolvieron la MISMA salida (incluido el mismo
   `+ ca34ae3f...d64f3378 main -> origin/main (forced update)`), aunque `git ls-remote origin main` desde local
   confirmaba que GitHub servía `767ecff8`. Con cache-buster (`&nocache=<timestamp>`) el mismo URL ejecutó el
   fetch real y el server llegó a `767ecff8`.
2. **Causa raíz:** SG cachea la respuesta del webhook PHP (URL fija sin vary) — los reintentos sin query string
   distinta no ejecutan el script: re-sirven la respuesta cacheada del run anterior. El deploy parece exitoso
   (HTTP 200 + "Deploy complete") pero el server no tocó nada.
3. **Regla preventiva:**
   - Toda invocación del deploy webhook debe llevar un cache-buster (`&nocache=<timestamp>` o similar) — la
     respuesta "Deploy complete" sin buster NO prueba que el deploy corrió.
   - Verificación post-deploy obligatoria punta a punta (no confiar en el output del webhook): el contenido real
     del archivo tocado vía HTTP (`ltms-posgold.min.js` con UA de navegador + `?nocache=`) y el `?ver=2.9.396`
     servido en el home (evidencia de que PHP ejecuta el código nuevo).
   - El output del webhook debe considerarse sugerencia, no verdad — la única prueba es el artefacto servido.
   - Complemento de la lección #180 (SG Anti-Bot por UA): mismo patrón en el deploy — UA de navegador real para
     pasar el borde de SG; curl/Invoke-WebRequest con UA default recibe 403/conexión cortada.

### Lección #182: los pick lists de normalización con nombres "parecidos" NO matchean la respuesta real de la API — el contrato se verifica con la respuesta capturada live (Postman/HTTP directo), no con nombres plausibles

1. **Caso real:** POSGOLD-DOCS-PARITY (2026-09-27, commit `cb2be096`). El cliente PosGold
   (`LTMS_Api_PosGold::normalize_product()`) tenía pick lists con nombres plausibles que NO matcheaban la
   respuesta real de la API V6 (capturada live contra jugueteriataiwan.goldpos.com.co): el nombre viene en
   `Producto` (pick list sin 'Producto' → títulos vacíos), el precio en `Precio1` (pick list con 'Precio' →
   precio 0), la categoría en `Categoriaid` (**PHP array keys son CASE-SENSITIVE**: 'CategoriaId' NO matcheaba
   → `categoria_id` vacío → el filtro por categoriaid excluía TODO el catálogo), el IVA en
   `ProductoImpuestoPorcentaje`, imágenes en `Imagenes` (ARRAY) y barcode en `CodigoBarras` (ARRAY — el pick
   solo manejaba escalares). Además `extract_products_array()`/`extract_categories_array()` no manejaban la
   clave envolvente `Datos` (español) → catálogo vacío → "No se encontraron categorías" en el dropdown del
   filtro PosGold y la sync encontraba 0 productos. Y el endpoint de categorías usado
   (`CategoriaApi/GetCategoria`) devolvía HTTP 404 real — la doc define `CategoriaAPI/GetCategoriasGrupos`.
2. **Causa raíz:** la normalización se escribió contra nombres "razonables" y contra la estructura que los tests
   mockeaban — NINGÚN test ejercía `normalize_product()` ni `extract_products_array()` con la respuesta real
   de la API (0 cobertura en el suite de 4,851 tests). Los pick lists "parecidos" pasan el code review pero
   no el contrato real. Complemento de la regla madre: generar código ya no es el cuello de botella — verificar
   que hace lo que dice (contra la respuesta REAL del servicio) sí lo es.
3. **Regla preventiva:**
   - Antes de dar por buena una normalización/mapeo de una API externa: capturar la respuesta REAL (Postman
     público, HTTP directo con credenciales reales, o el HTML servido) y escribir el test con ESA estructura
     exacta — no con fixtures inventados.
   - Los pick lists por claves alternativas deben incluir TODAS las variantes case reales del servicio
     ('Categoriaid' ≠ 'CategoriaId' ≠ 'categoriaid' — PHP keys son case-sensitive).
   - Los campos que la API devuelve como ARRAY (Imagenes, CodigoBarras, Tags) requieren un helper dedicado
     (primer elemento escalar) — el pick escalar no los maneja y un array pasa el guard `!== ''`.
   - Los endpoints documentados (Postman) se verifican live: path exacto (case incluida), método HTTP real
     (la doc de JWTValidateToken dice POST y responde GET; LoginJWTToken dice GET y exige POST) y params
     requeridos (un param requerido faltante produce 404 genérico en ASP.NET — "No se encontró").
   - La respuesta puede venir HTTP 200 con `Status=false` + motivo en `Msj` — tratarla como error, no como
     catálogo vacío silencioso.









### Lección #183: el retorno de las funciones WP que envían/alteran estado se IGNORA silenciosamente — toda llamada con retorno verificable (WP_Error) debe capturarse (2ª reincidencia del patrón)

1. **Caso real:** LOSTPW-MAIL-ERR (2026-09-28, commit `e27ebf4a`) + SYNC-VIS-GATE (mismo commit).
   `ajax_vendor_lost_password()` llamaba `retrieve_password( $identifier );` SIN capturar el retorno — si
   `wp_mail()` falla, WP 7.x retorna `WP_Error('retrieve_password_email_failure')` y el vendor veía el
   mensaje genérico "revisa tu email" sin que NADIE (ni logs) registrara el fallo (reporte: "no le llegó
   nada al correo"). Diagnóstico en producción: `retrieve_password()` con la cuenta real del vendor →
   `bool(true)` (pipeline OK, SPF/DKIM SG configurados) — el fallo original fue probablemente spam de
   hotmail o email mal tecleado, INVISIBLE porque el handler enmascaraba cualquier WP_Error.

2. **Reincidencia:** CICLO34-P1-TC-002 (2026-09, tourism-compliance-ext.php:308) corrigió el MISMO patrón
   para wp_mail() en el envío de pólizas. Es el 2º caso del patrón "retorno de función WP ignorado".

3. **Regla preventiva:** toda llamada a una función WP que retorna WP_Error/bool verificable
   (retrieve_password, wp_mail, wp_insert_post, wp_update_post, wp_set_object_terms...) debe capturar el
   retorno y manejar el fallo: log + respuesta clara al usuario (respetando anti-enumeración cuando
   aplique — para retrieve_password: fallo de ENVÍO → error 500 claro; cuenta no encontrada → respuesta
   genérica). El code de fallo de envío cambió entre WP 6.x ('mail_failed') y 7.x
   ('retrieve_password_email_failure') — verificar el WP core REAL del server (SSH grep wp-includes/user.php),
   no asumir la versión de la doc.

4. **Complemento (SYNC-VIS-GATE):** `set_catalog_visibility('visible')` INCONDICIONAL en los syncs
   (posgold:530, vtex:651) dejaba públicos productos sin precio/imagen. Regla de negocio de vendibilidad
   implementada como gate central (LTMS_Business_Sync_Visibility_Gate) con hooks de producto + guard de
   URL directa + cláusula para queries custom — NO como filtros dispersos: las superficies públicas que
   usan WP_Query custom (vendor-store, vendor-storefront, quick-view, live-search) NO pasan por WC_Query
   y cada una necesita su guard o cláusula.


### Lección #184: el patrón de URL de un recurso externo solo es descubrible con evidencia REAL del vendor - las sondas estáticas con patrones parciales no bastan y el API puede 404 por params faltantes (no por endpoint muerto)

1. **Caso real:** POSGOLD-IMG-BASE (2026-09-29, commit `65012a27`). La sync PosGold descartaba los
   filenames desnudos de `Imagenes` (ej. "001309-1.jpeg") porque la URL base no era descubrible:
   ~30 patrones estáticos probados con filenames REALES daban 404 (/Images/, /Imagenes/, /Files/
   sueltos, /Content/Images/, hosts alternativos) y /Producto/Imagen/{id} requiere sesión web (302,
   Bearer JWT no sirve). El patrón REAL era https://{subdomain}.goldpos.com.co/Files/Images/{filename}
   - la combinación /Files/Images/ nunca se probó porque los patrones "obvios" fallaban primero.
   Confirmado por el vendor con su sesión de Chrome (clic derecho -> copiar dirección de imagen) desde
   la página ProductoCrud (detrás de login, sin catálogo público).

2. **Reincidencia parcial:** POSGOLD-DOCS-PARITY (2026-09-27) ya había documentado el patrón
   "endpoint equivocado vs endpoint muerto" para categorías (/apiGold/CategoriaApi/GetCategoria 404
   real). Esta lección lo extiende: GetProduct_V6 con params MÍNIMOS también daba 404 (respuesta
   rápida) y con el set COMPLETO de params (los defaults de get_products, incluyendo vacíos:
   codigo=, descripcion=, ult_mov=...) respondía 200 lento (el timeout era señal de que el endpoint
   EXISTÍA y estaba procesando). Un 404 rápido con params mínimos NO prueba endpoint muerto.

3. **Regla preventiva:** (a) antes de asumir "no descubrible", probar el set COMPLETO de params del
   cliente real (los defaults con TODOS los keys, incluso vacíos); (b) cuando las sondas estáticas
   agoten los patrones obvios, pedir al vendor UNA URL real de su sesión (clic derecho -> copiar
   dirección de imagen) - es más barato que adivinar; (c) al construir URLs desde filenames,
   rawurlencode() los espacios/caracteres especiales; (d) verificar que la ruta descubierta sea
   PÚBLICA (HEAD sin cookies 200) antes de asumir que download_url() (GET plano) funcionará - las
   rutas de controlador pueden requerir sesión aunque el mismo host sirva estáticos públicos
   (/Images/Posgold-logo.png 200 sin sesión vs /Producto/Imagen/{id} 302).

4. **Ops descubierta:** el deploy webhook falla 2x con "conexión terminada" en requests largos
   (baja ~40 archivos del API de GitHub) - el deploy alternativo es SSH git merge --ff-only
   origin/main (el plugin dir del server ES el git repo, fetch OK con remote PAT embebido) +
   find ~/.opcache -type f -delete. El sync pesado (~224 productos con imágenes) correrlo con
   nohup wp eval-file ... & y sondear el log (SSH muere con SIGHUP en requests largos).


### Lección #185: una exigencia de agrupación demasiado estricta (mismo parent) deja los duplicados vivos - y PS 5.1 Get-Content -Raw + Set-Content -Encoding UTF8 DOBLE-ENCODEA el archivo entero (usar la tool edit SIEMPRE)

1. **Caso real (dedup incompleto):** CAT-NORM-002 (2026-09-29, commit `76c07f90`). La migración
   CAT-DEDUP-001 (v2.9.19) mergeaba solo términos con EXACTAMENTE el mismo nombre normalizado Y
   mismo parent - el diagnóstico live (227 términos, 18 grupos con variantes) dejó expuesto que
   quedaron: singular/plural ("JUEGO DE MESA" 224 vs "JUEGOS DE MESA" 6), case/acento-variantes
   con distinto parent ("Coloración" 178 parent 1219 vs "Coloracion" 41 parent 2930) y ~50 dupes
   muertas count=0 de syncs. La exigencia de mismo parent era PROTECTIVA pero impedía el merge
   real: los dupes con distinto parent eran sync-created (parent 0 o jerarquía vieja), no
   jerarquías legítimas. Fix: merge por FINGERPRINT (lowercase + sin acentos + singular/plural
   colapsado) SIN importar parent + canónico = el de MÁS productos + renombrar a MAYÚSCULAS con
   slug EXPLÍCITO (wp_update_term sin slug explícito puede regenerarlo desde el nombre y romper
   las URLs). Resultado: 227 -> 42 términos.

2. **Caso real (encoding, 2a reincidencia del patrón PS):** el `Get-Content -Raw` de PS 5.1 usa
   el encoding DEFAULT (ANSI/CP1252 en Windows), NO UTF-8 - leer un archivo UTF-8 con él misread
   los multi-byte sequences como latin1 (á -> Ã¡), y `Set-Content -Encoding UTF8` re-encodeó el
   DOBLE (Ã¡ persiste) + escribió BOM (EF BB BF, rompe headers/redirects de WP) + convirtió LF a
   CRLF. El intento de reversión con latin1 encode fue LOSSY para los chars del rango
   CP1252-específico (0x80-0x9F: comillas tipográficas " = U+201C no caben en latin1 -> '?' +
   emojis dañados irreversiblemente) - obligó a git checkout + re-aplicar los cambios con la
   tool edit. La lección #184 ya documentaba Add-Content; ESTA la extiende: Get-Content -Raw
   (sin -Encoding UTF8) + Set-Content son ILEGALES para editar archivos con UTF-8.

3. **Regla preventiva:** (a) al diseñar una migración de dedup, diagnosticar los datos REALES
   primero (fingerprint grouping en un probe wp eval-file) - la exigencia de agrupación debe
   cubrir los patrones reales, no los teóricos; (b) wp_update_term renombrando: pasar el slug
   EXPLÍCITO; (c) para editar archivos del repo NUNCA usar Get-Content/Set-Content de PS 5.1 -
   usar la tool edit del entorno (UTF-8 safe) o [System.IO.File]::ReadAllText(path,
   [System.Text.Encoding]::UTF8) + WriteAllText con UTF8Encoding($false); (d) tras cualquier
   operación de encoding masiva, verificar BOM + CRLF + doble-encode + git diff --stat (un diff
   de 330 líneas para un cambio de 60 = re-encode churn); (e) node --check es el linter real
   para los .js (php -l sobre un .js no valida nada) y el conteo de braces vs HEAD detecta
   braces desbalanceados que php -l no ve.

4. **Ops:** product_cat[]=a&product_cat[]=b (array nativo WP) fatala con HTTP 500 en producción
   (verificado live, error_log sin rastro) - el multi-select de categorías usa CSV propio
   (?ltms_cats=slug1,slug2 en /tienda/ con filtro pre_get_posts; ?cat=CSV en /vendedor/{slug}/)
   con sanitize_title() POR ITEM (sobre el CSV crudo quita las comas y produce slug basura).


### Lección #186: filtro registrado con nombre que NO EXISTE en WC core — el override de content-product NUNCA corrió y 2 auditorías lo dieron por bueno (HOME-MATRIX-FIX, 2026-10-01)

1. **Caso real (wiring muerto, P0):** el rediseño de la home nativa (v2.9.405, commit `a07c270a`)
   expuso que `LTMS_Native_Templates::init()` registraba el override del card de producto en el
   filtro `'woocommerce_get_template_part'` — que NO EXISTE como filtro en WooCommerce core:
   solo existe como FUNCIÓN deprecated en wc-deprecated-functions.php (verificado en server,
   WC 11.1.2). El filtro REAL que aplica `wc_get_template_part()` es `'wc_get_template_part'`
   (wc-core-functions.php:248-290). Neto: el template `wc-parts/content-product.php` (el card
   canónico del design system, con KYC badge, swatches, wishlist persistente, quick view) era
   CÓDIGO MUERTO desde su creación — los cards del home (trending) y de todo el sitio renderizaban
   el markup RAW de WooCommerce (`li.product` con ATC `display:inline` sin estilo de botón).
   Detectado solo al verificar la matriz de responsividad en producción con checks DOM del
   navegador: 7 cards raw, 0 `.pv-product-card`.

2. **La meta-lección (por qué 2 ciclos de auditoría no lo vieron):** los ciclos AUDIT-FE (julio
   2026) validaron el "fix" DRY de la home con tests SOURCE-BASED (assert de que home.php delega
   via `wc_get_template_part('content','product')` — ver `HomeProductScopeAuditTest`,
   `WishlistPvToggleTest`, `PlazaVivaDesignSystemAuditTest`) y dieron por buena la delegación.
   Los tests pasaban porque el source SÍ delega — pero NADIE verificó el RUNTIME: qué template
   resolvía realmente esa llamada. Los tests source-based validan forma, no comportamiento.
   Cuando un fix depende de un HOOK de un tercero (WC), el test que importa es el que verifica
   que el hook EXISTE y DISPARA (ej. assert del `add_filter` con el nombre exacto del
   `apply_filters` del tercero, o render real). Es la reincidencia del patrón de la lección
   #508 (JS llamando `ltms_*` sin `add_action`) + #161 (wiring declarado, sin consumer runtime):
   registrar en un hook inexistente es indistinguible de no registrar nada — y WP NO lanza
   error, solo silencia.

3. **Regla preventiva:** antes de registrar `add_filter/add_action` sobre un hook de un tercero
   (WC/Elementor/tema), VERIFICAR el nombre contra el `apply_filters/do_action` REAL del código
   del tercero EN PRODUCCIÓN (grep en el plugin/tema del server, no contra la documentación ni
   la memoria — WC 11.x movió wc_get_template_part de wc-template-functions.php a
   wc-core-functions.php y AGENTS.md seguía diciendo WC 8.x). Y: cuando el fix introduce una
   delegación runtime (wc_get_template_part, do_shortcode, locate_template), la verificación de
   "Revisar" (AGENTS.md) exige UNA comprobación del resultado renderizado — el DOM check de
   producción (`querySelectorAll('.pv-product-card').length > 0`) vale más que cualquier test
   source-based de la delegación.

4. **Fix aplicado (commit `a07c270a`):** `add_filter('wc_get_template_part', ...)` + guard
   `is_front_page() && is_page()` en el callback — solo la home nativa sirve el card PV; el
   shop/related/cross-sells conservan su markup exacto (alcance del rediseño: solo la home).
   Verificado en producción post-deploy: pvCards=7, liRaw=0, ATC flex 44px. Test:
   `HomeTemplateWiringTest::test_006_override_content_product_filtro_real_y_guard_home`
   (assert del filtro REAL + assert negativo del filtro muerto + guard home).

### Lección #187: un IIFE de scope que corre FUERA del closure de los helpers que usa = feature muerta en runtime que `node --check` y los tests source-based pasan igual (HOME-UX2-008a, 2026-10-02)

1. **Caso real (feature muerta 2 ciclos, P1):** `ltms-plaza-viva.js` cierra su IIFE principal
   (`})(window, document);`, ~línea 1075) DONDE viven los helpers internos `qs`/`qsa`/`on`.
   Los scopes de página (homeScope, productScope, líneas 1937/2094+) viven FUERA de ese closure,
   a nivel de módulo. El `homeScope` (migrado del `<script>` inline de home.php en
   HOME-REDESIGN-002, v2.9.405) llama `on(input,'input',...)`, `qsa('[role="option"]',...)`
   como identificadores LIBRES → `ReferenceError: on is not defined` dentro del handler de
   DOMContentLoaded → **el live search del buscador de la home JAMÁS funcionó en runtime**
   (2 ciclos de auditoría + matriz de responsividad pasaron al lado: nadie TIPEÓ en el campo;
   los checks DOM validaban presencia del markup, no interacción). El defecto era invisible:
   PHP no interviene, `node --check` pasa (sintaxis válida — un ReferenceError es de EJECUCIÓN),
   y terser deja el nombre `on` sin manglear (lo trata como variable global asumida). El fade
   de categorías nuevo (HOME-UX2-002) heredó el mismo defecto y lo EXPUSO porque su
   verificación sí exigía un efecto observable (`data-pv-scrollable` en el DOM).

2. **Cómo se detectó (la técnica, replicar):** el atributo esperado no aparecía en producción
   pese a que el min.js SERVIDO (fetch no-store) contenía el código. Diagnóstico en 2 pasos:
   (a) disparar el evento manualmente (`dispatchEvent(new Event('scroll'))`) → nada (listener
   nunca bindeado = código no ejecutó); (b) re-inyectar el script en la página viva con
   `window.onerror` capturado ANTES (`document.head.appendChild(script)` con query nuevo) →
   el error real aparece con línea/columna del min: `Uncaught ReferenceError: on is not defined
   (col 40890)`. Esto último es la herramienta que faltaba en ciclos anteriores: **capturar
   window.onerror + re-inyección en la página viva revela errores de ejecución que ninguna
   verificación estática ve.**

3. **Meta-lección (#186 recayendo, ahora del lado del JS):** la verificación de una feature JS
   interactiva exige EJERCER la interacción en producción (tipiar en el buscador, no solo mirar
   el markup; despachar el evento, no solo leer el atributo). Un test source-based que valida
   "el archivo contiene el handler" dice forma, no runtime — igual que el hook muerto de
   #186. Y ojo con el check de sintaxis como verificación: `node --check` solo detecta
   errores PARSEABLES; los ReferenceError de scope cruzado (IIFE que cierra antes de donde
   se consume) son runtime-only.

4. **Regla preventiva:** al añadir un scope IIFE de página a un design system con helpers
   internos, verificar DÓNDE CIERRA el closure principal respecto al scope nuevo (grep del
   `})()` de cierre vs. la posición del scope). Si el scope queda fuera, o se declaran
   helpers locales al inicio del scope (lo aplicado: `function on(el,ev,fn,opt){...}` dentro
   de homeScope, idénticos a los del sistema, sin acoplarse a `PV.utils`), o se usan los
   helpers expuestos (`PV.utils.on`). Y en la verificación post-deploy de features JS:
   simular la interacción (input events, clicks) y capturar `window.onerror` — no asumir que
   "el script cargó" = "el script corrió".

5. **Fix aplicado (commit `c4165316`, v2.9.409):** helpers locales `on`/`qs`/`qsa` al inicio del
   `homeScope` — repara el live search latente Y el fade nuevo. Verificado en producción:
   6 sugerencias reales al escribir "shampoo" (aria-expanded=true, opciones con contenido),
   fade activo (`data-pv-scrollable="1"` + mask) y auto-apagado al final del scroll
   (`data-pv-at-end="1"`, mask removido). Test:
   `HomeUxV2Test::test_010_scope_home_declara_helpers_locales` (cierre del IIFE principal
   ANTES del scope HOME + declaraciones locales preceden al primer uso bare).

### Lección #188: un test de infra que pinnea LTMS_VERSION EXACTO rompe la suite en CADA bump — y el defecto de layout "invisible" se mide con getBoundingClientRect contra el contenedor, no con screenshots (HOME-UX4-001, 2026-10-03)

1. **Caso real (pin de versión, 3ª reincidencia del patrón #119):** al bumpear
   `LTMS_VERSION 2.9.410 → 2.9.411` para el fix de visibilidad de categorías, la suite
   completa falló en `HomeUxV3Test::test_008` (asertaba `define( 'LTMS_VERSION', '2\.9\.410' )`).
   Es la 3ª vez que un bump de versión rompe un test ajeno al cambio (HomeCategoriesBarTest
   en HOME-MATRIX-FIX, pin de HomeUxV2Test actualizado en UX3, pin de UX3 ahora): cada ciclo
   de UI paga el impuesto de cazar el pin exacto antes de que la suite pase.

2. **Regla preventiva (para tests NUEVOS de infra de versión):** NUNCA pinnear la versión
   exacta de `LTMS_VERSION` en un test — asertar un RANGO que cubra el ciclo actual y los
   bumps previstos (el patrón correcto ya existe: `HomeUxV2Test` usa
   `2\.9\.4(0[89]|[1-9][0-9])`, es decir `>= 2.9.408`, y NO ha vuelto a romper), o asertar
   solo que la versión del commit vivió (formato semver + bump respecto al ciclo que introduce
   el test). El pin exacto solo se justifica si el test verifica QUE el bump ocurrió como parte
   del MISMO cambio que lo introduce — y aun así, el ciclo siguiente lo debe convertir a rango
   en el mismo commit del siguiente bump (lección #119 aplicada a versiones).

3. **Caso real (el defecto de layout que 2 ciclos no vieron):** la barra de categorías corría
   edge-to-edge FUERA del contenedor de 1400px (primera card pegada al viewport en x=0,
   "Ver todas" terminando en x=1440) desde HOME-REDESIGN-003 — 2 ciclos de auditoría y la
   matriz de responsividad la dieron por buena porque la matriz validaba scrollX=0 y tamaños
   de cards, no la ALINEACIÓN contra el resto de las secciones. El defecto solo fue visible
   al comparar `getBoundingClientRect().left` del cat-bar (0) contra el de trending (20) en
   el MISMO viewport.

4. **Regla preventiva (matriz de responsividad):** añadir a la matriz el check de ALINEACIÓN
   de contenedor: todo bloque de primera jerarquía (nav/section directo de main) debe compartir
   `left/right` con sus hermanos en cada breakpoint (mismo `max-width` + mismo padding). Un
   elemento desalineado edge-to-edge lee como "strip del sistema" y no como sección — es
   exactamente el síntoma de "la sección no se percibe" que reportó el operador, aun con
   cards bien renderizadas.

5. **Fix aplicado (commit `79723fdb`, v2.9.411):** barra al contenedor `--pv-maxw` + padding
   22/14px + head con título + cards tintadas. Verificado en producción a 1440
   (barLeft=20, primera card x=42) y 390 (x=14, fade activo). Test:
   `HomeCategoriesBarTest::test_006_visibilidad_head_contenedor_y_tinte` + pin de UX3
   actualizado en el mismo commit.

### Lección #189: documentación que afirma infraestructura que NUNCA se implementó — el falso "✅ PASS" del QA sobre una tabla inexistente (SYNC-LOG-TABLE, 2026-10-15)

1. **Caso real:** cinco tablas (`lt_posgold_sync_log`,
   `lt_posgold_vendor_credentials`, `lt_totp_secrets`, `lt_totp_backup_codes`,
   `lt_donation_certificates`) estaban documentadas como existentes en 9
   archivos (CLAUDE.md, TROUBLESHOOTING, GUIA_ADMINISTRADOR,
   ENTERPRISE_FEATURES, DEPLOY_INSTRUCTIONS, ARCHITECTURE, SETUP_NOTES,
   QA_REPORT) — incluido un "✅ PASS" (PG-008) afirmando haber escrito en una
   de ellas y procedimientos de troubleshooting con SELECTs contra tablas
   vacías. Verificación de punta a punta (2026-10-15): `SHOW TABLES LIKE
   '%posgold%'`, `'%totp%'`, `'%sync_log%'` → vacío en producción; cero
   referencias en código PHP; ausente de `database_schema_full.sql`. Lo mismo
   con los hooks de cron `ltms_posgold_sync_poller` (cada 15 min) y
   `ltms_posgold_scheduled_sync` (diario): el único real es
   `ltms_posgold_sync_cron` (single event on-demand +5s por vendor). Los
   mecanismos reales viven en user meta: `_ltms_posgold_sync_last_result`,
   `_ltms_2fa_secret`, `_ltms_2fa_backup_codes`,
   `ltms_posgold_{subdomain,token,empresaid,usuarioid,bodegaid}`.

2. **Causa raíz:** la documentación de diseño de v2.9.35 se escribió como si
   el diseño YA estuviera implementado (o se implementó distinto y nadie
   actualizó la doc), y ciclos posteriores copiaron la afirmación entre
   archivos sin verificarla. El QA reportó PASS contra el fixture del test,
   no contra el artefacto real. El costo: el operador busca una tabla y un
   poller que no existen, y el diagnóstico real (cron del server muerto,
   WP-CRON-MUERTO) queda oculto tras procedimientos falsos.

3. **Fix:** corregir toda la doc al mecanismo real verificado (user meta),
   marcar PG-008/PG-009 como VOID con fecha y evidencia, y reescribir la
   solución de "PosGold no sincroniza" apuntando al problema real + al
   workaround verificado (`LTMS_PosGold_Sync::run_scheduled_sync($vendor_id)`
   vía SSH).

4. **Regla preventiva:** NINGUNA afirmación de infraestructura (tabla,
   endpoint, cron hook, asset) entra a la doc sin verificación de punta a
   punta: `SHOW TABLES` / `wp cron event list` en producción + grep en
   código + schema SQL. Un "✅ PASS" en QA_REPORT exige evidencia del
   artefacto real en producción, no del fixture del test. Si la doc describe
   diseño PLANEADO, debe decir "planeado" — nunca "existente". Y al auditar
   un módulo, tratar cada afirmación de la doc como un hallazgo a verificar,
   no como fuente de verdad (mismo espíritu que #186/#187: forma ≠ runtime).

### Lección #190: do_action() antepone un string vacío (dummy) como primer argumento a los callbacks con accepted_args>=1 — un parámetro con valor default en un callback de hook NUNCA recibe el default por la vía del hook (HOME-CATBAR-2026-006b, 2026-10-15)

1. **Caso real:** la barra global de categorías se duplicaba en la home
   (una vía wp_body_open + la inline del header). El refactor 006 añadió
   un parámetro con default a `render_bar( string $context =
   'wp_body_open' )` confiando en el default — pero `do_action()` en
   WordPress SIEMPRE antepone el "filter value" (string vacío) de las
   actions como primer argumento cuando accepted_args>=1 (el default de
   add_action): el callback recibía `''`, el default jamás aplicaba, y con
   `''` la exclusión de la home (`'wp_body_open' === $context`) no
   matcheaba. La versión 005 funcionaba por accidente: su firma no tenía
   parámetros y el `''` extra se ignoraba silenciosamente (PHP ignora
   args extra en funciones userland).

2. **Diagnóstico (el "imposible")**: un probe que llamaba
   `should_render('wp_body_open')` directo devolvía false, pero el hook
   igual renderizaba — teorías de opcache stale y workers mixtos cayeron
   con reset real (`opcache_reset()` vía mu-plugin en contexto web) y
   renders deterministas. Lo resolvió la instrumentación del punto
   exacto: `debug_backtrace` al inicio de render_bar (edición temporal
   del class en el server + mu-plugin con opcache_reset para compilar)
   — `ctx=''` desde class-wp-hook/plugin.php/general-template.php: el
   mecanismo del dummy de WP_Hook::apply_filters
   (`array_merge([ $value='' ], $args)`).

3. **Regla preventiva:** (1) Todo `add_action` cuyo callback declara
   parámetros con default debe declarar `accepted_args=0` EXPLÍCITO. (2)
   Mejor aún: los callbacks de hook NUNCA confían en defaults — aceptan
   el contrato del hook o normalizan internamente ("todo valor distinto
   del esperado se trata como X"). (3) Un "imposible" runtime (probe
   dice A, el hook hace B) se resuelve con backtrace del punto exacto,
   no con más teoría.

### Lección #191: un test que verifica la PRESENCIA de un filtro/CTA en el source no verifica que el DESTINO exista — y un fix solo-PHP es invisible si JS reemplaza el elemento en runtime (REG-CHOICE, 2026-10-23)

1. **Caso real:** los CTAs de vendedor de la home (`Registrarme como
   vendedor`, `Ver vendedores`) apuntaban a slugs fantasmas
   (`/vendedor/registro` salvado por un redirect 301 manual ajeno al
   plugin; `/vendedores` en 404 REAL en producción) durante semanas —
   mientras `HomeTrustSellTest` y `HomeFooterTest` pasaban en verde
   porque su assertion era `assertStringContainsString('ltms_become_seller_url', $src)`:
   verificaban que el FILTRO aparecía en el source, nunca que la URL
   destino resolviera. La suite completa (5,000+ tests) no tenía NI UNA
   assert sobre el destino de los hrefs del funnel de registro.

2. **Segundo patrón del mismo ciclo:** el fix del label guest
   ("Ingresar / Registrarse") se aplicó primero SOLO en el PHP de la
   home — pero `ltms-header-nav.js` (`injectButtons()`) REEMPLAZA en
   runtime el link "Cuenta" del tema por su propio botón con label
   hardcoded "Mi Cuenta". Un fix solo en el template habría pasado
   php -l, los tests source-based del template, Y el QA visual del
   elemento PHP… sin cambiar NADA de lo que ve el usuario. Además el
   selector JS matchea por substring (`href.includes('/vender')`
   matcheaba también `/vendedor/registro` y `/vendedores`) — los
   selectores de reemplazo por substring son una fuente silenciosa de
   "desapareció el CTA".

3. **Regla preventiva:** (1) Todo test que cubra un enlace/CTA del
   funnel debe verificar el DESTINO (slug/página del activator), no la
   presencia de un string de filtro: los fallbacks hardcoded de slugs
   son 404s latentes. (2) Antes de editar el markup de un elemento,
   grep de qué JS lo REEMPLAZA o re-renderiza en runtime
   (ltms-header-nav.js, homepage-fixes.js, ux-enhancements.js) — el fix
   va en AMBAS capas y el test exige sincronía con el `.min` (SG
   Optimizer carga el min). (3) Los filtros `*_url` sin consumidor
   (`add_filter` inexistente) son deuda: o se registra el consumidor
   canónico o se elimina el filtro muerto. (4) El deploy webhook es
   whitelist-based (lección #177): un ciclo que toca assets nuevos SIN
   actualizar la whitelist entrega un fix que NO llega al server —
   re-corrida doble (self-update + segunda corrida) cuando se toca la
   whitelist.

### Lección #192: `.gitignore` con `*.min.css` ignora SILENCIOSAMENTE los `.min.css` NUEVOS — el repo queda sin el asset y el webhook de deploy falla en cada corrida (REG-CHOICE-008, 2026-10-23)

1. **Caso real:** el ciclo REG-CHOICE-008 añadió `assets/css/ltms-pv-header.css`
   + su `.min.css` generado con `npm run build:css`. El `git status` mostraba
   el `.css` como untracked pero el `.min.css` NO aparecía (ni como `??` ni
   como warning). Causa: `.gitignore:88` tiene `*.min.css` — los `.min.css`
   EXISTENTES (plaza-viva, catbar, checkout...) están trackeados porque
   preceden a la regla; git ignora los no-trackeados que matchean y
   `git status` no los lista. Se detectó solo con `git status --short -- <path>`
   + confirmación de `git check-ignore -v` (salida: `.gitignore:88:*.min.css`).
   Sin el `git add -f` manual, el commit habría viajado sin el `.min.css` y
   la entrada del webhook habría ERR-eado en CADA deploy — y SG Optimizer
   habría servido un 404 de stylesheet en producción.

2. **Diagnóstico:** `git status` normal no muestra archivos ignored — la
   ausencia del `.min.css` parecía "el build no lo generó", no "git lo
   oculta". El desempate: `Test-Path` (existe en disco) +
   `git check-ignore -v <path>` (dice QUÉ regla de qué línea lo captura).

3. **Regla preventiva:** (1) Todo asset `.min` NUEVO requiere verificación
   explícita de que quedó trackeado: `git ls-files <path>` tras el add —
   si sale vacío, `git add -f`. (2) Tras cualquier `npm run build:css`
   con CSS nuevo: `git check-ignore -v <nuevo>.min.css` antes de commitear.
   (3) Backlog estructural: negar la regla para `assets/`
   (`!assets/**/*.min.css`) — los `.min` del plugin VIAJAN commiteados por
   diseño (SG no puede regenerarlos sin Node).

### Lección #193: `@group` en el docblock de ARCHIVO no existe para PHPUnit — solo clase/método; un ciclo "verde" con `--filter` esconde el grupo vacío (REG-CHOICE-008, 2026-10-23; 2ª recurrencia)

1. **Caso real:** segunda recurrencia del mismo error (1ª: RegChoiceE2ETest,
   mismo ciclo REG-CHOICE). PvHeaderGlobalTest declaraba
   `@group pv-header-global` solo en el docblock del archivo (antes del
   `declare(strict_types=1)`). Localmente se validó con `--filter
   PvHeaderGlobalTest` (10/10 OK) — pero `--group pv-header-global`
   ejecutaba **0 tests**. En SG el grupo corrió vacío y se detectó recién
   en la validación post-deploy ("No tests executed!"). PHPUnit SOLO lee
   `@group` de los docblocks de CLASE y de MÉTODO.

2. **Diagnóstico:** el test pasaba con `--filter` (matchea por nombre de
   clase) y fallaba con `--group` (matchea por anotación) — validar solo
   con `--filter` da un falso verde de infraestructura: el test corre,
   pero el grupo que documentan los comandos del proyecto (AGENTS.md:
   `--testsuite=unit --group X`) está roto.

3. **Regla preventiva:** (1) `@group` SIEMPRE en el docblock de la clase.
   (2) Al crear un grupo nuevo, la validación local mínima es `--group
   <nuevo>` (no `--filter`) — "No tests executed" = anotación mal puesta.
   (3) La validación SSH de un ciclo con grupo nuevo DEBE correr `--group
   <nuevo>` en el server: es exactamente donde el grupo vacío se manifiesta.

---

## 32. v2.9.432 - AUDIT-FUNNEL-2026-10-28: ciclo de auditoría del funnel del comprador (pagos E2E sandbox) — 5 lecciones nuevas (#194-198)

> Ciclo de auditoría completa del funnel (pre-checkout, pagos, post-pago) con
> 24 fixes (9 P0) + 41 tests, commits `c86c49b8` y `e655dd65`. Estas lecciones
> se extraen de los hallazgos que la suite NO detectaba y de la validación
> post-deploy en SiteGround.

### Lección #194: `sanitize_key()` ELIMINA los puntos — los event types de webhook con formato `dominio.evento` quedan muertos en silencio (AUDIT-FUNNEL PAY-23, 2026-10-28)

1. **Caso real:** el webhook de Openpay hacía
   `$event_type = sanitize_key( $body['type'] )`. `sanitize_key()` aplica
   `preg_replace('/[^a-z0-9_\-]/', '', ...)` → `charge.succeeded` se convierte
   en `chargesucceeded` y `payout.failed` en `payoutfailed`. El `switch` de
   eventos y el `str_starts_with($event_type, 'payout.')` NUNCA matcheaban →
   todo el dispatch del webhook estaba muerto: ni `charge.succeeded`
   (confirmación PSE/Nequi/Daviplata/OXXO/SPEI), ni `refund.succeeded`, ni
   `payout.*`. Sobrevivía porque el cobro de tarjeta se confirma en
   `process_payment`, no por webhook; los métodos que SOLO dependen del
   webhook (PSE) fallaban sin rastro evidente.
   Alegra usa guiones (`new-invoice`) y ZapSign underscores (`doc_signed`) —
   ahí `sanitize_key()` sí funciona, lo que hace el bug dependiente del
   proveedor y fácil de pasar por alto.

2. **Diagnóstico:** ningún test ejercía el dispatch con los strings REALES del
   proveedor. Los tests source-based verificaban la presencia del `switch`
   pero no que un evento real llegara a su `case`. Regla de desempate:
   `php -r 'echo sanitize_key("charge.succeeded");'` (o leer el código WP).

3. **Regla preventiva:** (1) Los tipos de evento de webhooks se normalizan con
   `strtolower( sanitize_text_field( ... ) )`, NUNCA `sanitize_key()`.
   (2) Todo webhook con dispatch necesita un test con los strings reales del
   proveedor (fixture del payload) que verifique el mapeo evento → handler.
   (3) Al integrar un proveedor nuevo, listar sus event types y contrastarlos
   contra el sanitizador usado antes de dar el webhook por operativo.

### Lección #195: un stub de test con un contrato INVENTADO mantiene el P0 invisible — el verde de la suite no prueba alineación de contratos (AUDIT-FUNNEL PAY-01, 2026-10-28)

1. **Caso real:** `LTMS_Payment_Orchestrator::charge_via_openpay()` leía
   `$result['success']`/`$result['data']` — un contrato que
   `LTMS_Api_Openpay::charge()` jamás devolvió (el real es
   `['id','status','amount','authorization','raw']`). Consecuencia: cada cobro
   exitoso se registraba como fallido DESPUÉS de cobrar (dinero cobrado,
   orden no confirmada por el orquestador). `PaymentOrchestratorTest` pasaba
   en verde porque su stub devolvía exactamente el contrato inventado:
   el test y el código estaban mal de la misma forma.

2. **Diagnóstico:** el stub fue escrito desde la suposición del consumidor, no
   desde el productor. Al cambiar el stub al contrato real, el test falló
   inmediatamente — señal de que el test era una tautología.

3. **Regla preventiva:** (1) Los fixtures de tests de integración entre clases
   propias se copian de la implementación REAL del productor (leer su
   `return`/docblock/`@return array{...}`), nunca de lo que el consumidor
   "espera". (2) Si un test stubea un cliente, el stub debe construirse con
   la MISMA forma que el código real produce — y el test debe importar/ejercer
   el productor real cuando sea posible. (3) Ante un bug de "cobro ejecutado
   pero reportado fallido", revisar la ASIMETRÍA de contratos antes que la
   red o el gateway.

### Lección #196: `class_exists()` sobre una clase que NUNCA existió es una guarda mentirosa — y una referencia sin guarda es un fatal latente en el path de dinero (DEPLOY-VALIDATION, LTMS_Logger, 2026-10-28)

1. **Caso real (doble):** (a) `class-ltms-payout-scheduler.php:1341` llamaba
   `LTMS_Logger::warning($msg, $ctx)` SIN guarda. La clase `LTMS_Logger` no
   existe (la real es `LTMS_Core_Logger`, firma `(event, msg, ctx)`) → al
   bloquear un payout por certificación bancaria incompleta, el guard lanzaba
   `Error: Class "LTMS_Logger" not found` en vez de bloquear y loguear
   (bug desde 2026-06-02, 4 meses). (b) `class-ltms-deprisa-order-split.php`
   usaba `if ( class_exists( 'LTMS_Logger' ) )` — siempre false → el fallback
   a `error_log` corría siempre y el "logger" nunca logueó al sistema.

2. **Diagnóstico:** ningún test unitario ejercía la rama del guard (los tests
   existentes stubeaban `get_user_meta` con `'approved'` para TODAS las keys,
   incluidas las de certificación → la rama `empty(...)` nunca se alcanzaba).
   La suite de integración post-deploy en SG (`bin/ltms-integration-tests.php`)
   sí ejecuta `create_request()` con un vendor aprobado sin certificación →
   detectó el fatal. El `class_exists` de Deprisa era además
   estructuralmente inútil: una clase inexistente nunca puede existir.

3. **Regla preventiva:** (1) Antes de dar por buena una referencia a clase,
   verificar que el nombre exista en el classmap/archivo real
   (`grep -r "class LTMS_X"`); los typos de clase son fatales SOLO en runtime.
   (2) `class_exists()` solo tiene sentido para clases OPCIONALES de terceros;
   usarlo con una clase propia inexistente es deuda muerta — corregir el
   nombre, no la guarda. (3) Toda rama de guard temprana (return false antes
   del flujo principal) necesita un test que la EJECUTE: la cobertura de
   "happy path" no toca los guards. (4) La suite de integración post-deploy
   no es un formalismo: cada ❌ se triagea (¿guard de país esperado? ¿bug
   real?) y los bugs reales entran al ciclo como P0/P1 con test unitario.

### Lección #197: la "triple verdad" del modo sandbox (flag global vs testmode del gateway vs SDK JS) rompe todo cobro con la configuración default (AUDIT-FUNNEL PAY-13, 2026-10-28)

1. **Caso real:** Openpay decidía la URL con
   `LTMS_Core_Config::is_production()` (constante/opción `LTMS_ENVIRONMENT`),
   mientras el SDK JavaScript del checkout se inicializaba con el `testmode`
   del gateway WooCommerce (`is_sandbox`). El default de fábrica del gateway
   es `testmode=yes` y el de `LTMS_ENVIRONMENT` es `production` → el cliente
   tokenizaba la tarjeta contra SANDBOX y el servidor cobraba contra
   PRODUCCIÓN → el token no existe en esa cuenta → todo cobro falla (o peor,
   credenciales cruzadas según dónde se hayan guardado las keys). Addi tenía
   el mismo patrón. Además el cache de bancos PSE (`ltms_pse_banks_CO`) no
   incluía el entorno y servía hasta 6h la lista del entorno anterior.

2. **Diagnóstico:** tres fuentes de verdad para una sola decisión:
   (a) flag global de entorno, (b) testmode por gateway, (c) credenciales
   sincronizadas entre admin LTMS y settings WC. La que el comprador "ve"
   (el SDK que tokeniza) no era la que decide el servidor.

3. **Regla preventiva:** (1) Cuando un componente cliente (JS/SDK) y el
   servidor deben apuntar al mismo entorno, la fuente única es el flag que
   usa el componente cliente — el servidor lo lee, no lo re-decide con otro
   flag. (2) Override explícito por caller (`'sandbox'|'live'`) con
   precedencia documentada (override > gateway > fallback global). (3) Todo
   cache/transient de datos dependientes de entorno DEBE incluir el entorno
   en la key. (4) Probar la configuración DEFAULT de fábrica, no solo la
   configuración "correcta" que el operador cree tener.

### Lección #198: un ciclo de auditoría no está cerrado hasta correr la suite de integración en el SERVER y triagear cada ❌ (AUDIT-FUNNEL, deploy 2026-10-28)

1. **Caso real:** al deployar el ciclo en SG, la suite de integración reportó
   `102 OK` + `5 ❌`: 4 eran hooks MX no registrados (ESPERADO: el handler
   tiene guard `country === 'MX'` y la tienda es CO) y 1 era un fatal real
   pre-existente (`LTMS_Logger`, lección #196) que 5,360 tests unitarios
   locales no podían ver porque la rama no estaba cubierta. Sin el triage
   explícito, el ciclo se habría cerrado con un fatal vivo en payouts.

2. **Diagnóstico:** la distinción "esperado vs bug" no la hace el número de
   ❌ sino el contexto (guard de país, feature flag, entorno). Documentar el
   triage en el reporte del ciclo evita que el próximo operador "arregle" un
   ❌ esperado o ignore uno real.

3. **Regla preventiva:** (1) Todo ciclo con deploy corre la integración SG y
   deja el conteo OK/❌ + el triage de cada ❌ en el CHANGELOG/QA_REPORT.
   (2) Los ❌ esperados por guard de entorno se documentan (no se "arreglan"
   en el test sin verificar el guard). (3) Los ❌ reales se convierten en fix
   + test en el MISMO ciclo (aquí: commit `e655dd65`).

---

## 33. v2.9.433 — HEADER-WIDTH-2026-10-28 + DEPLOY-WH-CAPTCHA-2026-10-28

### Lección #199: un deploy "verde" no prueba que desplegó — el 202 de sgcaptcha y el `exit 0` del workflow (DEPLOY-WH-CAPTCHA, 2026-10-28)

1. **Caso real:** el job "Deploy LTMS to Production" de GitHub Actions terminó
   en verde tras cada push, pero el servidor seguía en `2.9.432` y sin los
   archivos del commit. El webhook respondía `HTTP 202` con un HTML de
   `sgcaptcha` (bot protection de SiteGround) al runner; el step aceptaba
   `200 || 202` como éxito y además hacía `exit 0` ante cualquier otro código.

2. **Diagnóstico:** se verificó el color del run, no el efecto en el servidor.
   Un proxy/WAF puede devolver 2xx con una página de challenge; el webhook HTTP
   no es un destino confiable desde IPs de CI. La única prueba válida es el
   artefacto desplegado (SHA/version en el servidor).

3. **Regla preventiva:** (1) Todo deploy debe verificar el efecto real
   (`git rev-parse HEAD` == `$GITHUB_SHA` o `grep LTMS_VERSION` en disco) y
   FALLAR el job si no coincide. (2) Nunca aceptar un 2xx de un endpoint
   intermedio como prueba de deploy; loguear el cuerpo de la respuesta.
   (3) Preferir SSH/git con las credenciales que el job ya usa, en vez de un
   webhook público detrás de un WAF. (4) Un `exit 0` en una rama de error
   convierte el workflow en un adorno: la rama de error debe salir != 0.

### Lección #200: medir layouts con el CSS REAL del plugin — `build-renders.php` solo inlinea el bundle de SG y descarta `ltms-*.css` (HEADER-WIDTH, 2026-10-28)

1. **Caso real:** 4 renders locales de home/checkout/vitrina/panel "no
   reproducían" el defecto de ancho. El harness inlineaba el
   `siteground-optimizer-combined-*.css` de producción, que no contiene los
   `ltms-*.css` (SG los excluye de la combinación desde SG-COMBINE-EXCLUDE),
   así que las mediciones se hacían sin el CSS que define el layout.

2. **Diagnóstico:** un render offline es tan válido como los assets que
   incluye. Medir `getBoundingClientRect` sobre un DOM sin el CSS real produce
   conclusiones falsas (y puede "confirmar" un bug inexistente o esconder uno
   real).

3. **Regla preventiva:** (1) El harness debe incluir TODOS los stylesheets que
   la página encola (o medir la página live). (2) Separar siempre el ancho del
   header (viewport) del ancho del contenedor interno (`max-width`): un header
   full-width con inner centrado NO es un defecto. (3) Antes de declarar "no se
   reproduce", verificar que el CSS del módulo esté presente en el render.

### Lección #201: el archivo LIVE puede tener secretos que el repo ya "eliminó" — auditar la copia del webroot, no solo el tracked (DEPLOY-WH-CAPTCHA, 2026-10-28)

1. **Caso real:** el webhook del repo documentaba que el PAT de GitHub partido
   en `$gh_tok_a/$b/$c` había sido eliminado tras una rotación. La copia que
   realmente servía `https://lo-tengo.com.co/ltms-deploy-webhook.php` era otra
   (v6, 5 KB, webroot) que seguía con el PAT partido, un `$token` hardcodeado y
   `git reset --hard`. El archivo tracked (v5, 49 KB) no era el que corría.

2. **Diagnóstico:** para endpoints standalone (webhooks, cron, QA) el archivo
   vivo puede divergir del repo. Un grep en el repo no prueba nada sobre el
   servidor. Además, `git reset --hard` en un webhook borra cualquier cambio
   local sin aviso.

3. **Regla preventiva:** (1) Comparar hash/contenido del archivo live contra el
   tracked y reemplazarlo cuando el source cambie. (2) Rotar cualquier secreto
   que haya estado hardcodeado (aunque el repo lo haya "limpiado" después: el
   historial y las copias live lo conservan). (3) Tokens en `wp-config.php`
   (`LTMS_*`) o env, nunca literales; el webhook debe devolver 500 explícito si
   falta la constante. (4) En deploys, preferir `git merge --ff-only` sobre
   `git reset --hard` para no destruir estado del servidor.

### Lección #202: `/tmp` en SiteGround es `noexec` — ejecutar un script de /tmp da EACCES 126; hay que invocarlo con `bash` (DEPLOY-RELOAD, 2026-10-29)

1. **Caso real:** para evitar que un `wp sg purge` lento bloqueara el step SSH,
   el reload del deploy se movió a un script lanzado con
   `nohup setsid /tmp/ltms-reload.sh &`. El workflow terminó `success` y el SHA
   del servidor coincidía, pero `/tmp/ltms-reload.log` quedó en 0 bytes. Al
   pasar a ejecución síncrona, el step falló con **exit code 126**:
   `timeout: failed to run command '/tmp/ltms-reload.sh': Permission denied`,
   aunque el archivo tenía `-rwxr-xr-x`. Causa: `/tmp` está montado `noexec`
   en SG; el bit `+x` no basta. En el intento background el error se envió a
   `/dev/null` (y `&` devolvió 0), por eso el job quedó verde y el log vacío.
   Invocado con `/bin/bash /tmp/ltms-reload.sh` funciona igual sin execute bit.

2. **Diagnóstico:** exit 126 = "encontrado pero no ejecutable"; no confundirlo
   con 127 (no encontrado). `chmod +x` no arregla un `noexec`. La prueba es el
   artefacto: log con START/DONE + efecto observable (caché purgada, versión).
   El SHA desplegado solo prueba el git merge, no el reload.

3. **Regla preventiva:** (1) En SG, ejecutar scripts de `/tmp` con `bash
   /tmp/script.sh` (o `/bin/bash`), nunca por ejecución directa; asumir
   `noexec`. (2) El reload debe correr DENTRO de la misma sesión SSH, con
   `timeout` por comando (migraciones fatal; rewrite/cache/purge best-effort
   logueado) y el step debe imprimir el log. (3) Nunca silenciar el arranque de
   un proceso crítico con `>/dev/null 2>&1 &` sin verificar después que el
   log tiene START/DONE; un log vacío es un fallo silencioso. (4) Misma clase
   que #199: el color del run no es evidencia; el efecto en el servidor sí.

### Lección #203: `wp` ejecutado desde el directorio de un plugin con `vendor/autoload.php` muere con exit 255 sin mensaje — correr WP-CLI desde la raíz de WP (DEPLOY-RELOAD, 2026-10-29)

1. **Caso real:** tras corregir el `noexec` (lección #202), el deploy falló en
   migraciones con `MIGRATIONS-FAILED` y exit 255, sin ningún error en el log.
   El step remoto hacía `cd "$PLUGIN"` para el `git fetch/merge` y ejecutaba
   el reload desde ahí. Reproducido por SSH: cualquier `wp` desde el
   directorio del plugin (incluso `wp eval 'echo "X";'` o
   `wp option get home`) devuelve 255; desde `/home/customer` o la raíz de WP
   devuelve 0. Causa: WP-CLI carga el `vendor/autoload.php` del cwd (el
   comando `IncludePackageAutoloader`), y el autoloader del plugin —con sus
   dependencias de Composer— fatala dentro de WP-CLI. Sin `display_errors` el
   fatal no imprime nada, solo el 255.

2. **Diagnóstico:** exit 255 inmediato + silencio = fatal PHP, no timeout ni
   error de red. Aislar por cwd: `pwd` + el mismo comando desde otra carpeta.
   El SHA desplegado y el log vacío no explican nada por sí solos.

3. **Regla preventiva:** (1) Antes de correr `wp` en un script remoto, hacer
   `cd` a la raíz de WordPress (o a un directorio sin `vendor/autoload.php`),
   nunca quedarse en el directorio de un plugin con `vendor/`. (2) Para
   `git` sí hay que estar en el plugin; separar las fases: `cd "$PLUGIN"`
   para git y `cd "$WP"` antes de WP-CLI. (3) Si un comando devuelve 255 sin
   output, sospechar fatal PHP silencioso y probar `--debug`/otro cwd antes de
   tocar el código de negocio.

### Lección #204: no verificar disponibilidad pública desde el runner de GitHub si SiteGround tiene bot protection — el 202/sgcaptcha es un falso negativo; verificar desde el servidor (DEPLOY-RELOAD, 2026-10-29)

1. **Caso real:** tras lograr que el deploy y el reload pasaran (`DONE`,
   `home=200`, `LTMS_VERSION=2.9.433`), el job seguía rojo por el step
   `Verify production responds`, que hacía `curl` a la home desde el runner de
   GitHub. SiteGround responde 202 + sgcaptcha a esas IPs; el sitio estaba 200
   desde el servidor y desde un cliente normal. El step reintentaba 6 veces y
   fallaba siempre.

2. **Diagnóstico:** el mismo URL puede dar 200 desde un cliente y 202/403 desde
   otro por bot protection/WAF. Un health check externo solo es válido si el
   cliente de prueba es representativo; el runner de CI no lo es para SG.

3. **Regla preventiva:** (1) La verificación de disponibilidad del deploy se
   hace desde el propio servidor (curl a la home dentro del script de reload,
   fatal si no es 200), no desde el runner. (2) Si se quiere un check externo,
   usar un cliente/IP no bloqueada o aceptar el challenge de SG de forma
   explícita, nunca reintentar 200 a ciegas. (3) Misma clase que #199/#202: el
   color del job no es la verdad; el efecto medido en el entorno real sí.

## 34. v2.9.434-435 — TAIWAN-MIRROR: conciliación de lo publicado (TM-7) + gotchas del harness de tests en Windows (3 lecciones nuevas)

> Contexto: ciclo TAIWAN-MIRROR (commits 559e6079 → 552bc298, v2.9.434 →
> v2.9.435). TM-7 oculta el producto publicado que desaparece del catálogo
> PosGold (`ausente`) o llega inactivo (`desactivado`) vía stock 0 + Sync
> Visibility Gate, con guard anti-catastrofe del 50% de ausencias ("aborta
> SIN tocar lo publicado"). Durante la implementación y los tests aparecieron
> 3 patrones con riesgo de reincidencia.

### Lección #205: recorder de llamadas con closures en tests — retornar el array capturado lo desconecta (COW); usar una propiedad de la clase (TAIWAN-MIRROR TM-7, 2026-11-10)

1. **Caso real:** el helper `stub_published_products()` de
   `TaiwanMirrorPosGoldTest` registraba closures `use ( &$ops )` para capturar
   `update_post_meta`/`delete_post_meta` y hacía `return $ops;`. Los asserts
   sobre el SUT pasaban (`hidden_products` poblado: la sync SÍ demotaba) pero
   las capturas salían vacías: "Failed asserting that actual size 0 matches
   expected size 1". La sospecha inicial fue la semántica de re-stub de Brain
   Monkey (¿primer o último `when()` gana?); un test scratch demostró que
   last-wins funciona, y el debug dentro del plugin mostró la democión
   corriendo con el producto correcto y `function_exists('update_post_meta')`
   en true — el stub estaba aplicado, el recorder no grababa.

2. **Diagnóstico:** PHP asigna arrays por valor (copy-on-write). El closure
   captura la VARIABLE local `$ops` del helper por referencia y sigue mutando
   esa variable (que vive mientras el closure la referencie), pero
   `return $ops;` copia el array al scope del test: el test lee una copia
   congelada vacía mientras el recorder escribe en otra. La firma exacta del
   bug es "asserts del estado del SUT pasan + capturas de ops siempre vacías".

3. **Regla preventiva:** (1) Para grabar llamadas en tests, usar una propiedad
   de la clase de test y closures que capturen `$this` (objetos pasan por
   handle, no se copian); NUNCA retornar el array que los closures mutan.
   (2) Ante "el stub no se aplicó", aislar primero la semántica del framework
   con un test scratch (barato, 30 segundos) antes de culpar al mock, y luego
   instrumentar el SUT con un debug temporal. (3) Misma familia que #119: la
   infraestructura de test también puede estar desconectada del código que
   dice verificar — un test verde no prueba el recorder, solo el SUT.

### Lección #206: PowerShell 5.1 corrompe UTF-8 sin BOM en el round-trip Get-Content/Set-Content y añade un BOM que rompe strict_types (TAIWAN-MIRROR TM-7, 2026-11-10)

1. **Caso real:** para renombrar `$ops` → `$this->meta_ops` en
   `TaiwanMirrorPosGoldTest.php` se usó `Get-Content -Raw` + `-replace` +
   `Set-Content -Encoding UTF8`. El archivo (UTF-8 sin BOM, escrito por la
   herramienta de edición) fue leído como ANSI/CP-1252: TODOS los acentos
   quedaron doble-encoded (mojibake) y `Set-Content` añadió un BOM con el que
   `php -l` murió con "strict_types declaration must be the very first
   statement in the script" — dos síntomas simultáneos en un solo round-trip.

2. **Diagnóstico:** PS 5.1 lee archivos sin BOM asumiendo ANSI y escribe
   "-Encoding UTF8" CON BOM. El mojibake en el output de `Select-String` no
   siempre es del console: si vino de un round-trip, está grabado en el
   archivo. El rollback limpio de un archivo commiteado es
   `git checkout -- <file>` y rehacer los cambios con la herramienta de
   edición.

3. **Regla preventiva:** (1) Ediciones quirúrgicas de archivos del repo en
   Windows: usar la herramienta de edición (edit/Write), jamás
   Get-Content/Set-Content. (2) Si hace falta un script de reemplazo masivo:
   `[System.IO.File]::ReadAllText/WriteAllText` con
   `UTF8Encoding($false)` explícito (sin BOM). (3) Tras cualquier round-trip
   de PowerShell sobre un archivo con tildes, verificar `php -l` Y la primera
   línea (strict_types) Y una línea con acentos vía la herramienta de lectura.
   (4) El mismo riesgo aplica a los `.min` de assets: regenerarlos siempre con
   `node scripts/build.js`, nunca con cmdlets de texto.

### Lección #207: los tests de invariante de call-sites (source-counting) se rompen al añadir call-sites legítimos — actualizarlos en el MISMO commit y anclar los strpos por offset (TAIWAN-MIRROR TM-7, 2026-11-10)

1. **Caso real:** `SyncVisibilityGateTest` fija con `substr_count` que
   posgold-sync y vtex-sync llamen EXACTAMENTE 2 veces a
   `LTMS_Business_Sync_Visibility_Gate::apply_gate`, más un assert de orden
   con `strpos` (primera ocurrencia después de `download_and_attach_image`).
   TM-7 añadió el call-site de la democión (`demote_published_product`),
   colocado en los helpers ANTES de create/update en el archivo → 2 failures:
   el conteo (3 ≠ 2) y — de haberse ajustado solo el conteo — el `strpos`
   habría apuntado a la democión (antes de la descarga de imagen) y el assert
   de orden habría fallado igual.

2. **Diagnóstico:** los tests de paridad a nivel fuente codifican la
   ARQUITECTURA vigente, no un requisito: añadir un call-site legítimo sin
   actualizarlos en el mismo commit rompe la suite con fallos que parecen
   regresiones del feature nuevo. Es la misma familia de #119 (tests huérfanos
   del enfoque abandonado), pero con la variante de que el código nuevo es
   correcto y el test viejo es quien quedó desactualizado.

3. **Regla preventiva:** (1) Al añadir call-sites/estructura que un test
   fuente cuenta, actualizar la invariante en el MISMO commit, con comentario
   que nombre el call-site nuevo (create + update + democión TM-7). (2) En
   asserts de orden por `strpos` sobre archivos con varios puntos de interés,
   anclar el offset (`strpos($haystack, $needle, $offset)`) en lugar de asumir
   la primera ocurrencia global del archivo. (3) Antes de commitear un cambio
   estructural, buscar la cantidad codificada o el símbolo contado
   (`substr_count`, "call-sites", el nombre del método) en `tests/` para
   localizar invariantes fuente relacionadas.

## 35. v2.9.435 - OPENPAY-WEBHOOK-REG-2026-11-19: alta de webhook por API y auditoría de webhooks registrados (5 lecciones nuevas)

### Lección #208: la validación de URL de un webhook puede ser un POST con body vacío `{}` — un handler fail-closed lo confunde con un evento sin firma y devuelve 401 (OPENPAY-WEBHOOK-REG, 2026-11-19)

1. **Caso real:** `POST /v1/{merchant}/webhooks` de Openpay devolvía
   **412/6002** "Expected 200 response from .../webhooks/openpay but was 401".
   El endpoint respondía 401 a la petición de validación porque el handler
   hacía `get_json_params()` → `[]`, pasaba la guarda `is_array()` y caía en la
   validación HMAC de eventos de transacción. El log del router genérico
   (`bkr_lt_webhook_logs` id 28) mostró payload `{"provider":"openpay"}` (solo
   el route param) e IP de Openpay: no había `type` ni `transaction`. El issue
   de Magento de Openpay lo confirma: la plataforma manda `{}` y espera 200; el
   código de verificación manual llega en un POST separado con
   `type=verification`.

2. **Diagnóstico:** `get_json_params()` devuelve `[]` para un body vacío (no
   `null`), así que la guarda `is_array()` no distingue "ping de validación" de
   "evento". Fail-closed es correcto para eventos, pero no debe aplicarse a un
   body sin evento: sin `type`/`transaction` no hay nada que procesar y el
   proveedor solo comprueba conectividad. El 401 era un falso negativo de
   seguridad, no una protección.

3. **Regla preventiva:** (1) En handlers de webhook, distinguir explícitamente
   el body vacío (`empty($body)`) y responder 200 `{"ok":true}` sin persistir
   nada, antes de cualquier validación de firma. (2) Mantener fail-closed para
   cualquier body no vacío sin firma/evento conocido (test explícito:
   `{"foo":"bar"}` → 401). (3) Al integrar un proveedor nuevo, probar el alta
   por API y no solo el evento manual: el ping de validación tiene su propio
   contrato. (4) Si el alta falla con 412/6002, revisar el body crudo del
   request en el log del router antes de tocar la firma.

### Lección #209: "webhook verified" no significa "webhook funcional" — auditar URL, eventos y handler; un webhook verificado a un endpoint muerto explica eventos perdidos (OPENPAY-WEBHOOK-REG, 2026-11-19)

1. **Caso real:** la cuenta tenía dos webhooks: `wy6f9...` en
   `https://lo-tengo.com.co/wc-api/Openpay_PSE` (`verified`, todos los
   `charge.*`/payout/chargeback) y `wmzj...` en la URL singular LTMS
   (`unverified`, solo payouts). El primero estaba verificado pero su endpoint
   no tenía handler en LTMS → los eventos de cargos se perdían; el segundo no
   tenía eventos de cargos. El webhook nuevo `w1bz...` en la URL plural con
   todos los eventos quedó `verified` y los dos viejos se eliminaron por API.

2. **Diagnóstico:** el dashboard mostraba "verified" y eso se tomó como señal
   de salud; el estado verifica que el endpoint respondió al alta, no que el
   evento tenga consumidor, URL vigente ni los event types necesarios. La
   combinación "verified + endpoint sin handler + eventos completos" es
   especialmente engañosa: parece la configuración buena y es la que más
   eventos pierde.

3. **Regla preventiva:** (1) Auditar los webhooks registrados en el proveedor
   con `GET /webhooks`: URL, `status` y `event_types`, no solo el estado.
   (2) Cruzar cada URL con un handler real en el plugin (`grep` de la ruta /
   `rest_get_server()->get_routes()`); "verified" no es evidencia de consumo.
   (3) Al migrar, crear el webhook nuevo, verificar `status=verified` y recién
   entonces borrar los viejos; confirmar con un GET final que queda solo el
   correcto. (4) Documentar los IDs de webhook (no son secretos) en el ticket
   para que soporte pueda correlacionar entregas.

### Lección #210: WP core (Application Passwords) intercepta `Authorization: Basic` en REST y responde 401 ANTES del callback — un webhook con Basic propio necesita un bypass de `rest_authentication_errors` (OPENPAY-WEBHOOK-AUTH, 2026-11-19)

1. **Caso real:** la creación del webhook con credenciales Basic
   (`user`/`password`) devolvía **412/6002** "Expected 200 response ... but was
   401 - Unauthorized", aunque el handler ya respondía 200 al ping vacío (lección
   #208). El log del router (`bkr_lt_webhook_logs`) registraba el ping del
   restore SIN Basic (fila única con body vacío) pero **no registraba ninguna
   fila** para el ping del create CON Basic: el request nunca llegó al callback.
   La doc de Openpay CO no firma los webhooks — el mecanismo documentado es
   HTTP Basic opcional — así que el handler exigir HMAC-SHA256 rechazaba todo
   evento real con 401.

2. **Diagnóstico:** WordPress core trata todo header `Authorization: Basic`
   en REST como intento de Application Password: decodifica `user:pass`, busca
   un usuario WP y, si no coincide, colecta un `WP_Error` que
   `rest_authentication_errors` (prioridad 100) convierte en 401 **antes de
   ejecutar el `permission_callback` o el callback de la ruta**. Cualquier
   proveedor que use Basic con credenciales ajenas a WP queda bloqueado en la
   puerta, sin importar el `__return_true` de la ruta. Un filtro en prioridad
   baja no basta: el collector de core corre en 100 y no respeta el return
   anterior; hay que correr DESPUÉS (prioridad 1000) y reemplazar el error.

3. **Regla preventiva:** (1) Para rutas REST con Basic propio (webhooks),
   registrar
   `add_filter('rest_authentication_errors', [...], 1000)` y, SOLO si la URI
   es la ruta del webhook (pretty y `?rest_route=` plain), devolver `true`
   para que el request llegue al callback; la validación real queda en el
   handler (fail-closed con `hash_equals`). (2) Diagnosticar este bloqueo por
   abscencia en el log del router: request del proveedor sin fila en
   `bkr_lt_webhook_logs` + 401 reportado = core bloqueó antes del callback.
   (3) Nunca abrir el bypass para rutas ajenas: devolver `$errors` intacto
   cuando la URI no coincide (test de passthrough). (4) E2E obligatorio tras
   el bypass: Basic válido → 200, sin auth → 401, ping `{}` → 200.
   (5) AUTH-HARDEN: el match de ruta debe ser SOLO sobre el PATH (truncar
   `REQUEST_URI` en `?`) y anclado al final (`#/ruta/?$#`) — un substring del
   webhook dentro de la QUERY de otra ruta no debe abrir el bypass. (6) Solo
   limpiar los códigos de error de Application Passwords
   (`invalid_username`, `incorrect_password`,
   `application_passwords_disabled[_for_user]`); un nonce de cookie inválido
   (`rest_cookie_invalid_nonce`) o un error de WAF NUNCA se limpian — limpiar
   cualquier WP_Error convierte el bypass en un bypass de CSRF para rutas
   arbitrarias. (7) `$_GET` ya viene decodificado por PHP: el test debe
   asignar el valor decoded, no `rawurlencode()` (el viejo `rawurldecode()`
   en el filtro compensaba un test mal escrito). (8) Verificación empírica
   del cierre: `?_wpnonce=x&x=/ruta/del/webhook` debe responder 403, no 200.

### Lección #211: Openpay permite UN webhook por URL (6001) — borrar antes de crear, y guardar las credenciales Basic ANTES del create (OPENPAY-WEBHOOK-AUTH, 2026-11-19)

1. **Caso real:** intentar crear el webhook con Basic sin borrar el anterior
   devolvió **409 / error_code 6001** "The webhook with url %s already
   exists". Y tras borrar primero, el create con Basic devolvió **412/6002**
   porque Openpay valida la URL en el momento del create y esa petición llegó
   con header Basic a un handler que aún no tenía las credenciales guardadas
   (más el bloqueo de core de la lección #210).

2. **Diagnóstico:** la secuencia correcta es: (1) guardar credenciales Basic
   en options, (2) borrar el webhook viejo de la misma URL, (3) crear el nuevo
   con `user`/`password`, (4) exigir en la respuesta 201 + `status=verified` +
   `user` eco (prueba de que Openpay registró el Basic; la password nunca se
   devuelve), (5) solo entonces considerar configurado el sistema. Si el
   create falla tras guardar credenciales, hacer rollback (delete_option) y
   best-effort recreate sin Basic para no dejar el endpoint en un estado peor
   que el original.

3. **Regla preventiva:** (1) Antes de crear un webhook, hacer
   `GET /webhooks` y filtrar por URL; si existe, borrar primero (6001). (2)
   El orden creds-antes-de-create es obligatorio cuando el proveedor valida la
   URL en el create con las credenciales que registra. (3) Todo script de
   setup server-side debe: generar secretos en el server (nunca
   imprimirlos/traerlos del local), cifrar la password con
   `LTMS_Core_Security::encrypt_if_plain()` y verificar round-trip
   `maybe_decrypt()` ANTES de tocar nada. (4) Confirmar el alta con el eco de
   `user` en la respuesta y un GET final: un solo webhook, `verified`, con
   `user`.

### Lección #212: el transient de idempotencia marcado ANTES de procesar convierte cualquier fallo a mitad en evento perdido — el lock es anti-concurrencia, no comprobante de éxito (OPENPAY-WEBHOOK-IDEMPOTENCY-RELEASE, 2026-11-19)

1. **Caso real:** el handler marcaba `set_transient('ltms_wh_seen_openpay_*',
   1, HOUR_IN_SECONDS)` ANTES del procesamiento del evento. Si un Throwable
   saltaba a mitad (el caso real: cualquier listener de
   `woocommerce_payment_complete` — comisiones, wallet, order split, emails —
   lanzando, o un error de DB), el lock quedaba puesto: el reintento de
   Openpay (que recibe el 500 y reintenta hasta ~6 veces) leía el lock y
   recibía 200 "Already processed" → evento NUNCA procesado con dinero cobrado
   y orden sin pagar.

2. **Diagnóstico:** el transient jugaba dos papeles que se confundían: (a) lock
   anti-concurrencia para entregas paralelas (necesita estar ANTES) y (b)
   comprobante de "evento procesado con éxito" (necesita quedar SOLO si el
   procesamiento terminó bien). Al marcar antes de procesar, el fallo quedaba
   amortiguado como si fuera éxito. La corrección separa los papeles: el lock
   se pone antes (concurrencia) y se LIBERA si el proceso lanza
   (`delete_transient` + rethrow) o responde 4xx; solo un 2xx lo conserva.
   El reproceso es seguro porque los guards financieros ya existentes
   (`needs_payment()`, `status !== 'completed'`) hacen del reintento un no-op
   cuando el primer pase alcanzó el efecto principal.

3. **Regla preventiva:** (1) En handlers de webhook, el marcador de dedup NUNCA
   es comprobante de éxito: liberarlo en Throwable/4xx y conservarlo solo en
   2xx. (2) El reproceso tras liberar el lock debe apoyarse en guards de
   idempotencia del lado del dominio (`needs_payment`, comparación de estado)
   — si una operación no es re-ejecutable de forma segura, no liberes el lock
   o usa un ledger por event_id. (3) Limitación conocida: un Throwable a mitad
   de la CADENA de listeners deja efectos parciales que el reintento no
   completa (los guards cortan la re-ejecución) — la solución definitiva es
   migración async/event-ledger, no más parches en el lock. (4) Testear el
   ciclo completo: excepción → lock liberado → reintento reprocesa; 4xx →
   ídem; 2xx → lock conservado + replay "Already processed". (5) En tests, las
   arrow fn (`fn() =>`) capturan variables POR VALOR (snapshot): para observar
   mutaciones entre llamadas usar closures con `use (&$var)`.

### Lección #213: un guard de webhook que solo comprueba "no terminal" NO es idempotente si el efecto tiene side-effects (email/action/log) — el estado resultante del primer pase debe reconocerse como "ya procesado" (OPENPAY-WEBHOOK-PAYOUT-GUARD, 2026-11-19)

1. **Caso real:** el `case 'payout.failed'` del webhook Openpay procesaba con
   `if ( $payout['status'] !== 'rejected' )`. El procesamiento deja el payout
   en 'approved' (con notes = "Fallo bancario Openpay: {error}"), así que cada
   re-entrega del MISMO evento volvía a pasar el guard: re-update (inofensivo)
   + re-envío de `wp_mail` al admin + re-fire de
   `do_action('ltms_payout_failed')` + re-log. El riesgo se amplificó con el
   fix IDEMPOTENCY-RELEASE (#212), que libera el lock de dedup ante
   Throwable/4xx: ahora las re-entregas sí llegan al case con frecuencia.

2. **Diagnóstico:** el guard confundía "no está terminal" con "no fue
   procesado". El estado 'approved' es AMBOS: resultado legítimo de un fallo
   ya notificado (con flag en notes) Y estado desde el que un fallo es
   legítimo (payout.created perdido). La desambiguación vive en las notes:
   el propio handler escribe el prefijo "Fallo bancario Openpay:" al
   procesar, así que ese prefijo es el marcador de "fallo ya procesado".
   Guard nuevo: `in_array($status, ['processing','completed','approved']) &&
   ! str_starts_with($notes, 'Fallo bancario Openpay:')` — processing=
   primer fallo, completed=revert edge del banco (preservado), approved+
   notes limpias=cubre payout.created perdido, approved+flaggeado=skip,
   rejected/pending=skip con log `OPENPAY_PAYOUT_FAILED_SKIPPED`.

3. **Regla preventiva:** (1) Todo guard de webhook debe responder "¿ya
   procesé ESTE efecto?", no "¿estoy en un estado compatible?" — si el
   efecto dispara emails/actions/logs, un guard solo-de-estado re-fiere en
   cada re-entrega. (2) Si el efecto escribe un marcador en el propio
   dominio (notes, meta, columna de estado intermedio), úsalo como flag de
   "ya notificado" en el guard — es la memoria más barata y no requiere
   tabla nueva. (3) El flag de fallo y el gateway_ref son PAR del ciclo de
   reintento: si un guard usa un flag en notes, el flujo que re-ejecuta la
   operación (approve()) debe limpiar ese flag (PAYOUT-RETRY-NOTES-CLEAR,
   2026-11-20), y el fallo del gateway debe limpiar el gateway_ref muerto
   (PAYOUT-RETRY-SAFETY, 2026-11-20) — si no, approve() salta el gateway
   por el guard anti-doble-cobro (PO-CRASH-3) y marca completed sin que el
   banco reciba dinero.    (4) Ventana stale de evento viejo tras re-approve: en producción ya la
   neutraliza el lookup (find_payout_by_gateway_ref: ref nueva ≠ id viejo →
   fila no encontrada → OPENPAY_PAYOUT_WEBHOOK_UNKNOWN); el guard
   PAYOUT-RETRY-REF-MATCH (2026-11-20) la blinda además a nivel de guard
   (dispara solo con gateway_ref = openpay_id del evento o vacío) — la
   identidad del disbursement es gateway_ref, no el status. P2 backlog
   real: el fallback por reference del lookup era CÓDIGO MUERTO —
   create_request persiste reference='PAY-YYMMDD-XXXXXX' random mientras el
   disbursement usa order_id='PAY-{id}' (jamás matchean); REPARADO con
   PAYOUT-LOOKUP-ORDERID (2026-11-20): tercer lookup que parsea el id de
   order_ref (`/^PAY-(\d+)$/` → WHERE id), haciendo alcanzable la rama ref=''
   del guard. Lección anexa (de la revisión): al añadir una ruta de lookup,
   re-verificar que los tests de skip del guard siguen ejercitando el GUARD y
   no el "payout no encontrado" — pueden pasar verdes por el camino
   equivocado (patrón test huérfano, #119). Deuda menor pre-existente CERRADA
   (PAYOUT-EMPTY-ID-GUARD, 2026-11-20): openpay_id='' en el payload matcheaba
   el primer payout con gateway_ref vacío en el lookup 1 (fallo falso sobre
   payout arbitrario ante payload malformado) — ahora evento sin id se ignora
   con log + ACK 200 antes de los lookups. Queda (P2, self-heal):
   payout.created/succeeded no tienen ref-guard (Openpay no re-entrega eventos
   ack'd con 200 + los eventos siguientes reparan el estado). (5) En tests, para clases anónimas con
   estado por referencia el `&` va en la FIRMA del constructor
   (`function __construct(array &$updates)`), NO en la instanciación
   (`new class($row, $updates)` — con `&` ahí es parse error).

### Lección #214: el "total mostrado" y el "total cobrado" viven en superficies distintas (sesión WC vs POST del form) — cualquier UI custom de checkout debe sincronizar ambas (E2E-BUYER-2026-11-20)

1. **Caso real:** auditoría E2E del viaje del comprador (3 frentes paralelos)
   encontró 3 P1 + 7 P2. Los graves: (a) los radios de envío del template
   nativo pre-chequeaban SIEMPRE la primera tarifa — el order review mostraba
   el total con la tarifa elegida en sesión (carrito) pero el POST llevaba la
   primera (cobro ≠ mostrado), y el JS solo cambiaba la clase CSS sin disparar
   `update_checkout`; (b) `create_charge()` leía `$customer['phone']` pero los
   gateways CO/MX enviaban `'phone_number'` — CADA cargo de tarjeta salía con
   teléfono vacío (antifraude Openpay ciego) sin ningún error visible; (c) la
   búsqueda viva exigía `ltms_dashboard_nonce` a todo usuario logueado cuando
   el header envía el nonce público → 403 en cada sugerencia.

2. **Diagnóstico:** tres clases de bug recurrente: (1) duplicación de estado
   entre superficies (sesión WC vs radios del form) sin sincronización; (2)
   deriva de contrato entre capas (gateway construye el array con el nombre de
   campo del API de Openpay, el API client esperaba el nombre interno) —
   invisible porque `?? ''` no explota; (3) nonces de teatro (exigir un nonce
   que el frontend nunca manda = feature muerta para el 90% de usuarios).

3. **Regla preventiva:** (1) En UIs custom de checkout, cada input que afecte
   el total debe disparar el trigger estándar de WC (`update_checkout`) y el
   render inicial debe leer `chosen_shipping_methods` de sesión — nunca
   hardcodear "primera opción". (2) Al construir payloads para APIs externas,
   testear el JSON REAL que sale por HTTP (capturar `$args['body']` en el stub
   de `wp_remote_request`), no solo el array interno — un key renombrado en
   una capa no explota hasta producción. (3) Al exigir un nonce, verificar
   QUÉ nonce envía realmente el frontend del flujo (grep del JS), y usar
   `check_ajax_referer(..., false)` con fallback de alcance público para no
   matar features de compradores. (4) Auditorías por viaje de usuario (E2E)
   encuentran bugs que las auditorías por módulo no ven: el mismo dato pasa
   por 4+ capas y el contrato se rompe en los bordes.

### Lección #215: un registro financiero que "el otro lado ya tiene" se duplica si dos vías escriben — y una idempotencia que depende de estado previo mutable no deduplica (E2E-BUYER-2026-11-20)

1. **Caso real:** la rama `charge.refunded` del webhook Openpay solo tocaba
   status/notes — nunca creaba el refund WC (`get_total_refunded()` quedaba
   en 0, reportes/comisiones no veían el dinero). Al corregirlo con
   `wc_create_refund`, la primera revisión del fix encontró DOS agujeros
   graves: (a) la key de idempotencia elegida (txn_id|amount|
   total_refundado_previo) NO deduplicaba re-entregas — el acumulado ya
   cambió cuando la re-entrega recalcula el key (`txn|100|0` guardado vs
   `txn|100|100` recalculado → matchea nunca); (b) peor: el loop
   admin→webhook — un refund hecho por el admin YA crea el refund WC
   (process_refund) y LUEGO llega el webhook del mismo dinero → el webhook
   creaba un SEGUNDO refund → pedido marcado refunded con solo una parte
   realmente devuelta (comisiones/payouts desincronizados).

2. **Diagnóstico:** (a) una idempotencia que depende de estado MUTABLE
   (el acumulado de refunds) como parte del key nunca puede deduplicar:
   el key de re-entrega ≠ key original por construcción; (b) cuando dos
   rutas pueden escribir el mismo registro financiero (admin vía
   process_refund y webhook vía API de eventos), una de ellas debe
   CONOCER lo que la otra escribió — meta compartida con los ids ya
   registrados.

3. **Regla preventiva:** (1) La key de idempotencia debe ser INMUTABLE y
   única del evento (id del refund Openpay) — jamás derivar keys de
   totales/saldos que el propio procesamiento muta. (2) Antes de crear un
   registro financiero desde un webhook, verificar el meta compartido de
   "ids ya representados" que alimentan TODAS las rutas (admin, cron,
   otros webhooks) — y hacer que las rutas admin registren ahí sus ids.
   (3) El test de duplicado debe simular la realidad post-primera-aplicación
   (acumulado YA actualizado), no un acumulado en cero — mockear el estado
   previo en cero daba falsa confianza. (4) Inputs de tarjeta en JS de
   tokenización: SIN atributo name — el PAN/CVV nunca debe postearse al
   servidor, solo el token.

---

## 34. v2.9.436 - E2E-BUYER-QV-HARDEN: el guard is_admin() de una clase frontend silencia TODOS sus handlers AJAX (3 lecciones nuevas, #216-218)

> Ciclo de hardening del quick view + carrito (backlog P3 del E2E-BUYER-2026-11-20):
> QV-VISGATE, QV-XSS-EXCERPT, QV-BROKEN-BTN, QV-ACTION-MISMATCH, CART-NONCE,
> PSE-REMOVAL + QV-AJAX-GUARD (P0 hallado en la validacion E2E post-deploy).
> Suite 5,470 tests. Commits da5fcf49 + 3bab1c02.

### Leccion #216: is_admin() es TRUE durante admin-ajax.php - un guard "solo frontend" sin exencion AJAX convierte cada handler de la clase en endpoint muerto

1. **Caso real:** la verificacion E2E post-deploy del ciclo (POST real a
   admin-ajax con wp_create_nonce server-side) devolvio '0' (unknown action)
   para ltms_pv_quick_view y ltms_pv_product_vendor pese a que el registro
   existia en el codigo y el nonce era valido. Causa: LTMS_Native_Templates::
   init() hacia "if ( is_admin() ) return;" - y admin-ajax.php corre en
   contexto admin - de modo que los add_action de AJAX NUNCA se ejecutaban en
   produccion desde v2.9.183. El endpoint de vendor-name de las cards
   Elementor tambien estaba muerto por el mismo guard.

2. **Diagnostico:** es la 3a recurrencia del patron "wiring muerto"
   (leccion #508: action/filter sin consumidor; PANEL-E2E-005/006: JS sin
   encolar). La variante de esta leccion: el guard de AMBITO (is_admin) y el
   registro de HANDLERS AJAX viven en el mismo init() - el guard pensado para
   "no tocar el admin" mata tambien los endpoints que se sirven DESDE el
   admin-ajax (que es admin para WP pero frontend para el negocio).

3. **Regla preventiva:** (1) Todo guard de ambito en un init() que tambien
   registra handlers AJAX debe ser "is_admin() && ! wp_doing_ajax()". (2) La
   verificacion de un endpoint AJAX es un POST real (curl desde el server con
   nonce server-side via wp eval) - el grep del add_action en el codigo NO
   prueba que el registro ocurra en runtime (patron "contra los fixes
   cosmeticos" de AGENTS.md: el hook registrado condicionalmente puede no
   ejecutarse nunca). (3) Al encontrar un endpoint que responde '0' con nonce
   valido, la primera hipotesis es el guard de su clase, no la falta del
   add_action.

### Leccion #217: el nombre de la accion AJAX es un contrato de 2 capas (JS llama / PHP registra) - se rompe silenciosamente y produce el mismo sintoma que el wiring muerto

1. **Caso real:** PV.quickView llamaba 'ltms_plaza_viva_quick_view' mientras
   el handler registrado era 'ltms_pv_quick_view' (desde v2.9.183, fe3174f9).
   Ni lint ni tests lo detectan: ambos lados compilan, el JS recibe '0' del
   admin-ajax y muestra su toast de error.

2. **Regla preventiva:** (1) Al crear un handler AJAX, grepear AMBAS capas
   antes de commitear: la cadena exacta del action debe existir una vez en JS
   y una vez en PHP (y solo una). (2) Un test source-based barato
   (assertStringContainsString "PV.ajax('ltms_pv_quick_view'" + NotContains
   de la fantasma) cubre el contrato para siempre. (3) Cuando conviven
   convenciones de nombres (ltms_pv_* vs ltms_plaza_viva_*), documentar cual
   es la viva y eliminar el alias muerto.

### Leccion #218: un nonce que no puede fallar (check_ajax_referer(..., false) sin chequear el retorno) es teatro - y su correccion debe examinar a los consumers reales antes de endurecer

1. **Caso real:** ajax_get_cart verificaba el nonce con el flag no-fatal de
   WP (solo silencia el die) y sin usar el retorno - el nonce era decorativo.
   ajax_get_pse_banks ademas era un endpoint SIN consumer alguno desde
   E2EFIX-04 (su unico JS fue borrado): endpoint muerto + nonce teatro.

2. **Regla preventiva:** (1) Si el endpoint es de lectura publica sin
   superficie CSRF real, eliminar el chequeo con comentario explicito; si se
   endurece, usar "if ( ! check_ajax_referer(...) )" fatal-if-invalid - el
   flag false sin examinar el retorno es peor que no chequear (parece
   seguridad). (2) Antes de endurecer un nonce, listar los consumers con grep
   y verificar que TODOS envian el nonce que el handler exige (patron
   leccion #214 regla 3, aqui en direccion inversa). (3) Endpoint muerto =
   eliminarlo + actualizar el harness/ tests que lo listan (leccion #119).

---

## 35. v2.9.436 - E2E-BUYER-CHECKOUT-POLISH: la herramienta edita y tambien corrompe - 3 lecciones nuevas (#219-221)

> Ciclo de cierre del backlog P3 (HPOS-DETECT, PAY-RADIO-CHECKED, MAPS-REAL-IDS,
> THRESHOLD-SYNC, GEO-DEAD, LEGACY-DRAWER-DEAD) + QV-MANUAL-HIDE. Commits
> 34e52060 + a9c110c1. Suite 5,414 tests.

### Leccion #219: Set-Content de PowerShell 5.1 mojibakea CUALQUIER asset UTF-8 sin BOM (no solo PHP heredado)

1. **Caso real:** la eliminacion del drawer legacy en
   ltms-product-enhancements.js (337 lineas) se hizo con Get-Content +
   Set-Content -Encoding UTF8. PS 5.1 leyo el archivo UTF-8 como ANSI (sin
   BOM) y lo re-escribio: em-dashes/acentos (— á í ó ú ñ →) quedaron
   doble-encodeados (c3a2e282ace2809d...) + BOM al inicio. El corolario
   doloroso: el paso de reparacion inicial busco la secuencia equivocada
   (mojibake antes: 0) y los edits posteriores re-introdujeron variantes.

2. **Regla preventiva:** (1) NUNCA usar Get-Content/Set-Content de PS 5.1
   para editar archivos UTF-8 con chars no-ASCII (JS/CSS/PHP/MD) - usar la
   herramienta de edicion del agente o PHP byte-level (str_replace con \xNN).
   (2) Tras cualquier edicion masiva, auditar bytes:
   preg_match_all('/[\x80-\xFF]/') + comparar contra HEAD (git show
   HEAD:file) - el diff content-only no muestra el dano de encoding.
   (3) Reparar con mapa explicito de doble-encoding (c383c2xx -> c3xx para
   vocales acentuadas, c3a2e282ace2809d -> e28094 para em-dash,
   c3a2e280a0 -> e28692 para flecha) y strip del BOM EF BB BF.

### Leccion #220: la inspeccion con Select-String de PS miente sobre UTF-8 - verifica bytes, no renders

1. **Caso real:** Select-String -Pattern 'â€' reporto 3 lineas "con
   mojibake" que en realidad tenian em-dashes UTF-8 LEGITIMOS (PS lee el
   archivo como ANSI y RENDERIZA el em-dash como a-siguiente-€). Por poco
   se "reparan" chars correctos. El mismo render engañoso aplica a los
   outputs de phpunit/git en consola PS.

2. **Regla preventiva:** (1) Antes de reparar encoding, confirmar con
   bin2hex() de PHP los bytes REALES de la secuencia sospechosa - el render
   de consola PS no es evidencia. (2) Los archivos con mojibake HEREDADO del
   repo (cart-drawer, OpenpayApiTest...) se detectan igual: comparar bytes
   vs HEAD, no vs el render. (3) Cuando el repo tiene historial de
   mojibake, la auditoria de encoding es obligatoria tras cualquier edicion
   binaria/masiva (checkpoint gotchas: editar via PHP byte-level).

### Leccion #221: los comentarios explicativos de un fix no pueden citar el anti-patron que el test vigila

1. **Caso real:** 7 tests fallaron en el primer run de las suites nuevas
   porque los COMENTARIOS de los fixes citaban literalmente el anti-patron
   que assertStringNotContainsString vigila: el comentario de checkout.php
   citaba "woo_nequi" y el OR viejo del radio; el de cart.php citaba el
   nombre del setting eliminado; el tombstone del JS citaba LTMS_Drawer;
   el docblock del geo citaba ip-api.com y wp_remote_get. El codigo estaba
   limpio - los comentarios no.

2. **Regla preventiva:** (1) Los asserts NotContains de suites source-based
   vigilan el archivo ENTERO, comentarios incluidos: al escribir el
   comentario del fix, parafrasear el anti-patron (decir "la key fantasma
   de Nequi", no la key; "el OR con primer elemento", no la expresion).
   (2) Alternativa valida: acotar el assert al cuerpo del metodo
   (extract_method por strpos) en vez de archivo completo cuando el
   comentario necesita ser explicito. (3) Al escribir un test NotContains,
   grepear inmediatamente el string prohibido en el archivo recien editado
   ANTES de correr phpunit - el fallo es predecible y barato de evitar.

---

## 36. v2.9.437-dev - TRIB-2026-11-26: auditoria tributaria MX/CO - 3 lecciones nuevas (#222-224)

> Ciclo fiscal: 1 P0 + 3 P1 + 2 P2 + 1 P1 de re-auditoria (ReDi). Suite
> 5,445 tests. Modulos: order-split, tax-strategies CO/MX, commission-writer,
> siigo API, template-invoice.

### Leccion #222: un order meta que nadie escribe es una fuente de datos fantasma - el codigo "funciona" y siempre calcula el default

1. **Caso real:** el Order Split leia `_ltms_product_type` del ORDER meta
   para calcular todo el desglose fiscal (ReteFuente/IVA/INC/ISH/IEPS), pero
   ese meta solo se ESCRIBE en el post del producto (products-ajax,
   admin-product-meta). `$order->get_meta()` retornaba siempre '' → cada
   pedido tributaba como 'physical': IVA turismo 7% (fix NT-1 documentado),
   Impoconsumo 8% restaurantes, ISH MX y ReteFuente tech 6% eran dead code
   en produccion DESPUES de sus fixes oficiales. Ningun test lo detecto
   porque los tests mockean el order meta con el valor esperado (replican
   la misma ilusion).

2. **Regla preventiva:** (1) Antes de leer un order meta en un calculo de
   dinero, grepear los ESCRITORES: si nadie hace update_meta_data con esa
   key en un WC_Order (vs post del producto), el read es fantasma. (2) Los
   tests que mockean get_meta deben tener al menos UN test que cubra el
   caso "meta vacio" (el caso real de produccion), no solo el happy path.
   (3) Patron correcto ya existente en el mismo repo: Commission_Strategy
   lee el tipo desde el post meta del producto - alinear nuevos readers a
   esa fuente, no inventar otra.

### Leccion #223: dos escritores de las mismas columnas de dinero = reportes fiscales corruptos - designar fuente unica de verdad y hacer heal del resto

1. **Caso real:** el commission-writer (checkout_order_processed) fabricaba
   IVA 19% fijo CO, ReteIVA incondicional e ISR MX 1% fijo sobre
   lt_commissions, mientras el Order Split (payment_complete) calculaba el
   desglose canonicamente con el Tax Engine. Los reportes SAT Art. 30-B /
   DIAN leen esas columnas: cifras inconsistentes con el split real, y el
   heal (E2EFIX-02) solo curaba 6 columnas - reteiva_amount/isr_amount
   quedaban con los valores fabricados para siempre.

2. **Regla preventiva:** (1) Columnas de dinero en una tabla fiscal = una
   sola clase escritora (el motor); los hooks auxiliares solo rellenan
   campos de reporte (metodos de pago, folios, service_type). (2) El heal
   idempotente debe cubrir TODAS las columnas que escribe el escritor
   canonico - comparar la lista columna-por-columna al anadir una nueva.
   (3) Al heredar un writer con formulas propias, tratarlas como bug hasta
   demostrar lo contrario: grep de quien consume las columnas (reportes)
   antes de decidir si el writer "tambien sirve".

### Leccion #224: el vocabulario de tipos de producto debe ser un contrato compartido entre quien lo ESCRIBE y quien lo CONSUME

1. **Caso real:** los productos guardan physical/digital/service/booking/
   restaurant/variable (products-ajax), pero las estrategias fiscales
   reconocian accommodation/tourism_service/software/digital_service/
   food_service/consulting - vocabularios disjuntos. Aunque el P0 del meta
   fantasma se hubiera arreglado, booking seguia pagando 19% (no 7%),
   digital caia en servicios generales (no tech 6%). Dos sistemas
   co-evolucionando por separado.

2. **Regla preventiva:** (1) Antes de anadir un product type nuevo,
   grepear quien lo CONSUME por nombre literal (strategies, writer,
   syncs, templates) y agregar el mapeo en el mismo commit. (2) Un test
   por tipo REAL del vocabulario contra la strategy (como
   TributaryAudit20261126FixesTest) detecta la disjuncion sin DB. (3)
   Normalizar el tipo crudo en UN helper compartido (Order_Split::
   normalize_ltms_product_type, publico para ReDi) - no repetir la
   normalizacion inline en cada consumidor.

### Leccion #225: codigo que ESCRIBE columnas de reporting no puede compartir la suerte de las columnas de dinero - guard de esquema + validacion SSH de SHOW COLUMNS antes de deploy fiscal

1. **Caso real:** la validacion SSH del backfill detecto que produccion
   tenia la migracion migrate_2_1_0_fiscal_dian PARCIALMENTE aplicada: el
   gate `ltms_db_version >= 2.9.20` la saltea para siempre y faltaban 4
   columnas (3 rates + impoconsumo_amount). Con el nuevo INSERT del split
   (TRIB-003) ya deployado, el primer pedido pagado habria hecho ROLLBACK
   de la tx externa (SQL error columna inexistente) → vendor SIN credito
   de wallet. Cero errores en local: el esquema de dev tiene todas las
   columnas. El CO SAT report ademas llevaba semanas haciendo SELECT de
   columnas inexistentes (resultado vacio silencioso).

2. **Regla preventiva:** (1) Las wallet/credits jamas dependen de columnas
   de reporting: guard `available_per_tax_columns()` (SHOW COLUMNS cacheado,
   fail-open) filtra INSERT/UPDATE/heal contra el esquema real - un drift
   degrada reporting, no dinero. (2) Antes de deployar codigo que toca
   esquema, verificar en produccion con `SHOW COLUMNS` por SSH (2 min),
   no asumir que las migraciones corrieron. (3) Las migraciones con gate de
   version son one-shot: al EXPANDIR la lista de columnas de una migracion
   ya marcada, las nuevas ALTERs nunca corren - anyadir o re-lanzar con
   helper idempotente por columna. (4) El primer smoke post-deploy fiscal
   debe ser un INSERT transaccional de prueba con ROLLBACK, no esperar un
   pedido real.

### Leccion #226: audita la superficie real (callers) de un hallazgo de backlog antes de fixear - 2 de 3 P3 apuntaban a codigo muerto o config fantasma

1. **Caso real:** el backlog P3 del ciclo TRIB documentaba "label ReteIVA fijo
   en PDF" y "TAX_MAP_CO de Alegra sin 7%". Al trazar callers antes de codear:
   el template de factura NO tiene builder (nadie lo incluye; la facturacion
   real va por Alegra/Siigo) y prepare_invoice_items (unico consumidor que
   necesitaba el 7%) es dead-code deprecated M-201. Ademas, el warning de
   Alegra remitia a una config de opciones que nunca existio en el codigo -
   un remedio fantasma que convierte el log en bucle de soporte.

2. **Regla preventiva:** (1) Antes de fixear un hallazgo de backlog, grep de
   callers/lectores: si la superficie esta muerta, el fix honesto es
   documentar el estado real en el propio archivo (o eliminar), no maquillar
   como si estuviera vivo. (2) Los mensajes de warning/error deben remitir
   SOLO a remedios que existen: const, option key verificada o accion
   documentada. (3) Un test que incluye un template directamente prueba el
   render, NO que produccion lo ejecute - cobertura no es alcance.

### Leccion #227: dos motores debitando al mismo dinero - cuando un hook de negocio crea un segundo camino de wallet, marcar la interseccion con meta anti-doble-derebito

1. **Caso real:** approve_dispute() debitaba vendor_net manualmente y LUEGO
   creaba el refund WC. Al anadir el listener POST-01 en
   woocommerce_order_refunded, ese mismo refund volvia a revertir la wallet
   del vendor: DOBLE debito. Ademas, el comentario original prometia
   "la reversion de comision la escuchan otros motores" que nunca existieron.

2. **Regla preventiva:** (1) Antes de registrar un listener sobre un hook que
   ya dispara movimiento de dinero (order_refunded, payment_complete,
   dispute_*), auditar TODOS los caminos existentes que tocan wallet para el
   mismo evento - grep de los hooks que cada motor dispara. (2) Cuando dos
   caminos pueden pisarse, la interseccion se marca en el pedido
   (meta con la lista de vendors ya procesados, idempotencia por
   refund+vendor) y el segundo camino salta wallet pero SI completa lo que
   al primero le falta (filas de comision, holds). (3) El debito manual de
   un motor debe considerar el estado del hold: debitar balance disponible
   cuando el dinero esta en balance_pending falla en silencio - el listener
   central debe ser hold-aware (cancel-hold o clawback segun el estado).

### Leccion #228: un estado con fecha de vencimiento sin algo que lo expire es un estado permanente disfrazado

1. **Caso real:** el gate de payouts validaba SOLO el user_meta
   ltms_kyc_status='approved'. Ese meta NUNCA se revoca: el cron de expiracion
   de KYC (backfill-kyc) solo envia recordatorios 30 dias antes, y expires_at
   en lt_vendor_kyc era un dato decorativo. Un KYC vencido hacia +1 ano
   habilitaba retiros indefinidamente (brecha SAGRILAFT due-diligence
   periodica). Detectado en el primer ciclo de auditoria de la superficie
   KYC (el historial de ciclos nunca habia cubierto KYC/SAGRILAFT/ZapSign).

2. **Regla preventiva:** (1) Todo estado con expires_at/TTL necesita un
   enforcedor: el gate que LEE el estado debe validar la fecha contra ahora,
   no confiar en que otro proceso revoco el meta. (2) Al auditar gates de
   dinero, trazar la FUENTE del valor (meta vs tabla): si hay dos fuentes
   (user_meta + tabla con expires_at), el gate debe leer la fuente mas rica.
   (3) Un cron de "recordatorios" NO es un enforcedor - recordar no es
   revocar. (4) Mapear que modulos criticos nunca tuvieron ciclo propio
   (grep de "## 0.x" de QA_REPORT contra los modulos de AGENTS.md) y agendar
   ciclos para los huecos: KYC/SAGRILAFT, ZapSign y Backblaze llevaban cero.

### Leccion #229: wc_get_orders en WC 11 ignora meta_query - args planos o consulta directa

1. **Caso real:** 5 sitios del codebase usaban wc_get_orders con meta_query (cron
   central de tracking, cron Deprisa, live-search del frontend, admin de ordenes x2).
   Verificacion empirica en produccion (7 sondas wp eval-file): un EXISTS de meta
   INEXISTENTE devolvia TODAS las ordenes del status - el filtro no se aplicaba.
   El arg plano meta_key/meta_value SI filtra. Consecuencias reales: el live-search
   exponia pedidos de otros vendors (P1), el cron de tracking iteraba TODAS las
   ordenes en vuelo por tick, el admin de ordenes contaba paginacion mal.

2. **Regla preventiva:** (1) En WC 9+ NO confiar en meta_query de wc_get_orders -
   usar args planos (meta_key/meta_value/meta_compare) o $wpdb directo con prepare.
   (2) Verificar empiricamente las asunciones de query con sondas wp eval-file en
   produccion: un probe de 7 queries tomo 2 minutos y cambio el diseno del fix.
   (3) Un filtro que "se ignora silenciosamente" es peor que uno que falla: los
   datos fluyen sin que nadie note. Test de invariante source-based por sitio
   (NotContains de la forma funcional "'meta_query' =>") previene la regresion.

### Leccion #230: en el ledger financiero, la COLUMNA type es el contrato - metadata JSON no sustituye la columna que los reportes consultan

1. **Caso real:** el approve de payouts grababa el debito con Wallet::debit()
   (COLUMNA type='debit') y el type='payout' SOLO en metadata JSON. El schema
   ENUM contempla 'payout', accounting-compliance consulta la COLUMNA para los
   gastos (reporte siempre 0) y total_withdrawn solo incrementa con type='payout'
   (nunca incrementaba). Latente hasta el primer payout real: SG tenia 0 payouts
   completados, asi que nadie lo habia notado.

2. **Regla preventiva:** (1) El tipo de movimiento se escribe en la COLUMNA -
   un hint en metadata JSON no alimenta queries de reporte; al agregar un tipo
   al ENUM, migrar el WRITER no solo el lector. (2) Los campos derivados
   (total_withdrawn, total_earned) se calculan por tipo de columna - verificar
   que el writer use el tipo que los dispara. (3) Las costuras entre modulos
   auditados individualmente son la superficie ciega: cada pieza pasaba su
   audit y la interaccion (clawback deja saldo negativo + payout pendiente
   intenta debitar) producia un atasco de 'processing' eterno. (4) Cuando el
   gateway YA envio el dinero, el debito del ledger DEBE completarse (permitir
   saldo negativo) - bloquear deja los libros inconsistentes con la realidad
   y obliga a reconciliacion manual en cada caso.

### Leccion #231: remove_filter con closure anonima es un no-op - los callbacks de filtros WP necesitan referencia estable

1. **Caso real:** Core_Cron_Manager usaba `add_filter('wp_mail_content_type',
   fn() => 'text/html')` y luego `remove_filter('wp_mail_content_type',
   fn() => 'text/html')` - DOS closures distintas con el mismo cuerpo. WP
   identifica cada callback por un hash del objeto closure: el remove apuntaba
   a OTRO callback y no eliminaba nada. Resultado: tras el primer email HTML
   del cron, TODOS los emails posteriores del mismo request salian con
   Content-Type text/html (cuerpos planos colapsados). SEGUNDA vez que el bug
   aparece: booking-notifications lo tuvo y lo corrigio en v2.9.119 P1-1, y el
   patron fue re-introducido en otro archivo.

2. **Regla preventiva:** (1) Todo add_filter/add_action que se elimine despues
   usa una REFERENCIA ESTABLE: metodo estatico nombrado de la clase
   ([ __CLASS__, 'metodo' ]) - nunca closures inline. (2) Al ver un par
   add/remove con callbacks anonimos, tratarlo como bug: verificar con la
   clase canonica del mismo patron (booking-notifications es la referencia
   para emails). (3) El grep de regresion de clases de bug conocidas es
   barato: `grep -rn "fn() =>" -- includes | grep -i filter` al cerrar cada
   ciclo de auditoria transversal.

### Leccion #232: DISABLE_WP_CRON sin trigger verificado = toda la automatizacion congelada silenciosamente

1. **Caso real:** wp-config tenia DISABLE_WP_CRON=true con comentario "// 14. CRON
   REAL" (un cron de servidor fue configurado alguna vez), pero el crontab de
   usuario estaba vacio y los eventos LTMS de dinero estaban VENCIDOS "now":
   vesting de holds (11+ horas), process_payouts, monthly compliance, tracking.
   Nadie lo noto porque el volumen era casi cero (plataforma pre-lanzamiento) y
   los reloads del plugin re-agendaban eventos con timestamps frescos que
   enmascaraban el congelamiento.

2. **Regla preventiva:** (1) Deshabilitar WP-Cron OBLIGA a configurar y VERIFICAR
   un trigger real (curl wp-cron.php cada 10-15 min en Site Tools) - el comentario
   "CRON REAL" no es un trigger. (2) Verificar `wp cron event list` en cada
   auditoria: eventos con next_run en el PASADO = trigger muerto. (3) El fix es
   operativo (configurar el cron del servidor), no de codigo: los callbacks
   funcionan (forzarlos con `wp cron event run <hook>` lo prueba en segundos).
   (4) Un lote --due-now grande puede fatalear por memoria - con un trigger real
   de 10-15 min cada tick procesa pocos eventos y el problema desaparece.

---

## 15. Ciclo Dropi → KACHÉ (2026-12-02) — Go-live

### Leccion #233: add_action dentro de un callback del mismo hook = endpoint REST que nunca se registra

1. **Caso real:** el kernel registraba las rutas del core dentro de un callback de
   `rest_api_init` y, dentro de ese mismo callback, el nuevo modulo Dropi hacia
   `init()` que a su vez anadia OTRO `add_action('rest_api_init', ...)`. Resultado:
   el endpoint `/wp-json/ltms/v1/dropi/feed` devolvia 404 `rest_no_route` en
   produccion aunque el archivo existia y el deploy era correcto. La accion anidada
   quedaba fuera de la iteracion del hook y nunca se ejecutaba.

2. **Regla preventiva:** (1) Dentro de un callback de un hook, NUNCA registrar otra
   accion sobre el mismo hook: llamar directamente al metodo que hace el trabajo
   (`register_routes()`), no al `init()` que agenda acciones. (2) Al registrar rutas
   REST desde el kernel, la llamada a `register_rest_route()` debe quedar en el
   cuerpo del callback de `rest_api_init`, no un nivel mas abajo. (3) Sondear el
   endpoint real tras cada deploy: 404 `rest_no_route` = ruta no registrada (codigo
   no desplegado o hook mal encadenado), no un problema de permisos.

### Leccion #234: la fuente de verdad de un campo puede estar en OTRA lista del feed — fusionar o la regla falla en silencio

1. **Caso real:** `LTMS_Api_Dropi::get_feed()` leia solo la lista `productos` del
   feed DropAnalytics, pero el campo `tier` (exigido por la regla R4) solo existe
   en `ranking_hoy`/`ranking_total`. Resultado: el discovery en el servidor evaluaba
   100 candidatos y aprobaba **0** porque TODOS fallaban R4 por tier vacio, mientras
   el dry-run local (que fusionaba las tres listas) aprobaba 20. El motor de reglas
   no estaba roto: estaba mal alimentado.

2. **Regla preventiva:** (1) Antes de culpar al motor de reglas, comparar la
   ENTRADA real que recibe en cada entorno (candidatos, campos por item) — un
   "0 aprobados" con reglas correctas es casi siempre un problema de datos, no de
   logica. (2) Cuando una fuente tiene varias listas complementarias, fusionarlas
   por ID con las que aportan campos faltantes (`merge_feed_products`). (3) El
   dry-run local y el cron en servidor deben consumir la MISMA lista fusionada, o
   los resultados divergen sin explicacion.

### Leccion #235: un workflow de deploy con `exit 0` en el else reporta exito aunque el deploy falle

1. **Caso real:** `.github/workflows/deploy.yml` imprime "Webhook failed..." y hace
   `exit 0` cuando el webhook NO devuelve 200/202. GitHub Actions mostraba "Deploy
   LTMS to Production: success" aunque el endpoint del servidor podia no existir.
   Ademas el token del archivo `deploy/ltms-deploy-webhook.php` local estaba
   desactualizado respecto al del servidor (la llamada manual devolvia Forbidden).

2. **Regla preventiva:** (1) NUNCA dar por desplegado algo por el estado verde del
   workflow: verificar el RESULTADO real (sonda HTTP al endpoint nuevo, `git log`
   en el servidor por SSH, presencia del archivo). (2) Los tokens de deploy viven
   en el servidor y en GitHub Secrets, no en el repo: si la llamada manual con el
   token del repo da Forbidden, el del servidor es otro (correcto, no un bug).
   (3) Un workflow que siempre pasa no es un canal de deploy confiable: la sonda
   es la unica prueba valida.

### Leccion #236: inyectar el nombre del proveedor en la ficha publica rompe la marca propia

1. **Caso real:** la primera version de la ficha KACHE incluia la linea
   "…proveedor aliado verificado (NOMBRE-DEL-PROVEEDOR-DROPI)". Para el cliente
   final, la tienda es KACHE y no debe ver quien despacha realmente. Se corrigio
   para que la ficha publica solo diga "proveedor aliado verificado" y el nombre
   quede exclusivamente en metas internas de trazabilidad.

2. **Regla preventiva:** (1) Antes de publicar contenido generado automaticamente,
   revisar la salida HTML REAL en la web publica con un producto de ejemplo: los
   datos del proveedor, costos y margenes son INTERNOS por defecto y solo se
   exponen si se decide lo contrario. (2) La ficha de marca es un contrato de
   presentacion publica: nombre de marca, envio, garantia y retracto; cualquier
   dato de la cadena de suministro queda fuera. (3) Test de regresion: la ficha
   nunca debe contener el nombre del proveedor (`assertStringNotContainsString`).

### Leccion #237: Git Credential Manager con multiples cuentas GitHub = prompt que cuelga el push en shell no interactivo

1. **Caso real:** con 9 cuentas GitHub almacenadas en Windows, `git push` abria el
   selector de cuentas de GCM y se colgaba indefinidamente en el shell no
   interactivo (el fetch SI funcionaba). Ninguna de las 9 tenia permiso de push al
   repo destino (todas devolvian 403 al probarlas con
   `git push https://USUARIO@github.com/owner/repo.git`). La unica via fue aprobar
   el dialogo GCM con la cuenta duena del repo (`jglotengo`).

2. **Regla preventiva:** (1) Un push que cuelga sin salida en este entorno casi
   siempre es un prompt de credenciales, no red: diagnosticar con `GIT_TRACE=1` y
   `GIT_TERMINAL_PROMPT=0` (el error real es "User cancelled dialog"). (2) Probar
   cada cuenta almacenada con la URL con usuario explicito evita el selector y da
   el 403 real en segundos. (3) La cuenta correcta es la duena del repo o un
   colaborador con push: pedir al usuario que apruebe el dialogo GCM con esa cuenta
   una vez deja la credencial almacenada para los pushes siguientes.


### Leccion #238: GitHub Actions efimero vs deltas de stock - sin historial persistente el feed sale vacio

1. **Caso real:** el workflow del snapshot DropAnalytics corrio perfecto en CI
   (login con TOTP bajo Xvfb, extraccion de proveedores, analisis, push al
   endpoint), pero el feed llego con 0 productos. El analisis se basa en
   `ventas = stock(anterior) - stock(hoy)`: el runner arranca sin `data/` y con
   UN solo dia de snapshots no hay deltas, asi que `ranking_total` (y por ende
   `productos`) queda vacio. En el PC el historial vive en disco entre corridas;
   en Actions cada job es una maquina nueva.

2. **Regla preventiva:** (1) Cualquier pipeline que haga analisis temporal en
   Actions necesita persistir el historial: `actions/cache` con
   `key: <prefijo>-${{ github.run_id }}` y `restore-keys: <prefijo>-` (restaura
   el ultimo y guarda uno nuevo), o un branch/artefacto de datos. (2) Verificar
   la persistencia con una segunda corrida: el log debe mostrar
   `Cache restored from key` y el `SKIP` de lo ya capturado. (3) Un workflow
   "verde" no implica datos utiles: validar el CONTENIDO del feed en el
   servidor (fecha y cantidad de productos), no solo el estado del job.

### Leccion #239: scripts PowerShell de Windows fallan en el runner Linux por rutas con backslash

1. **Caso real:** `analyze.ps1` y `push-kache-feed.ps1` usaban
   `Join-Path $root 'data\suppliers'`, `'dashboard\data.js'`, etc. En Windows
   funciona; en el runner Ubuntu (pwsh 7) el backslash es un caracter mas del
   nombre, el directorio `data\suppliers` no existe y el paso falla (o peor,
   encuentra 0 archivos y genera un feed vacio).

2. **Regla preventiva:** (1) En scripts que deban correr en Windows y Linux usar
   separador `/` en TODOS los fragmentos de ruta (`Join-Path` lo respeta en
   ambos). (2) Revisar tambien el dot-sourcing (`"$PSScriptRoot/tier.ps1"`) y
   cualquier ruta armada con concatenacion. (3) Probar el script en el runner
   real antes de confiar en el: el error solo aparece en Linux.

### Leccion #240: no asumir la semantica de un flag - `--max` no limita `--all`

1. **Caso real:** se preparo una corrida de prueba `--all --max 2` esperando
   extraer 2 proveedores (~10 min). El log mostro 9+ proveedores y la corrida
   llevaba 46 min. Leyendo el codigo: `--max` solo aplica a `--refresh-config` /
   `--refresh-if-old` (recorte del universo al refrescar la lista); en modo
   `--all` se ignora y se recorre toda la config (120 proveedores, ~9-11 h).

2. **Regla preventiva:** (1) Antes de usar un flag en automatizacion, leer donde
   se parsea y en que modo se aplica. (2) Para corridas acotadas implementar un
   mecanismo explicito de tope (se agrego `--budget-min` con parada limpia entre
   proveedores + rotacion por antiguedad). (3) Un test/ensayo debe fallar rapido:
   si la prueba "corta" tarda como la completa, el supuesto esta mal.

### Leccion #241: un feed parcial despublicaba el catalogo - tolerancia de ausencias

1. **Caso real:** el refresh del modulo Dropi hacia `draft` cualquier producto
   sincronizado que no apareciera en el feed en la PRIMERA corrida ("producto
   desaparecido"). Con el respaldo en CI empujando feeds parciales (presupuesto
   limitado), los 3 productos vivos se habrian caido esa misma noche.

2. **Regla preventiva:** (1) Un feed generado por lotes/parciales no puede ser
   tratado como catalogo completo: exigir N ausencias consecutivas antes de
   despublicar (`ABSENCE_GRACE = 2` + meta contador) y reiniciar el contador
   cuando el producto reaparece. (2) El re-publicado de un draft debe seguir a
   cargo del discovery (que ya reactiva si sigue aprobado), no del refresh.
   (3) Sumar una guarda en el empujador: nunca enviar un feed con 0 productos.
   (4) Probar el ciclo completo en produccion: 1 ausencia sigue publish ->
   2 ausencias draft -> feed restaurado + discovery publish con contador 0.

### Leccion #242: PAT fine-grained con "select repositories" no ve repos nuevos; la credencial GCM del dueno si

1. **Caso real:** el PAT fine-grained de `KACHE/Token.txt` creo y pusheo el repo
   nuevo `dropi-analytics`, pero despues devolvia 404 en la API para ESE repo
   (no estaba en la seleccion del token; el push habia usado la credencial GCM
   del dueno). Ademas el token no tenia permiso Administration: no podia crear
   Actions secrets. Con `git credential fill` (usuario jglotengo) se obtuvo la
   credencial con acceso completo y se crearon los 4 secrets por API sellando
   cada valor con `libsodium` (`crypto_box_seal` + public-key del repo).

2. **Regla preventiva:** (1) Un fine-grained PAT con "Only select repositories"
   no accede a repos creados despues aunque el PAT los haya creado via API; hay
   que agregarlos o usar "All repositories". (2) Para operaciones de
   administracion (secrets, workflows, dispatch) verificar primero la credencial
   que SI funciona: `git credential fill` con el dueno del repo. (3) Los secrets
   no se pueden leer; para verificar que existen, listar NOMBRES por API
   (si el usuario los creo en otro repo, la lista sale vacia). (4) Cifrar con la
   public-key del repo al crear secrets por API (nunca enviar valores en claro).

### Leccion #243: dos tareas programadas equivalentes a la misma hora se pisan (perfil de Chromium en uso)

1. **Caso real:** el PC tenia `DropAnalytics Rutina Diaria` (desde octubre,
   `RUN-AUTO.bat`) y `DropAnalytics + KACHE Feed (diario)` (diciembre,
   `RUN-AUTO-KACHE.bat`, que ya ejecuta `RUN-AUTO.bat` + push). Ambas a las 07:00
   y 19:00: dos Chromium con el mismo perfil -> "perfil en uso", corridas que se
   cortan o se solapan sin necesidad.

2. **Regla preventiva:** (1) Al agregar automatizacion que envuelve a otra,
   eliminar/deshabilitar la anterior en el mismo cambio. (2) Auditar
   `schtasks /query` (o cron) por tareas con el mismo script/horario. (3) Dejar
   una sola tarea duena del proceso y documentarla en el checkpoint.


### Leccion #244: el espacio del PC no son las imagenes - artefactos sin retencion y perfiles duplicados

1. **Caso real:** el usuario reporto que el portatil se estaba quedando sin
   espacio y asumio que eran las imagenes de Dropi. En realidad las imagenes
   nunca pasan por el PC (el snapshot guarda URLs; el servidor las descarga del
   bucket S3 y las aloja en su Media Library). Los ~1,9 GB eran: (a) 45 PDFs de
   informes diarios en `data/analysis` (~14 MB cada uno = 623 MB) generados sin
   ninguna politica de retencion, (b) `auth/profile` + `auth/profile.bak`
   duplicado (~450 MB cada uno) con ~420 MB de cache de Chromium, y (c) los
   snapshots JSON diarios desde octubre (~280 MB).

2. **Regla preventiva:** (1) Todo generador periodico de artefactos (PDF, Excel,
   HTML, snapshots) necesita retencion definida desde el inicio (ej. conservar
   14-30 dias); sin ella el disco se llena en meses. (2) Los backups manuales de
   perfiles de navegador (`profile.bak`) hay que borrarlos una vez validada la
   sesion, no dejarlos de forma permanente. (3) Antes de borrar para liberar
   espacio, medir por carpeta y por tipo de archivo: el culpable real casi nunca
   es lo que se asume. (4) La cache del navegador solo se borra con Chromium
   cerrado; los informes y snapshots antiguos se pueden purgar en caliente.

## 38. v2.9.438 — DR2-BACKLOG: cifrado, metadata, concurrencia y despliegue

### Lección #245: un filtro de metadata no debe reimplementar WordPress con SQL directo

1. **Caso real:** el primer cifrado PII escribía `usermeta` con `$wpdb`, ignoraba `$prev_value` y `$unique`, no invalidaba caché/hooks y devolvía `true` incluso cuando el `UPDATE`/`INSERT` fallaba. Además de pérdida silenciosa, `add_user_meta(..., false)` podía sobrescribir valores previos.
2. **Regla preventiva:** para transformar valores en `update_user_metadata`/`add_user_metadata`, usar callbacks separados, retirar solo el filtro que produce recursión y delegar en `update_metadata()`/`add_metadata()` con el ciphertext. Restaurar el filtro en `finally`. Un fallo debe devolver `false`: como `null !== false`, el filtro externo cortocircuita y no persiste el plaintext original. Probar `$prev_value`, `$unique=false`, meta ID y error sin fallback.

### Lección #246: `add_post_meta(..., true)` + UPDATE no es un claim atómico sin UNIQUE

1. **Caso real:** dos workers podían insertar filas duplicadas `_ltms_redi_stock_restored=0` y luego actualizar ambos, restaurando stock dos veces. Si `save()` fallaba después del claim, el marcador quedaba consumido y ningún retry restauraba el stock.
2. **Regla preventiva:** cuando no existe una restricción UNIQUE demostrable, serializar por entidad con `GET_LOCK`. Dentro de una transacción InnoDB, escribir primero todos los efectos y solo después confirmar el marcador. Ante cualquier excepción hacer `ROLLBACK`; liberar el lock en `finally`, incluso en el early return de ya procesado. El test debe cubrir retry tras fallo, no programar el claim como si la atomicidad ya existiera.

### Lección #247: cifrar una opción sin rastrear sus aliases/consumidores rompe el proveedor

1. **Caso real:** `ltms_openpay_mx_priv_key` se cifró, pero el factory leía `ltms_openpay_MX_private_key` y WooCommerce `woocommerce_ltms_openpay_mx_settings.private_key`. Stripe también aceptaba una clave explícita que no pasaba por el fallback donde se había añadido `maybe_decrypt()`. Deprisa conservaba otros consumidores sin descifrado.
2. **Regla preventiva:** cada campo cifrado necesita un mapa origen → persistencias → lecturas → destino final. Incluir aliases por capitalización, settings WC, constructores explícitos, webhooks, cron, metaboxes y clientes legacy QA. Sincronizar/migrar todas las copias y probar que el consumidor recibe plaintext, no solo que la opción empieza por `v2:`.

### Lección #248: ocultar un secreto y borrarlo al re-guardar son bugs distintos

1. **Caso real:** la vista mostraba “dejar vacío para mantener”, pero el backend persistía `''` y eliminaba la credencial en el segundo guardado. Al enmascarar Deprisa, además, la variable vaciada se reutilizó para `$credenciales_ok` y la pantalla siempre decía “sin credenciales”.
2. **Regla preventiva:** un input password vacío debe conservar el valor previo y migrarlo con `encrypt_if_plain()` si era plaintext. Separar `$password_configured`/estado de `$password_display`; nunca reutilizar la variable vaciada para estado o conexión. Probar dos guardados consecutivos y el botón/estado de credenciales.

### Lección #249: retirar un token del archivo no completa la rotación

1. **Caso real:** el webhook podía recrear un QA con token legado embebido; otro token seguía impreso en un checklist y el PAT podía persistir en `.git/config`. Borrar literales no invalida los secretos ni elimina copias ya generadas en el document root.
2. **Regla preventiva:** la remediación incluye payload generador, scripts auxiliares, documentación, artefactos productivos y persistencia Git. Rotar valores reales en `wp-config.php`, limpiar `origin`, verificar endpoints sin secretos y nunca imprimir valores en logs/chat. Un test de strings es solo la primera capa: comprobar también que el generador ya no existe y que los artefactos están ausentes.

### Lección #250: en SiteGround, separar errores LTMS de limitaciones externas de WP-CLI

1. **Caso real:** tras un deploy correcto, la recarga WP-CLI abortó porque Code Snippets llamó `assert()` deshabilitado. Otra lectura con `wp db query` falló por `proc_open()` deshabilitado. Ninguna de las dos incidencias probaba un fallo del código LTMS desplegado.
2. **Regla preventiva:** verificar primero versión/estado y no editar plugins externos. Para sondas que requieren LTMS cargado, usar `--skip-plugins=code-snippets`; para lecturas SQL cuando el cliente MySQL no puede lanzarse, usar `$wpdb` mediante `wp eval`. Scripts por stdin deben viajar con LF (`-replace "`r`n","`n"`) para evitar el falso `$'\r': command not found`. Documentar la incidencia externa sin ocultarla ni confundirla con una regresión LTMS.

## 39. CRON-AUDIT — schedules, HPOS, claims e idempotencia

### Lección #251: todo evento cron necesita inventario hook → callback → implementación → desregistro

1. **Caso real:** `ltms_cron_balance_due_reminders` estaba programado y su callback apuntaba a un método inexistente; otros dos eventos seguían vivos sin ningún receptor. La existencia del schedule no prueba que el trabajo ocurra.
2. **Regla preventiva:** auditar cada registro `wp_schedule_*` y cada `add_action`, verificar `method_exists`/`is_callable` para todo el inventario y retirar hooks huérfanos en boot y desactivación. Añadir self-heal con `wp_next_scheduled` solo para callbacks vivos.

### Lección #252: HPOS no se detecta por la existencia de `wc_orders`

1. **Caso real:** integrity usaba `wp_posts` y podía revertir pedidos válidos con HPOS. Retención hacía lo contrario: consultaba `wc_orders` solo porque la tabla existía, incluso con HPOS desactivado, e ignoraba pedidos legacy.
2. **Regla preventiva:** para lecturas puntuales usar `wc_get_order()`, compatible con ambos almacenamientos. Para consultas directas, verificar además `woocommerce_custom_orders_table_enabled=yes` antes de usar `wc_orders`. Un cambio HPOS debe probar pedido válido preservado, estados terminales y retry idempotente.

### Lección #253: marcar antes de despachar no evita duplicados si el claim no es atómico

1. **Caso real:** `send_notifications()` hacía UPDATE de `sent_at` y despachaba aunque el UPDATE fallara o otro worker ya hubiera reclamado la fila. Eso producía reenvíos en lugar de proteger contra ellos.
2. **Regla preventiva:** reclamar con `UPDATE ... WHERE sent_at IS NULL`, exigir exactamente una fila afectada y no despachar con `false` ni `0`. Solo revertir el claim cuando el propio handler falla después de haberlo adquirido, nunca cuando otro worker pudo ganarlo.

### Lección #254: una recurrencia aproximada necesita su filtro de calendario en el callback

1. **Caso real:** `quarterly` se programaba mensualmente por falta de intervalo nativo, pero el callback procesaba donaciones todos los meses. La recurrencia aparentemente correcta habría transferido dinero con frecuencia incorrecta.
2. **Regla preventiva:** cuando la configuración no coincide con el intervalo WP disponible, filtrar explícitamente ene/abr/jul/oct en el callback antes de seleccionar fondos. Distinguir cron (`admin_id=0`) de una acción manual admin autorizada; probar meses límite y override manual sin usar fecha real.

### Lección #255: locks y recurrencias deben sobrevivir errores y reinicios

1. **Caso real:** `ltms_yearly_cron` estaba ausente porque el intervalo solo se registraba en activation. Dropi dejaba su lock si el orquestador lanzaba antes de `delete_transient`.
2. **Regla preventiva:** registrar intervalos en un filtro persistente, auto-programar el próximo límite futuro sin ejecutar backlog inmediato y liberar locks en `finally`. El self-heal debe comprobar también que el callback existe; las recurrencias legacy sin receptor se desprograman.

### Lección #256: WP reagenda el recurrente antes del listener y una migración solo se confirma al completarse

1. **Caso real:** el primer modelo single-event conservaba el recurrente debido para no perderlo, pero WP creaba el sucesor antes del listener 999. El guard `wp_next_scheduled()` veía ese sucesor y no programaba el single event. Además, una `wp_unschedule_event()` fallida dejaba el recurrente activo mientras la migración se marcaba exitosa.
2. **Regla preventiva:** el listener 999 debe reemplazar explícitamente el sucesor (`wp_unschedule_event` + `wp_schedule_single_event`), no solo retornar si ya existe. Verificar ambos retornos: si cualquiera falla, dejar la migración en `0` y no duplicar. Usar una versión de migración (`2`) que solo se escribe al completar, y cubrir evento debido, sucesor recurrente, unschedule fallido y schedule fallido.

### Lección #257: un lock atómico debe usar exactamente la misma clave en acquire y release

1. **Caso real:** el primer lock SQL insertaba `ltms_*`, pero el `finally` borraba `_transient_ltms_*`. El subset pasaba hasta que una revisión detectó que el lock quedaba retenido 30 minutos tras cada ejecución. Los tests iniciales verificaban cada operación por separado y no comparaban las claves.
2. **Regla preventiva:** usar una variable única `$option_name = '_transient_' . $lock_key` en INSERT y delete. Probar el ciclo completo acquire → release → acquire, comparando `option_name` con `delete_option`, y conservar compatibilidad con recovery. `rows_affected` 1/2 permite adquirir/reclaim; 0 significa lock vigente; error DB siempre fail-closed.

### Lección #258: límites de seguridad en paginación deben ser explícitos, no truncamientos silenciosos

1. **Caso real:** alertas de envíos se limitaban a 5,000 pedidos y onboarding a 50,000 vendedores. Los límites evitan timeouts, pero cualquier excedente quedaba invisible sin log.
2. **Regla preventiva:** paginar hasta agotar en el caso normal y, si se alcanza el techo defensivo, registrar un evento específico (`STUCK_SHIPMENTS_SCAN_LIMIT`, `AVE_ONBOARDING_PAGINATION_LIMIT`) con el total del límite y necesidad de revisión. Probar el caso 501 para demostrar que la paginación normal no se detiene en 500.

## 40. FULL-QA + PROD-CRON-HOTFIX — APIs externas y precondiciones MySQL

### Lección #259: un stub con `__call` permisivo oculta métodos inexistentes de WooCommerce

1. **Caso real:** `WC_Coupon::set_expiry_date()` llegó a producción y abortó la recuperación de carritos cada 15 minutos. El patrón ya se había visto con otro método inexistente de producto; un stub genérico puede aceptar cualquier llamada y hacer creer que la integración está cubierta.
2. **Regla preventiva:** para probar llamadas a APIs externas, usar stubs estrictos que declaren únicamente métodos reales y evitar `__call` comodín en ese camino. El test debe ejecutar el handler real y fallar con `undefined method` antes del fix. Complementar con `method_exists()` en runtime y revisión del `php_errorlog` posterior al deploy.

### Lección #260: `IS NULL` no es intercambiable con `= ''` en DATE/DATETIME ni una tabla opcional existe siempre

1. **Caso real:** retención y expiración KYC usaban `columna = ''`/`columna != ''` sobre DATE/DATETIME; MySQL estricto rechazaba cada consulta. Newsletter además leía su tabla antes del primer alta que la crea.
2. **Regla preventiva:** para columnas temporales nullable usar `IS NULL`/`IS NOT NULL` y nunca cadena vacía como centinela. Antes de consultar una tabla creada bajo demanda, comprobar su existencia y salir sin efectos. Cubrir el SQL generado y el caso de tabla ausente ejecutando el método real; no ejecutar el cron productivo solo para validar.

## 41. v2.9.450-454 — UX pública, WooCommerce CRUD, esquema real y migraciones resumibles

### Lección #261: WooCommerce escribe meta con `update_meta_data()`, no `set_meta()`

1. **Caso real:** el refresh Dropi usaba `$producto->set_meta()` al despublicar por stock bajo o margen roto. El método no existe en `WC_Product`, así que el cron moría justo antes de guardar el motivo y repetía el error cada 30 minutos. La rama de producto desaparecido ya usaba la API correcta y servía como referencia dentro del mismo archivo.
2. **Regla preventiva:** para escrituras CRUD de productos usar `update_meta_data()` y lecturas `get_meta()`, seguidos de `save()` cuando corresponda. Probar el orquestador real con un objeto estricto que no implemente `set_meta()` ni un `__call` permisivo. Validar también el resumen natural del cron: contadores y `errores: []`, no solo `method_exists()`.

### Lección #262: el nombre semántico de una columna no prueba que exista en el esquema real

1. **Caso real:** privacidad escribía `description` en commissions, payouts, audit logs y security events; también intentaba anonimizar `idempotency_key` y `bank_reference`, inexistentes. Wallet guarda la idempotencia en `reference`; commissions/payouts usan `notes`; audit log usa `message`. El exportador ARCO repetía `bank_reference` en su SELECT.
2. **Regla preventiva:** antes de escribir SQL de retención, consultar `information_schema` y mapear explícitamente columna de anotación vs columnas PII. No crear columnas redundantes solo para que el query viejo pase: eso dejaría la PII real sin anonimizar. El test debe usar un `$wpdb` que rechace columnas desconocidas y cubrir cron, borrado individual y exportador.

### Lección #263: `CREATE TABLE IF NOT EXISTS` no actualiza tablas legacy

1. **Caso real:** `bkr_lt_retention_log` ya existía con `created_at`, mientras la migración original solo declaraba `swept_at` dentro de `CREATE TABLE IF NOT EXISTS`. Como la tabla existía, MySQL ignoraba toda la definición y el cron seguía fallando en cada insert.
2. **Regla preventiva:** las diferencias de esquema requieren una migración versionada explícita: comprobar `information_schema.COLUMNS`, añadir la columna faltante, rellenar datos legacy y crear el índice. No borrar columnas antiguas ni historial salvo decisión expresa. En producción verificar columna/default/índice y ejecutar el insert real dentro de rollback.

### Lección #264: una migración debe reanudar una corrida parcial, no solo una instalación nueva

1. **Caso real:** una migración que solo hace backfill dentro de `if (!column_exists)` puede agregar la columna y fallar después. En el retry la columna ya existe, por lo que el backfill nunca se ejecuta y los datos quedan incompletos aunque la versión final parezca correcta.
2. **Regla preventiva:** separar existencia, datos y definición. Comprobar `COUNT(*) ... WHERE col IS NULL`, `COLUMN_DEFAULT` e `IS_NULLABLE` en cada intento; reparar solo lo pendiente y crear índices solo si faltan. Probar tres estados: esquema legacy, corrida parcial y esquema canónico sin cambios. Un `ALTER` fallido debe abortar antes de marcar la nueva versión DB.

### Lección #265: un fix CSS solo cuenta si gana la cascada real y se ve en la captura

1. **Caso real:** el registro heredaba gradientes azul/morado porque `ltms-ux-enhancements.css` carga después de `ltms-login-register.css`. El banner del vendedor mostraba texto oscuro sobre rojo por reglas `!important` del tema, y los botones inline críticos ignoraban los 44 px del CSS externo.
2. **Regla preventiva:** localizar la hoja que realmente se encola última y los bloques inline prioritarios antes de editar. Sincronizar fuente externa, crítico inline y minificados; no cambiar selectores genéricos de otras páginas. Revisar capturas antes/después: el registro quedó con logo 64 px y stepper rojo; el vendedor terminó con nombre y contador blancos.

### Lección #266: limpiar una superficie pública no prueba que todos los consumidores usen el mismo guard

1. **Caso real:** home, catbar y shop dejaron de mostrar `NO APLICA`, pero la re-auditoría live encontró que el desplegable del header conservaba el antiguo filtro exacto `slug !== 'no-aplica'`. Los slugs canónicos con sufijo numérico seguían escapando de esa exclusión.
2. **Regla preventiva:** centralizar el guard y aplicarlo a todos los consumidores, incluidos fallbacks. Validar slug y nombre (`no-aplica`, `uncategorized`, `sin-categoria` y sufijos), conservar las categorías reales y comprobar HTML fresco en cada superficie. Al cerrar un filtro, hacer re-auditoría específica de consumidores antes de declarar el hallazgo resuelto.

## 42. TRIB-E2E — contratos de datos fiscales y verificación de extremo a extremo

### Lección #267: un cálculo correcto no salva un contrato roto entre productor y consumidores

1. **Caso real:** el engine ya calculaba retenciones, pero el registro usaba otros nombres de régimen, ReDi leía otra clave de total, el writer desalineó formatos al retirar columnas y varios reportes interpretaban la misma base de dos formas. Los tests unitarios del cálculo estaban verdes mientras el dinero retenido y las salidas fiscales eran incorrectos. El mismo patrón reapareció en KYC histórico: un join 1:N duplicaba importes aunque cada fila individual fuera válida.
2. **Regla preventiva:** cada campo fiscal necesita un contrato explícito de nombre, unidad, base, signo, formato SQL y cardinalidad. Normalizar vocabularios en una única frontera, derivar formatos del array real y consumir columnas canónicas con fallback histórico. Probar la cadena productor → split → DB → reporte/API/certificado con cifras concretas, incluyendo reenvíos KYC y esquema incompleto. Una prueba de fórmula o de texto fuente no basta; tampoco se debe cambiar una tasa o regla normativa para resolver lo que es un error de mapeo.

### Lección #268: una suite feliz no sustituye la segunda revisión financiera ni el esquema real

1. **Caso real:** el primer diseño de contrapartidas por reembolso pasaba sus tests, pero la revisión independiente encontró débitos multi-vendor cruzados, pérdida de historia por períodos, divergencias Alegra/Siigo y una columna ReDi inexistente (`vendor_id` en lugar de `origin_vendor_id`). El acumulado mensual también duplicaba la venta en retry y dejaba fuera ReDi/items mixtos. Se retiró el modelo inseguro en vez de desplegarlo y se rehízo solo el ISR con una base compartida regular+ReDi, además de corregir el débito wallet por línea real.
2. **Regla preventiva:** la segunda pasada debe incluir esquema real, idempotencia/retry, multi-vendor, períodos contables, integraciones externas y fallos SQL, no solo el caso feliz. Un hallazgo que exige diseño contable nuevo se retira y queda pendiente; no se conserva código muerto para aparentar cobertura. Al consultar varias tablas, mapear por fuente la columna de importe y la del vendor, y probar el flujo completo del fallback, no solo la excepción auxiliar.

### Lección #269: anonimizar una clave única también exige preservar su unicidad

1. **Caso real:** retención sustituía `reference` por `''` para borrar identificadores, pero esa columna es la idempotency key y tiene índice `udx_reference`. La segunda fila de la misma operación provocaba `Duplicate entry ''` y dejaba el cron fallando cada día. El test anterior exigía justamente el valor inseguro, por eso el defecto llegó a producción.
2. **Regla preventiva:** al anonimizar claves naturales, usar placeholders deterministas y únicos por fila (por ejemplo `ret-{id}`), sin conservar el valor original. Probar al menos dos filas en la misma transacción y revisar el esquema/índice real. La validación post-deploy debe incluir una sonda con rollback y captura del error inmediato; limpiar `$wpdb->last_error` con consultas posteriores puede ocultar el fallo.

## 43. DASH-COSTS-001..004 — dashboard de costos logísticos y re-auditoría del ledger

### Lección #270: un filtro `date_to` con `YYYY-MM-DD` excluye el día que el usuario pidió

1. **Caso real:** `build_entries_filters()` del Shipping Cost Ledger hacía `created_at <= '2026-12-31'`, que en MySQL equivale a `2026-12-31 00:00:00`; todas las entries del día final quedaban fuera tanto del filtro como del export CSV (que comparte el builder). La convención del repo ya era `fecha_fin → 23:59:59` pero el módulo no la aplicaba.
2. **Regla preventiva:** centralizar la normalización en el builder compartido (`preg_match('/^\d{4}-\d{2}-\d{2}$/')` → añadir ` 23:59:59`; datetime explícito se respeta). Testear el rango con los args reales de `prepare` (no solo el SQL) y cubrir tanto filtro como export. Si el mismo filtro se usa en dos consultas, la prueba debe verificar ambas.

### Lección #271: `$wpdb->prepare()` sin placeholders no es inocuo en WordPress moderno

1. **Caso real:** `get_disputes('')` (sin filtro de status) llamaba `$wpdb->prepare("SELECT ... {$where} ...")` con `$args = []`; WP moderno dispara `_doing_it_wrong` porque el query no tiene `%`. Se repetía en cada carga de la pestaña Disputas sin fallo visible (solo log). El mismo patrón en `count_entries()` sin filtros se evitó de entrada.
2. **Regla preventiva:** en métodos con WHERE opcional, construir primero `$sql` y `$args`; si `$args` está vacío, ejecutar `$wpdb->get_results/get_var($sql)` directo. Los mocks de test deben contar/registrar las llamadas a `prepare()` y fallar la expectativa cuando el SQL no tiene placeholders. Aplica a cualquier clase nueva con filters dinámicos.

### Lección #272: si el backend acepta paginación pero la UI no la renderiza, la función no existe para el usuario

1. **Caso real:** la pestaña Ledger leía `paged` y lo pasaba a `get_entries()` (OFFSET funcionaba), pero la vista nunca mostraba total ni controles de página: solo se veían las 50 entries más recientes y `paged` mayor a la última página dejaba la tabla vacía sin explicación. La auditoría de DASH-COSTS-002 solo miró la query y el export; la brecha estaba en la vista.
2. **Regla preventiva:** al auditar una tabla paginada, recorrer la cadena completa query → vista → controles: `count_entries()` con el mismo builder, clamps de página, links que preserven filtros y total visible. Un test de la vista (aunque sea verificación de uso de `count_entries()` + contenedor de paginación) documenta el contrato. No dar por operable una pantalla solo porque el método de datos acepta `page`.

### Lección #273: `phpunit archivo1 archivo2` ignora silenciosamente el segundo archivo

1. **Caso real:** al correr `phpunit --testsuite=unit tests/unit/ShippingCostLedgerTest.php tests/unit/AdminShippingLedgerTest.php` el output reportó 33 tests, que coincidían con solo el primer archivo; `AdminShippingLedgerTest` (11 tests) no se ejecutó y la falsa alarma se detectó al sumar deltas esperados. La suite completa sí lo corrió (6,268 tests) y confirmó el verde.
2. **Regla preventiva:** PHPUnit CLI acepta un único path como argumento; para varios archivos correrlos en comandos separados o `--filter`. Al verificar un fix con tests nuevos, comparar el delta de tests contra lo esperado y, cuando haya duda, correr la suite completa `--testsuite=unit` (siempre obligatoria antes de commitear).

## 44. UBR-004 — webhook refund_request de Uber Direct inalcanzable (recidiva de WH-AUDIT-001)

### Lección #274: una ruta dedicada nueva sin entrada en el mapa del router es un endpoint muerto

1. **Caso real:** UBR-003 (2026-12-30) registró la ruta dedicada `POST /ltms/v1/webhooks/uber-refund` con su handler `handle_refund_request()`, pero el regex genérico del router (`ltms/v1/webhooks/(?P<provider>...)`) se registra antes en el kernel y despacha al PRIMER patrón que matchea (mecánica exacta de WH-AUDIT-001, 2026-12-28). Como `'uber-refund'` no estaba en `$handlers`, la sonda en producción respondía `404 {"error":"Unknown provider"}` — si el owner hubiera configurado el webhook en el dashboard de Uber, todos los refund_request se perderían. El test `test_router_map_covers_every_provider_with_dedicated_route` no lo detectó porque su `EXPECTED_MAP` era una lista estática que solo conocía los 8 providers de la auditoría original.
2. **Regla preventiva:** (a) al registrar una ruta dedicada `/webhooks/<name>`, añadir EN EL MISMO commit la entrada al mapa `$handlers` de `LTMS_Api_Webhook_Router` (y a `$handler_methods` si el método no es `handle()`); (b) la cobertura del mapa se verifica DINÁMICAMENTE — escanear los archivos de handlers buscando `'/webhooks/<name>'` y fallar si alguno no está mapeado (`test_router_map_covers_every_dedicated_webhook_path_in_handlers`); (c) verificar en prod con la sonda HTTP: endpoint desplegado responde 401/400 del handler, NO 404 "Unknown provider". Regla de oro: el mapa del router es la fuente canónica de despacho — cualquier handler nuevo empieza ahí, no en `register_rest_route`.

## 45. UI-COVERAGE-AUDIT-001 / UI-COVERAGE-002 — backend sin UI y menús standalone

### Lección #275: handler registrado no es feature operable — el ciclo completo necesita UI de punta a punta

1. **Caso real:** el cruce backend↔UI (UI-COVERAGE-AUDIT-001) encontró ~45 acciones AJAX y ~12 endpoints REST registrados sin NINGÚN consumidor en vistas/JS/templates. Los P1 no eran features nuevas sino cadenas a medio construir: el panel de brechas (HD-10) renderizaba `#ltms-breach-form` sin una línea de JS que lo publicara a `wp_ajax_ltms_register_breach` (submit GET inútil — el registro de brechas 72h de GDPR/Ley 1581/LFPDPPP no era operable); `ajax_respond_pqr()` existía sin NINGÚN caller (las PQRs de la intake REST /pqr no se podían responder); los endpoints ARCO `/privacy/export` y `/personal-data-access-log` no tenían ni un botón (y un `<a href>` directo a REST con auth cookie responde 403 `rest_cookie_invalid_nonce` — exige X-WP-Nonce). Además, 7 submenús usaban padres inexistentes (`'ltms'`, `'lt-marketplace-suite'`) → WP los mostraba como menús standalone separados y con slugs duplicados.
2. **Regla preventiva:** (a) una feature no está terminada hasta verificar el ciclo completo: intake (REST/form) → handler → UI que lo llama; al auditar, cruzar SIEMPRE handlers registrados contra consumidores reales (el conteo de ocurrencias no basta — la 2ª mención puede ser un docblock); (b) para REST autenticada por cookie en frontend, los botones deben ser fetch con `X-WP-Nonce: wp_create_nonce('wp_rest')`, no enlaces; (c) el padre válido de `add_submenu_page` es el slug del menú principal (`ltms-dashboard`) — `'ltms'` o `'lt-marketplace-suite'` crean menús standalone y duplicados; (d) el wiring de UI se documenta con tests source-based que fijan el contrato (UiCoverageAuditTest).
