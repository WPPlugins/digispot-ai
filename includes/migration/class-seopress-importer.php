<?php
/**
 * SEOPress importer.
 *
 * Per-post data is post meta (_seopress_*). Site settings are two option
 * arrays. Redirects come from two places: a redirect set on any post
 * ("send visitors of this page elsewhere") and SEOPress PRO's redirect rules
 * (post type seopress_404, source path in the post title).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/abstract-importer.php';

class Digispot_SEOPress_Importer extends Digispot_Importer_Base {

	const FIELD_MAP = array(
		'_seopress_titles_title'         => array( '_digispot_meta_title', 'text' ),
		'_seopress_titles_desc'          => array( '_digispot_meta_description', 'textarea' ),
		'_seopress_robots_canonical'     => array( '_digispot_canonical_url', 'url' ),
		'_seopress_social_fb_title'      => array( '_digispot_og_title', 'text' ),
		'_seopress_social_fb_desc'       => array( '_digispot_og_description', 'textarea' ),
		'_seopress_social_fb_img'        => array( '_digispot_og_image', 'url' ),
		'_seopress_social_twitter_title' => array( '_digispot_twitter_title', 'text' ),
		'_seopress_social_twitter_desc'  => array( '_digispot_twitter_description', 'textarea' ),
		'_seopress_social_twitter_img'   => array( '_digispot_twitter_image', 'url' ),
	);

	/** SEOPress robots key (value 'yes' = directive on) => directive. */
	const ROBOTS = array(
		'_seopress_robots_index'      => 'noindex',
		'_seopress_robots_follow'     => 'nofollow',
		'_seopress_robots_archive'    => 'noarchive',
		'_seopress_robots_snippet'    => 'nosnippet',
		'_seopress_robots_imageindex' => 'noimageindex',
	);

	const RULE_TYPE = 'seopress_404';

	/** Settings SEOPress writes on install; not the owner's data. */
	const DEFAULT_HOME_TITLE       = '%%sitetitle%%';
	const DEFAULT_HOME_DESCRIPTION = '%%tagline%%';

	/** @var array|null */
	private $titles = null;

	public function id(): string {
		return 'seopress';
	}

	public function label(): string {
		return 'SEOPress';
	}

	public function plugin_files(): array {
		return array( 'wp-seopress/seopress.php', 'wp-seopress-pro/seopress-pro.php' );
	}

	public function active_constant(): string {
		return 'SEOPRESS_VERSION';
	}

	private function titles(): array {
		if ( null === $this->titles ) {
			$t            = get_option( 'seopress_titles_option_name', array() );
			$this->titles = is_array( $t ) ? $t : array();
		}
		return $this->titles;
	}

	protected function settings_values(): array {
		$titles   = $this->titles();
		$advanced = get_option( 'seopress_advanced_option_name', array() );
		$advanced = is_array( $advanced ) ? $advanced : array();

		$description = trim( (string) ( $titles['seopress_titles_home_site_desc'] ?? '' ) );
		$title       = trim( (string) ( $titles['seopress_titles_home_site_title'] ?? '' ) );
		$values      = array(
			'meta_description'    => self::DEFAULT_HOME_DESCRIPTION === $description ? '' : $description,
			'home_title'          => self::DEFAULT_HOME_TITLE === $title ? '' : $title,
			'google_verification' => (string) ( $advanced['seopress_advanced_advanced_google'] ?? '' ),
		);
		$sep = (string) ( $titles['seopress_titles_sep'] ?? '' );
		if ( '' !== $sep && '-' !== $sep ) {
			$values['separator'] = $sep;
		}
		return array_filter( array_map( 'trim', $values ), 'strlen' );
	}

	protected function source_meta_condition(): string {
		return self::meta_in( array_merge( array_keys( self::FIELD_MAP ), array( '_seopress_analysis_target_kw', '_seopress_robots_primary_cat' ), array_keys( self::ROBOTS ) ) );
	}

	protected function import_single_post( int $post_id, Digispot_Import_Stats $stats ): void {
		foreach ( self::FIELD_MAP as $src => $dst ) {
			$this->write_meta( $post_id, $dst[0], get_post_meta( $post_id, $src, true ), $stats, $dst[1] );
		}

		$keywords = get_post_meta( $post_id, '_seopress_analysis_target_kw', true );
		if ( is_string( $keywords ) && '' !== $keywords ) {
			$this->write_keywords( $post_id, explode( ',', $keywords ), $stats );
		}

		$directives = array();
		foreach ( self::ROBOTS as $key => $directive ) {
			if ( 'yes' === get_post_meta( $post_id, $key, true ) ) {
				$directives[] = $directive;
			}
		}
		$this->write_robots( $post_id, $directives, $stats );

		$this->write_primary_term( $post_id, 'category', get_post_meta( $post_id, '_seopress_robots_primary_cat', true ), $stats );
	}

	// ------------------------------------------------------------------
	// Variables.
	// ------------------------------------------------------------------

	protected function token_marker(): string {
		return '%%';
	}

	protected function variable_map( int $post_id ): array {
		$sep     = (string) ( $this->titles()['seopress_titles_sep'] ?? '' );
		$sep     = '' !== $sep ? html_entity_decode( $sep ) : '-';
		$site    = (string) get_bloginfo( 'name' );
		$tagline = (string) get_bloginfo( 'description' );
		$title   = $site;
		$date    = '';
		$author  = '';
		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$title  = (string) get_the_title( $post );
				$date   = (string) get_the_date( '', $post );
				$author = (string) get_the_author_meta( 'display_name', (int) $post->post_author );
			}
		}
		return array(
			'%%sitetitle%%'          => $site,
			'%%sitename%%'           => $site,
			'%%tagline%%'            => $tagline,
			'%%sitedesc%%'           => $tagline,
			'%%sep%%'                => $sep,
			'%%post_title%%'         => $title,
			'%%title%%'              => $title,
			'%%post_excerpt%%'       => '',
			'%%excerpt%%'            => '',
			'%%post_content%%'       => '',
			'%%currentyear%%'        => gmdate( 'Y' ),
			'%%currentdate%%'        => (string) date_i18n( (string) get_option( 'date_format' ) ),
			'%%currentmonth%%'       => (string) date_i18n( 'F' ),
			'%%currentday%%'         => (string) date_i18n( 'j' ),
			'%%post_date%%'          => $date,
			'%%post_author%%'        => $author,
			'%%page%%'               => '',
			'%%current_pagination%%' => '',
		);
	}

	protected function unknown_token_pattern(): string {
		return '/%%[a-z0-9_]+%%/i';
	}

	// ------------------------------------------------------------------
	// Redirects.
	// ------------------------------------------------------------------

	/**
	 * Posts that carry a redirect: every PRO rule, plus any post with a
	 * redirect target set.
	 */
	private function redirect_where(): string {
		global $wpdb;
		return "(p.post_type = '" . self::RULE_TYPE . "' OR p.ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_seopress_redirections_value' AND meta_value <> ''))";
	}

	public function count_redirects(): array {
		global $wpdb;
		$where = $this->redirect_where();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- literal SQL fragment, no input.
		$total      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_status <> 'auto-draft' AND {$where}" );
		$importable = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = '_seopress_redirections_enabled' AND e.meta_value = 'yes'
			 WHERE p.post_status = 'publish' AND {$where}"
		);
		// phpcs:enable
		return array(
			'importable' => $importable,
			'total'      => $total,
		);
	}

	protected function redirect_rows( int $after_id, int $offset, int $limit ): array {
		global $wpdb;
		$where = $this->redirect_where();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- literal SQL fragment; values bound.
		$rows = $offset > 0
			? $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, p.post_status, p.post_type FROM {$wpdb->posts} p WHERE p.post_status <> 'auto-draft' AND {$where} ORDER BY p.ID ASC LIMIT %d OFFSET %d", $limit, $offset ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, p.post_status, p.post_type FROM {$wpdb->posts} p WHERE p.post_status <> 'auto-draft' AND p.ID > %d AND {$where} ORDER BY p.ID ASC LIMIT %d", $after_id, $limit ) );
		// phpcs:enable
		if ( empty( $rows ) ) {
			return array();
		}
		update_meta_cache( 'post', wp_list_pluck( $rows, 'ID' ) );

		$out = array();
		foreach ( $rows as $row ) {
			$id        = (int) $row->ID;
			$is_rule   = self::RULE_TYPE === $row->post_type;
			$permalink = $is_rule ? '' : (string) get_permalink( $id );
			$source    = $is_rule ? trim( (string) $row->post_title ) : (string) wp_parse_url( $permalink, PHP_URL_PATH );
			// A per-post redirect whose address has no path of its own (plain
			// permalinks: /?p=123, or the front page) would become a redirect
			// of "/" and send the whole home page away.
			$root_path = ! $is_rule && ( '' !== (string) wp_parse_url( $permalink, PHP_URL_QUERY ) || '/' === self::normalize_path( $source ) );
			if ( '' === $source && ! $root_path ) {
				$out[] = array(
					'cursor' => $id,
					'items'  => array(),
				);
				continue;
			}

			$type     = (int) get_post_meta( $id, '_seopress_redirections_type', true );
			$type     = $type > 0 ? $type : 301;
			$is_regex = $is_rule && 'yes' === get_post_meta( $id, '_seopress_redirections_enabled_regex', true );
			$param    = (string) get_post_meta( $id, '_seopress_redirections_param', true );
			$logged   = (string) get_post_meta( $id, '_seopress_redirections_logged_status', true );

			$reason = null;
			if ( $root_path ) {
				$reason = 'root_path';
			} elseif ( ! self::served_code( $type ) ) {
				$reason = 'unsupported_code';
			} elseif ( 'with_param' === $param ) {
				// The query string must match; our matcher ignores it, so the
				// rule would fire far more broadly than in SEOPress.
				$reason = 'unsupported_query_match';
			} elseif ( '' !== $logged && 'both' !== $logged ) {
				$reason = 'unsupported_condition';
			}

			$out[] = array(
				'cursor' => $id,
				'items'  => array(
					array(
						'old_url' => $is_regex ? self::anchor_regex( $source ) : self::normalize_path( $source ),
						'new_url' => (string) get_post_meta( $id, '_seopress_redirections_value', true ),
						'type'    => $type,
						'regex'   => $is_regex,
						'hits'    => 0,
						'enabled' => 'publish' === $row->post_status && 'yes' === get_post_meta( $id, '_seopress_redirections_enabled', true ),
						'reason'  => $reason,
					),
				),
			);
		}
		return $out;
	}
}
