<?php
/**
 * Site Graph builder (read-only; Beta tab Content → Site Graph).
 *
 * Reads data the plugin and WordPress already store and turns it into a plain
 * node-link graph: pages, terms, authors and search queries as nodes;
 * links_to, in_term, authored_by, ranks_for and targets as edges. On top of
 * that it derives topic clusters (Louvain modularity), internal authority
 * (PageRank), a pillar per cluster, and the insights lists (orphans, cannibal
 * pairs, declared-vs-actual keywords, clusters without a pillar, link
 * candidates).
 *
 * Clusters are topics, not link structure. Each page's identity is what it
 * targets: focus keyword, H1 (from the stored content facts), title and its
 * top content phrases. Identity similarity is the main clustering signal,
 * categories/tags and shared search queries the next, and internal links only
 * a tie-breaker, so a nav hub does not pull unrelated pages into its cluster.
 *
 * Contract: never parses post content, never fetches a URL, never writes
 * anything except what the caller does with the returned array. Every SELECT
 * is bounded (id-range cursor + LIMIT) and the build stops at the lower of
 * 20 s or 60 % of max_execution_time, and at 70 % of memory_limit; a stopped
 * build returns what it has with `truncated: true`.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Graph_Builder {

	const SCHEMA_VERSION = 5;

	/** Pages read per SELECT. */
	const CHUNK = 500;

	/** P0 caps the page set at the top of tier M. */
	const MAX_PAGES = 5000;

	/** Per-page caps. */
	const MAX_RANKS_FOR = 15;
	const MAX_TARGETS   = 6;
	const MAX_SIMILAR   = 8;

	/** Insight list caps (the UI shows the top of each list). */
	const MAX_INSIGHT_ROWS = 100;

	/** Community index of the location pages. */
	const PLACES = -1;

	/** Identity grams kept per page, strongest first. */
	const MAX_GRAMS = 32;

	/** Identity weights: what the page targets counts most, body phrases least. */
	const W_FOCUS     = 3.0;
	const W_SECONDARY = 1.5;
	const W_H1        = 2.0;
	const W_TITLE     = 1.5;
	const W_BODY      = 1.0;

	/** Weighted-Jaccard floor for a similar_to pair (and a semantic clustering edge). */
	const MIN_SIMILARITY = 0.12;

	/** A gram on more than this share of pages is boilerplate (with at least BOILERPLATE_MIN_PAGES pages). */
	const BOILERPLATE_SHARE     = 0.25;
	const BOILERPLATE_MIN_PAGES = 8;

	/**
	 * Clustering weights: identity similarity leads, internal links only break
	 * ties (a page linked from the menu is not on the menu's topic).
	 */
	const W_SEMANTIC  = 3.0;
	const LINK_SHARE  = 0.35;

	/** Words that never say what a page is about (English). */
	const STOP_WORDS = 'the and for with your you our are how what why when who from this that into about can will not but all any has have was were its it\'s his her they them their than then out new more most best top get use using vs via per one two also here there home page welcome official site website menu contact read learn click now near me my is in on at of to by a an or as be do if so up your guide tips complete ultimate';

	/** @var float */
	private $started;
	/** @var float Seconds. */
	private $time_budget;
	/** @var int Bytes, 0 = unlimited. */
	private $mem_budget;
	/** @var bool */
	private $truncated = false;
	/** @var string Community method: louvain (default) or lpa. */
	private $method;

	/** @var array<int,array> post_id => page attrs */
	private $pages = array();
	/** @var array<string,array> node id => node (non-page) */
	private $extra_nodes = array();
	/** @var array<int,array> */
	private $links = array();
	/** @var array<int,array<int,true>> source => [target => true] */
	private $out = array();
	/** @var array<int,array<int,true>> target => [source => true] */
	private $in = array();
	/** @var array<int,array<string,float>> post_id => [term node id => weight] */
	private $page_terms = array();
	/** @var array<string,int> term node id => member count */
	private $term_size = array();
	/** @var array<int,array<string,array>> post_id => [query => {clicks,impressions,position}] */
	private $page_queries = array();
	/** @var array Focus keywords that match an earned query only as a close variant. */
	private $close_variants = array();
	/** @var array<int,true> Pages with any outgoing row in the link map. */
	private $has_out = array();
	/** @var bool At least one page has an audit grade. */
	private $has_audit = false;
	/** @var int Orphans before the list cap. */
	private $orphan_total = 0;
	/** @var array<string,int> query => pages with impressions for it */
	private $query_pages = array();
	/** @var int GSC window actually covered, 0 when no GSC rows. */
	private $window_days = 0;
	/** @var array<int,array<string,float>> post_id => [declared keyword => weight] */
	private $declared = array();
	/** @var array<int,array<string,float>> post_id => [identity gram => IDF weight] */
	private $identity = array();
	/** @var array<string,int> identity gram => pages carrying it */
	private $gram_df = array();
	/** @var array<int,true> Location pages (see load_identity). */
	private $places = array();
	/** @var array<string,true> Grams some page targets (declared keyword, H1 or title). */
	private $head_grams = array();
	/** @var array<string,array<string,int>> identity gram => [written form => count] */
	private $forms = array();
	/** @var string Node id of the default category ("Uncategorized"): not a topic. */
	private $default_term = '';

	/**
	 * @param string $method Community detection: 'louvain' (default) or 'lpa'.
	 */
	public function __construct( $method = 'louvain' ) {
		$this->started = microtime( true );
		$this->method  = 'lpa' === $method ? 'lpa' : 'louvain';

		$max_exec          = (int) ini_get( 'max_execution_time' );
		$this->time_budget = $max_exec > 0 ? min( 20.0, 0.6 * $max_exec ) : 20.0;

		$limit            = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$this->mem_budget = $limit > 0 ? (int) ( 0.7 * $limit ) : 0;
	}

	/**
	 * Cheap fingerprint of the inputs, used as the cache key.
	 */
	public static function fingerprint() {
		global $wpdb;
		$types = self::post_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, MAX(post_modified_gmt) AS m FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in)", $types ), ARRAY_A );

		$edges_table = $wpdb->prefix . 'digispot_link_edges';
		$edges       = self::table_exists( $edges_table ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$edges_table}" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$audit_table = $wpdb->prefix . 'digispot_seo_analysis';
		$audited     = self::table_exists( $audit_table ) ? (string) $wpdb->get_var( "SELECT MAX(updated_at) FROM {$audit_table}" ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$gsc_table = $wpdb->prefix . 'digispot_gsc_query_daily';
		$gsc       = self::table_exists( $gsc_table ) ? (string) $wpdb->get_var( "SELECT MAX(synced_at) FROM {$gsc_table}" ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Content facts (H1, phrases) land after the audit row, from the backfill.
		$facts_table = $wpdb->prefix . 'digispot_content_facts';
		$facts       = self::table_exists( $facts_table ) ? (string) $wpdb->get_var( "SELECT CONCAT(COUNT(*), '-', MAX(computed_at)) FROM {$facts_table}" ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return md5( implode( '|', array( self::SCHEMA_VERSION, $row['n'] ?? 0, $row['m'] ?? '', $edges, $audited, $gsc, $facts ) ) );
	}

	/**
	 * Post types on the map: posts, pages, products and the public custom
	 * types the sitemap lists (attachments and page-builder templates are not
	 * pages anyone visits).
	 */
	public static function post_types() {
		$types = array( 'post', 'page' );
		if ( post_type_exists( 'product' ) ) {
			$types[] = 'product';
		}
		if ( class_exists( 'Digispot_Sitemap_Generator' ) ) {
			$types = array_merge( $types, Digispot_Sitemap_Generator::custom_post_types() );
		}
		return array_values( array_unique( $types ) );
	}

	/** Linked from the site's menus or navigation (page list) — not an orphan. */
	private function in_navigation( $pid, array $p ) {
		if ( null === $this->nav ) {
			$this->nav = class_exists( 'Digispot_Link_Counter' ) ? Digispot_Link_Counter::nav_targets() : array( 'all_pages' => false, 'ids' => array() );
		}
		return in_array( (int) $pid, (array) $this->nav['ids'], true ) || ( ! empty( $this->nav['all_pages'] ) && 'page' === ( $p['type'] ?? '' ) );
	}

	/** @var array{all_pages:bool, ids:int[]}|null Navigation targets (memo). */
	private $nav = null;

	/** Tier from the published page count. */
	public static function tier_for( $count ) {
		if ( $count < 500 ) {
			return 'S';
		}
		return $count <= 5000 ? 'M' : 'L';
	}

	/**
	 * Build the graph.
	 *
	 * @return array Node-link payload.
	 */
	public function build() {
		global $wpdb;

		$types = self::post_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$published = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in)", $types ) );
		$tier      = self::tier_for( $published );

		$this->load_pages( $types );
		$this->load_audit();
		$this->load_links();
		$this->load_terms( $types );
		$this->load_authors();
		$this->load_gsc();
		$this->load_targets();
		$this->load_identity();

		$similar   = $this->over_budget() ? array() : $this->identity_similarity();
		$authority = $this->pagerank();
		$labels    = $this->communities( $similar );
		$clusters  = $this->make_clusters( $labels, $authority, $similar );

		$insights = array(
			'orphans'            => $this->orphans(),
			'cannibal_pairs'     => $this->cannibal_pairs(),
			'declared_vs_actual' => $this->declared_vs_actual(),
			'close_variants'     => $this->close_variants,
			'no_pillar_clusters' => array_values(
				array_map(
					static function ( $c ) {
						return array( 'cluster' => $c['id'], 'label' => $c['label'], 'size' => $c['size'] );
					},
					array_filter(
						$clusters,
						static function ( $c ) {
							return null === $c['pillar'] && $c['size'] >= 3 && 'c0' !== $c['id'];
						}
					)
				)
			),
			'link_candidates'    => $this->link_candidates( $similar ),
		);

		return $this->assemble( $tier, $published, $clusters, $similar, $insights );
	}

	/* ------------------------------------------------------------------ */
	/* Loading                                                            */
	/* ------------------------------------------------------------------ */

	private function load_pages( array $types ) {
		global $wpdb;

		$in      = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$cursor  = 0;
		$lang    = str_replace( '_', '-', get_locale() );
		$front   = (int) get_option( 'page_on_front' );
		$has_gsc = self::table_exists( $wpdb->prefix . 'digispot_gsc_query_daily' );
		if ( $has_gsc && ! class_exists( 'Digispot_URL_Utils' ) ) {
			require_once dirname( __DIR__ ) . '/google-services/class-url-utils.php';
		}

		while ( count( $this->pages ) < self::MAX_PAGES ) {
			if ( $this->over_budget() ) {
				$this->truncated = true;
				return;
			}
			$limit = min( self::CHUNK, self::MAX_PAGES - count( $this->pages ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_author FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ($in) ORDER BY ID ASC LIMIT %d", array_merge( array( $cursor ), $types, array( $limit ) ) ), ARRAY_A );
			if ( empty( $rows ) ) {
				return;
			}
			$ids = array_map( 'intval', wp_list_pluck( $rows, 'ID' ) );
			_prime_post_caches( $ids, false, true );

			foreach ( $rows as $r ) {
				$id     = (int) $r['ID'];
				$robots = strtolower( (string) get_post_meta( $id, '_digispot_meta_robots', true ) );
				$url    = (string) get_permalink( $id );

				$this->pages[ $id ] = array(
					'label'    => '' !== $r['post_title'] ? html_entity_decode( $r['post_title'], ENT_QUOTES, 'UTF-8' ) : '#' . $id,
					'url'      => $url,
					'type'     => $r['post_type'],
					'author'   => (int) $r['post_author'],
					'lang'     => $lang,
					'noindex'  => false !== strpos( $robots, 'noindex' ) || false !== strpos( $robots, 'none' ),
					'front'    => $id === $front,
					'grade'    => null,
					'score'    => null,
					'critical' => null,
					'clicks'   => 0,
					'key'      => $has_gsc ? Digispot_URL_Utils::get_slug_key( $url ) : '',
				);
			}
			$cursor = end( $ids );
			if ( count( $rows ) < $limit ) {
				return;
			}
		}
		// Hit MAX_PAGES with rows still left.
		$this->truncated = true;
	}

	private function load_audit() {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_seo_analysis';
		if ( empty( $this->pages ) || ! self::table_exists( $table ) ) {
			return;
		}
		foreach ( array_chunk( array_keys( $this->pages ), self::CHUNK ) as $ids ) {
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, overall_score, grade, critical_issues FROM {$table} WHERE post_id IN ($in)", $ids ), ARRAY_A );
			foreach ( $rows as $r ) {
				$id = (int) $r['post_id'];
				$this->pages[ $id ]['score']    = (int) $r['overall_score'];
				$this->pages[ $id ]['grade']    = (string) $r['grade'];
				$this->pages[ $id ]['critical'] = (int) $r['critical_issues'];
				$this->has_audit                = true;
			}
		}
	}

	private function load_links() {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_link_edges';
		if ( empty( $this->pages ) || ! self::table_exists( $table ) ) {
			return;
		}
		$cursor = 0;
		while ( true ) {
			if ( $this->over_budget() ) {
				$this->truncated = true;
				return;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, source_post_id, target_post_id FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 5000", $cursor ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( empty( $rows ) ) {
				return;
			}
			foreach ( $rows as $r ) {
				$s = (int) $r[1];
				$t = (int) $r[2];
				if ( isset( $this->pages[ $s ] ) ) {
					$this->has_out[ $s ] = true;
				}
				if ( $s !== $t && isset( $this->pages[ $s ], $this->pages[ $t ] ) ) {
					$this->out[ $s ][ $t ] = true;
					$this->in[ $t ][ $s ]  = true;
				}
			}
			$cursor = (int) $rows[ count( $rows ) - 1 ][0];
			if ( count( $rows ) < 5000 ) {
				return;
			}
		}
	}

	private function load_terms( array $types ) {
		global $wpdb;
		if ( empty( $this->pages ) ) {
			return;
		}
		$this->default_term = 'term:category:' . (int) get_option( 'default_category' );
		$taxes = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( 'post_format' !== $tax->name && array_intersect( (array) $tax->object_type, $types ) ) {
				$taxes[] = $tax->name;
			}
		}
		if ( empty( $taxes ) ) {
			return;
		}
		$tin      = implode( ',', array_fill( 0, count( $taxes ), '%s' ) );
		$term_ids = array();
		foreach ( array_chunk( array_keys( $this->pages ), self::CHUNK ) as $ids ) {
			$pin = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT tr.object_id, tt.term_id, tt.taxonomy FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN ($pin) AND tt.taxonomy IN ($tin)", array_merge( $ids, $taxes ) ), ARRAY_N );
			foreach ( $rows as $r ) {
				$nid = 'term:' . $r[2] . ':' . (int) $r[1];
				$this->page_terms[ (int) $r[0] ][ $nid ] = 'category' === $r[2] ? 1.0 : 0.7;
				$this->term_size[ $nid ]                 = ( $this->term_size[ $nid ] ?? 0 ) + 1;
				$term_ids[ (int) $r[1] ]                 = $r[2];
			}
		}
		if ( empty( $term_ids ) ) {
			return;
		}
		$names = array();
		foreach ( array_chunk( array_keys( $term_ids ), self::CHUNK ) as $ids ) {
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT term_id, name FROM {$wpdb->terms} WHERE term_id IN ($in)", $ids ), ARRAY_N ) as $r ) {
				$names[ (int) $r[0] ] = html_entity_decode( $r[1], ENT_QUOTES, 'UTF-8' );
			}
		}
		foreach ( $term_ids as $tid => $tax ) {
			$nid                       = 'term:' . $tax . ':' . $tid;
			$this->extra_nodes[ $nid ] = array(
				'id'       => $nid,
				'type'     => 'term',
				'label'    => $names[ $tid ] ?? (string) $tid,
				'taxonomy' => $tax,
				'size'     => $this->term_size[ $nid ],
			);
		}
		foreach ( $this->page_terms as $pid => $terms ) {
			foreach ( $terms as $nid => $w ) {
				$this->links[] = array( 'source' => 'page:' . $pid, 'target' => $nid, 'relation' => 'in_term', 'weight' => $w );
			}
		}
	}

	private function load_authors() {
		$authors = array();
		foreach ( $this->pages as $pid => $p ) {
			if ( $p['author'] > 0 ) {
				$authors[ $p['author'] ] = true;
				$this->links[]           = array( 'source' => 'page:' . $pid, 'target' => 'entity:person:' . $p['author'], 'relation' => 'authored_by', 'weight' => 1 );
			}
		}
		if ( empty( $authors ) ) {
			return;
		}
		$users = get_users(
			array(
				'include' => array_keys( $authors ),
				'fields'  => array( 'ID', 'display_name' ),
			)
		);
		$names = array();
		foreach ( $users as $u ) {
			$names[ (int) $u->ID ] = $u->display_name;
		}
		foreach ( array_keys( $authors ) as $uid ) {
			$this->extra_nodes[ 'entity:person:' . $uid ] = array(
				'id'    => 'entity:person:' . $uid,
				'type'  => 'person',
				'label' => $names[ $uid ] ?? '#' . $uid,
			);
		}
	}

	/**
	 * ranks_for from the stored GSC page × query × device × day rows. Sums
	 * across devices; covers the last 28 days of stored data, or less when the
	 * table holds less (window_days says which).
	 */
	private function load_gsc() {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_gsc_query_daily';
		if ( empty( $this->pages ) || ! self::table_exists( $table ) || $this->over_budget() ) {
			return;
		}
		$range = $wpdb->get_row( "SELECT MIN(metric_date) AS lo, MAX(metric_date) AS hi FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( empty( $range['hi'] ) ) {
			return;
		}
		$hi   = strtotime( $range['hi'] . ' 00:00:00 UTC' );
		$from = max( strtotime( $range['lo'] . ' 00:00:00 UTC' ), $hi - 27 * DAY_IN_SECONDS );

		$this->window_days = (int) round( ( $hi - $from ) / DAY_IN_SECONDS ) + 1;

		$by_key = array();
		foreach ( $this->pages as $pid => $p ) {
			if ( '' !== $p['key'] ) {
				$by_key[ $p['key'] ] = $pid;
			}
		}

		// Bounded: one prepared query per chunk of page keys, each capped.
		$since = gmdate( 'Y-m-d', $from );
		$psum  = array();
		foreach ( array_chunk( array_keys( $by_key ), self::CHUNK ) as $keys ) {
			if ( $this->over_budget() ) {
				$this->truncated = true;
				break;
			}
			$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->prepare(
					"SELECT page_key, query, SUM(clicks) AS c, SUM(impressions) AS i, SUM(position_sum) AS ps FROM {$table} WHERE metric_date >= %s AND page_key IN ($in) GROUP BY page_key, query ORDER BY c DESC, i DESC LIMIT 20000",
					array_merge( array( $since ), array_map( 'strval', $keys ) )
				),
				ARRAY_N
			);
			foreach ( $rows as $r ) {
				$pid = $by_key[ $r[0] ] ?? 0;
				if ( ! $pid ) {
					continue;
				}
				$q = strtolower( trim( $r[1] ) );
				if ( '' === $q ) {
					continue;
				}
				$clicks = (int) $r[2];
				$impr   = (int) $r[3];
				if ( isset( $this->page_queries[ $pid ][ $q ] ) ) {
					// Same query in another letter case: sum into the existing row.
					$had = $this->page_queries[ $pid ][ $q ]['impressions'] > 0;
					$this->page_queries[ $pid ][ $q ]['clicks']      += $clicks;
					$this->page_queries[ $pid ][ $q ]['impressions'] += $impr;
				} elseif ( count( $this->page_queries[ $pid ] ?? array() ) < self::MAX_RANKS_FOR ) {
					$had                              = false;
					$this->page_queries[ $pid ][ $q ] = array( 'clicks' => $clicks, 'impressions' => $impr, 'position' => null );
				} else {
					continue;
				}
				$psum[ $pid ][ $q ]              = ( $psum[ $pid ][ $q ] ?? 0 ) + (float) $r[4];
				$this->pages[ $pid ]['clicks'] += $clicks;
				if ( ! $had && $this->page_queries[ $pid ][ $q ]['impressions'] > 0 ) {
					$this->query_pages[ $q ] = ( $this->query_pages[ $q ] ?? 0 ) + 1;
				}
			}
			unset( $rows );
		}
		foreach ( $psum as $pid => $queries ) {
			foreach ( $queries as $q => $ps ) {
				$impr = $this->page_queries[ $pid ][ $q ]['impressions'];
				$this->page_queries[ $pid ][ $q ]['position'] = $impr > 0 ? round( $ps / $impr, 1 ) : null;
			}
		}

		foreach ( $this->page_queries as $pid => $queries ) {
			foreach ( $queries as $q => $m ) {
				$nid = self::query_id( $q );
				if ( ! isset( $this->extra_nodes[ $nid ] ) ) {
					$this->extra_nodes[ $nid ] = array( 'id' => $nid, 'type' => 'query', 'label' => $q, 'clicks' => 0, 'impressions' => 0 );
				}
				$this->extra_nodes[ $nid ]['clicks']      += $m['clicks'];
				$this->extra_nodes[ $nid ]['impressions'] += $m['impressions'];
				$this->links[] = array(
					'source'      => 'page:' . $pid,
					'target'      => $nid,
					'relation'    => 'ranks_for',
					'weight'      => $m['clicks'],
					'clicks'      => $m['clicks'],
					'impressions' => $m['impressions'],
					'position'    => $m['position'],
					'window_days' => $this->window_days,
				);
			}
		}
	}

	/** targets overlay from the declared focus / secondary keywords. */
	private function load_targets() {
		foreach ( array_keys( $this->pages ) as $pid ) {
			$kws   = array();
			$focus = self::norm( (string) get_post_meta( $pid, '_digispot_focus_keyword', true ) );
			if ( '' !== $focus ) {
				$kws[ $focus ] = 1.0;
			}
			$secondary = get_post_meta( $pid, '_digispot_secondary_keywords', true );
			if ( is_string( $secondary ) && '' !== $secondary ) {
				$decoded   = json_decode( $secondary, true );
				$secondary = is_array( $decoded ) ? $decoded : explode( ',', $secondary );
			}
			foreach ( (array) $secondary as $kw ) {
				$kw = self::norm( (string) $kw );
				if ( '' !== $kw && ! isset( $kws[ $kw ] ) ) {
					$kws[ $kw ] = 0.6;
				}
			}
			foreach ( array_slice( $kws, 0, self::MAX_TARGETS, true ) as $kw => $w ) {
				$kw  = (string) $kw;
				$this->declared[ $pid ][ $kw ] = $w;
				$nid = self::query_id( $kw );
				if ( ! isset( $this->extra_nodes[ $nid ] ) ) {
					$this->extra_nodes[ $nid ] = array( 'id' => $nid, 'type' => 'query', 'label' => $kw, 'clicks' => 0, 'impressions' => 0, 'declared_only' => true );
				}
				$this->links[] = array( 'source' => 'page:' . $pid, 'target' => $nid, 'relation' => 'targets', 'weight' => $w );
				if ( 1.0 === $w ) {
					$this->pages[ $pid ]['focus'] = $kw;
				}
			}
		}
	}

	/**
	 * Each page's identity: what it targets, as weighted grams (words and
	 * adjacent word pairs). Declared keywords weigh most, then the H1 and the
	 * title, then the top body phrases the content facts stored at audit time
	 * (nothing is parsed here). A title or H1 that several pages share is a
	 * template, not an identity, and the site name is about every page, so
	 * neither counts. Grams on a quarter of the site are dropped as
	 * boilerplate, grams on one page can match nothing, the rest are
	 * IDF-weighted.
	 */
	private function load_identity() {
		global $wpdb;
		if ( empty( $this->pages ) ) {
			return;
		}
		$facts_t   = $wpdb->prefix . 'digispot_content_facts';
		$terms_t   = $wpdb->prefix . 'digispot_content_terms';
		$has_facts = self::table_exists( $facts_t );
		$has_terms = self::table_exists( $terms_t );
		$h1        = array();
		$body      = array();
		foreach ( array_chunk( array_keys( $this->pages ), self::CHUNK ) as $ids ) {
			if ( $this->over_budget() ) {
				$this->truncated = true;
				break;
			}
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			if ( $has_facts ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT post_id, outline FROM {$facts_t} WHERE post_id IN ($in)", $ids ), ARRAY_N ) as $r ) {
					foreach ( (array) json_decode( (string) $r[1], true ) as $h ) {
						if ( 1 === (int) ( $h['l'] ?? 0 ) && '' !== trim( (string) ( $h['t'] ?? '' ) ) ) {
							$h1[ (int) $r[0] ] = html_entity_decode( trim( (string) $h['t'] ), ENT_QUOTES, 'UTF-8' );
							break;
						}
					}
				}
			}
			if ( $has_terms ) {
				// Phrases say more than single words: every stored phrase, the top 5 words.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT post_id, n, term, rank_in_page FROM {$terms_t} WHERE post_id IN ($in) AND ( n > 1 OR rank_in_page <= 5 )", $ids ), ARRAY_N ) as $r ) {
					$body[ (int) $r[0] ][] = array( (int) $r[1], (string) $r[2], (int) $r[3] );
				}
			}
		}

		$seen = array();
		foreach ( $this->pages as $pid => $p ) {
			$seen[ self::norm( $p['label'] ) ] = ( $seen[ self::norm( $p['label'] ) ] ?? 0 ) + 1;
			if ( isset( $h1[ $pid ] ) && self::norm( $h1[ $pid ] ) !== self::norm( $p['label'] ) ) {
				$seen[ self::norm( $h1[ $pid ] ) ] = ( $seen[ self::norm( $h1[ $pid ] ) ] ?? 0 ) + 1;
			}
		}
		$brand  = self::modifiers();
		$places = self::modifiers( true );

		$grams = array();
		foreach ( $this->pages as $pid => $p ) {
			$g = array();
			foreach ( $this->declared[ $pid ] ?? array() as $kw => $w ) {
				$this->add_grams( $g, (string) $kw, 1.0 === $w ? self::W_FOCUS : self::W_SECONDARY, $brand );
			}
			$heading = $h1[ $pid ] ?? '';
			if ( '' !== $heading && 1 === $seen[ self::norm( $heading ) ] ) {
				$this->add_grams( $g, $heading, self::W_H1, $brand );
			}
			if ( 1 === $seen[ self::norm( $p['label'] ) ] ) {
				$this->add_grams( $g, $p['label'], self::W_TITLE, $brand );
			}
			foreach ( $body[ $pid ] ?? array() as $row ) {
				$words = self::words( self::strip_brand( $row[1], $brand ), $forms );
				if ( empty( $words ) ) {
					continue;
				}
				$w = self::W_BODY * ( count( $words ) > 1 ? 1.0 : 0.5 ) * max( 0.5, 1 - 0.05 * ( $row[2] - 1 ) );
				$this->add_gram( $g, implode( ' ', $words ), implode( ' ', $forms ), $w );
			}
			$grams[ $pid ] = $g;

			// A location page's title names a place and little else: "SmileCare
			// Dental Whitefield", "Dentist in Koramangala". It belongs with the
			// other locations, not in whichever topic its links lean to. The
			// title decides, not the H1: "Home" with an H1 "Best Dentist in
			// Bengaluru" is not a location page, nor is the front page.
			if ( $places && ! $p['front']
				&& self::strip_brand( $p['label'], $places ) !== self::strip_brand( $p['label'], array() )
				&& count( array_unique( self::words( self::strip_brand( $p['label'], $brand ) ) ) ) <= 1 ) {
				$this->places[ $pid ] = true;
			}

			$focus = $p['focus'] ?? '';
			$this->pages[ $pid ]['h1']            = '' !== $heading ? $heading : null;
			$this->pages[ $pid ]['target']        = '' !== $focus ? $focus : ( '' !== $heading ? $heading : $p['label'] );
			$this->pages[ $pid ]['target_source'] = '' !== $focus ? 'focus' : ( '' !== $heading ? 'h1' : 'title' );
		}

		// A body phrase no page targets is filler or template copy
		// ("answer because every"): it only reinforces what some page targets.
		foreach ( $grams as $pid => $g ) {
			$g = array_intersect_key( $g, $this->head_grams );
			arsort( $g );
			$grams[ $pid ] = array_slice( $g, 0, self::MAX_GRAMS, true );
			foreach ( $grams[ $pid ] as $t => $_ ) {
				$this->gram_df[ $t ] = ( $this->gram_df[ $t ] ?? 0 ) + 1;
			}
		}
		$n   = count( array_filter( $grams ) );
		$max = $n >= self::BOILERPLATE_MIN_PAGES ? self::BOILERPLATE_SHARE * $n : PHP_INT_MAX;
		foreach ( $grams as $pid => $g ) {
			$keep = array();
			foreach ( $g as $t => $w ) {
				$df = $this->gram_df[ $t ];
				if ( $df >= 2 && $df <= $max ) {
					$keep[ $t ] = $w * log( 1 + $n / $df );
				}
			}
			if ( $keep ) {
				$this->identity[ $pid ] = $keep;
			}
		}
	}

	/**
	 * Identity similarity: weighted Jaccard over the grams, top MAX_SIMILAR
	 * per page through an inverted index (no all-pairs scan). One shared word
	 * is a coincidence ("24 hours in X" / "24 hours in Y"), so a pair needs
	 * two shared grams or a shared phrase.
	 *
	 * @return array<int,array<int,float>> post_id => [post_id => score]
	 */
	private function identity_similarity() {
		$n     = count( $this->identity );
		$rare  = max( 3, (int) floor( 0.02 * $n ) );
		// Common grams (on many pages) only score pages a rarer gram already
		// found, so one page never walks thousands of postings.
		$wide  = max( 50, (int) floor( 0.05 * $n ) );
		$index = array();
		$sum   = array();
		foreach ( $this->identity as $pid => $g ) {
			$sum[ $pid ] = array_sum( $g );
			foreach ( $g as $t => $_ ) {
				if ( $this->gram_df[ $t ] <= $wide ) {
					$index[ $t ][] = $pid;
				}
			}
		}
		$out = array();
		foreach ( $this->identity as $pid => $g ) {
			$inter  = array();
			$shared = array();
			$phrase = array();
			$common = array();
			foreach ( $g as $t => $w ) {
				if ( ! isset( $index[ $t ] ) ) {
					$common[ $t ] = $w;
					continue;
				}
				// A phrase, or a word only a handful of pages use ("crowns"), is evidence on its own.
				$multi = false !== strpos( (string) $t, ' ' ) || $this->gram_df[ $t ] <= $rare;
				foreach ( $index[ $t ] as $other ) {
					if ( $other === $pid ) {
						continue;
					}
					$inter[ $other ]  = ( $inter[ $other ] ?? 0 ) + min( $w, $this->identity[ $other ][ $t ] );
					$shared[ $other ] = ( $shared[ $other ] ?? 0 ) + 1;
					if ( $multi ) {
						$phrase[ $other ] = true;
					}
				}
			}
			foreach ( $common as $t => $w ) {
				$multi = false !== strpos( (string) $t, ' ' );
				foreach ( array_keys( $inter ) as $other ) {
					if ( isset( $this->identity[ $other ][ $t ] ) ) {
						$inter[ $other ] += min( $w, $this->identity[ $other ][ $t ] );
						++$shared[ $other ];
						if ( $multi ) {
							$phrase[ $other ] = true;
						}
					}
				}
			}
			$sims = array();
			foreach ( $inter as $other => $i ) {
				if ( $shared[ $other ] < 2 && ! isset( $phrase[ $other ] ) ) {
					continue;
				}
				$s = $i / ( $sum[ $pid ] + $sum[ $other ] - $i );
				if ( $s >= self::MIN_SIMILARITY ) {
					$sims[ $other ] = $s;
				}
			}
			arsort( $sims );
			foreach ( array_slice( $sims, 0, self::MAX_SIMILAR, true ) as $other => $s ) {
				$out[ $pid ][ $other ] = round( $s, 3 );
			}
			// Leave clustering, PageRank and the insights their share of the budget.
			if ( $this->over_budget( 0.6 ) ) {
				$this->truncated = true;
				break;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Derived                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Internal PageRank over links_to: packed index arrays, 20 iterations,
	 * damping 0.85, dangling mass spread evenly. Scaled to 0–100.
	 *
	 * @return array<int,float> post_id => authority
	 */
	private function pagerank() {
		$ids = array_keys( $this->pages );
		$n   = count( $ids );
		if ( 0 === $n ) {
			return array();
		}
		$idx = array_flip( $ids );
		$src = array();
		$dst = array();
		$deg = array_fill( 0, $n, 0 );
		foreach ( $this->out as $s => $targets ) {
			foreach ( $targets as $t => $_ ) {
				$src[] = $idx[ $s ];
				$dst[] = $idx[ $t ];
				++$deg[ $idx[ $s ] ];
			}
		}
		$m    = count( $src );
		$rank = array_fill( 0, $n, 1.0 / $n );
		$d    = 0.85;
		for ( $iter = 0; $iter < 20; $iter++ ) {
			$dangling = 0.0;
			for ( $i = 0; $i < $n; $i++ ) {
				if ( 0 === $deg[ $i ] ) {
					$dangling += $rank[ $i ];
				}
			}
			$base = ( 1 - $d ) / $n + $d * $dangling / $n;
			$next = array_fill( 0, $n, $base );
			for ( $e = 0; $e < $m; $e++ ) {
				$next[ $dst[ $e ] ] += $d * $rank[ $src[ $e ] ] / $deg[ $src[ $e ] ];
			}
			$rank = $next;
		}
		$max = max( $rank );
		$out = array();
		foreach ( $ids as $i => $pid ) {
			$out[ $pid ] = $max > 0 ? round( 100 * $rank[ $i ] / $max, 2 ) : 0.0;
		}
		return $out;
	}

	/**
	 * Topic communities over pages + terms + shared queries.
	 *
	 * Edges, strongest first: identity similarity (W_SEMANTIC × score), shared
	 * categories/tags, shared search queries, then internal links scaled by
	 * LINK_SHARE so a link only tips a page that is otherwise undecided.
	 *
	 * Default is Louvain modularity. Plain weighted label propagation (the
	 * first P0 cut, `method=lpa`) floods on a real, densely linked site: one
	 * label took 1,395 of 1,454 pages. Both are deterministic: a fixed
	 * visiting order (seeded shuffle, no global mt_srand) and ties go to the
	 * current community, then the lowest id.
	 *
	 * @param array<int,array<int,float>> $similar Identity similarity.
	 * @return array<int,int> post_id => community index
	 */
	private function communities( array $similar ) {
		$total = count( $this->pages );
		if ( 0 === $total ) {
			return array();
		}
		$nodes = array();
		foreach ( array_keys( $this->pages ) as $pid ) {
			$nodes[] = 'page:' . $pid;
		}
		$idx = array_flip( $nodes );
		$adj = array();
		$add = static function ( $a, $b, $w ) use ( &$adj ) {
			$adj[ $a ][ $b ] = ( $adj[ $a ][ $b ] ?? 0 ) + $w;
			$adj[ $b ][ $a ] = ( $adj[ $b ][ $a ] ?? 0 ) + $w;
		};
		// A page linked from more than a fifth of the site is navigation-like
		// (home, contact, a hub): a link to it says little about topic.
		foreach ( $this->out as $s => $targets ) {
			foreach ( $targets as $t => $_ ) {
				$add( $idx[ 'page:' . $s ], $idx[ 'page:' . $t ], self::LINK_SHARE * self::link_weight( count( $this->in[ $t ] ), $total ) );
			}
		}
		foreach ( $similar as $a => $others ) {
			foreach ( $others as $b => $s ) {
				$add( $idx[ 'page:' . $a ], $idx[ 'page:' . $b ], self::W_SEMANTIC * $s );
			}
		}
		// Terms that tag more than half the site carry no grouping signal, nor
		// does the default category (posts nobody filed).
		foreach ( $this->page_terms as $pid => $terms ) {
			foreach ( $terms as $nid => $w ) {
				if ( $nid === $this->default_term || $this->term_size[ $nid ] < 2 || $this->term_size[ $nid ] > 0.5 * $total ) {
					continue;
				}
				if ( ! isset( $idx[ $nid ] ) ) {
					$idx[ $nid ] = count( $nodes );
					$nodes[]     = $nid;
				}
				$add( $idx[ 'page:' . $pid ], $idx[ $nid ], $w );
			}
		}
		$q_pages = array();
		foreach ( $this->page_queries as $pid => $queries ) {
			foreach ( $queries as $q => $m ) {
				if ( $m['impressions'] > 0 ) {
					$q_pages[ $q ][] = $pid;
				}
			}
		}
		foreach ( $q_pages as $q => $pids ) {
			if ( count( $pids ) < 2 || $this->is_boilerplate_query( count( $pids ) ) ) {
				continue;
			}
			$nid         = self::query_id( $q );
			$idx[ $nid ] = count( $nodes );
			$nodes[]     = $nid;
			foreach ( $pids as $pid ) {
				$add( $idx[ 'page:' . $pid ], $idx[ $nid ], 0.8 );
			}
		}

		$n     = count( $nodes );
		$order = self::seeded_order( $n );
		$label = 'lpa' === $this->method ? $this->label_propagation( $adj, $n, $order ) : $this->louvain( $adj, $n, $order );

		$out = array();
		foreach ( array_keys( $this->pages ) as $pid ) {
			$out[ $pid ] = count( $this->places ) > 1 && isset( $this->places[ $pid ] ) ? self::PLACES : $label[ $idx[ 'page:' . $pid ] ];
		}
		return $out;
	}

	/** Weight of one links_to edge in community detection, by the target's inbound count. */
	private static function link_weight( $inbound, $total ) {
		$mode = defined( 'DIGISPOT_GRAPH_LINKW' ) ? DIGISPOT_GRAPH_LINKW : 'log';
		if ( 'flat' === $mode ) {
			return $inbound > 0.2 * $total ? 0.3 : 1.0;
		}
		return 1.0 / ( 1.0 + log( 1 + $inbound / 10 ) );
	}

	/** Deterministic Fisher–Yates order from a fixed LCG seed. */
	private static function seeded_order( $n ) {
		$order = range( 0, max( 0, $n - 1 ) );
		$seed  = 42;
		for ( $i = $n - 1; $i > 0; $i-- ) {
			$seed        = ( $seed * 1103515245 + 12345 ) & 0x7fffffff;
			$j           = $seed % ( $i + 1 );
			$tmp         = $order[ $i ];
			$order[ $i ] = $order[ $j ];
			$order[ $j ] = $tmp;
		}
		return $order;
	}

	/** Weighted label propagation (kept for comparison: `method=lpa`). */
	private function label_propagation( array $adj, $n, array $order ) {
		$label = range( 0, $n - 1 );
		for ( $round = 0; $round < 30; $round++ ) {
			$changed = 0;
			foreach ( $order as $v ) {
				if ( empty( $adj[ $v ] ) ) {
					continue;
				}
				$score = array();
				foreach ( $adj[ $v ] as $u => $w ) {
					$score[ $label[ $u ] ] = ( $score[ $label[ $u ] ] ?? 0 ) + $w;
				}
				$best   = $label[ $v ];
				$best_w = $score[ $best ] ?? -1;
				foreach ( $score as $l => $w ) {
					if ( $w > $best_w + 1e-9 || ( abs( $w - $best_w ) <= 1e-9 && $l < $best && $best !== $label[ $v ] ) ) {
						$best   = $l;
						$best_w = $w;
					}
				}
				if ( $best !== $label[ $v ] ) {
					$label[ $v ] = $best;
					++$changed;
				}
			}
			if ( 0 === $changed || $this->over_budget() ) {
				break;
			}
		}
		return $label;
	}

	/**
	 * Louvain modularity: local moves, then fold each community into one
	 * node and repeat until nothing moves. Adjacency is symmetric; a folded
	 * community keeps its internal weight as a self-loop entry.
	 *
	 * @return array<int,int> node index => community index
	 */
	private function louvain( array $adj, $n, array $order ) {
		$member = range( 0, $n - 1 ); // original node => current super-node
		$size   = $n;
		for ( $level = 0; $level < 10; $level++ ) {
			$k = array_fill( 0, $size, 0.0 );
			foreach ( $adj as $i => $row ) {
				$k[ $i ] = array_sum( $row );
			}
			$m2 = array_sum( $k );
			if ( $m2 <= 0 ) {
				break;
			}
			$comm = range( 0, $size - 1 );
			$tot  = $k;
			$moved_any = false;
			$visit     = $level ? range( 0, $size - 1 ) : $order;
			for ( $pass = 0; $pass < 20; $pass++ ) {
				$moves = 0;
				foreach ( $visit as $i ) {
					if ( empty( $adj[ $i ] ) ) {
						continue;
					}
					$wc = array();
					foreach ( $adj[ $i ] as $u => $w ) {
						if ( $u !== $i ) {
							$wc[ $comm[ $u ] ] = ( $wc[ $comm[ $u ] ] ?? 0 ) + $w;
						}
					}
					$own          = $comm[ $i ];
					$tot[ $own ] -= $k[ $i ];
					$best         = $own;
					$best_gain    = ( $wc[ $own ] ?? 0 ) - $tot[ $own ] * $k[ $i ] / $m2;
					foreach ( $wc as $c => $w ) {
						$gain = $w - $tot[ $c ] * $k[ $i ] / $m2;
						if ( $gain > $best_gain + 1e-12 || ( abs( $gain - $best_gain ) <= 1e-12 && $c < $best && $best !== $own ) ) {
							$best      = $c;
							$best_gain = $gain;
						}
					}
					$tot[ $best ] += $k[ $i ];
					if ( $best !== $own ) {
						$comm[ $i ] = $best;
						++$moves;
					}
				}
				if ( 0 === $moves ) {
					break;
				}
				$moved_any = true;
				if ( $this->over_budget() ) {
					break;
				}
			}
			if ( ! $moved_any ) {
				break;
			}
			// Renumber and fold.
			$renum = array();
			foreach ( $comm as $c ) {
				if ( ! isset( $renum[ $c ] ) ) {
					$renum[ $c ] = count( $renum );
				}
			}
			$next = array();
			foreach ( $adj as $i => $row ) {
				$ci = $renum[ $comm[ $i ] ];
				foreach ( $row as $u => $w ) {
					$cu               = $renum[ $comm[ $u ] ];
					$next[ $ci ][ $cu ] = ( $next[ $ci ][ $cu ] ?? 0 ) + $w;
				}
			}
			foreach ( $member as $v => $s ) {
				$member[ $v ] = $renum[ $comm[ $s ] ];
			}
			$adj  = $next;
			$size = count( $renum );
			if ( $this->over_budget() ) {
				break;
			}
		}
		return $member;
	}

	/**
	 * Group pages by label, pick a label, a pillar and a head query.
	 * A page Louvain left alone joins the cluster it is most similar or
	 * linked to; only pages with no signal at all are pooled into `c0`
	 * ("Unclustered pages").
	 */
	private function make_clusters( array $labels, array $authority, array $similar ) {
		$groups = array();
		foreach ( $labels as $pid => $l ) {
			$groups[ $l ][] = $pid;
		}
		$reverse = array();
		foreach ( $similar as $a => $others ) {
			foreach ( $others as $b => $s ) {
				if ( 1 === count( $groups[ $labels[ $b ] ] ) ) {
					$reverse[ $b ][ $a ] = $s;
				}
			}
		}
		$moves = array();
		foreach ( $groups as $l => $members ) {
			if ( 1 !== count( $members ) ) {
				continue;
			}
			$pid = $members[0];
			$aff = array();
			foreach ( ( $similar[ $pid ] ?? array() ) + ( $reverse[ $pid ] ?? array() ) as $o => $s ) {
				$aff[ $labels[ $o ] ] = ( $aff[ $labels[ $o ] ] ?? 0 ) + self::W_SEMANTIC * $s;
			}
			foreach ( ( $this->out[ $pid ] ?? array() ) + ( $this->in[ $pid ] ?? array() ) as $o => $_ ) {
				$aff[ $labels[ $o ] ] = ( $aff[ $labels[ $o ] ] ?? 0 ) + self::LINK_SHARE;
			}
			$best = null;
			foreach ( $aff as $c => $w ) {
				if ( $c !== $l && self::PLACES !== $c && count( $groups[ $c ] ) > 1 && ( null === $best || $w > $aff[ $best ] || ( $w === $aff[ $best ] && $c < $best ) ) ) {
					$best = $c;
				}
			}
			if ( null !== $best ) {
				$moves[ $pid ] = $best;
			}
		}
		foreach ( $moves as $pid => $c ) {
			unset( $groups[ $labels[ $pid ] ] );
			$groups[ $c ][] = $pid;
		}
		$loose = array();
		foreach ( $groups as $l => $members ) {
			if ( count( $members ) < 2 ) {
				$loose = array_merge( $loose, $members );
				unset( $groups[ $l ] );
			}
		}
		uasort(
			$groups,
			static function ( $a, $b ) {
				return count( $b ) - count( $a );
			}
		);

		$clusters = array();
		$n        = 0;
		foreach ( $groups as $l => $members ) {
			$cid = 'c' . ( ++$n );
			$c   = $this->describe_cluster( $cid, $members, $authority );
			if ( self::PLACES === $l ) {
				$c['label']        = __( 'Locations', 'digispot-ai' );
				$c['label_source'] = 'locations';
			}
			$clusters[] = $c;
		}
		if ( $loose ) {
			$c           = $this->describe_cluster( 'c0', $loose, $authority );
			$c['label']        = __( 'Unclustered pages', 'digispot-ai' );
			$c['label_source'] = 'none';
			$c['pillar']       = null;
			$clusters[]  = $c;
		}
		foreach ( $clusters as $c ) {
			foreach ( $c['members'] as $pid ) {
				$this->pages[ $pid ]['cluster'] = $c['id'];
			}
		}
		foreach ( $authority as $pid => $a ) {
			$this->pages[ $pid ]['authority'] = $a;
		}
		return $clusters;
	}

	private function describe_cluster( $cid, array $members, array $authority ) {
		$set    = array_flip( $members );
		$size   = count( $members );
		$clicks = 0;
		$terms  = array();
		$qsum   = array();
		foreach ( $members as $pid ) {
			$clicks += $this->pages[ $pid ]['clicks'];
			foreach ( $this->page_terms[ $pid ] ?? array() as $nid => $w ) {
				$terms[ $nid ] = ( $terms[ $nid ] ?? 0 ) + 1;
			}
			foreach ( $this->page_queries[ $pid ] ?? array() as $q => $m ) {
				$qsum[ $q ] = ( $qsum[ $q ] ?? 0 ) + $m['clicks'] + $m['impressions'] / 1000;
			}
		}
		arsort( $qsum );
		$head = null;
		foreach ( array_keys( $qsum ) as $q ) {
			if ( ! $this->is_boilerplate_query( $this->query_pages[ $q ] ?? 0 ) ) {
				$head = (string) $q;
				break;
			}
		}

		// Pillar: the member the cluster itself links to most (at least
		// $need in-cluster inbound links), ties to site-wide authority; with
		// GSC it must also rank for the head query. Site-wide authority alone
		// crowns whatever page the whole site links to (a monetised hub).
		$need   = $size <= 2 ? 1 : min( 10, max( 2, (int) ceil( 0.2 * ( $size - 1 ) ) ) );
		$inside = array();
		foreach ( $members as $pid ) {
			$inside[ $pid ] = count( array_intersect_key( $this->in[ $pid ] ?? array(), $set ) );
		}
		usort(
			$members,
			static function ( $a, $b ) use ( $inside, $authority ) {
				return $inside[ $b ] <=> $inside[ $a ] ?: ( ( $authority[ $b ] ?? 0 ) <=> ( $authority[ $a ] ?? 0 ) ?: $a <=> $b );
			}
		);
		$pillar = null;
		foreach ( $members as $pid ) {
			if ( $inside[ $pid ] < $need ) {
				break;
			}
			if ( null !== $head && ! isset( $this->page_queries[ $pid ][ $head ] ) ) {
				continue;
			}
			$pillar = $pid;
			break;
		}

		// Label: the name that best fits the cluster, scored as
		// share-of-cluster × share-of-site (a site-wide "Europe" loses to a
		// "london" tag on a London cluster). The site's own category or tag,
		// else the phrase its pages target together, else the query it earns
		// most. A page title only when the pages share nothing: "Contact Us"
		// is not a topic.
		$label  = null;
		$source = 'page';
		$best   = 0.0;
		foreach ( $terms as $nid => $count ) {
			if ( $nid === $this->default_term || ! isset( $this->extra_nodes[ $nid ] ) || $count / $size < 0.3 ) {
				continue;
			}
			$fit = 1.1 * ( $count / $size ) * ( $count / max( 1, $this->term_size[ $nid ] ) );
			if ( $fit > $best ) {
				$best   = $fit;
				$label  = $this->extra_nodes[ $nid ]['label'];
				$source = 'term';
			}
		}
		$keywords = $this->shared_grams( $members );
		$need     = max( 2, (int) ceil( 0.3 * $size ) );
		foreach ( $keywords as $t => $count ) {
			if ( $count < $need ) {
				break;
			}
			// The longer phrase wins on the same pages ("Root Canal Treatment" over "Canal Treatment").
			$fit = ( $count / $size ) * ( $count / $this->gram_df[ $t ] ) * ( 1 + 0.5 * substr_count( (string) $t, ' ' ) );
			if ( $fit > $best ) {
				$best   = $fit;
				$label  = self::title_case( $this->display( $t ) );
				$source = 'phrase';
			}
		}
		if ( null === $label && null !== $head ) {
			$label  = self::title_case( $head );
			$source = 'query';
		}
		if ( null === $label ) {
			$label = null !== $pillar ? $this->pages[ $pillar ]['label'] : $this->pages[ $members[0] ]['label'];
		}
		$keywords = array_map( 'strval', array_keys( array_slice( $keywords, 0, 6, true ) ) );
		$identity = $keywords ? array_slice( $keywords, 0, 5 ) : array( (string) $members[0] );
		sort( $identity );

		return array(
			'id'            => $cid,
			// Same top keywords, same key: lets a rename survive a rebuild.
			'key'           => substr( md5( implode( '|', $identity ) ), 0, 10 ),
			'label'         => $label,
			'label_source'  => $source,
			'keywords'      => $keywords,
			'size'          => $size,
			'members_count' => $size,
			'clicks'        => $clicks,
			'head_query'    => $head,
			'pillar'        => null !== $pillar ? 'page:' . $pillar : null,
			'pillar_title'  => null !== $pillar ? $this->pages[ $pillar ]['label'] : null,
			// Strongest member by in-cluster links: the suggestion when there is no pillar.
			'pillar_candidate'       => 'page:' . $members[0],
			'pillar_candidate_title' => $this->pages[ $members[0] ]['label'],
			'members'       => $members,
		);
	}

	private function orphans() {
		$rows = array();
		foreach ( $this->pages as $pid => $p ) {
			// Noindex pages are kept out of search on purpose: not an orphan problem.
			if ( ! $p['front'] && ! $p['noindex'] && empty( $this->in[ $pid ] ) && ! $this->in_navigation( $pid, $p ) ) {
				$rows[] = array( 'page' => 'page:' . $pid, 'title' => $p['label'], 'clicks' => $p['clicks'], 'cluster' => $p['cluster'] ?? null );
			}
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['clicks'] <=> $a['clicks'];
			}
		);
		$this->orphan_total = count( $rows );
		return array_slice( $rows, 0, self::MAX_INSIGHT_ROWS );
	}

	/**
	 * Two pages share a query, both have impressions, and neither holds 80 %
	 * of the clicks (of the impressions when nobody clicked).
	 */
	private function cannibal_pairs() {
		$by_query = array();
		foreach ( $this->page_queries as $pid => $queries ) {
			foreach ( $queries as $q => $m ) {
				if ( $m['impressions'] > 0 ) {
					$by_query[ $q ][ $pid ] = $m;
				}
			}
		}
		$rows = array();
		foreach ( $by_query as $q => $pages ) {
			if ( count( $pages ) < 2 ) {
				continue;
			}
			$clicks = array_sum( array_column( $pages, 'clicks' ) );
			$impr   = array_sum( array_column( $pages, 'impressions' ) );
			$metric = $clicks > 0 ? 'clicks' : 'impressions';
			$sum    = $clicks > 0 ? $clicks : $impr;
			uasort(
				$pages,
				static function ( $a, $b ) use ( $metric ) {
					return $b[ $metric ] <=> $a[ $metric ];
				}
			);
			$top = array_slice( $pages, 0, 2, true );
			if ( max( array_column( $top, $metric ) ) >= 0.8 * $sum ) {
				continue;
			}
			$ids    = array_keys( $top );
			$rows[] = array(
				'query'       => $q,
				'a'           => 'page:' . $ids[0],
				'b'           => 'page:' . $ids[1],
				'a_title'     => $this->pages[ $ids[0] ]['label'],
				'b_title'     => $this->pages[ $ids[1] ]['label'],
				'a_clicks'    => $top[ $ids[0] ]['clicks'],
				'b_clicks'    => $top[ $ids[1] ]['clicks'],
				'impressions' => $impr,
				'window_days' => $this->window_days,
			);
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['impressions'] <=> $a['impressions'];
			}
		);
		return array_slice( $rows, 0, self::MAX_INSIGHT_ROWS );
	}

	/**
	 * Focus keyword that is not among the queries the page actually earns.
	 * A query "matches" when it contains every meaningful word of the focus
	 * keyword (connectives dropped, plural "s" folded).
	 */
	private function declared_vs_actual() {
		$rows  = array();
		$close = array();
		foreach ( $this->pages as $pid => $p ) {
			if ( empty( $p['focus'] ) || empty( $this->page_queries[ $pid ] ) ) {
				continue;
			}
			$best  = 'none';
			$match = null;
			foreach ( array_keys( $this->page_queries[ $pid ] ) as $q ) {
				$level = self::match_level( $p['focus'], (string) $q );
				if ( 'exact' === $level ) {
					$best = 'exact';
					break;
				}
				if ( 'close' === $level && 'none' === $best ) {
					$best  = 'close';
					$match = (string) $q;
				}
			}
			if ( 'exact' === $best ) {
				continue;
			}
			$row = array(
				'page'        => 'page:' . $pid,
				'title'       => $p['label'],
				'focus'       => $p['focus'],
				'top_queries' => array_map( 'strval', array_slice( array_keys( $this->page_queries[ $pid ] ), 0, 3 ) ),
				'clicks'      => $p['clicks'],
			);
			if ( 'close' === $best ) {
				$row['query'] = $match;
				$close[]      = $row;
			} else {
				$rows[] = $row;
			}
		}
		$by_clicks = static function ( $a, $b ) {
			return $b['clicks'] <=> $a['clicks'];
		};
		usort( $rows, $by_clicks );
		usort( $close, $by_clicks );
		$this->close_variants = array_slice( $close, 0, self::MAX_INSIGHT_ROWS );
		return array_slice( $rows, 0, self::MAX_INSIGHT_ROWS );
	}

	/** Spelling / city-name pairs that searchers use interchangeably. */
	const ALIASES = array(
		'bengaluru'  => 'bangalore',
		'bombay'     => 'mumbai',
		'madras'     => 'chennai',
		'calcutta'   => 'kolkata',
		'gurugram'   => 'gurgaon',
		'colour'     => 'color',
		'centre'     => 'center',
		'favourite'  => 'favorite',
		'organisation' => 'organization',
		'jewellery'  => 'jewelry',
		'optimisation' => 'optimization',
		'analyse'    => 'analyze',
		'catalogue'  => 'catalog',
	);

	/**
	 * How a focus keyword relates to one earned query:
	 * 'exact' every focus word is in the query; 'close' at least 70 % of them
	 * match once spellings are folded (alias map, or Levenshtein ≤ 2 for
	 * words of 5+ letters); 'none' otherwise.
	 */
	private static function match_level( $focus, $query ) {
		$f = self::keyword_words( $focus );
		$q = self::keyword_words( $query );
		if ( empty( $f ) ) {
			return 'none';
		}
		if ( ! array_diff_key( $f, $q ) ) {
			return 'exact';
		}
		$canon = static function ( $w ) {
			return self::ALIASES[ $w ] ?? $w;
		};
		$qc = array();
		foreach ( array_keys( $q ) as $w ) {
			$qc[ $canon( (string) $w ) ] = true;
		}
		$hits = 0;
		foreach ( array_keys( $f ) as $w ) {
			$w = $canon( (string) $w );
			if ( isset( $qc[ $w ] ) ) {
				++$hits;
				continue;
			}
			if ( strlen( $w ) >= 5 ) {
				foreach ( array_keys( $qc ) as $cand ) {
					if ( strlen( (string) $cand ) >= 5 && levenshtein( $w, (string) $cand ) <= 2 ) {
						++$hits;
						continue 2;
					}
				}
			}
		}
		return $hits / count( $f ) >= 0.7 ? 'close' : 'none';
	}

	/**
	 * Similar-title pairs with no link either way. Title words alone pair
	 * "24 hours in X" with "24 hours in Y", so a pair must also sit in the
	 * same structural cluster or share a specific term (< 20 % of the site).
	 */
	private function link_candidates( array $similar ) {
		$rows  = array();
		$seen  = array();
		$total = count( $this->pages );
		foreach ( $similar as $a => $others ) {
			foreach ( $others as $b => $s ) {
				$key = min( $a, $b ) . '-' . max( $a, $b );
				if ( isset( $seen[ $key ] ) || isset( $this->out[ $a ][ $b ] ) || isset( $this->out[ $b ][ $a ] ) ) {
					continue;
				}
				$related = ( $this->pages[ $a ]['cluster'] ?? 'x' ) === ( $this->pages[ $b ]['cluster'] ?? 'y' ) && 'c0' !== $this->pages[ $a ]['cluster'];
				if ( ! $related ) {
					foreach ( array_intersect_key( $this->page_terms[ $a ] ?? array(), $this->page_terms[ $b ] ?? array() ) as $nid => $_ ) {
						if ( $this->term_size[ $nid ] < 0.2 * $total ) {
							$related = true;
							break;
						}
					}
				}
				if ( ! $related ) {
					continue;
				}
				$seen[ $key ] = true;
				// Suggest the link from the weaker page to the stronger one.
				$from   = ( $this->pages[ $a ]['authority'] ?? 0 ) <= ( $this->pages[ $b ]['authority'] ?? 0 ) ? $a : $b;
				$to     = $from === $a ? $b : $a;
				$rows[] = array(
					'from'       => 'page:' . $from,
					'to'         => 'page:' . $to,
					'from_title' => $this->pages[ $from ]['label'],
					'to_title'   => $this->pages[ $to ]['label'],
					'anchor'     => self::anchor_for( $this->pages[ $to ] ),
					'score'      => $s,
				);
			}
		}
		usort(
			$rows,
			static function ( $x, $y ) {
				return $y['score'] <=> $x['score'];
			}
		);
		return array_slice( $rows, 0, self::MAX_INSIGHT_ROWS );
	}

	/* ------------------------------------------------------------------ */
	/* Output                                                             */
	/* ------------------------------------------------------------------ */

	private function assemble( $tier, $published, array $clusters, array $similar, array $insights ) {
		$nodes = array();
		foreach ( $this->pages as $pid => $p ) {
			$nodes[] = array(
				'id'        => 'page:' . $pid,
				'type'      => 'page',
				'label'     => $p['label'],
				'url'       => $p['url'],
				'post_type' => $p['type'],
				'post_id'   => $pid,
				'grade'     => $p['grade'],
				'score'     => $p['score'],
				'critical'  => $p['critical'],
				'author'    => $p['author'] ? 'entity:person:' . $p['author'] : null,
				'lang'      => $p['lang'],
				'noindex'   => $p['noindex'],
				'clicks'    => $p['clicks'],
				'authority' => $p['authority'] ?? 0,
				'cluster'   => $p['cluster'] ?? null,
				'inbound'   => count( $this->in[ $pid ] ?? array() ),
				'outbound'  => count( $this->out[ $pid ] ?? array() ),
				'focus'     => $p['focus'] ?? null,
				'h1'        => $p['h1'] ?? null,
				// What the page is for: focus keyword, else H1, else title.
				'target'        => $p['target'] ?? $p['label'],
				'target_source' => $p['target_source'] ?? 'title',
				'orphan'    => ! $p['front'] && ! $p['noindex'] && empty( $this->in[ $pid ] ) && ! $this->in_navigation( $pid, $p ),
			);
		}
		foreach ( $this->extra_nodes as $node ) {
			$nodes[] = $node;
		}

		$links = array();
		foreach ( $this->out as $s => $targets ) {
			foreach ( $targets as $t => $_ ) {
				$links[] = array( 'source' => 'page:' . $s, 'target' => 'page:' . $t, 'relation' => 'links_to', 'weight' => 1 );
			}
		}
		foreach ( $similar as $a => $others ) {
			foreach ( $others as $b => $s ) {
				$links[] = array( 'source' => 'page:' . $a, 'target' => 'page:' . $b, 'relation' => 'similar_to', 'weight' => $s );
			}
		}
		$links = array_merge( $links, $this->links );

		$by_relation = array();
		foreach ( $links as $l ) {
			$by_relation[ $l['relation'] ] = ( $by_relation[ $l['relation'] ] ?? 0 ) + 1;
		}
		$by_type = array();
		foreach ( $nodes as $node ) {
			$by_type[ $node['type'] ] = ( $by_type[ $node['type'] ] ?? 0 ) + 1;
		}

		foreach ( $clusters as &$c ) {
			unset( $c['members'] );
		}
		unset( $c );

		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'generated_at'   => gmdate( 'c' ),
			'tier'           => $tier,
			'truncated'      => $this->truncated,
			'method'         => $this->method,
			'published'      => $published,
			'has_gsc'        => $this->window_days > 0,
			'has_audit'      => $this->has_audit,
			'edit_url'       => admin_url( 'post.php?post=%d&action=edit' ),
			'window_days'    => $this->window_days,
			'stats'          => array(
				'nodes'       => count( $nodes ),
				'edges'       => count( $links ),
				'by_type'     => $by_type,
				'by_relation' => $by_relation,
				'clusters'    => count( $clusters ),
				'build_ms'    => (int) round( ( microtime( true ) - $this->started ) * 1000 ),
				'peak_mem'    => memory_get_peak_usage( true ),
			),
			'nodes'          => $nodes,
			'links'          => $links,
			'clusters'       => $clusters,
			'insights'       => $insights,
			'counts'         => array( 'orphans' => $this->orphan_total ),
			// Pages the link map has any outgoing row for (it fills on save until the content backfill).
			'link_coverage'  => array( 'pages_with_links' => count( $this->has_out ), 'pages' => count( $this->pages ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	/** @param float $share Part of the time budget this step may use up to. */
	private function over_budget( $share = 1.0 ) {
		if ( microtime( true ) - $this->started > $share * $this->time_budget ) {
			return true;
		}
		return $this->mem_budget > 0 && memory_get_usage() > $this->mem_budget;
	}

	/**
	 * A query that more than a fifth of the site (or 50+ pages) ranks for is
	 * brand or navigation noise, not a topic: same rule as boilerplate headings.
	 */
	private function is_boilerplate_query( $page_count ) {
		return $page_count > 50 || ( $page_count > 2 && $page_count > 0.2 * count( $this->pages ) );
	}

	/**
	 * Suggested anchor text for a link to a page: its focus keyword, else the
	 * title before any ":" / " – " / " | " subtitle.
	 */
	private static function anchor_for( array $page ) {
		if ( ! empty( $page['focus'] ) ) {
			return $page['focus'];
		}
		$parts = preg_split( '/\s*(?::|\s[–—|-]\s)\s*/u', (string) $page['label'], 2 );
		return trim( $parts[0] ) !== '' ? trim( $parts[0] ) : (string) $page['label'];
	}

	/** Word set of a keyword for matching: no connectives, plural "s" folded. */
	private static function keyword_words( $kw ) {
		static $skip = null;
		if ( null === $skip ) {
			$skip = array_flip( array( 'in', 'on', 'at', 'of', 'for', 'to', 'the', 'a', 'an', 'and', 'or', 'with', 'near', 'me', 'my', 'best', 'vs' ) );
		}
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', self::norm( $kw ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( isset( $skip[ $w ] ) ) {
				continue;
			}
			if ( strlen( $w ) > 3 && 's' === substr( $w, -1 ) && 'ss' !== substr( $w, -2 ) ) {
				$w = substr( $w, 0, -1 );
			}
			$out[ $w ] = true;
		}
		return $out;
	}

	/**
	 * Identity grams the cluster's pages share, by member count (2+),
	 * most-shared first, then the rarer gram site-wide.
	 *
	 * @param int[] $members Post ids.
	 * @return array<string,int> gram => members carrying it
	 */
	private function shared_grams( array $members ) {
		$count = array();
		foreach ( $members as $pid ) {
			foreach ( $this->identity[ $pid ] ?? array() as $t => $_ ) {
				$count[ $t ] = ( $count[ $t ] ?? 0 ) + 1;
			}
		}
		$count = array_filter(
			$count,
			static function ( $c ) {
				return $c >= 2;
			}
		);
		uksort(
			$count,
			function ( $a, $b ) use ( $count ) {
				return $count[ $b ] <=> $count[ $a ] ?: ( $this->gram_df[ $a ] <=> $this->gram_df[ $b ] ?: strcmp( (string) $a, (string) $b ) );
			}
		);
		return $count;
	}

	/**
	 * Add a text's words and adjacent word pairs to a gram map, keeping the
	 * higher weight where a gram is already there.
	 *
	 * @param array<string,float> $g     Gram map.
	 * @param string[]            $brand Brand and place names, left out (see modifiers()).
	 */
	private function add_grams( array &$g, $text, $weight, $brand ) {
		$words = self::words( self::strip_brand( $text, $brand ), $forms );
		foreach ( $words as $i => $w ) {
			for ( $len = 1; $len <= 3 && isset( $words[ $i + $len - 1 ] ); $len++ ) {
				$gram = implode( ' ', array_slice( $words, $i, $len ) );
				$this->add_gram( $g, $gram, implode( ' ', array_slice( $forms, $i, $len ) ), $weight );
				$this->head_grams[ $gram ] = true;
			}
		}
	}

	/** The text without brand and place names ("SmileCare Dental Whitefield" → ""). */
	private static function strip_brand( $text, array $brand ) {
		$text = ' ' . trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', self::norm( (string) $text ) ) ) . ' ';
		foreach ( $brand as $name ) {
			$text = str_replace( ' ' . $name . ' ', ' ', $text );
		}
		return $text;
	}

	/**
	 * Names that modify a topic rather than being one: the site and business
	 * names (about every page) and the places the business serves ("dental
	 * implants bengaluru" is about dental implants). Longest first, so
	 * "smilecare dental" goes before "smilecare".
	 *
	 * @return string[] Normalised phrases.
	 */
	private static function modifiers( $places_only = false ) {
		$brands = array( (string) get_bloginfo( 'name' ) );
		$places = array();
		$rows   = class_exists( 'Digispot_Location_Blocks' ) ? Digispot_Location_Blocks::rows() : array();
		foreach ( $rows as $loc ) {
			$brands[] = $loc['name'];
			$places   = array_merge( $places, array( $loc['city'], $loc['region'], $loc['country'] ), $loc['areas'] );
		}
		// Branch names share the brand: "SmileCare Dental Indiranagar" and
		// "SmileCare Dental Whitefield" → "smilecare dental", and what follows
		// it names the branch's place ("indiranagar"). Grouped by first word,
		// so two businesses on one site each keep their own brand.
		$family = array();
		foreach ( $rows as $loc ) {
			$w = explode( ' ', trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', self::norm( html_entity_decode( (string) $loc['name'], ENT_QUOTES, 'UTF-8' ) ) ) ) );
			$family[ $w[0] ][] = $w;
		}
		foreach ( $family as $names ) {
			if ( count( $names ) < 2 ) {
				continue;
			}
			$common = $names[0];
			foreach ( $names as $w ) {
				$common = array_slice( $common, 0, self::common_prefix( $common, $w ) );
			}
			$brands[] = implode( ' ', $common );
			foreach ( $names as $w ) {
				$places[] = implode( ' ', array_slice( $w, count( $common ) ) );
			}
		}
		$names = $places_only ? $places : array_merge( $brands, $places );
		$out   = array();
		foreach ( $names as $name ) {
			$name = trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', self::norm( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) ) ) );
			if ( strlen( $name ) >= 3 ) {
				$out[ $name ] = strlen( $name );
			}
		}
		arsort( $out );
		return array_map( 'strval', array_keys( $out ) );
	}

	/** Words two lists share from the start. */
	private static function common_prefix( array $a, array $b ) {
		$n = 0;
		while ( isset( $a[ $n ], $b[ $n ] ) && $a[ $n ] === $b[ $n ] ) {
			++$n;
		}
		return $n;
	}

	/** One gram at the higher of its weights; remembers how the page wrote it. */
	private function add_gram( array &$g, $gram, $form, $weight ) {
		$g[ $gram ] = max( $g[ $gram ] ?? 0, $weight );
		$this->forms[ $gram ][ $form ] = ( $this->forms[ $gram ][ $form ] ?? 0 ) + 1;
	}

	/** A gram as the pages most often write it ("braces", not the folded "brace"). */
	private function display( $gram ) {
		$forms = $this->forms[ $gram ] ?? array( $gram => 1 );
		arsort( $forms );
		return (string) array_key_first( $forms );
	}

	/**
	 * Meaningful words of a text, in order: lower-cased, stop words and bare
	 * numbers dropped, plural "s" folded. Any script; words of 1–2 characters
	 * only in non-Latin scripts (CJK words are short).
	 *
	 * @return string[]
	 */
	private static function words( $text, &$raw = null ) {
		static $stop = null;
		if ( null === $stop ) {
			$stop = array_flip( explode( ' ', self::STOP_WORDS ) );
		}
		$out = array();
		$raw = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', self::norm( (string) $text ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( isset( $stop[ $w ] ) || ctype_digit( $w ) ) {
				continue;
			}
			if ( strlen( $w ) < 3 && ! preg_match( '/[^\x00-\x7F]/', $w ) ) {
				continue;
			}
			$raw[] = $w;
			if ( strlen( $w ) > 3 && 's' === substr( $w, -1 ) && 'ss' !== substr( $w, -2 ) ) {
				$w = substr( $w, 0, -1 );
			}
			$out[] = $w;
		}
		return $out;
	}

	private static function title_case( $s ) {
		return function_exists( 'mb_convert_case' ) ? mb_convert_case( $s, MB_CASE_TITLE, 'UTF-8' ) : ucwords( $s );
	}

	private static function norm( $s ) {
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
		return trim( preg_replace( '/\s+/u', ' ', $s ) );
	}

	private static function query_id( $q ) {
		return 'query:' . substr( md5( $q ), 0, 12 );
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
