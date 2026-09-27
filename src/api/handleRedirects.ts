/**
 * Redirects API Service
 * Handles all API calls for redirects management
 */

import { getAPIBase, getDefaultHeaders } from './apiConfig'

export interface RedirectData {
  id: string;
  sourceUrl: string;
  targetUrl: string;
  type: "301" | "302" | "307" | "308";
  status: "active" | "inactive";
  hits: number;
  lastHit: string | null;
  createdAt: string;
  scheme: "HTTP" | "HTTPS";
  host: string;
  path: string;
  statusMessage: string;
}

export interface CreateRedirectData {
  sourceUrl: string;
  targetUrl: string;
  type: "301" | "302" | "307" | "308";
  status: "active" | "inactive";
}

export interface RedirectsResponse {
  redirects: RedirectData[];
  total: number;
}

export interface RedirectStats {
  total: number;
  by_type: Array<{
    redirect_type: string;
    count: number;
  }>;
  recent: Array<{
    old_url: string;
    new_url: string;
    redirect_type: string;
    created_at: string;
  }>;
}

class RedirectsApiService {
  private getBaseUrl() {
    return `${getAPIBase()}/redirects`;
  }

  private async makeRequest<T>(
    endpoint: string,
    options: RequestInit = {}
  ): Promise<T> {
    const url = `${this.getBaseUrl()}${endpoint}`;
    
    const defaultOptions: RequestInit = {
      headers: {
        'Content-Type': 'application/json',
        'X-WP-Nonce': (window as any).digispotAiData?.nonce || '',
      },
    };

    const response = await fetch(url, { ...defaultOptions, ...options });
    
    if (!response.ok) {
      const errorData = await response.json().catch(() => ({}));
      throw new Error(errorData.message || `HTTP error! status: ${response.status}`);
    }
    
    return response.json();
  }

  /**
   * Get all redirects with pagination
   */
  async getRedirects(limit = 50, offset = 0): Promise<RedirectsResponse> {
    const queryParams = new URLSearchParams({
      limit: limit.toString(),
      offset: offset.toString(),
    });
    
    return this.makeRequest<RedirectsResponse>(`?${queryParams}`);
  }

  /**
   * Create a new redirect
   */
  async createRedirect(data: {
    old_url: string;
    new_url: string;
    redirect_type?: number;
  }): Promise<{ success: boolean; data: RedirectData }> {
    return this.makeRequest<{ success: boolean; data: RedirectData }>('', {
      method: 'POST',
      body: JSON.stringify({
        old_url: data.old_url,
        new_url: data.new_url,
        redirect_type: data.redirect_type || 301,
      }),
    });
  }

  /**
   * Update an existing redirect
   */
  async updateRedirect(
    id: string,
    data: {
      old_url: string;
      new_url: string;
      redirect_type?: number;
    }
  ): Promise<{ success: boolean; data: RedirectData }> {
    return this.makeRequest<{ success: boolean; data: RedirectData }>(`/${id}`, {
      method: 'PUT',
      body: JSON.stringify({
        old_url: data.old_url,
        new_url: data.new_url,
        redirect_type: data.redirect_type || 301,
      }),
    });
  }

  /**
   * Delete a redirect
   */
  async deleteRedirect(id: string): Promise<{ success: boolean; message: string }> {
    return this.makeRequest<{ success: boolean; message: string }>(`/${id}`, {
      method: 'DELETE',
    });
  }

  /**
   * Toggle redirect status (active/inactive)
   */
  async toggleRedirectStatus(id: string): Promise<{ success: boolean; data: RedirectData }> {
    return this.makeRequest<{ success: boolean; data: RedirectData }>(`/${id}/toggle-status`, {
      method: 'POST',
    });
  }

  /**
   * Get redirect statistics
   */
  async getStats(): Promise<RedirectStats> {
    return this.makeRequest<RedirectStats>('/stats');
  }
}

export const redirectsApi = new RedirectsApiService(); 