<?php
/**
 * Transparent health score.
 *
 * @package HealthWarden
 */

namespace HealthWarden;

defined( 'ABSPATH' ) || exit;

/**
 * score = 100 − Σ categories min( cap, Σ weight(issue) ), using active issues only.
 */
final class Health_Score {

	/**
	 * Points deducted per active issue of each severity.
	 *
	 * @return array<string,float>
	 */
	public static function weights(): array {
		/**
		 * Filters the health score weights per severity.
		 *
		 * @param array<string,float> $weights Severity => points.
		 */
		return (array) apply_filters(
			'healthwarden_severity_weights',
			array(
				'critical' => 25,
				'high'     => 10,
				'medium'   => 3,
				'low'      => 1,
				'info'     => 0,
			)
		);
	}

	/**
	 * Maximum deduction for a single category.
	 *
	 * @return float
	 */
	public static function category_cap(): float {
		/**
		 * Filters the maximum points a single category can deduct.
		 *
		 * @param float $cap Default 30.
		 */
		return (float) apply_filters( 'healthwarden_category_cap', 30 );
	}

	/**
	 * Calculate the score with a full breakdown.
	 *
	 * @param array<string,array<string,int>>|null $by_category Active issues by scanner and severity (null = load).
	 * @return array{score:int,deductions:array<string,array<string,mixed>>,weights:array<string,float>,cap:float,grade:string}
	 */
	public static function calculate( ?array $by_category = null ): array {
		$by_category = $by_category ?? Issues::active_by_category();
		$weights     = self::weights();
		$cap         = self::category_cap();
		$labels      = Issues::category_labels();
		$total       = 0.0;
		$deductions  = array();

		foreach ( $by_category as $category => $severities ) {
			$raw = 0.0;
			foreach ( $severities as $severity => $count ) {
				$raw += (float) ( $weights[ $severity ] ?? 0 ) * (int) $count;
			}
			$applied                   = min( $cap, $raw );
			$total                    += $applied;
			$deductions[ $category ] = array(
				'label'    => $labels[ $category ] ?? $category,
				'counts'   => $severities,
				'raw'      => round( $raw, 1 ),
				'applied'  => round( $applied, 1 ),
				'capped'   => $raw > $cap,
			);
		}
		uasort( $deductions, static fn( $a, $b ) => $b['applied'] <=> $a['applied'] );

		$score = (int) max( 0, min( 100, round( 100 - $total ) ) );
		return array(
			'score'      => $score,
			'deductions' => $deductions,
			'weights'    => $weights,
			'cap'        => $cap,
			'grade'      => self::grade( $score ),
		);
	}

	/**
	 * Grade bucket for a score.
	 *
	 * @param int $score Score.
	 * @return string good|fair|poor
	 */
	public static function grade( int $score ): string {
		if ( $score >= 90 ) {
			return 'good';
		}
		return $score >= 70 ? 'fair' : 'poor';
	}
}
