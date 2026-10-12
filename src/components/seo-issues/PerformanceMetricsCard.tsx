import React from 'react';
import { TrendingUp, TrendingDown, Minus } from 'lucide-react';

interface MetricCardProps {
  label: string;
  value: string | number;
  icon: React.ReactNode;
  color: 'blue' | 'orange' | 'green' | 'purple' | 'indigo';
  trend?: {
    value: number;
    direction: 'up' | 'down' | 'neutral';
  };
  subtitle?: string;
}

const colorClasses = {
  blue: {
    bg: 'from-blue-500 to-blue-600',
    icon: 'text-brand-500',
    badge: 'bg-blue-100 text-blue-800',
  },
  orange: {
    bg: 'from-orange-500 to-orange-600',
    icon: 'text-orange-500',
    badge: 'bg-orange-100 text-orange-800',
  },
  green: {
    bg: 'from-green-500 to-green-600',
    icon: 'text-green-500',
    badge: 'bg-green-100 text-green-800',
  },
  purple: {
    bg: 'from-purple-500 to-purple-600',
    icon: 'text-purple-500',
    badge: 'bg-purple-100 text-purple-800',
  },
  indigo: {
    bg: 'from-indigo-500 to-indigo-600',
    icon: 'text-indigo-500',
    badge: 'bg-indigo-100 text-indigo-800',
  },
};

const PerformanceMetricsCard: React.FC<MetricCardProps> = ({
  label,
  value,
  icon,
  color,
  trend,
  subtitle,
}) => {
  const colors = colorClasses[color];

  const getTrendIcon = () => {
    if (!trend) return null;
    if (trend.direction === 'up') return <TrendingUp size={14} className="text-green-600" />;
    if (trend.direction === 'down') return <TrendingDown size={14} className="text-red-600" />;
    return <Minus size={14} className="text-gray-400" />;
  };

  const getTrendColor = () => {
    if (!trend) return '';
    if (trend.direction === 'up') return 'text-green-600';
    if (trend.direction === 'down') return 'text-red-600';
    return 'text-gray-500';
  };

  return (
    <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 p-5 hover:shadow-md transition-shadow">
      <div className="flex items-center justify-between mb-3">
        <div className={`w-10 h-10 rounded-lg bg-gradient-to-br ${colors.bg} flex items-center justify-center text-white`}>
          {icon}
        </div>
        {trend && (
          <div className={`flex items-center space-x-1 ${getTrendColor()} text-sm font-medium`}>
            {getTrendIcon()}
            <span>{Math.abs(trend.value)}%</span>
          </div>
        )}
      </div>
      <p className="text-sm text-gray-600 font-medium mb-1">{label}</p>
      <p className="text-3xl font-bold text-gray-900">{value}</p>
      {subtitle && (
        <p className="text-xs text-gray-500 mt-2">{subtitle}</p>
      )}
    </div>
  );
};

export default PerformanceMetricsCard;
