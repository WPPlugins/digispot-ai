<?php
/**
 * In-builder SEO dock bootstrap.
 *
 * Mounts the same SeoPanelCore the Gutenberg sidebar uses, floating inside
 * the Elementor editor / Beaver Builder UI (never in a read-only builder —
 * Divi/Bricks/WPBakery have no editor_hooks()). One shared bundle
 * (digispot-ai-builder-panel.js) picks the right bridge by builderId; see
 * src/editors/builder-panel/main.tsx.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Builder_Panel {

	/** @var array|null Set by enqueue(), read by footer(). */
	private static $bootstrap = null;

	/** @var bool Guards against registering the same adapter's hooks twice. */
	private static $registered = false;

	/**
	 * Elementor's editor lives on an admin URL (wp-admin/post.php?action=elementor),
	 * whose request never fires the front-end-only `wp` action; Beaver
	 * Builder's editor lives on the FRONT END (a real post URL + ?fl_builder),
	 * where its own is_editor_request() needs the main query already parsed
	 * (not true yet at `init` — only true once `wp` fires). No single hook
	 * covers both contexts, so both are tried; $registered stops a second
	 * (impossible in practice, since one request is never both) attempt.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'maybe_register' ), 20 );
		add_action( 'wp', array( __CLASS__, 'maybe_register' ) );
	}

	/**
	 * Registers the current builder's own enqueue/footer hooks. Post id and
	 * capability aren't resolvable yet at init for every builder (Beaver's
	 * query isn't parsed until the `wp` hook) — both checks happen inside
	 * enqueue()/footer() instead, once their hook has actually fired.
	 *
	 * @return void
	 */
	public static function maybe_register(): void {
		if ( self::$registered ) {
			return;
		}

		if ( ! function_exists( 'digispot_module_enabled' ) || ! digispot_module_enabled( 'seo_analysis' ) ) {
			return;
		}

		$adapter = Digispot_Builder_Registry::instance()->current_editor();
		if ( ! $adapter ) {
			return;
		}

		$hooks = $adapter->editor_hooks();
		if ( empty( $hooks['enqueue'] ) || empty( $hooks['footer'] ) ) {
			return;
		}

		self::$registered = true;

		add_action(
			$hooks['enqueue'],
			function () use ( $adapter ) {
				self::enqueue( $adapter );
			}
		);
		add_action(
			$hooks['footer'],
			function () use ( $adapter ) {
				self::footer( $adapter );
			}
		);
	}

	/**
	 * @param Digispot_Builder_Adapter $adapter
	 * @return int Post id, or 0 when it can't be resolved yet.
	 */
	private static function resolve_post_id( Digispot_Builder_Adapter $adapter ): int {
		if ( 'elementor' === $adapter->id() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only id lookup, capability-checked below.
			return isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		}
		// Beaver Builder: the `wp` hook (fl_builder_ui_enqueue_scripts fires
		// after it) has already parsed the main query by this point.
		return (int) get_queried_object_id();
	}

	/**
	 * @param Digispot_Builder_Adapter $adapter
	 * @return WP_Post|null Resolved + capability-checked post, or null to skip.
	 */
	private static function authorized_post( Digispot_Builder_Adapter $adapter ) {
		$post_id = self::resolve_post_id( $adapter );
		if ( ! $post_id || ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
			return null;
		}
		return get_post( $post_id );
	}

	/**
	 * @param Digispot_Builder_Adapter $adapter
	 * @return void
	 */
	private static function enqueue( Digispot_Builder_Adapter $adapter ): void {
		$post = self::authorized_post( $adapter );
		if ( ! $post ) {
			return;
		}

		// digispot_register_design_tokens() needs to run before our own CSS
		// enqueues so the --ds-* custom properties exist for it to reference.
		digispot_register_design_tokens();
		$css_file = DIGISPOT_AI_PLUGIN_DIR . 'admin/css/digispot-ai-builder-panel.css';
		wp_enqueue_style(
			'digispot-ai-builder-panel',
			DIGISPOT_AI_PLUGIN_URL . 'admin/css/digispot-ai-builder-panel.css',
			array( 'wp-components', 'digispot-tokens' ),
			file_exists( $css_file ) ? filemtime( $css_file ) : DIGISPOT_AI_VERSION
		);

		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/core/module-helpers.php';
		$bootstrap                   = digispot_live_score_bootstrap_data( $post );
		$bootstrap['builderId']      = $adapter->id();
		$bootstrap['builderLabel']   = $adapter->label();
		$bootstrap['canWrite']       = $adapter->can_write();
		$bootstrap['readonlyReason'] = $adapter->readonly_reason();
		$bootstrap['adminUrl']       = admin_url( '/' );

		// Same coexist computation as enqueue_gutenberg_editor_assets()
		// (class-digispot-ai.php) — which plugin prints the SEO tags, so the
		// panel can say when values set here aren't shown on the site yet.
		$coexist = array(
			'headOwner' => null,
			'importUrl' => null,
			'imported'  => false,
		);
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-migration-detector.php';
		$coexist_state = Digispot_Migration_Detector::coexist_state();
		if ( null !== $coexist_state ) {
			$coexist['headOwner'] = $coexist_state['owner'];
			if ( current_user_can( 'manage_options' ) ) {
				$coexist['importUrl'] = admin_url( 'admin.php?page=digispot-ai' ) . '#/settings/migration' . ( $coexist_state['source'] ? '?source=' . rawurlencode( $coexist_state['source'] ) : '' );
				$coexist['imported']  = $coexist_state['imported'];
			}
		}
		$bootstrap['coexist'] = $coexist;

		self::$bootstrap = $bootstrap;
	}

	/**
	 * @param Digispot_Builder_Adapter $adapter
	 * @return void
	 */
	private static function footer( Digispot_Builder_Adapter $adapter ): void {
		if ( ! self::authorized_post( $adapter ) ) {
			return;
		}
		// et_fb_ignore_iframe: Divi's front-end builder preview iframe skips
		// nodes with this class when copying the page into its own frame —
		// harmless outside Divi, and free protection if a site runs both.
		echo '<div id="digispot-builder-panel-root" class="et_fb_ignore_iframe"></div>';

		if ( null === self::$bootstrap ) {
			return; // enqueue() never ran or bailed — nothing to mount.
		}

		// Elementor's editor template calls remove_all_actions('wp_footer')
		// and only re-adds wp_print_footer_scripts() + its own callbacks
		// (core/editor/editor.php) — a script enqueued the normal way
		// earlier (during elementor/editor/after_enqueue_scripts) is never
		// reliably flushed by that reduced hook set, so nothing printed this
		// way is guaranteed to reach the page (verified live: neither our own
		// bundle NOR wp-element/wp-components printed without this). Print
		// everything explicitly here instead, independent of the WP_Scripts
		// queue: wp_print_scripts() with explicit handles still works because
		// it prints immediately rather than waiting for a hook to flush the
		// queue. wp-core-data/wp-block-editor are SocialCardsUnified's own
		// deps — SeoPanelCore imports that module even though it only renders
		// it for the Gutenberg bridge, so its top-level `const { useEntityProp
		// } = wp.coreData` etc. still run the instant this bundle evaluates.
		// wp-element/components/api-request/i18n/data first (synchronous,
		// non-module — they run to completion before our deferred module
		// script below even starts), then our own bootstrap + module tag.
		wp_print_scripts( array( 'wp-element', 'wp-components', 'wp-api-request', 'wp-i18n', 'wp-data', 'wp-core-data', 'wp-block-editor' ) );

		echo '<script>window.digispotBuilderPanel = ' . wp_json_encode( self::$bootstrap, JSON_HEX_TAG | JSON_HEX_AMP ) . ';</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$js_file = DIGISPOT_AI_PLUGIN_DIR . 'admin/js/digispot-ai-builder-panel.js';
		$ver     = file_exists( $js_file ) ? filemtime( $js_file ) : DIGISPOT_AI_VERSION;

		// Registered only so WordPress can build this bundle's translations
		// (wp.i18n.setLocaleData, printed as a classic inline script ahead of
		// the module). The module tag itself is printed directly below.
		wp_register_script( 'digispot-ai-builder-panel', DIGISPOT_AI_PLUGIN_URL . 'admin/js/digispot-ai-builder-panel.js', array( 'wp-i18n' ), $ver, true );
		Digispot_Script_Translations::set( 'digispot-ai-builder-panel' );
		$translations = wp_scripts()->print_translations( 'digispot-ai-builder-panel', false );
		if ( $translations ) {
			wp_print_inline_script_tag( $translations, array( 'id' => 'digispot-ai-builder-panel-js-translations' ) );
		}

		wp_print_script_tag(
			array(
				'type' => 'module',
				'src'  => esc_url( DIGISPOT_AI_PLUGIN_URL . 'admin/js/digispot-ai-builder-panel.js?ver=' . $ver ),
			)
		);
	}
}
