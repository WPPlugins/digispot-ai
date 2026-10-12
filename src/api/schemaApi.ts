import { apiCall } from './getApi';

/** One editable field of a schema type (Digispot_Schema_Types::definitions()). */
export interface SchemaFieldDef {
  key: string;
  label: string;
  type: 'text' | 'textarea' | 'url' | 'image' | 'date' | 'datetime' | 'duration' | 'number' | 'select' | 'list' | 'repeater';
  /** Auto-mapping token: the field fills itself from the post when left empty. */
  auto?: string;
  required?: boolean;
  options?: string[];
  /** Repeater rows' sub-fields. */
  fields?: SchemaFieldDef[];
  /** List items: 'url' for link lists. */
  item?: string;
}

export interface SchemaTypeDef {
  type: string;
  label: string;
  group: 'content' | 'page' | 'rich' | 'business' | 'commerce' | string;
  /** Eligible for a Google rich result. */
  rich: boolean;
  ai_fillable: boolean;
  fields: SchemaFieldDef[];
}

export type SchemaFieldValues = Record<string, unknown>;

/** Server-side validation of a JSON-LD document (digispot_schema_validation_report()). */
export interface SchemaValidation {
  valid_json?: boolean;
  errors: string[];
  warnings: string[];
  passes: string[];
  types?: string[];
}

export type SchemaConditionKind = 'post_type' | 'category' | 'tag' | 'post_ids' | 'url' | 'front_page';

export interface SchemaTemplateCondition {
  kind: SchemaConditionKind;
  value: string | number[] | boolean;
}

/** One schema template (Digispot_Schema_Templates::normalize()). */
export interface SchemaTemplate {
  id: string;
  name: string;
  type: string;
  match: 'all' | 'any';
  conditions: SchemaTemplateCondition[];
  fields: SchemaFieldValues;
}

export interface SchemaTemplateMatches {
  counts: Record<string, number>;
  scanned: number;
  capped: boolean;
}

export const getSchemaTypes = () => apiCall<{ types: SchemaTypeDef[] }>('/schema-types');

export interface SchemaTemplateChoice {
  value: string;
  label: string;
}

export interface SchemaTemplateChoices {
  post_types: SchemaTemplateChoice[];
  categories: SchemaTemplateChoice[];
  tags: SchemaTemplateChoice[];
}

export const getSchemaTemplates = () =>
  apiCall<{ rules: SchemaTemplate[]; matches?: SchemaTemplateMatches; choices: SchemaTemplateChoices }>('/schema-templates?counts=1');

export const saveSchemaTemplates = (rules: SchemaTemplate[]) =>
  apiCall<{ rules: SchemaTemplate[]; matches: SchemaTemplateMatches }>('/schema-templates', {
    method: 'POST',
    body: JSON.stringify({ rules }),
  });

export const validateSchema = (json: string) =>
  apiCall<SchemaValidation>('/schema/validate', { method: 'POST', body: JSON.stringify({ json }) });
