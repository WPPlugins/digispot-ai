"use client"

import { useState } from "react"
import { Card, CardContent, CardHeader } from "../ui/card"
import { Switch } from "../ui/switch"
import { Badge } from "../ui/badge"
import { Button } from "../ui/button"
import { Input } from "../ui/input"
import { Archive, BarChart3, Bot, ChevronDown, ChevronRight, Plus, Search, Share2, Wrench, Zap, type LucideIcon } from "lucide-react"
import { CRAWLER_CATEGORIES } from "./constants/crawlers"
import type { Crawler } from "./types/RobotsTypes"
import { __ } from '@wordpress/i18n';

/**
 * Crawler icons by kebab-case name (constants/crawlers.ts, plus "wrench" for
 * custom crawlers). A named map keeps the rest of the icon library out of the
 * admin app's download. Unknown names show the bot icon.
 */
const CRAWLER_ICONS: Record<string, LucideIcon> = {
  archive: Archive, "bar-chart-3": BarChart3, bot: Bot, search: Search, "share-2": Share2, wrench: Wrench,
}

function lucide(name: string = "bot"): LucideIcon {
  return CRAWLER_ICONS[name || "bot"] ?? Bot
}

interface AccordionCrawlerGridProps {
  crawlers: Crawler[]
  onCrawlerToggle: (crawlerId: string) => void
  onAddCustomCrawler: (crawler: Omit<Crawler, "id">) => void
}

export function AccordionCrawlerGrid({
  crawlers,
  onCrawlerToggle,
  onAddCustomCrawler,
}: AccordionCrawlerGridProps) {
  const [expandedCategory, setExpandedCategory] = useState<string>("search")
  const [customCrawlerName, setCustomCrawlerName] = useState("")
  const [customUserAgent, setCustomUserAgent] = useState("")

  const categorizedCrawlers = Object.entries(CRAWLER_CATEGORIES).map(([key, category]) => ({
    key,
    ...category,
    crawlers: crawlers.filter((crawler) => crawler.category === key),
  }))

  const toggleCategory = (categoryKey: string) => {
    setExpandedCategory(expandedCategory === categoryKey ? "" : categoryKey)
  }

  const getCategoryStats = (categoryCrawlers: Crawler[]) => {
    const enabled = categoryCrawlers.filter((c) => c.enabled).length
    const total = categoryCrawlers.length
    return { enabled, total }
  }

  const getPriorityBadgeColor = (priority: number) => {
    if (priority <= 5) return "bg-gradient-to-r from-red-50 to-pink-50 text-red-700 border-red-200/60"
    if (priority <= 10) return "bg-gradient-to-r from-blue-50 to-indigo-50 text-blue-700 border-blue-200/60"
    return "bg-gradient-to-r from-gray-50 to-gray-50 text-gray-700 border-gray-200/60"
  }

  const getPriorityLabel = (priority: number) => {
    if (priority <= 5) return "High"
    if (priority <= 10) return "Med"
    return "Low"
  }

  const getCategoryGradient = (color: string) => {
    switch (color) {
      case "blue":
        return "from-blue-500/8 via-indigo-500/4 to-purple-500/8"
      case "purple":
        return "from-purple-500/8 via-pink-500/4 to-rose-500/8"
      case "orange":
        return "from-orange-500/8 via-amber-500/4 to-yellow-500/8"
      case "green":
        return "from-green-500/8 via-emerald-500/4 to-teal-500/8"
      case "gray":
        return "from-gray-500/8 via-gray-500/4 to-zinc-500/8"
      case "indigo":
        return "from-indigo-500/8 via-violet-500/4 to-purple-500/8"
      default:
        return "from-gray-500/8 via-gray-500/4 to-zinc-500/8"
    }
  }

  const getCategoryBorder = (color: string) => {
    switch (color) {
      case "blue":
        return "border-l-2 border-l-blue-400/70"
      case "purple":
        return "border-l-2 border-l-purple-400/70"
      case "orange":
        return "border-l-2 border-l-orange-400/70"
      case "green":
        return "border-l-2 border-l-green-400/70"
      case "gray":
        return "border-l-2 border-l-gray-400/70"
      case "indigo":
        return "border-l-2 border-l-indigo-400/70"
      default:
        return "border-l-2 border-l-gray-400/70"
    }
  }

  // Handle adding custom crawler
  const handleAddCustomCrawler = () => {
    if (customCrawlerName.trim() && customUserAgent.trim()) {
      const newCrawler: Omit<Crawler, "id"> = {
        name: customCrawlerName.trim(),
        userAgent: customUserAgent.trim(),
        description: __('Custom crawler', 'digispot-ai'),
        icon: "wrench",
        enabled: true,
        allowAll: true,
        category: "custom",
        priority: 100,
      }
      onAddCustomCrawler(newCrawler)
      setCustomCrawlerName("")
      setCustomUserAgent("")
    }
  }

  return (
    <div className="space-y-3">
      {categorizedCrawlers.map((category) => {
        const stats = getCategoryStats(category.crawlers)
        const isExpanded = expandedCategory === category.key

        // Skip empty categories except custom
        if (category.crawlers.length === 0 && category.key !== "custom") return null

        return (
          <Card
            key={category.key}
            className={`group relative overflow-hidden bg-white/90 backdrop-blur-sm border border-gray-200/60 shadow-sm hover:shadow-md transition-all duration-300 ${getCategoryBorder(category.color)}`}
          >
            <div
              className={`absolute inset-0 bg-gradient-to-r ${getCategoryGradient(category.color)} opacity-0 group-hover:opacity-100 transition-opacity duration-300`}
            />

            <CardHeader
              className="relative cursor-pointer hover:bg-white/60 transition-all duration-200 py-3 px-4"
              onClick={() => toggleCategory(category.key)}
            >
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                  <div className="flex items-center gap-2.5">
                    {isExpanded ? (
                      <ChevronDown className="h-3.5 w-3.5 text-gray-500 transition-transform duration-200" />
                    ) : (
                      <ChevronRight className="h-3.5 w-3.5 text-gray-500 transition-transform duration-200" />
                    )}
                    <div className="flex-1">
                      <div className="flex items-center gap-3 mb-1">
                        <h3 className="text-sm font-semibold text-gray-800">{category.name}</h3>
                      </div>
                      <p className="text-xs text-gray-600 leading-tight">{category.description}</p>
                    </div>
                  </div>
                </div>
                <div className="flex items-center gap-2.5">
                  {category.crawlers.length > 0 && (
                    <Badge
                      variant="outline"
                      className="text-xs font-medium bg-white/80 border-gray-300/60 px-1.5 py-0.5"
                    >
                      {stats.enabled}/{stats.total}
                    </Badge>
                  )}
                  <div
                    className={`w-2 h-2 rounded-full bg-gradient-to-r ${getCategoryGradient(category.color)} border border-gray-200/60 shadow-sm`}
                  />
                </div>
              </div>
            </CardHeader>

            {isExpanded && (
              <CardContent className="relative pt-0 pb-4 px-4">
                <div className="space-y-2.5">
                  {category.crawlers.map((crawler) => {
                    const CrawlerIcon = lucide(crawler.icon)
                    return (
                      <div
                        key={crawler.id}
                        className="group/item relative p-3 border border-gray-200/60 rounded-lg hover:bg-white/80 hover:shadow-sm transition-all duration-200 bg-white/60 backdrop-blur-sm"
                      >
                        <div className="flex items-center justify-between">
                          <div className="flex items-center gap-2.5">
                            <div className="p-1.5 bg-gradient-to-br from-white to-gray-50 rounded-md shadow-sm border border-gray-200/60">
                              <CrawlerIcon className="w-4 h-4 text-gray-600" />
                            </div>
                            <div className="flex-1">
                              <div className="flex items-center gap-2 mb-1">
                                <h4 className="font-medium text-sm text-gray-800">{crawler.name}</h4>
                                <Badge
                                  variant="outline"
                                  className={`text-xs font-medium px-1.5 py-0.5 ${getPriorityBadgeColor(crawler.priority)}`}
                                >
                                  {getPriorityLabel(crawler.priority)}
                                </Badge>
                              </div>
                              <p className="text-xs text-gray-600 mb-1 leading-tight">{crawler.description}</p>
                              <p className="text-xs text-gray-500 font-mono bg-gray-50 px-1.5 py-0.5 rounded border border-gray-200/60">
                                {crawler.userAgent}
                              </p>
                            </div>
                          </div>
                          <div className="flex items-center gap-2.5">
                            <Switch
                              checked={crawler.enabled}
                              onCheckedChange={() => onCrawlerToggle(crawler.id)}
                              className="data-[state=checked]:bg-gradient-to-r data-[state=checked]:from-indigo-500 data-[state=checked]:to-purple-500 scale-90"
                            />
                            <span
                              className={`text-xs font-medium min-w-[50px] ${crawler.enabled ? "text-green-600" : "text-gray-500"}`}
                            >
                              {crawler.enabled ? __('On', 'digispot-ai') : __('Off', 'digispot-ai')}
                            </span>
                          </div>
                        </div>
                      </div>
                    )
                  })}

                  {/* Custom Crawler Addition */}
                  {category.key === "custom" && (
                    <div className="relative mt-4 p-3 border-2 border-dashed border-indigo-300/60 rounded-lg bg-gradient-to-br from-indigo-50/60 to-purple-50/40 backdrop-blur-sm">
                      <div className="absolute top-2 right-2">
                        <Zap className="h-3 w-3 text-indigo-400" />
                      </div>
                      <h4 className="font-medium text-sm text-gray-800 mb-3 flex items-center gap-1.5">
                        <Plus className="h-3.5 w-3.5 text-indigo-600" />
                        {__('Add Custom Crawler', 'digispot-ai')}
                      </h4>
                      <div className="space-y-2.5">
                        <div>
                          <label className="block text-xs font-medium text-gray-700 mb-1">{__('Name', 'digispot-ai')}</label>
                          <Input
                            placeholder={__('MyBot, CustomCrawler', 'digispot-ai')}
                            value={customCrawlerName}
                            onChange={(e) => setCustomCrawlerName(e.target.value)}
                            className="h-7 text-xs bg-white/80 border-gray-300/60 focus:border-indigo-400 focus:ring-indigo-400/20"
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-medium text-gray-700 mb-1">{__('User-Agent', 'digispot-ai')}</label>
                          <Input
                            placeholder={__('MyBot/1.0, CustomCrawler/2.1', 'digispot-ai')}
                            value={customUserAgent}
                            onChange={(e) => setCustomUserAgent(e.target.value)}
                            className="h-7 text-xs bg-white/80 border-gray-300/60 focus:border-indigo-400 focus:ring-indigo-400/20"
                          />
                        </div>
                        <Button
                          onClick={handleAddCustomCrawler}
                          disabled={!customCrawlerName.trim() || !customUserAgent.trim()}
                          className="w-full h-7 text-xs bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 text-white shadow-xs"
                        >
                          <Plus className="h-3 w-3 mr-1.5" />
                          {__('Add Crawler', 'digispot-ai')}
                        </Button>
                      </div>
                    </div>
                  )}
                </div>
              </CardContent>
            )}
          </Card>
        )
      })}
    </div>
  )
}