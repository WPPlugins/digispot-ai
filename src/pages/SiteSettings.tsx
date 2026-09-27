import { useState, useEffect } from "react"
import { Globe, Code2, ShieldCheck, ImageIcon, Building2, Share2, Info } from "lucide-react"
import { PageHeader } from "../components/ui/page-header"
import { AppNotice } from "../components/ui/app-notice"
import { BasicSiteInfo } from "../components/site-settings/BasicSiteInfo"
import { SocialMediaUrls } from "../components/site-settings/SocialMediaUrls"
import { SchemaMarkup } from "../components/site-settings/SchemaMarkup"
import { useFormData } from "../components/site-settings/useFormData"

const SECTIONS = [
  {
    id: "basic-info",
    label: "Basic Site Info & Branding",
    icon: Globe,
    description: "Site title, description, logo, and favicon",
  },
  {
    id: "social-media",
    label: "Social Media Profiles",
    icon: Share2,
    description: "Connect brand social links for sameAs schema",
  },
  {
    id: "schema-markup",
    label: "Organization Schema",
    icon: Code2,
    description: "Structured data graph & JSON-LD for Google",
  },
]

export default function SiteSettings() {
  const [activeSection, setActiveSection] = useState("basic-info")
  const {
    formData,
    isLoaded,
    loadFailed,
    isSaving,
    saveNotice,
    clearSaveNotice,
    handleInputChange,
    handleFileUpload,
    submitBasicInfo,
    submitSocialMedia,
    submitSchema,
    submitImportedSchema,
    editBasicInfo,
    editSocialMedia,
    editSchema,
    addCustomPlatform,
    updateCustomPlatform,
    removeCustomPlatform,
    updateSchemaWithSite,
  } = useFormData()

  useEffect(() => {
    if (!saveNotice || saveNotice.type !== "ok") return
    const t = setTimeout(() => clearSaveNotice(), 3500)
    return () => clearTimeout(t)
  }, [saveNotice, clearSaveNotice])

  const renderContent = () => {
    switch (activeSection) {
      case "basic-info":
        return (
          <BasicSiteInfo
            formData={formData}
            onInputChange={handleInputChange}
            onFileUpload={handleFileUpload}
            onSubmit={submitBasicInfo}
            onEdit={editBasicInfo}
            isSubmitted={formData.basic_info_submitted}
            isSaving={isSaving}
          />
        )
      case "social-media":
        return (
          <SocialMediaUrls
            formData={formData}
            onInputChange={handleInputChange}
            onFileUpload={handleFileUpload}
            onAddCustomPlatform={addCustomPlatform}
            onUpdateCustomPlatform={updateCustomPlatform}
            onRemoveCustomPlatform={removeCustomPlatform}
            onSubmit={submitSocialMedia}
            onEdit={editSocialMedia}
            isSubmitted={formData.social_media_submitted}
            isSaving={isSaving}
          />
        )
      case "schema-markup":
        return (
          <SchemaMarkup
            formData={formData}
            onInputChange={handleInputChange}
            onFileUpload={handleFileUpload}
            onSubmit={submitSchema}
            onSubmitImported={submitImportedSchema}
            onEdit={editSchema}
            isSubmitted={formData.schema_submitted}
            onUpdateSchema={updateSchemaWithSite}
            isSaving={isSaving}
          />
        )
      default:
        return null
    }
  }

  return (
    <div className="space-y-4 w-full">
      <PageHeader
        title="Site & Branding"
        description="Configure your site branding, logo assets, social media graphs, and Organization schema markup for search engines."
        icon={<Building2 className="h-5 w-5 text-brand-600" />}
      />

      {saveNotice && (
        <AppNotice
          variant={saveNotice.type === "err" ? "error" : "success"}
          message={saveNotice.msg}
          onDismiss={clearSaveNotice}
        />
      )}

      {/* Modern Top Tab Selector */}
      <div className="bg-white rounded-xl border border-gray-200/90 p-2 shadow-xs">
        <div className="grid grid-cols-1 md:grid-cols-3 gap-2">
          {SECTIONS.map((sec) => {
            const Icon = sec.icon
            const isActive = activeSection === sec.id
            return (
              <button
                key={sec.id}
                type="button"
                onClick={() => setActiveSection(sec.id)}
                className={`flex items-start gap-3 p-3 text-left rounded-xl transition-all ${
                  isActive
                    ? "bg-brand-50/80 border border-brand-200 text-brand-900 ring-1 ring-brand-300/60 shadow-xs"
                    : "bg-gray-50/50 hover:bg-gray-100/70 text-gray-700 border border-transparent"
                }`}
              >
                <div
                  className={`p-2 rounded-lg shrink-0 mt-0.5 ${
                    isActive ? "bg-brand-500 text-white shadow-xs" : "bg-gray-200/80 text-gray-600"
                  }`}
                >
                  <Icon size={16} />
                </div>
                <div className="min-w-0">
                  <p className={`text-xs font-bold leading-snug ${isActive ? "text-brand-950" : "text-gray-900"}`}>
                    {sec.label}
                  </p>
                  <p className="text-2xs text-gray-500 mt-0.5 line-clamp-1">{sec.description}</p>
                </div>
              </button>
            )
          })}
        </div>
      </div>

      {/* Main Form & Live Knowledge Graph Grid */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
        {/* Main Configuration Card */}
        <div className="lg:col-span-8 bg-white rounded-xl border border-gray-200/90 p-5 sm:p-6 shadow-xs">
          {loadFailed ? (
            <div className="flex flex-col items-center justify-center py-20 text-center text-sm text-gray-600 gap-3">
              <Info className="h-8 w-8 text-rose-500 mb-1" />
              <p className="font-semibold text-gray-900">Couldn’t load your saved site settings.</p>
              <p className="text-xs text-gray-500 max-w-sm">Editing is temporarily paused to avoid overwriting your saved data.</p>
              <button
                onClick={() => window.location.reload()}
                className="mt-2 px-4 py-2 bg-brand-500 text-white text-xs font-semibold rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 shadow-xs cursor-pointer"
              >
                Reload Settings
              </button>
            </div>
          ) : isLoaded ? (
            renderContent()
          ) : (
            <div className="flex flex-col items-center justify-center py-20 text-gray-500 text-xs">
              <div className="animate-spin rounded-full h-8 w-8 border-2 border-brand-500 border-t-transparent mb-3"></div>
              Loading site configuration...
            </div>
          )}
        </div>

        {/* Live Brand & Schema Knowledge Preview Card */}
        <div className="lg:col-span-4 space-y-4">
          <div className="bg-white rounded-xl border border-gray-200/90 p-5 shadow-xs space-y-4">
            <div className="flex items-center justify-between border-b border-gray-100 pb-3">
              <div className="flex items-center gap-2">
                <ShieldCheck size={16} className="text-emerald-600" />
                <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">
                  Brand Knowledge Graph
                </h3>
              </div>
              <span className="text-3xs font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                Live Google Preview
              </span>
            </div>

            {/* Logo + Identity Badge */}
            <div className="flex items-center gap-3.5 p-3 rounded-xl bg-gray-50/80 border border-gray-100">
              <div className="w-14 h-14 rounded-xl bg-white border border-gray-200 flex items-center justify-center overflow-hidden shrink-0 shadow-2xs">
                {formData.site_logo ? (
                  <img src={formData.site_logo} alt="Brand Logo" className="w-full h-full object-contain p-1" />
                ) : (
                  <ImageIcon className="h-6 w-6 text-gray-400" />
                )}
              </div>
              <div className="min-w-0 flex-1">
                <p className="text-xs font-bold text-gray-900 truncate">
                  {formData.site_title || "Site Title Not Set"}
                </p>
                <p className="text-2xs text-brand-600 font-medium truncate mt-0.5">
                  {formData.site_url || "https://example.com"}
                </p>
                <p className="text-3xs text-gray-500 capitalize mt-0.5">
                  Type: {formData.schema_data?.organization_type || "Organization"}
                </p>
              </div>
            </div>

            {/* Description Snippet */}
            <div className="p-3 rounded-xl bg-gray-50/50 border border-gray-100">
              <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 block mb-1">
                Meta Description
              </span>
              <p className="text-2xs text-gray-700 leading-relaxed line-clamp-3">
                {formData.meta_description || "No site description set yet. Search engines use this text for brand knowledge panels and site home results."}
              </p>
            </div>

            {/* Social Links Summary */}
            <div className="p-3 rounded-xl bg-gray-50/50 border border-gray-100 space-y-2">
              <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 block">
                Linked SameAs Profiles
              </span>
              <div className="flex flex-wrap gap-1.5 text-2xs">
                {formData.facebook_url && (
                  <span className="px-2 py-0.5 rounded bg-brand-50 text-brand-700 border border-brand-100 font-medium">Facebook</span>
                )}
                {formData.twitter_url && (
                  <span className="px-2 py-0.5 rounded bg-sky-50 text-sky-700 border border-sky-100 font-medium">Twitter / X</span>
                )}
                {formData.linkedin_url && (
                  <span className="px-2 py-0.5 rounded bg-brand-50 text-brand-700 border border-indigo-100 font-medium">LinkedIn</span>
                )}
                {formData.instagram_url && (
                  <span className="px-2 py-0.5 rounded bg-pink-50 text-pink-700 border border-pink-100 font-medium">Instagram</span>
                )}
                {formData.youtube_url && (
                  <span className="px-2 py-0.5 rounded bg-red-50 text-red-700 border border-red-100 font-medium">YouTube</span>
                )}
                {!formData.facebook_url && !formData.twitter_url && !formData.linkedin_url && !formData.instagram_url && !formData.youtube_url && (
                  <span className="text-gray-400 text-3xs">No social links configured yet.</span>
                )}
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}
