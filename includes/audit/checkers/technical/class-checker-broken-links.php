<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Broken Links Checker
 *
 * Checks for broken internal links in *rendered* page HTML so Elementor /
 * Divi / block themes are covered (raw post_content often has no <a> tags).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Broken_Links extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'broken_links';
		$this->name     = __( 'Broken Links', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 6;
	}

	/**
	 * @return string
	 */
	public function cost() {
		return 'network';
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-link-parser.php';

		$site_url  = home_url();
		$full_html = $this->get_rendered_page_html( $post_id );
		if ( '' === $full_html ) {
			$post      = $this->source( $post_id )->post();
			$full_html = $post ? $post->post_content : '';
		}

		// Prefer the main content region so nav/header/footer links don't mask article body links
		$main_html = $this->extract_main_region( $full_html );
		$html      = ( '' !== $main_html ) ? $main_html : $full_html;

		$parsed    = Digispot_Link_Parser::from_html( $html, $site_url );
		$internal  = Digispot_Link_Parser::internal( $parsed );
		$all_links = array_map(
			static function ( $l ) {
				return $l['href'];
			},
			$parsed
		);

		if ( empty( $internal ) ) {
			return $this->build_result(
				100,
				'success',
				__( 'No internal links to check', 'digispot-ai' ),
				'',
				array(
					'total_links'      => count( $all_links ),
					'broken_links'     => 0,
					'redirected_links' => 0,
					'redirect_chains'  => 0,
					'checked_links'    => 0,
				)
			);
		}

		$broken_links     = array();
		$redirected_links = array();
		$redirect_chains  = array();
		$unverified_links = array();
		$checked_count    = 0;

		// Cap HTTP/DB checks per page to keep cron batches healthy.
		$max_checks = 25;
		$total_internal = count( $internal );
		foreach ( $internal as $link ) {
			if ( $checked_count >= $max_checks ) {
				break;
			}

			$href = $link['href'];
			$checked_count++;

			if ( strpos( $href, '/' ) === 0 ) {
				$full_url = $site_url . $href;
			} elseif ( 0 === strpos( $href, '//' ) ) {
				$full_url = ( is_ssl() ? 'https:' : 'http:' ) . $href;
			} else {
				$full_url = $href;
			}

			$status = $this->url_exists( $full_url );

			if ( ! empty( $status['unverified'] ) ) {
				$unverified_links[] = array(
					'url'  => $href,
					'type' => 'unverified',
					'note' => isset( $status['note'] ) ? $status['note'] : __( 'Could not verify', 'digispot-ai' ),
				);
			} elseif ( ! $status['exists'] ) {
				$broken_links[] = array(
					'url'  => $href,
					'type' => 'broken',
				);
			} elseif ( ! empty( $status['has_redirect'] ) ) {
				$redirected_links[] = array(
					'url'           => $href,
					'destination'   => isset( $status['destination'] ) ? $status['destination'] : '',
					'final_url'     => isset( $status['final_url'] ) ? $status['final_url'] : '',
					'type'          => isset( $status['redirect_type'] ) ? $status['redirect_type'] : '',
					'chain_length'  => isset( $status['chain_length'] ) ? $status['chain_length'] : 1,
					'loop_detected' => ! empty( $status['loop_detected'] ),
				);

				if ( ! empty( $status['chain_length'] ) && $status['chain_length'] > 1 ) {
					$redirect_chains[] = array(
						'url'    => $href,
						'length' => $status['chain_length'],
						'final'  => isset( $status['final_url'] ) ? $status['final_url'] : '',
					);
				}
			}
		}

		$broken_count     = count( $broken_links );
		$redirected_count = count( $redirected_links );
		$chain_count      = count( $redirect_chains );
		$unverified_count = count( $unverified_links );
		$total_links      = count( $all_links );
		$capped           = $total_internal > $max_checks;
		$cap_note         = $capped
			/* translators: 1: number of links checked, 2: number of internal links on the page */
			? ' ' . sprintf( __( 'Checked first %1$s of %2$s internal links.', 'digispot-ai' ), $max_checks, $total_internal )
			: '';
		/* translators: %s: maximum number of links checked per page */
		$cap_suffix       = $capped ? ' ' . sprintf( __( '(cap %s)', 'digispot-ai' ), $max_checks ) : '';

		$score  = 100;
		$score -= $broken_count * 20;
		$score -= $redirected_count * 5;
		$score -= $chain_count * 10;
		$score  = max( 0, $score );

		$severity       = 'success';
		$confidence     = 'high';
		$message        = sprintf( /* translators: %s: number of links checked */ __( 'All %s checked internal links are working', 'digispot-ai' ), $checked_count ) . $cap_suffix;
		$recommendation = $capped
			? sprintf( /* translators: %s: max checks */ __( 'Note: only the first %s internal links are probed per page.', 'digispot-ai' ), $max_checks )
			: '';

		if ( $broken_count > 0 ) {
			$severity       = $broken_count > 2 ? 'critical' : 'warning';
			$message        = $capped
				/* translators: 1: number of broken links, 2: number of links checked */
				? sprintf( __( '%1$s broken link(s) found among first %2$s checked', 'digispot-ai' ), $broken_count, $max_checks )
				/* translators: %s: number of broken links */
				: sprintf( __( '%s broken link(s) found', 'digispot-ai' ), $broken_count );
			$recommendation = sprintf( /* translators: %s: cap note */ __( 'Fix or remove broken links. Broken links hurt SEO and user experience.%s', 'digispot-ai' ), $cap_note ) . ' ';

			$broken_urls = array_column( $broken_links, 'url' );
			/* translators: %s: comma-separated URLs */
			$recommendation .= sprintf( __( 'Links: %s', 'digispot-ai' ), implode( ', ', array_slice( $broken_urls, 0, 5 ) ) );
			if ( $broken_count > 5 ) {
				/* translators: %s: number of further links */
				$recommendation .= ' ' . sprintf( __( '(and %s more)', 'digispot-ai' ), $broken_count - 5 );
			}
		} elseif ( $chain_count > 0 ) {
			$severity       = 'warning';
			$message        = sprintf( /* translators: %s: number of redirect chains */ __( '%s redirect chain(s) detected', 'digispot-ai' ), $chain_count ) . $cap_suffix;
			$recommendation = sprintf( /* translators: %s: cap note */ __( 'Update links to point directly to the final destination to avoid redirect chains.%s', 'digispot-ai' ), $cap_note );
		} elseif ( $redirected_count > 0 ) {
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: number of links */ __( '%s link(s) use redirects', 'digispot-ai' ), $redirected_count ) . $cap_suffix;
			$recommendation = sprintf( /* translators: %s: cap note */ __( 'Consider updating links to point directly to destination URLs for slightly better performance.%s', 'digispot-ai' ), $cap_note );
		} elseif ( $unverified_count > 0 ) {
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: number of links */ __( '%s link(s) could not be verified', 'digispot-ai' ), $unverified_count ) . $cap_suffix;
			$recommendation = sprintf( /* translators: %s: cap note */ __( 'Transport failures are treated as unverified, not broken.%s', 'digispot-ai' ), $cap_note );
		}

		// Any transport failure: soft score + low confidence (even alongside redirects).
		if ( $unverified_count > 0 ) {
			$score      = min( $score, 85 );
			$confidence = 'low';
			if ( $broken_count > 0 || $chain_count > 0 || $redirected_count > 0 ) {
				$recommendation = trim(
					$recommendation . ' ' . __( 'Some links could not be verified due to transport failures.', 'digispot-ai' )
				);
			}
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'total_links'       => $total_links,
				'checked_links'     => $checked_count,
				'max_checks'        => $max_checks,
				'capped'            => $capped,
				'broken_links'      => $broken_count,
				'redirected_links'  => $redirected_count,
				'redirect_chains'   => $chain_count,
				'unverified_links'  => $unverified_count,
				'broken_urls'       => $broken_links,
				'redirected_urls'   => $redirected_links,
				'chain_details'     => $redirect_chains,
				'unverified_urls'   => $unverified_links,
			),
			$confidence
		);
	}

	/**
	 * The stored background result for a URL when it was checked in the
	 * last 7 days and settled (working, redirected by the server, or broken);
	 * null means probe as before. Same shape as url_exists().
	 *
	 * @param string $url Absolute URL, fragment removed.
	 * @return array|null
	 */
	private function stored_status( $url ) {
		if ( ! class_exists( 'Digispot_Link_Health' ) || ! Digispot_Link_Health::enabled() || ! Digispot_Link_Health::ready() ) {
			return null;
		}
		global $wpdb;
		$norm = Digispot_Link_Health::normalize( $url );
		if ( '' === $norm ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT state, http_code FROM ' . Digispot_Link_Health::urls_table() . ' WHERE url_hash = %s AND last_checked_at >= %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				md5( $norm ),
				gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		if ( ! $row || ! in_array( $row['state'], array( 'ok', 'redirect', 'broken' ), true ) ) {
			return null;
		}
		$code = (int) $row['http_code'];
		return array(
			'exists'       => 'broken' !== $row['state'],
			'type'         => 'http_' . $code,
			'http_code'    => $code,
			'has_redirect' => false,
		);
	}

	/**
	 * Check if URL exists (enhanced with redirect support)
	 *
	 * @param string $url URL to check
	 * @return array URL status info
	 */
	private function url_exists( $url ) {
		static $cache = array();
		if ( array_key_exists( $url, $cache ) ) {
			return $cache[ $url ];
		}

		// Strip fragment identifiers (#section) before testing existence
		$clean_url = strtok( $url, '#' );
		if ( ! $clean_url ) {
			$clean_url = $url;
		}

		// 1. Home URL always exists
		$trimmed_url  = rtrim( $clean_url, '/' );
		$trimmed_home = rtrim( home_url(), '/' );
		if ( $trimmed_url === $trimmed_home || '' === $trimmed_url ) {
			return $cache[ $url ] = array(
				'exists'       => true,
				'type'         => 'home',
				'has_redirect' => false,
			);
		}

		// 2. Direct post match via WordPress rewrite / permalink resolver
		$post_id = url_to_postid( $clean_url );
		if ( $post_id > 0 ) {
			$post = $this->source( $post_id )->post();
			return $cache[ $url ] = array(
				'exists'       => $post && 'publish' === $post->post_status,
				'type'         => 'post',
				'post_id'      => $post_id,
				'has_redirect' => false,
			);
		}

		// 3. Known redirect check
		$redirect = $this->get_redirect_for_url( $clean_url );
		if ( $redirect ) {
			$redirect_type = (int) $redirect['type'];

			// 410 Gone / 451 Unavailable indicate dead / withdrawn content
			if ( in_array( $redirect_type, array( 410, 451 ), true ) ) {
				return $cache[ $url ] = array(
					'exists'        => false,
					'type'          => 'redirect_gone',
					'has_redirect'  => true,
					'redirect_type' => $redirect_type,
					'destination'   => '',
				);
			}

			$chain = $this->follow_redirect_chain( $clean_url );

			return $cache[ $url ] = array(
				'exists'        => empty( $chain['loop_detected'] ),
				'type'          => 'redirect',
				'has_redirect'  => true,
				'redirect_type' => $redirect_type,
				'destination'   => $redirect['destination'],
				'chain_length'  => $chain['chain_length'],
				'final_url'     => $chain['final_url'],
				'loop_detected' => ! empty( $chain['loop_detected'] ),
			);
		}

		// 4. A background link check from the last 7 days (Broken links,
		// Digispot_Link_Health) answers without a request.
		$stored = $this->stored_status( $clean_url );
		if ( null !== $stored ) {
			return $cache[ $url ] = $stored;
		}

		// 5. HTTP probe: validates taxonomies, custom post archives, custom endpoints,
		// and correctly catches HTTP 404/410/500 broken links.
		$code = $this->http_probe_status( $clean_url, 5 );

		if ( $code >= 200 && $code < 400 ) {
			return $cache[ $url ] = array(
				'exists'       => true,
				'type'         => 'http_' . $code,
				'http_code'    => $code,
				'has_redirect' => false,
			);
		}

		if ( $code === 404 || $code === 410 || $code >= 400 ) {
			return $cache[ $url ] = array(
				'exists'       => false,
				'type'         => 'http_' . $code,
				'http_code'    => $code,
				'has_redirect' => false,
			);
		}

		// 6. Total network connection failure (code === 0):
		// Unverified — do not treat as valid; caller surfaces as info.
		return $cache[ $url ] = array(
			'exists'       => false,
			'unverified'   => true,
			'type'         => 'unverified',
			'has_redirect' => false,
			'note'         => __( 'Unable to reach server to verify', 'digispot-ai' ),
		);
	}
}
