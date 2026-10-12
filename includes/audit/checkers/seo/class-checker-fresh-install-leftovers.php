<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Fresh Install Leftovers Checker (1.0.1 site health)
 *
 * The default tagline, the "Hello world!" sample post, and the "Sample
 * Page" left published are the classic signs a site was never finished.
 * Deep links to the exact edit screen for each leftover found.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Fresh_Install_Leftovers extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'fresh_install_leftovers';
		$this->name     = __( 'Fresh Install Leftovers', 'digispot-ai' );
		$this->category = 'seo';
		$this->weight   = 3;
	}

	public function pack() {
		return 'seo';
	}

	public function scope() {
		return 'site';
	}

	public function check( $post_id ) {
		$leftovers = array();

		$tagline = get_bloginfo( 'description' );
		if ( '' === trim( (string) $tagline ) || in_array( $tagline, array( 'Just another WordPress site', __( 'Just another WordPress site' ) ), true ) /* phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's own default tagline, translated on localized installs. */ ) {
			$leftovers[] = array(
				'item' => __( 'Default tagline still set', 'digispot-ai' ),
				'href' => admin_url( 'options-general.php' ),
			);
		}

		$hello_world = get_page_by_path( 'hello-world', OBJECT, 'post' );
		if ( $hello_world && 'publish' === $hello_world->post_status ) {
			$leftovers[] = array(
				'item' => __( '"Hello world!" sample post is still published', 'digispot-ai' ),
				'href' => get_edit_post_link( $hello_world->ID, '' ),
			);
		}

		$sample_page = get_page_by_path( 'sample-page' );
		if ( $sample_page && 'publish' === $sample_page->post_status ) {
			$leftovers[] = array(
				'item' => __( '"Sample Page" is still published', 'digispot-ai' ),
				'href' => get_edit_post_link( $sample_page->ID, '' ),
			);
		}

		if ( empty( $leftovers ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'No fresh-install leftovers found', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 80,
			'message'        => sprintf( /* translators: %s: leftovers */ __( '%s fresh-install item(s) still present', 'digispot-ai' ), count( $leftovers ) ),
			'recommendation' => __( 'Update the tagline and remove or unpublish the sample content — these are a common giveaway that a site is unfinished.', 'digispot-ai' ),
			'evidence'       => array( 'leftovers' => wp_list_pluck( $leftovers, 'item' ) ),
			'fix'            => array( 'label' => __( 'Review leftovers', 'digispot-ai' ), 'href' => $leftovers[0]['href'] ),
		) );
	}
}
