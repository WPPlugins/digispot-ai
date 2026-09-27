<?php
/**
 * JSON-LD extractor.
 *
 * Parses ALL <script type="application/ld+json"> blocks from rendered HTML into
 * a flat list of schema nodes (flattening @graph and top-level arrays). This is
 * how the audit sees schema emitted by ANY plugin (Yoast, RankMath, WooCommerce,
 * Schema Pro), not just Digispot's own meta.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_JsonLd_Extractor {

    /**
     * @param string $html Rendered page HTML.
     * @return array<int,array> Decoded JSON-LD nodes (graph-flattened).
     */
    public static function from_html( string $html ): array {
        $nodes = array();
        if ( '' === $html ) {
            return $nodes;
        }

        if ( ! preg_match_all(
            '/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is',
            $html,
            $m
        ) ) {
            return $nodes;
        }

        foreach ( $m[1] as $json ) {
            // Strip CDATA / HTML-comment wrappers some plugins add around JSON-LD,
            // which would otherwise make json_decode fail and drop the block.
            // Handles <!-- -->, /*<![CDATA[*/ ... /*]]>*/, and //<![CDATA[ ... //]]>.
            $json = trim( $json );
            $json = preg_replace( '#<!--(.*?)-->#s', '$1', $json );
            $json = str_replace(
                array( '/*<![CDATA[*/', '/*]]>*/', '//<![CDATA[', '//]]>', '<![CDATA[', ']]>' ),
                '',
                $json
            );
            $json = trim( (string) $json );

            $decoded = json_decode( $json, true );
            if ( null === $decoded || ! is_array( $decoded ) ) {
                continue; // Skip malformed block, keep going.
            }

            if ( isset( $decoded['@graph'] ) && is_array( $decoded['@graph'] ) ) {
                foreach ( $decoded['@graph'] as $node ) {
                    if ( is_array( $node ) ) {
                        $nodes[] = $node;
                    }
                }
            } elseif ( self::is_list( $decoded ) ) {
                foreach ( $decoded as $node ) {
                    if ( is_array( $node ) ) {
                        $nodes[] = $node;
                    }
                }
            } else {
                $nodes[] = $decoded;
            }
        }

        return $nodes;
    }

    /**
     * Distinct @type values across nodes (handles string or array @type).
     *
     * @param array $nodes
     * @return string[]
     */
    public static function types( array $nodes ): array {
        $types = array();
        foreach ( $nodes as $node ) {
            if ( empty( $node['@type'] ) ) {
                continue;
            }
            foreach ( (array) $node['@type'] as $t ) {
                if ( is_string( $t ) ) {
                    $types[] = $t;
                }
            }
        }
        return array_values( array_unique( $types ) );
    }

    private static function is_list( array $arr ): bool {
        return array_keys( $arr ) === range( 0, count( $arr ) - 1 );
    }
}
