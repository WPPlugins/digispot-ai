import React, { useState, useEffect } from 'react';
import type { TimePeriod } from '../TimePeriodSelector';
import { CheckCircle, Target, TrendingUp, TrendingDown, AlertCircle } from 'lucide-react';
import { Link } from 'react-router-dom';
import { getAPIBase, getDefaultHeaders } from '../../api/apiConfig';
import { readResponseJson } from '../../api/getApi';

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
      const response = await fetch(`${getAPIBase()}/google-services/gsc/insights?window=${window}`, {
        headers: getDefaultHeaders(),
      });

      if (!response.ok) {
        throw new Error('Failed to fetch insights');
      }

      const data = await readResponseJson<InsightsData>(response);
      setInsights(data);
    } catch (err) {
      console.error('Failed to load performance insights:', err);
      setError(err instanceof Error ? err.message : 'Failed to load insights');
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
    <div className="border border-gray-200 rounded-lg overflow-hidden">
      {/* What's Working Section */}
      {hasPositiveMetrics && (
        <div className="p-5 bg-green-50 border-b border-green-100">
          <h3 className="text-base font-semibold text-green-900 mb-3 flex items-center">
            <CheckCircle size={18} className="mr-2 text-green-600" />
            What's Working
            {/* Compared against the previous window of equal length. */}
            <span className="ml-2 text-xs font-normal text-green-700">
              Last {parseInt(window, 10)} days vs previous {parseInt(window, 10)}
            </span>
          </h3>
          <ul className="space-y-2">
            {whatsWorking.clicksIncrease > 0 && (
              <li className="flex items-start text-sm text-green-800">
                <TrendingUp size={14} className="mr-2 mt-0.5 flex-shrink-0 text-green-600" />
                <span>
                  Total clicks up <strong>{whatsWorking.clicksIncrease.toFixed(1)}%</strong>
                  {whatsWorking.clicksDelta > 0 && (
                    <> ({whatsWorking.clicksDelta.toLocaleString()} more than last period)</>
                  )}
                </span>
              </li>
            )}
            {whatsWorking.ctrImprovement > 0 && (
              <li className="flex items-start text-sm text-green-800">
                <TrendingUp size={14} className="mr-2 mt-0.5 flex-shrink-0 text-green-600" />
                <span>
                  CTR improved by <strong>{(whatsWorking.ctrImprovement * 100).toFixed(2)}%</strong>
                  {whatsWorking.ctrImprovement * 100 > 5.8 && (
                    <> (above industry average 5.8%)</>
                  )}
                </span>
              </li>
            )}
            {whatsWorking.pagesImproved > 0 && (
              <li className="flex items-start text-sm text-green-800">
                <TrendingUp size={14} className="mr-2 mt-0.5 flex-shrink-0 text-green-600" />
                <span>
                  <strong>{whatsWorking.pagesImproved} pages</strong> improved position by 2+ spots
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
            Opportunities
          </h3>
          <ul className="space-y-2">
            {opportunities.nearPageOne > 0 && (
              <li className="flex items-start text-sm text-blue-800">
                <AlertCircle size={14} className="mr-2 mt-0.5 flex-shrink-0 text-blue-600" />
                {/* Counted per query, not per page: a page ranks differently
                    for every term, so a page-level average position would call
                    a page ranking #4 and #40 "almost page 1". */}
                <span>
                  <strong>
                    {opportunities.nearPageOne} {opportunities.nearPageOne === 1 ? 'keyword' : 'keywords'}
                  </strong>{' '}
                  ranking #11-20 (almost page 1)
                </span>
              </li>
            )}
            {opportunities.lowCTRPages > 0 && (
              <li className="flex items-start text-sm text-blue-800">
                <TrendingDown size={14} className="mr-2 mt-0.5 flex-shrink-0 text-blue-600" />
                <div className="flex-1">
                  <div>
                    <strong>{opportunities.lowCTRPages} pages</strong> with high impressions but low clicks (&lt;3% CTR)
                  </div>
                  <Link
                    to="/seo-audit"
                    className="text-xs text-blue-700 hover:text-blue-800 font-medium mt-1 inline-block"
                  >
                    View Low-CTR Pages →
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
