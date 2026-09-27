"use client"

import { ToggleSwitch } from "../ui/toggle-switch"
import { FileType, FileText, File, ShoppingCart } from "lucide-react"
import { useEffect, useState } from "react"
import { getAPIBase, getDefaultHeaders } from "../../api/apiConfig"

interface TaxonomyProps {
  settings: any
  onSettingChange: (key: string, value: boolean) => void
}

export function Taxonomy({ settings, onSettingChange }: TaxonomyProps) {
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

  return (
    <div className="bg-white rounded-2xl shadow-lg border border-gray-100 relative">
      <div className="px-6 py-4 bg-gradient-to-r from-blue-500 to-blue-600 text-white">
        <div className="flex items-center space-x-3">
          <div className="p-2 bg-white/20 rounded-xl backdrop-blur-sm">
            <FileType className="h-5 w-5 text-white" />
          </div>
          <div>
            <h2 className="text-lg text-white font-bold">Taxonomy</h2>
            <p className="text-blue-100 text-sm mt-0.5">Configure which taxonomy categories to include in sitemap</p>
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
                  id="include-categories"
                  label="Categories"
                  description="Include categories and their associated posts/pages in the sitemap"
                  checked={settings.includeCategories}
                  onChange={(checked) => onSettingChange("includeCategories", checked)}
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
                  id="include-tags"
                  label="Tags"
                  description="Include tags and their associated posts/pages in the sitemap"
                  checked={settings.includeTags}
                  onChange={(checked) => onSettingChange("includeTags", checked)}
                />
              </div>
            </div>
          </div>

          {/* Conditional Products Toggle - Only show if WooCommerce is active */}
          {isWooCommerceActive && (
            <>
              <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
                <div className="flex items-center space-x-2">
                  <div className="p-1.5 bg-blue-100 rounded-md">
                    <ShoppingCart className="h-4 w-4 text-blue-600" />
                  </div>
                  <div className="flex-1">
                    <ToggleSwitch
                      id="include-product-categories"
                      label="Product Categories"
                      description="Include WooCommerce product categories and their associated products in the sitemap"
                      checked={settings.includeProductCategories !== undefined ? settings.includeProductCategories : true}
                      onChange={(checked) => onSettingChange("includeProductCategories", checked)}
                    />
                  </div>
                </div>
              </div>
              <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
                <div className="flex items-center space-x-2">
                  <div className="p-1.5 bg-blue-100 rounded-md">
                    <ShoppingCart className="h-4 w-4 text-blue-600" />
                  </div>
                  <div className="flex-1">
                    <ToggleSwitch
                      id="include-product-tags"
                      label="Product Tags"
                      description="Include WooCommerce product tags and their associated products in the sitemap"
                      checked={settings.includeProductTags !== undefined ? settings.includeProductTags : true}
                      onChange={(checked) => onSettingChange("includeProductTags", checked)}
                    />
                  </div>
                </div>
              </div>
            </>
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
        </div>
      </div>
    </div>
  )
}
