<?php
/**
 * Site Graph read abilities (WordPress Abilities API → MCP).
 *
 * A thin, read-only slice of tasks/agents/abilities-mcp.md Part A that
 * shipped early: seven abilities over Digispot_Graph_Query, the same paged
 * contract as GET /graph/query/*. Every ability checks the 'seo' access level itself
 * and writes nothing, so it is safe without the Part B access gateway.
 * Nothing registers when the Abilities API is missing (WordPress < 6.9).
 *
 * Listing on the MCP Adapter's default server, hiding from non-admins and
 * the timed access switch are handled by Digispot_Mcp_Access for every
 * Digispot ability (includes/mcp/class-mcp-access.php).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Graph_Abilities {

	const CATEGORY = 'digispot-site-graph';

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
				'label'       => __( 'Site Graph', 'digispot-ai' ),
				'description' => __( 'Read-only map of the site: pages, internal links, topic clusters, search queries and SEO opportunities.', 'digispot-ai' ),
			)
		);
	}

	/**
	 * REST args for GET /graph/query/{resource}: the same property schemas the
	 * abilities use (one source), all optional; each resource checks what it needs.
	 */
	public static function rest_args() {
		$args = array();
		foreach ( self::properties() as $name => $schema ) {
			unset( $schema['default'] );
			$args[ $name ] = $schema + array( 'required' => false );
		}
		return $args;
	}

	/** Every input property, once. */
	public static function properties() {
		return self::paging() + array(
			'topic'      => array( 'type' => 'string', 'minLength' => 2, 'maxLength' => 200 ),
			'keywords'   => array( 'type' => 'string', 'minLength' => 2, 'maxLength' => 200 ),
			'post_id'    => array( 'type' => 'integer', 'minimum' => 1 ),
			'type'       => array( 'type' => 'string', 'enum' => array( 'orphan', 'pillar', 'mismatch', 'competing', 'link' ) ),
			'cluster_id' => array( 'type' => 'string', 'pattern' => '^c[0-9]+$', 'maxLength' => 12 ),
			'flag'       => array( 'type' => 'string', 'enum' => array( 'orphan', 'noindex', 'pillar', 'mismatch' ) ),
			'min_clicks' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100000000 ),
			'direction'  => array( 'type' => 'string', 'enum' => array( 'both', 'in', 'out' ), 'default' => 'both' ),
		);
	}

	/** Pick properties by name. */
	private static function props( array $names ) {
		return array_intersect_key( self::properties(), array_flip( $names ) );
	}

	public static function register() {
		$public = Digispot_Mcp_Access::group_enabled( self::CATEGORY );
		foreach ( self::definitions() as $slug => $def ) {
			Digispot_Mcp_Access::register_cap( 'digispot/site-graph-' . $slug, 'seo' );
			$args = array(
				'label'               => $def['label'],
				'description'         => $def['description'],
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
				'execute_callback'    => static function ( $input = array() ) use ( $def, $slug ) {
					$guard = Digispot_Agent_Guard::enforce( 'digispot/site-graph-' . $slug, $input );
					if ( is_wp_error( $guard ) ) {
						return $guard;
					}
					$result = Digispot_Graph_Query::run( $def['resource'], is_array( $input ) ? $input : array() );
					return $result;
				},
				'permission_callback' => static function () {
					// Timed access switch + group sharing, like every Digispot ability.
					return Digispot_Mcp_Access::allows( self::CATEGORY, 'seo' );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
					'mcp'          => array( 'public' => $public ),
				),
			);
			$args['input_schema'] = $def['input'];
			wp_register_ability( 'digispot/site-graph-' . $slug, $args );
		}
	}

	/** Shared paging inputs. */
	public static function paging() {
		return array(
			'limit'  => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => Digispot_Graph_Query::MAX_LIMIT,
				'default'     => Digispot_Graph_Query::DEFAULT_LIMIT,
				'description' => 'Rows per page (max 50).',
			),
			'cursor' => array(
				'type'        => 'string',
				'maxLength'   => 400,
				'description' => 'next_cursor from the previous response. A stale_cursor error means the graph was rebuilt: start again without it.',
			),
			'fields' => array(
				'type'        => 'string',
				'maxLength'   => 300,
				'pattern'     => '^[a-z_,]*$',
				'description' => 'Comma-separated fields to return (keeps responses small).',
			),
		);
	}

	private static function object_schema( array $props, array $required = array() ) {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $props,
			'additionalProperties' => false,
			'default'              => array(),
		);
		if ( $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	/** Descriptions are written for an agent: when to call, what comes back. */
	private static function definitions() {
		return array(
			'summary'       => array(
				'resource'    => 'summary',
				'label'       => __( 'Site Graph summary', 'digispot-ai' ),
				'description' => 'Call first. Returns site size, SEO KPIs (orphans, clusters without a pillar, keyword mismatches, competing pages, link opportunities) and the index of topic clusters (pages grouped by what they target: focus keyword, H1, title, categories, shared searches; internal links only break ties) with the keywords each cluster shares and its pillar page. Never returns the whole graph: use the other site-graph tools to drill into a cluster, a page or a list, and narrow by cluster_id on large sites.',
				'input'       => self::object_schema( array() ),
			),
			'coverage'      => array(
				'resource'    => 'coverage',
				'label'       => __( 'Does the site already cover a topic?', 'digispot-ai' ),
				'description' => 'Call before writing new content to avoid duplicating an existing page. Give a topic; returns the matching pages (by title, focus keyword, categories and the searches they earn), their cluster and pillar, the best earned query, and covered=true when a strong match exists.',
				'input'       => self::object_schema( self::props( array( 'topic', 'limit', 'cursor', 'fields' ) ), array( 'topic' ) ),
			),
			'link-targets'  => array(
				'resource'    => 'links',
				'label'       => __( 'Internal link suggestions', 'digispot-ai' ),
				'description' => 'Call when writing or editing a page to decide which pages to link. Give post_id for an existing page (returns pages it should link to and pages that should link to it) or keywords for a new draft (returns the best existing pages to link to). The anchor is the target\'s topic phrase, not text found on the source page: to add a link to an existing page, call link-suggestions for the exact sentence and anchor, or write the phrase into the copy.',
				'input'       => self::object_schema( self::props( array( 'post_id', 'keywords', 'limit', 'cursor', 'fields' ) ) ),
			),
			'cluster'       => array(
				'resource'    => 'cluster',
				'label'       => __( 'One topic cluster', 'digispot-ai' ),
				'description' => 'Call with a cluster_id from site-graph-summary. Returns the cluster name, the keywords its pages share (why they are grouped), pillar page (or the best candidate when it has none), head search query, links inside/in/out, and its pages with what each one targets, sorted by internal link authority (paged).',
				'input'       => self::object_schema( self::props( array( 'cluster_id', 'limit', 'cursor', 'fields' ) ), array( 'cluster_id' ) ),
			),
			'page'          => array(
				'resource'    => 'page',
				'label'       => __( 'One page in the Site Graph', 'digispot-ai' ),
				'description' => 'Call with a post_id for a page\'s position in the site: flags (orphan, pillar, noindex, mismatch), focus keyword status, the searches it earns, and its internal links in and out (paged; direction=in|out|both).',
				'input'       => self::object_schema( self::props( array( 'post_id', 'direction', 'limit', 'cursor', 'fields' ) ), array( 'post_id' ) ),
			),
			'opportunities' => array(
				'resource'    => 'opportunities',
				'label'       => __( 'SEO opportunities', 'digispot-ai' ),
				'description' => 'Call to get a work list of one type: orphan (pages nothing links to), pillar (clusters without a main page, with a candidate), mismatch (focus keyword not among earned searches), competing (two pages splitting one search), link (related pages that do not link yet; the anchor is the target\'s topic phrase, so get the exact sentence from link-suggestions before add-internal-link). Optional cluster_id narrows it.',
				'input'       => self::object_schema( self::props( array( 'type', 'cluster_id', 'limit', 'cursor', 'fields' ) ), array( 'type' ) ),
			),
			'pages'         => array(
				'resource'    => 'pages',
				'label'       => __( 'Pages list', 'digispot-ai' ),
				'description' => 'Call to list pages sorted by internal link authority, filtered by cluster_id, flag (orphan|noindex|pillar|mismatch) or min_clicks. Each row has target (focus keyword, else H1, else title) and cluster_id, which site-graph-cluster accepts. Paged; prefer a cluster_id over paging through a large site.',
				'input'       => self::object_schema( self::props( array( 'cluster_id', 'flag', 'min_clicks', 'limit', 'cursor', 'fields' ) ) ),
			),
		);
	}
}
