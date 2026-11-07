<?php
/**
 * Overview data: one payload built from local data only.
 *
 * Every section reads what WordPress already stores (audit tables, site
 * health, the Google daily grains, link counts, keywords, the lookup cache).
 * Nothing here calls Google or Digispot Cloud. Each section is guarded, so a
 * failure in one becomes that cell's `error` state while the rest renders.
 *
 * Cell shape: { state, source, window_days?, data } where state is one of
 * ok | empty | not_connected | no_audit | error. A null field means "unknown",
 * never zero.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/overview
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Overview_Data {

	const WINDOW       = 28;
	const TREND_DAYS   = 90;
	const MIN_IMPR     = 10;
	const THIN_WORDS   = 300;
	const PAID_PATTERN = '/paid|cpc|ppc|display|cross-network/i';
	const ORGANIC      = '/^organic search$/i';

	/** @var array Memo of shared reads within one build. */
	private $memo = array();

	/** @var bool Forces one section to throw (self-test hook only). */
	public static $fail_section = '';

	/**
	 * The full payload, with internal context under `_ctx` (removed by the caller).
	 */
	public function build() {
		$this->load_dependencies();
		$o = array(
			'generated_at' => gmdate( 'c' ),
			'cached'       => false,
			'site'         => $this->guard( 'site', array( $this, 'site' ), array( 'name' => '', 'domain' => '', 'home_url' => home_url( '/' ), 'last_audit_at' => null ) ),
			'connections'  => self::connections(),
			'summary'      => array( 'headline' => null, 'items' => array(), 'sources' => array() ),
			'kpi'          => array(
				'clicks'     => $this->cell( 'clicks', 'gsc', array( $this, 'kpi_clicks' ), self::WINDOW ),
				'queries'    => $this->cell( 'queries', 'gsc', array( $this, 'kpi_queries' ), self::WINDOW ),
				'pages'      => $this->cell( 'pages', 'audit_gsc', array( $this, 'kpi_pages' ) ),
				'domain_age' => $this->cell( 'domain_age', 'cloud', array( $this, 'kpi_domain_age' ) ),
				'key_events' => $this->cell( 'key_events', 'ga4', array( $this, 'kpi_key_events' ), self::WINDOW ),
			),
			'setup'        => $this->guard( 'setup', array( $this, 'setup' ), array( 'items' => array(), 'done' => 0, 'total' => 0 ) ),
			'audience'     => array(
				'channels' => $this->cell( 'channels', 'ga4', array( $this, 'channels' ), self::WINDOW ),
				'devices'  => $this->cell( 'devices', 'ga4', array( $this, 'devices' ), self::WINDOW ),
				'places'   => $this->cell( 'places', 'ga4', array( $this, 'places' ), self::WINDOW ),
			),
			'do_next'      => array(),
			'health'       => $this->guard( 'health', array( $this, 'health' ), array( 'site' => array( 'score' => null, 'grade' => null, 'checked_at' => null, 'failing' => 0 ), 'audit' => array( 'score' => null, 'grade' => null, 'analyzed' => 0, 'total' => 0, 'delta_28d' => null ) ) ),
			'issues'       => $this->cell( 'issues', 'audit', array( $this, 'issues' ) ),
			'keywords'     => $this->cell( 'keywords', 'gsc', array( $this, 'quick_wins' ), self::WINDOW ),
			'engagement'   => $this->cell( 'engagement', 'ga4', array( $this, 'engagement' ), self::WINDOW ),
			'local'        => $this->guard( 'local', array( $this, 'local' ), null ),
			'across'       => array(
				'keywords'  => $this->cell( 'across_keywords', 'local', array( $this, 'across_keywords' ) ),
				'structure' => $this->cell( 'structure', 'local', array( $this, 'structure' ) ),
				'links'     => $this->cell( 'links', 'local', array( $this, 'link_ideas' ) ),
			),
			'site_data'    => array(
				'crawlers'   => $this->cell( 'crawlers', 'local', array( $this, 'crawlers' ), 7 ),
				'indexing'   => $this->cell( 'indexing', 'local', array( $this, 'indexing' ), 7 ),
				'changes'    => $this->cell( 'changes', 'local', array( $this, 'changes' ) ),
				'content'    => $this->cell( 'content', 'audit', array( $this, 'content_health' ) ),
				'not_found'  => $this->cell( 'not_found', 'local', array( $this, 'not_found' ) ),
				'appearance' => $this->cell( 'appearance', 'local', array( $this, 'appearance' ) ),
				'migration'  => $this->guard( 'migration', array( $this, 'migration' ), null ),
			),
			'trends'       => $this->guard( 'trends', array( $this, 'trends' ), array( 'snapshots' => array(), 'clicks' => array(), 'sessions' => null, 'sessions_total' => array() ) ),
		);

		$o['_ctx'] = $this->guard( 'ctx', array( $this, 'context' ), array() );

		$summary = new Digispot_Overview_Summary();
		$o['summary'] = $this->guard(
			'summary',
			static function () use ( $summary, $o ) {
				$items = $summary->items( $o );
				return array(
					'headline' => $summary->headline( $o ),
					'items'    => $items,
					'sources'  => $summary->sources( $o, $items ),
				);
			},
			$o['summary']
		);
		$o['do_next'] = $this->guard(
			'do_next',
			static function () use ( $summary, $o ) {
				return $summary->do_next( $o );
			},
			array()
		);

		return $o;
	}

	/**
	 * The cheap subset the daily cron snapshot needs.
	 */
	public function snapshot_values() {
		$this->load_dependencies();
		$o = array(
			'kpi'    => array(
				'clicks'     => $this->cell( 'clicks', 'gsc', array( $this, 'kpi_clicks_totals' ), self::WINDOW ),
				'key_events' => $this->cell( 'key_events', 'ga4', array( $this, 'kpi_key_events' ), self::WINDOW ),
				'pages'      => $this->cell( 'pages', 'audit_gsc', array( $this, 'kpi_pages' ) ),
			),
			'health' => $this->guard( 'health', array( $this, 'health' ), array() ),
			'issues' => $this->cell( 'issues', 'audit', array( $this, 'issues' ) ),
		);
		return self::snapshot_from( $o );
	}

	/**
	 * Snapshot columns from a (full or partial) payload.
	 *
	 * @return array<string,int|null>
	 */
	public static function snapshot_from( array $o ) {
		$bands = ( 'ok' === ( $o['issues']['state'] ?? '' ) ) ? (array) $o['issues']['data']['bands'] : array();
		$pages = (array) ( $o['kpi']['pages']['data'] ?? array() );
		$ok    = static function ( $cell ) {
			return is_array( $cell ) && 'ok' === ( $cell['state'] ?? '' ) ? (array) $cell['data'] : null;
		};
		$clicks = $ok( $o['kpi']['clicks'] ?? null );
		$events = $ok( $o['kpi']['key_events'] ?? null );
		return array(
			'audit_score'     => $o['health']['audit']['score'] ?? null,
			'site_score'      => $o['health']['site']['score'] ?? null,
			'pages_audited'   => isset( $o['health']['audit']['analyzed'] ) && $o['health']['audit']['analyzed'] ? (int) $o['health']['audit']['analyzed'] : null,
			// No audit yet: unknown, not zero, so the trend starts when the audit does (OVW-2).
			'issues_critical' => $bands ? (int) ( $bands['critical']['pages'] ?? 0 ) : null,
			'issues_high'     => $bands ? (int) ( $bands['high']['pages'] ?? 0 ) : null,
			'issues_medium'   => $bands ? (int) ( $bands['medium']['pages'] ?? 0 ) : null,
			'issues_low'      => $bands ? (int) ( $bands['low']['pages'] ?? 0 ) : null,
			'pages_indexed'   => isset( $pages['indexed'] ) ? $pages['indexed'] : null,
			'clicks_28d'      => $clicks ? (int) $clicks['clicks'] : null,
			'sessions_28d'    => $events ? (int) $events['sessions'] : null,
		);
	}

	/** Connection flags. Applied after a cache read too, so they are always live. */
	public static function connections() {
		$gsc = function_exists( 'digispot_google_services_is_gsc_connected' ) && digispot_google_services_is_gsc_connected();
		$ga4 = function_exists( 'digispot_google_services_is_ga4_connected' ) && digispot_google_services_is_ga4_connected();
		$account = false;
		if ( class_exists( 'Digispot_Cloud_Client' ) ) {
			$account = ( new Digispot_Cloud_Client() )->is_connected();
		}
		return array(
			'gsc'     => (bool) $gsc,
			'ga4'     => (bool) $ga4,
			'account' => (bool) $account,
			'pro'     => class_exists( 'Digispot_Addons' ) && Digispot_Addons::is_pro_active(),
			'teasers' => class_exists( 'Digispot_Addons' ) && Digispot_Addons::teasers_enabled(),
		);
	}

	// ---------------------------------------------------------------------
	// Guards
	// ---------------------------------------------------------------------

	private function guard( $name, callable $fn, $fallback ) {
		try {
			if ( self::$fail_section === $name ) {
				throw new RuntimeException( 'forced failure' );
			}
			return call_user_func( $fn );
		} catch ( \Throwable $e ) {
			Digispot_Logger::error( 'Overview section failed', array( 'section' => $name, 'error' => $e->getMessage() ) );
			return $fallback;
		}
	}

	/** A cell: the section returns [state, data] or data (state ok). */
	private function cell( $name, $source, callable $fn, $window = null ) {
		$cell = array( 'state' => 'error', 'source' => $source );
		if ( $window ) {
			$cell['window_days'] = (int) $window;
		}
		$cell['data'] = null;
		try {
			if ( self::$fail_section === $name ) {
				throw new RuntimeException( 'forced failure' );
			}
			$out = call_user_func( $fn );
			if ( is_array( $out ) && isset( $out['__state'] ) ) {
				$cell['state'] = $out['__state'];
				if ( isset( $out['__source'] ) ) {
					$cell['source'] = $out['__source'];
				}
				$cell['data'] = $out['data'] ?? null;
			} else {
				$cell['state'] = 'ok';
				$cell['data']  = $out;
			}
		} catch ( \Throwable $e ) {
			Digispot_Logger::error( 'Overview cell failed', array( 'cell' => $name, 'error' => $e->getMessage() ) );
		}
		return $cell;
	}

	private static function state( $state, $data = null, $source = null ) {
		$out = array( '__state' => $state, 'data' => $data );
		if ( $source ) {
			$out['__source'] = $source;
		}
		return $out;
	}

	private function load_dependencies() {
		$dir = DIGISPOT_AI_PLUGIN_DIR . 'includes/';
		foreach ( array(
			'audit/class-seo-async-handler.php',
			'audit/packs.php',
			'audit/class-checker-registry.php',
			'audit/class-audit-scoring.php',
			'audit/class-site-auditor.php',
			'google-services/class-url-utils.php',
			'google-services/queries/class-gsc-daily-query.php',
			'google-services/queries/class-ga4-daily-query.php',
			'google-services/queries/class-gsc-query-helper.php',
			'content/class-content-endpoint.php',
			'migration/class-migration-detector.php',
		) as $file ) {
			if ( file_exists( $dir . $file ) ) {
				require_once $dir . $file;
			}
		}
	}

	// ---------------------------------------------------------------------
	// Shared reads (memoized)
	// ---------------------------------------------------------------------

	private function memo( $key, callable $fn ) {
		if ( ! array_key_exists( $key, $this->memo ) ) {
			$this->memo[ $key ] = call_user_func( $fn );
		}
		return $this->memo[ $key ];
	}

	private function gsc_on() {
		return $this->memo( 'gsc_on', static function () {
			return function_exists( 'digispot_google_services_is_gsc_connected' ) && digispot_google_services_is_gsc_connected();
		} );
	}

	private function ga4_on() {
		return $this->memo( 'ga4_on', static function () {
			return function_exists( 'digispot_google_services_is_ga4_connected' ) && digispot_google_services_is_ga4_connected();
		} );
	}

	private function gsc() {
		return $this->memo( 'gsc', static function () {
			return new Digispot_GSC_Daily_Query();
		} );
	}

	private function ga4() {
		return $this->memo( 'ga4', static function () {
			return new Digispot_GA4_Daily_Query();
		} );
	}

	private function gsc_compare() {
		return $this->memo( 'gsc_compare', function () {
			return $this->gsc()->compare( self::WINDOW );
		} );
	}

	private function ga4_compare() {
		return $this->memo( 'ga4_compare', function () {
			return $this->ga4()->compare( self::WINDOW );
		} );
	}

	private function query_rows() {
		return $this->memo( 'query_rows', function () {
			return $this->gsc()->query_rows( self::WINDOW, 5000 );
		} );
	}

	private function brands() {
		return $this->memo( 'brands', static function () {
			return class_exists( 'Digispot_Keywords_Overview' ) ? Digispot_Keywords_Overview::brand_terms() : array();
		} );
	}

	private function is_brand( $query ) {
		$brands = $this->brands();
		if ( ! $brands ) {
			return false;
		}
		$q = class_exists( 'Digispot_Tracked_Keywords' ) ? Digispot_Tracked_Keywords::normalize( $query ) : strtolower( trim( (string) $query ) );
		return Digispot_Keywords_Overview::is_brand( $q, $brands );
	}

	/** Published types the audit covers. */
	private function audited_types() {
		return $this->memo( 'types', static function () {
			return class_exists( 'Digispot_SEO_Async_Handler' ) ? array_values( Digispot_SEO_Async_Handler::audited_post_types() ) : array( 'post', 'page' );
		} );
	}

	private static function in_list( array $values ) {
		global $wpdb;
		return $wpdb->prepare( implode( ',', array_fill( 0, count( $values ), '%s' ) ), $values ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Audit aggregates over published audited types: total, analyzed, average
	 * score, pages with critical issues, thin pages, newest analysis time.
	 */
	private function audit_stats() {
		return $this->memo( 'audit', function () {
			global $wpdb;
			$types = $this->audited_types();
			$out   = array( 'total' => 0, 'analyzed' => 0, 'avg' => null, 'critical_pages' => 0, 'thin' => 0, 'last' => null );
			if ( ! $types ) {
				return $out;
			}
			$in             = self::in_list( $types );
			$out['total']   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$table          = $wpdb->prefix . 'digispot_seo_analysis';
			if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
				return $out;
			}
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table; $in is prepared.
				$wpdb->prepare(
					"SELECT COUNT(*) AS analyzed, ROUND(AVG(a.overall_score)) AS avg_score,
					        SUM(a.critical_issues > 0) AS critical_pages,
					        SUM(a.word_count < %d) AS thin,
					        MAX(a.last_analyzed) AS last_at
					 FROM {$table} a
					 INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id
					 WHERE p.post_status = 'publish' AND p.post_type IN ($in)",
					self::THIN_WORDS
				),
				ARRAY_A
			);
			$out['analyzed']       = (int) ( $row['analyzed'] ?? 0 );
			$out['avg']            = $out['analyzed'] > 0 ? (int) $row['avg_score'] : null;
			$out['critical_pages'] = (int) ( $row['critical_pages'] ?? 0 );
			$out['thin']           = (int) ( $row['thin'] ?? 0 );
			$out['last']           = ! empty( $row['last_at'] ) ? get_gmt_from_date( $row['last_at'], 'c' ) : null;
			return $out;
		} );
	}

	/**
	 * Active issue rows on published pages, per checker (critical, warning and info).
	 *
	 * @return array<string, array{issues:int,pages:int,critical_pages:int,min_score:int,severity:string}>
	 */
	private function checker_rows() {
		return $this->memo( 'checkers', static function () {
			global $wpdb;
			$table = $wpdb->prefix . 'digispot_seo_issues';
			if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
				return array();
			}
			// Every column read is in idx_issue_summary (post_id, status, severity, score, checker_id).
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table, literals only.
				"SELECT i.checker_id,
				        COUNT(*) AS issues,
				        COUNT(DISTINCT i.post_id) AS pages,
				        COUNT(DISTINCT IF(i.severity = 'critical', i.post_id, NULL)) AS critical_pages,
				        SUM(i.severity = 'warning') AS warnings,
				        SUM(i.severity = 'info') AS infos,
				        MIN(i.score) AS min_score
				 FROM {$table} i
				 INNER JOIN {$wpdb->posts} p ON p.ID = i.post_id
				 WHERE p.post_status = 'publish'
				   AND i.severity IN ('critical', 'warning', 'info')
				   AND i.score < 90
				   AND (i.status = 'active' OR i.status IS NULL OR i.status = '')
				 GROUP BY i.checker_id",
				ARRAY_A
			);
			$out = array();
			foreach ( (array) $rows as $r ) {
				$sev = (int) $r['critical_pages'] > 0 ? 'critical' : ( (int) $r['warnings'] > 0 ? 'warning' : 'info' );
				$out[ (string) $r['checker_id'] ] = array(
					'issues'         => (int) $r['issues'],
					'pages'          => (int) $r['pages'],
					'critical_pages' => (int) $r['critical_pages'],
					'min_score'      => (int) $r['min_score'],
					'severity'       => $sev,
				);
			}
			return $out;
		} );
	}

	private function index_summary() {
		return $this->memo( 'index', function () {
			if ( ! $this->gsc_on() || ! class_exists( 'Digispot_GSC_Index_Inspector' ) ) {
				return null;
			}
			$s = Digispot_GSC_Index_Inspector::summary();
			return (int) ( $s['inspected'] ?? 0 ) > 0 ? $s : null;
		} );
	}

	private function resolve_post( $page_key ) {
		if ( class_exists( 'Digispot_GSC_Query_Helper' ) ) {
			$r = Digispot_GSC_Query_Helper::resolve_slug_key( (string) $page_key );
			return $r['post_id'] ?? null;
		}
		return null;
	}

	private static function pct_delta( $cur, $prev ) {
		if ( null === $prev || (int) $prev <= 0 ) {
			return null;
		}
		return round( ( $cur - $prev ) / $prev * 100, 1 );
	}

	// ---------------------------------------------------------------------
	// Sections
	// ---------------------------------------------------------------------

	public function site() {
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return array(
			'name'          => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'domain'        => preg_replace( '/^www\./', '', strtolower( $host ) ),
			'home_url'      => home_url( '/' ),
			'last_audit_at' => $this->audit_stats()['last'],
		);
	}

	public function kpi_clicks() {
		$base = $this->kpi_clicks_totals();
		if ( isset( $base['__state'] ) ) {
			return $base;
		}
		$rows  = $this->query_rows();
		$total = 0;
		$non   = 0;
		foreach ( $rows as $r ) {
			$total += $r['clicks'];
			if ( ! $this->is_brand( $r['query'] ) ) {
				$non += $r['clicks'];
			}
		}
		$base['non_brand_share'] = $total > 0 ? round( $non / $total, 3 ) : null;
		return $base;
	}

	public function kpi_clicks_totals() {
		if ( ! $this->gsc_on() ) {
			return self::state( 'not_connected' );
		}
		$c = $this->gsc_compare();
		if ( empty( $c['through'] ) || (int) $c['cur']['days'] === 0 ) {
			return self::state( 'empty' );
		}
		$prev = null !== $c['prior'] ? (int) $c['prior']['clicks'] : null;
		return array(
			'clicks'          => (int) $c['cur']['clicks'],
			'prev'            => $prev,
			'delta_pct'       => self::pct_delta( (int) $c['cur']['clicks'], $prev ),
			'impressions'     => (int) $c['cur']['impressions'],
			'ctr'             => (float) $c['cur']['ctr'],
			'position'        => (float) $c['cur']['position'],
			'non_brand_share' => null,
			'through'         => $c['through'],
		);
	}

	public function kpi_queries() {
		if ( ! $this->gsc_on() ) {
			return self::state( 'not_connected' );
		}
		$s = $this->memo( 'qstats', function () {
			return $this->gsc()->query_stats( self::WINDOW, self::MIN_IMPR );
		} );
		if ( 0 === (int) $s['total'] ) {
			return self::state( 'empty' );
		}
		$brand_top3 = 0;
		foreach ( $this->query_rows() as $r ) {
			if ( $r['impressions'] >= self::MIN_IMPR && round( $r['position'] ) <= 3 && $this->is_brand( $r['query'] ) ) {
				$brand_top3++;
			}
		}
		return array(
			'total'           => (int) $s['total'],
			'meaningful'      => (int) $s['meaningful'],
			'min_impressions' => self::MIN_IMPR,
			'all'             => $s['all'],
			'seen'            => $s['seen'],
			'brand_top3'      => $brand_top3,
		);
	}

	public function kpi_pages() {
		global $wpdb;
		$types     = $this->audited_types();
		$published = $this->audit_stats()['total'];
		$indexable = 0;
		if ( $types && '0' !== (string) get_option( 'blog_public', '1' ) ) {
			$open = array();
			foreach ( $types as $t ) {
				$tpl = class_exists( 'Digispot_Template_Store' ) ? Digispot_Template_Store::get( 'pt_' . $t ) : null;
				if ( empty( $tpl['noindex'] ) ) {
					$open[] = $t;
				}
			}
			if ( $open ) {
				$in        = self::in_list( $open );
				$count     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$noindexed = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_digispot_meta_robots'
					 WHERE p.post_status = 'publish' AND p.post_type IN ($in) AND m.meta_value LIKE '%noindex%'"
				);
				$indexable = max( 0, $count - $noindexed );
			}
		}
		$idx = $this->index_summary();
		$gsc = $this->gsc_on();
		return array(
			'published'   => (int) $published,
			'indexable'   => (int) $indexable,
			'inspected'   => $idx ? (int) $idx['inspected'] : null,
			'indexed'     => $idx ? (int) ( $idx['counts']['indexed'] ?? 0 ) : null,
			'not_indexed' => $idx ? (int) ( $idx['counts']['not_indexed'] ?? 0 ) : null,
			'in_search'   => $gsc ? $this->gsc()->distinct_pages( self::WINDOW ) : null,
			'with_clicks' => $gsc ? $this->gsc()->pages_with_clicks( self::WINDOW ) : null,
		);
	}

	/** Domain age from the lookup cache only; the free lookup runs on click. */
	public function kpi_domain_age() {
		if ( ! class_exists( 'Digispot_Cloud_Client' ) || ! class_exists( 'Digispot_Lookup_Cache' ) ) {
			return self::state( 'not_connected' );
		}
		$client = new Digispot_Cloud_Client();
		if ( ! $client->is_connected() ) {
			return self::state( 'not_connected' );
		}
		$hit = Digispot_Lookup_Cache::get( Digispot_Lookup_Cache::TYPE_SITE_AGE, Digispot_Lookup_Cache::key( $client->site_domain() ) );
		if ( ! is_array( $hit ) || empty( $hit['ok'] ) || empty( $hit['data'] ) ) {
			return self::state( 'empty' );
		}
		$d = (array) $hit['data'];
		return array(
			'age_days'    => isset( $d['age_days'] ) ? (int) $d['age_days'] : null,
			'birth_at'    => isset( $d['birth_at'] ) ? (string) $d['birth_at'] : null,
			'expiry_date' => isset( $d['expiry_date'] ) ? (string) $d['expiry_date'] : null,
		);
	}

	public function kpi_key_events() {
		if ( ! $this->ga4_on() ) {
			return self::state( 'not_connected' );
		}
		$c = $this->ga4_compare();
		if ( empty( $c['through'] ) || 0 === (int) $c['cur']['sessions'] ) {
			return self::state( 'empty' );
		}
		$prev = null !== $c['prior'] ? (int) $c['prior']['conversions'] : null;
		return array(
			'key_events' => (int) $c['cur']['conversions'],
			'prev'       => $prev,
			'delta_pct'  => self::pct_delta( (int) $c['cur']['conversions'], $prev ),
			'sessions'   => (int) $c['cur']['sessions'],
		);
	}

	public function setup() {
		$steps = array();
		if ( class_exists( 'Digispot_Onboarding' ) ) {
			foreach ( (array) ( ( new Digispot_Onboarding() )->build_state()['steps'] ?? array() ) as $s ) {
				$steps[ $s['id'] ] = ! empty( $s['done'] );
			}
		}
		$keywords = class_exists( 'Digispot_Tracked_Keywords' ) && Digispot_Tracked_Keywords::count() > 0;
		$indexing = (bool) get_option( 'digispot_indexnow_enabled', false );
		if ( ! $indexing && $this->gsc_on() && class_exists( 'Digispot_GSC_Index_Inspector' ) ) {
			$s        = Digispot_GSC_Index_Inspector::summary();
			$indexing = (int) ( $s['inspected'] ?? 0 ) > 0;
		}
		$items = array(
			array( 'id' => 'audit', 'done' => ! empty( $steps['audit'] ) || $this->audit_stats()['analyzed'] > 0, 'href' => '/seo-audit' ),
			array( 'id' => 'gsc', 'done' => $this->gsc_on(), 'href' => '/settings/connections' ),
			array( 'id' => 'ga4', 'done' => $this->ga4_on(), 'href' => '/settings/connections' ),
			array( 'id' => 'keywords', 'done' => $keywords, 'href' => '/search-ai/keywords' ),
			array( 'id' => 'ai', 'done' => ! empty( $steps['ai'] ), 'href' => '/settings/ai-provider' ),
			array( 'id' => 'business', 'done' => ! empty( $steps['business'] ), 'href' => '/appearance/local-seo' ),
			array( 'id' => 'indexing', 'done' => $indexing, 'href' => '/technical/indexnow' ),
			array( 'id' => 'account', 'done' => self::connections()['account'], 'href' => '/settings/connections' ),
		);
		$done = count( array_filter( wp_list_pluck( $items, 'done' ) ) );
		return array( 'items' => $items, 'done' => $done, 'total' => count( $items ) );
	}

	public function channels() {
		if ( ! $this->ga4_on() ) {
			return self::state( 'not_connected' );
		}
		$rows = $this->ga4()->channels( self::WINDOW );
		$sum  = array_sum( wp_list_pluck( $rows, 'sessions' ) );
		if ( ! $rows || $sum <= 0 ) {
			return self::state( 'empty' );
		}
		$organic = 0;
		$paid    = 0;
		foreach ( $rows as $r ) {
			if ( preg_match( self::ORGANIC, $r['channel'] ) ) {
				$organic += $r['sessions'];
			} elseif ( preg_match( self::PAID_PATTERN, $r['channel'] ) ) {
				$paid += $r['sessions'];
			}
		}
		$out   = array();
		$other = 0;
		foreach ( $rows as $i => $r ) {
			if ( $i < 5 ) {
				$out[] = array( 'channel' => $r['channel'], 'sessions' => $r['sessions'], 'share' => round( $r['sessions'] / $sum, 3 ) );
			} else {
				$other += $r['sessions'];
			}
		}
		if ( $other > 0 ) {
			$out[] = array( 'channel' => __( 'Other', 'digispot-ai' ), 'sessions' => $other, 'share' => round( $other / $sum, 3 ) );
		}
		return array(
			'rows'          => $out,
			'organic_share' => round( $organic / $sum, 3 ),
			'paid_share'    => round( $paid / $sum, 3 ),
			'sessions'      => (int) $sum,
		);
	}

	public function devices() {
		$ga4 = $this->ga4_on();
		$gsc = $this->gsc_on();
		if ( ! $ga4 && ! $gsc ) {
			return self::state( 'not_connected' );
		}
		$by = array();
		if ( $ga4 ) {
			foreach ( $this->ga4()->by_device( self::WINDOW ) as $r ) {
				$by[ $r['device'] ]['sessions'] = (int) $r['sessions'];
			}
		}
		if ( $gsc ) {
			foreach ( $this->gsc()->by_device( self::WINDOW ) as $r ) {
				$by[ $r['device'] ]['clicks'] = (int) $r['clicks'];
			}
		}
		$key = $ga4 ? 'sessions' : 'clicks';
		$sum = 0;
		foreach ( $by as $v ) {
			$sum += (int) ( $v[ $key ] ?? 0 );
		}
		if ( ! $by || $sum <= 0 ) {
			return self::state( 'empty', null, $ga4 ? 'ga4' : 'gsc' );
		}
		$rows = array();
		foreach ( $by as $device => $v ) {
			$rows[] = array(
				'device'   => (string) $device,
				'sessions' => $ga4 ? (int) ( $v['sessions'] ?? 0 ) : null,
				'clicks'   => $gsc ? (int) ( $v['clicks'] ?? 0 ) : null,
				'share'    => round( (int) ( $v[ $key ] ?? 0 ) / $sum, 3 ),
			);
		}
		usort( $rows, static function ( $a, $b ) {
			return $b['share'] <=> $a['share'];
		} );
		return array( '__state' => 'ok', '__source' => $ga4 ? 'ga4' : 'gsc', 'data' => array( 'rows' => $rows ) );
	}

	public function places() {
		if ( ! $this->ga4_on() ) {
			return self::state( 'not_connected' );
		}
		$total = (int) $this->ga4_compare()['cur']['sessions'];
		$level = 'city';
		$rows  = array();
		foreach ( $this->ga4()->cities( self::WINDOW, 5 ) as $r ) {
			$rows[] = array( 'name' => $r['city'], 'country' => $r['country'], 'sessions' => $r['sessions'] );
		}
		if ( ! $rows ) {
			$level = 'country';
			foreach ( $this->ga4()->by_country( self::WINDOW, 5 ) as $r ) {
				$rows[] = array( 'name' => (string) $r['country'], 'country' => (string) $r['country'], 'sessions' => (int) $r['sessions'] );
			}
		}
		if ( ! $rows || $total <= 0 ) {
			return self::state( 'empty' );
		}
		foreach ( $rows as &$r ) {
			$r['share'] = round( $r['sessions'] / $total, 3 );
		}
		unset( $r );
		return array( 'level' => $level, 'rows' => $rows );
	}

	public function health() {
		$site = array( 'score' => null, 'grade' => null, 'checked_at' => null, 'failing' => 0 );
		if ( class_exists( 'Digispot_Site_Auditor' ) ) {
			$latest = Digispot_Site_Auditor::latest();
			if ( $latest && null !== ( $latest['score'] ?? null ) ) {
				$failing = 0;
				foreach ( (array) ( $latest['results'] ?? array() ) as $r ) {
					if ( 'ignored' !== ( $r['status'] ?? '' ) && in_array( $r['severity'] ?? '', array( 'critical', 'warning' ), true ) ) {
						$failing++;
					}
				}
				$site = array(
					'score'      => (int) $latest['score'],
					'grade'      => $latest['grade'] ?? null,
					'checked_at' => ! empty( $latest['finished_at'] ) ? gmdate( 'c', (int) strtotime( $latest['finished_at'] . ' UTC' ) ) : null,
					'failing'    => $failing,
				);
			}
		}
		$a     = $this->audit_stats();
		$score = $a['avg'];
		$ago   = null !== $score ? Digispot_Overview_Store::audit_score_ago( 28 ) : null;
		return array(
			'site'  => $site,
			'audit' => array(
				'score'     => $score,
				'grade'     => null !== $score && class_exists( 'Digispot_Audit_Scoring' ) ? Digispot_Audit_Scoring::grade( $score ) : null,
				'analyzed'  => (int) $a['analyzed'],
				'total'     => (int) $a['total'],
				'delta_28d' => null !== $ago ? $score - $ago : null,
			),
		);
	}

	public function issues() {
		global $wpdb;
		if ( 0 === $this->audit_stats()['analyzed'] ) {
			return self::state( 'no_audit' );
		}
		$table = $wpdb->prefix . 'digispot_seo_issues';
		$bands = array_fill_keys( array( 'critical', 'high', 'medium', 'low' ), array( 'issues' => 0, 'types' => 0, 'pages' => 0 ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table, literals only.
			"SELECT CASE
			            WHEN i.severity = 'critical' THEN 'critical'
			            WHEN i.severity = 'warning' AND i.score < 50 THEN 'high'
			            WHEN i.severity = 'warning' THEN 'medium'
			            ELSE 'low'
			        END AS band,
			        COUNT(*) AS issues,
			        COUNT(DISTINCT i.checker_id) AS types,
			        COUNT(DISTINCT i.post_id) AS pages
			 FROM {$table} i
			 INNER JOIN {$wpdb->posts} p ON p.ID = i.post_id
			 WHERE p.post_status = 'publish'
			   AND i.severity IN ('critical', 'warning', 'info')
			   AND i.score < 90
			   AND (i.status = 'active' OR i.status IS NULL OR i.status = '')
			 GROUP BY band",
			ARRAY_A
		);
		foreach ( (array) $rows as $r ) {
			if ( isset( $bands[ $r['band'] ] ) ) {
				$bands[ $r['band'] ] = array( 'issues' => (int) $r['issues'], 'types' => (int) $r['types'], 'pages' => (int) $r['pages'] );
			}
		}

		// Per-pack average score + issue rows (enabled packs only).
		$packs   = array();
		$enabled = class_exists( 'Digispot_Audit_Packs' ) ? array_keys( array_filter( Digispot_Audit_Packs::enabled_ids() ) ) : array();
		$scores  = array();
		$ps      = $wpdb->prefix . 'digispot_seo_pack_scores';
		if ( $enabled && Digispot_Database_Helper::table_exists( $ps ) ) {
			foreach ( (array) $wpdb->get_results( "SELECT s.pack, ROUND(AVG(s.score)) AS score FROM {$ps} s INNER JOIN {$wpdb->posts} p ON p.ID = s.post_id WHERE p.post_status = 'publish' GROUP BY s.pack", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$scores[ $r['pack'] ] = (int) $r['score'];
			}
		}
		$per_pack = array();
		$registry = class_exists( 'Digispot_Checker_Registry' ) ? Digispot_Checker_Registry::instance() : null;
		foreach ( $this->checker_rows() as $id => $c ) {
			$pack              = $registry ? (string) $registry->pack_of( $id ) : '';
			$per_pack[ $pack ] = ( $per_pack[ $pack ] ?? 0 ) + $c['issues'];
		}
		foreach ( $enabled as $id ) {
			$def     = Digispot_Audit_Packs::get( $id );
			$packs[] = array(
				'id'     => $id,
				'label'  => (string) ( $def['label'] ?? $id ),
				'score'  => $scores[ $id ] ?? null,
				'issues' => (int) ( $per_pack[ $id ] ?? 0 ),
			);
		}
		return array( 'bands' => $bands, 'packs' => $packs );
	}

	/** Positions 4-20, 10+ impressions, non-brand: biggest demand first. */
	public function quick_wins() {
		if ( ! $this->gsc_on() ) {
			return self::state( 'not_connected' );
		}
		$rows = $this->query_rows();
		if ( ! $rows ) {
			return self::state( 'empty' );
		}
		$wins = array();
		foreach ( $rows as $r ) {
			if ( $r['impressions'] >= self::MIN_IMPR && $r['position'] >= 4 && $r['position'] <= 20 && ! $this->is_brand( $r['query'] ) ) {
				$wins[] = $r;
			}
		}
		usort( $wins, static function ( $a, $b ) {
			return $b['impressions'] <=> $a['impressions'] ?: strcmp( $a['query'], $b['query'] );
		} );
		$top = array();
		foreach ( array_slice( $wins, 0, 5 ) as $w ) {
			$top[] = array(
				'query'       => $w['query'],
				'position'    => $w['position'],
				'impressions' => $w['impressions'],
				'clicks'      => $w['clicks'],
				'post_id'     => $this->resolve_post( $w['page_key'] ),
			);
		}
		return array( 'quick_wins' => $top, 'total' => count( $wins ) );
	}

	public function engagement() {
		if ( ! $this->ga4_on() ) {
			return self::state( 'not_connected' );
		}
		$c   = $this->ga4_compare();
		$cur = $c['cur'];
		if ( empty( $c['through'] ) || 0 === (int) $cur['sessions'] ) {
			return self::state( 'empty' );
		}
		$rate  = $cur['engaged_sessions'] / $cur['sessions'];
		$delta = null;
		if ( null !== $c['prior'] && $c['prior']['sessions'] > 0 ) {
			$prate = $c['prior']['engaged_sessions'] / $c['prior']['sessions'];
			$delta = array(
				'rate_pts'    => round( ( $rate - $prate ) * 100, 1 ),
				'avg_seconds' => round( $cur['avg_engagement_time'] - $c['prior']['avg_engagement_time'], 1 ),
				'bounce_pts'  => round( ( $prate - $rate ) * 100, 1 ),
			);
		}
		$low = array();
		foreach ( $this->ga4()->least_engaged( self::WINDOW, 50, 3 ) as $p ) {
			$low[] = array(
				'path'     => '__homepage__' === $p['page_key'] ? '/' : '/' . ltrim( $p['page_key'], '/' ),
				'post_id'  => $this->resolve_post( $p['page_key'] ),
				'rate'     => $p['rate'],
				'sessions' => $p['sessions'],
			);
		}
		return array(
			'rate'        => round( $rate, 3 ),
			'avg_seconds' => $cur['avg_engagement_time'] > 0 ? round( $cur['avg_engagement_time'], 1 ) : null,
			'bounce'      => round( 1 - $rate, 3 ),
			'sessions'    => (int) $cur['sessions'],
			'delta'       => $delta,
			'low_pages'   => $low,
		);
	}

	public function local() {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_local_seo_data';
		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return null;
		}
		$locations = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $locations ) {
			return null;
		}
		// URL-to-post resolution is several queries each: cap it (a chain with more
		// locations reports with_page over the first 15 and says so through `with_page_of`).
		$urls      = $wpdb->get_col( "SELECT website_url FROM {$table} ORDER BY id ASC LIMIT 15" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$with_page = 0;
		foreach ( (array) $urls as $u ) {
			if ( $u && class_exists( 'Digispot_URL_Utils' ) ) {
				$pid = Digispot_URL_Utils::find_post_id( (string) $u );
				if ( $pid && 'publish' === get_post_status( $pid ) ) {
					$with_page++;
				}
			}
		}
		$local_issues = 0;
		$registry     = class_exists( 'Digispot_Checker_Registry' ) ? Digispot_Checker_Registry::instance() : null;
		foreach ( $this->checker_rows() as $id => $c ) {
			if ( $registry && 'local' === $registry->pack_of( $id ) ) {
				$local_issues += $c['issues'];
			}
		}
		$places = function_exists( 'digispot_keyword_places' ) ? digispot_keyword_places() : array();
		$terms  = array();
		foreach ( $places as $p ) {
			foreach ( (array) ( $p['known'] ?? array() ) as $t ) {
				$terms[] = strtolower( (string) $t );
			}
		}
		$terms = array_values( array_unique( array_filter( $terms ) ) );

		$area_sessions = null;
		$area_share    = null;
		$cities        = ( $this->ga4_on() && $terms ) ? $this->ga4()->cities( self::WINDOW, 200 ) : array();
		// No city rows yet (first sync pending): unknown, never 0.
		if ( $cities ) {
			$area_sessions = 0;
			foreach ( $cities as $r ) {
				if ( in_array( strtolower( $r['city'] ), $terms, true ) ) {
					$area_sessions += $r['sessions'];
				}
			}
			$total      = (int) $this->ga4_compare()['cur']['sessions'];
			$area_share = $total > 0 ? round( $area_sessions / $total, 3 ) : null;
		}
		$area_queries = null;
		$area_clicks  = null;
		if ( $this->gsc_on() && $terms ) {
			$area_queries = 0;
			$area_clicks  = 0;
			foreach ( $this->query_rows() as $r ) {
				$q = ' ' . strtolower( $r['query'] ) . ' ';
				foreach ( $terms as $t ) {
					if ( false !== strpos( $q, ' ' . $t . ' ' ) ) {
						$area_queries++;
						$area_clicks += $r['clicks'];
						break;
					}
				}
			}
		}
		return array(
			'locations'      => $locations,
			'with_page_of'   => count( (array) $urls ),
			'with_page'      => $with_page,
			'local_issues'   => $local_issues,
			'area_sessions'  => $area_sessions,
			'area_share'     => $area_share,
			'area_queries'   => $area_queries,
			'area_clicks'    => $area_clicks,
			'places'         => array_values( array_map( static function ( $p ) {
				return (string) $p['place'];
			}, $places ) ),
		);
	}

	public function across_keywords() {
		if ( ! class_exists( 'Digispot_Keywords_Overview' ) || ! class_exists( 'Digispot_Tracked_Keywords' ) || 0 === Digispot_Tracked_Keywords::count() ) {
			return self::state( 'empty' );
		}
		$b = Digispot_Keywords_Overview::build( self::WINDOW );
		$c = (array) ( $b['counts'] ?? array() );
		return array(
			'saved'       => (int) ( $b['tracked'] ?? 0 ),
			'top3'        => (int) ( $c['top3'] ?? 0 ),
			'striking'    => (int) ( $c['striking'] ?? 0 ),
			'no_page'     => (int) ( $c['no_page'] ?? 0 ),
			'not_checked' => (int) ( $c['not_checked'] ?? 0 ),
		);
	}

	private function graph_kpis() {
		return $this->memo( 'graph', static function () {
			if ( ! function_exists( 'digispot_graph_cached' ) || ! class_exists( 'Digispot_Graph_Query' ) ) {
				return null;
			}
			$hit = digispot_graph_cached();
			if ( null === $hit ) {
				return null;
			}
			$s = ( new Digispot_Graph_Query( $hit['data'], $hit['version'] ) )->summary();
			return isset( $s['kpis'] ) ? (array) $s['kpis'] : ( isset( $s['data']['kpis'] ) ? (array) $s['data']['kpis'] : null );
		} );
	}

	public function structure() {
		if ( ! class_exists( 'Digispot_Link_Counter' ) ) {
			return self::state( 'empty' );
		}
		$s = ( new Digispot_Link_Counter() )->get_summary();
		if ( 0 === (int) ( $s['posts_tracked'] ?? 0 ) ) {
			return self::state( 'empty' );
		}
		$broken = 0;
		if ( class_exists( 'Digispot_Link_Health' ) ) {
			$h      = Digispot_Link_Health::summary();
			$broken = (int) ( $h['broken'] ?? 0 );
		}
		$g = $this->graph_kpis();
		return array(
			'orphans'        => (int) $s['orphan_posts'],
			'internal_links' => (int) $s['total_internal'],
			'broken_links'   => $broken,
			'clusters'       => $g ? (int) ( $g['clusters'] ?? 0 ) : null,
		);
	}

	public function link_ideas() {
		$g = $this->graph_kpis();
		return array( 'opportunities' => $g ? (int) ( $g['link_opportunities'] ?? 0 ) : null );
	}

	// ---------------------------------------------------------------------
	// WordPress-only data (crawlers, sitemap/IndexNow, change history,
	// content facts, 404s/redirects, search appearance, imports)
	// ---------------------------------------------------------------------

	/** Settings-level cells: stripped after the cache read for users who cannot open those sections. */
	const SETTINGS_CELLS = array( 'crawlers', 'indexing', 'not_found', 'appearance' );

	/** Change-history sources counted as one-click, AI or agent fixes (imports and automatic writes are left out). */
	const FIX_SOURCES = array( 'fix', 'ai', 'agent', 'link_suggestion', 'link_health' );

	private static function module_on( $id ) {
		return function_exists( 'digispot_module_enabled' ) && digispot_module_enabled( $id );
	}

	/** First moment of this month in the site timezone, as a UTC MySQL datetime. */
	private static function month_start_utc() {
		$start = new DateTimeImmutable( 'first day of this month 00:00:00', wp_timezone() );
		return gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
	}

	/** Googlebot, Bingbot and AI crawler hits, plus visits from AI assistants, over the Crawl Log's 7-day window. */
	public function crawlers() {
		if ( ! self::module_on( 'crawl_log' ) ) {
			return self::state( 'off', array( 'module' => 'crawl_log' ) );
		}
		if ( ! class_exists( 'Digispot_Crawl_Store' ) || ! Digispot_Database_Helper::table_exists( $GLOBALS['wpdb']->prefix . 'digispot_crawl_daily' ) ) {
			return self::state( 'empty' );
		}
		$out = array( 'google' => 0, 'bing' => 0, 'ai' => 0, 'total' => 0, 'referrals' => null );
		foreach ( ( new Digispot_Crawl_Store() )->get_trends( 7 ) as $r ) {
			$hits          = (int) $r['hits'];
			$out['total'] += $hits;
			if ( 'googlebot' === $r['bot_id'] ) {
				$out['google'] += $hits;
			} elseif ( 'bingbot' === $r['bot_id'] ) {
				$out['bing'] += $hits;
			} elseif ( 'ai' === $r['category'] ) {
				$out['ai'] += $hits;
			}
		}
		if ( class_exists( 'Digispot_Referral_Store' ) ) {
			$out['referrals'] = array_sum( array_map( 'intval', wp_list_pluck( ( new Digispot_Referral_Store() )->get_trends( 7 ), 'hits' ) ) );
		}
		if ( 0 === $out['total'] && ! $out['referrals'] ) {
			return self::state( 'empty', $out );
		}
		return $out;
	}

	/** XML sitemap on/off and URL count (from the built files), IndexNow on/off and URLs sent in 7 days. */
	public function indexing() {
		$sitemap = array( 'on' => self::module_on( 'sitemap' ), 'urls' => null, 'built_at' => null );
		if ( $sitemap['on'] && function_exists( 'digispot_ai_sitemap_dir' ) ) {
			$dir   = trailingslashit( digispot_ai_sitemap_dir() );
			$index = $dir . 'sitemap.xml';
			if ( is_readable( $index ) ) {
				$sitemap['built_at'] = gmdate( 'c', (int) filemtime( $index ) );
				$urls                = 0;
				// Child files only; news and video sitemaps repeat URLs already listed in the post sitemaps.
				foreach ( array_slice( (array) glob( $dir . '*-sitemap*.xml' ), 0, 500 ) as $file ) {
					if ( ! preg_match( '/^(news|video)-/', basename( $file ) ) && is_readable( $file ) ) {
						$urls += substr_count( (string) file_get_contents( $file ), '<loc>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
					}
				}
				$sitemap['urls'] = $urls;
			}
		}
		$indexnow = array( 'on' => (bool) get_option( 'digispot_indexnow_enabled', false ), 'sent_7d' => null, 'last_at' => null );
		if ( class_exists( 'Digispot_IndexNow' ) ) {
			$log                 = Digispot_IndexNow::submission_log();
			$indexnow['sent_7d'] = (int) $log['sent_7d'];
			$indexnow['last_at'] = $log['last_at'] ? gmdate( 'c', (int) $log['last_at'] ) : null;
		}
		return array( 'sitemap' => $sitemap, 'indexnow' => $indexnow );
	}

	/** SEO changes applied this month (site time) from the change history. */
	public function changes() {
		if ( ! class_exists( 'Digispot_Fix_Log' ) || ! Digispot_Fix_Log::installed() ) {
			return self::state( 'empty' );
		}
		global $wpdb;
		$table = Digispot_Fix_Log::table();
		$in    = self::in_list( self::FIX_SOURCES );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table; $in is prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS changes,
				        COUNT(DISTINCT p.ID) AS pages,
				        SUM(l.source IN ($in)) AS fixes
				 FROM {$table} l
				 LEFT JOIN {$wpdb->posts} p ON l.object_type = 'post' AND p.ID = l.object_id AND p.post_status = 'publish'
				 WHERE l.created_at >= %s AND l.status = 'applied' AND l.source NOT IN ('import', 'system')",
				self::month_start_utc()
			),
			ARRAY_A
		);
		$changes = (int) ( $row['changes'] ?? 0 );
		if ( 0 === $changes ) {
			return self::state( 'empty' );
		}
		$fixes = (int) ( $row['fixes'] ?? 0 );
		return array(
			'changes' => $changes,
			'pages'   => (int) ( $row['pages'] ?? 0 ),
			'fixes'   => $fixes,
			'by_hand' => $changes - $fixes,
		);
	}

	/** Content facts on published pages; the same counts and filters as SEO Audit → Content. */
	public function content_health() {
		if ( 0 === $this->audit_stats()['analyzed'] ) {
			return self::state( 'no_audit' );
		}
		if ( ! class_exists( 'Digispot_Content_Facts' ) || ! Digispot_Database_Helper::table_exists( Digispot_Content_Facts::facts_table() ) ) {
			return self::state( 'empty' );
		}
		global $wpdb;
		$facts = Digispot_Content_Facts::facts_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS pages, COALESCE(SUM(f.is_thin),0) AS thin, COALESCE(SUM(f.h1_count <> 1),0) AS h1,
				        COALESCE(SUM(f.flesch_score IS NOT NULL AND f.flesch_score < %d),0) AS hard_to_read,
				        COALESCE(SUM(f.skipped_levels > 0),0) AS skipped
				 FROM {$facts} f INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_status = 'publish'",
				class_exists( 'Digispot_Content_Endpoint' ) ? Digispot_Content_Endpoint::HARD_TO_READ : 50
			),
			ARRAY_A
		);
		$row = array_map( 'intval', (array) $row );
		if ( empty( $row['pages'] ) ) {
			return self::state( 'empty' );
		}
		return $row;
	}

	/** Unresolved 404s (the Redirects & 404s screen's count) and redirects, total active and added this month. */
	public function not_found() {
		if ( ! self::module_on( 'redirects' ) ) {
			return self::state( 'off', array( 'module' => 'redirects' ) );
		}
		global $wpdb;
		$out = array( 'unresolved' => null, 'hits' => null, 'redirects' => null, 'added_month' => null );
		if ( class_exists( 'Digispot_404_Monitor' ) && Digispot_Database_Helper::table_exists( $wpdb->prefix . 'digispot_404_log' ) ) {
			$table             = $wpdb->prefix . 'digispot_404_log';
			$r                 = $wpdb->get_row( "SELECT COUNT(*) AS urls, COALESCE(SUM(hits),0) AS hits FROM {$table} WHERE redirected = 0", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table.
			$out['unresolved'] = (int) ( $r['urls'] ?? 0 );
			$out['hits']       = (int) ( $r['hits'] ?? 0 );
		}
		$table = $wpdb->prefix . 'digispot_redirects';
		if ( Digispot_Database_Helper::table_exists( $table ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table.
			$r                  = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status = 'active') AS active, SUM(created_at >= %s) AS added FROM {$table}", self::month_start_utc() ), ARRAY_A );
			$out['redirects']   = (int) ( $r['active'] ?? 0 );
			$out['added_month'] = (int) ( $r['added'] ?? 0 );
		}
		return $out;
	}

	/** Share of audited page types with their own title, description and schema; llms.txt live or off. */
	public function appearance() {
		global $wpdb;
		$types = $this->audited_types();
		$total = $this->audit_stats()['total'];
		$out   = array( 'pages' => $total, 'title' => null, 'description' => null, 'schema' => null, 'title_templates' => 0, 'llms' => null );
		if ( $types && $total > 0 ) {
			$in = self::in_list( $types );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is prepared.
			$meta = $wpdb->get_results(
				"SELECT pm.meta_key, COUNT(DISTINCT pm.post_id) AS n FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_status = 'publish' AND p.post_type IN ($in)
				 WHERE pm.meta_key IN ('_digispot_meta_title', '_digispot_meta_description') AND pm.meta_value <> ''
				 GROUP BY pm.meta_key",
				ARRAY_A
			);
			$by                 = wp_list_pluck( (array) $meta, 'n', 'meta_key' );
			$out['title']       = round( (int) ( $by['_digispot_meta_title'] ?? 0 ) / $total, 3 );
			$out['description'] = round( (int) ( $by['_digispot_meta_description'] ?? 0 ) / $total, 3 );
			$schemas            = $wpdb->prefix . 'digispot_page_schemas';
			if ( Digispot_Database_Helper::table_exists( $schemas ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed table; $in is prepared.
				$n             = (int) $wpdb->get_var(
					"SELECT COUNT(*) FROM {$schemas} s
					 INNER JOIN {$wpdb->posts} p ON p.ID = s.post_id AND p.post_status = 'publish' AND p.post_type IN ($in)
					 WHERE s.schema_mode <> 'site_only' AND ( s.auto_generate = 1 OR ( s.schema_json IS NOT NULL AND s.schema_json <> '' ) )"
				);
				$out['schema'] = round( $n / $total, 3 );
			}
		}
		$tm = get_option( 'digispot_titles_meta', array() );
		if ( self::module_on( 'titles_meta' ) && is_array( $tm ) && ! empty( $tm['types'] ) && is_array( $tm['types'] ) ) {
			$out['title_templates'] = count( array_filter( $tm['types'], static function ( $t ) {
				return is_array( $t ) && '' !== (string) ( $t['title'] ?? '' );
			} ) );
		}
		if ( self::module_on( 'llms_txt' ) ) {
			$cfg         = function_exists( 'digispot_get_llms_txt_config' ) ? digispot_get_llms_txt_config() : array();
			$out['llms'] = ! empty( $cfg['enabled'] );
		}
		return $out;
	}

	/** The latest import from another SEO plugin that is still applied, or null when there was none. */
	public function migration() {
		if ( ! class_exists( 'Digispot_Migration_Session' ) || ! class_exists( 'Digispot_Migration_Progress' ) ) {
			return null;
		}
		$latest = null;
		foreach ( Digispot_Migration_Session::all() as $s ) {
			if ( in_array( $s['status'], array( 'done', 'partly_undone' ), true ) && $s['finished_at'] && ( ! $latest || $s['finished_at'] > $latest['finished_at'] ) ) {
				$latest = $s;
			}
		}
		if ( ! $latest ) {
			return null;
		}
		$row    = Digispot_Migration_Progress::get( $latest['source'] );
		$totals = is_array( $row['totals'] ?? null ) ? $row['totals'] : array();
		return array(
			'source'      => $latest['source'],
			'label'       => $latest['label'],
			'finished_at' => gmdate( 'c', (int) $latest['finished_at'] ),
			'status'      => $latest['status'],
			'posts'       => (int) ( $totals['processed_posts'] ?? 0 ),
			'redirects'   => (int) ( $totals['processed_redirects'] ?? 0 ),
			'changes'     => (int) $latest['changes']['applied'],
		);
	}

	public function trends() {
		$snapshots = self::snapshot_series();
		$clicks    = array();
		if ( $this->gsc_on() ) {
			foreach ( $this->gsc()->daily_series( self::TREND_DAYS ) as $r ) {
				$clicks[] = array( 'date' => $r['metric_date'], 'clicks' => (int) $r['clicks'] );
			}
		}
		$sessions = null;
		$total    = array();
		if ( $this->ga4_on() ) {
			foreach ( $this->ga4()->daily_series( self::TREND_DAYS ) as $r ) {
				$total[] = array( 'date' => $r['metric_date'], 'sessions' => (int) $r['sessions'] );
			}
			$by = array();
			foreach ( $this->ga4()->channel_series( self::TREND_DAYS ) as $r ) {
				$d = $r['metric_date'];
				if ( ! isset( $by[ $d ] ) ) {
					$by[ $d ] = array( 'date' => $d, 'organic' => 0, 'paid' => 0, 'other' => 0 );
				}
				$k = preg_match( self::ORGANIC, $r['channel'] ) ? 'organic' : ( preg_match( self::PAID_PATTERN, $r['channel'] ) ? 'paid' : 'other' );
				$by[ $d ][ $k ] += $r['sessions'];
			}
			$sessions = $by ? array_values( $by ) : null;
		}
		return array( 'snapshots' => $snapshots, 'clicks' => $clicks, 'sessions' => $sessions, 'sessions_total' => $total );
	}

	/** Snapshot rows in the payload shape. */
	public static function snapshot_series() {
		$out = array();
		foreach ( Digispot_Overview_Store::series( self::TREND_DAYS ) as $r ) {
			$out[] = array(
				'date'          => (string) $r['snapshot_date'],
				'audit_score'   => null !== $r['audit_score'] ? (int) $r['audit_score'] : null,
				'site_score'    => null !== $r['site_score'] ? (int) $r['site_score'] : null,
				'critical'      => null !== $r['issues_critical'] ? (int) $r['issues_critical'] : null,
				'high'          => null !== $r['issues_high'] ? (int) $r['issues_high'] : null,
				'medium'        => null !== $r['issues_medium'] ? (int) $r['issues_medium'] : null,
				'low'           => null !== $r['issues_low'] ? (int) $r['issues_low'] : null,
				'pages_indexed' => null !== $r['pages_indexed'] ? (int) $r['pages_indexed'] : null,
			);
		}
		return $out;
	}

	/**
	 * Facts the summary and Do next rules need that are not in the payload.
	 */
	public function context() {
		$checkers = $this->checker_rows();
		$registry = class_exists( 'Digispot_Checker_Registry' ) ? Digispot_Checker_Registry::instance() : null;
		$list     = array();
		foreach ( $checkers as $id => $c ) {
			if ( 'info' === $c['severity'] ) {
				continue;
			}
			$pack   = $registry ? (string) $registry->pack_of( $id ) : '';
			$def    = $pack && class_exists( 'Digispot_Audit_Packs' ) ? Digispot_Audit_Packs::get( $pack ) : null;
			$list[] = array(
				'id'             => $id,
				'name'           => $registry ? (string) $registry->name_of( $id, '' ) : $id,
				'pages'          => $c['pages'],
				'critical_pages' => $c['critical_pages'],
				'min_score'      => $c['min_score'],
				'pack'           => (string) ( $def['label'] ?? '' ),
			);
		}
		usort( $list, static function ( $a, $b ) {
			return ( $b['critical_pages'] > 0 ) <=> ( $a['critical_pages'] > 0 ) ?: ( $b['pages'] <=> $a['pages'] ?: strcmp( $a['id'], $b['id'] ) );
		} );

		$site_failing = array();
		if ( class_exists( 'Digispot_Site_Auditor' ) ) {
			$latest = Digispot_Site_Auditor::latest();
			foreach ( (array) ( $latest['results'] ?? array() ) as $r ) {
				if ( 'ignored' !== ( $r['status'] ?? '' ) && in_array( $r['severity'] ?? '', array( 'critical', 'warning' ), true ) ) {
					$site_failing[] = array(
						'id'       => (string) $r['checker_id'],
						'name'     => (string) ( $r['checker_name'] ?? $r['checker_id'] ),
						'message'  => (string) ( $r['message'] ?? '' ),
						'severity' => (string) $r['severity'],
						'score'    => (int) ( $r['score'] ?? 0 ),
					);
				}
			}
		}

		$decaying = 0;
		$cannibal = 0;
		$non_top3 = 0;
		if ( $this->gsc_on() ) {
			$decaying = count( $this->gsc()->decaying_pages( self::WINDOW ) );
			if ( class_exists( 'Digispot_GSC_Query_Helper' ) ) {
				$c        = ( new Digispot_GSC_Query_Helper() )->get_cannibalization( 50, '30d' );
				$cannibal = is_array( $c ) ? count( $c ) : 0;
			}
			foreach ( $this->query_rows() as $r ) {
				if ( $r['impressions'] >= self::MIN_IMPR && round( $r['position'] ) <= 3 && ! $this->is_brand( $r['query'] ) ) {
					$non_top3++;
				}
			}
		}
		$a = $this->audit_stats();
		return array(
			'blog_public'    => '0' !== (string) get_option( 'blog_public', '1' ),
			'checkers'       => $list,
			'site_failing'   => $site_failing,
			'decaying'       => $decaying,
			'cannibal'       => $cannibal,
			'thin'           => $a['thin'],
			'analyzed'       => $a['analyzed'],
			'critical_pages' => $a['critical_pages'],
			'non_brand_top3' => $non_top3,
		);
	}
}
