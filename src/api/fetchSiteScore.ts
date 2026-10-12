import { SiteScore } from '../types';
import { mockFetchSiteScore } from '../data/mockData';
import { fetchSeoStats } from './fetchPages';

// Check if we're in development mode
const isDev = import.meta.env.DEV;
// Force development mode for testing purposes - set to false to use real WordPress SEO data
const forceDevMode = false;

/**
 * Fetch site-wide SEO score from WordPress REST API
 */
export const fetchSiteScore = async (): Promise<SiteScore | null> => {
    // Use mock data in development mode
    if (isDev && forceDevMode) {
        return mockFetchSiteScore();
    }

    try {
        // The site average from /seo-audit/stats: the same number the SEO Audit screen shows.
        const stats = await fetchSeoStats();
        return {
            score: Number(stats.avg_score) || 0,
            issues: Number(stats.total_issues) || 0,
            checkedPages: Number(stats.analyzed) || 0,
        };
    } catch (error) {
        // No made-up score on a failed request: the header and dashboard hide it.
        console.error('Error fetching site score:', error);
        return null;
    }
};
