import React, { useState, useEffect } from 'react';
import { MapPin, Phone, Navigation, Globe, Star, TrendingUp, AlertCircle, RefreshCw } from 'lucide-react';
import * as googleApi from '../../api/googleApi';
import { AppSelect } from '../ui/app-select';

interface BusinessProfileWidgetProps {
  connected: boolean;
}

const BusinessProfileWidget: React.FC<BusinessProfileWidgetProps> = ({ connected }) => {
  const [metrics, setMetrics] = useState<googleApi.BusinessMetrics | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [window, setWindow] = useState<'today' | '7d' | '30d'>('7d');

  useEffect(() => {
    if (connected) {
      loadBusinessMetrics();
    }
  }, [connected, window]);

  const loadBusinessMetrics = async () => {
    setLoading(true);
    setError(null);

    try {
      const data = await googleApi.getBusinessMetrics(window);
      setMetrics(data);
    } catch (err: any) {
      console.error('Error loading business metrics:', err);
      setError(err.message || 'Failed to load business metrics');
    } finally {
      setLoading(false);
    }
  };

  if (!connected) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-6">
        <div className="flex items-center mb-4">
          <MapPin size={24} className="text-green-600 mr-2" />
          <h2 className="text-xl font-bold text-gray-900">Business Profile</h2>
        </div>
        <div className="bg-blue-50 border border-blue-200 rounded-lg p-6 text-center">
          <AlertCircle size={48} className="text-blue-600 mx-auto mb-4" />
          <h3 className="text-lg font-semibold text-brand-900 mb-2">Connect Your Business Profile</h3>
          <p className="text-blue-700 text-sm">
            Connect Google Business Profile to track views, calls, directions, and reviews
          </p>
        </div>
      </div>
    );
  }

  if (loading) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-6">
        <div className="flex items-center justify-center py-12">
          <RefreshCw size={32} className="animate-spin text-green-600 mr-3" />
          <span className="text-lg text-gray-600">Loading business metrics...</span>
        </div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-6">
        <div className="bg-red-50 border border-red-200 rounded-lg p-6 text-center">
          <AlertCircle size={32} className="text-red-600 mx-auto mb-3" />
          <p className="text-red-800 font-medium">{error}</p>
          <button
            onClick={loadBusinessMetrics}
            className="mt-4 inline-flex items-center px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700"
          >
            <RefreshCw size={16} className="mr-2" />
            Retry
          </button>
        </div>
      </div>
    );
  }

  if (!metrics?.connected || !metrics.metrics) {
    return (
      <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-6">
        <div className="bg-yellow-50 border border-yellow-200 rounded-lg p-6 text-center">
          <AlertCircle size={48} className="text-yellow-600 mx-auto mb-4" />
          <h3 className="text-lg font-semibold text-yellow-900 mb-2">No Business Data Yet</h3>
          <p className="text-yellow-700 text-sm">
            Your business profile is connected. Metrics will appear after the first sync.
          </p>
        </div>
      </div>
    );
  }

  const renderStars = (rating: number) => {
    return (
      <div className="flex items-center">
        {[...Array(5)].map((_, i) => (
          <Star
            key={i}
            size={16}
            className={i < Math.floor(rating) ? 'text-yellow-400 fill-yellow-400' : 'text-gray-300'}
          />
        ))}
        <span className="ml-2 text-sm font-semibold text-gray-900">{rating.toFixed(1)}</span>
      </div>
    );
  };

  return (
    <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200">
      <div className="p-6">
        {/* Header */}
        <div className="flex items-center justify-between mb-6">
          <div className="flex items-center">
            <MapPin size={24} className="text-green-600 mr-2" />
            <div>
              <h2 className="text-xl font-bold text-gray-900">Business Profile</h2>
              <p className="text-sm text-gray-600">{metrics.location?.title || 'Your Business'}</p>
            </div>
          </div>
          <div className="flex items-center space-x-2">
            <AppSelect
              value={window}
              onChange={(v) => setWindow(v as 'today' | '7d' | '30d')}
              aria-label="Time window"
              className="w-auto min-w-[9rem]"
              options={[
                { value: 'today', label: 'Today' },
                { value: '7d', label: 'Last 7 Days' },
                { value: '30d', label: 'Last 30 Days' },
              ]}
            />
            <button
              onClick={loadBusinessMetrics}
              className="inline-flex items-center px-3 py-2 bg-green-600 text-white text-sm rounded-lg hover:bg-green-700"
            >
              <RefreshCw size={14} className="mr-1" />
              Refresh
            </button>
          </div>
        </div>

        {/* Metrics Grid */}
        <div className="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
          <div className="bg-gradient-to-br from-blue-50 to-blue-100 rounded-lg p-4 border border-blue-200">
            <div className="flex items-center justify-between mb-2">
              <TrendingUp size={20} className="text-blue-600" />
            </div>
            <p className="text-sm text-blue-700 mb-1">Profile Views</p>
            <p className="text-2xl font-bold text-brand-900">{(metrics.metrics.views ?? 0).toLocaleString()}</p>
            <p className="text-xs text-blue-600 mt-1">
              {metrics.metrics.search_views ?? 0} search, {metrics.metrics.maps_views ?? 0} maps
            </p>
          </div>

          <div className="bg-gradient-to-br from-purple-50 to-purple-100 rounded-lg p-4 border border-purple-200">
            <div className="flex items-center justify-between mb-2">
              <Phone size={20} className="text-purple-600" />
            </div>
            <p className="text-sm text-purple-700 mb-1">Phone Calls</p>
            <p className="text-2xl font-bold text-purple-900">{(metrics.metrics.phone_calls ?? 0).toLocaleString()}</p>
          </div>

          <div className="bg-gradient-to-br from-orange-50 to-orange-100 rounded-lg p-4 border border-orange-200">
            <div className="flex items-center justify-between mb-2">
              <Navigation size={20} className="text-orange-600" />
            </div>
            <p className="text-sm text-orange-700 mb-1">Directions</p>
            <p className="text-2xl font-bold text-orange-900">{(metrics.metrics.directions ?? 0).toLocaleString()}</p>
          </div>

          <div className="bg-gradient-to-br from-green-50 to-green-100 rounded-lg p-4 border border-green-200">
            <div className="flex items-center justify-between mb-2">
              <Globe size={20} className="text-green-600" />
            </div>
            <p className="text-sm text-green-700 mb-1">Website Clicks</p>
            <p className="text-2xl font-bold text-green-900">{(metrics.metrics.website_clicks ?? 0).toLocaleString()}</p>
          </div>
        </div>

        {/* Reviews Section */}
        {metrics.reputation && (
          <div className="bg-gray-50 rounded-lg p-4 border border-gray-200 mb-6">
            <h3 className="text-sm font-semibold text-gray-700 mb-3">Customer Reviews</h3>
            <div className="flex items-center justify-between mb-4">
              <div>
                {renderStars(metrics.reputation.rating)}
                <p className="text-xs text-gray-600 mt-1">
                  {metrics.reputation.review_count} total reviews
                </p>
              </div>
            </div>

            {metrics.reputation.recent_reviews && metrics.reputation.recent_reviews.length > 0 && (
              <div className="space-y-3">
                {metrics.reputation.recent_reviews.slice(0, 3).map((review, index) => (
                  <div key={index} className="bg-white rounded p-3 border border-gray-200">
                    <div className="flex items-center justify-between mb-2">
                      <span className="font-medium text-sm text-gray-900">{review.author}</span>
                      <div className="flex items-center">
                        {[...Array(5)].map((_, i) => (
                          <Star
                            key={i}
                            size={12}
                            className={i < review.rating ? 'text-yellow-400 fill-yellow-400' : 'text-gray-300'}
                          />
                        ))}
                      </div>
                    </div>
                    <p className="text-xs text-gray-600">{review.text}</p>
                    {review.reply && (
                      <div className="mt-2 pl-3 border-l-2 border-green-500">
                        <p className="text-xs text-gray-700 font-medium">Business response:</p>
                        <p className="text-xs text-gray-600">{review.reply}</p>
                      </div>
                    )}
                  </div>
                ))}
              </div>
            )}
          </div>
        )}

        {/* Top Search Queries */}
        {metrics.top_queries && metrics.top_queries.length > 0 && (
          <div className="bg-gray-50 rounded-lg p-4 border border-gray-200">
            <h3 className="text-sm font-semibold text-gray-700 mb-3">Top Search Queries</h3>
            <div className="space-y-2">
              {metrics.top_queries.slice(0, 5).map((query, index) => (
                <div key={index} className="flex items-center justify-between bg-white rounded px-3 py-2 border border-gray-200">
                  <span className="text-sm text-gray-700">{query.query}</span>
                  <span className="text-sm font-semibold text-gray-900">{(query.impressions ?? 0).toLocaleString()}</span>
                </div>
              ))}
            </div>
          </div>
        )}
      </div>
    </div>
  );
};

export default BusinessProfileWidget;
