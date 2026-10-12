import { executeAIAction } from './aiApi';
import { __ } from '@wordpress/i18n';

interface GenerateContentRequest {
  pageId: number;
  issueType: string;
  title: string;
  description: string;
  currentValue: string;
}

interface GenerateContentResponse {
  suggestedValue: string;
}

const ISSUE_TO_TEMPLATE: Record<string, string> = {
  meta_description: 'meta-description',
  meta_title: 'meta-title',
  h1: 'h1-tag',
  schema_markup: 'schema-markup',
  og_title: 'og-title',
  og_description: 'og-description',
  slug: 'slug-optimization',
  title: 'meta-title',
  content_length: 'content-expand',
};

export const generateContent = async (
  requestData: GenerateContentRequest,
): Promise<GenerateContentResponse> => {
  const templateId = ISSUE_TO_TEMPLATE[requestData.issueType] || 'meta-description';

  const result = await executeAIAction({
    templateId,
    postId: requestData.pageId,
    variables: {
      title: requestData.title,
      description: requestData.description,
      currentValue: requestData.currentValue,
      focusKeyword: '',
      schemaType: 'WebPage',
      url: '',
      additionalData: '',
      metaDescription: requestData.description,
      targetLength: '300',
      tone: 'professional',
      audience: '',
      issueReason: requestData.currentValue ? `improve_${requestData.issueType}` : `missing_${requestData.issueType}`,
    },
  });

  if (!result.success || result.data == null) {
    throw new Error(result.error || __('AI generation failed', 'digispot-ai'));
  }

  const suggestedValue =
    typeof result.data === 'string' ? result.data.trim() : JSON.stringify(result.data);

  return { suggestedValue };
};
