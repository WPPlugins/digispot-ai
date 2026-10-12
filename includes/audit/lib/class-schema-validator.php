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
            'ProductGroup'   => array( 'name', 'hasVariant' ),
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
     * Recommended (not required — never affects validate_all()/validate_node())
     * properties per type, used by the `schema_completeness` checker (1.0.1).
     * LocalBusiness and its subtypes (Digispot_Page_Role::local_business_types())
     * share one recommended set. FAQPage is handled specially in
     * validate_recommended() because its recommendation is nested
     * (mainEntity[].acceptedAnswer), not a flat property.
     *
     * @return array<string,string[]>
     */
    private static function recommended(): array {
        return array(
            'Article'       => array( 'dateModified', 'description', 'mainEntityOfPage' ),
            'BlogPosting'   => array( 'dateModified', 'description', 'mainEntityOfPage' ),
            'NewsArticle'   => array( 'dateModified', 'description', 'mainEntityOfPage' ),
            'Product'       => array( 'description', 'sku', 'brand', 'aggregateRating' ),
            'ProductGroup'  => array( 'description', 'brand', 'productGroupID', 'variesBy' ),
            'Organization'  => array( 'url', 'logo', 'sameAs' ),
            'WebSite'       => array( 'url', 'potentialAction' ),
            'LocalBusiness' => array( 'telephone', 'openingHoursSpecification', 'geo', 'url', 'image', 'priceRange' ),
        );
    }

    /**
     * Missing recommended properties across a set of nodes, as "Type.prop"
     * strings — informational, never affects validate_all()'s required-prop
     * result. FAQPage is special-cased: its recommendation is that every
     * mainEntity Question carries an acceptedAnswer, not a flat property.
     *
     * @param array $nodes
     * @return string[] e.g. ["Article.dateModified", "Product.sku"]
     */
    public static function validate_recommended( array $nodes ): array {
        $missing = array();
        $rules   = self::recommended();
        $local_types = class_exists( 'Digispot_Page_Role' ) ? Digispot_Page_Role::local_business_types() : array( 'LocalBusiness' );

        foreach ( $nodes as $node ) {
            if ( ! is_array( $node ) ) {
                continue;
            }
            foreach ( (array) ( $node['@type'] ?? array() ) as $type ) {
                if ( ! is_string( $type ) ) {
                    continue;
                }

                if ( 'FAQPage' === $type ) {
                    foreach ( (array) ( $node['mainEntity'] ?? array() ) as $qa ) {
                        $answer = is_array( $qa ) ? ( $qa['acceptedAnswer'] ?? null ) : null;
                        $text   = is_array( $answer ) ? ( $answer['text'] ?? '' ) : '';
                        if ( '' === trim( (string) $text ) ) {
                            $missing[] = 'FAQPage.mainEntity[].acceptedAnswer';
                            break;
                        }
                    }
                    continue;
                }

                $props = $rules[ $type ] ?? ( in_array( $type, $local_types, true ) ? $rules['LocalBusiness'] : null );
                if ( null === $props ) {
                    continue;
                }
                foreach ( $props as $prop ) {
                    if ( self::is_missing( $node, $prop ) ) {
                        $missing[] = "{$type}.{$prop}";
                    }
                }
            }
        }

        return array_values( array_unique( $missing ) );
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
