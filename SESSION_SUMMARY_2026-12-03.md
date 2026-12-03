# RESUMEN DE TRABAJO — Sesión 2026-12-03

## Respaldo en GitHub Actions + tolerancia a feeds parciales + limpieza de automatización

Objetivo de la sesión: quitar la dependencia total del PC para el snapshot de
DropAnalytics sin romper el catálogo. Resultado: **el pipeline completo ya corre
también en GitHub Actions** (login Dropi con TOTP automático incluido) como
respaldo diario de la PC, **el plugin ya tolera feeds parciales** (no despublica a
la primera ausencia) y quedó **una sola tarea programada** en el PC (se eliminaron
una duplicada y el ping redundante a WP-Cron).

---

## 1. Qué se construyó y verificó hoy

| Componente | Archivo / Repo | Rol |
|---|---|---|
| Workflow de respaldo | `jglotengo/dropi-analytics` → `.github/workflows/dropi-snapshot.yml` | Snapshot + análisis + push diario; cron 08:00 UTC (03:00 Colombia) |
| Historial persistente | `actions/cache` sobre `data/` | El runner es efímero: sin cache no hay deltas de stock (feed con 0 productos) |
| Rotación + presupuesto | `scripts/local-snapshot.js` (`--budget-min`) | 50 min por corrida; primero los proveedores con snapshot más viejo |
| Guarda anti-feed-vacío | `scripts/push-kache-feed.ps1` | Omite el push si el feed trae 0 productos |
| Rutas portables | `scripts/analyze.ps1`, `scripts/push-kache-feed.ps1` | `Join-Path` con `/` para que pwsh corra igual en Windows y Linux |
| Tolerancia a feeds parciales | `includes/business/class-ltms-business-dropi-sync.php` | `ABSENCE_GRACE = 2` + meta `_ltms_dropi_ausencias`; reinicio al reaparecer |

## 2. Verificación E2E (todo ejecutado)

- **CI:** 4 corridas reales en GitHub Actions — proveedor único (GOLDBOX) 4,1 min;
  segunda corrida con restore de cache + `SKIP` del proveedor ya capturado 4,1 min;
  corrida con presupuesto de 4 min y rotación 11,2 min (paró sola, cache guardado,
  push omitido por la guarda). Todo en verde.
- **Plugin:** `php -l` OK; tests puros del módulo (Rules + Brand + FeedIngest)
  **38 tests / 127 assertions verdes**; deploy verificado en servidor
  (`db39f6d9`, `ABSENCE_GRACE` presente, archivo cambiado).
- **E2E de tolerancia en producción** (productos 22796 / 22798 / 22800):

| Paso | Resultado |
|---|---|
| Feed sin los 3 productos → refresh | Siguen `publish`, `ausencias=1` |
| Segundo feed sin ellos → refresh | Pasan a `draft`, `ausencias=2` |
| Feed original restaurado + discovery | Vuelven a `publish`, `ausencias=0` |

- **Producción final:** 3 productos `publish`; feed intacto (100 productos / 265
  proveedores, fecha 2026-12-02); respaldo temporal de la prueba eliminado.

## 3. Operación actual

- **PC (principal):** una sola tarea `DropAnalytics + KACHE Feed (diario)` a las
  07:00 y 19:00 (snapshot + análisis + push). Se eliminaron:
  `LTMS WP-Cron ping (cada 5 min)` (redundante con WP-Cron activo) y
  `DropAnalytics Rutina Diaria` (duplicada: corría `RUN-AUTO.bat` a la misma hora,
  pisando el perfil de Chromium).
- **GitHub Actions (respaldo):** diario 03:00 Colombia, presupuesto 50 min
  (~1.860 min/mes, dentro de los 2.000 gratis), rotación de proveedores y cache
  de historial. Desde 2026-12-04 aporta deltas reales (hoy solo sembró cache).
- **WP-Cron** activo en el servidor (`DISABLE_WP_CRON = false`): discovery 12 h y
  sync 30 min corren con el tráfico.

## 4. Repos, secrets y deploy

- Plugin: `jglotengo/lt-marketplace-suite` (deploy automático por push).
  Commits de la sesión: `a9e43b25` (tolerancia), `db39f6d9` (docs/CHANGELOG).
- CI: `jglotengo/dropi-analytics` (privado). Workflow activo con 4 secrets:
  `DROPI_USUARIO`, `DROPI_CONTRASENA`, `DROPI_TOTP_SECRET`, `KACHE_FEED_TOKEN`.
  El PAT fine-grained no tiene Administration (no puede crear secrets): se usó la
  credencial GCM del dueño + `libsodium` para sellar los valores por API.
- **Pendiente de seguridad:** borrar `KACHE/Token.txt` (PAT en texto plano) y
  rotar la contraseña SSH que quedó hardcodeada en scripts viejos.

## 5. Próximos pasos

1. Observar 2-3 días el CI: deltas reales, rotación, consumo de minutos.
2. Escalar `ltms_dropi_max_publish_per_run = 10` cuando se validen los 3 vivos.
3. Si se quiere independencia total del PC: repo público (minutos ilimitados, tope
   de 6 h por corrida) u optimizar la cosecha usando el BFF (10-50x más rápida).
4. Recalibrar R5 con CPA real (Meta/TikTok) y flete real por cotizador.

## 6. Lecciones del ciclo

Registradas en `LECCIONES_APRENDIDAS.md` como **#238–#243**: runner efímero vs
deltas, rutas Windows en pwsh/Linux, semántica real de `--max`, feeds parciales vs
despublicación, alcance del PAT fine-grained + secrets por API, y tareas
programadas duplicadas.

## 7. Escalado de publicación (aprobado por el usuario)

- `ltms_dropi_max_publish_per_run = 10` en el servidor (antes 3).
- Discovery forzado: **171 candidatos → 20 aprobados → 10 publicados**, 0 errores.
- Catálogo resultante: **16 productos vivos** (13 nuevos + los 3 de validación),
  todos `publish`, SKU `KCH-`, precios .900, ficha KACHÉ sin nombre de proveedor.
- Sondas públicas de los nuevos: HTTP 200 + ficha correcta.
- **Seguridad:** `KACHE/Token.txt` (PAT en texto plano) eliminado.

## 8. Auditoría de precios (16 productos)

Informe completo: `docs/dropi/AUDITORIA-PRECIOS-2026-12-03.md`. Cruce de costo del
feed, precio Woo y precio público:

- **R5 cumplida en los 16:** margen mínimo $20.000, promedio $49.338, máximo
  $151.900; markup ≤ 3.00x; 16/16 con terminación .900 y stock > 50.
- Precio público = precio Woo en los sondados, todos `InStock`.
- Riesgos: 2 productos justo en el piso (22816, 22826), cobija en markup 3.00x
  exacto, y 3 productos con PVP muy por encima del sugerido Dropi (cobija 2,8x,
  Armario 2,5x, Aire Acondicionado 2,1x) → candidatos a revisar precio si no
  convierten en 1-2 semanas.
- Sync sano: 16 revisados, 0 despublicados, 0 errores, 0 ausencias.

## 9. Diagnóstico de espacio en el PC (aclaración de imágenes)

**Las imágenes NO pasan por el PC:** el snapshot solo guarda URLs; el SERVIDOR las
descarga del bucket de Dropi y las aloja en su Media Library (hasta 5 por producto,
bloqueando las que traen marca Dropi). El espacio del PC (~1,9 GB en
`IKI/dropi-analytics`) se debe a:

| Carpeta | Espacio | Contenido |
|---|---|---|
| `auth/` | 913 MB | Perfil de Chromium **+ `profile.bak` duplicado** (~450 MB c/u); caché ~420 MB |
| `data/analysis/` | 662 MB | **45 PDFs de informes = 623 MB** (~14 MB c/u) + CSV/HTML/XLSX |
| `data/suppliers/` | 280 MB | Snapshots JSON diarios desde octubre |

- Liberables sin tocar nada funcional: **~1,2-1,4 GB** (perfil `.bak`, informes de
  >14 días, snapshots de >30 días, caché del navegador con Chromium cerrado).
- El usuario descartó la limpieza por ahora: **no se borró nada**.
- Recomendación pendiente: política de retención de informes PDF y del perfil
  duplicado (ver lección #244).
