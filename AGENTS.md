# AGENTS.md — reglas de ingeniería para trabajo asistido por IA

## Stack y comandos
- Lenguaje/framework: PHP 8.1+, WordPress 6.3+, WooCommerce 8.0+, plugin `lt-marketplace-suite` (LTMS)
- Base de datos: MySQL 8.0, prefijo de tablas `bkr_` (no `wp_`), tablas custom con prefijo `bkr_lt_`
- Frontend: jQuery/AJAX (sin build step de JS/CSS — los assets se editan directamente)
- Hosting: SiteGround (hosting compartido) — ver notas de OPcache abajo
- Instalar dependencias: no aplica build de Node; dependencias PHP vía Composer si el módulo lo requiere (`composer install`)
- Recargar el plugin (equivalente a "build/dev"):
  ```bash
  wp plugin deactivate lt-marketplace-suite --allow-root --path=/home/customer/www/lo-tengo.com.co/public_html
  wp plugin activate  lt-marketplace-suite --allow-root --path=/home/customer/www/lo-tengo.com.co/public_html
  ```
  > Si Code Snippets aborta WP-CLI por `assert()` deshabilitado, añade
  > `--skip-plugins=code-snippets`. Si `wp db query` aborta por `proc_open()` deshabilitado,
  > usa lecturas `$wpdb` mediante `wp eval`; no instales ni edites plugins externos.
- Correr TODA la suite de tests:
  ```bash
  # Local (entorno dev con zend.assertions=1):
  ./vendor/bin/phpunit --configuration phpunit.xml
  # SiteGround SSH (assert() deshabilitado en disable_functions + WP test suite no
  # disponible + opcache.validate_timestamps=0 — ver CLAUDE.md "Operación en SG"):
  # 1) Reset OPcache si tocaste vendor/ o includes/ tras el último pull:
  find ~/.opcache -type f -delete 2>/dev/null
  find /tmp/php-opcache-* -type f -delete 2>/dev/null
  # 2) Suite completa (5,872 tests tras PUBLIC-UX-POLISH + DROPI-CRON-META +
  #    PRIVACY-SCHEMA + RETENTION-LOG-SWEPT-AT + TRIB-E2E-2026-12-09, ~3-6 min;
  #    validación 2026-12-09: local 13,869 assertions;
  #    SG pendiente para TRIB-E2E; 3 skipped):
  LTMS_UNIT_ONLY=true php -d zend.assertions=1 -d assert.active=1 vendor/bin/phpunit \
    --configuration phpunit.xml --testsuite=unit
  ```
- Correr un solo grupo de tests:
  ```bash
  # Local:
  ./vendor/bin/phpunit --testsuite=unit --group kyc
  ./vendor/bin/phpunit --testsuite=unit --group commissions
  ./vendor/bin/phpunit --testsuite=unit --group aveonline
  # SiteGround SSH:
  LTMS_UNIT_ONLY=true php -d zend.assertions=1 -d assert.active=1 vendor/bin/phpunit \
    --configuration phpunit.xml --testsuite=unit --group kyc
  ```
  > ⚠️ **En SG: `LTMS_UNIT_ONLY=true` y `--testsuite=unit` son co-dependientes** — falta
  > uno y rompe el otro. Sin `LTMS_UNIT_ONLY`, PHPUnit muere buscando WP test suite. Sin
  > `--testsuite=unit`, PHPUnit default-carga `tests/integration/` que requiere
  > `LTMS_Integration_Test_Case` (clase no disponible en modo UNIT_ONLY) y muere con
  > `Class not found`. Ver `LECCIONES_APRENDIDAS.md` #21.3. No correr `phpunit --group X`
  > sin `--testsuite=unit` — default-carga TODOS los testsuites y filtra después.
- Lint / typecheck (sintaxis PHP):
  ```bash
  php -l /home/customer/www/lo-tengo.com.co/public_html/wp-content/plugins/lt-marketplace-suite/<archivo>.php
  ```

> **Nota sobre composer install en SG**: `assert()` está en `disable_functions` y también
> rompe el Composer.phar global de SG (`Composer\Repository\ComposerRepository.php:175`
> usa `assert()`). Cualquier `composer install` en SG muere antes de resolver dependencias
> — no se puede confiar en `cweagans/composer-patches` para aplicar patches en el server.
> Los archivos parcheados viajan commiteados a `vendor/` (que está trackeado en este repo)
> y el `git pull` los entrega ya parchados. Los patch files en `patches/` sirven como
> documentación del cambio y para entornos locales (Windows con `patch.exe` en PATH),
> no para auto-aplicación en SG.

## Flujo de trabajo obligatorio: Explorar → Planificar → Ejecutar → Revisar
No saltes directo a editar código, ni siquiera en tareas que parezcan simples.
1. **Explorar**: lee los archivos relevantes al alcance de la tarea antes de proponer
   cambios. No asumas el comportamiento de un módulo sin leerlo. Para búsquedas
   amplias en el código, usar el escaneo recursivo del árbol de Git
   (`GET /repos/{REPO}/git/trees/main?recursive=1`) es más confiable que adivinar
   rutas.
2. **Planificar**: si la tarea es ambigua, no trivial, o toca más de un archivo,
   escribe primero un plan breve (qué vas a cambiar y por qué) antes de escribir
   código. En herramientas con "plan mode" (solo lectura), úsalo.
3. **Ejecutar**: implementa siguiendo el plan. Si descubres que el plan estaba mal
   a mitad de camino, dilo explícitamente antes de desviarte, no cambies de rumbo
   en silencio.
4. **Revisar**: corre la verificación (ver abajo) antes de declarar la tarea
   terminada. "Creo que funciona" no es revisión.

## Alcance
- No modifiques código fuera del alcance de la tarea asignada, salvo que sea
  estrictamente necesario para completarla. Si detectas una mejora fuera de alcance,
  repórtala por separado.
- No toques código ya verificado como funcionando en una tarea anterior, a menos que
  la tarea actual lo requiera explícitamente.
- Si la instrucción es abierta o ambigua, define 2-3 casos de prueba concretos que
  acoten el alcance antes de codear. Si sigue ambiguo, pregunta (ver "Decisiones de
  producto" abajo) en vez de asumir.

## Verificación — no negociable
- Todo fix, sin excepción (incluyendo cambios de una línea), viene con un test que lo
  verifica cuando exista infraestructura de test para ese módulo (PHPUnit). Si el
  módulo no tiene tests, la validación mínima es `php -l` + verificación funcional
  vía SSH (ver Paso 2 de `CLAUDE.md`).
- El test debe importar y ejercer el código real, nunca reimplementar la misma lógica
  de forma aislada dentro del propio archivo de test.
- Al terminar cada cambio, corre la suite completa de PHPUnit (no solo el test nuevo)
  y confirma explícitamente que nada existente se rompió (debe mantenerse en verde,
  ≥ 5,854 tests) antes de dar la tarea por terminada.
- Validación SSH obligatoria antes de commit: `php -l`, recarga del plugin,
  `tail -n 50 error_log`, `wp cache flush`, y verificación de la clase nueva con
  `wp eval 'var_dump(class_exists("..."));'`. Ver Paso 2 completo en `CLAUDE.md`.
- Si la ambigüedad lo permite, deja verificación automática no-negociable configurada
  (`php -l` tras cada edición) en vez de depender solo del juicio del modelo en
  cada paso.
- Si abandonas un enfoque técnico a mitad de tarea (rename de método, refactor,
  pivote de diseño — ej. reemplazar una implementación por otra), actualiza o
  elimina en el MISMO commit cualquier test que cubriera el método/enfoque viejo.
  Un test huérfano no falla de inmediato (sigue siendo sintácticamente válido),
  pero rompe la suite completa en un commit futuro no relacionado, obligando a
  investigar una causa raíz vieja como si fuera nueva. Ver
  `LECCIONES_APRENDIDAS.md` #119 para un caso real de este proyecto.

## Contra los "fixes cosméticos"
- Un cambio que "se ve" resuelto no cuenta como resuelto hasta que verificaste el
  dato/comportamiento de punta a punta: desde su origen (DB, servicio, config) hasta
  su destino final (pantalla, respuesta de API, efecto real). Ejemplo real: el bug de
  checkboxes en admin settings parecía resuelto en el código pero seguía reseteando
  hasta confirmar el guardado real por sección.
- No des por buena una función, componente o módulo nuevo sin confirmar que algo más
  en el sistema realmente lo consume (hook registrado, clase cargada en el
  autoloader/kernel). Código que nadie invoca no es una solución.
- Desconfía de comentarios/documentación que describen una intención sin código real
  que la ejecute.
- Recuerda: los bloques `<style id="ltms-sf-critical">` inyectados inline vía PHP
  tienen prioridad sobre `ltms-storefront.css`. Un fix de CSS externo que no se
  refleja puede estar siendo silenciosamente sobreescrito por el bloque inline —
  hay que sincronizar ambos.
- Si un cambio de CSS/JS no se refleja en dispositivos reales, bumpear
  `LTMS_VERSION` para forzar cache-busting antes de asumir que el fix no funcionó.

## Trazabilidad
- Marca cada fix con una referencia identificable (ID de tarea) en el código y en el
  commit, usando Conventional Commits (`feat`, `fix`, `refactor`, `test`, `chore`,
  `docs`) con scope del módulo afectado — ver ejemplos en `CLAUDE.md`.
- No dejes código muerto "por si acaso". Si algo queda obsoleto, elimínalo o deja un
  comentario explícito de por qué no debe usarse — nunca lo sigas parcheando como si
  estuviera en uso.
- Si tocas documentación, verifica que coincide con el estado real del código; no la
  des por correcta solo porque ya existía.

## Seguridad por defecto
- Nunca incluyas credenciales, tokens ni secretos en código, commits, ni en el propio
  prompt/conversación. Leer siempre desde `LTMS_Core_Config::get()` o constantes de
  `wp-config.php`.
- Variables de entorno o gestor de secretos — nunca claves hardcodeadas.
- Valida todos los inputs (`sanitize_text_field()`, `absint()`, `wp_unslash()`,
  `sanitize_email()`), usa siempre `$wpdb->prepare()` en queries SQL, y todo handler
  AJAX debe comenzar con `check_ajax_referer('ltms_nonce', 'nonce')`.
- Revisa con cuidado extra la lógica de autenticación/roles/permisos que generes:
  puede verse correcta sin proteger nada realmente.
- Respuestas AJAX solo con `wp_send_json_success()` / `wp_send_json_error()`; nunca
  `echo` directo ni `die()`. Toda plantilla PHP debe abrir con
  `if ( ! defined( 'ABSPATH' ) ) exit;`.
- Si un token o contraseña queda expuesto en texto plano en un archivo del proyecto,
  una sesión de chat o un commit, **rotarlo de inmediato** — borrarlo del archivo no
  invalida el secreto ya expuesto.

## Decisiones de producto
- Si un fix requiere una decisión de negocio (comportamiento por defecto ante un caso
  ambiguo, prioridad entre soluciones válidas, elección de proveedor/canal), pregunta
  antes de asumir.
- Declara tu interpretación del alcance antes de ejecutar cambios grandes o ambiguos.

## Revisión como último filtro
- Trata cada cambio como un pull request que debe revisarse y aprobarse — nunca se
  fusiona a ciegas aunque los tests pasen.
- Para cambios críticos (pagos, autenticación, permisos, lógica de negocio con
  consecuencias reales — ej. wallet, comisiones, payouts, ZapSign/Backblaze), usa una
  segunda pasada o un segundo modelo para revisar el diff antes de darlo por bueno.
- Control de versiones real, sin excepciones: revisa diffs vía GitHub API o `git diff`
  antes de cada `git push origin main`.

---

## Loop de auditoría autónoma (Audit → Fix → Re-audit)

> Este proyecto ya opera así en la práctica: los ciclos `REG-AUDIT-001`,
> `DEEP-AUDIT-002`, `UIUX-AUDIT-001` y el ciclo "Plaza Viva" (v2.9.178→v2.9.187,
> 129 bugs, 178 tests nuevos, CI 100% verde) son ejemplos reales de este patrón
> documentados en `QA_REPORT.md` y `CHANGELOG.md`. Esta sección lo formaliza como
> procedimiento estándar para tareas de auditoría/hardening de alcance amplio
> ("audita todo el proyecto", "cierra todos los gaps de X módulo").

### Cuándo usar este loop
- Auditorías full-stack de un módulo o del proyecto completo.
- Barridos de hardening (seguridad, performance, regresiones) sin un bug puntual
  ya identificado.
- Cierre de un ciclo de release antes de un deploy mayor.

No lo uses para un fix puntual y acotado — para eso basta el flujo
Explorar → Planificar → Ejecutar → Revisar de arriba, sin el envoltorio de auditoría.

### Estructura del loop

```
1. INVENTARIO   → mapear el módulo/proyecto (árbol de archivos, clases, hooks).
2. AUDITORÍA    → identificar hallazgos concretos, uno por uno, con evidencia
                   (archivo:línea, comportamiento observado vs. esperado).
3. PRIORIZACIÓN → clasificar cada hallazgo P0 (rompe producción/dinero/datos),
                   P1 (bug funcional), P2 (cosmético/mejora).
4. FIX          → resolver 1:1, cada hallazgo con su propio fix + test, según
                   "Verificación — no negociable" de arriba.
5. RE-AUDITORÍA → repetir el escaneo del módulo tocado para detectar
                   regresiones o hallazgos nuevos introducidos por los fixes.
6. STOP CHECK   → evaluar condición de parada (ver abajo) antes de iterar de nuevo.
```

### Autonomía dentro del loop — y sus límites
El agente puede y debe operar de forma autónoma **dentro de una iteración técnica**
(auditar código, escribir fixes, correr tests, hacer commits atómicos) sin pedir
permiso en cada paso, siempre que:
- cada hallazgo tenga una solución técnica objetivamente correcta (no ambigua), y
- no toque los módulos marcados como críticos en "Revisión como último filtro"
  (wallet, comisiones, payouts, KYC/SAGRILAFT, ZapSign, Backblaze, gateways de pago)
  sin pasar igualmente por la segunda pasada de revisión ya exigida arriba.

El agente **debe pausar y preguntar** (no asumir) cuando un hallazgo requiere una
decisión de negocio — mismo criterio que "Decisiones de producto" arriba. Ejemplos:
cambiar una tasa de comisión, elegir entre dos proveedores de pago válidos, decidir
qué pasa con datos de un vendor bloqueado. La instrucción "sé autónomo, no
preguntes" aplica al *cómo* técnico, nunca a decisiones de negocio o a saltarse la
segunda revisión en módulos financieros — esas reglas del documento son
no-negociables y no se relajan por el modo loop.

### Condiciones de parada (obligatorias, no "hasta el 100% de productividad")
"100% de productividad" no es una condición verificable — sin criterio de parada
explícito el loop no converge, quema presupuesto de cómputo/tokens y arriesga
tocar código ya estable sin necesidad ("Alcance" arriba). Usa en su lugar:
- **Cobertura del inventario**: todos los archivos/módulos del alcance declarado
  fueron revisados al menos una vez.
- **Hallazgos en cero**: una re-auditoría completa del alcance no produce
  hallazgos P0/P1 nuevos (P2 puede quedar en backlog documentado).
- **Suite verde**: PHPUnit completo pasa (≥ tests existentes, sin regresiones).
- **Límite de iteraciones**: si tras 3 ciclos de re-auditoría siguen apareciendo
  hallazgos nuevos del mismo tipo, detente y reporta — probablemente hay una causa
  raíz arquitectónica que necesita decisión humana, no otro parche.
- Al llegar a cualquiera de estas condiciones, entrega un resumen: hallazgos
  encontrados, fixes aplicados, tests agregados, y lo que quedó pendiente (con
  motivo). Ver `prompt-engineering-loops.md` para el detalle de cómo estructurar
  este resumen y el prompt del propio loop.

### Registro de cada ciclo
- Cada hallazgo resuelto se documenta como una lección nueva en
  `LECCIONES_APRENDIDAS.md` si revela un patrón de error reincidente (ver sección
  11, "Reglas Preventivas para la IA" — ya hay 15 reglas ahí, más las de las
  secciones 12/13 por ciclo).
- Cada ciclo completo se resume en `CHANGELOG.md` con el mismo formato usado en
  el ciclo Plaza Viva (bugs por prioridad, tests nuevos, módulos tocados).

## Checkpoint/Restauro de contexto entre sesiones (límite de consumo)

> Sin este flujo, una caída o cambio de sesión puede reiniciar el loop de auditoría y
> perder inventario, hallazgos y fixes acumulados. El snapshot es agnóstico del modelo.

Dos comandos en `.opencode/commands/` (definidos como markdown con `tool.schema`):

- `/checkpoint [nota opcional]` — el LLM redacta un snapshot estructurado del estado del
  loop (TODO list real, ultimo fix, ultimo test, hallazgos pendientes, proximo paso,
  archivos tocados, gotchas) y lo escribe con `write` sobreescribiendo
  `C:\Users\User\LTMS\lee-archivo.txt`. Pensado para ejecutarse ANTES de que se caiga la
  sesion (o inmediatamente despues, si el usuario logra reabrir opencode antes de que
  cierre el proceso). No lee la SQLite interna de opencode (`opencode.db`) — el snapshot
  se redacta desde el contexto vivo de la conversacion.
- `/continuar` — el LLM lee `C:\Users\User\LTMS\lee-archivo.txt` con `read` (offsets
  encadenados si excede el limite por lectura), replica el TODO en su todolist interna,
  verifica que el ULTIMO FIX APLICADO sigue en el codigo (validacion anti working-tree
  reset) y reanuda el loop exactamente desde PROXIMO PASO RECOMENDADO. No reinicia en
  INVENTARIO salvo cambio estructural del modulo.

Flujo operativo:
1. Sesion viva, antes de cerrar/cambiar de sesión o acercarse al límite de consumo:
   ```bash
   /checkpoint antes de cerrar por limite
   ```
2. Cierra opencode (Ctrl+C o cierre de terminal). No requiere reabrir la misma sesion.
3. Reabre:
   ```powershell
   cd "C:\Users\User\LTMS\lt-marketplace-suite"
   opencode
   ```
4. En la nueva sesion:
   ```bash
   /continuar
   ```

Reglas del flujo:
- El checkpoint es un snapshot, no un append — se sobreescribe `lee-archivo.txt` en cada
  `/checkpoint`. Si se quiere historico, copiar el archivo a mano antes de sobreescribir.
- El comando `/checkpoint` NO debe correr tests ni hacer commits — eso contamina el
  snapshot con estado de sesion nueva. Solo redacta el estado actual.
- `/continuar` SIEMPRE debe validar que el ULTIMO FIX del checkpoint sigue presente en
  el codigo (grep del tag `CICLO{N}-...-FIX`). Si no esta, el fix se perdio — pausar y
  reportar antes de tocar nada mas.
- Las NOTAS CRITICAS / GOTCHAS del checkpoint son reglas duras para la nueva sesion.
  Son lecciones ya pagadas — no redescubrirlas.
- Si el checkpoint tiene > 24h, advertir al usuario antes de continuar (baseline pudo
  haber cambiado en SG).

---

## Módulo Dropi → KACHÉ (robot de publicación)
- Componentes: `includes/api/class-ltms-api-dropi.php` (BFF + FEED),
  `includes/business/class-ltms-business-dropi-{rules,sync,cron,brand,feed-ingest}.php`,
  `includes/admin/class-ltms-admin-dropi-order.php` (metabox despacho),
  `includes/admin/views/settings/section-dropi.php` (pestaña config).
- Docs: `docs/dropi/` (REGLAS-DURAS, PLAN, INFORME, FEED-INGESTA, DIARIO dry-run).
- Respaldo 24/7: `jglotengo/dropi-analytics` (privado), workflow
  `.github/workflows/dropi-snapshot.yml`: snapshot diario 08:00 UTC (03:00 CO) con
  login TOTP bajo Xvfb, cache de `data/` (historial para deltas), presupuesto
  50 min (`--budget-min`) y rotacion por antiguedad. La PC sigue como principal
  (tarea unica `DropAnalytics + KACHE Feed (diario)`, 07:00 y 19:00).
  Secrets del repo: `DROPI_USUARIO`, `DROPI_CONTRASENA`, `DROPI_TOTP_SECRET`,
  `KACHE_FEED_TOKEN`. Ver `docs/dropi/NOTA-2026-12-03.md`.
- Tolerancia a feeds parciales: el refresh solo despublica tras
  `ABSENCE_GRACE = 2` ausencias consecutivas (meta `_ltms_dropi_ausencias`); al
  reaparecer el contador se reinicia y el re-publicado lo hace el discovery.
  `push-kache-feed.ps1` omite feeds con 0 productos.
- Scripts pwsh que deban correr en Actions: rutas con `/` (no `\\`), y `--max`
  NO limita `--all` (solo `--refresh-config`); usar `--budget-min` para corridas
  acotadas. Crear secrets por API requiere la credencial GCM del dueno (el PAT
  fine-grained sin Administration devuelve 404) + `libsodium`.
- Imagenes: el PC solo guarda URLs en los snapshots; el SERVIDOR las descarga del
  bucket de Dropi y las aloja en su Media Library (`media_handle_sideload`, max 5
  por producto, bloquea las que llevan marca Dropi). El espacio del PC NO son las
  imagenes: son los PDFs de informes diarios (`data/analysis`, ~14 MB c/u, sin
  retencion), el perfil Chromium duplicado (`auth/profile.bak`) y los snapshots
  JSON acumulados. Ver leccion #244.
- Auditoria de precios del catalogo: `docs/dropi/AUDITORIA-PRECIOS-2026-12-03.md`
  (16 productos, R5 cumplida, riesgos de piso de margen y competitividad).
- Tests del módulo (clases puras, SIN WP test suite — usar bootstrap mínimo):
  ```bash
  # bootstrap: vendor/autoload + includes/core/class-ltms-config.php +
  #   includes/business/class-ltms-business-dropi-{brand,rules,feed-ingest}.php
  ./vendor/bin/phpunit --bootstrap <bootstrap-minimo.php> tests/unit/DropiRulesTest.php
  ./vendor/bin/phpunit --bootstrap <bootstrap-minimo.php> tests/unit/DropiBrandTest.php
  ./vendor/bin/phpunit --bootstrap <bootstrap-minimo.php> tests/unit/DropiFeedIngestTest.php
  ```
  (DropiRulesTest 38, DropiBrandTest 13, DropiFeedIngestTest 16 — ver `LECCIONES_APRENDIDAS.md` #233-237.)
- Verificación de deploy del módulo: NO fiarse del estado del workflow (deploy.yml
  sale 0 siempre). Sonda real: `POST /wp-json/ltms/v1/dropi/feed` debe responder
  401 (no 404) si el endpoint está desplegado; `wp option get ltms_dropi_last_run`
  para ver el último discovery.

---
Regla madre: generar código ya no es el cuello de botella - verificar que hace lo que
dice hacer sí lo es. Cada regla de este documento mueve esa verificación al momento en
que el cambio se propone, no a cuando alguien lo descubre roto en producción.
