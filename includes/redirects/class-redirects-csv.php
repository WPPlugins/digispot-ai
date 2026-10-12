<?php
/**
 * Redirects CSV: export every redirect, import with a preview first.
 *
 * Columns: id, source, target, type, match, status, group, starts_at, ends_at, note, hits.
 * Import: header row required, any column order, unknown columns ignored;
 * only source (and target, except for 410/451) required; defaults 301,
 * exact, active. A row updates the redirect with its id, else the one with
 * its source, else creates one. hits is read on create only. Import never
 * deletes. Every write goes through Digispot_Redirects_Manager (path
 * sanitising, loop guard, chain consolidation) inside one change-history
 * batch (the import id), so the whole import can be undone at once.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Redirects_CSV {

	const COLUMNS  = array( 'id', 'source', 'target', 'type', 'match', 'status', 'group', 'starts_at', 'ends_at', 'note', 'hits' );
	const MAX_ROWS = 5000;
	const PREVIEW  = 50;

	private static function manager() {
		return new Digispot_Redirects_Manager();
	}

	private static function iso( $mysql ) {
		return $mysql ? gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $mysql . ' UTC' ) ) : '';
	}

	/** CSV text of every redirect (formula-guarded). */
	public static function export() {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_redirects';
		$rows  = array( self::COLUMNS );
		$ready = Digispot_Redirects_Manager::schema_ready();
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery -- table name from $wpdb->prefix.
			$rows[] = array(
				(string) $r['id'],
				(string) $r['old_url'],
				(string) $r['new_url'],
				(string) $r['redirect_type'],
				(string) $r['match_type'],
				'active' === $r['status'] ? 'active' : 'inactive',
				$ready ? (string) $r['group_name'] : '',
				$ready ? self::iso( $r['starts_at'] ) : '',
				$ready ? self::iso( $r['ends_at'] ) : '',
				$ready ? (string) $r['note'] : '',
				(string) $r['hits'],
			);
		}
		return Digispot_SEO_CSV::build( $rows );
	}

	/**
	 * Parse and classify every row.
	 *
	 * @return array{rows:array,error?:WP_Error}
	 */
	private static function plan( $csv ) {
		$lines = Digispot_SEO_CSV::parse( (string) $csv );
		if ( ! $lines ) {
			return array( 'error' => new WP_Error( 'empty_csv', __( 'The file is empty.', 'digispot-ai' ), array( 'status' => 400 ) ) );
		}
		$header = array_map(
			static function ( $h ) {
				return strtolower( trim( (string) preg_replace( '/^\xEF\xBB\xBF/', '', (string) $h ) ) );
			},
			array_shift( $lines )
		);
		if ( ! in_array( 'source', $header, true ) || ! in_array( 'target', $header, true ) ) {
			return array(
				'error' => new WP_Error(
					'bad_header',
					/* translators: %s: example CSV header line */
					sprintf( __( 'The first line must name the columns, separated by commas. For example: %s', 'digispot-ai' ), 'source,target,type,group' ),
					array( 'status' => 400 )
				),
			);
		}
		if ( count( $lines ) > self::MAX_ROWS ) {
			/* translators: %s: maximum number of rows */
			return array( 'error' => new WP_Error( 'too_many_rows', sprintf( __( 'A file can hold at most %s redirects. Split it and import each part.', 'digispot-ai' ), number_format_i18n( self::MAX_ROWS ) ), array( 'status' => 400 ) ) );
		}
		$col = array_flip( $header );
		$get = static function ( array $line, $name ) use ( $col ) {
			return isset( $col[ $name ], $line[ $col[ $name ] ] ) ? trim( Digispot_SEO_CSV::unguard( (string) $line[ $col[ $name ] ] ) ) : null;
		};

		$manager = self::manager();
		$types   = array_merge( Digispot_Redirects_Manager::LOCATION_CODES, Digispot_Redirects_Manager::NO_LOCATION_CODES );
		$seen    = array();
		$rows    = array();
		foreach ( $lines as $i => $line ) {
			$row = array(
				'line'   => $i + 2,
				'id'     => (int) $get( $line, 'id' ),
				'source' => (string) $get( $line, 'source' ),
				'target' => (string) $get( $line, 'target' ),
				'type'   => '' !== (string) $get( $line, 'type' ) ? (int) $get( $line, 'type' ) : 301,
				'match'  => 'regex' === strtolower( (string) $get( $line, 'match' ) ) ? 'regex' : 'exact',
				'status' => in_array( strtolower( (string) $get( $line, 'status' ) ), array( 'inactive', 'paused', 'off', '0' ), true ) ? 'inactive' : 'active',
				'extras' => array(),
				'hits'   => max( 0, (int) $get( $line, 'hits' ) ),
			);
			foreach ( array( 'group', 'starts_at', 'ends_at', 'note' ) as $k ) {
				$v = $get( $line, $k );
				if ( null !== $v ) {
					$row['extras'][ $k ] = $v;
				}
			}
			$row['action'] = 'invalid';
			$row['reason'] = self::invalid_reason( $row, $types, $manager );
			if ( '' === $row['reason'] ) {
				$key = $row['match'] . '|' . $manager->normalise_source( $row['source'], $row['match'] );
				if ( isset( $seen[ $key ] ) ) {
					$row['reason'] = __( 'Duplicate source in the file', 'digispot-ai' );
				} else {
					$seen[ $key ]  = true;
					$row['action'] = self::action_for( $row, $manager );
				}
			}
			$rows[] = $row;
		}
		return array( 'rows' => $rows );
	}

	private static function invalid_reason( array $row, array $types, Digispot_Redirects_Manager $manager ) {
		if ( '' === $row['source'] ) {
			return __( 'Missing source', 'digispot-ai' );
		}
		if ( ! in_array( $row['type'], $types, true ) ) {
			return __( 'Unknown redirect type', 'digispot-ai' );
		}
		$no_location = in_array( $row['type'], Digispot_Redirects_Manager::NO_LOCATION_CODES, true );
		if ( ! $no_location && '' === $row['target'] ) {
			return __( 'Missing target', 'digispot-ai' );
		}
		if ( 'regex' === $row['match'] && false === @preg_match( '#' . str_replace( '#', '\\#', $row['source'] ) . '#i', '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- validating a pattern.
			return __( 'Invalid pattern', 'digispot-ai' );
		}
		if ( isset( $row['extras']['starts_at'] ) || isset( $row['extras']['ends_at'] ) ) {
			$window = Digispot_Redirects_Manager::validate_window( $row['extras']['starts_at'] ?? '', $row['extras']['ends_at'] ?? '', false );
			if ( is_wp_error( $window ) ) {
				return 'invalid_date' === $window->get_error_code() ? __( 'Invalid date', 'digispot-ai' ) : __( 'End date is before the start date', 'digispot-ai' );
			}
		}
		if ( 'exact' === $row['match'] && ! $no_location ) {
			$existing = $row['id'] ? $row['id'] : $manager->id_for_source( $row['source'] );
			if ( $manager->loops( $manager->normalise_source( $row['source'] ), esc_url_raw( $row['target'] ), $existing ? $existing : null ) ) {
				return __( 'Redirect loop', 'digispot-ai' );
			}
		}
		return '';
	}

	/** created | updated | unchanged, with target_id set for updates. */
	private static function action_for( array &$row, Digispot_Redirects_Manager $manager ) {
		$current = $row['id'] ? $manager->get_row( $row['id'] ) : null;
		if ( ! $current ) {
			$id      = $manager->id_for_source( $row['source'], $row['match'] );
			$current = $id ? $manager->get_row( $id ) : null;
		}
		if ( ! $current ) {
			return 'created';
		}
		$row['target_id'] = (int) $current->id;
		$no_location      = in_array( $row['type'], Digispot_Redirects_Manager::NO_LOCATION_CODES, true );
		$same             = $manager->normalise_source( $row['source'], $row['match'] ) === (string) $current->old_url
			&& ( $no_location ? '' : esc_url_raw( $row['target'] ) ) === (string) $current->new_url
			&& $row['type'] === (int) $current->redirect_type
			&& $row['match'] === (string) $current->match_type
			&& $row['status'] === ( 'active' === $current->status ? 'active' : 'inactive' );
		if ( $same && Digispot_Redirects_Manager::schema_ready() ) {
			$ex = $row['extras'];
			if ( isset( $ex['group'] ) && Digispot_Redirects_Manager::clean_group( $ex['group'] ) !== (string) $current->group_name ) {
				$same = false;
			}
			if ( isset( $ex['note'] ) && sanitize_text_field( $ex['note'] ) !== (string) $current->note ) {
				$same = false;
			}
			foreach ( array( 'starts_at', 'ends_at' ) as $k ) {
				if ( isset( $ex[ $k ] ) && Digispot_Redirects_Manager::parse_date( $ex[ $k ] ) !== ( $current->$k ? (string) $current->$k : null ) ) {
					$same = false;
				}
			}
		}
		return $same ? 'unchanged' : 'updated';
	}

	/**
	 * Dry run (preview, nothing saved) or one chunk of the real import.
	 *
	 * @param string $csv       File text.
	 * @param bool   $dry_run   Preview only.
	 * @param int    $offset    First data row of this chunk (0-based).
	 * @param int    $limit     Rows in this chunk.
	 * @param string $import_id Change-history batch for the whole import (from the preview).
	 * @return array|WP_Error
	 */
	public static function import( $csv, $dry_run = true, $offset = 0, $limit = 200, $import_id = '' ) {
		$plan = self::plan( $csv );
		if ( isset( $plan['error'] ) ) {
			return $plan['error'];
		}
		$rows   = $plan['rows'];
		$counts = array( 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'invalid' => 0 );
		foreach ( $rows as $r ) {
			++$counts[ $r['action'] ];
		}
		if ( $dry_run ) {
			$invalid = array();
			foreach ( $rows as $r ) {
				if ( 'invalid' === $r['action'] && count( $invalid ) < self::PREVIEW ) {
					$invalid[] = array( 'line' => $r['line'], 'source' => $r['source'], 'reason' => $r['reason'] );
				}
			}
			return array(
				'dry_run'   => true,
				'total'     => count( $rows ),
				'counts'    => $counts,
				'invalid'   => $invalid,
				'import_id' => wp_generate_uuid4(),
			);
		}

		$import_id = preg_match( '/^[a-f0-9-]{36}$/', $import_id ) ? $import_id : wp_generate_uuid4();
		$limit     = max( 1, min( 500, (int) $limit ) );
		$chunk     = array_slice( $rows, max( 0, (int) $offset ), $limit );
		$done      = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => array() );
		Digispot_Fix_Log_Recorder::run(
			array(
				'source'   => 'import',
				'batch_id' => $import_id,
			),
			static function () use ( $chunk, &$done ) {
				foreach ( $chunk as $row ) {
					try {
						$result = self::apply_row( $row );
					} catch ( \Throwable $e ) {
						$result = new WP_Error( 'import_row', $e->getMessage() );
					}
					if ( is_wp_error( $result ) ) {
						$done['failed'][] = array( 'line' => $row['line'], 'source' => $row['source'], 'reason' => $result->get_error_message() );
					} else {
						++$done[ $result ];
					}
				}
			}
		);
		$next = (int) $offset + count( $chunk );
		return array(
			'dry_run'     => false,
			'import_id'   => $import_id,
			'total'       => count( $rows ),
			'processed'   => $next,
			'next_offset' => $next,
			'done'        => $next >= count( $rows ),
			'result'      => $done,
		);
	}

	/** @return string|WP_Error created | updated | skipped */
	private static function apply_row( array $row ) {
		if ( ! in_array( $row['action'], array( 'created', 'updated' ), true ) ) {
			return 'skipped';
		}
		global $wpdb;
		$manager = self::manager();
		$table   = $wpdb->prefix . 'digispot_redirects';
		if ( 'created' === $row['action'] ) {
			$created = $manager->create_redirect( $row['source'], $row['target'], $row['type'], $row['match'] );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$id    = (int) $created['id'];
			$extra = $manager->set_extras( $id, $row['extras'], false );
			if ( is_wp_error( $extra ) ) {
				return $extra;
			}
			$data = array();
			if ( 'inactive' === $row['status'] ) {
				$data['status'] = 'inactive';
			}
			if ( $row['hits'] > 0 ) {
				$data['hits'] = $row['hits'];
			}
			if ( $data ) {
				$wpdb->update( $table, $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			}
			Digispot_Fix_Log_Recorder::record( 'redirect', $id, '@redirect', 'add', null, array( 'source' => $row['source'], 'target' => $row['target'], 'type' => $row['type'] ) );
			return 'created';
		}
		$id     = (int) $row['target_id'];
		$before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$saved  = $manager->update_redirect( $id, $row['source'], $row['target'], $row['type'], $row['match'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$extra = $manager->set_extras( $id, $row['extras'], false );
		if ( is_wp_error( $extra ) ) {
			return $extra;
		}
		$wpdb->update( $table, array( 'status' => $row['status'] ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$after = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery
		Digispot_Fix_Log_Recorder::record( 'redirect', $id, '@redirect', 'update', $before, $after );
		return 'updated';
	}
}
