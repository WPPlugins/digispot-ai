"use client"

import type React from "react"
import { useState } from "react"
import { Button } from "../ui/button"
import { Input } from "../ui/input"
import { Label } from "../ui/label"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "../ui/select"
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "../ui/dialog"
import { Plus, ArrowRight, Shuffle } from "lucide-react"
import type { Redirect } from "../../pages/RedirectsManagement"
import type { RedirectExtras } from "../../api/handleRedirects"
import { __ } from '@wordpress/i18n';

interface AddRedirectDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  onSubmit: (
    redirect: Omit<
      Redirect,
      "id" | "hits" | "lastHit" | "createdAt" | "scheme" | "host" | "path" | "statusMessage"
    >,
    extras: RedirectExtras,
  ) => void
  /** Existing group names, suggested in the Group field. */
  groups?: string[]
}

export function AddRedirectDialog({ open, onOpenChange, onSubmit, groups = [] }: AddRedirectDialogProps) {
  const [sourceUrl, setSourceUrl] = useState("")
  const [targetUrl, setTargetUrl] = useState("")
  const [type, setType] = useState<"301" | "302" | "307" | "308">("301")
  const [status, setStatus] = useState<"active" | "inactive">("active")
  const [group, setGroup] = useState("")
  const [note, setNote] = useState("")
  const [showSchedule, setShowSchedule] = useState(false)
  const [startsAt, setStartsAt] = useState("")
  const [endsAt, setEndsAt] = useState("")

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!sourceUrl || !targetUrl) return

    const extras: RedirectExtras = {}
    if (group.trim()) extras.group = group.trim()
    if (note.trim()) extras.note = note.trim()
    // datetime-local values carry no time zone: the server reads them in the site's.
    if (startsAt) extras.starts_at = startsAt
    if (endsAt) extras.ends_at = endsAt

    onSubmit(
      {
        sourceUrl,
        targetUrl,
        type,
        status,
      },
      extras,
    )

    // Reset form
    setSourceUrl("")
    setTargetUrl("")
    setType("301")
    setStatus("active")
    setGroup("")
    setNote("")
    setStartsAt("")
    setEndsAt("")
    setShowSchedule(false)
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-xl">
        <DialogHeader>
          <div className="flex items-center gap-3">
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-brand-50 text-brand-600 shrink-0">
              <Shuffle className="w-4.5 h-4.5" />
            </div>
            <div>
              <DialogTitle className="text-base font-semibold text-gray-900">{__('Add New Redirect Rule', 'digispot-ai')}</DialogTitle>
              <p className="text-xs text-gray-500 mt-0.5">{__('Route traffic from an old or broken URL to a new target page.', 'digispot-ai')}</p>
            </div>
          </div>
        </DialogHeader>

        {/* Live Route Preview */}
        <div className="my-2 rounded-xl border border-gray-200/90 bg-gray-50/80 p-3.5 shadow-2xs">
          <div className="flex items-center gap-3">
            <div className="flex-1 min-w-0">
              <div className="mb-1 text-3xs font-semibold uppercase tracking-wider text-gray-400">{__('Incoming Path (From)', 'digispot-ai')}</div>
              <div className="truncate bg-white border border-gray-200 rounded-card shadow-card px-2.5 py-1.5 text-xs font-mono text-gray-800">
                {sourceUrl || "/old-broken-path"}
              </div>
            </div>
            <ArrowRight className="w-4 h-4 shrink-0 text-gray-400 mt-4" />
            <div className="flex-1 min-w-0">
              <div className="mb-1 text-3xs font-semibold uppercase tracking-wider text-gray-400">{__('Destination (To)', 'digispot-ai')}</div>
              <div className="truncate bg-white border border-gray-200 rounded-card shadow-card px-2.5 py-1.5 text-xs font-mono text-brand-700">
                {targetUrl || "/new-destination-url"}
              </div>
            </div>
          </div>
        </div>

        <form onSubmit={handleSubmit} className="space-y-4 pt-1">
          <div className="space-y-3.5">
            <div className="space-y-1.5">
              <Label htmlFor="sourceUrl" className="text-xs font-semibold text-gray-700">
                {__('Source URL Path', 'digispot-ai')} <span className="text-rose-500">*</span>
              </Label>
              <Input
                id="sourceUrl"
                placeholder="/old-page or https://example.com/old-page"
                value={sourceUrl}
                onChange={(e) => setSourceUrl(e.target.value)}
                className="h-9 text-xs rounded-lg bg-white border-gray-300"
                required
              />
              <p className="text-3xs text-gray-400">{__('The missing or outdated relative path users try to visit.', 'digispot-ai')}</p>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="targetUrl" className="text-xs font-semibold text-gray-700">
                {__('Destination Target URL', 'digispot-ai')} <span className="text-rose-500">*</span>
              </Label>
              <Input
                id="targetUrl"
                placeholder="/new-page or https://example.com/new-page"
                value={targetUrl}
                onChange={(e) => setTargetUrl(e.target.value)}
                className="h-9 text-xs rounded-lg bg-white border-gray-300"
                required
              />
              <p className="text-3xs text-gray-400">{__('The destination page where users and search engine bots will land.', 'digispot-ai')}</p>
            </div>
          </div>

          <div className="grid grid-cols-2 gap-3.5 pt-1">
            <div className="space-y-1.5">
              <Label className="text-xs font-semibold text-gray-700">{__('Redirect Type', 'digispot-ai')}</Label>
              <Select value={type} onValueChange={(value: string) => setType(value as "301" | "302" | "307" | "308")}>
                <SelectTrigger className="h-9 text-xs rounded-lg bg-white border-gray-300">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="301">
                    <div>
                      <span className="font-semibold">{__('301 - Permanent', 'digispot-ai')}</span>
                      <span className="text-3xs text-gray-400 block">{__('Recommended for SEO', 'digispot-ai')}</span>
                    </div>
                  </SelectItem>
                  <SelectItem value="302">
                    <div>
                      <span className="font-semibold">{__('302 - Temporary', 'digispot-ai')}</span>
                      <span className="text-3xs text-gray-400 block">{__('For short-term testing', 'digispot-ai')}</span>
                    </div>
                  </SelectItem>
                  <SelectItem value="307">
                    <div>
                      <span className="font-semibold">{__('307 - Temporary (Method)', 'digispot-ai')}</span>
                    </div>
                  </SelectItem>
                  <SelectItem value="308">
                    <div>
                      <span className="font-semibold">{__('308 - Permanent (Method)', 'digispot-ai')}</span>
                    </div>
                  </SelectItem>
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-1.5">
              <Label className="text-xs font-semibold text-gray-700">{__('Initial State', 'digispot-ai')}</Label>
              <Select value={status} onValueChange={(value: string) => setStatus(value as "active" | "inactive")}>
                <SelectTrigger className="h-9 text-xs rounded-lg bg-white border-gray-300">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="active">
                    <div className="flex items-center gap-1.5">
                      <span className="w-2 h-2 bg-emerald-500 rounded-full"></span>
                      <span>{__('Active', 'digispot-ai')}</span>
                    </div>
                  </SelectItem>
                  <SelectItem value="inactive">
                    <div className="flex items-center gap-1.5">
                      <span className="w-2 h-2 bg-gray-400 rounded-full"></span>
                      <span>{__('Inactive (Disabled)', 'digispot-ai')}</span>
                    </div>
                  </SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>

          <div className="grid grid-cols-2 gap-3.5">
            <div className="space-y-1.5">
              <Label htmlFor="redirectGroup" className="text-xs font-semibold text-gray-700">{__('Group', 'digispot-ai')}</Label>
              <Input
                id="redirectGroup"
                list="digispot-redirect-groups"
                maxLength={60}
                placeholder={__('e.g. Summer sale', 'digispot-ai')}
                value={group}
                onChange={(e) => setGroup(e.target.value)}
                className="h-9 text-xs rounded-lg bg-white border-gray-300"
              />
              <datalist id="digispot-redirect-groups">
                {groups.map((g) => (
                  <option key={g} value={g} />
                ))}
              </datalist>
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="redirectNote" className="text-xs font-semibold text-gray-700">{__('Note', 'digispot-ai')}</Label>
              <Input id="redirectNote" maxLength={255} value={note} onChange={(e) => setNote(e.target.value)} className="h-9 text-xs rounded-lg bg-white border-gray-300" />
            </div>
          </div>

          <div className="rounded-lg border border-gray-200 p-3">
            <button type="button" className="text-xs font-semibold text-brand-600 hover:text-brand-700" onClick={() => setShowSchedule(!showSchedule)} aria-expanded={showSchedule}>
              {showSchedule ? __('Hide schedule', 'digispot-ai') : __('Schedule (optional)', 'digispot-ai')}
            </button>
            {showSchedule && (
              <div className="mt-3 space-y-2">
                <div className="grid grid-cols-2 gap-3.5">
                  <div className="space-y-1.5">
                    <Label htmlFor="redirectStarts" className="text-xs font-semibold text-gray-700">{__('Starts', 'digispot-ai')}</Label>
                    <Input id="redirectStarts" type="datetime-local" value={startsAt} onChange={(e) => setStartsAt(e.target.value)} className="h-9 text-xs rounded-lg bg-white border-gray-300" />
                  </div>
                  <div className="space-y-1.5">
                    <Label htmlFor="redirectEnds" className="text-xs font-semibold text-gray-700">{__('Ends', 'digispot-ai')}</Label>
                    <Input id="redirectEnds" type="datetime-local" value={endsAt} min={startsAt || undefined} onChange={(e) => setEndsAt(e.target.value)} className="h-9 text-xs rounded-lg bg-white border-gray-300" />
                  </div>
                </div>
                <p className="text-3xs text-gray-500">{__("Times are in your site's time zone (Settings → General). Leave empty for always on.", 'digispot-ai')}</p>
                {endsAt && type === '301' && (
                  <p className="text-3xs text-amber-800">{__('This redirect ends, so a temporary redirect (302) is the better choice.', 'digispot-ai')}</p>
                )}
              </div>
            )}
          </div>

          <div className="flex justify-end gap-2.5 border-t border-gray-200 pt-4">
            <Button type="button" variant="outline" size="sm" onClick={() => onOpenChange(false)}>
              {__('Cancel', 'digispot-ai')}
            </Button>
            <Button type="submit" size="sm">
              <Plus size={13} />
              {__('Create redirect', 'digispot-ai')}
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  )
}

