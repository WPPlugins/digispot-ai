import { apiCall } from './getApi';

/** One page type's settings (Digispot_Template_Store::get()). */
export interface TitlesMetaSettings {
  title: string;
  description: string;
  noindex: boolean;
  nofollow: boolean;
}

export interface TitlesMetaObject {
  /** pt_{post_type} | tax_{taxonomy} | pta_{post_type} | home | author | date | search | 404 */
  id: string;
  label: string;
  group: 'singular' | 'taxonomy' | 'archive' | 'special';
  /** Saved settings apply; otherwise the page type keeps WordPress's defaults. */
  saved: boolean;
  settings: TitlesMetaSettings;
  recommended: TitlesMetaSettings;
}

export interface TitlesMetaVariable {
  name: string;
  label: string;
  scope: 'any' | 'singular' | 'archive';
}

/** Mirrors digispot_titles_meta_payload() (includes/titles-meta/init.php). */
export interface TitlesMetaState {
  separator: string;
  separators: string[];
  module_enabled: boolean;
  /** Another SEO plugin printing the tags, if any. */
  head_owner: string | null;
  objects: TitlesMetaObject[];
  variables: TitlesMetaVariable[];
}

export const getTitlesMeta = () => apiCall<TitlesMetaState>('/titles-meta');

export const saveSeparator = (separator: string) =>
  apiCall<TitlesMetaState>('/titles-meta', { method: 'POST', body: JSON.stringify({ separator }) });

export const saveTitlesMeta = (id: string, settings: Partial<TitlesMetaSettings>) =>
  apiCall<TitlesMetaObject>(`/titles-meta/${encodeURIComponent(id)}`, { method: 'POST', body: JSON.stringify(settings) });

export const resetTitlesMeta = (id: string) =>
  apiCall<TitlesMetaObject>(`/titles-meta/${encodeURIComponent(id)}`, { method: 'POST', body: JSON.stringify({ reset: true }) });

export const previewTitlesMeta = (object: string, title: string, description: string) =>
  apiCall<{ example: string; title: string; description: string }>('/titles-meta/preview', {
    method: 'POST',
    body: JSON.stringify({ object, title, description }),
  });

/** Image alt/title settings, option `digispot_image_attributes` (Digispot_Image_SEO). */
export interface ImageAttributesSettings {
  alt_fallback: boolean;
  alt_template: string;
  title_fallback: boolean;
  title_template: string;
  casing: 'none' | 'title' | 'sentence';
  respect_decorative: boolean;
}

/** What an image without alt text gets, shown on a real image from the media library. */
export interface ImageAttributesPreview {
  image_url: string;
  file: string;
  page_title: string;
  /** The image's own media library alt, which wins over the template when set. */
  library_alt: string;
  alt: string;
  title: string;
}

/** Mirrors Digispot_Image_SEO::rest_payload(). */
export interface ImageAttributesState {
  settings: ImageAttributesSettings;
  defaults: ImageAttributesSettings;
  saved: boolean;
  variables: { name: string; label: string }[];
  /** Null when the media library has no images. */
  preview: ImageAttributesPreview | null;
}

export const getImageAttributes = () => apiCall<ImageAttributesState>('/image-attributes');

export const saveImageAttributes = (settings: Partial<ImageAttributesSettings>) =>
  apiCall<ImageAttributesState>('/image-attributes', { method: 'POST', body: JSON.stringify(settings) });

export const previewImageAttributes = (settings: Partial<ImageAttributesSettings>) =>
  apiCall<ImageAttributesPreview | null>('/image-attributes/preview', { method: 'POST', body: JSON.stringify(settings) });
