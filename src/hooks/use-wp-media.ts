// WordPress Media Library hook
import { useEffect, useState } from 'react'
import { __ } from '@wordpress/i18n';

declare global {
  interface Window {
    wp: {
      media: (options?: any) => {
        open: () => void
        on: (event: string, callback: (selection: any) => void) => void
        state: () => {
          get: (key: string) => any
        }
      }
    }
  }
}

interface MediaItem {
  id: number
  url: string
  alt: string
  width?: number
  height?: number
  filename?: string
  title?: string
}

interface UseWpMediaOptions {
  title?: string
  buttonText?: string
  multiple?: boolean
  library?: {
    type: string[]
  }
}

export function useWpMedia(options: UseWpMediaOptions = {}) {
  const [isWpLoaded, setIsWpLoaded] = useState(false)

  useEffect(() => {
    // Check if WordPress media is available
    const checkWpMedia = () => {
      if (typeof window !== 'undefined' && window.wp && typeof window.wp.media === 'function') {
        setIsWpLoaded(true)
      } else {
        // Retry after a short delay
        setTimeout(checkWpMedia, 100)
      }
    }
    
    checkWpMedia()
  }, [])

  const openMediaLibrary = (
    callOptions: UseWpMediaOptions = {}, 
    onSelect: (media: MediaItem | MediaItem[]) => void
  ) => {
    if (!isWpLoaded || typeof window.wp.media !== 'function') {
      console.error('WordPress media library is not loaded')
      return
    }

    // Merge options from hook initialization and call-time options
    const mergedOptions = { ...options, ...callOptions }
    
    // Default options
    const defaultOptions = {
      title: mergedOptions.title || __('Select Media', 'digispot-ai'),
      button: {
        text: mergedOptions.buttonText || __('Select', 'digispot-ai')
      },
      multiple: mergedOptions.multiple || false,
      library: mergedOptions.library || { type: ['image'] }
    }

    // Create media frame
    const mediaFrame = window.wp.media(defaultOptions)

    // Handle selection
    mediaFrame.on('select', function() {
      const selection = mediaFrame.state().get('selection')
      const selected = selection.toJSON()

      if (options.multiple) {
        // Return array of selected items
        const mediaItems: MediaItem[] = selected.map((item: any) => ({
          id: item.id,
          url: item.url,
          alt: item.alt || '',
          width: item.width,
          height: item.height,
          filename: item.filename,
          title: item.title
        }))
        onSelect(mediaItems)
      } else {
        // Return single selected item
        const item = selected[0]
        const mediaItem: MediaItem = {
          id: item.id,
          url: item.url,
          alt: item.alt || '',
          width: item.width,
          height: item.height,
          filename: item.filename,
          title: item.title
        }
        onSelect(mediaItem)
      }
    })

    // Open the media frame
    mediaFrame.open()
  }

  return {
    isWpLoaded,
    openMediaLibrary
  }
}