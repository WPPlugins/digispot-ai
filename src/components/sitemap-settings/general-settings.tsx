"use client"

import type React from "react"

import { ToggleSwitch } from "../ui/toggle-switch"
import { Settings, ImagePlus, Image, Archive } from "lucide-react"
import { Input } from "../ui/input"
import { SearchSelect } from "../ui/search-select"
import { useState, useEffect } from "react"
import { getWpApiBase } from "../../api/apiConfig"
import { __, _x, sprintf } from '@wordpress/i18n';

interface GeneralSettingsProps {
  settings: any
  onSettingChange: (key: string, value: any) => void
}

export function GeneralSettings({ settings, onSettingChange }: GeneralSettingsProps) {
  // State for posts fetched from WordPress API
  const [posts, setPosts] = useState<Array<{ id: string; title: string; }>>([])
  const [isLoadingPosts, setIsLoadingPosts] = useState(true)

  // Add these new settings to handle the input and exclusions
  const [linksPerSitemap, setLinksPerSitemap] = useState(settings.linksPerSitemap || 1000)
  const [excludedItems, setExcludedItems] = useState(settings.excludePosts || [])

  useEffect(() => {
    setLinksPerSitemap(settings.linksPerSitemap || 1000)
  }, [settings.linksPerSitemap])

  // Function to decode HTML entities in post titles
  const decodeHtmlEntities = (html: string): string => {
    const textarea = document.createElement('textarea')
    textarea.innerHTML = html
    return textarea.value
  }

  // Fetch posts from WordPress API
  useEffect(() => {
    const fetchPosts = async () => {
      try {
        setIsLoadingPosts(true)
        const response = await fetch(`${getWpApiBase()}/posts?per_page=100&status=publish`)
        const data = await response.json()

        // Transform API response to match SearchSelect format
        const transformedPosts = data.map((post: any) => ({
          id: post.id.toString(),
          title: decodeHtmlEntities(post.title.rendered)
        }))

        setPosts(transformedPosts)
      } catch (error) {
        console.error('Error fetching posts:', error)
        // Fallback to empty array if API fails
        setPosts([])
      } finally {
        setIsLoadingPosts(false)
      }
    }

    fetchPosts()
  }, [])

  // Resolve excluded post IDs from the API into SearchSelect items once posts load
  useEffect(() => {
    const raw = settings.excludePosts || []
    if (raw.length === 0) {
      setExcludedItems([])
      return
    }

    const resolved = raw.map((item: number | { id: string; title: string }) => {
      if (typeof item === 'object' && item !== null && 'id' in item) {
        return item
      }
      const id = String(item)
      const match = posts.find((post) => post.id === id)
      return match ?? { id, title: sprintf(_x('Post #%s', '%s: id', 'digispot-ai'), id) }
    })

    setExcludedItems(resolved)
  }, [settings.excludePosts, posts])

  // Add these handlers
  const handleLinksPerSitemapChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const inputValue = e.target.value

    // Allow empty input while typing
    if (inputValue === '') {
      setLinksPerSitemap('')
      return
    }

    // Parse the number
    const numValue = Number.parseInt(inputValue)

    // Only update if it's a valid number
    if (!isNaN(numValue)) {
      setLinksPerSitemap(numValue)
      onSettingChange("linksPerSitemap", numValue)
    }
  }

  // Add onBlur handler to enforce minimum when user leaves the field
  const handleLinksPerSitemapBlur = () => {
    // Only enforce minimum if the field is empty
    // Allow any positive number for flexibility (user might want to test small values)
    if (linksPerSitemap === '' || linksPerSitemap <= 0) {
      setLinksPerSitemap(1000)
      onSettingChange("linksPerSitemap", 1000)
    }
  }

  const handleExclusionChange = (items: Array<{ id: string; title: string; }>) => {
    setExcludedItems(items)
    onSettingChange("excludePosts", items)
  }

  return (
    <div className="space-y-4">
      <div className="flex items-center space-x-3">
        <div className="p-2 bg-blue-50 rounded-lg">
          <Settings className="h-5 w-5 text-blue-600" />
        </div>
        <div>
          <h2 className="text-base text-gray-900 font-semibold">{__('General Settings', 'digispot-ai')}</h2>
          <p className="text-gray-600 text-sm">{__('Basic configuration for your XML sitemap', 'digispot-ai')}</p>
        </div>
      </div>

      <div className="space-y-3">
        <div className="space-y-2">

          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Settings className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <Input
                  id="links-per-sitemap"
                  label={__('Links Per Sitemap', 'digispot-ai')}
                  description={__('Maximum number of URLs in each sitemap file (recommended: 500-1000)', 'digispot-ai')}
                  type="number"
                  max="50000"
                  value={linksPerSitemap}
                  onChange={handleLinksPerSitemapChange}
                  onBlur={handleLinksPerSitemapBlur}
                  placeholder="1000"
                  showRecommended={true}
                  required
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <Image className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-images"
                  label={__('Include Images', 'digispot-ai')}
                  description={__('Include image references in sitemaps to help search engines index your images and improve visibility in image search results.', 'digispot-ai')}
                  checked={settings.includeImages}
                  onChange={(checked) => onSettingChange("includeImages", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-center space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md">
                <ImagePlus className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <ToggleSwitch
                  id="include-featured-images"
                  label={__('Include Featured Images', 'digispot-ai')}
                  description={__('Include featured images in sitemaps to help search engines index your images and enhance search result previews.', 'digispot-ai')}
                  checked={settings.includeFeaturedImages}
                  onChange={(checked) => onSettingChange("includeFeaturedImages", checked)}
                />
              </div>
            </div>
          </div>

          <div className="bg-white rounded-card border border-gray-200 shadow-card px-3 py-2 hover:shadow-md transition-shadow duration-200">
            <div className="flex items-start space-x-2">
              <div className="p-1.5 bg-blue-100 rounded-md mt-1 flex-shrink-0">
                <Archive className="h-4 w-4 text-blue-600" />
              </div>
              <div className="flex-1">
                <SearchSelect
                  label={__('Exclude Posts', 'digispot-ai')}
                  description={isLoadingPosts ? __('Loading posts...', 'digispot-ai') : __('Type to search and select posts to exclude from sitemap', 'digispot-ai')}
                  placeholder={isLoadingPosts ? __('Loading posts...', 'digispot-ai') : __('Type the title of the post to exclude...', 'digispot-ai')}
                  options={posts}
                  selectedItems={excludedItems}
                  onSelectionChange={handleExclusionChange}
                />
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}
