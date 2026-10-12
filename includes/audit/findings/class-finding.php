<?php
/**
 * Standardized audit Finding.
 *
 * One result contract for every checker/insight. Serializes to the SAME array
 * shape the analyzer + UI already consume (via build_result), with standardized
 * extras (impact, evidence, fix, docs_url) folded into the `data` blob — so
 * there is no DB change and existing checkers keep working.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Finding {

    /** @var array */
    private $fields;

    private function __construct( array $fields ) {
        $this->fields = $fields;
    }

    /**
     * @param array $args {
     *   Required: checker, name, category, severity, score, message.
     *   Optional: recommendation='', confidence='high', impact='medium',
     *             evidence=[], fix=null, docs_url='',
     *             exclude_from_score=false (1.0.1 -- a tip/nudge row that
     *             must not move any average; see to_result()).
     * }
     */
    public static function make( array $args ): Digispot_Finding {
        $defaults = array(
            // Required keys defaulted defensively so a checker omitting one
            // degrades gracefully (no "undefined index" notices) rather than
            // corrupting the result contract.
            'checker'        => 'unknown',
            'name'           => 'Unknown Check',
            'category'       => 'technical',
            'severity'       => 'info',
            'score'          => 0,
            'message'        => '',
            // Optional.
            'recommendation'     => '',
            'confidence'         => 'high',
            'impact'             => 'medium',
            'evidence'           => array(),
            'fix'                => null,
            'docs_url'           => '',
            'exclude_from_score' => false,
            // 1.0.1: this checker doesn't apply to this page (module off, no
            // keyword set, front page, …). SPA collapses these into one line.
            'skipped'            => false,
        );
        return new self( array_merge( $defaults, $args ) );
    }

    /**
     * Serialize to the canonical result array (matches build_result()).
     *
     * @return array
     */
    public function to_result(): array {
        $existing_data = isset( $this->fields['data'] ) && is_array( $this->fields['data'] )
            ? $this->fields['data']
            : array();

        return array(
            'checker_id'         => $this->fields['checker'],
            'checker_name'       => $this->fields['name'],
            'category'           => $this->fields['category'],
            'score'              => max( 0, min( 100, (int) $this->fields['score'] ) ),
            'severity'           => $this->fields['severity'],
            'message'            => $this->fields['message'],
            'recommendation'     => $this->fields['recommendation'],
            'confidence'         => $this->fields['confidence'],
            // Top-level (not nested under data) -- Digispot_Audit_Scoring::weighted()
            // and calculate_weighted_score() both read $result['exclude_from_score']
            // directly (the same contract Digispot_Checker_Core_Web_Vitals already
            // relies on), so a tip/nudge finding never drags a pack or category
            // average up or down. persist() separately copies this onto the
            // stored issue's `data` blob for preview()'s merge to read back.
            'exclude_from_score' => (bool) $this->fields['exclude_from_score'],
            'data'               => array_merge(
                $existing_data,
                array(
                    'impact'   => $this->fields['impact'],
                    'evidence' => $this->fields['evidence'],
                    'fix'      => $this->fields['fix'],
                    'docs_url' => $this->fields['docs_url'],
                ),
                $this->fields['skipped'] ? array( 'skipped' => true ) : array()
            ),
        );
    }
}
