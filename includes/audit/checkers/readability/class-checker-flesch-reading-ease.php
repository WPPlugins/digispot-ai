<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Flesch Reading Ease Checker
 *
 * Calculates Flesch Reading Ease score (0-100).
 * Higher scores = easier to read. Target: 60+ for general audience.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Flesch_Reading_Ease extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'flesch_reading_ease';
		$this->name     = __( 'Flesch Reading Ease', 'digispot-ai' );
		$this->category = 'readability';
		$this->weight   = 7;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$content = $this->get_post_content( $post_id );

		if ( empty( $content ) ) {
			return $this->build_result(
				0,
				'info',
				__( 'No content to analyze', 'digispot-ai' ),
				__( 'Add content to check readability.', 'digispot-ai' ),
				array(
					'flesch_score'  => 0,
					'reading_level' => '',
				)
			);
		}

		// Flesch Reading Ease is English-oriented — skip scoring for other languages.
		// The page's language decides (site locale on single-language sites), not the admin's UI language.
		$locale = class_exists( 'Digispot_Multilingual' ) ? Digispot_Multilingual::content_locale( (int) $post_id ) : get_locale();
		if ( 0 !== stripos( (string) $locale, 'en' ) ) {
			$result = $this->build_result(
				0,
				'info',
				__( 'Flesch Reading Ease is not evaluated for this site language', 'digispot-ai' ),
				__( 'This formula is designed for English text. Use sentence/paragraph checks for general readability guidance.', 'digispot-ai' ),
				array(
					'flesch_score'  => null,
					'reading_level' => '',
					'skipped'       => true,
					'locale'        => $locale,
				)
			);
			$result['exclude_from_score'] = true;
			return $result;
		}

		$flesch_score  = $this->calculate_flesch_score( $content );
		$reading_level = $this->get_reading_level( $flesch_score );

		$score          = 0;
		$severity       = 'info';
		$message        = '';
		$recommendation = '';

		if ( $flesch_score >= 60 ) {
			$score    = 100;
			$severity = 'success';
			$message  = sprintf( /* translators: 1: flesch score, 2: reading level */ __( 'Good readability (Flesch: %1$s, %2$s)', 'digispot-ai' ), $flesch_score, $reading_level );
		} elseif ( $flesch_score >= 50 ) {
			$score          = 80;
			$severity       = 'info';
			$message        = sprintf( /* translators: 1: flesch score, 2: reading level */ __( 'Fairly readable (Flesch: %1$s, %2$s)', 'digispot-ai' ), $flesch_score, $reading_level );
			$recommendation = __( 'Consider simplifying some sentences for clearer reading. This is readability guidance, not a ranking factor.', 'digispot-ai' );
		} elseif ( $flesch_score >= 30 ) {
			$score          = 60;
			$severity       = 'info';
			$message        = sprintf( /* translators: 1: flesch score, 2: reading level */ __( 'May be difficult to read (Flesch: %1$s, %2$s)', 'digispot-ai' ), $flesch_score, $reading_level );
			$recommendation = __( 'Consider shorter sentences and simpler words for a general audience. Target around 60+ when writing for broad readers.', 'digispot-ai' );
		} else {
			$score          = 40;
			$severity       = 'info';
			$message        = sprintf( /* translators: 1: flesch score, 2: reading level */ __( 'May be very difficult to read (Flesch: %1$s, %2$s)', 'digispot-ai' ), $flesch_score, $reading_level );
			$recommendation = __( 'Consider breaking up long sentences and simplifying vocabulary where appropriate for your audience.', 'digispot-ai' );
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'flesch_score'  => $flesch_score,
				'reading_level' => $reading_level,
			)
		);
	}

	/**
	 * Calculate Flesch Reading Ease score
	 *
	 * Formula: 206.835 - 1.015 * (total words / total sentences) - 84.6 * (total syllables / total words)
	 *
	 * @param string $text Text to analyze
	 * @return int Flesch score (0-100)
	 */
	private function calculate_flesch_score( $text ) {
		$word_count     = $this->word_count( $text );
		$sentence_count = $this->sentence_count( $text );
		$syllable_count = $this->count_syllables( $text );

		if ( $word_count === 0 || $sentence_count === 0 ) {
			return 0;
		}

		$avg_words_per_sentence = $word_count / $sentence_count;
		$avg_syllables_per_word = $syllable_count / $word_count;

		$score = 206.835 - ( 1.015 * $avg_words_per_sentence ) - ( 84.6 * $avg_syllables_per_word );

		return round( max( 0, min( 100, $score ) ) );
	}

	/**
	 * Count syllables in text
	 *
	 * @param string $text Text to analyze
	 * @return int Syllable count
	 */
	private function count_syllables( $text ) {
		$words = str_word_count( strtolower( $text ), 1 );
		$total_syllables = 0;

		foreach ( $words as $word ) {
			$total_syllables += $this->count_syllables_in_word( $word );
		}

		return $total_syllables;
	}

	/**
	 * Count syllables in a single word
	 *
	 * @param string $word Word to count
	 * @return int Syllable count
	 */
	private function count_syllables_in_word( $word ) {
		$word = strtolower( trim( $word ) );
		$syllables = 0;

		// Basic syllable counting (simplified)
		$vowels = array( 'a', 'e', 'i', 'o', 'u', 'y' );
		$previous_was_vowel = false;

		for ( $i = 0; $i < strlen( $word ); $i++ ) {
			$is_vowel = in_array( $word[ $i ], $vowels, true );

			if ( $is_vowel && ! $previous_was_vowel ) {
				$syllables++;
			}

			$previous_was_vowel = $is_vowel;
		}

		// Adjust for silent 'e'
		if ( substr( $word, -1 ) === 'e' && $syllables > 1 ) {
			// Don't subtract if it ends in a consonant + 'le' (e.g. table)
			if ( ! preg_match( '/[^aeiou]le$/', $word ) ) {
				$syllables--;
			}
		}

		return max( 1, $syllables );
	}

	/**
	 * Get reading level from Flesch score
	 *
	 * @param int $score Flesch score
	 * @return string Reading level
	 */
	private function get_reading_level( $score ) {
		if ( $score >= 90 ) {
			return __( 'Very Easy', 'digispot-ai' );
		} elseif ( $score >= 80 ) {
			return __( 'Easy', 'digispot-ai' );
		} elseif ( $score >= 70 ) {
			return __( 'Fairly Easy', 'digispot-ai' );
		} elseif ( $score >= 60 ) {
			return __( 'Standard', 'digispot-ai' );
		} elseif ( $score >= 50 ) {
			return __( 'Fairly Difficult', 'digispot-ai' );
		} elseif ( $score >= 30 ) {
			return __( 'Difficult', 'digispot-ai' );
		} else {
			return __( 'Very Difficult', 'digispot-ai' );
		}
	}
}
