<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Author & Date Visible Checker (1.0.1, AEO pack)
 *
 * A visible byline and last-updated date are entity/freshness signals an
 * answer engine can cite with confidence. Posts only; info-only (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Author_Date_Visible extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'author_date_visible';
		$this->name     = __( 'Author & Date Visible', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 1;
	}

	public function pack() {
		return 'aeo';
	}

	public function applies_to( $post_id ) {
		return 'post' === $this->source( $post_id )->post_type();
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';

		$html = $this->get_rendered_page_html( $post_id );
		$main = $this->extract_main_region( $html );

		$nodes = Digispot_JsonLd_Extractor::from_html( $html );
		$has_schema_author = false;
		$has_schema_date   = false;
		foreach ( $nodes as $node ) {
			$types = (array) ( $node['@type'] ?? array() );
			if ( array_intersect( $types, array( 'Article', 'BlogPosting', 'NewsArticle' ) ) ) {
				if ( ! empty( $node['author']['name'] ?? '' ) ) {
					$has_schema_author = true;
				}
				if ( ! empty( $node['dateModified'] ?? '' ) ) {
					$has_schema_date = true;
				}
			}
		}

		$has_byline = $has_schema_author
			|| (bool) preg_match( '/rel=["\']author["\']/i', $main )
			|| (bool) preg_match( '/class=["\'][^"\']*(author|byline)[^"\']*["\']/i', $main );

		$has_date = $has_schema_date
			|| (bool) preg_match( '/<time\b[^>]*datetime=/i', $main )
			|| (bool) preg_match( '/class=["\'][^"\']*(updated|modified)[^"\']*["\']/i', $main );

		if ( $has_byline && $has_date ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Author and last-updated date are both visible', 'digispot-ai' ),
			) );
		}

		$missing = array();
		if ( ! $has_byline ) {
			$missing[] = __( 'author byline', 'digispot-ai' );
		}
		if ( ! $has_date ) {
			$missing[] = __( 'last-updated date', 'digispot-ai' );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 70,
			'message'        => sprintf( /* translators: %s: missing */ __( 'Missing: %s', 'digispot-ai' ), implode( ', ', $missing ) ),
			'recommendation' => __( 'Show the author and last-updated date on the page -- both help an answer engine trust and cite this content.', 'digispot-ai' ),
			'evidence'       => array( 'has_byline' => $has_byline, 'has_date' => $has_date ),
		) );
	}
}
