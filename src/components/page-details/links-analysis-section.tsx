/**
 * Links Analysis Section
 *
 * Displays link metrics including:
 * - Internal links count and quality
 * - External links count
 * - Broken links
 * - Link distribution
 */

import React, { useState } from 'react';
import {
  Link2,
  ExternalLink,
  AlertTriangle,
  ChevronDown,
  ChevronRight,
  TrendingUp,
  TrendingDown
} from 'lucide-react';

export interface LinksAnalysisData {
  internalLinks: number;
  externalLinks: number;
  brokenLinks: number;
  followLinks: number;
  nofollowLinks: number;
  internalLinkDetails?: Array<{
    url: string;
    anchorText: string;
    isNofollow: boolean;
  }>;
  externalLinkDetails?: Array<{
    url: string;
    anchorText: string;
    isNofollow: boolean;
    domain: string;
  }>;
  brokenLinkDetails?: Array<{
    url: string;
    anchorText: string;
    statusCode?: number;
  }>;
}

interface LinksAnalysisSectionProps {
  data: LinksAnalysisData;
}

export const LinksAnalysisSection: React.FC<LinksAnalysisSectionProps> = ({ data }) => {
  const [isExpanded, setIsExpanded] = useState(false);

  const totalLinks = data.internalLinks + data.externalLinks;
  const hasIssues = data.brokenLinks > 0 || data.internalLinks < 3;

  return (
    <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 overflow-hidden">
      {/* Section Header */}
      <button
        onClick={() => setIsExpanded(!isExpanded)}
        className="w-full px-6 py-4 flex items-center justify-between hover:bg-gray-50 transition-colors"
      >
        <div className="flex items-center space-x-3">
          <Link2 className="text-indigo-600" size={20} />
          <div className="text-left">
            <h3 className="text-lg font-semibold text-gray-900">Links Analysis</h3>
            <p className="text-sm text-gray-500">Internal, external, and broken links</p>
          </div>
        </div>
        <div className="flex items-center space-x-4">
          <span className="text-sm text-gray-600 hidden sm:inline">
            {totalLinks} total links
          </span>
          {hasIssues && (
            <AlertTriangle className="text-orange-500" size={18} />
          )}
          {isExpanded ? (
            <ChevronDown className="text-gray-400" size={20} />
          ) : (
            <ChevronRight className="text-gray-400" size={20} />
          )}
        </div>
      </button>

      {/* Section Content */}
      {isExpanded && (
        <div className="px-6 pb-6 space-y-4 border-t border-gray-100">
          {/* Links Overview Grid */}
          <div className="grid grid-cols-2 md:grid-cols-4 gap-4 pt-6">
            {/* Internal Links */}
            <div className={`rounded-lg p-4 border-2 ${
              data.internalLinks >= 3
                ? 'bg-green-50 border-green-200'
                : 'bg-orange-50 border-orange-200'
            }`}>
              <div className="flex items-center justify-between mb-1">
                <Link2 className={data.internalLinks >= 3 ? 'text-green-600' : 'text-orange-600'} size={16} />
                {data.internalLinks >= 3 ? (
                  <TrendingUp className="text-green-600" size={14} />
                ) : (
                  <TrendingDown className="text-orange-600" size={14} />
                )}
              </div>
              <p className="text-2xl font-bold text-gray-900">{data.internalLinks}</p>
              <p className="text-xs text-gray-600">Internal</p>
            </div>

            {/* External Links */}
            <div className="bg-blue-50 border-2 border-blue-200 rounded-lg p-4">
              <div className="flex items-center justify-between mb-1">
                <ExternalLink className="text-blue-600" size={16} />
              </div>
              <p className="text-2xl font-bold text-gray-900">{data.externalLinks}</p>
              <p className="text-xs text-gray-600">External</p>
            </div>

            {/* Broken Links */}
            <div className={`rounded-lg p-4 border-2 ${
              data.brokenLinks === 0
                ? 'bg-green-50 border-green-200'
                : 'bg-red-50 border-red-200'
            }`}>
              <div className="flex items-center justify-between mb-1">
                <AlertTriangle className={data.brokenLinks === 0 ? 'text-green-600' : 'text-red-600'} size={16} />
              </div>
              <p className="text-2xl font-bold text-gray-900">{data.brokenLinks}</p>
              <p className="text-xs text-gray-600">Broken</p>
            </div>

            {/* Follow/Nofollow Ratio */}
            <div className="bg-purple-50 border-2 border-purple-200 rounded-lg p-4">
              <div className="flex items-center justify-between mb-1">
                <span className="text-xs font-bold text-purple-600">Follow</span>
              </div>
              <p className="text-2xl font-bold text-gray-900">{data.followLinks}</p>
              <p className="text-xs text-gray-600">
                {data.nofollowLinks} nofollow
              </p>
            </div>
          </div>

          {/* Link Quality Insights */}
          <div className="border border-gray-200 rounded-lg p-4">
            <h4 className="font-semibold text-sm text-gray-900 mb-3">Link Quality Insights</h4>
            <div className="space-y-2">
              {/* Internal Links */}
              <div className="flex items-center justify-between py-2 border-b border-gray-100">
                <span className="text-sm text-gray-700">Internal Links</span>
                <div className="flex items-center space-x-2">
                  <span className={`text-sm font-medium ${
                    data.internalLinks >= 3 ? 'text-green-600' : 'text-orange-600'
                  }`}>
                    {data.internalLinks}
                  </span>
                  <span className={`text-xs px-2 py-0.5 rounded-full ${
                    data.internalLinks >= 3
                      ? 'bg-green-100 text-green-700'
                      : 'bg-orange-100 text-orange-700'
                  }`}>
                    {data.internalLinks >= 5 ? 'Excellent' : data.internalLinks >= 3 ? 'Good' : 'Low'}
                  </span>
                </div>
              </div>

              {/* External Links */}
              <div className="flex items-center justify-between py-2 border-b border-gray-100">
                <span className="text-sm text-gray-700">External Links</span>
                <div className="flex items-center space-x-2">
                  <span className="text-sm font-medium text-gray-900">{data.externalLinks}</span>
                  <span className={`text-xs px-2 py-0.5 rounded-full ${
                    data.externalLinks <= 10
                      ? 'bg-green-100 text-green-700'
                      : 'bg-orange-100 text-orange-700'
                  }`}>
                    {data.externalLinks <= 10 ? 'Good' : 'High'}
                  </span>
                </div>
              </div>

              {/* Link Ratio */}
              <div className="flex items-center justify-between py-2">
                <span className="text-sm text-gray-700">Internal/External Ratio</span>
                <span className="text-sm font-medium text-gray-900">
                  {data.externalLinks > 0
                    ? `${(data.internalLinks / data.externalLinks).toFixed(1)}:1`
                    : 'No external links'}
                </span>
              </div>
            </div>
          </div>

          {/* Broken Links Alert */}
          {data.brokenLinks > 0 && data.brokenLinkDetails && (
            <div className="bg-red-50 border border-red-200 rounded-lg p-4">
              <h4 className="font-semibold text-sm text-red-900 mb-3 flex items-center">
                <AlertTriangle className="mr-2" size={16} />
                Broken Links Found ({data.brokenLinks})
              </h4>
              <div className="space-y-2 max-h-48 overflow-y-auto">
                {data.brokenLinkDetails.map((link, index) => (
                  <div key={index} className="bg-white rounded p-3 border border-red-200">
                    <div className="flex items-start justify-between">
                      <div className="flex-1">
                        <p className="text-sm font-medium text-gray-900 mb-1">{link.anchorText}</p>
                        <code className="text-xs text-red-600 break-all">{link.url}</code>
                      </div>
                      {link.statusCode && (
                        <span className="ml-2 text-xs font-bold text-red-600">{link.statusCode}</span>
                      )}
                    </div>
                  </div>
                ))}
              </div>
            </div>
          )}

          {/* Internal Links Detail */}
          {data.internalLinkDetails && data.internalLinkDetails.length > 0 && (
            <div className="border border-gray-200 rounded-lg overflow-hidden">
              <div className="bg-gray-50 px-4 py-3 border-b border-gray-200">
                <h4 className="font-semibold text-sm text-gray-900 flex items-center">
                  <Link2 className="mr-2 text-indigo-600" size={16} />
                  Internal Links ({data.internalLinks})
                </h4>
              </div>
              <div className="max-h-64 overflow-y-auto">
                {data.internalLinkDetails.slice(0, 10).map((link, index) => (
                  <div key={index} className="px-4 py-3 border-b border-gray-100 hover:bg-gray-50">
                    <p className="text-sm text-gray-900 mb-1">{link.anchorText}</p>
                    <div className="flex items-center space-x-2">
                      <code className="text-xs text-blue-600">{link.url}</code>
                      {link.isNofollow && (
                        <span className="text-xs bg-gray-200 text-gray-700 px-2 py-0.5 rounded">
                          nofollow
                        </span>
                      )}
                    </div>
                  </div>
                ))}
                {data.internalLinkDetails.length > 10 && (
                  <div className="px-4 py-2 bg-gray-50 text-center">
                    <span className="text-xs text-gray-600">
                      +{data.internalLinkDetails.length - 10} more links
                    </span>
                  </div>
                )}
              </div>
            </div>
          )}

          {/* Recommendations */}
          {(data.internalLinks < 3 || data.brokenLinks > 0) && (
            <div className="bg-amber-50 border border-amber-200 rounded-lg p-4">
              <h4 className="font-semibold text-amber-900 mb-2 flex items-center">
                <AlertTriangle className="mr-2" size={16} />
                Link Recommendations
              </h4>
              <ul className="space-y-2 text-sm text-amber-800">
                {data.internalLinks < 3 && (
                  <li className="flex items-start">
                    <span className="mr-2">•</span>
                    <span>Add more internal links to improve site navigation and SEO link equity distribution.</span>
                  </li>
                )}
                {data.brokenLinks > 0 && (
                  <li className="flex items-start">
                    <span className="mr-2">•</span>
                    <span>Fix or remove broken links to improve user experience and prevent SEO penalties.</span>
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
