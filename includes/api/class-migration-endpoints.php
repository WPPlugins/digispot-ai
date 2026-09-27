<?php
/**
 * REST API Endpoints for Migration
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Migration_Endpoints {

	const SOURCES = array( 'rankmath', 'yoast' );

	/**
	 * Register the routes for the objects of the controller.
	 */
	public function register_routes() {
		$namespace = 'digispot-ai/v1';

		foreach ( self::SOURCES as $source ) {
			register_rest_route(
				$namespace,
				'/migration/' . $source,
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, 'run_migration' ),
						'permission_callback' => array( $this, 'migration_permissions_check' ),
						'args'                => array(
							'source' => array(
								'required' => false,
								'type'     => 'string',
								'enum'     => self::SOURCES,
								'default'  => $source,
							),
							'task'   => array(
								'required' => true,
								'type'     => 'string',
								'enum'     => array( 'settings', 'postmeta', 'redirects' ),
							),
							'offset' => array(
								'type'    => 'integer',
								'default' => 0,
							),
							'limit'  => array(
								'type'    => 'integer',
								'default' => 50,
							),
						),
					),
				)
			);

			register_rest_route(
				$namespace,
				'/migration/' . $source . '/stats',
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, 'get_stats' ),
						'permission_callback' => array( $this, 'migration_permissions_check' ),
						'args'                => array(
							'source' => array(
								'type'    => 'string',
								'enum'    => self::SOURCES,
								'default' => $source,
							),
						),
					),
				)
			);
		}
	}

	public function migration_permissions_check( $request ) {
		return current_user_can( 'manage_options' );
	}

	/**
	 * @param string $source
	 * @return string Importer class name.
	 */
	private function importer_class( $source ) {
		if ( 'yoast' === $source ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-yoast-importer.php';
			return 'Digispot_Yoast_Importer';
		}
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-rankmath-importer.php';
		return 'Digispot_RankMath_Importer';
	}

	private function plugin_active( $source ) {
		if ( 'yoast' === $source ) {
			return defined( 'WPSEO_VERSION' );
		}
		return defined( 'RANK_MATH_VERSION' );
	}

	private function plugin_file( $source ) {
		return 'yoast' === $source ? 'wordpress-seo/wp-seo.php' : 'seo-by-rank-math/rank-math.php';
	}

	public function get_stats( $request ) {
		$source  = $request->get_param( 'source' ) ?: 'rankmath';
		$class   = $this->importer_class( $source );
		$stats   = $class::get_stats();

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return rest_ensure_response(
			array(
				'success'   => true,
				'source'    => $source,
				'is_active' => is_plugin_active( $this->plugin_file( $source ) ) || $this->plugin_active( $source ),
				'stats'     => $stats,
			)
		);
	}

	public function run_migration( $request ) {
		$source = $request->get_param( 'source' ) ?: 'rankmath';
		$task   = $request->get_param( 'task' );
		$offset = (int) $request->get_param( 'offset' );
		$limit  = (int) $request->get_param( 'limit' );

		$class = $this->importer_class( $source );

		try {
			switch ( $task ) {
				case 'settings':
					$result = $class::migrate_settings();
					break;
				case 'postmeta':
					$result = $class::migrate_postmeta( $offset, $limit );
					break;
				case 'redirects':
					$result = $class::migrate_redirects( $offset, $limit );
					break;
				default:
					return new WP_Error( 'invalid_task', 'Unknown migration task', array( 'status' => 400 ) );
			}
		} catch ( Exception $e ) {
			return new WP_Error( 'migration_failed', $e->getMessage(), array( 'status' => 500 ) );
		}

		$result['source'] = $source;
		return rest_ensure_response( $result );
	}
}
