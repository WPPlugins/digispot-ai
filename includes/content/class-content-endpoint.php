<?php
/**
 * Content tab REST routes (namespace digispot-ai/v1). Read-only over the
 * stored content facts (Digispot_Content_Facts), plus one route that drives
 * the backfill when WP-Cron is slow.
 *
 *  GET  /content/overview    Site totals, intent mix, top phrases, insights.
 *  GET  /content/pages       Page drill-down with priority, filters, paging.
 *  GET  /content/terms       Phrases used across the site.
 *  GET  /content/page/{id}   One page's content facts.
 *  POST /content/backfill    Fill facts for already-audited pages (3 per call).
 *
 * Responses carry ids and numbers only; the SPA owns every word of copy.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/content/class-content-facts.php';

final class Digispot_Content_Endpoint {

	const NS = 'digispot-ai/v1';

	const FILTERS  = array( 'thin_traffic', 'thin', 'orphan', 'h1', 'skipped', 'mismatch', 'hard_to_read' );
	const INTENTS  = array( 'informational', 'commercial', 'transactional', 'navigational', 'unknown' );
	const ORDERBYS = array( 'priority', 'words', 'title', 'inbound', 'score' );

	/** Flesch below this reads as hard (the flesch checker's "difficult" band). */
	const HARD_TO_READ = 50;

	/** GSC page impressions per post, cached; flushed by the key changing. */
	const GSC_TRANSIENT = 'digispot_content_gsc_imp';

	public static function register_routes(): void {
		$read = array( __CLASS__, 'can_read' );

		register_rest_route(
			self::NS,
			'/content/overview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'overview' ),
				'permission_callback' => $read,
			)
		);

		register_rest_route(
			self::NS,
			'/content/pages',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'pages' ),
				'permission_callback' => $read,
				'args'                => array(
					'page'      => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
					'per_page'  => array( 'type' => 'integer', 'default' => 25, 'minimum' => 1, 'maximum' => 100 ),
					'filter'    => array( 'type' => 'string', 'enum' => array_merge( array( '' ), self::FILTERS ), 'default' => '' ),
					'intent'    => array( 'type' => 'string', 'enum' => array_merge( array( '' ), self::INTENTS ), 'default' => '' ),
					'post_type' => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_key' ),
					'search'    => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
					'term'      => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
					'n'         => array( 'type' => 'integer', 'default' => 2, 'enum' => array( 1, 2, 3 ) ),
					'orderby'   => array( 'type' => 'string', 'enum' => self::ORDERBYS, 'default' => 'priority' ),
					'order'     => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ), 'default' => 'desc' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/content/terms',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'terms' ),
				'permission_callback' => $read,
				'args'                => array(
					'n'         => array( 'type' => 'integer', 'default' => 2, 'enum' => array( 1, 2, 3 ) ),
					'limit'     => array( 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ),
					'post_type' => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_key' ),
					'search'    => array( 'type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/content/page/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'page' ),
				'permission_callback' => array( __CLASS__, 'can_read_page' ),
			)
		);

		register_rest_route(
			self::NS,
			'/content/backfill',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'backfill' ),
				'permission_callback' => $read,
			)
		);
	}

	public static function can_read(): bool {
		return Digispot_Role_Manager::rest_can_use_workspace();
	}

	/** SEO access, and the page itself: public, or one the user can edit. */
	public static function can_read_page( WP_REST_Request $request ): bool {
		if ( ! self::can_read() ) {
			return false;
		}
		$post = get_post( (int) $request['id'] );
		if ( ! $post ) {
			return true; // Answered as ready:false, no existence split for SEO users.
		}
		return 'publish' === $post->post_status && is_post_type_viewable( $post->post_type )
			? true
			: current_user_can( 'edit_post', $post->ID );
	}

	private static function module_on(): bool {
		return function_exists( 'digispot_module_enabled' ) && digispot_module_enabled( 'seo_analysis' );
	}

	private static function tables_ready(): bool {
		return Digispot_Database_Helper::table_exists( Digispot_Content_Facts::facts_table() )
			&& Digispot_Database_Helper::table_exists( Digispot_Content_Facts::terms_table() );
	}

	// ---- GET /content/overview ---------------------------------------------

	public static function overview() {
		global $wpdb;

		if ( ! self::module_on() ) {
			return rest_ensure_response( array( 'state' => 'module_off' ) );
		}

		$facts = Digispot_Content_Facts::facts_table();
		$terms = Digispot_Content_Facts::terms_table();

		$analyzed = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}digispot_seo_analysis a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id AND p.post_status = 'publish'"
		);
		$last     = $wpdb->get_var( "SELECT MAX(last_analyzed) FROM {$wpdb->prefix}digispot_seo_analysis" );
		$coverage = ( new Digispot_Link_Counter() )->map_coverage();

		$base = array(
			'analyzed'      => $analyzed,
			'published'     => $coverage['published'],
			'with_facts'    => 0,
			'last_audit_at' => $last ? mysql_to_rfc3339( $last ) : null,
		);

		if ( ! self::tables_ready() ) {
			return rest_ensure_response( array( 'state' => $analyzed > 0 ? 'building' : 'no_audit' ) + $base + self::empty_overview( $coverage ) );
		}

		$pending = Digispot_Content_Facts::pending_count();
		$state   = 0 === $analyzed ? 'no_audit' : ( $pending > 0 ? 'building' : 'ready' );
		$thin    = (int) Digispot_Content_Facts::thin_threshold();

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $facts is the plugin's prefixed table name.
		$totals = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS pages, COALESCE(SUM(f.word_count),0) AS words, COALESCE(SUM(f.is_thin),0) AS thin,
					COALESCE(SUM(f.h1_count = 0),0) AS no_h1, COALESCE(SUM(f.h1_count > 1),0) AS multi_h1,
					COALESCE(SUM(f.skipped_levels > 0),0) AS skipped,
					COALESCE(SUM(f.heading_count <= f.h1_count AND f.word_count >= %d),0) AS no_subheadings,
					COALESCE(SUM(f.flesch_score IS NOT NULL AND f.flesch_score < %d),0) AS hard_to_read,
					COALESCE(SUM(f.intent_mismatch),0) AS mismatch,
					COALESCE(SUM(f.is_thin = 0 AND f.h1_count = 1 AND f.skipped_levels = 0 AND f.intent_mismatch = 0
						AND NOT (f.heading_count <= f.h1_count AND f.word_count >= %d)
						AND (f.flesch_score IS NULL OR f.flesch_score >= %d)),0) AS healthy,
					COALESCE(SUM(f.word_count < 300),0) AS len_0,
					COALESCE(SUM(f.word_count >= 300 AND f.word_count < 600),0) AS len_300,
					COALESCE(SUM(f.word_count >= 600 AND f.word_count < 1000),0) AS len_600,
					COALESCE(SUM(f.word_count >= 1000 AND f.word_count < 2000),0) AS len_1000,
					COALESCE(SUM(f.word_count >= 2000),0) AS len_2000
				 FROM {$facts} f INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_status = 'publish'",
				$thin,
				self::HARD_TO_READ,
				$thin,
				self::HARD_TO_READ
			),
			ARRAY_A
		);
		$totals = array_map( 'intval', (array) $totals );
		$pages  = $totals['pages'] ?? 0;

		$median = 0;
		if ( $pages > 0 ) {
			$median = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT f.word_count FROM {$facts} f INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_status = 'publish'
					 ORDER BY f.word_count LIMIT 1 OFFSET %d",
					(int) floor( ( $pages - 1 ) / 2 )
				)
			);
		}

		$by_type = array();
		foreach ( (array) $wpdb->get_results( "SELECT f.post_type, COUNT(*) AS c FROM {$facts} f INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_status = 'publish' GROUP BY f.post_type", ARRAY_A ) as $row ) {
			$by_type[ $row['post_type'] ] = (int) $row['c'];
		}

		$intent = array_fill_keys( self::INTENTS, 0 );
		foreach ( (array) $wpdb->get_results( "SELECT f.intent, COUNT(*) AS c FROM {$facts} f INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_status = 'publish' GROUP BY f.intent", ARRAY_A ) as $row ) {
			$key            = isset( $intent[ $row['intent'] ] ) ? $row['intent'] : 'unknown';
			$intent[ $key ] += (int) $row['c'];
		}

		$top_terms = array();
		foreach ( array( 1, 2, 3 ) as $n ) {
			$top_terms[ (string) $n ] = self::term_rows( $n, 5, '', '' );
		}

		$orphans = $coverage['ready']
			? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$facts} f INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_status = 'publish' LEFT JOIN (" . self::inbound_sql() . ') e ON e.target_post_id = f.post_id WHERE ' . self::orphan_sql() ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from safe parts.
			: null;

		$gsc          = self::gsc_post_ids();
		$thin_traffic = 0;
		if ( null !== $gsc && $gsc ) {
			$thin_traffic = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$facts} f INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_status = 'publish' WHERE f.is_thin = 1 AND f.post_id IN (" . implode( ',', $gsc ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer list.
		}

		$overlap = count( self::overlapping_terms( array( 2, 3 ), null ) );

		$insights = array();
		$push     = function ( $id, $severity, $count, $filter ) use ( &$insights ) {
			if ( $count > 0 ) {
				$insights[] = array( 'id' => $id, 'severity' => $severity, 'count' => (int) $count, 'filter' => $filter );
			}
		};
		if ( null !== $gsc ) {
			$push( 'thin_traffic', 'high', $thin_traffic, 'thin_traffic' );
		}
		$push( 'thin', 'medium', $totals['thin'] ?? 0, 'thin' );
		if ( null !== $orphans ) {
			$push( 'orphan', 'medium', $orphans, 'orphan' );
		}
		$push( 'h1', 'medium', ( $totals['no_h1'] ?? 0 ) + ( $totals['multi_h1'] ?? 0 ), 'h1' );
		$push( 'skipped', 'low', $totals['skipped'] ?? 0, 'skipped' );
		$push( 'mismatch', 'medium', $totals['mismatch'] ?? 0, 'mismatch' );
		$push( 'hard_to_read', 'low', $totals['hard_to_read'] ?? 0, 'hard_to_read' );
		$push( 'overlap', 'low', $overlap, '' );

		$base['with_facts'] = $pages;

		return rest_ensure_response(
			array( 'state' => $state ) + $base + array(
				'remaining' => $pending,
				'totals'    => array(
					'pages'          => $pages,
					'by_type'        => (object) $by_type,
					'words'          => $totals['words'] ?? 0,
					'median_words'   => $median,
					'thin'           => $totals['thin'] ?? 0,
					'thin_threshold' => $thin,
					'no_h1'          => $totals['no_h1'] ?? 0,
					'multi_h1'       => $totals['multi_h1'] ?? 0,
					'skipped'        => $totals['skipped'] ?? 0,
					'no_subheadings' => $totals['no_subheadings'] ?? 0,
					'hard_to_read'   => $totals['hard_to_read'] ?? 0,
					'mismatch'       => $totals['mismatch'] ?? 0,
					'healthy'        => $totals['healthy'] ?? 0,
				),
				'length'    => array(
					array( 'min' => 0, 'count' => $totals['len_0'] ?? 0 ),
					array( 'min' => 300, 'count' => $totals['len_300'] ?? 0 ),
					array( 'min' => 600, 'count' => $totals['len_600'] ?? 0 ),
					array( 'min' => 1000, 'count' => $totals['len_1000'] ?? 0 ),
					array( 'min' => 2000, 'count' => $totals['len_2000'] ?? 0 ),
				),
				'types'     => self::type_rows( $by_type ),
				'intent'    => $intent,
				'links'     => array(
					'ready'     => $coverage['ready'],
					'orphans'   => $orphans,
					'scanned'   => $coverage['scanned'],
					'published' => $coverage['published'],
				),
				'gsc'       => null !== $gsc,
				'top_terms' => $top_terms,
				'insights'  => $insights,
			)
		);
	}

	/** Post types with their plural label, largest first. */
	private static function type_rows( array $by_type ): array {
		arsort( $by_type );
		$out = array();
		foreach ( $by_type as $type => $count ) {
			$obj   = get_post_type_object( $type );
			$out[] = array(
				'type'  => (string) $type,
				'label' => $obj ? (string) $obj->labels->name : (string) $type,
				'count' => (int) $count,
			);
		}
		return $out;
	}

	private static function empty_overview( array $coverage ): array {
		return array(
			'remaining' => 0,
			'totals'    => array(
				'pages'          => 0,
				'by_type'        => (object) array(),
				'words'          => 0,
				'median_words'   => 0,
				'thin'           => 0,
				'thin_threshold' => (int) Digispot_Content_Facts::thin_threshold(),
				'no_h1'          => 0,
				'multi_h1'       => 0,
				'skipped'        => 0,
				'no_subheadings' => 0,
				'hard_to_read'   => 0,
				'mismatch'       => 0,
			),
			'intent'    => array_fill_keys( self::INTENTS, 0 ),
			'links'     => array( 'ready' => $coverage['ready'], 'orphans' => null, 'scanned' => $coverage['scanned'], 'published' => $coverage['published'] ),
			'gsc'       => false,
			'top_terms' => array( '1' => array(), '2' => array(), '3' => array() ),
			'insights'  => array(),
		);
	}

	// ---- GET /content/pages ------------------------------------------------

	public static function pages( WP_REST_Request $request ) {
		global $wpdb;

		$page     = max( 1, (int) $request['page'] );
		$per_page = min( 100, max( 1, (int) $request['per_page'] ) );
		$empty    = array( 'items' => array(), 'total' => 0, 'page' => $page, 'per_page' => $per_page, 'pages' => 0 );

		if ( ! self::module_on() ) {
			return rest_ensure_response( array( 'state' => 'module_off' ) + $empty );
		}
		if ( ! self::tables_ready() ) {
			return rest_ensure_response( array( 'state' => 'no_audit' ) + $empty );
		}

		$analyzed = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}digispot_seo_analysis a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id AND p.post_status = 'publish'"
		);
		$pending = Digispot_Content_Facts::pending_count();
		$state   = 0 === $analyzed ? 'no_audit' : ( $pending > 0 ? 'building' : 'ready' );

		$facts    = Digispot_Content_Facts::facts_table();
		$coverage = ( new Digispot_Link_Counter() )->map_coverage();
		$gsc      = self::gsc_post_ids();

		$orphan_expr  = $coverage['ready'] ? '(' . self::orphan_sql() . ')' : '0';
		$traffic_expr = $gsc ? '(f.is_thin = 1 AND f.post_id IN (' . implode( ',', $gsc ) . '))' : '0';
		$warn_expr    = "(COALESCE(a.warning_issues,0) > 0 OR f.is_thin = 1 OR f.h1_count <> 1 OR f.skipped_levels > 0 OR f.intent_mismatch = 1 OR {$orphan_expr})";
		$prio_expr    = "CASE WHEN COALESCE(a.critical_issues,0) > 0 OR {$traffic_expr} THEN 3 WHEN {$warn_expr} THEN 2 ELSE 1 END";

		$where = array( '1=1' );
		$args  = array();
		switch ( (string) $request['filter'] ) {
			case 'thin_traffic':
				$where[] = $traffic_expr;
				break;
			case 'thin':
				$where[] = 'f.is_thin = 1';
				break;
			case 'orphan':
				$where[] = $orphan_expr;
				break;
			case 'h1':
				$where[] = 'f.h1_count <> 1';
				break;
			case 'skipped':
				$where[] = 'f.skipped_levels > 0';
				break;
			case 'mismatch':
				$where[] = 'f.intent_mismatch = 1';
				break;
			case 'hard_to_read':
				$where[] = 'f.flesch_score IS NOT NULL AND f.flesch_score < ' . self::HARD_TO_READ;
				break;
		}
		if ( '' !== (string) $request['intent'] ) {
			$where[] = 'f.intent = %s';
			$args[]  = (string) $request['intent'];
		}
		if ( '' !== (string) $request['post_type'] ) {
			$where[] = 'f.post_type = %s';
			$args[]  = (string) $request['post_type'];
		}
		if ( '' !== trim( (string) $request['search'] ) ) {
			$where[] = 'p.post_title LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( trim( (string) $request['search'] ) ) . '%';
		}
		if ( '' !== trim( (string) $request['term'] ) ) {
			$where[] = 'EXISTS (SELECT 1 FROM ' . Digispot_Content_Facts::terms_table() . ' t WHERE t.post_id = f.post_id AND t.n = %d AND t.term = %s)';
			$args[]  = (int) $request['n'];
			$args[]  = strtolower( trim( (string) $request['term'] ) );
		}

		$dir = 'asc' === $request['order'] ? 'ASC' : 'DESC';
		switch ( (string) $request['orderby'] ) {
			case 'words':
				$order = "f.word_count {$dir}, f.post_id ASC";
				break;
			case 'title':
				$order = "p.post_title {$dir}, f.post_id ASC";
				break;
			case 'inbound':
				$order = "COALESCE(e.inbound,0) {$dir}, f.post_id ASC";
				break;
			case 'score':
				$order = "COALESCE(a.overall_score,0) {$dir}, f.post_id ASC";
				break;
			default:
				$order = "priority {$dir}, COALESCE(a.critical_issues,0) {$dir}, COALESCE(a.warning_issues,0) {$dir}, f.word_count ASC, f.post_id ASC";
		}

		$from = "FROM {$facts} f
			INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_status = 'publish'
			LEFT JOIN {$wpdb->prefix}digispot_seo_analysis a ON a.post_id = f.post_id
			LEFT JOIN (" . self::inbound_sql() . ') e ON e.target_post_id = f.post_id
			WHERE ' . implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) {$from}";
		$total     = (int) $wpdb->get_var( $args ? $wpdb->prepare( $count_sql, $args ) : $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders + safe parts.

		$select = "SELECT f.post_id, p.post_title, f.post_type, f.word_count, f.is_thin, f.h1_count, f.heading_count,
				f.skipped_levels, f.intent, f.intent_confidence, f.keyword_intent, f.intent_mismatch, f.flesch_score, f.internal_links_out,
				e.inbound, {$orphan_expr} AS is_orphan, {$traffic_expr} AS thin_traffic, {$prio_expr} AS priority,
				a.critical_issues, a.warning_issues, a.overall_score, a.grade, a.last_analyzed
			{$from} ORDER BY {$order} LIMIT %d OFFSET %d";
		$rows   = $wpdb->get_results( $wpdb->prepare( $select, array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders + safe parts.

		$top = self::top_terms_for( wp_list_pluck( (array) $rows, 'post_id' ) );

		$items = array();
		foreach ( (array) $rows as $row ) {
			$id      = (int) $row['post_id'];
			$reasons = array();
			if ( (int) $row['critical_issues'] > 0 ) {
				$reasons[] = 'critical';
			}
			if ( (int) $row['thin_traffic'] ) {
				$reasons[] = 'thin_traffic';
			} elseif ( (int) $row['is_thin'] ) {
				$reasons[] = 'thin';
			}
			if ( (int) $row['warning_issues'] > 0 ) {
				$reasons[] = 'warning';
			}
			if ( 1 !== (int) $row['h1_count'] ) {
				$reasons[] = 'h1';
			}
			if ( (int) $row['skipped_levels'] > 0 ) {
				$reasons[] = 'skipped';
			}
			if ( (int) $row['intent_mismatch'] ) {
				$reasons[] = 'mismatch';
			}
			if ( (int) $row['is_orphan'] ) {
				$reasons[] = 'orphan';
			}

			$prio    = (int) $row['priority'];
			$items[] = array(
				'post_id'           => $id,
				'title'             => wp_specialchars_decode( (string) $row['post_title'], ENT_QUOTES ),
				'post_type'         => $row['post_type'],
				'url'               => (string) get_permalink( $id ),
				'word_count'        => (int) $row['word_count'],
				'is_thin'           => (bool) $row['is_thin'],
				'h1_count'          => (int) $row['h1_count'],
				'heading_count'     => (int) $row['heading_count'],
				'skipped_levels'    => (int) $row['skipped_levels'],
				'intent'            => $row['intent'],
				'intent_confidence' => $row['intent_confidence'],
				'keyword_intent'    => $row['keyword_intent'],
				'intent_mismatch'   => (bool) $row['intent_mismatch'],
				'flesch'            => null === $row['flesch_score'] ? null : (float) $row['flesch_score'],
				'top_term'          => $top[ $id ] ?? null,
				'inbound'           => $coverage['ready'] ? (int) $row['inbound'] : null,
				'outbound'          => null === $row['internal_links_out'] ? null : (int) $row['internal_links_out'],
				'is_orphan'         => (bool) $row['is_orphan'],
				'issues'            => array(
					'critical' => (int) $row['critical_issues'],
					'warning'  => (int) $row['warning_issues'],
				),
				'overall_score'     => null === $row['overall_score'] ? null : (int) $row['overall_score'],
				'grade'             => $row['grade'],
				'priority'          => 3 === $prio ? 'high' : ( 2 === $prio ? 'medium' : 'low' ),
				'priority_reasons'  => $reasons,
				'last_analyzed'     => $row['last_analyzed'] ? mysql_to_rfc3339( $row['last_analyzed'] ) : null,
			);
		}

		return rest_ensure_response(
			array(
				'state'    => $state,
				'items'    => $items,
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per_page,
				'pages'    => (int) ceil( $total / $per_page ),
				'links'    => array( 'ready' => $coverage['ready'] ),
				'gsc'      => null !== $gsc,
			)
		);
	}

	/**
	 * Each post's lead phrase: its top 3-word phrase, else its top 2-word one.
	 *
	 * @param array $ids Post ids.
	 * @return array<int,string>
	 */
	private static function top_terms_for( array $ids ): array {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$rows = $wpdb->get_results(
			'SELECT post_id, n, term FROM ' . Digispot_Content_Facts::terms_table() . ' WHERE rank_in_page = 1 AND n IN (2,3) AND post_id IN (' . implode( ',', $ids ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer list.
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['post_id'];
			if ( ! isset( $out[ $id ] ) || 3 === (int) $row['n'] ) {
				$out[ $id ] = $row['term'];
			}
		}
		return $out;
	}

	// ---- GET /content/terms ------------------------------------------------

	public static function terms( WP_REST_Request $request ) {
		$n = (int) $request['n'];
		if ( ! self::module_on() ) {
			return rest_ensure_response( array( 'state' => 'module_off', 'n' => $n, 'items' => array() ) );
		}
		if ( ! self::tables_ready() ) {
			return rest_ensure_response( array( 'n' => $n, 'items' => array() ) );
		}

		$rows    = self::term_rows( $n, (int) $request['limit'], (string) $request['post_type'], (string) $request['search'] );
		$overlap = self::overlapping_terms( array( $n ), wp_list_pluck( $rows, 'term' ) );
		foreach ( $rows as &$row ) {
			$row['overlap'] = isset( $overlap[ $n . '|' . $row['term'] ] );
		}
		unset( $row );

		return rest_ensure_response( array( 'n' => $n, 'items' => $rows ) );
	}

	/**
	 * Phrases across published pages, most pages first.
	 *
	 * @return array<int,array{term:string,frequency:int,pages:int}>
	 */
	private static function term_rows( int $n, int $limit, string $post_type, string $search ): array {
		global $wpdb;

		$where = array( 't.n = %d' );
		$args  = array( $n );
		if ( '' !== $post_type ) {
			$where[] = 'f.post_type = %s';
			$args[]  = $post_type;
		}
		if ( '' !== trim( $search ) ) {
			$where[] = 't.term LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( strtolower( trim( $search ) ) ) . '%';
		}
		$args[] = max( 1, min( 200, $limit ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin tables; $where holds placeholders only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.term, SUM(t.frequency) AS frequency, COUNT(DISTINCT t.post_id) AS pages
				 FROM ' . Digispot_Content_Facts::terms_table() . ' t
				 INNER JOIN ' . Digispot_Content_Facts::facts_table() . " f ON f.post_id = t.post_id
				 INNER JOIN {$wpdb->posts} p ON p.ID = t.post_id AND p.post_status = 'publish'
				 WHERE " . implode( ' AND ', $where ) . '
				 GROUP BY t.term ORDER BY pages DESC, frequency DESC, t.term ASC LIMIT %d',
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'term'      => (string) $row['term'],
				'frequency' => (int) $row['frequency'],
				'pages'     => (int) $row['pages'],
			);
		}
		return $out;
	}

	/**
	 * Phrases that lead (rank ≤ 3) on 2+ pages whose intents collide — pages
	 * likely competing for the same search.
	 *
	 * @param int[]         $ns    Phrase lengths.
	 * @param string[]|null $only  Limit to these terms (null = all).
	 * @return array<string,true> Keys "n|term".
	 */
	private static function overlapping_terms( array $ns, $only ): array {
		global $wpdb;

		if ( is_array( $only ) && ! $only ) {
			return array();
		}
		$ns    = array_map( 'intval', $ns );
		$where = 't.rank_in_page <= 3 AND t.n IN (' . implode( ',', $ns ) . ')';
		$args  = array();
		if ( is_array( $only ) ) {
			$where .= ' AND t.term IN (' . implode( ',', array_fill( 0, count( $only ), '%s' ) ) . ')';
			$args   = array_values( $only );
		}
		$sql = 'SELECT t.n, t.term, GROUP_CONCAT(f.intent) AS intents
			FROM ' . Digispot_Content_Facts::terms_table() . ' t
			INNER JOIN ' . Digispot_Content_Facts::facts_table() . " f ON f.post_id = t.post_id
			INNER JOIN {$wpdb->posts} p ON p.ID = t.post_id AND p.post_status = 'publish'
			WHERE {$where}
			GROUP BY t.n, t.term HAVING COUNT(*) >= 2";
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders + safe parts.

		$out = array();
		foreach ( (array) $rows as $row ) {
			$intents = explode( ',', (string) $row['intents'] );
			$count   = count( $intents );
			for ( $i = 0; $i < $count && ! isset( $out[ $row['n'] . '|' . $row['term'] ] ); $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					if ( Digispot_Content_Intent::collide( $intents[ $i ], $intents[ $j ] ) ) {
						$out[ $row['n'] . '|' . $row['term'] ] = true;
						break;
					}
				}
			}
		}
		return $out;
	}

	// ---- GET /content/page/{id} --------------------------------------------

	public static function page( WP_REST_Request $request ) {
		global $wpdb;

		$id = (int) $request['id'];
		if ( ! self::module_on() ) {
			return rest_ensure_response( array( 'state' => 'module_off', 'post_id' => $id, 'ready' => false ) );
		}
		if ( ! self::tables_ready() || ! get_post( $id ) ) {
			return rest_ensure_response( array( 'post_id' => $id, 'ready' => false ) );
		}

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Digispot_Content_Facts::facts_table() . ' WHERE post_id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name.
		if ( ! $row ) {
			return rest_ensure_response( array( 'post_id' => $id, 'ready' => false ) );
		}

		$outline = json_decode( (string) $row['outline'], true );
		$outline = is_array( $outline ) ? $outline : array();
		$prev    = 0;
		foreach ( $outline as &$h ) {
			$level     = (int) ( $h['l'] ?? 0 );
			$h         = array(
				'l'    => $level,
				't'    => (string) ( $h['t'] ?? '' ),
				'skip' => $prev > 0 && $level > $prev + 1,
			);
			$prev      = $level;
		}
		unset( $h );

		$signals = json_decode( (string) $row['signals'], true );

		$terms = array( '1' => array(), '2' => array(), '3' => array() );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT n, term, frequency FROM ' . Digispot_Content_Facts::terms_table() . ' WHERE post_id = %d ORDER BY n, rank_in_page', $id ), ARRAY_A ) as $t ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name.
			$terms[ (string) (int) $t['n'] ][] = array( 'term' => $t['term'], 'frequency' => (int) $t['frequency'] );
		}

		$inbound = null;
		$edges   = $wpdb->prefix . 'digispot_link_edges';
		if ( Digispot_Database_Helper::table_exists( $edges ) ) {
			$inbound = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$edges} WHERE target_post_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
		}

		$words = (int) $row['word_count'];

		return rest_ensure_response(
			array(
				'post_id'         => $id,
				'ready'           => true,
				'computed_at'     => mysql_to_rfc3339( $row['computed_at'] ),
				'word_count'      => $words,
				'reading_minutes' => max( 1, (int) ceil( $words / 200 ) ),
				'is_thin'         => (bool) $row['is_thin'],
				'thin_threshold'  => (int) Digispot_Content_Facts::thin_threshold(),
				'page_role'       => $row['page_role'],
				'headings'        => array(
					'h1_count'       => (int) $row['h1_count'],
					'total'          => (int) $row['heading_count'],
					'skipped_levels' => (int) $row['skipped_levels'],
					'empty'          => (int) $row['empty_headings'],
				),
				'outline'         => $outline,
				'intent'          => array(
					'primary'    => $row['intent'],
					'secondary'  => $row['intent_secondary'],
					'confidence' => $row['intent_confidence'],
					'signals'    => is_array( $signals ) ? $signals : array(),
				),
				'keyword'         => array(
					'text'   => (string) get_post_meta( $id, '_digispot_focus_keyword', true ),
					'intent' => $row['keyword_intent'],
				),
				'intent_mismatch' => (bool) $row['intent_mismatch'],
				'terms'           => $terms,
				'links'           => array(
					'outbound_internal' => null === $row['internal_links_out'] ? null : (int) $row['internal_links_out'],
					'inbound'           => $inbound,
				),
				'flesch'          => null === $row['flesch_score'] ? null : (float) $row['flesch_score'],
			)
		);
	}

	// ---- POST /content/backfill --------------------------------------------

	public static function backfill() {
		if ( ! self::module_on() ) {
			return rest_ensure_response( array( 'state' => 'module_off', 'processed' => 0, 'remaining' => 0 ) );
		}
		if ( ! self::tables_ready() ) {
			Digispot_SEO_Database_Installer::ensure_schema();
			if ( ! self::tables_ready() ) {
				return rest_ensure_response( array( 'processed' => 0, 'remaining' => 0 ) );
			}
		}
		return rest_ensure_response( Digispot_Content_Facts::backfill_batch( 3 ) );
	}

	// ---- Shared SQL --------------------------------------------------------

	/** Derived table: inbound internal links per target post. */
	private static function inbound_sql(): string {
		global $wpdb;
		return "SELECT target_post_id, COUNT(*) AS inbound FROM {$wpdb->prefix}digispot_link_edges GROUP BY target_post_id";
	}

	/**
	 * A page nothing links to: no inbound edge, not the front page, not in
	 * site navigation (Digispot_Link_Counter::nav_targets()), and not noindex (a hidden page isn't meant to be found).
	 * Expects aliases f (facts) and e (inbound_sql()).
	 */
	private static function orphan_sql(): string {
		global $wpdb;
		$nav = Digispot_Link_Counter::nav_targets();
		$sql = "e.inbound IS NULL AND f.page_role <> 'front'";
		if ( $nav['ids'] ) {
			$sql .= ' AND f.post_id NOT IN (' . implode( ',', array_map( 'intval', $nav['ids'] ) ) . ')';
		}
		if ( $nav['all_pages'] ) {
			$sql .= " AND f.post_type <> 'page'";
		}
		return $sql . "
			AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} rm WHERE rm.post_id = f.post_id AND rm.meta_key = '_digispot_meta_robots' AND (LOCATE('noindex', rm.meta_value) > 0 OR LOCATE('none', rm.meta_value) > 0))";
	}

	/**
	 * Posts with Search Console impressions in the last 30 days, or null when
	 * there is no Search Console data at all (the insight is then hidden).
	 *
	 * @return int[]|null
	 */
	private static function gsc_post_ids() {
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_gsc_daily';
		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return null;
		}
		$through = $wpdb->get_var( "SELECT MAX(metric_date) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
		if ( ! $through ) {
			return null;
		}

		$cached = get_transient( self::GSC_TRANSIENT );
		if ( is_array( $cached ) && ( $cached['key'] ?? '' ) === $through && is_array( $cached['ids'] ?? null ) ) {
			return $cached['ids'];
		}

		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/google-services/queries/class-gsc-daily-query.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/google-services/queries/class-gsc-query-helper.php';

		$pages = ( new Digispot_GSC_Daily_Query() )->pages_between( gmdate( 'Y-m-d', strtotime( '-30 days' ) ), gmdate( 'Y-m-d' ), 1000 );
		$ids   = array();
		foreach ( $pages as $key => $totals ) {
			if ( $totals['impressions'] <= 0 ) {
				continue;
			}
			$resolved = Digispot_GSC_Query_Helper::resolve_slug_key( (string) $key );
			if ( ! empty( $resolved['post_id'] ) ) {
				$ids[ (int) $resolved['post_id'] ] = true;
			}
		}
		$ids = array_keys( $ids );

		set_transient( self::GSC_TRANSIENT, array( 'key' => $through, 'ids' => $ids ), 6 * HOUR_IN_SECONDS );
		return $ids;
	}
}
