import { useState } from 'react';
import { Copy, Check, MapPin } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { Card, CardContent } from '../ui/card';
import type { LocalSEOFormData } from './types';

type Row = { block: string; shortcode: string; what: string };

/** Shortcode text for one location (code, not UI copy). */
function shortcodeFor(id: number): string {
  return '[digispot_location id="' + String(id) + '"]';
}

/**
 * Local SEO → "Show on your site": the blocks and shortcodes that print these
 * details on pages, and which locations still need coordinates for the map
 * and "Near me".
 */
export default function ShowOnSiteCard({ profiles }: { profiles: LocalSEOFormData[] }) {
  const [copied, setCopied] = useState('');
  if (profiles.length === 0) return null;

  const rows: Row[] = [
    { block: __('Location details', 'digispot-ai'), shortcode: '[digispot_location]', what: __('Name, address, phone, email and a directions link', 'digispot-ai') },
    { block: __('Opening hours', 'digispot-ai'), shortcode: '[digispot_opening_hours]', what: __('Your hours, with today highlighted and "Open now"', 'digispot-ai') },
    { block: __('Location map', 'digispot-ai'), shortcode: '[digispot_location_map]', what: __('A map that loads only when the visitor clicks', 'digispot-ai') },
  ];
  if (profiles.length > 1) {
    rows.push({ block: __('Locations', 'digispot-ai'), shortcode: '[digispot_locations]', what: __('Every location, with a search box and "Near me"', 'digispot-ai') });
  }
  const missingCoords = profiles.filter((p) => !String(p.latitude || '').trim() || !String(p.longitude || '').trim());

  const copy = (text: string) => {
    void navigator.clipboard?.writeText(text).then(() => {
      setCopied(text);
      window.setTimeout(() => setCopied(''), 1500);
    });
  };

  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <div>
          <h2 className="text-sm font-semibold text-gray-900">{__('Show on your site', 'digispot-ai')}</h2>
          <p className="mt-0.5 text-xs text-gray-500">
            {__('Add these blocks in the editor (search "location"), or paste a shortcode. They show the details saved here, so you only update them in one place.', 'digispot-ai')}
          </p>
        </div>
        <ul className="divide-y divide-gray-100">
          {rows.map((r) => (
            <li key={r.shortcode} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
              <div className="min-w-0 flex-1">
                <p className="text-sm font-medium text-gray-900">{r.block}</p>
                <p className="text-xs text-gray-500">{r.what}</p>
              </div>
              <button
                type="button"
                onClick={() => copy(r.shortcode)}
                className="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-2 py-1 font-mono text-xs text-gray-700 hover:border-brand-400"
                aria-label={sprintf(_x('Copy %s', '%s: shortcode', 'digispot-ai'), r.shortcode)}
              >
                {r.shortcode}
                {copied === r.shortcode ? <Check size={12} className="text-green-600" /> : <Copy size={12} />}
              </button>
            </li>
          ))}
        </ul>
        {profiles.length > 1 && (
          <p className="text-xs text-gray-500">
            {__('On a page assigned to a location, the blocks show that location; elsewhere they show your primary location. To pin one, pick it in the block settings or add its id:', 'digispot-ai')}{' '}
            {profiles
              .filter((p) => p.id)
              .map((p) => (
                <code key={p.id} className="mr-2 mb-1 inline-block max-w-full break-words">{shortcodeFor(p.id as number)} {p.businessName}</code>
              ))}
          </p>
        )}
        {missingCoords.length > 0 && (
          <p className="flex items-start gap-1.5 text-xs text-amber-800">
            <MapPin size={13} className="mt-0.5 shrink-0" />
            {sprintf(
              _x('Paste the Google Maps link to enable the map and "Near me" for: %s', '%s: location names', 'digispot-ai'),
              missingCoords.map((p) => p.businessName).join(', '),
            )}
          </p>
        )}
      </CardContent>
    </Card>
  );
}
