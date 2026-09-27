import { getApi } from './getApi';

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
      throw new Error(`Failed to fetch recent fixes: ${response.statusText}`);
    }
    const data: RecentFixesResponse = await response.json();
    return data.issues || [];
  } catch (error) {
    console.error('Error fetching recent fixes:', error);
    throw error;
  }
};
