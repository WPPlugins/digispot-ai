/**
 * One-line, plain-language explanation of each audit checker — what the
 * issue means and why it matters. Shown beside issue rows so a user seeing
 * "Canonical URL · 5 pages" knows what that check is about without opening it.
 *
 * Keyed by checker id (Digispot_Checker_*::$id). Keep each line short and
 * static; the per-page finding message carries the specifics.
 */
import { __ } from '@wordpress/i18n';
export const CHECKER_DESCRIPTIONS: Record<string, string> = {
  // SEO basics
  meta_title: __('The title shown in search results — missing, too long or too short titles get rewritten or cut off.', 'digispot-ai'),
  meta_description: __('The snippet under your search result — a clear 120–160 character summary earns more clicks.', 'digispot-ai'),
  focus_keyword: __('The main search phrase this page should rank for — set it and use it in the title, description and content.', 'digispot-ai'),
  keyword_usage: __('Whether the focus keyword appears where it counts: first paragraph, headings and URL.', 'digispot-ai'),
  keyword_density: __('How often the focus keyword appears — too rare looks off-topic, too often looks like stuffing.', 'digispot-ai'),
  keyword_cannibalization: __('Several pages target the same keyword and compete with each other instead of one ranking well.', 'digispot-ai'),
  duplicate_meta: __('The same title or description is reused on other pages, so search engines can’t tell them apart.', 'digispot-ai'),
  canonical_url: __('Tells search engines which URL is the main version of this page — wrong or missing canonicals split rankings.', 'digispot-ai'),
  meta_robots: __('The noindex/nofollow tag — a page marked noindex will not appear in search results.', 'digispot-ai'),
  indexability: __('Contradicting signals — e.g. a noindex page still in the sitemap, or a canonical pointing at a dead or noindexed URL.', 'digispot-ai'),
  url_structure: __('Short, lowercase, descriptive URLs are easier to read, share and rank.', 'digispot-ai'),
  orphan_page: __('No other page on your site links here, so search engines and visitors struggle to find it.', 'digispot-ai'),
  title_tips: __('Optional ideas (numbers, power words, brackets) that tend to lift click-through from search.', 'digispot-ai'),
  trust_pages: __('About and Contact pages show visitors, Google and AI engines that a real business stands behind the site.', 'digispot-ai'),
  fresh_install_leftovers: __('Default tagline, “Hello world!” post or “Sample Page” still live — signs of an unfinished site.', 'digispot-ai'),

  // Content
  h1_tag: __('The main on-page heading — every page needs one that says what the page is about.', 'digispot-ai'),
  heading_structure: __('Headings should nest in order (H1 → H2 → H3) so readers and search engines can follow the outline.', 'digispot-ai'),
  word_count: __('Very thin pages rarely rank — enough content to fully answer the visitor’s question.', 'digispot-ai'),
  internal_links: __('Links to your other pages help visitors keep reading and pass ranking strength around the site.', 'digispot-ai'),
  external_links: __('Links out to trusted sources add credibility; untrusted ones should be nofollow.', 'digispot-ai'),
  images: __('Images need alt text, sensible file sizes and dimensions for accessibility and image search.', 'digispot-ai'),
  table_of_contents: __('Long articles are easier to scan with a table of contents and can earn “jump to” links in search.', 'digispot-ai'),
  broken_links: __('Links on this page that lead to missing pages — they frustrate visitors and waste crawl budget.', 'digispot-ai'),

  // Readability
  flesch_reading_ease: __('How easy the text is to read — aim for plain language most visitors can follow.', 'digispot-ai'),
  sentence_length: __('Very long sentences are hard to follow — mix in shorter ones.', 'digispot-ai'),
  paragraph_length: __('Long paragraphs are hard to read on screens, especially on mobile.', 'digispot-ai'),
  passive_voice: __('Too much passive voice reads as vague — active sentences are clearer.', 'digispot-ai'),
  transition_words: __('Words like “however” and “because” connect ideas so the content flows.', 'digispot-ai'),
  subheading_distribution: __('Long stretches of text without a subheading are hard to scan.', 'digispot-ai'),

  // Schema / structured data
  schema_markup: __('Structured data that helps search engines understand the page and show rich results.', 'digispot-ai'),
  schema_completeness: __('Recommended schema fields (dates, ratings, profiles) that make rich results more likely.', 'digispot-ai'),
  schema_fit: __('The schema type doesn’t match what the page is — e.g. a post should use Article, a product Product.', 'digispot-ai'),
  schema_conflicts: __('Two plugins output competing schema for the same thing, which confuses search engines.', 'digispot-ai'),
  breadcrumb_schema: __('Breadcrumb markup lets Google show the page’s path in search results instead of a raw URL.', 'digispot-ai'),
  organization_schema: __('Your homepage should describe the business (name, logo, social profiles) for Google and AI engines.', 'digispot-ai'),

  // AEO (answer engines)
  faq_consistency: __('Visible FAQs need matching FAQ schema (and vice versa) — mismatches are ignored or penalised.', 'digispot-ai'),
  direct_answers: __('Question headings followed by a short, direct answer are what win featured snippets and AI answers.', 'digispot-ai'),
  definition_intro: __('“What is…” pages should open with a plain one-sentence definition that AI engines can quote.', 'digispot-ai'),
  structured_content: __('Steps, guides and comparisons work better as lists or tables — for readers and AI answers.', 'digispot-ai'),
  author_date_visible: __('A visible author and last-updated date help readers and AI engines trust the content.', 'digispot-ai'),

  // GEO (AI search)
  ai_crawler_access: __('Whether AI bots (ChatGPT, Claude, Perplexity, Google AI) are allowed to read your site.', 'digispot-ai'),
  ai_crawler_visits: __('Whether AI crawlers have actually visited your site in the last 30 days.', 'digispot-ai'),
  citable_content: __('Facts and figures backed by a source link are what AI answer engines prefer to cite.', 'digispot-ai'),
  content_freshness: __('Time-sensitive content not updated in over a year looks stale to readers and AI engines.', 'digispot-ai'),
  entity_clarity: __('A clearly named author and organization help AI engines know who published this.', 'digispot-ai'),
  llms_txt_site: 'llms.txt is a curated index of your site for AI tools — turn it on and configure it.',
  llms_txt_page: __('Whether this page is listed in your llms.txt so AI tools can find it.', 'digispot-ai'),
  server_rendered_content: __('Content that only appears via JavaScript is invisible to most AI crawlers.', 'digispot-ai'),

  // Local
  local_nap_match: __('Name, address and phone on the page should match your business record exactly.', 'digispot-ai'),
  local_schema_completeness: __('Local business schema needs address, hours, phone and map location to appear in local results.', 'digispot-ai'),
  location_duplicates: __('Location pages that are near copies of each other look like duplicate content.', 'digispot-ai'),
  click_to_call: __('A tappable phone link turns a mobile visitor into a call in one tap.', 'digispot-ai'),

  // Performance
  core_web_vitals: __('Google’s real-world speed and stability scores (loading, responsiveness, layout shift).', 'digispot-ai'),
  page_speed: __('Quick hints from the page’s HTML that often slow loading down.', 'digispot-ai'),
  response_time: __('How fast your server starts sending the page — slow servers hurt every other speed metric.', 'digispot-ai'),
  image_delivery: __('Modern formats, set dimensions and lazy-loading keep images fast and stop layout jumps.', 'digispot-ai'),

  // Social
  og_tags: __('Open Graph tags control the title, text and image shown when the page is shared on social media.', 'digispot-ai'),
  og_image_quality: __('Share images should be 1200×630 or larger, or they get cropped or blurred.', 'digispot-ai'),
  twitter_cards: __('Tags that control how the page looks when shared on X (Twitter).', 'digispot-ai'),

  // Technical / site health
  https: __('Your site should load securely over HTTPS — browsers warn visitors otherwise.', 'digispot-ai'),
  ssl_certificate: __('Your security certificate is expired or about to expire.', 'digispot-ai'),
  www_consistency: 'www and non-www, http and https versions should all redirect to one address.',
  sitemap: __('An XML sitemap lists your pages so search engines find and index them faster.', 'digispot-ai'),
  robots_txt: 'robots.txt tells crawlers what to skip — it must not block your site or its CSS/JS.',
  search_visibility: __('WordPress is set to discourage search engines — nothing on the site will be indexed.', 'digispot-ai'),
  homepage_indexable: __('Your homepage is being served with noindex, so it won’t appear in search.', 'digispot-ai'),
  permalink_structure: __('Plain “?p=123” URLs carry no keywords — switch to readable permalinks.', 'digispot-ai'),
  redirect_health: __('Redirect chains, loops and unredirected 404s waste crawl budget and lose link value.', 'digispot-ai'),
  mobile_friendly: __('The viewport tag is required for the page to lay out properly on phones.', 'digispot-ai'),
  analytics_setup: __('Which analytics and tracking tools are installed, so you can measure results.', 'digispot-ai'),
  search_console: __('Connecting Google Search Console shows the searches and clicks your pages get.', 'digispot-ai'),
  directory_listing: __('Your uploads folder can be browsed publicly, exposing every file in it.', 'digispot-ai'),
  software_updates: __('Outdated WordPress, plugins or themes are a security risk — a hacked site gets deindexed.', 'digispot-ai'),
};

export function checkerDescription(checkerId: string): string | undefined {
  return CHECKER_DESCRIPTIONS[checkerId];
}
