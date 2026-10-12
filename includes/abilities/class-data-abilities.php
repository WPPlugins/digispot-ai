<?php
/**
 * Digispot data abilities (WordPress Abilities API → MCP): the Search Console,
 * Analytics, SEO Audit and Crawl Log data Digispot has already synced and
 * processed on this site, plus Digispot Cloud lookups (keyword demand, page
 * demand, web vitals, domain age), read-only.
 *
 * Each ability is a thin wrapper that dispatches the matching
 * digispot-ai/v1 REST route internally (rest_do_request), so agents get the
 * same data, the same permission checks and the same caching as the admin
 * screens — no second code path. Every call first passes
 * Digispot_Mcp_Access::allows() (timed access switch + per-group sharing).
 *
 * Responses are capped at ~40 KB (long lists trimmed, `_truncated: true`).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Data_Abilities {

	const MAX_BYTES = 40000;

	/**
	 * Capability each ability needs: the same check as the route it wraps
	 * ('seo' = Digispot_Role_Manager::can_manage_seo()). Default edit_posts.
	 */
	const CAPS = array(
		'analytics-insights'   => 'seo',
		'audit-site-health'    => 'seo',
		'audit-issues'         => 'seo',
		'audit-pages'          => 'seo',
		'audit-page'           => 'seo',
		'audit-pages-by-issue' => 'seo',
		'crawl-stats'          => 'settings',
		'crawl-urls'           => 'settings',
		'crawl-requests'       => 'settings',
		'crawl-trends'         => 'settings',
		'ai-referrals'         => 'settings',
		'robots-txt'           => 'settings',
		'not-found-log'        => 'settings',
		'redirects-list'       => 'settings',
		'site-schema'          => 'settings',
		'broken-links'         => 'seo',
		'images-missing-alt'   => 'seo',
		'recently-fixed'       => 'seo',
		'content-overview'     => 'seo',
		'content-pages'        => 'seo',
		'content-page'         => 'seo',
		'content-terms'        => 'seo',
	);

	public static function init() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register_categories() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		$categories = array(
			'digispot-search-console' => array(
				__( 'Search Console', 'digispot-ai' ),
				__( 'Google Search Console data synced by Digispot AI: clicks, impressions, queries per page, near-page-1 opportunities, content decay, cannibalization and index coverage.', 'digispot-ai' ),
			),
			'digispot-analytics'      => array(
				__( 'Analytics', 'digispot-ai' ),
				__( 'Google Analytics 4 traffic synced by Digispot AI: sessions, engagement and top pages.', 'digispot-ai' ),
			),
			'digispot-seo-audit'      => array(
				__( 'SEO Audit', 'digispot-ai' ),
				__( 'Digispot AI on-page audit results: site health, page scores, issues by severity and per-page analysis.', 'digispot-ai' ),
			),
			'digispot-crawl-log'      => array(
				__( 'Crawl Log', 'digispot-ai' ),
				__( 'Verified search engine and AI crawler visits recorded by Digispot AI.', 'digispot-ai' ),
			),
			'digispot-content'        => array(
				__( 'Content and intent', 'digispot-ai' ),
				__( 'What each page is about, read from its content: search intent (and whether it matches the focus keyword), word count, readability, headings and the terms the site uses most and where pages overlap.', 'digispot-ai' ),
			),
			'digispot-cloud'          => array(
				__( 'Keyword demand (Digispot AI)', 'digispot-ai' ),
				__( 'Search volume, CPC and trend for keywords and for the queries behind each page, plus Core Web Vitals and domain age, looked up through your Digispot AI connection. Uses your free lookup allowance.', 'digispot-ai' ),
			),
		);
		foreach ( $categories as $id => $c ) {
			wp_register_ability_category( $id, array( 'label' => $c[0], 'description' => $c[1] ) );
		}
	}

	/** Shared input schemas. */
	private static function prop( $name ) {
		$window = array(
			'type'        => 'string',
			'enum'        => array( '7d', '14d', '30d', '60d', '90d' ),
			'description' => 'Date range ending today.',
		);
		$props  = array(
			'window'   => $window,
			'limit'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Rows to return (max 50).' ),
			'post_id'  => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'WordPress post or page ID.' ),
			'page'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Result page, from 1.' ),
			'per_page' => array( 'type' => 'integer', 'minimum' => 10, 'maximum' => 50, 'description' => 'Rows per result page (10-50).' ),
			'search'   => array( 'type' => 'string', 'maxLength' => 200, 'description' => 'Filter by title or URL text.' ),
		);
		return $props[ $name ];
	}

	/**
	 * slug => [category, route (with {post_id}), label, agent-facing description, input props, fixed query args, extra props, required, HTTP method (default GET)].
	 * Descriptions are written for an agent: when to call, what comes back.
	 */
	private static function definitions() {
		return array(
			// Search Console.
			'search-summary'         => array( 'digispot-search-console', '/google/gsc/summary', __( 'Search performance summary', 'digispot-ai' ), 'Call first for organic search. Totals and change vs the previous period for clicks, impressions, CTR and average position from Google Search Console.', array( 'window' ) ),
			'search-top-queries'     => array( 'digispot-search-console', '/google/gsc/top-keywords', __( 'Top search queries', 'digispot-ai' ), 'The queries that bring the most clicks over the last 7 days, with impressions, CTR and position.', array( 'limit' ) ),
			'search-page-queries'    => array( 'digispot-search-console', '/google/gsc/page-keywords/{post_id}', __( 'Queries for one page', 'digispot-ai' ), 'Give a post_id. Returns the search queries that page earns (clicks, impressions, CTR, position). Use before rewriting a page so you keep what already ranks.', array( 'post_id' ) ),
			'search-striking'        => array( 'digispot-search-console', '/google/gsc/insights/low-hanging-fruit', __( 'Near page 1 opportunities', 'digispot-ai' ), 'Queries ranking around positions 8-20 with real impressions: the quickest ranking gains from on-page improvements and internal links.', array( 'window', 'limit' ) ),
			'search-decay'           => array( 'digispot-search-console', '/google/gsc/insights/decay', __( 'Content decay', 'digispot-ai' ), 'Pages losing clicks compared with the previous period, largest drops first. Candidates for a content refresh.', array( 'window', 'limit' ) ),
			'search-cannibalization' => array( 'digispot-search-console', '/google/gsc/insights/cannibalization', __( 'Keyword cannibalization', 'digispot-ai' ), 'Queries where two or more pages of the site compete. Suggests which page to consolidate into.', array( 'window', 'limit' ) ),
			'search-trending'        => array( 'digispot-search-console', '/google/gsc/insights/trending', __( 'Trending queries', 'digispot-ai' ), 'Queries gaining impressions fastest. Useful for spotting new topics to cover.', array( 'window', 'limit' ) ),
			'search-index-coverage'  => array( 'digispot-search-console', '/google/gsc/index-status/summary', __( 'Index coverage', 'digispot-ai' ), 'How many pages Google has indexed vs not, with the reasons for pages not indexed (from URL Inspection).', array() ),
			'search-pages'           => array( 'digispot-search-console', '/google/pages-performance', __( 'Page performance', 'digispot-ai' ), 'Pages with clicks, impressions, CTR, position, sessions and Digispot SEO score side by side. insight narrows to near_page_one, low_ctr or traffic_low_score (traffic but a weak SEO score).', array( 'window', 'page', 'per_page', 'search' ), array(), array( 'insight' => array( 'type' => 'string', 'enum' => array( 'all', 'near_page_one', 'low_ctr', 'traffic_low_score' ) ) ) ),
			// Analytics.
			'analytics-summary'      => array( 'digispot-analytics', '/google/summary', __( 'Traffic summary', 'digispot-ai' ), 'Sessions, users and engagement totals with change vs the previous period (Google Analytics 4).', array(), array(), array( 'period' => array( 'type' => 'string', 'enum' => array( '7d', '14d', '30d', '60d', '90d' ) ) ) ),
			'analytics-insights'     => array( 'digispot-analytics', '/google/analytics/insights', __( 'Traffic insights', 'digispot-ai' ), 'Notable changes in GA4 traffic: channels and pages that grew or dropped.', array( 'window' ) ),
			'analytics-top-pages'    => array( 'digispot-analytics', '/google/top-pages', __( 'Top pages', 'digispot-ai' ), 'The most visited pages. metric = clicks (search), sessions (analytics) or position.', array( 'window', 'limit' ), array(), array( 'metric' => array( 'type' => 'string', 'enum' => array( 'clicks', 'sessions', 'position' ) ) ) ),
			// SEO audit.
			'audit-site-health'      => array( 'digispot-seo-audit', '/seo-audit/site-health', __( 'Site health', 'digispot-ai' ), 'Call first for technical SEO. Site-wide health score with the checks that failed (sitemap, robots, HTTPS, indexing settings and more).', array() ),
			'audit-issues'           => array( 'digispot-seo-audit', '/seo-audit/issues/summary', __( 'Audit issues summary', 'digispot-ai' ), 'Every on-page issue type found across the site, with severity and how many pages have it. Use checker_id from here with audit-pages-by-issue.', array() ),
			'audit-pages'            => array( 'digispot-seo-audit', '/seo-audit/pages', __( 'Page scores', 'digispot-ai' ), 'Pages with their Digispot SEO score, grade and issue counts. Filter by grade (A-F), min_score/max_score or search.', array( 'page', 'per_page', 'search' ), array(), array(
				'grade'     => array( 'type' => 'string', 'enum' => array( 'A', 'B', 'C', 'D', 'F' ) ),
				'min_score' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100 ),
				'max_score' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100 ),
			) ),
			'audit-page'             => array( 'digispot-seo-audit', '/seo-audit/analysis/{post_id}', __( 'One page audit', 'digispot-ai' ), 'Give a post_id. The full audit of that page: score by area, every issue with its explanation and how to fix it.', array( 'post_id' ) ),
			'audit-pages-by-issue'   => array( 'digispot-seo-audit', '/seo-audit/pages/by-issue', __( 'Pages with an issue', 'digispot-ai' ), 'Give a checker_id from audit-issues. Returns the pages that have that issue: post_id, title, url, the issue message and its data, and whether the page\'s builder can be written to.', array( 'page', 'per_page' ), array(), array(
				'checker_id' => array( 'type' => 'string', 'pattern' => '^[a-z0-9_-]+$', 'maxLength' => 80 ),
				'severity'   => array( 'type' => 'string', 'enum' => array( 'critical', 'warning', 'info' ) ),
			), array( 'checker_id' ) ),
			'business-profile'       => array( 'digispot-seo-audit', '/local-seo/profile', __( 'Business profile', 'digispot-ai' ), 'Call before writing titles, descriptions or page copy. The business behind the site: name, type, how customers reach it (storefront, service area or online), city and areas served, main services and who the customers are. Empty fields mean the owner has not said; never invent them.', array() ),
			// Crawl log.
			'crawl-stats'            => array( 'digispot-crawl-log', '/crawl-log/stats', __( 'Crawler activity', 'digispot-ai' ), 'Verified visits from search engine and AI crawlers (Googlebot, Bingbot, GPTBot, ClaudeBot and others), with spoofed bots flagged.', array() ),
			// Digispot Cloud lookups (need the site connected to Digispot Cloud; answer connected:false otherwise).
			'keyword-demand'         => array( 'digispot-cloud', '/cloud/keywords/lookup', __( 'Keyword demand', 'digispot-ai' ), 'Monthly search volume, CPC, competition and 12-month trend for one keyword in a market (two-letter country code; defaults to the site market). Use to pick a focus keyword before writing or rewriting a page.', array(), array(), array(
				'keyword' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 120 ),
				'market'  => array( 'type' => 'string', 'pattern' => '^[A-Za-z]{2}$' ),
			), array( 'keyword' ), 'POST' ),
			'keyword-demand-batch'   => array( 'digispot-cloud', '/cloud/keywords/batch', __( 'Keyword demand (list)', 'digispot-ai' ), 'Search volume, CPC and trend for a list of keywords at once. Compare candidate keywords and choose the one with real demand.', array(), array(), array(
				'keywords' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'maxLength' => 120 ), 'minItems' => 1, 'maxItems' => 50 ),
				'market'   => array( 'type' => 'string', 'pattern' => '^[A-Za-z]{2}$' ),
			), array( 'keywords' ), 'POST' ),
			'page-demand'            => array( 'digispot-cloud', '/cloud/keywords/page/{post_id}', __( 'Search demand for a page', 'digispot-ai' ), 'Give a post_id. The searched keywords behind that page (from its title, focus keyword and headings) with volume and CPC, and whether the title or focus keyword misses the best one.', array( 'post_id' ), array( 'cached_only' => false ) ),
			'pages-demand'           => array( 'digispot-cloud', '/cloud/keywords/pages', __( 'Search demand by page', 'digispot-ai' ), 'Pages with the search demand behind them. filter title_gap / focus_gap finds pages whose title or focus keyword misses a higher-volume phrase: quick wins for update-page-seo.', array( 'page', 'per_page' ), array(), array(
				'filter'  => array( 'type' => 'string', 'enum' => array( 'all', 'title_gap', 'focus_gap', 'no_demand', 'with_demand' ) ),
				'orderby' => array( 'type' => 'string', 'enum' => array( 'volume', 'cpc', 'title', 'updated' ) ),
			) ),
			'web-vitals'             => array( 'digispot-cloud', '/cloud/web-vitals', __( 'Core Web Vitals', 'digispot-ai' ), 'Real-user Core Web Vitals (LCP, INP, CLS) from Chrome users for a URL on this site, or the whole site when url is omitted; PHONE or DESKTOP.', array(), array(), array(
				'url'         => array( 'type' => 'string', 'format' => 'uri', 'maxLength' => 2000 ),
				'form_factor' => array( 'type' => 'string', 'enum' => array( 'PHONE', 'DESKTOP' ) ),
			), array(), 'POST' ),
			'domain-age'             => array( 'digispot-cloud', '/cloud/site-age', __( 'Domain age', 'digispot-ai' ), 'When this site\'s domain was first registered and first archived: context for how much authority to expect.', array() ),
			// Indexing and rankings.
			'search-index-pages'     => array( 'digispot-search-console', '/google/gsc/index-status', __( 'Index status by page', 'digispot-ai' ), 'Pages with Google\'s URL Inspection verdict: indexed, not_indexed, excluded or unknown, with the coverage state Google gives (e.g. "Crawled - currently not indexed", "Duplicate without user-selected canonical"). Filter by bucket to get a fix list.', array( 'page', 'per_page' ), array(), array(
				'bucket' => array( 'type' => 'string', 'enum' => array( 'indexed', 'not_indexed', 'excluded', 'unknown' ) ),
			) ),
			'search-index-page'      => array( 'digispot-search-console', '/google/gsc/index-status/{post_id}', __( 'Index status of one page', 'digispot-ai' ), 'Give a post_id. Google\'s URL Inspection result for that page: indexed or not and why, the canonical Google chose vs the one the page declares, last crawl time and robots/fetch state.', array( 'post_id' ) ),
			'tracked-keywords'       => array( 'digispot-search-console', '/keywords/tracked', __( 'Tracked keywords', 'digispot-ai' ), 'The keywords the owner tracks, with Google position, clicks, impressions, change since the previous period and the ranking page. orderby change finds the biggest movers.', array( 'page', 'per_page', 'search' ), array(), array(
				'orderby' => array( 'type' => 'string', 'enum' => array( 'position', 'clicks', 'impressions', 'change', 'keyword' ) ),
			) ),
			'tracked-keywords-summary' => array( 'digispot-search-console', '/keywords/tracked/summary', __( 'Tracked keywords summary', 'digispot-ai' ), 'Totals for the tracked keywords: how many rank in the top 3 / top 10 / top 20, how many moved up or down, average position.', array() ),
			// Crawling: what search engine and AI crawlers actually fetch (needs the Crawl Log module).
			'crawl-urls'             => array( 'digispot-crawl-log', '/crawl-log', __( 'Crawled URLs', 'digispot-ai' ), 'Per-URL crawler activity for the last 7 days: which pages each crawler fetched, how often, when last, and whether the crawler was verified or spoofed. Pages missing here are pages crawlers are not visiting.', array( 'page', 'per_page' ), array(), array(
				'bot_id'       => array( 'type' => 'string', 'maxLength' => 40, 'description' => 'Crawler id, e.g. googlebot, bingbot, gptbot.' ),
				'verification' => array( 'type' => 'string', 'maxLength' => 20 ),
			) ),
			'crawl-requests'         => array( 'digispot-crawl-log', '/crawl-log/events', __( 'Crawler requests (raw log)', 'digispot-ai' ), 'Every crawler request of the last 48 hours with HTTP status, plus the crawl-budget summary: error rate and the broken URLs crawlers waste the most requests on. status 400 = all 4xx, 500 = all 5xx, 300 = redirects.', array( 'page', 'per_page', 'search' ), array(), array(
				'bot_id' => array( 'type' => 'string', 'maxLength' => 40 ),
				'status' => array( 'type' => 'integer', 'minimum' => 100, 'maximum' => 599 ),
				'hours'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 48 ),
			) ),
			'crawl-trends'           => array( 'digispot-crawl-log', '/crawl-log/trends', __( 'Crawl trends', 'digispot-ai' ), 'Daily crawler visits per crawler for up to 90 days. A sudden drop in Googlebot visits often precedes ranking or indexing trouble.', array(), array(), array(
				'days' => array( 'type' => 'integer', 'minimum' => 7, 'maximum' => 90 ),
			) ),
			'ai-referrals'           => array( 'digispot-crawl-log', '/crawl-log/referrals', __( 'Visitors from AI answers', 'digispot-ai' ), 'People who arrived from ChatGPT, Perplexity, Gemini, Copilot and other AI answer engines, by landing page. Shows which pages AI assistants cite and send traffic to.', array( 'page', 'per_page' ), array(), array(
				'platform' => array( 'type' => 'string', 'maxLength' => 40 ),
			) ),
			// Technical SEO state the site owner controls.
			'robots-txt'             => array( 'digispot-seo-audit', '/robots-info', __( 'robots.txt', 'digispot-ai' ), 'The live robots.txt rules, where they come from (Digispot, a physical file or another plugin) and the sitemap it declares. Check before concluding a page is blocked.', array() ),
			'not-found-log'          => array( 'digispot-seo-audit', '/404-monitor', __( '404 log', 'digispot-ai' ), 'Addresses visitors and crawlers requested that do not exist, with hit counts and whether a redirect already covers them. High-hit 404s are lost links: fix with create-redirect.', array( 'page', 'per_page' ), array(), array(
				'filter'             => array( 'type' => 'string', 'maxLength' => 20 ),
				'include_redirected' => array( 'type' => 'boolean' ),
			) ),
			'broken-links'           => array( 'digispot-seo-audit', '/links/health', __( 'Broken links', 'digispot-ai' ), 'Links in posts and pages that are broken or redirect, internal and external, with the pages that use them. scope internal|external.', array( 'page', 'search' ), array(), array(
				'state' => array( 'type' => 'string', 'maxLength' => 20 ),
				'scope' => array( 'type' => 'string', 'enum' => array( '', 'internal', 'external' ) ),
			) ),
			'redirects-list'         => array( 'digispot-seo-audit', '/redirects', __( 'Redirects', 'digispot-ai' ), 'The site\'s redirects (source, target, type, hits, state, group). Use the id with delete-redirect, and check here before create-redirect to avoid chains.', array(), array(), array(
				'limit'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200 ),
				'offset' => array( 'type' => 'integer', 'minimum' => 0 ),
				'state'  => array( 'type' => 'string', 'maxLength' => 20 ),
				'group'  => array( 'type' => 'string', 'maxLength' => 60 ),
			) ),
			'images-missing-alt'     => array( 'digispot-seo-audit', '/seo-audit/images-without-alt', __( 'Images without alt text', 'digispot-ai' ), 'Media-library images used on the site that have no alt text, with the pages they appear on. Fix with set-image-alt. Images written into a page or added by the theme are not listed here: when the audit reports missing alt on a page, call page-images for that page.', array() ),
			'link-suggestions'       => array( 'digispot-seo-audit', '/links/suggestions/{post_id}', __( 'Link suggestions with sentences', 'digispot-ai' ), 'Give a post_id. Internal links ready to add: direction outbound = pages this page should link to, inbound = pages that should link to this one (use for orphan pages). Each row has source_id, target_id, anchor and the sentence on the source page it sits in: pass them unchanged to add-internal-link. state mapping means the link map is still being built; try again shortly. An empty list means no page uses wording that fits; write a sentence in with update-post-content instead.', array( 'post_id' ), array(), array(
				'direction' => array( 'type' => 'string', 'enum' => array( 'outbound', 'inbound' ) ),
			) ),
			'audit-history'          => array( 'digispot-seo-audit', '/seo-audit/history/{post_id}', __( 'Audit history of a page', 'digispot-ai' ), 'Give a post_id. Past audit scores of that page over time: proof a change helped (or hurt).', array( 'post_id' ) ),
			'recently-fixed'         => array( 'digispot-seo-audit', '/seo-audit/recently-fixed', __( 'Recently fixed issues', 'digispot-ai' ), 'Audit issues fixed recently across the site, when and on which page. Use for progress reports.', array() ),
			'page-schema'            => array( 'digispot-seo-audit', '/page-schema/{post_id}', __( 'Structured data of a page', 'digispot-ai' ), 'Give a post_id. The schema types and fields set for that page (Article, FAQ, Product, LocalBusiness and others) and whether the site-wide entity is included. Entities Google can read come from here.', array( 'post_id' ) ),
			'site-schema'            => array( 'digispot-seo-audit', '/schema/site', __( 'Site-wide structured data', 'digispot-ai' ), 'The site entity (Organization or LocalBusiness): name, logo, contact, social profiles (sameAs). The entity every page points to.', array() ),
			// Content and intent (local, from the audit's content facts).
			'content-overview'       => array( 'digispot-content', '/content/overview', __( 'Content overview', 'digispot-ai' ), 'Call first for content work. The site\'s content in numbers: pages by search intent, thin pages, pages without an H1, intent mismatches, hard-to-read pages and the most used terms.', array() ),
			'content-pages'          => array( 'digispot-content', '/content/pages', __( 'Pages by content', 'digispot-ai' ), 'Pages with word count, readability, primary intent (and confidence), the focus keyword\'s intent and intent_mismatch. filter thin | thin_traffic | orphan | h1 | mismatch | hard_to_read; intent informational | commercial | transactional | navigational; term finds pages using a phrase.', array( 'page', 'per_page', 'search' ), array(), array(
				'filter'    => array( 'type' => 'string', 'enum' => array( '', 'thin_traffic', 'thin', 'orphan', 'h1', 'skipped', 'mismatch', 'hard_to_read' ) ),
				'intent'    => array( 'type' => 'string', 'enum' => array( '', 'informational', 'commercial', 'transactional', 'navigational', 'unknown' ) ),
				'term'      => array( 'type' => 'string', 'maxLength' => 100 ),
				'orderby'   => array( 'type' => 'string', 'enum' => array( 'priority', 'words', 'title', 'inbound', 'score' ) ),
				'post_type' => array( 'type' => 'string', 'maxLength' => 40 ),
			) ),
			'content-page'           => array( 'digispot-content', '/content/page/{post_id}', __( 'Content of one page', 'digispot-ai' ), 'Give a post_id. Its intent (primary, secondary, confidence and the signals behind it), word count, readability, heading outline and top 1-3 word terms.', array( 'post_id' ) ),
			'content-terms'          => array( 'digispot-content', '/content/terms', __( 'Site terms', 'digispot-ai' ), 'The phrases (n = 1, 2 or 3 words) the site uses most and how many pages use each: the topics and entities the site is about. A phrase on many pages may signal overlap; a missing one, a gap.', array(), array(), array(
				'n'     => array( 'type' => 'integer', 'enum' => array( 1, 2, 3 ) ),
				'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200 ),
				'search' => array( 'type' => 'string', 'maxLength' => 100 ),
			) ),
		);
	}

	public static function register() {
		foreach ( self::definitions() as $slug => $d ) {
			list( $category, $route, $label, $description, $common ) = $d;
			$fixed    = $d[5] ?? array();
			$extra    = $d[6] ?? array();
			$required = $d[7] ?? array();
			$method   = $d[8] ?? 'GET';
			$props    = array();
			foreach ( $common as $name ) {
				$props[ $name ] = self::prop( $name );
			}
			$props += $extra;
			if ( false !== strpos( $route, '{post_id}' ) ) {
				$required[] = 'post_id';
			}
			$input = array(
				'type'                 => 'object',
				'properties'           => $props,
				'additionalProperties' => false,
				'default'              => array(),
			);
			if ( $required ) {
				$input['required'] = array_values( array_unique( $required ) );
			}
			$cap = self::CAPS[ $slug ] ?? 'edit_posts';
			Digispot_Mcp_Access::register_cap( 'digispot/' . $slug, $cap );
			wp_register_ability(
				'digispot/' . $slug,
				array(
					'label'               => $label,
					'description'         => $description,
					'category'            => $category,
					'input_schema'        => $input,
					'output_schema'       => array( 'type' => 'object', 'additionalProperties' => true ),
					'execute_callback'    => static function ( $args = array() ) use ( $slug, $route, $props, $fixed, $method ) {
						$guard = Digispot_Agent_Guard::enforce( 'digispot/' . $slug, $args );
						if ( is_wp_error( $guard ) ) {
							return $guard;
						}
						return self::run( $route, array_intersect_key( is_array( $args ) ? $args : array(), $props ) + $fixed, $method );
					},
					'permission_callback' => static function () use ( $category, $cap ) {
						// The dispatched route runs its own permission check too.
						return Digispot_Mcp_Access::allows( $category, $cap );
					},
					'meta'                => array(
						'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
						'show_in_rest' => true,
						// Unshared groups stay out of the adapter's discover tools too.
						'mcp'          => array( 'public' => Digispot_Mcp_Access::group_enabled( $category ) ),
					),
				)
			);
		}
		self::register_composites();
	}

	/**
	 * Tools that answer from several sources at once, so an agent gets a
	 * page's whole picture in one call instead of six.
	 */
	private static function register_composites() {
		$post_id = array(
			'type'                 => 'object',
			'properties'           => array( 'post_id' => self::prop( 'post_id' ) ),
			'required'             => array( 'post_id' ),
			'additionalProperties' => false,
		);
		$tools   = array(
			'page-dossier' => array(
				__( 'Page dossier', 'digispot-ai' ),
				'Give a post_id. Everything known about one page in one call: audit score and top issues, the searches it earns, the search demand behind it (cached lookups only), its place in the site graph (cluster, links in/out, orphan), content intent and length, Google index status and what its head prints. Sections the site has no data for say why. Start every page-level task here.',
				array( __CLASS__, 'page_dossier' ),
			),
			'page-head'    => array(
				__( 'What a page prints', 'digispot-ai' ),
				'Give a post_id. The title, meta description, canonical and robots directives the page actually prints after per-page settings and Titles & meta templates, and whether Digispot prints them at all (another SEO plugin may own the head). Use to check a fix reached the live page.',
				array( __CLASS__, 'page_head' ),
			),
			'get-page-seo' => array(
				__( 'Get raw page SEO', 'digispot-ai' ),
				'Give a post_id. The SEO values saved on the page itself (meta title, meta description, focus keyword, canonical, robots, social fields) before Titles & meta templates apply. Empty means the template or WordPress default is used; see page-head for what is printed.',
				array( __CLASS__, 'get_page_seo' ),
			),
			'get-page-robots' => array(
				__( 'Get page robots', 'digispot-ai' ),
				'Give a post_id. The robots directives saved on the page (empty = the page type default from Titles & meta) and the directives the page prints.',
				array( __CLASS__, 'get_page_robots' ),
			),
			'get-sitemap-status' => array(
				__( 'Get sitemap status', 'digispot-ai' ),
				'Whether Digispot serves the XML sitemap, its public address, when the sitemap index was last generated and how many sitemaps or URLs it lists.',
				array( __CLASS__, 'get_sitemap_status' ),
			),
			'get-search-visibility' => array(
				__( 'Get search visibility', 'digispot-ai' ),
				'Whether WordPress\'s "Discourage search engines from indexing this site" setting (Settings > Reading) is on. When it is, every page asks search engines not to index it.',
				array( __CLASS__, 'get_search_visibility' ),
			),
			'verify-fix' => array(
				__( 'Inspect the live page', 'digispot-ai' ),
				'Give a post_id of a published page. Loads the page as visitors get it and explains what it really prints: every title, meta description, canonical and robots tag with who printed it (Digispot, another SEO plugin, or WordPress/the theme), the H1s, each structured data block with its source and conflicts, whether a page cache served an old copy, and a diagnosis list (code, message, fix) of why the page differs from what Digispot has saved. refresh_cache: true clears this page in the supported page caches first. Use it before fixing (to find the real cause) and after a fix (to confirm it reached the page).',
				array( __CLASS__, 'verify_fix' ),
				array( 'refresh_cache' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Clear this page in the supported page caches before loading it.' ) ),
			),
			'get-links' => array(
				__( 'Get links', 'digispot-ai' ),
				'Give a post_id. Every link written in the post content (internal and external) with its address and anchor text. Use with update-internal-link.',
				array( __CLASS__, 'get_links' ),
			),
			'get-page-content' => array(
				__( 'Read page content', 'digispot-ai' ),
				'Give a post_id. What the page says: its text as visitors read it (page builders included), the sentences a link can go into (use one with add-internal-link), its headings, and whether it can be edited here. For pages edited in the WordPress editor it also returns raw_content (the stored HTML with its block markup) and content_hash: edit raw_content and send it to update-post-content with base_hash = content_hash.',
				array( __CLASS__, 'get_page_content' ),
			),
			'page-images' => array(
				__( 'Images on a page', 'digispot-ai' ),
				'Give a post_id. Every image the audit counts on the page (the same list as its Images & Media check) with src, alt, whether it is decorative, and how to fix a missing alt: fix_with = set-image-alt (media-library image, attachment_id given), set-content-image-alt (written into the page content) or none (added by the theme or a block that builds its own markup; change it there).',
				array( __CLASS__, 'page_images' ),
			),
			'get-site-seo-settings' => array(
				__( 'Get site SEO settings', 'digispot-ai' ),
				'The Titles & meta settings: title separator and, per page type, the saved title and description templates and noindex/nofollow. Page types not listed use the defaults. Change them with update-site-seo-settings.',
				array( __CLASS__, 'get_site_seo_settings' ),
			),
		);
		foreach ( $tools as $slug => $t ) {
			$needs_post = ! in_array( $slug, array( 'get-sitemap-status', 'get-search-visibility', 'get-site-seo-settings' ), true );
			// Site-wide tools follow the same tiers as their screens; per-page tools
			// need edit_posts here and edit_post on the page below.
			$cap = 'get-site-seo-settings' === $slug ? 'settings' : ( $needs_post ? 'edit_posts' : 'seo' );
			Digispot_Mcp_Access::register_cap( 'digispot/' . $slug, $cap );
			$schema = $post_id;
			if ( ! empty( $t[3] ) ) {
				$schema['properties'] += $t[3];
			}
			wp_register_ability(
				'digispot/' . $slug,
				array(
					'label'               => $t[0],
					'description'         => $t[1],
					'category'            => 'digispot-seo-audit',
					'input_schema'        => $needs_post ? $schema : array(
						'type'                 => 'object',
						'properties'           => new stdClass(),
						'additionalProperties' => false,
						'default'              => array(),
					),
					'output_schema'       => array( 'type' => 'object', 'additionalProperties' => true ),
					'execute_callback'    => static function ( $args = array() ) use ( $slug, $t, $needs_post ) {
						$guard = Digispot_Agent_Guard::enforce( 'digispot/' . $slug, $args );
						if ( is_wp_error( $guard ) ) {
							return $guard;
						}
						$id = absint( is_array( $args ) ? ( $args['post_id'] ?? 0 ) : 0 );
						if ( $needs_post ) {
							if ( ! $id || ! get_post( $id ) ) {
								return new WP_Error( 'digispot_post_missing', __( 'No post or page with that ID.', 'digispot-ai' ), array( 'status' => 404 ) );
							}
							if ( ! current_user_can( 'edit_post', $id ) ) {
								return new WP_Error( 'digispot_forbidden', __( 'You cannot edit this page.', 'digispot-ai' ), array( 'status' => 403 ) );
							}
							return self::cap( call_user_func( $t[2], $id, is_array( $args ) ? $args : array() ) );
						}
						return self::cap( call_user_func( $t[2] ) );
					},
					'permission_callback' => static function () use ( $cap ) {
						return Digispot_Mcp_Access::allows( 'digispot-seo-audit', $cap );
					},
					'meta'                => array(
						'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
						'show_in_rest' => true,
						'mcp'          => array( 'public' => Digispot_Mcp_Access::group_enabled( 'digispot-seo-audit' ) ),
					),
				)
			);
		}
	}

	/** @return array page-dossier sections; a section the site can't answer carries 'unavailable'. */
	public static function page_dossier( int $post_id ) {
		$post    = get_post( $post_id );
		$section = static function ( $route, array $args = array(), $method = 'GET' ) use ( $post_id ) {
			$out = self::run( $route, array( 'post_id' => $post_id ) + $args, $method );
			return is_wp_error( $out ) ? array( 'unavailable' => $out->get_error_message() ) : $out;
		};

		$audit = $section( '/seo-audit/analysis/{post_id}' );
		if ( isset( $audit['issues'] ) && is_array( $audit['issues'] ) ) {
			// The ten that matter most: failing first, worst score first.
			$issues = array_values(
				array_filter(
					$audit['issues'],
					static function ( $i ) {
						return is_array( $i ) && (int) ( $i['score'] ?? 100 ) < 90 && in_array( $i['severity'] ?? '', array( 'critical', 'warning', 'info' ), true );
					}
				)
			);
			usort(
				$issues,
				static function ( $a, $b ) {
					$rank = array( 'critical' => 0, 'warning' => 1, 'info' => 2 );
					return array( $rank[ $a['severity'] ] ?? 3, (int) ( $a['score'] ?? 0 ) ) <=> array( $rank[ $b['severity'] ] ?? 3, (int) ( $b['score'] ?? 0 ) );
				}
			);
			$audit = array_intersect_key( $audit, array_flip( array( 'overall_score', 'grade', 'seo_score', 'content_score', 'technical_score', 'aeo_score', 'last_analyzed', 'total_issues', 'critical_issues', 'warning_issues' ) ) )
				+ array(
					'top_issues' => array_map(
						static function ( $i ) {
							return array_intersect_key( $i, array_flip( array( 'checker_id', 'checker_name', 'severity', 'score', 'message', 'recommendation' ) ) );
						},
						array_slice( $issues, 0, 10 )
					),
				);
		}

		$queries = $section( '/google/gsc/page-keywords/{post_id}' );
		if ( is_array( $queries ) && ! isset( $queries['unavailable'] ) ) {
			$queries = self::trim_lists( $queries, 10 );
		}

		return array(
			'page'         => array(
				'post_id'   => $post_id,
				'title'     => get_the_title( $post ),
				'url'       => get_permalink( $post ),
				'post_type' => $post->post_type,
				'status'    => $post->post_status,
				'modified'  => $post->post_modified_gmt,
				'focus_keyword' => (string) get_post_meta( $post_id, '_digispot_focus_keyword', true ),
			),
			'audit'        => $audit,
			'search'       => $queries,
			'demand'       => $section( '/cloud/keywords/page/{post_id}', array( 'cached_only' => true ) ),
			'site_graph'   => self::graph_page( $post_id ),
			'content'      => $section( '/content/page/{post_id}' ),
			'index_status' => $section( '/google/gsc/index-status/{post_id}' ),
			'head'         => self::page_head( $post_id ),
		);
	}

	/** Site Graph position of one page (same query as site-graph-page). */
	private static function graph_page( int $post_id ) {
		if ( ! class_exists( 'Digispot_Graph_Query' ) || ! Digispot_Mcp_Access::user_can( 'seo' ) ) {
			return array( 'unavailable' => __( 'The Site Graph is not available to this account.', 'digispot-ai' ) );
		}
		try {
			$out = Digispot_Graph_Query::run( 'page', array( 'post_id' => $post_id, 'per_page' => 10 ) );
		} catch ( \Throwable $e ) {
			$out = new WP_Error( 'digispot_graph_failed', $e->getMessage() );
		}
		return is_wp_error( $out ) ? array( 'unavailable' => $out->get_error_message() ) : (array) $out;
	}

	/** @return array What the page's head prints (after per-page values and templates). */
	public static function page_head( int $post_id ) {
		$owns = class_exists( 'Digispot_Head_Manager' ) && Digispot_Head_Manager::owns_head();
		$head = class_exists( 'Digispot_Head_Context' ) ? Digispot_Head_Context::for_post( get_post( $post_id ) )->to_array() : array();
		return array(
			'digispot_prints_head' => $owns,
			'note'                 => $owns
				? 'An empty title or description means WordPress\'s own (page title - site name) or no description is printed.'
				: 'Another SEO plugin prints this page\'s head; these are the values Digispot would print.',
		) + array_intersect_key( $head, array_flip( array( 'title', 'description', 'canonical', 'robots' ) ) );
	}

	/**
	 * Dispatch a digispot-ai/v1 route internally.
	 *
	 * @param string $route  Route, may contain {post_id}.
	 * @param array  $args   Validated input.
	 * @param string $method GET or POST.
	 * @return array|WP_Error
	 */
	private static function run( $route, array $args, $method = 'GET' ) {
		if ( false !== strpos( $route, '{post_id}' ) ) {
			$route = str_replace( '{post_id}', (string) absint( $args['post_id'] ?? 0 ), $route );
			unset( $args['post_id'] );
		}
		$request = new WP_REST_Request( $method, '/digispot-ai/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $args );
		} else {
			$request->set_body_params( $args );
		}
		$response = rest_do_request( $request );
		$data     = $response->get_data();
		if ( $response->is_error() ) {
			if ( 404 === $response->get_status() && is_array( $data ) && 'rest_no_route' === ( $data['code'] ?? '' ) ) {
				return new WP_Error( 'digispot_module_off', __( 'This data is not available: the Digispot module that collects it is switched off (Settings → Modules).', 'digispot-ai' ), array( 'status' => 404 ) );
			}
			$message = is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : __( 'The request failed.', 'digispot-ai' );
			return new WP_Error( is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : 'digispot_data_failed', $message, array( 'status' => $response->get_status() ) );
		}
		$data = is_array( $data ) ? $data : array( 'result' => $data );
		return self::cap( $data );
	}

	/** Keep a response under MAX_BYTES by trimming long lists. */
	public static function cap( array $data ) {
		foreach ( array( 25, 10, 3 ) as $keep ) {
			if ( strlen( (string) wp_json_encode( $data ) ) <= self::MAX_BYTES ) {
				return $data;
			}
			$data                = self::trim_lists( $data, $keep );
			$data['_truncated'] = true;
		}
		return $data;
	}

	public static function trim_lists( $value, $keep ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( count( $value ) > $keep && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
			$value = array_slice( $value, 0, $keep );
		}
		foreach ( $value as $k => $v ) {
			$value[ $k ] = self::trim_lists( $v, $keep );
		}
		return $value;
	}

	/** The SEO fields saved on one page (the keys the change history tracks). */
	public static function get_page_seo( int $post_id ) {
		$keys = class_exists( 'Digispot_Fix_Log_Recorder' )
			? array_keys( Digispot_Fix_Log_Recorder::meta_keys() )
			: array( '_digispot_meta_title', '_digispot_meta_description', '_digispot_focus_keyword', '_digispot_canonical_url', '_digispot_meta_robots' );
		$out = array( 'post_id' => $post_id );
		foreach ( $keys as $key ) {
			if ( 0 === strpos( (string) $key, '_digispot_' ) && metadata_exists( 'post', $post_id, $key ) ) {
				$out[ $key ] = get_post_meta( $post_id, $key, true );
			}
		}
		return $out;
	}

	public static function get_page_robots( int $post_id ) {
		$head = self::page_head( $post_id );
		return array(
			'post_id' => $post_id,
			'saved'   => (string) get_post_meta( $post_id, '_digispot_meta_robots', true ),
			'printed' => $head['robots'] ?? null,
		);
	}

	/** Read from the generated files: no loopback request needed. */
	public static function get_sitemap_status() {
		$owns  = ! class_exists( 'Digispot_Head_Manager' ) || Digispot_Head_Manager::owns_head();
		$dir   = function_exists( 'digispot_ai_sitemap_dir' ) ? digispot_ai_sitemap_dir() : '';
		$file  = '' !== $dir ? $dir . 'sitemap.xml' : '';
		$found = '' !== $file && is_readable( $file );
		$body  = $found ? (string) file_get_contents( $file, false, null, 0, 2 * MB_IN_BYTES ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local generated file.
		return array(
			'digispot_serves_sitemap' => $owns,
			'sitemap_url'             => home_url( '/sitemap.xml' ),
			'file_url'                => function_exists( 'digispot_ai_sitemap_url' ) ? digispot_ai_sitemap_url() . 'sitemap.xml' : null,
			'generated'               => $found,
			'last_generated_gmt'      => $found ? gmdate( 'c', (int) filemtime( $file ) ) : null,
			'is_index'                => false !== strpos( $body, '<sitemapindex' ),
			'loc_count'               => substr_count( $body, '<loc>' ),
			'note'                    => $owns ? '' : 'Another SEO plugin owns the head, so /sitemap.xml is served by that plugin.',
		);
	}

	public static function get_search_visibility() {
		$public = (int) get_option( 'blog_public', 1 );
		return array(
			'blog_public'          => $public,
			'discourages_indexing' => 0 === $public,
		);
	}

	public static function verify_fix( int $post_id, array $args = array() ) {
		return Digispot_Page_Inspector::inspect( $post_id, ! empty( $args['refresh_cache'] ) );
	}

	public static function get_links( int $post_id ) {
		$post  = get_post( $post_id );
		$links = array();
		if ( $post && preg_match_all( '/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', (string) $post->post_content, $matches, PREG_SET_ORDER ) ) {
			$home = wp_parse_url( home_url(), PHP_URL_HOST );
			foreach ( $matches as $match ) {
				$host    = wp_parse_url( $match[1], PHP_URL_HOST );
				$links[] = array(
					'url'      => $match[1],
					'anchor'   => trim( wp_strip_all_tags( $match[2] ) ),
					'internal' => ! $host || strtolower( (string) $host ) === strtolower( (string) $home ),
					'raw'      => $match[0],
				);
			}
		}
		return array(
			'post_id'     => $post_id,
			'total_links' => count( $links ),
			'links'       => $links,
		);
	}

	/** Largest raw_content returned; longer pages are read as text only. */
	const MAX_RAW = 150000;

	/**
	 * Text, link-ready sentences and headings of a page as the audit reads it,
	 * plus the stored content for pages update-post-content can write.
	 */
	public static function get_page_content( int $post_id ) {
		$post = get_post( $post_id );
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-source.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/links/class-link-text.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';

		$html = (string) ( new Digispot_Audit_Source( $post_id ) )->content_html();
		// Block-level tags become spaces so words from two paragraphs never run together.
		$text = preg_replace( '/<\/?(?:p|div|h[1-6]|li|ul|ol|br|tr|td|th|section|article|blockquote|figure|figcaption|header|footer)\b[^>]*>/i', ' ', $html );
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );

		$headings = array();
		if ( preg_match_all( '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $html, $hm, PREG_SET_ORDER ) ) {
			foreach ( $hm as $h ) {
				$headings[] = array(
					'level' => (int) $h[1],
					'text'  => trim( html_entity_decode( wp_strip_all_tags( $h[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
				);
			}
		}

		$adapter  = Digispot_Builder_Registry::instance()->for_post( $post_id );
		$editable = $adapter instanceof Digispot_Builder_Adapter_Core && $adapter->can_write();
		$raw      = (string) $post->post_content;
		$out      = array(
			'post_id'      => $post_id,
			'title'        => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'url'          => (string) get_permalink( $post ),
			'status'       => $post->post_status,
			'modified'     => $post->post_modified_gmt,
			'builder'      => array(
				'id'       => $adapter->id(),
				'label'    => $adapter->label(),
				'editable' => $editable,
				'note'     => $editable ? '' : (string) $adapter->readonly_reason(),
			),
			'word_count'   => str_word_count( $text ),
			'text'         => $text,
			'headings'     => $headings,
			'sentences'    => array_values( Digispot_Link_Text::sentences( Digispot_Link_Text::paragraphs( $html ) ) ),
			'content_hash' => md5( $raw ),
			'raw_content'  => null,
		);
		if ( $editable ) {
			if ( strlen( $raw ) <= self::MAX_RAW ) {
				$out['raw_content'] = $raw;
				$out['uses_blocks'] = function_exists( 'has_blocks' ) && has_blocks( $raw );
				$unsafe             = Digispot_Content_Change_Check::unsafe_tags( $raw );
				if ( $unsafe ) {
					$out['raw_note'] = 'This page contains embedded code (<' . implode( '>, <', $unsafe ) . '>) that update-post-content cannot keep, so it refuses to replace this page. Change it with the smaller tools (update-page-seo, add-internal-link, update-internal-link, set-content-image-alt).';
				}
			} else {
				$out['raw_note'] = 'The stored content is too long to return in full; change it with the smaller tools (add-internal-link, update-internal-link, set-content-image-alt).';
			}
		}
		return $out;
	}

	/**
	 * The images the Images & Media check counts on a page, each with the
	 * tool that can fix its alt text.
	 */
	public static function page_images( int $post_id ) {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-base.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/checkers/content/class-checker-images.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-fix-executor.php';

		$result   = ( new Digispot_Checker_Images() )->check( $post_id );
		$data     = is_array( $result['data'] ?? null ) ? $result['data'] : array();
		$adapter  = Digispot_Builder_Registry::instance()->for_post( $post_id );
		$editable = $adapter instanceof Digispot_Builder_Adapter_Core && $adapter->can_write();
		$raw      = (string) get_post_field( 'post_content', $post_id, 'raw' );

		$images  = array();
		$missing = 0;
		foreach ( (array) ( $data['images'] ?? array() ) as $img ) {
			$src        = (string) ( $img['src'] ?? '' );
			$alt        = trim( html_entity_decode( (string) ( $img['alt'] ?? '' ), ENT_QUOTES, 'UTF-8' ) );
			$library    = trim( (string) ( $img['wp_alt'] ?? '' ) );
			$decorative = ! empty( $img['decorative'] );
			$has_alt    = '' !== $alt || $decorative || '' !== $library;
			$in_content = '' !== $src && ( false !== strpos( $raw, $src ) || false !== strpos( $raw, esc_attr( $src ) ) );
			$fix_with   = 'none';
			if ( ! empty( $img['attachment_id'] ) ) {
				$fix_with = 'set-image-alt';
			} elseif ( $in_content && $editable ) {
				$fix_with = 'set-content-image-alt';
			}
			if ( ! $has_alt ) {
				++$missing;
			}
			$images[] = array(
				'src'           => $src,
				'alt'           => $alt,
				'library_alt'   => $library,
				'decorative'    => $decorative,
				'missing_alt'   => ! $has_alt,
				'attachment_id' => ! empty( $img['attachment_id'] ) ? (int) $img['attachment_id'] : null,
				'in_content'    => $in_content,
				'fix_with'      => $fix_with,
			);
		}
		return array(
			'post_id'          => $post_id,
			'audit_message'    => (string) ( $result['message'] ?? '' ),
			'image_count'      => count( $images ),
			'missing_alt'      => $missing,
			'has_featured'     => ! empty( $data['featured_image'] ),
			'background_count' => (int) ( $data['background_image_count'] ?? 0 ),
			'images'           => $images,
			'note'             => 'fix_with none: the image is printed by the theme, a widget or a block that builds its own markup, so change its alt there.',
		);
	}

	public static function get_site_seo_settings() {
		if ( ! class_exists( 'Digispot_Template_Store' ) ) {
			return array( 'unavailable' => 'Titles & meta is switched off on this site.' );
		}
		$types = array();
		foreach ( Digispot_Template_Store::objects() as $object ) {
			$saved = Digispot_Template_Store::get( $object['id'] );
			if ( $saved ) {
				$types[ $object['id'] ] = $saved + array( 'label' => $object['label'] );
			}
		}
		return array(
			'separator'       => Digispot_Template_Store::separator(),
			'separators'      => Digispot_Template_Store::SEPARATORS,
			'types'           => $types,
			'page_type_ids'   => wp_list_pluck( Digispot_Template_Store::objects(), 'id' ),
		);
	}
}
