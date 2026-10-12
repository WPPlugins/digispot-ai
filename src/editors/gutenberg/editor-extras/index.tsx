// Declare WordPress global types
declare const wp: any;

import { __, sprintf } from '@wordpress/i18n';

/**
 * Block-editor extras that live where editors already look:
 *  - "Primary category" select under the Categories panel (editor.PostTaxonomyType),
 *    stored in `_digispot_primary_{taxonomy}` (Digispot_Primary_Term);
 *  - "Don't update the modified date" in the post Summary panel
 *    (PluginPostStatusInfo), sent with the next save only (Digispot_Modified_Date).
 */

const { createElement: el, Fragment } = wp.element;
const { useSelect, useDispatch } = wp.data;
const { SelectControl, CheckboxControl } = wp.components;
const { addFilter } = wp.hooks;
const { registerPlugin } = wp.plugins;
const PluginPostStatusInfo = wp.editor?.PluginPostStatusInfo ?? wp.editPost?.PluginPostStatusInfo;

/** Taxonomies with a primary term, matching Digispot_Primary_Term::taxonomies(). */
const PRIMARY_TAXONOMIES = ['category', 'product_cat'];
const META_PREFIX = '_digispot_primary_';

function PrimaryTermSelect({ slug }: { slug: string }) {
  const { termIds, terms, meta, restBase } = useSelect(
    (select: any) => {
      const editor = select('core/editor');
      const tax = select('core').getTaxonomy(slug);
      const base = tax?.rest_base ?? slug;
      const ids: number[] = editor.getEditedPostAttribute(base) ?? [];
      return {
        restBase: base,
        termIds: ids,
        meta: editor.getEditedPostAttribute('meta') ?? {},
        terms: ids.length ? select('core').getEntityRecords('taxonomy', slug, { include: ids, per_page: 100, context: 'view' }) ?? [] : [],
      };
    },
    [slug],
  );
  const { editPost } = useDispatch('core/editor');
  const key = `${META_PREFIX}${slug}`;
  // Only when the meta is registered for this post type and there is a real choice.
  if (!(key in meta) || termIds.length < 2 || !restBase) return null;
  const current = termIds.includes(meta[key]) ? meta[key] : 0;
  return el(
    'div',
    { className: 'digispot-primary-term', style: { marginTop: 12 } },
    el(SelectControl, {
      __nextHasNoMarginBottom: true,
      __next40pxDefaultSize: true,
      label: slug === 'category' ? __('Primary category', 'digispot-ai') : __('Primary product category', 'digispot-ai'),
      help: __('Used in breadcrumbs, the link and schema when a post has several.', 'digispot-ai'),
      value: String(current),
      options: [
        { value: '0', label: __('Automatic (first one)', 'digispot-ai') },
        ...terms.map((t: { id: number; name: string }) => ({ value: String(t.id), label: t.name })),
      ],
      onChange: (value: string) => editPost({ meta: { [key]: parseInt(value, 10) || 0 } }),
    }),
  );
}

addFilter('editor.PostTaxonomyType', 'digispot/primary-term', (OriginalComponent: any) => (props: { slug: string }) =>
  PRIMARY_TAXONOMIES.includes(props.slug)
    ? el(Fragment, null, el(OriginalComponent, props), el(PrimaryTermSelect, { slug: props.slug }))
    : el(OriginalComponent, props),
);

function KeepModifiedDate() {
  const { published, checked } = useSelect((select: any) => {
    const editor = select('core/editor');
    return {
      published: editor.getCurrentPostAttribute('status') === 'publish',
      checked: !!editor.getEditedPostAttribute('digispot_keep_modified'),
    };
  }, []);
  const { editPost } = useDispatch('core/editor');
  if (!published || !PluginPostStatusInfo) return null;
  return el(
    PluginPostStatusInfo,
    null,
    el(CheckboxControl, {
      __nextHasNoMarginBottom: true,
      label: __('Don’t update the modified date', 'digispot-ai'),
      help: sprintf(
        /* translators: %s: example of a small edit */
        __('For small fixes such as %s: search engines keep seeing the last real update.', 'digispot-ai'),
        __('a typo', 'digispot-ai'),
      ),
      checked,
      onChange: (value: boolean) => editPost({ digispot_keep_modified: value }),
    }),
  );
}

registerPlugin('digispot-keep-modified-date', { render: KeepModifiedDate });
