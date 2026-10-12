<?php
/**
 * Digispot_Checker_Registry
 *
 * Discovers checker classes from `includes/audit/checkers/` (flat files
 * today, pack folders after the git-mv refactor — both glob patterns are
 * matched so the move itself needs no registry change) and exposes them
 * filtered by page/site scope and active pack. Replaces the hard-coded
 * file list + register_checker() calls that used to live in
 * Digispot_SEO_Analyzer::load_checker_classes()/register_checkers().
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Checker_Registry {

	/**
	 * Fallback pack for a checker id that is no longer loaded at all — e.g.
	 * classifying an old seo_issues row written by a checker that was later
	 * removed or renamed, where there is no file left to derive a folder
	 * from. As of 1.0.1 this is NOT the source of truth for a loaded
	 * checker's pack any more: pack_of() derives that from the checker's own
	 * pack folder (checkers/<pack>/class-checker-*.php — see $folder_packs
	 * below), which is why a new pack folder (aeo/geo/local) needs no entry
	 * here (A4). This table is kept only as the last-resort fallback for
	 * checker ids that predate the pack-folder move and have since vanished.
	 *
	 * @var array<string,string>
	 */
	const LEGACY_PACK_FALLBACK = array(
		'meta_title'          => 'seo',
		'meta_description'    => 'seo',
		'canonical_url'       => 'seo',
		'meta_robots'         => 'seo',
		'focus_keyword'       => 'seo',
		'keyword_usage'       => 'seo',
		'keyword_density'     => 'seo',
		'url_structure'       => 'seo',
		'og_tags'             => 'social',
		'twitter_cards'       => 'social',
		'schema_markup'       => 'schema',
		'page_speed'          => 'performance',
		'core_web_vitals'     => 'performance',
		'h1_tag'              => 'content',
		'heading_structure'   => 'content',
		'word_count'          => 'content',
		'images'              => 'content',
		'internal_links'      => 'content',
		'external_links'      => 'content',
		'https'               => 'technical',
		'mobile_friendly'     => 'technical',
		'sitemap'             => 'technical',
		'analytics_setup'     => 'technical',
		'broken_links'        => 'technical',
		'flesch_reading_ease' => 'readability',
		'sentence_length'     => 'readability',
		'paragraph_length'    => 'readability',
	);

	/** @var self|null */
	private static $instance = null;

	/** @var Digispot_Checker_Base[] id => instance, every pack/scope, including disabled packs. */
	private $checkers = array();

	/**
	 * checker id => pack folder name it was discovered in
	 * (checkers/<pack>/class-checker-*.php), derived once at discover() time.
	 * The folder is the structural source of truth going forward: a checker
	 * that ships in checkers/geo/ IS a geo checker, no separate registration
	 * needed. See pack_of() and folder_pack_of().
	 *
	 * @var array<string,string>
	 */
	private $folder_packs = array();

	private function __construct() {
		$this->discover();
	}

	/**
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Load every checker file and instantiate every non-abstract
	 * Digispot_Checker_Base subclass found, keyed by get_id(). A duplicate
	 * id: the later file wins and the collision is logged (never fatal).
	 */
	private function discover() {
		$dir      = DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/checkers/';
		$real_dir = realpath( $dir );

		// Flat files (pre pack-folder move) + one level of pack folders
		// (post move) — both are matched so moving files needs no code change.
		$files = array_merge(
			(array) glob( $dir . 'class-checker-*.php' ),
			(array) glob( $dir . '*/class-checker-*.php' )
		);

		foreach ( $files as $file ) {
			require_once $file;
		}

		// Identify checker classes by where they're DEFINED (under checkers/),
		// not by a before/after get_declared_classes() diff — a diff can't
		// tell a checker file's own class apart from some other class an
		// autoloader or a shared require_once happened to declare in the same
		// window, and it would also wrongly pick up a third-party checker
		// class if one happened to already be declared (that's the
		// digispot_register_seo_checkers hook's job, not this glob).
		foreach ( get_declared_classes() as $class ) {
			if ( ! is_subclass_of( $class, 'Digispot_Checker_Base' ) ) {
				continue;
			}
			$reflection = new ReflectionClass( $class );
			if ( $reflection->isAbstract() ) {
				continue;
			}
			$file_name = $reflection->getFileName();
			if ( ! $real_dir || ! $file_name || 0 !== strpos( $file_name, $real_dir . DIRECTORY_SEPARATOR ) ) {
				continue;
			}

			$checker = new $class();
			$folder  = basename( dirname( $file_name ) );
			$this->register( $checker, $folder );
		}
	}

	/**
	 * Register (or replace) a checker instance, keyed by its own get_id().
	 * Also the forwarding target for Digispot_SEO_Analyzer::register_checker(),
	 * so third-party checkers added via the digispot_register_seo_checkers
	 * hook keep working with default metadata (no $folder_pack — such a
	 * checker has no home under checkers/, so pack_of() falls through to its
	 * own pack() method, which is always correct).
	 *
	 * @param Digispot_Checker_Base $checker
	 * @param string|null           $folder_pack The pack folder it was discovered in, if any.
	 */
	public function register( Digispot_Checker_Base $checker, $folder_pack = null ) {
		$id = $checker->get_id();
		if ( isset( $this->checkers[ $id ] ) && get_class( $this->checkers[ $id ] ) !== get_class( $checker ) ) {
			if ( class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error( "Duplicate SEO checker id '{$id}' — later registration wins.", array(
					'previous' => get_class( $this->checkers[ $id ] ),
					'new'      => get_class( $checker ),
				) );
			}
		}
		$this->checkers[ $id ] = $checker;

		if ( null !== $folder_pack ) {
			// A checker whose folder disagrees with its own pack() is a bug
			// in the checker (moved without updating pack(), or vice versa) —
			// log it, never fatal; folder_pack_of() still uses the folder.
			if ( $folder_pack !== $checker->pack() && class_exists( 'Digispot_Logger' ) ) {
				Digispot_Logger::error(
					"Checker '{$id}' lives in checkers/{$folder_pack}/ but pack() returns '{$checker->pack()}'.",
					array( 'folder' => $folder_pack, 'pack_method' => $checker->pack() )
				);
			}
			$this->folder_packs[ $id ] = $folder_pack;
		}
	}

	/**
	 * Every registered checker, id => instance — every pack, every scope,
	 * including disabled packs. Used where the full universe is needed
	 * (weight lookups in Digispot_Audit_Scoring::weighted(), the REST pack
	 * listing's checker counts). Not used by instant_rules() or preview()
	 * (they call Digispot_SEO_Analyzer::get_checkers( null ) = for_page( null ),
	 * page-scope and pack-active only).
	 *
	 * @return Digispot_Checker_Base[]
	 */
	public function all() {
		return $this->checkers;
	}

	/**
	 * Checkers eligible for a page audit: scope 'page', pack active, and
	 * (when $post_id is given) applies_to( $post_id ). Site-scope checkers
	 * (https, sitemap, analytics_setup, …) are excluded here — they run once
	 * per site via Digispot_Site_Auditor::for_site() instead.
	 *
	 * @param int|null $post_id
	 * @return Digispot_Checker_Base[]
	 */
	public function for_page( $post_id = null ) {
		$out = array();
		foreach ( $this->checkers as $id => $checker ) {
			if ( 'page' !== $checker->scope() ) {
				continue;
			}
			if ( ! Digispot_Audit_Packs::is_active( $checker->pack() ) ) {
				continue;
			}
			if ( null !== $post_id && ! $checker->applies_to( $post_id ) ) {
				continue;
			}
			$out[ $id ] = $checker;
		}
		return $out;
	}

	/**
	 * Checkers that run once per site (scope 'site'), pack active.
	 *
	 * @return Digispot_Checker_Base[]
	 */
	public function for_site() {
		$out = array();
		foreach ( $this->checkers as $id => $checker ) {
			if ( 'site' !== $checker->scope() ) {
				continue;
			}
			if ( ! Digispot_Audit_Packs::is_active( $checker->pack() ) ) {
				continue;
			}
			$out[ $id ] = $checker;
		}
		return $out;
	}

	/**
	 * Pack for a checker id: the folder it was discovered in (structural
	 * source of truth as of 1.0.1 — see $folder_packs), else the loaded
	 * checker's own pack() (third-party checkers with no folder), else the
	 * legacy fallback table (an id no longer loaded at all), else 'seo'.
	 *
	 * @param string $checker_id
	 * @return string
	 */
	public function pack_of( $checker_id ) {
		if ( isset( $this->folder_packs[ $checker_id ] ) ) {
			return $this->folder_packs[ $checker_id ];
		}
		if ( isset( $this->checkers[ $checker_id ] ) ) {
			return $this->checkers[ $checker_id ]->pack();
		}
		if ( isset( self::LEGACY_PACK_FALLBACK[ $checker_id ] ) ) {
			return self::LEGACY_PACK_FALLBACK[ $checker_id ];
		}
		return 'seo';
	}

	/**
	 * A checker's display name in the site language. Issue rows store the
	 * name in the language of the audit that wrote them; reading it through
	 * the loaded checker shows it translated. Unknown ids keep $fallback.
	 *
	 * @param string $checker_id
	 * @param string $fallback Stored name.
	 * @return string
	 */
	public function name_of( $checker_id, $fallback = '' ) {
		if ( isset( $this->checkers[ $checker_id ] ) ) {
			return (string) $this->checkers[ $checker_id ]->get_name();
		}
		return '' !== (string) $fallback ? (string) $fallback : ucfirst( str_replace( '_', ' ', (string) $checker_id ) );
	}

	/**
	 * The pack folder a checker id was discovered in this request, or null
	 * (not loaded, or registered via the third-party hook with no folder).
	 *
	 * @param string $checker_id
	 * @return string|null
	 */
	public function folder_pack_of( $checker_id ) {
		return isset( $this->folder_packs[ $checker_id ] ) ? $this->folder_packs[ $checker_id ] : null;
	}
}
