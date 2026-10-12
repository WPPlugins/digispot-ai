<?php
/**
 * All in One SEO importer.
 *
 * Per-post data lives in AIOSEO's own table ({prefix}aioseo_posts); the
 * _aioseo_title / _aioseo_description post meta is only a mirror, used as a
 * fallback when the table is gone. Site settings are one JSON option
 * (aioseo_options). Redirects come from the Redirects addon's table when it
 * exists.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/abstract-importer.php';

class Digispot_AIOSEO_Importer extends Digispot_Importer_Base {

	/**
	 * AIOSEO's own tag ids. Only these are stripped when left unresolved —
	 * never a blind '#word' pattern, which would eat "#1 dentist in town".
	 */
	const TAGS = array(
		'alt_tag', 'archive_date', 'archive_title', 'attachment_caption', 'attachment_description',
		'author_bio', 'author_first_name', 'author_last_name', 'author_link', 'author_link_alt',
		'author_name', 'author_url', 'blog_link', 'blog_title', 'categories', 'category',
		'category_link', 'category_link_alt', 'current_date', 'current_day', 'current_month',
		'current_year', 'custom_field', 'description', 'event_end_date', 'event_start_date',
		'featured_image', 'featured_image_url', 'page_number', 'parent_title', 'permalink',
		'post_content', 'post_date', 'post_date_w3c', 'post_day', 'post_excerpt', 'post_excerpt_only',
		'post_link', 'post_link_alt', 'post_modified_date', 'post_modified_date_w3c', 'post_month',
		'post_title', 'post_year', 'search_term', 'separator_sa', 'site_description', 'site_link',
		'site_link_alt', 'site_title', 'tagline', 'tax_name', 'tax_parent_name',
		'taxonomy_description', 'taxonomy_title',
	);

	/** Settings AIOSEO writes on install; not the owner's data. */
	const DEFAULT_SITE_TITLE       = '#site_title #separator_sa #tagline';
	const DEFAULT_SITE_DESCRIPTION = '#tagline';

	/** @var array<int, object> Rows of the current batch, by post id. */
	private $batch = array();

	/** @var array|null Decoded aioseo_options. */
	private $options = null;

	public function id(): string {
		return 'aioseo';
	}

	public function label(): string {
		return 'All in One SEO';
	}

	public function plugin_files(): array {
		return array( 'all-in-one-seo-pack/all_in_one_seo_pack.php', 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' );
	}

	public function active_constant(): string {
		return 'AIOSEO_VERSION';
	}

	private function posts_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'aioseo_posts';
	}

	private function redirects_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'aioseo_redirects';
	}

	private function has_table(): bool {
		return self::table_exists( $this->posts_table() );
	}

	public function source_note(): string {
		if ( ! $this->has_table() && $this->count_posts() > 0 ) {
			return __( 'All in One SEO\'s own table is missing, so only titles and descriptions can be imported.', 'digispot-ai' );
		}
		return '';
	}

	// ------------------------------------------------------------------
	// Detection + paging.
	// ------------------------------------------------------------------

	/**
	 * Rows with at least one value we import. Column names are AIOSEO 4.x/5.x.
	 * Always passed through $wpdb->prepare(), so literal '%' is written '%%'.
	 */
	private function importable_where(): string {
		$filled = static function ( $col ) {
			return "(a.{$col} IS NOT NULL AND a.{$col} <> '')";
		};
		return '(' . implode(
			' OR ',
			array(
				$filled( 'title' ),
				$filled( 'description' ),
				"(a.keyphrases LIKE '%%\"keyphrase\":\"_%%')",
				$filled( 'canonical_url' ),
				'(a.robots_default = 0 AND (a.robots_noindex = 1 OR a.robots_nofollow = 1 OR a.robots_noarchive = 1 OR a.robots_nosnippet = 1 OR a.robots_noimageindex = 1))',
				$filled( 'og_title' ),
				$filled( 'og_description' ),
				"(a.og_image_type = 'custom_image' AND " . $filled( 'og_image_custom_url' ) . ')',
				'(a.twitter_use_og = 0 AND (' . $filled( 'twitter_title' ) . ' OR ' . $filled( 'twitter_description' ) . " OR (a.twitter_image_type = 'custom_image' AND " . $filled( 'twitter_image_custom_url' ) . ')))',
				"(a.`schema` LIKE '%%\"customGraphs\":[{%%')",
			)
		) . ')';
	}

	protected function source_meta_condition(): string {
		// Fallback only (table missing): AIOSEO's post-meta mirror.
		return $this->has_table() ? '' : self::meta_in( array( '_aioseo_title', '_aioseo_description' ) );
	}

	public function count_posts(): int {
		global $wpdb;
		if ( ! $this->has_table() ) {
			return parent::count_posts();
		}
		$where = $this->importable_where();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- $where is a literal SQL fragment; identifiers via %i.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT a.post_id) FROM %i a INNER JOIN %i p ON p.ID = a.post_id WHERE {$where}", $this->posts_table(), $wpdb->posts ) );
	}

	protected function post_ids_after( int $after_id, int $limit ): array {
		global $wpdb;
		if ( ! $this->has_table() ) {
			return parent::post_ids_after( $after_id, $limit );
		}
		$where = $this->importable_where();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- $where is a literal SQL fragment; values bound.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT a.post_id FROM %i a INNER JOIN %i p ON p.ID = a.post_id WHERE a.post_id > %d AND {$where} ORDER BY a.post_id ASC LIMIT %d", $this->posts_table(), $wpdb->posts, $after_id, $limit ) ) );
	}

	protected function post_ids_offset( int $offset, int $limit ): array {
		global $wpdb;
		if ( ! $this->has_table() ) {
			return parent::post_ids_offset( $offset, $limit );
		}
		$where = $this->importable_where();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- $where is a literal SQL fragment; values bound.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT a.post_id FROM %i a INNER JOIN %i p ON p.ID = a.post_id WHERE {$where} ORDER BY a.post_id ASC LIMIT %d OFFSET %d", $this->posts_table(), $wpdb->posts, $limit, $offset ) ) );
	}

	protected function post_fingerprint(): string {
		global $wpdb;
		if ( ! $this->has_table() ) {
			return parent::post_fingerprint();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, MAX(updated) AS u FROM %i', $this->posts_table() ), ARRAY_A );
		return is_array( $row ) ? $row['n'] . ':' . $row['u'] : '';
	}

	protected function prime_batch( array $post_ids ): void {
		global $wpdb;
		$this->batch = array();
		if ( empty( $post_ids ) || ! $this->has_table() ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- placeholders built from count().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE post_id IN ({$placeholders}) ORDER BY id DESC", array_merge( array( $this->posts_table() ), $post_ids ) ) );
		foreach ( (array) $rows as $row ) {
			$pid = (int) $row->post_id;
			if ( ! isset( $this->batch[ $pid ] ) ) { // newest row wins if duplicated
				$this->batch[ $pid ] = $row;
			}
		}
	}

	// ------------------------------------------------------------------
	// Per post.
	// ------------------------------------------------------------------

	protected function import_single_post( int $post_id, Digispot_Import_Stats $stats ): void {
		if ( ! $this->has_table() ) {
			$this->write_meta( $post_id, '_digispot_meta_title', get_post_meta( $post_id, '_aioseo_title', true ), $stats, 'text' );
			$this->write_meta( $post_id, '_digispot_meta_description', get_post_meta( $post_id, '_aioseo_description', true ), $stats, 'textarea' );
			return;
		}
		$row = $this->batch[ $post_id ] ?? null;
		if ( ! $row ) {
			return;
		}

		$this->write_meta( $post_id, '_digispot_meta_title', $row->title, $stats, 'text' );
		$this->write_meta( $post_id, '_digispot_meta_description', $row->description, $stats, 'textarea' );
		$this->write_keywords( $post_id, $this->keywords( $row ), $stats );
		$this->write_meta( $post_id, '_digispot_canonical_url', $row->canonical_url, $stats, 'url' );

		// Robots: only when the post overrides AIOSEO's defaults.
		if ( isset( $row->robots_default ) && 0 === (int) $row->robots_default ) {
			$directives = array();
			foreach ( array( 'noindex', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' ) as $flag ) {
				if ( ! empty( $row->{'robots_' . $flag} ) ) {
					$directives[] = $flag;
				}
			}
			$this->write_robots( $post_id, $directives, $stats );
		}

		// Open Graph. AIOSEO's "default" image type is its own site-wide
		// fallback image (Social Networks settings), not the post's featured
		// image — there is nothing per-post to carry over for it, so only a
		// per-post custom image is imported.
		$this->write_meta( $post_id, '_digispot_og_title', $row->og_title, $stats, 'text' );
		$this->write_meta( $post_id, '_digispot_og_description', $row->og_description, $stats, 'textarea' );
		if ( 'custom_image' === ( $row->og_image_type ?? '' ) ) {
			$this->write_meta( $post_id, '_digispot_og_image', $row->og_image_custom_url, $stats, 'url' );
		}

		// Twitter: skipped entirely when AIOSEO reuses the OG values.
		if ( empty( $row->twitter_use_og ) ) {
			$this->write_meta( $post_id, '_digispot_twitter_title', $row->twitter_title, $stats, 'text' );
			$this->write_meta( $post_id, '_digispot_twitter_description', $row->twitter_description, $stats, 'textarea' );
			if ( 'custom_image' === ( $row->twitter_image_type ?? '' ) ) {
				$this->write_meta( $post_id, '_digispot_twitter_image', $row->twitter_image_custom_url, $stats, 'url' );
			}
		}

		$this->import_schema( $post_id, (string) ( $row->schema ?? '' ), $stats );

		$primary = json_decode( (string) ( $row->primary_term ?? '' ), true );
		foreach ( is_array( $primary ) ? $primary : array() as $taxonomy => $term_id ) {
			$this->write_primary_term( $post_id, sanitize_key( (string) $taxonomy ), $term_id, $stats );
		}
	}

	/**
	 * @return string[] Focus keyphrase first, then the additional ones.
	 */
	private function keywords( $row ): array {
		$out     = array();
		$phrases = json_decode( (string) ( $row->keyphrases ?? '' ), true );
		if ( is_array( $phrases ) ) {
			if ( ! empty( $phrases['focus']['keyphrase'] ) && is_string( $phrases['focus']['keyphrase'] ) ) {
				$out[] = $phrases['focus']['keyphrase'];
			}
			foreach ( (array) ( $phrases['additional'] ?? array() ) as $extra ) {
				if ( is_array( $extra ) && ! empty( $extra['keyphrase'] ) && is_string( $extra['keyphrase'] ) ) {
					$out[] = $extra['keyphrase'];
				}
			}
		}
		if ( ! empty( $out ) ) {
			return $out;
		}

		// 5.0 columns.
		if ( ! empty( $row->focus_keyword ) ) {
			$out[] = (string) $row->focus_keyword;
		}
		if ( ! empty( $row->additional_keywords ) ) {
			$extra = json_decode( (string) $row->additional_keywords, true );
			if ( ! is_array( $extra ) ) {
				$extra = explode( ',', (string) $row->additional_keywords );
			}
			foreach ( $extra as $kw ) {
				if ( is_array( $kw ) ) {
					$kw = $kw['keyphrase'] ?? ( $kw['keyword'] ?? '' );
				}
				if ( is_string( $kw ) ) {
					$out[] = $kw;
				}
			}
		}
		return $out;
	}

	/**
	 * Custom schema entries are raw JSON-LD and are imported. AIOSEO's own
	 * graphs are an internal property format, reported as not imported.
	 */
	private function import_schema( int $post_id, string $raw, Digispot_Import_Stats $stats ): void {
		if ( '' === $raw ) {
			return;
		}
		$schema = json_decode( $raw, true );
		if ( ! is_array( $schema ) ) {
			return;
		}

		$graphs = array();
		foreach ( (array) ( $schema['customGraphs'] ?? array() ) as $custom ) {
			if ( ! is_array( $custom ) ) {
				continue;
			}
			// The JSON-LD string sits under 'schema' (AIOSEO Pro); older
			// exports used 'json' / 'custom'.
			foreach ( array( 'schema', 'json', 'custom' ) as $key ) {
				if ( isset( $custom[ $key ] ) && is_string( $custom[ $key ] ) && '' !== trim( $custom[ $key ] ) ) {
					$decoded = json_decode( $custom[ $key ], true );
					if ( is_array( $decoded ) && ( isset( $decoded['@type'] ) || isset( $decoded['@graph'] ) ) ) {
						$graphs[] = $decoded;
					}
					break;
				}
			}
		}
		$this->write_schema( $post_id, $graphs, $stats );

		$internal = 0;
		foreach ( array( 'graphs', 'blockGraphs' ) as $key ) {
			foreach ( (array) ( $schema[ $key ] ?? array() ) as $graph ) {
				if ( is_array( $graph ) && ! empty( $graph['graphName'] ) ) {
					++$internal;
				}
			}
		}
		if ( $internal > 0 ) {
			$stats->not_imported( 'schema_graphs', $internal );
		}
	}

	// ------------------------------------------------------------------
	// Settings + variables.
	// ------------------------------------------------------------------

	private function options(): array {
		if ( null === $this->options ) {
			$raw           = get_option( 'aioseo_options', '' );
			$decoded       = is_string( $raw ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : null );
			$this->options = is_array( $decoded ) ? $decoded : array();
		}
		return $this->options;
	}

	protected function settings_values(): array {
		$o      = $this->options();
		$global = $o['searchAppearance']['global'] ?? array();

		$values      = array();
		$description = is_string( $global['metaDescription'] ?? null ) ? trim( $global['metaDescription'] ) : '';
		if ( '' !== $description && self::DEFAULT_SITE_DESCRIPTION !== $description ) {
			$values['meta_description'] = $description;
		}
		$title = is_string( $global['siteTitle'] ?? null ) ? trim( $global['siteTitle'] ) : '';
		if ( '' !== $title && self::DEFAULT_SITE_TITLE !== $title ) {
			$values['home_title'] = $title;
		}
		$google = $o['webmasterTools']['google'] ?? '';
		if ( is_string( $google ) && '' !== trim( $google ) ) {
			$values['google_verification'] = $google;
		}
		$sep = is_string( $global['separator'] ?? null ) ? html_entity_decode( $global['separator'] ) : '';
		if ( '' !== $sep && '-' !== $sep ) {
			$values['separator'] = $sep;
		}
		return $values;
	}

	protected function token_marker(): string {
		return '#';
	}

	protected function variable_map( int $post_id ): array {
		$o         = $this->options();
		$sep       = $o['searchAppearance']['global']['separator'] ?? '';
		$sep       = is_string( $sep ) && '' !== $sep ? html_entity_decode( $sep ) : '-';
		$site      = (string) get_bloginfo( 'name' );
		$tagline   = (string) get_bloginfo( 'description' );
		$author       = '';
		$author_first = '';
		$author_last  = '';
		$post_date    = '';
		$title        = $site;
		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$title        = (string) get_the_title( $post );
				$post_date    = (string) get_the_date( '', $post );
				$author       = (string) get_the_author_meta( 'display_name', (int) $post->post_author );
				// AIOSEO's #author_first_name/#author_last_name read the
				// user's own first_name/last_name profile fields, not the
				// display name (which can be a nickname or the login).
				$author_first = (string) get_the_author_meta( 'first_name', (int) $post->post_author );
				$author_last  = (string) get_the_author_meta( 'last_name', (int) $post->post_author );
			}
		}
		return array(
			'#site_title'        => $site,
			'#blog_title'        => $site,
			'#tagline'           => $tagline,
			'#site_description'  => $tagline,
			'#separator_sa'      => $sep,
			'#post_title'        => $title,
			'#post_excerpt_only' => '',
			'#post_excerpt'      => '',
			'#post_content'      => '',
			'#current_year'      => gmdate( 'Y' ),
			'#current_date'      => (string) date_i18n( (string) get_option( 'date_format' ) ),
			'#current_month'     => (string) date_i18n( 'F' ),
			'#current_day'       => (string) date_i18n( 'j' ),
			'#post_date'         => $post_date,
			'#author_name'       => $author,
			'#author_first_name' => $author_first,
			'#author_last_name'  => $author_last,
			'#permalink'         => '',
			'#post_link'         => '',
			'#site_link'         => '',
		);
	}

	protected function unknown_token_pattern(): string {
		return '/#(?:' . implode( '|', self::TAGS ) . ')(?:-[A-Za-z0-9_-]+)?(?![A-Za-z0-9_])/';
	}

	// ------------------------------------------------------------------
	// Redirects (AIOSEO Redirects addon).
	// ------------------------------------------------------------------

	/** @var string[]|null */
	private $redirect_columns = null;

	private function redirect_columns(): array {
		global $wpdb;
		if ( null === $this->redirect_columns ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->redirect_columns = self::table_exists( $this->redirects_table() ) ? (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $this->redirects_table() ) ) : array();
		}
		return $this->redirect_columns;
	}

	public function count_redirects(): array {
		global $wpdb;
		if ( ! self::table_exists( $this->redirects_table() ) ) {
			return array(
				'importable' => 0,
				'total'      => 0,
			);
		}
		$cols    = $this->redirect_columns();
		$enabled = in_array( 'enabled', $cols, true ) ? ' WHERE enabled = 1' : '';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$total      = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->redirects_table() ) );
		$importable = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i{$enabled}", $this->redirects_table() ) );
		// phpcs:enable
		return array(
			'importable' => $importable,
			'total'      => $total,
		);
	}

	protected function redirect_rows( int $after_id, int $offset, int $limit ): array {
		global $wpdb;
		if ( ! self::table_exists( $this->redirects_table() ) ) {
			return array();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$rows = $offset > 0
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC LIMIT %d OFFSET %d', $this->redirects_table(), $limit, $offset ) )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $this->redirects_table(), $after_id, $limit ) );
		// phpcs:enable

		$out = array();
		foreach ( (array) $rows as $row ) {
			$source = trim( (string) ( $row->source_url ?? '' ) );
			if ( '' === $source ) {
				$out[] = array(
					'cursor' => (int) $row->id,
					'items'  => array(),
				);
				continue;
			}
			$is_regex = isset( $row->regex ) ? 1 === (int) $row->regex : ( 'regex' === ( $row->source_url_match ?? '' ) );
			$type     = isset( $row->type ) ? (int) $row->type : 301;

			$out[] = array(
				'cursor' => (int) $row->id,
				'items'  => array(
					array(
						'old_url' => $is_regex ? self::anchor_regex( $source ) : self::normalize_path( $source ),
						'new_url' => (string) ( $row->target_url ?? '' ),
						'type'    => $type,
						'regex'   => $is_regex,
						'hits'    => isset( $row->hits ) ? (int) $row->hits : 0,
						'enabled' => ! isset( $row->enabled ) || 1 === (int) $row->enabled,
						'reason'  => self::served_code( $type ) ? null : 'unsupported_code',
					),
				),
			);
		}
		return $out;
	}
}

