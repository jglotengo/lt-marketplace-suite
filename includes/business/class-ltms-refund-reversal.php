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

			if ( $vendor_id <= 0 ) {
				continue;
			}

			$wallet_handled = isset( $dispute_debited[ $vendor_id ] );

			// TRIB-E2E-2026-12-09-13 FIX: wallet solo se mueve con monto
			// positivo, pero al 100% acumulado TODAS las filas originales
			// deben evaluarse aunque este refund no afecte al vendor actual.
			if ( $rev_amount > 0.0 && ! $wallet_handled ) {
				$wallet_handled = self::reverse_wallet_for_vendor( $vendor_id, $order_id, $refund_id, $rev_amount );
			}

			self::reverse_commission_rows( $vendor_id, $order_id, $is_full, $refund_id, $vendor_ratio );

			if ( $rev_amount > 0.0 ) {
				$reversed[] = [
					'vendor_id' => $vendor_id,
					'amount'    => $rev_amount,
					'ratio'     => $vendor_ratio,
					'wallet'    => $wallet_handled,
				];
			}
		}

		// POST-01 fase 3: revertir también los créditos de REFERIDO del pedido
		// (red MLM — distribute_commissions acredita vía Wallet::credit con
		// metadata $.type='referral'), prorrateados al mismo ratio.
		self::reverse_referral_credits( $order_id, $refund_id, $ratio );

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
		$ratios = [];
		foreach ( $vendors as $vendor ) {
			$ratios[ (int) $vendor['vendor_id'] ] = $fallback_ratio;
		}

		$known_vendors = array_fill_keys( array_keys( $ratios ), true );
		$refunded      = [];
		$unresolved    = false;
		foreach ( $refund->get_items() as $item ) {
			$amount = abs( (float) $item->get_total() );
			if ( $amount <= 0.0 ) {
				continue;
			}
			$product_id = (int) $item->get_product_id();
			$vendor_id  = (int) get_post_meta( $product_id, '_ltms_vendor_id', true );
			if ( $vendor_id <= 0 ) {
				$vendor_id = (int) get_post_field( 'post_author', $product_id );
			}
			if ( $vendor_id <= 0 || ! isset( $known_vendors[ $vendor_id ] ) ) {
				$unresolved = true;
				break;
			}
			$refunded[ $vendor_id ] = ( $refunded[ $vendor_id ] ?? 0.0 ) + $amount;
		}

		if ( $unresolved ) {
			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::critical(
					'REFUND_ITEM_VENDOR_UNRESOLVED',
					'No se pudo asignar una línea del reembolso a un vendor del split; se usa prorrateo global conservador.'
				);
			}
			return $ratios;
		}

		if ( empty( $refunded ) ) {
			return $ratios;
		}

		foreach ( $ratios as $vendor_id => $_ ) {
			$ratios[ $vendor_id ] = 0.0;
		}
		foreach ( $vendors as $vendor ) {
			$vendor_id = (int) $vendor['vendor_id'];
			$gross     = (float) ( $vendor['gross_amount'] ?? 0.0 );
			if ( ! isset( $refunded[ $vendor_id ] ) ) {
				continue;
			}
			if ( $gross <= 0.0 ) {
				if ( class_exists( 'LTMS_Core_Logger' ) ) {
					LTMS_Core_Logger::critical(
						'REFUND_VENDOR_GROSS_MISSING',
						sprintf( 'Vendor #%d tiene líneas reembolsadas pero gross_amount=0; se usa ratio global para ese vendor.', $vendor_id )
					);
				}
				$ratios[ $vendor_id ] = $fallback_ratio;
				continue;
			}
			$ratios[ $vendor_id ] = min( 1.0, $refunded[ $vendor_id ] / $gross );
		}

		return $ratios;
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
	public static function reverse_wallet_for_vendor( int $vendor_id, int $order_id, int $refund_id, float $rev_amount ): bool {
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
			return self::reverse_wallet_for_vendor_locked( $vendor_id, $order_id, $refund_id, $rev_amount );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	private static function reverse_wallet_for_vendor_locked( int $vendor_id, int $order_id, int $refund_id, float $rev_amount ): bool {
		global $wpdb;

		if ( ! class_exists( 'LTMS_Business_Wallet' ) ) {
			return false;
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

		// 1. Hold activo → cancelar (release + debit atómicos).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$hold = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, amount, status, reason FROM `{$wpdb->prefix}lt_wallet_holds`
				 WHERE vendor_id = %d AND order_id = %d AND status IN ( 'held', 'frozen' )
				 ORDER BY id DESC LIMIT 1",
				$vendor_id,
				$order_id
			)
		);

		if ( $existing_reversal_tx_id > 0 ) {
			// DR2-REVIEW-P1-REFUND-LEGACY: un hold activo ya reconciliado es
			// replay de lectura. Un hold activo LEGACY sin esa marca puede estar
			// inconsistente: congelarlo para revisión, no devolver éxito ni liberarlo.
			if ( $hold && ( $hold->reason ?? '' ) === 'refund_reconciled' ) {
				return true;
			}
			if ( $hold ) {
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

		if ( $hold ) {
			try {
				LTMS_Business_Wallet::prepare_transaction();
				$started = $wpdb->query( 'START TRANSACTION' );
				if ( $started === false ) {
					throw new \RuntimeException( 'REFUND_CANCEL_START_FAILED: ' . $wpdb->last_error );
				}

				// DR2-REVIEW-P1-REFUND-CONCURRENCY: releer el hold bloqueado
				// antes de calcular el remanente. Dos parciales nunca usan el monto viejo.
				$hold = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT id, amount, status, reason FROM `{$wpdb->prefix}lt_wallet_holds`
						 WHERE vendor_id = %d AND order_id = %d AND status IN ('held','frozen')
						 ORDER BY id DESC LIMIT 1 FOR UPDATE",
						$vendor_id,
						$order_id
					)
				);
				// DR2-REVIEW-P1-REFUND-CONCURRENCY: revalidar dedup DESPUÉS
				// del lock y TAMBIÉN cuando el ganador ya canceló el hold,
				// antes de permitir cualquier fallback con otra idempotency key.
				$existing_reversal_tx_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
						 WHERE `reference` IN (%s,%s,%s) LIMIT 1",
						$release_key,
						$debit_key,
						$clawback_key
					)
				);
				if ( $existing_reversal_tx_id > 0 ) {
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
					'',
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
					'',
					$debit_key,
					true
				);

				// DR2-REVIEW-P1-REFUND: actualizar el hold en la MISMA transacción.
				if ( $rev_amount >= $hold_amount - self::EPSILON ) {
					$hold_row_updated = $wpdb->update(
						"{$wpdb->prefix}lt_wallet_holds",
						[ 'status' => 'cancelled', 'released_at' => gmdate( 'Y-m-d H:i:s' ) ],
						[ 'id' => (int) $hold->id, 'status' => $hold->status ?? 'held' ],
						[ '%s', '%s' ],
						[ '%d', '%s' ]
					);
				} else {
					$remaining_amount = round( $hold_amount - $cancel_amount, 2 );
					$hold_row_updated = $wpdb->update(
						"{$wpdb->prefix}lt_wallet_holds",
						[ 'amount' => $remaining_amount, 'reason' => 'refund_reconciled' ],
						[ 'id' => (int) $hold->id, 'status' => $hold->status ?? 'held' ],
						[ '%f', '%s' ],
						[ '%d', '%s' ]
					);
				}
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
				$existing_reversal_tx_id = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
						 WHERE `reference` IN (%s,%s,%s) LIMIT 1",
						$release_key,
						$debit_key,
						$clawback_key
					)
				);
				if ( $existing_reversal_tx_id > 0 ) {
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
						'',
						sprintf( 'refund_clawback_r%d_v%d', $refund_id, $vendor_id )
					);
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
		$existing_reversal_tx_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM `{$wpdb->prefix}lt_wallet_transactions`
				 WHERE `reference` IN (%s,%s,%s) LIMIT 1",
				$release_key,
				$debit_key,
				$clawback_key
			)
		);
		if ( $existing_reversal_tx_id > 0 ) {
			return true;
		}

		try {
			LTMS_Business_Wallet::debit_clawback(
				$vendor_id,
				$rev_amount,
				sprintf( 'Clawback reembolso #%d (pedido #%d) — vendor_net reversado', $refund_id, $order_id ),
				$metadata,
				$order_id,
				'',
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
	public static function reverse_commission_rows( int $vendor_id, int $order_id, bool $is_full, int $refund_id, float $ratio ): void {
		global $wpdb;

		if ( ! $is_full ) {
			// Reembolso parcial que NO completa el 100% acumulado (docblock de
			// la clase): las filas de comisión siguen vigentes por ahora.
			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::info(
					'REFUND_PARTIAL_NO_COMMISSION_REVERSAL',
					sprintf(
						'Reembolso #%d pedido #%d vendor #%d: parcial (%.2f%%) — filas de comisión sin revertir (fase 2).',
						$refund_id,
						$order_id,
						$vendor_id,
						$ratio * 100
					)
				);
			}
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$wpdb->prefix}lt_commissions`
				 SET status = 'reversed', notes = CONCAT( COALESCE( notes, '' ), %s )
				 WHERE order_id = %d AND vendor_id = %d AND status NOT IN ( 'reversed' )",
				sprintf( ' | reversed by refund #%d (POST-01)', $refund_id ),
				$order_id,
				$vendor_id
			)
		);

		if ( false === $updated ) {
			if ( class_exists( 'LTMS_Core_Logger' ) ) {
				LTMS_Core_Logger::critical(
					'REFUND_COMMISSION_REVERSAL_FAILED',
					sprintf(
						'Reembolso #%d pedido #%d vendor #%d: UPDATE de lt_commissions falló (last_error=%s). Los reportes SAT/DIAN seguirán contando esta comisión.',
						$refund_id,
						$order_id,
						$vendor_id,
						$wpdb->last_error
					)
				);
			}
		}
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
	public static function reverse_referral_credits( int $order_id, int $refund_id, float $ratio ): float {
		global $wpdb;

		if ( ! class_exists( 'LTMS_Business_Wallet' ) || $ratio <= 0.0 ) {
			return 0.0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$referral_txs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, vendor_id, amount FROM `{$wpdb->prefix}lt_wallet_transactions`
				 WHERE order_id = %d AND type = 'credit' AND status = 'completed'
				   AND JSON_UNQUOTE( JSON_EXTRACT( metadata, '$.type' ) ) = 'referral'",
				$order_id
			)
		);

		if ( empty( $referral_txs ) ) {
			return 0.0;
		}

		$total = 0.0;

		foreach ( $referral_txs as $tx ) {
			$rev = round( ( (float) $tx->amount ) * $ratio, 2 );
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
					'',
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
