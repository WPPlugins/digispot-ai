import { useState, useEffect } from 'react';
import { Link } from 'react-router-dom';
import { X, ChevronDown, ChevronUp, ArrowRight, CheckCircle, Import } from 'lucide-react';
import { useCompetitor } from '../hooks/useCompetitor';

export function MigrationBanner() {
  const { competitor, loading } = useCompetitor();
  const [collapsed, setCollapsed] = useState(false);
  const [dismissed, setDismissed] = useState(false);

  useEffect(() => {
    const isDismissed = localStorage.getItem('digispot_migration_banner_dismissed');
    if (isDismissed === 'true') {
      setDismissed(true);
    }
  }, []);

  const handleDismiss = () => {
    localStorage.setItem('digispot_migration_banner_dismissed', 'true');
    setDismissed(true);
  };

  if (loading || !competitor.detected || dismissed) {
    return null;
  }

  // Collapsed view
  if (collapsed) {
    return (
      <div className="bg-blue-50 border border-blue-200 rounded-lg p-3 mb-6">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2">
            <span className="text-sm font-medium text-brand-900">
              Using {competitor.name} + Digispot AI
            </span>
            <span className="text-xs bg-blue-100 text-blue-700 px-2 py-0.5 rounded-full">
              You can consolidate
            </span>
          </div>
          <button
            onClick={() => setCollapsed(false)}
            className="text-blue-600 hover:text-blue-700 text-sm flex items-center gap-1"
          >
            Learn More <ChevronDown size={14} />
          </button>
        </div>
      </div>
    );
  }

  // Expanded view
  return (
    <div className="mb-6 rounded-lg border border-gray-200 bg-white p-5 shadow-sm">
      <div className="flex items-start justify-between mb-4">
        <div className="flex items-center gap-3">
          <div className="flex h-10 w-10 items-center justify-center rounded-lg bg-brand-50">
            <Import className="h-5 w-5 text-brand-600" />
          </div>
          <div>
            <h3 className="text-base font-bold text-gray-900">
              Using {competitor.name} + Digispot AI?
            </h3>
            <p className="text-sm text-gray-600">
              You can replace {competitor.name} completely and get more features
            </p>
          </div>
        </div>
        <button
          onClick={() => setCollapsed(true)}
          className="text-gray-400 hover:text-gray-600"
        >
          <ChevronUp size={20} />
        </button>
      </div>

      <div className="mb-4">
        <p className="text-sm font-medium text-gray-700 mb-2">
          Everything {competitor.name} does, plus:
        </p>
        <ul className="space-y-1.5">
          <li className="flex items-start gap-2 text-sm text-gray-700">
            <CheckCircle size={16} className="text-green-600 mt-0.5 flex-shrink-0" />
            <span>Real-time Google Search Console data</span>
          </li>
          <li className="flex items-start gap-2 text-sm text-gray-700">
            <CheckCircle size={16} className="text-green-600 mt-0.5 flex-shrink-0" />
            <span>Advanced SEO audit with 20+ checks</span>
          </li>
          <li className="flex items-start gap-2 text-sm text-gray-700">
            <CheckCircle size={16} className="text-green-600 mt-0.5 flex-shrink-0" />
            <span>AI-powered content optimization</span>
          </li>
          {competitor.plugin === 'yoast' && (
            <li className="flex items-start gap-2 text-sm text-gray-700">
              <CheckCircle size={16} className="text-green-600 mt-0.5 flex-shrink-0" />
              <span>Local SEO features (Yoast charges $99/year for this)</span>
            </li>
          )}
        </ul>
      </div>

      {competitor.posts > 0 && (
        <div className="bg-white border border-blue-200 rounded-lg p-3 mb-4">
          <p className="text-sm text-gray-700">
            <strong>We'll migrate all your data:</strong> {competitor.posts.toLocaleString()} posts with {competitor.name} meta
          </p>
        </div>
      )}

      <div className="flex items-center gap-3">
        <Link
          to="/settings/migration"
          className="px-4 py-2 bg-blue-600 text-white rounded-lg hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 font-medium text-sm flex items-center gap-2 no-underline"
        >
          Migrate from {competitor.name} <ArrowRight size={16} />
        </Link>
        <button
          onClick={handleDismiss}
          className="text-sm text-gray-600 hover:text-gray-800"
        >
          Keep using both
        </button>
      </div>
    </div>
  );
}
