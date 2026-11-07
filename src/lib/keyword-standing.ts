import { __ } from '@wordpress/i18n'
import type { KeywordStanding } from '../api/trackedKeywordsApi'

/**
 * Keywords → Overview standings: display order, label, hint and colour (WordPress admin
 * palette). Shared by the Overview and the Tracked keywords view's filter chip.
 */

/** Display order of the coverage bar and legend. */
export const STANDINGS: KeywordStanding[] = ['top3', 'striking', 'has_page', 'no_page', 'not_checked', 'brand', 'noise']

export const STANDING_COPY: Record<KeywordStanding, { label: string; tip: string; color: string }> = {
  top3: { label: __('Top 3', 'digispot-ai'), tip: __('You rank in the top 3 on Google.', 'digispot-ai'), color: '#00a32a' },
  striking: { label: __('Positions 4–20', 'digispot-ai'), tip: __('Close to page one. Small page fixes can win these.', 'digispot-ai'), color: '#2271b1' },
  has_page: { label: __('Has a page, not ranking', 'digispot-ai'), tip: __('Your site has a page for it, but it is not in the top 20 yet.', 'digispot-ai'), color: '#72aee6' },
  no_page: { label: __('No page', 'digispot-ai'), tip: __('Checked your site and found no page for it.', 'digispot-ai'), color: '#dba617' },
  not_checked: { label: __('Not checked', 'digispot-ai'), tip: __('Not compared with your site yet. Run the site audit or connect Search Console.', 'digispot-ai'), color: '#a7aaad' },
  brand: { label: __('Brand', 'digispot-ai'), tip: __('Searches for your own name.', 'digispot-ai'), color: '#50575e' },
  noise: { label: __('Looks like noise', 'digispot-ai'), tip: __('One-word searches that match nothing on your site. Not worth tracking.', 'digispot-ai'), color: '#dcdcde' },
}
