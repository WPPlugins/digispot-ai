import type { Intent } from '../../api/contentApi'
import { intentHint, intentLabel } from '../../lib/content-intent'

// Brand blue, amber, green, grey; unknown is an outline (no purple).
const STYLES: Record<Intent, string> = {
  informational: 'bg-brand-50 text-brand-700 border-brand-200',
  commercial: 'bg-amber-50 text-amber-800 border-amber-200',
  transactional: 'bg-emerald-50 text-emerald-700 border-emerald-200',
  navigational: 'bg-gray-100 text-gray-700 border-gray-200',
  unknown: 'bg-white text-gray-500 border-gray-300 border-dashed',
}

export function IntentChip({ intent, className = '' }: { intent: Intent | ''; className?: string }) {
  const key: Intent = intent === '' ? 'unknown' : intent
  return (
    <span
      title={intentHint(key)}
      className={`inline-flex items-center rounded border px-1.5 py-0.5 text-2xs font-semibold whitespace-nowrap ${STYLES[key]} ${className}`}
    >
      {intentLabel(key)}
    </span>
  )
}
