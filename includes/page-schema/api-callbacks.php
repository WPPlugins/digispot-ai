<?php
/**
 * Page Schema REST API Callbacks
 *
 * Handles REST API endpoints for page-level schema management.
 *
 * @package DigiSpot_AI
 * @subpackage Page_Schema
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Get page schema by post ID.
 *
 * GET /wp-json/digispot-ai/v1/page-schema/{post_id}
 *
 * @param WP_REST_Request $request Request object
 * @return WP_REST_Response Response object
 */
function digispot_get_page_schema_callback($request) {
    $post_id = $request->get_param('post_id');

    // Verify post exists
    $post = get_post($post_id);
    if (!$post) {
        return new WP_REST_Response(
            array('error' => 'Post not found'),
            404
        );
    }

    // Get schema config
    $schema_config = Digispot_Page_Schema_Manager::get_page_schema($post_id);

    if (!$schema_config) {
        // Return default config if none exists
        return new WP_REST_Response(
            array(
                'post_id' => $post_id,
                'schema_mode' => 'site_only',
                'schema_type' => null,
                'schema_json' => null,
                'auto_generate' => false
            ),
            200
        );
    }

    return new WP_REST_Response($schema_config, 200);
}

/**
 * Save or update page schema.
 *
 * POST /wp-json/digispot-ai/v1/page-schema/{post_id}
 *
 * @param WP_REST_Request $request Request object
 * @return WP_REST_Response Response object
 */
function digispot_save_page_schema_callback($request) {
    $post_id = $request->get_param('post_id');
    $data = $request->get_json_params();

    // Verify post exists
    $post = get_post($post_id);
    if (!$post) {
        return new WP_REST_Response(
            array('error' => 'Post not found'),
            404
        );
    }

    // Validate schema mode
    $valid_modes = array('site_only', 'site_and_page', 'page_only');
    if (!empty($data['schema_mode']) && !in_array($data['schema_mode'], $valid_modes)) {
        return new WP_REST_Response(
            array('error' => 'Invalid schema mode'),
            400
        );
    }

    // Validate schema JSON if provided
    if (!empty($data['schema_json'])) {
        if (is_string($data['schema_json'])) {
            $decoded = json_decode($data['schema_json'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return new WP_REST_Response(
                    array('error' => 'Invalid JSON schema'),
                    400
                );
            }
            $data['schema_json'] = $decoded;
        }
    }

    // Save schema
    $result = Digispot_Page_Schema_Manager::save_page_schema($post_id, $data);

    if ($result === false) {
        return new WP_REST_Response(
            array('error' => 'Failed to save schema'),
            500
        );
    }

    // Return updated config
    $updated_config = Digispot_Page_Schema_Manager::get_page_schema($post_id);
    return new WP_REST_Response(
        array(
            'success' => true,
            'data' => $updated_config
        ),
        200
    );
}

/**
 * Delete page schema.
 *
 * DELETE /wp-json/digispot-ai/v1/page-schema/{post_id}
 *
 * @param WP_REST_Request $request Request object
 * @return WP_REST_Response Response object
 */
function digispot_delete_page_schema_callback($request) {
    $post_id = $request->get_param('post_id');

    // Verify post exists
    $post = get_post($post_id);
    if (!$post) {
        return new WP_REST_Response(
            array('error' => 'Post not found'),
            404
        );
    }

    // Delete schema
    $result = Digispot_Page_Schema_Manager::delete_page_schema($post_id);

    if ($result === false) {
        return new WP_REST_Response(
            array('error' => 'Failed to delete schema'),
            500
        );
    }

    return new WP_REST_Response(
        array('success' => true, 'message' => 'Schema deleted successfully'),
        200
    );
}

/**
 * Auto-generate schema for a post.
 *
 * GET /wp-json/digispot-ai/v1/page-schema/{post_id}/generate
 *
 * @param WP_REST_Request $request Request object
 * @return WP_REST_Response Response object
 */
function digispot_generate_page_schema_callback($request) {
    $post_id = $request->get_param('post_id');

    // Verify post exists
    $post = get_post($post_id);
    if (!$post) {
        return new WP_REST_Response(
            array('error' => 'Post not found'),
            404
        );
    }

    // Generate schema (optional explicit ?type=Recipe|FAQPage|HowTo|… )
    $requested_type = $request->get_param('type') ? sanitize_text_field($request->get_param('type')) : null;
    $schema = Digispot_Page_Schema_Manager::auto_generate_schema($post_id, $requested_type);

    if (!$schema) {
        return new WP_REST_Response(
            array('error' => 'Failed to generate schema'),
            500
        );
    }

    return new WP_REST_Response(
        array(
            'success' => true,
            'schema' => $schema,
            'schema_type' => $schema['@type']
        ),
        200
    );
}

/**
 * Resolve which schema type a post would use, and explain why.
 *
 * GET /wp-json/digispot-ai/v1/page-schema/{post_id}/resolve-type
 *
 * The editor needs the resolved type *and* its provenance: a dropdown that
 * silently pre-selects "Service" is confusing until it says the site rule chose
 * it. Mirrors the precedence in Digispot_Page_Schema_Manager::auto_generate_schema().
 */
function digispot_resolve_page_schema_type_callback($request) {
    $post_id = $request->get_param('post_id');
    $post    = get_post($post_id);
    if (!$post) {
        return new WP_REST_Response(array('error' => 'Post not found'), 404);
    }

    require_once __DIR__ . '/class-schema-types.php';

    $fields = get_post_meta($post_id, '_digispot_schema_fields', true);
    $fields = is_array($fields) ? $fields : (is_string($fields) ? json_decode($fields, true) : array());
    $fields = is_array($fields) ? $fields : array();

    if (!empty($fields['type'])) {
        $type   = sanitize_text_field($fields['type']);
        $source = 'page';
        $reason = 'Set on this page.';
    } else {
        $template = Digispot_Page_Schema_Manager::resolve_template_type($post);
        if ($template) {
            $type   = $template;
            $source = 'template';
            $reason = 'From a site-wide schema template rule.';
        } else {
            $defaults = array('post' => 'Article', 'page' => 'WebPage', 'product' => 'Product');
            $type     = isset($defaults[$post->post_type]) ? $defaults[$post->post_type] : 'WebPage';
            $source   = 'post_type';
            $reason   = sprintf('Default for the "%s" post type.', $post->post_type);
        }
    }

    // Core types (Article/WebPage/Product) are built from the post itself and
    // have no field spec. Return an empty spec rather than null so a consumer
    // can always read ->required without a type check, and say plainly whether
    // AI fill applies to this type.
    $spec = Digispot_Schema_Types::field_spec($type);

    return new WP_REST_Response(
        array(
            'schema_type'   => $type,
            'source'        => $source,
            'reason'        => $reason,
            'ai_fillable'   => (bool) $spec,
            'field_spec'    => $spec ? $spec : array( 'required' => array(), 'optional' => array(), 'hints' => array() ),
            'fields'        => Digispot_Schema_Types::filter_fields($type, $fields),
        ),
        200
    );
}

/**
 * AI-fill a page's schema fields and build the resulting JSON-LD.
 *
 * POST /wp-json/digispot-ai/v1/page-schema/{post_id}/ai-generate
 * Body: { "type": "FAQPage", "save": false }
 *
 * The model supplies field *values* only; Digispot_Schema_Types builds the
 * markup, so the response shape is ours regardless of what the model returns.
 * Validation problems are reported alongside the schema rather than swallowed —
 * an empty FAQPage is worse than no FAQPage, and the editor must see that.
 */
function digispot_ai_generate_page_schema_callback($request) {
    $post_id = $request->get_param('post_id');
    $post    = get_post($post_id);
    if (!$post) {
        return new WP_REST_Response(array('error' => 'Post not found'), 404);
    }

    require_once __DIR__ . '/class-schema-types.php';
    require_once __DIR__ . '/class-schema-ai-filler.php';

    $type = $request->get_param('type');
    
    if (empty($type)) {
        $type = Digispot_Page_Schema_Manager::resolve_template_type($post);
    } else {
        $type = sanitize_text_field($type);
    }

    if (!$type || !in_array($type, Digispot_Schema_Types::SUPPORTED, true)) {
        return new WP_REST_Response(
            array(
                'error' => 'AI generation requires one of these schema types: '
                    . implode(', ', Digispot_Schema_Types::SUPPORTED),
            ),
            400
        );
    }

    $fields = Digispot_Schema_AI_Filler::fill($post, $type);
    if (is_wp_error($fields)) {
        $status = $fields->get_error_data();
        // Never fall back to 500: some hosts (Hostinger) replace 500 bodies with
        // an HTML error page, which would strip the message the editor needs.
        $status = is_array($status) && !empty($status['status']) ? (int) $status['status'] : 502;
        return new WP_REST_Response(array('error' => $fields->get_error_message()), $status);
    }

    // Existing hand-entered values win over the model's: a regeneration must
    // never silently overwrite what an editor typed. For a repeatable field
    // (FAQ questions, HowTo steps) the whole list is one value, so an editor's
    // single question replaces the model's several rather than merging into
    // them — which is safe but looks like the button did nothing. Report which
    // fields were kept so the UI can say so instead of leaving it a mystery.
    $existing = get_post_meta($post_id, '_digispot_schema_fields', true);
    $existing = is_array($existing) ? $existing : array();
    $kept     = Digispot_Schema_Types::filter_fields($type, $existing);
    $merged   = array_merge($fields, $kept);

    $preserved = array_values(array_intersect(array_keys($kept), array_keys($fields)));

    $schema   = Digispot_Schema_Types::build($type, $post, $merged);
    $problems = Digispot_Schema_Types::validate($schema);

    // Only persist markup Google would accept; a save that ships an empty
    // FAQPage would earn a structured-data penalty, so it is refused.
    $saved = false;
    $save = $request->get_param('save');
    if (!empty($save) && empty($problems)) {
        $merged['type'] = $type;
        update_post_meta($post_id, '_digispot_schema_fields', $merged);

        $existing_config = Digispot_Page_Schema_Manager::get_page_schema($post_id);
        Digispot_Page_Schema_Manager::save_page_schema(
            $post_id,
            array(
                'schema_mode'   => ($existing_config && !empty($existing_config['schema_mode']))
                    ? $existing_config['schema_mode']
                    : 'site_and_page',
                'schema_type'   => $type,
                'schema_json'   => $schema,
                'auto_generate' => false,
            )
        );
        $saved = true;
    }

    return new WP_REST_Response(
        array(
            'success'     => empty($problems),
            'schema_type' => $type,
            'schema'      => $schema,
            'fields'      => $merged,
            'problems'    => $problems,
            'preserved'   => $preserved,
            'saved'       => $saved,
        ),
        200
    );
}

/**
 * List the schema types this plugin can generate.
 *
 * GET /wp-json/digispot-ai/v1/schema-types
 */
function digispot_schema_types_callback($request) {
    require_once __DIR__ . '/class-schema-types.php';
    return new WP_REST_Response(
        array(
            'core'     => array('Article', 'WebPage', 'Product', 'Organization', 'Person', 'LocalBusiness'),
            'extended' => Digispot_Schema_Types::SUPPORTED,
        ),
        200
    );
}

/**
 * Get / set schema template rules (auto-apply a type by post-type/category).
 *
 * GET|POST /wp-json/digispot-ai/v1/schema-templates
 */
function digispot_schema_templates_get_callback($request) {
    return new WP_REST_Response(
        array('rules' => get_option('digispot_schema_templates', array())),
        200
    );
}

function digispot_schema_templates_save_callback($request) {
    require_once __DIR__ . '/class-schema-types.php';
    $body  = $request->get_json_params();
    $rules = isset($body['rules']) && is_array($body['rules']) ? $body['rules'] : array();

    $valid_types = array_merge(
        array('Article', 'WebPage', 'Product'),
        Digispot_Schema_Types::SUPPORTED
    );

    $clean = array();
    foreach ($rules as $rule) {
        if (empty($rule['type']) || !in_array($rule['type'], $valid_types, true)) {
            continue;
        }
        $clean[] = array(
            'type'      => sanitize_text_field($rule['type']),
            'post_type' => isset($rule['post_type']) ? sanitize_key($rule['post_type']) : '',
            'category'  => isset($rule['category']) ? sanitize_title($rule['category']) : '',
        );
    }
    update_option('digispot_schema_templates', $clean, false);

    return new WP_REST_Response(array('success' => true, 'rules' => $clean), 200);
}

/**
 * Get all page schemas with pagination.
 *
 * GET /wp-json/digispot-ai/v1/page-schemas
 *
 * @param WP_REST_Request $request Request object
 * @return WP_REST_Response Response object
 */
function digispot_get_all_page_schemas_callback($request) {
    $page = $request->get_param('page') ?: 1;
    $per_page = $request->get_param('per_page') ?: 20;

    $schemas = Digispot_Page_Schema_Manager::get_all_page_schemas($page, $per_page);
    $total = Digispot_Page_Schema_Manager::get_total_count();

    return new WP_REST_Response(
        array(
            'schemas' => $schemas,
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'total_pages' => ceil($total / $per_page)
        ),
        200
    );
}

/**
 * Permission callback for page schema endpoints.
 *
 * Checks if user can edit posts.
 *
 * @param WP_REST_Request $request Request object
 * @return bool True if user has permission
 */
function digispot_page_schema_permission_callback($request) {
    $post_id = $request->get_param('post_id');

    if (!$post_id) {
        // For list endpoints, just check if user can edit posts
        return current_user_can('edit_posts');
    }

    // Check if user can edit the specific post
    return current_user_can('edit_post', $post_id);
}

/**
 * Register page schema REST API routes.
 *
 * Called from main plugin class.
 */
function digispot_register_page_schema_routes() {
    // Get/Save/Delete page schema by post ID
    register_rest_route('digispot-ai/v1', '/page-schema/(?P<post_id>\d+)', array(
        array(
            'methods' => 'GET',
            'callback' => 'digispot_get_page_schema_callback',
            'permission_callback' => 'digispot_page_schema_permission_callback',
            'args' => array(
                'post_id' => array(
                    'required' => true,
                    'type' => 'integer',
                    'validate_callback' => function($param) {
                        return is_numeric($param);
                    }
                )
            )
        ),
        array(
            'methods' => 'POST',
            'callback' => 'digispot_save_page_schema_callback',
            'permission_callback' => 'digispot_page_schema_permission_callback',
            'args' => array(
                'post_id' => array(
                    'required' => true,
                    'type' => 'integer',
                    'validate_callback' => function($param) {
                        return is_numeric($param);
                    }
                )
            )
        ),
        array(
            'methods' => 'DELETE',
            'callback' => 'digispot_delete_page_schema_callback',
            'permission_callback' => 'digispot_page_schema_permission_callback',
            'args' => array(
                'post_id' => array(
                    'required' => true,
                    'type' => 'integer',
                    'validate_callback' => function($param) {
                        return is_numeric($param);
                    }
                )
            )
        )
    ));

    // Auto-generate schema
    register_rest_route('digispot-ai/v1', '/page-schema/(?P<post_id>\d+)/generate', array(
        'methods' => 'GET',
        'callback' => 'digispot_generate_page_schema_callback',
        'permission_callback' => 'digispot_page_schema_permission_callback',
        'args' => array(
            'post_id' => array(
                'required' => true,
                'type' => 'integer',
                'validate_callback' => function($param) {
                    return is_numeric($param);
                }
            )
        )
    ));

    // Resolve the schema type a post would use, with provenance
    register_rest_route('digispot-ai/v1', '/page-schema/(?P<post_id>\d+)/resolve-type', array(
        'methods' => 'GET',
        'callback' => 'digispot_resolve_page_schema_type_callback',
        'permission_callback' => 'digispot_page_schema_permission_callback',
        'args' => array(
            'post_id' => array(
                'required' => true,
                'type' => 'integer',
                'validate_callback' => function($param) {
                    return is_numeric($param);
                }
            )
        )
    ));

    // AI-fill schema fields for a post
    register_rest_route('digispot-ai/v1', '/page-schema/(?P<post_id>\d+)/ai-generate', array(
        'methods' => 'POST',
        'callback' => 'digispot_ai_generate_page_schema_callback',
        'permission_callback' => 'digispot_page_schema_permission_callback',
        'args' => array(
            'post_id' => array(
                'required' => true,
                'type' => 'integer',
                'validate_callback' => function($param) {
                    return is_numeric($param);
                }
            )
        )
    ));

    // Get all page schemas
    register_rest_route('digispot-ai/v1', '/page-schemas', array(
        'methods' => 'GET',
        'callback' => 'digispot_get_all_page_schemas_callback',
        'permission_callback' => function() {
            return current_user_can('edit_posts');
        },
        'args' => array(
            'page' => array(
                'required' => false,
                'type' => 'integer',
                'default' => 1
            ),
            'per_page' => array(
                'required' => false,
                'type' => 'integer',
                'default' => 20
            )
        )
    ));

    // List generatable schema types
    register_rest_route('digispot-ai/v1', '/schema-types', array(
        'methods' => 'GET',
        'callback' => 'digispot_schema_types_callback',
        'permission_callback' => function() { return current_user_can('edit_posts'); }
    ));

    // Schema template rules (auto-apply a type by post-type/category)
    register_rest_route('digispot-ai/v1', '/schema-templates', array(
        'methods' => 'GET',
        'callback' => 'digispot_schema_templates_get_callback',
        'permission_callback' => function() { return current_user_can('manage_options'); }
    ));
    register_rest_route('digispot-ai/v1', '/schema-templates', array(
        'methods' => 'POST',
        'callback' => 'digispot_schema_templates_save_callback',
        'permission_callback' => function() { return current_user_can('manage_options'); }
    ));
}
