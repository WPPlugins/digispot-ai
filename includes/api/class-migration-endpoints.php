<?php
/**
 * REST API Endpoints for Migration
 *
 * GET  /migration/sources                every importer with detection counts + progress
 * POST /migration/{source}               task: start | settings | postmeta | redirects | finish
 * GET  /migration/{source}/stats         1.0.0 shape plus has_data, counts, progress
 * POST /migration/{source}/deactivate    deactivate the source plugin after an import
 * GET  /migration/sessions              past imports with live change counts
 * POST /migration/sessions/{id}/undo     undo one import (sliced; loop on next_before_id)
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-migration-detector.php';

class Digispot_Migration_Endpoints {

	const SOURCES = array( 'yoast', 'rankmath', 'aioseo', 'seopress', 'redirection' );

	const TASKS = array( 'start', 'settings', 'postmeta', 'redirects', 'finish' );

	const MAX_LIMIT = 200;

	/**
	 * Register the routes for the objects of the controller.
	 */
	public function register_routes() {
		$namespace = 'digispot-ai/v1';
		$sources   = array_keys( Digispot_Migration_Detector::importers() );

		register_rest_route(
			$namespace,
			'/migration/sources',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sources' ),
					'permission_callback' => array( $this, 'migration_permissions_check' ),
					'args'                => array(
						'fresh' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/migration/sessions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sessions' ),
					'permission_callback' => array( $this, 'migration_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/migration/sessions/(?P<id>' . trim( Digispot_Migration_Session::ID_PATTERN, '^$' ) . ')/undo',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'undo_session' ),
					'permission_callback' => array( $this, 'migration_permissions_check' ),
					'args'                => array(
						'force'     => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'before_id' => array(
							'type'    => 'integer',
							'default' => 0,
							'minimum' => 0,
						),
						'limit'     => array(
							'type'    => 'integer',
							'default' => Digispot_Migration_Session::UNDO_LIMIT,
							'minimum' => 1,
							'maximum' => 500,
						),
					),
				),
			)
		);

		foreach ( $sources as $source ) {
			register_rest_route(
				$namespace,
				'/migration/' . $source,
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						// The source is the route itself, not a client-supplied
						// param (see the /deactivate route below): a request
						// body couldn't otherwise make this literal-path route
						// run a batch against a different importer than its URL.
						'callback'            => function ( $request ) use ( $source ) {
							return $this->run_migration( $request, $source );
						},
						'permission_callback' => array( $this, 'migration_permissions_check' ),
						'args'                => array(
							'task'     => array(
								'required' => true,
								'type'     => 'string',
								'enum'     => self::TASKS,
							),
							'offset'   => array(
								'type'    => 'integer',
								'default' => 0,
								'minimum' => 0,
							),
							'limit'    => array(
								'type'    => 'integer',
								'default' => 50,
							),
							'after_id' => array(
								'type'    => 'integer',
								'default' => 0,
								'minimum' => 0,
							),
							// task=start: keep = fill only empty Digispot fields; overwrite = replace them too.
							'mode'     => array(
								'type'    => 'string',
								'enum'    => Digispot_Migration_Session::MODES,
								'default' => 'keep',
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
						'callback'            => function ( $request ) use ( $source ) {
							return $this->get_stats( $request, $source );
						},
						'permission_callback' => array( $this, 'migration_permissions_check' ),
					),
				)
			);

			register_rest_route(
				$namespace,
				'/migration/' . $source . '/deactivate',
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						// The source is the route itself, not a client-supplied
						// param: a request body couldn't otherwise make this
						// literal-path route deactivate a different plugin than
						// its URL says.
						'callback'            => function ( $request ) use ( $source ) {
							return $this->deactivate( $request, $source );
						},
						'permission_callback' => array( $this, 'migration_permissions_check' ),
					),
				)
			);
		}
	}

	public function migration_permissions_check( $request ) {
		return current_user_can( 'manage_options' );
	}

	/**
	 * @return Digispot_Importer_Base|WP_Error
	 */
	private function importer_by_id( string $source ) {
		$importer = '' !== $source ? Digispot_Migration_Detector::importer( $source ) : null;
		if ( ! $importer ) {
			return new WP_Error( 'unknown_source', __( 'That SEO plugin is not supported for import.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		return $importer;
	}

	public function get_sources( $request ) {
		try {
			$sources = Digispot_Migration_Detector::sources( (bool) $request->get_param( 'fresh' ) );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error( 'Migration source detection failed', array( 'error' => $e->getMessage() ) );
			}
			return new WP_Error( 'detection_failed', __( 'Couldn\'t check for other SEO plugins. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response(
			array(
				'success'           => true,
				'head_owner'        => Digispot_Migration_Detector::head_owner(),
				'head_owner_source' => Digispot_Migration_Detector::head_owner_source(),
				'sources'           => $sources,
			)
		);
	}

	public function get_stats( $request, string $route_source ) {
		$importer = $this->importer_by_id( $route_source );
		if ( is_wp_error( $importer ) ) {
			return $importer;
		}
		$row = Digispot_Migration_Detector::source_row( $importer->id() );

		return rest_ensure_response(
			array(
				'success'   => true,
				'source'    => $importer->id(),
				'is_active' => $importer->is_active(),
				'stats'     => $importer->counts(),
				'has_data'  => (bool) $row['has_data'],
				'counts'    => $row['counts'],
				'progress'  => $row['progress'],
			)
		);
	}

	public function run_migration( $request, string $route_source ) {
		$importer = $this->importer_by_id( $route_source );
		if ( is_wp_error( $importer ) ) {
			return $importer;
		}
		$source   = $importer->id();
		$task     = (string) $request->get_param( 'task' );
		$offset   = max( 0, (int) $request->get_param( 'offset' ) );
		$limit    = max( 1, min( self::MAX_LIMIT, (int) $request->get_param( 'limit' ) ) );
		$after_id = max( 0, (int) $request->get_param( 'after_id' ) );

		if ( in_array( $task, array( 'settings', 'postmeta', 'redirects' ), true ) && ! in_array( $task, $importer->supports(), true ) ) {
			return new WP_Error(
				'unsupported_task',
				/* translators: %s: plugin name. */
				sprintf( __( '%s has no data of this kind to import.', 'digispot-ai' ), $importer->label() ),
				array( 'status' => 400 )
			);
		}

		try {
			switch ( $task ) {
				case 'start':
					$progress = Digispot_Migration_Progress::start( $source, (string) $request->get_param( 'mode' ) );
					Digispot_Migration_Detector::invalidate();
					return rest_ensure_response(
						array(
							'success'  => true,
							'source'   => $source,
							'task'     => 'start',
							'progress' => Digispot_Migration_Progress::for_response( $progress ),
						)
					);

				case 'finish':
					return rest_ensure_response( $this->finish( $source ) );

				case 'settings':
					// A 1.0.0 client starts a run with task=settings: reset then.
					$current = Digispot_Migration_Progress::get( $source );
					if ( 0 === $offset && 0 === $after_id && ( null === $current || 'running' !== ( $current['status'] ?? '' ) ) ) {
						Digispot_Migration_Progress::start( $source );
					}
					$this->bind_session( $importer );
					$result = $importer->import_settings();
					break;

				case 'postmeta':
					$this->bind_session( $importer );
					$result = $importer->import_postmeta( $limit, $after_id, $offset );
					break;

				case 'redirects':
					$this->bind_session( $importer );
					$result = $importer->import_redirects( $limit, $after_id, $offset );
					break;

				default:
					return new WP_Error( 'invalid_task', __( 'Unknown migration task', 'digispot-ai' ), array( 'status' => 400 ) );
			}
		} catch ( \Throwable $e ) {
			Digispot_Migration_Progress::fail( $source, $e->getMessage() );
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error(
					'Migration batch failed',
					array(
						'source' => $source,
						'task'   => $task,
						'error'  => $e->getMessage(),
					)
				);
			}
			return new WP_Error(
				'migration_failed',
				__( 'The import stopped on a database error. Nothing was lost; press Resume to continue.', 'digispot-ai' ),
				array( 'status' => 500 )
			);
		}

		$progress = Digispot_Migration_Progress::record( $source, $task, $result );
		Digispot_Migration_Detector::invalidate();

		$result['source']   = $source;
		$result['task']     = $task;
		$result['progress'] = Digispot_Migration_Progress::for_response( $progress );
		if ( ! isset( $result['next_after_id'] ) ) {
			$result['next_after_id'] = 0;
		}
		if ( ! isset( $result['done'] ) ) {
			$result['done'] = true;
		}
		return rest_ensure_response( $result );
	}

	/** Point the importer at the current run's session and conflict mode. */
	private function bind_session( Digispot_Importer_Base $importer ): void {
		$session_id = Digispot_Migration_Progress::session_id( $importer->id() );
		$row        = Digispot_Migration_Progress::get( $importer->id() );
		$importer->set_session( $session_id, (string) ( $row['mode'] ?? 'keep' ) );
	}

	public function get_sessions() {
		return rest_ensure_response(
			array(
				'success'  => true,
				'sessions' => Digispot_Migration_Session::all(),
			)
		);
	}

	public function undo_session( $request ) {
		$id = (string) $request['id'];
		if ( ! Digispot_Migration_Session::get( $id ) ) {
			return new WP_Error( 'not_found', __( 'That import was not found. It may be older than the change history keeps.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		try {
			$result = Digispot_Migration_Session::undo(
				$id,
				(bool) $request->get_param( 'force' ),
				max( 0, (int) $request->get_param( 'before_id' ) ),
				(int) $request->get_param( 'limit' )
			);
		} catch ( \Throwable $e ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error( 'Import undo failed', array( 'session' => $id, 'error' => $e->getMessage() ) );
			}
			return new WP_Error( 'undo_failed', __( 'Undo stopped on an error. Nothing was lost; try again to continue.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		$result['success'] = true;
		return rest_ensure_response( $result );
	}

	private function finish( string $source ): array {
		$importer = Digispot_Migration_Detector::importer( $source );
		$progress = Digispot_Migration_Progress::finish( $source, $importer ? $importer->fingerprint() : '' );
		unset( $progress['fingerprint'] );

		if ( class_exists( 'Digispot_Onboarding' ) ) {
			Digispot_Onboarding::mark_migration_source_done( $source );
		}

		/**
		 * Fires when an import from another SEO plugin completes.
		 *
		 * @param string $source Source id.
		 * @param array  $totals Run totals (processed counts, fields, skipped, …).
		 */
		do_action( 'digispot_migration_finished', $source, $progress['totals'] ?? array() );
		Digispot_Migration_Detector::invalidate();

		// One page-cache purge for the whole run (every batch suspended its
		// own purging) — only when Digispot's tags are the ones actually on
		// the live page.
		if ( class_exists( 'Digispot_Cache_Purger' ) && class_exists( 'Digispot_Head_Manager' ) && Digispot_Head_Manager::owns_head() ) {
			try {
				Digispot_Cache_Purger::purge_all();
			} catch ( \Throwable $e ) {
				if ( class_exists( 'Digispot_Logger' ) ) {
					Digispot_Logger::warning( 'Post-import cache purge failed', array( 'source' => $source, 'error' => $e->getMessage() ) );
				}
			}
		}

		$progress = Digispot_Migration_Progress::for_response( $progress );
		return array(
			'success'    => true,
			'source'     => $source,
			'task'       => 'finish',
			'session_id' => (string) ( $progress['session_id'] ?? '' ),
			'totals'     => $progress['totals'],
			'progress'   => $progress,
		);
	}

	public function deactivate( $request, string $route_source ) {
		$importer = $this->importer_by_id( $route_source );
		if ( is_wp_error( $importer ) ) {
			return $importer;
		}
		$fail = new WP_Error(
			'cannot_deactivate',
			/* translators: %s: plugin name. */
			sprintf( __( 'Couldn\'t deactivate %s. Deactivate it from the Plugins screen.', 'digispot-ai' ), $importer->label() ),
			array( 'status' => 403 )
		);
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return $fail;
		}
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$files = array();
		foreach ( $importer->plugin_files() as $file ) {
			if ( ! is_plugin_active( $file ) ) {
				continue;
			}
			if ( is_multisite() && is_plugin_active_for_network( $file ) ) {
				return $fail; // network-activated: only a network admin may change it
			}
			$files[] = $file;
		}
		if ( ! empty( $files ) ) {
			// Deactivate only; the plugin and its data stay installed.
			deactivate_plugins( $files );
		}
		Digispot_Migration_Detector::invalidate();

		$row = Digispot_Migration_Detector::source_row( $importer->id() );
		if ( ! empty( $files ) ) {
			// The plugin's constants stay defined until this request ends.
			$row['active'] = false;
		}
		return rest_ensure_response(
			array(
				'success'     => true,
				'deactivated' => $files,
				'source'      => $row,
			)
		);
	}
}
