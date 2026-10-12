<?php
/**
 * Shared weighted-score math, used by both the page analyzer
 * (calculate_weighted_score()) and the site auditor so a page score and a
 * site-health score are computed the same way.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Audit_Scoring {

	/**
	 * Weighted average of a set of checker results, 0-100.
	 *
	 * @param array                     $results  Checker result arrays (checker_id, score, exclude_from_score?).
	 * @param Digispot_Checker_Base[]   $checkers id => checker instance, used to resolve each result's weight.
	 * @return int
	 */
	public static function weighted( array $results, array $checkers = array() ) {
		$total_weight = 0;
		$weighted_sum = 0;

		foreach ( $results as $result ) {
			// Tips / unscored findings (e.g. CWV with no API key) must not
			// inflate averages.
			if ( ! empty( $result['exclude_from_score'] ) ) {
				continue;
			}

			$checker_id = isset( $result['checker_id'] ) ? $result['checker_id'] : '';
			if ( isset( $checkers[ $checker_id ] ) && method_exists( $checkers[ $checker_id ], 'get_weight' ) ) {
				$weight = $checkers[ $checker_id ]->get_weight();
			} elseif ( isset( $result['weight'] ) ) {
				$weight = (int) $result['weight'];
			} else {
				$weight = 5;
			}

			$weighted_sum += $result['score'] * $weight;
			$total_weight += $weight;
		}

		if ( 0 === $total_weight ) {
			return 0;
		}

		return (int) round( $weighted_sum / $total_weight );
	}

	/**
	 * Pack-weighted overall score (1.0.1, B2 R2 / B3 §4.3): Σ(score×weight)/Σweight
	 * over every pack that actually produced a scored result this run — a
	 * disabled pack (absent from $pack_scores) or a pack whose weight is 0
	 * simply doesn't count, the same "absent category doesn't drag the
	 * average" rule calculate_scores() already applies to the legacy 4
	 * columns. Never mutates the legacy columns or grade bands — see
	 * Digispot_SEO_Analyzer::compute(), which calls this only when the
	 * digispot_audit_score_formula filter says 'packs' (the default).
	 *
	 * @param array<string,array{score:int,checks:int,issues:int}> $pack_scores From calculate_pack_scores().
	 * @param array<string,int>                                    $weights     pack id => manifest weight.
	 * @return int 0-100
	 */
	public static function overall_from_packs( array $pack_scores, array $weights ) {
		$weighted_sum = 0;
		$total_weight = 0;

		foreach ( $pack_scores as $pack => $data ) {
			if ( ! isset( $data['score'] ) || null === $data['score'] ) {
				continue;
			}
			// A pack whose every result is exclude_from_score (module off, all
			// tips) has nothing real to contribute -- counting its score
			// (usually 100 from a "not applicable" success stub) would inflate
			// the overall for a page that has no real signal in that pack.
			if ( isset( $data['scored'] ) && empty( $data['scored'] ) ) {
				continue;
			}
			$weight = isset( $weights[ $pack ] ) ? (int) $weights[ $pack ] : 0;
			if ( $weight <= 0 ) {
				continue;
			}
			$weighted_sum += $data['score'] * $weight;
			$total_weight += $weight;
		}

		if ( 0 === $total_weight ) {
			return 0;
		}

		return (int) round( $weighted_sum / $total_weight );
	}

	/**
	 * Grade band matching the analyzer/dashboard bands
	 * (>=80 excellent, 60-79 good, 40-59 needs_improvement, <40 poor).
	 *
	 * @param int $score
	 * @return string
	 */
	public static function grade( $score ) {
		if ( $score >= 80 ) {
			return 'excellent';
		} elseif ( $score >= 60 ) {
			return 'good';
		} elseif ( $score >= 40 ) {
			return 'needs_improvement';
		}
		return 'poor';
	}
}
