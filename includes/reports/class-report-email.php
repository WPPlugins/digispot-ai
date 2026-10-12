<?php
/**
 * Digispot_Report_Email
 *
 * Optional SEO report by email (off by default): weekly, every two weeks or
 * monthly, built only from data the site already holds (Search Console rows,
 * tracked keywords, audit scores, change history, index status, site health).
 * No remote calls, no remote images, no tracking pixels.
 *
 * Storage: option digispot_report_email (settings + last send status).
 * Schedule: one single event on digispot_report_email_event, at 08:00 site time
 * on Monday (weekly, every two weeks) or on the 1st (monthly). Each run books
 * the next one; ensure_schedule() repairs a missing or unwanted event on admin
 * and cron loads, so a failed run is retried at the next slot, never in a loop.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/reports
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Report_Email {

	const OPTION         = 'digispot_report_email';
	const CRON_HOOK      = 'digispot_report_email_event';
	const MAX_RECIPIENTS = 5;
	const SEND_HOUR      = 8;

	/** Search Console runs a few days behind; older tracked data than period + this is stale. */
	const STALE_GRACE_DAYS = 5;

	/** Report length in days per frequency. */
	const FREQUENCIES = array(
		'weekly'   => 7,
		'biweekly' => 14,
		'monthly'  => 30,
	);

	const SECTIONS = array( 'summary', 'keywords', 'pages', 'fixes', 'health', 'next' );

	/** Plain-text part for the message being sent (read by the phpmailer_init hook). */
	private static $alt_body = '';

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		if ( is_admin() || wp_doing_cron() ) {
			add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 30 );
		}
	}

	/* ------------------------------------------------------------ settings */

	/**
	 * @return array{enabled:bool,frequency:string,recipients:string[],sections:array<string,bool>,last_sent_at:?int,last_error_at:?int,last_skipped_at:?int}
	 */
	public static function settings() {
		$stored   = get_option( self::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$sections = array();
		foreach ( self::SECTIONS as $id ) {
			$sections[ $id ] = ! isset( $stored['sections'][ $id ] ) || ! empty( $stored['sections'][ $id ] );
		}
		$frequency = isset( $stored['frequency'] ) && isset( self::FREQUENCIES[ $stored['frequency'] ] ) ? $stored['frequency'] : 'weekly';
		return array(
			'enabled'         => ! empty( $stored['enabled'] ),
			'frequency'       => $frequency,
			'recipients'      => isset( $stored['recipients'] ) && is_array( $stored['recipients'] ) ? array_values( $stored['recipients'] ) : array(),
			'sections'        => $sections,
			'last_sent_at'    => ! empty( $stored['last_sent_at'] ) ? (int) $stored['last_sent_at'] : null,
			'last_error_at'   => ! empty( $stored['last_error_at'] ) ? (int) $stored['last_error_at'] : null,
			'last_skipped_at' => ! empty( $stored['last_skipped_at'] ) ? (int) $stored['last_skipped_at'] : null,
		);
	}

	/** Configured recipients, or the site admin email when none are set. */
	public static function effective_recipients() {
		$settings = self::settings();
		if ( ! empty( $settings['recipients'] ) ) {
			return $settings['recipients'];
		}
		$admin = get_option( 'admin_email' );
		return $admin ? array( $admin ) : array();
	}

	/**
	 * Merge a validated patch into the settings and fix the schedule to match.
	 *
	 * @param array $patch enabled (bool), frequency, recipients (valid emails), sections (id => bool).
	 * @return array settings()
	 */
	public static function save( array $patch ) {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$before = self::settings();

		if ( array_key_exists( 'enabled', $patch ) ) {
			$stored['enabled'] = (bool) $patch['enabled'];
		}
		if ( isset( $patch['frequency'] ) && isset( self::FREQUENCIES[ $patch['frequency'] ] ) ) {
			$stored['frequency'] = $patch['frequency'];
		}
		if ( isset( $patch['recipients'] ) && is_array( $patch['recipients'] ) ) {
			$stored['recipients'] = array_slice( array_values( array_unique( $patch['recipients'] ) ), 0, self::MAX_RECIPIENTS );
		}
		if ( isset( $patch['sections'] ) && is_array( $patch['sections'] ) ) {
			$sections = isset( $stored['sections'] ) && is_array( $stored['sections'] ) ? $stored['sections'] : array();
			foreach ( self::SECTIONS as $id ) {
				if ( array_key_exists( $id, $patch['sections'] ) ) {
					$sections[ $id ] = (bool) $patch['sections'][ $id ];
				}
			}
			$stored['sections'] = $sections;
		}
		update_option( self::OPTION, $stored, true );

		$after = self::settings();
		// A new frequency moves the next send to that frequency's slot.
		if ( $after['frequency'] !== $before['frequency'] ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		self::ensure_schedule();
		return $after;
	}

	/** Record one status field (last_sent_at, last_error_at, last_skipped_at). */
	private static function mark( $field ) {
		$stored           = get_option( self::OPTION, array() );
		$stored           = is_array( $stored ) ? $stored : array();
		$stored[ $field ] = time();
		if ( 'last_sent_at' === $field ) {
			unset( $stored['last_error_at'] );
		}
		update_option( self::OPTION, $stored, true );
	}

	/* ------------------------------------------------------------ schedule */

	/**
	 * Next send time: 08:00 site time on the coming Monday (weekly, biweekly)
	 * or on the coming 1st of the month (monthly).
	 *
	 * @param string   $frequency weekly|biweekly|monthly.
	 * @param int|null $from      Unix time to count from (default now).
	 * @return int Unix time.
	 */
	public static function next_run( $frequency, $from = null ) {
		$tz  = wp_timezone();
		$now = ( new DateTimeImmutable( '@' . ( null === $from ? time() : (int) $from ) ) )->setTimezone( $tz );
		if ( 'monthly' === $frequency ) {
			$slot = $now->setTime( self::SEND_HOUR, 0 );
			if ( '1' !== $now->format( 'j' ) || $now >= $slot ) {
				$slot = $now->modify( 'first day of next month' )->setTime( self::SEND_HOUR, 0 );
			}
			return $slot->getTimestamp();
		}
		$slot = $now->setTime( self::SEND_HOUR, 0 );
		if ( '1' !== $now->format( 'N' ) || $now >= $slot ) {
			$slot = $now->modify( 'next monday' )->setTime( self::SEND_HOUR, 0 );
		}
		return $slot->getTimestamp();
	}

	/** One event while enabled, none while disabled. */
	public static function ensure_schedule() {
		$settings = self::settings();
		$next     = wp_next_scheduled( self::CRON_HOOK );
		if ( $settings['enabled'] && ! $next ) {
			// Every two weeks: never book sooner than a week after the last send,
			// so a lost event does not turn the cadence weekly.
			$from = time();
			if ( 'biweekly' === $settings['frequency'] && $settings['last_sent_at'] ) {
				$from = max( $from, $settings['last_sent_at'] + 7 * DAY_IN_SECONDS );
			}
			wp_schedule_single_event( self::next_run( $settings['frequency'], $from ), self::CRON_HOOK );
		} elseif ( ! $settings['enabled'] && $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/** Remove the event (plugin deactivation). */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** Cron handler: build, send when there is something to say, book the next run. */
	public static function run() {
		$settings = self::settings();
		if ( ! $settings['enabled'] ) {
			self::unschedule();
			return;
		}

		try {
			$report = self::build( $settings['frequency'], $settings['sections'] );
			if ( empty( $report['has_content'] ) ) {
				self::mark( 'last_skipped_at' );
			} else {
				$recipients = self::effective_recipients();
				if ( $recipients && self::send( $recipients, $report ) ) {
					self::mark( 'last_sent_at' );
				} else {
					self::mark( 'last_error_at' );
				}
			}
		} catch ( \Throwable $e ) {
			Digispot_Logger::error( 'Digispot AI: email report failed', array( 'error' => $e->getMessage() ) );
			self::mark( 'last_error_at' );
		}

		// Every two weeks: skip one Monday.
		$from = 'biweekly' === $settings['frequency'] ? time() + 7 * DAY_IN_SECONDS : time();
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( self::next_run( $settings['frequency'], $from ), self::CRON_HOOK );
	}

	/* ---------------------------------------------------------------- build */

	/**
	 * Gather every section. A section that fails or has nothing to say is left out.
	 *
	 * @param string $frequency weekly|biweekly|monthly.
	 * @param array  $enabled   section id => bool (default all on).
	 * @return array{period:array,sections:array,has_content:bool}
	 */
	public static function build( $frequency = 'weekly', array $enabled = array() ) {
		$days   = self::FREQUENCIES[ $frequency ] ?? 7;
		$now    = time();
		$period = array(
			'days'     => $days,
			'from'     => wp_date( 'Y-m-d', $now - $days * DAY_IN_SECONDS ),
			'to'       => wp_date( 'Y-m-d', $now ),
			'since_ts' => $now - $days * DAY_IN_SECONDS,
			'until_ts' => null, // up to now
			'basis'    => 'days',
		);

		$gsc    = self::gsc_query();
		$gsc_on = $gsc && function_exists( 'digispot_google_services_is_gsc_connected' ) && digispot_google_services_is_gsc_connected();

		// With Search Console data, every section covers the same days as the
		// clicks summary: the N days ending on the newest day Google reported.
		if ( $gsc_on ) {
			$end = $gsc->coverage_through();
			if ( $end && self::is_fresh( $end, $days ) ) {
				$end_ts             = strtotime( $end . ' 00:00:00 UTC' );
				$period['from']     = gmdate( 'Y-m-d', $end_ts - ( $days - 1 ) * DAY_IN_SECONDS );
				$period['to']       = $end;
				$period['since_ts'] = self::site_day_start( $period['from'] );
				$period['until_ts'] = self::site_day_start( $end ) + DAY_IN_SECONDS;
				$period['basis']    = 'search_console';
			}
		}

		$ctx = array(
			'days'   => $days,
			'period' => $period,
			'gsc'    => $gsc,
			'gsc_on' => $gsc_on,
		);

		$sections = array();
		foreach ( array( 'summary', 'keywords', 'pages', 'fixes', 'health' ) as $id ) {
			if ( isset( $enabled[ $id ] ) && ! $enabled[ $id ] ) {
				continue;
			}
			try {
				$data = call_user_func( array( __CLASS__, 'section_' . $id ), $ctx );
			} catch ( \Throwable $e ) {
				Digispot_Logger::error( "Digispot AI: email report section {$id} failed", array( 'error' => $e->getMessage() ) );
				$data = null;
			}
			if ( ! empty( $data ) ) {
				$sections[ $id ] = $data;
			}
		}

		// Something new to say: Search Console numbers, keyword movers, losing
		// pages, changes made, health findings, or a site score that moved. A
		// score on its own that didn't change is not news, so no email is sent.
		$news = $sections;
		if ( isset( $news['summary'] ) && empty( $news['summary']['gsc'] ) ) {
			$score = $news['summary']['score'] ?? null;
			if ( ! is_array( $score ) || null === ( $score['previous'] ?? null ) || (int) $score['previous'] === (int) $score['current'] ) {
				unset( $news['summary'] );
			}
		}
		$has_content = ! empty( $news );
		if ( $has_content && ( ! isset( $enabled['next'] ) || $enabled['next'] ) ) {
			try {
				$sections['next'] = self::section_next( $sections, $ctx );
			} catch ( \Throwable $e ) {
				Digispot_Logger::error( 'Digispot AI: email report section next failed', array( 'error' => $e->getMessage() ) );
			}
		}

		$period['label'] = self::range_label( $period['from'], $period['to'] );
		if ( 'days' === $period['basis'] ) {
			/* translators: 1: number of days, 2: date range */
			$period['label'] = sprintf( _n( 'last %1$s day, %2$s', 'last %1$s days, %2$s', $days, 'digispot-ai' ), number_format_i18n( $days ), $period['label'] );
		}

		return array(
			'period'      => $period,
			'sections'    => $sections,
			'has_content' => $has_content,
		);
	}

	/**
	 * Is a Search Console day recent enough to report on? Stalled syncs (still
	 * "connected") must not repeat an old period as if it were this one.
	 */
	private static function is_fresh( $ymd, $days ) {
		return strtotime( $ymd . ' 00:00:00 UTC' ) >= strtotime( gmdate( 'Y-m-d' ) . ' 00:00:00 UTC' ) - ( (int) $days + self::STALE_GRACE_DAYS ) * DAY_IN_SECONDS;
	}

	/** Unix time of 00:00 site time on a Y-m-d day. */
	private static function site_day_start( $ymd ) {
		try {
			return ( new DateTimeImmutable( $ymd . ' 00:00:00', wp_timezone() ) )->getTimestamp();
		} catch ( \Throwable $e ) {
			return (int) strtotime( $ymd . ' 00:00:00 UTC' );
		}
	}

	/** @return Digispot_GSC_Daily_Query|null */
	private static function gsc_query() {
		if ( ! class_exists( 'Digispot_GSC_Daily_Query' ) ) {
			$file = DIGISPOT_AI_PLUGIN_DIR . 'includes/google-services/queries/class-gsc-daily-query.php';
			if ( ! file_exists( $file ) ) {
				return null;
			}
			require_once $file;
		}
		global $wpdb;
		if ( ! Digispot_Database_Helper::table_exists( $wpdb->prefix . 'digispot_gsc_daily' ) ) {
			return null;
		}
		return new Digispot_GSC_Daily_Query();
	}

	/** Search Console totals against the previous period, plus the site score change. */
	private static function section_summary( array $ctx ) {
		$out = array();
		if ( 'search_console' === $ctx['period']['basis'] ) {
			$days    = $ctx['days'];
			$from    = $ctx['period']['from'];
			$end     = $ctx['period']['to'];
			$end_ts  = strtotime( $end . ' 00:00:00 UTC' );
			$p_from  = gmdate( 'Y-m-d', $end_ts - ( 2 * $days - 1 ) * DAY_IN_SECONDS );
			$p_to    = gmdate( 'Y-m-d', $end_ts - $days * DAY_IN_SECONDS );
			$current = $ctx['gsc']->totals_between( $from, $end );
			$before  = $ctx['gsc']->totals_between( $p_from, $p_to );
			if ( $current['impressions'] > 0 || $before['impressions'] > 0 ) {
				$out['gsc'] = array(
					'from'     => $from,
					'to'       => $end,
					'current'  => $current,
					'previous' => $before,
				);
			}
		}
		$score = self::site_score_change( $ctx['period']['since_ts'] );
		if ( null !== $score ) {
			$out['score'] = $score;
		}
		return $out;
	}

	/**
	 * Average audit score of published content now, and at the start of the
	 * period (each page's last score before then).
	 *
	 * @return array{current:int,previous:?int}|null
	 */
	private static function site_score_change( $since_ts ) {
		global $wpdb;
		$analysis = $wpdb->prefix . 'digispot_seo_analysis';
		$history  = $wpdb->prefix . 'digispot_seo_history';
		if ( ! Digispot_Database_Helper::table_exists( $analysis ) ) {
			return null;
		}
		$types        = array_values( (array) apply_filters( 'digispot_seo_supported_post_types', array( 'post', 'page' ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$current      = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table; placeholders built above.
				"SELECT ROUND(AVG(a.overall_score)) FROM {$analysis} a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id WHERE p.post_status = 'publish' AND p.post_type IN ($placeholders)",
				$types
			)
		);
		if ( null === $current ) {
			return null;
		}
		$previous = null;
		if ( Digispot_Database_Helper::table_exists( $history ) ) {
			$since    = wp_date( 'Y-m-d H:i:s', $since_ts ); // analyzed_at is site time.
			// Each page's score when the period started: its current analysis if
			// that ran before the start, otherwise the newest snapshot before it
			// (a snapshot holds the analysis it replaced, stamped with that run's time).
			$previous = $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin tables; placeholders built above.
					"SELECT ROUND(AVG(CASE WHEN a.last_analyzed < %s THEN a.overall_score ELSE h.overall_score END))
					 FROM {$analysis} a
					 INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id
					 LEFT JOIN (SELECT h2.post_id, MAX(h2.id) AS hid FROM {$history} h2
					   INNER JOIN (SELECT post_id, MAX(analyzed_at) AS m FROM {$history} WHERE analyzed_at < %s GROUP BY post_id) t
					     ON t.post_id = h2.post_id AND t.m = h2.analyzed_at
					   GROUP BY h2.post_id) x ON x.post_id = a.post_id
					 LEFT JOIN {$history} h ON h.id = x.hid
					 WHERE p.post_status = 'publish' AND p.post_type IN ($placeholders)
					   AND ( a.last_analyzed < %s OR h.id IS NOT NULL )",
					array_merge( array( $since, $since ), $types, array( $since ) )
				)
			);
		}
		return array(
			'current'  => (int) $current,
			'previous' => null === $previous ? null : (int) $previous,
		);
	}

	/** Top tracked keyword winners and losers for the period. */
	private static function section_keywords( array $ctx ) {
		if ( ! $ctx['gsc_on'] || ! class_exists( 'Digispot_Tracked_Keywords' ) || ! Digispot_Tracked_Keywords::ready() ) {
			return null;
		}
		// History stops when Search Console does (disconnected, expired access):
		// never repeat an old period's movers as if they were this period's.
		$end = Digispot_Tracked_Keywords::periods( $ctx['days'] )['end'];
		if ( ! $end || ! self::is_fresh( $end, $ctx['days'] ) ) {
			return null;
		}
		$summary = Digispot_Tracked_Keywords::summary( $ctx['days'], 5 );
		if ( empty( $summary['winners'] ) && empty( $summary['losers'] ) ) {
			return null;
		}
		$slim = static function ( array $rows ) {
			return array_map(
				static function ( $r ) {
					return array(
						'keyword'           => $r['keyword'],
						'position'          => $r['position'],
						'previous_position' => $r['previous_position'],
						'movement'          => $r['movement'],
						'state'             => $r['state'],
					);
				},
				$rows
			);
		};
		return array(
			'winners' => $slim( $summary['winners'] ),
			'losers'  => $slim( $summary['losers'] ),
			'tracked' => $summary['tracked'],
		);
	}

	/** Pages whose clicks fell most, with the searches they stopped showing for. */
	private static function section_pages( array $ctx ) {
		if ( ! $ctx['gsc'] || ! $ctx['gsc_on'] ) {
			return null;
		}
		$pages = $ctx['gsc']->decaying_pages( $ctx['days'], 5, 25.0, 3 );
		if ( empty( $pages ) ) {
			return null;
		}
		$out = array();
		foreach ( $pages as $page ) {
			$resolved = class_exists( 'Digispot_GSC_Query_Helper' ) ? Digispot_GSC_Query_Helper::resolve_slug_key( $page['page_key'] ) : array(
				'post_id' => null,
				'url'     => home_url( '/' . $page['page_key'] ),
				'title'   => $page['page_key'],
			);
			$out[] = array(
				'title'       => $resolved['title'],
				'url'         => $resolved['url'],
				'post_id'     => $resolved['post_id'],
				'clicks_now'  => $page['clicks_now'],
				'clicks_prev' => $page['clicks_prev'],
				'drop_pct'    => $page['drop_pct'],
				'lost'        => wp_list_pluck( $ctx['gsc']->page_lost_queries( $page['page_key'], $ctx['days'], 3 ), 'query' ),
			);
		}
		return array( 'pages' => $out );
	}

	/** SEO changes made in the period, by where they came from. */
	private static function section_fixes( array $ctx ) {
		if ( ! class_exists( 'Digispot_Fix_Log' ) ) {
			return null;
		}
		$totals = Digispot_Fix_Log::totals_since( gmdate( 'Y-m-d H:i:s', $ctx['period']['since_ts'] ), null === $ctx['period']['until_ts'] ? '' : gmdate( 'Y-m-d H:i:s', $ctx['period']['until_ts'] ) );
		return $totals['changes'] > 0 ? $totals : null;
	}

	/** Index status counts and critical site-wide findings. */
	private static function section_health( array $ctx ) {
		$out = array();
		if ( $ctx['gsc_on'] && class_exists( 'Digispot_GSC_Index_Inspector' ) ) {
			$index = Digispot_GSC_Index_Inspector::summary();
			if ( ! empty( $index['inspected'] ) ) {
				$out['index'] = array(
					'indexed'     => (int) ( $index['counts']['indexed'] ?? 0 ),
					'not_indexed' => (int) ( $index['counts']['not_indexed'] ?? 0 ),
					'excluded'    => (int) ( $index['counts']['excluded'] ?? 0 ),
				);
			}
		}
		if ( class_exists( 'Digispot_Site_Auditor' ) ) {
			$latest = Digispot_Site_Auditor::latest();
			$ack    = get_option( Digispot_Site_Auditor::OPTION_ACK, array() );
			$ack    = is_array( $ack ) ? $ack : array();
			$found  = array();
			foreach ( (array) ( $latest['results'] ?? array() ) as $result ) {
				// Broken links get their own line below, with a count and a link.
				if ( 'site_broken_links' === ( $result['checker_id'] ?? '' ) ) {
					continue;
				}
				if ( 'critical' === ( $result['severity'] ?? '' ) && ! isset( $ack[ $result['checker_id'] ?? '' ] ) ) {
					$found[] = (string) $result['message'];
				}
			}
			if ( $found ) {
				$out['critical'] = array_slice( $found, 0, 5 );
			}
		}
		if ( class_exists( 'Digispot_Link_Health' ) && Digispot_Link_Health::enabled() && Digispot_Link_Health::ready() ) {
			$broken = (int) Digispot_Link_Health::summary()['broken'];
			if ( $broken > 0 ) {
				$out['broken_links'] = array(
					'count' => $broken,
					'url'   => admin_url( 'admin.php?page=digispot-ai' ) . '#/technical/broken-links',
				);
			}
		}
		return $out;
	}

	/** The one thing to do next, with a link into the plugin. */
	private static function section_next( array $sections, array $ctx ) {
		$app = admin_url( 'admin.php?page=digispot-ai' );
		if ( ! empty( $sections['health']['critical'] ) ) {
			return array(
				'text'  => sprintf( /* translators: %s: site-wide issue */ __( 'Fix the site-wide issue first: %s', 'digispot-ai' ), $sections['health']['critical'][0] ),
				'label' => __( 'Open Site setup', 'digispot-ai' ),
				'url'   => $app . '#/',
			);
		}
		if ( ! empty( $sections['pages']['pages'][0] ) ) {
			$page = $sections['pages']['pages'][0];
			return array(
				'text'  => sprintf( /* translators: %s: page title */ __( 'Refresh “%s”: it lost the most clicks. Check it still answers the searches it used to show for.', 'digispot-ai' ), $page['title'] ),
				'label' => __( 'Open the page report', 'digispot-ai' ),
				'url'   => $page['post_id'] ? $app . '#/seo-audit/' . (int) $page['post_id'] : $app . '#/performance',
			);
		}
		if ( ! empty( $sections['keywords']['losers'][0] ) ) {
			return array(
				'text'  => sprintf( /* translators: %s: keyword */ __( 'Look at “%s”: it dropped the most among your tracked keywords.', 'digispot-ai' ), $sections['keywords']['losers'][0]['keyword'] ),
				'label' => __( 'See tracked keywords', 'digispot-ai' ),
				'url'   => $app . '#/content/keywords?view=tracked',
			);
		}
		if ( ! empty( $sections['health']['broken_links'] ) ) {
			$n = (int) $sections['health']['broken_links']['count'];
			return array(
				/* translators: %s: number of broken links */
				'text'  => sprintf( _n( 'Fix the %s broken link on your pages: change it, remove it or add a redirect in one click.', 'Fix the %s broken links on your pages: change, remove or redirect each one in one click.', $n, 'digispot-ai' ), number_format_i18n( $n ) ),
				'label' => __( 'Open Broken links', 'digispot-ai' ),
				'url'   => $sections['health']['broken_links']['url'],
			);
		}
		if ( ! $ctx['gsc_on'] ) {
			return array(
				'text'  => __( 'Connect Search Console to see clicks, positions and pages losing traffic in this report.', 'digispot-ai' ),
				'label' => __( 'Connect Search Console', 'digispot-ai' ),
				'url'   => $app . '#/settings/connections',
			);
		}
		if ( empty( $sections['keywords'] ) ) {
			return array(
				'text'  => __( 'Pick the keywords you care about and this report will show how they move.', 'digispot-ai' ),
				'label' => __( 'Track keywords', 'digispot-ai' ),
				'url'   => $app . '#/content/keywords?view=tracked',
			);
		}
		return array(
			'text'  => __( 'Work through the open issues on your pages, starting with the most visited.', 'digispot-ai' ),
			'label' => __( 'Open SEO Audit', 'digispot-ai' ),
			'url'   => $app . '#/seo-audit',
		);
	}

	/* --------------------------------------------------------------- render */

	private static function range_label( $from, $to ) {
		$f = strtotime( $from . ' 12:00:00' );
		$t = strtotime( $to . ' 12:00:00' );
		if ( ! $f || ! $t ) {
			return '';
		}
		/* translators: 1: start date, 2: end date */
		return sprintf( __( '%1$s – %2$s', 'digispot-ai' ), date_i18n( 'M j', $f ), date_i18n( 'M j, Y', $t ) );
	}

	public static function subject( array $report ) {
		/* translators: 1: site name, 2: date range */
		return sprintf( __( '[%1$s] SEO report: %2$s', 'digispot-ai' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $report['period']['label'] );
	}

	private static function source_label( $source ) {
		$labels = array(
			'editor'          => __( 'In the editor', 'digispot-ai' ),
			'quick_edit'      => __( 'Quick edit', 'digispot-ai' ),
			'bulk'            => __( 'Bulk edit', 'digispot-ai' ),
			'manual'          => __( 'Digispot screens', 'digispot-ai' ),
			'ai'              => __( 'AI', 'digispot-ai' ),
			'fix'             => __( 'One-click fixes', 'digispot-ai' ),
			'import'          => __( 'Import', 'digispot-ai' ),
			'agent'           => __( 'AI agent', 'digispot-ai' ),
			'cli'             => 'WP-CLI',
			'system'          => __( 'Automatic', 'digispot-ai' ),
			'link_suggestion' => __( 'Link suggestions', 'digispot-ai' ),
			'link_health'     => __( 'Broken links', 'digispot-ai' ),
		);
		return $labels[ $source ] ?? $source;
	}

	/** "+12%" / "−3%" / "" when there is no base. */
	private static function pct_change( $now, $before ) {
		if ( $before <= 0 ) {
			return '';
		}
		$pct = round( ( $now - $before ) / $before * 100 );
		return ( $pct > 0 ? '+' : ( $pct < 0 ? '−' : '±' ) ) . abs( $pct ) . '%';
	}

	private static function section_titles() {
		return array(
			'summary'  => __( 'At a glance', 'digispot-ai' ),
			'keywords' => __( 'Tracked keywords', 'digispot-ai' ),
			'pages'    => __( 'Pages losing clicks', 'digispot-ai' ),
			'fixes'    => __( 'SEO changes made', 'digispot-ai' ),
			'health'   => __( 'Site setup', 'digispot-ai' ),
			'next'     => __( 'Do this next', 'digispot-ai' ),
		);
	}

	/** Two-bar comparison drawn with table cells (no images). */
	private static function bars( $now, $before ) {
		$max  = max( 1, $now, $before );
		$cell = static function ( $value, $color, $label ) use ( $max ) {
			$w = max( 1, (int) round( $value / $max * 100 ) );
			return '<tr><td style="padding:2px 8px 2px 0;font-size:11px;color:#50575e;white-space:nowrap;width:70px">' . esc_html( $label ) . '</td><td style="padding:2px 0"><table role="presentation" cellpadding="0" cellspacing="0" width="100%"><tr><td width="' . $w . '%" style="background:' . $color . ';height:8px;font-size:0;line-height:0">&nbsp;</td><td style="font-size:0;line-height:0">&nbsp;</td></tr></table></td></tr>';
		};
		return '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="margin-top:6px">'
			. $cell( $now, '#2271b1', __( 'This period', 'digispot-ai' ) )
			. $cell( $before, '#c3c4c7', __( 'Before', 'digispot-ai' ) )
			. '</table>';
	}

	private static function metric( $label, $value, $change, $good ) {
		$color = '' === $change ? '#50575e' : ( $good ? '#00a32a' : '#d63638' );
		return '<td valign="top" style="padding:8px;border:1px solid #dcdcde;border-radius:6px;width:25%">'
			. '<div style="font-size:11px;color:#50575e">' . esc_html( $label ) . '</div>'
			. '<div style="font-size:20px;font-weight:700;color:#1e1e1e">' . esc_html( $value ) . '</div>'
			. ( '' !== $change ? '<div style="font-size:11px;font-weight:600;color:' . $color . '">' . esc_html( $change ) . '</div>' : '' )
			. '</td>';
	}

	/** HTML body: table layout, inline styles, the site icon is the only image. */
	public static function render_html( array $report ) {
		$s      = $report['sections'];
		$titles = self::section_titles();
		$name   = get_bloginfo( 'name' );
		$icon   = function_exists( 'get_site_icon_url' ) ? get_site_icon_url( 64 ) : '';
		$td     = 'font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.5;color:#1e1e1e';
		$blocks = array();

		if ( isset( $s['summary'] ) ) {
			$cells = '';
			if ( isset( $s['summary']['gsc'] ) ) {
				$c      = $s['summary']['gsc']['current'];
				$p      = $s['summary']['gsc']['previous'];
				$cells .= self::metric( __( 'Clicks', 'digispot-ai' ), number_format_i18n( $c['clicks'] ), self::pct_change( $c['clicks'], $p['clicks'] ), $c['clicks'] >= $p['clicks'] );
				$cells .= self::metric( __( 'Impressions', 'digispot-ai' ), number_format_i18n( $c['impressions'] ), self::pct_change( $c['impressions'], $p['impressions'] ), $c['impressions'] >= $p['impressions'] );
				$pos_change = ( $c['position'] > 0 && $p['position'] > 0 ) ? sprintf( '%s%s', $c['position'] <= $p['position'] ? '↑ ' : '↓ ', number_format_i18n( abs( $c['position'] - $p['position'] ), 1 ) ) : '';
				$cells     .= self::metric( __( 'Avg. position', 'digispot-ai' ), $c['position'] > 0 ? number_format_i18n( $c['position'], 1 ) : '—', $pos_change, $c['position'] <= $p['position'] );
			}
			if ( isset( $s['summary']['score'] ) ) {
				$sc     = $s['summary']['score'];
				$diff   = null === $sc['previous'] ? null : $sc['current'] - $sc['previous'];
				$cells .= self::metric( __( 'Site score', 'digispot-ai' ), (string) $sc['current'], null === $diff ? '' : ( $diff > 0 ? '+' : ( $diff < 0 ? '−' : '±' ) ) . abs( $diff ), null === $diff || $diff >= 0 );
			}
			$inner = '<table role="presentation" cellpadding="0" cellspacing="6" width="100%"><tr>' . $cells . '</tr></table>';
			if ( isset( $s['summary']['gsc'] ) ) {
				$inner .= '<div style="font-size:12px;color:#50575e;margin-top:6px">' . esc_html__( 'Clicks from Google search', 'digispot-ai' ) . '</div>'
					. self::bars( $s['summary']['gsc']['current']['clicks'], $s['summary']['gsc']['previous']['clicks'] );
			}
			$blocks['summary'] = $inner;
		}

		if ( isset( $s['keywords'] ) ) {
			$rows = '';
			foreach ( array( 'winners' => '#00a32a', 'losers' => '#d63638' ) as $group => $color ) {
				foreach ( $s['keywords'][ $group ] as $k ) {
					$pos   = null === $k['position'] ? __( 'not seen', 'digispot-ai' ) : number_format_i18n( $k['position'], 1 );
					$move  = 'new' === $k['state'] ? __( 'new', 'digispot-ai' ) : ( 'lost' === $k['state'] ? __( 'dropped out', 'digispot-ai' ) : ( $k['movement'] < 0 ? '↑ ' : '↓ ' ) . number_format_i18n( abs( $k['movement'] ), 1 ) );
					$rows .= '<tr><td style="padding:6px 8px;border-top:1px solid #f0f0f1">' . esc_html( $k['keyword'] ) . '</td><td style="padding:6px 8px;border-top:1px solid #f0f0f1;text-align:right;white-space:nowrap">' . esc_html( $pos ) . '</td><td style="padding:6px 8px;border-top:1px solid #f0f0f1;text-align:right;white-space:nowrap;font-weight:600;color:' . $color . '">' . esc_html( $move ) . '</td></tr>';
				}
			}
			$blocks['keywords'] = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="font-size:13px"><tr style="color:#50575e;font-size:11px"><td style="padding:4px 8px">' . esc_html__( 'Keyword', 'digispot-ai' ) . '</td><td style="padding:4px 8px;text-align:right">' . esc_html__( 'Position', 'digispot-ai' ) . '</td><td style="padding:4px 8px;text-align:right">' . esc_html__( 'Change', 'digispot-ai' ) . '</td></tr>' . $rows . '</table>';
		}

		if ( isset( $s['pages'] ) ) {
			$items = '';
			foreach ( $s['pages']['pages'] as $page ) {
				$items .= '<tr><td style="padding:6px 0;border-top:1px solid #f0f0f1"><a href="' . esc_url( $page['url'] ) . '" style="color:#2271b1;text-decoration:none;font-weight:600">' . esc_html( $page['title'] ) . '</a>'
					/* translators: 1: clicks now, 2: clicks before, 3: percent drop */
					. '<div style="font-size:12px;color:#50575e">' . esc_html( sprintf( __( '%1$s clicks, down from %2$s (−%3$s%%)', 'digispot-ai' ), number_format_i18n( $page['clicks_now'] ), number_format_i18n( $page['clicks_prev'] ), number_format_i18n( $page['drop_pct'] ) ) ) . '</div>'
					/* translators: %s: comma-separated searches */
					. ( $page['lost'] ? '<div style="font-size:12px;color:#50575e">' . esc_html( sprintf( __( 'Shows less for: %s', 'digispot-ai' ), implode( ', ', $page['lost'] ) ) ) . '</div>' : '' )
					. '</td></tr>';
			}
			$blocks['pages'] = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%">' . $items . '</table>';
		}

		if ( isset( $s['fixes'] ) ) {
			$f     = $s['fixes'];
			$parts = array();
			foreach ( $f['by_source'] as $source => $n ) {
				$parts[] = esc_html( self::source_label( $source ) ) . ' ' . (int) $n;
			}
			/* translators: 1: number of changes, 2: number of pages */
			$blocks['fixes'] = '<p style="margin:0">' . esc_html( sprintf( _n( '%1$s change on %2$s page.', '%1$s changes on %2$s pages.', $f['changes'], 'digispot-ai' ), number_format_i18n( $f['changes'] ), number_format_i18n( $f['pages'] ) ) ) . '</p>'
				. '<p style="margin:4px 0 0;font-size:12px;color:#50575e">' . implode( ' · ', $parts ) . '</p>';
		}

		if ( isset( $s['health'] ) ) {
			$inner = '';
			if ( isset( $s['health']['index'] ) ) {
				$i = $s['health']['index'];
				/* translators: 1: indexed pages, 2: not indexed, 3: excluded */
				$inner .= '<p style="margin:0">' . esc_html( sprintf( __( 'In Google: %1$s indexed · %2$s not indexed · %3$s excluded', 'digispot-ai' ), number_format_i18n( $i['indexed'] ), number_format_i18n( $i['not_indexed'] ), number_format_i18n( $i['excluded'] ) ) ) . '</p>';
			}
			if ( isset( $s['health']['broken_links'] ) ) {
				$b      = $s['health']['broken_links'];
				$inner .= '<p style="margin:6px 0 0">' . esc_html( sprintf( /* translators: %s: number of broken links */ _n( '%s broken link on your pages.', '%s broken links on your pages.', $b['count'], 'digispot-ai' ), number_format_i18n( $b['count'] ) ) )
					. ' <a href="' . esc_url( $b['url'] ) . '" style="color:#2271b1">' . esc_html__( 'Fix them', 'digispot-ai' ) . '</a></p>';
			}
			if ( isset( $s['health']['critical'] ) ) {
				$inner .= '<ul style="margin:6px 0 0;padding-left:18px;color:#d63638">';
				foreach ( $s['health']['critical'] as $msg ) {
					$inner .= '<li>' . esc_html( $msg ) . '</li>';
				}
				$inner .= '</ul>';
			}
			$blocks['health'] = $inner;
		}

		if ( isset( $s['next'] ) ) {
			$blocks['next'] = '<p style="margin:0 0 10px">' . esc_html( $s['next']['text'] ) . '</p>'
				. '<a href="' . esc_url( $s['next']['url'] ) . '" style="display:inline-block;background:#2271b1;color:#ffffff;text-decoration:none;font-weight:600;padding:8px 14px;border-radius:4px">' . esc_html( $s['next']['label'] ) . '</a>';
		}

		$body = '';
		foreach ( $blocks as $id => $inner ) {
			$body .= '<tr><td style="padding:16px 20px;border-top:1px solid #dcdcde;' . $td . '">'
				. '<div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#50575e;margin-bottom:8px">' . esc_html( $titles[ $id ] ) . '</div>'
				. $inner . '</td></tr>';
		}
		if ( '' === $body ) {
			$body = '<tr><td style="padding:16px 20px;border-top:1px solid #dcdcde;' . $td . '">' . esc_html__( 'Nothing to report for this period yet. Reports fill in as your pages are audited and Search Console data arrives.', 'digispot-ai' ) . '</td></tr>';
		}

		$header = '<tr><td style="padding:16px 20px;' . $td . '">'
			. ( $icon ? '<img src="' . esc_url( $icon ) . '" width="32" height="32" alt="" style="vertical-align:middle;border-radius:4px;margin-right:8px">' : '' )
			. '<span style="font-size:16px;font-weight:700;vertical-align:middle">' . esc_html( $name ) . '</span>'
			. '<div style="font-size:13px;color:#50575e;margin-top:4px">' . esc_html( sprintf( /* translators: %s: date range */ __( 'SEO report · %s', 'digispot-ai' ), $report['period']['label'] ) ) . '</div>'
			. '</td></tr>';

		$footer = '<tr><td style="padding:12px 20px;border-top:1px solid #dcdcde;font-family:Arial,sans-serif;font-size:11px;color:#50575e">'
			. esc_html__( 'Sent by Digispot AI from your own site data. Change or turn off this email under Settings → Modules → Email report.', 'digispot-ai' )
			. ' <a href="' . esc_url( admin_url( 'admin.php?page=digispot-ai#/settings/modules' ) ) . '" style="color:#2271b1">' . esc_html__( 'Email settings', 'digispot-ai' ) . '</a></td></tr>';

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( self::subject( $report ) ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f6f7f7">'
			. '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="background:#f6f7f7"><tr><td align="center" style="padding:24px 12px">'
			. '<table role="presentation" cellpadding="0" cellspacing="0" width="600" style="max-width:600px;width:100%;background:#ffffff;border:1px solid #dcdcde;border-radius:8px">'
			. $header . $body . $footer
			. '</table></td></tr></table></body></html>';
	}

	/** Plain-text part with the same content. */
	public static function render_text( array $report ) {
		$s      = $report['sections'];
		$titles = self::section_titles();
		$lines  = array( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), sprintf( /* translators: %s: date range */ __( 'SEO report · %s', 'digispot-ai' ), $report['period']['label'] ), '' );

		foreach ( $s as $id => $data ) {
			$lines[] = strtoupper( $titles[ $id ] );
			switch ( $id ) {
				case 'summary':
					if ( isset( $data['gsc'] ) ) {
						$c       = $data['gsc']['current'];
						$p       = $data['gsc']['previous'];
						$lines[] = sprintf( '%s: %s %s', __( 'Clicks', 'digispot-ai' ), number_format_i18n( $c['clicks'] ), self::pct_change( $c['clicks'], $p['clicks'] ) );
						$lines[] = sprintf( '%s: %s %s', __( 'Impressions', 'digispot-ai' ), number_format_i18n( $c['impressions'] ), self::pct_change( $c['impressions'], $p['impressions'] ) );
						$lines[] = sprintf( '%s: %s', __( 'Avg. position', 'digispot-ai' ), $c['position'] > 0 ? number_format_i18n( $c['position'], 1 ) : '—' );
					}
					if ( isset( $data['score'] ) ) {
						$lines[] = sprintf( '%s: %d', __( 'Site score', 'digispot-ai' ), $data['score']['current'] ) . ( null !== $data['score']['previous'] ? sprintf( ' (%+d)', $data['score']['current'] - $data['score']['previous'] ) : '' );
					}
					break;
				case 'keywords':
					foreach ( array_merge( $data['winners'], $data['losers'] ) as $k ) {
						$lines[] = sprintf( '- %s: %s (%s)', $k['keyword'], null === $k['position'] ? __( 'not seen', 'digispot-ai' ) : number_format_i18n( $k['position'], 1 ), 'new' === $k['state'] ? __( 'new', 'digispot-ai' ) : ( 'lost' === $k['state'] ? __( 'dropped out', 'digispot-ai' ) : sprintf( '%+.1f', $k['movement'] ) ) );
					}
					break;
				case 'pages':
					foreach ( $data['pages'] as $page ) {
						/* translators: 1: page title, 2: clicks now, 3: clicks before */
						$lines[] = sprintf( __( '- %1$s: %2$s clicks, down from %3$s', 'digispot-ai' ), $page['title'], number_format_i18n( $page['clicks_now'] ), number_format_i18n( $page['clicks_prev'] ) ) . ' ' . $page['url'];
					}
					break;
				case 'fixes':
					/* translators: 1: number of changes, 2: number of pages */
					$lines[] = sprintf( _n( '%1$s change on %2$s page.', '%1$s changes on %2$s pages.', $data['changes'], 'digispot-ai' ), number_format_i18n( $data['changes'] ), number_format_i18n( $data['pages'] ) );
					break;
				case 'health':
					if ( isset( $data['index'] ) ) {
						/* translators: 1: indexed pages, 2: not indexed, 3: excluded */
						$lines[] = sprintf( __( 'In Google: %1$s indexed · %2$s not indexed · %3$s excluded', 'digispot-ai' ), $data['index']['indexed'], $data['index']['not_indexed'], $data['index']['excluded'] );
					}
					if ( isset( $data['broken_links'] ) ) {
						/* translators: %s: number of broken links */
						$lines[] = sprintf( _n( '%s broken link on your pages.', '%s broken links on your pages.', $data['broken_links']['count'], 'digispot-ai' ), $data['broken_links']['count'] ) . ' ' . $data['broken_links']['url'];
					}
					foreach ( $data['critical'] ?? array() as $msg ) {
						$lines[] = '- ' . $msg;
					}
					break;
				case 'next':
					$lines[] = $data['text'];
					$lines[] = $data['url'];
					break;
			}
			$lines[] = '';
		}
		$lines[] = __( 'Change or turn off this email under Settings → Modules → Email report.', 'digispot-ai' );
		return implode( "\n", $lines );
	}

	/* ----------------------------------------------------------------- send */

	/** phpmailer_init: add the plain-text part to the message being sent. */
	public static function add_alt_body( $phpmailer ) {
		if ( '' !== self::$alt_body ) {
			$phpmailer->AltBody = self::$alt_body; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
	}

	/**
	 * @param string[] $recipients
	 * @param array    $report     build() result.
	 * @return bool
	 */
	public static function send( array $recipients, array $report ) {
		self::$alt_body = self::render_text( $report );
		add_action( 'phpmailer_init', array( __CLASS__, 'add_alt_body' ) );
		try {
			$sent = wp_mail( $recipients, self::subject( $report ), self::render_html( $report ), array( 'Content-Type: text/html; charset=UTF-8' ) );
		} finally {
			remove_action( 'phpmailer_init', array( __CLASS__, 'add_alt_body' ) );
			self::$alt_body = '';
		}
		if ( ! $sent ) {
			Digispot_Logger::error( 'Digispot AI: email report could not be sent', array( 'recipients' => count( $recipients ) ) );
		}
		return (bool) $sent;
	}

	/** Build with the saved settings (preview and test). */
	public static function current_report() {
		$settings = self::settings();
		return self::build( $settings['frequency'], $settings['sections'] );
	}
}
