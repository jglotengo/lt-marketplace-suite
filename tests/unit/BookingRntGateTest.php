<?php
/**
 * BookingRntGateTest — BT-001/BT-002 (AUDIT-BOOKING-TURISMO-E2E-2026-12-19)
 *
 * Verifica (a nivel source, patrón AuditCiclo*) que el gate RNT FONTUR y la
 * validación RC estén cableados en AMBOS flujos de producto del vendor
 * (create_product y update_product de LTMS_Products_Ajax):
 *
 * 1. can_publish_accommodation() se llama en create y update (el gate era
 *    código muerto: REG-02 la endureció pero nadie la invocaba — un vendor de
 *    turismo podía publicar alojamiento sin RNT, violando Ley 2068/2020).
 * 2. El gate fuerza status='pending' (fail-closed por defecto; el admin puede
 *    relajarlo vía ltms_booking_rnt_required para staging).
 * 3. El gate aplica solo a booking_type='accommodation' (RNT es de hospedaje).
 * 4. validate_rc_insurance() está wireada en ambos flujos (el hook
 *    woocommerce_process_product_meta no dispara en el flujo AJAX del vendor).
 * 5. La respuesta JSON expone rnt_gate con mensaje de Ley 2068/2020.
 * 6. El gate se salta con ltms_booking_rnt_required=false (staging).
 *
 * @covers LTMS_Products_Ajax
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers LTMS_Products_Ajax
 */
class BookingRntGateTest extends TestCase {

	private const AJAX_PATH = '/includes/frontend/class-ltms-products-ajax.php';

	private function ajax_source(): string {
		$path = dirname( __DIR__, 2 ) . self::AJAX_PATH;
		$this->assertFileExists( $path, 'LTMS_Products_Ajax debe existir.' );
		return (string) file_get_contents( $path );
	}

	private function create_block( string $src ): string {
		$pos = strpos( $src, 'public function create_product()' );
		$this->assertNotFalse( $pos, 'create_product debe existir.' );
		return substr( $src, $pos, 4000 );
	}

	private function update_block( string $src ): string {
		$pos = strpos( $src, 'public function update_product()' );
		$this->assertNotFalse( $pos, 'update_product debe existir.' );
		return substr( $src, $pos, 6000 );
	}

	/** @test */
	public function test_rnt_gate_wired_in_create_product(): void {
		$block = $this->create_block( $this->ajax_source() );

		$this->assertStringContainsString(
			"LTMS_Business_Tourism_Compliance::can_publish_accommodation(",
			$block,
			'BT-001: create_product debe invocar el gate RNT (era código muerto).'
		);
		$this->assertStringContainsString(
			"\$booking_type_pre === 'accommodation'",
			$block,
			'El gate aplica solo a alojamiento (RNT es de hospedaje, Ley 2068/2020).'
		);
		$this->assertStringContainsString(
			"\$status    = 'pending';",
			$block,
			'Sin RNT verificado el producto se fuerza a pending (fail-closed).'
		);
	}

	/** @test */
	public function test_rnt_gate_wired_in_update_product(): void {
		$block = $this->update_block( $this->ajax_source() );

		$this->assertStringContainsString(
			"LTMS_Business_Tourism_Compliance::can_publish_accommodation(",
			$block,
			'BT-001: update_product debe invocar el gate RNT (re-publicar también pasa por el gate).'
		);
		$this->assertStringContainsString(
			"get_post_meta( \$product_id, '_ltms_product_type', true )",
			$block,
			'El gate en update debe cubrir bookings ya creados aunque el POST no traiga product_type.'
		);
	}

	/** @test */
	public function test_rnt_gate_respects_admin_relaxation_config(): void {
		// REG-02: el default exige RNT; solo ltms_booking_rnt_required=false
		// (staging) lo relaja. El flag vive dentro de can_publish_accommodation().
		$src = $this->ajax_source();
		$this->assertStringNotContainsString(
			"ltms_booking_rnt_required",
			$src,
			'La política de RNT requerido vive SOLO en can_publish_accommodation() — duplicarla aquí permitiría derivas.'
		);

		$compliance = file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-tourism-compliance.php' );
		$this->assertStringContainsString( "ltms_booking_rnt_required', true", $compliance, 'El default debe exigir RNT (true).' );
	}

	/** @test */
	public function test_rc_insurance_validation_wired_in_both_flows(): void {
		$src = $this->ajax_source();

		$this->assertSame(
			2,
			substr_count( $src, 'LTMS_Tourism_Compliance_Ext::validate_rc_insurance(' ),
			'BT-002: validate_rc_insurance debe wirearse en create y update (el hook woocommerce_process_product_meta no dispara en el flujo AJAX del vendor).'
		);
	}

	/** @test */
	public function test_response_exposes_rnt_gate_flag_and_law_message(): void {
		$src = $this->ajax_source();

		$this->assertSame( 2, substr_count( $src, "'rnt_gate'" ), 'create y update deben exponer rnt_gate en la respuesta.' );
		$this->assertGreaterThanOrEqual( 2, substr_count( $src, 'Ley 2068/2020' ), 'El mensaje debe citar la ley (claridad para el vendor).' );
		$this->assertSame( 2, substr_count( $src, 'Registro Nacional de Turismo' ), 'El mensaje debe indicar dónde subir el RNT.' );
	}

	/** @test */
	public function test_gate_class_still_enforces_default_required(): void {
		$compliance = file_get_contents( dirname( __DIR__, 2 ) . '/includes/business/class-ltms-business-tourism-compliance.php' );

		$this->assertStringContainsString(
			"can_publish_accommodation",
			$compliance,
			'El método del gate debe existir.'
		);
		$this->assertStringContainsString(
			"'verified' === \$record['status']",
			$compliance,
			'Solo status verified habilita publicación de alojamiento.'
		);
	}
}
