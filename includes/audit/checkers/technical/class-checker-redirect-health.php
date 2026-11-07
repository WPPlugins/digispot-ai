<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Redirect Health Checker (1.0.1 site health)
 *
 * Finds redirect chains/loops in Digispot's own redirects table and the top
 * 404s that have never been redirected — both waste crawl budget and lose
 * link equity.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Redirect_Health extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'redirect_health';
		$this->name     = __( 'Redirect Health', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 5;
	}

	public function pack() {
		return 'technical';
	}

	public function scope() {
		return 'site';
	}

	/**
	 * A redirect source or target as a path on this site ("/b?x=1", no trailing
	 * slash; "/" for the home page). Other sites' URLs stay whole, so they never
	 * match a local source.
	 */
	private static function path( $url ) {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		if ( ! empty( $parts['host'] ) ) {
			$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			if ( preg_replace( '/^www\./i', '', strtolower( $parts['host'] ) ) !== preg_replace( '/^www\./i', '', strtolower( $home ) ) ) {
				return untrailingslashit( $url );
			}
			$url = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}
		$url  = '/' . ltrim( $url, '/' );
		$path = untrailingslashit( $url );
		return '' === $path ? '/' : $path;
	}

	public function check( $post_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_redirects';

		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return $this->not_applicable( __( 'Redirects module not set up yet', 'digispot-ai' ) );
		}

		$rows = Digispot_Database_Helper::safe_get_results(
			"SELECT old_url, new_url FROM %i WHERE status = 'active'",
			$table
		);
		$rows = is_wp_error( $rows ) || ! is_array( $rows ) ? array() : $rows;

		// Sources and targets compared as paths on this site: a target saved as a full
		// URL ("https://site/b") is the same hop as a source saved as "/b".
		$sources = array();
		foreach ( $rows as $row ) {
			$sources[ self::path( (string) $row->old_url ) ] = self::path( (string) $row->new_url );
		}

		// Follow each redirect to its end: back to a page already on the way = loop
		// (a→a, a→b→a… counted once per loop); two or more hops = chain.
		$chains    = array();
		$loop_keys = array();
		foreach ( $sources as $from => $to ) {
			$seen = array( $from );
			$cur  = $to;
			while ( isset( $sources[ $cur ] ) && count( $seen ) <= 10 ) {
				if ( in_array( $cur, $seen, true ) ) {
					break;
				}
				$seen[] = $cur;
				$cur    = $sources[ $cur ];
			}
			if ( in_array( $cur, $seen, true ) ) {
				$cycle = array_slice( $seen, (int) array_search( $cur, $seen, true ) );
				sort( $cycle );
				$loop_keys[ implode( '|', $cycle ) ] = true;
			} elseif ( count( $seen ) >= 2 ) {
				$chains[] = array( 'from' => $from, 'via' => $seen[1], 'to' => $cur );
			}
		}
		$loops = count( $loop_keys );

		$table_404 = $wpdb->prefix . 'digispot_404_log';
		$worst_404 = array();
		if ( Digispot_Database_Helper::table_exists( $table_404 ) ) {
			$worst = Digispot_Database_Helper::safe_get_results(
				"SELECT url, hits FROM %i WHERE redirected = 0 AND hits >= %d ORDER BY hits DESC LIMIT %d",
				$table_404,
				array( 5, 5 )
			);
			if ( ! is_wp_error( $worst ) && is_array( $worst ) ) {
				foreach ( $worst as $w ) {
					$worst_404[] = array( 'url' => $w->url, 'hits' => (int) $w->hits );
				}
			}
		}

		$issues = count( $chains ) + $loops + count( $worst_404 );
		if ( 0 === $issues ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'No redirect chains, loops, or frequently-hit unredirected 404s', 'digispot-ai' ),
			) );
		}

		$parts = array();
		if ( $loops ) {
			$parts[] = sprintf( /* translators: %s: number of redirect loops */ _n( '%s redirect loop', '%s redirect loops', $loops, 'digispot-ai' ), $loops );
		}
		if ( ! empty( $chains ) ) {
			$parts[] = sprintf( /* translators: %s: number of redirect chains */ _n( '%s redirect chain', '%s redirect chains', count( $chains ), 'digispot-ai' ), count( $chains ) );
		}
		if ( ! empty( $worst_404 ) ) {
			$parts[] = sprintf( /* translators: %s: number of 404 URLs */ _n( '%s frequently-hit 404 without a redirect', '%s frequently-hit 404s without a redirect', count( $worst_404 ), 'digispot-ai' ), count( $worst_404 ) );
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => max( 30, 90 - ( 10 * $issues ) ),
			'message'        => sprintf( /* translators: %s: parts */ __( 'Redirect issues found: %s', 'digispot-ai' ), implode( ', ', $parts ) ),
			'recommendation' => __( 'Point chained redirects straight at the final destination, fix loops, and add redirects for your most-hit missing pages.', 'digispot-ai' ),
			'evidence'       => array( 'chains' => $chains, 'loops' => $loops, 'worst_404' => $worst_404 ),
			'fix'            => array( 'label' => __( 'Open Redirects', 'digispot-ai' ), 'href' => '/technical/redirects' ),
		) );
	}
}
