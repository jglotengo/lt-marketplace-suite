<?php
/**
 * LTMS Dropi API Client
 *
 * Cliente para Dropi (dropshipping Colombia). Consume el BFF de Dropi
 * (api-v2.dropi.co) con JWT Bearer, y soporta modo FEED: consumir un JSON
 * generado por el extractor local (DropAnalytics) cuando el servidor no
 * puede renovar el token (2FA TOTP).
 *
 * Endpoints BFF utilizados (verificados en dropi-analytics/scripts/local-snapshot.js):
 *   GET  /bff/indicators/supplier/{id}/metrics  → pedidos del mes del proveedor
 *   GET  /bff/product-hunts/categories          → categorías BFF
 *   POST /bff/products/v4/index                 → catálogo paginado (payload a validar
 *                                                 contra tráfico capturado real)
 *
 * Config (LTMS settings / wp-config):
 *   - ltms_dropi_api_token   JWT de Dropi (cifrar con LTMS_Core_Security::encrypt()).
 *   - ltms_dropi_api_base    Base del BFF (default https://api-v2.dropi.co).
 *   - ltms_dropi_feed_url    URL (o ruta local) de un feed JSON del extractor.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/api
 * @version    1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LTMS_Api_Dropi
 */
class LTMS_Api_Dropi extends LTMS_Abstract_API_Client {

	/**
	 * Resuelve el token BFF vigente: configuración → transient → error controlado.
	 *
	 * @return string Token (vacío si no hay ninguno configurado: modo FEED).
	 * @throws \RuntimeException Solo si el token configurado es ilegible.
	 */
	public function resolve_token(): string {
		$token = (string) LTMS_Core_Config::get( 'ltms_dropi_bff_token', '' );

		if ( '' === $token ) {
			$token = (string) LTMS_Core_Config::get( 'ltms_dropi_api_token', '' );
		}

		if ( '' === $token ) {
			return '';
		}

		// El token se puede guardar cifrado; intentar descifrar y caer a texto plano.
		if ( class_exists( 'LTMS_Core_Security' ) && method_exists( 'LTMS_Core_Security', 'decrypt' ) ) {
			try {
				$decrypted = LTMS_Core_Security::decrypt( $token );
				if ( is_string( $decrypted ) && '' !== $decrypted ) {
					$token = $decrypted;
				}
			} catch ( \Throwable $e ) {
				// No era un payload cifrado válido: usar el valor tal cual.
			}
		}

		return $token;
	}

	/**
	 * Realiza una petición al BFF de Dropi con los headers de sesión.
	 *
	 * @param string $method   Método HTTP.
	 * @param string $endpoint Endpoint relativo al BFF.
	 * @param array  $data     Body (POST/PUT).
	 * @param bool   $retry    Reintentar errores de red.
	 * @return array Respuesta decodificada.
	 * @throws \RuntimeException Sin token o error HTTP.
	 */
	public function request_bff( string $method, string $endpoint, array $data = [], bool $retry = true ): array {
		$token = $this->resolve_token();

		if ( '' === $token ) {
			throw new \RuntimeException(
				'LTMS Dropi: sin token BFF (configurar ltms_dropi_api_token o usar modo FEED).'
			);
		}

		$auth = 'Bearer ' . $token;

		return $this->perform_request(
			$method,
			$endpoint,
			$data,
			[
				'accept'          => 'application/json, text/plain, */*',
				'authorization'   => $auth,
				'x-authorization' => $auth,
				'x-host'          => 'co',
			],
			$retry
		);
	}

	/**
	 * Métricas de un proveedor (pedidos del mes y salud logística).
	 *
	 * @param int|string $supplier_id ID del proveedor en Dropi.
	 * @return array Ej: [ 'total_monthly_orders' => 39682, ... ].
	 * @throws \RuntimeException Si la consulta falla.
	 */
	public function get_supplier_metrics( $supplier_id ): array {
		$supplier_id = rawurlencode( (string) $supplier_id );
		$response    = $this->request_bff( 'GET', '/bff/indicators/supplier/' . $supplier_id . '/metrics' );

		return is_array( $response['data'] ?? null ) ? $response['data'] : [];
	}

	/**
	 * Categorías BFF de product hunts.
	 *
	 * @return array Lista [ ['id'=>..., 'name'=>...], ... ].
	 * @throws \RuntimeException Si la consulta falla.
	 */
	public function get_categories(): array {
		$response = $this->request_bff( 'GET', '/bff/product-hunts/categories' );

		return is_array( $response['data'] ?? null ) ? $response['data'] : [];
	}

	/**
	 * Catálogo paginado de un proveedor (BFF products/v4/index).
	 *
	 * NOTA: el payload exacto debe validarse contra una petición capturada real
	 * (la extensión de dropi-analytics puede volcarla). Se envía una estructura
	 * conservadora y el parseo tolera ambos formatos de respuesta.
	 *
	 * @param int|string $supplier_id ID del proveedor.
	 * @param int        $page        Página (1-based).
	 * @param int        $limit       Tamaño de página.
	 * @return array [ 'items' => array[], 'raw' => array ].
	 * @throws \RuntimeException Si la consulta falla.
	 */
	public function get_supplier_products( $supplier_id, int $page = 1, int $limit = 100 ): array {
		$response = $this->request_bff(
			'POST',
			'/bff/products/v4/index',
			[
				'supplierId' => (int) $supplier_id,
				'page'       => $page,
				'limit'      => $limit,
			]
		);

		return [
			'items' => self::extract_product_items( $response ),
			'raw'   => $response,
		];
	}

	/**
	 * Lee candidatos desde un FEED JSON (modo robusto sin token).
	 *
	 * El feed es generado por DropAnalytics (PC local) y puede ser:
	 *  - URL pública protegida (ltms_dropi_feed_url).
	 *  - Ruta de archivo local dentro del servidor.
	 *
	 * Formato esperado (tolerante):
	 *   { "productos": [...], "proveedores": [...] }
	 *   o directamente [ {...}, {...} ].
	 *
	 * @return array [ 'productos' => array[], 'proveedores' => array[] ].
	 * @throws \RuntimeException Si el feed no existe o es inválido.
	 */
	public function get_feed(): array {
		$feed_url = (string) LTMS_Core_Config::get( 'ltms_dropi_feed_url', '' );

		if ( '' === $feed_url ) {
			throw new \RuntimeException( 'LTMS Dropi: ltms_dropi_feed_url no configurado (modo FEED).' );
		}

		if ( preg_match( '#^https?://#i', $feed_url ) ) {
			$response = wp_remote_get(
				$feed_url,
				[ 'timeout' => $this->timeout, 'sslverify' => true ]
			);

			if ( is_wp_error( $response ) ) {
				throw new \RuntimeException( 'LTMS Dropi feed: ' . $response->get_error_message() );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				throw new \RuntimeException( 'LTMS Dropi feed: HTTP ' . $code );
			}

			$body = wp_remote_retrieve_body( $response );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
			$body = (string) @file_get_contents( $feed_url );
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			throw new \RuntimeException( 'LTMS Dropi feed: JSON inválido.' );
		}

		// data.js usa `const DASH_DATA = {...};` — tolerar ese envoltorio.
		if ( isset( $decoded['DASH_DATA'] ) && is_array( $decoded['DASH_DATA'] ) ) {
			$decoded = $decoded['DASH_DATA'];
		}

		// Fusionar productos + rankings (los rankings aportan tier/vendidas_dia,
		// imprescindibles para R4; usar solo `productos` dejaba todo rechazado).
		$productos = class_exists( 'LTMS_Business_Dropi_Rules' )
			? LTMS_Business_Dropi_Rules::complete_feed_products( $decoded )
			: ( $decoded['productos'] ?? $decoded['products'] ?? $decoded['ranking_total'] ?? ( isset( $decoded[0] ) ? $decoded : [] ) );
		$provs     = $decoded['proveedores'] ?? $decoded['suppliers'] ?? [];

		// FEED-COMMISSION-AUDIT-2026-12-12: un snapshot vacío no es evidencia
		// de que el catálogo fue eliminado; abortar antes de contar ausencias.
		if ( ! is_array( $productos ) || $productos === [] ) {
			throw new \RuntimeException( 'LTMS Dropi feed vacío: se conserva el catálogo anterior.' );
		}

		return [
			'productos'   => $productos,
			'proveedores' => is_array( $provs ) ? $provs : [],
		];
	}

	/**
	 * Extrae la lista de productos de una respuesta BFF tolerando formatos.
	 *
	 * @param array $response Respuesta decodificada del BFF.
	 * @return array Lista de productos.
	 */
	public static function extract_product_items( array $response ): array {
		foreach ( [ 'data', 'products', 'items', 'results' ] as $key ) {
			if ( isset( $response[ $key ] ) && is_array( $response[ $key ] ) ) {
				// data puede venir como data.items o data.products.
				foreach ( [ 'items', 'products', 'data' ] as $inner ) {
					if ( isset( $response[ $key ][ $inner ] ) && is_array( $response[ $key ][ $inner ] ) ) {
						return $response[ $key ][ $inner ];
					}
				}

				// O la lista directa de productos.
				if ( isset( $response[ $key ][0] ) && is_array( $response[ $key ][0] ) ) {
					return $response[ $key ];
				}
			}
		}

		return [];
	}

	/**
	 * Health check contra el BFF (categorías: endpoint barato).
	 *
	 * @return array{status: string, message: string, latency_ms?: int}
	 */
	public function health_check(): array {
		$start = microtime( true );

		try {
			$this->request_bff( 'GET', '/bff/product-hunts/categories', [], false );
			$latency = (int) round( ( microtime( true ) - $start ) * 1000 );

			return [
				'status'     => 'ok',
				'message'    => 'Conectado a Dropi BFF',
				'latency_ms' => $latency,
			];
		} catch ( \Throwable $e ) {
			return [
				'status'  => 'error',
				'message' => $e->getMessage(),
			];
		}
	}
}
