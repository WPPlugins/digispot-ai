export interface SeoMetaFields {
    _digispot_meta_title: string;
    _digispot_meta_description: string;
    /** The search phrase this page should rank for. Scored by the focus_keyword checker. */
    _digispot_focus_keyword: string;
    _digispot_canonical_url: string;
    _digispot_meta_robots: string;
    /** Robots value actually stored ('' = none); an untouched default isn't saved. */
    _digispot_meta_robots_stored?: string;
    _digispot_schema_mode?: 'site_only' | 'site_and_page' | 'page_only';
    /** Page-level schema type override; '' means inherit the site rule. */
    _digispot_schema_type?: string;
    /** True: the page's schema is built from its type + fields (the builder); false with JSON: custom JSON-LD. */
    _digispot_auto_generate_schema?: boolean;
    /** Schema builder values the editor typed; empty fields fill themselves from the page. */
    _digispot_schema_fields?: Record<string, unknown>;
    /** Local SEO location this page represents (a branch page); 0 = the site's own entity. */
    _digispot_local_location?: number | string;
    /** Location choices: the site entity first (id 0), then the other locations. */
    locations?: Array<{ id: number; name: string; site: boolean }>;
    _digispot_schema_markup: {
        site_level_schema?: string;
        page_level_schema: string;
    };
    fallback_title?: string;
    fallback_description?: string;
    fallback_canonical?: string;
}
/** Result of POST /page-schema/{id}/ai-generate. */
export interface SchemaGenerationResult {
    schema: Record<string, unknown> | null;
    schema_type: string;
    /** Required fields the page content could not supply; non-empty means do not publish. */
    problems: string[];
    /** Fields where an existing editor value displaced the model's. */
    preserved: string[];
    /** Field values (model output merged under stored values), for the builder form. */
    fields: Record<string, unknown>;
}
