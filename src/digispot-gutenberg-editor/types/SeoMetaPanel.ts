export interface SeoMetaFields {
    _digispot_meta_title: string;
    _digispot_meta_description: string;
    _digispot_canonical_url: string;
    _digispot_meta_robots: string;
    _digispot_schema_mode?: 'site_only' | 'site_and_page' | 'page_only';
    /** Page-level schema type override; '' means inherit the site rule. */
    _digispot_schema_type?: string;
    _digispot_auto_generate_schema?: boolean;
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
}
