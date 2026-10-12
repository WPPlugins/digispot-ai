<?php
/**
 * Read batch: several plugin GET routes answered in one HTTP request.
 *
 * Every admin screen reads 10-40 small endpoints. Each one costs a full
 * WordPress boot (all active plugins' `init`), while the endpoints themselves
 * take a few milliseconds, so the screens spent most of their load time
 * booting WordPress over and over. The admin app groups the GETs it issues
 * together and sends them here; each one is dispatched internally with its
 * own route, arguments and permission check, exactly as if it had been
 * requested on its own.
 *
 * POST /digispot-ai/v1/batch  { "requests": [ { "path": "/seo-audit/stats?x=1" }, ... ] }
 *   → { "responses": [ { "status": 200, "headers": {...}, "body": ... }, ... ] }
 *
 * Only GET routes of this plugin's namespace are allowed.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Rest_Batch {

	const NAMESPACE_PREFIX = '/digispot-ai/v1';
	const MAX_REQUESTS     = 25;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_rest_route(
			'digispot-ai/v1',
			'/batch',
			array(
				'methods'             => 'POST',
				// Each request in the batch runs its own route's permission check.
				'permission_callback' => 'is_user_logged_in',
				'callback'            => array( __CLASS__, 'handle' ),
				'args'                => array(
					'requests' => array(
						'required' => true,
						'type'     => 'array',
						'maxItems' => self::MAX_REQUESTS,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'path' => array( 'type' => 'string', 'required' => true ),
							),
						),
					),
				),
			)
		);
	}

	public static function handle( WP_REST_Request $request ) {
		$responses = array();
		foreach ( (array) $request->get_param( 'requests' ) as $item ) {
			$responses[] = self::dispatch_one( is_array( $item ) ? (string) ( $item['path'] ?? '' ) : '' );
		}
		return rest_ensure_response( array( 'responses' => $responses ) );
	}

	/** @return array{status:int,headers:array,body:mixed} */
	private static function dispatch_one( $path ) {
		$parts = wp_parse_url( $path );
		$route = isset( $parts['path'] ) ? '/' . ltrim( $parts['path'], '/' ) : '';
		if ( '' === $route || '/' === $route || false !== strpos( $route, '..' ) || 0 === strpos( $route, '/batch' ) ) {
			return self::error( 'digispot_batch_invalid_path', __( 'Invalid request path.', 'digispot-ai' ), 400 );
		}

		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $query );
		}

		$sub = new WP_REST_Request( 'GET', self::NAMESPACE_PREFIX . $route );
		$sub->set_query_params( $query );

		// A few older handlers read $_GET directly; give them this request's query.
		$saved_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- restored below.
		$_GET      = wp_slash( $query ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		try {
			$response = rest_do_request( $sub );
			$server   = rest_get_server();
			$out      = array(
				'status'  => (int) $response->get_status(),
				'headers' => (object) $response->get_headers(),
				'body'    => $server->response_to_data( $response, false ),
			);
		} catch ( Throwable $e ) {
			$out = self::error( 'digispot_batch_failed', __( 'This request failed on the server.', 'digispot-ai' ), 500 );
		} finally {
			$_GET = $saved_get;
		}
		return $out;
	}

	private static function error( $code, $message, $status ) {
		return array(
			'status'  => $status,
			'headers' => new stdClass(),
			'body'    => array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => $status ),
			),
		);
	}
}

Digispot_Rest_Batch::init();
