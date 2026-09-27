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
     *             evidence=[], fix=null, docs_url=''.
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
            'recommendation' => '',
            'confidence'     => 'high',
            'impact'         => 'medium',
            'evidence'       => array(),
            'fix'            => null,
            'docs_url'       => '',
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
            'checker_id'     => $this->fields['checker'],
            'checker_name'   => $this->fields['name'],
            'category'       => $this->fields['category'],
            'score'          => max( 0, min( 100, (int) $this->fields['score'] ) ),
            'severity'       => $this->fields['severity'],
            'message'        => $this->fields['message'],
            'recommendation' => $this->fields['recommendation'],
            'confidence'     => $this->fields['confidence'],
            'data'           => array_merge(
                $existing_data,
                array(
                    'impact'   => $this->fields['impact'],
                    'evidence' => $this->fields['evidence'],
                    'fix'      => $this->fields['fix'],
                    'docs_url' => $this->fields['docs_url'],
                )
            ),
        );
    }
}
