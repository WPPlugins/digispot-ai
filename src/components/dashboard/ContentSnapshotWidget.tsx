import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { AlignLeft } from 'lucide-react'
import { __, _nx, sprintf } from '@wordpress/i18n'
import { DashboardCard, DashboardCardSkeleton } from './DashboardCard'
import { getContentOverview, type ContentOverview } from '../../api/contentApi'

/** Dashboard teaser for Content: pages, thin pages and keyword/goal mismatches. */
export function ContentSnapshotWidget() {
  const [data, setData] = useState<ContentOverview | null>(null)
  const [failed, setFailed] = useState(false)
  const [reload, setReload] = useState(0)

  useEffect(() => {
    let alive = true
    setFailed(false)
    getContentOverview()
      .then((d) => alive && setData(d))
      .catch(() => alive && setFailed(true))
    return () => {
      alive = false
    }
  }, [reload])

  if (data?.state === 'module_off') return null
  if (!data && !failed) return <DashboardCardSkeleton rows={3} />

  const title = __('Content', 'digispot-ai')
  const icon = <AlignLeft size={13} />

  if (failed) {
    return (
      <DashboardCard title={title} icon={icon}>
        <p className="text-xs text-gray-500">
          {__('Content could not be loaded.', 'digispot-ai')}{' '}
          <button type="button" onClick={() => setReload((r) => r + 1)} className="font-semibold text-brand-600 hover:underline">
            {__('Retry', 'digispot-ai')}
          </button>
        </p>
      </DashboardCard>
    )
  }

  if (data!.state === 'no_audit' || !data!.totals) {
    return (
      <DashboardCard title={title} icon={icon}>
        <p className="text-xs text-gray-600">{__('Run the SEO audit to see thin pages, heading problems and what each page is for.', 'digispot-ai')}</p>
        <Link to="/content" className="mt-2 text-xs font-semibold text-brand-600 hover:underline">
          {__('Open Content', 'digispot-ai')}
        </Link>
      </DashboardCard>
    )
  }

  const t = data!.totals
  return (
    <DashboardCard title={title} icon={icon} actionLabel={__('Open', 'digispot-ai')} actionTo="/content">
      <ul className="space-y-1.5 text-xs">
        <li className="flex items-center justify-between">
          <span className="text-gray-600">{__('Pages read', 'digispot-ai')}</span>
          <span className="font-semibold tabular-nums text-gray-900">{t.pages.toLocaleString()}</span>
        </li>
        <li className="flex items-center justify-between">
          <Link to="/content/pages?filter=thin" className="text-gray-600 hover:text-brand-600">
            {__('Thin pages', 'digispot-ai')}
          </Link>
          <span className={`font-semibold tabular-nums ${t.thin > 0 ? 'text-amber-700' : 'text-gray-900'}`}>{t.thin.toLocaleString()}</span>
        </li>
        <li className="flex items-center justify-between">
          <Link to="/content/pages?filter=mismatch" className="text-gray-600 hover:text-brand-600">
            {__('Keyword goal mismatches', 'digispot-ai')}
          </Link>
          <span className={`font-semibold tabular-nums ${t.mismatch > 0 ? 'text-amber-700' : 'text-gray-900'}`}>{t.mismatch.toLocaleString()}</span>
        </li>
      </ul>
      {data!.state === 'building' && (
        <p className="mt-2 text-2xs text-gray-500">
          {sprintf(_nx('Still reading %s page…', 'Still reading %s pages…', data!.remaining ?? 0, '%s: pages left', 'digispot-ai'), (data!.remaining ?? 0).toLocaleString())}
        </p>
      )}
    </DashboardCard>
  )
}
