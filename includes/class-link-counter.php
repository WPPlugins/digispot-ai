<?php
/**
 * Link Counter.
 *
 * Counts internal / external / incoming links per post. On each save it parses the post's rendered content,
 * tallies outgoing internal + external links, and resolves internal targets to
 * post IDs so the *incoming* count (how many posts link TO a given post) can be
 * derived by aggregating the edge table.
 *
 * Tables:
 *  - digispot_link_counts: one row per post (internal_count, external_count).
 *  - digispot_link_edges:  one row per (source_post → target_post) internal link.
 * The same parse also feeds Digispot_Link_Health (every link and its anchor,
 * module link_health), so broken-link checks cover what the counter counted.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Link_Counter {

    /** @var string */
    private $counts_table;
    /** @var string */
    private $edges_table;

    public function __construct() {
        global $wpdb;
        $this->counts_table = $wpdb->prefix . 'digispot_link_counts';
        $this->edges_table  = $wpdb->prefix . 'digispot_link_edges';
    }

    public function init() {
        // Recount when a post is saved/updated (published content only).
        add_action( 'save_post', array( $this, 'on_save_post' ), 20, 2 );
        add_action( 'before_delete_post', array( $this, 'on_delete_post' ) );
    }

    public function create_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $wpdb->get_charset_collate();

        dbDelta( "CREATE TABLE {$this->counts_table} (
            post_id BIGINT UNSIGNED NOT NULL,
            internal_count INT UNSIGNED NOT NULL DEFAULT 0,
            external_count INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (post_id)
        ) {$charset_collate};" );

        dbDelta( "CREATE TABLE {$this->edges_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_post_id BIGINT UNSIGNED NOT NULL,
            target_post_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            KEY source_post_id (source_post_id),
            KEY target_post_id (target_post_id),
            UNIQUE KEY source_target (source_post_id, target_post_id)
        ) {$charset_collate};" );
    }

    /**
     * Recount a post's links on save.
     */
    public function on_save_post( $post_id, $post ) {
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }
        if ( 'publish' !== $post->post_status ) {
            // Unpublished: clear its outgoing edges + counts so stale links don't
            // linger. Links pointing AT it are kept: they still exist in the
            // other pages, and are correct again the moment it is republished.
            $this->clear_post( $post_id, false );
            return;
        }
        if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) && ! is_post_type_viewable( $post->post_type ) ) {
            return;
        }
        $this->recount( $post_id, $post );
    }

    public function on_delete_post( $post_id ) {
        $this->clear_post( $post_id );
    }

    /**
     * Parse a post's content and (re)store its link counts + internal edges.
     */
    public function recount( $post_id, $post = null ) {
        global $wpdb;

        $post = $post ?: get_post( $post_id );
        if ( ! $post ) {
            return;
        }

        require_once dirname( __FILE__ ) . '/audit/lib/class-link-parser.php';

        // Render through the content filters so builder output is seen. The
        // post is set up as the global post first: builders (Elementor) render
        // their layout only for the current post, so a recount from cron or a
        // backfill otherwise saw no links at all.
        $previous_post   = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
        $GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
        setup_postdata( $post );
        $rendered = apply_filters( 'the_content', $post->post_content );
        if ( class_exists( 'Digispot_Schema_Blocks' ) ) {
            Digispot_Schema_Blocks::reset_used( '' ); // this render was ours, not the page view's.
        }
        $GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        if ( $previous_post instanceof WP_Post ) {
            setup_postdata( $previous_post );
        }
        $links    = Digispot_Link_Parser::from_html( (string) $rendered, home_url() );

        $internal = Digispot_Link_Parser::internal( $links );
        $external = Digispot_Link_Parser::external( $links );

        if ( class_exists( 'Digispot_Link_Health' ) && Digispot_Link_Health::enabled() ) {
            Digispot_Link_Health::index_post( (int) $post_id, (string) $rendered );
        }

        // Resolve internal hrefs to post IDs (dedupe by target).
        $targets = array();
        foreach ( $this->resolve_post_ids( array_column( $internal, 'href' ) ) as $tid ) {
            if ( $tid && $tid !== (int) $post_id ) {
                $targets[ $tid ] = true;
            }
        }

        // Upsert counts.
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$this->counts_table} (post_id, internal_count, external_count, updated_at)
                 VALUES (%d, %d, %d, %s)
                 ON DUPLICATE KEY UPDATE internal_count = VALUES(internal_count),
                   external_count = VALUES(external_count), updated_at = VALUES(updated_at)",
                $post_id,
                count( $internal ),
                count( $external ),
                current_time( 'mysql' )
            )
        );

        // Rewrite this post's outgoing internal edges (one multi-row insert).
        $wpdb->delete( $this->edges_table, array( 'source_post_id' => $post_id ), array( '%d' ) );
        foreach ( array_chunk( array_keys( $targets ), 200 ) as $chunk ) {
            $values = implode( ', ', array_fill( 0, count( $chunk ), '(%d, %d)' ) );
            $params = array();
            foreach ( $chunk as $tid ) {
                $params[] = (int) $post_id;
                $params[] = (int) $tid;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
            $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$this->edges_table} (source_post_id, target_post_id) VALUES {$values}", $params ) );
        }
    }

    /**
     * Post ids for internal hrefs, in input order (0 = not a post). Each
     * distinct href is resolved once; hrefs whose last path segment is a
     * published post's slug are matched with one query and a permalink
     * comparison, and only the rest go through url_to_postid().
     *
     * @param string[] $hrefs Absolute internal URLs.
     * @return int[]
     */
    public function resolve_post_ids( array $hrefs ) {
        global $wpdb;
        $unique = array_values( array_unique( array_map( 'strval', $hrefs ) ) );
        $found  = array();

        // Candidate slugs (plain ?p= / ?page_id= links skip straight to the fallback).
        $slugs = array();
        foreach ( $unique as $href ) {
            $parts = wp_parse_url( $href );
            if ( ! is_array( $parts ) || ! empty( $parts['query'] ) && preg_match( '/(^|&)(p|page_id|attachment_id)=/', $parts['query'] ) ) {
                continue;
            }
            $path = isset( $parts['path'] ) ? trim( $parts['path'], '/' ) : '';
            if ( '' === $path ) {
                continue;
            }
            $slug = strtolower( rawurlencode( rawurldecode( basename( $path ) ) ) );
            if ( '' !== $slug && strlen( $slug ) <= 200 ) {
                $slugs[ $slug ] = true;
            }
        }

        $by_path = array();
        foreach ( array_chunk( array_keys( $slugs ), 200 ) as $chunk ) {
            $in = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
            $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name IN ({$in}) AND post_status = 'publish'", $chunk ) );
            $ids = array_map( 'intval', (array) $ids );
            if ( ! $ids ) {
                continue;
            }
            _prime_post_caches( $ids, false, false );
            foreach ( $ids as $id ) {
                $permalink = get_permalink( $id );
                if ( $permalink ) {
                    $by_path[ self::path_key( $permalink ) ] = $id;
                }
            }
        }

        foreach ( $unique as $href ) {
            $key            = self::path_key( $href );
            $found[ $href ] = isset( $by_path[ $key ] ) ? $by_path[ $key ] : (int) url_to_postid( $href );
        }

        $out = array();
        foreach ( $hrefs as $href ) {
            $out[] = $found[ (string) $href ];
        }
        return $out;
    }

    /** Comparable form of a URL: decoded lower-case path without slashes at the ends, plus the query. */
    private static function path_key( $url ) {
        $parts = wp_parse_url( (string) $url );
        $path  = is_array( $parts ) && isset( $parts['path'] ) ? strtolower( rawurldecode( trim( $parts['path'], '/' ) ) ) : '';
        $query = is_array( $parts ) && isset( $parts['query'] ) ? $parts['query'] : '';
        return $path . '?' . $query;
    }

    /**
     * @param int  $post_id  Post ID.
     * @param bool $incoming Also drop links pointing at it (only when deleted).
     */
    private function clear_post( $post_id, $incoming = true ) {
        global $wpdb;
        $wpdb->delete( $this->counts_table, array( 'post_id' => $post_id ), array( '%d' ) );
        $wpdb->delete( $this->edges_table, array( 'source_post_id' => $post_id ), array( '%d' ) );
        if ( $incoming ) {
            $wpdb->delete( $this->edges_table, array( 'target_post_id' => $post_id ), array( '%d' ) );
        }
        if ( class_exists( 'Digispot_Link_Health' ) ) {
            Digispot_Link_Health::forget_post( (int) $post_id );
        }
    }

    /**
     * Get the link stats for a post: outgoing internal/external + incoming.
     *
     * @return array{post_id:int, internal:int, external:int, incoming:int}
     */
    public function get_counts( $post_id ) {
        global $wpdb;
        $post_id = (int) $post_id;

        $row = $wpdb->get_row(
            $wpdb->prepare( "SELECT internal_count, external_count FROM {$this->counts_table} WHERE post_id = %d", $post_id ),
            ARRAY_A
        );
        $incoming = (int) $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(*) FROM {$this->edges_table} WHERE target_post_id = %d", $post_id )
        );

        return array(
            'post_id'  => $post_id,
            'internal' => $row ? (int) $row['internal_count'] : 0,
            'external' => $row ? (int) $row['external_count'] : 0,
            'incoming' => $incoming,
        );
    }

    /**
     * How much of the site the link map covers. Before most published posts
     * have been counted, "no inbound links" means "not scanned yet", not
     * "orphaned", so orphan findings wait until 80% are counted.
     *
     * @return array{scanned:int, published:int, ready:bool}
     */
    public function map_coverage() {
        global $wpdb;

        $types = array_values( array_filter( (array) apply_filters( 'digispot_seo_supported_post_types', array( 'post', 'page' ) ), 'is_string' ) );
        if ( ! $types || ! Digispot_Database_Helper::table_exists( $this->counts_table ) ) {
            return array( 'scanned' => 0, 'published' => 0, 'ready' => false );
        }
        $in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

        $published = (int) $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in)", $types ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
        );
        $scanned = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->counts_table} c INNER JOIN {$wpdb->posts} p ON p.ID = c.post_id
                 WHERE p.post_status = 'publish' AND p.post_type IN ($in)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
                $types
            )
        );

        return array(
            'scanned'   => $scanned,
            'published' => $published,
            'ready'     => $published > 0 && $scanned >= 0.8 * $published,
        );
    }

    /**
     * Posts every visitor can reach from site navigation, so they are never
     * orphans: classic menu items, and block-theme navigation links. A
     * page-list block (or a block theme with no saved navigation, whose
     * navigation block falls back to a page list) links every page.
     *
     * @return array{all_pages:bool, ids:int[]}
     */
    public static function nav_targets() {
        static $memo = null;
        if ( null !== $memo ) {
            return $memo;
        }
        global $wpdb;

        $ids = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_menu_item_object_id'" ) );
        $all = false;

        if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
            $navs = $wpdb->get_col( "SELECT post_content FROM {$wpdb->posts} WHERE post_type = 'wp_navigation' AND post_status = 'publish'" );
            $all  = ! $navs;
            foreach ( $navs as $content ) {
                self::walk_nav_blocks( parse_blocks( (string) $content ), $ids, $all );
            }
        }

        $memo = array(
            'all_pages' => $all,
            'ids'       => array_values( array_unique( array_filter( $ids ) ) ),
        );
        return $memo;
    }

    /**
     * @param array $blocks Parsed blocks.
     * @param int[] $ids    Linked post ids, by reference.
     * @param bool  $all    Set when a page list is found, by reference.
     */
    private static function walk_nav_blocks( array $blocks, array &$ids, &$all ) {
        foreach ( $blocks as $block ) {
            $name = $block['blockName'] ?? '';
            if ( 'core/page-list' === $name ) {
                $all = true;
            } elseif ( in_array( $name, array( 'core/navigation-link', 'core/navigation-submenu' ), true )
                && ! empty( $block['attrs']['id'] ) && 'post-type' === ( $block['attrs']['kind'] ?? '' ) ) {
                $ids[] = (int) $block['attrs']['id'];
            }
            if ( ! empty( $block['innerBlocks'] ) ) {
                self::walk_nav_blocks( $block['innerBlocks'], $ids, $all );
            }
        }
    }

    /**
     * Site-wide rollup for the dashboard/REST.
     */
    public function get_summary() {
        global $wpdb;
        return array(
            'posts_tracked'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->counts_table}" ),
            'total_internal' => (int) $wpdb->get_var( "SELECT COALESCE(SUM(internal_count),0) FROM {$this->counts_table}" ),
            'total_external' => (int) $wpdb->get_var( "SELECT COALESCE(SUM(external_count),0) FROM {$this->counts_table}" ),
            'total_edges'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->edges_table}" ),
            'orphan_posts'   => $this->count_orphans(),
        );
    }

    /**
     * Posts with zero incoming internal links ("orphans") — an SEO concern.
     */
    private function count_orphans() {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$this->counts_table} c
             WHERE NOT EXISTS (SELECT 1 FROM {$this->edges_table} e WHERE e.target_post_id = c.post_id)"
        );
    }
}
