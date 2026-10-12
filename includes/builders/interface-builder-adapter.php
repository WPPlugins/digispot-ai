<?php
/**
 * Builder adapter contract.
 *
 * One adapter object per page builder Digispot understands. The registry
 * (Digispot_Builder_Registry) picks the right adapter for a post and every
 * caller that used to special-case Elementor/Beaver/Divi/WPBakery inline
 * (the audit source, the fix executor, the sitemap generator) now goes
 * through this interface instead. Read-only builders (no write access, no
 * licence) share one implementation (Digispot_Builder_Adapter_Readonly);
 * Elementor and Beaver Builder get their own adapters because they can be
 * written to.
 *
 * Every write method fails closed: a builder this contract can't safely
 * write to returns `status: 'unsupported'` with a plain-English reason
 * instead of silently doing nothing or corrupting the builder's own data.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Digispot_Builder_Adapter {

	/**
	 * @return string 'core' | 'elementor' | 'beaver-builder' | 'bricks' | 'divi' | 'wpbakery' | 'siteorigin'.
	 */
	public function id(): string;

	/**
	 * User-facing name, e.g. 'Elementor', 'Beaver Builder', 'Bricks', 'Divi',
	 * 'WPBakery', 'WordPress editor'.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * @return bool Whether the builder plugin itself is active.
	 */
	public function plugin_active(): bool;

	/**
	 * @param WP_Post $post
	 * @return bool Whether this post's own data says it belongs to this builder.
	 */
	public function owns_post( WP_Post $post ): bool;

	/**
	 * @return bool plugin_active() && version supported && this adapter implements writes.
	 */
	public function can_write(): bool;

	/**
	 * @return string '' when can_write() is true; otherwise a plain-English
	 *                 reason shown to the site owner (e.g. "This page is
	 *                 built with Divi. Change headings and text in Divi;
	 *                 Digispot still applies meta, canonical, robots and
	 *                 schema.").
	 */
	public function readonly_reason(): string;

	/**
	 * @param int $post_id
	 * @return string|null Rendered content HTML, or null when this adapter has
	 *                      no own renderer and the audit source should fall
	 *                      back to the rendered live page.
	 */
	public function content_html( int $post_id );

	/**
	 * @param int   $post_id
	 * @param array $draft Builder-specific unsaved draft payload.
	 * @return string|null Rendered draft HTML, or null when unsupported or the
	 *                      render failed — callers fall back to the saved output.
	 */
	public function render_draft( int $post_id, array $draft );

	/**
	 * @param int $post_id
	 * @return string[] Absolute image URLs found in this builder's stored data.
	 */
	public function image_urls( int $post_id ): array;

	/**
	 * @param int    $post_id
	 * @param string $text
	 * @param bool   $dry_run
	 * @return array Digispot_Fix_Executor::set_post_h1() result shape:
	 *               {status, message, post_id, before, after, target}.
	 */
	public function set_h1( int $post_id, string $text, bool $dry_run ): array;

	/**
	 * @param int   $post_id
	 * @param array $diff    Ordered [{find, replace, expect_count?}] operations
	 *                       (the patch_content contract).
	 * @param bool  $dry_run
	 * @return array Same result shape as op_patch_content(): {status, message,
	 *               post_id, before, after}.
	 */
	public function patch_text( int $post_id, array $diff, bool $dry_run ): array;

	/**
	 * @return bool Whether the CURRENT request is this builder's own editor
	 *              (used to decide whether to mount the in-builder SEO dock).
	 */
	public function is_editor_request(): bool;

	/**
	 * @return array{enqueue?:string,footer?:string} Hook names the builder
	 *              panel should attach to, or [] when this adapter has no
	 *              in-builder UI.
	 */
	public function editor_hooks(): array;

	/**
	 * Called by the registry right after a successful write (before the
	 * shared cache purge) — clear whatever builder-specific cache/CSS the
	 * write invalidated (e.g. Elementor's per-post CSS file).
	 *
	 * @param int $post_id
	 * @return void
	 */
	public function after_write( int $post_id ): void;
}
