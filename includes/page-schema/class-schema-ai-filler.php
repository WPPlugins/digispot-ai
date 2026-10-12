<?php
/**
 * AI field filler for page-level schema.
 *
 * The model never writes JSON-LD. It is asked only for the *values* a type's
 * field spec declares, and Digispot_Schema_Types builds the markup from those
 * values as it always has. That split is deliberate: shape, @type, @context and
 * sanitisation stay under our control, so a malformed or hallucinated response
 * can produce an incomplete schema but never an invalid or unexpected one.
 *
 * @package DigiSpot_AI
 * @subpackage Page_Schema
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Digispot_Schema_AI_Filler {

    /** Characters of page content handed to the model. */
    const CONTENT_LIMIT = 6000;

    /**
     * Ask the model for the field values of $type, for $post.
     *
     * @param WP_Post $post Source post.
     * @param string  $type schema.org @type from Digispot_Schema_Types::SUPPORTED.
     * @return array|WP_Error Filtered field values (possibly empty), or error.
     */
    public static function fill( $post, $type ) {
        require_once dirname( __FILE__ ) . '/class-schema-types.php';

        $spec = Digispot_Schema_Types::field_spec( $type );
        if ( ! $spec ) {
            return new WP_Error( 'unsupported_type', "AI fill does not support schema type: {$type}", array( 'status' => 400 ) );
        }

        if ( ! class_exists( 'Digispot_AI_Manager' ) ) {
            return new WP_Error( 'ai_unavailable', 'AI is not available on this site.', array( 'status' => 503 ) );
        }

        // Digispot_AI_Manager is a singleton with a private constructor.
        $manager = Digispot_AI_Manager::instance();

        // Answer "not configured" as 503 rather than letting it fall through as
        // a 500: it is an unconfigured service, not a server fault, and some
        // hosts (Hostinger) replace 500 bodies with an HTML error page, which
        // would hide this message from the editor entirely.
        if ( ! $manager->is_configured() ) {
            return new WP_Error(
                'ai_not_configured',
                'No AI provider is configured. Add a provider key (or connect Digispot) in Settings → AI Provider.',
                array( 'status' => 503 )
            );
        }
        $content = self::visible_text( $post );

        if ( 'FAQPage' === $type && ! self::has_qa_content( $content ) ) {
            return new WP_Error(
                'schema_missing_content',
                'FAQPage schema can only describe questions and answers that are already visible on the page. This page has no FAQ section. Add an FAQ accordion (or Gutenberg Q&A), then generate again — or choose Service for a homepage or services page.',
                array( 'status' => 400 )
            );
        }

        $result  = $manager->run(
            'page_schema_fields',
            array(
                'schema_type' => $type,
                'field_list'  => self::field_list( $spec ),
                'title'       => get_the_title( $post->ID ),
                'content'     => $content,
            ),
            array( 'max_tokens' => 1500, 'language_post_id' => (int) $post->ID )
        );

        if ( is_wp_error( $result ) ) {
            // Preserve any status the provider set; otherwise call it a
            // bad-gateway rather than a 500 for the reason above.
            $data = $result->get_error_data();
            if ( ! is_array( $data ) || empty( $data['status'] ) ) {
                $result->add_data( array( 'status' => 502 ), $result->get_error_code() );
            }
            return $result;
        }

        $decoded = self::decode( $result );
        if ( null === $decoded ) {
            return new WP_Error( 'ai_bad_json', 'The AI response was not valid JSON.', array( 'status' => 502 ) );
        }

        return Digispot_Schema_Types::filter_fields( $type, $decoded );
    }

    /**
     * Render the spec as the prompt's key list, marking which keys matter most.
     *
     * Built from the same spec the editor UI reads, so the prompt and the form
     * can never ask for different things.
     */
    private static function field_list( $spec ) {
        $lines = array();
        foreach ( $spec['required'] as $key ) {
            $hint    = isset( $spec['hints'][ $key ] ) ? $spec['hints'][ $key ] : '';
            $lines[] = "- {$key} (required): {$hint}";
        }
        foreach ( $spec['optional'] as $key ) {
            $hint    = isset( $spec['hints'][ $key ] ) ? $spec['hints'][ $key ] : '';
            $lines[] = "- {$key} (optional): {$hint}";
        }
        return implode( "\n", $lines );
    }

    /**
     * Visible copy the model may extract from.
     *
     * Elementor pages store almost nothing in post_content — the real headings
     * and body live in `_elementor_data`. Reading only post_content made every
     * AI schema fill look empty, including FAQPage on a generated Elementor page.
     */
    public static function visible_text( $post ) {
        $chunks = array();

        $content = $post->post_content;
        $content = strip_shortcodes( $content );
        $content = wp_strip_all_tags( $content );
        $content = trim( (string) preg_replace( '/\s+/u', ' ', $content ) );
        if ( '' !== $content ) {
            $chunks[] = $content;
        }

        $elementor = get_post_meta( $post->ID, '_elementor_data', true );
        if ( ! empty( $elementor ) ) {
            $decoded = is_string( $elementor ) ? json_decode( $elementor, true ) : $elementor;
            if ( is_array( $decoded ) ) {
                $from_builder = self::collect_prose( $decoded );
                if ( '' !== $from_builder ) {
                    $chunks[] = $from_builder;
                }
            }
        }

        $text = trim( implode( ' ', $chunks ) );
        if ( mb_strlen( $text ) > self::CONTENT_LIMIT ) {
            $text = mb_substr( $text, 0, self::CONTENT_LIMIT );
        }
        return $text;
    }

    /**
     * Walk Elementor (or any nested) settings and keep reader-facing strings.
     */
    private static function collect_prose( $value ) {
        $out = array();
        self::collect_prose_into( $value, $out );
        return trim( implode( ' ', $out ) );
    }

    private static function collect_prose_into( $value, array &$out ) {
        if ( is_string( $value ) ) {
            $text = trim( wp_strip_all_tags( $value ) );
            if ( mb_strlen( $text ) < 8 ) {
                return;
            }
            if ( filter_var( $text, FILTER_VALIDATE_URL ) ) {
                return;
            }
            if ( preg_match( '/^[#.]?[a-z0-9_-]+$/i', $text ) ) {
                return;
            }
            $out[] = $text;
            return;
        }

        if ( ! is_array( $value ) ) {
            return;
        }

        foreach ( $value as $key => $child ) {
            if ( is_string( $key ) && preg_match( '/(_id|_class|css|color|width|height|padding|margin|url|image|icon|animation|overlay|gap)$/i', $key ) ) {
                continue;
            }
            self::collect_prose_into( $child, $out );
        }
    }

    /**
     * Cheap check that the page actually contains Q&A-shaped copy.
     */
    private static function has_qa_content( $text ) {
        $text = (string) $text;
        if ( '' === $text ) {
            return false;
        }
        if ( preg_match( '/\bfaq\b|frequently asked|q&a|\?/i', $text ) ) {
            return true;
        }
        return false;
    }

    /**
     * Decode the model's reply into an array.
     *
     * Models wrap JSON in prose or ```json fences often enough that a strict
     * decode alone would fail usable responses, so fall back to the outermost
     * brace-delimited span before giving up.
     *
     * @return array|null
     */
    private static function decode( $raw ) {
        $raw = trim( (string) $raw );

        $decoded = json_decode( $raw, true );
        if ( is_array( $decoded ) ) {
            return $decoded;
        }

        $start = strpos( $raw, '{' );
        $end   = strrpos( $raw, '}' );
        if ( false === $start || false === $end || $end <= $start ) {
            return null;
        }

        $decoded = json_decode( substr( $raw, $start, $end - $start + 1 ), true );
        return is_array( $decoded ) ? $decoded : null;
    }
}
