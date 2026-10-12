<?php
/**
 * Link parser.
 *
 * Classifies <a> links from rendered HTML: internal/external/mail/tel/anchor/js,
 * with rel attributes (nofollow/ugc/sponsored) and target. Fixes the old
 * checkers that counted mailto/tel/#anchor as internal and only knew 'nofollow'.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Link_Parser {

    /**
     * @param string $html
     * @param string $site_url
     * @return array<int,array{href:string,kind:string,rel:string[],target:string,nofollow:bool,sponsored:bool,ugc:bool,auto:bool}>
     */
    public static function from_html( string $html, string $site_url ): array {
        $links = array();
        if ( '' === $html ) {
            return $links;
        }
        if ( ! preg_match_all( '/<a\b[^>]*href=["\'](.*?)["\'][^>]*>/i', $html, $m, PREG_SET_ORDER ) ) {
            return $links;
        }
        $host = wp_parse_url( $site_url, PHP_URL_HOST );

        foreach ( $m as $set ) {
            $tag  = $set[0];
            $href = trim( $set[1] );
            $rel  = self::rel( $tag );
            $links[] = array(
                'href'      => $href,
                'kind'      => self::classify( $href, $host ),
                'rel'       => $rel,
                'target'    => self::attr( $tag, 'target' ),
                'nofollow'  => in_array( 'nofollow', $rel, true ),
                'sponsored' => in_array( 'sponsored', $rel, true ),
                'ugc'       => in_array( 'ugc', $rel, true ),
                // Added on display by an auto-link rule, not written in the content.
                'auto'      => 'auto' === self::attr( $tag, 'data-digispot-link' ),
            );
        }
        return $links;
    }

    /** Content links to a domain: internal vs external (anchors/mail/tel excluded). */
    public static function internal( array $links ): array {
        return array_values( array_filter( $links, static function ( $l ) {
            return 'internal' === $l['kind'];
        } ) );
    }

    public static function external( array $links ): array {
        return array_values( array_filter( $links, static function ( $l ) {
            return 'external' === $l['kind'];
        } ) );
    }

    /** External link passes equity unless nofollow/sponsored/ugc. */
    public static function is_followed( array $link ): bool {
        return ! ( $link['nofollow'] || $link['sponsored'] || $link['ugc'] );
    }

    private static function classify( string $href, ?string $host ): string {
        if ( '' === $href || '#' === $href[0] ) {
            return 'anchor';
        }
        if ( 0 === stripos( $href, 'mailto:' ) ) {
            return 'mail';
        }
        if ( 0 === stripos( $href, 'tel:' ) ) {
            return 'tel';
        }
        if ( 0 === stripos( $href, 'javascript:' ) ) {
            return 'js';
        }
        if ( 0 === strpos( $href, '//' ) ) {
            // Compare the actual host, not a prefix — '//example.com.evil.com'
            // must NOT count as internal for host 'example.com'.
            $h = wp_parse_url( 'http:' . $href, PHP_URL_HOST );
            if ( ! $h ) {
                return 'other';
            }
            return ( $host && 0 === strcasecmp( self::strip_www( $h ), self::strip_www( $host ) ) )
                ? 'internal'
                : 'external';
        }
        if ( 0 === strpos( $href, '/' ) ) {
            return 'internal';
        }
        $h = wp_parse_url( $href, PHP_URL_HOST );
        if ( ! $h ) {
            return 'other';
        }
        return ( $host && 0 === strcasecmp( self::strip_www( $h ), self::strip_www( $host ) ) )
            ? 'internal'
            : 'external';
    }

    private static function rel( string $tag ): array {
        if ( ! preg_match( '/\brel=(["\'])(.*?)\1/i', $tag, $mm ) ) {
            return array();
        }
        return array_values( array_filter( preg_split( '/\s+/', strtolower( trim( $mm[2] ) ) ) ) );
    }

    private static function attr( string $tag, string $name ): string {
        // Backreference opening quote to avoid truncation on mixed quotes.
        return preg_match( '/\b' . preg_quote( $name, '/' ) . '=(["\'])(.*?)\1/i', $tag, $mm )
            ? trim( $mm[2] )
            : '';
    }

    private static function strip_www( string $host ): string {
        return preg_replace( '/^www\./i', '', $host );
    }
}
