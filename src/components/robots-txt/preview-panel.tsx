"use client"

import { useState } from "react"
import { Card, CardContent, CardHeader, CardTitle } from "../ui/card"
import { Button } from "../ui/button"
import { Badge } from "../ui/badge"
import { Copy, Download, Check, Eye, FileText } from "lucide-react"
import type { Crawler } from "./types/RobotsTypes"

interface PreviewPanelProps {
  crawlers: Crawler[]
  robotsContent: string
}

export function PreviewPanel({ crawlers, robotsContent }: PreviewPanelProps) {
  const [copied, setCopied] = useState(false)

  const handleCopy = async () => {
    try {
      await navigator.clipboard.writeText(robotsContent)
      setCopied(true)
      setTimeout(() => setCopied(false), 2000)
    } catch (err) {
      console.error("Failed to copy text: ", err)
    }
  }

  const handleDownload = () => {
    const blob = new Blob([robotsContent], { type: "text/plain" })
    const url = URL.createObjectURL(blob)
    const a = document.createElement("a")
    a.href = url
    a.download = "robots.txt"
    document.body.appendChild(a)
    a.click()
    document.body.removeChild(a)
    URL.revokeObjectURL(url)
  }

  const enabledCrawlers = crawlers.filter((c) => c.enabled)
  const disabledCrawlers = crawlers.filter((c) => !c.enabled)
  const searchCrawlers = crawlers.filter((c) => c.category === "search" && c.enabled)
  const aiCrawlers = crawlers.filter((c) => c.category === "ai" && !c.enabled)

  const getHealthScore = () => {
    const searchScore = (searchCrawlers.length / 5) * 40
    const aiScore = (aiCrawlers.length / 4) * 30
    const socialScore = (crawlers.filter((c) => c.category === "social" && c.enabled).length / 4) * 20
    const seoScore = (crawlers.filter((c) => c.category === "seo" && c.enabled).length / 2) * 10
    return Math.round(searchScore + aiScore + socialScore + seoScore)
  }

  const healthScore = getHealthScore()

  return (
    <div className="space-y-3 sticky top-4">
      {/* Health Score */}
      <Card className="border border-slate-200/60 shadow-sm bg-white/90 backdrop-blur-sm">
        <CardHeader className="pb-2 px-3 pt-3">
          <CardTitle className="text-xs font-medium text-slate-900 flex items-center justify-between">
            <div className="flex items-center gap-1.5">
              <Eye className="w-3 h-3 text-indigo-600" />
              SEO Health
            </div>
            <Badge
              className={`text-xs px-1.5 py-0.5 ${
                healthScore >= 80
                  ? "bg-gradient-to-r from-green-50 to-emerald-50 text-green-700 border-green-200/60"
                  : healthScore >= 60
                    ? "bg-gradient-to-r from-yellow-50 to-amber-50 text-yellow-700 border-yellow-200/60"
                    : "bg-gradient-to-r from-red-50 to-pink-50 text-red-700 border-red-200/60"
              }`}
            >
              {healthScore}%
            </Badge>
          </CardTitle>
        </CardHeader>
        <CardContent className="pt-0 px-3 pb-3">
          <div className="grid grid-cols-2 gap-1.5 text-xs">
            <div className="text-center p-1.5 bg-slate-50/80 rounded border border-slate-200/60">
              <div className="font-semibold text-slate-900">{searchCrawlers.length}/5</div>
              <div className="text-slate-600 text-xs">Search</div>
            </div>
            <div className="text-center p-1.5 bg-slate-50/80 rounded border border-slate-200/60">
              <div className="font-semibold text-slate-900">{aiCrawlers.length}/5</div>
              <div className="text-slate-600 text-xs">AI Crawlers</div>
            </div>
          </div>
        </CardContent>
      </Card>

      {/* Status Overview */}
      <Card className="border border-slate-200/60 shadow-sm bg-white/90 backdrop-blur-sm">
        <CardHeader className="pb-2 px-3 pt-3">
          <CardTitle className="text-xs font-medium text-slate-900 flex items-center gap-1.5">
            <div className="w-2 h-2 bg-gradient-to-r from-blue-500 to-purple-500 rounded-full" />
            Status Overview
          </CardTitle>
        </CardHeader>
        <CardContent className="pt-0 px-3 pb-3 space-y-1.5">
          <div className="flex items-center justify-between text-xs">
            <span className="text-slate-600">Enabled</span>
            <Badge className="bg-gradient-to-r from-green-50 to-emerald-50 text-green-700 border-green-200/60 h-4 px-1.5 text-xs">
              {enabledCrawlers.length}
            </Badge>
          </div>
          <div className="flex items-center justify-between text-xs">
            <span className="text-slate-600">Blocked</span>
            <Badge className="bg-gradient-to-r from-red-50 to-pink-50 text-red-700 border-red-200/60 h-4 px-1.5 text-xs">
              {disabledCrawlers.length}
            </Badge>
          </div>
          <div className="flex items-center justify-between text-xs pt-1 border-t border-slate-200/60">
            <span className="text-slate-700 font-medium">Total</span>
            <Badge variant="outline" className="h-4 px-1.5 text-xs bg-white/80 border-slate-300/60">
              {crawlers.length}
            </Badge>
          </div>
        </CardContent>
      </Card>

      {/* Live Preview */}
      <Card className="border border-slate-200/60 shadow-sm bg-white/90 backdrop-blur-sm">
        <CardHeader className="pb-2 px-3 pt-3">
          <div className="flex items-center justify-between">
            <CardTitle className="text-xs font-medium text-slate-900 flex items-center gap-1.5">
              <FileText className="w-3 h-3 text-indigo-600" />
              robots.txt Preview
            </CardTitle>
            <div className="flex gap-1">
              <Button
                variant="outline"
                size="sm"
                onClick={handleCopy}
                className="h-5 px-1.5 text-xs bg-white/80 border-slate-300/60 hover:bg-slate-50"
              >
                {copied ? <Check className="w-2.5 h-2.5" /> : <Copy className="w-2.5 h-2.5" />}
              </Button>
              <Button
                variant="outline"
                size="sm"
                onClick={handleDownload}
                className="h-5 px-1.5 text-xs bg-white/80 border-slate-300/60 hover:bg-slate-50"
              >
                <Download className="w-2.5 h-2.5" />
              </Button>
            </div>
          </div>
        </CardHeader>
        <CardContent className="pt-0 px-3 pb-3">
          <div className="bg-slate-50/80 border border-slate-200/60 rounded-md p-2.5 h-64 overflow-auto">
            <pre className="text-xs font-mono text-slate-800 leading-relaxed whitespace-pre-wrap">
              {robotsContent || "# Configure crawlers to generate robots.txt"}
            </pre>
          </div>
        </CardContent>
      </Card>
    </div>
  )
}