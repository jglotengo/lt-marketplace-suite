<?php
/**
 * RediReversalTest — FIN-REDI-01 (2026-12-01, QA_REPORT §0.33)
 *
 * Cubre la reversión de comisiones ReDi en
 * LTMS_Redi_Order_Listener::on_order_cancelled():
 *
 * 1. Reversión con holds activos (estado normal pre-vesting): cancel-hold
 *    atómico para origin y reseller + comisión → 'reversed'.
 * 2. Reversión con saldos insuficientes (retirados/clawback previo): clawback
 *    con saldo negativo en ambos vendors.
 * 3. Self-purchase (reseller_commission = 0): solo origin se revierte.
 * 4. Fallo parcial: comisión NO se marca 'reversed' (retry re-intenta).
 * 5. Idempotencia: re-ejecución no duplica débitos.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Class RediReversalTest
 */
class RediReversalTest extends LTMS_Unit_Test_Case {

	private object $mock_wpdb;
	public array $queries      = [];
	public array $inserts      = [];
	public array $updates      = [];
	public array $orders       = [];
	public array $post_meta    = [];
	public bool $stock_restored = false;
	public array $wallets      = [];   // vendor_id => row (mutable)
	public array $holds        = [];   // vendor_id => row (object|null)
	public array $redi_rows    = [];
	public int $existing_tx    = 0;
	private object $original_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->queries   = [];
		$this->inserts   = [];
		$this->updates   = [];
		$this->orders    = [];
		$this->post_meta = [];
		$this->stock_restored = false;
		$this->wallets   = [];
		$this->holds     = [];
		$this->redi_rows = [];
		$this->existing_tx = 0;

		$this->original_wpdb = $GLOBALS['wpdb'];

		$self = $this;
		$this->mock_wpdb = new class( $self ) {
			public $prefix      = 'wp_';
			public $postmeta    = 'wp_postmeta';
			public $insert_id   = 1;
			public $last_error  = '';
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}
			public function prepare( $sql, ...$args ) {
				if ( ! empty( $args ) ) {
					foreach ( $args as $a ) {
						$replacement = is_numeric( $a ) ? (string) $a : "'" . addslashes( (string) $a ) . "'";
						$sql = preg_replace( '/%[dsf]/', $replacement, $sql, 1 );
					}
				}
				return $sql;
			}
			public function query( $sql ) {
				$this->test->queries[] = $sql;
				return true;
			}
			public function get_var( $sql ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'GET_LOCK' ) ) {
					return 1;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'RELEASE_LOCK' ) ) {
					return 1;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'MAX(CASE WHEN meta_value' ) ) {
					return $this->test->stock_restored ? 1 : null;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'SELECT MIN(meta_id)' ) ) {
					return $this->test->stock_restored ? 1 : null;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'lt_vendor_kyc' ) ) {
					return null;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'reference' ) && str_contains( $sql, 'lt_wallet_transactions' ) ) {
					return $this->test->existing_tx;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'ancestor_path' ) ) {
					return '';
				}
				return null;
			}
			public function get_row( $sql, $o = OBJECT ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'lt_vendor_wallets' ) ) {
					if ( preg_match( '/vendor_id = (\d+)/', (string) $sql, $m ) ) {
						return $this->test->wallets[ (int) $m[1] ] ?? null;
					}
				}
				if ( is_string( $sql ) && str_contains( $sql, 'lt_wallet_holds' ) ) {
					if ( preg_match( '/vendor_id = (\d+)/', (string) $sql, $m ) ) {
						return $this->test->holds[ (int) $m[1] ] ?? null;
					}
				}
				if ( is_string( $sql ) && str_contains( $sql, 'lt_redi_commissions' ) ) {
					return null;
				}
				return null;
			}
			public function get_results( $sql, $o = OBJECT ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'lt_redi_commissions' ) ) {
					return $this->test->redi_rows;
				}
				// MONEY-E2E-REFUND-CANCEL-NEG-001: reverse_wallet_for_vendor ahora
				// lee TODOS los holds activos vía get_active_holds (get_results),
				// no el último por get_row. Sin este handler el cancel-hold ReDi
				// degradaba a clawback en el mock (1 update en vez de 2).
				if ( is_string( $sql ) && str_contains( $sql, 'lt_wallet_holds' ) ) {
					if ( preg_match( '/vendor_id = (\d+)/', (string) $sql, $m ) ) {
						$hold   = $this->test->holds[ (int) $m[1] ] ?? null;
						$active = $hold && in_array( $hold->status ?? 'held', [ 'held', 'frozen' ], true );
						return $active ? [ $hold ] : [];
					}
					return [];
				}
				return [];
			}
			public function get_col( $sql ) {
				return [];
			}
			public function insert( $t, $d, $f = null ) {
				$this->test->inserts[] = [ 'table' => $t, 'data' => $d ];
				if ( $t === $this->postmeta && ( $d['meta_key'] ?? '' ) === '_ltms_redi_stock_restored' ) {
					$this->test->stock_restored = ( $d['meta_value'] ?? '' ) === '1';
				}
				$this->insert_id++;
				return 1;
			}
			public function update( $t, $d, $w, $f = null, $wf = null ) {
				$this->test->updates[] = [ 'table' => $t, 'data' => $d, 'where' => $w ];
				if ( $t === $this->postmeta && isset( $w['meta_id'] ) ) {
					$this->test->stock_restored = ( $d['meta_value'] ?? '' ) === '1';
				}
				if ( is_string( $t ) && str_contains( $t, 'lt_vendor_wallets' ) ) {
					$vid = (int) ( $w['id'] ?? 0 );
					if ( isset( $this->test->wallets[ $vid ] ) && is_array( $this->test->wallets[ $vid ] ) ) {
						foreach ( $d as $k => $v ) {
							if ( array_key_exists( $k, $this->test->wallets[ $vid ] ) ) {
								$this->test->wallets[ $vid ][ $k ] = $v;
							}
						}
					}
				}
				return 1;
			}
			public function get_charset_collate() {
				return 'utf8mb4';
			}
		};
		$GLOBALS['wpdb'] = $this->mock_wpdb;

		Functions\stubs( [
			'get_post_meta'    => function ( $post_id, $key = '', $single = true ) use ( $self ) {
				return $self->post_meta[ (int) $post_id ][ $key ] ?? '';
			},
			'update_post_meta' => static fn( ...$args ) => true,
			'wp_mail'          => static fn( ...$args ) => true,
			'get_userdata'     => static fn( $id ) => null,
			'get_option'       => static fn( $k, $d = null ) => $d,
			'wc_get_product'   => static fn( $id ) => null,
			'get_users'        => static fn( $args = [] ) => [],
			'wp_json_encode'   => static fn( $v ) => json_encode( $v ),
			'wc_price'         => static fn( $amount, $args = [] ) => '$' . $amount,
			'wp_strip_all_tags' => static fn( $v ) => $v,
			'get_bloginfo'     => static fn( $k = '' ) => 'LTMS Test',
			'esc_url_raw'      => static fn( $v ) => $v,
			'esc_html__'       => static fn( $t, $d = null ) => $t,
			'esc_html_e'       => static fn( $t, $d = null ) => null,
			'_n'               => static fn( $single, $plural, $num, $d = null ) => ( 1 === (int) $num ? $single : $plural ),
		] );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		parent::tearDown();
	}

	// ── Helpers ──────────────────────────────────────────────────────────

	private function make_order( int $id ): object {
		return new class( $id ) extends \WC_Order {
			public function __construct( private int $id ) {}
			public function get_id(): int {
				return $this->id;
			}
			public function get_currency(): string {
				return 'COP';
			}
			public function get_order_number(): string {
				return '#' . $this->id;
			}
			public function get_items(): array {
				return [];
			}
		};
	}

	private function register_order( object $order ): void {
		$self = $this;
		$this->orders[ $order->get_id() ] = $order;
		Functions\stubs( [
			'wc_get_order' => static fn( $id ) => $self->orders[ (int) $id ] ?? null,
		] );
	}

	private function make_wallet( int $vendor_id, float $balance, float $pending = 0.0 ): array {
		return [
			'id' => $vendor_id, 'vendor_id' => $vendor_id, 'balance' => $balance,
			'balance_pending' => $pending, 'balance_reserved' => 0.0, 'currency' => 'COP',
			'is_frozen' => 0, 'total_earned' => 0.0, 'total_withdrawn' => 0.0,
		];
	}

	private function make_hold( int $id, int $vendor_id, float $amount ): object {
		return (object) [ 'id' => $id, 'vendor_id' => $vendor_id, 'amount' => $amount, 'order_id' => 100, 'status' => 'held' ];
	}

	private function make_redi_commission( int $id, float $origin_net, float $reseller_comm ): object {
		return (object) [
			'id' => $id, 'order_id' => 100, 'origin_vendor_id' => 7, 'reseller_vendor_id' => 9,
			'origin_vendor_net' => $origin_net, 'reseller_commission' => $reseller_comm, 'status' => 'paid',
		];
	}

	private function wallet_updates_for( int $vendor_id ): array {
		return array_values( array_filter(
			$this->updates,
			fn( $u ) => str_contains( (string) $u['table'], 'lt_vendor_wallets' ) && (int) ( $u['where']['id'] ?? 0 ) === $vendor_id
		) );
	}

	private function hold_updates(): array {
		return array_values( array_filter(
			$this->updates,
			fn( $u ) => str_contains( (string) $u['table'], 'lt_wallet_holds' )
		) );
	}

	// ── 1. Reversión con holds activos (estado normal) ───────────────────

	public function test_reversal_cancels_holds_for_origin_and_reseller(): void {
		$this->post_meta = [ 100 => [ '_ltms_redi_processed' => '1' ] ];
		$this->register_order( $this->make_order( 100 ) );

		$this->redi_rows = [ $this->make_redi_commission( 5, 80.0, 20.0 ) ];
		$this->holds     = [ 7 => $this->make_hold( 1, 7, 80.0 ), 9 => $this->make_hold( 2, 9, 20.0 ) ];
		$this->wallets   = [
			7 => $this->make_wallet( 7, 0.0, 80.0 ),
			9 => $this->make_wallet( 9, 0.0, 20.0 ),
		];

		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );

		// Ambas wallets: release(+net) + debit(-net) → balance 0, pending 0.
		foreach ( [ 7 => 80.0, 9 => 20.0 ] as $vid => $net ) {
			$updates = $this->wallet_updates_for( $vid );
			$this->assertGreaterThanOrEqual( 2, count( $updates ), "Vendor $vid: release + debit." );
			$last = end( $updates );
			$this->assertEqualsWithDelta( 0.0, (float) $last['data']['balance'], 0.01, "Vendor $vid queda en 0 tras cancel-hold." );
			$this->assertEqualsWithDelta( 0.0, (float) $last['data']['balance_pending'], 0.01 );
		}

		// Holds → 'cancelled'.
		$hold_updates = $this->hold_updates();
		$this->assertNotEmpty( $hold_updates, 'Los holds deben marcarse cancelled.' );
		foreach ( $hold_updates as $u ) {
			$this->assertSame( 'cancelled', $u['data']['status'] );
		}

		// Comisión → 'reversed'.
		$reversed = array_filter(
			$this->updates,
			fn( $u ) => str_contains( (string) $u['table'], 'lt_redi_commissions' ) && ( $u['data']['status'] ?? '' ) === 'reversed'
		);
		$this->assertNotEmpty( $reversed, 'La comisión ReDi debe marcarse reversed.' );
	}

	// ── 2. Reversión con saldos insuficientes (clawback) ─────────────────

	public function test_reversal_clawbacks_into_negative_when_withdrawn(): void {
		$this->post_meta = [ 100 => [ '_ltms_redi_processed' => '1' ] ];
		$this->register_order( $this->make_order( 100 ) );

		$this->redi_rows = [ $this->make_redi_commission( 6, 80.0, 20.0 ) ];
		$this->holds     = []; // sin holds: los vendors ya retiraron.
		$this->wallets   = [
			7 => $this->make_wallet( 7, 0.0 ),
			9 => $this->make_wallet( 9, 0.0 ),
		];

		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );

		// Clawback: ambos vendors en negativo (se recupera con ventas futuras).
		foreach ( [ 7 => -80.0, 9 => -20.0 ] as $vid => $expected ) {
			$updates = $this->wallet_updates_for( $vid );
			$this->assertNotEmpty( $updates, "Vendor $vid: debe haber clawback." );
			$last = end( $updates );
			$this->assertEqualsWithDelta( $expected, (float) $last['data']['balance'], 0.01, "FIN-REDI-01: vendor $vid queda en $expected (clawback post-retiro)." );
		}

		$reversed = array_filter(
			$this->updates,
			fn( $u ) => str_contains( (string) $u['table'], 'lt_redi_commissions' ) && ( $u['data']['status'] ?? '' ) === 'reversed'
		);
		$this->assertNotEmpty( $reversed );
	}

	// ── 3. Self-purchase: reseller sin comisión ──────────────────────────

	public function test_self_purchase_reverses_only_origin(): void {
		$this->post_meta = [ 100 => [ '_ltms_redi_processed' => '1' ] ];
		$this->register_order( $this->make_order( 100 ) );

		$this->redi_rows = [ $this->make_redi_commission( 8, 80.0, 0.0 ) ];
		$this->holds     = [ 7 => $this->make_hold( 1, 7, 80.0 ) ];
		$this->wallets   = [ 7 => $this->make_wallet( 7, 0.0, 80.0 ) ];

		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );

		$updates_origin = $this->wallet_updates_for( 7 );
		$this->assertNotEmpty( $updates_origin, 'Origin: cancel-hold debe ejecutarse.' );

		// Reseller 9 sin wallet updates (no hay nada que revertir).
		$this->assertEmpty( $this->wallet_updates_for( 9 ), 'Self-purchase: reseller sin débito.' );

		$reversed = array_filter(
			$this->updates,
			fn( $u ) => str_contains( (string) $u['table'], 'lt_redi_commissions' ) && ( $u['data']['status'] ?? '' ) === 'reversed'
		);
		$this->assertNotEmpty( $reversed, 'La comisión debe revertirse aunque el reseller no tenga comisión.' );
	}

	// ── 4. Fallo parcial: comisión NO se marca reversed ──────────────────

	public function test_partial_failure_keeps_commission_paid_for_retry(): void {
		$this->post_meta = [ 100 => [ '_ltms_redi_processed' => '1' ] ];
		$this->register_order( $this->make_order( 100 ) );

		$this->redi_rows = [ $this->make_redi_commission( 9, 80.0, 20.0 ) ];
		// Wallet del origin congelada → su reversión lanza → fallo parcial.
		$this->wallets = [
			7 => $this->make_wallet( 7, 0.0, 80.0 ),
			9 => $this->make_wallet( 9, 0.0, 20.0 ),
		];
		$this->holds = [ 7 => $this->make_hold( 1, 7, 80.0 ) ];
		// Congelar SOLO la wallet del origin (id 7): el mock resuelve por vendor;
		// marcar is_frozen en la fila del origin.
		$this->wallets[7]['is_frozen'] = 1;

		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );

		$reversed = array_filter(
			$this->updates,
			fn( $u ) => str_contains( (string) $u['table'], 'lt_redi_commissions' ) && ( $u['data']['status'] ?? '' ) === 'reversed'
		);
		$this->assertEmpty( $reversed, 'Fallo parcial: la comisión NO se marca reversed (retry re-intenta lo fallido).' );
	}

	public function test_cancelled_and_refunded_restore_stock_exactly_once(): void {
		$product = new class {
			public int $stock = 10;
			public int $save_count = 0;
			public function managing_stock(): bool { return true; }
			public function get_stock_quantity(): int { return $this->stock; }
			public function set_stock_quantity( int $quantity ): void { $this->stock = $quantity; }
			public function save(): bool { $this->save_count++; return true; }
		};
		$item = new class {
			public function get_product_id(): int { return 501; }
			public function get_quantity(): int { return 2; }
		};
		$order = new class( $item ) extends \WC_Order {
			public function __construct( private object $item ) {}
			public function get_id(): int { return 100; }
			public function get_order_number(): string { return '#100'; }
			public function get_currency(): string { return 'COP'; }
			public function get_items(): array { return [ $this->item ]; }
		};

		$this->post_meta = [ 100 => [ '_ltms_redi_processed' => '1' ] ];
		$this->register_order( $order );
		Functions\when( 'wc_get_product' )->justReturn( $product );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $pid, $key, $single = true ) => match( $key ) {
				'_ltms_redi_processed' => '1',
				'_ltms_redi_origin_product_id' => 501,
				default => '',
			}
		);
		$this->redi_rows = [ $this->make_redi_commission( 5, 80.0, 20.0 ) ];
		$this->holds     = [ 7 => $this->make_hold( 1, 7, 80.0 ), 9 => $this->make_hold( 2, 9, 20.0 ) ];
		$this->wallets   = [
			7 => $this->make_wallet( 7, 0.0, 80.0 ),
			9 => $this->make_wallet( 9, 0.0, 20.0 ),
		];

		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );
		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );

		$this->assertSame( 1, $product->save_count, 'cancelled + refunded solo puede restaurar stock una vez.' );
		$this->assertSame( 12, $product->stock );
		$this->assertTrue( $this->stock_restored );
	}

	public function test_stock_save_failure_rolls_back_and_allows_retry(): void {
		$product = new class {
			public int $stock = 10;
			public int $save_count = 0;
			public bool $fail_next = true;
			public function managing_stock(): bool { return true; }
			public function get_stock_quantity(): int { return $this->stock; }
			public function set_stock_quantity( int $quantity ): void { $this->stock = $quantity; }
			public function save(): bool {
				$this->save_count++;
				if ( $this->fail_next ) {
					$this->fail_next = false;
					throw new \RuntimeException( 'DB save failed' );
				}
				return true;
			}
		};
		$item = new class {
			public function get_product_id(): int { return 501; }
			public function get_quantity(): int { return 2; }
		};
		$order = new class( $item ) extends \WC_Order {
			public function __construct( private object $item ) {}
			public function get_id(): int { return 100; }
			public function get_order_number(): string { return '#100'; }
			public function get_currency(): string { return 'COP'; }
			public function get_items(): array { return [ $this->item ]; }
		};

		$this->post_meta = [ 100 => [ '_ltms_redi_processed' => '1' ] ];
		$this->register_order( $order );
		Functions\when( 'wc_get_product' )->justReturn( $product );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $pid, $key, $single = true ) => match( $key ) {
				'_ltms_redi_processed' => '1',
				'_ltms_redi_origin_product_id' => 501,
				default => '',
			}
		);

		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );
		$this->assertContains( 'ROLLBACK', $this->queries );
		$this->assertFalse( $this->stock_restored, 'Un fallo no puede consumir el marcador de restauración.' );

		// El fake no tiene motor transaccional: restaurar el estado que MySQL
		// habría revertido antes de ejecutar el retry real del listener.
		$product->stock = 10;
		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );

		$this->assertSame( 2, $product->save_count );
		$this->assertSame( 12, $product->stock );
		$this->assertTrue( $this->stock_restored );
		$this->assertContains( 'COMMIT', $this->queries );
	}

	// ── 5. Idempotencia: re-ejecución no duplica débitos ─────────────────

	public function test_idempotent_reexecution_does_not_double_debit(): void {
		$this->post_meta = [ 100 => [ '_ltms_redi_processed' => '1' ] ];
		$this->register_order( $this->make_order( 100 ) );

		$this->redi_rows = [ $this->make_redi_commission( 10, 80.0, 20.0 ) ];
		$this->holds     = []; // ya liberados.
		$this->wallets   = [
			7 => $this->make_wallet( 7, 0.0 ),
			9 => $this->make_wallet( 9, 0.0 ),
		];
		$this->existing_tx = 55; // las keys de reversión ya existen (ejecución previa).

		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );

		$tx_inserts = array_values( array_filter(
			$this->inserts,
			fn( $i ) => str_contains( (string) $i['table'], 'lt_wallet_transactions' )
		) );
		$this->assertEmpty( $tx_inserts, 'Idempotencia: la re-ejecución no crea nuevas transacciones.' );

		$reversed = array_filter(
			$this->updates,
			fn( $u ) => str_contains( (string) $u['table'], 'lt_redi_commissions' ) && ( $u['data']['status'] ?? '' ) === 'reversed'
		);
		$this->assertNotEmpty( $reversed, 'La marca reversed sí se aplica (idempotente por guard de status).' );
	}
}
