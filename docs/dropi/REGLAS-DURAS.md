# Reglas Duras — Selección de productos Dropi para publicar en KACHE (Lo Tengo Marketplace)

> Fuente de datos: `C:\Users\User\IKI\dropi-analytics\dashboard\data.js` (DropAnalytics, snapshot 2026-11-10,
> 20 fechas 2026-10-15 → 2026-11-08, 26.631 productos monitoreados, 3.820 unidades vendidas hoy).
> Implementación del motor: `includes/business/class-ltms-business-dropi-rules.php` (`LTMS_Business_Dropi_Rules`).
> Todas las cifras en COP.

---

## 1. Fórmula de margen (única fuente de verdad)

```
margen_neto = PVP_publicado_KACHE
            − costo_proveedor            (precio Dropi del proveedor)
            − flete_promedio (25.000)
            − CPA (10.000)

REGLA DURA: margen_neto ≥ 20.000
⇔  PVP_publicado_KACHE ≥ costo_proveedor + 55.000
```

El `precio_sugerido` de Dropi se usa como **referencia de mercado**, no como precio de venta.
El precio que publica KACHE se decide por la política de precios (ver §5).

---

## 2. Las 7 reglas duras (R1–R7)

Un producto se publica **solo si pasa TODAS**. Cada regla es independiente y auditable
(el veredicto retorna el motivo exacto de rechazo por regla).

| #  | Regla                  | Condición dura                                                                 | Config (clave LTMS)                          | Default      |
|----|------------------------|--------------------------------------------------------------------------------|----------------------------------------------|--------------|
| R1 | **Foto obligatoria**   | Al menos 1 URL de imagen válida (http/https, extensión de imagen o S3 Dropi). Las imágenes cuya URL lleva la palabra "dropi" **no se suben** | `ltms_dropi_require_image`, `ltms_dropi_block_dropi_images` | `true`/`true` |
| R2 | **Precio válido**      | `costo_proveedor > 0` **y** `PVP > 0` (descarta PVP basura `1` de Dropi)       | `ltms_dropi_require_price`                   | `true`       |
| R3 | **Existencias**        | `stock > 50` (estrictamente mayor; stock total sumando bodegas)                | `ltms_dropi_min_stock`                       | `51`         |
| R4 | **Comprobadamente vendible** | `tier ∈ {S, A, B}` según el informe DropAnalytics (**decisión 2026-11-11**: B se admite — el piso de calidad real es R5; C/D nunca) | `ltms_dropi_allowed_tiers`             | `["S","A","B"]`  |
| R5 | **Margen neto**        | `PVP_publicado − costo − 25.000 − 10.000 ≥ 20.000`                             | `ltms_dropi_flete`, `ltms_dropi_cpa`, `ltms_dropi_min_margin` | `25000/10000/20000` |
| R6 | **Proveedor sano**     | Score de logística/pedidos del proveedor ≥ umbral **o** en whitelist           | `ltms_dropi_supplier_min_orders`, `ltms_dropi_supplier_whitelist` | `1000` |
| R7 | **Producto publicable**| Nombre válido, SKU/tipo conocidos (SIMPLE/VARIABLE con precio en variantes), no duplicado en KACHE | — (regla estructural)            | —            |

### Notas por regla

- **R1 (foto):** **✅ IMPLEMENTADO** — el extractor de DropAnalytics persiste `imagenes[]`
  por producto en cada snapshot (`local-snapshot.js` → `analyze.ps1` → `data.js`), tolerando
  los campos BFF `urlImage`/`url_image`/`images`/`multimedia`/`gallery`/`photos`. El motor
  valida la URL y el sync de KACHE la sideloada al Media Library.
  **Imágenes con marca Dropi:** si la URL lleva la palabra "dropi" en el nombre de archivo
  (material de marca de Dropi re-subido por el proveedor, ej. `banner-dropi.jpg`) o viene de
  un host Dropi que no sea el bucket de almacenamiento (`dropi.s3.amazonaws.com`, donde viven
  TODAS las fotos legítimas), la imagen **no se sube a KACHE** y el producto va a la cola de
  **"buscar imagen limpia"** (`buscar_imagen = true`, veredicto `revisar`): queda registrado
  en el log del sync (`DROPI_IMAGE_SEARCH`) y NO se rechaza si es el único problema. Si además
  falla otra regla, se rechaza normal. Desactivable con `ltms_dropi_block_dropi_images = 0`.
- **R2 (precio):** 11 de 163 productos del ranking tienen `precio_sugerido = 1` (Dato basura de Dropi).
  Se descartan salvo que KACHE fije precio propio (modo `reprecio`).
- **R3 (stock):** con `stock > 50` (no `>=`), tal como se pidió. Si el producto cae a ≤50,
  el cron lo **despublica** automáticamente (evita vender sin existencias).
- **R4 (tier):** los tiers vienen del informe. Si un producto no tiene tier (nuevo), el motor
  lo trata como `C` (no publica) hasta que el informe lo clasifique.
- **R6 (proveedor):** proxy actual de salud logística = `pedidos_mes` del BFF
  `indicators/supplier/{id}/metrics` (los top van de 15.000 a 91.000 pedidos/mes).
  Se recomienda complementar con `verified_user` y `fulfillment_by_dropi` del universo.
  Proveedores de confianza van en whitelist por ID (ej: GOLDBOX 205895, HOBBY CITY 2498).
- **R7 (sanidad):** evita republicar duplicados (meta `_ltms_dropi_id` en Woo) y productos
  sin nombre/precio coherente.

---

## 3. Evidencia: embudo con los datos reales (2026-11-10)

163 productos únicos del top (ranking acumulado ∪ ranking hoy):

```
163  productos únicos en rankings
152  ─ R2 precio válido         (11 con PVP basura = 1)
 92  ─ R3 stock > 50            (60 sin stock o nulo)
 35  ─ R4 tier S/A
  0  ─ R5 margen neto ≥ 20.000  con el PVP sugerido de Dropi   ← CUELLO DE BOTELLA
```

Margen neto (PVP Dropi − costo − 35.000) de los 16 mejores S/A con stock:

| Producto                         | Tier | Costo   | PVP Dropi | Margen neto | Vend/día |
|----------------------------------|------|---------|-----------|-------------|----------|
| Nivel Multiuso metro Láser       | A    | 28.000  | 79.900    | 16.900      | —        |
| HEM HERO + OBSEQUIO              | S    | 19.900  | 69.900    | 15.000      | 83       |
| shampoo nippori anticaspa        | A    | 14.900  | 59.000    | 9.100       | 45       |
| 7 DIAS ELIMINA HONGOS X2         | S    | 12.000  | 55.000    | 8.000       | 62       |
| Creatina Power Clean             | S    | 19.900  | 59.900    | 5.000       | 81       |
| CANDELA 300 ML + REGALO          | S    | 13.500  | 49.900    | 1.400       | 96       |
| Audifonos Conduccion Osea U9     | S    | 20.900  | 48.900    | −7.000      | —        |
| DR. MELAXIN                      | S    | 10.000  | 35.000    | −10.000     | 80       |
| SEBO DE RES EVIL GOODS 100ML     | S    | 14.499  | 30.000    | −19.499     | 110      |
| RODILLERA EXTRA LARGA            | S    | 9.000   | 15.000    | −29.000     | 146      |

### Hallazgo estructural (importante)

**Todos los ganadores de velocidad (tier S/A) son productos baratos (costo 6.000–21.000).**
Para dejar 20.000 de margen neto necesitan PVP ≥ costo + 55.000, es decir markups de
3x–7x que el mercado colombiano no paga por esos artículos.

Los únicos 2 productos del top con margen neto ≥ 20.000 a precio de mercado son tier B:

| Producto                          | Tier | Costo  | PVP     | Margen neto | Stock |
|-----------------------------------|------|--------|---------|-------------|-------|
| EDREDON UNICOLOR OVEJERO DOBLE 5PZ| B    | 100.000| 170.000 | **35.000**  | 221   |
| Aclarador niños X4                | B    | 40.900 | 98.900  | **23.000**  | n/d   |

**Consecuencia:** con las reglas duras tal cual, hoy se publicaría 1 producto (EDREDON;
el aclarador queda fuera por stock desconocido y tier B). Hay que decidir una de las
tres pistas de la §4. El motor implementa las tres.

---

## 4. Pistas de publicación (modos del motor)

| Modo         | Reglas activas            | Qué publica                                   | Riesgo                    |
|--------------|---------------------------|-----------------------------------------------|---------------------------|
| `estricto`   | R1–R7 tal cual            | Solo EDREDON hoy (1 producto)                  | Catálogo casi vacío       |
| `reprecio`   | R1–R4, R6, R7 + R5 con **PVP_KACHE** | Si el PVP de Dropi ya deja el margen exigido se publica competitivo; si no, se fija el piso de margen (ver §5). Si el markup resultante > `markup_max` (3.0) → revisión manual | Menos ventas por precio alto |
| `portafolio` | Como `reprecio` pero R5 baja a `margen_neto ≥ 5.000` **para tier S de alta velocidad** (≥80 vend/día) y se mantiene 20.000 para el resto | Mezcla: ganadores de velocidad (margen bajo) + tiquete alto (margen 20k+) | CPA se paga con volumen |

Los umbrales del modo `portafolio` son configurables: `ltms_dropi_min_margin_fast_s`
(default 5000) y `ltms_dropi_fast_s_min_daily` (default 80).

**Recomendación:** arrancar en `portafolio`. Los S de alta velocidad (RODILLERA 146/día,
SEBO 110/día, CANDELA 96/día, HEM HERO 83/día, Creatina 81/día) financian el CPA por
volumen; EDREDON y similares dejan los 20k+ por unidad. Con datos de conversión reales
del CPA se recalibra a `estricto` en 4–6 semanas.

### Evidencia del dry-run con el feed real (2026-11-11, 153 productos, whitelist 205895+2498)

| Escenario | estricto | reprecio | portafolio |
|---|---|---|---|
| `allowed_tiers = S,A` (regla original) | 0 | 3 | 3 |
| `allowed_tiers = S,A,B` (**default adoptado**) | 1 | **34** | **34** |

Los publicables con B son productos con margen ≥ 20.000 **a precio de mercado** y markup
sano 2.5–2.9x (PROTECTOR OFERTA 132/día y 27.900 de margen; Nivel laser 16 lineas
195.900 de margen; KIT URO INTIMO 52.900 de margen con 4.932 en stock…). **Decisión
adoptada 2026-11-11:** `allowed_tiers = S,A,B` es el default del motor — la garantía de
margen sigue siendo R5, no la letra del tier. Diario completo:
`DIARIO-DRYRUN-2026-11-11.md`. Reproducir con:

```
php bin/dropi-dryrun.php --feed="C:\Users\User\IKI\dropi-analytics\dashboard\data.js" ^
  --whitelist="205895,2498" --tiers="S,A,B" --mode="reprecio"
```

---

## 5. Política de precios de KACHE (para R5)

Implementación exacta en `LTMS_Business_Dropi_Rules::compute_price()`.

**Modo `estricto`:** se publica el PVP de Dropi tal cual. Si a ese precio no deja el
margen exigido, el producto simplemente no pasa R5.

**Modos `reprecio` / `portafolio`:**

```
1. Si el PVP de Dropi ya deja el margen exigido:
       PVP_KACHE = terminación .900 hacia ABAJO del PVP Dropi   (competitivo)

2. Si no:
       PVP_KACHE = max(
           terminación .900 hacia ABAJO de max(PVP_dropi, costo × markup, PVP_minimo),
           terminación .900 hacia ARRIBA de (costo + flete + CPA + margen_exigido)  ← piso de margen
       )
```

- `margen_exigido` = 20.000 (o 5.000 para tier S de alta velocidad en modo `portafolio`).
- La terminación del **piso es hacia arriba** a propósito: el redondeo nunca puede
  reducir el margen garantizado (64000 → 64900, no 63900).
- `PVP_minimo` configurable (`ltms_dropi_min_pvp`, default 25.000): nada se publica por debajo.
- Si el markup resultante `PVP_KACHE / costo > markup_max` (default 3.0), el producto
  **no** se publica: queda en cola de revisión manual (`revisar = true`).

---

## 6. Gaps de datos a cerrar (para que las reglas sean 100% ejecutables)

1. **Fotos (R1):** ~~ampliar `local-snapshot.js`~~ **✅ IMPLEMENTADO** — el extractor ya
   persiste `imagenes[]` en cada snapshot (`local-snapshot.js:parsePages` → `analyze.ps1`
   → `data.js`), tolerando los campos BFF `urlImage`/`url_image`/`images`/`multimedia`/
   `gallery`/`photos`. A partir del próximo snapshot diario la regla R1 es verificable
   y el sync sideload las fotos a KACHE.
2. **Score de proveedor (R6):** guardar la respuesta completa de
   `bff/indicators/supplier/{id}/metrics` (hoy solo se usa `total_monthly_orders`);
   añadir `verified_user` y `fulfillment_by_dropi` de `universe-suppliers.json`.
3. **Stock por producto variable:** hoy el stock viene agregado; para VARIABLE hay que
   guardar stock por variante y publicar en KACHE solo variantes con stock > 50.
4. **Tier para productos nuevos:** recalcular tiers dentro de LTMS a partir de la serie
   de stock (mismo algoritmo p85/p60 del dashboard) para no depender solo del informe.
5. **CPA real por producto:** hoy CPA es un promedio global (10.000); conectar el postback
   de Meta/TikTok Ads a LTMS para usar CPA real por categoría y recalibrar R5.
