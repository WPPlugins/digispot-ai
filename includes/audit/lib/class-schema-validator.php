<?php
/**
 * Schema validator — Google Rich Results required-property checks.
 *
 * Declarative rules table (type => required props) so new types are trivial to
 * add. Validates a JSON-LD node against its @type for Rich Results eligibility.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Schema_Validator {

    /**
     * Rich-Results-eligible types and their required properties.
     *
     * @return array<string,string[]>
     */
    private static function rules(): array {
        return array(
            'Article'        => array( 'headline', 'image', 'datePublished', 'author', 'publisher' ),
            'BlogPosting'    => array( 'headline', 'image', 'datePublished', 'author', 'publisher' ),
            'NewsArticle'    => array( 'headline', 'image', 'datePublished', 'author', 'publisher' ),
            'Product'        => array( 'name', 'image', 'offers' ),
            'Offer'          => array( 'price', 'priceCurrency', 'availability' ),
            'Recipe'         => array( 'name', 'image', 'recipeIngredient', 'recipeInstructions' ),
            'FAQPage'        => array( 'mainEntity' ),
            'HowTo'          => array( 'name', 'step' ),
            'Event'          => array( 'name', 'startDate', 'location' ),
            'JobPosting'     => array( 'title', 'description', 'datePosted', 'hiringOrganization' ),
            'LocalBusiness'  => array( 'name', 'address' ),
            'BreadcrumbList' => array( 'itemListElement' ),
            'Organization'   => array( 'name' ),
            'VideoObject'    => array( 'name', 'thumbnailUrl', 'uploadDate' ),
            'Course'         => array( 'name', 'description', 'provider' ),
        );
    }

    /** Types we know how to validate (for "is this a rich type?" checks). */
    public static function known_types(): array {
        return array_keys( self::rules() );
    }

    /**
     * A property is "missing" only when absent, empty string, or empty array —
     * NOT when it's a valid scalar 0 / "0" / false (e.g. a free product's price).
     */
    private static function is_missing( array $node, string $prop ): bool {
        if ( ! isset( $node[ $prop ] ) ) {
            return true;
        }
        $v = $node[ $prop ];
        if ( '' === $v ) {
            return true;
        }
        if ( is_array( $v ) && array() === $v ) {
            return true;
        }
        return false;
    }

    /**
     * Validate one node against its @type.
     *
     * @param array $node
     * @return array{valid:bool, missing:string[], checked_types:string[]}
     */
    public static function validate_node( array $node ): array {
        $missing = array();
        $checked = array();
        $rules   = self::rules();

        foreach ( (array) ( $node['@type'] ?? array() ) as $type ) {
            if ( ! is_string( $type ) || ! isset( $rules[ $type ] ) ) {
                continue;
            }
            $checked[] = $type;
            foreach ( $rules[ $type ] as $prop ) {
                if ( self::is_missing( $node, $prop ) ) {
                    $missing[] = "{$type}.{$prop}";
                }
            }
        }

        return array(
            'valid'         => empty( $missing ),
            'missing'       => $missing,
            'checked_types' => $checked,
        );
    }

    /**
     * Validate a whole set of nodes; aggregate missing props.
     *
     * @param array $nodes
     * @return array{valid:bool, missing:string[], rich_types:string[]}
     */
    public static function validate_all( array $nodes ): array {
        $missing    = array();
        $rich_types = array();
        foreach ( $nodes as $node ) {
            $res = self::validate_node( $node );
            $missing    = array_merge( $missing, $res['missing'] );
            $rich_types = array_merge( $rich_types, $res['checked_types'] );
        }
        return array(
            'valid'      => empty( $missing ),
            'missing'    => array_values( array_unique( $missing ) ),
            'rich_types' => array_values( array_unique( $rich_types ) ),
        );
    }
}
