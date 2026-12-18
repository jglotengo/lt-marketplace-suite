<?php
/**
 * LTMS Business Refund Reversal — Reversión de wallet/comisión/hold en reembolsos
 *
 * POST-01 (memo docs/DECISION-MEMO-POST-01-02-03.md, decisión de negocio
 * 2026-11-27): "Reversión completa automática + saldo negativo para clawback".
 *
 * Antes de este módulo, un reembolso (admin, gateway o webhook) NO revertía:
 *  - el hold del vendor (lt_wallet_holds seguía 'held' → el cron lo liberaba
 *    igual y el vendor cobraba por un pedido reembolsado),
 *  - el vendor_net ya liberado (sin débito/clawback),
 *  - la comisión en lt_commissions (los reportes SAT/DIAN la seguían contando).
 *
 * Flujo (por vendor del split, prorrateado al monto reembolsado):
 *  1. Hold activo (held|frozen) → CANCELAR: release (pending→available) +
 *     debit (available→out) en UNA transacción MySQL, y la fila del hold pasa
 *     a 'cancelled' si la reversión cubre el hold completo.
 *  2. Hold ya liberado o inexistente → Wallet::debit_clawback(): el saldo
 *     puede quedar NEGATIVO (tope ltms_wallet_clawback_floor) — se recupera
 *     de ventas futuras.
 *  3. Reembolso total (ratio >= 0.999) → lt_commissions.status = 'reversed'
 *     (el ENUM ya contempla el valor; los reportes que filtran
 *     status IN ('paid','approved') lo excluyen automáticamente).
 *
 * Integración con disputas: approve_dispute() debita el vendor_net por su
 * cuenta (CP4/FU4) y marca el meta `_ltms_dispute_debited_vendors` con los
 * vendors ya debitados — este listener salta la operación wallet para esos
 * vendors (evita doble débito) pero SÍ revierte sus filas de comisión.
 *
 * Idempotencia: claves de wallet por (refund_id, vendor_id) — un re-disparo
 * del hook para el mismo refund es no-op.
 *
 * Fase 3 (2026-11-27): reembolsos parciales ACUMULATIVOS marcan la comisión
 * 'reversed' en el refund que cruza el umbral (get_total_refunded), y los
 * créditos de referido del pedido se revierten con clawback. La nota de
 * crédito de Alegra ya cubría la factura (M-201: la factura es de comisión).
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 * @version    1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LTMS_Business_Refund_Reversal
 */
final class LTMS_Business_Refund_Reversal {

	/**
	 * Tolerancia de redondeo para comparaciones de montos.
	 */
	const EPSILON = 0.01;

	/**
	 * Registra los hooks del módulo.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'woocommerce_order_refunded', [ __CLASS__, 'on_order_refunded' ], 20, 2 );
	}

	/**
	 * Listener de reembolso: revierte wallet (hold o clawback) y marca la
	 * comisión como reversada (reembolso total).
	 *
	 * @param int $order_id  ID del pedido reembolsado.
	 * @param int $refund_id ID del reembolso WC.
	 * @return void
	 */
	public static function on_order_refunded( int $order_id, int $refund_id ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$refund = wc_get_order( $refund_id );
		if ( ! $refund || ! is_callable( [ $refund, 'get_amount' ] ) ) {
			return;
		}

		$refund_amount = abs( (float) $refund->get_amount() );
		if ( $refund_amount <= 0.0 ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$order_total = (float) $order->get_total();
		if ( $order_total <= 0.0 ) {
			return;
		}

		// Prorrateo: reembolsos parciales revierten la fracción proporcional.
		$ratio = min( 1.0, $refund_amount / $order_total );
		if ( $ratio <= 0.0 ) {
			return;
		}

		// POST-01 fase 3 FIX (2026-11-27): ratio CUMULATIVO — varios reembolsos
		// parciales que sumados completan el 100% marcan la comisión 'reversed'
		// en el refund que cruza el umbral. get_total_refunded() YA incluye el
		// refund actual (el hook dispara post-persistencia del refund WC).
		$cumulative_ratio = min( 1.0, ( (float) $order->get_total_refunded() ) / $order_total );
		$is_full          = $cumulative_ratio >= 0.999;

		$vendors = self::resolve_vendors( $order );
		$vendor_ratios = self::resolve_vendor_refund_ratios( $order, $refund, $vendors, $ratio );
		if ( empty( $vendors ) ) {
			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::info(
					'REFUND_REVERSAL_NO_SPLIT',
					sprintf( 'Reembolso #%d del pedido #%d sin split de vendors — nada que revertir.', $refund_id, $order_id )
				);
			}
			return;
		}

		// Vendors ya debitados por approve_dispute (CP4/FU4) — saltar wallet,
		// revertir solo comisión. Ver docblock de la clase.
		$dispute_debited = [];
		$raw_marker      = $order->get_meta( '_ltms_dispute_debited_vendors' );
		if ( ! empty( $raw_marker ) ) {
			foreach ( explode( ',', (string) $raw_marker ) as $vid ) {
				$vid = (int) trim( $vid );
				if ( $vid > 0 ) {
					$dispute_debited[ $vid ] = true;
				}
			}
		}

		$reversed = [];

		foreach ( $vendors as $vendor ) {
			$vendor_id     = (int) $vendor['vendor_id'];
			$vendor_net    = (float) $vendor['vendor_net'];
			$vendor_ratio  = (float) ( $vendor_ratios[ $vendor_id ] ?? 0.0 );
			$rev_amount    = round( $vendor_net * $vendor_ratio, 2 );

			// MONEY-E2E-REFUND-REMAINDER-001: al cerrar el 100% del vendor,
			// revertir el remanente real y no una aproximación por evento.
			$vendor_cumulative_ratio = self::resolve_vendor_cumulative_ratio( $order, $vendor_id, $vendors );
			if ( $vendor_cumulative_ratio >= 0.999 ) {
				$previous_reversed = self::get_reversed_debit_total( $order_id, $vendor_id, $refund_id );
				$rev_amount = max( 0.0, round( $vendor_net - $previous_reversed, 2 ) );
			}

			if ( $vendor_id <= 0 ) {
				continue;
			}

			$wallet_handled = isset( $dispute_debited[ $vendor_id ] );

			// TRIB-E2E-2026-12-09-13 FIX: wallet solo se mueve con monto
			// positivo, pero al 100% acumulado TODAS las filas originales
			// deben evaluarse aunque este refund no afecte al vendor actual.
			if ( $rev_amount > 0.0 && ! $wallet_handled ) {
				$wallet_handled = self::reverse_wallet_for_vendor( $vendor_id, $order_id, $refund_id, $rev_amount, (string) $order->get_currency() );
			}

			$commission_handled = self::reverse_commission_rows( $vendor_id, $order_id, $is_full, $refund_id, $vendor_ratio );

			if ( $rev_amount > 0.0 ) {
				$reversed[] = [
					'vendor_id' => $vendor_id,
					'amount'    => $rev_amount,
					'ratio'     => $vendor_ratio,
					'wallet'    => $wallet_handled,
					'commission'=> $commission_handled,
				];
			}
		}

		// POST-01 fase 3: revertir también los créditos de REFERIDO del pedido
		// (red MLM — distribute_commissions acredita vía Wallet::credit con
		// metadata $.type='referral'), prorrateados al mismo ratio.
		self::reverse_referral_credits( $order_id, $refund_id, $ratio, $cumulative_ratio );

		if ( empty( $reversed ) ) {
			return;
		}

		do_action( 'ltms_refund_reversed', $order_id, $refund_id, $reversed );

		if ( class_exists( 'LTMS_Core_Logger' ) ) {
			$total = 0.0;
			foreach ( $reversed as $r ) {
				$total += (float) $r['amount'];
			}
			LTMS_Core_Logger::info(
				'REFUND_REVERSED',
				sprintf(
					'Reembolso #%d del pedido #%d: reversión $%.2f para %d vendor(es) (ratio=%.2f, full=%s).',
					$refund_id,
					$order_id,
					$total,
					count( $reversed ),
					$ratio,
					$is_full ? 'yes' : 'no'
				),
				[ 'order_id' => $order_id, 'refund_id' => $refund_id, 'vendors' => $reversed ]
			);
		}

		self::notify_vendors( $order_id, $refund_id, $reversed, $ratio );
	}

	/**
	 * Resuelve los vendors del split (multi-vendor FU4 o single legacy).
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<int,array{vendor_id:int,vendor_net:float}>
	 */
	public static function resolve_vendors( $order ): array {
		$vendors = [];

		$split_breakdown = $order->get_meta( '_ltms_vendor_split_breakdown' );
		if ( is_array( $split_breakdown ) && ! empty( $split_breakdown ) ) {
			foreach ( $split_breakdown as $vid => $data ) {
				$vid    = (int) $vid;
				$v_net  = (float) ( is_array( $data ) ? ( $data['vendor_net'] ?? 0 ) : 0 );
				if ( $vid > 0 && $v_net > 0 ) {
					$vendors[] = [
						'vendor_id'    => $vid,
						'vendor_net'   => $v_net,
						'gross_amount' => (float) ( is_array( $data ) ? ( $data['gross_amount'] ?? 0.0 ) : 0.0 ),
					];
				}
			}
			return $vendors;
		}

		$vendor_id  = (int) $order->get_meta( '_ltms_vendor_id' );
		$vendor_net = (float) $order->get_meta( '_ltms_vendor_net' );
		if ( $vendor_id > 0 && $vendor_net > 0 ) {
			$vendor_gross = 0.0;
			foreach ( $order->get_items() as $item ) {
				$product_id = (int) $item->get_product_id();
				if ( get_post_meta( $product_id, '_ltms_redi_origin_product_id', true ) ) {
					continue;
				}
				$item_vendor = (int) get_post_meta( $product_id, '_ltms_vendor_id', true );
				if ( $item_vendor <= 0 ) {
					$item_vendor = (int) get_post_field( 'post_author', $product_id );
				}
				if ( $item_vendor === $vendor_id ) {
					$vendor_gross += (float) $item->get_total();
				}
			}
			$vendors[] = [
				'vendor_id'    => $vendor_id,
				'vendor_net'   => $vendor_net,
				'gross_amount' => $vendor_gross,
			];
		}

		return $vendors;
	}

	/**
	 * TRIB-E2E-2026-12-09-12 FIX: ratios por líneas reales del reembolso.
	 * Un refund multi-vendor solo debita a vendors con items afectados; un
	 * refund global sin items conserva el prorrateo legacy por order_total.
	 *
	 * @param array<int,array{vendor_id:int,vendor_net:float,gross_amount?:float}> $vendors
	 * @return array<int,float>
	 */
	private static function resolve_vendor_refund_ratios( $order, $refund, array $vendors, float $fallback_ratio ): array {
		$allocations = self::resolve_vendor_refund_allocations( $order, $refund, $vendors, $fallback_ratio );
		$ratios      = [];
		foreach ( $allocations as $vendor_id => $allocation ) {
			$ratios[ $vendor_id ] = (float) $allocation['ratio'];
		}
		return $ratios;
	}

	/**
	 * TRIB-REFUND-LINE-TAX-2026-12-11: neto e impuesto reales por línea.
	 * El fallback global solo aplica a refunds sin líneas o cuya línea original
	 * no pueda resolverse de forma inequívoca.
	 *
	 * @return array<int,array{ratio:float,gross:float,tax:?float,basis:string,lines:array<int,array<string,mixed>>}>
	 */
	private static function resolve_vendor_refund_allocations( $order, $refund, array $vendors, float $fallback_ratio ): array {
		$allocations = [];
		foreach ( $vendors as $vendor ) {
			$vendor_id = (int) $vendor['vendor_id'];
			$gross     = max( 0.0, (float) ( $vendor['gross_amount'] ?? 0.0 ) );
			$allocations[ $vendor_id ] = [
				'ratio' => $fallback_ratio,
				'gross' => $gross * $fallback_ratio,
				'tax'   => null,
				'basis' => 'global_fallback',
				'lines' => [],
			];
		}

		$order_items_by_id      = [];
		$order_items_by_product = [];
		foreach ( $order->get_items() as $order_item ) {
			$item_id    = is_callable( [ $order_item, 'get_id' ] ) ? (int) $order_item->get_id() : 0;
			$product_id = (int) $order_item->get_product_id();
			if ( $item_id > 0 ) {
				$order_items_by_id[ $item_id ] = $order_item;
			}
			$order_items_by_product[ $product_id ][] = $order_item;
		}

		$known_vendors = array_fill_keys( array_keys( $allocations ), true );
		$refunded      = [];
		$unresolved    = false;
		$tax_known     = true;
		foreach ( $refund->get_items() as $item ) {
			$amount = abs( (float) $item->get_total() );
			$tax    = self::get_refund_item_tax_total( $item );
			if ( $amount <= 0.0 && ( $tax ?? 0.0 ) <= 0.0 ) {
				continue;
			}
			if ( null === $tax ) {
				$tax_known = false;
			}

			$original_item = null;
			$original_id   = is_callable( [ $item, 'get_meta' ] ) ? (int) $item->get_meta( '_refunded_item_id' ) : 0;
			if ( $original_id > 0 && isset( $order_items_by_id[ $original_id ] ) ) {
				$original_item = $order_items_by_id[ $original_id ];
			} else {
				$product_id = (int) $item->get_product_id();
				if ( count( $order_items_by_product[ $product_id ] ?? [] ) === 1 ) {
					$original_item = $order_items_by_product[ $product_id ][0];
				}
			}
			if ( ! $original_item ) {
				$unresolved = true;
				break;
			}

			$product_id = (int) $original_item->get_product_id();
			$vendor_id  = (int) get_post_meta( $product_id, '_ltms_vendor_id', true );
			if ( $vendor_id <= 0 ) {
				$vendor_id = (int) get_post_field( 'post_author', $product_id );
			}
			if ( $vendor_id <= 0 || ! isset( $known_vendors[ $vendor_id ] ) ) {
				$unresolved = true;
				break;
			}
			if ( ! isset( $refunded[ $vendor_id ] ) ) {
				$refunded[ $vendor_id ] = [ 'gross' => 0.0, 'tax' => 0.0, 'lines' => [] ];
			}
			$refunded[ $vendor_id ]['gross'] += $amount;
			$refunded[ $vendor_id ]['tax']   += (float) ( $tax ?? 0.0 );
			$refunded[ $vendor_id ]['lines'][] = [
				'refund_item_id'  => is_callable( [ $item, 'get_id' ] ) ? (int) $item->get_id() : 0,
				'order_item_id'   => $original_id,
				'product_id'      => $product_id,
				'gross'           => $amount,
				'tax'             => $tax,
				'original_gross'  => abs( (float) $original_item->get_total() ),
				'original_item'   => $original_item,
			];
		}

		if ( $unresolved ) {
			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::critical(
					'REFUND_ITEM_VENDOR_UNRESOLVED',
					'No se pudo asignar una línea del reembolso a su línea original/vendor; se usa fallback global explícito.'
				);
			}
			return $allocations;
		}
		if ( empty( $refunded ) ) {
			return $allocations;
		}

		foreach ( $allocations as &$allocation ) {
			$allocation['ratio'] = 0.0;
			$allocation['gross'] = 0.0;
			$allocation['basis'] = 'line_tax';
		}
		unset( $allocation );
		foreach ( $vendors as $vendor ) {
			$vendor_id = (int) $vendor['vendor_id'];
			if ( ! isset( $refunded[ $vendor_id ] ) ) {
				continue;
			}
			$gross = max( 0.0, (float) ( $vendor['gross_amount'] ?? 0.0 ) );
			if ( $gross <= 0.0 ) {
				if ( class_exists( 'LTMS_Core_Logger' ) ) {
					LTMS_Core_Logger::critical(
						'REFUND_VENDOR_GROSS_MISSING',
						sprintf( 'Vendor #%d tiene líneas reembolsadas pero gross_amount=0; se usa fallback global para ese vendor.', $vendor_id )
					);
				}
				// MONEY-E2E-REFUND-GROSS-FALLBACK-001: conservar el fallback global
				// en vez de dejar ratio/gross en cero y perder la reversión.
				$allocations[ $vendor_id ]['ratio'] = $fallback_ratio;
				$allocations[ $vendor_id ]['basis'] = 'global_fallback';
				continue;
			}
			$allocations[ $vendor_id ] = [
				'ratio' => min( 1.0, $refunded[ $vendor_id ]['gross'] / $gross ),
				'gross' => $refunded[ $vendor_id ]['gross'],
				'tax'   => $tax_known ? $refunded[ $vendor_id ]['tax'] : null,
				'basis' => 'line_tax',
				'lines' => $refunded[ $vendor_id ]['lines'],
			];
		}

		return $allocations;
	}

	private static function resolve_vendor_cumulative_ratio( $order, int $vendor_id, array $vendors ): float {
		$refunds = is_callable( [ $order, 'get_refunds' ] ) ? $order->get_refunds() : [];
		$order_total = (float) $order->get_total();
		if ( $order_total <= 0.0 || empty( $refunds ) ) {
			return 0.0;
		}

		$ratio = 0.0;
		foreach ( $refunds as $refund ) {
			if ( is_numeric( $refund ) ) {
				$refund = wc_get_order( (int) $refund );
			}
			if ( ! $refund || ! is_callable( [ $refund, 'get_amount' ] ) ) {
				continue;
			}
			$amount = abs( (float) $refund->get_amount() );
			$fallback = min( 1.0, $amount / $order_total );
			$allocations = self::resolve_vendor_refund_allocations( $order, $refund, $vendors, $fallback );
			$ratio += (float) ( $allocations[ $vendor_id ]['ratio'] ?? 0.0 );
		}
		return min( 1.0, $ratio );
	}

	private static function get_reversed_debit_total( int $order_id, int $vendor_id, int $exclude_refund_id ): float {
		global $wpdb;
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount),0) FROM `{$wpdb->prefix}lt_wallet_transactions`
				 WHERE order_id = %d AND vendor_id = %d AND type = 'debit'
				   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.type')) = 'refund_reversal'
				   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.referral_tx_id')) IS NULL
				   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.refund_id')) != %d",
				$order_id,
				$vendor_id,
				$exclude_refund_id
			)
		);
		return (float) $total;
	}

	private static function get_referral_reversed_total( int $order_id, int $referral_tx_id, int $exclude_refund_id ): float {
		global $wpdb;
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount),0) FROM `{$wpdb->prefix}lt_wallet_transactions`
				 WHERE order_id = %d AND type = 'debit'
				   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.type')) = 'refund_reversal'
				   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.referral_tx_id')) = %d
				   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.refund_id')) != %d",
				$order_id,
				$referral_tx_id,
				$exclude_refund_id
			)
		);
		return (float) $total;
	}

	private static function get_active_holds( int $vendor_id, int $order_id, bool $for_update = false ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, amount, status, reason FROM `{$wpdb->prefix}lt_wallet_holds`
				 WHERE vendor_id = %d AND order_id = %d AND status IN ('held','frozen')
				 ORDER BY id ASC" . ( $for_update ? ' FOR UPDATE' : '' ),
				$vendor_id,
				$order_id
			)
		);
		return is_array( $rows ) ? $rows : [];
	}

	private static function summarize_holds( array $holds ): ?object {
		if ( empty( $holds ) ) {
			return null;
		}
		$amount = 0.0;
		foreach ( $holds as $hold ) {
			$amount += (float) $hold->amount;
		}
		$first = $holds[0];
		return (object) [
			'id' => (int) $first->id,
			'amount' => $amount,
			'status' => $first->status ?? 'held',
			'reason' => $first->reason ?? '',
		];
	}

	private static function update_holds_after_cancel( array $holds, float $rev_amount ): int {
		global $wpdb;
		if ( empty( $holds ) ) {
			return 0;
		}

		$remaining = max( 0.0, $rev_amount );
		foreach ( $holds as $hold ) {
			$cancel_for_hold = min( $remaining, (float) $hold->amount );
			$new_amount      = round( (float) $hold->amount - $cancel_for_hold, 2 );
			if ( $new_amount <= self::EPSILON ) {
				$data = [ 'status' => 'cancelled', 'released_at' => gmdate( 'Y-m-d H:i:s' ) ];
				$formats = [ '%s', '%s' ];
			} else {
				$data = [ 'amount' => $new_amount, 'reason' => 'refund_reconciled' ];
				$formats = [ '%f', '%s' ];
			}
			$updated = $wpdb->update(
				"{$wpdb->prefix}lt_wallet_holds",
				$data,
				[ 'id' => (int) $hold->id, 'status' => $hold->status ?? 'held' ],
				$formats,
				[ '%d', '%s' ]
			);
			if ( $updated === false || $updated === 0 ) {
				return 0;
			}
			$remaining = max( 0.0, $remaining - $cancel_for_hold );
		}
		return 1;
	}

	/**
	 * MONEY-E2E-REFUND-CANCEL-NEG-001: congela TODOS los holds activos del
	 * vendor/pedido tras un clawback de fallback exitoso. release_eligible_holds
	 * solo procesa status='held'; un hold congelado no puede ser liberado por el
	 * cron sobre dinero que el clawback ya revirtió (doble pago). Queda marcado
	 * para reconciliación manual, igual que el caso legacy inconsistente.
	 */
	private static function freeze_holds_for_reconciliation( int $vendor_id, int $order_id, int $refund_id ): void {
		global $wpdb;
		$hold_rows = self::get_active_holds( $vendor_id, $order_id );
		foreach ( $hold_rows as $hold ) {
			// Los 'frozen' ya están fuera del alcance del cron; re-actualizarlos
			// devolvería 0 filas cambiadas y un crítico falso.
			if ( ( $hold->status ?? 'held' ) !== 'held' ) {
				continue;
			}
			$frozen = $wpdb->update(
				"{$wpdb->prefix}lt_wallet_holds",
				[
					'status'        => 'frozen',
					'freeze_reason' => 'REFUND_RECONCILE_REQUIRED',
				],
				[ 'id' => (int) $hold->id, 'status' => $hold->status ?? 'held' ],
				[ '%s', '%s' ],
				[ '%d', '%s' ]
			);
			if ( $frozen === false || $frozen === 0 ) {
				LTMS_Core_Logger::critical(
					'REFUND_FALLBACK_FREEZE_FAILED',
					sprintf(
						'Reembolso #%d hold #%d: no se pudo congelar tras clawback de fallback; riesgo de doble liberación por cron.',
						$refund_id,
						(int) $hold->id
					)
				);
			}
		}
	}

	private static function get_refund_item_tax_total( $item ): ?float {
		if ( is_callable( [ $item, 'get_total_tax' ] ) ) {
			return abs( (float) $item->get_total_tax() );
		}
		if ( ! is_callable( [ $item, 'get_taxes' ] ) ) {
			return null;
		}
		$taxes = $item->get_taxes();
		$total = 0.0;
		foreach ( (array) ( $taxes['total'] ?? [] ) as $amount ) {
			$total += abs( (float) $amount );
		}
		return $total;
	}

	/**
	 * Revierte el wallet de un vendor: cancela el hold activo (release+debit
	 * en una transacción) o aplica clawback (saldo puede quedar negativo).
	 *
	 * @param int    $vendor_id   ID del vendor.
	 * @param int    $order_id    ID del pedido.
	 * @param int    $refund_id   ID del reembolso.
	 * @param float  $rev_amount  Monto a revertir.
	 * @return bool True si la operación wallet se aplicó (o ya estaba aplicada).
	 */
	public static function reverse_wallet_for_vendor( int $vendor_id, int $order_id, int $refund_id, float $rev_amount, string $currency = '' ): bool {
		global $wpdb;

		// DR2-REVIEW-P1-REFUND-FALLBACK: serializar TODA la reversión, incluido
		// el fallback tras rollback. La dedup sigue como defensa, pero ningún otro
		// worker del mismo vendor/order puede intercalarse entre validación y débito.
		$lock_name = sprintf( 'ltms_refund_reversal_%d_%d', $vendor_id, $order_id );
		$locked    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
		if ( (int) $locked !== 1 ) {
			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::critical(
					'REFUND_REVERSAL_LOCK_FAILED',
					sprintf( 'No se pudo adquirir lock de reversión para vendor #%d pedido #%d.', $vendor_id, $order_id )
				);
			}
			return false;
		}

		try {
			return self::reverse_wallet_for_vendor_locked( $vendor_id, $order_id, $refund_id, $rev_amount, $currency );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	private static function reverse_wallet_for_vendor_locked( int $vendor_id, int $order_id, int $refund_id, float $rev_amount, string $currency = '' ): bool {
		global $wpdb;

		if ( ! class_exists( 'LTMS_Business_Wallet' ) ) {
			return false;
		}

		// MONEY-E2E-REFUND-CURRENCY-001: on_order_refunded entrega la moneda
		// original. El vacío conserva compatibilidad con llamadas legacy.
		if ( $currency === '' ) {
			$currency = (string) LTMS_Core_Config::get_currency();
		}

		$metadata = [
			'type'      => 'refund_reversal',
			'order_id'  => $order_id,
			'refund_id' => $refund_id,
		];

		$release_key   = sprintf( 'refund_release_r%d_v%d', $refund_id, $vendor_id );
		$debit_key     = sprintf( 'refund_debit_r%d_v%d', $refund_id, $vendor_id );
		$clawback_key  = sprintf( 'refund_clawback_r%d_v%d', $refund_id, $vendor_id );

		// DR2-REVIEW-P1-REFUND-IDEMPOTENCY: dedup global antes de cualquier ruta.
		// Evita tanto re-disparos como la transición cancel-hold → clawback duplicada.
		$existing_reversal_tx_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
				 WHERE `reference` IN (%s,%s,%s) LIMIT 1",
				$release_key,
				$debit_key,
				$clawback_key
			)
		);

		// MONEY-E2E-REFUND-RELEASE-ONLY-001: release sin debit/clawback no es
		// reversión completa. Solo débito confirmado permite dedup temprano.
		$existing_debit_tx_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
				 WHERE `reference` IN (%s,%s) LIMIT 1",
				$debit_key,
				$clawback_key
			)
		);

		// 1. TODOS los holds activos del vendor/pedido, no solo el último.
		$hold_rows = self::get_active_holds( $vendor_id, $order_id );
		$hold      = self::summarize_holds( $hold_rows );

		if ( $existing_reversal_tx_id > 0 && ( $existing_debit_tx_id > 0 || ( $hold && ( $hold->reason ?? '' ) !== 'refund_reconciled' ) ) ) {
			// DR2-REVIEW-P1-REFUND-LEGACY: un hold activo ya reconciliado es
			// replay de lectura. Un hold activo LEGACY sin esa marca puede estar
			// inconsistente: congelarlo para revisión, no devolver éxito ni liberarlo.
			if ( $hold && ( $hold->reason ?? '' ) === 'refund_reconciled' ) {
				return true;
			}
			if ( $hold ) {
				if ( ( $hold->status ?? '' ) === 'frozen' ) {
					// MONEY-E2E-REFUND-CANCEL-NEG-001: hold ya congelado por el
					// fallback de esta misma reversión — replay idempotente.
					return true;
				}
				$frozen = $wpdb->update(
					"{$wpdb->prefix}lt_wallet_holds",
					[
						'status'        => 'frozen',
						'freeze_reason' => 'REFUND_RECONCILE_REQUIRED',
					],
					[ 'id' => (int) $hold->id, 'status' => $hold->status ?? 'held' ],
					[ '%s', '%s' ],
					[ '%d', '%s' ]
				);
				if ( $frozen === false || $frozen === 0 ) {
					LTMS_Core_Logger::critical(
						'REFUND_LEGACY_FREEZE_FAILED',
						sprintf( 'Reembolso #%d hold #%d: no se pudo congelar estado legacy inconsistente.', $refund_id, (int) $hold->id )
					);
				} else {
					LTMS_Core_Logger::critical(
						'REFUND_LEGACY_HOLD_FROZEN',
						sprintf( 'Reembolso #%d hold #%d: hold activo con tx previa pero sin marca de reconciliación. Revisión manual.', $refund_id, (int) $hold->id )
					);
				}
				return false;
			}
			return true;
		}

		if ( $hold && $existing_reversal_tx_id > 0 && $existing_debit_tx_id <= 0 && ( $hold->reason ?? '' ) === 'refund_reconciled' ) {
			// Release-only: pending ya pasó a disponible. Completar SOLO el débito
			// faltante, sin liberar dos veces ni convertirlo en falso éxito.
			try {
				LTMS_Business_Wallet::prepare_transaction();
				$started = $wpdb->query( 'START TRANSACTION' );
				if ( $started === false ) {
					throw new \RuntimeException( 'REFUND_RELEASE_ONLY_START_FAILED: ' . $wpdb->last_error );
				}
				$hold_rows = self::get_active_holds( $vendor_id, $order_id, true );
				$hold      = self::summarize_holds( $hold_rows );
				if ( ! $hold ) {
					$wpdb->query( 'ROLLBACK' );
					LTMS_Business_Wallet::rollback_transaction();
				} else {
					$cancel_amount = min( $rev_amount, (float) $hold->amount );
					LTMS_Business_Wallet::execute_transaction(
						$vendor_id,
						'debit',
						$cancel_amount,
						sprintf( 'Reversión reembolso #%d (pedido #%d) — completar release-only hold #%d', $refund_id, $order_id, (int) $hold->id ),
						$metadata,
						$order_id,
						$currency,
						$debit_key,
						true,
						// MONEY-E2E-REFUND-CANCEL-NEG-001: el débito consume el release
						// propio (neto cero en balance); una deuda previa (clawbacks de
						// referido/disputas) no puede volver a romper la reversión.
						true
					);
					$hold_updated = self::update_holds_after_cancel( $hold_rows, $rev_amount );
					if ( $hold_updated === false || $hold_updated === 0 ) {
						throw new \RuntimeException( 'REFUND_RELEASE_ONLY_HOLD_UPDATE_FAILED: ' . $wpdb->last_error );
					}
					$committed = $wpdb->query( 'COMMIT' );
					if ( $committed === false ) {
						throw new \RuntimeException( 'REFUND_RELEASE_ONLY_COMMIT_UNKNOWN' );
					}
					LTMS_Business_Wallet::commit_transaction();
					return true;
				}
			} catch ( \Throwable $e ) {
				$wpdb->query( 'ROLLBACK' );
				LTMS_Business_Wallet::rollback_transaction();
				LTMS_Core_Logger::critical(
					'REFUND_RELEASE_ONLY_FAILED',
					sprintf( 'Reembolso #%d vendor #%d: no se pudo completar release-only: %s', $refund_id, $vendor_id, $e->getMessage() ),
					[ 'order_id' => $order_id, 'refund_id' => $refund_id ]
				);
				return false;
			}
		}

		if ( $hold ) {
			try {
				LTMS_Business_Wallet::prepare_transaction();
				$started = $wpdb->query( 'START TRANSACTION' );
				if ( $started === false ) {
					throw new \RuntimeException( 'REFUND_CANCEL_START_FAILED: ' . $wpdb->last_error );
				}

				// DR2-REVIEW-P1-REFUND-CONCURRENCY: releer TODOS los holds bloqueados
				// antes de calcular el remanente. Dos parciales nunca usan el monto viejo.
				$hold_rows = self::get_active_holds( $vendor_id, $order_id, true );
				$hold      = self::summarize_holds( $hold_rows );
				// DR2-REVIEW-P1-REFUND-CONCURRENCY: revalidar dedup DESPUÉS
				// del lock y TAMBIÉN cuando el ganador ya canceló el hold,
				// antes de permitir cualquier fallback con otra idempotency key.
				$existing_debit_tx_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
						 WHERE `reference` IN (%s,%s) LIMIT 1",
						$debit_key,
						$clawback_key
					)
				);
				if ( $existing_debit_tx_id > 0 ) {
					$wpdb->query( 'ROLLBACK' );
					LTMS_Business_Wallet::rollback_transaction();
					return true;
				}

				if ( ! $hold ) {
					throw new \RuntimeException( 'REFUND_HOLD_ALREADY_RELEASED' );
				}

				$hold_amount   = (float) $hold->amount;
				$cancel_amount = min( $rev_amount, $hold_amount );

				// NOTA: execute_transaction() con managed_externally=true (NO los
				// wrappers Wallet::release()/debit() — esos abren su propia
				// transacción y harían COMMIT prematuro del START TRANSACTION
				// externo, el problema OS-BUG-B documentado).
				LTMS_Business_Wallet::execute_transaction(
					$vendor_id,
					'release',
					$cancel_amount,
					sprintf( 'Reversión reembolso #%d (pedido #%d) — liberación de hold #%d', $refund_id, $order_id, (int) $hold->id ),
					$metadata,
					$order_id,
					$currency,
					$release_key,
					true
				);
				LTMS_Business_Wallet::execute_transaction(
					$vendor_id,
					'debit',
					$cancel_amount,
					sprintf( 'Reversión reembolso #%d (pedido #%d) — cancelación de hold #%d', $refund_id, $order_id, (int) $hold->id ),
					$metadata,
					$order_id,
					$currency,
					$debit_key,
					true,
					// MONEY-E2E-REFUND-CANCEL-NEG-001: mismo neto cero que el release
					// de arriba; el saldo puede quedar negativo por deuda previa sin
					// abortar la cancelación del hold (POST-01: saldo negativo permitido).
					true
				);

				// DR2-REVIEW-P1-REFUND: actualizar TODAS las filas de hold en la
				// MISMA transacción, distribuyendo el monto revertido.
				$hold_row_updated = self::update_holds_after_cancel( $hold_rows, $rev_amount );
				if ( $hold_row_updated === false || $hold_row_updated === 0 ) {
					throw new \RuntimeException( 'REFUND_HOLD_ROW_UPDATE_FAILED: ' . $wpdb->last_error );
				}

				$committed = $wpdb->query( 'COMMIT' );
				if ( $committed === false ) {
					throw new \RuntimeException( 'REFUND_CANCEL_COMMIT_UNKNOWN: resultado indeterminado.' );
				}
				LTMS_Business_Wallet::commit_transaction();
			} catch ( \Throwable $e ) {
				$rolled_back = $wpdb->query( 'ROLLBACK' );
				LTMS_Business_Wallet::rollback_transaction();
				if ( $rolled_back === false || str_starts_with( $e->getMessage(), 'REFUND_CANCEL_COMMIT_UNKNOWN:' ) ) {
					LTMS_Core_Logger::critical(
						'REFUND_CANCEL_INDETERMINATE',
						sprintf( 'Reembolso #%d vendor #%d: cancel-hold indeterminado. Sin fallback ni retry automático: %s', $refund_id, $vendor_id, $e->getMessage() )
					);
					return false;
				}

				// DR2-REVIEW-P1-REFUND-FALLBACK: revalidar también tras el rollback.
				// Otro worker pudo completar release+debit mientras este fallaba;
				// clawback usa otra key y duplicaría el débito si no se consulta.
				$existing_debit_tx_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
						 WHERE `reference` IN (%s,%s) LIMIT 1",
						$debit_key,
						$clawback_key
					)
				);
				if ( $existing_debit_tx_id > 0 ) {
					return true;
				}

				// Reintento como clawback: cubre la carrera con el cron (el hold
				// fue liberado entre el lookup y la transacción — el dinero ya
				// está en disponible) y el caso de hold row stale. Si también
				// falla (floor/compliance freeze), queda el crítico manual.
				try {
					LTMS_Business_Wallet::debit_clawback(
						$vendor_id,
						$rev_amount,
						sprintf( 'Clawback reembolso #%d (pedido #%d) — fallback tras fallo de cancel-hold', $refund_id, $order_id ),
						$metadata,
						$order_id,
						$currency,
						sprintf( 'refund_clawback_r%d_v%d', $refund_id, $vendor_id )
					);
					// MONEY-E2E-REFUND-CANCEL-NEG-001: el clawback cubrió el monto,
					// pero el hold sigue 'held' y release_eligible_holds (cron diario,
					// solo status='held') lo liberaría después → doble pago al vendor.
					// Congelar para reconciliación manual (patrón REFUND_LEGACY_HOLD_FROZEN).
					self::freeze_holds_for_reconciliation( $vendor_id, $order_id, $refund_id );
					if ( class_exists( 'LTMS_Core_Logger' ) ) {
						LTMS_Core_Logger::warning(
							'REFUND_HOLD_CANCEL_FELL_BACK_TO_CLAWBACK',
							sprintf(
								'Reembolso #%d pedido #%d vendor #%d: cancel-hold falló (%s) — aplicado clawback directo.',
								$refund_id,
								$order_id,
								$vendor_id,
								$e->getMessage()
							)
						);
					}
					return true;
				} catch ( \Throwable $e2 ) {
					if ( class_exists( 'LTMS_Core_Logger' ) ) {
						LTMS_Core_Logger::critical(
							'REFUND_HOLD_CANCEL_FAILED',
							sprintf(
								'Reembolso #%d pedido #%d vendor #%d: cancelación de hold #%d falló (%s) y el clawback de fallback también (%s). Reconciliación manual requerida.',
								$refund_id,
								$order_id,
								$vendor_id,
								(int) $hold->id,
								$e->getMessage(),
								$e2->getMessage()
							),
							[ 'hold_id' => (int) $hold->id, 'amount' => $rev_amount, 'exception' => $e2->getMessage() ]
						);
					}
					return false;
				}
			}

			return true;
		}

		// 2. Sin hold activo (ya liberado o nunca existió) → clawback, pero solo
		// después de revalidar dedup en esta rama externa. El winner pudo cancelar
		// entre la primera dedup y el SELECT inicial: no duplicar con otra key.
		$existing_debit_tx_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
				 WHERE `reference` IN (%s,%s) LIMIT 1",
				$debit_key,
				$clawback_key
			)
		);
		if ( $existing_debit_tx_id > 0 ) {
			return true;
		}

		try {
			LTMS_Business_Wallet::debit_clawback(
				$vendor_id,
				$rev_amount,
				sprintf( 'Clawback reembolso #%d (pedido #%d) — vendor_net reversado', $refund_id, $order_id ),
				$metadata,
				$order_id,
				$currency,
				$clawback_key
			);
		} catch ( \Throwable $e ) {
			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::critical(
					'REFUND_CLAWBACK_FAILED',
					sprintf(
						'Reembolso #%d pedido #%d vendor #%d: clawback de $%.2f falló: %s. Reconciliación manual requerida.',
						$refund_id,
						$order_id,
						$vendor_id,
						$rev_amount,
						$e->getMessage()
					),
					[ 'amount' => $rev_amount, 'exception' => $e->getMessage() ]
				);
			}
			return false;
		}

		return true;
	}

	/**
	 * Marca las filas de comisión del vendor como 'reversed' (reembolso total).
	 * Los reportes que filtran status IN ('paid','approved') las excluyen;
	 * auditor-export / fiscal-exporter / dashboard fiscal se parcheados en el
	 * mismo ciclo para excluir 'reversed' explícitamente.
	 *
	 * @param int   $vendor_id  ID del vendor.
	 * @param int   $order_id   ID del pedido.
	 * @param bool  $is_full    True si el reembolso es total.
	 * @param int   $refund_id  ID del reembolso (trazabilidad en notes).
	 * @param float $ratio      Fracción reembolsada.
	 * @return void
	 */
	public static function reverse_commission_rows( int $vendor_id, int $order_id, bool $is_full, int $refund_id, float $ratio ): bool {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund ) {
			return false;
		}
		$vendors = self::resolve_vendors( $order );
		$known_vendor = array_filter(
			$vendors,
			static fn( array $vendor ): bool => (int) $vendor['vendor_id'] === $vendor_id
		);
		if ( empty( $vendors ) || empty( $known_vendor ) ) {
			return false;
		}

		$refunds = is_callable( [ $order, 'get_refunds' ] ) ? $order->get_refunds() : [];
		if ( empty( $refunds ) ) {
			$refunds = [ $refund ];
		}
		$order_total     = max( 0.0, (float) $order->get_total() );
		$cumulative_ratio = 0.0;
		foreach ( $refunds as $historical_refund ) {
			if ( is_numeric( $historical_refund ) ) {
				$historical_refund = wc_get_order( (int) $historical_refund );
			}
			if ( ! $historical_refund || ! is_callable( [ $historical_refund, 'get_amount' ] ) ) {
				continue;
			}
			$historical_id = (int) $historical_refund->get_id();
			$amount        = abs( (float) $historical_refund->get_amount() );
			$fallback      = $order_total > 0.0 ? min( 1.0, $amount / $order_total ) : 0.0;
			$allocations   = self::resolve_vendor_refund_allocations( $order, $historical_refund, $vendors, $fallback );
			$allocation    = $allocations[ $vendor_id ] ?? null;
			if ( ! $allocation ) {
				continue;
			}
			$cumulative_ratio += (float) $allocation['ratio'];
			if ( (float) $allocation['ratio'] <= 0.0 && (float) $allocation['gross'] <= 0.0 && (float) ( $allocation['tax'] ?? 0.0 ) <= 0.0 ) {
				continue;
			}
			$vendor_full = $cumulative_ratio >= 0.999 || ( $is_full && $historical_id === $refund_id );
			if ( ! self::insert_refund_adjustment( $vendor_id, $order_id, $historical_id, $allocation, $vendor_full, $historical_refund, $order ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * TRIB-REFUND-ADJUSTMENT-2026-12-10: contrapartida negativa inmutable e
	 * idempotente por (order_id, vendor_id, refund_id). Nunca reescribe la venta.
	 * TRIB-REFUND-LINE-TAX-2026-12-11: usa línea/impuesto y fecha del refund.
	 */
	private static function insert_refund_adjustment( int $vendor_id, int $order_id, int $refund_id, array $allocation, bool $is_final, $refund, $order ): bool {
		global $wpdb;

		if ( (float) $allocation['ratio'] <= 0.0 && (float) $allocation['gross'] <= 0.0 && (float) ( $allocation['tax'] ?? 0.0 ) <= 0.0 ) {
			return true;
		}

		$lock_name = sprintf( 'ltms_refund_comm_%d_%d', $order_id, $vendor_id );
		$locked    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
		if ( (int) $locked !== 1 ) {
			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::critical(
					'REFUND_ADJUSTMENT_LOCK_FAILED',
					sprintf( 'No se pudo bloquear ajuste fiscal refund #%d pedido #%d vendor #%d.', $refund_id, $order_id, $vendor_id )
				);
			}
			return false;
		}

		try {
			$table = $wpdb->prefix . 'lt_commissions';
			$existing = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM `{$table}`
				 WHERE order_id = %d AND vendor_id = %d AND type = 'refund_adjustment'
				   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.refund_id')) = %d LIMIT 1",
				$order_id,
				$vendor_id,
				$refund_id
			) );
			if ( $existing > 0 ) {
				return true;
			}

			$original = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM `{$table}`
				 WHERE order_id = %d AND vendor_id = %d AND type != 'refund_adjustment'
				 ORDER BY id ASC LIMIT 1",
				$order_id,
				$vendor_id
			) );
			if ( ! $original ) {
				if ( class_exists( 'LTMS_Core_Logger' ) ) {
					LTMS_Core_Logger::critical(
						'REFUND_ADJUSTMENT_ORIGINAL_MISSING',
						sprintf( 'No hay comisión original para ajustar refund #%d pedido #%d vendor #%d.', $refund_id, $order_id, $vendor_id )
					);
				}
				return false;
			}

			$original_status = (string) ( $original->status ?? '' );
			if ( ! in_array( $original_status, [ 'paid', 'approved' ], true ) ) {
				if ( class_exists( 'LTMS_Core_Logger' ) ) {
					LTMS_Core_Logger::critical(
						'REFUND_ADJUSTMENT_ORIGINAL_NOT_SETTLED',
						sprintf( 'Comisión original #%d en estado %s; no se crea un negativo desparejado para refund #%d.', (int) $original->id, $original_status, $refund_id )
					);
				}
				return false;
			}

			$amounts = self::calculate_refund_adjustment_amounts( $original, $allocation );
			if ( $is_final ) {
				$amounts = self::apply_refund_adjustment_remainders( $original, $order_id, $vendor_id, $refund_id, $amounts );
			}
			$refund_date = self::get_refund_datetime( $refund );
			$fields = [
				'order_id'         => [ $order_id, '%d' ],
				'vendor_id'        => [ $vendor_id, '%d' ],
				'type'             => [ 'refund_adjustment', '%s' ],
				'gross_amount'     => [ -$amounts['gross_amount'], '%f' ],
				'commission_rate'  => [ 0.0, '%f' ],
				'commission_amount'=> [ -$amounts['commission_amount'], '%f' ],
				'vendor_amount'    => [ -$amounts['vendor_amount'], '%f' ],
				'tax_withholding'  => [ -$amounts['tax_withholding'], '%f' ],
				'iva_amount'       => [ -$amounts['iva_amount'], '%f' ],
				'currency'         => [ (string) $original->currency, '%s' ],
				'country_code'     => [ (string) $original->country_code, '%s' ],
				'status'           => [ $original_status, '%s' ],
				'strategy_applied' => [ 'refund_adjustment', '%s' ],
				'notes'            => [ sprintf( 'refund_adjustment:%d:vendor:%d:original:%d', $refund_id, $vendor_id, (int) $original->id ), '%s' ],
				'metadata'         => [ wp_json_encode( [
					'refund_id'              => $refund_id,
					'original_commission_id' => (int) $original->id,
					'ratio'                  => (float) $allocation['ratio'],
					'refunded_tax'           => $allocation['tax'],
					'basis'                  => (string) $allocation['basis'],
					'refund_item_ids'        => array_values( array_filter( array_column( $allocation['lines'], 'refund_item_id' ) ) ),
					'refund_date'            => $refund_date,
					'adjustment_for'         => 'refund',
				] ), '%s' ],
				'created_at'       => [ $refund_date, '%s' ],
				'updated_at'       => [ $refund_date, '%s' ],
			];

			$copy_fields = [
				'order_item_id' => '%d', 'product_id' => '%d',
				'service_type' => '%s', 'payment_method' => '%s',
				'payment_method_buyer' => '%s', 'payment_method_vendor' => '%s', 'payment_method_platform' => '%s',
				'rfc_cliente' => '%s', 'customer_rfc' => '%s',
				'vendor_rfc' => '%s', 'vendor_curp' => '%s', 'vendor_clabe' => '%s',
				'vendor_nit' => '%s', 'vendor_regime' => '%s', 'vendor_ciiu' => '%s', 'vendor_municipality' => '%s',
				'is_import' => '%d', 'is_hospedaje' => '%d', 'property_address_mx' => '%s',
			];
			foreach ( $copy_fields as $field => $format ) {
				if ( property_exists( $original, $field ) ) {
					$fields[ $field ] = [ $original->$field, $format ];
				}
			}

			foreach ( [ 'iva_retenido', 'ieps_retenido', 'aranceles_amount' ] as $field ) {
				if ( property_exists( $original, $field ) ) {
					$fields[ $field ] = [ -$amounts[ $field ], '%f' ];
				}
			}

			// El UUID de una nota nueva nunca copia el UUID de la factura original.
			$fields['cfdi_folio']     = [ '', '%s' ];
			$fields['sat_cfdi_folio'] = [ '', '%s' ];

			$per_tax = [
				'retefuente_amount'  => -$amounts['retefuente_amount'],
				'retefuente_rate'    => 0.0,
				'reteiva_amount'     => -$amounts['reteiva_amount'],
				'reteiva_rate'       => 0.0,
				'reteica_amount'     => -$amounts['reteica_amount'],
				'reteica_rate'       => 0.0,
				'isr_amount'         => -$amounts['isr_amount'],
				'isr_rate'           => 0.0,
				'ieps_amount'        => -$amounts['ieps_amount'],
				'ieps_rate'          => 0.0,
				'impoconsumo_amount' => -$amounts['impoconsumo_amount'],
			];
			$available = class_exists( 'LTMS_Business_Order_Split' )
				? LTMS_Business_Order_Split::available_per_tax_columns()
				: array_fill_keys( array_keys( $per_tax ), true );
			foreach ( array_intersect_key( $per_tax, $available ) as $field => $value ) {
				$fields[ $field ] = [ $value, '%f' ];
			}

			$data = [];
			$formats = [];
			foreach ( $fields as $field => [ $value, $format ] ) {
				$data[ $field ] = $value;
				$formats[] = $format;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$inserted = $wpdb->insert( $table, $data, $formats );
			if ( $inserted === false ) {
				if ( class_exists( 'LTMS_Core_Logger' ) ) {
					LTMS_Core_Logger::critical(
						'REFUND_ADJUSTMENT_INSERT_FAILED',
						sprintf( 'No se pudo insertar ajuste refund #%d pedido #%d vendor #%d: %s', $refund_id, $order_id, $vendor_id, $wpdb->last_error )
					);
				}
				return false;
			}

			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::info(
					'REFUND_ADJUSTMENT_RECORDED',
					sprintf(
						'Reembolso #%d pedido #%d vendor #%d: contrapartida %+.2f (ratio %.6f), original #%d.',
						$refund_id,
						$order_id,
						$vendor_id,
						$data['gross_amount'],
						(float) $allocation['ratio'],
						(int) $original->id
					),
					[ 'order_id' => $order_id, 'refund_id' => $refund_id, 'vendor_id' => $vendor_id, 'original_id' => (int) $original->id, 'ratio' => (float) $allocation['ratio'], 'basis' => (string) $allocation['basis'] ]
				);
			}
			return true;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * Calcula montos positivos; el INSERT los convierte en contrapartidas.
	 * Retenciones/vendor_net siguen el neto real de cada línea. Los impuestos
	 * indirectos usan el total efectivamente devuelto y su composición original.
	 */
	private static function calculate_refund_adjustment_amounts( $original, array $allocation ): array {
		$fields = [
			'gross_amount', 'commission_amount', 'vendor_amount', 'tax_withholding',
			'iva_amount', 'ieps_amount', 'impoconsumo_amount', 'iva_retenido',
			'ieps_retenido', 'aranceles_amount', 'retefuente_amount',
			'reteiva_amount', 'reteica_amount', 'isr_amount',
		];
		$original_gross = max( 0.0, (float) ( $original->gross_amount ?? 0.0 ) );
		$gross          = 'global_fallback' === $allocation['basis'] && (float) $allocation['gross'] <= 0.0
			? $original_gross * (float) $allocation['ratio']
			: min( $original_gross, max( 0.0, (float) $allocation['gross'] ) );
		$ratio          = $original_gross > 0.0
			? min( 1.0, $gross / $original_gross )
			: min( 1.0, max( 0.0, (float) $allocation['ratio'] ) );
		$amounts        = [];
		foreach ( $fields as $field ) {
			$amounts[ $field ] = round( max( 0.0, (float) ( $original->$field ?? 0.0 ) ) * $ratio, 2 );
		}
		$amounts['gross_amount'] = round( $gross, 2 );

		if ( 'line_tax' === $allocation['basis'] && null !== $allocation['tax'] ) {
			$customer_taxes = self::calculate_refund_customer_tax_amounts( $original, $allocation );
			foreach ( [ 'iva_amount', 'ieps_amount', 'impoconsumo_amount' ] as $field ) {
				$amounts[ $field ] = $customer_taxes[ $field ];
			}
		}
		return $amounts;
	}

	private static function calculate_refund_customer_tax_amounts( $original, array $allocation ): array {
		$amounts = [ 'iva_amount' => 0.0, 'ieps_amount' => 0.0, 'impoconsumo_amount' => 0.0 ];
		$metadata = json_decode( (string) ( $original->metadata ?? '{}' ), true );
		$per_item = [];
		foreach ( (array) ( $metadata['per_item'] ?? [] ) as $entry ) {
			$product_id = (int) ( $entry['product_id'] ?? 0 );
			if ( $product_id > 0 && isset( $entry['breakdown'] ) && is_array( $entry['breakdown'] ) ) {
				$per_item[ $product_id ] = $entry['breakdown'];
			}
		}
		$original_gross = max( 0.0, (float) ( $original->gross_amount ?? 0.0 ) );
		foreach ( $allocation['lines'] as $line ) {
			$breakdown = $per_item[ (int) $line['product_id'] ] ?? null;
			$components = [];
			foreach ( [ 'iva_amount' => 'iva', 'ieps_amount' => 'ieps', 'impoconsumo_amount' => 'impoconsumo' ] as $field => $key ) {
				if ( null !== $breakdown ) {
					$components[ $field ] = max( 0.0, (float) ( $breakdown[ $key ] ?? 0.0 ) );
				} else {
					$line_share = $original_gross > 0.0 ? (float) $line['original_gross'] / $original_gross : 0.0;
					$components[ $field ] = max( 0.0, (float) ( $original->$field ?? 0.0 ) ) * $line_share;
				}
			}
			$component_total = array_sum( $components );
			$line_ratio      = (float) $line['original_gross'] > 0.0
				? min( 1.0, (float) $line['gross'] / (float) $line['original_gross'] )
				: 0.0;
			if ( null === $line['tax'] ) {
				foreach ( $components as $field => $value ) {
					$amounts[ $field ] += $value * $line_ratio;
				}
				continue;
			}
			$actual_tax = max( 0.0, (float) $line['tax'] );
			if ( $component_total <= 0.0 ) {
				// Pedidos legacy sin desglose: WC conoce el impuesto devuelto, pero
				// no su tipo. Se conserva como IVA y queda log para conciliación.
				$amounts['iva_amount'] += $actual_tax;
				if ( $actual_tax > 0.0 && class_exists( 'LTMS_Core_Logger' ) ) {
					LTMS_Core_Logger::critical(
						'REFUND_TAX_COMPONENT_FALLBACK',
						sprintf( 'Reembolso con impuesto %.2f sin composición original; se conserva como IVA para no perder el ajuste.', $actual_tax )
					);
				}
				continue;
			}
			foreach ( $components as $field => $value ) {
				$amounts[ $field ] += $actual_tax * ( $value / $component_total );
			}
		}
		foreach ( $amounts as $field => $value ) {
			$amounts[ $field ] = round( $value, 2 );
		}
		return $amounts;
	}

	/**
	 * Al cerrar el 100%, ajusta la última contrapartida al remanente persistido.
	 */
	private static function apply_refund_adjustment_remainders( $original, int $order_id, int $vendor_id, int $refund_id, array $amounts ): array {
		global $wpdb;
		$fields = array_values( array_filter(
			array_keys( $amounts ),
			static fn( string $field ): bool => property_exists( $original, $field )
		) );
		if ( empty( $fields ) ) {
			return $amounts;
		}
		$select = implode( ', ', array_map(
			static fn( string $field ): string => "COALESCE(SUM(`{$field}`),0) AS `{$field}`",
			$fields
		) );
		$table = $wpdb->prefix . 'lt_commissions';
		$sums  = $wpdb->get_row( $wpdb->prepare(
			"SELECT {$select} FROM `{$table}`
			 WHERE order_id = %d AND vendor_id = %d AND type = 'refund_adjustment'
			   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.refund_id')) != %d",
			$order_id,
			$vendor_id,
			$refund_id
		) );
		if ( ! $sums ) {
			return $amounts;
		}
		foreach ( $fields as $field ) {
			$previous = abs( (float) ( $sums->$field ?? 0.0 ) );
			$remaining = max( 0.0, (float) ( $original->$field ?? 0.0 ) - $previous );
			$amounts[ $field ] = round( $remaining, 2 );
		}
		return $amounts;
	}

	private static function get_refund_datetime( $refund ): string {
		if ( is_callable( [ $refund, 'get_date_created' ] ) ) {
			$date = $refund->get_date_created();
			if ( $date && is_callable( [ $date, 'format' ] ) ) {
				return $date->format( 'Y-m-d H:i:s' );
			}
		}
		return LTMS_Utils::now_utc();
	}

	/**
	 * Vincula el documento externo con las contrapartidas internas sin copiar
	 * el UUID/folio de la factura original.
	 */
	public static function attach_credit_note_reference( int $order_id, int $refund_id, string $provider, string $note_id, string $number ): bool {
		global $wpdb;
		if ( ! in_array( $provider, [ 'alegra', 'siigo' ], true ) || '' === $note_id ) {
			return false;
		}
		$table = $wpdb->prefix . 'lt_commissions';
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, metadata FROM `{$table}`
			 WHERE order_id = %d AND type = 'refund_adjustment'
			   AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.refund_id')) = %d",
			$order_id,
			$refund_id
		) );
		if ( null === $rows ) {
			return false;
		}
		foreach ( $rows as $row ) {
			$metadata = json_decode( (string) ( $row->metadata ?? '{}' ), true ) ?: [];
			$metadata['credit_notes'][ $provider ] = [
				'id'     => $note_id,
				'number' => $number,
			];
			$updated = $wpdb->update(
				$table,
				[ 'metadata' => wp_json_encode( $metadata ) ],
				[ 'id' => (int) $row->id ],
				[ '%s' ],
				[ '%d' ]
			);
			if ( false === $updated ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * POST-01 fase 3 FIX (2026-11-27): revierte los créditos de REFERIDO del
	 * pedido (red MLM — distribute_commissions() acredita vía Wallet::credit
	 * con metadata $.type='referral', M-105), prorrateados al monto
	 * reembolsado. El referido puede haber retirado: el clawback permite
	 * saldo negativo (se recupera de ventas futuras).
	 *
	 * @param int   $order_id  ID del pedido.
	 * @param int   $refund_id ID del reembolso.
	 * @param float $ratio     Fracción reembolsada (este refund).
	 * @return float Total revertido.
	 */
	public static function reverse_referral_credits( int $order_id, int $refund_id, float $ratio, ?float $cumulative_ratio = null ): float {
		global $wpdb;

		if ( ! class_exists( 'LTMS_Business_Wallet' ) || $ratio <= 0.0 ) {
			return 0.0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$referral_txs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, vendor_id, amount, currency FROM `{$wpdb->prefix}lt_wallet_transactions`
				 WHERE order_id = %d AND type = 'credit' AND status = 'completed'
				   AND JSON_UNQUOTE( JSON_EXTRACT( metadata, '$.type' ) ) IN ('referral','referral_commission')",
				$order_id
			)
		);

		if ( empty( $referral_txs ) ) {
			return 0.0;
		}

		$total = 0.0;

		foreach ( $referral_txs as $tx ) {
			if ( null !== $cumulative_ratio && $cumulative_ratio >= 0.999 ) {
				$previous_reversed = self::get_referral_reversed_total( $order_id, (int) $tx->id, $refund_id );
				$rev = max( 0.0, round( (float) $tx->amount - $previous_reversed, 2 ) );
			} else {
				$rev = round( ( (float) $tx->amount ) * $ratio, 2 );
			}
			if ( $rev <= 0.0 ) {
				continue;
			}

			try {
				LTMS_Business_Wallet::debit_clawback(
					(int) $tx->vendor_id,
					$rev,
					sprintf( 'Clawback referido reembolso #%d (pedido #%d)', $refund_id, $order_id ),
					[
						'type'           => 'refund_reversal',
						'referral_tx_id' => (int) $tx->id,
						'order_id'       => $order_id,
						'refund_id'      => $refund_id,
					],
					$order_id,
					(string) ( $tx->currency ?? '' ),
					sprintf( 'referral_reversal_r%d_t%d', $refund_id, (int) $tx->id )
				);
				$total += $rev;
			} catch ( \Throwable $e ) {
				if ( class_exists( 'LTMS_Core_Logger' ) ) {
					LTMS_Core_Logger::critical(
						'REFERRAL_CLAWBACK_FAILED',
						sprintf(
							'Reembolso #%1$d pedido #%2$d: clawback de referido $%3$.2f (tx #%4$d, vendor #%5$d) falló: %6$s. Reconciliación manual requerida.',
							$refund_id,
							$order_id,
							$rev,
							(int) $tx->id,
							(int) $tx->vendor_id,
							$e->getMessage()
						)
					);
				}
			}
		}

		if ( $total > 0 && class_exists( 'LTMS_Core_Logger' ) ) {
			LTMS_Core_Logger::info(
				'REFERRAL_REVERSED',
				sprintf(
					'Reembolso #%1$d pedido #%2$d: $%3$.2f de referidos revertidos (ratio %4$.2f).',
					$refund_id,
					$order_id,
					$total,
					$ratio
				)
			);
		}

		return $total;
	}

	/**
	 * Notifica a los vendors afectados (patrón CP-BUG-6).
	 *
	 * @param int   $order_id  ID del pedido.
	 * @param int   $refund_id ID del reembolso.
	 * @param array $reversed  Vendors revertidos.
	 * @param float $ratio     Fracción reembolsada.
	 * @return void
	 */
	private static function notify_vendors( int $order_id, int $refund_id, array $reversed, float $ratio ): void {
		if ( ! function_exists( 'wp_mail' ) ) {
			return;
		}

		foreach ( $reversed as $r ) {
			// Solo notificar vendors cuyo dinero SÍ se revirtió (wallet OK o
			// ya manejado por la disputa). Un clawback fallido lo absorbe la
			// plataforma — el vendor no pierde nada y no debe recibir el email.
			if ( empty( $r['wallet'] ) ) {
				continue;
			}
			$vendor_id = (int) $r['vendor_id'];
			$user      = get_userdata( $vendor_id );
			if ( ! $user || empty( $user->user_email ) ) {
				continue;
			}

			$subject = sprintf(
				/* translators: 1: pedido, 2: monto */
				__( 'Pedido #%1$s reembolsado — reversión de $%2$s en tu wallet', 'ltms' ),
				$order_id,
				number_format( (float) $r['amount'], 2 )
			);
			$message = sprintf(
				/* translators: 1: pedido, 2: reembolso, 3: monto, 4: porcentaje */
				__(
					"Hola,\n\nEl pedido #%1\$s fue reembolsado al cliente (reembolso #%2\$s, %4\$s%% del total).\n\nSe revirtió $%3\$s de tu wallet asociado a ese pedido." .
					" Si el monto ya había sido retirado, tu wallet queda en negativo y se recupera con tus próximas ventas.\n\n" .
					"Si consideras esto un error, responde a este correo para revisarlo con soporte.\n\n— Plataforma",
					'ltms'
				),
				$order_id,
				$refund_id,
				number_format( (float) $r['amount'], 2 ),
				number_format( (float) ( $r['ratio'] ?? $ratio ) * 100, 0 )
			);

			wp_mail( $user->user_email, $subject, $message );
		}
	}
}
