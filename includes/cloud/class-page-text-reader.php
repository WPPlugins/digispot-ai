<?php
/**
 * Read-only access to the audit's page text extraction for Keyword Pulse.
 *
 * The audit already knows how to read a page the way searchers see it (rendered
 * HTML first, then Elementor/Beaver/Divi/Classic fallbacks, H1 from the theme
 * template). Page demand reuses that instead of a second extractor, so the
 * phrases looked up are the phrases the audit scored. Never registered as a
 * checker; check() is a no-op.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-base.php';

class Digispot_Page_Text_Reader extends Digispot_Checker_Base {

    public function __construct() {
        $this->id       = 'page_text_reader';
        $this->name     = 'Page text reader';
        $this->category = 'content';
    }

    public function check( $post_id ) {
        return null;
    }

    public function body_text( $post_id ) {
        // Like get_post_content(), but a tag ends a word: a byline's "guide",
        // "admin" and "august" stay three words instead of "guideadminaugust".
        $source = $this->source( $post_id );
        $text   = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( preg_replace( '/<[^>]*>/', ' ', $source->content_html() ) ) ) );
        if ( ! $source->has_live_page() ) {
            $extra = $source->supplemental_text();
            if ( '' !== $extra ) {
                $text = trim( $text . ' ' . $extra );
            }
        }
        return $text;
    }

    /** @return string[] */
    public function h1s( $post_id ) {
        $h = $this->get_headings( $post_id );
        return array_values( array_filter( array_map( 'strval', (array) ( $h['h1'] ?? array() ) ) ) );
    }

    public function meta_title( $post_id ) {
        return (string) $this->get_meta_title( $post_id );
    }

    public function focus_keyword( $post_id ) {
        return (string) $this->get_focus_keyword( $post_id );
    }

    /** @return string[] */
    public function secondary_keywords( $post_id ) {
        return $this->get_secondary_keywords( $post_id );
    }
}
