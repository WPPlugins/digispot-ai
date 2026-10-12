import { __ } from '@wordpress/i18n'
import type { Intent } from '../api/contentApi'

/** What the page (or a keyword) is for, in the words a site owner uses. */
export function intentLabel(intent: Intent | ''): string {
  switch (intent) {
    case 'informational':
      return __('Informational', 'digispot-ai')
    case 'commercial':
      return __('Commercial', 'digispot-ai')
    case 'transactional':
      return __('Transactional', 'digispot-ai')
    case 'navigational':
      return __('Navigational', 'digispot-ai')
    default:
      return __('Unclear', 'digispot-ai')
  }
}

/** One-line meaning, used as the chip's tooltip. */
export function intentHint(intent: Intent | ''): string {
  switch (intent) {
    case 'informational':
      return __('Answers a question or teaches something', 'digispot-ai')
    case 'commercial':
      return __('Helps someone compare options or prices before they decide', 'digispot-ai')
    case 'transactional':
      return __('Asks the visitor to act: book, buy, call or order', 'digispot-ai')
    case 'navigational':
      return __('Helps visitors find a place on the site, such as Home, About or Contact', 'digispot-ai')
    default:
      return __('Not enough signals on the page to tell', 'digispot-ai')
  }
}

/** Bar/legend colours: brand blue, amber, green, grey; unknown stays light. */
export const INTENT_BAR: Record<Intent, string> = {
  informational: 'bg-brand-500',
  commercial: 'bg-amber-400',
  transactional: 'bg-emerald-500',
  navigational: 'bg-gray-400',
  unknown: 'bg-gray-200',
}
