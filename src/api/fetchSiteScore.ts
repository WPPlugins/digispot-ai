import { SiteScore } from '../types';
import { mockFetchSiteScore } from '../data/mockData';
import { getAPIBase, getDefaultHeaders } from './apiConfig';

// Check if we're in development mode
const isDev = import.meta.env.DEV;
// Force development mode for testing purposes - set to false to use real WordPress SEO data
const forceDevMode = false;

/**
 * Calculate site-wide SEO score from page-level data
 */
function calculateSiteScore(pages: any[]): SiteScore {
    if (!pages || pages.length === 0) {
        return {
            score: 0,
            issues: 0,
            checkedPages: 0,
            lastUpdated: new Date().toISOString(),
            topIssues: []
        };
    }

    // Calculate average score
    const totalScore = pages.reduce((sum, page) => sum + (Number(page.overall_score) || 0), 0);
    const avgScore = Math.round(totalScore / pages.length);

    // Sum total issues
    const totalIssues = pages.reduce((sum, page) => sum + (Number(page.total_issues) || 0), 0);

    // Find most recent analysis
    const mostRecent = pages.reduce((latest, page) => {
        const pageDate = new Date(page.last_analyzed);
        const latestDate = new Date(latest);
        return pageDate > latestDate ? page.last_analyzed : latest;
    }, pages[0]?.last_analyzed || new Date().toISOString());

    // Aggregate top issues by checker type
    const issueMap = new Map<string, { count: number; severity: string; description: string }>();

    pages.forEach(page => {
        // Fetch issues for this page from the issues table
        // For now, we'll create placeholder logic - in real implementation
        // you'd fetch from wp_digispot_seo_issues table
        const criticalIssues = Number(page.critical_issues) || 0;
        const warningIssues = Number(page.warning_issues) || 0;

        if (criticalIssues > 0) {
            const key = 'critical';
            const existing = issueMap.get(key) || { count: 0, severity: 'critical', description: 'Critical SEO issues requiring immediate attention' };
            issueMap.set(key, { ...existing, count: existing.count + criticalIssues });
        }
        if (warningIssues > 0) {
            const key = 'warning';
            const existing = issueMap.get(key) || { count: 0, severity: 'warning', description: 'SEO warnings that should be addressed' };
            issueMap.set(key, { ...existing, count: existing.count + warningIssues });
        }
    });

    // Convert to topIssues array and sort by count
    const topIssues = Array.from(issueMap.entries())
        .map(([type, data]) => ({
            type,
            count: data.count,
            description: data.description
        }))
        .sort((a, b) => b.count - a.count)
        .slice(0, 4); // Top 4 issues

    return {
        score: avgScore,
        issues: totalIssues,
        checkedPages: pages.length,
        lastUpdated: mostRecent,
        topIssues
    };
}

/**
 * Fetch site-wide SEO score from WordPress REST API
 */
export const fetchSiteScore = async (): Promise<SiteScore> => {
    // Use mock data in development mode
    if (isDev && forceDevMode) {
        console.log('🔧 Development mode: Using mock data');
        return mockFetchSiteScore();
    }

    try {
        console.log('🚀 Fetching SEO data from WordPress REST API...');

        // Fetch all pages with SEO scores from WordPress REST API
        const response = await fetch(`${getAPIBase()}/seo-audit/pages?per_page=100`, {
            headers: getDefaultHeaders(),
        });

        if (!response.ok) {
            throw new Error(`Failed to fetch SEO data: ${response.status} ${response.statusText}`);
        }

        const data = await response.json();
        console.log('✅ SEO data fetched successfully:', data);

        const pages = data.items || [];
        const siteScore = calculateSiteScore(pages);

        console.log('📊 Calculated site-wide score:', siteScore);
        return siteScore;

    } catch (error) {
        console.error('❌ Error fetching site score:', error);
        console.log('🔄 Falling back to mock data due to error');

        // Fallback to mock data on error
        return mockFetchSiteScore();
    }
};