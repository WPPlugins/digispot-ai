"use client"

import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "../ui/select"
import { Button } from "../ui/button"
import { Card, CardContent } from "../ui/card"
import { SearchInput } from "../ui/search-input"
import { X, Filter } from "lucide-react"
import { __, _nx, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';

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
                <SelectValue placeholder={__('All Status', 'digispot-ai')} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{__('All status', 'digispot-ai')}</SelectItem>
                <SelectItem value="active">{__('Active only', 'digispot-ai')}</SelectItem>
                <SelectItem value="inactive">{__('Inactive only', 'digispot-ai')}</SelectItem>
              </SelectContent>
            </Select>

            <Select value={typeFilter} onValueChange={onTypeFilterChange as (value: string) => void}>
              <SelectTrigger className="h-9 w-40 rounded-md border-gray-300 bg-white text-xs font-medium text-gray-700">
                <SelectValue placeholder={__('All Types', 'digispot-ai')} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{__('All types', 'digispot-ai')}</SelectItem>
                <SelectItem value="301">{__('301 — Permanent', 'digispot-ai')}</SelectItem>
                <SelectItem value="302">{__('302 — Temporary', 'digispot-ai')}</SelectItem>
                <SelectItem value="307">{__('307 — Temp (method)', 'digispot-ai')}</SelectItem>
                <SelectItem value="308">{__('308 — Perm (method)', 'digispot-ai')}</SelectItem>
              </SelectContent>
            </Select>

            <SearchInput
              containerClassName="relative min-w-[220px] max-w-sm flex-1"
              value={searchTerm}
              onChange={onSearchChange}
              placeholder={__('Search source or destination…', 'digispot-ai')}
              className="h-9 rounded-md"
              aria-label={__('Search redirects', 'digispot-ai')}
            />

            {hasActiveFilters && (
              <Button type="button" variant="secondary" size="sm" onClick={clearFilters}>
                <X size={13} />
                {__('Clear', 'digispot-ai')}
              </Button>
            )}
          </div>

          <div className="inline-flex items-center gap-1.5 rounded-md border border-gray-200 bg-gray-50 px-3 py-1.5 text-xs tabular-nums text-gray-600">
            <Filter size={13} className="text-brand-600" />
            {interpolate(sprintf(_nx('<n>%s</n> rule', '<n>%s</n> rules', totalCount, '%s: number of redirect rules', 'digispot-ai'), totalCount), { n: (c) => <span className="font-semibold text-gray-900">{c}</span> })}
          </div>
        </div>
      </CardContent>
    </Card>
  )
}
