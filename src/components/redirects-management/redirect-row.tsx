"use client"

import { useState } from "react"
import {
  Copy,
  Check,
  ExternalLink,
  ArrowRight,
  Trash2,
} from "lucide-react"
import type { Redirect } from "../../pages/RedirectsManagement"

interface RedirectRowProps {
  redirect: Redirect
  isExpanded: boolean
  onToggle: () => void
  onDelete: (id: string) => void
  onToggleStatus: (id: string) => void
}

export function RedirectRow({ redirect, onDelete, onToggleStatus }: RedirectRowProps) {
  const [copiedSource, setCopiedSource] = useState(false)
  const [copiedTarget, setCopiedTarget] = useState(false)

  const copyText = (text: string, isSource: boolean) => {
    navigator.clipboard.writeText(text)
    if (isSource) {
      setCopiedSource(true)
      setTimeout(() => setCopiedSource(false), 2000)
    } else {
      setCopiedTarget(true)
      setTimeout(() => setCopiedTarget(false), 2000)
    }
  }

  const isActive = redirect.status === "active"

  const typeConfig: Record<string, { label: string; badge: string }> = {
    "301": { label: "301 Permanent", badge: "bg-emerald-50 text-emerald-700 border-emerald-200/80" },
    "302": { label: "302 Temporary", badge: "bg-brand-50 text-brand-700 border-brand-200" },
    "307": { label: "307 Temp (Method)", badge: "bg-purple-50 text-purple-700 border-purple-200/80" },
    "308": { label: "308 Perm (Method)", badge: "bg-indigo-50 text-indigo-700 border-indigo-200/80" },
  }

  const currentType = typeConfig[redirect.type] || {
    label: `${redirect.type} Redirect`,
    badge: "bg-gray-100 text-gray-700 border-gray-200",
  }

  return (
    <tr className="hover:bg-brand-50/20 transition-colors duration-100 group">
      {/* Status Toggle Switch */}
      <td className="px-5 py-3.5 whitespace-nowrap">
        <button
          type="button"
          role="switch"
          aria-checked={isActive}
          onClick={() => onToggleStatus(redirect.id)}
          className={`relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:outline-hidden ${
            isActive ? "bg-brand-500" : "bg-gray-200"
          }`}
          title={isActive ? "Deactivate redirect" : "Activate redirect"}
        >
          <span
            className={`pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow-xs transition duration-200 ease-in-out ${
              isActive ? "translate-x-4" : "translate-x-0"
            }`}
          />
        </button>
      </td>

      {/* Source URL */}
      <td className="px-5 py-3.5 max-w-[260px]">
        <div className="flex items-center gap-1.5">
          <code className="text-xs font-mono text-gray-800 truncate font-semibold bg-gray-100 px-2 py-0.5 rounded border border-gray-200/80" title={redirect.sourceUrl}>
            {redirect.sourceUrl}
          </code>
          <button
            type="button"
            onClick={() => copyText(redirect.sourceUrl, true)}
            aria-label="Copy source URL"
            className="text-gray-400 hover:text-brand-600 p-1 rounded hover:bg-brand-50 transition-colors shrink-0 cursor-pointer"
          >
            {copiedSource ? <Check size={12} className="text-emerald-600" /> : <Copy size={12} />}
          </button>
        </div>
      </td>

      {/* Arrow Indicator */}
      <td className="px-2 py-3.5 text-gray-300 text-center whitespace-nowrap">
        <ArrowRight size={13} className="text-gray-400 mx-auto" />
      </td>

      {/* Target Destination URL */}
      <td className="px-5 py-3.5 max-w-[280px]">
        <div className="flex items-center gap-1.5">
          <code className="text-xs font-mono text-brand-700 truncate font-medium bg-brand-50/60 px-2 py-0.5 rounded border border-brand-100" title={redirect.targetUrl}>
            {redirect.targetUrl}
          </code>
          <button
            type="button"
            onClick={() => copyText(redirect.targetUrl, false)}
            aria-label="Copy target URL"
            className="text-gray-400 hover:text-brand-600 p-1 rounded hover:bg-brand-50 transition-colors shrink-0 cursor-pointer"
          >
            {copiedTarget ? <Check size={12} className="text-emerald-600" /> : <Copy size={12} />}
          </button>
          <a
            href={redirect.targetUrl}
            target="_blank"
            rel="noopener noreferrer"
            aria-label="Open target URL in new tab"
            className="text-gray-400 hover:text-brand-600 p-1 rounded hover:bg-brand-50 transition-colors shrink-0"
          >
            <ExternalLink size={12} />
          </a>
        </div>
      </td>

      {/* Redirect Type Badge */}
      <td className="px-5 py-3.5 whitespace-nowrap">
        <span className={`inline-flex items-center px-2 py-0.5 rounded-md text-2xs font-semibold tabular-nums border ${currentType.badge}`}>
          {currentType.label}
        </span>
      </td>

      {/* Hits Count */}
      <td className="px-5 py-3.5 text-xs text-gray-600 whitespace-nowrap">
        <span className="font-semibold text-gray-900 tabular-nums">{redirect.hits.toLocaleString()}</span>
        <span className="text-gray-400 text-2xs ml-1">hits</span>
      </td>

      {/* Created Date */}
      <td className="px-5 py-3.5 text-2xs text-gray-400 tabular-nums whitespace-nowrap">
        {redirect.createdAt ? new Date(redirect.createdAt).toLocaleDateString() : "—"}
      </td>

      {/* Actions */}
      <td className="px-5 py-3.5 text-right whitespace-nowrap">
        <button
          type="button"
          onClick={() => onDelete(redirect.id)}
          className="p-1.5 text-gray-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-colors cursor-pointer"
          title="Delete redirect rule"
        >
          <Trash2 size={14} />
        </button>
      </td>
    </tr>
  )
}


