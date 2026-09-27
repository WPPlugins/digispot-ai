"use client"

import { useState, useEffect } from "react"
import { RedirectsHeader } from "../components/redirects-management/redirects-header"
import { RedirectsTable } from "../components/redirects-management/redirects-table"
import { Monitor404Panel } from "../components/redirects-management/Monitor404Panel"
import { EmptyState } from "../components/ui/empty-state"
import { PageHeader } from "../components/ui/page-header"
import { Card, CardContent } from "../components/ui/card"
import { Button } from "../components/ui/button"
import AppNotice from "../components/ui/app-notice"
import { Shuffle, Signpost, AlertCircle, Plus, CheckCircle2, TrendingUp, ShieldAlert } from "lucide-react"
import { redirectsApi, type RedirectData } from "../api/handleRedirects"
import { get404Stats, type Monitor404Stats } from "../api/monitor404Api"
import { AddRedirectDialog } from "../components/redirects-management/add-redirect-dialog"

export type Redirect = RedirectData;

export default function RedirectsManagement() {
  const [activeTab, setActiveTab] = useState<'redirects' | '404'>('redirects')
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
  const itemsPerPage = 10

  useEffect(() => {
    loadData()
  }, [])

  const loadData = async () => {
    try {
      setLoading(true)
      setError(null)
      const [redirectsRes, stats404Res] = await Promise.all([
        redirectsApi.getRedirects(1000, 0),
        get404Stats().catch(() => null),
      ])
      setRedirects(redirectsRes.redirects || [])
      if (stats404Res) {
        setStats404(stats404Res)
        setUnresolved404s(stats404Res.total_urls || 0)
      }
    } catch (err) {
      const errorMessage = err instanceof Error ? err.message : 'Failed to load redirects'
      if (errorMessage.includes('No route was found') || errorMessage.includes('404')) {
        setError('Unable to connect to redirects API. Please refresh the page.')
      } else {
        setError(errorMessage)
      }
      console.error('Failed to load redirects:', err)
    } finally {
      setLoading(false)
    }
  }

  const filteredRedirects = redirects.filter((redirect) => {
    const matchesSearch =
      redirect.sourceUrl.toLowerCase().includes(searchTerm.toLowerCase()) ||
      redirect.targetUrl.toLowerCase().includes(searchTerm.toLowerCase())
    const matchesStatus = statusFilter === "all" || redirect.status === statusFilter
    const matchesType = typeFilter === "all" || redirect.type === typeFilter

    return matchesSearch && matchesStatus && matchesType
  })

  const totalPages = Math.ceil(filteredRedirects.length / itemsPerPage)
  const startIndex = (currentPage - 1) * itemsPerPage
  const paginatedRedirects = filteredRedirects.slice(startIndex, startIndex + itemsPerPage)

  const activeRulesCount = redirects.filter((r) => r.status === 'active').length
  const totalHits = redirects.reduce((sum, r) => sum + (r.hits || 0), 0)

  const handleSearchChange = (value: string) => {
    setSearchTerm(value)
    setCurrentPage(1)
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
  ) => {
    try {
      const sourcePath = newRedirect.sourceUrl.startsWith('http')
        ? new URL(newRedirect.sourceUrl).pathname
        : newRedirect.sourceUrl;

      const response = await redirectsApi.createRedirect({
        old_url: sourcePath,
        new_url: newRedirect.targetUrl,
        redirect_type: parseInt(newRedirect.type),
      });

      if (response.success) {
        setRedirects([response.data, ...redirects])
        setCurrentPage(1)
      }
    } catch (err) {
      console.error('Failed to create redirect:', err)
      setError(err instanceof Error ? err.message : 'Failed to create redirect')
    }
  }

  const handleDeleteRedirect = async (id: string) => {
    try {
      const response = await redirectsApi.deleteRedirect(id);
      if (response.success) {
        setRedirects(redirects.filter((r) => r.id !== id))
        const newFilteredCount = redirects
          .filter((r) => r.id !== id)
          .filter((redirect) => {
            const matchesSearch =
              redirect.sourceUrl.toLowerCase().includes(searchTerm.toLowerCase()) ||
              redirect.targetUrl.toLowerCase().includes(searchTerm.toLowerCase())
            const matchesStatus = statusFilter === "all" || redirect.status === statusFilter
            const matchesType = typeFilter === "all" || redirect.type === typeFilter
            return matchesSearch && matchesStatus && matchesType
          }).length
        const newTotalPages = Math.ceil(newFilteredCount / itemsPerPage)
        if (currentPage > newTotalPages && newTotalPages > 0) {
          setCurrentPage(newTotalPages)
        }
      }
    } catch (err) {
      console.error('Failed to delete redirect:', err)
      setError(err instanceof Error ? err.message : 'Failed to delete redirect')
    }
  }

  const handleToggleStatus = async (id: string) => {
    try {
      const response = await redirectsApi.toggleRedirectStatus(id);
      if (response.success) {
        setRedirects(
          redirects.map((r) => (r.id === id ? response.data : r))
        )
      }
    } catch (err) {
      console.error('Failed to toggle redirect status:', err)
      setError(err instanceof Error ? err.message : 'Failed to toggle redirect status')
    }
  }

  return (
    <div className="space-y-4 max-w-full mx-auto">
      <PageHeader
        title="Redirects"
        description="Manage 301/302 rules and resolve 404 traffic to preserve search equity."
        icon={<Shuffle size={16} />}
        actions={
          activeTab === 'redirects' ? (
            <Button size="sm" onClick={() => setShowAddDialog(true)}>
              <Plus size={14} />
              Add redirect
            </Button>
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
                <p className="text-2xs font-medium uppercase tracking-wider text-gray-500">Active redirects</p>
                <p className="text-lg font-semibold tabular-nums leading-tight text-gray-900">
                  {activeRulesCount}
                  <span className="ml-1 text-xs font-normal text-gray-400">/ {redirects.length}</span>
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
                <p className="text-2xs font-medium uppercase tracking-wider text-gray-500">Traffic routed</p>
                <p className="text-lg font-semibold tabular-nums leading-tight text-gray-900">
                  {totalHits.toLocaleString()}
                  <span className="ml-1 text-xs font-normal text-gray-400">hits</span>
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
                <p className="text-2xs font-medium uppercase tracking-wider text-gray-500">404 need review</p>
                <p className={`text-lg font-semibold tabular-nums leading-tight ${
                  (stats404?.needs_review ?? 0) > 0 ? 'text-amber-700' : 'text-gray-900'
                }`}>
                  {stats404?.needs_review ?? 0}
                  <span className="ml-1 text-xs font-normal text-gray-400">
                    of {unresolved404s}
                  </span>
                </p>
              </div>
            </div>
          </CardContent>
        </Card>
      </div>

      <div className="border-b border-gray-200">
        <nav className="flex gap-1" role="tablist" aria-label="Redirect views">
          <button
            type="button"
            role="tab"
            aria-selected={activeTab === 'redirects'}
            onClick={() => setActiveTab('redirects')}
            className={`inline-flex items-center gap-1.5 border-b-2 px-3 py-2.5 text-sm font-medium transition-colors ${
              activeTab === 'redirects'
                ? 'border-brand-500 text-brand-600'
                : 'border-transparent text-gray-600 hover:border-gray-300 hover:text-gray-900'
            }`}
          >
            <Shuffle size={14} />
            Redirect rules
            <span className="rounded-full bg-gray-100 px-1.5 py-0.5 text-2xs tabular-nums text-gray-600">
              {redirects.length}
            </span>
          </button>
          <button
            type="button"
            role="tab"
            aria-selected={activeTab === '404'}
            onClick={() => setActiveTab('404')}
            className={`inline-flex items-center gap-1.5 border-b-2 px-3 py-2.5 text-sm font-medium transition-colors ${
              activeTab === '404'
                ? 'border-brand-500 text-brand-600'
                : 'border-transparent text-gray-600 hover:border-gray-300 hover:text-gray-900'
            }`}
          >
            <AlertCircle size={14} className={(stats404?.needs_review ?? 0) > 0 ? 'text-amber-500' : undefined} />
            404 monitor
            {unresolved404s > 0 && (
              <span className={`rounded-full px-1.5 py-0.5 text-2xs tabular-nums ${
                (stats404?.needs_review ?? 0) > 0
                  ? 'bg-amber-50 text-amber-800'
                  : 'bg-gray-100 text-gray-600'
              }`}>
                {(stats404?.needs_review ?? 0) > 0 ? `${stats404?.needs_review} review` : unresolved404s}
              </span>
            )}
          </button>
        </nav>
      </div>

      {error && (
        <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />
      )}

      {activeTab === '404' ? (
        <Monitor404Panel onRedirectCreated={loadData} />
      ) : (
        <>
          <RedirectsHeader
            searchTerm={searchTerm}
            onSearchChange={handleSearchChange}
            statusFilter={statusFilter}
            onStatusFilterChange={handleStatusFilterChange}
            typeFilter={typeFilter}
            onTypeFilterChange={handleTypeFilterChange}
            totalCount={filteredRedirects.length}
          />

          {!loading && redirects.length === 0 ? (
            <Card>
              <EmptyState
                icon={<Signpost size={36} />}
                title="No redirects yet"
                description="Add rules to route changed URLs to their new destinations. You can also turn 404s into redirects from the 404 monitor."
                action={
                  <Button size="sm" onClick={() => setShowAddDialog(true)}>
                    <Plus size={14} />
                    Create first redirect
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
              totalItems={filteredRedirects.length}
              onPageChange={setCurrentPage}
              loading={loading}
            />
          )}

          <AddRedirectDialog
            open={showAddDialog}
            onOpenChange={setShowAddDialog}
            onSubmit={(redirect) => {
              handleAddRedirect(redirect)
              setShowAddDialog(false)
            }}
          />
        </>
      )}
    </div>
  )
}
