<?php
/**
 * LTMS Payout Scheduler - Procesador de Solicitudes de Retiro
 *
 * Gestiona el ciclo completo de retiros:
 * 1. Recepción y validación de solicitudes
 * 2. Cola de aprobación (admin o automática según reglas)
 * 3. Procesamiento del pago vía gateway (Openpay disbursement)
 * 4. Actualización de estados y notificaciones
 * 5. Generación de comprobante de retiro
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 * @version    1.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Payout_Scheduler
 */
final class LTMS_Payout_Scheduler {

    use LTMS_Logger_Aware;

    /** Monto mínimo de retiro en COP. */
    const MIN_PAYOUT_COP = 50000; // $50.000 COP

    /** Monto mínimo de retiro en MXN. */
    const MIN_PAYOUT_MXN = 500; // $500 MXN

    /** Máximo de retiros pendientes simultáneos por vendedor. */
    const MAX_PENDING_PER_VENDOR = 3;

    /**
     * Registra los hooks de WP Cron para el procesamiento de retiros.
     *
     * B8 FIX (v2.8.5): no programar el cron redundante `ltms_approve_payout_cron`.
     * Solo `ltms_process_payouts` es necesario (las 2am). El cron de las 6am
     * sigue registrado como hook para compatibilidad, pero no se programa de nuevo.
     * Si ya estaba programado de una versión anterior, se desprograma.
     *
     * @return void
     */
    public static function init(): void {
        add_action( 'ltms_process_payouts', [ __CLASS__, 'process_pending_payouts' ] );
        add_action( 'ltms_approve_payout_cron', [ __CLASS__, 'auto_approve_eligible' ] );

        // M-118: Registrar schedule principal si no existe.
        if ( ! wp_next_scheduled( 'ltms_process_payouts' ) ) {
            wp_schedule_event( strtotime( 'tomorrow 02:00:00' ), 'daily', 'ltms_process_payouts' );
        }

        // B8 FIX: desprogramar el cron redundante si estaba programado de antes.
        $legacy_cron_ts = wp_next_scheduled( 'ltms_approve_payout_cron' );
        if ( $legacy_cron_ts ) {
            wp_unschedule_event( $legacy_cron_ts, 'ltms_approve_payout_cron' );
            LTMS_Core_Logger::info(
                'PAYOUT_CRON_CLEANUP',
                'Cron redundante ltms_approve_payout_cron desprogramado (B8 fix).'
            );
        }
    }

    /**
     * Crea una solicitud de retiro para un vendedor.
     *
     * @param int    $vendor_id       ID del vendedor.
     * @param float  $amount          Monto a retirar.
     * @param string $bank_account_id ID de la cuenta bancaria registrada.
     * @param string $method          Método de pago: 'bank_transfer', 'openpay', 'nequi'.
     * @param string $request_id      ID único del intento HTTP para deduplicar reenvíos.
     * @return array{success: bool, message: string, payout_id: int}
     */
    public static function create_request( int $vendor_id, float $amount, string $bank_account_id, string $method = 'bank_transfer', string $request_id = '' ): array {
        global $wpdb;
        $table          = $wpdb->prefix . 'lt_payout_requests';
        $request_id     = substr( sanitize_text_field( $request_id ), 0, 100 );
        $external_ref   = $request_id !== '' ? $vendor_id . ':' . $request_id : '';
        // MONEY-E2E-PAYOUT-PRECISION-001: una sola escala antes de hold/INSERT.
        $amount         = round( $amount, 2 );

        // DR2-REVIEW-P1-08: deduplicar ANTES de balance/KYC. Si el primer request
        // consumió todo el disponible, el replay debe devolver la fila existente.
        if ( $external_ref !== '' ) {
            $existing = self::find_request_by_external_ref( $vendor_id, $external_ref );
            if ( $existing ) {
                if ( ! self::request_payload_matches( $existing, $amount, $bank_account_id, $method ) ) {
                    return [ 'success' => false, 'message' => __( 'Este request_id ya fue utilizado con otros datos de retiro.', 'ltms' ), 'payout_id' => 0 ];
                }
                return [
                    'success'   => true,
                    'message'   => __( 'Esta solicitud ya estaba registrada; no se duplicó el retiro.', 'ltms' ),
                    'payout_id' => (int) $existing['id'],
                ];
            }
        }

        // Validar monto mínimo
        $min = self::get_minimum_payout_amount();
        if ( $amount < $min ) {
            return [
                'success' => false,
                'message' => sprintf(
                    /* translators: %s: monto mínimo formateado */
                    __( 'El monto mínimo de retiro es %s', 'ltms' ),
                    LTMS_Utils::format_money( $min )
                ),
                'payout_id' => 0,
            ];
        }

        // Verificar balance disponible.
        // FASE1-REAUDIT P0 REGRESSION FIX: the v2.9.115 P0-1 "fix" changed this to
        // `$available = max(0, $balance - $held)` — but `hold()` ALREADY subtracts
        // from `balance` and adds to `balance_pending` atomically. So `balance` IS
        // the free balance. Subtracting `held` again double-subtracts, blocking ALL
        // legitimate payouts after any hold. Example:
        //   balance=1000, hold(600) → balance=400, balance_pending=600.
        //   Old "fix": available = max(0, 400-600) = 0 → rejects payout of 200. WRONG.
        //   Correct: available = 400 → payout of 200 succeeds.
        // The double-spend that P0-1 tried to prevent is already blocked by the
        // balance check inside `hold()`'s transaction (wallet.php:494,503) which
        // catches insufficient balance atomically.
        $wallet    = LTMS_Business_Wallet::get_or_create( $vendor_id );
        $balance   = (float) $wallet['balance'];
        $held      = (float) ( $wallet['balance_pending'] ?? 0 );
        $available = $balance; // balance is already the free balance after hold().

        if ( $amount > $available ) {
            return [
                'success'   => false,
                'message'   => $held > 0
                    ? sprintf( __( 'Saldo disponible insuficiente. Tienes %s retenidos por retiros pendientes. Disponible: %s.', 'ltms' ), LTMS_Utils::format_money( $held ), LTMS_Utils::format_money( $available ) )
                    : __( 'Saldo insuficiente para realizar este retiro.', 'ltms' ),
                'payout_id' => 0,
            ];
        }

        // Verificar que no tenga demasiados retiros pendientes
        // v2.9.115 PAYOUT-AUDIT P1-3 FIX: include 'processing' status in the count.
        // Before, a vendor with 3 'pending' + 1 'processing' could create a 4th request,
        // bypassing the MAX_PENDING_PER_VENDOR limit.
        if ( self::get_pending_count( $vendor_id ) >= self::MAX_PENDING_PER_VENDOR ) {
            return [
                'success'   => false,
                'message'   => __( 'Tienes el máximo de solicitudes de retiro pendientes. Espera a que sean procesadas.', 'ltms' ),
                'payout_id' => 0,
            ];
        }

        // Verificar KYC aprobado
        if ( ! self::vendor_has_approved_kyc( $vendor_id ) ) {
            LTMS_Core_Logger::security(
                'PAYOUT_REQUEST_BLOCKED_NO_KYC',
                sprintf( 'Vendor #%d intentó solicitar retiro sin KYC aprobado.', $vendor_id ),
                [ 'vendor_id' => $vendor_id, 'amount' => $amount, 'method' => $method ]
            );
            return [
                'success'   => false,
                'message'   => __( 'Debes completar la verificación KYC para solicitar retiros.', 'ltms' ),
                'payout_id' => 0,
            ];
        }

        // v2.9.115 PAYOUT-AUDIT P1-9 FIX: check if wallet is frozen.
        // Before, a vendor with a frozen wallet (e.g., under fraud investigation)
        // could still request payouts, which would then be approved by an admin
        // who didn't notice the freeze flag.
        if ( ! empty( $wallet['is_frozen'] ) ) {
            LTMS_Core_Logger::security(
                'PAYOUT_REQUEST_BLOCKED_FROZEN',
                sprintf( 'Vendor #%d intentó solicitar retiro con billetera congelada: %s', $vendor_id, $wallet['freeze_reason'] ?? '(sin motivo)' ),
                [ 'vendor_id' => $vendor_id, 'amount' => $amount, 'freeze_reason' => $wallet['freeze_reason'] ?? '' ]
            );
            return [
                'success'   => false,
                'message'   => __( 'Tu billetera está temporalmente congelada. Contacta a soporte para más información.', 'ltms' ),
                'payout_id' => 0,
            ];
        }

        // v2.9.115 PAYOUT-AUDIT P1-7 FIX: apply ltms_payout_pre_create filter.
        // Before, listeners (fraud detection, sanctions screening at request time)
        // had no way to block payout creation — only approval. A vendor on a sanctions
        // list could create a payout that would sit 'pending' until manual review.
        $allow = (bool) apply_filters( 'ltms_payout_pre_create', true, $vendor_id, $amount, $method );
        if ( ! $allow ) {
            LTMS_Core_Logger::security(
                'PAYOUT_REQUEST_BLOCKED_BY_FILTER',
                sprintf( 'Vendor #%d: creación de retiro bloqueada por filter ltms_payout_pre_create.', $vendor_id ),
                [ 'vendor_id' => $vendor_id, 'amount' => $amount, 'method' => $method ]
            );
            return [
                'success'   => false,
                'message'   => __( 'Solicitud bloqueada por política de cumplimiento. Contacta a soporte.', 'ltms' ),
                'payout_id' => 0,
            ];
        }

        // v2.9.63 DEEP-AUDIT-002 P1-6: Validar que el bank_account_id pertenece al vendor.
        // Antes se aceptaba cualquier valor — un vendor podía especificar la cuenta
        // de otro vendor. Ahora verificamos que los últimos 4 dígitos coincidan
        // con la cuenta guardada en user_meta.
        // v2.9.64: Envolver en try/catch — si no hay cuenta guardada o no se puede
        // desencriptar, NO bloquear el payout (fail-open para no romper flujo existente).
        try {
            $saved_bank_acc = get_user_meta( $vendor_id, 'ltms_bank_account_number', true );
            if ( ! empty( $saved_bank_acc ) ) {
                // Desencriptar si está cifrado.
                if ( class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'decrypt' ) ) {
                    $decrypted = LTMS_Core_Security::decrypt( $saved_bank_acc );
                    if ( $decrypted !== false && $decrypted !== '' ) {
                        $saved_bank_acc = $decrypted;
                    }
                }
                $saved_last4 = substr( preg_replace( '/\D/', '', $saved_bank_acc ), -4 );
                $input_last4 = substr( preg_replace( '/\D/', '', $bank_account_id ), -4 );
                // Solo bloquear si AMBOS last4 están presentes y NO coinciden.
                // Si no podemos obtener last4 (cuenta no numérica, desencriptación falló, etc.),
                // no bloquear — el KYC ya validó la cuenta.
                if ( strlen( $saved_last4 ) === 4 && strlen( $input_last4 ) === 4 && $saved_last4 !== $input_last4 ) {
                    if ( class_exists( 'LTMS_Core_Logger' ) ) {
                        LTMS_Core_Logger::security(
                            'PAYOUT_BANK_MISMATCH',
                            sprintf( 'Vendor #%d intentó retirar a cuenta que no coincide con su cuenta registrada', $vendor_id )
                        );
                    }
                    return [
                        'success'   => false,
                        'message'   => __( 'La cuenta bancaria no coincide con tu cuenta registrada.', 'ltms' ),
                        'payout_id' => 0,
                    ];
                }
            }
        } catch ( \Throwable $e ) {
            // Si la validación falla por cualquier motivo, loguear pero NO bloquear payout.
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning(
                    'PAYOUT_BANK_VALIDATION_ERROR',
                    sprintf( 'Vendor #%d — error validando cuenta: %s', $vendor_id, $e->getMessage() )
                );
            }
        }

        // PAY-FEE-01 FIX (2026-11-27): calcular fee/net ANTES del hold y rechazar
        // si el fee consume (o supera) el monto — execute_payout_payment() hace
        // `$amount = net_amount ?: amount`, así que un net_amount = 0 (fee mal
        // configurado ≥ monto) desembolsaba el MONTO COMPLETO (la plataforma
        // absorbía el fee y pagaba de más). Validación pre-hold: sin fondos
        // retenidos que revertir.
        $payout_fee = self::calculate_payout_fee( $amount, $method );
        $net_amount = round( $amount - $payout_fee, 2 );
        if ( $net_amount <= 0 ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning(
                    'PAYOUT_FEE_EXCEEDS_AMOUNT',
                    sprintf(
                        'Vendor #%d: retiro de %s con fee de %s (%s) deja net_amount <= 0 — solicitud rechazada.',
                        $vendor_id,
                        LTMS_Utils::format_money( $amount ),
                        LTMS_Utils::format_money( $payout_fee ),
                        $method
                    )
                );
            }
            return [
                'success'   => false,
                'message'   => __( 'El costo de procesamiento de este método supera el monto del retiro. Aumenta el monto o elige otro método.', 'ltms' ),
                'payout_id' => 0,
            ];
        }

        // DR2-P1-01: el request_id estabiliza reintentos HTTP. El lock cubre
        // segundo lookup + hold + insert para serializar submits concurrentes.
        $create_lock_name = '';
        if ( $request_id !== '' ) {
            $create_lock_name = 'ltms_payout_create_' . md5( $external_ref );
            $locked = $wpdb->get_var(
                $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $create_lock_name )
            );
            if ( (int) $locked !== 1 ) {
                return [ 'success' => false, 'message' => __( 'Ya estamos procesando esta solicitud. Espera unos segundos e intenta de nuevo.', 'ltms' ), 'payout_id' => 0 ];
            }

            $existing = self::find_request_by_external_ref( $vendor_id, $external_ref );
            if ( $existing ) {
                self::release_named_lock( $create_lock_name );
                if ( ! self::request_payload_matches( $existing, $amount, $bank_account_id, $method ) ) {
                    return [ 'success' => false, 'message' => __( 'Este request_id ya fue utilizado con otros datos de retiro.', 'ltms' ), 'payout_id' => 0 ];
                }
                return [
                    'success'   => true,
                    'message'   => __( 'Esta solicitud ya estaba registrada; no se duplicó el retiro.', 'ltms' ),
                    'payout_id' => (int) $existing['id'],
                ];
            }
        }

        // DR2-REVIEW-P1-04: hold + payout INSERT comparten una sola transacción.
        // Ya no existe compensación independiente que pueda duplicar saldo.
        $payout_id = 0;
        try {
            LTMS_Business_Wallet::prepare_transaction();
            $started = $wpdb->query( 'START TRANSACTION' );
            if ( $started === false ) {
                throw new \RuntimeException( 'PAYOUT_CREATE_START_FAILED: ' . $wpdb->last_error );
            }

            LTMS_Business_Wallet::hold_within_transaction(
                $vendor_id,
                $amount,
                'Retiro solicitado en procesamiento',
                [],
                0,
                '',
                'payout_create_hold_' . $vendor_id . '_' . bin2hex( random_bytes( 16 ) )
            );

            $inserted = $wpdb->insert(
                $table,
                [
                    'vendor_id'       => $vendor_id,
                    'wallet_id'       => (int) $wallet['id'],
                    'amount'          => $amount,
                    'fee'             => $payout_fee,
                    'net_amount'      => $net_amount,
                    'currency'        => (string) $wallet['currency'],
                    'method'          => $method,
                    'bank_account_id' => sanitize_text_field( $bank_account_id ),
                    'status'          => 'pending',
                    'reference'       => LTMS_Utils::generate_reference( 'PAY' ),
                    'external_ref'    => $external_ref !== '' ? $external_ref : null,
                    'created_at'      => LTMS_Utils::now_utc(),
                ],
                [ '%d', '%d', '%f', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
            );
            if ( $inserted === false || $inserted === 0 ) {
                throw new \RuntimeException( 'PAYOUT_CREATE_INSERT_FAILED: ' . $wpdb->last_error );
            }

            $payout_id = (int) $wpdb->insert_id;
            if ( $payout_id <= 0 ) {
                throw new \RuntimeException( 'PAYOUT_CREATE_INVALID_INSERT_ID' );
            }

            $committed = $wpdb->query( 'COMMIT' );
            if ( $committed === false ) {
                // Resultado indeterminado: no afirmar rollback ni sugerir retry.
                throw new \RuntimeException( 'PAYOUT_CREATE_COMMIT_UNKNOWN' );
            }
            LTMS_Business_Wallet::commit_transaction();
        } catch ( \Throwable $insert_error ) {
            if ( $insert_error->getMessage() === 'PAYOUT_CREATE_COMMIT_UNKNOWN' ) {
                $wpdb->query( 'ROLLBACK' );
                LTMS_Business_Wallet::rollback_transaction();
                self::release_named_lock( $create_lock_name );
                LTMS_Core_Logger::critical(
                    'PAYOUT_CREATE_COMMIT_UNKNOWN',
                    sprintf( 'Retiro vendor #%d: COMMIT indeterminado tras hold+insert. Reconciliar antes de cualquier retry.', $vendor_id ),
                    [ 'vendor_id' => $vendor_id, 'amount' => $amount, 'external_ref' => $external_ref ]
                );
                return [
                    'success'   => false,
                    'message'   => __( 'No pudimos confirmar el resultado. Revisa el retiro en soporte antes de intentarlo de nuevo.', 'ltms' ),
                    'payout_id' => 0,
                ];
            }

            $rolled_back = $wpdb->query( 'ROLLBACK' );
            LTMS_Business_Wallet::rollback_transaction();
            self::release_named_lock( $create_lock_name );
            if ( $rolled_back === false ) {
                LTMS_Core_Logger::critical(
                    'PAYOUT_CREATE_ROLLBACK_FAILED',
                    sprintf( 'Vendor #%d: fallo insert y ROLLBACK. Reconciliación manual obligatoria.', $vendor_id ),
                    [ 'vendor_id' => $vendor_id, 'amount' => $amount, 'external_ref' => $external_ref, 'last_error' => $wpdb->last_error ]
                );
                return [
                    'success'   => false,
                    'message'   => __( 'No pudimos confirmar la reversión. Contacta soporte antes de intentarlo de nuevo.', 'ltms' ),
                    'payout_id' => 0,
                ];
            }

            LTMS_Core_Logger::error(
                'PAYOUT_CREATE_INSERT_FAILED',
                sprintf( 'Vendor #%d: hold+insert revertidos en la misma transacción: %s', $vendor_id, $insert_error->getMessage() ),
                [ 'vendor_id' => $vendor_id, 'amount' => $amount, 'method' => $method ]
            );
            return [
                'success'   => false,
                'message'   => __( 'No pudimos registrar tu solicitud. La operación fue revertida; intenta de nuevo.', 'ltms' ),
                'payout_id' => 0,
            ];
        }

        self::release_named_lock( $create_lock_name );
        LTMS_Core_Logger::info(
            'PAYOUT_REQUEST_CREATED',
            sprintf( 'Retiro #%d creado por vendedor #%d por %s', $payout_id, $vendor_id, LTMS_Utils::format_money( $amount ) ),
            [ 'payout_id' => $payout_id, 'vendor_id' => $vendor_id, 'amount' => $amount ]
        );

        return [
            'success'   => true,
            'message'   => __( 'Solicitud de retiro enviada. Será procesada en 1-3 días hábiles.', 'ltms' ),
            'payout_id' => $payout_id,
        ];
    }

    /**
     * Aprueba una solicitud de retiro (acción de admin).
     *
     * @param int    $payout_id ID de la solicitud.
     * @param int    $admin_id  ID del administrador que aprueba.
     * @return array{success: bool, message: string}
     */
    public static function approve( int $payout_id, int $admin_id ): array {
        if ( ! self::acquire_payout_lock( $payout_id ) ) {
            return [ 'success' => false, 'message' => __( 'El retiro está siendo procesado por otro worker. Intenta de nuevo.', 'ltms' ) ];
        }
        try {
            return self::process( $payout_id, $admin_id );
        } finally {
            self::release_payout_lock( $payout_id );
        }
    }

    /**
     * DR2-REVIEW-P0-02: payout.created usa el mismo lock que todas las demás
     * transiciones y nunca resucita una fila terminal.
     *
     * @return array{success: bool, message: string}
     */
    public static function mark_processing( int $payout_id, string $gateway_ref ): array {
        if ( $gateway_ref === '' ) {
            return [ 'success' => false, 'message' => __( 'Referencia de gateway requerida.', 'ltms' ) ];
        }
        if ( ! self::acquire_payout_lock( $payout_id ) ) {
            return [ 'success' => false, 'message' => __( 'El retiro está siendo procesado por otro worker.', 'ltms' ) ];
        }
        global $wpdb;
        try {
            $payout = self::get_payout( $payout_id );
            if ( ! $payout ) {
                return [ 'success' => false, 'message' => __( 'Retiro no encontrado.', 'ltms' ) ];
            }
            if ( in_array( $payout['status'], [ 'completed', 'rejected', 'cancelled' ], true ) ) {
                return [ 'success' => true, 'message' => __( 'Evento histórico ignorado: el retiro ya es terminal.', 'ltms' ) ];
            }
            if ( ! in_array( $payout['status'], [ 'pending', 'processing', 'approved' ], true ) ) {
                return [ 'success' => false, 'message' => __( 'Estado no compatible con payout.created.', 'ltms' ) ];
            }
            $current_ref = (string) ( $payout['gateway_ref'] ?? '' );
            if ( $current_ref !== '' && ! hash_equals( $current_ref, $gateway_ref ) ) {
                return [ 'success' => false, 'message' => __( 'La referencia de payout.created no coincide.', 'ltms' ) ];
            }
            $updated = $wpdb->update(
                $wpdb->prefix . 'lt_payout_requests',
                [
                    'status'      => 'processing',
                    'gateway_ref' => $gateway_ref,
                    'updated_at'  => LTMS_Utils::now_utc(),
                ],
                [ 'id' => $payout_id, 'status' => $payout['status'] ],
                [ '%s', '%s', '%s' ],
                [ '%d', '%s' ]
            );
            if ( $updated === false || $updated === 0 ) {
                return [ 'success' => false, 'message' => __( 'El retiro cambió de estado; payout.created no se aplicó.', 'ltms' ) ];
            }
            return [ 'success' => true, 'message' => __( 'Desembolso en procesamiento bancario.', 'ltms' ) ];
        } finally {
            self::release_payout_lock( $payout_id );
        }
    }

    /**
     * DR2-P0-04: liquida un payout únicamente después de confirmación bancaria
     * o de finanzas. El lock es compartido con fail() para serializar éxito/fallo.
     *
     * @return array{success: bool, message: string}
     */
    public static function complete( int $payout_id, int $admin_id = 0, string $gateway_ref = '' ): array {
        if ( ! self::acquire_payout_lock( $payout_id ) ) {
            return [ 'success' => false, 'message' => __( 'El retiro está siendo liquidado por otro proceso. Intenta de nuevo.', 'ltms' ) ];
        }
        try {
            return self::process( $payout_id, $admin_id, true, $gateway_ref );
        } finally {
            self::release_payout_lock( $payout_id );
        }
    }

    /**
     * @return array{success: bool, message: string}
     */
    private static function process( int $payout_id, int $admin_id, bool $confirmed = false, string $gateway_ref = '' ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_payout_requests';

        if ( $confirmed ) {
            $payout = self::get_payout( $payout_id );
            if ( $payout && $payout['status'] === 'completed' ) {
                return [ 'success' => true, 'message' => __( 'El retiro ya estaba completado.', 'ltms' ) ];
            }
            if ( ! $payout || ! in_array( $payout['status'], [ 'processing', 'approved' ], true ) ) {
                return [ 'success' => false, 'message' => __( 'El retiro no está pendiente de confirmación de liquidación.', 'ltms' ) ];
            }
            $current_ref = (string) ( $payout['gateway_ref'] ?? '' );
            if ( ( $payout['method'] ?? '' ) !== 'bank_transfer' && $gateway_ref !== '' && $current_ref !== '' && ! hash_equals( $current_ref, $gateway_ref ) ) {
                LTMS_Core_Logger::critical(
                    'PAYOUT_SETTLEMENT_REF_MISMATCH',
                    sprintf( 'Retiro #%d: la referencia de liquidación no coincide con gateway_ref.', $payout_id ),
                    [ 'payout_id' => $payout_id, 'expected' => $current_ref, 'received' => $gateway_ref ]
                );
                return [ 'success' => false, 'message' => __( 'La referencia bancaria no coincide con el retiro registrado.', 'ltms' ) ];
            }
            $payment_result = [
                'success'   => true,
                'reference' => $gateway_ref !== '' ? $gateway_ref : $current_ref,
                'message'   => 'Liquidación confirmada.',
            ];
        } else {
        // Step 1: Read the current payout row — fast guard that works in tests and prod.
        $payout = self::get_payout( $payout_id );
        if ( ! $payout || $payout['status'] !== 'pending' ) {
            return [ 'success' => false, 'message' => __( 'Solicitud no encontrada o ya procesada.', 'ltms' ) ];
        }

        // MONEY-E2E-PAYOUT-FREEZE-001: la wallet pudo congelarse DESPUÉS de
        // crear la solicitud. Nunca iniciar desembolso ni instrucción a finanzas.
        $approval_wallet = LTMS_Business_Wallet::get_or_create( (int) $payout['vendor_id'] );
        if ( ! empty( $approval_wallet['is_frozen'] ) ) {
            LTMS_Core_Logger::security(
                'PAYOUT_APPROVAL_BLOCKED_FROZEN',
                sprintf( 'Retiro #%d bloqueado al aprobar: wallet del vendor #%d congelada.', $payout_id, (int) $payout['vendor_id'] ),
                [ 'payout_id' => $payout_id, 'vendor_id' => (int) $payout['vendor_id'] ]
            );
            return [ 'success' => false, 'message' => __( 'No se puede aprobar el retiro: la billetera está congelada por cumplimiento.', 'ltms' ) ];
        }

        if ( ! self::payout_wallet_identity_matches( $payout ) ) {
            LTMS_Core_Logger::critical(
                'PAYOUT_WALLET_IDENTITY_MISMATCH',
                sprintf( 'Retiro #%d: la wallet actual no coincide con wallet_id/currency de la solicitud.', $payout_id ),
                [ 'payout_id' => $payout_id, 'wallet_id' => $payout['wallet_id'] ?? null, 'currency' => $payout['currency'] ?? '' ]
            );
            return [ 'success' => false, 'message' => __( 'La billetera asociada al retiro cambió. Requiere conciliación antes de aprobar.', 'ltms' ) ];
        }

        // PO-BUG-B FIX: re-verify KYC at approval time. KYC was checked at create_request(),
        // but it may have been revoked since (vendor uploaded fraudulent docs, then KYC team
        // revoked after the payout was already pending). Approving a payout to a vendor with
        // revoked KYC is a compliance violation (SAGRILAFT). The check is cheap (user_meta
        // reads) and prevents the most dangerous case: sending bank money to a fraudster.
        if ( ! self::vendor_has_approved_kyc( (int) $payout['vendor_id'] ) ) {
            LTMS_Core_Logger::warning(
                'PAYOUT_KYC_REVOKED_AT_APPROVAL',
                sprintf( 'Retiro #%d: KYC del vendedor #%d ya no está aprobado al momento de aprobar — denegado.', $payout_id, $payout['vendor_id'] ),
                [ 'payout_id' => $payout_id, 'vendor_id' => $payout['vendor_id'], 'admin_id' => $admin_id ]
            );
            return [ 'success' => false, 'message' => __( 'No se puede aprobar el retiro: KYC ya no está aprobado.', 'ltms' ) ];
        }

        // RB-8 FIX (v2.9.19): Disparar filter ltms_payout_pre_approve para que
        // los listeners (FT-3 enforce_operational_limits) puedan bloquear la
        // aprobación si el vendor excede límites diarios/mensuales. Antes de
        // este fix, FT-3 era silent dead code desde v2.9.16. Recibe 3 args:
        // (true, $payout_id, $vendor_id) y debe retornar false para bloquear.
        $vendor_id = (int) $payout['vendor_id'];
        $allow     = (bool) apply_filters( 'ltms_payout_pre_approve', true, $payout_id, $vendor_id );
        if ( ! $allow ) {
            LTMS_Core_Logger::warning(
                'PAYOUT_BLOCKED_BY_FILTER',
                sprintf( 'Retiro #%d bloqueado por filter ltms_payout_pre_approve (vendor #%d).', $payout_id, $vendor_id ),
                [ 'payout_id' => $payout_id, 'vendor_id' => $vendor_id, 'admin_id' => $admin_id ]
            );
            return [ 'success' => false, 'message' => __( 'Retiro bloqueado por política de cumplimiento (límites operativos). Revisar logs.', 'ltms' ) ];
        }

        // Step 2: M-117 — Atomic claim to prevent double-approval race condition.
        // Only one of two concurrent admin clicks will see rows_affected = 1.
        // In unit tests (mock wpdb) this UPDATE always returns 1, which is fine because
        // the Step 1 guard already filtered non-pending payouts.
        $claim_data    = [
            'status'       => 'processing',
            'approved_by'  => $admin_id,
            'processed_at' => LTMS_Utils::now_utc(),
        ];
        $claim_formats = [ '%s', '%d', '%s' ];

        // PAYOUT-RETRY-NOTES-CLEAR (2026-11-20): limpiar el flag de fallo bancario previo
        // ('Fallo bancario Openpay: ...', lección #213) al re-aprobar un reintento. Sin
        // esto, el guard del webhook vería el payout como "ya notificado" y un segundo
        // fallo bancario REAL sería ignorado en silencio (solo log INFO). approve() es el
        // único punto in-code que re-ejecuta un payout (pending→processing, tras el
        // reseteo manual del status por el admin).
        if ( str_starts_with( (string) ( $payout['notes'] ?? '' ), 'Fallo bancario Openpay:' ) ) {
            $claim_data['notes'] = '';
            $claim_formats[]     = '%s';
        }

        $rows = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prefix . 'lt_payout_requests',
            $claim_data,
            [ 'id' => $payout_id, 'status' => 'pending' ],
            $claim_formats,
            [ '%d', '%s' ]
        );
        if ( $rows === false || $rows === 0 ) {
            // Another worker already claimed this payout between Step 1 and Step 2
            return [ 'success' => false, 'message' => __( 'Solicitud ya está siendo procesada por otro administrador.', 'ltms' ) ];
        }

        // RB-8 FIX (v2.9.19): Disparar action ltms_payout_pre_execute para que
        // los listeners (FT-4 attach_travel_rule_metadata, LT-1 generate_carta_porte)
        // puedan adjuntar metadata antes de que el pago se ejecute vía gateway.
        // Antes de este fix, FT-4 y LT-1 eran silent dead code desde v2.9.16/17.
        // 2 args: ($payout_id, $payout array con vendor_id, amount, currency).
        do_action( 'ltms_payout_pre_execute', (int) $payout_id, $payout );

        $table = $wpdb->prefix . 'lt_payout_requests';

        // PO-CRASH-3 FIX: Check if gateway payment already succeeded in a previous attempt.
        // If gateway_ref is already set on the payout row, the gateway call succeeded before
        // but wallet ops crashed (or admin re-approved after a crash). Skip the gateway call
        // to avoid DOUBLE CHARGE — proceed directly to wallet ops with the existing reference.
        $gateway_already_paid = ! empty( $payout['gateway_ref'] );

        if ( $gateway_already_paid ) {
            $payment_result = [
                'success'   => true,
                'reference' => $payout['gateway_ref'],
                'message'   => 'Gateway payment already succeeded in a previous attempt — skipping re-execution to avoid double charge.',
            ];
            LTMS_Core_Logger::warning(
                'PAYOUT_GATEWAY_ALREADY_PAID',
                sprintf( 'Retiro #%d: gateway_ref ya seteado (%s) — saltando re-ejecución del pago para evitar doble cobro.', $payout_id, $payout['gateway_ref'] ),
                [ 'payout_id' => $payout_id, 'gateway_ref' => $payout['gateway_ref'], 'vendor_id' => $payout['vendor_id'] ]
            );
        } else {
            // Intentar procesar el pago vía gateway (first attempt or retry after gateway failure).
            $payment_result = self::execute_payout_payment( $payout );

            // PO-CRASH-3: persist gateway_ref IMMEDIATELY after gateway success, BEFORE
            // wallet operations. If wallet ops crash, the next approve() will see gateway_ref
            // set and skip the gateway call (no double charge). The wallet ops will then run
            // with idempotency keys (PO-BUG-A) to ensure they execute exactly once.
            if ( $payment_result['success'] && ! empty( $payment_result['reference'] ) ) {
                // DR2-P1-02: gateway_ref es la evidencia anti-reejecución. Si no
                // persiste, detenerse en processing para reconciliación; jamás
                // resetear a pending ni reintentar el desembolso a ciegas.
                $gateway_ref_updated = $wpdb->update(
                    $table,
                    [ 'gateway_ref' => $payment_result['reference'] ],
                    [ 'id' => $payout_id, 'status' => 'processing' ],
                    [ '%s' ],
                    [ '%d', '%s' ]
                );
                if ( $gateway_ref_updated === false || $gateway_ref_updated === 0 ) {
                    LTMS_Core_Logger::critical(
                        'PAYOUT_GATEWAY_REF_UPDATE_FAILED',
                        sprintf( 'Retiro #%d: gateway aceptó el desembolso pero gateway_ref no persistió. Reconciliación manual obligatoria antes de cualquier retry.', $payout_id ),
                        [ 'payout_id' => $payout_id, 'gateway_ref' => $payment_result['reference'], 'updated' => $gateway_ref_updated, 'last_error' => $wpdb->last_error ]
                    );
                    return [ 'success' => false, 'message' => __( 'El gateway aceptó el retiro, pero no se pudo guardar su referencia. Requiere reconciliación manual; no reintentar.', 'ltms' ) ];
                }
            }
        }
        } // Fin de aprobación/inicio de desembolso no confirmado.

        // DR2-P0-04: solo complete() entra aquí tras confirmación bancaria o de
        // finanzas. Un approve() normal nunca debita ni marca completed.
        if ( $payment_result['success'] && $confirmed ) {
            // PO-BUG-A FIX: use idempotency keys for release + debit.
            //
            // THE BUG: On a previous attempt, gateway may have succeeded but wallet ops
            // crashed mid-way. The release() may have committed but debit() didn't run.
            // On retry (new approve() call), the OLD code would:
            //   1. release() → throws "balance_pending=0" (already released)
            //   2. catch fires → marks payout 'completed' with note
            //   3. debit() NEVER runs → vendor has bank money + wallet balance (DOUBLE SPEND).
            //
            // THE FIX: idempotency keys (stored in lt_wallet_transactions.reference).
            //   - release() with key `payout_release_N`: if already done, returns existing
            //     tx_id WITHOUT executing (no exception, no balance check).
            //   - debit() with key `payout_debit_N`: if already done, returns existing tx_id;
            //     otherwise executes normally (first time).
            //
            // This guarantees that on retry:
            //   - If release was done before → skipped (idempotent), debit runs (first time). ✓
            //   - If debit was done before → release may or may not have been done (both
            //     idempotent), no double-spend possible. ✓
            $release_idem_key = sprintf( 'payout_release_%d', $payout_id );
            $debit_idem_key   = sprintf( 'payout_debit_%d',   $payout_id );

            // DR2-REVIEW-P0-01: release + payout debit en UNA outer transaction.
            try {
                $settlement_tx_id = self::settle_wallet_atomically( $payout, $release_idem_key, $debit_idem_key );
            } catch ( \Throwable $wallet_err ) {
                if ( str_starts_with( $wallet_err->getMessage(), 'PAYOUT_SETTLEMENT_COMMIT_UNKNOWN:' ) || str_starts_with( $wallet_err->getMessage(), 'PAYOUT_SETTLEMENT_ROLLBACK_FAILED:' ) ) {
                    LTMS_Core_Logger::critical(
                        'PAYOUT_SETTLEMENT_INDETERMINATE',
                        sprintf( 'Retiro #%d: liquidación indeterminada. Sin hooks ni retry; reconciliar ledger y banco: %s', $payout_id, $wallet_err->getMessage() ),
                        [ 'payout_id' => $payout_id, 'vendor_id' => $payout['vendor_id'] ]
                    );
                    return [ 'success' => false, 'message' => __( 'No se pudo confirmar la liquidación. Requiere reconciliación manual antes de cualquier retry.', 'ltms' ) ];
                }

                // El gateway ya procesó el pago pero la billetera falló.
                // FASE1-REAUDIT P0 FIX: previously marked status='completed' and
                // fired ltms_payout_completed — but the wallet debit may NOT have
                // executed. Result: gateway sent money to vendor's bank, wallet
                // balance was NOT debited. Vendor has BOTH the bank money AND the
                // wallet balance. Downstream hooks (affiliate commission, accounting)
                // would also fire assuming the wallet was debited.
                // Now: mark status='processing' with a 'wallet_error' flag, fire
                // ltms_payout_wallet_error (NOT ltms_payout_completed), and trigger
                // a CRITICAL alert for manual reconciliation.
                LTMS_Core_Logger::error(
                    'PAYOUT_WALLET_ERROR',
                    sprintf(
                        'Retiro #%d: gateway OK pero wallet falló — %s. Requiere reconciliación manual URGENTE.',
                        $payout_id,
                        $wallet_err->getMessage()
                    )
                );
                // CICLO3-P1-PAYOUTS-EXEC-002/003 FIX: verificar el retorno del UPDATE
                // del catch de wallet_error. Antes: el UPDATE no se verificaba (false o 0
                // pasaba silenciosamente) y el do_action('ltms_payout_wallet_error')
                // se disparaba igual. Si el UPDATE fallaba, el admin no veía el flag de
                // error en notes (payout quedaba 'processing' sin nota visible) Y los
                // downstream listeners escuchaban 'wallet_error' asumiendo el status
                // persistido → inconsistencia en asientos Alegra/affiliate. Ahora: si el
                // UPDATE falla, logueamos crítico y NO disparamos el hook (los listeners
                // no tienen forma de actuar sobre un error no persistido).
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wallet_err_updated = $wpdb->update(
                    $table,
                    [
                        'status'      => 'processing', // Stuck in processing — admin must reconcile manually.
                        'gateway_ref' => $payment_result['reference'] ?? '',
                        'notes'       => 'AVISO: gateway OK, wallet error: ' . $wallet_err->getMessage() . ' — REQUIERE RECONCILIACIÓN MANUAL.',
                    ],
                    [ 'id' => $payout_id ],
                    [ '%s', '%s', '%s' ],
                    [ '%d' ]
                );

                if ( $wallet_err_updated === false || $wallet_err_updated === 0 ) {
                    // El UPDATE de flag de error falló — no disparamos el hook porque
                    // el error no se persistió. Log crítico para monitoreo.
                    LTMS_Core_Logger::error(
                        'PAYOUT_WALLET_ERROR_UPDATE_FAILED',
                        sprintf(
                            'Retiro #%d: gateway OK pero wallet falló (%s) Y el UPDATE del flag de error tambien falló (updated=%s, last_error=%s). Estado del payout potencialmente inconsistente — requiere revisión SQL directa.',
                            $payout_id,
                            $wallet_err->getMessage(),
                            $wallet_err_updated === false ? 'false' : '0',
                            $wpdb->last_error
                        ),
                        [
                            'payout_id'  => $payout_id,
                            'vendor_id'  => $payout['vendor_id'],
                            'amount'     => $payout['amount'],
                            'wallet_err' => $wallet_err->getMessage(),
                            'updated'    => $wallet_err_updated,
                            'last_error' => $wpdb->last_error,
                        ]
                    );
                } else {
                    // FASE1-REAUDIT P0 FIX: do NOT fire ltms_payout_completed — that
                    // triggers downstream hooks (affiliate, accounting) that assume the
                    // wallet was debited. Fire a dedicated error action instead.
                    // CICLO3-P1-PAYOUTS-EXEC-003: solo se dispara si el UPDATE persistió.
                    do_action( 'ltms_payout_wallet_error', (int) $payout['vendor_id'], (float) $payout['amount'], $payout_id, $wallet_err->getMessage() );
                }
                return [
                    'success' => false,
                    'message' => __( 'Retiro procesado. Advertencia: billetera requiere revisión.', 'ltms' ),
                ];
            }

            // CICLO3-P0-PAYOUTS-EXEC-001 FIX: verificar el retorno del UPDATE a 'completed'.
            // Antes: el UPDATE se ejecutaba sin verificar $updated. Si fallaba (=== false
            // por error DB, o === 0 por fila desaparecida), el payout quedaba en
            // 'processing' para siempre PERO el do_action('ltms_payout_completed') se
            // disparaba igual → los downstream hooks (affiliate commission, Alegra
            // accounting) ejecutaban asumiendo wallet debitado, cuando el status real
            // era 'processing'. En un retry manual posterior, esos hooks se duplicaban
            // (comisión de afiliado doble, asiento Alegra doble). Ahora: si el UPDATE
            // falla, dejamos el payout en 'processing' con nota y disparamos
            // ltms_payout_wallet_error (NO ltms_payout_completed) para requerir
            // reconciliación manual. El wallet ya está debitado (línea 526) — el dinero
            // salió del gateway y de la wallet — pero el status no se persistió.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $completed_updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $table,
                [
                    'status'         => 'completed',
                    'gateway_ref'    => $payment_result['reference'] ?? '',
                    'transaction_id' => $settlement_tx_id,
                    // approved_by and processed_at already set in the atomic claim above
                ],
                [ 'id' => $payout_id, 'status' => $payout['status'] ],
                [ '%s', '%s', '%d' ],
                [ '%d', '%s' ]
            );

            if ( $completed_updated === false || $completed_updated === 0 ) {
                // El UPDATE final falló (error DB o fila no encontrada). El wallet ya
                // debitó y el gateway ya envió el dinero, pero el payout stuck en
                // 'processing'. Disparar acción de error, NO 'completed' — los
                // downstream hooks verán que requiere reconciliación.
                LTMS_Core_Logger::error(
                    'PAYOUT_COMPLETED_UPDATE_FAILED',
                    sprintf(
                        'Retiro #%d: wallet debitado + gateway procesado, pero UPDATE final a status=completed falló (updated=%s, last_error=%s). Payout queda en processing. Requiere reconciliación manual.',
                        $payout_id,
                        $completed_updated === false ? 'false' : '0',
                        $wpdb->last_error
                    ),
                    [
                        'payout_id'  => $payout_id,
                        'vendor_id'  => $payout['vendor_id'],
                        'amount'     => $payout['amount'],
                        'gateway_ref'=> $payment_result['reference'] ?? '',
                        'updated'    => $completed_updated,
                        'last_error' => $wpdb->last_error,
                    ]
                );
                // Marcar el error en notes para visibilidad del admin (sin sobrescribir
                // notes existentes — append).
                $existing_notes_complete = $wpdb->get_var( $wpdb->prepare( "SELECT notes FROM `{$table}` WHERE id = %d", $payout_id ) );
                $err_note = sprintf( 'AVISO: completado backend pero UPDATE de status falló (%s) — REQUIERE RECONCILIACIÓN MANUAL.', $wpdb->last_error ?: 'fila no encontrada' );
                $new_notes_complete = empty( $existing_notes_complete ) ? $err_note : $existing_notes_complete . "\n---\n" . $err_note;
                $wpdb->update(
                    $table,
                    [ 'notes' => $new_notes_complete ],
                    [ 'id' => $payout_id ],
                    [ '%s' ],
                    [ '%d' ]
                );
                // Disparar acción de error (NO 'completed') para que listeners escuchen
                // que el payout está en estado inconsistente y requiere revisión.
                do_action( 'ltms_payout_wallet_error', (int) $payout['vendor_id'], (float) $payout['amount'], $payout_id, 'PAYOUT_COMPLETED_UPDATE_FAILED: ' . ( $wpdb->last_error ?: 'row not found' ) );
                return [
                    'success' => false,
                    'message' => __( 'Retiro procesado pero el estado final no se persistió. Requiere reconciliación manual.', 'ltms' ),
                ];
            }

            // M-41: disparar acción para que Affiliates y otros listeners procesen la comisión de referido.
            // FU2 FIX (v2.9.1): incluir payout_id como 3er arg para que Alegra pueda
            // registrar el pago contra la factura correcta (antes solo tenía vendor_id+amount).
            // CICLO3-P0-PAYOUTS-EXEC-001: solo se dispara si el UPDATE a 'completed'
            // fue persistido — garantiza que downstream hooks vean status=completed real.
            // MONEY-E2E-PAYOUT-NET-001: downstream registra el desembolso neto,
            // mientras wallet debita el bruto (amount) incluyendo el fee.
            $net_payout_amount = isset( $payout['net_amount'] ) && $payout['net_amount'] !== ''
                ? (float) $payout['net_amount']
                : (float) $payout['amount'];
            do_action( 'ltms_payout_completed', (int) $payout['vendor_id'], $net_payout_amount, $payout_id );

            LTMS_Core_Logger::info(
                'PAYOUT_APPROVED',
                sprintf( 'Retiro #%d aprobado y procesado por admin #%d', $payout_id, $admin_id )
            );

            // E-12 FIX: enviar email al vendedor si ltms_email_payout_approved está activo.
            if ( get_option( 'ltms_email_payout_approved', 'yes' ) === 'yes' ) {
                $vendor_user = get_userdata( (int) $payout['vendor_id'] );
                if ( $vendor_user && $vendor_user->user_email ) {
                    $p_subject = sprintf(
                        /* translators: %s: monto */
                        __( '[Lo Tengo] Tu retiro de %s fue aprobado', 'ltms' ),
                        number_format( (float) $payout['amount'], 2, '.', ',' )
                    );
                    $p_body = sprintf(
                        /* translators: 1: nombre, 2: monto, 3: referencia gateway, 4: URL panel */
                        __( "Hola %1\$s,

Tu solicitud de retiro por %2\$s ha sido aprobada y procesada.

Referencia: %3\$s

Revisa el estado en tu panel:
%4\$s

Gracias por ser parte de Lo Tengo.", 'ltms' ),
                        $vendor_user->display_name,
                        number_format( (float) $payout['amount'], 2, '.', ',' ),
                        $payment_result['reference'] ?? 'N/A',
                        home_url( '/panel-vendedor/billetera/' )
                    );
                    wp_mail( $vendor_user->user_email, $p_subject, $p_body );
                }
            }

            return [ 'success' => true, 'message' => __( 'Retiro liquidado y completado exitosamente.', 'ltms' ) ];
        }

        // DR2-P0-04: la aceptación del gateway/finanzas deja el hold intacto y
        // la fila en processing. Solo complete() puede debitar y marcar completed.
        if ( $payment_result['success'] ) {
            $message = $payout['method'] === 'bank_transfer'
                ? __( 'Solicitud aprobada. La transferencia queda pendiente de ejecución y confirmación por finanzas.', 'ltms' )
                : __( 'Desembolso iniciado. El retiro se completará cuando el banco confirme el abono.', 'ltms' );
            return [ 'success' => true, 'message' => $message ];
        }

        // DR2-REVIEW-P0-01: timeout/5xx/conexión perdida no prueba que el gateway
        // no aceptó el desembolso. Bloquear retry en processing hasta que un
        // webhook autenticado o reconciliación manual determine el resultado.
        if ( ! empty( $payment_result['indeterminate'] ) ) {
            LTMS_Core_Logger::critical(
                'PAYOUT_GATEWAY_RESULT_INDETERMINATE',
                sprintf( 'Retiro #%d: resultado del gateway indeterminado (%s). Se conserva processing + hold; NO reintentar automáticamente.', $payout_id, $payment_result['message'] ),
                [ 'payout_id' => $payout_id, 'gateway_ref' => $payment_result['reference'] ?? '' ]
            );
            return [ 'success' => false, 'message' => __( 'No pudimos confirmar el resultado del desembolso. Queda en revisión; no lo reintentes hasta reconciliar con el gateway.', 'ltms' ) ];
        }

        // Fallo seguro previo a aceptación — resetear a 'pending' con nota.
        // FASE1-REAUDIT P0 FIX: the previous code only appended an error note but
        // did NOT reset the status. The status was already changed to 'processing'
        // by the atomic claim (line ~394). With status stuck in 'processing',
        // approve() rejects non-pending payouts AND process_pending_payouts cron
        // only selects 'pending' — so the payout was stuck forever with NO recovery
        // path. Now: reset to 'pending' so the cron or admin can retry.
        // v2.9.115 PAYOUT-AUDIT P1-5 FIX: append error to existing notes, don't overwrite.
        // CICLO3-P1-PAYOUTS-EXEC-004 FIX: atomicizar SELECT notes + UPDATE en un solo
        // statement via CONCAT() en SET — antes, el SELECT lee notes y luego el UPDATE
        // lo escribe; dos admins concurrentes (o admin + cron retry) podian ambos leer
        // notes=vacio, ambos appendar su error, el segundo sobrescribia el primero →
        // perdida del primer error de auditoria. Atomic claim previo protege status
        // (processing no es eligible), pero un admin podia correr approve() fallido en
        // paralelo a otro retry fallido del cron → ambos reset a 'pending' con su propio
        // error, el segundo ganaba. CONCAT en una sola query garantiza append atomico.
        $new_notes_fragment = sprintf( 'Error gateway: %s', $payment_result['message'] );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $gateway_fail_updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE `{$table}` SET status = 'pending', notes = CONCAT( IFNULL(notes, ''), IF( IFNULL(notes, '') = '', '', %s ), %s ) WHERE id = %d AND status = 'processing'",
                "\n---\n",
                $new_notes_fragment,
                $payout_id
            )
        );

        if ( $gateway_fail_updated === false || $gateway_fail_updated === 0 ) {
            // Error DB en el UPDATE — log critico. El payout queda en 'processing'
            // (atomic claim previo) — el cron no lo retomara hasta que un admin lo
            // resetee manualmente, pero al menos no se pierde el error en logs.
            LTMS_Core_Logger::error(
                'PAYOUT_GATEWAY_FAIL_UPDATE_FAILED',
                sprintf(
                    'Retiro #%d: fallo de gateway (%s) Y el UPDATE de reset a pending tambien fallo (last_error=%s). Payout stuck en processing — requiere reset SQL manual.',
                    $payout_id,
                    $payment_result['message'],
                    $wpdb->last_error
                ),
                [
                    'payout_id'   => $payout_id,
                    'gateway_err' => $payment_result['message'],
                    'last_error'  => $wpdb->last_error,
                ]
            );
        }

        // DR2-P0-04: este fallo ocurre ANTES de aceptar el desembolso. La fila
        // vuelve a pending para retry y el hold original debe CONSERVARSE.
        // Liberarlo aquí dejaba un payout reintentable sin fondos reservados.
        // La compensación de un fallo bancario terminal vive exclusivamente en fail().

        return [ 'success' => false, 'message' => $payment_result['message'] ];
    }

    /**
     * DR2-P0-04: compensa un fallo bancario terminal. Nunca se usa para un
     * error técnico previo a la aceptación del desembolso.
     *
     * @return array{success: bool, message: string}
     */
    public static function fail( int $payout_id, string $reason, string $gateway_ref = '' ): array {
        if ( ! self::acquire_payout_lock( $payout_id ) ) {
            return [ 'success' => false, 'message' => __( 'El retiro está siendo procesado por otro worker. Intenta de nuevo.', 'ltms' ) ];
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_payout_requests';

        try {
            $payout = self::get_payout( $payout_id );
            if ( ! $payout ) {
                return [ 'success' => false, 'message' => __( 'Retiro no encontrado.', 'ltms' ) ];
            }

            $already_rejected = $payout['status'] === 'rejected';
            // DR2-REVIEW-P0-03: rejected NO prueba que exista una compensación
            // bancaria pendiente. Solo nuestra marca explícita habilita recovery;
            // un rechazo administrativo jamás libera otros holds en este replay.
            if ( $already_rejected && ( $payout['notes'] ?? '' ) !== 'PAYOUT_BANK_FAILURE_PENDING_RELEASE' ) {
                return [ 'success' => true, 'message' => __( 'El retiro ya estaba rechazado; no se requieren movimientos.', 'ltms' ) ];
            }
            if ( ! $already_rejected && ! in_array( $payout['status'], [ 'pending', 'processing', 'approved' ], true ) ) {
                return [ 'success' => false, 'message' => __( 'El retiro ya no admite compensación por fallo bancario.', 'ltms' ) ];
            }

            $current_ref = (string) ( $payout['gateway_ref'] ?? '' );
            if ( $gateway_ref !== '' && $current_ref !== '' && ! hash_equals( $current_ref, $gateway_ref ) ) {
                LTMS_Core_Logger::critical(
                    'PAYOUT_FAILURE_REF_MISMATCH',
                    sprintf( 'Retiro #%d: fallo bancario con referencia distinta; no se toca wallet.', $payout_id ),
                    [ 'payout_id' => $payout_id, 'expected' => $current_ref, 'received' => $gateway_ref ]
                );
                return [ 'success' => false, 'message' => __( 'La referencia del fallo bancario no coincide.', 'ltms' ) ];
            }

            $reason = trim( $reason ) !== '' ? trim( $reason ) : __( 'Fallo bancario no especificado.', 'ltms' );
            $reason = mb_substr( $reason, 0, 480 );
            $previous_status = (string) $payout['status'];

            if ( ! $already_rejected ) {
                // Claim terminal antes del efecto wallet. complete() comparte el
                // mismo lock, por lo que éxito y fallo no pueden actuar a la vez.
                $failed_updated = $wpdb->update(
                    $table,
                    [
                        'status'           => 'rejected',
                        'rejection_reason' => $reason,
                        'notes'            => 'PAYOUT_BANK_FAILURE_PENDING_RELEASE',
                    ],
                    [ 'id' => $payout_id, 'status' => $previous_status ],
                    [ '%s', '%s' ],
                    [ '%d', '%s' ]
                );
                if ( $failed_updated === false || $failed_updated === 0 ) {
                    return [ 'success' => false, 'message' => __( 'El retiro cambió de estado; la compensación no se ejecutó.', 'ltms' ) ];
                }
            }

            if ( ! self::payout_wallet_identity_matches( $payout ) ) {
                LTMS_Core_Logger::critical(
                    'PAYOUT_FAILURE_WALLET_MISMATCH',
                    sprintf( 'Retiro #%d: compensación detenida por wallet_id/currency inconsistente.', $payout_id ),
                    [ 'payout_id' => $payout_id ]
                );
                return [ 'success' => false, 'message' => __( 'La billetera del retiro cambió. Requiere conciliación manual.', 'ltms' ) ];
            }

            try {
                LTMS_Business_Wallet::release(
                    (int) $payout['vendor_id'],
                    (float) $payout['amount'],
                    sprintf( 'Fallo bancario definitivo del retiro #%d', $payout_id ),
                    [ 'payout_id' => $payout_id, 'type' => 'payout_failed' ],
                    0,
                    (string) ( $payout['currency'] ?? '' ),
                    sprintf( 'payout_failed_release_%d', $payout_id )
                );
            } catch ( \Throwable $release_error ) {
                // DR2-REVIEW-P1-01: conservar rejected + PENDING_RELEASE. Solo
                // fail() puede reintentar con la MISMA clave; no resucitar pending
                // ni permitir que un rechazo admin cambie la identidad del hold.
                LTMS_Core_Logger::critical(
                    'PAYOUT_FAILED_RELEASE_FAILED',
                    sprintf( 'Retiro #%d: fallo bancario recibido pero no se pudo liberar el hold: %s', $payout_id, $release_error->getMessage() ),
                    [ 'payout_id' => $payout_id, 'vendor_id' => $payout['vendor_id'] ]
                );
                return [ 'success' => false, 'message' => __( 'No se pudo compensar el saldo retenido; se requiere reintento.', 'ltms' ) ];
            }

            // Marcar la compensación después del release. Si el proceso muere
            // antes, la marca pending permite recuperar con la MISMA idempotency
            // key; si muere después, el replay no vuelve a tocar wallet.
            $compensated_updated = $wpdb->update(
                $table,
                [ 'notes' => 'PAYOUT_BANK_FAILURE_COMPENSATED' ],
                [ 'id' => $payout_id, 'status' => 'rejected' ],
                [ '%s' ],
                [ '%d', '%s' ]
            );
            if ( $compensated_updated === false ) {
                LTMS_Core_Logger::warning(
                    'PAYOUT_COMPENSATION_MARK_UPDATE_FAILED',
                    sprintf( 'Retiro #%d: hold liberado, pero la marca de compensación no persistió. El retry es seguro por idempotency key.', $payout_id )
                );
            }

            if ( $already_rejected ) {
                return [ 'success' => true, 'message' => __( 'Compensación bancaria recuperada exactamente una vez.', 'ltms' ) ];
            }

            LTMS_Core_Logger::info(
                'PAYOUT_FAILED_COMPENSATED',
                sprintf( 'Retiro #%d marcado rejected y hold liberado tras fallo bancario.', $payout_id ),
                [ 'payout_id' => $payout_id, 'vendor_id' => $payout['vendor_id'] ]
            );
            do_action( 'ltms_payout_failed', $payout_id, (int) $payout['vendor_id'], $reason );

            return [ 'success' => true, 'message' => __( 'Fallo bancario registrado y saldo devuelto a la billetera.', 'ltms' ) ];
        } finally {
            self::release_payout_lock( $payout_id );
        }
    }

    /**
     * Rechaza una solicitud de retiro.
     *
     * @param int    $payout_id ID de la solicitud.
     * @param string $reason    Motivo del rechazo.
     * @param int    $admin_id  ID del administrador.
     * @return array{success: bool, message: string}
     */
    public static function reject( int $payout_id, string $reason, int $admin_id ): array {
        if ( ! self::acquire_payout_lock( $payout_id ) ) {
            return [ 'success' => false, 'message' => __( 'El retiro está siendo procesado por otro worker. Intenta de nuevo.', 'ltms' ) ];
        }
        try {
            return self::reject_locked( $payout_id, $reason, $admin_id );
        } finally {
            self::release_payout_lock( $payout_id );
        }
    }

    private static function reject_locked( int $payout_id, string $reason, int $admin_id ): array {
        $payout = self::get_payout( $payout_id );
        $recovery = $payout
            && $payout['status'] === 'rejected'
            && ( $payout['notes'] ?? '' ) === 'PAYOUT_ADMIN_REJECT_PENDING_RELEASE';
        if ( ! $payout || ( $payout['status'] !== 'pending' && ! $recovery ) ) {
            return [ 'success' => false, 'message' => __( 'Solicitud no encontrada o ya procesada.', 'ltms' ) ];
        }

        // v2.9.115 PAYOUT-AUDIT P0-4 FIX: validate non-empty reason.
        // Before, an empty reason could be passed (admin clicks "Confirmar Rechazo" without
        // typing anything in the textarea). The frontend had validation, but the PHP
        // handler did not — so a direct AJAX call with empty reason would succeed.
        // Vendor would receive a rejection email with empty reason, unable to fix.
        $reason = trim( $reason );
        if ( $reason === '' ) {
            return [ 'success' => false, 'message' => __( 'El motivo del rechazo es obligatorio.', 'ltms' ) ];
        }
        // Limit reason length to fit in the rejection_reason column (VARCHAR 500).
        if ( mb_strlen( $reason ) > 480 ) {
            $reason = mb_substr( $reason, 0, 480 ) . '…';
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_payout_requests';

        // v2.9.115 PAYOUT-AUDIT P0-5 FIX: save reason to rejection_reason column (NOT notes).
        // Before, reject() saved the reason to 'notes' column, but the admin view
        // reads 'rejection_reason' column → admin could never see the reason in the
        // list view. Also preserve any existing notes (e.g., name mismatch flag).
        // CICLO3-P1-PAYOUTS-EXEC-005 FIX: dos issues corregidos en un solo UPDATE.
        // (a) El SELECT notes previo era redundante: el UPDATE solo queria preservar
        //     notes existente (re-escribia el mismo valor). Si notes no esta en el SET,
        //     MySQL lo deja intacto — SELECT eliminado, no hay SELECT+UPDATE que
        //     atomicizar, no hay race window sobre la columna notes.
        // (b) Race condition: dos admins concurrentes podian ambos pasar el guard
        //     status==='pending' del inicio y ambos ejectuar UPDATE a 'rejected' →
        //     ltms_payout_rejected disparado dos veces, dos emails al vendor, dos
        //     asientos Alegra de reversion, y approved_by pisaba al otro. Agregamos
        //     atomic claim `AND status = 'pending'` al WHERE + verificar affected=1
        //     (mismo patron M-117 de approve()).
        $reason_clean = sanitize_textarea_field( $reason );

        $rejected_rows = 1;
        if ( ! $recovery ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $rejected_rows = $wpdb->update(
            $table,
            [
                'status'           => 'rejected',
                'rejection_reason' => $reason_clean,
                'approved_by'      => $admin_id,
                'processed_at'     => LTMS_Utils::now_utc(),
                'notes'            => 'PAYOUT_ADMIN_REJECT_PENDING_RELEASE',
            ],
            [ 'id' => $payout_id, 'status' => 'pending' ],
            [ '%s', '%s', '%d', '%s', '%s' ],
            [ '%d', '%s' ]
        );

        if ( $rejected_rows === false || $rejected_rows === 0 ) {
            // Otro admin acabo de procesar este payout (approve o reject) entre nuestro
            // guard del inicio y este UPDATE. Log informativo + return seguro.
            LTMS_Core_Logger::info(
                'PAYOUT_REJECT_RACE_LOST',
                sprintf(
                    'Retiro #%d: rechazo perdido la carrera atomica contra otra accion concurrente (updated=%s, last_error=%s).',
                    $payout_id,
                    $rejected_rows === false ? 'false' : '0',
                    $wpdb->last_error
                ),
                [
                    'payout_id'  => $payout_id,
                    'admin_id'   => $admin_id,
                    'updated'    => $rejected_rows,
                    'last_error' => $wpdb->last_error,
                ]
            );
            return [ 'success' => false, 'message' => __( 'La solicitud fue procesada por otro administrador simultaneamente.', 'ltms' ) ];
        }
        }

        // DR2-P0-03: el claim rejected ya ganó; recién ahora liberar el hold.
        // Si approve hubiera ganado, el UPDATE anterior devolvía 0 y no se tocaba
        // wallet. Si release falla, restaurar pending para permitir retry seguro.
        if ( ! self::payout_wallet_identity_matches( $payout ) ) {
            LTMS_Core_Logger::critical(
                'PAYOUT_REJECT_WALLET_MISMATCH',
                sprintf( 'Retiro #%d: rechazo sin liberar por wallet_id/currency inconsistente.', $payout_id ),
                [ 'payout_id' => $payout_id ]
            );
            return [ 'success' => false, 'message' => __( 'La billetera del retiro cambió. Requiere conciliación manual.', 'ltms' ) ];
        }
        try {
            LTMS_Business_Wallet::release(
                (int) $payout['vendor_id'],
                (float) $payout['amount'],
                'Retiro rechazado: ' . $reason,
                [ 'payout_id' => $payout_id, 'type' => 'reject' ],
                0,
                (string) ( $payout['currency'] ?? '' ),
                sprintf( 'payout_reject_release_%d', $payout_id )
            );
        } catch ( \Throwable $release_err ) {
            // DR2-REVIEW-P1-02: conservar rejected + PENDING_RELEASE; reject()
            // reintenta con la misma clave, sin restauración SQL no verificada.
            LTMS_Core_Logger::error(
                'PAYOUT_REJECT_RELEASE_FAILED',
                sprintf( 'Retiro #%d: no se pudo liberar el hold — %s. Se conserva PAYOUT_ADMIN_REJECT_PENDING_RELEASE para recuperación.', $payout_id, $release_err->getMessage() ),
                [ 'payout_id' => $payout_id, 'vendor_id' => $payout['vendor_id'], 'amount' => $payout['amount'] ]
            );
            return [ 'success' => false, 'message' => __( 'No se pudo liberar el saldo retenido. El rechazo quedó pendiente de liberación; intenta de nuevo.', 'ltms' ) ];
        }

        $terminal_updated = $wpdb->update(
            $table,
            [ 'notes' => 'PAYOUT_ADMIN_REJECTED' ],
            [ 'id' => $payout_id, 'status' => 'rejected' ],
            [ '%s' ],
            [ '%d', '%s' ]
        );
        if ( $terminal_updated === false ) {
            LTMS_Core_Logger::warning(
                'PAYOUT_ADMIN_REJECT_MARK_FAILED',
                sprintf( 'Retiro #%d: hold liberado, pero no se pudo persistir PAYOUT_ADMIN_REJECTED. El retry conserva la misma idempotency key.', $payout_id )
            );
        }

        LTMS_Core_Logger::info(
            'PAYOUT_REJECTED',
            sprintf( 'Retiro #%d rechazado por admin #%d. Motivo: %s', $payout_id, $admin_id, $reason )
        );

        // v2.9.115 PAYOUT-AUDIT P1-4 FIX: fire ltms_payout_rejected action.
        // Before, only ltms_payout_completed existed — listeners (accounting reversal,
        // fraud scoring, notification) had no way to react to rejections.
        do_action( 'ltms_payout_rejected', (int) $payout_id, (int) $payout['vendor_id'], (float) $payout['amount'], $reason );

        // E-13 FIX: email al vendedor cuando se rechaza retiro
        if ( get_option( 'ltms_email_payout_rejected', 'yes' ) === 'yes' ) {
            $vendor_user = get_userdata( (int) $payout['vendor_id'] );
            if ( $vendor_user && $vendor_user->user_email ) {
                $p_subject = __( '[Lo Tengo] Tu solicitud de retiro fue rechazada', 'ltms' );
                $p_body    = sprintf(
                    __( 'Hola %1$s,

Tu solicitud de retiro por %2$s COP fue rechazada.

Motivo: %3$s

Puedes enviar una nueva solicitud desde tu panel.

%4$s', 'ltms' ),
                    $vendor_user->display_name,
                    number_format( (float) $payout['amount'], 0, ',', '.' ),
                    $reason,
                    home_url( '/panel-vendedor/' )
                );
                wp_mail( $vendor_user->user_email, $p_subject, $p_body );
            }
        }

        return [ 'success' => true, 'message' => __( 'Solicitud de retiro rechazada.', 'ltms' ) ];
    }

    /**
     * Procesa todos los retiros pendientes aprobados automáticamente (cron diario).
     *
     * B5 FIX: solo procesa si la auto-aprobación está HABILITADA en config.
     * Antes, este cron ejecutaba payouts automáticamente sin importar la
     * configuración `ltms_auto_approve_payouts`, lo cual es peligroso:
     * un admin que desactiva auto-aprobación para control manual seguía
     * viendo cómo el cron ejecutaba pagos automáticamente.
     *
     * B6 FIX: respeta el monto máximo de auto-aprobación configurado.
     * Antes procesaba CUALQUIER monto. Ahora respeta el threshold.
     *
     * B7 FIX: idempotencia — si un payout ya está en 'processing' o 'completed'
     * (porque otro proceso lo tomó), no se reintenta. Antes el cron podía
     * re-ejecutar approve() sobre un payout ya completado.
     *
     * @return void
     */
    public static function process_pending_payouts(): void {
        // B5 FIX: respetar el flag de auto-aprobación.
        $auto_approve_enabled = LTMS_Core_Config::get( 'ltms_auto_approve_payouts', 'no' );
        if ( $auto_approve_enabled !== 'yes' ) {
            LTMS_Core_Logger::info(
                'PAYOUT_CRON_SKIP',
                'process_pending_payouts: auto-aprobación deshabilitada (ltms_auto_approve_payouts=no). No se procesarán payouts.'
            );
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_payout_requests';

        // B6 FIX: respetar el monto máximo de auto-aprobación.
        $max_auto_amount = (float) LTMS_Core_Config::get( 'ltms_auto_approve_max_amount', 500000 );
        $min_auto_amount = self::get_minimum_payout_amount();

        // v2.9.115 PAYOUT-AUDIT P0-6 FIX: batch limit reduced from 50 to 5.
        // Before, the cron could process up to 50 payouts in one run. Each approve()
        // call makes a synchronous HTTP request to Openpay (5-15s per call) →
        // 50 payouts × 10s = 500s, exceeding typical WP-Cron timeout (300s).
        // The cron would silently die mid-batch, leaving some payouts 'processing'
        // forever. Now we process 5 per run; WP-Cron will re-spawn for the rest.
        $batch_limit = (int) LTMS_Core_Config::get( 'ltms_payout_cron_batch_size', 5 );
        $batch_limit = max( 1, min( $batch_limit, 20 ) ); // hard cap at 20.

        // B7 FIX: solo seleccionar payouts 'pending' (no 'processing' ni 'completed').
        // El atomic claim en approve() ya previene double-approval, pero esta query
        // reduce el número de intentos inútiles.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $payouts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM `{$table}`
                 WHERE status = 'pending'
                 AND amount >= %f
                 AND amount <= %f
                 AND created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)
                 ORDER BY created_at ASC
                 LIMIT %d",
                $min_auto_amount,
                $max_auto_amount,
                $batch_limit
            ),
            ARRAY_A
        );

        if ( empty( $payouts ) ) {
            return;
        }

        // CICLO3-P1-PAYOUTS-EXEC-006 FIX: el cron llamaba approve($id, 0), y approve()
        // guardaba approved_by=0 → el audit trail de payouts automáticos no tenia un
        // admin real, rompiendo trazabilidad fiscal (Art. 30-B CFF exige responsable).
        // Lookup del primer admin del marketplace (patron ya usado en
        // class-ltms-business-redi-incident.php:745). Cacheado por run para no repetir
        // get_users() por cada payout del batch. Si no hay admin (raro), cae a 0 como
        // fallback — la info del cron se preserva en el log PAYOUT_CRON_PROCESSED.
        // Nota: se hace el lookup DESPUES del guard `if (empty($payouts)) return` para
        // no penalizar runs vacios (caso comun — no hay payouts elegibles) con una
        // query extra de usuario.
        $cron_admins   = get_users( [ 'role' => 'administrator', 'number' => 1 ] );
        $cron_admin_id = ! empty( $cron_admins ) ? (int) $cron_admins[0]->ID : 0;
        if ( $cron_admin_id === 0 ) {
            LTMS_Core_Logger::warning(
                'PAYOUT_CRON_NO_ADMIN',
                'process_pending_payouts: no se encontro ningun usuario administrator — approved_by quedara en 0. Recomendado crear al menos un rol administrator.'
            );
        }

        $processed = 0;
        $skipped   = 0;
        foreach ( $payouts as $payout ) {
            // B6 FIX: re-validar KYC antes de procesar (puede haber cambiado).
            if ( ! self::vendor_has_approved_kyc( (int) $payout['vendor_id'] ) ) {
                $skipped++;
                LTMS_Core_Logger::warning(
                    'PAYOUT_CRON_KYC_SKIP',
                    sprintf( 'Cron: payout #%d saltado — vendor #%d no tiene KYC aprobado.', $payout['id'], $payout['vendor_id'] )
                );
                continue;
            }

            $result = self::approve( (int) $payout['id'], $cron_admin_id ); // CICLO3-P1-PAYOUTS-EXEC-006 FIX: usar el primer admin del marketplace (lookup cacheado arriba), no 0.
            if ( $result['success'] ) {
                $processed++;
            } else {
                $skipped++;
            }
        }

        LTMS_Core_Logger::info(
            'PAYOUT_CRON_PROCESSED',
            sprintf( 'Cron process_pending_payouts: %d procesados, %d saltados de %d seleccionados.', $processed, $skipped, count( $payouts ) ),
            [ 'processed' => $processed, 'skipped' => $skipped, 'selected' => count( $payouts ) ]
        );
    }

    /**
     * DR2-REVIEW-P0-01: release + payout en una sola transacción InnoDB.
     * Si débito/commit falla, el release tampoco queda disponible para gastar.
     */
    private static function settle_wallet_atomically( array $payout, string $release_idem_key, string $debit_idem_key ): int {
        global $wpdb;
        $payout_id = (int) $payout['id'];
        $vendor_id = (int) $payout['vendor_id'];
        $amount    = (float) $payout['amount'];
        $currency  = (string) ( $payout['currency'] ?? '' );

        if ( ! self::payout_wallet_identity_matches( $payout ) ) {
            throw new \RuntimeException( 'PAYOUT_WALLET_IDENTITY_MISMATCH' );
        }

        try {
            $tx_table = $wpdb->prefix . 'lt_wallet_transactions';
            $existing_release_tx_id = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM `{$tx_table}` WHERE vendor_id = %d AND `reference` = %s LIMIT 1",
                    $vendor_id,
                    $release_idem_key
                )
            );

            LTMS_Business_Wallet::prepare_transaction();
            $started = $wpdb->query( 'START TRANSACTION' );
            if ( $started === false ) {
                throw new \RuntimeException( 'PAYOUT_SETTLEMENT_START_FAILED: ' . $wpdb->last_error );
            }

            if ( $existing_release_tx_id <= 0 ) {
                LTMS_Business_Wallet::execute_transaction(
                    $vendor_id,
                    'release',
                    $amount,
                    sprintf( __( 'Hold liberado para retiro #%d', 'ltms' ), $payout_id ),
                    [ 'payout_id' => $payout_id ],
                    0,
                    $currency,
                    $release_idem_key,
                    true
                );
            }

            $debit_tx_id = LTMS_Business_Wallet::execute_transaction(
                $vendor_id,
                'payout',
                $amount,
                sprintf( __( 'Retiro procesado #%d', 'ltms' ), $payout_id ),
                [ 'payout_id' => $payout_id, 'type' => 'payout' ],
                0,
                $currency,
                $debit_idem_key,
                true,
                true // saldo negativo permitido SOLO tras confirmación bancaria.
            );

            $committed = $wpdb->query( 'COMMIT' );
            if ( $committed === false ) {
                throw new \RuntimeException( 'PAYOUT_SETTLEMENT_COMMIT_UNKNOWN: resultado indeterminado.' );
            }
            LTMS_Business_Wallet::commit_transaction();
            return $debit_tx_id;
        } catch ( \Throwable $e ) {
            $rolled_back = $wpdb->query( 'ROLLBACK' );
            LTMS_Business_Wallet::rollback_transaction();
            if ( $rolled_back === false ) {
                throw new \RuntimeException( 'PAYOUT_SETTLEMENT_ROLLBACK_FAILED: ' . $e->getMessage(), 0, $e );
            }
            if ( str_starts_with( $e->getMessage(), 'PAYOUT_SETTLEMENT_COMMIT_UNKNOWN:' ) ) {
                throw $e;
            }
            throw $e;
        }
    }

    // ── Helpers privados ──────────────────────────────────────────

    /**
     * Ejecuta el pago al vendedor vía gateway de pago.
     *
     * @param array $payout Datos de la solicitud de retiro.
     * @return array{success: bool, message: string, reference: string}
     */
    private static function execute_payout_payment( array $payout ): array {
        $method    = $payout['method'] ?? 'bank_transfer';
        $vendor_id = (int) $payout['vendor_id'];
        $amount    = (float) $payout['net_amount'] ?: (float) $payout['amount'];
        $payout_id = (int) $payout['id'];

        try {
            if ( $method === 'openpay' || $method === 'nequi' ) {
                // v2.9.115 PAYOUT-AUDIT P0-2 FIX: read from the CORRECT user_meta keys.
                // Before, code read 'ltms_bank_account' (a key that is NEVER set) — so
                // $bank_account was always empty → ALL Openpay/Nequi disbursements failed
                // with "no tiene cuenta bancaria registrada". The correct keys are:
                //   - ltms_bank_account_number (synced from KYC table on approval, encrypted)
                //   - ltms_kyc_bank_account (set at KYC submit time, plaintext)
                //   - ltms_clabe (MX-specific, set at KYC submit)
                // We try each in order, decrypting if needed.
                $bank_account = get_user_meta( $vendor_id, 'ltms_bank_account_number', true );
                if ( empty( $bank_account ) ) {
                    $bank_account = get_user_meta( $vendor_id, 'ltms_kyc_bank_account', true );
                }
                if ( empty( $bank_account ) ) {
                    $bank_account = get_user_meta( $vendor_id, 'ltms_clabe', true );
                }

                // Decrypt if it looks like a ciphertext (encrypted values are base64-ish
                // and longer than the plain account number).
                if ( ! empty( $bank_account ) && class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'decrypt' ) ) {
                    try {
                        $decrypted = LTMS_Core_Security::decrypt( $bank_account );
                        if ( $decrypted ) {
                            $bank_account = $decrypted;
                        }
                    } catch ( \Throwable $e ) {
                        // Maybe it's already plaintext — keep as-is.
                    }
                }

                $bank_code    = get_user_meta( $vendor_id, 'ltms_bank_code', true ) ?: '';
                $holder_name  = get_user_meta( $vendor_id, 'ltms_bank_account_holder', true )
                            ?: get_user_meta( $vendor_id, 'ltms_kyc_bank_rep_legal', true );

                if ( empty( $bank_account ) ) {
                    return [
                        'success'   => false,
                        'reference' => '',
                        'message'   => sprintf(
                            'Vendedor #%d no tiene cuenta bancaria registrada para disbursement Openpay.',
                            $vendor_id
                        ),
                    ];
                }

                // Usar display_name si no hay holder registrado
                if ( empty( $holder_name ) ) {
                    $user        = get_userdata( $vendor_id );
                    $holder_name = $user ? $user->display_name : 'Vendedor #' . $vendor_id;
                }

                $client = LTMS_Api_Factory::get( 'openpay' );
                $result = $client->create_disbursement(
                    $amount,
                    $bank_account,
                    $bank_code,
                    $holder_name,
                    sprintf( 'Retiro #%d — Lo Tengo', $payout_id ),
                    'PAY-' . $payout_id
                );

                return [
                    'success'   => true,
                    'reference' => $result['id'] ?? LTMS_Utils::generate_reference( 'OPP' ),
                    'message'   => 'Desembolso Openpay procesado: ' . ( $result['status'] ?? 'in_progress' ),
                ];
            }

            if ( $method === 'bank_transfer' ) {
                // Pago manual: registrar referencia y notificar al equipo de finanzas
                $reference = LTMS_Utils::generate_reference( 'MAN' );

                // v2.9.115 PAYOUT-AUDIT P0-3 FIX: do NOT leak plaintext bank account in email.
                // Before, the admin email contained the full bank account number in clear
                // text — a PII leak (Ley 1581/2012 art. 9). Now we send only the masked
                // version (last 4 digits) and link to the admin panel for full details.
                $admin_email = (string) get_option( 'admin_email' );
                if ( $admin_email ) {
                    $vendor_user = get_userdata( $vendor_id );
                    $bank_name    = get_user_meta( $vendor_id, 'ltms_bank_name', true )
                                ?: get_user_meta( $vendor_id, 'ltms_kyc_bank_name', true )
                                ?: '';
                    $bank_acc_raw = get_user_meta( $vendor_id, 'ltms_bank_account_number', true )
                                ?: get_user_meta( $vendor_id, 'ltms_kyc_bank_account', true )
                                ?: '';
                    // Decrypt for masking only.
                    $bank_acc_plain = $bank_acc_raw;
                    if ( ! empty( $bank_acc_raw ) && class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'decrypt' ) ) {
                        try {
                            $dec = LTMS_Core_Security::decrypt( $bank_acc_raw );
                            if ( $dec ) $bank_acc_plain = $dec;
                        } catch ( \Throwable $e ) {}
                    }
                    $acc_masked = ! empty( $bank_acc_plain )
                        ? str_repeat( '*', max( 0, strlen( $bank_acc_plain ) - 4 ) ) . substr( $bank_acc_plain, -4 )
                        : 'No registrada';

                    wp_mail(
                        $admin_email,
                        sprintf( '[LTMS] Retiro #%d pendiente de transferencia manual', $payout_id ),
                        sprintf(
                            "Retiro #%d aprobado requiere transferencia manual.\n\n" .
                            "Vendedor: %s (#%d)\n" .
                            "Monto neto: %s\n" .
                            "Banco: %s\n" .
                            "Cuenta: %s  (ver detalle en panel)\n" .
                            "Referencia: %s\n\n" .
                            "Accede al panel para ver los datos completos: %s",
                            $payout_id,
                            $vendor_user ? $vendor_user->display_name : '#' . $vendor_id,
                            $vendor_id,
                            LTMS_Utils::format_money( $amount ),
                            $bank_name ?: '(no registrado)',
                            $acc_masked,
                            $reference,
                            admin_url( 'admin.php?page=ltms-payouts' )
                        )
                    );
                }

                return [
                    'success'   => true,
                    'reference' => $reference,
                    'message'   => 'Transferencia manual registrada — pendiente de ejecución por finanzas.',
                ];
            }

            // Método no reconocido — registrar como manual
            return [
                'success'   => true,
                'reference' => LTMS_Utils::generate_reference( 'MAN' ),
                'message'   => sprintf( 'Método %s no automatizado — registrado para revisión manual.', $method ),
            ];

        } catch ( \InvalidArgumentException $e ) {
            // Validación local previa al HTTP: seguro reintentar con el hold intacto.
            return [
                'success'      => false,
                'reference'    => '',
                'message'      => $e->getMessage(),
                'indeterminate' => false,
            ];
        } catch ( \Throwable $e ) {
            // DR2-REVIEW-P0-01: cualquier otro fallo puede ser timeout/5xx o una
            // respuesta perdida tras aceptación. Fail-closed: sin retry automático.
            LTMS_Core_Logger::critical(
                'PAYOUT_EXECUTE_INDETERMINATE',
                sprintf( 'Resultado indeterminado ejecutando payout #%d vía %s: %s', $payout_id, $method, $e->getMessage() ),
                [ 'payout_id' => $payout_id, 'vendor_id' => $vendor_id, 'method' => $method ]
            );
            return [
                'success'       => false,
                'reference'     => '',
                'message'       => $e->getMessage(),
                'indeterminate' => true,
            ];
        }
    }

    private static function find_request_by_external_ref( int $vendor_id, string $external_ref ): ?array {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_payout_requests';
        $row   = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM `{$table}` WHERE vendor_id = %d AND external_ref = %s LIMIT 1",
                $vendor_id,
                $external_ref
            ),
            ARRAY_A
        );
        return $row ?: null;
    }

    private static function request_payload_matches( array $payout, float $amount, string $bank_account_id, string $method ): bool {
        if ( abs( (float) $payout['amount'] - $amount ) >= 0.01 ) {
            return false;
        }
        if ( (string) $payout['method'] !== $method ) {
            return false;
        }
        return hash_equals( (string) ( $payout['bank_account_id'] ?? '' ), $bank_account_id );
    }

    private static function release_named_lock( string $lock_name ): void {
        if ( $lock_name === '' ) {
            return;
        }
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
    }

    /**
     * DR2-P0-04: lock MySQL por payout para serializar complete()/fail().
     * Se libera también automáticamente si la conexión muere a mitad del proceso.
     */
    private static function acquire_payout_lock( int $payout_id ): bool {
        global $wpdb;
        $lock_name = 'ltms_payout_settle_' . $payout_id;
        $acquired  = $wpdb->get_var(
            $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name )
        );
        return (int) $acquired === 1;
    }

    private static function release_payout_lock( int $payout_id ): void {
        global $wpdb;
        $wpdb->query(
            $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'ltms_payout_settle_' . $payout_id )
        );
    }

    /** La liquidación/compensación debe usar la wallet persistida al crear. */
    private static function payout_wallet_identity_matches( array $payout ): bool {
        if ( empty( $payout['wallet_id'] ) ) {
            return true; // Legacy: solo puede garantizarse la moneda persistida.
        }
        try {
            $wallet = LTMS_Business_Wallet::get_or_create(
                (int) $payout['vendor_id'],
                (string) ( $payout['currency'] ?? '' )
            );
            return (int) $wallet['id'] === (int) $payout['wallet_id'];
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    /**
     * Obtiene una solicitud de retiro por ID.
     *
     * @param int $payout_id ID.
     * @return array|null
     */
    private static function get_payout( int $payout_id ): ?array {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_payout_requests';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $payout_id ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * Cuenta los retiros pendientes de un vendedor.
     *
     * @param int $vendor_id ID del vendedor.
     * @return int
     */
    private static function get_pending_count( int $vendor_id ): int {
        global $wpdb;
        $table = $wpdb->prefix . 'lt_payout_requests';

        // v2.9.115 PAYOUT-AUDIT P1-3 FIX: count both 'pending' AND 'processing'.
        // A 'processing' payout still holds funds; treating it as "not pending" allowed
        // vendors to bypass MAX_PENDING_PER_VENDOR by rapidly re-submitting.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE vendor_id = %d AND status IN ('pending','approved','processing')",
                $vendor_id
            )
        );
    }

    /**
     * Calcula la comisión de retiro según el método.
     *
     * @param float  $amount Monto.
     * @param string $method Método de retiro.
     * @return float Comisión en moneda local.
     */
    private static function calculate_payout_fee( float $amount, string $method ): float {
        // M-QA-04: fees read from config so they can be updated without a deploy.
        $fees = [
            'bank_transfer' => (float) LTMS_Core_Config::get( 'ltms_payout_fee_bank_transfer', 0.0 ),
            'openpay'       => (float) LTMS_Core_Config::get( 'ltms_payout_fee_openpay', 4000.0 ), // default $4.000 COP
            'nequi'         => (float) LTMS_Core_Config::get( 'ltms_payout_fee_nequi', 0.0 ),
        ];

        $fee = (float) ( $fees[ $method ] ?? 0.0 );
        return is_finite( $fee ) ? max( 0.0, $fee ) : 0.0;
    }

    /**
     * Devuelve el monto mínimo de retiro según el país activo.
     *
     * @return float
     */
    private static function get_minimum_payout_amount(): float {
        $country = LTMS_Core_Config::get_country();
        $configured = (float) LTMS_Core_Config::get( 'ltms_min_payout_amount', 0 );

        if ( $configured > 0 ) {
            return $configured;
        }

        return $country === 'MX' ? self::MIN_PAYOUT_MXN : self::MIN_PAYOUT_COP;
    }

    /**
     * Verifica si el vendedor tiene KYC aprobado.
     *
     * @param int $vendor_id ID del vendedor.
     * @return bool
     */
    private static function vendor_has_approved_kyc( int $vendor_id ): bool {
        $kyc_required = LTMS_Core_Config::get( 'ltms_kyc_required_for_payout', 'yes' );
        if ( $kyc_required !== 'yes' ) {
            return true;
        }

        $status = get_user_meta( $vendor_id, 'ltms_kyc_status', true );
        if ( $status !== 'approved' ) {
            return false;
        }

        // KYC-AUDIT3 P1 FIX (2026-11-27): validar la EXPIRACIÓN del KYC — el
        // meta 'approved' nunca se revoca (el cron de backfill-kyc solo envía
        // recordatorios 30 días antes, no expira), así que un KYC con
        // expires_at vencido habilitaba payouts indefinidamente: brecha de
        // due-diligence periódica SAGRILAFT Res. 314/2021 / LB SFC. Vendors
        // quick-aprobados sin fila lt_vendor_kyc siguen la decisión explícita
        // del admin (sin expires_at no hay nada que expirar).
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $expired_kyc = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM `{$wpdb->prefix}lt_vendor_kyc`
                 WHERE vendor_id = %d AND status = 'approved'
                   AND expires_at IS NOT NULL AND expires_at < %s
                 ORDER BY id DESC LIMIT 1",
                $vendor_id,
                gmdate( 'Y-m-d' )
            )
        );
        if ( $expired_kyc ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning(
                    'PAYOUT_KYC_EXPIRED',
                    sprintf(
                        'Payout bloqueado para vendedor #%d: KYC con expires_at vencido. Re-verificación de identidad requerida (SAGRILAFT due-diligence).',
                        $vendor_id
                    ),
                    [ 'vendor_id' => $vendor_id, 'check' => 'kyc_expiry' ]
                );
            }
            return false;
        }

        // Validar que la certificación bancaria esté presente y corresponda al rep. legal.
        // Sin este archivo el desembolso queda bloqueado independientemente del estado KYC general.
        $file_banco     = get_user_meta( $vendor_id, 'ltms_kyc_file_banco', true );
        $bank_rep_legal = get_user_meta( $vendor_id, 'ltms_kyc_bank_rep_legal', true );
        $bank_account   = get_user_meta( $vendor_id, 'ltms_kyc_bank_account', true );

        if ( empty( $file_banco ) || empty( $bank_rep_legal ) || empty( $bank_account ) ) {
            // DEPLOY-VALIDATION FIX (2026-10-28): LTMS_Logger no existe — la clase
            // real es LTMS_Core_Logger y su firma es (event, msg, ctx). El guard
            // referenciaba una clase inexistente con firma de 2 args → fatal
            // "Class LTMS_Logger not found" justo cuando debía bloquear el payout
            // y registrar el motivo (detectado por bin/ltms-integration-tests.php).
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::warning(
                    'PAYOUT_BANK_CERT_MISSING',
                    sprintf(
                        'Payout bloqueado para vendedor #%d: certificación bancaria incompleta (file_banco=%s, rep_legal=%s, account=%s)',
                        $vendor_id,
                        empty( $file_banco ) ? 'FALTA' : 'ok',
                        empty( $bank_rep_legal ) ? 'FALTA' : 'ok',
                        empty( $bank_account ) ? 'FALTA' : 'ok'
                    ),
                    [ 'vendor_id' => $vendor_id, 'check' => 'kyc_bank_cert' ]
                );
            }
            return false;
        }

        return true;
    }

    /**
     * Aprueba automáticamente retiros que cumplan los criterios.
     *
     * B8 FIX: este cron es REDUNDANTE con process_pending_payouts() que ya hace
     * lo mismo (post v2.8.5). Para evitar doble procesamiento, este método ahora
     * es un wrapper que simplemente llama a process_pending_payouts().
     *
     * Se conserva por compatibilidad con instalaciones existentes que tengan el
     * cron `ltms_approve_payout_cron` programado. No se programa de nuevo.
     *
     * @return void
     */
    public static function auto_approve_eligible(): void {
        // B8 FIX: delegar a process_pending_payouts() que tiene toda la lógica.
        self::process_pending_payouts();
    }
}
