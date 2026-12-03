# Auditoría de precios KACHÉ — 2026-12-03

Alcance: los 16 productos publicados por el robot Dropi → KACHÉ. Se cruzó el precio
publicado en WooCommerce con el costo vigente del proveedor en el feed
(`ltms-dropi/feed.json`, fecha 2026-12-02) y con el precio que ve el cliente en la
web pública. Fórmula auditada: `margen = PVP − costo − flete(25.000) − CPA(10.000)`,
piso R5 = 20.000 (5.000 para tier S en portafolio), markup máximo 3.0x.

## 1. Resultado general

| Métrica | Resultado |
|---|---|
| Productos auditados | 16 (todos `publish`) |
| Margen neto mínimo / promedio / máximo | $20.000 / $49.338 / $151.900 |
| Productos bajo el piso R5 | **0** |
| Markup máximo observado | 3.00x (límite permitido) |
| Precios con terminación .900 | 16/16 |
| Precio público = precio Woo | Confirmado en los sondados (4) |
| Stock > 50 | 16/16 (mínimo 197 unidades) |
| Sync 04:30 UTC | revisados 16, actualizados 0, despublicados 0, errores 0 |
| Ausencias acumuladas | 0 en los 16 |

## 2. Detalle por producto (ordenado por margen)

| ID | Producto | Tier | Costo | PVP | Margen | Markup | Stock |
|---|---|---|---|---|---|---|---|
| 22816 | Batería Cocina Ollas 13 pzs | A | 33.900 | 88.900 | **20.000** | 2.62x | 2.159 |
| 22826 | COMBO Cargador Batería + Rachets | B | 35.500 | 90.900 | **20.400** | 2.56x | 197 |
| 22810 | PROTECTOR CON FUNDAS | B | 28.500 | 83.900 | 20.400 | 2.94x | 172.659 |
| 22800 | cobija PINA WI | B | 28.000 | 83.900 | 20.900 | **3.00x** | 14.676 |
| 22798 | Vitaldrops Amua Drenador x2 | B | 29.000 | 84.900 | 20.900 | 2.93x | 789 |
| 22822 | Armario de Tela 3 Puestos | B | 38.500 | 95.900 | 22.400 | 2.49x | 575 |
| 22796 | PROTECTOR OFERTA + cob NAVIDAD | B | 42.000 | 104.900 | 27.900 | 2.50x | 30.351 |
| 22806 | KIT URO INTIMO LUXURY 4P | B | 54.000 | 134.900 | 45.900 | 2.50x | 4.507 |
| 22830 | Aire Acondicionado Cálido/Frío | B | 55.000 | 136.900 | 46.900 | 2.49x | 404 |
| 22808 | FORRO SOFA NAVIDEÑO | B | 55.000 | 136.900 | 46.900 | 2.49x | 4.297 |
| 22812 | Parque Infantil Tipo Corral | A | 165.900 | 249.900 | 49.000 | 1.51x | 574 |
| 22824 | COMBO PINTON LITRO + GRANITO | B | 60.000 | 149.900 | 54.900 | 2.50x | 18.966 |
| 22820 | CORRAL MULTIFUNCIONAL | A | 145.900 | 244.900 | 64.000 | 1.68x | 365 |
| 22818 | Corral de Juegos | A | 145.900 | 249.900 | 69.000 | 1.71x | 289 |
| 22814 | CORRAL INFANTIL 2025 + ACCESORIOS | A | 145.900 | 288.900 | 108.000 | 1.98x | 400 |
| 22828 | COMBO PINTON GALON + GRANITO | B | 125.000 | 311.900 | 151.900 | 2.50x | 21.390 |

## 3. Hallazgos

1. **Cumplimiento total de R5:** ningún producto publicado con margen bajo el piso,
   markup excedido ni precio fuera de la terminación psicológica .900.
2. **Dos productos justo en el piso** (22816 con $20.000 y 22826 con $20.400): si el
   costo del proveedor sube ~$500-$1.000 quedan bajo el piso y el refresh los
   despublicará (R5). Comportamiento correcto, pero conviene vigilarlos.
3. **cobija PINA WI en markup 3.00x exacto** (22800): cualquier aumento de costo la
   deja por encima del máximo viable y pasa a revisión manual de precio.
4. **Competitividad:** 12 de 16 productos tienen PVP >15% por encima del precio
   sugerido de Dropi. Es consecuencia de la política `markup objetivo 2.5x` (no una
   violación), pero hay casos desconectados del mercado:
   - cobija PINA WI: PVP $83.900 vs sugerido $30.000 (**2,8x el sugerido**).
   - Armario de Tela: $95.900 vs $38.500 (**2,5x**).
   - Aire Acondicionado: $136.900 vs $65.000 (**2,1x**).
   Estos tres son los primeros candidatos a probar un precio menor si no convierten.
5. **Meta residual cosmética:** los 3 productos de validación conservan
   `_ltms_dropi_despublicado_motivo = producto_desaparecido` de la prueba de
   tolerancia, aunque están `publish` con `ausencias=0`. No afecta nada; se puede
   limpiar al reaparecer en el feed (mejora menor de higiene).

## 4. Recomendaciones

1. Mantener el monitoreo: el refresh cada 30 min ya recalcula margen con el costo
   vigente y despublica si se rompe R5.
2. Revisar en 1-2 semanas la conversión de los 3 productos con PVP muy por encima
   del sugerido; si no venden, evaluar bajar markup objetivo para esos casos.
3. Recalibrar R5 con **flete real por cotizador y CPA real** (pendiente del plan):
   hoy el flete es un promedio de $25.000 y el CPA $10.000 globales, así que el
   margen reportado es una estimación conservadora, no el margen final por pedido.
