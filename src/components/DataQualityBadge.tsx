import React from 'react';
import { Clock, RefreshCw, Check, Database, Zap, AlertCircle } from 'lucide-react';

interface DataQualityBadgeProps {
  quality: {
    label: string;
    description: string;
    color: 'green' | 'blue' | 'yellow' | 'gray' | 'red';
    icon: 'clock' | 'refresh' | 'check' | 'database' | 'zap' | 'alert';
  };
  className?: string;
}

const DataQualityBadge: React.FC<DataQualityBadgeProps> = ({ quality, className = '' }) => {
  // Safety check
  if (!quality || !quality.icon || !quality.color) {
    return null;
  }

  const iconMap = {
    clock: Clock,
    refresh: RefreshCw,
    check: Check,
    database: Database,
    zap: Zap,
    alert: AlertCircle,
  };

  const colorMap = {
    green: 'bg-green-100 text-green-800 border-green-200',
    blue: 'bg-blue-100 text-blue-800 border-blue-200',
    yellow: 'bg-yellow-100 text-yellow-800 border-yellow-200',
    gray: 'bg-gray-100 text-gray-800 border-gray-200',
    red: 'bg-red-100 text-red-800 border-red-200',
  };

  const Icon = iconMap[quality.icon];

  // Additional safety check for icon
  if (!Icon) {
    return null;
  }

  return (
    <div className={`inline-flex items-center space-x-1.5 px-2.5 py-1 rounded-full border text-xs font-medium ${colorMap[quality.color]} ${className}`}>
      <Icon size={12} className={quality.icon === 'refresh' ? 'animate-spin' : ''} />
      <span>{quality.label}</span>
      <span className="opacity-70">• {quality.description}</span>
    </div>
  );
};

export default DataQualityBadge;
