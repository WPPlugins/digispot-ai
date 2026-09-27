/**
 * Content Metrics - Compact SEO Content Analysis
 *
 * Displays content analysis in a compact, scannable format
 * similar to the SEO Audit page style
 */

import React, { useState } from 'react';
import { FileText, AlertTriangle, CheckCircle, ChevronDown, ChevronRight } from 'lucide-react';
import IssueEvidencePanel from '../IssueEvidencePanel';

export interface HeadingItem {
  level: number;
  text: string;
  hasKeyword: boolean;
}

export interface ContentAnalysisData {
  wordCount: number;
  focusKeyword?: string;
  keywordDensity: number;
  keywordInTitle: boolean;
  keywordInDescription: boolean;
  keywordInContent: boolean;
  headings: HeadingItem[];
  readingTime?: number;
}

interface Props {
  data: ContentAnalysisData;
}

export const ContentMetrics: React.FC<Props> = ({ data }) => {
  const [expandedItems, setExpandedItems] = useState<Set<string>>(new Set());

  const toggleItem = (key: string) => {
    const newSet = new Set(expandedItems);
    if (newSet.has(key)) {
      newSet.delete(key);
    } else {
      newSet.add(key);
    }
    setExpandedItems(newSet);
  };

  // Calculate scores
  const wordCountScore = data.wordCount >= 300 ? 100 : data.wordCount >= 150 ? 50 : 0;
  const headingScore = data.headings.length > 0 ? 100 : 0;
  const keywordScore = data.keywordInTitle && data.keywordInDescription && data.keywordInContent ? 100 :
    data.keywordInContent ? 50 : 0;

  // Get H1 tags
  const h1Tags = data.headings.filter(h => h.level === 1);
  const hasH1 = h1Tags.length > 0;
  const h1Score = hasH1 ? 100 : 30;

  // Count headings by level
  const headingsByLevel = data.headings.reduce((acc, h) => {
    acc[`h${h.level}`] = (acc[`h${h.level}`] || 0) + 1;
    return acc;
  }, {} as Record<string, number>);

  const issues = [
    // Word Count
    {
      key: 'word-count',
      title: 'Word Count',
      status: wordCountScore === 100 ? 'success' : wordCountScore === 50 ? 'warning' : 'critical',
      score: wordCountScore,
      message: data.wordCount === 0
        ? 'No content found'
        : data.wordCount < 300
          ? `Content is too short (${data.wordCount} words). Aim for 300+ words`
          : `Content length is good (${data.wordCount} words)`,
      recommendation: data.wordCount < 300
        ? 'Add more content to your page. Search engines need text content to understand and rank your page.'
        : 'Good job! Your content length is appropriate for SEO.',
      details: {
        word_count: data.wordCount,
        min_recommended: 300,
        good_count: 1000,
        excellent_count: 1500,
        reading_time: `${Math.ceil(data.wordCount / 200)} min`
      }
    },
    // H1 Tag
    {
      key: 'h1-tag',
      title: 'H1 Tag',
      status: hasH1 ? 'success' : 'critical',
      score: h1Score,
      message: hasH1
        ? `H1 tag found: "${h1Tags[0].text}"`
        : 'No H1 tag found',
      recommendation: hasH1
        ? 'The H1 is the main heading and crucial for SEO.'
        : 'Add one H1 tag to your content. The H1 is the main heading and crucial for SEO.',
      details: {
        h1_count: h1Tags.length,
        h1_tags: h1Tags.map(h => h.text),
        has_keyword: h1Tags.some(h => h.hasKeyword)
      }
    },
    // Heading Structure
    {
      key: 'heading-structure',
      title: 'Heading Structure',
      status: headingScore === 100 ? 'success' : 'critical',
      score: headingScore,
      message: data.headings.length > 0
        ? `${data.headings.length} headings found - structure is organized`
        : 'No headings found',
      recommendation: data.headings.length > 0
        ? 'Good heading structure helps users and search engines understand your content.'
        : 'Add headings (H2, H3) to organize your content. This improves readability and SEO.',
      details: headingsByLevel
    },
    // Keyword Usage
    ...(data.focusKeyword ? [{
      key: 'keyword-usage',
      title: 'Keyword Usage',
      status: keywordScore === 100 ? 'success' : keywordScore === 50 ? 'warning' : 'critical',
      score: keywordScore,
      message: `Focus keyword "${data.focusKeyword}" ${keywordScore === 100 ? 'is well placed' : 'is poorly placed'}`,
      recommendation: keywordScore < 100
        ? `Add your focus keyword "${data.focusKeyword}" to: ${[
          !data.keywordInTitle && 'title',
          !data.keywordInDescription && 'meta description',
          !data.keywordInContent && 'content'
        ].filter(Boolean).join(', ')}. Strategic placement is crucial for SEO.`
        : 'Great keyword placement! Your focus keyword appears in key locations.',
      details: {
        keyword: data.focusKeyword,
        density: `${data.keywordDensity.toFixed(2)}%`,
        in_title: data.keywordInTitle,
        in_description: data.keywordInDescription,
        in_content: data.keywordInContent,
        in_headings: data.headings.some(h => h.hasKeyword)
      }
    }] : [])
  ];

  return (
    <div className="space-y-4">
      <h3 className="text-lg font-semibold text-gray-900 flex items-center">
        <FileText size={18} className="mr-2 text-blue-600" />
        Content ({issues.length})
      </h3>

      {issues.map((issue) => (
        <div key={issue.key} className="border border-gray-200 rounded-lg overflow-hidden">
          <div className="p-4">
            <div className="flex items-start justify-between">
              <div className="flex items-start flex-1">
                {issue.status === 'success' ? (
                  <CheckCircle className="text-green-500 mr-3 mt-0.5" size={20} />
                ) : (
                  <AlertTriangle
                    className={`mr-3 mt-0.5 ${issue.status === 'critical' ? 'text-red-500' : 'text-orange-500'
                      }`}
                    size={20}
                  />
                )}
                <div className="flex-1">
                  <h4 className="font-semibold text-gray-900 text-sm">{issue.title}</h4>
                  <p className="text-sm text-gray-700 mt-1">{issue.message}</p>

                  {issue.recommendation && (
                    <div className="mt-2 bg-blue-50 border-l-4 border-brand-400 p-3 rounded">
                      <p className="text-sm text-brand-900">
                        <strong>Recommendation:</strong> {issue.recommendation}
                      </p>
                    </div>
                  )}
                </div>
              </div>
              <div className="ml-4">
                <span
                  className={`inline-flex items-center justify-center w-12 h-12 rounded-full text-lg font-bold ${issue.status === 'success'
                    ? 'bg-green-100 text-green-700'
                    : issue.status === 'warning'
                      ? 'bg-orange-100 text-orange-700'
                      : 'bg-red-100 text-red-700'
                    }`}
                >
                  {issue.score}
                </span>
              </div>
            </div>

            {/* View Details Toggle */}
            <button
              onClick={() => toggleItem(issue.key)}
              className="mt-3 text-sm text-blue-600 hover:text-blue-700 font-medium flex items-center"
            >
              {expandedItems.has(issue.key) ? (
                <>
                  <ChevronDown size={16} className="mr-1" />
                  Hide Details
                </>
              ) : (
                <>
                  <ChevronRight size={16} className="mr-1" />
                  View Details
                </>
              )}
            </button>

            {/* Details (Collapsed) */}
            {expandedItems.has(issue.key) && (
              <IssueEvidencePanel data={issue.details} className="mt-3" />
            )}
          </div>
        </div>
      ))}

      {/* Headings List (if any) */}
      {data.headings.length > 0 && (
        <div className="border border-gray-200 rounded-lg p-4">
          <h4 className="font-semibold text-gray-900 text-sm mb-3">Page Headings</h4>
          <div className="space-y-2">
            {data.headings.map((heading, idx) => (
              <div
                key={idx}
                className="flex items-start text-sm"
                style={{ paddingLeft: `${(heading.level - 1) * 16}px` }}
              >
                <span className="inline-flex items-center justify-center w-8 h-5 rounded bg-gray-100 text-gray-700 text-xs font-bold mr-2">
                  H{heading.level}
                </span>
                <span className={`flex-1 ${heading.level === 1 ? 'font-semibold' : ''}`}>
                  {heading.text}
                </span>
                {heading.hasKeyword && (
                  <span className="ml-2 text-xs bg-green-100 text-green-700 px-2 py-0.5 rounded">
                    Keyword
                  </span>
                )}
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
};
