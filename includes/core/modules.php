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
    public function name(): string { return 'Core'; }
    public function description(): string { return 'Base plugin: admin app, REST API, and SEO data. Always active.'; }
    public function category(): string { return 'Core'; }
    public function icon(): string { return 'layout-dashboard'; }
    public function can_disable(): bool { return false; }
    public function register(): void { /* Core wires itself in Digispot_AI::run(). */ }
}

class Digispot_SeoAnalysis_Module extends Digispot_Module_Base {
    public function id(): string { return 'seo_analysis'; }
    public function name(): string { return 'SEO Analysis'; }
    public function description(): string { return 'On-page audit engine with page-level checkers and scoring.'; }
    public function category(): string { return 'Analysis'; }
    public function icon(): string { return 'search-check'; }
    public function register(): void {}
}

class Digispot_Redirects_Module extends Digispot_Module_Base {
    public function id(): string { return 'redirects'; }
    public function name(): string { return 'Redirections'; }
    public function description(): string { return 'Manage 301/302/307/308/410/451 redirects (regex-capable) with hit tracking and a 404 monitor.'; }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'route'; }
    public function register(): void {}
}

class Digispot_Sitemap_Module extends Digispot_Module_Base {
    public function id(): string { return 'sitemap'; }
    public function name(): string { return 'XML Sitemap'; }
    public function description(): string { return 'Generate XML sitemaps for posts, pages, taxonomies, and products.'; }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'map'; }
    public function register(): void {}
}

class Digispot_Robots_Module extends Digispot_Module_Base {
    public function id(): string { return 'robots'; }
    public function name(): string { return 'Robots.txt'; }
    public function description(): string { return 'Edit a virtual robots.txt with rule management.'; }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'file-cog'; }
    public function register(): void {}
}

class Digispot_LlmsTxt_Module extends Digispot_Module_Base {
    public function id(): string { return 'llms_txt'; }
    public function name(): string { return 'llms.txt'; }
    public function description(): string { return 'Publish an llms.txt manifest for AI crawlers.'; }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'bot'; }
    public function default_enabled(): bool { return false; }
    public function register(): void {}
}

class Digispot_CrawlLog_Module extends Digispot_Module_Base {
    public function id(): string { return 'crawl_log'; }
    public function name(): string { return 'Crawl Log'; }
    public function description(): string { return 'Capture verified search-engine and AI crawler traffic (Googlebot/Bingbot IP-verified), with short-term per-URL detail and long-term daily trends. Off by default.'; }
    public function category(): string { return 'Technical'; }
    public function icon(): string { return 'activity'; }
    public function default_enabled(): bool { return false; }
    public function register(): void {}
}

class Digispot_LocalSeo_Module extends Digispot_Module_Base {
    public function id(): string { return 'local_seo'; }
    public function name(): string { return 'Local SEO'; }
    public function description(): string { return 'Multi-location business profiles and LocalBusiness schema.'; }
    public function category(): string { return 'Local'; }
    public function icon(): string { return 'map-pin'; }
    public function register(): void {}
}

class Digispot_GoogleServices_Module extends Digispot_Module_Base {
    public function id(): string { return 'google_services'; }
    public function name(): string { return 'Google Services'; }
    public function description(): string { return 'Search Console, Analytics (GA4), and Business Profile sync.'; }
    public function category(): string { return 'Google'; }
    public function icon(): string { return 'line-chart'; }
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
        $registry->register_module( new Digispot_LocalSeo_Module() );
        $registry->register_module( new Digispot_GoogleServices_Module() );
    }
);
