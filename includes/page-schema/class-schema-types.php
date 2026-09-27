<?php
/**
 * Schema type generators.
 *
 * A library of schema.org type builders beyond the core Article/WebPage/Product
 * set, so the page-schema system can emit FAQ, HowTo, Recipe, Event, Course,
 * and Service markup. Each builder takes a WP_Post and returns a JSON-LD array,
 * deriving sensible defaults from the post and allowing overrides via a
 * `_digispot_schema_fields` post-meta blob (so editors can fill type-specific
 * fields like cook time, event dates, FAQ Q&A, etc.).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Schema_Types {

    /** Types this library can build (in addition to Article/WebPage/Product). */
    const SUPPORTED = array( 'FAQPage', 'HowTo', 'Recipe', 'Event', 'Course', 'Service' );

    /**
     * Field specs per type: what an editor (or the AI filler) must supply for
     * the built markup to be valid, and what merely enriches it.
     *
     * `required` fields gate validity — a FAQPage with no questions produces
     * `mainEntity: []`, which Google rejects, so we must never ship it.
     * `hints` are shown in the editor and reused verbatim in the AI prompt, so
     * what an editor is told to supply and what the model is asked for can
     * never drift apart.
     *
     * @return array<string, array{required:string[], optional:string[], hints:array<string,string>}>
     */
    public static function field_spec( $type ) {
        $specs = array(
            'FAQPage' => array(
                'required' => array( 'questions' ),
                'optional' => array(),
                'hints'    => array(
                    'questions' => 'Array of {question, answer} objects. Only questions actually answered in the page content. Do not invent FAQs.',
                ),
            ),
            'HowTo' => array(
                'required' => array( 'steps' ),
                'optional' => array( 'totalTime', 'description' ),
                'hints'    => array(
                    'steps'       => 'Ordered array of {name, text} objects, one per step described on the page.',
                    'totalTime'   => 'ISO 8601 duration, e.g. PT30M. Only if the page states a time.',
                    'description' => 'One-sentence summary of what the reader will accomplish.',
                ),
            ),
            'Recipe' => array(
                'required' => array( 'ingredients', 'instructions' ),
                'optional' => array( 'prepTime', 'cookTime', 'totalTime', 'recipeYield', 'recipeCategory', 'recipeCuisine', 'description' ),
                'hints'    => array(
                    'ingredients'  => 'Array of ingredient strings exactly as listed on the page.',
                    'instructions' => 'Ordered array of instruction step strings.',
                    'prepTime'     => 'ISO 8601 duration, e.g. PT15M.',
                    'cookTime'     => 'ISO 8601 duration, e.g. PT1H.',
                    'totalTime'    => 'ISO 8601 duration.',
                    'recipeYield'  => 'Servings or quantity, e.g. "4 servings".',
                    'recipeCategory' => 'e.g. Dessert, Main course.',
                    'recipeCuisine'  => 'e.g. Italian, South Indian.',
                    'description'    => 'One-sentence summary of the dish.',
                ),
            ),
            'Event' => array(
                'required' => array( 'startDate' ),
                'optional' => array( 'endDate', 'eventStatus', 'eventAttendanceMode', 'location_name', 'location_address', 'description' ),
                'hints'    => array(
                    'startDate'           => 'ISO 8601 date-time, e.g. 2026-03-14T19:00:00+05:30. Only if the page states a date.',
                    'endDate'             => 'ISO 8601 date-time.',
                    'eventStatus'         => 'One of: EventScheduled, EventCancelled, EventPostponed, EventRescheduled.',
                    'eventAttendanceMode' => 'One of: OfflineEventAttendanceMode, OnlineEventAttendanceMode, MixedEventAttendanceMode.',
                    'location_name'       => 'Venue name as written on the page.',
                    'location_address'    => 'Full venue address as written on the page.',
                    'description'         => 'One-sentence summary of the event.',
                ),
            ),
            'Course' => array(
                'required' => array( 'description' ),
                'optional' => array( 'provider' ),
                'hints'    => array(
                    'description' => 'What the course teaches, in one or two sentences.',
                    'provider'    => 'Organization offering the course, if named on the page.',
                ),
            ),
            'Service' => array(
                'required' => array( 'description' ),
                'optional' => array( 'serviceType', 'areaServed', 'provider' ),
                'hints'    => array(
                    'description' => 'What the service is, in one or two sentences.',
                    'serviceType' => 'The specific service offered, e.g. "Dental Implants".',
                    'areaServed'  => 'Geographic area served, if stated on the page.',
                    'provider'    => 'Business providing the service, if named on the page.',
                ),
            ),
        );

        return isset( $specs[ $type ] ) ? $specs[ $type ] : null;
    }

    /**
     * Check a built schema for the emptiness that makes it invalid.
     *
     * Builders always return a well-formed array, so shape is never the problem;
     * what breaks Rich Results is a required collection coming back empty
     * (`mainEntity: []`, `step: []`) because nothing filled the fields. Callers
     * use this to refuse the save rather than publish markup Google will reject.
     *
     * @param array $schema Built JSON-LD array.
     * @return string[] Human-readable problems; empty means valid.
     */
    public static function validate( $schema ) {
        $problems = array();
        if ( ! is_array( $schema ) || empty( $schema['@type'] ) ) {
            return array( 'Schema is missing an @type.' );
        }

        switch ( $schema['@type'] ) {
            case 'FAQPage':
                if ( empty( $schema['mainEntity'] ) ) {
                    $problems[] = 'FAQPage has no questions. Add a visible FAQ section on the page (questions and answers a reader can see), then generate again. FAQPage cannot be invented from a homepage with no Q&A — use Service instead.';
                }
                break;
            case 'HowTo':
                if ( empty( $schema['step'] ) ) {
                    $problems[] = 'HowTo has no steps. Add at least one step described on the page.';
                }
                break;
            case 'Recipe':
                if ( empty( $schema['recipeIngredient'] ) ) {
                    $problems[] = 'Recipe has no ingredients.';
                }
                if ( empty( $schema['recipeInstructions'] ) ) {
                    $problems[] = 'Recipe has no instructions.';
                }
                break;
            case 'Event':
                if ( empty( $schema['startDate'] ) ) {
                    $problems[] = 'Event has no startDate.';
                }
                break;
        }

        return $problems;
    }

    /**
     * Narrow a raw field blob to the keys the given type actually understands.
     *
     * The AI filler is prompted for a type's spec, but a model can still return
     * extra keys; passing those straight into a builder would let unvetted data
     * reach post meta. Anything outside the spec (plus the `type` marker the
     * page-schema manager reads) is dropped.
     *
     * @param string $type   schema.org @type.
     * @param array  $fields Raw fields.
     * @return array Filtered fields.
     */
    public static function filter_fields( $type, $fields ) {
        $spec = self::field_spec( $type );
        if ( ! $spec || ! is_array( $fields ) ) {
            return array();
        }
        $allowed = array_merge( $spec['required'], $spec['optional'] );
        $out     = array();
        foreach ( $allowed as $key ) {
            if ( isset( $fields[ $key ] ) && ( ! is_string( $fields[ $key ] ) || '' !== trim( $fields[ $key ] ) ) ) {
                $out[ $key ] = self::sanitize_value( $fields[ $key ] );
            }
        }
        return $out;
    }

    /**
     * Recursively sanitize a field value.
     *
     * The builders sanitize what they emit, but these values are also stored
     * raw in `_digispot_schema_fields` post meta and read back later, so model
     * output is cleaned at the boundary rather than trusted in storage.
     * Answer/step prose keeps inline markup (wp_kses_post); everything else is
     * plain text.
     *
     * @param mixed  $value Raw value.
     * @param string $key   Field key, used to decide which filter applies.
     * @return mixed
     */
    private static function sanitize_value( $value, $key = '' ) {
        if ( is_array( $value ) ) {
            $out = array();
            foreach ( $value as $k => $v ) {
                $out[ is_string( $k ) ? sanitize_key( $k ) : $k ] = self::sanitize_value( $v, is_string( $k ) ? $k : $key );
            }
            return $out;
        }
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        // Prose fields may legitimately contain inline markup; the rest may not.
        if ( in_array( $key, array( 'answer', 'text' ), true ) ) {
            return wp_kses_post( (string) $value );
        }
        return sanitize_text_field( (string) $value );
    }

    /**
     * Build a schema array for the given type, or null if unsupported.
     *
     * @param string  $type   schema.org @type.
     * @param WP_Post $post   Source post.
     * @param array   $fields Optional type-specific overrides.
     * @return array|null
     */
    public static function build( $type, $post, $fields = array() ) {
        if ( ! in_array( $type, self::SUPPORTED, true ) ) {
            return null;
        }
        $fields = is_array( $fields ) ? $fields : array();
        $method = 'build_' . strtolower( str_replace( 'Page', '', $type ) );
        if ( ! method_exists( __CLASS__, $method ) ) {
            return null;
        }
        return self::$method( $post, $fields );
    }

    private static function base( $post ) {
        return array(
            '@context' => 'https://schema.org',
            'url'      => get_permalink( $post->ID ),
            'name'     => get_the_title( $post->ID ),
        );
    }

    private static function description( $post, $fields ) {
        if ( ! empty( $fields['description'] ) ) {
            return sanitize_text_field( $fields['description'] );
        }
        $meta = get_post_meta( $post->ID, '_digispot_meta_description', true );
        if ( $meta ) {
            return $meta;
        }
        return wp_trim_words( wp_strip_all_tags( $post->post_content ), 30 );
    }

    /** FAQPage: an array of Question/Answer pairs. */
    private static function build_faq( $post, $fields ) {
        $qas = isset( $fields['questions'] ) && is_array( $fields['questions'] ) ? $fields['questions'] : array();
        $entities = array();
        foreach ( $qas as $qa ) {
            if ( empty( $qa['question'] ) || empty( $qa['answer'] ) ) {
                continue;
            }
            $entities[] = array(
                '@type'          => 'Question',
                'name'           => sanitize_text_field( $qa['question'] ),
                'acceptedAnswer' => array(
                    '@type' => 'Answer',
                    'text'  => wp_kses_post( $qa['answer'] ),
                ),
            );
        }
        return array(
            '@context'   => 'https://schema.org',
            '@type'      => 'FAQPage',
            'url'        => get_permalink( $post->ID ),
            'mainEntity' => $entities,
        );
    }

    /** HowTo: a sequence of steps. */
    private static function build_howto( $post, $fields ) {
        $steps = isset( $fields['steps'] ) && is_array( $fields['steps'] ) ? $fields['steps'] : array();
        $step_items = array();
        $i = 1;
        foreach ( $steps as $step ) {
            $text = is_array( $step ) ? ( $step['text'] ?? '' ) : $step;
            if ( '' === trim( (string) $text ) ) {
                continue;
            }
            $item = array(
                '@type'    => 'HowToStep',
                'position' => $i++,
                'text'     => wp_kses_post( $text ),
            );
            if ( is_array( $step ) && ! empty( $step['name'] ) ) {
                $item['name'] = sanitize_text_field( $step['name'] );
            }
            $step_items[] = $item;
        }
        $schema = array_merge(
            self::base( $post ),
            array(
                '@type' => 'HowTo',
                'description' => self::description( $post, $fields ),
                'step'  => $step_items,
            )
        );
        if ( ! empty( $fields['totalTime'] ) ) {
            $schema['totalTime'] = sanitize_text_field( $fields['totalTime'] ); // ISO 8601 duration
        }
        return $schema;
    }

    /** Recipe. */
    private static function build_recipe( $post, $fields ) {
        $schema = array_merge(
            self::base( $post ),
            array(
                '@type'         => 'Recipe',
                'description'   => self::description( $post, $fields ),
                'datePublished' => get_the_date( 'c', $post->ID ),
                'author'        => array( '@type' => 'Person', 'name' => get_the_author_meta( 'display_name', $post->post_author ) ),
            )
        );
        $thumb = get_the_post_thumbnail_url( $post->ID, 'full' );
        if ( $thumb ) {
            $schema['image'] = $thumb;
        }
        foreach ( array( 'prepTime', 'cookTime', 'totalTime', 'recipeYield', 'recipeCategory', 'recipeCuisine' ) as $k ) {
            if ( ! empty( $fields[ $k ] ) ) {
                $schema[ $k ] = sanitize_text_field( $fields[ $k ] );
            }
        }
        if ( ! empty( $fields['ingredients'] ) && is_array( $fields['ingredients'] ) ) {
            $schema['recipeIngredient'] = array_map( 'sanitize_text_field', $fields['ingredients'] );
        }
        if ( ! empty( $fields['instructions'] ) && is_array( $fields['instructions'] ) ) {
            $schema['recipeInstructions'] = array_map( function ( $s ) {
                return array( '@type' => 'HowToStep', 'text' => wp_kses_post( is_array( $s ) ? ( $s['text'] ?? '' ) : $s ) );
            }, $fields['instructions'] );
        }
        return $schema;
    }

    /** Event. */
    private static function build_event( $post, $fields ) {
        $schema = array_merge(
            self::base( $post ),
            array(
                '@type'       => 'Event',
                'description' => self::description( $post, $fields ),
            )
        );
        foreach ( array( 'startDate', 'endDate', 'eventStatus', 'eventAttendanceMode' ) as $k ) {
            if ( ! empty( $fields[ $k ] ) ) {
                $schema[ $k ] = sanitize_text_field( $fields[ $k ] );
            }
        }
        if ( ! empty( $fields['location_name'] ) ) {
            $schema['location'] = array(
                '@type'   => 'Place',
                'name'    => sanitize_text_field( $fields['location_name'] ),
                'address' => isset( $fields['location_address'] ) ? sanitize_text_field( $fields['location_address'] ) : '',
            );
        }
        return $schema;
    }

    /** Course. */
    private static function build_course( $post, $fields ) {
        $schema = array_merge(
            self::base( $post ),
            array(
                '@type'       => 'Course',
                'description' => self::description( $post, $fields ),
                'provider'    => array(
                    '@type' => 'Organization',
                    'name'  => ! empty( $fields['provider'] ) ? sanitize_text_field( $fields['provider'] ) : get_bloginfo( 'name' ),
                ),
            )
        );
        return $schema;
    }

    /** Service. */
    private static function build_service( $post, $fields ) {
        $schema = array_merge(
            self::base( $post ),
            array(
                '@type'       => 'Service',
                'description' => self::description( $post, $fields ),
                'provider'    => array(
                    '@type' => 'Organization',
                    'name'  => ! empty( $fields['provider'] ) ? sanitize_text_field( $fields['provider'] ) : get_bloginfo( 'name' ),
                ),
            )
        );
        if ( ! empty( $fields['serviceType'] ) ) {
            $schema['serviceType'] = sanitize_text_field( $fields['serviceType'] );
        }
        if ( ! empty( $fields['areaServed'] ) ) {
            $schema['areaServed'] = sanitize_text_field( $fields['areaServed'] );
        }
        return $schema;
    }
}
