<?php
/**
 * Theme and page-builder compatibility for the head output.
 *
 * - Genesis: told Digispot handles SEO, so it drops its own title/description;
 *   any per-page Genesis SEO setting (noindex/nofollow/title/description/
 *   canonical) is still read as a fallback so upgrading customers keep it.
 * - Bricks: detection only, same as Divi (no licensed copy to verify its
 *   filters against); the Theme & Cache card tells the owner where to turn
 *   Bricks' own SEO output off.
 * - Official AMP plugin, reader mode: our tags go into the AMP head; AMP's own
 *   canonical printer is removed (its title already passes through our filters).
 * - Divi: detection only; the Theme & Cache card tells the owner where to turn
 *   Divi's SEO options off.
 * - Hello Elementor: its excerpt-based meta description is switched off
 *   (`hello_elementor_description_meta_tag`), so a page has one description.
 * - Title rewrite for themes without `title-tag` support (opt-in).
 *
 * Everything here applies only while Digispot owns the head.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Theme_Compat {

	const OPTION_TITLE_REWRITE = 'digispot_title_rewrite';

	/** Divi theme options that make Divi print its own title/description/canonical. */
	const DIVI_SEO_OPTIONS = array(
		'divi_seo_home_title',
		'divi_seo_home_description',
		'divi_seo_home_canonical',
		'divi_seo_single_title',
		'divi_seo_single_description',
		'divi_seo_single_canonical',
	);

	/** @var bool */
	private static $initialised = false;

	/** @var bool */
	private static $rewriter_hooked = false;

	/**
	 * Called at plugin load. Vendor filters are added right away (Genesis reads
	 * its filter during theme setup) and decide at call time; the rest waits for
	 * after_setup_theme, when the theme's title-tag support is known.
	 */
	public static function init(): void {
		if ( self::$initialised ) {
			return;
		}
		self::$initialised = true;

		add_filter( 'genesis_detect_seo_plugins', array( __CLASS__, 'genesis_stand_down' ) );
		add_action( 'after_setup_theme', array( __CLASS__, 'boot' ), 101 );
	}

	public static function boot(): void {
		if ( ! Digispot_Head_Manager::owns_head() ) {
			return;
		}

		if ( function_exists( 'amp_is_request' ) ) {
			add_action( 'amp_post_template_head', array( __CLASS__, 'amp_reader_head' ), 0 );
		}

		// Hello Elementor's switch for SEO plugins; its own tag repeats the excerpt.
		add_filter( 'hello_elementor_description_meta_tag', '__return_false' );

		if ( self::should_hook_rewriter() ) {
			( new Digispot_Title_Rewriter() )->hook();
			self::$rewriter_hooked = true;
		}
	}

	/**
	 * @param mixed $plugins Genesis detection list: array( 'classes' => [], 'functions' => [], 'constants' => [] ).
	 * @return mixed
	 */
	public static function genesis_stand_down( $plugins ) {
		if ( is_array( $plugins ) && Digispot_Head_Manager::owns_head() ) {
			$plugins['classes']   = isset( $plugins['classes'] ) && is_array( $plugins['classes'] ) ? $plugins['classes'] : array();
			$plugins['classes'][] = 'Digispot_Head_Manager';
		}
		return $plugins;
	}

	public static function amp_reader_head(): void {
		remove_action( 'amp_post_template_head', 'amp_post_template_add_canonical' );
		add_action( 'amp_post_template_head', array( Digispot_Head_Manager::instance(), 'output_head' ), 1 );
	}

	public static function title_rewrite_enabled(): bool {
		return (bool) get_option( self::OPTION_TITLE_REWRITE, false );
	}

	/**
	 * Recommended when the theme writes its own <title> (no title-tag support,
	 * not a block theme) and Digispot owns the head.
	 */
	public static function title_rewrite_recommended(): bool {
		return ! current_theme_supports( 'title-tag' ) && ! self::is_block_theme() && Digispot_Head_Manager::owns_head();
	}

	/**
	 * Turn Title rewrite on/off. Clears page caches because every page's head changes.
	 *
	 * @return array detect() after saving.
	 */
	public static function set_title_rewrite( bool $on ): array {
		$changed = self::title_rewrite_enabled() !== $on;
		update_option( self::OPTION_TITLE_REWRITE, $on ? 1 : 0, true );
		if ( $changed && class_exists( 'Digispot_Cache_Purger' ) ) {
			Digispot_Cache_Purger::purge_all();
		}
		return self::detect();
	}

	/**
	 * What we know about the theme and builders, for the settings card and audit.
	 */
	public static function detect(): array {
		$theme  = wp_get_theme();
		$parent = $theme->parent();
		$other  = function_exists( 'digispot_other_seo_plugin_active' ) ? digispot_other_seo_plugin_active() : false;

		return array(
			'theme'         => array(
				'name'               => (string) $theme->get( 'Name' ),
				'slug'               => (string) $theme->get_stylesheet(),
				'parent'             => $parent ? (string) $parent->get( 'Name' ) : null,
				'is_block_theme'     => self::is_block_theme(),
				'supports_title_tag' => (bool) current_theme_supports( 'title-tag' ),
			),
			'head_owner'    => array(
				'digispot'     => Digispot_Head_Manager::owns_head(),
				'other_plugin' => false === $other ? null : $other,
			),
			'title_rewrite' => array(
				'enabled'     => self::title_rewrite_enabled(),
				'recommended' => self::title_rewrite_recommended(),
				'active'      => self::title_rewrite_enabled() && self::title_rewrite_recommended(),
			),
			'builders'      => array(
				'genesis' => array( 'active' => self::genesis_active() ),
				// Detection + guidance only, like Divi: no licensed copy to verify
				// Bricks' own SEO filters against, so Digispot doesn't switch them off.
				'bricks'  => array( 'active' => defined( 'BRICKS_VERSION' ) ),
				'divi'    => array(
					'active'         => function_exists( 'et_get_option' ) || 'Divi' === get_template(),
					'seo_options_on' => self::divi_seo_options_on(),
				),
				'amp'     => array( 'active' => function_exists( 'amp_is_request' ) ),
			),
		);
	}

	private static function should_hook_rewriter(): bool {
		if ( self::$rewriter_hooked || ! self::title_rewrite_enabled() || ! self::title_rewrite_recommended() ) {
			return false;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		return true;
	}

	/** Whether the Genesis Framework is the active theme (or its parent). */
	public static function genesis_active(): bool {
		return function_exists( 'genesis' ) || 'genesis' === get_template();
	}

	private static function is_block_theme(): bool {
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}

	private static function divi_seo_options_on(): bool {
		if ( ! function_exists( 'et_get_option' ) ) {
			return false;
		}
		foreach ( self::DIVI_SEO_OPTIONS as $option ) {
			if ( 'on' === et_get_option( $option ) ) {
				return true;
			}
		}
		return false;
	}
}
