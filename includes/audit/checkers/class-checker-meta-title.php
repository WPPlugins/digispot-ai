<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Meta Title Checker
 *
 * Checks the served <title> length and optional focus-keyword presence.
 * Length bands are soft guidance — Google may rewrite titles.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Meta_Title extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'meta_title';
		$this->name     = 'Meta Title';
		$this->category = 'meta';
		$this->weight   = 10;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__ ) . '/lib/class-rendered-meta.php';

		$html       = $this->get_rendered_page_html( $post_id );
		$rendered   = Digispot_Rendered_Meta::from_html( $html );
		$meta_title = $rendered['title'];
		$source     = 'rendered';
		$confidence = 'high';

		// Never invent success from post_title / Digispot meta when the page could
		// not be fetched or has no served <title>.
		if ( '' === $meta_title ) {
			$configured = get_post_meta( $post_id, '_digispot_meta_title', true );
			$confidence = 'low';
			$source     = '' !== $html ? 'rendered-missing' : 'meta';

			if ( '' === trim( (string) $configured ) ) {
				return $this->finding( array(
					'severity'       => 'info',
					'score'          => 0,
					'impact'         => 'high',
					'confidence'     => $confidence,
					'message'        => 'Meta title is missing on the served page',
					'recommendation' => 'Add a unique, descriptive title (rough guide: 50–60 characters). Google may rewrite titles in search results.',
					'evidence'       => array( 'length' => 0, 'source' => $source ),
				) );
			}

			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 50,
				'impact'         => 'high',
				'confidence'     => $confidence,
				'message'        => 'Title is configured in Digispot but could not be verified on the live page',
				'recommendation' => 'Confirm the title appears in the served HTML (Google Rich Results / View Source). Length was not scored from post title fallbacks.',
				'evidence'       => array(
					'length'      => mb_strlen( (string) $configured ),
					'source'      => $source,
					'configured'  => true,
				),
			) );
		}

		$conflicts = $this->detect_seo_plugin_conflicts();
		$owned_by  = ! empty( $conflicts ) ? implode( ', ', wp_list_pluck( $conflicts, 'name' ) ) : '';

		$focus_keyword = $this->get_focus_keyword( $post_id );
		$title_length  = mb_strlen( $meta_title );

		$optimal_min = 50;
		$optimal_max = 60;
		$max_length  = 70;

		$score          = 100;
		$severity       = 'success';
		$message        = 'Meta title looks well optimized';
		$recommendation = '';

		if ( $title_length < $optimal_min ) {
			$score          = 70;
			$severity       = 'info';
			$message        = "Meta title is short ({$title_length} characters)";
			$recommendation = "Consider closer to {$optimal_min}–{$optimal_max} characters if you want to use more of the SERP space. Short titles are not an SEO error.";
		} elseif ( $title_length > $max_length ) {
			$score          = 60;
			$severity       = 'info';
			$message        = "Meta title is long ({$title_length} characters)";
			$recommendation = "Consider shortening toward {$optimal_min}–{$optimal_max} characters. Google may truncate longer titles.";
		} elseif ( $title_length > $optimal_max ) {
			$score          = 85;
			$severity       = 'info';
			$message        = "Meta title length is acceptable ({$title_length} characters)";
			$recommendation = "Optional: keep around {$optimal_min}–{$optimal_max} characters.";
		}

		$has_keyword = false;
		if ( ! empty( $focus_keyword ) ) {
			$has_keyword = $this->keyword_in_text( $focus_keyword, $meta_title );
			if ( ! $has_keyword ) {
				// Keyword miss is a soft recommendation only — do not raise severity.
				$recommendation = trim(
					$recommendation . ' Consider including your focus keyword "' . esc_html( $focus_keyword ) . '" in the title when it reads naturally.'
				);
			} else {
				$keyword_position = stripos( $meta_title, $focus_keyword );
				if ( 0 === $keyword_position ) {
					$score = min( 100, $score + 5 );
				}
			}
		}

		$evidence = array(
			'length'  => $title_length,
			'optimal' => '50-60',
			'keyword' => $has_keyword ? 'present' : ( $focus_keyword ? 'missing' : 'n/a' ),
			'source'  => $source,
		);
		if ( '' !== $owned_by ) {
			$evidence['owned_by'] = $owned_by;
		}

		return $this->finding( array(
			'severity'       => $severity,
			'score'          => $score,
			'impact'         => 'high',
			'confidence'     => $confidence,
			'message'        => $message,
			'recommendation' => trim( $recommendation ),
			'evidence'       => $evidence,
		) );
	}
}
