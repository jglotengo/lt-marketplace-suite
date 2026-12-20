<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Class LTMS_Customer_Donation_Checkout
 *
 * DON-EXTRA-001 (AUDIT-COMPRADOR-E2E-2026-12-19, Opción A): implementa la UI
 * de "donación extra del comprador" en el checkout — la feature estaba a
 * medias: el motor de donaciones (LTMS_Donation_Manager / Calculator) ya lee
 * `_ltms_customer_donation_extra` del order meta, pero NADIE la escribía.
 *
 * Flujo (mismo patrón que LTMS_XCover_Checkout_Handler):
 *   1. Checkout UI (input de monto) — solo si donaciones habilitadas y
 *      ltms_donation_customer_opt_in='yes'.
 *   2. Fee del carrito: el comprador PAGA la donación como parte de su orden
 *      (no-taxable) — sin el fee, la plataforma absorbería el monto.
 *   3. Persistencia: `_ltms_customer_donation_extra` en order meta — el
 *      donation-manager lo lee en ltms_order_paid_after_split y acredita la
 *      wallet de la fundación (el motor ya existe y está auditado).
 *
 * Seguridad: el monto es cliente-controlado pero se sanitiza/clampea
 * server-side ([0, ltms_donation_extra_max]) y el fee se calcula con el
 * mismo valor clampeado — el comprador no puede pagar un monto distinto al
 * que se dona. El session fallback sigue el patrón XCover FIX #3 (POST
 * presente = decisión explícita del comprador, sin fallback).
 */
class LTMS_Customer_Donation_Checkout {

	private const SESSION_KEY      = 'ltms_customer_donation_amount';
	private const ORDER_META_KEY   = '_ltms_customer_donation_extra';
	private const POST_FIELD       = 'ltms_customer_donation_amount';
	private const DEFAULT_MAX      = 100000.0;

	public static function init(): void {
		add_action( 'woocommerce_review_order_before_submit', [ __CLASS__, 'render_donation_ui' ] );
		add_action( 'woocommerce_cart_calculate_fees',        [ __CLASS__, 'add_donation_fee' ] );
		add_action( 'woocommerce_checkout_create_order',      [ __CLASS__, 'save_donation_meta' ] );
	}

	/**
	 * El feature requiere: motor de donaciones habilitado + opt-in del
	 * comprador habilitado por el admin (ltms_donation_customer_opt_in).
	 */
	private static function is_enabled(): bool {
		return LTMS_Core_Config::get( 'ltms_donation_enabled', 'no' ) === 'yes'
			&& LTMS_Core_Config::get( 'ltms_donation_customer_opt_in', 'no' ) === 'yes';
	}

	private static function get_max_amount(): float {
		$max = (float) LTMS_Core_Config::get( 'ltms_donation_extra_max', self::DEFAULT_MAX );
		return $max > 0 ? $max : self::DEFAULT_MAX;
	}

	/**
	 * Resuelve el monto de donación extra desde POST (decisión activa) o
	 * sesión (fallback para AJAX updates). Siempre clampeado a [0, max].
	 * Sincroniza la sesión cuando hay POST (patrón XCover FIX #3).
	 */
	private static function resolve_amount(): float {
		$post_has = isset( $_POST[ self::POST_FIELD ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw      = $post_has
			? (string) wp_unslash( $_POST[ self::POST_FIELD ] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
			: (string) ( WC()->session ? WC()->session->get( self::SESSION_KEY, '0' ) : '0' );

		$amount = round( (float) preg_replace( '/[^\d.\-]/', '', $raw ), 2 );
		if ( ! is_finite( $amount ) || $amount < 0 ) {
			$amount = 0.0;
		}
		$amount = min( $amount, self::get_max_amount() );

		if ( $post_has && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, (string) $amount );
		}

		return $amount;
	}

	/**
	 * UI en el checkout: input de monto adicional para la fundación.
	 */
	public static function render_donation_ui(): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		$foundation_name = (string) LTMS_Core_Config::get( 'ltms_donation_foundation_name', 'Fundación Cardio Infantil' );
		$max             = (int) self::get_max_amount();
		$current         = (float) self::resolve_amount();
		?>
		<div class="ltms-customer-donation" id="ltms-customer-donation" style="margin:12px 0;padding:12px 14px;border:1px solid #e5e7eb;border-radius:8px;background:#f9fafb;">
			<label for="ltms_customer_donation_amount" style="font-weight:600;display:block;margin-bottom:4px;">
				<?php
				printf(
					esc_html__( '♥ Donación adicional para %s (opcional)', 'ltms' ),
					esc_html( $foundation_name )
				);
				?>
			</label>
			<input
				type="number"
				id="ltms_customer_donation_amount"
				name="<?php echo esc_attr( self::POST_FIELD ); ?>"
				class="input-text"
				min="0"
				max="<?php echo esc_attr( (string) $max ); ?>"
				step="100"
				value="<?php echo esc_attr( $current > 0 ? (string) $current : '' ); ?>"
				placeholder="<?php esc_attr_e( '0', 'ltms' ); ?>"
			>
			<small style="color:#6b7280;display:block;margin-top:4px;">
				<?php
				printf(
					/* translators: 1: nombre fundación, 2: monto máximo */
					esc_html__( 'Se suma a tu orden y va íntegra a %1$s. Máximo %2$s.', 'ltms' ),
					esc_html( $foundation_name ),
					esc_html( number_format( $max, 0, ',', '.' ) )
				);
				?>
			</small>
		</div>
		<?php
	}

	/**
	 * Fee del carrito: el comprador paga la donación como parte de su orden.
	 * No-taxable (las donaciones no llevan IVA).
	 */
	public static function add_donation_fee( \WC_Cart $cart ): void {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		if ( ! self::is_enabled() || ! WC()->session ) {
			return;
		}

		$amount = self::resolve_amount();
		if ( $amount <= 0 ) {
			return;
		}

		$foundation_name = (string) LTMS_Core_Config::get( 'ltms_donation_foundation_name', 'Fundación Cardio Infantil' );
		$cart->add_fee(
			sprintf( __( 'Donación — %s', 'ltms' ), $foundation_name ),
			$amount,
			false
		);
	}

	/**
	 * Persiste el monto en order meta — el donation-manager lo lee en
	 * ltms_order_paid_after_split y lo acredita a la wallet de la fundación.
	 */
	public static function save_donation_meta( \WC_Order $order ): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		$amount = self::resolve_amount();
		if ( $amount <= 0 ) {
			return;
		}

		$order->update_meta_data( self::ORDER_META_KEY, $amount );
	}
}
