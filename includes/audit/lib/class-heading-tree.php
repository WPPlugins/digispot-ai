<?php
/**
 * Heading tree.
 *
 * Extracts headings IN DOCUMENT ORDER and analyzes true hierarchy — detecting
 * skipped levels (H2→H4), missing/multiple H1, and empty headings. The base
 * get_headings() buckets by level and loses order, so it can't do this.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Heading_Tree {

    /**
     * Headings in document order.
     *
     * @param string $html
     * @return array<int,array{level:int,text:string}>
     */
    public static function from_html( string $html ): array {
        $headings = array();
        if ( '' === $html ) {
            return $headings;
        }
        if ( preg_match_all( '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $html, $m, PREG_SET_ORDER ) ) {
            foreach ( $m as $set ) {
                $headings[] = array(
                    'level' => (int) $set[1],
                    'text'  => trim( wp_strip_all_tags( $set[2] ) ),
                );
            }
        }
        return $headings;
    }

    /**
     * Analyze hierarchy.
     *
     * @param array $headings Ordered headings from from_html().
     * @return array{h1_count:int, skipped:array, empties:int, order_ok:bool, total:int}
     */
    public static function analyze( array $headings ): array {
        $h1      = 0;
        $empties = 0;
        $skipped = array();
        $prev    = 0;

        foreach ( $headings as $i => $h ) {
            if ( 1 === $h['level'] ) {
                $h1++;
            }
            if ( '' === $h['text'] ) {
                $empties++;
            }
            if ( $prev > 0 && $h['level'] > $prev + 1 ) {
                $skipped[] = array(
                    'at'   => $i,
                    'from' => $prev,
                    'to'   => $h['level'],
                    'text' => $h['text'],
                );
            }
            $prev = $h['level'];
        }

        return array(
            'h1_count' => $h1,
            'skipped'  => $skipped,
            'empties'  => $empties,
            'order_ok' => empty( $skipped ),
            'total'    => count( $headings ),
        );
    }
}
