<?php
/**
 * Image parser.
 *
 * Turns rendered HTML into a normalized image list, resolving REAL image URLs
 * from lazy-load attributes (data-src/data-srcset/data-large_image) that
 * caching/optimization plugins (WP Rocket, Smush, Autoptimize, WooCommerce
 * gallery) substitute for the visible src. Single responsibility so lazy-load
 * and <picture> handling can improve in one place.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Image_Parser {

    /**
     * @param string $html Rendered HTML (ideally main region).
     * @return array<int,array{src:string,alt:string,has_dimensions:bool,loading:string,is_lazy:bool,formats:string[]}>
     */
    public static function from_html( string $html ): array {
        $images = array();
        if ( '' === $html ) {
            return $images;
        }
        if ( ! preg_match_all( '/<img\b[^>]*>/i', $html, $m ) ) {
            return $images;
        }

        foreach ( $m[0] as $tag ) {
            $src = self::real_src( $tag );
            $images[] = array(
                'src'            => $src,
                'alt'            => self::attr( $tag, 'alt' ),
                'has_dimensions' => self::has_dimensions( $tag ),
                'loading'        => self::attr( $tag, 'loading' ),
                'is_lazy'        => self::is_lazy( $tag ),
                'formats'        => self::formats_for( $src ),
            );
        }

        return $images;
    }

    /** Count CSS background-image declarations (decorative; informational only). */
    public static function background_count( string $html ): int {
        if ( '' === $html ) {
            return 0;
        }
        return (int) preg_match_all( '/background(?:-image)?\s*:\s*url\(/i', $html, $bm );
    }

    /** Resolve the real URL, preferring lazy-load data attributes over placeholders. */
    private static function real_src( string $tag ): string {
        foreach ( array( 'data-src', 'data-lazy-src', 'data-original', 'data-large_image' ) as $attr ) {
            $v = self::attr( $tag, $attr );
            if ( '' !== $v && ! self::is_placeholder( $v ) ) {
                return $v;
            }
        }
        $src = self::attr( $tag, 'src' );
        if ( self::is_placeholder( $src ) ) {
            $set = self::attr( $tag, 'data-srcset' );
            if ( '' === $set ) {
                $set = self::attr( $tag, 'srcset' );
            }
            if ( '' !== $set && preg_match( '/([^\s,]+)/', $set, $mm ) ) {
                return $mm[1];
            }
        }
        return $src;
    }

    private static function is_placeholder( string $url ): bool {
        return '' === $url
            || 0 === strpos( $url, 'data:image' )
            || (bool) preg_match( '/(blank|placeholder|lazy|1x1|spacer)\.(gif|png|svg)/i', $url );
    }

    private static function is_lazy( string $tag ): bool {
        return 'lazy' === self::attr( $tag, 'loading' )
            || (bool) preg_match( '/data-(src|lazy|original|large_image)/i', $tag );
    }

    private static function has_dimensions( string $tag ): bool {
        if ( '' !== self::attr( $tag, 'width' ) && '' !== self::attr( $tag, 'height' ) ) {
            return true;
        }
        // CSS sizing (common in builders) also prevents layout shift.
        return (bool) preg_match( '/style=["\'][^"\']*(?:width|aspect-ratio)\s*:/i', $tag );
    }

    private static function formats_for( string $src ): array {
        $path = wp_parse_url( $src, PHP_URL_PATH );
        $ext  = $path ? strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) : '';
        return $ext ? array( $ext ) : array();
    }

    private static function attr( string $tag, string $name ): string {
        // Backreference the opening quote so values containing the OTHER quote
        // type (alt="it's", alt='a "b"') aren't truncated.
        return preg_match( '/\b' . preg_quote( $name, '/' ) . '=(["\'])(.*?)\1/i', $tag, $mm )
            ? trim( $mm[2] )
            : '';
    }
}
