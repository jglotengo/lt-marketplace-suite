<?php
/**
 * KycPayoutGateTest — KYC-AUDIT3 (2026-11-27)
 *
 * Cubre el gate de payouts por KYC en
 * LTMS_Payout_Scheduler::vendor_has_approved_kyc():
 *
 * 1. Status 'approved' + sin expires_at (quick-approve sin fila) → true.
 * 2. Status 'approved' + expires_at VENCIDO → false + log PAYOUT_KYC_EXPIRED
 *    (fix P1: el meta 'approved' nunca se revoca y el cron solo reminder).
 * 3. Status 'approved' + expires_at vigente → true.
 * 4. Status 'pending' → false.
 * 5. Bank cert incompleta → false (no-regresión DEPLOY-VALIDATION fix).
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Class KycPayoutGateTest
 */
class KycPayoutGateTest extends LTMS_Unit_Test_Case {

	private object $mock_wpdb;
	public string $kyc_expired_result = '';
	public array $user_meta           = [];
	private object $original_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->kyc_expired_result = '';
		$this->user_meta          = [];

		$this->original_wpdb = $GLOBALS['wpdb'];

		$self = $this;
		$this->mock_wpdb = new class( $self ) {
			public $prefix     = 'wp_';
			public $insert_id  = 1;
			public $last_error = '';
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}
			public function prepare( $sql, ...$args ) {
				return $sql;
			}
			public function query( $sql ) {
				return true;
			}
			public function get_var( $sql ) {
				if ( is_string( $sql ) && str_contains( $sql, 'lt_vendor_kyc' ) && str_contains( $sql, 'expires_at' ) ) {
					return $this->test->kyc_expired_result;
				}
				return null;
			}
			public function get_row( $sql, $o = OBJECT ) {
				return null;
			}
			public function get_results( $sql, $o = OBJECT ) {
				return [];
			}
			public function get_col( $sql ) {
				return [];
			}
			public function insert( $t, $d, $f = null ) {
				return 1;
			}
			public function update( $t, $d, $w, $f = null, $wf = null ) {
				return 1;
			}
			public function get_charset_collate() {
				return 'utf8mb4';
			}
		};
		$GLOBALS['wpdb'] = $this->mock_wpdb;

		Functions\stubs(
			[
				'get_user_meta' => function ( $vendor_id, $key = '', $single = true ) use ( $self ) {
					return $self->user_meta[ $key ] ?? '';
				},
				'wp_mail'       => static fn( ...$args ) => true,
			]
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		parent::tearDown();
	}

	private function approve_vendor( string $expires = '' ): void {
		$this->user_meta = [
			'ltms_kyc_status'        => 'approved',
			'ltms_kyc_file_banco'    => 'certificado.pdf',
			'ltms_kyc_bank_rep_legal'=> 'Rep Legal',
			'ltms_kyc_bank_account'  => 'AHORROS',
		];
		$this->kyc_expired_result = $expires;
	}

	private function gate( int $vendor_id = 7 ): bool {
		$ref = new \ReflectionMethod( \LTMS_Payout_Scheduler::class, 'vendor_has_approved_kyc' );
		$ref->setAccessible( true );
		return (bool) $ref->invoke( null, $vendor_id );
	}

	// ── 1. Quick-approve sin fila KYC (sin expires_at) → permitido ───────

	public function test_approved_without_kyc_row_allows_payout(): void {
		$this->approve_vendor( '' ); // get_var → '' falsy = sin fila vencida.

		$this->assertTrue( $this->gate(), 'Quick-approve (decisión explícita del admin, sin expires_at) permite payout.' );
	}

	// ── 2. KYC vencido → bloqueado (fix P1) ─────────────────────────────

	public function test_expired_kyc_blocks_payout(): void {
		$this->approve_vendor( '42' ); // get_var encuentra fila vencida.

		$this->assertFalse( $this->gate(), 'KYC-AUDIT3 P1: un KYC con expires_at vencido debe bloquear el payout (SAGRILAFT due-diligence).' );
	}

	// ── 3. KYC vigente → permitido ──────────────────────────────────────

	public function test_current_kyc_allows_payout(): void {
		$this->approve_vendor( '' ); // Sin fila vencida.

		$this->assertTrue( $this->gate() );
	}

	// ── 4. Status no aprobado → bloqueado (no-regresión) ─────────────────

	public function test_pending_status_blocks_payout(): void {
		$this->user_meta = [ 'ltms_kyc_status' => 'pending' ];

		$this->assertFalse( $this->gate(), 'Status != approved bloquea (no-regresión).' );
	}

	// ── 5. Certificación bancaria incompleta → bloqueado (no-regresión) ──

	public function test_missing_bank_cert_blocks_payout(): void {
		$this->approve_vendor( '' );
		$this->user_meta['ltms_kyc_file_banco'] = ''; // Falta el archivo.

		$this->assertFalse( $this->gate(), 'Sin certificación bancaria el payout queda bloqueado (DEPLOY-VALIDATION fix, no-regresión).' );
	}
}
