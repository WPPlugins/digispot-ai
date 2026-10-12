<?php
/**
 * Schema graph composition: the nodes around a page's main schema node.
 *
 * Digispot_Schema_Types builds one node per page (an Article, a Product…).
 * This class adds what connects it into one entity graph, the way search
 * engines and AI answer engines read it:
 *  - a WebPage node, typed by the page's role (AboutPage, ContactPage,
 *    ItemPage, CollectionPage…), that the main node is the main entity of;
 *  - the author as one Person entity per WordPress user (name, bio, avatar,
 *    profile links) instead of an inline name on every post — the E-E-A-T
 *    signal;
 *  - FAQPage / HowTo nodes from the Digispot FAQ and How-to blocks;
 *  - CollectionPage / SearchResultsPage / ProfilePage nodes on archives.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Schema_Graph {

	/** Profile-link fields added to the user profile (key => label). */
	public static function profile_fields() {
		return array(
			'digispot_x'         => __( 'X (Twitter) profile URL', 'digispot-ai' ),
			'digispot_linkedin'  => __( 'LinkedIn profile URL', 'digispot-ai' ),
			'digispot_facebook'  => __( 'Facebook profile URL', 'digispot-ai' ),
			'digispot_instagram' => __( 'Instagram profile URL', 'digispot-ai' ),
			'digispot_youtube'   => __( 'YouTube channel URL', 'digispot-ai' ),
			'digispot_wikipedia' => __( 'Wikipedia page URL', 'digispot-ai' ),
		);
	}

	public static function init() {
		add_filter( 'user_contactmethods', array( __CLASS__, 'contact_methods' ) );
	}

	/**
	 * Profile links on Users → Profile; they become the author's sameAs.
	 *
	 * @param array $methods
	 * @return array
	 */
	public static function contact_methods( $methods ) {
		return array_merge( (array) $methods, self::profile_fields() );
	}

	/** Stable @id of a WordPress user's Person entity. */
	public static function author_id( $user_id ) {
		return trailingslashit( home_url() ) . '#/schema/person/' . md5( 'digispot-author-' . (int) $user_id );
	}

	/**
	 * The Person entity for a WordPress user.
	 *
	 * @param int $user_id
	 * @return array|null
	 */
	public static function author_node( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return null;
		}
		$node = array(
			'@type' => 'Person',
			'@id'   => self::author_id( $user->ID ),
			'name'  => html_entity_decode( $user->display_name, ENT_QUOTES, 'UTF-8' ),
			'url'   => get_author_posts_url( $user->ID ),
		);
		$bio = trim( wp_strip_all_tags( (string) get_the_author_meta( 'description', $user->ID ) ) );
		if ( '' !== $bio ) {
			$node['description'] = $bio;
		}
		$avatar = get_avatar_url( $user->ID, array( 'size' => 256 ) );
		if ( $avatar && get_option( 'show_avatars' ) ) {
			$node['image'] = array( '@type' => 'ImageObject', 'url' => $avatar, 'caption' => $node['name'] );
		}
		$same_as = array();
		if ( ! empty( $user->user_url ) ) {
			$same_as[] = esc_url_raw( $user->user_url );
		}
		foreach ( array_keys( self::profile_fields() ) as $key ) {
			$url = esc_url_raw( (string) get_user_meta( $user->ID, $key, true ) );
			if ( '' !== $url ) {
				$same_as[] = $url;
			}
		}
		if ( $same_as ) {
			$node['sameAs'] = array_values( array_unique( $same_as ) );
		}
		return $node;
	}

	/**
	 * WebPage subtype for a post from its role on the site.
	 *
	 * @param WP_Post $post
	 * @return string
	 */
	public static function role_type( $post ) {
		if ( 'product' === $post->post_type ) {
			return 'ItemPage';
		}
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === (int) $post->ID ) {
			return 'CollectionPage';
		}
		$slug = (string) $post->post_name;
		if ( 'page' === $post->post_type && preg_match( '/^(about|about-us|our-story|who-we-are)$/', $slug ) ) {
			return 'AboutPage';
		}
		if ( 'page' === $post->post_type && preg_match( '/^(contact|contact-us|get-in-touch)$/', $slug ) ) {
			return 'ContactPage';
		}
		/**
		 * Filters the WebPage type used for a post.
		 *
		 * @param string  $type WebPage or a subtype.
		 * @param WP_Post $post
		 */
		$type = apply_filters( 'digispot_schema_webpage_type', 'WebPage', $post );
		return in_array( $type, Digispot_Schema_Types::WEBPAGE_TYPES, true ) ? $type : 'WebPage';
	}

	/** First @type of a node as a string. */
	private static function first_type( $node ) {
		$type = is_array( $node ) && isset( $node['@type'] ) ? $node['@type'] : '';
		return is_array( $type ) ? (string) reset( $type ) : (string) $type;
	}

	/**
	 * Connect a singular page's main node and return the extra nodes.
	 *
	 * @param array|null $page_node   The page's main node (already @id'd), or null.
	 * @param int        $post_id
	 * @param bool       $has_site    Whether the WebSite node is on the page.
	 * @param bool       $generated   False for hand-written/imported JSON-LD: it is kept verbatim.
	 * @return array{0: array|null, 1: array[]} [page node, extra nodes]
	 */
	public static function compose( $page_node, $post_id, $has_site, $generated ) {
		$post  = get_post( $post_id );
		$extra = array();
		if ( ! $post ) {
			return array( $page_node, $extra );
		}

		$permalink  = (string) get_permalink( $post );
		$webpage_id = $permalink;
		$main_type  = self::first_type( $page_node );
		$is_webpage = in_array( $main_type, Digispot_Schema_Types::WEBPAGE_TYPES, true );

		if ( $generated && is_array( $page_node ) && ! isset( $page_node['@graph'] ) ) {
			if ( $is_webpage ) {
				$webpage_id = isset( $page_node['@id'] ) ? $page_node['@id'] : $permalink;
				$page_node  = self::decorate_webpage( $page_node, $post );
			} else {
				$webpage = self::decorate_webpage(
					array(
						'@type'         => self::role_type( $post ),
						'@id'           => $webpage_id,
						'url'           => $permalink,
						'name'          => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' ),
						'datePublished' => get_the_date( 'c', $post ),
						'dateModified'  => get_the_modified_date( 'c', $post ),
					),
					$post
				);
				if ( $has_site ) {
					$webpage['isPartOf'] = array( '@id' => trailingslashit( home_url() ) . '#website' );
				}
				$page_node['mainEntityOfPage'] = array( '@id' => $webpage_id );
				// A content node is part of its page; the page is part of the site.
				if ( in_array( $main_type, Digispot_Schema_Types::ARTICLE_TYPES, true ) ) {
					$page_node['isPartOf'] = array( '@id' => $webpage_id );
				}
				$webpage['mainEntity'] = array( '@id' => isset( $page_node['@id'] ) ? $page_node['@id'] : $webpage_id );
				$extra[]               = $webpage;
			}

			// One Person entity per author, referenced by @id.
			if ( isset( $page_node['author']['@id'] ) && $post->post_author ) {
				$author = self::author_node( (int) $post->post_author );
				if ( $author && $author['@id'] === $page_node['author']['@id'] ) {
					$page_node['author'] = array( '@id' => $author['@id'] );
					$extra[]             = $author;
				}
			}
		}

		// FAQ and How-to blocks add their own nodes unless the page already has that type.
		$present = array( $main_type );
		foreach ( self::block_nodes( $post ) as $node ) {
			$type = self::first_type( $node );
			if ( in_array( $type, $present, true ) || ( is_array( $page_node ) && self::graph_has_type( $page_node, $type ) ) ) {
				continue;
			}
			$node['@id'] = $permalink . '#' . strtolower( $type );
			$node['isPartOf'] = array( '@id' => $webpage_id );
			$present[] = $type;
			$extra[]   = $node;
		}

		// Videos found on the page (Digispot_Video_Index): one VideoObject each,
		// except those an explicit Video schema already describes.
		if ( class_exists( 'Digispot_Video_Index' ) ) {
			$videos = Digispot_Video_Index::schema_nodes( $post, $webpage_id, self::video_urls( $page_node ) );
			if ( $videos ) {
				$refs = array();
				foreach ( $videos as $video ) {
					$refs[] = array( '@id' => $video['@id'] );
					$extra[] = $video;
				}
				if ( $generated && is_array( $page_node ) && ! isset( $page_node['@graph'] ) && 'VideoObject' !== $main_type ) {
					$existing           = isset( $page_node['video'] ) ? ( isset( $page_node['video'][0] ) ? $page_node['video'] : array( $page_node['video'] ) ) : array();
					$page_node['video'] = array_merge( $existing, $refs );
				}
			}
		}

		return array( $page_node, $extra );
	}

	/** embedUrl / contentUrl of every VideoObject the page's own schema declares. */
	private static function video_urls( $schema ) {
		$urls = array();
		if ( ! is_array( $schema ) ) {
			return $urls;
		}
		$nodes = isset( $schema['@graph'] ) && is_array( $schema['@graph'] ) ? $schema['@graph'] : array( $schema );
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && in_array( 'VideoObject', (array) ( $node['@type'] ?? array() ), true ) ) {
				foreach ( array( 'embedUrl', 'contentUrl' ) as $key ) {
					if ( ! empty( $node[ $key ] ) && is_string( $node[ $key ] ) ) {
						$urls[] = $node[ $key ];
					}
				}
			}
		}
		return $urls;
	}

	/** Whether hand-written JSON-LD (possibly an @graph) already declares a type. */
	private static function graph_has_type( array $schema, $type ) {
		$nodes = isset( $schema['@graph'] ) && is_array( $schema['@graph'] ) ? $schema['@graph'] : array( $schema );
		foreach ( $nodes as $node ) {
			if ( in_array( $type, (array) ( is_array( $node ) && isset( $node['@type'] ) ? $node['@type'] : array() ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Language, primary image and breadcrumb reference on a WebPage node. */
	private static function decorate_webpage( array $node, $post ) {
		$node['inLanguage'] = get_bloginfo( 'language' );
		$thumb = get_the_post_thumbnail_url( $post, 'full' );
		if ( $thumb && empty( $node['primaryImageOfPage'] ) ) {
			$node['primaryImageOfPage'] = array( '@type' => 'ImageObject', 'url' => $thumb );
		}
		if ( self::breadcrumbs_on( $post ) ) {
			$node['breadcrumb'] = array( '@id' => get_permalink( $post ) . '#breadcrumb' );
		}
		return $node;
	}

	/** Whether the page prints the BreadcrumbList JSON-LD (Digispot_Breadcrumbs). */
	private static function breadcrumbs_on( $post ) {
		if ( ! class_exists( 'Digispot_Breadcrumbs' ) || ! get_option( Digispot_Breadcrumbs::OPT_ENABLED, true ) || ! get_option( Digispot_Breadcrumbs::OPT_JSONLD, true ) ) {
			return false;
		}
		return null !== ( new Digispot_Breadcrumbs() )->schema_for_post( $post );
	}

	/**
	 * FAQPage / HowTo nodes built from the post's Digispot FAQ and How-to blocks.
	 *
	 * @param WP_Post $post
	 * @return array[]
	 */
	public static function block_nodes( $post ) {
		if ( ! function_exists( 'parse_blocks' ) || '' !== (string) $post->post_password || ( false === strpos( $post->post_content, '<!-- wp:digispot/faq' ) && false === strpos( $post->post_content, '<!-- wp:digispot/howto' ) ) ) {
			return array();
		}
		$questions = array();
		$howto     = null;
		foreach ( self::flatten( parse_blocks( $post->post_content ) ) as $block ) {
			$attrs = isset( $block['attrs'] ) ? $block['attrs'] : array();
			if ( 'digispot/faq' === $block['blockName'] && ! empty( $attrs['items'] ) ) {
				$questions = array_merge( $questions, (array) $attrs['items'] );
			} elseif ( 'digispot/howto' === $block['blockName'] && null === $howto && ! empty( $attrs['steps'] ) ) {
				$howto = $attrs;
			}
		}

		$nodes = array();
		$faq   = Digispot_Schema_Types::faq_entities( $questions );
		if ( $faq ) {
			$nodes[] = array( '@type' => 'FAQPage', 'mainEntity' => $faq );
		}
		if ( $howto ) {
			$steps = Digispot_Schema_Types::howto_steps( $howto['steps'] );
			if ( $steps ) {
				$node = array(
					'@type' => 'HowTo',
					'name'  => ! empty( $howto['title'] ) ? wp_strip_all_tags( $howto['title'] ) : html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
					'step'  => $steps,
				);
				if ( ! empty( $howto['description'] ) ) {
					$node['description'] = wp_strip_all_tags( $howto['description'] );
				}
				if ( ! empty( $howto['totalTime'] ) ) {
					$node['totalTime'] = sanitize_text_field( $howto['totalTime'] );
				}
				$nodes[] = $node;
			}
		}
		return $nodes;
	}

	/** Blocks with their inner blocks, depth-first. */
	private static function flatten( array $blocks ) {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$out[] = $block;
			if ( ! empty( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::flatten( $block['innerBlocks'] ) );
			}
		}
		return $out;
	}

	/**
	 * The page node for an archive, search or blog-index request, or empty.
	 *
	 * @param bool $has_site Whether the WebSite node is on the page.
	 * @return array[]
	 */
	public static function archive_nodes( $has_site ) {
		if ( is_404() || is_singular() || ! ( is_archive() || is_search() || is_home() ) ) {
			return array();
		}
		$url = is_search() ? get_search_link() : self::current_url();
		if ( ! $url ) {
			return array();
		}

		$type  = is_search() ? 'SearchResultsPage' : ( is_author() ? 'ProfilePage' : 'CollectionPage' );
		$title = function_exists( 'wp_get_document_title' ) ? wp_get_document_title() : get_bloginfo( 'name' );
		$node  = array(
			'@type'      => $type,
			'@id'        => $url,
			'url'        => $url,
			'name'       => html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ),
			'inLanguage' => get_bloginfo( 'language' ),
		);
		if ( $has_site ) {
			$node['isPartOf'] = array( '@id' => trailingslashit( home_url() ) . '#website' );
		}
		$nodes = array();
		if ( is_author() ) {
			$author = self::author_node( (int) get_queried_object_id() );
			if ( $author ) {
				$node['mainEntity'] = array( '@id' => $author['@id'] );
				$nodes[]            = $author;
			}
		}
		array_unshift( $nodes, $node );
		return $nodes;
	}

	/** Canonical-ish URL of the current archive request (first page). */
	private static function current_url() {
		$object = get_queried_object();
		if ( $object instanceof WP_Term ) {
			$link = get_term_link( $object );
			return is_wp_error( $link ) ? '' : $link;
		}
		if ( $object instanceof WP_User ) {
			return get_author_posts_url( $object->ID );
		}
		if ( $object instanceof WP_Post_Type ) {
			return (string) get_post_type_archive_link( $object->name );
		}
		if ( is_home() ) {
			$posts_page = (int) get_option( 'page_for_posts' );
			return $posts_page ? (string) get_permalink( $posts_page ) : home_url( '/' );
		}
		if ( is_date() && isset( $GLOBALS['wp'] ) ) {
			return home_url( user_trailingslashit( (string) $GLOBALS['wp']->request ) );
		}
		return '';
	}
}

Digispot_Schema_Graph::init();
