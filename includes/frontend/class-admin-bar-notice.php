<?php
/**
 * Admin bar for people who can use the SEO tools:
 *  - a red warning when search engines can't index what you're looking at
 *    (the page is noindex, or Settings → Reading blocks the whole site);
 *  - on the front end of a single post or page, an "SEO" menu with the page's
 *    score and grade, its report (with change history), Edit SEO and one-click
 *    external checks (rich results, PageSpeed).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Admin_Bar_Notice {

	const NODE_ID = 'digispot-noindex';
	const MENU_ID = 'digispot-seo';

	public static function init(): void {
		add_action( 'admin_bar_menu', array( __CLASS__, 'add_node' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'style' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'style' ) );
	}

	/**
	 * What to show, or null.
	 *
	 * @return array{title:string,href:string}|null
	 */
	public static function notice() {
		if ( wp_doing_ajax() || wp_doing_cron() || ! is_user_logged_in() || ! is_admin_bar_showing() ) {
			return null;
		}
		if ( ! ( new Digispot_Role_Manager() )->can_manage_seo() ) {
			return null;
		}

		if ( '0' === (string) get_option( 'blog_public' ) ) {
			return array(
				'title' => __( 'Search engines blocked', 'digispot-ai' ),
				'href'  => admin_url( 'options-reading.php' ),
			);
		}

		if ( is_admin() || ! class_exists( 'Digispot_Head_Manager' ) || ! Digispot_Head_Manager::owns_head() ) {
			return null;
		}

		$context = Digispot_Head_Context::current();
		$robots  = $context->robots();
		if ( isset( $robots['noindex'] ) || isset( $robots['none'] ) ) {
			$href = $context->object_id() ? (string) get_edit_post_link( $context->object_id(), 'raw' ) : '';
			return array(
				'title' => __( 'This page is set to noindex', 'digispot-ai' ),
				'href'  => '' !== $href ? $href : admin_url( 'admin.php?page=digispot-ai' ),
			);
		}
		return null;
	}

	/**
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function add_node( $bar ): void {
		if ( $bar instanceof WP_Admin_Bar ) {
			self::add_menu( $bar );
		}
		$notice = self::notice();
		if ( null === $notice || ! $bar instanceof WP_Admin_Bar ) {
			return;
		}
		$bar->add_node(
			array(
				'id'     => self::NODE_ID,
				'parent' => 'top-secondary',
				'title'  => esc_html( $notice['title'] ),
				'href'   => esc_url( $notice['href'] ),
				'meta'   => array(
					'title' => esc_attr__( 'Search engines are told not to index this. Click to change it.', 'digispot-ai' ),
				),
			)
		);
	}

	/**
	 * The viewed singular post, when the current user may edit its SEO.
	 *
	 * @return WP_Post|null
	 */
	private static function menu_post() {
		if ( is_admin() || wp_doing_ajax() || ! is_user_logged_in() || ! is_admin_bar_showing() || ! is_singular() ) {
			return null;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! Digispot_Role_Manager::can_edit_post_seo( (int) $post->ID ) ) {
			return null;
		}
		return $post;
	}

	/** Latest audit score for a post: array{score:int, grade:string}|null. */
	private static function score( int $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed row, admin bar only.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT overall_score, grade FROM %i WHERE post_id = %d', $wpdb->prefix . 'digispot_seo_analysis', $post_id ), ARRAY_A );
		return $row ? array( 'score' => (int) $row['overall_score'], 'grade' => (string) $row['grade'] ) : null;
	}

	/**
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	/** "Good", "Needs work"… for a stored grade key (bands 80 / 60 / 40). */
	private static function grade_label( string $grade, int $score ): string {
		$labels = array(
			'excellent'         => __( 'Excellent', 'digispot-ai' ),
			'good'              => __( 'Good', 'digispot-ai' ),
			'needs_improvement' => __( 'Needs work', 'digispot-ai' ),
			'poor'              => __( 'Poor', 'digispot-ai' ),
		);
		if ( ! isset( $labels[ $grade ] ) ) {
			$grade = $score >= 80 ? 'excellent' : ( $score >= 60 ? 'good' : ( $score >= 40 ? 'needs_improvement' : 'poor' ) );
		}
		return $labels[ $grade ];
	}

	private static function add_menu( WP_Admin_Bar $bar ): void {
		$post = self::menu_post();
		if ( null === $post ) {
			return;
		}
		$score  = self::score( (int) $post->ID );
		$report = admin_url( 'admin.php?page=digispot-ai#/seo-audit/analysis/' . (int) $post->ID );
		$title  = null === $score
			? esc_html__( 'SEO', 'digispot-ai' )
			/* translators: 1: SEO score out of 100, 2: letter grade */
			: esc_html( sprintf( __( 'SEO %1$d · %2$s', 'digispot-ai' ), $score['score'], self::grade_label( (string) $score['grade'], (int) $score['score'] ) ) );
		$bar->add_node(
			array(
				'id'    => self::MENU_ID,
				'title' => '<span class="ab-icon dashicons dashicons-chart-line" aria-hidden="true"></span><span class="ab-label">' . $title . '</span>',
				'href'  => esc_url( $report ),
				'meta'  => array( 'class' => null === $score ? '' : 'digispot-seo-grade-' . ( $score['score'] >= 60 ? 'good' : ( $score['score'] >= 40 ? 'ok' : 'poor' ) ) ),
			)
		);
		$url   = (string) get_permalink( $post );
		$items = array(
			'report' => array( null === $score ? __( 'Audit this page', 'digispot-ai' ) : __( 'Page report', 'digispot-ai' ), $report ),
			'edit'   => array( __( 'Edit SEO', 'digispot-ai' ), (string) get_edit_post_link( $post->ID, 'raw' ) ),
			'rich'   => array( __( 'Rich Results Test', 'digispot-ai' ), 'https://search.google.com/test/rich-results?url=' . rawurlencode( $url ) ),
			'speed'  => array( __( 'PageSpeed Insights', 'digispot-ai' ), 'https://pagespeed.web.dev/analysis?url=' . rawurlencode( $url ) ),
		);
		foreach ( $items as $key => $item ) {
			if ( '' === $item[1] ) {
				continue;
			}
			$external = 0 === strpos( $item[1], 'https://' ) && false === strpos( $item[1], (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$bar->add_node(
				array(
					'parent' => self::MENU_ID,
					'id'     => self::MENU_ID . '-' . $key,
					'title'  => esc_html( $item[0] ),
					'href'   => esc_url( $item[1] ),
					'meta'   => $external ? array( 'target' => '_blank', 'rel' => 'noopener noreferrer' ) : array(),
				)
			);
		}
	}

	public static function style(): void {
		if ( null !== self::menu_post() && function_exists( 'digispot_ai_add_inline_style' ) ) {
			digispot_ai_add_inline_style(
				'admin-bar-seo',
				'#wpadminbar #wp-admin-bar-' . self::MENU_ID . ' .ab-icon:before{top:2px}'
				. '#wpadminbar .digispot-seo-grade-good > .ab-item .ab-label{color:#68de7c}'
				. '#wpadminbar .digispot-seo-grade-ok > .ab-item .ab-label{color:#f2d675}'
				. '#wpadminbar .digispot-seo-grade-poor > .ab-item .ab-label{color:#ff8085}'
			);
		}
		if ( null === self::notice() || ! function_exists( 'digispot_ai_add_inline_style' ) ) {
			return;
		}
		digispot_ai_add_inline_style(
			'admin-bar-noindex',
			'#wpadminbar #wp-admin-bar-' . self::NODE_ID . ' > .ab-item{background:#d63638;color:#fff}'
			. '#wpadminbar #wp-admin-bar-' . self::NODE_ID . ' > .ab-item:hover,#wpadminbar #wp-admin-bar-' . self::NODE_ID . ' > .ab-item:focus{background:#b32d2e;color:#fff}'
		);
	}
}
