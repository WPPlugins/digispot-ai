"use client"

import { useState } from "react"
import { Loader2, Link as LinkIcon } from "lucide-react"
import { RedirectRow } from "./redirect-row"
import { RedirectsPagination } from "./redirects-pagination"
import { Card, CardContent } from "../ui/card"
import { EmptyState } from "../ui/empty-state"
import type { Redirect } from "../../pages/RedirectsManagement"

interface RedirectsTableProps {
  redirects: Redirect[]
  onDelete: (id: string) => void
  onToggleStatus: (id: string) => void
  currentPage: number
  totalPages: number
  totalItems: number
  onPageChange: (page: number) => void
  loading?: boolean
}

export function RedirectsTable({
  redirects,
  onDelete,
  onToggleStatus,
  currentPage,
  totalPages,
  totalItems,
  onPageChange,
  loading = false,
}: RedirectsTableProps) {
  const [expandedRows, setExpandedRows] = useState<Set<string>>(new Set())

  const toggleRow = (id: string) => {
    const newExpanded = new Set(expandedRows)
    if (newExpanded.has(id)) {
      newExpanded.delete(id)
    } else {
      newExpanded.add(id)
    }
    setExpandedRows(newExpanded)
  }

  if (loading) {
    return (
      <Card>
        <CardContent className="flex flex-col items-center justify-center py-14 text-center">
          <Loader2 className="mb-3 h-7 w-7 animate-spin text-brand-500" />
          <h3 className="text-sm font-semibold text-gray-900">Loading redirects…</h3>
          <p className="mt-1 text-xs text-gray-500">Retrieving configured redirect rules</p>
        </CardContent>
      </Card>
    )
  }

  if (redirects.length === 0) {
    return (
      <Card>
        <EmptyState
          icon={<LinkIcon className="h-8 w-8" />}
          title="No matching redirects"
          description="Try adjusting your search or status filter to see other redirect rules."
        />
      </Card>
    )
  }

  return (
    <div className="space-y-4">
      <Card className="overflow-hidden p-0">
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-left">
            <thead className="border-b border-gray-100 bg-gray-50/80 text-2xs font-semibold uppercase tracking-wider text-gray-500">
              <tr>
                <th scope="col" className="w-16 px-4 py-2.5 text-left">Status</th>
                <th scope="col" className="px-4 py-2.5 text-left">Source</th>
                <th scope="col" className="w-8 px-2 py-2.5 text-center" />
                <th scope="col" className="px-4 py-2.5 text-left">Destination</th>
                <th scope="col" className="px-4 py-2.5 text-left">Type</th>
                <th scope="col" className="px-4 py-2.5 text-left">Hits</th>
                <th scope="col" className="px-4 py-2.5 text-left">Created</th>
                <th scope="col" className="w-14 px-4 py-2.5 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100 bg-white text-xs">
              {redirects.map((redirect) => (
                <RedirectRow
                  key={redirect.id}
                  redirect={redirect}
                  isExpanded={expandedRows.has(redirect.id)}
                  onToggle={() => toggleRow(redirect.id)}
                  onDelete={onDelete}
                  onToggleStatus={onToggleStatus}
                />
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      {totalPages > 1 && (
        <RedirectsPagination
          currentPage={currentPage}
          totalPages={totalPages}
          totalItems={totalItems}
          onPageChange={onPageChange}
        />
      )}
    </div>
  )
}
