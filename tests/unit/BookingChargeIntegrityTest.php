<?php
/**
 * BookingChargeIntegrityTest — BC-C1/BC-C2/BC-C3 (AUDIT-COMPRADOR-E2E-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) la integridad del cobro de
 * reservas en el viaje del comprador:
 *
 * 1. BC-C1: capture_booking_data valida fechas (formato Y-m-d, check-in no
 *    pasado, check-out > check-in) y respeta min/max noches del producto.
 * 2. BC-C2: el total del carrito se calcula SERVER-SIDE (noches × precio con
 *    temporadas) y se guarda en _ltms_total_price — antes el carrito cobraba
 *    el precio base (1 noche) sin importar la duración, mientras el widget
 *    mostraba "noches × precio" (P0 de dinero).
 * 3. BC-C2: adjust_cart_item_price_for_deposit cobra sobre el total
 *    server-side; en modo 'full' cobra el total de la estadía.
 * 4. BC-C3: create_booking_from_order recalcula el total autoritativo
 *    (no confía en el item total del carrito).
 *
 * @covers LTMS_Booking_Calendar
 * @covers LTMS_Booking_Manager
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Booking_Calendar
 * @covers LTMS_Booking_Manager
 */
class BookingChargeIntegrityTest extends TestCase {

	private const CALENDAR_PATH = '/includes/booking/class-ltms-booking-calendar.php';
	private const MANAGER_PATH  = '/includes/booking/class-ltms-booking-manager.php';

	private function calendar_source(): string {
		$path = dirname( __DIR__, 2 ) . self::CALENDAR_PATH;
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

	private function adjust_block( string $src ): string {
		$pos = strpos( $src, 'public static function adjust_cart_item_price_for_deposit(' );
		$this->assertNotFalse( $pos, 'adjust_cart_item_price_for_deposit debe existir.' );
		$end = strpos( $src, 'public static function display_cart_booking_data(', $pos );
		$this->assertNotFalse( $end );
		return substr( $src, $pos, $end - $pos );
	}

	private function from_order_block( string $src ): string {
		$pos = strpos( $src, 'public static function create_booking_from_order(' );
		$this->assertNotFalse( $pos, 'create_booking_from_order debe existir.' );
		return substr( $src, $pos, 4000 );
	}

	/** @test */
	public function test_capture_validates_dates_strictly(): void {
		$block = $this->capture_block( $this->calendar_source() );

		$this->assertStringContainsString(
			"'/^\d{4}-\d{2}-\d{2}$/'",
			$block,
			'BC-C1: formato Y-m-d estricto (el input del comprador es cliente-controlado).'
		);
		$this->assertStringContainsString(
			'no puede ser en el pasado',
			$block,
			'BC-C1: check-in en el pasado rechazado en add-to-cart.'
		);
		$this->assertStringContainsString(
			'posterior al check-in',
			$block,
			'BC-C1: check-out <= check-in rechazado en add-to-cart.'
		);
	}

	/** @test */
	public function test_capture_enforces_min_max_nights(): void {
		$block = $this->capture_block( $this->calendar_source() );

		$this->assertStringContainsString(
			'_ltms_min_nights',
			$block,
			'BC-C1: mínimo de noches del producto aplicado server-side.'
		);
		$this->assertStringContainsString(
			'_ltms_max_nights',
			$block,
			'BC-C1: máximo de noches del producto aplicado server-side.'
		);
	}

	/** @test */
	public function test_total_is_computed_server_side_and_stored_in_cart_item(): void {
		$block = $this->capture_block( $this->calendar_source() );

		$this->assertStringContainsString(
			'LTMS_Booking_Season_Manager::calculate_total( $base_price, $product_id, $checkin, $checkout )',
			$block,
			'BC-C2: total autoritativo = noches × precio con temporadas, calculado server-side.'
		);
		$this->assertStringContainsString(
			"_ltms_total_price",
			$block,
			'BC-C2: el total debe guardarse en el cart item para el cobro.'
		);
		$this->assertStringContainsString(
			'_ltms_nights',
			$block,
			'BC-C2: las noches calculadas server-side se persisten.'
		);
	}

	/** @test */
	public function test_cart_charge_uses_server_total_and_full_mode_charges_stay_total(): void {
		$block = $this->adjust_block( $this->calendar_source() );

		$this->assertStringContainsString(
			"_ltms_total_price",
			$block,
			'BC-C2: el cobro (deposit/reserve_only/full) debe usar el total server-side.'
		);
		$this->assertStringContainsString(
			"\$product->set_price( \$total_price );",
			$block,
			'Modo full: cobrar el total de la estadía (noches × precio), no 1 noche.'
		);
	}

	/** @test */
	public function test_order_creation_recomputes_authoritative_total(): void {
		$src = file_get_contents( dirname( __DIR__, 2 ) . self::MANAGER_PATH );
		$block = $this->from_order_block( $src );

		$this->assertStringContainsString(
			'LTMS_Booking_Season_Manager::calculate_total(',
			$block,
			'BC-C3/BE2E-004: create_booking_from_order conserva el recálculo como fallback (items legacy sin meta de dinero).'
		);
		$this->assertStringContainsString(
			'$authoritative_total',
			$block,
			'El total autoritativo debe usarse en create_booking.'
		);
		// BE2E-004 (AUDIT-BOOKING-E2E-2026-12-28): el total que el comprador VIO
		// Y PAGÓ (persistido del carrito en el order item) tiene prioridad sobre
		// el recálculo — si el vendor cambia el precio entre add-to-cart y
		// checkout, el booking debe reflejar lo cobrado, no el precio nuevo.
		$meta_pos = strpos( $block, "_ltms_total_price" );
		$recalc_pos = strpos( $block, 'LTMS_Booking_Season_Manager::calculate_total(' );
		$this->assertNotFalse( $meta_pos );
		$this->assertNotFalse( $recalc_pos );
		$this->assertLessThan(
			$recalc_pos,
			$meta_pos,
			'BE2E-004: el meta del order item (_ltms_total_price) debe evaluarse ANTES que el recálculo con el precio actual del producto.'
		);
	}

	/** @test */
	public function test_season_manager_is_nights_times_price(): void {
		// Regresión: calculate_total debe multiplicar por noches (proportional test
		// ya existe en SeasonManagerTest — verificar que el método se usa en el
		// REST de precios para que el widget muestre lo mismo que se cobra).
		$src = $this->calendar_source();
		$this->assertStringContainsString(
			'LTMS_Booking_Season_Manager::calculate_total( $base, $product_id, $checkin_date, $checkout_date )',
			$src,
			'El REST de precios debe usar el mismo cálculo server-side (display = cobro).'
		);
	}
}
