<?php
/**
 * LTMS Dropi — Orquestador de Sincronización hacia KACHE
 *
 * Toma candidatos de Dropi (API BFF o FEED de DropAnalytics), los evalúa con
 * el motor de reglas duras (LTMS_Business_Dropi_Rules) y publica/actualiza/
 * despublica productos en WooCommerce (tienda KACHE) de forma idempotente:
 *
 *  - Idempotencia por meta `_ltms_dropi_id` (nunca duplica).
 *  - Nunca borra: si el producto deja de cumplir (stock ≤ 50, margen roto,
 *    proveedor degradado) pasa a `draft` y queda auditado en logs.
 *  - `dry_run` evalúa y loguea sin tocar el catálogo.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 * @version    1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LTMS_Business_Dropi_Sync
 */
class LTMS_Business_Dropi_Sync {

	/** Meta que vincula el producto Woo con el ID de Dropi. */
	public const META_DROPI_ID = '_ltms_dropi_id';

	/** Prefijo de metas de trazabilidad. */
	public const META_PREFIX = '_ltms_dropi_';

	/** Feeds consecutivos sin el producto antes de despublicarlo (tolera feeds parciales). */
	public const ABSENCE_GRACE = 2;

	/** Option con el resumen de la última corrida. */
	public const OPTION_LAST_RUN = 'ltms_dropi_last_run';

	/**
	 * Corrida de descubrimiento: candidatos → reglas → publicación.
	 *
	 * @param array $args {
	 *   @type bool $dry_run           No publicar, solo evaluar y loguear.
	 *   @type int  $max_publish       Máximo de productos nuevos por corrida.
	 *   @type bool $include_revision  Incluir productos marcados "revisar".
	 * }
	 * @return array Resumen de la corrida.
	 */
	public static function run_discovery( array $args = [] ): array {
		$dry_run     = (bool) ( $args['dry_run'] ?? (bool) LTMS_Core_Config::get( 'ltms_dropi_dry_run', 0 ) );
		$max_publish = (int) ( $args['max_publish'] ?? LTMS_Core_Config::get( 'ltms_dropi_max_publish_per_run', 10 ) );
		$max_publish = max( 1, $max_publish );

		$resumen = [
			'fecha'      => gmdate( 'Y-m-d H:i:s' ),
			'fuente'     => '',
			'candidatos' => 0,
			'aprobados'  => 0,
			'publicados' => 0,
			'omitidos'   => 0,
			'rechazados' => 0,
			'revision'   => 0,
			'buscar_imagen' => 0,
			'errores'    => [],
			'failed_suppliers' => [],
			'dry_run'    => $dry_run,
		];

		try {
			$candidatos = self::fetch_candidates( $resumen );
		} catch ( \Throwable $e ) {
			$resumen['errores'][] = $e->getMessage();
			self::log( 'error', 'DISCOVERY_FAIL', $e->getMessage(), [] );

			return $resumen;
		}

		$resumen['candidatos'] = count( $candidatos['productos'] );
		$resultado = LTMS_Business_Dropi_Rules::filter_candidates(
			$candidatos['productos'],
			$candidatos['proveedores']
		);

		$resumen['aprobados']  = count( $resultado['aprobados'] );
		$resumen['rechazados'] = count( $resultado['rechazados'] );
		$resumen['revision']   = count( $resultado['revision'] );

		// R1: productos cuya imagen lleva marca Dropi → se debe buscar una imagen limpia.
		foreach ( $resultado['revision'] as $fila ) {
			if ( ! empty( $fila['veredicto']['buscar_imagen'] ) ) {
				$resumen['buscar_imagen']++;
				self::log(
					'info',
					'DROPI_IMAGE_SEARCH',
					sprintf( 'Buscar imagen para "%s" (ID Dropi %s): sus imágenes llevan marca Dropi y no se suben',
						$fila['producto']['nombre'],
						$fila['producto']['id']
					),
					[ 'dropi_id' => $fila['producto']['id'] ]
				);
			}
		}

		$publicados = 0;
		foreach ( $resultado['aprobados'] as $fila ) {
			if ( $publicados >= $max_publish ) {
				$resumen['omitidos']++;
				continue;
			}

			if ( $dry_run ) {
				self::log(
					'info',
					'DRY_RUN_PUBLISHABLE',
					sprintf( '[DRY RUN] %s (ID Dropi %s) → PVP %.0f, margen %.0f',
						$fila['producto']['nombre'],
						$fila['producto']['id'],
						(float) $fila['veredicto']['precio_kache'],
						(float) $fila['veredicto']['margen_neto']
					),
					[ 'dropi_id' => $fila['producto']['id'] ]
				);
				$publicados++;
				continue;
			}

			$product_id = self::publish_product( $fila['producto'], $fila['veredicto'] );

			if ( $product_id instanceof \WP_Error ) {
				$resumen['errores'][] = sprintf( 'ID %s: %s', $fila['producto']['id'], $product_id->get_error_message() );
				continue;
			}

			if ( null === $product_id ) {
				$resumen['omitidos']++;
				continue;
			}

			$publicados++;
		}

		$resumen['publicados'] = $publicados;

		update_option( self::OPTION_LAST_RUN, $resumen, false );
		self::log(
			'info',
			'DISCOVERY_DONE',
			sprintf(
				'Dropi discovery: %d candidatos, %d aprobados, %d publicados, %d rechazados, %d revisión, %d pendientes de imagen limpia%s',
				$resumen['candidatos'],
				$resumen['aprobados'],
				$publicados,
				$resumen['rechazados'],
				$resumen['revision'],
				$resumen['buscar_imagen'],
				$dry_run ? ' (DRY RUN)' : ''
			),
			$resumen
		);

		return $resumen;
	}

	/**
	 * Refresco periódico: stock, precio y visibilidad de lo ya publicado.
	 *
	 * DROPI-CRON-META-2026-12-09: WooCommerce CRUD usa update_meta_data();
	 * set_meta() no existe y abortaba el refresh al despublicar por stock/margen.
	 *
	 * @return array Resumen: actualizados, despublicados, con_margen_roto, errores.
	 */
	public static function refresh_existing(): array {
		$resumen = [
			'fecha'          => gmdate( 'Y-m-d H:i:s' ),
			'revisados'      => 0,
			'actualizados'   => 0,
			'despublicados'  => 0,
			'margen_roto'    => 0,
			'errores'        => [],
			'failed_suppliers' => [],
		];

		$cfg = LTMS_Business_Dropi_Rules::config();

		try {
			$candidatos = self::fetch_candidates( $resumen );
		} catch ( \Throwable $e ) {
			$resumen['errores'][] = $e->getMessage();
			self::log( 'error', 'REFRESH_FAIL', $e->getMessage(), [] );

			return $resumen;
		}

		// FEED-COMMISSION-AUDIT-2026-12-12: fail-closed solo si TODA la fuente
		// está vacía. Un proveedor caído se aísla sin congelar a los demás.
		if ( empty( $candidatos['productos'] ) ) {
			$resumen['errores'][] = 'Fuente sin productos; refresh abortado para conservar el catálogo.';
			self::log( 'warning', 'REFRESH_ABORTED_INCOMPLETE_SOURCE', 'Refresh abortado por fuente vacía.', $resumen );
			update_option( self::OPTION_LAST_RUN, $resumen, false );
			return $resumen;
		}

		// Mapa dropi_id → producto crudo.
		$por_id = [];
		foreach ( $candidatos['productos'] as $raw ) {
			$p = LTMS_Business_Dropi_Rules::normalize_product( $raw );
			if ( '' !== $p['id'] ) {
				$por_id[ $p['id'] ] = $p;
			}
		}

		foreach ( self::get_synced_products() as $producto ) {
			$resumen['revisados']++;

			// FEED-COMMISSION-AUDIT-2026-12-12: los productos de un proveedor
			// caído no cuentan como ausencias ni se actualizan con datos parciales.
			$supplier_id = (string) $producto->get_meta( self::META_PREFIX . 'supplier_id' );
			if ( ! empty( $resumen['failed_suppliers'] )
				&& in_array( $supplier_id, $resumen['failed_suppliers'], true ) ) {
				continue;
			}

			$dropi_id = (string) $producto->get_meta( self::META_DROPI_ID );
			$dropi    = $por_id[ $dropi_id ] ?? null;

			// KACHE-CATALOG-2026-12-07 FIX: el feed real no incluye categorías.
			// Garantizar al menos la categoría de marca también en productos ya
			// sincronizados (antes assign_categories solo corría al crear).
			self::assign_categories( (int) $producto->get_id(), (array) ( $dropi['categorias'] ?? [] ) );

			if ( null === $dropi ) {
				// El proveedor lo sacó del catálogo: despublicar por seguridad.
				// Tolerancia a feeds parciales: solo despublicar tras N ausencias consecutivas.
				$ausencias = (int) $producto->get_meta( self::META_PREFIX . 'ausencias' ) + 1;
				$producto->update_meta_data( self::META_PREFIX . 'ausencias', $ausencias );
				if ( $ausencias >= self::ABSENCE_GRACE && 'publish' === $producto->get_status() ) {
					$producto->set_status( 'draft' );
					$producto->update_meta_data( self::META_PREFIX . 'despublicado_motivo', 'producto_desaparecido' );
					$resumen['despublicados']++;
					self::log( 'warning', 'DROPI_GONE', sprintf( 'Producto %s despublicado tras %d feeds sin aparecer', $dropi_id, $ausencias ), [ 'dropi_id' => $dropi_id ] );
				}
				$producto->save();
				continue;
			}

			$cambio = false;

			// Reapareció en el feed: reiniciar contador de ausencias.
			if ( (int) $producto->get_meta( self::META_PREFIX . 'ausencias' ) > 0 ) {
				$producto->update_meta_data( self::META_PREFIX . 'ausencias', 0 );
				$cambio = true;
			}

			// Stock: despublicar si cae por debajo del mínimo.
			if ( null !== $dropi['stock'] ) {
				$stock_actual = (int) $producto->get_stock_quantity();
				if ( $stock_actual !== $dropi['stock'] ) {
					$producto->set_stock_quantity( $dropi['stock'] );
					$cambio = true;
				}

				if ( $dropi['stock'] < $cfg['min_stock'] && 'publish' === $producto->get_status() ) {
					$producto->set_status( 'draft' );
					$producto->update_meta_data( self::META_PREFIX . 'despublicado_motivo', 'stock_bajo' );
					$resumen['despublicados']++;
					$cambio = true;
				}
			}

			// Precio/margen: recalcular con el costo vigente.
			$veredicto = LTMS_Business_Dropi_Rules::evaluate( $dropi, $candidatos['proveedores'][ $dropi['proveedor_id'] ] ?? null );

			if ( null !== $veredicto['precio_kache'] ) {
				$precio_actual = (float) $producto->get_regular_price();
				if ( abs( $precio_actual - (float) $veredicto['precio_kache'] ) >= 1 ) {
					$producto->set_regular_price( (string) $veredicto['precio_kache'] );
					$cambio = true;
				}
			}

			if ( 'publish' === $producto->get_status() && ! $veredicto['aprobado'] && in_array( 'R5', array_keys( $veredicto['reglas'] ), true ) && ! $veredicto['reglas']['R5']['ok'] ) {
				$producto->set_status( 'draft' );
				$producto->update_meta_data( self::META_PREFIX . 'despublicado_motivo', 'margen_roto' );
				$resumen['margen_roto']++;
				$resumen['despublicados']++;
				$cambio = true;

				self::log(
					'warning',
					'DROPI_MARGIN_BROKEN',
					sprintf( 'Producto %s despublicado: %s', $dropi['nombre'], $veredicto['reglas']['R5']['motivo'] ),
					[ 'dropi_id' => $dropi_id ]
				);
			}

			if ( $cambio ) {
				$producto->update_meta_data( self::META_PREFIX . 'synced_at', gmdate( 'Y-m-d H:i:s' ) );
				$producto->save();
				$resumen['actualizados']++;
			}
		}

		update_option( self::OPTION_LAST_RUN, $resumen, false );
		self::log( 'info', 'REFRESH_DONE', sprintf( 'Dropi refresh: %d revisados, %d actualizados, %d despublicados', $resumen['revisados'], $resumen['actualizados'], $resumen['despublicados'] ), $resumen );

		return $resumen;
	}

	/**
	 * Publica (o actualiza) un producto aprobado en WooCommerce.
	 *
	 * @param array $producto  Producto normalizado del motor de reglas.
	 * @param array $veredicto Veredicto del motor (con precio_kache).
	 * @return int|\WP_Error|null ID del producto Woo, null si ya estaba sincronizado
	 *                            (sin cambios) o el producto no es sideloadable, WP_Error en fallo.
	 */
	public static function publish_product( array $producto, array $veredicto ) {
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return new \WP_Error( 'ltms_dropi_no_wc', 'WooCommerce no está activo.' );
		}

		if ( empty( $producto['id'] ) || null === $veredicto['precio_kache'] ) {
			return new \WP_Error( 'ltms_dropi_datos_invalidos', 'Producto sin ID Dropi o sin precio KACHE calculado.' );
		}

		$existente = self::find_product_by_dropi_id( $producto['id'] );

		if ( null !== $existente ) {
			// KACHE-CATALOG-2026-12-07 FIX: reparar categorías en el early-return
			// de idempotencia; un producto existente nunca volvía a clasificarse.
			self::assign_categories( (int) $existente->get_id(), (array) ( $producto['categorias'] ?? [] ) );

			// Ya publicado: solo reactivar si estaba en draft y sigue aprobado.
			if ( 'publish' !== $existente->get_status() ) {
				$existente->set_status( 'publish' );
				$existente->update_meta_data( self::META_PREFIX . 'ausencias', 0 );
				$existente->update_meta_data( self::META_PREFIX . 'synced_at', gmdate( 'Y-m-d H:i:s' ) );
				$existente->save();
			}

			return null;
		}

		$wc = new \WC_Product_Simple();
		$wc->set_name( $producto['nombre'] );
		$wc->set_status( 'publish' );
		$wc->set_catalog_visibility( 'visible' );
		$wc->set_regular_price( (string) $veredicto['precio_kache'] );
		$wc->set_manage_stock( true );

		if ( null !== $producto['stock'] ) {
			$wc->set_stock_quantity( $producto['stock'] );
			$wc->set_stock_status( $producto['stock'] > 0 ? 'instock' : 'outofstock' );
		}

		// Ficha bajo la marca KACHÉ (LTMS_Business_Dropi_Brand); fallback al
		// texto simple si la clase de marca no estuviera disponible.
		if ( class_exists( 'LTMS_Business_Dropi_Brand' ) ) {
			$wc->set_description( LTMS_Business_Dropi_Brand::description_html( $producto, $veredicto ) );
		} else {
			$descripcion = sprintf(
				/* translators: 1: nombre del proveedor, 2: ciudad */
				"Producto enviado por el proveedor %1\$s%2\$s.\n\nPauta de envío: despacho por transportadora aliada con guía de rastreo. Soporte y garantía KACHE.",
				$producto['proveedor_nombre'] ?: 'aliado Dropi',
				isset( $producto['ciudad'] ) && $producto['ciudad'] ? ' (' . $producto['ciudad'] . ')' : ''
			);
			$wc->set_description( $descripcion );
		}

		// SKU propio de la tienda ({prefijo}-{id_dropi}); se omite si ya existe
		// en WooCommerce para no romper el guardado por SKU duplicado.
		if ( class_exists( 'LTMS_Business_Dropi_Brand' ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$sku = LTMS_Business_Dropi_Brand::sku( (string) $producto['id'] );
			if ( '' !== $sku && ! wc_get_product_id_by_sku( $sku ) ) {
				$wc->set_sku( $sku );
			}
		}

		// Imágenes: destacada + galería (sideload al Media Library).
		$imagen_ids = self::sideload_images( $producto['imagenes'] );
		if ( ! empty( $imagen_ids ) ) {
			$wc->set_image_id( array_shift( $imagen_ids ) );
			if ( ! empty( $imagen_ids ) ) {
				$wc->set_gallery_image_ids( $imagen_ids );
			}
		} elseif ( LTMS_Business_Dropi_Rules::config()['require_image'] ) {
			return new \WP_Error( 'ltms_dropi_sin_imagen', 'El producto no tiene imagen sideloadable (R1).' );
		}

		// Metas de trazabilidad.
		$wc->update_meta_data( self::META_DROPI_ID, (string) $producto['id'] );
		$wc->update_meta_data( self::META_PREFIX . 'supplier_id', (string) $producto['proveedor_id'] );
		$wc->update_meta_data( self::META_PREFIX . 'supplier_name', $producto['proveedor_nombre'] );
		$wc->update_meta_data( self::META_PREFIX . 'costo', (string) $producto['costo'] );
		$wc->update_meta_data( self::META_PREFIX . 'tier', $producto['tier'] );
		$wc->update_meta_data( self::META_PREFIX . 'margen_neto', (string) round( (float) $veredicto['margen_neto'], 2 ) );
		$wc->update_meta_data( self::META_PREFIX . 'markup', (string) round( (float) $veredicto['markup'], 3 ) );
		$wc->update_meta_data( self::META_PREFIX . 'synced_at', gmdate( 'Y-m-d H:i:s' ) );

		$new_id = $wc->save();

		// Categorías Woo a partir de categorías Dropi (crear si no existen).
		self::assign_categories( $new_id, $producto['categorias'] );

		self::log(
			'info',
			'DROPI_PUBLISHED',
			sprintf(
				'Publicado en KACHE: %s (Dropi %s) PVP %.0f, costo %.0f, margen %.0f',
				$producto['nombre'],
				$producto['id'],
				(float) $veredicto['precio_kache'],
				$producto['costo'],
				(float) $veredicto['margen_neto']
			),
			[ 'dropi_id' => $producto['id'], 'wc_id' => $new_id ]
		);

		do_action( 'ltms_dropi_product_published', $new_id, $producto, $veredicto );

		return (int) $new_id;
	}

	/**
	 * Busca el producto Woo sincronizado con un ID Dropi.
	 *
	 * @param string $dropi_id ID Dropi.
	 * @return \WC_Product|null
	 */
	public static function find_product_by_dropi_id( string $dropi_id ): ?\WC_Product {
		$posts = \wc_get_products(
			[
				'limit'      => 1,
				'status'     => array( 'publish', 'draft', 'private', 'pending' ),
				'meta_key'   => self::META_DROPI_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $dropi_id,           // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);

		return $posts[0] ?? null;
	}

	/**
	 * Todos los productos Woo sincronizados con Dropi.
	 *
	 * @param int $limit Límite.
	 * @return \WC_Product[]
	 */
	public static function get_synced_products( int $limit = 500 ): array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return [];
		}

		return \wc_get_products(
			[
				'limit'    => $limit,
				'status'   => array( 'publish', 'draft', 'private', 'pending' ),
				'meta_key' => self::META_DROPI_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			]
		);
	}

	/**
	 * Resumen de la última corrida (para el panel admin).
	 *
	 * @return array
	 */
	public static function last_run(): array {
		$run = get_option( self::OPTION_LAST_RUN, [] );

		return is_array( $run ) ? $run : [];
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Helpers privados
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Obtiene candidatos desde FEED (preferido) o API BFF.
	 *
	 * @param array $resumen Resumen para anotar la fuente.
	 * @return array{productos: array[], proveedores: array[]}
	 * @throws \RuntimeException Sin fuente disponible.
	 */
	private static function fetch_candidates( array &$resumen ): array {
		$client = new LTMS_Api_Dropi();
		$feed_url = (string) LTMS_Core_Config::get( 'ltms_dropi_feed_url', '' );

		if ( '' !== $feed_url ) {
			$resumen['fuente'] = 'feed';

			$feed = $client->get_feed();

			$provs = [];
			foreach ( $feed['proveedores'] as $prov ) {
				$id = (string) ( $prov['id'] ?? '' );
				if ( '' === $id ) {
					continue;
				}
				$provs[ $id ] = [
					'id'          => $id,
					'pedidos_mes' => $prov['pedidos_mes'] ?? $prov['unidades_hoy'] ?? null,
					'verified'    => $prov['verified_user'] ?? false,
				];
			}

			return [
				'productos'   => $feed['productos'],
				'proveedores' => $provs,
			];
		}

		$resumen['fuente'] = 'api';

		// Modo API: cosechar los proveedores configurados.
		$suppliers = (string) LTMS_Core_Config::get( 'ltms_dropi_suppliers', '' );
		$ids = array_filter( array_map( 'trim', explode( ',', $suppliers ) ) );

		if ( empty( $ids ) ) {
			throw new \RuntimeException( 'Sin ltms_dropi_feed_url ni ltms_dropi_suppliers: no hay fuente de candidatos.' );
		}

		$productos = [];
		$provs     = [];

		foreach ( $ids as $id ) {
			$supplier_products = [];
			try {
				// FEED-COMMISSION-AUDIT-2026-12-12: paginar BFF. Con solo la
				// página 1, productos 101+ parecían ausentes en cada refresh.
				$page      = 1;
				$max_pages = 50;
				$got       = 0;
				do {
					$pagina = $client->get_supplier_products( $id, $page, 100 );
					$items  = is_array( $pagina['items'] ?? null ) ? $pagina['items'] : [];
					$supplier_products = array_merge( $supplier_products, $items );
					$got    = count( $items );
					$page++;
				} while ( $got === 100 && $page <= $max_pages );

				if ( $got === 100 && $page > $max_pages ) {
					$resumen['errores'][] = sprintf( 'Proveedor %s: paginación incompleta (límite de seguridad %d páginas)', $id, $max_pages );
					$resumen['failed_suppliers'][] = (string) $id;
					continue;
				}
				$productos = array_merge( $productos, $supplier_products );

				try {
					$metrics           = $client->get_supplier_metrics( $id );
					$provs[ (string) $id ] = [
						'id'          => (string) $id,
						'pedidos_mes' => $metrics['total_monthly_orders'] ?? 0,
					];
				} catch ( \Throwable $e ) {
					$provs[ (string) $id ] = [ 'id' => (string) $id, 'pedidos_mes' => null ];
				}
			} catch ( \Throwable $e ) {
				$resumen['errores'][] = sprintf( 'Proveedor %s: %s', $id, $e->getMessage() );
				$resumen['failed_suppliers'][] = (string) $id;
			}
		}

		return [ 'productos' => $productos, 'proveedores' => $provs ];
	}

	/**
	 * Sideload de imágenes al Media Library.
	 *
	 * @param string[] $urls URLs de imagen.
	 * @return int[] Attachment IDs (posiblemente vacío).
	 */
	private static function sideload_images( array $urls ): array {
		if ( empty( $urls ) || ! function_exists( 'media_handle_sideload' ) ) {
			return [];
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$ids = [];

		foreach ( array_slice( $urls, 0, 5 ) as $url ) {
			if ( ! LTMS_Business_Dropi_Rules::looks_like_image( $url ) ) {
				continue;
			}

			if ( LTMS_Business_Dropi_Rules::is_dropi_branded_image( $url ) ) {
				self::log( 'warning', 'DROPI_IMAGE_BLOCKED', sprintf( 'Imagen con marca Dropi NO subida: %s (buscar imagen limpia)', $url ), [] );
				continue;
			}

			$tmp = download_url( $url, 20 );

			if ( is_wp_error( $tmp ) ) {
				self::log( 'warning', 'DROPI_IMAGE_FAIL', sprintf( 'No se pudo descargar %s: %s', $url, $tmp->get_error_message() ), [] );
				continue;
			}

			$file_array = [
				'name'     => basename( parse_url( $url, PHP_URL_PATH ) ?: 'dropi-img.jpg' ),
				'tmp_name' => $tmp,
			];

			$att_id = media_handle_sideload( $file_array, 0 );

			if ( is_wp_error( $att_id ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				self::log( 'warning', 'DROPI_IMAGE_FAIL', sprintf( 'Sideload falló para %s: %s', $url, $att_id->get_error_message() ), [] );
				continue;
			}

			$ids[] = (int) $att_id;
		}

		return $ids;
	}

	/**
	 * Asigna categorías Woo creándolas si no existen.
	 *
	 * KACHE-CATALOG-2026-12-07 FIX: el feed DropAnalytics vigente no expone
	 * ningún campo de categoría. KACHÉ es solo el fallback temporal cuando no
	 * existe otra clasificación; si el feed sí trae categorías, se usan esas.
	 * KACHE-AI-2026-12-07: una categoría específica IA o manual nunca se pisa.
	 * La categoría default "Uncategorized" se retira al quedar clasificado.
	 * Es pública para permitir el backfill operativo sin republicar productos.
	 *
	 * @param int   $product_id ID de producto.
	 * @param array $categorias Nombres de categoría Dropi.
	 * @return void
	 */
	public static function assign_categories( int $product_id, array $categorias ): void {
		if ( $product_id <= 0 || ! taxonomy_exists( 'product_cat' ) ) {
			return;
		}

		// KACHE-AI-2026-12-07: una categoría IA/manual específica manda sobre el
		// fallback. Sin esta guarda el cron reinsertaba KACHÉ cada 30 minutos.
		if ( 'applied' === (string) get_post_meta( $product_id, '_ltms_kache_ai_status', true ) ) {
			return;
		}
		if ( empty( $categorias ) && self::has_specific_category( $product_id ) ) {
			return;
		}

		$brand_name = class_exists( 'LTMS_Business_Dropi_Brand' )
			? (string) LTMS_Business_Dropi_Brand::config()['brand_name']
			: 'KACHÉ';
		$nombres    = empty( $categorias ) ? [ $brand_name ] : array_slice( $categorias, 0, 3 );
		$term_ids   = [];
		$seen       = [];

		foreach ( $nombres as $nombre ) {
			$nombre = trim( sanitize_text_field( (string) $nombre ) );
			$key    = function_exists( 'mb_strtolower' ) ? mb_strtolower( $nombre, 'UTF-8' ) : strtolower( $nombre );
			if ( '' === $nombre || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$term = term_exists( $nombre, 'product_cat' );
			if ( ! $term ) {
				$term = wp_insert_term( $nombre, 'product_cat' );
			}

			if ( is_array( $term ) && isset( $term['term_id'] ) ) {
				$term_ids[] = (int) $term['term_id'];
			}
		}

		$term_ids = array_values( array_unique( array_filter( $term_ids ) ) );
		if ( empty( $term_ids ) ) {
			return;
		}

		wp_set_object_terms( $product_id, $term_ids, 'product_cat', true );

		$default_id = (int) get_option( 'default_product_cat', 0 );
		if ( $default_id > 0 && ! in_array( $default_id, $term_ids, true ) ) {
			wp_remove_object_terms( $product_id, $default_id, 'product_cat' );
		}
	}

	/**
	 * KACHE-AI-2026-12-07: detecta si ya existe una categoría distinta del
	 * fallback KACHÉ y de la categoría default de WooCommerce.
	 */
	private static function has_specific_category( int $product_id ): bool {
		$default_id = (int) get_option( 'default_product_cat', 0 );
		$terms      = wp_get_object_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return false;
		}
		foreach ( $terms as $term ) {
			$slug = (string) ( $term->slug ?? '' );
			if ( 'kache' !== $slug && (int) ( $term->term_id ?? 0 ) !== $default_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Logging tolerante (no rompe si el logger no está cargado).
	 *
	 * @param string $level   info|warning|error.
	 * @param string $event   Código de evento.
	 * @param string $message Mensaje.
	 * @param array  $ctx     Contexto.
	 * @return void
	 */
	private static function log( string $level, string $event, string $message, array $ctx ): void {
		if ( class_exists( 'LTMS_Core_Logger' ) && method_exists( 'LTMS_Core_Logger', $level ) ) {
			LTMS_Core_Logger::{ $level }( $event, $message, $ctx );

			return;
		}

		error_log( 'LTMS Dropi [' . $event . '] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
