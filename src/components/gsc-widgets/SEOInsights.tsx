import React, { useState, useEffect } from 'react';
import { TrendingUp, TrendingDown, Target, Lightbulb, AlertCircle, RefreshCw, ExternalLink, ArrowUp, ArrowDown } from 'lucide-react';
import * as googleApi from '../../api/googleApi';
import type { TimePeriod } from '../TimePeriodSelector';

type InsightTab = 'trending' | 'low-hanging' | 'position';

interface SEOInsightsProps {
  window?: TimePeriod;
}

const SEOInsights: React.FC<SEOInsightsProps> = ({ window = '30d' }) => {
  const [activeTab, setActiveTab] = useState<InsightTab>('low-hanging');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [trending, setTrending] = useState<googleApi.TrendingPagesResponse>({ winners: [], losers: [] });
  const [lowHanging, setLowHanging] = useState<googleApi.LowHangingFruitOpportunity[]>([]);
  const [positionOpp, setPositionOpp] = useState<googleApi.PositionOpportunity[]>([]);

  useEffect(() => {
    loadAllInsights();
  }, [window]);

  const loadAllInsights = async () => {
    try {
      setLoading(true);
      setError(null);

      const [trendingData, lowHangingData, positionData] = await Promise.all([
        googleApi.getGSCTrendingPages(5, window),
        googleApi.getGSCLowHangingFruit(10, window),
        googleApi.getGSCPositionOpportunities(10, window)
      ]);

      setTrending(trendingData);
      setLowHanging(lowHangingData.opportunities);
      setPositionOpp(positionData.opportunities);
    } catch (err: any) {
      setError(err.message || 'Failed to load insights');
    } finally {
      setLoading(false);
    }
  };

  if (loading) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-6">
        <div className="flex items-center justify-center h-48">
          <RefreshCw className="animate-spin text-blue-600 mr-2" size={24} />
          <span className="text-gray-600">Loading SEO insights...</span>
        </div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-6">
        <div className="flex items-center text-red-600">
          <AlertCircle size={20} className="mr-2" />
          <span>{error}</span>
        </div>
      </div>
    );
  }

  return (
    <div className="bg-white rounded-lg border border-gray-200">
      {/* Header */}
      <div className="p-4 border-b border-gray-200">
        <div className="flex items-center justify-between">
          <div className="flex items-center">
            <Lightbulb size={20} className="text-yellow-600 mr-2" />
            <h3 className="text-base font-semibold text-gray-900">SEO Insights & Opportunities</h3>
            <span className="ml-2 text-xs text-gray-500">Last {parseInt(window, 10)} days</span>
          </div>
          <button
            onClick={loadAllInsights}
            className="text-xs text-blue-600 hover:text-blue-700 flex items-center"
          >
            <RefreshCw size={14} className="mr-1" />
            Refresh
          </button>
        </div>
      </div>

      {/* Tabs */}
      <div className="flex border-b border-gray-200">
        <button
          onClick={() => setActiveTab('low-hanging')}
          className={`flex-1 px-4 py-3 text-sm font-medium transition-colors ${
            activeTab === 'low-hanging'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <Target size={16} className="inline mr-1.5" />
          Low-Hanging Fruit ({lowHanging.length})
        </button>
        <button
          onClick={() => setActiveTab('position')}
          className={`flex-1 px-4 py-3 text-sm font-medium transition-colors ${
            activeTab === 'position'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <TrendingUp size={16} className="inline mr-1.5" />
          Position Opportunities ({positionOpp.length})
        </button>
        <button
          onClick={() => setActiveTab('trending')}
          className={`flex-1 px-4 py-3 text-sm font-medium transition-colors ${
            activeTab === 'trending'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <TrendingDown size={16} className="inline mr-1.5" />
          Trending Pages
        </button>
      </div>

      {/* Tab Content */}
      <div className="p-4">
        {/* Low-Hanging Fruit */}
        {activeTab === 'low-hanging' && (
          <div>
            <p className="text-sm text-gray-600 mb-4">
              Pages with high impressions but low CTR. Improve titles and meta descriptions for quick wins.
            </p>
            {lowHanging.length === 0 ? (
              <div className="text-center py-8 text-gray-500">No opportunities found</div>
            ) : (
              <div className="space-y-2">
                {lowHanging.slice(0, 5).map((opp, idx) => (
                  <div key={idx} className="border border-gray-100 rounded-lg p-3 hover:border-gray-200 transition-colors">
                    <div className="flex items-start justify-between">
                      <div className="flex-1">
                        <a
                          href={opp.url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="text-sm font-medium text-blue-600 hover:text-blue-800 flex items-center"
                        >
                          {opp.title || opp.url}
                          <ExternalLink size={12} className="ml-1" />
                        </a>
                        <div className="flex items-center gap-4 mt-2 text-xs text-gray-600">
                          <span>{(opp.impressions ?? 0).toLocaleString()} impressions</span>
                          <span className="text-red-600 font-medium">{opp.ctr}% CTR</span>
                          <span>Pos: {opp.position}</span>
                        </div>
                      </div>
                      <div className="text-right ml-4">
                        <div className="text-lg font-bold text-green-600">+{opp.potential_gain}</div>
                        <div className="text-xs text-gray-500">potential clicks</div>
                      </div>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>
        )}

        {/* Position Opportunities */}
        {activeTab === 'position' && (
          <div>
            <p className="text-sm text-gray-600 mb-4">
              Pages ranking 4-20. Push these to top 3 positions for maximum traffic impact.
            </p>
            {positionOpp.length === 0 ? (
              <div className="text-center py-8 text-gray-500">No opportunities found</div>
            ) : (
              <div className="space-y-2">
                {positionOpp.slice(0, 5).map((opp, idx) => (
                  <div key={idx} className="border border-gray-100 rounded-lg p-3 hover:border-gray-200 transition-colors">
                    <div className="flex items-start justify-between">
                      <div className="flex-1">
                        <a
                          href={opp.url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="text-sm font-medium text-blue-600 hover:text-blue-800 flex items-center"
                        >
                          {opp.title || opp.url}
                          <ExternalLink size={12} className="ml-1" />
                        </a>
                        {opp.top_keyword && (
                          <div className="text-xs text-gray-500 mt-1">
                            Top keyword: <span className="font-medium">{opp.top_keyword}</span>
                          </div>
                        )}
                        <div className="flex items-center gap-4 mt-2 text-xs text-gray-600">
                          <span className="bg-orange-100 text-orange-800 px-2 py-0.5 rounded">
                            Pos: {opp.position}
                          </span>
                          <span>{(opp.impressions ?? 0).toLocaleString()} impressions</span>
                          <span>{opp.clicks} clicks</span>
                        </div>
                      </div>
                      <div className="text-right ml-4">
                        <div className="text-lg font-bold text-green-600">+{opp.potential_gain}</div>
                        <div className="text-xs text-gray-500">if position ≤ 3</div>
                      </div>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>
        )}

        {/* Trending Pages */}
        {activeTab === 'trending' && (
          <div>
            <div className="grid grid-cols-2 gap-4">
              {/* Winners */}
              <div>
                <h4 className="text-sm font-semibold text-green-700 mb-3 flex items-center">
                  <TrendingUp size={16} className="mr-1" />
                  Top Gainers
                </h4>
                {trending.winners.length === 0 ? (
                  <div className="text-center py-4 text-gray-500 text-sm">No data yet</div>
                ) : (
                  <div className="space-y-2">
                    {trending.winners.map((page, idx) => (
                      <div key={idx} className="border border-green-100 rounded-lg p-2 bg-green-50">
                        <a
                          href={page.url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="text-xs font-medium text-blue-600 hover:text-blue-800 flex items-center"
                        >
                          {page.title || page.url}
                          <ExternalLink size={10} className="ml-1" />
                        </a>
                        <div className="flex items-center justify-between mt-1">
                          <span className="text-xs text-gray-600">{page.current_clicks} clicks</span>
                          <span className="text-xs font-bold text-green-700 flex items-center">
                            <ArrowUp size={12} />
                            {page.change_percent > 0 ? '+' : ''}{page.change_percent}%
                          </span>
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </div>

              {/* Losers */}
              <div>
                <h4 className="text-sm font-semibold text-red-700 mb-3 flex items-center">
                  <TrendingDown size={16} className="mr-1" />
                  Top Decliners
                </h4>
                {trending.losers.length === 0 ? (
                  <div className="text-center py-4 text-gray-500 text-sm">No data yet</div>
                ) : (
                  <div className="space-y-2">
                    {trending.losers.map((page, idx) => (
                      <div key={idx} className="border border-red-100 rounded-lg p-2 bg-red-50">
                        <a
                          href={page.url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="text-xs font-medium text-blue-600 hover:text-blue-800 flex items-center"
                        >
                          {page.title || page.url}
                          <ExternalLink size={10} className="ml-1" />
                        </a>
                        <div className="flex items-center justify-between mt-1">
                          <span className="text-xs text-gray-600">{page.current_clicks} clicks</span>
                          <span className="text-xs font-bold text-red-700 flex items-center">
                            <ArrowDown size={12} />
                            {page.change_percent}%
                          </span>
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </div>
            </div>
          </div>
        )}
      </div>
    </div>
  );
};

export default SEOInsights;
