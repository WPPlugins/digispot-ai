import type { AppState } from '../components/robots-txt/types/RobotsTypes'
import { apiJson, apiSend } from './getApi'
import { __ } from '@wordpress/i18n';

/** Get robots.txt configuration from WordPress. */
export const getRobotsConfig = (): Promise<AppState> => apiJson<AppState>('/robots-config')

/** Save robots.txt configuration to WordPress. */
export const saveRobotsConfig = async (config: AppState): Promise<void> => {
  await apiSend('/robots-config', config)
}

/** The live robots.txt as visitors get it (for the preview); a static file, not the REST API. */
export const getCurrentRobotsTxt = async (): Promise<string> => {
  const home = (window as unknown as { digispotAiData?: { homeUrl?: string } }).digispotAiData?.homeUrl || '/'
  const response = await fetch(`${home.replace(/\/$/, '')}/robots.txt`, { cache: 'no-store' })
  if (!response.ok) {
    throw new Error(__('Failed to fetch current robots.txt', 'digispot-ai'))
  }
  return response.text()
}

/** Robots info including physical file detection. */
export const getRobotsInfo = (): Promise<{
  is_localhost: boolean
  physical_file_exists: boolean
  virtual_content: string
  current_url: string
  sitemap_url: string
}> => apiJson('/robots-info')

/** Re-read the configuration and ask the server to re-check for a physical robots.txt. */
export const recheckPhysicalFile = (): Promise<AppState> =>
  apiJson<AppState>('/robots-config', { headers: { 'X-Force-Recheck': 'true' } })

/** Write the configured rules to a physical robots.txt that the server or CDN serves. */
export const updatePhysicalRobotsFile = (): Promise<{
  success: boolean
  message: string
  updated_count: number
  results: Array<{
    path: string
    success: boolean
    message: string
  }>
}> => apiSend('/robots-update-physical')

/** Reset the robots configuration to the defaults. */
export const resetRobotsConfig = (): Promise<{
  success: boolean
  message: string
  new_config: unknown
  physical_file_update: unknown
}> => apiSend('/robots-reset')
