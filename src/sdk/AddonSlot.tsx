import type { ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import ErrorBoundary from '../components/ErrorBoundary';
import { useAddonRegistry } from './hooks';
import { slotEntries } from './registry';

function CompactFallback(): ReactNode {
  return (
    <div className="rounded-card border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-500">
      {__('This panel could not load. The rest of the page is unaffected.', 'digispot-ai')}
    </div>
  );
}

/**
 * Renders the components add-ons registered for a named slot. Renders nothing when the slot
 * is empty, and each entry sits in its own error boundary so a broken add-on never takes
 * the host screen down.
 */
export function AddonSlot({ name, className, props }: { name: string; className?: string; props?: Record<string, unknown> }) {
  const entries = slotEntries(name, useAddonRegistry());
  if (!entries.length) return null;
  return (
    <div className={className}>
      {entries.map((e) => (
        <ErrorBoundary key={e.id} fallback={<CompactFallback />}>
          <e.component {...(props ?? {})} />
        </ErrorBoundary>
      ))}
    </div>
  );
}

export default AddonSlot;
