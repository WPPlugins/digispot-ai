<?php
/**
 * Overview store: the daily snapshot table and per-site summary dismissals.
 *
 * One row per site-local day holds the numbers trends need (audit and site
 * scores, issue bands, indexed pages, rolling 28-day clicks and sessions), so
 * the Overview's trend lines outlive the raw Google grains and the audit's
 * own history.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/overview
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Overview_Store {

	const DB_VERSION     = '1.0.1';
	const OPT_DB         = 'digispot_overview_db_version';
	const OPT_DISMISSED  = 'digispot_overview_dismissed';
	const DISMISS_DAYS   = 30;
	const RETENTION_DAYS = 400;

	/** Columns a snapshot may carry (besides the date and created_at). */
	const COLUMNS = array( 'audit_score', 'site_score', 'pages_audited', 'issues_critical', 'issues_high', 'issues_medium', 'issues_low', 'pages_indexed', 'clicks_28d', 'sessions_28d' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_overview_daily';
	}

	/** Version-gated create. WordPress.org updates never fire activation, so this runs on init. */
	public static function ensure_schema() {
		if ( get_option( self::OPT_DB ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE $table (
			snapshot_date DATE NOT NULL,
			audit_score TINYINT UNSIGNED NULL,
			site_score TINYINT UNSIGNED NULL,
			pages_audited INT UNSIGNED NULL,
			issues_critical INT UNSIGNED NULL,
			issues_high INT UNSIGNED NULL,
			issues_medium INT UNSIGNED NULL,
			issues_low INT UNSIGNED NULL,
			pages_indexed INT UNSIGNED NULL,
			clicks_28d INT UNSIGNED NULL,
			sessions_28d INT UNSIGNED NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (snapshot_date)
		) $charset_collate;";
		dbDelta( $sql );
		// Stamp only when the table exists, so a failed create is retried.
		if ( Digispot_Database_Helper::table_exists( $table ) ) {
			update_option( self::OPT_DB, self::DB_VERSION, true );
		}
	}

	/** Today's date in the site timezone. */
	public static function today() {
		return wp_date( 'Y-m-d' );
	}

	public static function has_today() {
		global $wpdb;
		$table = self::table();
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE snapshot_date = %s", self::today() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
	}

	/**
	 * Upsert today's row. Unknown keys are ignored; missing nullable values stay NULL.
	 *
	 * @param array $v Column => value (see COLUMNS).
	 * @return bool
	 */
	public static function write_snapshot( array $v ) {
		global $wpdb;
		$table = self::table();
		$cols  = array( 'snapshot_date' );
		$marks = array( '%s' );
		$vals  = array( self::today() );
		$upd   = array();
		foreach ( self::COLUMNS as $c ) {
			$val = array_key_exists( $c, $v ) ? $v[ $c ] : null;
			$cols[] = $c;
			if ( null === $val ) {
				$marks[] = 'NULL';
			} else {
				$marks[] = '%d';
				$vals[]  = max( 0, (int) $val );
			}
			$upd[] = "{$c} = VALUES({$c})";
		}
		$cols[]  = 'created_at';
		$marks[] = '%s';
		$vals[]  = current_time( 'mysql', true );
		$sql     = "INSERT INTO {$table} (" . implode( ', ', $cols ) . ') VALUES (' . implode( ', ', $marks ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', $upd );
		return false !== $wpdb->query( $wpdb->prepare( $sql, $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- columns are constants, values bound.
	}

	/**
	 * Snapshot rows for the last $days days, oldest first.
	 *
	 * @return array<int, array>
	 */
	public static function series( $days = 90 ) {
		global $wpdb;
		$table = self::table();
		$since = wp_date( 'Y-m-d', time() - ( max( 1, (int) $days ) - 1 ) * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE snapshot_date >= %s ORDER BY snapshot_date ASC", $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The audit score on the snapshot closest to $days ago (at least $days - 7 days old), or null.
	 */
	public static function audit_score_ago( $days = 28 ) {
		global $wpdb;
		$table  = self::table();
		$target = wp_date( 'Y-m-d', time() - (int) $days * DAY_IN_SECONDS );
		$floor  = wp_date( 'Y-m-d', time() - max( 1, (int) $days - 7 ) * DAY_IN_SECONDS );
		$val    = $wpdb->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
			$wpdb->prepare(
				"SELECT audit_score FROM {$table}
				 WHERE audit_score IS NOT NULL AND snapshot_date <= %s
				 ORDER BY ABS(DATEDIFF(snapshot_date, %s)) ASC LIMIT 1",
				$floor,
				$target
			)
		);
		return null === $val ? null : (int) $val;
	}

	/** Drop rows past retention. */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE snapshot_date < %s", wp_date( 'Y-m-d', time() - self::RETENTION_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
	}

	/** @return array<string,int> id => expiry unix time, expired entries removed. */
	private static function dismissals() {
		$raw = get_option( self::OPT_DISMISSED, array() );
		$now = time();
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $exp ) {
			if ( (int) $exp > $now ) {
				$out[ (string) $id ] = (int) $exp;
			}
		}
		return $out;
	}

	/** @return string[] Summary item ids hidden right now. */
	public static function dismissed() {
		return array_keys( self::dismissals() );
	}

	/**
	 * Hide a summary item for DISMISS_DAYS.
	 *
	 * @return string[] The ids hidden after the write.
	 */
	public static function dismiss( $id ) {
		$all                  = self::dismissals();
		$all[ (string) $id ] = time() + self::DISMISS_DAYS * DAY_IN_SECONDS;
		update_option( self::OPT_DISMISSED, $all, false );
		return array_keys( $all );
	}
}
