<?php
/**
 * LTMS KACHÉ AI — Enriquecimiento cloud de catálogo con OpenRouter.
 *
 * KACHE-AI-2026-12-07: títulos, descripciones y categorías desde la foto real,
 * sin workers locales. WP-Cron procesa lotes pequeños en SiteGround; el modelo
 * gratuito elegido por el operador es nvidia/nemotron-3.5-super-vl:free.
 *
 * Salvaguardas:
 * - Desactivado y en vista previa por defecto; sin API key no hay llamadas.
 * - Taxonomía cerrada: la IA nunca crea nombres de categoría libremente.
 * - Confianza mínima; propuestas dudosas quedan en revisión.
 * - Original y propuesta persistidos; cambios manuales bloquean la escritura.
 * - Idempotencia por hash de nombre original + imagen + versión de taxonomía.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LTMS_Business_Kache_AI {

	public const HOOK  = 'ltms_kache_ai_enrich';
	public const MODEL = 'nvidia/nemotron-3.5-super-vl:free';

	private const API_URL           = 'https://openrouter.ai/api/v1/chat/completions';
	private const TAXONOMY_VERSION  = '2026-12-07.1';
	private const META_ORIGINAL     = '_ltms_kache_ai_original';
	private const META_APPLIED      = '_ltms_kache_ai_applied';
	private const META_RESULT       = '_ltms_kache_ai_result';
	private const META_STATUS       = '_ltms_kache_ai_status';
	private const META_HASH         = '_ltms_kache_ai_hash';
	private const META_LOCKED       = '_ltms_kache_ai_locked';
	private const LOCK_TTL          = 15 * MINUTE_IN_SECONDS;

	/** Registra el worker cloud. El hook existe aunque la IA esté desactivada. */
	public static function init(): void {
		add_action( self::HOOK, [ self::class, 'run_scheduled' ] );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 900, 'ltms_dropi_30min', self::HOOK );
		}
	}

	/** Desprograma el worker al desactivar el plugin. */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::HOOK );
		}
	}

	/**
	 * Taxonomía permitida. create=true solo permite crear la raíz indicada;
	 * la respuesta de la IA jamás se usa como nombre de una categoría nueva.
	 *
	 * @return array<string, array{name:string, create:bool, note:string}>
	 */
	public static function taxonomy(): array {
		return [
			'belleza-y-salud-342'       => [ 'name' => 'Belleza y Salud', 'create' => false, 'note' => 'Belleza general, suplementos y bienestar.' ],
			'cuidado-capilar-214'       => [ 'name' => 'Cuidado Capilar', 'create' => false, 'note' => 'Shampoo, tratamientos, cepillos y productos para el cabello.' ],
			'cuidado-corporal-881'      => [ 'name' => 'Cuidado Corporal', 'create' => false, 'note' => 'Cremas, jabones y cuidado del cuerpo.' ],
			'cuidado-facial-777'        => [ 'name' => 'Cuidado Facial', 'create' => false, 'note' => 'Skincare y tratamientos faciales.' ],
			'juguetes-y-juegos'         => [ 'name' => 'Juguetes y Juegos', 'create' => false, 'note' => 'Juguetes generales, muñecas, vehículos de juguete y bloques.' ],
			'didactico-2'               => [ 'name' => 'DIDACTICO', 'create' => false, 'note' => 'Juegos educativos, rompecabezas y aprendizaje infantil.' ],
			'juego-de-mesa-2'           => [ 'name' => 'JUEGO DE MESA', 'create' => false, 'note' => 'Juegos de mesa, cartas y entretenimiento familiar.' ],
			'mascotas'                  => [ 'name' => 'Mascotas', 'create' => false, 'note' => 'Productos para animales domésticos.' ],
			'hogar-organizacion'        => [ 'name' => 'Hogar y Organización', 'create' => true, 'note' => 'Armarios, zapateros, almohadas, cobijas, almacenamiento y organización.' ],
			'hogar-cocina'              => [ 'name' => 'Hogar y Cocina', 'create' => true, 'note' => 'Ollas, utensilios, escurridores y artículos de cocina.' ],
			'tecnologia-electronica'    => [ 'name' => 'Tecnología y Electrónica', 'create' => true, 'note' => 'Smartwatch, audio, parlantes y dispositivos electrónicos.' ],
			// KACHE-CAT-SPLIT-2026-12-08: no mezclar auto con reparación del hogar.
			'automotriz'                => [ 'name' => 'Automotriz', 'create' => true, 'note' => 'SOLO repuestos, accesorios y electrónica de automóvil, compresores para llantas y cargadores de batería de vehículo. NO usar para plomería ni reparación del hogar.' ],
			'herramientas-ferreteria'  => [ 'name' => 'Herramientas y Ferretería', 'create' => true, 'note' => 'Herramientas manuales, fontanería, plomería, selladores, pintura, clavos y reparación del hogar. NO usar para accesorios de automóvil.' ],
			'moda-accesorios'           => [ 'name' => 'Moda y Accesorios', 'create' => true, 'note' => 'Ropa, fajas, bolsos, maletas y accesorios personales.' ],
			'jardin-exterior'           => [ 'name' => 'Jardín y Exterior', 'create' => true, 'note' => 'Fuentes, decoración y productos para jardín o exterior.' ],
			'bebes-ninos'               => [ 'name' => 'Bebés y Niños', 'create' => true, 'note' => 'Corrales y artículos para bebés y niños.' ],
			'deportes-fitness'          => [ 'name' => 'Deportes y Fitness', 'create' => true, 'note' => 'Deporte, ejercicio y acondicionamiento físico.' ],
		];
	}

	/** Worker WP-Cron: un producto por corrida = máximo 48 llamadas/día. */
	public static function run_scheduled(): array {
		if ( ! self::enabled() ) {
			return [ 'status' => 'disabled', 'processed' => 0 ];
		}
		if ( '' === self::api_key() ) {
			return [ 'status' => 'missing_api_key', 'processed' => 0 ];
		}
		if ( class_exists( 'LTMS_Core_Cron_Manager' ) && ! \LTMS_Core_Cron_Manager::atomic_lock_acquire( 'ltms_kache_ai_lock', self::LOCK_TTL ) ) {
			return [ 'status' => 'locked', 'processed' => 0 ];
		}

		try {
			return self::run_batch( [
				'product_ids' => self::candidate_ids(),
				'limit'       => 1,
				'apply'       => self::bool_config( 'ltms_kache_ai_apply_changes', false ),
			] );
		} finally {
			if ( class_exists( 'LTMS_Core_Cron_Manager' ) ) {
				\LTMS_Core_Cron_Manager::atomic_lock_release( 'ltms_kache_ai_lock' );
			}
		}
	}

	/**
	 * Procesa un lote explícito. apply=false genera vista previa sin escribir.
	 *
	 * @param array{product_ids?:int[], limit?:int, apply?:bool} $args Argumentos.
	 * @return array{status:string, processed:int, results:array<int, array>}
	 */
	public static function run_batch( array $args = [] ): array {
		$ids     = isset( $args['product_ids'] ) ? array_map( 'absint', (array) $args['product_ids'] ) : self::candidate_ids();
		$limit   = max( 1, min( 3, (int) ( $args['limit'] ?? 1 ) ) );
		$apply   = (bool) ( $args['apply'] ?? false );
		$results = [];

		foreach ( array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, $limit ) as $product_id ) {
			$results[ $product_id ] = self::enrich_product( $product_id, $apply );
		}

		return [ 'status' => 'done', 'processed' => count( $results ), 'results' => $results ];
	}

	/** IDs pendientes según el modo piloto/backfill. */
	private static function candidate_ids(): array {
		$mode = (string) LTMS_Core_Config::get( 'ltms_kache_ai_mode', 'pilot' );
		if ( 'pilot' === $mode ) {
			$raw = (string) LTMS_Core_Config::get( 'ltms_kache_ai_pilot_ids', '' );
			$ids = array_map( 'absint', preg_split( '/[\s,]+/', $raw ) ?: [] );
		} else {
			$ids = [];
			foreach ( LTMS_Business_Dropi_Sync::get_synced_products( 500 ) as $product ) {
				$ids[] = (int) $product->get_id();
			}
		}

		return array_values( array_filter( $ids, [ self::class, 'needs_processing' ] ) );
	}

	/** Un producto terminal no vuelve a llamarse salvo cambio de foto/taxonomía. */
	private static function needs_processing( int $product_id ): bool {
		if ( self::is_manual_locked( $product_id ) ) {
			return false;
		}
		$status = (string) get_post_meta( $product_id, self::META_STATUS, true );
		if ( ! in_array( $status, [ 'applied', 'preview', 'review' ], true ) ) {
			return true;
		}

		return (string) get_post_meta( $product_id, self::META_HASH, true ) !== self::source_hash( $product_id );
	}

	/**
	 * Enriquece un producto. La llamada a IA solo ocurre tras validar origen,
	 * locks e idempotencia. Nunca aplica cambios si apply=false.
	 */
	public static function enrich_product( int $product_id, bool $apply = false ): array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return [ 'status' => 'error', 'message' => 'WooCommerce no está disponible.' ];
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || '' === (string) $product->get_meta( LTMS_Business_Dropi_Sync::META_DROPI_ID ) ) {
			return [ 'status' => 'error', 'message' => 'El producto no pertenece al catálogo Dropi/KACHÉ.' ];
		}
		if ( '' === self::api_key() ) {
			return [ 'status' => 'missing_api_key', 'message' => 'Configura ltms_openrouter_api_key antes de llamar a la IA.' ];
		}
		if ( self::is_manual_locked( $product_id ) ) {
			return self::record( $product_id, 'locked', self::source_hash( $product_id ), [ 'message' => 'Edición manual o lock explícito; no se sobrescribe.' ] );
		}

		self::capture_original( $product );
		$hash        = self::source_hash( $product_id );
		$status      = (string) get_post_meta( $product_id, self::META_STATUS, true );
		$stored_hash = (string) get_post_meta( $product_id, self::META_HASH, true );
		if ( $hash === $stored_hash && in_array( $status, [ 'applied', 'preview', 'review' ], true ) ) {
			$existing = get_post_meta( $product_id, self::META_RESULT, true );
			if ( $apply && 'preview' === $status && is_array( $existing ) ) {
				return self::apply_proposal( $product, $existing );
			}
			return is_array( $existing ) ? $existing : [ 'status' => $status ];
		}

		$image = self::image_data_url( $product );
		if ( is_wp_error( $image ) ) {
			return self::record( $product_id, 'error', $hash, [ 'message' => $image->get_error_message() ] );
		}
		$original = get_post_meta( $product_id, self::META_ORIGINAL, true );
		$response = self::request_ai( (string) ( $original['name'] ?? $product->get_name() ), $image );
		if ( is_wp_error( $response ) ) {
			return self::record( $product_id, 'error', $hash, [ 'message' => $response->get_error_message() ] );
		}
		$proposal = self::validate_ai_response( $response, $product );
		if ( is_wp_error( $proposal ) ) {
			return self::record( $product_id, 'error', $hash, [ 'message' => $proposal->get_error_message() ] );
		}

		$proposal['source_hash'] = $hash;
		$proposal['model']       = self::MODEL;
		$minimum                 = max( 0.0, min( 1.0, (float) LTMS_Core_Config::get( 'ltms_kache_ai_min_confidence', 0.85 ) ) );
		if ( $proposal['confidence'] < $minimum ) {
			return self::record( $product_id, 'review', $hash, $proposal );
		}
		if ( ! $apply ) {
			return self::record( $product_id, 'preview', $hash, $proposal );
		}

		return self::apply_proposal( $product, $proposal );
	}

	/**
	 * Aprueba humanamente una vista previa/revisión sin una segunda llamada IA.
	 * La baja confianza deja de ser bloqueante solo porque una persona revisó.
	 */
	public static function approve_product( int $product_id ): array {
		$product  = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$status   = (string) get_post_meta( $product_id, self::META_STATUS, true );
		$proposal = get_post_meta( $product_id, self::META_RESULT, true );
		if ( ! $product instanceof \WC_Product || '' === (string) $product->get_meta( LTMS_Business_Dropi_Sync::META_DROPI_ID ) ) {
			return [ 'status' => 'error', 'message' => 'El producto no pertenece al catálogo Dropi/KACHÉ.' ];
		}
		if ( ! in_array( $status, [ 'preview', 'review' ], true ) || ! is_array( $proposal ) ) {
			return [ 'status' => 'error', 'message' => 'No hay una propuesta pendiente de revisión.' ];
		}

		return self::apply_proposal( $product, $proposal );
	}

	/** Aplica una propuesta validada, con segunda verificación anti-sobrescritura. */
	public static function apply_proposal( \WC_Product $product, array $proposal ): array {
		$product_id = (int) $product->get_id();
		if ( self::is_manual_locked( $product_id ) ) {
			return self::record( $product_id, 'locked', (string) ( $proposal['source_hash'] ?? '' ), [ 'message' => 'Edición manual detectada antes de guardar.' ] );
		}

		$category = self::resolve_category( (string) $proposal['category_slug'] );
		if ( is_wp_error( $category ) ) {
			return self::record( $product_id, 'review', (string) ( $proposal['source_hash'] ?? '' ), array_merge( $proposal, [ 'message' => $category->get_error_message() ] ) );
		}

		$description = self::build_description_html( $proposal );
		self::capture_original( $product );
		// KACHE-AI-TITLE-CASE: también normaliza previews ya almacenadas.
		$proposal['title'] = self::normalize_title( (string) $proposal['title'] );
		$product->set_name( (string) $proposal['title'] );
		$product->set_description( $description );
		$product->save();
		wp_set_object_terms( $product_id, [ (int) $category ], 'product_cat', false );

		$proposal['description_html'] = $description;
		$proposal['category_id']      = (int) $category;
		update_post_meta( $product_id, self::META_APPLIED, $proposal );
		self::log( 'info', 'KACHE_AI_APPLIED', sprintf( 'Producto %d enriquecido por IA; categoría %s', $product_id, $proposal['category_slug'] ), [ 'product_id' => $product_id, 'category' => $proposal['category_slug'] ] );

		return self::record( $product_id, 'applied', (string) ( $proposal['source_hash'] ?? '' ), $proposal );
	}

	/**
	 * Valida y normaliza el JSON del modelo. No se aceptan categorías externas,
	 * HTML, proveedor, costos, URLs ni títulos en mayúsculas sostenidas.
	 *
	 * @param string|array $response Respuesta cruda o decodificada.
	 * @param \WC_Product|null $product Producto para detectar nombre de proveedor.
	 * @return array|\WP_Error
	 */
	public static function validate_ai_response( $response, ?\WC_Product $product = null ) {
		if ( is_string( $response ) ) {
			$raw = trim( $response );
			$raw = preg_replace( '/^```(?:json)?\s*|\s*```$/i', '', $raw ) ?? $raw;
			$start = strpos( $raw, '{' );
			$end   = strrpos( $raw, '}' );
			if ( false === $start || false === $end || $end <= $start ) {
				return new \WP_Error( 'kache_ai_json', 'La IA no devolvió un objeto JSON.' );
			}
			$response = json_decode( substr( $raw, $start, $end - $start + 1 ), true );
		}
		if ( ! is_array( $response ) ) {
			return new \WP_Error( 'kache_ai_json', 'JSON de IA inválido.' );
		}

		$title       = self::normalize_title( self::single_line( $response['title'] ?? '' ) );
		$description = self::multi_line( $response['description'] ?? '' );
		$slug        = sanitize_key( (string) ( $response['category_slug'] ?? '' ) );
		$confidence  = (float) ( $response['confidence'] ?? -1 );
		$taxonomy    = self::taxonomy();
		if ( ! isset( $taxonomy[ $slug ] ) ) {
			return new \WP_Error( 'kache_ai_category', 'Categoría fuera de la taxonomía permitida: ' . $slug );
		}
		if ( $confidence < 0.0 || $confidence > 1.0 ) {
			return new \WP_Error( 'kache_ai_confidence', 'Confianza fuera del rango 0..1.' );
		}
		$title_length = function_exists( 'mb_strlen' ) ? mb_strlen( $title, 'UTF-8' ) : strlen( $title );
		if ( $title_length < 15 || $title_length > 80 || $title === mb_strtoupper( $title, 'UTF-8' ) ) {
			return new \WP_Error( 'kache_ai_title', 'Título vacío, demasiado corto/largo o en mayúsculas.' );
		}
		$description_length = function_exists( 'mb_strlen' ) ? mb_strlen( $description, 'UTF-8' ) : strlen( $description );
		if ( $description_length < 200 || $description_length > 1800 ) {
			return new \WP_Error( 'kache_ai_description', 'Descripción fuera del rango permitido.' );
		}

		$features = [];
		foreach ( (array) ( $response['features'] ?? [] ) as $feature ) {
			$feature = self::single_line( $feature );
			if ( '' !== $feature && ( function_exists( 'mb_strlen' ) ? mb_strlen( $feature, 'UTF-8' ) : strlen( $feature ) ) <= 160 ) {
				$features[] = $feature;
			}
		}
		$features = array_slice( array_values( array_unique( $features ) ), 0, 5 );
		if ( count( $features ) < 2 ) {
			return new \WP_Error( 'kache_ai_features', 'La IA debe aportar entre 2 y 5 características verificables.' );
		}

		$supplier = $product && method_exists( $product, 'get_meta' ) ? (string) $product->get_meta( '_ltms_dropi_supplier_name' ) : '';
		foreach ( [ $title, $description, implode( ' ', $features ) ] as $text ) {
			if ( self::has_forbidden_content( $text, $supplier ) ) {
				return new \WP_Error( 'kache_ai_content', 'Contenido rechazado: HTML, proveedor, costos, contacto o URL.' );
			}
		}

		return [
			'title'         => $title,
			'description'   => $description,
			'features'      => $features,
			'category_slug' => $slug,
			'confidence'    => $confidence,
			'reason'        => self::single_line( $response['reason'] ?? '' ),
		];
	}

	/** HTML seguro: toda salida IA se escapa; el pie comercial es server-side. */
	public static function build_description_html( array $proposal ): string {
		$html = '';
		foreach ( preg_split( '/\R{2,}/', (string) $proposal['description'] ) ?: [] as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( '' !== $paragraph ) {
				$html .= '<p>' . esc_html( $paragraph ) . '</p>';
			}
		}
		$html .= '<ul>';
		foreach ( (array) $proposal['features'] as $feature ) {
			$html .= '<li>' . esc_html( (string) $feature ) . '</li>';
		}
		$html .= '</ul>';

		$brand = class_exists( 'LTMS_Business_Dropi_Brand' )
			? (string) LTMS_Business_Dropi_Brand::config()['brand_name']
			: 'KACHÉ';
		// UIQA-FIX-002: la ficha se muestra bajo el H2 de descripción; las secciones internas son H3.
		$html .= '<h3>Envíos y entregas</h3>'
			. '<p>Despacho por transportadora aliada con guía de rastreo a todo el país. Al confirmar tu compra recibirás el número de guía para seguir tu pedido.</p>'
			. '<h3>Garantía y soporte</h3>'
			. '<p>Compra protegida: soporte y garantía ' . esc_html( $brand ) . '. Tienes derecho de retracto dentro de los 5 días hábiles siguientes a la compra (Ley 1480 de 2011), siempre que el producto esté sin uso y con su empaque original.</p>';

		return $html;
	}

	/** Llamada única a OpenRouter; SSL verificado y sin loguear credenciales. */
	private static function request_ai( string $name, string $image_data_url ) {
		$taxonomy = [];
		foreach ( self::taxonomy() as $slug => $term ) {
			$taxonomy[] = $slug . ' (' . $term['name'] . ': ' . $term['note'] . ')';
		}
		$prompt = "Analiza la foto real y el nombre crudo de este producto para una tienda colombiana. Nombre crudo: {$name}.\n"
			. "Devuelve SOLO un objeto JSON con title, description, features, category_slug, confidence y reason.\n"
			. "title: español natural de 15 a 80 caracteres, sin mayúsculas sostenidas ni proveedor.\n"
			. "description: 2 párrafos de 200 a 1800 caracteres en total, orientados al comprador final, sin HTML.\n"
			. "features: 2 a 5 hechos visibles o presentes en el nombre; nunca inventes medidas, materiales, edades, capacidades ni compatibilidad.\n"
			. "category_slug: elige EXACTAMENTE uno de esta taxonomía cerrada: " . implode( ' | ', $taxonomy ) . ".\n"
			. "confidence: número 0..1 de la seguridad conjunta de categoría y contenido. Usa menos de 0.85 si la imagen no permite decidir.\n"
			. "No incluyas precio, costo, margen, stock, proveedor, Dropi, contactos, URLs, claims médicos, envío gratis ni garantías en los campos generados.";

		$response = wp_remote_post( self::API_URL, [
			'timeout' => 75,
			'headers' => [
				'Authorization' => 'Bearer ' . self::api_key(),
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
				'HTTP-Referer'  => function_exists( 'home_url' ) ? home_url( '/' ) : 'https://lo-tengo.com.co/',
				'X-Title'       => 'LTMS KACHE Catalog AI',
			],
			'body' => wp_json_encode( [
				'model'       => self::MODEL,
				'messages'    => [ [ 'role' => 'user', 'content' => [
					[ 'type' => 'image_url', 'image_url' => [ 'url' => $image_data_url ] ],
					[ 'type' => 'text', 'text' => $prompt ],
				] ] ],
				'max_tokens'  => 1800,
				'temperature' => 0.2,
				'stream'      => false,
			] ),
		] );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error( 'kache_ai_http', 'OpenRouter respondió HTTP ' . $code . ': ' . substr( $body, 0, 300 ) );
		}
		$decoded = json_decode( $body, true );
		$content = $decoded['choices'][0]['message']['content'] ?? null;
		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return new \WP_Error( 'kache_ai_empty', 'OpenRouter no devolvió contenido utilizable.' );
		}

		return $content;
	}

	/** Descarga la foto pública como data URL; máximo 5 MB y MIME de imagen. */
	private static function image_data_url( \WC_Product $product ) {
		$image_id  = (int) $product->get_image_id();
		$image_url = $image_id > 0 ? wp_get_attachment_image_url( $image_id, 'medium' ) : '';
		if ( '' === (string) $image_url ) {
			return new \WP_Error( 'kache_ai_image', 'Producto sin imagen local para analizar.' );
		}
		$response = wp_remote_get( $image_url, [ 'timeout' => 30, 'redirection' => 3 ] );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new \WP_Error( 'kache_ai_image', 'La imagen no respondió HTTP 200.' );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		$mime = strtolower( trim( (string) wp_remote_retrieve_header( $response, 'content-type' ) ) );
		if ( '' === $body || strlen( $body ) > 5 * 1024 * 1024 || ! preg_match( '#^image/(jpe?g|png|webp)(?:;|$)#', $mime ) ) {
			return new \WP_Error( 'kache_ai_image', 'Imagen vacía, mayor de 5 MB o MIME no permitido: ' . $mime );
		}

		return 'data:' . explode( ';', $mime )[0] . ';base64,' . base64_encode( $body );
	}

	/** Resuelve/crea solo una categoría permitida y devuelve su term_id. */
	private static function resolve_category( string $slug ) {
		$taxonomy = self::taxonomy();
		if ( ! isset( $taxonomy[ $slug ] ) ) {
			return new \WP_Error( 'kache_ai_category', 'Categoría no permitida.' );
		}
		$term = get_term_by( 'slug', $slug, 'product_cat' );
		if ( $term && ! is_wp_error( $term ) ) {
			return (int) $term->term_id;
		}
		if ( ! $taxonomy[ $slug ]['create'] || ! self::bool_config( 'ltms_kache_ai_allow_new_categories', true ) ) {
			return new \WP_Error( 'kache_ai_category_missing', 'La categoría permitida no existe todavía: ' . $slug );
		}
		$created = wp_insert_term( $taxonomy[ $slug ]['name'], 'product_cat', [ 'slug' => $slug, 'parent' => 0 ] );
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		return (int) ( $created['term_id'] ?? 0 );
	}

	/** Captura una única vez el estado anterior a cualquier propuesta. */
	private static function capture_original( \WC_Product $product ): void {
		$product_id = (int) $product->get_id();
		if ( is_array( get_post_meta( $product_id, self::META_ORIGINAL, true ) ) ) {
			return;
		}
		update_post_meta( $product_id, self::META_ORIGINAL, [
			'name'         => (string) $product->get_name(),
			'description'  => (string) $product->get_description(),
			'category_ids' => self::category_ids( $product_id ),
		] );
	}

	/** Detecta lock explícito o cualquier cambio respecto al original/aplicado. */
	private static function is_manual_locked( int $product_id ): bool {
		if ( (bool) get_post_meta( $product_id, self::META_LOCKED, true ) || ! function_exists( 'wc_get_product' ) ) {
			return (bool) get_post_meta( $product_id, self::META_LOCKED, true );
		}
		$product  = wc_get_product( $product_id );
		$applied  = get_post_meta( $product_id, self::META_APPLIED, true );
		$original = get_post_meta( $product_id, self::META_ORIGINAL, true );
		if ( ! $product instanceof \WC_Product ) {
			return true;
		}
		if ( is_array( $applied ) ) {
			if ( (string) ( $applied['title'] ?? '' ) !== (string) $product->get_name() || (string) ( $applied['description_html'] ?? '' ) !== (string) $product->get_description() ) {
				return true;
			}
			return isset( $applied['category_id'] ) && self::category_ids( $product_id ) !== [ (int) $applied['category_id'] ];
		}
		// Una categoría específica previa es curación humana, no el fallback
		// temporal KACHÉ. La IA no la reemplaza durante el primer enriquecimiento.
		if ( self::has_specific_category( $product_id ) ) {
			return true;
		}
		if ( is_array( $original ) ) {
			return (string) ( $original['name'] ?? '' ) !== (string) $product->get_name()
				|| (string) ( $original['description'] ?? '' ) !== (string) $product->get_description();
		}

		return false;
	}

	/** Hash idempotente basado en origen, no en el título ya enriquecido. */
	private static function source_hash( int $product_id ): string {
		$original = get_post_meta( $product_id, self::META_ORIGINAL, true );
		$product  = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$name     = is_array( $original ) && isset( $original['name'] ) ? (string) $original['name'] : ( $product ? (string) $product->get_name() : '' );
		$image_id = $product && method_exists( $product, 'get_image_id' ) ? (int) $product->get_image_id() : 0;
		$image    = $image_id > 0 && function_exists( 'wp_get_attachment_image_url' ) ? (string) wp_get_attachment_image_url( $image_id, 'medium' ) : '';

		return hash( 'sha256', self::TAXONOMY_VERSION . '|' . $name . '|' . $image );
	}

	/** IDs de categorías actuales, ordenados para comparación estricta. */
	private static function category_ids( int $product_id ): array {
		$ids = wp_get_object_terms( $product_id, 'product_cat', [ 'fields' => 'ids' ] );
		if ( ! is_array( $ids ) ) {
			return [];
		}
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );

		return $ids;
	}

	/** Detecta una categoría específica distinta del fallback/default. */
	private static function has_specific_category( int $product_id ): bool {
		$default_id = (int) get_option( 'default_product_cat', 0 );
		$terms      = wp_get_object_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return false;
		}
		foreach ( $terms as $term ) {
			if ( 'kache' !== (string) ( $term->slug ?? '' ) && (int) ( $term->term_id ?? 0 ) !== $default_id ) {
				return true;
			}
		}

		return false;
	}

	/** Persiste estado y propuesta, nunca imagen, key ni payload HTTP. */
	private static function record( int $product_id, string $status, string $hash, array $result ): array {
		$result['status'] = $status;
		update_post_meta( $product_id, self::META_STATUS, $status );
		update_post_meta( $product_id, self::META_HASH, $hash );
		update_post_meta( $product_id, self::META_RESULT, $result );

		return $result;
	}

	private static function enabled(): bool {
		return self::bool_config( 'ltms_kache_ai_enabled', false );
	}

	private static function bool_config( string $key, bool $default ): bool {
		$value = LTMS_Core_Config::get( $key, $default );
		if ( is_bool( $value ) ) {
			return $value;
		}

		return in_array( strtolower( (string) $value ), [ '1', 'yes', 'true', 'on' ], true );
	}

	/** API key desde wp-config/opción cifrada; nunca se imprime ni persiste en meta. */
	private static function api_key(): string {
		$key = trim( (string) LTMS_Core_Config::get( 'ltms_openrouter_api_key', '' ) );
		if ( '' !== $key && class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'decrypt' ) ) {
			try {
				$decrypted = (string) LTMS_Core_Security::decrypt( $key );
				if ( '' !== $decrypted ) {
					$key = $decrypted;
				}
			} catch ( \Throwable $e ) {
				// Texto plano legacy; no loguear el valor.
			}
		}

		return $key;
	}

	/** KACHE-AI-TITLE-CASE: inicial natural sin alterar siglas ni el resto. */
	private static function normalize_title( string $title ): string {
		if ( '' === $title ) {
			return '';
		}
		if ( function_exists( 'mb_substr' ) && function_exists( 'mb_strtoupper' ) ) {
			$first = mb_strtoupper( mb_substr( $title, 0, 1, 'UTF-8' ), 'UTF-8' );
			return $first . mb_substr( $title, 1, null, 'UTF-8' );
		}

		return ucfirst( $title );
	}

	private static function single_line( $value ): string {
		$value = trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 500, 'UTF-8' ) : substr( $value, 0, 500 );
	}

	private static function multi_line( $value ): string {
		$value = trim( strip_tags( (string) $value ) );
		$value = preg_replace( "/\r\n?/", "\n", $value ) ?? $value;
		return preg_replace( "/\n{3,}/", "\n\n", $value ) ?? $value;
	}

	private static function has_forbidden_content( string $text, string $supplier = '' ): bool {
		$haystack = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		foreach ( [ 'dropi', 'proveedor', 'costo', 'margen', 'precio', 'whatsapp', 'http', 'www.', '@', '<', '>' ] as $needle ) {
			if ( false !== strpos( $haystack, $needle ) ) {
				return true;
			}
		}
		$supplier = trim( $supplier );

		return '' !== $supplier && false !== stripos( $text, $supplier );
	}

	private static function log( string $level, string $event, string $message, array $context ): void {
		if ( class_exists( 'LTMS_Core_Logger' ) ) {
			LTMS_Core_Logger::log( $event, $message, $context, strtoupper( $level ) );
		}
	}
}
