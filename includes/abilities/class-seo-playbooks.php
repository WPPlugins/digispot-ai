<?php
/**
 * SEO playbooks — expert workflows served to AI agents as MCP prompts.
 *
 * Each playbook is a Markdown file in ./playbooks/ that tells an agent how a
 * senior SEO works a task with this site's Digispot tools (exact MCP tool
 * names, the order to call them, what to look for, what to change and how to
 * prove it worked). The MCP Adapter lists abilities whose meta.mcp.type is
 * 'prompt' under prompts/list; clients show them as commands (Claude Code:
 * /mcp__<server>__digispot-playbook-<slug>).
 *
 * Playbooks hold no site data, so they follow only the timed access switch
 * and their own group toggle; the tools they call keep their own checks.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Seo_Playbooks {

	const CATEGORY = 'digispot-playbooks';

	/** slug => [label, one-line description, optional arguments]. Files: playbooks/<slug>.md */
	const PLAYBOOKS = array(
		'site-audit'         => array( 'SEO site audit', 'Full graded audit of the site with a fix plan ranked by traffic at risk, severity and effort.' ),
		'crawl-and-indexing' => array( 'Crawling and indexing', 'How Google and AI crawlers actually crawl the site, what is not indexed and why, and the wasted crawl budget to fix.' ),
		'striking-distance'  => array( 'Near page 1 wins', 'Queries ranking 8-20 turned into concrete page edits, applied and tracked.' ),
		'content-strategy'   => array( 'Content strategy', 'Topic clusters, intent, gaps, cannibalization and decay turned into a plan of pages to write, refresh or merge.' ),
		'internal-linking'   => array( 'Internal linking', 'Rescue orphan and uncrawled pages and feed the pages that matter, with exact links to add.' ),
		'page-optimizer'     => array( 'Optimize one page', 'Everything about one page, then the title, description, headings, links and schema changes that will help it rank.', array( 'post_id' ) ),
		'ai-visibility'      => array( 'AI search visibility', 'How AI crawlers and answer engines see and cite the site, and what to change to be cited more.' ),
		'progress-report'    => array( 'SEO progress report', 'What changed, what improved and what did not, from change history, audits, Search Console and crawl data.' ),
	);

	public static function init() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'SEO playbooks', 'digispot-ai' ),
				'description' => __( 'Step-by-step expert workflows (prompts) that tell an AI agent how to audit, plan and fix this site with the Digispot tools. They contain no site data.', 'digispot-ai' ),
			)
		);
	}

	public static function register() {
		$public = Digispot_Mcp_Access::group_enabled( self::CATEGORY );
		foreach ( self::PLAYBOOKS as $slug => $p ) {
			$args  = $p[2] ?? array();
			$props = array();
			if ( in_array( 'post_id', $args, true ) ) {
				$props['post_id'] = array( 'type' => 'integer', 'minimum' => 1, 'description' => 'WordPress post or page ID to work on.' );
			}
			wp_register_ability(
				'digispot/playbook-' . $slug,
				array(
					'label'               => $p[0],
					'description'         => $p[1],
					'category'            => self::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => $props ? $props : new stdClass(),
						'additionalProperties' => false,
					),
					'execute_callback'    => static function ( $input = array() ) use ( $slug ) {
						$input = is_array( $input ) ? $input : array();
						// WordPress 6.9/7.0 do not run the 7.1 ability hooks, so pause and deny live here.
						if ( class_exists( 'Digispot_Agent_Guard' ) ) {
							$guard = Digispot_Agent_Guard::enforce( 'digispot/playbook-' . $slug, $input );
							if ( is_wp_error( $guard ) ) {
								return $guard;
							}
						}
						return array( 'text' => self::text( $slug, $input ) );
					},
					'permission_callback' => static function () {
						return Digispot_Mcp_Access::allows( self::CATEGORY, 'edit_posts' );
					},
					'meta'                => array(
						'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
						'show_in_rest' => true,
						'mcp'          => array(
							'public' => $public,
							'type'   => 'prompt',
						),
					),
				)
			);
		}
	}

	/**
	 * The playbook text: shared ground rules, then the playbook itself.
	 *
	 * @param string $slug  Playbook slug.
	 * @param array  $input Prompt arguments.
	 */
	public static function text( $slug, array $input = array() ) {
		$dir  = __DIR__ . '/playbooks/';
		$body = is_readable( $dir . $slug . '.md' ) ? (string) file_get_contents( $dir . $slug . '.md' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		$text = (string) file_get_contents( $dir . '_rules.md' ) . "\n\n" . $body; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		if ( ! empty( $input['post_id'] ) ) {
			$id    = absint( $input['post_id'] );
			$text .= "\n\n## This run\n\nWork on post_id {$id}" . ( get_post( $id ) && current_user_can( 'read_post', $id ) ? ' ("' . wp_strip_all_tags( get_the_title( $id ) ) . '", ' . get_permalink( $id ) . ')' : '' ) . '.';
		}
		return $text . "\n\nSite: " . home_url( '/' ) . ' (' . wp_strip_all_tags( get_bloginfo( 'name' ) ) . ').';
	}
}
