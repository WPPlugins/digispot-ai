import { Database, Download, RefreshCw, CheckCircle2 } from 'lucide-react'
import { Badge } from '../ui/badge'
import { Button } from '../ui/button'
import type { MigrationSource } from '../../api/migrationApi'
import { __, _x, sprintf } from '@wordpress/i18n';

interface SourceCardProps {
  source: MigrationSource
  selected?: boolean
  busy?: boolean
  onImport: (source: MigrationSource, resume: boolean) => void
  onSelect?: (source: MigrationSource) => void
}

function Tile({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-md border border-gray-100 bg-gray-50 px-2.5 py-2 sm:px-3">
      <p className="text-3xs leading-tight text-gray-500">{label}</p>
      <p className="text-sm font-semibold text-gray-900 tabular-nums">{value}</p>
    </div>
  )
}

/**
 * One source plugin: status, what it holds, one primary action.
 */
export function SourceCard({ source, selected = false, busy = false, onImport, onSelect }: SourceCardProps) {
  const p = source.progress
  const resumable = !!p && (p.status === 'running' || p.status === 'failed')
  const done = p?.status === 'done'
  const supportsPosts = source.supports.includes('postmeta')
  const supportsSettings = source.supports.includes('settings')

  let action = sprintf(_x('Import from %s', '%s: label', 'digispot-ai'), source.label)
  let Icon = Download
  if (resumable) {
    action = __('Resume import', 'digispot-ai')
    Icon = RefreshCw
  } else if (done) {
    action = __('Run import again', 'digispot-ai')
    Icon = RefreshCw
  }

  return (
    <div
      className={`rounded-card border bg-white p-4 shadow-card transition-colors ${
        selected ? 'border-brand-500 ring-1 ring-brand-500/30' : 'border-gray-200'
      } ${onSelect ? 'cursor-pointer' : ''}`}
      onClick={onSelect ? () => onSelect(source) : undefined}
    >
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="flex min-w-0 items-center gap-2.5">
          <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-500">
            <Database size={16} />
          </span>
          <div className="min-w-0">
            <p className="truncate text-sm font-semibold text-gray-900">{source.label}</p>
            <div className="mt-0.5 flex flex-wrap items-center gap-1.5">
              {source.active ? (
                <Badge size="xs" variant="success">{__('Active', 'digispot-ai')}</Badge>
              ) : source.has_data ? (
                <Badge size="xs">{__('Deactivated, data found', 'digispot-ai')}</Badge>
              ) : (
                <Badge size="xs" variant="outline">{__('No data found', 'digispot-ai')}</Badge>
              )}
              {done && (
                <span className="inline-flex items-center gap-1 text-xs text-green-700">
                  <CheckCircle2 size={12} /> {__('Imported', 'digispot-ai')}
                </span>
              )}
            </div>
          </div>
        </div>
      </div>

      <div className={`mt-3 grid gap-2 ${supportsPosts ? 'grid-cols-3' : 'grid-cols-2'}`}>
        {supportsPosts && <Tile label={__('Pages with SEO data', 'digispot-ai')} value={source.counts.posts.toLocaleString()} />}
        <Tile
          label={source.counts.redirects_total > source.counts.redirects ? __('Redirects to import', 'digispot-ai') : __('Redirects', 'digispot-ai')}
          value={
            source.counts.redirects_total > source.counts.redirects
              ? sprintf(_x('%1$s of %2$s', '%1$s: redirects that can be imported, %2$s: all redirects', 'digispot-ai'), source.counts.redirects.toLocaleString(), source.counts.redirects_total.toLocaleString())
              : source.counts.redirects.toLocaleString()
          }
        />
        {supportsSettings && <Tile label={__('Site settings', 'digispot-ai')} value={source.counts.settings ? 'Found' : 'None'} />}
      </div>

      {source.source_note && <p className="mt-2 text-xs text-amber-700">{source.source_note}</p>}
      {resumable && p && (
        <p className="mt-2 text-xs text-gray-600">
          {sprintf(_x('Stopped part-way: %1$s of %2$s pages done.', '%1$s: processed posts, %2$s: posts', 'digispot-ai'), p.totals.processed_posts.toLocaleString(), source.counts.posts.toLocaleString())}
        </p>
      )}

      <div className="mt-3">
        <Button
          size="sm"
          variant={done ? 'outline' : 'default'}
          disabled={!source.has_data || busy}
          onClick={(e) => {
            e.stopPropagation()
            onImport(source, resumable)
          }}
          className="w-full sm:w-auto"
        >
          <Icon /> {action}
        </Button>
      </div>
    </div>
  )
}
