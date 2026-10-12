"use client"

import { Input } from "../ui/input"
import { Label } from "../ui/label"
import { Textarea } from "../ui/textarea"
import { Button } from "../ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "../ui/card"
import { Globe, ImageIcon, Upload, ExternalLink, Edit3, CheckCircle2 } from "lucide-react"
import type { SiteSettingsProps } from "./types"
import { __ } from '@wordpress/i18n';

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
              <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-600">
                <CheckCircle2 className="h-4 w-4" />
              </div>
              <div>
                <h2 className="text-base font-semibold text-gray-900">{__('Basic Site Information', 'digispot-ai')}</h2>
                <p className="text-xs text-emerald-700 mt-0.5 font-medium flex items-center gap-1.5">
                  <CheckCircle2 className="h-3.5 w-3.5" />
                  {__('Configuration Complete', 'digispot-ai')}
                </p>
              </div>
            </div>
            <Button
              onClick={onEdit}
              variant="outline"
              className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200 bg-transparent"
            >
              <Edit3 className="h-4 w-4 mr-2" />
              {__('Edit Settings', 'digispot-ai')}
            </Button>
          </div>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
            <CardHeader className="pb-4">
              <CardTitle className="text-lg font-semibold text-gray-900">{__('Site Details', 'digispot-ai')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Site Title', 'digispot-ai')}</p>
                <p className="text-lg font-bold text-gray-900">{formData.site_title || __('Not specified', 'digispot-ai')}</p>
              </div>
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Website URL', 'digispot-ai')}</p>
                <p className="text-lg font-medium text-brand-600 flex items-center gap-2">
                  {formData.site_url || __('Not specified', 'digispot-ai')}
                  {formData.site_url && <ExternalLink className="h-4 w-4" />}
                </p>
              </div>
              <div>
                <p className="text-sm font-medium text-gray-600 mb-1">{__('Meta Description', 'digispot-ai')}</p>
                <p className="text-sm text-gray-800 leading-relaxed">{formData.meta_description || __('Not specified', 'digispot-ai')}</p>
              </div>
            </CardContent>
          </Card>

          <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
            <CardHeader className="pb-4">
              <CardTitle className="text-lg font-semibold text-gray-900">{__('Brand Assets', 'digispot-ai')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div>
                <p className="text-sm font-medium text-gray-600 mb-2">{__('Site Logo', 'digispot-ai')}</p>
                <div className="w-16 h-16 bg-gradient-to-br from-gray-100 to-gray-200 rounded-lg flex items-center justify-center shadow-sm overflow-hidden">
                  {formData.site_logo ? (
                    <img 
                      src={formData.site_logo} 
                      alt={__('Site Logo', 'digispot-ai')} 
                      className="w-full h-full object-cover rounded-lg"
                    />
                  ) : (
                    <ImageIcon className="h-6 w-6 text-gray-400" />
                  )}
                </div>
              </div>
              <div>
                <p className="text-sm font-medium text-gray-600 mb-2">{__('Favicon', 'digispot-ai')}</p>
                <div className="w-10 h-10 bg-gradient-to-br from-gray-100 to-gray-200 rounded-lg flex items-center justify-center shadow-sm overflow-hidden">
                  {formData.favicon_logo ? (
                    <img 
                      src={formData.favicon_logo} 
                      alt={__('Favicon', 'digispot-ai')} 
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
          <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-600">
            <Globe className="h-4 w-4" />
          </div>
          <div>
            <h2 className="text-base font-semibold text-gray-900">{__('Basic Site Information', 'digispot-ai')}</h2>
            <p className="text-xs text-gray-500 mt-0.5">{__('Configure your site\'s fundamental SEO settings', 'digispot-ai')}</p>
          </div>
        </div>
      </div>

      <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
        <CardHeader className="pb-6">
          <CardTitle className="text-lg font-semibold text-gray-900">{__('General Settings', 'digispot-ai')}</CardTitle>
          <CardDescription className="text-gray-600">
            {__('These settings are used for homepage metadata, social previews, and fallbacks', 'digispot-ai')}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-6">
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
            {/* Site Title */}
            <div className="space-y-3">
              <Label htmlFor="site_title" className="text-sm font-medium text-gray-700">
                {__('Site Title', 'digispot-ai')}
              </Label>
              <Input
                id="site_title"
                value={formData.site_title}
                onChange={(e) => onInputChange("site_title", e.target.value)}
                placeholder={__('Enter your site title', 'digispot-ai')}
                className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 h-11"
              />
              <p className="text-xs text-gray-500">{__('This appears in browser tabs and search results', 'digispot-ai')}</p>
            </div>

            {/* Website URL */}
            <div className="space-y-3">
              <Label htmlFor="site_url" className="text-sm font-medium text-gray-700">
                {__('Website URL', 'digispot-ai')}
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
              <p className="text-xs text-gray-500">{__('Your site\'s primary URL', 'digispot-ai')}</p>
            </div>
          </div>

          {/* Meta Description */}
          <div className="space-y-3">
            <Label htmlFor="meta_description" className="text-sm font-medium text-gray-700">
              {__('Meta Description', 'digispot-ai')}
            </Label>
            <Textarea
              id="meta_description"
              value={formData.meta_description}
              onChange={(e) => onInputChange("meta_description", e.target.value)}
              placeholder={__('Enter a brief description of your site (150-160 characters recommended)', 'digispot-ai')}
              rows={4}
              className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 resize-none"
            />
            <div className="flex justify-between items-center">
              <p className="text-xs text-gray-500">{__('This appears in search engine results', 'digispot-ai')}</p>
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
          <CardTitle className="text-lg font-semibold text-gray-900">{__('Brand Assets', 'digispot-ai')}</CardTitle>
          <CardDescription className="text-gray-600">
            {__('Upload your site logo and favicon for brand consistency', 'digispot-ai')}
          </CardDescription>
        </CardHeader>
        <CardContent>
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-8">
            {/* Site Logo */}
            <div className="space-y-3">
              <Label className="text-sm font-medium text-gray-700">{__('Site Logo', 'digispot-ai')}</Label>
              <div className="border-2 border-dashed border-gray-200 rounded-xl p-8 text-center hover:border-brand-300 hover:bg-brand-50/30 transition-all duration-200 group">
                {formData.site_logo ? (
                  // Show selected logo
                  <div className="flex flex-col items-center space-y-4">
                    <div className="w-20 h-20 bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 overflow-hidden border-2 border-gray-100">
                      <img 
                        src={formData.site_logo} 
                        alt={__('Selected Site Logo', 'digispot-ai')} 
                        className="w-full h-full object-cover"
                      />
                    </div>
                    <div>
                      <p className="text-sm font-medium text-green-700 mb-1">{__('✓ Logo Selected', 'digispot-ai')}</p>
                      <p className="text-xs text-gray-500">{__('Click to change the logo', 'digispot-ai')}</p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => onFileUpload("site_logo")}
                      className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
                    >
                      <Upload className="h-4 w-4 mr-2" />
                      {__('Change Logo', 'digispot-ai')}
                    </Button>
                  </div>
                ) : (
                  // Show upload prompt
                  <div className="flex flex-col items-center space-y-4">
                    <div className="p-4 bg-gray-100 rounded-full group-hover:bg-brand-100 transition-colors duration-200">
                      <ImageIcon className="h-8 w-8 text-gray-400 group-hover:text-brand-500" />
                    </div>
                    <div>
                      <p className="text-sm font-medium text-gray-700 mb-1">{__('Upload your site logo', 'digispot-ai')}</p>
                      <p className="text-xs text-gray-500">{__('PNG, JPG up to 2MB (Recommended: 200x60px)', 'digispot-ai')}</p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => onFileUpload("site_logo")}
                      className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
                    >
                      <Upload className="h-4 w-4 mr-2" />
                      {__('Choose from Media Library', 'digispot-ai')}
                    </Button>
                  </div>
                )}
              </div>
            </div>

            {/* Favicon */}
            <div className="space-y-3">
              <Label className="text-sm font-medium text-gray-700">{__('Favicon', 'digispot-ai')}</Label>
              <div className="border-2 border-dashed border-gray-200 rounded-xl p-8 text-center hover:border-brand-300 hover:bg-brand-50/30 transition-all duration-200 group">
                {formData.favicon_logo ? (
                  // Show selected favicon
                  <div className="flex flex-col items-center space-y-4">
                    <div className="w-16 h-16 bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 overflow-hidden border-2 border-gray-100">
                      <img 
                        src={formData.favicon_logo} 
                        alt={__('Selected Favicon', 'digispot-ai')} 
                        className="w-full h-full object-cover"
                      />
                    </div>
                    <div>
                      <p className="text-sm font-medium text-green-700 mb-1">{__('✓ Favicon Selected', 'digispot-ai')}</p>
                      <p className="text-xs text-gray-500">{__('Click to change the favicon', 'digispot-ai')}</p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => onFileUpload("favicon_logo")}
                      className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
                    >
                      <Upload className="h-4 w-4 mr-2" />
                      {__('Change Favicon', 'digispot-ai')}
                    </Button>
                  </div>
                ) : (
                  // Show upload prompt
                  <div className="flex flex-col items-center space-y-4">
                    <div className="p-4 bg-gray-100 rounded-full group-hover:bg-brand-100 transition-colors duration-200">
                      <ImageIcon className="h-8 w-8 text-gray-400 group-hover:text-brand-500" />
                    </div>
                    <div>
                      <p className="text-sm font-medium text-gray-700 mb-1">{__('Upload favicon', 'digispot-ai')}</p>
                      <p className="text-xs text-gray-500">{__('ICO, PNG (Recommended: 32x32px)', 'digispot-ai')}</p>
                    </div>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => onFileUpload("favicon_logo")}
                      className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
                    >
                      <Upload className="h-4 w-4 mr-2" />
                      {__('Choose from Media Library', 'digispot-ai')}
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
              {isSaving ? __('Saving…', 'digispot-ai') : __('Complete Basic Setup', 'digispot-ai')}
            </Button>
          </div>
        </CardContent>
      </Card>
    </div>
  )
}
