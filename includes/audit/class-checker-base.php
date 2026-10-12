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
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-source.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/packs.php';

abstract class Digispot_Checker_Base {

	/**
	 * Active audit source for the current run, set by the analyzer via
	 * with_source() before check() is called. Null outside an analyzer run
	 * (e.g. a checker invoked directly by a self-test).
	 *
	 * @var Digispot_Audit_Source|null
	 */
	protected $source = null;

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
	 * Which named pack (SEO, Content, Schema, Social, Performance, …) this
	 * checker's score rolls up into. Defaults to the pack that matches this
	 * checker's legacy category, so every existing checker keeps today's
	 * grouping unless it overrides this method.
	 *
	 * @return string
	 */
	public function pack() {
		return Digispot_Audit_Packs::default_pack_for_category( $this->category );
	}

	/**
	 * 'page' (runs against every audited page) or 'site' (runs once per
	 * site, via Digispot_Site_Auditor, and is excluded from page audits).
	 *
	 * @return string
	 */
	public function scope() {
		return 'page';
	}

	/**
	 * Whether this checker is relevant to a given post (e.g. a Local SEO
	 * checker only applies to location pages). Defaults to true: every
	 * checker applies to every post unless it overrides this.
	 *
	 * @param int $post_id
	 * @return bool
	 */
	public function applies_to( $post_id ) {
		return true;
	}

	/**
	 * Cheap ('fast', reads already-fetched data) or 'network' (makes its own
	 * HTTP request). Informational — lets a caller budget a synchronous run.
	 *
	 * @return string
	 */
	public function cost() {
		return 'fast';
	}

	/**
	 * Whitelisted fix-engine operation id(s) (see includes/fix-engine/operations.php)
	 * that resolve this checker's finding, so the UI can offer a one-click
	 * fix. Empty when there is no automated fix.
	 *
	 * @return string[]
	 */
	public function fix_ops() {
		return array();
	}

	/**
	 * Whether this checker can run against a draft preview: derived from
	 * scope() and cost() rather than declared per checker — a site-scope
	 * checker's result doesn't change with a page draft, and a network-cost
	 * checker must never fire a remote call from the preview path. See
	 * class-seo-analyzer.php::preview(). A checker whose preview behaviour
	 * doesn't follow from scope/cost (none do today) can still override this.
	 *
	 * @return bool
	 */
	public function supports_preview() {
		return 'page' === $this->scope() && 'fast' === $this->cost();
	}

	/**
	 * Server-declared thresholds for the browser's instant (pre-score) hints.
	 * Checkers whose "good" range is a simple length/count band or a keyword
	 * presence check override this so the client can show a cheap hint
	 * without a second rule set. Returns null when the checker has none.
	 *
	 * @return array|null
	 */
	public function instant_rule() {
		return null;
	}

	/**
	 * Bind the audit source for the current run. Fluent so the analyzer can
	 * write `$checker->with_source( $source )->check( $post_id )`.
	 *
	 * @param Digispot_Audit_Source $source
	 * @return $this
	 */
	public function with_source( Digispot_Audit_Source $source ) {
		$this->source = $source;
		return $this;
	}

	/**
	 * The audit source for $post_id: the one bound via with_source() when its
	 * post_id matches, else a lazily-created default (WordPress-reading)
	 * source. The lazy default is a fallback for checkers invoked directly
	 * (self-tests, third-party callers) outside an analyzer run — it is not
	 * shared across checkers, so it does not replace the analyzer's own
	 * fetch-once source during a normal run.
	 *
	 * @param int $post_id
	 * @return Digispot_Audit_Source
	 */
	protected function source( $post_id ) {
		$post_id = (int) $post_id;
		if ( $this->source instanceof Digispot_Audit_Source && $this->source->post_id() === $post_id ) {
			return $this->source;
		}
		return new Digispot_Audit_Source( $post_id );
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
		$fix_ops = $this->fix_ops();
		if ( $fix_ops && is_array( $data ) ) {
			$data['fix_ops'] = $fix_ops;
		}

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
			// Second axis on top of category — see includes/audit/packs.php.
			'pack'           => $this->pack(),
			'scope'          => $this->scope(),
		);
	}

	/**
	 * Determine if a post is the representative page for the entire site.
	 * Delegates to Digispot_Site_Auditor, which now runs scope='site'
	 * checkers exactly once per audit run (against this page) instead of
	 * every checker re-deriving "am I the one page that should report a
	 * site-wide issue" on every page load.
	 *
	 * @deprecated 1.0.1 No internal callers left — every scope='site' checker
	 *             now reads the site directly (Digispot_Site_Probe for
	 *             anything over HTTP, a plain get_option()/table read
	 *             otherwise), and Digispot_Site_Auditor::run() runs every
	 *             site-scope checker unconditionally rather than gating on
	 *             "am I the representative page". Kept as a protected method
	 *             for any external/legacy caller; do not add new call sites —
	 *             use Digispot_Site_Probe / class-page-role.php instead.
	 * @param int $post_id Post ID
	 * @return bool True if this is the designated representative page
	 */
	protected function is_representative_page( $post_id ) {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-site-auditor.php';
		return (int) $post_id === Digispot_Site_Auditor::representative_post_id();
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
		$result = Digispot_Finding::make( $args )->to_result();

		// Second axis on top of category — see includes/audit/packs.php.
		$result['pack']  = $this->pack();
		$result['scope'] = $this->scope();

		$fix_ops = $this->fix_ops();
		if ( $fix_ops ) {
			$result['data']['fix_ops'] = $fix_ops;
		}

		return $result;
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
		if ( '' !== $this->source( $post_id )->rendered_html() ) {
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
		return $this->source( $post_id )->rendered_html();
	}

	/**
	 * The rendered page's main-content region, falling back to the post's own
	 * content when there's no rendered page to extract from (draft preview,
	 * fetch failure). The common first step for most B3+ checkers.
	 *
	 * @param int $post_id Post ID
	 * @return string
	 */
	protected function main_html( $post_id ) {
		$html = $this->extract_main_region( $this->get_rendered_page_html( $post_id ) );
		if ( '' === $html ) {
			$html = $this->get_post_content( $post_id );
		}
		return $html;
	}

	/**
	 * Standard "doesn't apply here" finding: info, full score, excluded from
	 * scoring and folded into the SPA's "n checks don't apply" line.
	 *
	 * @param string $message
	 * @param array  $extra Additional finding args (e.g. 'confidence').
	 * @return array
	 */
	protected function not_applicable( $message, array $extra = array() ) {
		return $this->finding( $extra + array(
			'severity'           => 'info',
			'score'              => 100,
			'exclude_from_score' => true,
			'skipped'            => true,
			'message'            => $message,
		) );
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

		// Another host (an author-supplied image or link) goes through the safe
		// HTTP API: no private or loopback addresses, also after redirects.
		$host     = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$own_host = '' !== $host && strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === $host;
		$head     = $own_host ? 'wp_remote_head' : 'wp_safe_remote_head';
		$get      = $own_host ? 'wp_remote_get' : 'wp_safe_remote_get';

		$response = $head( $url, $args );
		if ( ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 400 ) {
				return $code;
			}
			// HEAD 4xx (except clear gone) often means method disallowed — retry GET.
			if ( $code >= 400 && 404 !== $code && 410 !== $code ) {
				$get_args            = $args;
				$get_args['headers'] = array( 'Range' => 'bytes=0-1024' );
				$get_response        = $get( $url, $get_args );
				if ( ! is_wp_error( $get_response ) ) {
					return (int) wp_remote_retrieve_response_code( $get_response );
				}
			}
			return $code;
		}

		// Direct request failed (e.g. port mapping / container localhost / loopback).
		// Only this site's own address is retried through the loopback.
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || ! $own_host ) {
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
	 * Narrow rendered HTML to the main content region. One-line delegate — the
	 * implementation lives on Digispot_Audit_Source (public static), which
	 * needs the same logic for its own content_html() composition.
	 *
	 * @param string $html Rendered HTML.
	 * @return string Main-region HTML, or the full HTML, or ''.
	 */
	protected function extract_main_region( $html ) {
		return Digispot_Audit_Source::extract_main_region( $html );
	}

	/**
	 * Remove Divi / WPBakery / Fusion shortcode tokens from text. One-line
	 * delegate — see extract_main_region().
	 *
	 * @param string $content
	 * @return string
	 */
	protected function strip_builder_shortcodes( $content ) {
		return Digispot_Audit_Source::strip_builder_shortcodes( $content );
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
		$source = $this->source( $post_id );

		// Strip HTML tags for text analysis. content_html() is builder-aware
		// (Elementor/Beaver/Divi/WPBakery) — see Digispot_Audit_Source.
		$content = wp_strip_all_tags( $source->content_html() );

		// When there is no real live page, supplement with structured sources
		// the post body misses (WooCommerce short description, ACF fields).
		// Skip when a live page backs this source — that text is already
		// counted (has_live_page(), not a raw rendered_html() === '' check,
		// because Digispot_Preview_Source::rendered_html() always returns a
		// composed document — donor or skeleton — never '').
		if ( ! $source->has_live_page() ) {
			$extra = $source->supplemental_text();
			if ( '' !== $extra ) {
				$content = trim( $content . ' ' . $extra );
			}
		}

		return trim( $content );
	}

	/**
	 * Detect which page builder is being used. One-line delegate — the
	 * implementation lives on Digispot_Audit_Source::builder_for() (single
	 * source of truth, also used by the metabox and the Gutenberg live-score
	 * bootstrap); $post_id is unused (kept for call-site compatibility).
	 *
	 * @param int     $post_id Post ID (unused).
	 * @param WP_Post $post    Post object
	 * @return string Builder name or 'default'
	 */
	protected function detect_page_builder( $post_id, $post ) {
		return Digispot_Audit_Source::builder_for( $post ) ?: 'default';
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
	 * Get effective meta title
	 *
	 * @param int $post_id Post ID
	 * @return string Meta title
	 */
	protected function get_meta_title( $post_id ) {
		$source     = $this->source( $post_id );
		$meta_title = $source->meta( '_digispot_meta_title' );

		if ( ! empty( $meta_title ) ) {
			return $meta_title;
		}

		// Fallback to post title
		$post = $source->post();
		return $post ? $post->post_title : '';
	}

	/**
	 * Get effective meta description
	 *
	 * @param int $post_id Post ID
	 * @return string Meta description
	 */
	protected function get_meta_description( $post_id ) {
		$source           = $this->source( $post_id );
		$meta_description = $source->meta( '_digispot_meta_description' );

		if ( ! empty( $meta_description ) ) {
			return $meta_description;
		}

		// Fallback to excerpt or trimmed content
		$post = $source->post();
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
		return $this->source( $post_id )->meta( '_digispot_focus_keyword' );
	}

	/**
	 * Get secondary (additional) focus keywords.
	 *
	 * Stored as a JSON array in `_digispot_secondary_keywords`. These are
	 * tracked for coverage but do NOT affect the primary keyword score (the
	 * primary keyword alone drives scoring). Returns a de-duplicated list excluding the primary keyword.
	 *
	 * @param int $post_id Post ID.
	 * @return string[] Secondary keywords.
	 */
	protected function get_secondary_keywords( $post_id ) {
		$raw = $this->source( $post_id )->meta( '_digispot_secondary_keywords' );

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

		$source = $this->source( $post_id );
		$post   = $source->post();
		if ( ! $post ) {
			return $empty;
		}

		// Prefer the REAL rendered page so the theme-rendered H1 is seen. Most
		// themes render the post title as the page H1 in the template (not in
		// content), so content-only extraction reports a false "missing H1".
		// Scope to the main region to avoid counting nav/footer headings. Fall
		// back to the builder-aware content pipeline when the page can't be fetched.
		$rendered = $source->rendered_html();
		$content  = '' !== $rendered ? $this->extract_main_region( $rendered ) : $source->content_html();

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
		return $this->source( $post_id )->permalink();
	}

	/**
	 * Get canonical URL
	 *
	 * @param int $post_id Post ID
	 * @return string Canonical URL
	 */
	protected function get_canonical_url( $post_id ) {
		$canonical = $this->source( $post_id )->meta( '_digispot_canonical_url' );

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
		$source   = $this->source( $post_id );
		$og_image = $source->meta( '_digispot_og_image' );

		if ( ! empty( $og_image ) ) {
			return $og_image;
		}

		// Fallback to featured image. wp_get_attachment_image_url() (not
		// get_the_post_thumbnail_url(), which expects a POST id and re-derives
		// the thumbnail id itself) takes the attachment id directly, so the
		// preview's overridden thumbnail_id() is honoured. Core's
		// get_the_post_thumbnail_url() runs the result through the
		// 'post_thumbnail_url' filter — applied here too so a site that hooks
		// it (e.g. to serve a CDN URL) keeps seeing the same value it did
		// before this helper was routed through the source.
		$thumbnail_id = $source->thumbnail_id();
		if ( $thumbnail_id ) {
			$url = wp_get_attachment_image_url( $thumbnail_id, 'full' );
			$url = apply_filters( 'post_thumbnail_url', $url ? $url : false, $source->post(), 'full' );
			return $url ? $url : '';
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
		$source = $this->source( $post_id );
		if ( class_exists( 'Digispot_Page_Schema_Manager' ) ) {
			$config = $source->schema_config();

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
	 * Risk/note/version-constant metadata for each name
	 * digispot_other_seo_plugins_active() can return.
	 */
	const SEO_PLUGIN_CONFLICT_TABLE = array(
		'Yoast SEO'         => array(
			'risk'             => 'high',
			'note'             => 'Yoast SEO will override meta titles, descriptions, and Open Graph tags',
			'version_constant' => 'WPSEO_VERSION',
		),
		'Rank Math'         => array(
			'risk'             => 'high',
			'note'             => 'Rank Math will override meta titles, descriptions, and schema markup',
			'version_constant' => 'RANK_MATH_VERSION',
		),
		'All in One SEO'    => array(
			'risk'             => 'high',
			'note'             => 'All in One SEO will override meta titles, descriptions, and social tags',
			'version_constant' => 'AIOSEO_VERSION',
		),
		'SEOPress'          => array(
			'risk'             => 'high',
			'note'             => 'SEOPress will override meta titles, descriptions, and social tags',
			'version_constant' => 'SEOPRESS_VERSION',
		),
		'The SEO Framework' => array(
			'risk'             => 'medium',
			'note'             => 'The SEO Framework may override meta tags depending on configuration',
			'version_constant' => 'THE_SEO_FRAMEWORK_VERSION',
		),
	);

	/**
	 * Detect competing SEO plugins that might override meta tags
	 *
	 * @return array List of detected SEO plugins
	 */
	protected function detect_seo_plugin_conflicts() {
		$conflicts = array();
		if ( ! function_exists( 'digispot_other_seo_plugins_active' ) ) {
			return $conflicts;
		}
		foreach ( digispot_other_seo_plugins_active() as $name ) {
			$meta = self::SEO_PLUGIN_CONFLICT_TABLE[ $name ] ?? null;
			if ( null === $meta ) {
				continue;
			}
			$conflicts[] = array(
				'name'    => $name,
				'version' => defined( $meta['version_constant'] ) ? constant( $meta['version_constant'] ) : 'unknown',
				'risk'    => $meta['risk'],
				'note'    => $meta['note'],
			);
		}
		return $conflicts;
	}
}
