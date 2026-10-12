<?php
/**
 * Stored content facts per page.
 *
 * Recorded at audit time from the same Digispot_Audit_Source the checkers
 * read (no second fetch): word count, thin flag, heading outline and health,
 * the top 1/2/3-word phrases, page intent with its reasons, and the focus
 * keyword's intent. Stored in two tables so the Content tab can aggregate
 * site-wide in SQL; the audit's own tables are not touched.
 *
 * Extends Digispot_Checker_Base only to reuse its content helpers (the same
 * pattern as Digispot_Page_Text_Reader). Never registered as a checker.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-base.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-heading-tree.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-jsonld-extractor.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-role.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/cloud/class-keyword-demand.php';
require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/content/class-content-intent.php';

class Digispot_Content_Facts extends Digispot_Checker_Base {

	/** Bump when the rules change; the backfill recomputes rows below it. */
	const VERSION = 2;

	const CRON_HOOK = 'digispot_content_facts_backfill';

	/** Option holding the facts VERSION the backfill was last scheduled for. */
	const VERSION_OPTION = 'digispot_content_facts_version';

	/** Post ids that threw during a backfill, skipped until the transient expires. */
	const FAILED_TRANSIENT = 'digispot_content_facts_failed';

	/** Single words too common to say what a page is about (English). */
	const FILLER_WORDS = array(
		'same', 'every', 'each', 'other', 'some', 'such', 'only', 'just', 'very', 'like', 'make', 'many', 'much',
		'well', 'need', 'want', 'time', 'first', 'last', 'even', 'most', 'good', 'great', 'used', 'using', 'because',
		'while', 'should', 'would', 'could', 'might', 'must', 'does', 'done', 'being', 'into', 'over', 'under', 'after',
		'before', 'during', 'through', 'without', 'within', 'between', 'these', 'those', 'there', 'their', 'which',
		'still', 'always', 'never', 'often', 'usually', 'really', 'things', 'thing', 'people', 'year', 'years', 'days',
	);

	const TERMS_PER_N   = 10;
	const OUTLINE_MAX   = 60;
	const HEADING_CHARS = 120;

	public function __construct() {
		$this->id       = 'content_facts';
		$this->name     = 'Content facts';
		$this->category = 'content';
	}

	public function check( $post_id ) {
		return null;
	}

	/** Hooks: cron worker, row cleanup on delete, re-schedule on a rules bump. */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'delete_post' ) );
		if ( (int) get_option( self::VERSION_OPTION ) !== self::VERSION && ( is_admin() || wp_doing_cron() ) ) {
			self::schedule();
			update_option( self::VERSION_OPTION, self::VERSION, false );
		}
	}

	public static function facts_table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_content_facts';
	}

	public static function terms_table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_content_terms';
	}

	/**
	 * Word count under which a page is thin: the word-count checker's post
	 * minimum, for every type (navigational pages and the front page excepted).
	 */
	public static function thin_threshold() {
		if ( ! class_exists( 'Digispot_Checker_Word_Count' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/checkers/content/class-checker-word-count.php';
		}
		return Digispot_Checker_Word_Count::POST_MIN;
	}

	/**
	 * Compute and store one post's facts. Never throws past the caller's
	 * try/catch contract: returns false when the post is gone or a write fails.
	 *
	 * @param int                   $post_id Post id.
	 * @param Digispot_Audit_Source $source  The audit's source for this post.
	 * @param float|null            $flesch  Flesch score from this run, if any.
	 * @return bool
	 */
	public static function record( $post_id, Digispot_Audit_Source $source, $flesch = null ) {
		global $wpdb;

		$post_id = (int) $post_id;
		$post    = $source->post();
		if ( ! $post || $source->is_preview() ) {
			return false;
		}

		$self = new self();
		$self->with_source( $source );
		$row  = $self->compute_facts( $post_id, $source, $post, $flesch );

		if ( false === $wpdb->replace( self::facts_table(), $row['facts'] ) ) {
			return false;
		}

		$wpdb->delete( self::terms_table(), array( 'post_id' => $post_id ), array( '%d' ) );
		if ( $row['terms'] ) {
			$place = array();
			$args  = array();
			foreach ( $row['terms'] as $t ) {
				$place[] = '(%d, %d, %s, %d, %d)';
				array_push( $args, $post_id, $t['n'], $t['term'], $t['frequency'], $t['rank'] );
			}
			$sql = 'INSERT IGNORE INTO ' . self::terms_table() . ' (post_id, n, term, frequency, rank_in_page) VALUES ' . implode( ', ', $place );
			$wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		}

		return true;
	}

	/**
	 * @return array{facts:array, terms:array}
	 */
	private function compute_facts( $post_id, Digispot_Audit_Source $source, WP_Post $post, $flesch ) {
		$rendered = $source->rendered_html();
		$region   = '' !== $rendered ? Digispot_Audit_Source::extract_main_region( $rendered ) : '';
		if ( '' === $region ) {
			$region = $source->content_html();
		}

		$headings = Digispot_Heading_Tree::from_html( $region );
		$tree     = Digispot_Heading_Tree::analyze( $headings );
		$h2       = 0;
		$h1_text  = '';
		$sub      = array();
		foreach ( $headings as $h ) {
			if ( 1 === $h['level'] && '' === $h1_text ) {
				$h1_text = $h['text'];
			}
			if ( 2 === $h['level'] ) {
				$h2++;
			}
			if ( $h['level'] > 1 ) {
				$sub[] = $h['text'];
			}
		}

		$body  = $this->get_post_content( $post_id );
		$words = $this->word_count( $body );
		$role  = Digispot_Page_Role::for_source( $source );

		$path   = (string) wp_parse_url( (string) $source->permalink(), PHP_URL_PATH );
		$intent = Digispot_Content_Intent::classify(
			array(
				'path'         => $path,
				'title'        => $this->get_meta_title( $post_id ),
				'h1'           => '' !== $h1_text ? $h1_text : $post->post_title,
				'headings'     => $sub,
				'role'         => $role,
				'post_type'    => $post->post_type,
				'schema_types' => self::page_schema_types( $rendered ),
				'has_cta'      => self::has_cta( $region ),
			)
		);

		$keyword        = (string) $this->get_focus_keyword( $post_id );
		$keyword_intent = Digispot_Content_Intent::keyword( $keyword );
		$mismatch       = Digispot_Content_Intent::mismatch( $intent['primary'], $intent['secondary'], $keyword_intent );

		// The front page and the blog index are hubs, not thin articles.
		$is_posts_page = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $post_id;
		$thin          = $words < self::thin_threshold()
			&& Digispot_Content_Intent::NAVIGATIONAL !== $intent['primary']
			&& 'front' !== $role
			&& ! $is_posts_page;

		$outline = array();
		foreach ( array_slice( $headings, 0, self::OUTLINE_MAX ) as $h ) {
			$outline[] = array(
				'l' => $h['level'],
				't' => function_exists( 'mb_substr' ) ? mb_substr( $h['text'], 0, self::HEADING_CHARS ) : substr( $h['text'], 0, self::HEADING_CHARS ),
			);
		}

		$terms = array();
		foreach ( array( 1, 2, 3 ) as $n ) {
			$rank = 0;
			// Ask for extra single words: common filler words are dropped below.
			foreach ( Digispot_Keyword_Demand::ngrams( $body, $n, 1 === $n ? self::TERMS_PER_N * 3 : self::TERMS_PER_N ) as $gram ) {
				if ( $rank >= self::TERMS_PER_N ) {
					break;
				}
				if ( 1 === $n && ( in_array( $gram['word'], self::FILLER_WORDS, true ) || in_array( $gram['word'], Digispot_Keyword_Demand::STOPWORDS, true ) ) ) {
					continue;
				}
				$term = function_exists( 'mb_substr' ) ? mb_substr( $gram['word'], 0, 191 ) : substr( $gram['word'], 0, 191 );
				$terms[] = array(
					'n'         => $n,
					'term'      => $term,
					'frequency' => min( 65535, (int) $gram['count'] ),
					'rank'      => ++$rank,
				);
			}
		}

		$links_out = self::ensure_link_counts( $post_id, $post );

		return array(
			'facts' => array(
				'post_id'            => $post_id,
				'post_type'          => substr( $post->post_type, 0, 20 ),
				'page_role'          => substr( $role, 0, 20 ),
				'word_count'         => $words,
				'is_thin'            => $thin ? 1 : 0,
				'heading_count'      => min( 65535, $tree['total'] ),
				'h1_count'           => min( 255, $tree['h1_count'] ),
				'h2_count'           => min( 65535, $h2 ),
				'skipped_levels'     => min( 255, count( $tree['skipped'] ) ),
				'empty_headings'     => min( 255, $tree['empties'] ),
				'flesch_score'       => null === $flesch ? null : round( (float) $flesch, 1 ),
				'internal_links_out' => $links_out,
				'intent'             => $intent['primary'],
				'intent_secondary'   => $intent['secondary'],
				'intent_confidence'  => $intent['confidence'],
				'keyword_intent'     => $keyword_intent,
				'intent_mismatch'    => $mismatch ? 1 : 0,
				'outline'            => wp_json_encode( $outline ),
				'signals'            => wp_json_encode( $intent['signals'] ),
				'facts_version'      => self::VERSION,
				'computed_at'        => current_time( 'mysql' ),
			),
			'terms' => $terms,
		);
	}

	/**
	 * A call to act on the page: a tel: link, an add-to-cart button, or a
	 * form other than the comment or search form every theme prints.
	 */
	private static function has_cta( $html ) {
		if ( preg_match( '/href=["\']tel:|add[_-]to[_-]cart/i', $html ) ) {
			return true;
		}
		if ( preg_match_all( '/<form\b[^>]*>/i', $html, $m ) ) {
			foreach ( $m[0] as $tag ) {
				if ( ! preg_match( '/comment|search/i', $tag ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * JSON-LD types that describe this page, not the site: nodes whose @id
	 * is a home-URL fragment (#organization, #website, #location-…) are the
	 * site-wide entity every page carries, so they say nothing about intent.
	 *
	 * @return string[]
	 */
	private static function page_schema_types( $html ) {
		if ( '' === $html ) {
			return array();
		}
		$home  = untrailingslashit( home_url() );
		$nodes = array();
		foreach ( Digispot_JsonLd_Extractor::from_html( $html ) as $node ) {
			$id = isset( $node['@id'] ) && is_string( $node['@id'] ) ? untrailingslashit( strtok( $node['@id'], '#' ) ) : '';
			if ( '' !== $id && $id === $home && false !== strpos( $node['@id'], '#' ) ) {
				continue;
			}
			$nodes[] = $node;
		}
		return Digispot_JsonLd_Extractor::types( $nodes );
	}

	/**
	 * The post's outgoing internal link count, filling the link map first when
	 * the post has never been counted (sites upgraded from 1.0.0 only counted
	 * posts saved since). Null when the link tables are missing.
	 *
	 * @return int|null
	 */
	private static function ensure_link_counts( $post_id, WP_Post $post ) {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_link_counts';
		if ( ! class_exists( 'Digispot_Link_Counter' ) || ! Digispot_Database_Helper::table_exists( $table ) ) {
			return null;
		}
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT internal_count FROM {$table} WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		if ( null === $count && 'publish' === $post->post_status ) {
			( new Digispot_Link_Counter() )->recount( $post_id, $post );
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT internal_count FROM {$table} WHERE post_id = %d", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		}
		return null === $count ? null : min( 65535, (int) $count );
	}

	/**
	 * Fill facts for audited, published posts that have none (or older rules).
	 *
	 * @param int $limit Posts per batch.
	 * @return array{processed:int, remaining:int}
	 */
	public static function backfill_batch( $limit = 3 ) {
		global $wpdb;

		$ids       = self::pending_ids( max( 1, (int) $limit ) );
		$processed = 0;
		$failed    = get_transient( self::FAILED_TRANSIENT );
		$failed    = is_array( $failed ) ? $failed : array();

		foreach ( $ids as $post_id ) {
			try {
				$flesch = null;
				$data   = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT data FROM {$wpdb->prefix}digispot_seo_issues WHERE post_id = %d AND checker_id = 'flesch_reading_ease' ORDER BY id DESC LIMIT 1",
						$post_id
					)
				);
				$data = $data ? maybe_unserialize( $data ) : null;
				if ( is_array( $data ) && isset( $data['flesch_score'] ) && is_numeric( $data['flesch_score'] ) ) {
					$flesch = (float) $data['flesch_score'];
				}
				if ( ! self::record( $post_id, new Digispot_Audit_Source( $post_id ), $flesch ) ) {
					$failed[] = $post_id;
				}
			} catch ( \Throwable $e ) {
				$failed[] = $post_id;
				Digispot_Logger::error( "Content facts backfill failed for post {$post_id}", array( 'error' => $e->getMessage() ) );
			}
			$processed++;
		}

		if ( $failed ) {
			set_transient( self::FAILED_TRANSIENT, array_values( array_unique( array_map( 'intval', $failed ) ) ), 12 * HOUR_IN_SECONDS );
		}

		return array(
			'processed' => $processed,
			'remaining' => self::pending_count(),
		);
	}

	/** Cron worker: one batch, then again in a minute while work remains. */
	public static function run_cron() {
		$result = self::backfill_batch( 10 );
		if ( $result['remaining'] > 0 ) {
			self::schedule();
		}
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::CRON_HOOK );
		}
	}

	public static function pending_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) ' . self::pending_sql() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from safe parts.
	}

	/** @return int[] */
	private static function pending_ids( $limit ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( 'SELECT a.post_id ' . self::pending_sql() . $wpdb->prepare( ' ORDER BY a.post_id LIMIT %d', $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from safe parts.
	}

	/** FROM/WHERE shared by the pending count and id list. */
	private static function pending_sql() {
		global $wpdb;
		$failed = get_transient( self::FAILED_TRANSIENT );
		$skip   = '';
		if ( is_array( $failed ) && $failed ) {
			$skip = ' AND a.post_id NOT IN (' . implode( ',', array_map( 'intval', $failed ) ) . ')';
		}
		return "FROM {$wpdb->prefix}digispot_seo_analysis a
			INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id AND p.post_status = 'publish'
			LEFT JOIN " . self::facts_table() . ' f ON f.post_id = a.post_id
			WHERE ( f.post_id IS NULL OR f.facts_version < ' . (int) self::VERSION . ' )' . $skip;
	}

	/** @param int $post_id */
	public static function delete_post( $post_id ) {
		global $wpdb;
		$wpdb->delete( self::facts_table(), array( 'post_id' => (int) $post_id ), array( '%d' ) );
		$wpdb->delete( self::terms_table(), array( 'post_id' => (int) $post_id ), array( '%d' ) );
	}
}
