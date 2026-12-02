<?php
/**
 * LTMS Admin — Panel de Despacho Dropi (KACHÉ)
 *
 * Muestra, dentro del pedido de WooCommerce, qué productos provienen de
 * Dropi y cómo localizarlos para despacharlos:
 *
 *   ID Dropi · Proveedor (ID y nombre) · Costo unitario · Margen neto
 *   · enlace al panel del proveedor en Dropi.
 *
 * También añade una caja "Origen Dropi" en la edición del producto con la
 * misma trazabilidad (meta `_ltms_dropi_*` que escribe LTMS_Business_Dropi_Sync).
 *
 * Compatible con pedidos clásicos (shop_order) y HPOS (wc-orders).
 *
 * @package    LTMS
 * @subpackage LTMS/includes/admin
 * @version    1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LTMS_Admin_Dropi_Order
 */
class LTMS_Admin_Dropi_Order {

	/**
	 * Registra los metaboxes.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes', [ self::class, 'register_metaboxes' ] );
	}

	/**
	 * Registra la caja en pedidos (clásico + HPOS) y en productos.
	 *
	 * @return void
	 */
	public static function register_metaboxes(): void {
		// Pedido: clásico y HPOS.
		foreach ( [ 'shop_order', 'woocommerce_page_wc-orders' ] as $screen ) {
			add_meta_box(
				'ltms-dropi-order-dispatch',
				__( '📦 Despacho Dropi (KACHÉ)', 'ltms' ),
				[ self::class, 'render_order_box' ],
				$screen,
				'normal',
				'high'
			);
		}

		// Producto: origen/trazabilidad.
		add_meta_box(
			'ltms-dropi-product-origin',
			__( 'Origen Dropi', 'ltms' ),
			[ self::class, 'render_product_box' ],
			'product',
			'side',
			'default'
		);
	}

	/**
	 * Caja del pedido: lista de ítems que vienen de Dropi con sus datos de despacho.
	 *
	 * @param mixed $post_or_order WP_Post (clásico) o WC_Order (HPOS).
	 * @return void
	 */
	public static function render_order_box( $post_or_order ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = $post_or_order instanceof \WC_Order
			? $post_or_order
			: wc_get_order( is_object( $post_or_order ) ? $post_or_order->ID : 0 );

		if ( ! $order ) {
			echo '<p>' . esc_html__( 'No se pudo cargar el pedido.', 'ltms' ) . '</p>';
			return;
		}

		$filas = [];
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}

			$dropi_id = (string) $product->get_meta( LTMS_Business_Dropi_Sync::META_DROPI_ID );
			if ( '' === $dropi_id ) {
				continue; // no es un producto Dropi
			}

			$filas[] = [
				'nombre'    => $item->get_name(),
				'cantidad'  => (int) $item->get_quantity(),
				'dropi_id'  => $dropi_id,
				'prov_id'   => (string) $product->get_meta( '_ltms_dropi_supplier_id' ),
				'prov_name' => (string) $product->get_meta( '_ltms_dropi_supplier_name' ),
				'costo'     => (float) $product->get_meta( '_ltms_dropi_costo' ),
				'margen'    => (float) $product->get_meta( '_ltms_dropi_margen_neto' ),
			];
		}

		if ( empty( $filas ) ) {
			echo '<p>' . esc_html__( 'Este pedido no contiene productos de Dropi.', 'ltms' ) . '</p>';
			return;
		}

		echo '<p style="margin:0 0 8px">' . esc_html__( 'Para despachar: crea el pedido en Dropi con el proveedor indicado, usando el ID Dropi de cada producto.', 'ltms' ) . '</p>';
		echo '<table class="widefat striped" style="margin-bottom:8px"><thead><tr>'
			. '<th>' . esc_html__( 'Producto', 'ltms' ) . '</th>'
			. '<th>' . esc_html__( 'Cant.', 'ltms' ) . '</th>'
			. '<th>' . esc_html__( 'ID Dropi', 'ltms' ) . '</th>'
			. '<th>' . esc_html__( 'Proveedor', 'ltms' ) . '</th>'
			. '<th>' . esc_html__( 'Costo unit.', 'ltms' ) . '</th>'
			. '<th>' . esc_html__( 'Margen neto', 'ltms' ) . '</th>'
			. '</tr></thead><tbody>';

		foreach ( $filas as $f ) {
			$link = $f['prov_id']
				? 'https://app.dropi.co/dashboard/provider/' . rawurlencode( $f['prov_id'] )
				: '';
			echo '<tr>'
				. '<td>' . esc_html( $f['nombre'] ) . '</td>'
				. '<td>' . (int) $f['cantidad'] . '</td>'
				. '<td><strong style="font-size:13px;user-select:all">' . esc_html( $f['dropi_id'] ) . '</strong></td>'
				. '<td>' . esc_html( $f['prov_name'] ?: 's/d' )
					. ( $f['prov_id'] ? ' (#' . esc_html( $f['prov_id'] ) . ')' : '' )
					. ( $link ? ' <a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html__( 'abrir', 'ltms' ) . ' ↗</a>' : '' )
				. '</td>'
				. '<td>' . ( $f['costo'] > 0 ? esc_html( number_format_i18n( $f['costo'], 0 ) ) : '—' ) . '</td>'
				. '<td>' . ( $f['margen'] > 0 ? esc_html( number_format_i18n( $f['margen'], 0 ) ) : '—' ) . '</td>'
				. '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'El costo y el margen se guardan solo para tu control interno; el cliente nunca los ve.', 'ltms' ) . '</p>';
	}

	/**
	 * Caja en la edición del producto: trazabilidad Dropi.
	 *
	 * @param \WP_Post $post Post del producto.
	 * @return void
	 */
	public static function render_product_box( $post ): void {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return;
		}

		$dropi_id = (string) $product->get_meta( LTMS_Business_Dropi_Sync::META_DROPI_ID );

		if ( '' === $dropi_id ) {
			echo '<p>' . esc_html__( 'Este producto no proviene de Dropi.', 'ltms' ) . '</p>';
			return;
		}

		$campos = [
			'ID Dropi'   => $dropi_id,
			'Proveedor'  => trim( (string) $product->get_meta( '_ltms_dropi_supplier_name' ) . ' (#' . (string) $product->get_meta( '_ltms_dropi_supplier_id' ) . ')' ),
			'Costo'      => (float) $product->get_meta( '_ltms_dropi_costo' ),
			'Margen neto'=> (float) $product->get_meta( '_ltms_dropi_margen_neto' ),
			'Markup'     => (float) $product->get_meta( '_ltms_dropi_markup' ),
			'Tier'       => (string) $product->get_meta( '_ltms_dropi_tier' ),
			'Sincronizado'=> (string) $product->get_meta( '_ltms_dropi_synced_at' ),
		];

		echo '<table class="widefat"><tbody>';
		foreach ( $campos as $label => $valor ) {
			if ( is_float( $valor ) ) {
				$valor = $valor > 0 ? number_format_i18n( $valor, 'Markup' === $label ? 2 : 0 ) : '—';
			}
			if ( '' === $valor ) {
				$valor = '—';
			}
			echo '<tr><th style="width:45%">' . esc_html( $label ) . '</th><td>' . esc_html( $valor ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
