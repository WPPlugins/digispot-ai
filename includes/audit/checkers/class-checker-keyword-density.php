<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Keyword Density Checker
 *
 * Soft recommendation for focus keyword density (~0.5%–1.5%).
 * Keyword stuffing above ~2.5% is a warning; other misses are info only.
 * Google has no density ranking rule — never present as a hard SEO error.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Keyword_Density extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'keyword_density';
		$this->name     = 'Keyword Density';
		$this->category = 'content';
		$this->weight   = 6;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$focus_keyword = $this->get_focus_keyword( $post_id );

		if ( empty( $focus_keyword ) ) {
			// Soft-pass: Focus Keyword owns "no keyword set" (one clear warning).
			return $this->build_result(
				100,
				'success',
				'Set a focus keyword to check density',
				'',
				array(
					'has_keyword' => false,
					'density'     => 0,
					'occurrences' => 0,
					'word_count'  => 0,
					'skipped'     => true,
				)
			);
		}

		$content    = $this->get_post_content( $post_id );
		$density    = $this->calculate_keyword_density( $focus_keyword, $content );

		require_once dirname( __DIR__ ) . '/lib/class-keyword-matcher.php';
		$occurrences = Digispot_Keyword_Matcher::count( $focus_keyword, $content );
		// Same word_count source as density denominator.
		$word_count  = Digispot_Keyword_Matcher::word_count( $content );

		$optimal_min = 0.5;
		$optimal_max = 1.5;
		$stuff_max   = 2.5;

		$score          = 100;
		$severity       = 'success';
		$message        = '';
		$recommendation = '';

		if ( 0.0 === (float) $density || 0 === (int) $occurrences ) {
			$score          = 95;
			$severity       = 'info';
			$message        = 'Keyword density not assessed yet (keyword not in content)';
			$recommendation = 'Add the focus keyword to the content first. Density guidance (~0.5%–1.5%) applies only after it appears at least once.';
		} elseif ( $density > $stuff_max ) {
			$score          = 50;
			$severity       = 'warning';
			$message        = "Keyword density may be too high ({$density}%)";
			$recommendation = "Consider reducing repetition so the keyword reads naturally. A rough guide is around {$optimal_min}%–{$optimal_max}%.";
		} elseif ( $density < $optimal_min ) {
			$score          = 70;
			$severity       = 'info';
			$message        = "Keyword density is low ({$density}%)";
			$recommendation = "Consider using the focus keyword a bit more naturally. A rough guide is around {$optimal_min}%–{$optimal_max}% — there is no Google density target.";
		} elseif ( $density > $optimal_max ) {
			$score          = 70;
			$severity       = 'info';
			$message        = "Keyword density is above the usual guide ({$density}%)";
			$recommendation = "Consider whether the keyword still reads naturally. A rough guide is around {$optimal_min}%–{$optimal_max}%.";
		} else {
			$score    = 100;
			$severity = 'success';
			$message  = "Keyword density looks natural ({$density}%)";
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'has_keyword' => true,
				'keyword'     => $focus_keyword,
				'density'     => $density,
				'occurrences' => $occurrences,
				'word_count'  => $word_count,
				'optimal_min' => $optimal_min,
				'optimal_max' => $optimal_max,
			)
		);
	}
}
