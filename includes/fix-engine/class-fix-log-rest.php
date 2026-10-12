<?php
/**
 * SEO change history REST routes (namespace digispot-ai/v1).
 *
 *   GET  /changes                      → paginated history. Filters: object_type, object_id,
 *                                        source, status, batch_id, fix_id, page, per_page.
 *   POST /changes/{id}/undo            → undo one change. {force?} — 409 change_conflict
 *                                        when the field changed again since.
 *   POST /changes/batch/{batch_id}/undo → undo every applied change of one save/fix run.
 *   POST /fix/{fix_id}/rollback        → undo every change a fix-engine fix made.
 *
 * Per-post rows need the SEO edit right on that post; option and redirect rows
 * need manage_options. Batch undo skips rows the user may not undo.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Fix_Log_REST {

	const DISPLAY_MAX = 600;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			'digispot-ai/v1',
			'/changes',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_changes' ),
				'permission_callback' => array( __CLASS__, 'can_list' ),
				'args'                => array(
					'object_type' => array( 'type' => 'string', 'enum' => array( 'post', 'option', 'redirect' ) ),
					'object_id'   => array( 'type' => 'integer', 'minimum' => 1 ),
					'source'      => array( 'type' => 'string', 'enum' => Digispot_Fix_Log_Recorder::SOURCES ),
					'status'      => array( 'type' => 'string', 'enum' => array( 'applied', 'undone' ) ),
					'batch_id'    => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9._:-]{1,64}$' ),
					'fix_id'      => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9._:-]{1,64}$' ),
					'page'        => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
					'per_page'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/changes/(?P<id>\d+)/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'undo_one' ),
				'permission_callback' => array( __CLASS__, 'can_undo_request' ),
				'args'                => array(
					'force' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/changes/batch/(?P<batch_id>[A-Za-z0-9._:-]{1,64})/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'undo_batch' ),
				'permission_callback' => array( __CLASS__, 'can_undo_any' ),
				'args'                => array(
					'force' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/fix/(?P<fix_id>[A-Za-z0-9._:-]{1,64})/rollback',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rollback_fix' ),
				'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_manage_seo' ),
				'args'                => array(
					'force' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
	}

	/* ------------------------------------------------------ permissions */

	public static function can_list( WP_REST_Request $request ): bool {
		$object_id = (int) $request->get_param( 'object_id' );
		if ( $object_id > 0 && 'option' !== $request->get_param( 'object_type' ) && 'redirect' !== $request->get_param( 'object_type' ) ) {
			return Digispot_Role_Manager::can_edit_post_seo( $object_id );
		}
		// The site-wide history is part of the SEO workspace.
		return Digispot_Role_Manager::rest_can_use_workspace();
	}

	public static function can_undo_request( WP_REST_Request $request ): bool {
		$row = Digispot_Fix_Log::get( (int) $request['id'] );
		// Unknown ids fall through to the SEO tier so the handler can answer 404.
		return $row ? self::can_undo_row( $row ) : Digispot_Role_Manager::rest_can_manage_seo();
	}

	/** Batch undo: any SEO editor may call it; each row is checked again in undo_rows(). */
	public static function can_undo_any(): bool {
		return Digispot_Role_Manager::can_edit_managed_content() && Digispot_Role_Manager::can_use_seo_tools();
	}

	public static function can_undo_row( array $row ): bool {
		if ( 'post' === $row['object_type'] ) {
			return Digispot_Role_Manager::can_edit_post_seo( (int) $row['object_id'] );
		}
		return current_user_can( 'manage_options' );
	}

	/* -------------------------------------------------------- callbacks */

	public static function list_changes( WP_REST_Request $request ) {
		$params = array();
		foreach ( array( 'object_type', 'object_id', 'source', 'status', 'batch_id', 'fix_id', 'page', 'per_page' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$params[ $key ] = $value;
			}
		}
		if ( ! empty( $params['object_id'] ) && empty( $params['object_type'] ) ) {
			$params['object_type'] = 'post';
		}
		$result   = Digispot_Fix_Log::query( $params );
		$per_page = (int) ( $params['per_page'] ?? 20 );

		// Batch sizes let the UI offer "Undo all N" on a row.
		$batch_sizes = self::batch_sizes( array_unique( wp_list_pluck( $result['rows'], 'batch_id' ) ) );

		return rest_ensure_response(
			array(
				'items' => array_map(
					static function ( $row ) use ( $batch_sizes ) {
						return self::present( $row, $batch_sizes[ $row['batch_id'] ] ?? 1 );
					},
					$result['rows']
				),
				'total' => $result['total'],
				'pages' => max( 1, (int) ceil( $result['total'] / max( 1, $per_page ) ) ),
				'page'  => (int) ( $params['page'] ?? 1 ),
			)
		);
	}

	public static function undo_one( WP_REST_Request $request ) {
		$row = Digispot_Fix_Log::get( (int) $request['id'] );
		if ( ! $row ) {
			return new WP_Error( 'not_found', __( 'Change not found.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		$result = Digispot_Fix_Log::undo( $row, (bool) $request->get_param( 'force' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::reanalyze( array( $row ) );
		return rest_ensure_response(
			array(
				'ok'     => true,
				'undone' => array( (int) $row['id'] ),
			)
		);
	}

	public static function undo_batch( WP_REST_Request $request ) {
		return self::undo_rows( Digispot_Fix_Log::applied_rows( 'batch_id', (string) $request['batch_id'] ), (bool) $request->get_param( 'force' ) );
	}

	public static function rollback_fix( WP_REST_Request $request ) {
		return self::undo_rows( Digispot_Fix_Log::applied_rows( 'fix_id', (string) $request['fix_id'] ), (bool) $request->get_param( 'force' ) );
	}

	/** Undo rows newest first; conflicts and denied rows are reported, not fatal. */
	private static function undo_rows( array $rows, bool $force ) {
		if ( ! $rows ) {
			return new WP_Error( 'not_found', __( 'Nothing left to undo here.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		$undone    = array();
		$conflicts = array();
		$failed    = array();
		$done_rows = array();
		foreach ( $rows as $row ) {
			if ( ! self::can_undo_row( $row ) ) {
				$failed[] = array(
					'id'      => (int) $row['id'],
					'message' => __( 'You are not allowed to change this item.', 'digispot-ai' ),
				);
				continue;
			}
			$result = Digispot_Fix_Log::undo( $row, $force );
			if ( true === $result ) {
				$undone[]    = (int) $row['id'];
				$done_rows[] = $row;
			} elseif ( 'change_conflict' === $result->get_error_code() ) {
				$conflicts[] = array(
					'id'      => (int) $row['id'],
					'message' => $result->get_error_message(),
				);
			} else {
				$failed[] = array(
					'id'      => (int) $row['id'],
					'message' => $result->get_error_message(),
				);
			}
		}
		self::reanalyze( $done_rows );
		return rest_ensure_response(
			array(
				'ok'        => ! $conflicts && ! $failed,
				'undone'    => $undone,
				'conflicts' => $conflicts,
				'failed'    => $failed,
			)
		);
	}

	/* --------------------------------------------------------- helpers */

	private static function batch_sizes( array $batch_ids ): array {
		$batch_ids = array_values( array_filter( $batch_ids ) );
		if ( ! $batch_ids ) {
			return array();
		}
		global $wpdb;
		$table        = Digispot_Fix_Log::table();
		$placeholders = implode( ',', array_fill( 0, count( $batch_ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT batch_id, COUNT(*) AS n FROM {$table} WHERE status = 'applied' AND batch_id IN ({$placeholders}) GROUP BY batch_id", $batch_ids ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['batch_id'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** Re-score pages whose SEO fields were restored. */
	private static function reanalyze( array $rows ): void {
		if ( ! class_exists( 'Digispot_SEO_Async_Handler' ) ) {
			return;
		}
		$handler = new Digispot_SEO_Async_Handler();
		foreach ( array_unique( array_map( 'intval', wp_list_pluck( array_filter( $rows, static function ( $r ) {
			return 'post' === $r['object_type'];
		} ), 'object_id' ) ) ) as $post_id ) {
			$post = get_post( $post_id );
			if ( $post && 'attachment' !== $post->post_type ) {
				$handler->on_post_save( $post_id, $post, true );
			}
		}
	}

	/** Row → API shape with readable labels and display values. */
	public static function present( array $row, int $batch_size = 1 ): array {
		$before = maybe_unserialize( $row['before_value'] );
		$after  = maybe_unserialize( $row['after_value'] );
		$user   = (int) $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : null;
		$object = self::describe_object( $row, $after );
		$content_pair = '@content' === (string) $row['field'] && is_array( $before ) && is_array( $after ) ? self::content_change( $before, $after ) : null;

		return array(
			'id'          => (int) $row['id'],
			'batch_id'    => (string) $row['batch_id'],
			'batch_size'  => $batch_size,
			'fix_id'      => (string) $row['fix_id'],
			'object_type' => (string) $row['object_type'],
			'object_id'   => (int) $row['object_id'],
			'object'      => $object,
			'field'       => (string) $row['field'],
			'field_label' => self::field_label( (string) $row['object_type'], (string) $row['field'] ),
			'kind'        => (string) $row['kind'],
			'source'      => (string) $row['source'],
			'agent'       => (string) $row['agent'],
			'note'        => (string) $row['note'],
			'before'      => 'add' === $row['kind'] ? null : ( $content_pair ? $content_pair[0] : self::display( (string) $row['field'], $before ) ),
			'after'       => 'delete' === $row['kind'] ? null : ( $content_pair ? $content_pair[1] : self::display( (string) $row['field'], $after ) ),
			'status'      => (string) $row['status'],
			'user'        => $user ? array( 'id' => (int) $user->ID, 'name' => $user->display_name ) : null,
			'created_at'  => mysql_to_rfc3339( $row['created_at'] ) . 'Z', // Stored in GMT.
			'undone_at'   => $row['undone_at'] ? mysql_to_rfc3339( $row['undone_at'] ) . 'Z' : null,
			'can_undo'    => 'applied' === $row['status'] && self::can_undo_row( $row ),
		);
	}

	private static function describe_object( array $row, $after ): array {
		$id = (int) $row['object_id'];
		switch ( $row['object_type'] ) {
			case 'post':
				$post = get_post( $id );
				return array(
					'title'    => $post ? html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) : '',
					'type'     => $post ? (string) $post->post_type : '',
					'edit_url' => $post ? (string) get_edit_post_link( $id, 'raw' ) : '',
					'exists'   => (bool) $post,
				);
			case 'option':
				return array(
					'title'    => __( 'Site setting', 'digispot-ai' ),
					'type'     => 'option',
					'edit_url' => '',
					'exists'   => true,
				);
			case 'redirect':
				// Adds carry {source, target, type}; CSV updates carry the whole row.
				$source = is_array( $after ) ? (string) ( $after['source'] ?? ( $after['old_url'] ?? '' ) ) : '';
				return array(
					/* translators: %s: redirect source path or pattern. */
					'title'    => '' !== $source ? sprintf( __( 'Redirect from %s', 'digispot-ai' ), $source ) : __( 'Redirect', 'digispot-ai' ),
					'type'     => 'redirect',
					'edit_url' => '',
					'exists'   => true,
				);
		}
		return array( 'title' => '', 'type' => '', 'edit_url' => '', 'exists' => false );
	}

	public static function field_label( string $object_type, string $field ): string {
		if ( 'option' === $object_type ) {
			if ( 'blog_public' === $field ) {
				return __( 'Search engine visibility', 'digispot-ai' );
			}
			if ( class_exists( 'Digispot_Theme_Compat' ) && Digispot_Theme_Compat::OPTION_TITLE_REWRITE === $field ) {
				return __( 'Title rewrite', 'digispot-ai' );
			}
			if ( 'digispot_titles_meta' === $field ) {
				return __( 'Title & description templates', 'digispot-ai' );
			}
			if ( 'digispot_schema_config' === $field ) {
				return __( 'Site-wide schema (Organization)', 'digispot-ai' );
			}
			if ( 'digispot_lcp_rules' === $field ) {
				return __( 'Main image rules', 'digispot-ai' );
			}
			if ( 'digispot_image_attributes' === $field ) {
				return __( 'Image alt and title text', 'digispot-ai' );
			}
			if ( 'digispot_google_site_verification' === $field ) {
				return __( 'Google verification code', 'digispot-ai' );
			}
			if ( 'digispot_exclude_posts' === $field ) {
				return __( 'Pages left out of the sitemap', 'digispot-ai' );
			}
			if ( Digispot_Fix_Log::SITE_DESCRIPTION === $field ) {
				return __( 'Site-wide description', 'digispot-ai' );
			}
			return $field;
		}
		$labels = array(
			'@content'                      => __( 'Page content', 'digispot-ai' ),
			'@page_schema'                  => __( 'Page schema', 'digispot-ai' ),
			'@redirect'                     => __( 'Redirect', 'digispot-ai' ),
			'_digispot_meta_title'          => __( 'SEO title', 'digispot-ai' ),
			'_digispot_meta_description'    => __( 'Meta description', 'digispot-ai' ),
			'_digispot_meta_robots'         => __( 'Robots', 'digispot-ai' ),
			'_digispot_canonical_url'       => __( 'Canonical URL', 'digispot-ai' ),
			'_digispot_focus_keyword'       => __( 'Focus keyword', 'digispot-ai' ),
			'_digispot_secondary_keywords'  => __( 'Secondary keywords', 'digispot-ai' ),
			'_digispot_og_title'            => __( 'Social title', 'digispot-ai' ),
			'_digispot_og_description'      => __( 'Social description', 'digispot-ai' ),
			'_digispot_og_image'            => __( 'Social image', 'digispot-ai' ),
			'_digispot_twitter_title'       => __( 'X title', 'digispot-ai' ),
			'_digispot_twitter_description' => __( 'X description', 'digispot-ai' ),
			'_digispot_twitter_image'       => __( 'X image', 'digispot-ai' ),
			'_digispot_social_cards_image'  => __( 'Social card image', 'digispot-ai' ),
			'_digispot_social_cards_source' => __( 'Social card image source', 'digispot-ai' ),
			'_digispot_social_unified'      => __( 'Same text on all networks', 'digispot-ai' ),
			'_digispot_schema_markup'       => __( 'Schema markup', 'digispot-ai' ),
			'_digispot_schema_fields'       => __( 'Schema fields', 'digispot-ai' ),
			'_digispot_schema_mode'         => __( 'Schema mode', 'digispot-ai' ),
			'_digispot_site_schema'         => __( 'Site schema', 'digispot-ai' ),
			'_digispot_local_location'      => __( 'Business location', 'digispot-ai' ),
			'_digispot_gtin'                => 'GTIN',
			'_digispot_mpn'                 => 'MPN',
			'_digispot_brand'               => __( 'Brand', 'digispot-ai' ),
			'_digispot_primary_category'    => __( 'Primary category', 'digispot-ai' ),
			'_digispot_lcp_image'           => __( 'Main image priority', 'digispot-ai' ),
			'_digispot_primary_product_cat' => __( 'Primary product category', 'digispot-ai' ),
			'_wp_attachment_image_alt'      => __( 'Image alt text', 'digispot-ai' ),
		);
		return $labels[ $field ] ?? $field;
	}

	/**
	 * Before/after text for a page-content change: the changed part of the HTML
	 * with some context around it, since edits such as an inserted link are
	 * usually invisible in the opening words. Null when the content is equal.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public static function content_change( array $before, array $after ): ?array {
		$bt = trim( (string) ( $before['post_title'] ?? '' ) );
		$at = trim( (string) ( $after['post_title'] ?? '' ) );
		$clean = function ( $html ): string {
			$html = (string) preg_replace( '/<!--.*?-->/s', ' ', (string) $html );
			return trim( (string) preg_replace( '/\s+/u', ' ', $html ) );
		};
		$bc = $clean( $before['post_content'] ?? '' );
		$ac = $clean( $after['post_content'] ?? '' );
		if ( $bc === $ac ) {
			if ( $bt !== $at ) {
				return null;
			}
			$same = __( 'Text unchanged; only formatting or page builder data changed.', 'digispot-ai' );
			return array( $same, $same );
		}

		$bl     = strlen( $bc );
		$al     = strlen( $ac );
		$prefix = 0;
		$max    = min( $bl, $al );
		while ( $prefix < $max && $bc[ $prefix ] === $ac[ $prefix ] ) {
			$prefix++;
		}
		$suffix = 0;
		while ( $suffix < $max - $prefix && $bc[ $bl - 1 - $suffix ] === $ac[ $al - 1 - $suffix ] ) {
			$suffix++;
		}
		// Back off to whole UTF-8 characters.
		while ( $prefix > 0 && ( ord( $bc[ $prefix ] ?? "\0" ) & 0xC0 ) === 0x80 ) {
			$prefix--;
		}
		while ( $suffix > 0 && ( ord( $bc[ $bl - $suffix ] ?? "\0" ) & 0xC0 ) === 0x80 ) {
			$suffix--;
		}

		$context = 100;
		$excerpt = function ( string $s, int $len ) use ( $prefix, $suffix, $context ): string {
			$lead_start = max( 0, $prefix - $context );
			$lead       = (string) mb_strcut( $s, $lead_start, $prefix - $lead_start, 'UTF-8' );
			$mid        = (string) substr( $s, $prefix, max( 0, $len - $suffix - $prefix ) );
			if ( mb_strlen( $mid, 'UTF-8' ) > 500 ) {
				$mid = mb_substr( $mid, 0, 240, 'UTF-8' ) . ' … ' . mb_substr( $mid, -240, null, 'UTF-8' );
			}
			$tail = (string) mb_strcut( $s, $len - $suffix, $context, 'UTF-8' );
			return ( $lead_start > 0 ? '…' : '' ) . $lead . $mid . $tail . ( $len - $suffix + $context < $len ? '…' : '' );
		};

		$b = $excerpt( $bc, $bl );
		$a = $excerpt( $ac, $al );
		if ( $bt !== $at ) {
			$b = $bt . ' — ' . $b;
			$a = $at . ' — ' . $a;
		}
		return array( $b, $a );
	}

	/** Short readable form of a stored value. */
	private static function display( string $field, $value ): string {
		if ( '@content' === $field && is_array( $value ) ) {
			$text = trim( (string) ( $value['post_title'] ?? '' ) );
			$body = wp_strip_all_tags( (string) ( $value['post_content'] ?? '' ) );
			$text = $text . ( '' !== $body ? ' — ' . wp_trim_words( $body, 40, '…' ) : '' );
		} elseif ( '@page_schema' === $field && is_array( $value ) ) {
			$text = wp_json_encode( $value['schema_json'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		} elseif ( 0 === strpos( $field, '_digispot_primary_' ) && is_numeric( $value ) ) {
			$term = (int) $value > 0 ? get_term( (int) $value ) : null;
			$text = $term instanceof WP_Term ? $term->name : '';
		} elseif ( is_bool( $value ) || ( in_array( $field, Digispot_Fix_Log_Recorder::option_names(), true ) && 'digispot_google_site_verification' !== $field && in_array( (string) $value, array( '0', '1', '' ), true ) ) ) {
			$text = $value ? __( 'On', 'digispot-ai' ) : __( 'Off', 'digispot-ai' );
		} elseif ( is_scalar( $value ) || null === $value ) {
			$text = (string) $value;
		} else {
			$text = (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		return mb_strlen( $text ) > self::DISPLAY_MAX ? mb_substr( $text, 0, self::DISPLAY_MAX ) . '…' : $text;
	}
}
