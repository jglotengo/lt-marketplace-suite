<?php
/**
 * CRON-E2E-2026-12-05 — flujos completos schedule/callback/estado/retry.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class CronFlowE2ETest extends LTMS_Unit_Test_Case {
    public array $transients = [];
    private int $dispatched = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->transients = [];
        $this->dispatched = 0;

        Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
        Functions\when( 'set_transient' )->alias( function( string $key, mixed $value ): bool {
            $this->transients[ $key ] = $value;
            return true;
        } );
        Functions\when( 'delete_transient' )->alias( function( string $key ): bool {
            unset( $this->transients[ $key ] );
            return true;
        } );
        Functions\when( 'do_action' )->alias( function(): void { $this->dispatched++; } );
    }

    public function test_notification_batch_completes_and_second_run_sends_nothing(): void {
        $test = $this;
        $GLOBALS['wpdb'] = new class( $test ) {
            public string $prefix = 'bkr_';
            public string $options = 'bkr_options';
            public string $last_error = '';
            public int $rows_affected = 1;
            private CronFlowE2ETest $test;
            public array $rows = [
                [ 'id' => 77, 'channel' => 'email', 'sent_at' => null ],
                [ 'id' => 78, 'channel' => 'push', 'sent_at' => null ],
            ];
            public function __construct( CronFlowE2ETest $test ) { $this->test = $test; }
            public function prepare( string $sql, mixed ...$args ): string {
                foreach ( $args as $arg ) {
                    $replacement = is_numeric( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
                    $sql = preg_replace( '/%[dsf]/', $replacement, $sql, 1 );
                }
                return $sql;
            }
            public function get_results( string $sql ): array {
                $last_id = (int) ( $this->test->transients['ltms_cron_progress_ltms_send_notifications'] ?? 0 );
                return array_values( array_filter(
                    $this->rows,
                    fn( array $row ): bool => $row['sent_at'] === null && $row['channel'] !== 'inapp' && $row['id'] > $last_id
                ) );
            }
            public function query( string $sql ): int {
                if ( str_contains( $sql, 'INSERT INTO' ) ) { return 1; }
                if ( ! preg_match( '/id = (\d+)/', $sql, $matches ) ) { return 0; }
                $id = (int) $matches[1];
                foreach ( $this->rows as &$row ) {
                    if ( $row['id'] === $id && $row['sent_at'] === null ) {
                        $row['sent_at'] = '2026-12-05 18:00:00';
                        return 1;
                    }
                }
                return 0;
            }
            public function update( string $table, array $data, array $where ): int {
                foreach ( $this->rows as &$row ) {
                    if ( $row['id'] === (int) $where['id'] ) {
                        $row['sent_at'] = $data['sent_at'];
                        return 1;
                    }
                }
                return 0;
            }
        };

        \LTMS_Core_Cron_Manager::send_notifications();
        $this->assertSame( 2, $this->dispatched );
        $this->assertSame( 78, $this->transients['ltms_cron_progress_ltms_send_notifications'] );

        \LTMS_Core_Cron_Manager::send_notifications();
        $this->assertSame( 2, $this->dispatched, 'El segundo ciclo no puede reenviar notificaciones ya reclamadas.' );
        $this->assertArrayNotHasKey( 'ltms_cron_progress_ltms_send_notifications', $this->transients );
    }

    public function test_integrity_reverses_only_terminal_orders_and_is_idempotent_on_retry(): void {
        $test = $this;
        $GLOBALS['wpdb'] = new class( $test ) {
            public string $prefix = 'bkr_';
            public string $options = 'bkr_options';
            public string $last_error = '';
            public int $rows_affected = 1;
            private CronFlowE2ETest $test;
            public array $commissions = [
                [ 'id' => 1, 'order_id' => 100, 'status' => 'pending' ],
                [ 'id' => 2, 'order_id' => 101, 'status' => 'pending' ],
                [ 'id' => 3, 'order_id' => 102, 'status' => 'pending' ],
            ];
            public array $queries = [];
            public array $last_ids = [];
            public function __construct( CronFlowE2ETest $test ) { $this->test = $test; }
            public function prepare( string $sql, mixed ...$args ): string { return $sql; }
            public function query( string $sql ): int { return 1; }
            public function get_results( string $sql ): array {
                $this->queries[] = $sql;
                $last_id = (int) ( $this->test->transients['ltms_cron_progress_ltms_integrity_check'] ?? 0 );
                $this->last_ids[] = $last_id;
                return array_values( array_filter(
                    $this->commissions,
                    fn( array $row ): bool => $row['status'] === 'pending' && $row['id'] > $last_id
                ) );
            }
            public function update( string $table, array $data, array $where ): int {
                foreach ( $this->commissions as &$row ) {
                    if ( $row['id'] === (int) $where['id'] && $row['status'] === 'pending' ) {
                        $row['status'] = $data['status'];
                        return 1;
                    }
                }
                return 0;
            }
        };
        $orders = [
            100 => new class { public function get_status(): string { return 'processing'; } },
            101 => new class { public function get_status(): string { return 'wc-cancelled'; } },
            102 => new class { public function get_status(): string { return 'failed'; } },
        ];
        Functions\when( 'wc_get_order' )->alias( fn( int $id ) => $orders[ $id ] ?? null );

        \LTMS_Core_Cron_Manager::integrity_check();

        $this->assertSame( 'pending', $GLOBALS['wpdb']->commissions[0]['status'] );
        $this->assertSame( 'reversed', $GLOBALS['wpdb']->commissions[1]['status'] );
        $this->assertSame( 'reversed', $GLOBALS['wpdb']->commissions[2]['status'] );
        $this->assertSame( 3, $this->transients['ltms_cron_progress_ltms_integrity_check'] );

        \LTMS_Core_Cron_Manager::integrity_check();
        $this->assertSame( 'pending', $GLOBALS['wpdb']->commissions[0]['status'] );
        $this->assertArrayNotHasKey( 'ltms_cron_progress_ltms_integrity_check', $this->transients, var_export( [ 'transients' => $this->transients, 'last_ids' => $GLOBALS['wpdb']->last_ids ], true ) );
        $this->assertStringNotContainsString( 'wp_posts', implode( '\n', $GLOBALS['wpdb']->queries ) );
    }
}
