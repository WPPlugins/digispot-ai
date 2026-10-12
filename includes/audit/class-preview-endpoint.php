<?php
/**
 * REST route for the live-score preview (namespace digispot-ai/v1):
 *
 *  POST /seo-audit/preview  Score a draft — title/content/meta/schema/ACF —
 *                           against the same 27 checkers the full audit uses,
 *                           WITHOUT ever writing to seo_analysis/seo_issues/
 *                           seo_history. See Digispot_SEO_Analyzer::preview()
 *                           and Digispot_Preview_Source.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-preview-source.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';

final class Digispot_Preview_Endpoint {

	const NS = 'digispot-ai/v1';

	/** Combined content + ACF JSON size limit (bytes). */
	const MAX_PAYLOAD_BYTES = 1048576; // 1 MB

	/** Per-user minimum interval between preview requests (ms). */
	const RATE_LIMIT_MS = 500;

	/** The only post-meta keys a draft payload may override. */
	const ALLOWED_META_KEYS = array(
		'_digispot_meta_title',
		'_digispot_meta_description',
		'_digispot_focus_keyword',
		'_digispot_secondary_keywords',
		'_digispot_canonical_url',
		'_digispot_meta_robots',
		'_digispot_og_title',
		'_digispot_og_description',
		'_digispot_og_image',
		'_digispot_twitter_title',
		'_digispot_twitter_description',
		'_digispot_twitter_image',
		'_digispot_social_unified',
		'_digispot_social_cards_image',
		'_digispot_schema_markup',
	);

	public static function register_routes(): void {
		register_rest_route(
			self::NS,
			'/seo-audit/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'can_preview' ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request
	 * @return bool|WP_Error
	 */
	public static function can_preview( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'You must be logged in to preview a page.', 'digispot-ai' ), array( 'status' => 401 ) );
		}

		$body    = (array) $request->get_json_params();
		$post_id = (int) ( $body['post_id'] ?? $request->get_param( 'post_id' ) );

		// Capability checked before existence, and both failure modes return
		// the SAME error: the per-post SEO check is already false for an id
		// that doesn't exist (it runs WordPress's own per-post edit check,
		// which denies missing posts), so a 404-vs-403 split here would let a
		// logged-in-but-unprivileged user enumerate which post ids exist on
		// the site.
		if ( $post_id <= 0 || ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
			return new WP_Error( 'rest_forbidden', __( "You don't have permission to edit this page.", 'digispot-ai' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		try {
			if ( ! digispot_live_score_enabled() ) {
				return new WP_Error( 'digispot_preview_disabled', __( 'Live scoring is turned off for this site.', 'digispot-ai' ), array( 'status' => 503 ) );
			}

			// Whole-body guard first: content + ACF isn't the only unbounded
			// field — excerpt, title, schema.page_level_schema and meta are
			// too. Reject an oversized request before it's even decoded. The
			// 64 KB of slack over the advertised content+ACF budget covers a
			// reasonable payload's other fields without loosening that budget.
			if ( strlen( $request->get_body() ) > self::MAX_PAYLOAD_BYTES + 65536 ) {
				return new WP_Error( 'digispot_preview_too_large', __( 'This draft is too large to score live. It will update after you save.', 'digispot-ai' ), array( 'status' => 413 ) );
			}

			$body = $request->get_json_params();
			if ( ! is_array( $body ) ) {
				return new WP_Error( 'digispot_preview_bad_request', __( 'Expected a JSON body.', 'digispot-ai' ), array( 'status' => 400 ) );
			}

			$post_id = (int) ( $body['post_id'] ?? 0 );
			if ( $post_id <= 0 || ! get_post( $post_id ) ) {
				return new WP_Error( 'digispot_preview_no_post', __( "This page couldn't be found.", 'digispot-ai' ), array( 'status' => 404 ) );
			}

			$content       = isset( $body['content'] ) ? (string) $body['content'] : '';
			$acf_bytes     = isset( $body['acf'] ) ? (string) wp_json_encode( $body['acf'] ) : '';
			$builder_bytes = isset( $body['builder']['data'] ) ? (string) wp_json_encode( $body['builder']['data'] ) : '';
			if ( strlen( $content ) + strlen( $acf_bytes ) + strlen( $builder_bytes ) > self::MAX_PAYLOAD_BYTES ) {
				return new WP_Error( 'digispot_preview_too_large', __( 'This draft is too large to score live. It will update after you save.', 'digispot-ai' ), array( 'status' => 413 ) );
			}

			$rate = self::check_rate_limit( get_current_user_id() );
			if ( is_wp_error( $rate ) ) {
				return $rate;
			}

			$payload = self::sanitize_payload( $body, $content );

			$response = self::with_http_blocked(
				function () use ( $post_id, $payload ) {
					return self::compute_response( $post_id, $payload );
				}
			);

			$rest_response = new WP_REST_Response( $response, 200 );
			$rest_response->header( 'Cache-Control', 'no-store' );
			return $rest_response;
		} catch ( \Throwable $e ) {
			Digispot_Logger::error( 'Live-score preview failed', array( 'error' => $e->getMessage() ) );
			return new WP_Error( 'digispot_preview_failed', __( "Couldn't score this draft. Your saved score is unchanged.", 'digispot-ai' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * 1 request / 500 ms per user (transient). A healthy client (800 ms
	 * debounce + 1 s minimum interval, R15) never sees this — it only stops
	 * scripts hammering the endpoint.
	 *
	 * @param int $user_id
	 * @return true|WP_Error
	 */
	private static function check_rate_limit( int $user_id ) {
		$key  = 'digispot_preview_rl_' . $user_id;
		$last = get_transient( $key );
		$now  = microtime( true );

		if ( false !== $last && ( $now - (float) $last ) * 1000 < self::RATE_LIMIT_MS ) {
			$retry_after_ms = (int) ceil( self::RATE_LIMIT_MS - ( $now - (float) $last ) * 1000 );
			return new WP_Error(
				'digispot_preview_too_fast',
				__( 'Scoring too frequently — please slow down.', 'digispot-ai' ),
				array( 'status' => 429, 'retry_after_ms' => max( 1, $retry_after_ms ) )
			);
		}

		set_transient( $key, $now, 2 );
		return true;
	}

	/**
	 * Allow-list every field the preview will read. Content is NOT run
	 * through wp_kses_post() — the analyzer needs the real markup (heading
	 * tags, image alt attributes, link rel values) and nothing is stored.
	 *
	 * @param array  $body
	 * @param string $content
	 * @return array
	 */
	private static function sanitize_payload( array $body, string $content ): array {
		$payload = array();

		// Echoed back verbatim so the client can drop a stale response that
		// arrives after a newer request was already sent (see client.ts).
		if ( array_key_exists( 'fingerprint', $body ) && is_string( $body['fingerprint'] ) ) {
			$payload['fingerprint'] = sanitize_key( $body['fingerprint'] );
		}

		if ( array_key_exists( 'title', $body ) ) {
			$payload['title'] = sanitize_text_field( (string) $body['title'] );
		}
		if ( array_key_exists( 'content', $body ) ) {
			$payload['content'] = $content;
		}
		if ( array_key_exists( 'excerpt', $body ) ) {
			$payload['excerpt'] = wp_kses_post( (string) $body['excerpt'] );
		}
		if ( array_key_exists( 'slug', $body ) ) {
			$payload['slug'] = sanitize_title( (string) $body['slug'] );
		}
		if ( array_key_exists( 'status', $body ) && is_string( $body['status'] ) ) {
			$payload['status'] = sanitize_key( $body['status'] );
		}
		if ( array_key_exists( 'featured_media', $body ) ) {
			$payload['featured_media'] = (int) $body['featured_media'];
		}

		if ( isset( $body['meta'] ) && is_array( $body['meta'] ) ) {
			$meta = array();
			foreach ( self::ALLOWED_META_KEYS as $key ) {
				if ( ! array_key_exists( $key, $body['meta'] ) ) {
					continue;
				}
				$value = $body['meta'][ $key ];
				if ( is_array( $value ) ) {
					$meta[ $key ] = self::sanitize_meta_array( $value );
				} else {
					$meta[ $key ] = sanitize_text_field( (string) $value );
				}
			}
			$payload['meta'] = $meta;
		}

		if ( isset( $body['schema'] ) && is_array( $body['schema'] ) ) {
			$schema = array();
			if ( isset( $body['schema']['schema_mode'] ) ) {
				$schema['schema_mode'] = sanitize_key( (string) $body['schema']['schema_mode'] );
			}
			if ( isset( $body['schema']['schema_type'] ) ) {
				$schema['schema_type'] = sanitize_text_field( (string) $body['schema']['schema_type'] );
			}
			if ( isset( $body['schema']['auto_generate'] ) ) {
				$schema['auto_generate'] = (bool) $body['schema']['auto_generate'];
			}
			if ( isset( $body['schema']['page_level_schema'] ) && is_string( $body['schema']['page_level_schema'] ) ) {
				$schema['page_level_schema'] = $body['schema']['page_level_schema'];
			}
			// Builder values; Digispot_Schema_Types::build() filters them by the type's field list.
			if ( isset( $body['schema']['fields'] ) && is_array( $body['schema']['fields'] ) ) {
				$schema['fields'] = $body['schema']['fields'];
			}
			$payload['schema'] = $schema;
		}

		if ( isset( $body['acf'] ) && is_array( $body['acf'] ) ) {
			$acf = array();
			foreach ( $body['acf'] as $field ) {
				if ( ! is_array( $field ) || empty( $field['name'] ) || ! in_array( $field['type'] ?? '', Digispot_Preview_Source::ACF_ALLOWED_TYPES, true ) ) {
					continue;
				}
				$acf[] = array(
					'name'  => sanitize_key( (string) $field['name'] ),
					'type'  => sanitize_key( (string) $field['type'] ),
					'value' => self::sanitize_acf_value( $field['type'], $field['value'] ?? null ),
				);
			}
			$payload['acf'] = $acf;
		}

		// Live builder draft (1.0.1, R11) — the id is only ever compared
		// against the post's own adapter server-side (Digispot_Preview_Source),
		// never trusted to pick which adapter renders. `data` is structural
		// JSON (an Elementor `elements` tree, or [] for Beaver, which reads
		// its own _fl_builder_draft instead), rendered only by that builder's
		// own trusted print pipeline and never stored — not run through a
		// text sanitizer the way `content` isn't either.
		if ( isset( $body['builder'] ) && is_array( $body['builder'] ) ) {
			$payload['builder'] = array(
				'id'   => isset( $body['builder']['id'] ) ? sanitize_key( (string) $body['builder']['id'] ) : '',
				'data' => isset( $body['builder']['data'] ) && is_array( $body['builder']['data'] ) ? $body['builder']['data'] : null,
			);
		}

		return $payload;
	}

	/**
	 * @param array $value
	 * @return array
	 */
	private static function sanitize_meta_array( array $value ): array {
		$out = array();
		foreach ( $value as $k => $v ) {
			$key = is_string( $k ) ? sanitize_key( $k ) : $k;
			if ( is_array( $v ) ) {
				$out[ $key ] = self::sanitize_meta_array( $v );
			} elseif ( is_scalar( $v ) ) {
				$out[ $key ] = sanitize_text_field( (string) $v );
			}
		}
		return $out;
	}

	/**
	 * @param string $type
	 * @param mixed  $value
	 * @return mixed
	 */
	private static function sanitize_acf_value( $type, $value ) {
		if ( in_array( $type, array( 'image' ), true ) ) {
			return (int) $value;
		}
		if ( 'gallery' === $type && is_array( $value ) ) {
			return array_map( 'intval', $value );
		}
		if ( 'link' === $type && is_array( $value ) ) {
			return array(
				'url'   => isset( $value['url'] ) ? esc_url_raw( (string) $value['url'] ) : '',
				'title' => isset( $value['title'] ) ? sanitize_text_field( (string) $value['title'] ) : '',
			);
		}
		if ( 'wysiwyg' === $type ) {
			return wp_kses_post( (string) $value );
		}
		if ( 'url' === $type ) {
			return esc_url_raw( (string) $value );
		}
		return sanitize_textarea_field( (string) $value );
	}

	/**
	 * Belt and braces: supports_preview()=false checkers never run against a
	 * preview, but a shortcode or block in the draft content could still try
	 * to phone out (or resolve an oEmbed and write _oembed_* post meta) while
	 * the_content runs. Block every outbound request for the duration.
	 *
	 * @param callable $fn
	 * @return mixed
	 */
	private static function with_http_blocked( callable $fn ) {
		$block = function () {
			return new WP_Error( 'digispot_preview_offline', __( 'Outbound requests are disabled during a live-score preview.', 'digispot-ai' ) );
		};
		add_filter( 'pre_http_request', $block, 1 );
		add_filter( 'pre_oembed_result', '__return_empty_string' );
		try {
			return $fn();
		} finally {
			remove_filter( 'pre_http_request', $block, 1 );
			remove_filter( 'pre_oembed_result', '__return_empty_string' );
		}
	}

	/**
	 * @param int   $post_id
	 * @param array $payload Sanitised payload.
	 * @return array
	 */
	private static function compute_response( int $post_id, array $payload ): array {
		$source   = new Digispot_Preview_Source( $post_id, $payload );
		$analyzer = new Digispot_SEO_Analyzer();
		$result   = $analyzer->preview( $post_id, $source );

		$issues = array();
		foreach ( $result['results'] as $r ) {
			$issues[] = array(
				'checker_id'     => $r['checker_id'],
				'checker_name'   => $r['checker_name'],
				'category'       => $r['category'],
				'pack'           => $r['pack'] ?? null,
				'severity'       => $r['severity'],
				'score'          => (int) $r['score'],
				'message'        => $r['message'],
				'recommendation' => $r['recommendation'],
				'data'           => is_array( $r['data'] ?? null ) ? $r['data'] : array(),
				'status'         => $r['status'] ?? 'preview',
				'stored'         => ! empty( $r['stored'] ),
			);
		}

		$counts = $result['issue_counts'];

		return array(
			'fingerprint'       => isset( $payload['fingerprint'] ) ? $payload['fingerprint'] : '',
			'overall_score'     => (int) $result['scores']['overall'],
			'grade'             => $result['grade'],
			// NULL when the category has zero results (every checker in a
			// disabled pack) — "not measured", not a scored 0.
			'meta_score'        => is_null( $result['scores']['meta'] ) ? null : (int) $result['scores']['meta'],
			'content_score'     => is_null( $result['scores']['content'] ) ? null : (int) $result['scores']['content'],
			'technical_score'   => is_null( $result['scores']['technical'] ) ? null : (int) $result['scores']['technical'],
			'readability_score' => is_null( $result['scores']['readability'] ) ? null : (int) $result['scores']['readability'],
			'total_issues'      => (int) $counts['total'],
			'critical_issues'   => (int) $counts['critical'],
			'warning_issues'    => (int) $counts['warning'],
			'info_issues'       => (int) $counts['info'],
			'success_issues'    => (int) ( $counts['success'] ?? 0 ),
			'issues'            => $issues,
			'live_checkers'     => $result['live_checkers'],
			'stored_checkers'   => $result['stored_checkers'],
			'pending_checkers'  => $result['pending_checkers'],
			'saved_score'       => $result['saved_score'],
			'saved_at'          => $result['saved_at'],
			'document_source'   => $source->document_source(),
			'head_owner'        => $source->head_owner(),
			'acf_fields_scored' => $source->acf_fields_scored(),
			'elapsed_ms'        => $result['elapsed_ms'],
			// Additive (1.0.1): which adapter owns this post and whether
			// content_html() actually scored a live, unsaved draft from it
			// (false also covers "no builder payload sent" and "render
			// failed/empty" — both fell back to the saved output above).
			'builder'           => array(
				'id'           => Digispot_Builder_Registry::instance()->for_post( $post_id )->id(),
				'draft_scored' => $source->builder_draft_scored(),
			),
		);
	}
}
