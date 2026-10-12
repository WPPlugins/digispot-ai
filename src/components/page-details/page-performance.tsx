import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { BarChart3 } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { getConnectionStatus, getPageMetrics, type PageMetrics } from '../../api/googleApi';

interface PagePerformanceProps {
  postId: number;
  /** Scroll this block into view once loaded (the list table's Performance link). */
  focus?: boolean;
}

interface Stat {
  label: string;
  value: string;
}

const formatNumber = (n: number) => n.toLocaleString();

/**
 * Last 7 days of Search Console and Analytics numbers for one page. Renders
 * nothing until Google is connected and the page has synced data.
 */
export function PagePerformance({ postId, focus = false }: PagePerformanceProps) {
  const [metrics, setMetrics] = useState<PageMetrics | null>(null);
  const [connected, setConnected] = useState({ gsc: false, ga4: false });
  const ref = useRef<HTMLElement>(null);

  useEffect(() => {
    let cancelled = false;
    Promise.all([
      getConnectionStatus('gsc'),
      getConnectionStatus('analytics'),
      getPageMetrics(postId, '7d').catch(() => null),
    ]).then(([gsc, ga4, data]) => {
      if (cancelled) return;
      setConnected({ gsc: gsc.connected, ga4: ga4.connected });
      setMetrics(data);
    });
    return () => {
      cancelled = true;
    };
  }, [postId]);

  const hasData = !!metrics?.last_synced?.['7d'] && (connected.gsc || connected.ga4);

  useEffect(() => {
    if (focus && hasData) {
      ref.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  }, [focus, hasData]);

  if (!metrics || !hasData) return null;

  const stats: Stat[] = [];
  if (connected.gsc) {
    const { clicks, impressions, ctr, position } = metrics.metrics.gsc;
    stats.push(
      { label: __('Clicks', 'digispot-ai'), value: formatNumber(clicks) },
      { label: __('Impressions', 'digispot-ai'), value: formatNumber(impressions) },
      { label: __('CTR', 'digispot-ai'), value: `${ctr.toFixed(1)}%` }, // stored as a percent
      { label: __('Avg. position', 'digispot-ai'), value: position > 0 ? position.toFixed(1) : '—' },
    );
  }
  if (connected.ga4) {
    const { sessions, users } = metrics.metrics.ga4;
    stats.push(
      { label: __('Sessions', 'digispot-ai'), value: formatNumber(sessions) },
      { label: __('Users', 'digispot-ai'), value: formatNumber(users) },
    );
  }

  return (
    <section
      ref={ref}
      id="page-performance"
      className={`bg-white rounded-xl border p-4 shadow-xs ${focus ? 'border-brand-300 ring-2 ring-brand-100' : 'border-gray-200/90'}`}
    >
      <div className="flex items-center justify-between gap-2 mb-3">
        <h2 className="text-sm font-semibold text-gray-900 flex items-center gap-1.5">
          <BarChart3 size={14} className="text-brand-600" /> {__('Search performance · last 7 days', 'digispot-ai')}
        </h2>
        <Link to="/performance" className="text-xs font-medium text-brand-600 hover:text-brand-700">
          {__('Site performance', 'digispot-ai')}
        </Link>
      </div>
      <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5">
        {stats.map((s) => (
          <div key={s.label} className="px-3 py-2 bg-gray-50/70 border border-gray-100 rounded-xl">
            <span className="text-3xs font-semibold uppercase tracking-wider text-gray-400 block">{s.label}</span>
            <span className="text-sm font-bold text-gray-800 block mt-0.5">{s.value}</span>
          </div>
        ))}
      </div>
    </section>
  );
}
