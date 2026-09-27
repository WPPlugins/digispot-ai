<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Meta Description Checker
 *
 * Checks the served meta description. Length bands follow ~120–160 guidance.
 * Never treats synthesized excerpt/content as a present description.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Meta_Description extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'meta_description';
		$this->name     = 'Meta Description';
		$this->category = 'meta';
		$this->weight   = 9;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__ ) . '/lib/class-rendered-meta.php';

		$html             = $this->get_rendered_page_html( $post_id );
		$rendered         = Digispot_Rendered_Meta::from_html( $html );
		$meta_description = $rendered['description'];
		$source           = 'rendered';
		$confidence       = 'high';

		if ( '' === $meta_description ) {
			$configured = get_post_meta( $post_id, '_digispot_meta_description', true );
			$confidence = 'low';
			$source     = '' !== $html ? 'rendered-missing' : 'meta';

			// Do NOT synthesize from excerpt/content — that invents a false "present".
			if ( '' === trim( (string) $configured ) ) {
				return $this->finding( array(
					'severity'       => 'info',
					'score'          => 0,
					'impact'         => 'high',
					'confidence'     => $confidence,
					'message'        => 'Meta description is missing on the served page',
					'recommendation' => 'Add a unique meta description (rough guide: 120–160 characters). Google may generate its own snippet.',
					'evidence'       => array( 'length' => 0, 'source' => $source ),
				) );
			}

			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 50,
				'impact'         => 'high',
				'confidence'     => $confidence,
				'message'        => 'Description is configured in Digispot but could not be verified on the live page',
				'recommendation' => 'Confirm the meta description appears in served HTML. Excerpt/content fallbacks are not counted as a present description.',
				'evidence'       => array(
					'length'     => mb_strlen( (string) $configured ),
					'source'     => $source,
					'configured' => true,
				),
			) );
		}

		$conflicts = $this->detect_seo_plugin_conflicts();
		$owned_by  = ! empty( $conflicts ) ? implode( ', ', wp_list_pluck( $conflicts, 'name' ) ) : '';

		$focus_keyword = $this->get_focus_keyword( $post_id );
		$desc_length   = mb_strlen( $meta_description );

		// Soft bands aligned closer to Yoast (~120–156) / common SERP guidance.
		$optimal_min = 120;
		$optimal_max = 160;
		$max_length  = 170;

		$score          = 100;
		$severity       = 'success';
		$message        = 'Meta description looks well optimized';
		$recommendation = '';

		if ( $desc_length < $optimal_min ) {
			$score          = 70;
			$severity       = 'info';
			$message        = "Meta description is short ({$desc_length} characters)";
			$recommendation = "Consider around {$optimal_min}–{$optimal_max} characters to use more of the snippet space.";
		} elseif ( $desc_length > $max_length ) {
			$score          = 60;
			$severity       = 'info';
			$message        = "Meta description is long ({$desc_length} characters)";
			$recommendation = "Consider shortening toward {$optimal_min}–{$optimal_max} characters. Google may truncate longer snippets.";
		} elseif ( $desc_length > $optimal_max ) {
			$score          = 90;
			$severity       = 'info';
			$message        = "Meta description length is acceptable ({$desc_length} characters)";
			$recommendation = "Optional: keep around {$optimal_min}–{$optimal_max} characters.";
		}

		$has_keyword = false;
		if ( ! empty( $focus_keyword ) ) {
			$has_keyword = $this->keyword_in_text( $focus_keyword, $meta_description );
			if ( ! $has_keyword ) {
				$recommendation = trim(
					$recommendation . ' Consider including your focus keyword naturally in the description.'
				);
			}
		}

		// Optional CTA tip — never changes severity.
		$action_words = array( 'discover', 'learn', 'find', 'get', 'explore', 'read', 'see', 'shop', 'buy', 'download' );
		$has_action   = false;
		$desc_lower   = strtolower( $meta_description );
		foreach ( $action_words as $word ) {
			if ( false !== strpos( $desc_lower, $word ) ) {
				$has_action = true;
				break;
			}
		}
		if ( ! $has_action && 'success' === $severity && '' === $recommendation ) {
			$recommendation = 'Optional: consider a clearer call-to-action phrase to encourage clicks.';
		}

		$evidence = array(
			'length'  => $desc_length,
			'optimal' => '120-160',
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
