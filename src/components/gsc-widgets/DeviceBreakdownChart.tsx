import React, { useState, useEffect } from 'react';
import { PieChart, Pie, Cell, ResponsiveContainer, Legend, Tooltip } from 'recharts';
import { Smartphone, AlertCircle, RefreshCw } from 'lucide-react';
import * as googleApi from '../../api/googleApi';

interface DeviceBreakdownChartProps {
  window?: '7d' | '14d' | '30d' | '90d';
}

const COLORS = {
  mobile: '#3b82f6',    // blue
  desktop: '#10b981',   // green
  tablet: '#f59e0b',    // amber
};

const DEVICE_ICONS = {
  mobile: '📱',
  desktop: '💻',
  tablet: '📱',
};

const DeviceBreakdownChart: React.FC<DeviceBreakdownChartProps> = ({
  window = '7d',
}) => {
  const [data, setData] = useState<googleApi.GSCDeviceData[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [totalClicks, setTotalClicks] = useState(0);
  const [totalImpressions, setTotalImpressions] = useState(0);

  useEffect(() => {
    loadData();
  }, [window]);

  const loadData = async () => {
    try {
      setLoading(true);
      setError(null);
      const response = await googleApi.getGSCDeviceBreakdown(window);
      setData(response.devices);
      setTotalClicks(response.total_clicks);
      setTotalImpressions(response.total_impressions);
    } catch (err: any) {
      setError(err.message || 'Failed to load device breakdown');
    } finally {
      setLoading(false);
    }
  };

  if (loading) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-6">
        <div className="flex items-center justify-center h-64">
          <RefreshCw className="animate-spin text-blue-600" size={32} />
          <span className="ml-3 text-gray-600">Loading device data...</span>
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

  if (data.length === 0 || totalClicks === 0) {
    return (
      <div className="bg-white rounded-lg border border-gray-200 p-6">
        <div className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
          No device data for the last {parseInt(window, 10)} days yet. This clears once Search
          Console has synced clicks for this window — try a shorter window or check back after
          the next sync.
        </div>
      </div>
    );
  }

  // Prepare data for pie chart
  const chartData = data.map(device => ({
    name: device.label,
    value: device.clicks,
    percentage: device.percentage,
  }));

  return (
    <div className="bg-white rounded-lg border border-gray-200 p-4">
      <div className="flex items-center justify-between mb-3">
        <div className="flex items-center gap-2">
          <Smartphone size={16} className="text-gray-600" />
          <h3 className="text-sm font-semibold text-gray-900">Device Breakdown</h3>
        </div>
        <div className="text-xs text-gray-500">Last {parseInt(window, 10)} days</div>
      </div>

      {/* Donut Chart + Legend Layout */}
      <div className="flex items-center gap-6">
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
                {chartData.map((entry, index) => {
                  const deviceType = data[index].device as keyof typeof COLORS;
                  return <Cell key={`cell-${index}`} fill={COLORS[deviceType]} />;
                })}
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

        {/* Legend with Stats */}
        <div className="flex-1 space-y-2">
          {data.map((device, idx) => {
            const deviceType = device.device as keyof typeof COLORS;
            return (
              <div key={idx} className="flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <div
                    className="w-3 h-3 rounded-full flex-shrink-0"
                    style={{ backgroundColor: COLORS[deviceType] }}
                  ></div>
                  <span className="text-sm text-gray-700">{device.label}</span>
                </div>
                <div className="text-sm font-semibold text-gray-900">
                  {device.percentage.toFixed(1)}%
                </div>
              </div>
            );
          })}
        </div>
      </div>

      {/* Device Stats Compact Row */}
      <div className="grid grid-cols-3 gap-3 mt-4 pt-3 border-t border-gray-100">
        {data.map((device, idx) => {
          const deviceType = device.device as keyof typeof COLORS;
          return (
            <div key={idx} className="text-center">
              <div className="text-xs text-gray-500 mb-0.5">{device.label}</div>
              <div className="text-lg font-bold text-gray-900">
                {(device.clicks ?? 0).toLocaleString()}
              </div>
              <div className="text-xs text-gray-500">
                {device.percentage.toFixed(1)}% of clicks
              </div>
            </div>
          );
        })}
      </div>

      {/* Summary Row */}
      <div className="grid grid-cols-2 gap-4 mt-3 pt-3 border-t border-gray-100">
        <div className="text-center">
          <div className="text-xs text-gray-500 mb-0.5">Total Clicks</div>
          <div className="text-base font-bold text-gray-900">{(totalClicks ?? 0).toLocaleString()}</div>
        </div>
        <div className="text-center">
          <div className="text-xs text-gray-500 mb-0.5">Total Impressions</div>
          <div className="text-base font-bold text-gray-900">{(totalImpressions ?? 0).toLocaleString()}</div>
        </div>
      </div>

      {/* Insights */}
      <div className="mt-3 p-2.5 bg-blue-50 rounded-lg">
        <div className="text-xs text-blue-900">
          <strong>Insight:</strong>{' '}
          {data.sort((a, b) => b.percentage - a.percentage)[0]?.label} devices generate{' '}
          {data.sort((a, b) => b.percentage - a.percentage)[0]?.percentage.toFixed(1)}% of your search traffic.
        </div>
      </div>
    </div>
  );
};

export default DeviceBreakdownChart;
