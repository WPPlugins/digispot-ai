"use client"

import React, { useState } from "react"
import {
  Check,
  Edit,
  Sparkles,
  Globe,
  MapPin,
  Phone,
  Clock,
  Star,
  Share2,
  Bookmark,
  Code,
  Eye,
  CheckCircle2,
  Building2,
} from "lucide-react"
import type { LocalSEOFormData } from "./types"

interface PreviewPanelProps {
  formData: LocalSEOFormData
  onConfirm: () => void
  onEdit: () => void
  isSubmitting: boolean
}

export const PreviewPanel: React.FC<PreviewPanelProps> = ({
  formData,
  onConfirm,
  onEdit,
  isSubmitting,
}) => {
  const [activePreviewTab, setActivePreviewTab] = useState<'card' | 'schema' | 'summary'>('card')

  const fullAddress = [
    formData.streetAddress,
    formData.city,
    formData.stateProvince,
    formData.postalCode,
    formData.country,
  ]
    .filter(Boolean)
    .join(", ")

  const primaryPhone = formData.phoneNumbers?.[0]?.number || ""

  // Generate real Schema.org JSON-LD representation
  const schemaJson = {
    "@context": "https://schema.org",
    "@type": formData.businessType || "LocalBusiness",
    name: formData.businessName || "Your Business Name",
    description: formData.description || undefined,
    url: formData.websiteUrl || undefined,
    telephone: primaryPhone || undefined,
    email: formData.email || undefined,
    priceRange: formData.priceRange || undefined,
    address: {
      "@type": "PostalAddress",
      streetAddress: formData.streetAddress || undefined,
      addressLocality: formData.city || undefined,
      addressRegion: formData.stateProvince || undefined,
      postalCode: formData.postalCode || undefined,
      addressCountry: formData.country || undefined,
    },
    ...(formData.latitude && formData.longitude
      ? {
          geo: {
            "@type": "GeoCoordinates",
            latitude: Number(formData.latitude),
            longitude: Number(formData.longitude),
          },
        }
      : {}),
    openingHoursSpecification: Object.entries(formData.businessHours || {})
      .filter(([, hours]) => Boolean(hours && typeof hours === "string" && hours.trim()))
      .map(([day, hours]) => ({
        "@type": "OpeningHoursSpecification",
        dayOfWeek: `https://schema.org/${day.charAt(0).toUpperCase() + day.slice(1)}`,
        opens: (hours as string).split("-")[0]?.trim() || "09:00",
        closes: (hours as string).split("-")[1]?.trim() || "18:00",
      })),
  }

  return (
    <div className="bg-white rounded-xl shadow-xs border border-gray-200 overflow-hidden max-w-3xl mx-auto">
      {/* Header */}
      <div className="bg-gradient-to-r from-blue-700 via-indigo-700 to-blue-800 text-white p-5">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center space-x-3">
            <div className="p-2 bg-white/10 rounded-lg backdrop-blur-xs">
              <Sparkles className="w-5 h-5 text-blue-200" />
            </div>
            <div>
              <h3 className="text-base font-bold text-white">Google Local SEO Preview</h3>
              <p className="text-blue-100 text-xs">
                How your local business and rich schema will appear in Google Search
              </p>
            </div>
          </div>

          {/* Mode Switcher */}
          <div className="flex items-center bg-black/20 p-1 rounded-lg border border-white/10 text-2xs font-semibold">
            <button
              type="button"
              onClick={() => setActivePreviewTab('card')}
              className={`flex items-center gap-1 px-2.5 py-1 rounded transition-colors ${
                activePreviewTab === 'card' ? 'bg-white text-brand-900 shadow-xs' : 'text-blue-100 hover:text-white'
              }`}
            >
              <Eye size={12} /> Google Card
            </button>
            <button
              type="button"
              onClick={() => setActivePreviewTab('schema')}
              className={`flex items-center gap-1 px-2.5 py-1 rounded transition-colors ${
                activePreviewTab === 'schema' ? 'bg-white text-brand-900 shadow-xs' : 'text-blue-100 hover:text-white'
              }`}
            >
              <Code size={12} /> Schema JSON-LD
            </button>
            <button
              type="button"
              onClick={() => setActivePreviewTab('summary')}
              className={`flex items-center gap-1 px-2.5 py-1 rounded transition-colors ${
                activePreviewTab === 'summary' ? 'bg-white text-brand-900 shadow-xs' : 'text-blue-100 hover:text-white'
              }`}
            >
              <Building2 size={12} /> All Fields
            </button>
          </div>
        </div>
      </div>

      {/* Main Body */}
      <div className="p-5 max-h-96 overflow-y-auto bg-gray-50/50">
        {activePreviewTab === 'card' && (
          <div className="max-w-md mx-auto bg-white rounded-xl border border-gray-200 shadow-sm p-4 space-y-3.5">
            {/* Business Header */}
            <div>
              <div className="flex items-start justify-between gap-2">
                <div>
                  <h4 className="text-lg font-bold text-gray-900 leading-tight">
                    {formData.businessName || "Your Business Name"}
                  </h4>
                  <p className="text-xs text-gray-500 font-medium capitalize mt-0.5">
                    {formData.businessType || "Local Business"} {formData.priceRange && `• ${formData.priceRange}`}
                  </p>
                </div>
                <div className="flex items-center gap-1 text-gray-400">
                  <Share2 size={15} className="cursor-pointer hover:text-gray-600" />
                  <Bookmark size={15} className="cursor-pointer hover:text-gray-600 ml-1" />
                </div>
              </div>

              {/* Fake Star Rating Bar */}
              <div className="flex items-center gap-1.5 mt-1.5 text-xs">
                <span className="font-bold text-amber-600">4.9</span>
                <div className="flex text-amber-400">
                  {Array.from({ length: 5 }).map((_, i) => (
                    <Star key={i} size={13} fill="currentColor" />
                  ))}
                </div>
                <span className="text-gray-400 text-2xs">(Google Reviews)</span>
              </div>
            </div>

            {/* Action Buttons (Website, Directions, Call) */}
            <div className="grid grid-cols-3 gap-2 py-1">
              <a
                href={formData.websiteUrl || "#"}
                target="_blank"
                rel="noreferrer"
                className="flex flex-col items-center justify-center p-2 rounded-lg border border-blue-100 bg-blue-50/50 hover:bg-blue-100 transition-colors text-blue-700"
              >
                <Globe size={16} className="mb-0.5" />
                <span className="text-2xs font-bold">WEBSITE</span>
              </a>

              <a
                href={formData.googleMapsUrl || `https://maps.google.com/?q=${encodeURIComponent(fullAddress)}`}
                target="_blank"
                rel="noreferrer"
                className="flex flex-col items-center justify-center p-2 rounded-lg border border-blue-100 bg-blue-50/50 hover:bg-blue-100 transition-colors text-blue-700"
              >
                <MapPin size={16} className="mb-0.5" />
                <span className="text-2xs font-bold">DIRECTIONS</span>
              </a>

              <a
                href={primaryPhone ? `tel:${primaryPhone}` : "#"}
                className="flex flex-col items-center justify-center p-2 rounded-lg border border-blue-100 bg-blue-50/50 hover:bg-blue-100 transition-colors text-blue-700"
              >
                <Phone size={16} className="mb-0.5" />
                <span className="text-2xs font-bold">CALL</span>
              </a>
            </div>

            {/* Info List */}
            <div className="divide-y divide-gray-100 text-xs space-y-2 pt-1">
              {fullAddress && (
                <div className="flex items-start gap-2.5 pt-2 text-gray-700">
                  <MapPin size={14} className="text-gray-400 mt-0.5 shrink-0" />
                  <span>{fullAddress}</span>
                </div>
              )}

              {primaryPhone && (
                <div className="flex items-center gap-2.5 pt-2 text-gray-700">
                  <Phone size={14} className="text-gray-400 shrink-0" />
                  <span>{primaryPhone}</span>
                </div>
              )}

              {formData.businessHours && (
                <div className="flex items-start gap-2.5 pt-2 text-gray-700">
                  <Clock size={14} className="text-gray-400 mt-0.5 shrink-0" />
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-1.5">
                      <span className="font-semibold text-emerald-600">Open Now</span>
                      <span className="text-gray-400 text-2xs">• Regular Hours</span>
                    </div>
                  </div>
                </div>
              )}
            </div>
          </div>
        )}

        {activePreviewTab === 'schema' && (
          <div className="space-y-2">
            <div className="flex items-center justify-between text-2xs text-gray-500 pb-1">
              <span className="font-semibold uppercase tracking-wide">Schema.org JSON-LD Output</span>
              <span className="text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-200 font-medium">
                Valid JSON-LD
              </span>
            </div>
            <pre className="p-3.5 bg-gray-900 text-emerald-400 rounded-lg text-2xs font-mono overflow-x-auto leading-relaxed border border-gray-800">
              {JSON.stringify(schemaJson, null, 2)}
            </pre>
          </div>
        )}

        {activePreviewTab === 'summary' && (
          <div className="space-y-3 bg-white p-4 rounded-xl border border-gray-200">
            <div className="grid grid-cols-2 gap-3 text-xs">
              <div>
                <span className="text-2xs text-gray-400 uppercase font-semibold block">Business Name</span>
                <span className="font-medium text-gray-900">{formData.businessName || "—"}</span>
              </div>
              <div>
                <span className="text-2xs text-gray-400 uppercase font-semibold block">Business Type</span>
                <span className="font-medium text-gray-900 capitalize">{formData.businessType || "—"}</span>
              </div>
              <div>
                <span className="text-2xs text-gray-400 uppercase font-semibold block">Address</span>
                <span className="font-medium text-gray-900">{fullAddress || "—"}</span>
              </div>
              <div>
                <span className="text-2xs text-gray-400 uppercase font-semibold block">Phone</span>
                <span className="font-medium text-gray-900">{primaryPhone || "—"}</span>
              </div>
              <div>
                <span className="text-2xs text-gray-400 uppercase font-semibold block">Email</span>
                <span className="font-medium text-gray-900">{formData.email || "—"}</span>
              </div>
              <div>
                <span className="text-2xs text-gray-400 uppercase font-semibold block">Website</span>
                <span className="font-medium text-gray-900 truncate block">{formData.websiteUrl || "—"}</span>
              </div>
            </div>
          </div>
        )}
      </div>

      {/* Footer Controls */}
      <div className="p-4 bg-white border-t border-gray-200 flex flex-col sm:flex-row items-center justify-between gap-3">
        <button
          type="button"
          onClick={onEdit}
          className="w-full sm:w-auto inline-flex items-center justify-center px-4 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 transition-colors text-xs font-semibold shadow-xs"
        >
          <Edit className="w-3.5 h-3.5 mr-1.5" />
          Edit Fields
        </button>

        <button
          type="button"
          onClick={onConfirm}
          disabled={isSubmitting}
          className="w-full sm:w-auto inline-flex items-center justify-center px-5 py-2 bg-blue-600 text-white rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs disabled:opacity-50 disabled:cursor-not-allowed transition-all duration-150 text-xs font-bold shadow-xs cursor-pointer"
        >
          {isSubmitting ? (
            <>
              <div className="animate-spin rounded-full h-3.5 w-3.5 border-2 border-white border-t-transparent mr-2"></div>
              Saving Profile...
            </>
          ) : (
            <>
              <CheckCircle2 className="w-4 h-4 mr-1.5" />
              Save & Apply Schema
            </>
          )}
        </button>
      </div>
    </div>
  )
}
