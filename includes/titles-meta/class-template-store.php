<?php
/**
 * Titles & meta settings per page type, in one autoloaded option
 * `digispot_titles_meta` = { separator, types: { <object id>: settings } }.
 *
 * Object ids: `pt_{post_type}` (single posts/pages/CPTs), `tax_{taxonomy}`,
 * `pta_{post_type}` (post type archives), `home` (the blog posts page),
 * `author`, `date`, `search`, `404`. Only saved types are applied; the rest
 * keep WordPress's and the per-page defaults, as in 1.0.0.
 *
 * One option (not one per type) so the head reads a single autoloaded row.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/defaults.php';

final class Digispot_Template_Store {

	const OPTION       = 'digispot_titles_meta';
	const DEFAULT_SEP  = '-';
	const SEPARATORS   = array( '-', '–', '—', '|', '·', '•', '»', '/', ':', '~' );
	const MAX_TEMPLATE = 300;

	private static function raw(): array {
		$v = get_option( self::OPTION, array() ); // Autoloaded: no query per call.
		return is_array( $v ) ? $v : array();
	}

	private static function write( array $data ): void {
		update_option( self::OPTION, $data, true );
	}

	public static function separator(): string {
		$sep = (string) ( self::raw()['separator'] ?? self::DEFAULT_SEP );
		return in_array( $sep, self::SEPARATORS, true ) ? $sep : self::DEFAULT_SEP;
	}

	public static function set_separator( string $sep ): bool {
		if ( ! in_array( $sep, self::SEPARATORS, true ) ) {
			return false;
		}
		$data              = self::raw();
		$data['separator'] = $sep;
		self::write( $data );
		return true;
	}

	/**
	 * Every configurable page type, built from what is registered now (new
	 * custom post types and taxonomies appear on their own).
	 *
	 * @return array<int, array{id:string, label:string, group:string}>
	 */
	public static function objects(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
			$out[] = array( 'id' => 'pt_' . $pt->name, 'label' => $pt->labels->name, 'group' => 'singular' );
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			$out[] = array( 'id' => 'tax_' . $tax->name, 'label' => $tax->labels->name, 'group' => 'taxonomy' );
		}
		foreach ( get_post_types( array( 'public' => true, 'has_archive' => true ), 'objects' ) as $pt ) {
			/* translators: %s: post type name, e.g. Products */
			$out[] = array( 'id' => 'pta_' . $pt->name, 'label' => sprintf( __( '%s archive', 'digispot-ai' ), $pt->labels->name ), 'group' => 'archive' );
		}
		$out[] = array( 'id' => 'home', 'label' => __( 'Blog home', 'digispot-ai' ), 'group' => 'archive' );
		$out[] = array( 'id' => 'author', 'label' => __( 'Author archives', 'digispot-ai' ), 'group' => 'archive' );
		$out[] = array( 'id' => 'date', 'label' => __( 'Date archives', 'digispot-ai' ), 'group' => 'archive' );
		$out[] = array( 'id' => 'search', 'label' => __( 'Search results', 'digispot-ai' ), 'group' => 'special' );
		$out[] = array( 'id' => '404', 'label' => __( 'Page not found (404)', 'digispot-ai' ), 'group' => 'special' );
		return $out;
	}

	public static function is_object( string $id ): bool {
		return in_array( $id, wp_list_pluck( self::objects(), 'id' ), true );
	}

	/**
	 * Saved settings for a type, or null when the type uses the defaults.
	 *
	 * @return array{title:string, description:string, noindex:bool, nofollow:bool}|null
	 */
	public static function get( string $object ) {
		$types = (array) ( self::raw()['types'] ?? array() );
		if ( ! isset( $types[ $object ] ) || ! is_array( $types[ $object ] ) ) {
			return null;
		}
		$t = $types[ $object ];
		return array(
			'title'       => (string) ( $t['title'] ?? '' ),
			'description' => (string) ( $t['description'] ?? '' ),
			'noindex'     => ! empty( $t['noindex'] ),
			'nofollow'    => ! empty( $t['nofollow'] ),
		);
	}

	/**
	 * Plain single-line text that keeps %variables%. (sanitize_text_field()
	 * strips %xx octets, which would turn %category% into "tegory%".)
	 */
	public static function clean_text( $value ): string {
		$value = wp_check_invalid_utf8( (string) $value );
		$value = wp_strip_all_tags( $value );
		return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $value ) );
	}

	/** Sanitize one template: plain text, single line, capped. */
	public static function clean_template( $value ): string {
		$value = self::clean_text( $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_TEMPLATE ) : substr( $value, 0, self::MAX_TEMPLATE );
	}

	/**
	 * Save a type's settings (partial keys keep their saved/recommended value).
	 *
	 * @return array|false Saved settings, or false for an unknown type.
	 */
	public static function set( string $object, array $settings ) {
		if ( ! self::is_object( $object ) ) {
			return false;
		}
		$current = self::get( $object ) ?? digispot_titles_meta_recommended( $object );
		$next    = array(
			'title'       => array_key_exists( 'title', $settings ) ? self::clean_template( $settings['title'] ) : $current['title'],
			'description' => array_key_exists( 'description', $settings ) ? self::clean_template( $settings['description'] ) : $current['description'],
			'noindex'     => array_key_exists( 'noindex', $settings ) ? (bool) $settings['noindex'] : $current['noindex'],
			'nofollow'    => array_key_exists( 'nofollow', $settings ) ? (bool) $settings['nofollow'] : $current['nofollow'],
		);
		$data                     = self::raw();
		$data['types']            = (array) ( $data['types'] ?? array() );
		$data['types'][ $object ] = $next;
		self::write( $data );
		return $next;
	}

	/** Back to defaults (nothing applied for this type). */
	public static function reset( string $object ): void {
		$data = self::raw();
		unset( $data['types'][ $object ] );
		self::write( $data );
	}

	/**
	 * The object id for a head context type (+ its post type / taxonomy).
	 */
	public static function object_for( string $type, string $subtype = '' ): string {
		switch ( $type ) {
			case 'singular':
				return 'pt_' . $subtype;
			case 'term':
				return 'tax_' . $subtype;
			case 'post_type_archive':
				return 'pta_' . $subtype;
			case 'front_posts':
				return 'home';
			case 'author':
			case 'date':
			case 'search':
				return $type;
			case '404':
				return '404';
		}
		return '';
	}
}
