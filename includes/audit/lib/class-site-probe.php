<?php
/**
 * Site probe.
 *
 * Fetches the handful of site-wide resources (home page, robots.txt,
 * sitemap, llms.txt, host variants, TLS cert, uploads directory listing)
 * that several Site health checkers need, exactly ONCE per audit run —
 * memoized in-process and cached in a short-lived transient so a
 * synchronous "Re-check" doesn't refetch mid-run if two checkers ask for
 * the same resource. Digispot_Site_Auditor::run() calls forget_all() first
 * so every run starts fresh (never serves a stale transient across runs).
 *
 * Page checkers that need a site-wide resource (e.g. `indexability` reading
 * the sitemap's URL list) call cached_only() instead — never a fresh fetch —
 * so a preview never makes an HTTP request; a cold cache there just means
 * "not available yet", not a live fetch.
 *
 * Every fetcher is \Throwable-guarded with a 5s timeout: one slow or broken
 * resource must never fail the whole site audit — see empty_for().
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-page-fetcher.php';

final class Digispot_Site_Probe {

	const TTL = HOUR_IN_SECONDS;

	const NAMES = array( 'home', 'robots_txt', 'sitemap', 'llms_txt', 'host_variants', 'ssl_cert', 'uploads_index' );

	/** @var array<string,mixed> Per-request memo, name => value. */
	private static $memo = array();

	/** @return array{status:int,html:string,headers:array,elapsed_ms:?float} */
	public static function home(): array {
		return self::get( 'home', array( __CLASS__, 'fetch_home' ) );
	}

	/** @return array{status:int,body:string} */
	public static function robots_txt(): array {
		return self::get( 'robots_txt', array( __CLASS__, 'fetch_robots_txt' ) );
	}

	/** @return array{status:int,url:string,valid:bool,urls:string[],children:string[],in_robots:bool} */
	public static function sitemap(): array {
		return self::get( 'sitemap', array( __CLASS__, 'fetch_sitemap' ) );
	}

	/** @return string|null Body, or null when llms_txt is off/unreachable. */
	public static function llms_txt() {
		return self::get( 'llms_txt', array( __CLASS__, 'fetch_llms_txt' ) );
	}

	/** @return array<int,array{url:string,status:int,location:string,error:string}> */
	public static function host_variants(): array {
		return self::get( 'host_variants', array( __CLASS__, 'fetch_host_variants' ) );
	}

	/** @return array{applicable:bool,valid_to:?string,days_left:?int,error:string} */
	public static function ssl_cert(): array {
		return self::get( 'ssl_cert', array( __CLASS__, 'fetch_ssl_cert' ) );
	}

	/** @return array{status:int,listing:bool} */
	public static function uploads_index(): array {
		return self::get( 'uploads_index', array( __CLASS__, 'fetch_uploads_index' ) );
	}

	/**
	 * Read-only: the in-process memo or a warm transient, never a fetch.
	 * Used by page-scope checkers so a preview never makes an HTTP request.
	 *
	 * @return mixed Null when nothing is cached yet.
	 */
	public static function cached_only( string $name ) {
		if ( array_key_exists( $name, self::$memo ) ) {
			return self::$memo[ $name ];
		}
		$cached = get_transient( self::key( $name ) );
		return false === $cached ? null : $cached;
	}

	/** Clear every probe's memo + transient so a fresh audit run refetches everything. */
	public static function forget_all(): void {
		self::$memo = array();
		foreach ( self::NAMES as $name ) {
			delete_transient( self::key( $name ) );
		}
	}

	// ------------------------------------------------------------------

	private static function key( string $name ): string {
		return 'digispot_probe_' . $name;
	}

	/** @return mixed */
	private static function get( string $name, callable $fetcher ) {
		if ( array_key_exists( $name, self::$memo ) ) {
			return self::$memo[ $name ];
		}
		$cached = get_transient( self::key( $name ) );
		if ( false !== $cached ) {
			self::$memo[ $name ] = $cached;
			return $cached;
		}
		try {
			$value = $fetcher();
		} catch ( \Throwable $e ) {
			$value = self::empty_for( $name );
		}
		set_transient( self::key( $name ), $value, self::TTL );
		self::$memo[ $name ] = $value;
		return $value;
	}

	/** @return mixed */
	private static function empty_for( string $name ) {
		switch ( $name ) {
			case 'home':
				return array( 'status' => 0, 'html' => '', 'headers' => array(), 'elapsed_ms' => null );
			case 'robots_txt':
				return array( 'status' => 0, 'body' => '' );
			case 'sitemap':
				return array( 'status' => 0, 'url' => '', 'valid' => false, 'urls' => array(), 'children' => array(), 'in_robots' => false );
			case 'host_variants':
				return array();
			case 'ssl_cert':
				return array( 'applicable' => false, 'valid_to' => null, 'days_left' => null, 'error' => 'exception' );
			case 'uploads_index':
				return array( 'status' => 0, 'listing' => false );
			default: // llms_txt
				return null;
		}
	}

	private static function fetch_home(): array {
		$r = Digispot_Page_Fetcher::fetch( home_url( '/' ), array( 'timeout' => 5 ) );
		return array(
			'status'     => $r['status'],
			'html'       => $r['html'],
			'headers'    => $r['headers'],
			'elapsed_ms' => $r['elapsed_ms'] ?? null,
		);
	}

	private static function fetch_robots_txt(): array {
		// Loopback stays available here -- a server that can't reach its own
		// public URL directly (reverse proxy, container port mapping) needs
		// it just to fetch its OWN robots.txt at all; that's one resource,
		// not a fan-out, so it doesn't threaten the per-run request budget.
		$r = Digispot_Page_Fetcher::fetch( home_url( '/robots.txt' ), array( 'timeout' => 5 ) );
		return array( 'status' => $r['status'], 'body' => $r['html'] );
	}

	private static function sitemap_url(): string {
		if ( function_exists( 'digispot_ai_sitemap_url' ) ) {
			return digispot_ai_sitemap_url() . 'sitemap.xml';
		}
		return home_url( '/sitemap.xml' );
	}

	private static function fetch_sitemap(): array {
		$url = self::sitemap_url();
		// Loopback stays available for the index/single-file fetch itself
		// (one resource); only the child-sitemap fan-out below is capped to
		// keep the worst case within the per-run request budget.
		$r   = Digispot_Page_Fetcher::fetch( $url, array( 'timeout' => 5 ) );

		if ( 200 !== $r['status'] || '' === $r['html'] ) {
			return array(
				'status'    => $r['status'],
				'url'       => $url,
				'valid'     => false,
				'urls'      => array(),
				'children'  => array(),
				'in_robots' => self::in_robots( $url ),
			);
		}

		$valid    = (bool) preg_match( '/<(urlset|sitemapindex)\b/i', $r['html'] );
		$is_index = (bool) preg_match( '/<sitemapindex\b/i', $r['html'] );
		$urls     = array();
		$children = array();

		if ( $is_index ) {
			preg_match_all( '/<loc>(.*?)<\/loc>/i', $r['html'], $m );
			$children = array_slice( array_map( 'html_entity_decode', (array) ( $m[1] ?? array() ) ), 0, 5 );
			foreach ( $children as $child_url ) {
				if ( count( $urls ) >= 500 ) {
					break;
				}
				// Loopback stays load-bearing here: a reverse-proxied/
				// container-mapped host needs it to fetch its own sitemaps at all.
				$cr = Digispot_Page_Fetcher::fetch( $child_url, array( 'timeout' => 5 ) );
				if ( 200 === $cr['status'] && '' !== $cr['html'] ) {
					preg_match_all( '/<loc>(.*?)<\/loc>/i', $cr['html'], $cm );
					$urls = array_merge( $urls, (array) ( $cm[1] ?? array() ) );
				}
			}
		} else {
			preg_match_all( '/<loc>(.*?)<\/loc>/i', $r['html'], $m );
			$urls = (array) ( $m[1] ?? array() );
		}

		return array(
			'status'    => $r['status'],
			'url'       => $url,
			'valid'     => $valid,
			'urls'      => array_slice( array_map( 'html_entity_decode', $urls ), 0, 500 ),
			'children'  => $children,
			'in_robots' => self::in_robots( $url ),
		);
	}

	/**
	 * Whether robots.txt references THIS sitemap URL specifically -- not
	 * merely whether it has any "Sitemap:" line at all (which would pass
	 * even when it points somewhere else entirely).
	 */
	private static function in_robots( string $sitemap_url ): bool {
		$robots = self::get( 'robots_txt', array( __CLASS__, 'fetch_robots_txt' ) );
		$body   = is_array( $robots ) ? (string) ( $robots['body'] ?? '' ) : '';
		if ( '' === $body ) {
			return false;
		}
		if ( preg_match_all( '/^\s*Sitemap:\s*(\S+)/im', $body, $m ) ) {
			foreach ( $m[1] as $line_url ) {
				if ( untrailingslashit( trim( $line_url ) ) === untrailingslashit( $sitemap_url ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function fetch_llms_txt() {
		if ( ! function_exists( 'digispot_module_enabled' ) || ! digispot_module_enabled( 'llms_txt' ) ) {
			return null;
		}
		$r = Digispot_Page_Fetcher::fetch( home_url( '/llms.txt' ), array( 'timeout' => 5 ) );
		return 200 === $r['status'] ? $r['html'] : null;
	}

	private static function fetch_host_variants(): array {
		$home  = home_url();
		$parts = wp_parse_url( $home );
		$host  = $parts['host'] ?? '';
		if ( '' === $host ) {
			return array();
		}
		$bare       = preg_replace( '/^www\./i', '', $host );
		$home_norm  = untrailingslashit( strtolower( $home ) );
		$candidates = array(
			'http://' . $bare,
			'https://' . $bare,
			'http://www.' . $bare,
			'https://www.' . $bare,
		);

		$results = array();
		foreach ( $candidates as $url ) {
			if ( strtolower( untrailingslashit( $url ) ) === $home_norm ) {
				continue; // Skip the home variant itself.
			}
			if ( count( $results ) >= 3 ) {
				break;
			}
			$resp = wp_remote_head(
				$url . '/',
				array(
					'timeout'     => 5,
					'redirection' => 0,
					'sslverify'   => function_exists( 'digispot_ai_sslverify' ) ? digispot_ai_sslverify() : true,
				)
			);
			$results[] = array(
				'url'      => $url,
				'status'   => is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp ),
				'location' => is_wp_error( $resp ) ? '' : (string) wp_remote_retrieve_header( $resp, 'location' ),
				'error'    => is_wp_error( $resp ) ? $resp->get_error_message() : '',
			);
		}
		return $results;
	}

	private static function fetch_ssl_cert(): array {
		$home = home_url();
		if ( 0 !== stripos( $home, 'https://' ) ) {
			return array( 'applicable' => false, 'valid_to' => null, 'days_left' => null, 'error' => 'not_https' );
		}
		$host = wp_parse_url( $home, PHP_URL_HOST );
		if ( ! $host || ! function_exists( 'openssl_x509_parse' ) ) {
			return array( 'applicable' => true, 'valid_to' => null, 'days_left' => null, 'error' => 'openssl_unavailable' );
		}

		// We only read validTo_time_t from the cert -- never send/trust it as a
		// security decision -- so an expired or self-signed cert must still be
		// readable here (that's the whole point of ssl_certificate's expiry
		// check). verify_peer=>true would make stream_socket_client() refuse
		// the handshake before we ever see the cert.
		$ctx    = stream_context_create( array( 'ssl' => array( 'capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true ) ) );
		$client = @stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx );
		if ( ! $client ) {
			return array( 'applicable' => true, 'valid_to' => null, 'days_left' => null, 'error' => $errstr ? $errstr : 'connect_failed' );
		}
		$params = stream_context_get_params( $client );
		fclose( $client ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a TLS socket, not a file.

		$cert = $params['options']['ssl']['peer_certificate'] ?? null;
		if ( ! $cert ) {
			return array( 'applicable' => true, 'valid_to' => null, 'days_left' => null, 'error' => 'no_cert' );
		}
		return self::parse_cert( openssl_x509_parse( $cert ) );
	}

	/**
	 * Pure — unit-testable with a fixture array shaped like openssl_x509_parse()'s
	 * output (§8.2 A: expired / 10 days / 90 days fixtures).
	 *
	 * @param array|false $parsed
	 * @return array{applicable:bool,valid_to:?string,days_left:?int,error:string}
	 */
	public static function parse_cert( $parsed ): array {
		if ( ! is_array( $parsed ) || empty( $parsed['validTo_time_t'] ) ) {
			return array( 'applicable' => true, 'valid_to' => null, 'days_left' => null, 'error' => 'parse_failed' );
		}
		$valid_to  = (int) $parsed['validTo_time_t'];
		$days_left = (int) floor( ( $valid_to - time() ) / DAY_IN_SECONDS );
		return array( 'applicable' => true, 'valid_to' => gmdate( 'c', $valid_to ), 'days_left' => $days_left, 'error' => '' );
	}

	private static function fetch_uploads_index(): array {
		$base = wp_upload_dir();
		$url  = ! empty( $base['baseurl'] ) ? trailingslashit( $base['baseurl'] ) : '';
		if ( '' === $url ) {
			return array( 'status' => 0, 'listing' => false );
		}
		$r = Digispot_Page_Fetcher::fetch( $url, array( 'timeout' => 5 ) );
		return array(
			'status'  => $r['status'],
			'listing' => (bool) preg_match( '/<title>\s*Index of/i', $r['html'] ),
		);
	}
}
