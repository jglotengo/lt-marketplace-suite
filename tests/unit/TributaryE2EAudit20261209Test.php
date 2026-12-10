<?php
/**
 * TRIB-E2E-2026-12-09 — regresiones del flujo tributario de punta a punta.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once __DIR__ . '/../stubs/wp-rest-api-stubs.php';

final class TributaryE2EAudit20261209Test extends LTMS_Unit_Test_Case {

	private object $original_wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->original_wpdb = $GLOBALS['wpdb'];
		\LTMS_Tax_Engine::flush_strategies();
		Functions\stubs( [
			'get_transient'    => false,
			'set_transient'    => true,
			'update_user_meta' => true,
			'wp_list_pluck'    => static fn( array $list, string $field ): array => array_map(
				static fn( $item ) => is_array( $item ) ? ( $item[ $field ] ?? null ) : ( $item->$field ?? null ),
				$list
			),
		] );
		Functions\when( 'get_user_meta' )->justReturn( null );
		Functions\when( 'sanitize_key' )->alias(
			static fn( $value ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) )
		);
		Functions\when( 'get_userdata' )->alias(
			static fn( int $id ) => (object) [ 'ID' => $id, 'roles' => [] ]
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		\LTMS_Tax_Engine::flush_strategies();
		parent::tearDown();
	}

	private function mock_vendor_meta( array $meta ): void {
		Functions\when( 'get_user_meta' )->alias(
			static fn( int $vendor_id, string $key, bool $single = true ) => $meta[ $key ] ?? ''
		);
	}

	public function test_registration_regime_aliases_are_normalized_before_tax_calculation(): void {
		$expected = [
			'responsable_iva'     => 'common',
			'persona_juridica'    => 'common',
			'iva'                 => 'common',
			'no_responsable_iva'  => 'simplified',
			'simplificado'        => 'simplified',
			'no_iva'              => 'simplified',
			'gran_contribuyente'  => 'gran_contribuyente',
		];

		foreach ( $expected as $raw => $normalized ) {
			$this->mock_vendor_meta( [
				'ltms_country'    => 'CO',
				'ltms_tax_regime' => $raw,
				'ltms_ciiu_code'  => '4791',
			] );
			$vendor = \LTMS_Business_Order_Split::get_vendor_data( 7 );
			$this->assertSame( $normalized, $vendor['tax_regime'], "Régimen {$raw} no normalizado." );
		}

		$this->mock_vendor_meta( [
			'ltms_country'    => 'CO',
			'ltms_tax_regime' => 'responsable_iva',
			'ltms_ciiu_code'  => '4791',
		] );
		$vendor = \LTMS_Business_Order_Split::get_vendor_data( 7 );
		$result = \LTMS_Tax_Engine::calculate(
			1_000_000.0,
			[ 'product_type' => 'physical' ],
			$vendor,
			'CO'
		);
		$this->assertSame( 25_000.0, $result['retefuente'], 'Un vendor responsable de IVA sí debe tributar ReteFuente.' );
	}

	public function test_mx_vendor_defaults_and_kyc_regime_are_not_forced_to_colombian_simplified(): void {
		$this->mock_vendor_meta( [ 'ltms_country' => 'MX' ] );
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_var( mixed $query = null ): mixed { return 'pf_actividad'; }
		};

		$vendor = \LTMS_Business_Order_Split::get_vendor_data( 8 );
		$this->assertSame( 'pf_actividad', $vendor['tax_regime'], 'El régimen aprobado en KYC MX debe llegar al engine.' );
	}

	public function test_mx_border_flag_reaches_real_tax_strategy(): void {
		$this->mock_vendor_meta( [
			'ltms_country'              => 'MX',
			'ltms_tax_regime'           => 'resico',
			'ltms_monthly_income_avg'   => '20000',
			'ltms_is_border_north_zone' => 'yes',
		] );

		$vendor = \LTMS_Business_Order_Split::get_vendor_data( 9 );
		$result = \LTMS_Tax_Engine::calculate(
			1_000.0,
			[ 'product_type' => 'physical' ],
			$vendor,
			'MX'
		);
		$this->assertSame( 0.08, $result['iva_rate'], 'La frontera norte no debe perderse en get_vendor_data().' );

		$this->mock_vendor_meta( [
			'ltms_country'              => 'MX',
			'ltms_tax_regime'           => 'resico',
			'ltms_monthly_income_avg'   => '20000',
			'ltms_is_border_north_zone' => 'no',
		] );
		$vendor = \LTMS_Business_Order_Split::get_vendor_data( 9 );
		$result = \LTMS_Tax_Engine::calculate( 1_000.0, [ 'product_type' => 'physical' ], $vendor, 'MX' );
		$this->assertSame( 0.16, $result['iva_rate'], 'El string "no" no puede convertirse en true por casteo booleano.' );
	}

	public function test_mx_monthly_income_uses_settled_month_to_date_plus_current_order(): void {
		$this->mock_vendor_meta( [
			'ltms_country'            => 'MX',
			'ltms_tax_regime'         => 'resico',
			'ltms_monthly_income_avg' => '20000',
		] );
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public array $queries = [];
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_var( mixed $query = null ): mixed {
				$query = (string) $query;
				$this->queries[] = $query;
				if ( str_contains( $query, 'SHOW TABLES' ) ) {
					return str_contains( $query, 'lt_redi_commissions' ) ? 'wp_lt_redi_commissions' : 'wp_lt_commissions';
				}
				if ( str_contains( $query, 'SUM(origin_vendor_gross)' ) ) {
					return '5000.00';
				}
				return str_contains( $query, 'SUM(gross_amount)' ) ? '30000.00' : null;
			}
		};

		$vendor = \LTMS_Business_Order_Split::get_vendor_data( 9, 5_000.0, 100, 'MXN' );
		$this->assertSame( 40_000.0, $vendor['monthly_income'], '30k directos + 5k ReDi + 5k actuales.' );
		$retry = \LTMS_Business_Order_Split::get_vendor_data( 9, 5_000.0, 100, 'MXN' );
		$this->assertSame( $vendor['monthly_income'], $retry['monthly_income'], 'El retry no puede duplicar la venta actual.' );
		$result = \LTMS_Tax_Engine::calculate( 5_000.0, [ 'product_type' => 'physical' ], $vendor, 'MX' );
		$this->assertSame( 0.015, $result['isr_rate'] );
		$this->assertSame( 75.0, $result['isr'] );
		$monthly_query = implode( ' ', array_filter( $GLOBALS['wpdb']->queries, static fn( string $query ): bool => str_contains( $query, 'SUM(gross_amount)' ) ) );
		$this->assertStringContainsString( 'COALESCE(SUM(gross_amount),0)', $monthly_query );
		$this->assertStringContainsString( "status IN ('paid','approved')", $monthly_query );
		$this->assertStringContainsString( 'order_id != %d', $monthly_query );
		$this->assertStringContainsString( 'currency = %s', $monthly_query );
		$redi_query = implode( ' ', array_filter( $GLOBALS['wpdb']->queries, static fn( string $query ): bool => str_contains( $query, 'SUM(origin_vendor_gross)' ) ) );
		$this->assertStringContainsString( 'COALESCE(SUM(origin_vendor_gross),0)', $redi_query );
		$this->assertStringContainsString( 'WHERE origin_vendor_id = %d', $redi_query, 'La fuente ReDi debe usar su columna real origin_vendor_id.' );
	}

	public function test_mixed_mx_items_share_full_order_income_and_retry_is_stable(): void {
		$this->mock_vendor_meta( [ 'ltms_country' => 'MX', 'ltms_tax_regime' => 'resico' ] );
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $product_id, string $key ): mixed => match ( $key ) {
				'_ltms_vendor_id' => 9,
				'_ltms_product_type' => 20 === $product_id ? 'physical' : 'digital',
				default => '',
			}
		);
		$items = [];
		foreach ( [ 20, 21 ] as $product_id ) {
			$items[] = new class( $product_id ) {
				public function __construct( private int $product_id ) {}
				public function get_product_id(): int { return $this->product_id; }
				public function get_total(): float { return 20_000.0; }
				public function get_subtotal(): float { return 20_000.0; }
				public function get_quantity(): int { return 1; }
				public function get_name(): string { return 'Producto'; }
			};
		}
		$order = new class( $items ) extends \WC_Order {
			public function __construct( private array $items ) {}
			public function get_id(): int { return 100; }
			public function get_currency(): string { return 'MXN'; }
			public function get_items(): array { return $this->items; }
			public function get_meta( string $key, bool $single = true ): mixed { return ''; }
			public function get_billing_city(): string { return ''; }
		};
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_var( mixed $query = null ): mixed {
				$query = (string) $query;
				if ( str_contains( $query, 'SHOW TABLES' ) ) {
					return str_contains( $query, 'lt_redi_commissions' ) ? 'wp_lt_redi_commissions' : 'wp_lt_commissions';
				}
				return str_contains( $query, 'SUM(' ) ? '0' : null;
			}
		};
		$method = new \ReflectionMethod( \LTMS_Business_Order_Split::class, 'calculate_vendor_tax_breakdown' );
		$method->setAccessible( true );
		$result = $method->invoke( null, 40_000.0, $items, $order, 9, 'MX' );

		$this->assertSame( 600.0, $result['isr'], 'Los 40k del pedido se evalúan una vez al 1.5% = 600; ningún item queda fuera.' );
		$this->assertSame( 0.015, $result['isr_rate'] );
		$retry = $method->invoke( null, 40_000.0, $items, $order, 9, 'MX' );
		$this->assertSame( $result['isr'], $retry['isr'] );
	}

	public function test_monthly_income_sql_error_is_not_silently_converted_to_zero(): void {
		$this->mock_vendor_meta( [ 'ltms_country' => 'MX', 'ltms_tax_regime' => 'resico' ] );
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public string $last_error = 'deadlock simulated';
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_var( mixed $query = null ): mixed {
				return str_contains( (string) $query, 'SHOW TABLES' ) ? 'wp_lt_commissions' : null;
			}
		};
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Monthly income query failed' );
		\LTMS_Business_Order_Split::get_vendor_data( 9, 5_000.0, 100, 'MXN' );
	}

	public function test_tax_breakdown_applies_conservative_fallback_when_monthly_query_fails(): void {
		$this->mock_vendor_meta( [ 'ltms_country' => 'MX', 'ltms_tax_regime' => 'resico' ] );
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $product_id, string $key ): mixed => match ( $key ) {
				'_ltms_vendor_id' => 9,
				'_ltms_product_type' => 'physical',
				default => '',
			}
		);
		$item = new class {
			public function get_product_id(): int { return 20; }
			public function get_total(): float { return 5_000.0; }
			public function get_name(): string { return 'Producto'; }
			public function get_subtotal(): float { return 5_000.0; }
			public function get_quantity(): int { return 1; }
		};
		$order = new class( $item ) extends \WC_Order {
			public function __construct( private object $item ) {}
			public function get_id(): int { return 100; }
			public function get_currency(): string { return 'MXN'; }
			public function get_items(): array { return [ $this->item ]; }
			public function get_meta( string $key, bool $single = true ): mixed { return ''; }
			public function get_billing_city(): string { return ''; }
		};
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public string $last_error = 'deadlock simulated';
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_var( mixed $query = null ): mixed {
				return str_contains( (string) $query, 'SHOW TABLES' ) ? 'wp_lt_commissions' : null;
			}
		};
		$method = new \ReflectionMethod( \LTMS_Business_Order_Split::class, 'calculate_tax_breakdown' );
		$method->setAccessible( true );
		$result = $method->invoke( null, 5_000.0, $order, 9, 'MX', 'physical' );
		$this->assertSame( 500.0, $result['withholding_total'], 'Un fallo SQL debe activar el 10% conservador, no abortar ni retener cero.' );
	}

	public function test_current_order_redi_gross_matches_self_purchase_rule(): void {
		\LTMS_Core_Config::set( 'ltms_platform_commission_rate', 0.10 );
		Functions\when( 'get_post_meta' )->alias(
			static fn( int $product_id, string $key ): mixed => match ( $key ) {
				'_ltms_redi_origin_product_id' => 100,
				'_ltms_redi_origin_vendor_id' => 9,
				'_ltms_redi_rate' => 0.20,
				'_ltms_vendor_id' => 55,
				default => '',
			}
		);
		$item = new class {
			public function get_product_id(): int { return 55; }
			public function get_total(): float { return 100.0; }
		};
		$order = new class( $item ) extends \WC_Order {
			public function __construct( private object $item ) {}
			public function get_items(): array { return [ $this->item ]; }
			public function get_customer_id(): int { return 55; }
		};
		$gross = \LTMS_Business_Order_Split::get_current_order_vendor_gross( $order, 9 );
		$this->assertSame( 90.0, $gross, 'Self-purchase: 100 - 10 plataforma - 0 reseller = 90, no 70.' );
	}

	public function test_redi_accepts_the_canonical_total_withholding_key(): void {
		$tax = \LTMS_Tax_Engine::calculate(
			1_000_000.0,
			[ 'product_type' => 'physical' ],
			[ 'tax_regime' => 'common', 'ciiu_code' => '4791', 'municipality_code' => '' ],
			'CO'
		);
		$this->assertArrayHasKey( 'total_withholding', $tax );
		$this->assertGreaterThan( 0.0, $tax['total_withholding'] );

		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-redi-order-split.php' );
		$this->assertStringContainsString(
			"['total_withholding']",
			$source,
			'ReDi debe leer la clave canónica devuelta por las estrategias, no solo withholding_total.'
		);
	}

	public function test_ieps_rate_is_part_of_the_persisted_tax_schema(): void {
		$columns = \LTMS_Business_Order_Split::available_per_tax_columns( true );
		$this->assertArrayHasKey( 'ieps_rate', $columns );
	}

	public function test_annual_close_uses_canonical_tax_columns_and_only_settled_rows(): void {
		Functions\when( 'get_userdata' )->justReturn( null );
		$row = [
			'vendor_id'           => 42,
			'total_retefuente'    => '100.00',
			'total_reteiva'       => '20.00',
			'total_reteica'       => '30.00',
			'total_isr'           => '50.00',
			'total_iva'           => '1900.00',
			'total_ieps'          => '0.00',
			'total_iva_retenido'  => '20.00',
			'total_ieps_retenido' => '0.00',
			'total_ops'           => '5',
			'total_bruto'         => '10000.00',
			'total_neto'          => '9800.00',
		];
		$GLOBALS['wpdb'] = new class( $row ) {
			public string $prefix = 'wp_';
			public array $queries = [];
			public function __construct( private array $row ) {}
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_results( mixed $query = null, string $output = OBJECT ): array {
				$this->queries[] = (string) $query;
				return [ $this->row ];
			}
		};

		$result = \LTMS_Fiscal_Annual_Close::generate_annual_withholding_certificates( 2025 );
		$cert   = $result['certificates'][0];
		$this->assertSame( 100.0, $cert['retefuente'] );
		$this->assertSame( 20.0, $cert['reteiva'] );
		$this->assertSame( 30.0, $cert['reteica'] );

		$query = implode( ' ', $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'COALESCE(isr_amount,tax_withholding,0)', $query );
		$this->assertStringContainsString( 'total_reteiva', $query );
		$this->assertStringContainsString( "status IN ('paid','approved')", $query );
	}

	public function test_fiscal_online_transactions_keep_base_final_and_withholdings_consistent(): void {
		if ( ! class_exists( 'LTMS_Fiscal_Online_Access' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/admin/class-ltms-fiscal-online-access.php';
		}
		$row = [
			'id' => 1, 'order_id' => 100, 'vendor_id' => 7, 'service_type' => 'producto',
			'gross_amount' => 1000.0, 'iva_amount' => 160.0,
			'iva_retenido' => 0.0, 'reteiva_amount' => 106.67,
			'ieps_amount' => 0.0, 'ieps_retenido' => 0.0,
			'isr_amount' => 12.5, 'tax_withholding' => 119.17,
			'vendor_amount' => 700.0, 'currency' => 'MXN', 'country_code' => 'MX',
			'created_at' => '2026-01-15 10:00:00', 'cfdi_folio' => 'UUID-1', 'sat_cfdi_folio' => '',
			'customer_rfc' => 'XAXX010101000', 'payment_method_buyer' => 'card',
			'payment_method_vendor' => 'bank', 'payment_method_platform' => 'wallet',
			'is_import' => 0, 'aranceles_amount' => 0.0, 'is_hospedaje' => 0, 'property_address_mx' => '',
		];
		$GLOBALS['wpdb'] = new class( $row ) {
			public string $prefix = 'wp_';
			public function __construct( private array $row ) {}
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_results( mixed $query = null, string $output = OBJECT ): array { return [ $this->row ]; }
		};
		$request = new class extends \WP_REST_Request {
			public function get_param( string $key ): mixed { return null; }
		};

		$data = \LTMS_Fiscal_Online_Access::get_fiscal_transactions( $request )->get_data();
		$tx   = $data['transactions'][0];
		$this->assertSame( 1000.0, $tx['c_precio_sin_iva'] );
		$this->assertSame( 1160.0, $tx['e_precio_final_iva'] );
		$this->assertSame( 106.67, $tx['iva_retenido'] );
		$this->assertSame( 12.5, $tx['isr_retenido'], 'ISR no puede incluir también la retención de IVA.' );
	}

	public function test_sat_and_dian_reports_join_only_one_kyc_row_per_vendor(): void {
		if ( ! class_exists( 'LTMS_Admin_SAT_Report' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/admin/class-ltms-admin-sat-report.php';
		}
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public array $queries = [];
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_results( mixed $query = null, string $output = OBJECT ): array {
				$this->queries[] = (string) $query;
				return [];
			}
		};
		$report = new \LTMS_Admin_SAT_Report();
		foreach ( [ 'get_sat_art30b_data', 'get_dian_exogena_data' ] as $method_name ) {
			$method = new \ReflectionMethod( \LTMS_Admin_SAT_Report::class, $method_name );
			$method->setAccessible( true );
			if ( 'get_sat_art30b_data' === $method_name ) {
				$method->invoke( $report, '2026-01', '' );
			} else {
				$method->invoke( $report, 2026, 1, '' );
			}
		}

		$this->assertCount( 2, $GLOBALS['wpdb']->queries );
		foreach ( $GLOBALS['wpdb']->queries as $query ) {
			$this->assertStringContainsString( 'k.id = (', $query );
			$this->assertStringContainsString( 'ORDER BY k2.id DESC LIMIT 1', $query );
			$this->assertStringNotContainsString( 'ON k.vendor_id = c.vendor_id', $query );
		}
	}

	public function test_ddp_warning_has_one_argument_per_placeholder(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-order-split.php' );
		$expected = <<<'PHP'
                        $vendor_id,
                        $ddp_duties,
                        $wallet_balance,
                        round( $ddp_duties - $debit_amount, 2 )
PHP;
		$this->assertStringContainsString( $expected, $source, 'DDP debe pasar 4 argumentos a sus 4 placeholders (PHPStan QA).' );
	}

	public function test_commission_writer_keeps_country_and_timestamp_as_strings_on_update(): void {
		if ( ! class_exists( 'LTMS_Commission_Writer' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/admin/class-ltms-commission-writer.php';
		}
		$item = new class {
			public function get_product(): mixed { return null; }
			public function get_subtotal(): float { return 1000.0; }
			public function get_product_id(): int { return 10; }
			public function get_meta( string $key ): mixed { return 7; }
		};
		$order = new class( $item ) {
			public function __construct( private object $item ) {}
			public function get_id(): int { return 100; }
			public function get_payment_method(): string { return 'openpay_card'; }
			public function get_billing_country(): string { return 'MX'; }
			public function get_meta( string $key ): mixed { return '_ltms_service_type' === $key ? 'producto' : ''; }
			public function get_items(): array { return [ $this->item ]; }
		};
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public array $updates = [];
			public function prepare( string $query, mixed ...$args ): string { return $query; }
			public function get_row( mixed $query = null ): object { return (object) [ 'id' => 55 ]; }
			public function update( string $table, array $data, array $where, mixed $formats = null, mixed $where_formats = null ): int {
				$this->updates[] = compact( 'table', 'data', 'where', 'formats', 'where_formats' );
				return 1;
			}
			public function insert( string $table, array $data, mixed $formats = null ): int { return 1; }
			public function query( string $query ): int { return 1; }
		};

		$writer = new \LTMS_Commission_Writer();
		$method = new \ReflectionMethod( \LTMS_Commission_Writer::class, 'write_fiscal_fields' );
		$method->setAccessible( true );
		$method->invoke( $writer, 100 );

		$update = $GLOBALS['wpdb']->updates[0];
		$this->assertSame( 'MX', $update['data']['country_code'] );
		$this->assertContains( 'updated_at', array_keys( $update['data'] ) );
		$this->assertSame( array_fill( 0, 9, '%s' ), $update['formats'] );
	}
}
