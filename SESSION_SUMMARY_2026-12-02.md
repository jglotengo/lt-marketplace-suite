# RESUMEN DE TRABAJO — Sesión 2026-12-02

## Ciclo Dropi → KACHÉ: robot de publicación DESPLEGADO Y EN PRODUCCIÓN

Primera puesta en producción del módulo Dropi → KACHÉ (construido en sesiones
previas como Fase 0 del plan `docs/dropi/PLAN-DROPI-KACHE.md`). Objetivo de la
sesión: publicar en Lo Tengo (lo-tengo.com.co) los productos Dropi que cumplen
las reglas duras, **bajo la marca KACHÉ**, con trazabilidad de despacho.
Resultado: **3 productos publicados en vivo** verificados en la web pública,
con el pipeline de datos y los crons operativos.

---

## 1. Qué se construyó y desplegó hoy

| Componente | Archivo | Rol |
|---|---|---|
| Capa de marca KACHÉ | `includes/business/class-ltms-business-dropi-brand.php` | Ficha HTML con la voz de la marca (envío, garantía, retracto) + SKU `KCH-{id_dropi}`. **Nunca revela el proveedor Dropi.** |
| Ingesta del feed | `includes/business/class-ltms-business-dropi-feed-ingest.php` | Endpoint `POST /wp-json/ltms/v1/dropi/feed` (token, fail-closed, escritura atómica, autoconfigura `ltms_dropi_feed_url`). |
| Merge del feed | `LTMS_Business_Dropi_Rules::merge_feed_products()` + `LTMS_Api_Dropi::get_feed()` | Fusiona `productos` + `ranking_hoy` + `ranking_total` (los rankings aportan `tier`/`vendidas_dia`). |
| UI admin Dropi | `includes/admin/views/settings/section-dropi.php` + tab en `html-admin-settings.php` | Pestaña **"Dropi → KACHÉ"** con las ~23 claves `ltms_dropi_*` (flags normalizados a 1/0, tokens cifrados). |
| Panel de despacho | `includes/admin/class-ltms-admin-dropi-order.php` | Metabox en pedidos (ID Dropi + proveedor + costo + margen + enlace al proveedor, HPOS compatible) y caja "Origen Dropi" en productos. |
| Script de empuje | `bin/push-dropi-feed.ps1` + `IKI/dropi-analytics/scripts/push-kache-feed.ps1` | Empuja `dashboard/data.js` al servidor (extrae el JSON puro del wrapper DASH_DATA). |
| Ping WP-Cron | `IKI/dropi-analytics/scripts/ping-wp-cron.ps1` | Mantiene vivo WP-Cron por HTTP (DISABLE_WP_CRON=true en producción). |
| Tests | `DropiBrandTest` (13), `DropiFeedIngestTest` (16), `DropiRulesTest` (38) | 67 tests / 190 assertions del módulo, todos verdes. |

## 2. Commits de la sesión (en `main`, jglotengo/lt-marketplace-suite)

| Hash | Qué |
|---|---|
| `63d0ce30` | feat(dropi): módulo completo (reglas, sync, cron, marca, ingesta, UI admin) — rebasado sobre main nuevo |
| `64f7212c` | fix(dropi): registrar rutas de ingesta directamente en boot_rest_api (endpoint 404 por acción anidada) |
| `0e3ccb7e` | fix(dropi): get_feed fusiona productos + rankings (sin tier R4 rechazaba todo: 0 aprobados) |
| `7b4acaad` | fix(dropi-brand): la ficha nunca revela el nombre del proveedor Dropi |
| `9d0515ca` | feat(dropi): panel "Despacho Dropi" en pedidos + caja "Origen Dropi" en productos |

## 3. Estado verificado en producción (hoy)

- **Endpoint** `POST /wp-json/ltms/v1/dropi/feed`: 401 sin/con token inválido, 200 con token → `feed_url_auto:true`.
- **Feed real subido**: 100 productos / 265 proveedores (2026-12-02), y tras el merge: **171 candidatos → 20 aprobados** (idéntico al dry-run local).
- **WP-Cron**: `ltms_dropi_discover_products` (12 h) y `ltms_dropi_sync_products` (30 min) programados y ejecutando. Ping HTTP cada 5 min desde el PC (tarea "LTMS WP-Cron ping").
- **Tarea Windows "DropAnalytics + KACHE Feed (diario)"** 07:00 y 19:00: snapshot + push del feed.
- **3 productos PUBLICADOS en vivo** (`dry_run=0`, `max_publish_per_run=3` para validar):
  - `22796` PROTECTOR OFERTA + cob NAVIDAD — $104.900 — KCH-2293056
  - `22798` Vitaldrops Amua Drenador X2 — $84.900 — KCH-2322635
  - `22800` cobija PINA WI — $83.900 — KCH-2225627
  - Verificado en la web pública: precio .900, foto real sideloaded, ficha KACHÉ, **sin nombre de proveedor**, botón de compra activo.

## 4. Configuración activa en el servidor

| Clave | Valor |
|---|---|
| `ltms_dropi_feed_url` | `/home/customer/www/lo-tengo.com.co/public_html/wp-content/uploads/ltms-dropi/feed.json` (autoconfigurada) |
| `ltms_dropi_feed_token` | token de 64 hex (guardado en el servidor y en `IKI/dropi-analytics/config/kache-feed.json`) |
| `ltms_dropi_dry_run` | **0** (publicación real activa) |
| `ltms_dropi_mode` | `portafolio` |
| `ltms_dropi_allowed_tiers` | `S,A,B` |
| `ltms_dropi_supplier_whitelist` | `205895,2498` (GOLDBOX, HOBBY CITY) |
| `ltms_dropi_max_publish_per_run` | `3` (lote de validación; subir a 10 al escalar) |

## 5. Próximos pasos

1. Validar los 3 productos un par de días (foto, precio, ficha, pedidos).
2. Escalar: `ltms_dropi_max_publish_per_run = 10` → el cron publica el resto de los 20 aprobados.
3. Recalibrar R5 con CPA real (Meta/TikTok) y flete real por cotizador.
4. Fase 4 del plan: pedidos KACHÉ → Dropi automáticos (la API de Dropi para crear pedidos ya está investigada en IKI).
5. Panel admin de candidatos con veredicto por regla y botón publicar/descartar.
6. **Limpieza de seguridad:** borrar `KACHE/Token.txt` (PAT GitHub en texto plano), rotar la contraseña SSH hardcodeada en `bin/deploy-and-test.ps1`, revisar el QR 2FA en `KACHE/QR.JPG`.

## 7. Nota de operación — dependencia del PC (2026-12-02, QA/E2E)

- **WP-Cron reactivado en producción** (`DISABLE_WP_CRON = false` en wp-config.php,
  respaldo `wp-config.php.bak-dropi-*`): los jobs Dropi (discovery 12 h + sync 30 min)
  ahora corren con el tráfico del sitio, **sin depender del PC ni del ping**. El
  `crontab` de SiteGround no está disponible por SSH; la alternativa ideal si se
  prefiere no usar loopback es un cron real en *Site Tools → Cron Jobs*.
- **Lo único que sigue dependiendo del PC** es el **snapshot de DropAnalytics**
  (login Dropi + 2FA en el PC). Con el PC apagado: la tienda y los crons siguen
  trabajando con el último feed recibido; el feed simplemente deja de actualizarse
  hasta que el PC vuelva a correr la tarea diaria. Para 24/7 total habría que mover
  DropAnalytics a una máquina siempre encendida (VPS) o a otro PC.
- La tarea de ping del PC ("LTMS WP-Cron ping") queda redundante tras reactivar
  WP-Cron (se puede eliminar sin impacto).

## 6. Lecciones del ciclo

Registradas en `LECCIONES_APRENDIDAS.md` como **#233–#237** (acción anidada en
rest_api_init, feed sin tier, falso positivo del workflow de deploy, nombre del
proveedor en la ficha pública, autenticación GCM multi-cuenta).
