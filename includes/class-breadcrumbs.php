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
            $post = get_queried_object();

            // For hierarchical post types, walk the ancestor chain.
            if ( is_post_type_hierarchical( get_post_type( $post ) ) ) {
                $ancestors = array_reverse( get_post_ancestors( $post ) );
                foreach ( $ancestors as $ancestor_id ) {
                    $crumbs[] = array( 'label' => get_the_title( $ancestor_id ), 'url' => get_permalink( $ancestor_id ) );
                }
            } else {
                // For posts, include the primary category chain if present.
                $cats = get_the_category( $post->ID );
                if ( ! empty( $cats ) ) {
                    $primary = $cats[0];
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
     * Build the BreadcrumbList schema for the current request.
     *
     * @return array|null Schema array, or null when there's nothing meaningful
     *         to mark up (e.g. the front page alone).
     */
    public function build_schema() {
        $trail = $this->build_trail();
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
            $url = '' !== $crumb['url'] ? $crumb['url'] : ( is_singular() ? get_permalink() : '' );
            if ( '' !== $url ) {
                $item['item'] = $url;
            }
            $items[] = $item;
            $position++;
        }

        return array(
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $items,
        );
    }

    /**
     * Emit the BreadcrumbList JSON-LD in <head>.
     */
    public function output_jsonld() {
        if ( ! get_option( self::OPT_JSONLD, true ) ) {
            return;
        }
        if ( is_admin() || is_feed() ) {
            return;
        }
        $schema = $this->build_schema();
        if ( null === $schema ) {
            return;
        }
        echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '</script>' . "\n";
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
