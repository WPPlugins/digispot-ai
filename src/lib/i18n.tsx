import { Fragment, type ReactNode } from 'react';
import { __ } from '@wordpress/i18n';

/**
 * Put React elements inside a translated sentence without splitting it into
 * fragments translators can't reorder:
 *
 *   interpolate(__('Open <link>Settings</link> to connect', 'digispot-ai'), {
 *     link: (children) => <Link to="/settings">{children}</Link>,
 *   })
 *
 * Tags are single-level (no nesting): split the sentence instead. A tag with no
 * renderer in `tags` falls back to its inner text, so a translation that
 * mistypes a tag name still reads correctly.
 */
export function interpolate(
  text: string,
  tags: Record<string, (children: string) => ReactNode>,
): ReactNode {
  const parts: ReactNode[] = [];
  const pattern = /<(\w+)>(.*?)<\/\1>/g;
  let last = 0;
  let match: RegExpExecArray | null;
  while ((match = pattern.exec(text)) !== null) {
    if (match.index > last) parts.push(text.slice(last, match.index));
    const render = tags[match[1]];
    parts.push(render ? render(match[2]) : match[2]);
    last = pattern.lastIndex;
  }
  if (last < text.length) parts.push(text.slice(last));
  return (
    <>
      {parts.map((part, i) => (
        <Fragment key={i}>{part}</Fragment>
      ))}
    </>
  );
}

/**
 * Display labels for values the server sends as plain keys (post status and
 * type, issue severity, score grade, module category). Unknown values show
 * as they came, so a new server value never renders blank.
 */
export function valueLabel(value: string | null | undefined): string {
  const v = String(value ?? '');
  const labels: Record<string, string> = {
    publish: __('Published', 'digispot-ai'),
    draft: __('Draft', 'digispot-ai'),
    pending: __('Pending review', 'digispot-ai'),
    private: __('Private', 'digispot-ai'),
    future: __('Scheduled', 'digispot-ai'),
    post: __('Post', 'digispot-ai'),
    page: __('Page', 'digispot-ai'),
    product: __('Product', 'digispot-ai'),
    critical: __('Critical', 'digispot-ai'),
    warning: __('Warning', 'digispot-ai'),
    info: __('Info', 'digispot-ai'),
    high: __('High', 'digispot-ai'),
    medium: __('Medium', 'digispot-ai'),
    low: __('Low', 'digispot-ai'),
    excellent: __('Excellent', 'digispot-ai'),
    good: __('Good', 'digispot-ai'),
    fair: __('Fair', 'digispot-ai'),
    needs_improvement: __('Needs improvement', 'digispot-ai'),
    poor: __('Poor', 'digispot-ai'),
    Analysis: __('Analysis', 'digispot-ai'),
    Google: 'Google',
    Content: __('Content', 'digispot-ai'),
    Local: __('Local', 'digispot-ai'),
    Other: __('Other', 'digispot-ai'),
    Pro: __('Pro', 'digispot-ai'),
    Technical: __('Technical', 'digispot-ai'),
    dropping: __('dropping', 'digispot-ai'),
    rising: __('rising', 'digispot-ai'),
  };
  return labels[v] ?? labels[v.toLowerCase()] ?? v;
}
