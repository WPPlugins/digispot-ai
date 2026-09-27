import type React from "react"
import { ExternalLink, Hash, Calendar, Activity, Check, X, Clock, AlertCircle } from "lucide-react"
import { Badge } from "../ui/badge"

interface InfoCardsProps {
  title: string
  url: string
  slug: string
  lastModified: string
  crawlStatus: {
    lastCrawl: string
    status: "Success" | "Failed" | "Pending"
  }
}

export const InfoCards: React.FC<InfoCardsProps> = ({ title, url, slug, lastModified, crawlStatus }) => {
  const getStatusConfig = (status: string) => {
    switch (status) {
      case "Success":
        return {
          icon: Check,
          variant: "success" as const,
          color: "text-emerald-600",
          bg: "bg-emerald-50",
          border: "border-emerald-100",
        }
      case "Failed":
        return {
          icon: X,
          variant: "error" as const,
          color: "text-red-600",
          bg: "bg-red-50",
          border: "border-red-100",
        }
      case "Pending":
        return {
          icon: Clock,
          variant: "warning" as const,
          color: "text-amber-600",
          bg: "bg-amber-50",
          border: "border-amber-100",
        }
      default:
        return {
          icon: Activity,
          variant: "default" as const,
          color: "text-gray-600",
          bg: "bg-gray-50",
          border: "border-gray-100",
        }
    }
  }

  const statusConfig = getStatusConfig(crawlStatus.status)
  const StatusIcon = statusConfig.icon

  return (
    <div className="flex-1">
      <div className="grid grid-cols-2 gap-4 h-full">
        {/* Page Title */}
        <div className="bg-white rounded-xl border border-gray-100 shadow-sm p-4 group">
          <div className="flex items-start space-x-4">
            <div className="p-3 bg-blue-50 rounded-xl border border-blue-100 group-hover:bg-blue-100 transition-colors duration-300">
              <ExternalLink className="h-5 w-5 text-blue-600" />
            </div>
            <div className="flex-1 min-w-0">
              <p className="text-xs text-gray-500 mb-2 font-medium tracking-wide uppercase">Page Title</p>
              <p className="text-sm font-semibold text-gray-900 mb-3 line-clamp-2 leading-relaxed">{title}</p>
              <a
                href={url}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center text-xs text-blue-600 hover:text-blue-700 font-medium transition-colors"
              >
                View Live Page
                <ExternalLink className="h-3 w-3 ml-1" />
              </a>
            </div>
          </div>
        </div>

        {/* URL Slug */}
        <div className="bg-white rounded-xl border border-gray-100 shadow-sm p-4 group">
          <div className="flex items-start space-x-4">
            <div className="p-3 bg-purple-50 rounded-xl border border-purple-100 group-hover:bg-purple-100 transition-colors duration-300">
              <Hash className="h-5 w-5 text-purple-600" />
            </div>
            <div className="flex-1 min-w-0">
              <p className="text-xs text-gray-500 mb-2 font-medium tracking-wide uppercase">URL Slug</p>
              <div className="bg-gray-50 rounded-lg px-3 py-2 border border-gray-100">
                <p className="text-sm font-mono text-gray-700 break-all">{slug}</p>
              </div>
            </div>
          </div>
        </div>

        {/* Last Modified */}
        <div className="bg-white rounded-xl border border-gray-100 shadow-sm p-4 group">
          <div className="flex items-start space-x-4">
            <div className="p-3 bg-indigo-50 rounded-xl border border-indigo-100 group-hover:bg-indigo-100 transition-colors duration-300">
              <Calendar className="h-5 w-5 text-indigo-600" />
            </div>
            <div className="flex-1 min-w-0">
              <p className="text-xs text-gray-500 mb-2 font-medium tracking-wide uppercase">Last Modified</p>
              <p className="text-sm font-semibold text-gray-900">{lastModified}</p>
              <p className="text-xs text-gray-500 mt-1">Recently updated</p>
            </div>
          </div>
        </div>

        {/* Crawl Status */}
        <div className="bg-white rounded-xl border border-gray-100 shadow-sm p-4 group">
          <div className="flex items-start space-x-4">
            <div
              className="p-3 rounded-xl bg-violet-50 border border-violet-100 group-hover:scale-105 transition-transform duration-300"
            >
              <Activity className="h-5 w-5 text-violet-600" />
            </div>
            <div className="flex-1 min-w-0">
              <p className="text-xs text-gray-500 mb-2 font-medium tracking-wide uppercase">Crawl Status</p>
              <div className="flex items-center space-x-2 mb-2">
                <Badge variant={statusConfig.variant} size="sm">
                  <StatusIcon className={`h-3 w-3 mr-1 ${statusConfig.color}`} />
                  {crawlStatus.status}
                </Badge>
              </div>
              <p className="text-xs text-gray-500">{crawlStatus.lastCrawl}</p>
            </div>
          </div>
        </div>
        {/* Info Disclaimer */}
        <div className="col-span-2">
          <div className="flex items-start bg-yellow-50 border border-yellow-200 text-yellow-800 text-xs rounded-xl p-4 space-x-3">
            <AlertCircle className="w-4 h-4 mt-0.5 flex-shrink-0" />
            <p className="font-medium leading-relaxed">
              This page only displays the score and information from WordPress API and Digispot API.
              To see the updated score and information after fixing any issues, please re-audit the page in Digispot UI.
            </p>
          </div>
        </div>
      </div>
    </div>
  )
}
