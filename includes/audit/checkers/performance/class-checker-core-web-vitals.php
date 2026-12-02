<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Core Web Vitals Checker
 *
 * Checks Core Web Vitals metrics (LCP, FID, CLS) - Google's primary ranking factors since 2021.
 * This is a CRITICAL checker for 2024-2025 SEO.
 *
 * Metrics checked:
 * - LCP (Largest Contentful Paint): <2.5s good, <4s needs improvement, >4s poor
 * - INP (Interaction to Next Paint): <200ms good, <500ms needs improvement, >500ms poor
 * - CLS (Cumulative Layout Shift): <0.1 good, <0.25 needs improvement, >0.25 poor
 * - FCP / TTI / TBT / SI collected as supporting lab metrics
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Core_Web_Vitals extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'core_web_vitals';
		$this->name     = __( 'Core Web Vitals', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 10; // CRITICAL for 2024 SEO
	}

	/**
	 * @return string
	 */
	public function pack() {
		return 'performance';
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
		$url = $this->source( $post_id )->permalink();

		if ( empty( $url ) ) {
			return $this->build_result(
				0,
				'error',
				__( 'Cannot check Core Web Vitals: URL not found', 'digispot-ai' ),
				'',
				array()
			);
		}

		// Check if we have cached data (1 hour cache)
		$cache_key = 'digispot_cwv_' . md5( $url );
		$cached    = get_transient( $cache_key );

		if ( $cached !== false ) {
			return $this->build_result_from_cached_data( $cached );
		}

		// Fetch Core Web Vitals from API
		$vitals = $this->fetch_core_web_vitals( $url, (int) $post_id );
		$status = is_array( $vitals ) && isset( $vitals['status'] ) ? $vitals['status'] : 'error';

		if ( 'cron_skip' === $status ) {
			// Not measured in this batch: carry the page's last stored result forward, so the
			// re-audit neither deletes it nor scores the page without it. With nothing stored
			// yet the checker sits this run out.
			return $this->previous_result( (int) $post_id );
		}

		if ( 'home_only' === $status ) {
			// Connected to Digispot but no own Google key: per-page lab runs are skipped
			// to protect the free lookup quota. Info only, excluded from the score.
			$result = $this->build_result(
				0,
				'info',
				__( 'Core Web Vitals (lab) for this page need your own PageSpeed Insights API key — the homepage is measured through Digispot', 'digispot-ai' ),
				$this->get_implementation_instructions(),
				array(
					'url'    => $url,
					'status' => 'home_only',
					'source' => 'lab',
				),
				'low'
			);
			$result['exclude_from_score'] = true;
			return $result;
		}

		if ( 'no_key' === $status ) {
			// Info tip for UX — excluded from weighted averages (not score 100).
			$result = $this->build_result(
				0,
				'info',
				__( 'Core Web Vitals (lab) not measured — connect Digispot or add a PageSpeed Insights API key', 'digispot-ai' ),
				$this->get_implementation_instructions(),
				array(
					'url'    => $url,
					'status' => 'no_key',
					'source' => 'lab',
				),
				'low'
			);
			$result['exclude_from_score'] = true;
			return $result;
		}

		if ( 'ok' !== $status ) {
			// Configured but PageSpeed didn't answer (timeout, rate limit, quota)
			// and there is no earlier measurement. Not the page's fault: no score
			// penalty, not cached; a background retry re-audits the page.
			$result = $this->build_result(
				0,
				'info',
				__( 'Core Web Vitals (lab) are still being measured', 'digispot-ai' ),
				__( 'PageSpeed Insights did not answer in time. Digispot measures again in the background and updates this page\'s score when the result arrives.', 'digispot-ai' )
					/* translators: %s: error detail from PageSpeed Insights */
					. ( isset( $vitals['message'] ) ? ' ' . sprintf( __( 'Detail: %s', 'digispot-ai' ), $vitals['message'] ) : '' ),
				array(
					'url'    => $url,
					'status' => 'api_error',
					'source' => 'lab',
				),
				'low'
			);
			$result['exclude_from_score'] = true;
			return $result;
		}

		// Calculate score from vitals
		$score           = $this->calculate_score( $vitals );
		$severity        = $this->get_severity( $score );
		$recommendations = $this->build_recommendations( $vitals );
		$has_metrics     = $this->has_measurable_metrics( $vitals );

		if ( ! $has_metrics ) {
			$message  = __( 'Core Web Vitals (lab): no measurable metrics returned', 'digispot-ai' );
			$severity = 'info';
			$score    = 50;
			if ( '' === $recommendations ) {
				$recommendations = __( 'PageSpeed returned no LCP/INP/CLS values for this URL. Retry later or test manually at https://pagespeed.web.dev/', 'digispot-ai' );
			}
		} elseif ( $score >= 90 ) {
			$message = __( 'Core Web Vitals (lab) look good', 'digispot-ai' );
		} elseif ( $score >= 50 ) {
			$message = __( 'Core Web Vitals (lab) need improvement', 'digispot-ai' );
		} else {
			$message = __( 'Core Web Vitals (lab) are poor', 'digispot-ai' );
		}

		// The main image loads late: name it and why (own Google key only, until the
		// Digispot server passes the element through). The page report offers the fix.
		$element = is_array( $vitals['lcp_element'] ?? null ) ? $vitals['lcp_element'] : null;
		if ( $element && isset( $vitals['lcp'] ) && $vitals['lcp'] > 2.5 && in_array( $element['type'], array( 'image', 'background' ), true )
			&& class_exists( 'Digispot_Lcp_Image' ) && ! Digispot_Lcp_Image::get( $post_id ) && '' === Digispot_Lcp_Image::manager() ) {
			$reasons = array();
			if ( ! empty( $element['is_lazy'] ) ) {
				$reasons[] = __( 'It is lazy-loaded.', 'digispot-ai' );
			}
			if ( empty( $element['has_priority'] ) ) {
				$reasons[] = __( 'The browser is not told to load it first.', 'digispot-ai' );
			}
			$message         = __( 'The main image loads late', 'digispot-ai' );
			$recommendations = trim(
				sprintf(
					/* translators: 1: image address or CSS selector, 2: reasons */
					__( 'Main image: %1$s %2$s Load it first with one click under Main image in the page report, then test again.', 'digispot-ai' ),
					'' !== $element['url'] ? $element['url'] : $element['selector'],
					implode( ' ', $reasons )
				)
			) . "\n" . $recommendations;
		}

		// Cache the result for 1 hour
		$result_data = array(
			'score'          => $score,
			'severity'       => $severity,
			'message'        => $message,
			'recommendation' => $recommendations,
			'data'           => array_merge( $vitals, array( 'source' => 'lab' ) ),
		);

		set_transient( $cache_key, $result_data, HOUR_IN_SECONDS );

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendations,
			$result_data['data']
		);
	}

	/**
	 * Get implementation instructions
	 *
	 * @return string Instructions
	 */
	private function get_implementation_instructions() {
		return __( 'To enable Core Web Vitals checking:', 'digispot-ai' ) . "\n\n" .
			__( '1. Get a free PageSpeed Insights API key from Google Cloud Console', 'digispot-ai' ) . "\n" .
			__( '2. Paste it in Digispot → Settings → PageSpeed (or define DIGISPOT_PSI_API_KEY in wp-config.php)', 'digispot-ai' ) . "\n" .
			__( '3. Re-run an SEO audit to fetch lab Core Web Vitals', 'digispot-ai' ) . "\n\n" .
			__( 'Manual test: Visit https://pagespeed.web.dev/ and test your URL', 'digispot-ai' );
	}

	/**
	 * Fetch Core Web Vitals (lab) through the shared PageSpeed client, which uses the
	 * site's own Google API key or, without one, the connected Digispot account's
	 * free lookup. Both sources return the same parsed shape and are cached.
	 *
	 * @param string $url URL to check
	 * @return array{status:string,message?:string,lcp?:float,inp?:float,fid?:float,cls?:float,fcp?:float,tti?:float,tbt?:float,si?:float}
	 */
	private function fetch_core_web_vitals( $url, $post_id = 0 ) {
		// Distinguish "nothing configured" from "API failed": the caller renders these
		// differently (info vs warning) instead of conflating both as "requires API".
		if ( ! function_exists( 'digispot_pagespeed_available' ) || ! digispot_pagespeed_available() ) {
			return array( 'status' => 'no_key' );
		}
		// The Digispot account's free PageSpeed lookups share a daily quota with keyword
		// demand, CrUX and domain age; a site-wide audit must not spend it. Without the
		// site's own Google key, only the homepage is measured through Digispot.
		if ( 'digispot' === digispot_pagespeed_source() && untrailingslashit( $url ) !== untrailingslashit( home_url( '/' ) ) ) {
			return array( 'status' => 'home_only' );
		}

		// Prevent WP-Cron batch exhaustion: limit PSI API calls to 1 per request.
		// WP-Cron analyzes 10 pages per batch; 10 synchronous 5-10s calls would
		// exceed max_execution_time. Skipped pages are retried in the next tick.
		static $api_calls_this_request = 0;
		if ( $api_calls_this_request >= 1 && ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return array( 'status' => 'cron_skip', 'message' => __( 'Skipped to prevent cron timeout. Will retry next batch.', 'digispot-ai' ) );
		}
		$api_calls_this_request++;

		if ( ! class_exists( 'Digispot_PageSpeed_Insights' ) ) {
			return array( 'status' => 'error', 'message' => __( 'PageSpeed client unavailable', 'digispot-ai' ) );
		}
		// Mobile-first indexing; 10s keeps synchronous batch processing safe.
		$result = Digispot_PageSpeed_Insights::analyze( $url, 'mobile', false, 10 );
		if ( 'no_key' === ( $result['status'] ?? '' ) ) {
			return array( 'status' => 'no_key' );
		}
		if ( 'ok' !== ( $result['status'] ?? '' ) ) {
			// PageSpeed often needs longer than an audit batch can wait: measure
			// again in the background, and meanwhile use the last good result.
			Digispot_PageSpeed_Insights::schedule_retry( $url, $post_id );
			$last = Digispot_PageSpeed_Insights::last_good( $url, 'mobile' );
			if ( ! $last ) {
				return array(
					'status'  => 'error',
					'message' => isset( $result['message'] ) ? (string) $result['message'] : __( 'PageSpeed request failed', 'digispot-ai' ),
				);
			}
			$result = $last;
		}
		$data = is_array( $result['data'] ?? null ) ? $result['data'] : array();
		return array(
			'status' => 'ok',
			'source' => $result['source'] ?? 'google_key',
			'lcp'    => $data['lcp'] ?? null,
			// INP replaced FID as a Core Web Vital (March 2024). Prefer INP; fall back
			// to max-potential-fid only when INP is absent.
			'inp'    => $data['inp'] ?? null,
			'fid'    => $data['fid'] ?? null,
			'cls'    => $data['cls'] ?? null,
			'fcp'    => $data['fcp'] ?? null,
			'tti'    => $data['tti'] ?? null,
			'tbt'    => $data['tbt'] ?? null,
			'si'     => $data['si'] ?? null,
			// The element Lighthouse measured as LCP (own Google key; null otherwise).
			'lcp_element' => $data['lcp_element'] ?? null,
		);
	}

	/**
	 * Calculate score from Core Web Vitals
	 *
	 * @param array $vitals Vitals data
	 * @return int Score (0-100)
	 */
	private function calculate_score( $vitals ) {
		$score = 0;
		$count = 0;

		// LCP (Largest Contentful Paint)
		if ( isset( $vitals['lcp'] ) && $vitals['lcp'] !== null ) {
			if ( $vitals['lcp'] <= 2.5 ) {
				$score += 100;
			} elseif ( $vitals['lcp'] <= 4.0 ) {
				$score += 50;
			} else {
				$score += 0;
			}
			$count++;
		}

		// INP (Interaction to Next Paint) — primary input responsiveness metric.
		// Thresholds: good ≤200ms, needs improvement ≤500ms, poor >500ms.
		$inp = null;
		if ( isset( $vitals['inp'] ) && $vitals['inp'] !== null ) {
			$inp = $vitals['inp'];
		} elseif ( isset( $vitals['fid'] ) && $vitals['fid'] !== null ) {
			// Legacy lab proxy when INP missing from the response.
			$inp = $vitals['fid'];
		}
		if ( $inp !== null ) {
			if ( $inp <= 200 ) {
				$score += 100;
			} elseif ( $inp <= 500 ) {
				$score += 50;
			} else {
				$score += 0;
			}
			$count++;
		}

		// CLS (Cumulative Layout Shift)
		if ( isset( $vitals['cls'] ) && $vitals['cls'] !== null ) {
			if ( $vitals['cls'] <= 0.1 ) {
				$score += 100;
			} elseif ( $vitals['cls'] <= 0.25 ) {
				$score += 50;
			} else {
				$score += 0;
			}
			$count++;
		}

		return $count > 0 ? round( $score / $count ) : 0;
	}

	/**
	 * Get severity from score
	 *
	 * @param int $score Score
	 * @return string Severity
	 */
	private function get_severity( $score ) {
		if ( $score >= 90 ) {
			return 'success';
		} elseif ( $score >= 50 ) {
			return 'warning';
		} else {
			return 'critical';
		}
	}

	/**
	 * Build recommendations
	 *
	 * @param array $vitals Vitals data
	 * @return string Recommendations
	 */
	private function build_recommendations( $vitals ) {
		$recommendations = array();

		if ( isset( $vitals['lcp'] ) && $vitals['lcp'] > 2.5 ) {
			$recommendations[] = sprintf( /* translators: %s: lcp */ __( 'LCP (%ss): Optimize largest image/element, use CDN, enable caching', 'digispot-ai' ), $vitals['lcp'] );
		}

		$inp = isset( $vitals['inp'] ) && $vitals['inp'] !== null
			? $vitals['inp']
			: ( isset( $vitals['fid'] ) ? $vitals['fid'] : null );
		if ( $inp !== null && $inp > 200 ) {
			$recommendations[] = sprintf( /* translators: %s: inp */ __( 'INP (%sms): Reduce main-thread work, break up long tasks, defer non-critical JS', 'digispot-ai' ), $inp );
		}

		if ( isset( $vitals['cls'] ) && $vitals['cls'] > 0.1 ) {
			$recommendations[] = sprintf( /* translators: %s: cls */ __( 'CLS (%s): Add width/height to images, avoid dynamic content insertion', 'digispot-ai' ), $vitals['cls'] );
		}

		if ( empty( $recommendations ) ) {
			if ( ! $this->has_measurable_metrics( $vitals ) ) {
				return '';
			}
			return __( 'All measured Core Web Vitals (lab) are in the good range.', 'digispot-ai' );
		}

		return implode( "\n", $recommendations );
	}

	/**
	 * Whether the PSI payload included at least one measurable CWV metric.
	 *
	 * @param array $vitals Vitals data
	 * @return bool
	 */
	private function has_measurable_metrics( $vitals ) {
		foreach ( array( 'lcp', 'inp', 'fid', 'cls' ) as $key ) {
			if ( isset( $vitals[ $key ] ) && null !== $vitals[ $key ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build result from cached data
	 *
	 * @param array $cached Cached data
	 * @return array Result
	 */
	/**
	 * The last stored result of this checker for a post, or null when there is none.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	private function previous_result( $post_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_seo_issues';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table, one row.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT score, severity, message, recommendation, data FROM `{$table}` WHERE post_id = %d AND checker_id = %s ORDER BY id DESC LIMIT 1", $post_id, $this->id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$data    = maybe_unserialize( (string) $row['data'] );
		$data    = is_array( $data ) ? $data : array();
		$exclude = ! empty( $data['exclude_from_score'] );
		unset( $data['confidence'], $data['exclude_from_score'], $data['fix_ops'] );
		$result = $this->build_result( (int) $row['score'], (string) $row['severity'], (string) $row['message'], (string) $row['recommendation'], $data );
		if ( $exclude ) {
			$result['exclude_from_score'] = true;
		}
		return $result;
	}

	private function build_result_from_cached_data( $cached ) {
		return $this->build_result(
			$cached['score'],
			$cached['severity'],
			$cached['message'],
			$cached['recommendation'],
			$cached['data']
		);
	}
}
