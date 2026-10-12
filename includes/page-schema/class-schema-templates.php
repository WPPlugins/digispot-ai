<?php
/**
 * Schema templates: apply a schema type (plus default field values) to every
 * post matching a set of conditions, in priority order.
 *
 * Stored in the `digispot_schema_templates` option as an ordered list — a
 * site has a handful of rules, so an option beats a table or a CPT. Rules
 * saved by 1.0.0 (`{type, post_type, category}`) are read as the equivalent
 * "all of" condition list. A post's own schema type always wins over every
 * template; templates only choose for posts that don't declare one.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Schema_Templates {

	const OPTION = 'digispot_schema_templates';

	/** Condition kinds a template can test. */
	const KINDS = array( 'post_type', 'category', 'tag', 'post_ids', 'url', 'front_page' );

	/** Most templates a site can store. */
	const MAX_RULES = 50;

	/**
	 * Every rule, normalized, in priority order.
	 *
	 * @return array[]
	 */
	public static function all() {
		$rules = get_option( self::OPTION, array() );
		if ( ! is_array( $rules ) ) {
			return array();
		}
		$out = array();
		foreach ( array_values( $rules ) as $i => $rule ) {
			$rule = self::normalize( $rule, $i );
			if ( $rule ) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	/**
	 * One rule in the current shape, or null when it has no valid type.
	 *
	 * @param mixed $rule Raw rule (current or 1.0.0 shape).
	 * @param int   $i    Position, for a stable id on legacy rules.
	 * @return array|null
	 */
	public static function normalize( $rule, $i = 0 ) {
		if ( ! is_array( $rule ) || empty( $rule['type'] ) || ! Digispot_Schema_Types::is_known( (string) $rule['type'] ) ) {
			return null;
		}
		$type = (string) $rule['type'];

		$conditions = array();
		if ( isset( $rule['conditions'] ) && is_array( $rule['conditions'] ) ) {
			foreach ( $rule['conditions'] as $condition ) {
				$condition = self::clean_condition( $condition );
				if ( $condition ) {
					$conditions[] = $condition;
				}
			}
		} else {
			// 1.0.0 shape: post_type and/or category, both required to match.
			foreach ( array( 'post_type', 'category' ) as $kind ) {
				if ( ! empty( $rule[ $kind ] ) ) {
					$conditions[] = self::clean_condition( array( 'kind' => $kind, 'value' => $rule[ $kind ] ) );
				}
			}
			$conditions = array_values( array_filter( $conditions ) );
		}

		return array(
			'id'         => ! empty( $rule['id'] ) ? sanitize_key( $rule['id'] ) : 'rule-' . ( $i + 1 ),
			'name'       => isset( $rule['name'] ) ? sanitize_text_field( $rule['name'] ) : '',
			'type'       => $type,
			'match'      => ( isset( $rule['match'] ) && 'any' === $rule['match'] ) ? 'any' : 'all',
			'conditions' => $conditions,
			'fields'     => Digispot_Schema_Types::filter_fields( $type, isset( $rule['fields'] ) ? $rule['fields'] : array() ),
		);
	}

	/**
	 * @param mixed $condition {kind, value}
	 * @return array|null
	 */
	private static function clean_condition( $condition ) {
		if ( ! is_array( $condition ) || empty( $condition['kind'] ) || ! in_array( $condition['kind'], self::KINDS, true ) ) {
			return null;
		}
		$kind  = $condition['kind'];
		$value = isset( $condition['value'] ) ? $condition['value'] : '';
		switch ( $kind ) {
			case 'post_type':
				$value = sanitize_key( (string) $value );
				break;
			case 'category':
			case 'tag':
				$value = sanitize_title( (string) $value );
				break;
			case 'post_ids':
				$ids   = is_array( $value ) ? $value : preg_split( '/[\s,]+/', (string) $value );
				$value = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
				break;
			case 'url':
				// A path fragment, `*` as wildcard, e.g. /services/*.
				$value = trim( sanitize_text_field( (string) $value ) );
				break;
			case 'front_page':
				$value = true;
				break;
		}
		if ( '' === $value || array() === $value ) {
			return null;
		}
		return array( 'kind' => $kind, 'value' => $value );
	}

	/**
	 * Validate and store a full ordered rule list.
	 *
	 * @param array $rules Raw rules from REST.
	 * @return array[] The stored rules.
	 */
	public static function save( $rules ) {
		$clean = array();
		$ids   = array();
		foreach ( array_slice( array_values( (array) $rules ), 0, self::MAX_RULES ) as $i => $rule ) {
			$rule = self::normalize( $rule, $i );
			if ( ! $rule ) {
				continue;
			}
			// Ids stay unique so the UI can key rows and the debug route can name the winner.
			while ( in_array( $rule['id'], $ids, true ) ) {
				$rule['id'] .= '-' . ( $i + 1 );
			}
			$ids[]   = $rule['id'];
			$clean[] = $rule;
		}
		update_option( self::OPTION, $clean, false );
		return $clean;
	}

	/**
	 * Whether one rule applies to a post.
	 *
	 * @param array   $rule Normalized rule.
	 * @param WP_Post $post
	 * @return bool
	 */
	public static function matches( array $rule, $post ) {
		if ( empty( $rule['conditions'] ) ) {
			return true; // A rule without conditions applies to everything.
		}
		$any = 'any' === $rule['match'];
		foreach ( $rule['conditions'] as $condition ) {
			$hit = self::test( $condition, $post );
			if ( $any && $hit ) {
				return true;
			}
			if ( ! $any && ! $hit ) {
				return false;
			}
		}
		return ! $any;
	}

	private static function test( array $condition, $post ) {
		$value = $condition['value'];
		switch ( $condition['kind'] ) {
			case 'post_type':
				return $post->post_type === $value;
			case 'category':
				return has_term( $value, 'category', $post );
			case 'tag':
				return has_term( $value, 'post_tag', $post );
			case 'post_ids':
				return in_array( (int) $post->ID, (array) $value, true );
			case 'front_page':
				return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID;
			case 'url':
				$path = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );
				$re   = '#^' . str_replace( '\*', '.*', preg_quote( '/' . ltrim( $value, '/' ), '#' ) ) . '$#i';
				// Without a wildcard the value matches the path with or without a trailing slash.
				return (bool) preg_match( $re, $path ) || untrailingslashit( $path ) === untrailingslashit( '/' . ltrim( $value, '/' ) );
		}
		return false;
	}

	/**
	 * The first rule that applies to a post, or null.
	 *
	 * @param WP_Post $post
	 * @return array|null
	 */
	public static function match( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		foreach ( self::all() as $rule ) {
			if ( self::matches( $rule, $post ) ) {
				return $rule;
			}
		}
		return null;
	}

	/**
	 * How many published posts each rule would apply to (a rule only counts
	 * the posts no earlier rule claimed and that don't set their own type).
	 * Capped at 2,000 posts scanned so the count stays cheap on big sites.
	 *
	 * @param array[]|null $rules Rules to count (defaults to the stored ones).
	 * @return array{counts:array<string,int>, scanned:int, capped:bool}
	 */
	public static function match_counts( $rules = null ) {
		$rules  = null === $rules ? self::all() : $rules;
		$counts = array_fill_keys( wp_list_pluck( $rules, 'id' ), 0 );
		$types  = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$ids    = get_posts(
			array(
				'post_type'      => $types,
				'post_status'    => 'publish',
				'posts_per_page' => 2001,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		$capped = count( $ids ) > 2000;
		$ids    = array_slice( $ids, 0, 2000 );

		foreach ( $ids as $id ) {
			$fields = get_post_meta( $id, '_digispot_schema_fields', true );
			if ( is_array( $fields ) && ! empty( $fields['type'] ) ) {
				continue;
			}
			$post = get_post( $id );
			foreach ( $rules as $rule ) {
				if ( self::matches( $rule, $post ) ) {
					$counts[ $rule['id'] ]++;
					break;
				}
			}
		}

		return array( 'counts' => $counts, 'scanned' => count( $ids ), 'capped' => $capped );
	}
}
