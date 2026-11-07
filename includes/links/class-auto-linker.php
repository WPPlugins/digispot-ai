<?php
/**
 * Auto-link rules (module `auto_links`, default off).
 *
 * The owner defines "phrase → page" rules. When a single post or page is
 * shown, the first matching phrase in each paragraph becomes a link, in text
 * only (never inside links, headings, buttons, captions, code or scripts),
 * longest phrase first, at most MAX_PER_PAGE links per page, one per target
 * and one per paragraph. Nothing is written to the database: the link exists
 * only in the page as served. Auto links carry data-digispot-link="auto" so
 * the audit can tell them apart from links in the content.
 *
 * Table {prefix}digispot_link_rules, created through dbDelta behind a
 * version-gated ensure-schema (updates never fire the activation hook).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-link-text.php';

final class Digispot_Auto_Linker {

	/** Bump when the table definition changes. */
	const DB_VERSION = '1.0.0';
	const DB_OPTION  = 'digispot_link_rules_db';

	/** Changes on every rule write; part of the render cache key. */
	const VERSION_OPTION = 'digispot_link_rules_ver';

	/** Auto links per page, in total. */
	const MAX_PER_PAGE = 3;

	/** Rules kept (keeps the per-page scan bounded). */
	const MAX_RULES = 500;

	/** Marker attribute on every auto link. */
	const MARKER = 'data-digispot-link="auto"';

	/** @var bool Re-entrancy guard (content rendered inside content). */
	private static $running = false;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_link_rules';
	}

	/** Wire the render filter (module on only). */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_schema' ), 5 );
		// Late: after blocks, shortcodes and page builders produced the final HTML.
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 9999 );
	}

	/** Create or update the table when the stored version differs. */
	public static function ensure_schema() {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			phrase VARCHAR(191) NOT NULL,
			target_post_id BIGINT UNSIGNED NULL,
			target_url VARCHAR(500) NULL,
			match_case TINYINT(1) NOT NULL DEFAULT 0,
			max_per_page TINYINT UNSIGNED NOT NULL DEFAULT 1,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY phrase (phrase),
			KEY status (status)
		) {$charset};"
		);
		if ( self::table_ready( true ) ) {
			update_option( self::DB_OPTION, self::DB_VERSION, true ); // Read on every request: autoloaded.
		}
	}

	public static function table_ready( $recheck = false ) {
		static $ready = null;
		if ( null === $ready || $recheck ) {
			$ready = Digispot_Database_Helper::table_exists( self::table() );
		}
		return $ready;
	}

	/* ------------------------------------------------------------------ */
	/* Rules                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Every rule with its target title and URL (admin list).
	 *
	 * @return array[]
	 */
	public static function all_rules() {
		global $wpdb;
		if ( ! self::table_ready() ) {
			return array();
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY phrase ASC LIMIT ' . (int) self::MAX_RULES, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( array( __CLASS__, 'shape' ), (array) $rows );
	}

	/** REST shape of one row. */
	private static function shape( array $r ) {
		$pid = (int) ( $r['target_post_id'] ?? 0 );
		return array(
			'id'             => (int) $r['id'],
			'phrase'         => (string) $r['phrase'],
			'target_post_id' => $pid ?: null,
			'target_url'     => self::target_url( $r ),
			'target_title'   => $pid ? html_entity_decode( get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ) : '',
			'target_missing' => $pid && 'publish' !== get_post_status( $pid ),
			'match_case'     => (bool) (int) $r['match_case'],
			'max_per_page'   => (int) $r['max_per_page'],
			'status'         => (string) $r['status'],
			'created_at'     => (string) $r['created_at'],
		);
	}

	/** Link URL of a rule: the target post's permalink, else the stored URL. */
	private static function target_url( array $r ) {
		$pid = (int) ( $r['target_post_id'] ?? 0 );
		if ( $pid ) {
			return 'publish' === get_post_status( $pid ) ? (string) get_permalink( $pid ) : '';
		}
		return (string) ( $r['target_url'] ?? '' );
	}

	/**
	 * Create (id 0) or update a rule.
	 *
	 * @param array $in {phrase, target_post_id?, target_url?, match_case?, max_per_page?, status?}
	 * @param int   $id Rule id to update.
	 * @return array|WP_Error Saved rule.
	 */
	public static function save_rule( array $in, $id = 0 ) {
		global $wpdb;
		$id       = (int) $id;
		$existing = $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $id && ! $existing ) {
			return new WP_Error( 'not_found', __( 'That rule no longer exists.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		$in = array_merge( $existing ? $existing : array(), $in );

		$phrase = trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', wp_strip_all_tags( (string) ( $in['phrase'] ?? '' ) ) ) );
		if ( Digispot_Link_Text::length( $phrase ) < 2 || Digispot_Link_Text::length( $phrase ) > 191 ) {
			return new WP_Error( 'bad_phrase', __( 'Enter the words to link (2 to 191 characters).', 'digispot-ai' ), array( 'status' => 400 ) );
		}

		$pid = (int) ( $in['target_post_id'] ?? 0 );
		$url = '';
		if ( $pid ) {
			if ( 'publish' !== get_post_status( $pid ) ) {
				return new WP_Error( 'bad_target', __( 'Pick a published page to link to.', 'digispot-ai' ), array( 'status' => 400 ) );
			}
		} else {
			$url = esc_url_raw( trim( (string) ( $in['target_url'] ?? '' ) ), array( 'http', 'https' ) );
			if ( '' === $url || strlen( $url ) > 500 ) {
				return new WP_Error( 'bad_target', __( 'Pick a published page to link to.', 'digispot-ai' ), array( 'status' => 400 ) );
			}
		}

		$status = (string) ( $in['status'] ?? 'active' );
		$status = in_array( $status, array( 'active', 'paused' ), true ) ? $status : 'active';
		$data   = array(
			'phrase'         => $phrase,
			'target_post_id' => $pid ? $pid : null,
			'target_url'     => $pid ? null : $url,
			'match_case'     => ! empty( $in['match_case'] ) ? 1 : 0,
			// One link per target page (spec); the column is kept for later use.
			'max_per_page'   => 1,
			'status'         => $status,
		);

		$dupe = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE phrase = %s AND id <> %d', $phrase, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $dupe ) {
			return new WP_Error( 'duplicate_phrase', __( 'A rule for these words already exists.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		if ( ! $id && (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ) >= self::MAX_RULES ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return new WP_Error( 'too_many_rules', __( 'You have reached the rule limit. Delete a rule you no longer need first.', 'digispot-ai' ), array( 'status' => 409 ) );
		}

		$ok = $id
			? false !== $wpdb->update( self::table(), $data, array( 'id' => $id ) )
			: false !== $wpdb->insert( self::table(), $data );
		if ( ! $ok ) {
			return new WP_Error( 'save_failed', __( 'The rule could not be saved. Please try again.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		$id = $id ? $id : (int) $wpdb->insert_id;
		self::bump();
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return self::shape( (array) $row );
	}

	public static function delete_rule( $id ) {
		global $wpdb;
		$deleted = (int) $wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) );
		if ( $deleted ) {
			self::bump();
		}
		return $deleted > 0;
	}

	private static function bump() {
		update_option( self::VERSION_OPTION, (string) microtime( true ), false );
		wp_cache_delete( 'active_rules', 'digispot_autolinks' );
	}

	/**
	 * Active rules with a live target, longest phrase first.
	 *
	 * @return array[] {id, phrase, url, target_post_id, match_case, limit}
	 */
	public static function active_rules() {
		global $wpdb;
		$cached = wp_cache_get( 'active_rules', 'digispot_autolinks' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$rules = array();
		if ( self::table_ready() ) {
			$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE status = 'active' LIMIT " . (int) self::MAX_RULES, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $rows as $r ) {
				$url = self::target_url( $r );
				if ( '' === $url ) {
					continue;
				}
				$rules[] = array(
					'id'             => (int) $r['id'],
					'phrase'         => (string) $r['phrase'],
					'url'            => $url,
					'target_post_id' => (int) $r['target_post_id'],
					'match_case'     => (bool) (int) $r['match_case'],
					'limit'          => 1,
				);
			}
			usort(
				$rules,
				static function ( $a, $b ) {
					return Digispot_Link_Text::length( $b['phrase'] ) <=> Digispot_Link_Text::length( $a['phrase'] );
				}
			);
		}
		wp_cache_set( 'active_rules', $rules, 'digispot_autolinks', HOUR_IN_SECONDS );
		return $rules;
	}

	/* ------------------------------------------------------------------ */
	/* Render                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * the_content: add rule links on the main single post or page only.
	 *
	 * @param string $content Rendered content.
	 * @return string
	 */
	public static function filter_content( $content ) {
		if ( self::$running || ! is_string( $content ) || '' === $content ) {
			return $content;
		}
		if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! is_singular() || ! is_main_query() ) {
			return $content;
		}
		$post_id = (int) get_the_ID();
		if ( ! $post_id || get_queried_object_id() !== $post_id ) {
			return $content;
		}

		self::$running = true;
		try {
			$post  = get_post( $post_id );
			$key   = $post_id . ':' . md5( $content . '|' . ( $post ? $post->post_modified_gmt : '' ) . '|' . get_option( self::VERSION_OPTION, '' ) );
			$found = false;
			$html  = wp_cache_get( $key, 'digispot_autolinks', false, $found );
			if ( ! $found ) {
				$html = self::link_content( $content, $post_id )['html'];
				wp_cache_set( $key, $html, 'digispot_autolinks', HOUR_IN_SECONDS );
			}
			return $html;
		} catch ( \Throwable $e ) {
			return $content;
		} finally {
			self::$running = false;
		}
	}

	/**
	 * Apply the rules to HTML for a post.
	 *
	 * @param string     $html    Rendered content.
	 * @param int        $post_id Post the content belongs to.
	 * @param array|null $rules   Rules (default: active rules).
	 * @return array{html: string, added: int[]} Linked HTML and the rule ids used.
	 */
	public static function link_content( $html, $post_id, $rules = null ) {
		$rules = null === $rules ? self::active_rules() : $rules;
		if ( ! $rules || '' === trim( (string) $html ) ) {
			return array( 'html' => (string) $html, 'added' => array() );
		}

		$self    = self::url_key( (string) get_permalink( $post_id ) );
		$present = array();
		if ( preg_match_all( '/<a\b[^>]*\bhref=(["\'])(.*?)\1/i', (string) $html, $m ) ) {
			foreach ( $m[2] as $href ) {
				$present[ self::url_key( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) ) ] = true;
			}
		}

		$tokens = Digispot_Link_Text::tokens( (string) $html );
		// Lower-cased page text for a cheap substring test before any regex.
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $html, 'UTF-8' ) : strtolower( (string) $html );
		$paras  = array();
		$added  = array();
		$total  = 0;
		foreach ( $rules as $rule ) {
			if ( $total >= self::MAX_PER_PAGE ) {
				break;
			}
			$target = self::url_key( $rule['url'] );
			if ( (int) $rule['target_post_id'] === (int) $post_id || $target === $self || isset( $present[ $target ] ) ) {
				continue;
			}
			$variants = array_unique( array( $rule['phrase'], wptexturize( $rule['phrase'] ), esc_html( $rule['phrase'] ) ) );
			$patterns = array();
			foreach ( $variants as $variant ) {
				$first = strtok( function_exists( 'mb_strtolower' ) ? mb_strtolower( $variant, 'UTF-8' ) : strtolower( $variant ), " \t" );
				if ( false !== $first && false !== strpos( $lower, $first ) ) {
					$patterns[] = Digispot_Link_Text::phrase_regex( $variant, $rule['match_case'] );
				}
			}
			if ( ! $patterns ) {
				continue;
			}
			$used = 0;
			foreach ( $tokens as $i => $t ) {
				if ( $t['tag'] || $t['excluded'] || isset( $paras[ $t['para'] ] ) ) {
					continue;
				}
				foreach ( $patterns as $re ) {
					$hit = self::match_outside_entity( $re, $t['v'] );
					if ( ! $hit ) {
						continue;
					}
					$link              = '<a href="' . esc_url( $rule['url'] ) . '" ' . self::MARKER . '>' . $hit[0][0] . '</a>';
					$tokens[ $i ]['v'] = substr( $t['v'], 0, $hit[0][1] ) . $link . substr( $t['v'], $hit[0][1] + strlen( $hit[0][0] ) );
					$paras[ $t['para'] ] = true;
					$present[ $target ]  = true;
					$added[]             = (int) $rule['id'];
					++$used;
					++$total;
					break;
				}
				if ( $used >= $rule['limit'] || $total >= self::MAX_PER_PAGE ) {
					break;
				}
			}
		}
		if ( ! $added ) {
			return array( 'html' => (string) $html, 'added' => array() );
		}
		return array(
			'html'  => implode( '', array_column( $tokens, 'v' ) ),
			'added' => $added,
		);
	}

	/**
	 * First match of $re in raw HTML text that is not part of a character
	 * reference (the "nbsp" in "&nbsp;", the "copy" in "&copy;").
	 *
	 * @return array|null preg_match PREG_OFFSET_CAPTURE result.
	 */
	private static function match_outside_entity( $re, $text ) {
		$offset = 0;
		while ( preg_match( $re, $text, $hit, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $hit[0][1];
			$end   = $start + strlen( $hit[0][0] );
			if ( ! ( preg_match( '/&#?[a-z0-9]*$/i', substr( $text, 0, $start ) ) && ';' === substr( $text, $end, 1 ) ) ) {
				return $hit;
			}
			$offset = $end;
		}
		return null;
	}

	/** Comparable form of a URL: host + path, lower-case, no trailing slash. */
	private static function url_key( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$host = strtolower( preg_replace( '/^www\./i', '', (string) ( $parts['host'] ?? wp_parse_url( home_url(), PHP_URL_HOST ) ) ) );
		return $host . '/' . strtolower( trim( (string) ( $parts['path'] ?? '' ), '/' ) );
	}
}
