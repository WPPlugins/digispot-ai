import type { AppState } from '../components/robots-txt/types/RobotsTypes'
import { getAPIBase, getNonce } from './apiConfig'

/**
 * Get robots.txt configuration from WordPress
 */
export const getRobotsConfig = async (): Promise<AppState> => {
  try {
    const nonce = (window as any).digispotAiData?.nonce || ''
    console.log('Getting robots config with nonce:', nonce ? 'Available' : 'Missing')

    const response = await fetch(`${getAPIBase()}/robots-config`, {
      method: 'GET',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': nonce
      }
    })

    if (!response.ok) {
      const errorData = await response.json()
      console.error('Get config error:', errorData)
      throw new Error('Failed to fetch robots configuration')
    }

    const data = await response.json()
    return data
  } catch (error) {
    console.error('Error fetching robots config:', error)
    throw error
  }
}

/**
 * Save robots.txt configuration to WordPress
 */
export const saveRobotsConfig = async (config: AppState): Promise<void> => {
  try {
    const nonce = (window as any).digispotAiData?.nonce || ''
    console.log('Using nonce:', nonce ? 'Available' : 'Missing')

    const response = await fetch(`${getAPIBase()}/robots-config`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': nonce
      },
      body: JSON.stringify(config)
    })

    if (!response.ok) {
      const errorData = await response.json()
      console.error('Response error:', errorData)
      throw new Error(errorData.message || 'Failed to save robots configuration')
    }

    const data = await response.json()
    console.log('Robots config saved successfully:', data.message)
  } catch (error) {
    console.error('Error saving robots config:', error)
    throw error
  }
}

/**
 * Get current robots.txt content (for preview)
 */
export const getCurrentRobotsTxt = async (): Promise<string> => {
  try {
    const response = await fetch('/robots.txt', {
      method: 'GET',
      headers: {
        'Content-Type': 'text/plain'
      }
    })

    if (!response.ok) {
      throw new Error('Failed to fetch current robots.txt')
    }

    const text = await response.text()
    return text
  } catch (error) {
    console.error('Error fetching current robots.txt:', error)
    throw error
  }
}

/**
 * Get robots info including physical file detection
 */
export const getRobotsInfo = async (): Promise<{
  is_localhost: boolean
  physical_file_exists: boolean
  virtual_content: string
  current_url: string
  sitemap_url: string
}> => {
  try {
    const nonce = (window as any).digispotAiData?.nonce || ''
    
    const response = await fetch(`${getAPIBase()}/robots-info`, {
      method: 'GET',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': nonce
      }
    })

    if (!response.ok) {
      throw new Error('Failed to fetch robots info')
    }

    const data = await response.json()
    return data.data
  } catch (error) {
    console.error('Error fetching robots info:', error)
    throw error
  }
}

/**
 * Recheck physical file detection status
 */
export const recheckPhysicalFile = async (): Promise<AppState> => {
  try {
    const nonce = (window as any).digispotAiData?.nonce || ''
    
    // Trigger a recheck by calling the config endpoint again
    // This will run check_physical_robots_file() on admin_init
    const response = await fetch(`${getAPIBase()}/robots-config`, {
      method: 'GET',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': nonce,
        'X-Force-Recheck': 'true'
      }
    })

    if (!response.ok) {
      throw new Error('Failed to recheck physical file status')
    }

    const data = await response.json()
    return data
  } catch (error) {
    console.error('Error rechecking physical file:', error)
    throw error
  }
}

/**
 * 🚀 ULTIMATE SOLUTION: Update physical robots.txt file that CDN/server serves
 */
export const updatePhysicalRobotsFile = async (): Promise<{
  success: boolean
  message: string
  updated_count: number
  results: Array<{
    path: string
    success: boolean
    message: string
  }>
}> => {
  try {
    const nonce = (window as any).digispotAiData?.nonce || ''
    
    console.log('🚀 Attempting to update physical robots.txt files...')
    
    const response = await fetch(`${getAPIBase()}/robots-update-physical`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': nonce,
      }
    })

    if (!response.ok) {
      const errorData = await response.json()
      throw new Error(errorData.message || 'Failed to update physical robots.txt files')
    }

    const data = await response.json()
    console.log('🚀 Physical file update result:', data)
    return data
  } catch (error) {
    console.error('❌ Error updating physical robots.txt files:', error)
    throw error
  }
}

/**
 * 🚨 EMERGENCY RESET: Reset robots configuration to defaults
 */
export const resetRobotsConfig = async (): Promise<{
  success: boolean
  message: string
  new_config: any
  physical_file_update: any
}> => {
  try {
    const nonce = (window as any).digispotAiData?.nonce || ''
    
    console.log('🚨 EMERGENCY RESET: Resetting robots configuration to defaults...')
    
    const response = await fetch(`${getAPIBase()}/robots-reset`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': nonce,
      }
    })

    if (!response.ok) {
      const errorData = await response.json()
      throw new Error(errorData.message || 'Failed to reset robots configuration')
    }

    const data = await response.json()
    console.log('🚨 EMERGENCY RESET: Reset successful:', data)
    return data
  } catch (error) {
    console.error('❌ Error resetting robots configuration:', error)
    throw error
  }
}

 