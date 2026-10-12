<?php
/**
 * Text analyzer.
 *
 * English-only heuristics shared by the readability trio (passive_voice,
 * transition_words, subheading_distribution) and the AEO/GEO packs
 * (question_headings, number_facts, power_words). Every English-dependent
 * checker calls is_english() first and excludes itself elsewhere — see
 * checkers/readability/*.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-keyword-matcher.php';

final class Digispot_Text_Analyzer {

	/** @var string[]|null */
	private static $irregular_participles = null;

	/** @var string[]|null */
	private static $transitions = null;

	/** @var string[]|null */
	private static $power_words = null;

	/**
	 * Whether the text is English: the post's own language on a multilingual
	 * site, else the site locale. Language-dependent checks (readability trio,
	 * AEO heuristics) exclude themselves on any other language rather than
	 * produce unreliable results.
	 *
	 * @param int $post_id Post being checked; 0 = the site locale.
	 */
	public static function is_english( int $post_id = 0 ): bool {
		$locale = ( $post_id > 0 && class_exists( 'Digispot_Multilingual' ) ) ? Digispot_Multilingual::content_locale( $post_id ) : get_locale();
		return 0 === strpos( (string) $locale, 'en' );
	}

	/**
	 * Split plain text into sentences, dropping fragments under 3 words
	 * (headings, labels, stray punctuation) that would skew a ratio.
	 *
	 * @return string[]
	 */
	public static function sentences( string $text ): array {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return array();
		}
		$parts = preg_split( '/[.!?]+|\r\n|\n/', $text );
		$out   = array();
		foreach ( (array) $parts as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			if ( str_word_count( $part ) < 3 ) {
				continue;
			}
			$out[] = $part;
		}
		return $out;
	}

	/**
	 * Share of sentences using a passive construction: an auxiliary
	 * (am|is|are|was|were|be|been|being|get|got|gets) followed by, at most,
	 * one adverb, then a past participle (regular -ed/-en or a known
	 * irregular). "-ing" adjectives ("interesting") are excluded by the
	 * participle-suffix requirement.
	 *
	 * @param string[] $sentences From sentences().
	 */
	public static function passive_ratio( array $sentences ): float {
		if ( empty( $sentences ) ) {
			return 0.0;
		}
		$passive = 0;
		foreach ( $sentences as $sentence ) {
			if ( self::is_passive( $sentence ) ) {
				$passive++;
			}
		}
		return $passive / count( $sentences );
	}

	private static function is_passive( string $sentence ): bool {
		$aux = '(?:am|is|are|was|were|be|been|being|get|gets|got|gotten)';
		// One-or-more chained auxiliaries ("was being") then an optional
		// adverb (word ending -ly), then the candidate participle.
		if ( ! preg_match_all( '/(?:\b' . $aux . '\b\s+)+(?:\w+ly\s+)?(\w+)/i', $sentence, $m ) ) {
			return false;
		}
		foreach ( $m[1] as $candidate ) {
			$word = strtolower( $candidate );
			if ( in_array( $word, self::irregular_participles(), true ) ) {
				return true;
			}
			if ( preg_match( '/^\w+(ed|en)$/i', $word ) && ! preg_match( '/ing$/i', $word ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Share of sentences that open with (or contain) a transition word or
	 * phrase from the shared vocabulary.
	 *
	 * @param string[] $sentences From sentences().
	 */
	public static function transition_ratio( array $sentences ): float {
		if ( empty( $sentences ) ) {
			return 0.0;
		}
		$hits = 0;
		foreach ( $sentences as $sentence ) {
			$lower = strtolower( trim( $sentence ) );
			foreach ( self::transitions() as $phrase ) {
				if ( false !== strpos( $phrase, '...' ) ) {
					continue; // two-part connectives aren't single-substring matches.
				}
				if ( 0 === strpos( $lower, $phrase . ' ' ) || 0 === strpos( $lower, $phrase . ',' )
					|| false !== strpos( $lower, ' ' . $phrase . ' ' ) ) {
					$hits++;
					continue 2;
				}
			}
		}
		return $hits / count( $sentences );
	}

	/**
	 * Which of the given heading texts read as a question: ends with "?" or
	 * opens with a WH-word/auxiliary.
	 *
	 * @param string[] $headings
	 * @return string[] The question-style subset, in the given order.
	 */
	public static function question_headings( array $headings ): array {
		$lead = '/^(how|what|why|when|where|which|who|can|does|do|is|are|should)\b/i';
		$out  = array();
		foreach ( $headings as $h ) {
			$h = trim( (string) $h );
			if ( '' === $h ) {
				continue;
			}
			if ( '?' === substr( $h, -1 ) || preg_match( $lead, $h ) ) {
				$out[] = $h;
			}
		}
		return $out;
	}

	/**
	 * Split rendered HTML into sections at each H2-H6 boundary (an H1 is the
	 * page title, not a subheading break). Each section's word count uses
	 * the same counter as keyword density for consistent evidence.
	 *
	 * @return array<int,array{heading:string,words:int}>
	 */
	public static function sections( string $html ): array {
		if ( '' === $html ) {
			return array();
		}
		$parts = preg_split( '/(<h[2-6]\b[^>]*>.*?<\/h[2-6]>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! $parts ) {
			return array();
		}

		$sections = array();
		$heading  = '';
		$buffer   = '';
		foreach ( $parts as $part ) {
			if ( preg_match( '/^<h[2-6]\b[^>]*>(.*?)<\/h[2-6]>$/is', $part, $m ) ) {
				if ( '' !== trim( wp_strip_all_tags( $buffer ) ) || '' !== $heading ) {
					$sections[] = array(
						'heading' => $heading,
						'words'   => Digispot_Keyword_Matcher::word_count( wp_strip_all_tags( $buffer ) ),
					);
				}
				$heading = trim( wp_strip_all_tags( $m[1] ) );
				$buffer  = '';
				continue;
			}
			$buffer .= $part;
		}
		if ( '' !== trim( wp_strip_all_tags( $buffer ) ) || '' !== $heading ) {
			$sections[] = array(
				'heading' => $heading,
				'words'   => Digispot_Keyword_Matcher::word_count( wp_strip_all_tags( $buffer ) ),
			);
		}
		return $sections;
	}

	/**
	 * Overlapping n-word shingles of plain text (default 5), lowercased,
	 * whitespace-normalized. Used for near-duplicate detection (Jaccard).
	 *
	 * @return string[]
	 */
	public static function shingles( string $text, int $size = 5 ): array {
		$words = preg_split( '/\s+/', strtolower( trim( wp_strip_all_tags( $text ) ) ) );
		$words = array_values( array_filter( (array) $words, static fn( $w ) => '' !== $w ) );
		if ( count( $words ) < $size ) {
			return $words ? array( implode( ' ', $words ) ) : array();
		}
		$out = array();
		for ( $i = 0; $i <= count( $words ) - $size; $i++ ) {
			$out[] = implode( ' ', array_slice( $words, $i, $size ) );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Jaccard similarity of two shingle sets: |A∩B| / |A∪B|. Two empty sets
	 * are defined as identical (1.0) for symmetry with jaccard($a,$a) === 1.0.
	 */
	public static function jaccard( array $a, array $b ): float {
		if ( empty( $a ) && empty( $b ) ) {
			return 1.0;
		}
		$union = array_unique( array_merge( $a, $b ) );
		if ( empty( $union ) ) {
			return 1.0;
		}
		$intersection = array_intersect( $a, $b );
		return count( $intersection ) / count( $union );
	}

	/**
	 * Number-like "facts" in text: percentages, 4-digit years (1900-2099),
	 * and numbers with thousands separators (>= 4 digits).
	 *
	 * @return string[]
	 */
	public static function number_facts( string $text ): array {
		$facts = array();
		if ( preg_match_all( '/\b\d+(?:\.\d+)?%/', $text, $m ) ) {
			$facts = array_merge( $facts, $m[0] );
		}
		if ( preg_match_all( '/\b(?:19|20)\d{2}\b/', $text, $m ) ) {
			$facts = array_merge( $facts, $m[0] );
		}
		if ( preg_match_all( '/\b\d[\d,]{3,}\b/', $text, $m ) ) {
			$facts = array_merge( $facts, $m[0] );
		}
		return array_values( array_unique( $facts ) );
	}

	/** @return string[] */
	public static function power_words(): array {
		if ( null === self::$power_words ) {
			$list               = include __DIR__ . '/data/en-power-words.php';
			self::$power_words = is_array( $list ) ? $list : array();
		}
		return self::$power_words;
	}

	/** @return string[] */
	private static function irregular_participles(): array {
		if ( null === self::$irregular_participles ) {
			$list                          = include __DIR__ . '/data/en-irregular-participles.php';
			self::$irregular_participles = is_array( $list ) ? $list : array();
		}
		return self::$irregular_participles;
	}

	/** @return string[] */
	private static function transitions(): array {
		if ( null === self::$transitions ) {
			$list              = include __DIR__ . '/data/en-transitions.php';
			self::$transitions = is_array( $list ) ? $list : array();
		}
		return self::$transitions;
	}
}
