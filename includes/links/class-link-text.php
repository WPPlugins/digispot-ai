<?php
/**
 * Link text helpers shared by the link suggester and the auto-link rules.
 *
 * One HTML walker for both: content is split into tags and text, and text
 * inside elements a link must never go into (existing links, headings,
 * buttons, captions, code, scripts, forms) is marked as excluded. Tags that
 * start a new block (paragraph, list item, cell…) start a new paragraph, so
 * callers can apply "one link per paragraph" and split sentences cleanly.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Link_Text {

	/** Elements whose text never receives a link. */
	const EXCLUDED = array( 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'button', 'figcaption', 'caption', 'code', 'pre', 'script', 'style', 'noscript', 'textarea', 'select', 'option', 'label', 'nav', 'kbd', 'samp', 'svg', 'template', 'summary', 'iframe', 'object' );

	/** Elements that start a new paragraph. */
	const BLOCKS = array( 'p', 'div', 'li', 'ul', 'ol', 'dl', 'dt', 'dd', 'td', 'th', 'tr', 'table', 'blockquote', 'section', 'article', 'aside', 'header', 'footer', 'main', 'figure', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'form', 'details', 'summary' );

	/** Void elements (never closed). */
	const VOID = array( 'br', 'hr', 'img', 'input', 'meta', 'link', 'source', 'wbr', 'area', 'base', 'col', 'embed', 'param', 'track' );

	/**
	 * Split HTML into tag and text tokens.
	 *
	 * @param string $html HTML.
	 * @return array<int, array{tag: bool, v: string, excluded: bool, para: int}>
	 */
	public static function tokens( $html ) {
		$parts  = preg_split( '/(<!--.*?-->|<[^>]*>)/s', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$out    = array();
		$depth  = array();
		$para   = 0;
		$active = 0;
		foreach ( (array) $parts as $part ) {
			if ( '<' !== $part[0] || ! preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9-]*)[^>]*?(\/?)>$/s', $part, $m ) ) {
				if ( '<' === $part[0] && 0 === strpos( $part, '<!--' ) ) {
					$out[] = array( 'tag' => true, 'v' => $part, 'excluded' => $active > 0, 'para' => $para );
					continue;
				}
				$out[] = array( 'tag' => false, 'v' => $part, 'excluded' => $active > 0, 'para' => $para );
				continue;
			}
			$name    = strtolower( $m[2] );
			$closing = '/' === $m[1];
			$self    = '/' === $m[3] || in_array( $name, self::VOID, true );
			if ( in_array( $name, self::BLOCKS, true ) ) {
				++$para;
			}
			if ( in_array( $name, self::EXCLUDED, true ) && ! $self ) {
				if ( $closing ) {
					if ( ! empty( $depth[ $name ] ) ) {
						--$depth[ $name ];
						--$active;
					}
				} else {
					$depth[ $name ] = ( $depth[ $name ] ?? 0 ) + 1;
					++$active;
				}
			}
			$out[] = array( 'tag' => true, 'v' => $part, 'excluded' => $active > 0, 'para' => $para );
		}
		return $out;
	}

	/**
	 * Plain-text paragraphs a link could go into: shortcodes removed, excluded
	 * elements skipped, entities decoded, whitespace collapsed.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	public static function paragraphs( $html ) {
		$html  = preg_replace( '/\[\/?[a-zA-Z0-9_-]+[^\]]*\]/', ' ', (string) $html );
		$paras = array();
		foreach ( self::tokens( $html ) as $t ) {
			if ( $t['tag'] ) {
				if ( ! isset( $paras[ $t['para'] ] ) ) {
					$paras[ $t['para'] ] = '';
				}
				continue;
			}
			if ( $t['excluded'] ) {
				continue;
			}
			$paras[ $t['para'] ] = ( $paras[ $t['para'] ] ?? '' ) . html_entity_decode( $t['v'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$out = array();
		foreach ( $paras as $p ) {
			$p = trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', $p ) );
			if ( '' !== $p ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Sentences of a text, each with the paragraph it came from.
	 *
	 * @param string[] $paragraphs Plain-text paragraphs.
	 * @return string[]
	 */
	public static function sentences( array $paragraphs ) {
		$out = array();
		foreach ( $paragraphs as $p ) {
			foreach ( preg_split( '/(?<=[.!?…])\s+(?=[\p{Lu}\p{N}"“‘\'(¿¡])/u', $p ) as $s ) {
				$s = trim( $s );
				// Fragments (a lone label, a price) are not sentences a link reads well in.
				if ( self::length( $s ) >= 20 && preg_match( '/\s/u', $s ) ) {
					$out[] = $s;
				}
			}
		}
		return $out;
	}

	/**
	 * Regex for a phrase: word boundaries, Unicode aware, flexible spaces,
	 * with an optional trailing "s"/"es" (no stemming beyond that).
	 *
	 * @param string $phrase     Phrase.
	 * @param bool   $match_case Case-sensitive.
	 * @return string
	 */
	public static function phrase_regex( $phrase, $match_case = false ) {
		$words = preg_split( '/\s+/u', trim( (string) $phrase ), -1, PREG_SPLIT_NO_EMPTY );
		$body  = implode( '[\s\x{00A0}]+', array_map( static function ( $w ) {
			return preg_quote( $w, '/' );
		}, $words ) );
		$tail  = preg_match( '/[\p{L}]$/u', (string) end( $words ) ) ? '(?:e?s)?' : '';
		return '/(?<![\p{L}\p{N}_])' . $body . $tail . '(?![\p{L}\p{N}_])/u' . ( $match_case ? '' : 'i' );
	}

	/**
	 * First match of a phrase in a text.
	 *
	 * @param string $text   Text.
	 * @param string $phrase Phrase.
	 * @param bool   $match_case Case-sensitive.
	 * @return array{0: int, 1: string}|null Character offset and matched text.
	 */
	public static function find( $text, $phrase, $match_case = false ) {
		if ( '' === trim( (string) $phrase ) || ! preg_match( self::phrase_regex( $phrase, $match_case ), (string) $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		return array( self::length( substr( $text, 0, $m[0][1] ) ), $m[0][0] );
	}

	/** Lower-case, collapsed spaces. */
	public static function norm( $s ) {
		$s = html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		return trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', $s ) );
	}

	/** Words in a phrase. */
	public static function word_count( $s ) {
		return count( preg_split( '/\s+/u', trim( (string) $s ), -1, PREG_SPLIT_NO_EMPTY ) );
	}

	/** Character length. */
	public static function length( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $s, 'UTF-8' ) : strlen( (string) $s );
	}

	/** Character substring. */
	public static function substr( $s, $start, $length = null ) {
		return function_exists( 'mb_substr' ) ? mb_substr( (string) $s, $start, $length, 'UTF-8' ) : substr( (string) $s, $start, $length );
	}
}
