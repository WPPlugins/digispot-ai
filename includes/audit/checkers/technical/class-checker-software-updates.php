<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Software Updates Checker (1.0.1 site health)
 *
 * Outdated core/plugins/themes are a security and stability risk that
 * indirectly affects SEO (a hacked or broken site gets deindexed). Reports
 * COUNTS ONLY, never which plugins/themes — the admin mailbox and this
 * report are not the place to broadcast a site's exact vulnerable-version
 * fingerprint (owner ruling, spec §9).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Software_Updates extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'software_updates';
		$this->name     = __( 'Software Updates', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 4;
	}

	public function pack() {
		return 'technical';
	}

	public function scope() {
		return 'site';
	}

	public function check( $post_id ) {
		if ( ! function_exists( 'get_plugin_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = get_site_transient( 'update_plugins' );
		$themes  = get_site_transient( 'update_themes' );
		$core    = get_site_transient( 'update_core' );

		$plugin_count = ! empty( $plugins->response ) ? count( $plugins->response ) : 0;
		$theme_count  = ! empty( $themes->response ) ? count( $themes->response ) : 0;
		$core_needs_update = false;
		if ( ! empty( $core->updates ) ) {
			foreach ( $core->updates as $update ) {
				if ( isset( $update->response ) && 'latest' !== $update->response ) {
					$core_needs_update = true;
					break;
				}
			}
		}

		$total = $plugin_count + $theme_count + ( $core_needs_update ? 1 : 0 );

		if ( 0 === $total ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'WordPress core, plugins and themes are up to date', 'digispot-ai' ),
			) );
		}

		$parts = array();
		if ( $plugin_count ) {
			$parts[] = sprintf( /* translators: %s: plugin count */ __( '%s plugin update(s)', 'digispot-ai' ), $plugin_count );
		}
		if ( $theme_count ) {
			$parts[] = sprintf( /* translators: %s: theme count */ __( '%s theme update(s)', 'digispot-ai' ), $theme_count );
		}
		if ( $core_needs_update ) {
			$parts[] = __( 'a WordPress core update', 'digispot-ai' );
		}

		return $this->finding( array(
			'severity'       => $core_needs_update ? 'warning' : 'info',
			'score'          => $core_needs_update ? 50 : 75,
			'message'        => sprintf( /* translators: %s: parts */ __( 'Updates available: %s', 'digispot-ai' ), implode( ', ', $parts ) ),
			'recommendation' => __( 'Keep WordPress, plugins and themes updated — outdated software is a common cause of a hacked or broken site being deindexed.', 'digispot-ai' ),
			'evidence'       => array( 'plugin_updates' => $plugin_count, 'theme_updates' => $theme_count, 'core_update' => $core_needs_update ),
			'fix'            => array( 'label' => __( 'Open Updates', 'digispot-ai' ), 'href' => admin_url( 'update-core.php' ) ),
		) );
	}
}
