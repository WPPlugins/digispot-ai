<?php
/**
 * Audit packs manifest.
 *
 * A "pack" groups checkers into a named, independently toggleable score
 * (SEO, Content, Technical, Schema, Social, Performance, …). Packs are a
 * second axis on top of the legacy `category` (meta/content/technical/
 * readability) that every shipped screen and DB column already use —
 * `category` never changes meaning, and each checker's own `category`
 * (not this manifest) is what the 4 existing score columns are actually
 * computed from. `legacy_column()` is informational only: which of the 4
 * columns a pack's checkers are expected to roll up into, for display —
 * it has no callers that drive scoring.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Audit_Packs {

	const OPTION_ENABLED = 'digispot_audit_packs';

	/**
	 * Static manifest. Filterable so a third party (or a later B3 checker
	 * group) can add a pack without touching this file.
	 *
	 * Fields: id, label, description, weight (recorded now, used by B3's
	 * pack-weighted overall_score), legacy_column (informational only --
	 * which of the 4 shipped score columns this pack's checkers are
	 * expected to roll into; category drives the actual columns),
	 * requires_module
	 * (gating Digispot module id, or null), default_enabled, can_disable,
	 * order (display order).
	 *
	 * @return array<string,array>
	 */
	public static function all() {
		static $packs = null;
		if ( null !== $packs ) {
			return $packs;
		}

		$manifest = array(
			'seo' => array(
				'id'              => 'seo',
				'label'           => __( 'On-page SEO', 'digispot-ai' ),
				'description'     => __( 'Checks titles, meta descriptions, canonical URLs, robots tags and focus keyword use on every page. Always on: every score is built on these basics.', 'digispot-ai' ),
				'weight'          => 25,
				'legacy_column'   => 'meta',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => false,
				'order'           => 1,
			),
			'content' => array(
				'id'              => 'content',
				'label'           => __( 'Content', 'digispot-ai' ),
				'description'     => __( 'Checks headings, length, images, and internal and external links. Consider turning it off for portfolio or gallery sites where pages are mostly visual.', 'digispot-ai' ),
				'weight'          => 20,
				'legacy_column'   => 'content',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 2,
			),
			'readability' => array(
				'id'              => 'readability',
				'label'           => __( 'Readability', 'digispot-ai' ),
				'description'     => __( 'Flags long sentences and paragraphs, passive voice and hard-to-read text. Turn it off for non-English or deeply technical content where these rules mislead.', 'digispot-ai' ),
				'weight'          => 8,
				'legacy_column'   => 'readability',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 3,
			),
			'technical' => array(
				'id'              => 'technical',
				'label'           => __( 'Technical', 'digispot-ai' ),
				'description'     => __( 'Site-wide health: HTTPS, mobile-friendliness, sitemap, robots.txt, broken links and analytics setup. Most run once for the whole site; keep it on.', 'digispot-ai' ),
				'weight'          => 15,
				'legacy_column'   => 'technical',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 4,
			),
			'schema' => array(
				'id'              => 'schema',
				'label'           => __( 'Schema', 'digispot-ai' ),
				'description'     => __( 'Checks your structured data (JSON-LD) is present, complete and matches the page, so Google and AI answers can show rich results.', 'digispot-ai' ),
				'weight'          => 8,
				'legacy_column'   => 'technical',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 5,
			),
			'social' => array(
				'id'              => 'social',
				'label'           => __( 'Social sharing', 'digispot-ai' ),
				'description'     => __( 'Checks Open Graph and Twitter Card tags and share images, so links look right when shared on Facebook, LinkedIn, X or Slack.', 'digispot-ai' ),
				'weight'          => 5,
				'legacy_column'   => 'meta',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 6,
			),
			'performance' => array(
				'id'              => 'performance',
				'label'           => __( 'Performance', 'digispot-ai' ),
				'description'     => __( 'Scores load speed and Core Web Vitals from PageSpeed data. Turn it off if you track speed elsewhere and want it out of your SEO score.', 'digispot-ai' ),
				'weight'          => 7,
				'legacy_column'   => 'technical',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 7,
			),
			'aeo' => array(
				'id'              => 'aeo',
				'label'           => __( 'Answer engines', 'digispot-ai' ),
				'description'     => __( 'Checks pages answer questions directly (clear definitions, FAQs, lists) so they can win featured snippets and voice answers.', 'digispot-ai' ),
				'weight'          => 5,
				'legacy_column'   => 'content',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 8,
			),
			'geo' => array(
				'id'              => 'geo',
				'label'           => __( 'AI search (GEO)', 'digispot-ai' ),
				'description'     => __( 'Checks whether ChatGPT, Perplexity, Gemini and Google AI Overviews can reach, understand and cite your pages.', 'digispot-ai' ),
				'weight'          => 4,
				'legacy_column'   => 'technical',
				'requires_module' => null,
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 9,
			),
			'local' => array(
				'id'              => 'local',
				'label'           => __( 'Local SEO', 'digispot-ai' ),
				'description'     => __( 'Checks name, address and phone match across pages and your LocalBusiness schema is complete. Needs the Local SEO module; skip without a physical location.', 'digispot-ai' ),
				'weight'          => 3,
				'legacy_column'   => 'technical',
				'requires_module' => 'local_seo',
				'default_enabled' => true,
				'can_disable'     => true,
				'order'           => 10,
			),
		);

		/**
		 * Filters the audit packs manifest.
		 *
		 * @param array<string,array> $manifest
		 */
		$packs = apply_filters( 'digispot_audit_packs', $manifest );

		return $packs;
	}

	/**
	 * @param string $id
	 * @return array|null
	 */
	public static function get( $id ) {
		$packs = self::all();
		return isset( $packs[ $id ] ) ? $packs[ $id ] : null;
	}

	/**
	 * Enabled state per pack id, defaults from the manifest. `seo` is always
	 * on regardless of stored state (locked in the UI, enforced here too).
	 *
	 * @return array<string,bool>
	 */
	public static function enabled_ids() {
		$stored = get_option( self::OPTION_ENABLED, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$enabled = array();
		foreach ( self::all() as $id => $pack ) {
			if ( 'seo' === $id ) {
				$enabled[ $id ] = true;
				continue;
			}
			$enabled[ $id ] = array_key_exists( $id, $stored ) ? (bool) $stored[ $id ] : (bool) $pack['default_enabled'];
		}

		return $enabled;
	}

	/**
	 * @param string $id
	 * @param bool   $enabled
	 * @return bool True on success, false for an unknown or locked pack.
	 */
	public static function set_enabled( $id, $enabled ) {
		$pack = self::get( $id );
		if ( ! $pack || empty( $pack['can_disable'] ) ) {
			return false;
		}

		$stored          = get_option( self::OPTION_ENABLED, array() );
		$stored          = is_array( $stored ) ? $stored : array();
		$stored[ $id ]   = (bool) $enabled;
		update_option( self::OPTION_ENABLED, $stored, true );

		// Scores depend on which packs run: re-score pages in the background.
		require_once __DIR__ . '/class-seo-async-handler.php';
		Digispot_SEO_Async_Handler::request_backfill();

		return true;
	}

	/**
	 * Whether a pack actually runs: enabled AND (no gating module OR that
	 * module is on).
	 *
	 * @param string $id
	 * @return bool
	 */
	public static function is_active( $id ) {
		$pack = self::get( $id );
		if ( ! $pack ) {
			return false;
		}

		$enabled = self::enabled_ids();
		if ( empty( $enabled[ $id ] ) ) {
			return false;
		}

		if ( ! empty( $pack['requires_module'] ) && function_exists( 'digispot_module_enabled' ) ) {
			return digispot_module_enabled( $pack['requires_module'] );
		}

		return true;
	}

	/**
	 * Default pack for a checker that doesn't override pack(): mirrors the
	 * legacy category so today's behaviour is the default.
	 *
	 * @param string $category meta|content|technical|readability
	 * @return string
	 */
	public static function default_pack_for_category( $category ) {
		$map = array(
			'meta'        => 'seo',
			'content'     => 'content',
			'technical'   => 'technical',
			'readability' => 'readability',
		);

		return isset( $map[ $category ] ) ? $map[ $category ] : 'seo';
	}

	/**
	 * Informational only: which legacy score column a pack's checkers are
	 * expected to roll up into. Category drives the 4 actual columns; this
	 * has no callers that affect scoring.
	 *
	 * @param string $pack
	 * @return string meta|content|technical|readability
	 */
	public static function legacy_column( $pack ) {
		$manifest = self::get( $pack );
		return $manifest ? $manifest['legacy_column'] : 'technical';
	}
}
