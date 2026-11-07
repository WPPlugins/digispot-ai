"use client"

import { useState, useEffect, useCallback, useRef } from "react"
import { useSearchParams } from "react-router-dom"
import { viewTabClass, viewTabListClass } from '../components/ui/tabs'
import { RedirectsHeader } from "../components/redirects-management/redirects-header"
import { RedirectsTable } from "../components/redirects-management/redirects-table"
import { Monitor404Panel } from "../components/redirects-management/Monitor404Panel"
import { SuggestedRedirects } from "../components/redirects-management/SuggestedRedirects"
import { EmptyState } from "../components/ui/empty-state"
import { PageHeader } from "../components/ui/page-header"
import { Card, CardContent } from "../components/ui/card"
import { Button } from "../components/ui/button"
import AppNotice from "../components/ui/app-notice"
import { AppSelect } from "../components/ui/app-select"
import { Shuffle, Signpost, AlertCircle, Plus, CheckCircle2, TrendingUp, ShieldAlert, Download, Upload } from "lucide-react"
import { redirectsApi, type RedirectData, type RedirectExtras, type RedirectFilters } from "../api/handleRedirects"
import { get404Stats, type Monitor404Stats } from "../api/monitor404Api"
import { AddRedirectDialog } from "../components/redirects-management/add-redirect-dialog"
import { ImportRedirectsDialog } from "../components/redirects-management/ImportRedirectsDialog"
import { __, _x, sprintf } from '@wordpress/i18n';

export type Redirect = RedirectData;

export default function RedirectsManagement() {
  // `?view=404` opens the 404 log (the Overview's "Unresolved 404s" links here).
  const [searchParams] = useSearchParams()
  const [activeTab, setActiveTab] = useState<'redirects' | '404'>(searchParams.get('view') === '404' ? '404' : 'redirects')
  const [redirects, setRedirects] = useState<Redirect[]>([])
  const [stats404, setStats404] = useState<Monitor404Stats | null>(null)
  const [unresolved404s, setUnresolved404s] = useState<number>(0)
  const [searchTerm, setSearchTerm] = useState("")
  const [statusFilter, setStatusFilter] = useState<"all" | "active" | "inactive">("all")
  const [typeFilter, setTypeFilter] = useState<"all" | "301" | "302" | "307" | "308">("all")
  const [currentPage, setCurrentPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [showAddDialog, setShowAddDialog] = useState(false)
  const [showImport, setShowImport] = useState(false)
  const [groups, setGroups] = useState<{ name: string; count: number }[]>([])
  const [groupFilter, setGroupFilter] = useState("")
  const [scheduleFilter, setScheduleFilter] = useState<"all" | "scheduled" | "expired">("all")
  const [selected, setSelected] = useState<Set<string>>(new Set())
  const [moveTo, setMoveTo] = useState("")
  const [notice, setNotice] = useState("")
  const [filteredTotal, setFilteredTotal] = useState(0)
  const [summary, setSummary] = useState({ total: 0, active: 0, hits: 0 })
  const [search, setSearch] = useState("")
  const itemsPerPage = 10
  const requestId = useRef(0)

  // Search waits for a pause in typing; the server filters every redirect, not just one page.
  useEffect(() => {
    const t = window.setTimeout(() => setSearch(searchTerm.trim()), 300)
    return () => window.clearTimeout(t)
  }, [searchTerm])

  const loadData = useCallback(async () => {
    const id = ++requestId.current
    const filters: RedirectFilters = {
      search,
      status: statusFilter === "all" ? undefined : statusFilter,
      type: typeFilter === "all" ? undefined : typeFilter,
      group: groupFilter,
      state: scheduleFilter === "all" ? undefined : scheduleFilter,
    }
    try {
      setLoading(true)
      setError(null)
      const [redirectsRes, stats404Res] = await Promise.all([
        redirectsApi.getRedirects(itemsPerPage, (currentPage - 1) * itemsPerPage, filters),
        get404Stats().catch(() => null),
      ])
      if (id !== requestId.current) return // A newer filter/page request won.
      const total = redirectsRes.total || 0
      if (currentPage > 1 && (redirectsRes.redirects || []).length === 0 && total > 0) {
        setCurrentPage(Math.ceil(total / itemsPerPage)) // The last page emptied (delete).
        return
      }
      setRedirects(redirectsRes.redirects || [])
      setFilteredTotal(total)
      setSummary(redirectsRes.summary ?? { total, active: 0, hits: 0 })
      setGroups(redirectsRes.groups || [])
      setSelected(new Set())
      if (stats404Res) {
        setStats404(stats404Res)
        setUnresolved404s(stats404Res.total_urls || 0)
      }
    } catch (err) {
      const errorMessage = err instanceof Error ? err.message : __('Failed to load redirects', 'digispot-ai')
      if (errorMessage.includes('No route was found') || errorMessage.includes('404')) {
        setError(__('Unable to connect to redirects API. Please refresh the page.', 'digispot-ai'))
      } else {
        setError(errorMessage)
      }
      console.error('Failed to load redirects:', err)
    } finally {
      if (id === requestId.current) setLoading(false)
    }
  }, [search, statusFilter, typeFilter, groupFilter, scheduleFilter, currentPage])

  useEffect(() => {
    loadData()
  }, [loadData])

  useEffect(() => {
    setCurrentPage(1)
  }, [search])

  const selectOne = (id: string, on: boolean) => {
    const next = new Set(selected)
    if (on) next.add(id)
    else next.delete(id)
    setSelected(next)
  }

  const runBulk = async (action: 'enable' | 'pause' | 'delete' | 'group') => {
    if (selected.size === 0) return
    try {
      const res = await redirectsApi.bulk(Array.from(selected), action, action === 'group' ? moveTo.trim() : '')
      const loops = res.skipped_loops ?? 0
      setNotice(
        sprintf(_x('%d redirects updated.', '%d: count', 'digispot-ai'), res.updated) +
          (loops > 0 ? ' ' + sprintf(_x('%d left off because turning them on would create a redirect loop.', '%d: count', 'digispot-ai'), loops) : '')
      )
      setMoveTo("")
      await loadData()
    } catch (err) {
      setError(err instanceof Error ? err.message : __('The change could not be saved.', 'digispot-ai'))
    }
  }

  const exportCsv = async () => {
    try {
      const res = await redirectsApi.exportCsv()
      const url = URL.createObjectURL(new Blob([res.csv], { type: 'text/csv;charset=utf-8' }))
      const a = document.createElement('a')
      a.href = url
      a.download = res.filename
      a.click()
      URL.revokeObjectURL(url)
    } catch (err) {
      setError(err instanceof Error ? err.message : __('Export failed.', 'digispot-ai'))
    }
  }

  const totalPages = Math.ceil(filteredTotal / itemsPerPage)
  const paginatedRedirects = redirects

  const activeRulesCount = summary.active
  const totalHits = summary.hits

  const handleSearchChange = (value: string) => {
    setSearchTerm(value)
  }

  const handleStatusFilterChange = (value: "all" | "active" | "inactive") => {
    setStatusFilter(value)
    setCurrentPage(1)
  }

  const handleTypeFilterChange = (value: "all" | "301" | "302" | "307" | "308") => {
    setTypeFilter(value)
    setCurrentPage(1)
  }

  const handleAddRedirect = async (
    newRedirect: Omit<
      Redirect,
      "id" | "hits" | "lastHit" | "createdAt" | "scheme" | "host" | "path" | "statusMessage"
    >,
    extras: RedirectExtras = {},
  ) => {
    try {
      const sourcePath = newRedirect.sourceUrl.startsWith('http')
        ? new URL(newRedirect.sourceUrl).pathname
        : newRedirect.sourceUrl;

      const response = await redirectsApi.createRedirect({
        old_url: sourcePath,
        new_url: newRedirect.targetUrl,
        redirect_type: parseInt(newRedirect.type),
        ...extras,
      });

      if (response.success) {
        if (currentPage === 1) await loadData()
        else setCurrentPage(1)
      }
    } catch (err) {
      console.error('Failed to create redirect:', err)
      setError(err instanceof Error ? err.message : __('Failed to create redirect', 'digispot-ai'))
    }
  }

  const handleDeleteRedirect = async (id: string) => {
    try {
      const response = await redirectsApi.deleteRedirect(id);
      if (response.success) {
        await loadData()
      }
    } catch (err) {
      console.error('Failed to delete redirect:', err)
      setError(err instanceof Error ? err.message : __('Failed to delete redirect', 'digispot-ai'))
    }
  }

  const handleToggleStatus = async (id: string) => {
    try {
      const response = await redirectsApi.toggleRedirectStatus(id);
      if (response.success) {
        await loadData() // The row may leave the filtered list; the active count changes.
      }
    } catch (err) {
      console.error('Failed to toggle redirect status:', err)
      setError(err instanceof Error ? err.message : __('Failed to toggle redirect status', 'digispot-ai'))
    }
  }

  return (
    <div className="space-y-4 max-w-full mx-auto">
      <PageHeader
        title={__('Redirects', 'digispot-ai')}
        description={__('Manage 301/302 rules and resolve 404 traffic to preserve search equity.', 'digispot-ai')}
        icon={<Shuffle size={16} />}
        actions={
          activeTab === 'redirects' ? (
            <div className="flex flex-wrap gap-2">
              <Button size="sm" variant="outline" onClick={exportCsv}>
                <Download size={14} />
                {__('Export CSV', 'digispot-ai')}
              </Button>
              <Button size="sm" variant="outline" onClick={() => setShowImport(true)}>
                <Upload size={14} />
                {__('Import CSV', 'digispot-ai')}
              </Button>
              <Button size="sm" onClick={() => setShowAddDialog(true)}>
                <Plus size={14} />
                {__('Add redirect', 'digispot-ai')}
              </Button>
            </div>
          ) : undefined
        }
      />

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Card>
          <CardContent className="pt-3 pb-3">
            <div className="flex items-center gap-3">
              <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600">
                <CheckCircle2 size={18} />
              </div>
              <div className="min-w-0">
                <p className="text-2xs font-medium uppercase tracking-wider text-gray-500">{__('Active redirects', 'digispot-ai')}</p>
                <p className="text-lg font-semibold tabular-nums leading-tight text-gray-900">
                  {activeRulesCount}
                  <span className="ml-1 text-xs font-normal text-gray-400">/ {summary.total}</span>
                </p>
              </div>
            </div>
          </CardContent>
        </Card>

        <Card>
          <CardContent className="pt-3 pb-3">
            <div className="flex items-center gap-3">
              <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-600">
                <TrendingUp size={18} />
              </div>
              <div className="min-w-0">
                <p className="text-2xs font-medium uppercase tracking-wider text-gray-500">{__('Traffic routed', 'digispot-ai')}</p>
                <p className="text-lg font-semibold tabular-nums leading-tight text-gray-900">
                  {totalHits.toLocaleString()}
                  <span className="ml-1 text-xs font-normal text-gray-400">{__('hits', 'digispot-ai')}</span>
                </p>
              </div>
            </div>
          </CardContent>
        </Card>

        <Card>
          <CardContent className="pt-3 pb-3">
            <div className="flex items-center gap-3">
              <div className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${
                (stats404?.needs_review ?? 0) > 0 ? 'bg-amber-50 text-amber-600' : 'bg-gray-100 text-gray-600'
              }`}>
                <ShieldAlert size={18} />
              </div>
              <div className="min-w-0">
                <p className="text-2xs font-medium uppercase tracking-wider text-gray-500">{__('404 need review', 'digispot-ai')}</p>
                <p className={`text-lg font-semibold tabular-nums leading-tight ${
                  (stats404?.needs_review ?? 0) > 0 ? 'text-amber-700' : 'text-gray-900'
                }`}>
                  {stats404?.needs_review ?? 0}
                  <span className="ml-1 text-xs font-normal text-gray-400">
                    {sprintf(_x('of %s', '%s: unresolved404s', 'digispot-ai'), unresolved404s)}
                  </span>
                </p>
              </div>
            </div>
          </CardContent>
        </Card>
      </div>

      <div>
        <nav className={viewTabListClass} role="tablist" aria-label={__('Redirect views', 'digispot-ai')}>
          <button
            type="button"
            role="tab"
            aria-selected={activeTab === 'redirects'}
            onClick={() => setActiveTab('redirects')}
            className={viewTabClass(activeTab === 'redirects')}
          >
            <Shuffle size={14} />
            {__('Redirect rules', 'digispot-ai')}
            <span className="rounded-full bg-gray-100 px-1.5 py-0.5 text-2xs tabular-nums text-gray-600">
              {summary.total}
            </span>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={activeTab === '404'}
            onClick={() => setActiveTab('404')}
            className={viewTabClass(activeTab === '404')}
          >
            <AlertCircle size={14} className={(stats404?.needs_review ?? 0) > 0 ? 'text-amber-500' : undefined} />
            {__('404 monitor', 'digispot-ai')}
            {unresolved404s > 0 && (
              <span className={`rounded-full px-1.5 py-0.5 text-2xs tabular-nums ${
                (stats404?.needs_review ?? 0) > 0
                  ? 'bg-amber-50 text-amber-800'
                  : 'bg-gray-100 text-gray-600'
              }`}>
                {(stats404?.needs_review ?? 0) > 0 ? sprintf(_x('%s review', '%s: needs review', 'digispot-ai'), stats404?.needs_review) : unresolved404s}
              </span>
            )}
          </button>
        </nav>
      </div>

      {error && (
        <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />
      )}
      {notice && <AppNotice variant="success" message={notice} autoDismissMs={4000} onDismiss={() => setNotice("")} />}

      {activeTab === '404' ? (
        <Monitor404Panel onRedirectCreated={loadData} />
      ) : (
        <>
          <SuggestedRedirects onAccepted={loadData} />

          <RedirectsHeader
            searchTerm={searchTerm}
            onSearchChange={handleSearchChange}
            statusFilter={statusFilter}
            onStatusFilterChange={handleStatusFilterChange}
            typeFilter={typeFilter}
            onTypeFilterChange={handleTypeFilterChange}
            totalCount={filteredTotal}
          />

          {summary.total > 0 && (
            <div className="flex flex-wrap items-center gap-2 text-xs">
              {groups.length > 0 && (
                <AppSelect
                  size="sm"
                  className="w-auto min-w-[9rem]"
                  value={groupFilter}
                  onChange={(v) => { setGroupFilter(v); setCurrentPage(1) }}
                  aria-label={__('Group', 'digispot-ai')}
                  options={[
                    { value: '', label: __('All groups', 'digispot-ai') },
                    ...groups.map((g) => ({
                      value: g.name,
                      label: sprintf(_x('%1$s (%2$d)', '%1$s: group, %2$d: count', 'digispot-ai'), g.name, g.count),
                    })),
                  ]}
                />
              )}
              <AppSelect
                size="sm"
                className="w-auto min-w-[9rem]"
                value={scheduleFilter}
                onChange={(v) => { setScheduleFilter(v as "all" | "scheduled" | "expired"); setCurrentPage(1) }}
                aria-label={__('Schedule', 'digispot-ai')}
                options={[
                  { value: 'all', label: __('Any schedule', 'digispot-ai') },
                  { value: 'scheduled', label: __('Scheduled', 'digispot-ai') },
                  { value: 'expired', label: __('Expired', 'digispot-ai') },
                ]}
              />
            </div>
          )}

          {selected.size > 0 && (
            <div className="flex flex-wrap items-center gap-2 rounded-lg border border-brand-200 bg-brand-50/60 px-3 py-2 text-xs">
              <span className="font-medium text-gray-800">{sprintf(_x('%d selected', '%d: count', 'digispot-ai'), selected.size)}</span>
              <Button size="sm" variant="outline" onClick={() => runBulk('enable')}>{__('Enable', 'digispot-ai')}</Button>
              <Button size="sm" variant="outline" onClick={() => runBulk('pause')}>{__('Pause', 'digispot-ai')}</Button>
              <input
                list="digispot-redirect-groups-bulk"
                className="w-40 rounded-md border border-gray-300 bg-white px-2 py-1.5"
                placeholder={__('Group name', 'digispot-ai')}
                maxLength={60}
                value={moveTo}
                onChange={(e) => setMoveTo(e.target.value)}
              />
              <datalist id="digispot-redirect-groups-bulk">
                {groups.map((g) => <option key={g.name} value={g.name} />)}
              </datalist>
              <Button size="sm" variant="outline" onClick={() => runBulk('group')}>{moveTo.trim() ? __('Move to group', 'digispot-ai') : __('Remove from group', 'digispot-ai')}</Button>
              <Button size="sm" variant="ghost" className="text-rose-700" onClick={() => runBulk('delete')}>{__('Delete', 'digispot-ai')}</Button>
              <Button size="sm" variant="ghost" onClick={() => setSelected(new Set())}>{__('Clear', 'digispot-ai')}</Button>
            </div>
          )}

          {!loading && summary.total === 0 ? (
            <Card>
              <EmptyState
                icon={<Signpost size={36} />}
                title={__('No redirects yet', 'digispot-ai')}
                description={__('Add rules to route changed URLs to their new destinations. You can also turn 404s into redirects from the 404 monitor.', 'digispot-ai')}
                action={
                  <Button size="sm" onClick={() => setShowAddDialog(true)}>
                    <Plus size={14} />
                    {__('Create first redirect', 'digispot-ai')}
                  </Button>
                }
              />
            </Card>
          ) : (
            <RedirectsTable
              redirects={loading ? [] : paginatedRedirects}
              onDelete={handleDeleteRedirect}
              onToggleStatus={handleToggleStatus}
              currentPage={currentPage}
              totalPages={totalPages}
              totalItems={filteredTotal}
              onPageChange={setCurrentPage}
              loading={loading}
              selected={selected}
              onSelect={selectOne}
              onSelectPage={(on) => {
                const next = new Set(selected)
                paginatedRedirects.forEach((r) => (on ? next.add(r.id) : next.delete(r.id)))
                setSelected(next)
              }}
            />
          )}

          <AddRedirectDialog
            open={showAddDialog}
            onOpenChange={setShowAddDialog}
            onSubmit={(redirect, extras) => {
              handleAddRedirect(redirect, extras)
              setShowAddDialog(false)
            }}
            groups={groups.map((g) => g.name)}
          />
          <ImportRedirectsDialog open={showImport} onOpenChange={setShowImport} onImported={loadData} />
        </>
      )}
    </div>
  )
}
