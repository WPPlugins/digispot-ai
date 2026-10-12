<?php
/**
 * Language provider contract
 *
 * One implementation per language plugin (Polylang today; WPML, TranslatePress
 * and Weglot later). Nothing outside includes/multilingual/ talks to a
 * provider directly: callers go through Digispot_Multilingual.
 *
 * Languages are identified by the plugin's slug (e.g. `en`, `hi`).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/multilingual
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Digispot_Language_Provider {

	/** Machine id, e.g. `polylang`. */
	public function id(): string;

	/** Product name shown to admins. */
	public function label(): string;

	/** True when the plugin is loaded, supported and has at least one language. */
	public function available(): bool;

	/**
	 * Active languages.
	 *
	 * @return array<string, array{slug:string, locale:string, hreflang:string, name:string, is_default:bool}>
	 */
	public function languages(): array;

	/** Default language slug. */
	public function default_language(): string;

	/** Language of the current request, '' when unknown. */
	public function current_language(): string;

	/** Language slug of a post, '' when it has none. */
	public function post_language( int $post_id ): string;

	/**
	 * Translation group of a post, the post itself included.
	 *
	 * @return array<string, int> slug => post id; empty when the post has no language.
	 */
	public function translations( int $post_id ): array;

	/** Home URL of the current language. */
	public function home_url(): string;

	/** Make get_posts()/get_terms() args return every language. */
	public function query_args( array $args ): array;

	/**
	 * Run a callback with the plugin's language filter lifted.
	 *
	 * @return mixed The callback's return value.
	 */
	public function run_in_all_languages( callable $fn );

	/** Hooks that keep our post meta correct when translations are created. */
	public function register_hooks(): void;
}
