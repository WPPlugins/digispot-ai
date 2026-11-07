<?php
/**
 * Keywords → Overview: where every tracked keyword stands, the best opportunities and the
 * pages carrying the most demand. Free and local: it reads the tracked keywords' Search
 * Console numbers, focus keywords, the content layer's page phrases and Keyword Pulse answers
 * already cached on this site. It never calls the server.
 *
 * Standing (one per keyword, first rule that matches wins):
 *   brand       contains the site title or the domain name (smilecare.dental → "smilecare")
 *   noise       one word, no position, no page, and no page uses the word at all
 *   top3        Search Console average position ≤ 3
 *   striking    position 4–20
 *   has_page    a page targets it (tracked target page, focus keyword, a page leading with the
 *               phrase in the content layer) or Google shows a page for it, but not in the top 20
 *   no_page     checked (the site's phrases are indexed or Search Console has data) and no page
 *   not_checked neither the site's phrases nor Search Console data are available yet
 *
 * Lanes beside the standings (Your keywords pills, as in the desktop app):
 *   rivals      not a brand search, the site is not in the top 20 (an add-on's latest rank check,
 *               else Search Console) and a tracked competitor is (`digispot_keyword_signals`,
 *               then `digispot_keyword_rival_gaps`); free alone never fills it
 *   starter     keywords saved by the Auto-suggested pick (source `starter`)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Keywords_Overview {

	const STANDINGS = array( 'top3', 'striking', 'has_page', 'no_page', 'not_checked', 'brand', 'noise' );

	const TOP_MAX      = 3;
	const PAGE_ONE_MAX = 10;
	const STRIKING_MAX = 20;
	/** A page "leads with" a phrase when it is one of its top 3 phrases of that length. */
	const LEAD_RANK = 3;

	const OPPORTUNITIES = 10;
	const TOP_PAGES     = 10;

	/**
	 * Every tracked keyword with its standing, plus the two lists.
	 *
	 * @param int $window 7 or 28 days.
	 * @return array
	 */
	public static function build( $window = 28 ) {
		$window = max( 1, (int) $window );
		$rows   = Digispot_Tracked_Keywords::compute( $window );
		$period = Digispot_Tracked_Keywords::periods( $window );
		$gsc    = null !== $period['end'];

		$keywords = wp_list_pluck( $rows, 'keyword' );
		$best     = $gsc ? self::best_pages( wp_list_pluck( $rows, 'id' ), $period ) : array();
		$focus    = self::focus_pages();
		$indexed  = self::site_indexed();
		$terms    = $indexed ? self::term_matches( $keywords ) : array();
		$volumes  = self::volumes( $keywords );
		$brands   = self::brand_terms();
		$signals  = self::signals( $rows );
		$gaps     = self::rival_gaps();
		$lane_ids = array(
			'rivals'  => array(),
			'starter' => array(),
		);

		$counts = array_fill_keys( self::STANDINGS, 0 );
		$ids    = array_fill_keys( self::STANDINGS, array() );
		$items  = array();
		$known  = 0;

		foreach ( $rows as $row ) {
			$kw   = $row['keyword'];
			$page = null;
			if ( isset( $best[ $row['id'] ] ) ) {
				$page = Digispot_Tracked_Keywords::resolve_page( $best[ $row['id'] ] ) + array( 'source' => 'search' );
			} elseif ( $row['post_id'] && 'publish' === get_post_status( $row['post_id'] ) ) {
				$page = self::post_page( $row['post_id'], 'target' );
			} elseif ( isset( $focus[ $kw ] ) ) {
				$page = self::post_page( $focus[ $kw ], 'focus' );
			} elseif ( ! empty( $terms[ $kw ]['lead'] ) ) {
				$page = self::post_page( $terms[ $kw ]['lead'], 'content' );
			}

			$searches = isset( $volumes[ $kw ] ) ? $volumes[ $kw ] : null;
			if ( null !== $searches ) {
				$known++;
			}
			$standing = self::standing(
				array(
					'keyword'  => $kw,
					'position' => $row['position'],
					'page'     => null !== $page,
					'on_site'  => isset( $terms[ $kw ] ),
					'checked'  => $indexed || $gsc,
				),
				$brands
			);
			$counts[ $standing ]++;
			$ids[ $standing ][] = $row['id'];

			// Where a rival ranks: the add-on's latest rank check first, then its competitor gap rows.
			$sig   = isset( $signals[ $row['id'] ] ) ? $signals[ $row['id'] ] : array();
			$rival = isset( $sig['rival'] ) ? $sig['rival'] : null;
			if ( ! $rival && is_array( $gaps ) && isset( $gaps[ $kw ] ) ) {
				$rival = array_intersect_key( $gaps[ $kw ], array_flip( array( 'domain', 'position', 'url', 'source' ) ) );
			}
			$you = isset( $sig['position'] ) && null !== $sig['position'] ? (float) $sig['position'] : $row['position'];
			if ( $rival && 'brand' !== $standing && ( null === $you || $you > self::STRIKING_MAX ) && (int) $rival['position'] <= self::STRIKING_MAX ) {
				$lane_ids['rivals'][] = $row['id'];
			}
			if ( 'starter' === ( $row['source'] ?? '' ) ) {
				$lane_ids['starter'][] = $row['id'];
			}

			$items[] = array(
				'id'          => $row['id'],
				'keyword'     => $kw,
				'standing'    => $standing,
				'position'    => $row['position'],
				'clicks'      => $gsc ? $row['clicks'] : null,
				'impressions' => $gsc ? $row['impressions'] : null,
				'searches'    => $searches,
				'page'        => $page,
				'rival'       => $rival,
			);
		}

		return array(
			'window'        => $window,
			'period'        => $period,
			'tracked'       => count( $rows ),
			'search_data'   => $gsc,
			'site_indexed'  => $indexed,
			'volumes_known' => $known,
			'counts'        => $counts,
			'ids'           => $ids,
			'opportunities' => self::opportunities( $items ),
			'pages'         => self::top_pages( $items ),
			// Additive (1.0.3): the Rivals rank, you don't and Auto-suggested lanes.
			'lanes'         => array_map( 'count', $lane_ids ),
			'lane_ids'      => $lane_ids,
			'rivals_known'  => ! empty( $signals ) || null !== $gaps,
		);
	}

	/**
	 * What an add-on knows per tracked keyword: its latest rank check position and the best-placed
	 * tracked competitor in that results page. Free alone returns nothing.
	 *
	 * @return array<int, array{position:?int, rival:?array}>
	 */
	public static function signals( array $rows ) {
		if ( empty( $rows ) ) {
			return array();
		}
		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array(
				'id'      => (int) $row['id'],
				'keyword' => (string) $row['keyword'],
			);
		}
		try {
			/**
			 * Rank-check facts per tracked keyword, from an add-on (Digispot AI Pro).
			 *
			 * @param array $signals  id => { position: int|null (latest check, best device), rival: { domain, position, url, source: 'serp' }|null }.
			 * @param array $keywords [ { id, keyword } ] the tracked keywords.
			 */
			$out = apply_filters( 'digispot_keyword_signals', array(), $list );
		} catch ( \Throwable $e ) {
			return array();
		}
		$clean = array();
		foreach ( is_array( $out ) ? $out : array() as $id => $sig ) {
			if ( ! is_array( $sig ) ) {
				continue;
			}
			$clean[ (int) $id ] = array(
				'position' => isset( $sig['position'] ) && is_numeric( $sig['position'] ) ? (int) $sig['position'] : null,
				'rival'    => self::rival_row( isset( $sig['rival'] ) ? $sig['rival'] : null, 'serp' ),
			);
		}
		return $clean;
	}

	/**
	 * Keywords tracked competitors rank for (their keyword gap rows), best position per keyword,
	 * keyed by the normalised keyword. Null when no add-on provides them (free alone).
	 *
	 * @return array<string, array{keyword:string, domain:string, position:int, url:?string, source:string, volume:?int, intent:?string}>|null
	 */
	public static function rival_gaps() {
		try {
			/**
			 * Keywords tracked competitors rank for that an add-on stored (Digispot AI Pro: each
			 * competitor's keyword gap). Null = no provider.
			 *
			 * @param array|null $rows [ { keyword, domain, position, url?, volume?, intent? } ].
			 */
			$raw = apply_filters( 'digispot_keyword_rival_gaps', null );
		} catch ( \Throwable $e ) {
			$raw = null;
		}
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $g ) {
			$row = is_array( $g ) ? self::rival_row( $g, 'gap' ) : null;
			$kw  = $row && isset( $g['keyword'] ) ? Digispot_Tracked_Keywords::normalize( $g['keyword'] ) : '';
			if ( '' === $kw || ( isset( $out[ $kw ] ) && $out[ $kw ]['position'] <= $row['position'] ) ) {
				continue;
			}
			$out[ $kw ] = $row + array(
				'keyword' => $kw,
				'volume'  => isset( $g['volume'] ) && is_numeric( $g['volume'] ) ? (int) $g['volume'] : null,
				'intent'  => isset( $g['intent'] ) && is_string( $g['intent'] ) ? sanitize_key( $g['intent'] ) : null,
			);
		}
		return $out;
	}

	/** {domain, position, url, source} from an add-on's row, or null when it is incomplete. */
	private static function rival_row( $r, $source ) {
		if ( ! is_array( $r ) || empty( $r['domain'] ) || ! isset( $r['position'] ) || ! is_numeric( $r['position'] ) || (int) $r['position'] < 1 ) {
			return null;
		}
		return array(
			'domain'   => sanitize_text_field( (string) $r['domain'] ),
			'position' => (int) $r['position'],
			'url'      => ! empty( $r['url'] ) ? esc_url_raw( (string) $r['url'] ) : null,
			'source'   => $source,
		);
	}

	/**
	 * One keyword's standing. $i: keyword, position (null = not seen), page (bool), on_site
	 * (any page uses the phrase), checked (the site or Search Console was compared).
	 */
	public static function standing( array $i, array $brands ) {
		$kw = (string) $i['keyword'];
		if ( self::is_brand( $kw, $brands ) ) {
			return 'brand';
		}
		$position = isset( $i['position'] ) ? $i['position'] : null;
		if ( false === strpos( $kw, ' ' ) && null === $position && empty( $i['page'] ) && empty( $i['on_site'] ) && ! empty( $i['checked'] ) ) {
			return 'noise';
		}
		if ( null !== $position && $position <= self::TOP_MAX ) {
			return 'top3';
		}
		if ( null !== $position && $position <= self::STRIKING_MAX ) {
			return 'striking';
		}
		if ( ! empty( $i['page'] ) ) {
			return 'has_page';
		}
		return empty( $i['checked'] ) ? 'not_checked' : 'no_page';
	}

	/** Contains the site title, or the domain name with or without spaces. */
	public static function is_brand( $keyword, array $brands ) {
		$padded  = ' ' . $keyword . ' ';
		$squeeze = str_replace( ' ', '', $keyword );
		foreach ( $brands as $b ) {
			if ( false !== strpos( $padded, ' ' . $b . ' ' ) || ( false === strpos( $b, ' ' ) && false !== strpos( $squeeze, $b ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** The site title and the domain stem, normalised; generic or short names are left out. */
	public static function brand_terms() {
		$out   = array();
		$title = Digispot_Tracked_Keywords::normalize( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		if ( '' !== $title && strlen( $title ) >= 4 ) {
			$out[] = $title;
		}
		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$host = preg_replace( '/^www\./', '', $host );
		$stem = (string) strtok( $host, '.' );
		if ( strlen( $stem ) >= 4 && 'localhost' !== $stem && ! preg_match( '/^\d+$/', $stem ) ) {
			$out[] = $stem;
		}
		return array_values( array_unique( $out ) );
	}

	/** Best opportunities: positions 4–20 and pages not in the top 20, biggest demand closest to a win. */
	private static function opportunities( array $items ) {
		$list = array();
		foreach ( $items as $item ) {
			if ( 'striking' !== $item['standing'] && 'has_page' !== $item['standing'] ) {
				continue;
			}
			$demand = self::demand( $item );
			if ( $demand <= 0 ) {
				continue;
			}
			$p         = $item['position'];
			$closeness = null !== $p && $p <= self::PAGE_ONE_MAX ? 1.0 : ( null !== $p && $p <= self::STRIKING_MAX ? 0.7 : 0.45 );
			$item['value'] = round( $closeness * $demand, 2 );
			$list[]        = $item;
		}
		usort(
			$list,
			static function ( $a, $b ) {
				return array( $b['value'], $a['keyword'] ) <=> array( $a['value'], $b['keyword'] );
			}
		);
		return array_slice( $list, 0, self::OPPORTUNITIES );
	}

	/** Monthly searches when cached, else Search Console impressions; 0 = unknown. */
	private static function demand( array $item ) {
		if ( null !== $item['searches'] ) {
			return (float) $item['searches'];
		}
		return null !== $item['impressions'] ? (float) $item['impressions'] : 0.0;
	}

	/** Pages carrying the most demand: summed searches (then impressions) of the keywords each page ranks for or targets. */
	private static function top_pages( array $items ) {
		$pages = array();
		foreach ( $items as $item ) {
			if ( empty( $item['page'] ) || 'noise' === $item['standing'] ) {
				continue;
			}
			$key = $item['page']['post_id'] ? 'p' . $item['page']['post_id'] : 'u' . $item['page']['url'];
			if ( ! isset( $pages[ $key ] ) ) {
				$pages[ $key ] = array(
					'post_id'       => $item['page']['post_id'] ? (int) $item['page']['post_id'] : null,
					'title'         => (string) $item['page']['title'],
					'url'           => (string) $item['page']['url'],
					'keywords'      => 0,
					'searches'      => null,
					'impressions'   => null,
					'clicks'        => null,
					'best_position' => null,
					'top_keyword'   => '',
				);
			}
			$pg = &$pages[ $key ];
			$pg['keywords']++;
			if ( null !== $item['searches'] ) {
				$pg['searches'] = (int) $pg['searches'] + $item['searches'];
			}
			if ( null !== $item['impressions'] ) {
				$pg['impressions'] = (int) $pg['impressions'] + $item['impressions'];
				$pg['clicks']      = (int) $pg['clicks'] + (int) $item['clicks'];
			}
			if ( null !== $item['position'] && ( null === $pg['best_position'] || $item['position'] < $pg['best_position'] ) ) {
				$pg['best_position'] = $item['position'];
				$pg['top_keyword']   = $item['keyword'];
			}
			if ( '' === $pg['top_keyword'] ) {
				$pg['top_keyword'] = $item['keyword'];
			}
			unset( $pg );
		}
		$list = array_values( $pages );
		usort(
			$list,
			static function ( $a, $b ) {
				return array( (int) $b['searches'], (int) $b['impressions'], $b['keywords'], $a['title'] )
					<=> array( (int) $a['searches'], (int) $a['impressions'], $a['keywords'], $b['title'] );
			}
		);
		return array_slice( $list, 0, self::TOP_PAGES );
	}

	/** {post_id, title, url, source} for a post. */
	private static function post_page( $post_id, $source ) {
		$post_id = (int) $post_id;
		return array(
			'post_id' => $post_id,
			'title'   => wp_specialchars_decode( get_the_title( $post_id ), ENT_QUOTES ),
			'url'     => (string) get_permalink( $post_id ),
			'source'  => $source,
		);
	}

	/** Busiest Search Console page per keyword this period (one grouped query). */
	private static function best_pages( array $ids, array $period ) {
		global $wpdb;
		if ( empty( $ids ) ) {
			return array();
		}
		$daily        = Digispot_Tracked_Keywords::daily_table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table; placeholders built above.
				"SELECT keyword_id, top_page_key, SUM(impressions) AS impressions
				 FROM {$daily}
				 WHERE keyword_id IN ($placeholders) AND metric_date BETWEEN %s AND %s AND top_page_key <> ''
				 GROUP BY keyword_id, top_page_key
				 ORDER BY impressions DESC",
				array_merge( $ids, array( $period['current_from'], $period['end'] ) )
			),
			ARRAY_A
		);
		$best = array();
		foreach ( (array) $rows as $row ) {
			$kid = (int) $row['keyword_id'];
			if ( ! isset( $best[ $kid ] ) ) {
				$best[ $kid ] = (string) $row['top_page_key'];
			}
		}
		return $best;
	}

	/** Normalised primary focus keyword → newest published post using it. */
	private static function focus_pages() {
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
		$map = array();
		foreach ( (array) $rows as $row ) {
			$kw = Digispot_Tracked_Keywords::normalize( $row['meta_value'] );
			if ( '' !== $kw && ! isset( $map[ $kw ] ) ) {
				$map[ $kw ] = (int) $row['post_id'];
			}
		}
		return $map;
	}

	/** The content layer has read the site's pages (any phrase row). */
	private static function site_indexed() {
		global $wpdb;
		if ( ! class_exists( 'Digispot_Content_Facts' ) || ! Digispot_Database_Helper::table_exists( Digispot_Content_Facts::terms_table() ) ) {
			return false;
		}
		return (bool) $wpdb->get_var( 'SELECT 1 FROM ' . Digispot_Content_Facts::terms_table() . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table.
	}

	/**
	 * Keywords of 1–3 words found among published pages' phrases: keyword → {lead: post_id|null}.
	 * `lead` is the page where the phrase ranks highest, when it is in that page's top LEAD_RANK.
	 */
	private static function term_matches( array $keywords ) {
		global $wpdb;
		$by_n = array();
		foreach ( $keywords as $kw ) {
			$n = substr_count( $kw, ' ' ) + 1;
			if ( $n <= 3 ) {
				$by_n[ $n ][] = $kw;
			}
		}
		$out = array();
		foreach ( $by_n as $n => $list ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- prefixed tables; placeholders built here.
					'SELECT t.term, t.post_id, t.rank_in_page FROM ' . Digispot_Content_Facts::terms_table() . " t
					 INNER JOIN {$wpdb->posts} p ON p.ID = t.post_id AND p.post_status = 'publish'
					 WHERE t.n = %d AND t.term IN (" . implode( ',', array_fill( 0, count( $list ), '%s' ) ) . ')
					 ORDER BY t.rank_in_page ASC',
					array_merge( array( (int) $n ), $list )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$term = (string) $row['term'];
				if ( ! isset( $out[ $term ] ) ) {
					$out[ $term ] = array( 'lead' => (int) $row['rank_in_page'] <= self::LEAD_RANK ? (int) $row['post_id'] : null );
				}
			}
		}
		return $out;
	}

	/** Cached Keyword Pulse monthly searches (no remote call), keyed by tracked keyword. */
	private static function volumes( array $keywords ) {
		if ( empty( $keywords ) || ! class_exists( 'Digispot_Keyword_Pulse' ) || ! class_exists( 'Digispot_Lookup_Cache' ) ) {
			return array();
		}
		try {
			$cached = Digispot_Keyword_Pulse::cached_volumes( $keywords );
		} catch ( \Throwable $e ) {
			return array();
		}
		$out = array();
		foreach ( $keywords as $kw ) {
			$norm = Digispot_Keyword_Pulse::normalize_keyword( $kw );
			if ( isset( $cached[ $norm ] ) ) {
				$out[ $kw ] = $cached[ $norm ];
			}
		}
		return $out;
	}
}
