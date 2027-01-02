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
	private const BOOKINGS_VIEW_PATH   = __DIR__ . '/../../includes/admin/views/html-admin-bookings.php';
	private const REDI_VIEW_PATH       = __DIR__ . '/../../includes/admin/views/html-admin-redi.php';
	private const PRIVACY_SECTION_PATH = __DIR__ . '/../../includes/admin/views/settings/section-privacy.php';
	private const TOTP_PATH            = __DIR__ . '/../../includes/core/class-ltms-totp-2fa.php';
	private const FISCAL_MX_VIEW_PATH  = __DIR__ . '/../../includes/admin/views/html-admin-fiscal-mexico.php';
	private const MARKETING_VIEW_PATH  = __DIR__ . '/../../includes/admin/views/html-admin-marketing.php';
	private const FINTECH_PATH         = __DIR__ . '/../../includes/business/class-ltms-fintech-compliance.php';
	private const TOURISM_VIEW_PATH    = __DIR__ . '/../../includes/admin/views/html-admin-tourism-compliance.php';
	private const TOURISM_EXT_PATH     = __DIR__ . '/../../includes/business/class-ltms-tourism-compliance-ext.php';
	private const FISCAL_CO_VIEW_PATH  = __DIR__ . '/../../includes/admin/views/html-admin-fiscal-colombia.php';
	private const DEPOSITS_PATH        = __DIR__ . '/../../includes/admin/class-ltms-admin-deposits.php';
	private const SECURITY_VIEW_PATH   = __DIR__ . '/../../includes/admin/views/html-admin-security.php';
	private const AVEONLINE_GUIAS_PATH     = __DIR__ . '/../../includes/business/class-ltms-business-aveonline-guias.php';
	private const AVEONLINE_AGENTS_PATH    = __DIR__ . '/../../includes/business/class-ltms-business-aveonline-agents.php';
	private const AVEONLINE_RELATIONS_PATH = __DIR__ . '/../../includes/business/class-ltms-business-aveonline-shipment-relations.php';
	private const AVEONLINE_TRACKING_PATH  = __DIR__ . '/../../includes/business/class-ltms-aveonline-tracking-cron.php';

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

	// ====================================================================
	//  UI-COV-E (P2) — ciclo de vida de reservas en el admin bookings
	// ====================================================================

	public function test_bookings_view_wires_lifecycle_actions(): void {
		$source = file_get_contents( self::BOOKINGS_VIEW_PATH );
		$this->assertNotFalse( $source );

		foreach ( [ 'ltms_booking_confirm', 'ltms_booking_check_in', 'ltms_booking_check_out', 'ltms_booking_complete' ] as $action ) {
			$this->assertStringContainsString(
				$action,
				$source,
				"UI-COV-E: la vista de reservas debe exponer el botón para {$action} — los handlers existían sin NINGÚN caller y el admin solo podía cancelar."
			);
		}
		$this->assertStringContainsString(
			"wp_create_nonce( 'ltms_dashboard_nonce' )",
			$source,
			'UI-COV-E: los handlers del ciclo de vida exigen nonce ltms_dashboard_nonce (fail-closed).'
		);
		$this->assertStringContainsString(
			"data-action",
			$source,
			'UI-COV-E: los botones deben llevar el nombre del action en data-action para el dispatcher JS.'
		);
	}

	// ====================================================================
	//  UI-COV-F (P2) — export de comisiones ReDi
	// ====================================================================

	public function test_redi_view_wires_commissions_export(): void {
		$source = file_get_contents( self::REDI_VIEW_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_export_redi_commissions'",
			$source,
			'UI-COV-F: la pestaña comisiones ReDi debe exponer el botón que llama al handler existente (CSV base64 → descarga).'
		);
		$this->assertStringContainsString(
			'ltms-redi-export-commissions',
			$source,
			'UI-COV-F: el botón de export debe existir en el DOM de la vista.'
		);
	}

	// ====================================================================
	//  UI-COV-G (P3) — retención: sweep manual + refresh de estado
	// ====================================================================

	public function test_privacy_section_wires_manual_sweep_and_status(): void {
		$source = file_get_contents( self::PRIVACY_SECTION_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_retention_manual_sweep'",
			$source,
			'UI-COV-G: el sweep manual (ltms_retention_manual_sweep) debe tener botón en la sección de privacidad — era handler AJAX sin caller.'
		);
		$this->assertStringContainsString(
			"'ltms_retention_status'",
			$source,
			'UI-COV-G: el reporte de estado (ltms_retention_status) debe ser consultable desde la UI.'
		);
		$this->assertStringContainsString(
			"wp_create_nonce( 'ltms_admin_nonce' )",
			$source,
			'UI-COV-G: el sweep exige nonce ltms_admin_nonce (distinto del ltms_retention_nonce de la política).'
		);
	}

	// ====================================================================
	//  UI-COV-H (P3) — 2FA admin reset en el perfil de usuario
	// ====================================================================

	public function test_totp_profile_section_wires_admin_reset(): void {
		$source = file_get_contents( self::TOTP_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"add_action( 'edit_user_profile', [ __CLASS__, 'render_admin_2fa_section' ] )",
			$source,
			'UI-COV-H: el reset administrativo de 2FA debe tener sección en el perfil del usuario (admin editando a otro).'
		);
		$this->assertMatchesRegularExpression(
			"#function render_admin_2fa_section\( \\\\WP_User \\\$profile_user \): void \{[\s\S]*current_user_can\( 'manage_options' \)#",
			$source,
			'UI-COV-H: la sección debe renderizar solo para manage_options (guard servidor, no solo botón deshabilitado).'
		);
		$this->assertStringContainsString(
			"'ltms_admin_reset_2fa'",
			$source,
			'UI-COV-H: el botón debe llamar al handler existente wp_ajax_ltms_admin_reset_2fa (P2-18, lost phone recovery).'
		);
		$this->assertStringContainsString(
			'disabled( \'yes\' !== (string) $enabled )',
			$source,
			'UI-COV-H: el botón de reset debe estar deshabilitado si el usuario nunca enroló 2FA.'
		);
	}

	// ====================================================================
	//  UI-COV-I (P2) — reporte SAT Art. 30-B en Fiscal México
	// ====================================================================

	public function test_fiscal_mx_view_wires_sat_report_ajax(): void {
		$source = file_get_contents( self::FISCAL_MX_VIEW_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_generate_sat_report'",
			$source,
			'UI-COV-I: el botón del reporte SAT debe llamar al handler AJAX existente — el submit clásico name=ltms_sat_report no tenía NINGÚN procesador PHP.'
		);
		$this->assertStringNotContainsString(
			'name="ltms_sat_report"',
			$source,
			'UI-COV-I: el submit clásico muerto debe eliminarse (POST sin handler = botón roto).'
		);
		$this->assertStringContainsString(
			"wp_create_nonce( 'ltms_admin_nonce' )",
			$source,
			'UI-COV-I: el fetch SAT debe llevar nonce ltms_admin_nonce (fail-closed del handler).'
		);
	}

	// ====================================================================
	//  UI-COV-J (P2) — MLM: reporte anual + alertas antipirámide
	// ====================================================================

	public function test_marketing_view_wires_mlm_report_and_pyramid_alerts(): void {
		$source = file_get_contents( self::MARKETING_VIEW_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_generate_mlm_report'",
			$source,
			'UI-COV-J: la sección MLM de Marketing debe exponer el reporte anual (handler sin caller).'
		);
		$this->assertStringContainsString(
			"'ltms_view_pyramid_alerts'",
			$source,
			'UI-COV-J: las alertas antipirámide (lt_anti_pyramid_alerts) deben ser consultables desde la UI.'
		);
		$this->assertStringContainsString(
			'ltms-mlm-report-btn',
			$source,
			'UI-COV-J: el botón de reporte debe existir en el DOM.'
		);
	}

	// ====================================================================
	//  UI-COV-K (P2) — reporte SOS (PLD) en el panel Fintech
	// ====================================================================

	public function test_fintech_panel_wires_sos_report(): void {
		$source = file_get_contents( self::FINTECH_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_generate_sos_report'",
			$source,
			'UI-COV-K: el panel Fintech debe exponer el botón del reporte SOS/PLD — el handler (nonce ltms_ft_nonce) no tenía UI.'
		);
		$this->assertGreaterThanOrEqual(
			1,
			substr_count( $source, "wp_create_nonce( 'ltms_ft_nonce' )" ),
			'UI-COV-K: el botón del panel debe crear el nonce ltms_ft_nonce que el handler verifica fail-closed.'
		);
	}

	// ====================================================================
	//  UI-COV-L/M (P2) — reporte FONTUR + despublicar verify_rnt_manual
	// ====================================================================

	public function test_tourism_view_wires_fontur_report(): void {
		$source = file_get_contents( self::TOURISM_VIEW_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_generate_fontur_report'",
			$source,
			'UI-COV-L: la vista Turismo debe exponer el reporte FONTUR mensual (NT-6, handler sin caller).'
		);
	}

	public function test_duplicate_verify_rnt_manual_is_unpublished(): void {
		$source = file_get_contents( self::TOURISM_EXT_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringNotContainsString(
			'ltms_verify_rnt_manual',
			$source,
			'UI-COV-M: verify_rnt_manual duplicaba exactamente ltms_admin_verify_rnt (consumido por la vista Turismo) — código muerto prohibido por trazabilidad.'
		);
		$this->assertStringNotContainsString(
			'function ajax_verify_rnt_manual',
			$source,
			'UI-COV-M: el método muerto debe eliminarse en el mismo commit que su registro.'
		);
	}

	// ====================================================================
	//  UI-COV-N (P3) — doc de rutas ARCO /arco/* → /privacy/*
	// ====================================================================

	public function test_privacy_section_documents_real_arco_routes(): void {
		$source = file_get_contents( self::PRIVACY_SECTION_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringNotContainsString(
			'ltms/v1/arco/',
			$source,
			'UI-COV-N: la doc debe referenciar las rutas REALES (/privacy/*, registradas en LTMS_Compliance_Guardian) — /arco/* no existe.'
		);
		$this->assertStringContainsString(
			'ltms/v1/privacy/access',
			$source,
			'UI-COV-N: debe documentar GET /privacy/access con el método HTTP real.'
		);
		$this->assertStringContainsString(
			'DELETE /wp-json/ltms/v1/privacy/cancel',
			$source,
			'UI-COV-N: la cancelación ARCO es DELETE (método real de la ruta), no POST.'
		);
	}

	// ====================================================================
	//  UI-COV-O (P2) — credenciales SAT/DIAN + certs retención en Fiscal CO
	// ====================================================================

	public function test_fiscal_co_view_wires_credentials_and_withholding_certs(): void {
		$source = file_get_contents( self::FISCAL_CO_VIEW_PATH );
		$this->assertNotFalse( $source );

		foreach ( [ 'ltms_generate_fiscal_credentials', 'ltms_list_fiscal_credentials', 'ltms_revoke_fiscal_credentials', 'ltms_generate_withholding_cert', 'ltms_download_withholding_cert' ] as $action ) {
			$this->assertStringContainsString(
				$action,
				$source,
				"UI-COV-O: la vista Fiscal CO debe wirear {$action} — los handlers de acceso en línea SAT/DIAN (NF-3) y certs de retención existían sin NINGÚN caller."
			);
		}
		$this->assertStringContainsString(
			"wp_create_nonce( 'ltms_admin_nonce' )",
			$source,
			'UI-COV-O: los handlers exigen nonce ltms_admin_nonce fail-closed.'
		);
		$this->assertStringContainsString(
			'password',
			$source,
			'UI-COV-O: la respuesta de generación de credencial expone la contraseña una sola vez — la UI debe mostrarla con aviso de copiado.'
		);
	}

	// ====================================================================
	//  UI-COV-P (P3) — ltms-pci-dss bajo el menú principal
	// ====================================================================

	public function test_pci_dss_panel_registered_under_ltms_dashboard(): void {
		$source = file_get_contents( self::FINTECH_PATH );
		$this->assertNotFalse( $source );

		$this->assertDoesNotMatchRegularExpression(
			"#add_submenu_page\(\s*'ltms',#",
			$source,
			"UI-COV-P: el panel PCI DSS no debe registrarse bajo el padre inexistente 'ltms' (menú standalone en wp-admin)."
		);
		$this->assertStringContainsString(
			"add_submenu_page(\n            'ltms-dashboard',",
			$source,
			'UI-COV-P: el panel PCI DSS debe quedar bajo ltms-dashboard (mismo patrón UI-COV-A/D).'
		);
	}

	// ====================================================================
	//  UI-COV-Q (P2) — pestaña Incidencias ReDi en el admin
	// ====================================================================

	public function test_redi_view_wires_incidents_tab_to_change_status_handler(): void {
		$source = file_get_contents( self::REDI_VIEW_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_admin_change_incident'",
			$source,
			'UI-COV-Q: el panel de incidencias debe llamar a wp_ajax_ltms_admin_change_incident — el handler existía sin NINGÚN caller y las incidencias no se podían gestionar desde wp-admin.'
		);
		$this->assertStringContainsString(
			"wp_create_nonce( 'ltms_dashboard_nonce' )",
			$source,
			'UI-COV-Q: el handler exige nonce ltms_dashboard_nonce (defense-in-depth RD-4 en change_status).'
		);
		$this->assertMatchesRegularExpression(
			'#FROM `\{\$incidents_table\}` \{\$where_sql\} ORDER BY sla_due_at ASC#',
			$source,
			'UI-COV-Q: el listado debe priorizar las incidencias más próximas a vencer de SLA.'
		);
		$this->assertStringContainsString(
			"investigating",
			$source,
			'UI-COV-Q: los estados deben cubrir la lista canónica STATUSES del handler (open/investigating/escalated/resolved/closed).'
		);
		$this->assertStringContainsString(
			'incidents',
			$source,
			'UI-COV-Q: la pestaña incidents debe estar permitida en el allowlist de tabs.'
		);
	}

	// ====================================================================
	//  UI-COV-R/S/T (P3) — detalle depósitos, fix caps, árbol MLM
	// ====================================================================

	public function test_deposits_page_wires_get_deposit_modal(): void {
		$source = file_get_contents( self::DEPOSITS_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_get_deposit'",
			$source,
			'UI-COV-R: la página de depósitos debe exponer el botón Ver que llama a wp_ajax_ltms_get_deposit — el handler existía sin NINGÚN caller.'
		);
		$this->assertStringContainsString(
			'ltms-deposit-detail-modal',
			$source,
			'UI-COV-R: el modal de detalle debe existir en el DOM de la página.'
		);
	}

	public function test_security_view_wires_fix_admin_caps(): void {
		$source = file_get_contents( self::SECURITY_VIEW_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_fix_admin_caps'",
			$source,
			'UI-COV-S: la herramienta de restauración de capacidades debe tener botón en la página Seguridad — el handler estaba documentado para consola sin UI.'
		);
		$this->assertStringContainsString(
			'ltms-fix-caps-btn',
			$source,
			'UI-COV-S: el botón de restauración debe existir en el DOM.'
		);
	}

	public function test_marketing_view_wires_mlm_tree_viewer(): void {
		$source = file_get_contents( self::MARKETING_VIEW_PATH );
		$this->assertNotFalse( $source );

		$this->assertStringContainsString(
			"'ltms_get_mlm_tree_data'",
			$source,
			'UI-COV-T: la sección MLM debe exponer el visor del árbol de referidos por vendor (handler sin caller).'
		);
		$this->assertStringContainsString(
			'ltms-mlm-tree-btn',
			$source,
			'UI-COV-T: el botón del árbol debe existir en el DOM.'
		);
	}

	// ====================================================================
	//  UI-COV-V (P2, decisión owner) — panel legacy Aveonline despublicado
	// ====================================================================

	/**
	 * UI-COV-V (UI-COVERAGE-009, decisión del owner 2027-01-01): el panel
	 * legacy de emisión manual de guías Aveonline fue DESPUBLICADO — wallet
	 * central + pagador platform hacen peligrosa la emisión self-service sin
	 * modelo de cobro por guía; el flujo soportado es Orden de Compra +
	 * recuperación + tracking cron/webhook. Los métodos ajax_* permanecen
	 * (lógica única, reactivable desde el historial git del init()).
	 */
	public function test_aveonline_legacy_panel_ajax_unpublished(): void {
		$legacy_actions = [
			'wp_ajax_ltms_aveonline_cotizar',
			'wp_ajax_ltms_aveonline_generar_guia',
			'wp_ajax_ltms_aveonline_mis_guias',
			'wp_ajax_ltms_aveonline_estado_guia',
			'wp_ajax_ltms_aveonline_reimprimir_guia',
			'wp_ajax_ltms_aveonline_solicitar_recogida',
			'wp_ajax_ltms_aveonline_recover_guide',
			'wp_ajax_ltms_aveonline_list_agents',
			'wp_ajax_ltms_aveonline_update_agent',
			'wp_ajax_ltms_aveonline_update_agent_status',
			'wp_ajax_ltms_aveonline_create_agent_user',
			'wp_ajax_ltms_aveonline_print_relation',
			'wp_ajax_ltms_aveonline_tracking_manual',
		];

		$sources = [
			file_get_contents( self::AVEONLINE_GUIAS_PATH )     ?: '',
			file_get_contents( self::AVEONLINE_AGENTS_PATH )    ?: '',
			file_get_contents( self::AVEONLINE_RELATIONS_PATH ) ?: '',
			file_get_contents( self::AVEONLINE_TRACKING_PATH )  ?: '',
		];

		foreach ( $legacy_actions as $action ) {
			foreach ( $sources as $source ) {
				$this->assertStringNotContainsString(
					$action,
					$source,
					"UI-COV-V: el entry point {$action} fue despublicado (decisión owner) — no debe re-registrarse sin nueva decisión de producto."
				);
			}
		}

		// La LÓGICA DE NEGOCIO debe seguir viva: notificación al ledger y
		// lectura de agentes para el parallel-quoter.
		$guias = file_get_contents( self::AVEONLINE_GUIAS_PATH ) ?: '';
		$this->assertStringContainsString(
			'public static function notify_shipment_created( int $order_id, string $tracking_number ): void',
			$guias,
			'UI-COV-V: notify_shipment_created (eslabón ledger) debe conservarse intacto.'
		);
		$this->assertStringContainsString(
			'public static function find_guide_by_order( int $order_id ): array',
			$guias,
			'UI-COV-V: find_guide_by_order (recuperación viva vía metabox devoluciones) debe conservarse.'
		);
		$agents = file_get_contents( self::AVEONLINE_AGENTS_PATH ) ?: '';
		$this->assertStringContainsString(
			'get_vendor_idagente',
			$agents,
			'UI-COV-V: la lectura de agentes (parallel-quoter) debe conservarse.'
		);
	}
}
