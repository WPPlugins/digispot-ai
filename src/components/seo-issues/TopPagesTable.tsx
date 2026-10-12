import React from 'react';
import { ExternalLink, TrendingUp } from 'lucide-react';
import { TopPage } from '../../api/googleApi';
import { __, _x, sprintf } from '@wordpress/i18n';

interface TopPagesTableProps {
  pages: TopPage[];
  loading?: boolean;
}

const TopPagesTable: React.FC<TopPagesTableProps> = ({ pages, loading }) => {
  if (loading) {
    return (
      <div className="animate-pulse space-y-4">
        {[...Array(5)].map((_, i) => (
          <div key={i} className="h-16 bg-gray-200 rounded"></div>
        ))}
      </div>
    );
  }

  if (pages.length === 0) {
    return (
      <div className="text-center py-12 text-gray-500">
        <p className="text-sm">{__('No performance data available yet', 'digispot-ai')}</p>
        <p className="text-xs mt-2">{__('Data will appear after the first sync', 'digispot-ai')}</p>
      </div>
    );
  }

  const getRankBadge = (index: number) => {
    const badges = {
      0: { bg: 'bg-gradient-to-br from-yellow-400 to-yellow-500', text: '🥇', label: __('Gold', 'digispot-ai') },
      1: { bg: 'bg-gradient-to-br from-gray-300 to-gray-400', text: '🥈', label: __('Silver', 'digispot-ai') },
      2: { bg: 'bg-gradient-to-br from-orange-400 to-orange-500', text: '🥉', label: __('Bronze', 'digispot-ai') },
    };
    return badges[index as keyof typeof badges] || null;
  };

  const getPositionColor = (position: number) => {
    if (position <= 3) return 'text-green-600 bg-green-50';
    if (position <= 10) return 'text-blue-600 bg-blue-50';
    if (position <= 20) return 'text-yellow-600 bg-yellow-50';
    return 'text-red-600 bg-red-50';
  };

  return (
    <div className="space-y-3">
      {pages.map((page, index) => {
        const rankBadge = getRankBadge(index);
        const positionColor = getPositionColor(page.gsc_position_7d ?? 0);

        return (
          <div
            key={page.post_id || page.url}
            className="flex items-center p-4 bg-white border border-gray-200 rounded-card shadow-card hover:border-blue-300 hover:shadow-md transition-all"
          >
            {/* Rank Badge */}
            <div className="flex-shrink-0 mr-4">
              {rankBadge ? (
                <div
                  className={`w-10 h-10 rounded-full ${rankBadge.bg} flex items-center justify-center text-white font-bold text-lg shadow-lg`}
                  title={rankBadge.label}
                >
                  {rankBadge.text}
                </div>
              ) : (
                <div className="w-10 h-10 rounded-full bg-gradient-to-br from-blue-500 to-blue-600 flex items-center justify-center text-white font-bold text-sm">
                  {index + 1}
                </div>
              )}
            </div>

            {/* Page Info */}
            <div className="flex-1 min-w-0">
              <div className="flex items-center space-x-2 mb-1">
                <h3 className="font-semibold text-gray-900 truncate text-sm">
                  {page.url ? new URL(page.url).pathname : sprintf(_x('Post #%s', '%s: post id', 'digispot-ai'), page.post_id)}
                </h3>
                {page.url && (
                  <a
                    href={page.url}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-gray-400 hover:text-blue-600 flex-shrink-0"
                  >
                    <ExternalLink size={14} />
                  </a>
                )}
              </div>
              <div className="flex flex-wrap gap-3 text-xs">
                <div className="flex items-center">
                  <span className="inline-flex items-center px-2 py-0.5 rounded bg-blue-100 text-blue-800 font-semibold">
                    {sprintf(_x('%s clicks', '%s: gsc clicks 7d', 'digispot-ai'), page.gsc_clicks_7d?.toLocaleString() || '0')}
                  </span>
                </div>
                <div className="text-gray-600">
                  {sprintf(_x('%s sessions', '%s: ga4 sessions 7d', 'digispot-ai'), page.ga4_sessions_7d?.toLocaleString() || '0')}
                </div>
                <div className={`inline-flex items-center px-2 py-0.5 rounded font-medium ${positionColor}`}>
                  <TrendingUp size={12} className="mr-1" />
                  {sprintf(_x('#%s avg position', '%s: gsc position 7d', 'digispot-ai'), page.gsc_position_7d?.toFixed(1) || '0.0')}
                </div>
              </div>
            </div>
          </div>
        );
      })}
    </div>
  );
};

export default TopPagesTable;
