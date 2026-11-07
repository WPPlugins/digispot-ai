<?php
/**
 * Live-page inspection and before/after re-audits for AI agents.
 *
 * inspect(): fetches the page as visitors get it and reports every SEO tag
 * it prints, who printed it (Digispot, another SEO plugin, or WordPress /
 * the theme), the schema blocks and their conflicts, and a plain-language
 * diagnosis of why the page differs from what Digispot has saved.
 *
 * reaudit(): re-runs the page audit and compares it with the previous one:
 * issues fixed, still open and newly introduced, plus side effects on other
 * pages (shared titles, descriptions and focus keywords, canonical links).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';

final class Digispot_Page_Inspector {

	/** Comment markers SEO plugins print around their head tags: id => [start regex, end regex]. */
	const MARKERS = array(
		'digispot'  => array( '/<!--\s*Digispot AI\s*-->/i', '/<!--\s*\/Digispot AI\s*-->/i' ),
		'yoast'     => array( '/<!--\s*This site is optimized with the Yoast SEO/i', '/<!--\s*\/\s*Yoast SEO/i' ),
		'rank_math' => array( '/<!--\s*Search Engine Optimization by Rank Math/i', '/<!--\s*\/\s*Rank Math WordPress SEO plugin\s*-->/i' ),
		'aioseo'    => array( '/<!--\s*All in One SEO\s+(?:Pro\s+)?\d/i', '/<!--\s*All in One SEO\s*-->/i' ),
	);

	/** Classes SEO plugins put on their JSON-LD script tags. */
	const SCHEMA_CLASSES = array(
		'yoast-schema-graph' => 'yoast',
		'rank-math-schema'   => 'rank_math',
		'aioseo-schema'      => 'aioseo',
	);

	const SCHEMA_WATCHED = array( 'Organization', 'LocalBusiness', 'Product', 'Article', 'WebSite', 'WebPage', 'BreadcrumbList', 'FAQPage' );

	const MAX_HEAD = 20000;

	private static function load() {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-live-verifier.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-jsonld-extractor.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-schema-validator.php';
		if ( ! class_exists( 'Digispot_Cache_Purger' ) && file_exists( DIGISPOT_AI_PLUGIN_DIR . 'includes/compat/class-cache-purger.php' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/compat/class-cache-purger.php';
		}
	}

	public static function source_label( string $id ): string {
		$labels = array(
			'digispot'  => 'Digispot AI',
			'yoast'     => 'Yoast SEO',
			'rank_math' => 'Rank Math',
			'aioseo'    => 'All in One SEO',
			'other'     => __( 'WordPress, the theme or another plugin', 'digispot-ai' ),
			'unmarked'  => __( 'Digispot AI, the theme or another plugin (not marked)', 'digispot-ai' ),
		);
		return $labels[ $id ] ?? $id;
	}

	/* ------------------------------------------------------------ inspect */

	/**
	 * @param int  $post_id       Published post.
	 * @param bool $refresh_cache Clear this page in every supported page cache first.
	 */
	public static function inspect( int $post_id, bool $refresh_cache = false ): array {
		self::load();
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || ! is_post_publicly_viewable( $post ) ) {
			return array( 'status' => 'not_public', 'message' => 'Only published, public pages can be checked live.' );
		}
		$url     = (string) get_permalink( $post );
		$cleared = array();
		if ( $refresh_cache && class_exists( 'Digispot_Cache_Purger' ) ) {
			$purge   = Digispot_Cache_Purger::purge_post( $post_id );
			$cleared = Digispot_Cache_Purger::names( $purge['vendors'] );
		}

		$page = Digispot_Page_Fetcher::fetch( $url );
		if ( '' === $page['html'] ) {
			return array(
				'status'      => 'unreachable',
				'url'         => $url,
				'http_status' => (int) $page['status'],
				'error'       => (string) $page['error'],
				'diagnosis'   => array(
					self::finding(
						$page['status'] >= 400 ? 'http_error' : 'unreachable',
						$page['status'] >= 400
							/* translators: %d: HTTP status code */
							? sprintf( __( 'The page answers with HTTP %d instead of showing its content.', 'digispot-ai' ), (int) $page['status'] )
							: __( 'Digispot could not load the page from the server.', 'digispot-ai' ),
						$page['status'] >= 400 ? __( 'Check the page is published and not blocked by a security plugin or redirect.', 'digispot-ai' ) : __( 'Try again; if it persists, the host may block requests from the site to itself.', 'digispot-ai' )
					),
				),
			);
		}

		$owns     = class_exists( 'Digispot_Head_Manager' ) && Digispot_Head_Manager::owns_head();
		$head_ctx = Digispot_Data_Abilities::page_head( $post_id );
		$expected = $owns ? array_intersect_key( $head_ctx, array_flip( array( 'title', 'description', 'canonical', 'robots' ) ) ) : array();
		if ( isset( $expected['robots'] ) ) {
			$expected['robots'] = self::robots_string( $expected['robots'] );
		}
		$html     = (string) $page['html'];
		$fields   = Digispot_Live_Verifier::compare( $expected, $html );
		$stale    = false;
		if ( ! self::all_ok( $fields ) ) {
			$fresh = Digispot_Page_Fetcher::fetch( $url, array( 'bust_cache' => true ) );
			if ( '' !== $fresh['html'] ) {
				$fresh_fields = Digispot_Live_Verifier::compare( $expected, $fresh['html'] );
				$stale        = self::all_ok( $fresh_fields );
				$html         = $fresh['html'];
				$fields       = $fresh_fields;
			}
		}

		$end      = stripos( $html, '</head>' );
		$head     = false === $end ? substr( $html, 0, 60000 ) : substr( $html, 0, $end + 7 );
		$segments = self::segments( $head );
		$tags     = self::tags( $head, $segments, $owns ? $expected : array() );
		$schema   = self::schema( $html, $segments );
		$h1s      = array();
		foreach ( Digispot_Heading_Tree::from_html( $html ) as $h ) {
			if ( 1 === (int) $h['level'] ) {
				$h1s[] = $h['text'];
			}
		}

		$plugins = array();
		foreach ( $segments as $s ) {
			if ( 'digispot' !== $s['source'] ) {
				$plugins[ $s['source'] ] = self::source_label( $s['source'] );
			}
		}
		if ( function_exists( 'digispot_other_seo_plugins_active' ) ) {
			foreach ( (array) digispot_other_seo_plugins_active() as $name ) {
				$plugins[ sanitize_key( $name ) ] = $name;
			}
		}

		$diagnosis = self::diagnose( $post_id, $owns, $fields, $tags, $schema, $h1s, array_values( $plugins ), $stale );

		return array(
			'status'                    => 'success',
			'url'                       => $url,
			'http_status'               => (int) $page['status'],
			'cache'                     => array(
				'refreshed'         => $refresh_cache,
				'cleared'           => $cleared,
				'served_stale_copy' => $stale,
				'cache_headers'     => Digispot_Page_Fetcher::cache_hit_headers( (array) ( $page['headers'] ?? array() ) ),
			),
			'digispot_prints_head'      => $owns,
			'printed'                   => array(
				'title'       => $tags['title'][0]['value'] ?? '',
				'description' => $tags['description'][0]['value'] ?? '',
				'canonical'   => $tags['canonical'][0]['value'] ?? '',
				'robots'      => $tags['robots'][0]['value'] ?? '',
				'h1'          => $h1s,
			),
			'tags'                      => $tags,
			'matches_digispot'          => $owns ? self::all_ok( $fields ) : null,
			'field_checks'              => $fields,
			'expected_head'             => $head_ctx,
			'saved'                     => array(
				'title'       => (string) get_post_meta( $post_id, '_digispot_meta_title', true ),
				'description' => (string) get_post_meta( $post_id, '_digispot_meta_description', true ),
				'canonical'   => (string) get_post_meta( $post_id, '_digispot_canonical_url', true ),
				'robots'      => (string) get_post_meta( $post_id, '_digispot_meta_robots', true ),
			),
			'schema'                    => $schema,
			'plugin_overrides_detected' => array_values( $plugins ),
			'diagnosis'                 => $diagnosis,
			'healthy'                   => ! array_filter(
				$diagnosis,
				static function ( $d ) {
					return 'info' !== $d['level'];
				}
			),
			'html_head'                 => substr( $head, 0, self::MAX_HEAD ),
		);
	}

	/** @return array<int,array{start:int,end:int,source:string}> */
	private static function segments( string $head ): array {
		$out = array();
		foreach ( self::MARKERS as $source => $re ) {
			if ( ! preg_match_all( $re[0], $head, $starts, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $starts[0] as $start ) {
				$from = (int) $start[1];
				$to   = strlen( $head );
				if ( preg_match( $re[1], $head, $end, PREG_OFFSET_CAPTURE, $from + strlen( $start[0] ) ) ) {
					$to = (int) $end[0][1] + strlen( $end[0][0] );
				}
				$out[] = array( 'start' => $from, 'end' => $to, 'source' => $source );
			}
		}
		return $out;
	}

	private static function source_at( array $segments, int $offset ): string {
		foreach ( $segments as $s ) {
			if ( $offset >= $s['start'] && $offset < $s['end'] ) {
				return $s['source'];
			}
		}
		return 'other';
	}

	/**
	 * Every title, description, canonical and robots tag in the head, with
	 * the source that printed it. A tag outside every marker that carries
	 * Digispot's own value is Digispot's, printed through WordPress
	 * (document title, wp_robots).
	 */
	private static function tags( string $head, array $segments, array $expected ): array {
		$patterns = array(
			'title'       => '/<title\b[^>]*>(.*?)<\/title>/is',
			'description' => '/<meta\b[^>]*\bname=["\']description["\'][^>]*>/i',
			'canonical'   => '/<link\b[^>]*\brel=["\']canonical["\'][^>]*>/i',
			'robots'      => '/<meta\b[^>]*\bname=["\']robots["\'][^>]*>/i',
		);
		$out      = array();
		foreach ( $patterns as $kind => $re ) {
			$out[ $kind ] = array();
			if ( ! preg_match_all( $re, $head, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $m as $match ) {
				$tag   = $match[0][0];
				$value = 'title' === $kind
					? trim( html_entity_decode( wp_strip_all_tags( $match[1][0] ), ENT_QUOTES, 'UTF-8' ) )
					: self::attr( $tag, 'canonical' === $kind ? 'href' : 'content' );
				$source = self::source_at( $segments, (int) $match[0][1] );
				if ( 'other' === $source && isset( $expected[ $kind ] ) && '' !== (string) $expected[ $kind ] ) {
					$check = Digispot_Live_Verifier::compare( array( $kind => (string) $expected[ $kind ] ), 'title' === $kind ? $tag : '<head>' . $tag . '</head>' );
					if ( ! empty( $check[ $kind ]['ok'] ) ) {
						$source = 'digispot';
					}
				}
				$out[ $kind ][] = array(
					'value'        => $value,
					'source'       => $source,
					'source_label' => self::source_label( $source ),
				);
			}
		}
		return $out;
	}

	private static function attr( string $tag, string $name ): string {
		if ( preg_match( '/\b' . preg_quote( $name, '/' ) . '\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ) {
			return trim( html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) );
		}
		return '';
	}

	/** JSON-LD blocks with their source, conflicts between them and missing required properties. */
	private static function schema( string $html, array $segments ): array {
		$blocks = array();
		$nodes  = array();
		$bad    = 0;
		if ( preg_match_all( '/<script\b([^>]*)\btype=["\']application\/ld\+json["\']([^>]*)>(.*?)<\/script>/is', $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			foreach ( $m as $match ) {
				$attrs  = $match[1][0] . ' ' . $match[2][0];
				$source = '';
				foreach ( self::SCHEMA_CLASSES as $class => $id ) {
					if ( false !== stripos( $attrs, $class ) ) {
						$source = $id;
						break;
					}
				}
				if ( '' === $source ) {
					$at     = self::source_at( $segments, (int) $match[0][1] );
					$source = 'other' === $at ? 'unmarked' : $at;
				}
				$found = Digispot_JsonLd_Extractor::from_html( $match[0][0] );
				if ( ! $found && '' !== trim( $match[3][0] ) ) {
					++$bad;
				}
				$types = Digispot_JsonLd_Extractor::types( $found );
				$blocks[] = array(
					'source'       => $source,
					'source_label' => self::source_label( $source ),
					'types'        => $types,
					'valid_json'   => (bool) $found || '' === trim( $match[3][0] ),
				);
				foreach ( $found as $node ) {
					$nodes[] = array( 'source' => $source, 'node' => $node );
				}
			}
		}

		$by_type = array();
		foreach ( $nodes as $n ) {
			foreach ( (array) ( $n['node']['@type'] ?? array() ) as $type ) {
				if ( is_string( $type ) && in_array( $type, self::SCHEMA_WATCHED, true ) ) {
					$name               = $n['node']['name'] ?? '';
					$by_type[ $type ][] = array(
						'source' => $n['source'],
						'sig'    => (string) ( $n['node']['@id'] ?? '' ) . '|' . ( is_scalar( $name ) ? (string) $name : wp_json_encode( $name ) ),
					);
				}
			}
		}
		$conflicts = array();
		foreach ( $by_type as $type => $entries ) {
			if ( count( $entries ) > 1 && count( array_unique( wp_list_pluck( $entries, 'sig' ) ) ) > 1 ) {
				$conflicts[] = array(
					'type'    => $type,
					'count'   => count( $entries ),
					'sources' => array_values( array_unique( array_map( array( __CLASS__, 'source_label' ), wp_list_pluck( $entries, 'source' ) ) ) ),
				);
			}
		}
		$validation = Digispot_Schema_Validator::validate_all( wp_list_pluck( $nodes, 'node' ) );

		return array(
			'blocks'           => $blocks,
			'types'            => Digispot_JsonLd_Extractor::types( wp_list_pluck( $nodes, 'node' ) ),
			'conflicts'        => $conflicts,
			'invalid_blocks'   => $bad,
			'missing_required' => array_slice( $validation['missing'], 0, 20 ),
		);
	}

	private static function all_ok( array $fields ): bool {
		foreach ( $fields as $f ) {
			if ( empty( $f['ok'] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function finding( string $code, string $message, string $fix = '', string $level = 'problem' ): array {
		return array( 'code' => $code, 'level' => $level, 'message' => $message, 'fix' => $fix );
	}

	/** Plain-language root causes, most important first. */
	private static function diagnose( int $post_id, bool $owns, array $fields, array $tags, array $schema, array $h1s, array $plugins, bool $stale ): array {
		$out    = array();
		$labels = array(
			'title'       => __( 'title', 'digispot-ai' ),
			'description' => __( 'meta description', 'digispot-ai' ),
			'canonical'   => __( 'canonical', 'digispot-ai' ),
			'robots'      => __( 'robots', 'digispot-ai' ),
		);

		if ( ! $owns ) {
			$other = $plugins ? implode( ', ', $plugins ) : __( 'Another SEO plugin', 'digispot-ai' );
			$out[] = self::finding(
				'digispot_head_off',
				/* translators: %s: plugin names */
				sprintf( __( '%s prints this site\'s SEO tags, so Digispot changes to titles, descriptions, canonicals and robots do not show on the page.', 'digispot-ai' ), $other ),
				__( 'Make the change in that plugin, or deactivate it so Digispot prints the tags.', 'digispot-ai' ),
				'info'
			);
		} elseif ( $plugins ) {
			$out[] = self::finding(
				'two_seo_plugins',
				/* translators: %s: plugin names */
				sprintf( __( 'Another SEO plugin also prints tags on this page: %s.', 'digispot-ai' ), implode( ', ', $plugins ) ),
				__( 'Keep one SEO plugin active; two print duplicate or conflicting tags.', 'digispot-ai' )
			);
		}

		foreach ( $tags as $kind => $list ) {
			if ( count( $list ) > 1 ) {
				$sources = array_values( array_unique( wp_list_pluck( $list, 'source_label' ) ) );
				$out[]   = self::finding(
					'duplicate_' . $kind,
					/* translators: 1: number of tags, 2: tag kind, 3: sources */
					sprintf( __( 'The page prints %1$d %2$s tags (from %3$s). Search engines may pick the wrong one.', 'digispot-ai' ), count( $list ), $labels[ $kind ], implode( ', ', $sources ) ),
					count( $sources ) > 1 ? __( 'Turn the tag off in all but one source (deactivate the extra SEO plugin, or remove it from the theme).', 'digispot-ai' ) : __( 'Remove the extra tag from the theme or plugin that prints it twice.', 'digispot-ai' )
				);
			}
		}

		if ( $stale ) {
			$out[] = self::finding(
				'stale_cache',
				__( 'A page cache is still serving an older copy of this page; visitors and search engines see the old tags.', 'digispot-ai' ),
				__( 'Run again with refresh_cache: true, or clear the host or CDN cache.', 'digispot-ai' )
			);
		}

		foreach ( $fields as $kind => $f ) {
			if ( ! empty( $f['ok'] ) ) {
				continue;
			}
			$printed_by = isset( $tags[ $kind ][0] ) ? $tags[ $kind ][0]['source_label'] : '';
			if ( '' === $f['actual'] ) {
				$out[] = self::finding(
					'missing_' . $kind,
					/* translators: 1: tag kind, 2: expected value */
					sprintf( __( 'The page prints no %1$s, but Digispot has "%2$s" for it.', 'digispot-ai' ), $labels[ $kind ], $f['expected'] ),
					__( 'The theme may not call wp_head(), or another plugin removes the tag.', 'digispot-ai' )
				);
				continue;
			}
			$fix = __( 'Find the theme feature or plugin that sets this tag and turn it off, or set the same value there.', 'digispot-ai' );
			if ( 'title' === $kind && class_exists( 'Digispot_Theme_Compat' ) && Digispot_Theme_Compat::title_rewrite_recommended() && ! Digispot_Theme_Compat::title_rewrite_enabled() ) {
				$fix = __( 'The theme writes its own <title>. Turn on Title rewrite in Digispot (Settings, Theme compatibility) so Digispot\'s title is used.', 'digispot-ai' );
			}
			$out[] = self::finding(
				'mismatch_' . $kind,
				/* translators: 1: tag kind, 2: printed value, 3: who printed it, 4: Digispot's value */
				sprintf( __( 'The page prints the %1$s "%2$s" (from %3$s) instead of Digispot\'s "%4$s".', 'digispot-ai' ), $labels[ $kind ], $f['actual'], $printed_by, $f['expected'] ),
				$fix
			);
		}

		$robots = strtolower( (string) ( $tags['robots'][0]['value'] ?? '' ) );
		if ( false !== strpos( $robots, 'noindex' ) ) {
			$saved = strtolower( (string) get_post_meta( $post_id, '_digispot_meta_robots', true ) );
			if ( 0 === (int) get_option( 'blog_public', 1 ) ) {
				$out[] = self::finding( 'site_noindex', __( 'The page tells search engines not to index it because WordPress\'s "Discourage search engines" setting is on for the whole site.', 'digispot-ai' ), __( 'Turn it off with set-search-visibility (needs the owner\'s approval).', 'digispot-ai' ) );
			} elseif ( false !== strpos( $saved, 'noindex' ) ) {
				$out[] = self::finding( 'page_noindex', __( 'The page is set to noindex on purpose (its own robots setting).', 'digispot-ai' ), __( 'Change robots with update-page-seo if it should be found in search.', 'digispot-ai' ), 'info' );
			} else {
				$out[] = self::finding(
					'inherited_noindex',
					/* translators: %s: who printed the tag */
					sprintf( __( 'The page is noindex, but not by its own setting; the tag comes from %s.', 'digispot-ai' ), $tags['robots'][0]['source_label'] ),
					__( 'Check the page type\'s noindex in get-site-seo-settings, or the plugin that prints it.', 'digispot-ai' )
				);
			}
		}

		$canonical = (string) ( $tags['canonical'][0]['value'] ?? '' );
		$permalink = (string) get_permalink( $post_id );
		if ( '' !== $canonical && Digispot_Live_Verifier::normalize( 'canonical', $canonical ) !== Digispot_Live_Verifier::normalize( 'canonical', $permalink ) ) {
			$saved = (string) get_post_meta( $post_id, '_digispot_canonical_url', true );
			$out[] = self::finding(
				'canonical_elsewhere',
				'' !== $saved
					/* translators: %s: canonical URL */
					? sprintf( __( 'The canonical points to %s (set on this page), so search engines index that address instead of this page.', 'digispot-ai' ), $canonical )
					/* translators: 1: canonical URL, 2: who printed it */
					: sprintf( __( 'The canonical points to %1$s although this page sets none; it comes from %2$s.', 'digispot-ai' ), $canonical, $tags['canonical'][0]['source_label'] ),
				__( 'Point the canonical at this page\'s own address unless another page should rank instead.', 'digispot-ai' ),
				'' !== $saved ? 'info' : 'problem'
			);
		}

		if ( ! $h1s ) {
			$out[] = self::finding( 'no_h1', __( 'The page shows no H1 heading. The theme or page builder may hide the page title.', 'digispot-ai' ), __( 'Give the page one H1 (update-page-seo h1, or in the builder).', 'digispot-ai' ) );
		} elseif ( count( $h1s ) > 1 ) {
			/* translators: 1: number, 2: headings */
			$out[] = self::finding( 'multiple_h1', sprintf( __( 'The page shows %1$d H1 headings: %2$s.', 'digispot-ai' ), count( $h1s ), implode( ' | ', array_slice( $h1s, 0, 4 ) ) ), __( 'Keep one H1; turn the others into H2 (the theme often adds one around the title).', 'digispot-ai' ) );
		}

		foreach ( $schema['conflicts'] as $c ) {
			/* translators: 1: schema type, 2: number of nodes, 3: sources */
			$out[] = self::finding( 'schema_conflict', sprintf( __( '%2$d different %1$s schema nodes on the page (from %3$s).', 'digispot-ai' ), $c['type'], $c['count'], implode( ', ', $c['sources'] ) ), __( 'Keep one source per schema type: turn it off in the other plugin or the theme.', 'digispot-ai' ) );
		}
		if ( $schema['invalid_blocks'] ) {
			/* translators: %d: number of blocks */
			$out[] = self::finding( 'schema_invalid_json', sprintf( __( '%d structured data block(s) are not valid JSON, so search engines ignore them.', 'digispot-ai' ), $schema['invalid_blocks'] ), __( 'Fix the block in the plugin or custom code that prints it.', 'digispot-ai' ) );
		}
		if ( $schema['missing_required'] ) {
			/* translators: %s: missing properties */
			$out[] = self::finding( 'schema_incomplete', sprintf( __( 'Structured data is missing required properties: %s.', 'digispot-ai' ), implode( ', ', array_slice( $schema['missing_required'], 0, 8 ) ) ), __( 'Fill them in (update-page-schema, or update-site-schema for Organization).', 'digispot-ai' ), 'info' );
		}

		return $out;
	}

	/* ------------------------------------------------------------ reaudit */

	/**
	 * @param int  $post_id       Page to audit.
	 * @param bool $refresh_cache Clear the page's caches first so the audit reads the current page.
	 * @return array|WP_Error
	 */
	public static function reaudit( int $post_id, bool $refresh_cache = true ) {
		self::load();
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
		$analyzer = new Digispot_SEO_Analyzer();
		$before   = $analyzer->get_analysis( $post_id );

		$cleared = array();
		if ( $refresh_cache && class_exists( 'Digispot_Cache_Purger' ) ) {
			$purge   = Digispot_Cache_Purger::purge_post( $post_id );
			$cleared = Digispot_Cache_Purger::names( $purge['vendors'] );
		} else {
			Digispot_Page_Fetcher::cache_forget( (int) $post_id );
		}
		if ( ! $analyzer->analyze_post( $post_id ) ) {
			return new WP_Error( 'digispot_audit_failed', __( 'The audit could not run on this page.', 'digispot-ai' ), array( 'status' => 500 ) );
		}
		$after = $analyzer->get_analysis( $post_id );
		if ( ! is_array( $after ) ) {
			return new WP_Error( 'digispot_audit_failed', __( 'The audit could not run on this page.', 'digispot-ai' ), array( 'status' => 500 ) );
		}

		$old = is_array( $before ) ? self::failing( (array) ( $before['issues'] ?? array() ) ) : array();
		$now = self::failing( (array) $after['issues'] );

		$fixed = array_values( array_diff_key( $old, $now ) );
		$new   = is_array( $before ) ? array_values( array_diff_key( $now, $old ) ) : array();
		$open  = array_values( array_intersect_key( $now, $old ) );
		if ( ! is_array( $before ) ) {
			$open = array_values( $now );
		}
		$effects = self::site_effects( $post_id );

		$score_before = is_array( $before ) ? (int) ( $before['overall_score'] ?? 0 ) : null;
		$score_after  = (int) ( $after['overall_score'] ?? 0 );
		if ( ! is_array( $before ) ) {
			$verdict = 'first_audit';
		} elseif ( $new && $fixed ) {
			$verdict = 'mixed';
		} elseif ( $new ) {
			$verdict = 'regressed';
		} elseif ( $fixed || $score_after > $score_before ) {
			$verdict = 'improved';
		} else {
			$verdict = 'unchanged';
		}

		$summary = 'first_audit' === $verdict
			/* translators: 1: score, 2: number of open issues */
			? sprintf( __( 'First audit: score %1$d with %2$d issue(s) to fix.', 'digispot-ai' ), $score_after, count( $open ) )
			/* translators: 1: old score, 2: new score, 3: fixed count, 4: new count, 5: open count */
			: sprintf( __( 'Score %1$d → %2$d. Fixed %3$d, new %4$d, still open %5$d.', 'digispot-ai' ), (int) $score_before, $score_after, count( $fixed ), count( $new ), count( $open ) );
		if ( $effects['warnings'] ) {
			/* translators: %d: number of warnings */
			$summary .= ' ' . sprintf( __( '%d side effect(s) on other pages to check.', 'digispot-ai' ), count( $effects['warnings'] ) );
		}

		return array(
			'post_id'       => $post_id,
			'title'         => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ),
			'url'           => (string) get_permalink( $post_id ),
			'verdict'       => $verdict,
			'summary'       => $summary,
			'score'         => array( 'before' => $score_before, 'after' => $score_after ),
			'grade'         => (string) ( $after['grade'] ?? '' ),
			'cache_cleared' => $cleared,
			'fixed'         => $fixed,
			'new_issues'    => $new,
			'still_open'    => $open,
			'site_effects'  => $effects,
			'last_analyzed' => $after['last_analyzed'] ?? null,
		);
	}

	/** @return array<string,array> checker_id => issue, critical and warning only. */
	private static function failing( array $issues ): array {
		$out = array();
		foreach ( $issues as $i ) {
			if ( ! is_array( $i ) || ! in_array( $i['severity'] ?? '', array( 'critical', 'warning' ), true ) ) {
				continue;
			}
			$out[ (string) $i['checker_id'] ] = array(
				'checker_id'     => (string) $i['checker_id'],
				'checker_name'   => (string) ( $i['checker_name'] ?? '' ),
				'severity'       => (string) $i['severity'],
				'score'          => (int) ( $i['score'] ?? 0 ),
				'message'        => wp_strip_all_tags( html_entity_decode( (string) ( $i['message'] ?? '' ), ENT_QUOTES, 'UTF-8' ) ),
				'recommendation' => wp_strip_all_tags( html_entity_decode( (string) ( $i['recommendation'] ?? '' ), ENT_QUOTES, 'UTF-8' ) ),
			);
		}
		return $out;
	}

	/**
	 * How the page now relates to the rest of the site: other pages sharing
	 * its meta title, description or focus keyword, where its canonical points
	 * and which pages point their canonical at it.
	 */
	public static function site_effects( int $post_id ): array {
		$title    = trim( (string) get_post_meta( $post_id, '_digispot_meta_title', true ) );
		$desc     = trim( (string) get_post_meta( $post_id, '_digispot_meta_description', true ) );
		$keyword  = trim( (string) get_post_meta( $post_id, '_digispot_focus_keyword', true ) );
		$warnings = array();

		$same_title = '' !== $title ? self::sharing( '_digispot_meta_title', $title, $post_id ) : array();
		$same_desc  = '' !== $desc ? self::sharing( '_digispot_meta_description', $desc, $post_id ) : array();
		$same_kw    = '' !== $keyword ? self::sharing( '_digispot_focus_keyword', $keyword, $post_id ) : array();
		if ( $same_title ) {
			/* translators: %d: number of pages */
			$warnings[] = sprintf( __( '%d other page(s) use the same meta title.', 'digispot-ai' ), count( $same_title ) );
		}
		if ( $same_desc ) {
			/* translators: %d: number of pages */
			$warnings[] = sprintf( __( '%d other page(s) use the same meta description.', 'digispot-ai' ), count( $same_desc ) );
		}
		if ( $same_kw ) {
			/* translators: 1: number of pages, 2: keyword */
			$warnings[] = sprintf( __( '%1$d other page(s) target the same focus keyword "%2$s"; they compete for the same searches.', 'digispot-ai' ), count( $same_kw ), $keyword );
		}

		$head      = class_exists( 'Digispot_Head_Context' ) ? Digispot_Head_Context::for_post( get_post( $post_id ) )->to_array() : array();
		$permalink = (string) get_permalink( $post_id );
		$noindex   = false !== strpos( self::robots_string( $head['robots'] ?? '' ), 'noindex' );
		$target    = null;
		$canonical = (string) ( $head['canonical'] ?? '' );
		if ( '' !== $canonical && Digispot_Live_Verifier::normalize( 'canonical', $canonical ) !== Digispot_Live_Verifier::normalize( 'canonical', $permalink ) ) {
			$target_id = url_to_postid( $canonical );
			$target    = array( 'url' => $canonical, 'post_id' => $target_id ?: null );
			if ( $target_id ) {
				$t_head            = Digispot_Head_Context::for_post( get_post( $target_id ) )->to_array();
				$target['noindex'] = false !== strpos( self::robots_string( $t_head['robots'] ?? '' ), 'noindex' );
				$target['status']  = get_post_status( $target_id );
				if ( $target['noindex'] || 'publish' !== $target['status'] ) {
					$warnings[] = __( 'The canonical points to a page that is noindex or not published, so neither page may be indexed.', 'digispot-ai' );
				}
			}
		}

		$inbound = self::canonical_to( $permalink, $post_id );
		if ( $inbound && $noindex ) {
			/* translators: %d: number of pages */
			$warnings[] = sprintf( __( 'This page is noindex, but %d other page(s) name it as their canonical.', 'digispot-ai' ), count( $inbound ) );
		}

		return array(
			'same_meta_title'       => $same_title,
			'same_meta_description' => $same_desc,
			'same_focus_keyword'    => $same_kw,
			'canonical_target'      => $target,
			'canonicalized_here'    => $inbound,
			'noindex'               => $noindex,
			'warnings'              => $warnings,
		);
	}

	/**
	 * Head_Context gives robots as directive => true (or => value).
	 *
	 * @param array|string $robots Directives.
	 */
	private static function robots_string( $robots ): string {
		if ( ! is_array( $robots ) ) {
			return strtolower( (string) $robots );
		}
		$out = array();
		foreach ( $robots as $directive => $value ) {
			if ( true === $value ) {
				$out[] = $directive;
			} elseif ( is_string( $value ) && '' !== $value ) {
				$out[] = $directive . ':' . $value;
			}
		}
		return strtolower( implode( ',', $out ) );
	}

	/** @return array<int,array{post_id:int,title:string,url:string}> published pages with the same meta value. */
	private static function sharing( string $key, string $value, int $post_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND LOWER(TRIM(pm.meta_value)) = LOWER(%s) AND p.ID != %d AND p.post_status = 'publish'
				 LIMIT 10",
				$key,
				$value,
				$post_id
			)
		);
		return self::pages( wp_list_pluck( (array) $rows, 'ID' ) );
	}

	/** Published pages whose saved canonical is this address. */
	private static function canonical_to( string $url, int $post_id ): array {
		global $wpdb;
		$plain = untrailingslashit( $url );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_digispot_canonical_url' AND pm.meta_value IN (%s, %s) AND p.ID != %d AND p.post_status = 'publish'
				 LIMIT 10",
				$plain,
				$plain . '/',
				$post_id
			)
		);
		return self::pages( wp_list_pluck( (array) $rows, 'ID' ) );
	}

	private static function pages( array $ids ): array {
		return array_map(
			static function ( $id ) {
				return array(
					'post_id' => (int) $id,
					'title'   => html_entity_decode( get_the_title( (int) $id ), ENT_QUOTES, 'UTF-8' ),
					'url'     => (string) get_permalink( (int) $id ),
				);
			},
			$ids
		);
	}
}
