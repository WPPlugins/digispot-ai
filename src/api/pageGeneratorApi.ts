import { getApi } from './getApi';
import { _x, sprintf } from '@wordpress/i18n';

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

/** A generator failure with the server's failure code (e.g. `not_configured`). */
export class GenerationError extends Error {
  code?: string;
  constructor(message: string, code?: string) {
    super(message);
    this.code = code;
  }
}

/**
 * Generate an Elementor page via the backend AI generator.
 * POST /digispot-ai/v1/elementor/generate — see class-elementor-integration.php.
 *
 * Uses the shared apiConfig helpers (the canonical REST base builder) so the
 * URL is correct under both pretty and plain permalinks.
 */
export async function generatePage(payload: GeneratePageRequest): Promise<GeneratePageResult> {
  const response = await getApi('/elementor/generate', { method: 'POST', body: JSON.stringify(payload) });

  // The endpoint returns a WP_Error (JSON { code, message, data:{status} }) on
  // failure — surface its message so the UI can show something actionable
  // (e.g. "DigiSpot AI not configured. Please add your API key in Settings.").
  if (!response.ok) {
    let message = sprintf(_x('Generation failed (%s)', '%s: status', 'digispot-ai'), response.status);
    let code: string | undefined;
    try {
      const err = await response.json();
      if (err?.message) message = err.message;
      if (typeof err?.data?.code === 'string') code = err.data.code;
    } catch {
      /* non-JSON error body — keep the status-based message */
    }
    throw new GenerationError(message, code);
  }

  return response.json();
}
