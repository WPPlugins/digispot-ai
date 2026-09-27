<?php
/**
 * Role Manager.
 *
 * Lets administrators grant non-admin roles access to the plugin via two
 * custom capabilities, instead of every feature being hardwired to WordPress's
 * built-in `edit_posts` / `manage_options`:
 *
 *  - `digispot_manage_seo`   — use the SEO tools (audit, fixes, per-post meta).
 *                              Maps onto the "content" permission tier.
 *  - `digispot_manage_settings` — change site-wide plugin settings (robots,
 *                              redirects, schema, modules). Admin tier.
 *
 * Admins always have both (they have `manage_options`). The capabilities are
 * stored on roles via WP's role API; this class is the single source of truth
 * for which roles hold them and is queried by the REST permission callbacks.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Role_Manager {

    const CAP_SEO      = 'digispot_manage_seo';
    const CAP_SETTINGS = 'digispot_manage_settings';

    /** Roles that may be granted caps (administrator is implicit, never listed). */
    const GRANTABLE_ROLES = array( 'editor', 'author', 'contributor', 'shop_manager', 'seo_manager' );

    public function init() {
        // Nothing to hook at runtime; capability checks are evaluated live.
    }

    /**
     * Can the current user use the SEO tools?
     * True for admins (manage_options) or anyone granted CAP_SEO, and — for
     * backward compatibility — anyone who can edit_posts by default UNLESS an
     * admin has explicitly restricted access (see is_restricted()).
     */
    public function can_manage_seo() {
        if ( current_user_can( 'manage_options' ) || current_user_can( self::CAP_SEO ) ) {
            return true;
        }
        // Backward-compatible default: editors keep access unless restricted.
        if ( ! $this->is_restricted() && current_user_can( 'edit_posts' ) ) {
            return true;
        }
        return false;
    }

    /**
     * Can the current user change site-wide plugin settings?
     */
    public function can_manage_settings() {
        return current_user_can( 'manage_options' ) || current_user_can( self::CAP_SETTINGS );
    }

    /**
     * Whether an admin has opted into explicit role restriction. When false
     * (the default), the plugin behaves exactly as before this feature existed.
     */
    public function is_restricted() {
        return (bool) get_option( 'digispot_roles_restricted', false );
    }

    /**
     * Grant or revoke a capability on a role.
     *
     * @param string $role_name WP role slug.
     * @param string $cap       One of the CAP_* constants.
     * @param bool   $grant     True to add, false to remove.
     * @return bool Success.
     */
    public function set_role_cap( $role_name, $cap, $grant ) {
        if ( ! in_array( $cap, array( self::CAP_SEO, self::CAP_SETTINGS ), true ) ) {
            return false;
        }
        $role = get_role( $role_name );
        if ( ! $role ) {
            return false;
        }
        if ( $grant ) {
            $role->add_cap( $cap );
        } else {
            $role->remove_cap( $cap );
        }
        return true;
    }

    /**
     * Ensure a dedicated "SEO Manager" role exists (a convenient preset that
     * can manage SEO + settings without other admin powers). Idempotent.
     */
    public function ensure_seo_manager_role() {
        if ( get_role( 'seo_manager' ) ) {
            return;
        }
        add_role(
            'seo_manager',
            __( 'SEO Manager', 'digispot-ai' ),
            array(
                'read'                => true,
                'edit_posts'          => true,
                'edit_published_posts' => true,
                'edit_others_posts'   => true,
                'upload_files'        => true,
                self::CAP_SEO         => true,
                self::CAP_SETTINGS    => true,
            )
        );
    }

    /**
     * Snapshot of which grantable roles hold which caps, for the settings UI.
     *
     * @return array{restricted: bool, roles: array<int, array>}
     */
    public function get_matrix() {
        $roles  = array();
        $wp_roles = wp_roles();

        foreach ( self::GRANTABLE_ROLES as $slug ) {
            $role = get_role( $slug );
            if ( ! $role ) {
                continue;
            }
            $roles[] = array(
                'slug'            => $slug,
                'name'            => isset( $wp_roles->role_names[ $slug ] ) ? $wp_roles->role_names[ $slug ] : ucwords( str_replace( '_', ' ', $slug ) ),
                'manage_seo'      => (bool) $role->has_cap( self::CAP_SEO ),
                'manage_settings' => (bool) $role->has_cap( self::CAP_SETTINGS ),
            );
        }

        return array(
            'restricted' => $this->is_restricted(),
            'roles'      => $roles,
        );
    }

    /**
     * Apply a settings payload from the REST endpoint.
     *
     * @param array $payload { restricted?: bool, roles?: [{slug, manage_seo, manage_settings}] }
     */
    public function apply_settings( array $payload ) {
        if ( isset( $payload['restricted'] ) ) {
            update_option( 'digispot_roles_restricted', (bool) $payload['restricted'], false );
        }
        if ( ! empty( $payload['roles'] ) && is_array( $payload['roles'] ) ) {
            foreach ( $payload['roles'] as $entry ) {
                if ( empty( $entry['slug'] ) || ! in_array( $entry['slug'], self::GRANTABLE_ROLES, true ) ) {
                    continue;
                }
                if ( isset( $entry['manage_seo'] ) ) {
                    $this->set_role_cap( $entry['slug'], self::CAP_SEO, (bool) $entry['manage_seo'] );
                }
                if ( isset( $entry['manage_settings'] ) ) {
                    $this->set_role_cap( $entry['slug'], self::CAP_SETTINGS, (bool) $entry['manage_settings'] );
                }
            }
        }
        return $this->get_matrix();
    }

    /**
     * Remove all plugin capabilities + the SEO Manager role (uninstall cleanup).
     */
    public static function cleanup() {
        foreach ( wp_roles()->roles as $slug => $info ) {
            $role = get_role( $slug );
            if ( $role ) {
                $role->remove_cap( self::CAP_SEO );
                $role->remove_cap( self::CAP_SETTINGS );
            }
        }
        remove_role( 'seo_manager' );
        delete_option( 'digispot_roles_restricted' );
    }
}
