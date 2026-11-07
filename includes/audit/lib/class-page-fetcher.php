<?php
/**
 * Fetches a page of this site the way a visitor gets it: the public URL
 * first, then a loopback request to 127.0.0.1 carrying the public Host header
 * (for servers that can't reach their own public URL — reverse proxies,
 * container port mapping, load balancers).
 *
 * Shared by the audit checkers (rendered-HTML analysis) and the live verifier.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Page_Fetcher {

	const USER_AGENT = 'DigispotSEO/1.0 (+rendered-audit)';

	/** Bytes read from a page response. The head and main content sit well inside it. */
	const MAX_BYTES = 2097152;

	/** wp_cache group for rendered pages when the site has no persistent object cache. */
	const CACHE_GROUP = 'digispot_rendered';

	/** True while the background audit queue runs: its renders stay in memory only. */
	private static $bulk = false;

	/** The audit queue wraps each item in this, so a whole-site audit never writes HTML to wp_options. */
	public static function bulk( bool $on ): void {
		self::$bulk = $on;
	}

	/**
	 * Cached render of a post ('html') or the timing of the fetch that made it ('meta').
	 *
	 * With a persistent object cache the value is a transient in that cache. Without one,
	 * a one-off analysis (editor Analyze, live verifier) keeps it as a transient for the
	 * editor preview, as before; the background queue keeps it in this request's memory
	 * only, so a whole-site audit never puts a page of HTML per post into wp_options.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $kind    'html' or 'meta'.
	 * @return mixed False when nothing is cached.
	 */
	public static function cache_get( int $post_id, string $kind = 'html' ) {
		$key = self::cache_key( $post_id, $kind );
		if ( wp_using_ext_object_cache() ) {
			return get_transient( $key );
		}
		$hit = wp_cache_get( $key, self::CACHE_GROUP );
		return false !== $hit ? $hit : get_transient( $key );
	}

	/**
	 * @param int    $post_id Post ID.
	 * @param mixed  $value   HTML string, or the fetch-meta array.
	 * @param int    $ttl     Seconds.
	 * @param string $kind    'html' or 'meta'.
	 */
	public static function cache_set( int $post_id, $value, int $ttl, string $kind = 'html' ): void {
		$key = self::cache_key( $post_id, $kind );
		if ( wp_using_ext_object_cache() || ! self::$bulk ) {
			set_transient( $key, $value, $ttl );
			return;
		}
		wp_cache_set( $key, $value, self::CACHE_GROUP, $ttl );
	}

	/**
	 * Drop a post's cached render and fetch timing.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function cache_forget( int $post_id ): void {
		foreach ( array( 'html', 'meta' ) as $kind ) {
			$key = self::cache_key( $post_id, $kind );
			wp_cache_delete( $key, self::CACHE_GROUP );
			delete_transient( $key );
		}
	}

	private static function cache_key( int $post_id, string $kind ): string {
		return ( 'meta' === $kind ? 'digispot_fetch_meta_' : 'digispot_rendered_' ) . $post_id;
	}

	/**
	 * @param string $url  Absolute URL on this site.
	 * @param array  $args timeout (15), bust_cache (false: adds a unique query arg
	 *                     and no-cache headers so page caches are bypassed), user_agent.
	 * @return array{html:string,status:int,error:string,headers:array<string,string>,loopback:bool,elapsed_ms:float}
	 */
	public static function fetch( string $url, array $args = array() ): array {
		$args = wp_parse_args(
			$args,
			array(
				'timeout'    => 15,
				'bust_cache' => false,
				'user_agent' => self::USER_AGENT,
			)
		);

		$headers = array( 'Accept' => 'text/html' );
		if ( $args['bust_cache'] ) {
			$url                      = add_query_arg( 'digispot_verify', str_replace( '.', '', (string) microtime( true ) ), $url );
			$headers['Cache-Control'] = 'no-cache';
			$headers['Pragma']        = 'no-cache';
		}

		$request = array(
			'timeout'     => (int) $args['timeout'],
			'redirection' => 5,
			'user-agent'  => (string) $args['user_agent'],
			'sslverify'   => function_exists( 'digispot_ai_sslverify' ) ? digispot_ai_sslverify() : true,
			'headers'     => $headers,
		);

		$result = self::request( $url, $request, false );
		if ( 200 === $result['status'] && '' !== $result['html'] ) {
			return $result;
		}

		$loop = self::loopback( $url, $request );
		if ( null !== $loop && 200 === $loop['status'] && '' !== $loop['html'] ) {
			return $loop;
		}

		// Report the most informative failure (a real status beats a connection error).
		if ( null !== $loop && $loop['status'] > 0 && 0 === $result['status'] ) {
			return $loop;
		}
		return $result;
	}

	/**
	 * HTML body of a 200 response, or '' on any failure.
	 */
	public static function fetch_html( string $url, array $args = array() ): string {
		$r = self::fetch( $url, $args );
		return 200 === $r['status'] ? $r['html'] : '';
	}

	/**
	 * Public URL only (no loopback). Kept for the checker base's wrapper.
	 */
	public static function fetch_public_html( string $url ): string {
		$r = self::request(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 5,
				'user-agent'  => self::USER_AGENT,
				'sslverify'   => function_exists( 'digispot_ai_sslverify' ) ? digispot_ai_sslverify() : true,
				'headers'     => array( 'Accept' => 'text/html' ),
			),
			false
		);
		return 200 === $r['status'] ? $r['html'] : '';
	}

	/**
	 * Loopback only. Kept for the checker base's wrapper.
	 */
	public static function fetch_loopback_html( string $url ): string {
		$r = self::loopback(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 5,
				'user-agent'  => self::USER_AGENT,
				'sslverify'   => function_exists( 'digispot_ai_sslverify' ) ? digispot_ai_sslverify() : true,
				'headers'     => array( 'Accept' => 'text/html' ),
			)
		);
		return ( null !== $r && 200 === $r['status'] ) ? $r['html'] : '';
	}

	/**
	 * Header names showing the response came from a page cache.
	 *
	 * @param array<string,string> $headers Lower-cased response headers.
	 * @return string[]
	 */
	public static function cache_hit_headers( array $headers ): array {
		$hits = array();
		foreach ( array( 'x-litespeed-cache', 'x-cache', 'cf-cache-status', 'x-proxy-cache', 'x-srcache-fetch-status', 'x-kinsta-cache', 'x-sg-cache' ) as $name ) {
			if ( isset( $headers[ $name ] ) && false !== stripos( (string) $headers[ $name ], 'hit' ) ) {
				$hits[] = $name;
			}
		}
		return $hits;
	}

	// ------------------------------------------------------------------

	/**
	 * @return array{html:string,status:int,error:string,headers:array<string,string>,loopback:bool}
	 */
	private static function request( string $url, array $request, bool $loopback ): array {
		if ( ! isset( $request['limit_response_size'] ) ) {
			$request['limit_response_size'] = self::MAX_BYTES;
		}
		$started  = microtime( true );
		$response = wp_remote_get( $url, $request );
		$elapsed  = round( ( microtime( true ) - $started ) * 1000, 2 );
		if ( is_wp_error( $response ) ) {
			return array( 'html' => '', 'status' => 0, 'error' => $response->get_error_message(), 'headers' => array(), 'loopback' => $loopback, 'elapsed_ms' => $elapsed );
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$headers = array();
		$raw     = wp_remote_retrieve_headers( $response );
		if ( is_object( $raw ) && method_exists( $raw, 'getAll' ) ) {
			$raw = $raw->getAll();
		}
		foreach ( is_array( $raw ) ? $raw : array() as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		return array(
			'html'       => ( 200 === $status && is_string( $body ) ) ? $body : '',
			'status'     => $status,
			'error'      => 200 === $status ? '' : 'HTTP ' . $status,
			'headers'    => $headers,
			'loopback'   => $loopback,
			'elapsed_ms' => $elapsed,
		);
	}

	/**
	 * Request 127.0.0.1 with the original Host header (including any
	 * non-standard public port, which is an external mapping, not where the
	 * server listens).
	 *
	 * @return array|null Null when the URL has no host.
	 */
	private static function loopback( string $url, array $request ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return null;
		}
		$scheme = ! empty( $parts['scheme'] ) ? $parts['scheme'] : 'http';
		$path   = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		$host   = $parts['host'] . ( ! empty( $parts['port'] ) ? ':' . $parts['port'] : '' );

		$request['headers']['Host'] = $host;
		return self::request( $scheme . '://127.0.0.1' . $path, $request, true );
	}
}
