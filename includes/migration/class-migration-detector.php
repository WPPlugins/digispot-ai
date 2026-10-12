<?php
/**
 * Finds SEO data left by other plugins, by stored data rather than by the
 * plugin being active: a deactivated All in One SEO still shows its pages.
 *
 * sources() is cached for five minutes (transient) and invalidated when any
 * plugin is (de)activated and after every import batch. Progress is never
 * cached; it is read fresh from Digispot_Migration_Progress.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/abstract-importer.php';
require_once __DIR__ . '/class-migration-progress.php';

final class Digispot_Migration_Detector {

	const TRANSIENT = 'digispot_migration_sources';
	const TTL       = 300;

	/** id => [ class, file ] in display order. */
	const IMPORTERS = array(
		'yoast'       => array( 'Digispot_Yoast_Importer', 'class-yoast-importer.php' ),
		'rankmath'    => array( 'Digispot_RankMath_Importer', 'class-rankmath-importer.php' ),
		'aioseo'      => array( 'Digispot_AIOSEO_Importer', 'class-aioseo-importer.php' ),
		'seopress'    => array( 'Digispot_SEOPress_Importer', 'class-seopress-importer.php' ),
		'redirection' => array( 'Digispot_Redirection_Importer', 'class-redirection-importer.php' ),
	);

	/**
	 * @return array<string, string> id => importer class name.
	 */
	public static function importers(): array {
		$out = array();
		foreach ( self::IMPORTERS as $id => $def ) {
			$file = __DIR__ . '/' . $def[1];
			if ( file_exists( $file ) ) {
				require_once $file;
			}
			if ( class_exists( $def[0] ) ) {
				$out[ $id ] = $def[0];
			}
		}

		/**
		 * Filters the importers offered on the Migration screen. Each class
		 * must extend Digispot_Importer_Base.
		 *
		 * @param array<string, string> $importers id => class name.
		 */
		$filtered = apply_filters( 'digispot_migration_importers', $out );
		if ( ! is_array( $filtered ) ) {
			return $out;
		}
		$valid = array();
		foreach ( $filtered as $id => $class ) {
			if ( is_string( $id ) && preg_match( '/^[a-z0-9_-]+$/', $id ) && is_string( $class ) && is_subclass_of( $class, 'Digispot_Importer_Base' ) ) {
				$valid[ $id ] = $class;
			}
		}
		return $valid;
	}

	public static function importer( string $id ): ?Digispot_Importer_Base {
		$all = self::importers();
		return isset( $all[ $id ] ) ? new $all[ $id ]() : null;
	}

	/**
	 * Every source with detection counts, sorted: active with data, then
	 * with data, then the rest (SEO plugins before redirects-only ones).
	 *
	 * @return array<int, array>
	 */
	public static function sources( bool $fresh = false ): array {
		$rows = $fresh ? false : get_transient( self::TRANSIENT );
		if ( ! is_array( $rows ) ) {
			$rows = array();
			foreach ( self::importers() as $id => $class ) {
				$rows[] = self::detect( new $class() );
			}
			usort(
				$rows,
				static function ( $a, $b ) {
					// Active with data, then data, then the rest; within a
					// rank, full SEO plugins before redirects-only ones.
					$rank = static function ( $r ) {
						$base = ( $r['active'] && $r['has_data'] ) ? 0 : ( $r['has_data'] ? 2 : 4 );
						return $base + ( in_array( 'postmeta', $r['supports'], true ) ? 0 : 1 );
					};
					return $rank( $a ) <=> $rank( $b );
				}
			);
			set_transient( self::TRANSIENT, $rows, self::TTL );
		}

		foreach ( $rows as &$row ) {
			$row = self::with_progress( $row );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * One source row, uncached (no progress).
	 */
	public static function detect( Digispot_Importer_Base $importer ): array {
		$supports  = $importer->supports();
		$posts     = in_array( 'postmeta', $supports, true ) ? $importer->count_posts() : 0;
		$redirects = in_array( 'redirects', $supports, true ) ? $importer->count_redirects() : array(
			'importable' => 0,
			'total'      => 0,
		);
		$settings  = in_array( 'settings', $supports, true ) && $importer->has_settings();
		$note      = $importer->source_note();
		$has_data  = $posts > 0 || (int) $redirects['total'] > 0 || $settings;

		return array(
			'id'          => $importer->id(),
			'label'       => $importer->label(),
			'active'      => $importer->is_active(),
			'has_data'    => $has_data,
			'supports'    => array_values( $supports ),
			'counts'      => array(
				'posts'           => $posts,
				'redirects'       => (int) $redirects['importable'],
				'redirects_total' => (int) $redirects['total'],
				'settings'        => $settings,
			),
			'source_note' => '' !== $note ? $note : null,
		);
	}

	/**
	 * Attach the run record (never cached) and whether the source's data
	 * changed since the last finished import.
	 *
	 * fingerprint() runs one aggregate query (SUM(CRC32(meta_value)) or
	 * similar) over the source's data — worth paying only to answer
	 * "changed since import", which only means anything once an import has
	 * actually finished. So it's computed here, not in detect(), and only
	 * when progress is 'done' with a saved fingerprint to compare against
	 * (skipped on every cache miss / batch / source_row() call otherwise).
	 */
	private static function with_progress( array $row ): array {
		$progress    = Digispot_Migration_Progress::get( $row['id'] );
		$status_done = is_array( $progress ) && 'done' === ( $progress['status'] ?? '' );
		$saved       = $status_done ? (string) ( $progress['fingerprint'] ?? '' ) : '';

		$current = '';
		if ( $status_done && '' !== $saved && ! empty( $row['has_data'] ) ) {
			$importer = self::importer( $row['id'] );
			$current  = $importer ? $importer->fingerprint() : '';
		}

		$row['changed_since_import'] = $status_done && '' !== $saved && '' !== $current && $saved !== $current;
		if ( is_array( $progress ) ) {
			unset( $progress['fingerprint'] );
		}
		$row['progress'] = Digispot_Migration_Progress::for_response( $progress );
		return $row;
	}

	/** Row for one source with fresh counts and progress. */
	public static function source_row( string $id ): ?array {
		$importer = self::importer( $id );
		if ( ! $importer ) {
			return null;
		}
		return self::with_progress( self::detect( $importer ) );
	}

	/**
	 * Source id of the plugin currently printing the SEO tags, when we can
	 * import from it (null otherwise, e.g. a plugin without an importer).
	 */
	public static function head_owner_source(): ?string {
		$owner = self::head_owner();
		if ( null === $owner ) {
			return null;
		}
		foreach ( self::importers() as $id => $class ) {
			if ( ( new $class() )->label() === $owner ) {
				return $id;
			}
		}
		return null;
	}

	public static function invalidate(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Name of the other SEO plugin that currently prints the SEO head tags
	 * (Digispot stands down while one is active), or null.
	 */
	public static function head_owner(): ?string {
		$owner = digispot_other_seo_plugin_active();
		return is_string( $owner ) && '' !== $owner ? $owner : null;
	}

	/**
	 * Coexistence snapshot for anywhere Digispot needs to say "another SEO
	 * plugin is in charge" and what to do about it: the admin notice
	 * (Digispot_Migration_Notice) and the Gutenberg editor's sidebar hint
	 * (window.digispotEditorCoexist).
	 *
	 * @return array{owner:string, source:?string, imported:bool, finished_at:int, key:string}|null
	 */
	public static function coexist_state(): ?array {
		if ( ! function_exists( 'digispot_other_seo_plugin_active' ) ) {
			return null;
		}
		$owner = digispot_other_seo_plugin_active();
		if ( ! is_string( $owner ) || '' === $owner ) {
			return null;
		}
		$source   = self::head_owner_source();
		$progress = $source ? Digispot_Migration_Progress::get( $source ) : null;
		$imported = is_array( $progress ) && 'done' === ( $progress['status'] ?? '' );
		return array(
			'owner'       => $owner,
			'source'      => $source,
			'imported'    => $imported,
			'finished_at' => $imported ? (int) ( $progress['finished_at'] ?? 0 ) : 0,
			'key'         => $owner . ':' . ( $imported ? 'imported' : 'not-imported' ),
		);
	}
}
