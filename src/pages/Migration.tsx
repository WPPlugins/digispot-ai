import { useEffect, useMemo, useState } from 'react'
import { useLocation } from 'react-router-dom'
import { ChevronDown, ChevronUp, Database, ShieldCheck } from 'lucide-react'
import { PageHeader } from '../components/ui/page-header'
import { ListSkeleton } from '../components/ui/skeleton'
import { AppNotice } from '../components/ui/app-notice'
import { EmptyState } from '../components/ui/empty-state'
import { Button } from '../components/ui/button'
import { SourceCard } from '../components/migration/SourceCard'
import { ImportResults } from '../components/migration/ImportResults'
import { AuditHandoff } from '../components/migration/AuditHandoff'
import { MigrationBanner } from '../components/migration/MigrationBanner'
import { RunProgress } from '../components/migration/RunProgress'
import { ImportHistory } from '../components/migration/ImportHistory'
import { useMigrationSources } from '../hooks/useMigrationSources'
import { useMigrationRunner } from '../hooks/useMigrationRunner'
import type { ImportMode, MigrationSource } from '../api/migrationApi'
import { __, _x, sprintf } from '@wordpress/i18n';

export default function Migration() {
  const { sources, headOwner, headOwnerSource, loading, error, refresh, updateSource } = useMigrationSources()
  const { state: run, run: runImport } = useMigrationRunner()
  const location = useLocation()
  const [showAll, setShowAll] = useState(false)
  // ?source=<id> (from the Dashboard prompt, the admin notice or the editor) preselects a source.
  const [selectedId, setSelectedId] = useState<string | null>(() => new URLSearchParams(location.search).get('source'))
  const [showLast, setShowLast] = useState(false)
  const [bannerKey, setBannerKey] = useState(0)
  const [mode, setMode] = useState<ImportMode>('keep')

  const withData = useMemo(() => sources.filter((s) => s.has_data), [sources])
  const visible = showAll ? sources : withData
  const busy = run.phase === 'running'

  // Pre-select the source a returning user most likely wants.
  useEffect(() => {
    if (selectedId || withData.length === 0) return
    const pick =
      withData.find((s) => s.id === headOwnerSource) ??
      withData.find((s) => s.progress && s.progress.status !== 'done') ??
      withData.find((s) => s.active) ??
      withData[0]
    setSelectedId(pick.id)
  }, [withData, selectedId, headOwnerSource])

  const selected = sources.find((s) => s.id === selectedId) ?? null

  const startImport = async (source: MigrationSource, resume: boolean) => {
    setSelectedId(source.id)
    setShowLast(false)
    const progress = await runImport(source, { resume, mode })
    if (progress) {
      // The finish task itself marks the onboarding source done server-side
      // now (Digispot_Onboarding::mark_migration_source_done); no separate
      // POST /onboarding round trip needed here.
      updateSource({ ...source, progress })
    }
    void refresh(true)
    setBannerKey((k) => k + 1)
  }

  const afterUndo = () => {
    void refresh(true)
    setBannerKey((k) => k + 1)
  }

  const runForSelected = run.sourceId !== null && run.sourceId === selected?.id

  return (
    <div className="space-y-4">
      <PageHeader
        title={__('Migration', 'digispot-ai')}
        description={__('Bring titles, descriptions, keywords, social cards and redirects from your previous SEO plugin. Nothing in the old plugin is changed.', 'digispot-ai')}
        icon={<Database size={16} />}
      />

      <MigrationBanner variant="page" onImport={(src) => void startImport(src, false)} refreshKey={bannerKey} />

      {loading && sources.length === 0 && <ListSkeleton rows={3} />}

      {!loading && error && (
        <AppNotice
          variant="error"
          title={__('Couldn\'t check for other SEO plugins.', 'digispot-ai')}
          message={__('Refresh to try again. Nothing has been imported or changed.', 'digispot-ai')}
          action={{ label: __('Retry', 'digispot-ai'), onClick: () => void refresh(true) }}
        />
      )}

      {!error && !(loading && sources.length === 0) && (
        <>
          {withData.length === 0 && !showAll ? (
            <div className="rounded-card border border-gray-200 bg-white shadow-card">
              <EmptyState
                icon={<Database size={32} />}
                title={__('No data from other SEO plugins found', 'digispot-ai')}
                // eslint-disable-next-line digispot-i18n/no-untranslated -- SEO plugin names (migration source list)
                description={sprintf(_x('If %s saved data on this site, it shows up here, even when that plugin is switched off.', '%s: list of SEO plugin names', 'digispot-ai'), 'Yoast SEO, Rank Math, All in One SEO, SEOPress or Redirection')}
                action={
                  <Button size="sm" variant="outline" onClick={() => setShowAll(true)}>
                    {__('Show all sources', 'digispot-ai')}
                  </Button>
                }
              />
            </div>
          ) : (
            <>
              <fieldset className="space-y-1.5 rounded-card border border-gray-200 bg-white px-4 py-3 shadow-card" disabled={busy}>
                <legend className="sr-only">{__('When Digispot already has a value', 'digispot-ai')}</legend>
                <p className="text-sm font-medium text-gray-800">{__('When Digispot already has a value', 'digispot-ai')}</p>
                <label className="flex items-start gap-2 text-sm text-gray-700">
                  <input type="radio" name="digispot-import-mode" className="mt-0.5" checked={mode === 'keep'} onChange={() => setMode('keep')} />
                  <span>{__('Keep it and fill only empty fields (recommended)', 'digispot-ai')}</span>
                </label>
                <label className="flex items-start gap-2 text-sm text-gray-700">
                  <input type="radio" name="digispot-import-mode" className="mt-0.5" checked={mode === 'overwrite'} onChange={() => setMode('overwrite')} />
                  <span>{__('Replace it with the old plugin’s value', 'digispot-ai')}</span>
                </label>
                <p className="flex items-start gap-2 pt-1 text-xs text-gray-600">
                  <ShieldCheck size={14} className="mt-0.5 shrink-0 text-green-600" />
                  {__('Every import can be undone from Import history below, and the old plugin’s data is never changed.', 'digispot-ai')}
                </p>
              </fieldset>
              <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                {visible.map((s) => (
                  <SourceCard
                    key={s.id}
                    source={s}
                    selected={s.id === selectedId}
                    busy={busy}
                    onSelect={(src) => !busy && setSelectedId(src.id)}
                    onImport={startImport}
                  />
                ))}
              </div>
              {sources.length > withData.length && (
                <button
                  type="button"
                  onClick={() => setShowAll((v) => !v)}
                  className="text-sm font-medium text-brand-600 hover:underline"
                >
                  {showAll ? __('Hide sources without data', 'digispot-ai') : sprintf(_x('Show all sources (%s)', '%s: sources count', 'digispot-ai'), sources.length)}
                </button>
              )}
            </>
          )}

          {selected && runForSelected && run.phase !== 'idle' && (
            <div className="space-y-3 rounded-card border border-gray-200 bg-white p-4 shadow-card">
              <RunProgress
                run={run}
                onResume={() => void startImport(selected, true)}
                hint={__('You can leave this page; the import picks up where it stopped when you come back.', 'digispot-ai')}
              />
              {run.phase === 'done' && (
                <>
                  <ImportResults
                    source={selected}
                    totals={run.totals}
                    headOwner={headOwner}
                    onDeactivated={(row) => {
                      if (row) updateSource(row)
                      void refresh(true)
                      setBannerKey((k) => k + 1)
                    }}
                  />
                  <AuditHandoff />
                </>
              )}
            </div>
          )}

          {selected && !runForSelected && selected.progress?.status === 'done' && (
            <div className="rounded-card border border-gray-200 bg-white shadow-card">
              <button
                type="button"
                onClick={() => setShowLast((v) => !v)}
                className="flex w-full items-center justify-between px-4 py-3 text-left text-sm font-medium text-gray-800"
              >
                <span>
                  {selected.progress.finished_at
                    ? sprintf(_x('Last import from %1$s, %2$s', '%1$s: plugin name, %2$s: date', 'digispot-ai'), selected.label, new Date(selected.progress.finished_at * 1000).toLocaleDateString())
                    : sprintf(_x('Last import from %s', '%s: plugin name', 'digispot-ai'), selected.label)}
                </span>
                {showLast ? <ChevronUp size={16} /> : <ChevronDown size={16} />}
              </button>
              {showLast && (
                <div className="border-t border-gray-100 p-4">
                  <ImportResults
                    source={selected}
                    totals={selected.progress.totals}
                    headOwner={headOwner}
                    onDeactivated={(row) => {
                      if (row) updateSource(row)
                      void refresh(true)
                      setBannerKey((k) => k + 1)
                    }}
                  />
                </div>
              )}
            </div>
          )}

          <ImportHistory refreshKey={bannerKey} onChanged={afterUndo} />
        </>
      )}
    </div>
  )
}
