<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Search Visibility Checker (1.0.1 site health)
 *
 * blog_public = 0 ("Discourage search engines from indexing this site")
 * silently zeroes every other SEO effort on the site. Undismissable,
 * one-click, reversible fix.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Search_Visibility extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'search_visibility';
		$this->name     = __( 'Search Engine Visibility', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 10;
	}

	public function pack() {
		return 'technical';
	}

	public function scope() {
		return 'site';
	}

	public function fix_ops() {
		return array( 'set_search_visibility' );
	}

	public function check( $post_id ) {
		$discouraged = '0' === (string) get_option( 'blog_public', '1' );

		if ( $discouraged ) {
			// A staging/dev copy is very often deliberately set to
			// discourage indexing -- that's correct there, not a site-health
			// emergency the way it is on the production site.
			$is_production = 'production' === wp_get_environment_type();

			return $this->finding( array(
				'severity'       => $is_production ? 'critical' : 'info',
				'score'          => $is_production ? 0 : 70,
				'impact'         => $is_production ? 'high' : 'low',
				'message'        => __( 'Search engines are discouraged from indexing this site', 'digispot-ai' ),
				'recommendation' => __( 'Turn on search engine visibility (Settings → Reading). While this is on, nothing on the site can rank.', 'digispot-ai' ),
				'evidence'       => array( 'blog_public' => 0, 'environment_type' => wp_get_environment_type() ),
				'fix'            => array(
					'label'  => __( 'Make this site visible to search engines', 'digispot-ai' ),
					'op'     => 'set_search_visibility',
					'params' => array( 'public' => true ),
				),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'Search engines can index this site', 'digispot-ai' ),
			'evidence' => array( 'blog_public' => 1 ),
		) );
	}
}
