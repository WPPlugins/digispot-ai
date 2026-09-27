import React from 'react';
import { TrendingUp, TrendingDown, Minus } from 'lucide-react';

interface SeoScoreCardProps {
  score: number;
  category: string;
  title: string;
  description?: string;
}

const SeoScoreCard: React.FC<SeoScoreCardProps> = ({ score, category, title, description }) => {
  // Determine color and grade based on score
  const getScoreDetails = (score: number) => {
    if (score >= 90) {
      return {
        color: 'green',
        bgColor: 'bg-green-50',
        borderColor: 'border-green-500',
        textColor: 'text-green-700',
        grade: 'Excellent',
        icon: <TrendingUp size={20} className="text-green-600" />,
      };
    } else if (score >= 80) {
      return {
        color: 'blue',
        bgColor: 'bg-blue-50',
        borderColor: 'border-brand-500',
        textColor: 'text-blue-700',
        grade: 'Good',
        icon: <TrendingUp size={20} className="text-blue-600" />,
      };
    } else if (score >= 60) {
      return {
        color: 'yellow',
        bgColor: 'bg-yellow-50',
        borderColor: 'border-yellow-500',
        textColor: 'text-yellow-700',
        grade: 'Average',
        icon: <Minus size={20} className="text-yellow-600" />,
      };
    } else if (score >= 40) {
      return {
        color: 'orange',
        bgColor: 'bg-orange-50',
        borderColor: 'border-orange-500',
        textColor: 'text-orange-700',
        grade: 'Poor',
        icon: <TrendingDown size={20} className="text-orange-600" />,
      };
    } else {
      return {
        color: 'red',
        bgColor: 'bg-red-50',
        borderColor: 'border-red-500',
        textColor: 'text-red-700',
        grade: 'Critical',
        icon: <TrendingDown size={20} className="text-red-600" />,
      };
    }
  };

  const details = getScoreDetails(score);

  // Calculate circle dash offset for progress ring
  const circumference = 2 * Math.PI * 36; // radius = 36
  const offset = circumference - (score / 100) * circumference;

  return (
    <div className={`${details.bgColor} border-l-4 ${details.borderColor} rounded-lg p-6 transition-all duration-200 hover:shadow-md`}>
      <div className="flex items-start justify-between">
        <div className="flex-1">
          <div className="flex items-center mb-2">
            {details.icon}
            <h3 className="ml-2 text-lg font-semibold text-gray-900">{title}</h3>
          </div>
          <div className="flex items-end">
            <span className="text-4xl font-bold text-gray-900">{score}</span>
            <span className="text-xl text-gray-600 ml-1 mb-1">/100</span>
          </div>
          <p className={`text-sm font-medium ${details.textColor} mt-1`}>
            {details.grade}
          </p>
          {description && (
            <p className="text-sm text-gray-600 mt-2">{description}</p>
          )}
        </div>

        {/* Circular Progress */}
        <div className="relative w-24 h-24">
          <svg className="transform -rotate-90 w-24 h-24">
            {/* Background circle */}
            <circle
              cx="48"
              cy="48"
              r="36"
              stroke="currentColor"
              strokeWidth="8"
              fill="none"
              className="text-gray-200"
            />
            {/* Progress circle */}
            <circle
              cx="48"
              cy="48"
              r="36"
              stroke="currentColor"
              strokeWidth="8"
              fill="none"
              strokeDasharray={circumference}
              strokeDashoffset={offset}
              className={`text-${details.color}-500 transition-all duration-500 ease-in-out`}
              strokeLinecap="round"
            />
          </svg>
          <div className="absolute inset-0 flex items-center justify-center">
            <span className="text-xl font-bold text-gray-900">{score}</span>
          </div>
        </div>
      </div>
    </div>
  );
};

export default SeoScoreCard;
