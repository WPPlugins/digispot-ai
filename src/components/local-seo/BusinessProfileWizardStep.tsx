import React, { useEffect, useState } from "react"
import { Link } from "react-router-dom"
import { Building2, CheckCircle } from "lucide-react"
import { __, _n, _x, sprintf } from "@wordpress/i18n"
import { localSeoApi } from "../../api/localSeoApi"
import { ListSkeleton } from "../ui/skeleton"
import { AppNotice } from "../ui/app-notice"
import type { BusinessTypeOption, DetectedBusiness, LocalSEOFormData } from "./types"
import {
  applyDetected,
  BusinessTypeSelect,
  emptyBusinessProfile,
  inputClass,
  labelClass,
  ServeFields,
  ServiceModePicker,
} from "./BusinessProfileFields"

interface Props {
  onBack: () => void
  onNext: () => void
}

/**
 * Setup wizard step "Your business": what we found on the site, confirmed or
 * corrected in one short form, saved as the site's main Local SEO location.
 * Skippable; blogs and personal sites move straight on.
 */
export const BusinessProfileWizardStep: React.FC<Props> = ({ onBack, onNext }) => {
  const [loading, setLoading] = useState(true)
  const [existing, setExisting] = useState(0)
  const [types, setTypes] = useState<BusinessTypeOption[]>([])
  const [detected, setDetected] = useState<DetectedBusiness | null>(null)
  const [form, setForm] = useState<LocalSEOFormData>(emptyBusinessProfile)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [saving, setSaving] = useState(false)
  const [saveError, setSaveError] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    Promise.all([localSeoApi.list(), localSeoApi.detect().catch(() => null)])
      .then(([{ profiles, businessTypes }, found]) => {
        if (cancelled) return
        setExisting(profiles.length)
        setTypes(businessTypes)
        setDetected(found)
        if (found) setForm(applyDetected(emptyBusinessProfile, found).form)
      })
      .catch(() => {
        if (!cancelled) setSaveError(__("Could not load your business details. You can add them later in Local SEO.", "digispot-ai"))
      })
      .finally(() => {
        if (!cancelled) setLoading(false)
      })
    return () => {
      cancelled = true
    }
  }, [])

  const update = (field: keyof LocalSEOFormData, value: any) => {
    setForm((prev) => ({ ...prev, [field]: value }))
    setErrors((prev) => {
      if (!prev[field as string]) return prev
      const next = { ...prev }
      delete next[field as string]
      return next
    })
  }

  const sourceOf = (field: keyof DetectedBusiness["fields"]) => {
    const f = detected?.fields[field]
    return f ? <p className="mt-1 text-2xs text-gray-500">{sprintf(_x("Found in %s", "%s: where it was found, e.g. your previous SEO plugin settings", "digispot-ai"), f.source)}</p> : null
  }

  const save = async () => {
    setSaving(true)
    setSaveError(null)
    setErrors({})
    try {
      const result = await localSeoApi.save(form)
      if (result.id) {
        const current = await localSeoApi.getCurrentSiteSchemaId()
        if (!current) await localSeoApi.setSiteSchema(result.id)
      }
      onNext()
    } catch (e: any) {
      setSaveError(e?.message || __("Could not save. Check the fields and try again.", "digispot-ai"))
    } finally {
      setSaving(false)
    }
  }

  const mode = form.serviceMode || "storefront"

  return (
    <div className="bg-white border border-gray-200 rounded-xl p-6 space-y-5">
      <div>
        <h2 className="text-lg font-semibold text-gray-900 flex items-center gap-2">
          <Building2 className="text-brand-600" size={20} /> {__("Your business", "digispot-ai")}
        </h2>
        <p className="mt-1 text-sm text-gray-600 leading-relaxed">
          {__("Tell search engines who you are and where you work. This fills your business schema, local checks, keyword ideas and page suggestions.", "digispot-ai")}
        </p>
      </div>

      {loading && <ListSkeleton rows={3} />}

      {!loading && existing > 0 && (
        <div className="rounded-lg bg-emerald-50 border border-emerald-200 p-4 text-sm text-emerald-900 flex items-start gap-2">
          <CheckCircle className="w-4 h-4 mt-0.5 shrink-0" />
          <span>
            {sprintf(_n("You already have %d business location.", "You already have %d business locations.", existing, "digispot-ai"), existing)}{" "}
            <Link to="/appearance/local-seo" className="font-medium text-emerald-800 underline">{__("Review in Local SEO", "digispot-ai")}</Link>
          </span>
        </div>
      )}

      {!loading && existing === 0 && (
        <>
          {detected && detected.sources.length > 0 && (
            <p className="text-sm text-brand-800 bg-brand-50 rounded-lg py-2 px-3">
              {sprintf(_x("We filled in what we found in %s. Check it and correct anything that's wrong.", "%s: list of places, e.g. your previous SEO plugin settings, your home page", "digispot-ai"), detected.sources.join(", "))}
            </p>
          )}

          <div>
            <span className={labelClass}>{__("How do customers reach you?", "digispot-ai")}</span>
            <ServiceModePicker value={mode} onChange={(m) => update("serviceMode", m)} />
          </div>

          <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
              <label className={labelClass} htmlFor="ds-wiz-name">{__("Business name", "digispot-ai")}</label>
              <input id="ds-wiz-name" type="text" value={form.businessName} onChange={(e) => update("businessName", e.target.value)} className={inputClass(!!errors.businessName)} maxLength={255} />
              {sourceOf("businessName")}
            </div>
            <div>
              <label className={labelClass} htmlFor="ds-wiz-type">{__("What do you do?", "digispot-ai")}</label>
              <BusinessTypeSelect id="ds-wiz-type" value={form.businessType} types={types} onChange={(v) => update("businessType", v)} error={errors.businessType} />
              {sourceOf("businessType")}
            </div>
            {mode === "storefront" && (
              <div className="md:col-span-2">
                <label className={labelClass} htmlFor="ds-wiz-street">{__("Street address", "digispot-ai")}</label>
                <input id="ds-wiz-street" type="text" value={form.streetAddress} onChange={(e) => update("streetAddress", e.target.value)} className={inputClass(!!errors.streetAddress)} />
                {sourceOf("streetAddress")}
              </div>
            )}
            {mode !== "online" && (
              <div>
                <label className={labelClass} htmlFor="ds-wiz-city">{__("City", "digispot-ai")}</label>
                <input id="ds-wiz-city" type="text" value={form.city} onChange={(e) => update("city", e.target.value)} className={inputClass(!!errors.city)} />
                {sourceOf("city")}
              </div>
            )}
            <div>
              <label className={labelClass} htmlFor="ds-wiz-country">{__("Country", "digispot-ai")}</label>
              <input id="ds-wiz-country" type="text" value={form.country} onChange={(e) => update("country", e.target.value)} className={inputClass(!!errors.country)} placeholder={__("IN, US, United Kingdom…", "digispot-ai")} />
              {sourceOf("country")}
            </div>
            {mode !== "online" && (
              <div>
                <label className={labelClass} htmlFor="ds-wiz-phone">{__("Phone", "digispot-ai")}</label>
                <input
                  id="ds-wiz-phone"
                  type="tel"
                  value={form.phoneNumbers[0]?.number || ""}
                  onChange={(e) => update("phoneNumbers", [{ id: "1", number: e.target.value, type: "primary" }])}
                  className={inputClass()}
                />
                {sourceOf("phone")}
              </div>
            )}
            {mode === "storefront" && (
              <div className="md:col-span-2">
                <label className={labelClass} htmlFor="ds-wiz-maps">{__("Google Maps link (optional)", "digispot-ai")}</label>
                <input id="ds-wiz-maps" type="url" value={form.googleMapsUrl || ""} onChange={(e) => update("googleMapsUrl", e.target.value)} className={inputClass()} placeholder="https://maps.app.goo.gl/…" />
                <p className="mt-1 text-2xs text-gray-500">{__("We read your map pin from it, so there are no coordinates to look up.", "digispot-ai")}</p>
              </div>
            )}
          </div>

          <ServeFields formData={{ ...form, serviceMode: mode }} errors={errors} onUpdate={update} />

          {saveError && <AppNotice variant="error" message={saveError} />}
        </>
      )}

      <div className="flex flex-wrap items-center justify-between gap-3 pt-4 border-t border-gray-100">
        <button type="button" onClick={onBack} className="text-sm text-gray-500 hover:text-gray-700">
          {__("Back", "digispot-ai")}
        </button>
        <div className="flex items-center gap-4">
          {!loading && existing === 0 && (
            <button type="button" onClick={onNext} className="text-sm text-gray-500 hover:text-gray-700">
              {__("Not a business site — skip", "digispot-ai")}
            </button>
          )}
          {!loading && existing === 0 ? (
            <button
              type="button"
              onClick={save}
              disabled={saving}
              className="inline-flex items-center px-4 py-2 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 disabled:opacity-50"
            >
              {saving ? __("Saving…", "digispot-ai") : __("Save and continue", "digispot-ai")}
            </button>
          ) : (
            <button type="button" onClick={onNext} className="text-sm font-medium text-brand-600 hover:text-brand-700">
              {__("Continue →", "digispot-ai")}
            </button>
          )}
        </div>
      </div>
    </div>
  )
}
