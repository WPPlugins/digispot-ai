<?php
/**
 * Beaver Builder adapter.
 *
 * Owns any post with `_fl_builder_enabled` meta (same test
 * Digispot_Audit_Source::builder_for() used pre-adapters). Beaver Builder is
 * server-authoritative (no editor-model write path the way Elementor has —
 * R4), so writes go straight to `_fl_builder_data`/`_fl_builder_draft` via
 * FLBuilderModel and the builder re-renders from the DB on its next load.
 *
 * Node shape (verified against beaver-builder-lite-version 2.11.0.6):
 * FLBuilderModel::get_layout_data() returns a flat array of stdClass nodes
 * keyed by node id. `type` is 'row' | 'column' | 'module' (never nested —
 * hierarchy is `parent` + `position`, not a tree). A module node's
 * `settings->type` is the module slug: 'heading' (`settings->heading`,
 * `settings->tag` h1…h6), 'rich-text' (`settings->text`), 'photo'
 * (`settings->photo_src`). A row's background image is
 * `settings->bg_image_src` (library source) or `settings->bg_image_url`
 * (URL source, string or `{url}`).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-builder-adapter-base.php';

class Digispot_Builder_Adapter_Beaver extends Digispot_Builder_Adapter_Base {

	/** Beaver module slug => the settings key holding its free text. */
	const TEXT_SETTINGS_BY_MODULE = array(
		'heading'   => 'heading',
		'rich-text' => 'text',
	);

	/**
	 * @return string
	 */
	public function id(): string {
		return 'beaver-builder';
	}

	/**
	 * @return string
	 */
	public function label(): string {
		return __( 'Beaver Builder', 'digispot-ai' );
	}

	/**
	 * @return bool
	 */
	public function plugin_active(): bool {
		return class_exists( 'FLBuilderModel' );
	}

	/**
	 * Same test Digispot_Audit_Source::builder_for() used for 'beaver-builder'.
	 *
	 * @param WP_Post $post
	 * @return bool
	 */
	public function owns_post( WP_Post $post ): bool {
		return (bool) get_post_meta( $post->ID, '_fl_builder_enabled', true );
	}

	/**
	 * @return bool
	 */
	public function can_write(): bool {
		return $this->plugin_active()
			&& defined( 'FL_BUILDER_VERSION' )
			&& version_compare( FL_BUILDER_VERSION, '2.0', '>=' );
	}

	/**
	 * @return string
	 */
	public function readonly_reason(): string {
		if ( $this->can_write() ) {
			return '';
		}
		if ( ! $this->plugin_active() ) {
			return __( "Beaver Builder is not active, so its layout can't be changed safely.", 'digispot-ai' );
		}
		return __( "This page needs a newer version of Beaver Builder before Digispot can change its layout safely.", 'digispot-ai' );
	}

	/**
	 * Moved from Digispot_Audit_Source::beaver_builder_content() with one
	 * bug fix found while building this adapter (verified against
	 * beaver-builder-lite-version 2.11.0.6): FLBuilder::render_content_by_id()
	 * ECHOES the rendered layout rather than returning it, so the pre-1.0.1
	 * `$content = \FLBuilder::render_content_by_id(...)` always captured
	 * `null` and this always returned '' for a real Beaver page (never
	 * caught before because 1.0.0 had no Beaver Builder install to test
	 * against). Same ob_start()/ob_get_clean() pattern already used by
	 * render_draft() below.
	 *
	 * @param int $post_id
	 * @return string|null
	 */
	public function content_html( int $post_id ) {
		if ( ! class_exists( 'FLBuilder' ) ) {
			return null;
		}
		$ob_level = ob_get_level();
		try {
			ob_start();
			\FLBuilder::render_content_by_id( $post_id );
			$content = ob_get_clean();
			return $content ? $content : '';
		} catch ( \Throwable $e ) {
			return null;
		} finally {
			// Close only levels WE opened — see render_draft()'s comment.
			while ( ob_get_level() > $ob_level ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Structural render of the DRAFT layout ($draft param is unused — the
	 * server is authoritative for Beaver, so it always reads
	 * `_fl_builder_draft` itself rather than trusting a client payload).
	 * Renders headings/rich-text/photo modules in document order (`parent` +
	 * `position`); every other node is a pure container. Falls back to the
	 * published render when there is no draft yet.
	 *
	 * @param int   $post_id
	 * @param array $draft Unused for Beaver — see above.
	 * @return string|null
	 */
	public function render_draft( int $post_id, array $draft ) {
		if ( ! class_exists( 'FLBuilderModel' ) ) {
			return null;
		}
		try {
			$nodes = \FLBuilderModel::get_layout_data( 'draft', $post_id );
			if ( empty( $nodes ) || ! is_array( $nodes ) ) {
				return $this->content_html( $post_id );
			}
			$html = self::render_nodes( $nodes, '' );
			return ( is_string( $html ) && '' !== trim( $html ) ) ? $html : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * `photo_src` of every photo module, `<img>` tags embedded inline in a
	 * rich-text module, plus a row's own background image — R10, read from
	 * the stored PUBLISHED layout, never a page render. Starts from the base
	 * class's post_content regex (today's sitemap behaviour) so a
	 * deactivated Beaver Builder still returns whatever post_content itself
	 * has, rather than nothing.
	 *
	 * @param int $post_id
	 * @return string[]
	 */
	public function image_urls( int $post_id ): array {
		$urls = parent::image_urls( $post_id );

		if ( ! class_exists( 'FLBuilderModel' ) ) {
			return $urls;
		}

		try {
			$nodes = \FLBuilderModel::get_layout_data( 'published', $post_id );
		} catch ( \Throwable $e ) {
			return $urls;
		}
		if ( empty( $nodes ) || ! is_array( $nodes ) ) {
			return $urls;
		}

		foreach ( $nodes as $node ) {
			$type        = $node->type ?? '';
			$module_type = 'module' === $type ? ( $node->settings->type ?? '' ) : '';

			if ( 'photo' === $module_type ) {
				$src = $node->settings->photo_src ?? '';
				if ( is_string( $src ) && '' !== $src ) {
					$urls[] = $src;
				}
			} elseif ( 'rich-text' === $module_type ) {
				$text = (string) ( $node->settings->text ?? '' );
				if ( '' !== $text && preg_match_all( '/<img[^>]+src=["\'](.*?)["\'][^>]*>/i', $text, $matches ) && ! empty( $matches[1] ) ) {
					foreach ( $matches[1] as $src ) {
						$urls[] = ( 0 !== strpos( $src, 'http' ) ) ? home_url( $src ) : $src;
					}
				}
			} elseif ( 'row' === $type ) {
				$source = $node->settings->bg_image_source ?? '';
				if ( 'library' === $source && ! empty( $node->settings->bg_image_src ) ) {
					$urls[] = (string) $node->settings->bg_image_src;
				} elseif ( 'url' === $source && ! empty( $node->settings->bg_image_url ) ) {
					$url    = $node->settings->bg_image_url;
					$urls[] = is_array( $url ) ? (string) ( $url['url'] ?? '' ) : (string) $url;
				}
			}
		}

		return array_values( array_unique( array_filter( $urls ) ) );
	}

	/**
	 * Patch the first heading module with `tag === 'h1'` in BOTH the
	 * published and draft layouts (N3 — patching only 'published' is
	 * reverted by the next Publish; patching only 'draft' never reaches
	 * visitors). When the rendered page has no H1 anywhere (Beaver's own
	 * layout and the theme both empty — the default on Astra 4.x, which sets
	 * site-post-title=disabled on a Beaver page's first save), a Heading
	 * module set to H1 is inserted at the top of the first row/column or box
	 * layout instead (the one case where a missing H1 is inserted, same
	 * pattern as Elementor's insert_h1_heading_at_top()). When the theme
	 * prints its own title as the page's H1, that title is updated instead.
	 * Insertion fails closed (no write) when the layout's own structure or a
	 * global template block it — see insert_h1_module().
	 *
	 * @param int    $post_id
	 * @param string $text
	 * @param bool   $dry_run
	 * @return array
	 */
	public function set_h1( int $post_id, string $text, bool $dry_run ): array {
		$post  = get_post( $post_id );
		$text  = sanitize_text_field( $text );
		$error = self::guard_h1_input( $post, $post_id, $text );
		if ( null !== $error ) {
			return $error;
		}

		if ( ! class_exists( 'FLBuilderModel' ) ) {
			return array(
				'status'  => 'unsupported',
				'message' => $this->readonly_reason(),
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		$no_module = array(
			'status'  => 'unsupported',
			'message' => __( 'This layout has no H1 heading module. Add a Heading module set to H1 in Beaver Builder, then apply again.', 'digispot-ai' ),
			'post_id' => $post_id,
			'before'  => null,
			'after'   => null,
			'target'  => 'none',
		);

		$published = \FLBuilderModel::get_layout_data( 'published', $post_id );
		self::deep_clone_settings( $published );

		$before  = null;
		$target  = '';
		$patched = is_array( $published ) ? self::patch_first_h1_module( $published, $text, $before ) : false;
		$live_h1 = self::rendered_first_h1( $post_id );

		if ( $patched ) {
			$target = 'beaver_heading_module';
		} elseif ( '' === $live_h1 ) {
			// Live page has no H1 at all — add a heading module rather than
			// leaving the owner stuck (mirrors Elementor's own insertion).
			if ( ! is_array( $published ) ) {
				return $no_module;
			}
			$node_id = \FLBuilderModel::generate_node_id();
			if ( ! self::insert_h1_module( $published, $text, $node_id ) ) {
				return $no_module;
			}
			$target = 'beaver_heading_inserted';
		} else {
			// The theme prints its own title as the page's H1 (Beaver's own
			// layout has none) — same fallback Elementor already has. Only
			// when the live H1 truly matches the post title: an H1 living in a Rich Text module, or a Themer/
			// theme-builder header, would otherwise get silently "fixed" by
			// rewriting post_title while the visible H1 stays exactly the same.
			// wptexturize() (part of the `the_title`/`the_content` filter
			// chain) turns a plain hyphen/quote in the stored title into an
			// en dash/curly quote on the rendered page, so it has to run on
			// post_title here too or an ordinary title would never match.
			if ( is_string( $live_h1 ) && self::normalize_heading( $live_h1 ) === self::normalize_heading( wptexturize( (string) $post->post_title ) ) ) {
				return self::set_post_title_h1( $post_id, $text, $dry_run );
			}
			if ( is_string( $live_h1 ) && '' !== trim( $live_h1 ) ) {
				// An H1 is on the page, just not in a Heading module we own —
				// "add a Heading module" would create a second H1.
				return array(
					'status'  => 'unsupported',
					'message' => __( "This page's H1 isn't in a module Digispot can change safely (for example a Rich Text module, or a Theme Builder header). Change it there, then re-check the page.", 'digispot-ai' ),
					'post_id' => $post_id,
					'before'  => null,
					'after'   => null,
					'target'  => 'none',
				);
			}
			return $no_module;
		}

		$draft        = \FLBuilderModel::get_layout_data( 'draft', $post_id );
		$has_draft    = ! empty( $draft ) && is_array( $draft );
		$draft_before = null;

		if ( $has_draft ) {
			self::deep_clone_settings( $draft );
			if ( 'beaver_heading_inserted' === $target ) {
				// A diverged draft may already contain an H1 even though the
				// published layout does not. Reuse that draft heading instead
				// of inserting a second H1 that would ship on the next Publish.
				$draft_has_h1 = self::patch_first_h1_module( $draft, $text, $draft_before );
				if ( ! $draft_has_h1 && ! self::insert_h1_module( $draft, $text, $node_id ) ) {
					// If the draft cannot take the new node, write neither layout.
					return $no_module;
				}
			} else {
				self::patch_first_h1_module( $draft, $text, $draft_before );
			}
		}

		if ( ! $dry_run ) {
			// Capture BOTH raw values before either write — one backup slot
			// for the pair (N4), never a partial snapshot if the draft write
			// below fails after the published one already landed.
			$this->backup(
				$post_id,
				'_fl_builder_data',
				array(
					'data'  => get_post_meta( $post_id, '_fl_builder_data', true ),
					'draft' => $has_draft ? get_post_meta( $post_id, '_fl_builder_draft', true ) : null,
				)
			);
			\FLBuilderModel::update_layout_data( $published, 'published', $post_id );
			if ( $has_draft ) {
				\FLBuilderModel::update_layout_data( $draft, 'draft', $post_id );
			}
			// The asset cache is cleared by after_write(), via the registry's write_and_purge().
		}

		return array(
			'status'  => 'applied',
			'message' => sprintf( '%s Beaver Builder H1 on post %d (%s).', $dry_run ? 'Would update' : 'Updated', $post_id, $target ),
			'post_id' => $post_id,
			'before'  => $before,
			'after'   => $text,
			'target'  => $target,
		);
	}

	/**
	 * Patches heading/rich-text free-text settings across the flat node
	 * array (both published and draft, same rationale as set_h1()). Same
	 * find/replace/expect_count contract as the other adapters: validated
	 * on a copy first, nothing written on a count mismatch.
	 *
	 * @param int   $post_id
	 * @param array $diff
	 * @param bool  $dry_run
	 * @return array
	 */
	public function patch_text( int $post_id, array $diff, bool $dry_run ): array {
		if ( empty( $diff ) ) {
			throw new Exception( 'patch_content diff must be a non-empty array of {find, replace} operations.' );
		}

		if ( ! class_exists( 'FLBuilderModel' ) ) {
			return array(
				'status'  => 'unsupported',
				'message' => $this->readonly_reason(),
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		$published = \FLBuilderModel::get_layout_data( 'published', $post_id );
		if ( empty( $published ) || ! is_array( $published ) ) {
			return array(
				'status'  => 'unsupported',
				'message' => __( 'This page has no Beaver Builder content to patch.', 'digispot-ai' ),
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}
		self::deep_clone_settings( $published );

		// Pass 1: count occurrences of every 'find' before touching anything.
		$counts = array();
		foreach ( $diff as $i => $op ) {
			if ( ! is_array( $op ) || ! isset( $op['find'], $op['replace'] ) ) {
				throw new Exception( esc_html( "patch_content op #{$i} must have 'find' and 'replace'." ) );
			}
			$find = (string) $op['find'];
			if ( '' === $find ) {
				throw new Exception( esc_html( "patch_content op #{$i} has an empty 'find'." ) );
			}
			$counts[ $find ] = 0;
		}
		self::count_module_text( $published, $counts );

		foreach ( $diff as $i => $op ) {
			$find  = (string) $op['find'];
			$count = $counts[ $find ] ?? 0;
			if ( 0 === $count ) {
				throw new Exception( esc_html( "patch_content op #{$i}: 'find' text not present in content." ) );
			}
			if ( isset( $op['expect_count'] ) && (int) $op['expect_count'] !== $count ) {
				throw new Exception( esc_html( sprintf( "patch_content op #%d: expected %d occurrence(s) of 'find' but found %d.", $i, (int) $op['expect_count'], $count ) ) );
			}
		}

		// Pass 2: apply on the (already cloned) published nodes.
		$touched = array();
		foreach ( $diff as $op ) {
			$find    = (string) $op['find'];
			$replace = wp_kses_post( (string) $op['replace'] );
			self::replace_module_text( $published, $find, $replace, $touched );
		}

		if ( empty( $touched ) ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'No matching text was found to patch.', 'digispot-ai' ),
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		$draft     = \FLBuilderModel::get_layout_data( 'draft', $post_id );
		$has_draft = ! empty( $draft ) && is_array( $draft );
		if ( $has_draft ) {
			self::deep_clone_settings( $draft );
			$draft_touched = array();
			foreach ( $diff as $op ) {
				self::replace_module_text( $draft, (string) $op['find'], wp_kses_post( (string) $op['replace'] ), $draft_touched );
			}
		}

		if ( ! $dry_run ) {
			// Capture BOTH raw values before either write — see set_h1().
			$this->backup(
				$post_id,
				'_fl_builder_data',
				array(
					'data'  => get_post_meta( $post_id, '_fl_builder_data', true ),
					'draft' => $has_draft ? get_post_meta( $post_id, '_fl_builder_draft', true ) : null,
				)
			);
			\FLBuilderModel::update_layout_data( $published, 'published', $post_id );
			if ( $has_draft ) {
				\FLBuilderModel::update_layout_data( $draft, 'draft', $post_id );
			}
		}

		return array(
			'status'  => 'applied',
			'message' => sprintf( '%s %d Beaver Builder text setting(s) on post %d.', $dry_run ? 'Would update' : 'Updated', count( $touched ), $post_id ),
			'post_id' => $post_id,
			'before'  => wp_list_pluck( $touched, 'before' ),
			'after'   => wp_list_pluck( $touched, 'after' ),
			'target'  => 'beaver_text_settings',
		);
	}

	/**
	 * @param int $post_id
	 * @return void
	 */
	public function after_write( int $post_id ): void {
		if ( ! class_exists( 'FLBuilderModel' ) ) {
			return;
		}
		try {
			\FLBuilderModel::delete_all_asset_cache( $post_id );
		} catch ( \Throwable $e ) {
			// A cache-clear failure must never break the write itself.
		}
	}

	/**
	 * @return bool
	 */
	public function is_editor_request(): bool {
		return class_exists( 'FLBuilderModel' ) && \FLBuilderModel::is_builder_active();
	}

	/**
	 * @return array
	 */
	public function editor_hooks(): array {
		return array(
			'enqueue' => 'fl_builder_ui_enqueue_scripts',
			'footer'  => 'wp_footer',
		);
	}

	// -- Internal helpers --

	/**
	 * FLBuilderModel::get_layout_data()'s own $copy=true only shallow-clones
	 * each node — the nested `settings` stdClass is still shared with its
	 * internal static cache. Deep-clone `settings` too before any mutation
	 * so a dry-run (or a validation pass that throws) never leaks into
	 * FLBuilderModel's in-request cache.
	 *
	 * @param array $nodes
	 * @return void
	 */
	private static function deep_clone_settings( $nodes ): void {
		if ( ! is_array( $nodes ) ) {
			return;
		}
		foreach ( $nodes as $node ) {
			if ( is_object( $node ) && isset( $node->settings ) && is_object( $node->settings ) ) {
				$node->settings = clone $node->settings;
			}
		}
	}

	/**
	 * First heading module with tag === 'h1', in node-array order (not
	 * document order — the same "first match" contract Elementor's
	 * patch_first_h1_heading() uses, cheap and deterministic for a fix).
	 *
	 * @param array  $nodes
	 * @param string $text
	 * @param mixed  $before
	 * @return bool
	 */
	private static function patch_first_h1_module( array $nodes, string $text, &$before ): bool {
		foreach ( $nodes as $node ) {
			if ( isset( $node->type ) && 'module' === $node->type
				&& isset( $node->settings->type ) && 'heading' === $node->settings->type
				&& isset( $node->settings->tag ) && 'h1' === $node->settings->tag ) {
				$before                   = $node->settings->heading ?? '';
				$node->settings->heading = $text;
				return true;
			}
		}
		return false;
	}

	/**
	 * Insert a new Heading module (set to H1) as the first child of the
	 * layout's first row/column, or first box module, when nothing on the
	 * page has an H1 at all. Every node is cloned before anything
	 * is mutated so FLBuilderModel's own object cache is never touched —
	 * only the local copy in $nodes is changed, and only written back to the
	 * DB by the caller once both published and draft succeed.
	 *
	 * @param array  $nodes   Layout nodes (published or draft), by reference.
	 * @param string $text
	 * @param string $node_id Pre-generated id, shared by the published/draft calls.
	 * @return bool
	 */
	private static function insert_h1_module( array &$nodes, string $text, string $node_id ): bool {
		if ( ! isset( \FLBuilderModel::$modules['heading'] ) ) {
			return false;
		}

		foreach ( $nodes as $k => $n ) {
			$nodes[ $k ] = clone $n;
		}
		self::deep_clone_settings( $nodes );

		$root = null;
		foreach ( $nodes as $n ) {
			if ( empty( $n->parent ) && ( null === $root || $n->position < $root->position ) ) {
				$root = $n;
			}
		}
		if ( null === $root ) {
			return false;
		}

		$target = null;
		$chain  = array( $root );

		if ( 'row' === $root->type ) {
			$group = self::lowest_position_child( $nodes, $root->node, 'column-group' );
			if ( null === $group ) {
				return false;
			}
			$target = self::lowest_position_child( $nodes, $group->node, 'column' );
			if ( null === $target ) {
				return false;
			}
			$chain = array( $root, $group, $target );
		} elseif ( 'module' === $root->type && isset( $root->settings->type ) && 'box' === $root->settings->type ) {
			$target = $root;
		} else {
			return false;
		}

		foreach ( $chain as $n ) {
			if ( ! empty( $n->template_id ) ) {
				return false;
			}
		}

		$settings          = clone \FLBuilderModel::get_module_defaults( 'heading' );
		$settings->heading = $text;
		$settings->tag     = 'h1';

		foreach ( $nodes as $n ) {
			if ( isset( $n->parent ) && $n->parent === $target->node ) {
				++$n->position;
			}
		}

		$nodes[ $node_id ] = (object) array(
			'node'     => $node_id,
			'type'     => 'module',
			'parent'   => $target->node,
			'position' => 0,
			'settings' => $settings,
		);

		return true;
	}

	/**
	 * The lowest-position direct child of $parent_id whose type is $type.
	 *
	 * @param array  $nodes
	 * @param string $parent_id
	 * @param string $type
	 * @return object|null
	 */
	private static function lowest_position_child( array $nodes, string $parent_id, string $type ) {
		$best = null;
		foreach ( $nodes as $n ) {
			if ( isset( $n->parent ) && $parent_id === $n->parent && isset( $n->type ) && $type === $n->type ) {
				if ( null === $best || $n->position < $best->position ) {
					$best = $n;
				}
			}
		}
		return $best;
	}

	/**
	 * @param array $nodes
	 * @param array $counts find-string => running occurrence count.
	 * @return void
	 */
	private static function count_module_text( array $nodes, array &$counts ): void {
		foreach ( $nodes as $node ) {
			if ( ! isset( $node->type ) || 'module' !== $node->type || ! isset( $node->settings->type ) ) {
				continue;
			}
			$field = self::TEXT_SETTINGS_BY_MODULE[ $node->settings->type ] ?? null;
			if ( null === $field || ! isset( $node->settings->{$field} ) || ! is_string( $node->settings->{$field} ) ) {
				continue;
			}
			$value = $node->settings->{$field};
			foreach ( $counts as $find => $c ) {
				if ( '' !== $find ) {
					$counts[ $find ] += substr_count( $value, $find );
				}
			}
		}
	}

	/**
	 * @param array  $nodes
	 * @param string $find
	 * @param string $replace
	 * @param array  $touched node_id.field => {before, after}
	 * @return void
	 */
	private static function replace_module_text( array $nodes, string $find, string $replace, array &$touched ): void {
		foreach ( $nodes as $node ) {
			if ( ! isset( $node->type ) || 'module' !== $node->type || ! isset( $node->settings->type ) ) {
				continue;
			}
			$field = self::TEXT_SETTINGS_BY_MODULE[ $node->settings->type ] ?? null;
			if ( null === $field || ! isset( $node->settings->{$field} ) || ! is_string( $node->settings->{$field} ) ) {
				continue;
			}
			if ( false === strpos( $node->settings->{$field}, $find ) ) {
				continue;
			}
			$before                    = $node->settings->{$field};
			$node->settings->{$field} = str_replace( $find, $replace, $before );
			$touched[ ( $node->node ?? '' ) . '.' . $field ] = array(
				'before' => $before,
				'after'  => $node->settings->{$field},
			);
		}
	}

	/**
	 * Structural render of a flat node array in `parent`/`position` order —
	 * headings/rich-text/photo produce output, every other node is a pure
	 * container that only recurses into its own children.
	 *
	 * @param array  $nodes     Full flat node array (id => stdClass).
	 * @param string $parent_id '' for root-level nodes.
	 * @return string
	 */
	private static function render_nodes( array $nodes, string $parent_id ): string {
		$children = array();
		foreach ( $nodes as $node ) {
			$node_parent = isset( $node->parent ) ? (string) $node->parent : '';
			if ( $node_parent === $parent_id ) {
				$children[] = $node;
			}
		}
		usort(
			$children,
			static function ( $a, $b ) {
				return ( $a->position ?? 0 ) <=> ( $b->position ?? 0 );
			}
		);

		$html = '';
		foreach ( $children as $node ) {
			$type = $node->type ?? '';
			if ( 'module' === $type ) {
				$module_type = $node->settings->type ?? '';
				if ( 'heading' === $module_type ) {
					$tag   = preg_match( '/^h[1-6]$/', (string) ( $node->settings->tag ?? '' ) ) ? $node->settings->tag : 'h2';
					$html .= '<' . $tag . '>' . wp_kses_post( (string) ( $node->settings->heading ?? '' ) ) . '</' . $tag . '>';
				} elseif ( 'rich-text' === $module_type ) {
					$html .= '<p>' . wp_kses_post( (string) ( $node->settings->text ?? '' ) ) . '</p>';
				} elseif ( 'photo' === $module_type ) {
					$src = (string) ( $node->settings->photo_src ?? '' );
					if ( '' !== $src ) {
						$alt = (string) ( $node->settings->alt ?? '' );
						// Only emit the attribute when there's real alt text —
						// an empty alt="" would read as "has alt" to the images
						// checker (rendered <img> tag alt presence) and mask a
						// genuinely missing alt the same way the published
						// render (no alt attribute at all when none is set)
						// already doesn't.
						$html .= '<img src="' . esc_url( $src ) . '"' . ( '' !== $alt ? ' alt="' . esc_attr( $alt ) . '"' : '' ) . '>';
					}
				}
			}
			// Containers (row/column) and modules alike may have children
			// in the flat array — recurse regardless of type.
			$html .= self::render_nodes( $nodes, (string) ( $node->node ?? '' ) );
		}
		return $html;
	}
}
