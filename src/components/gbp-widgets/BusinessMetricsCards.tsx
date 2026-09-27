import React from 'react';
import { Eye, Phone, MapPin, MousePointer, Search, Map } from 'lucide-react';

export interface BusinessMetrics {
  views: number;
  search_views: number;
  maps_views: number;
  phone_calls: number;
  directions: number;
  website_clicks: number;
}

interface BusinessMetricsCardsProps {
  metrics: BusinessMetrics | null;
  loading?: boolean;
}

const BusinessMetricsCards: React.FC<BusinessMetricsCardsProps> = ({ metrics, loading }) => {
  if (loading) {
    return (
      <div className="grid grid-cols-2 md:grid-cols-3 gap-3">
        {[...Array(6)].map((_, i) => (
          <div key={i} className="border border-gray-200 rounded-lg p-4 animate-pulse">
            <div className="h-4 bg-gray-200 rounded w-3/4 mb-3"></div>
            <div className="h-8 bg-gray-200 rounded w-1/2"></div>
          </div>
        ))}
      </div>
    );
  }

  if (!metrics) {
    return (
      <div className="border border-gray-200 rounded-lg p-8 text-center">
        <Map size={32} className="mx-auto text-gray-400 mb-2" />
        <p className="text-sm text-gray-600">No metrics available</p>
        <p className="text-xs text-gray-500 mt-1">Connect and sync to view business metrics</p>
      </div>
    );
  }

  const metricCards = [
    { label: 'Profile Views', value: metrics.views ?? 0, icon: Eye },
    { label: 'Phone Calls', value: metrics.phone_calls ?? 0, icon: Phone },
    { label: 'Directions', value: metrics.directions ?? 0, icon: MapPin },
    { label: 'Website Clicks', value: metrics.website_clicks ?? 0, icon: MousePointer },
    { label: 'Search Views', value: metrics.search_views ?? 0, icon: Search },
    { label: 'Maps Views', value: metrics.maps_views ?? 0, icon: Map },
  ];

  return (
    <div className="grid grid-cols-2 md:grid-cols-3 gap-3">
      {metricCards.filter(card => card && card.icon).map((card) => (
        <div key={card.label} className="border border-gray-200 rounded-lg p-4 hover:border-gray-300 transition-colors">
          <div className="flex items-center gap-2 mb-2">
            <card.icon size={16} className="text-gray-600" />
            <span className="text-xs text-gray-600">{card.label}</span>
          </div>
          <div className="text-2xl font-bold text-gray-900">
            {(card.value ?? 0).toLocaleString()}
          </div>
        </div>
      ))}
    </div>
  );
};

export default BusinessMetricsCards;
