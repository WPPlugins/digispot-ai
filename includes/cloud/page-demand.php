<?php
/**
 * Page demand — the searched keywords behind each page, with volume and CPC.
 *
 * For every audited page: pick up to 20 query-shaped phrases (focus/secondary
 * keywords, the page's Search Console queries, title, H1, slug, body n-grams),
 * ask Keyword Pulse for them in one batch, and keep the answer — measured terms,
 * closest searched forms, unmatched phrases and up to three insight lines — in
 * one row per page. The Pages list, the page detail, the Keywords "Your pages"
 * view and the dashboard all read that row; none of them call the server.
 *
 * Lookups are the account's daily Keyword Pulse allowance, shared with the Chrome
 * extension (one per keyword not already cached here). So:
 *   - capture (on audit completion) is local only: it snapshots the page's
 *     phrases and marks the row stale when they change;
 *   - a page the user opens is computed on the spot;
 *   - an hourly drip fills the rest, spending at most a quarter of the daily
 *     limit per UTC day and never the last 50 lookups;
 *   - after a 429 everything waits an hour (Digispot_Keyword_Pulse::cooling_down()).
 *
 * Table {prefix}digispot_page_demand is created lazily with dbDelta (the
 * Digispot_Lookup_Cache pattern), so sites upgrading from 1.0.0 need no migration.
 *
 * Routes (namespace digispot-ai/v1, edit_posts unless noted):
 *   GET /cloud/keywords/page/{id}  (edit_post) → the page's demand; computes when missing/stale
 *   GET /cloud/keywords/pages      ?ids= | page, per_page, orderby, filter → page rows
 *   GET /cloud/keywords/site-map   → keyword → pages, with cannibalisation flags
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Page_Demand {

    const TABLE_SUFFIX = 'digispot_page_demand';
    const CRON_HOOK    = 'digispot_page_demand_drip';
    const OPT_SPEND    = 'digispot_page_demand_spend';

    /** Share of the daily lookup limit the background drip may use per UTC day. */
    const DRIP_SHARE = 0.25;
    /** Lookups always left for the user's own research and the Chrome extension. */
    const DRIP_RESERVE = 50;
    const DRIP_PAGES_PER_RUN = 10;
    /** A failed lookup is retried no sooner than this (page opens and the drip alike). */
    const RETRY_AFTER = 10 * MINUTE_IN_SECONDS;
    /** Body text kept for "is this phrase on the page" checks on stand-ins. */
    const BODY_MAX_CHARS = 30000;

    /** @var bool */
    private static $ensured = false;

    /** @var Digispot_Cloud_Client */
    private $client;
    /** @var Digispot_Keyword_Pulse */
    private $pulse;

    public function __construct( ?Digispot_Cloud_Client $client = null ) {
        $this->client = $client ? $client : new Digispot_Cloud_Client();
        $this->pulse  = new Digispot_Keyword_Pulse( $this->client );
    }

    // ---- Table ---------------------------------------------------------------

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    public static function create_table() {
        global $wpdb;
        $table           = self::table();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL,
            market varchar(8) NOT NULL DEFAULT '',
            status varchar(16) NOT NULL DEFAULT 'pending',
            error varchar(32) NOT NULL DEFAULT '',
            inputs_hash char(32) NOT NULL DEFAULT '',
            computed_hash char(32) NOT NULL DEFAULT '',
            top_keyword varchar(255) NOT NULL DEFAULT '',
            top_volume int(10) unsigned DEFAULT NULL,
            top_cpc decimal(10,2) DEFAULT NULL,
            measured_count smallint(5) unsigned NOT NULL DEFAULT 0,
            title_gap tinyint(1) NOT NULL DEFAULT 0,
            focus_gap tinyint(1) NOT NULL DEFAULT 0,
            inputs longtext NOT NULL,
            payload longtext NOT NULL,
            dataset_version varchar(32) NOT NULL DEFAULT '',
            computed_at datetime DEFAULT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY post_id (post_id),
            KEY market_volume (market, top_volume),
            KEY status (status)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
        self::$ensured = true;
    }

    public static function ensure_table() {
        if ( self::$ensured ) {
            return;
        }
        if ( class_exists( 'Digispot_Database_Helper' ) && Digispot_Database_Helper::table_exists( self::table() ) ) {
            self::$ensured = true;
            return;
        }
        self::create_table();
    }

    private static function row( $post_id ) {
        self::ensure_table();
        $row = Digispot_Database_Helper::safe_get_row( 'SELECT * FROM %i WHERE post_id = %d', self::table(), array( (int) $post_id ), ARRAY_A );
        return ( $row && ! is_wp_error( $row ) ) ? $row : null;
    }

    private static function upsert( $post_id, array $fields ) {
        global $wpdb;
        self::ensure_table();
        $fields['updated_at'] = current_time( 'mysql', true );
        $existing             = self::row( $post_id );
        if ( $existing ) {
            $ok = $wpdb->update( self::table(), $fields, array( 'post_id' => (int) $post_id ) );
        } else {
            $ok = $wpdb->insert(
                self::table(),
                array_merge(
                    array( 'post_id' => (int) $post_id, 'inputs' => '', 'payload' => '' ),
                    $fields
                )
            );
            if ( false === $ok ) {
                // A concurrent request (page open vs. drip) inserted the row first: update it instead.
                $ok = $wpdb->update( self::table(), $fields, array( 'post_id' => (int) $post_id ) );
            }
        }
        if ( false === $ok ) {
            Digispot_Logger::error( "Page demand: could not save row for post {$post_id}", array( 'db_error' => $wpdb->last_error ) );
        }
        return false !== $ok;
    }

    public static function delete( $post_id ) {
        global $wpdb;
        if ( Digispot_Database_Helper::table_exists( self::table() ) ) {
            $wpdb->delete( self::table(), array( 'post_id' => (int) $post_id ) );
        }
    }

    // ---- Inputs (local only) --------------------------------------------------

    private static function reader() {
        if ( ! class_exists( 'Digispot_Page_Text_Reader' ) ) {
            require_once __DIR__ . '/class-page-text-reader.php';
        }
        return new Digispot_Page_Text_Reader();
    }

    /**
     * The page's Search Console queries (7-day top 10 by clicks, kept on the page
     * metrics row), best first by impressions: [normalised query => stats].
     */
    private static function gsc_queries( $post_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'digispot_page_metrics';
        if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
            return array();
        }
        $json = Digispot_Database_Helper::safe_get_var( 'SELECT gsc_top_keywords FROM %i WHERE post_id = %d', $table, array( (int) $post_id ) );
        $rows = is_string( $json ) ? json_decode( $json, true ) : null;
        if ( ! is_array( $rows ) ) {
            return array();
        }
        usort(
            $rows,
            function ( $a, $b ) {
                return (int) ( $b['impressions'] ?? 0 ) <=> (int) ( $a['impressions'] ?? 0 );
            }
        );
        $out = array();
        foreach ( $rows as $r ) {
            $q = Digispot_Keyword_Demand::normalize( $r['query'] ?? ( $r['keyword'] ?? '' ) );
            if ( '' === $q || isset( $out[ $q ] ) ) {
                continue;
            }
            $out[ $q ] = array(
                'impressions' => (int) ( $r['impressions'] ?? 0 ),
                'clicks'      => (int) ( $r['clicks'] ?? 0 ),
                'position'    => isset( $r['position'] ) ? round( (float) $r['position'], 1 ) : null,
            );
        }
        return $out;
    }

    /**
     * Snapshot the page's phrases (no network). $h1s comes from the audit run when
     * available (the rendered page, as the audit saw it); otherwise the reader
     * extracts it. Marks the row stale when the candidate list changed.
     *
     * @param string[]|null $h1s
     */
    public static function capture( $post_id, $h1s = null ) {
        $post = get_post( $post_id );
        if ( ! $post || 'publish' !== $post->post_status ) {
            return null;
        }
        $reader = self::reader();
        if ( null === $h1s ) {
            $h1s = $reader->h1s( $post_id );
        }
        $h1 = $h1s ? (string) reset( $h1s ) : (string) $post->post_title;

        $body = Digispot_Keyword_Demand::normalize( $reader->body_text( $post_id ) );
        if ( Digispot_Keyword_Demand::length( $body ) > self::BODY_MAX_CHARS ) {
            $body = function_exists( 'mb_substr' ) ? mb_substr( $body, 0, self::BODY_MAX_CHARS ) : substr( $body, 0, self::BODY_MAX_CHARS );
        }
        $gsc    = self::gsc_queries( $post_id );
        $inputs = array(
            'focus'     => $reader->focus_keyword( $post_id ),
            'secondary' => $reader->secondary_keywords( $post_id ),
            'gsc'       => array_keys( $gsc ),
            'title'     => $reader->meta_title( $post_id ),
            'h1'        => $h1,
            'slug'      => (string) $post->post_name,
            'body'      => $body,
        );
        $candidates = Digispot_Keyword_Demand::select_candidates( $inputs );
        $inputs['candidates'] = $candidates;
        $inputs['gsc_stats']  = $gsc;
        $inputs['brands']     = self::brands();
        $hash                 = md5( wp_json_encode( $candidates ) );

        $row    = self::row( $post_id );
        $fields = array(
            'inputs'      => wp_json_encode( $inputs ),
            'inputs_hash' => $hash,
        );
        if ( ! $row ) {
            $fields['status'] = 'pending';
        } elseif ( 'ok' === $row['status'] && $row['computed_hash'] !== $hash ) {
            $fields['status'] = 'stale';
        }
        self::upsert( $post_id, $fields );
        return $inputs;
    }

    /** The site's own names: site title and the Local SEO business names. */
    private static function brands() {
        global $wpdb;
        $names = array( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
        $table = $wpdb->prefix . 'digispot_local_seo_data';
        if ( Digispot_Database_Helper::table_exists( $table ) ) {
            $rows  = Digispot_Database_Helper::safe_get_results( 'SELECT DISTINCT business_name FROM %i LIMIT 20', $table, array(), ARRAY_A );
            $names = array_merge( $names, is_array( $rows ) ? wp_list_pluck( $rows, 'business_name' ) : array() );
        }
        return array_values( array_unique( array_filter( array_map( 'strval', $names ) ) ) );
    }

    private static function inputs_of( array $row ) {
        $inputs = json_decode( (string) $row['inputs'], true );
        return is_array( $inputs ) && isset( $inputs['candidates'] ) ? $inputs : null;
    }

    // ---- Compute (network) -----------------------------------------------------

    /** The market lookups use now, with the server's coverage list. */
    private function market() {
        $covered = wp_list_pluck( $this->pulse->markets(), 'market' );
        return Digispot_Keyword_Pulse::resolve_site_market( $covered );
    }

    /** Candidate keywords not yet cached for this market (what a compute would spend). */
    public function cost( $post_id ) {
        $row    = self::row( $post_id );
        $inputs = $row ? self::inputs_of( $row ) : null;
        if ( ! $inputs ) {
            return Digispot_Keyword_Demand::MAX_CANDIDATES;
        }
        return $this->pulse->uncached_count( wp_list_pluck( $inputs['candidates'], 'keyword' ), $this->market()['market'] );
    }

    /**
     * Look the page's phrases up and store the result. Returns the number of
     * lookups the server charged. A failed call keeps the previous result on screen.
     */
    public function compute( $post_id ) {
        $row    = self::row( $post_id );
        $inputs = $row ? self::inputs_of( $row ) : null;
        if ( ! $inputs ) {
            $inputs = self::capture( $post_id );
            if ( ! $inputs ) {
                return 0;
            }
            $row = self::row( $post_id );
        }
        $resolution = $this->market();
        $market     = $resolution['market'];
        if ( '' !== $resolution['unsupported'] && $resolution['guessed'] ) {
            self::upsert( $post_id, array( 'status' => 'unsupported', 'market' => $market, 'error' => '' ) );
            return 0;
        }
        $candidates = (array) $inputs['candidates'];
        if ( empty( $candidates ) ) {
            $this->store( $post_id, $inputs, $market, array( 'terms' => array(), 'stand_ins' => array(), 'unmatched' => array() ), '', $row['inputs_hash'] ?? '' );
            return 0;
        }
        $res = $this->pulse->batch( wp_list_pluck( $candidates, 'keyword' ), $market, 8 );
        if ( empty( $res['ok'] ) ) {
            $any = false;
            foreach ( (array) ( $res['items'] ?? array() ) as $item ) {
                if ( ! empty( $item['found'] ) || ! empty( $item['closest'] ) ) {
                    $any = true;
                    break;
                }
            }
            if ( ! $any ) {
                $error = (string) ( $res['error'] ?? 'SERVICE_UNAVAILABLE' );
                Digispot_Logger::warning( "Page demand: lookup failed for post {$post_id}", array( 'error' => $error, 'market' => $market ) );
                // A page that had a result keeps it on screen (stale + error); a new page shows the error.
                self::upsert( $post_id, array( 'error' => $error, 'status' => $row && in_array( $row['status'], array( 'ok', 'stale' ), true ) ? 'stale' : 'error' ) );
                return (int) ( $res['charged'] ?? 0 );
            }
        }
        $text   = Digispot_Keyword_Demand::page_text( $inputs );
        $result = Digispot_Keyword_Demand::build_result( (array) $res['items'], $candidates, $text, (array) ( $inputs['gsc_stats'] ?? array() ), (array) ( $inputs['brands'] ?? self::brands() ) );
        $this->store( $post_id, $inputs, $market, $result, (string) ( $res['error'] ?? '' ), $row['inputs_hash'] ?? md5( wp_json_encode( $candidates ) ) );
        return (int) ( $res['charged'] ?? 0 );
    }

    private function store( $post_id, array $inputs, $market, array $result, $error, $hash ) {
        $focus    = Digispot_Keyword_Demand::normalize( $inputs['focus'] ?? '' );
        $insights = Digispot_Keyword_Demand::derive_insights( $result, Digispot_Keyword_Demand::market_label( $market ), $focus );
        $top      = Digispot_Keyword_Demand::top_term( $result );
        $kinds    = wp_list_pluck( $insights, 'kind' );
        $measured = count( array_filter( (array) $result['terms'], array( 'Digispot_Keyword_Demand', 'measured' ) ) );
        $payload  = array_merge( $result, array( 'insights' => $insights ) );
        self::upsert(
            $post_id,
            array(
                'market'          => $market,
                'status'          => 'ok',
                'error'           => $error, // non-empty on a partial answer: some keywords missed this time
                'computed_hash'   => $hash,
                'top_keyword'     => $top ? mb_substr( $top['keyword'], 0, 255 ) : '',
                'top_volume'      => $top ? (int) $top['volume'] : null,
                'top_cpc'         => $top && null !== $top['cpc'] ? $top['cpc'] : null,
                'measured_count'  => $measured,
                'title_gap'       => in_array( 'title-gap', $kinds, true ) ? 1 : 0,
                'focus_gap'       => in_array( 'focus-gap', $kinds, true ) ? 1 : 0,
                'payload'         => wp_json_encode( $payload ),
                'computed_at'     => current_time( 'mysql', true ),
            )
        );
    }

    // ---- Reads -------------------------------------------------------------------

    /** Whether the row needs a server call before it reflects the page and market. */
    private function needs_compute( $row, $market ) {
        if ( ! $row ) {
            return true;
        }
        if ( '' !== $row['error'] && in_array( $row['status'], array( 'error', 'stale' ), true ) && ! self::retry_due( $row ) ) {
            return false; // failed recently: don't hammer the server on every page open
        }
        if ( in_array( $row['status'], array( 'pending', 'stale', 'error' ), true ) ) {
            return true;
        }
        return in_array( $row['status'], array( 'ok', 'unsupported' ), true ) && $row['market'] !== $market;
    }

    private static function retry_due( array $row ) {
        return ( time() - (int) strtotime( $row['updated_at'] . ' UTC' ) ) >= self::RETRY_AFTER;
    }

    /** The page detail payload. Computes first when the user opens a page that needs it. */
    public function page( $post_id, $refresh = false ) {
        $row    = self::row( $post_id );
        $market = $this->market();
        if ( $refresh ) {
            self::capture( $post_id );
            $row = self::row( $post_id );
        }
        $computed = false;
        if ( ( $refresh || $this->needs_compute( $row, $market['market'] ) ) && ! Digispot_Keyword_Pulse::cooling_down() ) {
            $this->compute( $post_id );
            $row      = self::row( $post_id );
            $computed = true;
        }
        return self::shape_page( $row, $market, $computed );
    }

    /** The stored payload only — no capture, no server call. */
    public function stored_page( $post_id ) {
        return self::shape_page( self::row( $post_id ), $this->market(), false );
    }

    private static function shape_page( $row, array $market, $computed ) {
        $payload = $row ? json_decode( (string) $row['payload'], true ) : null;
        $inputs  = $row ? self::inputs_of( $row ) : null;
        return array(
            'connected'      => true,
            'post_id'        => $row ? (int) $row['post_id'] : 0,
            'status'         => $row ? $row['status'] : 'pending',
            'error'          => $row ? $row['error'] : '',
            'market'         => $row && $row['market'] ? $row['market'] : $market['market'],
            'market_label'   => Digispot_Keyword_Demand::market_label( $row && $row['market'] ? $row['market'] : $market['market'] ),
            'market_guessed' => $market['guessed'],
            'unsupported'    => $market['unsupported'],
            'cooling_down'   => Digispot_Keyword_Pulse::cooling_down(),
            'computed_now'   => $computed,
            'computed_at'    => $row && $row['computed_at'] ? gmdate( 'c', strtotime( $row['computed_at'] . ' UTC' ) ) : null,
            'focus_keyword'  => $inputs ? Digispot_Keyword_Demand::normalize( $inputs['focus'] ?? '' ) : '',
            'terms'          => is_array( $payload ) ? (array) ( $payload['terms'] ?? array() ) : array(),
            'stand_ins'      => is_array( $payload ) ? (array) ( $payload['stand_ins'] ?? array() ) : array(),
            'unmatched'      => is_array( $payload ) ? wp_list_pluck( (array) ( $payload['unmatched'] ?? array() ), 'keyword' ) : array(),
            'insights'       => is_array( $payload ) ? (array) ( $payload['insights'] ?? array() ) : array(),
        );
    }

    /** The one-line demand fact for AI prompts, from the stored row only (no network). */
    public static function demand_line_for( $post_id ) {
        $row = self::row( $post_id );
        if ( ! $row || ! in_array( $row['status'], array( 'ok', 'stale' ), true ) ) {
            return null;
        }
        $payload = json_decode( (string) $row['payload'], true );
        return is_array( $payload ) ? Digispot_Keyword_Demand::demand_line( $payload, $row['market'] ) : null;
    }

    private static function shape_list_row( array $r ) {
        return array(
            'post_id'        => (int) $r['post_id'],
            'title'          => html_entity_decode( (string) $r['post_title'], ENT_QUOTES, 'UTF-8' ),
            'url'            => get_permalink( (int) $r['post_id'] ),
            'slug'           => (string) $r['post_name'],
            'post_type'      => (string) $r['post_type'],
            'status'         => $r['status'] ? $r['status'] : 'pending',
            'market'         => (string) $r['market'],
            'top_keyword'    => (string) $r['top_keyword'],
            'top_volume'     => null === $r['top_volume'] ? null : (int) $r['top_volume'],
            'top_cpc'        => null === $r['top_cpc'] ? null : (float) $r['top_cpc'],
            'measured_count' => (int) $r['measured_count'],
            'title_gap'      => (bool) $r['title_gap'],
            'focus_gap'      => (bool) $r['focus_gap'],
            'computed_at'    => $r['computed_at'] ? gmdate( 'c', strtotime( $r['computed_at'] . ' UTC' ) ) : null,
        );
    }

    /**
     * Page rows for the Pages column (?ids=) or the "Your pages" list (paged,
     * sorted, filtered). The universe is the audited, published pages — the same
     * set the Pages list shows.
     */
    public static function pages( array $args ) {
        global $wpdb;
        self::ensure_table();
        $analysis = $wpdb->prefix . 'digispot_seo_analysis';
        $demand   = self::table();
        if ( ! Digispot_Database_Helper::table_exists( $analysis ) ) {
            return array( 'rows' => array(), 'total' => 0, 'coverage' => array( 'computed' => 0, 'pages' => 0 ) );
        }

        $where = array( "p.post_status = 'publish'" );
        $ids   = array_filter( array_map( 'absint', (array) ( $args['ids'] ?? array() ) ) );
        if ( $ids ) {
            $where[] = 'p.ID IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
        }
        switch ( $args['filter'] ?? 'all' ) {
            case 'title_gap':
                $where[] = "d.status IN ('ok','stale') AND d.title_gap = 1";
                break;
            case 'focus_gap':
                $where[] = "d.status IN ('ok','stale') AND d.focus_gap = 1";
                break;
            case 'no_demand':
                $where[] = "d.status IN ('ok','stale') AND d.top_keyword = ''";
                break;
            case 'with_demand':
                $where[] = "d.status IN ('ok','stale') AND d.top_keyword <> ''";
                break;
            case 'pending':
                $where[] = "(d.post_id IS NULL OR d.status NOT IN ('ok','stale'))";
                break;
        }
        $orders = array(
            'volume'  => 'd.top_volume IS NULL, d.top_volume DESC, p.post_title ASC',
            'cpc'     => 'd.top_cpc IS NULL, d.top_cpc DESC, d.top_volume DESC',
            'title'   => 'p.post_title ASC',
            'updated' => 'd.computed_at IS NULL, d.computed_at DESC',
        );
        $order    = $orders[ $args['orderby'] ?? 'volume' ] ?? $orders['volume'];
        $per_page = $ids ? count( $ids ) : min( 100, max( 1, (int) ( $args['per_page'] ?? 25 ) ) );
        $offset   = $ids ? 0 : ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;
        $where_sql = implode( ' AND ', $where );

        // Both %i-free: table names are $wpdb->prefix constants; $where_sql holds literals and intval()'d ids only.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
        $from  = "FROM $analysis a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id LEFT JOIN $demand d ON d.post_id = a.post_id WHERE $where_sql";
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) $from" );
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT a.post_id, p.post_title, p.post_name, p.post_type, d.status, d.market, d.top_keyword, d.top_volume, d.top_cpc,
                        d.measured_count, d.title_gap, d.focus_gap, d.computed_at
                 $from ORDER BY $order LIMIT %d OFFSET %d",
                $per_page,
                $offset
            ),
            ARRAY_A
        );
        $pages    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $analysis a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id WHERE p.post_status = 'publish'" );
        $computed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $demand d INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id WHERE p.post_status = 'publish' AND d.status IN ('ok','stale')" );
        // phpcs:enable

        return array(
            'rows'     => array_map( array( __CLASS__, 'shape_list_row' ), (array) $rows ),
            'total'    => $total,
            'coverage' => array( 'computed' => $computed, 'pages' => $pages ),
        );
    }

    /**
     * Keyword → pages across the site: each page's headline phrase and the phrases
     * it targets or ranks for, grouped by keyword. A keyword that is the headline
     * phrase of two or more pages is flagged: those pages compete for the same search.
     */
    public static function site_map( $limit = 200 ) {
        global $wpdb;
        self::ensure_table();
        $demand = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table names are $wpdb->prefix constants.
        $rows = $wpdb->get_results( "SELECT d.post_id, d.payload, d.market, p.post_title FROM $demand d INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id WHERE p.post_status = 'publish' AND d.status IN ('ok','stale')", ARRAY_A );
        $map  = array();
        foreach ( (array) $rows as $r ) {
            $payload = json_decode( (string) $r['payload'], true );
            if ( ! is_array( $payload ) ) {
                continue;
            }
            // Per page: its headline phrase plus phrases it targets (focus/secondary) or already ranks
            // for (Search Console). Brand terms and single words stay out — every page carries the
            // site's name, and incidental content words are not what a page competes on.
            $top = Digispot_Keyword_Demand::top_term( $payload );
            foreach ( (array) ( $payload['terms'] ?? array() ) as $t ) {
                if ( ! Digispot_Keyword_Demand::measured( $t ) || ! empty( $t['brand'] ) || Digispot_Keyword_Demand::word_count( $t['keyword'] ) < 2 ) {
                    continue;
                }
                $is_top = $top && $top['keyword'] === $t['keyword'];
                if ( ! $is_top && ! in_array( $t['source'], array( 'focus', 'secondary', 'gsc' ), true ) ) {
                    continue;
                }
                $k = $t['keyword'];
                if ( ! isset( $map[ $k ] ) ) {
                    $map[ $k ] = array(
                        'keyword'     => $k,
                        'volume'      => (int) $t['volume'],
                        'cpc'         => $t['cpc'],
                        'competition' => $t['competition'] ?? null,
                        'pages'       => array(),
                        'top_pages'   => 0,
                    );
                }
                $map[ $k ]['pages'][] = array(
                    'post_id'  => (int) $r['post_id'],
                    'title'    => html_entity_decode( (string) $r['post_title'], ENT_QUOTES, 'UTF-8' ),
                    'url'      => get_permalink( (int) $r['post_id'] ),
                    'is_top'   => $is_top,
                    'source'   => $t['source'],
                    'in_title' => ! empty( $t['on_page']['title'] ),
                    'gsc'      => $t['gsc'] ?? null,
                );
                if ( $is_top ) {
                    $map[ $k ]['top_pages']++;
                }
            }
        }
        $list = array_values( $map );
        foreach ( $list as &$k ) {
            $k['cannibalized'] = $k['top_pages'] >= 2;
        }
        unset( $k );
        usort(
            $list,
            function ( $a, $b ) {
                return $b['cannibalized'] <=> $a['cannibalized'] ?: $b['volume'] <=> $a['volume'];
            }
        );
        return array(
            'keywords'     => array_slice( $list, 0, $limit ),
            'total'        => count( $list ),
            'cannibalized' => count( array_filter( wp_list_pluck( $list, 'cannibalized' ) ) ),
        );
    }

    // ---- Background drip ------------------------------------------------------------

    /** Lookups the drip may still spend today (UTC); 0 when it must not run. */
    public function drip_allowance() {
        if ( ! $this->client->is_connected() || Digispot_Keyword_Pulse::cooling_down() ) {
            return 0;
        }
        $quota = $this->pulse->quota( true );
        if ( ! $quota ) {
            return 0; // server did not report the allowance: only pages the user opens get looked up
        }
        $spend = get_option( self::OPT_SPEND, array() );
        $today = gmdate( 'Y-m-d' );
        $spent = ( is_array( $spend ) && ( $spend['date'] ?? '' ) === $today ) ? (int) $spend['spent'] : 0;
        $cap   = (int) floor( $quota['limit'] * self::DRIP_SHARE ) - $spent;
        return max( 0, min( $cap, $quota['remaining'] - self::DRIP_RESERVE ) );
    }

    private static function record_spend( $n ) {
        if ( $n <= 0 ) {
            return;
        }
        $spend = get_option( self::OPT_SPEND, array() );
        $today = gmdate( 'Y-m-d' );
        $spent = ( is_array( $spend ) && ( $spend['date'] ?? '' ) === $today ) ? (int) $spend['spent'] : 0;
        update_option( self::OPT_SPEND, array( 'date' => $today, 'spent' => $spent + (int) $n ), false );
    }

    /** Pages that need a lookup, busiest (Search Console clicks) first. */
    private static function drip_queue( $limit ) {
        global $wpdb;
        self::ensure_table();
        $analysis = $wpdb->prefix . 'digispot_seo_analysis';
        $metrics  = $wpdb->prefix . 'digispot_page_metrics';
        $demand   = self::table();
        if ( ! Digispot_Database_Helper::table_exists( $analysis ) ) {
            return array();
        }
        $join_metrics = Digispot_Database_Helper::table_exists( $metrics ) ? "LEFT JOIN $metrics m ON m.post_id = a.post_id" : '';
        $clicks       = $join_metrics ? 'COALESCE(m.gsc_clicks_7d, 0)' : '0';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table names are $wpdb->prefix constants.
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT a.post_id FROM $analysis a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id LEFT JOIN $demand d ON d.post_id = a.post_id $join_metrics WHERE p.post_status = 'publish' AND (d.post_id IS NULL OR d.status IN ('pending','stale','error')) ORDER BY $clicks DESC, p.post_modified DESC LIMIT %d", $limit ) ) );
    }

    /** One drip run: fill pages within today's allowance. Returns lookups spent. */
    public function drip() {
        $allowance = $this->drip_allowance();
        $spent     = 0;
        $done      = 0;
        foreach ( self::drip_queue( self::DRIP_PAGES_PER_RUN ) as $post_id ) {
            if ( Digispot_Keyword_Pulse::cooling_down() ) {
                break;
            }
            try {
                $row = self::row( $post_id );
                if ( $row && '' !== $row['error'] && ! self::retry_due( $row ) ) {
                    continue;
                }
                if ( ! $row || ! self::inputs_of( $row ) ) {
                    self::capture( $post_id );
                }
                $cost = $this->cost( $post_id );
                if ( $cost > 0 && $cost > $allowance - $spent ) {
                    continue; // a cheaper page further down may still fit
                }
                $spent += $this->compute( $post_id ); // a fully cached page costs nothing
                $done++;
            } catch ( \Throwable $e ) {
                // One bad page (builder markup, a broken filter) must not stop the rest of the run.
                Digispot_Logger::error( "Page demand drip failed for post {$post_id}", array( 'error' => $e->getMessage() ) );
            }
        }
        self::record_spend( $spent );
        if ( $done > 0 ) {
            Digispot_Logger::debug( "Page demand drip: {$done} pages, {$spent} lookups (allowance {$allowance})" );
        }
        return $spent;
    }
}

// ---- Hooks ---------------------------------------------------------------------------

/** Audit finished: snapshot the page's phrases with the H1s the audit just saw (no network). */
add_action(
    'digispot_seo_analysis_complete',
    function ( $post_id, $scores = null, $results = array() ) {
        $h1s = null;
        foreach ( (array) $results as $r ) {
            if ( 'h1_tag' === ( $r['checker_id'] ?? '' ) && isset( $r['data']['h1_tags'] ) ) {
                $h1s = array_map( 'strval', (array) $r['data']['h1_tags'] );
                break;
            }
        }
        try {
            Digispot_Page_Demand::capture( (int) $post_id, $h1s );
        } catch ( \Throwable $e ) {
            Digispot_Logger::error( "Page demand capture failed for post {$post_id}", array( 'error' => $e->getMessage() ) );
        }
    },
    20,
    3
);

add_action( 'deleted_post', array( 'Digispot_Page_Demand', 'delete' ) );

add_action(
    Digispot_Page_Demand::CRON_HOOK,
    function () {
        try {
            ( new Digispot_Page_Demand() )->drip();
        } catch ( \Throwable $e ) {
            Digispot_Logger::error( 'Page demand drip aborted', array( 'error' => $e->getMessage() ) );
        }
    }
);

/** Schedule the drip while an account is connected; clear it when not. */
add_action(
    'admin_init',
    function () {
        $connected = ( new Digispot_Cloud_Client() )->is_connected();
        $next      = wp_next_scheduled( Digispot_Page_Demand::CRON_HOOK );
        if ( $connected && ! $next ) {
            wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', Digispot_Page_Demand::CRON_HOOK );
        } elseif ( ! $connected && $next ) {
            wp_clear_scheduled_hook( Digispot_Page_Demand::CRON_HOOK );
        }
    }
);

// ---- REST ----------------------------------------------------------------------------

add_action(
    'rest_api_init',
    function () {
        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/page/(?P<id>\d+)',
            array(
                'methods'             => 'GET',
                'permission_callback' => function ( WP_REST_Request $request ) {
                    return Digispot_Role_Manager::can_edit_post_seo( (int) $request['id'] );
                },
                'args'                => array(
                    'refresh'     => array( 'required' => false, 'type' => 'boolean', 'default' => false ),
                    // The block editor opens pages all day: it reads the stored row and never spends lookups.
                    'cached_only' => array( 'required' => false, 'type' => 'boolean', 'default' => false ),
                ),
                'callback'            => function ( WP_REST_Request $request ) {
                    $client = new Digispot_Cloud_Client();
                    if ( ! $client->is_connected() ) {
                        return rest_ensure_response( digispot_keyword_pulse_not_connected() );
                    }
                    $post = get_post( (int) $request['id'] );
                    if ( ! $post || 'publish' !== $post->post_status ) {
                        return new WP_Error( 'not_published', __( 'Search demand is measured for published pages.', 'digispot-ai' ), array( 'status' => 404 ) );
                    }
                    try {
                        $demand = new Digispot_Page_Demand( $client );
                        if ( $request->get_param( 'cached_only' ) ) {
                            return rest_ensure_response( $demand->stored_page( (int) $post->ID ) );
                        }
                        return rest_ensure_response( $demand->page( (int) $post->ID, (bool) $request->get_param( 'refresh' ) ) );
                    } catch ( \Throwable $e ) {
                        Digispot_Logger::error( "Page demand failed for post {$post->ID}", array( 'error' => $e->getMessage() ) );
                        return new WP_Error( 'page_demand_failed', __( 'Search demand is unavailable right now. Try again shortly.', 'digispot-ai' ), array( 'status' => 500 ) );
                    }
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/pages',
            array(
                'methods'             => 'GET',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'args'                => array(
                    'ids'      => array( 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                    'page'     => array( 'required' => false, 'type' => 'integer', 'default' => 1 ),
                    'per_page' => array( 'required' => false, 'type' => 'integer', 'default' => 25 ),
                    'orderby'  => array( 'required' => false, 'type' => 'string', 'enum' => array( 'volume', 'cpc', 'title', 'updated' ), 'default' => 'volume' ),
                    'filter'   => array( 'required' => false, 'type' => 'string', 'enum' => array( 'all', 'title_gap', 'focus_gap', 'no_demand', 'with_demand', 'pending' ), 'default' => 'all' ),
                ),
                'callback'            => function ( WP_REST_Request $request ) {
                    $client = new Digispot_Cloud_Client();
                    $ids    = (string) $request->get_param( 'ids' );
                    $out    = Digispot_Page_Demand::pages(
                        array(
                            'ids'      => '' === $ids ? array() : array_slice( explode( ',', $ids ), 0, 100 ),
                            'page'     => (int) $request->get_param( 'page' ),
                            'per_page' => (int) $request->get_param( 'per_page' ),
                            'orderby'  => (string) $request->get_param( 'orderby' ),
                            'filter'   => (string) $request->get_param( 'filter' ),
                        )
                    );
                    $out['connected']    = $client->is_connected();
                    $out['cooling_down'] = Digispot_Keyword_Pulse::cooling_down();
                    return rest_ensure_response( $out );
                },
            )
        );

        register_rest_route(
            'digispot-ai/v1',
            '/cloud/keywords/site-map',
            array(
                'methods'             => 'GET',
                'permission_callback' => 'digispot_keyword_pulse_editor_permission',
                'callback'            => function () {
                    $out              = Digispot_Page_Demand::site_map();
                    $out['connected'] = ( new Digispot_Cloud_Client() )->is_connected();
                    return rest_ensure_response( $out );
                },
            )
        );
    }
);
