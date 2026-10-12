import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Target, ArrowRight } from 'lucide-react'
import { Button } from '../ui/button'
import { AppNotice } from '../ui/app-notice'
import { getIssuesSummary } from '../../api/seoIssuesApi'
import { processBatch, triggerSiteAudit } from '../../api/auditQueueApi'
import { __, _x, _nx, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';

type Phase = 'idle' | 'running' | 'done' | 'error'

const POLL_MS = 3000
const MAX_MS = 5 * 60 * 1000

/**
 * After an import: run the site audit on the imported pages and say how many
 * issues it found, with a way into SEO Audit.
 */
export function AuditHandoff() {
  const [phase, setPhase] = useState<Phase>('idle')
  const [progress, setProgress] = useState({ done: 0, total: 0 })
  const [issues, setIssues] = useState(0)
  const [error, setError] = useState<string | null>(null)
  const alive = useRef(true)

  useEffect(() => {
    alive.current = true
    return () => {
      alive.current = false
    }
  }, [])

  const countIssues = async () => {
    const d = await getIssuesSummary<{ issues?: unknown }>()
    const list: { affected_pages?: number }[] = Array.isArray(d?.issues) ? d.issues : []
    return list.reduce((sum, i) => sum + (Number(i.affected_pages) || 0), 0)
  }

  const start = async () => {
    setPhase('running')
    setError(null)
    try {
      const { queued } = await triggerSiteAudit()
      setProgress({ done: 0, total: queued })

      const began = Date.now()
      for (;;) {
        if (!alive.current) return
        const batch = await processBatch()
        const s = batch.stats
        const total = Math.max(queued, s.total)
        setProgress({ done: Math.min(total, s.completed + s.failed), total })
        if (s.pending + s.processing === 0 || Date.now() - began > MAX_MS) break
        await new Promise((r) => setTimeout(r, POLL_MS))
      }
      const k = await countIssues()
      if (!alive.current) return
      setIssues(k)
      setPhase('done')
    } catch {
      if (!alive.current) return
      setError(__('The site audit couldn’t start. Your imported data is safe.', 'digispot-ai'))
      setPhase('error')
    }
  }

  return (
    <div className="rounded-md border border-gray-200 bg-white px-3 py-3">
      {phase === 'idle' && (
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <p className="text-sm text-gray-700">{__('Check your imported pages with a site audit.', 'digispot-ai')}</p>
          <Button size="sm" onClick={start} className="shrink-0">
            <Target /> {__('Start your site audit', 'digispot-ai')}
          </Button>
        </div>
      )}
      {phase === 'running' && (
        <div className="space-y-2">
          <p className="text-sm text-gray-700">
            {sprintf(_x('Auditing %1$s pages… %2$s done', '%1$s: total, %2$s: done', 'digispot-ai'), progress.total.toLocaleString(), progress.done.toLocaleString())}
          </p>
          <div className="h-1.5 overflow-hidden rounded-full bg-gray-200">
            <div
              className="h-full bg-brand-500 transition-all"
              style={{ width: `${progress.total ? Math.round((progress.done / progress.total) * 100) : 5}%` }}
            />
          </div>
        </div>
      )}
      {phase === 'done' && (
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <p className="text-sm text-gray-800">
            {interpolate(sprintf(_nx('Your audit found <strong>%s issue</strong> to fix.', 'Your audit found <strong>%s issues</strong> to fix.', issues, '%s: number of issues', 'digispot-ai'), issues.toLocaleString()), { strong: (c) => <strong>{c}</strong> })}
          </p>
          <Link to="/seo-audit" className="inline-flex items-center gap-1 text-sm font-medium text-brand-600 no-underline hover:underline">
            {__('Open SEO Audit', 'digispot-ai')} <ArrowRight size={14} />
          </Link>
        </div>
      )}
      {phase === 'error' && error && (
        <AppNotice variant="error" message={error} action={{ label: __('Try again', 'digispot-ai'), onClick: start }} />
      )}
    </div>
  )
}
