<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Schema Fit Checker (1.0.1)
 *
 * Whether the schema on this page matches the page's actual role (Article
 * on a post, Product on a product, LocalBusiness on a location page,
 * FAQPage on a Q&A page, WebSite+Organization/LocalBusiness on the front
 * page) — a check no local competitor makes, since it needs page-role
 * detection, not just "is there schema at all".
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Schema_Fit extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'schema_fit';
		$this->name     = __( 'Schema Fit', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 5;
	}

	public function pack() {
		return 'schema';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-page-role.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';

		$source = $this->source( $post_id );
		$role   = Digispot_Page_Role::for_source( $source );
		$types  = Digispot_JsonLd_Extractor::types( Digispot_JsonLd_Extractor::from_html( $source->rendered_html() ) );

		$expected_by_role = array(
			'post'     => array( 'Article', 'BlogPosting', 'NewsArticle' ),
			'product'  => array( 'Product' ),
			'location' => array_merge( array( 'LocalBusiness' ), Digispot_Page_Role::local_business_types() ),
			'faq'      => array( 'FAQPage' ),
			'front'    => array( 'WebSite', 'Organization' ),
		);

		if ( ! isset( $expected_by_role[ $role ] ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'message'            => __( 'Any schema type is acceptable for this page', 'digispot-ai' ),
				'evidence'           => array( 'role' => $role, 'types' => $types ),
			) );
		}

		$expected = $expected_by_role[ $role ];
		$matches  = array_intersect( $types, $expected );

		if ( ! empty( $matches ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => sprintf( /* translators: %s: matches */ __( 'Schema matches this page (%s)', 'digispot-ai' ), implode( ', ', $matches ) ),
				'evidence' => array( 'role' => $role, 'types' => $types ),
			) );
		}

		// FAQ role is heuristically detected (>=3 question headings), not a
		// declared page type -- a false-positive "FAQ page" must never read
		// as a hard warning the way a genuinely wrong Product/Article type
		// does.
		$is_faq = 'faq' === $role;

		return $this->finding( array(
			'severity'       => $is_faq ? 'info' : 'warning',
			'score'          => $is_faq ? 70 : 50,
			'message'        => sprintf( /* translators: 1: expected, 2: types */ __( 'Expected %1$s schema for this page, found: %2$s', 'digispot-ai' ), implode( __( ' or ', 'digispot-ai' ), $expected ), ( empty( $types ) ? __( 'none', 'digispot-ai' ) : implode( ', ', $types ) ) ),
			'recommendation' => sprintf( /* translators: %s: expected */ __( 'Add the %s schema type that matches this page.', 'digispot-ai' ), $expected[0] ),
			'evidence'       => array( 'role' => $role, 'expected' => $expected, 'found' => $types ),
			'fix'            => array( 'label' => __( 'Edit schema', 'digispot-ai' ), 'href' => '/seo-audit/' . $post_id ),
		) );
	}
}
