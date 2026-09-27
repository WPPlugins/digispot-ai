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
		$this->name     = 'Core Web Vitals';
		$this->category = 'technical';
		$this->weight   = 10; // CRITICAL for 2024 SEO
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$url = get_permalink( $post_id );

		if ( empty( $url ) ) {
			return $this->build_result(
				0,
				'error',
				'Cannot check Core Web Vitals: URL not found',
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
		$vitals = $this->fetch_core_web_vitals( $url );
		$status = is_array( $vitals ) && isset( $vitals['status'] ) ? $vitals['status'] : 'error';

		if ( 'cron_skip' === $status ) {
			// Omit this checker entirely for this run so it doesn't artificially
			// penalize the page's score. It will be picked up in a future batch.
			return null;
		}

		if ( 'no_key' === $status ) {
			// Info tip for UX — excluded from weighted averages (not score 100).
			$result = $this->build_result(
				0,
				'info',
				'Core Web Vitals (lab) not measured — PageSpeed Insights API key not configured',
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
			// Configured but the API call failed (quota/429/timeout/malformed).
			// Surface as a warning distinct from "not configured", and DON'T
			// cache it so the next run retries.
			return $this->build_result(
				50,
				'warning',
				'Core Web Vitals (lab) could not be measured (PageSpeed API error)',
				'The PageSpeed Insights API request failed (rate limit, quota, or timeout). It will be retried on the next audit. ' . ( isset( $vitals['message'] ) ? 'Detail: ' . $vitals['message'] : '' ),
				array(
					'url'    => $url,
					'status' => 'api_error',
					'source' => 'lab',
				)
			);
		}

		// Calculate score from vitals
		$score           = $this->calculate_score( $vitals );
		$severity        = $this->get_severity( $score );
		$recommendations = $this->build_recommendations( $vitals );
		$has_metrics     = $this->has_measurable_metrics( $vitals );

		if ( ! $has_metrics ) {
			$message  = 'Core Web Vitals (lab): no measurable metrics returned';
			$severity = 'info';
			$score    = 50;
			if ( '' === $recommendations ) {
				$recommendations = 'PageSpeed returned no LCP/INP/CLS values for this URL. Retry later or test manually at https://pagespeed.web.dev/';
			}
		} elseif ( $score >= 90 ) {
			$message = 'Core Web Vitals (lab) look good';
		} elseif ( $score >= 50 ) {
			$message = 'Core Web Vitals (lab) need improvement';
		} else {
			$message = 'Core Web Vitals (lab) are poor';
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
		return "To enable Core Web Vitals checking:\n\n" .
			"1. Get a free PageSpeed Insights API key from Google Cloud Console\n" .
			"2. Paste it in Digispot → Settings → PageSpeed (or define DIGISPOT_PSI_API_KEY in wp-config.php)\n" .
			"3. Re-run an SEO audit to fetch lab Core Web Vitals\n\n" .
			"Manual test: Visit https://pagespeed.web.dev/ and test your URL";
	}

	/**
	 * Fetch Core Web Vitals from PageSpeed Insights API
	 *
	 * @param string $url URL to check
	 * @return array|false Vitals data or false on failure
	 */
	private function fetch_core_web_vitals( $url ) {
		// Distinguish "no API key" from "API failed": the caller renders these
		// differently (info vs warning) instead of conflating both as
		// "requires API integration". Settings → PageSpeed stores
		// digispot_psi_api_key; DIGISPOT_PSI_API_KEY (wp-config) still overrides.
		$api_key = function_exists( 'digispot_get_psi_api_key' ) ? digispot_get_psi_api_key() : '';
		if ( '' === $api_key ) {
			return array( 'status' => 'no_key' );
		}

		// Prevent WP-Cron batch exhaustion: limit PSI API calls to 1 per request.
		// Since WP-Cron analyzes 10 pages per batch, doing 10 synchronous API calls
		// taking 5-10s each will crash the PHP process (max_execution_time).
		// By skipping subsequent pages in the same batch, they will be retried in
		// the next cron tick safely.
		static $api_calls_this_request = 0;
		if ( $api_calls_this_request >= 1 && ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return array( 'status' => 'cron_skip', 'message' => 'Skipped to prevent cron timeout. Will retry next batch.' );
		}
		$api_calls_this_request++;
		$api_url = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

		$request_url = add_query_arg(
			array(
				'url'      => $url,
				'key'      => $api_key,
				'category' => 'performance',
				'strategy' => 'mobile', // Mobile-first indexing
			),
			$api_url
		);

		// 10 second timeout is much safer for synchronous batch processing
		$response = wp_remote_get( $request_url, array( 'timeout' => 10 ) );

		if ( is_wp_error( $response ) ) {
			return array( 'status' => 'error', 'message' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		// 429/403 = quota/rate-limit; surface as a transient error, not "no key".
		if ( 200 !== $code || ! is_array( $data ) ) {
			return array( 'status' => 'error', 'message' => 'PageSpeed API returned HTTP ' . $code );
		}
		if ( empty( $data['lighthouseResult']['audits'] ) ) {
			return array( 'status' => 'error', 'message' => 'PageSpeed API response missing audit data' );
		}

		$audits = $data['lighthouseResult']['audits'];

		// Safely read a numeric audit value (guards against malformed PSI data
		// that previously could divide a missing/non-numeric value).
		$num = function ( $key, $divisor = 1 ) use ( $audits ) {
			if ( ! isset( $audits[ $key ]['numericValue'] ) || ! is_numeric( $audits[ $key ]['numericValue'] ) ) {
				return null;
			}
			return $audits[ $key ]['numericValue'] / $divisor;
		};

		return array(
			'status' => 'ok',
			'lcp' => $num( 'largest-contentful-paint', 1000 ),
			// INP replaced FID as a Core Web Vital (March 2024). Prefer INP;
			// fall back to max-potential-fid only when INP is absent.
			'inp' => $num( 'interaction-to-next-paint' ),
			'fid' => $num( 'max-potential-fid' ),
			'cls' => $num( 'cumulative-layout-shift' ),
			'fcp' => $num( 'first-contentful-paint', 1000 ),
			'tti' => $num( 'interactive', 1000 ),
			'tbt' => $num( 'total-blocking-time' ),
			'si'  => $num( 'speed-index', 1000 ),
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
			$recommendations[] = "LCP ({$vitals['lcp']}s): Optimize largest image/element, use CDN, enable caching";
		}

		$inp = isset( $vitals['inp'] ) && $vitals['inp'] !== null
			? $vitals['inp']
			: ( isset( $vitals['fid'] ) ? $vitals['fid'] : null );
		if ( $inp !== null && $inp > 200 ) {
			$recommendations[] = "INP ({$inp}ms): Reduce main-thread work, break up long tasks, defer non-critical JS";
		}

		if ( isset( $vitals['cls'] ) && $vitals['cls'] > 0.1 ) {
			$recommendations[] = "CLS ({$vitals['cls']}): Add width/height to images, avoid dynamic content insertion";
		}

		if ( empty( $recommendations ) ) {
			if ( ! $this->has_measurable_metrics( $vitals ) ) {
				return '';
			}
			return 'All measured Core Web Vitals (lab) are in the good range.';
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
