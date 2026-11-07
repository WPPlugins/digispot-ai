<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Organization Schema Checker (1.0.1 site health)
 *
 * The homepage should emit an Organization (or LocalBusiness subtype) node
 * with a name, a logo/image, and at least one sameAs profile link, plus a
 * WebSite node — the entity graph search engines and AI answer engines use
 * to recognize "who is behind this site".
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Organization_Schema extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'organization_schema';
		$this->name     = __( 'Organization Schema', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 5;
	}

	public function pack() {
		return 'schema';
	}

	public function scope() {
		return 'site';
	}

	public function cost() {
		return 'network';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-site-probe.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-page-role.php';

		$home = Digispot_Site_Probe::home();
		if ( 0 === (int) $home['status'] || '' === $home['html'] ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'confidence'         => 'low',
				'message'            => __( 'Couldn\'t check homepage schema (fetch failed)', 'digispot-ai' ),
			) );
		}

		$nodes        = Digispot_JsonLd_Extractor::from_html( $home['html'] );
		$local_types  = Digispot_Page_Role::local_business_types();
		$org_node     = null;
		$website_node = null;

		foreach ( $nodes as $node ) {
			$types = (array) ( $node['@type'] ?? array() );
			if ( ! $org_node && ( in_array( 'Organization', $types, true ) || array_intersect( $types, $local_types ) ) ) {
				$org_node = $node;
			}
			if ( ! $website_node && in_array( 'WebSite', $types, true ) ) {
				$website_node = $node;
			}
		}

		$missing = array();
		if ( ! $org_node ) {
			$missing[] = __( 'no Organization/LocalBusiness node found', 'digispot-ai' );
		} else {
			if ( empty( $org_node['name'] ) ) {
				$missing[] = 'Organization.name';
			}
			if ( empty( $org_node['logo'] ) && empty( $org_node['image'] ) ) {
				$missing[] = 'Organization.logo';
			}
			if ( empty( $org_node['sameAs'] ) ) {
				$missing[] = 'Organization.sameAs';
			}
		}
		if ( ! $website_node ) {
			$missing[] = __( 'no WebSite node found', 'digispot-ai' );
		}

		if ( empty( $missing ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Organization and WebSite schema are present on the homepage', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => max( 30, 90 - ( 15 * count( $missing ) ) ),
			'message'        => sprintf( /* translators: %s: missing */ __( 'Homepage schema is incomplete: %s', 'digispot-ai' ), implode( ', ', $missing ) ),
			'recommendation' => __( 'Add your business name, logo, and social profile links (sameAs) to the site-level schema so search engines and AI answers recognize your brand.', 'digispot-ai' ),
			'evidence'       => array( 'missing' => $missing ),
			'fix'            => array( 'label' => __( 'Edit site schema', 'digispot-ai' ), 'href' => '/appearance/schema' ),
		) );
	}
}
