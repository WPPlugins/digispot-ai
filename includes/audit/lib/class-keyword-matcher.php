<?php
/**
 * Keyword matcher.
 *
 * One place for all keyword logic so every checker matches identically:
 * word-boundary (not substring), light inflection tolerance (plural/-ing/-ed),
 * hyphen-aware slug matching, and locale-tolerant word counting (CJK doesn't
 * collapse to 0). NOT a full stemmer/NLP — deliberately small and predictable.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Keyword_Matcher {

    /** Word-boundary, inflection-tolerant presence test. */
    public static function present( string $keyword, string $text ): bool {
        return self::count( $keyword, $text ) > 0;
    }

    /** Count keyword occurrences (boundary + simple inflection on last word). */
    public static function count( string $keyword, string $text ): int {
        $keyword = trim( mb_strtolower( self::plain( $keyword ) ) );
        $text    = mb_strtolower( self::plain( $text ) );
        if ( '' === $keyword || '' === $text ) {
            return 0;
        }

        // Normalize typographic apostrophes and quotes (e.g. wptexturize converts ' to ’).
        $keyword = str_replace( array( '’', '‘', '`', '´' ), "'", $keyword );
        $text    = str_replace( array( '’', '‘', '`', '´' ), "'", $text );

        // Non-Latin scripts (CJK, Arabic): \b is meaningless — plain substring count.
        if ( self::is_non_latin( $keyword ) ) {
            return mb_substr_count( $text, $keyword );
        }

        $words = preg_split( '/\s+/', $keyword );
        $last  = array_pop( $words );
        $pattern = '';
        foreach ( $words as $w ) {
            $pattern .= preg_quote( $w, '/' ) . '(?:\s+(?:in|at|for|the|of|and|near|to|a|an)\s+|\s+)';
        }
        $pattern .= self::stem_pattern( $last );

        // (*UTF8)(*UCP) makes \b Unicode-aware (accented Latin etc.). On invalid
        // UTF-8 or pattern failure preg_match_all returns false → treat as 0
        // rather than letting (int)false silently mask a different failure.
        $count = preg_match_all( '/(*UTF8)(*UCP)\b' . $pattern . '\b/i', $text );
        return false === $count ? 0 : (int) $count;
    }

    /** Match a keyword against a URL slug (hyphen/underscore aware). */
    public static function in_slug( string $keyword, string $slug ): bool {
        $kw   = preg_replace( '/\s+/', '-', trim( mb_strtolower( $keyword ) ) );
        $slug = mb_strtolower( $slug );
        if ( '' === $kw ) {
            return false;
        }
        return false !== strpos( $slug, $kw )
            || false !== strpos( str_replace( '-', '', $slug ), str_replace( '-', '', $kw ) );
    }

    /** Density percentage (occurrences / total words). */
    public static function density( string $keyword, string $text ): float {
        $total = self::word_count( $text );
        if ( 0 === $total ) {
            return 0.0;
        }
        return round( self::count( $keyword, $text ) / $total * 100, 2 );
    }

    /** Word count that doesn't collapse to 0 on CJK. */
    public static function word_count( string $text ): int {
        $text = trim( $text );
        if ( '' === $text ) {
            return 0;
        }
        // CJK: count characters (no inter-word spaces).
        if ( preg_match( '/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}]/u', $text ) ) {
            return (int) mb_strlen( preg_replace( '/\s+/u', '', $text ) );
        }
        $parts = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
        return is_array( $parts ) ? count( $parts ) : 0;
    }

    /**
     * Text as a reader sees it. Rendered HTML keeps entities after tags are
     * stripped (wptexturize prints ' as &#8217;, & as &amp;), and esc_attr'd
     * values hold &#039;; a keyword typed with a plain apostrophe must still match.
     */
    private static function plain( string $s ): string {
        if ( false !== strpos( $s, '&' ) ) {
            $s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        }
        return str_replace( "\xC2\xA0", ' ', $s );
    }

    /** Tiny inflection tolerance on the final word (NOT a real stemmer). */
    private static function stem_pattern( string $word ): string {
        return '(?:' . preg_quote( $word, '/' ) . ")(?:s|es|ing|ed|'s)?";
    }

    private static function is_non_latin( string $s ): bool {
        return (bool) preg_match( '/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}\x{0600}-\x{06ff}\x{0400}-\x{04ff}]/u', $s );
    }
}
