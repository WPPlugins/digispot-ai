<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Paragraph Length Checker
 *
 * Soft readability guidance for paragraph length on the web.
 * Not a ranking factor — never presented as a hard SEO error.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Paragraph_Length extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'paragraph_length';
		$this->name     = __( 'Paragraph Length', 'digispot-ai' );
		$this->category = 'readability';
		$this->weight   = 5;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		// Builder-aware extracted text (same path as other readability checkers).
		$content = $this->get_post_content( $post_id );

		if ( '' === trim( (string) $content ) ) {
			return $this->build_result(
				0,
				'info',
				__( 'No content to analyze', 'digispot-ai' ),
				'',
				array(
					'paragraph_count' => 0,
					'avg_words'       => 0,
					'long_paragraphs' => 0,
				)
			);
		}

		// Split on blank lines; get_post_content already stripped HTML.
		$paragraphs      = preg_split( '/\n\n+/', $content, -1, PREG_SPLIT_NO_EMPTY );
		$paragraph_count = is_array( $paragraphs ) ? count( $paragraphs ) : 0;

		if ( 0 === $paragraph_count ) {
			return $this->build_result(
				50,
				'info',
				__( 'No paragraphs detected', 'digispot-ai' ),
				'',
				array(
					'paragraph_count' => 0,
					'avg_words'       => 0,
					'long_paragraphs' => 0,
				)
			);
		}

		$total_words      = 0;
		$long_paragraphs  = 0;
		$short_paragraphs = 0;
		$counted          = 0;

		foreach ( $paragraphs as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( '' === $paragraph ) {
				continue;
			}

			$words        = str_word_count( $paragraph );
			$total_words += $words;
			$counted++;

			if ( $words > 150 ) {
				$long_paragraphs++;
			} elseif ( $words < 30 ) {
				$short_paragraphs++;
			}
		}

		if ( 0 === $counted ) {
			return $this->build_result(
				50,
				'info',
				__( 'No paragraphs detected', 'digispot-ai' ),
				'',
				array(
					'paragraph_count' => 0,
					'avg_words'       => 0,
					'long_paragraphs' => 0,
				)
			);
		}

		$avg_words       = round( $total_words / $counted, 1 );
		$long_percentage = round( ( $long_paragraphs / $counted ) * 100, 1 );

		$score          = 100;
		$severity       = 'success';
		$message        = '';
		$recommendation = '';

		if ( $avg_words >= 50 && $avg_words <= 150 ) {
			$score    = 100;
			$severity = 'success';
			$message  = sprintf( /* translators: %s: avg words */ __( 'Good paragraph length (avg: %s words)', 'digispot-ai' ), $avg_words );
		} elseif ( $avg_words < 50 ) {
			$score          = 80;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: avg words */ __( 'Paragraphs are short (avg: %s words)', 'digispot-ai' ), $avg_words );
			$recommendation = __( 'Optional: longer paragraphs can add depth when the topic needs it. Short blocks are fine for scannable web content.', 'digispot-ai' );
		} else {
			$score          = 70;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: avg words */ __( 'Paragraphs tend to be long (avg: %s words)', 'digispot-ai' ), $avg_words );
			$recommendation = __( 'Consider shorter paragraphs for easier scanning on the web.', 'digispot-ai' );
		}

		if ( $long_percentage > 30 ) {
			$score         -= 15;
			$severity       = 'info';
			$message        = sprintf( /* translators: 1: long percentage, 2: avg words */ __( 'Many paragraphs are long (%1$s%% over 150 words; avg: %2$s)', 'digispot-ai' ), $long_percentage, $avg_words );
			$recommendation = sprintf( /* translators: %s: long percentage */ __( '%s%% of paragraphs are over 150 words. Consider splitting some for easier reading.', 'digispot-ai' ), $long_percentage );
		}

		return $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'paragraph_count'  => $counted,
				'avg_words'        => $avg_words,
				'long_paragraphs'  => $long_paragraphs,
				'short_paragraphs' => $short_paragraphs,
				'long_percentage'  => $long_percentage,
			)
		);
	}
}
