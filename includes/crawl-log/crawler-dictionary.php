<?php
/**
 * Shared crawler dictionary.
 *
 * Single source of truth for the user-agent → bot mapping used by BOTH the
 * robots.txt manager and the crawl-log module. Keeping it here (instead of
 * duplicating the list) means a newly-tracked crawler is added once.
 *
 * Each entry: id, name, ua (substring matched case-insensitively against the
 * request User-Agent), category (search/social/ai/seo/archive), and an optional
 * `verify` hint telling the verifier which IP-range/reverse-DNS provider backs
 * this bot (google | bing | dns | none).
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
 * Ordered most-specific-first within a vendor where it matters (e.g. the
 * Google-Extended / OAI-SearchBot tokens are distinct UAs, not substrings of
 * each other, so order is not load-bearing — but we keep narrower tokens early
 * as a defensive habit).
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
        array( 'id' => 'googlebot',    'name' => 'Googlebot',                   'ua' => 'Googlebot',          'category' => 'search',  'verify' => 'google' ),
        array( 'id' => 'bingbot',      'name' => 'Bingbot',                     'ua' => 'bingbot',            'category' => 'search',  'verify' => 'bing' ),
        array( 'id' => 'duckduckbot',  'name' => 'DuckDuckBot',                 'ua' => 'DuckDuckBot',        'category' => 'search',  'verify' => 'dns' ),
        array( 'id' => 'applebot',     'name' => 'Applebot',                    'ua' => 'Applebot',           'category' => 'search',  'verify' => 'dns' ),
        array( 'id' => 'yandexbot',    'name' => 'YandexBot',                   'ua' => 'YandexBot',          'category' => 'search',  'verify' => 'dns' ),

        // --- Social ----------------------------------------------------------
        array( 'id' => 'facebookbot',  'name' => 'Facebook/Instagram/WhatsApp', 'ua' => 'facebookexternalhit', 'category' => 'social', 'verify' => 'none' ),
        array( 'id' => 'twitterbot',   'name' => 'Twitter/X',                   'ua' => 'Twitterbot',         'category' => 'social',  'verify' => 'none' ),
        array( 'id' => 'linkedinbot',  'name' => 'LinkedIn',                    'ua' => 'LinkedInBot',        'category' => 'social',  'verify' => 'none' ),
        array( 'id' => 'bytespider',   'name' => 'TikTok/ByteDance',            'ua' => 'Bytespider',         'category' => 'social',  'verify' => 'none' ),

        // --- AI crawlers -----------------------------------------------------
        // Google-Extended (Gemini training) is verified by Google's ranges too.
        array( 'id' => 'gptbot',           'name' => 'GPTBot',             'ua' => 'GPTBot',             'category' => 'ai', 'verify' => 'none' ),
        array( 'id' => 'oaisearchbot',     'name' => 'OAI-SearchBot',      'ua' => 'OAI-SearchBot',      'category' => 'ai', 'verify' => 'none' ),
        array( 'id' => 'chatgptuser',      'name' => 'ChatGPT-User',       'ua' => 'ChatGPT-User',       'category' => 'ai', 'verify' => 'none' ),
        array( 'id' => 'claudebot',        'name' => 'ClaudeBot',          'ua' => 'ClaudeBot',          'category' => 'ai', 'verify' => 'none' ),
        array( 'id' => 'claudeuser',       'name' => 'Claude-User',        'ua' => 'Claude-User',        'category' => 'ai', 'verify' => 'none' ),
        array( 'id' => 'googleextended',   'name' => 'Google-Extended',    'ua' => 'Google-Extended',    'category' => 'ai', 'verify' => 'google' ),
        array( 'id' => 'appleboteextended','name' => 'Applebot-Extended',  'ua' => 'Applebot-Extended',  'category' => 'ai', 'verify' => 'dns' ),
        array( 'id' => 'metaexternalagent','name' => 'Meta-ExternalAgent', 'ua' => 'meta-externalagent', 'category' => 'ai', 'verify' => 'none' ),
        array( 'id' => 'ccbot',            'name' => 'CCBot',              'ua' => 'CCBot',              'category' => 'ai', 'verify' => 'none' ),
        array( 'id' => 'perplexitybot',    'name' => 'PerplexityBot',      'ua' => 'PerplexityBot',      'category' => 'ai', 'verify' => 'none' ),

        // --- SEO tools -------------------------------------------------------
        array( 'id' => 'ahrefsbot',    'name' => 'AhrefsBot',  'ua' => 'AhrefsBot',  'category' => 'seo',     'verify' => 'none' ),
        array( 'id' => 'semrushbot',   'name' => 'SemrushBot', 'ua' => 'SemrushBot', 'category' => 'seo',     'verify' => 'none' ),

        // --- Archive ---------------------------------------------------------
        array( 'id' => 'waybackbot',   'name' => 'Internet Archive', 'ua' => 'ia_archiver', 'category' => 'archive', 'verify' => 'none' ),
    );

    return $cache;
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
            'hosts' => array( 'chatgpt.com', 'chat.openai.com', 'openai.com' ),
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
            'hosts' => array( 'copilot.microsoft.com' ),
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
            'hosts' => array( 'you.com', 'search.brave.com', 'kagi.com' ),
            'utm'   => array( 'you.com', 'brave', 'kagi' ),
        ),
    );

    return $cache;
}
