<?php
/**
 * LTMS Core Cron Manager
 *
 * 6 cron jobs del módulo de reservas. Todos idempotentes con try/catch.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/core
 * @version    2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class LTMS_Core_Cron_Manager
 */
class LTMS_Core_Cron_Manager {

    private static bool $initialized = false;

    public static function init(): void {
        if ( self::$initialized ) return;
        self::$initialized = true;

        add_filter( 'cron_schedules', [ self::class, 'register_custom_schedules' ] );
        add_action( 'ltms_monthly_cron', [ self::class, 'reschedule_monthly_cron' ], 999 );
        add_action( 'ltms_yearly_cron', [ self::class, 'reschedule_yearly_cron' ], 999 );
        add_action( 'ltms_cron_cleanup_pending_bookings', [ self::class, 'cleanup_pending_bookings' ] );
        add_action( 'ltms_cron_send_checkin_reminders',   [ self::class, 'send_checkin_reminders' ] );
        add_action( 'ltms_cron_balance_due_reminders',    [ self::class, 'balance_due_reminders' ] );
        add_action( 'ltms_cron_auto_checkout',            [ self::class, 'auto_checkout' ] );
        // INT-BUG-7 FIX: removed 'ltms_cron_check_rnt_expiry' action registration.
        // The daily 'ltms_check_rnt_expiry' cron in class-ltms-kernel.php is the canonical one.
        add_action( 'ltms_cron_release_booking_deposits', [ self::class, 'release_booking_deposits' ] );
        add_action( 'ltms_update_tracking',               [ self::class, 'update_tracking' ] );
        add_action( 'ltms_sync_siigo',                    [ self::class, 'sync_siigo' ] );
        add_action( 'ltms_integrity_check',               [ self::class, 'integrity_check' ] );
        add_action( 'ltms_clean_logs',                    [ self::class, 'clean_logs' ] );
        add_action( 'ltms_process_job_queue',             [ self::class, 'process_job_queue' ] );
        add_action( 'ltms_send_notifications',            [ self::class, 'send_notifications' ] );

        // M-44: listeners para hooks disparados sin receptor registrado
        add_action( 'ltms_dispatch_notification',             [ self::class, 'handle_dispatch_notification' ], 10, 1 );
        add_action( 'ltms_sync_siigo_invoice',                [ self::class, 'handle_sync_siigo_invoice'    ], 10, 1 );
        add_action( 'ltms_sync_alegra_credit_note',             [ self::class, 'handle_alegra_credit_note'     ], 10, 1 );
        add_action( 'ltms_sync_siigo_credit_note',              [ self::class, 'handle_siigo_credit_note'      ], 10, 1 );
        // SIIGO-REFUND-2026-12-10: nota de crédito por reembolso, no solo factura.
        add_action( 'woocommerce_order_refunded',               [ self::class, 'handle_siigo_refund'          ], 20, 2 );
        add_action( 'ltms_booking_created',                   [ self::class, 'handle_booking_created'       ], 10, 2 );
        add_action( 'ltms_booking_confirmed',                 [ self::class, 'handle_booking_confirmed'     ], 10, 1 );
        add_action( 'ltms_booking_cancelled',                 [ self::class, 'handle_booking_cancelled'     ], 10, 3 );
        add_action( 'ltms_booking_deposit_released',          [ self::class, 'handle_deposit_released'      ], 10, 2 );
        add_action( 'ltms_booking_refund_processed',          [ self::class, 'handle_booking_refund'        ], 10, 3 );
        add_action( 'ltms_send_booking_checkin_reminder',     [ self::class, 'handle_checkin_reminder'      ], 10, 1 );
        add_action( 'ltms_send_booking_balance_reminder',     [ self::class, 'handle_balance_reminder'      ], 10, 1 );
        add_action( 'ltms_rnt_approved',                      [ self::class, 'handle_rnt_approved'          ], 10, 1 );
        add_action( 'ltms_rnt_rejected',                      [ self::class, 'handle_rnt_rejected'          ], 10, 2 );
        add_action( 'ltms_rnt_expired',                       [ self::class, 'handle_rnt_expired'           ], 10, 2 );

        // CRON-CRASH-1 FIX (Task 57-E): Recover stuck cron locks on every
        // admin page load. Low overhead (single SELECT on options table) and
        // ensures that if a cron process dies (PHP fatal, OOM, DB timeout),
        // its lock is force-released within ~30 minutes instead of waiting
        // for the transient TTL to expire (which can be up to 1 hour).
        add_action( 'admin_init', [ self::class, 'recover_interrupted_crons' ] );

        self::schedule_jobs();
    }

    private static function schedule_jobs(): void {
        // CRON-AUDIT-2026-12-05: hooks legacy sin receptor en todo el código.
        // No deben seguir ocupando WP-Cron en producción.
        foreach ( [ 'ltms_retention_sweep', 'ltms_daily_maintenance' ] as $legacy_hook ) {
            $legacy_timestamp = wp_next_scheduled( $legacy_hook );
            if ( $legacy_timestamp ) {
                wp_unschedule_event( $legacy_timestamp, $legacy_hook );
            }
        }

        $jobs = [
            'ltms_cron_cleanup_pending_bookings' => [ 'every_30_minutes', null ],
            'ltms_cron_send_checkin_reminders'   => [ 'daily',            '10:00:00' ],
            'ltms_cron_balance_due_reminders'    => [ 'daily',            '09:00:00' ],
            'ltms_cron_auto_checkout'            => [ 'daily',            '12:00:00' ],
            // INT-BUG-7 FIX: removed duplicate 'ltms_cron_check_rnt_expiry' (weekly).
            // The canonical cron is 'ltms_check_rnt_expiry' (daily), registered in
            // class-ltms-kernel.php and class-ltms-activator.php (Task 55-D INT-BUG-4 fix).
            // Keeping both caused the same handler to fire on two different schedules.
            'ltms_cron_release_booking_deposits' => [ 'daily',            '08:00:00' ],
        ];
        foreach ( $jobs as $hook => $config ) {
            if ( ! wp_next_scheduled( $hook ) ) {
                $ts = $config[1] ? strtotime( gmdate( 'Y-m-d' ) . ' ' . $config[1] ) : time();
                wp_schedule_event( $ts, $config[0], $hook );
            }
        }

        self::schedule_compliance_jobs();
    }

    /** CRON-AUDIT-2026-12-05: intervalos persistentes, no solo en activation. */
    public static function register_custom_schedules( array $schedules ): array {
        if ( ! isset( $schedules['monthly'] ) ) {
            $schedules['monthly'] = [ 'interval' => 30 * DAY_IN_SECONDS, 'display' => __( 'Once Monthly', 'ltms' ) ];
        }
        if ( ! isset( $schedules['yearly'] ) ) {
            $schedules['yearly'] = [ 'interval' => 365 * DAY_IN_SECONDS, 'display' => __( 'Once Yearly', 'ltms' ) ];
        }
        return $schedules;
    }

    /** CRON-AUDIT-2026-12-05: single events calendario, sin deriva 30/365 días. */
    private static function schedule_compliance_jobs(): void {
        // v2 = single events calendario. El booleano previo queda obsoleto y
        // permite migrar también instalaciones del primer hotfix.
        $calendar_version = (int) get_option( 'ltms_calendar_cron_migrated', 0 );
        $migration_ok     = true;

        foreach ( [ 'monthly' => 'ltms_monthly_cron', 'yearly' => 'ltms_yearly_cron' ] as $recurrence => $hook ) {
            $next = wp_next_scheduled( $hook );
            if ( $next && $next <= time() ) {
                // La ocurrencia debida se conserva. WP puede reagendar el
                // recurrente antes del listener 999; ese listener lo reemplaza.
                continue;
            }
            if ( $next && $calendar_version >= 2 ) {
                continue;
            }

            $migration_ok = self::schedule_next_compliance_event( $recurrence, $hook, true ) && $migration_ok;
        }

        if ( $migration_ok ) {
            update_option( 'ltms_calendar_cron_migrated', 2, false );
        }
    }

    public static function reschedule_monthly_cron(): void {
        self::schedule_next_compliance_event( 'monthly', 'ltms_monthly_cron', true );
    }

    public static function reschedule_yearly_cron(): void {
        self::schedule_next_compliance_event( 'yearly', 'ltms_yearly_cron', true );
    }

    private static function schedule_next_compliance_event( string $recurrence, string $hook, bool $replace_existing ): bool {
        $next = wp_next_scheduled( $hook );
        if ( $next && ! $replace_existing ) {
            return true;
        }
        if ( $next && ! wp_unschedule_event( $next, $hook ) ) {
            // No marcar migración ni crear un duplicado si el recurrente sigue vivo.
            update_option( 'ltms_calendar_cron_migrated', 0, false );
            return false;
        }

        $scheduled = wp_schedule_single_event( self::next_compliance_timestamp( $recurrence ), $hook );
        if ( $scheduled === false || ( function_exists( 'is_wp_error' ) && is_wp_error( $scheduled ) ) ) {
            update_option( 'ltms_calendar_cron_migrated', 0, false );
            return false;
        }
        return true;
    }

    private static function next_compliance_timestamp( string $recurrence ): int {
        $is_yearly = 'yearly' === $recurrence;
        $base      = $is_yearly ? gmdate( 'Y-01-01' ) : gmdate( 'Y-m-01' );
        $time      = $is_yearly ? '04:30:00' : '03:30:00';
        $timestamp = strtotime( $base . ' ' . $time );
        if ( $timestamp <= time() ) {
            $timestamp = strtotime( $is_yearly ? '+1 year' : '+1 month', $timestamp );
        }
        return $timestamp;
    }

    // ── ME-1/ME-2/CRON-CRASH-1 (Task 57-E): Locking + recovery helpers ────

    /**
     * Acquire a cron lock for the given hook name.
     *
     * ME-1: prevents overlapping runs when a long cron job is already in
     *       progress (WP's native 60s lock is insufficient for batches that
     *       take several minutes).
     * ME-2: if a lock exists AND is older than 1 hour, the cron is considered
     *       stuck (likely a PHP fatal or DB timeout) and the lock is
     *       force-released so this run can proceed.
     *
     * Two transients are used:
     *   - `ltms_cron_lock_<hook>`       — 30 min TTL, presence = "running".
     *   - `ltms_cron_lock_<hook>_time`  — 1 hour TTL, stores acquisition timestamp.
     * The timestamp transient has a LONGER TTL than the lock itself so that
     * we can detect "stuck" crons AFTER the lock transient has expired
     * naturally but BEFORE the timestamp transient expires.
     *
     * @param string $hook_name Cron hook name (e.g. 'ltms_clean_logs').
     * @return bool True if the lock was acquired, false if another run is in progress.
     */
    private static function acquire_lock( string $hook_name ): bool {
        $lock_key = 'ltms_cron_lock_' . $hook_name;
        if ( ! self::atomic_lock_acquire( $lock_key, 30 * MINUTE_IN_SECONDS ) ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::info(
                    'CRON_SKIPPED',
                    sprintf( 'Cron already running: %s', $hook_name )
                );
            }
            return false;
        }

        set_transient( $lock_key . '_time', time(), HOUR_IN_SECONDS );
        return true;
    }

    /**
     * CRON-AUDIT-P2: lock realmente atómico en wp_options. option_name tiene
     * índice UNIQUE; rows_affected distingue INSERT(1), reemplazo expirado(2)
     * y lock vigente(0). Nunca adquirir si la consulta falla.
     */
    public static function atomic_lock_acquire( string $lock_key, int $ttl ): bool {
        global $wpdb;
        $now = time();
        $option_name = '_transient_' . $lock_key;
        $result = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
             VALUES (%s, %s, 'no')
             ON DUPLICATE KEY UPDATE option_value = IF(
                 CAST(option_value AS UNSIGNED) < %d,
                 VALUES(option_value),
                 option_value
             )",
            $option_name,
            (string) $now,
            $now - $ttl
        ) );

        if ( $result === false ) {
            error_log( 'LTMS Cron: atomic lock DB failure — ' . $lock_key . ' — ' . $wpdb->last_error );
            return false;
        }

        return in_array( (int) $wpdb->rows_affected, [ 1, 2 ], true );
    }

    public static function atomic_lock_release( string $lock_key ): void {
        delete_option( '_transient_' . $lock_key );
    }

    /**
     * Release the cron lock for the given hook name.
     *
     * Called from a `finally` block so the lock is always released even if
     * the cron job throws an uncaught exception.
     *
     * @param string $hook_name Cron hook name.
     * @return void
     */
    private static function release_lock( string $hook_name ): void {
        $lock_key = 'ltms_cron_lock_' . $hook_name;
        self::atomic_lock_release( $lock_key );
        delete_transient( $lock_key . '_time' );
    }

    /**
     * CRON-CRASH-1 FIX (Task 57-E): Recover interrupted crons.
     *
     * Scans all `ltms_cron_lock_*` transients in the options table and
     * force-releases any whose stored timestamp is older than 30 minutes
     * (stuck). Logs a CRITICAL alert for each. Hooked to `admin_init` so it
     * runs on every admin page load — low overhead (single indexed SELECT)
     * and ensures crashed cron processes don't block subsequent runs.
     *
     * Why 30 min for recovery vs 1 hour for in-flight force-acquire (ME-2)?
     * The lock transient itself has a 30 min TTL. After 30 min, the lock
     * expires naturally — but the lock_time transient (1h TTL) survives, so
     * we can still detect "this cron ran 31+ min ago and never released".
     * Recovery at 30 min catches crons that crashed after their lock expired
     * naturally but before the lock_time transient expired.
     *
     * @return void
     */
    public static function recover_interrupted_crons(): void {
        global $wpdb;

        // Find all lock-related transients (NOT their timeout rows).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
        $lock_rows = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options}
                 WHERE option_name LIKE %s
                   AND option_name NOT LIKE %s",
                $wpdb->esc_like( '_transient_ltms_cron_lock_' ) . '%',
                $wpdb->esc_like( '_transient_timeout_ltms_cron_lock_' ) . '%'
            )
        );

        if ( ! $lock_rows ) {
            return;
        }

        $stuck_threshold = 30 * MINUTE_IN_SECONDS;
        $now             = time();
        $processed       = []; // dedupe by hook name.

        foreach ( $lock_rows as $option_name ) {
            // option_name is '_transient_ltms_cron_lock_<hook>' or
            // '_transient_ltms_cron_lock_<hook>_time'.
            $suffix = substr( $option_name, strlen( '_transient_ltms_cron_lock_' ) );
            $hook_name = ( substr( $suffix, -5 ) === '_time' )
                ? substr( $suffix, 0, -5 )
                : $suffix;

            if ( isset( $processed[ $hook_name ] ) ) {
                continue;
            }
            $processed[ $hook_name ] = true;

            // The lock_time transient stores the acquisition timestamp.
            $lock_time = (int) get_transient( 'ltms_cron_lock_' . $hook_name . '_time' );
            if ( ! $lock_time ) {
                continue;
            }

            $age = $now - $lock_time;
            if ( $age > $stuck_threshold ) {
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::critical(
                        'CRON_STUCK',
                        sprintf(
                            'Cron lock for "%s" stuck for %d min (>30 min threshold), force-releasing.',
                            $hook_name,
                            (int) ( $age / 60 )
                        )
                    );
                } else {
                    error_log( sprintf(
                        'LTMS Cron: stuck lock for "%s" released after %d min',
                        $hook_name,
                        (int) ( $age / 60 )
                    ) );
                }
                delete_transient( 'ltms_cron_lock_' . $hook_name );
                delete_transient( 'ltms_cron_lock_' . $hook_name . '_time' );
            }
        }
    }

    // ── Cron job handlers ───────────────────────────────────────────────

    /** Cron 1: Libera slots de reservas pending > 30 min sin pago. */
    public static function cleanup_pending_bookings(): void {
        // ME-1/ME-3 (Task 57-E): cron lock + raise time/memory limits.
        if ( ! self::acquire_lock( 'ltms_cron_cleanup_pending_bookings' ) ) {
            return;
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'cron' );
        }

        try {
            if ( class_exists( 'LTMS_Booking_Manager' ) ) {
                LTMS_Booking_Manager::cleanup_pending_bookings();
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: cleanup_pending_bookings — ' . $e->getMessage() );
        } finally {
            self::release_lock( 'ltms_cron_cleanup_pending_bookings' );
        }
    }

    /** Cron 2: Recordatorios de check-in (48h antes). */
    public static function send_checkin_reminders(): void {
        global $wpdb;
        try {
            $hours       = (int) LTMS_Core_Config::get( 'ltms_booking_checkin_reminder_hours', 48 );
            $target_date = gmdate( 'Y-m-d', strtotime( "+{$hours} hours" ) );
            $bookings    = $wpdb->get_results(
                $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}lt_bookings WHERE checkin_date = %s AND status = 'confirmed'", $target_date ),
                ARRAY_A
            ) ?: [];
            foreach ( $bookings as $booking ) {
                do_action( 'ltms_send_booking_checkin_reminder', $booking );
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: send_checkin_reminders — ' . $e->getMessage() );
        }
    }

    /** Cron 3: Saldo pendiente que vence en 7 días. */
    public static function balance_due_reminders(): void {
        global $wpdb;
        try {
            $bookings = $wpdb->get_results(
                "SELECT * FROM {$wpdb->prefix}lt_bookings WHERE payment_mode = 'deposit' AND status = 'confirmed' AND balance_amount > 0 AND checkin_date = DATE_ADD(CURDATE(), INTERVAL 7 DAY)",
                ARRAY_A
            ) ?: [];
            foreach ( $bookings as $booking ) {
                do_action( 'ltms_send_booking_balance_reminder', $booking );
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: balance_due_reminders — ' . $e->getMessage() );
        }
    }

    /** Cron 4: Auto check-out para reservas pasadas. */
    public static function auto_checkout(): void {
        global $wpdb;
        try {
            // v2.9.133 CYBER-AUDIT: this query has NO user input — all values are
            // hardcoded SQL constants (status strings, CURDATE(), NOW()). Safe.
            $wpdb->query( "UPDATE {$wpdb->prefix}lt_bookings SET status = 'checked_out', updated_at = NOW() WHERE checkout_date < CURDATE() AND status = 'checked_in'" );
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: auto_checkout — ' . $e->getMessage() );
        }
    }

    /** Cron 5: Verifica vencimiento de RNT. */
    public static function check_rnt_expiry(): void {
        try {
            if ( class_exists( 'LTMS_Business_Tourism_Compliance' ) ) {
                LTMS_Business_Tourism_Compliance::check_rnt_expiry();
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: check_rnt_expiry — ' . $e->getMessage() );
        }
    }

    /** Cron 8: Sincroniza facturas pendientes con Siigo. */
    public static function sync_siigo(): void {
        global $wpdb;
        try {
            // Dispatch pending ltms_sync_siigo_invoice jobs from job queue
            $jobs = $wpdb->get_results(
                "SELECT * FROM {$wpdb->prefix}lt_job_queue
                 WHERE hook = 'ltms_sync_siigo_invoice' AND status = 'pending'
                 ORDER BY priority ASC, scheduled_at ASC LIMIT 20",
                ARRAY_A
            ) ?: [];

            foreach ( $jobs as $job ) {
                try {
                    // M-116: Atomic claim for siigo sync jobs
                    $claimed = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        "UPDATE `{$wpdb->prefix}lt_job_queue`
                         SET status = 'processing', started_at = %s, attempts = attempts + 1
                         WHERE id = %d AND status = 'pending'",
                        current_time( 'mysql' ),
                        (int) $job['id']
                    ) );
                    if ( ! $claimed ) {
                        continue;
                    }
                    $args = $job['args'] ? json_decode( $job['args'], true ) : [];
                    do_action( 'ltms_sync_siigo_invoice', $args );
                    $wpdb->update(
                        $wpdb->prefix . 'lt_job_queue',
                        [ 'status' => 'completed', 'completed_at' => current_time( 'mysql' ) ],
                        [ 'id' => (int) $job['id'] ],
                        [ '%s', '%s' ],
                        [ '%d' ]
                    );
                } catch ( \Throwable $inner ) {
                    $max = (int) $job['max_attempts'];
                    $att = (int) $job['attempts'] + 1;
                    $wpdb->update(
                        $wpdb->prefix . 'lt_job_queue',
                        [
                            'status'        => $att >= $max ? 'failed' : 'pending',
                            'error_message' => $inner->getMessage(),
                        ],
                        [ 'id' => (int) $job['id'] ],
                        [ '%s', '%s' ],
                        [ '%d' ]
                    );
                    error_log( 'LTMS Cron: sync_siigo job #' . $job['id'] . ' — ' . $inner->getMessage() );
                }
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: sync_siigo — ' . $e->getMessage() );
        }
    }

    /** Cron 9: Verifica integridad de comisiones y wallets vs transacciones WC. */
    public static function integrity_check(): void {
        global $wpdb;

        // ME-1/ME-3 (Task 57-E): cron lock + raise time/memory limits.
        if ( ! self::acquire_lock( 'ltms_integrity_check' ) ) {
            return;
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'cron' );
        }

        try {
            // CRON-CRASH-2 (Task 57-E): Resume capability for batch integrity
            // check. If a previous run crashed mid-batch, the progress
            // transient stores the last commission ID processed; we resume
            // from there instead of re-querying from scratch.
            $progress_key = 'ltms_cron_progress_ltms_integrity_check';
            $last_id      = (int) get_transient( $progress_key );

            // CRON-AUDIT-2026-12-05: no consultar wp_posts. Con HPOS los pedidos
            // viven en wc_orders y el LEFT JOIN anterior marcaba pedidos válidos
            // como huérfanos. wc_get_order() es compatible con ambos storage modes.
            if ( ! function_exists( 'wc_get_order' ) ) {
                throw new \RuntimeException( 'INTEGRITY_CHECK: WooCommerce order API no disponible; revisión abortada sin cambios.' );
            }

            $candidates = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, order_id FROM {$wpdb->prefix}lt_commissions
                     WHERE status = 'pending' AND id > %d ORDER BY id ASC LIMIT 200",
                    $last_id
                ),
                ARRAY_A
            ) ?: [];

            if ( empty( $candidates ) ) {
                delete_transient( $progress_key );
                LTMS_Core_Logger::info( 'INTEGRITY_CHECK', 'Sin anomalías detectadas.' );
                return;
            }

            $reversed = 0;
            foreach ( $candidates as $candidate ) {
                $commission_id = (int) $candidate['id'];
                $order         = wc_get_order( (int) $candidate['order_id'] );
                $status        = $order ? strtolower( (string) $order->get_status() ) : '';
                $status        = str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;

                if ( $order && ! in_array( $status, [ 'cancelled', 'trash', 'failed' ], true ) ) {
                    set_transient( $progress_key, $commission_id, DAY_IN_SECONDS );
                    continue;
                }

                $updated = $wpdb->update(
                    $wpdb->prefix . 'lt_commissions',
                    [ 'status' => 'reversed' ],
                    [ 'id' => $commission_id ],
                    [ '%s' ],
                    [ '%d' ]
                );
                if ( $updated === false ) {
                    throw new \RuntimeException( "INTEGRITY_CHECK: no se pudo revertir comisión #{$commission_id}: {$wpdb->last_error}" );
                }
                if ( $updated > 0 ) {
                    $reversed++;
                }
                set_transient( $progress_key, $commission_id, DAY_IN_SECONDS );
            }

            if ( $reversed > 0 ) {
                LTMS_Core_Logger::warning(
                    'INTEGRITY_CHECK',
                    sprintf( '%d comisiones huérfanas marcadas como reversed.', $reversed )
                );
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: integrity_check — ' . $e->getMessage() );
        } finally {
            self::release_lock( 'ltms_integrity_check' );
        }
    }

    /** Cron 10: Elimina logs antiguos según la política de retención configurada. */
    public static function clean_logs(): void {
        global $wpdb;

        // ME-1/ME-3 (Task 57-E): cron lock + raise time/memory limits.
        // clean_logs runs a single DELETE but on tables that can grow to
        // millions of rows; lock prevents overlap with concurrent runs.
        if ( ! self::acquire_lock( 'ltms_clean_logs' ) ) {
            return;
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'cron' );
        }

        try {
            $retention_days = (int) LTMS_Core_Config::get( 'ltms_log_retention_days', 90 );
            $deleted = $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->prefix}lt_audit_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
                    $retention_days
                )
            );
            LTMS_Core_Logger::info(
                'CLEAN_LOGS',
                sprintf( 'Audit logs eliminados: %d (retención: %d días).', (int) $deleted, $retention_days )
            );

            // RET-BUG-1 FIX: Per-level retention for lt_logs (SAGRILAFT compliance).
            // SECURITY logs must be retained 7 years; DEBUG only 7 days, etc.
            $per_level_retention = [
                'DEBUG'    => (int) LTMS_Core_Config::get( 'ltms_log_retention_debug', 7 ),
                'INFO'     => (int) LTMS_Core_Config::get( 'ltms_log_retention_info', 30 ),
                'WARNING'  => (int) LTMS_Core_Config::get( 'ltms_log_retention_warning', 90 ),
                'ERROR'    => (int) LTMS_Core_Config::get( 'ltms_log_retention_error', 365 ),
                'CRITICAL' => (int) LTMS_Core_Config::get( 'ltms_log_retention_critical', 1825 ), // 5 years
                'SECURITY' => (int) LTMS_Core_Config::get( 'ltms_log_retention_security', 2555 ), // 7 years (SAGRILAFT)
            ];

            $logs_table = $wpdb->prefix . 'lt_logs';
            // Check if lt_logs table exists (graceful degradation)
            $table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs_table ) );
            if ( $table_exists ) {
                $total_logs_deleted = 0;
                foreach ( $per_level_retention as $level => $days ) {
                    $result = $wpdb->query(
                        $wpdb->prepare(
                            "DELETE FROM {$logs_table} WHERE level = %s AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)",
                            $level,
                            $days
                        )
                    );
                    if ( $result !== false ) {
                        $total_logs_deleted += (int) $result;
                    }
                }
                if ( $total_logs_deleted > 0 ) {
                    LTMS_Core_Logger::info(
                        'CLEAN_LOGS_PER_LEVEL',
                        sprintf( 'Logs eliminados por nivel: %d (DEBUG 7d, INFO 30d, WARN 90d, ERR 365d, CRIT 5y, SEC 7y).', $total_logs_deleted )
                    );
                }
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: clean_logs — ' . $e->getMessage() );
        } finally {
            self::release_lock( 'ltms_clean_logs' );
        }
    }

    /** Cron 11: Procesa la cola de jobs pendientes (genérico). */
    public static function process_job_queue(): void {
        global $wpdb;

        // ME-1/ME-3 (Task 57-E): cron lock + raise time/memory limits.
        if ( ! self::acquire_lock( 'ltms_process_job_queue' ) ) {
            return;
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'cron' );
        }

        try {
            $jobs = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}lt_job_queue
                     WHERE status = 'pending' AND scheduled_at <= %s
                     ORDER BY priority ASC, scheduled_at ASC LIMIT 10",
                    current_time( 'mysql' )
                ),
                ARRAY_A
            ) ?: [];

            foreach ( $jobs as $job ) {
                // Skip siigo jobs — handled by sync_siigo cron
                if ( 'ltms_sync_siigo_invoice' === $job['hook'] ) {
                    continue;
                }
                try {
                    // M-116: Atomic claim — only proceed if we can transition from pending→processing.
                    // Prevents double-execution when two cron workers run concurrently.
                    $claimed = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        "UPDATE `{$wpdb->prefix}lt_job_queue`
                         SET status = 'processing', started_at = %s, attempts = attempts + 1
                         WHERE id = %d AND status = 'pending'",
                        current_time( 'mysql' ),
                        (int) $job['id']
                    ) );
                    if ( ! $claimed ) {
                        continue; // Another worker already claimed this job
                    }
                    $args = $job['args'] ? json_decode( $job['args'], true ) : [];
                    do_action( $job['hook'], $args );
                    $is_credit_note = in_array( $job['hook'], [ 'ltms_sync_alegra_credit_note', 'ltms_sync_siigo_credit_note' ], true );
                    $completion = [ 'status' => 'completed', 'completed_at' => current_time( 'mysql' ) ];
                    $formats    = [ '%s', '%s' ];
                    if ( $is_credit_note ) {
                        $completion['error_message'] = null;
                        $formats[] = '%s';
                    }
                    $wpdb->update(
                        $wpdb->prefix . 'lt_job_queue',
                        $completion,
                        [ 'id' => (int) $job['id'] ],
                        $formats,
                        [ '%d' ]
                    );
                } catch ( \Throwable $inner ) {
                    $max = (int) $job['max_attempts'];
                    $att = (int) $job['attempts'] + 1;
                    $is_credit_note = in_array( $job['hook'], [ 'ltms_sync_alegra_credit_note', 'ltms_sync_siigo_credit_note' ], true );
                    $terminal = $is_credit_note && in_array( (int) $inner->getCode(), [ 400, 401, 403, 422 ], true );
                    $retry = [
                        'status'        => $terminal || $att >= $max ? 'failed' : 'pending',
                        'error_message' => $inner->getMessage(),
                    ];
                    $formats = [ '%s', '%s' ];
                    if ( $is_credit_note && 'pending' === $retry['status'] ) {
                        $delays = [ 1 => 300, 2 => 900, 3 => 3600, 4 => 10800 ];
                        $retry['scheduled_at'] = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) + ( $delays[ $att ] ?? 10800 ) );
                        $formats[] = '%s';
                    }
                    $wpdb->update(
                        $wpdb->prefix . 'lt_job_queue',
                        $retry,
                        [ 'id' => (int) $job['id'] ],
                        $formats,
                        [ '%d' ]
                    );
                    if ( $is_credit_note && 'failed' === $retry['status'] ) {
                        LTMS_Core_Logger::critical(
                            'CREDIT_NOTE_JOB_MANUAL_REVIEW',
                            sprintf( 'Job #%d hook %s agotó reintentos o requiere decisión manual: %s', (int) $job['id'], $job['hook'], $inner->getMessage() )
                        );
                    }
                    error_log( 'LTMS Cron: job_queue hook=' . $job['hook'] . ' — ' . $inner->getMessage() );
                }
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: process_job_queue — ' . $e->getMessage() );
        } finally {
            self::release_lock( 'ltms_process_job_queue' );
        }
    }

    /**
     * Cron 12: Envía notificaciones en cola (email/push/whatsapp pendientes).
     *
     * La tabla lt_notifications no tiene status — identifica notificaciones
     * no enviadas por sent_at IS NULL y las despacha vía do_action.
     */
    public static function send_notifications(): void {
        global $wpdb;

        // ME-1/ME-3 (Task 57-E): cron lock + raise time/memory limits.
        if ( ! self::acquire_lock( 'ltms_send_notifications' ) ) {
            return;
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'cron' );
        }

        try {
            // CRON-CRASH-2 (Task 57-E): Resume capability. If a previous run
            // crashed mid-batch, the progress transient stores the last
            // notification ID processed; we resume from there instead of
            // re-querying from scratch.
            $progress_key = 'ltms_cron_progress_ltms_send_notifications';
            $last_id      = (int) get_transient( $progress_key );

            // Notificaciones aún no enviadas (sent_at IS NULL) creadas hace > 1 min
            // para evitar doble-envío en requests concurrentes.
            $notifications = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}lt_notifications
                     WHERE sent_at IS NULL
                       AND channel != 'inapp'
                       AND id > %d
                       AND created_at < DATE_SUB(NOW(), INTERVAL 1 MINUTE)
                     ORDER BY id ASC LIMIT 50",
                    $last_id
                ),
                ARRAY_A
            ) ?: [];

            if ( empty( $notifications ) ) {
                // Batch complete — clear progress so next run starts fresh.
                delete_transient( $progress_key );
                return;
            }

            foreach ( $notifications as $notif ) {
                try {
                    // CRON-AUDIT-2026-12-05: claim atómico. No despachar si el
                    // UPDATE falla o si otro worker ya marcó sent_at.
                    $claimed = $wpdb->query( $wpdb->prepare(
                        "UPDATE {$wpdb->prefix}lt_notifications SET sent_at = %s WHERE id = %d AND sent_at IS NULL",
                        current_time( 'mysql' ),
                        (int) $notif['id']
                    ) );
                    if ( $claimed === false ) {
                        error_log( 'LTMS Cron: send_notifications claim #' . $notif['id'] . ' — ' . $wpdb->last_error );
                        continue;
                    }
                    if ( (int) $claimed !== 1 ) {
                        continue;
                    }
                    do_action( 'ltms_dispatch_notification', $notif );
                    // Record progress so a crash before batch end can resume.
                    set_transient( $progress_key, (int) $notif['id'], DAY_IN_SECONDS );
                } catch ( \Throwable $inner ) {
                    // Revertir sent_at para reintento en el próximo ciclo
                    $wpdb->update(
                        $wpdb->prefix . 'lt_notifications',
                        [ 'sent_at' => null ],
                        [ 'id' => (int) $notif['id'] ],
                        [ null ],
                        [ '%d' ]
                    );
                    error_log( 'LTMS Cron: send_notifications notif #' . $notif['id'] . ' — ' . $inner->getMessage() );
                }
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: send_notifications — ' . $e->getMessage() );
        } finally {
            self::release_lock( 'ltms_send_notifications' );
        }
    }

    /** Cron 7: Actualiza el estado de los envíos en tránsito consultando Heka y Aveonline.
     *
     * Busca órdenes WooCommerce con meta '_ltms_aveonline_tracking' o
     * '_ltms_absorbed_shipping_provider' = 'heka' que sigan en estado 'processing'
     * o 'shipped', consulta la API correspondiente y actualiza la orden.
     */
    public static function update_tracking(): void {
        try {
            if ( ! function_exists( 'wc_get_orders' ) ) {
                return;
            }

            // TS-BUG-3: Process in batches of 50 with pagination so orders
            // beyond the first page are not silently ignored.
            $page_size = 50;

            // LOG-MQ FIX (2026-11-27): wc_get_orders en WC 11.3.1 IGNORA
            // meta_query (verificado en producción: un EXISTS de meta inexistente
            // devolvía TODAS las órdenes del status). La query OR se divide en 2
            // consultas con args planos (que SÍ filtran — sondeado) + dedup por
            // ID, recolectando IDs primero y procesando después.
            $statuses        = [ 'processing', 'wc-shipped' ];
            $candidate_ids   = [];
            $meta_conditions = [
                [ 'meta_key' => '_ltms_aveonline_tracking' ],
                [ 'meta_key' => '_ltms_absorbed_shipping_provider', 'meta_value' => 'heka' ],
            ];

            foreach ( $meta_conditions as $condition ) {
                $offset = 0;
                while ( true ) {
                    $batch = wc_get_orders( array_merge(
                        [
                            'status' => $statuses,
                            'limit'  => $page_size,
                            'offset' => $offset,
                            'return' => 'ids',
                        ],
                        $condition
                    ) );

                    foreach ( $batch as $oid ) {
                        $candidate_ids[ (int) $oid ] = true;
                    }

                    if ( count( $batch ) < $page_size ) {
                        break;
                    }
                    $offset += $page_size;
                }
            }

            foreach ( array_keys( $candidate_ids ) as $order_id ) {
                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                    continue;
                }
                try {
                    self::process_tracking_for_order( $order );
                } catch ( \Throwable $inner ) {
                    error_log( 'LTMS Cron: update_tracking order #' . $order->get_id() . ' — ' . $inner->getMessage() );
                }
            }

            // TS-BUG-5: Detect shipments stuck >30 days in transit and log critical alert.
            self::detect_stuck_shipments();
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: update_tracking — ' . $e->getMessage() );
        }
    }

    /**
     * Processes a single order's tracking update.
     *
     * Extracted from update_tracking() so the main loop stays readable while
     * each order is handled in its own try/catch boundary.
     *
     * Fixes applied here:
     *   - TS-BUG-2: idempotency (skip when status unchanged).
     *   - TS-BUG-1: fire ltms_shipping_delivered/_returned/_lost/_failed
     *               for any carrier, not just Uber webhook.
     *   - TS-BUG-4: send customer + vendor email on status change.
     *
     * @param \WC_Order $order Order object.
     * @return void
     */
    private static function process_tracking_for_order( $order ): void {
        $provider        = $order->get_meta( '_ltms_absorbed_shipping_provider' );
        $aveonline_track = $order->get_meta( '_ltms_aveonline_tracking' );

        $new_status = '';
        $carrier    = '';
        $tracking_n = '';

        if ( $aveonline_track && class_exists( 'LTMS_Api_Factory' ) ) {
            /** @var \LTMS_Api_Aveonline $api */
            $api        = LTMS_Api_Factory::get( 'aveonline' );
            $result     = $api->track_shipment( $aveonline_track );
            $new_status = (string) ( $result['status'] ?? '' );
            $carrier    = 'aveonline';
            $tracking_n = $aveonline_track;
            $raw_result = $result;
        } elseif ( 'heka' === $provider && class_exists( 'LTMS_Api_Factory' ) ) {
            // LOG-F2 FIX (2026-11-27): la meta key tenía un sufijo "_number" que
            // no coincidía con la que escribe el listener order-paid — la rama
            // Heka leía SIEMPRE vacío y nunca consultaba la API: los pedidos Heka
            // no confirmaban entrega (hold desde fecha de pago, ventana de
            // disputas sin arrancar). Alineada con class-ltms-order-paid-listener.php.
            $tracking_number = $order->get_meta( '_ltms_heka_tracking' );
            if ( $tracking_number ) {
                /** @var \LTMS_Api_Heka $api */
                $api        = LTMS_Api_Factory::get( 'heka' );
                $result     = $api->track_shipment( $tracking_number );
                $new_status = (string) ( $result['status'] ?? '' );
                $carrier    = 'heka';
                $tracking_n = $tracking_number;
                $raw_result = $result;
            }
        } elseif ( 'uber_direct' === $provider && class_exists( 'LTMS_Api_Factory' ) ) {
            // SHP-UBR-002 FIX (AUDIT-SHIPPING-AVE-2026-12-28): la rama Uber NO
            // existía — el webhook de Uber era la única vía de actualización.
            // Si el webhook se perdía, el pedido quedaba atascado sin
            // auto-sanación (el cron de tracking no consultaba Uber). Fix:
            // agregar la rama con `get_delivery()` (misma que Aveonline/Heka).
            $delivery_id = $order->get_meta( '_ltms_uber_delivery_id' );
            if ( $delivery_id ) {
                /** @var \LTMS_Api_Uber $api */
                $api        = LTMS_Api_Factory::get( 'uber' );
                $result     = $api->get_delivery( $delivery_id );
                $new_status = (string) ( $result['status'] ?? '' );
                $carrier    = 'uber_direct';
                $tracking_n = (string) $delivery_id;
                $raw_result = $result;
            }
        } elseif ( '99envios' === $provider && class_exists( 'LTMS_Api_99Envios_Integration' ) ) {
            // 99EN-CRON FIX (AUDIT-SHIPPING-AVE-2026-12-30): la rama 99Envios NO
            // existía — el webhook no existe para 99Envios y el cron no lo
            // consultaba. Sin esto, los pedidos 99Envios nunca detectaban
            // entrega ni auto-sanación.
            $tracking_number = $order->get_meta( '_ltms_99envios_tracking' );
            if ( $tracking_number ) {
                /** @var \LTMS_Api_99Envios_Integration $api */
                $api        = LTMS_Api_Factory::get( '99envios_integration' );
                $result     = $api->track_shipment( $tracking_number );
                $new_status = (string) ( $result['status'] ?? '' );
                $carrier    = '99envios';
                $tracking_n = $tracking_number;
                $raw_result = $result;
            }
        }

        if ( '' === $new_status ) {
            return;
        }

        $order_id        = $order->get_id();
        $previous_status = (string) get_post_meta( $order_id, '_ltms_tracking_status', true );

        // TS-BUG-2: Idempotency — skip the order note, status transition,
        // lifecycle action and emails if the status has not changed since
        // the previous run. Prevents duplicate order notes every 30 min.
        if ( $previous_status === $new_status ) {
            return;
        }

        update_post_meta( $order_id, '_ltms_tracking_status', $new_status );
        update_post_meta( $order_id, '_ltms_tracking_updated_at', current_time( 'mysql', true ) );

        // RECONCILIATION FIX: sincronizar la trazabilidad local
        // `lt_aveonline_guias.estado` cuando el cron consulta el estado de una
        // guía de Aveonline. Antes la columna solo la tocaba el AJAX manual.
        if ( 'aveonline' === $carrier && $tracking_n && class_exists( 'LTMS_Business_Aveonline_Guias' ) ) {
            LTMS_Business_Aveonline_Guias::update_estado_by_numguia( $tracking_n, $new_status );
        }

        $order->add_order_note(
            sprintf(
                /* translators: 1: carrier name, 2: tracking number, 3: new status */
                __( '%1$s tracking %2$s — estado actualizado: %3$s', 'ltms' ),
                ucfirst( $carrier ),
                $tracking_n,
                sanitize_text_field( $new_status )
            )
        );

        // TS-BUG-1: Fire lifecycle actions for every carrier (Aveonline, Heka,
        // Deprisa), not just the Uber webhook. Consumer-protection holds for
        // cron-polled shipments are now released on delivery.
        $status_lower      = strtolower( $new_status );
        $delivered_markers = [ 'delivered', 'entregado', 'completed', 'delivered_to_recipient' ];
        $returned_markers  = [ 'returned', 'devuelto', 'return_to_sender' ];
        $lost_markers      = [ 'lost', 'perdido' ];
        $failed_markers    = [ 'delivery_failed', 'failed', 'no_entregado', 'undeliverable' ];

        if ( in_array( $status_lower, array_map( 'strtolower', $delivered_markers ), true ) ) {
            $already_fired = get_post_meta( $order_id, '_ltms_shipping_delivered_fired', true );
            if ( ! $already_fired ) {
                update_post_meta( $order_id, '_ltms_shipping_delivered_at', gmdate( 'Y-m-d H:i:s' ) );
                do_action( 'ltms_shipping_delivered', $order_id, $carrier );
                update_post_meta( $order_id, '_ltms_shipping_delivered_fired', true );
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::info(
                        'TRACKING_DELIVERED',
                        sprintf( 'Order #%d marked delivered via cron (%s)', $order_id, $carrier )
                    );
                }
                if ( 'completed' !== $order->get_status() ) {
                    $order->update_status(
                        'completed',
                        sprintf(
                            /* translators: %s: carrier name */
                            __( 'Entregado vía %s.', 'ltms' ),
                            ucfirst( $carrier )
                        )
                    );
                }
            }
        } elseif ( in_array( $status_lower, array_map( 'strtolower', $returned_markers ), true ) ) {
            do_action( 'ltms_shipping_returned', $order_id, $carrier );
        } elseif ( in_array( $status_lower, array_map( 'strtolower', $lost_markers ), true ) ) {
            do_action( 'ltms_shipping_lost', $order_id, $carrier );
        } elseif ( in_array( $status_lower, array_map( 'strtolower', $failed_markers ), true ) ) {
            do_action( 'ltms_shipping_failed', $order_id, $carrier );
        }

        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::info(
                'TRACKING_STATUS_CHANGED',
                sprintf(
                    'Order #%d tracking changed: %s -> %s (%s)',
                    $order_id,
                    $previous_status ?: '(none)',
                    $new_status,
                    $carrier
                ),
                [
                    'order_id'        => $order_id,
                    'carrier'         => $carrier,
                    'previous_status' => $previous_status,
                    'new_status'      => $new_status,
                ]
            );
        }

        // TS-BUG-4: Notify customer and vendor on status change.
        self::notify_tracking_change( $order, $new_status, $carrier );

        // SHP-COST-001 FIX (AUDIT-SHIPPING-AVE-2026-12-28): capturar el costo
        // real del carrier desde la respuesta de tracking → marcar el entry
        // del Shipping Cost Ledger como 'invoiced'. El campo del costo varía
        // por carrier: Aveonline usa 'billing.totalflete' (ya capturado en
        // AVW-002), Heka puede usar 'cost'/'total_cost', Uber usa 'fee'
        // (centavos) + 'currency_code'. Se captura defensivamente.
        if ( isset( $raw_result ) && is_array( $raw_result ) && class_exists( 'LTMS_Shipping_Cost_Ledger' ) ) {
            $real_cost = 0.0;

            // Uber Direct: fee en centavos.
            if ( 'uber_direct' === $carrier && isset( $raw_result['fee'] ) ) {
                $fee = (float) $raw_result['fee'];
                // Uber Direct devuelve fee en centavos de la moneda local.
                $real_cost = $fee > 1000 ? $fee / 100 : $fee;
            }

            // Heka: capturar defensivamente (campo desconocido hasta verificar API).
            if ( 'heka' === $carrier ) {
                foreach ( [ 'cost', 'total_cost', 'shipping_cost', 'total' ] as $field ) {
                    if ( isset( $raw_result[ $field ] ) && is_numeric( $raw_result[ $field ] ) && (float) $raw_result[ $field ] > 0 ) {
                        $real_cost = (float) $raw_result[ $field ];
                        break;
                    }
                }
            }

            if ( $real_cost > 0 ) {
                $billing_ref = (string) ( $raw_result['factura_ave_tn'] ?? '' );
                LTMS_Shipping_Cost_Ledger::mark_invoiced_from_carrier( $order_id, $real_cost, $billing_ref );
            }
        }

        $order->save();

        // TRACKING-SYNC FIX (AUDIT-SHIPPING-AVE-2026-12-30): actualizar metas
        // genéricas para el buyer tracking (/seguimiento/) — NADIE las escribía
        // para Heka/Uber/99Envios, el comprador veía "sin información".
        if ( class_exists( 'LTMS_Vendor_Shipments' ) ) {
            LTMS_Vendor_Shipments::sync_generic_tracking_metas( $order );
        }
    }

    /**
     * Sends customer + vendor email notifications when tracking status changes.
     *
     * TS-BUG-4: previously the cron-pulled status updates were silent —
     * neither customers nor vendors learned about delivery / failed / returned
     * transitions until they manually checked the order.
     *
     * @param \WC_Order $order      Order object.
     * @param string    $new_status New tracking status (raw carrier string).
     * @param string    $carrier    Carrier slug (aveonline|heka).
     * @return void
     */
    private static function notify_tracking_change( $order, string $new_status, string $carrier ): void {
        $order_id = $order->get_id();
        $subject  = sprintf(
            /* translators: 1: site name, 2: order id */
            __( '[%1$s] Pedido #%2$d — actualización de envío', 'ltms' ),
            wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
            $order_id
        );

        $body = sprintf(
            /* translators: 1: order id, 2: carrier, 3: new status */
            __( "Actualización del envío del pedido #%1\$d.\nTransportadora: %2\$s\nEstado: %3\$s\n", 'ltms' ),
            $order_id,
            ucfirst( $carrier ),
            $new_status
        );

        // Notify customer.
        $customer_email = '';
        $customer_id    = $order->get_customer_id();
        if ( $customer_id ) {
            $customer = get_userdata( $customer_id );
            if ( $customer && ! empty( $customer->user_email ) ) {
                $customer_email = $customer->user_email;
            }
        }
        if ( ! $customer_email ) {
            $customer_email = (string) $order->get_billing_email();
        }
        if ( $customer_email ) {
            wp_mail( $customer_email, $subject, $body );
        }

        // Notify vendor.
        $vendor_id = (int) get_post_meta( $order_id, '_ltms_vendor_id', true );
        if ( $vendor_id ) {
            $vendor = get_userdata( $vendor_id );
            if ( $vendor && ! empty( $vendor->user_email ) ) {
                wp_mail( $vendor->user_email, $subject, $body );
            }
        }
    }

    /**
     * Detects shipments stuck >30 days in transit and logs a critical alert.
     *
     * TS-BUG-5: previously no stuck shipment detection — orders lost in
     * transit were silently unflagged, holding vendor payouts indefinitely.
     *
     * Uses the `_ltms_tracking_status` / `_ltms_tracking_updated_at` meta
     * keys written by process_tracking_for_order(). "In transit" is matched
     * case-insensitively against a set of common carrier synonyms because
     * raw carrier strings are stored (status normalization is ME-3, out of
     * scope here).
     *
     * @return void
     */
    private static function detect_stuck_shipments(): int {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return 0;
        }

        $in_transit = [
            'in_transit',
            'en_camino',
            'en_transito',
            'enviado',
            'shipped',
            'picked_up',
            'recogido',
            'en_proceso_de_entrega',
            'out_for_delivery',
        ];

        // CRON-AUDIT-P2: wc_get_orders/get_meta funciona con posts y HPOS;
        // no usar wp_posts ni asumir que el meta_query de WC es confiable.
        $threshold  = time() - 30 * DAY_IN_SECONDS;
        $stuck      = 0;
        $offset     = 0;
        $page_size  = 50;
        $max_batches = 100;
        $truncated  = false;

        for ( $batch = 0; $batch < $max_batches; $batch++ ) {
            $orders = wc_get_orders( [
                'limit'  => $page_size,
                'offset' => $offset,
                'return' => 'objects',
            ] );
            if ( empty( $orders ) ) {
                break;
            }

            foreach ( $orders as $order ) {
                if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
                    continue;
                }
                $status = strtolower( (string) $order->get_meta( '_ltms_tracking_status' ) );
                if ( ! in_array( $status, $in_transit, true ) ) {
                    continue;
                }
                $updated = (string) $order->get_meta( '_ltms_tracking_updated_at' );
                if ( $updated !== '' && strtotime( $updated ) !== false && strtotime( $updated ) < $threshold ) {
                    $stuck++;
                }
            }

            if ( count( $orders ) < $page_size ) {
                break;
            }
            if ( $batch === $max_batches - 1 ) {
                $truncated = true;
            }
            $offset += $page_size;
        }

        if ( $truncated && class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::warning(
                'STUCK_SHIPMENTS_SCAN_LIMIT',
                sprintf( 'Escaneo de envíos atascados limitado a %d pedidos; revisar paginación manual.', $max_batches * $page_size )
            );
        }

        if ( $stuck > 0 && class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::critical(
                'STUCK_SHIPMENTS',
                sprintf( '%d shipments stuck >30 days in transit', $stuck ),
                [ 'count' => $stuck ]
            );
        }

        return $stuck;
    }

    /**
     * Cron 6: Libera depósito a billetera del vendedor tras ventana de disputa.
     *
     * CR-3 FIX (Task 57-E): Atomicity. Previously `Wallet::credit()` ran
     * BEFORE `$wpdb->update(status='completed')` — if the credit succeeded
     * but the status update failed (DB timeout, deadlock), the next cron
     * tick would re-credit (status was still 'checked_out') → double payout.
     *
     * Now we wrap the whole operation in a DB transaction:
     *   1. SELECT ... FOR UPDATE locks the booking row.
     *   2. UPDATE status='completed' FIRST (idempotency: another worker
     *      that finds status != 'checked_out' will SKIP).
     *   3. Only THEN credit the wallet. If credit throws, ROLLBACK undoes
     *      the status update so the next tick can retry safely.
     *   4. COMMIT.
     *
     * ME-1/ME-3 (Task 57-E): also acquires a cron lock + raises time/memory
     * limits so a long batch of deposits doesn't get killed mid-way by PHP.
     */
    public static function release_booking_deposits(): void {
        global $wpdb;

        // ME-1/ME-3 (Task 57-E): cron lock + raise time/memory limits.
        if ( ! self::acquire_lock( 'ltms_cron_release_booking_deposits' ) ) {
            return;
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'cron' );
        }

        $table = $wpdb->prefix . 'lt_bookings';

        try {
            $dispute_days = (int) LTMS_Core_Config::get( 'ltms_booking_dispute_window_days', 3 );
            // CR-3: fetch only the IDs of eligible bookings first — we re-read
            // each row inside the transaction with FOR UPDATE so the lock is
            // acquired precisely when we start processing, not when we list.
            $booking_ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT id FROM {$table}
                     WHERE status = 'checked_out'
                       AND deposit_amount > 0
                       AND checkout_date < DATE_SUB(CURDATE(), INTERVAL %d DAY)",
                    $dispute_days
                )
            ) ?: [];

            foreach ( $booking_ids as $booking_id ) {
                $booking_id = (int) $booking_id;
                try {
                    if ( class_exists( 'LTMS_Business_Wallet' ) ) {
                        LTMS_Business_Wallet::prepare_transaction();
                    }
                    $started = $wpdb->query( 'START TRANSACTION' );
                    if ( $started === false ) {
                        throw new \RuntimeException( 'BOOKING_DEPOSIT_START_FAILED: ' . $wpdb->last_error );
                    }

                    // CR-3: Lock the row AND verify it's still 'checked_out'.
                    // FOR UPDATE prevents another cron worker from reading the
                    // same row until we COMMIT/ROLLBACK.
                    $booking = $wpdb->get_row(
                        $wpdb->prepare(
                            "SELECT * FROM {$table} WHERE id = %d AND status = 'checked_out' FOR UPDATE",
                            $booking_id
                        ),
                        ARRAY_A
                    );

                    if ( ! $booking ) {
                        // Another worker already processed it, or status changed
                        // since we listed — nothing to do.
                        $wpdb->query( 'ROLLBACK' );
                        continue;
                    }

                    // CR-3: Mark as completed FIRST (idempotency guard).
                    // The WHERE clause `status = 'checked_out'` ensures only
                    // one worker can perform this transition; if 0 rows are
                    // affected, another worker beat us — ROLLBACK and skip.
                    $updated = $wpdb->update(
                        $table,
                        [
                            'status'     => 'completed',
                            'updated_at' => current_time( 'mysql' ),
                        ],
                        [
                            'id'     => $booking_id,
                            'status' => 'checked_out',
                        ],
                        [ '%s', '%s' ],
                        [ '%d', '%s' ]
                    );

                    if ( $updated === false || $updated === 0 ) {
                        // DR2-REVIEW-P1-03: false=error DB, 0=carrera perdida.
                        // En ambos casos: sin crédito ni hooks.
                        $wpdb->query( 'ROLLBACK' );
                        LTMS_Business_Wallet::rollback_transaction();
                        if ( $updated === false && class_exists( 'LTMS_Core_Logger' ) ) {
                            LTMS_Core_Logger::error(
                                'BOOKING_DEPOSIT_CLAIM_FAILED',
                                sprintf( 'Booking #%d: UPDATE de claim falló: %s', $booking_id, $wpdb->last_error )
                            );
                        }
                        continue;
                    }

                    // CR-3 + DEP-01 FIX (2026-12-01): usar credit_within_transaction()
                    // (NO Wallet::credit() que abre su propia tx y hace COMMIT implícito
                    // de la tx externa — OS-BUG-B). Con credit_within_transaction(),
                    // el status update Y el crédito se commitean/revierten JUNTOS:
                    // si el crédito falla, el ROLLBACK deshace AMBOS y el próximo
                    // tick reintenta (sin depósito perdido).
                    if ( class_exists( 'LTMS_Business_Wallet' ) && (float) $booking['deposit_amount'] > 0 ) {
                        LTMS_Business_Wallet::credit_within_transaction(
                            (int) $booking['vendor_id'],
                            (float) $booking['deposit_amount'],
                            sprintf( __( 'Depósito liberado - Reserva #%d', 'ltms' ), $booking_id ),
                            [
                                'type'       => 'booking_deposit_release',
                                'booking_id' => $booking_id,
                            ],
                            0,
                            '',
                            sprintf( 'booking_deposit_release_%d', $booking_id )
                        );
                    }

                    $committed = $wpdb->query( 'COMMIT' );
                    if ( $committed === false ) {
                        throw new \RuntimeException( 'BOOKING_DEPOSIT_COMMIT_UNKNOWN' );
                    }
                    LTMS_Business_Wallet::commit_transaction();

                    // Fire event AFTER commit so listeners see the final state.
                    do_action( 'ltms_booking_deposit_released', $booking_id, $booking );
                } catch ( \Throwable $inner ) {
                    // Roll back any in-flight transaction so the status update
                    // (if any) is undone — next cron tick will retry.
                    $rolled_back = $wpdb->query( 'ROLLBACK' );
                    LTMS_Business_Wallet::rollback_transaction();
                    if ( $rolled_back === false && class_exists( 'LTMS_Core_Logger' ) ) {
                        LTMS_Core_Logger::critical(
                            'BOOKING_DEPOSIT_ROLLBACK_FAILED',
                            sprintf( 'Booking #%d: ROLLBACK falló; reconciliación manual: %s', $booking_id, $inner->getMessage() )
                        );
                    }
                    if ( class_exists( 'LTMS_Core_Logger' ) ) {
                        LTMS_Core_Logger::error(
                            'DEPOSIT_RELEASE_FAILED',
                            sprintf( 'Booking #%d: %s', $booking_id, $inner->getMessage() ),
                            [ 'booking_id' => $booking_id ]
                        );
                    } else {
                        error_log( 'LTMS Cron: deposit release booking #' . $booking_id . ' — ' . $inner->getMessage() );
                    }
                }
            }
        } catch ( \Throwable $e ) {
            error_log( 'LTMS Cron: release_booking_deposits — ' . $e->getMessage() );
        } finally {
            self::release_lock( 'ltms_cron_release_booking_deposits' );
        }
    }

    // ── M-44: Handlers para hooks sin listener ────────────────────

    /**
     * Despacha una notificación según su canal (email, whatsapp, inapp, etc.).
     *
     * @param array $notif Fila de lt_notifications.
     */
    public static function handle_dispatch_notification( array $notif ): void {
        $channel = $notif['channel'] ?? 'inapp';
        $user_id = (int) ( $notif['user_id'] ?? 0 );

        if ( ! $user_id ) return;

        if ( 'email' === $channel ) {
            $user = get_userdata( $user_id );
            if ( $user && $user->user_email ) {
                wp_mail(
                    $user->user_email,
                    wp_strip_all_tags( $notif['title'] ?? '' ),
                    wp_kses_post( $notif['message'] ?? '' )
                );
            }
        }
        // inapp/push: ya está registrado en lt_notifications por el cron send_notifications.
        // whatsapp/sms: requiere integración externa — loguear para revisión manual.
        if ( in_array( $channel, [ 'whatsapp', 'sms' ], true ) ) {
            LTMS_Core_Logger::info(
                'NOTIFICATION_CHANNEL_PENDING',
                sprintf( 'Notificación #%d canal %s pendiente de integración externa', (int) $notif['id'], $channel ),
                [ 'user_id' => $user_id, 'type' => $notif['type'] ?? '' ]
            );
        }
    }

    /**
     * TRIB-CREDIT-NOTE-QUEUE-2026-12-11: productor único para notas Alegra/Siigo.
     * La deduplicación es durable por proveedor+refund_id y nunca ejecuta HTTP
     * síncrono desde woocommerce_order_refunded.
     */
    public static function enqueue_credit_note( string $provider, int $order_id, int $refund_id ): int {
        global $wpdb;
        if ( ! in_array( $provider, [ 'alegra', 'siigo' ], true ) || $order_id <= 0 || $refund_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
            return 0;
        }
        $refund = wc_get_order( $refund_id );
        if ( ! $refund || ! is_callable( [ $refund, 'get_amount' ] ) || abs( (float) $refund->get_amount() ) <= 0.0 ) {
            return 0;
        }
        $refund_date = current_time( 'Y-m-d' );
        if ( is_callable( [ $refund, 'get_date_created' ] ) ) {
            $date = $refund->get_date_created();
            if ( $date && is_callable( [ $date, 'format' ] ) ) {
                $refund_date = $date->format( 'Y-m-d' );
            }
        }

        $hook      = 'ltms_sync_' . $provider . '_credit_note';
        $lock_name = 'ltms_cn_enqueue_' . $provider . '_' . $refund_id;
        $locked    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
        if ( (int) $locked !== 1 ) {
            if ( class_exists( 'LTMS_Core_Logger' ) ) {
                LTMS_Core_Logger::critical( 'CREDIT_NOTE_ENQUEUE_LOCK_FAILED', sprintf( 'No se pudo encolar nota %s para refund #%d.', $provider, $refund_id ) );
            }
            return 0;
        }
        try {
            $table = $wpdb->prefix . 'lt_job_queue';
            $existing = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM `{$table}`
                 WHERE hook = %s AND JSON_UNQUOTE(JSON_EXTRACT(args, '$.refund_id')) = %d
                 ORDER BY id ASC LIMIT 1",
                $hook,
                $refund_id
            ) );
            if ( $existing > 0 ) {
                return $existing;
            }
            $args = [
                'order_id'    => $order_id,
                'refund_id'   => $refund_id,
                'refund_date' => $refund_date,
            ];
            $inserted = $wpdb->insert(
                $table,
                [
                    'hook'         => $hook,
                    'args'         => wp_json_encode( $args ),
                    'priority'     => 5,
                    'status'       => 'pending',
                    'attempts'     => 0,
                    'max_attempts' => 5,
                    'scheduled_at' => current_time( 'mysql' ),
                ],
                [ '%s', '%s', '%d', '%s', '%d', '%d', '%s' ]
            );
            if ( false === $inserted || 0 === $inserted ) {
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::critical(
                        'CREDIT_NOTE_ENQUEUE_FAILED',
                        sprintf( 'Falló INSERT de nota %s para pedido #%d refund #%d: %s', $provider, $order_id, $refund_id, $wpdb->last_error )
                    );
                }
                return 0;
            }
            return (int) $wpdb->insert_id;
        } finally {
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    public static function handle_alegra_credit_note( array $args ): void {
        if ( ! class_exists( 'LTMS_Alegra_Sync' ) ) {
            throw new \RuntimeException( 'LTMS_Alegra_Sync no está cargado.', 503 );
        }
        ( new \LTMS_Alegra_Sync() )->process_credit_note_job( $args );
    }

    /**
     * Procesa un job individual de sincronización de factura con Siigo.
     *
     * @param array $args Argumentos del job: order_id, retry_count.
     */
    public static function handle_sync_siigo_invoice( array $args ): void {
        $order_id = (int) ( $args['order_id'] ?? 0 );
        if ( ! $order_id ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        // T-16 FIX: Idempotencia — si el pedido ya tiene factura Siigo, no volver a emitir.
        // Esto previene facturas duplicadas en Siigo/DIAN cuando el job se reintenta.
        $existing_invoice_id = $order->get_meta( '_ltms_siigo_invoice_id', true );
        if ( ! empty( $existing_invoice_id ) ) {
            LTMS_Core_Logger::info(
                'SIIGO_INVOICE_ALREADY_EXISTS',
                "Pedido #{$order_id} ya tiene factura Siigo: {$existing_invoice_id}. Saltando.",
                [ 'order_id' => $order_id, 'invoice_id' => $existing_invoice_id ]
            );
            return;
        }

        try {
            $siigo    = LTMS_Api_Factory::get( 'siigo' );

            // T-17 FIX: pasar todos los campos de billing necesarios para crear cliente en Siigo.
            // Sin identification (NIT/CC), Siigo rechaza la creación del cliente con error 422.
            // Sin address y city_code, el cliente se crea sin datos fiscales.
            $customer = $siigo->get_or_create_customer( [
                'email'          => $order->get_billing_email(),
                'first_name'     => $order->get_billing_first_name(),
                'last_name'      => $order->get_billing_last_name(),
                'phone'          => $order->get_billing_phone(),
                'identification' => $order->get_meta( '_billing_cedula', true ) ?: $order->get_meta( '_billing_nit', true ) ?: '',
                'address'        => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
                'city_code'      => $order->get_meta( '_billing_siigo_city_code', true ) ?: '11001', // 11001 = Bogotá por defecto
            ] );

            // M-96: pasar el tax_breakdown guardado en metadata de la comisión
            $tax_data = [];
            global $wpdb;
            $commission_meta = $wpdb->get_var( $wpdb->prepare(
                "SELECT metadata FROM {$wpdb->prefix}lt_commissions WHERE order_id = %d LIMIT 1",
                $order_id
            ) );
            if ( $commission_meta ) {
                $tax_data = json_decode( $commission_meta, true ) ?: [];
            }
            $invoice_data = $siigo->build_invoice_payload( $order, $customer, $tax_data );
            $result       = $siigo->create_invoice( $invoice_data );

            if ( ! empty( $result['id'] ) ) {
                $order->update_meta_data( '_ltms_siigo_invoice_id', $result['id'] );
                $order->save();
                LTMS_Core_Logger::info( 'SIIGO_INVOICE_SYNCED', "Pedido #{$order_id} facturado en Siigo: {$result['id']}" );
            }
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::error( 'SIIGO_INVOICE_SYNC_ERROR', $e->getMessage(), [ 'order_id' => $order_id ] );
            throw $e; // Re-lanzar para que el Cron Manager marque el job como fallido/reintento
        }
    }

    /**
     * SIIGO-REFUND-2026-12-10: emite una nota de crédito por reembolso.
     * Idempotencia por invoice+refund, sin duplicar parciales ni reintentos.
     */
    public static function handle_siigo_refund( int $order_id, int $refund_id ): void {
        if ( LTMS_Core_Config::get( 'ltms_siigo_enabled', 'no' ) !== 'yes' ) {
            return;
        }
        $order = wc_get_order( $order_id );
        $refund = wc_get_order( $refund_id );
        if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund || $order->get_meta( '_ltms_siigo_credit_note_' . $refund_id ) ) {
            return;
        }
        $job_id = self::enqueue_credit_note( 'siigo', $order_id, $refund_id );
        if ( $job_id <= 0 ) {
            self::record_siigo_credit_note_error( $order, $refund_id, 'No se pudo encolar la nota de crédito.' );
        }
    }

    /**
     * Worker idempotente: factura ausente reintenta; un ID ya creado solo se
     * reconcilia con GET y nunca vuelve a hacer POST.
     */
    public static function handle_siigo_credit_note( array $args ): void {
        $order_id  = (int) ( $args['order_id'] ?? 0 );
        $refund_id = (int) ( $args['refund_id'] ?? 0 );
        $order     = wc_get_order( $order_id );
        $refund    = wc_get_order( $refund_id );
        if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund ) {
            throw new \RuntimeException( 'Pedido o reembolso Siigo no encontrado.', 404 );
        }
        try {
            $client = LTMS_Api_Factory::get( 'siigo' );
            $note_id = (string) $order->get_meta( '_ltms_siigo_credit_note_' . $refund_id );
            if ( '' !== $note_id ) {
                $result = $client->get_credit_note( $note_id );
            } else {
                $snapshot_key = '_ltms_siigo_credit_note_invoice_id_' . $refund_id;
                $invoice_id   = (string) $order->get_meta( $snapshot_key );
                $current_invoice = (string) $order->get_meta( '_ltms_siigo_invoice_id' );
                if ( '' === $invoice_id ) {
                    $invoice_id = $current_invoice;
                } elseif ( '' !== $current_invoice && ! hash_equals( $invoice_id, $current_invoice ) ) {
                    throw new \RuntimeException( 'La factura Siigo cambió entre reintentos; conciliación manual.', 422 );
                }
                if ( '' === $invoice_id ) {
                    throw new \RuntimeException( 'Factura Siigo aún no disponible para el reembolso.', 409 );
                }
                $order->update_meta_data( $snapshot_key, $invoice_id );
                $order->save();
                $payload = self::build_siigo_credit_note_payload( $refund, $order, $invoice_id, (string) ( $args['refund_date'] ?? '' ) );
                $result  = $client->create_credit_note( $payload );
                $note_id = (string) ( $result['id'] ?? '' );
                if ( '' === $note_id ) {
                    throw new \RuntimeException( 'Siigo respondió sin ID de nota de crédito.', 502 );
                }
                $order->update_meta_data( '_ltms_siigo_credit_note_' . $refund_id, $note_id );
                $order->update_meta_data( '_ltms_siigo_credit_note_id', $note_id );
                $order->save();
            }

            $number = trim( (string) ( $result['prefix'] ?? '' ) . (string) ( $result['number'] ?? '' ) );
            if ( '' === $number && is_callable( [ $client, 'get_credit_note' ] ) ) {
                $result = $client->get_credit_note( $note_id );
                $number = trim( (string) ( $result['prefix'] ?? '' ) . (string) ( $result['number'] ?? '' ) );
            }
            if ( '' === $number ) {
                throw new \RuntimeException( 'Nota Siigo creada pero su folio sigue pendiente de conciliación.', 409 );
            }
            $order->update_meta_data( '_ltms_siigo_credit_note_number_' . $refund_id, $number );
            $order->update_meta_data( '_ltms_siigo_credit_note_date_' . $refund_id, (string) ( $args['refund_date'] ?? '' ) );
            $order->delete_meta_data( '_ltms_siigo_credit_note_failed_' . $refund_id );
            $order->delete_meta_data( '_ltms_siigo_credit_note_error_' . $refund_id );
            if ( class_exists( 'LTMS_Business_Refund_Reversal' ) && ! \LTMS_Business_Refund_Reversal::attach_credit_note_reference( $order_id, $refund_id, 'siigo', $note_id, $number ) ) {
                throw new \RuntimeException( 'No se pudo vincular la nota Siigo con el ajuste fiscal local.', 409 );
            }
            $order->add_order_note( sprintf( __( 'Nota de crédito Siigo #%s creada para reembolso #%d', 'ltms' ), $number, $refund_id ) );
            $order->save();
            LTMS_Core_Logger::info( 'SIIGO_CREDIT_NOTE_CREATED', sprintf( 'Pedido #%d: nota crédito %s (%s) para reembolso #%d', $order_id, $note_id, $number, $refund_id ) );
        } catch ( \Throwable $e ) {
            self::record_siigo_credit_note_error( $order, $refund_id, $e->getMessage() );
            throw $e;
        }
    }

    private static function record_siigo_credit_note_error( $order, int $refund_id, string $message ): void {
        $order->update_meta_data( '_ltms_siigo_credit_note_failed_' . $refund_id, 1 );
        $order->update_meta_data( '_ltms_siigo_credit_note_error_' . $refund_id, $message );
        $order->save();
        if ( class_exists( 'LTMS_Core_Logger' ) ) {
            LTMS_Core_Logger::error( 'SIIGO_CREDIT_NOTE_FAILED', sprintf( 'Reembolso #%d: %s', $refund_id, $message ) );
        }
    }

    /**
     * SIIGO-REFUND-2026-12-10: payload real del reembolso, no de la comisión.
     * Conserva SKU e impuestos de la línea original y la fecha histórica.
     */
    public static function build_siigo_credit_note_payload( \WC_Order_Refund $refund, \WC_Order $order, $invoice_id, string $refund_date = '' ): array {
        $items = [];
        $original_by_id = [];
        $original_by_product = [];
        foreach ( $order->get_items() as $original_item ) {
            $original_by_id[ (int) $original_item->get_id() ] = $original_item;
            $original_by_product[ (int) $original_item->get_product_id() ][] = $original_item;
        }
        foreach ( $refund->get_items() as $item ) {
            $qty    = abs( (int) $item->get_quantity() );
            $amount = abs( (float) ( is_callable( [ $item, 'get_total' ] ) ? $item->get_total() : $item->get_subtotal() ) );
            $tax    = is_callable( [ $item, 'get_total_tax' ] ) ? abs( (float) $item->get_total_tax() ) : 0.0;
            if ( $amount <= 0.0 && $tax > 0.0 ) {
                throw new \RuntimeException( 'Reembolso solo de impuestos no representable sin base; revisión manual.', 422 );
            }
            if ( $qty <= 0 || $amount <= 0.0 ) {
                continue;
            }
            $original = null;
            $original_id = is_callable( [ $item, 'get_meta' ] ) ? (int) $item->get_meta( '_refunded_item_id' ) : 0;
            if ( $original_id > 0 && isset( $original_by_id[ $original_id ] ) ) {
                $original = $original_by_id[ $original_id ];
            } elseif ( count( $original_by_product[ (int) $item->get_product_id() ] ?? [] ) === 1 ) {
                $original = $original_by_product[ (int) $item->get_product_id() ][0];
            }
            if ( $original && is_callable( [ $original, 'get_total_tax' ] ) && (float) $original->get_total() > 0.0 ) {
                $expected_tax = abs( (float) $original->get_total_tax() ) * ( $amount / abs( (float) $original->get_total() ) );
                if ( abs( $expected_tax - $tax ) > 0.02 ) {
                    throw new \RuntimeException( 'El impuesto reembolsado no coincide con la línea original; revisión manual.', 422 );
                }
            }
            $product = $original && is_callable( [ $original, 'get_product' ] ) ? $original->get_product() : null;
            $sku = $product && is_callable( [ $product, 'get_sku' ] ) ? (string) $product->get_sku() : '';
            $product_id = $original ? (int) $original->get_product_id() : (int) $item->get_product_id();
            $items[] = [
                'code'        => $sku !== '' ? $sku : 'LTMS-PROD-' . $product_id,
                'description' => substr( $item->get_name() ?: __( 'Producto devuelto', 'ltms' ), 0, 80 ),
                'quantity'    => $qty,
                'price'       => round( $amount / $qty, 2 ),
                'discount'    => 0,
                'taxes'       => \LTMS_Api_Siigo::resolve_item_tax_ids( (string) get_post_meta( $product_id, '_ltms_product_type', true ) ),
            ];
        }
        if ( $items === [] ) {
            $items[] = [
                'code'        => 'REFUND-ORDER',
                'description' => sprintf( __( 'Reembolso pedido #%d', 'ltms' ), $order->get_id() ),
                'quantity'    => 1,
                'price'       => abs( (float) $refund->get_amount() ),
                'discount'    => 0,
                'taxes'       => [],
            ];
        }
        if ( '' === $refund_date && is_callable( [ $refund, 'get_date_created' ] ) ) {
            $date = $refund->get_date_created();
            $refund_date = $date && is_callable( [ $date, 'format' ] ) ? $date->format( 'Y-m-d' ) : '';
        }
        return [
            'invoice'      => [ 'id' => (string) $invoice_id ],
            'refund_id'    => $refund->get_id(),
            'date'         => $refund_date !== '' ? $refund_date : current_time( 'Y-m-d' ),
            'items'        => $items,
            'observations' => sprintf( __( 'Reembolso WC #%d — %s', 'ltms' ), $refund->get_id(), $refund->get_reason() ?: __( 'Sin motivo especificado', 'ltms' ) ),
        ];
    }

    /**
     * Acciones al crear una nueva reserva (log + notificación inapp del vendedor).
     *
     * @param int   $booking_id ID de la reserva.
     * @param array $data Datos de la reserva (product_id, vendor_id, customer_id, etc.).
     */
    public static function handle_booking_created( int $booking_id, array $data ): void {
        LTMS_Core_Logger::info(
            'BOOKING_CREATED',
            sprintf( 'Nueva reserva #%d creada — producto #%d, vendedor #%d', $booking_id, (int) ( $data['product_id'] ?? 0 ), (int) ( $data['vendor_id'] ?? 0 ) ),
            [ 'booking_id' => $booking_id ]
        );
    }

    /**
     * Acciones al confirmar una reserva (log + nota de pago).
     *
     * @param int $booking_id ID de la reserva.
     */
    public static function handle_booking_confirmed( int $booking_id ): void {
        LTMS_Core_Logger::info( 'BOOKING_CONFIRMED', "Reserva #{$booking_id} confirmada", [ 'booking_id' => $booking_id ] );
    }

    /**
     * Acciones al cancelar una reserva (log).
     *
     * @param int    $booking_id    ID de la reserva.
     * @param array  $booking       Datos completos de la reserva.
     * @param string $cancelled_by  'customer'|'vendor'|'admin'|'system'.
     */
    public static function handle_booking_cancelled( int $booking_id, array $booking, string $cancelled_by ): void {
        LTMS_Core_Logger::info(
            'BOOKING_CANCELLED',
            sprintf( 'Reserva #%d cancelada por: %s', $booking_id, $cancelled_by ),
            [ 'booking_id' => $booking_id, 'cancelled_by' => $cancelled_by ]
        );
    }

    /**
     * Acciones al liberar el depósito de una reserva (log).
     *
     * @param int   $booking_id ID de la reserva.
     * @param array $booking    Datos de la reserva.
     */
    public static function handle_deposit_released( int $booking_id, array $booking ): void {
        LTMS_Core_Logger::info(
            'BOOKING_DEPOSIT_RELEASED',
            sprintf( 'Depósito de reserva #%d liberado al vendedor #%d', $booking_id, (int) ( $booking['vendor_id'] ?? 0 ) ),
            [ 'booking_id' => $booking_id ]
        );
    }

    /**
     * Acciones al procesar un reembolso de reserva (log).
     *
     * @param int    $booking_id    ID de la reserva.
     * @param float  $refund_amount Monto reembolsado.
     * @param mixed  $refund        Objeto WC_Order_Refund o array.
     */
    public static function handle_booking_refund( int $booking_id, float $refund_amount, $refund ): void {
        LTMS_Core_Logger::info(
            'BOOKING_REFUND_PROCESSED',
            sprintf( 'Reembolso de %.2f procesado para reserva #%d', $refund_amount, $booking_id ),
            [ 'booking_id' => $booking_id, 'refund_amount' => $refund_amount ]
        );
    }

    /**
     * Envía recordatorio de check-in al cliente.
     *
     * @param array $booking Datos de la reserva desde lt_bookings.
     */
    public static function handle_checkin_reminder( array $booking ): void {
        $customer_id = (int) ( $booking['customer_id'] ?? 0 );
        if ( ! $customer_id ) return;

        $user = get_userdata( $customer_id );
        if ( ! $user ) return;

        $checkin = $booking['checkin_date'] ?? '';

        // AUDIT-BOOKING-ENGINE #12 FIX: usar template HTML existente en vez
        // de wp_mail texto plano. El template email-booking-checkin-reminder.php
        // ya existe (con header, styling, datos de la reserva) pero era dead code.
        $template_path = defined( 'LTMS_PLUGIN_DIR' )
            ? LTMS_PLUGIN_DIR . 'templates/emails/email-booking-checkin-reminder.php'
            : '';

        $email_body = '';
        if ( $template_path && file_exists( $template_path ) ) {
            ob_start();
            include $template_path;
            $email_body = ob_get_clean();
        }

        if ( empty( $email_body ) ) {
            // Fallback texto plano.
            $email_body = nl2br( esc_html( sprintf(
                __( 'Hola %s, tu check-in está programado para el %s. ¡Nos vemos pronto!', 'ltms' ),
                $user->display_name, $checkin
            ) ) );
        }

        // MAIL-F1 FIX (2026-11-27): closures en add/remove — remove_filter con una
        // closure DIFERENTE no elimina nada (IDs distintos) → el filtro de
        // text/html quedaba pegado y TODOS los emails posteriores del mismo
        // request salían como HTML (mismo bug que booking v2.9.119 P1-1).
        // Método estático con referencia estable, patrón booking-notifications.
        add_filter( 'wp_mail_content_type', [ __CLASS__, 'set_html_content_type' ] );
        wp_mail( $user->user_email, __( 'Recordatorio: Tu reserva está próxima', 'ltms' ), $email_body );
        remove_filter( 'wp_mail_content_type', [ __CLASS__, 'set_html_content_type' ] );

        LTMS_Core_Logger::info( 'CHECKIN_REMINDER_SENT', "Recordatorio check-in enviado para reserva #{$booking['id']} (template: " . ( $email_body ? 'HTML' : 'plain' ) . ')' );
    }

    /**
     * Envía recordatorio de saldo pendiente al cliente.
     *
     * @param array $booking Datos de la reserva desde lt_bookings.
     */
    public static function handle_balance_reminder( array $booking ): void {
        $customer_id = (int) ( $booking['customer_id'] ?? 0 );
        if ( ! $customer_id ) return;

        $user = get_userdata( $customer_id );
        if ( ! $user ) return;

        $balance = number_format( (float) ( $booking['balance_amount'] ?? 0 ), 2 );

        // AUDIT-BOOKING-ENGINE #12 FIX: usar template HTML existente.
        $template_path = defined( 'LTMS_PLUGIN_DIR' )
            ? LTMS_PLUGIN_DIR . 'templates/emails/email-booking-balance-reminder.php'
            : '';

        $email_body = '';
        if ( $template_path && file_exists( $template_path ) ) {
            ob_start();
            include $template_path;
            $email_body = ob_get_clean();
        }

        if ( empty( $email_body ) ) {
            $email_body = nl2br( esc_html( sprintf(
                __( 'Hola %s, tienes un saldo pendiente de $%s para completar tu reserva. Por favor realiza el pago antes del check-in.', 'ltms' ),
                $user->display_name, $balance
            ) ) );
        }

        // MAIL-F1 FIX (2026-11-27): método estático con referencia estable (ver arriba).
        add_filter( 'wp_mail_content_type', [ __CLASS__, 'set_html_content_type' ] );
        wp_mail( $user->user_email, __( 'Saldo pendiente en tu reserva', 'ltms' ), $email_body );
        remove_filter( 'wp_mail_content_type', [ __CLASS__, 'set_html_content_type' ] );

        LTMS_Core_Logger::info( 'BALANCE_REMINDER_SENT', "Recordatorio saldo enviado para reserva #{$booking['id']} (template: " . ( $email_body ? 'HTML' : 'plain' ) . ')' );
    }

    /**
     * MAIL-F1 FIX (2026-11-27): callback estable para wp_mail_content_type —
     * add/remove con la MISMA referencia (closures distintas hacen el remove
     * no-op y filtran text/html al resto de emails del request).
     *
     * @return string
     */
    public static function set_html_content_type(): string {
        return 'text/html';
    }

    /**
     * Acciones al aprobar RNT de un vendedor (log + notificación).
     *
     * @param int $vendor_id ID del vendedor.
     */
    public static function handle_rnt_approved( int $vendor_id ): void {
        update_user_meta( $vendor_id, 'ltms_rnt_status', 'approved' );
        LTMS_Core_Logger::info( 'RNT_APPROVED', "RNT aprobado para vendedor #{$vendor_id}" );
    }

    /**
     * Acciones al rechazar RNT de un vendedor (log + meta).
     *
     * @param int    $vendor_id ID del vendedor.
     * @param string $notes     Motivo del rechazo.
     */
    public static function handle_rnt_rejected( int $vendor_id, string $notes ): void {
        update_user_meta( $vendor_id, 'ltms_rnt_status', 'rejected' );
        update_user_meta( $vendor_id, 'ltms_rnt_rejection_notes', sanitize_textarea_field( $notes ) );
        LTMS_Core_Logger::info( 'RNT_REJECTED', "RNT rechazado para vendedor #{$vendor_id}: {$notes}" );
    }

    /**
     * Acciones al expirar RNT de un vendedor (log + suspensión preventiva).
     *
     * @param int   $vendor_id ID del vendedor.
     * @param array $row       Fila de la tabla de cumplimiento.
     */
    public static function handle_rnt_expired( int $vendor_id, array $row ): void {
        update_user_meta( $vendor_id, 'ltms_rnt_status', 'expired' );
        LTMS_Core_Logger::warning(
            'RNT_EXPIRED',
            sprintf( 'RNT expirado para vendedor #%d — requiere renovación', $vendor_id ),
            [ 'vendor_id' => $vendor_id, 'rnt_number' => $row['rnt_number'] ?? '' ]
        );
    }
}
