import React, { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';

/** Sections whose nav item carries a "new" dot until the user first opens them. */
const HIGHLIGHTED: Record<string, string> = {
  appearance: '/appearance',
  'ai-agent': '/ai-agent',
};

const STORAGE_KEY = 'digispot_seen_features';

function readSeen(): string[] {
  try {
    const v = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
    return Array.isArray(v) ? v : [];
  } catch {
    return [];
  }
}

/** `isNew(sectionId)`; visiting a highlighted section clears its dot for good. */
export function useNewFeatureDots(pathname: string): (id: string) => boolean {
  const [seen, setSeen] = useState<string[]>(readSeen);

  useEffect(() => {
    const visited = Object.keys(HIGHLIGHTED).find((id) => pathname.startsWith(HIGHLIGHTED[id]));
    if (visited && !seen.includes(visited)) {
      const next = [...seen, visited];
      setSeen(next);
      try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
      } catch {
        // Private mode: the dot simply shows again next time.
      }
    }
  }, [pathname, seen]);

  return (id: string) => id in HIGHLIGHTED && !seen.includes(id);
}

export const NewFeatureDot: React.FC = () => (
  <span className="relative ml-0.5 inline-flex h-2 w-2" title={__('New', 'digispot-ai')}>
    <span className="ds-ping-twice absolute inline-flex h-full w-full rounded-full bg-brand-400 opacity-60" aria-hidden="true" />
    <span className="relative inline-flex h-2 w-2 rounded-full bg-brand-500" aria-hidden="true" />
    <span className="sr-only">{__('New', 'digispot-ai')}</span>
  </span>
);
