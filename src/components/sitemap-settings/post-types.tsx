"use client"

import { ToggleSwitch } from "../ui/toggle-switch"
import { FileType, FileText, File, ShoppingCart, MapPin, Newspaper, Video } from "lucide-react"
import { useEffect, useState } from "react"
import { getWooCommerceStatus } from "../../api/updateApi"
import { __ } from '@wordpress/i18n';

interface PostTypesProps {
  settings: any
  onSettingChange: (key: string, value: boolean | string) => void
}

export function PostTypes({ settings, onSettingChange }: PostTypesProps) {
  const [isWooCommerceActive, setIsWooCommerceActive] = useState(false)
  const [isLoadingWooCommerce, setIsLoadingWooCommerce] = useState(true)

  // Check if WooCommerce is active
  useEffect(() => {
    const checkWooCommerce = async () => {
      setIsWooCommerceActive(await getWooCommerceStatus())
      setIsLoadingWooCommerce(false)
    }

    checkWooCommerce()
  }, [])

  // Auto-enforce Pages to always be true
  useEffect(() => {
    if (settings.includePages !== true) {
      onSettingChange("includePages", true);
    }
  }, [settings.includePages, onSettingChange]);

  const handlePagesChange = (checked: boolean) => {
    // Always force Pages to be true, ignore the actual toggle
    if (!checked) {
      // If user tries to disable, force it back to true
      setTimeout(() => onSettingChange("includePages", true), 10);
    }
  };

  return (
    <div className="space-y-4">
      <div className="flex items-center space-x-3">
        <div className="p-2 bg-blue-50 rounded-lg">
          <FileType className="h-5 w-5 text-blue-600" />
        </div>
        <div>
          <h2 className="text-base text-gray-900 font-semibold">{__('Post Types', 'digispot-ai')}</h2>
          <p className="text-gray-600 text-sm">{__('Configure which post types to include in sitemap', 'digispot-ai')}</p>
        </div>
      </div>

      <div className="space-y-3">
        <div className="space-y-2">
          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <File className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-posts"
                  label={__('Posts', 'digispot-ai')}
                  description={__('Include blog posts and custom post types in the sitemap', 'digispot-ai')}
                  checked={settings.includePosts}
                  onChange={(checked) => onSettingChange("includePosts", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <FileText className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-pages"
                  label={__('Pages', 'digispot-ai')}
                  description={__('Static pages are always included in the sitemap (required for SEO)', 'digispot-ai')}
                  checked={true}
                  onChange={handlePagesChange}
                />
              </div>
            </div>
          </div>

          {/* <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <ImageIcon className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-attachments"
                  label="Attachments"
                  description="Include media attachments and file uploads in the sitemap"
                  defaultChecked={settings.includeAttachments}
                  onChange={(checked) => onSettingChange("includeAttachments", checked)}
                />
              </div>
            </div>
          </div> */}

          {/* Conditional Products Toggle - Only show if WooCommerce is active */}
          {isWooCommerceActive && (
            <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
              <div className="flex items-center space-x-2">
                <div className="p-1.5 bg-blue-100 rounded-md">
                  <ShoppingCart className="h-4 w-4 text-blue-600" />
                </div>
                <div className="flex-1">
                  <ToggleSwitch
                    id="include-products"
                    label={__('Products', 'digispot-ai')}
                    description={__('Include WooCommerce products and e-commerce items in the sitemap', 'digispot-ai')}
                    checked={settings.includeProducts !== undefined ? settings.includeProducts : true}
                    onChange={(checked) => onSettingChange("includeProducts", checked)}
                  />
                </div>
              </div>
            </div>
          )}

          {/* Show loading state */}
          {isLoadingWooCommerce && (
            <div className="bg-gray-50 rounded-lg shadow-sm border border-gray-100 px-3 py-2">
              <div className="flex items-center space-x-2">
                <div className="p-1.5 bg-gray-100 rounded-md">
                  <ShoppingCart className="h-4 w-4 text-gray-400" />
                </div>
                <div className="flex-1">
                  <div className="text-sm text-gray-500">{__('Checking for WooCommerce...', 'digispot-ai')}</div>
                </div>
              </div>
            </div>
          )}

          {/* WooCommerce not found message */}
          {!isLoadingWooCommerce && !isWooCommerceActive && (
            <div className="bg-gray-50 rounded-lg shadow-sm border border-gray-100 px-3 py-2">
              <div className="flex items-center space-x-2">
                <div className="p-1.5 bg-gray-100 rounded-md">
                  <ShoppingCart className="h-4 w-4 text-gray-400" />
                </div>
                <div className="flex-1">
                  <div className="text-sm text-gray-500">
                    <strong>{__('Products sitemap unavailable', 'digispot-ai')}</strong><br />
                    {__('WooCommerce plugin not detected. Install and activate WooCommerce to enable product sitemaps.', 'digispot-ai')}
                  </div>
                </div>
              </div>
            </div>
          )}

          {/* Local Sitemap Toggle */}
          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <MapPin className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-local-sitemap"
                  label={__('Local Sitemap', 'digispot-ai')}
                  description={__('Generate local business locations sitemap and KML for Google Maps integration', 'digispot-ai')}
                  checked={settings.includeLocalSitemap !== undefined ? settings.includeLocalSitemap : true}
                  onChange={(checked) => onSettingChange("includeLocalSitemap", checked)}
                />
              </div>
            </div>
          </div>

          {/* Google News sitemap */}
          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Newspaper className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-news-sitemap"
                  label={__('Google News', 'digispot-ai')}
                  description={__('A news sitemap of posts published in the last two days, for sites that appear in Google News.', 'digispot-ai')}
                  checked={!!settings.includeNewsSitemap}
                  onChange={(checked) => onSettingChange('includeNewsSitemap', checked)}
                />
              </div>
            </div>
            {settings.includeNewsSitemap && (
              <label className="mt-2 block text-xs text-gray-600">
                {__('Publication name (as registered with Google News)', 'digispot-ai')}
                <input
                  type="text"
                  className="mt-1 block w-full rounded-md border border-gray-300 px-2 py-1 text-sm"
                  value={settings.newsPublicationName || ''}
                  placeholder={__('Your site title', 'digispot-ai')}
                  onChange={(e) => onSettingChange('newsPublicationName', e.target.value)}
                />
              </label>
            )}
          </div>

          {/* Video sitemap */}
          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Video className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-video-sitemap"
                  label={__('Video content', 'digispot-ai')}
                  description={__('A video sitemap of posts and pages with a YouTube, Vimeo or other video, so they can show in video results.', 'digispot-ai')}
                  checked={!!settings.includeVideoSitemap}
                  onChange={(checked) => onSettingChange('includeVideoSitemap', checked)}
                />
              </div>
            </div>
          </div>

          {/* <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <FileType className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-custom-post-types"
                  label="Custom Post Types"
                  description="Include all registered custom post types in the sitemap"
                  defaultChecked={settings.includeCustomPostTypes}
                  onChange={(checked) => onSettingChange("includeCustomPostTypes", checked)}
                />
              </div>
            </div>
          </div> */}
        </div>
      </div>
    </div>
  )
}
