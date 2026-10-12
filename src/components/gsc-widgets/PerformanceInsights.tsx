import React, { useState, useEffect } from 'react';
import type { TimePeriod } from '../TimePeriodSelector';
import { CheckCircle, Target, TrendingUp, TrendingDown, AlertCircle } from 'lucide-react';
import { Link } from 'react-router-dom';
import { getGscSummaryInsights } from '../../api/googleApi';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';
import { interpolate } from '../../lib/i18n';

interface InsightsData {
  whatsWorking: {
    clicksIncrease: number;
    clicksDelta: number;
    ctrImprovement: number;
    pagesImproved: number;
  };
  opportunities: {
    nearPageOne: number;
    lowCTRPages: number;
  };
}

interface PerformanceInsightsProps {
  window?: TimePeriod;
}

const PerformanceInsights: React.FC<PerformanceInsightsProps> = ({ window = '30d' }) => {
  const [insights, setInsights] = useState<InsightsData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    fetchInsights();
  }, [window]);

  const fetchInsights = async () => {
    try {
      const data = await getGscSummaryInsights<InsightsData>(window);
      setInsights(data);
    } catch (err) {
      console.error('Failed to load performance insights:', err);
      setError(err instanceof Error ? err.message : __('Failed to load insights', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  if (loading) {
    return (
      <div className="border border-gray-200 rounded-lg p-6 animate-pulse">
        <div className="h-4 bg-gray-200 rounded w-1/4 mb-4"></div>
        <div className="space-y-2">
          <div className="h-3 bg-gray-200 rounded w-3/4"></div>
          <div className="h-3 bg-gray-200 rounded w-2/3"></div>
          <div className="h-3 bg-gray-200 rounded w-1/2"></div>
        </div>
      </div>
    );
  }

  if (error || !insights) {
    return null; // Silently fail - insights are optional
  }

  const { whatsWorking, opportunities } = insights;
  const hasPositiveMetrics = whatsWorking.clicksIncrease > 0 || whatsWorking.ctrImprovement > 0 || whatsWorking.pagesImproved > 0;
  const hasOpportunities = opportunities.nearPageOne > 0 || opportunities.lowCTRPages > 0;

  if (!hasPositiveMetrics && !hasOpportunities) {
    return null; // Don't show if no insights available
  }

  return (
    // Side by side from md up (short bullet lists waste a full-width row);
    // one section alone still spans the whole card.
    <div
      className={`border border-gray-200 rounded-lg overflow-hidden grid grid-cols-1 ${
        hasPositiveMetrics && hasOpportunities ? 'md:grid-cols-2' : ''
      }`}
    >
      {/* What's Working Section */}
      {hasPositiveMetrics && (
        <div className="p-5 bg-green-50 border-b border-green-100 md:border-b-0 md:border-r">
          <h3 className="text-base font-semibold text-green-900 mb-3 flex items-center">
            <CheckCircle size={18} className="mr-2 text-green-600" />
            {__('What\'s Working', 'digispot-ai')}
            {/* Compared against the previous window of equal length. */}
            <span className="ml-2 text-xs font-normal text-green-700">
              {sprintf(_x('Last %1$s days vs previous %2$s', '%1$s: number of days, %2$s: number of days', 'digispot-ai'), parseInt(window, 10), parseInt(window, 10))}
            </span>
          </h3>
          <ul className="space-y-2">
            {whatsWorking.clicksIncrease > 0 && (
              <li className="flex items-start text-sm text-green-800">
                <TrendingUp size={14} className="mr-2 mt-0.5 flex-shrink-0 text-green-600" />
                <span>
                  {__('Total clicks up', 'digispot-ai')} <strong>{whatsWorking.clicksIncrease.toFixed(1)}%</strong>
                  {whatsWorking.clicksDelta > 0 && (
                    <> {sprintf(_x('(%s more than last period)', '%s: clicks delta', 'digispot-ai'), whatsWorking.clicksDelta.toLocaleString())}</>
                  )}
                </span>
              </li>
            )}
            {whatsWorking.ctrImprovement > 0 && (
              <li className="flex items-start text-sm text-green-800">
                <TrendingUp size={14} className="mr-2 mt-0.5 flex-shrink-0 text-green-600" />
                <span>
                  {__('CTR improved by', 'digispot-ai')} <strong>{(whatsWorking.ctrImprovement * 100).toFixed(2)}%</strong>
                  {whatsWorking.ctrImprovement * 100 > 5.8 && (
                    <> {__('(above industry average 5.8%)', 'digispot-ai')}</>
                  )}
                </span>
              </li>
            )}
            {whatsWorking.pagesImproved > 0 && (
              <li className="flex items-start text-sm text-green-800">
                <TrendingUp size={14} className="mr-2 mt-0.5 flex-shrink-0 text-green-600" />
                <span>
                  {interpolate(sprintf(_nx('<strong>%s page</strong> improved position by 2+ spots', '<strong>%s pages</strong> improved position by 2+ spots', whatsWorking.pagesImproved, '%s: number of pages', 'digispot-ai'), whatsWorking.pagesImproved), { strong: (c) => <strong>{c}</strong> })}
                </span>
              </li>
            )}
          </ul>
        </div>
      )}

      {/* Opportunities Section */}
      {hasOpportunities && (
        <div className="p-5 bg-blue-50">
          <h3 className="text-base font-semibold text-blue-900 mb-3 flex items-center">
            <Target size={18} className="mr-2 text-blue-600" />
            {__('Opportunities', 'digispot-ai')}
          </h3>
          <ul className="space-y-2">
            {opportunities.nearPageOne > 0 && (
              <li className="flex items-start text-sm text-blue-800">
                <AlertCircle size={14} className="mr-2 mt-0.5 flex-shrink-0 text-blue-600" />
                {/* Counted per query, not per page: a page ranks differently
                    for every term, so a page-level average position would call
                    a page ranking #4 and #40 "almost page 1". */}
                <span>
                  {interpolate(sprintf(_nx('<strong>%s keyword</strong> ranking #11-20 (almost page 1)', '<strong>%s keywords</strong> ranking #11-20 (almost page 1)', opportunities.nearPageOne, '%s: number of keywords', 'digispot-ai'), opportunities.nearPageOne), { strong: (c) => <strong>{c}</strong> })}
                </span>
              </li>
            )}
            {opportunities.lowCTRPages > 0 && (
              <li className="flex items-start text-sm text-blue-800">
                <TrendingDown size={14} className="mr-2 mt-0.5 flex-shrink-0 text-blue-600" />
                <div className="flex-1">
                  <div>
                    {interpolate(sprintf(_nx('<strong>%s page</strong> with high impressions but low clicks (<3%% CTR)', '<strong>%s pages</strong> with high impressions but low clicks (<3%% CTR)', opportunities.lowCTRPages, '%s: number of pages', 'digispot-ai'), opportunities.lowCTRPages), { strong: (c) => <strong>{c}</strong> })}
                  </div>
                  <Link
                    to="/seo-audit"
                    className="text-xs text-blue-700 hover:text-blue-800 font-medium mt-1 inline-block"
                  >
                    {__('View Low-CTR Pages →', 'digispot-ai')}
                  </Link>
                </div>
              </li>
            )}
          </ul>
        </div>
      )}
    </div>
  );
};

export default PerformanceInsights;
