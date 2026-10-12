<?php
/**
 * What a content rewrite would remove: links, headings, blocks, images,
 * shortcodes and text. Run on every update-post-content preview and save so
 * the agent (dry run) and the site owner (approval preview) see unintended
 * losses before the change goes live. Deterministic: whether the new copy
 * keeps the meaning is left to the agent that wrote it.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Content_Change_Check {

	/** Listed items per category; counts stay exact. */
	const MAX_LISTED = 10;

	/**
	 * @param string $before Stored post_content.
	 * @param string $after  Proposed post_content.
	 * @return array{risk:string,warnings:string[],words:array,links:array,headings:array,blocks_removed:array,images_removed:array,shortcodes_removed:array}
	 */
	public static function compare( string $before, string $after ): array {
		$links_before = self::links( $before );
		$links_after  = self::links( $after );
		$lost_links   = array_values( array_diff_key( $links_before, $links_after ) );
		$added_links  = array_values( array_diff_key( $links_after, $links_before ) );
		$lost_internal = array_values(
			array_filter(
				$lost_links,
				static function ( $l ) {
					return $l['internal'];
				}
			)
		);

		$head_before   = self::headings( $before );
		$head_after    = self::headings( $after );
		$lost_headings = array_values( array_diff_key( $head_before, $head_after ) );
		$new_headings  = array_values( array_diff_key( $head_after, $head_before ) );
		$h1_before     = self::count_level( $head_before, 1 );
		$h1_after      = self::count_level( $head_after, 1 );

		$blocks_removed = array();
		$blocks_before  = self::blocks( $before );
		$blocks_after   = self::blocks( $after );
		foreach ( $blocks_before as $name => $n ) {
			$left = $blocks_after[ $name ] ?? 0;
			if ( $left < $n ) {
				$blocks_removed[] = array( 'block' => $name, 'before' => $n, 'after' => $left );
			}
		}

		$images_removed     = array_values( array_diff( self::images( $before ), self::images( $after ) ) );
		$shortcodes_removed = array_values( array_diff( self::shortcodes( $before ), self::shortcodes( $after ) ) );

		$words_before = self::word_count( $before );
		$words_after  = self::word_count( $after );
		$drop         = $words_before > 0 ? (int) round( ( $words_before - $words_after ) * 100 / $words_before ) : 0;

		$warnings = array();
		if ( $lost_links ) {
			$warnings[] = sprintf(
				/* translators: 1: number of links, 2: number of internal links, 3: addresses */
				__( 'Removes %1$d link(s), %2$d of them internal: %3$s', 'digispot-ai' ),
				count( $lost_links ),
				count( $lost_internal ),
				implode( ', ', array_slice( wp_list_pluck( $lost_links, 'url' ), 0, 5 ) )
			);
		}
		if ( $lost_headings ) {
			$warnings[] = sprintf(
				/* translators: %s: heading texts */
				__( 'Removes heading(s): %s', 'digispot-ai' ),
				implode( ', ', array_map( static fn( $h ) => '"' . $h['text'] . '"', array_slice( $lost_headings, 0, 5 ) ) )
			);
		}
		if ( $h1_after > 1 && $h1_after > $h1_before ) {
			/* translators: %d: number of H1 headings */
			$warnings[] = sprintf( __( 'The content would have %d H1 headings; a page should have one.', 'digispot-ai' ), $h1_after );
		}
		if ( $blocks_removed ) {
			$warnings[] = sprintf(
				/* translators: %s: block names with counts */
				__( 'Removes blocks: %s', 'digispot-ai' ),
				implode( ', ', array_map( static fn( $b ) => $b['block'] . ' (' . $b['before'] . ' → ' . $b['after'] . ')', array_slice( $blocks_removed, 0, 5 ) ) )
			);
		}
		if ( $images_removed ) {
			/* translators: %d: number of images */
			$warnings[] = sprintf( __( 'Removes %d image(s).', 'digispot-ai' ), count( $images_removed ) );
		}
		if ( $shortcodes_removed ) {
			/* translators: %s: shortcode names */
			$warnings[] = sprintf( __( 'Removes shortcode(s) that may show forms or widgets: %s', 'digispot-ai' ), implode( ', ', array_map( static fn( $s ) => '[' . $s . ']', $shortcodes_removed ) ) );
		}
		if ( $drop >= 20 ) {
			/* translators: 1: percent, 2: words before, 3: words after */
			$warnings[] = sprintf( __( 'The text is %1$d%% shorter (%2$d → %3$d words).', 'digispot-ai' ), $drop, $words_before, $words_after );
		}

		$risk = 'none';
		if ( $warnings ) {
			$risk = ( $drop >= 40 || count( $lost_internal ) >= 3 || count( $blocks_removed ) >= 3 || $shortcodes_removed || count( $images_removed ) >= 3 ) ? 'high' : 'review';
		}

		return array(
			'risk'               => $risk,
			'warnings'           => $warnings,
			'words'              => array( 'before' => $words_before, 'after' => $words_after ),
			'links'              => array(
				'removed' => array_slice( $lost_links, 0, self::MAX_LISTED ),
				'added'   => array_slice( $added_links, 0, self::MAX_LISTED ),
				'removed_count' => count( $lost_links ),
				'added_count'   => count( $added_links ),
			),
			'headings'           => array(
				'removed' => array_slice( $lost_headings, 0, self::MAX_LISTED ),
				'added'   => array_slice( $new_headings, 0, self::MAX_LISTED ),
				'h1'      => array( 'before' => $h1_before, 'after' => $h1_after ),
			),
			'blocks_removed'     => $blocks_removed,
			'images_removed'     => array_slice( $images_removed, 0, self::MAX_LISTED ),
			'shortcodes_removed' => $shortcodes_removed,
		);
	}

	/** @return array<string,array{url:string,anchor:string,internal:bool}> keyed by normalized address. */
	private static function links( string $html ): array {
		$out  = array();
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( preg_match_all( '/<a\s[^>]*href=(["\'])([^"\']+)\1[^>]*>(.*?)<\/a>/is', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $a ) {
				$url = trim( html_entity_decode( $a[2], ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $url || '#' === $url[0] ) {
					continue;
				}
				$key = strtolower( untrailingslashit( $url ) );
				if ( ! isset( $out[ $key ] ) ) {
					$host        = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
					$out[ $key ] = array(
						'url'      => $url,
						'anchor'   => trim( html_entity_decode( wp_strip_all_tags( $a[3] ), ENT_QUOTES, 'UTF-8' ) ),
						'internal' => '' === $host || $host === $home,
					);
				}
			}
		}
		return $out;
	}

	/** @return array<string,array{level:int,text:string}> keyed by level and lower-cased text. */
	private static function headings( string $html ): array {
		$out = array();
		if ( preg_match_all( '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $h ) {
				$text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $h[2] ), ENT_QUOTES, 'UTF-8' ) ) );
				$key  = $h[1] . '|' . mb_strtolower( $text );
				if ( '' !== $text && ! isset( $out[ $key ] ) ) {
					$out[ $key ] = array( 'level' => (int) $h[1], 'text' => $text );
				}
			}
		}
		return $out;
	}

	private static function count_level( array $headings, int $level ): int {
		return count(
			array_filter(
				$headings,
				static function ( $h ) use ( $level ) {
					return $h['level'] === $level;
				}
			)
		);
	}

	/** @return array<string,int> block name => count, nested blocks included. */
	private static function blocks( string $html ): array {
		if ( ! function_exists( 'has_blocks' ) || ! has_blocks( $html ) ) {
			return array();
		}
		$counts = array();
		$walk   = static function ( array $blocks ) use ( &$walk, &$counts ) {
			foreach ( $blocks as $block ) {
				if ( ! empty( $block['blockName'] ) ) {
					$counts[ $block['blockName'] ] = ( $counts[ $block['blockName'] ] ?? 0 ) + 1;
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'] );
				}
			}
		};
		$walk( parse_blocks( $html ) );
		return $counts;
	}

	/** @return string[] image addresses. */
	private static function images( string $html ): array {
		$out = array();
		if ( preg_match_all( '/<img\b[^>]*\ssrc=(["\'])(.*?)\1/is', $html, $m ) ) {
			foreach ( $m[2] as $src ) {
				$out[] = html_entity_decode( trim( $src ), ENT_QUOTES, 'UTF-8' );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** @return string[] registered shortcode names used in the content. */
	private static function shortcodes( string $html ): array {
		if ( ! function_exists( 'get_shortcode_regex' ) || ! preg_match_all( '/' . get_shortcode_regex() . '/s', $html, $m ) ) {
			return array();
		}
		return array_values( array_unique( $m[2] ) );
	}

	/**
	 * Tags in the content that wp_kses_post() removes (iframe, script, form,
	 * input, svg, style…): maps, videos, booking widgets and tracking code a
	 * whole-content rewrite would delete, leaving script bodies as visible text.
	 *
	 * @return string[] Lowercase tag names, each once.
	 */
	public static function unsafe_tags( string $html ): array {
		if ( ! preg_match_all( '/<([a-zA-Z][a-zA-Z0-9-]*)\b/', (string) preg_replace( '/<!--.*?-->/s', '', $html ), $m ) ) {
			return array();
		}
		$allowed = wp_kses_allowed_html( 'post' );
		$tags    = array_unique( array_map( 'strtolower', $m[1] ) );
		return array_values(
			array_filter(
				$tags,
				static function ( $tag ) use ( $allowed ) {
					return ! isset( $allowed[ $tag ] );
				}
			)
		);
	}

	private static function word_count( string $html ): int {
		$text = preg_replace( '/<!--.*?-->/s', ' ', $html );
		$text = preg_replace( '/<\/?(?:p|div|h[1-6]|li|br|td|th|figcaption|blockquote)\b[^>]*>/i', ' ', (string) $text );
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
		return '' === $text ? 0 : count( preg_split( '/\s+/u', $text ) );
	}
}
