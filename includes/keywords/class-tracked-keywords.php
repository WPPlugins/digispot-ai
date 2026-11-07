<?php
/**
 * Tracked keywords: a short list the owner chose to watch, with position,
 * clicks and impressions from their own Search Console data.
 *
 * Storage (created by Digispot_Google_Services_Database, DB 3.2.0):
 *   digispot_tracked_keywords       one row per keyword (normalised, unique hash)
 *   digispot_tracked_keyword_daily  per keyword per day, all devices summed
 *
 * The query grain (digispot_gsc_query_daily) is pruned at 60 days, so rollup()
 * copies only the tracked keywords into their own daily table after every
 * Search Console sync; that table keeps 400 days. Every read here uses the
 * rollup table only.
 *
 * Average position is impression-weighted: SUM(position_sum) / SUM(impressions).
 * Both periods end on the newest day held, because Search Console runs a few
 * days behind and "the last N days from today" would compare a short period
 * with a full one.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/keywords
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Tracked_Keywords {

	/** Performance limit (not a quota): the list and rollup stay one cheap query. */
	const CAP = 500;

	/** |delta| below this is "steady". */
	const STEADY_DELTA = 0.5;

	/** Days in the history line. */
	const SERIES_DAYS = 28;

	/** Position used for a missing side when ranking winners and losers. */
	const UNRANKED_POSITION = 100;

	/** `starter` = picked from the site's own topics while the list was empty (Auto-suggested). */
	const SOURCES = array( 'manual', 'focus', 'suggested', 'starter' );

	const STATES = array( 'up', 'down', 'steady', 'new', 'lost', 'not_ranking' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_tracked_keywords';
	}

	public static function daily_table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_tracked_keyword_daily';
	}

	/** Both tables exist (the Google services module creates them). */
	public static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			$ready = Digispot_Database_Helper::table_exists( self::table() )
				&& Digispot_Database_Helper::table_exists( self::daily_table() );
		}
		return $ready;
	}

	/**
	 * Lowercase, single spaces, trimmed, at most 191 characters. Search Console
	 * reports queries in lowercase, so this is also the join key.
	 */
	public static function normalize( $keyword ) {
		$keyword = sanitize_text_field( (string) $keyword );
		$keyword = function_exists( 'mb_strtolower' ) ? mb_strtolower( $keyword, 'UTF-8' ) : strtolower( $keyword );
		$keyword = trim( (string) preg_replace( '/\s+/u', ' ', $keyword ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $keyword, 0, 191, 'UTF-8' ) : substr( $keyword, 0, 191 );
	}

	/** How many keywords are tracked. */
	public static function count() {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table, no input.
	}

	/**
	 * Track keywords. Duplicates (any case or spacing) are stored once; the
	 * daily table is backfilled from whatever the query grain still holds.
	 *
	 * @param string[] $keywords Raw keywords.
	 * @param string   $source   manual|focus|suggested|starter.
	 * @param int      $post_id  Page the owner wants to rank (optional).
	 * @return array{added:int[],existing:int[],invalid:int,over_cap:int}|WP_Error
	 */
	public static function add( array $keywords, $source = 'manual', $post_id = 0 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return new WP_Error( 'digispot_tracked_unavailable', __( 'Keyword tracking needs the Google services module. Turn it on under Settings → Modules.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		$source  = in_array( $source, self::SOURCES, true ) ? $source : 'manual';
		$post_id = max( 0, (int) $post_id );
		$post_id = $post_id && get_post( $post_id ) ? $post_id : 0;

		$wanted  = array();
		$invalid = 0;
		foreach ( $keywords as $raw ) {
			$keyword = self::normalize( $raw );
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $keyword ) : strlen( $keyword ) ) < 2 ) {
				$invalid++;
				continue;
			}
			$wanted[ md5( $keyword ) ] = $keyword;
		}
		$out = array(
			'added'    => array(),
			'existing' => array(),
			'invalid'  => $invalid,
			'over_cap' => 0,
		);
		if ( empty( $wanted ) ) {
			return $out;
		}

		$hashes       = array_keys( $wanted );
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$table        = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table; values prepared.
		$known = $wpdb->get_results( $wpdb->prepare( "SELECT id, keyword_hash FROM {$table} WHERE keyword_hash IN ($placeholders)", $hashes ), ARRAY_A );
		foreach ( (array) $known as $row ) {
			$out['existing'][] = (int) $row['id'];
			unset( $wanted[ $row['keyword_hash'] ] );
		}

		$room = max( 0, self::CAP - self::count() );
		if ( count( $wanted ) > $room ) {
			$out['over_cap'] = count( $wanted ) - $room;
			$wanted          = array_slice( $wanted, 0, $room, true );
		}

		$now  = current_time( 'mysql', true );
		$user = get_current_user_id();
		foreach ( $wanted as $hash => $keyword ) {
			$data = array(
				'keyword'      => $keyword,
				'keyword_hash' => $hash,
				'source'       => $source,
				'created_by'   => $user,
				'created_at'   => $now,
			);
			$format = array( '%s', '%s', '%s', '%d', '%s' );
			if ( $post_id ) {
				$data['post_id'] = $post_id;
				$format[]        = '%d';
			}
			$ok = $wpdb->insert( $table, $data, $format );
			if ( $ok ) {
				$out['added'][] = (int) $wpdb->insert_id;
			} else {
				// Lost a race with a parallel add: the row is there, count it as existing.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
				$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE keyword_hash = %s", $hash ) );
				if ( $id ) {
					$out['existing'][] = $id;
				}
			}
		}

		if ( $out['added'] ) {
			self::rollup( '', $out['added'] );
		}
		return $out;
	}

	/**
	 * Track every distinct primary focus keyword on published content, linked
	 * to the page that uses it.
	 *
	 * @return array|WP_Error Same shape as add().
	 */
	public static function add_focus_keywords() {
		global $wpdb;
		$types        = array_values( (array) apply_filters( 'digispot_seo_supported_post_types', array( 'post', 'page' ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_digispot_focus_keyword' AND pm.meta_value <> ''
				   AND p.post_status = 'publish' AND p.post_type IN ($placeholders)
				 ORDER BY p.post_date DESC
				 LIMIT 2000",
				$types
			),
			ARRAY_A
		);

		// One post per keyword (the newest page using it); add() per post keeps the link.
		$by_post = array();
		$seen    = array();
		foreach ( (array) $rows as $row ) {
			$keyword = self::normalize( $row['meta_value'] );
			if ( '' === $keyword || isset( $seen[ $keyword ] ) ) {
				continue;
			}
			$seen[ $keyword ]                      = true;
			$by_post[ (int) $row['post_id'] ][] = $keyword;
		}

		$total = array(
			'added'    => array(),
			'existing' => array(),
			'invalid'  => 0,
			'over_cap' => 0,
		);
		foreach ( $by_post as $post_id => $keywords ) {
			$res = self::add( $keywords, 'focus', $post_id );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$total['added']    = array_merge( $total['added'], $res['added'] );
			$total['existing'] = array_merge( $total['existing'], $res['existing'] );
			$total['invalid'] += $res['invalid'];
			$total['over_cap'] += $res['over_cap'];
		}
		return $total;
	}

	/** Stop tracking one keyword and drop its history. */
	public static function remove( $id ) {
		global $wpdb;
		$id = (int) $id;
		if ( ! self::ready() || $id <= 0 ) {
			return false;
		}
		$deleted = $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
		$wpdb->delete( self::daily_table(), array( 'keyword_id' => $id ), array( '%d' ) );
		if ( $deleted ) {
			/**
			 * A tracked keyword was removed (add-ons drop what they keep for it).
			 *
			 * @param int $id Tracked keyword id.
			 */
			do_action( 'digispot_tracked_keyword_removed', $id );
		}
		return (bool) $deleted;
	}

	/**
	 * Copy the tracked keywords' query-grain rows into the daily table. One
	 * grouped INSERT … SELECT; an upsert on (keyword_id, metric_date), so
	 * running it twice leaves identical rows. Days the query grain no longer
	 * holds are left as they are, which is what keeps history past 60 days.
	 *
	 * @param string $since Y-m-d lower bound ('' = everything the grain holds).
	 * @param int[]  $ids   Limit to these keyword ids (empty = all).
	 * @return int Rows written, or 0 when there is nothing to do.
	 */
	public static function rollup( $since = '', array $ids = array() ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$source = $wpdb->prefix . 'digispot_gsc_query_daily';
		if ( ! Digispot_Database_Helper::table_exists( $source ) ) {
			return 0;
		}

		$where  = array( '1=1' );
		$params = array();
		if ( is_string( $since ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ) {
			$where[]  = 'q.metric_date >= %s';
			$params[] = $since;
		}
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( $ids ) {
			$where[] = 't.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params  = array_merge( $params, $ids );
		}
		$where_sql = implode( ' AND ', $where );
		$tracked   = self::table();
		$daily     = self::daily_table();

		// Inner: per keyword, day and page (devices summed). Outer: per keyword and
		// day, keeping the page with the most impressions that day.
		$sql = "INSERT INTO {$daily} (keyword_id, metric_date, clicks, impressions, position_sum, top_page_key)
			SELECT p.keyword_id, p.metric_date, SUM(p.clicks), SUM(p.impressions), SUM(p.position_sum),
			       LEFT(SUBSTRING_INDEX(GROUP_CONCAT(p.page_key ORDER BY p.impressions DESC, p.clicks DESC SEPARATOR '\\n'), '\\n', 1), 190)
			FROM (
				SELECT t.id AS keyword_id, q.metric_date, q.page_key,
				       SUM(q.clicks) AS clicks, SUM(q.impressions) AS impressions, SUM(q.position_sum) AS position_sum
				FROM {$tracked} t
				INNER JOIN {$source} q ON q.query = t.keyword
				WHERE {$where_sql}
				GROUP BY t.id, q.metric_date, q.page_key
			) p
			GROUP BY p.keyword_id, p.metric_date
			ON DUPLICATE KEY UPDATE
				clicks = VALUES(clicks),
				impressions = VALUES(impressions),
				position_sum = VALUES(position_sum),
				top_page_key = VALUES(top_page_key)";

		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin tables; values prepared when present.
			$result = $wpdb->query( $params ? $wpdb->prepare( $sql, $params ) : $sql );
		} catch ( \Throwable $e ) {
			$result = false;
		}
		if ( false === $result ) {
			Digispot_Logger::error( 'Digispot AI: tracked keyword rollup failed', array( 'error' => $wpdb->last_error ) );
			return 0;
		}
		return (int) $result;
	}

	/** digispot_gsc_query_daily_synced handler: refresh only the fetched days. */
	public static function on_query_sync( $start_date = '', $end_date = '' ) {
		self::rollup( is_string( $start_date ) ? $start_date : '' );
	}

	/**
	 * The two back-to-back periods, ending on the newest day held.
	 *
	 * @return array{end:?string,current_from:?string,previous_from:?string,previous_to:?string}
	 */
	public static function periods( $window ) {
		global $wpdb;
		$window = max( 1, (int) $window );
		$end    = self::ready() ? $wpdb->get_var( 'SELECT MAX(metric_date) FROM ' . self::daily_table() ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table.
		if ( ! $end ) {
			return array(
				'end'           => null,
				'current_from'  => null,
				'previous_from' => null,
				'previous_to'   => null,
			);
		}
		$end_ts = strtotime( $end . ' 00:00:00 UTC' );
		return array(
			'end'           => $end,
			'current_from'  => gmdate( 'Y-m-d', $end_ts - ( $window - 1 ) * DAY_IN_SECONDS ),
			'previous_from' => gmdate( 'Y-m-d', $end_ts - ( 2 * $window - 1 ) * DAY_IN_SECONDS ),
			'previous_to'   => gmdate( 'Y-m-d', $end_ts - $window * DAY_IN_SECONDS ),
		);
	}

	/**
	 * Every tracked keyword with its two-period numbers and state (no series,
	 * no page resolution). At most CAP rows, one grouped query. Also read by
	 * Digispot_Keywords_Overview.
	 *
	 * @return array<int, array>
	 */
	public static function compute( $window ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$bounds  = self::periods( $window );
		$tracked = self::table();
		$daily   = self::daily_table();

		if ( null === $bounds['end'] ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table and a class constant.
			$rows = $wpdb->get_results( "SELECT id, keyword, post_id, source, created_at, 0 AS clicks_now, 0 AS impressions_now, NULL AS position_now, 0 AS clicks_prev, 0 AS impressions_prev, NULL AS position_prev FROM {$tracked} ORDER BY id DESC LIMIT " . self::CAP, ARRAY_A );
		} else {
			$cur  = $bounds['current_from'];
			$prev = $bounds['previous_from'];
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin tables.
					"SELECT t.id, t.keyword, t.post_id, t.source, t.created_at,
					        COALESCE(SUM(CASE WHEN d.metric_date >= %s THEN d.clicks END), 0) AS clicks_now,
					        COALESCE(SUM(CASE WHEN d.metric_date >= %s THEN d.impressions END), 0) AS impressions_now,
					        SUM(CASE WHEN d.metric_date >= %s THEN d.position_sum END)
					            / NULLIF(SUM(CASE WHEN d.metric_date >= %s THEN d.impressions END), 0) AS position_now,
					        COALESCE(SUM(CASE WHEN d.metric_date < %s THEN d.clicks END), 0) AS clicks_prev,
					        COALESCE(SUM(CASE WHEN d.metric_date < %s THEN d.impressions END), 0) AS impressions_prev,
					        SUM(CASE WHEN d.metric_date < %s THEN d.position_sum END)
					            / NULLIF(SUM(CASE WHEN d.metric_date < %s THEN d.impressions END), 0) AS position_prev
					 FROM {$tracked} t
					 LEFT JOIN {$daily} d ON d.keyword_id = t.id AND d.metric_date BETWEEN %s AND %s
					 GROUP BY t.id
					 ORDER BY t.id DESC
					 LIMIT %d",
					$cur, $cur, $cur, $cur, $cur, $cur, $cur, $cur,
					$prev,
					$bounds['end'],
					self::CAP
				),
				ARRAY_A
			);
		}

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::shape_row( $row );
		}
		return $out;
	}

	/** Typed row + state and delta. */
	private static function shape_row( array $row ) {
		$impr_now  = (int) $row['impressions_now'];
		$impr_prev = (int) $row['impressions_prev'];
		$pos_now   = ( $impr_now > 0 && null !== $row['position_now'] ) ? round( (float) $row['position_now'], 1 ) : null;
		$pos_prev  = ( $impr_prev > 0 && null !== $row['position_prev'] ) ? round( (float) $row['position_prev'], 1 ) : null;

		$delta = null;
		if ( null !== $pos_now && null !== $pos_prev ) {
			$delta = round( $pos_now - $pos_prev, 1 );
			$state = abs( $delta ) < self::STEADY_DELTA ? 'steady' : ( $delta < 0 ? 'up' : 'down' );
		} elseif ( null !== $pos_now ) {
			$state = 'new';
		} elseif ( null !== $pos_prev ) {
			$state = 'lost';
		} else {
			$state = 'not_ranking';
		}

		return array(
			'id'               => (int) $row['id'],
			'keyword'          => (string) $row['keyword'],
			'source'           => (string) $row['source'],
			'post_id'          => $row['post_id'] ? (int) $row['post_id'] : null,
			'created_at'       => (string) $row['created_at'],
			'position'         => $pos_now,
			'previous_position' => $pos_prev,
			'delta'            => $delta,
			'state'            => $state,
			'clicks'           => (int) $row['clicks_now'],
			'impressions'      => $impr_now,
			'clicks_previous'  => (int) $row['clicks_prev'],
			'impressions_previous' => $impr_prev,
		);
	}

	/**
	 * Movement used to rank winners and losers: a missing side counts as
	 * position 100, so a keyword that newly appears on page one is a winner
	 * and one that drops out entirely is a loser.
	 */
	private static function movement( array $row ) {
		if ( 'not_ranking' === $row['state'] ) {
			return 0.0;
		}
		$now  = null !== $row['position'] ? $row['position'] : self::UNRANKED_POSITION;
		$prev = null !== $row['previous_position'] ? $row['previous_position'] : self::UNRANKED_POSITION;
		return round( $now - $prev, 1 );
	}

	/**
	 * Paged list for the Tracked view.
	 *
	 * @param int   $window 7 or 28 (any positive number works).
	 * @param array $args   state, search, page, per_page, orderby (position|clicks|impressions|change|keyword),
	 *                      ids (optional: only these keyword ids, e.g. one Overview standing).
	 * @return array{items:array,total:int,tracked:int,state_counts:array,period:array,page:int,per_page:int}
	 */
	public static function rows( $window = 28, array $args = array() ) {
		$window   = max( 1, (int) $window );
		$state    = isset( $args['state'] ) && in_array( $args['state'], self::STATES, true ) ? $args['state'] : '';
		$search   = isset( $args['search'] ) ? self::normalize( $args['search'] ) : '';
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 50 ) ) );
		$orderby  = isset( $args['orderby'] ) ? (string) $args['orderby'] : 'position';
		$only     = isset( $args['ids'] ) && is_array( $args['ids'] ) ? array_fill_keys( array_map( 'intval', $args['ids'] ), true ) : null;

		$all    = self::compute( $window );
		$counts = array_fill_keys( self::STATES, 0 );
		foreach ( $all as $row ) {
			// With an ids filter the state chips count that subset.
			if ( null === $only || isset( $only[ $row['id'] ] ) ) {
				$counts[ $row['state'] ]++;
			}
		}

		$list = array_values(
			array_filter(
				$all,
				static function ( $row ) use ( $state, $search, $only ) {
					if ( null !== $only && ! isset( $only[ $row['id'] ] ) ) {
						return false;
					}
					if ( '' !== $state && $row['state'] !== $state ) {
						return false;
					}
					return '' === $search || false !== strpos( $row['keyword'], $search );
				}
			)
		);

		usort(
			$list,
			static function ( $a, $b ) use ( $orderby ) {
				switch ( $orderby ) {
					case 'clicks':
						return array( $b['clicks'], $b['impressions'] ) <=> array( $a['clicks'], $a['impressions'] );
					case 'impressions':
						return $b['impressions'] <=> $a['impressions'];
					case 'change':
						return self::movement( $a ) <=> self::movement( $b );
					case 'keyword':
						return strcmp( $a['keyword'], $b['keyword'] );
					default:
						// Ranking keywords by position, then the ones that dropped out, then the rest.
						$ap = null !== $a['position'] ? $a['position'] : ( 'lost' === $a['state'] ? 1000 : 2000 );
						$bp = null !== $b['position'] ? $b['position'] : ( 'lost' === $b['state'] ? 1000 : 2000 );
						return array( $ap, $a['keyword'] ) <=> array( $bp, $b['keyword'] );
				}
			}
		);

		$total = count( $list );
		$items = array_slice( $list, ( $page - 1 ) * $per_page, $per_page );
		$items = self::decorate( $items, $window );

		return array(
			'items'        => $items,
			'total'        => $total,
			'tracked'      => count( $all ),
			'state_counts' => $counts,
			'period'       => self::periods( $window ),
			'page'         => $page,
			'per_page'     => $per_page,
		);
	}

	/**
	 * Adds the best page, the owner's target page and the history line to a
	 * page of rows (two queries for the whole page, never per row).
	 */
	private static function decorate( array $items, $window ) {
		global $wpdb;
		if ( empty( $items ) ) {
			return $items;
		}
		$bounds = self::periods( $window );
		$ids    = wp_list_pluck( $items, 'id' );
		$best   = array();
		$series = array();

		if ( null !== $bounds['end'] ) {
			$daily        = self::daily_table();
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$series_from  = gmdate( 'Y-m-d', strtotime( $bounds['end'] . ' 00:00:00 UTC' ) - ( self::SERIES_DAYS - 1 ) * DAY_IN_SECONDS );

			$page_rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table; placeholders built above.
					"SELECT keyword_id, top_page_key, SUM(impressions) AS impressions
					 FROM {$daily}
					 WHERE keyword_id IN ($placeholders) AND metric_date BETWEEN %s AND %s AND top_page_key <> ''
					 GROUP BY keyword_id, top_page_key
					 ORDER BY impressions DESC",
					array_merge( $ids, array( $bounds['current_from'], $bounds['end'] ) )
				),
				ARRAY_A
			);
			foreach ( (array) $page_rows as $row ) {
				$kid = (int) $row['keyword_id'];
				if ( ! isset( $best[ $kid ] ) ) {
					$best[ $kid ] = (string) $row['top_page_key'];
				}
			}

			$day_rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table; placeholders built above.
					"SELECT keyword_id, metric_date, position_sum / NULLIF(impressions, 0) AS position
					 FROM {$daily}
					 WHERE keyword_id IN ($placeholders) AND metric_date BETWEEN %s AND %s",
					array_merge( $ids, array( $series_from, $bounds['end'] ) )
				),
				ARRAY_A
			);
			foreach ( (array) $day_rows as $row ) {
				if ( null !== $row['position'] ) {
					$series[ (int) $row['keyword_id'] ][ $row['metric_date'] ] = round( (float) $row['position'], 1 );
				}
			}
		}

		$dates = array();
		if ( null !== $bounds['end'] ) {
			$end_ts = strtotime( $bounds['end'] . ' 00:00:00 UTC' );
			for ( $i = self::SERIES_DAYS - 1; $i >= 0; $i-- ) {
				$dates[] = gmdate( 'Y-m-d', $end_ts - $i * DAY_IN_SECONDS );
			}
		}

		foreach ( $items as &$item ) {
			$kid          = $item['id'];
			$item['page'] = isset( $best[ $kid ] ) ? self::resolve_page( $best[ $kid ] ) : null;
			$item['target'] = null;
			if ( $item['post_id'] && get_post( $item['post_id'] ) ) {
				$item['target'] = array(
					'post_id' => $item['post_id'],
					'title'   => wp_specialchars_decode( get_the_title( $item['post_id'] ), ENT_QUOTES ),
					'url'     => (string) get_permalink( $item['post_id'] ),
				);
			}
			$points = array();
			foreach ( $dates as $date ) {
				$points[] = $series[ $kid ][ $date ] ?? null;
			}
			$item['series'] = $points;
		}
		unset( $item );
		return $items;
	}

	/** Search Console page key → {post_id, title, url}. */
	public static function resolve_page( $page_key ) {
		if ( class_exists( 'Digispot_GSC_Query_Helper' ) ) {
			return Digispot_GSC_Query_Helper::resolve_slug_key( $page_key );
		}
		return array(
			'post_id' => null,
			'url'     => home_url( '/' . ltrim( (string) $page_key, '/' ) ),
			'title'   => (string) $page_key,
		);
	}

	/**
	 * Counts by state, top winners and losers, and position bands.
	 *
	 * @param int $window Period length in days.
	 * @param int $limit  Winners/losers to return.
	 */
	public static function summary( $window = 28, $limit = 5 ) {
		$all    = self::compute( $window );
		$counts = array_fill_keys( self::STATES, 0 );
		$bands  = array(
			'top3'  => 0,
			'top10' => 0,
			'top20' => 0,
		);
		$movers = array();
		foreach ( $all as $row ) {
			$counts[ $row['state'] ]++;
			if ( null !== $row['position'] ) {
				if ( $row['position'] <= 3 ) {
					$bands['top3']++;
				} elseif ( $row['position'] <= 10 ) {
					$bands['top10']++;
				} elseif ( $row['position'] <= 20 ) {
					$bands['top20']++;
				}
			}
			$row['movement'] = self::movement( $row );
			$movers[]        = $row;
		}

		$winners = array_values(
			array_filter(
				$movers,
				static function ( $r ) {
					return $r['movement'] <= -self::STEADY_DELTA;
				}
			)
		);
		usort(
			$winners,
			static function ( $a, $b ) {
				return $a['movement'] <=> $b['movement'];
			}
		);
		$losers = array_values(
			array_filter(
				$movers,
				static function ( $r ) {
					return $r['movement'] >= self::STEADY_DELTA;
				}
			)
		);
		usort(
			$losers,
			static function ( $a, $b ) {
				return $b['movement'] <=> $a['movement'];
			}
		);

		return array(
			'tracked'      => count( $all ),
			'state_counts' => $counts,
			'bands'        => $bands,
			'winners'      => array_slice( $winners, 0, max( 1, (int) $limit ) ),
			'losers'       => array_slice( $losers, 0, max( 1, (int) $limit ) ),
			'period'       => self::periods( $window ),
		);
	}

	/**
	 * Id and keyword of every tracked keyword (for "Tracked" markers on other
	 * screens; no aggregation).
	 *
	 * @return array<int, array{id:int,keyword:string}>
	 */
	public static function keywords() {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table, no input.
		$rows = $wpdb->get_results( 'SELECT id, keyword FROM ' . self::table() . ' ORDER BY id DESC LIMIT ' . self::CAP, ARRAY_A );
		return array_map(
			static function ( $row ) {
				return array(
					'id'      => (int) $row['id'],
					'keyword' => (string) $row['keyword'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Ids of the keywords saved from one source (e.g. `starter`, the Auto-suggested lane).
	 *
	 * @return int[]
	 */
	public static function ids_by_source( $source ) {
		global $wpdb;
		if ( ! self::ready() || ! in_array( $source, self::SOURCES, true ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table; value prepared.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE source = %s ORDER BY id DESC LIMIT %d', $source, self::CAP ) ) );
	}
}
