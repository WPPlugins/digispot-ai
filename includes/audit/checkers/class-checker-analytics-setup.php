<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Analytics Setup Checker
 *
 * Detects whether the site already has analytics / tag manager / pixel /
 * search-engine verification installed (via rendered HTML + known plugins).
 * Advisory: tells the user what tracking exists, recommends connecting GA4 if
 * none is found.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Analytics_Setup extends Digispot_Checker_Base {

    public function __construct() {
        $this->id       = 'analytics_setup';
        $this->name     = 'Analytics & Tag Setup';
        $this->category = 'technical';
        $this->weight   = 4; // Advisory, not a ranking factor.
    }

    public function check( $post_id ) {
        require_once dirname( __DIR__ ) . '/lib/class-tag-detector.php';

        $html = $this->get_rendered_page_html( $post_id );
        $d    = Digispot_Tag_Detector::detect( $html );

        $has_ga4 = ! empty( $d['ga4'] );
        $has_gtm = ! empty( $d['gtm'] );
        $has_ua  = ! empty( $d['ua'] );
        // GTM alone is a container, not proof of analytics; UA is legacy.
        $has_analytics = $has_ga4;

        $tools = array();
        if ( $has_ga4 ) { $tools[] = 'GA4'; }
        if ( $has_gtm ) { $tools[] = 'Google Tag Manager'; }
        if ( $has_ua )  { $tools[] = 'Universal Analytics (legacy)'; }
        if ( $d['fb_pixel'] ) { $tools[] = 'Meta Pixel'; }
        if ( $d['ads'] ) { $tools[] = 'Google Ads'; }

        $evidence = array(
            'analytics'    => $has_ga4 ? 'GA4' : ( $has_gtm ? 'GTM only' : ( $has_ua ? 'UA only' : 'none' ) ),
            'pixel'        => $d['fb_pixel'] ? 'yes' : 'no',
            'verification' => empty( $d['site_verification'] ) ? 'none' : implode( ', ', $d['site_verification'] ),
        );
        if ( ! empty( $d['plugins'] ) ) {
            $evidence['managed_by'] = implode( ', ', $d['plugins'] );
        }

        $confidence = ( '' === $html ) ? 'low' : 'high';

        if ( $has_ga4 ) {
            return $this->finding( array(
                'severity'       => 'success',
                'score'          => 100,
                'impact'         => 'medium',
                'confidence'     => $confidence,
                'message'        => 'Analytics is set up: ' . implode( ', ', $tools ),
                'recommendation' => '',
                'evidence'       => $evidence,
            ) );
        }

        if ( $has_gtm && ! $has_ga4 ) {
            return $this->finding( array(
                'severity'       => 'info',
                'score'          => 85,
                'impact'         => 'medium',
                'confidence'     => $confidence,
                'message'        => 'Google Tag Manager detected (analytics tags not verified)',
                'recommendation' => 'GTM is a tag container. Confirm a GA4 (or equivalent) tag fires inside the container on public pages.',
                'evidence'       => $evidence,
            ) );
        }

        if ( $has_ua && ! $has_ga4 ) {
            return $this->finding( array(
                'severity'       => 'info',
                'score'          => 70,
                'impact'         => 'medium',
                'confidence'     => $confidence,
                'message'        => 'Universal Analytics detected (legacy)',
                'recommendation' => 'Universal Analytics is deprecated. Migrate to Google Analytics 4 for ongoing measurement.',
                'evidence'       => $evidence,
            ) );
        }

        // Plugin present but no tag rendered on this page (maybe excluded/admin).
        if ( ! empty( $d['plugins'] ) ) {
            return $this->finding( array(
                'severity'       => 'info',
                'score'          => 80,
                'impact'         => 'medium',
                'confidence'     => $confidence,
                'message'        => 'Analytics plugin detected (' . implode( ', ', $d['plugins'] ) . ') but no tag found on this page',
                'recommendation' => 'Verify the analytics tag is output on public pages.',
                'evidence'       => $evidence,
            ) );
        }

        if ( ! $this->is_representative_page( $post_id ) ) {
            return false;
        }

        return $this->finding( array(
            'severity'       => 'info',
            'score'          => 50,
            'impact'         => 'medium',
            'confidence'     => $confidence,
            'message'        => 'No analytics or tag manager detected on this page',
            'recommendation' => 'Consider connecting Google Analytics 4 (or a tag manager) to measure traffic. Digispot can connect GA4 under Google Services. This is measurement guidance, not a ranking factor.',
            'evidence'       => $evidence,
        ) );
    }
}
