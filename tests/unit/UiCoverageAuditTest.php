<?php
/**
 * UiCoverageAuditTest — UI-COVERAGE-AUDIT-001 / ciclo UI-COVERAGE-002.
 *
 * Verifica los fixes del ciclo de cobertura backend↔UI (2027-01-01): el
 * auditoría encontró ~45 acciones AJAX y ~12 endpoints REST registrados SIN
 * ningún consumidor en vistas/JS/templates. Este archivo cubre los fixes P1/P2
 * aplicados (patrón source-based del repo — lección #272: el contrato
 * vista↔handler se documenta con verificación de wiring).
 *
 *  - UI-COV-A (P1): panel de brechas de datos con su formulario sin wiring al
 *    handler wp_ajax_ltms_register_breach (el form hacía submit GET inútil) —
 *    el deber legal de registro de brechas (GDPR art. 33 / Ley 1581 art. 22 /
 *    LFPDPPP art. 20) no era operable desde wp-admin. Fix: JS inline que
 *    publica al handler con nonce. Además: botones de rotación de clave
 *    (ltms_rotate_encryption_key) y capacitación (ltms_mark_training_complete)
 *    añadidos al panel "Protección de Datos", y ambos submenús movidos del
 *    padre inexistente 'ltms' a 'ltms-dashboard' (menú standalone fantasma).
 *  - UI-COV-B (P1): ajax_respond_pqr() existía sin NINGÚN caller — las PQRs
    *  radicadas (REST /pqr) no podían responderse/cerrarse desde wp-admin.
 *    Fix: página admin ltms-pqr con listado por SLA + formulario que llama al
 *    handler existente.
 *  - UI-COV-C (P1): endpoints REST ARCO /privacy/export y
 *    /personal-data-access-log sin punto de entrada UI — el titular no podía
 *    ejercer portabilidad ni consultar su bitácora. Fix: sección ARCO en
 *    Mi Cuenta con fetch + X-WP-Nonce (la autenticación cookie de REST exige
 *    nonce — un <a href> directo responde 403 rest_cookie_invalid_nonce).
 *  - UI-COV-D (P2): LTMS_Admin_Bookings registraba Reservas/Calendario/Turismo
 *    bajo el padre inexistente 'lt-marketplace-suite' (menú standalone) y con
 *    slugs duplicados vs LTMS_Admin — dedup: LTMS_Admin_Bookings es dueño de
 *    las 3 páginas bajo ltms-dashboard; el registry de LTMS_Admin ya no las
 *    duplica ni conserva render callbacks muertos.
 *
 * @package LTMS\Tests\Unit
 * @group   ui-coverage
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

final class UiCoverageAuditTest extends LTMS_Unit_Test_Case {

	private const DATA_PROTECTION_PATH = __DIR__ . '/../../includes/business/class-ltms-data-protection-compliance.php';
	private const AUTHORITIES_PATH     = __DIR__ . '/../../includes/business/class-ltms-authorities-compliance.php';
	private const GUARDIAN_PATH        = __DIR__ . '/../../includes/business/class-ltms-compliance-guardian.php';
	private const ADMIN_BOOKINGS_PATH  = __DIR__ . '/../../includes/admin/class-ltms-admin-bookings.php';
	private const ADMIN_PATH           = __DIR__ . '/../../includes/admin/class-ltms-admin.php';

	// ====================================================================
	//  UI-COV-A (P1) — panel de brechas + rotación de clave + capacitación
	// ====================================================================

	public function test_breach_panel_form_wires_ajax_register_breach(): void {
		$source = file_get_contents( self::DATA_PROTECTION_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			'id="ltms-breach-form"',
			$source,
			'UI-COV-A: el panel de brechas debe renderizar el formulario #ltms-breach-form.'
		);
		$this->assertStringContainsString(
			"body.append( 'action', 'ltms_register_breach' )",
			$source,
			'UI-COV-A: el formulario de brechas debe publicar a wp_ajax_ltms_register_breach — antes hacía submit GET sin handler y el registro de brechas (GDPR art. 33 / Ley 1581 art. 22) no era operable.'
		);
		$this->assertStringContainsString(
			"wp_create_nonce( 'ltms_admin_nonce' )",
			$source,
			'UI-COV-A: el fetch del formulario debe llevar nonce ltms_admin_nonce (el handler lo exige fail-closed).'
		);
		$this->assertMatchesRegularExpression(
			"#\[ 'description', 'severity', 'affected_count', 'data_types' \]#",
			$source,
			'UI-COV-A: el JS debe enviar exactamente los campos que ajax_register_breach() sanitiza.'
		);
	}

	public function test_data_protection_panels_registered_under_ltms_dashboard(): void {
		$source = file_get_contents( self::DATA_PROTECTION_PATH );
		$this->assertNotFalse( $source );

		$this->assertSame(
			0,
			preg_match( "#add_submenu_page\(\s*'ltms',#", $source ),
			"UI-COV-A: ningún submenú de Data_Protection debe registrarse bajo el padre inexistente 'ltms' (creaba menús standalone en wp-admin)."
		);
		$this->assertSame(
			2,
			preg_match_all( "#add_submenu_page\(\s*'ltms-dashboard',#", $source ),
			'UI-COV-A: Protección de Datos y Brechas de Datos deben quedar bajo el menú principal ltms-dashboard.'
		);
	}

	public function test_data_protection_panel_wires_rotate_key_and_training(): void {
		$source = file_get_contents( self::DATA_PROTECTION_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_rotate_encryption_key'",
			$source,
			'UI-COV-A: el panel Protección de Datos debe exponer el botón que llama a wp_ajax_ltms_rotate_encryption_key (HD-9 era admin tool sin UI).'
		);
		$this->assertStringContainsString(
			"'ltms_mark_training_complete'",
			$source,
			'UI-COV-A: el panel debe exponer el botón que llama a wp_ajax_ltms_mark_training_complete (HD-11 sin trigger).'
		);
		$this->assertStringContainsString(
			'ltms_last_key_rotation',
			$source,
			'UI-COV-A: el panel debe mostrar la fecha de la última rotación de clave (contrato HD-9).'
		);
	}

	// ====================================================================
	//  UI-COV-B (P1) — panel admin de PQRs
	// ====================================================================

	public function test_pqr_admin_page_registers_and_wires_respond_handler(): void {
		$source = file_get_contents( self::AUTHORITIES_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"add_action( 'admin_menu', [ __CLASS__, 'register_pqr_admin_page' ] )",
			$source,
			'UI-COV-B: la clase debe registrar el panel PQR vía admin_menu.'
		);
		$this->assertStringContainsString(
			"'ltms-pqr'",
			$source,
			'UI-COV-B: el panel PQR debe vivir bajo el slug ltms-pqr dentro de ltms-dashboard.'
		);
		$this->assertStringContainsString(
			"add_submenu_page(\n            'ltms-dashboard',",
			$source,
			'UI-COV-B: el submenú PQR debe registrarse bajo ltms-dashboard (padre real del menú del plugin).'
		);
		$this->assertStringContainsString(
			"body.append( 'action', 'ltms_respond_pqr' )",
			$source,
			'UI-COV-B: el formulario de respuesta debe llamar al handler existente wp_ajax_ltms_respond_pqr — sin esto las PQRs radicadas no se podían cerrar (Ley 1480/2011 art. 53).'
		);
		$this->assertMatchesRegularExpression(
			"#\\\$table = \\\$wpdb->prefix \. 'lt_pqr_requests';#",
			$source,
			'UI-COV-B: el panel debe listar las PQRs reales de la tabla lt_pqr_requests.'
		);
		$this->assertStringContainsString(
			'ORDER BY sla_deadline ASC',
			$source,
			'UI-COV-B: el listado debe priorizar las PQRs más próximas a vencer de SLA.'
		);
		$this->assertStringContainsString(
			"add_action( 'wp_ajax_ltms_respond_pqr', [ __CLASS__, 'ajax_respond_pqr' ] )",
			$source,
			'UI-COV-B: el handler AJAX existente debe seguir registrado (el panel lo consume, no lo reemplaza).'
		);
	}

	// ====================================================================
	//  UI-COV-C (P1) — sección ARCO en Mi Cuenta
	// ====================================================================

	public function test_arco_section_hooks_into_my_account_with_rest_nonce(): void {
		$source = file_get_contents( self::GUARDIAN_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"add_action( 'woocommerce_edit_account_form', [ __CLASS__, 'render_arco_privacy_section' ], 20 )",
			$source,
			'UI-COV-C: la sección ARCO debe engancharse a Mi Cuenta (woocommerce_edit_account_form) — los endpoints ARCO existían sin punto de entrada UI.'
		);
		$this->assertStringContainsString(
			"rest_url( 'ltms/v1/privacy/export' )",
			$source,
			'UI-COV-C: la portabilidad debe consumir el endpoint /privacy/export existente.'
		);
		$this->assertStringContainsString(
			"rest_url( 'ltms/v1/personal-data-access-log' )",
			$source,
			'UI-COV-C: la bitácora de accesos (Ley 1581 art. 8 lit. h) debe consumir el endpoint existente.'
		);
		$this->assertStringContainsString(
			"wp_create_nonce( 'wp_rest' )",
			$source,
			'UI-COV-C: el fetch REST debe llevar X-WP-Nonce — la auth cookie de la REST API la exige y un <a href> directo responde 403 rest_cookie_invalid_nonce.'
		);
		$this->assertStringContainsString(
			"'X-WP-Nonce': nonce",
			$source,
			'UI-COV-C: el header de nonce REST debe enviarse en el fetch.'
		);
	}

	// ====================================================================
	//  UI-COV-D (P2) — dedup de menú Reservas/Calendario/Turismo
	// ====================================================================

	public function test_bookings_pages_owned_by_admin_bookings_under_ltms_dashboard(): void {
		$bookings = file_get_contents( self::ADMIN_BOOKINGS_PATH );
		$this->assertNotFalse( $bookings );

		$this->assertStringNotContainsString(
			"'lt-marketplace-suite',",
			$bookings,
			"UI-COV-D: el padre 'lt-marketplace-suite' no es el slug real del menú principal — generaba un menú standalone 'Reservas' en wp-admin."
		);
		$this->assertSame(
			3,
			preg_match_all( "#add_submenu_page\( 'ltms-dashboard',#", $bookings ),
			'UI-COV-D: LTMS_Admin_Bookings debe registrar sus 3 páginas (Reservas, Calendario, Turismo) bajo ltms-dashboard.'
		);
	}

	public function test_admin_registry_no_longer_duplicates_bookings_and_tourism(): void {
		$admin = file_get_contents( self::ADMIN_PATH );
		$this->assertNotFalse( $admin );

		$this->assertStringNotContainsString(
			"'slug'       => 'ltms-bookings',",
			$admin,
			'UI-COV-D: el registry de LTMS_Admin ya no debe duplicar ltms-bookings (dueño: LTMS_Admin_Bookings).'
		);
		$this->assertStringNotContainsString(
			"'slug'       => 'ltms-tourism',",
			$admin,
			'UI-COV-D: el registry de LTMS_Admin ya no debe duplicar ltms-tourism (dueño: LTMS_Admin_Bookings con slug ltms-tourism-compliance).'
		);
		$this->assertStringNotContainsString(
			'function render_bookings',
			$admin,
			'UI-COV-D: el render callback muerto render_bookings() debe eliminarse (código muerto prohibido por trazabilidad).'
		);
		$this->assertStringNotContainsString(
			'function render_tourism',
			$admin,
			'UI-COV-D: el render callback muerto render_tourism() debe eliminarse.'
		);
	}
}
