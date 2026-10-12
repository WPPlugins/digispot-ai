<?php
/**
 * Main image priority (LCP): the image a page's Largest Contentful Paint
 * waits for loads first and is never lazy-loaded.
 *
 * Storage:
 *   post meta _digispot_lcp_image  {url, attachment_id, type: image|background, source: psi|manual, preload, set_at}
 *   option   digispot_lcp_rules    {post_type: {featured_image_is_main: bool}}
 *
 * Output (singular pages with the meta or a matching post-type rule only):
 *   - the chosen image: fetchpriority="high", loading="lazy" removed
 *     (wp_content_img_tag for content, wp_get_attachment_image_attributes
 *     for featured and builder images);
 *   - every other image loses a guessed fetchpriority="high", so one image
 *     claims priority;
 *   - a preload link in wp_head for background images and for images the
 *     page prints outside its content (builder or theme heroes).
 * Nothing is printed while a plugin that manages image loading is active.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Lcp_Image {

	const META   = '_digispot_lcp_image';
	const OPTION = 'digispot_lcp_rules';

	/** @var array|false|null Memo of target() for this request. */
	private static $target = null;

	/** @var string|null Test hook: name of a managing plugin (null = detect). */
	public static $manager = null;

	public static function init() {
		add_filter( 'wp_content_img_tag', array( __CLASS__, 'filter_content_img' ), 20, 3 );
		add_filter( 'wp_get_attachment_image_attributes', array( __CLASS__, 'filter_attachment_attrs' ), 20, 2 );
		add_action( 'wp_head', array( __CLASS__, 'print_preload' ), 2 );
	}

	/** Forget the per-request memo (tests, or after a change). */
	public static function reset() {
		self::$target = null;
	}

	/* ------------------------------------------------------------ step aside */

	/**
	 * Name of an active plugin that already manages image priority or
	 * preloading, or ''. We leave it in charge.
	 */
	public static function manager() {
		if ( null !== self::$manager ) {
			return (string) self::$manager;
		}
		$known = array(
			'IMAGE_PRIORITIZER_VERSION'      => 'Image Prioritizer',
			'OPTIMIZATION_DETECTIVE_VERSION' => 'Optimization Detective',
			'WP_ROCKET_VERSION'              => 'WP Rocket',
			'PERFMATTERS_VERSION'            => 'Perfmatters',
			'FLYING_PRESS_VERSION'           => 'FlyingPress',
			'NITROPACK_VERSION'              => 'NitroPack',
		);
		foreach ( $known as $constant => $name ) {
			if ( defined( $constant ) ) {
				return $name;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------ rules */

	public static function rules() {
		$saved = get_option( self::OPTION, array() );
		$out   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $type => $rule ) {
			if ( is_string( $type ) && post_type_exists( $type ) && is_array( $rule ) ) {
				$out[ $type ] = array( 'featured_image_is_main' => ! empty( $rule['featured_image_is_main'] ) );
			}
		}
		return $out;
	}

	public static function save_rules( array $input ) {
		$next = self::rules();
		foreach ( $input as $type => $rule ) {
			if ( is_string( $type ) && post_type_exists( $type ) && is_post_type_viewable( $type ) ) {
				$next[ $type ] = array( 'featured_image_is_main' => ! empty( $rule['featured_image_is_main'] ) );
			}
		}
		update_option( self::OPTION, $next, true );
		return $next;
	}

	/* ------------------------------------------------------------ target */

	/** Stored choice for a post, validated, or null. */
	public static function get( $post_id ) {
		$meta = get_post_meta( (int) $post_id, self::META, true );
		if ( ! is_array( $meta ) || ( empty( $meta['url'] ) && empty( $meta['attachment_id'] ) ) ) {
			return null;
		}
		return array(
			'url'           => (string) ( $meta['url'] ?? '' ),
			'attachment_id' => (int) ( $meta['attachment_id'] ?? 0 ),
			'type'          => 'background' === ( $meta['type'] ?? '' ) ? 'background' : 'image',
			'source'        => 'psi' === ( $meta['source'] ?? '' ) ? 'psi' : 'manual',
			'preload'       => ! empty( $meta['preload'] ),
			'set_at'        => (string) ( $meta['set_at'] ?? '' ),
		);
	}

	/**
	 * The main image for the page being shown, or false.
	 *
	 * @return array|false
	 */
	public static function target() {
		if ( null !== self::$target ) {
			return self::$target;
		}
		self::$target = false;
		if ( is_admin() || is_feed() || ! is_singular() || '' !== self::manager() ) {
			return false;
		}
		$post_id = (int) get_queried_object_id();
		$chosen  = $post_id ? self::get( $post_id ) : null;
		if ( ! $chosen ) {
			$rules = self::rules();
			$type  = (string) get_post_type( $post_id );
			$thumb = (int) get_post_thumbnail_id( $post_id );
			if ( $thumb && ! empty( $rules[ $type ]['featured_image_is_main'] ) ) {
				$chosen = array(
					'url'           => (string) wp_get_attachment_url( $thumb ),
					'attachment_id' => $thumb,
					'type'          => 'image',
					'source'        => 'rule',
					'preload'       => false,
					'set_at'        => '',
				);
			}
		}
		if ( $chosen ) {
			$chosen['key'] = self::url_key( $chosen['url'] );
			self::$target  = $chosen;
		}
		return self::$target;
	}

	/** Comparable form of an image URL: path without size suffix or extension. */
	public static function url_key( $url ) {
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		if ( '' === $path ) {
			return '';
		}
		$path = (string) preg_replace( '/\.[a-z0-9]{2,5}$/i', '', $path );
		return strtolower( (string) preg_replace( '/(?:-\d+x\d+|-scaled|-rotated|-e\d{10,})+$/i', '', $path ) );
	}

	/* ------------------------------------------------------------ output */

	/**
	 * wp_content_img_tag: priority for the main image, no guessed priority
	 * for any other.
	 *
	 * @param string $tag           <img> HTML.
	 * @param string $context       Filter context.
	 * @param int    $attachment_id Attachment id WordPress found (0 if none).
	 */
	public static function filter_content_img( $tag, $context = '', $attachment_id = 0 ) {
		$target = self::target();
		if ( ! $target || ! is_string( $tag ) ) {
			return $tag;
		}
		try {
			// A background main image: no <img> should compete with its preload.
			$is_main = 'background' !== $target['type'] && self::matches( $target, (int) $attachment_id, self::attr( $tag, 'src' ), self::attr( $tag, 'class' ) );
			return $is_main ? self::promote( $tag ) : self::demote( $tag );
		} catch ( \Throwable $e ) {
			return $tag;
		}
	}

	/**
	 * wp_get_attachment_image_attributes (featured images, builders).
	 *
	 * @param array   $attr       Attributes.
	 * @param WP_Post $attachment Attachment.
	 */
	public static function filter_attachment_attrs( $attr, $attachment = null ) {
		$target = self::target();
		if ( ! $target || ! is_array( $attr ) ) {
			return $attr;
		}
		$id = $attachment instanceof WP_Post ? (int) $attachment->ID : 0;
		if ( 'background' !== $target['type'] && self::matches( $target, $id, (string) ( $attr['src'] ?? '' ), (string) ( $attr['class'] ?? '' ) ) ) {
			$attr['fetchpriority'] = 'high';
			unset( $attr['loading'] );
		} elseif ( isset( $attr['fetchpriority'] ) && 'high' === $attr['fetchpriority'] ) {
			unset( $attr['fetchpriority'] );
		}
		return $attr;
	}

	private static function matches( array $target, $attachment_id, $src, $class ) {
		if ( $target['attachment_id'] ) {
			if ( $attachment_id === $target['attachment_id'] ) {
				return true;
			}
			if ( preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $m ) ) {
				return (int) $m[1] === $target['attachment_id'];
			}
		}
		return '' !== $target['key'] && '' !== $src && self::url_key( $src ) === $target['key'];
	}

	private static function attr( $tag, $name ) {
		return preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ? html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) : '';
	}

	/** fetchpriority="high", no loading="lazy". */
	public static function promote( $tag ) {
		$tag = (string) preg_replace( '/\s+loading\s*=\s*(["\'])lazy\1/i', '', $tag );
		if ( preg_match( '/\sfetchpriority\s*=/i', $tag ) ) {
			return (string) preg_replace( '/\sfetchpriority\s*=\s*(["\'])[^"\']*\1/i', ' fetchpriority="high"', $tag );
		}
		return (string) preg_replace( '/^<img\b/i', '<img fetchpriority="high"', $tag, 1 );
	}

	/** Drop a guessed fetchpriority="high". */
	public static function demote( $tag ) {
		return (string) preg_replace( '/\s+fetchpriority\s*=\s*(["\'])high\1/i', '', $tag );
	}

	/** Preload link for background images and images outside the content. */
	public static function print_preload() {
		$target = self::target();
		if ( ! $target || ( 'background' !== $target['type'] && empty( $target['preload'] ) ) || '' === $target['url'] ) {
			return;
		}
		$attrs = ' href="' . esc_url( $target['url'] ) . '"';
		if ( 'image' === $target['type'] && $target['attachment_id'] ) {
			$srcset = (string) wp_get_attachment_image_srcset( $target['attachment_id'], 'full' );
			$sizes  = (string) wp_get_attachment_image_sizes( $target['attachment_id'], 'full' );
			if ( '' !== $srcset ) {
				$attrs .= ' imagesrcset="' . esc_attr( $srcset ) . '"' . ( '' !== $sizes ? ' imagesizes="' . esc_attr( $sizes ) . '"' : '' );
			}
		}
		echo '<link rel="preload" as="image"' . $attrs . ' fetchpriority="high">' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped above.
	}

	/* ------------------------------------------------------------ writes */

	/**
	 * The stored value for a choice: attachment id resolved from the URL,
	 * and whether a preload link is needed (image not written in the content).
	 *
	 * @param int    $post_id Post.
	 * @param string $url     Image URL ('' with an attachment id).
	 * @param int    $attachment_id Attachment id (0 = resolve from the URL).
	 * @param string $type    image | background.
	 * @param string $source  psi | manual.
	 */
	public static function build_value( $post_id, $url, $attachment_id, $type, $source ) {
		$attachment_id = (int) $attachment_id;
		$url           = esc_url_raw( (string) $url );
		if ( ! $attachment_id && '' !== $url ) {
			$attachment_id = (int) attachment_url_to_postid( (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]{2,5}$)/i', '', $url ) );
		}
		if ( $attachment_id && '' === $url ) {
			$url = (string) wp_get_attachment_url( $attachment_id );
		}
		$type    = 'background' === $type ? 'background' : 'image';
		$content = (string) get_post_field( 'post_content', (int) $post_id );
		$in_body = ( $attachment_id && false !== strpos( $content, 'wp-image-' . $attachment_id ) )
			|| ( '' !== $url && false !== stripos( $content, (string) wp_basename( self::url_key( $url ) ) ) );
		$is_thumb = $attachment_id && (int) get_post_thumbnail_id( (int) $post_id ) === $attachment_id;
		return array(
			'url'           => $url,
			'attachment_id' => $attachment_id,
			'type'          => $type,
			'source'        => 'psi' === $source ? 'psi' : 'manual',
			'preload'       => 'image' === $type && ! $in_body && ! $is_thumb,
			'set_at'        => gmdate( 'c' ),
		);
	}

	/**
	 * Set or clear the main image through the fix engine (change history,
	 * undo, cache purge).
	 *
	 * @return array|WP_Error {status, message, batch_id}
	 */
	public static function apply( $post_id, array $choice ) {
		$post_id = (int) $post_id;
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'not_found', __( 'That page no longer exists.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fixplan-builder.php';
		$params = array(
			'post_id'       => $post_id,
			'url'           => (string) ( $choice['url'] ?? '' ),
			'attachment_id' => (int) ( $choice['attachment_id'] ?? 0 ),
			'type'          => (string) ( $choice['type'] ?? 'image' ),
			'source'        => (string) ( $choice['source'] ?? 'manual' ),
			'clear'         => ! empty( $choice['clear'] ),
		);
		$plan   = Digispot_FixPlan::from_array(
			Digispot_FixPlan_Builder::build_and_sign(
				array(
					array(
						'fix_id'    => 'fx_lcp_' . $post_id . '_' . substr( md5( wp_json_encode( $params ) . microtime() ), 0, 8 ),
						'operation' => 'set_lcp_image',
						'post_id'   => $post_id,
						'risk'      => 'low',
						'issue'     => 'core_web_vitals',
						'rationale' => $params['clear'] ? 'Stop prioritising the main image' : 'Load the main image first',
						'params'    => $params,
					),
				)
			)
		);
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$outcome = Digispot_Fix_Log_Recorder::run(
			array( 'source' => 'fix' ),
			static function () use ( $plan ) {
				return ( new Digispot_Fix_Executor() )->execute_plan( $plan, false );
			}
		);
		$res = $outcome['results'][0] ?? array( 'status' => 'failed', 'message' => '' );
		if ( 'applied' !== $res['status'] ) {
			return new WP_Error( 'apply_failed', '' !== (string) ( $res['message'] ?? '' ) ? (string) $res['message'] : __( 'The change could not be saved. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		self::reset();
		return array(
			'status'   => 'applied',
			'message'  => $params['clear'] ? __( 'The main image is no longer prioritised.', 'digispot-ai' ) : __( 'The main image now loads first. You can undo it from the change history.', 'digispot-ai' ),
			'batch_id' => (string) ( $outcome['fix_plan_id'] ?? '' ),
		);
	}

	/* ------------------------------------------------------------ reads */

	/**
	 * The LCP element from the page's last lab run (the Core Web Vitals
	 * check's cache, else the PageSpeed cache), without a new request.
	 */
	public static function last_element( $post_id ) {
		$url    = (string) get_permalink( (int) $post_id );
		$cached = get_transient( 'digispot_cwv_' . md5( $url ) );
		if ( is_array( $cached ) && isset( $cached['data'] ) ) {
			return array(
				'lcp'     => $cached['data']['lcp'] ?? null,
				'element' => is_array( $cached['data']['lcp_element'] ?? null ) ? $cached['data']['lcp_element'] : null,
			);
		}
		$psi = get_transient( 'digispot_psi_v2_' . md5( $url . '|mobile' ) );
		if ( is_array( $psi ) && isset( $psi['data'] ) ) {
			return array(
				'lcp'     => $psi['data']['lcp'] ?? null,
				'element' => is_array( $psi['data']['lcp_element'] ?? null ) ? $psi['data']['lcp_element'] : null,
			);
		}
		return array( 'lcp' => null, 'element' => null );
	}

	/**
	 * Images a page shows, for "Choose a different image": its featured image
	 * and the attachments written in its content.
	 *
	 * @return array<int,array{attachment_id:int,url:string,thumb:string,label:string}>
	 */
	public static function candidates( $post_id ) {
		$post_id = (int) $post_id;
		$ids     = array();
		$thumb   = (int) get_post_thumbnail_id( $post_id );
		if ( $thumb ) {
			$ids[ $thumb ] = __( 'Featured image', 'digispot-ai' );
		}
		if ( preg_match_all( '/wp-image-(\d+)/', (string) get_post_field( 'post_content', $post_id ), $m ) ) {
			foreach ( array_slice( array_unique( array_map( 'intval', $m[1] ) ), 0, 20 ) as $id ) {
				if ( ! isset( $ids[ $id ] ) ) {
					$ids[ $id ] = __( 'In the content', 'digispot-ai' );
				}
			}
		}
		$out = array();
		foreach ( $ids as $id => $label ) {
			$url = (string) wp_get_attachment_url( $id );
			if ( '' !== $url ) {
				$out[] = array(
					'attachment_id' => (int) $id,
					'url'           => $url,
					'thumb'         => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
					'label'         => $label,
				);
			}
		}
		return $out;
	}

	/** Everything the page detail card needs. */
	public static function payload( $post_id ) {
		$last = self::last_element( $post_id );
		return array(
			'post_id'    => (int) $post_id,
			'chosen'     => self::get( $post_id ),
			'lcp'        => $last['lcp'],
			'element'    => $last['element'],
			'candidates' => self::candidates( $post_id ),
			'manager'    => self::manager(),
			'rule'       => ! empty( self::rules()[ (string) get_post_type( (int) $post_id ) ]['featured_image_is_main'] ),
		);
	}
}
