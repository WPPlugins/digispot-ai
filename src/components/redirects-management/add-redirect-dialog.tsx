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

interface AddRedirectDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
  onSubmit: (
    redirect: Omit<
      Redirect,
      "id" | "hits" | "lastHit" | "createdAt" | "scheme" | "host" | "path" | "statusMessage"
    >,
  ) => void
}

export function AddRedirectDialog({ open, onOpenChange, onSubmit }: AddRedirectDialogProps) {
  const [sourceUrl, setSourceUrl] = useState("")
  const [targetUrl, setTargetUrl] = useState("")
  const [type, setType] = useState<"301" | "302" | "307" | "308">("301")
  const [status, setStatus] = useState<"active" | "inactive">("active")

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!sourceUrl || !targetUrl) return

    onSubmit({
      sourceUrl,
      targetUrl,
      type,
      status,
    })

    // Reset form
    setSourceUrl("")
    setTargetUrl("")
    setType("301")
    setStatus("active")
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
              <DialogTitle className="text-base font-semibold text-gray-900">Add New Redirect Rule</DialogTitle>
              <p className="text-xs text-gray-500 mt-0.5">Route traffic from an old or broken URL to a new target page.</p>
            </div>
          </div>
        </DialogHeader>

        {/* Live Route Preview */}
        <div className="my-2 rounded-xl border border-gray-200/90 bg-gray-50/80 p-3.5 shadow-2xs">
          <div className="flex items-center gap-3">
            <div className="flex-1 min-w-0">
              <div className="mb-1 text-3xs font-semibold uppercase tracking-wider text-gray-400">Incoming Path (From)</div>
              <div className="truncate rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs font-mono text-gray-800">
                {sourceUrl || "/old-broken-path"}
              </div>
            </div>
            <ArrowRight className="w-4 h-4 shrink-0 text-gray-400 mt-4" />
            <div className="flex-1 min-w-0">
              <div className="mb-1 text-3xs font-semibold uppercase tracking-wider text-gray-400">Destination (To)</div>
              <div className="truncate rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs font-mono text-brand-700">
                {targetUrl || "/new-destination-url"}
              </div>
            </div>
          </div>
        </div>

        <form onSubmit={handleSubmit} className="space-y-4 pt-1">
          <div className="space-y-3.5">
            <div className="space-y-1.5">
              <Label htmlFor="sourceUrl" className="text-xs font-semibold text-gray-700">
                Source URL Path <span className="text-rose-500">*</span>
              </Label>
              <Input
                id="sourceUrl"
                placeholder="/old-page or https://example.com/old-page"
                value={sourceUrl}
                onChange={(e) => setSourceUrl(e.target.value)}
                className="h-9 text-xs rounded-lg bg-white border-gray-300"
                required
              />
              <p className="text-3xs text-gray-400">The missing or outdated relative path users try to visit.</p>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="targetUrl" className="text-xs font-semibold text-gray-700">
                Destination Target URL <span className="text-rose-500">*</span>
              </Label>
              <Input
                id="targetUrl"
                placeholder="/new-page or https://example.com/new-page"
                value={targetUrl}
                onChange={(e) => setTargetUrl(e.target.value)}
                className="h-9 text-xs rounded-lg bg-white border-gray-300"
                required
              />
              <p className="text-3xs text-gray-400">The destination page where users and search engine bots will land.</p>
            </div>
          </div>

          <div className="grid grid-cols-2 gap-3.5 pt-1">
            <div className="space-y-1.5">
              <Label className="text-xs font-semibold text-gray-700">Redirect Type</Label>
              <Select value={type} onValueChange={(value: string) => setType(value as "301" | "302" | "307" | "308")}>
                <SelectTrigger className="h-9 text-xs rounded-lg bg-white border-gray-300">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="301">
                    <div>
                      <span className="font-semibold">301 - Permanent</span>
                      <span className="text-3xs text-gray-400 block">Recommended for SEO</span>
                    </div>
                  </SelectItem>
                  <SelectItem value="302">
                    <div>
                      <span className="font-semibold">302 - Temporary</span>
                      <span className="text-3xs text-gray-400 block">For short-term testing</span>
                    </div>
                  </SelectItem>
                  <SelectItem value="307">
                    <div>
                      <span className="font-semibold">307 - Temporary (Method)</span>
                    </div>
                  </SelectItem>
                  <SelectItem value="308">
                    <div>
                      <span className="font-semibold">308 - Permanent (Method)</span>
                    </div>
                  </SelectItem>
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-1.5">
              <Label className="text-xs font-semibold text-gray-700">Initial State</Label>
              <Select value={status} onValueChange={(value: string) => setStatus(value as "active" | "inactive")}>
                <SelectTrigger className="h-9 text-xs rounded-lg bg-white border-gray-300">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="active">
                    <div className="flex items-center gap-1.5">
                      <span className="w-2 h-2 bg-emerald-500 rounded-full"></span>
                      <span>Active</span>
                    </div>
                  </SelectItem>
                  <SelectItem value="inactive">
                    <div className="flex items-center gap-1.5">
                      <span className="w-2 h-2 bg-gray-400 rounded-full"></span>
                      <span>Inactive (Disabled)</span>
                    </div>
                  </SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>

          <div className="flex justify-end gap-2.5 border-t border-gray-200 pt-4">
            <Button type="button" variant="outline" size="sm" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" size="sm">
              <Plus size={13} />
              Create redirect
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  )
}

