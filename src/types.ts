export interface SiteScore {
  score: number;
  issues: number;
  checkedPages: number;
  lastUpdated?: string;
  topIssues?: {
    type: string;
    count: number;
    description: string;
  }[];
}

export interface ScoreValue {
  value: number;
  comparison?: {
    label: string;
    value: number;
  };
}

export interface ScoreDistribution {
  avg: number;
  max: number;
  min: number;
}

export interface PageAuditInsights {
  linkStrategies: {
    backlinksScore: number;
    pageLinksScore: ScoreDistribution;
  };
  crawlingInsights: {
    crawlabilityScore: ScoreDistribution;
    llmVsGooglebotScore: ScoreDistribution;
  };
  brandingAndEngagement: {
    brandScore: ScoreDistribution;
    socialMediaReadinessScore: ScoreDistribution;
  };
  contentAndMarkupQuality: {
    contentScore: ScoreDistribution;
    schemaMarkupScore: ScoreDistribution;
    urlReadabilityScore: ScoreDistribution;
  };
  performanceOptimization: {
    techStackScore: ScoreDistribution;
    performanceScore: ScoreDistribution;
    coreWebVitalsScore: ScoreDistribution;
    mobileResponsivenessScore: ScoreDistribution;
  };
  visualAndMediaOptimization: {
    imageSeoScore: ScoreDistribution;
    videoSeoScore: ScoreDistribution;
  };
  personalizationAndMarketReach: {
    localSeoScore: ScoreDistribution;
    internationalizationScore: ScoreDistribution;
  };
}

export interface CrawlSummary {
  mode: string;
  device: string;
  status: string;
  startedAt: number;
  budgetLimit: number;
  completedAt: number | null;
  pagesCrawled: number;
  discoveredUrls: number;
  discoveredSitemaps: number;
  erroredPages: number;
}

export interface AuditSummary {
  id: string;
  tenantId: string;
  projectId: string;
  seoAuditRunId: string;
  status: string;
  createdAt: string;
  updatedAt: string;
  websiteUrl: string;
  auditScore: ScoreValue;
  siteLayoutScore: ScoreValue;
  crawlSummary: CrawlSummary;
  siteAuditInsights: {
    sitemapScore: number;
    securityScore: number;
    robotsTxtScore: number;
  };
  pageAuditInsights: PageAuditInsights;
  pageScore: ScoreValue;
  warnings: {
    total: number;
    impact: {
      low: number;
      high: number;
      total: number;
      medium: number;
      critical: number | null;
    };
  };
  issueStatistics: {
    totalIssues: number;
    criticalIssues: number;
    issuesBySeverity: Record<string, number>;
    topCategories: Array<{
      category: string;
      issueCount: number;
    }>;
  };
}

export interface Page {
  id: number;
  type: string;
  title: string;
  url: string;
  slug: string;
  modified: string;
  score: number | null;
  issues: number;
  critical_issues?: number;
  post_status?: string;
  crawlStatus: {
    lastCrawl: string;
    status: "Success" | "Failed" | "Pending";
  };
}

export interface FixSuggestion {
  type: string;
  title: string;
  description: string;
  severity: 'critical' | 'major' | 'minor';
  currentValue: string;
  suggestedValue: string;
}

export interface PageMeta {
  title: string;
  description: string;
  canonical: string;
  schema: string;
  footnotes: string;
}

export interface PageDetail {
  id: number;
  type: string;
  title: string;
  url: string;
  slug: string;
  content: string;
  modified: string;
  crawlStatus: {
    lastCrawl: string;
    status: "Success" | "Failed" | "Pending";
  };
  score: number;
  issues: number;
  suggestions: FixSuggestion[];
  meta: PageMeta;
}

export interface PreviewChanges {
  title?: string;
  content?: string;
  meta?: {
    title?: string;
    description?: string;
    canonical?: string;
    schema?: string;
  };
}