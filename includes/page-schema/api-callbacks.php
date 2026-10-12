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
        array('success' => true, 'message' => __( 'Schema deleted successfully', 'digispot-ai' )),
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
        return new WP_REST_Response(array('error' => __('Post not found', 'digispot-ai')), 404);
    }

    // ?type= asks for another type's auto values (the builder's type picker).
    $requested = $request->get_param('type') ? sanitize_text_field($request->get_param('type')) : null;
    $resolved  = Digispot_Page_Schema_Manager::resolve($post);
    $type      = ($requested && Digispot_Schema_Types::is_known($requested)) ? $requested : $resolved['type'];

    $reasons = array(
        'page'      => __('Set on this page.', 'digispot-ai'),
        'template'  => $resolved['template'] && '' !== $resolved['template']['name']
            /* translators: %s: schema template name */
            ? sprintf(__('From the schema template “%s”.', 'digispot-ai'), $resolved['template']['name'])
            : __('From a site-wide schema template.', 'digispot-ai'),
        /* translators: %s: post type name, e.g. "post" */
        'post_type' => sprintf(__('Default for the “%s” post type.', 'digispot-ai'), $post->post_type),
    );

    // Core types (Article/WebPage/Product) have no AI field spec. Return an
    // empty spec rather than null so a consumer can always read ->required.
    $spec   = Digispot_Schema_Types::field_spec($type);
    $stored = get_post_meta($post->ID, '_digispot_schema_fields', true);
    $stored = is_array($stored) ? $stored : array();

    return new WP_REST_Response(
        array(
            'schema_type'     => $type,
            'resolved_type'   => $resolved['type'],
            'source'          => $resolved['source'],
            'reason'          => isset($reasons[$resolved['source']]) ? $reasons[$resolved['source']] : '',
            'template'        => $resolved['template'] ? array('id' => $resolved['template']['id'], 'name' => $resolved['template']['name']) : null,
            'ai_fillable'     => (bool) $spec,
            'field_spec'      => $spec ? $spec : array('required' => array(), 'optional' => array(), 'hints' => array()),
            'fields'          => Digispot_Schema_Types::filter_fields($type, $stored),
            // Placeholders: what each empty field falls back to (template default, else the post).
            'auto'            => array_merge(
                Digispot_Schema_Types::auto_values($type, $post),
                ($resolved['template'] && $resolved['template']['type'] === $type) ? $resolved['template']['fields'] : array()
            ),
        ),
        200
    );
}

/**
 * Live preview of a page's schema graph with unsaved builder values.
 *
 * POST /wp-json/digispot-ai/v1/page-schema/{post_id}/preview
 * Body: { "type": "Recipe"|"" , "fields": {...}, "mode": "site_and_page", "custom": "{json}"? }
 *
 * Runs the same renderer the front end uses, so the preview is what the
 * page will print. Never writes anything.
 */
function digispot_preview_page_schema_callback($request) {
    $post_id = (int) $request->get_param('post_id');
    if (!get_post($post_id)) {
        return new WP_REST_Response(array('error' => __('Post not found', 'digispot-ai')), 404);
    }
    $body = $request->get_json_params();
    $body = is_array($body) ? $body : array();

    $mode = isset($body['mode']) && in_array($body['mode'], Digispot_Page_Schema_Manager::VALID_MODES, true) ? $body['mode'] : 'site_and_page';
    $type = isset($body['type']) && Digispot_Schema_Types::is_known($body['type']) ? $body['type'] : null;

    $custom = null;
    if (!empty($body['custom'])) {
        $custom = is_array($body['custom']) ? $body['custom'] : json_decode((string) $body['custom'], true);
        if (!is_array($custom)) {
            return new WP_REST_Response(array('error' => __('The custom JSON-LD is not valid JSON.', 'digispot-ai')), 400);
        }
        $custom = Digispot_Page_Schema_Manager::sanitize_schema_json($custom);
    }

    $config = array(
        'post_id'        => $post_id,
        'schema_mode'    => $mode,
        'schema_type'    => $type,
        'schema_json'    => $custom,
        'auto_generate'  => null === $custom,
        'preview_type'   => $type,
        'preview_fields' => isset($body['fields']) && is_array($body['fields']) ? $body['fields'] : array(),
    );

    $html  = Digispot_Schema_Renderer::render_for_post($post_id, $config);
    $graph = null;
    if (preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m)) {
        $graph = json_decode($m[1], true);
    }

    return new WP_REST_Response(
        array(
            'graph'      => $graph,
            'validation' => digispot_schema_validation_report($graph),
        ),
        200
    );
}

/**
 * Validate JSON-LD for Google rich results.
 *
 * POST /wp-json/digispot-ai/v1/schema/validate
 * Body: { "json": "<JSON-LD string>" } or { "json": {...} }
 */
function digispot_validate_schema_callback($request) {
    $body = $request->get_json_params();
    $raw  = is_array($body) && isset($body['json']) ? $body['json'] : null;
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return new WP_REST_Response(
                array(
                    'valid_json' => false,
                    'errors'     => array(
                        /* translators: %s: JSON parser error message */
                        sprintf(__('Not valid JSON: %s', 'digispot-ai'), json_last_error_msg()),
                    ),
                    'warnings'   => array(),
                    'passes'     => array(),
                ),
                200
            );
        }
        $raw = $decoded;
    }
    if (!is_array($raw)) {
        return new WP_REST_Response(array('error' => __('Send the JSON-LD in "json".', 'digispot-ai')), 400);
    }
    return new WP_REST_Response(array_merge(array('valid_json' => true), digispot_schema_validation_report($raw)), 200);
}

/**
 * Errors (block rich results), warnings (recommended properties missing)
 * and passes for a JSON-LD document. Server-side and authoritative; the
 * editor only displays it.
 *
 * @param array|null $schema A node, a list of nodes, or an @graph document.
 * @return array{errors:string[], warnings:string[], passes:string[], types:string[]}
 */
function digispot_schema_validation_report($schema) {
    require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-schema-validator.php';
    $report = array('errors' => array(), 'warnings' => array(), 'passes' => array(), 'types' => array());
    if (!is_array($schema) || empty($schema)) {
        $report['errors'][] = __('No schema is output for this page.', 'digispot-ai');
        return $report;
    }

    $has_context = isset($schema['@context']);
    if (isset($schema['@graph']) && is_array($schema['@graph'])) {
        $nodes = $schema['@graph'];
    } elseif (array_keys($schema) === range(0, count($schema) - 1)) {
        $nodes       = $schema;
        $has_context = !empty($schema[0]['@context']);
    } else {
        $nodes = array($schema);
    }
    if (!$has_context) {
        $report['errors'][] = __('Missing "@context": "https://schema.org".', 'digispot-ai');
    }

    foreach ($nodes as $node) {
        if (!is_array($node)) {
            continue;
        }
        if (empty($node['@type'])) {
            if (!isset($node['@id']) || count($node) > 1) {
                $report['errors'][] = __('A node has no "@type".', 'digispot-ai');
            }
            continue;
        }
        $types = array_filter((array) $node['@type'], 'is_string');
        $report['types'] = array_merge($report['types'], $types);
        $result = Digispot_Schema_Validator::validate_node($node);
        foreach ($result['missing'] as $missing) {
            /* translators: %s: Type.property, e.g. Article.image */
            $report['errors'][] = sprintf(__('%s is required for rich results.', 'digispot-ai'), $missing);
        }
        foreach (Digispot_Schema_Types::validate(array_merge($node, array('@type' => reset($types)))) as $problem) {
            $report['errors'][] = $problem;
        }
        foreach (Digispot_Schema_Validator::validate_recommended(array($node)) as $missing) {
            /* translators: %s: Type.property, e.g. Product.sku */
            $report['warnings'][] = sprintf(__('%s is recommended.', 'digispot-ai'), $missing);
        }
        if ($result['checked_types'] && $result['valid']) {
            foreach ($result['checked_types'] as $type) {
                /* translators: %s: schema type, e.g. Recipe */
                $report['passes'][] = sprintf(__('%s has every required property.', 'digispot-ai'), $type);
            }
        }
    }
    foreach (array('errors', 'warnings', 'passes', 'types') as $key) {
        $report[$key] = array_values(array_unique($report[$key]));
    }
    return $report;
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
        $stored         = is_array($existing) ? $existing : array();
        $merged         = array_merge($stored, $merged);
        $merged['type'] = $type;
        update_post_meta($post_id, '_digispot_schema_fields', $merged);

        // Built from the stored fields on every view (auto_generate), so the
        // page title, dates and image in the markup never go stale.
        $existing_config = Digispot_Page_Schema_Manager::get_page_schema($post_id);
        Digispot_Page_Schema_Manager::save_page_schema(
            $post_id,
            array(
                'schema_mode'   => ($existing_config && !empty($existing_config['schema_mode']))
                    ? $existing_config['schema_mode']
                    : 'site_and_page',
                'schema_type'   => $type,
                'schema_json'   => null,
                'auto_generate' => true,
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
    $types = array();
    foreach (Digispot_Schema_Types::definitions() as $type => $def) {
        if (!in_array($type, Digispot_Schema_Types::assignable(), true)) {
            continue;
        }
        $fields = array();
        foreach ($def['fields'] as $field) {
            unset($field['hint']); // AI prompt text, not UI copy.
            if (isset($field['fields'])) {
                $field['fields'] = array_values($field['fields']);
            }
            $fields[] = $field;
        }
        $types[] = array(
            'type'        => $type,
            'label'       => $def['label'],
            'group'       => $def['group'],
            'rich'        => (bool) $def['rich'],
            'ai_fillable' => in_array($type, Digispot_Schema_Types::SUPPORTED, true),
            'fields'      => $fields,
        );
    }
    return new WP_REST_Response(
        array(
            'types'    => $types,
            // 1.0.0 shape, kept for older clients.
            'core'     => array('Article', 'WebPage', 'Product', 'Organization', 'Person', 'LocalBusiness'),
            'extended' => Digispot_Schema_Types::SUPPORTED,
        ),
        200
    );
}

/**
 * Get / set schema templates (apply a type + default fields by conditions).
 *
 * GET|POST /wp-json/digispot-ai/v1/schema-templates
 */
function digispot_schema_templates_get_callback($request) {
    $rules = Digispot_Schema_Templates::all();
    $data  = array('rules' => $rules, 'choices' => digispot_schema_template_choices());
    if ($request->get_param('counts')) {
        $data['matches'] = Digispot_Schema_Templates::match_counts($rules);
    }
    return new WP_REST_Response($data, 200);
}

function digispot_schema_templates_save_callback($request) {
    $body  = $request->get_json_params();
    $rules = isset($body['rules']) && is_array($body['rules']) ? $body['rules'] : array();
    $clean = Digispot_Schema_Templates::save($rules);

    return new WP_REST_Response(
        array('success' => true, 'rules' => $clean, 'matches' => Digispot_Schema_Templates::match_counts($clean)),
        200
    );
}

/**
 * Post types and terms the template condition pickers offer.
 *
 * @return array{post_types: array, categories: array, tags: array}
 */
function digispot_schema_template_choices() {
    $post_types = array();
    foreach (get_post_types(array('public' => true), 'objects') as $pt) {
        if ('attachment' !== $pt->name) {
            $post_types[] = array('value' => $pt->name, 'label' => $pt->labels->singular_name);
        }
    }
    $terms = function ($taxonomy) {
        $out = array();
        $list = get_terms(array('taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 200, 'orderby' => 'count', 'order' => 'DESC'));
        foreach (is_array($list) ? $list : array() as $term) {
            $out[] = array('value' => $term->slug, 'label' => html_entity_decode($term->name, ENT_QUOTES, 'UTF-8'));
        }
        return $out;
    };
    return array('post_types' => $post_types, 'categories' => $terms('category'), 'tags' => $terms('post_tag'));
}

/**
 * Which template (if any) applies to a post, and why.
 *
 * GET /wp-json/digispot-ai/v1/schema-templates/match/{post_id}
 */
function digispot_schema_templates_match_callback($request) {
    $post = get_post((int) $request->get_param('post_id'));
    if (!$post) {
        return new WP_REST_Response(array('error' => __('Post not found', 'digispot-ai')), 404);
    }
    $resolved = Digispot_Page_Schema_Manager::resolve($post);
    return new WP_REST_Response(
        array(
            'post_id'  => $post->ID,
            'type'     => $resolved['type'],
            'source'   => $resolved['source'],
            'template' => Digispot_Schema_Templates::match($post),
        ),
        200
    );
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
 * With a post_id: the user must be able to edit that post's SEO. Without
 * one (list endpoints): the user needs SEO access.
 *
 * @param WP_REST_Request $request Request object
 * @return bool True if user has permission
 */
function digispot_page_schema_permission_callback($request) {
    $post_id = $request->get_param('post_id');

    if (!$post_id) {
        // List endpoints: SEO access (anyone who can edit a managed post type,
        // unless an admin restricted it).
        return Digispot_Role_Manager::rest_can_manage_seo();
    }

    // Check if user can edit the specific post
    return Digispot_Role_Manager::can_edit_post_seo((int) $post_id);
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

    // Live preview of the page's graph with unsaved builder values
    register_rest_route('digispot-ai/v1', '/page-schema/(?P<post_id>\d+)/preview', array(
        'methods' => 'POST',
        'callback' => 'digispot_preview_page_schema_callback',
        'permission_callback' => 'digispot_page_schema_permission_callback',
        'args' => array(
            'post_id' => array(
                'required' => true,
                'type' => 'integer',
            )
        )
    ));

    // Validate JSON-LD (errors / warnings / passes)
    register_rest_route('digispot-ai/v1', '/schema/validate', array(
        'methods' => 'POST',
        'callback' => 'digispot_validate_schema_callback',
        'permission_callback' => array('Digispot_Role_Manager', 'rest_can_manage_seo')
    ));

    // Which schema template applies to a post
    register_rest_route('digispot-ai/v1', '/schema-templates/match/(?P<post_id>\d+)', array(
        'methods' => 'GET',
        'callback' => 'digispot_schema_templates_match_callback',
        'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' ),
        'args' => array(
            'post_id' => array(
                'required' => true,
                'type' => 'integer',
            )
        )
    ));

    // Get all page schemas
    register_rest_route('digispot-ai/v1', '/page-schemas', array(
        'methods' => 'GET',
        'callback' => 'digispot_get_all_page_schemas_callback',
        'permission_callback' => array('Digispot_Role_Manager', 'rest_can_manage_seo'),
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
        'permission_callback' => array('Digispot_Role_Manager', 'rest_can_manage_seo')
    ));

    // Schema template rules (auto-apply a type by post-type/category)
    register_rest_route('digispot-ai/v1', '/schema-templates', array(
        'methods' => 'GET',
        'callback' => 'digispot_schema_templates_get_callback',
        'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
    ));
    register_rest_route('digispot-ai/v1', '/schema-templates', array(
        'methods' => 'POST',
        'callback' => 'digispot_schema_templates_save_callback',
        'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_settings' )
    ));
}
