<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Response Time Checker (1.0.1, Performance pack)
 *
 * TTFB from the same fetch that already produced the cached rendered HTML
 * (Digispot_Audit_Source::fetch_metrics()) -- no extra request. Self-fetch
 * from the server itself, so confidence is medium, not high. Never live.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Response_Time extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'response_time';
		$this->name     = __( 'Response Time', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 2;
	}

	public function pack() {
		return 'performance';
	}

	public function cost() {
		return 'network';
	}

	/** Never live -- a preview has no independent fetch to time. */
	public function supports_preview() {
		return false;
	}

	public function check( $post_id ) {
		$metrics = $this->source( $post_id )->fetch_metrics();
		$elapsed = is_array( $metrics ) ? ( $metrics['elapsed_ms'] ?? null ) : null;

		if ( null === $elapsed ) {
			return $this->finding( array(
				'severity'           => 'info',
				'score'              => 100,
				'exclude_from_score' => true,
				'confidence'         => 'medium',
				'message'            => __( 'No timing available for this page yet', 'digispot-ai' ),
			) );
		}

		if ( $elapsed > 1500 ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 40,
				'confidence'     => 'medium',
				'message'        => sprintf( /* translators: %s: elapsed */ __( 'This page took %sms to respond', 'digispot-ai' ), $elapsed ),
				'recommendation' => __( 'Investigate slow server response (caching, database queries, hosting) -- over 1.5s hurts both users and crawl efficiency.', 'digispot-ai' ),
				'evidence'       => array( 'elapsed_ms' => $elapsed ),
			) );
		}

		if ( $elapsed > 600 ) {
			return $this->finding( array(
				'severity'   => 'info',
				'score'      => 70,
				'confidence' => 'medium',
				'message'    => sprintf( /* translators: %s: elapsed */ __( 'This page took %sms to respond', 'digispot-ai' ), $elapsed ),
				'evidence'   => array( 'elapsed_ms' => $elapsed ),
			) );
		}

		return $this->finding( array(
			'severity'   => 'success',
			'score'      => 100,
			'confidence' => 'medium',
			'message'    => sprintf( /* translators: %s: elapsed */ __( 'Fast server response (%sms)', 'digispot-ai' ), $elapsed ),
			'evidence'   => array( 'elapsed_ms' => $elapsed ),
		) );
	}
}
