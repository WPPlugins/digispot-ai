import { Page } from '../types';
import { mockFetchPages } from '../data/mockData';
import { apiCall } from './getApi';
import { __ } from '@wordpress/i18n';

// Check if we're in development mode
const isDev = import.meta.env.DEV;
// Force development mode for testing purposes - set to false to use real WordPress SEO data
const forceDevMode = false;

/**
 * Transform WordPress SEO audit data to match Page type
 */
function transformSeoDataToPage(seoData: any): Page {
    return {
        // The endpoint returns post_id as a string; Page.id is a number and
        // the checker filter compares ids numerically.
        id: Number(seoData.post_id),
        type: seoData.post_type || 'page',
        title: seoData.post_title || __('(No title)', 'digispot-ai'),
        url: seoData.post_url || '',
        slug: seoData.post_slug || '',
        modified: seoData.last_analyzed || new Date().toISOString(),
        score: seoData.overall_score || 0,
        issues: seoData.total_issues || 0,
        critical_issues: Number(seoData.critical_issues) || 0,
        post_status: seoData.post_status || 'publish',
        crawlStatus: {
            lastCrawl: seoData.last_analyzed || '',
            status: 'Success' as 'Success' | 'Failed' | 'Pending'
        }
    };
}

/** Aggregate site-wide SEO stats (correct at any page count — one server query). */
export interface SeoStats {
    total: number;
    analyzed: number;
    not_analyzed: number;
    avg_score: number;
    total_issues: number;
    critical_issues: number;
    excellent: number;
    good: number;
    needs_improvement: number;
    poor: number;
}

/** Map a grade slug (URL or filter) to /seo-audit/pages min_score / max_score.
 * Bands match Dashboard, Content, SEO Audit, and /seo-audit/stats:
 * excellent ≥80, good 60–79, needs work 40–59, poor <40.
 */
export function gradeToScoreRange(grade?: string): { minScore?: number; maxScore?: number } {
    const slug = grade === 'needs_improvement' ? 'needs-improvement' : grade;
    switch (slug) {
        case 'excellent':
            return { minScore: 80 };
        case 'good':
            return { minScore: 60, maxScore: 79 };
        case 'needs-improvement':
            return { minScore: 40, maxScore: 59 };
        case 'poor':
            return { maxScore: 39 };
        default:
            return {};
    }
}

/** Fetch aggregate site-wide stats (score buckets + totals). */
export const fetchSeoStats = async (postType?: string): Promise<SeoStats> => {
    const params = new URLSearchParams();
    if (postType && postType !== 'any') params.set('post_type', postType);
    return apiCall(`/seo-audit/stats?${params.toString()}`, {}, 'pages');
};

/** One page of the SEO Audit list: GET /seo-audit/pages with the screen's filters. */
export interface SeoAuditPageList<T = any> {
    items?: T[];
    total?: number | string;
    pages?: number | string;
    page?: number | string;
}

export function fetchSeoAuditList<T = any>(params: URLSearchParams): Promise<SeoAuditPageList<T>> {
    return apiCall<SeoAuditPageList<T>>(`/seo-audit/pages?${params.toString()}`, {}, 'seo-audit');
}

/**
 * Legacy: fetch the first page of pages (≤100) for AppContext consumers that
 * still expect a flat array. List screens query /seo-audit/pages with their own
 * filters and use fetchSeoStats for totals, so they stay correct beyond 100 pages.
 */
export const fetchPages = async (): Promise<Page[]> => {
    if (isDev && forceDevMode) {
        return mockFetchPages();
    }
    try {
        const data = await apiCall<{ items?: any[] }>('/seo-audit/pages?page=1&per_page=100', {}, 'pages');
        return (data.items || []).map(transformSeoDataToPage);
    } catch (error) {
        // Never sample pages in place of the real list: the caller shows the error.
        console.error('[Pages] Error fetching pages:', error);
        throw error;
    }
};

/** GET /seo-audit/analysis/{id} — one page's stored audit (404 until it has been audited). */
export function getSeoAnalysis<T = any>(postId: number | string): Promise<T> {
    return apiCall<T>(`/seo-audit/analysis/${postId}`, {}, 'seo-analysis');
}
