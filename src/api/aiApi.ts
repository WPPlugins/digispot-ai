/**
 * AI API Service
 *
 * Calls /ai/execute with template_id + variables + generation_mode.
 * Server-side Digispot_Prompt_Builder owns system/user prompts for SEO fields.
 */

import { apiJson, apiResponse } from './getApi';
import { isAccountLevelAiError } from '../lib/aiErrors';
import { getAITemplate, getFilledPrompt } from '../constants/aiPromptTemplates';
import { __, _x, sprintf } from '@wordpress/i18n';

/** POST to an /ai route; a failed request throws the body's `error` or `message`. */
async function aiPost<T>(path: string, body: unknown): Promise<T> {
  const r = await apiResponse<any>(`/ai${path}`, { method: 'POST', body: JSON.stringify(body) });
  if (!r.ok) {
    throw new Error(r.data?.error || r.data?.message || sprintf(_x('API error: %s', '%s: status text', 'digispot-ai'), r.status));
  }
  return r.data as T;
}

export type GenerationMode = 'create' | 'fix_issue' | 'rewrite' | 'preserve_if_good';

export interface AIActionRequest {
  templateId: string;
  variables: Record<string, string>;
  /** When set, the server injects real page/Elementor/Woo content into the prompt. */
  postId?: number;
  /** create | fix_issue | rewrite | preserve_if_good — server infers if omitted. */
  generationMode?: GenerationMode;
  options?: {
    temperature?: number;
    maxTokens?: number;
    cacheKey?: string;
  };
}

export interface AIActionResponse<T = string> {
  success: boolean;
  data?: T;
  error?: string;
  /** setup | credits | auth | rate | forbidden | other — lets the UI classify a translated message. */
  error_kind?: string;
  cached?: boolean;
  duration?: number;
  tokens?: number;
  skipped_llm?: boolean;
  mode?: string;
}

export interface BulkAIActionRequest {
  templateId: string;
  items: Array<{
    id: number | string;
    variables: Record<string, string>;
    generationMode?: GenerationMode;
  }>;
  options?: {
    temperature?: number;
    maxTokens?: number;
    parallel?: boolean;
    generation_mode?: GenerationMode;
  };
  /**
   * Called after each chunk with every result so far — lets the UI show progress.
   * Items are sent BULK_CHUNK_SIZE at a time so no single PHP request can outlive
   * shared-host time limits (30–60 s) and lose results already paid for.
   */
  onProgress?: (results: NonNullable<BulkAIActionResponse['results']>, done: number, total: number) => void;
}

/** Items per /execute-bulk request (each item is one provider call, ~3–10 s). */
export const BULK_CHUNK_SIZE = 4;

export interface BulkAIActionResponse {
  success: boolean;
  results?: Array<{
    id: number | string;
    success: boolean;
    data?: string;
    error?: string;
    error_kind?: string;
  }>;
  error?: string;
  error_kind?: string;
  summary?: {
    total: number;
    successful: number;
    failed: number;
    duration: number;
  };
}

/**
 * Infer generation mode from audit / field state when the caller does not set one.
 */
export function inferGenerationMode(variables: Record<string, string>): GenerationMode {
  const instruction = String(variables.userInstruction || variables.user_instruction || '').trim();
  if (instruction) {
    return 'rewrite';
  }
  const current = String(variables.currentValue || variables.current_value || '').trim();
  const empty =
    !current ||
    current.toLowerCase() === '(none)' ||
    current.toLowerCase() === '(no alt text)';
  if (empty) {
    return 'create';
  }
  const reason = String(variables.issueReason || variables.issue_reason || '')
    .trim()
    .toLowerCase();
  if (!reason || reason.startsWith('improve_') || reason === 'improve_field') {
    return 'preserve_if_good';
  }
  return 'fix_issue';
}

/**
 * Execute single AI action (server builds prompts from template_id + variables).
 */
export const executeAIAction = async <T = string>(
  request: AIActionRequest
): Promise<AIActionResponse<T>> => {
  try {
    const template = getAITemplate(request.templateId);
    if (!template) {
      return {
        success: false,
        error: sprintf(_x('Template not found: %s', '%s: template id', 'digispot-ai'), request.templateId),
      };
    }

    const generationMode =
      request.generationMode || inferGenerationMode(request.variables || {});

    // schema-markup is deprecated legacy freeform — send client prompts.
    const legacySchema = request.templateId === 'schema-markup';
    const filled = legacySchema
      ? getFilledPrompt(request.templateId, request.variables)
      : null;

    const body: Record<string, unknown> = {
      template_id: request.templateId,
      variables: request.variables,
      generation_mode: generationMode,
      use_registry: !legacySchema,
      response_format: template.responseFormat,
      post_id: request.postId || undefined,
      options: {
        temperature: request.options?.temperature ?? template.temperature,
        max_tokens: request.options?.maxTokens ?? template.maxTokens,
        cache_key: request.options?.cacheKey,
        generation_mode: generationMode,
      },
    };

    if (legacySchema && filled) {
      body.system_prompt = filled.systemPrompt;
      body.user_prompt = filled.userPrompt;
      body.use_registry = false;
    }

    const result = await aiPost<any>('/execute', body);

    if (!result.success) {
      return {
        success: false,
        error: result.error || __('AI generation failed', 'digispot-ai'),
        error_kind: result.error_kind,
      };
    }

    return {
      success: true,
      data: result.data,
      cached: result.cached,
      duration: result.duration,
      tokens: result.tokens,
      skipped_llm: result.skipped_llm,
      mode: result.mode,
    };
  } catch (error) {
    console.error('AI Action Error:', error);
    return {
      success: false,
      error: error instanceof Error ? error.message : __('Unknown error', 'digispot-ai'),
    };
  }
};

/**
 * Execute bulk AI actions
 */
export const executeBulkAIAction = async (
  request: BulkAIActionRequest
): Promise<BulkAIActionResponse> => {
  // Chunked: same endpoint and response shape as before, just several smaller requests.
  if (request.items.length > BULK_CHUNK_SIZE) {
    const started = Date.now();
    const all: NonNullable<BulkAIActionResponse['results']> = [];
    for (let i = 0; i < request.items.length; i += BULK_CHUNK_SIZE) {
      const chunk = request.items.slice(i, i + BULK_CHUNK_SIZE);
      const res = await executeBulkChunk({ ...request, items: chunk });
      if (res.success && res.results) {
        all.push(...res.results);
      } else {
        chunk.forEach((item) => all.push({ id: item.id, success: false, error: res.error || __('Bulk generation failed', 'digispot-ai'), error_kind: res.error_kind }));
      }
      request.onProgress?.([...all], all.length, request.items.length);
      // Out of credits / key rejected: the rest would fail identically — stop spending time.
      const last = all[all.length - 1];
      if (last && !last.success && isAccountLevelAiError(last.error, last.error_kind)) {
        request.items.slice(i + BULK_CHUNK_SIZE).forEach((item) =>
          all.push({ id: item.id, success: false, error: last.error, error_kind: last.error_kind })
        );
        break;
      }
    }
    const successful = all.filter((r) => r.success).length;
    return {
      success: true,
      results: all,
      summary: { total: request.items.length, successful, failed: all.length - successful, duration: Date.now() - started },
    };
  }
  const single = await executeBulkChunk(request);
  if (single.results) request.onProgress?.(single.results, single.results.length, request.items.length);
  return single;
};

const executeBulkChunk = async (
  request: BulkAIActionRequest
): Promise<BulkAIActionResponse> => {
  try {
    const filledItems = request.items.map((item) => ({
      id: item.id,
      variables: item.variables,
      generation_mode:
        item.generationMode || inferGenerationMode(item.variables || {}),
    }));

    return await aiPost<BulkAIActionResponse>('/execute-bulk', {
      template_id: request.templateId,
      items: filledItems,
      options: request.options,
    });
  } catch (error) {
    console.error('Bulk AI Action Error:', error);
    return {
      success: false,
      error: error instanceof Error ? error.message : __('Unknown error', 'digispot-ai'),
    };
  }
};

export const generateMetaTitle = async (data: {
  title: string;
  focusKeyword: string;
  currentValue?: string;
  description?: string;
  postId?: number;
  /** Explicit button clicks should pass rewrite/create — never silent preserve. */
  generationMode?: GenerationMode;
}): Promise<AIActionResponse> => {
  return executeAIAction({
    templateId: 'meta-title',
    postId: data.postId,
    generationMode: data.generationMode,
    variables: {
      title: data.title,
      focusKeyword: data.focusKeyword,
      currentValue: data.currentValue || '',
      description: data.description || '',
    },
  });
};

export const generateMetaDescription = async (data: {
  title: string;
  focusKeyword: string;
  currentValue?: string;
  description?: string;
  postId?: number;
  generationMode?: GenerationMode;
}): Promise<AIActionResponse> => {
  return executeAIAction({
    templateId: 'meta-description',
    postId: data.postId,
    generationMode: data.generationMode,
    variables: {
      title: data.title,
      focusKeyword: data.focusKeyword,
      currentValue: data.currentValue || '',
      description: data.description || '',
    },
  });
};

export const generateH1Tag = async (data: {
  title: string;
  focusKeyword: string;
  currentValue?: string;
  description?: string;
  postId?: number;
}): Promise<AIActionResponse> => {
  return executeAIAction({
    templateId: 'h1-tag',
    postId: data.postId,
    variables: {
      title: data.title,
      focusKeyword: data.focusKeyword,
      currentValue: data.currentValue || '',
      description: data.description || '',
    },
  });
};

export const suggestFocusKeyword = async (data: {
  title: string;
  content: string;
  currentValue?: string;
  audience?: string;
  postId?: number;
  generationMode?: GenerationMode;
}): Promise<AIActionResponse> => {
  return executeAIAction({
    templateId: 'focus-keyword',
    postId: data.postId,
    generationMode: data.generationMode,
    variables: {
      title: data.title,
      content: data.content.substring(0, 500),
      description: data.content.substring(0, 500),
      currentValue: data.currentValue || '',
      audience: data.audience || 'general',
    },
  });
};

export const rephraseContent = async (data: {
  currentValue: string;
  focusKeyword: string;
  tone?: string;
  userInstruction?: string;
}): Promise<AIActionResponse> => {
  return executeAIAction({
    templateId: 'content-rephrase',
    generationMode: data.userInstruction ? 'rewrite' : 'rewrite',
    variables: {
      currentValue: data.currentValue,
      focusKeyword: data.focusKeyword,
      tone: data.tone || 'professional',
      userInstruction: data.userInstruction || __('Rephrase for clarity while preserving meaning.', 'digispot-ai'),
    },
  });
};

export const generateAltText = async (data: {
  filename: string;
  pageTitle: string;
  focusKeyword: string;
  imageContext?: string;
  nearbyHeading?: string;
  currentValue?: string;
  postId?: number;
}): Promise<AIActionResponse> => {
  return executeAIAction({
    templateId: 'alt-text',
    postId: data.postId,
    variables: {
      filename: data.filename,
      pageTitle: data.pageTitle,
      title: data.pageTitle,
      focusKeyword: data.focusKeyword,
      imageContext: data.imageContext || '',
      nearbyHeading: data.nearbyHeading || data.imageContext || '',
      currentValue: data.currentValue || '(none)',
    },
  });
};

/** @deprecated Prefer Schema AI filler (/page-schema/{id}/ai-generate). */
export const generateSchemaMarkup = async (data: {
  schemaType: string;
  title: string;
  description: string;
  url: string;
  additionalData?: string;
}): Promise<AIActionResponse<object>> => {
  return executeAIAction<object>({
    templateId: 'schema-markup',
    variables: {
      schemaType: data.schemaType,
      title: data.title,
      description: data.description,
      url: data.url,
      additionalData: data.additionalData || '',
    },
  });
};

export const bulkGenerateMetaTitles = async (
  pages: Array<{
    id: number;
    title: string;
    focusKeyword: string;
    description?: string;
  }>
): Promise<BulkAIActionResponse> => {
  return executeBulkAIAction({
    templateId: 'meta-title',
    items: pages.map((page) => ({
      id: page.id,
      variables: {
        title: page.title,
        focusKeyword: page.focusKeyword,
        currentValue: '',
        description: page.description || '',
      },
    })),
    options: {
      parallel: true,
    },
  });
};

export const bulkGenerateMetaDescriptions = async (
  pages: Array<{
    id: number;
    title: string;
    focusKeyword: string;
    description?: string;
  }>
): Promise<BulkAIActionResponse> => {
  return executeBulkAIAction({
    templateId: 'meta-description',
    items: pages.map((page) => ({
      id: page.id,
      variables: {
        title: page.title,
        focusKeyword: page.focusKeyword,
        currentValue: '',
        description: page.description || '',
      },
    })),
    options: {
      parallel: true,
    },
  });
};

export const checkAIConfiguration = async (): Promise<{
  configured: boolean;
  error?: string;
}> => {
  try {
    const result = await apiJson<{ configured?: boolean; error?: string }>('/ai/status', {}, __('Failed to check AI configuration', 'digispot-ai'));
    return {
      configured: result.configured || false,
      error: result.error,
    };
  } catch (error) {
    return {
      configured: false,
      error: error instanceof Error ? error.message : __('Unknown error', 'digispot-ai'),
    };
  }
};
