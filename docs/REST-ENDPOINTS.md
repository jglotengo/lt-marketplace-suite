# LTMS REST API — Inventario de endpoints `ltms/v1`

> **Estado**: documentación interna generada por el ciclo UI-COVERAGE-AUDIT-001/008
> (2027-01-01). Lista canónica de TODAS las rutas REST registradas por el plugin con
> su método HTTP, autenticación y estado de consumo (UI interna vs. uso externo).
>
> **Nota para el owner**: los endpoints marcados como "sin consumidor interno" están
> operativos pero ninguna pantalla del plugin los invoca — son candidatos a uso por
> integraciones externas (app móvil, contadores, auditoría fiscal) o a despublicar.
> Decisión pendiente de producto.

## 1. Webhooks de proveedores (entrada externa, por diseño)

Todas las rutas `/webhooks/*` son **públicas por diseño** (los carriers/gateways no
pueden autenticarse como usuarios) y validan firma HMAC/token dentro del handler.
El regex genérico del router (`LTMS_Api_Webhook_Router`) es la fuente canónica de
despacho — ver WH-AUDIT-001 y UBR-004 en `LECCIONES_APRENDIDAS.md`.

| Método | Ruta | Handler | Auth |
|---|---|---|---|
| POST | `/wp-json/ltms/v1/webhooks/{provider}` | `LTMS_Api_Webhook_Router::dispatch` → mapa `$handlers` | Firma HMAC/token por provider (rate limit 100/min por IP) |
| POST | `/wp-json/ltms/v1/webhook/openpay` | alias legacy de Openpay | Token Openpay |

Providers del mapa: `addi`, `openpay`, `siigo`, `aveonline`, `zapsign`, `alegra`,
`stripe`, `uber-direct`, `uber-refund` (refund_request de Uber Direct — UBR-003/004).

Sonda de verificación en producción: un POST con cuerpo vacío debe responder
**401/400 del handler** (fail-closed), NO 404 "Unknown provider" (gap de routing).

## 2. Robot Dropi → KACHE (entrada externa, por diseño)

| Método | Ruta | Handler | Auth |
|---|---|---|---|
| POST | `/wp-json/ltms/v1/dropi/feed` | `LTMS_Business_Dropi_Feed_Ingest` | Token HMAC (`KACHE_FEED_TOKEN`) |

Consumido por el robot KACHE (PC + GitHub Actions, workflow `dropi-snapshot.yml`).
Ver `docs/dropi/`.

## 3. Frontend del sitio (consumo interno activo)

| Método | Ruta | Consumidor interno | Auth |
|---|---|---|---|
| GET | `/booking-calendar/{product_id}/blocked-dates` | `ltms-booking-calendar.js` (calendario del producto, vía `restUrl` localizado) | Pública (solo lectura) |
| GET | `/booking-calendar/{product_id}/price` | `ltms-booking-calendar.js` | Pública (solo lectura) |
| POST | `/pqr` | Radicación formal de PQR (Ley 1480/2011 art. 53) — crea radicado y dispara SLA. Respuesta/cierre: panel admin **PQRs/PQRS** | Requiere sesión (el callback responde 401 si no hay `user_id`; guest pasa el permission con rate-limit 3/hora por IP pero no llega a crear) |
| GET | `/privacy/access` | Sección ARCO en Mi Cuenta (botones fetch + X-WP-Nonce) | Sesión |
| POST | `/privacy/rectify` | (rectificación vía formulario de cuenta; endpoint disponible) | Sesión |
| DELETE | `/privacy/cancel` | (supresión — canalizado por DPO, decisión pendiente) | Sesión |
| POST | `/privacy/oppose` | (oposición — canalizado por DPO) | Sesión |
| GET | `/privacy/export` | Botón "Descargar mis datos (portabilidad)" en Mi Cuenta — JSON adjunto | Sesión |
| GET | `/personal-data-access-log` | Botón "Bitácora de accesos a mis datos" en Mi Cuenta | Sesión |

## 4. Integraciones / clientes externos (sin consumidor interno — decisión pendiente)

### 4.1 API pública de lectura (`LTMS_Core_Rest_Controller`, namespace `ltms/v1`)

| Método | Ruta | Auth | Notas |
|---|---|---|---|
| GET | `/status` | Pública | Estado del marketplace |
| GET | `/vendor/{id}` | Pública | Perfil público de vendor |
| GET | `/products` | Pública | Listado de productos |
| POST | `/quote` | Pública | Cotización de envío |

Sin consumidor interno en el repo; aptas para app móvil/integraciones. Si no se van
a usar externamente, evaluar restringir (nonce/capability) o despublicar.

### 4.2 Envíos (`LTMS_Shipping_Mode`)

| Método | Ruta | Auth | Notas |
|---|---|---|---|
| POST | `/shipping/estimate` | Sesión (`is_user_logged_in`) | Estimación de costo por peso/dimensiones |
| GET | `/shipping/mode` | Sesión | Modo de envío activo |
| POST | `/shipping/mode` | `manage_woocommerce` | Fijar modo de envío (vendor/admin) |

El checkout real usa WC + admin-ajax (`ltms_get_shipping_quotes`); estas rutas son
candidatas a API externa.

### 4.3 Fiscal (acceso autoridades — Basic Auth)

| Método | Ruta | Auth | Notas |
|---|---|---|---|
| GET | `/fiscal/transactions` | Basic Auth (credencial de `lt_fiscal_access_credentials`, generable desde **Fiscal CO → Acceso en línea**) | Transacciones Art. 30-B CFF / ET 437-2 |
| GET | `/fiscal/vendors` | Basic Auth | Datos fiscales de vendors |
| GET | `/fiscal/summary` | Basic Auth | Resumen fiscal |

Cada acceso se loguea en `lt_sat_online_access` / `lt_dian_online_access` y hay cron
T+1 de disponibilidad. UI de emisión/revocación de credenciales: pestaña Fiscal CO
(UI-COV-O).

### 4.4 Dashboards (sesión, sin consumidor interno aún)

| Método | Ruta | Auth | Notas |
|---|---|---|---|
| GET | `/vendor/metrics` | Vendor LTMS (`is_ltms_vendor`) | Métricas del vendor — candidata a consumo del SPA o app |
| GET | `/affiliates/stats` | Vendor LTMS | Estadísticas de afiliados (módulo headless — ver backlog) |
| GET | `/affiliates/leaderboard` | `manage_options` | Ranking de afiliados |
| POST | `/takedown-notice` | Con verificación específica del handler (`LTMS_Jurisprudence_Compliance`) | DMCA/PI — intake de avisos de retirada |

## 5. Convenciones transversales

- **Auth por cookie en navegador**: cualquier fetch autenticado desde JS debe llevar
  `X-WP-Nonce: wp_create_nonce('wp_rest')` — sin el nonce la REST API responde
  403 `rest_cookie_invalid_nonce` (ver UI-COV-C).
- **Webhooks**: nunca ampliar el mapa `$handlers` sin su handler con verificación de
  firma fail-closed + test (`test_router_map_covers_every_dedicated_webhook_path_in_handlers`).
- **Rate limiting**: webhooks 100 req/min por IP; PQR guest 3/hora por IP.
- **CSV2-07 / formula-injection**: cualquier export nuevo debe usar el patrón
  `$csv_field` (prefijo `'` si empieza por `= + - @ \t \r`).
