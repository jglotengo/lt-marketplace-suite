<?php
/**
 * RediIncidentComplaintTest — FIN-REDI-02 (2026-12-01, QA_REPORT §0.33)
 *
 * Cubre el ciclo complaint → freeze → resolved → unfreeze en
 * LTMS_Business_Redi_Incident y la reversión ReDi en on_order_cancelled:
 *
 * 1. run_auto_actions('complaint') cambia comisiones 'paid' → 'disputed'
 *    (antes usaba WHERE status='held' que nunca matcheaba — dead code).
 * 2. change_status('resolved') unfreeza comisiones 'disputed' → 'paid'.
 * 3. on_order_cancelled invierte tanto 'paid' como 'disputed'.
 * 4. Wallet::payout_debit escribe COLUMNA type='payout' y permite negativo.
 * 5. Wallet::debit_clawback permite saldo negativo.
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Class RediIncidentComplaintTest
 */
class RediIncidentComplaintTest extends LTMS_Unit_Test_Case {

	private object $mock_wpdb;
	public array $queries   = [];
	public array $inserts   = [];
	public array $updates   = [];
	public array $redi_rows = [];
	public array $post_meta = [];
	public array $orders    = [];
	public array $wallets   = [];
	public int $existing_tx = 0;
	private object $original_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->queries     = [];
		$this->inserts     = [];
		$this->updates     = [];
		$this->redi_rows   = [];
		$this->post_meta   = [];
		$this->orders      = [];
		$this->wallets     = [];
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
				if ( is_string( $sql ) && str_contains( $sql, 'reference' ) && str_contains( $sql, 'lt_wallet_transactions' ) ) {
					return $this->test->existing_tx;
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
				return null;
			}
			public function get_results( $sql, $o = OBJECT ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'lt_redi_commissions' ) ) {
					return $this->test->redi_rows;
				}
				return [];
			}
			public function get_col( $sql ) {
				return [];
			}
			public function insert( $t, $d, $f = null ) {
				$this->test->inserts[] = [ 'table' => $t, 'data' => $d ];
				$this->insert_id++;
				return 1;
			}
			public function update( $t, $d, $w, $f = null, $wf = null ) {
				$this->test->updates[] = [ 'table' => $t, 'data' => $d, 'where' => $w ];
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
			'wp_mail'          => static fn( ...$args ) => true,
			'get_userdata'     => static fn( $id ) => null,
			'get_option'       => static fn( $k, $d = null ) => $d,
			'get_post_meta'    => function ( $post_id, $key = '', $single = true ) use ( $self ) {
				return $self->post_meta[ (int) $post_id ][ $key ] ?? '';
			},
			'update_post_meta' => static fn( ...$args ) => true,
			'wc_get_order'     => static fn( $id ) => $self->orders[ (int) $id ] ?? null,
			'wc_get_product'   => static fn( $id ) => null,
			'wp_json_encode'   => static fn( $v ) => json_encode( $v ),
			'get_bloginfo'     => static fn( $k = '' ) => 'LTMS Test',
			'sanitize_key'     => static fn( $v ) => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) ),
			'current_time'     => static fn( $t = 'mysql', $gmt = false ) => gmdate( 'Y-m-d H:i:s' ),
			'wp_strip_all_tags' => static fn( $v ) => strip_tags( (string) $v ),
			'get_users'        => static fn( $args = [] ) => [],
			'user_can'         => static fn( ...$args ) => false,
			'wc_price'         => static fn( $a, $args = [] ) => '$' . $a,
			'wp_strip_all_tags' => static fn( $v ) => strip_tags( (string) $v ),
			'get_bloginfo'     => static fn( $k = '' ) => 'LTMS Test',
			'esc_url_raw'      => static fn( $v ) => $v,
			'esc_html__'       => static fn( $t, $d = null ) => $t,
			'esc_html_e'       => static fn( $t, $d = null ) => null,
			'_n'               => static fn( $s, $p, $n, $d = null ) => ( 1 === (int) $n ? $s : $p ),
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
			public function get_customer_id(): int {
				return 0;
			}
			public function get_meta( string $key = '', bool $single = true ): mixed {
				return '';
			}
			public function add_order_note( string $note ): int {
				return 1;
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

	private function make_disputed_commission( int $id, float $origin_net, float $reseller_comm ): object {
		return (object) [
			'id' => $id, 'order_id' => 100, 'origin_vendor_id' => 7, 'reseller_vendor_id' => 9,
			'origin_vendor_net' => $origin_net, 'reseller_commission' => $reseller_comm, 'status' => 'disputed',
		];
	}

	private function wallet_updates_for( int $vendor_id ): array {
		return array_values( array_filter(
			$this->updates,
			fn( $u ) => str_contains( (string) $u['table'], 'lt_vendor_wallets' ) && (int) ( $u['where']['id'] ?? 0 ) === $vendor_id
		) );
	}

	private function tx_inserts(): array {
		return array_values( array_filter(
			$this->inserts,
			fn( $i ) => str_contains( (string) $i['table'], 'lt_wallet_transactions' )
		) );
	}

	// ── 1. Complaint freeze: paid → disputed (FIN-REDI-02) ───────────────

	public function test_complaint_freeze_changes_paid_to_disputed(): void {
		$result = \LTMS_Business_Redi_Incident::create( [
			'order_id'         => 100,
			'origin_vendor_id' => 7,
			'type'             => 'complaint',
			'description'      => 'Test complaint',
			'created_by'       => 7,
		] );

		$this->assertTrue( $result['success'], 'La incidencia complaint debe crearse.' );

		$freeze_queries = array_filter(
			$this->queries,
			fn( $q ) => is_string( $q ) && str_contains( $q, "'disputed'" ) && str_contains( $q, 'lt_redi_commissions' )
		);
		$this->assertNotEmpty( $freeze_queries, 'El freeze debe ejecutar UPDATE en lt_redi_commissions.' );
	}

	// ── 2. Resolución: unfreeze disputed → paid ─────────────────────────

	public function test_resolve_unfreezes_disputed_commissions(): void {
		$result = \LTMS_Business_Redi_Incident::change_status( 1, 'resolved', 'Vendor inocente', 0 );

		$this->assertTrue( $result['success'], 'change_status a resolved debe funcionar.' );

		$unfreeze_queries = array_filter(
			$this->queries,
			fn( $q ) => is_string( $q ) && str_contains( $q, "'disputed'" ) && str_contains( $q, "'paid'" ) && str_contains( $q, 'lt_redi_commissions' )
		);
		$this->assertNotEmpty( $unfreeze_queries, 'El unfreeze debe cambiar disputed → paid.' );
	}

	// ── 3. Reversión on_order_cancelled incluye 'disputed' ───────────────

	public function test_order_cancelled_reverses_disputed_commissions(): void {
		$this->post_meta = [ 100 => [ '_ltms_redi_processed' => '1' ] ];
		$this->register_order( $this->make_order( 100 ) );

		$this->redi_rows = [ $this->make_disputed_commission( 11, 80.0, 20.0 ) ];
		$this->wallets   = [
			7 => $this->make_wallet( 7, 0.0 ),
			9 => $this->make_wallet( 9, 0.0 ),
		];

		\LTMS_Redi_Order_Listener::on_order_cancelled( 100 );

		$clawback_txs = array_filter(
			$this->inserts,
			fn( $i ) => str_contains( (string) $i['table'], 'lt_wallet_transactions' )
				&& str_contains( (string) wp_json_encode( $i['data'] ?? [] ), 'refund_clawback' )
		);
		$this->assertNotEmpty( $clawback_txs, 'Clawback transactions deben existir.' );
	}

	// ── 4. Wallet::payout_debit escribe type='payout' y permite negativo ──

	public function test_payout_debit_writes_payout_type_and_negative_balance(): void {
		$this->wallets = [ 7 => $this->make_wallet( 7, 20.0 ) ];

		\LTMS_Business_Wallet::payout_debit( 7, 80.0, 'Test payout debit', [ 'payout_id' => 7 ], 0, '', 'payout_debit_7' );

		$wallet_updates = $this->wallet_updates_for( 7 );
		$this->assertNotEmpty( $wallet_updates, 'payout_debit debe actualizar la wallet.' );
		$last = end( $wallet_updates );
		$this->assertEqualsWithDelta( -60.0, (float) $last['data']['balance'], 0.01, 'payout_debit permite saldo negativo.' );
		$this->assertEqualsWithDelta( 80.0, (float) $last['data']['total_withdrawn'], 0.01, 'total_withdrawn incrementa con type=payout.' );

		$txs = $this->tx_inserts();
		$this->assertNotEmpty( $txs, 'La transacción debe existir.' );
		$last_tx = end( $txs );
		$this->assertSame( 'payout', $last_tx['data']['type'], 'La COLUMNA type debe ser payout (no debit).' );
	}

	// ── 5. Wallet::debit_clawback permite saldo negativo ─────────────────

	public function test_debit_clawback_allows_negative_balance(): void {
		$this->wallets = [ 7 => $this->make_wallet( 7, 0.0 ) ];

		\LTMS_Business_Wallet::debit_clawback( 7, 80.0, 'Test clawback', [], 0, '', 'clawback_test_7' );

		$wallet_updates = $this->wallet_updates_for( 7 );
		$this->assertNotEmpty( $wallet_updates, 'debit_clawback debe actualizar la wallet.' );
		$last = end( $wallet_updates );
		$this->assertEqualsWithDelta( -80.0, (float) $last['data']['balance'], 0.01, 'debit_clawback permite saldo negativo (POST-01).' );
	}

	// ── Helpers adicionales ──────────────────────────────────────────────

}
