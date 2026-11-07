<?php
/**
 * Live verifier: after a fix is saved and the page cache cleared, load the
 * real page and check that visitors (and search engines) now see the change.
 *
 * Outcomes:
 *  - verified     the live page shows every value we wrote
 *  - stale_cache  the plain URL still shows the old page but a cache-bypassing
 *                 request shows the new one (cache purged again)
 *  - mismatch     even an uncached request shows something else: the theme or
 *                 another plugin overrides it
 *  - unreachable  the site couldn't load its own page (change is still saved)
 *  - skipped      nothing checkable (schema/alt/redirect ops, unpublished page,
 *                 another SEO plugin owns the head)
 *  - deferred     over the per-request cap; the next audit re-checks
 *
 * Never throws; a verification problem never turns a saved fix into a failure.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-rendered-meta.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-heading-tree.php';

final class Digispot_Live_Verifier {

	const VERIFIED    = 'verified';
	const MISMATCH    = 'mismatch';
	const STALE_CACHE = 'stale_cache';
	const UNREACHABLE = 'unreachable';
	const SKIPPED     = 'skipped';
	const DEFERRED    = 'deferred';

	/** Inline verifications per request; the rest are deferred to the audit. */
	const MAX_PER_REQUEST = 10;

	const FIELDS = array( 'title', 'description', 'canonical', 'robots', 'h1' );

	/** Fields Digispot prints in the head (not checkable when another SEO plugin owns it). */
	const HEAD_FIELDS = array( 'title', 'description', 'canonical', 'robots' );

	/**
	 * @param int      $post_id  Post that was changed.
	 * @param array    $expected Subset of title/description/canonical/robots/h1 => value.
	 * @param string[] $vendors  Cache vendor ids that were purged (for hints).
	 * @return array{status:string,url:string,fields:array,hint:string,vendors:string[],fix:?string}
	 */
	public static function verify( int $post_id, array $expected, array $vendors = array() ): array {
		$url    = (string) get_permalink( $post_id );
		$result = self::result( self::SKIPPED, $url, array(), '', $vendors );

		try {
			$expected = array_filter(
				array_intersect_key( $expected, array_flip( self::FIELDS ) ),
				function ( $v ) {
					return is_scalar( $v ) && '' !== trim( (string) $v );
				}
			);
			if ( empty( $expected ) ) {
				return $result;
			}
			if ( 'publish' !== get_post_status( $post_id ) || '' === $url ) {
				$result['hint'] = __( 'Saved. This page isn\'t published yet, so there is nothing live to check.', 'digispot-ai' );
				return $result;
			}
			if ( class_exists( 'Digispot_Head_Manager' ) && ! Digispot_Head_Manager::owns_head() ) {
				foreach ( self::HEAD_FIELDS as $f ) {
					unset( $expected[ $f ] );
				}
				if ( empty( $expected ) ) {
					$other          = function_exists( 'digispot_other_seo_plugin_active' ) ? digispot_other_seo_plugin_active() : false;
					$result['hint'] = $other
						/* translators: %s: name of another SEO plugin */
						? sprintf( __( 'Saved. %s controls this site\'s SEO tags, so Digispot doesn\'t print them.', 'digispot-ai' ), $other )
						: __( 'Saved. Digispot\'s SEO tags are switched off on this site.', 'digispot-ai' );
					return $result;
				}
			}

			$first = Digispot_Page_Fetcher::fetch( $url );
			if ( '' === $first['html'] ) {
				// Same short negative cache the checkers already use for a failed
				// fetch, so the analyzer's own rendered-HTML read right after this
				// doesn't repeat the same timeout a moment later.
				// Shorter than the 1-hour verified-render TTL below: an outage is
				// usually transient (host hiccup, WAF blip), so the next check
				// should retry soon rather than treat it as settled for an hour.
				Digispot_Page_Fetcher::cache_set( (int) $post_id, '', 5 * MINUTE_IN_SECONDS );
				return self::result( self::UNREACHABLE, $url, self::fields( $expected, array() ), __( 'Digispot couldn\'t load this page from your server to check it. Your change is saved.', 'digispot-ai' ), $vendors );
			}

			$fields = self::fields( $expected, self::actual( $first['html'] ) );
			if ( self::all_ok( $fields ) ) {
				Digispot_Page_Fetcher::cache_set( (int) $post_id, $first['html'], HOUR_IN_SECONDS );
				return self::result( self::VERIFIED, $url, $fields, '', $vendors );
			}

			// Mismatch on the plain URL: is it the page cache, or the theme?
			$fresh = Digispot_Page_Fetcher::fetch( $url, array( 'bust_cache' => true ) );
			if ( '' !== $fresh['html'] ) {
				$fresh_fields = self::fields( $expected, self::actual( $fresh['html'] ) );
				if ( self::all_ok( $fresh_fields ) ) {
					if ( class_exists( 'Digispot_Cache_Purger' ) ) {
						$again   = Digispot_Cache_Purger::purge_post( $post_id );
						$vendors = array_values( array_unique( array_merge( $vendors, $again['vendors'] ) ) );
					}
					Digispot_Page_Fetcher::cache_set( (int) $post_id, $fresh['html'], HOUR_IN_SECONDS );
					return self::result( self::STALE_CACHE, $url, $fields, self::stale_hint( $vendors ), $vendors );
				}
				$fields = $fresh_fields;
			}

			// Seed the rendered-HTML cache with whatever we actually fetched, even on
			// a mismatch: the re-analysis that follows a fix (Digispot_SEO_Analyzer)
			// otherwise fetches the very same page again a moment later.
			$seed_html = '' !== $fresh['html'] ? $fresh['html'] : $first['html'];
			if ( '' !== $seed_html ) {
				Digispot_Page_Fetcher::cache_set( (int) $post_id, $seed_html, HOUR_IN_SECONDS );
			}

			$result = self::result( self::MISMATCH, $url, $fields, self::mismatch_hint( $fields ), $vendors );
			if ( isset( $fields['title'] ) && ! $fields['title']['ok'] && class_exists( 'Digispot_Theme_Compat' )
				&& Digispot_Theme_Compat::title_rewrite_recommended() && ! Digispot_Theme_Compat::title_rewrite_enabled() ) {
				$result['fix'] = 'enable_title_rewrite';
			}
			return $result;
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::warning( 'Live verification failed', array( 'post_id' => $post_id, 'error' => $e->getMessage() ) );
			}
			return self::result( self::UNREACHABLE, $url, array(), __( 'Digispot couldn\'t check the live page. Your change is saved.', 'digispot-ai' ), $vendors );
		}
	}

	/**
	 * What the live page should show after a write, from the stored values.
	 *
	 * @param int      $post_id
	 * @param string[] $fields    Fields that were written.
	 * @param array    $overrides Explicit expected values (e.g. the H1 text written).
	 * @return array<string,string>
	 */
	public static function expected_from_meta( int $post_id, array $fields, array $overrides = array() ): array {
		$expected = array();
		foreach ( array_unique( $fields ) as $field ) {
			if ( array_key_exists( $field, $overrides ) ) {
				$expected[ $field ] = (string) $overrides[ $field ];
				continue;
			}
			switch ( $field ) {
				case 'title':
					$expected['title'] = (string) get_post_meta( $post_id, '_digispot_meta_title', true );
					break;
				case 'description':
					$expected['description'] = (string) get_post_meta( $post_id, '_digispot_meta_description', true );
					break;
				case 'canonical':
					$canonical             = (string) get_post_meta( $post_id, '_digispot_canonical_url', true );
					$expected['canonical'] = '' !== $canonical ? $canonical : (string) get_permalink( $post_id );
					break;
				case 'robots':
					$expected['robots'] = (string) get_post_meta( $post_id, '_digispot_meta_robots', true );
					break;
				case 'h1':
					$expected['h1'] = (string) get_the_title( $post_id );
					break;
			}
		}
		return $expected;
	}

	/**
	 * Comparable form of a value: entities decoded, typographic quotes and
	 * dashes straightened, whitespace collapsed; canonical host lower-cased and
	 * trailing slash dropped; robots as a sorted directive set.
	 */
	public static function normalize( string $field, string $value ): string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( 'canonical' === $field ) {
			$value = trim( $value );
			$parts = wp_parse_url( $value );
			if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
				$value = strtolower( ( $parts['scheme'] ?? 'http' ) . '://' . $parts['host'] )
					. ( ! empty( $parts['port'] ) ? ':' . $parts['port'] : '' )
					. ( $parts['path'] ?? '' )
					. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			}
			return untrailingslashit( $value );
		}

		if ( 'robots' === $field ) {
			$set = array_filter( array_map( 'trim', explode( ',', strtolower( $value ) ) ) );
			$set = array_unique( $set );
			sort( $set );
			return implode( ',', $set );
		}

		$value = wp_strip_all_tags( $value );
		$value = strtr(
			$value,
			array(
				"\u{2018}" => "'",
				"\u{2019}" => "'",
				"\u{201C}" => '"',
				"\u{201D}" => '"',
				"\u{2032}" => "'",
				"\u{2033}" => '"',
				"\u{2013}" => '-',
				"\u{2014}" => '-',
				"\u{2026}" => '...',
				"\u{00A0}" => ' ',
			)
		);
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Compare expected values with a rendered page, field by field, with the
	 * same normalisation verify() uses. Empty expected values are skipped.
	 *
	 * @return array<string,array{expected:string,actual:string,ok:bool}>
	 */
	public static function compare( array $expected, string $html ): array {
		$expected = array_filter(
			array_intersect_key( $expected, array_flip( self::FIELDS ) ),
			static function ( $v ) {
				return is_scalar( $v ) && '' !== trim( (string) $v );
			}
		);
		return self::fields( $expected, self::actual( $html ) );
	}

	// ------------------------------------------------------------------

	/**
	 * @return array<string,string>
	 */
	private static function actual( string $html ): array {
		$meta     = Digispot_Rendered_Meta::from_html( $html );
		$headings = Digispot_Heading_Tree::from_html( $html );
		$h1       = '';
		foreach ( $headings as $heading ) {
			if ( 1 === $heading['level'] ) {
				$h1 = $heading['text'];
				break;
			}
		}
		return array(
			'title'       => $meta['title'],
			'description' => $meta['description'],
			'canonical'   => $meta['canonical'],
			'robots'      => $meta['robots'],
			'h1'          => $h1,
		);
	}

	/**
	 * @return array<string,array{expected:string,actual:string,ok:bool}>
	 */
	private static function fields( array $expected, array $actual ): array {
		$out = array();
		foreach ( $expected as $field => $want ) {
			$got = isset( $actual[ $field ] ) ? (string) $actual[ $field ] : '';
			if ( 'robots' === $field ) {
				// Every directive we set must be present; core may add others (max-image-preview).
				$want_set = array_filter( explode( ',', self::normalize( 'robots', (string) $want ) ) );
				$got_set  = explode( ',', self::normalize( 'robots', $got ) );
				$ok       = '' !== $got && ! array_diff( $want_set, $got_set );
			} else {
				$ok = '' !== $got && self::normalize( $field, (string) $want ) === self::normalize( $field, $got );
			}
			$out[ $field ] = array(
				'expected' => (string) $want,
				'actual'   => $got,
				'ok'       => $ok,
			);
		}
		return $out;
	}

	private static function all_ok( array $fields ): bool {
		foreach ( $fields as $f ) {
			if ( empty( $f['ok'] ) ) {
				return false;
			}
		}
		return ! empty( $fields );
	}

	private static function stale_hint( array $vendors ): string {
		$names = class_exists( 'Digispot_Cache_Purger' ) ? Digispot_Cache_Purger::names( $vendors ) : array();
		if ( $names ) {
			/* translators: %s: cache plugin names */
			return sprintf( __( 'Your page cache (%s) was still showing the old version. Digispot cleared it again; refresh in a minute.', 'digispot-ai' ), implode( ', ', $names ) );
		}
		return __( 'A page cache was still showing the old version. Digispot cleared what it could; if it persists, clear your host\'s cache.', 'digispot-ai' );
	}

	private static function mismatch_hint( array $fields ): string {
		if ( isset( $fields['title'] ) && ! $fields['title']['ok'] ) {
			if ( class_exists( 'Digispot_Theme_Compat' ) && Digispot_Theme_Compat::title_rewrite_recommended() && ! Digispot_Theme_Compat::title_rewrite_enabled() ) {
				return __( 'Your theme writes its own page title. Turn on Title rewrite so your Digispot title is used.', 'digispot-ai' );
			}
			return __( 'Your theme or another plugin is changing the title after Digispot.', 'digispot-ai' );
		}
		if ( isset( $fields['h1'] ) && ! $fields['h1']['ok'] ) {
			return __( 'Your theme or page builder shows a different main heading.', 'digispot-ai' );
		}
		return __( 'Another plugin or your theme prints its own tag, so the live page shows something else.', 'digispot-ai' );
	}

	private static function result( string $status, string $url, array $fields, string $hint, array $vendors ): array {
		return array(
			'status'  => $status,
			'url'     => $url,
			'fields'  => $fields,
			'hint'    => $hint,
			'vendors' => array_values( $vendors ),
			'fix'     => null,
		);
	}
}
