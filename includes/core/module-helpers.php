<?php
/**
 * Shared module-enabled helper.
 *
 * Reads digispot_enabled_modules directly (not the registry) so it works at
 * file-load time before plugins_loaded@20 boots the registry.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Whether a Digispot module is enabled per stored preference + documented defaults.
 *
 * @param string $module_id Module slug (redirects, seo_analysis, sitemap, …).
 */
function digispot_module_enabled( string $module_id ): bool {
	if ( 'core' === $module_id ) {
		return true;
	}

	$defaults_off = array( 'llms_txt', 'crawl_log', 'auto_links', 'analytics_tag' );
	$map          = get_option( 'digispot_enabled_modules', array() );

	if ( is_array( $map ) && array_key_exists( $module_id, $map ) ) {
		return (bool) $map[ $module_id ];
	}

	return ! in_array( $module_id, $defaults_off, true );
}

/**
 * Whether the live-score preview (POST /seo-audit/preview and the editor
 * bundles that call it) is on for this site: the seo_analysis module plus
 * the digispot_live_score_enabled kill switch (no settings UI yet).
 * Single source of truth for both editor bootstraps
 * (digispot_live_score_bootstrap_data()) and Digispot_Preview_Endpoint::handle().
 */
function digispot_live_score_enabled(): bool {
	return digispot_module_enabled( 'seo_analysis' ) && apply_filters( 'digispot_live_score_enabled', true );
}

/**
 * window.digispotLiveScore bootstrap data, identical for the Gutenberg editor
 * (enqueue_gutenberg_editor_assets()) and the Classic metabox
 * (Digispot_SEO_Metabox::enqueue_assets()) — previously built twice.
 *
 * @param WP_Post|null $post The post being edited.
 * @return array{enabled:bool,restRoot:string,nonce:string,postId:int,postType:string,debounceMs:int,instantRules:array,isBuilder:bool}
 */
function digispot_live_score_bootstrap_data( $post ): array {
	require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
	require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-source.php';

	return array(
		'enabled'      => digispot_live_score_enabled(),
		'restRoot'     => esc_url_raw( rest_url( 'digispot-ai/v1/' ) ),
		'nonce'        => wp_create_nonce( 'wp_rest' ),
		'postId'       => $post ? $post->ID : 0,
		'postType'     => $post ? $post->post_type : 'post',
		'debounceMs'   => (int) apply_filters( 'digispot_live_score_debounce_ms', 800 ),
		'instantRules' => ( new Digispot_SEO_Analyzer() )->instant_rules(),
		'isBuilder'    => $post ? ( '' !== Digispot_Builder_Registry::builder_for( $post ) ) : false,
	);
}

/**
 * Whether outbound HTTP checks should verify TLS certificates. Local, development
 * and staging environments (self-signed certs) are exempt; production always verifies.
 */
function digispot_ai_sslverify(): bool {
	return ! in_array( wp_get_environment_type(), array( 'local', 'development', 'staging' ), true );
}

/**
 * Filesystem path of the generated-sitemap folder (uploads/digispot-ai/sitemap/).
 */
function digispot_ai_sitemap_dir(): string {
	$uploads = wp_upload_dir();
	return trailingslashit( $uploads['basedir'] ) . 'digispot-ai/sitemap/';
}

/**
 * Public URL of the generated-sitemap folder, with trailing slash.
 */
function digispot_ai_sitemap_url(): string {
	$uploads = wp_upload_dir();
	return trailingslashit( $uploads['baseurl'] ) . 'digispot-ai/sitemap/';
}

/**
 * Attach inline JS to a src-less, footer-printed handle so it goes through the
 * enqueue system (no raw script tags in templates). Safe to call from any
 * render callback that runs before admin_print_footer_scripts / wp_footer.
 *
 * @param string   $id   Short unique id; becomes handle digispot-ai-inline-{id}.
 * @param string   $js   JavaScript source (no wrapping tags).
 * @param string[] $deps Script dependencies.
 */
function digispot_ai_add_inline_script( string $id, string $js, array $deps = array( 'jquery' ) ): void {
	$handle = 'digispot-ai-inline-' . $id;
	if ( ! wp_script_is( $handle, 'registered' ) ) {
		wp_register_script( $handle, false, $deps, DIGISPOT_AI_VERSION, true );
	}
	wp_enqueue_script( $handle );
	wp_add_inline_script( $handle, $js );
}

/**
 * Attach inline CSS to a src-less style handle. Enqueued during
 * admin_enqueue_scripts it prints in <head>; enqueued later (metabox, widget,
 * notice) WordPress prints it as a late style in the footer.
 *
 * @param string $id  Short unique id; becomes handle digispot-ai-inline-{id}.
 * @param string $css CSS source (no wrapping tags).
 */
function digispot_ai_add_inline_style( string $id, string $css ): void {
	$handle = 'digispot-ai-inline-' . $id;
	if ( ! wp_style_is( $handle, 'registered' ) ) {
		wp_register_style( $handle, false, array(), DIGISPOT_AI_VERSION );
	}
	wp_enqueue_style( $handle );
	wp_add_inline_style( $handle, $css );
}

/**
 * Every other SEO plugin currently active, in priority order. Single source
 * of truth for "another SEO plugin" detection: the migration head-owner
 * check, the coexistence notice/editor hint, and the audit's SEO-plugin
 * conflict check all read this same list instead of their own defined()/
 * class_exists() checks.
 *
 * @return string[] Display names of active competing SEO plugins.
 */
function digispot_other_seo_plugins_active() {
	/**
	 * Filters the SEO plugins Digispot AI stands down for. Keys are display
	 * names, values whether that plugin is active.
	 *
	 * @param array<string,bool> $plugins
	 */
	$plugins = apply_filters(
		'digispot_other_seo_plugins',
		array(
			'Yoast SEO'         => defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options', false ),
			'Rank Math'         => defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath', false ),
			'All in One SEO'    => defined( 'AIOSEO_VERSION' ) || class_exists( 'AIOSEO\\Plugin\\AIOSEO', false ),
			'SEOPress'          => defined( 'SEOPRESS_VERSION' ),
			'The SEO Framework' => defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'the_seo_framework' ),
		)
	);
	$active = array();
	if ( is_array( $plugins ) ) {
		foreach ( $plugins as $name => $is_active ) {
			if ( $is_active ) {
				$active[] = (string) $name;
			}
		}
	}
	return $active;
}

/**
 * Name of another SEO plugin that owns the <head>, or false when none is
 * active: the first (highest-priority) entry of digispot_other_seo_plugins_active().
 *
 * @return string|false
 */
function digispot_other_seo_plugin_active() {
	$active = digispot_other_seo_plugins_active();
	return $active ? $active[0] : false;
}

/**
 * Merge new robots directives into a stored robots meta value.
 *
 * $set goes first; every stored directive not in $covered (compared
 * case-insensitively) is kept after it, so an edit that only changes
 * index/follow leaves max-snippet, noarchive and the like alone.
 *
 * @param string   $stored  Stored `_digispot_meta_robots` value (comma list).
 * @param string[] $set     Directives to write.
 * @param string[] $covered Lowercase directives the caller owns and replaces.
 * @return string Comma-separated robots value.
 */
function digispot_merge_robots( $stored, array $set, array $covered ): string {
	$extra = array_filter(
		array_map( 'trim', explode( ',', (string) $stored ) ),
		function ( $directive ) use ( $covered ) {
			return '' !== $directive && ! in_array( strtolower( $directive ), $covered, true );
		}
	);
	return implode( ',', array_merge( $set, $extra ) );
}
