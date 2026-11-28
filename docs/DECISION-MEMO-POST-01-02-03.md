# MEMO DE DECISIÓN — POST-01/02/03: Reembolsos, Disputas y Chargebacks vs Wallet/Comisión/Hold

> **Fecha:** 2026-11-27 · **Origen:** backlog de negocio §0.15 (AUDIT-FUNNEL-2026-10-28)
> **Estado:** ESPERANDO DECISIÓN DE NEGOCIO — no se implementa nada sin respuesta.
> **Módulos afectados (críticos, 2ª revisión obligatoria):** Wallet, Commission/Hold, Payouts, webhooks de gateway.
> **Marco legal:** Ley 1480/2011 CO (Estatuto del Consumidor, 5 días hábiles), Ley 1558/2012 CO (turismo), LFPCE Art. 92 MX (PROFECO), E.T. art. 437-2 y LISR 113-A para el tratamiento fiscal de las reversiones.

---

## 1. Estado actual VERIFICADO (evidencia `archivo:línea`)

### 1.1 Flujo normal de dinero (venta exitosa)
```
Pedido pagado → Order_Split::process() → Tax_Engine → record_commission (lt_commissions)
→ hold_commission(): Wallet::credit (balance_pending) + fila lt_wallet_holds
   (status='held', release_at = +5 días hábiles desde pago; bookings: desde check-out)
→ cron diario: reconcile_aveonline_holds (prioridad 5) → release_eligible_holds (balance_pending → balance)
→ Payout scheduler: release + Wallet::debit + transferencia bancaria (idempotente, keys payout_*)
```
- Hold: `class-ltms-business-consumer-protection.php:87-333` (idempotente, TOCTOU-safe, booking-aware).
- Release + payout: `class-ltms-payout-scheduler.php:479-560` (idempotencia payout_release_N / payout_debit_N).
- Estados de hold ya definidos: `held | released | frozen | cancelled` (migrations).
- Tipos de transacción wallet ya definidos: incluye **`reversal`** (migrations) — la primitiva existe, sin consumidor en el flujo de refund.

### 1.2 POST-01 — Reembolso NO revierte wallet/comisión/hold (brecha confirmada)
Listeners actuales de `woocommerce_order_refunded` (verificado por grep):
| Listener | Qué hace |
|---|---|
| `LTMS_Alegra_Sync::on_order_refunded` (alegra-sync.php:211) | Nota de crédito de la factura CLIENTE — solo si existe meta `_ltms_alegra_invoice_id` (facturas de cliente descontinuadas M-201 → probablemente huérfano; la factura de COMISIÓN no tiene nota de crédito en refund) |
| `LTMS_Donation_Manager::on_order_refunded` (donation-manager.php:331) | Reversa la donación |
| `LTMS_TPTC_Listener::on_order_refunded` (tptc-listener.php:188) | Reverse_sale en TPTC |

**NO EXISTE** listener que:
1. **Cancele el hold** si sigue `held` → el cron lo libera igual y el vendor cobra por un pedido reembolsado.
2. **Debite/clawback** el `vendor_net` si el hold ya fue liberado.
3. **Revise la comisión** en `lt_commissions` → los reportes SAT Art. 30-B / DIAN siguen contando la comisión de un pedido reembolsado, y el payout la paga.

### 1.3 POST-02 — Disputas internas: 90% construido, 10% roto
- `file_dispute/approve_dispute/reject_dispute` (consumer-protection.php:1141, 1369, 1600+): lifecycle completo con emails (CP-BUG-6), débito multi-vendor idempotente (FU4/CP4), refund al cliente verificado (RE-AUDIT P0).
- **Roto (evidencia):** el comentario en approve_dispute promete "Reversión de comisión + liberación del hold frozen **lo escuchan otros motores**" (consumer-protection.php:1539) — pero el ÚNICO listener de `ltms_dispute_approved` es el propio sistema de emails (línea 58/1754). Intención sin código.
- **Edge peligroso:** si el hold sigue activo, el débito cae sobre `balance` (disponible) que puede ser 0 → excepción → `DISPUTE_DEBIT_FAILED` critical → **la plataforma absorbe el 100%** y además el hold se libera después (el vendor recupera vía hold lo que el débito no pudo cobrar).

### 1.4 POST-03 — Chargebacks de gateway: CERO manejo (brecha confirmada)
Grep de `chargeback|dispute.*event` en `includes/api/webhooks/` y `includes/api/gateways/`: **0 resultados**.
- Stripe tiene eventos `dispute.created` / `dispute.funds_withdrawn`; Openpay emite eventos de contracargo — ninguno se procesa.
- Un chargeback real hoy = el banco le devuelve el dinero al comprador, la plataforma no se entera por el sistema, el vendor no se debita, la comisión no se revierte, y no hay alerta.

### 1.5 Lo que la plataforma PROMETE (legal)
- TPTC (legal-pages-content.php:111): "sistema de disputas... La resolución puede incluir **reembolso parcial o total**". La promesa de refund por disputa existe; el clawback automático al vendor NO.

---

## 2. DECISIÓN POST-01 — ¿Qué pasa con wallet/comisión/hold cuando hay un refund?

**Recomendación: Opción A.**

### Opción A — Reversión completa automática (listener central de refund)
Nuevo listener `woocommerce_order_refunded` (y reutilizado por `ltms_dispute_approved`):
1. Resolver vendors afectados desde `_ltms_vendor_split_breakdown` (multi-vendor, mismo patrón FU4).
2. Por vendor: si hold `held|frozen` → **cancelar hold** (`status='cancelled'` + mover `balance_pending` de vuelta, idempotente por `refund_<id>_v<vendor>`). Si hold ya `released` → **Wallet::debit idempotente** (tipo `reversal`).
3. Marcar la comisión como reversada en `lt_commissions` (flag/status) → reportes SAT/DIAN la excluyen (con nota fiscal de reversión) y el payout no la paga.
4. Payout YA ejecutado → **saldo negativo controlado o cola de recuperación** (ver pregunta 3).
5. Log + email al vendor (plantilla CP-BUG-6).
- **Costo:** ~2-3 archivos + 1 migración leve (flag en lt_commissions) + tests. Riesgo: medio (módulo financiero → 2ª revisión obligatoria).
- **Impacto fiscal:** las reversiones deben aparecer en los reportes como ajuste del período (no retroactivo) — coordinar con TRIB (el desglose por-impuesto ya persistido permite reversar impuesto por impuesto).

### Opción B — Reversión solo pre-payout
Reversa hold/comisión mientras no haya payout; post-payout queda como pérdida de plataforma con log.
- Más simple (~60% del esfuerzo), pero deja la fuga financiera post-payout (el caso más caro: ya le transferiste al banco del vendor).

### Opción C — Status quo (manual)
Sin código. Riesgo: cada refund real = pérdida del `vendor_net` + comisión pagada de más + reportes inflados. **No recomendado.**

---

## 3. DECISIÓN POST-02 — Disputas de gateway (Stripe `dispute.created`)

**Recomendación: Opción A (si hay volumen Stripe MX); B si Stripe es residual.**

- **Opción A — Integrar al flujo interno:** el webhook handler existente crea una fila `lt_consumer_disputes` (source=`gateway_stripe`) → entra al flujo humano ya construido (approve/reject + emails). Reutiliza todo; el admin decide con evidencia del gateway.
- **Opción B — Solo alertar:** log + email al admin. Sin integración. Riesgo: doble carga manual y divergencia de estados.

## 4. DECISIÓN POST-03 — Chargebacks (contracargo bancario)

**Recomendación: Opción A.**

- **Opción A — Freeze + disputa automática al vendor:** al recibir evento de contracargo: (1) si hay hold activo → `status='frozen'` (estado ya existe — el dinero no se libera mientras el banco decide); (2) auto-file de disputa con source=`chargeback` + evidencia del gateway; (3) alerta admin. La decisión final sigue siendo humana (approve/reject existentes) — el contracargo NO debita solo: el chargeback puede ganar o perderse.
- **Opción B — Pérdida directa de plataforma:** sin tocar vendor. Simple pero castiga solo a la plataforma y desincentiva disputar.

---

## 5. PREGUNTAS CONCRETAS PARA DECIDIR (responder 1-4)

1. **Alcance de la reversión (POST-01):** ¿el vendor debuelve su `vendor_net` completo y la plataforma absorbe fee+withholding (patrón CP4 ya implementado en approve_dispute), o se re-distribuye proporcionalmente el fee?
2. **Payout ya pagado:** ¿clawback como **saldo negativo** en wallet (se recupera de ventas futuras), **cola de recuperación** separada (email + cobro), o **ajuste manual** con log? (Recomendación: saldo negativo con tope — es lo estándar en marketplaces y reaprovecha el motor de débito idempotente.)
3. **Chargebacks (POST-03):** ¿freeze + disputa automática (Opción A) o pérdida de plataforma (B)?
4. **Disputas gateway (POST-02):** ¿integrar al flujo `lt_consumer_disputes` (A) o solo alertar (B)? — depende del volumen real de Stripe/Openpay: ¿cuántos chargebacks/disputas esperan por mes?

---

## 6. Qué sigue después de la decisión

1. Implementación por fases: POST-01 (refund reversal) → POST-03 (chargeback freeze) → POST-02 (gateway disputes), cada una con tests (PHPUnit, DoubleLedgerTest-style para invariantes gross − fee − withholding = vendor_net post-reversa) + 2ª revisión obligatoria (módulo financiero).
2. Actualizar TPTC/legal pages si la política elegida añade derechos/obligaciones nuevas del vendor (clawback post-payout).
3. Sincronizar reportes SAT/DIAN: las reversiones como ajuste del período con desglose por-impuesto (reaprovecha TRIB-003: la fuente única de verdad ya persiste impuesto por impuesto).
4. Backfill: revisar si hay reembolsos históricos ya pagados que deban entrar a la cola de recuperación (query + decisión).
