<?php
/**
 * LTMS Dropi — Cron de Sincronización con KACHE
 *
 * 2 jobs WP-Cron:
 *   ltms_dropi_discover_products — 2 veces al día: evalúa candidatos y publica nuevos.
 *   ltms_dropi_sync_products     — cada 30 minutos: stock, precio y despublicado.
 *
 * Ambos: idempotentes, con try/catch y lock anti-solapamiento.
 *
 * @package    LTMS
 * @subpackage LTMS/includes/business
 * @version    1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class LTMS_Business_Dropi_Cron
 */
class LTMS_Business_Dropi_Cron {

	private static bool $initialized = false;

	/** Duración del lock anti-solapamiento (segundos). */
	private const LOCK_TTL = 15 * MINUTE_IN_SECONDS;

	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		add_filter( 'cron_schedules', [ self::class, 'add_schedules' ] ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval

		add_action( 'ltms_dropi_discover_products', [ self::class, 'discover' ] );
		add_action( 'ltms_dropi_sync_products', [ self::class, 'sync' ] );

		self::schedule_jobs();
	}

	/**
	 * Intervalo custom de 30 minutos.
	 *
	 * @param array $schedules Schedules existentes.
	 * @return array
	 */
	public static function add_schedules( array $schedules ): array {
		$schedules['ltms_dropi_30min'] = [
			'interval' => 30 * MINUTE_IN_SECONDS,
			'display'  => __( 'Cada 30 minutos (Dropi-KACHE)', 'ltms' ),
		];

		return $schedules;
	}

	private static function schedule_jobs(): void {
		if ( ! wp_next_scheduled( 'ltms_dropi_discover_products' ) ) {
			// Descubrimiento a las 06:00 y 18:00 UTC (aprox. 01:00 y 13:00 Colombia).
			$next = strtotime( 'today 06:00:00' );
			if ( $next < time() ) {
				$next = strtotime( 'today 18:00:00' );
			}
			if ( $next < time() ) {
				$next = time() + 300;
			}
			wp_schedule_event( $next, 'twicedaily', 'ltms_dropi_discover_products' );
		}

		if ( ! wp_next_scheduled( 'ltms_dropi_sync_products' ) ) {
			wp_schedule_event( time() + 600, 'ltms_dropi_30min', 'ltms_dropi_sync_products' );
		}
	}

	/**
	 * Job 1: descubrir y publicar nuevos productos que pasen las reglas duras.
	 *
	 * @return void
	 */
	public static function discover(): void {
		$lock = 'ltms_dropi_lock_discover';
		if ( ! \LTMS_Core_Cron_Manager::atomic_lock_acquire( $lock, self::LOCK_TTL ) ) {
			return;
		}

		try {
			LTMS_Business_Dropi_Sync::run_discovery();
		} catch ( \Throwable $e ) {
			error_log( 'LTMS Dropi Cron discover: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		} finally {
			\LTMS_Core_Cron_Manager::atomic_lock_release( $lock );
		}
	}

	/**
	 * Job 2: refrescar stock/precio/visibilidad de lo publicado.
	 *
	 * @return void
	 */
	public static function sync(): void {
		$lock = 'ltms_dropi_lock_sync';
		if ( ! \LTMS_Core_Cron_Manager::atomic_lock_acquire( $lock, self::LOCK_TTL ) ) {
			return;
		}

		try {
			LTMS_Business_Dropi_Sync::refresh_existing();
		} catch ( \Throwable $e ) {
			error_log( 'LTMS Dropi Cron sync: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		} finally {
			\LTMS_Core_Cron_Manager::atomic_lock_release( $lock );
		}
	}

	/**
	 * Limpieza al desactivar el plugin.
	 *
	 * @return void
	 */
	public static function unschedule_all(): void {
		$timestamp = wp_next_scheduled( 'ltms_dropi_discover_products' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'ltms_dropi_discover_products' );
		}

		$timestamp = wp_next_scheduled( 'ltms_dropi_sync_products' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'ltms_dropi_sync_products' );
		}

		$timestamp = wp_next_scheduled( 'ltms_kache_ai_enrich' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'ltms_kache_ai_enrich' );
		}
	}
}
