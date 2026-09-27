/**
 * Content Analysis Section
 *
 * Displays comprehensive content metrics including:
 * - Word count and reading time
 * - Heading hierarchy visualization
 * - Keyword density and usage
 * - Content structure analysis
 */

import React, { useState } from 'react';
import {
  FileText,
  Hash,
  List,
  ChevronDown,
  ChevronRight,
  CheckCircle,
  XCircle,
  AlertTriangle,
  Clock
} from 'lucide-react';

export interface HeadingItem {
  level: number; // 1-6 for H1-H6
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
  paragraphCount?: number;
  averageParagraphLength?: number;
  readingTime?: number; // in minutes
}

interface ContentAnalysisSectionProps {
  data: ContentAnalysisData;
}

export const ContentAnalysisSection: React.FC<ContentAnalysisSectionProps> = ({ data }) => {
  const [isExpanded, setIsExpanded] = useState(true);

  const readingTime = data.readingTime || Math.ceil(data.wordCount / 200);

  // Count headings by level
  const headingCounts = data.headings.reduce((acc, h) => {
    acc[`h${h.level}`] = (acc[`h${h.level}`] || 0) + 1;
    return acc;
  }, {} as Record<string, number>);

  const h1Count = headingCounts['h1'] || 0;
  const hasMultipleH1 = h1Count > 1;
  const hasMissingH1 = h1Count === 0;

  return (
    <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 overflow-hidden">
      {/* Section Header */}
      <button
        onClick={() => setIsExpanded(!isExpanded)}
        className="w-full px-6 py-4 flex items-center justify-between hover:bg-gray-50 transition-colors"
      >
        <div className="flex items-center space-x-3">
          <FileText className="text-blue-600" size={20} />
          <div className="text-left">
            <h3 className="text-lg font-semibold text-gray-900">Content Analysis</h3>
            <p className="text-sm text-gray-500">Word count, headings, and keyword usage</p>
          </div>
        </div>
        <div className="flex items-center space-x-4">
          <span className="text-sm text-gray-600 hidden sm:inline">
            {data.wordCount} words · {readingTime} min read
          </span>
          {isExpanded ? (
            <ChevronDown className="text-gray-400" size={20} />
          ) : (
            <ChevronRight className="text-gray-400" size={20} />
          )}
        </div>
      </button>

      {/* Section Content */}
      {isExpanded && (
        <div className="px-6 pb-6 space-y-6 border-t border-gray-100">
          {/* Quick Stats Grid */}
          <div className="grid grid-cols-2 md:grid-cols-4 gap-4 pt-6">
            {/* Word Count */}
            <div className="bg-blue-50 rounded-lg p-4">
              <div className="flex items-center justify-between mb-1">
                <Hash className="text-blue-600" size={16} />
                <span className={`text-xs font-medium ${
                  data.wordCount >= 300 ? 'text-green-600' : 'text-orange-600'
                }`}>
                  {data.wordCount >= 300 ? 'Good' : 'Low'}
                </span>
              </div>
              <p className="text-2xl font-bold text-gray-900">{data.wordCount}</p>
              <p className="text-xs text-gray-600">Words</p>
            </div>

            {/* Reading Time */}
            <div className="bg-purple-50 rounded-lg p-4">
              <div className="flex items-center justify-between mb-1">
                <Clock className="text-purple-600" size={16} />
              </div>
              <p className="text-2xl font-bold text-gray-900">{readingTime}</p>
              <p className="text-xs text-gray-600">Min Read</p>
            </div>

            {/* Headings Count */}
            <div className="bg-green-50 rounded-lg p-4">
              <div className="flex items-center justify-between mb-1">
                <List className="text-green-600" size={16} />
                <span className={`text-xs font-medium ${
                  data.headings.length >= 3 ? 'text-green-600' : 'text-orange-600'
                }`}>
                  {data.headings.length >= 3 ? 'Good' : 'Few'}
                </span>
              </div>
              <p className="text-2xl font-bold text-gray-900">{data.headings.length}</p>
              <p className="text-xs text-gray-600">Headings</p>
            </div>

            {/* Keyword Density */}
            {data.focusKeyword && (
              <div className="bg-amber-50 rounded-lg p-4">
                <div className="flex items-center justify-between mb-1">
                  <Hash className="text-amber-600" size={16} />
                  <span className={`text-xs font-medium ${
                    data.keywordDensity >= 0.5 && data.keywordDensity <= 2.5
                      ? 'text-green-600'
                      : data.keywordDensity > 2.5
                      ? 'text-red-600'
                      : 'text-orange-600'
                  }`}>
                    {data.keywordDensity >= 0.5 && data.keywordDensity <= 2.5
                      ? 'Optimal'
                      : data.keywordDensity > 2.5
                      ? 'High'
                      : 'Low'}
                  </span>
                </div>
                <p className="text-2xl font-bold text-gray-900">{data.keywordDensity.toFixed(1)}%</p>
                <p className="text-xs text-gray-600">Keyword</p>
              </div>
            )}
          </div>

          {/* Focus Keyword Usage */}
          {data.focusKeyword && (
            <div className="border border-gray-200 rounded-lg p-4">
              <h4 className="font-semibold text-gray-900 mb-3 flex items-center">
                <Hash className="text-blue-600 mr-2" size={16} />
                Focus Keyword: <span className="ml-2 text-blue-600">"{data.focusKeyword}"</span>
              </h4>
              <div className="space-y-2">
                <div className="flex items-center justify-between py-2 border-b border-gray-100">
                  <span className="text-sm text-gray-700">In Meta Title</span>
                  <div className="flex items-center">
                    {data.keywordInTitle ? (
                      <>
                        <CheckCircle className="text-green-600 mr-2" size={16} />
                        <span className="text-sm font-medium text-green-600">Yes</span>
                      </>
                    ) : (
                      <>
                        <XCircle className="text-red-600 mr-2" size={16} />
                        <span className="text-sm font-medium text-red-600">No</span>
                      </>
                    )}
                  </div>
                </div>

                <div className="flex items-center justify-between py-2 border-b border-gray-100">
                  <span className="text-sm text-gray-700">In Meta Description</span>
                  <div className="flex items-center">
                    {data.keywordInDescription ? (
                      <>
                        <CheckCircle className="text-green-600 mr-2" size={16} />
                        <span className="text-sm font-medium text-green-600">Yes</span>
                      </>
                    ) : (
                      <>
                        <XCircle className="text-red-600 mr-2" size={16} />
                        <span className="text-sm font-medium text-red-600">No</span>
                      </>
                    )}
                  </div>
                </div>

                <div className="flex items-center justify-between py-2">
                  <span className="text-sm text-gray-700">In Content</span>
                  <div className="flex items-center">
                    {data.keywordInContent ? (
                      <>
                        <CheckCircle className="text-green-600 mr-2" size={16} />
                        <span className="text-sm font-medium text-green-600">Yes ({data.keywordDensity.toFixed(1)}%)</span>
                      </>
                    ) : (
                      <>
                        <XCircle className="text-red-600 mr-2" size={16} />
                        <span className="text-sm font-medium text-red-600">No</span>
                      </>
                    )}
                  </div>
                </div>
              </div>
            </div>
          )}

          {/* Heading Hierarchy */}
          <div className="border border-gray-200 rounded-lg p-4">
            <div className="flex items-center justify-between mb-4">
              <h4 className="font-semibold text-gray-900 flex items-center">
                <List className="text-blue-600 mr-2" size={16} />
                Heading Structure
              </h4>
              {(hasMissingH1 || hasMultipleH1) && (
                <span className="text-xs font-medium text-red-600 flex items-center">
                  <AlertTriangle className="mr-1" size={14} />
                  {hasMissingH1 ? 'Missing H1' : 'Multiple H1s'}
                </span>
              )}
            </div>

            {data.headings.length === 0 ? (
              <div className="text-center py-6 text-gray-500">
                <List className="mx-auto mb-2 text-gray-400" size={32} />
                <p className="text-sm">No headings found in content</p>
              </div>
            ) : (
              <div className="space-y-1 max-h-96 overflow-y-auto">
                {data.headings.map((heading, index) => (
                  <div
                    key={index}
                    className={`flex items-start py-2 px-3 rounded transition-colors ${
                      heading.level === 1
                        ? 'bg-blue-50 border-l-4 border-brand-500'
                        : 'hover:bg-gray-50'
                    }`}
                    style={{ paddingLeft: `${(heading.level - 1) * 16 + 12}px` }}
                  >
                    <span className={`inline-flex items-center justify-center w-8 h-6 rounded text-xs font-bold mr-3 flex-shrink-0 ${
                      heading.level === 1
                        ? 'bg-blue-600 text-white'
                        : heading.level === 2
                        ? 'bg-blue-500 text-white'
                        : heading.level === 3
                        ? 'bg-blue-400 text-white'
                        : 'bg-gray-300 text-gray-700'
                    }`}>
                      H{heading.level}
                    </span>
                    <span className="text-sm text-gray-900 flex-1 break-words">
                      {heading.text}
                    </span>
                    {heading.hasKeyword && data.focusKeyword && (
                      <span className="ml-2 text-xs bg-green-100 text-green-700 px-2 py-0.5 rounded flex-shrink-0">
                        Keyword
                      </span>
                    )}
                  </div>
                ))}
              </div>
            )}

            {/* Heading Distribution */}
            {data.headings.length > 0 && (
              <div className="mt-4 pt-4 border-t border-gray-200">
                <p className="text-xs text-gray-600 mb-2">Heading Distribution:</p>
                <div className="flex flex-wrap gap-2">
                  {[1, 2, 3, 4, 5, 6].map(level => {
                    const count = headingCounts[`h${level}`] || 0;
                    return count > 0 ? (
                      <span
                        key={level}
                        className="inline-flex items-center px-2 py-1 rounded-full text-xs font-medium bg-gray-100 text-gray-700"
                      >
                        H{level}: {count}
                      </span>
                    ) : null;
                  })}
                </div>
              </div>
            )}
          </div>

          {/* Content Recommendations */}
          {(data.wordCount < 300 || hasMissingH1 || hasMultipleH1 ||
            (data.focusKeyword && data.keywordDensity < 0.5)) && (
            <div className="bg-amber-50 border border-amber-200 rounded-lg p-4">
              <h4 className="font-semibold text-amber-900 mb-2 flex items-center">
                <AlertTriangle className="mr-2" size={16} />
                Content Recommendations
              </h4>
              <ul className="space-y-2 text-sm text-amber-800">
                {data.wordCount < 300 && (
                  <li className="flex items-start">
                    <span className="mr-2">•</span>
                    <span>Add more content. Aim for at least 300 words for better SEO.</span>
                  </li>
                )}
                {hasMissingH1 && (
                  <li className="flex items-start">
                    <span className="mr-2">•</span>
                    <span>Add an H1 heading to clearly define your page topic.</span>
                  </li>
                )}
                {hasMultipleH1 && (
                  <li className="flex items-start">
                    <span className="mr-2">•</span>
                    <span>Use only one H1 heading per page. Convert additional H1s to H2 or H3.</span>
                  </li>
                )}
                {data.focusKeyword && data.keywordDensity < 0.5 && (
                  <li className="flex items-start">
                    <span className="mr-2">•</span>
                    <span>Include your focus keyword "{data.focusKeyword}" more naturally in your content.</span>
                  </li>
                )}
              </ul>
            </div>
          )}
        </div>
      )}
    </div>
  );
};
