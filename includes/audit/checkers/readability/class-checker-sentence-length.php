<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Sentence Length Checker
 *
 * Checks average sentence length and flags overly long sentences.
 * Optimal: 15-20 words per sentence for readability.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Sentence_Length extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'sentence_length';
		$this->name     = __( 'Sentence Length', 'digispot-ai' );
		$this->category = 'readability';
		$this->weight   = 6;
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
				__( 'Add content to check sentence length.', 'digispot-ai' ),
				array(
					'avg_sentence_length' => 0,
					'long_sentences'      => 0,
				)
			);
		}

		$word_count     = $this->word_count( $content );
		$sentence_count = $this->sentence_count( $content );

		if ( $sentence_count === 0 ) {
			return $this->build_result(
				50,
				'info',
				__( 'No sentences detected', 'digispot-ai' ),
				'',
				array(
					'avg_sentence_length' => 0,
					'long_sentences'      => 0,
				)
			);
		}

		$avg_sentence_length = round( $word_count / $sentence_count, 1 );
		$long_sentences      = $this->count_long_sentences( $content );
		$long_percentage     = round( ( $long_sentences / $sentence_count ) * 100, 1 );

		$score          = 100;
		$severity       = 'success';
		$message        = '';
		$recommendation = '';

		// Optimal average: ~15–20 words per sentence (guidance).
		if ( $avg_sentence_length <= 20 ) {
			$score    = 100;
			$severity = 'success';
			$message  = sprintf( /* translators: %s: avg sentence length */ __( 'Good sentence length (avg: %s words)', 'digispot-ai' ), $avg_sentence_length );
		} elseif ( $avg_sentence_length <= 25 ) {
			$score          = 80;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: avg sentence length */ __( 'Sentence length could be shorter (avg: %s words)', 'digispot-ai' ), $avg_sentence_length );
			$recommendation = __( 'Consider breaking some longer sentences into shorter ones for easier reading.', 'digispot-ai' );
		} else {
			$score          = 60;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: avg sentence length */ __( 'Sentences tend to be long (avg: %s words)', 'digispot-ai' ), $avg_sentence_length );
			$recommendation = __( 'Consider shorter sentences (around 15–20 words) for clearer web reading.', 'digispot-ai' );
		}

		// Readability threshold: flag when more than ~25% of sentences are long.
		if ( $long_percentage > 25 ) {
			$score         -= 20;
			$severity       = 'info';
			$message        = sprintf( /* translators: 1: long percentage, 2: avg sentence length */ __( 'Many sentences are long (%1$s%% over 25 words; avg: %2$s)', 'digispot-ai' ), $long_percentage, $avg_sentence_length );
			$recommendation = sprintf( /* translators: %s: long percentage */ __( '%s%% of sentences are over 25 words. Consider shortening some for readability.', 'digispot-ai' ), $long_percentage );
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'avg_sentence_length' => $avg_sentence_length,
				'sentence_count'      => $sentence_count,
				'long_sentences'      => $long_sentences,
				'long_percentage'     => $long_percentage,
			)
		);
	}

	/**
	 * Count sentences longer than 25 words
	 *
	 * @param string $text Text to analyze
	 * @return int Count of long sentences
	 */
	private function count_long_sentences( $text ) {
		// Split into sentences
		$sentences = preg_split( '/[.!?]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$long_count = 0;

		foreach ( $sentences as $sentence ) {
			$words = str_word_count( trim( $sentence ) );
			if ( $words > 25 ) {
				$long_count++;
			}
		}

		return $long_count;
	}
}
