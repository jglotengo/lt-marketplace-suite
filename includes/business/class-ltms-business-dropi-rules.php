<?php
/**
 * LTMS Dropi — Motor de Reglas Duras de Publicación
 *
 * Decide qué productos Dropi se publican en KACHE (Lo Tengo Marketplace).
 * Clase PURA: sin dependencias de WordPress salvo LTMS_Core_Config (con
 * fallback a defaults), 100% testeable.
 *
 * Reglas (docs/dropi/REGLAS-DURAS.md):
 *   R1 Foto obligatoria
 *   R2 Precio válido (costo > 0 y PVP > 0; descarta PVP basura <= 1)
 *   R3 Stock > 50
 *   R4 Tier S o A según informe DropAnalytics
 *   R5 Margen neto = PVP − costo − flete − CPA ≥ mínimo (default 20.000 COP)
 *   R6 Proveedor con salud logística (pedidos/mes ≥ umbral o whitelist)
 *   R7 Producto publicable (nombre, tipo conocido, campos coherentes)
 *
 * Modos de publicación (config ltms_dropi_mode):
 *   estricto    — R1..R7 tal cual con el PVP de Dropi.
 *   reprecio    — R1..R4,R6,R7 y R5 con PVP_KACHE = max(PVP Dropi, costo+margen_total,
 *                 costo×markup); no publica si el markup requerido excede el máximo.
 *   portafolio  — como reprecio pero los productos tier S de alta velocidad
 *                 (vendidas/día ≥ umbral) aceptan un margen reducido para financiar
 *                 CPA con volumen.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 * @version    1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LTMS_Business_Dropi_Rules
 */
class LTMS_Business_Dropi_Rules {

	/** Modos soportados. */
	public const MODES = [ 'estricto', 'reprecio', 'portafolio' ];

	/** Tiers de producto válidos en el informe. */
	public const TIERS = [ 'S', 'A', 'B', 'C', 'D' ];

	/**
	 * Configuración efectiva (defaults ← LTMS_Core_Config).
	 *
	 * @param array|null $overrides Sobrescribe claves puntuales (tests).
	 * @return array<string, mixed>
	 */
	public static function config( ?array $overrides = null ): array {
		$defaults = [
			'mode'                    => 'portafolio',
			'flete'                   => 25000.0,
			'cpa'                     => 10000.0,
			'min_margin'              => 20000.0,
			'min_margin_fast_s'       => 5000.0,   // portafolio: tier S de alta velocidad.
			'fast_s_min_daily'        => 80,       // vendidas/día para "alta velocidad".
			'min_stock'               => 51,       // stock > 50.
			'allowed_tiers'           => [ 'S', 'A', 'B' ], // S/A vendibles + B de tiquete alto (R5 protege el margen).
			'require_image'           => true,
			'require_price'           => true,
			'block_dropi_images'      => true,     // R1: bloquear imágenes con marca Dropi.
			'min_pvp'                 => 25000.0,  // PVP mínimo publicable en KACHE.
			'markup'                  => 2.5,      // markup objetivo para PVP KACHE.
			'markup_max'              => 3.0,      // markup máximo viable.
			'supplier_min_orders'     => 1000,     // R6: pedidos/mes del proveedor.
			'supplier_whitelist'      => [],       // R6: IDs siempre aprobados.
		];

		$map = [
			'mode'                => 'ltms_dropi_mode',
			'flete'               => 'ltms_dropi_flete',
			'cpa'                 => 'ltms_dropi_cpa',
			'min_margin'          => 'ltms_dropi_min_margin',
			'min_margin_fast_s'   => 'ltms_dropi_min_margin_fast_s',
			'fast_s_min_daily'    => 'ltms_dropi_fast_s_min_daily',
			'min_stock'           => 'ltms_dropi_min_stock',
			'require_image'       => 'ltms_dropi_require_image',
			'require_price'       => 'ltms_dropi_require_price',
			'block_dropi_images'  => 'ltms_dropi_block_dropi_images',
			'markup'              => 'ltms_dropi_markup',
			'markup_max'          => 'ltms_dropi_markup_max',
			'min_pvp'             => 'ltms_dropi_min_pvp',
			'supplier_min_orders' => 'ltms_dropi_supplier_min_orders',
		];

		if ( class_exists( 'LTMS_Core_Config' ) ) {
			foreach ( $map as $key => $option ) {
				$value = LTMS_Core_Config::get( $option, null );
				if ( null !== $value && '' !== $value ) {
					$defaults[ $key ] = $value;
				}
			}

			$tiers = LTMS_Core_Config::get( 'ltms_dropi_allowed_tiers', null );
			if ( is_string( $tiers ) && '' !== trim( $tiers ) ) {
				$defaults['allowed_tiers'] = self::parse_tiers( $tiers );
			}

			$whitelist = LTMS_Core_Config::get( 'ltms_dropi_supplier_whitelist', null );
			if ( is_string( $whitelist ) && '' !== trim( $whitelist ) ) {
				$defaults['supplier_whitelist'] = self::parse_id_list( $whitelist );
			}
		}

		if ( is_array( $overrides ) ) {
			$defaults = array_merge( $defaults, $overrides );
		}

		// Sanidad de tipos.
		$defaults['flete']               = max( 0.0, (float) $defaults['flete'] );
		$defaults['cpa']                 = max( 0.0, (float) $defaults['cpa'] );
		$defaults['min_margin']          = max( 0.0, (float) $defaults['min_margin'] );
		$defaults['min_margin_fast_s']   = max( 0.0, (float) $defaults['min_margin_fast_s'] );
		$defaults['min_stock']           = max( 0, (int) $defaults['min_stock'] );
		$defaults['markup']              = max( 1.0, (float) $defaults['markup'] );
		$defaults['markup_max']          = max( $defaults['markup'], (float) $defaults['markup_max'] );
		$defaults['min_pvp']             = max( 0.0, (float) $defaults['min_pvp'] );
		$defaults['fast_s_min_daily']    = max( 1, (int) $defaults['fast_s_min_daily'] );
		$defaults['supplier_min_orders'] = max( 0, (int) $defaults['supplier_min_orders'] );
		$defaults['require_image']       = (bool) $defaults['require_image'];
		$defaults['require_price']       = (bool) $defaults['require_price'];
		$defaults['block_dropi_images']  = (bool) $defaults['block_dropi_images'];

		if ( ! in_array( $defaults['mode'], self::MODES, true ) ) {
			$defaults['mode'] = 'portafolio';
		}

		$defaults['allowed_tiers'] = array_values(
			array_intersect( (array) $defaults['allowed_tiers'], self::TIERS )
		);

		return $defaults;
	}

	/**
	 * Normaliza un producto proveniente del feed DropAnalytics o del BFF Dropi
	 * a la estructura canónica del motor.
	 *
	 * Las imágenes cuya URL lleva la palabra "dropi" (material de marca de Dropi
	 * re-subido por el proveedor) se separan a `imagenes_bloqueadas`: no deben
	 * subirse a KACHE y el producto requiere buscar una imagen limpia.
	 *
	 * @param array      $raw Producto crudo.
	 * @param array|null $cfg Configuración (tests).
	 * @return array Producto canónico.
	 */
	public static function normalize_product( array $raw, ?array $cfg = null ): array {
		$cfg = $cfg ?? self::config();

		$stock = $raw['stock'] ?? $raw['stock_total'] ?? null;
		if ( is_string( $stock ) && is_numeric( $stock ) ) {
			$stock = (int) $stock;
		}

		$costo = $raw['precio_proveedor'] ?? $raw['sale_price'] ?? $raw['costo'] ?? null;
		$pvp   = $raw['precio_sugerido'] ?? $raw['suggested_price'] ?? $raw['pvp'] ?? $raw['pvp_dropi'] ?? null;

		// Imágenes: acepta string, lista de strings o lista de arrays {url}.
		$imagenes = self::normalize_images( $raw['imagenes'] ?? $raw['images'] ?? $raw['urlImage'] ?? $raw['image'] ?? [] );

		// R1: separar imágenes con marca Dropi (no se suben; buscar imagen limpia).
		$bloqueadas = [];
		if ( ! empty( $cfg['block_dropi_images'] ) ) {
			foreach ( $imagenes as $i => $img ) {
				if ( self::is_dropi_branded_image( $img ) ) {
					$bloqueadas[] = $img;
					unset( $imagenes[ $i ] );
				}
			}
			$imagenes = array_values( $imagenes );
		}

		$tier = strtoupper( trim( (string) ( $raw['tier'] ?? '' ) ) );
		if ( ! in_array( $tier, self::TIERS, true ) ) {
			$tier = '';
		}

		$vendidas_dia = $raw['vendidas_dia'] ?? $raw['vendidas_hoy'] ?? $raw['daily_sales'] ?? 0;

		return [
			'id'               => (string) ( $raw['id'] ?? $raw['producto_id'] ?? '' ),
			'nombre'           => trim( (string) ( $raw['nombre'] ?? $raw['name'] ?? '' ) ),
			'tipo'             => strtoupper( trim( (string) ( $raw['tipo'] ?? $raw['type'] ?? 'SIMPLE' ) ) ),
			'costo'            => is_numeric( $costo ) ? (float) $costo : 0.0,
			'pvp_dropi'        => is_numeric( $pvp ) ? (float) $pvp : 0.0,
			'stock'            => is_numeric( $stock ) ? (int) $stock : null,
			'imagenes'         => $imagenes,
			'imagenes_bloqueadas' => $bloqueadas,
			'tier'             => $tier,
			'vendidas_dia'     => is_numeric( $vendidas_dia ) ? (float) $vendidas_dia : 0.0,
			'vendidas_total'   => is_numeric( $raw['vendidas_total'] ?? null ) ? (float) $raw['vendidas_total'] : 0.0,
			'proveedor_id'     => (string) ( $raw['proveedor_id'] ?? $raw['supplier_id'] ?? '' ),
			'proveedor_nombre' => trim( (string) ( $raw['proveedor'] ?? $raw['supplier'] ?? '' ) ),
			'categorias'       => self::normalize_categories( $raw['categorias'] ?? $raw['categories'] ?? [] ),
		];
	}

	/**
	 * Evalúa un producto contra TODAS las reglas duras.
	 *
	 * @param array      $producto  Producto (crudo o normalizado).
	 * @param array|null $proveedor Datos del proveedor: ['id', 'pedidos_mes', 'verified'].
	 * @param array|null $overrides Overrides de configuración (tests).
	 * @return array{
	 *   aprobado: bool,
	 *   reglas: array<string, array{ok: bool, motivo: string}>,
	 *   motivos: string[],
	 *   precio_kache: float|null,
	 *   margen_neto: float|null,
	 *   markup: float|null,
	 *   revisar: bool,
	 *   buscar_imagen: bool
	 * }
	 */
	public static function evaluate( array $producto, ?array $proveedor = null, ?array $overrides = null ): array {
		$cfg    = self::config( $overrides );
		$es_canonico = isset( $producto['imagenes'], $producto['costo'], $producto['nombre'] );
		$p      = $es_canonico ? $producto : self::normalize_product( $producto, $cfg );
		$reglas = [];

		// ── R1: foto obligatoria ─────────────────────────────────────────────
		$bloqueadas = (array) ( $p['imagenes_bloqueadas'] ?? [] );
		$r1_dropi   = false;

		if ( ! $cfg['require_image'] || ! empty( $p['imagenes'] ) ) {
			$r1_ok    = true;
			$r1_motivo = '';
		} elseif ( ! empty( $bloqueadas ) ) {
			$r1_ok     = false;
			$r1_dropi  = true;
			$r1_motivo = sprintf(
				'Imagen con marca Dropi bloqueada (%d): se debe buscar una imagen limpia — revisión manual',
				count( $bloqueadas )
			);
		} else {
			$r1_ok     = false;
			$r1_motivo = 'Sin foto: el producto no tiene imágenes válidas';
		}

		$reglas['R1'] = [
			'ok'     => $r1_ok,
			'motivo' => $r1_motivo,
		];

		// ── R2: precio válido ────────────────────────────────────────────────
		if ( $cfg['require_price'] ) {
			$r2_ok = $p['costo'] > 0 && $p['pvp_dropi'] > 1;
		} else {
			$r2_ok = $p['costo'] > 0;
		}
		$reglas['R2'] = [
			'ok'     => $r2_ok,
			'motivo' => $r2_ok
				? ''
				: ( $p['costo'] <= 0
					? 'Sin precio de proveedor (costo <= 0)'
					: 'PVP de Dropi inválido o basura (<= 1): requiere pricing manual' ),
		];

		// ── R3: stock > 50 ───────────────────────────────────────────────────
		$r3_ok    = null !== $p['stock'] && $p['stock'] >= $cfg['min_stock'];
		$reglas['R3'] = [
			'ok'     => $r3_ok,
			'motivo' => $r3_ok
				? ''
				: ( null === $p['stock']
					? 'Stock desconocido en Dropi'
					: sprintf( 'Stock insuficiente (%d <= %d)', $p['stock'], $cfg['min_stock'] - 1 ) ),
		];

		// ── R4: tier S/A ─────────────────────────────────────────────────────
		$r4_ok    = in_array( $p['tier'], $cfg['allowed_tiers'], true );
		$reglas['R4'] = [
			'ok'     => $r4_ok,
			'motivo' => $r4_ok ? '' : sprintf( 'Tier "%s" fuera de los publicables (%s)', $p['tier'] ?: 's/d', implode( '/', $cfg['allowed_tiers'] ) ),
		];

		// ── R7: producto publicable (estructura) ─────────────────────────────
		$r7_ok = '' !== $p['nombre'] && '' !== $p['id']
			&& in_array( $p['tipo'], [ 'SIMPLE', 'VARIABLE' ], true );
		$reglas['R7'] = [
			'ok'     => $r7_ok,
			'motivo' => $r7_ok ? '' : 'Producto no publicable: falta nombre/ID o tipo desconocido',
		];

		// ── Precio KACHE y R5: margen neto ──────────────────────────────────
		$precio = self::compute_price( $p, $cfg );
		$reglas['R5'] = [
			'ok'     => false,
			'motivo' => 'No evaluable (faltan datos de precio)',
		];

		$margen      = null;
		$markup      = null;
		$revisar     = false;
		$precio_kache = null;

		if ( null !== $precio ) {
			$precio_kache = $precio['pvp_kache'];
			$margen       = $precio['margen_neto'];
			$markup       = $precio['markup'];

			if ( $precio['revisar'] ) {
				$reglas['R5']['motivo'] = sprintf(
					'Markup requerido %.2fx excede el máximo viable (%.2fx): revisión manual de precio',
					(float) $markup,
					$cfg['markup_max']
				);
				$revisar = true;
			} else {
				$margen_minimo = self::required_margin( $p, $cfg );
				$r5_ok         = $margen >= $margen_minimo;
				$reglas['R5']  = [
					'ok'     => $r5_ok,
					'motivo' => $r5_ok
						? ''
						: sprintf(
							'Margen neto %.0f < mínimo %.0f (flete %.0f + CPA %.0f)',
							$margen,
							$margen_minimo,
							$cfg['flete'],
							$cfg['cpa']
						),
				];
			}
		}

		// ── R6: proveedor con salud logística ────────────────────────────────
		$reglas['R6'] = self::evaluate_supplier( $proveedor, $p, $cfg );

		// ── Veredicto ────────────────────────────────────────────────────────
		$motivos = [];
		foreach ( $reglas as $id => $regla ) {
			if ( ! $regla['ok'] ) {
				$motivos[] = $id . ': ' . $regla['motivo'];
			}
		}

		// Imagen con marca Dropi como único problema → cola de "buscar imagen",
		// no un rechazo duro.
		if ( $r1_dropi && 1 === count( $motivos ) ) {
			$revisar = true;
		}

		return [
			'aprobado'     => [] === $motivos,
			'reglas'       => $reglas,
			'motivos'      => $motivos,
			'precio_kache' => $precio_kache,
			'margen_neto'  => $margen,
			'markup'       => $markup,
			'revisar'      => $revisar,
			'buscar_imagen' => $r1_dropi,
		];
	}

	/**
	 * R6 — Salud logística del proveedor.
	 *
	 * Pasa si: está en whitelist, O pedidos_mes ≥ umbral, O está verificado
	 * por Dropi (verified_user) con pedidos > 0.
	 *
	 * @param array|null $proveedor ['id', 'pedidos_mes', 'verified', 'fulfillment'].
	 * @param array      $producto  Producto normalizado (para el ID de proveedor fallback).
	 * @param array      $cfg       Configuración.
	 * @return array{ok: bool, motivo: string}
	 */
	public static function evaluate_supplier( ?array $proveedor, array $producto, ?array $cfg = null ): array {
		$cfg = $cfg ?? self::config();

		$prov_id = (string) ( $proveedor['id'] ?? $producto['proveedor_id'] ?? '' );

		if ( '' !== $prov_id && in_array( $prov_id, array_map( 'strval', $cfg['supplier_whitelist'] ), true ) ) {
			return [ 'ok' => true, 'motivo' => '' ];
		}

		$pedidos = null;
		if ( isset( $proveedor['pedidos_mes'] ) && is_numeric( $proveedor['pedidos_mes'] ) ) {
			$pedidos = (int) $proveedor['pedidos_mes'];
		}

		if ( null === $pedidos ) {
			// Sin métricas no se puede aprobar por score; solo whitelist pasa.
			return [
				'ok'     => false,
				'motivo' => sprintf( 'Proveedor %s sin métricas de logística (no está en whitelist)', $prov_id ?: 's/d' ),
			];
		}

		$verificado = ! empty( $proveedor['verified'] ) || ! empty( $proveedor['verified_user'] );

		if ( $pedidos >= $cfg['supplier_min_orders'] ) {
			return [ 'ok' => true, 'motivo' => '' ];
		}

		if ( $verificado && $pedidos > 0 ) {
			return [ 'ok' => true, 'motivo' => '' ];
		}

		return [
			'ok'     => false,
			'motivo' => sprintf(
				'Proveedor %s con %d pedidos/mes < mínimo %d',
				$prov_id ?: 's/d',
				$pedidos,
				$cfg['supplier_min_orders']
			),
		];
	}

	/**
	 * R5 — Cálculo del precio de publicación KACHE y viabilidad.
	 *
	 * Modo `estricto`: se respeta el PVP de mercado de Dropi tal cual.
	 *
	 * Modos `reprecio`/`portafolio`:
	 *   1. Si el PVP de Dropi ya deja el margen exigido → se usa tal cual
	 *      (competitivo, con terminación .900 hacia abajo).
	 *   2. Si no → PVP_KACHE = max( terminación(max(PVP Dropi, costo×markup, min_pvp)),
	 *                               terminación_alza(costo + flete + CPA + margen_meta) )
	 *      El piso se redondea SIEMPRE hacia arriba para no romper la garantía
	 *      de margen con la terminación psicológica.
	 *
	 * Retorna null si no hay datos de costo suficientes.
	 *
	 * @param array     $p Producto normalizado.
	 * @param array|null $cfg Configuración.
	 * @return array{pvp_kache: float, margen_neto: float, markup: float, revisar: bool}|null
	 */
	public static function compute_price( array $p, ?array $cfg = null ): ?array {
		$cfg = $cfg ?? self::config();

		if ( $p['costo'] <= 0 ) {
			return null;
		}

		$costo = $p['costo'];

		// Modo estricto: precio de mercado de Dropi sin cambios.
		if ( 'estricto' === $cfg['mode'] ) {
			$margen = $p['pvp_dropi'] - $costo - $cfg['flete'] - $cfg['cpa'];

			return [
				'pvp_kache'   => $p['pvp_dropi'],
				'margen_neto' => $margen,
				'markup'      => $p['pvp_dropi'] / $costo,
				'revisar'     => false,
			];
		}

		$margen_meta = self::required_margin( $p, $cfg );
		$margen_pvp_dropi = $p['pvp_dropi'] - $costo - $cfg['flete'] - $cfg['cpa'];

		// El precio de mercado ya deja el margen exigido: publicarlo competitivo.
		if ( $p['pvp_dropi'] > 1 && $margen_pvp_dropi >= $margen_meta ) {
			$pvp   = self::price_ending( $p['pvp_dropi'], $cfg );
			$margen = $pvp - $costo - $cfg['flete'] - $cfg['cpa'];

			return [
				'pvp_kache'   => $pvp,
				'margen_neto' => $margen,
				'markup'      => $pvp / $costo,
				'revisar'     => ( $pvp / $costo ) > $cfg['markup_max'],
			];
		}

		// Reprecio: piso de margen (redondeado hacia arriba) vs candidatos competitivos.
		$pvp_suelo = $costo + $cfg['flete'] + $cfg['cpa'] + $margen_meta;

		$competitivos = [ $p['pvp_dropi'], $costo * $cfg['markup'] ];
		if ( $cfg['min_pvp'] > 0 ) {
			$competitivos[] = $cfg['min_pvp'];
		}

		$pvp   = max( self::price_ending( max( $competitivos ), $cfg ), self::price_ending_up( $pvp_suelo, $cfg ) );
		$margen = $pvp - $costo - $cfg['flete'] - $cfg['cpa'];
		$markup = $pvp / $costo;

		return [
			'pvp_kache'   => $pvp,
			'margen_neto' => $margen,
			'markup'      => $markup,
			'revisar'     => $markup > $cfg['markup_max'],
		];
	}

	/**
	 * Margen neto mínimo exigible a un producto según el modo.
	 *
	 * portafolio + tier S de alta velocidad → min_margin_fast_s;
	 * resto → min_margin.
	 *
	 * @param array      $p Producto normalizado.
	 * @param array|null $cfg Configuración.
	 * @return float
	 */
	public static function required_margin( array $p, ?array $cfg = null ): float {
		$cfg = $cfg ?? self::config();

		if (
			'portafolio' === $cfg['mode']
			&& 'S' === $p['tier']
			&& $p['vendidas_dia'] >= $cfg['fast_s_min_daily']
		) {
			return $cfg['min_margin_fast_s'];
		}

		return $cfg['min_margin'];
	}

	/**
	 * Terminación psicológica *.900 hacia ABAJO: 68123 → 67900 (baja al múltiplo
	 * de 1000 y resta 100). Nunca por debajo de min_pvp.
	 *
	 * @param float $pvp Precio crudo.
	 * @param array|null $cfg Configuración.
	 * @return float
	 */
	public static function price_ending( float $pvp, ?array $cfg = null ): float {
		$cfg = $cfg ?? self::config();

		if ( $pvp < 1000 ) {
			return max( $pvp, $cfg['min_pvp'] );
		}

		$pvp = floor( $pvp / 1000 ) * 1000 - 100;

		return max( $pvp, $cfg['min_pvp'] );
	}

	/**
	 * Terminación psicológica *.900 hacia ARRIBA: 64000 → 64900 (sube al menor
	 * precio *.900 que no sea inferior al valor dado). Usada para el piso de
	 * margen: la terminación jamás puede reducir el margen garantizado.
	 *
	 * @param float      $pvp Precio crudo.
	 * @param array|null $cfg Configuración.
	 * @return float
	 */
	public static function price_ending_up( float $pvp, ?array $cfg = null ): float {
		$cfg = $cfg ?? self::config();

		if ( $pvp < 1000 ) {
			return max( $pvp, $cfg['min_pvp'] );
		}

		$pvp = (float) ( ceil( ( $pvp + 100 ) / 1000 ) * 1000 - 100 );

		return max( $pvp, $cfg['min_pvp'] );
	}

	/**
	 * Filtra una lista de productos y retorna aprobados, rechazados y revisión.
	 *
	 * @param array      $productos Lista cruda o normalizada.
	 * @param array|null $proveedores Mapa id → datos de proveedor.
	 * @param array|null $overrides Overrides de configuración.
	 * @return array{aprobados: array[], rechazados: array[], revision: array[]}
	 */
	public static function filter_candidates( array $productos, ?array $proveedores = null, ?array $overrides = null ): array {
		$resultado = [ 'aprobados' => [], 'rechazados' => [], 'revision' => [] ];
		$cfg       = self::config( $overrides );

		foreach ( $productos as $raw ) {
			$p        = self::normalize_product( $raw, $cfg );
			$prov     = $proveedores[ $p['proveedor_id'] ] ?? null;
			$veredicto = self::evaluate( $p, $prov, $cfg );

			$fila = [
				'producto'  => $p,
				'veredicto' => $veredicto,
			];

			if ( $veredicto['aprobado'] ) {
				$resultado['aprobados'][] = $fila;
			} elseif ( $veredicto['revisar'] ) {
				$resultado['revision'][] = $fila;
			} else {
				$resultado['rechazados'][] = $fila;
			}
		}

		return $resultado;
	}

	/**
	 * FEED-COMMISSION-AUDIT-2026-12-12: exige un catálogo real, no solo rankings
	 * parciales ni entradas sin identificador. Evita convertir fuentes incompletas
	 * en ausencias que despubliquen productos válidos.
	 *
	 * @throws \RuntimeException Si el catálogo está vacío o no tiene IDs útiles.
	 */
	public static function complete_feed_products( array $decoded ): array {
		$is_flat = isset( $decoded[0] ) && is_array( $decoded[0] );
		if ( ! $is_flat ) {
			$catalog = $decoded['productos'] ?? $decoded['products'] ?? null;
			if ( ! is_array( $catalog ) || $catalog === [] ) {
				throw new \RuntimeException( 'Feed sin catálogo: los rankings no reemplazan el catálogo completo.' );
			}
		}

		$products = self::merge_feed_products( $decoded );
		$valid    = [];
		foreach ( $products as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}
			$id = trim( (string) ( $product['id'] ?? $product['producto_id'] ?? '' ) );
			if ( '' !== $id ) {
				$valid[] = $product;
			}
		}
		if ( $valid === [] ) {
			throw new \RuntimeException( 'Feed sin identificadores de producto utilizables.' );
		}
		return $valid;
	}

	/**
	 * Fusiona las listas de productos de un feed DropAnalytics en una sola,
	 * deduplicada por ID.
	 *
	 * El feed trae `productos` (catálogo, sin tier) y `ranking_hoy` /
	 * `ranking_total` (con `tier` y `vendidas_dia`). Si solo se usa
	 * `productos`, la regla R4 rechaza todo por falta de tier. Las entradas
	 * de los rankings se fusionan encima de las del catálogo (mismo ID), de
	 * modo que aportan tier/velocidad sin perder el resto de campos.
	 *
	 * @param array $decoded Feed decodificado (ya sin envoltorio DASH_DATA).
	 * @return array Lista única de productos.
	 */
	public static function merge_feed_products( array $decoded ): array {
		$por_id = [];

		foreach ( [ 'productos', 'products', 'ranking_hoy', 'ranking_total' ] as $lista ) {
			if ( empty( $decoded[ $lista ] ) || ! is_array( $decoded[ $lista ] ) ) {
				continue;
			}

			foreach ( $decoded[ $lista ] as $p ) {
				if ( ! is_array( $p ) ) {
					continue;
				}

				$id = (string) ( $p['id'] ?? $p['producto_id'] ?? '' );
				if ( '' === $id ) {
					continue;
				}

				$por_id[ $id ] = isset( $por_id[ $id ] )
					? array_merge( $por_id[ $id ], $p )
					: $p;
			}
		}

		// Feed plano como lista directa [{...},{...}] sin claves conocidas.
		if ( empty( $por_id ) && isset( $decoded[0] ) && is_array( $decoded[0] ) ) {
			return array_values( array_filter( $decoded, 'is_array' ) );
		}

		return array_values( $por_id );
	}

	/**
	 * Calcula el tier de un producto a partir de la velocidad de venta y el
	 * margen bruto (misma semántica del informe: S = p85+ y margen ≥40%,
	 * A = p60+ y ≥30%, B = vende, C = sin ventas, D = sospechoso).
	 *
	 * @param float $velocidad   Unidades vendidas por día.
	 * @param float $margen_pct  Margen bruto sobre PVP en % (0–100).
	 * @param float $p85         Percentil 85 de velocidad del universo.
	 * @param float $p60         Percentil 60 de velocidad del universo.
	 * @return string Tier S|A|B|C|D.
	 */
	public static function compute_tier( float $velocidad, float $margen_pct, float $p85, float $p60 ): string {
		if ( $velocidad < 0 ) {
			return 'D';
		}
		if ( $velocidad <= 0 ) {
			return 'C';
		}
		if ( $velocidad >= $p85 && $margen_pct >= 40.0 ) {
			return 'S';
		}
		if ( $velocidad >= $p60 && $margen_pct >= 30.0 ) {
			return 'A';
		}
		return 'B';
	}

	/**
	 * Percentiles de una lista de velocidades (método de interpolación lineal).
	 *
	 * @param float[] $valores   Valores observados.
	 * @param float   $percentil Percentil (0–100).
	 * @return float
	 */
	public static function percentile( array $valores, float $percentil ): float {
		$valores = array_values( array_filter( $valores, 'is_numeric' ) );
		$n       = count( $valores );

		if ( 0 === $n ) {
			return 0.0;
		}

		sort( $valores );

		if ( 1 === $n ) {
			return (float) $valores[0];
		}

		$pos = ( $percentil / 100 ) * ( $n - 1 );
		$lo  = (int) floor( $pos );
		$hi  = (int) ceil( $pos );

		if ( $lo === $hi ) {
			return (float) $valores[ $lo ];
		}

		return (float) ( $valores[ $lo ] * ( $hi - $pos ) + $valores[ $hi ] * ( $pos - $lo ) );
	}

	/**
	 * ¿La imagen lleva la marca de Dropi y por tanto NO debe subirse a KACHE?
	 *
	 * Detecta la palabra "dropi" (insensible a mayúsculas) en:
	 *  - el nombre de archivo/ruta/query (material de Dropi re-subido por el
	 *    proveedor, p. ej. "banner-dropi.jpg");
	 *  - cualquier host distinto del bucket de almacenamiento S3 de Dropi
	 *    (dropi.s3.amazonaws.com), donde viven TODAS las fotos legítimas.
	 *
	 * @param string $url URL de la imagen.
	 * @return bool
	 */
	public static function is_dropi_branded_image( string $url ): bool {
		$url = strtolower( trim( $url ) );

		if ( '' === $url ) {
			return false;
		}

		$host = strtolower( (string) ( parse_url( $url, PHP_URL_HOST ) ?? '' ) );

		if ( '' !== $host && str_contains( $host, 'dropi' ) && ! str_ends_with( $host, '.s3.amazonaws.com' ) ) {
			return true;
		}

		$ruta = strtolower(
			(string) ( parse_url( $url, PHP_URL_PATH ) ?? '' ) . '?' . (string) ( parse_url( $url, PHP_URL_QUERY ) ?? '' )
		);

		return str_contains( $ruta, 'dropi' );
	}

	/**
	 * Normaliza una lista de imágenes a URLs absolutas válidas.
	 *
	 * @param mixed $imagenes Raw (string|array).
	 * @return string[] URLs.
	 */
	private static function normalize_images( $imagenes ): array {
		if ( is_string( $imagenes ) ) {
			$imagenes = [ $imagenes ];
		}

		if ( ! is_array( $imagenes ) ) {
			return [];
		}

		$urls = [];
		foreach ( $imagenes as $img ) {
			$url = '';
			if ( is_string( $img ) ) {
				$url = trim( $img );
			} elseif ( is_array( $img ) ) {
				$url = trim( (string) ( $img['url'] ?? $img['urlImage'] ?? $img['urlS3'] ?? $img['src'] ?? '' ) );
			}

			if ( '' === $url ) {
				continue;
			}

			// Acepta http(s) y rutas S3 de Dropi (colombia/user/...).
			$es_url = (bool) preg_match( '#^https?://#i', $url );
			$es_s3  = (bool) preg_match( '#^(colombia|mexico)/#i', $url );

			if ( $es_url ) {
				// Espacios en nombre de archivo rompen FILTER_VALIDATE_URL: escaparlos.
				$url = str_replace( ' ', '%20', $url );
				if ( self::looks_like_image( $url ) ) {
					$urls[] = $url;
				}
			} elseif ( $es_s3 ) {
				$urls[] = 'https://dropi.s3.amazonaws.com/' . ltrim( str_replace( ' ', '%20', $url ), '/' );
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * ¿La URL apunta a una imagen plausible?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function looks_like_image( string $url ): bool {
		if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}

		$path = strtolower( parse_url( $url, PHP_URL_PATH ) ?? '' );

		// Extensión explícita O querystring con tipo (CDNs comunes).
		if ( preg_match( '#\.(jpe?g|png|webp|gif|avif)(\?|$)#', $path ) ) {
			return true;
		}

		$qs = strtolower( parse_url( $url, PHP_URL_QUERY ) ?? '' );

		return (bool) preg_match( '#(format|fm|ext)=(jpe?g|png|webp|gif|avif)#', $qs );
	}

	/**
	 * Normaliza categorías Dropi a lista de strings.
	 *
	 * @param mixed $categorias Raw.
	 * @return string[]
	 */
	private static function normalize_categories( $categorias ): array {
		if ( is_string( $categorias ) ) {
			return array_values( array_filter( array_map( 'trim', explode( ';', $categorias ) ) ) );
		}

		if ( ! is_array( $categorias ) ) {
			return [];
		}

		$out = [];
		foreach ( $categorias as $cat ) {
			if ( is_string( $cat ) && '' !== trim( $cat ) ) {
				$out[] = trim( $cat );
			} elseif ( is_array( $cat ) ) {
				$nombre = trim( (string) ( $cat['name'] ?? $cat['nombre'] ?? '' ) );
				if ( '' !== $nombre ) {
					$out[] = $nombre;
				}
			}
		}

		return $out;
	}

	/**
	 * Parsea "S,A" → ['S','A'] y "1,2,3" → ['1','2','3'].
	 *
	 * @param string $raw Valor crudo.
	 * @return string[]
	 */
	private static function parse_id_list( string $raw ): array {
		$parts = array_filter( array_map( 'trim', explode( ',', $raw ) ) );

		return array_values( array_unique( $parts ) );
	}

	/**
	 * Parsea "S,A" → ['S','A'] con tiers válidos.
	 *
	 * @param string $raw Valor crudo.
	 * @return string[]
	 */
	private static function parse_tiers( string $raw ): array {
		$tiers = array_map(
			static fn( string $t ): string => strtoupper( trim( $t ) ),
			explode( ',', $raw )
		);

		return array_values( array_intersect( $tiers, self::TIERS ) );
	}
}
