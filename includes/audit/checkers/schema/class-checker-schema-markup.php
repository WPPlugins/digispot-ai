<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Schema Markup Checker
 *
 * Checks if page has schema.org structured data (JSON-LD).
 * Schema helps search engines understand content and enables rich snippets.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Schema_Markup extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'schema_markup';
		$this->name     = __( 'Schema Markup', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 7;
	}

	/**
	 * @return string
	 */
	public function pack() {
		return 'schema';
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'set_schema' );
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-schema-validator.php';

		// Authoritative source: parse ALL JSON-LD actually rendered on the page.
		// This sees schema output by ANY plugin — not just our own meta. Avoids
		// false "no schema" reports and the duplicate-schema advice that follows them.
		$html  = $this->get_rendered_page_html( $post_id );
		$nodes = Digispot_JsonLd_Extractor::from_html( $html );
		$types = Digispot_JsonLd_Extractor::types( $nodes );

		// Fallback signal when the page can't be fetched: our own configured schema.
		$has_own_schema = ! empty( $this->get_schema_markup( $post_id ) ) || ! empty( $this->get_site_level_schema() );

		$confidence = ( '' === $html ) ? 'low' : 'high';

		// No schema anywhere we can see.
		if ( empty( $nodes ) && ! $has_own_schema ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 40,
				'impact'         => 'high',
				'confidence'     => $confidence,
				'message'        => __( 'No structured data (schema.org) detected on this page', 'digispot-ai' ),
				'recommendation' => __( 'Add JSON-LD schema (e.g. Article, Product, LocalBusiness) so this page is eligible for rich results.', 'digispot-ai' ),
				'evidence'       => array( 'types_found' => 0, 'source' => $confidence === 'low' ? 'meta-only (page not fetched)' : 'rendered' ),
			) );
		}

		// Schema exists only in our config but couldn't be confirmed on the page.
		if ( empty( $nodes ) && $has_own_schema ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 70,
				'impact'         => 'medium',
				'confidence'     => 'low',
				'message'        => __( 'Schema is configured but the rendered page could not be checked', 'digispot-ai' ),
				'recommendation' => __( 'Verify the schema is output on the live page (Google Rich Results Test).', 'digispot-ai' ),
				'evidence'       => array( 'source' => 'configured-not-verified' ),
			) );
		}

		// Schema present on the page — require at least one recognizable @type.
		if ( empty( $types ) ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 60,
				'impact'         => 'medium',
				'confidence'     => 'high',
				'message'        => __( 'JSON-LD found but no recognizable @type', 'digispot-ai' ),
				'recommendation' => __( 'Add a schema.org @type (e.g. Article, Product, WebPage) so search engines can interpret the structured data.', 'digispot-ai' ),
				'evidence'       => array( 'types_found' => 0, 'nodes' => count( $nodes ), 'source' => 'rendered' ),
			) );
		}

		// Schema present with types — validate Rich Results required properties.
		$validation = Digispot_Schema_Validator::validate_all( $nodes );

		if ( $validation['valid'] || empty( $validation['rich_types'] ) ) {
			// Present with @type, and either complete or non-rich-eligible (still good to have).
			return $this->finding( array(
				'severity'       => 'success',
				'score'          => 100,
				'impact'         => 'high',
				'confidence'     => 'high',
				'message'        => sprintf( /* translators: %s: types */ __( 'Structured data present: %s', 'digispot-ai' ), implode( ', ', $types ) ),
				'recommendation' => '',
				'evidence'       => array(
					'types'      => implode( ', ', $types ),
					'rich_types' => implode( ', ', $validation['rich_types'] ),
					'source'     => 'rendered',
				),
			) );
		}

		// Present but missing required properties for Rich Results.
		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => 70,
			'impact'         => 'high',
			'confidence'     => 'high',
			'message'        => __( 'Schema present but missing properties required for rich results', 'digispot-ai' ),
			'recommendation' => sprintf( /* translators: %s: missing */ __( 'Add the missing properties so Google can show rich results: %s', 'digispot-ai' ), implode( ', ', array_slice( $validation['missing'], 0, 6 ) ) ),
			'evidence'       => array(
				'types'   => implode( ', ', $types ),
				'missing' => implode( ', ', $validation['missing'] ),
				'source'  => 'rendered',
			),
		) );
	}

	/**
	 * Get site-level schema markup
	 *
	 * @return string Site-level schema JSON-LD
	 */
	private function get_site_level_schema() {
		// Use the project's secure DB helper (validated table name, prepared
		// query) instead of raw interpolated SQL.
		$table_name = $GLOBALS['wpdb']->prefix . 'digispot_site_settings';

		if ( ! Digispot_Database_Helper::table_exists( $table_name ) ) {
			return '';
		}

		$result = Digispot_Database_Helper::safe_get_var(
			'SELECT site_level_schema FROM %i ORDER BY id DESC LIMIT 1',
			$table_name
		);

		return ( $result && ! is_wp_error( $result ) ) ? $result : '';
	}
}
