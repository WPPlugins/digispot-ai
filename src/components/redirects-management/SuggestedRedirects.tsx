import { useEffect, useState } from 'react';
import { Lightbulb, Check, X } from 'lucide-react';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../ui/card';
import { Button } from '../ui/button';
import AppNotice from '../ui/app-notice';
import { redirectsApi, type RedirectSuggestion } from '../../api/handleRedirects';
import { __ } from '@wordpress/i18n';

/**
 * Redirects Digispot suggests for URLs that just stopped working (a product
 * moved to draft or the trash). Nothing is created until the owner accepts.
 * Renders nothing when there are no suggestions.
 */
export function SuggestedRedirects({ onAccepted }: { onAccepted: () => void }) {
  const [items, setItems] = useState<RedirectSuggestion[]>([]);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    redirectsApi.getSuggestions().then(setItems).catch(() => setItems([]));
  }, []);

  if (items.length === 0) return null;

  const act = async (item: RedirectSuggestion, accept: boolean) => {
    setBusy(item.id);
    setError(null);
    try {
      if (accept) {
        await redirectsApi.acceptSuggestion(item.id);
        onAccepted();
      } else {
        await redirectsApi.dismissSuggestion(item.id);
      }
      setItems((list) => list.filter((i) => i.id !== item.id));
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not update the suggestion.', 'digispot-ai'));
    } finally {
      setBusy(null);
    }
  };

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2">
          <Lightbulb size={16} className="text-amber-500" />
          {__('Suggested redirects', 'digispot-ai')}
        </CardTitle>
        <CardDescription>
          {__('These pages stopped working recently. Send visitors and search engines to the closest page instead of a 404.', 'digispot-ai')}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-2">
        {error && <AppNotice variant="error" message={error} onDismiss={() => setError(null)} />}
        {items.map((item) => (
          <div key={item.id} className="flex flex-col gap-2 rounded-md border border-gray-200 px-3 py-2 sm:flex-row sm:items-center">
            <div className="min-w-0 flex-1">
              <p className="truncate text-sm font-medium text-gray-900">{item.title || item.source}</p>
              <p className="truncate text-xs text-gray-600">
                <code className="rounded bg-gray-100 px-1">{item.source}</code>
                {' → '}
                <span className="break-all">{item.target}</span>
              </p>
              <p className="text-2xs text-gray-500">{item.reason}</p>
            </div>
            <div className="flex shrink-0 gap-2">
              <Button size="sm" disabled={busy === item.id} onClick={() => act(item, true)}>
                <Check size={14} />
                {__('Create 301', 'digispot-ai')}
              </Button>
              <Button size="sm" variant="outline" disabled={busy === item.id} onClick={() => act(item, false)}>
                <X size={14} />
                {__('Dismiss', 'digispot-ai')}
              </Button>
            </div>
          </div>
        ))}
      </CardContent>
    </Card>
  );
}
