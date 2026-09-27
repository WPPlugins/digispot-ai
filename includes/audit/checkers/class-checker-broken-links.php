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
		$this->name     = 'Broken Links';
		$this->category = 'technical';
		$this->weight   = 6;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__ ) . '/lib/class-link-parser.php';

		$site_url  = home_url();
		$full_html = $this->get_rendered_page_html( $post_id );
		if ( '' === $full_html ) {
			$post      = get_post( $post_id );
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
				'No internal links to check',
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
					'note' => isset( $status['note'] ) ? $status['note'] : 'Could not verify',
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
			? " Checked first {$max_checks} of {$total_internal} internal links."
			: '';

		$score  = 100;
		$score -= $broken_count * 20;
		$score -= $redirected_count * 5;
		$score -= $chain_count * 10;
		$score  = max( 0, $score );

		$severity       = 'success';
		$confidence     = 'high';
		$message        = "All {$checked_count} checked internal links are working" . ( $capped ? " (cap {$max_checks})" : '' );
		$recommendation = $capped
			? "Note: only the first {$max_checks} internal links are probed per page."
			: '';

		if ( $broken_count > 0 ) {
			$severity       = $broken_count > 2 ? 'critical' : 'warning';
			$message        = "{$broken_count} broken link(s) found" . ( $capped ? " among first {$max_checks} checked" : '' );
			$recommendation = 'Fix or remove broken links. Broken links hurt SEO and user experience.' . $cap_note . ' ';

			$broken_urls = array_column( $broken_links, 'url' );
			$recommendation .= 'Links: ' . implode( ', ', array_slice( $broken_urls, 0, 5 ) );
			if ( $broken_count > 5 ) {
				$recommendation .= ' (and ' . ( $broken_count - 5 ) . ' more)';
			}
		} elseif ( $chain_count > 0 ) {
			$severity       = 'warning';
			$message        = "{$chain_count} redirect chain(s) detected" . ( $capped ? " (cap {$max_checks})" : '' );
			$recommendation = 'Update links to point directly to the final destination to avoid redirect chains.' . $cap_note;
		} elseif ( $redirected_count > 0 ) {
			$severity       = 'info';
			$message        = "{$redirected_count} link(s) use redirects" . ( $capped ? " (cap {$max_checks})" : '' );
			$recommendation = 'Consider updating links to point directly to destination URLs for slightly better performance.' . $cap_note;
		} elseif ( $unverified_count > 0 ) {
			$severity       = 'info';
			$message        = "{$unverified_count} link(s) could not be verified" . ( $capped ? " (cap {$max_checks})" : '' );
			$recommendation = 'Transport failures are treated as unverified, not broken.' . $cap_note;
		}

		// Any transport failure: soft score + low confidence (even alongside redirects).
		if ( $unverified_count > 0 ) {
			$score      = min( $score, 85 );
			$confidence = 'low';
			if ( $broken_count > 0 || $chain_count > 0 || $redirected_count > 0 ) {
				$recommendation = trim(
					$recommendation . ' Some links could not be verified due to transport failures.'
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
			$post = get_post( $post_id );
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

		// 4. HTTP probe: validates taxonomies, custom post archives, custom endpoints,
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

		// 5. Total network connection failure (code === 0):
		// Unverified — do not treat as valid; caller surfaces as info.
		return $cache[ $url ] = array(
			'exists'       => false,
			'unverified'   => true,
			'type'         => 'unverified',
			'has_redirect' => false,
			'note'         => 'Unable to reach server to verify',
		);
	}
}
