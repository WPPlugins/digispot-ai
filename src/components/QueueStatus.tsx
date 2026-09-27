import React from 'react';
import { CheckCircle, Loader, XCircle } from 'lucide-react';
import type { RecentCompleted } from '../api/auditQueueApi';

interface QueueStatusProps {
  stats: {
    pending: number;
    processing: number;
    completed: number;
    failed: number;
    total: number;
  };
  recentCompleted?: RecentCompleted[];
}

/** Score color for the inline badge. */
function scoreColor(score: number): string {
  if (score >= 80) return 'text-green-600';
  if (score >= 60) return 'text-yellow-600';
  if (score >= 40) return 'text-orange-500';
  return 'text-red-600';
}

const QueueStatus: React.FC<QueueStatusProps> = ({ stats, recentCompleted }) => {
  const done = stats.completed + stats.failed;
  const progressPercentage = stats.total > 0
    ? Math.round((done / stats.total) * 100)
    : 0;

  const remaining = stats.pending + stats.processing;

  // Show up to 8 most recently completed pages (newest first).
  const visibleCompleted = (recentCompleted || []).slice(0, 8);

  return (
    <div className="bg-blue-50 border border-blue-200 rounded-lg p-4">
      <div className="flex items-start justify-between">
        <div className="flex-1">
          {/* Header */}
          <div className="flex items-center mb-2">
            <Loader size={20} className="text-blue-600 animate-spin mr-2" />
            <h3 className="text-sm font-semibold text-brand-900">
              Running Site Audit...
            </h3>
          </div>

          {/* Progress Bar */}
          <div className="mb-3">
            <div className="flex justify-between text-xs text-blue-700 mb-1">
              <span>Progress</span>
              <span>{progressPercentage}%</span>
            </div>
            <div className="w-full bg-blue-200 rounded-full h-2.5">
              <div
                className="bg-blue-600 h-2.5 rounded-full transition-all duration-700 ease-out"
                style={{ width: `${progressPercentage}%` }}
              />
            </div>
          </div>

          {/* Recently completed pages */}
          {visibleCompleted.length > 0 && (
            <div className="mb-3 space-y-1 max-h-48 overflow-y-auto">
              {visibleCompleted.map((page) => (
                <div
                  key={page.post_id}
                  className="flex items-center gap-2 text-xs py-0.5 animate-fadeIn"
                >
                  <CheckCircle size={13} className="text-green-500 flex-shrink-0" />
                  <span className="text-gray-700 truncate flex-1">
                    {page.post_title}
                  </span>
                  <span className={`font-semibold tabular-nums ${scoreColor(page.score)}`}>
                    {page.score}/100
                  </span>
                </div>
              ))}
            </div>
          )}

          {/* Remaining message */}
          {remaining > 0 && (
            <p className="text-xs text-blue-600 mb-3">
              Scanning {remaining} more page{remaining !== 1 ? 's' : ''}...
            </p>
          )}

          {/* Stats row */}
          <div className="flex flex-wrap gap-4 text-xs">
            {stats.processing > 0 && (
              <div className="flex items-center text-blue-700">
                <Loader size={13} className="mr-1 animate-spin" />
                <span>{stats.processing} processing</span>
              </div>
            )}
            {stats.completed > 0 && (
              <div className="flex items-center text-green-600">
                <CheckCircle size={13} className="mr-1" />
                <span>{stats.completed} completed</span>
              </div>
            )}
            {stats.failed > 0 && (
              <div className="flex items-center text-red-600">
                <XCircle size={13} className="mr-1" />
                <span>{stats.failed} failed</span>
              </div>
            )}
          </div>
        </div>
      </div>
    </div>
  );
};

export default QueueStatus;
