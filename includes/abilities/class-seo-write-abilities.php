<?php
/**
 * Digispot SEO change abilities (WordPress Abilities API → MCP): let an AI
 * agent change on-page SEO safely.
 *
 * Every write goes through the fix engine (signed local plan →
 * Digispot_Fix_Executor), so it is validated against the operation
 * whitelist, recorded in the SEO change history as source `agent` with the
 * agent's name, and undoable. Each write supports `dry_run` and returns
 * before/after plus the change-history `batch_id`.
 *
 * Guardrails (Digispot_Agent_Guard) run before any of this; then high-impact
 * changes (canonical, redirects) and, in approval mode, every change are
 * queued as a dry-run preview for the owner to approve
 * (Digispot_Agent_Approvals). The group is not shared until the owner turns
 * it on. Robots.txt edits and Cloud fix plans are deliberately not exposed.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Seo_Write_Abilities {

	const CATEGORY = 'digispot-seo-changes';

	/** update-page-seo fields → high impact? */
	const PAGE_FIELDS = array(
		'meta_title'       => false,
		'meta_description' => false,
		'focus_keyword'    => false,
		'h1'               => false,
		'canonical'        => true,
		'robots'           => true,
	);

	public static function init() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/update-page-seo', array( __CLASS__, 'apply_page_seo' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/set-image-alt', array( __CLASS__, 'apply_image_alt' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/set-content-image-alt', array( __CLASS__, 'apply_content_image_alt' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/add-internal-link', array( __CLASS__, 'apply_internal_link' ), array( __CLASS__, 'preview_internal_link' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/update-site-schema', array( __CLASS__, 'apply_update_site_schema' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/update-post-content', array( __CLASS__, 'apply_update_post_content' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/update-page-schema', array( __CLASS__, 'apply_page_schema' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/optimize-lcp', array( __CLASS__, 'apply_optimize_lcp' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/set-search-visibility', array( __CLASS__, 'apply_set_search_visibility' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/update-internal-link', array( __CLASS__, 'apply_update_internal_link' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/update-site-seo-settings', array( __CLASS__, 'apply_update_site_seo_settings' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/track-keywords', array( __CLASS__, 'apply_track_keywords' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/create-redirect', array( __CLASS__, 'apply_redirect' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/undo-change', array( __CLASS__, 'apply_undo' ), false ); // Undo has its own conflict check.
		Digispot_Agent_Approvals::register_applier( 'digispot/update-pages-seo', array( __CLASS__, 'apply_pages_seo' ) );
		Digispot_Agent_Approvals::register_applier( 'digispot/delete-redirect', array( __CLASS__, 'apply_delete_redirect' ) );
	}

	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'SEO changes', 'digispot-ai' ),
				'description' => __( 'Change page SEO titles, descriptions, focus keywords, H1s, canonicals, image alt text and redirects (one page or many at once), re-audit a page or the whole site, and undo changes. Every change is logged with before/after and can be undone.', 'digispot-ai' ),
			)
		);
	}

	private static function dry_run_prop() {
		return array( 'type' => 'boolean', 'default' => false, 'description' => 'Preview the change without saving it.' );
	}

	public static function register() {
		$post_id = array( 'type' => 'integer', 'minimum' => 1, 'description' => 'WordPress post or page ID.' );
		$defs    = array(
			'update-page-seo' => array(
				'label'       => __( 'Update page SEO', 'digispot-ai' ),
				'description' => 'Change one page\'s SEO fields: meta_title, meta_description, focus_keyword, h1, canonical, robots. Send only the fields to change. Call page-dossier (or audit-page and search-page-queries) first so the new copy keeps what already ranks. robots sets the page\'s indexing ("noindex,follow" keeps it out of Google; "" returns it to the site default); check search-page-queries first, a page that earns clicks should rarely be noindexed. Canonical and robots changes always wait for the site owner\'s approval. Returns before/after per field and a batch_id you can pass to undo-change.',
				'props'       => array(
					'post_id'          => $post_id,
					'meta_title'       => array( 'type' => 'string', 'maxLength' => 200 ),
					'meta_description' => array( 'type' => 'string', 'maxLength' => 400 ),
					'focus_keyword'    => array( 'type' => 'string', 'maxLength' => 100 ),
					'h1'               => array( 'type' => 'string', 'maxLength' => 200 ),
					'canonical'        => array( 'type' => 'string', 'format' => 'uri', 'maxLength' => 2000 ),
					'robots'           => array( 'type' => 'string', 'enum' => array( '', 'index,follow', 'noindex,follow', 'index,nofollow', 'noindex,nofollow' ) ),
					'dry_run'          => self::dry_run_prop(),
				),
				'required'    => array( 'post_id' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					return Digispot_Role_Manager::can_edit_post_seo( (int) ( $input['post_id'] ?? 0 ) );
				},
				'execute'     => static function ( $input ) {
					$fields = array_intersect_key( $input, self::PAGE_FIELDS );
					if ( ! $fields ) {
						return new WP_Error( 'digispot_no_fields', __( 'Send at least one field to change.', 'digispot-ai' ), array( 'status' => 400 ) );
					}
					return self::guarded( 'digispot/update-page-seo', $input, (bool) array_filter( array_intersect_key( self::PAGE_FIELDS, $fields ) ), array( __CLASS__, 'apply_page_seo' ) );
				},
			),
			'update-pages-seo' => array(
				'label'       => __( 'Update SEO on several pages', 'digispot-ai' ),
				'description' => 'Apply one fix plan across up to 50 pages in one go: pages is a list of {post_id, meta_title?, meta_description?, focus_keyword?, h1?}. Everything is one change batch (one approval in approval mode, one batch_id to undo). Use for site-wide fixes found with audit-pages-by-issue, e.g. missing meta descriptions. Canonicals are not accepted here; use update-page-seo.',
				'props'       => array(
					'pages'   => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => 50,
						'items'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'post_id'          => $post_id,
								'meta_title'       => array( 'type' => 'string', 'maxLength' => 200 ),
								'meta_description' => array( 'type' => 'string', 'maxLength' => 400 ),
								'focus_keyword'    => array( 'type' => 'string', 'maxLength' => 100 ),
								'h1'               => array( 'type' => 'string', 'maxLength' => 200 ),
							),
							'required'             => array( 'post_id' ),
							'additionalProperties' => false,
						),
					),
					'dry_run' => self::dry_run_prop(),
				),
				'required'    => array( 'pages' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					foreach ( (array) ( $input['pages'] ?? array() ) as $page ) {
						if ( ! Digispot_Role_Manager::can_edit_post_seo( (int) ( $page['post_id'] ?? 0 ) ) ) {
							return false;
						}
					}
					return ! empty( $input['pages'] );
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/update-pages-seo', $input, false, array( __CLASS__, 'apply_pages_seo' ) );
				},
			),
			'delete-redirect'  => array(
				'label'       => __( 'Delete a redirect', 'digispot-ai' ),
				'description' => 'Delete one redirect by redirect_id (from the redirects list). Only for a redirect that should not exist: a duplicate, a loop, or one whose source page is live again. Deleting alone makes the old address answer 404: to fix a chain (A to B to C) or a redirect to a missing page, delete it and then create-redirect the same source straight to the final live page, so the old address keeps its visitors and links. Needs Full access (not SEO auditor): if this tool returns digispot_agent_needs_admin, tell the owner to set Account access to Full access under Digispot AI → AI Agent → Activity → Connected apps, then retry. Always waits for the site owner\'s approval; can be undone with undo-change.',
				'props'       => array(
					'redirect_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'dry_run'     => self::dry_run_prop(),
				),
				'required'    => array( 'redirect_id' ),
				'write'       => true,
				'permission'  => static function () {
					return Digispot_Mcp_Access::settings_tool_permission();
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/delete-redirect', $input, true, array( __CLASS__, 'apply_delete_redirect' ) );
				},
			),
			'run-site-audit'   => array(
				'label'       => __( 'Audit the whole site', 'digispot-ai' ),
				'description' => 'Queue a fresh SEO audit of every published post and page, plus the site health checks. Runs in the background; check audit-pages or audit-issues a few minutes later. Changes nothing on the site.',
				'props'       => array(),
				'required'    => array(),
				'write'       => false,
				'permission'  => static function () {
					return Digispot_Role_Manager::rest_can_use_workspace();
				},
				'execute'     => static function () {
					// A full re-audit re-scores every page: once per 15 minutes is plenty
					// for an agent, and keeps a looping one from flooding the queue.
					$wait = (int) get_transient( 'digispot_agent_site_audit' ) - time();
					if ( $wait > 0 ) {
						return new WP_Error(
							'digispot_site_audit_recent',
							/* translators: %d: minutes */
							sprintf( __( 'A site audit was started a few minutes ago and is still running. Check audit-pages for progress, or try again in %d minutes.', 'digispot-ai' ), (int) ceil( $wait / 60 ) ),
							array( 'status' => 429 )
						);
					}
					set_transient( 'digispot_agent_site_audit', time() + 15 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS );
					return self::dispatch( 'POST', '/seo-audit/trigger-site', array() );
				},
			),
			'set-image-alt'   => array(
				'label'       => __( 'Set image alt text', 'digispot-ai' ),
				'description' => 'Set the alt text of one media-library image (attachment_id). Describe what the image shows in under 125 characters; include the page topic only when it fits naturally.',
				'props'       => array(
					'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'alt'           => array( 'type' => 'string', 'maxLength' => 250 ),
					'dry_run'       => self::dry_run_prop(),
				),
				'required'    => array( 'attachment_id', 'alt' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					return current_user_can( 'edit_post', (int) ( $input['attachment_id'] ?? 0 ) ) && Digispot_Role_Manager::can_use_seo_tools();
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/set-image-alt', $input, false, array( __CLASS__, 'apply_image_alt' ) );
				},
			),
			'set-content-image-alt' => array(
				'label'       => __( 'Set alt text of an image in a page', 'digispot-ai' ),
				'description' => 'Set the alt text of an image written into one page\'s content (an <img> that is not a media-library image, so set-image-alt cannot reach it). Give post_id and the image src exactly as page-images lists it; every copy of that image in the page gets the alt. Describe what the image shows in under 125 characters. Only for pages edited in the WordPress editor. Changes page content, so it always waits for the site owner\'s approval; undoable.',
				'props'       => array(
					'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'src'     => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000 ),
					'alt'     => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 250 ),
					'dry_run' => self::dry_run_prop(),
				),
				'required'    => array( 'post_id', 'src', 'alt' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					return Digispot_Role_Manager::can_edit_post_seo( (int) ( $input['post_id'] ?? 0 ) );
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/set-content-image-alt', $input, true, array( __CLASS__, 'apply_content_image_alt' ) );
				},
			),
			'create-redirect' => array(
				'label'       => __( 'Create a redirect', 'digispot-ai' ),
				'description' => 'Create a redirect from a path on this site (source, e.g. /old-page/) to a target URL. type 301 (permanent, default), 302 or 307. Optional starts_at / ends_at (ISO 8601; without a time zone the site\'s is used) limit when it applies; use 302 when it ends. Optional group labels it. Existing redirects that point at source are re-pointed straight to target so visitors skip a hop; the preview lists them and one undo-change reverts all of it. Fails if source already has a redirect. Needs Full access (not SEO auditor): if this tool returns digispot_agent_needs_admin, tell the owner to set Account access to Full access under Digispot AI → AI Agent → Activity → Connected apps, then retry. Always waits for the site owner\'s approval.',
				'props'       => array(
					'source'    => array( 'type' => 'string', 'maxLength' => 500 ),
					'target'    => array( 'type' => 'string', 'maxLength' => 2000 ),
					'type'      => array( 'type' => 'integer', 'enum' => array( 301, 302, 307 ), 'default' => 301 ),
					'starts_at' => array( 'type' => 'string', 'maxLength' => 40 ),
					'ends_at'   => array( 'type' => 'string', 'maxLength' => 40 ),
					'group'     => array( 'type' => 'string', 'maxLength' => 60 ),
					'dry_run' => self::dry_run_prop(),
				),
				'required'    => array( 'source', 'target' ),
				'write'       => true,
				'permission'  => static function () {
					return Digispot_Mcp_Access::settings_tool_permission();
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/create-redirect', $input, true, array( __CLASS__, 'apply_redirect' ) );
				},
			),
			'add-internal-link' => array(
				'label'       => __( 'Add an internal link', 'digispot-ai' ),
				'description' => 'Link one page to another: in the source page (source_id), turn anchor (words inside sentence) into a link to target_id. sentence must be on the source page exactly as it reads: take source_id, target_id, anchor and sentence from a link-suggestions row, or a sentence from get-page-content. The site-graph tools name pages to link but their anchors are topic phrases, not text on the page. dry_run runs every check the insert makes (sentence present, not already linked, page editable). Changes page content, so it always waits for the site owner\'s approval; undo with undo-change.',
				'props'       => array(
					'source_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'target_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'anchor'    => array( 'type' => 'string', 'minLength' => 2, 'maxLength' => 120 ),
					'sentence'  => array( 'type' => 'string', 'minLength' => 2, 'maxLength' => 1000 ),
					'dry_run'   => self::dry_run_prop(),
				),
				'required'    => array( 'source_id', 'target_id', 'anchor', 'sentence' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					// The target must be readable too: its title and URL go into the preview.
					return current_user_can( 'edit_post', (int) ( $input['source_id'] ?? 0 ) ) && current_user_can( 'read_post', (int) ( $input['target_id'] ?? 0 ) ) && Digispot_Role_Manager::can_use_seo_tools();
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/add-internal-link', $input, true, array( __CLASS__, 'apply_internal_link' ), array( __CLASS__, 'preview_internal_link' ) );
				},
			),
			'update-site-schema' => array(
				'label'       => __( 'Update site schema', 'digispot-ai' ),
				'description' => 'Set the site-wide Organization entity (Site & Branding) that every page\'s structured data points to: organization_name, and optionally logo_url (an image address) and description. Fields left out keep their saved value. Refused when the site entity comes from a Local SEO location or imported schema (change those on the Site & Branding screen). Needs Full access (not SEO auditor): if digispot_agent_needs_admin is returned, ask the owner to set Account access to Full access under Digispot AI → AI Agent → Activity → Connected apps. Site-wide, so it always waits for the site owner\'s approval; logged in the change history and undoable.',
				'props'       => array(
					'organization_name' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ),
					'logo_url'          => array( 'type' => 'string', 'maxLength' => 1000 ),
					'description'       => array( 'type' => 'string', 'maxLength' => 2000 ),
					'dry_run'           => self::dry_run_prop(),
				),
				'required'    => array( 'organization_name' ),
				'write'       => true,
				'permission'  => static function () {
					return Digispot_Mcp_Access::settings_tool_permission();
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/update-site-schema', $input, true, array( __CLASS__, 'apply_update_site_schema' ) );
				},
			),
			'update-post-content' => array(
				'label'       => __( 'Update post content', 'digispot-ai' ),
				'description' => 'Replace the whole content of a post or page (html_content) to fix structure such as duplicate H1s or broken HTML, or to work a phrase into the copy. Read it first with get-page-content: edit its raw_content (keeping the block markup <!-- wp:... --> of block-editor pages) and send its content_hash as base_hash, so the change is refused if the page was edited since. Only for pages edited in the WordPress editor (get-page-content says editable). Prefer smaller tools (update-page-seo h1, update-internal-link, add-internal-link) when they fit. Run it with dry_run first: content_checks lists what the edit removes (links, headings, blocks, images, shortcodes, text) with a risk of none, review or high; put back anything you did not mean to remove. The site owner sees the same warnings when approving. Saves a revision, is logged in the change history and undoable, and always waits for the site owner\'s approval.',
				'props'       => array(
					'post_id'      => array( 'type' => 'integer', 'minimum' => 1 ),
					'html_content' => array( 'type' => 'string', 'minLength' => 1 ),
					'base_hash'    => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$', 'description' => 'content_hash from get-page-content.' ),
					'dry_run'      => self::dry_run_prop(),
				),
				'required'    => array( 'post_id', 'html_content' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					return current_user_can( 'edit_post', (int) ( $input['post_id'] ?? 0 ) );
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/update-post-content', $input, true, array( __CLASS__, 'apply_update_post_content' ) );
				},
			),
			'update-page-schema' => array(
				'label'       => __( 'Update page schema', 'digispot-ai' ),
				'description' => 'Add or update structured data (JSON-LD) on a specific page. Use for Article, FAQPage, Product, Recipe or LocalBusiness schema that matches what the page visibly shows (Google shows FAQ rich results only for a few authoritative sites and no longer shows HowTo results, but the markup still helps machines read the page). Changes page SEO, so it always waits for the site owner\'s approval.',
				'props'       => array(
					'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'schema'  => array( 'type' => 'string', 'minLength' => 2 ),
					'dry_run' => self::dry_run_prop(),
				),
				'required'    => array( 'post_id', 'schema' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					return Digispot_Role_Manager::can_edit_post_seo( (int) ( $input['post_id'] ?? 0 ) );
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/update-page-schema', $input, true, array( __CLASS__, 'apply_page_schema' ) );
				},
			),
			'optimize-lcp'    => array(
				'label'       => __( 'Optimize LCP Image', 'digispot-ai' ),
				'description' => 'Flag an image as the Largest Contentful Paint (LCP) element for a page. This will inject fetchpriority="high" or a preload header to speed up load time. Provide post_id, and either attachment_id (media library) or url (external image).',
				'props'       => array(
					'post_id'       => array( 'type' => 'integer', 'minimum' => 1 ),
					'attachment_id' => array( 'type' => 'integer' ),
					'url'           => array( 'type' => 'string', 'maxLength' => 1000 ),
					'type'          => array( 'type' => 'string', 'enum' => array( 'img', 'css' ), 'default' => 'img' ),
					'source'        => array( 'type' => 'string', 'enum' => array( 'media', 'external' ), 'default' => 'media' ),
					'dry_run'       => self::dry_run_prop(),
				),
				'required'    => array( 'post_id' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					return Digispot_Role_Manager::can_edit_post_seo( (int) ( $input['post_id'] ?? 0 ) );
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/optimize-lcp', $input, true, array( __CLASS__, 'apply_optimize_lcp' ) );
				},
			),
			'set-search-visibility' => array(
				'label'       => __( 'Allow search engines', 'digispot-ai' ),
				'description' => 'Turn off WordPress\'s "Discourage search engines from indexing this site" setting so the site can be indexed again (pass is_indexed true). Turning indexing off is not offered: that is a deliberate choice the owner makes in Settings > Reading. Needs Full access. Site-wide, so it always waits for the site owner\'s approval; undoable.',
				'props'       => array(
					'is_indexed' => array( 'type' => 'boolean', 'description' => 'Must be true: allow search engines to index the site.' ),
					'dry_run'    => self::dry_run_prop(),
				),
				'required'    => array( 'is_indexed' ),
				'write'       => true,
				'permission'  => static function () {
					return self::can_change_site();
				},
				'execute'     => static function ( $input ) {
					if ( empty( $input['is_indexed'] ) ) {
						return new WP_Error( 'digispot_visibility_off', __( 'Only allowing search engines is supported. Discouraging search engines is changed in Settings > Reading.', 'digispot-ai' ), array( 'status' => 400 ) );
					}
					return self::guarded( 'digispot/set-search-visibility', $input, true, array( __CLASS__, 'apply_set_search_visibility' ) );
				},
			),
			'update-internal-link' => array(
				'label'       => __( 'Update a link', 'digispot-ai' ),
				'description' => 'Change an existing link in a page\'s content (see get-links): identify it by old_url and/or old_anchor (exact anchor text), and give new_url and/or new_anchor. Every identical copy of that link on the page is updated. Changes page content, so it always waits for the site owner\'s approval; undoable.',
				'props'       => array(
					'post_id'    => array( 'type' => 'integer', 'minimum' => 1 ),
					'old_url'    => array( 'type' => 'string', 'maxLength' => 2000 ),
					'old_anchor' => array( 'type' => 'string', 'maxLength' => 500 ),
					'new_url'    => array( 'type' => 'string', 'maxLength' => 2000 ),
					'new_anchor' => array( 'type' => 'string', 'maxLength' => 500 ),
					'dry_run'    => self::dry_run_prop(),
				),
				'required'    => array( 'post_id' ),
				'write'       => true,
				'permission'  => static function ( $input ) {
					return current_user_can( 'edit_post', (int) ( $input['post_id'] ?? 0 ) );
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/update-internal-link', $input, true, array( __CLASS__, 'apply_update_internal_link' ) );
				},
			),
			'update-site-seo-settings' => array(
				'label'       => __( 'Update Titles & meta settings', 'digispot-ai' ),
				'description' => 'Change the site-wide Titles & meta settings (see get-site-seo-settings). titles_meta = { "separator"?: one of the listed separators, "types"?: { "<page type id, e.g. pt_post, tax_category, home>": { "title"?, "description"?, "noindex"?, "nofollow"? } } }. Only the fields sent change; templates are cleaned to plain single-line text with %variables%. Needs Full access (not SEO auditor). Affects every page of that type, so it always waits for the site owner\'s approval; undoable.',
				'props'       => array(
					'titles_meta' => array(
						'type'                 => 'object',
						'properties'           => array(
							'separator' => array( 'type' => 'string' ),
							'types'     => array( 'type' => 'object', 'additionalProperties' => array( 'type' => 'object' ) ),
						),
						'additionalProperties' => false,
					),
					'dry_run'     => self::dry_run_prop(),
				),
				'required'    => array( 'titles_meta' ),
				'write'       => true,
				'permission'  => static function () {
					return self::can_change_site();
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/update-site-seo-settings', $input, true, array( __CLASS__, 'apply_update_site_seo_settings' ) );
				},
			),
			'track-keywords'  => array(
				'label'       => __( 'Track keywords', 'digispot-ai' ),
				'description' => 'Add keywords (1-50) to the tracked keywords list so their Google position, clicks and changes are followed over time (see tracked-keywords). Changes nothing on the site\'s pages.',
				'props'       => array(
					'keywords' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 120 ), 'minItems' => 1, 'maxItems' => 50 ),
					'dry_run'  => self::dry_run_prop(),
				),
				'required'    => array( 'keywords' ),
				'write'       => true,
				'permission'  => static function () {
					return function_exists( 'digispot_tracked_can_write' ) && digispot_tracked_can_write();
				},
				'execute'     => static function ( $input ) {
					return self::guarded( 'digispot/track-keywords', $input, false, array( __CLASS__, 'apply_track_keywords' ) );
				},
			),
			'undo-change'     => array(
				'label'       => __( 'Undo an SEO change', 'digispot-ai' ),
				'description' => 'Undo one change (change_id from list-changes) or every change of one save (batch_id, as returned by a write). Refuses when the field changed again since, unless force is true.',
				'props'       => array(
					'change_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'batch_id'  => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9._:-]{1,64}$' ),
					'force'     => array( 'type' => 'boolean', 'default' => false ),
				),
				'required'    => array(),
				'write'       => true,
				'permission'  => static function () {
					return Digispot_Fix_Log_Rest::can_undo_any();
				},
				'execute'     => static function ( $input ) {
					if ( empty( $input['change_id'] ) && empty( $input['batch_id'] ) ) {
						return new WP_Error( 'digispot_undo_target', __( 'Give a change_id or a batch_id.', 'digispot-ai' ), array( 'status' => 400 ) );
					}
					return self::guarded( 'digispot/undo-change', $input, self::undo_is_high_impact( $input ), array( __CLASS__, 'apply_undo' ), array( __CLASS__, 'preview_undo' ) );
				},
			),
			'list-changes'    => array(
				'label'       => __( 'SEO change history', 'digispot-ai' ),
				'description' => 'Recorded SEO changes, newest first, with who made them (source: editor, ai, fix, agent, import…), before/after and whether they can be undone. Filter by post_id, source, status or batch_id.',
				'props'       => array(
					'post_id'  => $post_id,
					'source'   => array( 'type' => 'string', 'enum' => Digispot_Fix_Log_Recorder::SOURCES ),
					'status'   => array( 'type' => 'string', 'enum' => array( 'applied', 'undone' ) ),
					'batch_id' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9._:-]{1,64}$' ),
					'page'     => array( 'type' => 'integer', 'minimum' => 1 ),
					'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ),
				),
				'required'    => array(),
				'write'       => false,
				'permission'  => static function ( $input ) {
					$id = (int) ( $input['post_id'] ?? 0 );
					return $id ? Digispot_Role_Manager::can_edit_post_seo( $id ) : Digispot_Role_Manager::rest_can_manage_seo();
				},
				'execute'     => static function ( $input ) {
					$query = array_intersect_key( $input, array_flip( array( 'source', 'status', 'batch_id', 'page', 'per_page' ) ) );
					if ( ! empty( $input['post_id'] ) ) {
						$query['object_type'] = 'post';
						$query['object_id']   = (int) $input['post_id'];
					}
					return self::dispatch( 'GET', '/changes', $query );
				},
			),
			'run-page-audit'  => array(
				'label'       => __( 'Re-audit a page', 'digispot-ai' ),
				'description' => 'Run the Digispot SEO audit on one page now (post_id) and compare it with the previous audit: verdict (improved, unchanged, regressed, mixed or first_audit), score before and after, issues fixed, new_issues (problems the last change introduced) and still_open, plus site_effects on other pages (same meta title, description or focus keyword elsewhere, where the canonical points, pages that name this one as canonical). refresh_cache (default true) clears the page in the supported page caches first so the audit reads the current page. Call it after every change; if new_issues or site_effects warnings appear, fix them or undo the change.',
				'props'       => array(
					'post_id'       => $post_id,
					'refresh_cache' => array( 'type' => 'boolean', 'default' => true, 'description' => 'Clear the page in the supported page caches before auditing.' ),
				),
				'required'    => array( 'post_id' ),
				'write'       => false,
				'permission'  => static function ( $input ) {
					return Digispot_Role_Manager::can_edit_post_seo( (int) ( $input['post_id'] ?? 0 ) );
				},
				'execute'     => static function ( $input ) {
					$id = (int) $input['post_id'];
					if ( ! get_post( $id ) ) {
						return new WP_Error( 'digispot_post_missing', __( 'No post or page with that ID.', 'digispot-ai' ), array( 'status' => 404 ) );
					}
					$out = Digispot_Page_Inspector::reaudit( $id, ! isset( $input['refresh_cache'] ) || ! empty( $input['refresh_cache'] ) );
					return is_wp_error( $out ) ? $out : Digispot_Data_Abilities::cap( $out );
				},
			),
			'get-approval-status' => array(
				'label'       => __( 'Approval status', 'digispot-ai' ),
				'description' => 'What happened to changes you queued for the site owner\'s approval. Give approval_id (from a write that answered pending_approval) for one request, or nothing for your 20 most recent. Each has status pending, approved (applied; batch_id undoes it), rejected, failed (error says why) or expired, with a plain message. Do not queue the same change again while it is pending.',
				'props'       => array(
					'approval_id' => array( 'type' => 'integer', 'minimum' => 1 ),
				),
				'required'    => array(),
				'write'       => false,
				'permission'  => static function () {
					return current_user_can( 'edit_posts' );
				},
				'execute'     => static function ( $input ) {
					return Digispot_Agent_Approvals::status_for_caller( (int) ( $input['approval_id'] ?? 0 ) );
				},
			),
		);

		foreach ( $defs as $slug => $d ) {
			$name = 'digispot/' . $slug;
			Digispot_Mcp_Access::register_cap( $name, 'edit_posts' );
			$input = array(
				'type'                 => 'object',
				'properties'           => $d['props'] ? $d['props'] : new stdClass(),
				'additionalProperties' => false,
			);
			if ( $d['required'] ) {
				$input['required'] = $d['required'];
			} else {
				$input['default'] = array();
			}
			$props      = $d['props'];
			$permission = $d['permission'];
			$execute    = $d['execute'];
			wp_register_ability(
				$name,
				array(
					'label'               => $d['label'],
					'description'         => $d['description'],
					'category'            => self::CATEGORY,
					'input_schema'        => $input,
					'output_schema'       => array( 'type' => 'object', 'additionalProperties' => true ),
					'execute_callback'    => static function ( $args = array() ) use ( $name, $execute, $props ) {
						$guard = Digispot_Agent_Guard::enforce( $name, $args );
						if ( is_wp_error( $guard ) ) {
							return $guard;
						}
						return $execute( array_intersect_key( is_array( $args ) ? $args : array(), $props ) );
					},
					'permission_callback' => static function ( $args = array() ) use ( $permission ) {
						$allowed = Digispot_Mcp_Access::allows( self::CATEGORY, 'edit_posts' );
						if ( true !== $allowed ) {
							return $allowed;
						}
						$ok = $permission( is_array( $args ) ? $args : array() );
						// Pass WP_Error through so agents see how to fix a refusal (e.g. need Administrator).
						if ( is_wp_error( $ok ) || true === $ok ) {
							return $ok;
						}
						return (bool) $ok;
					},
					'meta'                => array(
						'annotations'  => array(
							'readonly'    => ! $d['write'],
							// MCP destructiveHint: apps (ChatGPT, Claude) ask before running these. They can
							// remove a redirect, take a page out of search or rewrite content; still undoable.
							'destructive' => in_array( $name, array( 'digispot/delete-redirect', 'digispot/set-search-visibility', 'digispot/update-post-content' ), true ),
							'idempotent'  => ! $d['write'],
						),
						'show_in_rest' => true,
						'mcp'          => array( 'public' => Digispot_Mcp_Access::group_enabled( self::CATEGORY ) ),
					),
				)
			);
		}
	}

	/**
	 * Preview, then queue or apply.
	 *
	 * @param string        $ability     Ability name.
	 * @param array         $input       Input.
	 * @param bool          $high_impact Always needs approval.
	 * @param callable      $apply       Applier: array $args → array|WP_Error.
	 * @param callable|null $preview     Preview builder (default: $apply with dry_run).
	 */
	private static function guarded( $ability, array $input, $high_impact, callable $apply, $preview = null ) {
		$dry_run = ! empty( $input['dry_run'] );
		$queue   = $dry_run ? '' : Digispot_Agent_Guard::needs_approval( $high_impact );
		if ( '' === $queue ) {
			return call_user_func( $apply, $input );
		}
		$shown = $preview ? call_user_func( $preview, $input ) : call_user_func( $apply, array_merge( $input, array( 'dry_run' => true ) ) );
		if ( is_wp_error( $shown ) ) {
			return $shown;
		}
		return Digispot_Agent_Approvals::queue( $ability, $input, $shown, $queue );
	}

	/* ------------------------------------------------------------- appliers */

	/** The fix engine is not loaded on most requests. */
	private static function load_fix_engine() {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fixplan-builder.php';
	}

	/** Run fix entries through the signed-plan pipeline. */
	private static function run_fixes( array $entries, $dry_run ) {
		self::load_fix_engine();
		$plan = Digispot_FixPlan::from_array( Digispot_FixPlan_Builder::build_and_sign( $entries ) );
		if ( is_wp_error( $plan ) ) {
			$plan->add_data( array( 'status' => 422 ) );
			return $plan;
		}
		// Label the change history as the agent's unless a caller (approval) already did.
		$context = Digispot_Fix_Log_Recorder::in_context() ? array() : array( 'source' => 'agent', 'agent' => self::agent_name() );
		$outcome = Digispot_Fix_Log_Recorder::run(
			$context,
			static function () use ( $plan, $dry_run ) {
				return ( new Digispot_Fix_Executor() )->execute_plan( $plan, $dry_run );
			}
		);
		$failed  = array_filter(
			$outcome['results'],
			static function ( $r ) {
				return ! in_array( $r['status'], array( 'applied', 'skipped' ), true );
			}
		);
		$results = array_map(
			static function ( $r ) {
				return array_intersect_key( $r, array_flip( array( 'operation', 'post_id', 'status', 'message', 'before', 'after', 'verified', 'repointed' ) ) );
			},
			$outcome['results']
		);
		return array(
			'success'  => ! $failed,
			'dry_run'  => (bool) $dry_run,
			'batch_id' => $dry_run ? '' : $outcome['fix_plan_id'],
			'results'  => $results,
			'undo'     => $dry_run ? '' : 'Call undo-change with this batch_id to revert.',
		);
	}

	private static function agent_name() {
		$agent = Digispot_Agent_Guard::agent();
		return $agent ? $agent['name'] : '';
	}

	/** @param array $args post_id + fields (+ dry_run). */
	public static function apply_page_seo( array $args ) {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		if ( ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
			return new WP_Error( 'digispot_forbidden', __( 'You cannot edit this page.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		self::load_fix_engine();
		$entries = array();
		foreach ( array_keys( self::PAGE_FIELDS ) as $field ) {
			if ( isset( $args[ $field ] ) ) {
				$value = 'canonical' === $field ? esc_url_raw( (string) $args[ $field ] ) : sanitize_text_field( (string) $args[ $field ] );
				$fix   = Digispot_FixPlan_Builder::fix_for_field( $post_id, $field, $value );
				if ( $fix ) {
					$entries[] = $fix;
				}
			}
		}
		if ( ! $entries ) {
			return new WP_Error( 'digispot_no_fields', __( 'Send at least one field to change.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		return self::run_fixes( $entries, ! empty( $args['dry_run'] ) );
	}

	/** @param array $args pages (+ dry_run). One signed plan, one batch. */
	public static function apply_pages_seo( array $args ) {
		self::load_fix_engine();
		$entries = array();
		foreach ( array_slice( (array) ( $args['pages'] ?? array() ), 0, 50 ) as $page ) {
			$post_id = (int) ( $page['post_id'] ?? 0 );
			if ( ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
				/* translators: %d: post ID */
				return new WP_Error( 'digispot_forbidden', sprintf( __( 'You cannot edit page %d.', 'digispot-ai' ), $post_id ), array( 'status' => 403 ) );
			}
			foreach ( array_keys( self::PAGE_FIELDS ) as $field ) {
				if ( ! empty( self::PAGE_FIELDS[ $field ] ) || ! isset( $page[ $field ] ) ) { // canonical / robots: one page at a time.
					continue;
				}
				$fix = Digispot_FixPlan_Builder::fix_for_field( $post_id, $field, sanitize_text_field( (string) $page[ $field ] ) );
				if ( $fix ) {
					$entries[] = $fix;
				}
			}
		}
		if ( ! $entries ) {
			return new WP_Error( 'digispot_no_fields', __( 'Send at least one field to change.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		return self::run_fixes( $entries, ! empty( $args['dry_run'] ) );
	}

	public static function apply_delete_redirect( array $args ) {
		// Same rule as the redirects screen and the tool's own permission.
		$settings = Digispot_Mcp_Access::settings_tool_permission();
		if ( true !== $settings ) {
			return is_wp_error( $settings ) ? $settings : new WP_Error( 'digispot_forbidden', __( 'You need permission to change Digispot settings to delete redirects.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		self::load_fix_engine();
		$entry           = Digispot_FixPlan_Builder::fix_for_site_op( 'delete_redirect', array( 'redirect_id' => (int) ( $args['redirect_id'] ?? 0 ) ) );
		$entry['fix_id'] = 'fx_redirect_delete';
		return self::run_fixes( array( $entry ), ! empty( $args['dry_run'] ) );
	}

	public static function apply_image_alt( array $args ) {
		$id = (int) ( $args['attachment_id'] ?? 0 );
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'digispot_forbidden', __( 'You cannot edit this image.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		return self::run_fixes(
			array(
				array(
					'fix_id'    => 'fx_alt_' . $id,
					'operation' => 'set_image_alt',
					'post_id'   => $id,
					'risk'      => 'low',
					'issue'     => 'image_alt',
					'params'    => array(
						'attachment_id' => $id,
						'alt'           => sanitize_text_field( (string) ( $args['alt'] ?? '' ) ),
					),
				),
			),
			! empty( $args['dry_run'] )
		);
	}

	public static function apply_redirect( array $args ) {
		// Same rule as the redirects screen and the tool's own permission.
		$settings = Digispot_Mcp_Access::settings_tool_permission();
		if ( true !== $settings ) {
			return is_wp_error( $settings ) ? $settings : new WP_Error( 'digispot_forbidden', __( 'You need permission to change Digispot settings to create redirects.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		self::load_fix_engine();
		$type            = (int) ( $args['type'] ?? 301 );
		$entry           = Digispot_FixPlan_Builder::fix_for_site_op(
			'create_redirect',
			array(
				'source'    => (string) ( $args['source'] ?? '' ),
				'target'    => (string) ( $args['target'] ?? '' ),
				'type'      => in_array( $type, array( 301, 302, 307 ), true ) ? $type : 301,
				'starts_at' => (string) ( $args['starts_at'] ?? '' ),
				'ends_at'   => (string) ( $args['ends_at'] ?? '' ),
				'group'     => (string) ( $args['group'] ?? '' ),
			)
		);
		$entry['fix_id'] = 'fx_redirect';
		return self::run_fixes( array( $entry ), ! empty( $args['dry_run'] ) );
	}

	/**
	 * Does an undo touch something that always needs the owner's approval
	 * (canonical, robots, page content, schema, redirects, site options)?
	 */
	private static function undo_is_high_impact( array $args ) {
		$rows = ! empty( $args['change_id'] )
			? array_filter( array( Digispot_Fix_Log::get( (int) $args['change_id'] ) ) )
			: Digispot_Fix_Log::applied_rows( 'batch_id', (string) ( $args['batch_id'] ?? '' ) );
		$fields = array( '@content', '@page_schema', '@redirect', '_digispot_canonical_url', '_digispot_meta_robots', '_digispot_schema_markup' );
		foreach ( $rows as $row ) {
			if ( 'post' !== ( $row['object_type'] ?? 'post' ) || in_array( (string) ( $row['field'] ?? '' ), $fields, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What add-internal-link would do (approval preview / dry run). Runs the
	 * insert's own checks, so a preview fails whenever the insert would.
	 */
	public static function preview_internal_link( array $args ) {
		$source_id = (int) ( $args['source_id'] ?? 0 );
		$target_id = (int) ( $args['target_id'] ?? 0 );
		$sentence  = trim( (string) ( $args['sentence'] ?? '' ) );
		$ready     = Digispot_Link_Suggester::prepare( $source_id, $target_id, (string) ( $args['anchor'] ?? '' ), $sentence );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( 'unsupported' === ( $ready['status'] ?? '' ) ) {
			return new WP_Error( 'digispot_link_unsupported', (string) $ready['message'], array( 'status' => 409, 'edit_url' => $ready['edit_url'] ) );
		}
		$anchor = (string) $ready['anchor'];
		$at     = strpos( $sentence, $anchor );
		return array(
			'dry_run' => true,
			'results' => array(
				array(
					'operation' => 'add_internal_link',
					'post_id'   => $source_id,
					'status'    => 'preview',
					/* translators: 1: anchor text, 2: target page title */
					'message'   => sprintf( __( 'Link "%1$s" to "%2$s"', 'digispot-ai' ), $anchor, get_the_title( $target_id ) ),
					'before'    => $sentence,
					'after'     => false === $at ? $sentence : substr_replace( $sentence, '[' . $anchor . '](' . $ready['url'] . ')', $at, strlen( $anchor ) ),
				),
			),
		);
	}

	/** @param array $args source_id, target_id, anchor, sentence (+ dry_run). */
	public static function apply_internal_link( array $args ) {
		if ( ! empty( $args['dry_run'] ) ) {
			return self::preview_internal_link( $args );
		}
		$context = Digispot_Fix_Log_Recorder::in_context() ? array() : array( 'source' => 'agent', 'agent' => self::agent_name() );
		return Digispot_Fix_Log_Recorder::run(
			$context,
			static function () use ( $args ) {
				return self::dispatch(
					'POST',
					'/links/suggestions/apply',
					array_intersect_key( $args, array_flip( array( 'source_id', 'target_id', 'anchor', 'sentence' ) ) )
				);
			}
		);
	}

	/** @param array $args keywords (+ dry_run). */
	public static function apply_track_keywords( array $args ) {
		$keywords = array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $args['keywords'] ?? array() ) ) ) );
		if ( ! empty( $args['dry_run'] ) ) {
			return array( 'dry_run' => true, 'would_track' => $keywords );
		}
		return self::dispatch( 'POST', '/keywords/tracked', array( 'keywords' => $keywords ) );
	}

	/** Change-history rows an undo would touch (for the approval preview). */
	public static function preview_undo( array $args ) {
		$rows = ! empty( $args['change_id'] )
			? array_filter( array( Digispot_Fix_Log::get( (int) $args['change_id'] ) ) )
			: Digispot_Fix_Log::applied_rows( 'batch_id', (string) $args['batch_id'] );
		if ( ! $rows ) {
			return new WP_Error( 'digispot_change_missing', __( 'No change found to undo.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		return array(
			'dry_run' => true,
			// Forced: rows changed again since are overwritten too — the owner must see that.
			'force'   => ! empty( $args['force'] ),
			'undo'    => array_map(
				static function ( $row ) {
					return array_intersect_key( Digispot_Fix_Log_Rest::present( $row ), array_flip( array( 'id', 'field_label', 'object', 'before', 'after', 'status' ) ) );
				},
				array_values( $rows )
			),
		);
	}

	public static function apply_undo( array $args ) {
		$force = ! empty( $args['force'] );
		$route = ! empty( $args['change_id'] )
			? '/changes/' . (int) $args['change_id'] . '/undo'
			: '/changes/batch/' . rawurlencode( (string) $args['batch_id'] ) . '/undo';
		return self::dispatch( 'POST', $route, array( 'force' => $force ) );
	}

	/** Site-wide settings: administrators, including agent accounts given the administrator role. */
	/**
	 * Site-wide WordPress options (search visibility, Titles & meta). Administrators only;
	 * SEO-editor agents get the same how-to-fix error as redirect tools.
	 *
	 * @return true|WP_Error|false
	 */
	private static function can_change_site() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( Digispot_Role_Manager::is_agent_account() ) {
			return new WP_Error( 'digispot_agent_needs_admin', Digispot_Mcp_Access::agent_needs_admin_message(), array( 'status' => 403 ) );
		}
		return false;
	}

	/** A change-history batch id for writes that do not go through a fix plan. */
	private static function new_batch( $prefix ) {
		return substr( $prefix . '_' . str_replace( '-', '', wp_generate_uuid4() ), 0, 64 );
	}

	/**
	 * Site-wide Organization entity (digispot_schema_config, manual source).
	 * Recorded as an option change so undo restores the previous config.
	 */
	public static function apply_update_site_schema( array $args ) {
		$settings = Digispot_Mcp_Access::settings_tool_permission();
		if ( true !== $settings ) {
			return is_wp_error( $settings ) ? $settings : new WP_Error( 'digispot_forbidden', __( 'You cannot change site settings.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		$dry_run = ! empty( $args['dry_run'] );
		$missing = new stdClass();
		$raw     = get_option( 'digispot_schema_config', $missing );
		$exists  = $raw !== $missing;
		$before  = $exists && is_array( $raw ) ? $raw : array();
		$source  = (string) ( $before['schema_source'] ?? '' );
		if ( '' !== $source && 'manual' !== $source ) {
			return new WP_Error(
				'digispot_schema_source',
				/* translators: %s: current site schema source, e.g. local-seo or imported */
				sprintf( __( 'The site entity comes from "%s", not the manual Organization settings. Change it under Search Appearance → Site & schema so nothing is replaced by accident.', 'digispot-ai' ), $source ),
				array( 'status' => 409 )
			);
		}
		$org = sanitize_text_field( (string) ( $args['organization_name'] ?? '' ) );
		if ( '' === $org ) {
			return new WP_Error( 'digispot_schema_name', __( 'Give the organization name.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$current = is_array( $before['manual_schema'] ?? null ) ? $before['manual_schema'] : array();
		$manual  = array(
			'name'        => $org,
			'type'        => sanitize_text_field( (string) ( $current['type'] ?? 'Organization' ) ),
			'logo'        => array_key_exists( 'logo_url', $args ) ? esc_url_raw( (string) $args['logo_url'] ) : (string) ( $current['logo'] ?? '' ),
			'description' => array_key_exists( 'description', $args ) ? sanitize_textarea_field( (string) $args['description'] ) : (string) ( $current['description'] ?? '' ),
		);
		if ( array_key_exists( 'logo_url', $args ) && '' !== trim( (string) $args['logo_url'] ) && '' === $manual['logo'] ) {
			return new WP_Error( 'digispot_schema_logo', __( 'The logo address is not a valid URL.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$after                  = $before;
		$after['schema_source'] = 'manual';
		$after['manual_schema'] = $manual;

		$batch = '';
		if ( ! $dry_run && $after !== $before ) {
			$batch   = self::new_batch( 'agent_schema' );
			$context = Digispot_Fix_Log_Recorder::in_context() ? array( 'batch_id' => $batch ) : array( 'source' => 'agent', 'agent' => self::agent_name(), 'batch_id' => $batch );
			Digispot_Fix_Log_Recorder::run(
				$context,
				static function () use ( $exists, $raw, $after ) {
					update_option( 'digispot_schema_config', $after );
					Digispot_Fix_Log_Recorder::record( 'option', 0, 'digispot_schema_config', $exists ? 'update' : 'add', $exists ? $raw : null, $after );
				}
			);
			if ( class_exists( 'Digispot_Schema_Renderer' ) ) {
				Digispot_Schema_Renderer::clear_site_schema_cache();
			}
		}

		return array(
			'success'  => true,
			'dry_run'  => $dry_run,
			'batch_id' => $batch,
			'results'  => array(
				array(
					'operation' => 'update_site_schema',
					'post_id'   => null,
					'status'    => $after === $before ? 'skipped' : 'applied',
					/* translators: %s: organization name */
					'message'   => sprintf( __( 'Set the site Organization to %s', 'digispot-ai' ), $org ),
					'before'    => array( 'schema_source' => $source, 'manual_schema' => $before['manual_schema'] ?? null ),
					'after'     => array( 'schema_source' => 'manual', 'manual_schema' => $manual ),
				),
			),
			'undo'     => '' === $batch ? '' : 'Call undo-change with this batch_id to revert.',
		);
	}

	public static function apply_page_schema( array $args ) {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		if ( ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
			return new WP_Error( 'digispot_forbidden', __( 'You cannot edit this page.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		return self::run_fixes(
			array(
				array(
					'fix_id'    => 'fx_schema_' . $post_id,
					'operation' => 'set_schema',
					'post_id'   => $post_id,
					'risk'      => 'medium',
					'issue'     => 'schema',
					'params'    => array(
						'post_id' => $post_id,
						'schema'  => (string) ( $args['schema'] ?? '' ),
					),
				),
			),
			! empty( $args['dry_run'] )
		);
	}

	public static function apply_optimize_lcp( array $args ) {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		if ( ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
			return new WP_Error( 'digispot_forbidden', __( 'You cannot edit this page.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		return self::run_fixes(
			array(
				array(
					'fix_id'    => 'fx_lcp_' . $post_id,
					'operation' => 'set_lcp_image',
					'post_id'   => $post_id,
					'risk'      => 'low',
					'issue'     => 'lcp_optimization',
					'params'    => array(
						'post_id'       => $post_id,
						'url'           => (string) ( $args['url'] ?? '' ),
						'attachment_id' => (int) ( $args['attachment_id'] ?? 0 ),
						'type'          => (string) ( $args['type'] ?? 'img' ),
						'source'        => (string) ( $args['source'] ?? 'media' ),
					),
				),
			),
			! empty( $args['dry_run'] )
		);
	}

	/**
	 * Replace a page's whole content. Only the core editor adapter stores a
	 * page's content in post_content; builder pages are refused. Revision,
	 * content snapshot (undo) and cache purge as in the fix engine.
	 */
	public static function apply_update_post_content( array $args ) {
		$dry_run = ! empty( $args['dry_run'] );
		$post_id = (int) ( $args['post_id'] ?? 0 );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'digispot_post_missing', __( 'No post or page with that ID.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'digispot_forbidden', __( 'You cannot edit this page.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		self::load_fix_engine();
		$registry = Digispot_Builder_Registry::instance();
		$adapter  = $registry->for_post( $post_id );
		if ( ! ( $adapter instanceof Digispot_Builder_Adapter_Core ) || ! $adapter->can_write() ) {
			return new WP_Error( 'digispot_content_builder', __( 'This page is built with a page builder, so its content is not stored in the post content. Change it in the builder instead.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		$before = (string) $post->post_content;
		// The rewrite is filtered below, so markup the filter removes (a map or
		// video iframe, a form, a script) would be deleted from the live page.
		$unsafe = Digispot_Content_Change_Check::unsafe_tags( $before );
		if ( $unsafe ) {
			return new WP_Error(
				'digispot_content_embeds',
				sprintf(
					/* translators: %s: HTML tag names, e.g. <iframe>, <script> */
					__( 'This page contains embedded code (%s) that a full-content rewrite would remove. Use the smaller tools (update-page-seo, update-internal-link, add-internal-link, set-content-image-alt) or edit the page in WordPress.', 'digispot-ai' ),
					'<' . implode( '>, <', $unsafe ) . '>'
				),
				array( 'status' => 409 )
			);
		}
		$base   = (string) ( $args['base_hash'] ?? '' );
		if ( '' !== $base && ! hash_equals( md5( $before ), $base ) ) {
			return new WP_Error( 'digispot_content_changed', __( 'The page was edited after you read it. Read it again with get-page-content and redo the change on the current content.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		$html = (string) ( $args['html_content'] ?? '' );
		// Always filtered, whoever runs it: an approved write runs as the approver,
		// who may have unfiltered_html, while the queued preview was built as the
		// agent. Filtering by the caller would let approved content keep markup
		// (scripts) the preview had stripped.
		$html = wp_kses_post( $html );
		if ( '' === trim( $html ) ) {
			return new WP_Error( 'digispot_content_empty', __( 'The new content is empty.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		if ( function_exists( 'has_blocks' ) && has_blocks( $before ) && ! has_blocks( $html ) ) {
			return new WP_Error( 'digispot_content_blocks', __( 'This page uses the block editor: send its content with the block markup (<!-- wp:... -->) so the blocks are kept.', 'digispot-ai' ), array( 'status' => 400 ) );
		}

		$status = $before === $html ? 'skipped' : 'applied';
		$checks = Digispot_Content_Change_Check::compare( $before, $html );
		$batch  = '';
		if ( ! $dry_run && 'applied' === $status ) {
			$batch   = self::new_batch( 'agent_content' );
			$context = Digispot_Fix_Log_Recorder::in_context() ? array( 'batch_id' => $batch ) : array( 'source' => 'agent', 'agent' => self::agent_name(), 'batch_id' => $batch );
			$saved   = Digispot_Fix_Log_Recorder::run(
				$context,
				static function () use ( $post_id, $html, $registry, $adapter ) {
					$snapshot = Digispot_Fix_Log::content_snapshot( $post_id );
					wp_save_post_revision( $post_id );
					$result = wp_update_post( array( 'ID' => $post_id, 'post_content' => wp_slash( $html ) ), true );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$registry->write_and_purge( $adapter, $post_id );
					Digispot_Fix_Log_Recorder::record_content( $post_id, $snapshot, Digispot_Fix_Log::content_snapshot( $post_id ) );
					return true;
				}
			);
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		return array(
			'success'  => true,
			'dry_run'  => $dry_run,
			'batch_id' => $batch,
			'results'  => array(
				array(
					'operation' => 'update_post_content',
					'post_id'   => $post_id,
					'status'    => $status,
					'message'   => 'skipped' === $status ? __( 'The content is already the same.', 'digispot-ai' ) : __( 'Replaced the page content.', 'digispot-ai' ),
					'before'    => $before,
					'after'     => $html,
				),
			),
			'content_checks' => $checks,
			'undo'     => '' === $batch ? '' : 'Call undo-change with this batch_id to revert.',
		);
	}

	public static function apply_set_search_visibility( array $args ) {
		if ( ! self::can_change_site() ) {
			return new WP_Error( 'digispot_forbidden', __( 'Only administrators can change search engine visibility.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		if ( empty( $args['is_indexed'] ) ) {
			return new WP_Error( 'digispot_visibility_off', __( 'Only allowing search engines is supported. Discouraging search engines is changed in Settings > Reading.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		return self::run_fixes(
			array(
				array(
					'fix_id'    => 'fx_search_visibility',
					'operation' => 'set_search_visibility',
					'post_id'   => 0,
					'risk'      => 'medium',
					'issue'     => 'search_visibility',
					'params'    => array( 'public' => true ),
				),
			),
			! empty( $args['dry_run'] )
		);
	}

	/**
	 * Change one link in the content: an exact find/replace of the whole
	 * <a> tag through patch_content (builder-aware, revision, undo).
	 */
	public static function apply_update_internal_link( array $args ) {
		$post_id    = (int) ( $args['post_id'] ?? 0 );
		$old_url    = trim( (string) ( $args['old_url'] ?? '' ) );
		$old_anchor = trim( (string) ( $args['old_anchor'] ?? '' ) );
		$new_url    = trim( (string) ( $args['new_url'] ?? '' ) );
		$new_anchor = trim( (string) ( $args['new_anchor'] ?? '' ) );

		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'digispot_post_missing', __( 'No post or page with that ID.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'digispot_forbidden', __( 'You cannot edit this page.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		if ( '' === $old_url && '' === $old_anchor ) {
			return new WP_Error( 'digispot_link_target', __( 'Give old_url or old_anchor to say which link to change.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		if ( '' === $new_url && '' === $new_anchor ) {
			return new WP_Error( 'digispot_link_change', __( 'Give new_url and/or new_anchor.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		$clean_url = '' === $new_url ? '' : esc_url_raw( $new_url );
		if ( '' !== $new_url && '' === $clean_url ) {
			return new WP_Error( 'digispot_link_url', __( 'The new link address is not a valid URL.', 'digispot-ai' ), array( 'status' => 400 ) );
		}

		$content = (string) $post->post_content;
		$found   = null;
		if ( preg_match_all( '/<a\s[^>]*href=(["\'])([^"\']+)\1[^>]*>(.*?)<\/a>/is', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$url_ok    = '' === $old_url || html_entity_decode( $match[2] ) === html_entity_decode( $old_url );
				$anchor_ok = '' === $old_anchor || trim( wp_strip_all_tags( $match[3] ) ) === $old_anchor;
				if ( $url_ok && $anchor_ok ) {
					$found = $match;
					break;
				}
			}
		}
		if ( ! $found ) {
			return new WP_Error( 'digispot_link_not_found', __( 'Could not find a matching link to update.', 'digispot-ai' ), array( 'status' => 404 ) );
		}

		$tag  = $found[0];
		$open = substr( $tag, 0, strpos( $tag, '>' ) + 1 );
		if ( '' !== $clean_url ) {
			$open = preg_replace_callback(
				'/\bhref=(["\'])[^"\']*\1/i',
				static function () use ( $clean_url ) {
					return 'href="' . esc_attr( $clean_url ) . '"';
				},
				$open,
				1
			);
		}
		$inner   = '' !== $new_anchor ? esc_html( $new_anchor ) : $found[3];
		$new_tag = $open . $inner . '</a>';
		if ( $new_tag === $tag ) {
			return new WP_Error( 'digispot_link_same', __( 'The link already has that address and text.', 'digispot-ai' ), array( 'status' => 400 ) );
		}

		return self::run_fixes(
			array(
				array(
					'fix_id'    => 'fx_link_' . $post_id,
					'operation' => 'patch_content',
					'post_id'   => $post_id,
					'risk'      => 'high',
					'issue'     => 'content',
					'params'    => array(
						'post_id' => $post_id,
						'diff'    => array(
							array(
								'find'         => $tag,
								'replace'      => $new_tag,
								'expect_count' => substr_count( $content, $tag ),
							),
						),
					),
				),
			),
			! empty( $args['dry_run'] )
		);
	}

	/**
	 * Alt text of an <img> written into the content: every tag whose src (or
	 * lazy-load data-src) is the given address gets the alt, through
	 * patch_content (revision, undo). Block-editor image blocks read alt from
	 * the tag, so the block stays valid.
	 */
	public static function apply_content_image_alt( array $args ) {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		$src     = html_entity_decode( trim( (string) ( $args['src'] ?? '' ) ), ENT_QUOTES, 'UTF-8' );
		$alt     = trim( sanitize_text_field( (string) ( $args['alt'] ?? '' ) ) );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'digispot_post_missing', __( 'No post or page with that ID.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		if ( ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
			return new WP_Error( 'digispot_forbidden', __( 'You cannot edit this page.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		if ( '' === $src || '' === $alt ) {
			return new WP_Error( 'digispot_alt_input', __( 'Give the image src and the alt text.', 'digispot-ai' ), array( 'status' => 400 ) );
		}
		self::load_fix_engine();
		$adapter = Digispot_Builder_Registry::instance()->for_post( $post_id );
		if ( ! ( $adapter instanceof Digispot_Builder_Adapter_Core ) || ! $adapter->can_write() ) {
			return new WP_Error( 'digispot_content_builder', __( 'This page is built with a page builder, so its images are not in the post content. Set the alt text in the builder instead.', 'digispot-ai' ), array( 'status' => 409 ) );
		}

		$content = (string) $post->post_content;
		$diff    = array();
		if ( preg_match_all( '/<img\b[^>]*>/i', $content, $tags ) ) {
			foreach ( array_unique( $tags[0] ) as $tag ) {
				$match = false;
				foreach ( array( 'src', 'data-src', 'data-lazy-src' ) as $attr ) {
					if ( preg_match( '/\s' . $attr . '\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) && html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) === $src ) {
						$match = true;
						break;
					}
				}
				if ( ! $match ) {
					continue;
				}
				// Escaped for the replacement string: "$1,200" or "\0" must stay literal text.
				$value   = addcslashes( esc_attr( $alt ), '\\$' );
				$new_tag = preg_match( '/\salt\s*=\s*(["\']).*?\1/is', $tag )
					? preg_replace( '/\salt\s*=\s*(["\']).*?\1/is', ' alt="' . $value . '"', $tag, 1 )
					: preg_replace( '/^<img\b/i', '<img alt="' . $value . '"', $tag, 1 );
				if ( $new_tag !== $tag ) {
					$diff[] = array(
						'find'         => $tag,
						'replace'      => $new_tag,
						'expect_count' => substr_count( $content, $tag ),
					);
				}
			}
		}
		if ( ! $diff ) {
			$found = false !== strpos( $content, $src ) || false !== strpos( $content, esc_attr( $src ) );
			return $found
				? new WP_Error( 'digispot_alt_same', __( 'That image already has this alt text.', 'digispot-ai' ), array( 'status' => 400 ) )
				: new WP_Error( 'digispot_image_not_found', __( 'No image with that src is written in this page\'s content. It may come from the theme or a block that builds its own markup; see page-images.', 'digispot-ai' ), array( 'status' => 404 ) );
		}

		return self::run_fixes(
			array(
				array(
					'fix_id'    => 'fx_img_alt_' . $post_id,
					'operation' => 'patch_content',
					'post_id'   => $post_id,
					'risk'      => 'high',
					'issue'     => 'images',
					'params'    => array(
						'post_id' => $post_id,
						'diff'    => $diff,
					),
				),
			),
			! empty( $args['dry_run'] )
		);
	}

	public static function apply_update_site_seo_settings( array $args ) {
		if ( ! self::can_change_site() ) {
			return new WP_Error( 'digispot_forbidden', __( 'Only administrators can change Titles & meta.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		return self::run_fixes(
			array(
				array(
					'fix_id'    => 'fx_site_seo_settings',
					'operation' => 'update_site_seo_settings',
					'post_id'   => 0,
					'risk'      => 'high',
					'issue'     => 'seo_settings',
					'params'    => array(
						'titles_meta' => is_array( $args['titles_meta'] ?? null ) ? $args['titles_meta'] : null,
					),
				),
			),
			! empty( $args['dry_run'] )
		);
	}

	/** Dispatch a digispot-ai/v1 route internally, capped like the read abilities. */
	private static function dispatch( $method, $route, array $params ) {
		$request = new WP_REST_Request( $method, '/digispot-ai/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		$response = rest_do_request( $request );
		$data     = $response->get_data();
		if ( $response->is_error() ) {
			$message = is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : __( 'The request failed.', 'digispot-ai' );
			return new WP_Error( is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : 'digispot_request_failed', $message, array( 'status' => $response->get_status() ) );
		}
		return Digispot_Data_Abilities::cap( is_array( $data ) ? $data : array( 'result' => $data ) );
	}
}
