<?php
/**
 * Image attributes: adds alt text (and, when switched on, a title) to images
 * that have none, when the page is displayed. Nothing is written to the
 * database.
 *
 * Alt text order: the image's own alt → the media library alt (tags with a
 * `wp-image-{id}` class) → the alt template (%image_name% by default, which
 * falls back to the page title for camera-style file names). A hand-written
 * alt="" in content marks a decorative image and is kept unless the owner
 * turns that off (see is_marked_decorative() for what counts as hand-written).
 * Settings: option `digispot_image_attributes`, edited in
 * Technical SEO → Titles & meta → Images (GET/POST /image-attributes).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Image_SEO {

	const OPTION = 'digispot_image_attributes';

	const CASINGS = array( 'none', 'title', 'sentence' );

	/** Variables offered on the Images card, besides the image ones. */
	const CARD_VARIABLES = array( 'image_name', 'image_title', 'title', 'sitename', 'focuskw', 'category', 'sep' );

	/**
	 * How many audit renders are running right now. While above zero the
	 * filter leaves images alone so the audit sees the author's own markup.
	 *
	 * @var int
	 */
	private static $suspended = 0;

	/** Stop filling images (the audit is rendering). Pair with resume(). */
	public static function suspend() {
		self::$suspended++;
	}

	/** Undo one suspend(). */
	public static function resume() {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	/**
	 * Whether this request is the audit fetching a page of this site
	 * (Digispot_Page_Fetcher's user agent). The audit must see the alt text
	 * the author wrote, not the text this filter would add.
	 */
	private static function is_audit_fetch() {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		return 0 === strpos( $agent, 'DigispotSEO/' ) && false !== strpos( $agent, '+rendered-audit' );
	}

	public function __construct() {
		// Priority 99: after shortcodes, blocks and WordPress's own image attributes.
		add_filter( 'the_content', array( $this, 'add_missing_alt_tags' ), 99 );
		add_filter( 'post_thumbnail_html', array( $this, 'filter_thumbnail' ), 99, 2 );
		add_filter( 'woocommerce_single_product_image_thumbnail_html', array( $this, 'filter_thumbnail' ), 99 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/* ------------------------------------------------------------ settings */

	/** @return array{alt_fallback:bool, alt_template:string, title_fallback:bool, title_template:string, casing:string, respect_decorative:bool} */
	public static function defaults() {
		return array(
			'alt_fallback'       => true,
			'alt_template'       => '%image_name%',
			'title_fallback'     => false,
			'title_template'     => '%title%',
			'casing'             => 'title',
			'respect_decorative' => true,
		);
	}

	/** Saved settings over the defaults (a site updating from 1.0.0 has none saved). */
	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		return self::clean( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * Validate $input over $base; unknown keys are dropped.
	 *
	 * @param array $input Raw values.
	 * @param array $base  Values for keys $input does not send.
	 */
	private static function clean( array $input, array $base ) {
		$out = $base;
		foreach ( array( 'alt_fallback', 'title_fallback', 'respect_decorative' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = (bool) $input[ $key ];
			}
		}
		foreach ( array( 'alt_template', 'title_template' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = Digispot_Template_Store::clean_template( $input[ $key ] );
			}
		}
		if ( isset( $input['casing'] ) && in_array( $input['casing'], self::CASINGS, true ) ) {
			$out['casing'] = $input['casing'];
		}
		return $out;
	}

	/**
	 * Save the fields present in $input (partial updates keep the rest).
	 *
	 * @return array The saved settings.
	 */
	public static function save( array $input ) {
		$next = self::clean( $input, self::settings() );
		update_option( self::OPTION, $next, true );
		return $next;
	}

	/** Whether visitors get alt text on images that have none (the audit uses this). */
	public static function fills_missing_alt() {
		$s = self::settings();
		return $s['alt_fallback'] && '' !== trim( $s['alt_template'] );
	}

	/** Whether alt="" is kept as a decorative image (the audit uses this). */
	public static function respects_decorative() {
		return self::settings()['respect_decorative'];
	}

	/**
	 * Whether an image's alt="" was written by hand to mark it decorative.
	 * Generated markup prints alt="" whenever the media library has no alt, so
	 * there it means "not filled in": wp_get_attachment_image() (class
	 * attachment-*), the block and classic editors (class wp-image-{id}) when
	 * the alt field is left blank, and page builders, whose image widgets take
	 * alt from the media library (Elementor's Image widget and Image Carousel
	 * print alt="" with neither class). role="presentation" or "none", or
	 * aria-hidden="true", still mark any image decorative.
	 *
	 * @param array            $attrs Tag attributes (class, role, aria-hidden); the caller has checked alt is empty.
	 * @param WP_Post|int|null $post  Page the image is shown on.
	 */
	public static function is_marked_decorative( array $attrs, $post = null ) {
		$role = strtolower( trim( (string) ( $attrs['role'] ?? '' ) ) );
		if ( 'presentation' === $role || 'none' === $role || 'true' === strtolower( trim( (string) ( $attrs['aria-hidden'] ?? '' ) ) ) ) {
			return true;
		}
		if ( preg_match( '/(?:^|\s)(?:wp-image-\d+|attachment-[\w-]+)(?:\s|$)/i', (string) ( $attrs['class'] ?? '' ) ) ) {
			return false;
		}
		$post = $post ? get_post( $post ) : null;
		return ! ( $post && class_exists( 'Digispot_Builder_Registry' ) && '' !== Digispot_Builder_Registry::builder_for( $post ) );
	}

	/**
	 * Decorative image in audit data (Digispot_Checker_Images image rows):
	 * an alt attribute that is empty and marked decorative. Ignores the
	 * respect_decorative setting; callers check that.
	 *
	 * @param array            $image Image row: has_alt_attribute, alt, class, role, aria_hidden.
	 * @param WP_Post|int|null $post  Page the image is shown on.
	 */
	public static function is_decorative_image( array $image, $post = null ) {
		if ( empty( $image['has_alt_attribute'] ) || '' !== trim( (string) ( $image['alt'] ?? '' ) ) ) {
			return false;
		}
		return self::is_marked_decorative(
			array(
				'class'       => $image['class'] ?? '',
				'role'        => $image['role'] ?? '',
				'aria-hidden' => $image['aria_hidden'] ?? '',
			),
			$post
		);
	}

	/* ------------------------------------------------------------ filters */

	/**
	 * the_content: fill missing alt (and title) on every image.
	 *
	 * @param string $content Post content HTML.
	 * @return string
	 */
	public function add_missing_alt_tags( $content ) {
		return $this->filter( $content, get_post(), true );
	}

	/**
	 * post_thumbnail_html / WooCommerce product image. WordPress prints alt=""
	 * here whenever the media library has no alt, so an empty alt is not the
	 * author marking a decorative image and is filled like a missing one.
	 *
	 * @param string   $html    Image HTML.
	 * @param int|null $post_id Post the image belongs to (featured images).
	 * @return string
	 */
	public function filter_thumbnail( $html, $post_id = null ) {
		return $this->filter( $html, get_post( $post_id ? (int) $post_id : null ), false );
	}

	/**
	 * @param mixed        $html        HTML from the filter.
	 * @param WP_Post|null $post        Page the images are shown on.
	 * @param bool         $in_content  alt="" can mean decorative (content), or not (generated markup).
	 * @return mixed
	 */
	private function filter( $html, $post, $in_content ) {
		if ( self::$suspended > 0 || ! is_string( $html ) || '' === $html || false === stripos( $html, '<img' ) ) {
			return $html;
		}
		if ( is_admin() || wp_is_json_request() || is_feed() || self::is_audit_fetch() ) {
			return $html;
		}
		try {
			return self::process( $html, $post instanceof WP_Post ? $post : null, $in_content, class_exists( 'WP_HTML_Tag_Processor' ) );
		} catch ( \Throwable $e ) {
			return $html;
		}
	}

	/**
	 * Fill alt/title on every <img> in $html. Public so the self-test can run
	 * both parsers; the filters above are the only production callers.
	 *
	 * @param string       $html          HTML.
	 * @param WP_Post|null $post          Page the images are shown on.
	 * @param bool         $in_content    See filter().
	 * @param bool         $use_processor WP_HTML_Tag_Processor (WordPress 6.2+) or the regex fallback.
	 * @return string
	 */
	public static function process( $html, $post, $in_content = true, $use_processor = true ) {
		$settings = self::settings();
		if ( ! $settings['alt_fallback'] && ! $settings['title_fallback'] ) {
			return $html;
		}
		$keep_empty_alt = $in_content && $settings['respect_decorative'];
		return $use_processor
			? self::process_with_tag_processor( $html, $post, $settings, $keep_empty_alt )
			: self::process_with_regex( $html, $post, $settings, $keep_empty_alt );
	}

	private static function process_with_tag_processor( $html, $post, array $settings, $keep_empty_alt ) {
		$tags    = new WP_HTML_Tag_Processor( $html );
		$changed = false;
		while ( $tags->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$attrs = array();
			foreach ( array( 'alt', 'title', 'src', 'class', 'role', 'aria-hidden', 'data-src', 'data-lazy-src', 'data-original' ) as $name ) {
				$value = $tags->get_attribute( $name );
				if ( null !== $value ) {
					// A bare attribute (`<img alt>`) reads as true: treat it as empty.
					$attrs[ $name ] = true === $value ? '' : (string) $value;
				}
			}
			foreach ( self::attributes_to_add( $attrs, $post, $settings, $keep_empty_alt ) as $name => $value ) {
				$tags->set_attribute( $name, $value );
				$changed = true;
			}
		}
		return $changed ? $tags->get_updated_html() : $html;
	}

	/** WordPress 6.0–6.1: find tags by pattern, read attributes with wp_kses_hair(). */
	private static function process_with_regex( $html, $post, array $settings, $keep_empty_alt ) {
		// Blank out <script>/<style> bodies (same length) so tags inside them are never matched.
		$scan = (string) preg_replace_callback(
			'@<(script|style)\b[^>]*>.*?</\1\s*>@is',
			static function ( $m ) {
				return str_repeat( ' ', strlen( $m[0] ) );
			},
			$html
		);
		if ( ! preg_match_all( '/<img\b[^>]*>/i', $scan, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		// Replace from the end so earlier offsets stay valid.
		foreach ( array_reverse( $matches[0] ) as $match ) {
			$offset = (int) $match[1];
			$tag    = substr( $html, $offset, strlen( $match[0] ) );
			$attrs  = array();
			$parsed = array();
			$inner  = (string) preg_replace( '/^<img\b|\/?>$/i', '', $tag );
			// data: is allowed so a lazy-load placeholder src is read as it is.
			foreach ( wp_kses_hair( $inner, array_merge( wp_allowed_protocols(), array( 'data' ) ) ) as $name => $attr ) {
				$parsed[ strtolower( $name ) ] = $attr;
				$attrs[ strtolower( $name ) ]  = 'y' === $attr['vless'] ? '' : html_entity_decode( (string) $attr['value'], ENT_QUOTES, 'UTF-8' );
			}
			$add = self::attributes_to_add( $attrs, $post, $settings, $keep_empty_alt );
			if ( ! $add ) {
				continue;
			}
			$new = $tag;
			foreach ( $add as $name => $value ) {
				$pair = $name . '="' . esc_attr( $value ) . '"';
				if ( isset( $parsed[ $name ] ) ) {
					// Replace the existing (empty) attribute where it stands.
					$new = str_replace( $parsed[ $name ]['whole'], $pair, $new );
				} else {
					$new = '<img ' . $pair . substr( $new, 4 );
				}
			}
			$html = substr_replace( $html, $new, $offset, strlen( $tag ) );
		}
		return $html;
	}

	/**
	 * The attributes to set on one image.
	 *
	 * @param array<string,string> $attrs          Attributes present on the tag.
	 * @param WP_Post|null         $post           Page the image is shown on.
	 * @param array                $settings       settings().
	 * @param bool                 $keep_empty_alt A hand-written alt="" is decorative.
	 * @return array<string,string> name => plain-text value (callers escape).
	 */
	private static function attributes_to_add( array $attrs, $post, array $settings, $keep_empty_alt ) {
		$add = array();
		$ctx = null;

		$alt        = isset( $attrs['alt'] ) ? trim( $attrs['alt'] ) : null;
		$decorative = null !== $alt && $keep_empty_alt && self::is_marked_decorative( $attrs, $post );
		if ( $settings['alt_fallback'] && '' === (string) $alt && ! $decorative ) {
			$value = self::library_alt( $attrs, $post );
			if ( '' === $value ) {
				$ctx   = self::context( $attrs, $post, $settings );
				$value = self::resolve( $settings['alt_template'], $ctx );
			}
			if ( '' !== $value ) {
				$add['alt'] = $value;
			}
		}

		if ( $settings['title_fallback'] && '' === trim( (string) ( $attrs['title'] ?? '' ) ) ) {
			$ctx   = $ctx ? $ctx : self::context( $attrs, $post, $settings );
			$value = self::resolve( $settings['title_template'], $ctx );
			if ( '' !== $value ) {
				$add['title'] = $value;
			}
		}
		return $add;
	}

	/** Resolve a template; an empty result falls back to the page title. */
	private static function resolve( $template, array $ctx ) {
		$value = '' === trim( $template ) ? '' : Digispot_Variable_Resolver::resolve( $template, $ctx, true );
		if ( '' === $value && '' !== trim( $template ) ) {
			$value = Digispot_Variable_Resolver::resolve( '%title%', $ctx, true );
		}
		return trim( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
	}

	/** Attachment id from a `wp-image-{id}` class, 0 when there is none. */
	private static function attachment_id( array $attrs ) {
		return isset( $attrs['class'] ) && preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $attrs['class'], $m ) ? (int) $m[1] : 0;
	}

	/**
	 * Media library alt for a `wp-image-{id}` tag (post meta, cached by
	 * WordPress). On a multilingual site, the translation of the image in the
	 * page's language wins when it has its own alt.
	 */
	private static function library_alt( array $attrs, $post ) {
		$id = self::attachment_id( $attrs );
		if ( ! $id ) {
			return '';
		}
		if ( $post && class_exists( 'Digispot_Multilingual' ) && Digispot_Multilingual::is_active() ) {
			$lang         = Digispot_Multilingual::post_language( (int) $post->ID );
			$translations = '' !== $lang ? Digispot_Multilingual::translations( $id ) : array();
			if ( ! empty( $translations[ $lang ] ) && (int) $translations[ $lang ] !== $id ) {
				$translated = trim( wp_strip_all_tags( (string) get_post_meta( (int) $translations[ $lang ], '_wp_attachment_image_alt', true ) ) );
				if ( '' !== $translated ) {
					return $translated;
				}
			}
		}
		return trim( wp_strip_all_tags( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) );
	}

	/** Resolver context for one image. */
	private static function context( array $attrs, $post, array $settings ) {
		$ctx = array(
			'paged'      => 1,
			'pages'      => 1,
			'image_name' => self::apply_casing( self::image_name( self::image_url( $attrs ) ), $settings['casing'] ),
		);
		if ( $post ) {
			$ctx['post'] = $post;
		}
		$uses_title = false !== strpos( $settings['alt_template'] . $settings['title_template'], '%image_title%' );
		$id         = $uses_title ? self::attachment_id( $attrs ) : 0;
		if ( $id ) {
			$title                = (string) get_post_field( 'post_title', $id );
			$ctx['image_title'] = self::is_camera_name( $title ) ? '' : self::apply_casing( trim( $title ), $settings['casing'] );
		}
		return $ctx;
	}

	/** The real image URL: lazy-load plugins keep it in data-* while src holds a placeholder. */
	private static function image_url( array $attrs ) {
		$src = trim( (string) ( $attrs['src'] ?? '' ) );
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			foreach ( array( 'data-src', 'data-lazy-src', 'data-original' ) as $name ) {
				if ( ! empty( $attrs[ $name ] ) ) {
					return trim( $attrs[ $name ] );
				}
			}
			return '';
		}
		return $src;
	}

	/**
	 * Readable name from an image URL: no folder, extension, query or size
	 * suffix (-300x200, -scaled, -rotated, -e{timestamp}); dashes and
	 * underscores become spaces. Empty for camera-style names (IMG_2034).
	 */
	public static function image_name( $url ) {
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		if ( '' === $path ) {
			return '';
		}
		$name = pathinfo( wp_basename( rawurldecode( $path ) ), PATHINFO_FILENAME );
		$name = (string) preg_replace( '/(?:-\d+x\d+|-scaled|-rotated|-e\d{10,})+$/i', '', $name );
		if ( self::is_camera_name( $name ) ) {
			return '';
		}
		$name = trim( (string) preg_replace( '/\s+/', ' ', str_replace( array( '-', '_' ), ' ', $name ) ) );
		return $name;
	}

	/**
	 * Names a camera, phone or tool gave the file (IMG_2034, DSC01234,
	 * Screenshot 2026-09-29 at 10.30.00, PXL_20260101_123456, a hash), or
	 * mostly digits: no use as alt text.
	 */
	public static function is_camera_name( $name ) {
		$name = strtolower( trim( (string) $name ) );
		if ( '' === $name ) {
			return true;
		}
		$words = '(?:img|image|dsc[nf]?|dcim|pxl|mvimg|gopr|gp|sam|imag|pic|photo|screenshot|screen[\s_\-]*shot|whatsapp[\s_\-]*image|fb[\s_\-]*img|signal|received|unnamed|download|untitled|scan)';
		// A camera word followed by digits, dates and short letter runs only ("at", "wa").
		if ( preg_match( '/^' . $words . '(?:[\s_\-\.\(\)]*(?:\d+|[a-z]{1,3}(?=[\s_\-\.\(\)\d]|$)))*[\s_\-\.\(\)]*$/', $name ) ) {
			return true;
		}
		// A hash or uuid.
		if ( preg_match( '/^[a-f0-9]{16,}$|^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $name ) ) {
			return true;
		}
		// Mostly digits (20260101_123456, 00123).
		$compact = (string) preg_replace( '/[\s_\-\.\(\)]+/', '', $name );
		$digits  = strlen( (string) preg_replace( '/\D+/', '', $compact ) );
		return '' === $compact || ( $digits >= 4 && $digits / strlen( $compact ) >= 0.6 );
	}

	/**
	 * Casing for text taken from file names and media titles. "title"
	 * capitalises the first letter of each word and leaves the rest as it is
	 * (what 1.0.0 did); "sentence" lowercases and capitalises the first letter.
	 */
	public static function apply_casing( $text, $casing ) {
		$text = (string) $text;
		if ( '' === $text || 'none' === $casing ) {
			return $text;
		}
		$upper_first = static function ( $word ) {
			return function_exists( 'mb_substr' )
				? mb_strtoupper( mb_substr( $word, 0, 1 ) ) . mb_substr( $word, 1 )
				: ucfirst( $word );
		};
		if ( 'sentence' === $casing ) {
			return $upper_first( function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text ) );
		}
		return implode( ' ', array_map( $upper_first, explode( ' ', $text ) ) );
	}

	/* ------------------------------------------------------------ REST */

	public static function register_routes() {
		$can = static function () {
			return class_exists( 'Digispot_Role_Manager' ) ? ( new Digispot_Role_Manager() )->can_manage_seo() : current_user_can( 'manage_options' );
		};
		$template = array(
			'type'      => 'string',
			'maxLength' => Digispot_Template_Store::MAX_TEMPLATE,
		);
		$fields   = array(
			'alt_fallback'       => array( 'type' => 'boolean' ),
			'alt_template'       => $template,
			'title_fallback'     => array( 'type' => 'boolean' ),
			'title_template'     => $template,
			'casing'             => array(
				'type' => 'string',
				'enum' => self::CASINGS,
			),
			'respect_decorative' => array( 'type' => 'boolean' ),
		);
		register_rest_route(
			'digispot-ai/v1',
			'/image-attributes',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $can,
					'callback'            => array( __CLASS__, 'rest_payload' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
					'callback'            => static function ( $request ) use ( $fields ) {
						self::save( array_intersect_key( (array) $request->get_params(), $fields ) );
						return self::rest_payload();
					},
					'args'                => $fields,
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/image-attributes/preview',
			array(
				'methods'             => 'POST',
				'permission_callback' => $can,
				'callback'            => static function ( $request ) use ( $fields ) {
					$draft = self::clean( array_intersect_key( (array) $request->get_params(), $fields ), self::settings() );
					return rest_ensure_response( self::preview( $draft ) );
				},
				'args'                => $fields,
			)
		);
	}

	/** GET /image-attributes. */
	public static function rest_payload() {
		$settings  = self::settings();
		$all       = function_exists( 'digispot_titles_meta_variables' ) ? digispot_titles_meta_variables() : array();
		$variables = array();
		foreach ( self::CARD_VARIABLES as $name ) {
			if ( isset( $all[ $name ] ) ) {
				$variables[] = array(
					'name'  => $name,
					'label' => $all[ $name ][0],
				);
			}
		}
		return rest_ensure_response(
			array(
				'settings'  => $settings,
				'defaults'  => self::defaults(),
				'saved'     => false !== get_option( self::OPTION, false ),
				'variables' => $variables,
				'preview'   => self::preview( $settings ),
			)
		);
	}

	/**
	 * What an image without alt text would get, on a real image from the media
	 * library (the newest one), shown on the page it was uploaded to or else
	 * the newest post.
	 *
	 * @return array{image_url:string, file:string, page_title:string, alt:string, title:string, library_alt:string}|null
	 */
	public static function preview( array $settings ) {
		$images = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'post_status'    => 'inherit',
				'numberposts'    => 1,
				'no_found_rows'  => true,
			)
		);
		if ( ! $images ) {
			return null;
		}
		$image = $images[0];
		$url   = (string) wp_get_attachment_url( $image->ID );
		$page  = $image->post_parent ? get_post( $image->post_parent ) : null;
		if ( ! $page || 'publish' !== $page->post_status ) {
			$latest = get_posts(
				array(
					'post_type'     => array( 'post', 'page' ),
					'numberposts'   => 1,
					'no_found_rows' => true,
				)
			);
			$page   = $latest ? $latest[0] : null;
		}
		$attrs = array(
			'src'   => $url,
			'class' => 'wp-image-' . (int) $image->ID,
		);
		$ctx   = self::context( $attrs, $page, $settings );
		return array(
			'image_url'   => (string) wp_get_attachment_image_url( $image->ID, 'thumbnail' ),
			'file'        => wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
			'page_title'  => $page ? html_entity_decode( (string) get_the_title( $page ), ENT_QUOTES, 'UTF-8' ) : '',
			'library_alt' => trim( (string) get_post_meta( $image->ID, '_wp_attachment_image_alt', true ) ),
			'alt'         => self::resolve( $settings['alt_template'], $ctx ),
			'title'       => self::resolve( $settings['title_template'], $ctx ),
		);
	}
}
