<?php
/**
 * AdminShippingLedgerTest — Tests unitarios para LTMS_Admin_Shipping_Ledger
 * (DASH-COSTS-002: export CSV del ledger).
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * @covers LTMS_Admin_Shipping_Ledger
 */
class AdminShippingLedgerTest extends LTMS_Unit_Test_Case {

    // ── SECCIÓN 1 — Hooks de init() ───────────────────────────────────────

    public function test_init_registers_ledger_export_hook(): void {
        $hooks = [];
        Functions\when( 'add_action' )->alias(
            static function ( string $hook ) use ( &$hooks ): void {
                $hooks[] = $hook;
            }
        );

        \LTMS_Admin_Shipping_Ledger::init();

        $this->assertContains( 'admin_post_ltms_export_shipping_ledger', $hooks );
    }

    // ── SECCIÓN 2 — Guards de handle_ledger_export() ──────────────────────

    public function test_handle_ledger_export_dies_without_capability(): void {
        Functions\when( 'current_user_can' )->justReturn( false );
        Functions\when( 'wp_die' )->alias(
            static function (): never {
                throw new \RuntimeException( 'wp_die' );
            }
        );

        $threw = false;
        try {
            \LTMS_Admin_Shipping_Ledger::handle_ledger_export();
        } catch ( \RuntimeException $e ) {
            $threw = str_contains( $e->getMessage(), 'wp_die' );
        }

        $this->assertTrue( $threw );
    }

    public function test_handle_ledger_export_verifies_nonce(): void {
        Functions\when( 'current_user_can' )->justReturn( true );
        $checked = null;
        Functions\when( 'check_admin_referer' )->alias(
            static function ( string $action ) use ( &$checked ): never {
                $checked = $action;
                throw new \RuntimeException( 'nonce_fail' );
            }
        );

        $threw = false;
        try {
            \LTMS_Admin_Shipping_Ledger::handle_ledger_export();
        } catch ( \RuntimeException $e ) {
            $threw = str_contains( $e->getMessage(), 'nonce_fail' );
        }

        $this->assertTrue( $threw );
        $this->assertSame( 'ltms_export_shipping_ledger', $checked );
    }

    // ── SECCIÓN 3 — build_ledger_csv() ────────────────────────────────────

    public function test_build_ledger_csv_outputs_header_and_rows(): void {
        $rows = [
            [
                'id'              => '12',
                'order_id'        => '345',
                'vendor_id'       => '9',
                'carrier'         => 'deprisa',
                'tracking_number' => 'TRK123456',
                'quote_cost'      => '10000.00',
                'buyer_paid'      => '5000.00',
                'vendor_charged'  => '0.00',
                'real_cost'       => '12000.50',
                'variance'        => '2000.50',
                'variance_pct'    => '20.01',
                'currency'        => 'COP',
                'status'          => 'invoiced',
                'created_at'      => '2026-12-30 10:00:00',
            ],
        ];

        $csv   = \LTMS_Admin_Shipping_Ledger::build_ledger_csv( $rows );
        $lines = array_values( array_filter( explode( "\n", $csv ), static fn( $l ) => $l !== '' ) );

        $this->assertCount( 2, $lines );

        $header = str_getcsv( $lines[0] );
        $this->assertSame(
            [ 'ID', 'Pedido', 'Vendor', 'Carrier', 'Tracking', 'Cotizado', 'Buyer Paid', 'Vendor Charged', 'Real', 'Varianza', 'Varianza %', 'Moneda', 'Estado', 'Creado' ],
            $header
        );

        $row = str_getcsv( $lines[1] );
        $this->assertSame( '12', $row[0] );
        $this->assertSame( '345', $row[1] );
        $this->assertSame( 'deprisa', $row[3] );
        $this->assertSame( 'TRK123456', $row[4] );
        $this->assertSame( '10000', $row[5] );
        $this->assertSame( '5000', $row[6] );
        $this->assertSame( '12000.5', $row[8] );
        $this->assertSame( '2000.5', $row[9] );
        $this->assertSame( '20.01', $row[10] );
        $this->assertSame( 'COP', $row[11] );
        $this->assertSame( 'invoiced', $row[12] );
        $this->assertSame( '2026-12-30 10:00:00', $row[13] );
    }

    public function test_build_ledger_csv_outputs_empty_cells_for_null_real_and_variance(): void {
        $rows = [
            [
                'id'              => '13',
                'order_id'        => '346',
                'vendor_id'       => '9',
                'carrier'         => 'heka',
                'tracking_number' => null,
                'quote_cost'      => '0',
                'buyer_paid'      => '0',
                'vendor_charged'  => '0',
                'real_cost'       => null,
                'variance'        => null,
                'variance_pct'    => null,
                'currency'        => 'COP',
                'status'          => 'quoted',
                'created_at'      => '2026-12-30 11:00:00',
            ],
        ];

        $csv   = \LTMS_Admin_Shipping_Ledger::build_ledger_csv( $rows );
        $lines = array_values( array_filter( explode( "\n", $csv ), static fn( $l ) => $l !== '' ) );
        $row   = str_getcsv( $lines[1] );

        $this->assertSame( '', $row[4] );
        $this->assertSame( '', $row[8] );
        $this->assertSame( '', $row[9] );
        $this->assertSame( '', $row[10] );
    }

    public function test_build_ledger_csv_neutralizes_formula_injection(): void {
        $rows = [
            [
                'id'              => '14',
                'order_id'        => '347',
                'vendor_id'       => '9',
                'carrier'         => '-carrier',
                'tracking_number' => '=cmd|/c calc!A1',
                'quote_cost'      => '1',
                'buyer_paid'      => '1',
                'vendor_charged'  => '1',
                'real_cost'       => null,
                'variance'        => null,
                'variance_pct'    => null,
                'currency'        => 'COP',
                'status'          => '@status',
                'created_at'      => '2026-12-30 12:00:00',
            ],
        ];

        $csv   = \LTMS_Admin_Shipping_Ledger::build_ledger_csv( $rows );
        $lines = array_values( array_filter( explode( "\n", $csv ), static fn( $l ) => $l !== '' ) );
        $row   = str_getcsv( $lines[1] );

        $this->assertSame( "'-carrier", $row[3] );
        $this->assertSame( "'=cmd|/c calc!A1", $row[4] );
        $this->assertSame( "'@status", $row[12] );
    }

    public function test_build_ledger_csv_with_no_rows_returns_only_header(): void {
        $csv = \LTMS_Admin_Shipping_Ledger::build_ledger_csv( [] );
        $this->assertStringStartsWith( 'ID,Pedido,Vendor', $csv );
        $this->assertStringNotContainsString( "\n", rtrim( $csv, "\n" ) );
    }

    // ── SECCIÓN 3b — get_disputes() (LEDGER-DISPUTES-PREPARE-001) ─────────

    private function make_wpdb_stub(): object {
        $GLOBALS['wpdb'] = new class {
            public $prefix = 'wp_';
            public array $calls = [];
            public string $last_sql = '';
            public function prepare( $sql, ...$args ) {
                $this->calls[] = 'prepare';
                return $sql;
            }
            public function get_results( $sql, $o = OBJECT ) {
                $this->calls[] = 'get_results';
                $this->last_sql = $sql;
                return [];
            }
            public function get_var( $sql ) { return null; }
            public function query( $sql ) { return true; }
        };
        return $GLOBALS['wpdb'];
    }

    public function test_get_disputes_without_filter_skips_prepare(): void {
        $wpdb = $this->make_wpdb_stub();

        \LTMS_Admin_Shipping_Ledger::get_disputes( '' );

        $this->assertSame( [ 'get_results' ], $wpdb->calls, 'Sin filtro no debe llamarse wpdb::prepare() sin placeholders' );
        $this->assertStringContainsString( 'ORDER BY opened_at DESC LIMIT 200', $wpdb->last_sql );
    }

    public function test_get_disputes_with_filter_uses_prepare(): void {
        $wpdb = $this->make_wpdb_stub();

        \LTMS_Admin_Shipping_Ledger::get_disputes( 'open' );

        $this->assertSame( [ 'prepare', 'get_results' ], $wpdb->calls );
        $this->assertStringContainsString( 'WHERE status = %s', $wpdb->last_sql );
    }

    public function test_ledger_tab_uses_count_entries_for_pagination(): void {
        // DASH-COSTS-004: la pestaña Ledger ahora calcula total y renderiza paginación.
        $view = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/views/html-admin-shipping-ledger.php' );
        $this->assertStringContainsString( 'LTMS_Shipping_Cost_Ledger::count_entries(', $view );
        $this->assertStringContainsString( 'ltms-ledger-pagination', $view );
    }

    public function test_invoices_tab_carrier_list_includes_99envios(): void {
        // LEDGER-INVOICES-99ENVIOS-001: el import de facturas debe ofrecer 99envios.
        $view = file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/views/html-admin-shipping-ledger.php' );
        $this->assertStringContainsString(
            "carriers = [ 'deprisa', 'heka', 'aveonline', 'uber', '99envios' ];",
            $view
        );
    }

    // ── SECCIÓN 4 — Reflexión ─────────────────────────────────────────────

    public function test_export_methods_are_public_static(): void {
        foreach ( [ 'handle_ledger_export', 'build_ledger_csv' ] as $method ) {
            $rm = new \ReflectionMethod( \LTMS_Admin_Shipping_Ledger::class, $method );
            $this->assertTrue( $rm->isPublic(), $method . ' must be public' );
            $this->assertTrue( $rm->isStatic(), $method . ' must be static' );
        }
    }
}
