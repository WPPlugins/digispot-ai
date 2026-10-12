<?php
/**
 * Internal link suggestions: the exact sentence and anchor for a link.
 *
 * Outbound (for_source): which pages this page should link to, and from which
 * sentence. Inbound (for_target): which pages should link here. Anchors come
 * from what each target page is about, strongest signal first: its focus
 * keyword, its secondary keywords, the searches it earns in Search Console,
 * then its title. Matching is literal (word boundaries, an optional plural
 * "s"/"es"), never inside headings, existing links, buttons, captions or code.
 *
 * Nothing here writes content except apply(), which goes through the fix
 * engine (signed plan, revision, change history with undo, cache purge).
 * Never runs on front-end requests.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-link-text.php';

final class Digispot_Link_Suggester {

	/** Rows returned per list. */
	const MAX_ROWS = 8;

	/** Largest target pool for outbound suggestions. */
	const MAX_POOL = 2000;

	/** Candidate pages checked for inbound suggestions. */
	const MAX_INBOUND = 50;

	/** Above this many published pages, links-in skips the post-content text search. */
	const MAX_TEXT_SCAN = 5000;

	/** Suggestion cache lifetime. */
	const CACHE_TTL = 600;

	/** Stop scanning after this many seconds and return what was found. */
	const TIME_BUDGET = 1.2;

	/** Target ids the owner dismissed, on the source post. */
	const DISMISS_META = '_digispot_link_dismissed';
	const DISMISS_MAX  = 100;

	/** Anchor weights by where the phrase comes from. */
	const W_FOCUS     = 1.0;
	const W_SECONDARY = 0.8;
	const W_QUERY     = 0.7;
	const W_TITLE     = 0.5;

	/** Search Console queries per target. */
	const QUERIES_PER_PAGE = 5;
	const QUERY_MIN_IMPR   = 10;

	/** @var float */
	private static $started = 0.0;

	/* ------------------------------------------------------------------ */
	/* Public API                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Where this page should link to.
	 *
	 * @param int  $post_id Source post.
	 * @param bool $fresh   Skip the cache.
	 * @return array{state: string, direction: string, has_gsc: bool, rows: array}
	 */
	public static function for_source( $post_id, $fresh = false ) {
		return self::cached( 'outbound', (int) $post_id, $fresh );
	}

	/**
	 * Which pages should link to this page.
	 *
	 * @param int  $post_id Target post.
	 * @param bool $fresh   Skip the cache.
	 * @return array{state: string, direction: string, has_gsc: bool, rows: array}
	 */
	public static function for_target( $post_id, $fresh = false ) {
		return self::cached( 'inbound', (int) $post_id, $fresh );
	}

	/**
	 * Hide a suggestion (source → target) for good.
	 *
	 * @return array{dismissed: int[]}
	 */
	public static function dismiss( $source_id, $target_id ) {
		$list   = self::dismissed( $source_id );
		$list   = array_values( array_diff( $list, array( (int) $target_id ) ) );
		$list[] = (int) $target_id;
		$list   = array_slice( $list, -self::DISMISS_MAX );
		update_post_meta( (int) $source_id, self::DISMISS_META, $list );
		self::flush( $source_id );
		self::flush( $target_id );
		return array( 'dismissed' => $list );
	}

	/** @return int[] */
	public static function dismissed( $source_id ) {
		$list = get_post_meta( (int) $source_id, self::DISMISS_META, true );
		return is_array( $list ) ? array_values( array_filter( array_map( 'intval', $list ) ) ) : array();
	}

	/** Forget cached suggestions for a post (both directions). */
	public static function flush( $post_id ) {
		delete_transient( 'digispot_lsug_o_' . (int) $post_id );
		delete_transient( 'digispot_lsug_i_' . (int) $post_id );
	}

	/**
	 * Insert a suggested link into the source page through the fix engine.
	 *
	 * @param int    $source_id Page that gets the link.
	 * @param int    $target_id Page linked to.
	 * @param string $anchor    Anchor text as shown in the suggestion.
	 * @param string $sentence  Sentence the anchor sits in.
	 * @return array|WP_Error {status: applied|unsupported, message, batch_id?, url?, edit_url?}
	 */
	public static function apply( $source_id, $target_id, $anchor, $sentence ) {
		$source_id = (int) $source_id;
		$target_id = (int) $target_id;
		$ready     = self::prepare( $source_id, $target_id, $anchor, $sentence );
		if ( is_wp_error( $ready ) || 'unsupported' === ( $ready['status'] ?? '' ) ) {
			return $ready;
		}
		$url      = $ready['url'];
		$edit_url = $ready['edit_url'];
		$patch    = $ready['patch'];

		$plan = Digispot_FixPlan::from_array(
			Digispot_FixPlan_Builder::build_and_sign(
				array(
					array(
						'fix_id'    => 'fx_link_' . $source_id . '_' . $target_id,
						'operation' => 'patch_content',
						'post_id'   => $source_id,
						'risk'      => 'high',
						'issue'     => 'internal_links',
						'rationale' => 'Internal link suggestion',
						'params'    => array(
							'post_id' => $source_id,
							'diff'    => array( $patch ),
						),
					),
				)
			)
		);
		if ( is_wp_error( $plan ) ) {
			return new WP_Error( 'apply_failed', __( 'The link could not be added. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}

		$outcome = Digispot_Fix_Log_Recorder::run(
			array( 'source' => 'link_suggestion' ),
			static function () use ( $plan ) {
				return ( new Digispot_Fix_Executor() )->execute_plan( $plan, false );
			}
		);
		$result = $outcome['results'][0] ?? array( 'status' => 'failed', 'message' => '' );

		if ( 'unsupported' === $result['status'] ) {
			return array(
				'status'   => 'unsupported',
				'message'  => (string) $result['message'],
				'url'      => $url,
				'edit_url' => $edit_url,
			);
		}
		if ( 'applied' !== $result['status'] ) {
			self::flush( $source_id );
			return new WP_Error( 'text_changed', __( 'That sentence has changed since the suggestion was made, or has formatting inside it. Refresh the list, or add the link in the editor.', 'digispot-ai' ), array( 'status' => 409, 'url' => $url, 'edit_url' => $edit_url ) );
		}

		( new Digispot_Link_Counter() )->recount( $source_id );
		self::flush( $source_id );
		self::flush( $target_id );

		return array(
			'status'   => 'applied',
			'message'  => __( 'Link added. You can undo it from the change history.', 'digispot-ai' ),
			'batch_id' => (string) $outcome['fix_plan_id'],
			'url'      => $url,
		);
	}

	/**
	 * Every check apply() makes, without writing: the pages exist, the source
	 * does not link there yet, its builder can be written, and the sentence is
	 * on the page with the anchor as plain text. Dry runs and approval
	 * previews use this so they fail exactly when the insert would.
	 *
	 * @return array|WP_Error {status: ok, url, edit_url, anchor, patch} or {status: unsupported, message, url, edit_url}
	 */
	public static function prepare( $source_id, $target_id, $anchor, $sentence ) {
		$source_id = (int) $source_id;
		$target_id = (int) $target_id;
		$anchor    = trim( (string) $anchor );
		$sentence  = trim( (string) $sentence );
		$source    = get_post( $source_id );
		$target    = get_post( $target_id );

		if ( ! $source || ! $target || $source_id === $target_id || 'publish' !== $target->post_status ) {
			return new WP_Error( 'digispot_link_bad_pages', __( 'That page is no longer available to link to.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		if ( '' === $anchor || '' === $sentence || Digispot_Link_Text::length( $anchor ) > 200 ) {
			return new WP_Error( 'digispot_link_bad_input', __( 'The suggestion is incomplete. Refresh the list and try again.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$hit = Digispot_Link_Text::find( $sentence, $anchor );
		if ( ! $hit ) {
			return new WP_Error( 'digispot_link_bad_input', __( 'The suggestion is incomplete. Refresh the list and try again.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		if ( self::has_edge( $source_id, $target_id ) ) {
			self::flush( $source_id );
			self::flush( $target_id );
			return new WP_Error( 'already_linked', __( 'This page already links there.', 'digispot-ai' ), array( 'status' => 409 ) );
		}

		self::load_fix_engine();
		$url      = (string) get_permalink( $target_id );
		$edit_url = (string) get_edit_post_link( $source_id, 'raw' );
		$adapter  = Digispot_Builder_Registry::instance()->for_post( $source_id );
		if ( ! $adapter->can_write() ) {
			return array(
				'status'   => 'unsupported',
				'message'  => $adapter->readonly_reason(),
				'url'      => $url,
				'edit_url' => $edit_url,
			);
		}

		// The sentence must still be on the page as the owner saw it.
		$present = false;
		$wanted  = Digispot_Link_Text::norm( $sentence );
		foreach ( self::sentences_for( $source_id ) as $s ) {
			if ( Digispot_Link_Text::norm( $s ) === $wanted ) {
				$present = true;
				break;
			}
		}
		if ( ! $present ) {
			self::flush( $source_id );
			return new WP_Error( 'sentence_missing', __( 'That sentence is not on the source page. Use a sentence exactly as the page shows it (see the page\'s link suggestions), or add the link in the editor.', 'digispot-ai' ), array( 'status' => 409, 'url' => $url, 'edit_url' => $edit_url ) );
		}
		$patch = self::locate( $adapter, $source_id, $sentence, $hit, $url );
		if ( ! $patch ) {
			self::flush( $source_id );
			return new WP_Error( 'text_changed', __( 'That sentence has changed since the suggestion was made, or has formatting inside it. Refresh the list, or add the link in the editor.', 'digispot-ai' ), array( 'status' => 409, 'url' => $url, 'edit_url' => $edit_url ) );
		}

		return array(
			'status'   => 'ok',
			'url'      => $url,
			'edit_url' => $edit_url,
			'anchor'   => $hit[1],
			'patch'    => $patch,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Build                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Suggestions from cache when the page, the graph and the dismiss list
	 * are unchanged; otherwise rebuilt.
	 */
	private static function cached( $direction, $post_id, $fresh ) {
		$post = get_post( $post_id );
		$base = array(
			'state'     => 'ready',
			'direction' => $direction,
			'has_gsc'   => self::has_gsc(),
			'rows'      => array(),
		);
		if ( ! $post || 'publish' !== $post->post_status ) {
			$base['state'] = 'not_published';
			return $base;
		}
		$coverage = ( new Digispot_Link_Counter() )->map_coverage();
		if ( empty( $coverage['ready'] ) ) {
			$base['state'] = 'mapping';
			return $base;
		}

		$hints = self::graph_hints();
		$tkey  = 'digispot_lsug_' . ( 'outbound' === $direction ? 'o' : 'i' ) . '_' . $post_id;
		$key   = md5( implode( '|', array( $post->post_modified_gmt, $hints['version'], count( self::dismissed( $post_id ) ), $base['has_gsc'] ? 1 : 0 ) ) );
		if ( ! $fresh ) {
			$hit = get_transient( $tkey );
			if ( is_array( $hit ) && ( $hit['k'] ?? '' ) === $key && isset( $hit['r'] ) ) {
				$base['rows'] = $hit['r'];
				return $base;
			}
		}

		self::$started = microtime( true );
		$base['rows']  = 'outbound' === $direction ? self::build_outbound( $post, $hints ) : self::build_inbound( $post, $hints );
		set_transient( $tkey, array( 'k' => $key, 'r' => $base['rows'] ), self::CACHE_TTL );
		return $base;
	}

	/** @return array[] Outbound rows. */
	private static function build_outbound( WP_Post $post, array $hints ) {
		$source_id = (int) $post->ID;
		$sentences = self::sentences_for( $source_id );
		if ( ! $sentences ) {
			return array();
		}
		$pool = self::target_pool( $source_id, $hints );
		if ( ! $pool ) {
			return array();
		}

		$haystack   = Digispot_Link_Text::norm( implode( ' ', $sentences ) );
		$own_focus  = Digispot_Link_Text::norm( self::split_keywords( get_post_meta( $source_id, '_digispot_focus_keyword', true ) )[0] ?? '' );
		$phrases    = self::phrases_for( $pool );
		$candidates = array();
		foreach ( $phrases as $tid => $list ) {
			$opts = array();
			foreach ( $list as $p ) {
				// Never send the page's own keyword to another page.
				if ( '' !== $own_focus && $p['norm'] === $own_focus ) {
					continue;
				}
				if ( false !== strpos( $haystack, $p['norm'] ) ) {
					$opts[] = $p;
				}
			}
			if ( $opts ) {
				$candidates[ $tid ] = $opts;
			}
		}
		if ( ! $candidates ) {
			return array();
		}

		$candidates = self::drop_unlinkable( $candidates, $source_id );
		$linked     = self::linked_targets( array_keys( $candidates ) );
		$nav        = Digispot_Link_Counter::nav_targets();
		$front      = (int) get_option( 'page_on_front' );
		$src_hint   = $hints['pages'][ $source_id ] ?? null;

		$ranked = array();
		foreach ( $candidates as $tid => $opts ) {
			$h      = $hints['pages'][ $tid ] ?? null;
			$orphan = ! isset( $linked[ $tid ] ) && $tid !== $front && ! in_array( $tid, $nav['ids'], true ) && ! ( $nav['all_pages'] && 'page' === get_post_type( $tid ) );
			$bonus  = ( $src_hint && $h && '' !== (string) $h['c'] && 'c0' !== $h['c'] && $h['c'] === $src_hint['c'] ? 0.3 : 0 )
				+ ( $orphan ? 0.3 : 0 )
				+ ( $h ? (float) $h['a'] / 200 : 0 );
			$ranked[ $tid ] = array(
				'opts'   => $opts,
				'bonus'  => $bonus,
				'orphan' => $orphan,
				'best'   => $opts[0]['score'] + $bonus,
			);
		}
		uasort(
			$ranked,
			static function ( $a, $b ) {
				return $b['best'] <=> $a['best'];
			}
		);

		$rows    = array();
		$used    = array();
		$anchors = array();
		foreach ( $ranked as $tid => $r ) {
			if ( count( $rows ) >= self::MAX_ROWS || self::over_budget() ) {
				break;
			}
			try {
				foreach ( $r['opts'] as $p ) {
					// One page per anchor: two targets for one phrase compete with each other.
					if ( isset( $anchors[ $p['norm'] ] ) ) {
						continue;
					}
					foreach ( $sentences as $si => $s ) {
						if ( isset( $used[ $si ] ) ) {
							continue;
						}
						$hit = Digispot_Link_Text::find( $s, $p['phrase'] );
						if ( ! $hit ) {
							continue;
						}
						$used[ $si ]          = true;
						$anchors[ $p['norm'] ] = true;
						$rows[]               = self::row( $source_id, (int) $tid, (int) $tid, $s, $hit, $p, $r['orphan'], $p['score'] + $r['bonus'] );
						continue 3;
					}
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return self::sort_rows( $rows );
	}

	/** @return array[] Inbound rows. */
	private static function build_inbound( WP_Post $post, array $hints ) {
		$target_id = (int) $post->ID;
		// A page kept out of search gains nothing from more links.
		if ( in_array( $target_id, self::noindex_ids(), true ) ) {
			return array();
		}
		$phrases = self::phrases_for( array( $target_id => true ) )[ $target_id ] ?? array();
		if ( ! $phrases ) {
			return array();
		}
		$sources = self::sources_containing( $target_id, $phrases );
		if ( ! $sources ) {
			return array();
		}

		$linked   = self::linked_targets( array( $target_id ) );
		$nav      = Digispot_Link_Counter::nav_targets();
		$orphan   = ! isset( $linked[ $target_id ] ) && (int) get_option( 'page_on_front' ) !== $target_id && ! in_array( $target_id, $nav['ids'], true ) && ! ( $nav['all_pages'] && 'page' === $post->post_type );
		$tgt_hint = $hints['pages'][ $target_id ] ?? null;

		$rows = array();
		foreach ( $sources as $sid ) {
			if ( self::over_budget() ) {
				break;
			}
			try {
				$sentences = self::sentences_for( $sid );
				if ( ! $sentences ) {
					continue;
				}
				$own = Digispot_Link_Text::norm( self::split_keywords( get_post_meta( $sid, '_digispot_focus_keyword', true ) )[0] ?? '' );
				$hay = Digispot_Link_Text::norm( implode( ' ', $sentences ) );
				foreach ( $phrases as $p ) {
					if ( ( '' !== $own && $p['norm'] === $own ) || false === strpos( $hay, $p['norm'] ) ) {
						continue;
					}
					foreach ( $sentences as $s ) {
						$hit = Digispot_Link_Text::find( $s, $p['phrase'] );
						if ( ! $hit ) {
							continue;
						}
						$h      = $hints['pages'][ $sid ] ?? null;
						$bonus  = ( $tgt_hint && $h && '' !== (string) $h['c'] && 'c0' !== $h['c'] && $h['c'] === $tgt_hint['c'] ? 0.3 : 0 )
							+ ( $orphan ? 0.3 : 0 )
							+ ( $h ? (float) $h['a'] / 200 : 0 );
						$rows[] = self::row( (int) $sid, $target_id, (int) $sid, $s, $hit, $p, $orphan, $p['score'] + $bonus );
						continue 3;
					}
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return array_slice( self::sort_rows( $rows ), 0, self::MAX_ROWS );
	}

	/**
	 * One suggestion row. `title`/`url` describe the other page: the target
	 * for outbound lists, the source for inbound lists.
	 */
	private static function row( $source_id, $target_id, $other_id, $sentence, array $hit, array $p, $orphan, $score ) {
		return array(
			'source_id'    => (int) $source_id,
			'target_id'    => (int) $target_id,
			'title'        => html_entity_decode( get_the_title( $other_id ), ENT_QUOTES, 'UTF-8' ),
			'url'          => (string) get_permalink( $other_id ),
			'anchor'       => $hit[1],
			'sentence'     => $sentence,
			'anchor_start' => (int) $hit[0],
			'reason'       => $p['reason'],
			'orphan'       => (bool) $orphan,
			'score'        => round( (float) $score, 3 ),
		);
	}

	private static function sort_rows( array $rows ) {
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		return $rows;
	}

	private static function over_budget() {
		return self::$started > 0 && microtime( true ) - self::$started > self::TIME_BUDGET;
	}

	/* ------------------------------------------------------------------ */
	/* Pages                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Published pages this source could link to: not itself, not already
	 * linked, not dismissed, not noindex. Above MAX_POOL, keep the source's
	 * topic cluster, then the strongest pages.
	 *
	 * @return array<int, true>
	 */
	private static function target_pool( $source_id, array $hints ) {
		global $wpdb;
		$types = self::post_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ID <> %d ORDER BY post_modified_gmt DESC LIMIT 50000", array_merge( $types, array( $source_id ) ) ) ) );

		$skip = array_flip( array_merge( self::outgoing( $source_id ), self::dismissed( $source_id ), self::noindex_ids() ) );
		$pool = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $skip[ $id ] ) ) {
				$pool[ $id ] = true;
			}
		}

		if ( count( $pool ) > self::MAX_POOL ) {
			$cluster = $hints['pages'][ $source_id ]['c'] ?? '';
			$keep    = array();
			$rest    = array();
			foreach ( array_keys( $pool ) as $id ) {
				$h = $hints['pages'][ $id ] ?? null;
				if ( $h && '' !== (string) $cluster && 'c0' !== $cluster && $h['c'] === $cluster ) {
					$keep[ $id ] = true;
				} else {
					$rest[ $id ] = $h ? (float) $h['a'] : 0.0;
				}
			}
			arsort( $rest );
			foreach ( $rest as $id => $_ ) {
				if ( count( $keep ) >= self::MAX_POOL ) {
					break;
				}
				$keep[ $id ] = true;
			}
			$pool = array_slice( $keep, 0, self::MAX_POOL, true );
		}
		return $pool;
	}

	/**
	 * Pages that may contain one of the target's phrases: an indexed lookup on
	 * the page phrase table, then a text search (the phrase table keeps only
	 * each page's top phrases). Already-linking and dismissing pages are out.
	 *
	 * @return int[]
	 */
	private static function sources_containing( $target_id, array $phrases ) {
		global $wpdb;
		$types = self::post_types();
		$found = array();

		$terms_table = $wpdb->prefix . 'digispot_content_terms';
		if ( Digispot_Database_Helper::table_exists( $terms_table ) ) {
			$where = array();
			$args  = array();
			foreach ( $phrases as $p ) {
				$words = explode( ' ', self::term_norm( $p['phrase'] ) );
				$n     = min( 3, count( $words ) );
				if ( $n < 1 || '' === $words[0] ) {
					continue;
				}
				$where[] = '(n = %d AND term = %s)';
				$args[]  = $n;
				$args[]  = implode( ' ', array_slice( $words, 0, $n ) );
			}
			if ( $where ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
				foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$terms_table} WHERE " . implode( ' OR ', $where ) . ' LIMIT 500', $args ) ) as $id ) {
					$found[ (int) $id ] = true;
				}
			}
		}

		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// Text search (a full scan of post content): only when the phrase table
		// found too few pages, and never on large sites.
		if ( count( $found ) < self::MAX_INBOUND && self::published_count( $types ) <= self::MAX_TEXT_SCAN ) {
			$likes = array();
			$args  = array();
			foreach ( array_slice( $phrases, 0, 8 ) as $p ) {
				$likes[] = 'post_content LIKE %s';
				$args[]  = '%' . $wpdb->esc_like( $p['phrase'] ) . '%';
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
			$sql = "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ID <> %d AND (" . implode( ' OR ', $likes ) . ') ORDER BY post_modified_gmt DESC LIMIT 200';
			foreach ( $wpdb->get_col( $wpdb->prepare( $sql, array_merge( $types, array( $target_id ), $args ) ) ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$found[ (int) $id ] = true;
			}
		}
		unset( $found[ $target_id ] );
		if ( ! $found ) {
			return array();
		}

		// Published, supported type (the phrase table may hold drafts' rows).
		$ids = array_keys( $found );
		$in2 = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ($in2) AND post_status = 'publish' AND post_type IN ($in)", array_merge( $ids, $types ) ) ) );

		$edges_table = $wpdb->prefix . 'digispot_link_edges';
		$already     = Digispot_Database_Helper::table_exists( $edges_table )
			? array_flip( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT source_post_id FROM {$edges_table} WHERE target_post_id = %d", $target_id ) ) ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: array();
		$lang    = self::language( $target_id );
		$out     = array();
		foreach ( $ids as $id ) {
			if ( isset( $already[ $id ] ) || in_array( $target_id, self::dismissed( $id ), true ) ) {
				continue;
			}
			// A page in another language never links across.
			if ( '' !== $lang && self::language( $id ) !== $lang ) {
				continue;
			}
			$out[] = $id;
			if ( count( $out ) >= self::MAX_INBOUND ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Remove targets a link should not point at: pages in another language
	 * and pages whose address redirects elsewhere.
	 */
	private static function drop_unlinkable( array $candidates, $source_id ) {
		$lang      = self::language( $source_id );
		$redirects = self::redirected_paths();
		foreach ( array_keys( $candidates ) as $tid ) {
			if ( '' !== $lang && self::language( $tid ) !== $lang ) {
				unset( $candidates[ $tid ] );
				continue;
			}
			if ( $redirects ) {
				$path = self::path_key( (string) get_permalink( $tid ) );
				if ( isset( $redirects[ $path ] ) ) {
					unset( $candidates[ $tid ] );
				}
			}
		}
		return $candidates;
	}

	/** Published pages of the given types. */
	private static function published_count( array $types ) {
		$n = 0;
		foreach ( $types as $t ) {
			$counts = wp_count_posts( $t );
			$n     += isset( $counts->publish ) ? (int) $counts->publish : 0;
		}
		return $n;
	}

	/** Post language on multilingual sites, '' elsewhere. */
	private static function language( $post_id ) {
		return class_exists( 'Digispot_Multilingual' ) ? Digispot_Multilingual::post_language( (int) $post_id ) : '';
	}

	/** @return array<string, true> Active exact-match redirect sources, as path keys. */
	private static function redirected_paths() {
		global $wpdb;
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$memo  = array();
		$table = $wpdb->prefix . 'digispot_redirects';
		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return $memo;
		}
		foreach ( $wpdb->get_col( "SELECT old_url FROM {$table} WHERE status = 'active' AND match_type = 'exact' LIMIT 5000" ) as $old ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$memo[ self::path_key( (string) $old ) ] = true;
		}
		return $memo;
	}

	private static function path_key( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return strtolower( trim( $path, '/' ) );
	}

	/** @return int[] Pages marked noindex in Digispot. */
	private static function noindex_ids() {
		global $wpdb;
		static $memo = null;
		if ( null === $memo ) {
			$memo = array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_digispot_meta_robots' AND (meta_value LIKE '%noindex%' OR meta_value LIKE '%none%')" ) );
		}
		return $memo;
	}

	/** @return int[] Targets the source already links to. */
	private static function outgoing( $source_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_link_edges';
		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return array();
		}
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT target_post_id FROM {$table} WHERE source_post_id = %d", $source_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function has_edge( $source_id, $target_id ) {
		return in_array( (int) $target_id, self::outgoing( $source_id ), true );
	}

	/** @return array<int, true> Of the given pages, those with at least one inbound link. */
	private static function linked_targets( array $ids ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_link_edges';
		if ( ! $ids || ! Digispot_Database_Helper::table_exists( $table ) ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
		return array_fill_keys( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT target_post_id FROM {$table} WHERE target_post_id IN ($in)", array_map( 'intval', $ids ) ) ) ), true );
	}

	/** Site Graph types, minus ones kept out of site search (builder templates, kits). */
	private static function post_types() {
		$types = class_exists( 'Digispot_Graph_Builder' ) ? Digispot_Graph_Builder::post_types() : array( 'post', 'page' );
		$types = array_values(
			array_filter(
				$types,
				static function ( $t ) {
					$obj = get_post_type_object( $t );
					return $obj && empty( $obj->exclude_from_search );
				}
			)
		);
		return $types ? $types : array( 'post', 'page' );
	}

	/* ------------------------------------------------------------------ */
	/* Phrases                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Anchor phrases per target, best first.
	 *
	 * @param array<int, true> $pool Target ids as keys.
	 * @return array<int, array[]> id => [{phrase, norm, weight, words, reason, score}]
	 */
	private static function phrases_for( array $pool ) {
		global $wpdb;
		$ids = array_map( 'intval', array_keys( $pool ) );
		if ( ! $ids ) {
			return array();
		}
		$raw = array();
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE ID IN ($in)", $chunk ), ARRAY_A );
			foreach ( $rows as $r ) {
				$raw[ (int) $r['ID'] ]['title'] = (string) $r['post_title'];
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
			$meta = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_digispot_focus_keyword','_digispot_secondary_keywords') AND post_id IN ($in)", $chunk ), ARRAY_A );
			foreach ( $meta as $m ) {
				$raw[ (int) $m['post_id'] ][ $m['meta_key'] ] = $m['meta_value'];
			}
		}

		$gsc  = self::gsc_queries();
		$site = Digispot_Link_Text::norm( get_bloginfo( 'name' ) );
		$out  = array();
		foreach ( $raw as $id => $r ) {
			$list  = array();
			$focus = self::split_keywords( $r['_digispot_focus_keyword'] ?? '' );
			foreach ( $focus as $i => $kw ) {
				self::add_phrase( $list, $kw, 0 === $i ? self::W_FOCUS : self::W_SECONDARY, 'focus_keyword', 0 === $i );
			}
			$secondary = maybe_unserialize( $r['_digispot_secondary_keywords'] ?? '' );
			if ( is_string( $secondary ) && '' !== $secondary ) {
				$decoded   = json_decode( $secondary, true );
				$secondary = is_array( $decoded ) ? $decoded : explode( ',', $secondary );
			}
			foreach ( (array) $secondary as $kw ) {
				self::add_phrase( $list, (string) $kw, self::W_SECONDARY, 'focus_keyword', false );
			}
			if ( $gsc ) {
				$key   = self::gsc_key( $id );
				$about = self::topic_words( ( $r['title'] ?? '' ) . ' ' . get_post_field( 'post_name', $id ) . ' ' . implode( ' ', $focus ) );
				foreach ( $gsc[ $key ] ?? array() as $q ) {
					// A query that shares no word with the page's title, address or
					// keyword is usually the business name or a stray match.
					if ( array_intersect_key( self::topic_words( $q ), $about ) ) {
						self::add_phrase( $list, $q, self::W_QUERY, 'ranks_for_query', false );
					}
				}
			}
			$title = self::title_phrase( $r['title'] ?? '', $site );
			if ( '' !== $title ) {
				self::add_phrase( $list, $title, self::W_TITLE, 'title', false );
			}
			if ( $list ) {
				usort(
					$list,
					static function ( $a, $b ) {
						return $b['score'] <=> $a['score'] ?: $b['words'] <=> $a['words'];
					}
				);
				$out[ $id ] = $list;
			}
		}
		return $out;
	}

	/**
	 * Add a phrase when it is 2–6 words, or one word of 5+ characters that
	 * is the page's exact focus keyword. Duplicates keep the higher weight.
	 */
	private static function add_phrase( array &$list, $phrase, $weight, $reason, $is_focus ) {
		$phrase = trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $phrase ), ENT_QUOTES, 'UTF-8' ) ) );
		$phrase = trim( $phrase, " \t.,;:!?\"'“”‘’()" );
		if ( '' === $phrase ) {
			return;
		}
		$words = Digispot_Link_Text::word_count( $phrase );
		if ( $words > 6 || ( 1 === $words && ( ! $is_focus || Digispot_Link_Text::length( $phrase ) < 5 ) ) ) {
			return;
		}
		$norm = Digispot_Link_Text::norm( $phrase );
		foreach ( $list as $p ) {
			if ( $p['norm'] === $norm ) {
				return;
			}
		}
		$list[] = array(
			'phrase' => $phrase,
			'norm'   => $norm,
			'weight' => $weight,
			'words'  => $words,
			'reason' => $reason,
			'score'  => $weight * ( 1 + 0.1 * $words ),
		);
	}

	/** Words of 4+ characters, lower-cased, trailing "s" folded. */
	private static function topic_words( $text ) {
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', Digispot_Link_Text::norm( $text ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( Digispot_Link_Text::length( $w ) >= 4 ) {
				$out[ rtrim( $w, 's' ) ] = true;
			}
		}
		return $out;
	}

	/** A focus keyword field may hold several comma-separated keywords. */
	private static function split_keywords( $value ) {
		$value = is_string( $value ) ? $value : '';
		return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
	}

	/** Title before any subtitle separator, without the site name. */
	private static function title_phrase( $title, $site ) {
		$title = html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' );
		foreach ( preg_split( '/\s+[|–—-]\s+|:\s+/u', $title ) as $part ) {
			$part = trim( $part );
			if ( '' !== $part && Digispot_Link_Text::norm( $part ) !== $site ) {
				return $part;
			}
		}
		return '';
	}

	/** Phrase-table normalisation (same rule the content layer stores terms with). */
	private static function term_norm( $s ) {
		if ( ! class_exists( 'Digispot_Keyword_Demand' ) && defined( 'DIGISPOT_AI_PLUGIN_DIR' ) && file_exists( DIGISPOT_AI_PLUGIN_DIR . 'includes/cloud/class-keyword-demand.php' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/cloud/class-keyword-demand.php';
		}
		return class_exists( 'Digispot_Keyword_Demand' ) ? Digispot_Keyword_Demand::normalize( $s ) : Digispot_Link_Text::norm( $s );
	}

	/* ------------------------------------------------------------------ */
	/* Search Console                                                      */
	/* ------------------------------------------------------------------ */

	private static function has_gsc() {
		global $wpdb;
		static $memo = null;
		if ( null === $memo ) {
			$table = $wpdb->prefix . 'digispot_gsc_query_daily';
			$memo  = Digispot_Database_Helper::table_exists( $table ) && (bool) $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $memo;
	}

	/**
	 * Top queries per Search Console page key over the last 28 days of data:
	 * by clicks, at least QUERY_MIN_IMPR impressions, skipping queries that
	 * many pages earn (brand or navigation noise). Cached until the next sync.
	 *
	 * @return array<string, string[]>
	 */
	private static function gsc_queries() {
		global $wpdb;
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$memo = array();
		if ( ! self::has_gsc() ) {
			return $memo;
		}
		$table = $wpdb->prefix . 'digispot_gsc_query_daily';
		$range = $wpdb->get_row( "SELECT MAX(metric_date) AS hi, MAX(synced_at) AS s FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( empty( $range['hi'] ) ) {
			return $memo;
		}
		$key    = md5( $range['hi'] . '|' . $range['s'] );
		$cached = get_transient( 'digispot_lsug_gsc' );
		if ( is_array( $cached ) && ( $cached['k'] ?? '' ) === $key && is_array( $cached['m'] ?? null ) ) {
			return $memo = $cached['m'];
		}

		$since = gmdate( 'Y-m-d', strtotime( $range['hi'] . ' 00:00:00 UTC' ) - 27 * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT page_key, query, SUM(clicks) AS c, SUM(impressions) AS i FROM {$table} WHERE metric_date >= %s GROUP BY page_key, query ORDER BY c DESC, i DESC LIMIT 20000", $since ),
			ARRAY_N
		);
		$pages_per_query = array();
		foreach ( $rows as $r ) {
			$q = Digispot_Link_Text::norm( $r[1] );
			$pages_per_query[ $q ][ $r[0] ] = true;
		}
		$total = max( 1, (int) wp_count_posts( 'page' )->publish + (int) wp_count_posts( 'post' )->publish );
		$brand = Digispot_Link_Text::norm( get_bloginfo( 'name' ) );
		foreach ( $rows as $r ) {
			if ( (int) $r[3] < self::QUERY_MIN_IMPR ) {
				continue;
			}
			$q     = Digispot_Link_Text::norm( $r[1] );
			$count = count( $pages_per_query[ $q ] ?? array() );
			if ( $count > 50 || ( $count > 2 && $count > 0.2 * $total ) || self::is_brand( $q, $brand ) ) {
				continue;
			}
			if ( count( $memo[ $r[0] ] ?? array() ) < self::QUERIES_PER_PAGE && ! in_array( $q, $memo[ $r[0] ] ?? array(), true ) ) {
				$memo[ $r[0] ][] = $q;
			}
		}
		set_transient( 'digispot_lsug_gsc', array( 'k' => $key, 'm' => $memo ), HOUR_IN_SECONDS );
		return $memo;
	}

	/** A search for the business name says nothing about one page's topic. */
	private static function is_brand( $query, $brand ) {
		if ( '' === $brand ) {
			return false;
		}
		return false !== strpos( $query, $brand ) || false !== strpos( $brand, $query );
	}

	private static function gsc_key( $post_id ) {
		if ( ! class_exists( 'Digispot_URL_Utils' ) && defined( 'DIGISPOT_AI_PLUGIN_DIR' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/google-services/class-url-utils.php';
		}
		return Digispot_URL_Utils::get_slug_key( (string) get_permalink( $post_id ) );
	}

	/* ------------------------------------------------------------------ */
	/* Text                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Sentences of a page's rendered content a link could go into. Cached per
	 * page until it is modified.
	 *
	 * @return string[]
	 */
	private static function sentences_for( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}
		$tkey = 'digispot_lsug_t_' . (int) $post_id;
		$hit  = get_transient( $tkey );
		if ( is_array( $hit ) && ( $hit['m'] ?? '' ) === $post->post_modified_gmt && isset( $hit['s'] ) ) {
			return $hit['s'];
		}
		if ( ! class_exists( 'Digispot_Audit_Source' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-source.php';
		}
		$html      = ( new Digispot_Audit_Source( (int) $post_id ) )->content_html();
		$sentences = Digispot_Link_Text::sentences( Digispot_Link_Text::paragraphs( (string) $html ) );
		set_transient( $tkey, array( 'm' => $post->post_modified_gmt, 's' => $sentences ), HOUR_IN_SECONDS );
		return $sentences;
	}

	/**
	 * Find a literal fragment around the anchor that occurs exactly once in
	 * the page's stored content, outside links and headings, and return the
	 * patch that wraps the anchor in a link. Tries more context words, then
	 * the stored forms of typographic quotes and ampersands.
	 *
	 * @param Digispot_Builder_Adapter $adapter  Writer for the page.
	 * @param int                      $post_id  Source page.
	 * @param string                   $sentence Sentence (plain text).
	 * @param array                    $hit      [char offset, matched anchor].
	 * @param string                   $url      Link target.
	 * @return array|null {find, replace, expect_count}
	 */
	private static function locate( $adapter, $post_id, $sentence, array $hit, $url ) {
		$anchor = $hit[1];
		$left   = Digispot_Link_Text::substr( $sentence, 0, $hit[0] );
		$right  = Digispot_Link_Text::substr( $sentence, $hit[0] + Digispot_Link_Text::length( $anchor ) );
		$lw     = preg_split( '/(?<=\s)(?=\S)/u', $left );
		$rw     = preg_split( '/(?<=\S)(?=\s)/u', $right );
		$lw     = ( '' === $left ) ? array() : $lw;
		$rw     = ( '' === $right ) ? array() : $rw;

		$steps = array( array( 0, 0 ), array( 0, 1 ), array( 1, 0 ), array( 1, 1 ), array( 2, 1 ), array( 1, 2 ), array( 2, 2 ), array( 3, 3 ), array( 5, 5 ), array( 99, 99 ) );
		$forms = array(
			static function ( $s ) {
				return $s;
			},
			static function ( $s ) {
				return str_replace( array( '’', '‘', '“', '”', '–', '—', '…' ), array( "'", "'", '"', '"', '-', '-', '...' ), $s );
			},
			static function ( $s ) {
				return str_replace( array( '&', '’', '‘', '“', '”', '–', '—' ), array( '&amp;', '&#8217;', '&#8216;', '&#8220;', '&#8221;', '&#8211;', '&#8212;' ), $s );
			},
			static function ( $s ) {
				return str_replace( '&', '&amp;', str_replace( array( '’', '‘', '“', '”', '–', '—', '…' ), array( "'", "'", '"', '"', '-', '-', '...' ), $s ) );
			},
		);
		$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
		$core    = 'core' === $adapter->id();
		$seen    = array();

		foreach ( $steps as $step ) {
			$l = implode( '', array_slice( $lw, max( 0, count( $lw ) - $step[0] ) ) );
			$r = implode( '', array_slice( $rw, 0, $step[1] ) );
			foreach ( $forms as $form ) {
				$find = $form( $l ) . $form( $anchor ) . $form( $r );
				// Plain text only: markup or shortcode brackets could land the link in an attribute.
				if ( isset( $seen[ $find ] ) || '' === trim( $find ) || strpbrk( $find, '<>[]' ) ) {
					continue;
				}
				$seen[ $find ] = true;
				$replace       = $form( $l ) . '<a href="' . esc_url( $url ) . '">' . $form( $anchor ) . '</a>' . $form( $r );
				$patch         = array( 'find' => $find, 'replace' => $replace, 'expect_count' => 1 );
				try {
					$dry = $adapter->patch_text( (int) $post_id, array( $patch ), true );
				} catch ( \Throwable $e ) {
					continue;
				}
				if ( 'applied' !== ( $dry['status'] ?? '' ) ) {
					continue;
				}
				if ( $core && self::inside_excluded( $content, $find ) ) {
					continue;
				}
				return $patch;
			}
		}
		return null;
	}

	/** Whether the first occurrence of $find in raw content sits inside a link, heading, button or code. */
	private static function inside_excluded( $content, $find ) {
		$pos = strpos( $content, $find );
		if ( false === $pos ) {
			return true;
		}
		$prefix = substr( $content, 0, $pos );
		// Inside a tag's attributes (alt="…") or a shortcode's ([button text="…"]).
		$lt = strrpos( $prefix, '<' );
		$ls = strrpos( $prefix, '[' );
		$gt = strrpos( $prefix, '>' );
		$rs = strrpos( $prefix, ']' );
		if ( ( false !== $lt && ( false === $gt || $lt > $gt ) ) || ( false !== $ls && ( false === $rs || $ls > $rs ) ) ) {
			return true;
		}
		$tokens = Digispot_Link_Text::tokens( substr( $content, 0, $pos ) . 'x' );
		$last   = end( $tokens );
		return $last ? (bool) $last['excluded'] : false;
	}

	/* ------------------------------------------------------------------ */
	/* Graph hints                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Cluster and authority per page from the cached Site Graph (never builds
	 * the graph; a site that has not opened it simply gets no bonus).
	 *
	 * @return array{version: string, pages: array<int, array{c: string, a: float}>}
	 */
	private static function graph_hints() {
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$memo  = array( 'version' => '', 'pages' => array() );
		$entry = defined( 'DIGISPOT_GRAPH_OPTION' ) ? get_option( DIGISPOT_GRAPH_OPTION ) : false;
		if ( ! is_array( $entry ) || empty( $entry['version'] ) ) {
			return $memo;
		}
		$memo['version'] = (string) $entry['version'];
		$cached          = get_transient( 'digispot_lsug_hints' );
		if ( is_array( $cached ) && ( $cached['v'] ?? '' ) === $memo['version'] && is_array( $cached['p'] ?? null ) ) {
			$memo['pages'] = $cached['p'];
			return $memo;
		}
		if ( ! isset( $entry['z'] ) && ! isset( $entry['json'] ) ) {
			$entry = get_transient( defined( 'DIGISPOT_GRAPH_BIG_TRANSIENT' ) ? DIGISPOT_GRAPH_BIG_TRANSIENT : 'digispot_graph_big' );
		}
		$data = is_array( $entry ) && function_exists( 'digispot_graph_unpack' ) ? json_decode( digispot_graph_unpack( $entry ), true ) : null;
		foreach ( is_array( $data ) ? (array) ( $data['nodes'] ?? array() ) : array() as $n ) {
			if ( 'page' === ( $n['type'] ?? '' ) && ! empty( $n['post_id'] ) ) {
				$memo['pages'][ (int) $n['post_id'] ] = array(
					'c' => (string) ( $n['cluster'] ?? '' ),
					'a' => (float) ( $n['authority'] ?? 0 ),
				);
			}
		}
		set_transient( 'digispot_lsug_hints', array( 'v' => $memo['version'], 'p' => $memo['pages'] ), DAY_IN_SECONDS );
		return $memo;
	}

	/** The fix engine is not loaded on most requests. */
	private static function load_fix_engine() {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fixplan-builder.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/builders/class-builder-registry.php';
	}
}
