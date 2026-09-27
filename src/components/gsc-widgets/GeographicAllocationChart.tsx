import React, { useState, useEffect } from 'react';
import { PieChart, Pie, Cell, ResponsiveContainer, Tooltip } from 'recharts';
import { Globe, AlertCircle, RefreshCw } from 'lucide-react';
import * as googleApi from '../../api/googleApi';

interface GeographicAllocationChartProps {
  window?: '7d' | '14d' | '30d' | '90d';
}

const COLORS = [
  '#3b82f6', // blue
  '#f97316', // orange
  '#9ca3af', // gray
  '#fbbf24', // yellow
  '#06b6d4', // cyan
  '#10b981', // green
  '#8b5cf6', // purple
];

const GeographicAllocationChart: React.FC<GeographicAllocationChartProps> = ({
  window = '7d',
}) => {
  const [data, setData] = useState<googleApi.GSCCountryData[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [totalClicks, setTotalClicks] = useState(0);

  useEffect(() => {
    loadData();
  }, [window]);

  const loadData = async () => {
    try {
      setLoading(true);
      setError(null);
      const response = await googleApi.getGSCCountryStats(window, 7);

      if (response.requires_implementation) {
        setError('Country data collection not yet implemented');
        setLoading(false);
        return;
      }

      setData(response.countries);
      setTotalClicks(response.countries.reduce((sum, c) => sum + c.clicks, 0));
    } catch (err: any) {
      setError(err.message || 'Failed to load geographic data');
    } finally {
      setLoading(false);
    }
  };

  if (loading) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-4">
        <div className="flex items-center justify-center h-48">
          <RefreshCw className="animate-spin text-blue-600" size={24} />
          <span className="ml-2 text-sm text-gray-600">Loading geographic data...</span>
        </div>
      </div>
    );
  }

  if (error) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-4">
        <div className="flex items-center gap-2 mb-3">
          <Globe size={16} className="text-gray-600" />
          <h3 className="text-sm font-semibold text-gray-900">Geographic Allocation</h3>
        </div>
        <div className="flex items-center text-amber-600 text-sm p-3 bg-amber-50 rounded-lg">
          <AlertCircle size={16} className="mr-2 flex-shrink-0" />
          <span>{error}</span>
        </div>
      </div>
    );
  }

  if (data.length === 0) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-4">
        <div className="flex items-center gap-2 mb-3">
          <Globe size={16} className="text-gray-600" />
          <h3 className="text-sm font-semibold text-gray-900">Geographic Allocation</h3>
        </div>
        <div className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
          No country-level clicks for the last {parseInt(window, 10)} days yet. This clears once
          Search Console has synced data for this window — try a shorter window or check back
          after the next sync.
        </div>
      </div>
    );
  }

  // Calculate percentages
  const chartData = data.map((country, index) => ({
    name: country.country_name,
    value: country.clicks,
    percentage: totalClicks > 0 ? (country.clicks / totalClicks) * 100 : 0,
    color: COLORS[index % COLORS.length],
  }));

  return (
    <div className="bg-white rounded-lg border border-gray-200 p-4">
      <div className="flex items-center justify-between mb-3">
        <div className="flex items-center gap-2">
          <Globe size={16} className="text-gray-600" />
          <h3 className="text-sm font-semibold text-gray-900">Geographic Allocation</h3>
        </div>
        <div className="text-xs text-gray-500">Last {parseInt(window, 10)} days</div>
      </div>

      {/* Donut Chart + Legend Layout */}
      <div className="flex items-start gap-6">
        {/* Donut Chart */}
        <div className="flex-shrink-0">
          <ResponsiveContainer width={180} height={180}>
            <PieChart>
              <Pie
                data={chartData}
                cx="50%"
                cy="50%"
                innerRadius={50}
                outerRadius={75}
                fill="#8884d8"
                dataKey="value"
                stroke="white"
                strokeWidth={2}
              >
                {chartData.map((entry, index) => (
                  <Cell key={`cell-${index}`} fill={entry.color} />
                ))}
              </Pie>
              <Tooltip
                formatter={(value: any) => (value ?? 0).toLocaleString() + ' clicks'}
                contentStyle={{
                  backgroundColor: 'rgba(255, 255, 255, 0.96)',
                  border: '1px solid #e2e8f0',
                  borderRadius: '6px',
                  fontSize: '12px',
                }}
              />
            </PieChart>
          </ResponsiveContainer>
        </div>

        {/* Legend with Percentages - Top 5 */}
        <div className="flex-1 space-y-1.5 pt-3">
          {chartData.slice(0, 5).map((country, idx) => (
            <div key={idx} className="flex items-center justify-between">
              <div className="flex items-center gap-2">
                <div
                  className="w-3 h-3 rounded-full flex-shrink-0"
                  style={{ backgroundColor: country.color }}
                ></div>
                <span className="text-sm text-gray-700 truncate">{country.name}</span>
              </div>
              <div className="text-sm font-semibold text-gray-900 ml-2">
                {country.percentage.toFixed(1)}%
              </div>
            </div>
          ))}
          {chartData.length > 5 && (
            <div className="text-xs text-gray-500 italic pt-1">
              +{chartData.length - 5} more
            </div>
          )}
        </div>
      </div>

      {/* Top Countries Stats */}
      <div className="mt-4 pt-3 border-t border-gray-100">
        <div className="grid grid-cols-3 gap-3">
          {chartData.slice(0, 3).map((country, idx) => (
            <div key={idx} className="text-center">
              <div className="text-xs text-gray-500 mb-0.5 truncate">{country.name}</div>
              <div className="text-lg font-bold text-gray-900">
                {(data[idx].clicks ?? 0).toLocaleString()}
              </div>
              <div className="text-xs text-gray-500">
                {country.percentage.toFixed(1)}% of clicks
              </div>
            </div>
          ))}
        </div>
      </div>

      {/* Summary Row */}
      <div className="grid grid-cols-2 gap-4 mt-3 pt-3 border-t border-gray-100">
        <div className="text-center">
          <div className="text-xs text-gray-500 mb-0.5">Total Clicks</div>
          <div className="text-base font-bold text-gray-900">{totalClicks.toLocaleString()}</div>
        </div>
        <div className="text-center">
          <div className="text-xs text-gray-500 mb-0.5">Countries</div>
          <div className="text-base font-bold text-gray-900">{chartData.length}</div>
        </div>
      </div>

      {/* Insights */}
      {chartData.length > 0 && (
        <div className="mt-3 p-2.5 bg-blue-50 rounded-lg">
          <div className="text-xs text-blue-900">
            <strong>Insight:</strong>{' '}
            {chartData[0].name} is your top market with {chartData[0].percentage.toFixed(1)}% of search traffic.
            {chartData.length > 1 && ` Other ${chartData.length - 1} countries contribute ${(100 - chartData[0].percentage).toFixed(1)}%.`}
          </div>
        </div>
      )}
    </div>
  );
};

export default GeographicAllocationChart;
