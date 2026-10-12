<?php
/**
 * Multilingual facade
 *
 * The only multilingual entry point the rest of the plugin calls. It picks
 * the active language provider (Polylang today) and answers "which language
 * is this page, what are its translations" for the head, sitemap, AI prompts
 * and audit checks. With no provider every method returns what a
 * single-language site would get, so callers need no branches of their own.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/multilingual
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Multilingual {

	/** Text meta: each language writes its own. Never copied into a translation. */
	const META_TRANSLATE = array(
		'_digispot_meta_title',
		'_digispot_meta_description',
		'_digispot_focus_keyword',
		'_digispot_secondary_keywords',
		'_digispot_og_title',
		'_digispot_og_description',
		'_digispot_twitter_title',
		'_digispot_twitter_description',
		'_digispot_social_unified',
		'_digispot_schema_markup',
		'_digispot_schema_fields',
	);

	/** Language-neutral settings: copied once when a translation is created, then independent. */
	const META_COPY_ONCE = array(
		'_digispot_meta_robots',
		'_digispot_og_image',
		'_digispot_twitter_image',
		'_digispot_social_cards_image',
		'_digispot_social_cards_source',
		'_digispot_schema_mode',
		'_digispot_local_location',
		'_digispot_gtin',
		'_digispot_mpn',
		'_digispot_brand',
	);

	/** Per-page facts that are wrong in another language (URLs, hashes, term ids). */
	const META_NEVER_COPY = array(
		'_digispot_canonical_url',
		'_digispot_content_hash',
		'_digispot_schema_error',
		'_digispot_backup_builder',
		'_digispot_primary_category',
		'_digispot_primary_product_cat',
	);

	/** @var Digispot_Language_Provider|null|false false = not resolved yet. */
	private static $provider = false;

	/** @var array<int, string> */
	private static $post_languages = array();

	/** @var array<int, array> */
	private static $translations = array();

	/**
	 * A supported language plugin is loaded (constants only, no queries).
	 * Decides whether the Multilingual module exists at all.
	 */
	public static function plugin_detected(): bool {
		return defined( 'POLYLANG_VERSION' ) || has_filter( 'digispot_language_provider' );
	}

	/** Register provider hooks once plugins and languages are loaded. Called by the module. */
	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'register_provider_hooks' ), 20 );
	}

	public static function register_provider_hooks(): void {
		$provider = self::provider();
		if ( $provider ) {
			$provider->register_hooks();
		}
	}

	/**
	 * Active provider, or null on a single-language site or with the module off.
	 * Not resolved before `init`, so an early call never caches "no provider".
	 */
	public static function provider(): ?Digispot_Language_Provider {
		if ( false !== self::$provider ) {
			return self::$provider;
		}
		if ( ! did_action( 'init' ) ) {
			return null;
		}
		$found = null;
		if ( self::plugin_detected() && ( ! function_exists( 'digispot_module_enabled' ) || digispot_module_enabled( 'multilingual' ) ) ) {
			foreach ( array( new Digispot_Provider_Polylang() ) as $candidate ) {
				if ( $candidate->available() ) {
					$found = $candidate;
					break;
				}
			}
			/**
			 * Swap or add a language provider (e.g. a TranslatePress adapter).
			 *
			 * @param Digispot_Language_Provider|null $found
			 */
			$filtered = apply_filters( 'digispot_language_provider', $found );
			$found    = $filtered instanceof Digispot_Language_Provider ? $filtered : null;
		}
		self::$provider = $found;
		return $found;
	}

	/** Forget every cached answer (tests, module toggles). */
	public static function reset(): void {
		self::$provider       = false;
		self::$post_languages = array();
		self::$translations   = array();
	}

	public static function is_active(): bool {
		return null !== self::provider();
	}

	/** @return array<string, array> slug => language; empty when inactive. */
	public static function languages(): array {
		$p = self::provider();
		return $p ? $p->languages() : array();
	}

	public static function post_language( int $post_id ): string {
		$p = self::provider();
		if ( ! $p || $post_id <= 0 ) {
			return '';
		}
		if ( ! isset( self::$post_languages[ $post_id ] ) ) {
			self::$post_languages[ $post_id ] = $p->post_language( $post_id );
		}
		return self::$post_languages[ $post_id ];
	}

	/** @return array<string, int> slug => post id, self included; empty when inactive or untranslated. */
	public static function translations( int $post_id ): array {
		$p = self::provider();
		if ( ! $p || $post_id <= 0 ) {
			return array();
		}
		if ( ! isset( self::$translations[ $post_id ] ) ) {
			self::$translations[ $post_id ] = $p->translations( $post_id );
		}
		return self::$translations[ $post_id ];
	}

	/** WordPress locale of a post's language, '' when unknown. */
	public static function post_locale( int $post_id ): string {
		$slug = self::post_language( $post_id );
		$all  = self::languages();
		return ( '' !== $slug && isset( $all[ $slug ] ) ) ? (string) $all[ $slug ]['locale'] : '';
	}

	/** Locale the post's text is written in: its language, else the site locale. */
	public static function content_locale( int $post_id ): string {
		$locale = self::post_locale( $post_id );
		return '' !== $locale ? $locale : (string) get_locale();
	}

	/**
	 * True when the post (or, with no post, the current request) is in a
	 * language other than the default.
	 */
	public static function is_secondary_language( int $post_id = 0 ): bool {
		$p = self::provider();
		if ( ! $p ) {
			return false;
		}
		$slug = $post_id > 0 ? self::post_language( $post_id ) : $p->current_language();
		return '' !== $slug && $slug !== $p->default_language();
	}

	public static function home_url(): string {
		$p = self::provider();
		return $p ? $p->home_url() : home_url( '/' );
	}

	public static function query_args( array $args ): array {
		$p = self::provider();
		return $p ? $p->query_args( $args ) : $args;
	}

	/** @return mixed */
	public static function run_in_all_languages( callable $fn ) {
		$p = self::provider();
		return $p ? $p->run_in_all_languages( $fn ) : $fn();
	}

	/**
	 * Name of the other-language translation whose address equals $url, or ''.
	 * Used to catch a canonical copied from another language's version.
	 */
	public static function translation_language_for_url( int $post_id, string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$own = self::post_language( $post_id );
		$all = self::languages();
		$key = self::normalize_url( $url );
		foreach ( self::translations( $post_id ) as $slug => $tr_id ) {
			if ( $slug === $own || (int) $tr_id === $post_id ) {
				continue;
			}
			$link = get_permalink( (int) $tr_id );
			if ( $link && self::normalize_url( $link ) === $key ) {
				return isset( $all[ $slug ] ) ? (string) $all[ $slug ]['name'] : (string) $slug;
			}
		}
		return '';
	}

	/** Locales of the post's published translations (for og:locale:alternate), own locale excluded. */
	public static function locale_alternates( int $post_id ): array {
		$own = self::post_locale( $post_id );
		$all = self::languages();
		$out = array();
		foreach ( self::translations( $post_id ) as $slug => $tr_id ) {
			if ( (int) $tr_id === $post_id || ! isset( $all[ $slug ] ) || 'publish' !== get_post_status( (int) $tr_id ) ) {
				continue;
			}
			$locale = (string) $all[ $slug ]['locale'];
			if ( '' !== $locale && $locale !== $own ) {
				$out[] = $locale;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Translation groups for a batch of posts.
	 *
	 * @param int[] $post_ids
	 * @return array<int, array<string, int>> post id => slug => translation id; groups of two or more only.
	 */
	public static function translation_map( array $post_ids ): array {
		$out = array();
		if ( ! self::is_active() ) {
			return $out;
		}
		foreach ( $post_ids as $id ) {
			$group = self::translations( (int) $id );
			if ( count( $group ) >= 2 ) {
				$out[ (int) $id ] = $group;
			}
		}
		return $out;
	}

	/**
	 * Prompt line that makes an AI answer come back in the page's language.
	 * '' for English pages on single-language sites (no change for them).
	 *
	 * @param int|string $post_id
	 */
	public static function language_instruction( $post_id ): string {
		$post_id = (int) $post_id;
		$locale  = self::post_locale( $post_id );
		$name    = '';
		if ( '' !== $locale ) {
			$slug = self::post_language( $post_id );
			$all  = self::languages();
			$name = isset( $all[ $slug ] ) ? (string) $all[ $slug ]['name'] : '';
		} else {
			$locale = (string) get_locale();
			if ( 0 === strpos( $locale, 'en' ) ) {
				return '';
			}
		}
		$label = '' !== $name ? $name . ' (' . $locale . ')' : 'the language with locale ' . $locale;
		return 'Output language: write every part of the result in ' . $label . ', the language of this page. Keep brand and product names unchanged. Never answer in any other language.';
	}

	/** Provider summary for the Modules screen. */
	public static function status(): array {
		$p = self::provider();
		return array(
			'provider'  => $p ? $p->id() : '',
			'label'     => $p ? $p->label() : '',
			'languages' => $p ? count( $p->languages() ) : 0,
		);
	}

	private static function normalize_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return untrailingslashit( strtolower( trim( $url ) ) );
		}
		$host = strtolower( (string) $parts['host'] );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path  = untrailingslashit( rawurldecode( $parts['path'] ?? '' ) );
		$query = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		return $host . $port . $path . $query;
	}
}
