// HTML Sitemap - This file is not used anywhere in the project

import { ToggleSwitch } from "../ui/toggle-switch"
import { Globe, Layout, Eye, Link, Palette } from "lucide-react"

interface HtmlSitemapProps {
  settings: any
  onSettingChange: (key: string, value: boolean) => void
}

export function HtmlSitemap({ settings, onSettingChange }: HtmlSitemapProps) {
  return (
    <div className="bg-white rounded-2xl shadow-lg border border-gray-100 relative">
      <div className="px-6 py-4 bg-gradient-to-r from-blue-500 to-blue-600 text-white">
        <div className="flex items-center space-x-3">
          <div className="p-2 bg-white/20 rounded-xl backdrop-blur-sm">
            <Globe className="h-5 w-5 text-white" />
          </div>
          <div>
            <h2 className="text-lg text-white font-bold">HTML Sitemap</h2>
            <p className="text-blue-100 text-sm mt-0.5">Configure HTML sitemap display and functionality</p>
          </div>
        </div>
      </div>

      <div className="p-4">
        <div className="space-y-2">
          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Layout className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="enable-html-sitemap"
                  label="Enable HTML Sitemap"
                  description="Generate a user-friendly HTML sitemap page for website visitors"
                  defaultChecked={settings.enableHtmlSitemap}
                  onChange={(checked) => onSettingChange("enableHtmlSitemap", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Eye className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="show-page-excerpts"
                  label="Show Page Excerpts"
                  description="Display page excerpts or descriptions in the HTML sitemap"
                  defaultChecked={settings.showPageExcerpts}
                  onChange={(checked) => onSettingChange("showPageExcerpts", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Link className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="group-by-categories"
                  label="Group by Categories"
                  description="Organize content by categories in the HTML sitemap for better navigation"
                  defaultChecked={settings.groupByCategories}
                  onChange={(checked) => onSettingChange("groupByCategories", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Palette className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="custom-styling"
                  label="Custom Styling"
                  description="Apply custom CSS styling to match your website's design theme"
                  defaultChecked={settings.customStyling}
                  onChange={(checked) => onSettingChange("customStyling", checked)}
                />
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}
