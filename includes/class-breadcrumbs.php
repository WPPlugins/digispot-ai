<?php
/**
 * Breadcrumbs.
 *
 * Builds a breadcrumb trail for the current request and exposes it three ways:
 *  - `BreadcrumbList` JSON-LD emitted in <head> (rich-result eligible);
 *  - a visual trail via the [digispot_breadcrumbs] shortcode;
 *  - a `digispot_breadcrumbs()` template function for theme authors.
 *
 * The trail is derived from WordPress context (singular post ancestry,
 * taxonomy hierarchy, archives, search, 404) — no stored config needed.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Breadcrumbs {

    /** Option flags (default on). */
    const OPT_ENABLED   = 'digispot_breadcrumbs_enabled';
    const OPT_JSONLD    = 'digispot_breadcrumbs_jsonld';
    const OPT_HOME_LABEL = 'digispot_breadcrumbs_home_label';

    public function init() {
        if ( ! $this->is_enabled() ) {
            return;
        }
        // Emit JSON-LD late in head so it sits alongside the other schema.
        add_action( 'wp_head', array( $this, 'output_jsonld' ), 11 );
        add_shortcode( 'digispot_breadcrumbs', array( $this, 'shortcode' ) );
        add_action( 'init', array( $this, 'register_block' ) );
        // Themes that declare add_theme_support( 'digispot-breadcrumbs' ) get the
        // trail above the content of single posts and pages automatically.
        add_filter( 'the_content', array( $this, 'auto_placement' ), 5 );
    }

    public function register_block() {
        if ( function_exists( 'register_block_type' ) ) {
            register_block_type( __DIR__ . '/blocks/breadcrumbs', array( 'render_callback' => array( $this, 'render_block' ) ) );
        }
    }

    /**
     * Breadcrumbs block (server-rendered).
     *
     * @param array $attributes Block attributes.
     */
    public function render_block( $attributes = array() ) {
        $separator = isset( $attributes['separator'] ) && '' !== trim( (string) $attributes['separator'] ) ? (string) $attributes['separator'] : '&rsaquo;';
        $html      = $this->render( array( 'separator' => esc_html( $separator ) ) );
        return '' === $html ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
    }

    /**
     * the_content: prepend the trail for themes that opt in, once, on the
     * main singular query only.
     *
     * @param string $content Post content.
     */
    public function auto_placement( $content ) {
        static $done = false;
        if ( $done || ! current_theme_supports( 'digispot-breadcrumbs' ) || ! is_singular() || ! in_the_loop() || ! is_main_query() || is_front_page() ) {
            return $content;
        }
        if ( function_exists( 'has_block' ) && has_block( 'digispot/breadcrumbs' ) ) {
            return $content;
        }
        $done = true;
        return $this->render() . $content;
    }

    private function is_enabled() {
        return (bool) get_option( self::OPT_ENABLED, true );
    }

    private function home_label() {
        $label = get_option( self::OPT_HOME_LABEL, '' );
        return $label !== '' ? $label : __( 'Home', 'digispot-ai' );
    }

    /**
     * Build the breadcrumb trail for the current request.
     *
     * @return array<int, array{label: string, url: string}> Ordered crumbs,
     *         home first, current page last (current has an empty url).
     */
    public function build_trail() {
        $crumbs = array();
        $crumbs[] = array( 'label' => $this->home_label(), 'url' => home_url( '/' ) );

        if ( is_front_page() ) {
            return $crumbs;
        }

        if ( is_singular() ) {
            return array_merge( $crumbs, $this->singular_crumbs( get_queried_object() ) );
        }

        if ( is_category() || is_tag() || is_tax() ) {
            $term = get_queried_object();
            if ( $term && isset( $term->taxonomy ) ) {
                foreach ( array_reverse( get_ancestors( $term->term_id, $term->taxonomy ) ) as $anc ) {
                    $t = get_term( $anc, $term->taxonomy );
                    if ( $t && ! is_wp_error( $t ) ) {
                        $crumbs[] = array( 'label' => $t->name, 'url' => get_term_link( $t ) );
                    }
                }
                $crumbs[] = array( 'label' => $term->name, 'url' => '' );
            }
            return $crumbs;
        }

        if ( is_post_type_archive() ) {
            $crumbs[] = array( 'label' => post_type_archive_title( '', false ), 'url' => '' );
            return $crumbs;
        }

        if ( is_author() ) {
            $crumbs[] = array( 'label' => get_the_author_meta( 'display_name', get_queried_object_id() ), 'url' => '' );
            return $crumbs;
        }

        if ( is_search() ) {
            /* translators: %s: the search query entered by the visitor. */
            $crumbs[] = array( 'label' => sprintf( __( 'Search results for "%s"', 'digispot-ai' ), get_search_query() ), 'url' => '' );
            return $crumbs;
        }

        if ( is_404() ) {
            $crumbs[] = array( 'label' => __( '404 Not Found', 'digispot-ai' ), 'url' => '' );
            return $crumbs;
        }

        if ( is_year() || is_month() || is_day() ) {
            $crumbs[] = array( 'label' => get_the_archive_title(), 'url' => '' );
            return $crumbs;
        }

        return $crumbs;
    }

    /**
     * Crumbs after "Home" for one post: page ancestors, or the primary
     * category chain for posts, then the post itself (empty url).
     *
     * @param WP_Post $post
     * @return array<int, array{label: string, url: string}>
     */
    private function singular_crumbs( $post ) {
        $crumbs = array();

        // For hierarchical post types, walk the ancestor chain.
        if ( is_post_type_hierarchical( get_post_type( $post ) ) ) {
            $ancestors = array_reverse( get_post_ancestors( $post ) );
            foreach ( $ancestors as $ancestor_id ) {
                $crumbs[] = array( 'label' => get_the_title( $ancestor_id ), 'url' => get_permalink( $ancestor_id ) );
            }
        } else {
            // For posts, include the primary category chain if present.
            $primary = Digispot_Primary_Term::main_term( (int) $post->ID, 'category' );
            if ( $primary ) {
                foreach ( array_reverse( get_ancestors( $primary->term_id, 'category' ) ) as $anc ) {
                    $term = get_term( $anc, 'category' );
                    if ( $term && ! is_wp_error( $term ) ) {
                        $crumbs[] = array( 'label' => $term->name, 'url' => get_term_link( $term ) );
                    }
                }
                $crumbs[] = array( 'label' => $primary->name, 'url' => get_term_link( $primary ) );
            }
        }

        $crumbs[] = array( 'label' => get_the_title( $post ), 'url' => '' );
        return $crumbs;
    }

    /**
     * Build the BreadcrumbList schema for the current request.
     *
     * @return array|null Schema array, or null when there's nothing meaningful
     *         to mark up (e.g. the front page alone).
     */
    public function build_schema() {
        return $this->schema_from_trail( $this->build_trail(), is_singular() ? get_permalink() : '' );
    }

    /**
     * BreadcrumbList schema for one post, independent of the main query
     * (the live-score preview scores a post outside its own request).
     *
     * Mirrors build_trail(): the static front page and the posts page get
     * only "Home" live (is_front_page() / is_home()), so no schema here.
     * Both only apply while show_on_front is 'page'.
     *
     * @param WP_Post|int $post        The post, or a draft copy of it.
     * @param string|null $current_url URL for the last crumb; the post's
     *                                 permalink when null.
     * @return array|null Null for the front/posts page or a missing post.
     */
    public function schema_for_post( $post, $current_url = null ) {
        $post = $post instanceof WP_Post ? $post : get_post( $post );
        if ( ! $post || self::is_front_or_posts_page( (int) $post->ID ) ) {
            return null;
        }
        $trail = array_merge(
            array( array( 'label' => $this->home_label(), 'url' => home_url( '/' ) ) ),
            $this->singular_crumbs( $post )
        );
        if ( null === $current_url ) {
            $current_url = (string) get_permalink( $post );
        }
        return $this->schema_from_trail( $trail, (string) $current_url );
    }

    /**
     * The JSON-LD <script> for one post, or '' when breadcrumbs or their
     * JSON-LD are off or there's nothing to mark up.
     *
     * @param WP_Post|int $post        The post, or a draft copy of it.
     * @param string|null $current_url See schema_for_post().
     * @return string
     */
    public function jsonld_for_post( $post, $current_url = null ) {
        if ( ! $this->is_enabled() || ! get_option( self::OPT_JSONLD, true ) ) {
            return '';
        }
        return $this->jsonld_tag( $this->schema_for_post( $post, $current_url ) );
    }

    /**
     * Whether a page id is the static front page or the posts page, the
     * way is_front_page() / is_home() decide it on the live site.
     *
     * @param int $post_id
     * @return bool
     */
    private static function is_front_or_posts_page( $post_id ) {
        if ( 'page' !== get_option( 'show_on_front' ) || $post_id <= 0 ) {
            return false;
        }
        return in_array( $post_id, array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ), true );
    }

    /**
     * @param array  $trail       Crumbs, home first, current page last.
     * @param string $current_url URL for a last crumb that has none.
     * @return array|null
     */
    private function schema_from_trail( array $trail, $current_url ) {
        if ( count( $trail ) < 2 ) {
            return null; // Just "Home" — nothing to mark up.
        }

        $items = array();
        $position = 1;
        foreach ( $trail as $crumb ) {
            $item = array(
                '@type'    => 'ListItem',
                'position' => $position,
                'name'     => $crumb['label'],
            );
            // The last crumb (current page) may omit the URL.
            $url = '' !== $crumb['url'] ? $crumb['url'] : $current_url;
            if ( '' !== $url ) {
                $item['item'] = $url;
            }
            $items[] = $item;
            $position++;
        }

        $schema = array(
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $items,
        );
        // Referenced by the page's WebPage node (Digispot_Schema_Graph).
        if ( '' !== (string) $current_url ) {
            $schema = array_merge( array( '@context' => 'https://schema.org', '@id' => $current_url . '#breadcrumb' ), $schema );
        }
        return $schema;
    }

    /**
     * @param array|null $schema
     * @return string
     */
    private function jsonld_tag( $schema ) {
        if ( null === $schema ) {
            return '';
        }
        return '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '</script>' . "\n";
    }

    /**
     * Emit the BreadcrumbList JSON-LD in <head>.
     */
    /**
     * Does this request print Digispot's BreadcrumbList? Not when another SEO
     * plugin owns the head (it prints its own), nor on search results or 404s,
     * which are not part of any trail.
     */
    public static function prints_jsonld() {
        if ( ! get_option( self::OPT_JSONLD, true ) || is_admin() || is_feed() ) {
            return false;
        }
        return ! ( ( class_exists( 'Digispot_Schema_Renderer' ) && ! Digispot_Schema_Renderer::enabled() ) || is_search() || is_404() );
    }

    public function output_jsonld() {
        if ( ! self::prints_jsonld() ) {
            return;
        }
        echo $this->jsonld_tag( $this->build_schema() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD from wp_json_encode with JSON_HEX_TAG.
    }

    /**
     * Render the visual breadcrumb trail as HTML.
     *
     * @param array $args { separator?: string, class?: string }
     * @return string
     */
    public function render( $args = array() ) {
        $separator = isset( $args['separator'] ) ? $args['separator'] : '&rsaquo;';
        $class     = isset( $args['class'] ) ? $args['class'] : 'digispot-breadcrumbs';

        $trail = $this->build_trail();
        if ( count( $trail ) < 2 ) {
            return '';
        }

        $parts = array();
        $last  = count( $trail ) - 1;
        foreach ( $trail as $i => $crumb ) {
            $label = esc_html( $crumb['label'] );
            if ( $i === $last || '' === $crumb['url'] ) {
                $parts[] = '<span class="digispot-breadcrumbs__current" aria-current="page">' . $label . '</span>';
            } else {
                $parts[] = '<a href="' . esc_url( $crumb['url'] ) . '">' . $label . '</a>';
            }
        }

        $sep  = ' <span class="digispot-breadcrumbs__sep" aria-hidden="true">' . wp_kses_post( $separator ) . '</span> ';
        $inner = implode( $sep, $parts );

        return '<nav class="' . esc_attr( $class ) . '" aria-label="' . esc_attr__( 'Breadcrumb', 'digispot-ai' ) . '">' . $inner . '</nav>';
    }

    /**
     * [digispot_breadcrumbs separator="›" class="my-crumbs"]
     */
    public function shortcode( $atts ) {
        $atts = shortcode_atts(
            array( 'separator' => '&rsaquo;', 'class' => 'digispot-breadcrumbs' ),
            $atts,
            'digispot_breadcrumbs'
        );
        return $this->render( $atts );
    }
}

/**
 * Template function for theme authors: <?php digispot_breadcrumbs(); ?>
 */
if ( ! function_exists( 'digispot_breadcrumbs' ) ) {
    function digispot_breadcrumbs( $args = array() ) {
        static $instance = null;
        if ( null === $instance ) {
            $instance = new Digispot_Breadcrumbs();
        }
        echo $instance->render( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes.
    }
}
