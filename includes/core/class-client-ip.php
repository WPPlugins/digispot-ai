<?php
/**
 * Client IP: who is really calling, and how much of it to keep.
 *
 * Forwarded headers are only believed when the connection comes from a proxy
 * the admin trusts (their own list, or Cloudflare's published ranges), and
 * then only the nearest untrusted hop counts, so a caller can't spoof its
 * address by sending an X-Forwarded-For header. Masking keeps the network
 * but drops the host part (IPv4 /24, IPv6 /48) for privacy.
 *
 * Settings live with the AI-agent guardrails (Digispot_Agent_Guard:
 * `mask_ip`, `cloudflare`, `trusted_proxies`); the crawl log reuses the
 * resolver when its "behind a proxy" option is on.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Client_Ip {

	/** Cloudflare's published edge ranges (https://www.cloudflare.com/ips/). */
	const CLOUDFLARE = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
		'108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
		'162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
		'2a06:98c0::/29', '2c0f:f248::/32',
	);

	/**
	 * The caller's IP.
	 *
	 * @param string[] $trusted    Proxy IPs or CIDR ranges the site sits behind.
	 * @param bool     $cloudflare Also trust Cloudflare's edge (and its CF-Connecting-IP header).
	 * @param array    $server     $_SERVER (injectable for tests).
	 */
	public static function resolve( array $trusted = array(), bool $cloudflare = false, ?array $server = null ): string {
		$server = null === $server ? $_SERVER : $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is validated below.
		$remote = self::valid( $server['REMOTE_ADDR'] ?? '' );
		if ( '' === $remote ) {
			return '';
		}
		if ( $cloudflare ) {
			$trusted = array_merge( $trusted, self::CLOUDFLARE );
		}
		if ( ! $trusted || ! self::in_any( $remote, $trusted ) ) {
			return $remote;
		}
		if ( $cloudflare && self::in_any( $remote, self::CLOUDFLARE ) ) {
			$cf = self::valid( $server['HTTP_CF_CONNECTING_IP'] ?? '' );
			if ( '' !== $cf ) {
				return $cf;
			}
		}
		// Walk X-Forwarded-For from the nearest hop; the first address that is
		// not one of our proxies is the client.
		$hops = array_reverse( array_map( 'trim', explode( ',', (string) ( $server['HTTP_X_FORWARDED_FOR'] ?? '' ) ) ) );
		foreach ( $hops as $hop ) {
			$hop = self::valid( $hop );
			if ( '' === $hop ) {
				break;
			}
			if ( ! self::in_any( $hop, $trusted ) ) {
				return $hop;
			}
		}
		return $remote;
	}

	/**
	 * The visitor's IP for the crawl log and the IP block list.
	 *
	 * Proxies named in AI Agent → Guardrails (or the Cloudflare preset) always
	 * count: only their forwarded headers are believed. With none named, the
	 * crawl log's "behind a proxy" option reads CF-Connecting-IP from a real
	 * Cloudflare edge, else the last X-Forwarded-For hop, and that hop only when
	 * the connection comes from a private or loopback address (a proxy on the
	 * host's own network). A public peer is the client itself, so a fake
	 * "Googlebot" hitting the server directly with a Google IP in the header
	 * keeps its own address.
	 *
	 * @param array $server $_SERVER (injectable for tests).
	 */
	public static function visitor( ?array $server = null ): string {
		$server = null === $server ? $_SERVER : $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is validated below.
		$guard  = class_exists( 'Digispot_Agent_Guard' ) ? Digispot_Agent_Guard::settings() : array();
		if ( ! empty( $guard['cloudflare'] ) || ! empty( $guard['trusted_proxies'] ) ) {
			return self::resolve( (array) ( $guard['trusted_proxies'] ?? array() ), ! empty( $guard['cloudflare'] ), $server );
		}
		$remote = self::valid( $server['REMOTE_ADDR'] ?? '' );
		if ( '' === $remote || ! get_option( 'digispot_crawl_trust_proxy', false ) ) {
			return $remote;
		}
		$cf = self::resolve( array(), true, $server );
		if ( '' !== $cf && $cf !== $remote ) {
			return $cf;
		}
		if ( self::is_public( $remote ) ) {
			return $remote;
		}
		$parts = explode( ',', (string) ( $server['HTTP_X_FORWARDED_FOR'] ?? '' ) );
		$last  = self::valid( end( $parts ) );
		return '' !== $last ? $last : $remote;
	}

	/** Not private, loopback or reserved space. */
	public static function is_public( string $ip ): bool {
		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Visitor country code from Cloudflare's CF-IPCountry header, believed only
	 * when the Cloudflare preset is on and the request really came from its edge.
	 *
	 * @param bool  $cloudflare Cloudflare preset on.
	 * @param array $server     $_SERVER (injectable for tests).
	 * @return string ISO 3166-1 alpha-2 (or Cloudflare's T1 for Tor), '' when unknown.
	 */
	public static function country( bool $cloudflare, ?array $server = null ): string {
		$server = null === $server ? $_SERVER : $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated below.
		$remote = self::valid( $server['REMOTE_ADDR'] ?? '' );
		if ( ! $cloudflare || '' === $remote || ! self::in_any( $remote, self::CLOUDFLARE ) ) {
			return '';
		}
		$code = strtoupper( (string) ( $server['HTTP_CF_IPCOUNTRY'] ?? '' ) );
		return preg_match( '/^[A-Z][A-Z0-9]$/', $code ) && 'XX' !== $code ? $code : '';
	}

	/** Keep the network, drop the host: 203.0.113.42 → 203.0.113.0, 2001:db8:1:2::5 → 2001:db8:1::. */
	public static function mask( string $ip ): string {
		$bin = self::valid( $ip ) ? @inet_pton( $ip ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bin ) {
			return '';
		}
		$keep = 4 === strlen( $bin ) ? 3 : 6;
		$bin  = substr( $bin, 0, $keep ) . str_repeat( "\0", strlen( $bin ) - $keep );
		return (string) inet_ntop( $bin );
	}

	/**
	 * Trusted-proxy entries as typed by an admin: valid IPs or CIDR ranges only.
	 *
	 * @param mixed $list
	 * @return string[]
	 */
	public static function clean_list( $list ): array {
		if ( is_string( $list ) ) {
			$list = preg_split( '/[\s,]+/', $list );
		}
		$out = array();
		foreach ( (array) $list as $entry ) {
			$entry = trim( (string) $entry );
			list( $addr, $bits ) = array_pad( explode( '/', $entry, 2 ), 2, null );
			if ( '' === self::valid( $addr ) ) {
				continue;
			}
			$max = false !== strpos( $addr, ':' ) ? 128 : 32;
			if ( null !== $bits && ( ! ctype_digit( $bits ) || (int) $bits > $max ) ) {
				continue;
			}
			$out[] = null === $bits ? $addr : $addr . '/' . (int) $bits;
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 50 );
	}

	/** IPv4/IPv6 membership of an address in an IP or CIDR range. */
	public static function in_cidr( string $ip, string $cidr ): bool {
		if ( false === strpos( $cidr, '/' ) ) {
			return $ip === $cidr;
		}
		list( $subnet, $bits ) = explode( '/', $cidr, 2 );
		$bits       = (int) $bits;
		$ip_bin     = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$subnet_bin = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false;
		}
		$bytes = intdiv( $bits, 8 );
		$rem   = $bits % 8;
		if ( $bytes > 0 && 0 !== substr_compare( $ip_bin, $subnet_bin, 0, $bytes ) ) {
			return false;
		}
		if ( 0 === $rem ) {
			return true;
		}
		$mask = ~( ( 1 << ( 8 - $rem ) ) - 1 ) & 0xFF;
		return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $subnet_bin[ $bytes ] ) & $mask );
	}

	private static function in_any( string $ip, array $ranges ): bool {
		foreach ( $ranges as $range ) {
			if ( self::in_cidr( $ip, (string) $range ) ) {
				return true;
			}
		}
		return false;
	}

	private static function valid( $ip ): string {
		$ip = is_string( $ip ) ? trim( $ip ) : '';
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
