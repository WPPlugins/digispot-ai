import type { Crawler, SitemapEntry, PathRule } from "../types/RobotsTypes"

/**
 * "Crawl-delay: N" for a crawler given its own delay above 1 second, else ''
 * (same rule as the server: no blanket delay, which only slows Bing).
 */
function delayLine(crawler: Crawler): string {
  return crawler.crawlDelay && crawler.crawlDelay > 1 ? `Crawl-delay: ${crawler.crawlDelay}\n` : ''
}

export function generateRobotsTxt(
  crawlers: Crawler[] = [],
  sitemaps: SitemapEntry[] = [],
  _pathRules: PathRule[] = [],
  _globalCrawlDelay: number[] = [1],
  mode: 'permissive' | 'restrictive' = 'permissive',
): string {
  let robotsContent = ""

  const standardDisallowPaths = [
    '/admin/',
    '/wp-admin/',
    '/wp-login.php',
    '/wp-register.php',
    '/wp-config.php',
    '/readme.html',
    '/license.txt',
    '/xmlrpc.php',
    '/cgi-bin/',
    '/tmp/',
    '/private/',
    '/api/'
  ]

  if (mode === 'restrictive') {
    // RESTRICTIVE MODE: Only allow explicitly enabled crawlers
    const enabledCrawlers = crawlers.filter((c) => c.enabled)

    if (enabledCrawlers.length > 0) {
      enabledCrawlers.forEach((crawler) => {
        robotsContent += `User-agent: ${crawler.userAgent}\n`
        robotsContent += 'Allow: /\n'
        standardDisallowPaths.forEach((path) => {
          robotsContent += `Disallow: ${path}\n`
        })
        robotsContent += 'Allow: /wp-admin/admin-ajax.php\n'
        robotsContent += `${delayLine(crawler)}\n`
      })
    }

    // Add catch-all rule to block all other crawlers
    robotsContent += "User-agent: *\n"
    robotsContent += "Disallow: /\n\n"
  } else {
    // PERMISSIVE MODE (Default): Allow all crawlers by default, block only disabled ones
    const disabledCrawlers = crawlers.filter((c) => !c.enabled)
    const enabledCrawlers = crawlers.filter((c) => c.enabled)

    // First, explicitly block any disabled crawlers
    if (disabledCrawlers.length > 0) {
      disabledCrawlers.forEach((crawler) => {
        robotsContent += `User-agent: ${crawler.userAgent}\n`
        robotsContent += "Disallow: /\n\n"
      })
    }

    // Now add specific rules for enabled crawlers with custom settings
    const enabledWithCustom = enabledCrawlers.filter((c) => delayLine(c) !== '')

    if (enabledWithCustom.length > 0) {
      enabledWithCustom.forEach((crawler) => {
        robotsContent += `User-agent: ${crawler.userAgent}\n`
        robotsContent += 'Allow: /\n'
        standardDisallowPaths.forEach((path) => {
          robotsContent += `Disallow: ${path}\n`
        })
        robotsContent += 'Allow: /wp-admin/admin-ajax.php\n'
        robotsContent += `${delayLine(crawler)}\n`
      })
    }

    // Add catch-all rule allowing all other crawlers with standard protections
    robotsContent += "User-agent: *\n"
    robotsContent += "Allow: /\n"
    standardDisallowPaths.forEach((path) => {
      robotsContent += `Disallow: ${path}\n`
    })
    robotsContent += 'Allow: /wp-admin/admin-ajax.php\n\n'
  }

  // Add sitemaps
  const enabledSitemaps = sitemaps.filter((sitemap) => sitemap.enabled && sitemap.url.trim())
  if (enabledSitemaps.length > 0) {
    enabledSitemaps.forEach((sitemap) => {
      robotsContent += `Sitemap: ${sitemap.url}\n`
    })
  }

  return robotsContent.trim()
}

export async function copyToClipboard(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text)
    return true
  } catch (err) {
    console.error("Failed to copy text: ", err)
    return false
  }
}

export function downloadRobotsTxt(content: string): void {
  const blob = new Blob([content], { type: "text/plain" })
  const url = URL.createObjectURL(blob)
  const a = document.createElement("a")
  a.href = url
  a.download = "robots.txt"
  document.body.appendChild(a)
  a.click()
  document.body.removeChild(a)
  URL.revokeObjectURL(url)
}
