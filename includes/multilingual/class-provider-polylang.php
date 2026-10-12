<?php
/**
 * Polylang language provider
 *
 * Reads languages and translation groups through Polylang's public pll_*
 * API, and filters which of our post meta Polylang copies into a new
 * translation: language-neutral settings (robots, images, product ids) are
 * copied once; text (titles, descriptions, keywords, schema) and the
 * canonical never are, so a translation falls back to its own title and
 * address instead of shipping the original language's.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/multilingual
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Provider_Polylang implements Digispot_Language_Provider {

	/** Oldest Polylang with the pll_* functions and PLL_Language fields used here. */
	const MIN_VERSION = '3.0';

	/** @var array|null */
	private $languages = null;

	public function id(): string {
		return 'polylang';
	}

	public function label(): string {
		return 'Polylang';
	}

	public function available(): bool {
		return defined( 'POLYLANG_VERSION' )
			&& version_compare( POLYLANG_VERSION, self::MIN_VERSION, '>=' )
			&& function_exists( 'pll_languages_list' )
			&& function_exists( 'pll_get_post_translations' )
			&& function_exists( 'pll_default_language' )
			&& array() !== $this->languages();
	}

	public function languages(): array {
		if ( null !== $this->languages ) {
			return $this->languages;
		}
		$this->languages = array();
		if ( ! function_exists( 'pll_languages_list' ) ) {
			return $this->languages;
		}
		$default = function_exists( 'pll_default_language' ) ? (string) pll_default_language() : '';
		foreach ( (array) pll_languages_list( array( 'fields' => '' ) ) as $lang ) {
			if ( ! is_object( $lang ) || empty( $lang->slug ) ) {
				continue;
			}
			if ( isset( $lang->active ) && ! $lang->active ) {
				continue;
			}
			$locale = (string) ( $lang->locale ?? '' );
			$this->languages[ (string) $lang->slug ] = array(
				'slug'       => (string) $lang->slug,
				'locale'     => $locale,
				'hreflang'   => ! empty( $lang->w3c ) ? (string) $lang->w3c : str_replace( '_', '-', $locale ),
				'name'       => (string) ( $lang->name ?? $lang->slug ),
				'is_default' => (string) $lang->slug === $default,
			);
		}
		return $this->languages;
	}

	public function default_language(): string {
		return function_exists( 'pll_default_language' ) ? (string) pll_default_language() : '';
	}

	public function current_language(): string {
		return function_exists( 'pll_current_language' ) ? (string) pll_current_language() : '';
	}

	public function post_language( int $post_id ): string {
		return ( $post_id > 0 && function_exists( 'pll_get_post_language' ) ) ? (string) pll_get_post_language( $post_id ) : '';
	}

	public function translations( int $post_id ): array {
		if ( $post_id <= 0 || ! function_exists( 'pll_get_post_translations' ) ) {
			return array();
		}
		return array_map( 'intval', (array) pll_get_post_translations( $post_id ) );
	}

	public function home_url(): string {
		return function_exists( 'pll_home_url' ) ? (string) pll_home_url() : home_url( '/' );
	}

	public function query_args( array $args ): array {
		// An empty `lang` query var tells Polylang not to filter by language.
		$args['lang'] = '';
		return $args;
	}

	public function run_in_all_languages( callable $fn ) {
		return $fn();
	}

	public function register_hooks(): void {
		add_filter( 'pll_copy_post_metas', array( $this, 'copy_metas' ), 20, 2 );
		add_filter( 'pll_post_metas_to_export', array( $this, 'export_metas' ) );
	}

	/**
	 * Keys Polylang copies (on a new translation) or syncs (on every save).
	 *
	 * @param array $keys Meta keys Polylang intends to copy.
	 * @param bool  $sync True on a sync of an existing translation, false on creation.
	 * @return array
	 */
	public function copy_metas( $keys, $sync = false ): array {
		$keys = array_diff( (array) $keys, Digispot_Multilingual::META_NEVER_COPY, Digispot_Multilingual::META_TRANSLATE );
		if ( ! $sync ) {
			$keys = array_merge( $keys, Digispot_Multilingual::META_COPY_ONCE );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Text meta offered for translation export (Polylang Pro XLIFF).
	 *
	 * @param array $metas meta key => 1.
	 * @return array
	 */
	public function export_metas( $metas ): array {
		return array_merge( (array) $metas, array_fill_keys( Digispot_Multilingual::META_TRANSLATE, 1 ) );
	}
}
