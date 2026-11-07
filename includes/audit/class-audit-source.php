<?php
/**
 * Audit Source
 *
 * The only place checkers get post data. Instance per run — no wp_cache_set,
 * no object-cache writes, no globals. Default implementation reads WordPress
 * directly (identical behaviour to the pre-refactor Digispot_Checker_Base
 * helpers). Digispot_Preview_Source overlays a draft payload on top of it so
 * the same 27 checkers can score an unsaved edit.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/lib/class-page-fetcher.php';
require_once __DIR__ . '/lib/class-content-extractor.php';
require_once __DIR__ . '/../builders/class-builder-registry.php';

class Digispot_Audit_Source {

	/** @var int */
	protected $post_id;

	/** @var WP_Post|null|false false = not fetched yet */
	private $post_cache = false;

	/** @var string|null Per-instance memo for rendered_html(); null = not fetched yet. */
	private $rendered_memo = null;

	/** @var string|null Per-instance memo for content_html(); null = not computed yet. */
	private $content_html_memo = null;

	/**
	 * @param int $post_id
	 */
	public function __construct( $post_id ) {
		$this->post_id = (int) $post_id;
	}

	/**
	 * @return int
	 */
	public function post_id() {
		return $this->post_id;
	}

	/**
	 * @return bool
	 */
	public function is_preview() {
		return false;
	}

	/**
	 * @return WP_Post|null
	 */
	public function post() {
		if ( false === $this->post_cache ) {
			$this->post_cache = get_post( $this->post_id );
		}
		return $this->post_cache;
	}

	/**
	 * @param string $key
	 * @param mixed  $default Returned when the stored value is '' or false.
	 * @return mixed
	 */
	public function meta( $key, $default = '' ) {
		$value = get_post_meta( $this->post_id, $key, true );
		if ( '' === $value || false === $value ) {
			return $default;
		}
		return $value;
	}

	/**
	 * Published posts: the real permalink. Unpublished (draft/pending/future/
	 * auto-draft): the pretty URL the post will have once published, so a live
	 * preview and the stored full-audit agree on url_structure for drafts too.
	 *
	 * @return string
	 */
	public function permalink() {
		$post = $this->post();
		if ( ! $post ) {
			return '';
		}

		if ( 'publish' === $post->post_status ) {
			$permalink = get_permalink( $post );
			return $permalink ? (string) $permalink : '';
		}

		if ( ! function_exists( 'get_sample_permalink' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$sample = get_sample_permalink( $post->ID, $post->post_title, $post->post_name );
		if ( empty( $sample[0] ) ) {
			$permalink = get_permalink( $post );
			return $permalink ? (string) $permalink : '';
		}

		$slug = '' !== $sample[1] ? $sample[1] : sanitize_title( $post->post_title ? $post->post_title : ( 'post-' . $post->ID ) );
		return str_replace( array( '%postname%', '%pagename%' ), $slug, $sample[0] );
	}

	/**
	 * @return int
	 */
	public function thumbnail_id() {
		return (int) get_post_thumbnail_id( $this->post_id );
	}

	/**
	 * Rendered content HTML for the post (the_content pipeline, builder-aware).
	 * Equivalent to the pre-refactor Digispot_Checker_Base::get_post_content()
	 * minus the final wp_strip_all_tags()/supplemental-text append (callers do
	 * that; see Digispot_Checker_Base::get_post_content()).
	 *
	 * @return string
	 */
	public function content_html() {
		if ( null !== $this->content_html_memo ) {
			return $this->content_html_memo;
		}

		$post = $this->post();
		if ( ! $post ) {
			return $this->content_html_memo = '';
		}

		// Render without Digispot's automatic image alt/title text, so the
		// audit sees the alt text the author actually wrote.
		Digispot_Image_SEO::suspend();
		try {
			$adapter = Digispot_Builder_Registry::instance()->for_post( $post );
			$html    = $adapter->content_html( $this->post_id );

			if ( null === $html ) {
				if ( 'core' === $adapter->id() ) {
					$html = $this->default_content( $post );
				} else {
					// Adapter has no own renderer (Bricks/Divi/WPBakery, or
					// Elementor/Beaver Builder inactive) — fall back to the
					// rendered live page, same as pre-adapters behaviour.
					$rendered = $this->rendered_html();
					$content  = '' !== $rendered ? $this->extract_main_region( $rendered ) : $this->default_content( $post );
					$html     = $this->strip_builder_shortcodes( $content );
				}
			}
		} finally {
			Digispot_Image_SEO::resume();
		}

		return $this->content_html_memo = $html;
	}

	/**
	 * Fetch the fully-rendered HTML of the post's public URL. Cached per post
	 * (Digispot_Page_Fetcher::cache_get(): this request, or 1 hour in a
	 * persistent object cache) and
	 * memoized per-instance (NOT process-wide — each source is scoped to one
	 * run, so a preview's memo never leaks into another request).
	 *
	 * @return string
	 */
	public function rendered_html() {
		if ( null !== $this->rendered_memo ) {
			return $this->rendered_memo;
		}

		$post = $this->post();
		if ( ! $post || 'publish' !== $post->post_status ) {
			return $this->rendered_memo = '';
		}

		$external = apply_filters( 'digispot_rendered_html', null, $this->post_id );
		if ( is_string( $external ) && '' !== $external ) {
			return $this->rendered_memo = $external;
		}

		$cached = Digispot_Page_Fetcher::cache_get( $this->post_id );
		if ( false !== $cached ) {
			return $this->rendered_memo = is_string( $cached ) ? $cached : '';
		}

		$url = $this->permalink();
		if ( ! $url ) {
			return $this->rendered_memo = '';
		}

		// fetch() already does public-first-then-loopback-fallback (see its
		// docblock) — one timed call instead of the two separate helpers, so
		// fetch_metrics() reflects the request that actually produced the
		// cached HTML. The page and its timing stay in memory for this
		// request (or in a persistent object cache) and never in wp_options.
		$fetch = Digispot_Page_Fetcher::fetch( $url, array( 'timeout' => 15 ) );
		$html  = $fetch['html'];

		Digispot_Page_Fetcher::cache_set(
			$this->post_id,
			array(
				'elapsed_ms' => $fetch['elapsed_ms'] ?? null,
				'bytes'      => strlen( $html ),
				'status'     => $fetch['status'],
				'headers'    => $fetch['headers'],
			),
			HOUR_IN_SECONDS,
			'meta'
		);

		if ( '' === $html ) {
			Digispot_Page_Fetcher::cache_set( $this->post_id, '', 5 * MINUTE_IN_SECONDS );
			return $this->rendered_memo = '';
		}

		Digispot_Page_Fetcher::cache_set( $this->post_id, $html, HOUR_IN_SECONDS );
		return $this->rendered_memo = $html;
	}

	/**
	 * Timing/size of the fetch that produced rendered_html(), set beside the
	 * html transient (1.0.1). Additive — never read by pre-1.0.1 code. Null
	 * when the page hasn't been fetched yet in this hour's cache window.
	 * Digispot_Preview_Source overrides this to always return null (it never
	 * fetches — see that class's docblock).
	 *
	 * @return array{elapsed_ms:?float,bytes:int,status:int,headers:array}|null
	 */
	public function fetch_metrics() {
		$cached = Digispot_Page_Fetcher::cache_get( $this->post_id, 'meta' );
		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * Whether a real rendered page backs this source. Digispot_Checker_Base
	 * uses this (not a raw rendered_html() === '' check) to decide whether
	 * get_post_content() should append supplemental_text() (ACF, WooCommerce
	 * excerpt) — content a real page's own the_content() output wouldn't
	 * otherwise include. Digispot_Preview_Source overrides this: its
	 * rendered_html() always returns a composed document (donor OR skeleton),
	 * so this is the only reliable "is there really a live page" signal.
	 *
	 * @return bool
	 */
	public function has_live_page() {
		return '' !== $this->rendered_html();
	}

	/**
	 * @return string
	 */
	public function supplemental_text() {
		return Digispot_Content_Extractor::supplemental_text( $this->post_id );
	}

	/**
	 * @return array|null Same shape Digispot_Page_Schema_Manager::get_page_schema_with_fallback() returns.
	 */
	public function schema_config() {
		if ( class_exists( 'Digispot_Page_Schema_Manager' ) ) {
			return Digispot_Page_Schema_Manager::get_page_schema_with_fallback( $this->post_id );
		}
		return null;
	}

	/**
	 * @return string
	 */
	public function post_type() {
		$post = $this->post();
		return $post ? $post->post_type : '';
	}

	// -- Internal helpers (builder-aware content, mirrors Digispot_Checker_Base) --

	/**
	 * @param WP_Post $post
	 * @return string
	 */
	protected function default_content( $post ) {
		setup_postdata( $post );
		$content = apply_filters( 'the_content', $post->post_content );
		wp_reset_postdata();
		return $content;
	}

	/**
	 * @param WP_Post $post
	 * @return string
	 */
	protected function detect_page_builder( $post ) {
		$builder = self::builder_for( $post );
		return '' === $builder ? 'default' : $builder;
	}

	/**
	 * Single source of truth for "is this a builder post, and which one" —
	 * previously duplicated in the Classic metabox and the Gutenberg
	 * live-score bootstrap in class-digispot-ai.php (both now call this, via
	 * digispot_live_score_bootstrap_data() / directly). Delegates to
	 * Digispot_Builder_Registry (1.0.1) — same contract, adds 'bricks'.
	 *
	 * @param WP_Post $post
	 * @return string 'elementor' | 'beaver-builder' | 'bricks' | 'divi' | 'wpbakery' | 'siteorigin' | '' (not a builder post).
	 */
	public static function builder_for( $post ) {
		return Digispot_Builder_Registry::builder_for( $post );
	}

	/**
	 * One-line delegate to the Elementor adapter (1.0.1) — kept as its own
	 * protected method because Digispot_Preview_Source::content_html() calls
	 * it directly for a saved Elementor post.
	 *
	 * @return string
	 */
	protected function elementor_content() {
		$adapter = Digispot_Builder_Registry::instance()->get( 'elementor' );
		$html    = $adapter ? $adapter->content_html( $this->post_id ) : null;
		return null !== $html ? $html : $this->default_content( $this->post() );
	}

	/**
	 * One-line delegate to the Beaver Builder adapter (1.0.1) — kept as its
	 * own protected method for the same reason as elementor_content().
	 *
	 * @return string
	 */
	protected function beaver_builder_content() {
		$adapter = Digispot_Builder_Registry::instance()->get( 'beaver-builder' );
		$html    = $adapter ? $adapter->content_html( $this->post_id ) : null;
		return null !== $html ? $html : $this->default_content( $this->post() );
	}

	/**
	 * Narrow rendered HTML to the main content region (<main>/<article>) so
	 * checkers analyze the page body without header/nav/footer noise. Without
	 * a main region (Elementor Pro / Beaver Themer layouts) the body is used
	 * with the site header, footer and popups removed. Public static: the
	 * single implementation, called both from within this class hierarchy and
	 * from Digispot_Checker_Base (whose own method delegates here).
	 *
	 * @param string $html Rendered HTML.
	 * @return string Main-region HTML, or the body without site chrome, or ''.
	 */
	public static function extract_main_region( $html ) {
		if ( '' === $html ) {
			return '';
		}
		if ( preg_match( '/<main\b[^>]*>(.*?)<\/main>/is', $html, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '/<article\b[^>]*>(.*?)<\/article>/is', $html, $m ) ) {
			return $m[1];
		}
		return self::strip_site_chrome( $html );
	}

	/** Site header, footer and popup templates; nav elements stay (a TOC can be one). */
	const CHROME_XPATH = '//head'
		. ' | //*[@data-elementor-type="header" or @data-elementor-type="footer" or @data-elementor-type="popup"]'
		. ' | //*[contains(concat(" ", normalize-space(@class), " "), " fl-builder-content ") and (@data-type="header" or @data-type="footer")]'
		. ' | //*[@role="banner" or @role="contentinfo"]'
		. ' | //header[@id="masthead" or @id="site-header" or contains(concat(" ", normalize-space(@class), " "), " site-header ")]'
		. ' | //footer[@id="colophon" or @id="site-footer" or contains(concat(" ", normalize-space(@class), " "), " site-footer ")]';

	/**
	 * @param string $html Full rendered document.
	 * @return string Body HTML without site chrome; $html unchanged when it cannot be parsed.
	 */
	private static function strip_site_chrome( $html ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return $html;
		}
		$doc  = new DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$ok   = $doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok ) {
			return $html;
		}
		$nodes = ( new DOMXPath( $doc ) )->query( self::CHROME_XPATH );
		foreach ( $nodes ? iterator_to_array( $nodes ) : array() as $node ) {
			if ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
		$body = $doc->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body ) {
			return $html;
		}
		$out = '';
		foreach ( $body->childNodes as $child ) {
			$out .= $doc->saveHTML( $child );
		}
		return $out;
	}

	/**
	 * Remove Divi / WPBakery / Fusion shortcode tokens from text.
	 * WordPress's strip_shortcodes() only removes shortcodes that are
	 * registered — when the builder plugin isn't active, tokens like
	 * [et_pb_section] or [vc_row] survive and would be miscounted as words.
	 * This regex strips those builder tokens regardless of registration,
	 * leaving the inner text intact. Public static — see extract_main_region().
	 *
	 * @param string $content
	 * @return string
	 */
	public static function strip_builder_shortcodes( $content ) {
		$content = preg_replace( '/\[\/?(?:et_pb_|vc_|fusion_)[^\]]*\]/i', ' ', $content );
		return strip_shortcodes( (string) $content );
	}
}
