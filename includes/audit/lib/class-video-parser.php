<?php
/**
 * Video parser.
 *
 * Detects videos in rendered HTML: native <video>, provider iframes, and
 * consent/lazy facades (thumbnail divs that replace the iframe). Provider list
 * is declarative so new platforms are a one-line add.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Video_Parser {

    /** Provider host fragments → label. Extend over time. */
    private static function providers(): array {
        return array(
            'youtube'                    => 'YouTube',
            'youtu.be'                   => 'YouTube',
            'youtube-nocookie'           => 'YouTube',
            'vimeo'                      => 'Vimeo',
            'dailymotion'                => 'Dailymotion',
            'wistia'                     => 'Wistia',
            'loom'                       => 'Loom',
            'twitch'                     => 'Twitch',
            'tiktok'                     => 'TikTok',
            'facebook.com/plugins/video' => 'Facebook',
        );
    }

    /**
     * @param string $html
     * @return array<int,array{type:string,provider:string,src:string}>
     */
    public static function from_html( string $html ): array {
        $videos = array();
        if ( '' === $html ) {
            return $videos;
        }

        // Native <video> (with or without attributes).
        if ( preg_match_all( '/<video\b[^>]*>/i', $html, $vm ) ) {
            foreach ( $vm[0] as $tag ) {
                $videos[] = array(
                    'type'     => 'native',
                    'provider' => 'self-hosted',
                    'src'      => self::attr( $tag, 'src' ),
                );
            }
        }

        // Provider iframes — match against the src host, not the whole tag.
        if ( preg_match_all( '/<iframe\b[^>]*src=(["\'])(.*?)\1[^>]*>/i', $html, $im, PREG_SET_ORDER ) ) {
            foreach ( $im as $set ) {
                $provider = self::match_provider_url( $set[2] );
                if ( '' !== $provider ) {
                    $videos[] = array( 'type' => 'embed', 'provider' => $provider, 'src' => $set[2] );
                }
            }
        }

        // Consent / lazy facades: divs/figures whose data-* URL points at a
        // known provider. Match the provider against the URL value ONLY — not the
        // whole tag — so a thumbnail named "youtube-tips.jpg" isn't a false video.
        if ( preg_match_all( '/<(?:div|figure)\b[^>]*>/i', $html, $fm ) ) {
            foreach ( $fm[0] as $tag ) {
                $url = '';
                foreach ( array( 'data-src', 'data-url', 'data-video-url', 'data-embed' ) as $a ) {
                    $v = self::attr( $tag, $a );
                    if ( '' !== $v ) {
                        $url = $v;
                        break;
                    }
                }
                // Require an absolute provider URL (with host) — a relative path
                // like "/my-youtube-tips.jpg" is a thumbnail, not a video facade.
                if ( '' === $url || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
                    continue;
                }
                $provider = self::match_provider_url( $url );
                if ( '' !== $provider ) {
                    $videos[] = array( 'type' => 'facade', 'provider' => $provider, 'src' => $url );
                }
            }
        }

        return $videos;
    }

    /** Match a provider against a URL's host (boundary-aware, avoids 'loom' in 'bloomberg'). */
    private static function match_provider_url( string $url ): string {
        $host = wp_parse_url( $url, PHP_URL_HOST );
        if ( ! $host ) {
            // Not a URL (e.g. a bare video id) — fall back to host-fragment match.
            return self::match_provider( $url );
        }
        $host = strtolower( $host );
        foreach ( self::providers() as $needle => $label ) {
            // Match the needle as a host segment or the path-qualified facebook case.
            if ( false !== strpos( $needle, '/' ) ) {
                if ( false !== stripos( $url, $needle ) ) {
                    return $label;
                }
            } elseif ( preg_match( '/(^|\.)' . preg_quote( $needle, '/' ) . '(\.|$)/', $host ) ) {
                return $label;
            }
        }
        return '';
    }

    private static function match_provider( string $s ): string {
        foreach ( self::providers() as $needle => $label ) {
            if ( false !== stripos( $s, $needle ) ) {
                return $label;
            }
        }
        return '';
    }

    private static function attr( string $tag, string $name ): string {
        return preg_match( '/\b' . preg_quote( $name, '/' ) . '=(["\'])(.*?)\1/i', $tag, $mm )
            ? trim( $mm[2] )
            : '';
    }
}
