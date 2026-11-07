<?php
/**
 * Preview Source
 *
 * Digispot_Audit_Source built from a sanitised draft payload instead of the
 * database. Overlays title/content/excerpt/slug/status/featured image/meta/
 * schema/ACF onto the stored post so the 27 checkers can score an unsaved
 * edit. Composes its own rendered_html() — a preview document whose <head>
 * is produced by the real head-render chain and whose main region holds the
 * draft content — instead of ever fetching a URL (see rendered_html()).
 *
 * Never writes anything: not post meta, not the page-schemas table, not a
 * transient keyed by the real post (its own state is instance-local).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-audit-source.php';

class Digispot_Preview_Source extends Digispot_Audit_Source {

	/** Donor HTML larger than this falls back to the skeleton document. */
	const MAX_DONOR_BYTES = 2097152; // 2 MB

	/** ACF field types the preview understands (DOM-read; see the client). */
	const ACF_ALLOWED_TYPES = array( 'text', 'textarea', 'wysiwyg', 'email', 'url', 'link', 'image', 'gallery' );

	/**
	 * Checkers that score tags only the head owner prints. While another SEO
	 * plugin owns the head, Digispot prints none of them, so the served page
	 * (the donor) is the only honest source for these.
	 */
	const OTHER_OWNER_TAG_CHECKERS = array( 'meta_description', 'canonical_url', 'og_tags', 'twitter_cards' );

	/**
	 * Checkers that score the JSON-LD graph. When Digispot's schema output is
	 * off beside another SEO plugin, that plugin's graph is only known from
	 * the served page.
	 */
	const OTHER_OWNER_SCHEMA_CHECKERS = array(
		'schema_markup',
		'schema_completeness',
		'schema_fit',
		'schema_conflicts',
		'organization_schema',
		'video_schema',
		'merchant_listing',
		'local_schema_completeness',
	);

	/** @var array Sanitised draft payload (see Digispot_Preview_Endpoint). */
	private $payload;

	/** @var WP_Post|null|false false = not built yet. */
	private $post_override = false;

	/** @var string|null Composed preview document; null = not built yet. */
	private $composed_html = null;

	/** @var string 'donor' | 'skeleton'. Accurate only after rendered_html() runs. */
	private $document_source = 'skeleton';

	/** @var int How many ACF fields were included in the composed document. */
	private $acf_fields_scored = 0;

	/** @var string|null Per-instance memo for content_html(); null = not computed yet. */
	private $content_html_memo = null;

	/** @var bool Whether content_html() scored a live builder draft (1.0.1) — see builder_draft_scored(). */
	private $builder_draft_scored = false;

	/**
	 * @param int   $post_id
	 * @param array $payload Sanitised draft payload (title, content, excerpt,
	 *                       slug, status, featured_media, meta{}, schema{}, acf[]).
	 */
	public function __construct( $post_id, array $payload ) {
		parent::__construct( $post_id );
		$this->payload = $payload;
	}

	/**
	 * @return bool
	 */
	public function is_preview() {
		return true;
	}

	/**
	 * @return WP_Post|null A clone of the stored post with draft fields overlaid.
	 */
	public function post() {
		if ( false === $this->post_override ) {
			$stored = parent::post();
			if ( ! $stored ) {
				return $this->post_override = null;
			}

			$clone = clone $stored;
			if ( array_key_exists( 'title', $this->payload ) ) {
				$clone->post_title = (string) $this->payload['title'];
			}
			if ( array_key_exists( 'content', $this->payload ) ) {
				$clone->post_content = (string) $this->payload['content'];
			}
			if ( array_key_exists( 'excerpt', $this->payload ) ) {
				$clone->post_excerpt = (string) $this->payload['excerpt'];
			}
			if ( array_key_exists( 'slug', $this->payload ) ) {
				$clone->post_name = sanitize_title( (string) $this->payload['slug'] );
			}
			if ( array_key_exists( 'status', $this->payload ) ) {
				$clone->post_status = (string) $this->payload['status'];
			}
			$this->post_override = $clone;
		}
		return $this->post_override;
	}

	/**
	 * Draft meta[$key] when the key is present in the payload — including an
	 * intentionally empty string, which means "the owner cleared this field",
	 * not "fall back to $default". Absent keys read the real post meta.
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public function meta( $key, $default = '' ) {
		if ( isset( $this->payload['meta'] ) && is_array( $this->payload['meta'] ) && array_key_exists( $key, $this->payload['meta'] ) ) {
			return $this->payload['meta'][ $key ];
		}
		return parent::meta( $key, $default );
	}

	/**
	 * Published post with an unchanged slug: the real permalink. Otherwise a
	 * pretty preview of the URL the draft slug/title would produce
	 * (get_sample_permalink(), the same core helper the classic editor's
	 * permalink widget uses).
	 *
	 * @return string
	 */
	public function permalink() {
		$post = $this->post();
		if ( ! $post ) {
			return '';
		}

		if ( 'publish' === $post->post_status && ! array_key_exists( 'slug', $this->payload ) ) {
			$real = get_permalink( $this->post_id );
			return $real ? (string) $real : '';
		}

		if ( ! function_exists( 'get_sample_permalink' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$sample = get_sample_permalink( $this->post_id, $post->post_title, $post->post_name );
		if ( empty( $sample[0] ) ) {
			$real = get_permalink( $this->post_id );
			return $real ? (string) $real : '';
		}

		$slug = '' !== $sample[1] ? $sample[1] : sanitize_title( $post->post_title ? $post->post_title : ( 'post-' . $this->post_id ) );
		return str_replace( array( '%postname%', '%pagename%' ), $slug, $sample[0] );
	}

	/**
	 * @return int
	 */
	public function thumbnail_id() {
		if ( array_key_exists( 'featured_media', $this->payload ) ) {
			return (int) $this->payload['featured_media'];
		}
		return parent::thumbnail_id();
	}

	/**
	 * Builder posts (Elementor/Beaver/Divi/WPBakery, per the SAVED post's own
	 * flag): the draft textarea is not the builder's data, so score the saved
	 * post's builder output, exactly like a full audit would. Everything
	 * else: the draft content through the_content, with embeds disabled so a
	 * preview never fetches an oEmbed provider or writes _oembed_* post meta.
	 *
	 * @return string
	 */
	public function content_html() {
		if ( null !== $this->content_html_memo ) {
			return $this->content_html_memo;
		}

		$saved = parent::post();
		if ( ! $saved ) {
			return $this->content_html_memo = '';
		}

		$adapter = Digispot_Builder_Registry::instance()->for_post( $saved );

		// Live builder draft (1.0.1, R11): only trusted when the payload's
		// own builder id matches the post's real adapter AND that adapter is
		// writable — never score arbitrary JSON against a page it doesn't
		// belong to, and never render a draft for a builder we can't safely
		// write to anyway.
		$builder_payload = $this->payload['builder'] ?? null;
		if ( is_array( $builder_payload ) && isset( $builder_payload['id'] ) && is_array( $builder_payload['data'] ?? null )
			&& $builder_payload['id'] === $adapter->id() && $adapter->can_write() ) {
			$rendered = $adapter->render_draft( $this->post_id, $builder_payload['data'] );
			if ( null !== $rendered ) {
				$this->builder_draft_scored = true;
				return $this->content_html_memo = $rendered;
			}
		}

		// No trusted draft — score the SAVED builder output, exactly like a
		// full audit would (routed through the adapter itself, same as
		// Digispot_Audit_Source::content_html(), instead of a parallel
		// detect_page_builder() switch that duplicated its dispatch).
		if ( 'core' !== $adapter->id() ) {
			$html = $adapter->content_html( $this->post_id );
			if ( null !== $html ) {
				return $this->content_html_memo = $html;
			}
			// Adapter has no own renderer (Bricks/Divi/WPBakery, or
			// Elementor/Beaver Builder inactive) — fall back to the saved
			// post's own rendered HTML (never a live fetch — see
			// rendered_html_of_saved()'s docblock).
			$rendered = $this->rendered_html_of_saved();
			$content  = '' !== $rendered ? $this->extract_main_region( $rendered ) : $this->default_content( $saved );
			return $this->content_html_memo = $this->strip_builder_shortcodes( $content );
		}

		$post = $this->post();
		return $this->content_html_memo = ( $post ? $this->content_without_embeds( $post ) : '' );
	}

	/**
	 * Whether content_html() rendered a live, unsaved builder draft (Elementor
	 * via print_elements_with_wrapper(), Beaver via its own _fl_builder_draft)
	 * rather than the last saved output. False also covers "no builder
	 * payload was sent" and "the render failed/was empty" — both fall back to
	 * the saved score, and the caller shows an honest "Saved layout" chip.
	 *
	 * @return bool
	 */
	public function builder_draft_scored() {
		return $this->builder_draft_scored;
	}

	/**
	 * @param WP_Post $post Draft-overlaid post.
	 * @return string
	 */
	private function content_without_embeds( $post ) {
		global $wp_embed;

		$had_shortcode = shortcode_exists( 'embed' );
		if ( $wp_embed ) {
			remove_filter( 'the_content', array( $wp_embed, 'run_shortcode' ), 8 );
			remove_filter( 'the_content', array( $wp_embed, 'autoembed' ), 8 );
		}
		remove_shortcode( 'embed' );

		try {
			setup_postdata( $post );
			return apply_filters( 'the_content', $post->post_content );
		} finally {
			wp_reset_postdata();
			if ( $wp_embed ) {
				add_filter( 'the_content', array( $wp_embed, 'run_shortcode' ), 8 );
				add_filter( 'the_content', array( $wp_embed, 'autoembed' ), 8 );
				if ( $had_shortcode ) {
					add_shortcode( 'embed', array( $wp_embed, 'shortcode' ) );
				}
			}
		}
	}

	/**
	 * The SAVED post's own cached rendered HTML — the transient only, never a
	 * live fetch. Used only by the divi/wpbakery builder branch of
	 * content_html(). Calling parent::rendered_html() here would try to fetch
	 * over HTTP when the transient is missing, and with_http_blocked() (the
	 * preview endpoint blocks pre_http_request for the whole compute) makes
	 * that fetch fail and cache '' for 5 minutes — the next real page load
	 * (or the queued post-save audit) would then read that empty cache and
	 * see near-zero content until the transient expires. Reading the cache
	 * directly means a miss just falls through to default_content($saved),
	 * exactly like the "page not fetched yet" case always has.
	 *
	 * @return string
	 */
	private function rendered_html_of_saved() {
		$cached = Digispot_Page_Fetcher::cache_get( (int) $this->post_id );
		return is_string( $cached ) ? $cached : '';
	}

	/**
	 * DOM-read ACF fields from the payload, plus the draft excerpt for
	 * WooCommerce products — mirrors the full audit's supplemental_text().
	 *
	 * @return string
	 */
	public function supplemental_text() {
		$parts = array();

		if ( ! empty( $this->payload['acf'] ) && is_array( $this->payload['acf'] ) ) {
			$fields = array();
			foreach ( $this->payload['acf'] as $f ) {
				if ( is_array( $f ) && isset( $f['name'] ) ) {
					$fields[] = array(
						'type'  => isset( $f['type'] ) ? (string) $f['type'] : '',
						'value' => $f['value'] ?? null,
					);
				}
			}
			$text = Digispot_Content_Extractor::text_from_fields( $fields );
			if ( '' !== $text ) {
				$parts[] = $text;
			}
		}

		$post = $this->post();
		if ( $post && 'product' === $post->post_type && '' !== $post->post_excerpt ) {
			$parts[] = wp_strip_all_tags( $post->post_excerpt );
		}

		return trim( implode( ' ', $parts ) );
	}

	/**
	 * Draft schema block from the payload, mapped to the same array shape
	 * Digispot_Page_Schema_Manager::get_page_schema_with_fallback() returns.
	 * Falls back to the stored config when the payload has no schema block.
	 *
	 * @return array|null
	 */
	public function schema_config() {
		if ( ! isset( $this->payload['schema'] ) || ! is_array( $this->payload['schema'] ) ) {
			return parent::schema_config();
		}

		$s    = $this->payload['schema'];
		$json = null;
		if ( ! empty( $s['page_level_schema'] ) ) {
			$decoded = is_array( $s['page_level_schema'] ) ? $s['page_level_schema'] : json_decode( (string) $s['page_level_schema'], true );
			if ( is_array( $decoded ) ) {
				$json = $decoded;
			}
		}

		return array(
			'post_id'       => $this->post_id,
			'schema_mode'   => isset( $s['schema_mode'] ) ? (string) $s['schema_mode'] : 'site_and_page',
			'schema_type'   => isset( $s['schema_type'] ) && '' !== $s['schema_type'] ? (string) $s['schema_type'] : null,
			'schema_json'   => $json,
			'auto_generate' => ! empty( $s['auto_generate'] ),
			// Unsaved schema builder values (Digispot_Schema_Renderer::get_page_schema()).
			'preview_type'   => isset( $s['schema_type'] ) && '' !== $s['schema_type'] ? (string) $s['schema_type'] : null,
			'preview_fields' => isset( $s['fields'] ) && is_array( $s['fields'] ) ? $s['fields'] : null,
		);
	}

	/**
	 * The composed preview document (never fetched — see class docblock).
	 * Memoized: repeated checker calls within one preview build it once.
	 *
	 * @return string
	 */
	public function rendered_html() {
		if ( null !== $this->composed_html ) {
			return $this->composed_html;
		}
		return $this->composed_html = $this->compose_document();
	}

	/**
	 * @return string 'donor' | 'skeleton'.
	 */
	public function document_source() {
		$this->rendered_html();
		return $this->document_source;
	}

	/**
	 * True only when a real donor page backed this preview. Unlike the base
	 * class, rendered_html() here always returns something (donor OR
	 * skeleton), so Digispot_Checker_Base::get_post_content() would otherwise
	 * never append ACF/WooCommerce supplemental text for a brand-new draft
	 * that has no live page yet (score every field when there is none).
	 *
	 * @return bool
	 */
	public function has_live_page() {
		return 'donor' === $this->document_source();
	}

	/**
	 * A preview never fetches (see class docblock) — response_time (1.0.1) is
	 * excluded from every preview instead of reporting a stale/misleading
	 * timing.
	 *
	 * @return null
	 */
	public function fetch_metrics() {
		return null;
	}

	/**
	 * @return string 'digispot' | 'other'.
	 */
	public function head_owner() {
		return ( class_exists( 'Digispot_Head_Manager' ) && Digispot_Head_Manager::owns_head() ) ? 'digispot' : 'other';
	}

	/**
	 * Whether the live page carries Digispot's page schema (same rule as the
	 * front end: not while another SEO plugin prints its own graph).
	 *
	 * @return bool
	 */
	private function prints_own_schema() {
		return class_exists( 'Digispot_Schema_Renderer' ) && Digispot_Schema_Renderer::enabled();
	}

	/**
	 * Checkers to take from the last full audit instead of scoring live: the
	 * other head owner's tags (and its schema, unless Digispot prints its own),
	 * when there is no served page to read them from.
	 *
	 * @return string[]
	 */
	public function stored_only_checkers() {
		if ( 'other' !== $this->head_owner() || 'donor' === $this->document_source() ) {
			return array();
		}
		if ( $this->prints_own_schema() ) {
			return self::OTHER_OWNER_TAG_CHECKERS;
		}
		return array_merge( self::OTHER_OWNER_TAG_CHECKERS, self::OTHER_OWNER_SCHEMA_CHECKERS );
	}

	/**
	 * @return int
	 */
	public function acf_fields_scored() {
		$this->rendered_html();
		return $this->acf_fields_scored;
	}

	// ------------------------------------------------------------------
	// Document composition (regex swaps, single pass — no DOMDocument, R6).
	// ------------------------------------------------------------------

	private function compose_document() {
		$post = $this->post();
		if ( ! $post ) {
			return '';
		}

		$head_html = $this->build_head_html( $post );

		$donor = Digispot_Page_Fetcher::cache_get( (int) $this->post_id );
		$donor = is_string( $donor ) ? $donor : '';

		$main = null;
		if ( '' !== $donor && strlen( $donor ) <= self::MAX_DONOR_BYTES && $this->find_main_region( $donor, $main ) ) {
			$this->document_source = 'donor';
			try {
				return $this->compose_donor( $donor, $main, $head_html, $post );
			} catch ( \Throwable $e ) {
				// Fall through to the skeleton — a malformed donor page must
				// never fail the whole preview.
			}
		}

		$this->document_source = 'skeleton';
		return $this->compose_skeleton( $head_html, $post );
	}

	/**
	 * @param WP_Post $post Draft-overlaid post.
	 * @return string
	 */
	private function build_head_html( $post ) {
		if ( ! class_exists( 'Digispot_Head_Context' ) || ! class_exists( 'Digispot_Head_Manager' ) ) {
			return '';
		}

		$ctx = Digispot_Head_Context::for_post(
			$post,
			array(
				'meta'      => isset( $this->payload['meta'] ) && is_array( $this->payload['meta'] ) ? $this->payload['meta'] : array(),
				'permalink' => $this->permalink(),
			)
		);

		$head = Digispot_Head_Context::with(
			$ctx,
			function () use ( $ctx, $post ) {
				$title       = $this->document_title( $post );
				$schema_html = $this->prints_own_schema()
					? Digispot_Schema_Renderer::render_for_post( $this->post_id, $this->schema_config() )
					: '';
				return Digispot_Head_Manager::instance()->render_head_html_for( $ctx, $title, $schema_html );
			}
		);

		// Breadcrumb JSON-LD is printed on wp_head by its own module, not by
		// the head manager, so add it here or breadcrumb_schema scores lower
		// live than in the saved audit.
		if ( class_exists( 'Digispot_Breadcrumbs' ) ) {
			$head .= ( new Digispot_Breadcrumbs() )->jsonld_for_post( $post, $this->permalink() );
		}

		return $head;
	}

	/**
	 * Reproduces wp_get_document_title() for a singular page without a real
	 * query (document_title_parts still runs, so Digispot_Head_Manager's
	 * filter swaps in the SEO title exactly as it would on the live page).
	 *
	 * @param WP_Post $post
	 * @return string
	 */
	private function document_title( $post ) {
		$is_front = (int) get_option( 'page_on_front' ) === $post->ID && 'page' === get_option( 'show_on_front' );
		$parts    = $is_front
			? array( 'title' => get_bloginfo( 'name' ), 'tagline' => get_bloginfo( 'description' ) )
			: array( 'title' => $post->post_title, 'site' => get_bloginfo( 'name' ) );

		$parts = apply_filters( 'document_title_parts', $parts );
		$sep   = apply_filters( 'document_title_separator', '-' );
		$title = implode( " {$sep} ", array_filter( (array) $parts ) );
		$title = wptexturize( $title );
		$title = convert_chars( $title );
		$title = esc_html( $title );
		$title = capital_P_dangit( $title );
		return (string) apply_filters( 'document_title', $title );
	}

	/**
	 * @param string     $html
	 * @param array|null $out {tag:string, full:string}
	 * @return bool
	 */
	private function find_main_region( $html, &$out ) {
		if ( preg_match( '/<main\b[^>]*>.*?<\/main>/is', $html, $m ) ) {
			$out = array( 'tag' => 'main', 'full' => $m[0] );
			return true;
		}
		if ( preg_match( '/<article\b[^>]*>.*?<\/article>/is', $html, $m ) ) {
			$out = array( 'tag' => 'article', 'full' => $m[0] );
			return true;
		}
		return false;
	}

	/**
	 * @param string  $donor Full donor page HTML.
	 * @param array   $main  {tag, full} from find_main_region().
	 * @param string  $head_html
	 * @param WP_Post $post Draft-overlaid post.
	 * @return string
	 */
	private function compose_donor( $donor, array $main, $head_html, $post ) {
		if ( preg_match( '/<head\b[^>]*>.*?<\/head>/is', $donor, $hm ) ) {
			$stripped = $hm[0];
			$stripped = preg_replace( '/<title\b[^>]*>.*?<\/title>/is', '', $stripped );
			$stripped = preg_replace( '/<meta[^>]+name=["\']robots["\'][^>]*>/i', '', $stripped );
			// Description, canonical and social tags belong to whoever owns the
			// head; while another SEO plugin does, its served tags stay.
			if ( 'digispot' === $this->head_owner() ) {
				$stripped = preg_replace( '/<meta[^>]+name=["\']description["\'][^>]*>/i', '', $stripped );
				$stripped = preg_replace( '/<link[^>]+rel=["\']canonical["\'][^>]*>/i', '', $stripped );
				$stripped = preg_replace( '/<meta[^>]+property=["\']og:[a-z:]+["\'][^>]*>/i', '', $stripped );
				$stripped = preg_replace( '/<meta[^>]+name=["\']twitter:[a-z:]+["\'][^>]*>/i', '', $stripped );
			}
			// The page schema is Digispot's only when it prints schema at all;
			// otherwise the served graph stays and only Digispot's own
			// breadcrumb list is swapped for the draft one.
			$own_schema = $this->prints_own_schema();
			$stripped   = preg_replace_callback(
				'/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is',
				static function ( $m ) use ( $own_schema ) {
					if ( $own_schema ) {
						return '';
					}
					$data = json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
					return ( is_array( $data ) && 'BreadcrumbList' === ( $data['@type'] ?? '' ) ) ? '' : $m[0];
				},
				$stripped
			);
			$stripped = str_ireplace( '</head>', $head_html . '</head>', $stripped );
			$donor    = str_replace( $hm[0], $stripped, $donor );
		} else {
			$donor = str_ireplace( '</body>', $head_html . '</body>', $donor );
		}

		$saved_post = parent::post();
		$theme_h1   = $saved_post ? $this->theme_renders_h1( $main['full'], $saved_post ) : false;
		$h1         = $theme_h1 ? ( '<h1>' . esc_html( $post->post_title ) . '</h1>' ) : '';
		$inner      = $h1 . $this->content_html() . $this->acf_html( $main['full'] );

		$open  = '<' . $main['tag'] . '>';
		$close = '</' . $main['tag'] . '>';
		if ( preg_match( '/^(<' . $main['tag'] . '\b[^>]*>)(.*)(<\/' . $main['tag'] . '>)$/is', $main['full'], $parts_m ) ) {
			$open  = $parts_m[1];
			$close = $parts_m[3];
		}

		return str_replace( $main['full'], $open . $inner . $close, $donor );
	}

	/**
	 * @param string  $head_html
	 * @param WP_Post $post Draft-overlaid post.
	 * @return string
	 */
	private function compose_skeleton( $head_html, $post ) {
		$has_h1 = (bool) preg_match( '/<h1\b/i', (string) $post->post_content );
		$h1     = $has_h1 ? '' : ( '<h1>' . esc_html( $post->post_title ) . '</h1>' );
		$body   = $h1 . $this->content_html() . $this->acf_html( '' );

		return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. $head_html
			. '</head><body><main>' . $body . '</main></body></html>';
	}

	/**
	 * @param string  $main_html Donor main-region HTML.
	 * @param WP_Post $saved_post The SAVED (not draft) post.
	 * @return bool
	 */
	private function theme_renders_h1( $main_html, $saved_post ) {
		if ( ! preg_match( '/<h1\b[^>]*>(.*?)<\/h1>/is', $main_html, $m ) ) {
			return false;
		}
		// The theme's rendered title has been through wptexturize() (straight
		// quotes/dashes become typographic ones); texturize the DB title the
		// same way before comparing, or an apostrophe alone would always fail.
		$region_h1 = $this->normalize_heading_text( wp_strip_all_tags( $m[1] ) );
		$title     = $this->normalize_heading_text( wptexturize( $saved_post->post_title ) );
		if ( '' === $title || $region_h1 !== $title ) {
			return false;
		}
		return ! preg_match( '/<h1\b/i', (string) $saved_post->post_content );
	}

	/**
	 * @param string $text
	 * @return string
	 */
	private function normalize_heading_text( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES );
		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}

	/**
	 * @param string $donor_main_html '' in skeleton mode (score every field).
	 * @return string
	 */
	private function acf_html( $donor_main_html ) {
		$this->acf_fields_scored = 0;
		if ( empty( $this->payload['acf'] ) || ! is_array( $this->payload['acf'] ) ) {
			return '';
		}

		$skeleton_mode = ( '' === $donor_main_html );
		$donor_text    = $skeleton_mode ? '' : wp_strip_all_tags( $donor_main_html );
		$html          = '';

		foreach ( $this->payload['acf'] as $field ) {
			try {
				if ( ! is_array( $field ) || empty( $field['name'] ) ) {
					continue;
				}
				$type  = isset( $field['type'] ) ? (string) $field['type'] : '';
				$value = $field['value'] ?? null;
				if ( ! in_array( $type, self::ACF_ALLOWED_TYPES, true ) ) {
					continue;
				}

				// Donor: a field is included when its SAVED value appears in the
				// donor main region, or it has no saved value yet (mirrors the
				// full audit, which only sees ACF where the theme prints it).
				if ( ! $skeleton_mode && function_exists( 'get_field' ) ) {
					$saved      = null;
					$saved_text = '';
					try {
						$saved = get_field( (string) $field['name'], $this->post_id );
					} catch ( \Throwable $e ) {
						$saved = null;
					}
					if ( ! empty( $saved ) && is_scalar( $saved ) ) {
						$saved_text = trim( wp_strip_all_tags( (string) $saved ) );
					}
					if ( '' !== $saved_text && false === stripos( $donor_text, $saved_text ) ) {
						continue;
					}
				}

				$field_html = $this->render_acf_field( $type, $value );
				if ( '' !== $field_html ) {
					$html .= $field_html;
					++$this->acf_fields_scored;
				}
			} catch ( \Throwable $e ) {
				// One bad field must not drop the rest of the ACF block.
				continue;
			}
		}

		return $html;
	}

	/**
	 * @param string $type
	 * @param mixed  $value
	 * @return string
	 */
	private function render_acf_field( $type, $value ) {
		switch ( $type ) {
			case 'text':
			case 'email':
			case 'textarea':
				return ( is_scalar( $value ) && '' !== (string) $value ) ? '<p>' . esc_html( (string) $value ) . '</p>' : '';

			case 'wysiwyg':
				return is_scalar( $value ) ? (string) $value : '';

			case 'url':
				return ( is_scalar( $value ) && '' !== (string) $value )
					? '<a href="' . esc_url( (string) $value ) . '">' . esc_html( (string) $value ) . '</a>'
					: '';

			case 'link':
				if ( is_array( $value ) && ! empty( $value['url'] ) ) {
					$label = ! empty( $value['title'] ) ? $value['title'] : $value['url'];
					return '<a href="' . esc_url( $value['url'] ) . '">' . esc_html( $label ) . '</a>';
				}
				return ( is_scalar( $value ) && '' !== (string) $value )
					? '<a href="' . esc_url( (string) $value ) . '">' . esc_html( (string) $value ) . '</a>'
					: '';

			case 'image':
				return $this->render_acf_image( $value );

			case 'gallery':
				if ( ! is_array( $value ) ) {
					return '';
				}
				$out = '';
				foreach ( $value as $item ) {
					$out .= $this->render_acf_image( $item );
				}
				return $out;
		}
		return '';
	}

	/**
	 * @param mixed $value Attachment id, or an array carrying 'ID'/'id'.
	 * @return string
	 */
	private function render_acf_image( $value ) {
		$id = is_array( $value ) ? ( $value['ID'] ?? $value['id'] ?? 0 ) : $value;
		$id = (int) $id;
		if ( ! $id ) {
			return '';
		}
		$src = wp_get_attachment_image_url( $id, 'full' );
		if ( ! $src ) {
			return '';
		}
		$alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
		return '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( (string) $alt ) . '" />';
	}
}
