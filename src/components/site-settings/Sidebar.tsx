"use client"

import { cn } from "../../lib/utils"
import type { SidebarItem } from "./types"

interface SidebarProps {
  items: SidebarItem[]
  activeSection: string
  onSectionChange: (section: string) => void
}

export function Sidebar({ items, activeSection, onSectionChange }: SidebarProps) {
  return (
    <div className="w-80 bg-white/90 backdrop-blur-sm border-r border-gray-200/50 shadow-xl">
      <div className="p-6 border-b border-gray-200/50">
        <div className="flex items-center gap-3">
          <div className="p-2 bg-gradient-to-br from-blue-500 to-indigo-600 rounded-lg shadow-lg">
            <svg className="h-6 w-6 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                strokeWidth={2}
                d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"
              />
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
            </svg>
          </div>
          <div>
            <h1 className="text-xl font-bold bg-gradient-to-r from-gray-900 to-gray-600 bg-clip-text text-transparent">
              SEO Settings
            </h1>
            <p className="text-sm text-gray-500">Configure your site</p>
          </div>
        </div>
      </div>

      <nav className="p-4 space-y-2">
        {items.map((item) => {
          const Icon = item.icon
          const isActive = activeSection === item.id

          return (
            <button
              key={item.id}
              onClick={() => onSectionChange(item.id)}
              className={cn(
                "w-full flex items-center gap-3 px-4 py-3 rounded-xl text-left transition-all duration-200 group",
                isActive
                  ? "bg-gradient-to-r from-blue-500/10 to-indigo-500/10 text-blue-700 shadow-sm border border-blue-200/50"
                  : "text-gray-600 hover:bg-gray-50 hover:text-gray-900",
              )}
            >
              <div
                className={cn(
                  "p-2 rounded-lg transition-all duration-200",
                  isActive
                    ? "bg-gradient-to-br from-blue-500 to-indigo-600 text-white shadow-md"
                    : "bg-gray-100 text-gray-500 group-hover:bg-gray-200",
                )}
              >
                <Icon className="h-4 w-4" />
              </div>
              <div className="flex-1">
                <span className="font-medium">{item.label}</span>
                {item.badge && (
                  <span className="ml-2 px-2 py-1 text-xs bg-amber-100 text-amber-700 rounded-full">{item.badge}</span>
                )}
              </div>
              {isActive && <div className="w-1 h-6 bg-gradient-to-b from-blue-500 to-indigo-600 rounded-full" />}
            </button>
          )
        })}
      </nav>

      <div className="absolute bottom-6 left-6 right-6">
        <div className="bg-gradient-to-r from-emerald-50 to-teal-50 border border-emerald-200/50 rounded-xl p-4">
          <div className="flex items-center gap-3">
            <div className="p-2 bg-gradient-to-br from-emerald-500 to-teal-600 rounded-lg">
              <svg className="h-4 w-4 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path
                  strokeLinecap="round"
                  strokeLinejoin="round"
                  strokeWidth={2}
                  d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
                />
              </svg>
            </div>
            <div>
              <p className="text-sm font-medium text-emerald-800">Need Help?</p>
              <p className="text-xs text-emerald-600">Check our documentation</p>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}
