/**
 * Redirects API Service
 * Handles all API calls for redirects management
 */

import { apiJson } from './getApi'
import { _x, sprintf } from '@wordpress/i18n';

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
  /** 1.0.1: schedule (UTC ISO, null = none), group label, note, computed state. */
  startsAt?: string | null;
  endsAt?: string | null;
  group?: string;
  note?: string;
  state?: RedirectState;
}

export type RedirectState = 'active' | 'scheduled' | 'expired' | 'paused';

/** Optional 1.0.1 fields sent with create/update (dates as entered, in the site's time zone). */
export interface RedirectExtras {
  starts_at?: string;
  ends_at?: string;
  group?: string;
  note?: string;
}

export interface RedirectImportPreview {
  dry_run: true;
  total: number;
  counts: { created: number; updated: number; unchanged: number; invalid: number };
  invalid: { line: number; source: string; reason: string }[];
  import_id: string;
}

export interface RedirectImportChunk {
  dry_run: false;
  import_id: string;
  total: number;
  processed: number;
  next_offset: number;
  done: boolean;
  result: { created: number; updated: number; skipped: number; failed: { line: number; source: string; reason: string }[] };
}

export interface RedirectSuggestion {
  id: string;
  post_id: number;
  title: string;
  source: string;
  target: string;
  reason: string;
  created: string;
}

export interface CreateRedirectData {
  sourceUrl: string;
  targetUrl: string;
  type: "301" | "302" | "307" | "308";
  status: "active" | "inactive";
}

export interface RedirectsResponse {
  redirects: RedirectData[];
  /** Rows matching the filters. */
  total: number;
  groups?: { name: string; count: number }[];
  /** Whole table, for the summary cards. */
  summary?: { total: number; active: number; hits: number };
}

/** Server-side filters for the Redirects screen. */
export interface RedirectFilters {
  search?: string;
  status?: 'active' | 'inactive';
  type?: string;
  group?: string;
  state?: 'scheduled' | 'expired';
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
    return '/redirects';
  }

  private async makeRequest<T>(
    endpoint: string,
    options: RequestInit = {}
  ): Promise<T> {
    const url = `${this.getBaseUrl()}${endpoint}`;
    
    return apiJson<T>(url, options, (status) => sprintf(_x('HTTP error! status: %s', '%s: status', 'digispot-ai'), status));
  }

  /**
   * Get all redirects with pagination
   */
  async getRedirects(limit = 50, offset = 0, filters: RedirectFilters = {}): Promise<RedirectsResponse> {
    const queryParams = new URLSearchParams({
      limit: limit.toString(),
      offset: offset.toString(),
    });
    for (const [key, value] of Object.entries(filters)) {
      if (value) queryParams.set(key, String(value));
    }

    return this.makeRequest<RedirectsResponse>(`?${queryParams}`);
  }

  /**
   * Create a new redirect
   */
  async createRedirect(data: {
    old_url: string;
    new_url: string;
    redirect_type?: number;
  } & RedirectExtras): Promise<{ success: boolean; data: RedirectData }> {
    return this.makeRequest<{ success: boolean; data: RedirectData }>('', {
      method: 'POST',
      body: JSON.stringify({
        ...data,
        redirect_type: data.redirect_type || 301,
      }),
    });
  }

  /** Bulk: enable | pause | delete | group (move to a group). */
  async bulk(ids: string[], action: 'enable' | 'pause' | 'delete' | 'group', group = ''): Promise<{ updated: number; skipped_loops?: number }> {
    return this.makeRequest<{ updated: number; skipped_loops?: number }>('/bulk', {
      method: 'POST',
      body: JSON.stringify({ ids: ids.map((id) => parseInt(id, 10)), action, group }),
    });
  }

  async exportCsv(): Promise<{ filename: string; csv: string }> {
    return this.makeRequest<{ filename: string; csv: string }>('/export');
  }

  /** Preview (dry run) or one chunk of the import. */
  async importCsv(csv: string, dryRun: boolean, offset = 0, importId = ''): Promise<RedirectImportPreview | RedirectImportChunk> {
    return this.makeRequest<RedirectImportPreview | RedirectImportChunk>('/import', {
      method: 'POST',
      body: JSON.stringify({ csv, dry_run: dryRun, offset, limit: 200, import_id: importId }),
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

  /** Suggested redirects for URLs that just stopped working (e.g. an unpublished product). */
  async getSuggestions(): Promise<RedirectSuggestion[]> {
    return this.makeRequest<RedirectSuggestion[]>('/suggestions');
  }

  async acceptSuggestion(id: string, target?: string): Promise<RedirectData> {
    return this.makeRequest<RedirectData>(`/suggestions/${id}`, {
      method: 'POST',
      body: JSON.stringify(target ? { target } : {}),
    });
  }

  async dismissSuggestion(id: string): Promise<{ dismissed: boolean }> {
    return this.makeRequest<{ dismissed: boolean }>(`/suggestions/${id}`, { method: 'DELETE' });
  }
}

export const redirectsApi = new RedirectsApiService(); 