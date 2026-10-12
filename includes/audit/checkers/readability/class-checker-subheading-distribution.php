<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Subheading Distribution Checker (1.0.1)
 *
 * A wall of text over 300 words with no subheading (or a section that long
 * even between subheadings) is hard to scan. Uses
 * Digispot_Text_Analyzer::sections(). Part of the "readability trio" with
 * passive_voice/transition_words -- English-only, excluded elsewhere (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Subheading_Distribution extends Digispot_Checker_Base {

	const MAX_SECTION_WORDS = 300;

	public function __construct() {
		$this->id       = 'subheading_distribution';
		$this->name     = __( 'Subheading Distribution', 'digispot-ai' );
		$this->category = 'readability';
		$this->weight   = 3;
	}

	public function pack() {
		return 'readability';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';

		// Part of the readability trio (spec section 6): non-English sites
		// exclude all three with one shared note rather than a per-checker
		// message, so the site-wide list doesn't repeat itself.
		if ( ! Digispot_Text_Analyzer::is_english( (int) $post_id ) ) {
			return $this->not_applicable( __( 'Readability checks (passive voice, transitions, subheadings) are only available for English content', 'digispot-ai' ) );
		}

		$html = $this->main_html( $post_id );

		$sections = Digispot_Text_Analyzer::sections( $html );
		$total    = array_sum( wp_list_pluck( $sections, 'words' ) );

		if ( $total <= self::MAX_SECTION_WORDS ) {
			return $this->not_applicable( __( 'Content is short enough that subheading spacing is not a concern', 'digispot-ai' ) );
		}

		$long_sections = array_values( array_filter( $sections, static fn( $s ) => $s['words'] > self::MAX_SECTION_WORDS ) );
		$no_subheadings = 1 === count( $sections ) && '' === $sections[0]['heading'];

		if ( $no_subheadings ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 55,
				'message'        => sprintf( /* translators: %s: total */ __( '%s words with no subheadings at all', 'digispot-ai' ), $total ),
				'recommendation' => __( 'Break long content into sections with H2/H3 subheadings every 200-300 words so readers can scan it.', 'digispot-ai' ),
				'evidence'       => array( 'total_words' => $total, 'sections' => count( $sections ) ),
			) );
		}

		if ( ! empty( $long_sections ) ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 70,
				'message'        => sprintf( /* translators: %s: long sections */ __( '%s section(s) run longer than 300 words without a subheading', 'digispot-ai' ), count( $long_sections ) ),
				'recommendation' => __( 'Split long sections with an additional subheading so each covers one idea.', 'digispot-ai' ),
				'evidence'       => array( 'long_sections' => wp_list_pluck( $long_sections, 'heading' ) ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'Subheadings are well distributed', 'digispot-ai' ),
			'evidence' => array( 'sections' => count( $sections ) ),
		) );
	}
}
