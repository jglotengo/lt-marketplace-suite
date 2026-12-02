<?php
/**
 * LTMS Dropi — Capa de Marca KACHÉ
 *
 * Clase PURA (sin dependencias de WordPress salvo LTMS_Core_Config con
 * fallback a defaults): construye la ficha del producto con la voz de la
 * marca KACHÉ y el SKU propio de la tienda para lo publicado desde Dropi.
 *
 * Consumida por LTMS_Business_Dropi_Sync::publish_product() y testeable
 * sin WordPress (ver tests/unit/DropiBrandTest.php).
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 * @version    1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LTMS_Business_Dropi_Brand
 */
class LTMS_Business_Dropi_Brand {

	/**
	 * Configuración efectiva (defaults ← LTMS_Core_Config).
	 *
	 * @param array|null $overrides Sobrescribe claves puntuales (tests).
	 * @return array<string, mixed>
	 */
	public static function config( ?array $overrides = null ): array {
		$defaults = [
			'brand_name' => 'KACHÉ',
			'tagline'    => 'Más marcas, más ahorro',
			'sku_prefix' => 'KCH',
		];

		$map = [
			'brand_name' => 'ltms_dropi_brand_name',
			'tagline'    => 'ltms_dropi_tagline',
			'sku_prefix' => 'ltms_dropi_sku_prefix',
		];

		if ( class_exists( 'LTMS_Core_Config' ) ) {
			foreach ( $map as $key => $option ) {
				$value = LTMS_Core_Config::get( $option, null );
				if ( null !== $value && '' !== $value ) {
					$defaults[ $key ] = $value;
				}
			}
		}

		if ( is_array( $overrides ) ) {
			$defaults = array_merge( $defaults, $overrides );
		}

		// Sanidad: sin HTML, sin espacios sobrantes.
		foreach ( [ 'brand_name', 'tagline' ] as $text_key ) {
			$defaults[ $text_key ] = trim(
				html_entity_decode(
					preg_replace( '/\s+/', ' ', strip_tags( (string) $defaults[ $text_key ] ) ) ?? '',
					ENT_QUOTES,
					'UTF-8'
				)
			);
		}

		$prefix = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $defaults['sku_prefix'] ) ?? '' );
		$defaults['sku_prefix'] = '' !== $prefix ? $prefix : 'DRP';

		return $defaults;
	}

	/**
	 * SKU propio de la tienda para un producto Dropi: {PREFIJO}-{id_dropi}.
	 *
	 * @param string     $dropi_id ID del producto en Dropi.
	 * @param array|null $cfg      Configuración (tests).
	 * @return string SKU (vacío si no hay ID).
	 */
	public static function sku( string $dropi_id, ?array $cfg = null ): string {
		$cfg = $cfg ?? self::config();

		$id = trim( $dropi_id );
		if ( '' === $id ) {
			return '';
		}

		$id = preg_replace( '/[^A-Za-z0-9._-]/', '', $id ) ?? '';

		if ( '' === $id ) {
			return '';
		}

		$prefix = (string) ( $cfg['sku_prefix'] ?? '' );

		return ( '' !== $prefix ? $prefix : 'DRP' ) . '-' . $id;
	}

	/**
	 * Ficha HTML del producto bajo la marca KACHÉ.
	 *
	 * Honesta: solo declara lo que el sistema sabe (nombre, categorías,
	 * proveedor aliado, pauta de envío y garantía). Todo el texto dinámico
	 * va escapado (nunca se inyecta HTML del proveedor en la ficha).
	 *
	 * @param array      $producto  Producto normalizado del motor de reglas.
	 * @param array|null $veredicto Veredicto (reservado; hoy no altera el texto).
	 * @param array|null $cfg       Configuración (tests).
	 * @return string HTML de la descripción.
	 */
	public static function description_html( array $producto, ?array $veredicto = null, ?array $cfg = null ): string {
		$cfg = $cfg ?? self::config();

		$nombre = (string) ( $producto['nombre'] ?? $producto['name'] ?? '' );
		$cats   = (array) ( $producto['categorias'] ?? $producto['categories'] ?? [] );
		$cats   = array_values( array_filter( array_map( 'trim', array_map( 'strval', $cats ) ) ) );
		$prov   = trim( (string) ( $producto['proveedor_nombre'] ?? $producto['supplier'] ?? '' ) );

		$e = static fn( string $s ): string => htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );

		$html = '<p><strong>' . $e( '¡' . $cfg['brand_name'] . '!' ) . '</strong> '
			. $e( $cfg['tagline'] ) . '.</p>';

		if ( '' !== $nombre ) {
			$html .= '<p><strong>' . $e( $nombre ) . '</strong> — '
				. $e( 'producto nuevo y original, disponible en la tienda ' . $cfg['brand_name'] . '.' ) . '</p>';
		} else {
			$html .= '<p>' . $e( 'Producto nuevo y original, disponible en la tienda ' . $cfg['brand_name'] . '.' ) . '</p>';
		}

		if ( ! empty( $cats ) ) {
			$html .= '<p><strong>' . $e( 'Categoría' ) . ':</strong> ' . $e( implode( ', ', array_slice( $cats, 0, 3 ) ) ) . '</p>';
		}

		$html .= '<h4>' . $e( 'Envíos y entregas' ) . '</h4>'
			. '<p>' . $e( 'Despacho por transportadora aliada con guía de rastreo a todo el país. Al confirmar tu compra recibirás el número de guía para seguir tu pedido.' ) . '</p>';

		$html .= '<h4>' . $e( 'Garantía y soporte' ) . '</h4>'
			. '<p>' . $e( 'Compra protegida: soporte y garantía ' . $cfg['brand_name'] . '.' ) . ' '
			. $e( 'Tienes derecho de retracto dentro de los 5 días hábiles siguientes a la compra (Ley 1480 de 2011), siempre que el producto esté sin uso y con su empaque original.' ) . '</p>';

		if ( '' !== $prov ) {
			$html .= '<p><em>' . $e( 'Producto gestionado por ' . $cfg['brand_name'] . ' con proveedor aliado verificado (' . $prov . ').' ) . '</em></p>';
		} else {
			$html .= '<p><em>' . $e( 'Producto gestionado por ' . $cfg['brand_name'] . ' con proveedor aliado verificado.' ) . '</em></p>';
		}

		return $html;
	}
}
