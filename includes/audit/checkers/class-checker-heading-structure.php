<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Heading Structure Checker
 *
 * Checks if headings follow proper hierarchy (H1 > H2 > H3)
 * and if subheadings are used effectively.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Heading_Structure extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'heading_structure';
		$this->name     = 'Heading Structure';
		$this->category = 'content';
		$this->weight   = 7;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$headings = $this->get_headings( $post_id );
		$content  = $this->get_post_content( $post_id );
		$word_count = $this->word_count( $content );

		$h2_count = count( $headings['h2'] );
		$h3_count = count( $headings['h3'] );
		$h4_count = count( $headings['h4'] );
		$total_headings = $h2_count + $h3_count + $h4_count;

		$score          = 100;
		$severity       = 'success';
		$message        = 'Heading structure is good';
		$recommendation = '';
		$issues         = array();

		// Flattened penalties — info-only guidance should not look like a hard failure.
		if ( $word_count > 300 ) {
			if ( $h2_count === 0 ) {
				$score  -= 15;
				$issues[] = 'no H2 subheadings';
			} elseif ( $word_count > 1000 && $h2_count < 3 ) {
				$score  -= 10;
				$issues[] = 'too few H2 subheadings for long content';
			}
		}

		if ( $h3_count > 0 && $h2_count === 0 ) {
			$score  -= 10;
			$issues[] = 'H3 tags without H2 parent';
		}

		if ( $h4_count > 0 && $h3_count === 0 ) {
			$score  -= 10;
			$issues[] = 'H4 tags without H3 parent';
		}

		require_once dirname( __DIR__ ) . '/lib/class-heading-tree.php';
		$ordered = Digispot_Heading_Tree::from_html(
			$this->extract_main_region( $this->get_rendered_page_html( $post_id ) )
		);
		$hierarchy = Digispot_Heading_Tree::analyze( $ordered );
		$skipped   = $hierarchy['skipped'];
		if ( ! empty( $skipped ) ) {
			$score -= 10;
			$first  = $skipped[0];
			$issues[] = "skipped heading level (H{$first['from']} → H{$first['to']})";
		}
		if ( $hierarchy['empties'] > 0 ) {
			$score -= 5;
			$issues[] = "{$hierarchy['empties']} empty heading(s)";
		}

		if ( $word_count > 0 ) {
			$heading_ratio = ( $total_headings / $word_count ) * 100;
			if ( $heading_ratio > 10 ) {
				$score  -= 5;
				$issues[] = 'too many headings';
			}
		}

		// Determine severity — hierarchy guidance is informational only.
		if ( $score >= 90 ) {
			$severity = 'success';
			$message  = 'Heading structure is well organized';
		} else {
			$severity       = 'info';
			$message        = 'Heading structure could be improved';
			$recommendation = 'Suggestions: ' . implode( ', ', $issues ) . '. A clear outline (H1 → H2 → H3) helps readers; it is not a hard ranking rule.';
		}

		return $this->finding( array(
			'severity'       => $severity,
			'score'          => $score,
			'impact'         => 'medium',
			'message'        => $message,
			'recommendation' => $recommendation,
			'evidence'       => array(
				'h2'         => $h2_count,
				'h3'         => $h3_count,
				'order_ok'   => $hierarchy['order_ok'] ? 'yes' : 'no',
				'skipped'    => empty( $skipped ) ? 'none' : "H{$skipped[0]['from']}→H{$skipped[0]['to']}",
				'word_count' => $word_count,
			),
			'data'           => array(
				'h2_count'       => $h2_count,
				'h3_count'       => $h3_count,
				'h4_count'       => $h4_count,
				'total_headings' => $total_headings,
				'skipped_levels' => $skipped,
				'issues'         => $issues,
			),
		) );
	}
}
