export interface Crawler {
  id: string
  name: string
  userAgent: string
  description: string
  icon: string
  enabled: boolean
  allowAll: boolean
  crawlDelay?: number
  category: "search" | "social" | "ai" | "seo" | "archive" | "custom"
  priority: number
}

export interface SitemapEntry {
  id: string
  url: string
  enabled: boolean
}

export interface PathRule {
  id: string
  path: string
  type: "allow" | "disallow"
  enabled: boolean
}

export interface AppState {
  mode: 'permissive' | 'restrictive'
  crawlers: Crawler[]
  sitemaps: SitemapEntry[]
  pathRules: PathRule[]
  globalCrawlDelay: number[]
  compactMode: boolean
}

export interface PhysicalFileDetection {
  exists: boolean
  path?: string
  content?: string
  lastModified?: string
  size?: number
}
