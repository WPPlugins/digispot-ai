<?php
/**
 * Rendered meta reader.
 *
 * Extracts the ACTUAL served <title>, meta description, canonical, robots,
 * and social tags from rendered HTML — i.e. what Google / social crawlers see,
 * regardless of which plugin (Yoast/RankMath/AIOSEO/Digispot/theme) produced them.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Rendered_Meta {

    /**
     * @param string $html Rendered page HTML.
     * @return array{
     *   title:string,
     *   description:string,
     *   canonical:string,
     *   robots:string,
     *   og_title:string,
     *   og_description:string,
     *   og_image:string,
     *   twitter_card:string,
     *   twitter_title:string,
     *   twitter_description:string,
     *   twitter_image:string
     * }
     */
    public static function from_html( string $html ): array {
        $out = array(
            'title'               => '',
            'description'         => '',
            'canonical'           => '',
            'robots'              => '',
            'og_title'            => '',
            'og_description'      => '',
            'og_image'            => '',
            'twitter_card'        => '',
            'twitter_title'       => '',
            'twitter_description' => '',
            'twitter_image'       => '',
        );
        if ( '' === $html ) {
            return $out;
        }

        if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html, $m ) ) {
            $out['title'] = html_entity_decode( trim( wp_strip_all_tags( $m[1] ) ), ENT_QUOTES );
        }

        // meta description — content can precede or follow the name attribute.
        if ( preg_match( '/<meta[^>]+name=["\']description["\'][^>]+content=["\'](.*?)["\']/is', $html, $m )
            || preg_match( '/<meta[^>]+content=["\'](.*?)["\'][^>]+name=["\']description["\']/is', $html, $m ) ) {
            $out['description'] = html_entity_decode( trim( $m[1] ), ENT_QUOTES );
        }

        if ( preg_match( '/<link[^>]+rel=["\']canonical["\'][^>]+href=["\'](.*?)["\']/is', $html, $m )
            || preg_match( '/<link[^>]+href=["\'](.*?)["\'][^>]+rel=["\']canonical["\']/is', $html, $m ) ) {
            $out['canonical'] = trim( $m[1] );
        }

        if ( preg_match( '/<meta[^>]+name=["\']robots["\'][^>]+content=["\'](.*?)["\']/is', $html, $m )
            || preg_match( '/<meta[^>]+content=["\'](.*?)["\'][^>]+name=["\']robots["\']/is', $html, $m ) ) {
            $out['robots'] = trim( $m[1] );
        }

        $out['og_title']       = self::meta_property( $html, 'og:title' );
        $out['og_description'] = self::meta_property( $html, 'og:description' );
        $out['og_image']       = self::meta_property( $html, 'og:image' );

        $out['twitter_card']        = self::meta_name_or_property( $html, 'twitter:card' );
        $out['twitter_title']       = self::meta_name_or_property( $html, 'twitter:title' );
        $out['twitter_description'] = self::meta_name_or_property( $html, 'twitter:description' );
        $out['twitter_image']       = self::meta_name_or_property( $html, 'twitter:image' );

        return $out;
    }

    /**
     * Extract content from <meta property="..."> (Open Graph style).
     */
    private static function meta_property( string $html, string $property ): string {
        $q = preg_quote( $property, '/' );
        if ( preg_match( '/<meta[^>]+property=["\']' . $q . '["\'][^>]+content=["\'](.*?)["\']/is', $html, $m )
            || preg_match( '/<meta[^>]+content=["\'](.*?)["\'][^>]+property=["\']' . $q . '["\']/is', $html, $m ) ) {
            return html_entity_decode( trim( $m[1] ), ENT_QUOTES );
        }
        return '';
    }

    /**
     * Extract content from <meta name="..."> or property="..." (Twitter Cards).
     */
    private static function meta_name_or_property( string $html, string $key ): string {
        $from_name = self::meta_name( $html, $key );
        if ( '' !== $from_name ) {
            return $from_name;
        }
        return self::meta_property( $html, $key );
    }

    /**
     * Extract content from <meta name="...">.
     */
    private static function meta_name( string $html, string $name ): string {
        $q = preg_quote( $name, '/' );
        if ( preg_match( '/<meta[^>]+name=["\']' . $q . '["\'][^>]+content=["\'](.*?)["\']/is', $html, $m )
            || preg_match( '/<meta[^>]+content=["\'](.*?)["\'][^>]+name=["\']' . $q . '["\']/is', $html, $m ) ) {
            return html_entity_decode( trim( $m[1] ), ENT_QUOTES );
        }
        return '';
    }
}
