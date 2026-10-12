import { __, _x, _nx, sprintf } from '@wordpress/i18n';
import React, { useState, useEffect } from 'react';
import { TrendingUp, TrendingDown, Target, Lightbulb, AlertCircle, RefreshCw, ExternalLink, ArrowUp, ArrowDown, Zap, Split } from 'lucide-react';
import { getCloudStatus } from '../../api/cloudAPI';
import OpportunityScoreTable from './OpportunityScoreTable';
import CannibalizationPanel from './CannibalizationPanel';
import DecayPanel from './DecayPanel';
import * as googleApi from '../../api/googleApi';
import type { TimePeriod } from '../TimePeriodSelector';
import { interpolate } from '../../lib/i18n';

type InsightTab = 'opportunity' | 'cannibalization' | 'decay' | 'trending' | 'low-hanging' | 'position';

interface SEOInsightsProps {
  window?: TimePeriod;
}

const SEOInsights: React.FC<SEOInsightsProps> = ({ window = '30d' }) => {
  const [activeTab, setActiveTab] = useState<InsightTab>('opportunity');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [trending, setTrending] = useState<googleApi.TrendingPagesResponse>({ winners: [], losers: [] });
  const [lowHanging, setLowHanging] = useState<googleApi.LowHangingFruitOpportunity[]>([]);
  const [positionOpp, setPositionOpp] = useState<googleApi.PositionOpportunity[]>([]);
  const [opportunity, setOpportunity] = useState<googleApi.OpportunityScoreRow[]>([]);
  const [cannibalization, setCannibalization] = useState<googleApi.CannibalizationRow[]>([]);
  const [decay, setDecay] = useState<googleApi.DecayingPage[]>([]);
  const [digispotConnected, setDigispotConnected] = useState(false);

  useEffect(() => {
    loadAllInsights();
  }, [window]);

  const loadAllInsights = async () => {
    try {
      setLoading(true);
      setError(null);

      const [trendingData, lowHangingData, positionData, opportunityData, cannibalData, cloud] = await Promise.all([
        googleApi.getGSCTrendingPages(5, window),
        googleApi.getGSCLowHangingFruit(10, window),
        googleApi.getGSCPositionOpportunities(10, window),
        googleApi.getGSCOpportunityScore(50, window).catch(() => ({ opportunities: [], total: 0, window })),
        googleApi.getGSCCannibalization(50, window).catch(() => ({ queries: [], total: 0 })),
        getCloudStatus().catch(() => null),
      ]);
      googleApi.getGSCDecay(20, window).then((d) => setDecay(d.pages || [])).catch(() => setDecay([]));

      setTrending(trendingData);
      setLowHanging(lowHangingData.opportunities);
      setPositionOpp(positionData.opportunities);
      setOpportunity(opportunityData.opportunities || []);
      setCannibalization(cannibalData.queries || []);
      setDigispotConnected(!!cloud?.connected);
    } catch (err: any) {
      setError(err.message || __('Failed to load insights', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  if (loading) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card p-6">
        <div className="flex items-center justify-center h-48">
          <RefreshCw className="animate-spin text-blue-600 mr-2" size={24} />
          <span className="text-gray-600">{__('Loading SEO insights...', 'digispot-ai')}</span>
        </div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card p-6">
        <div className="flex items-center text-red-600">
          <AlertCircle size={20} className="mr-2" />
          <span>{error}</span>
        </div>
      </div>
    );
  }

  return (
    <div className="bg-white rounded-card border border-gray-200 shadow-card">
      {/* Header */}
      <div className="p-4 border-b border-gray-200">
        <div className="flex items-center justify-between">
          <div className="flex items-center">
            <Lightbulb size={20} className="text-yellow-600 mr-2" />
            <h3 className="text-base font-semibold text-gray-900">{__('SEO Insights & Opportunities', 'digispot-ai')}</h3>
            <span className="ml-2 text-xs text-gray-500">{sprintf(_x('Last %s days', '%s: number of days', 'digispot-ai'), parseInt(window, 10))}</span>
          </div>
          <button
            onClick={loadAllInsights}
            className="text-xs text-blue-600 hover:text-blue-700 flex items-center"
          >
            <RefreshCw size={14} className="mr-1" />
            {__('Refresh', 'digispot-ai')}
          </button>
        </div>
      </div>

      {/* Tabs */}
      <div className="flex overflow-x-auto border-b border-gray-200 px-2">
        <button
          onClick={() => setActiveTab('opportunity')}
          className={`flex shrink-0 items-center whitespace-nowrap px-3 py-2.5 text-sm font-medium transition-colors ${
            activeTab === 'opportunity'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <Zap size={16} className="inline mr-1.5" />
          {__('Opportunities', 'digispot-ai')} <Count n={opportunity.length} />
        </button>
        <button
          onClick={() => setActiveTab('cannibalization')}
          className={`flex shrink-0 items-center whitespace-nowrap px-3 py-2.5 text-sm font-medium transition-colors ${
            activeTab === 'cannibalization'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <Split size={16} className="inline mr-1.5" />
          {__('Cannibalization', 'digispot-ai')} <Count n={cannibalization.length} />
        </button>
        <button
          onClick={() => setActiveTab('decay')}
          className={`flex shrink-0 items-center whitespace-nowrap px-3 py-2.5 text-sm font-medium transition-colors ${
            activeTab === 'decay'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <TrendingDown size={16} className="inline mr-1.5" />
          {__('Losing traffic', 'digispot-ai')} <Count n={decay.length} />
        </button>
        <button
          onClick={() => setActiveTab('low-hanging')}
          className={`flex shrink-0 items-center whitespace-nowrap px-3 py-2.5 text-sm font-medium transition-colors ${
            activeTab === 'low-hanging'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <Target size={16} className="inline mr-1.5" />
          {__('Quick wins', 'digispot-ai')} <Count n={lowHanging.length} />
        </button>
        <button
          onClick={() => setActiveTab('position')}
          className={`flex shrink-0 items-center whitespace-nowrap px-3 py-2.5 text-sm font-medium transition-colors ${
            activeTab === 'position'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <TrendingUp size={16} className="inline mr-1.5" />
          {__('Near page 1', 'digispot-ai')} <Count n={positionOpp.length} />
        </button>
        <button
          onClick={() => setActiveTab('trending')}
          className={`flex shrink-0 items-center whitespace-nowrap px-3 py-2.5 text-sm font-medium transition-colors ${
            activeTab === 'trending'
              ? 'text-blue-600 border-b-2 border-blue-600'
              : 'text-gray-600 hover:text-gray-900'
          }`}
        >
          <TrendingDown size={16} className="inline mr-1.5" />
          {__('Trending', 'digispot-ai')}
        </button>
      </div>

      {/* Tab Content */}
      <div className="p-4">
        {/* Opportunity score (P3-01) */}
        {activeTab === 'opportunity' && (
          <OpportunityScoreTable rows={opportunity} digispotConnected={digispotConnected} />
        )}

        {/* Cannibalization (P3-02) */}
        {activeTab === 'cannibalization' && (
          <CannibalizationPanel rows={cannibalization} onChanged={loadAllInsights} />
        )}

        {/* Content decay (P3-03) */}
        {activeTab === 'decay' && <DecayPanel rows={decay} />}

        {/* Low-Hanging Fruit */}
        {activeTab === 'low-hanging' && (
          <div>
            <p className="text-sm text-gray-600 mb-4">
              {__('Pages with high impressions but low CTR. Improve titles and meta descriptions for quick wins.', 'digispot-ai')}
            </p>
            {lowHanging.length === 0 ? (
              <div className="text-center py-8 text-gray-500">{__('No opportunities found', 'digispot-ai')}</div>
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
                          <span>{sprintf(_x('%s impressions', '%s: impressions', 'digispot-ai'), (opp.impressions ?? 0).toLocaleString())}</span>
                          <span className="text-red-600 font-medium">{sprintf(_x('%s%% CTR', '%s: ctr', 'digispot-ai'), opp.ctr)}</span>
                          <span>{sprintf(_x('Pos: %s', '%s: position', 'digispot-ai'), opp.position)}</span>
                        </div>
                      </div>
                      <div className="text-right ml-4">
                        <div className="text-lg font-bold text-green-600">+{opp.potential_gain}</div>
                        <div className="text-xs text-gray-500">{__('potential clicks', 'digispot-ai')}</div>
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
              {__('Pages ranking 4-20. Push these to top 3 positions for maximum traffic impact.', 'digispot-ai')}
            </p>
            {positionOpp.length === 0 ? (
              <div className="text-center py-8 text-gray-500">{__('No opportunities found', 'digispot-ai')}</div>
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
                            {interpolate(sprintf(_x('Top keyword: <span>%s</span>', '%s: top keyword', 'digispot-ai'), opp.top_keyword), { span: (c) => <span className="font-medium">{c}</span> })}
                          </div>
                        )}
                        <div className="flex items-center gap-4 mt-2 text-xs text-gray-600">
                          <span className="bg-orange-100 text-orange-800 px-2 py-0.5 rounded">
                            {sprintf(_x('Pos: %s', '%s: position', 'digispot-ai'), opp.position)}
                          </span>
                          <span>{sprintf(_x('%s impressions', '%s: impressions', 'digispot-ai'), (opp.impressions ?? 0).toLocaleString())}</span>
                          <span>{sprintf(_nx('%s click', '%s clicks', opp.clicks, '%s: number of clicks', 'digispot-ai'), opp.clicks)}</span>
                        </div>
                      </div>
                      <div className="text-right ml-4">
                        <div className="text-lg font-bold text-green-600">+{opp.potential_gain}</div>
                        <div className="text-xs text-gray-500">{__('if position ≤ 3', 'digispot-ai')}</div>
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
                  {__('Top Gainers', 'digispot-ai')}
                </h4>
                {trending.winners.length === 0 ? (
                  <div className="text-center py-4 text-gray-500 text-sm">{__('No data yet', 'digispot-ai')}</div>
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
                          <span className="text-xs text-gray-600">{sprintf(_nx('%s click', '%s clicks', page.current_clicks, '%s: number of clicks', 'digispot-ai'), page.current_clicks)}</span>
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
                  {__('Top Decliners', 'digispot-ai')}
                </h4>
                {trending.losers.length === 0 ? (
                  <div className="text-center py-4 text-gray-500 text-sm">{__('No data yet', 'digispot-ai')}</div>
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
                          <span className="text-xs text-gray-600">{sprintf(_nx('%s click', '%s clicks', page.current_clicks, '%s: number of clicks', 'digispot-ai'), page.current_clicks)}</span>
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

/** Small count pill for an insight tab. */
function Count({ n }: { n: number }) {
  return <span className="ml-1.5 rounded-full bg-gray-100 px-1.5 text-2xs font-semibold text-gray-600">{n}</span>;
}

export default SEOInsights;
