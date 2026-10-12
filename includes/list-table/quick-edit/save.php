<?php
if (!defined('ABSPATH')) exit;

if (!function_exists('digispot_save_quick_seo_fields')) {
function digispot_save_quick_seo_fields($post_id) {
    if(defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if(wp_is_post_revision($post_id)) return;
    
    // Only act on OUR quick-edit submissions, and verify CSRF nonce for them.
    // Action must match wp_create_nonce('digispot_quick_edit_nonce') emitted by
    // render-fields.php. Full post-editor save_post
    // has no digispot_quick_edit_nonce field — return early so the metabox path
    // handles that save. When our field IS present, the nonce must be valid.
    if ( isset( $_POST['digispot_quick_edit_nonce'] ) ) {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['digispot_quick_edit_nonce'] ) ), 'digispot_quick_edit_nonce' ) ) {
            return;
        }
    } else {
        return;
    }

    // Check user permissions
    if(!Digispot_Role_Manager::can_edit_post_seo($post_id)) {
        return;
    }

    // The panel only holds the saved values once its script has loaded them.
    // Before that (slow network, failed or refused request) the fields are
    // blank, and saving them would wipe the page's SEO — leave it untouched.
    if ( ! isset( $_POST['digispot_seo_loaded'] ) || '1' !== (string) $_POST['digispot_seo_loaded'] ) {
        return;
    }

    // Write only what the user actually changed. An empty title/canonical
    // means "follow the post title / this page's URL", so an empty field, or
    // one still showing that automatic value, is never pinned as custom text.
    $post  = get_post( $post_id );
    $title = $post ? html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) : '';
    $text_fields = array(
        'seo_meta_title'    => array( '_digispot_meta_title', 'sanitize_text_field', $title ),
        'seo_meta_desc'     => array( '_digispot_meta_description', 'sanitize_textarea_field', null ),
        'seo_focus_keyword' => array( '_digispot_focus_keyword', 'sanitize_text_field', null ),
    );
    foreach ( $text_fields as $field => $def ) {
        if ( ! isset( $_POST[ $field ] ) ) {
            continue;
        }
        $value  = trim( call_user_func( $def[1], wp_unslash( $_POST[ $field ] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by $def[1].
        $stored = (string) get_post_meta( $post_id, $def[0], true );
        // Compare like with like: a value stored by another path may not be in sanitized form yet.
        $same   = $value === $stored || $value === trim( call_user_func( $def[1], $stored ) );
        if ( $same || ( '' === $stored && null !== $def[2] && $value === $def[2] ) ) {
            continue;
        }
        if ( '' === $value ) {
            delete_post_meta( $post_id, $def[0] );
        } else {
            update_post_meta( $post_id, $def[0], $value );
        }
    }

    if ( isset( $_POST['seo_canonical'] ) ) {
        $canonical = trim( esc_url_raw( wp_unslash( $_POST['seo_canonical'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
        $stored    = (string) get_post_meta( $post_id, '_digispot_canonical_url', true );
        if ( $canonical !== $stored && $canonical !== esc_url_raw( $stored ) && ! ( '' === $stored && digispot_quick_seo_is_self_url( $canonical, $post_id ) ) ) {
            if ( '' === $canonical ) {
                delete_post_meta( $post_id, '_digispot_canonical_url' );
            } else {
                update_post_meta( $post_id, '_digispot_canonical_url', $canonical );
            }
        }
    }

    // Robots: only when the preset changed, keeping directives the preset
    // does not cover (max-snippet, max-image-preview…).
    if ( isset( $_POST['seo_robots_preset'] ) ) {
        $preset  = sanitize_key( wp_unslash( $_POST['seo_robots_preset'] ) );
        $presets = digispot_quick_seo_robots_presets();
        $stored  = (string) get_post_meta( $post_id, '_digispot_meta_robots', true );
        if ( isset( $presets[ $preset ] ) && $preset !== digispot_quick_seo_robots_preset( $stored ) ) {
            $covered = array( 'index', 'noindex', 'follow', 'nofollow', 'none', 'all', 'noarchive', 'nosnippet', 'noimageindex' );
            update_post_meta( $post_id, '_digispot_meta_robots', digispot_merge_robots( $stored, $presets[ $preset ], $covered ) );
        }
    }

    // Schema mode: only when changed. A page with no schema row yet keeps
    // automatic schema on (the row is created, not an empty override).
    if ( ! empty( $_POST['seo_schema_mode'] ) && class_exists( 'Digispot_Page_Schema_Manager' ) ) {
        $schema_mode = sanitize_text_field( wp_unslash( $_POST['seo_schema_mode'] ) );
        if ( in_array( $schema_mode, array( 'site_only', 'site_and_page', 'page_only' ), true ) ) {
            $current_config = Digispot_Page_Schema_Manager::get_page_schema_with_fallback( $post_id );
            $current_mode   = $current_config ? (string) $current_config['schema_mode'] : 'site_and_page';
            if ( $schema_mode !== $current_mode ) {
                $schema_data = array(
                    'schema_mode'   => $schema_mode,
                    'auto_generate' => $current_config ? (bool) $current_config['auto_generate'] : true,
                );
                if ( $current_config && ! empty( $current_config['schema_json'] ) ) {
                    $schema_data['schema_json'] = $current_config['schema_json'];
                    $schema_data['schema_type'] = $current_config['schema_type'] ?? null;
                }
                Digispot_Page_Schema_Manager::save_page_schema( $post_id, $schema_data );
            }
        }
    }

    // Social cards image: only when it differs from what is saved.
    $stored_image = get_post_meta( $post_id, '_digispot_social_cards_image', true );
    $stored_url   = is_array( $stored_image ) && ! empty( $stored_image['url'] ) ? (string) $stored_image['url'] : '';
    $image_url    = isset( $_POST['social_image_url'] ) ? esc_url_raw( wp_unslash( $_POST['social_image_url'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw.
    if ( '' !== $image_url ) {
        $image = array(
            'url'    => $image_url,
            'alt'    => isset( $_POST['social_image_alt'] ) ? sanitize_text_field( wp_unslash( $_POST['social_image_alt'] ) ) : '',
            'width'  => isset( $_POST['social_image_width'] ) ? absint( $_POST['social_image_width'] ) : 0,
            'height' => isset( $_POST['social_image_height'] ) ? absint( $_POST['social_image_height'] ) : 0,
        );
        if ( $image != array_intersect_key( (array) $stored_image, $image ) ) { // loose: key order and int/string sizes may differ
            update_post_meta( $post_id, '_digispot_social_cards_image', $image );
            $source_type = isset( $_POST['social_image_source_type'] ) ? sanitize_key( wp_unslash( $_POST['social_image_source_type'] ) ) : 'custom';
            update_post_meta( $post_id, '_digispot_social_cards_source', 'featured' === $source_type ? 'featured' : 'custom' );
        }
    } elseif ( '' !== $stored_url ) {
        delete_post_meta( $post_id, '_digispot_social_cards_image' );
        delete_post_meta( $post_id, '_digispot_social_cards_source' );
    }
}

/**
 * Robots presets offered in Quick Edit, as the directives each one writes.
 *
 * @return array preset => string[]
 */
function digispot_quick_seo_robots_presets() {
    return array(
        'default'          => array( 'index', 'follow' ),
        'noindex'          => array( 'noindex', 'follow' ),
        'nofollow'         => array( 'index', 'nofollow' ),
        'noindex_nofollow' => array( 'noindex', 'nofollow' ),
        'noarchive'        => array( 'index', 'follow', 'noarchive' ),
        'nosnippet'        => array( 'index', 'follow', 'nosnippet' ),
        'noimageindex'     => array( 'index', 'follow', 'noimageindex' ),
    );
}

/**
 * The Quick Edit preset a stored robots value corresponds to. Tolerates any
 * order, spacing and extra directives, so "noindex, follow, max-snippet:50"
 * reads as "noindex" (and saving without a change never re-indexes a page).
 *
 * @param string $robots Stored _digispot_meta_robots value
 * @return string Preset key
 */
function digispot_quick_seo_robots_preset( $robots ) {
    $d = array_map( 'strtolower', array_map( 'trim', explode( ',', (string) $robots ) ) );
    $noindex  = in_array( 'noindex', $d, true ) || in_array( 'none', $d, true );
    $nofollow = in_array( 'nofollow', $d, true ) || in_array( 'none', $d, true );
    if ( $noindex && $nofollow ) {
        return 'noindex_nofollow';
    }
    if ( $noindex ) {
        return 'noindex';
    }
    if ( $nofollow ) {
        return 'nofollow';
    }
    foreach ( array( 'noarchive', 'nosnippet', 'noimageindex' ) as $preset ) {
        if ( in_array( $preset, $d, true ) ) {
            return $preset;
        }
    }
    return 'default';
}

/**
 * Whether a canonical value is just this page's own address (empty, the
 * permalink, or the site-root + slug guess older panels filled in).
 *
 * @param string $url     Submitted canonical
 * @param int    $post_id Post ID
 * @return bool
 */
function digispot_quick_seo_is_self_url( $url, $post_id ) {
    if ( '' === $url ) {
        return true;
    }
    $norm = function ( $u ) {
        return untrailingslashit( preg_replace( '#^https?://#i', '', strtolower( (string) $u ) ) );
    };
    $slug = (string) get_post_field( 'post_name', $post_id );
    return $norm( $url ) === $norm( get_permalink( $post_id ) )
        || ( '' !== $slug && $norm( $url ) === $norm( home_url( '/' . $slug . '/' ) ) );
}
} // End function_exists check
