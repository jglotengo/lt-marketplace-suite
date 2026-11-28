<?php
/**
 * GatewayDisputesTest — POST-02/03 (memo docs/DECISION-MEMO-POST-01-02-03.md)
 *
 * Cubre el auto-file de disputas de gateway:
 *
 * 1. file_gateway_dispute(): bypass de ventana legal + insert con
 *    reason='chargeback' + alerta CONTRACARGO al admin.
 * 2. No-regresión: file_dispute() normal SIGUE bloqueando por ventana.
 * 3. Openpay: chargeback.created → disputa (via reflection de dispatch_event);
 *    chargeback.resolved → solo nota de orden (sin inventar comportamiento).
 * 4. Stripe: charge.dispute.created → disputa; sin payment_intent → warning
 *    sin insertar (no se inventa lookup).
 *
 * @package LTMS\Tests\Unit
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

require_once __DIR__ . '/../stubs/wp-rest-api-stubs.php';

/**
 * Class GatewayDisputesTest
 */
class GatewayDisputesTest extends LTMS_Unit_Test_Case {

	private object $mock_wpdb;
	public array $queries   = [];
	public array $inserts   = [];
	public array $updates   = [];
	public array $mails     = [];
	public array $orders    = [];
	private object $original_wpdb;

	protected function setUp(): void {
		parent::setUp();

		$this->queries = [];
		$this->inserts = [];
		$this->updates = [];
		$this->mails   = [];
		$this->orders  = [];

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
				return $sql;
			}
			public function query( $sql ) {
				$this->test->queries[] = $sql;
				return true;
			}
			public function get_var( $sql ) {
				$this->test->queries[] = $sql;
				return null;
			}
			public function get_row( $sql, $o = OBJECT ) {
				$this->test->queries[] = $sql;
				return null;
			}
			public function get_results( $sql, $o = OBJECT ) {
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
				return 1;
			}
			public function get_charset_collate() {
				return 'utf8mb4 utf8mb4_unicode_ci';
			}
		};
		$GLOBALS['wpdb'] = $this->mock_wpdb;

		Functions\stubs(
			[
				'wp_mail'          => function ( ...$args ) use ( $self ) {
					$self->mails[] = $args;
					return true;
				},
				'get_option'       => static fn( $k, $d = null ) => 'k' === $k ? $d : ( 'admin_email' === $k ? 'admin@ltms.test' : $d ),
				'get_userdata'     => static fn( $id ) => null,
				'wc_create_refund' => static fn( $args = [] ) => false,
				'wc_get_orders'    => static fn( $args = [] ) => array_values( array_filter( $self->orders ) ),
				'is_wp_error'      => static fn( $t ) => $t instanceof \WP_Error,
				'wp_json_encode'   => static fn( $v ) => json_encode( $v ),
			]
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		parent::tearDown();
	}

	// ── Helpers ──────────────────────────────────────────────────────────

	private function make_order( int $id, array $meta = [], int $customer_id = 0 ): object {
		return new class( $id, $meta, $customer_id ) extends \WC_Order {
			public array $notes = [];
			public function __construct( private int $id, private array $meta, private int $customer_id ) {}
			public function get_id(): int {
				return $this->id;
			}
			public function get_customer_id(): int {
				return $this->customer_id;
			}
			public function get_meta( string $key, bool $single = true ): mixed {
				return $this->meta[ $key ] ?? '';
			}
			public function add_order_note( string $note ): int {
				$this->notes[] = $note;
				return 1;
			}
			public function save_meta_data(): void {}
		};
	}

	private function register_order( object $order ): void {
		$this->orders[ $order->get_id() ] = $order;
		$self                             = $this;
		Functions\stubs(
			[
				'wc_get_order' => static fn( $id ) => $self->orders[ (int) $id ] ?? null,
			]
		);
	}

	private function dispute_inserts(): array {
		return array_values(
			array_filter(
				$this->inserts,
				static fn( $i ) => str_contains( (string) $i['table'], 'lt_consumer_disputes' )
			)
		);
	}

	// ── 1. Bypass de ventana legal para gateway ──────────────────────────

	public function test_file_gateway_dispute_bypasses_window(): void {
		$old_date = gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS );
		$order    = $this->make_order( 100, [ '_ltms_delivered_at' => $old_date ] );
		$this->register_order( $order );

		// No-regresión: file_dispute normal SIGUE bloqueando por ventana.
		$blocked = \LTMS_Business_Consumer_Protection::file_dispute( 100, 0, 'producto_danado' );
		$this->assertInstanceOf( \WP_Error::class, $blocked, 'file_dispute normal debe seguir bloqueando por ventana (CP-BUG-3).' );
		$this->assertSame( 'window_expired', $blocked->get_error_code() );

		// POST-02/03: el gateway BYPASA la ventana (la disputa la abre el banco).
		$result = \LTMS_Business_Consumer_Protection::file_gateway_dispute(
			100,
			'openpay',
			[ 'id' => 'op_cb_1', 'reason' => 'fraud', 'amount' => 14900.0 ]
		);
		$this->assertNotInstanceOf( \WP_Error::class, $result, 'La disputa de gateway debe bypasear la ventana legal.' );
		$this->assertGreaterThanOrEqual( 1, (int) $result );

		$disputes = $this->dispute_inserts();
		$this->assertCount( 1, $disputes, 'Una sola disputa insertada (la del gateway).' );
		$this->assertSame( 'chargeback', $disputes[0]['data']['reason'] );
		$this->assertSame( 'filed', $disputes[0]['data']['status'] );
	}

	// ── 2. Alerta CONTRACARGO al admin ───────────────────────────────────

	public function test_file_gateway_dispute_alerts_admin(): void {
		$order = $this->make_order( 101 );
		$this->register_order( $order );

		\LTMS_Business_Consumer_Protection::file_gateway_dispute( 101, 'stripe', [ 'id' => 'dp_9', 'reason' => 'fraudulent', 'amount' => 5000.0 ] );

		$this->assertNotEmpty( $this->mails, 'POST-03: el contracargo debe alertar al admin por email.' );
		$this->assertSame( 'admin@ltms.test', $this->mails[0][0] );
		$this->assertStringContainsString( 'CONTRACARGO', (string) $this->mails[0][1] );

		// Nota en la orden.
		$this->assertNotEmpty( $order->notes, 'La orden debe llevar nota de la disputa automática.' );
	}

	// ── 3. Idempotencia: una sola disputa activa por pedido ──────────────

	public function test_file_gateway_dispute_is_idempotent_per_order(): void {
		// Simular disputa activa existente: el get_var del guard debe devolver id.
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
				return $sql;
			}
			public function query( $sql ) {
				$this->test->queries[] = $sql;
				return true;
			}
			public function get_var( $sql ) {
				$this->test->queries[] = $sql;
				if ( is_string( $sql ) && str_contains( $sql, 'lt_consumer_disputes' ) ) {
					return '77'; // Disputa activa existente.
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
				$this->test->inserts[] = [ 'table' => $t, 'data' => $d ];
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

		$order = $this->make_order( 102 );
		$this->register_order( $order );

		$result = \LTMS_Business_Consumer_Protection::file_gateway_dispute( 102, 'openpay', [ 'id' => 'op_cb_2' ] );

		$this->assertInstanceOf( \WP_Error::class, $result, 'Con disputa activa previa debe retornar dispute_exists.' );
		$this->assertSame( 'dispute_exists', $result->get_error_code() );
		$this->assertEmpty( $this->dispute_inserts(), 'No debe insertarse una segunda disputa.' );
	}

	// ── 4. Openpay: chargeback.created → disputa ─────────────────────────

	public function test_openpay_chargeback_created_files_dispute(): void {
		$order = $this->make_order( 100 );
		$this->register_order( $order );

		$ref = new \ReflectionMethod( \LTMS_Openpay_Webhook_Handler::class, 'dispatch_event' );
		$ref->setAccessible( true );
		$response = $ref->invoke( null, 'chargeback.created', [ 'order_id' => '100', 'id' => 'op_txn_1', 'amount' => 14900 ] );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( (bool) ( $data['ok'] ?? false ) );
		$this->assertGreaterThanOrEqual( 1, (int) ( $data['dispute_id'] ?? 0 ) );

		$disputes = $this->dispute_inserts();
		$this->assertNotEmpty( $disputes, 'chargeback.created debe auto-filear la disputa.' );
		$this->assertSame( 'chargeback', $disputes[0]['data']['reason'] );
	}

	// ── 5. Openpay: variantes de resolución solo registran nota ──────────

	public function test_openpay_chargeback_resolved_only_adds_note(): void {
		$order = $this->make_order( 100 );
		$this->register_order( $order );

		$ref = new \ReflectionMethod( \LTMS_Openpay_Webhook_Handler::class, 'dispatch_event' );
		$ref->setAccessible( true );
		$response = $ref->invoke( null, 'chargeback.resolved', [ 'order_id' => '100', 'id' => 'op_txn_2' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertEmpty( $this->dispute_inserts(), 'Variantes de resolución NO abren disputa (lección #196).' );
		$this->assertNotEmpty( $order->notes, 'La resolución debe registrarse como nota de orden.' );
	}

	// ── 6. Stripe: charge.dispute.created → disputa ──────────────────────

	public function test_stripe_dispute_created_files_dispute(): void {
		$order = $this->make_order( 103 );
		$this->register_order( $order );

		$dispute = (object) [
			'id'             => 'dp_1',
			'payment_intent' => 'pi_1',
			'reason'         => 'fraudulent',
			'amount'         => 14900,
		];

		$ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'dispatch_event' );
		$ref->setAccessible( true );
		$ref->invoke( null, 'charge.dispute.created', $dispute );

		$disputes = $this->dispute_inserts();
		$this->assertNotEmpty( $disputes, 'charge.dispute.created debe auto-filear la disputa.' );
		$this->assertSame( 'chargeback', $disputes[0]['data']['reason'] );
		$this->assertStringContainsString( 'stripe', (string) $disputes[0]['data']['evidence'] );
	}

	// ── 7. Stripe: sin payment_intent → warning sin insertar ─────────────

	public function test_stripe_dispute_without_payment_intent_does_not_insert(): void {
		$order = $this->make_order( 103 );
		$this->register_order( $order );

		$dispute = (object) [ 'id' => 'dp_2', 'reason' => 'unrecognized', 'amount' => 1000 ];

		$ref = new \ReflectionMethod( \LTMS_Stripe_Webhook_Handler::class, 'dispatch_event' );
		$ref->setAccessible( true );
		$ref->invoke( null, 'charge.dispute.created', $dispute );

		$this->assertEmpty( $this->dispute_inserts(), 'Sin payment_intent no se puede vincular orden — no se inserta (lección #196).' );
	}
}
