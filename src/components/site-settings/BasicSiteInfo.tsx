"use client"

import { Input } from "../ui/input"
import { Label } from "../ui/label"
import { Textarea } from "../ui/textarea"
import { Button } from "../ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "../ui/card"
import { Globe, ImageIcon, Upload, ExternalLink, Edit3, CheckCircle2 } from "lucide-react"
import type { SiteSettingsProps } from "./types"

interface ExtendedBasicSiteInfoProps extends SiteSettingsProps {
  onSubmit: () => void | Promise<boolean>
  onEdit: () => void
  isSubmitted: boolean
  isSaving?: boolean
}

export function BasicSiteInfo({
  formData,
  onInputChange,
  onFileUpload,
  onSubmit,
  onEdit,
  isSubmitted,
  isSaving = false,
}: ExtendedBasicSiteInfoProps) {
  if (isSubmitted) {
    return (
      <div className="space-y-8">
        <div className="mb-8">
          <div className="flex items-center justify-between mb-4">
            <div className="flex items-center gap-3">
              <div className="p-3 bg-gradient-to-br from-emerald-500 to-teal-600 rounded-xl shadow-lg">
                <CheckCircle2 className="h-6 w-6 text-white" />
              </div>
              <div>
                <h2 className="text-2xl font-bold text-gray-900">Basic Site Information</h2>
                <p className="text-emerald-600 mt-1 font-medium flex items-center gap-2">
                  <CheckCircle2 className="h-4 w-4" />
                  Configuration Complete
                </p>
              </div>
            </div>
            <Button
              onClick={onEdit}
              variant="outline"
              className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200 bg-transparent"
            >
              <Edit3 className="h-4 w-4 mr-2" />
              Edit Settings
            </Button>
          </div>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
            <CardHeader className="pb-4">
              <CardTitle className="text-lg font-semibold text-gray-900">Site Details</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Site Title</p>
                <p className="text-lg font-bold text-gray-900">{formData.site_title || "Not specified"}</p>
              </div>
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Website URL</p>
                <p className="text-lg font-medium text-brand-600 flex items-center gap-2">
                  {formData.site_url || "Not specified"}
                  {formData.site_url && <ExternalLink className="h-4 w-4" />}
                </p>
              </div>
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">Meta Description</p>
                <p className="text-sm text-gray-800 leading-relaxed">{formData.meta_description || "Not specified"}</p>
              </div>
            </CardContent>
          </Card>

          <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
            <CardHeader className="pb-4">
              <CardTitle className="text-lg font-semibold text-gray-900">Brand Assets</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div>
                <p className="text-sm font-medium text-gray-600 mb-2">Site Logo</p>
                <div className="w-16 h-16 bg-gradient-to-br from-gray-100 to-gray-200 rounded-lg flex items-center justify-center shadow-sm overflow-hidden">
                  {formData.site_logo ? (
                    <img 
                      src={formData.site_logo} 
                      alt="Site Logo" 
                      className="w-full h-full object-cover rounded-lg"
                    />
                  ) : (
                    <ImageIcon className="h-6 w-6 text-gray-400" />
                  )}
                </div>
              </div>
              <div>
                <p className="text-sm font-medium text-gray-600 mb-2">Favicon</p>
                <div className="w-10 h-10 bg-gradient-to-br from-gray-100 to-gray-200 rounded-lg flex items-center justify-center shadow-sm overflow-hidden">
                  {formData.favicon_logo ? (
                    <img 
                      src={formData.favicon_logo} 
                      alt="Favicon" 
                      className="w-full h-full object-cover rounded-lg"
                    />
                  ) : (
                    <ImageIcon className="h-4 w-4 text-gray-400" />
                  )}
                </div>
              </div>
            </CardContent>
          </Card>
        </div>
      </div>
    )
  }

  return (
    <div className="space-y-8">
      <div className="mb-8">
        <div className="flex items-center gap-3 mb-4">
          <div className="p-3 bg-gradient-to-br from-emerald-500 to-teal-600 rounded-xl shadow-lg">
            <Globe className="h-6 w-6 text-white" />
          </div>
          <div>
            <h2 className="text-2xl font-bold text-gray-900">Basic Site Information</h2>
            <p className="text-gray-600 mt-1">Configure your site's fundamental SEO settings</p>
          </div>
        </div>
      </div>

      <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
        <CardHeader className="pb-6">
          <CardTitle className="text-lg font-semibold text-gray-900">General Settings</CardTitle>
          <CardDescription className="text-gray-600">
            These settings are used for homepage metadata, social previews, and fallbacks
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-6">
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
            {/* Site Title */}
            <div className="space-y-3">
              <Label htmlFor="site_title" className="text-sm font-medium text-gray-700">
                Site Title
              </Label>
              <Input
                id="site_title"
                value={formData.site_title}
                onChange={(e) => onInputChange("site_title", e.target.value)}
                placeholder="Enter your site title"
                className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 h-11"
              />
              <p className="text-xs text-gray-500">This appears in browser tabs and search results</p>
            </div>

            {/* Website URL */}
            <div className="space-y-3">
              <Label htmlFor="site_url" className="text-sm font-medium text-gray-700">
                Website URL
              </Label>
              <div className="relative">
                <Input
                  id="site_url"
                  value={formData.site_url}
                  onChange={(e) => onInputChange("site_url", e.target.value)}
                  placeholder="https://yoursite.com"
                  className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 pr-10 h-11"
                />
                <ExternalLink className="absolute right-3 top-1/2 transform -translate-y-1/2 h-4 w-4 text-gray-400" />
              </div>
              <p className="text-xs text-gray-500">Your site's primary URL</p>
            </div>
          </div>

          {/* Meta Description */}
          <div className="space-y-3">
            <Label htmlFor="meta_description" className="text-sm font-medium text-gray-700">
              Meta Description
            </Label>
            <Textarea
              id="meta_description"
              value={formData.meta_description}
              onChange={(e) => onInputChange("meta_description", e.target.value)}
              placeholder="Enter a brief description of your site (150-160 characters recommended)"
              rows={4}
              className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 resize-none"
            />
            <div className="flex justify-between items-center">
              <p className="text-xs text-gray-500">This appears in search engine results</p>
              <span
                className={`text-xs font-medium ${
                  formData.meta_description.length > 160
                    ? "text-red-500"
                    : formData.meta_description.length > 150
                      ? "text-amber-500"
                      : "text-gray-500"
                }`}
              >
                {formData.meta_description.length}/160 characters
              </span>
            </div>
          </div>
        </CardContent>
      </Card>

      <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
        <CardHeader className="pb-6">
          <CardTitle className="text-lg font-semibold text-gray-900">Brand Assets</CardTitle>
          <CardDescription className="text-gray-600">
            Upload your site logo and favicon for brand consistency
          </CardDescription>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-8">
            {/* Site Logo */}
            <div className="space-y-3">
              <Label className="text-sm font-medium text-gray-700">Site Logo</Label>
              <div className="border-2 border-dashed border-gray-200 rounded-xl p-8 text-center hover:border-brand-300 hover:bg-brand-50/30 transition-all duration-200 group">
                {formData.site_logo ? (
                  // Show selected logo
                  <div className="flex flex-col items-center space-y-4">
                    <div className="w-20 h-20 bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 overflow-hidden border-2 border-gray-100">
                      <img 
                        src={formData.site_logo} 
                        alt="Selected Site Logo" 
                        className="w-full h-full object-cover"
                      />
                    </div>
                    <div>
                      <p className="text-sm font-medium text-green-700 mb-1">✓ Logo Selected</p>
                      <p className="text-xs text-gray-500">Click to change the logo</p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => onFileUpload("site_logo")}
                      className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
                    >
                      <Upload className="h-4 w-4 mr-2" />
                      Change Logo
                    </Button>
                  </div>
                ) : (
                  // Show upload prompt
                  <div className="flex flex-col items-center space-y-4">
                    <div className="p-4 bg-gray-100 rounded-full group-hover:bg-brand-100 transition-colors duration-200">
                      <ImageIcon className="h-8 w-8 text-gray-400 group-hover:text-brand-500" />
                    </div>
                    <div>
                      <p className="text-sm font-medium text-gray-700 mb-1">Upload your site logo</p>
                      <p className="text-xs text-gray-500">PNG, JPG up to 2MB (Recommended: 200x60px)</p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => onFileUpload("site_logo")}
                      className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
                    >
                      <Upload className="h-4 w-4 mr-2" />
                      Choose from Media Library
                    </Button>
                  </div>
                )}
              </div>
            </div>

            {/* Favicon */}
            <div className="space-y-3">
              <Label className="text-sm font-medium text-gray-700">Favicon</Label>
              <div className="border-2 border-dashed border-gray-200 rounded-xl p-8 text-center hover:border-brand-300 hover:bg-brand-50/30 transition-all duration-200 group">
                {formData.favicon_logo ? (
                  // Show selected favicon
                  <div className="flex flex-col items-center space-y-4">
                    <div className="w-16 h-16 bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 overflow-hidden border-2 border-gray-100">
                      <img 
                        src={formData.favicon_logo} 
                        alt="Selected Favicon" 
                        className="w-full h-full object-cover"
                      />
                    </div>
                    <div>
                      <p className="text-sm font-medium text-green-700 mb-1">✓ Favicon Selected</p>
                      <p className="text-xs text-gray-500">Click to change the favicon</p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => onFileUpload("favicon_logo")}
                      className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
                    >
                      <Upload className="h-4 w-4 mr-2" />
                      Change Favicon
                    </Button>
                  </div>
                ) : (
                  // Show upload prompt
                  <div className="flex flex-col items-center space-y-4">
                    <div className="p-4 bg-gray-100 rounded-full group-hover:bg-brand-100 transition-colors duration-200">
                      <ImageIcon className="h-8 w-8 text-gray-400 group-hover:text-brand-500" />
                    </div>
                    <div>
                      <p className="text-sm font-medium text-gray-700 mb-1">Upload favicon</p>
                      <p className="text-xs text-gray-500">ICO, PNG (Recommended: 32x32px)</p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => onFileUpload("favicon_logo")}
                      className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
                    >
                      <Upload className="h-4 w-4 mr-2" />
                      Choose from Media Library
                    </Button>
                  </div>
                )}
              </div>
            </div>
          </div>

          <div className="flex justify-end pt-6">
            <Button
              onClick={onSubmit}
              disabled={isSaving}
              size="lg"
              className="bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 text-white shadow-xs px-8 disabled:opacity-50 disabled:pointer-events-none"
            >
              <CheckCircle2 className="h-5 w-5 mr-2" />
              {isSaving ? "Saving…" : "Complete Basic Setup"}
            </Button>
          </div>
        </CardContent>
      </Card>
    </div>
  )
}
