<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Entity Clarity Checker (1.0.1, GEO pack)
 *
 * A clearly identified Person (author) and Organization (with sameAs
 * profile links) let an AI answer engine resolve "who published this".
 * Info-only (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Entity_Clarity extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'entity_clarity';
		$this->name     = __( 'Entity Clarity', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 1;
	}

	public function pack() {
		return 'geo';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';

		$nodes = Digispot_JsonLd_Extractor::from_html( $this->get_rendered_page_html( $post_id ) );

		$has_person = false;
		$has_org    = false;
		foreach ( $nodes as $node ) {
			$types = (array) ( $node['@type'] ?? array() );
			if ( array_intersect( $types, array( 'Article', 'BlogPosting', 'NewsArticle' ) ) ) {
				$author = $node['author'] ?? array();
				if ( is_array( $author ) && ! empty( $author['name'] ) && ! empty( $author['@type'] ) && 'Person' === $author['@type'] ) {
					$has_person = true;
				}
			}
			if ( array_intersect( $types, array( 'Organization', 'LocalBusiness' ) ) && ! empty( $node['sameAs'] ) ) {
				$has_org = true;
			}
		}

		if ( $has_person && $has_org ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Author and organization are both clearly identified in schema', 'digispot-ai' ),
			) );
		}
		if ( $has_person || $has_org ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 80,
				'message'        => $has_person ? __( 'Organization entity is not clearly identified (missing sameAs)', 'digispot-ai' ) : __( 'Author is not identified as a Person with a name', 'digispot-ai' ),
				'recommendation' => __( 'Add a Person author and an Organization with sameAs profile links so AI answer engines can resolve who published this.', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 60,
			'message'        => __( 'No clear author or organization entity found in schema', 'digispot-ai' ),
			'recommendation' => __( 'Add Person author schema and Organization schema with sameAs profile links.', 'digispot-ai' ),
			'fix'            => array( 'label' => __( 'Edit site schema', 'digispot-ai' ), 'href' => '/appearance/schema' ),
		) );
	}
}
