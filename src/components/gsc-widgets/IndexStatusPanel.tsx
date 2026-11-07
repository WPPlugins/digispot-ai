import { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ScanSearch, RefreshCw, AlertTriangle, Info } from 'lucide-react';
import {
  getIndexStatusSummary,
  getIndexStatusList,
  inspectPostIndex,
  type IndexBucket,
  type IndexStatusRow,
  type IndexStatusSummary,
} from '../../api/googleApi';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

const BUCKETS: Array<{ key: IndexBucket; label: string; tone: string }> = [
  { key: 'indexed', label: __('Indexed', 'digispot-ai'), tone: 'text-emerald-700 bg-emerald-50 border-emerald-200' },
  { key: 'not_indexed', label: __('Not indexed', 'digispot-ai'), tone: 'text-red-700 bg-red-50 border-red-200' },
  { key: 'excluded', label: __('Excluded', 'digispot-ai'), tone: 'text-amber-700 bg-amber-50 border-amber-200' },
  { key: 'unknown', label: __('Unknown', 'digispot-ai'), tone: 'text-gray-600 bg-gray-50 border-gray-200' },
];
const TONE = Object.fromEntries(BUCKETS.map((b) => [b.key, b])) as Record<IndexBucket, (typeof BUCKETS)[number]>;

function ago(iso: string | null): string {
  if (!iso) return '—';
  const d = Math.floor((Date.now() - new Date(iso).getTime()) / 86400000);
  return d <= 0 ? __('today', 'digispot-ai') : d === 1 ? __('yesterday', 'digispot-ai') : sprintf(_nx('%s day ago', '%s days ago', d, '%s: number of days', 'digispot-ai'), d);
}

/**
 * Index status (P3-04): Google's own verdict per page from the URL Inspection
 * API, filled in the background within a daily budget. Sits under the existing
 * Index Coverage card, which keeps its inferred numbers.
 */
export default function IndexStatusPanel() {
  const [summary, setSummary] = useState<IndexStatusSummary | null>(null);
  // ?bucket=not_indexed (the Overview's "N not indexed" link) opens the list filtered.
  const [searchParams] = useSearchParams();
  const [bucket, setBucket] = useState<IndexBucket | ''>(() => {
    const b = searchParams.get('bucket');
    return BUCKETS.some((x) => x.key === b) ? (b as IndexBucket) : '';
  });
  const [rows, setRows] = useState<IndexStatusRow[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async (b: IndexBucket | '') => {
    setLoading(true);
    try {
      const [s, list] = await Promise.all([getIndexStatusSummary(), getIndexStatusList(b, 1, 25)]);
      setSummary(s);
      setRows(list.rows);
      setTotal(list.total);
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Could not load index status.', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load(bucket);
  }, [load, bucket]);

  const inspect = async (postId: number) => {
    setBusy(postId);
    setError(null);
    try {
      const { status } = await inspectPostIndex(postId);
      setRows((rs) => rs.map((r) => (r.post_id === postId ? status : r)));
      getIndexStatusSummary().then(setSummary).catch(() => {});
    } catch (e) {
      setError(e instanceof Error ? e.message : __('Inspection failed.', 'digispot-ai'));
    } finally {
      setBusy(null);
    }
  };

  if (summary && !summary.connected) return null; // parent tab already shows the connect state

  return (
    <div className="bg-white rounded-card border border-gray-200 shadow-card">
      <div className="p-4 border-b border-gray-200 flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          <ScanSearch size={18} className="text-blue-600" />
          <h3 className="text-base font-semibold text-gray-900">{__('Index status', 'digispot-ai')}</h3>
          <span className="text-xs text-gray-500">{__('Google\'s verdict per page (URL Inspection)', 'digispot-ai')}</span>
        </div>
        <button onClick={() => load(bucket)} className="text-xs text-blue-600 hover:text-blue-700 flex items-center">
          <RefreshCw size={14} className="mr-1" /> {__('Refresh', 'digispot-ai')}
        </button>
      </div>

      <div className="p-4 space-y-3">
        {summary && (
          <div className="flex flex-wrap items-center gap-2">
            <button
              onClick={() => setBucket('')}
              className={`rounded-full border px-2.5 py-1 text-xs font-medium ${bucket === '' ? 'border-blue-300 bg-blue-50 text-blue-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}
            >
              {sprintf(_x('All inspected · %s', '%s: inspected', 'digispot-ai'), summary.inspected)}
            </button>
            {BUCKETS.map((b) => (
              <button
                key={b.key}
                onClick={() => setBucket(b.key)}
                className={`rounded-full border px-2.5 py-1 text-xs font-medium ${bucket === b.key ? 'ring-2 ring-blue-200 ' : ''}${b.tone}`}
              >
                {b.label} · {summary.counts[b.key]}
              </button>
            ))}
            <span className="ml-auto text-2xs text-gray-500">
              {summary.not_inspected > 0
                ? sprintf(_x('%1$s of %2$s pages still queued · %3$s/%4$s checks used today', '%1$s: pages not checked yet, %2$s: published pages, %3$s: checks used, %4$s: daily check budget', 'digispot-ai'), summary.not_inspected, summary.published, summary.quota.used_today, summary.quota.budget)
                : sprintf(_x('%1$s/%2$s checks used today', '%1$s: checks used, %2$s: daily check budget', 'digispot-ai'), summary.quota.used_today, summary.quota.budget)}
              {summary.quota.paused_until ? ' · ' + __('paused until tomorrow (Google quota)', 'digispot-ai') : ''}
            </span>
          </div>
        )}

        {error && (
          <p className="text-xs text-red-600 flex items-center gap-1">
            <AlertTriangle size={12} /> {error}
          </p>
        )}

        {loading ? (
          <div className="h-24 flex items-center justify-center text-sm text-gray-500">
            <RefreshCw size={16} className="animate-spin mr-2" /> {__('Loading index status…', 'digispot-ai')}
          </div>
        ) : rows.length === 0 ? (
          <div className="py-6 text-center">
            <p className="text-sm font-medium text-gray-800">
              {summary && summary.inspected === 0 ? __('Inspections are queued', 'digispot-ai') : __('No pages in this group', 'digispot-ai')}
            </p>
            <p className="text-xs text-gray-500 mt-1 max-w-md mx-auto">
              {summary && summary.inspected === 0
                ? __('Pages are checked in the background, a batch twice a day within your daily budget. Use "Inspect now" on any page for an immediate answer.', 'digispot-ai')
                : __('Pick another group above.', 'digispot-ai')}
            </p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-gray-50 border-b border-gray-200 text-xs text-gray-700">
                <tr>
                  <th className="px-3 py-2 text-left font-semibold">{__('Page', 'digispot-ai')}</th>
                  <th className="px-3 py-2 text-left font-semibold">{__('Status', 'digispot-ai')}</th>
                  <th className="px-3 py-2 text-left font-semibold">{__('Google says', 'digispot-ai')}</th>
                  <th className="px-3 py-2 text-left font-semibold">{__('Last crawl', 'digispot-ai')}</th>
                  <th className="px-3 py-2" />
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {rows.map((r) => (
                  <tr key={r.post_id} className="align-top hover:bg-gray-50">
                    <td className="px-3 py-2.5">
                      <Link to={`/seo-audit/${r.post_id}`} className="font-medium text-gray-900 hover:text-blue-700">
                        {r.title || r.url}
                      </Link>
                      <div className="text-3xs text-gray-400 truncate max-w-[280px]">{r.url}</div>
                    </td>
                    <td className="px-3 py-2.5">
                      <span className={`rounded border px-1.5 py-px text-3xs font-bold uppercase ${TONE[r.bucket].tone}`}>{TONE[r.bucket].label}</span>
                      {r.canonical_mismatch && (
                        <div className="mt-1 text-3xs text-amber-700" title={sprintf(_x('Google chose %s', '%s: google canonical', 'digispot-ai'), r.google_canonical)}>
                          {__('Google picked a different canonical', 'digispot-ai')}
                        </div>
                      )}
                    </td>
                    <td className="px-3 py-2.5 text-xs text-gray-600 max-w-[260px]">
                      {r.coverage_state || (r.error ? '' : '—')}
                      {r.error && <div className="text-3xs text-red-600 truncate" title={r.error}>{sprintf(_x('Last check failed: %s', '%s: error', 'digispot-ai'), r.error)}</div>}
                      {r.robots_state === 'DISALLOWED' && <div className="text-3xs text-red-600">{__('Blocked by robots.txt', 'digispot-ai')}</div>}
                    </td>
                    <td className="px-3 py-2.5 text-xs text-gray-600 whitespace-nowrap">
                      {ago(r.last_crawled_at)}
                      <div className="text-3xs text-gray-400">{sprintf(_x('checked %s', '%s: ago', 'digispot-ai'), ago(r.inspected_at))}</div>
                    </td>
                    <td className="px-3 py-2.5 text-right">
                      <button
                        onClick={() => inspect(r.post_id)}
                        disabled={busy === r.post_id}
                        className="rounded-md border border-gray-300 bg-white px-2 py-1 text-xs font-medium text-gray-700 hover:border-blue-300 hover:text-blue-700 disabled:opacity-60"
                      >
                        {busy === r.post_id ? __('Inspecting…', 'digispot-ai') : __('Inspect now', 'digispot-ai')}
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            {total > rows.length && <p className="mt-2 text-2xs text-gray-500">{sprintf(_x('Showing %1$s of %2$s.', '%1$s: rows count, %2$s: total', 'digispot-ai'), rows.length, total)}</p>}
          </div>
        )}

        <p className="text-xs text-gray-500 flex items-start gap-1.5">
          <Info size={13} className="mt-px shrink-0 text-gray-400" />
          {__('Uses Google\'s URL Inspection API with your Search Console connection (2,000 checks a day per property). Background checks stay within a daily budget so manual inspections always have room.', 'digispot-ai')}
        </p>
      </div>
    </div>
  );
}
