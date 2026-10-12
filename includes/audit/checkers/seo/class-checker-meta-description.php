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

	// Length bands (characters). Shared with instant_rule() so the browser's
	// typing hint and the server score never disagree.
	const OPTIMAL_MIN = 120;
	const OPTIMAL_MAX = 160;
	const MAX_LENGTH  = 170;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'meta_description';
		$this->name     = __( 'Meta Description', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 9;
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'set_post_meta' );
	}

	/**
	 * @return array
	 */
	public function instant_rule() {
		return array(
			'id'    => 'meta_description',
			'kind'  => 'length_band',
			'field' => 'meta_description',
			'bands' => array(
				array( 0, 0, 'missing' ),
				array( 1, self::OPTIMAL_MIN - 1, 'short' ),
				array( self::OPTIMAL_MIN, self::OPTIMAL_MAX, 'good' ),
				array( self::OPTIMAL_MAX + 1, self::MAX_LENGTH, 'a bit long' ),
				array( self::MAX_LENGTH + 1, null, 'long' ),
			),
		);
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';

		$html             = $this->get_rendered_page_html( $post_id );
		$rendered         = Digispot_Rendered_Meta::from_html( $html );
		$meta_description = $rendered['description'];
		$source           = 'rendered';
		$confidence       = 'high';

		if ( '' === $meta_description ) {
			$configured = $this->source( $post_id )->meta( '_digispot_meta_description' );
			$confidence = 'low';
			$source     = '' !== $html ? 'rendered-missing' : 'meta';

			// Do NOT synthesize from excerpt/content — that invents a false "present".
			if ( '' === trim( (string) $configured ) ) {
				return $this->finding( array(
					'severity'       => 'info',
					'score'          => 0,
					'impact'         => 'high',
					'confidence'     => $confidence,
					'message'        => __( 'Meta description is missing on the served page', 'digispot-ai' ),
					'recommendation' => __( 'Add a unique meta description (rough guide: 120–160 characters). Google may generate its own snippet.', 'digispot-ai' ),
					'evidence'       => array( 'length' => 0, 'source' => $source ),
				) );
			}

			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 50,
				'impact'         => 'high',
				'confidence'     => $confidence,
				'message'        => __( 'Description is configured in Digispot but could not be verified on the live page', 'digispot-ai' ),
				'recommendation' => __( 'Confirm the meta description appears in served HTML. Excerpt/content fallbacks are not counted as a present description.', 'digispot-ai' ),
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

		// Soft bands (~120–156 chars) follow common SERP truncation guidance.
		$optimal_min = self::OPTIMAL_MIN;
		$optimal_max = self::OPTIMAL_MAX;
		$max_length  = self::MAX_LENGTH;

		$score          = 100;
		$severity       = 'success';
		$message        = __( 'Meta description looks well optimized', 'digispot-ai' );
		$recommendation = '';

		if ( $desc_length < $optimal_min ) {
			$score          = 70;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: desc length */ __( 'Meta description is short (%s characters)', 'digispot-ai' ), $desc_length );
			$recommendation = sprintf( /* translators: 1: optimal min, 2: optimal max */ __( 'Consider around %1$s–%2$s characters to use more of the snippet space.', 'digispot-ai' ), $optimal_min, $optimal_max );
		} elseif ( $desc_length > $max_length ) {
			$score          = 60;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: desc length */ __( 'Meta description is long (%s characters)', 'digispot-ai' ), $desc_length );
			$recommendation = sprintf( /* translators: 1: optimal min, 2: optimal max */ __( 'Consider shortening toward %1$s–%2$s characters. Google may truncate longer snippets.', 'digispot-ai' ), $optimal_min, $optimal_max );
		} elseif ( $desc_length > $optimal_max ) {
			$score          = 90;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: desc length */ __( 'Meta description length is acceptable (%s characters)', 'digispot-ai' ), $desc_length );
			$recommendation = sprintf( /* translators: 1: optimal min, 2: optimal max */ __( 'Optional: keep around %1$s–%2$s characters.', 'digispot-ai' ), $optimal_min, $optimal_max );
		}

		$has_keyword = false;
		if ( ! empty( $focus_keyword ) ) {
			$has_keyword = $this->keyword_in_text( $focus_keyword, $meta_description );
			if ( ! $has_keyword ) {
				$recommendation = trim(
					$recommendation . ' ' . __( 'Consider including your focus keyword naturally in the description.', 'digispot-ai' )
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
			$recommendation = __( 'Optional: consider a clearer call-to-action phrase to encourage clicks.', 'digispot-ai' );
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
