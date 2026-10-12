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
import { __, _x, sprintf } from '@wordpress/i18n';

interface RedirectRowProps {
  redirect: Redirect
  isExpanded: boolean
  onToggle: () => void
  onDelete: (id: string) => void
  onToggleStatus: (id: string) => void
  selected?: boolean
  onSelect?: (id: string, on: boolean) => void
}

const fmtDate = (iso?: string | null) => (iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '')

export function RedirectRow({ redirect, onDelete, onToggleStatus, selected = false, onSelect }: RedirectRowProps) {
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
    "301": { label: __('301 Permanent', 'digispot-ai'), badge: "bg-emerald-50 text-emerald-700 border-emerald-200/80" },
    "302": { label: __('302 Temporary', 'digispot-ai'), badge: "bg-brand-50 text-brand-700 border-brand-200" },
    "307": { label: __('307 Temp (Method)', 'digispot-ai'), badge: "bg-purple-50 text-purple-700 border-purple-200/80" },
    "308": { label: __('308 Perm (Method)', 'digispot-ai'), badge: "bg-indigo-50 text-indigo-700 border-indigo-200/80" },
  }

  const currentType = typeConfig[redirect.type] || {
    label: sprintf(_x('%s Redirect', '%s: type', 'digispot-ai'), redirect.type),
    badge: "bg-gray-100 text-gray-700 border-gray-200",
  }

  return (
    <tr className="hover:bg-brand-50/20 transition-colors duration-100 group">
      {onSelect && (
        <td className="w-8 pl-4 py-3.5">
          <input
            type="checkbox"
            checked={selected}
            onChange={(e) => onSelect(redirect.id, e.target.checked)}
            aria-label={sprintf(_x('Select redirect %s', '%s: source URL', 'digispot-ai'), redirect.path)}
          />
        </td>
      )}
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
          title={isActive ? __('Deactivate redirect', 'digispot-ai') : __('Activate redirect', 'digispot-ai')}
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
            aria-label={__('Copy source URL', 'digispot-ai')}
            className="text-gray-400 hover:text-brand-600 p-1 rounded hover:bg-brand-50 transition-colors shrink-0 cursor-pointer"
          >
            {copiedSource ? <Check size={12} className="text-emerald-600" /> : <Copy size={12} />}
          </button>
        </div>
        {(redirect.state === 'scheduled' || redirect.state === 'expired' || redirect.endsAt || redirect.group) && (
          <div className="mt-1 flex flex-wrap items-center gap-1 text-2xs">
            {redirect.state === 'scheduled' && (
              <span className="rounded border border-amber-200 bg-amber-50 px-1.5 py-0.5 text-amber-800">
                {sprintf(_x('Starts %s', '%s: date and time', 'digispot-ai'), fmtDate(redirect.startsAt))}
              </span>
            )}
            {redirect.state === 'expired' && (
              <span className="rounded border border-gray-200 bg-gray-100 px-1.5 py-0.5 text-gray-600">
                {sprintf(_x('Ended %s', '%s: date and time', 'digispot-ai'), fmtDate(redirect.endsAt))}
              </span>
            )}
            {redirect.state === 'active' && redirect.endsAt && (
              <span className="rounded border border-gray-200 bg-white px-1.5 py-0.5 text-gray-600">
                {sprintf(_x('Ends %s', '%s: date and time', 'digispot-ai'), fmtDate(redirect.endsAt))}
              </span>
            )}
            {redirect.group && <span className="rounded border border-brand-100 bg-brand-50/60 px-1.5 py-0.5 text-brand-700">{redirect.group}</span>}
          </div>
        )}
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
            aria-label={__('Copy target URL', 'digispot-ai')}
            className="text-gray-400 hover:text-brand-600 p-1 rounded hover:bg-brand-50 transition-colors shrink-0 cursor-pointer"
          >
            {copiedTarget ? <Check size={12} className="text-emerald-600" /> : <Copy size={12} />}
          </button>
          <a
            href={redirect.targetUrl}
            target="_blank"
            rel="noopener noreferrer"
            aria-label={__('Open target URL in new tab', 'digispot-ai')}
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
        <span className="text-gray-400 text-2xs ml-1">{__('hits', 'digispot-ai')}</span>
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
          title={__('Delete redirect rule', 'digispot-ai')}
        >
          <Trash2 size={14} />
        </button>
      </td>
    </tr>
  )
}


