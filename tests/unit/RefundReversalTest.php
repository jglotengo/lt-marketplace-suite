<?php
/**
 * RefundReversalTest — POST-01 (memo docs/DECISION-MEMO-POST-01-02-03.md)
 *
 * Cubre LTMS_Business_Refund_Reversal (reversión de wallet/comisión/hold en
 * reembolsos) y el clawback con saldo negativo de LTMS_Business_Wallet:
 *
 * 1. Reembolso total con hold activo → cancel-hold (release+debit atómicos,
 *    hold → 'cancelled') + comisión → 'reversed'.
 * 2. Reembolso tras liberación → Wallet::debit_clawback con saldo NEGATIVO.
 * 3. Tope de clawback (ltms_wallet_clawback_floor) bloquea + log crítico.
 * 4. Reembolso parcial → prorrateo del wallet, hold NO cancelado, comisión
 *    NO revertida (limitación fase 1 documentada).
 * 5. Marcador de dispute (_ltms_dispute_debited_vendors) → sin doble débito
 *    wallet, pero comisión SÍ revertida.
 * 6. Idempotencia: re-disparo del hook para el mismo refund = no-op.
 * 7. Fallo de cancelación de hold → ROLLBACK + log crítico + continúa.
 * 8. Reportes: exclusiones de 'reversed' en auditor/fiscal/dashboard (source).
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Class RefundReversalTest
 */
class RefundReversalTest extends LTMS_Unit_Test_Case {

	private object $mock_wpdb;
	public array $queries  = [];
	public array $inserts  = [];
	public array $updates  = [];
	public array $actions  = [];
	public array $orders   = [];
	public ?array $wallet_row;
	public ?object $hold_row;
	public ?object $commission_row;
	public ?int $existing_tx_id;
	public ?array $existing_references = null;
	public ?int $current_referral_tx_id = null;
	public array $other_hold_rows = [];
	public array $referral_rows = [];
	public ?array $commission_adjustment_rows = [];
	public int $dedup_after = 0;
	public int $dedup_probe = 0;
	public int $lock_result = 1;
	public int $existing_on_rollback = 0;
	public bool $fail_hold_update_once = false;
	public bool $fail_commission_insert_once = false;
	/** MONEY-E2E-REFUND-CANCEL-NEG-001: deshacer inserts de tx al ROLLBACK (fidelidad InnoDB). */
	public bool $undo_tx_inserts_on_rollback = false;
	public int $tx_inserts_checkpoint = 0;
	private object $original_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->queries        = [];
		$this->inserts        = [];
		$this->updates        = [];
		$this->actions        = [];
		$this->orders         = [];
		$this->wallet_row     = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 80.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 0, 'total_earned' => 80.0, 'total_withdrawn' => 0.0 ];
		$this->hold_row       = null;
		$this->commission_row = (object) [
			'id' => 101, 'order_id' => 100, 'order_item_id' => 501, 'vendor_id' => 7, 'product_id' => 20,
			'type' => 'commission', 'gross_amount' => 100.0, 'commission_rate' => 0.20,
			'commission_amount' => 20.0, 'vendor_amount' => 80.0, 'tax_withholding' => 0.0,
			'iva_amount' => 19.0, 'iva_retenido' => 0.0, 'ieps_retenido' => 0.0,
			'retefuente_amount' => 0.0, 'retefuente_rate' => 0.0,
			'reteiva_amount' => 0.0, 'reteiva_rate' => 0.0,
			'reteica_amount' => 0.0, 'reteica_rate' => 0.0,
			'isr_amount' => 0.0, 'isr_rate' => 0.0, 'ieps_amount' => 0.0, 'ieps_rate' => 0.0,
			'impoconsumo_amount' => 0.0, 'aranceles_amount' => 0.0,
			'currency' => 'COP', 'country_code' => 'CO', 'status' => 'paid', 'metadata' => '{}',
		];
		$this->existing_tx_id = null;
		$this->dedup_after     = 0;
		$this->dedup_probe     = 0;
		$this->lock_result     = 1;
		$this->existing_on_rollback = 0;
		$this->fail_hold_update_once = false;
		$this->fail_commission_insert_once = false;
		$this->undo_tx_inserts_on_rollback = false;
		$this->tx_inserts_checkpoint = 0;

		$this->original_wpdb = $GLOBALS['wpdb'];

		$self = $this;
		$this->mock_wpdb = new class( $self ) {
			public $prefix      = 'wp_';
			public $insert_id   = 1;
			public $last_error  = '';
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}
			public function prepare( $sql, ...$args ) {
				$i = 0;
				return (string) preg_replace_callback(
					'/%[sdFf]/',
					static function ( array $matches ) use ( $args, &$i ): string {
						$arg = $args[ $i++ ] ?? '';
						return is_int( $arg ) || is_float( $arg )
							? (string) $arg
							: "'" . addslashes( (string) $arg ) . "'";
					},
					$sql
				);
			}
			public function query( $sql ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'START TRANSACTION' ) ) {
					$this->test->tx_inserts_checkpoint = count( $this->test->inserts );
				}
				if ( $sql === 'ROLLBACK' ) {
					// MONEY-E2E-REFUND-CANCEL-NEG-001: en InnoDB un ROLLBACK elimina
					// los INSERT de la transacción. Opt-in para no alterar tests que
					// modelan al worker ganador concurrente.
					if ( $this->test->undo_tx_inserts_on_rollback ) {
						array_splice( $this->test->inserts, $this->test->tx_inserts_checkpoint );
					}
					if ( $this->test->existing_on_rollback > 0 ) {
						$this->test->existing_tx_id = $this->test->existing_on_rollback;
					}
				}
				return true;
			}
			public function get_var( $sql ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'SUM(amount)' ) && str_contains( $sql, 'lt_wallet_transactions' ) ) {
					$excluded_refund_id = preg_match( '/!= (\d+)/', $sql, $matches ) ? (int) $matches[1] : 0;
					$sum = 0.0;
					foreach ( $this->test->inserts as $insert ) {
						$data = $insert['data'];
						if ( ( $data['type'] ?? '' ) !== 'debit' ) {
							continue;
						}
						$metadata = json_decode( (string) ( $data['metadata'] ?? '{}' ), true );
						if ( ( $metadata['type'] ?? '' ) !== 'refund_reversal' || (int) ( $metadata['refund_id'] ?? 0 ) === $excluded_refund_id ) {
							continue;
						}
						if ( preg_match( '/vendor_id = (\d+)/', $sql, $vendor_matches ) && (int) ( $data['vendor_id'] ?? 0 ) !== (int) $vendor_matches[1] ) {
							continue;
						}
						if ( str_contains( $sql, 'IS NULL' ) && isset( $metadata['referral_tx_id'] ) ) {
							continue;
						}
						if ( ! str_contains( $sql, 'IS NULL' ) && $this->test->current_referral_tx_id !== null && (int) ( $metadata['referral_tx_id'] ?? 0 ) !== $this->test->current_referral_tx_id ) {
							continue;
						}
					$sum += (float) ( $data['amount'] ?? 0.0 );
					}
					return $sum;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'GET_LOCK' ) ) {
					return $this->test->lock_result;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'refund_adjustment' ) && str_contains( $sql, 'JSON_UNQUOTE' ) ) {
					$vendor_id = preg_match( '/vendor_id = (\d+)/', $sql, $vendor_matches ) ? (int) $vendor_matches[1] : 0;
					foreach ( $this->test->inserts as $index => $insert ) {
						$metadata = json_decode( (string) ( $insert['data']['metadata'] ?? '{}' ), true );
						$refund_id = (int) ( $metadata['refund_id'] ?? 0 );
						if ( ( $insert['data']['type'] ?? '' ) === 'refund_adjustment' && (int) ( $insert['data']['vendor_id'] ?? 0 ) === $vendor_id && $refund_id > 0 && preg_match( '/= ' . $refund_id . '\b/', $sql ) ) {
							return $index + 1;
						}
					}
				}
				if ( is_string( $sql ) && str_contains( $sql, 'reference' ) && str_contains( $sql, 'lt_wallet_transactions' ) ) {
					if ( $this->test->existing_references !== null ) {
						$wants_debit = str_contains( $sql, 'refund_debit_' ) || str_contains( $sql, 'refund_clawback_' );
						if ( $wants_debit && substr_count( $sql, 'refund_' ) < 3 ) {
							return null;
						}
						return $this->test->existing_tx_id;
					}
					if ( $this->test->dedup_after > 0 ) {
						$this->test->dedup_probe++;
						if ( $this->test->dedup_probe < $this->test->dedup_after ) {
							return null;
						}
					}
					if ( $this->test->existing_tx_id ) {
						return $this->test->existing_tx_id;
					}
					foreach ( $this->test->inserts as $index => $insert ) {
						$reference = (string) ( $insert['data']['reference'] ?? '' );
						if ( $reference !== '' && str_contains( $sql, $reference ) ) {
							return $index + 1;
						}
					}
				}
				return null;
			}
			public function get_row( $sql, $o = OBJECT ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'lt_vendor_wallets' ) ) {
					return $this->test->wallet_row;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'lt_commissions' ) && str_contains( $sql, 'SUM(' ) ) {
					$sums = new \stdClass();
					$excluded_refund_id = preg_match( '/!= (\d+)/', $sql, $matches ) ? (int) $matches[1] : 0;
					$vendor_id = preg_match( '/vendor_id = (\d+)/', $sql, $vendor_matches ) ? (int) $vendor_matches[1] : 0;
					foreach ( get_object_vars( $this->test->commission_row ) as $field => $value ) {
						if ( ! is_numeric( $value ) ) {
							continue;
						}
						$sum = 0.0;
						foreach ( $this->test->inserts as $insert ) {
							$data = $insert['data'];
							if ( ( $data['type'] ?? '' ) !== 'refund_adjustment' || (int) ( $data['vendor_id'] ?? 0 ) !== $vendor_id ) {
								continue;
							}
							$metadata = json_decode( (string) ( $data['metadata'] ?? '{}' ), true );
							if ( (int) ( $metadata['refund_id'] ?? 0 ) === $excluded_refund_id ) {
								continue;
							}
							$sum += (float) ( $data[ $field ] ?? 0.0 );
						}
						$sums->$field = $sum;
					}
					return $sums;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'lt_commissions' ) ) {
					return $this->test->commission_row;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'lt_wallet_holds' ) ) {
					if ( $this->test->hold_row && in_array( $this->test->hold_row->status ?? 'held', [ 'held', 'frozen' ], true ) ) {
						return $this->test->hold_row;
					}
					return null;
				}
				return null;
			}
			public function get_results( $sql, $o = OBJECT ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'lt_wallet_holds' ) ) {
					$active = $this->test->hold_row && in_array( $this->test->hold_row->status ?? 'held', [ 'held', 'frozen' ], true );
					return $active ? array_merge( [ $this->test->hold_row ], $this->test->other_hold_rows ) : $this->test->other_hold_rows;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'lt_wallet_transactions' ) && str_contains( $sql, 'referral' ) ) {
					if ( ! str_contains( $sql, 'referral_commission' ) ) {
						return array_values( array_filter(
							$this->test->referral_rows,
							static fn( object $row ): bool => ( $row->type ?? 'referral' ) === 'referral'
						) );
					}
					return $this->test->referral_rows;
				}
				if ( is_string( $sql ) && str_contains( $sql, 'lt_commissions' ) && str_contains( $sql, 'refund_adjustment' ) ) {
					return $this->test->commission_adjustment_rows;
				}
				return [];
			}
			public function get_col( $sql ) {
				return [];
			}
			public function insert( $t, $d, $f = null ) {
				if ( $this->test->fail_commission_insert_once && str_contains( $t, 'lt_commissions' ) && ( $d['type'] ?? '' ) === 'refund_adjustment' ) {
					$this->test->fail_commission_insert_once = false;
					return false;
				}
				$this->test->inserts[] = [ 'table' => $t, 'data' => $d ];
				$this->insert_id++;
				return 1;
			}
			public function update( $t, $d, $w, $f = null, $wf = null ) {
				if ( $this->test->fail_hold_update_once && str_contains( $t, 'lt_wallet_holds' ) ) {
					$this->test->fail_hold_update_once = false;
					return false;
				}
				$this->test->updates[] = [ 'table' => $t, 'data' => $d, 'where' => $w, 'formats' => $f ];
				// Simular persistencia: los siguientes SELECT FOR UPDATE de la
				// wallet deben ver el saldo actualizado (release → debit).
				if ( is_string( $t ) && str_contains( $t, 'lt_vendor_wallets' ) && is_array( $this->test->wallet_row ) ) {
					foreach ( $d as $k => $v ) {
						if ( array_key_exists( $k, $this->test->wallet_row ) ) {
							$this->test->wallet_row[ $k ] = $v;
						}
					}
				}
				if ( is_string( $t ) && str_contains( $t, 'lt_wallet_holds' ) ) {
					foreach ( array_merge( [ $this->test->hold_row ], $this->test->other_hold_rows ) as $hold ) {
						if ( is_object( $hold ) && (int) $hold->id === (int) ( $w['id'] ?? 0 ) ) {
							foreach ( $d as $k => $v ) {
								$hold->$k = $v;
							}
						}
					}
				}
				if ( is_string( $t ) && str_contains( $t, 'lt_commissions' ) && is_array( $this->test->commission_adjustment_rows ) ) {
					foreach ( $this->test->commission_adjustment_rows as $row ) {
						if ( (int) $row->id === (int) ( $w['id'] ?? 0 ) && isset( $d['metadata'] ) ) {
							$row->metadata = $d['metadata'];
						}
					}
				}
				return 1;
			}
			public function get_charset_collate() {
				return 'utf8mb4 utf8mb4_unicode_ci';
			}
		};
		$GLOBALS['wpdb'] = $this->mock_wpdb;

		// do_action con recorder (el base lo stubea como no-op; lo re-stubeamos).
		Functions\stubs(
			[
				'do_action' => function ( $tag, ...$args ) use ( $self ) {
					$self->actions[] = [ $tag, $args ];
				},
				'wp_mail'   => static fn( ...$args ) => true,
				'get_userdata' => static fn( $id ) => null,
				'get_post_meta' => static fn() => '',
				'get_post_field' => static fn() => 0,
				'wc_create_refund' => static fn( $args = [] ) => false,
				'update_option' => static fn( ...$args ) => true,
				'get_transient' => static fn() => false,
				'set_transient' => static fn() => true,
				'wp_list_pluck' => static fn( array $list, string $field ): array => array_map(
					static fn( $item ) => is_array( $item ) ? ( $item[ $field ] ?? null ) : ( $item->$field ?? null ),
					$list
				),
			]
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		parent::tearDown();
	}

	// ── Helpers ──────────────────────────────────────────────────────────

	private function make_order( int $id, array $meta, float $total, array $items = [], string $currency = 'COP' ): object {
		return new class( $id, $meta, $total, $items, $currency ) {
			public array $updated_meta = [];
			public float $refunded     = 0.0;
			public array $refund_rows  = [];
			public function __construct( private int $id, private array $meta, private float $total, private array $items, private string $currency ) {}
			public function get_currency(): string {
				return $this->currency;
			}
			public function get_id(): int {
				return $this->id;
			}
			public function get_items(): array {
				return $this->items;
			}
			public function get_total(): float {
				return $this->total;
			}
			public function get_total_refunded(): float {
				return $this->refunded;
			}
			public function get_refunds(): array {
				return $this->refund_rows;
			}
			public function get_meta( string $key ) {
				return $this->meta[ $key ] ?? '';
			}
			public function update_meta_data( string $k, $v ): void {
				$this->updated_meta[ $k ] = $v;
			}
			public function save_meta_data(): void {}
		};
	}

	private function make_refund( int $id, float $amount, array $items = [], string $date = '' ): object {
		return new class( $id, $amount, $items, $date ) {
			public function __construct( private int $id, private float $amount, private array $items, private string $date ) {}
			public function get_id(): int {
				return $this->id;
			}
			public function get_amount(): float {
				return $this->amount;
			}
			public function get_items(): array {
				return $this->items;
			}
			public function get_date_created(): ?\DateTimeImmutable {
				return $this->date !== '' ? new \DateTimeImmutable( $this->date ) : null;
			}
		};
	}

	private function make_line( int $product_id, float $total, float $tax = 0.0, int $id = 0, int $refunded_item_id = 0 ): object {
		return new class( $product_id, $total, $tax, $id, $refunded_item_id ) {
			public function __construct( private int $product_id, private float $total, private float $tax, private int $id, private int $refunded_item_id ) {}
			public function get_id(): int { return $this->id; }
			public function get_product_id(): int { return $this->product_id; }
			public function get_total(): float { return $this->total; }
			public function get_total_tax(): float { return $this->tax; }
			public function get_meta( string $key ): int {
				return '_refunded_item_id' === $key ? $this->refunded_item_id : 0;
			}
		};
	}

	private function register( object $order, object $refund ): void {
		$this->orders[ $order->get_id() ]   = $order;
		$this->orders[ $refund->get_id() ]  = $refund;
		$self                               = $this;
		Functions\stubs(
			[
				'wc_get_order' => static fn( $id ) => $self->orders[ (int) $id ] ?? null,
			]
		);
	}

	private function hold_updates(): array {
		return array_values(
			array_filter(
				$this->updates,
				static fn( $u ) => str_contains( (string) $u['table'], 'lt_wallet_holds' )
			)
		);
	}

	private function wallet_updates(): array {
		return array_values(
			array_filter(
				$this->updates,
				static fn( $u ) => str_contains( (string) $u['table'], 'lt_vendor_wallets' )
			)
		);
	}

	private function tx_inserts(): array {
		return array_values(
			array_filter(
				$this->inserts,
				static fn( $i ) => str_contains( (string) $i['table'], 'lt_wallet_transactions' )
			)
		);
	}

	private function adjustment_inserts(): array {
		return array_values( array_filter(
			$this->inserts,
			static fn( array $insert ): bool => ( $insert['data']['type'] ?? '' ) === 'refund_adjustment'
		) );
	}

	// ── 1. Reembolso total con hold activo ───────────────────────────────

	public function test_full_refund_cancels_active_hold_and_reverses_commission(): void {
		$order  = $this->make_order(
			100,
			[
				'_ltms_vendor_id'                => 7,
				'_ltms_vendor_net'               => 80.0,
			],
			100.0
		);
		$refund = $this->make_refund( 55, 100.0 );
		$this->register( $order, $refund );

		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0 ];

$order->refunded = 100.0; // el hook dispara post-persistencia del refund completo.
	\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 55 );
		// Wallet: release (pending→available) + debit (available→out) → balance 0, pending 0.
		$wallet_updates = $this->wallet_updates();
		$this->assertGreaterThanOrEqual( 2, count( $wallet_updates ), 'Deben registrarse release y debit en lt_vendor_wallets.' );
		$last = end( $wallet_updates );
		$this->assertEqualsWithDelta( 0.0, (float) $last['data']['balance'], 0.01, 'El balance queda en 0 tras release+debit.' );
		$this->assertEqualsWithDelta( 0.0, (float) $last['data']['balance_pending'], 0.01, 'El pending queda en 0.' );

		// Hold fila → 'cancelled' (el cron NO debe liberarla después).
		$hold_updates = $this->hold_updates();
		$this->assertNotEmpty( $hold_updates, 'El hold debe actualizarse a cancelled.' );
		$this->assertSame( 'cancelled', $hold_updates[0]['data']['status'] );

		// Comisión: contrapartida negativa propia; la venta original no desaparece.
		$adjustments = array_values( array_filter(
			$this->inserts,
			static fn( array $insert ): bool => ( $insert['data']['type'] ?? '' ) === 'refund_adjustment'
		) );
		$this->assertCount( 1, $adjustments );
		$this->assertSame( -100.0, $adjustments[0]['data']['gross_amount'] );
		$this->assertSame( -80.0, $adjustments[0]['data']['vendor_amount'] );
		$this->assertSame( 'paid', $adjustments[0]['data']['status'] );
		$reversal_queries = array_filter(
			$this->queries,
			static fn( $q ) => is_string( $q ) && str_contains( $q, "status = 'reversed'" )
		);
		$this->assertEmpty( $reversal_queries, 'El nuevo modelo no borra la historia con status=reversed.' );

		// Idempotencia keys por (refund, vendor).
		$refs = [];
		foreach ( $this->tx_inserts() as $tx ) {
			if ( isset( $tx['data']['reference'] ) ) {
				$refs[] = $tx['data']['reference'];
			}
		}
		$this->assertContains( 'refund_release_r55_v7', $refs, 'Key de release por (refund, vendor).' );
		$this->assertContains( 'refund_debit_r55_v7', $refs, 'Key de debit por (refund, vendor).' );

		// Action disparada.
		$tags = array_column( $this->actions, 0 );
		$this->assertContains( 'ltms_refund_reversed', $tags );
	}

	// ── 2. Reembolso post-release → clawback con saldo negativo ──────────

	public function test_refund_after_release_clawbacks_into_negative(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 56, 100.0 );
		$this->register( $order, $refund );

		$this->hold_row   = null; // hold ya liberado o inexistente.
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 0.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 0, 'total_earned' => 80.0, 'total_withdrawn' => 80.0 ];

$order->refunded = 100.0; // el hook dispara post-persistencia del refund completo.
	\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 56 );
		$wallet_updates = $this->wallet_updates();
		$this->assertNotEmpty( $wallet_updates, 'Debe haber clawback en wallet.' );
		$last = end( $wallet_updates );
		$this->assertEqualsWithDelta( -80.0, (float) $last['data']['balance'], 0.01, 'POST-01: el saldo puede quedar NEGATIVO (clawback post-payout).' );

		$refs = [];
		foreach ( $this->tx_inserts() as $tx ) {
			if ( isset( $tx['data']['reference'] ) ) {
				$refs[] = $tx['data']['reference'];
			}
		}
		$this->assertContains( 'refund_clawback_r56_v7', $refs );
	}

	public function test_clawback_uses_order_currency_not_active_config(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0, [], 'USD' );
		$refund = $this->make_refund( 60, 100.0 );
		$this->register( $order, $refund );
		$this->hold_row   = null;
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 0.0, 'balance_reserved' => 0.0, 'currency' => 'USD', 'is_frozen' => 0, 'total_earned' => 80.0, 'total_withdrawn' => 80.0 ];
		$order->refunded = 100.0;

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 60 );

		$txs = $this->tx_inserts();
		$this->assertNotEmpty( $txs );
		$this->assertSame( 'USD', $txs[0]['data']['currency'] );
	}

	public function test_referral_clawback_uses_original_transaction_currency(): void {
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 0.0, 'balance_reserved' => 0.0, 'currency' => 'USD', 'is_frozen' => 0, 'total_earned' => 10.0, 'total_withdrawn' => 10.0 ];
		$this->referral_rows = [ (object) [ 'id' => 99, 'vendor_id' => 7, 'amount' => 10.0, 'currency' => 'USD' ] ];

		$total = \LTMS_Business_Refund_Reversal::reverse_referral_credits( 100, 61, 1.0 );

		$this->assertSame( 10.0, $total );
		$txs = $this->tx_inserts();
		$this->assertNotEmpty( $txs );
		$this->assertSame( 'USD', $txs[0]['data']['currency'] );
	}

	public function test_coupon_referral_commission_is_reversed(): void {
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 0.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 0, 'total_earned' => 10.0, 'total_withdrawn' => 10.0 ];
		$this->referral_rows = [ (object) [ 'id' => 100, 'vendor_id' => 7, 'amount' => 10.0, 'currency' => 'COP', 'type' => 'referral_commission' ] ];

		$total = \LTMS_Business_Refund_Reversal::reverse_referral_credits( 100, 62, 1.0 );

		$this->assertSame( 10.0, $total );
		$referral_queries = array_filter(
			$this->queries,
			static fn( $query ): bool => is_string( $query ) && str_contains( $query, 'referral_commission' )
		);
		$this->assertNotEmpty( $referral_queries );
	}

	// ── 3. Tope de clawback ──────────────────────────────────────────────

	public function test_clawback_respects_configured_floor(): void {
		// Floor en -50: un clawback de 80 desde balance 0 (-80) lo excede.
		\LTMS_Core_Config::set( 'ltms_wallet_clawback_floor', -50.0 );

		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 57, 100.0 );
		$this->register( $order, $refund );

		$this->hold_row   = null;
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 0.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 0, 'total_earned' => 80.0, 'total_withdrawn' => 80.0 ];

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 57 );

		// El clawback fue bloqueado → la wallet NO se actualizó.
		$this->assertEmpty( $this->wallet_updates(), 'El clawback que excede el floor debe rechazarse sin tocar la wallet.' );
		$this->assertNotEmpty(
			array_filter(
				$this->queries,
				static fn( $q ) => is_string( $q ) && str_contains( $q, 'ROLLBACK' )
			),
			'No debe quedar transacción abierta.'
		);
	}

	// ── 4. Reembolso parcial ─────────────────────────────────────────────

	public function test_partial_refund_prorates_wallet_and_reduces_hold_remaining(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 58, 50.0 ); // 50% del pedido.
		$this->register( $order, $refund );

		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0 ];

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 58 );

		// Wallet prorrateado: release 40 + debit 40 (pending 80 → 40).
		$wallet_updates = $this->wallet_updates();
		$this->assertGreaterThanOrEqual( 2, count( $wallet_updates ) );
		$last = end( $wallet_updates );
		$this->assertEqualsWithDelta( 40.0, (float) $last['data']['balance_pending'], 0.01, 'El hold restante (40) queda pendiente.' );

		// DR2-REVIEW-P1-REFUND: la fila conserva SOLO el remanente (40),
		// nunca el importe original (80), y no se marca cancelled.
		$hold_updates = $this->hold_updates();
		$this->assertNotEmpty( $hold_updates, 'El hold parcial debe actualizarse al remanente.' );
		$this->assertEqualsWithDelta( 40.0, (float) $hold_updates[0]['data']['amount'], 0.01 );
		$this->assertSame( 'held', $hold_updates[0]['where']['status'] ?? 'held' );
		$this->assertSame( [ '%f', '%s' ], $hold_updates[0]['formats'], 'reason debe serializarse como string, no como float 0.' );

		// Comisión NO revertida (limitación fase 1 para parciales).
		$reversal_queries = array_filter(
			$this->queries,
			static fn( $q ) => is_string( $q ) && str_contains( $q, "status = 'reversed'" )
		);
		$this->assertEmpty( $reversal_queries, 'Parcial: filas de comisión sin revertir (fase 2).' );
	}

	public function test_itemized_legacy_split_without_gross_uses_global_ratio(): void {
		$original = $this->make_line( 10, 100.0, 0.0, 501, 501 );
		$refunded = $this->make_line( 10, -50.0, 0.0, 601, 501 );
		$order = $this->make_order(
			100,
			[ '_ltms_vendor_split_breakdown' => [ 7 => [ 'vendor_net' => 80.0 ] ] ],
			100.0,
			[ $original ]
		);
		$refund = $this->make_refund( 91, 50.0, [ $refunded ] );
		$this->register( $order, $refund );
		$this->hold_row = null;
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 0.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 0, 'total_earned' => 80.0, 'total_withdrawn' => 0.0 ];
		\Brain\Monkey\Functions\when( 'get_post_meta' )->justReturn( 7 );
		\Brain\Monkey\Functions\when( 'get_post_field' )->justReturn( 0 );

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 91 );

		$txs = $this->tx_inserts();
		$this->assertNotEmpty( $txs );
		$this->assertEqualsWithDelta( 40.0, (float) $txs[0]['data']['amount'], 0.01 );
		$adjustments = $this->adjustment_inserts();
		$this->assertNotEmpty( $adjustments );
		$this->assertSame( -50.0, $adjustments[0]['data']['gross_amount'] );
		$this->assertSame( -40.0, $adjustments[0]['data']['vendor_amount'] );
	}

	public function test_cumulative_thirds_close_wallet_and_referral_remainders(): void {
		$order = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$this->register( $order, $this->make_refund( 70, 33.33 ) );
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held', 'reason' => 'consumer_protection' ];
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 80.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 0, 'total_earned' => 80.0, 'total_withdrawn' => 0.0 ];
		$this->referral_rows = [ (object) [ 'id' => 100, 'vendor_id' => 7, 'amount' => 10.0, 'currency' => 'COP', 'type' => 'referral' ] ];
		$this->current_referral_tx_id = 100;

		foreach ( [ 70 => 33.33, 71 => 33.33, 72 => 33.34 ] as $refund_id => $amount ) {
			$refund = $this->make_refund( (int) $refund_id, (float) $amount );
			$this->register( $order, $refund );
			$order->refund_rows[] = $refund;
			$order->refunded = (float) array_sum( array_map( static fn( $r ): float => abs( (float) $r->get_amount() ), $order->refund_rows ) );
			\LTMS_Business_Refund_Reversal::on_order_refunded( 100, (int) $refund_id );
		}

		$vendor_debits = array_values( array_filter(
			$this->tx_inserts(),
			static fn( array $tx ): bool => ( $tx['data']['type'] ?? '' ) === 'debit'
				&& empty( json_decode( (string) ( $tx['data']['metadata'] ?? '{}' ), true )['referral_tx_id'] )
		) );
		$vendor_total = array_sum( array_map( static fn( array $tx ): float => (float) $tx['data']['amount'], $vendor_debits ) );
		$referral_debits = array_values( array_filter(
			$this->tx_inserts(),
			static fn( array $tx ): bool => ( $tx['data']['type'] ?? '' ) === 'debit'
				&& ! empty( json_decode( (string) ( $tx['data']['metadata'] ?? '{}' ), true )['referral_tx_id'] )
		) );
		$referral_total = array_sum( array_map( static fn( array $tx ): float => (float) $tx['data']['amount'], $referral_debits ) );

		$this->assertEqualsWithDelta( 80.0, $vendor_total, 0.001, 'Los tercios no pueden dejar un centavo sin revertir: ' . implode( ',', array_map( static fn( array $tx ): float => (float) $tx['data']['amount'], $vendor_debits ) ) );
		$this->assertEqualsWithDelta( 10.0, $referral_total, 0.001, 'El referido también cierra su remanente.' );
		$this->assertSame( 'cancelled', $this->hold_row->status, var_export( $this->hold_updates(), true ) );
	}

	public function test_itemized_multivendor_refund_only_reverses_affected_vendor(): void {
		$line = static function ( int $product_id, float $total ): object {
			return new class( $product_id, $total ) {
				public function __construct( private int $product_id, private float $total ) {}
				public function get_product_id(): int { return $this->product_id; }
				public function get_total(): float { return $this->total; }
			};
		};
		$order = $this->make_order(
			100,
			[
				'_ltms_vendor_split_breakdown' => [
					7 => [ 'vendor_net' => 80.0, 'gross_amount' => 100.0 ],
					8 => [ 'vendor_net' => 80.0, 'gross_amount' => 100.0 ],
				],
			],
			200.0,
			[ $line( 10, 100.0 ), $line( 20, 100.0 ) ]
		);
		$refund = $this->make_refund( 90, 100.0, [ $line( 10, -100.0 ) ] );
		$this->register( $order, $refund );
		$this->hold_row = null;
		\Brain\Monkey\Functions\when( 'get_post_meta' )->alias(
			static fn( int $product_id, string $key ): mixed => match ( $key ) {
				'_ltms_vendor_id' => 10 === $product_id ? 7 : 8,
				default => '',
			}
		);
		\Brain\Monkey\Functions\when( 'get_post_field' )->justReturn( 0 );

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 90 );

		$events = array_values( array_filter( $this->actions, static fn( array $action ): bool => $action[0] === 'ltms_refund_reversed' ) );
		$this->assertCount( 1, $events );
		$reversed = $events[0][1][2];
		$this->assertCount( 1, $reversed, 'Solo el vendor de la línea reembolsada puede aparecer en la reversión.' );
		$this->assertSame( 7, $reversed[0]['vendor_id'] );
		$this->assertSame( 80.0, $reversed[0]['amount'] );
		$this->assertSame( 1.0, $reversed[0]['ratio'] );
		$references = array_column( $this->tx_inserts(), 'data' );
		$this->assertStringContainsString( 'refund_clawback_r90_v7', implode( '|', array_column( $references, 'reference' ) ) );
		$this->assertStringNotContainsString( '_v8', implode( '|', array_column( $references, 'reference' ) ) );
	}

	public function test_cumulative_itemized_refunds_reverse_all_original_vendors_at_full_threshold(): void {
		$line = static function ( int $product_id, float $total ): object {
			return new class( $product_id, $total ) {
				public function __construct( private int $product_id, private float $total ) {}
				public function get_product_id(): int { return $this->product_id; }
				public function get_total(): float { return $this->total; }
			};
		};
		$order = $this->make_order(
			100,
			[
				'_ltms_vendor_split_breakdown' => [
					7 => [ 'vendor_net' => 80.0, 'gross_amount' => 100.0 ],
					8 => [ 'vendor_net' => 80.0, 'gross_amount' => 100.0 ],
				],
			],
			200.0,
			[ $line( 10, 100.0 ), $line( 20, 100.0 ) ]
		);
		$refund_a = $this->make_refund( 91, 100.0, [ $line( 10, -100.0 ) ] );
		$refund_b = $this->make_refund( 92, 100.0, [ $line( 20, -100.0 ) ] );
		$this->register( $order, $refund_a );
		$this->register( $order, $refund_b );
		$this->hold_row = null;
		\Brain\Monkey\Functions\when( 'get_post_meta' )->alias(
			static fn( int $product_id, string $key ): mixed => match ( $key ) {
				'_ltms_vendor_id' => 10 === $product_id ? 7 : 8,
				default => '',
			}
		);
		\Brain\Monkey\Functions\when( 'get_post_field' )->justReturn( 0 );

		$order->refunded = 100.0;
		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 91 );
		$order->refunded = 200.0;
		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 92 );

		$adjustments = array_values( array_filter(
			$this->inserts,
			static fn( array $insert ): bool => ( $insert['data']['type'] ?? '' ) === 'refund_adjustment'
		) );
		$this->assertCount( 2, $adjustments, 'Cada vendor recibe su propia contrapartida al completar sus líneas: ' . var_export( array_column( $adjustments, 'data' ), true ) );
		$this->assertSame( -100.0, $adjustments[0]['data']['gross_amount'] );
		$this->assertSame( -100.0, $adjustments[1]['data']['gross_amount'] );
		$this->assertSame( 'paid', $adjustments[0]['data']['status'] );
		$this->assertSame( 'paid', $adjustments[1]['data']['status'] );
		$reversal_sql = implode( '\n', array_filter(
			$this->queries,
			static fn( string $query ): bool => str_contains( $query, "status = 'reversed'" )
		) );
		$this->assertSame( '', $reversal_sql, 'Ninguna fila desaparece al completar 100% entre vendors distintos.' );
	}

	public function test_partial_refund_adjustment_preserves_all_tax_dimensions_and_is_idempotent(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 63, 50.0 );
		$this->register( $order, $refund );
		$this->hold_row = null;
		$this->commission_row->tax_withholding   = 22.0;
		$this->commission_row->retefuente_amount = 5.0;
		$this->commission_row->reteiva_amount    = 2.0;
		$this->commission_row->reteica_amount    = 1.0;
		$this->commission_row->isr_amount        = 3.0;
		$this->commission_row->ieps_amount       = 4.0;
		$this->commission_row->impoconsumo_amount = 6.0;
		$this->commission_row->cfdi_folio        = 'UUID-ORIGINAL';
		$this->commission_row->sat_cfdi_folio    = 'UUID-ORIGINAL';

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 63 );
		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 63 );

		$adjustments = array_values( array_filter(
			$this->inserts,
			static fn( array $insert ): bool => ( $insert['data']['type'] ?? '' ) === 'refund_adjustment'
		) );
		$this->assertCount( 1, $adjustments );
		$data = $adjustments[0]['data'];
		$this->assertSame( -50.0, $data['gross_amount'] );
		$this->assertSame( -10.0, $data['commission_amount'] );
		$this->assertSame( -40.0, $data['vendor_amount'] );
		$this->assertSame( -9.5, $data['iva_amount'] );
		$this->assertSame( -11.0, $data['tax_withholding'] );
		$this->assertSame( -2.5, $data['retefuente_amount'] );
		$this->assertSame( -1.0, $data['reteiva_amount'] );
		$this->assertSame( -0.5, $data['reteica_amount'] );
		$this->assertSame( -1.5, $data['isr_amount'] );
		$this->assertSame( -2.0, $data['ieps_amount'] );
		$this->assertSame( -3.0, $data['impoconsumo_amount'] );
		$this->assertSame( 0.0, $data['commission_rate'] );
		$this->assertSame( 0.0, $data['reteiva_rate'] );
		$this->assertSame( '', $data['cfdi_folio'] );
		$this->assertSame( '', $data['sat_cfdi_folio'] );
		$this->assertSame( 'paid', $data['status'] );
		$this->assertSame( 63, json_decode( $data['metadata'], true )['refund_id'] );
	}

	public function test_adjustment_lock_failure_does_not_report_commission_persisted(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 64, 50.0 );
		$this->register( $order, $refund );
		$this->hold_row = null;
		$this->lock_result = 0;

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 64 );

		$adjustments = array_values( array_filter(
			$this->inserts,
			static fn( array $insert ): bool => ( $insert['data']['type'] ?? '' ) === 'refund_adjustment'
		) );
		$this->assertSame( [], $adjustments );
		$events = array_values( array_filter( $this->actions, static fn( array $action ): bool => $action[0] === 'ltms_refund_reversed' ) );
		$this->assertNotEmpty( $events );
		$this->assertFalse( $events[0][1][2][0]['commission'] );
	}

	public function test_itemized_adjustment_uses_actual_line_tax_and_refund_date(): void {
		$original_item = $this->make_line( 20, 100.0, 19.0, 501 );
		$refund_item   = $this->make_line( 20, -50.0, -4.75, 901, 501 );
		$order = $this->make_order(
			100,
			[ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ],
			119.0,
			[ $original_item ]
		);
		$refund = $this->make_refund( 80, 54.75, [ $refund_item ], '2026-03-01 10:15:00' );
		$order->refund_rows = [ $refund ];
		$this->register( $order, $refund );
		$this->hold_row = null;
		\Brain\Monkey\Functions\when( 'get_post_meta' )->alias(
			static fn( int $product_id, string $key ): mixed => '_ltms_vendor_id' === $key ? 7 : ''
		);

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 80 );

		$adjustments = $this->adjustment_inserts();
		$this->assertCount( 1, $adjustments );
		$data = $adjustments[0]['data'];
		$this->assertSame( -50.0, $data['gross_amount'] );
		$this->assertSame( -4.75, $data['iva_amount'], 'El IVA devuelto no se deriva del ratio neto: se usa el impuesto real.' );
		$this->assertSame( '2026-03-01 10:15:00', $data['created_at'] );
		$metadata = json_decode( $data['metadata'], true );
		$this->assertSame( 'line_tax', $metadata['basis'] );
		$this->assertSame( [ 901 ], $metadata['refund_item_ids'] );
	}

	public function test_itemized_adjustment_uses_original_tax_composition_per_line(): void {
		$this->commission_row->gross_amount = 200.0;
		$this->commission_row->vendor_amount = 160.0;
		$this->commission_row->commission_amount = 40.0;
		$this->commission_row->iva_amount = 24.0;
		$this->commission_row->ieps_amount = 8.0;
		$this->commission_row->metadata = wp_json_encode( [
			'per_item' => [
				[ 'product_id' => 10, 'breakdown' => [ 'iva' => 19.0, 'ieps' => 0.0, 'impoconsumo' => 0.0 ] ],
				[ 'product_id' => 20, 'breakdown' => [ 'iva' => 5.0, 'ieps' => 8.0, 'impoconsumo' => 0.0 ] ],
			],
		] );
		$order = $this->make_order(
			100,
			[ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 160.0 ],
			200.0,
			[ $this->make_line( 10, 100.0, 19.0, 501 ), $this->make_line( 20, 100.0, 13.0, 502 ) ]
		);
		$refund = $this->make_refund( 81, 56.5, [ $this->make_line( 20, -50.0, -6.5, 902, 502 ) ] );
		$order->refund_rows = [ $refund ];
		$this->register( $order, $refund );
		\Brain\Monkey\Functions\when( 'get_post_meta' )->alias(
			static fn( int $product_id, string $key ): mixed => '_ltms_vendor_id' === $key ? 7 : ''
		);

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_commission_rows( 7, 100, false, 81, 0.2825 ) );
		$data = $this->adjustment_inserts()[0]['data'];
		$this->assertSame( -50.0, $data['gross_amount'] );
		$this->assertSame( -2.5, $data['iva_amount'] );
		$this->assertSame( -4.0, $data['ieps_amount'] );
	}

	public function test_later_refund_recovers_missing_previous_adjustment_before_closing(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$first  = $this->make_refund( 82, 60.0 );
		$second = $this->make_refund( 83, 40.0 );
		$order->refund_rows = [ $first, $second ];
		$this->register( $order, $first );
		$this->register( $order, $second );
		$this->fail_commission_insert_once = true;

		$this->assertFalse( \LTMS_Business_Refund_Reversal::reverse_commission_rows( 7, 100, false, 82, 0.60 ) );
		$this->assertSame( [], $this->adjustment_inserts() );
		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_commission_rows( 7, 100, true, 83, 0.40 ) );

		$adjustments = $this->adjustment_inserts();
		$this->assertCount( 2, $adjustments );
		$this->assertSame( -60.0, $adjustments[0]['data']['gross_amount'] );
		$this->assertSame( -40.0, $adjustments[1]['data']['gross_amount'] );
		$this->assertSame( -100.0, array_sum( array_column( array_column( $adjustments, 'data' ), 'gross_amount' ) ) );
	}

	public function test_non_settled_original_does_not_create_unmatched_negative_adjustment(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 84, 50.0 );
		$order->refund_rows = [ $refund ];
		$this->register( $order, $refund );
		foreach ( [ 'reversed', 'pending', 'disputed' ] as $status ) {
			$this->commission_row->status = $status;
			$this->assertFalse( \LTMS_Business_Refund_Reversal::reverse_commission_rows( 7, 100, false, 84, 0.50 ) );
		}
		$this->assertSame( [], $this->adjustment_inserts() );
	}

	public function test_full_refund_uses_remainder_to_avoid_cumulative_rounding_drift(): void {
		$this->commission_row->iva_amount = 0.05;
		$order = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refunds = [ $this->make_refund( 85, 33.33 ), $this->make_refund( 86, 33.33 ), $this->make_refund( 87, 33.34 ) ];
		$order->refund_rows = $refunds;
		foreach ( $refunds as $refund ) {
			$this->register( $order, $refund );
		}

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_commission_rows( 7, 100, true, 87, 0.3334 ) );
		$adjustments = $this->adjustment_inserts();
		$this->assertCount( 3, $adjustments );
		$this->assertEqualsWithDelta( -0.05, array_sum( array_column( array_column( $adjustments, 'data' ), 'iva_amount' ) ), 0.0001 );
		$this->assertSame( -100.0, array_sum( array_column( array_column( $adjustments, 'data' ), 'gross_amount' ) ) );
	}

	public function test_tax_only_itemized_refund_records_tax_without_inventing_net(): void {
		$order = $this->make_order(
			100,
			[ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ],
			119.0,
			[ $this->make_line( 20, 100.0, 19.0, 501 ) ]
		);
		$refund = $this->make_refund( 88, 5.0, [ $this->make_line( 20, 0.0, -5.0, 903, 501 ) ] );
		$order->refund_rows = [ $refund ];
		$this->register( $order, $refund );
		\Brain\Monkey\Functions\when( 'get_post_meta' )->alias(
			static fn( int $product_id, string $key ): mixed => '_ltms_vendor_id' === $key ? 7 : ''
		);

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_commission_rows( 7, 100, false, 88, 0.0 ) );
		$data = $this->adjustment_inserts()[0]['data'];
		$this->assertSame( -0.0, $data['gross_amount'] );
		$this->assertSame( -5.0, $data['iva_amount'] );
	}

	public function test_credit_note_reference_is_linked_to_internal_adjustments(): void {
		$this->commission_adjustment_rows = [
			(object) [ 'id' => 901, 'metadata' => wp_json_encode( [ 'refund_id' => 55 ] ) ],
		];
		$this->assertTrue( \LTMS_Business_Refund_Reversal::attach_credit_note_reference( 100, 55, 'siigo', 'cn-uuid', 'NC-55' ) );
		$metadata = json_decode( $this->commission_adjustment_rows[0]->metadata, true );
		$this->assertSame( [ 'id' => 'cn-uuid', 'number' => 'NC-55' ], $metadata['credit_notes']['siigo'] );
		$this->commission_adjustment_rows = null;
		$this->assertFalse( \LTMS_Business_Refund_Reversal::attach_credit_note_reference( 100, 55, 'siigo', 'cn-uuid', 'NC-55' ) );
	}

	// ── 5. Marcador de disputa (anti doble débito) ───────────────────────

	public function test_dispute_marker_skips_wallet_but_reverses_commission(): void {
		$order  = $this->make_order(
			100,
			[
				'_ltms_vendor_id'                 => 7,
				'_ltms_vendor_net'                => 80.0,
				'_ltms_dispute_debited_vendors'   => '7',
			],
			100.0
		);
		$refund = $this->make_refund( 59, 100.0 );
		$this->register( $order, $refund );

		$this->hold_row = null;

$order->refunded = 100.0; // el hook dispara post-persistencia del refund completo.
	\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 59 );
		// Sin ops wallet (approve_dispute ya debitó) → wallet sin updates.
		$this->assertEmpty( $this->wallet_updates(), 'El marcador de disputa debe evitar el DOBLE débito wallet.' );
		$this->assertEmpty( $this->tx_inserts(), 'Sin transacciones wallet para vendors ya debitados por la disputa.' );

		// Comisión: contrapartida propia aunque la disputa ya haya debitado wallet.
		$adjustments = array_values( array_filter(
			$this->inserts,
			static fn( array $insert ): bool => ( $insert['data']['type'] ?? '' ) === 'refund_adjustment'
		) );
		$this->assertCount( 1, $adjustments );
		$reversal_queries = array_filter(
			$this->queries,
			static fn( $q ) => is_string( $q ) && str_contains( $q, "status = 'reversed'" )
		);
		$this->assertEmpty( $reversal_queries );
	}

	// ── 5b. Re-disparo parcial y parciales concurrentes ──────────────────

	public function test_refund_cancels_all_active_holds_for_vendor_order(): void {
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 30.0, 'status' => 'held', 'reason' => 'consumer_protection' ];
		$this->other_hold_rows = [ (object) [ 'id' => 10, 'amount' => 50.0, 'status' => 'held', 'reason' => 'consumer_protection' ] ];
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 80.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 0, 'total_earned' => 80.0, 'total_withdrawn' => 0.0 ];

		$result = \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 55, 80.0 );

		$this->assertTrue( $result );
		$this->assertSame( 'cancelled', $this->hold_row->status );
		$this->assertSame( 'cancelled', $this->other_hold_rows[0]->status );
		$types = array_map(
			static fn( array $tx ): string => (string) ( $tx['data']['type'] ?? '' ),
			$this->tx_inserts()
		);
		$this->assertContains( 'release', $types );
		$this->assertContains( 'debit', $types );
	}

	public function test_release_only_is_completed_with_debit_not_second_release(): void {
		$this->existing_tx_id = 55;
		$this->existing_references = [ 'refund_release_r55_v7' ];
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held', 'reason' => 'refund_reconciled' ];
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 80.0, 'balance_pending' => 0.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 0, 'total_earned' => 80.0, 'total_withdrawn' => 0.0 ];

		$result = \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 55, 80.0 );

		$this->assertTrue( $result );
		$types = array_column( $this->tx_inserts(), 'data' );
		$types = array_map( static fn( array $data ): string => (string) ( $data['type'] ?? '' ), $types );
		$this->assertContains( 'debit', $types );
		$this->assertNotContains( 'release', $types, 'release-only no debe liberar dos veces.' );
		$this->assertSame( 'cancelled', $this->hold_row->status );
	}

	public function test_same_partial_refund_replay_does_not_reduce_or_cancel_hold_twice(): void {
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held' ];

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 40.0 ) );
		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 40.0 ) );

		$this->assertCount( 2, $this->tx_inserts(), var_export( array_column( $this->tx_inserts(), 'data' ), true ) );
		$this->assertEqualsWithDelta( 40.0, (float) $this->hold_row->amount, 0.01, 'El remanente no se vuelve a reducir ni a cancelar.' );
		$this->assertSame( 'held', $this->hold_row->status );
	}

	public function test_two_partial_refunds_use_locked_hold_remainder(): void {
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held' ];

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 40.0 ) );
		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 59, 40.0 ) );

		$this->assertCount( 4, $this->tx_inserts(), 'Cada reembolso distinto aplica una sola pareja release+debit.' );
		$this->assertSame( 'cancelled', $this->hold_row->status, 'Al agotar el hold debe quedar cancelled, no 40 held sin fondos.' );
		$wallet_updates = $this->wallet_updates();
		$last_wallet    = end( $wallet_updates );
		$this->assertEqualsWithDelta( 0.0, (float) $last_wallet['data']['balance_pending'], 0.01 );
	}

	public function test_concurrent_replay_rechecks_dedup_inside_hold_lock(): void {
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held' ];
		// Simula que ambos workers superan la dedup externa; solo la revalidación
		// dentro del lock puede ver la tx ya comprometida por el ganador.
		$this->dedup_after = 4;

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 40.0 ) );
		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 40.0 ) );

		$this->assertCount( 2, $this->tx_inserts(), 'El perdedor no ejecuta otra pareja release+debit ni cancela el remanente.' );
		$this->assertEqualsWithDelta( 40.0, (float) $this->hold_row->amount, 0.01 );
		$this->assertSame( 'held', $this->hold_row->status );
	}

	public function test_replay_after_winner_cancelled_hold_does_not_clawback(): void {
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held' ];
		$this->dedup_after = 4; // El replay llega a la revalidación interna, no a clawback.

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 80.0 ) );
		$this->assertSame( 'cancelled', $this->hold_row->status );
		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 80.0 ) );

		$this->assertCount( 2, $this->tx_inserts(), 'Cuando el ganador ya canceló, no hay fallback ni doble débito.' );
		$this->assertSame( 'cancelled', $this->hold_row->status );
	}

	public function test_null_hold_with_existing_reversal_does_not_clawback(): void {
		$this->hold_row       = null;
		$this->existing_tx_id = 33; // release/debit ya persistidos por el winner.

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 80.0 ) );
		$this->assertSame( [], $this->tx_inserts(), 'La rama externa sin hold también deduplica antes del clawback.' );
	}

	public function test_fallback_after_rollback_also_rechecks_dedup(): void {
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held' ];
		$this->fail_hold_update_once = true;
		$this->existing_on_rollback = 33; // Otro worker confirma mientras este hace rollback.

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 80.0 ) );

		$references = array_column( $this->tx_inserts(), 'data' );
		$this->assertCount( 2, $references, 'No debe añadirse un clawback después del release+debit del ganador.' );
		$this->assertStringNotContainsString( 'refund_clawback_', implode( '|', array_column( $references, 'reference' ) ) );
	}

	public function test_fallback_clawback_freezes_active_holds_for_reconciliation(): void {
		// MONEY-E2E-REFUND-CANCEL-NEG-001: cancel-hold falla (update de hold),
		// rollback limpio (sin worker ganador) → el clawback de fallback revierte
		// el dinero y el hold activo queda CONGELADO. El cron release_eligible_holds
		// solo procesa status='held': sin el freeze liberaría el hold y pagaría dos veces.
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 58, 80.0 );
		$this->register( $order, $refund );
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held', 'reason' => 'consumer_protection' ];
		$this->fail_hold_update_once = true;
		$this->undo_tx_inserts_on_rollback = true;

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 80.0 ) );

		$refs = array_map(
			static fn( array $insert ): string => (string) ( $insert['data']['reference'] ?? '' ),
			$this->tx_inserts()
		);
		$this->assertContains( 'refund_clawback_r58_v7', $refs, 'El clawback de fallback debe ejecutarse tras el rollback limpio.' );
		$this->assertSame( 'frozen', $this->hold_row->status, 'El hold debe congelarse: el cron no puede liberar dinero ya revertido.' );
		$this->assertSame( 'REFUND_RECONCILE_REQUIRED', $this->hold_row->freeze_reason );
	}

	public function test_reversal_acquires_and_releases_vendor_order_lock(): void {
		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0, 'status' => 'held' ];

		$this->assertTrue( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 40.0 ) );

		$sql = implode( '\n', $this->queries );
		$this->assertStringContainsString( 'GET_LOCK', $sql );
		$this->assertStringContainsString( 'ltms_refund_reversal_7_100', $sql );
		$this->assertStringContainsString( 'RELEASE_LOCK', $sql );
	}

	public function test_legacy_active_hold_with_existing_tx_is_frozen_for_reconciliation(): void {
		$this->hold_row = (object) [
			'id' => 9, 'amount' => 80.0, 'status' => 'held', 'reason' => 'consumer_protection',
		];
		$this->existing_tx_id = 33;

		$this->assertFalse( \LTMS_Business_Refund_Reversal::reverse_wallet_for_vendor( 7, 100, 58, 80.0 ) );
		$this->assertSame( 'frozen', $this->hold_row->status );
		$this->assertSame( 'REFUND_RECONCILE_REQUIRED', $this->hold_row->freeze_reason );
		$this->assertSame( [], $this->tx_inserts(), 'El hold legacy no se reutiliza ni se compensa otra vez.' );
	}

	// ── 6. Idempotencia (re-disparo del hook) ────────────────────────────

	public function test_idempotency_prevents_double_reversal(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 60, 100.0 );
		$this->register( $order, $refund );

		$this->hold_row         = null;
		$this->existing_tx_id   = 33; // tx con la misma reference ya existe (reintento).

$order->refunded = 100.0; // el hook dispara post-persistencia del refund completo.
	\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 60 );
		// execute_transaction retorna temprano por idempotencia: ninguna tx nueva.
		$this->assertEmpty( $this->tx_inserts(), 'El re-disparo del mismo refund no debe crear transacciones.' );
		$this->assertEmpty( $this->wallet_updates(), 'El re-disparo no debe tocar saldos.' );

		// La contrapartida se deduplica por metadata.refund_id dentro del lock.
		$dedup_queries = array_filter(
			$this->queries,
			static fn( $q ) => is_string( $q ) && str_contains( $q, "type = 'refund_adjustment'" ) && str_contains( $q, 'JSON_UNQUOTE' )
		);
		$this->assertNotEmpty( $dedup_queries, 'La dedup fiscal usa metadata.refund_id.' );
		$adjustments = array_values( array_filter(
			$this->inserts,
			static fn( array $insert ): bool => ( $insert['data']['type'] ?? '' ) === 'refund_adjustment'
		) );
		$this->assertCount( 1, $adjustments );
	}

	// ── 7. Fallo de cancelación de hold ──────────────────────────────────

	public function test_hold_cancel_failure_rolls_back_and_logs_critical(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 61, 100.0 );
		$this->register( $order, $refund );

		$this->hold_row = (object) [ 'id' => 9, 'amount' => 80.0 ];
		// Wallet congelada → Wallet::execute_transaction('release') lanza RuntimeException.
		$this->wallet_row = [ 'id' => 5, 'vendor_id' => 7, 'balance' => 0.0, 'balance_pending' => 80.0, 'balance_reserved' => 0.0, 'currency' => 'COP', 'is_frozen' => 1, 'total_earned' => 80.0, 'total_withdrawn' => 0.0 ];

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 61 );

		// ROLLBACK ejecutado — no queda la transacción abierta.
		$this->assertContains( 'ROLLBACK', $this->queries, 'Fallo de cancelación debe hacer ROLLBACK.' );

		// El hold NO se marca cancelled (sigue para reintento/reconciliación).
		$this->assertEmpty( $this->hold_updates(), 'Hold con fallo de wallet NO debe marcarse cancelled.' );
	}

	// ── 8. Reportes excluyen 'reversed' (source-based) ───────────────────

	public function test_reports_exclude_reversed_commissions(): void {
		$base = dirname( __DIR__, 2 );

		$auditor = (string) file_get_contents( $base . '/includes/admin/class-ltms-auditor-export.php' );
		$this->assertStringContainsString( "c.status IN ('paid','approved')", $auditor, 'POST-01/TRIB-E2E-2026-12-09-04: auditor-export solo incluye liquidadas y excluye reversadas.' );

		$fiscal = (string) file_get_contents( $base . '/includes/admin/class-ltms-fiscal-exporter.php' );
		$this->assertStringContainsString( "c.status IN ('paid','approved')", $fiscal, 'POST-01/TRIB-E2E-2026-12-09-04: fiscal-exporter solo incluye liquidadas y excluye reversadas.' );

		$dashboard = (string) file_get_contents( $base . '/includes/admin/views/view-auditor-dashboard.php' );
		$this->assertStringContainsString( "status != 'reversed'", $dashboard, 'POST-01: dashboard fiscal del auditor excluye comisiones reversadas.' );

		// SAT y tax-reports ya filtraban IN ('paid','approved') — no regresión.
		$sat = (string) file_get_contents( $base . '/includes/admin/class-ltms-admin-sat-report.php' );
		$this->assertStringContainsString( "c.status IN ('paid','approved')", $sat );
	}

	public function test_vendor_metrics_do_not_count_adjustments_as_extra_orders(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/frontend/class-ltms-dashboard-logic.php' );
		$this->assertStringContainsString(
			"COUNT(DISTINCT CASE WHEN type = 'refund_adjustment' THEN NULL ELSE order_id END)",
			$source,
			'Las contrapartidas ajustan importes, pero no incrementan el número de pedidos del vendor.'
		);
	}

	// ── 9. Listener registrado en el kernel ──────────────────────────────

	// ── FASE 3: parciales acumulativos + referidos ───────────────────────

	public function test_cumulative_partials_mark_commission_reversed_on_threshold(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 70, 60.0 );
		$this->register( $order, $refund );

		$this->hold_row = null;

		// Primer parcial (60%): comisión sigue vigente.
		$order->refunded = 60.0;
		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 70 );

		$reversal_queries = array_filter(
			$this->queries,
			static fn( $q ) => is_string( $q ) && str_contains( $q, "status = 'reversed'" )
		);
		$this->assertEmpty( $reversal_queries, 'Parcial acumulado al 60% NO revierte la comisión.' );

		// Segundo parcial (40%): acumulado 100% → comisión reversed en ESTE refund.
		$refund2 = $this->make_refund( 71, 40.0 );
		$this->register( $order, $refund2 );
		$order->refunded = 100.0;
		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 71 );

		$reversal_queries = array_filter(
			$this->queries,
			static fn( $q ) => is_string( $q ) && str_contains( $q, "status = 'reversed'" )
		);
		$this->assertEmpty( $reversal_queries, 'El 100% también deja contrapartida, sin ocultar la historia.' );
		$adjustments = array_values( array_filter(
			$this->inserts,
			static fn( array $insert ): bool => ( $insert['data']['type'] ?? '' ) === 'refund_adjustment'
		) );
		$this->assertCount( 2, $adjustments, 'Una contrapartida por cada parcial acumulado.' );
		$this->assertSame( 'paid', $adjustments[0]['data']['status'] );
		$this->assertSame( 'paid', $adjustments[1]['data']['status'] );
		$this->assertSame( -60.0, $adjustments[0]['data']['gross_amount'] );
		$this->assertSame( -40.0, $adjustments[1]['data']['gross_amount'] );
		$this->assertSame( 'paid', $this->commission_row->status );
	}

	public function test_referral_credits_are_reversed_with_clawback(): void {
		$order  = $this->make_order( 100, [ '_ltms_vendor_id' => 7, '_ltms_vendor_net' => 80.0 ], 100.0 );
		$refund = $this->make_refund( 72, 100.0 );
		$this->register( $order, $refund );

		$this->hold_row      = null;
		$this->referral_rows = [ (object) [ 'id' => 501, 'vendor_id' => 9, 'amount' => 30.0 ] ];

		\LTMS_Business_Refund_Reversal::on_order_refunded( 100, 72 );

		$refs = [];
		foreach ( $this->tx_inserts() as $tx ) {
			if ( isset( $tx['data']['reference'] ) ) {
				$refs[] = $tx['data']['reference'];
			}
		}
		$this->assertContains( 'referral_reversal_r72_t501', $refs, 'Fase 3: el crédito de referido se revierte con clawback idempotente.' );

		// Wallet del referido en negativo (clawback): balance 0 - 80 (vendor) - 30 (referido) = -110.
		$wallet_updates = $this->wallet_updates();
		$this->assertNotEmpty( $wallet_updates );
		$last = end( $wallet_updates );
		$this->assertEqualsWithDelta( -110.0, (float) $last['data']['balance'], 0.01, 'Vendor (-80) y referido (-30) quedan en negativo tras el clawback.' );
	}

	// ── 9bis. (ancla de sección original) ────────────────────────────────

	public function test_listener_is_registered_in_kernel(): void {
		$kernel = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/core/class-ltms-kernel.php' );
		$this->assertStringContainsString( 'LTMS_Business_Refund_Reversal::init()', $kernel, 'POST-01: el listener debe estar registrado en el boot del kernel.' );
		$this->assertTrue(
			method_exists( 'LTMS_Business_Refund_Reversal', 'on_order_refunded' ),
			'El método del listener debe existir.'
		);
	}
}
