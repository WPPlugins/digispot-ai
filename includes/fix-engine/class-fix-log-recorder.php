<?php
/**
 * SEO change log: capture.
 *
 * Hooks the post-meta and option write paths for Digispot's SEO fields, so a
 * change is logged no matter which screen, bulk tool, importer, AI action or
 * agent made it. Code that knows better than the request what a change is
 * (fix engine, AI, importer) wraps its writes in begin()/end() to set the
 * source, batch and fix id; everything else gets a per-request batch and a
 * source guessed from the request (REST route, admin-ajax action, cron, CLI,
 * application password).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-fix-log.php';

class Digispot_Fix_Log_Recorder {

	/** Sources shown in the history; anything else is stored as 'manual'. */
	const SOURCES = array( 'editor', 'quick_edit', 'bulk', 'manual', 'ai', 'fix', 'import', 'agent', 'cli', 'system', 'link_suggestion', 'link_health' );

	/** @var array[] Context stack (source, batch_id, fix_id, agent, note). */
	private static $stack = array();

	/** @var int Nesting depth of pause(); > 0 means nothing is recorded. */
	private static $paused = 0;

	/** @var string Batch id shared by every change of this request without an explicit batch. */
	private static $request_batch = '';

	/** @var string Route of the REST request being served. */
	private static $rest_route = '';

	/** @var array meta_id|object:key => value before the write. */
	private static $pending = array();

	public static function init(): void {
		Digispot_Fix_Log::ensure_table();

		add_action( 'update_post_meta', array( __CLASS__, 'before_meta_update' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'after_meta_update' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'after_meta_add' ), 10, 4 );
		add_action( 'delete_post_meta', array( __CLASS__, 'before_meta_delete' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'after_meta_delete' ), 10, 4 );
		add_action( 'updated_option', array( __CLASS__, 'after_option_update' ), 10, 3 );
		add_action( 'added_option', array( __CLASS__, 'after_option_add' ), 10, 2 );

		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'note_rest_route' ), 5, 3 );

		add_action( Digispot_Fix_Log::CRON_HOOK, array( 'Digispot_Fix_Log', 'prune' ) );
		add_action( 'init', array( 'Digispot_Fix_Log', 'schedule' ) );
	}

	/* ---------------------------------------------------------- context */

	/**
	 * Start a context. Unset keys inherit from the enclosing context.
	 *
	 * @param array $context source, batch_id, fix_id, agent, note.
	 */
	public static function begin( array $context ): void {
		$parent        = self::context();
		$set           = array_filter(
			$context,
			static function ( $v ) {
				return '' !== (string) $v;
			}
		);
		// Who made the change beats the feature it went through: an AI agent's
		// write stays the agent's even when a feature opens its own context.
		if ( self::$stack && 'agent' === ( $parent['source'] ?? '' ) ) {
			unset( $set['source'], $set['agent'] );
		}
		self::$stack[] = array_merge( $parent, $set );
	}

	/** Whether a caller has opened an explicit context. */
	public static function in_context(): bool {
		return (bool) self::$stack;
	}

	public static function end(): void {
		array_pop( self::$stack );
	}

	/** Run $fn inside a context and always close it. */
	public static function run( array $context, callable $fn ) {
		self::begin( $context );
		try {
			return $fn();
		} finally {
			self::end();
		}
	}

	public static function pause(): void {
		++self::$paused;
	}

	public static function resume(): void {
		self::$paused = max( 0, self::$paused - 1 );
	}

	/** The active context, falling back to request-level defaults. */
	public static function context(): array {
		if ( self::$stack ) {
			return end( self::$stack );
		}
		if ( '' === self::$request_batch ) {
			self::$request_batch = wp_generate_uuid4();
		}
		list( $source, $agent ) = self::detect_source();
		return array(
			'source'   => $source,
			'batch_id' => self::$request_batch,
			'fix_id'   => '',
			'agent'    => $agent,
			'note'     => '',
		);
	}

	/**
	 * rest_request_before_callbacks: remember the route for source detection.
	 *
	 * @param mixed           $response Response so far (returned unchanged).
	 * @param array           $handler  Handler.
	 * @param WP_REST_Request $request  Request.
	 */
	public static function note_rest_route( $response, $handler, $request ) {
		if ( $request instanceof WP_REST_Request ) {
			self::$rest_route = (string) $request->get_route();
			// Digispot's own screens say where an /update-content write came
			// from (Quick Edit, AI Fixes, the editor panel) and group a
			// multi-page run under one batch id for "Undo all".
			if ( '/digispot-ai/v1/update-content' === strtolower( self::$rest_route ) ) {
				$source = sanitize_key( (string) $request->get_param( 'change_source' ) );
				if ( in_array( $source, array( 'ai', 'quick_edit', 'editor', 'bulk' ), true ) ) {
					self::$rest_source = $source;
				}
				$batch = (string) $request->get_param( 'change_batch' );
				if ( preg_match( '/^[A-Za-z0-9._:-]{8,64}$/', $batch ) ) {
					self::$request_batch = $batch;
				}
			}
		}
		return $response;
	}

	/** @var string Source a Digispot screen declared for this REST write ('' = detect). */
	private static $rest_source = '';

	/** @return array{0: string, 1: string} Source and agent name. */
	private static function detect_source(): array {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return array( 'cli', '' );
		}
		if ( wp_doing_cron() ) {
			return array( 'system', '' );
		}
		// Application passwords are how MCP clients and scripts authenticate.
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? (string) rest_get_authenticated_app_password() : '';
		if ( '' !== $uuid ) {
			$name = '';
			if ( class_exists( 'WP_Application_Passwords' ) ) {
				$item = WP_Application_Passwords::get_user_application_password( get_current_user_id(), $uuid );
				$name = is_array( $item ) ? (string) $item['name'] : '';
			}
			return array( 'agent', $name );
		}
		if ( '' !== self::$rest_source ) {
			return array( self::$rest_source, '' );
		}
		if ( '' !== self::$rest_route ) {
			return array( self::source_for_route( self::$rest_route ), '' );
		}
		if ( wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only classification.
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			if ( in_array( $action, array( 'inline-save', 'digispot_list_save_seo' ), true ) ) {
				return array( 'quick_edit', '' );
			}
			if ( 'digispot_bulk_seo' === $action ) {
				return array( 'bulk', '' );
			}
			return array( 0 === strpos( $action, 'elementor' ) ? 'editor' : 'manual', '' );
		}
		// phpcs:disable WordPress.Security.NonceVerification -- read-only classification.
		if ( isset( $_REQUEST['bulk_edit'] ) ) {
			return array( 'bulk', '' );
		}
		if ( isset( $_POST['action'] ) && 'editpost' === $_POST['action'] ) {
			return array( 'editor', '' );
		}
		// phpcs:enable
		return array( 'manual', '' );
	}

	/** Map a REST route to a change source. */
	public static function source_for_route( string $route ): string {
		$route = strtolower( $route );
		if ( 0 === strpos( $route, '/wp/v2/' ) ) {
			return 'editor';
		}
		if ( 0 === strpos( $route, '/wp-abilities/' ) || false !== strpos( $route, '/mcp' ) ) {
			return 'agent';
		}
		if ( 0 === strpos( $route, '/digispot-ai/v1/fix/' ) ) {
			return 'fix';
		}
		if ( preg_match( '#/(ai/|elementor/generate|[a-z-]*generate)#', $route ) ) {
			return 'ai';
		}
		if ( preg_match( '#/(migrat|seo-csv/import|import)#', $route ) ) {
			return 'import';
		}
		if ( false !== strpos( $route, 'bulk' ) ) {
			return 'bulk';
		}
		return 'manual';
	}

	/* ------------------------------------------------------- tracked keys */

	/** Post meta keys whose changes are logged. */
	public static function meta_keys(): array {
		static $keys = null;
		if ( null === $keys ) {
			/**
			 * Filter the post meta keys recorded in the SEO change history.
			 *
			 * @param string[] $keys Meta keys.
			 */
			$keys = array_flip(
				(array) apply_filters(
					'digispot_fix_log_meta_keys',
					array(
						'_digispot_meta_title',
						'_digispot_meta_description',
						'_digispot_meta_robots',
						'_digispot_canonical_url',
						'_digispot_focus_keyword',
						'_digispot_secondary_keywords',
						'_digispot_og_title',
						'_digispot_og_description',
						'_digispot_og_image',
						'_digispot_twitter_title',
						'_digispot_twitter_description',
						'_digispot_twitter_image',
						'_digispot_social_cards_image',
						'_digispot_social_cards_source',
						'_digispot_social_unified',
						'_digispot_schema_markup',
						'_digispot_schema_fields',
						'_digispot_schema_mode',
						'_digispot_site_schema',
						'_digispot_local_location',
						'_digispot_gtin',
						'_digispot_mpn',
						'_digispot_brand',
						'_digispot_primary_category',
						'_digispot_primary_product_cat',
						'_digispot_lcp_image',
						'_wp_attachment_image_alt',
					)
				)
			);
		}
		return $keys;
	}

	/** Site options whose changes are logged. */
	public static function option_names(): array {
		$names = array( 'blog_public', 'digispot_titles_meta', 'digispot_image_attributes', 'digispot_lcp_rules', 'digispot_woocommerce', 'digispot_google_site_verification', 'digispot_exclude_posts' );
		if ( class_exists( 'Digispot_Theme_Compat' ) ) {
			$names[] = Digispot_Theme_Compat::OPTION_TITLE_REWRITE;
		}
		/**
		 * Filter the options recorded in the SEO change history.
		 *
		 * @param string[] $names Option names.
		 */
		return (array) apply_filters( 'digispot_fix_log_options', $names );
	}

	private static function tracks_post( int $post_id, string $key ): bool {
		// Primary terms are one key per taxonomy (`_digispot_primary_{taxonomy}`).
		if ( self::$paused || $post_id <= 0 || ! ( isset( self::meta_keys()[ $key ] ) || 0 === strpos( $key, '_digispot_primary_' ) ) ) {
			return false;
		}
		$post = get_post( $post_id );
		return $post && 'revision' !== $post->post_type && 'auto-draft' !== $post->post_status;
	}

	/* ------------------------------------------------------- meta hooks */

	public static function before_meta_update( $meta_id, $object_id, $meta_key, $value ): void {
		if ( self::tracks_post( (int) $object_id, (string) $meta_key ) ) {
			self::$pending[ 'u' . $meta_id ] = get_post_meta( (int) $object_id, (string) $meta_key, true );
		}
	}

	public static function after_meta_update( $meta_id, $object_id, $meta_key, $value ): void {
		$slot = 'u' . $meta_id;
		if ( ! array_key_exists( $slot, self::$pending ) ) {
			return;
		}
		$before = self::$pending[ $slot ];
		unset( self::$pending[ $slot ] );
		if ( ! Digispot_Fix_Log::same( $before, $value ) ) {
			self::record( 'post', (int) $object_id, (string) $meta_key, 'update', $before, $value );
		}
	}

	public static function after_meta_add( $meta_id, $object_id, $meta_key, $value ): void {
		if ( self::tracks_post( (int) $object_id, (string) $meta_key ) && ! self::is_blank( $value ) ) {
			self::record( 'post', (int) $object_id, (string) $meta_key, 'add', null, $value );
		}
	}

	public static function before_meta_delete( $meta_ids, $object_id, $meta_key, $value ): void {
		if ( self::tracks_post( (int) $object_id, (string) $meta_key ) ) {
			self::$pending[ 'd' . $object_id . ':' . $meta_key ] = get_post_meta( (int) $object_id, (string) $meta_key, true );
		}
	}

	public static function after_meta_delete( $meta_ids, $object_id, $meta_key, $value ): void {
		$slot = 'd' . $object_id . ':' . $meta_key;
		if ( ! array_key_exists( $slot, self::$pending ) ) {
			return;
		}
		$before = self::$pending[ $slot ];
		unset( self::$pending[ $slot ] );
		if ( ! self::is_blank( $before ) ) {
			self::record( 'post', (int) $object_id, (string) $meta_key, 'delete', $before, null );
		}
	}

	/* ----------------------------------------------------- option hooks */

	public static function after_option_update( $option, $old, $value ): void {
		if ( ! self::$paused && in_array( $option, self::option_names(), true ) && ! Digispot_Fix_Log::same( $old, $value ) ) {
			self::record( 'option', 0, (string) $option, 'update', $old, $value );
		}
	}

	public static function after_option_add( $option, $value ): void {
		if ( ! self::$paused && in_array( $option, self::option_names(), true ) ) {
			self::record( 'option', 0, (string) $option, 'add', null, $value );
		}
	}

	/* ------------------------------------------------ explicit records */

	/**
	 * Record one change under the active context. Never throws: history must
	 * not break the write it describes.
	 */
	public static function record( string $object_type, int $object_id, string $field, string $kind, $before, $after, string $note = '' ): int {
		if ( self::$paused ) {
			return 0;
		}
		try {
			$ctx    = self::context();
			$source = in_array( $ctx['source'], self::SOURCES, true ) ? $ctx['source'] : 'manual';
			return Digispot_Fix_Log::insert(
				array(
					'object_type' => $object_type,
					'object_id'   => $object_id,
					'field'       => $field,
					'kind'        => $kind,
					'before'      => $before,
					'after'       => $after,
					'batch_id'    => $ctx['batch_id'],
					'fix_id'      => $ctx['fix_id'],
					'source'      => $source,
					'agent'       => $ctx['agent'],
					'note'        => '' !== $note ? $note : $ctx['note'],
				)
			);
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error( 'SEO change log write failed: ' . $e->getMessage() );
			}
			return 0;
		}
	}

	/** Record a page-schema row change (before/after from Digispot_Fix_Log::page_schema_snapshot()). */
	public static function record_page_schema( int $post_id, ?array $before, ?array $after ): void {
		if ( self::$paused || ( null === $before && null === $after ) || Digispot_Fix_Log::same( $before, $after ) ) {
			return;
		}
		$kind = null === $before ? 'add' : ( null === $after ? 'delete' : 'update' );
		self::record( 'post', $post_id, '@page_schema', $kind, $before, $after );
	}

	/** Record a content/title/builder change (snapshots from Digispot_Fix_Log::content_snapshot()). */
	public static function record_content( int $post_id, array $before, array $after ): void {
		if ( ! Digispot_Fix_Log::same( $before, $after ) ) {
			self::record( 'post', $post_id, '@content', 'update', $before, $after );
		}
	}

	private static function is_blank( $value ): bool {
		return null === $value || '' === $value || array() === $value;
	}
}
