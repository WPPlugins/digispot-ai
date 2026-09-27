<?php
/**
 * Link Counter.
 *
 * Counts internal / external / incoming links per post, the way Rank Math's
 * Link Counter does. On each save it parses the post's rendered content,
 * tallies outgoing internal + external links, and resolves internal targets to
 * post IDs so the *incoming* count (how many posts link TO a given post) can be
 * derived by aggregating the edge table.
 *
 * Tables:
 *  - digispot_link_counts: one row per post (internal_count, external_count).
 *  - digispot_link_edges:  one row per (source_post → target_post) internal link.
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
            // Unpublished: clear its outgoing edges + counts so stale links don't linger.
            $this->clear_post( $post_id );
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

        // Render through the content filters so builder output is seen.
        $rendered = apply_filters( 'the_content', $post->post_content );
        $links    = Digispot_Link_Parser::from_html( (string) $rendered, home_url() );

        $internal = Digispot_Link_Parser::internal( $links );
        $external = Digispot_Link_Parser::external( $links );

        // Resolve internal hrefs to post IDs (dedupe by target).
        $targets = array();
        foreach ( $internal as $l ) {
            $tid = url_to_postid( $l['href'] );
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

        // Rewrite this post's outgoing internal edges.
        $wpdb->delete( $this->edges_table, array( 'source_post_id' => $post_id ), array( '%d' ) );
        foreach ( array_keys( $targets ) as $tid ) {
            $wpdb->query(
                $wpdb->prepare(
                    "INSERT IGNORE INTO {$this->edges_table} (source_post_id, target_post_id) VALUES (%d, %d)",
                    $post_id,
                    $tid
                )
            );
        }
    }

    private function clear_post( $post_id ) {
        global $wpdb;
        $wpdb->delete( $this->counts_table, array( 'post_id' => $post_id ), array( '%d' ) );
        $wpdb->delete( $this->edges_table, array( 'source_post_id' => $post_id ), array( '%d' ) );
        $wpdb->delete( $this->edges_table, array( 'target_post_id' => $post_id ), array( '%d' ) );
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
