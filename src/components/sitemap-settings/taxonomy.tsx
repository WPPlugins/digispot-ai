"use client"

import { ToggleSwitch } from "../ui/toggle-switch"
import { FileType, FileText, File, ShoppingCart } from "lucide-react"
import { useEffect, useState } from "react"
import { getWooCommerceStatus } from "../../api/updateApi"
import { __ } from '@wordpress/i18n';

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

  return (
    <div className="space-y-4">
      <div className="flex items-center space-x-3">
        <div className="p-2 bg-blue-50 rounded-lg">
          <FileType className="h-5 w-5 text-blue-600" />
        </div>
        <div>
          <h2 className="text-base text-gray-900 font-semibold">{__('Taxonomy', 'digispot-ai')}</h2>
          <p className="text-gray-600 text-sm">{__('Configure which taxonomy categories to include in sitemap', 'digispot-ai')}</p>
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
                  id="include-categories"
                  label={__('Categories', 'digispot-ai')}
                  description={__('Include categories and their associated posts/pages in the sitemap', 'digispot-ai')}
                  checked={settings.includeCategories}
                  onChange={(checked) => onSettingChange("includeCategories", checked)}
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
                  id="include-tags"
                  label={__('Tags', 'digispot-ai')}
                  description={__('Include tags and their associated posts/pages in the sitemap', 'digispot-ai')}
                  checked={settings.includeTags}
                  onChange={(checked) => onSettingChange("includeTags", checked)}
                />
              </div>
            </div>
          </div>

          {/* Conditional Products Toggle - Only show if WooCommerce is active */}
          {isWooCommerceActive && (
            <>
              <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
                <div className="flex items-center space-x-2">
                  <div className="p-1.5 bg-blue-100 rounded-md">
                    <ShoppingCart className="h-4 w-4 text-blue-600" />
                  </div>
                  <div className="flex-1">
                    <ToggleSwitch
                      id="include-product-categories"
                      label={__('Product Categories', 'digispot-ai')}
                      description={__('Include WooCommerce product categories and their associated products in the sitemap', 'digispot-ai')}
                      checked={settings.includeProductCategories !== undefined ? settings.includeProductCategories : true}
                      onChange={(checked) => onSettingChange("includeProductCategories", checked)}
                    />
                  </div>
                </div>
              </div>
              <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
                <div className="flex items-center space-x-2">
                  <div className="p-1.5 bg-blue-100 rounded-md">
                    <ShoppingCart className="h-4 w-4 text-blue-600" />
                  </div>
                  <div className="flex-1">
                    <ToggleSwitch
                      id="include-product-tags"
                      label={__('Product Tags', 'digispot-ai')}
                      description={__('Include WooCommerce product tags and their associated products in the sitemap', 'digispot-ai')}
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
        </div>
      </div>
    </div>
  )
}
