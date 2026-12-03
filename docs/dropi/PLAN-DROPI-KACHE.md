# Plan — Sincronización Dropi → KACHE (Lo Tengo Marketplace)

> Objetivo: publicar automáticamente en la tienda KACHE del servidor (WordPress + WooCommerce +
> LT Marketplace Suite) los productos Dropi que cumplan las reglas duras de
> `REGLAS-DURAS.md`, y mantenerlos sincronizados (precio, stock, visibilidad) sin intervención manual.

---

## 1. Arquitectura

```
┌─────────────────────────────┐     ┌──────────────────────────────────────────────┐
│  DropAnalytics (local PC)   │     │  Servidor KACHE (WordPress + LTMS)           │
│                             │     │                                              │
│  local-snapshot.js          │     │  WP-Cron (LTMS_Business_Dropi_Cron)          │
│   Playwright + BFF Dropi    │     │   ├─ ltms_dropi_discover_products (2×día)    │
│   snapshots JSON + fotos    │────▶│   │    · lista candidatos → reglas duras     │
│   + métricas proveedor      │ API │   │    · pasa reglas → publica en Woo        │
│                             │     │   └─ ltms_dropi_sync_products (cada 30 min)  │
│  Opcional: Dropi API oficial│     │        · refresh stock/precio                │
│  (token BFF o API pública)  │     │        · stock ≤ 50 → despublica             │
└─────────────────────────────┘     │        · margen roto → despublica + log      │
                                    │                                              │
                                    │  LTMS_Business_Dropi_Rules (motor puro)      │
                                    │  LTMS_Api_Dropi (cliente HTTP, JWT BFF)      │
                                    │  LTMS_Business_Dropi_Sync (orquestador WC)   │
                                    └──────────────────────────────────────────────┘
```

**Componentes nuevos (ya creados en este repo):**

| Archivo                                                          | Clase                        | Rol |
|------------------------------------------------------------------|------------------------------|-----|
| `includes/api/class-ltms-api-dropi.php`                          | `LTMS_Api_Dropi`             | Cliente HTTP Dropi (login JWT, catálogo por proveedor, métricas de proveedor, detalle de producto con fotos). Extiende `LTMS_Abstract_API_Client`. |
| `includes/business/class-ltms-business-dropi-rules.php`          | `LTMS_Business_Dropi_Rules`  | Motor de reglas duras R1–R7, puro y testeable. Devuelve veredicto con motivo por regla + precio KACHE calculado. |
| `includes/business/class-ltms-business-dropi-sync.php`           | `LTMS_Business_Dropi_Sync`   | Orquestador: candidatos → reglas → `wp_insert_post`/`WC_Product` publicado en KACHE con foto sideloaded, precio, stock y meta de trazabilidad. Idempotente por `_ltms_dropi_id`. |
| `includes/business/class-ltms-business-dropi-cron.php`           | `LTMS_Business_Dropi_Cron`   | Programa y ejecuta los 2 cron jobs; logs y bloqueo por overlap. |
| `docs/dropi/REGLAS-DURAS.md`                                     | —                            | Reglas y evidencia. |
| `tests/unit/DropiRulesTest.php`                                  | —                            | Tests del motor de reglas. |

**Flujo de datos por producto (sync):**

1. `LTMS_Api_Dropi::get_supplier_products($supplier_id)` → catálogo con costo, stock, fotos.
2. `LTMS_Business_Dropi_Rules::evaluate($producto, $proveedor)` → `aprobado|rechazado` + `precio_kache` + motivos.
3. Si aprobado y no existe producto Woo con meta `_ltms_dropi_id = {id_dropi}`:
   - Crea `WC_Product_Simple` (o variable), `status = publish`, precio = `precio_kache`,
     stock gestionado = stock Dropi (o `managed` con cantidad), imagen destacada +
     galería sideloaded con `media_handle_sideload`, meta `_ltms_dropi_supplier_id`,
     `_ltms_dropi_costo`, `_ltms_dropi_margen_neto`, `_ltms_dropi_synced_at`.
   - Categoría Woo = categoría Dropi mapeada; tag `[dropi]`.
4. Si ya existe: actualiza precio (solo si cambia ≥ umbral), `_stock`, y visibilidad:
   - `stock ≤ 50` → `status = draft` (despublica, no borra).
   - Regla R5 rota (proveedor subió el costo) → `draft` + log de alerta.
5. Nunca borra productos: auditoría completa, reversible.

---

## 2. Configuración (LTMS settings / wp-config)

| Clave                              | Default     | Descripción |
|------------------------------------|-------------|-------------|
| `ltms_dropi_bff_token`             | *(vacío)*   | JWT BFF Dropi. Cifrar con `LTMS_Core_Security::encrypt()`. (Fallback legacy: `ltms_dropi_api_token`.) |
| `ltms_dropi_feed_url`              | *(vacío)*   | URL del feed JSON de DropAnalytics (tolera el formato `data.js` del dashboard). Si está definido, el sync usa el FEED y evita el BFF. |
| `ltms_dropi_mode`                  | `portafolio`| `estricto` \| `reprecio` \| `portafolio` |
| `ltms_dropi_flete`                 | `25000`     | Flete promedio COP |
| `ltms_dropi_cpa`                   | `10000`     | CPA promedio COP |
| `ltms_dropi_min_margin`            | `20000`     | Margen neto mínimo COP |
| `ltms_dropi_min_margin_fast_s`     | `5000`      | Margen mínimo para tier S de alta velocidad (solo modo `portafolio`) |
| `ltms_dropi_fast_s_min_daily`      | `80`        | Vendidas/día que califican un tier S como "alta velocidad" |
| `ltms_dropi_min_stock`             | `51`        | Stock mínimo para publicar/mantener |
| `ltms_dropi_allowed_tiers`         | `S,A,B`     | Tiers publicables (**2026-11-11**: B admitido; el piso de calidad es R5 margen) |
| `ltms_dropi_block_dropi_images`    | `1`         | R1: imágenes cuya URL lleva la palabra "dropi" no se suben; el producto queda pendiente de "buscar imagen limpia" |
| `ltms_dropi_markup`                | `2.5`       | Markup objetivo para PVP KACHE |
| `ltms_dropi_markup_max`            | `3.0`       | Markup máximo viable (si PVP requerido lo excede → revisión manual) |
| `ltms_dropi_min_pvp`               | `25000`     | PVP mínimo publicable en KACHE |
| `ltms_dropi_supplier_min_orders`   | `1000`      | Pedidos/mes mínimos del proveedor (R6) |
| `ltms_dropi_supplier_whitelist`    | *(vacío)*   | IDs separados por coma que pasan R6 siempre |
| `ltms_dropi_suppliers`             | *(vacío)*   | IDs de proveedores a cosechar (vacío = usar whitelist de proveedores top) |
| `ltms_dropi_max_publish_per_run`   | `10`        | Protección: máx. productos nuevos por corrida |
| `ltms_dropi_dry_run`               | `0`         | `1` = evalúa y loguea sin publicar (primera semana recomendado) |

---

## 3. Fases de implementación

### Fase 0 — Base (hecha)
- [x] Motor de reglas duras con tests.
- [x] Cliente API Dropi (JWT BFF con expiración y renovación).
- [x] Orquestador de publicación Woo idempotente.
- [x] Cron: descubrimiento 2×/día + sincronización cada 30 min.

### Fase 1 — Datos (semana 1) — ✅ HECHA (2026-12-02)
- [x] Ampliar `local-snapshot.js` (proyecto IKI) para guardar `urlImage`/`gallery`
      y fotos por producto en cada snapshot (**✅ HECHO** — campo `imagenes[]` en todo el pipeline).
- [x] Exportar daily un feed JSON: id, nombre, costo, PVP, stock, fotos, tier,
      proveedor. **✅ HECHO vía endpoint propio** `POST /wp-json/ltms/v1/dropi/feed`
      (`LTMS_Business_Dropi_Feed_Ingest`): el PC empuja `dashboard/data.js` con
      token; el servidor lo guarda en `{uploads}/ltms-dropi/feed.json` y
      `ltms_dropi_feed_url` se autoconfigura. Script `bin/push-dropi-feed.ps1` +
      `IKI/dropi-analytics/scripts/push-kache-feed.ps1`. Guía: `FEED-INGESTA.md`.
- [x] Cargar whitelist de proveedores verificados (R6): `205895,2498` en el servidor.
- [x] `get_feed()` fusiona productos + rankings (tier). Sin esto: 0 aprobados.
- [x] Respaldo del snapshot en GitHub Actions (2026-12-03): workflow diario
      03:00 CO en `jglotengo/dropi-analytics` con login TOTP bajo Xvfb, cache del
      historial (`data/`), presupuesto 50 min y rotación por antigüedad. La PC
      sigue como principal; el CI cubre cuando está apagada.

### Fase 2 — Publicación controlada (semana 2) — ✅ INICIADA EN PRODUCCIÓN (2026-12-02)
- [x] Dry-run local del motor sobre el feed real con `bin/dropi-dryrun.php`
      (diarios `DIARIO-DRYRUN-2026-11-11.md` y dry-run real 2026-12-02: 20 aprobados).
- [x] Activar con `ltms_dropi_dry_run = 1` durante 3–5 días; revisar log de veredictos.
- [x] Publicar el primer lote de validación: **3 productos en vivo** (`dry_run=0`,
      `max_publish_per_run=3`): PROTECTOR OFERTA $104.900, Vitaldrops $84.900,
      cobija PINA WI $83.900 — ficha KACHÉ, SKU `KCH-`, foto real, sin proveedor.
- [x] Validar en KACHE: foto, precio, stock, ficha, tiempo de sideload de imágenes.
- [x] Tolerancia a feeds parciales (2026-12-03): `ABSENCE_GRACE = 2` en el sync
      (no despublica a la primera ausencia; reinicio al reaparecer). Habilita el
      respaldo con feeds parciales sin tumbar el catálogo.
- [x] Escalar a `max_publish_per_run = 10` (2026-12-03): discovery forzado publicó
      13 productos nuevos (16 vivos en total), todos con ficha KACHÉ y precio .900.
- [ ] Recalibrar R5 con CPA real (Meta/TikTok) y flete real por cotizador.

### Fase 3 — Medición y calibración (semanas 3–6)
- [ ] Conectar Meta/TikTok Ads: CPA real por producto (hoy 10.000 es promedio global).
- [ ] Recalibrar R5 con CPA real; mover productos entre modos.
- [ ] Medir conversión de los S de alta velocidad al precio KACHE (costo+55.000);
      si no convierte, bajar a bundle x2 o absorber parte del flete.

### Fase 4 — Automatización completa (semana 6+)
- [ ] Importación de pedidos KACHE → Dropi (crear pedido en el proveedor automáticamente).
- [ ] Tracking de guía Dropi → pedido Woo (reusar `LTMS_Core_Cron_Manager::update_tracking`).
- [ ] Cola de jobs para sideload de imágenes en background (`ltms_process_job_queue` ya existe).
- [ ] Panel admin LTMS: tabla de candidatos con veredicto por regla y botón publicar/descartar.

---

## 4. Riesgos y mitigaciones

| Riesgo                                   | Mitigación |
|------------------------------------------|------------|
| JWT BFF expira (~12 h) y el servidor no puede renovar con 2FA | Modo `feed`: el PC local (que ya renueva con TOTP) empuja el feed al servidor; el token directo es plan B. |
| Publicar productos sin demanda a precio costo+55.000 | Modo `portafolio` + medición de CPA antes de escalar. |
| Dropi cambia estructura BFF | `LTMS_Api_Dropi` centraliza parsing; tests de contrato con fixtures. |
| Duplicados / basura en KACHE | Idempotencia por `_ltms_dropi_id` + `dry_run` + `max_publish_per_run`. |
| Vendido sin stock (overselling) | Cron 30 min despublica si stock ≤ 50; margen de seguridad configurable. |
| Imágenes pesadas tumban el servidor | Sideload con cola y `max_publish_per_run`. |

---

## 5. Qué más podríamos mejorar (backlog priorizado)

1. **Margen real por envío:** reemplazar flete promedio 25.000 por cotización real
   (LTMS ya tiene `LTMS_Shipping_Parallel_Quoter`: Aveo/Heka/Deprisa/Uber) → R5 con flete real por producto según peso/origen.
2. **Bundles para subir tiquete:** los S baratos en kits x2/x3 (ej. "7 DIAS x2" ya vende) bajan el markup necesario para el margen de 20k.
3. **Score de proveedor compuesto:** pedidos_mes + tasa de cumplimiento (devoluciones) + `fulfillment_by_dropi` → R6 más fina.
4. **Pricing dinámico:** si el producto vende > X uds/semana en KACHE, subir precio 3% semanal hasta que baje la conversión (price ladder automático).
5. **Alertas de margen:** notificar en el admin cuando un proveedor suba el costo y el margen caiga bajo el mínimo (ya logueado; falta UI).
6. **Categorías:** mapeo Dropi→Woo con reglas de categoría (hoy `categorias-analisis.js` ya clasifica; reusarlo como diccionario).
7. **Caducidad de publicación:** si un producto no vende en 30 días y es tier B, despublicar y liberar catálogo.
8. **Multi-tienda:** el motor ya es agnóstico de la tienda destino; si KACHE tiene hermanas, parametrizar `blog_id`/staging.
