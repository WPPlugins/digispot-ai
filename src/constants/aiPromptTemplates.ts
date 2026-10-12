/**
 * AI prompt template metadata (IDs, sampling, response format).
 *
 * System/user prompt text for SEO fields lives on the server
 * (Digispot_Prompt_Registry / Digispot_Prompt_Builder). This file only
 * identifies actions and defaults for the REST client.
 *
 * Legacy getFilledPrompt remains for schema-markup freeform until callers migrate.
 */

import { __ } from '@wordpress/i18n';
export interface AIPromptTemplate {
  id: string;
  name: string;
  description: string;
  /** @deprecated Server owns prompts; kept empty for SEO fields. */
  systemPrompt: string;
  /** @deprecated Server owns prompts; kept empty for SEO fields. */
  userPromptTemplate: string;
  responseFormat: 'text' | 'json';
  responseSchema?: Record<string, unknown>;
  maxTokens?: number;
  temperature?: number;
}

const empty = { systemPrompt: '', userPromptTemplate: '' };

export const AI_PROMPT_TEMPLATES: Record<string, AIPromptTemplate> = {
  'meta-title': {
    id: 'meta-title',
    name: __('Generate Meta Title', 'digispot-ai'),
    description: __('Generate SEO-optimized meta title (≤60 characters)', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 120,
    temperature: 0.55,
  },
  'meta-description': {
    id: 'meta-description',
    name: __('Generate Meta Description', 'digispot-ai'),
    description: __('Generate SEO-optimized meta description (≤155 characters)', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 200,
    temperature: 0.55,
  },
  'h1-tag': {
    id: 'h1-tag',
    name: __('Generate H1 Heading', 'digispot-ai'),
    description: __('Generate a single H1 that matches page intent and focus keyword', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 100,
    temperature: 0.5,
  },
  'focus-keyword': {
    id: 'focus-keyword',
    name: __('Suggest Focus Keyword', 'digispot-ai'),
    description: __('Suggest one primary page-target keyword', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 80,
    temperature: 0.4,
  },
  'content-rephrase': {
    id: 'content-rephrase',
    name: __('Rephrase Content', 'digispot-ai'),
    description: __('Rephrase content while maintaining meaning and SEO value', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 500,
    temperature: 0.7,
  },
  'content-expand': {
    id: 'content-expand',
    name: __('Expand Content', 'digispot-ai'),
    description: __('Expand short content to meet minimum length requirements', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 1000,
    temperature: 0.65,
  },
  'schema-markup': {
    id: 'schema-markup',
    name: __('Generate Schema Markup', 'digispot-ai'),
    description: __('Deprecated — use Schema AI filler. Legacy freeform JSON-LD only.', 'digispot-ai'),
    systemPrompt: `You are a structured data expert. Generate valid JSON-LD schema markup following schema.org standards.
Rules: appropriate @type; required properties; valid JSON; no comments.`,
    userPromptTemplate: `Generate schema markup for this page:
Schema Type: {{schemaType}}
Page Title: {{title}}
Description: {{description}}
URL: {{url}}
Additional Data: {{additionalData}}
Generate ONLY the JSON-LD markup.`,
    responseFormat: 'json',
    maxTokens: 500,
    temperature: 0.3,
  },
  'alt-text': {
    id: 'alt-text',
    name: __('Generate Image Alt Text', 'digispot-ai'),
    description: __('Suggest alt text from filename and page context (no vision)', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 60,
    temperature: 0.45,
  },
  'og-title': {
    id: 'og-title',
    name: __('Generate Open Graph Title', 'digispot-ai'),
    description: __('Generate social media share title', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 80,
    temperature: 0.65,
  },
  'og-description': {
    id: 'og-description',
    name: __('Generate Open Graph Description', 'digispot-ai'),
    description: __('Generate social media share description', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 120,
    temperature: 0.65,
  },
  'slug-optimization': {
    id: 'slug-optimization',
    name: __('Optimize URL Slug', 'digispot-ai'),
    description: __('Create SEO-friendly URL slug', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 30,
    temperature: 0.3,
  },
  'bulk-meta-title': {
    id: 'bulk-meta-title',
    name: __('Bulk Generate Meta Titles', 'digispot-ai'),
    description: __('Generate meta titles for multiple pages (itemized via meta-title)', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 120,
    temperature: 0.55,
  },
  'bulk-meta-description': {
    id: 'bulk-meta-description',
    name: __('Bulk Generate Meta Descriptions', 'digispot-ai'),
    description: __('Generate meta descriptions for multiple pages', 'digispot-ai'),
    ...empty,
    responseFormat: 'text',
    maxTokens: 200,
    temperature: 0.55,
  },
};

export const getAITemplate = (templateId: string): AIPromptTemplate | null => {
  return AI_PROMPT_TEMPLATES[templateId] || null;
};

export const getAITemplateIds = (): string[] => {
  return Object.keys(AI_PROMPT_TEMPLATES);
};

export const fillTemplate = (
  template: string,
  variables: Record<string, string>
): string => {
  let result = template;
  Object.entries(variables).forEach(([key, value]) => {
    const placeholder = `{{${key}}}`;
    result = result.replace(
      new RegExp(placeholder, 'g'),
      value !== undefined && value !== null ? String(value).trim() : ''
    );
  });
  result = result.replace(/\{\{[a-zA-Z0-9_]+\}\}/g, '').trim();
  return result;
};

/** Legacy helper for schema-markup freeform only. */
export const getFilledPrompt = (
  templateId: string,
  variables: Record<string, string>
): { systemPrompt: string; userPrompt: string } | null => {
  const template = getAITemplate(templateId);
  if (!template) {
    return null;
  }
  return {
    systemPrompt: template.systemPrompt,
    userPrompt: fillTemplate(template.userPromptTemplate, variables),
  };
};
