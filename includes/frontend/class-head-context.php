<?php
/**
 * Head context: resolves what the current front-end request is (a page, the
 * blog home, a category, an author archive, …) once, and answers the SEO
 * values Digispot prints for it: title, description, canonical, robots and the
 * social-card data.
 *
 * Every value comes from data WordPress has already loaded for the main query
 * (post meta, term and user objects) plus the memoised site-settings row, so a
 * resolve costs no extra queries and never calls out.
 *
 * Title/description templates per post type or archive (planned) plug into the
 * fallback chains below; until then archive titles are left to WordPress.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Head_Context {

	const SINGULAR          = 'singular';
	const FRONT_POSTS       = 'front_posts';
	const TERM              = 'term';
	const AUTHOR            = 'author';
	const DATE              = 'date';
	const POST_TYPE_ARCHIVE = 'post_type_archive';
	const SEARCH            = 'search';
	const NOT_FOUND         = '404';
	const OTHER             = 'other';

	/** Words kept when an archive description is trimmed. */
	const DESCRIPTION_WORDS = 30;

	/** @var self|null */
	private static $current = null;

	/** @var string */
	private $type = self::OTHER;

	/** @var int */
	private $object_id = 0;

	/** @var int */
	private $paged = 1;

	/** @var WP_Query|null */
	private $query;

	/** @var array<string,mixed> Lazily computed values. */
	private $memo = array();

	/**
	 * Set only by for_post(): the draft/override post, and the overlay values
	 * ({meta:{key:value}, permalink:string}) consulted before post meta / the
	 * real permalink. Used to score a live-score preview through the SAME
	 * title/description/canonical chain the real front end uses. A front-end
	 * request never sets these, so front-end behaviour is unchanged.
	 *
	 * @var WP_Post|null
	 */
	private $post = null;

	/** @var array{meta?:array<string,mixed>,permalink?:string} */
	private $overrides = array();

	/**
	 * The context of the current main query. Memoised once the main query has
	 * run (`wp` action); before that every call resolves afresh so an early
	 * caller can never pin a wrong answer for the rest of the request.
	 */
	public static function current(): self {
		if ( null !== self::$current ) {
			return self::$current;
		}
		$context = new self( isset( $GLOBALS['wp_the_query'] ) ? $GLOBALS['wp_the_query'] : null );
		if ( did_action( 'wp' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			self::$current = $context;
		}
		return $context;
	}

	/**
	 * A SINGULAR context for a draft/live-score preview: $post's own
	 * title/content/excerpt/slug stand in for the DB row, and $overrides
	 * ({meta:{key:value}, permalink:string}) stand in for post meta / the
	 * real permalink. Never touches self::$current — pair with with().
	 *
	 * @param WP_Post $post
	 * @param array{meta?:array<string,mixed>,permalink?:string} $overrides
	 */
	public static function for_post( WP_Post $post, array $overrides = array() ): self {
		$context             = new self( null );
		$context->type       = self::SINGULAR;
		$context->object_id  = $post->ID;
		$context->post       = $post;
		$context->overrides  = $overrides;
		return $context;
	}

	/**
	 * Run $fn with $context as the current() context, restoring whatever
	 * current() returned before in a finally (so an exception in $fn can
	 * never leave a preview context pinned for the rest of the request).
	 *
	 * @param self     $context
	 * @param callable $fn
	 * @return mixed
	 */
	public static function with( self $context, callable $fn ) {
		$previous      = self::$current;
		self::$current = $context;
		try {
			return $fn();
		} finally {
			self::$current = $previous;
		}
	}

	/**
	 * Forget the memoised context (headless endpoint, tests).
	 */
	public static function reset(): void {
		self::$current = null;
	}

	/**
	 * @param WP_Query|null $query Main query (never a theme's secondary loop).
	 */
	private function __construct( $query ) {
		$this->query = ( $query instanceof WP_Query ) ? $query : null;
		$this->resolve();
	}

	private function resolve(): void {
		$q = $this->query;
		if ( ! $q ) {
			return;
		}

		$this->paged = max( 1, (int) $q->get( 'paged' ) );

		if ( $q->is_singular() ) {
			$this->type      = self::SINGULAR;
			$this->object_id = (int) $q->get_queried_object_id();
		} elseif ( $q->is_home() ) {
			$this->type      = self::FRONT_POSTS;
			$this->object_id = (int) get_option( 'page_for_posts' );
			if ( 'page' !== get_option( 'show_on_front' ) ) {
				$this->object_id = 0;
			}
		} elseif ( $q->is_category() || $q->is_tag() || $q->is_tax() ) {
			$this->type      = self::TERM;
			$this->object_id = (int) $q->get_queried_object_id();
		} elseif ( $q->is_author() ) {
			$this->type      = self::AUTHOR;
			$this->object_id = (int) $q->get_queried_object_id();
		} elseif ( $q->is_date() ) {
			$this->type = self::DATE;
		} elseif ( $q->is_post_type_archive() ) {
			$this->type      = self::POST_TYPE_ARCHIVE;
			$this->object_id = self::archive_page_id( $this->archive_post_type() );
		} elseif ( $q->is_search() ) {
			$this->type = self::SEARCH;
		} elseif ( $q->is_404() ) {
			$this->type = self::NOT_FOUND;
		}
	}

	/**
	 * The page that stands in for a post-type archive (WooCommerce's Shop
	 * page for products), whose SEO fields then apply to the archive; 0 = none.
	 */
	public static function archive_page_id( string $post_type ): int {
		$page_id = ( 'product' === $post_type && function_exists( 'wc_get_page_id' ) ) ? (int) wc_get_page_id( 'shop' ) : 0;
		/**
		 * Filters the page whose SEO title, description and robots apply to a post-type archive.
		 *
		 * @param int    $page_id   Page id, 0 for none.
		 * @param string $post_type Archive post type.
		 */
		$page_id = (int) apply_filters( 'digispot_archive_page_id', max( 0, $page_id ), $post_type );
		return ( $page_id && 'page' === get_post_type( $page_id ) ) ? $page_id : 0;
	}

	public function type(): string {
		return $this->type;
	}

	/** Post id (singular, posts page), term id or author id; 0 otherwise. */
	public function object_id(): int {
		return $this->object_id;
	}

	public function is_paged(): bool {
		return $this->paged > 1;
	}

	public function paged(): int {
		return $this->paged;
	}

	/**
	 * Digispot's SEO title for this request, or '' to leave WordPress's title alone.
	 */
	public function title(): string {
		return $this->remember(
			'title',
			function () {
				switch ( $this->type ) {
					case self::SINGULAR:
						$title = $this->page_value( '_digispot_meta_title' );
						if ( '' === $title ) {
							$title = $this->genesis_meta( '_genesis_title' );
						}
						if ( '' === $title ) {
							$title = $this->template_value( 'title' );
						}
						// The SEO site title names the front page only. Every other
						// page without its own title keeps WordPress's
						// "Page title – Site name" (1.0.0 printed the site title on
						// all of them).
						if ( '' === $title && $this->object_id && (int) get_option( 'page_on_front' ) === (int) $this->object_id ) {
							$title = $this->site_setting( 'site_title' );
						}
						return $title;
					case self::FRONT_POSTS:
					case self::POST_TYPE_ARCHIVE:
						// Never the site title here: WordPress's home title already uses it.
						$title = $this->object_id ? $this->page_value( '_digispot_meta_title' ) : '';
						return '' !== $title ? $title : $this->template_value( 'title' );
				}
				// Archives, search, 404: a saved title template, else WordPress's own title.
				return $this->template_value( 'title' );
			}
		);
	}

	public function description(): string {
		return $this->remember(
			'description',
			function () {
				// An archive's stand-in page (the Shop page) has the owner's own words; they win.
				if ( self::POST_TYPE_ARCHIVE === $this->type && $this->object_id ) {
					$own = $this->page_value( '_digispot_meta_description' );
					if ( '' !== $own ) {
						return $own;
					}
				}
				if ( ! in_array( $this->type, array( self::SINGULAR, self::FRONT_POSTS ), true ) ) {
					$templated = $this->template_value( 'description' );
					if ( '' !== $templated ) {
						return $templated;
					}
				}
				switch ( $this->type ) {
					case self::SINGULAR:
						return $this->singular_description();

					case self::FRONT_POSTS:
						$description = $this->object_id ? $this->page_value( '_digispot_meta_description' ) : '';
						if ( '' === $description ) {
							$description = $this->template_value( 'description' );
						}
						return '' !== $description ? $description : $this->site_setting( 'meta_description' );

					// Archives never fall back to the site description: the same text on
					// every category page is a duplicate-description problem, not a fix.
					case self::TERM:
						$term = $this->query ? $this->query->get_queried_object() : null;
						return ( $term instanceof WP_Term ) ? $this->trim_text( term_description( $term ) ) : '';

					case self::AUTHOR:
						return $this->trim_text( (string) get_the_author_meta( 'description', $this->object_id ) );

					case self::POST_TYPE_ARCHIVE:
						$object = get_post_type_object( $this->archive_post_type() );
						return ( $object && ! empty( $object->description ) ) ? $this->trim_text( $object->description ) : '';
				}
				return '';
			}
		);
	}

	/** Canonical URL, or '' to print none. */
	public function canonical(): string {
		return $this->remember(
			'canonical',
			function () {
				$url = '';
				switch ( $this->type ) {
					case self::SINGULAR:
						return $this->singular_canonical();

					case self::FRONT_POSTS:
						$url = $this->object_id ? (string) get_permalink( $this->object_id ) : Digispot_Multilingual::home_url();
						break;

					case self::TERM:
						$term = $this->query ? $this->query->get_queried_object() : null;
						if ( $term instanceof WP_Term ) {
							$link = get_term_link( $term );
							$url  = is_wp_error( $link ) ? '' : (string) $link;
						}
						break;

					case self::AUTHOR:
						$url = (string) get_author_posts_url( $this->object_id );
						break;

					case self::DATE:
						$url = $this->date_archive_link();
						break;

					case self::POST_TYPE_ARCHIVE:
						$url = (string) get_post_type_archive_link( $this->archive_post_type() );
						break;
				}

				if ( '' !== $url && $this->is_paged() ) {
					$url = $this->paginate( $url );
				}
				return $url;
			}
		);
	}

	/**
	 * Robots directives the site owner set for this page, e.g.
	 * array( 'noindex' => true, 'follow' => true ); empty = WordPress defaults.
	 *
	 * @return array<string,bool>
	 */
	public function robots(): array {
		return $this->remember(
			'robots',
			function () {
				$robots = array();
				if ( in_array( $this->type, array( self::SINGULAR, self::FRONT_POSTS, self::POST_TYPE_ARCHIVE ), true ) && $this->object_id ) {
					foreach ( explode( ',', $this->post_meta( '_digispot_meta_robots' ) ) as $directive ) {
						$directive = trim( $directive );
						if ( '' !== $directive ) {
							$robots[ $directive ] = true;
						}
					}
					if ( empty( $robots ) ) {
						$robots = $this->genesis_robots();
					}
				}
				// A page's own robots setting wins; otherwise the page type's saved default.
				$template = $this->template();
				if ( empty( $robots ) && $template ) {
					if ( $template['noindex'] ) {
						$robots['noindex'] = true;
					}
					if ( $template['nofollow'] ) {
						$robots['nofollow'] = true;
					}
				}
				return $robots;
			}
		);
	}

	/**
	 * Open Graph / Twitter card data: full detail on single pages, and a
	 * website card (title, description, address, site logo) on the blog
	 * home, categories, tags, authors and other archives. Search results and
	 * 404 pages get none.
	 *
	 * twitter_title / twitter_description / twitter_image are the Twitter
	 * values when they differ from the Open Graph ones (else equal to them).
	 *
	 * @return array{title:string,description:string,site_name:string,type:string,locale:string,locale_alternates:string[],url:string,twitter_handle:string,image:array{url:string,width:string,height:string,alt:string},twitter_title:string,twitter_description:string,twitter_image:array{url:string,width:string,height:string,alt:string}}|array{}
	 */
	public function social(): array {
		return $this->remember(
			'social',
			function () {
				if ( self::SINGULAR === $this->type && $this->object_id ) {
					return $this->singular_social();
				}
				if ( in_array( $this->type, array( self::FRONT_POSTS, self::TERM, self::AUTHOR, self::DATE, self::POST_TYPE_ARCHIVE ), true ) ) {
					return $this->archive_social();
				}
				return array();
			}
		);
	}

	/**
	 * Plain array for REST responses and tests.
	 */
	public function to_array(): array {
		return array(
			'type'        => $this->type,
			'object_id'   => $this->object_id,
			'paged'       => $this->paged,
			'title'       => $this->title(),
			'description' => $this->description(),
			'canonical'   => $this->canonical(),
			'robots'      => $this->robots(),
		);
	}

	// ------------------------------------------------------------------
	// Singular chains (identical to the 1.0.0 output).
	// ------------------------------------------------------------------

	private function singular_description(): string {
		$post_id     = $this->object_id;
		$description = $this->page_value( '_digispot_meta_description' );

		if ( '' === $description ) {
			$description = $this->genesis_meta( '_genesis_description' );
		}

		if ( '' === $description ) {
			$description = $this->template_value( 'description' );
		}

		// Excerpt or opening words, never from a password-protected post.
		$source = $this->post ? $this->post : get_post( $post_id );
		if ( '' === $description && $source instanceof WP_Post && '' === (string) $source->post_password ) {
			// for_post() overlay: the draft's own excerpt/content, not the DB row.
			if ( '' !== trim( wp_strip_all_tags( (string) $source->post_excerpt ) ) ) {
				$description = trim( wp_strip_all_tags( (string) $source->post_excerpt ) );
			} else {
				// Page builders leave their own [shortcode] markup behind (Divi, WPBakery).
				$text        = preg_replace( '/\[\/?[a-zA-Z][\w-]*[^\]]*\]/', ' ', strip_shortcodes( (string) $source->post_content ) );
				// Adjacent tags (builder widgets: <span>admin</span><span>August 7</span>) would
				// otherwise glue their words together once the tags are stripped.
				$description = trim( (string) wp_trim_words( wp_strip_all_tags( str_replace( '><', '> <', $text ) ), self::DESCRIPTION_WORDS, '...' ) );
			}
		}

		if ( '' === $description ) {
			$description = $this->site_setting( 'meta_description' );
		}
		return $description;
	}

	private function singular_canonical(): string {
		$canonical = $this->post_meta( '_digispot_canonical_url' );

		// Never emit a local/dev host on a live site (stale meta from a DB clone).
		if (
			'' !== $canonical
			&& function_exists( 'digispot_ai_url_is_local' )
			&& digispot_ai_url_is_local( $canonical )
			&& function_exists( 'digispot_ai_is_local_site' )
			&& ! digispot_ai_is_local_site()
		) {
			$canonical = '';
		}
		// A canonical copied from another language's version would drop this page from search results.
		if ( '' !== $canonical && '' !== Digispot_Multilingual::translation_language_for_url( $this->object_id, $canonical ) ) {
			$canonical = '';
		}
		if ( '' === $canonical ) {
			$canonical = $this->genesis_meta( '_genesis_canonical_uri' );
		}
		if ( '' === $canonical ) {
			if ( ! empty( $this->overrides['permalink'] ) ) {
				$canonical = (string) $this->overrides['permalink'];
			} else {
				// Core's canonical keeps the page number of a post split with
				// <!--nextpage--> (page 2 is its own page, not a copy of page 1).
				$core      = $this->query && $this->query->is_main_query() ? wp_get_canonical_url( $this->object_id ) : false;
				$canonical = $core ? (string) $core : (string) get_permalink( $this->object_id );
			}
		}
		return $canonical;
	}

	/** Website card for list pages (blog home, terms, authors, archives). */
	private function archive_social(): array {
		$title = $this->title();
		if ( '' === $title ) {
			$title = wp_strip_all_tags( html_entity_decode( (string) wp_get_document_title(), ENT_QUOTES, 'UTF-8' ) );
		}
		$description = $this->description();
		if ( '' === $description && self::FRONT_POSTS === $this->type ) {
			$description = $this->site_setting( 'meta_description' );
		}
		$img  = array( 'url' => '', 'width' => '', 'height' => '', 'alt' => '' );
		$logo = $this->site_setting( 'site_logo' );
		if ( '' !== $logo ) {
			$img = array( 'url' => $logo, 'width' => '', 'height' => '', 'alt' => get_bloginfo( 'name' ) . ' Logo' );
		}
		$url = $this->canonical();
		return array(
			'title'               => $title,
			'description'         => $description,
			'twitter_title'       => $title,
			'twitter_description' => $description,
			'twitter_image'       => $img,
			'site_name'           => (string) get_bloginfo( 'name' ),
			'type'                => 'website',
			'locale'              => $this->social_locale( array() ),
			'locale_alternates'   => array(),
			'url'                 => '' !== $url ? $url : home_url( '/' ),
			'twitter_handle'      => '',
			'image'               => $img,
		);
	}

	private function singular_social(): array {
		$post_id = $this->object_id;
		$unified = $this->raw_meta( '_digispot_social_unified' );
		$unified = is_array( $unified ) ? $unified : array();
		$image   = $this->raw_meta( '_digispot_social_cards_image' );

		$use_custom = ! empty( $unified['title'] ) || ! empty( $unified['description'] ) || ! empty( $unified['image'] );

		// Per-field social overrides (editor fields, imports from other SEO
		// plugins) sit between the unified card and the SEO title/description,
		// so pages without them print exactly what 1.0.0 printed.
		if ( $use_custom && ! empty( $unified['title'] ) ) {
			$title = (string) $unified['title'];
		} elseif ( '' !== $this->post_meta( '_digispot_og_title' ) ) {
			$title = $this->post_meta( '_digispot_og_title' );
		} else {
			// Same title the page prints: its SEO title, a title template,
			// the SEO site title on the front page, else the post title.
			$title = $this->title();
			if ( '' === $title ) {
				$title = (string) get_the_title( $post_id );
			}
		}

		if ( $use_custom && ! empty( $unified['description'] ) ) {
			$description = (string) $unified['description'];
		} elseif ( '' !== $this->post_meta( '_digispot_og_description' ) ) {
			$description = $this->post_meta( '_digispot_og_description' );
		} else {
			// Same description the page prints (its own, template, excerpt…).
			$description = $this->description();
			if ( '' === $description ) {
				$description = $this->site_setting( 'meta_description' );
			}
		}

		if ( $use_custom && ! empty( $unified['image'] ) ) {
			$image = $unified['image'];
		}

		// Image hierarchy: custom social image → Open Graph image field →
		// featured image → site logo.
		$img      = array( 'url' => '', 'width' => '', 'height' => '', 'alt' => '' );
		$og_image = $this->image_meta( '_digispot_og_image' );
		if ( ! empty( $image ) && is_array( $image ) && ! empty( $image['url'] ) ) {
			$img = array(
				'url'    => (string) $image['url'],
				'width'  => ! empty( $image['width'] ) ? (string) $image['width'] : '',
				'height' => ! empty( $image['height'] ) ? (string) $image['height'] : '',
				'alt'    => ! empty( $image['alt'] ) ? (string) $image['alt'] : '',
			);
		} elseif ( '' !== $og_image ) {
			$img['url'] = $og_image;
		} elseif ( has_post_thumbnail( $post_id ) ) {
			$thumb_id = get_post_thumbnail_id( $post_id );
			$meta     = wp_get_attachment_metadata( $thumb_id );
			$alt      = get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
			$img      = array(
				'url'    => (string) get_the_post_thumbnail_url( $post_id, 'full' ),
				'width'  => ! empty( $meta['width'] ) ? (string) $meta['width'] : '',
				'height' => ! empty( $meta['height'] ) ? (string) $meta['height'] : '',
				'alt'    => ! empty( $alt ) ? (string) $alt : '',
			);
		} else {
			$logo = $this->site_setting( 'site_logo' );
			if ( '' !== $logo ) {
				$img = array(
					'url'    => $logo,
					'width'  => '',
					'height' => '',
					'alt'    => get_bloginfo( 'name' ) . ' Logo',
				);
			}
		}

		// Twitter-specific fields, used only when the unified card doesn't
		// already set the value for both networks.
		$twitter_title       = ( $use_custom && ! empty( $unified['title'] ) ) ? '' : $this->post_meta( '_digispot_twitter_title' );
		$twitter_description = ( $use_custom && ! empty( $unified['description'] ) ) ? '' : $this->post_meta( '_digispot_twitter_description' );
		$twitter_image_url   = ( $use_custom && ! empty( $unified['image'] ) ) ? '' : $this->image_meta( '_digispot_twitter_image' );
		$twitter_image       = '' !== $twitter_image_url ? array( 'url' => $twitter_image_url, 'width' => '', 'height' => '', 'alt' => '' ) : $img;

		return array(
			'title'               => $title,
			'description'         => $description,
			'twitter_title'       => '' !== $twitter_title ? $twitter_title : $title,
			'twitter_description' => '' !== $twitter_description ? $twitter_description : $description,
			'twitter_image'       => $twitter_image,
			'site_name'           => ! empty( $unified['site_name'] ) ? (string) $unified['site_name'] : (string) get_bloginfo( 'name' ),
			'type'                => ! empty( $unified['og_type'] ) ? (string) $unified['og_type'] : ( 'product' === get_post_type( $post_id ) ? 'product' : ( ( $this->query && $this->query->is_single() ) ? 'article' : 'website' ) ),
			'locale'              => $this->social_locale( $unified ),
			'locale_alternates'   => Digispot_Multilingual::locale_alternates( $post_id ),
			'url'                 => (string) get_permalink( $post_id ),
			'twitter_handle'      => ! empty( $unified['twitter_handle'] ) ? (string) $unified['twitter_handle'] : '',
			'image'               => $img,
		);
	}

	// ------------------------------------------------------------------
	// Helpers.
	// ------------------------------------------------------------------

	/**
	 * @param string   $key
	 * @param callable $compute
	 * @return mixed
	 */
	/* ------------------------------------------------------ title templates */

	/** Post type / taxonomy behind the current type (for the template lookup). */
	private function subtype(): string {
		switch ( $this->type ) {
			case self::SINGULAR:
				$post = $this->post ? $this->post : get_post( $this->object_id );
				return $post ? $post->post_type : '';
			case self::TERM:
				$term = $this->query ? $this->query->get_queried_object() : null;
				return $term instanceof WP_Term ? $term->taxonomy : '';
			case self::POST_TYPE_ARCHIVE:
				return $this->archive_post_type();
		}
		return '';
	}

	/**
	 * Saved Titles & meta settings for this page type, or null (1.0.0 behaviour).
	 *
	 * @return array{title:string, description:string, noindex:bool, nofollow:bool}|null
	 */
	private function template() {
		return $this->remember(
			'template',
			function () {
				if ( ! class_exists( 'Digispot_Template_Store' ) || ( function_exists( 'digispot_module_enabled' ) && ! digispot_module_enabled( 'titles_meta' ) ) ) {
					return null;
				}
				$object = Digispot_Template_Store::object_for( $this->type, $this->subtype() );
				return '' === $object ? null : Digispot_Template_Store::get( $object );
			}
		);
	}

	/** Resolved template title/description, or '' when none is saved. */
	private function template_value( string $field ): string {
		$template = $this->template();
		if ( ! $template || '' === trim( (string) $template[ $field ] ) ) {
			return '';
		}
		return Digispot_Variable_Resolver::resolve( (string) $template[ $field ], $this->template_context(), true );
	}

	/** A per-page value with any known %variables% (such as %sep%) filled in. */
	private function page_value( string $key ): string {
		$value = $this->post_meta( $key );
		if ( '' === $value || false === strpos( $value, '%' ) || ! class_exists( 'Digispot_Variable_Resolver' ) ) {
			return $value;
		}
		return Digispot_Variable_Resolver::resolve( $value, $this->template_context(), false );
	}

	/** What the variables resolve against. */
	public function template_context(): array {
		return $this->remember(
			'template_context',
			function () {
				$q   = $this->query;
				$ctx = array(
					'type'  => $this->type,
					'paged' => $this->paged,
					'pages' => $q ? (int) $q->max_num_pages : 0,
				);
				switch ( $this->type ) {
					case self::SINGULAR:
						$post        = $this->post ? $this->post : get_post( $this->object_id );
						$ctx['post'] = $post;
						// Split posts (<!--nextpage-->) page through the `page` var.
						$ctx['paged'] = $q ? max( 1, (int) $q->get( 'page' ) ) : 1;
						$ctx['pages'] = $post ? substr_count( (string) $post->post_content, '<!--nextpage-->' ) + 1 : 1;
						break;
					case self::FRONT_POSTS:
						$ctx['post_type'] = 'post';
						break;
					case self::TERM:
						$ctx['term'] = $q ? $q->get_queried_object() : null;
						break;
					case self::AUTHOR:
						$ctx['user'] = get_userdata( $this->object_id );
						break;
					case self::POST_TYPE_ARCHIVE:
						$ctx['post_type'] = $this->archive_post_type();
						break;
					case self::SEARCH:
						$ctx['search'] = $q ? wp_strip_all_tags( (string) $q->get( 's' ) ) : '';
						break;
					case self::DATE:
						if ( $q ) {
							$ym     = (string) $q->get( 'm' ); // Plain permalinks: ?m=YYYYMM(DD).
							$year   = (int) ( $q->get( 'year' ) ? $q->get( 'year' ) : substr( $ym, 0, 4 ) );
							$month  = (int) ( $q->get( 'monthnum' ) ? $q->get( 'monthnum' ) : substr( $ym, 4, 2 ) );
							$day    = (int) ( $q->get( 'day' ) ? $q->get( 'day' ) : substr( $ym, 6, 2 ) );
							$format = $day ? (string) get_option( 'date_format' ) : ( $month ? 'F Y' : 'Y' );
							if ( $year ) {
								$ctx['date'] = date_i18n( $format, gmmktime( 0, 0, 0, max( 1, $month ), max( 1, $day ), $year ) );
							}
						}
						break;
				}
				return $ctx;
			}
		);
	}

	private function remember( string $key, callable $compute ) {
		if ( ! array_key_exists( $key, $this->memo ) ) {
			$this->memo[ $key ] = $compute();
		}
		return $this->memo[ $key ];
	}

	private function post_meta( string $key ): string {
		$value = $this->raw_meta( $key );
		// Same emptiness rule as 1.0.0 (empty()), value printed as stored.
		return ( ! empty( $value ) && is_scalar( $value ) ) ? (string) $value : '';
	}

	/**
	 * Same lookup as post_meta() but returns the raw value (array or scalar)
	 * un-stringified, for callers that need e.g. the social-unified array.
	 * A for_post() overlay value is consulted first when the key is present
	 * in $overrides['meta'] (including an intentionally empty string/array —
	 * the draft cleared the field), so a front-end request (no overrides) is
	 * byte-identical to before this method existed.
	 *
	 * @param string $key
	 * @return mixed
	 */
	private function raw_meta( string $key ) {
		if ( ! $this->object_id ) {
			return '';
		}
		if ( isset( $this->overrides['meta'] ) && array_key_exists( $key, $this->overrides['meta'] ) ) {
			return $this->overrides['meta'][ $key ];
		}
		return get_post_meta( $this->object_id, $key, true );
	}

	/**
	 * A Genesis per-page SEO value, so a page an owner set up under Genesis
	 * before installing Digispot keeps working after the upgrade: Digispot's
	 * own value always wins when it is set, this is only the fallback.
	 */
	private function genesis_meta( string $key ): string {
		if ( ! $this->object_id || ! class_exists( 'Digispot_Theme_Compat' ) || ! Digispot_Theme_Compat::genesis_active() ) {
			return '';
		}
		$value = get_post_meta( $this->object_id, $key, true );
		return ( ! empty( $value ) && is_scalar( $value ) ) ? (string) $value : '';
	}

	/**
	 * Genesis's per-page robots checkboxes, read only when Digispot has no
	 * robots value of its own for this page.
	 *
	 * @return array<string,bool>
	 */
	private function genesis_robots(): array {
		if ( ! $this->object_id || ! class_exists( 'Digispot_Theme_Compat' ) || ! Digispot_Theme_Compat::genesis_active() ) {
			return array();
		}
		$map = array(
			'_genesis_noindex'   => 'noindex',
			'_genesis_nofollow'  => 'nofollow',
			'_genesis_noarchive' => 'noarchive',
		);
		$robots = array();
		foreach ( $map as $meta_key => $directive ) {
			if ( '1' === (string) get_post_meta( $this->object_id, $meta_key, true ) ) {
				$robots[ $directive ] = true;
			}
		}
		return $robots;
	}

	/**
	 * Image field stored as a URL (or, tolerated, an attachment id).
	 */
	private function image_meta( string $key ): string {
		$value = $this->post_meta( $key );
		if ( '' !== $value && ctype_digit( $value ) ) {
			$value = (string) wp_get_attachment_url( (int) $value );
		}
		return $value;
	}

	/**
	 * og:locale for a post: a saved locale wins when it is in the page's own
	 * language; on a translation that inherited another language's locale the
	 * page's language is used instead.
	 */
	private function social_locale( array $unified ): string {
		$saved = ! empty( $unified['locale'] ) ? (string) $unified['locale'] : '';
		$post  = Digispot_Multilingual::post_locale( $this->object_id );
		if ( '' === $post ) {
			return '' !== $saved ? $saved : (string) get_locale();
		}
		$lang = static function ( string $locale ): string {
			return strtolower( substr( $locale, 0, strcspn( $locale, '_-' ) ) );
		};
		return ( '' !== $saved && $lang( $saved ) === $lang( $post ) ) ? $saved : $post;
	}

	/** Post whose language decides site-level strings (0 = the request's language). */
	private function language_post_id(): int {
		return ( self::SINGULAR === $this->type || self::FRONT_POSTS === $this->type ) ? $this->object_id : 0;
	}

	private function site_setting( string $key ): string {
		// Secondary language: the language plugin's translated site title/tagline, not our (default-language) copy.
		if ( ( 'site_title' === $key || 'meta_description' === $key ) && Digispot_Multilingual::is_secondary_language( $this->language_post_id() ) ) {
			return trim( (string) get_bloginfo( 'site_title' === $key ? 'name' : 'description' ) );
		}
		if ( ! class_exists( 'Digispot_AI' ) ) {
			return '';
		}
		$settings = Digispot_AI::get_site_settings_data();
		return ! empty( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
	}

	private function trim_text( string $text ): string {
		$text = trim( wp_strip_all_tags( str_replace( '><', '> <', $text ) ) );
		return '' === $text ? '' : (string) wp_trim_words( $text, self::DESCRIPTION_WORDS, '...' );
	}

	private function archive_post_type(): string {
		$post_type = $this->query ? $this->query->get( 'post_type' ) : '';
		if ( is_array( $post_type ) ) {
			$post_type = reset( $post_type );
		}
		return is_string( $post_type ) ? $post_type : '';
	}

	private function date_archive_link(): string {
		$q     = $this->query;
		$year  = (int) $q->get( 'year' );
		$month = (int) $q->get( 'monthnum' );
		$day   = (int) $q->get( 'day' );
		$m     = preg_replace( '/\D/', '', (string) $q->get( 'm' ) );
		if ( ! $year && strlen( $m ) >= 4 ) {
			$year  = (int) substr( $m, 0, 4 );
			$month = strlen( $m ) >= 6 ? (int) substr( $m, 4, 2 ) : 0;
			$day   = strlen( $m ) >= 8 ? (int) substr( $m, 6, 2 ) : 0;
		}
		if ( ! $year ) {
			return '';
		}
		if ( $q->is_day() && $month && $day ) {
			return (string) get_day_link( $year, $month, $day );
		}
		if ( $q->is_month() && $month ) {
			return (string) get_month_link( $year, $month );
		}
		return (string) get_year_link( $year );
	}

	/**
	 * Self-referencing canonical for page 2+ of an archive.
	 */
	private function paginate( string $url ): string {
		global $wp_rewrite;
		if ( $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->using_permalinks() && false === strpos( $url, '?' ) ) {
			return user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . $this->paged, 'paged' );
		}
		return add_query_arg( 'paged', $this->paged, $url );
	}
}
