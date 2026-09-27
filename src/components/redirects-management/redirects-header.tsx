"use client"

import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "../ui/select"
import { Button } from "../ui/button"
import { Card, CardContent } from "../ui/card"
import { SearchInput } from "../ui/search-input"
import { X, Filter } from "lucide-react"

interface RedirectsHeaderProps {
  searchTerm: string
  onSearchChange: (value: string) => void
  statusFilter: "all" | "active" | "inactive"
  onStatusFilterChange: (value: "all" | "active" | "inactive") => void
  typeFilter: "all" | "301" | "302" | "307" | "308"
  onTypeFilterChange: (value: "all" | "301" | "302" | "307" | "308") => void
  totalCount: number
}

export function RedirectsHeader({
  searchTerm,
  onSearchChange,
  statusFilter,
  onStatusFilterChange,
  typeFilter,
  onTypeFilterChange,
  totalCount,
}: RedirectsHeaderProps) {
  const hasActiveFilters = searchTerm || statusFilter !== "all" || typeFilter !== "all"

  const clearFilters = () => {
    onSearchChange("")
    onStatusFilterChange("all")
    onTypeFilterChange("all")
  }

  return (
    <Card>
      <CardContent className="pt-3 pb-3">
        <div className="flex flex-col items-stretch justify-between gap-3 lg:flex-row lg:items-center">
          <div className="flex flex-1 flex-wrap items-center gap-2">
            <Select value={statusFilter} onValueChange={onStatusFilterChange as (value: string) => void}>
              <SelectTrigger className="h-9 w-36 rounded-md border-gray-300 bg-white text-xs font-medium text-gray-700">
                <SelectValue placeholder="All Status" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All status</SelectItem>
                <SelectItem value="active">Active only</SelectItem>
                <SelectItem value="inactive">Inactive only</SelectItem>
              </SelectContent>
            </Select>

            <Select value={typeFilter} onValueChange={onTypeFilterChange as (value: string) => void}>
              <SelectTrigger className="h-9 w-40 rounded-md border-gray-300 bg-white text-xs font-medium text-gray-700">
                <SelectValue placeholder="All Types" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All types</SelectItem>
                <SelectItem value="301">301 — Permanent</SelectItem>
                <SelectItem value="302">302 — Temporary</SelectItem>
                <SelectItem value="307">307 — Temp (method)</SelectItem>
                <SelectItem value="308">308 — Perm (method)</SelectItem>
              </SelectContent>
            </Select>

            <SearchInput
              containerClassName="relative min-w-[220px] max-w-sm flex-1"
              value={searchTerm}
              onChange={onSearchChange}
              placeholder="Search source or destination…"
              className="h-9 rounded-md"
              aria-label="Search redirects"
            />

            {hasActiveFilters && (
              <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>
                <X size={13} />
                Clear
              </Button>
            )}
          </div>

          <div className="inline-flex items-center gap-1.5 rounded-md border border-gray-200 bg-gray-50 px-3 py-1.5 text-xs tabular-nums text-gray-600">
            <Filter size={13} className="text-brand-600" />
            <span className="font-semibold text-gray-900">{totalCount}</span>
            <span>rule{totalCount !== 1 ? 's' : ''}</span>
          </div>
        </div>
      </CardContent>
    </Card>
  )
}
