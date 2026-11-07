import { useState, useEffect } from "react";
import { useLocation } from "react-router-dom";
import {
  Globe,
  Code2,
  ShieldCheck,
  ImageIcon,
  Building2,
  Share2,
  Info,
  Palette,
  Layers,
} from "lucide-react";
import { PageHeader } from "../components/ui/page-header";
import { AppNotice } from "../components/ui/app-notice";
import { BasicSiteInfo } from "../components/site-settings/BasicSiteInfo";
import { SocialMediaUrls } from "../components/site-settings/SocialMediaUrls";
import { SchemaMarkup } from "../components/site-settings/SchemaMarkup";
import { ThemeCompatCard } from "../components/site-settings/ThemeCompatCard";
import { SchemaTemplates } from "../components/site-settings/SchemaTemplates";
import { useFormData } from "../components/site-settings/useFormData";
import { __, _x, sprintf } from "@wordpress/i18n";

const SECTIONS = [
  {
    id: "basic-info",
    label: __("Basic Site Info & Branding", "digispot-ai"),
    icon: Globe,
    description: __(
      "Site title, description, logo, and favicon",
      "digispot-ai",
    ),
  },
  {
    id: "social-media",
    label: __("Social Media Profiles", "digispot-ai"),
    icon: Share2,
    description: __(
      "Connect brand social links for sameAs schema",
      "digispot-ai",
    ),
  },
  {
    id: "schema-markup",
    label: __("Organization Schema", "digispot-ai"),
    icon: Code2,
    description: __(
      "Structured data graph & JSON-LD for Google",
      "digispot-ai",
    ),
  },
  {
    id: "schema-templates",
    label: __("Schema Templates", "digispot-ai"),
    icon: Layers,
    description: __("Schema type by post type, category or URL", "digispot-ai"),
  },
  {
    id: "theme-compat",
    label: __("Theme & Cache", "digispot-ai"),
    icon: Palette,
    description: __(
      "Title handling, page cache and headless support",
      "digispot-ai",
    ),
  },
];

export default function SiteSettings() {
  const location = useLocation();
  const requested = new URLSearchParams(location.search).get("section");
  const [activeSection, setActiveSection] = useState(
    SECTIONS.some((s) => s.id === requested)
      ? (requested as string)
      : "basic-info",
  );
  // Sections with their own fetch/save and no brand preview column.
  const isThemeCompat =
    activeSection === "theme-compat" || activeSection === "schema-templates";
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
  } = useFormData();

  useEffect(() => {
    if (!saveNotice || saveNotice.type !== "ok") return;
    const t = setTimeout(() => clearSaveNotice(), 3500);
    return () => clearTimeout(t);
  }, [saveNotice, clearSaveNotice]);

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
        );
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
        );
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
        );
      default:
        return null;
    }
  };

  return (
    <div className="space-y-4 w-full">
      <PageHeader
        title={__("Site identity & schema", "digispot-ai")}
        description={__(
          "Configure your site branding, logo assets, social media graphs, and Organization schema markup for search engines.",
          "digispot-ai",
        )}
        icon={<Building2 className="h-5 w-5 text-brand-600" />}
      />

      {saveNotice && (
        <AppNotice
          variant={saveNotice.type === "err" ? "error" : "success"}
          message={saveNotice.msg}
          onDismiss={clearSaveNotice}
        />
      )}

      <div className="grid grid-cols-1 gap-4 md:grid-cols-[260px_1fr]">
        {/* Navigation Sidebar */}
        <nav className="space-y-1.5 flex-shrink-0">
          {SECTIONS.map((sec) => {
            const Icon = sec.icon;
            const isActive = activeSection === sec.id;
            return (
              <button
                key={sec.id}
                type="button"
                onClick={() => setActiveSection(sec.id)}
                className={`flex w-full items-center gap-2.5 rounded-md border px-3 py-2.5 text-left transition-colors ${
                  isActive
                    ? "border-brand-300 bg-brand-50"
                    : "border-gray-200 bg-white hover:bg-gray-50"
                }`}
              >
                <span
                  className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-md ${
                    isActive
                      ? "bg-brand-100 text-brand-600"
                      : "bg-gray-100 text-gray-400"
                  }`}
                >
                  <Icon size={15} />
                </span>
                <span className="min-w-0 flex-1">
                  <span className="flex flex-wrap items-center gap-1.5 text-sm font-medium text-gray-900">
                    <span className="truncate">{sec.label}</span>
                  </span>
                  <span className="text-2xs text-gray-500 line-clamp-1">
                    {sec.description}
                  </span>
                </span>
              </button>
            );
          })}
        </nav>

        {/* Content Area */}
        <div className="grid grid-cols-1 xl:grid-cols-12 gap-4 items-start">
          {/* Main Form & Live Knowledge Graph Grid */}

          {/* Main Configuration Card */}
          <div
            className={`${isThemeCompat ? "xl:col-span-12" : "xl:col-span-8"} bg-white rounded-xl border border-gray-200/90 p-5 sm:p-6 shadow-xs`}
          >
            {isThemeCompat ? (
              // Independent of the site-settings form: its own fetch and save.
              activeSection === "schema-templates" ? (
                <SchemaTemplates />
              ) : (
                <ThemeCompatCard />
              )
            ) : loadFailed ? (
              <div className="flex flex-col items-center justify-center py-20 text-center text-sm text-gray-600 gap-3">
                <Info className="h-8 w-8 text-rose-500 mb-1" />
                <p className="font-semibold text-gray-900">
                  {__("Couldn’t load your saved site settings.", "digispot-ai")}
                </p>
                <p className="text-xs text-gray-500 max-w-sm">
                  {__(
                    "Editing is temporarily paused to avoid overwriting your saved data.",
                    "digispot-ai",
                  )}
                </p>
                <button
                  onClick={() => window.location.reload()}
                  className="mt-2 px-4 py-2 bg-brand-500 text-white text-xs font-semibold rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 shadow-xs cursor-pointer"
                >
                  {__("Reload Settings", "digispot-ai")}
                </button>
              </div>
            ) : isLoaded ? (
              renderContent()
            ) : (
              <div className="flex flex-col items-center justify-center py-20 text-gray-500 text-xs">
                <div className="animate-spin rounded-full h-8 w-8 border-2 border-brand-500 border-t-transparent mb-3"></div>
                {__("Loading site configuration...", "digispot-ai")}
              </div>
            )}
          </div>

          {/* Live Brand & Schema Knowledge Preview Card */}
          <div
            className={`xl:col-span-4 space-y-4 ${isThemeCompat ? "hidden" : ""}`}
          >
            <div className="bg-white rounded-xl border border-gray-200/90 p-5 shadow-xs space-y-4">
              <div className="flex items-center justify-between border-b border-gray-100 pb-3">
                <div className="flex items-center gap-2">
                  <ShieldCheck size={16} className="text-emerald-600" />
                  <h3 className="text-xs font-bold text-gray-900 uppercase tracking-wide">
                    {__("Brand Knowledge Graph", "digispot-ai")}
                  </h3>
                </div>
                <span className="text-3xs font-semibold px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                  {__("Live Google Preview", "digispot-ai")}
                </span>
              </div>

              {/* Logo + Identity Badge */}
              <div className="flex items-center gap-3.5 p-3 rounded-xl bg-gray-50/80 border border-gray-100">
                <div className="w-14 h-14 rounded-xl bg-white border border-gray-200 flex items-center justify-center overflow-hidden shrink-0 shadow-2xs">
                  {formData.site_logo ? (
                    <img
                      src={formData.site_logo}
                      alt={__("Brand Logo", "digispot-ai")}
                      className="w-full h-full object-contain p-1"
                    />
                  ) : (
                    <ImageIcon className="h-6 w-6 text-gray-400" />
                  )}
                </div>
                <div className="min-w-0 flex-1">
                  <p className="text-xs font-bold text-gray-900 truncate">
                    {formData.site_title ||
                      __("Site Title Not Set", "digispot-ai")}
                  </p>
                  <p className="text-2xs text-brand-600 font-medium truncate mt-0.5">
                    {formData.site_url || "https://example.com"}
                  </p>
                  <p className="text-3xs text-gray-500 capitalize mt-0.5">
                    {sprintf(
                      _x("Type: %s", "%s: organization type", "digispot-ai"),
                      formData.schema_data?.organization_type ||
                        __("Organization", "digispot-ai"),
                    )}
                  </p>
                </div>
              </div>

              {/* Description Snippet */}
              <div className="p-3 rounded-xl bg-gray-50/50 border border-gray-100">
                <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 block mb-1">
                  {__("Meta Description", "digispot-ai")}
                </span>
                <p className="text-2xs text-gray-700 leading-relaxed line-clamp-3">
                  {formData.meta_description ||
                    __(
                      "No site description set yet. Search engines use this text for brand knowledge panels and site home results.",
                      "digispot-ai",
                    )}
                </p>
              </div>

              {/* Social Links Summary */}
              <div className="p-3 rounded-xl bg-gray-50/50 border border-gray-100 space-y-2">
                <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 block">
                  {__("Linked SameAs Profiles", "digispot-ai")}
                </span>
                <div className="flex flex-wrap gap-1.5 text-2xs">
                  {formData.facebook_url && (
                    <span className="px-2 py-0.5 rounded bg-brand-50 text-brand-700 border border-brand-100 font-medium">
                      {__("Facebook", "digispot-ai")}
                    </span>
                  )}
                  {formData.twitter_url && (
                    <span className="px-2 py-0.5 rounded bg-sky-50 text-sky-700 border border-sky-100 font-medium">
                      {__("Twitter / X", "digispot-ai")}
                    </span>
                  )}
                  {formData.linkedin_url && (
                    <span className="px-2 py-0.5 rounded bg-brand-50 text-brand-700 border border-indigo-100 font-medium">
                      {__("LinkedIn", "digispot-ai")}
                    </span>
                  )}
                  {formData.instagram_url && (
                    <span className="px-2 py-0.5 rounded bg-pink-50 text-pink-700 border border-pink-100 font-medium">
                      {__("Instagram", "digispot-ai")}
                    </span>
                  )}
                  {formData.youtube_url && (
                    <span className="px-2 py-0.5 rounded bg-red-50 text-red-700 border border-red-100 font-medium">
                      {__("YouTube", "digispot-ai")}
                    </span>
                  )}
                  {!formData.facebook_url &&
                    !formData.twitter_url &&
                    !formData.linkedin_url &&
                    !formData.instagram_url &&
                    !formData.youtube_url && (
                      <span className="text-gray-400 text-3xs">
                        {__("No social links configured yet.", "digispot-ai")}
                      </span>
                    )}
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
