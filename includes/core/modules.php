<?php
/**
 * Built-in module definitions.
 *
 * These wrap already-loaded features as registry modules so the Modules screen
 * can toggle them. They are intentionally thin: the underlying feature code is
 * still required/loaded in class-digispot-ai.php as before. When a module is
 * disabled, its register() is skipped — feature authors progressively move the
 * actual hook-wiring into register() in later tasks.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

/**
 * Core module — always on, cannot be disabled. Represents the base plugin
 * (admin UI, REST surface) that everything else builds upon.
 */
class Digispot_Core_Module extends Digispot_Module_Base {
    public function id(): string { return 'core'; }
    public function name(): string { return __( 'Core', 'digispot-ai' ); }
    public function description(): string { return __( 'Base plugin: admin app, REST API, and SEO data. Always active.', 'digispot-ai' ); }
    public function category(): string { return 'Core'; }
    public function icon(): string { return 'layout-dashboard'; }
    public function can_disable(): bool { return false; }
    public function register(): void { /* Core wires itself in Digispot_AI::run(). */ }
}

class Digispot_SeoAnalysis_Module extends Digispot_Module_Base {
    public function id(): string { return 'seo_analysis'; }
    public function name(): string { return __( 'SEO Analysis', 'digispot-ai' ); }
    public function description(): string { return __( 'Scores every page and lists what to fix, from titles to schema. Powers SEO Audit, the editor score and AI fixes.', 'digispot-ai' ); }
    public function category(): string { return 'Analysis'; }
    public function icon(): string { return 'search-check'; }
    public function register(): void {}
}

class Digispot_Redirects_Module extends Digispot_Module_Base {
    public function id(): string { return 'redirects'; }
    public function name(): string { return __( 'Redirections', 'digispot-ai' ); }
    public function description(): string { return __( 'Sends visitors and search engines from old or deleted URLs to the right page (301, 410…) and logs 404s worth fixing.', 'digispot-ai' ); }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'route'; }
    public function register(): void {}
}

class Digispot_Sitemap_Module extends Digispot_Module_Base {
    public function id(): string { return 'sitemap'; }
    public function name(): string { return __( 'XML Sitemap', 'digispot-ai' ); }
    public function description(): string { return __( 'Lists your posts, pages, categories and products in an XML sitemap so Google and Bing find new content faster.', 'digispot-ai' ); }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'map'; }
    public function register(): void {}
}

class Digispot_Robots_Module extends Digispot_Module_Base {
    public function id(): string { return 'robots'; }
    public function name(): string { return 'Robots.txt'; }
    public function description(): string { return __( 'Controls which parts of your site search and AI bots may crawl. Safe defaults; change rules only when you need to.', 'digispot-ai' ); }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'file-cog'; }
    public function register(): void {}
}

class Digispot_LlmsTxt_Module extends Digispot_Module_Base {
    public function id(): string { return 'llms_txt'; }
    public function name(): string { return 'llms.txt'; }
    public function description(): string { return __( 'Publishes a short guide to your site at /llms.txt that AI assistants like ChatGPT read to describe you accurately.', 'digispot-ai' ); }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'bot'; }
    public function default_enabled(): bool { return false; }
    public function register(): void {}
}

class Digispot_CrawlLog_Module extends Digispot_Module_Base {
    public function id(): string { return 'crawl_log'; }
    public function name(): string { return __( 'Crawl Log', 'digispot-ai' ); }
    public function description(): string { return __( 'Shows which search and AI bots visit, flags fake bots and keeps 90-day trends. Records one small entry per bot visit.', 'digispot-ai' ); }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'activity'; }
    public function default_enabled(): bool { return false; }
    public function register(): void {}
}

class Digispot_CrawlCleanup_Module extends Digispot_Module_Base {
    public function id(): string { return 'crawl_cleanup'; }
    public function name(): string { return __( 'Crawl cleanup', 'digispot-ai' ); }
    public function description(): string { return __( 'Stops search engines wasting time on junk URLs: attachment pages, reply links, tracking parameters and spam searches.', 'digispot-ai' ); }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'filter'; }
    public function register(): void {}
}

class Digispot_TitlesMeta_Module extends Digispot_Module_Base {
    public function id(): string { return 'titles_meta'; }
    public function name(): string { return __( 'Titles & meta', 'digispot-ai' ); }
    public function description(): string {
        /* translators: %title% and %sitename% are template variables; keep them as they are. */
        return __( 'Title and description templates for each type of page (posts, pages, categories, archives, search), with variables such as %title% and %sitename%.', 'digispot-ai' );
    }
    public function category(): string { return 'Content'; }
    public function icon(): string { return 'heading'; }
    public function register(): void {}
}

class Digispot_AutoLinks_Module extends Digispot_Module_Base {
    public function id(): string { return 'auto_links'; }
    public function name(): string { return __( 'Auto links', 'digispot-ai' ); }
    public function description(): string { return __( 'Turns words you choose into links to the right page whenever a post or page is shown. Up to 3 per page, never in headings or existing links, and your content is never changed.', 'digispot-ai' ); }
    public function category(): string { return 'Content'; }
    public function icon(): string { return 'link'; }
    public function default_enabled(): bool { return false; }
    // Wired in Digispot_AI::run() (render filter) and includes/links/init.php (REST).
    public function register(): void {}
}

class Digispot_LinkHealth_Module extends Digispot_Module_Base {
    public function id(): string { return 'link_health'; }
    public function name(): string { return __( 'Broken links', 'digispot-ai' ); }
    public function description(): string { return __( 'Checks every link in your posts and pages in the background, a few at a time, and lists the broken and redirected ones with a one-click fix. Links to other sites are checked by requesting only their address.', 'digispot-ai' ); }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'unlink'; }
    // Wired in Digispot_AI::run() (schema + cron) and includes/links/init.php (REST).
    public function register(): void {}
}

class Digispot_AnalyticsTag_Module extends Digispot_Module_Base {
    public function id(): string { return 'analytics_tag'; }
    public function name(): string { return __( 'Analytics tag', 'digispot-ai' ); }
    public function description(): string { return __( 'Installs your Google Analytics tag with consent handled, and records phone and email clicks, form submissions and shop sales. Switch it on from Settings → Connections.', 'digispot-ai' ); }
    public function category(): string { return 'Google'; }
    public function icon(): string { return 'bar-chart-3'; }
    public function default_enabled(): bool { return false; }
    // Wired in Digispot_AI::run() (front end) and includes/analytics-tag/init.php (REST).
    public function register(): void {}
}

class Digispot_LocalSeo_Module extends Digispot_Module_Base {
    public function id(): string { return 'local_seo'; }
    public function name(): string { return __( 'Local SEO', 'digispot-ai' ); }
    public function description(): string { return __( 'Adds your business name, address, hours and locations as LocalBusiness schema so you can appear in local and map results.', 'digispot-ai' ); }
    public function category(): string { return 'Local'; }
    public function icon(): string { return 'map-pin'; }
    public function register(): void {}
}

class Digispot_GoogleServices_Module extends Digispot_Module_Base {
    public function id(): string { return 'google_services'; }
    public function name(): string { return __( 'Google Services', 'digispot-ai' ); }
    public function description(): string { return __( 'Brings Search Console and Analytics (GA4) into your dashboard: clicks, rankings and traffic for every page.', 'digispot-ai' ); }
    public function category(): string { return 'Google'; }
    public function icon(): string { return 'line-chart'; }
    public function register(): void {}
}

class Digispot_Multilingual_Module extends Digispot_Module_Base {
    public function id(): string { return 'multilingual'; }
    public function name(): string { return __( 'Multilingual', 'digispot-ai' ); }
    public function description(): string {
        $status = class_exists( 'Digispot_Multilingual' ) ? Digispot_Multilingual::status() : array( 'provider' => '' );
        if ( '' !== $status['provider'] ) {
            return sprintf(
                /* translators: 1: language plugin name (e.g. Polylang), 2: number of languages. */
                _n( 'Working with %1$s (%2$d language): each language keeps its own canonical, social locale, sitemap links and AI fixes.', 'Working with %1$s (%2$d languages): each language keeps its own canonical, social locale, sitemap links and AI fixes.', (int) $status['languages'], 'digispot-ai' ),
                $status['label'],
                (int) $status['languages']
            );
        }
        return __( 'Keeps canonicals, social locales, sitemap links and AI fixes correct per language. Polylang is active but has no languages yet.', 'digispot-ai' );
    }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'languages'; }
    public function register(): void { Digispot_Multilingual::boot(); }
}

class Digispot_AiAgents_Module extends Digispot_Module_Base {
    public function id(): string { return 'ai_agents'; }
    public function name(): string { return __( 'AI Agent (MCP)', 'digispot-ai' ); }
    public function description(): string { return __( 'Lets Claude, Cursor and other AI agents read your SEO data and, if you allow it, fix on-page SEO under your guardrails. Turned off, agents see no Digispot tools and the access switch, activity log and approvals stop.', 'digispot-ai' ); }
    public function category(): string { return 'Other'; }
    public function icon(): string { return 'plug'; }
    // Wired at file load in includes/mcp/init.php (abilities register before plugins_loaded@20).
    public function register(): void {}
}

/**
 * Self-register all built-in modules on the registry boot action.
 */
add_action(
    'digispot_register_modules',
    function ( Digispot_Module_Registry $registry ) {
        $registry->register_module( new Digispot_Core_Module() );
        $registry->register_module( new Digispot_SeoAnalysis_Module() );
        $registry->register_module( new Digispot_Redirects_Module() );
        $registry->register_module( new Digispot_Sitemap_Module() );
        $registry->register_module( new Digispot_Robots_Module() );
        $registry->register_module( new Digispot_LlmsTxt_Module() );
        $registry->register_module( new Digispot_CrawlLog_Module() );
        $registry->register_module( new Digispot_CrawlCleanup_Module() );
        $registry->register_module( new Digispot_TitlesMeta_Module() );
        $registry->register_module( new Digispot_AutoLinks_Module() );
        $registry->register_module( new Digispot_LinkHealth_Module() );
        $registry->register_module( new Digispot_LocalSeo_Module() );
        $registry->register_module( new Digispot_GoogleServices_Module() );
        $registry->register_module( new Digispot_AnalyticsTag_Module() );
        $registry->register_module( new Digispot_AiAgents_Module() );
        // Only on sites with a language plugin: single-language sites get no extra card or settings.
        if ( Digispot_Multilingual::plugin_detected() ) {
            $registry->register_module( new Digispot_Multilingual_Module() );
        }
    }
);
