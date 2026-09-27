import React from 'react';
import { Star, MessageSquare } from 'lucide-react';

export interface Review {
  author: string;
  rating: number;
  text: string;
  date: string;
  reply?: string;
}

interface ReputationCardProps {
  rating: number;
  reviewCount: number;
  recentReviews: Review[];
}

const ReputationCard: React.FC<ReputationCardProps> = ({ rating, reviewCount, recentReviews }) => {
  const renderStars = (count: number) => {
    return Array.from({ length: 5 }, (_, i) => (
      <Star
        key={i}
        size={14}
        className={i < count ? 'text-yellow-500 fill-yellow-500' : 'text-gray-300'}
      />
    ));
  };

  if (!rating && !reviewCount) {
    return (
      <div className="border border-gray-200 rounded-lg p-6 text-center">
        <MessageSquare size={32} className="mx-auto text-gray-400 mb-2" />
        <p className="text-sm text-gray-600">No reputation data available</p>
      </div>
    );
  }

  return (
    <div className="border border-gray-200 rounded-lg p-4">
      <h3 className="text-sm font-semibold text-gray-900 mb-4 flex items-center">
        <MessageSquare size={16} className="mr-2 text-gray-600" />
        Reputation
      </h3>

      <div className="flex items-center gap-6 mb-4 pb-4 border-b border-gray-100">
        <div className="text-center">
          <div className="text-3xl font-bold text-gray-900">{rating > 0 ? rating.toFixed(1) : '—'}</div>
          {rating > 0 && (
            <div className="flex items-center justify-center mt-1 gap-0.5">
              {renderStars(Math.round(rating))}
            </div>
          )}
        </div>
        <div className="text-sm">
          <div className="font-semibold text-gray-900">{(reviewCount ?? 0).toLocaleString()} reviews</div>
          <div className="text-xs text-gray-500 mt-0.5">Overall rating</div>
        </div>
      </div>

      {recentReviews && recentReviews.length > 0 && (
        <div className="space-y-3">
          <div className="text-xs font-semibold text-gray-700 uppercase tracking-wide">Recent Reviews</div>
          {recentReviews.slice(0, 3).map((review, index) => (
            <div key={index} className="border border-gray-100 rounded p-3">
              <div className="flex items-center justify-between mb-2">
                <span className="text-sm font-medium text-gray-900">{review.author}</span>
                <div className="flex gap-0.5">{renderStars(review.rating)}</div>
              </div>
              {review.text && (
                <p className="text-xs text-gray-600 line-clamp-2 mb-1">{review.text}</p>
              )}
              <div className="flex items-center justify-between">
                <p className="text-xs text-gray-400">
                  {new Date(review.date).toLocaleDateString()}
                </p>
                {review.reply && (
                  <span className="text-[10px] bg-blue-50 text-blue-600 px-1.5 py-0.5 rounded font-medium">
                    Replied
                  </span>
                )}
              </div>
              {review.reply && (
                <div className="mt-2 pl-2 border-l-2 border-gray-200 bg-gray-50/50 p-1.5 rounded">
                  <p className="text-[10px] font-semibold text-gray-500">Your Response</p>
                  <p className="text-xs text-gray-600 mt-0.5 italic">{review.reply}</p>
                </div>
              )}
            </div>
          ))}
        </div>
      )}
    </div>
  );
};

export default ReputationCard;
