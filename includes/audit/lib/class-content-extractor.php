<?php
/**
 * Content extractor.
 *
 * Supplemental text from structured sources the post body misses — WooCommerce
 * short description (post_excerpt) and ACF text fields. Every access is guarded
 * by plugin/post-type checks so it's a no-op when those plugins are absent.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Content_Extractor {

    /**
     * Supplemental plain text (already tag-stripped) for a post.
     *
     * @param int $post_id
     * @return string
     */
    public static function supplemental_text( int $post_id ): string {
        $parts = array();

        // WooCommerce short description lives in post_excerpt for products.
        $post = get_post( $post_id );
        if ( $post && 'product' === $post->post_type && '' !== $post->post_excerpt ) {
            $parts[] = wp_strip_all_tags( $post->post_excerpt );
        }

        // ACF text/textarea/wysiwyg (and nested flexible/repeater) field values.
        // Guarded: a corrupt ACF field group must not kill the whole audit.
        if ( function_exists( 'get_field_objects' ) ) {
            try {
                $fields = get_field_objects( $post_id );
                if ( is_array( $fields ) ) {
                    $parts[] = self::text_from_fields( $fields );
                }
            } catch ( \Throwable $e ) {
                // Swallow — supplemental text is best-effort.
            }
        }

        $text = implode( ' ', array_filter( $parts ) );
        return (string) trim( (string) preg_replace( '/\s+/', ' ', $text ) );
    }

    /**
     * Pull text-bearing ACF values (shallow recursion for flexible/repeater).
     * Public: shared by supplemental_text() (full audit) and the live-score
     * preview endpoint (DOM-read ACF fields, same shape as get_field_objects()).
     */
    public static function text_from_fields( array $fields ): string {
        $text = array();
        foreach ( $fields as $f ) {
            if ( ! is_array( $f ) ) {
                continue;
            }
            $type  = $f['type'] ?? '';
            $value = $f['value'] ?? null;

            if ( in_array( $type, array( 'text', 'textarea', 'wysiwyg' ), true ) && is_string( $value ) ) {
                $text[] = wp_strip_all_tags( $value );
            } elseif ( is_array( $value ) ) {
                array_walk_recursive(
                    $value,
                    static function ( $v ) use ( &$text ) {
                        if ( is_string( $v ) && strlen( $v ) > 2 && ! preg_match( '#^https?://#', $v ) ) {
                            $text[] = wp_strip_all_tags( $v );
                        }
                    }
                );
            }
        }
        return implode( ' ', $text );
    }
}
