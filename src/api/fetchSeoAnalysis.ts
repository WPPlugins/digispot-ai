/**
 * SEO Analysis Data API
 *
 * Fetches comprehensive SEO data for a single page including:
 * - Content analysis (word count, headings, keyword usage)
 * - Technical SEO (schema, canonical, OG tags)
 * - Links analysis (internal, external, broken)
 * - Readability metrics
 */

import type {
  ContentAnalysisData,
  HeadingItem
} from '../components/page-details/content-analysis-section';
import type { TechnicalSEOData } from '../components/page-details/technical-seo-section';
import type { LinksAnalysisData } from '../components/page-details/links-analysis-section';
import { getAPIBase, getDefaultHeaders } from './apiConfig';
import { throwApiError } from './apiErrors';

export interface SEOAnalysisData {
  // Basic info
  id: number;
  title: string;
  url: string;
  slug: string;

  // SEO scores
  score: number;
  issues: number;

  // When the page was last audited (null if never analyzed). Drives crawl status.
  lastAnalyzed?: string | null;

  // Analysis sections
  contentAnalysis: ContentAnalysisData;
  technicalSEO: TechnicalSEOData;
  linksAnalysis: LinksAnalysisData;
  readability: {
    score: number;
    fleschReadingEase?: number;
    averageSentenceLength?: number;
    averageParagraphLength?: number;
    issues: string[];
  };
}

/**
 * Extract headings from HTML content
 */
function extractHeadings(content: string, focusKeyword?: string): HeadingItem[] {
  const headings: HeadingItem[] = [];
  const parser = new DOMParser();
  const doc = parser.parseFromString(content, 'text/html');

  // Find all heading tags
  for (let level = 1; level <= 6; level++) {
    const tags = doc.querySelectorAll(`h${level}`);
    tags.forEach(tag => {
      const text = tag.textContent?.trim() || '';
      const hasKeyword = focusKeyword
        ? text.toLowerCase().includes(focusKeyword.toLowerCase())
        : false;

      headings.push({
        level,
        text,
        hasKeyword
      });
    });
  }

  return headings;
}

/**
 * Parse schema markup from issue data
 */
function parseSchemaMarkup(issuesData: any[]): string | undefined {
  const schemaIssue = issuesData.find(issue => issue.checker_id === 'schema-markup');
  if (schemaIssue?.data) {
    try {
      const data = JSON.parse(schemaIssue.data);
      return data.schema || data.current_schema;
    } catch {
      return undefined;
    }
  }
  return undefined;
}

/**
 * Parse links from issue data
 */
function parseLinksData(issuesData: any[]): Partial<LinksAnalysisData> {
  const internalLinksIssue = issuesData.find(i => i.checker_id === 'internal-links');
  const externalLinksIssue = issuesData.find(i => i.checker_id === 'external-links');
  const brokenLinksIssue = issuesData.find(i => i.checker_id === 'broken-links');

  let internalLinks = 0;
  let externalLinks = 0;
  let brokenLinks = 0;

  try {
    if (internalLinksIssue?.data) {
      const data = JSON.parse(internalLinksIssue.data);
      internalLinks = data.count || data.internal_links_count || 0;
    }

    if (externalLinksIssue?.data) {
      const data = JSON.parse(externalLinksIssue.data);
      externalLinks = data.count || data.external_links_count || 0;
    }

    if (brokenLinksIssue?.data) {
      const data = JSON.parse(brokenLinksIssue.data);
      brokenLinks = data.broken_links?.length || 0;
    }
  } catch (error) {
    console.error('Error parsing links data:', error);
  }

  return {
    internalLinks,
    externalLinks,
    brokenLinks,
    followLinks: internalLinks + externalLinks - brokenLinks,
    nofollowLinks: 0
  };
}

export interface SeoAuditAnalysisSummary {
  overall_score: number;
  total_issues: number;
  last_analyzed: string | null;
  meta_score?: number;
  content_score?: number;
  technical_score?: number;
  readability_score?: number;
  grade?: string;
  critical_issues?: number;
  warning_issues?: number;
  info_issues?: number;
}

/**
 * Lightweight fetch of audit summary for score / crawl status fallbacks.
 */
export async function fetchSeoAuditAnalysis(
  postId: number | string,
): Promise<SeoAuditAnalysisSummary | null> {
  try {
    const response = await fetch(`${getAPIBase()}/seo-audit/analysis/${postId}`, {
      headers: getDefaultHeaders(),
    });
    if (!response.ok) {
      await throwApiError(response, 'seo-analysis');
    }
    const data = await response.json();
    return {
      overall_score: Number(data.overall_score) || 0,
      total_issues: Number(data.total_issues) || 0,
      last_analyzed: data.last_analyzed || null,
      meta_score: data.meta_score,
      content_score: data.content_score,
      technical_score: data.technical_score,
      readability_score: data.readability_score,
      grade: data.grade,
      critical_issues: data.critical_issues,
      warning_issues: data.warning_issues,
      info_issues: data.info_issues,
    };
  } catch (error) {
    console.error('Error fetching SEO audit analysis:', error);
    return null;
  }
}

/**
 * Fetch SEO analysis data for a page
 */
export async function fetchSEOAnalysisData(
  pageId: number | string
): Promise<SEOAnalysisData> {
  try {
    const response = await fetch(`${getAPIBase()}/pages/${pageId}`, {
      headers: getDefaultHeaders(),
    });

    if (!response.ok) {
      throw new Error('Failed to fetch SEO analysis data');
    }

    const data = await response.json();

    return {
      id: data.id,
      title: data.title,
      url: data.url,
      slug: data.slug,
      score: data.score,
      issues: data.issues,
      lastAnalyzed: data.lastAnalyzed ?? null,
      contentAnalysis: data.contentAnalysis,
      technicalSEO: data.technicalSEO,
      linksAnalysis: data.linksAnalysis,
      readability: data.readability,
    };
  } catch (error) {
    console.error('Error fetching SEO analysis data:', error);

    // Fall back to the audit analysis endpoint (same data the SEO Audit list uses).
    const audit = await fetchSeoAuditAnalysis(pageId);
    if (audit) {
      return {
        id: Number(pageId),
        title: '',
        url: '',
        slug: '',
        score: audit.overall_score,
        issues: audit.total_issues,
        lastAnalyzed: audit.last_analyzed,
        contentAnalysis: {
          wordCount: 0,
          focusKeyword: '',
          keywordDensity: 0,
          keywordInTitle: false,
          keywordInDescription: false,
          keywordInContent: false,
          headings: [],
          readingTime: 0,
        },
        technicalSEO: {
          hasSchema: false,
          hasCanonical: false,
          hasOgImage: false,
          ogTags: {},
          metaRobots: { index: true, follow: true },
          inSitemap: true,
          httpsEnabled: true,
        },
        linksAnalysis: {
          internalLinks: 0,
          externalLinks: 0,
          brokenLinks: 0,
          followLinks: 0,
          nofollowLinks: 0,
        },
        readability: { score: audit.readability_score ?? 0, issues: [] },
      };
    }

    throw error;
  }
}
