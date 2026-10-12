import type { LocalSEOFormData, BusinessTypeOption, DetectedBusiness } from '../components/local-seo/types'
import { getApi } from './getApi'
import { __, _x, sprintf } from '@wordpress/i18n';

interface ApiResponse<T = any> {
  success: boolean
  data?: T
  message?: string
  errors?: any
  id?: number
  action?: string
  businessTypes?: BusinessTypeOption[]
}

/** First message of each server validation error, e.g. {city: 'City is required'}. */
function validationMessage(errors: Record<string, unknown>): string {
  const parts = Object.values(errors).flatMap((v) => (typeof v === 'string' ? [v] : v && typeof v === 'object' ? Object.values(v as Record<string, unknown>).filter((x): x is string => typeof x === 'string') : []))
  return parts.length ? parts.join(' ') : __('Validation errors occurred', 'digispot-ai')
}

class LocalSEOApi {
  private async fetchWithAuth(endpoint: string, options: RequestInit = {}): Promise<Response> {
    const init: RequestInit = { credentials: 'same-origin', ...options }
    if (options.body && typeof options.body === 'object') {
      init.body = JSON.stringify(options.body)
    }
    return getApi(endpoint, init)
  }

  /** Locations plus the business-type picker list (one request). */
  async list(): Promise<{ profiles: LocalSEOFormData[]; businessTypes: BusinessTypeOption[] }> {
    const response = await this.fetchWithAuth(`/local-seo`, { method: 'GET' })
    if (!response.ok) {
      throw new Error(sprintf(_x('HTTP error! status: %s', '%s: status', 'digispot-ai'), response.status))
    }
    const result: ApiResponse<LocalSEOFormData[]> = await response.json()
    return { profiles: result.data || [], businessTypes: result.businessTypes || [] }
  }

  /** Business details found on this site (previous SEO plugin, structured data, links, WooCommerce, WordPress). */
  async detect(): Promise<DetectedBusiness> {
    const response = await this.fetchWithAuth(`/local-seo/detect`, { method: 'GET' })
    if (!response.ok) {
      throw new Error(sprintf(_x('HTTP error! status: %s', '%s: status', 'digispot-ai'), response.status))
    }
    const result = await response.json()
    return { fields: result.fields && !Array.isArray(result.fields) ? result.fields : {}, sources: result.sources || [] }
  }

  async get(): Promise<LocalSEOFormData[]> {
    try {
      const response = await this.fetchWithAuth(`/local-seo`, {
        method: 'GET',
      })

      if (!response.ok) {
        throw new Error(sprintf(_x('HTTP error! status: %s', '%s: status', 'digispot-ai'), response.status))
      }

      const result: ApiResponse<LocalSEOFormData[]> = await response.json()
      
      if (result.success) {
        return result.data || []
      } else {
        throw new Error(result.message || __('Failed to fetch data', 'digispot-ai'))
      }
    } catch (error) {
      console.error('Error fetching local SEO data:', error)
      throw error
    }
  }

  async save(data: LocalSEOFormData): Promise<ApiResponse> {
    try {
      const response = await this.fetchWithAuth(`/local-seo`, {
        method: 'POST',
        body: JSON.stringify(data),
      })

      const result: ApiResponse = await response.json()

      if (!response.ok) {
        if (result.errors) {
          throw new Error(validationMessage(result.errors))
        }
        throw new Error(result.message || sprintf(_x('HTTP error! status: %s', '%s: status', 'digispot-ai'), response.status))
      }

      return result
    } catch (error) {
      console.error('Error saving local SEO data:', error)
      throw error
    }
  }

  async delete(id?: number): Promise<ApiResponse> {
    try {
      const url = id ? `/local-seo?id=${id}` : `/local-seo`
      const response = await this.fetchWithAuth(url, {
        method: 'DELETE',
      })

      if (!response.ok) {
        throw new Error(sprintf(_x('HTTP error! status: %s', '%s: status', 'digispot-ai'), response.status))
      }

      const result: ApiResponse = await response.json()
      return result
    } catch (error) {
      console.error('Error deleting local SEO data:', error)
      throw error
    }
  }

  async setSiteSchema(id: number): Promise<ApiResponse> {
    try {
      const response = await this.fetchWithAuth(`/local-seo/set-site-schema`, {
        method: 'POST',
        body: JSON.stringify({ id }),
      })

      const result: ApiResponse = await response.json()

      if (!response.ok) {
        throw new Error(result.message || sprintf(_x('HTTP error! status: %s', '%s: status', 'digispot-ai'), response.status))
      }

      return result
    } catch (error) {
      console.error('Error setting site schema:', error)
      throw error
    }
  }

  async getCurrentSiteSchemaId(): Promise<number | null> {
    try {
      const response = await this.fetchWithAuth(`/local-seo/site-schema-id`, {
        method: 'GET',
      })

      if (!response.ok) {
        throw new Error(sprintf(_x('HTTP error! status: %s', '%s: status', 'digispot-ai'), response.status))
      }

      const result: ApiResponse<{ id: number | null }> = await response.json()
      
      if (result.success) {
        return result.data?.id || null
      } else {
        throw new Error(result.message || __('Failed to fetch site schema ID', 'digispot-ai'))
      }
    } catch (error) {
      console.error('Error fetching site schema ID:', error)
      return null
    }
  }
}

export const localSeoApi = new LocalSEOApi()
export default localSeoApi 