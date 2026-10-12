<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Indexability Checker (1.0.1)
 *
 * Catches three self-contradicting configurations no local competitor
 * checks in one place:
 *  - This page is noindex, but is still listed in the sitemap.
 *  - This page's canonical points at ANOTHER same-site URL that is itself
 *    noindexed, redirected, or 404 (the classic "canonical to a dead end").
 *  - This page is noindex and canonicals elsewhere (informational: usually
 *    intentional, e.g. a filtered/duplicate view).
 *
 * The canonical-target probe (redirect/404) only runs on a stored audit —
 * a preview reports confidence medium instead of an HTTP call (R9).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Indexability extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'indexability';
		$this->name     = __( 'Indexability Conflicts', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 8;
	}

	public function pack() {
		return 'seo';
	}

	public function fix_ops() {
		return array( 'set_robots', 'set_canonical' );
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-site-probe.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';

		$source     = $this->source( $post_id );
		$is_preview = $source->is_preview();

		$robots    = (string) $source->meta( '_digispot_meta_robots' );
		$is_noindex = false !== stripos( $robots, 'noindex' );

		$permalink = untrailingslashit( (string) $this->get_permalink( $post_id ) );

		// -- noindex + still in the sitemap --
		if ( $is_noindex ) {
			$sitemap = $is_preview ? Digispot_Site_Probe::cached_only( 'sitemap' ) : Digispot_Site_Probe::sitemap();
			$urls    = is_array( $sitemap ) ? array_map( 'untrailingslashit', (array) ( $sitemap['urls'] ?? array() ) ) : array();
			if ( in_array( $permalink, $urls, true ) ) {
				return $this->finding( array(
					'severity'       => 'critical',
					'score'          => 0,
					'impact'         => 'high',
					'message'        => __( 'This page is noindex but still listed in the sitemap', 'digispot-ai' ),
					'recommendation' => __( 'Remove this page from the sitemap, or remove noindex if it should actually be indexed.', 'digispot-ai' ),
					'evidence'       => array( 'conflict' => 'noindex_in_sitemap' ),
					'fix'            => array( 'label' => __( 'Fix robots directive', 'digispot-ai' ), 'href' => '/seo-audit/' . $post_id ),
				) );
			}
		}

		// -- canonical to another same-site URL that's noindexed/redirected/404 --
		$rendered  = Digispot_Rendered_Meta::from_html( $this->get_rendered_page_html( $post_id ) );
		$canonical = '' !== ( $rendered['canonical'] ?? '' ) ? $rendered['canonical'] : (string) $source->meta( '_digispot_canonical_url' );
		$canonical = untrailingslashit( trim( $canonical ) );

		if ( '' !== $canonical && $canonical !== $permalink ) {
			$canonical_host = wp_parse_url( $canonical, PHP_URL_HOST );
			$site_host      = wp_parse_url( home_url(), PHP_URL_HOST );
			$same_site      = $canonical_host && $site_host
				&& 0 === strcasecmp( preg_replace( '/^www\./i', '', $canonical_host ), preg_replace( '/^www\./i', '', $site_host ) );

			if ( $same_site ) {
				$target_id = url_to_postid( $canonical );

				if ( $target_id ) {
					$target_noindex = false !== stripos( (string) get_post_meta( $target_id, '_digispot_meta_robots', true ), 'noindex' );
					if ( $target_noindex ) {
						return $this->finding( array(
							'severity'       => 'critical',
							'score'          => 0,
							'impact'         => 'high',
							'message'        => __( 'Canonical points to a page that is itself noindexed', 'digispot-ai' ),
							'recommendation' => __( 'Point the canonical at an indexable page, or remove the canonical.', 'digispot-ai' ),
							'evidence'       => array( 'conflict' => 'canonical_to_noindex', 'canonical' => $canonical ),
							'fix'            => array( 'label' => __( 'Fix canonical URL', 'digispot-ai' ), 'href' => '/seo-audit/' . $post_id ),
						) );
					}
				}

				$redirect = $this->get_redirect_for_url( $canonical );
				if ( $redirect ) {
					return $this->finding( array(
						'severity'       => 'critical',
						'score'          => 0,
						'impact'         => 'high',
						'message'        => __( 'Canonical points to a redirected URL', 'digispot-ai' ),
						'recommendation' => __( 'Point the canonical at the final destination, not a URL that redirects.', 'digispot-ai' ),
						'evidence'       => array( 'conflict' => 'canonical_to_redirect', 'canonical' => $canonical, 'destination' => $redirect['destination'] ),
						'fix'            => array( 'label' => __( 'Fix canonical URL', 'digispot-ai' ), 'href' => '/seo-audit/' . $post_id ),
					) );
				}

				if ( ! $is_preview ) {
					$status = $this->http_probe_status( $canonical );
					if ( 404 === $status || 410 === $status ) {
						return $this->finding( array(
							'severity'       => 'critical',
							'score'          => 0,
							'impact'         => 'high',
							'message'        => sprintf( /* translators: %s: status */ __( 'Canonical points to a page that returns %s', 'digispot-ai' ), $status ),
							'recommendation' => __( 'Point the canonical at a live, indexable page.', 'digispot-ai' ),
							'evidence'       => array( 'conflict' => 'canonical_to_404', 'canonical' => $canonical, 'status' => $status ),
							'fix'            => array( 'label' => __( 'Fix canonical URL', 'digispot-ai' ), 'href' => '/seo-audit/' . $post_id ),
						) );
					}
				}
			}

			if ( $is_noindex ) {
				return $this->finding( array(
					'severity'   => 'info',
					'score'      => 80,
					'confidence' => $is_preview ? 'medium' : 'high',
					'message'    => __( 'This page is noindex and canonicals to another page — usually intentional', 'digispot-ai' ),
					'evidence'   => array( 'conflict' => 'noindex_and_canonical_elsewhere', 'canonical' => $canonical ),
				) );
			}
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => __( 'No indexability conflicts found', 'digispot-ai' ),
		) );
	}
}
