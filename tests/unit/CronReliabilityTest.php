<?php
/**
 * CRON-AUDIT-2026-12-05 — contratos transversales de WP-Cron.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class CronReliabilityTest extends LTMS_Unit_Test_Case {
    private array $transients = [];
    private array $actions = [];
    private array $scheduled = [];
    private array $unscheduled = [];
    private array $cleared = [];
    private int $dispatched = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->transients = [];
        $this->actions = [];
        $this->scheduled = [];
        $this->unscheduled = [];
        $this->cleared = [];
        $this->dispatched = 0;

        foreach ( [ \LTMS_Core_Cron_Manager::class, \LTMS_Business_Dropi_Cron::class ] as $class ) {
            if ( class_exists( $class ) ) {
                $property = new \ReflectionProperty( $class, 'initialized' );
                $property->setAccessible( true );
                $property->setValue( null, false );
            }
        }

        Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
        Functions\when( 'set_transient' )->alias( function( string $key, mixed $value, int $ttl = 0 ): bool {
            $this->transients[ $key ] = $value;
            return true;
        } );
        Functions\when( 'delete_transient' )->alias( function( string $key ): bool {
            unset( $this->transients[ $key ] );
            return true;
        } );
        Functions\when( 'add_action' )->alias( function( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): void {
            $this->actions[] = [ 'hook' => $hook, 'callback' => $callback ];
        } );
        Functions\when( 'add_filter' )->alias( fn(): bool => true );
        Functions\when( 'wp_next_scheduled' )->alias( fn(): bool => false );
        Functions\when( 'wp_schedule_event' )->alias( function( int $timestamp, string $recurrence, string $hook ): bool {
            $this->scheduled[] = [ 'timestamp' => $timestamp, 'recurrence' => $recurrence, 'hook' => $hook ];
            return true;
        } );
        Functions\when( 'wp_schedule_single_event' )->alias( function( int $timestamp, string $hook ): bool {
            $this->scheduled[] = [ 'timestamp' => $timestamp, 'recurrence' => 'single', 'hook' => $hook ];
            return true;
        } );
        Functions\when( 'wp_unschedule_event' )->alias( function( int $timestamp, string $hook ): bool {
            $this->unscheduled[] = $hook;
            return true;
        } );
        Functions\when( 'wp_clear_scheduled_hook' )->alias( function( string $hook ): bool {
            $this->cleared[] = $hook;
            return true;
        } );
    }

    public function test_balance_due_and_all_cron_callbacks_are_callable(): void {
        \LTMS_Core_Cron_Manager::init();

        $balance = array_values( array_filter(
            $this->actions,
            fn( array $action ): bool => $action['hook'] === 'ltms_cron_balance_due_reminders'
        ) );
        $this->assertCount( 1, $balance );
        $this->assertSame( 'balance_due_reminders', $balance[0]['callback'][1] );

        foreach ( $this->actions as $action ) {
            $this->assertTrue(
                is_callable( $action['callback'] ),
                'Callback cron inválido: ' . $action['hook']
            );
        }
    }

    public function test_compliance_schedules_include_yearly_and_self_heal_in_future(): void {
        $schedules = \LTMS_Core_Cron_Manager::register_custom_schedules( [] );
        $this->assertSame( 30 * DAY_IN_SECONDS, $schedules['monthly']['interval'] );
        $this->assertSame( 365 * DAY_IN_SECONDS, $schedules['yearly']['interval'] );

        $method = new \ReflectionMethod( \LTMS_Core_Cron_Manager::class, 'schedule_compliance_jobs' );
        $method->setAccessible( true );
        $method->invoke( null );

        $this->assertCount( 2, $this->scheduled );
        $hooks = array_column( $this->scheduled, 'hook' );
        $this->assertSame( [ 'ltms_monthly_cron', 'ltms_yearly_cron' ], $hooks );
        foreach ( $this->scheduled as $event ) {
            $this->assertSame( 'single', $event['recurrence'], 'No usar recurrencia fija 30/365 días.' );
            $this->assertGreaterThan( time(), $event['timestamp'], 'Self-heal no debe disparar backlog inmediato.' );
        }
    }

    public function test_compliance_self_heal_preserves_currently_due_event(): void {
        Functions\when( 'wp_next_scheduled' )->alias(
            fn( string $hook ): int|bool => $hook === 'ltms_yearly_cron' ? time() - 60 : false
        );
        $method = new \ReflectionMethod( \LTMS_Core_Cron_Manager::class, 'schedule_compliance_jobs' );
        $method->setAccessible( true );
        $method->invoke( null );

        $this->assertNotContains( 'ltms_yearly_cron', $this->unscheduled, 'Una ocurrencia debida debe ejecutarse, no cancelarse.' );
        $yearly = array_values( array_filter(
            $this->scheduled,
            fn( array $event ): bool => $event['hook'] === 'ltms_yearly_cron'
        ) );
        $this->assertCount( 0, $yearly, 'Tampoco duplicar el evento que ya está debido.' );
    }

    public function test_compliance_requeue_callbacks_schedule_next_calendar_boundaries(): void {
        \LTMS_Core_Cron_Manager::reschedule_monthly_cron();
        \LTMS_Core_Cron_Manager::reschedule_yearly_cron();

        $this->assertCount( 2, $this->scheduled );
        $this->assertSame( [ 'ltms_monthly_cron', 'ltms_yearly_cron' ], array_column( $this->scheduled, 'hook' ) );
        foreach ( $this->scheduled as $event ) {
            $this->assertSame( 'single', $event['recurrence'] );
            $this->assertGreaterThan( time(), $event['timestamp'] );
        }
    }

    public function test_compliance_migrates_future_recurring_event_to_single_event(): void {
        $next_available = true;
        Functions\when( 'wp_next_scheduled' )->alias(
            function() use ( &$next_available ): int|bool { return $next_available ? time() + 100000 : false; }
        );
        Functions\when( 'wp_unschedule_event' )->alias( function( int $timestamp, string $hook ) use ( &$next_available ): bool {
            $next_available = false;
            $this->unscheduled[] = $hook;
            return true;
        } );
        $method = new \ReflectionMethod( \LTMS_Core_Cron_Manager::class, 'schedule_compliance_jobs' );
        $method->setAccessible( true );
        $method->invoke( null );

        $this->assertNotEmpty( $this->unscheduled, 'La recurrencia fija heredada debe migrarse una vez.' );
        $this->assertNotEmpty( $this->scheduled );
        $this->assertSame( 'single', $this->scheduled[0]['recurrence'] );
        $this->assertGreaterThan( time(), $this->scheduled[0]['timestamp'] );
    }

    public function test_requeue_replaces_wordpress_recurring_successor(): void {
        $next_available = true;
        Functions\when( 'wp_next_scheduled' )->alias(
            function() use ( &$next_available ): int|bool { return $next_available ? time() + 100000 : false; }
        );
        Functions\when( 'wp_unschedule_event' )->alias( function( int $timestamp, string $hook ) use ( &$next_available ): bool {
            $next_available = false;
            $this->unscheduled[] = $hook;
            return true;
        } );

        \LTMS_Core_Cron_Manager::reschedule_yearly_cron();

        $this->assertContains( 'ltms_yearly_cron', $this->unscheduled );
        $this->assertCount( 1, $this->scheduled );
        $this->assertSame( 'single', $this->scheduled[0]['recurrence'] );
    }

    public function test_failed_unschedule_does_not_mark_migration_or_duplicate(): void {
        $migration_values = [];
        Functions\when( 'wp_next_scheduled' )->justReturn( time() + 100000 );
        Functions\when( 'wp_unschedule_event' )->justReturn( false );
        Functions\when( 'update_option' )->alias( function( string $key, mixed $value ) use ( &$migration_values ): bool {
            $migration_values[] = $value;
            return true;
        } );
        $method = new \ReflectionMethod( \LTMS_Core_Cron_Manager::class, 'schedule_compliance_jobs' );
        $method->setAccessible( true );
        $method->invoke( null );

        $this->assertSame( [], $this->scheduled, 'No duplicar eventos cuando el recurrente no se pudo eliminar.' );
        $this->assertNotContains( 2, $migration_values, 'La migración fallida no puede marcarse como v2.' );
    }

    public function test_legacy_orphan_hooks_are_unscheduled_on_init(): void {
        Functions\when( 'wp_next_scheduled' )->alias(
            fn( string $hook ): int|bool => in_array( $hook, [ 'ltms_retention_sweep', 'ltms_daily_maintenance' ], true ) ? time() + 60 : false
        );

        \LTMS_Core_Cron_Manager::init();

        $this->assertContains( 'ltms_retention_sweep', $this->unscheduled );
        $this->assertContains( 'ltms_daily_maintenance', $this->unscheduled );
    }

    public function test_atomic_lock_first_run_and_active_lock(): void {
        $GLOBALS['wpdb'] = $this->make_atomic_wpdb();
        $GLOBALS['wpdb']->respond( 1, 1 );
        $this->assertTrue( \LTMS_Core_Cron_Manager::atomic_lock_acquire( 'ltms_test_lock', 1800 ) );
        $this->assertSame( '_transient_ltms_test_lock', $GLOBALS['wpdb']->option_names[0] );

        $GLOBALS['wpdb']->respond( 0, 0 );
        $this->assertFalse( \LTMS_Core_Cron_Manager::atomic_lock_acquire( 'ltms_test_lock', 1800 ) );
    }

    public function test_atomic_lock_expired_can_be_reacquired_and_db_failure_fails_closed(): void {
        $GLOBALS['wpdb'] = $this->make_atomic_wpdb();
        $GLOBALS['wpdb']->respond( 2, 2 );
        $this->assertTrue( \LTMS_Core_Cron_Manager::atomic_lock_acquire( 'ltms_test_lock', 1800 ) );

        $GLOBALS['wpdb']->respond( false, -1 );
        $this->assertFalse( \LTMS_Core_Cron_Manager::atomic_lock_acquire( 'ltms_test_lock', 1800 ) );
        $this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $GLOBALS['wpdb']->queries[0] );
    }

    public function test_atomic_lock_acquire_release_acquire_cycle_uses_same_option_name(): void {
        $GLOBALS['wpdb'] = $this->make_atomic_wpdb();
        $GLOBALS['wpdb']->respond( 1, 1 );
        $this->assertTrue( \LTMS_Core_Cron_Manager::atomic_lock_acquire( 'ltms_test_lock', 1800 ) );

        $deleted = '';
        Functions\when( 'delete_option' )->alias( function( string $key ) use ( &$deleted ): bool {
            $deleted = $key;
            return true;
        } );
        \LTMS_Core_Cron_Manager::atomic_lock_release( 'ltms_test_lock' );
        $this->assertSame( $GLOBALS['wpdb']->option_names[0], $deleted );

        $this->assertTrue( \LTMS_Core_Cron_Manager::atomic_lock_acquire( 'ltms_test_lock', 1800 ) );
    }

    public function test_dropi_and_deprisa_use_atomic_lock_and_release(): void {
        foreach ( [
            'includes/business/class-ltms-business-dropi-cron.php',
            'includes/deprisa/class-ltms-deprisa-tracking-cron.php',
        ] as $path ) {
            $source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $path );
            $this->assertStringContainsString( 'atomic_lock_acquire', $source, $path );
            $this->assertStringContainsString( 'atomic_lock_release', $source, $path );
        }

        $deleted = '';
        Functions\when( 'delete_option' )->alias( function( string $key ) use ( &$deleted ): bool {
            $deleted = $key;
            return true;
        } );
        \LTMS_Core_Cron_Manager::atomic_lock_release( 'ltms_dropi_lock_sync' );
        $this->assertSame( '_transient_ltms_dropi_lock_sync', $deleted );
    }

    public function test_posgold_schedule_dedup_does_not_mark_or_schedule_twice(): void {
        Functions\when( 'get_user_meta' )->alias(
            fn( int $id, string $key ) => match( $key ) {
                'ltms_posgold_subdomain' => 'shop',
                'ltms_posgold_token' => 'plain-token',
                default => '',
            }
        );
        Functions\when( 'wp_next_scheduled' )->justReturn( time() + 60 );
        $scheduled_calls = 0;
        $meta_writes = 0;
        Functions\when( 'wp_schedule_single_event' )->alias( function() use ( &$scheduled_calls ): bool {
            $scheduled_calls++;
            return true;
        } );
        Functions\when( 'update_user_meta' )->alias( function() use ( &$meta_writes ): bool {
            $meta_writes++;
            return true;
        } );

        $result = \LTMS_PosGold_Sync::schedule_sync( 7 );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 0, $scheduled_calls );
        $this->assertSame( 0, $meta_writes );
    }

    public function test_vtex_schedule_dedup_does_not_mark_or_schedule_twice(): void {
        Functions\when( 'get_user_meta' )->alias(
            fn( int $id, string $key ) => match( $key ) {
                'ltms_vtex_account_name' => 'account',
                'ltms_vtex_app_key' => 'key',
                'ltms_vtex_app_token' => 'token',
                default => '',
            }
        );
        Functions\when( 'wp_next_scheduled' )->justReturn( time() + 60 );
        $scheduled_calls = 0;
        $meta_writes = 0;
        Functions\when( 'wp_schedule_single_event' )->alias( function() use ( &$scheduled_calls ): bool {
            $scheduled_calls++;
            return true;
        } );
        Functions\when( 'update_user_meta' )->alias( function() use ( &$meta_writes ): bool {
            $meta_writes++;
            return true;
        } );

        $result = \LTMS_Vtex_Sync::schedule_sync( 7 );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 0, $scheduled_calls );
        $this->assertSame( 0, $meta_writes );
    }

    /** @dataProvider scheduled_sync_providers */
    public function test_scheduled_sync_releases_progress_flag_on_failure( string $class, string $flag ): void {
        Functions\when( 'get_user_meta' )->justReturn( '' );
        $deleted = [];
        $updated = [];
        Functions\when( 'delete_user_meta' )->alias( function( int $id, string $key ) use ( &$deleted ): bool {
            $deleted[] = $key;
            return true;
        } );
        Functions\when( 'update_user_meta' )->alias( function( int $id, string $key, mixed $value ) use ( &$updated ): bool {
            $updated[ $key ] = $value;
            return true;
        } );

        $class::run_scheduled_sync( 7 );

        $this->assertContains( $flag, $deleted );
        $this->assertArrayHasKey( '_ltms_' . ( str_contains( $class, 'Vtex' ) ? 'vtex' : 'posgold' ) . '_sync_last_result', $updated );
    }

    public static function scheduled_sync_providers(): array {
        return [
            'posgold' => [ \LTMS_PosGold_Sync::class, '_ltms_posgold_sync_in_progress' ],
            'vtex'    => [ \LTMS_Vtex_Sync::class, '_ltms_vtex_sync_in_progress' ],
        ];
    }

    public function test_vtex_auto_sync_has_pending_event_guards(): void {
        $source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-vtex-sync.php' );
        $this->assertStringContainsString( 'wp_next_scheduled( self::CRON_HOOK, [ $vendor_id ] )', $source );
        $this->assertStringContainsString( '_ltms_vtex_sync_in_progress', $source );
        $this->assertStringContainsString( 'finally', $source );
    }

    public function test_onboarding_processes_more_than_500_users_with_pagination(): void {
        $instance = new \ReflectionProperty( \LTMS_Api_Aveonline_Onboarding::class, 'instance' );
        $instance->setAccessible( true );
        $instance->setValue( null, null );
        $this->mock_options( [
            'ltms_aveonline_enabled' => 'yes',
            'ltms_aveonline_onboarding_token' => 'test-jwt',
        ] );
        Functions\when( 'get_user_meta' )->alias(
            fn( int $id, string $key ) => $key === '_ltms_ave_onboarding_started_at' ? time() - 20 * DAY_IN_SECONDS : ''
        );
        Functions\when( 'update_user_meta' )->justReturn( true );
        Functions\when( 'get_bloginfo' )->justReturn( 'LTMS' );
        $mail_calls = 0;
        Functions\when( 'wp_mail' )->alias( function() use ( &$mail_calls ): bool {
            $mail_calls++;
            return true;
        } );

        $users = [];
        for ( $id = 1; $id <= 501; $id++ ) {
            $users[] = new class( $id ) extends \WP_User {
                public string $display_name;
                public string $user_registered;
                public string $user_email;
                public function __construct( int $id ) {
                    parent::__construct( $id, [ 'ltms_vendor' ] );
                    $this->display_name = "Vendor {$id}";
                    $this->user_registered = gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS );
                    $this->user_email = "vendor{$id}@example.test";
                }
            };
        }
        $pages = [];
        Functions\when( 'get_users' )->alias( function( array $args ) use ( &$pages, $users ): array {
            $pages[] = $args['paged'] ?? 1;
            $page = (int) ( $args['paged'] ?? 1 );
            return array_slice( $users, ( $page - 1 ) * 500, 500 );
        } );

        \LTMS_Aveonline_Onboarding_Trigger::check_onboarding_reminders();

        $this->assertSame( [ 1, 2 ], $pages );
        $this->assertSame( 1503, $mail_calls, 'Los 501 usuarios deben recibir 3 recordatorios cada uno.' );
    }

    public function test_integrity_uses_order_api_and_does_not_reverse_valid_orders(): void {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'bkr_';
            public string $options = 'bkr_options';
            public string $last_error = '';
            public int $rows_affected = 1;
            public array $updates = [];
            public array $queries = [];
            public function prepare( string $sql, mixed ...$args ): string { return $sql; }
            public function query( string $sql ): int { return 1; }
            public function get_results( string $sql ): array {
                $this->queries[] = $sql;
                return [
                    [ 'id' => 1, 'order_id' => 100 ],
                    [ 'id' => 2, 'order_id' => 101 ],
                ];
            }
            public function update( string $table, array $data, array $where ): int {
                $this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
                return 1;
            }
        };
        $orders = [
            100 => new class { public function get_status(): string { return 'processing'; } },
            101 => new class { public function get_status(): string { return 'wc-cancelled'; } },
        ];
        Functions\when( 'wc_get_order' )->alias( fn( int $id ) => $orders[ $id ] ?? null );

        \LTMS_Core_Cron_Manager::integrity_check();

        $this->assertCount( 1, $GLOBALS['wpdb']->updates );
        $this->assertSame( 2, $GLOBALS['wpdb']->updates[0]['where']['id'] );
        $this->assertSame( 'reversed', $GLOBALS['wpdb']->updates[0]['data']['status'] );
        $this->assertStringNotContainsString( 'wp_posts', $GLOBALS['wpdb']->queries[0] );
        $this->assertStringNotContainsString( 'post_status', $GLOBALS['wpdb']->queries[0] );
    }

    public function test_stuck_shipments_uses_order_api_and_filters_status_and_age(): void {
        $old = gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS );
        $recent = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
        $orders = [
            new class( $old ) {
                private string $updated;
                public function __construct( string $updated ) { $this->updated = $updated; }
                public function get_meta( string $key ): string {
                    return match( $key ) {
                        '_ltms_tracking_status' => 'shipped',
                        '_ltms_tracking_updated_at' => $this->updated,
                        default => '',
                    };
                }
            },
            new class( $old ) {
                private string $updated;
                public function __construct( string $updated ) { $this->updated = $updated; }
                public function get_meta( string $key ): string {
                    return match( $key ) {
                        '_ltms_tracking_status' => 'delivered',
                        '_ltms_tracking_updated_at' => $this->updated,
                        default => '',
                    };
                }
            },
            new class( $recent ) {
                private string $updated;
                public function __construct( string $updated ) { $this->updated = $updated; }
                public function get_meta( string $key ): string {
                    return match( $key ) {
                        '_ltms_tracking_status' => 'shipped',
                        '_ltms_tracking_updated_at' => $this->updated,
                        default => '',
                    };
                }
            },
        ];
        Functions\when( 'wc_get_orders' )->justReturn( $orders );
        $method = new \ReflectionMethod( \LTMS_Core_Cron_Manager::class, 'detect_stuck_shipments' );
        $method->setAccessible( true );

        $this->assertSame( 1, $method->invoke( null ) );
        $source = file_get_contents( $method->getFileName() );
        $lines = preg_split( '/\r?\n/', $source );
        $body = implode( '\n', array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );
        $this->assertStringNotContainsString( '{$wpdb->posts}', $body );
    }

    public function test_retention_uses_posts_when_hpos_table_exists_but_feature_is_disabled(): void {
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'bkr_';
            public string $posts = 'bkr_posts';
            public string $postmeta = 'bkr_postmeta';
            public array $queries = [];
            public function prepare( string $sql, mixed ...$args ): string { return $sql; }
            public function get_var( string $sql ): mixed {
                $this->queries[] = $sql;
                if ( str_contains( $sql, 'SHOW TABLES' ) ) { return 'bkr_wc_orders'; }
                if ( str_contains( $sql, 'MAX(p.post_date_gmt)' ) ) { return '2024-01-01 00:00:00'; }
                return null;
            }
        };
        $this->mock_options( [ 'woocommerce_custom_orders_table_enabled' => 'no' ] );
        $method = new \ReflectionMethod( \LTMS_Retention_Cron::class, 'get_last_transaction_date' );
        $method->setAccessible( true );

        $result = $method->invoke( null, 7 );

        $this->assertSame( strtotime( '2024-01-01 00:00:00' ), $result );
        $queries = implode( '\n', $GLOBALS['wpdb']->queries );
        $this->assertStringContainsString( 'MAX(p.post_date_gmt)', $queries );
        $this->assertStringNotContainsString( 'MAX(date_created_gmt)', $queries );
    }

    public function test_notification_claim_failure_does_not_dispatch(): void {
        $GLOBALS['wpdb'] = $this->make_notification_wpdb( false );
        Functions\when( 'do_action' )->alias( function(): void { $this->dispatched++; } );

        \LTMS_Core_Cron_Manager::send_notifications();

        $this->assertSame( 0, $this->dispatched, 'Un UPDATE fallido no puede enviar la notificación.' );
    }

    public function test_notification_success_dispatches_once_after_claim(): void {
        $GLOBALS['wpdb'] = $this->make_notification_wpdb( 1 );
        Functions\when( 'do_action' )->alias( function(): void { $this->dispatched++; } );

        \LTMS_Core_Cron_Manager::send_notifications();

        $this->assertSame( 1, $this->dispatched );
        $this->assertSame( 77, $this->transients['ltms_cron_progress_ltms_send_notifications'] );
    }

    public function test_quarterly_donation_rule_blocks_non_boundary_cron_but_allows_manual(): void {
        $method = new \ReflectionMethod( \LTMS_Donation_Manager::class, 'should_process_payout_batch_now' );
        $method->setAccessible( true );

        $this->assertFalse( $method->invoke( null, 0, 'quarterly', 12 ) );
        $this->assertTrue( $method->invoke( null, 0, 'quarterly', 10 ) );
        $this->assertTrue( $method->invoke( null, 1, 'quarterly', 12 ), 'Manual admin puede ejecutar fuera de trimestre.' );
        $this->assertTrue( $method->invoke( null, 0, 'monthly', 12 ) );
    }

    public function test_deactivator_clears_all_recurring_hooks(): void {
        Functions\when( 'wp_next_scheduled' )->justReturn( time() + 3600 );
        $method = new \ReflectionMethod( \LTMS_Core_Deactivator::class, 'clear_cron_jobs' );
        $method->setAccessible( true );
        $method->invoke( null );

        foreach ( [
            'ltms_every_15_minutes', 'ltms_check_rnt_expiry', 'ltms_zapsign_poll_pending',
            'ltms_aveonline_cities_sync', 'ltms_fiscal_t1_availability_check',
            'ltms_vtex_auto_sync', 'ltms_deprisa_tracking_cron',
            'ltms_retention_daily_sweep', 'ltms_retention_sweep', 'ltms_daily_maintenance',
        ] as $hook ) {
            $this->assertContains( $hook, $this->unscheduled );
            $this->assertContains( $hook, $this->cleared );
        }
    }

    /** @dataProvider dropi_methods */
    public function test_dropi_releases_lock_in_finally( string $method_name ): void {
        $method = new \ReflectionMethod( \LTMS_Business_Dropi_Cron::class, $method_name );
        $source = file_get_contents( $method->getFileName() );
        $lines = preg_split( '/\r?\n/', $source );
        $body = implode( '\n', array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );

        $this->assertStringContainsString( 'finally', $body );
        $this->assertStringContainsString( 'atomic_lock_release( $lock )', $body );
    }

    public static function dropi_methods(): array {
        return [ [ 'discover' ], [ 'sync' ] ];
    }

    private function make_atomic_wpdb(): object {
        return new class {
            public string $options = 'bkr_options';
            public string $last_error = 'simulated DB failure';
            public int $rows_affected = 0;
            public array $queries = [];
            public array $option_names = [];
            private mixed $result = 1;
            public function respond( mixed $result, int $affected ): void {
                $this->result = $result;
                $this->rows_affected = $affected;
            }
            public function prepare( string $sql, mixed ...$args ): string {
                $this->option_names[] = $args[0] ?? null;
                return $sql;
            }
            public function query( string $sql ): mixed {
                $this->queries[] = $sql;
                return $this->result;
            }
        };
    }

    private function make_notification_wpdb( int|bool $claim_result ): object {
        return new class( $claim_result ) {
            public string $prefix = 'bkr_';
            public string $options = 'bkr_options';
            public string $last_error = 'simulated DB failure';
            public int $rows_affected = 1;
            private mixed $claim_result;
            public function __construct( mixed $result ) { $this->claim_result = $result; }
            public function prepare( string $sql, mixed ...$args ): string { return $sql; }
            public function get_results( string $sql ): array {
                return [[ 'id' => 77, 'channel' => 'email', 'sent_at' => null ]];
            }
            public function query( string $sql ): mixed {
                if ( str_contains( $sql, 'INSERT INTO' ) ) { return 1; }
                return $this->claim_result;
            }
            public function update(): int { return 1; }
        };
    }
}
