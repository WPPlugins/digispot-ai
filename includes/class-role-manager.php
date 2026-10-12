<?php
/**
 * Role Manager.
 *
 * Lets administrators grant non-admin roles access to the plugin via two
 * custom capabilities, instead of every feature being hardwired to WordPress's
 * built-in edit capabilities / `manage_options`:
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

    /** Menu capability: the SEO workspace (Dashboard, Audit, AI Fixes, Content, Performance). */
    const AREA_WORKSPACE = 'digispot_workspace';

    /** Menu capability: site SEO settings (Technical SEO, Crawl Log, Site & Branding). */
    const AREA_SETTINGS = 'digispot_site_settings';

    public function init() {
        add_filter( 'user_has_cap', array( __CLASS__, 'grant_area_caps' ), 10, 4 );
    }

    /**
     * Who can open which part of the Digispot admin, as plain WordPress
     * capabilities the admin menu can check. Nothing is stored: the two area
     * caps are worked out from the real ones each time.
     *
     *  - Workspace: administrators, roles given "Use SEO tools" or "Change
     *    Digispot settings" and, unless an admin restricted access, anyone who
     *    edits other people's content (Editors, Shop managers…).
     *  - Site settings: administrators and roles given "Change Digispot
     *    settings" (the SEO Manager preset has it).
     *
     * Authors and Contributors keep the SEO of their own posts (editor panel,
     * Posts list) without the workspace.
     *
     * @param array   $allcaps All the user's capabilities.
     * @param array   $caps    Primitive caps being checked.
     * @param array   $args    [ requested cap, user id, … ].
     * @param WP_User $user    User.
     * @return array
     */
    public static function grant_area_caps( $allcaps, $caps, $args, $user ) {
        $wanted = array_intersect( (array) $caps, array( self::AREA_WORKSPACE, self::AREA_SETTINGS ) );
        if ( ! $wanted ) {
            return $allcaps;
        }
        $admin    = ! empty( $allcaps['manage_options'] );
        $settings = $admin || ! empty( $allcaps[ self::CAP_SETTINGS ] );
        $editor   = ! empty( $allcaps['edit_others_posts'] ) || ! empty( $allcaps['edit_others_pages'] );
        $restrict = (bool) get_option( 'digispot_roles_restricted', false );
        $allcaps[ self::AREA_SETTINGS ]  = $settings;
        $allcaps[ self::AREA_WORKSPACE ] = $settings || ! empty( $allcaps[ self::CAP_SEO ] ) || ( ! $restrict && $editor );
        return $allcaps;
    }

    /**
     * What the current user can reach, for the admin app.
     *
     * @return array{workspace:bool, settings:bool, admin:bool}
     */
    public static function access_summary(): array {
        return array(
            'workspace' => current_user_can( self::AREA_WORKSPACE ),
            'settings'  => current_user_can( self::AREA_SETTINGS ),
            'admin'     => current_user_can( 'manage_options' ),
        );
    }

    /**
     * Can the current user use the SEO tools?
     * True for admins (manage_options) or anyone granted CAP_SEO, and — by
     * default — anyone who can edit a managed post type (posts, pages, …)
     * UNLESS an admin has explicitly restricted access (see is_restricted()).
     */
    public function can_manage_seo() {
        if ( current_user_can( 'manage_options' ) || current_user_can( self::CAP_SEO ) ) {
            return true;
        }
        // Default: anyone who can edit a managed post type, unless restricted.
        if ( ! $this->is_restricted() && self::can_edit_managed_content() ) {
            return true;
        }
        return false;
    }

    /**
     * Can the current user change the SEO of this one post?
     *
     * On most sites the person who edits a page also looks after its SEO, so
     * the default is WordPress's own rule: if you can edit the post, you can
     * edit its SEO. When an admin turns on role restriction, the user also
     * needs SEO access (can_manage_seo()). Sites that split the two jobs more
     * finely can decide per post with the `digispot_can_edit_post_seo` filter.
     *
     * @param int $post_id Post ID.
     * @return bool
     */
    public static function can_edit_post_seo( $post_id ) {
        $post_id = (int) $post_id;
        $can     = $post_id > 0 && current_user_can( 'edit_post', $post_id ) && self::can_use_seo_tools();

        /**
         * Filters whether the current user may change one post's SEO fields.
         *
         * @param bool $can     Result of the default check.
         * @param int  $post_id Post ID.
         * @param int  $user_id Current user ID.
         */
        return (bool) apply_filters( 'digispot_can_edit_post_seo', $can, $post_id, get_current_user_id() );
    }

    /**
     * May the current user use Digispot's SEO tools on a screen WordPress has
     * already let them into (e.g. a Posts or Pages list)? Always yes unless an
     * admin has turned on role restriction; then they need SEO access.
     *
     * Unlike can_manage_seo(), this adds no edit-capability requirement, so on
     * an unrestricted site it is true for any logged-in user: use it only where
     * WordPress has already admitted the user, never alone as a REST gate.
     *
     * @return bool
     */
    public static function can_use_seo_tools() {
        $manager = new self();
        return ! $manager->is_restricted() || $manager->can_manage_seo();
    }

    /**
     * Can the current user edit at least one post type Digispot manages?
     * Resolves each type's own edit capability (`edit_posts` for posts,
     * `edit_pages` for pages …), so a role that edits only pages qualifies.
     *
     * @return bool
     */
    public static function can_edit_managed_content() {
        $types = apply_filters( 'digispot_seo_supported_post_types', array( 'post', 'page' ) );
        foreach ( (array) $types as $type ) {
            $object = get_post_type_object( $type );
            if ( $object && current_user_can( $object->cap->edit_posts ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * REST permission_callback for SEO-tier routes that are not about one post.
     */
    public static function rest_can_manage_seo(): bool {
        return ( new self() )->can_manage_seo();
    }

    /**
     * REST/MCP gate for site-wide SEO data and tools (Google data, site
     * health, content insights, keywords, link health, change history…).
     * Same rule as the Digispot menu, so an API client or AI agent reaches
     * exactly what the person could open in wp-admin. Per-post routes use
     * can_edit_post_seo() instead, so writers keep the editor panel.
     */
    public static function rest_can_use_workspace(): bool {
        return current_user_can( self::AREA_WORKSPACE );
    }

    /**
     * auth_callback for `_digispot_*` post meta exposed to the block editor.
     * Core has already required `edit_post` on $object_id for the user; this
     * adds the SEO-tools rule. Signature follows WP's `auth_{type}_meta_{key}`
     * filter: ( $allowed, $meta_key, $object_id, $user_id, $cap, $caps ).
     *
     * @param bool   $allowed   Whether the user can edit the meta key.
     * @param string $meta_key  Meta key.
     * @param int    $object_id Post ID.
     * @return bool
     */
    public static function rest_meta_auth( $allowed, $meta_key, $object_id ) {
        return self::can_edit_post_seo( (int) $object_id );
    }

    /**
     * Can the current user change site-wide plugin settings?
     */
    public function can_manage_settings() {
        if ( current_user_can( 'manage_options' ) ) {
            // An agent account the owner made an administrator gets the
            // site-wide tools; its writes still go only through MCP
            // (agent_rest_write_gate), where approvals and limits apply.
            return true;
        }
        // Otherwise one-click agent accounts never reach settings (redirects,
        // CSV import, IndexNow), even if the settings cap is added later.
        if ( self::is_agent_account() ) {
            return false;
        }
        return current_user_can( self::CAP_SETTINGS );
    }

    /** User created by the AI Agent screen (meta digispot_agent_account). */
    public static function is_agent_account( $user_id = 0 ) {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        return $user_id > 0 && (bool) get_user_meta( $user_id, 'digispot_agent_account', true );
    }

    /**
     * REST permission_callback for settings-level routes.
     */
    public static function rest_can_manage_settings(): bool {
        return ( new self() )->can_manage_settings();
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

    /** Version of the SEO Manager preset; bump when SEO_MANAGER_CAPS gains a cap. */
    const SEO_MANAGER_VERSION = 2;

    /**
     * The "SEO Manager" preset in WordPress terms: edits every post and page
     * like an Editor, but cannot publish, delete, or manage plugins, users or
     * WordPress settings; plus Digispot's "Use SEO tools" and "Change
     * Digispot settings". unfiltered_html is left out on purpose.
     */
    /**
     * One-click AI agent account. Edits posts and pages (and their SEO) but
     * does NOT get CAP_SETTINGS, so it cannot create redirects, import CSV or
     * change plugin settings over REST. Humans who should change settings use
     * SEO Manager instead.
     */
    const AGENT_ROLE = 'digispot_agent';

    const AGENT_CAPS = array(
        'read',
        'upload_files',
        'edit_posts',
        'edit_others_posts',
        'edit_published_posts',
        'edit_pages',
        'edit_others_pages',
        'edit_published_pages',
        self::CAP_SEO,
    );

    const SEO_MANAGER_CAPS = array(
        'read',
        'upload_files',
        'edit_posts',
        'edit_others_posts',
        'edit_published_posts',
        'edit_pages',
        'edit_others_pages',
        'edit_published_pages',
        self::CAP_SEO,
        self::CAP_SETTINGS,
    );

    /**
     * Ensure the "SEO Manager" role exists with the preset's capabilities.
     * An existing role only gains missing preset caps (1.0.0's role had no
     * page caps); caps an admin added are never removed. Idempotent and cheap:
     * version-gated by option digispot_seo_manager_role.
     */
    public function ensure_seo_manager_role() {
        $role = get_role( 'seo_manager' );
        if ( ! $role ) {
            add_role( 'seo_manager', __( 'SEO Manager', 'digispot-ai' ), array_fill_keys( self::SEO_MANAGER_CAPS, true ) );
            update_option( 'digispot_seo_manager_role', self::SEO_MANAGER_VERSION, false );
            return;
        }
        if ( (int) get_option( 'digispot_seo_manager_role', 1 ) >= self::SEO_MANAGER_VERSION ) {
            return;
        }
        foreach ( self::SEO_MANAGER_CAPS as $cap ) {
            if ( ! $role->has_cap( $cap ) ) {
                $role->add_cap( $cap );
            }
        }
        update_option( 'digispot_seo_manager_role', self::SEO_MANAGER_VERSION, false );
    }

    /**
     * Create the agent role and move existing one-click accounts off SEO
     * Manager (1.0.0/1.0.1 gave them digispot_manage_settings).
     */
    public function ensure_agent_role() {
        $role = get_role( self::AGENT_ROLE );
        if ( ! $role ) {
            add_role( self::AGENT_ROLE, __( 'Digispot Agent', 'digispot-ai' ), array_fill_keys( self::AGENT_CAPS, true ) );
            $role = get_role( self::AGENT_ROLE );
        }
        if ( $role ) {
            foreach ( self::AGENT_CAPS as $cap ) {
                if ( ! $role->has_cap( $cap ) ) {
                    $role->add_cap( $cap );
                }
            }
            if ( $role->has_cap( self::CAP_SETTINGS ) ) {
                $role->remove_cap( self::CAP_SETTINGS );
            }
        }
        $ids = get_users( array( 'meta_key' => 'digispot_agent_account', 'fields' => 'ID' ) );
        foreach ( $ids as $id ) {
            $user = get_userdata( (int) $id );
            if ( ! $user || user_can( $user, 'manage_options' ) ) {
                continue;
            }
            $roles = array_values( (array) $user->roles );
            if ( array( self::AGENT_ROLE ) === $roles ) {
                continue;
            }
            if ( in_array( 'seo_manager', $roles, true ) || in_array( self::AGENT_ROLE, $roles, true ) ) {
                $user->set_role( self::AGENT_ROLE );
            }
        }
    }

    /**
     * Snapshot of which grantable roles hold which caps, for the settings UI.
     *
     * @return array{restricted: bool, roles: array<int, array>}
     */
    public function get_matrix() {
        $roles    = array();
        $wp_roles = wp_roles();
        $counts   = count_users();

        foreach ( self::GRANTABLE_ROLES as $slug ) {
            $role = get_role( $slug );
            if ( ! $role ) {
                continue;
            }
            $edits_others = $role->has_cap( 'edit_others_posts' ) || $role->has_cap( 'edit_others_pages' );
            $roles[]      = array(
                'slug'            => $slug,
                'name'            => isset( $wp_roles->role_names[ $slug ] ) ? translate_user_role( $wp_roles->role_names[ $slug ] ) : ucwords( str_replace( '_', ' ', $slug ) ),
                'manage_seo'      => (bool) $role->has_cap( self::CAP_SEO ),
                'manage_settings' => (bool) $role->has_cap( self::CAP_SETTINGS ),
                // What WordPress already lets the role do, so the screen can
                // say what each level adds.
                'edits_content'   => $role->has_cap( 'edit_posts' ) || $role->has_cap( 'edit_pages' ),
                'edits_others'    => $edits_others,
                // Workspace as it is now: granted, or included by default.
                'workspace'       => $role->has_cap( self::CAP_SETTINGS ) || $role->has_cap( self::CAP_SEO ) || ( ! $this->is_restricted() && $edits_others ),
                'users'           => (int) ( $counts['avail_roles'][ $slug ] ?? 0 ),
            );
        }

        return array(
            'restricted'      => $this->is_restricted(),
            'roles'           => $roles,
            'administrators'  => (int) ( $counts['avail_roles']['administrator'] ?? 0 ),
            'agent_accounts'  => count( get_users( array( 'meta_key' => 'digispot_agent_account', 'fields' => 'ID' ) ) ),
            'new_user_url'    => admin_url( 'user-new.php' ),
            'users_url'       => admin_url( 'users.php' ),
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

    /* ---------------------------------------------------------------------
     * People: add, promote/demote and remove teammates from Team access.
     * Every action is WordPress's own (wp_insert_user, set_role, the core
     * delete/remove screen) behind WordPress's own capabilities, so it
     * behaves exactly like Users → Add New / Change role.
     * ------------------------------------------------------------------ */

    /** Roles listed first in the role picker, most to least access. */
    const ROLE_ORDER = array( 'administrator', 'seo_manager', 'editor', 'shop_manager', 'author', 'contributor', 'subscriber', 'customer' );

    /**
     * The Digispot level a user ends up with, in the words the screen uses.
     *
     * @return string admin|settings|workspace|writer|none
     */
    public static function user_level( WP_User $user ): string {
        if ( user_can( $user, 'manage_options' ) ) {
            return 'admin';
        }
        if ( user_can( $user, self::AREA_SETTINGS ) ) {
            return 'settings';
        }
        if ( user_can( $user, self::AREA_WORKSPACE ) ) {
            return 'workspace';
        }
        if ( ( user_can( $user, 'edit_posts' ) || user_can( $user, 'edit_pages' ) ) && ( ! ( new self() )->is_restricted() ) ) {
            return 'writer';
        }
        return 'none';
    }

    /**
     * Roles the current user may hand out (WordPress's editable roles), in
     * team order, with the Digispot level each one gives.
     */
    public static function assignable_roles(): array {
        if ( ! function_exists( 'get_editable_roles' ) ) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }
        $editable = get_editable_roles();
        $slugs    = array_keys( $editable );
        usort(
            $slugs,
            static function ( $a, $b ) {
                $ia = array_search( $a, self::ROLE_ORDER, true );
                $ib = array_search( $b, self::ROLE_ORDER, true );
                return ( false === $ia ? 99 : $ia ) <=> ( false === $ib ? 99 : $ib );
            }
        );
        $restricted = ( new self() )->is_restricted();
        $out        = array();
        foreach ( $slugs as $slug ) {
            $role = get_role( $slug );
            if ( ! $role ) {
                continue;
            }
            if ( $role->has_cap( 'manage_options' ) ) {
                $level = 'admin';
            } elseif ( $role->has_cap( self::CAP_SETTINGS ) ) {
                $level = 'settings';
            } elseif ( $role->has_cap( self::CAP_SEO ) || ( ! $restricted && ( $role->has_cap( 'edit_others_posts' ) || $role->has_cap( 'edit_others_pages' ) ) ) ) {
                $level = 'workspace';
            } elseif ( ! $restricted && ( $role->has_cap( 'edit_posts' ) || $role->has_cap( 'edit_pages' ) ) ) {
                $level = 'writer';
            } else {
                $level = 'none';
            }
            $out[] = array(
                'slug'  => $slug,
                'name'  => translate_user_role( $editable[ $slug ]['name'] ),
                'level' => $level,
            );
        }
        return $out;
    }

    /** Count of administrators on this site. */
    private static function admin_count(): int {
        return count( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) );
    }

    /** One person as the screen shows them. */
    private static function person( WP_User $user ): array {
        $me      = get_current_user_id();
        $roles   = array_values( $user->roles );
        $names   = wp_roles()->role_names;
        $is_self = (int) $user->ID === $me;
        $agent   = (bool) get_user_meta( $user->ID, 'digispot_agent_account', true );
        $remove  = is_multisite() ? 'remove' : 'delete';
        $can_rm  = ! $is_self && ! $agent && current_user_can( is_multisite() ? 'remove_user' : 'delete_user', $user->ID );
        return array(
            'id'          => (int) $user->ID,
            'name'        => $user->display_name,
            'email'       => $user->user_email,
            'login'       => $user->user_login,
            'avatar'      => get_avatar_url( $user->ID, array( 'size' => 48 ) ),
            'role'        => $roles[0] ?? '',
            'role_name'   => isset( $roles[0], $names[ $roles[0] ] ) ? translate_user_role( $names[ $roles[0] ] ) : __( 'No role', 'digispot-ai' ),
            'level'       => self::user_level( $user ),
            'is_self'     => $is_self,
            'is_agent'    => $agent,
            'can_promote' => ! $is_self && ! $agent && current_user_can( 'promote_user', $user->ID ),
            'edit_url'    => current_user_can( 'edit_user', $user->ID ) ? get_edit_user_link( $user->ID ) : '',
            // WordPress's own confirmation screen: on a single site it asks
            // what to do with the person's posts before deleting them.
            'remove_url'  => $can_rm ? wp_nonce_url( admin_url( 'users.php?action=' . $remove . '&user=' . $user->ID ), 'bulk-users' ) : '',
            'remove_kind' => $remove,
        );
    }

    /** GET /roles/people?search=&level=&page= */
    public static function rest_list_people( WP_REST_Request $request ) {
        $per_page = 20;
        $page     = max( 1, (int) $request->get_param( 'page' ) );
        $args     = array(
            'number'      => $per_page,
            'paged'       => $page,
            'orderby'     => 'display_name',
            'count_total' => true,
            // Team = people who can write or more; subscribers and customers
            // stay in WordPress's Users screen.
            'capability__in' => array( 'edit_posts', 'edit_pages', self::CAP_SEO, self::CAP_SETTINGS ),
        );
        $search = trim( (string) $request->get_param( 'search' ) );
        if ( '' !== $search ) {
            $args['search']         = '*' . $search . '*';
            $args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
        }
        $role = sanitize_key( (string) $request->get_param( 'role' ) );
        if ( '' !== $role ) {
            $args['role'] = $role;
        }
        $query  = new WP_User_Query( $args );
        $people = array_map( array( __CLASS__, 'person' ), $query->get_results() );
        return rest_ensure_response(
            array(
                'people'     => $people,
                'total'      => (int) $query->get_total(),
                'page'       => $page,
                'per_page'   => $per_page,
                'roles'      => self::assignable_roles(),
                'can_create' => current_user_can( 'create_users' ) || ( is_multisite() && current_user_can( 'promote_users' ) ),
                'users_url'  => admin_url( 'users.php' ),
            )
        );
    }

    /** Validate a role the current user is about to hand out. */
    private static function check_role( string $role ) {
        $allowed = wp_list_pluck( self::assignable_roles(), 'slug' );
        if ( ! in_array( $role, $allowed, true ) ) {
            return new WP_Error( 'digispot_role_not_allowed', __( 'You cannot give that role.', 'digispot-ai' ), array( 'status' => 403 ) );
        }
        return true;
    }

    /**
     * POST /roles/people { email, username?, first_name?, last_name?, role, notify? }
     * Adds a teammate. An email already on the network (multisite) is added
     * to this site with the role instead of creating a second account.
     */
    public static function rest_add_person( WP_REST_Request $request ) {
        $email = sanitize_email( (string) $request->get_param( 'email' ) );
        $role  = sanitize_key( (string) $request->get_param( 'role' ) );
        if ( ! is_email( $email ) ) {
            return new WP_Error( 'digispot_bad_email', __( 'Enter a valid email address.', 'digispot-ai' ), array( 'status' => 400 ) );
        }
        $ok = self::check_role( $role );
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }

        $existing = get_user_by( 'email', $email );
        if ( $existing ) {
            if ( is_multisite() && ! is_user_member_of_blog( $existing->ID ) && current_user_can( 'promote_users' ) ) {
                add_user_to_blog( get_current_blog_id(), $existing->ID, $role );
                return rest_ensure_response( array( 'person' => self::person( get_user_by( 'id', $existing->ID ) ), 'created' => false ) );
            }
            return new WP_Error( 'digispot_user_exists', __( 'Someone with this email already has an account. Change their role in the list instead.', 'digispot-ai' ), array( 'status' => 409 ) );
        }
        if ( ! current_user_can( 'create_users' ) ) {
            return new WP_Error( 'digispot_cannot_create', __( 'Only a network administrator can create new accounts on this site. Ask them, or add someone who already has an account.', 'digispot-ai' ), array( 'status' => 403 ) );
        }

        $login = sanitize_user( (string) $request->get_param( 'username' ), true );
        if ( '' === $login ) {
            $login = sanitize_user( strstr( $email, '@', true ), true );
        }
        $base = $login ?: 'user';
        $n    = 1;
        while ( username_exists( $login ) ) {
            $login = $base . ( ++$n );
        }

        $first = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
        $last  = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
        $id    = wp_insert_user(
            array(
                'user_login'   => $login,
                'user_email'   => $email,
                'user_pass'    => wp_generate_password( 24 ),
                'first_name'   => $first,
                'last_name'    => $last,
                'display_name' => trim( $first . ' ' . $last ) ?: $login,
                'role'         => $role,
            )
        );
        if ( is_wp_error( $id ) ) {
            $id->add_data( array( 'status' => 400 ) );
            return $id;
        }
        if ( is_multisite() ) {
            add_user_to_blog( get_current_blog_id(), $id, $role );
        }
        // Same email WordPress sends from Users → Add New: a link to set a password.
        if ( false !== $request->get_param( 'notify' ) ) {
            wp_send_new_user_notifications( $id, 'user' );
        }
        return rest_ensure_response( array( 'person' => self::person( get_user_by( 'id', $id ) ), 'created' => true ) );
    }

    /** POST /roles/people/{id} { role } — promote or demote. */
    public static function rest_change_role( WP_REST_Request $request ) {
        $id   = (int) $request['id'];
        $user = get_user_by( 'id', $id );
        $role = sanitize_key( (string) $request->get_param( 'role' ) );
        if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( $id ) ) ) {
            return new WP_Error( 'digispot_no_user', __( 'That person is not on this site.', 'digispot-ai' ), array( 'status' => 404 ) );
        }
        if ( $id === get_current_user_id() ) {
            return new WP_Error( 'digispot_own_role', __( 'You cannot change your own role. Ask another administrator.', 'digispot-ai' ), array( 'status' => 403 ) );
        }
        if ( get_user_meta( $id, 'digispot_agent_account', true ) ) {
            return new WP_Error( 'digispot_agent_role', __( 'AI agent accounts are managed on the AI Agent screen.', 'digispot-ai' ), array( 'status' => 403 ) );
        }
        if ( ! current_user_can( 'promote_user', $id ) ) {
            return new WP_Error( 'digispot_cannot_promote', __( 'You cannot change this person’s role.', 'digispot-ai' ), array( 'status' => 403 ) );
        }
        $ok = self::check_role( $role );
        if ( is_wp_error( $ok ) ) {
            return $ok;
        }
        if ( in_array( 'administrator', (array) $user->roles, true ) && 'administrator' !== $role && self::admin_count() <= 1 ) {
            return new WP_Error( 'digispot_last_admin', __( 'This is the only administrator. Make someone else an administrator first.', 'digispot-ai' ), array( 'status' => 409 ) );
        }
        $old = (array) $user->roles;
        $user->set_role( $role );
        /** Core fires set_user_role from WP_User::set_role(), so audit plugins see this like any role change. */
        return rest_ensure_response( array( 'person' => self::person( get_user_by( 'id', $id ) ), 'previous' => $old ) );
    }

    /**
     * Uninstall cleanup.
     *
     * - AI agent accounts (user meta digispot_agent_account, made on the AI
     *   Agent screen) are deleted with their application passwords, so no
     *   working agent login outlives the plugin. Anything they authored goes
     *   to the first administrator.
     * - Digispot's two capabilities are removed from every role.
     * - The SEO Manager role is removed only when no one else holds it;
     *   otherwise it stays (without Digispot caps) so those people keep
     *   editing as before instead of being left with no role.
     */
    public static function cleanup() {
        $agents = get_users( array( 'meta_key' => 'digispot_agent_account', 'fields' => 'ID' ) );
        if ( $agents ) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            $admins   = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1, 'orderby' => 'ID' ) );
            $reassign = $admins ? (int) $admins[0] : null;
            foreach ( $agents as $agent_id ) {
                if ( class_exists( 'WP_Application_Passwords' ) ) {
                    WP_Application_Passwords::delete_all_application_passwords( (int) $agent_id );
                }
                wp_delete_user( (int) $agent_id, $reassign );
            }
        }
        foreach ( wp_roles()->roles as $slug => $info ) {
            $role = get_role( $slug );
            if ( $role ) {
                $role->remove_cap( self::CAP_SEO );
                $role->remove_cap( self::CAP_SETTINGS );
            }
        }
        if ( ! get_users( array( 'role' => 'seo_manager', 'fields' => 'ID', 'number' => 1 ) ) ) {
            remove_role( 'seo_manager' );
        }
        remove_role( self::AGENT_ROLE );
        delete_option( 'digispot_roles_restricted' );
        delete_option( 'digispot_seo_manager_role' );
    }
}
