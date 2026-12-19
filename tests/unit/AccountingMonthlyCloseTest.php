<?php
/**
 * AccountingMonthlyCloseTest — AC-001 (AUDIT-CONTABLE-2026-12-18)
 *
 * Cubre run_monthly_accounting_close() de LTMS_Accounting_Compliance:
 *
 * 1. AC-001/MONEY-E2E-PAYOUT-NET-001: el gasto de payouts del cierre usa el
 *    NETO desembolsado (mismo disparador que el egreso Alegra) y expone
 *    payout_fees_retained / payouts_gross_wallet como líneas de conciliación.
 * 2. Fallback bruto cuando lt_payout_requests no existe (instalaciones legacy).
 * 3. Defensa: el neto no puede exceder el bruto del wallet.
 * 4. Persistencia del cierre en option ltms_accounting_close_{period}.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Accounting_Compliance
 */
class AccountingMonthlyCloseTest extends TestCase {

	private object $mock_wpdb;
	private object $original_wpdb;
	public array $opts = [];
	public bool $payout_table_exists = true;
	public ?array $payout_row = null;
	public int $get_row_calls = 0;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->opts                = [];
		$this->payout_table_exists = true;
		$this->payout_row          = [ 'net_settled' => 75.0, 'fees_retained' => 5.0, 'gross_wallet' => 80.0 ];
		$this->get_row_calls       = 0;

		Functions\stubs( [
			'current_time'    => static function ( string $type = 'mysql', bool $gmt = false ): string {
				return $type === 'mysql' ? '2026-12-18 12:00:00' : '2026-12-18';
			},
			'update_option'   => function ( string $key, $value, bool $autoload = false ): bool {
				$this->opts[ $key ] = $value;
				return true;
			},
			'get_option'      => static fn( string $key, $default = false ): mixed => $default,
			'__'              => static fn( string $s, string $d = '' ): string => $s,
			'esc_html__'      => static fn( string $s, string $d = '' ): string => $s,
			'sanitize_text_field' => static fn( string $s ): string => $s,
			'wp_json_encode'  => static fn( $data ): string => (string) json_encode( $data ),
		] );

		$self = $this;
		$this->mock_wpdb = new class( $self ) {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function prepare( string $sql, ...$args ): string {
				$i = 0;
				return (string) preg_replace_callback(
					'/%[sdFf]/',
					static function ( array $m ) use ( $args, &$i ): string {
						$arg = $args[ $i++ ] ?? '';
						return is_int( $arg ) || is_float( $arg )
							? (string) $arg
							: "'" . addslashes( (string) $arg ) . "'";
					},
					$sql
				);
			}

			public function get_var( $sql = null ): mixed {
				if ( ! is_string( $sql ) ) {
					return null;
				}
				// SHOW TABLES: distinguir por el nombre resuelto en la query preparada.
				if ( str_contains( $sql, 'SHOW TABLES' ) ) {
					if ( str_contains( $sql, 'lt_payout_requests' ) ) {
						return $this->test->payout_table_exists ? 'wp_lt_payout_requests' : null;
					}
					// lt_shipping_cost_ledger (y cualquier otra): no existe en este test.
					return null;
				}
				if ( str_contains( $sql, 'lt_commissions' ) && str_contains( $sql, 'SUM(commission_amount' ) ) {
					return '200.00';
				}
				if ( str_contains( $sql, 'lt_commissions' ) && str_contains( $sql, 'tax_withholding' ) ) {
					return '10.00';
				}
				if ( str_contains( $sql, 'lt_commissions' ) && str_contains( $sql, 'SUM(CASE WHEN' ) ) {
					return '3';
				}
				if ( str_contains( $sql, 'lt_wallet_transactions' ) && str_contains( $sql, "type = 'payout'" ) ) {
					return '80.00';
				}
				if ( str_contains( $sql, 'lt_wallet_transactions' ) && str_contains( $sql, 'GMF' ) ) {
					return '2.00';
				}
				if ( str_contains( $sql, 'lt_wallet_transactions' ) && str_contains( $sql, 'ReteIVA' ) ) {
					return '3.00';
				}
				if ( str_contains( $sql, 'lt_wallet_transactions' ) && str_contains( $sql, 'ReteICA' ) ) {
					return '4.00';
				}
				if ( str_contains( $sql, 'lt_wallet_transactions' ) && str_contains( $sql, 'Ganancia cambiaria' ) ) {
					return '1.50';
				}
				if ( str_contains( $sql, 'lt_wallet_transactions' ) && str_contains( $sql, 'Pérdida cambiaria' ) ) {
					return '0.50';
				}
				return null;
			}

			public function get_row( $sql = null, $output = 'OBJECT', int $y = 0 ): mixed {
				++$this->test->get_row_calls;
				if ( is_string( $sql ) && str_contains( $sql, 'net_settled' ) ) {
					return $this->test->payout_row;
				}
				return null;
			}

			public function get_results( $sql = null, $output = 'OBJECT' ): array {
				return [];
			}

			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
			}
		};
		$this->original_wpdb = $GLOBALS['wpdb'];
		$GLOBALS['wpdb'] = $this->mock_wpdb;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		Monkey\tearDown();
		parent::tearDown();
	}

	private function run_close(): array {
		return \LTMS_Accounting_Compliance::run_monthly_accounting_close( 11, 2026 );
	}

	/** @test */
	public function test_payout_expense_uses_net_and_exposes_reconciliation_lines(): void {
		$close = $this->run_close();

		$this->assertEqualsWithDelta( 75.0, (float) $close['payouts'], 0.001, 'AC-001: el gasto de payouts debe ser el NETO desembolsado (concilia con Alegra/banco).' );
		$this->assertEqualsWithDelta( 5.0, (float) $close['payout_fees_retained'], 0.001, 'El fee de retiro retenido debe exponerse como línea de conciliación.' );
		$this->assertEqualsWithDelta( 80.0, (float) $close['payouts_gross_wallet'], 0.001, 'El bruto del wallet debe exponerse para trazabilidad.' );
		$this->assertEqualsWithDelta( 75.0, (float) $close['payouts_net_settled'], 0.001 );

		// Total gastos usa el neto: 75 + 0 carrier + 2 GMF + 0.5 fx_loss = 77.5.
		$this->assertEqualsWithDelta( 77.5, (float) $close['total_gastos'], 0.001 );
		// Resultado: 200 revenue + 1.5 fx_gain − 77.5 = 124.0.
		$this->assertEqualsWithDelta( 124.0, (float) $close['resultado_periodo'], 0.001 );
	}

	/** @test */
	public function test_legacy_fallback_uses_gross_wallet_when_payout_requests_table_missing(): void {
		$this->payout_table_exists = false;

		$close = $this->run_close();

		$this->assertSame( 0, $this->get_row_calls, 'Sin tabla de payouts no debe correr el JOIN.' );
		$this->assertEqualsWithDelta( 80.0, (float) $close['payouts'], 0.001, 'Fallback legacy: gasto = bruto del wallet.' );
		$this->assertEqualsWithDelta( 0.0, (float) $close['payout_fees_retained'], 0.001 );
	}

	/** @test */
	public function test_defense_net_cannot_exceed_wallet_gross(): void {
		// Datos corruptos en payout_requests: net > bruto — el cierre debe recortar.
		$this->payout_row = [ 'net_settled' => 200.0, 'fees_retained' => 5.0, 'gross_wallet' => 80.0 ];

		$close = $this->run_close();

		$this->assertEqualsWithDelta( 80.0, (float) $close['payouts'], 0.001, 'El neto no puede exceder el bruto del wallet.' );
	}

	/** @test */
	public function test_close_is_persisted_in_option_for_period(): void {
		$close = $this->run_close();

		$this->assertArrayHasKey( 'ltms_accounting_close_2026-11', $this->opts );
		$stored = $this->opts[ 'ltms_accounting_close_2026-11' ];
		$this->assertSame( '2026-11', $stored['period'] );
		$this->assertEqualsWithDelta( 75.0, (float) $stored['payouts'], 0.001 );
		$this->assertSame( '2026-12-18 12:00:00', $stored['generated_at'] );
	}
}
