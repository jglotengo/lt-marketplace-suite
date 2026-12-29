<?php
/**
 * DeprisaAuditTest — AUDIT-DEPRISA-2026-12-28.
 *
 * Cubre los hallazgos del ciclo de auditoría del módulo Deprisa:
 *
 *  - DP-E2E-001 (P1): el gate `(bool) get_option( 'ltms_deprisa_enabled' )`
 *    trataba el valor legacy "no" (guardado en producción, verificado
 *    2026-12-28) como HABILITADO — el módulo estaba activo pese a estar
 *    deshabilitado (cron hourly, metabox, split). Fix: helper estricto
 *    ltms_deprisa_is_enabled() en el loader, usado por todos los gates.
 *  - DP-E2E-002 (P1): Devoluciones::cancelar() instanciaba la API con
 *    variables indefinidas → TypeError atrapado → la cancelación en Deprisa
 *    fallaba SIEMPRE y la guía de devolución quedaba activa (cobro continuo).
 *  - DP-E2E-003 (P2): on_order_processing generaba guías Deprisa para
 *    pedidos de Heka/Aveonline/Uber/99Envios (contradecía el intent
 *    declarado de AUDIT-SHIPPING-ENGINE #3; Deprisa no está registrado en
 *    checkout → has_deprisa siempre false).
 *  - DP-E2E-004 (P2, ~1,200 líneas): código muerto eliminado —
 *    LTMS_Deprisa_API (deprisa/, 947 líneas sin consumers), metabox legacy
 *    v1.8.0 (admin/) y LTMS_Deprisa_Shipping (business/, solo lo usaba el
 *    metabox muerto). Tags C33 migrados al cliente vivo (api/).
 *  - DP-E2E-005 (P3): el metabox leía $last['fechaEvento'] pero el cron
 *    persiste 'fecha_evento' — la fecha del último evento nunca se mostraba.
 *  - DP-E2E-006 (P3): save() de settings sin capability check.
 *
 * Patrón source-based (AuditCiclo/BC-C) — el harness de este módulo usa
 * requires eager + hooks que hace inviable el runtime aislado.
 *
 * @package LTMS\Tests\Unit
 * @group   deprisa
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

class DeprisaAuditTest extends TestCase {

	private const LOADER_PATH        = '/includes/deprisa/ltms-deprisa-loader.php';
	private const SPLIT_PATH         = '/includes/deprisa/class-ltms-deprisa-order-split.php';
	private const CRON_PATH          = '/includes/deprisa/class-ltms-deprisa-tracking-cron.php';
	private const METABOX_PATH       = '/includes/deprisa/class-ltms-deprisa-order-metabox.php';
	private const VENDOR_PATH        = '/includes/deprisa/class-ltms-deprisa-vendor-settings.php';
	private const DEVOLUCIONES_PATH  = '/includes/deprisa/class-ltms-deprisa-devoluciones.php';
	private const SETTINGS_PATH      = '/includes/settings/class-ltms-settings-deprisa.php';
	private const API_LIVE_PATH      = '/includes/api/class-ltms-api-deprisa.php';
	private const DEAD_API_PATH      = '/includes/deprisa/class-ltms-api-deprisa.php';
	private const DEAD_METABOX_PATH  = '/includes/admin/class-ltms-deprisa-order-metabox.php';
	private const DEAD_SHIPPING_PATH = '/includes/business/class-ltms-deprisa-shipping.php';
	private const PLUGIN_MAIN        = '/lt-marketplace-suite.php';

	private function source( string $rel ): string {
		$path = dirname( __DIR__, 2 ) . $rel;
		$this->assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	// ── DP-E2E-001: gate estricto de habilitación ─────────────────────────

	public function test_loader_defines_strict_enabled_helper(): void {
		$src = $this->source( self::LOADER_PATH );

		$this->assertStringContainsString(
			'function ltms_deprisa_is_enabled()',
			$src,
			'DP-E2E-001: el loader debe definir el helper estricto de habilitación.'
		);
		// Acepta únicamente true/1/'1'/'yes' — "no" (legacy en producción) NO.
		$this->assertStringContainsString(
			"\$v === true || \$v === 1 || \$v === '1' || \$v === 'yes'",
			$src,
			'DP-E2E-001: el helper solo debe aceptar true/1/\'1\'/\'yes\' — el valor legacy "no" debe quedar deshabilitado.'
		);
	}

	public function test_all_gates_use_the_strict_helper(): void {
		$gates = [
			self::SPLIT_PATH   => 'private static function is_enabled()',
			self::CRON_PATH    => 'public static function run()',
			self::METABOX_PATH => 'public static function register()',
			self::VENDOR_PATH  => 'public static function render_fields(',
			self::SETTINGS_PATH => 'public static function render(): void',
		];

		foreach ( $gates as $file => $anchor ) {
			$src  = $this->source( $file );
			$pos  = strpos( $src, $anchor );
			$this->assertNotFalse( $pos, basename( $file ) . ": anchor '{$anchor}' debe existir." );
			$block = substr( $src, $pos, 1600 );

			$this->assertStringContainsString(
				'ltms_deprisa_is_enabled',
				$block,
				basename( $file ) . ': el gate debe usar ltms_deprisa_is_enabled() (DP-E2E-001) — el cast (bool) trataba "no" como habilitado.'
			);
			$this->assertStringNotContainsString(
				"(bool) get_option( 'ltms_deprisa_enabled'",
				$block,
				basename( $file ) . ': el cast (bool) del legacy "no" debe desaparecer del gate (DP-E2E-001).'
			);
		}
	}

	// ── DP-E2E-002: cancelación de devolución llama a la API ──────────────

	public function test_devolucion_cancelar_has_no_undefined_variable_api_call(): void {
		$src = $this->source( self::DEVOLUCIONES_PATH );
		$pos = strpos( $src, 'public static function cancelar(' );
		$this->assertNotFalse( $pos, 'Devoluciones::cancelar debe existir.' );
		$end  = strpos( $src, 'private static function log_cancel_error(', $pos );
		$this->assertNotFalse( $end );
		$block = substr( $src, $pos, $end - $pos );

		// Dentro de cancelar() las variables correctas son $username_d/
		// $password_d/$sandbox_d — la instancia con $username/$password/
		// $sandbox (indefinidas en ese scope → TypeError atrapado) es el bug.
		$this->assertStringNotContainsString(
			'new LTMS_Api_Deprisa( $username, $password, $sandbox )',
			$block,
			'DP-E2E-002: la instancia con variables indefinidas (TypeError atrapado → cancelación API siempre fallaba) debe estar eliminada de cancelar().'
		);
		$this->assertStringContainsString(
			'new LTMS_Api_Deprisa( $username_d, $password_d, $sandbox_d )',
			$block,
			'DP-E2E-002: la instancia correcta (credenciales $username_d/$password_d/$sandbox_d) debe persistir.'
		);
	}

	// ── DP-E2E-003: split solo para pedidos con método Deprisa ────────────

	public function test_on_order_processing_requires_deprisa_method(): void {
		$src = $this->source( self::SPLIT_PATH );
		$pos = strpos( $src, 'public static function on_order_processing(' );
		$this->assertNotFalse( $pos );
		$block = substr( $src, $pos, (int) strpos( $src, 'public static function ajax_manual_split(', $pos ) - $pos );

		$this->assertStringContainsString(
			'if ( ! $has_deprisa ) {',
			$block,
			'DP-E2E-003: sin método Deprisa el split debe saltarse SIEMPRE (el intent de AUDIT-SHIPPING-ENGINE #3).'
		);
		$this->assertStringNotContainsString(
			'(not Deprisa)',
			$block,
			'DP-E2E-003: el log del bloque permisivo ("order uses {method} (not Deprisa)") debe haber desaparecido (Heka/Aveonline/Uber/99Envios generaban guías Deprisa).'
		);
	}

	// ── DP-E2E-004: código muerto eliminado ───────────────────────────────

	public function test_dead_duplicate_files_are_gone(): void {
		$dead = [
			self::DEAD_API_PATH      => 'LTMS_Deprisa_API (947 líneas, cero consumers — cliente canónico es LTMS_Api_Deprisa en api/)',
			self::DEAD_METABOX_PATH  => 'metabox legacy v1.8.0 (la clase viva se define eager desde deprisa/)',
			self::DEAD_SHIPPING_PATH => 'LTMS_Deprisa_Shipping (solo lo consumía el metabox muerto)',
		];
		foreach ( $dead as $path => $reason ) {
			$this->assertFileDoesNotExist(
				dirname( __DIR__, 2 ) . $path,
				"DP-E2E-004: código muerto debe eliminarse — {$reason}."
			);
		}
	}

	public function test_loader_no_longer_requires_dead_api(): void {
		$src = $this->source( self::LOADER_PATH );
		$this->assertStringNotContainsString(
			"require_once \$ltms_deprisa_base . '/class-ltms-api-deprisa.php'",
			$src,
			'DP-E2E-004: el loader no debe requerir la clase muerta LTMS_Deprisa_API.'
		);
	}

	public function test_lazy_map_drops_dead_entries(): void {
		$src = $this->source( self::PLUGIN_MAIN );

		$this->assertStringNotContainsString(
			"'ltms-deprisa-shipping'",
			$src,
			'DP-E2E-004: la entrada del autoloader para LTMS_Deprisa_Shipping (muerto) debe eliminarse.'
		);
		// La entrada del metabox (admin/, muerto) también; la del API (api/,
		// vivo — tracking cron) y la de settings (real, vía shim) permanecen.
		$this->assertStringNotContainsString(
			"'ltms-deprisa-order-metabox'",
			$src,
			'DP-E2E-004: la entrada del autoloader para el metabox legacy (muerto) debe eliminarse.'
		);
		$this->assertStringContainsString(
			"'ltms-api-deprisa'",
			$src,
			'DP-E2E-004: la entrada ltms-api-deprisa DEBE permanecer (LTMS_Api_Deprisa es el cliente del tracking cron).'
		);
	}

	public function test_c33_tags_live_in_canonical_api_client(): void {
		$src = $this->source( self::API_LIVE_PATH );
		$this->assertStringContainsString(
			'CICLO33-P1-SSL-DEPRISA-POST FIX',
			$src,
			'DP-E2E-004: el tag C33 del POST debe vivir en el cliente canónico (api/).'
		);
		$this->assertStringContainsString(
			'CICLO33-P1-SSL-DEPRISA-GET FIX',
			$src,
			'DP-E2E-004: el tag C33 del GET debe vivir en el cliente canónico (api/).'
		);
	}

	// ── DP-E2E-005: fecha del último evento en el metabox ─────────────────

	public function test_metabox_reads_snake_case_fecha_evento(): void {
		$src = $this->source( self::METABOX_PATH );
		$this->assertStringContainsString(
			'$last[\'fecha_evento\']',
			$src,
			'DP-E2E-005: el metabox debe leer fecha_evento (lo que persiste el cron).'
		);
		$this->assertStringNotContainsString(
			'$last[\'fechaEvento\']',
			$src,
			'DP-E2E-005: la clave camelCase fechaEvento nunca existía en el payload del cron.'
		);
	}

	// ── Invariante EXCMSG heredada del metabox legacy eliminado ───────────

	public function test_live_deprisa_files_have_no_unescaped_getmessage_in_json_error(): void {
		// La entrada de class-ltms-deprisa-order-metabox.php (legacy) salió de
		// EscMsgAdminTest con el archivo; la invariante se conserva para los
		// archivos VIVOS del módulo.
		foreach ( [ self::METABOX_PATH, self::DEVOLUCIONES_PATH, self::CRON_PATH, self::SPLIT_PATH ] as $file ) {
			$src = $this->source( $file );
			$lines = preg_split( '/\r\n|\r|\n/', $src );

			foreach ( $lines as $i => $line ) {
				if ( strpos( $line, 'wp_send_json_error' ) === false ) {
					continue;
				}
				if ( strpos( $line, 'getMessage()' ) === false ) {
					continue;
				}
				if ( strpos( $line, 'esc_html(' ) !== false || strpos( $line, 'esc_html (' ) !== false ) {
					continue;
				}
				$this->fail(
					basename( $file ) . ':' . ( $i + 1 ) . ' usa getMessage() sin esc_html() en wp_send_json_error (invariante EXCMSG).'
				);
			}
		}
		$this->assertTrue( true );
	}

	// ── DP-E2E-006: capability en el save de settings ─────────────────────

	public function test_settings_save_has_capability_check(): void {
		$src = $this->source( self::SETTINGS_PATH );
		$pos = strpos( $src, 'public static function save(): void' );
		$this->assertNotFalse( $pos );
		$block = substr( $src, $pos, (int) strpos( $src, 'function ajax_test_connection', $pos ) - $pos );

		$this->assertStringContainsString(
			"current_user_can( 'manage_options' )",
			$block,
			'DP-E2E-006: save() debe verificar manage_options (defense in depth junto al nonce).'
		);
	}
}
