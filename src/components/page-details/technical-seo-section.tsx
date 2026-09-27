/**
 * Technical SEO Section
 *
 * Displays technical SEO elements including:
 * - Schema markup (JSON-LD)
 * - Canonical URL
 * - Open Graph tags
 * - Meta robots
 * - XML sitemap status
 */

import React, { useState } from 'react';
import {
  Code,
  Link as LinkIcon,
  Share2,
  Search,
  FileCode,
  ChevronDown,
  ChevronRight,
  CheckCircle,
  XCircle,
  Copy,
  Check
} from 'lucide-react';

export interface TechnicalSEOData {
  hasSchema: boolean;
  schemaMarkup?: string; // JSON-LD string
  hasCanonical: boolean;
  canonicalUrl?: string;
  hasOgImage: boolean;
  ogTags?: {
    title?: string;
    description?: string;
    image?: string;
    type?: string;
    url?: string;
  };
  metaRobots?: {
    index: boolean;
    follow: boolean;
    archive?: boolean;
  };
  inSitemap: boolean;
  httpsEnabled: boolean;
}

interface TechnicalSEOSectionProps {
  data: TechnicalSEOData;
}

export const TechnicalSEOSection: React.FC<TechnicalSEOSectionProps> = ({ data }) => {
  const [isExpanded, setIsExpanded] = useState(false);
  const [copiedSchema, setCopiedSchema] = useState(false);

  const handleCopySchema = () => {
    if (data.schemaMarkup) {
      navigator.clipboard.writeText(data.schemaMarkup);
      setCopiedSchema(true);
      setTimeout(() => setCopiedSchema(false), 2000);
    }
  };

  // Format schema markup for display
  const formattedSchema = data.schemaMarkup
    ? JSON.stringify(JSON.parse(data.schemaMarkup), null, 2)
    : null;

  const issuesCount =
    (!data.hasSchema ? 1 : 0) +
    (!data.hasCanonical ? 1 : 0) +
    (!data.hasOgImage ? 1 : 0) +
    (!data.inSitemap ? 1 : 0) +
    (!data.httpsEnabled ? 1 : 0) +
    (!data.metaRobots?.index ? 1 : 0);

  return (
    <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 overflow-hidden">
      {/* Section Header */}
      <button
        onClick={() => setIsExpanded(!isExpanded)}
        className="w-full px-6 py-4 flex items-center justify-between hover:bg-gray-50 transition-colors"
      >
        <div className="flex items-center space-x-3">
          <Code className="text-purple-600" size={20} />
          <div className="text-left">
            <h3 className="text-lg font-semibold text-gray-900">Technical SEO</h3>
            <p className="text-sm text-gray-500">Schema, canonical, meta tags, and indexing</p>
          </div>
        </div>
        <div className="flex items-center space-x-4">
          {issuesCount > 0 && (
            <span className="text-sm text-orange-600 font-medium hidden sm:inline">
              {issuesCount} {issuesCount === 1 ? 'issue' : 'issues'}
            </span>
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
          {/* Quick Status Grid */}
          <div className="grid grid-cols-2 md:grid-cols-3 gap-3 pt-6">
            {/* Schema Markup */}
            <div className={`rounded-lg p-3 border-2 ${
              data.hasSchema
                ? 'bg-green-50 border-green-200'
                : 'bg-red-50 border-red-200'
            }`}>
              <div className="flex items-center justify-between mb-1">
                <FileCode size={16} className={data.hasSchema ? 'text-green-600' : 'text-red-600'} />
                {data.hasSchema ? (
                  <CheckCircle size={14} className="text-green-600" />
                ) : (
                  <XCircle size={14} className="text-red-600" />
                )}
              </div>
              <p className="text-xs font-medium text-gray-900">Schema</p>
            </div>

            {/* Canonical */}
            <div className={`rounded-lg p-3 border-2 ${
              data.hasCanonical
                ? 'bg-green-50 border-green-200'
                : 'bg-red-50 border-red-200'
            }`}>
              <div className="flex items-center justify-between mb-1">
                <LinkIcon size={16} className={data.hasCanonical ? 'text-green-600' : 'text-red-600'} />
                {data.hasCanonical ? (
                  <CheckCircle size={14} className="text-green-600" />
                ) : (
                  <XCircle size={14} className="text-red-600" />
                )}
              </div>
              <p className="text-xs font-medium text-gray-900">Canonical</p>
            </div>

            {/* Open Graph */}
            <div className={`rounded-lg p-3 border-2 ${
              data.hasOgImage
                ? 'bg-green-50 border-green-200'
                : 'bg-red-50 border-red-200'
            }`}>
              <div className="flex items-center justify-between mb-1">
                <Share2 size={16} className={data.hasOgImage ? 'text-green-600' : 'text-red-600'} />
                {data.hasOgImage ? (
                  <CheckCircle size={14} className="text-green-600" />
                ) : (
                  <XCircle size={14} className="text-red-600" />
                )}
              </div>
              <p className="text-xs font-medium text-gray-900">OG Image</p>
            </div>

            {/* Indexing */}
            <div className={`rounded-lg p-3 border-2 ${
              data.metaRobots?.index
                ? 'bg-green-50 border-green-200'
                : 'bg-orange-50 border-orange-200'
            }`}>
              <div className="flex items-center justify-between mb-1">
                <Search size={16} className={data.metaRobots?.index ? 'text-green-600' : 'text-orange-600'} />
                {data.metaRobots?.index ? (
                  <CheckCircle size={14} className="text-green-600" />
                ) : (
                  <XCircle size={14} className="text-orange-600" />
                )}
              </div>
              <p className="text-xs font-medium text-gray-900">Indexable</p>
            </div>

            {/* HTTPS */}
            <div className={`rounded-lg p-3 border-2 ${
              data.httpsEnabled
                ? 'bg-green-50 border-green-200'
                : 'bg-red-50 border-red-200'
            }`}>
              <div className="flex items-center justify-between mb-1">
                <span className="text-xs font-bold text-gray-700">🔒</span>
                {data.httpsEnabled ? (
                  <CheckCircle size={14} className="text-green-600" />
                ) : (
                  <XCircle size={14} className="text-red-600" />
                )}
              </div>
              <p className="text-xs font-medium text-gray-900">HTTPS</p>
            </div>

            {/* Sitemap */}
            <div className={`rounded-lg p-3 border-2 ${
              data.inSitemap
                ? 'bg-green-50 border-green-200'
                : 'bg-orange-50 border-orange-200'
            }`}>
              <div className="flex items-center justify-between mb-1">
                <FileCode size={16} className={data.inSitemap ? 'text-green-600' : 'text-orange-600'} />
                {data.inSitemap ? (
                  <CheckCircle size={14} className="text-green-600" />
                ) : (
                  <XCircle size={14} className="text-orange-600" />
                )}
              </div>
              <p className="text-xs font-medium text-gray-900">Sitemap</p>
            </div>
          </div>

          {/* Schema Markup Detail */}
          {data.hasSchema && formattedSchema && (
            <div className="border border-gray-200 rounded-lg overflow-hidden">
              <div className="bg-gray-50 px-4 py-3 flex items-center justify-between border-b border-gray-200">
                <h4 className="font-semibold text-sm text-gray-900 flex items-center">
                  <FileCode className="mr-2 text-purple-600" size={16} />
                  Schema Markup (JSON-LD)
                </h4>
                <button
                  onClick={handleCopySchema}
                  className="flex items-center space-x-1 text-xs font-medium text-blue-600 hover:text-blue-700 transition-colors"
                >
                  {copiedSchema ? (
                    <>
                      <Check size={14} />
                      <span>Copied!</span>
                    </>
                  ) : (
                    <>
                      <Copy size={14} />
                      <span>Copy</span>
                    </>
                  )}
                </button>
              </div>
              <pre className="bg-gray-900 text-green-400 p-4 text-xs overflow-x-auto max-h-96 overflow-y-auto font-mono">
                {formattedSchema}
              </pre>
            </div>
          )}

          {/* Canonical URL */}
          {data.canonicalUrl && (
            <div className="border border-gray-200 rounded-lg p-4">
              <h4 className="font-semibold text-sm text-gray-900 mb-2 flex items-center">
                <LinkIcon className="mr-2 text-purple-600" size={16} />
                Canonical URL
              </h4>
              <div className="bg-gray-50 rounded px-3 py-2 break-all">
                <code className="text-xs text-blue-600">{data.canonicalUrl}</code>
              </div>
            </div>
          )}

          {/* Open Graph Tags */}
          {data.ogTags && Object.keys(data.ogTags).length > 0 && (
            <div className="border border-gray-200 rounded-lg p-4">
              <h4 className="font-semibold text-sm text-gray-900 mb-3 flex items-center">
                <Share2 className="mr-2 text-purple-600" size={16} />
                Open Graph Tags
              </h4>
              <div className="space-y-2">
                {data.ogTags.title && (
                  <div>
                    <p className="text-xs text-gray-600 mb-1">og:title</p>
                    <p className="text-sm text-gray-900">{data.ogTags.title}</p>
                  </div>
                )}
                {data.ogTags.description && (
                  <div>
                    <p className="text-xs text-gray-600 mb-1">og:description</p>
                    <p className="text-sm text-gray-900">{data.ogTags.description}</p>
                  </div>
                )}
                {data.ogTags.image && (
                  <div>
                    <p className="text-xs text-gray-600 mb-1">og:image</p>
                    <div className="flex items-center space-x-2">
                      <img
                        src={data.ogTags.image}
                        alt="OG Image"
                        className="w-16 h-16 rounded object-cover border border-gray-200"
                      />
                      <code className="text-xs text-blue-600 break-all">{data.ogTags.image}</code>
                    </div>
                  </div>
                )}
                {data.ogTags.type && (
                  <div>
                    <p className="text-xs text-gray-600 mb-1">og:type</p>
                    <p className="text-sm text-gray-900">{data.ogTags.type}</p>
                  </div>
                )}
              </div>
            </div>
          )}

          {/* Meta Robots */}
          {data.metaRobots && (
            <div className="border border-gray-200 rounded-lg p-4">
              <h4 className="font-semibold text-sm text-gray-900 mb-3 flex items-center">
                <Search className="mr-2 text-purple-600" size={16} />
                Meta Robots
              </h4>
              <div className="grid grid-cols-2 gap-3">
                <div className="flex items-center justify-between py-2 px-3 bg-gray-50 rounded">
                  <span className="text-sm text-gray-700">Index</span>
                  {data.metaRobots.index ? (
                    <CheckCircle className="text-green-600" size={16} />
                  ) : (
                    <XCircle className="text-red-600" size={16} />
                  )}
                </div>
                <div className="flex items-center justify-between py-2 px-3 bg-gray-50 rounded">
                  <span className="text-sm text-gray-700">Follow</span>
                  {data.metaRobots.follow ? (
                    <CheckCircle className="text-green-600" size={16} />
                  ) : (
                    <XCircle className="text-red-600" size={16} />
                  )}
                </div>
              </div>
              <div className="mt-2 text-xs text-gray-600">
                <code className="bg-gray-100 px-2 py-1 rounded">
                  {data.metaRobots.index ? 'index' : 'noindex'}, {data.metaRobots.follow ? 'follow' : 'nofollow'}
                </code>
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
};
