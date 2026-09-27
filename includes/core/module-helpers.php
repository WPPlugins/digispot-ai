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

	$defaults_off = array( 'llms_txt', 'crawl_log' );
	$map          = get_option( 'digispot_enabled_modules', array() );

	if ( is_array( $map ) && array_key_exists( $module_id, $map ) ) {
		return (bool) $map[ $module_id ];
	}

	return ! in_array( $module_id, $defaults_off, true );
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
