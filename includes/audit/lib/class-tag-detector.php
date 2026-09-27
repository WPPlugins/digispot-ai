<?php
/**
 * Tag detector.
 *
 * Detects analytics / tag-manager / pixel / site-verification on the site via
 * rendered-HTML signatures AND known-plugin presence — so the audit can tell a
 * user whether tracking is already installed (and by which tool).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

final class Digispot_Tag_Detector {

    /**
     * @param string $html Rendered HTML.
     * @return array{ga4:bool,ua:bool,gtm:bool,ads:bool,fb_pixel:bool,site_verification:string[],plugins:string[]}
     */
    public static function detect( string $html ): array {
        $out = array(
            'ga4'               => false,
            'ua'                => false,
            'gtm'               => false,
            'ads'               => false,
            'fb_pixel'          => false,
            'site_verification' => array(),
            'plugins'           => array(),
        );

        if ( '' !== $html ) {
            // GA4 requires a real G-XXXXXX measurement ID.
            // Bare gtag( / gtag.js is shared with GTM and Google Ads — not proof of GA4.
            if ( preg_match( '/\bG-[A-Z0-9]{6,}\b/', $html ) ) {
                $out['ga4'] = true;
            }
            // Universal Analytics: UA-XXXX id or the canonical GA analytics.js
            // (NOT any file named analytics.js — many libraries ship that name).
            if ( preg_match( '/\bUA-\d{4,}-\d+\b/', $html )
                || preg_match( '/google-analytics\.com\/analytics\.js|\bga\(\s*[\'"]create/i', $html ) ) {
                $out['ua'] = true;
            }
            if ( preg_match( '/googletagmanager\.com\/gtm\.js/i', $html )
                || preg_match( '/\bGTM-[A-Z0-9]+\b/', $html ) ) {
                $out['gtm'] = true;
            }
            if ( preg_match( '/\bAW-\d{6,}\b/', $html ) ) {
                $out['ads'] = true;
            }
            if ( preg_match( '/connect\.facebook\.net\/[^"\']+\/fbevents\.js|\bfbq\(/i', $html ) ) {
                $out['fb_pixel'] = true;
            }
            if ( preg_match_all(
                '/<meta[^>]+name=["\'](google-site-verification|msvalidate\.01|p:domain_verify|yandex-verification)["\']/i',
                $html,
                $vm
            ) ) {
                $out['site_verification'] = array_values( array_unique( $vm[1] ) );
            }
        }

        // Known plugin presence (names the tool, avoids false "you have none").
        $known = array(
            'google-site-kit/google-site-kit.php'                => 'Site Kit by Google',
            'google-analytics-for-wordpress/googleanalytics.php' => 'MonsterInsights',
            'duracelltomi-google-tag-manager/duracelltomi-google-tag-manager-for-wordpress.php' => 'GTM4WP',
            'pixelyoursite/pixelyoursite.php'                    => 'PixelYourSite',
        );
        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( function_exists( 'is_plugin_active' ) ) {
            foreach ( $known as $file => $label ) {
                if ( is_plugin_active( $file ) ) {
                    $out['plugins'][] = $label;
                }
            }
        }

        return $out;
    }
}
