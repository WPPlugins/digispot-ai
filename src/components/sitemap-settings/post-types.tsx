"use client"

import { ToggleSwitch } from "../ui/toggle-switch"
import { FileType, FileText, File, ImageIcon, ShoppingCart, MapPin } from "lucide-react"
import { useEffect, useState } from "react"
import { getAPIBase, getDefaultHeaders } from "../../api/apiConfig"

interface PostTypesProps {
  settings: any
  onSettingChange: (key: string, value: boolean) => void
}

export function PostTypes({ settings, onSettingChange }: PostTypesProps) {
  const [isWooCommerceActive, setIsWooCommerceActive] = useState(false)
  const [isLoadingWooCommerce, setIsLoadingWooCommerce] = useState(true)

  // Check if WooCommerce is active
  useEffect(() => {
    const checkWooCommerce = async () => {
      try {
        const response = await fetch(`${getAPIBase()}/woocommerce-status`, {
          headers: getDefaultHeaders(),
        })
        
        if (response.ok) {
          const data = await response.json()
          setIsWooCommerceActive(data.is_active || false)
        }
      } catch (error) {
        console.error('Error checking WooCommerce status:', error)
        setIsWooCommerceActive(false)
      } finally {
        setIsLoadingWooCommerce(false)
      }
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
    <div className="bg-white rounded-2xl shadow-lg border border-gray-100 relative">
      <div className="px-6 py-4 bg-gradient-to-r from-blue-500 to-blue-600 text-white">
        <div className="flex items-center space-x-3">
          <div className="p-2 bg-white/20 rounded-xl backdrop-blur-sm">
            <FileType className="h-5 w-5 text-white" />
          </div>
          <div>
            <h2 className="text-lg text-white font-bold">Post Types</h2>
            <p className="text-blue-100 text-sm mt-0.5">Configure which post types to include in sitemap</p>
          </div>
        </div>
      </div>

      <div className="p-4">
        <div className="space-y-2">
          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <File className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-posts"
                  label="Posts"
                  description="Include blog posts and custom post types in the sitemap"
                  checked={settings.includePosts}
                  onChange={(checked) => onSettingChange("includePosts", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <FileText className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-pages"
                  label="Pages"
                  description="Static pages are always included in the sitemap (required for SEO)"
                  checked={true}
                  onChange={handlePagesChange}
                />
              </div>
            </div>
          </div>

          {/* <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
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
            <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
              <div className="flex items-center space-x-2">
                <div className="p-1.5 bg-blue-100 rounded-md">
                  <ShoppingCart className="h-4 w-4 text-blue-600" />
                </div>
                <div className="flex-1">
                  <ToggleSwitch
                    id="include-products"
                    label="Products"
                    description="Include WooCommerce products and e-commerce items in the sitemap"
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
                  <div className="text-sm text-gray-500">Checking for WooCommerce...</div>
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
                    <strong>Products sitemap unavailable</strong><br />
                    WooCommerce plugin not detected. Install and activate WooCommerce to enable product sitemaps.
                  </div>
                </div>
              </div>
            </div>
          )}

          {/* Local Sitemap Toggle */}
          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <MapPin className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-local-sitemap"
                  label="Local Sitemap"
                  description="Generate local business locations sitemap and KML for Google Maps integration"
                  checked={settings.includeLocalSitemap !== undefined ? settings.includeLocalSitemap : true}
                  onChange={(checked) => onSettingChange("includeLocalSitemap", checked)}
                />
              </div>
            </div>
          </div>

          {/* <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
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
