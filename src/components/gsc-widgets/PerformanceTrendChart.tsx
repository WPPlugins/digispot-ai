import React, { useState, useEffect } from 'react';
import { LineChart, Line, XAxis, YAxis, CartesianGrid, Tooltip, Legend, ResponsiveContainer } from 'recharts';
import { TrendingUp, AlertCircle, RefreshCw } from 'lucide-react';
import * as googleApi from '../../api/googleApi';

interface PerformanceTrendChartProps {
  days?: number;
}

const PerformanceTrendChart: React.FC<PerformanceTrendChartProps> = ({ days = 30 }) => {
  const [data, setData] = useState<googleApi.GSCTrendData[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [selectedMetrics, setSelectedMetrics] = useState({
    clicks: true,
    impressions: false,
    position: true,
    ctr: false,
  });

  useEffect(() => {
    loadData();
  }, [days]);

  const loadData = async () => {
    try {
      setLoading(true);
      setError(null);
      const response = await googleApi.getGSCTrends(days);
      setData(response.trends);
    } catch (err: any) {
      setError(err.message || 'Failed to load trend data');
    } finally {
      setLoading(false);
    }
  };

  const formatDate = (dateStr: string) => {
    const date = new Date(dateStr);
    return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
  };

  const formatNumber = (num: number) => {
    if (num >= 1000) {
      return (num / 1000).toFixed(1) + 'K';
    }
    return num.toString();
  };

  if (loading) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-6">
        <div className="flex items-center justify-center h-64">
          <RefreshCw className="animate-spin text-blue-600" size={32} />
          <span className="ml-3 text-gray-600">Loading performance data...</span>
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

  if (data.length === 0) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-6">
        <div className="flex items-center justify-between mb-4">
          <div className="flex items-center">
            <TrendingUp size={20} className="text-blue-600 mr-2" />
            <h3 className="text-base font-semibold text-gray-900">Performance Over Time</h3>
          </div>
        </div>
        <div className="flex flex-col items-center justify-center py-12 text-center">
          <div className="w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mb-4">
            <TrendingUp size={32} className="text-gray-400" />
          </div>
          <p className="text-gray-900 font-medium mb-1">No search traffic data available</p>
          <p className="text-sm text-gray-500 max-w-md">
            Your site hasn't received search traffic from Google yet, or the property may not have any pages indexed.
            Once Google starts showing your pages in search results, data will appear here.
          </p>
        </div>
      </div>
    );
  }

  return (
    <div className="bg-white rounded-lg border border-gray-200 p-6">
      <div className="flex items-center justify-between mb-4">
        <div className="flex items-center">
          <TrendingUp size={20} className="text-blue-600 mr-2" />
          <h3 className="text-base font-semibold text-gray-900">Performance Over Time</h3>
        </div>
        <div className="text-xs text-gray-500">Last {days} days</div>
      </div>

      {/* Metric toggles */}
      <div className="flex flex-wrap gap-3 mb-4">
        <button
          onClick={() => setSelectedMetrics(prev => ({ ...prev, clicks: !prev.clicks }))}
          className={`px-3 py-1.5 text-xs font-medium rounded-md transition-colors ${
            selectedMetrics.clicks
              ? 'bg-blue-100 text-blue-700 border border-blue-300'
              : 'bg-gray-100 text-gray-600 border border-gray-300'
          }`}
        >
          <span className="inline-block w-2 h-2 rounded-full bg-blue-600 mr-1.5"></span>
          Clicks
        </button>
        <button
          onClick={() => setSelectedMetrics(prev => ({ ...prev, impressions: !prev.impressions }))}
          className={`px-3 py-1.5 text-xs font-medium rounded-md transition-colors ${
            selectedMetrics.impressions
              ? 'bg-green-100 text-green-700 border border-green-300'
              : 'bg-gray-100 text-gray-600 border border-gray-300'
          }`}
        >
          <span className="inline-block w-2 h-2 rounded-full bg-green-600 mr-1.5"></span>
          Impressions
        </button>
        <button
          onClick={() => setSelectedMetrics(prev => ({ ...prev, position: !prev.position }))}
          className={`px-3 py-1.5 text-xs font-medium rounded-md transition-colors ${
            selectedMetrics.position
              ? 'bg-orange-100 text-orange-700 border border-orange-300'
              : 'bg-gray-100 text-gray-600 border border-gray-300'
          }`}
        >
          <span className="inline-block w-2 h-2 rounded-full bg-orange-600 mr-1.5"></span>
          Position
        </button>
        <button
          onClick={() => setSelectedMetrics(prev => ({ ...prev, ctr: !prev.ctr }))}
          className={`px-3 py-1.5 text-xs font-medium rounded-md transition-colors ${
            selectedMetrics.ctr
              ? 'bg-purple-100 text-purple-700 border border-purple-300'
              : 'bg-gray-100 text-gray-600 border border-gray-300'
          }`}
        >
          <span className="inline-block w-2 h-2 rounded-full bg-purple-600 mr-1.5"></span>
          CTR %
        </button>
      </div>

      {/* Chart */}
      <ResponsiveContainer width="100%" height={300}>
        <LineChart data={data} margin={{ top: 5, right: 20, left: 0, bottom: 5 }}>
          <CartesianGrid strokeDasharray="3 3" stroke="#f0f0f0" />
          <XAxis
            dataKey="date"
            tickFormatter={formatDate}
            tick={{ fontSize: 11 }}
            stroke="#94a3b8"
          />
          <YAxis
            yAxisId="left"
            tick={{ fontSize: 11 }}
            stroke="#94a3b8"
            tickFormatter={formatNumber}
          />
          <YAxis
            yAxisId="right"
            orientation="right"
            tick={{ fontSize: 11 }}
            stroke="#94a3b8"
            domain={[0, 100]}
            reversed={true}
          />
          <Tooltip
            contentStyle={{
              backgroundColor: 'rgba(255, 255, 255, 0.96)',
              border: '1px solid #e2e8f0',
              borderRadius: '6px',
              fontSize: '12px',
            }}
            formatter={(value: any, name: string) => {
              if (name === 'Position') return [(value ?? 0).toFixed(1), name];
              if (name === 'CTR') return [(value ?? 0).toFixed(2) + '%', name];
              return [(value ?? 0).toLocaleString(), name];
            }}
            labelFormatter={(label) => formatDate(label)}
          />
          <Legend wrapperStyle={{ fontSize: '12px' }} />

          {selectedMetrics.clicks && (
            <Line
              yAxisId="left"
              type="monotone"
              dataKey="total_clicks"
              stroke="#2563eb"
              strokeWidth={2}
              dot={false}
              name="Clicks"
              activeDot={{ r: 4 }}
            />
          )}
          {selectedMetrics.impressions && (
            <Line
              yAxisId="left"
              type="monotone"
              dataKey="total_impressions"
              stroke="#16a34a"
              strokeWidth={2}
              dot={false}
              name="Impressions"
              activeDot={{ r: 4 }}
            />
          )}
          {selectedMetrics.position && (
            <Line
              yAxisId="right"
              type="monotone"
              dataKey="avg_position"
              stroke="#ea580c"
              strokeWidth={2}
              dot={false}
              name="Position"
              activeDot={{ r: 4 }}
            />
          )}
          {selectedMetrics.ctr && (
            <Line
              yAxisId="left"
              type="monotone"
              dataKey="ctr"
              stroke="#9333ea"
              strokeWidth={2}
              dot={false}
              name="CTR"
              activeDot={{ r: 4 }}
            />
          )}
        </LineChart>
      </ResponsiveContainer>
    </div>
  );
};

export default PerformanceTrendChart;
