<?php
/**
 * Digispot_Site_Auditor
 *
 * Runs the scope='site' checkers (https, sitemap, analytics_setup — more
 * arrive in B3) once per audit run instead of once per page, and stores the
 * result as a single "Site health" snapshot the Dashboard reads. Site-wide
 * problems (no HTTPS, no sitemap, …) used to be reported on every single
 * page; they now show up once here.
 *
 * Storage: latest-only in an option (R7 — one row of data, no table) plus a
 * 30-run ring buffer for a trend line. Never depends
 * on Digispot_SEO_Run_Manager::complete_run(), which nothing calls today (R8).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-registry.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-scoring.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-source.php';

class Digispot_Site_Auditor {

	const OPTION_LATEST  = 'digispot_site_audit';
	const OPTION_HISTORY = 'digispot_site_audit_history';
	const OPTION_ACK     = 'digispot_site_audit_ack';
	const LOCK_TRANSIENT = 'digispot_site_audit_lock';
	const HISTORY_LIMIT  = 30;
	const LOCK_SECONDS   = 60;

	/**
	 * The page whose fetched HTML/permalink stands in for "the site" when a
	 * site-scope checker needs a document to read (e.g. analytics tags in
	 * rendered HTML). Same precedence Digispot_Checker_Base::is_representative_page()
	 * used before this class existed: static front page -> posts page ->
	 * oldest published post/page. Cached 1h (unchanged from the prior
	 * per-checker cache key so warm caches carry over).
	 *
	 * @return int 0 when the site has no publishable content at all.
	 */
	public static function representative_post_id() {
		$front_page = (int) get_option( 'page_on_front' );
		if ( $front_page > 0 ) {
			return $front_page;
		}

		$blog_page = (int) get_option( 'page_for_posts' );
		if ( $blog_page > 0 ) {
			return $blog_page;
		}

		global $wpdb;
		$oldest = wp_cache_get( 'digispot_representative_page' );
		if ( false === $oldest ) {
			$oldest = (int) $wpdb->get_var(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post', 'page') ORDER BY post_date ASC LIMIT 1"
			);
			wp_cache_set( 'digispot_representative_page', $oldest, '', HOUR_IN_SECONDS );
		}

		return (int) $oldest;
	}

	/**
	 * Run every active scope='site' checker once and store the result.
	 * Locked for LOCK_SECONDS so a double-click (or the daily cron landing
	 * mid-manual-run) returns the previous result with a note instead of
	 * running twice; the lock is left to expire naturally rather than
	 * cleared on completion, matching the "already running" UX for rapid
	 * repeat clicks even though a single run is normally sub-second.
	 *
	 * @param string $trigger 'manual'|'site_audit'|'daily'
	 * @return array Stored snapshot (see class docblock), plus 'note' when locked.
	 */
	public function run( $trigger = 'manual' ) {
		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			$latest = self::latest();
			if ( $latest ) {
				$latest['note'] = __( 'A check is already running.', 'digispot-ai' );
				return $latest;
			}
		}
		set_transient( self::LOCK_TRANSIENT, true, self::LOCK_SECONDS );

		// UTC (the 3rd arg), not the site's local time — stale-check math in the
		// REST endpoint (and the SPA, which treats these as UTC ISO-ish strings)
		// must not mix clocks with a site whose timezone isn't UTC.
		$started_at = current_time( 'mysql', true );
		$post_id    = self::representative_post_id();
		$checkers   = Digispot_Checker_Registry::instance()->for_site();

		// 1.0.1: site health must work even on a site with zero published
		// content (post_id === 0) — a genuinely site-wide problem (search
		// engines discouraged, no SSL, directory listing open, …) exists
		// whether or not anything is published yet, and Digispot_Site_Probe
		// reads home_url()/robots.txt/the TLS socket directly, never a
		// representative post. Every checker still runs; a checker that
		// itself needs a real post to read (any legacy checker calling
		// ->post()) already tolerates a null post defensively (see https,
		// sitemap, analytics_setup). Whether any results came back at all
		// (not whether a post exists) is what gates the score/grade math
		// below — see $has_results.
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-site-probe.php';
		Digispot_Site_Probe::forget_all();

		$source = new Digispot_Audit_Source( $post_id );

		$results = array();
		foreach ( $checkers as $id => $checker ) {
			try {
				$result = $checker->with_source( $source )->check( $post_id );
				if ( $result ) {
					$results[] = $result;
				}
			} catch ( \Throwable $e ) {
				// One bad site checker (network timeout, TypeError) must
				// never fail the whole run.
				Digispot_Logger::error( "Site checker {$id} failed", array( 'error' => $e->getMessage() ) );
			}
		}

		$has_results = ! empty( $results );
		list( $results, $counts, $score ) = self::summarize( $results, $checkers );
		$grade = $has_results ? Digispot_Audit_Scoring::grade( $score ) : null;
		// 'no_content' means "not a single site-scope checker produced a
		// result" (every pack disabled, or the registry is empty) — not "no
		// published post exists": most of these checks don't need a post.
		$score = $has_results ? $score : null;

		$stored = array(
			'run_id'      => wp_generate_uuid4(),
			'trigger'     => $trigger,
			'status'      => $has_results ? 'ok' : 'no_content',
			'started_at'  => $started_at,
			'finished_at' => current_time( 'mysql', true ),
			'score'       => $score,
			'grade'       => $grade,
			'counts'      => $counts,
			'results'     => $results,
		);

		$previous = self::latest();
		update_option( self::OPTION_LATEST, $stored, false );

		$history = get_option( self::OPTION_HISTORY, array() );
		$history = is_array( $history ) ? $history : array();
		$history[] = array(
			'finished_at' => $stored['finished_at'],
			'score'       => $score,
			'counts'      => $counts,
		);
		if ( count( $history ) > self::HISTORY_LIMIT ) {
			$history = array_slice( $history, -1 * self::HISTORY_LIMIT );
		}
		update_option( self::OPTION_HISTORY, $history, false );

		/**
		 * Fires after a site audit run is stored.
		 *
		 * @param array      $stored   The just-stored snapshot.
		 * @param array|null $previous The previous snapshot, or null.
		 */
		do_action( 'digispot_site_audit_complete', $stored, $previous );

		return $stored;
	}

	/**
	 * Status, order, counts and score of a run's findings. Ignored findings
	 * keep their place in the list (last) but count for nothing: no score
	 * penalty, not in the critical/warning counts.
	 *
	 * @param array $results  Checker results.
	 * @param array $checkers Checker objects by id (for weights).
	 * @return array{0: array, 1: array, 2: int}
	 */
	private static function summarize( array $results, array $checkers ) {
		$ack    = get_option( self::OPTION_ACK, array() );
		$ack    = is_array( $ack ) ? $ack : array();
		$counts = array( 'critical' => 0, 'warning' => 0, 'info' => 0, 'success' => 0 );
		$scored = array();
		foreach ( $results as &$result ) {
			$result['status'] = isset( $ack[ $result['checker_id'] ] ) ? 'ignored' : 'active';
			if ( 'ignored' === $result['status'] ) {
				continue;
			}
			$scored[] = $result;
			if ( isset( $counts[ $result['severity'] ] ) ) {
				$counts[ $result['severity'] ]++;
			}
		}
		unset( $result );
		// Most serious first; ignored ones last.
		$rank = array( 'critical' => 0, 'warning' => 1, 'info' => 2, 'success' => 3 );
		usort(
			$results,
			static function ( $a, $b ) use ( $rank ) {
				$ia = 'ignored' === $a['status'] ? 1 : 0;
				$ib = 'ignored' === $b['status'] ? 1 : 0;
				if ( $ia !== $ib ) {
					return $ia - $ib;
				}
				return ( $rank[ $a['severity'] ] ?? 4 ) - ( $rank[ $b['severity'] ] ?? 4 );
			}
		);
		$score = $scored ? Digispot_Audit_Scoring::weighted( $scored, $checkers ) : 100;
		return array( $results, $counts, $score );
	}

	/** Re-apply ignore/restore to the stored run without re-running the checks. */
	private static function refresh_latest() {
		$latest = self::latest();
		if ( ! $latest || empty( $latest['results'] ) ) {
			return;
		}
		list( $latest['results'], $latest['counts'], $score ) = self::summarize( (array) $latest['results'], Digispot_Checker_Registry::instance()->for_site() );
		$latest['score'] = $score;
		$latest['grade'] = Digispot_Audit_Scoring::grade( $score );
		update_option( self::OPTION_LATEST, $latest, false );
	}

	/**
	 * @return array|null The latest stored snapshot, or null if never run.
	 */
	public static function latest() {
		$latest = get_option( self::OPTION_LATEST, null );
		return is_array( $latest ) ? $latest : null;
	}

	/**
	 * @return array Up to HISTORY_LIMIT entries, oldest first.
	 */
	public static function history() {
		$history = get_option( self::OPTION_HISTORY, array() );
		return is_array( $history ) ? $history : array();
	}

	/**
	 * Mark a site finding as ignored/acknowledged (deep-link-only fixes in
	 * B2 — R11; the finding stays ignored until restored).
	 *
	 * @param string $checker_id
	 */
	public static function ignore( $checker_id ) {
		$ack                 = get_option( self::OPTION_ACK, array() );
		$ack                 = is_array( $ack ) ? $ack : array();
		$ack[ $checker_id ]  = array( 'status' => 'ignored', 'at' => current_time( 'mysql' ) );
		update_option( self::OPTION_ACK, $ack, false );
		self::refresh_latest();
	}

	/**
	 * @param string $checker_id
	 */
	public static function restore( $checker_id ) {
		$ack = get_option( self::OPTION_ACK, array() );
		$ack = is_array( $ack ) ? $ack : array();
		unset( $ack[ $checker_id ] );
		update_option( self::OPTION_ACK, $ack, false );
		self::refresh_latest();
	}
}
