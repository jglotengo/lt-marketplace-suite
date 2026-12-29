<?php
/**
 * BookingE2EAuditTest — AUDIT-BOOKING-E2E-2026-12-28.
 *
 * Cubre los hallazgos del ciclo de auditoría del vertical booking:
 *
 *  - BE2E-001 (P1): cleanup_pending_bookings() cancelaba con UPDATE sin guard
 *    de status y sin transacción — la carrera con el pago (cron lee 'pending',
    *  el pago confirma, el cron pisa a 'cancelled' + libera slots + reembolsa
 *    un pedido PAGADO). Fix: cancelación transaccional con SELECT ... FOR
 *    UPDATE + status guard + re-check de pago bajo lock. Tests runtime en
 *    BookingManagerTest; aquí se blinda el patrón a nivel source.
 *  - BE2E-002 (P1): las reglas globales del vendor (product_id=0, tab
 *    Temporadas) nunca se aplicaban al precio del comprador
 *    (calculate_total sin vendor_id) y apply_season_modifier_for_vendor era
 *    código muerto. Fix + tests runtime en BookingSeasonManagerTest.
 *  - BE2E-003 (P2): la hora elegida en reservas hourly (ltms_booking_time) se
 *    descartaba server-side — la reserva guardaba el default del producto.
 *  - BE2E-004 (P2): el order item no persistía los metas de dinero del
 *    carrito (_ltms_total_price/_ltms_payment_mode/_ltms_deposit_pct) — si el
 *    vendor cambiaba precio/pct entre add-to-cart y checkout, el booking
 *    registraba un total distinto de lo cobrado.
 *  - BE2E-005 (P2): save_policy() permitía ventanas parciales invertidas
 *    (partial_hours >= free_hours con pct > 0) → tramo de 50% inalcanzable.
 *  - BE2E-006 (P3): ltms_guests sin cap server-side contra _ltms_capacity.
 *  - BE2E-007 (P3): ensure_slots() redundante dentro de create_booking().
 *
 * Patrón source-based (AuditCiclo/BC-C) + runtime para save_policy.
 *
 * @package LTMS\Tests\Unit
 * @group   booking
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;

class BookingE2EAuditTest extends TestCase {

	private const CALENDAR_PATH = '/includes/booking/class-ltms-booking-calendar.php';
	private const MANAGER_PATH  = '/includes/booking/class-ltms-booking-manager.php';
	private const POLICY_PATH   = '/includes/booking/class-ltms-booking-policy-handler.php';

	private function source( string $rel ): string {
		$path = dirname( __DIR__, 2 ) . $rel;
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	private function capture_block( string $src ): string {
		$pos = strpos( $src, 'public static function capture_booking_data(' );
		$this->assertNotFalse( $pos, 'capture_booking_data debe existir.' );
		$end = strpos( $src, 'public static function adjust_cart_item_price_for_deposit(', $pos );
		$this->assertNotFalse( $end );
		return substr( $src, $pos, $end - $pos );
	}

	private function save_meta_block( string $src ): string {
		$pos = strpos( $src, 'public static function save_order_item_meta(' );
		$this->assertNotFalse( $pos, 'save_order_item_meta debe existir.' );
		$end = strpos( $src, '}', strpos( $src, 'foreach', $pos ) );
		$this->assertNotFalse( $end );
		return substr( $src, $pos, $end - $pos );
	}

	private function from_order_block( string $src ): string {
		$pos = strpos( $src, 'public static function create_booking_from_order(' );
		$this->assertNotFalse( $pos, 'create_booking_from_order debe existir.' );
		return substr( $src, $pos, 5000 );
	}

	// ── BE2E-003: hora de reservas hourly ─────────────────────────────────

	public function test_capture_reads_and_validates_booking_time(): void {
		$block = $this->capture_block( $this->source( self::CALENDAR_PATH ) );

		$this->assertStringContainsString(
			"ltms_booking_time",
			$block,
			'BE2E-003: capture_booking_data debe leer la hora del slot hourly (antes se descartaba).'
		);
		$this->assertStringContainsString(
			'_ltms_booking_time',
			$block,
			'BE2E-003: la hora debe persistirse en el cart item.'
		);
	}

	public function test_order_item_meta_persists_booking_time(): void {
		$block = $this->save_meta_block( $this->source( self::CALENDAR_PATH ) );
		$this->assertStringContainsString(
			"'_ltms_booking_time'",
			$block,
			'BE2E-003: la hora elegida debe viajar al order item.'
		);
	}

	public function test_from_order_prefers_chosen_time_over_product_default(): void {
		$block = $this->from_order_block( $this->source( self::MANAGER_PATH ) );
		$time_pos = strpos( $block, "_ltms_booking_time" );
		$default_pos = strpos( $block, 'get_checkin_time' );
		$this->assertNotFalse( $time_pos, 'BE2E-003: create_booking_from_order debe leer la hora persistida.' );
		$this->assertNotFalse( $default_pos );
		$this->assertLessThan(
			$default_pos,
			$time_pos,
			'BE2E-003: la hora elegida tiene prioridad sobre el default del producto.'
		);
	}

	// ── BE2E-004: metas de dinero en el order item ────────────────────────

	public function test_order_item_meta_persists_money_fields(): void {
		$block = $this->save_meta_block( $this->source( self::CALENDAR_PATH ) );

		foreach ( [ '_ltms_total_price', '_ltms_payment_mode', '_ltms_deposit_pct' ] as $key ) {
			$this->assertStringContainsString(
				"'{$key}'",
				$block,
				"BE2E-004: save_order_item_meta debe persistir {$key} para que el booking cuadre con lo cobrado."
			);
		}
	}

	public function test_from_order_uses_persisted_payment_mode_and_pct(): void {
		$block = $this->from_order_block( $this->source( self::MANAGER_PATH ) );
		$this->assertStringContainsString(
			"_ltms_payment_mode",
			$block,
			'BE2E-004: el modo de pago del carrito (lo cobrado) tiene prioridad sobre la config actual del producto.'
		);
		$this->assertStringContainsString(
			"_ltms_deposit_pct",
			$block,
			'BE2E-004: el % de depósito persistido tiene prioridad sobre la config actual del producto.'
		);
	}

	// ── BE2E-005: ventana de reembolso parcial (runtime) ──────────────────

	private function policy_wpdb( int $insert_id = 0 ): object {
		return new class( $insert_id ) {
			public string $prefix    = 'wp_';
			public int    $insert_id;
			public function __construct( int $id ) { $this->insert_id = $id; }
			public function update( string $t, array $d, array $w, mixed $df = null, mixed $wf = null ): int|false { return 1; }
			public function insert( string $t, array $d, mixed $f = null ): int|bool { return $this->insert_id > 0; }
			public function prepare( string $q, mixed ...$args ): string { return $q; }
			public function query( string $q ): int|bool { return true; }
		};
	}

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\stubs( [
			'__'                     => static fn( $s ) => $s,
			'sanitize_text_field'    => static fn( $v ) => is_scalar( $v ) ? (string) $v : '',
			'sanitize_key'           => static fn( $k ) => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $k ) ),
			'current_time'           => static fn( $t ) => gmdate( 'Y-m-d H:i:s' ),
			'absint'                 => static fn( $v ) => abs( (int) $v ),
		] );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_save_policy_rejects_inverted_partial_window(): void {
		$GLOBALS['wpdb'] = $this->policy_wpdb( 5 );

		$result = \LTMS_Booking_Policy_Handler::save_policy( [
			'vendor_id'            => 7,
			'name'                 => 'Invertida',
			'policy_type'          => 'moderate',
			'free_cancel_hours'    => 24,
			'partial_refund_pct'   => 50,
			'partial_refund_hours' => 48, // >= free (24) → tramo 50% inalcanzable.
		] );

		$this->assertInstanceOf(
			\WP_Error::class,
			$result,
			'BE2E-005: una ventana parcial invertida (partial >= free con pct > 0) debe rechazarse.'
		);
		$this->assertSame( 'invalid_refund_window', $result->get_error_code() );
	}

	public function test_save_policy_rejects_partial_window_equal_to_free(): void {
		$GLOBALS['wpdb'] = $this->policy_wpdb( 5 );

		$result = \LTMS_Booking_Policy_Handler::save_policy( [
			'vendor_id'            => 7,
			'name'                 => 'Borde',
			'policy_type'          => 'moderate',
			'free_cancel_hours'    => 48,
			'partial_refund_pct'   => 50,
			'partial_refund_hours' => 48, // == free → inalcanzable también.
		] );

		$this->assertInstanceOf( \WP_Error::class, $result, 'BE2E-005: partial == free deja el tramo parcial vacío → rechazar.' );
	}

	public function test_save_policy_accepts_valid_partial_window(): void {
		$GLOBALS['wpdb'] = $this->policy_wpdb( 9 );

		$result = \LTMS_Booking_Policy_Handler::save_policy( [
			'vendor_id'            => 7,
			'name'                 => 'Moderada',
			'policy_type'          => 'moderate',
			'free_cancel_hours'    => 168,
			'partial_refund_pct'   => 50,
			'partial_refund_hours' => 72, // 72 < 168 → ventana válida.
		] );

		$this->assertIsInt( $result, 'BE2E-005: una ventana parcial válida debe guardarse.' );
		$this->assertSame( 9, $result );
	}

	public function test_save_policy_allows_zero_pct_without_window_check(): void {
		// pct = 0 → sin tramo parcial → el orden de horas es irrelevante.
		$GLOBALS['wpdb'] = $this->policy_wpdb( 11 );

		$result = \LTMS_Booking_Policy_Handler::save_policy( [
			'vendor_id'            => 7,
			'name'                 => 'Flexible',
			'policy_type'          => 'flexible',
			'free_cancel_hours'    => 24,
			'partial_refund_pct'   => 0,
			'partial_refund_hours' => 99,
		] );

		$this->assertIsInt( $result, 'BE2E-005: con pct=0 no hay tramo parcial que validar.' );
	}

	// ── BE2E-006: cap de huéspedes ────────────────────────────────────────

	public function test_capture_caps_guests_to_capacity(): void {
		$block = $this->capture_block( $this->source( self::CALENDAR_PATH ) );

		$this->assertStringContainsString(
			'_ltms_capacity',
			$block,
			'BE2E-006: el cap de huéspedes debe leer la capacidad del producto.'
		);
		$this->assertStringContainsString(
			'min( $guests, $capacity )',
			$block,
			'BE2E-006: guests debe limitarse server-side a la capacidad (el max del input es client-side).'
		);
	}

	// ── BE2E-007: ensure_slots redundante ─────────────────────────────────

	public function test_create_booking_has_single_ensure_slots_call(): void {
		$src = $this->source( self::MANAGER_PATH );
		$pos = strpos( $src, 'public static function create_booking(' );
		$end = strpos( $src, 'public static function confirm_booking(', $pos );
		$this->assertNotFalse( $pos );
		$this->assertNotFalse( $end );
		$block = substr( $src, $pos, $end - $pos );

		$this->assertSame(
			1,
			substr_count( $block, 'self::ensure_slots(' ),
			'BE2E-007: create_booking debe llamar ensure_slots() una sola vez (la segunda era un INSERT IGNORE inalcanzable tras el guard BK-3).'
		);
	}

	// ── BE2E-001: patrón transaccional del cleanup (source) ───────────────

	public function test_cleanup_pending_bookings_is_transactional_with_status_guard(): void {
		$src = $this->source( self::MANAGER_PATH );
		$pos = strpos( $src, 'public static function cleanup_pending_bookings(' );
		$end = strpos( $src, '// ── WooCommerce hooks', $pos );
		$this->assertNotFalse( $pos );
		$this->assertNotFalse( $end );
		$block = substr( $src, $pos, $end - $pos );

		$this->assertStringContainsString(
			"FOR UPDATE",
			$block,
			'BE2E-001: el barrido debe bloquear la fila del booking (SELECT ... FOR UPDATE).'
		);
		$this->assertStringContainsString(
			"AND status = 'pending'",
			$block,
			'BE2E-001: el SELECT FOR UPDATE debe filtrar status=pendiente (la carrera con el pago no debe pisar reservas confirmadas).'
		);
		$this->assertStringContainsString(
			'is_paid()',
			$block,
			'BE2E-001: el re-check de pago debe ejecutarse BAJO LOCK antes de expirar.'
		);
		$this->assertStringContainsString(
			"'status' => 'pending'",
			$block,
			'BE2E-001: el UPDATE de cancelación debe llevar guard de status (defense in depth).'
		);
	}
}
