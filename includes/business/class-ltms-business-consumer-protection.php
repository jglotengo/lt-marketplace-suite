<?php
/**
 * LTMS Business Consumer Protection — Protección al Consumidor / Vesting
 *
 * Implementa las reglas de retención de fondos (vesting period) para
 * garantizar protección al consumidor en disputas. Los fondos del vendedor
 * permanecen en estado "hold" durante el período configurado antes de
 * liberarse a su billetera disponible.
 *
 * Regla: Ley 1480 de Colombia (Estatuto del Consumidor) — 5 días hábiles.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 * @version    1.7.1
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Business_Consumer_Protection
 */
class LTMS_Business_Consumer_Protection {

    use LTMS_Logger_Aware;

    /**
     * Días de retención por defecto.
     */
    const DEFAULT_HOLD_DAYS = 5;

    /**
     * Registra los hooks del módulo.
     *
     * @return void
     */
    public static function init(): void {
        // Verificar y liberar fondos retenidos — se ejecuta en el cron diario
        add_action( 'ltms_daily_cron', [ __CLASS__, 'release_eligible_holds' ] );
        // RECONCILIATION FIX (P0): reconciliar holds atascados consultando a
        // Aveonline. Corre ANTES que release_eligible_holds (prioridad 5 vs 10)
        // para que las entregas confirmadas por API marquen el pedido y
        // reposicionen release_at antes de evaluar la liberación. Sin esto, un
        // webhook perdido (order_id sin resolver) congelaba el hold para siempre.
        add_action( 'ltms_daily_cron', [ __CLASS__, 'reconcile_stuck_aveonline_holds' ], 5 );
        add_action( 'ltms_release_vendor_hold', [ __CLASS__, 'release_single_hold' ], 10, 2 );

        // M-202: extender hold cuando shipping provider confirma entrega
        // (Uber Direct y Aveonline disparan ltms_shipping_delivered desde sus
        // webhook handlers; Deprisa vía su cron de tracking; Heka vía el cron
        // central ltms_update_tracking de Core_Cron_Manager — meta key
        // alineada en LOG-F2, 2026-11-27).
        add_action( 'ltms_shipping_delivered', [ __CLASS__, 'on_shipping_delivered' ], 10, 1 );
        add_action( 'ltms_shipping_failed',    [ __CLASS__, 'on_shipping_failed' ],    10, 2 );

        // CP-BUG-6: Notificaciones por email al vendor y al customer en cada evento
        // del lifecycle de disputa. Los actions son disparados por file_dispute(),
        // approve_dispute() y reject_dispute() (ver métodos al final del archivo).
        add_action( 'ltms_dispute_filed',    [ __CLASS__, 'on_dispute_filed' ],    10, 4 );
        add_action( 'ltms_dispute_approved', [ __CLASS__, 'on_dispute_approved' ], 10, 3 );
        add_action( 'ltms_dispute_rejected', [ __CLASS__, 'on_dispute_rejected' ], 10, 2 );

        // DQ-003 (AUDIT-VENDOR-ORDERS-E2E-2026-12-19) P1: congelar holds cuando
        // un pedido PAGADO se cancela — el vendor puede cancelar desde su panel
        // (processing → cancelled) y sin esto su hold quedaba 'held': el cron
        // release_eligible_holds lo liberaba y el vendor retiraba la comisión
        // de un pedido cancelado (el dinero del comprador queda en la plataforma
        // sin refund automático). ReDi/bookings/XCover ya reaccionaban a la
        // cancelación; el split principal no. El freeze usa la maquinaria de
        // disputas existente; el admin resuelve (refund + reversión) manualmente.
        add_action( 'woocommerce_order_status_cancelled', [ self::class, 'freeze_holds_on_cancelled_paid_order' ], 10, 2 );
    }

    /**
     * AUDIT-BOOKING-ENGINE #9 FIX: obtiene la fecha de check-out de una
     * reserva asociada a un WC order. Retorna null si el order no tiene
     * reserva asociada (producto normal, no bookable).
     *
     * @param int $order_id
     * @return string|null YYYY-MM-DD o null.
     */
    public static function get_booking_checkout_date( int $order_id ): ?string {
        global $wpdb;
        $checkout = $wpdb->get_var( $wpdb->prepare(
            "SELECT checkout_date FROM {$wpdb->prefix}lt_bookings WHERE wc_order_id = %d LIMIT 1",
            $order_id
        ) );
        return $checkout ?: null;
    }

    /**
     * Retiene los fondos de una comisión durante el período de protección.
     *
     * @param int   $vendor_id  ID del vendedor.
     * @param float $amount     Monto a retener.
     * @param int   $order_id   ID del pedido asociado.
     * @return bool
     */
    public static function hold_commission( int $vendor_id, float $amount, int $order_id, string $currency = '' ): bool {
        if ( class_exists( 'LTMS_Business_Wallet' ) ) {
            LTMS_Business_Wallet::prepare_transaction();
        }
        return self::hold_commission_internal( $vendor_id, $amount, $order_id, false, $currency );
    }

    /**
     * DR2-P0-05: variante para Order_Split. No abre/cierra transacciones ni
     * compensa por fuera; propaga errores para que el caller revierta TODO.
     */
    public static function hold_commission_within_transaction( int $vendor_id, float $amount, int $order_id, string $currency = '' ): bool {
        return self::hold_commission_internal( $vendor_id, $amount, $order_id, true, $currency );
    }

    private static function hold_commission_internal( int $vendor_id, float $amount, int $order_id, bool $managed_externally, string $currency = '' ): bool {
        if ( $currency === '' ) {
            $currency = (string) LTMS_Core_Config::get_currency();
        }
        // P2 FIX: validate amount — NaN passes <= 0.0 check, negative credits
        // negative balances. is_finite() rejects NaN and INF.
        if ( ! is_finite( $amount ) || $amount <= 0.0 ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning( 'COMMISSION_HOLD_INVALID_AMOUNT', sprintf( 'hold_commission rejected invalid amount: %s (order #%d, vendor #%d)', var_export( $amount, true ), $order_id, $vendor_id ) );
            }
            return false;
        }

        // P2 FIX: validate hold_days — negative or zero bypasses consumer protection.
        $hold_days = (int) LTMS_Core_Config::get( 'ltms_consumer_protection_days', self::DEFAULT_HOLD_DAYS );
        if ( $hold_days < 1 ) {
            $hold_days = self::DEFAULT_HOLD_DAYS; // Fallback to safe default.
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning( 'COMMISSION_HOLD_INVALID_DAYS', sprintf( 'ltms_consumer_protection_days config invalid, using default %d days.', self::DEFAULT_HOLD_DAYS ) );
            }
        }
        $release_at  = gmdate( 'Y-m-d H:i:s', strtotime( "+{$hold_days} weekdays" ) );

        // AUDIT-BOOKING-ENGINE #9 FIX: para reservas de turismo/hospedaje,
        // el período de protección al consumidor debe contar desde la fecha
        // de check-out (cuando el cliente termina su estadía), NO desde la
        // fecha de pago. Un cliente puede reservar 3 meses antes del viaje —
        // si el hold se libera 5 días después del pago, el cliente pierde
        // protección antes de llegar al hotel.
        // Ley 1558/2012 CO (turismo) + PROFECO MX LFPCE Art. 92.
        $booking_checkout = self::get_booking_checkout_date( $order_id );
        if ( $booking_checkout ) {
            $checkout_ts = strtotime( $booking_checkout . ' 23:59:59' );
            $release_ts  = strtotime( "+{$hold_days} weekdays", $checkout_ts );
            $release_at  = gmdate( 'Y-m-d H:i:s', $release_ts );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_wallet_holds';

        // OS-1b FIX (AUDIT-OS) CRÍTICO: idempotency en el INSERT de lt_wallet_holds.
        //
        // ANTES: el INSERT no verificaba duplicados. Si hold_commission() se llamaba
        // dos veces (race condition, webhook double-fire, order re-save), se insertaba
        // UNA FILA NUEVA por llamada. Las operaciones Wallet::credit/hold sí eran
        // idempotentes (CP1, OS-1), pero la tabla lt_wallet_holds acumulaba filas
        // fantasma → release_eligible_holds() iteraba sobre todas y llamaba
        // release_single_hold() para cada una. La segunda liberación lanzaba
        // excepción "Saldo pendiente insuficiente" (balance_pending ya había sido
        // reducido por la primera) y abortaba el cron de release para TODOS los
        // vendors restantes.
        //
        // Solución: antes de insertar, verificar si ya existe un hold NO liberado
        // (status='held' o 'frozen') para (vendor_id, order_id). Si existe, skip
        // insert + skip wallet ops + return true (la comisión ya está retenida).
        // RE-AUDIT P0 FIX (TOCTOU): wrap SELECT+INSERT in a transaction with
        // SELECT FOR UPDATE to prevent two concurrent hold_commission() calls
        // from both passing the check and both INSERTing → two hold rows →
        // release_eligible_holds releases twice (different hold_id = different
        // idempotency key) → second release fails (balance_pending=0) → stuck hold.
        if ( ! $managed_externally ) {
            $started = $wpdb->query( 'START TRANSACTION' );
            if ( $started === false ) {
                LTMS_Core_Logger::critical( 'COMMISSION_HOLD_START_FAILED', 'No se pudo iniciar transacción de hold: ' . $wpdb->last_error );
                return false;
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $existing_hold_id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM `{$table}` WHERE vendor_id = %d AND order_id = %d AND status IN ( 'held', 'frozen' ) LIMIT 1 FOR UPDATE",
                $vendor_id,
                $order_id
            )
        );

        // DR2-REVIEW-P1-CP-LEGACY: fila y wallet son estados distintos.
        $hold_idem_key      = sprintf( 'cp_hold_hold_o%d_v%d', $order_id, $vendor_id );
        $existing_hold_tx_id = $existing_hold_id > 0
            ? (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
                     WHERE vendor_id = %d AND `reference` = %s LIMIT 1",
                    $vendor_id,
                    $hold_idem_key
                )
            )
            : 0;
        $hold_row_persisted = $existing_hold_id > 0;

        if ( $hold_row_persisted && $existing_hold_tx_id > 0 ) {
            if ( ! $managed_externally ) {
                $wpdb->query( 'ROLLBACK' );
                LTMS_Business_Wallet::rollback_transaction();
            }
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::info(
                    'COMMISSION_HOLD_ALREADY_EXISTS',
                    sprintf(
                        'Hold o%d v%d skip — fila y wallet ya retenidos (hold #%d, tx #%d).',
                        $order_id, $vendor_id, $existing_hold_id, $existing_hold_tx_id
                    )
                );
            }
            return true;
        }

        // Si la fila existe pero falta la tx de hold, NO insertar otra fila:
        // se repara solo la parte wallet faltante con las mismas idempotency keys.
        $inserted = true;
        if ( ! $hold_row_persisted ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $inserted = $wpdb->insert( $table, [
            'vendor_id'  => $vendor_id,
            'amount'     => $amount,
            'order_id'   => $order_id,
            'reason'     => 'consumer_protection',
            'status'     => 'held',
            'release_at' => $release_at,
            'created_at' => gmdate( 'Y-m-d H:i:s' ),
        ], [ '%d', '%f', '%d', '%s', '%s', '%s', '%s' ] );

        if ( ! $inserted ) {
            if ( $managed_externally ) {
                throw new \RuntimeException( 'COMMISSION_HOLD_INSERT_FAILED: ' . $wpdb->last_error );
            }
            $wpdb->query( 'ROLLBACK' );
            LTMS_Business_Wallet::rollback_transaction();
            return false;
        }
        }
        // DR2-P0-05: COMMIT se difiere hasta después de credit+hold. En modo
        // managed lo controla exclusivamente Order_Split.

        // M-84: Acreditar y retener en wallet para que balance_pending refleje los fondos
        // retenidos y el vendedor NO los vea como disponibles hasta que venza el periodo.
        // CP-BUG-4 FIX: si Wallet::credit()/hold() falla (lanza excepción), retornamos
        // `false` en lugar de `true` para que el caller sepa que el hold NO se aplicó
        // correctamente y pueda tomar acción compensatoria (ej: reintentar, alertar).
        //
        // CP1 FIX (v2.8.8): idempotency keys para prevenir doble crédito/hold si
        // hold_commission() se llama dos veces para el mismo order_id (race condition
        // o re-procesamiento de Order_Split tras crash).
        //
        // OS-1 FIX (AUDIT-OS): scope por (order_id, vendor_id). Antes el key era
        // solo `cp_hold_credit_o{order_id}` — en órdenes multi-vendor, Order_Split
        // llama hold_commission() una vez por vendor con el MISMO order_id. El
        // primer vendor aplicaba credit+hold OK; el segundo vendor hacía hit de
        // idempotency (collision) → NO se acreditaba NI se retenía nada para los
        // vendors 2..N, pero la función retornaba true (sin excepción). Resultado:
        // vendors 2..N quedaban SIN crédito en wallet pero CON fila en
        // lt_wallet_holds → release_single_hold() posterior lanzaba excepción
        // (balance_pending=0 < amount) y abortaba el cron release_eligible_holds
        // para TODOS los vendors restantes.
        if ( class_exists( 'LTMS_Business_Wallet' ) ) {
            try {
                $credit_idem_key = sprintf( 'cp_hold_credit_o%d_v%d', $order_id, $vendor_id );

                // OS-1 BACKWARD-COMPAT (AUDIT-OS): antes de este fix, los keys eran
                // solo `cp_hold_credit_o{order_id}` (sin vendor_id). Para órdenes
                // single-vendor procesadas con la versión anterior y re-procesadas
                // tras el upgrade, el nuevo key NO colisiona con el viejo → el
                // idempotency check del Wallet no encuentra el tx previo → aplica
                // un crédito DUPLICADO.
                //
                // Solución: verificar manualmente ambos formatos de key. Si cualquiera
                // existe, skip ambas operaciones (credit + hold) — ya se aplicaron.
                $legacy_credit_key = sprintf( 'cp_hold_credit_o%d', $order_id );
                // RE-AUDIT P0 FIX: legacy key (no vendor_id) belongs to vendor_1.
                // For vendors 2..N, the legacy key matches vendor_1's tx → skip
                // → vendor_2 gets hold row but ZERO wallet credit. Now: scope the
                // legacy key check to ALSO match vendor_id, so vendor_2 doesn't
                // get a false idempotency hit from vendor_1's legacy tx.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $prior_credit_tx = (int) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
                         WHERE `reference` IN ( %s, %s ) AND `vendor_id` = %d LIMIT 1",
                        $credit_idem_key,
                        $legacy_credit_key,
                        $vendor_id
                    )
                );

                if ( $prior_credit_tx > 0 && $existing_hold_tx_id > 0 ) {
                    // Idempotency hit — el crédito ya fue aplicado (formato nuevo o
                    // legacy). No aplicar de nuevo. No aplicar hold tampoco (si el
                    // crédito ya estaba, el hold también).
                    if ( class_exists( 'LTMS_Core_Logger' ) ) {
                        LTMS_Core_Logger::info(
                            'COMMISSION_HOLD_IDEMPOTENT_SKIP',
                            sprintf(
                                'Hold o%d v%d skip — crédito previo #%d ya aplicado (key=%s o legacy=%s).',
                                $order_id, $vendor_id, $prior_credit_tx, $credit_idem_key, $legacy_credit_key
                            )
                        );
                    }
                } else {
                    // DR2-P0-05: credit+hold comparten la transacción del hold row.
                    if ( $prior_credit_tx <= 0 ) {
                    try {
                        LTMS_Business_Wallet::credit_within_transaction(
                            $vendor_id,
                            $amount,
                            sprintf( 'Comision pedido #%d - en retencion (proteccion al consumidor)', $order_id ),
                            [ 'type' => 'commission', 'order_id' => $order_id, 'held_until' => $release_at ],
                            $order_id,
                            $currency,
                            $credit_idem_key
                        );
                    } catch ( \Throwable $credit_e ) {
                        throw $credit_e; // Re-throw — outer catch handles it.
                    }
                    }
                    // Credit succeeded — now attempt hold.
                    if ( $existing_hold_tx_id <= 0 ) {
                    try {
                        LTMS_Business_Wallet::hold_within_transaction(
                            $vendor_id,
                            $amount,
                            sprintf( 'Retencion Ley 1480 - pedido #%d, libera: %s', $order_id, $release_at ),
                            [ 'type' => 'consumer_protection', 'order_id' => $order_id, 'release_at' => $release_at ],
                            0,
                            $currency,
                            $hold_idem_key
                        );
                    } catch ( \Throwable $hold_e ) {
                        // DR2-P0-05: no más débito compensatorio independiente.
                        // El mismo ROLLBACK revierte insert + credit + hold.
                        throw $hold_e;
                    }
                    }
                }
            } catch ( \Throwable $e ) {
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::critical(
                        'COMMISSION_HOLD_WALLET_FAILED',
                        sprintf( 'Error al registrar hold en wallet vendedor #%d: %s', $vendor_id, $e->getMessage() ),
                        [ 'vendor_id' => $vendor_id, 'order_id' => $order_id, 'amount' => $amount, 'error' => $e->getMessage() ]
                    );
                }
                if ( $managed_externally ) {
                    throw $e;
                }
                $rolled_back = $wpdb->query( 'ROLLBACK' );
                LTMS_Business_Wallet::rollback_transaction();
                if ( $rolled_back === false ) {
                    LTMS_Core_Logger::critical(
                        'COMMISSION_HOLD_ROLLBACK_FAILED',
                        sprintf( 'Rollback fallido para hold vendor #%d order #%d; reconciliación manual.', $vendor_id, $order_id )
                    );
                    throw new \RuntimeException( 'COMMISSION_HOLD_ROLLBACK_FAILED' );
                }
                return false;
            }
        } elseif ( $managed_externally ) {
            throw new \RuntimeException( 'COMMISSION_HOLD_WALLET_UNAVAILABLE' );
        }

        if ( ! $managed_externally ) {
            $committed = $wpdb->query( 'COMMIT' );
            if ( $committed === false ) {
                $wpdb->query( 'ROLLBACK' );
                LTMS_Business_Wallet::rollback_transaction();
                LTMS_Core_Logger::critical(
                    'COMMISSION_HOLD_COMMIT_UNKNOWN',
                    sprintf( 'Commit indeterminado para hold vendor #%d order #%d; no reintentar automáticamente.', $vendor_id, $order_id )
                );
                // DR2-REVIEW-P0-REDI: jamás devolver "no acreditado" cuando el
                // commit es incierto; eso disparaba otro Wallet::credit() ReDi.
                throw new \RuntimeException( 'COMMISSION_HOLD_COMMIT_UNKNOWN' );
            }
            LTMS_Business_Wallet::commit_transaction();
        }

        if ( class_exists( 'LTMS_Core_Logger' ) ) LTMS_Core_Logger::log(
            'COMMISSION_HELD',
            sprintf( 'Fondos retenidos: %.2f para vendedor #%d, pedido #%d, liberacion: %s', $amount, $vendor_id, $order_id, $release_at )
        );

        return true;
    }

    /**
     * Libera todos los holds elegibles (fecha de liberación pasada).
     * Se ejecuta desde el cron diario.
     *
     * M-202: si `ltms_payout_require_delivery` = 'yes' (default), solo libera holds
     * de pedidos con entrega confirmada por shipping provider o productos digitales
     * (sin shipping). El resto queda en hold hasta confirmación o decisión manual.
     *
     * @return void
     */
    public static function release_eligible_holds(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_wallet_holds';
        $now   = gmdate( 'Y-m-d H:i:s' );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $holds = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM `{$table}` WHERE status = 'held' AND release_at <= %s LIMIT 100",
            $now
        ) );

        $require_delivery = LTMS_Core_Config::get( 'ltms_payout_require_delivery', 'yes' ) === 'yes';

        // CP6 FIX (v2.8.8): contadores para log de auditoría del cron.
        $released_count  = 0;
        $released_amount = 0.0;
        $skipped_count   = 0;
        $skipped_orders  = [];

        $failed_count  = 0;
        $failed_orders = [];

        foreach ( $holds as $hold ) {
            if ( $require_delivery && ! self::is_order_delivered_or_no_shipping( (int) $hold->order_id ) ) {
                // No liberar: el pedido no se ha entregado y el flag de protección está activo.
                // El hold se libera cuando llegue el evento ltms_shipping_delivered o cuando admin lo apruebe manualmente.
                $skipped_count++;
                $skipped_orders[] = (int) $hold->order_id;
                continue;
            }
            // H-1 FIX: wrap the per-hold release in try/catch so a single
            // failing hold (e.g. Wallet::release() throws inside
            // release_single_hold) does NOT abort the whole cron batch —
            // which previously left the remaining 99 holds in 'held' state
            // and silently lost payouts until the next day's cron run.
            try {
                $release_ok = self::release_single_hold( (int) $hold->id, (int) $hold->vendor_id );
                // RE-AUDIT P1 FIX: release_single_hold returns bool. Previously
                // counters were incremented unconditionally even when the method
                // silently exited (hold not found, already released by concurrent
                // process). Now: only count if release_single_hold returned true.
                if ( $release_ok ) {
                    $released_count++;
                    $released_amount += (float) $hold->amount;
                } else {
                    $skipped_count++;
                    $skipped_orders[] = (int) $hold->order_id;
                }
            } catch ( \Throwable $e ) {
                $failed_count++;
                $failed_orders[] = (int) $hold->order_id;
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::error(
                        'HOLD_RELEASE_CRON_ERROR',
                        sprintf(
                            'release_eligible_holds: hold #%d (order #%d, vendor #%d) lanzó excepción: %s',
                            (int) $hold->id,
                            (int) $hold->order_id,
                            (int) $hold->vendor_id,
                            $e->getMessage()
                        ),
                        [
                            'hold_id'   => (int) $hold->id,
                            'order_id'  => (int) $hold->order_id,
                            'vendor_id' => (int) $hold->vendor_id,
                            'exception' => $e->getMessage(),
                        ]
                    );
                }
                // Continue to the next hold — do NOT abort the whole batch.
            }
        }

        // CP6: log de auditoría del cron — qué se liberó, qué se retuvo y qué falló.
        if ( class_exists( 'LTMS_Core_Logger' ) && ( $released_count > 0 || $skipped_count > 0 || $failed_count > 0 ) ) {
            LTMS_Core_Logger::info(
                'HOLD_RELEASE_CRON',
                sprintf(
                    'Cron release_eligible_holds: %d holds liberados ($%.2f), %d retenidos (pendientes entrega), %d fallidos. Pedidos retenidos: %s. Pedidos fallidos: %s',
                    $released_count,
                    $released_amount,
                    $skipped_count,
                    $failed_count,
                    implode( ',', array_slice( $skipped_orders, 0, 20 ) ),
                    implode( ',', array_slice( $failed_orders, 0, 20 ) )
                ),
                [
                    'released_count'  => $released_count,
                    'released_amount' => $released_amount,
                    'skipped_count'   => $skipped_count,
                    'skipped_orders'  => $skipped_orders,
                    'failed_count'    => $failed_count,
                    'failed_orders'   => $failed_orders,
                ]
            );
        }
    }

    /**
     * RECONCILIATION FIX (P0): detecta holds vencidos atascados porque el
     * webhook de Aveonline no confirmó la entrega (ej. order_id no resuelto,
     * webhook nunca llegó) y los resuelve consultando el estado de la guía
     * directamente a la API de Aveonline.
     *
     * Comportamiento por estado:
     *  - 'delivered'  → marca el pedido entregado y dispara ltms_shipping_delivered
     *                   (con guard de idempotencia) → on_shipping_delivered()
     *                   reposiciona release_at a +N días hábiles desde la
     *                   confirmación real → el hold se libera tras la ventana
     *                   legal post-entrega, sin liberación prematura.
     *  - 'failed'     → dispara ltms_shipping_failed() → congela el hold hasta
     *                   revisión manual (puede requerir clawback).
     *  - in_transit / unknown → no toca el hold; solo actualiza trazabilidad.
     *
     * La fuente de verdad de entrega sigue siendo el pedido WooCommerce
     * (_ltms_aveonline_status / _ltms_delivered_at); la API solo la alimenta.
     *
     * @return void
     */
    public static function reconcile_stuck_aveonline_holds(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_wallet_holds';
        $now   = gmdate( 'Y-m-d H:i:s' );

        // Con el gate de entrega desactivado no hay holds que reconciliar.
        if ( LTMS_Core_Config::get( 'ltms_payout_require_delivery', 'yes' ) !== 'yes' ) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $holds = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM `{$table}` WHERE status = 'held' AND release_at <= %s LIMIT 50",
            $now
        ) );

        if ( empty( $holds ) ) {
            return;
        }

        $api_available      = class_exists( 'LTMS_Api_Factory' ) && class_exists( 'LTMS_Api_Aveonline' );
        $guias_available    = class_exists( 'LTMS_Business_Aveonline_Guias' );
        $webhook_available  = class_exists( 'LTMS_Aveonline_Webhook_Handler' );

        $counters = [
            'checked'    => 0,
            'delivered'  => 0,
            'failed'     => 0,
            'in_transit' => 0,
            'no_guia'    => 0,
            'api_error'  => 0,
            'exception'  => 0,
        ];

        foreach ( $holds as $hold ) {
            $order_id = (int) $hold->order_id;
            $counters['checked']++;

            // Ya entregado/confirmado → lo gestiona release_eligible_holds().
            if ( self::is_order_delivered_or_no_shipping( $order_id ) ) {
                continue;
            }

            if ( ! $api_available ) {
                continue;
            }

            try {
                $guia = self::resolve_aveonline_guia( $order_id );
                if ( '' === $guia ) {
                    // Pedido no vinculado a Aveonline (otro carrier o sin guía).
                    $counters['no_guia']++;
                    continue;
                }

                /** @var \LTMS_Api_Aveonline $api */
                $api    = LTMS_Api_Factory::get( 'aveonline' );
                $result = $api->track_shipment( $guia );
                $estado = (string) ( $result['status'] ?? '' );

                if ( '' === $estado || 'unknown' === strtolower( $estado ) ) {
                    // Guía no encontrada o sin estado concluyente — no tocar.
                    $counters['api_error']++;
                    continue;
                }

                $accion = $webhook_available
                    ? LTMS_Aveonline_Webhook_Handler::classify_by_nombre( $estado )
                    : 'in_transit'; // Safe default: never release without a classifier.

                // Trazabilidad local: mantener lt_aveonline_guias.estado al día.
                if ( $guias_available ) {
                    LTMS_Business_Aveonline_Guias::update_estado_by_numguia( $guia, $estado );
                }

                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                    $counters['exception']++;
                    continue;
                }

                switch ( $accion ) {
                    case 'delivered':
                        $order->update_meta_data( '_ltms_aveonline_status', 'delivered' );
                        $order->update_meta_data( '_ltms_shipping_status', $estado );
                        // Idempotencia: mismo guard que webhook y cron.
                        if ( ! $order->get_meta( '_ltms_shipping_delivered_fired' ) ) {
                            do_action( 'ltms_shipping_delivered', $order_id, 'aveonline' );
                            $order->update_meta_data( '_ltms_shipping_delivered_fired', current_time( 'mysql' ) );
                        }
                        $counters['delivered']++;
                        break;

                    case 'failed':
                        $order->update_meta_data( '_ltms_aveonline_status', 'failed' );
                        do_action(
                            'ltms_shipping_failed',
                            $order_id,
                            'aveonline:reconciler:' . sanitize_key( $estado )
                        );
                        $counters['failed']++;
                        break;

                    default:
                        // in_transit / unknown — no liberar ni congelar.
                        $order->update_meta_data( '_ltms_aveonline_status', $accion );
                        $counters['in_transit']++;
                        break;
                }

                $order->save();
            } catch ( \Throwable $e ) {
                $counters['exception']++;
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::warning(
                        'HOLD_RECONCILE_ORDER_ERROR',
                        sprintf(
                            'Order #%d: reconciliación de hold con Aveonline falló: %s',
                            $order_id,
                            $e->getMessage()
                        ),
                        [
                            'order_id'   => $order_id,
                            'exception'  => $e->getMessage(),
                        ]
                    );
                }
            }
        }

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'HOLD_RECONCILE_CRON',
                sprintf(
                    'Reconciliador de holds Aveonline: %d revisados, %d entregados resueltos, %d fallidos, %d en tránsito, %d sin guía, %d errores API, %d excepciones.',
                    $counters['checked'],
                    $counters['delivered'],
                    $counters['failed'],
                    $counters['in_transit'],
                    $counters['no_guia'],
                    $counters['api_error'],
                    $counters['exception']
                ),
                $counters
            );
        }
    }

    /**
     * Resuelve el número de guía de Aveonline de un pedido.
     *
     * Prioridad: meta del pedido `_ltms_aveonline_tracking` (canónico, lo
     * escribe webhook y generación de guía) → tabla `lt_aveonline_guias`
     * (fallback para guías históricas sin meta).
     *
     * @param int $order_id ID del pedido.
     * @return string Número de guía o '' si no hay.
     */
    private static function resolve_aveonline_guia( int $order_id ): string {
        $order = wc_get_order( $order_id );
        if ( $order ) {
            $meta = (string) $order->get_meta( '_ltms_aveonline_tracking' );
            if ( $meta !== '' ) {
                return $meta;
            }
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_aveonline_guias';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $guia = $wpdb->get_var( $wpdb->prepare(
            "SELECT numguia FROM `{$table}` WHERE order_id = %d ORDER BY id DESC LIMIT 1",
            $order_id
        ) );

        return (string) $guia;
    }

    /**
     * Detecta si un pedido ya fue entregado (shipping provider confirmó) o
     * no requiere shipping (productos digitales/servicios).
     *
     * M-202: usado para gating de liberación de holds.
     *
     * @param int $order_id ID del pedido WooCommerce.
     * @return bool
     */
    public static function is_order_delivered_or_no_shipping( int $order_id ): bool {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return false;
        }

        // Pedido sin shipping (todos los items virtuales/descargables) — libera sin esperar entrega.
        if ( ! $order->needs_shipping_address() ) {
            return true;
        }

        $delivered_statuses = [
            'delivered',
            'dropoff_complete',
            'entregado',
            // AUDIT-SHIPPING-ENGINE #11 FIX: Aveonline webhook stores the
            // semantic action ('delivered', 'failed', 'in_transit') in
            // _ltms_aveonline_status. 'delivered' is already in the list
            // above, but Aveonline's $nombre_estado (Spanish state name)
            // can also be 'ENTREGADO' or 'ENTREGA' — add lowercase variants.
            'entrega',
        ];

        // Cualquier provider confirmó entrega.
        $provider_status_meta = [
            '_ltms_uber_delivery_status',
            '_ltms_aveonline_status',
            '_ltms_heka_status',
            '_ltms_proships_status',
        ];
        foreach ( $provider_status_meta as $key ) {
            $status = strtolower( (string) $order->get_meta( $key ) );
            if ( $status !== '' && in_array( $status, $delivered_statuses, true ) ) {
                return true;
            }
        }

        // Marca explícita por listener (eventos ltms_shipping_delivered).
        if ( $order->get_meta( '_ltms_delivered_at' ) ) {
            return true;
        }

        return false;
    }

    /**
     * Shipping provider confirmó entrega: actualiza release_at del hold para que el
     * período Ley 1480 cuente DESDE la entrega real, no desde la fecha de pago.
     *
     * @param int $order_id ID del pedido.
     * @return void
     */
    public static function on_shipping_delivered( int $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        // Marca canónica para que is_order_delivered_or_no_shipping() la lea sin importar el provider.
        $order->update_meta_data( '_ltms_delivered_at', gmdate( 'Y-m-d H:i:s' ) );
        $order->save();

        global $wpdb;
        $table      = $wpdb->prefix . 'lt_wallet_holds';
        $hold_days  = (int) LTMS_Core_Config::get( 'ltms_consumer_protection_days', self::DEFAULT_HOLD_DAYS );
        $release_at = gmdate( 'Y-m-d H:i:s', strtotime( "+{$hold_days} weekdays" ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $delivered_updated = $wpdb->update(
            $table,
            [ 'release_at' => $release_at ],
            [ 'order_id' => $order_id, 'status' => 'held' ],
            [ '%s' ],
            [ '%d', '%s' ]
        );

        // CICLO8-P1-CP-011 FIX: el UPDATE que reposiciona release_at al
        // confirmar entrega del shipping no se verificaba. Si fallaba
        // silenciosamente (=== false por error DB, o === 0 si no habia
        // hold en status='held' - hold podria estar 'frozen' por disputa
        // abierta, o ya 'released' por cron prematuro), el cron
        // release_eligible_holds posterior usa el release_at ANTIGUO
        // (calculado desde fecha de pago, no desde fecha de entrega) →
        // libera el hold antes de que venza la ventana legal post-entrega
        // → el vendor cobra antes del plazo de proteccion al consumidor
        // (Ley 1480 CO, PROFECO MX). Si el UPDATE retorno 0 porque el
        // hold ya esta 'released' o 'frozen', no es error (escenario
        // esperado) - log info para trazabilidad. Si retorno false (error
        // DB), log critico para reconciliacion manual (re-calcular
        // release_at manualmente o re-disparar on_shipping_delivered).
        if ( false === $delivered_updated ) {
            LTMS_Core_Logger::critical(
                'HOLD_DELIVERY_RELEASE_AT_UPDATE_FAILED',
                sprintf(
                    'Order #%d: UPDATE release_at a lt_wallet_holds fallo (last_error=%s). El cron release_eligible_holds usara el release_at ANTIGUO - posible liberacion prematura del hold (ventana legal post-entrega). Reconciliacion manual: UPDATE %s SET release_at=\'%s\' WHERE order_id=%d AND status=\'held\'.',
                    $order_id,
                    $wpdb->last_error ?: '(no error)',
                    $table,
                    $release_at,
                    $order_id
                ),
                [
                    'order_id'     => $order_id,
                    'release_at'   => $release_at,
                    'last_error'   => $wpdb->last_error,
                    'sql_hint'     => "UPDATE {$table} SET release_at='{$release_at}' WHERE order_id={$order_id} AND status='held'",
                ]
            );
        } elseif ( 0 === (int) $delivered_updated ) {
            // No rows matched - hold ya released/frozen, o no existe. Log
            // info para trazabilidad (no es error pero el admin debe verlo).
            LTMS_Core_Logger::info(
                'HOLD_DELIVERY_RELEASE_AT_NO_MATCH',
                sprintf(
                    'Order #%d: UPDATE release_at afecto 0 filas (hold en status distinto a held - ya released o frozen por disputa, o no existe). release_at=%s NO se persistio.',
                    $order_id,
                    $release_at
                ),
                [
                    'order_id'     => $order_id,
                    'release_at'   => $release_at,
                    'rows_affected'=> 0,
                ]
            );
        }

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::log(
                'HOLD_DELIVERY_CONFIRMED',
                sprintf( 'Pedido #%d entregado — hold release_at = %s', $order_id, $release_at )
            );
        }
    }

    /**
     * Shipping provider reportó fallo/cancelación — congela el hold hasta revisión manual.
     *
     * @param int    $order_id ID del pedido.
     * @param string $reason   Motivo del fallo (opcional).
     * @return void
     */
    public static function on_shipping_failed( int $order_id, string $reason = 'shipping_failed' ): void {
        self::freeze_hold_for_dispute( $order_id, sanitize_text_field( $reason ) );

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::log(
                'HOLD_FROZEN_SHIPPING_FAILED',
                sprintf( 'Pedido #%d: shipping reportó fallo (%s) — hold congelado.', $order_id, $reason )
            );
        }
    }

    /**
     * Libera un hold individual y acredita los fondos en la billetera.
     *
     * @param int $hold_id   ID del hold.
     * @param int $vendor_id ID del vendedor.
     * @return void
     */
    public static function release_single_hold( int $hold_id, int $vendor_id ): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_wallet_holds';

        // DR2-REVIEW-P1-CRON-REFUND: conocer order_id para compartir el MISMO
        // lock que RefundReversal. Fila, wallet y commit quedan en una frontera.
        $hold = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM `{$table}` WHERE id = %d AND vendor_id = %d AND status = 'held'",
            $hold_id,
            $vendor_id
        ) );
        if ( ! $hold || ! class_exists( 'LTMS_Business_Wallet' ) ) {
            return false;
        }

        $lock_name = sprintf( 'ltms_refund_reversal_%d_%d', $vendor_id, (int) $hold->order_id );
        $locked    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
        if ( (int) $locked !== 1 ) {
            return false;
        }

        try {
            LTMS_Business_Wallet::prepare_transaction();
            $started = $wpdb->query( 'START TRANSACTION' );
            if ( $started === false ) {
                throw new \RuntimeException( 'HOLD_RELEASE_START_FAILED: ' . $wpdb->last_error );
            }

            // Releer y bloquear la fila. Si RefundReversal ya la canceló, no
            // habrá release wallet; si está activa, fila+wallet se confirman juntas.
            $hold = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM `{$table}` WHERE id = %d AND vendor_id = %d AND status = 'held' FOR UPDATE",
                $hold_id,
                $vendor_id
            ) );
            if ( ! $hold ) {
                $wpdb->query( 'ROLLBACK' );
                LTMS_Business_Wallet::rollback_transaction();
                return false;
            }

            $updated = $wpdb->update(
                $table,
                [ 'status' => 'released', 'released_at' => gmdate( 'Y-m-d H:i:s' ) ],
                [ 'id' => $hold_id, 'status' => 'held' ],
                [ '%s', '%s' ],
                [ '%d', '%s' ]
            );
            if ( $updated === false || $updated === 0 ) {
                throw new \RuntimeException( 'HOLD_RELEASE_ROW_UPDATE_FAILED: ' . $wpdb->last_error );
            }

            $release_idem_key = sprintf( 'cp_release_h%d', $hold_id );
            LTMS_Business_Wallet::execute_transaction(
                $vendor_id,
                'release',
                (float) $hold->amount,
                sprintf( 'Fondos liberados por vencimiento de retencion — Hold #%d, Pedido #%d', $hold_id, $hold->order_id ),
                [ 'hold_id' => $hold_id, 'order_id' => $hold->order_id ],
                0,
                '',
                $release_idem_key,
                true
            );

            $committed = $wpdb->query( 'COMMIT' );
            if ( $committed === false ) {
                throw new \RuntimeException( 'HOLD_RELEASE_COMMIT_UNKNOWN' );
            }
            LTMS_Business_Wallet::commit_transaction();

            if ( class_exists( 'LTMS_Core_Logger' ) ) LTMS_Core_Logger::log(
                'HOLD_RELEASED',
                sprintf( 'Hold #%d liberado: %.2f para vendedor #%d', $hold_id, $hold->amount, $vendor_id )
            );
            return true;
        } catch ( \Throwable $e ) {
            $rolled_back = $wpdb->query( 'ROLLBACK' );
            LTMS_Business_Wallet::rollback_transaction();
            if ( $rolled_back === false ) {
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::critical(
                        'HOLD_RELEASE_ROLLBACK_FAILED',
                        sprintf( 'Hold #%d: ROLLBACK falló tras %s; reconciliación manual.', $hold_id, $e->getMessage() )
                    );
                }
                return false;
            }
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical(
                    'HOLD_RELEASE_FAILED',
                    sprintf( 'Hold #%d no liberado; fila y wallet revertidos: %s', $hold_id, $e->getMessage() )
                );
            }
            throw $e;
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    /**
     * Congela un hold (ej: cuando se abre una disputa).
     *
     * @param int    $order_id ID del pedido.
     * @param string $reason   Razón del congelamiento.
     * @return bool
     */
    public static function freeze_hold_for_dispute( int $order_id, string $reason = 'dispute' ): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_wallet_holds';

        // CICLO8-P1-CP-012 FIX: el `(bool) $wpdb->update(...)` colapsa false
        // (error DB) y 0 (no rows matched - hold ya frozen, o no existe hold)
        // ambos en false. El caller (file_dispute, on_shipping_failed) no
        // sabe si el freeze fallo por error DB (reintentar) o porque no hay
        // hold elegible (skip). Si el INSERT de la disputa procede con
        // hold_frozen=false cuando el freeze fallo por error DB (no por hold
        // ausente), el hold sigue 'held' y la ventana de dispute expira
        // silenciosamente → el vendor cobra mientras el cliente piensa que
        // tiene proteccion.
        // Fix: capturar $frozen + distinguir false (log critical) de 0 (log
        // info, no es error). Mismo patron que los fixes CP-011/013/014.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $frozen = $wpdb->update(
            $table,
            [ 'status' => 'frozen', 'freeze_reason' => sanitize_text_field( $reason ) ],
            [ 'order_id' => $order_id, 'status' => 'held' ],
            [ '%s', '%s' ],
            [ '%d', '%s' ]
        );

        if ( false === $frozen ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical(
                    'HOLD_FREEZE_UPDATE_FAILED',
                    sprintf(
                        'Order #%d: UPDATE freeze_hold_for_dispute fallo (last_error=%s). Hold sigue en status anterior - revisar manualmente. Reconciliacion: UPDATE %s SET status=\'frozen\', freeze_reason=\'%s\' WHERE order_id=%d AND status=\'held\'.',
                        $order_id,
                        $wpdb->last_error ?: '(no error)',
                        $table,
                        $reason,
                        $order_id
                    ),
                    [
                        'order_id'   => $order_id,
                        'reason'     => $reason,
                        'last_error' => $wpdb->last_error,
                    ]
                );
            }
            return false;
        }

        if ( 0 === (int) $frozen ) {
            // No rows matched - hold ya frozen, released, o no existe.
            // Log info para trazabilidad (no es error, pero el caller debe
            // saber que el freeze no se aplico).
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::info(
                    'HOLD_FREEZE_NO_MATCH',
                    sprintf(
                        'Order #%d: freeze_hold_for_dispute afecto 0 filas (hold ya frozen o released, o no existe hold para este order).',
                        $order_id
                    ),
                    [
                        'order_id'     => $order_id,
                        'rows_affected'=> 0,
                    ]
                );
            }
            return false;
        }

        return true;
    }

    /**
     * P2 FIX: Unfreezes a hold that was frozen for a dispute (e.g. when the
     * dispute is rejected). Reverts status from 'frozen' to 'held' so the
     * daily cron can release it normally.
     *
     * @param int $order_id ID del pedido.
     * @return bool True si se descongeló, false si no había hold congelado.
     */
    public static function unfreeze_hold_for_dispute( int $order_id ): bool {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_wallet_holds';

        // CICLO8-P1-CP-013 FIX: mismo patron que CP-012 - el
        // `(bool) $wpdb->update(...)` colapsa false (error DB) y 0 (no rows
        // matched - hold no estaba frozen, o no existe) en false. El caller
        // (reject_dispute) no sabe si reintentar (error DB) o skip (hold ya
        // released/frozen never). Si el unfreeze fallo por error DB, el
        // hold queda frozen → el cron release_eligible_holds NO lo libera
        // (filtra por status='held') → el vendor queda sin cobrar aunque
        // la disputa fue rechazada a su favor.
        // Fix: capturar $unfrozen + distinguir false (log critical) de 0
        // (log info). Retornar bool con info de trazabilidad.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $unfrozen = $wpdb->update(
            $table,
            [ 'status' => 'held', 'freeze_reason' => null ],
            [ 'order_id' => $order_id, 'status' => 'frozen' ],
            [ '%s', null ],
            [ '%d', '%s' ]
        );

        if ( false === $unfrozen ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical(
                    'HOLD_UNFREEZE_UPDATE_FAILED',
                    sprintf(
                        'Order #%d: UPDATE unfreeze_hold_for_dispute fallo (last_error=%s). Hold sigue frozen - cron no lo liberara. Reconciliacion manual: UPDATE %s SET status=\'held\', freeze_reason=NULL WHERE order_id=%d AND status=\'frozen\'.',
                        $order_id,
                        $wpdb->last_error ?: '(no error)',
                        $table,
                        $order_id
                    ),
                    [
                        'order_id'   => $order_id,
                        'last_error' => $wpdb->last_error,
                    ]
                );
            }
            return false;
        }

        if ( 0 === (int) $unfrozen ) {
            // No rows matched - hold no estaba frozen, o no existe.
            // Log info para trazabilidad.
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::info(
                    'HOLD_UNFREEZE_NO_MATCH',
                    sprintf(
                        'Order #%d: unfreeze_hold_for_dispute afecto 0 filas (hold no estaba frozen, o no existe).',
                        $order_id
                    ),
                    [
                        'order_id'     => $order_id,
                        'rows_affected'=> 0,
                    ]
                );
            }
            return false;
        }

        return true;
    }

    /*
     * ---------------------------------------------------------------------------
     * CP-BUG-2 / CP-BUG-3 / CP-BUG-5 / CP-BUG-6 — Dispute lifecycle
     * ---------------------------------------------------------------------------
     * Implementa el ciclo completo de disputas (reclamaciones del consumidor)
     * con cumplimiento Ley 1480 (Colombia, 5 días hábiles) y PROFECO (México,
     * 10 días naturales — derecho de retracto), más integración con XCover
     * para reclamos de seguro (mercancía dañada/perdida) y notificaciones
     * por email al vendor y al customer.
     *
     * Schema requerido (MIGRATION NEEDED — no incluida en este scope):
     *   CREATE TABLE `{prefix}lt_consumer_disputes` (
     *     `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
     *     `order_id`        BIGINT UNSIGNED NOT NULL,
     *     `customer_id`     BIGINT UNSIGNED NOT NULL,
     *     `reason`          VARCHAR(50)  NOT NULL,  -- damaged|lost|not_as_described|never_arrived|other
     *     `description`     TEXT         NULL,
     *     `evidence`        TEXT         NULL,      -- JSON: URLs/filenames
     *     `status`          VARCHAR(20)  NOT NULL DEFAULT 'filed', -- filed|under_review|approved|rejected|cancelled
     *     `hold_frozen`     TINYINT(1)   NOT NULL DEFAULT 0,
     *     `reviewed_by`     BIGINT UNSIGNED NULL,
     *     `reviewed_at`     DATETIME     NULL,
     *     `resolved_by`     BIGINT UNSIGNED NULL,
     *     `resolved_at`     DATETIME     NULL,
     *     `resolution_note` TEXT         NULL,
     *     `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
     *     PRIMARY KEY (`id`),
     *     KEY `idx_order`   (`order_id`),
     *     KEY `idx_status`  (`status`),
     *     KEY `idx_customer`(`customer_id`)
     *   );
     * ---------------------------------------------------------------------------
     */

    /**
     * CP-BUG-3 FIX: Devuelve la ventana legal de disputa según el país.
     *
     * Colombia (Ley 1480/2011) — 5 días hábiles (default).
     * México (PROFECO, derecho de retracto) — 10 días naturales.
     *
     * @param int $order_id ID del pedido (reservado para futura lógica por categoría).
     * @return int
     */
    public static function get_dispute_window_days( int $order_id = 0 ): int {
        $country = LTMS_Core_Config::get_country();
        if ( $country === 'MX' ) {
            return (int) LTMS_Core_Config::get( 'ltms_profeco_withdrawal_days', 10 );
        }
        return (int) LTMS_Core_Config::get( 'ltms_ley1480_hold_days', 5 );
    }

    /**
     * CP-BUG-2 FIX: Customer presenta una disputa dentro del período de hold.
     *
     * @param int    $order_id    ID del pedido WooCommerce.
     * @param int    $customer_id ID del usuario cliente.
     * @param string $reason      damaged|lost|not_as_described|never_arrived|other.
     * @param string $description Detalle libre-texto del cliente.
     * @param array  $evidence    URLs/paths de evidencia adjunta.
     * @return int|WP_Error ID de la disputa creada, o WP_Error.
     */
    /**
     * DQ-003 (AUDIT-VENDOR-ORDERS-E2E-2026-12-19) P1: congela TODOS los holds
     * activos cuando un pedido PAGADO se cancela. El vendor puede cancelar su
     * propio pedido pagado desde su panel (processing → cancelled); sin este
     * freeze, su hold quedaba 'held', el cron release_eligible_holds lo
     * liberaba y el vendor retiraba la comisión de un pedido cancelado (el
     * dinero del comprador queda en la plataforma sin refund automático —
     * ReDi/bookings/XCover sí reaccionaban a cancelación, el split principal no).
     *
     * Fail-safe mínimo: el freeze impide el retiro; el admin resuelve
     * (refund al comprador + reversión de comisión) con la maquinaria de
     * disputas existente. NO reversa el wallet automáticamente — el refund
     * al comprador es una acción separada del gateway.
     *
     * @param int     $order_id ID del pedido cancelado.
     * @param \WC_Order $order  Pedido (opcional, evita re-lectura).
     * @return void
     */
    public static function freeze_holds_on_cancelled_paid_order( int $order_id, $order = null ): void {
        global $wpdb;

        // Solo pedidos PAGADOS cuyo split ya acreditó al vendor (meta
        // _ltms_vendor_net presente — escrito post-COMMIT por Order_Split).
        // Pedidos cancelados pre-pago no tienen nada que congelar.
        $order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
        if ( ! $order || ! $order->is_paid() ) {
            return;
        }
        $vendor_net = (float) $order->get_meta( '_ltms_vendor_net' );
        if ( $vendor_net <= 0 ) {
            return;
        }

        $frozen = self::freeze_hold_for_dispute( $order_id, 'order_cancelled' );
        if ( $frozen ) {
            LTMS_Core_Logger::critical(
                'HOLDS_FROZEN_ORDER_CANCELLED',
                sprintf(
                    'Pedido #%d CANCELADO estando pagado (vendor_net=%s) — holds congelados para impedir retiro (DQ-003). El admin debe: (1) refundar al comprador, (2) reversar la comisión (disputa o manual), (3) unfreeze si la cancelación se revierte.',
                    $order_id,
                    number_format( $vendor_net, 2 )
                ),
                [ 'order_id' => $order_id, 'vendor_net' => $vendor_net ]
            );
        }
    }

    public static function file_dispute( int $order_id, int $customer_id, string $reason, string $description = '', array $evidence = [], array $options = [] ) {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_consumer_disputes';

        // C-1 FIX: ensure the disputes table exists before any read/write.
        // Previously the CREATE TABLE lived only inside a docblock comment
        // (see "Schema requerido" above) so fresh installs had no table and
        // every file_dispute() call failed with "Table doesn't exist".
        // We use IF NOT EXISTS so this is idempotent and cheap on hot paths.
        $charset_collate = $wpdb->get_charset_collate();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$table}` (
                `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `order_id`        BIGINT UNSIGNED NOT NULL,
                `customer_id`     BIGINT UNSIGNED NOT NULL,
                `reason`          VARCHAR(50)  NOT NULL,
                `description`     TEXT         NULL,
                `evidence`        TEXT         NULL,
                `status`          VARCHAR(20)  NOT NULL DEFAULT 'filed',
                `hold_frozen`     TINYINT(1)   NOT NULL DEFAULT 0,
                `reviewed_by`     BIGINT UNSIGNED NULL,
                `reviewed_at`     DATETIME     NULL,
                `resolved_by`     BIGINT UNSIGNED NULL,
                `resolved_at`     DATETIME     NULL,
                `resolution_note` TEXT         NULL,
                `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_order`   (`order_id`),
                KEY `idx_status`  (`status`),
                KEY `idx_customer`(`customer_id`)
            ) {$charset_collate};"
        );

        // Verificar que el pedido existe.
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'invalid_order', __( 'Order not found', 'ltms' ) );
        }

        // CP5 FIX (v2.8.8): validar que customer_id sea el dueño del pedido.
        // Antes, cualquier usuario podía abrir disputas para pedidos ajenos.
        $order_customer_id = (int) $order->get_customer_id();
        if ( $order_customer_id > 0 && $order_customer_id !== $customer_id ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning(
                    'DISPUTE_UNAUTHORIZED',
                    sprintf(
                        'Disputa rechazada: user #%d intentó disputar order #%d (dueño: #%d)',
                        $customer_id, $order_id, $order_customer_id
                    )
                );
            }
            return new WP_Error( 'unauthorized', __( 'You can only file disputes for your own orders', 'ltms' ) );
        }

        // Idempotencia: no permitir doble disputa activa para el mismo pedido.
        // RE-AUDIT P0 FIX (TOCTOU): wrap SELECT+INSERT in a transaction with
        // SELECT FOR UPDATE to prevent two concurrent file_dispute() calls from
        // both passing the check and both INSERTing → double dispute → double
        // vendor debit (approve_dispute uses dispute_id in idempotency key).
        $wpdb->query( 'START TRANSACTION' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM `{$table}` WHERE order_id = %d AND status IN ('filed','under_review') FOR UPDATE",
            $order_id
        ) );
        if ( $existing ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'dispute_exists', __( 'Dispute already filed for this order', 'ltms' ) );
        }

        // Verificar ventana legal de disputa (CP-BUG-3: country-aware).
        // POST-02/03 FIX (2026-11-27): los eventos de gateway (contracargo del
        // banco / disputa Stripe) pueden llegar FUERA de la ventana legal del
        // consumidor — el plazo de Ley 1480/PROFECO no aplica a una disputa
        // abierta por el procesador. Con $options['skip_window'] === true el
        // check se omite (solo lo usa file_gateway_dispute()).
        $delivered_date = $order->get_meta( '_ltms_delivered_at' );
        if ( $delivered_date && empty( $options['skip_window'] ) ) {
            $window_days = self::get_dispute_window_days( $order_id );
            $days_since  = ( time() - strtotime( $delivered_date ) ) / DAY_IN_SECONDS;
            if ( $days_since > $window_days ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error(
                    'window_expired',
                    sprintf(
                        __( 'Dispute window expired (%d days)', 'ltms' ),
                        $window_days
                    )
                );
            }
        }

        // Congelar el hold para impedir liberación automática mientras se revisa.
        $hold_frozen = self::freeze_hold_for_dispute( $order_id, 'dispute_filed' );

        // Insertar la disputa.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $inserted = $wpdb->insert( $table, [
            'order_id'     => $order_id,
            'customer_id'  => $customer_id,
            'reason'       => sanitize_text_field( $reason ),
            'description'  => sanitize_textarea_field( $description ),
            'evidence'     => wp_json_encode( $evidence ),
            'status'       => 'filed',
            'hold_frozen'  => $hold_frozen ? 1 : 0,
            'created_at'   => current_time( 'mysql', true ),
        ], [ '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s' ] );

        if ( ! $inserted ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'insert_failed', __( 'Could not create dispute record', 'ltms' ) );
        }
        $wpdb->query( 'COMMIT' );

        $dispute_id = (int) $wpdb->insert_id;

        // CP-BUG-5: disparar claim de seguro XCover si la razón aplica y existe póliza.
        self::maybe_trigger_insurance_claim( $dispute_id, $order_id, $reason );

        // Notificar al vendor (y al customer vía hook — ver CP-BUG-6).
        $vendor_id = (int) $order->get_meta( '_ltms_vendor_id' );
        do_action( 'ltms_dispute_filed', $dispute_id, $order_id, $vendor_id, $customer_id );

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'DISPUTE_FILED',
                sprintf( 'Dispute #%d filed for order #%d (customer #%d, reason: %s)', $dispute_id, $order_id, $customer_id, $reason )
            );
        }

        return $dispute_id;
    }

    /**
     * POST-02/03 FIX (2026-11-27): auto-file de disputas originadas por el
     * gateway de pago (contracargo Openpay `chargeback.*`, disputa Stripe
     * `charge.dispute.created`). Decisión de negocio del memo
     * docs/DECISION-MEMO-POST-01-02-03.md: freeze + disputa automática — la
     * resolución final sigue siendo humana (approve/reject existentes).
     *
     * - Bypass de la ventana legal (el plazo del consumidor no aplica a una
     *   disputa abierta por el procesador/banco).
     * - El freeze del hold lo hace file_dispute() internamente.
     * - Idempotencia: file_dispute() rechaza una segunda disputa activa por
     *   pedido ('dispute_exists').
     * - Alerta al admin (email) + order note.
     *
     * @param int    $order_id ID del pedido.
     * @param string $source   'openpay'|'stripe'|... (trazabilidad).
     * @param array  $event    Datos del evento gateway (id, reason, amount).
     * @return int|WP_Error ID de la disputa creada, o error.
     */
    public static function file_gateway_dispute( int $order_id, string $source, array $event = [] ) {
        if ( ! function_exists( 'wc_get_order' ) ) {
            return new \WP_Error( 'wc_missing', __( 'WooCommerce no disponible', 'ltms' ) );
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new \WP_Error( 'invalid_order', __( 'Order not found', 'ltms' ) );
        }

        $customer_id = (int) $order->get_customer_id();
        $gw_id       = sanitize_text_field( (string) ( $event['id'] ?? '' ) );
        $gw_reason   = sanitize_text_field( (string) ( $event['reason'] ?? '' ) );
        $gw_amount   = isset( $event['amount'] ) ? (float) $event['amount'] : 0.0;

        $description = sprintf(
            /* translators: 1: gateway, 2: referencia del evento */
            __( 'Disputa abierta automáticamente por evento del gateway (%1$s). Referencia: %2$s. La resolución sigue el flujo manual existente (approve/reject).', 'ltms' ),
            $source,
            $gw_id ?: '(sin id)'
        );

        $evidence = array_filter(
            [
                'source'         => $source,
                'gateway_event'  => $gw_id,
                'gateway_reason' => $gw_reason,
                'amount'         => $gw_amount,
            ]
        );

        $result = self::file_dispute(
            $order_id,
            $customer_id,
            'chargeback',
            $description,
            $evidence,
            [ 'skip_window' => true ]
        );

        if ( is_wp_error( $result ) ) {
            // 'dispute_exists' no es un fallo del pipeline: ya hay disputa activa.
            if ( 'dispute_exists' !== $result->get_error_code() && class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning(
                    'GATEWAY_DISPUTE_FILE_FAILED',
                    sprintf(
                        'Evento gateway %1$s (%2$s) para pedido #%3$d no generó disputa: %4$s',
                        $source,
                        $gw_id,
                        $order_id,
                        $result->get_error_message()
                    ),
                    [ 'event' => $event ]
                );
            }
            return $result;
        }

        $dispute_id = (int) $result;

        $order->add_order_note(
            sprintf(
                /* translators: 1: gateway, 2: disputa */
                __( 'Contracargo/disputa reportada por %1$s — disputa interna #%2$d creada automáticamente (hold congelado). Requiere resolución manual.', 'ltms' ),
                $source,
                $dispute_id
            )
        );

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::warning(
                'GATEWAY_DISPUTE_AUTOFILED',
                sprintf(
                    'Gateway %1$s evento %2$s: disputa #%3$d auto-creada para pedido #%4$d (hold congelado, resolución manual pendiente).',
                    $source,
                    $gw_id,
                    $dispute_id,
                    $order_id
                ),
                [ 'event' => $event ]
            );
        }

        // POST-03: alerta al admin — el contracargo es una alerta de negocio.
        if ( function_exists( 'wp_mail' ) ) {
            $admin_email = (string) get_option( 'admin_email' );
            if ( $admin_email ) {
                // MAIL-F2 FIX (2026-11-27): email CRÍTICO de cumplimiento — el
                // fallo de envío se registra (patrón v2.9.134 ERROR-AUDIT P1-1):
                // un contracargo sin alerta al admin = disputa sin resolver.
                $sent = wp_mail(
                    $admin_email,
                    sprintf(
                        /* translators: 1: pedido, 2: gateway, 3: disputa */
                        __( 'CONTRACARGO: pedido #%1$s (%2$s) — disputa #%3$d', 'ltms' ),
                        $order_id,
                        $source,
                        $dispute_id
                    ),
                    sprintf(
                        /* translators: 1: pedido, 2: disputa, 3: gateway, 4: motivo */
                        __( 'El gateway %3$s reportó un contracargo para el pedido #%1$s. Se creó la disputa interna #%2$d con el hold congelado. Resuelve en el panel de disputas (approve/reject). Motivo reportado: %4$s', 'ltms' ),
                        $order_id,
                        $dispute_id,
                        $source,
                        $gw_reason ?: '(sin motivo)'
                    )
                );
                if ( ! $sent && class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::critical(
                        'GATEWAY_DISPUTE_EMAIL_FAILED',
                        sprintf(
                            'No se pudo enviar la alerta de contracargo al admin (%s) por la disputa #%d del pedido #%d — resolver manualmente.',
                            $admin_email,
                            $dispute_id,
                            $order_id
                        ),
                        [ 'dispute_id' => $dispute_id, 'order_id' => $order_id, 'source' => $source ]
                    );
                }
            }
        }

        return $dispute_id;
    }

    /**
     * CP-BUG-2 FIX: Admin toma revisión de una disputa (filed → under_review).
     *
     * @param int $dispute_id ID de la disputa.
     * @param int $admin_id   ID del usuario admin.
     * @return bool|WP_Error
     */
    public static function review_dispute( int $dispute_id, int $admin_id ) {
        // RE-AUDIT P1 FIX: no capability check — any authenticated user could
        // transition disputes to 'under_review' if exposed via REST/AJAX.
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'ltms_manage_disputes' ) ) {
            return new \WP_Error( 'unauthorized', __( 'Permisos insuficientes para revisar disputas.', 'ltms' ) );
        }
        global $wpdb;
        $table = $wpdb->prefix . 'lt_consumer_disputes';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $updated = $wpdb->update(
            $table,
            [
                'status'      => 'under_review',
                'reviewed_by' => $admin_id,
                'reviewed_at' => current_time( 'mysql', true ),
            ],
            [ 'id' => $dispute_id, 'status' => 'filed' ],
            [ '%s', '%d', '%s' ],
            [ '%d', '%s' ]
        );

        // CICLO8-P1-CP-014 FIX: el check existente `if ( ! $updated )`
        // cubre false (error DB) y 0 (fila inexistente o ya under_review)
        // correctamente, pero colapsa ambos en un solo WP_Error
        // 'invalid_dispute' sin distinguir el caso en el log. El caller no
        // sabe si reintentar (error DB) o skip (fila ya bajo review).
        // Fix: capturar $updated explicitamente + distinguir false (log
        // critical con last_error) de 0 (log info, no es error) en logs
        // separados. El WP_Error retornado sigue siendo el mismo para no
        // romper el contract del caller (backward compatible).
        if ( false === $updated ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical(
                    'DISPUTE_REVIEW_UPDATE_FAILED',
                    sprintf(
                        'Dispute #%d: UPDATE review_dispute fallo (last_error=%s). Revisar manualmente - reintento posible.',
                        $dispute_id,
                        $wpdb->last_error ?: '(no error)'
                    ),
                    [
                        'dispute_id'   => $dispute_id,
                        'admin_id'     => $admin_id,
                        'last_error'   => $wpdb->last_error,
                    ]
                );
            }
            return new WP_Error( 'invalid_dispute', __( 'Dispute not found or already under review', 'ltms' ) );
        }

        if ( 0 === (int) $updated ) {
            // No rows matched - dispute no existe, o ya esta under_review
            // (resolucion concurrente). Log info para trazabilidad.
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::info(
                    'DISPUTE_REVIEW_NO_MATCH',
                    sprintf(
                        'Dispute #%d: review_dispute afecto 0 filas (dispute no existe, o ya esta under_review - resolucion concurrente?).',
                        $dispute_id
                    ),
                    [
                        'dispute_id'    => $dispute_id,
                        'admin_id'      => $admin_id,
                        'rows_affected' => 0,
                    ]
                );
            }
            return new WP_Error( 'invalid_dispute', __( 'Dispute not found or already under review', 'ltms' ) );
        }

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'DISPUTE_REVIEW',
                sprintf( 'Dispute #%d under review by admin #%d', $dispute_id, $admin_id )
            );
        }

        return true;
    }

    /**
     * CP-BUG-2 FIX: Admin aprueba la disputa (gana el cliente — refund + debit vendor).
     *
     * Secuencia: debitar wallet del vendor → crear WC refund → disparar hook para
     * reversión de comisión (escuchado por el motor de comisiones).
     *
     * @param int    $dispute_id       ID de la disputa.
     * @param int    $admin_id         ID del admin que resuelve.
     * @param string $resolution_note  Nota interna de la resolución.
     * @return bool|WP_Error
     */
    public static function approve_dispute( int $dispute_id, int $admin_id, string $resolution_note = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_consumer_disputes';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $dispute = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM `{$table}` WHERE id = %d AND status = 'under_review'",
            $dispute_id
        ) );
        if ( ! $dispute ) {
            return new WP_Error( 'invalid_dispute', __( 'Dispute not found or not under review', 'ltms' ) );
        }

        // RE-AUDIT P1 FIX: mark as 'approved' AFTER money movement, not before.
        // Previously, status was flipped to 'approved' first — if wc_get_order()
        // failed or any subsequent step threw, the dispute was stuck in 'approved'
        // with no refund, no debit, no rollback. Now: flip status AFTER all money
        // operations complete successfully.
        $order_id = (int) $dispute->order_id;
        $order    = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'invalid_order', __( 'Order not found', 'ltms' ) );
        }

        $vendor_id      = (int) $order->get_meta( '_ltms_vendor_id' );
        $refund_amount  = (float) $order->get_total();

        // CP4 FIX (v2.8.8) CRÍTICO: el vendor solo recibió vendor_net (gross - platform_fee
        // - withholding), NO el order_total. Debitar order_total al vendor significa que
        // pierde $15+ más de lo que recibió (la comisión de la plataforma + retenciones
        // nunca llegaron a su wallet).
        //
        // Estrategia correcta:
        //   - Customer recibe: refund_amount (order_total) via wc_create_refund.
        //   - Vendor debit: vendor_net (lo que realmente recibió en su wallet).
        //   - Plataforma absorbe: platform_fee + withholding (reversión de comisión).
        //
        // vendor_net se guarda en order meta _ltms_vendor_net por Order_Split.
        //
        // FU4 FIX (v2.9.1) CRÍTICO: soporte multi-vendor. Si el pedido tiene
        // _ltms_vendor_split_breakdown, debitar a CADA vendor su vendor_net
        // individual. Antes, solo se debitaba al primer vendor (_ltms_vendor_id),
        // dejando a los demás vendors con saldo indebido.
        $vendor_net = (float) $order->get_meta( '_ltms_vendor_net' );
        if ( $vendor_net <= 0 ) {
            // RE-AUDIT P1 FIX: legacy fallback used full order_total → vendor
            // debited order_total but only received vendor_net (< order_total).
            // Vendor loses platform_fee + withholding more than they earned.
            // Now: cap at 80% of order_total as conservative estimate (typical
            // platform_fee is 10-20%), log critical for manual review.
            $vendor_net = $refund_amount * 0.80;
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical(
                    'DISPUTE_LEGACY_NO_VENDOR_NET',
                    sprintf( 'Dispute #%d order #%d: no _ltms_vendor_net meta. Using 80%% fallback ($%.2f of $%.2f). Manual review required.', $dispute_id, $order_id, $vendor_net, $refund_amount ),
                    [ 'dispute_id' => $dispute_id, 'order_id' => $order_id, 'fallback_net' => $vendor_net, 'order_total' => $refund_amount ]
                );
            }
        }

        // FU4: construir lista de vendors a debitar con sus montos individuales.
        $split_breakdown = $order->get_meta( '_ltms_vendor_split_breakdown' );
        $vendors_to_debit = [];

        if ( is_array( $split_breakdown ) && ! empty( $split_breakdown ) ) {
            // Multi-vendor: debitar cada vendor su vendor_net.
            foreach ( $split_breakdown as $vid => $data ) {
                $vid = (int) $vid;
                $v_net = (float) ( $data['vendor_net'] ?? 0 );
                if ( $vid > 0 && $v_net > 0 ) {
                    $vendors_to_debit[] = [
                        'vendor_id'  => $vid,
                        'vendor_net' => $v_net,
                    ];
                }
            }
        } elseif ( $vendor_id > 0 && $vendor_net > 0 ) {
            // Single-vendor (o legacy sin breakdown).
            $vendors_to_debit[] = [
                'vendor_id'  => $vendor_id,
                'vendor_net' => $vendor_net,
            ];
        }

        // Debitar a cada vendor su vendor_net.
        // CP4: idempotency key por (dispute_id, vendor_id) para prevenir doble débito.
        $total_debited      = 0.0;
        $debited_vendor_ids = []; // POST-01 FIX (2026-11-27): vendors debitados OK (marcador anti-doble-débito del listener de refund).
        foreach ( $vendors_to_debit as $vtd ) {
            $v_id   = (int) $vtd['vendor_id'];
            $v_net  = (float) $vtd['vendor_net'];

            if ( $v_id && class_exists( 'LTMS_Business_Wallet' ) ) {
                try {
                    $debit_idem_key = sprintf( 'cp_dispute_debit_d%d_v%d', $dispute_id, $v_id );
                    // DQ-001 (AUDIT-DISPUTAS-E2E-2026-12-19): débito en la MONEDA DEL
                    // PEDIDO (OS-BUG-2 acreditó la wallet en order currency) — antes
                    // pasaba '' (config currency) y en pedidos multi-moneda debitaba
                    // la wallet equivocada (o fallaba por currency mismatch).
                    LTMS_Business_Wallet::debit(
                        $v_id,
                        $v_net,
                        sprintf( 'Dispute #%d approved — refund to customer (vendor net)', $dispute_id ),
                        [
                            'type'           => 'dispute_refund',
                            'order_id'       => $order_id,
                            'dispute_id'     => $dispute_id,
                            'order_total'    => $refund_amount,
                            'vendor_net'     => $v_net,
                            'platform_loss'  => 0, // Calculado abajo como agregado.
                        ],
                        $order_id,
                        (string) $order->get_currency(),
                        $debit_idem_key
                    );
                    $total_debited += $v_net;
                    $debited_vendor_ids[] = $v_id;
                } catch ( \Throwable $e ) {
                    // DQ-002 (AUDIT-DISPUTAS-E2E-2026-12-19): si el débito falló por
                    // saldo insuficiente (vendor ya retiró — balance 0/negativo),
                    // reintentar como CLAWBACK con saldo negativo (misma decisión de
                    // negocio POST-01 que ya aplica RefundReversal y los payouts).
                    // Antes: la plataforma absorbía el 100% de la pérdida con solo un
                    // log — el memo POST-01 dice "saldo negativo para clawback".
                    // El mismo idempotency key es seguro: el primer intento falló y NO
                    // creó tx. Si el clawback también falla (floor de config, wallet
                    // frozen), la plataforma absorbe y queda el crítico para manual.
                    $clawback_ok = false;
                    try {
                        LTMS_Business_Wallet::debit_clawback(
                            $v_id,
                            $v_net,
                            sprintf( 'Dispute #%d approved — clawback (vendor ya retiró)', $dispute_id ),
                            [
                                'type'           => 'dispute_refund',
                                'order_id'       => $order_id,
                                'dispute_id'     => $dispute_id,
                                'order_total'    => $refund_amount,
                                'vendor_net'     => $v_net,
                            ],
                            $order_id,
                            (string) $order->get_currency(),
                            sprintf( 'cp_dispute_debit_d%d_v%d', $dispute_id, $v_id )
                        );
                        $total_debited += $v_net;
                        $debited_vendor_ids[] = $v_id;
                        $clawback_ok = true;
                        if ( class_exists( 'LTMS_Core_Logger' ) ) {
                            LTMS_Core_Logger::warning(
                                'DISPUTE_DEBIT_CLAWBACK',
                                sprintf( 'Dispute #%d vendor #%d: débito directo falló (%s) — aplicado como clawback con saldo negativo (POST-01).', $dispute_id, $v_id, $e->getMessage() ),
                                [ 'dispute_id' => $dispute_id, 'vendor_id' => $v_id, 'amount' => $v_net ]
                            );
                        }
                    } catch ( \Throwable $e2 ) {
                        if ( class_exists( 'LTMS_Core_Logger' ) ) {
                            // RE-AUDIT P0 FIX: upgrade from error → critical. Previously the
                            // exception was swallowed — customer gets refunded, vendor is NOT
                            // debited, platform absorbs the full vendor_net as a loss with
                            // only a log entry. Now: log as critical so monitoring alerts fire.
                            LTMS_Core_Logger::critical(
                                'DISPUTE_DEBIT_FAILED',
                                sprintf( 'Dispute #%d: vendor #%d wallet debit FAILED (%s) y clawback también (%s). Platform covers $%.2f. Manual reconciliation required.', $dispute_id, $v_id, $e->getMessage(), $e2->getMessage(), $v_net ),
                                [ 'dispute_id' => $dispute_id, 'vendor_id' => $v_id, 'amount' => $v_net, 'error' => $e->getMessage(), 'clawback_error' => $e2->getMessage() ]
                            );
                        }
                    }
                    unset( $clawback_ok );
                    // Continue to refund the customer — they shouldn't suffer for
                    // a platform-side wallet issue. The debit failure is logged as
                    // critical for manual reconciliation.
                }
            }
        }

        // CP4: log de la pérdida de la plataforma (platform_fee + withholding absorbidos).
        // FU4: platform_loss = order_total - sum(vendor_nets debited).
        $platform_loss = round( $refund_amount - $total_debited, 2 );
        if ( $platform_loss > 0 && class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::warning(
                'DISPUTE_PLATFORM_LOSS',
                sprintf(
                    'Dispute #%d: plataforma absorbe $%.2f (commission + withholding) — order_total=$%.2f, vendors_debited=$%.2f (%d vendors)',
                    $dispute_id, $platform_loss, $refund_amount, $total_debited, count( $vendors_to_debit )
                )
            );
        }

        // POST-01 FIX (2026-11-27): marcar los vendors YA debitados ANTES de crear
        // el refund WC — wc_create_refund dispara woocommerce_order_refunded y el
        // listener LTMS_Business_Refund_Reversal revierte wallet por su cuenta;
        // sin este marcador haría un DOBLE débito del vendor_net. El listener
        // salta la operación wallet para estos vendors pero SÍ revierte sus filas
        // de comisión en lt_commissions (antes nadie las revertía).
        // Si algún débito falló (DISPUTE_DEBIT_FAILED), ese vendor NO va en el
        // marcador → el listener intentará su reversión (cancel-hold o clawback),
        // que es exactamente el fallback correcto.
        if ( ! empty( $debited_vendor_ids ) ) {
            $order->update_meta_data( '_ltms_dispute_debited_vendors', implode( ',', array_unique( $debited_vendor_ids ) ) );
            $order->save_meta_data();
        }

        // Crear WooCommerce refund (devuelve el dinero al medio de pago del cliente).
        // RE-AUDIT P0 FIX: check return value of wc_create_refund. Previously the
        // return was discarded — if the refund failed (gateway error, order already
        // refunded), the dispute was marked 'approved', vendor was debited, but
        // the customer received no refund.
        if ( function_exists( 'wc_create_refund' ) ) {
            $refund = wc_create_refund( [
                'order_id' => $order_id,
                'amount'   => $refund_amount,
                'reason'   => sprintf( 'Dispute #%d approved', $dispute_id ),
            ] );
            if ( is_wp_error( $refund ) ) {
                // Refund failed — log critical and return error so admin can retry.
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::critical(
                        'DISPUTE_REFUND_FAILED',
                        sprintf( 'Dispute #%d: wc_create_refund failed for order #%d: %s', $dispute_id, $order_id, $refund->get_error_message() ),
                        [ 'dispute_id' => $dispute_id, 'order_id' => $order_id, 'amount' => $refund_amount ]
                    );
                }
                return new \WP_Error( 'refund_failed', sprintf( __( 'El reembolso al cliente falló: %s', 'ltms' ), $refund->get_error_message() ) );
            }
        }

        // Reversión de comisión + liberación del hold frozen lo escuchan otros motores.
        // RE-AUDIT P1 FIX: do_action passed only $vendor_id (first vendor) →
        // listeners (insurance, notifications, commission reversal) only reacted
        // for vendor_1. Vendors 2..N were silently skipped. Now: pass the full
        // $vendors_to_debit array so listeners can react for ALL affected vendors.
        do_action( 'ltms_dispute_approved', $dispute_id, $order_id, $vendor_id, $vendors_to_debit );

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'DISPUTE_APPROVED',
                sprintf( 'Dispute #%d approved — refund $%.2f to customer, debit vendor #%d', $dispute_id, $refund_amount, $vendor_id )
            );
        }

        // RE-AUDIT P1 FIX: NOW flip the status to 'approved' — after all money
        // operations succeeded. If we reach this point, refund + debit are done.
        $resolved = $wpdb->update(
            $table,
            [
                'status'          => 'approved',
                'resolved_by'     => $admin_id,
                'resolved_at'     => current_time( 'mysql', true ),
                'resolution_note' => sanitize_textarea_field( $resolution_note ),
            ],
            [ 'id' => $dispute_id, 'status' => 'under_review' ],
            [ '%s', '%d', '%s', '%s' ],
            [ '%d', '%s' ]
        );
        if ( ! $resolved ) {
            // Concurrent resolution — money already moved, just log.
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning(
                    'DISPUTE_APPROVE_CONCURRENT',
                    sprintf( 'Dispute #%d: status flip failed (concurrent resolution?) — money already moved.', $dispute_id )
                );
            }
        }

        return true;
    }

    /**
     * CP-BUG-2 FIX: Admin rechaza la disputa (gana el vendor — libera el hold).
     *
     * @param int    $dispute_id       ID de la disputa.
     * @param int    $admin_id         ID del admin que resuelve.
     * @param string $resolution_note  Nota interna de la resolución.
     * @return bool|WP_Error
     */
    public static function reject_dispute( int $dispute_id, int $admin_id, string $resolution_note = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_consumer_disputes';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $dispute = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM `{$table}` WHERE id = %d AND status = 'under_review'",
            $dispute_id
        ) );
        if ( ! $dispute ) {
            return new WP_Error( 'invalid_dispute', __( 'Dispute not found or not under review', 'ltms' ) );
        }

        // Marcar resuelta PRIMERO (atomic).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $resolved = $wpdb->update(
            $table,
            [
                'status'          => 'rejected',
                'resolved_by'     => $admin_id,
                'resolved_at'     => current_time( 'mysql', true ),
                'resolution_note' => sanitize_textarea_field( $resolution_note ),
            ],
            [ 'id' => $dispute_id, 'status' => 'under_review' ],
            [ '%s', '%d', '%s', '%s' ],
            [ '%d', '%s' ]
        );
        if ( ! $resolved ) {
            return new WP_Error( 'invalid_dispute', __( 'Dispute could not be rejected (concurrent resolution?)', 'ltms' ) );
        }

        $order_id = (int) $dispute->order_id;

        // P2 FIX: directly unfreeze the hold instead of relying solely on a
        // listener. If no listener is registered, the hold stays frozen forever.
        // Now: unfreeze immediately AND fire the action for listeners.
        $unfrozen = self::unfreeze_hold_for_dispute( $order_id );
        if ( ! $unfrozen && class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::warning(
                'DISPUTE_REJECT_UNFREEZE_FAILED',
                sprintf( 'Dispute #%d: could not unfreeze hold for order #%d — may need manual unfreeze.', $dispute_id, $order_id )
            );
        }
        do_action( 'ltms_dispute_rejected', $dispute_id, $order_id );

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'DISPUTE_REJECTED',
                sprintf( 'Dispute #%d rejected — hold released to vendor', $dispute_id )
            );
        }

        return true;
    }

    /**
     * CP-BUG-5 FIX: Dispara un claim de seguro XCover para mercancía dañada/perdida.
     *
     * Solo actúa si el motivo es 'damaged' o 'lost' y si el pedido tiene una
     * póliza XCover asociada (meta `_ltms_xcover_policy_id`). El claim real lo
     * procesa un listener registrado en el action `ltms_xcover_file_claim` (ver
     * class-ltms-xcover-policy-listener.php). Si no hay póliza, no hace nada.
     *
     * @param int    $dispute_id ID de la disputa recién creada.
     * @param int    $order_id   ID del pedido.
     * @param string $reason     Razón de la disputa.
     * @return void
     */
    public static function maybe_trigger_insurance_claim( int $dispute_id, int $order_id, string $reason ): void {
        if ( $reason !== 'damaged' && $reason !== 'lost' ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $policy_id = $order->get_meta( '_ltms_xcover_policy_id' );
        if ( ! $policy_id ) {
            // No hay póliza XCover para este pedido — nothing to do.
            return;
        }

        /**
         * Dispara el claim de seguro. Lo escucha el XCover policy listener, que
         * invoca LTMS_Api_XCover::create_claim() con idempotencia.
         *
         * @param string $policy_id  ID de la póliza XCover.
         * @param int    $dispute_id ID de la disputa.
         * @param int    $order_id   ID del pedido.
         * @param string $reason     damaged|lost.
         */
        do_action( 'ltms_xcover_file_claim', $policy_id, $dispute_id, $order_id, $reason );

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'INSURANCE_CLAIM_TRIGGERED',
                sprintf( 'XCover claim triggered for dispute #%d, policy #%s', $dispute_id, $policy_id )
            );
        }
    }

    /**
     * CP-BUG-6 FIX: Envía notificaciones por email al vendor y al customer
     * en cada evento del lifecycle de disputa.
     *
     * NOTE: Esta es una implementación mínima (asunto + cuerpo plano). Un listener
     * de notificaciones más sofisticado (con templates HTML, preferencias de usuario,
     * internacionalización) debería registrarse en los mismos actions y reemplazar
     * este método vía __return_false en `ltms_dispute_filed` / `ltms_dispute_approved`
     * / `ltms_dispute_rejected` si se desea customizar.
     *
     * @param int    $dispute_id ID de la disputa.
     * @param int    $order_id   ID del pedido.
     * @param string $event      filed|approved|rejected.
     * @return void
     */
    public static function send_dispute_notifications( int $dispute_id, int $order_id, string $event ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $vendor_id   = (int) $order->get_meta( '_ltms_vendor_id' );
        $customer_id = (int) $order->get_customer_id();

        // Notificar al vendor.
        if ( $vendor_id ) {
            $vendor_user = get_userdata( $vendor_id );
            $vendor_email = $vendor_user ? $vendor_user->user_email : '';
            if ( $vendor_email ) {
                wp_mail(
                    $vendor_email,
                    sprintf( '[%s] Dispute #%d %s', get_bloginfo( 'name' ), $dispute_id, $event ),
                    sprintf( "Order #%d — dispute #%d has been %s.\n\nReview the full details in your vendor dashboard.\n", $order_id, $dispute_id, $event )
                );
            }
        }

        // Notificar al customer.
        if ( $customer_id ) {
            $customer_user = get_userdata( $customer_id );
            $customer_email = $customer_user ? $customer_user->user_email : '';
            if ( $customer_email ) {
                wp_mail(
                    $customer_email,
                    sprintf( '[%s] Your dispute #%d %s', get_bloginfo( 'name' ), $dispute_id, $event ),
                    sprintf( "Order #%d — your dispute #%d has been %s.\n\nIf you have questions, reply to this email.\n", $order_id, $dispute_id, $event )
                );
            }
        }
    }

    /**
     * CP-BUG-6 FIX: Hook wrapper — adapta el action `ltms_dispute_filed`
     * (4 args) a `send_dispute_notifications` (3 args).
     *
     * @param int $dispute_id  ID de la disputa.
     * @param int $order_id    ID del pedido.
     * @param int $vendor_id   ID del vendor (no usado aquí, pasado por el action).
     * @param int $customer_id ID del customer (no usado aquí).
     * @return void
     */
    public static function on_dispute_filed( int $dispute_id, int $order_id, int $vendor_id = 0, int $customer_id = 0 ): void {
        self::send_dispute_notifications( $dispute_id, $order_id, 'filed' );
    }

    /**
     * CP-BUG-6 FIX: Hook wrapper — adapta el action `ltms_dispute_approved`
     * (3 args) a `send_dispute_notifications` (3 args).
     *
     * @param int $dispute_id ID de la disputa.
     * @param int $order_id   ID del pedido.
     * @param int $vendor_id  ID del vendor (no usado aquí).
     * @return void
     */
    public static function on_dispute_approved( int $dispute_id, int $order_id, int $vendor_id = 0 ): void {
        self::send_dispute_notifications( $dispute_id, $order_id, 'approved' );
    }

    /**
     * CP-BUG-6 FIX: Hook wrapper — adapta el action `ltms_dispute_rejected`
     * (2 args) a `send_dispute_notifications` (3 args).
     *
     * @param int $dispute_id ID de la disputa.
     * @param int $order_id   ID del pedido.
     * @return void
     */
    public static function on_dispute_rejected( int $dispute_id, int $order_id ): void {
        self::send_dispute_notifications( $dispute_id, $order_id, 'rejected' );
    }
}
