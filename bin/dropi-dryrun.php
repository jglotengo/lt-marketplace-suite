<?php
/**
 * LTMS Dropi — Dry-run local del motor de reglas sobre un feed DropAnalytics.
 *
 * Corre fuera de WordPress: solo necesita la clase de reglas (autónoma).
 * Útil para revisar el "diario de veredictos" sin tocar la tienda.
 *
 * Uso:
 *   php bin/dropi-dryrun.php --feed="C:/ruta/dashboard/data.js" [--mode=both] [--whitelist=205895,2498]
 *   php bin/dropi-dryrun.php --feed=... --out="docs/dropi/DIARIO-2026-11-11.md"
 *
 * @package    LTMS
 * @subpackage LTMS/bin
 * @version    1.0.0
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

$plugin_dir = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $plugin_dir . '/' );
}
require $plugin_dir . '/includes/business/class-ltms-business-dropi-rules.php';

$args = getopt( '', [ 'feed:', 'mode:', 'whitelist:', 'tiers:', 'out:' ] );

if ( empty( $args['feed'] ) ) {
	fwrite( STDERR, "Uso: php bin/dropi-dryrun.php --feed=<ruta|url> [--mode=portafolio|reprecio|estricto|both] [--whitelist=ids] [--out=archivo.md]\n" );
	exit( 1 );
}

$feed_path = (string) $args['feed'];
$raw       = ( preg_match( '#^https?://#i', $feed_path ) ? @file_get_contents( $feed_path ) : @file_get_contents( $feed_path ) );
if ( false === $raw ) {
	fwrite( STDERR, "No se pudo leer el feed: $feed_path\n" );
	exit( 1 );
}

$raw = trim( $raw, " \t\r\n\0\xEF\xBB\xBF" );
$inicio = strpos( $raw, '{' );
$fin    = strrpos( $raw, '}' );
if ( false !== $inicio && false !== $fin && $fin > $inicio ) {
	$raw = substr( $raw, $inicio, $fin - $inicio + 1 );
}
$feed = json_decode( $raw, true );
if ( ! is_array( $feed ) ) {
	fwrite( STDERR, "Feed no es JSON valido (ni DASH_DATA).\n" );
	exit( 1 );
}

$productos = [];
foreach ( [ 'productos', 'ranking_hoy', 'ranking_total' ] as $lista ) {
	foreach ( (array) ( $feed[ $lista ] ?? [] ) as $p ) {
		if ( isset( $p['id'] ) ) {
			$productos[ (string) $p['id'] ] = $p;
		}
	}
}

$proveedores = [];
foreach ( (array) ( $feed['proveedores'] ?? [] ) as $prov ) {
	$pid = (string) ( $prov['id'] ?? '' );
	if ( '' !== $pid ) {
		$proveedores[ $pid ] = $prov;
	}
}

$overrides = [];
$modo      = (string) ( $args['mode'] ?? 'both' );
if ( 'both' !== $modo && in_array( $modo, LTMS_Business_Dropi_Rules::MODES, true ) ) {
	$overrides['mode'] = $modo;
}
if ( ! empty( $args['whitelist'] ) ) {
	$overrides['supplier_whitelist'] = array_map( 'trim', explode( ',', (string) $args['whitelist'] ) );
}
if ( ! empty( $args['tiers'] ) ) {
	$overrides['allowed_tiers'] = array_map( 'strtoupper', array_map( 'trim', explode( ',', (string) $args['tiers'] ) ) );
}

$modos = isset( $overrides['mode'] ) ? [ $overrides['mode'] ] : LTMS_Business_Dropi_Rules::MODES;

$lineas = [];
$lineas[] = '# Diario dry-run Dropi → KACHE';
$lineas[] = '';
$lineas[] = '- Feed: `' . $feed_path . '`';
$lineas[] = '- Fecha del feed: ' . ( $feed['fecha'] ?? 's/d' ) . ' | Productos únicos: ' . count( $productos ) . ' | Proveedores: ' . count( $proveedores );
$lineas[] = '- Generado: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';
$lineas[] = '';

foreach ( $modos as $m ) {
	$cfg       = $overrides;
	$cfg['mode'] = $m;
	$r = LTMS_Business_Dropi_Rules::filter_candidates( array_values( $productos ), $proveedores, $cfg );

	$lineas[] = "## Modo `$m`";
	$lineas[] = '';
	$lineas[] = sprintf( '| Bucket | Cantidad |', );
	$lineas[] = '|---|---|';
	$lineas[] = sprintf( '| Aprobados | %d |', count( $r['aprobados'] ) );
	$lineas[] = sprintf( '| Rechazados | %d |', count( $r['rechazados'] ) );
	$lineas[] = sprintf( '| Revisión | %d |', count( $r['revision'] ) );
	$lineas[] = '';

	if ( $r['aprobados'] ) {
		$lineas[] = '### Publicables';
		$lineas[] = '';
		$lineas[] = '| Producto | Costo | PVP KACHE | Margen neto | Markup | Stock | Tier | Vend/día | Proveedor |';
		$lineas[] = '|---|---|---|---|---|---|---|---|---|';
		foreach ( $r['aprobados'] as $fila ) {
			$p = $fila['producto'];
			$v = $fila['veredicto'];
			$lineas[] = sprintf(
				'| %s | %.0f | %.0f | %.0f | %.1fx | %s | %s | %.0f | %s |',
				$p['nombre'],
				$p['costo'],
				$v['precio_kache'],
				$v['margen_neto'],
				$v['markup'],
				(string) ( $p['stock'] ?? 'n/d' ),
				$p['tier'],
				$p['vendidas_dia'],
				$p['proveedor_nombre']
			);
		}
		$lineas[] = '';
	}

	if ( $r['revision'] ) {
		$lineas[] = '### Revisión (buscar imagen limpia / precio a revisar)';
		$lineas[] = '';
		foreach ( $r['revision'] as $fila ) {
			$p = $fila['producto'];
			$v = $fila['veredicto'];
			$tag = ! empty( $v['buscar_imagen'] ) ? 'BUSCAR IMAGEN' : 'PRECIO';
			$lineas[] = sprintf( '- [%s] %s (ID %s): %s', $tag, $p['nombre'], $p['id'], implode( ' | ', $v['motivos'] ) );
		}
		$lineas[] = '';
	}

	$motivos = [];
	foreach ( $r['rechazados'] as $fila ) {
		foreach ( $fila['veredicto']['motivos'] as $motivo ) {
			$clave = preg_split( '/:/', $motivo, 2 )[0] . ': ' . preg_split( '/ \(| — |: /', preg_split( '/:/', $motivo, 2 )[1] ?? '', 2 )[0];
			$motivos[ $clave ] = ( $motivos[ $clave ] ?? 0 ) + 1;
		}
	}
	if ( $motivos ) {
		arsort( $motivos );
		$lineas[] = '### Motivos de rechazo (top)';
		$lineas[] = '';
		foreach ( array_slice( $motivos, 0, 10, true ) as $motivo => $n ) {
			$lineas[] = sprintf( '- %d × %s', $n, $motivo );
		}
		$lineas[] = '';
	}
}

$salida = implode( "\n", $lineas );
echo $salida;

if ( ! empty( $args['out'] ) ) {
	$destino = (string) $args['out'];
	$dir     = dirname( $destino );
	if ( is_dir( $dir ) || mkdir( $dir, 0777, true ) ) {
		file_put_contents( $destino, $salida );
		echo "\nGuardado en: $destino\n";
	} else {
		fwrite( STDERR, "No se pudo crear el directorio: $dir\n" );
		exit( 1 );
	}
}
