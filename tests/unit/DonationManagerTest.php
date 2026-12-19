<?php
/**
 * DonationManagerTest — DV-001 (AUDIT-TESORERO-2026-12-19)
 *
 * Cubre el viaje del dinero de la fundación en LTMS_Donation_Manager:
 *
 * 1. Reverso de donación 'credited' → débito real de wallet + status 'reversed'.
 * 2. DV-001b: reverso de donación 'pending' (dinero NUNCA acreditado) → SIN
 *    débito de wallet, solo marca 'reversed' — evita dinero fantasma negativo.
 * 3. DV-001a: recover_pending_donations() — pending CON tx de crédito por
 *    evidencia (reference donation_credit_o{order}_d{id}) → 'credited'.
 * 4. DV-001a: pending SIN tx de crédito → 'failed' + crítico (fail-closed:
 *    un job de recovery jamás crea dinero nuevo).
 * 5. Regresión: recover_processing_donations() sigue recuperando 'processing'
 *    con débito existente → 'paid'.
 *
 * Extiende LTMS_Unit_Test_Case: la base ya stubbea dbDelta (v2.9.31),
 * get_option, wp_generate_password, esc_* y do_action no-op.
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;

/**
 * @covers LTMS_Donation_Manager
 */
class DonationManagerTest extends LTMS_Unit_Test_Case {

	private object $mock_wpdb;
	private object $original_wpdb;
	public array $inserts    = [];
	public array $updates    = [];
	public int $delete_calls = 0;
	public array $donation_rows = [];
	public array $existing_references = [];
	public int $rows_affected = 1;

	protected function setUp(): void {
		parent::setUp();

		$this->inserts            = [];
		$this->updates            = [];
		$this->delete_calls       = 0;
		$this->donation_rows      = [];
		$this->existing_references = [];
		$this->rows_affected      = 1;

		Functions\stubs( [
			'current_time'        => static fn( string $type = 'mysql', bool $gmt = false ): string => '2026-12-19 12:00:00',
		] );

		$self = $this;
		$this->mock_wpdb = new class( $self ) {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			public int $rows_affected = 1;
			public int $insert_id     = 1;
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

			public function query( $sql ) {
				return true;
			}

			public function get_var( $sql = null ): mixed {
				if ( ! is_string( $sql ) ) {
					return null;
				}
				if ( str_contains( $sql, 'GET_LOCK' ) || str_contains( $sql, 'RELEASE_LOCK' ) ) {
					return 1;
				}
				// Lookups por reference (crédito/débito de donación): responder
				// según el mapa configurado por el test.
				if ( str_contains( $sql, 'reference' ) && str_contains( $sql, 'lt_wallet_transactions' ) ) {
					foreach ( $this->test->existing_references as $ref => $id ) {
						if ( str_contains( $sql, $ref ) ) {
							return $id;
						}
					}
					return null;
				}
				return null;
			}

			public function get_row( $sql = null, $output = 'OBJECT', int $y = 0 ): mixed {
				if ( ! is_string( $sql ) ) {
					return null;
				}
				// Idempotencia de execute_transaction: ninguna reference existe
				// salvo las declaradas en existing_references.
				if ( str_contains( $sql, 'lt_wallet_transactions' ) ) {
					foreach ( $this->test->existing_references as $ref => $id ) {
						if ( str_contains( $sql, $ref ) ) {
							return [
								'id'         => $id,
								'vendor_id'  => -1,
								'type'       => 'credit',
								'amount'     => 10.0,
								'currency'   => 'COP',
							];
						}
					}
					return null;
				}
				if ( str_contains( $sql, 'lt_vendor_wallets' ) ) {
					return [
						'id'               => 1,
						'vendor_id'        => -1,
						'balance'          => '100.00',
						'balance_pending'  => '0.00',
						'balance_reserved' => '0.00',
						'currency'         => 'COP',
						'is_frozen'        => 0,
						'total_earned'     => 0.0,
						'total_withdrawn'  => 0.0,
					];
				}
				return null;
			}

			public function get_results( $sql = null, $output = 'OBJECT' ): array {
				if ( is_string( $sql ) && str_contains( $sql, 'lt_donations' ) ) {
					return $this->test->donation_rows;
				}
				return [];
			}

			public function insert( $table, $data, $format = null ): int {
				$this->test->inserts[] = [ 'table' => (string) $table, 'data' => $data ];
				return 1;
			}

			public function update( $table, $data, $where, $format = null, $where_format = null ): int {
				$this->test->updates[] = [ 'table' => (string) $table, 'data' => $data, 'where' => $where ];
				return 1;
			}

			public function delete( $table, $where, $format = null ): int {
				++$this->test->delete_calls;
				return 1;
			}

			public function get_charset_collate(): string {
				return '';
			}
		};
		$this->original_wpdb = $GLOBALS['wpdb'];
		$GLOBALS['wpdb']     = $this->mock_wpdb;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		Monkey\tearDown();
		parent::tearDown();
	}

	private function make_donation( int $id, string $status, float $amount = 10.0 ): object {
		return (object) [
			'id'            => $id,
			'order_id'      => 100,
			'vendor_id'     => 7,
			'customer_id'   => 3,
			'total_donation' => $amount,
			'currency'      => 'COP',
			'status'        => $status,
			'payout_batch_id' => 0,
			'created_at'    => '2026-12-01 10:00:00',
		];
	}

	private function wallet_tx_inserts(): array {
		return array_values( array_filter(
			$this->inserts,
			static fn( array $i ): bool => str_contains( $i['table'], 'lt_wallet_transactions' )
		) );
	}

	private function donation_updates(): array {
		return array_values( array_filter(
			$this->updates,
			static fn( array $u ): bool => str_contains( $u['table'], 'lt_donations' )
		) );
	}

	/** @test */
	public function test_refund_of_credited_donation_debits_wallet_and_marks_reversed(): void {
		$this->donation_rows = [ $this->make_donation( 5, 'credited' ) ];

		\LTMS_Donation_Manager::on_order_refunded( 100, 77 );

		$debits = array_values( array_filter(
			$this->wallet_tx_inserts(),
			static fn( array $i ): bool => ( $i['data']['type'] ?? '' ) === 'debit'
		) );
		$this->assertCount( 1, $debits, 'La reversión de una donación credited SÍ debe debitar la wallet de la fundación.' );
		$this->assertEqualsWithDelta( 10.0, (float) $debits[0]['data']['amount'], 0.001 );

		$updates = $this->donation_updates();
		$this->assertNotEmpty( $updates );
		$this->assertSame( 'reversed', $updates[0]['data']['status'] );
		$this->assertSame( 5, (int) $updates[0]['where']['id'] );
	}

	/** @test */
	public function test_refund_of_pending_donation_never_debits_wallet(): void {
		// DV-001b: una donación 'pending' jamás fue acreditada — debitarla
		// crearía dinero fantasma negativo en la fundación.
		$this->donation_rows = [ $this->make_donation( 6, 'pending' ) ];

		\LTMS_Donation_Manager::on_order_refunded( 100, 78 );

		$this->assertSame( [], $this->wallet_tx_inserts(), 'Una donación pending NO debe tocar la wallet (dinero nunca acreditado).' );

		$updates = $this->donation_updates();
		$this->assertNotEmpty( $updates, 'La donación pending debe marcarse reversed para no quedar huérfana.' );
		$this->assertSame( 'reversed', $updates[0]['data']['status'] );
	}

	/** @test */
	public function test_recover_pending_with_credit_evidence_marks_credited(): void {
		// DV-001a: el crash fue ENTRE Wallet::credit() y el update de estado —
		// la tx de crédito existe por referencia → reconciliar a 'credited'.
		$this->donation_rows      = [ $this->make_donation( 5, 'pending' ) ];
		$this->existing_references = [ 'donation_credit_o100_d5' => 33 ];

		$stats = \LTMS_Donation_Manager::recover_pending_donations();

		$this->assertSame( 1, $stats['reconciled'] );
		$this->assertSame( 0, $stats['failed'] );

		$updates = $this->donation_updates();
		$this->assertNotEmpty( $updates );
		$this->assertSame( 'credited', $updates[0]['data']['status'] );
	}

	/** @test */
	public function test_recover_pending_without_credit_evidence_marks_failed(): void {
		// Fail-closed: un job de recovery JAMÁS crea dinero nuevo. Sin tx de
		// crédito → 'failed' + crítico para revisión manual.
		$this->donation_rows      = [ $this->make_donation( 7, 'pending' ) ];
		$this->existing_references = [];

		$stats = \LTMS_Donation_Manager::recover_pending_donations();

		$this->assertSame( 0, $stats['reconciled'] );
		$this->assertSame( 1, $stats['failed'] );

		$updates = $this->donation_updates();
		$this->assertNotEmpty( $updates );
		$this->assertSame( 'failed', $updates[0]['data']['status'] );
	}

	/** @test */
	public function test_recover_processing_with_debit_evidence_marks_paid(): void {
		// Regresión MGR-BUG-1: 'processing' con débito existente (reference
		// donation_payout_b{batch}) → 'paid' + batch 'paid'.
		$donation          = $this->make_donation( 9, 'processing' );
		$donation->payout_batch_id = 7;
		$this->donation_rows      = [ $donation ];
		$this->existing_references = [ 'donation_payout_b7' => 55 ];

		$stats = \LTMS_Donation_Manager::recover_processing_donations();

		$this->assertSame( 1, $stats['recovered_paid'] );

		$donation_updates = $this->donation_updates();
		$paid_update      = null;
		foreach ( $donation_updates as $u ) {
			if ( ( $u['data']['status'] ?? '' ) === 'paid' ) {
				$paid_update = $u;
			}
		}
		$this->assertNotNull( $paid_update, 'La donación processing con débito debe marcarse paid.' );
		$this->assertSame( 9, (int) $paid_update['where']['id'] );
	}
}
