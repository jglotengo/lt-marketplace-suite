# Informe de desarrollo — Robot de selección y publicación Dropi → KACHE

**Proyecto:** Lo Tengo Marketplace (tienda KACHE) · **Fecha:** 10 de noviembre de 2026
**Audiencia:** informe ejecutivo sin tecnicismos

---

## 1. ¿Cuál era el objetivo?

KACHE vende productos de proveedores Dropi. Hasta ahora, elegir qué productos publicar
era un trabajo manual y riesgoso: se podía publicar algo sin foto, sin stock, de un
proveedor poco confiable, o peor — algo que apenas deja ganancia después de pagar el
flete y la publicidad.

Lo que se pidió y se construyó:

1. **Unas reglas fijas e innegociables** que deciden qué producto merece estar en la tienda.
2. **Un robot** que aplica esas reglas solo, todos los días, y publica en KACHE únicamente
   lo que las pasa — sin que nadie toque un botón.

---

## 2. ¿Con qué datos se trabajó?

Usamos **DropAnalytics**, nuestro panel propio que vigila 26.631 productos de Dropi
todos los días: anota cuántas unidades vende cada producto, a qué precio lo cobra el
proveedor, cuánto stock queda y en qué ciudad está cada proveedor.

De todo ese universo, se analizó en detalle el top: **163 productos destacados**.

---

## 3. El hallazgo más importante (una verdad incómoda)

Se aplicaron las reglas pedidas, al pie de la letra, a los 163 productos. Esto fue lo
que pasó:

| Etapa | Quedan |
|---|---|
| Productos destacados analizados | 163 |
| Descartar los que no tienen precio real | 152 |
| Exigir más de 50 unidades de stock | 92 |
| Exigir que sean de categoría S o A (los que comprobadamente más se venden) | 35 |
| Exigir ganancia neta de $20.000 por unidad | **0** |

**Cero productos pasan todas las reglas.** ¿Por qué?

Los productos más vendidos (categoría S y A) son **baratos**: al negocio le cuestan
entre $6.000 y $21.000. Para dejar $20.000 limpios por unidad, habría que cobrarlos a
precio de costo + $55.000 — es decir, entre 3 y 7 veces lo que cuestan. Una rodillera
que en Dropi vende a $15.000 tendría que publicarse a $70.000. El mercado colombiano
no paga eso.

Solo 2 productos de todo el top dejan $20.000 o más **a precio de mercado**:

| Producto | Categoría | Costo | Precio de venta | Ganancia limpia | Stock |
|---|---|---|---|---|---|
| Edredón unicolor ovejero doble 5 pz | B | $100.000 | $170.000 | **$35.000** | 221 |
| Aclarador para niños x4 | B | $40.900 | $98.900 | **$23.000** | sin dato |

Y ninguno de los dos es de categoría S o A.

**La lección de negocio:** margen alto y ventas rápidas casi nunca van juntos en el
mismo producto. Las reglas tal cual no dejan publicar casi nada — no es un error del
sistema, es la matemática del negocio.

---

## 4. La decisión de negocio: tres modos de operación

En vez de dejar la tienda vacía, el sistema se construyó con tres modos:

| Modo | Qué hace | Cuándo usarlo |
|---|---|---|
| **Estricto** | Las reglas tal cual. Hoy publicaría 1 solo producto (el edredón). | Cuando el margen por unidad es lo único que importa. |
| **Reprecio** | Publica los ganadores cobrando el precio que garantiza la ganancia exigida. | Cuando se quiere margen sí o sí, aceptando menos ventas. |
| **Portafolio** (recomendado) | Mezcla tipo "supermercado + joyería": los productos de altísima rotación (80+ ventas al día, como la rodillera que vende 146 diarias) se publican con ganancia pequeña por unidad ($5.000) — **el volumen paga la publicidad**. Los de tiquete alto (edredón) dejan los $20.000 por unidad. | Arranque con catálogo real mientras se mide el costo real de publicidad. |

El modo se cambia con un solo ajuste en la tienda, sin tocar código.

---

## 5. Las 7 reglas duras, en cristiano

| # | Regla | Qué exige |
|---|---|---|
| R1 | **Foto obligatoria** | Nada se publica sin foto. Además, si la foto lleva la marca de Dropi (se detecta por el nombre de la imagen), **no se usa**: el producto queda anotado en una lista de "hay que buscarle una imagen limpia" para que alguien la reemplace. |
| R2 | **Precio real** | El producto debe tener precio válido. Se descartan los que llegan con precio basura ($1). |
| R3 | **Stock suficiente** | Mínimo 51 unidades. Si un producto baja a 50 o menos, el robot lo retira de la tienda automáticamente — nunca se vende algo que no hay. |
| R4 | **Comprobadamente vendible** | Solo categorías que el informe marca como vendibles (S, A o B). Decisión del 11 de noviembre: se abrió la categoría B — la garantía de ganancia no la da la letra de la categoría sino la regla de los $20.000 limpios. Las categorías C (sin ventas) y D (sospechosos) quedan prohibidas para siempre. |
| R5 | **Ganancia limpia** | $20.000 por unidad después de descontar costo, flete ($25.000 promedio) y costo de conseguir cliente ($10.000 promedio). |
| R6 | **Proveedor confiable** | Solo proveedores con al menos 1.000 pedidos al mes, o los de nuestra lista de confianza (GOLDBOX, HOBBY CITY, etc.). |
| R7 | **Sanidad** | Nombre válido y prohibido duplicar productos que ya están en la tienda. |

Si un producto falla una sola regla, no se publica — y el sistema deja escrito el
motivo exacto del rechazo, para poder auditar cada decisión.

---

## 6. ¿Qué se construyó? El robot, pieza por pieza

Todo quedó dentro del plugin de la tienda (LT Marketplace Suite), como cuatro módulos
que trabajan en cadena:

1. **El lector de catálogo.** Se conecta a Dropi (o lee el informe diario que produce
   DropAnalytics) y sabe de cada producto: costo, precio de venta, stock, fotos y qué
   tan activo está su proveedor. Si Dropi se cae o cambia algo, el sistema no se rompe:
   simplemente avisa y no publica nada ese día.

2. **El portero (motor de reglas).** Revisa cada producto contra las 7 reglas y calcula
   el precio de venta de KACHE. La lógica de precio es astuta: si el precio de mercado
   ya deja la ganancia exigida, publica ese precio (competitivo). Si no, pone el precio
   mínimo que garantiza la ganancia — y el redondeo se hace siempre hacia arriba para
   que el precio "bonito" terminado en .900 jamás se coma parte de la ganancia.
   Si el precio necesario supera 3 veces el costo, el producto no se publica: va a una
   cola de revisión humana (evita precios invendibles).

3. **El publicador.** Crea el producto en KACHE con foto (la descarga y la guarda en la
   biblioteca de medios de la tienda), nombre, precio, stock y una ficha interna que
   registra cuánto costó y cuánto deja, para trazabilidad. Nunca duplica productos.
   Las fotos que llevan la marca de Dropi (su nombre la menciona) jamás se suben: el
   sistema anota esos productos en una lista de "buscar imagen limpia" y espera a que
   alguien les ponga una foto propia.
   Si un producto pierde stock o deja de dejar ganancia, lo pasa a borrador — **nunca
   borra nada**.

4. **El reloj.** El robot se despierta solo dos veces al día para mirar novedades del
   catálogo y cada 30 minutos para mantener stock y precios al día. Tiene frenos de
   seguridad: máximo 10 productos nuevos por corrida, y un **modo simulación** que solo
   escribe en un diario lo que haría, sin publicar nada — ideal para la primera semana.

---

## 7. Lo que se arregló en el sistema de monitoreo

El panel DropAnalytics rastreaba ventas y stock, pero **no guardaba las fotos** de los
productos — lo que bloqueaba la regla de la foto. Se actualizó para que cada snapshot
diario guarde hasta 6 fotos por producto. A partir del próximo snapshot, la regla de la
foto es 100% verificable y el robot puede usar esas fotos al publicar.

---

## 8. Calidad del trabajo

- **33 pruebas automáticas** del motor de reglas, con 114 comprobaciones — todas pasan.
- Análisis estático de código limpio (revisor de errores de PHP).
- Todo documentado: especificación de reglas con la evidencia real del embudo, plan de
  implementación por fases y registro de cambios del proyecto.

---

## 9. Qué falta (próximos pasos)

1. **Publicar el informe diario en una dirección que la tienda pueda leer** y cargar la
   lista de proveedores de confianza con datos reales.
2. **Modo simulación durante 3–5 días**: el robot escribe su diario de veredictos y se
   revisa qué publicaría y por qué — sin riesgo.
3. **Publicar los primeros ~6 productos reales**: el edredón y los 5 de altísima
   rotación, y medir su comportamiento en la tienda.
4. **Conectar la publicidad (Meta/TikTok)** para conocer el costo real de conseguir
   cliente por producto — hoy se usa un promedio de $10.000 — y recalibrar la regla de
   ganancia con números reales.
5. **A mediano plazo:** stock por talla/color (hoy se cuenta el total del producto) y
   recalcular las categorías S/A desde la propia tienda, sin depender solo del informe.

---

## 10. Riesgos y salvavidas incluidos

| Riesgo | Salvavida |
|---|---|
| Publicar a un precio invendible | Se rechaza todo lo que exceda 3x el costo → cola de revisión humana. |
| Mostrar fotos con la marca de Dropi en la tienda | Esas fotos nunca se suben; el producto queda anotado en la lista "buscar imagen limpia". |
| Publicar de más o de menos calidad | Máximo 10 productos nuevos por corrida + modo simulación previa. |
| Publicar sin foto o sin precio | Imposible: son reglas duras. |
| Vender algo sin stock | Retiro automático al caer a 50 unidades o menos. |
| Que Dropi cambie o se caiga | El robot no borra nada; lo ya publicado queda intacto y el sistema avisa. |
| Duplicados en la tienda | Cada producto lleva una "cédula" interna con su ID de Dropi; si ya existe, no se vuelve a crear. |

---

## 11. Conclusión

El sistema ya está construido, probado y documentado. La decisión pendiente es de
negocio, no técnica: **empezar en modo portafolio** (rotación financia la publicidad,
tiquete alto deja el margen) y recalibrar con datos reales de ventas y publicidad en
4–6 semanas. El robot hará el resto solo.
