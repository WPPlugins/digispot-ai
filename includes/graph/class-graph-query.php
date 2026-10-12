<?php
/**
 * Site Graph read contract for agents (MCP abilities) and REST.
 *
 * One query layer, one contract, so the B13 MCP work and P1 reuse it as-is:
 *  - Summary first: nothing here returns the whole graph; callers drill down.
 *  - Keyset cursor pagination on every list: input `limit` (default 20,
 *    max 50) and `cursor`; output {items, next_cursor, total, truncated,
 *    graph_version, generated_at, tier[, coverage]}. The cursor is base64 of
 *    {v: graph_version, k: sort key of the last item, id: last id} over a
 *    stable sort (e.g. authority DESC, post_id ASC). No offsets. A cursor from
 *    an older build returns `digispot_graph_stale_cursor` (409).
 *  - `fields` selects from a per-resource whitelist; defaults are compact.
 *  - Each response stays under MAX_BYTES: fields are trimmed before rows.
 *
 * Today the rows come from the cached payload arrays. In P1 the internals
 * switch to bounded SQL on digispot_graph_nodes / digispot_graph_edges with
 * the same keyset (index (cluster_id, authority, id)); the contract, the
 * cursor format and `graph_version` (then the rebuild_id) stay unchanged.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Graph_Query {

	const DEFAULT_LIMIT = 20;
	const MAX_LIMIT     = 50;
	const MAX_BYTES     = 40000;

	/** Page fields an agent may ask for; PAGE_DEFAULT is what it gets unasked. */
	const PAGE_FIELDS = array( 'id', 'title', 'url', 'target', 'cluster', 'cluster_id', 'authority', 'post_id', 'grade', 'score', 'clicks', 'inbound', 'outbound', 'flags', 'focus', 'top_query' );
	const PAGE_DEFAULT = array( 'id', 'title', 'url', 'target', 'cluster', 'cluster_id', 'authority' );

	/** @var array */
	private $data;
	/** @var string */
	private $version;
	/** @var array<string,array> page node id => node */
	private $pages = array();
	/** @var array<string,array> cluster id => cluster */
	private $clusters = array();
	/** @var array<string,string> query node id => query */
	private $queries = array();
	/** @var array<string,string>|null page node id => query with the most clicks (memo) */
	private $top_queries = null;

	public function __construct( array $data, $version ) {
		$this->data    = $data;
		$this->version = (string) $version;
		foreach ( $data['nodes'] ?? array() as $n ) {
			if ( 'page' === ( $n['type'] ?? '' ) ) {
				$this->pages[ $n['id'] ] = $n;
			} elseif ( 'query' === ( $n['type'] ?? '' ) ) {
				$this->queries[ $n['id'] ] = (string) $n['label'];
			}
		}
		foreach ( $data['clusters'] ?? array() as $c ) {
			$this->clusters[ $c['id'] ] = $c;
		}
	}

	/**
	 * Entry point for REST and abilities.
	 *
	 * @param string $resource summary|pages|opportunities|links|coverage|cluster|page.
	 * @param array  $args     Validated-by-schema input.
	 * @return array|WP_Error
	 */
	public static function run( $resource, array $args = array() ) {
		try {
			$graph = digispot_graph_get();
			$q     = new self( $graph['data'], $graph['version'] );
			switch ( $resource ) {
				case 'summary':
					return $q->summary();
				case 'pages':
					return $q->pages( $args );
				case 'opportunities':
					return $q->opportunities( $args );
				case 'links':
					return $q->link_targets( $args );
				case 'coverage':
					return $q->coverage( $args );
				case 'cluster':
					return $q->cluster( $args );
				case 'page':
					return $q->page( $args );
			}
			return new WP_Error( 'digispot_graph_bad_resource', __( 'Unknown Site Graph resource.', 'digispot-ai' ), array( 'status' => 400 ) );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error( 'Site Graph query failed: ' . $e->getMessage() );
			}
			return new WP_Error( 'digispot_graph_failed', __( 'The site graph could not be read. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Resources                                                          */
	/* ------------------------------------------------------------------ */

	/** Counts + cluster index. Never nodes or links. */
	public function summary() {
		$ins      = $this->data['insights'] ?? array();
		$clusters = array();
		foreach ( array_slice( $this->data['clusters'] ?? array(), 0, self::MAX_LIMIT ) as $c ) {
			$clusters[] = array(
				'id'         => $c['id'],
				'label'      => $c['label'],
				'keywords'   => array_slice( $c['keywords'] ?? array(), 0, 4 ),
				'pages'      => (int) $c['size'],
				'pillar'     => $c['pillar_title'] ?? null,
				'clicks'     => (int) $c['clicks'],
				'head_query' => $c['head_query'] ?? null,
			);
		}
		return $this->envelope(
			array(
				'kpis'     => array(
					'pages'                   => count( $this->pages ),
					'clusters'                => count( array_filter( array_keys( $this->clusters ), static function ( $id ) { return 'c0' !== $id; } ) ),
					'internal_links'          => (int) ( $this->data['stats']['by_relation']['links_to'] ?? 0 ),
					'orphans'                 => (int) ( $this->data['counts']['orphans'] ?? count( $ins['orphans'] ?? array() ) ),
					'clusters_without_pillar' => count( $ins['no_pillar_clusters'] ?? array() ),
					'keyword_mismatches'      => count( $ins['declared_vs_actual'] ?? array() ),
					'competing_pairs'         => count( $ins['cannibal_pairs'] ?? array() ),
					'link_opportunities'      => count( $ins['link_candidates'] ?? array() ),
				),
				'has_search_data' => ! empty( $this->data['has_gsc'] ),
				'search_window_days' => (int) ( $this->data['window_days'] ?? 0 ),
				'clusters' => $clusters,
				'clusters_total' => count( $this->clusters ),
			)
		);
	}

	/** Paged pages list; filters cluster_id, flag, min_clicks. Sort authority DESC, post_id ASC. */
	public function pages( array $args ) {
		$flag  = (string) ( $args['flag'] ?? '' );
		$min   = (int) ( $args['min_clicks'] ?? 0 );
		$cid   = (string) ( $args['cluster_id'] ?? '' );
		$mism  = $this->set_of( 'declared_vs_actual', 'page' );
		$rows  = array();
		foreach ( $this->pages as $p ) {
			if ( '' !== $cid && ( $p['cluster'] ?? '' ) !== $cid ) {
				continue;
			}
			if ( $min > 0 && (int) $p['clicks'] < $min ) {
				continue;
			}
			$flags = $this->flags( $p, $mism );
			if ( '' !== $flag && ! in_array( $flag, $flags, true ) ) {
				continue;
			}
			$rows[] = $this->page_row( $p, $flags );
		}
		return $this->paginate( $rows, 'authority', $args, self::PAGE_FIELDS, self::PAGE_DEFAULT );
	}

	/** Opportunities of one type, optional cluster filter. */
	public function opportunities( array $args ) {
		$type = (string) ( $args['type'] ?? 'orphan' );
		$cid  = (string) ( $args['cluster_id'] ?? '' );
		$ins  = $this->data['insights'] ?? array();
		$rows = array();
		$in_cluster = function ( $page_id ) use ( $cid ) {
			return '' === $cid || ( $this->pages[ $page_id ]['cluster'] ?? '' ) === $cid;
		};
		switch ( $type ) {
			case 'orphan':
				foreach ( $ins['orphans'] ?? array() as $o ) {
					if ( $in_cluster( $o['page'] ) ) {
						$rows[] = array( 'id' => $o['page'], 'title' => $o['title'], 'url' => $this->url( $o['page'] ), 'cluster' => $o['cluster'], 'clicks' => (int) $o['clicks'], 'why' => __( 'No other page links here.', 'digispot-ai' ) );
					}
				}
				return $this->paginate( $rows, 'clicks', $args, array( 'id', 'title', 'url', 'cluster', 'clicks', 'why' ), array( 'id', 'title', 'url', 'clicks' ) );
			case 'pillar':
				foreach ( $ins['no_pillar_clusters'] ?? array() as $c ) {
					if ( '' === $cid || $c['cluster'] === $cid ) {
						$cl     = $this->clusters[ $c['cluster'] ] ?? array();
						$rows[] = array( 'id' => $c['cluster'], 'title' => $c['label'], 'pages' => (int) $c['size'], 'candidate' => $cl['pillar_candidate_title'] ?? null, 'candidate_id' => $cl['pillar_candidate'] ?? null );
					}
				}
				return $this->paginate( $rows, 'pages', $args, array( 'id', 'title', 'pages', 'candidate', 'candidate_id' ), array( 'id', 'title', 'pages', 'candidate' ) );
			case 'mismatch':
				foreach ( $ins['declared_vs_actual'] ?? array() as $d ) {
					if ( $in_cluster( $d['page'] ) ) {
						$rows[] = array( 'id' => $d['page'], 'title' => $d['title'], 'url' => $this->url( $d['page'] ), 'focus' => $d['focus'], 'earns' => $d['top_queries'], 'clicks' => (int) $d['clicks'] );
					}
				}
				return $this->paginate( $rows, 'clicks', $args, array( 'id', 'title', 'url', 'focus', 'earns', 'clicks' ), array( 'id', 'title', 'focus', 'earns' ) );
			case 'competing':
				foreach ( $ins['cannibal_pairs'] ?? array() as $c ) {
					if ( $in_cluster( $c['a'] ) || $in_cluster( $c['b'] ) ) {
						$rows[] = array( 'id' => $c['query'] . '|' . $c['a'], 'query' => $c['query'], 'a' => $c['a'], 'a_title' => $c['a_title'], 'b' => $c['b'], 'b_title' => $c['b_title'], 'impressions' => (int) $c['impressions'] );
					}
				}
				return $this->paginate( $rows, 'impressions', $args, array( 'id', 'query', 'a', 'a_title', 'b', 'b_title', 'impressions' ), array( 'query', 'a_title', 'b_title', 'impressions' ) );
			case 'link':
				foreach ( $ins['link_candidates'] ?? array() as $l ) {
					if ( $in_cluster( $l['from'] ) || $in_cluster( $l['to'] ) ) {
						// Post ids for add-internal-link (source_id/target_id). The graph has no
						// sentence: get it from link-targets or the page content.
						$source_id = 0 === strpos( $l['from'], 'page:' ) ? (int) substr( $l['from'], 5 ) : 0;
						$target_id = 0 === strpos( $l['to'], 'page:' ) ? (int) substr( $l['to'], 5 ) : 0;
						$rows[]    = array( 'id' => $l['from'] . '>' . $l['to'], 'from' => $l['from'], 'from_title' => $l['from_title'], 'to' => $l['to'], 'to_title' => $l['to_title'], 'anchor' => $l['anchor'] ?? null, 'score' => (float) $l['score'], 'source_id' => $source_id, 'target_id' => $target_id );
					}
				}
				return $this->paginate( $rows, 'score', $args, array( 'id', 'from', 'from_title', 'to', 'to_title', 'anchor', 'score', 'source_id', 'target_id' ), array( 'source_id', 'target_id', 'from_title', 'to_title', 'anchor', 'score' ) );
		}
		return new WP_Error( 'digispot_graph_bad_type', __( 'Unknown opportunity type.', 'digispot-ai' ), array( 'status' => 400 ) );
	}

	/**
	 * Where a page (post_id) or a new piece of content (keywords) should link
	 * to, and which pages should link to it, with anchors.
	 */
	public function link_targets( array $args ) {
		$rows = array();
		$pid  = isset( $args['post_id'] ) ? 'page:' . (int) $args['post_id'] : '';
		if ( '' !== $pid && isset( $this->pages[ $pid ] ) ) {
			$out = $this->neighbour_ids( $pid, 'out' );
			$inn = $this->neighbour_ids( $pid, 'in' );
			foreach ( $this->data['insights']['link_candidates'] ?? array() as $l ) {
				if ( $l['from'] === $pid && ! isset( $out[ $l['to'] ] ) ) {
					$rows[ 'to' . $l['to'] ] = array( 'id' => $l['to'], 'direction' => 'link_to', 'title' => $l['to_title'], 'url' => $this->url( $l['to'] ), 'anchor' => $l['anchor'] ?? $l['to_title'], 'score' => (float) $l['score'] );
				} elseif ( $l['to'] === $pid && ! isset( $inn[ $l['from'] ] ) ) {
					$rows[ 'from' . $l['from'] ] = array( 'id' => $l['from'], 'direction' => 'link_from', 'title' => $l['from_title'], 'url' => $this->url( $l['from'] ), 'anchor' => $this->pages[ $pid ]['focus'] ?? $this->pages[ $pid ]['label'], 'score' => (float) $l['score'] );
				}
			}
			// The cluster pillar and strongest members, when not linked yet.
			$cid = $this->pages[ $pid ]['cluster'] ?? '';
			foreach ( $this->pages as $p ) {
				if ( $p['id'] === $pid || ( $p['cluster'] ?? '' ) !== $cid || 'c0' === $cid || isset( $out[ $p['id'] ] ) || isset( $rows[ 'to' . $p['id'] ] ) ) {
					continue;
				}
				$rows[ 'to' . $p['id'] ] = array( 'id' => $p['id'], 'direction' => 'link_to', 'title' => $p['label'], 'url' => $p['url'], 'anchor' => $p['focus'] ?? $p['label'], 'score' => round( 0.2 + (float) $p['authority'] / 200, 3 ) );
			}
		} elseif ( ! empty( $args['keywords'] ) ) {
			foreach ( $this->match_pages( (string) $args['keywords'] ) as $m ) {
				$rows[] = array( 'id' => $m['id'], 'direction' => 'link_to', 'title' => $m['title'], 'url' => $m['url'], 'anchor' => (string) $args['keywords'], 'score' => $m['score'] );
			}
		} else {
			return new WP_Error( 'digispot_graph_bad_input', __( 'Give a post_id or keywords.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		return $this->paginate( array_values( $rows ), 'score', $args, array( 'id', 'direction', 'title', 'url', 'anchor', 'score' ), array( 'id', 'direction', 'title', 'anchor' ) );
	}

	/** Does the site already cover a topic? Matching pages, their cluster and pillar. */
	public function coverage( array $args ) {
		$topic = trim( (string) ( $args['topic'] ?? '' ) );
		if ( '' === $topic ) {
			return new WP_Error( 'digispot_graph_bad_input', __( 'Give a topic.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$rows = array();
		foreach ( $this->match_pages( $topic ) as $m ) {
			$c      = $this->clusters[ $m['cluster'] ] ?? array();
			$rows[] = $m + array(
				'cluster_label' => $c['label'] ?? null,
				'pillar'        => $c['pillar_title'] ?? null,
			);
		}
		$result = $this->paginate( $rows, 'score', $args, array( 'id', 'title', 'url', 'cluster', 'cluster_label', 'pillar', 'best_query', 'matched_on', 'score' ), array( 'id', 'title', 'url', 'cluster_label', 'best_query', 'score' ) );
		if ( ! is_wp_error( $result ) ) {
			$result['covered'] = ! empty( $rows ) && $rows[0]['score'] >= 0.6;
		}
		return $result;
	}

	/** One cluster: pillar, head query, link counts, and its pages (paged). */
	public function cluster( array $args ) {
		$cid = (string) ( $args['cluster_id'] ?? '' );
		if ( ! isset( $this->clusters[ $cid ] ) ) {
			return new WP_Error( 'digispot_graph_not_found', __( 'No cluster with that id. Call site-graph-summary for the list.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		$c      = $this->clusters[ $cid ];
		$pages  = $this->pages( array_merge( $args, array( 'cluster_id' => $cid ) ) );
		if ( is_wp_error( $pages ) ) {
			return $pages;
		}
		$inside = array();
		foreach ( $this->pages as $p ) {
			if ( ( $p['cluster'] ?? '' ) === $cid ) {
				$inside[ $p['id'] ] = true;
			}
		}
		$links = array( 'inside' => 0, 'in' => 0, 'out' => 0 );
		foreach ( $this->data['links'] ?? array() as $l ) {
			if ( 'links_to' !== $l['relation'] ) {
				continue;
			}
			$s = isset( $inside[ $l['source'] ] );
			$t = isset( $inside[ $l['target'] ] );
			if ( $s && $t ) {
				++$links['inside'];
			} elseif ( $s ) {
				++$links['out'];
			} elseif ( $t ) {
				++$links['in'];
			}
		}
		$pages['cluster'] = array(
			'id'               => $cid,
			'label'            => $c['label'],
			// Why these pages are together: what they target in common.
			'keywords'         => $c['keywords'] ?? array(),
			'pages'            => (int) $c['size'],
			'pillar'           => $c['pillar_title'] ?? null,
			'pillar_candidate' => empty( $c['pillar'] ) ? ( $c['pillar_candidate_title'] ?? null ) : null,
			'head_query'       => $c['head_query'] ?? null,
			'clicks'           => (int) $c['clicks'],
			'links'            => $links,
		);
		return $pages;
	}

	/** One page: flags, focus keyword status, queries, and its links (paged). */
	public function page( array $args ) {
		$pid = 'page:' . (int) ( $args['post_id'] ?? 0 );
		if ( ! isset( $this->pages[ $pid ] ) ) {
			return new WP_Error( 'digispot_graph_not_found', __( 'That post is not a published page in the Site Graph.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		$p         = $this->pages[ $pid ];
		$direction = (string) ( $args['direction'] ?? 'both' );
		$rows      = array();
		foreach ( array( 'in', 'out' ) as $dir ) {
			if ( 'both' !== $direction && $dir !== $direction ) {
				continue;
			}
			foreach ( array_keys( $this->neighbour_ids( $pid, $dir ) ) as $nid ) {
				$n = $this->pages[ $nid ] ?? null;
				if ( $n ) {
					$rows[] = array( 'id' => $nid . ':' . $dir, 'page' => $nid, 'direction' => $dir, 'title' => $n['label'], 'url' => $n['url'], 'authority' => (float) $n['authority'] );
				}
			}
		}
		$result = $this->paginate( $rows, 'authority', $args, array( 'id', 'page', 'direction', 'title', 'url', 'authority' ), array( 'page', 'direction', 'title' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$queries = array();
		$labels  = array();
		foreach ( $this->data['nodes'] as $n ) {
			if ( 'query' === $n['type'] ) {
				$labels[ $n['id'] ] = $n['label'];
			}
		}
		foreach ( $this->data['links'] as $l ) {
			if ( 'ranks_for' === $l['relation'] && $l['source'] === $pid ) {
				$queries[] = array( 'query' => $labels[ $l['target'] ] ?? '', 'clicks' => (int) $l['clicks'], 'impressions' => (int) $l['impressions'], 'position' => $l['position'] );
			}
		}
		$mism   = $this->set_of( 'declared_vs_actual', 'page' );
		$close  = $this->set_of( 'close_variants', 'page' );
		$status = empty( $p['focus'] ) ? 'none' : ( isset( $mism[ $pid ] ) ? 'mismatch' : ( isset( $close[ $pid ] ) ? 'close_variant' : ( $queries ? 'matched' : 'no_search_data' ) ) );
		$result['page'] = $this->page_row( $p, $this->flags( $p, $mism ) ) + array(
			'focus_status' => $status,
			'queries'      => array_slice( $queries, 0, 10 ),
			'audit_url'    => admin_url( 'admin.php?page=digispot-ai#/seo-audit/' . (int) $p['post_id'] ),
		);
		return $result;
	}

	/* ------------------------------------------------------------------ */
	/* Contract helpers                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Keyset pagination + field projection + size guard.
	 *
	 * @param array  $rows     Rows with an `id` and the sort key.
	 * @param string $key      Numeric sort key (DESC); ties by id ASC.
	 * @param array  $args     limit, cursor, fields.
	 * @param array  $allowed  Field whitelist.
	 * @param array  $defaults Default fields.
	 * @return array|WP_Error
	 */
	private function paginate( array $rows, $key, array $args, array $allowed, array $defaults ) {
		usort(
			$rows,
			static function ( $a, $b ) use ( $key ) {
				return ( (float) ( $b[ $key ] ?? 0 ) <=> (float) ( $a[ $key ] ?? 0 ) ) ?: strnatcmp( (string) $a['id'], (string) $b['id'] );
			}
		);
		$total = count( $rows );
		$limit = max( 1, min( self::MAX_LIMIT, (int) ( $args['limit'] ?? self::DEFAULT_LIMIT ) ) );

		$start = 0;
		if ( ! empty( $args['cursor'] ) ) {
			$c = is_string( $args['cursor'] ) ? json_decode( (string) base64_decode( strtr( $args['cursor'], '-_', '+/' ), true ), true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( ! is_array( $c ) || ! isset( $c['v'], $c['k'], $c['id'] ) || ! is_string( $c['v'] ) || ! is_string( $c['id'] ) || ! is_numeric( $c['k'] ) || strlen( $c['id'] ) > 200 ) {
				return new WP_Error( 'digispot_graph_bad_cursor', __( 'That cursor is not valid. Start again without a cursor.', 'digispot-ai' ), array( 'status' => 400 ) );
			}
			if ( (string) $c['v'] !== $this->version ) {
				return new WP_Error( 'digispot_graph_stale_cursor', __( 'The site graph was rebuilt since this cursor was issued. Start again without a cursor.', 'digispot-ai' ), array( 'status' => 409, 'graph_version' => $this->version ) );
			}
			$start = $total;
			foreach ( $rows as $i => $r ) {
				$k = (float) ( $r[ $key ] ?? 0 );
				if ( $k < (float) $c['k'] || ( $k === (float) $c['k'] && strnatcmp( (string) $r['id'], (string) $c['id'] ) > 0 ) ) {
					$start = $i;
					break;
				}
			}
		}
		$slice = array_slice( $rows, $start, $limit );
		$last  = end( $slice );
		$next  = ( $last && $start + count( $slice ) < $total ) ? rtrim( strtr( base64_encode( (string) wp_json_encode( array( 'v' => $this->version, 'k' => (float) ( $last[ $key ] ?? 0 ), 'id' => (string) $last['id'] ) ) ), '+/', '-_' ), '=' ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$fields = $defaults;
		if ( ! empty( $args['fields'] ) ) {
			$asked  = array_map( 'trim', is_array( $args['fields'] ) ? $args['fields'] : explode( ',', (string) $args['fields'] ) );
			$fields = array_values( array_intersect( $allowed, $asked ) ) ?: $defaults;
		}
		$project = static function ( array $slice, array $fields ) {
			return array_map(
				static function ( $r ) use ( $fields ) {
					return array_intersect_key( $r, array_flip( $fields ) );
				},
				$slice
			);
		};
		$items     = $project( $slice, $fields );
		$truncated = false;
		// Size guard: trim fields to the defaults first, then rows.
		if ( strlen( (string) wp_json_encode( $items ) ) > self::MAX_BYTES ) {
			$items     = $project( $slice, array_intersect( $fields, $defaults ) ?: $defaults );
			$truncated = true;
			while ( count( $items ) > 1 && strlen( (string) wp_json_encode( $items ) ) > self::MAX_BYTES ) {
				array_pop( $items );
				array_pop( $slice );
			}
			$last = end( $slice );
			$next = ( $last && $start + count( $slice ) < $total ) ? rtrim( strtr( base64_encode( (string) wp_json_encode( array( 'v' => $this->version, 'k' => (float) ( $last[ $key ] ?? 0 ), 'id' => (string) $last['id'] ) ) ), '+/', '-_' ), '=' ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return $this->envelope(
			array(
				'items'       => array_values( $items ),
				'next_cursor' => $next,
				'total'       => $total,
				'truncated'   => $truncated,
			)
		);
	}

	/** Version, time and size honesty on every response. */
	private function envelope( array $body ) {
		$env = array(
			'graph_version' => $this->version,
			'generated_at'  => $this->data['generated_at'] ?? null,
			'tier'          => $this->data['tier'] ?? null,
		);
		if ( 'L' === ( $this->data['tier'] ?? '' ) || ! empty( $this->data['truncated'] ) ) {
			$env['coverage'] = array(
				'pages_in_graph' => count( $this->pages ),
				'pages_total'    => (int) ( $this->data['published'] ?? count( $this->pages ) ),
			);
		}
		// `truncated`: rows trimmed by the size guard, or a capped (partial) build.
		$env['truncated'] = ! empty( $body['truncated'] ) || ! empty( $this->data['truncated'] );
		return array_merge( $body, $env );
	}

	private function page_row( array $p, array $flags ) {
		$row = array(
			'id'        => $p['id'],
			'post_id'   => (int) $p['post_id'],
			'title'     => $p['label'],
			'url'       => $p['url'],
			'target'    => $p['target'] ?? $p['label'],
			'cluster'   => $this->clusters[ $p['cluster'] ?? '' ]['label'] ?? null,
			'cluster_id' => $p['cluster'] ?? null,
			'authority' => (float) $p['authority'],
			'grade'     => $p['grade'],
			'score'     => $p['score'],
			'clicks'    => (int) $p['clicks'],
			'inbound'   => (int) $p['inbound'],
			'outbound'  => (int) $p['outbound'],
			'flags'     => $flags,
			'focus'     => $p['focus'] ?? null,
			'top_query' => $this->top_query( $p['id'] ),
		);
		return $row;
	}

	/** The query a page earns the most clicks for (impressions on a tie), or null. */
	private function top_query( $page_id ) {
		if ( null === $this->top_queries ) {
			$this->top_queries = array();
			$best              = array();
			foreach ( $this->data['links'] ?? array() as $l ) {
				if ( 'ranks_for' !== $l['relation'] ) {
					continue;
				}
				$score = array( (int) ( $l['clicks'] ?? 0 ), (int) ( $l['impressions'] ?? 0 ) );
				if ( ! isset( $best[ $l['source'] ] ) || $score > $best[ $l['source'] ] ) {
					$best[ $l['source'] ]              = $score;
					$this->top_queries[ $l['source'] ] = $this->queries[ $l['target'] ] ?? null;
				}
			}
		}
		return $this->top_queries[ $page_id ] ?? null;
	}

	private function flags( array $p, array $mismatch ) {
		$flags = array();
		if ( ! empty( $p['orphan'] ) ) {
			$flags[] = 'orphan';
		}
		if ( ! empty( $p['noindex'] ) ) {
			$flags[] = 'noindex';
		}
		foreach ( $this->clusters as $c ) {
			if ( ( $c['pillar'] ?? '' ) === $p['id'] ) {
				$flags[] = 'pillar';
				break;
			}
		}
		if ( isset( $mismatch[ $p['id'] ] ) ) {
			$flags[] = 'mismatch';
		}
		return $flags;
	}

	private function set_of( $insight, $field ) {
		$set = array();
		foreach ( $this->data['insights'][ $insight ] ?? array() as $r ) {
			$set[ $r[ $field ] ] = true;
		}
		return $set;
	}

	private function url( $page_id ) {
		return $this->pages[ $page_id ]['url'] ?? null;
	}

	/** @return array<string,true> neighbour page ids */
	private function neighbour_ids( $pid, $dir ) {
		$ids = array();
		foreach ( $this->data['links'] ?? array() as $l ) {
			if ( 'links_to' !== $l['relation'] ) {
				continue;
			}
			if ( 'out' === $dir && $l['source'] === $pid ) {
				$ids[ $l['target'] ] = true;
			} elseif ( 'in' === $dir && $l['target'] === $pid ) {
				$ids[ $l['source'] ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Pages matching words: share of the topic's words found in the title,
	 * the page's earned queries, its focus keyword or its terms.
	 *
	 * @return array<int,array> rows with id, title, url, cluster, best_query, matched_on, score
	 */
	private function match_pages( $text ) {
		$words = $this->words( $text );
		if ( ! $words ) {
			return array();
		}
		$qlabel = array();
		$tlabel = array();
		foreach ( $this->data['nodes'] as $n ) {
			if ( 'query' === $n['type'] ) {
				$qlabel[ $n['id'] ] = $n['label'];
			} elseif ( 'term' === $n['type'] ) {
				$tlabel[ $n['id'] ] = $n['label'];
			}
		}
		$queries = array();
		$terms   = array();
		foreach ( $this->data['links'] as $l ) {
			if ( 'ranks_for' === $l['relation'] ) {
				$queries[ $l['source'] ][] = array( $qlabel[ $l['target'] ] ?? '', (int) $l['clicks'] );
			} elseif ( 'in_term' === $l['relation'] ) {
				$terms[ $l['source'] ][] = $tlabel[ $l['target'] ] ?? '';
			}
		}
		$rows = array();
		foreach ( $this->pages as $pid => $p ) {
			$best  = 0.0;
			$on    = '';
			$query = null;
			foreach ( array( 'title' => array( $p['label'] ), 'focus' => array( (string) ( $p['focus'] ?? '' ) ), 'term' => $terms[ $pid ] ?? array() ) as $src => $texts ) {
				foreach ( $texts as $t ) {
					$s = $this->overlap( $words, $t );
					if ( $s > $best ) {
						$best = $s;
						$on   = $src;
					}
				}
			}
			foreach ( $queries[ $pid ] ?? array() as $q ) {
				$s = $this->overlap( $words, $q[0] );
				if ( $s > $best || ( $s === $best && $s > 0 && null === $query ) ) {
					$best  = max( $best, $s );
					$on    = 'query';
					$query = $q[0];
				}
			}
			if ( $best >= 0.5 ) {
				$rows[] = array(
					'id'         => $pid,
					'title'      => $p['label'],
					'url'        => $p['url'],
					'cluster'    => $p['cluster'] ?? null,
					'best_query' => $query ?? ( $queries[ $pid ][0][0] ?? null ),
					'matched_on' => $on,
					'score'      => round( $best + (float) $p['authority'] / 1000, 3 ),
				);
			}
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		return array_slice( $rows, 0, 200 );
	}

	private function words( $text ) {
		static $stop = null;
		if ( null === $stop ) {
			$stop = array_flip( explode( ' ', 'a an and are for how in is of on or the to what why with your you my me near best vs' ) );
		}
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( ! isset( $stop[ $w ] ) && strlen( $w ) > 1 ) {
				$out[ rtrim( $w, 's' ) ?: $w ] = true;
			}
		}
		return $out;
	}

	private function overlap( array $words, $text ) {
		if ( '' === trim( (string) $text ) ) {
			return 0.0;
		}
		$hit = count( array_intersect_key( $words, $this->words( (string) $text ) ) );
		return $hit / count( $words );
	}
}
