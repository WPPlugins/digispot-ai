import { Page } from '../types';
import { mockFetchPages } from '../data/mockData';
import { getAPIBase, getDefaultHeaders } from './apiConfig';
import { throwApiError } from './apiErrors';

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
        title: seoData.post_title || '(No title)',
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

export interface PagesQuery {
    page?: number;
    perPage?: number;
    search?: string;
    grade?: string;        // 'excellent' | 'good' | 'needs-improvement' | 'poor' (aliases: needs_improvement)
    postType?: string;     // 'any' or a specific type
    minScore?: number;
    maxScore?: number;
}

export interface PagedPages {
    items: Page[];
    total: number;
    page: number;
    perPage: number;
    pages: number;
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

/**
 * Server-paginated page fetch. Filtering/search/pagination all run in the
 * backend query, so this is correct and cheap on sites with thousands of pages
 * (the old fetchPages pulled only the first 100 and filtered client-side).
 */
export const fetchPagesPaged = async (query: PagesQuery = {}): Promise<PagedPages> => {
    if (isDev && forceDevMode) {
        const items = await mockFetchPages();
        return { items, total: items.length, page: 1, perPage: items.length, pages: 1 };
    }

    const perPage = query.perPage ?? 50;
    const page = query.page ?? 1;
    const params = new URLSearchParams();
    params.set('page', String(page));
    params.set('per_page', String(perPage));
    if (query.search) params.set('search', query.search);
    if (query.postType && query.postType !== 'any') params.set('post_type', query.postType);

    const range = query.grade ? gradeToScoreRange(query.grade) : { minScore: query.minScore, maxScore: query.maxScore };
    if (range.minScore !== undefined) params.set('min_score', String(range.minScore));
    if (range.maxScore !== undefined) params.set('max_score', String(range.maxScore));

    const response = await fetch(`${getAPIBase()}/seo-audit/pages?${params.toString()}`, {
        headers: getDefaultHeaders(),
    });
    if (!response.ok) {
        await throwApiError(response, 'pages');
    }
    const data = await response.json();
    return {
        items: (data.items || []).map(transformSeoDataToPage),
        total: Number(data.total) || 0,
        page: Number(data.page) || page,
        perPage: Number(data.per_page) || perPage,
        pages: Number(data.pages) || 1,
    };
};

/** Fetch aggregate site-wide stats (score buckets + totals). */
export const fetchSeoStats = async (postType?: string): Promise<SeoStats> => {
    const params = new URLSearchParams();
    if (postType && postType !== 'any') params.set('post_type', postType);
    const response = await fetch(`${getAPIBase()}/seo-audit/stats?${params.toString()}`, {
        headers: getDefaultHeaders(),
    });
    if (!response.ok) {
        await throwApiError(response, 'pages');
    }
    return response.json();
};

/**
 * Legacy: fetch the first page of pages (≤100). Kept for AppContext consumers
 * that still expect a flat array; new UI should use fetchPagesPaged +
 * fetchSeoStats so it stays correct beyond 100 pages.
 */
export const fetchPages = async (): Promise<Page[]> => {
    if (isDev && forceDevMode) {
        return mockFetchPages();
    }
    try {
        const { items } = await fetchPagesPaged({ page: 1, perPage: 100 });
        return items;
    } catch (error) {
        console.error('[Pages] Error fetching pages:', error);
        return mockFetchPages();
    }
};