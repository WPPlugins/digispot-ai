<?php
/**
 * FixPlan operation whitelist.
 *
 * The single source of truth for which operations the WP agent will apply.
 * Anything not listed here causes the entire FixPlan to be rejected. This is
 * the security boundary between Digispot Cloud (the brain) and WordPress.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

/**
 * `set_h1`/`patch_content` dispatch through Digispot_Builder_Registry
 * (includes/builders/) — read-only builders return `unsupported`.
 *
 * @return array<string, array{required_params: string[], risk_floor: string, reversible: bool}>
 */
function digispot_fix_operations(): array {
    return array(
        'set_post_meta'         => array(
            'required_params' => array( 'meta_key', 'value' ),
            'risk_floor'      => 'low',
            'reversible'      => true,
        ),
        'set_image_alt'         => array(
            'required_params' => array( 'attachment_id', 'alt' ),
            'risk_floor'      => 'low',
            'reversible'      => true,
        ),
        'patch_content'         => array(
            'required_params' => array( 'post_id', 'diff' ),
            'risk_floor'      => 'high',
            'reversible'      => true,
        ),
        'create_redirect'       => array(
            'required_params' => array( 'source', 'target', 'type' ),
            'risk_floor'      => 'medium',
            'reversible'      => true,
        ),
        'delete_redirect'       => array(
            'required_params' => array( 'redirect_id' ),
            'risk_floor'      => 'high',
            'reversible'      => true,
        ),
        'set_schema'            => array(
            'required_params' => array( 'post_id', 'schema' ),
            'risk_floor'      => 'medium',
            'reversible'      => true,
        ),
        'update_title_template' => array(
            'required_params' => array( 'post_type', 'template' ),
            'risk_floor'      => 'medium',
            'reversible'      => true,
        ),
        'set_robots'            => array(
            'required_params' => array( 'post_id', 'directives' ),
            'risk_floor'      => 'medium',
            'reversible'      => true,
        ),
        'set_canonical'         => array(
            'required_params' => array( 'post_id', 'url' ),
            'risk_floor'      => 'medium',
            'reversible'      => true,
        ),
        'set_h1'                => array(
            'required_params' => array( 'post_id', 'text' ),
            'risk_floor'      => 'medium',
            'reversible'      => true,
        ),
        'regenerate_sitemap'    => array(
            'required_params' => array(),
            'risk_floor'      => 'low',
            'reversible'      => false,
        ),
        'submit_to_index'       => array(
            'required_params' => array( 'urls' ),
            'risk_floor'      => 'low',
            'reversible'      => false,
        ),
        // Site scope: rewrite hard-coded theme <title> tags (Theme & Cache setting).
        'enable_title_rewrite'  => array(
            'required_params' => array(),
            'risk_floor'      => 'low',
            'reversible'      => true,
        ),
        // Site scope (1.0.1): flip blog_public via the search_visibility site
        // health finding's one-click fix.
        'set_search_visibility' => array(
            'required_params' => array( 'public' ),
            'risk_floor'      => 'medium',
            'reversible'      => true,
        ),
        // Site scope: Titles & meta separator / per-type templates, merged
        // through Digispot_Template_Store's cleaning; logged as an option change.
        'update_site_seo_settings' => array(
            'required_params' => array( 'titles_meta' ),
            'risk_floor'      => 'high',
            'reversible'      => true,
        ),
        // Main image priority (LCP): post meta _digispot_lcp_image, see Digispot_Lcp_Image.
        'set_lcp_image'         => array(
            'required_params' => array( 'post_id' ),
            'risk_floor'      => 'low',
            'reversible'      => true,
        ),
    );
}

/** Risk ranking helper. */
function digispot_fix_risk_rank( string $risk ): int {
    $map = array(
        'low'    => 1,
        'medium' => 2,
        'high'   => 3,
    );
    return $map[ $risk ] ?? 0;
}
