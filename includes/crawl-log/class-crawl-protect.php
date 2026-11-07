<?php
/**
 * Fake crawler protection: turn away requests that claim to be a crawler whose
 * vendor publishes its IP list (Googlebot, Bingbot, GPTBot, ClaudeBot…) but come
 * from an address outside that list.
 *
 * Off by default. The crawl log already shows what it would block: the spoofed
 * hits of those crawlers over the last 7 days. When the owner turns it on:
 *
 *  - Only requests whose user agent names such a crawler are checked, against
 *    the vendor's own list (Digispot_Crawl_Verifier, verdict cached per IP).
 *    Visitors, logged-in users, wp-admin, cron and WP-CLI are never touched.
 *  - Crawlers checked by network or DNS, or with no method, are never blocked.
 *  - Safety stops: blocking pauses by itself while the lists are missing or more
 *    than 7 days old, and until a real Googlebot visit has been verified in the
 *    last 7 days. That visit proves the site sees crawlers' real addresses; behind
 *    a proxy whose visitor address is not read yet every crawler looks fake, and
 *    blocking then would turn the real Google away.
 *  - The owner's allow-list (IPs or CIDR ranges) always wins.
 *
 * A blocked request gets a short 403 and is still recorded by the crawl log
 * (the logger runs on shutdown), with status 403.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Crawl_Protect {

	const OPTION = 'digispot_crawl_protect';

	/** Lists older than this pause blocking. */
	const MAX_RANGES_AGE = 7 * DAY_IN_SECONDS;

	/** Recent fake "Googlebot" hits that, with no real one, point at a proxy rather than scrapers. */
	const PROXY_MIN_HITS = 20;

	public function init() {
		if ( 'block' === self::settings()['mode'] ) {
			add_action( 'init', array( $this, 'maybe_block' ), 1 );
		}
	}

	/** @return array{mode: string, allow: string[]} */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'mode'  => 'block' === ( $s['mode'] ?? '' ) ? 'block' : 'off',
			'allow' => Digispot_Client_Ip::clean_list( $s['allow'] ?? array() ),
		);
	}

	/**
	 * Save a partial update (mode off|block, allow list).
	 *
	 * @param array $patch Partial settings.
	 * @return array Saved settings.
	 */
	public static function update( array $patch ) {
		$s = self::settings();
		if ( isset( $patch['mode'] ) ) {
			$s['mode'] = 'block' === $patch['mode'] ? 'block' : 'off';
		}
		if ( array_key_exists( 'allow', $patch ) ) {
			$s['allow'] = Digispot_Client_Ip::clean_list( $patch['allow'] );
		}
		update_option( self::OPTION, $s, true );
		return $s;
	}

	/**
	 * Range-set crawlers from the dictionary: bot_id => range set.
	 *
	 * @return array<string, string>
	 */
	public static function checkable_bots() {
		$sets = array();
		foreach ( digispot_ip_range_sources() as $src ) {
			$sets[ $src['set'] ] = true;
		}
		$out = array();
		foreach ( digispot_crawler_dictionary() as $c ) {
			if ( isset( $sets[ $c['verify'] ] ) ) {
				$out[ $c['id'] ] = $c['verify'];
			}
		}
		return $out;
	}

	/**
	 * Can blocking run right now? Reasons it pauses: no_ranges, stale_ranges, proxy
	 * (only fake Googlebots seen, many of them), unconfirmed (no real Googlebot seen yet).
	 *
	 * @return array{ok: bool, reason: string}
	 */
	public static function health() {
		$at = (int) get_option( 'digispot_crawl_ranges_at', 0 );
		if ( ! $at ) {
			return array( 'ok' => false, 'reason' => 'no_ranges' );
		}
		if ( time() - $at > self::MAX_RANGES_AGE ) {
			return array( 'ok' => false, 'reason' => 'stale_ranges' );
		}
		$seen = get_transient( 'digispot_crawl_protect_proxy' );
		if ( false === $seen ) {
			$seen = self::addresses_seen();
			set_transient( 'digispot_crawl_protect_proxy', $seen, HOUR_IN_SECONDS );
		}
		return 'ok' === $seen ? array( 'ok' => true, 'reason' => '' ) : array( 'ok' => false, 'reason' => $seen );
	}

	/**
	 * Does the site see crawlers' real addresses? 'ok' once a Google-set crawler was
	 * verified in the last 7 days; 'proxy' when only fake ones were seen, many of them
	 * (the address being checked is a proxy's); otherwise 'unconfirmed'.
	 */
	private static function addresses_seen() {
		global $wpdb;
		$google = array_keys( array_filter( self::checkable_bots(), static fn( $set ) => 'google' === $set ) );
		if ( ! $google ) {
			return 'unconfirmed';
		}
		$hot = $wpdb->prefix . 'digispot_crawl_hot';
		$in  = implode( ',', array_fill( 0, count( $google ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(CASE WHEN LEFT(verification, 9) = 'verified_' THEN hits ELSE 0 END) AS ok, SUM(CASE WHEN verification = 'spoofed' THEN hits ELSE 0 END) AS bad FROM {$hot} WHERE day >= %s AND bot_id IN ({$in})", array_merge( array( gmdate( 'Y-m-d', time() - 7 * DAY_IN_SECONDS ) ), $google ) ), ARRAY_A );
		$ok  = (int) ( $row['ok'] ?? 0 );
		$bad = (int) ( $row['bad'] ?? 0 );
		if ( $ok > 0 ) {
			return 'ok';
		}
		return $bad >= self::PROXY_MIN_HITS ? 'proxy' : 'unconfirmed';
	}

	/**
	 * Spoofed hits of checkable crawlers in the hot window (~7 days, the same rows as
	 * the Crawl Log's Spoofed tile): what blocking turns away.
	 */
	public static function preview_7d() {
		global $wpdb;
		$bots = array_keys( self::checkable_bots() );
		if ( ! $bots ) {
			return 0;
		}
		$hot = $wpdb->prefix . 'digispot_crawl_hot';
		$in  = implode( ',', array_fill( 0, count( $bots ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(hits), 0) FROM {$hot} WHERE verification = 'spoofed' AND bot_id IN ({$in})", $bots ) );
	}

	/** Settings, safety state and preview for the Crawl Log screen. */
	public static function payload() {
		return self::settings() + array(
			'health'     => self::health(),
			'preview_7d' => self::preview_7d(),
		);
	}

	/**
	 * Decide for the current request; never blocks unless every condition holds.
	 *
	 * @return bool True when the request should be turned away.
	 */
	public function should_block() {
		// WP-CLI sends no user agent, so the crawler check below never matches it.
		if ( is_admin() || wp_doing_cron() || wp_doing_ajax() || is_user_logged_in() ) {
			return false;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === $ua ) {
			return false;
		}
		$bot = digispot_match_crawler( $ua );
		$set = $bot ? ( self::checkable_bots()[ $bot['id'] ] ?? '' ) : '';
		if ( '' === $set || ! self::health()['ok'] ) {
			return false;
		}
		$ip = ( new Digispot_Crawl_Logger() )->client_ip();
		if ( '' === $ip ) {
			return false;
		}
		foreach ( self::settings()['allow'] as $cidr ) {
			if ( Digispot_Client_Ip::in_cidr( $ip, $cidr ) ) {
				return false;
			}
		}
		return 'spoofed' === ( new Digispot_Crawl_Verifier() )->verify( $bot['id'], $set, $ip, false );
	}

	/** init @1: answer a fake crawler with a short 403. */
	public function maybe_block() {
		try {
			if ( ! $this->should_block() ) {
				return;
			}
		} catch ( \Throwable $e ) {
			return; // Fail open: an error never blocks a request.
		}
		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo 'Forbidden: this request claims to be a search or AI crawler but does not come from that crawler\'s published network.';
		exit;
	}
}
