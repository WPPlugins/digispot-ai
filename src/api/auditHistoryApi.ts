import { getApi } from './getApi';
import { _x, sprintf } from '@wordpress/i18n';

export interface AuditHistoryIssue {
  id: number;
  post_id: number;
  post_title: string;
  checker_id: string;
  category: string;
  severity: string;
  message: string;
  recommendation: string | null;
  fixed: number;
  ignored: number;
  fixed_at: string | null;
  ignored_at: string | null;
}

export interface RecentFixesResponse {
  issues: AuditHistoryIssue[];
}

export const getRecentFixes = async (): Promise<AuditHistoryIssue[]> => {
  try {
    const response = await getApi('/seo-audit/recently-fixed');
    if (!response.ok) {
      throw new Error(sprintf(_x('Failed to fetch recent fixes: %s', '%s: status text', 'digispot-ai'), response.statusText));
    }
    const data: RecentFixesResponse = await response.json();
    return data.issues || [];
  } catch (error) {
    console.error('Error fetching recent fixes:', error);
    throw error;
  }
};
