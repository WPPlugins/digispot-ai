<?php
/**
 * Translations for the Vite-built admin app and editor bundles.
 *
 * Language packs hold one JSON file per built JS file. Each bundle below is an
 * entry that also loads shared, content-hashed chunks (admin/assets/*-<hash>.js),
 * and WordPress only looks up the entry's own file. load() adds the chunk files
 * listed for that entry in admin/i18n-chunks.json (written by the build), so a
 * string that moved into a shared chunk is still translated.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Script_Translations {

	const DOMAIN = 'digispot-ai';

	/** Script handle => entry file, relative to the plugin root. */
	const HANDLES = array(
		'digispot-ai-app'            => 'admin/js/digispot-ai-app.js',
		'digispot-gutenberg-editor'  => 'admin/js/digispot-ai-gutenberg-editor.js',
		'digispot-ai-classic-editor' => 'admin/js/digispot-ai-classic-editor.js',
		'digispot-ai-builder-panel'  => 'admin/js/digispot-ai-builder-panel.js',
	);

	/** @var array<string, string|null> Merged JSON per handle + locale. */
	private static $cache = array();

	/** @var array<string, string[]>|null Entry => chunk files, from the build. */
	private static $chunk_map = null;

	public static function boot(): void {
		add_filter( 'pre_load_script_translations', array( __CLASS__, 'load' ), 10, 4 );
	}

	/**
	 * Mark a registered handle as translatable. The handle must be registered
	 * first and depend on wp-i18n.
	 */
	public static function set( string $handle ): void {
		wp_set_script_translations( $handle, self::DOMAIN, DIGISPOT_AI_PLUGIN_DIR . 'languages' );
	}

	/**
	 * pre_load_script_translations: entry JSON plus its chunks' JSON, merged.
	 *
	 * @param string|false|null $translations Earlier filter result.
	 * @param string|false      $file         File core would read (unused).
	 * @param string            $handle       Script handle.
	 * @param string            $domain       Text domain.
	 * @return string|false|null JSON; false for en_US; null (core keeps looking)
	 *                           when nothing was found; $translations when not ours.
	 */
	public static function load( $translations, $file, $handle, $domain ) {
		if ( null !== $translations || self::DOMAIN !== $domain || ! isset( self::HANDLES[ $handle ] ) ) {
			return $translations;
		}

		try {
			$locale = determine_locale();
			if ( 'en_US' === $locale ) {
				return false; // Source strings are English: nothing to load, skip core's lookups too.
			}

			$key = $handle . '|' . $locale;
			if ( array_key_exists( $key, self::$cache ) ) {
				return self::$cache[ $key ];
			}

			$entry  = self::HANDLES[ $handle ];
			$merged = null;
			foreach ( array_merge( array( $entry ), self::chunks_for( $entry ) ) as $rel ) {
				$data = self::read_pack( $locale, $rel, $handle );
				if ( null === $data ) {
					continue;
				}
				if ( null === $merged ) {
					$merged = $data;
				} else {
					// += keeps the entry's "" header and any msgid it already has.
					$merged['locale_data']['messages'] += $data['locale_data']['messages'];
				}
			}

			$json = null === $merged ? null : wp_json_encode( $merged );
			self::$cache[ $key ] = ( false === $json ) ? null : $json;
			return self::$cache[ $key ];
		} catch ( \Throwable $e ) {
			return null; // English is always a safe fallback.
		}
	}

	/**
	 * The decoded JSON for one built file, or null when absent or unusable.
	 * Same file name and search order as core: the plugin's languages/ folder,
	 * then the language-pack folder. Each path goes through core's
	 * load_script_translation_file filter and the contents through
	 * load_script_translations, so translation plugins can redirect or edit
	 * chunk files exactly as they do entry files.
	 *
	 * @return array|null
	 */
	private static function read_pack( string $locale, string $rel, string $handle ) {
		$name = self::DOMAIN . '-' . $locale . '-' . md5( $rel ) . '.json';
		foreach ( array( DIGISPOT_AI_PLUGIN_DIR . 'languages/' . $name, WP_LANG_DIR . '/plugins/' . $name ) as $candidate ) {
			/** This filter is documented in wp-includes/l10n.php */
			$path = apply_filters( 'load_script_translation_file', $candidate, $handle, self::DOMAIN );
			if ( ! is_string( $path ) || ! is_readable( $path ) ) {
				continue;
			}
			/** This filter is documented in wp-includes/l10n.php */
			$json = apply_filters( 'load_script_translations', (string) file_get_contents( $path ), $path, $handle, self::DOMAIN ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local language file, same as core.
			$data = is_string( $json ) ? json_decode( $json, true ) : null;
			if ( is_array( $data ) && isset( $data['locale_data']['messages'] ) && is_array( $data['locale_data']['messages'] ) ) {
				return $data;
			}
			return null; // Corrupt file: skip it rather than fall through to an older copy.
		}
		return null;
	}

	/** @return string[] Chunk files the entry loads, [] when the map is missing or invalid. */
	private static function chunks_for( string $entry ): array {
		if ( null === self::$chunk_map ) {
			$map  = array();
			$path = DIGISPOT_AI_PLUGIN_DIR . 'admin/i18n-chunks.json';
			if ( is_readable( $path ) ) {
				$decoded = wp_json_file_decode( $path, array( 'associative' => true ) );
				if ( is_array( $decoded ) ) {
					$map = $decoded;
				}
			}
			self::$chunk_map = $map;
		}
		$chunks = self::$chunk_map[ $entry ] ?? array();
		return is_array( $chunks ) ? array_values( array_filter( $chunks, 'is_string' ) ) : array();
	}
}
