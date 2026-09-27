<?php
/**
 * Base SEO Checker Class
 *
 * Abstract base class for all SEO checkers.
 * Each checker implements specific SEO criteria and returns structured results.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load database helper for secure queries
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-database-helper.php';

abstract class Digispot_Checker_Base {

	/**
	 * Checker ID (unique identifier)
	 *
	 * @var string
	 */
	protected $id;

	/**
	 * Checker name (human-readable)
	 *
	 * @var string
	 */
	protected $name;

	/**
	 * Category (meta, content, technical, readability)
	 *
	 * @var string
	 */
	protected $category;

	/**
	 * Weight for score calculation (1-10)
	 *
	 * @var int
	 */
	protected $weight = 5;

	/**
	 * Run the SEO check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	abstract public function check( $post_id );

	/**
	 * Get checker ID
	 *
	 * @return string
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Get checker name
	 *
	 * @return string
	 */
	public function get_name() {
		return $this->name;
	}

	/**
	 * Get category
	 *
	 * @return string
	 */
	public function get_category() {
		return $this->category;
	}

	/**
	 * Get weight
	 *
	 * @return int
	 */
	public function get_weight() {
		return $this->weight;
	}

	/**
	 * Build standardized check result
	 *
	 * @param int    $score          Score (0-100)
	 * @param string $severity       Severity (critical, warning, info, success)
	 * @param string $message        Issue message
	 * @param string $recommendation Actionable recommendation
	 * @param array  $data           Additional data
	 * @return array Standardized result
	 */
	protected function build_result( $score, $severity, $message, $recommendation = '', $data = array(), $confidence = 'high' ) {
		return array(
			'checker_id'     => $this->id,
			'checker_name'   => $this->name,
			'category'       => $this->category,
			'score'          => max( 0, min( 100, $score ) ), // Clamp 0-100
			'severity'       => $severity,
			'message'        => $message,
			'recommendation' => $recommendation,
			'data'           => $data,
			// 'high' | 'low'. Low means content extraction likely failed, so a
			// content-dependent result should be shown as uncertain, not wrong.
			'confidence'     => $confidence,
			'weight'         => $this->weight,
		);
	}

	/**
	 * Determine if a post is the representative page for the entire site
	 * Used to prevent site-wide issues (like missing HTTPS or Sitemap) from
	 * spamming every single page's issue list.
	 *
	 * @param int $post_id Post ID
	 * @return bool True if this is the designated representative page
	 */
	protected function is_representative_page( $post_id ) {
		// 1. Try static front page
		$front_page = (int) get_option( 'page_on_front' );
		if ( $front_page > 0 ) {
			return $post_id === $front_page;
		}

		// 2. Try posts page (blog index)
		$blog_page = (int) get_option( 'page_for_posts' );
		if ( $blog_page > 0 ) {
			return $post_id === $blog_page;
		}

		// 3. Fallback to oldest published post/page
		global $wpdb;
		$oldest = wp_cache_get( 'digispot_representative_page' );
		if ( false === $oldest ) {
			$oldest = $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post', 'page') ORDER BY post_date ASC LIMIT 1" );
			wp_cache_set( 'digispot_representative_page', $oldest, '', 3600 );
		}

		return $post_id === (int) $oldest;
	}

	/**
	 * Emit a standardized Finding. Ergonomic wrapper around Digispot_Finding that
	 * inherits this checker's identity. Checkers should prefer this over
	 * build_result() so every insight carries impact/evidence consistently.
	 *
	 * @param array $args See Digispot_Finding::make(). checker/name/category default
	 *                    to this checker's values.
	 * @return array Canonical result array.
	 */
	protected function finding( array $args ) {
		require_once __DIR__ . '/findings/class-finding.php';
		$args += array(
			'checker'  => $this->id,
			'name'     => $this->name,
			'category' => $this->category,
		);
		return Digispot_Finding::make( $args )->to_result();
	}

	/**
	 * Did we actually extract meaningful content for this post?
	 *
	 * Returns 'high' when we saw the real rendered page or have substantive
	 * text; 'low' when extraction likely failed (empty builder fallback, raw
	 * shortcode residue, near-empty text). Content-dependent checkers pass this
	 * to build_result() so the UI can flag uncertainty instead of a false score.
	 *
	 * @param int $post_id
	 * @return string 'high' | 'low'
	 */
	public function content_confidence( $post_id ) {
		// We saw the real page → high confidence.
		if ( '' !== $this->get_rendered_page_html( $post_id ) ) {
			return 'high';
		}

		$text = $this->get_post_content( $post_id );

		// Unexpanded builder shortcodes or near-empty text → low confidence.
		if ( '' === trim( $text ) || preg_match( '/\[(?:et_pb_|vc_row|fusion_)/i', $text ) ) {
			return 'low';
		}

		return mb_strlen( trim( $text ) ) < 60 ? 'low' : 'high';
	}

	/**
	 * Fetch the fully-rendered HTML of the post's public URL — what a browser and
	 * Googlebot actually see (theme template, header/footer, builder output, the
	 * theme-rendered H1). This is the accurate source for cross-theme analysis.
	 *
	 * Cached per post for 1 hour and invalidated on edit (see async handler).
	 * Returns '' on failure; callers MUST treat '' as "could not fetch" and fall
	 * back to content extraction.
	 *
	 * The HTML source is abstracted via the 'digispot_rendered_html' filter so
	 * Digispot Cloud can supply rendered HTML later without touching checkers.
	 *
	 * @param int $post_id Post ID
	 * @return string Rendered HTML, or '' if unavailable.
	 */
	protected function get_rendered_page_html( $post_id ) {
		$post_id = (int) $post_id;

		// Per-request memo: this is called ~20+ times per post across checkers
		// and base helpers. The transient avoids re-FETCHING, but this avoids
		// re-reading the transient (a DB round-trip) on every call within a run.
		static $memo = array();
		if ( array_key_exists( $post_id, $memo ) ) {
			return $memo[ $post_id ];
		}

		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return $memo[ $post_id ] = '';
		}

		// Allow an external source (e.g. Digispot Cloud) to supply rendered HTML.
		$external = apply_filters( 'digispot_rendered_html', null, $post_id );
		if ( is_string( $external ) && '' !== $external ) {
			return $memo[ $post_id ] = $external;
		}

		$cache_key = 'digispot_rendered_' . $post_id;
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $memo[ $post_id ] = is_string( $cached ) ? $cached : '';
		}

		$url = get_permalink( $post_id );
		if ( ! $url ) {
			return $memo[ $post_id ] = '';
		}

		$html = $this->http_get_html( $url );

		// The public URL can be unreachable from the server itself (reverse
		// proxies, container port mapping, load balancers). Fall back to a
		// loopback request that preserves the Host header so WordPress still
		// resolves the right page.
		if ( '' === $html ) {
			$html = $this->http_get_html_loopback( $url );
		}

		if ( '' === $html ) {
			// Briefly cache the failure so a broken URL isn't hammered every run.
			set_transient( $cache_key, '', 5 * MINUTE_IN_SECONDS );
			return $memo[ $post_id ] = '';
		}

		set_transient( $cache_key, $html, HOUR_IN_SECONDS );
		return $memo[ $post_id ] = $html;
	}

	/**
	 * GET a URL and return its HTML body, or '' on any non-200 / error.
	 *
	 * @param string $url
	 * @return string
	 */
	private function http_get_html( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 5,
				'user-agent'  => 'DigispotSEO/1.0 (+rendered-audit)',
				'sslverify'   => digispot_ai_sslverify(), // Self-signed certs only tolerated on local/dev.
				'headers'     => array( 'Accept' => 'text/html' ),
			)
		);

		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return '';
		}
		$body = wp_remote_retrieve_body( $response );
		return is_string( $body ) ? $body : '';
	}

	/**
	 * Loopback fetch: request 127.0.0.1 with the original Host header so a site
	 * whose public URL isn't routable from the server still renders correctly.
	 *
	 * @param string $url Original permalink.
	 * @return string
	 */
	private function http_get_html_loopback( $url ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = ! empty( $parts['scheme'] ) ? $parts['scheme'] : 'http';
		$path   = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

		// Preserve the full public host header INCLUDING any non-standard port,
		// so the virtual host and WordPress home URL still resolve to the right
		// site. The public port (e.g. 8000) is an external mapping and is NOT
		// where the server actually listens internally — so we connect to
		// loopback on the scheme's default port and only carry the port in the
		// Host header.
		$host_header = $parts['host'];
		if ( ! empty( $parts['port'] ) ) {
			$host_header .= ':' . $parts['port'];
		}

		$loop = $scheme . '://127.0.0.1' . $path;

		$response = wp_remote_get(
			$loop,
			array(
				'timeout'     => 15,
				'redirection' => 5,
				'user-agent'  => 'DigispotSEO/1.0 (+rendered-audit)',
				'sslverify'   => digispot_ai_sslverify(),
				'headers'     => array(
					'Accept' => 'text/html',
					'Host'   => $host_header, // Preserve vhost routing (with port).
				),
			)
		);

		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return '';
		}
		$body = wp_remote_retrieve_body( $response );
		return is_string( $body ) ? $body : '';
	}

	/**
	 * Probe HTTP status code for a URL using HEAD with loopback fallback.
	 *
	 * @param string $url Target URL.
	 * @param int    $timeout Timeout in seconds.
	 * @return int HTTP status code (e.g. 200, 301, 404, 410, 500) or 0 on connection failure.
	 */
	protected function http_probe_status( $url, $timeout = 5 ) {
		$args = array(
			'timeout'     => $timeout,
			'redirection' => 5,
			'user-agent'  => 'DigispotSEO/1.0 (+link-checker)',
			'sslverify'   => digispot_ai_sslverify(),
		);

		$response = wp_remote_head( $url, $args );
		if ( ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 400 ) {
				return $code;
			}
			// HEAD 4xx (except clear gone) often means method disallowed — retry GET.
			if ( $code >= 400 && 404 !== $code && 410 !== $code ) {
				$get_args            = $args;
				$get_args['headers'] = array( 'Range' => 'bytes=0-1024' );
				$get_response        = wp_remote_get( $url, $get_args );
				if ( ! is_wp_error( $get_response ) ) {
					return (int) wp_remote_retrieve_response_code( $get_response );
				}
			}
			return $code;
		}

		// Direct request failed (e.g. port mapping / container localhost / loopback).
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return 0;
		}

		$scheme      = ! empty( $parts['scheme'] ) ? $parts['scheme'] : 'http';
		$path        = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		$host_header = $parts['host'];
		if ( ! empty( $parts['port'] ) ) {
			$host_header .= ':' . $parts['port'];
		}

		$loop = $scheme . '://127.0.0.1' . $path;
		$args['headers'] = array( 'Host' => $host_header );

		$response = wp_remote_head( $loop, $args );
		if ( ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 400 ) {
				return $code;
			}
			// Same GET retry as the direct path (HEAD 405/403/etc.).
			if ( $code >= 400 && 404 !== $code && 410 !== $code ) {
				$get_args                     = $args;
				$get_args['headers']['Range'] = 'bytes=0-1024';
				$get_response                 = wp_remote_get( $loop, $get_args );
				if ( ! is_wp_error( $get_response ) ) {
					return (int) wp_remote_retrieve_response_code( $get_response );
				}
			}
			return $code;
		}

		// If HEAD fails entirely, try a lightweight GET fallback.
		$get_args                     = $args;
		$get_args['headers']['Range'] = 'bytes=0-1024';
		$response                     = wp_remote_get( $loop, $get_args );
		if ( ! is_wp_error( $response ) ) {
			return (int) wp_remote_retrieve_response_code( $response );
		}

		return 0;
	}

	/**
	 * Narrow rendered HTML to the main content region (<main>/<article>) so
	 * checkers analyze the page body without header/nav/footer noise. Falls back
	 * to the full HTML when no main region is found.
	 *
	 * @param string $html Rendered HTML.
	 * @return string Main-region HTML, or the full HTML, or ''.
	 */
	protected function extract_main_region( $html ) {
		if ( '' === $html ) {
			return '';
		}
		if ( preg_match( '/<main\b[^>]*>(.*?)<\/main>/is', $html, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '/<article\b[^>]*>(.*?)<\/article>/is', $html, $m ) ) {
			return $m[1];
		}
		return $html;
	}

	/**
	 * Remove Divi / WPBakery shortcode tokens from text.
	 *
	 * WordPress's strip_shortcodes() only removes shortcodes that are registered
	 * — when the builder plugin isn't active, tokens like [et_pb_section] or
	 * [vc_row] survive and would be miscounted as words. This regex strips those
	 * builder tokens regardless of registration, leaving the inner text intact.
	 *
	 * @param string $content
	 * @return string
	 */
	protected function strip_builder_shortcodes( $content ) {
		// Drop opening/closing builder shortcode tags but keep inner content.
		$content = preg_replace( '/\[\/?(?:et_pb_|vc_|fusion_)[^\]]*\]/i', ' ', $content );
		// Also run core stripping for any genuinely-registered shortcodes.
		return strip_shortcodes( (string) $content );
	}

	/**
	 * Get post content for analysis
	 *
	 * Supports multiple page builders: Gutenberg, Elementor, Divi, WPBakery, Beaver Builder, Classic Editor
	 *
	 * @param int $post_id Post ID
	 * @return string Post content
	 */
	protected function get_post_content( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}

		// Detect page builder and use appropriate content extraction
		$builder = $this->detect_page_builder( $post_id, $post );

		switch ( $builder ) {
			case 'elementor':
				$content = $this->get_elementor_content( $post_id );
				break;

			case 'beaver-builder':
				$content = $this->get_beaver_builder_content( $post_id );
				break;

			case 'divi':
			case 'wpbakery':
				// Shortcode builders are unreliable via the_content in the cron
				// context (builder framework not fully booted). Prefer the real
				// rendered page; fall back to the content pipeline. In BOTH cases
				// strip any unexpanded [et_pb_*]/[vc_*] tokens so word/readability
				// analysis isn't polluted by raw markup (a clean undercount beats
				// counting shortcode tokens as words).
				$rendered = $this->get_rendered_page_html( $post_id );
				$content  = '' !== $rendered
					? $this->extract_main_region( $rendered )
					: $this->get_rendered_content( $post );
				$content  = $this->strip_builder_shortcodes( $content );
				break;

			default:
				// WordPress rendering pipeline: Gutenberg blocks, Classic Editor.
				$content = $this->get_rendered_content( $post );
		}

		// Strip HTML tags for text analysis
		$content = wp_strip_all_tags( $content );

		// When the rendered page WASN'T authoritative, supplement with structured
		// sources the post body misses (WooCommerce short description, ACF fields).
		// Skip when rendered HTML was available — that text is already counted.
		if ( '' === $this->get_rendered_page_html( $post_id ) ) {
			require_once __DIR__ . '/lib/class-content-extractor.php';
			$extra = Digispot_Content_Extractor::supplemental_text( (int) $post_id );
			if ( '' !== $extra ) {
				$content = trim( $content . ' ' . $extra );
			}
		}

		return trim( $content );
	}

	/**
	 * Detect which page builder is being used
	 *
	 * @param int     $post_id Post ID
	 * @param WP_Post $post    Post object
	 * @return string Builder name or 'default'
	 */
	protected function detect_page_builder( $post_id, $post ) {
		// Elementor - checks for builder mode meta
		if ( get_post_meta( $post_id, '_elementor_edit_mode', true ) === 'builder' ) {
			return 'elementor';
		}

		// Beaver Builder - checks for enabled meta
		if ( get_post_meta( $post_id, '_fl_builder_enabled', true ) ) {
			return 'beaver-builder';
		}

		// Divi - builder meta flag or et_pb_ shortcodes in content.
		if ( get_post_meta( $post_id, '_et_pb_use_builder', true ) === 'on'
			|| ( $post && strpos( (string) $post->post_content, '[et_pb_' ) !== false ) ) {
			return 'divi';
		}

		// WPBakery (Visual Composer) - vc_row shortcodes in content.
		if ( $post && strpos( (string) $post->post_content, '[vc_row' ) !== false ) {
			return 'wpbakery';
		}

		return 'default';
	}

	/**
	 * Get rendered content using WordPress content filters
	 *
	 * Handles: Gutenberg blocks, Divi shortcodes, WPBakery shortcodes, Classic Editor
	 *
	 * @param WP_Post $post Post object
	 * @return string Rendered content
	 */
	protected function get_rendered_content( $post ) {
		// Use WordPress content rendering pipeline
		// This processes shortcodes, blocks, and applies all content filters
		setup_postdata( $post );
		$content = apply_filters( 'the_content', $post->post_content );
		wp_reset_postdata();

		return $content;
	}

	/**
	 * Get Elementor page content
	 *
	 * @param int $post_id Post ID
	 * @return string Elementor content
	 */
	protected function get_elementor_content( $post_id ) {
		// Check if Elementor is active
		if ( ! did_action( 'elementor/loaded' ) ) {
			// Elementor not loaded, fallback to post_content
			$post = get_post( $post_id );
			return $this->get_rendered_content( $post );
		}

		// Try to get Elementor instance
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			$post = get_post( $post_id );
			return $this->get_rendered_content( $post );
		}

		try {
			$elementor = \Elementor\Plugin::instance();
			$document  = $elementor->documents->get( $post_id );

			if ( ! $document ) {
				// Document not found, fallback
				$post = get_post( $post_id );
				return $this->get_rendered_content( $post );
			}

			// Get builder content from Elementor
			$content = $elementor->frontend->get_builder_content_for_display( $post_id );

			return $content ? $content : '';
		} catch ( Exception $e ) {
			// Elementor error, fallback to post_content
			$post = get_post( $post_id );
			return $this->get_rendered_content( $post );
		}
	}

	/**
	 * Get Beaver Builder page content
	 *
	 * @param int $post_id Post ID
	 * @return string Beaver Builder content
	 */
	protected function get_beaver_builder_content( $post_id ) {
		// Check if Beaver Builder is active
		if ( ! class_exists( 'FLBuilder' ) ) {
			// Beaver Builder not active, fallback
			$post = get_post( $post_id );
			return $this->get_rendered_content( $post );
		}

		try {
			// Get rendered Beaver Builder content
			$content = \FLBuilder::render_content_by_id( $post_id );

			return $content ? $content : '';
		} catch ( Exception $e ) {
			// Beaver Builder error, fallback
			$post = get_post( $post_id );
			return $this->get_rendered_content( $post );
		}
	}

	/**
	 * Get effective meta title
	 *
	 * @param int $post_id Post ID
	 * @return string Meta title
	 */
	protected function get_meta_title( $post_id ) {
		$meta_title = get_post_meta( $post_id, '_digispot_meta_title', true );

		if ( ! empty( $meta_title ) ) {
			return $meta_title;
		}

		// Fallback to post title
		$post = get_post( $post_id );
		return $post ? $post->post_title : '';
	}

	/**
	 * Get effective meta description
	 *
	 * @param int $post_id Post ID
	 * @return string Meta description
	 */
	protected function get_meta_description( $post_id ) {
		$meta_description = get_post_meta( $post_id, '_digispot_meta_description', true );

		if ( ! empty( $meta_description ) ) {
			return $meta_description;
		}

		// Fallback to excerpt or trimmed content
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}

		if ( ! empty( $post->post_excerpt ) ) {
			return $post->post_excerpt;
		}

		$content = $this->get_post_content( $post_id );
		return wp_trim_words( $content, 30, '...' );
	}

	/**
	 * Get focus keyword
	 *
	 * @param int $post_id Post ID
	 * @return string Focus keyword
	 */
	protected function get_focus_keyword( $post_id ) {
		return get_post_meta( $post_id, '_digispot_focus_keyword', true );
	}

	/**
	 * Get secondary (additional) focus keywords.
	 *
	 * Stored as a JSON array in `_digispot_secondary_keywords`. These are
	 * tracked for coverage but do NOT affect the primary keyword score (the
	 * primary keyword drives scoring, mirroring how Rank Math treats additional
	 * keywords). Returns a de-duplicated list excluding the primary keyword.
	 *
	 * @param int $post_id Post ID.
	 * @return string[] Secondary keywords.
	 */
	protected function get_secondary_keywords( $post_id ) {
		$raw = get_post_meta( $post_id, '_digispot_secondary_keywords', true );

		if ( is_array( $raw ) ) {
			$list = $raw;
		} elseif ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$list    = is_array( $decoded ) ? $decoded : preg_split( '/\s*,\s*/', $raw );
		} else {
			$list = array();
		}

		$primary = strtolower( trim( (string) $this->get_focus_keyword( $post_id ) ) );
		$out     = array();
		foreach ( (array) $list as $kw ) {
			$kw = trim( (string) $kw );
			if ( '' === $kw || strtolower( $kw ) === $primary ) {
				continue;
			}
			$out[ strtolower( $kw ) ] = $kw; // de-dupe case-insensitively, keep first casing
		}

		return array_values( $out );
	}

	/**
	 * Count words in text
	 *
	 * @param string $text Text to count
	 * @return int Word count
	 */
	protected function word_count( $text ) {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return 0;
		}

		// Same counter as keyword density (CJK-aware) so evidence matches math.
		require_once __DIR__ . '/lib/class-keyword-matcher.php';
		return Digispot_Keyword_Matcher::word_count( $text );
	}

	/**
	 * Count sentences in text
	 *
	 * @param string $text Text to analyze
	 * @return int Sentence count
	 */
	protected function sentence_count( $text ) {
		$text = trim( $text );
		if ( empty( $text ) ) {
			return 0;
		}

		// Count sentences (periods, exclamation marks, question marks)
		$count = preg_match_all( '/[.!?]+/', $text, $matches );
		return max( 1, $count );
	}

	/**
	 * Extract headings from content
	 *
	 * Extracts headings from rendered content (supports all page builders)
	 *
	 * @param int $post_id Post ID
	 * @return array Headings by level
	 */
	protected function get_headings( $post_id ) {
		// Always return the full keyed shape so callers can safely access
		// $headings['h1']..['h6'] without an isset() guard (a missing post
		// previously returned a bare array(), causing TypeErrors downstream).
		$empty = array(
			'h1' => array(),
			'h2' => array(),
			'h3' => array(),
			'h4' => array(),
			'h5' => array(),
			'h6' => array(),
		);

		$post = get_post( $post_id );
		if ( ! $post ) {
			return $empty;
		}

		// Prefer the REAL rendered page so the theme-rendered H1 is seen. Most
		// themes render the post title as the page H1 in the template (not in
		// content), so content-only extraction reports a false "missing H1".
		// Scope to the main region to avoid counting nav/footer headings. Fall
		// back to content extraction when the page can't be fetched.
		$rendered = $this->get_rendered_page_html( $post_id );
		if ( '' !== $rendered ) {
			$content = $this->extract_main_region( $rendered );
		} else {
			$builder = $this->detect_page_builder( $post_id, $post );
			switch ( $builder ) {
				case 'elementor':
					$content = $this->get_elementor_content( $post_id );
					break;

				case 'beaver-builder':
					$content = $this->get_beaver_builder_content( $post_id );
					break;

				default:
					$content = $this->get_rendered_content( $post );
			}
		}

		$headings = array(
			'h1' => array(),
			'h2' => array(),
			'h3' => array(),
			'h4' => array(),
			'h5' => array(),
			'h6' => array(),
		);

		// Extract headings from RENDERED HTML
		for ( $i = 1; $i <= 6; $i++ ) {
			preg_match_all( "/<h{$i}[^>]*>(.*?)<\/h{$i}>/is", $content, $matches );
			if ( ! empty( $matches[1] ) ) {
				$headings[ "h{$i}" ] = array_map( 'wp_strip_all_tags', $matches[1] );
			}
		}

		return $headings;
	}

	/**
	 * Calculate keyword density
	 *
	 * @param string $keyword Keyword to check
	 * @param string $text    Text to analyze
	 * @return float Density percentage
	 */
	protected function calculate_keyword_density( $keyword, $text ) {
		require_once __DIR__ . '/lib/class-keyword-matcher.php';
		return Digispot_Keyword_Matcher::density( (string) $keyword, (string) $text );
	}

	/**
	 * Check if keyword appears in text
	 *
	 * @param string $keyword Keyword to check
	 * @param string $text    Text to search
	 * @return bool True if keyword found
	 */
	protected function keyword_in_text( $keyword, $text ) {
		// Word-boundary + inflection-tolerant (consistent with density). Replaces
		// the old substring match where "cat" matched "category".
		require_once __DIR__ . '/lib/class-keyword-matcher.php';
		return Digispot_Keyword_Matcher::present( (string) $keyword, (string) $text );
	}

	/**
	 * Get post permalink
	 *
	 * @param int $post_id Post ID
	 * @return string Permalink
	 */
	protected function get_permalink( $post_id ) {
		return get_permalink( $post_id );
	}

	/**
	 * Get canonical URL
	 *
	 * @param int $post_id Post ID
	 * @return string Canonical URL
	 */
	protected function get_canonical_url( $post_id ) {
		$canonical = get_post_meta( $post_id, '_digispot_canonical_url', true );

		if ( ! empty( $canonical ) ) {
			return $canonical;
		}

		return $this->get_permalink( $post_id );
	}

	/**
	 * Get OG image
	 *
	 * @param int $post_id Post ID
	 * @return string OG image URL
	 */
	protected function get_og_image( $post_id ) {
		$og_image = get_post_meta( $post_id, '_digispot_og_image', true );

		if ( ! empty( $og_image ) ) {
			return $og_image;
		}

		// Fallback to featured image
		if ( has_post_thumbnail( $post_id ) ) {
			return get_the_post_thumbnail_url( $post_id, 'full' );
		}

		return '';
	}

	/**
	 * Get schema markup
	 *
	 * @param int $post_id Post ID
	 * @return string Schema JSON-LD
	 */
	protected function get_schema_markup( $post_id ) {
		// The page-schemas table is the live store every editing surface writes to
		// (metabox, Quick Edit, Bulk Editor). Reading only the legacy meta made the
		// audit report "missing schema" for pages that were correctly configured.
		if ( class_exists( 'Digispot_Page_Schema_Manager' ) ) {
			$config = Digispot_Page_Schema_Manager::get_page_schema_with_fallback( $post_id );

			if ( $config ) {
				if ( ! empty( $config['schema_json'] ) ) {
					return wp_json_encode( $config['schema_json'] );
				}

				// auto_generate pages have no stored JSON but do emit schema.
				if ( ! empty( $config['auto_generate'] ) ) {
					$generated = Digispot_Page_Schema_Manager::auto_generate_schema( $post_id );
					if ( $generated ) {
						return wp_json_encode( $generated );
					}
				}
			}
		}

		return get_post_meta( $post_id, '_digispot_schema_markup', true );
	}

	/**
	 * Check if a URL has an active redirect in Digispot redirects table
	 *
	 * @param string $url Full URL or path
	 * @return array|false Redirect data or false if no redirect
	 */
	protected function get_redirect_for_url( $url ) {
		// Parse URL to get path
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! $path ) {
			$path = $url;
		}

		// Normalize path (remove trailing slash except for root)
		$path = rtrim( $path, '/' );
		if ( empty( $path ) ) {
			$path = '/';
		}

		global $wpdb;
		$table_name = $wpdb->prefix . 'digispot_redirects';

		// Check if table exists (secure)
		if ( ! Digispot_Database_Helper::table_exists( $table_name ) ) {
			return false;
		}

		// Secure query with validated table name
		$redirect = Digispot_Database_Helper::safe_get_row(
			"SELECT id, old_url, new_url, redirect_type, hits
			 FROM %i
			 WHERE (old_url = %s OR old_url = %s)
			   AND status = 'active'
			 LIMIT 1",
			$table_name,
			array( $path, $path . '/' )
		);

		if ( ! $redirect || is_wp_error( $redirect ) ) {
			return false;
		}

		return array(
			'id'          => $redirect->id,
			'source'      => $redirect->old_url,
			'destination' => $redirect->new_url,
			'type'        => $redirect->redirect_type,
			'hits'        => $redirect->hits,
			'managed_by'  => 'digispot',
		);
	}

	/**
	 * Follow redirect chain to final destination
	 *
	 * @param string $url Starting URL
	 * @param int    $max_depth Maximum chain depth (default 10)
	 * @return array Chain data
	 */
	protected function follow_redirect_chain( $url, $max_depth = 10 ) {
		$chain       = array();
		$current_url = $url;
		$visited     = array();

		for ( $i = 0; $i < $max_depth; $i++ ) {
			// Prevent infinite loops
			if ( in_array( $current_url, $visited, true ) ) {
				return array(
					'has_redirects' => ! empty( $chain ),
					'chain_length'  => count( $chain ),
					'final_url'     => $current_url,
					'chain'         => $chain,
					'loop_detected' => true,
				);
			}

			$visited[] = $current_url;

			// Check for redirect
			$redirect = $this->get_redirect_for_url( $current_url );

			if ( ! $redirect ) {
				// No more redirects, we've reached the end
				break;
			}

			$chain[] = array(
				'from' => $current_url,
				'to'   => $redirect['destination'],
				'type' => $redirect['type'],
				'step' => $i + 1,
			);

			// Move to next URL in chain
			$current_url = $redirect['destination'];
		}

		return array(
			'has_redirects' => ! empty( $chain ),
			'chain_length'  => count( $chain ),
			'final_url'     => $current_url,
			'chain'         => $chain,
			'loop_detected' => false,
		);
	}

	/**
	 * Get all redirects pointing TO a specific URL
	 *
	 * @param string $url Destination URL
	 * @return array Redirects pointing to this URL
	 */
	protected function get_redirects_to_url( $url ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'digispot_redirects';

		// Check if table exists (secure)
		if ( ! Digispot_Database_Helper::table_exists( $table_name ) ) {
			return array();
		}

		// Parse URL to get path for exact matching
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! $path ) {
			$path = $url;
		}
		$path = rtrim( $path, '/' );
		if ( empty( $path ) ) {
			$path = '/';
		}

		// Secure query with exact match (not LIKE to prevent false positives)
		$results = Digispot_Database_Helper::safe_get_results(
			"SELECT old_url, new_url, redirect_type, hits
			 FROM %i
			 WHERE (new_url = %s OR new_url = %s) AND status = 'active'",
			$table_name,
			array( $path, $path . '/' )
		);

		if ( is_wp_error( $results ) ) {
			return array();
		}

		return $results ? $results : array();
	}

	/**
	 * Detect competing redirect plugins
	 *
	 * @return array Detected plugins with their configurations
	 */
	protected function detect_redirect_plugins() {
		global $wpdb;

		$competitors = array();

		// 1. Redirection plugin
		$redirection_table = $wpdb->prefix . 'redirection_items';
		if ( Digispot_Database_Helper::table_exists( $redirection_table ) ) {
			$count = Digispot_Database_Helper::safe_get_var(
				"SELECT COUNT(*) FROM %i WHERE status = 'enabled'",
				$redirection_table
			);
			if ( $count > 0 && ! is_wp_error( $count ) ) {
				$competitors[] = array(
					'name'             => 'Redirection',
					'slug'             => 'redirection',
					'table'            => $redirection_table,
					'active_redirects' => intval( $count ),
					'priority'         => 9,
					'conflict_risk'    => 'medium',
				);
			}
		}

		// 2. Simple 301 Redirects
		$simple_redirects = get_option( '301_redirects', array() );
		if ( ! empty( $simple_redirects ) && is_array( $simple_redirects ) ) {
			$competitors[] = array(
				'name'             => 'Simple 301 Redirects',
				'slug'             => 'simple-301-redirects',
				'storage'          => 'options',
				'active_redirects' => count( $simple_redirects ),
				'priority'         => 1,
				'conflict_risk'    => 'high', // Same priority as Digispot!
			);
		}

		// 3. Rank Math redirections
		$rankmath_table = $wpdb->prefix . 'rank_math_redirections';
		if ( Digispot_Database_Helper::table_exists( $rankmath_table ) ) {
			$count = Digispot_Database_Helper::safe_get_var(
				"SELECT COUNT(*) FROM %i WHERE status = 'active'",
				$rankmath_table
			);
			if ( $count > 0 && ! is_wp_error( $count ) ) {
				$competitors[] = array(
					'name'             => 'Rank Math (Redirects)',
					'slug'             => 'rank-math',
					'table'            => $rankmath_table,
					'active_redirects' => intval( $count ),
					'priority'         => 5,
					'conflict_risk'    => 'low',
				);
			}
		}

		// 4. Yoast SEO Premium
		if ( defined( 'WPSEO_VERSION' ) && defined( 'WPSEO_PREMIUM_PLUGIN_FILE' ) ) {
			$yoast_redirects = get_option( 'wpseo-premium-redirects', array() );
			if ( ! empty( $yoast_redirects ) && is_array( $yoast_redirects ) ) {
				$competitors[] = array(
					'name'             => 'Yoast SEO Premium (Redirects)',
					'slug'             => 'yoast-seo-premium',
					'storage'          => 'options',
					'active_redirects' => count( $yoast_redirects ),
					'priority'         => 1,
					'conflict_risk'    => 'high',
				);
			}
		}

		// 5. Safe Redirect Manager
		if ( post_type_exists( 'redirect_rule' ) ) {
			$count = Digispot_Database_Helper::safe_get_var(
				"SELECT COUNT(*) FROM %i
				 WHERE post_type = 'redirect_rule' AND post_status = 'publish'",
				$wpdb->posts
			);
			if ( $count > 0 ) {
				$competitors[] = array(
					'name'             => 'Safe Redirect Manager',
					'slug'             => 'safe-redirect-manager',
					'storage'          => 'custom_post_type',
					'active_redirects' => intval( $count ),
					'priority'         => 10,
					'conflict_risk'    => 'low',
				);
			}
		}

		return $competitors;
	}

	/**
	 * Check for redirect conflicts on specific URL
	 *
	 * @param string $url URL to check
	 * @return array Conflict details
	 */
	protected function check_redirect_conflicts( $url ) {
		$competitors = $this->detect_redirect_plugins();

		if ( empty( $competitors ) ) {
			return array( 'has_conflicts' => false );
		}

		$conflicts = array();

		foreach ( $competitors as $plugin ) {
			// All detected plugins have active redirects
			if ( $plugin['active_redirects'] > 0 ) {
				$conflicts[] = array(
					'plugin'         => $plugin['name'],
					'priority'       => $plugin['priority'],
					'risk'           => $plugin['conflict_risk'],
					'redirect_count' => $plugin['active_redirects'],
				);
			}
		}

		return array(
			'has_conflicts'  => ! empty( $conflicts ),
			'plugins'        => $conflicts,
			'recommendation' => 'Multiple redirect plugins detected. Ensure only one plugin manages each URL to avoid conflicts.',
		);
	}

	/**
	 * Detect competing SEO plugins that might override meta tags
	 *
	 * @return array List of detected SEO plugins
	 */
	protected function detect_seo_plugin_conflicts() {
		$conflicts = array();

		// Check for Yoast SEO
		if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' ) ) {
			$conflicts[] = array(
				'name'    => 'Yoast SEO',
				'version' => defined( 'WPSEO_VERSION' ) ? WPSEO_VERSION : 'unknown',
				'risk'    => 'high',
				'note'    => 'Yoast SEO will override meta titles, descriptions, and Open Graph tags',
			);
		}

		// Check for Rank Math
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			$conflicts[] = array(
				'name'    => 'Rank Math',
				'version' => defined( 'RANK_MATH_VERSION' ) ? RANK_MATH_VERSION : 'unknown',
				'risk'    => 'high',
				'note'    => 'Rank Math will override meta titles, descriptions, and schema markup',
			);
		}

		// Check for All in One SEO (AIOSEO)
		if ( defined( 'AIOSEO_VERSION' ) || class_exists( 'AIOSEO\Plugin\Plugin' ) ) {
			$conflicts[] = array(
				'name'    => 'All in One SEO',
				'version' => defined( 'AIOSEO_VERSION' ) ? AIOSEO_VERSION : 'unknown',
				'risk'    => 'high',
				'note'    => 'All in One SEO will override meta titles, descriptions, and social tags',
			);
		}

		// Check for The SEO Framework
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'the_seo_framework' ) ) {
			$conflicts[] = array(
				'name'    => 'The SEO Framework',
				'version' => defined( 'THE_SEO_FRAMEWORK_VERSION' ) ? THE_SEO_FRAMEWORK_VERSION : 'unknown',
				'risk'    => 'medium',
				'note'    => 'The SEO Framework may override meta tags depending on configuration',
			);
		}

		return $conflicts;
	}
}
