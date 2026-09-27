import { PageDetail, FixSuggestion } from '../types';
import { mockFetchPageDetail, mockPageDetails } from '../data/mockData';
import { getApiKey } from './getApi';
import { getWpApiBase } from './apiConfig';

// Check if we're in development mode
const isDev = import.meta.env.DEV;

// Query one wp/v2 collection by slug; returns the first match or null.
// The authenticated request (nonce + context=edit + non-public statuses)
// exposes registered _digispot_* meta and drafts; if it is rejected — e.g.
// the nonce expired in a long-lived tab, which makes context=edit fail even
// for PUBLISHED content — fall back to the plain public query so the detail
// view still loads instead of reporting "not found".
async function queryCollection(collection: 'pages' | 'posts', slug: string | number) {
    const nonce = (window as any).digispotAiData?.nonce || '';
    const encoded = encodeURIComponent(String(slug));

    const authed = await fetch(
        `${getWpApiBase()}/${collection}?slug=${encoded}&status=publish,draft,pending,private,future&context=edit`,
        { headers: { 'X-WP-Nonce': nonce } }
    );
    if (authed.ok) {
        const data = await authed.json();
        const match = Array.isArray(data) ? data[0] || null : data || null;
        if (match) return match;
        return null;
    }

    const publicRes = await fetch(`${getWpApiBase()}/${collection}?slug=${encoded}`);
    if (!publicRes.ok) return null;
    const data = await publicRes.json();
    return Array.isArray(data) ? data[0] || null : data || null;
}

// Fetch detailed page information
export async function fetchPageDetail(identifier: string | number, type: 'page' | 'post'): Promise<PageDetail> {
    try {
        // Fetch from WordPress. The SPA's list mixes pages AND posts but the
        // caller historically hardcoded type='page'; querying only /pages made
        // every blog-post detail view fail. Try the hinted collection first,
        // then fall back to the other one.
        const first: 'pages' | 'posts' = type === 'post' ? 'posts' : 'pages';
        const second: 'pages' | 'posts' = first === 'pages' ? 'posts' : 'pages';
        let wpContent = await queryCollection(first, identifier);
        if (!wpContent) {
            wpContent = await queryCollection(second, identifier);
            if (wpContent) type = second === 'posts' ? 'post' : 'page';
        }

        // If no content found with this slug in either collection
        if (!wpContent) {
            throw new Error(`Page with slug "${identifier}" not found`);
        }

        const meta = {
            title: wpContent.meta?._digispot_meta_title || '',
            description: wpContent.meta?._digispot_meta_description || '',
            canonical: wpContent.meta?._digispot_canonical_url || '',
            schema: wpContent.meta?._digispot_schema_markup || '',
            footnotes: wpContent.meta?.footnotes || ''
        };

        let score = 0;
        let issues = 0;
        let suggestions: FixSuggestion[] = [];
        let crawlStatus = {
            lastCrawl: '',
            status: 'pending' as 'Success' | 'Failed' | 'Pending'
        };

        try {
            // Fetch content analysis from Digispot
            const apiKey = await getApiKey();
            if (!apiKey) throw new Error('API key is required');

            const analysisResponse = await fetch(`${DIGISPOT_API_BASE}/content/analyze`, {
                method: 'POST',
                headers: {
                    'Authorization': `Bearer ${apiKey}`,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ url: wpContent.link }),
            });

            if (!analysisResponse.ok) throw new Error('Failed to fetch content analysis');

            const analysis = await analysisResponse.json();
            score = analysis.score;
            issues = analysis.issues;
            suggestions = analysis.suggestions;

        } catch (innerError) {
            // Fallback to mock data for score/analysis only
            const mockData = Object.values(mockPageDetails).find((p: PageDetail) => p.url === wpContent.link);
            if (mockData) {
                score = mockData.score;
                issues = mockData.issues;
                suggestions = mockData.suggestions;
                crawlStatus = mockData.crawlStatus;
            } else {
                console.warn('No mock data found for URL:', wpContent.link);
            }
        }

        return {
            id: wpContent.id,
            type,
            title: wpContent.title?.rendered || '',
            url: wpContent.link,
            slug: wpContent.slug,
            content: wpContent.content?.rendered || '',
            modified: wpContent.modified,
            score,
            issues,
            crawlStatus,
            suggestions,
            meta,
        };

    } catch (outerError) {
        // In local dev (vite) fall back to mock data; in production surface the
        // real error so the caller can show its error UI instead of masking it.
        if (isDev) {
            return mockFetchPageDetail(typeof identifier === 'number' ? identifier : -1); // fallback by ID
        }
        throw outerError;
    }
}