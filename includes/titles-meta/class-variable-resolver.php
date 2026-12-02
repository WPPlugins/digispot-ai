<?php
/**
 * Resolves %variables% in title and description templates.
 *
 * Context keys (all optional): type (head context type), post (WP_Post),
 * term (WP_Term), user (WP_User), post_type (string), paged (int),
 * pages (int), search (string), date (string, a date archive's label),
 * image_name / image_title (string, image alt/title templates only).
 *
 * Templates: unknown %word% tokens are removed. Per-page values (what an
 * editor typed for one page) only get known variables replaced, so a title
 * such as "50%off%" is never eaten. Afterwards repeated separators and
 * spaces collapse and a leading/trailing separator is dropped.
 *
 * Runs on every front-end page view: no remote calls, one query at most per
 * variable, and only for the variables the template uses.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Variable_Resolver {

	const TOKEN = '/%([a-z_]+)(?:\(([A-Za-z0-9_\-]{1,64})\))?%/';

	/**
	 * @param string $template Template or per-page value.
	 * @param array  $ctx      Context (see class doc).
	 * @param bool   $strict   Remove unknown tokens (templates) or keep them (per-page values).
	 */
	public static function resolve( string $template, array $ctx, bool $strict = true ): string {
		if ( false === strpos( $template, '%' ) ) {
			return $template;
		}
		$known = digispot_titles_meta_variables();
		$out   = preg_replace_callback(
			self::TOKEN,
			static function ( $m ) use ( $ctx, $known, $strict ) {
				$name = $m[1];
				$arg  = $m[2] ?? '';
				$key  = '' !== $arg ? $name . '(key)' : $name;
				if ( ! isset( $known[ $key ] ) ) {
					return $strict ? '' : $m[0];
				}
				return self::value( $name, $arg, $ctx );
			},
			$template
		);
		return self::tidy( (string) $out );
	}

	/** Collapse doubled separators and spaces; trim stray separators. */
	public static function tidy( string $text ): string {
		$sep  = preg_quote( Digispot_Template_Store::separator(), '/' );
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		$text = (string) preg_replace( '/(?:\s*' . $sep . '\s*){2,}/u', ' ' . Digispot_Template_Store::separator() . ' ', $text );
		$text = (string) preg_replace( '/^\s*' . $sep . '\s*|\s*' . $sep . '\s*$/u', '', $text );
		return trim( $text );
	}

	private static function plain( string $text, int $words = 0 ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $text ) ) ) );
		return $words > 0 && '' !== $text ? (string) wp_trim_words( $text, $words, '...' ) : $text;
	}

	private static function value( string $name, string $arg, array $ctx ): string {
		$post = ( $ctx['post'] ?? null ) instanceof WP_Post ? $ctx['post'] : null;
		$term = ( $ctx['term'] ?? null ) instanceof WP_Term ? $ctx['term'] : null;
		$user = ( $ctx['user'] ?? null ) instanceof WP_User ? $ctx['user'] : null;
		$pt   = (string) ( $ctx['post_type'] ?? ( $post ? $post->post_type : '' ) );

		switch ( $name ) {
			case 'sitename':
				return (string) get_bloginfo( 'name' );
			case 'sitedesc':
				return (string) get_bloginfo( 'description' );
			case 'sep':
				return Digispot_Template_Store::separator();
			case 'title':
				if ( $post ) {
					return self::plain( get_the_title( $post ) );
				}
				if ( $term ) {
					return $term->name;
				}
				if ( $user ) {
					return $user->display_name;
				}
				if ( ! empty( $ctx['search'] ) ) {
					return (string) $ctx['search'];
				}
				if ( ! empty( $ctx['date'] ) ) {
					return (string) $ctx['date'];
				}
				$object = $pt ? get_post_type_object( $pt ) : null;
				return $object ? (string) $object->labels->name : '';
			case 'page':
				$paged = (int) ( $ctx['paged'] ?? 1 );
				$pages = (int) ( $ctx['pages'] ?? 0 );
				if ( $paged < 2 ) {
					return '';
				}
				return Digispot_Template_Store::separator() . ' ' . ( $pages > 1
					/* translators: 1: current page number, 2: number of pages */
					? sprintf( __( 'Page %1$d of %2$d', 'digispot-ai' ), $paged, $pages )
					/* translators: %d: current page number */
					: sprintf( __( 'Page %d', 'digispot-ai' ), $paged ) );
			case 'pagenumber':
				return (string) max( 1, (int) ( $ctx['paged'] ?? 1 ) );
			case 'pagetotal':
				return (string) max( 1, (int) ( $ctx['pages'] ?? 1 ) );
			case 'excerpt':
				// Body text of a password-protected post never reaches the head.
				if ( ! $post || '' !== (string) $post->post_password ) {
					return '';
				}
				return '' !== trim( $post->post_excerpt ) ? self::plain( $post->post_excerpt ) : self::plain( $post->post_content, 30 );
			case 'excerpt_only':
				return $post && '' === (string) $post->post_password ? self::plain( $post->post_excerpt ) : '';
			case 'post_content':
				return $post && '' === (string) $post->post_password ? self::plain( $post->post_content, 30 ) : '';
			case 'category':
				$main = $post && class_exists( 'Digispot_Primary_Term' ) ? Digispot_Primary_Term::main_term( (int) $post->ID, 'category' ) : null;
				return $main ? $main->name : ( $term ? $term->name : '' );
			case 'tag':
				$tags = $post ? get_the_tags( $post->ID ) : false;
				return is_array( $tags ) && $tags ? $tags[0]->name : ( $term ? $term->name : '' );
			case 'focuskw':
				return $post ? (string) get_post_meta( $post->ID, '_digispot_focus_keyword', true ) : '';
			case 'parent_title':
				return $post && $post->post_parent ? self::plain( get_the_title( $post->post_parent ) ) : '';
			case 'date':
				if ( $post ) {
					return (string) get_the_date( '', $post );
				}
				return (string) ( $ctx['date'] ?? '' );
			case 'modified':
				return $post ? (string) get_the_modified_date( '', $post ) : '';
			case 'id':
				return $post ? (string) $post->ID : '';
			case 'author':
				if ( $user ) {
					return $user->display_name;
				}
				return $post ? (string) get_the_author_meta( 'display_name', (int) $post->post_author ) : '';
			case 'author_description':
				return $user ? self::plain( (string) get_the_author_meta( 'description', $user->ID ), 30 ) : '';
			case 'term_title':
				return $term ? $term->name : '';
			case 'term_description':
				return $term ? self::plain( term_description( $term ), 30 ) : '';
			case 'pt_single':
			case 'pt_plural':
				$object = $pt ? get_post_type_object( $pt ) : null;
				if ( ! $object ) {
					return '';
				}
				return 'pt_single' === $name ? (string) $object->labels->singular_name : (string) $object->labels->name;
			case 'searchphrase':
				return (string) ( $ctx['search'] ?? '' );
			case 'currentyear':
				return wp_date( 'Y' );
			case 'currentmonth':
				return wp_date( 'F' );
			case 'currenttime':
				return wp_date( (string) get_option( 'date_format' ) );
			case 'image_name':
			case 'image_title':
				// Set by Digispot_Image_SEO for the image being filled.
				return (string) ( $ctx[ $name ] ?? '' );
			case 'customfield':
				if ( ! $post || '' === $arg || is_protected_meta( $arg, 'post' ) ) {
					return '';
				}
				$value = get_post_meta( $post->ID, $arg, true );
				return is_scalar( $value ) ? self::plain( (string) $value ) : '';
		}
		return '';
	}
}
