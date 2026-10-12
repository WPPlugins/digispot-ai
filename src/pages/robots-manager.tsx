"use client"

import { useState, useEffect } from "react"
import { Bot, Save, RefreshCw } from "lucide-react"
import { AccordionCrawlerGrid } from "../components/robots-txt/accordion-crawler-grid"
import { PreviewPanel } from "../components/robots-txt/preview-panel"
import { PhysicalFileWarning } from "../components/robots-txt/physical-file-warning"
import { DEFAULT_CRAWLERS } from "../components/robots-txt/constants/crawlers"
import { generateRobotsTxt } from "../components/robots-txt/utils/robots-generator"
import { getRobotsConfig, saveRobotsConfig, getCurrentRobotsTxt, getRobotsInfo } from "../api/robotsAPI"
import type { AppState, Crawler } from "../components/robots-txt/types/RobotsTypes"
import { PageHeader } from "../components/ui/page-header"
import AppNotice, { type AppNoticeData } from "../components/ui/app-notice"
import { toUserApiMessage } from "../api/apiErrors"
import { __ } from '@wordpress/i18n';

export default function Component() {
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  // Saving while the stored rules failed to load would overwrite them with defaults.
  const [loadError, setLoadError] = useState<string | null>(null)
  const [notice, setNotice] = useState<AppNoticeData | null>(null)
  const [physicalFileExists, setPhysicalFileExists] = useState(false)
  const [currentRobotsTxt, setCurrentRobotsTxt] = useState("")
  const [state, setState] = useState<AppState>({
    mode: 'permissive',
    crawlers: DEFAULT_CRAWLERS,
    sitemaps: [
      { id: "1", url: window.location.origin + "/sitemap.xml", enabled: true },
    ],
    pathRules: [],
    globalCrawlDelay: [1],
    compactMode: false,
  })

  // Merge saved crawlers with default crawlers to ensure new ones appear
  const mergeWithDefaultCrawlers = (savedCrawlers: Crawler[]) => {
    const savedCrawlersMap = new Map(savedCrawlers.map(c => [c.id, c]))

    // Start with all default crawlers
    const mergedCrawlers = DEFAULT_CRAWLERS.map(defaultCrawler => {
      const savedCrawler = savedCrawlersMap.get(defaultCrawler.id)
      if (savedCrawler) {
        // Use saved settings but keep default structure
        return {
          ...defaultCrawler,
          ...savedCrawler,
          // Ensure we keep the latest userAgent and description from defaults
          userAgent: defaultCrawler.userAgent,
          description: defaultCrawler.description,
          name: defaultCrawler.name
        }
      }
      return defaultCrawler
    })

    // Add any custom crawlers that don't exist in defaults
    savedCrawlers.forEach(savedCrawler => {
      if (!DEFAULT_CRAWLERS.find(dc => dc.id === savedCrawler.id)) {
        mergedCrawlers.push(savedCrawler)
      }
    })

    return mergedCrawlers
  }

  // Load configuration on component mount
  useEffect(() => {
    loadConfiguration()
    loadCurrentRobotsTxt()
  }, [])

  const loadConfiguration = async () => {
    try {
      setLoading(true)
      setLoadError(null)
      const config = await getRobotsConfig()

      // Merge saved config with latest DEFAULT_CRAWLERS to ensure new crawlers appear
      const mergedConfig = {
        ...config,
        crawlers: mergeWithDefaultCrawlers(config.crawlers || [])
      }

      setState(mergedConfig)

      // Get current robots.txt content
      const currentContent = await getCurrentRobotsTxt()
      setCurrentRobotsTxt(currentContent)

      // Use backend API to properly detect physical files
      try {
        const robotsInfo = await getRobotsInfo()

        // Only show physical file warning if:
        // 1. Not localhost (backend already handles this)
        // 2. Backend detects physical file exists
        setPhysicalFileExists(robotsInfo.physical_file_exists && !robotsInfo.is_localhost)

      } catch (infoError) {
        console.error('Error getting robots info:', infoError)
        // Fallback: don't show warning if API fails
        setPhysicalFileExists(false)
      }

    } catch (error) {
      console.error('Error loading robots configuration:', error)
      setLoadError(toUserApiMessage(error))
    } finally {
      setLoading(false)
    }
  }

  const loadCurrentRobotsTxt = async () => {
    try {
      const content = await getCurrentRobotsTxt()
      setCurrentRobotsTxt(content)
    } catch (error) {
      console.error('Error loading current robots.txt:', error)
    }
  }

  const updateState = (updates: Partial<AppState>) => {
    setState((prev) => ({ ...prev, ...updates }))
  }

  const handleSave = async () => {
    try {
      setSaving(true)

      // Save the configuration
      await saveRobotsConfig(state)

      // Automatically refresh the preview to show updated content
      await loadCurrentRobotsTxt()

      setNotice({ variant: 'success', message: __('Robots.txt saved. The preview shows the live file.', 'digispot-ai') })
    } catch (error) {
      console.error('Error saving robots configuration:', error)
      setNotice({ variant: 'error', message: toUserApiMessage(error) })
    } finally {
      setSaving(false)
    }
  }

  // Use current robots.txt content instead of generated content for preview
  const robotsContent = currentRobotsTxt || generateRobotsTxt(state.crawlers, state.sitemaps, state.pathRules, state.globalCrawlDelay, state.mode)

  const toggleCrawler = (id: string) => {
    const updatedCrawlers = state.crawlers.map((c) => (c.id === id ? { ...c, enabled: !c.enabled } : c))
    updateState({ crawlers: updatedCrawlers })
  }


  const addCustomCrawler = (crawler: Omit<Crawler, "id">) => {
    const newCrawler: Crawler = {
      ...crawler,
      id: Date.now().toString(),
    }
    updateState({ crawlers: [...state.crawlers, newCrawler] })
  }



  return (
    <div className="space-y-4 w-full">
      {/* Header with Controls */}
      <PageHeader
        title="Robots.txt"
        description={__('Configure crawler access rules, crawl delays, and path permissions for search engines and AI bots.', 'digispot-ai')}
        icon={<Bot size={18} className="text-brand-600" />}
        actions={
          <button
            type="button"
            onClick={handleSave}
            disabled={saving || loading || !!loadError}
            className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-semibold transition-all duration-150 bg-brand-500 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs disabled:opacity-50 shadow-2xs cursor-pointer"
          >
            {saving ? (
              <>
                <RefreshCw size={13} className="mr-1 animate-spin" />
                {__('Saving...', 'digispot-ai')}
              </>
            ) : (
              <>
                <Save size={13} className="mr-1" />
                {__('Save Configuration', 'digispot-ai')}
              </>
            )}
          </button>
        }
      />

      {loadError && (
        <AppNotice
          variant="error"
          title={__('Your robots.txt rules could not be loaded', 'digispot-ai')}
          message={`${loadError} ${__('Saving is paused so your current rules are not replaced with the defaults.', 'digispot-ai')}`}
          action={{ label: __('Retry', 'digispot-ai'), onClick: () => loadConfiguration() }}
        />
      )}
      {notice && <AppNotice {...notice} onDismiss={() => setNotice(null)} />}

      {/* Physical File Warning */}
      {physicalFileExists && (
        <div className="mb-4">
          <PhysicalFileWarning
            fileData={{
              exists: true,
              path: "/robots.txt",
              content: currentRobotsTxt
            }}
            onRecheck={loadCurrentRobotsTxt}
            isRechecking={loading}
          />
        </div>
      )}

      {loading ? (
        <div className="flex items-center justify-center py-12">
          <RefreshCw className="h-8 w-8 animate-spin text-brand-600" />
          <span className="ml-2 text-lg">{__('Loading configuration...', 'digispot-ai')}</span>
        </div>
      ) : (
        <div className="grid lg:grid-cols-3 gap-4">
          {/* Main Content */}
          <div className="lg:col-span-2">
            <AccordionCrawlerGrid
              crawlers={state.crawlers}
              onCrawlerToggle={toggleCrawler}
              onAddCustomCrawler={addCustomCrawler}
            />
          </div>

          {/* Sidebar */}
          <div className="lg:col-span-1">
            <PreviewPanel
              crawlers={state.crawlers}
              robotsContent={robotsContent}
            />
          </div>
        </div>
      )}
    </div>
  )
}
