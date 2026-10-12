<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * FAQ Consistency Checker (1.0.1, AEO pack)
 *
 * A visible FAQ with no FAQPage schema is invisible to answer engines; a
 * FAQPage node with no visible Q&A is misleading (and risks a manual
 * schema-abuse penalty). One of the few AEO checks R4 allows above info.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Faq_Consistency extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'faq_consistency';
		$this->name     = __( 'FAQ Consistency', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'aeo';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';

		$html = $this->get_rendered_page_html( $post_id );
		$main = $this->main_html( $post_id );

		$headings       = $this->get_headings( $post_id );
		$heading_texts  = array_merge( ...array_values( $headings ) );
		$question_count = count( Digispot_Text_Analyzer::question_headings( $heading_texts ) );
		$details_count  = preg_match_all( '/<details\b/i', $main );
		$has_visible_faq = $question_count >= 3 || $details_count >= 3;

		$types        = Digispot_JsonLd_Extractor::types( Digispot_JsonLd_Extractor::from_html( $html ) );
		$has_faq_node = in_array( 'FAQPage', $types, true );

		if ( $has_visible_faq && ! $has_faq_node ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 55,
				'message'        => __( 'Visible FAQ content has no FAQPage schema', 'digispot-ai' ),
				'recommendation' => __( 'Add FAQPage schema matching the visible questions and answers so it can be lifted into a rich result or AI answer.', 'digispot-ai' ),
				'evidence'       => array( 'question_headings' => $question_count, 'details_blocks' => $details_count ),
				'fix'            => array( 'label' => __( 'Edit schema', 'digispot-ai' ), 'href' => '/seo-audit/' . $post_id ),
			) );
		}

		if ( $has_faq_node && ! $has_visible_faq ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 55,
				'message'        => __( 'FAQPage schema is present but no visible Q&A was found on the page', 'digispot-ai' ),
				'recommendation' => __( 'Make sure the questions and answers in the schema are also visible to visitors -- hidden-only FAQ content risks a manual schema penalty.', 'digispot-ai' ),
			) );
		}

		if ( ! $has_visible_faq && ! $has_faq_node ) {
			return $this->not_applicable( __( 'No FAQ content on this page', 'digispot-ai' ) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'Visible FAQ content matches FAQPage schema', 'digispot-ai' ),
		) );
	}
}
