<?php
/**
 * Opt-in Core Web Vitals collection from administrators' own browsers.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * When enabled, a small script measures LCP, CLS and INP while logged-in HealthWarden
 * administrators browse the front end. Visitors are never measured or tracked.
 */
final class Web_Vitals {

	/**
	 * Metric thresholds (good, poor) per web.dev guidance.
	 */
	public const THRESHOLDS = array(
		'lcp' => array( 2500, 4000 ),
		'cls' => array( 0.1, 0.25 ),
		'inp' => array( 200, 500 ),
	);

	/**
	 * Minimum samples before results are reported.
	 */
	public const MIN_SAMPLES = 5;

	/**
	 * Maximum stored samples (older ones are pruned daily after 30 days).
	 */
	public const MAX_SAMPLES = 5000;

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		if ( Settings::get( 'web_vitals' ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		}
	}

	/**
	 * Enqueue the collector for HealthWarden administrators only.
	 */
	public static function enqueue(): void {
		if ( ! is_user_logged_in() || ! Security::current_user_can() || is_admin() ) {
			return;
		}
		wp_enqueue_script( 'healthwarden-web-vitals', HEALTHWARDEN_URL . 'assets/js/web-vitals.js', array(), HEALTHWARDEN_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script(
			'healthwarden-web-vitals',
			'healthWardenVitals',
			array(
				'endpoint' => esc_url_raw( rest_url( 'healthwarden/v1/vitals' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Store one page-view sample.
	 *
	 * @param string             $path    Page path.
	 * @param array<string,float> $metrics lcp (ms), cls, inp (ms) – any may be missing.
	 * @return bool
	 */
	public static function record( string $path, array $metrics ): bool {
		$clean = array();
		$caps  = array(
			'lcp' => 60000,
			'cls' => 10,
			'inp' => 60000,
		);
		foreach ( $caps as $key => $max ) {
			if ( isset( $metrics[ $key ] ) && is_numeric( $metrics[ $key ] ) ) {
				$value = (float) $metrics[ $key ];
				if ( $value >= 0 && $value <= $max ) {
					$clean[ $key ] = round( $value, 'cls' === $key ? 4 : 0 );
				}
			}
		}
		if ( empty( $clean ) ) {
			return false;
		}
		$path = Security::redact_identifiers( Security::clean_url( '/' . ltrim( $path, '/' ) ) );
		if ( ! Logger::has_room( Logger::TYPE_VITALS, self::MAX_SAMPLES ) ) {
			return false;
		}
		Logger::count_inserted( Logger::TYPE_VITALS );
		return Logger::NOT_STORED !== Logger::hit(
			Logger::TYPE_VITALS,
			uniqid( '', true ),
			array(
				'url'     => mb_substr( $path, 0, 500 ),
				'context' => $clean,
			)
		);
	}

	/**
	 * 75th percentile per metric over recent samples.
	 *
	 * @param int $days Window.
	 * @return array<string,array{p75:float,samples:int,rating:string}>
	 */
	public static function summary( int $days = 30 ): array {
		$rows   = Logger::query(
			Logger::TYPE_VITALS,
			array(
				'since'    => Database::now( -DAY_IN_SECONDS * $days ),
				'per_page' => 500,
			)
		)['rows'];
		$values = array(
			'lcp' => array(),
			'cls' => array(),
			'inp' => array(),
		);
		foreach ( $rows as $row ) {
			$data = json_decode( (string) $row->context, true );
			foreach ( array_keys( $values ) as $metric ) {
				if ( isset( $data[ $metric ] ) && is_numeric( $data[ $metric ] ) ) {
					$values[ $metric ][] = (float) $data[ $metric ];
				}
			}
		}
		$out = array();
		foreach ( $values as $metric => $list ) {
			if ( count( $list ) < self::MIN_SAMPLES ) {
				continue;
			}
			sort( $list );
			$p75            = $list[ (int) ceil( 0.75 * count( $list ) ) - 1 ];
			$out[ $metric ] = array(
				'p75'     => $p75,
				'samples' => count( $list ),
				'rating'  => self::rate( $metric, $p75 ),
			);
		}
		return $out;
	}

	/**
	 * Rating for a value.
	 *
	 * @param string $metric Metric.
	 * @param float  $value  Value.
	 * @return string good|needs-improvement|poor
	 */
	public static function rate( string $metric, float $value ): string {
		list( $good, $poor ) = self::THRESHOLDS[ $metric ];
		if ( $value <= $good ) {
			return 'good';
		}
		return $value > $poor ? 'poor' : 'needs-improvement';
	}
}
