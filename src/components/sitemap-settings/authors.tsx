"use client"

import { ToggleSwitch } from "../ui/toggle-switch"
import { Users, User, UserCheck, UserX, Award } from "lucide-react"

interface AuthorsProps {
  settings: any
  onSettingChange: (key: string, value: boolean) => void
}

export function Authors({ settings, onSettingChange }: AuthorsProps) {
  return (
    <div className="bg-white rounded-2xl shadow-lg border border-gray-100 relative">
      <div className="px-6 py-4 bg-gradient-to-r from-blue-500 to-blue-600 text-white">
        <div className="flex items-center space-x-3">
          <div className="p-2 bg-white/20 rounded-xl backdrop-blur-sm">
            <Users className="h-5 w-5 text-white" />
          </div>
          <div>
            <h2 className="text-lg text-white font-bold">Authors</h2>
            <p className="text-blue-100 text-sm mt-0.5">Configure author-related sitemap settings</p>
          </div>
        </div>
      </div>

      <div className="p-4">
        <div className="space-y-2">
          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <User className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-author-pages"
                  label="Include Author Pages"
                  description="Add author archive pages to the sitemap for better author visibility"
                  defaultChecked={settings.includeAuthorPages}
                  onChange={(checked) => onSettingChange("includeAuthorPages", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <UserCheck className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="only-published-authors"
                  label="Only Published Authors"
                  description="Include only authors who have published content in the sitemap"
                  defaultChecked={settings.onlyPublishedAuthors}
                  onChange={(checked) => onSettingChange("onlyPublishedAuthors", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <UserX className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="exclude-admin-users"
                  label="Exclude Admin Users"
                  description="Exclude administrator and editor users from author sitemap"
                  defaultChecked={settings.excludeAdminUsers}
                  onChange={(checked) => onSettingChange("excludeAdminUsers", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 border-gray-100 px-3 py-2 hover:shadow-md transition-shadow duration-300">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Award className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="author-bio-pages"
                  label="Author Bio Pages"
                  description="Include dedicated author biography pages in the sitemap"
                  defaultChecked={settings.authorBioPages}
                  onChange={(checked) => onSettingChange("authorBioPages", checked)}
                />
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}
