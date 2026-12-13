<?php
/**
 * LTMS Dropi — Ingesta del Feed Diario (DropAnalytics → KACHÉ)
 *
 * Endpoint REST para que el PC local (DropAnalytics, que sí puede renovar el
 * JWT de Dropi con TOTP) empuje el snapshot diario al servidor:
 *
 *   POST /wp-json/ltms/v1/dropi/feed
 *   Header: X-LTMS-Feed-Token: {token}
 *   Body:   JSON del feed (tolera el envoltorio DASH_DATA de data.js)
 *
 * El JSON queda guardado en {uploads}/ltms-dropi/feed.json y, si
 * ltms_dropi_feed_url está vacío, se autoconfigura con esa ruta local
 * (LTMS_Api_Dropi::get_feed() la lee directamente en modo FEED).
 *
 * Autenticación: token compartido (option ltms_dropi_feed_token, cifrada con
 * AES-256 si viene de la UI, o constante LTMS_DROPI_FEED_TOKEN en wp-config).
 * Sin token configurado el endpoint falla cerrado (403).
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 * @version    1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LTMS_Business_Dropi_Feed_Ingest
 */
class LTMS_Business_Dropi_Feed_Ingest {

	/** Ruta REST (relativa al namespace ltms/v1). */
	public const ROUTE = '/dropi/feed';

	/** Option con el token compartido. */
	public const TOKEN_OPTION = 'ltms_dropi_feed_token';

	/** Ruta relativa del archivo de feed dentro de uploads. */
	public const FEED_REL_PATH = 'ltms-dropi/feed.json';

	/** Tamaño máximo del body aceptado (10 MB). */
	private const MAX_BODY_BYTES = 10485760;

	/**
	 * Registra la ruta REST.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	/**
	 * Registra el endpoint POST /ltms/v1/dropi/feed.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			'ltms/v1',
			self::ROUTE,
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'handle' ],
				'permission_callback' => static function ( $request ): bool {
					$header = is_object( $request ) && method_exists( $request, 'get_header' )
						? (string) $request->get_header( 'x-ltms-feed-token' )
						: '';
					return self::check_token( '' !== $header ? $header : null );
				},
			]
		);
	}

	/**
	 * Handler del endpoint.
	 *
	 * @param mixed $request WP_REST_Request.
	 * @return \WP_REST_Response
	 */
	public static function handle( $request ): \WP_REST_Response {
		$fail = static function ( int $code, string $error ): \WP_REST_Response {
			self::log( 'warning', 'DROPI_FEED_REJECTED', $error );
			return new \WP_REST_Response( [ 'ok' => false, 'error' => $error ], $code );
		};

		$raw = (string) ( is_object( $request ) && method_exists( $request, 'get_body' ) ? $request->get_body() : '' );

		if ( '' === trim( $raw ) ) {
			return $fail( 422, 'Body vacío: envía el JSON del feed.' );
		}

		if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return $fail( 413, 'El feed excede el tamaño máximo (10 MB).' );
		}

		try {
			$feed = self::parse_feed( $raw );
		} catch ( \RuntimeException $e ) {
			return $fail( 422, $e->getMessage() );
		}

		// FEED-COMMISSION-AUDIT-2026-12-12: nunca reemplazar un catálogo válido
		// por un snapshot vacío, ranking parcial o entradas sin IDs útiles.
		try {
			\LTMS_Business_Dropi_Rules::complete_feed_products( $feed );
		} catch ( \RuntimeException $e ) {
			return $fail( 422, $e->getMessage() );
		}

		try {
			$guardado = self::persist( $feed );
		} catch ( \RuntimeException $e ) {
			self::log( 'error', 'DROPI_FEED_WRITE_FAIL', $e->getMessage() );
			return new \WP_REST_Response( [ 'ok' => false, 'error' => 'No se pudo escribir el feed: ' . $e->getMessage() ], 500 );
		}

		$auto_url = self::ensure_feed_url_option( $guardado['path'] );

		self::log(
			'info',
			'DROPI_FEED_INGESTED',
			sprintf(
				'Feed Dropi recibido: %d productos, %d proveedores (fecha feed %s). Archivo: %s%s',
				$guardado['productos'],
				$guardado['proveedores'],
				$guardado['fecha'] ?: 's/f',
				$guardado['path'],
				$auto_url ? ' — ltms_dropi_feed_url autoconfigurado' : ''
			)
		);

		return new \WP_REST_Response(
			[
				'ok'          => true,
				'path'        => $guardado['path'],
				'productos'   => $guardado['productos'],
				'proveedores' => $guardado['proveedores'],
				'fecha_feed'  => $guardado['fecha'],
				'feed_url_auto' => $auto_url,
			],
			200
		);
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Lógica pura (testeable sin WordPress)
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Valida el token compartido del header contra la configuración.
	 *
	 * Acepta: option ltms_dropi_feed_token (posiblemente cifrada 'v1:…') o la
	 * constante LTMS_DROPI_FEED_TOKEN (vía LTMS_Core_Config). Sin token
	 * configurado falla cerrado.
	 *
	 * @param string|null $provided Token del header (null si no vino).
	 * @param array|null  $cfg      Override de tests: ['token' => string].
	 * @return bool
	 */
	public static function check_token( ?string $provided, ?array $cfg = null ): bool {
		// Un token explícito en $cfg (aunque sea vacío) NO cae al option:
		// vacío = "sin token configurado" → fail closed.
		if ( is_array( $cfg ) && array_key_exists( 'token', $cfg ) ) {
			$esperado = (string) $cfg['token'];
		} else {
			$esperado = '';
			if ( class_exists( 'LTMS_Core_Config' ) ) {
				$esperado = (string) LTMS_Core_Config::get( self::TOKEN_OPTION, '' );
			}

			// FEED-COMMISSION-AUDIT-2026-12-12: aceptar v1 y v2/GCM, el formato
			// que LTMS_Core_Security::encrypt() escribe actualmente en la UI.
			if ( '' !== $esperado
				&& ( str_starts_with( $esperado, 'v1:' ) || str_starts_with( $esperado, 'v2:' ) )
				&& class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'maybe_decrypt' ) ) {
				try {
					$esperado = LTMS_Core_Security::maybe_decrypt( $esperado );
				} catch ( \Throwable $e ) {
					$esperado = ''; // Payload ilegible: fail closed.
				}
			}
		}

		if ( '' === $esperado || null === $provided || '' === $provided ) {
			return false;
		}

		return hash_equals( $esperado, $provided );
	}

	/**
	 * Decodifica el body del feed: tolera BOM, envoltorio data.js
	 * (const DASH_DATA = {…}) y espaciado previo/posterior.
	 *
	 * @param string $raw Body crudo.
	 * @return array Feed decodificado.
	 * @throws \RuntimeException Si el JSON es inválido.
	 */
	public static function parse_feed( string $raw ): array {
		$raw = trim( $raw, " \t\r\n\0\xEF\xBB\xBF" );

		$inicio = strpos( $raw, '{' );
		$fin    = strrpos( $raw, '}' );
		if ( false === $inicio || false === $fin || $fin <= $inicio ) {
			throw new \RuntimeException( 'El body no contiene un objeto JSON.' );
		}

		$feed = json_decode( substr( $raw, $inicio, $fin - $inicio + 1 ), true );

		if ( ! is_array( $feed ) ) {
			throw new \RuntimeException( 'JSON del feed inválido (json_decode falló).' );
		}

		if ( isset( $feed['DASH_DATA'] ) && is_array( $feed['DASH_DATA'] ) ) {
			$feed = $feed['DASH_DATA'];
		}

		return $feed;
	}

	/**
	 * Ruta absoluta destino del archivo de feed.
	 *
	 * @param string|null $basedir Directorio base (default: uploads de WP).
	 * @return string Ruta absoluta del archivo.
	 */
	public static function feed_target_path( ?string $basedir = null ): string {
		if ( null === $basedir || '' === $basedir ) {
			$basedir = function_exists( 'wp_upload_dir' )
				? (string) ( wp_upload_dir()['basedir'] ?? '' )
				: '';
		}

		if ( '' === $basedir ) {
			$basedir = sys_get_temp_dir();
		}

		return rtrim( $basedir, '/\\' ) . '/' . self::FEED_REL_PATH;
	}

	/**
	 * Resumen del feed: conteos tolerantes a los formatos de DropAnalytics.
	 *
	 * @param array $feed Feed decodificado.
	 * @return array{productos: int, proveedores: int, fecha: string}
	 */
	public static function feed_summary( array $feed ): array {
		$productos = 0;

		foreach ( [ 'productos', 'ranking_hoy', 'ranking_total', 'products' ] as $clave ) {
			if ( isset( $feed[ $clave ] ) && is_array( $feed[ $clave ] ) ) {
				$productos = max( $productos, count( $feed[ $clave ] ) );
			}
		}

		$proveedores = isset( $feed['proveedores'] ) && is_array( $feed['proveedores'] )
			? count( $feed['proveedores'] )
			: ( isset( $feed['suppliers'] ) && is_array( $feed['suppliers'] ) ? count( $feed['suppliers'] ) : 0 );

		$fecha = '';
		foreach ( [ 'fecha', 'date', 'generado' ] as $clave ) {
			if ( ! empty( $feed[ $clave ] ) && is_scalar( $feed[ $clave ] ) ) {
				$fecha = (string) $feed[ $clave ];
				break;
			}
		}

		return [ 'productos' => $productos, 'proveedores' => $proveedores, 'fecha' => $fecha ];
	}

	/**
	 * Escribe el feed en disco de forma atómica (tmp + rename) y retorna el
	 * resumen con la ruta absoluta.
	 *
	 * @param array       $feed       Feed decodificado.
	 * @param string|null $target_dir Directorio destino (default: uploads).
	 * @return array{path: string, productos: int, proveedores: int, fecha: string}
	 * @throws \RuntimeException Si no se puede crear el directorio ni escribir.
	 */
	public static function persist( array $feed, ?string $target_dir = null ): array {
		$path = self::feed_target_path( $target_dir );
		$dir  = dirname( $path );

		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			throw new \RuntimeException( "No se pudo crear el directorio: {$dir}" );
		}

		$json = json_encode( $feed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			throw new \RuntimeException( 'No se pudo serializar el feed (json_encode falló).' );
		}

		$tmp = $path . '.tmp-' . getmypid();
		if ( false === @file_put_contents( $tmp, $json, LOCK_EX ) ) {
			throw new \RuntimeException( "No se pudo escribir el archivo temporal en {$dir}" );
		}

		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			throw new \RuntimeException( "No se pudo mover el feed a {$path}" );
		}

		$resumen          = self::feed_summary( $feed );
		$resumen['path']  = $path;

		return $resumen;
	}

	/**
	 * Autoconfigura ltms_dropi_feed_url con la ruta del archivo si la option
	 * está vacía. No sobrescribe una decisión del admin.
	 *
	 * @param string     $path Ruta absoluta del feed persistido.
	 * @param array|null $cfg  Override de tests: ['feed_url' => string].
	 * @return bool true si se autoconfiguró ahora.
	 */
	public static function ensure_feed_url_option( string $path, ?array $cfg = null ): bool {
		$actual = (string) ( $cfg['feed_url'] ?? '' );

		if ( '' === $actual && class_exists( 'LTMS_Core_Config' ) ) {
			$actual = (string) LTMS_Core_Config::get( 'ltms_dropi_feed_url', '' );
		}

		if ( '' !== $actual ) {
			return false;
		}

		if ( ! function_exists( 'update_option' ) ) {
			return false;
		}

		// FEED-COMMISSION-AUDIT-2026-12-12: persistir en ambos almacenamientos.
		// Si ltms_settings ya contiene feed_url='', escribir solo la opción
		// individual dejaba la ingesta aparentemente activa pero sin fuente real.
		$group_ok = true;
		if ( class_exists( 'LTMS_Core_Config' ) && method_exists( 'LTMS_Core_Config', 'set' ) ) {
			$group_ok = (bool) LTMS_Core_Config::set( 'ltms_dropi_feed_url', $path );
		}
		$individual_ok = (bool) update_option( 'ltms_dropi_feed_url', $path );
		if ( class_exists( 'LTMS_Core_Config' ) ) {
			LTMS_Core_Config::flush_cache();
		}

		return $group_ok && $individual_ok;
	}

	/**
	 * Logging tolerante.
	 *
	 * @param string $level   info|warning|error.
	 * @param string $event   Evento.
	 * @param string $message Mensaje.
	 * @return void
	 */
	private static function log( string $level, string $event, string $message ): void {
		if ( class_exists( 'LTMS_Core_Logger' ) && method_exists( 'LTMS_Core_Logger', $level ) ) {
			LTMS_Core_Logger::{ $level }( $event, $message, [] );
			return;
		}

		error_log( 'LTMS Dropi Feed [' . $event . '] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
