import { getAPIBase, getDefaultHeaders } from './apiConfig';

export type PageType = 'homepage' | 'service_page' | 'about_page' | 'contact_page';

export interface BusinessInfo {
  name?: string;
  location?: string;
  industry?: string;
}

export interface GeneratePageRequest {
  description: string;
  page_type?: PageType;
  business_info?: BusinessInfo;
  context_mode?: 'site' | 'fresh';
  options?: Record<string, unknown>;
}

/** A section the generator skipped, with the user's next step. */
export interface GenerationWarning {
  widget: string;
  code: string;
  message: string;
}

export interface GeneratePageResult {
  success: boolean;
  page_id: number;
  edit_url: string;
  preview_url: string;
  sections_generated: number;
  estimated_words: number;
  /** Real score from Digispot_SEO_Analyzer, or null when it could not run. */
  seo_score: number | null;
  time_taken: string;
  /** Sections that were skipped. Empty on a clean run. */
  warnings?: GenerationWarning[];
  seo?: {
    canonical_url: string;
    meta_title: string;
    meta_description: string;
    focus_keyword: string;
    schema_type: string;
    robots: string;
  };
}

/**
 * Generate an Elementor page via the backend AI generator.
 * POST /digispot-ai/v1/elementor/generate — see class-elementor-integration.php.
 *
 * Uses the shared apiConfig helpers (the canonical REST base builder) so the
 * URL is correct under both pretty and plain permalinks.
 */
export async function generatePage(payload: GeneratePageRequest): Promise<GeneratePageResult> {
  const response = await fetch(`${getAPIBase()}/elementor/generate`, {
    method: 'POST',
    headers: getDefaultHeaders(),
    body: JSON.stringify(payload),
  });

  // The endpoint returns a WP_Error (JSON { code, message, data:{status} }) on
  // failure — surface its message so the UI can show something actionable
  // (e.g. "DigiSpot AI not configured. Please add your API key in Settings.").
  if (!response.ok) {
    let message = `Generation failed (${response.status})`;
    try {
      const err = await response.json();
      if (err?.message) message = err.message;
    } catch {
      /* non-JSON error body — keep the status-based message */
    }
    throw new Error(message);
  }

  return response.json();
}
