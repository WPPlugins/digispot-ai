<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Schema Conflicts Checker (1.0.1)
 *
 * Two or more nodes of the same site-identity type (Organization,
 * LocalBusiness, Product, Article, WebSite, BreadcrumbList) with different
 * @id/name on the same page usually means Digispot and another plugin (or
 * a theme) are both emitting schema — confusing, sometimes contradictory,
 * signals to search engines.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Schema_Conflicts extends Digispot_Checker_Base {

	const WATCHED_TYPES = array( 'Organization', 'LocalBusiness', 'Product', 'Article', 'WebSite', 'BreadcrumbList' );

	public function __construct() {
		$this->id       = 'schema_conflicts';
		$this->name     = __( 'Schema Conflicts', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'schema';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';

		$nodes = Digispot_JsonLd_Extractor::from_html( $this->get_rendered_page_html( $post_id ) );
		if ( empty( $nodes ) ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'message'            => __( 'No schema present to check for conflicts', 'digispot-ai' ),
			) );
		}

		$by_type = array();
		foreach ( $nodes as $node ) {
			foreach ( (array) ( $node['@type'] ?? array() ) as $type ) {
				if ( ! in_array( $type, self::WATCHED_TYPES, true ) ) {
					continue;
				}
				$name = $node['name'] ?? '';
				$by_type[ $type ][] = array(
					'id'   => (string) ( $node['@id'] ?? '' ),
					// Some JSON-LD emits `name` as an array (multi-language
					// value objects, or a list) -- never implode that
					// straight into a string concatenation below.
					'name' => is_scalar( $name ) ? (string) $name : wp_json_encode( $name ),
				);
			}
		}

		$conflicts = array();
		foreach ( $by_type as $type => $entries ) {
			if ( count( $entries ) < 2 ) {
				continue;
			}
			$signatures = array_unique( array_map( static fn( $e ) => $e['id'] . '|' . $e['name'], $entries ) );
			if ( count( $signatures ) > 1 ) {
				$conflicts[] = array( 'type' => $type, 'count' => count( $entries ) );
			}
		}

		if ( empty( $conflicts ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'No conflicting schema nodes found', 'digispot-ai' ),
			) );
		}

		$types = wp_list_pluck( $conflicts, 'type' );
		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => 55,
			'message'        => sprintf( /* translators: %s: types */ __( 'Conflicting schema found: %s', 'digispot-ai' ), implode( ', ', $types ) ),
			'recommendation' => __( 'Another plugin or the theme may also be emitting schema for this page — keep only one source per type to avoid contradictory signals.', 'digispot-ai' ),
			'evidence'       => array( 'conflicts' => $conflicts ),
		) );
	}
}
