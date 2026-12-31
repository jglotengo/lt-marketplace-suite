<?php
/**
 * ShippingCostLedgerTest — Tests unitarios para LTMS_Shipping_Cost_Ledger
 *
 * Cubre:
 * - Constants: STATUS_*, CARRIER_*
 * - check_vendor_budget(): no_vendor, no_limit, ok, over_soft, over_hard
 * - get_vendor_budget(): transaction + FOR UPDATE (P2-4 FIX), fallback to defaults
 * - get_vendor_monthly_spend(): SUM query
 * - get_entry(): returns null on not found
 * - get_kpis(): returns array structure
 * - get_vendor_statement(): returns array structure
 * - auto_open_dispute: SELECT FOR UPDATE (P2-3 FIX)
 *
 * @package LTMS\Tests\Unit
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use ReflectionClass;

/**
 * @covers LTMS_Shipping_Cost_Ledger
 */
class ShippingCostLedgerTest extends LTMS_Unit_Test_Case {

    public object $mock_wpdb;
    public array $queries = [];

    protected function setUp(): void {
        parent::setUp();

        $this->queries = [];

        // Save original wpdb to restore in tearDown (prevents mock leaking
        // into subsequent test classes — root cause of 233 CI errors in #1429).
        if ( ! isset( $GLOBALS['__ltms_saved_wpdb'] ) ) {
            $GLOBALS['__ltms_saved_wpdb'] = $GLOBALS['wpdb'] ?? null;
        }

        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) {
                $this->test->queries[] = $sql;
                return true;
            }
            public function get_var($sql) {
                $this->test->queries[] = $sql;
                return null;
            }
            public function get_row($sql, $o = OBJECT) {
                $this->test->queries[] = $sql;
                return null;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
            public function get_charset_collate() { return 'utf8mb4 utf8mb4_unicode_ci'; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        Functions\stubs([
            // current_time, sanitize_text_field, __, esc_html, get_option, do_action, apply_filters
            // already stubbed in base class.
            // get_current_user_id is defined in bootstrap.php — can't re-stub.
            'wp_mail'             => true,
            'get_post_meta'       => static fn($id, $key, $single) => false,
            'esc_url_raw'         => static fn($s) => $s,
            'wc_get_order'        => static fn($id) => false,
            'wp_next_scheduled'   => static fn($hook) => false,
            'wp_schedule_event'   => true,
        ]);
    }

    protected function tearDown(): void {
        // Restore original wpdb to prevent mock leaking into other tests.
        if ( isset( $GLOBALS['__ltms_saved_wpdb'] ) ) {
            $GLOBALS['wpdb'] = $GLOBALS['__ltms_saved_wpdb'];
        }
        parent::tearDown();
    }

    private static function callPrivate(string $method, mixed ...$args): mixed {
        $ref = new ReflectionClass(\LTMS_Shipping_Cost_Ledger::class);
        $m = $ref->getMethod($method);
        $m->setAccessible(true);
        return $m->invoke(null, ...$args);
    }

    // ── SECCIÓN 1 — Constants ─────────────────────────────────────────────

    public function test_status_constants_have_correct_values(): void {
        $this->assertSame('quoted', \LTMS_Shipping_Cost_Ledger::STATUS_QUOTED);
        $this->assertSame('shipped', \LTMS_Shipping_Cost_Ledger::STATUS_SHIPPED);
        $this->assertSame('delivered', \LTMS_Shipping_Cost_Ledger::STATUS_DELIVERED);
        $this->assertSame('invoiced', \LTMS_Shipping_Cost_Ledger::STATUS_INVOICED);
        $this->assertSame('disputed', \LTMS_Shipping_Cost_Ledger::STATUS_DISPUTED);
        $this->assertSame('reconciled', \LTMS_Shipping_Cost_Ledger::STATUS_RECONCILED);
        $this->assertSame('writeoff', \LTMS_Shipping_Cost_Ledger::STATUS_WRITEOFF);
    }

    public function test_carrier_constants_have_correct_values(): void {
        $this->assertSame('deprisa', \LTMS_Shipping_Cost_Ledger::CARRIER_DEPRISA);
        $this->assertSame('heka', \LTMS_Shipping_Cost_Ledger::CARRIER_HEKA);
        $this->assertSame('aveonline', \LTMS_Shipping_Cost_Ledger::CARRIER_AVEONLINE);
        $this->assertSame('uber', \LTMS_Shipping_Cost_Ledger::CARRIER_UBER);
        $this->assertSame('99envios', \LTMS_Shipping_Cost_Ledger::CARRIER_99ENVIOS);
        $this->assertSame('pickup', \LTMS_Shipping_Cost_Ledger::CARRIER_PICKUP);
        $this->assertSame('own_delivery', \LTMS_Shipping_Cost_Ledger::CARRIER_OWN_DELIVERY);
        $this->assertSame('free_absorbed', \LTMS_Shipping_Cost_Ledger::CARRIER_FREE_ABSORBED);
    }

    // ─── SECCIÓN 1b ─── normalize_carrier_id (DASH-COSTS-001 FIX P1) ───────

    public function test_normalize_carrier_id_maps_99envios(): void {
        $this->assertSame(
            '99envios',
            self::callPrivate('normalize_carrier_id', 'ltms_shipping_99envios_integration', '')
        );
        $this->assertSame(
            '99envios',
            self::callPrivate('normalize_carrier_id', '99envios', '')
        );
    }

    public function test_normalize_carrier_id_does_not_confuse_99envios_with_unknown(): void {
        // Antes del FIX, method_id con 99envios caía al fallback absorbed_provider/unknown.
        $carrier = self::callPrivate('normalize_carrier_id', 'flat_rate:99envios_x', 'heka');
        $this->assertNotSame('unknown', $carrier);
        $this->assertNotSame('heka', $carrier);
        $this->assertSame('99envios', $carrier);
    }

    public function test_normalize_carrier_id_keeps_existing_mappings(): void {
        $this->assertSame('deprisa',   self::callPrivate('normalize_carrier_id', 'shipping_deprisa:1', ''));
        $this->assertSame('aveonline', self::callPrivate('normalize_carrier_id', 'ltms_aveonline:2', ''));
        $this->assertSame('heka',      self::callPrivate('normalize_carrier_id', 'heka_post:1', ''));
        $this->assertSame('uber',      self::callPrivate('normalize_carrier_id', 'uber_direct:1', ''));
        $this->assertSame('own_delivery', self::callPrivate('normalize_carrier_id', 'own_delivery', ''));
        $this->assertSame('free_absorbed', self::callPrivate('normalize_carrier_id', 'free_absorbed', ''));
        // Fallback intacto: sin match → absorbed_provider.
        $this->assertSame('acme', self::callPrivate('normalize_carrier_id', 'other_method', 'acme'));
        // Fallback intacto: sin match ni provider → unknown.
        $this->assertSame('unknown', self::callPrivate('normalize_carrier_id', 'other_method', ''));
    }

    // ─── SECCIÓN 1c ─── get_daily_series / get_monthly_series (DASH-COSTS-001) ───

    public function test_get_daily_series_returns_rows_with_expected_shape(): void {
        $self = $this;
        $rows = [
            [ 'day_key' => '2026-12-30', 'cnt' => '3', 'quote' => '45000.00', 'real' => '47500.00', 'variance' => '2500.00' ],
            [ 'day_key' => '2026-12-29', 'cnt' => '1', 'quote' => '15000.00', 'real' => '0', 'variance' => '0' ],
        ];
        $GLOBALS['wpdb'] = new class($self, $rows) {
            public $prefix = 'wp_';
            private $test;
            private $rows;
            public function __construct($test, array $rows) { $this->test = $test; $this->rows = $rows; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { $this->test->queries[] = $sql; return true; }
            public function get_var($sql) { return null; }
            public function get_row($sql, $o = OBJECT) { return null; }
            public function get_results($sql, $o = OBJECT) { return $this->rows; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
            public function get_charset_collate() { return 'utf8mb4 utf8mb4_unicode_ci'; }
        };

        $series = \LTMS_Shipping_Cost_Ledger::get_daily_series(30);
        $this->assertCount(2, $series);
        $this->assertSame('2026-12-30', $series[0]['day_key']);
        $this->assertSame('3', $series[0]['cnt']);
        $this->assertArrayHasKey('quote', $series[0]);
        $this->assertArrayHasKey('real', $series[0]);
        $this->assertArrayHasKey('variance', $series[0]);
    }

    public function test_get_daily_series_clamps_window_and_queries_ledger_table(): void {
        $self = $this;
        $GLOBALS['wpdb'] = new class($self) {
            public $prefix = 'wp_';
            public $last_sql = '';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return null; }
            public function get_row($sql, $o = OBJECT) { return null; }
            public function get_results($sql, $o = OBJECT) { $this->last_sql = $sql; return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
            public function get_charset_collate() { return 'utf8mb4 utf8mb4_unicode_ci'; }
        };

        $series = \LTMS_Shipping_Cost_Ledger::get_daily_series( 9999 );
        $this->assertSame([], $series);
        $this->assertStringContainsString( 'lt_shipping_cost_ledger', $GLOBALS['wpdb']->last_sql );
        $this->assertStringContainsString( 'GROUP BY DATE(l.created_at)', $GLOBALS['wpdb']->last_sql );
    }

    public function test_get_monthly_series_returns_rows_with_expected_shape(): void {
        $self = $this;
        $rows = [
            [ 'month_key' => '2026-12', 'cnt' => '10', 'quote' => '150000.00', 'real' => '162000.00', 'variance' => '12000.00' ],
        ];
        $GLOBALS['wpdb'] = new class($self, $rows) {
            public $prefix = 'wp_';
            private $test;
            private $rows;
            public function __construct($test, array $rows) { $this->test = $test; $this->rows = $rows; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { $this->test->queries[] = $sql; return true; }
            public function get_var($sql) { return null; }
            public function get_row($sql, $o = OBJECT) { return null; }
            public function get_results($sql, $o = OBJECT) { return $this->rows; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
            public function get_charset_collate() { return 'utf8mb4 utf8mb4_unicode_ci'; }
        };

        $series = \LTMS_Shipping_Cost_Ledger::get_monthly_series(12);
        $this->assertCount(1, $series);
        $this->assertSame('2026-12', $series[0]['month_key']);
        $this->assertSame('10', $series[0]['cnt']);
        $this->assertArrayHasKey('quote', $series[0]);
        $this->assertArrayHasKey('real', $series[0]);
        $this->assertArrayHasKey('variance', $series[0]);
    }

    // ─── SECCIÓN 1d ─── DASH-COSTS-002: ventana de series por período ─────

    public function test_get_series_window_maps_fixed_periods(): void {
        $this->assertSame( [ 'days' => 1, 'months' => 1 ],   \LTMS_Shipping_Cost_Ledger::get_series_window( 'today' ) );
        $this->assertSame( [ 'days' => 30, 'months' => 2 ],  \LTMS_Shipping_Cost_Ledger::get_series_window( 'last_30d' ) );
        $this->assertSame( [ 'days' => 365, 'months' => 36 ], \LTMS_Shipping_Cost_Ledger::get_series_window( 'all' ) );
    }

    public function test_get_series_window_month_uses_day_of_month(): void {
        $window = \LTMS_Shipping_Cost_Ledger::get_series_window( 'month' );
        $this->assertSame( max( 1, (int) gmdate( 'j' ) ), $window['days'] );
        $this->assertSame( 1, $window['months'] );
    }

    public function test_get_series_window_ytd_uses_day_of_year_and_month(): void {
        $window = \LTMS_Shipping_Cost_Ledger::get_series_window( 'ytd' );
        $this->assertSame( (int) gmdate( 'z' ) + 1, $window['days'] );
        $this->assertSame( (int) gmdate( 'n' ), $window['months'] );
    }

    public function test_get_series_window_falls_back_to_month_for_unknown_period(): void {
        $this->assertSame(
            \LTMS_Shipping_Cost_Ledger::get_series_window( 'month' ),
            \LTMS_Shipping_Cost_Ledger::get_series_window( 'bogus' )
        );
    }

    // ─── SECCIÓN 1e ─── DASH-COSTS-002: get_entries_for_export ────────────

    private function make_capturing_wpdb(array $rows = [], mixed $get_var = null): object {
        $self = $this;
        $GLOBALS['wpdb'] = new class($self, $rows, $get_var) {
            public $prefix = 'wp_';
            public array $last_prepare_args = [];
            public string $last_sql = '';
            public int $prepare_calls = 0;
            private $test;
            private $rows;
            private $get_var_result;
            public function __construct($test, array $rows, $get_var) { $this->test = $test; $this->rows = $rows; $this->get_var_result = $get_var; }
            public function prepare($sql, ...$args) {
                $this->prepare_calls++;
                $this->last_sql = $sql;
                $this->last_prepare_args = ( count( $args ) === 1 && is_array( $args[0] ) ) ? $args[0] : $args;
                return $sql;
            }
            public function query($sql) { return true; }
            public function get_var($sql) { $this->last_sql = $sql; return $this->get_var_result; }
            public function get_row($sql, $o = OBJECT) { return null; }
            public function get_results($sql, $o = OBJECT) { return $this->rows; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
            public function get_charset_collate() { return 'utf8mb4 utf8mb4_unicode_ci'; }
        };
        return $GLOBALS['wpdb'];
    }

    public function test_get_entries_for_export_has_no_offset_and_caps_rows(): void {
        $wpdb = $this->make_capturing_wpdb();

        $result = \LTMS_Shipping_Cost_Ledger::get_entries_for_export( [] );
        $this->assertSame( [], $result );
        $this->assertStringContainsString( 'ORDER BY created_at DESC LIMIT %d', $wpdb->last_sql );
        $this->assertStringNotContainsString( 'OFFSET', $wpdb->last_sql );
        $this->assertSame( [ \LTMS_Shipping_Cost_Ledger::EXPORT_MAX_ROWS ], $wpdb->last_prepare_args );
        $this->assertSame( 5000, \LTMS_Shipping_Cost_Ledger::EXPORT_MAX_ROWS );
    }

    public function test_get_entries_for_export_applies_all_filters(): void {
        $wpdb = $this->make_capturing_wpdb();

        \LTMS_Shipping_Cost_Ledger::get_entries_for_export( [
            'carrier'   => '99envios',
            'vendor_id' => 7,
            'status'    => 'invoiced',
            'date_from' => '2026-12-01',
            'date_to'   => '2026-12-31',
        ] );

        $this->assertStringContainsString( 'vendor_id = %d', $wpdb->last_sql );
        $this->assertStringContainsString( 'carrier = %s', $wpdb->last_sql );
        $this->assertStringContainsString( 'status = %s', $wpdb->last_sql );
        $this->assertStringContainsString( 'created_at >= %s', $wpdb->last_sql );
        $this->assertStringContainsString( 'created_at <= %s', $wpdb->last_sql );
        $this->assertSame(
            [ 7, '99envios', 'invoiced', '2026-12-01', '2026-12-31 23:59:59', \LTMS_Shipping_Cost_Ledger::EXPORT_MAX_ROWS ],
            $wpdb->last_prepare_args
        );
    }

    public function test_get_entries_date_to_normalizes_end_of_day(): void {
        // LEDGER-DATE-END-001: antes created_at <= '2026-12-31' excluía las
        // entries del día final (medianoche). El filtro debe incluir el día.
        $wpdb = $this->make_capturing_wpdb();

        \LTMS_Shipping_Cost_Ledger::get_entries( [ 'date_to' => '2026-12-31' ] );
        $this->assertSame( [ '2026-12-31 23:59:59', 50, 0 ], $wpdb->last_prepare_args );

        $this->make_capturing_wpdb();
        \LTMS_Shipping_Cost_Ledger::get_entries_for_export( [ 'date_to' => '2026-12-31' ] );
        $this->assertSame(
            [ '2026-12-31 23:59:59', \LTMS_Shipping_Cost_Ledger::EXPORT_MAX_ROWS ],
            $GLOBALS['wpdb']->last_prepare_args
        );
    }

    public function test_get_entries_date_to_keeps_explicit_datetime(): void {
        $wpdb = $this->make_capturing_wpdb();

        \LTMS_Shipping_Cost_Ledger::get_entries( [ 'date_to' => '2026-12-31 15:30:00' ] );
        $this->assertSame( [ '2026-12-31 15:30:00', 50, 0 ], $wpdb->last_prepare_args );
    }

    public function test_get_entries_for_export_returns_rows(): void {
        $rows = [
            [ 'id' => '1', 'order_id' => '100', 'carrier' => 'deprisa', 'quote_cost' => '50.00' ],
        ];
        $this->make_capturing_wpdb( $rows );

        $result = \LTMS_Shipping_Cost_Ledger::get_entries_for_export( [] );
        $this->assertCount( 1, $result );
        $this->assertSame( 'deprisa', $result[0]['carrier'] );
    }

    public function test_get_entries_keeps_pagination_offset(): void {
        $wpdb = $this->make_capturing_wpdb();

        \LTMS_Shipping_Cost_Ledger::get_entries( [ 'per_page' => 50, 'page' => 3 ] );
        $this->assertStringContainsString( 'LIMIT %d OFFSET %d', $wpdb->last_sql );
        $this->assertSame( [ 50, 100 ], $wpdb->last_prepare_args );
    }

    // ─── SECCIÓN 1f ─── DASH-COSTS-004: count_entries ─────────────────────

    public function test_count_entries_without_filters_skips_prepare(): void {
        $wpdb = $this->make_capturing_wpdb( [], '42' );

        $total = \LTMS_Shipping_Cost_Ledger::count_entries( [] );

        $this->assertSame( 42, $total );
        $this->assertSame( 0, $wpdb->prepare_calls, 'Sin filtros el SQL no tiene placeholders: no debe llamarse prepare()' );
        $this->assertStringContainsString( 'SELECT COUNT(*)', $wpdb->last_sql );
        $this->assertStringContainsString( 'WHERE 1=1', $wpdb->last_sql );
    }

    public function test_count_entries_with_filters_uses_prepare_and_shared_filters(): void {
        $wpdb = $this->make_capturing_wpdb( [], '7' );

        $total = \LTMS_Shipping_Cost_Ledger::count_entries( [ 'carrier' => '99envios', 'date_to' => '2026-12-31' ] );

        $this->assertSame( 7, $total );
        $this->assertSame( 1, $wpdb->prepare_calls );
        $this->assertSame( [ '99envios', '2026-12-31 23:59:59' ], $wpdb->last_prepare_args );
        $this->assertStringContainsString( 'carrier = %s', $wpdb->last_sql );
        $this->assertStringContainsString( 'created_at <= %s', $wpdb->last_sql );
    }

    // ── SECCIÓN 2 — check_vendor_budget ───────────────────────────────────

    public function test_check_vendor_budget_returns_no_vendor_when_id_zero(): void {
        $result = \LTMS_Shipping_Cost_Ledger::check_vendor_budget(0, 100.0);
        $this->assertTrue($result['allowed']);
        $this->assertSame('no_vendor', $result['reason']);
    }

    public function test_check_vendor_budget_returns_no_vendor_when_negative(): void {
        $result = \LTMS_Shipping_Cost_Ledger::check_vendor_budget(-1, 100.0);
        $this->assertTrue($result['allowed']);
        $this->assertSame('no_vendor', $result['reason']);
    }

    public function test_check_vendor_budget_returns_no_limit_when_budget_zero(): void {
        // Mock get_vendor_budget to return budget_limit=0.
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { $this->test->queries[] = $sql; return true; }
            public function get_var($sql) { return 0; } // spent_amount = 0
            public function get_row($sql, $o = OBJECT) {
                $row = [
                    'id' => 1, 'vendor_id' => 1, 'period_year' => 2026, 'period_month' => 7,
                    'budget_limit' => '0.00', 'soft_threshold' => '80.00', 'hard_threshold' => '100.00',
                    'spent_amount' => '0.00', 'spent_pct' => '0.00',
                ];
                return $o === ARRAY_A ? $row : (object)$row;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $result = \LTMS_Shipping_Cost_Ledger::check_vendor_budget(1, 100.0);
        $this->assertTrue($result['allowed']);
        $this->assertSame('no_limit', $result['reason']);
    }

    public function test_check_vendor_budget_returns_ok_when_under_thresholds(): void {
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return '100.00'; } // spent 100
            public function get_row($sql, $o = OBJECT) {
                $row = [
                    'id' => 1, 'vendor_id' => 1, 'period_year' => 2026, 'period_month' => 7,
                    'budget_limit' => '1000.00', 'soft_threshold' => '80.00', 'hard_threshold' => '100.00',
                    'spent_amount' => '100.00', 'spent_pct' => '10.00',
                ];
                return $o === ARRAY_A ? $row : (object)$row;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $result = \LTMS_Shipping_Cost_Ledger::check_vendor_budget(1, 50.0);
        // spent 100 + 50 = 150 / 1000 = 15% → ok.
        $this->assertTrue($result['allowed']);
        $this->assertSame('ok', $result['reason']);
    }

    public function test_check_vendor_budget_returns_over_soft_when_above_80_pct(): void {
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return '850.00'; } // spent 850
            public function get_row($sql, $o = OBJECT) {
                $row = [
                    'id' => 1, 'vendor_id' => 1, 'period_year' => 2026, 'period_month' => 7,
                    'budget_limit' => '1000.00', 'soft_threshold' => '80.00', 'hard_threshold' => '100.00',
                    'spent_amount' => '850.00', 'spent_pct' => '85.00',
                ];
                return $o === ARRAY_A ? $row : (object)$row;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $result = \LTMS_Shipping_Cost_Ledger::check_vendor_budget(1, 0.0);
        // 850 / 1000 = 85% → over_soft.
        $this->assertTrue($result['allowed'], 'Over soft threshold is still allowed');
        $this->assertSame('over_soft_threshold', $result['reason']);
    }

    public function test_check_vendor_budget_returns_over_hard_when_at_100_pct(): void {
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return '1000.00'; }
            public function get_row($sql, $o = OBJECT) {
                $row = [
                    'id' => 1, 'vendor_id' => 1, 'period_year' => 2026, 'period_month' => 7,
                    'budget_limit' => '1000.00', 'soft_threshold' => '80.00', 'hard_threshold' => '100.00',
                    'spent_amount' => '1000.00', 'spent_pct' => '100.00',
                ];
                return $o === ARRAY_A ? $row : (object)$row;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $result = \LTMS_Shipping_Cost_Ledger::check_vendor_budget(1, 0.0);
        // 1000 / 1000 = 100% → over_hard.
        $this->assertFalse($result['allowed'], 'Over hard threshold must be blocked');
        $this->assertSame('over_hard_threshold', $result['reason']);
    }

    public function test_check_vendor_budget_returns_over_hard_with_additional_cost(): void {
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return '950.00'; }
            public function get_row($sql, $o = OBJECT) {
                $row = [
                    'id' => 1, 'vendor_id' => 1, 'period_year' => 2026, 'period_month' => 7,
                    'budget_limit' => '1000.00', 'soft_threshold' => '80.00', 'hard_threshold' => '100.00',
                    'spent_amount' => '950.00', 'spent_pct' => '95.00',
                ];
                return $o === ARRAY_A ? $row : (object)$row;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        // spent 950 + additional 100 = 1050 / 1000 = 105% → over_hard.
        $result = \LTMS_Shipping_Cost_Ledger::check_vendor_budget(1, 100.0);
        $this->assertFalse($result['allowed']);
        $this->assertSame('over_hard_threshold', $result['reason']);
    }

    // ── SECCIÓN 3 — get_vendor_budget (P2-4 FIX TOCTOU) ───────────────────

    public function test_get_vendor_budget_uses_transaction_with_for_update(): void {
        try {
            \LTMS_Shipping_Cost_Ledger::get_vendor_budget(1, 2026, 7);
        } catch (\Throwable $e) {
            // May fail later; we care about the transaction.
        }
        $this->assertContains('START TRANSACTION', $this->queries, 'Must open transaction (P2-4 FIX)');
        $has_for_update = false;
        foreach ($this->queries as $q) {
            if (is_string($q) && str_contains($q, 'FOR UPDATE')) {
                $has_for_update = true;
                break;
            }
        }
        $this->assertTrue($has_for_update, 'Must use SELECT ... FOR UPDATE (P2-4 FIX)');
    }

    public function test_get_vendor_budget_creates_default_when_not_exists(): void {
        // Mock returns null row → trigger INSERT with defaults.
        $self = $this;
        $inserts = [];
        $this->mock_wpdb = new class($self, $inserts) {
            public $prefix = 'wp_';
            private $test;
            private $inserts;
            public function __construct($test, &$inserts) {
                $this->test = $test;
                $this->inserts = &$inserts;
            }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { $this->test->queries[] = $sql; return true; }
            public function get_var($sql) { return '0.00'; }
            public function get_row($sql, $o = OBJECT) {
                // First SELECT returns null (no existing row).
                // After INSERT, second SELECT returns the new row.
                static $call_count = 0;
                $call_count++;
                if ($call_count === 1) return null;
                $row = [
                    'id' => 1, 'vendor_id' => 1, 'period_year' => 2026, 'period_month' => 7,
                    'budget_limit' => '0.00', 'soft_threshold' => '80.00', 'hard_threshold' => '100.00',
                    'spent_amount' => '0.00', 'spent_pct' => '0.00',
                ];
                return $o === ARRAY_A ? $row : (object)$row;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) {
                $this->inserts[] = $d;
                return 1;
            }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $result = \LTMS_Shipping_Cost_Ledger::get_vendor_budget(1, 2026, 7);
        $this->assertIsArray($result);
    }

    // ── SECCIÓN 4 — get_entry returns null when not found ─────────────────

    public function test_get_entry_returns_null_when_not_found(): void {
        $result = \LTMS_Shipping_Cost_Ledger::get_entry(999);
        $this->assertNull($result);
    }

    public function test_get_entry_returns_array_when_found(): void {
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return null; }
            public function get_row($sql, $o = OBJECT) {
                $row = [
                    'id' => 1, 'order_id' => 100, 'vendor_id' => 1,
                    'carrier' => 'deprisa', 'quote_cost' => '50.00',
                    'real_cost' => '55.00', 'status' => 'invoiced',
                ];
                return $o === ARRAY_A ? $row : (object)$row;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $result = \LTMS_Shipping_Cost_Ledger::get_entry(1);
        $this->assertIsArray($result);
        $this->assertSame(1, $result['id']);
        $this->assertSame('invoiced', $result['status']);
    }

    // ── SECCIÓN 5 — get_vendor_monthly_spend ──────────────────────────────

    public function test_get_vendor_monthly_spend_returns_float(): void {
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return '750.50'; }
            public function get_row($sql, $o = OBJECT) { return null; }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $spent = \LTMS_Shipping_Cost_Ledger::get_vendor_monthly_spend(1, 2026, 7);
        $this->assertSame(750.50, $spent);
    }

    public function test_get_vendor_monthly_spend_returns_zero_when_no_rows(): void {
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return null; }
            public function get_row($sql, $o = OBJECT) { return null; }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $spent = \LTMS_Shipping_Cost_Ledger::get_vendor_monthly_spend(1, 2026, 7);
        $this->assertSame(0.0, $spent);
    }

    // ── SECCIÓN 6 — auto_open_dispute (P2-3 FIX TOCTOU) ───────────────────

    public function test_auto_open_dispute_uses_for_update(): void {
        // auto_open_dispute is private; we test it indirectly via the
        // fact that get_vendor_budget now uses FOR UPDATE.
        // Direct test via reflection:
        try {
            self::callPrivate('auto_open_dispute', 1, 100, 200, 50.0, 25.0);
        } catch (\Throwable $e) {
            // May fail later.
        }
        $has_for_update = false;
        foreach ($this->queries as $q) {
            if (is_string($q) && str_contains($q, 'FOR UPDATE')) {
                $has_for_update = true;
                break;
            }
        }
        $this->assertTrue($has_for_update, 'auto_open_dispute must use SELECT ... FOR UPDATE (P2-3 FIX)');
    }

    // ── SECCIÓN 7 — get_kpis structure ────────────────────────────────────

    public function test_get_kpis_returns_array(): void {
        $result = \LTMS_Shipping_Cost_Ledger::get_kpis('month');
        $this->assertIsArray($result);
    }

    public function test_get_vendor_statement_returns_array(): void {
        $self = $this;
        $this->mock_wpdb = new class($self) {
            public $prefix = 'wp_';
            private $test;
            public function __construct($test) { $this->test = $test; }
            public function prepare($sql, ...$args) { return $sql; }
            public function query($sql) { return true; }
            public function get_var($sql) { return '0.00'; }
            public function get_row($sql, $o = OBJECT) {
                $row = [
                    'id' => 1, 'vendor_id' => 1, 'period_year' => 2026, 'period_month' => 7,
                    'budget_limit' => '0.00', 'soft_threshold' => '80.00', 'hard_threshold' => '100.00',
                    'spent_amount' => '0.00', 'spent_pct' => '0.00',
                ];
                return $o === ARRAY_A ? $row : (object)$row;
            }
            public function get_results($sql, $o = OBJECT) { return []; }
            public function get_col($sql) { return []; }
            public function insert($t, $d, $f = null) { return 1; }
            public function update($t, $d, $w, $f = null, $wf = null) { return 1; }
            public function get_charset_collate() { return 'utf8mb4 utf8mb4_unicode_ci'; }
        };
        $GLOBALS['wpdb'] = $this->mock_wpdb;

        $result = \LTMS_Shipping_Cost_Ledger::get_vendor_statement(1, 2026, 7);
        $this->assertIsArray($result);
    }

    // ── SECCIÓN 8 — count_pending / count_by_status / sum_approved ───────

    public function test_get_entries_returns_array(): void {
        $result = \LTMS_Shipping_Cost_Ledger::get_entries([]);
        $this->assertIsArray($result);
    }
}
