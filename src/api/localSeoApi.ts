import type { LocalSEOFormData } from '../components/local-seo/types'
import { getAPIBase, getDefaultHeaders } from './apiConfig'

interface ApiResponse<T = any> {
  success: boolean
  data?: T
  message?: string
  errors?: any
  id?: number
  action?: string
}

class LocalSEOApi {
  private async fetchWithAuth(url: string, options: RequestInit = {}): Promise<Response> {
    const defaultOptions: RequestInit = {
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': (window as any).digispotAiData?.nonce || '',
      },
      credentials: 'same-origin',
      ...options,
    }

    if (options.body && typeof options.body === 'object') {
      defaultOptions.body = JSON.stringify(options.body)
    }

    return fetch(url, defaultOptions)
  }

  async get(): Promise<LocalSEOFormData[]> {
    try {
      const response = await this.fetchWithAuth(`${getAPIBase()}/local-seo`, {
        method: 'GET',
      })

      if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`)
      }

      const result: ApiResponse<LocalSEOFormData[]> = await response.json()
      
      if (result.success) {
        return result.data || []
      } else {
        throw new Error(result.message || 'Failed to fetch data')
      }
    } catch (error) {
      console.error('Error fetching local SEO data:', error)
      throw error
    }
  }

  async save(data: LocalSEOFormData): Promise<ApiResponse> {
    try {
      const response = await this.fetchWithAuth(`${getAPIBase()}/local-seo`, {
        method: 'POST',
        body: JSON.stringify(data),
      })

      const result: ApiResponse = await response.json()

      if (!response.ok) {
        if (result.errors) {
          throw new Error('Validation errors occurred')
        }
        throw new Error(result.message || `HTTP error! status: ${response.status}`)
      }

      return result
    } catch (error) {
      console.error('Error saving local SEO data:', error)
      throw error
    }
  }

  async delete(id?: number): Promise<ApiResponse> {
    try {
      const url = id ? `${getAPIBase()}/local-seo?id=${id}` : `${getAPIBase()}/local-seo`
      const response = await this.fetchWithAuth(url, {
        method: 'DELETE',
      })

      if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`)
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
      const response = await this.fetchWithAuth(`${getAPIBase()}/local-seo/set-site-schema`, {
        method: 'POST',
        body: JSON.stringify({ id }),
      })

      const result: ApiResponse = await response.json()

      if (!response.ok) {
        throw new Error(result.message || `HTTP error! status: ${response.status}`)
      }

      return result
    } catch (error) {
      console.error('Error setting site schema:', error)
      throw error
    }
  }

  async getCurrentSiteSchemaId(): Promise<number | null> {
    try {
      const response = await this.fetchWithAuth(`${getAPIBase()}/local-seo/site-schema-id`, {
        method: 'GET',
      })

      if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`)
      }

      const result: ApiResponse<{ id: number | null }> = await response.json()
      
      if (result.success) {
        return result.data?.id || null
      } else {
        throw new Error(result.message || 'Failed to fetch site schema ID')
      }
    } catch (error) {
      console.error('Error fetching site schema ID:', error)
      return null
    }
  }
}

export const localSeoApi = new LocalSEOApi()
export default localSeoApi 