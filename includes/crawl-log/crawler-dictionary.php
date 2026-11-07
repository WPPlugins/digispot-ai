<?php
/**
 * Shared crawler dictionary.
 *
 * Single source of truth for the user-agent → bot mapping used by the crawl
 * log, crawl cleanup, fake-crawler protection and the AI-crawler audit check.
 * Keeping it here means a newly-tracked crawler is added once.
 *
 * Each entry: id, name, ua (substring matched case-insensitively against the
 * request User-Agent), category (search/social/ai/seo/archive), and a `verify`
 * hint telling the verifier how to confirm the bot is genuine:
 *   - a range-set id from digispot_ip_range_sources() (google, bing, openai_gptbot…)
 *     → the IP must sit inside that vendor's published CIDR list;
 *   - `asn:<number>` → the IP must be announced by that network (vendors such as
 *     Meta document ASN verification instead of publishing ranges);
 *   - `dns` → reverse + forward DNS against the vendor's hostnames;
 *   - `none` → no public verification method, the UA is accepted as claimed.
 *
 * Matching is a plain case-insensitive substring test — fast and allocation-free
 * on the request path (see Digispot_Crawl_Logger::match_crawler).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

/**
 * The canonical crawler list.
 *
 * The first matching token wins, so a token that contains another one comes
 * first (Applebot-Extended before Applebot). Most tokens are distinct
 * (Google-Extended, OAI-SearchBot), but narrower ones stay early by habit.
 *
 * @return array<int, array{id:string,name:string,ua:string,category:string,verify:string}>
 */
function digispot_crawler_dictionary() {
    static $cache = null;
    if ( null !== $cache ) {
        return $cache;
    }

    $cache = array(
        // --- Search engines ---------------------------------------------------
        // Google: Googlebot and the other common / special-case crawlers verify
        // against those two lists only; user-triggered fetchers have their own.
        array( 'id' => 'googlebot',    'name' => 'Googlebot',                   'ua' => 'Googlebot',          'category' => 'search',  'verify' => 'google' ),
        array( 'id' => 'googleother',  'name' => 'GoogleOther',                 'ua' => 'GoogleOther',        'category' => 'search',  'verify' => 'google' ),
        array( 'id' => 'googleinspectiontool', 'name' => 'Google-InspectionTool', 'ua' => 'Google-InspectionTool', 'category' => 'search', 'verify' => 'google' ),
        array( 'id' => 'storebotgoogle', 'name' => 'Storebot-Google',           'ua' => 'Storebot-Google',    'category' => 'search',  'verify' => 'google' ),
        array( 'id' => 'adsbotgoogle', 'name' => 'AdsBot-Google',               'ua' => 'AdsBot-Google',      'category' => 'search',  'verify' => 'google' ),
        array( 'id' => 'mediapartnersgoogle', 'name' => 'Mediapartners-Google', 'ua' => 'Mediapartners-Google', 'category' => 'search', 'verify' => 'google' ),
        array( 'id' => 'feedfetchergoogle', 'name' => 'FeedFetcher-Google',     'ua' => 'FeedFetcher-Google', 'category' => 'search',  'verify' => 'google_fetchers' ),
        array( 'id' => 'googlesiteverification', 'name' => 'Google-Site-Verification', 'ua' => 'Google-Site-Verification', 'category' => 'search', 'verify' => 'google_fetchers' ),
        array( 'id' => 'bingbot',      'name' => 'Bingbot',                     'ua' => 'bingbot',            'category' => 'search',  'verify' => 'bing' ),
        array( 'id' => 'duckduckbot',  'name' => 'DuckDuckBot',                 'ua' => 'DuckDuckBot',        'category' => 'search',  'verify' => 'duckduckbot' ),
        // Applebot-Extended first: "Applebot" is a substring of it.
        array( 'id' => 'appleboteextended','name' => 'Applebot-Extended',       'ua' => 'Applebot-Extended',  'category' => 'ai',      'verify' => 'applebot' ),
        array( 'id' => 'applebot',     'name' => 'Applebot',                    'ua' => 'Applebot',           'category' => 'search',  'verify' => 'applebot' ),
        array( 'id' => 'yandexbot',    'name' => 'YandexBot',                   'ua' => 'YandexBot',          'category' => 'search',  'verify' => 'dns' ),
        array( 'id' => 'baiduspider',  'name' => 'Baiduspider',                 'ua' => 'Baiduspider',        'category' => 'search',  'verify' => 'dns' ),

        // --- Social ----------------------------------------------------------
        array( 'id' => 'facebookbot',  'name' => 'Facebook/Instagram/WhatsApp', 'ua' => 'facebookexternalhit', 'category' => 'social', 'verify' => 'asn:32934' ),
        array( 'id' => 'twitterbot',   'name' => 'Twitter/X',                   'ua' => 'Twitterbot',         'category' => 'social',  'verify' => 'none' ),
        array( 'id' => 'linkedinbot',  'name' => 'LinkedIn',                    'ua' => 'LinkedInBot',        'category' => 'social',  'verify' => 'none' ),

        // --- AI crawlers -----------------------------------------------------
        // Google-Extended and Applebot-Extended are robots.txt tokens (AI training opt-outs), kept
        // for the robots.txt manager; requests themselves arrive as Googlebot / Applebot.
        array( 'id' => 'gptbot',           'name' => 'GPTBot',             'ua' => 'GPTBot',             'category' => 'ai', 'verify' => 'openai_gptbot' ),
        array( 'id' => 'oaisearchbot',     'name' => 'OAI-SearchBot',      'ua' => 'OAI-SearchBot',      'category' => 'ai', 'verify' => 'openai_searchbot' ),
        array( 'id' => 'chatgptuser',      'name' => 'ChatGPT-User',       'ua' => 'ChatGPT-User',       'category' => 'ai', 'verify' => 'openai_chatgpt_user' ),
        array( 'id' => 'claudebot',        'name' => 'ClaudeBot',          'ua' => 'ClaudeBot',          'category' => 'ai', 'verify' => 'anthropic' ),
        array( 'id' => 'claudeuser',       'name' => 'Claude-User',        'ua' => 'Claude-User',        'category' => 'ai', 'verify' => 'anthropic' ),
        array( 'id' => 'claudesearchbot',  'name' => 'Claude-SearchBot',   'ua' => 'Claude-SearchBot',   'category' => 'ai', 'verify' => 'anthropic' ),
        array( 'id' => 'bytespider',       'name' => 'Bytespider (ByteDance)', 'ua' => 'Bytespider',       'category' => 'ai', 'verify' => 'none' ),
        array( 'id' => 'googleextended',   'name' => 'Google-Extended',    'ua' => 'Google-Extended',    'category' => 'ai', 'verify' => 'google' ),
        array( 'id' => 'googlecloudvertexbot', 'name' => 'Google-CloudVertexBot', 'ua' => 'Google-CloudVertexBot', 'category' => 'ai', 'verify' => 'google' ),
        array( 'id' => 'googleagent',      'name' => 'Google-Agent',       'ua' => 'Google-Agent',       'category' => 'ai', 'verify' => 'google_agents' ),
        array( 'id' => 'googlenotebooklm', 'name' => 'Google-NotebookLM',  'ua' => 'Google-NotebookLM',  'category' => 'ai', 'verify' => 'google_fetchers' ),
        array( 'id' => 'metaexternalagent','name' => 'Meta-ExternalAgent', 'ua' => 'meta-externalagent', 'category' => 'ai', 'verify' => 'asn:32934' ),
        array( 'id' => 'metaexternalfetcher', 'name' => 'Meta-ExternalFetcher', 'ua' => 'meta-externalfetcher', 'category' => 'ai', 'verify' => 'asn:32934' ),
        array( 'id' => 'amazonbot',        'name' => 'Amazonbot',          'ua' => 'Amazonbot',          'category' => 'ai', 'verify' => 'dns' ),
        array( 'id' => 'duckassistbot',    'name' => 'DuckAssistBot',      'ua' => 'DuckAssistBot',      'category' => 'ai', 'verify' => 'duckassistbot' ),
        array( 'id' => 'ccbot',            'name' => 'CCBot',              'ua' => 'CCBot',              'category' => 'ai', 'verify' => 'ccbot' ),
        array( 'id' => 'perplexitybot',    'name' => 'PerplexityBot',      'ua' => 'PerplexityBot',      'category' => 'ai', 'verify' => 'perplexity_bot' ),
        array( 'id' => 'perplexityuser',   'name' => 'Perplexity-User',    'ua' => 'Perplexity-User',    'category' => 'ai', 'verify' => 'perplexity_user' ),
        array( 'id' => 'mistraluser',      'name' => 'MistralAI-User',     'ua' => 'MistralAI-User',     'category' => 'ai', 'verify' => 'mistral_user' ),

        // --- SEO tools -------------------------------------------------------
        array( 'id' => 'ahrefsbot',    'name' => 'AhrefsBot',  'ua' => 'AhrefsBot',  'category' => 'seo',     'verify' => 'ahrefs' ),
        array( 'id' => 'semrushbot',   'name' => 'SemrushBot', 'ua' => 'SemrushBot', 'category' => 'seo',     'verify' => 'none' ),

        // --- Archive ---------------------------------------------------------
        array( 'id' => 'waybackbot',   'name' => 'Internet Archive', 'ua' => 'ia_archiver', 'category' => 'archive', 'verify' => 'none' ),
    );

    return $cache;
}

/**
 * Published crawler IP-range lists — the documented "where genuine crawlers come
 * from" registry. Every entry is a vendor-hosted JSON file in the shared
 * {prefixes:[{ipv4Prefix|ipv6Prefix}]} shape, fetched daily by
 * Digispot_Crawl_Cron::refresh_ranges() into the digispot_crawl_ip_ranges option.
 *
 * `set` groups lists that verify the same bots (a dictionary `verify` hint names
 * a set); `label` names the specific list so the IP insight can say *which*
 * Google crawler range an address sits in, not just "Google".
 *
 * @return array<string, array{set:string, operator:string, label:string, url:string, docs:string}>
 */
function digispot_ip_range_sources() {
    static $cache = null;
    if ( null !== $cache ) {
        return $cache;
    }

    $google_docs = 'https://developers.google.com/crawling/ipranges';
    $openai_docs = 'https://platform.openai.com/docs/bots';
    $pplx_docs   = 'https://docs.perplexity.ai/guides/bots';

    $cache = array(
        'google_googlebot'     => array( 'set' => 'google', 'operator' => 'Google', 'label' => 'Googlebot (common crawlers)', 'url' => 'https://developers.google.com/static/crawling/ipranges/common-crawlers.json', 'docs' => $google_docs ),
        'google_special'       => array( 'set' => 'google', 'operator' => 'Google', 'label' => 'Google special-case crawlers', 'url' => 'https://developers.google.com/static/crawling/ipranges/special-crawlers.json', 'docs' => $google_docs ),
        'google_user_fetchers' => array( 'set' => 'google_fetchers', 'operator' => 'Google', 'label' => 'Google user-triggered fetchers', 'url' => 'https://developers.google.com/static/crawling/ipranges/user-triggered-fetchers.json', 'docs' => $google_docs ),
        'google_user_fetchers_google' => array( 'set' => 'google_fetchers', 'operator' => 'Google', 'label' => 'Google user-triggered fetchers (Google-owned)', 'url' => 'https://developers.google.com/static/crawling/ipranges/user-triggered-fetchers-google.json', 'docs' => $google_docs ),
        'google_user_agents'   => array( 'set' => 'google_agents', 'operator' => 'Google', 'label' => 'Google user-triggered agents', 'url' => 'https://developers.google.com/static/crawling/ipranges/user-triggered-agents.json', 'docs' => $google_docs ),
        'bing'                 => array( 'set' => 'bing', 'operator' => 'Microsoft', 'label' => 'Bingbot', 'url' => 'https://www.bing.com/toolbox/bingbot.json', 'docs' => 'https://www.bing.com/webmasters/help/how-to-verify-bingbot-3905dc26' ),
        'openai_gptbot'        => array( 'set' => 'openai_gptbot', 'operator' => 'OpenAI', 'label' => 'GPTBot', 'url' => 'https://openai.com/gptbot.json', 'docs' => $openai_docs ),
        'openai_searchbot'     => array( 'set' => 'openai_searchbot', 'operator' => 'OpenAI', 'label' => 'OAI-SearchBot', 'url' => 'https://openai.com/searchbot.json', 'docs' => $openai_docs ),
        'openai_chatgpt_user'  => array( 'set' => 'openai_chatgpt_user', 'operator' => 'OpenAI', 'label' => 'ChatGPT-User', 'url' => 'https://openai.com/chatgpt-user.json', 'docs' => $openai_docs ),
        'perplexity_bot'       => array( 'set' => 'perplexity_bot', 'operator' => 'Perplexity', 'label' => 'PerplexityBot', 'url' => 'https://www.perplexity.ai/perplexitybot.json', 'docs' => $pplx_docs ),
        'perplexity_user'      => array( 'set' => 'perplexity_user', 'operator' => 'Perplexity', 'label' => 'Perplexity-User', 'url' => 'https://www.perplexity.ai/perplexity-user.json', 'docs' => $pplx_docs ),
        'applebot'             => array( 'set' => 'applebot', 'operator' => 'Apple', 'label' => 'Applebot', 'url' => 'https://search.developer.apple.com/applebot.json', 'docs' => 'https://support.apple.com/en-us/119829' ),
        'duckduckbot'          => array( 'set' => 'duckduckbot', 'operator' => 'DuckDuckGo', 'label' => 'DuckDuckBot', 'url' => 'https://duckduckgo.com/duckduckbot.json', 'docs' => 'https://duckduckgo.com/duckduckgo-help-pages/results/duckduckbot' ),
        'duckassistbot'        => array( 'set' => 'duckassistbot', 'operator' => 'DuckDuckGo', 'label' => 'DuckAssistBot', 'url' => 'https://duckduckgo.com/duckassistbot.json', 'docs' => 'https://duckduckgo.com/duckduckgo-help-pages/results/duckassistbot' ),
        'ccbot'                => array( 'set' => 'ccbot', 'operator' => 'Common Crawl', 'label' => 'CCBot', 'url' => 'https://index.commoncrawl.org/ccbot.json', 'docs' => 'https://commoncrawl.org/ccbot' ),
        'anthropic'            => array( 'set' => 'anthropic', 'operator' => 'Anthropic', 'label' => 'ClaudeBot, Claude-User, Claude-SearchBot', 'url' => 'https://claude.com/crawling/bots.json', 'docs' => 'https://support.claude.com/en/articles/8896518' ),
        'ahrefs'               => array( 'set' => 'ahrefs', 'operator' => 'Ahrefs', 'label' => 'AhrefsBot', 'url' => 'https://api.ahrefs.com/v3/public/crawler-ip-ranges', 'docs' => 'https://help.ahrefs.com/en/articles/78658-what-is-the-list-of-your-ip-ranges' ),
        'mistral_user'         => array( 'set' => 'mistral_user', 'operator' => 'Mistral AI', 'label' => 'MistralAI-User', 'url' => 'https://mistral.ai/mistralai-user-ips.json', 'docs' => 'https://docs.mistral.ai/robots' ),
    );

    return $cache;
}

/**
 * Well-known cloud / hosting networks (ASN → provider). A crawler UA arriving
 * from one of these without matching its vendor's published ranges is almost
 * always a scraper renting a server — the single most useful origin hint after
 * "is it in the official list". Numbers confirmed against Team Cymru's AS names.
 *
 * @return array<int, string>
 */
function digispot_hosting_asns() {
    return array(
        16509  => 'Amazon Web Services',
        14618  => 'Amazon Web Services',
        396982 => 'Google Cloud',
        8075   => 'Microsoft (Azure)',
        31898  => 'Oracle Cloud',
        45102  => 'Alibaba Cloud',
        132203 => 'Tencent Cloud',
        14061  => 'DigitalOcean',
        16276  => 'OVHcloud',
        24940  => 'Hetzner',
        63949  => 'Akamai / Linode',
        20473  => 'Vultr',
        51167  => 'Contabo',
        36352  => 'ColoCrossing',
        212238 => 'Datacamp',
        9009   => 'M247',
        13335  => 'Cloudflare',
    );
}

/**
 * Case-insensitive substring match of a user agent against the dictionary.
 * Shared by the crawl log and crawl cleanup (which counts only crawler hits).
 *
 * @param string $ua Raw User-Agent header.
 * @return array|null Matched crawler entry, or null.
 */
function digispot_match_crawler( string $ua ): ?array {
    if ( '' === $ua ) {
        return null;
    }
    foreach ( digispot_crawler_dictionary() as $crawler ) {
        if ( false !== stripos( $ua, $crawler['ua'] ) ) {
            return $crawler;
        }
    }
    return null;
}

/**
 * Set of bot ids considered "AI crawlers" — used by stats to break out AI
 * traffic, which ties into the robots/llms.txt AI-controls story.
 *
 * @return array<int,string>
 */
function digispot_crawler_ai_ids() {
    $out = array();
    foreach ( digispot_crawler_dictionary() as $c ) {
        if ( 'ai' === $c['category'] ) {
            $out[] = $c['id'];
        }
    }
    return $out;
}

/**
 * AI-platform referral map — the other side of the AI story from the crawler
 * dictionary above. The dictionary tracks bots *crawling* the site; this map
 * identifies *humans arriving* from an AI answer engine (referrer/UTM host),
 * closing the loop: AI crawled you → a person clicked through from an AI answer.
 *
 * Keyed by platform id. `hosts` are referrer hostnames (www. stripped, lowered)
 * that map to the platform; `utm` are substrings matched against utm_source;
 * `color` is the brand hex used by the dashboard drill-down cards.
 *
 * @return array<string, array{label:string, color:string, hosts:array<int,string>, utm:array<int,string>}>
 */
function digispot_referral_platforms() {
    static $cache = null;
    if ( null !== $cache ) {
        return $cache;
    }

    $cache = array(
        'chatgpt'    => array(
            'label' => 'ChatGPT',
            'color' => '#10A37F',
            'hosts' => array( 'chatgpt.com', 'chat.openai.com' ), // Not openai.com: its blog and docs are not ChatGPT answers.
            'utm'   => array( 'chatgpt', 'openai' ),
        ),
        'claude'     => array(
            'label' => 'Claude',
            'color' => '#D97757',
            'hosts' => array( 'claude.ai' ),
            'utm'   => array( 'claude', 'anthropic' ),
        ),
        'perplexity' => array(
            'label' => 'Perplexity',
            'color' => '#1FB6D0',
            'hosts' => array( 'perplexity.ai' ),
            'utm'   => array( 'perplexity' ),
        ),
        'gemini'     => array(
            'label' => 'Gemini',
            'color' => '#4285F4',
            'hosts' => array( 'gemini.google.com', 'bard.google.com' ),
            'utm'   => array( 'gemini', 'bard' ),
        ),
        'copilot'    => array(
            'label' => 'Copilot',
            'color' => '#0078D4',
            'hosts' => array( 'copilot.microsoft.com', 'copilot.cloud.microsoft', 'm365.cloud.microsoft' ),
            'utm'   => array( 'copilot' ),
        ),
        'google_ai'  => array(
            'label' => 'Google AI Mode',
            'color' => '#EA4335',
            'hosts' => array(), // only via udm=50 on a google referrer — see the detector
            'utm'   => array(),
        ),
        'other_ai'   => array(
            'label' => 'Other AI',
            'color' => '#6B7280',
            'hosts' => array( 'you.com', 'search.brave.com', 'kagi.com', 'chat.deepseek.com', 'grok.com', 'meta.ai', 'chat.mistral.ai' ),
            'utm'   => array( 'you.com', 'brave', 'kagi', 'deepseek', 'grok', 'mistral' ),
        ),
    );

    return $cache;
}
