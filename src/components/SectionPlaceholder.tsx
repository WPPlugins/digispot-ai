import React from 'react';
import { Link } from 'react-router-dom';
import { Cloud, Sparkles } from 'lucide-react';

interface SectionPlaceholderProps {
  title: string;
  /** One-line description of what will live here. */
  description: string;
  /** Optional note, e.g. "Requires Digispot Cloud connection". */
  note?: string;
  /** Show Digispot Cloud upsell and link to Connections (upcoming cloud features). */
  cloudUpsell?: boolean;
}

/**
 * Placeholder for a feature slot that is not live yet. When `cloudUpsell` is
 * set, explains that the capability ships with Digispot Cloud instead of
 * looking like a broken page.
 */
const SectionPlaceholder: React.FC<SectionPlaceholderProps> = ({
  title,
  description,
  note,
  cloudUpsell = false,
}) => (
  <div className="flex flex-col items-center justify-center rounded-lg border border-dashed border-gray-300 bg-gray-50 px-6 py-16 text-center">
    <div
      className={`mb-3 flex h-11 w-11 items-center justify-center rounded-full shadow-sm ${
        cloudUpsell ? 'bg-purple-50' : 'bg-white'
      }`}
    >
      {cloudUpsell ? (
        <Cloud size={20} className="text-purple-500" aria-hidden />
      ) : (
        <Sparkles size={20} className="text-gray-400" aria-hidden />
      )}
    </div>
    <h2 className="text-base font-semibold text-gray-900">{title}</h2>
    <p className="mt-1 max-w-md text-sm text-gray-500">{description}</p>
    {note && (
      <p
        className={`mt-3 rounded-md px-3 py-1.5 text-xs font-medium shadow-sm ${
          cloudUpsell
            ? 'bg-purple-50 text-purple-800 border border-purple-100'
            : 'bg-white text-gray-500'
        }`}
      >
        {note}
      </p>
    )}
    {cloudUpsell && (
      <Link
        to="/settings/connections"
        className="mt-5 inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white no-underline hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500/40"
      >
        <Cloud size={16} aria-hidden />
        Connect Digispot Cloud
      </Link>
    )}
  </div>
);

export default SectionPlaceholder;
