import React from "react"
import { Store, Truck, Globe } from "lucide-react"
import { __ } from "@wordpress/i18n"
import { AppSelect } from "../ui/app-select"
import type { BusinessTypeOption, DetectedBusiness, LocalSEOFormData, ServiceMode } from "./types"

/**
 * Business-profile fields shared by the Local SEO form and the setup wizard:
 * the business-type picker (server list, stored key → schema.org type), how
 * customers reach the business, and the areas/services/audience it serves.
 */

/** A blank location, as the Local SEO form starts. */
export const emptyBusinessProfile: LocalSEOFormData = {
  businessName: "",
  streetAddress: "",
  city: "",
  stateProvince: "",
  country: "",
  postalCode: "",
  latitude: "",
  longitude: "",
  phoneNumbers: [{ id: "1", number: "", type: "primary" }],
  websiteUrl: "",
  email: "",
  businessType: "",
  description: "",
  priceRange: "",
  businessHours: {
    monday: "",
    tuesday: "",
    wednesday: "",
    thursday: "",
    friday: "",
    saturday: "",
    sunday: "",
  },
  googleBusinessProfileUrl: "",
  googleMapsUrl: "",
  googlePlaceId: "",
  serviceMode: "storefront",
  areasServed: [],
  services: [],
  audience: "",
}

export const inputClass = (hasError?: boolean) =>
  // eslint-disable-next-line digispot-i18n/no-untranslated -- CSS class names, not text
  `w-full px-3 py-2 text-sm border rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-brand-500 transition-all duration-200 ${
    hasError ? "border-red-300 focus:border-red-500" : "border-gray-300"
  }`

export const labelClass = "block text-xs font-semibold text-gray-700 mb-1.5 uppercase tracking-wide"

/** "a, b\nc" → ["a","b","c"] */
export const splitList = (text: string): string[] =>
  text
    .split(/[,\n]+/)
    .map((x) => x.trim())
    .filter(Boolean)

interface BusinessTypeSelectProps {
  value: string
  types: BusinessTypeOption[]
  onChange: (value: string) => void
  error?: string
  id?: string
}

export const BusinessTypeSelect: React.FC<BusinessTypeSelectProps> = ({ value, types, onChange, error, id }) => {
  const groups = types.reduce<Record<string, { label: string; items: BusinessTypeOption[] }>>((acc, t) => {
    ;(acc[t.group] ??= { label: t.groupLabel, items: [] }).items.push(t)
    return acc
  }, {})
  // A value saved before this list existed (e.g. a translated name) stays selectable.
  const unknown = value !== "" && !types.some((t) => t.value === value)
  return (
    <>
      <AppSelect
        id={id}
        value={value}
        onChange={onChange}
        className={error ? "border-red-300" : undefined}
        options={[
          { value: "", label: __("Select type", "digispot-ai") },
          ...(unknown ? [{ value, label: value }] : []),
          ...Object.values(groups).flatMap((g) => g.items.map((t) => ({ value: t.value, label: t.label, group: g.label }))),
        ]}
      />
      {error && <p className="mt-1 text-xs text-red-600">{error}</p>}
    </>
  )
}

const MODES: { id: ServiceMode; icon: typeof Store; title: string; hint: string }[] = [
  { id: "storefront", icon: Store, title: __("Customers visit us", "digispot-ai"), hint: __("Shop, clinic, office, restaurant", "digispot-ai") },
  { id: "service_area", icon: Truck, title: __("We go to customers", "digispot-ai"), hint: __("Plumber, cleaner, mobile service; your address stays private", "digispot-ai") },
  { id: "online", icon: Globe, title: __("Online only", "digispot-ai"), hint: __("No premises customers visit", "digispot-ai") },
]

interface ServiceModePickerProps {
  value: ServiceMode
  onChange: (mode: ServiceMode) => void
}

export const ServiceModePicker: React.FC<ServiceModePickerProps> = ({ value, onChange }) => (
  <div role="radiogroup" aria-label={__("How customers reach you", "digispot-ai")} className="grid grid-cols-1 sm:grid-cols-3 gap-2">
    {MODES.map((m) => {
      const Icon = m.icon
      const active = value === m.id
      return (
        <button
          key={m.id}
          type="button"
          role="radio"
          aria-checked={active}
          onClick={() => onChange(m.id)}
          className={`text-left rounded-lg border px-3 py-2.5 transition-colors ${
            active ? "border-brand-500 bg-brand-50 ring-1 ring-brand-500" : "border-gray-200 hover:border-gray-300"
          }`}
        >
          <span className="flex items-center gap-2 text-sm font-semibold text-gray-900">
            <Icon className="w-4 h-4 text-brand-600" /> {m.title}
          </span>
          <span className="mt-0.5 block text-xs text-gray-500">{m.hint}</span>
        </button>
      )
    })}
  </div>
)

interface ServeFieldsProps {
  formData: LocalSEOFormData
  errors: Record<string, string>
  onUpdate: (field: keyof LocalSEOFormData, value: any) => void
}

/** Areas served (service-area businesses), services and customers. */
export const ServeFields: React.FC<ServeFieldsProps> = ({ formData, errors, onUpdate }) => (
  <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
    {formData.serviceMode === "service_area" && (
      <div className="md:col-span-2">
        <label className={labelClass} htmlFor="ds-areas-served">{__("Cities or areas you serve", "digispot-ai")}</label>
        <input
          id="ds-areas-served"
          key={(formData.areasServed || []).join(", ")}
          type="text"
          defaultValue={(formData.areasServed || []).join(", ")}
          onBlur={(e) => onUpdate("areasServed", splitList(e.target.value))}
          className={inputClass(!!errors.areasServed)}
          placeholder={__("Indiranagar, Koramangala, Whitefield", "digispot-ai")}
        />
        {errors.areasServed && <p className="mt-1 text-xs text-red-600">{errors.areasServed}</p>}
        <p className="mt-1 text-xs text-gray-500">{__("Separate with commas. Shown to search engines instead of your street address.", "digispot-ai")}</p>
      </div>
    )}
    <div className="md:col-span-2">
      <label className={labelClass} htmlFor="ds-services">{__("Main services or products", "digispot-ai")}</label>
      <input
        id="ds-services"
        key={(formData.services || []).join(", ")}
        type="text"
        defaultValue={(formData.services || []).join(", ")}
        onBlur={(e) => onUpdate("services", splitList(e.target.value))}
        className={inputClass()}
        placeholder={__("Teeth whitening, braces, dental implants", "digispot-ai")}
      />
      <p className="mt-1 text-xs text-gray-500">{__("Separate with commas. Used for your schema, keyword ideas and page suggestions.", "digispot-ai")}</p>
    </div>
    <div className="md:col-span-2">
      <label className={labelClass} htmlFor="ds-audience">{__("Who are your customers?", "digispot-ai")}</label>
      <input
        id="ds-audience"
        type="text"
        value={formData.audience || ""}
        onChange={(e) => onUpdate("audience", e.target.value)}
        maxLength={255}
        className={inputClass()}
        placeholder={__("Families and working professionals in east Bengaluru", "digispot-ai")}
      />
    </div>
  </div>
)

/**
 * Fill empty form fields from detected values. Never overwrites what the
 * owner typed. Returns the new form data and the names of filled fields.
 */
export function applyDetected(form: LocalSEOFormData, detected: DetectedBusiness): { form: LocalSEOFormData; filled: string[] } {
  const next: LocalSEOFormData = { ...form, phoneNumbers: [...form.phoneNumbers] }
  const filled: string[] = []
  const f = detected.fields
  const text = ["businessName", "businessType", "streetAddress", "city", "stateProvince", "postalCode", "country", "email", "description", "websiteUrl", "priceRange", "googleMapsUrl"] as const
  for (const key of text) {
    const v = f[key]?.value
    if (typeof v === "string" && v !== "" && !String(next[key] ?? "").trim()) {
      ;(next as any)[key] = v
      filled.push(key)
    }
  }
  if (f.phone?.value && !next.phoneNumbers.some((p) => p.number.trim())) {
    next.phoneNumbers = [{ id: "1", number: f.phone.value, type: "primary" }]
    filled.push("phone")
  }
  if (f.coordinates?.value && !next.latitude && !next.longitude) {
    next.latitude = String(f.coordinates.value.latitude)
    next.longitude = String(f.coordinates.value.longitude)
    filled.push("coordinates")
  }
  if (f.areasServed?.value?.length && !(next.areasServed || []).length) {
    next.areasServed = f.areasServed.value
    filled.push("areasServed")
  }
  return { form: next, filled }
}
