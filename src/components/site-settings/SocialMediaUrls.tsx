"use client"

import { useState } from "react"
import { Input } from "../ui/input"
import { Label } from "../ui/label"
import { Button } from "../ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "../ui/card"
import {
  Facebook,
  Twitter,
  Linkedin,
  Instagram,
  Youtube,
  Sparkles,
  Plus,
  X,
  Building2,
  Edit3,
  CheckCircle2,
  ExternalLink,
} from "lucide-react"
import type { SiteSettingsProps } from "./types"
import { __, _nx, sprintf } from '@wordpress/i18n';

interface ExtendedSiteSettingsProps extends SiteSettingsProps {
  onAddCustomPlatform: (name: string, url: string) => void
  onUpdateCustomPlatform: (id: string, field: "name" | "url", value: string) => void
  onRemoveCustomPlatform: (id: string) => void
  onSubmit: () => void | Promise<boolean>
  onEdit: () => void
  isSubmitted: boolean
  isSaving?: boolean
}

export function SocialMediaUrls({
  formData,
  onInputChange,
  onAddCustomPlatform,
  onUpdateCustomPlatform,
  onRemoveCustomPlatform,
  onSubmit,
  onEdit,
  isSubmitted,
  isSaving = false,
}: ExtendedSiteSettingsProps) {
  const [showAddForm, setShowAddForm] = useState(false)
  const [newPlatformName, setNewPlatformName] = useState("")
  const [newPlatformUrl, setNewPlatformUrl] = useState("")

  const primaryPlatforms = [
    {
      key: "facebook_url",
      label: __('Facebook Page', 'digispot-ai'),
      icon: Facebook,
      color: "text-brand-600",
      placeholder: "https://facebook.com/yourpage",
    },
    {
      key: "twitter_url",
      label: __('Twitter Profile', 'digispot-ai'),
      icon: Twitter,
      color: "text-sky-500",
      placeholder: "https://twitter.com/yourusername",
    },
    {
      key: "linkedin_url",
      label: __('LinkedIn Page', 'digispot-ai'),
      icon: Linkedin,
      color: "text-brand-700",
      placeholder: "https://linkedin.com/company/yourcompany",
    },
    {
      key: "instagram_url",
      label: __('Instagram Profile', 'digispot-ai'),
      icon: Instagram,
      color: "text-pink-600",
      placeholder: "https://instagram.com/yourusername",
    },
    {
      key: "youtube_url",
      label: __('YouTube Channel', 'digispot-ai'),
      icon: Youtube,
      color: "text-red-600",
      placeholder: "https://youtube.com/c/yourchannel",
    },
    {
      key: "crunchbase_url",
      label: __('Crunchbase Profile', 'digispot-ai'),
      icon: Building2,
      color: "text-brand-800",
      placeholder: "https://crunchbase.com/organization/yourcompany",
    },
  ]

  const handleAddPlatform = () => {
    if (newPlatformName.trim() && newPlatformUrl.trim()) {
      onAddCustomPlatform(newPlatformName.trim(), newPlatformUrl.trim())
      setNewPlatformName("")
      setNewPlatformUrl("")
      setShowAddForm(false)
    }
  }

  const handleCancelAdd = () => {
    setNewPlatformName("")
    setNewPlatformUrl("")
    setShowAddForm(false)
  }

  if (isSubmitted) {
    const allPlatforms = [
      ...primaryPlatforms.filter((p) => formData[p.key as keyof typeof formData]),
      ...formData.custom_social_platforms,
    ]

    return (
      <div className="space-y-8">
        <div className="mb-8">
          <div className="flex items-center justify-between mb-4">
            <div className="flex items-center gap-3">
              <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-600">
                <CheckCircle2 className="h-4 w-4" />
              </div>
              <div>
                <h2 className="text-base font-semibold text-gray-900">{__('Social Media URLs', 'digispot-ai')}</h2>
                <p className="text-xs text-brand-700 mt-0.5 font-medium flex items-center gap-1.5">
                  <CheckCircle2 className="h-3.5 w-3.5" />
                  {sprintf(_nx('%s Platform Connected', '%s Platforms Connected', allPlatforms.length, '%s: all platforms count', 'digispot-ai'), allPlatforms.length)}
                </p>
              </div>
            </div>
            <Button
              onClick={onEdit}
              variant="outline"
              className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200 bg-transparent"
            >
              <Edit3 className="h-4 w-4 mr-2" />
              {__('Edit Platforms', 'digispot-ai')}
            </Button>
          </div>
        </div>

        <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
          <CardHeader className="pb-4">
            <CardTitle className="text-lg font-semibold text-gray-900">{__('Connected Platforms', 'digispot-ai')}</CardTitle>
            <CardDescription className="text-gray-600">
              {__('Your social media profiles are configured and ready for SEO optimization', 'digispot-ai')}
            </CardDescription>
          </CardHeader>
          <CardContent>
            {allPlatforms.length > 0 ? (
              <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                {primaryPlatforms
                  .filter((p) => formData[p.key as keyof typeof formData])
                  .map((platform) => {
                    const Icon = platform.icon
                    return (
                      <div key={platform.key} className="flex items-center gap-3 p-4 bg-gray-50 rounded-lg">
                        <Icon className={`h-5 w-5 ${platform.color}`} />
                        <div className="flex-1">
                          <p className="font-medium text-gray-900">{platform.label}</p>
                          <p className="text-sm text-gray-600 flex items-center gap-1">
                            {formData[platform.key as keyof typeof formData] as string}
                            <ExternalLink className="h-3 w-3" />
                          </p>
                        </div>
                      </div>
                    )
                  })}
                {formData.custom_social_platforms.map((platform) => (
                  <div key={platform.id} className="flex items-center gap-3 p-4 bg-gray-50 rounded-lg">
                    <div className="h-5 w-5 bg-gradient-to-br from-blue-600 to-brand-600 rounded-full flex items-center justify-center">
                      <span className="text-white text-xs font-bold">{platform.name.charAt(0).toUpperCase()}</span>
                    </div>
                    <div className="flex-1">
                      <p className="font-medium text-gray-900">{platform.name}</p>
                      <p className="text-sm text-gray-600 flex items-center gap-1">
                        {platform.url}
                        <ExternalLink className="h-3 w-3" />
                      </p>
                    </div>
                  </div>
                ))}
              </div>
            ) : (
              <div className="text-center py-8">
                <Sparkles className="h-12 w-12 text-gray-400 mx-auto mb-4" />
                <p className="text-gray-600">{__('No social media platforms configured yet', 'digispot-ai')}</p>
              </div>
            )}
          </CardContent>
        </Card>
      </div>
    )
  }

  return (
    <div className="space-y-8">
      <div className="mb-8">
        <div className="flex items-center gap-3 mb-4">
          <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-600">
            <Sparkles className="h-4 w-4" />
          </div>
          <div>
            <h2 className="text-base font-semibold text-gray-900">{__('Social Media URLs', 'digispot-ai')}</h2>
            <p className="text-xs text-gray-500 mt-0.5">{__('Connect your social media profiles for better SEO', 'digispot-ai')}</p>
          </div>
        </div>
      </div>

      <Card className="border-0 shadow-lg bg-white/80 backdrop-blur-sm">
        <CardHeader className="pb-6">
          <div className="flex items-center justify-between">
            <div>
              <CardTitle className="text-lg font-semibold text-gray-900">{__('Social Media Platforms', 'digispot-ai')}</CardTitle>
              <CardDescription className="text-gray-600">
                {__('These URLs are used for OpenGraph tags and Schema markup to improve social sharing', 'digispot-ai')}
              </CardDescription>
            </div>
            <Button
              onClick={() => setShowAddForm(true)}
              variant="outline"
              size="sm"
              className="hover:bg-brand-50 hover:border-brand-300 transition-all duration-200"
            >
              <Plus className="h-4 w-4 mr-2" />
              {__('Add Social URL', 'digispot-ai')}
            </Button>
          </div>
        </CardHeader>
        <CardContent className="space-y-6">
          {/* Primary Platforms */}
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
            {primaryPlatforms.map((platform) => {
              const Icon = platform.icon
              return (
                <div key={platform.key} className="space-y-3">
                  <Label htmlFor={platform.key} className="text-sm font-medium text-gray-700 flex items-center gap-2">
                    <Icon className={`h-4 w-4 ${platform.color}`} />
                    {platform.label}
                  </Label>
                  <Input
                    id={platform.key}
                    value={formData[platform.key as keyof typeof formData] as string}
                    onChange={(e) => onInputChange(platform.key, e.target.value)}
                    placeholder={platform.placeholder}
                    className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 h-11"
                  />
                </div>
              )
            })}
          </div>

          {/* Add New Platform Form */}
          {showAddForm && (
            <div className="border-2 border-dashed border-brand-200 rounded-xl p-6 bg-brand-50/30">
              <h4 className="text-sm font-semibold text-gray-900 mb-4 flex items-center gap-2">
                <Plus className="h-4 w-4 text-brand-600" />
                {__('Add Custom Social Platform', 'digispot-ai')}
              </h4>
              <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-4">
                <div className="space-y-2">
                  <Label htmlFor="new-platform-name" className="text-sm font-medium text-gray-700">
                    {__('Platform Name', 'digispot-ai')}
                  </Label>
                  <Input
                    id="new-platform-name"
                    value={newPlatformName}
                    onChange={(e) => setNewPlatformName(e.target.value)}
                    placeholder={__('e.g., TikTok, Pinterest, Discord', 'digispot-ai')}
                    className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 h-11"
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="new-platform-url" className="text-sm font-medium text-gray-700">
                    {__('Profile URL', 'digispot-ai')}
                  </Label>
                  <Input
                    id="new-platform-url"
                    value={newPlatformUrl}
                    onChange={(e) => setNewPlatformUrl(e.target.value)}
                    placeholder="https://platform.com/yourprofile"
                    className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 h-11"
                  />
                </div>
              </div>
              <div className="flex gap-3">
                <Button
                  onClick={handleAddPlatform}
                  size="sm"
                  className="bg-brand-500 text-white hover:text-white focus:text-white active:text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150"
                  disabled={!newPlatformName.trim() || !newPlatformUrl.trim()}
                >
                  {__('Add Platform', 'digispot-ai')}
                </Button>
                <Button onClick={handleCancelAdd} variant="outline" size="sm">
                  {__('Cancel', 'digispot-ai')}
                </Button>
              </div>
            </div>
          )}

          {/* Custom Platforms */}
          {formData.custom_social_platforms.length > 0 && (
            <div className="space-y-4">
              <div className="flex items-center gap-2 pt-4 border-t border-gray-200">
                <div className="h-2 w-2 bg-gradient-to-r from-blue-600 to-brand-600 rounded-full"></div>
                <h4 className="text-sm font-semibold text-gray-700">{__('Custom Platforms', 'digispot-ai')}</h4>
              </div>
              <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {formData.custom_social_platforms.map((platform) => (
                  <div key={platform.id} className="space-y-3">
                    <div className="flex items-center justify-between">
                      <Label className="text-sm font-medium text-gray-700 flex items-center gap-2">
                        <div className="h-4 w-4 bg-gradient-to-br from-blue-600 to-brand-600 rounded-full flex items-center justify-center">
                          <span className="text-white text-xs font-bold">{platform.name.charAt(0).toUpperCase()}</span>
                        </div>
                        <Input
                          value={platform.name}
                          onChange={(e) => onUpdateCustomPlatform(platform.id, "name", e.target.value)}
                          className="border-none p-0 h-auto bg-transparent text-sm font-medium text-gray-700 focus:ring-0 focus:border-none"
                          placeholder={__('Platform name', 'digispot-ai')}
                        />
                      </Label>
                      <Button
                        onClick={() => onRemoveCustomPlatform(platform.id)}
                        variant="ghost"
                        size="sm"
                        className="h-6 w-6 p-0 text-gray-400 hover:text-red-500 hover:bg-red-50"
                      >
                        <X className="h-3 w-3" />
                      </Button>
                    </div>
                    <Input
                      value={platform.url}
                      onChange={(e) => onUpdateCustomPlatform(platform.id, "url", e.target.value)}
                      placeholder="https://platform.com/yourprofile"
                      className="border-gray-200 focus:border-brand-500 focus:ring-brand-500/20 transition-all duration-200 h-11"
                    />
                  </div>
                ))}
              </div>
            </div>
          )}

          <div className="flex justify-end pt-6">
            <Button
              onClick={onSubmit}
              disabled={isSaving}
              size="lg"
              className="bg-brand-500 text-white hover:text-white focus:text-white active:text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 shadow-xs px-8 disabled:opacity-50 disabled:pointer-events-none"
            >
              <CheckCircle2 className="h-5 w-5 mr-2" />
              {isSaving ? __('Saving…', 'digispot-ai') : __('Complete Social Setup', 'digispot-ai')}
            </Button>
          </div>
        </CardContent>
      </Card>
    </div>
  )
}
