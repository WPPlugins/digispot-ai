"use client"

import { Button } from "../ui/button"
import { ChevronLeft, ChevronRight, MoreHorizontal } from "lucide-react"
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';

interface RedirectsPaginationProps {
  currentPage: number
  totalPages: number
  totalItems: number
  onPageChange: (page: number) => void
}

export function RedirectsPagination({ currentPage, totalPages, totalItems, onPageChange }: RedirectsPaginationProps) {
  const getVisiblePages = () => {
    const delta = 2
    const range = []
    const rangeWithDots = []

    for (let i = Math.max(2, currentPage - delta); i <= Math.min(totalPages - 1, currentPage + delta); i++) {
      range.push(i)
    }

    if (currentPage - delta > 2) {
      rangeWithDots.push(1, "...")
    } else {
      rangeWithDots.push(1)
    }

    rangeWithDots.push(...range)

    if (currentPage + delta < totalPages - 1) {
      rangeWithDots.push("...", totalPages)
    } else if (totalPages > 1) {
      rangeWithDots.push(totalPages)
    }

    return rangeWithDots
  }

  const visiblePages = getVisiblePages()
  const startItem = (currentPage - 1) * 10 + 1
  const endItem = Math.min(currentPage * 10, totalItems)

  return (
    <div className="flex items-center justify-between bg-white border border-gray-200 rounded-card shadow-card p-4">
        <div className="flex items-center gap-1.5 text-sm text-gray-600">
          {interpolate(
            sprintf(_x('Showing <b>%1$s</b> to <b>%2$s</b> of <b>%3$s</b> results', '%1$s: first row shown, %2$s: last row shown, %3$s: total rows', 'digispot-ai'), startItem, endItem, totalItems),
            { b: (c) => <span className="font-semibold text-gray-900">{c}</span> },
          )}
        </div>

        <div className="flex items-center gap-1">
          <Button
            variant="outline"
            size="sm"
            onClick={() => onPageChange(currentPage - 1)}
            disabled={currentPage === 1}
            className="h-9 w-9 p-0"
          >
            <ChevronLeft className="w-4 h-4" />
          </Button>

          {visiblePages.map((page, index) => (
            <div key={index}>
              {page === "..." ? (
                <div className="h-9 w-9 flex items-center justify-center">
                  <MoreHorizontal className="w-4 h-4 text-gray-400" />
                </div>
              ) : (
                <Button
                  variant={currentPage === page ? "default" : "outline"}
                  size="sm"
                  onClick={() => onPageChange(page as number)}
                  className="h-9 w-9 p-0"
                >
                  {page}
                </Button>
              )}
            </div>
          ))}

          <Button
            variant="outline"
            size="sm"
            onClick={() => onPageChange(currentPage + 1)}
            disabled={currentPage === totalPages}
            className="h-9 w-9 p-0"
          >
            <ChevronRight className="w-4 h-4" />
          </Button>
        </div>
    </div>
  )
}
