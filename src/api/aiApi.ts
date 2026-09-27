/**
 * AI API Service
 *
 * Calls /ai/execute with template_id + variables + generation_mode.
 * Server-side Digispot_Prompt_Builder owns system/user prompts for SEO fields.
 */

import { getAPIBase, getNonce } from './apiConfig';
import { getAITemplate, getFilledPrompt } from '../constants/aiPromptTemplates';

const getAIAPIBase = (): string => {
  return `${getAPIBase()}/ai`;
};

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
}

export interface BulkAIActionResponse {
  success: boolean;
  results?: Array<{
    id: number | string;
    success: boolean;
    data?: string;
    error?: string;
  }>;
  error?: string;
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
        error: `Template not found: ${request.templateId}`,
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

    const response = await fetch(`${getAIAPIBase()}/execute`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': getNonce(),
      },
      body: JSON.stringify(body),
    });

    if (!response.ok) {
      let message = `API error: ${response.statusText || response.status}`;
      try {
        const errBody = await response.json();
        if (errBody?.error || errBody?.message) {
          message = errBody.error || errBody.message;
        }
      } catch {
        /* keep status text */
      }
      throw new Error(message);
    }

    const result = await response.json();

    if (!result.success) {
      return {
        success: false,
        error: result.error || 'AI generation failed',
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
      error: error instanceof Error ? error.message : 'Unknown error',
    };
  }
};

/**
 * Execute bulk AI actions
 */
export const executeBulkAIAction = async (
  request: BulkAIActionRequest
): Promise<BulkAIActionResponse> => {
  try {
    const filledItems = request.items.map((item) => ({
      id: item.id,
      variables: item.variables,
      generation_mode:
        item.generationMode || inferGenerationMode(item.variables || {}),
    }));

    const response = await fetch(`${getAIAPIBase()}/execute-bulk`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': getNonce(),
      },
      body: JSON.stringify({
        template_id: request.templateId,
        items: filledItems,
        options: request.options,
      }),
    });

    if (!response.ok) {
      let message = `API error: ${response.statusText || response.status}`;
      try {
        const errBody = await response.json();
        if (errBody?.error || errBody?.message) {
          message = errBody.error || errBody.message;
        }
      } catch {
        /* keep status text */
      }
      throw new Error(message);
    }

    const result = await response.json();
    return result;
  } catch (error) {
    console.error('Bulk AI Action Error:', error);
    return {
      success: false,
      error: error instanceof Error ? error.message : 'Unknown error',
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
      userInstruction: data.userInstruction || 'Rephrase for clarity while preserving meaning.',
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
    const response = await fetch(`${getAIAPIBase()}/status`, {
      headers: {
        'X-WP-Nonce': getNonce(),
      },
    });

    if (!response.ok) {
      throw new Error('Failed to check AI configuration');
    }

    const result = await response.json();
    return {
      configured: result.configured || false,
      error: result.error,
    };
  } catch (error) {
    return {
      configured: false,
      error: error instanceof Error ? error.message : 'Unknown error',
    };
  }
};
