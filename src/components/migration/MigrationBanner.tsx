import { useState, useEffect } from 'react';
import { ChevronDown, ChevronUp, ArrowRight, CheckCircle, Import, AlertTriangle, Download, Info } from 'lucide-react';
import { useMigrationSources } from '../../hooks/useMigrationSources';
import { Button } from '../ui/button';
import { SwitchOffButton } from './SwitchOffButton';
import { COEXIST_HEADLINE, coexistBody, coexistCompact } from '../../lib/coexistCopy';
import { leftBehindCount, type MigrationSource } from '../../api/migrationApi';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

type Variant = 'dashboard' | 'page' | 'compact';

interface MigrationBannerProps {
  /**
   * dashboard: "data found" banner (nothing while another plugin prints the tags).
   * page: coexistence prompt (Settings → Migration).
   * compact: one line for a single page's SEO screen.
   */
  variant?: Variant;
  /** Run the import in place instead of linking to Settings → Migration. */
  onImport?: (source: MigrationSource) => void;
  /** Bump to make the banner re-read the sources (e.g. after an import). */
  refreshKey?: number;
}

const DATA_DISMISS_KEY = 'digispot_migration_banner_dismissed';

const readLocal = (key: string): string | null => {
  try {
    return localStorage.getItem(key);
  } catch {
    return null;
  }
};
const writeLocal = (key: string, value: string) => {
  try {
    localStorage.setItem(key, value);
  } catch {
    /* private mode */
  }
};

const migrationHref = (sourceId?: string | null) =>
  `#/settings/migration${sourceId ? `?source=${encodeURIComponent(sourceId)}` : ''}`;

/**
 * One prompt for "your old SEO plugin": while another SEO plugin prints the
 * SEO tags, it leads to the import and then to switching that plugin off;
 * otherwise (Dashboard only) it points at data waiting to be imported.
 */
export function MigrationBanner({ variant = 'dashboard', onImport, refreshKey = 0 }: MigrationBannerProps) {
  const { sources, headOwner, headOwnerSource, loading, error, refresh, updateSource } = useMigrationSources();
  const [collapsed, setCollapsed] = useState(false);
  const [dismissedData, setDismissedData] = useState(() => readLocal(DATA_DISMISS_KEY) === 'true');

  useEffect(() => {
    if (refreshKey > 0) void refresh(true);
  }, [refreshKey, refresh]);

  // A failed lookup shows nothing: no error banners for a hint.
  if (loading || error) {
    return null;
  }

  // ---- Another SEO plugin is in charge of the tags ------------------------
  if (headOwner) {
    const owner = headOwner;
    const row = sources.find((s) => s.id === headOwnerSource) ?? null;
    const imported = row?.progress?.status === 'done';
    const changed = !!row?.changed_since_import;
    const importedOn =
      imported && row?.progress?.finished_at ? new Date(row.progress.finished_at * 1000).toLocaleDateString() : undefined;

    if (variant === 'compact') {
      // A quiet note beside the page's own SEO values, not a warning bar.
      return (
        <p className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-2xs text-gray-500">
          <Info size={11} className="shrink-0 text-gray-400" aria-hidden />
          <span className="min-w-0">{coexistCompact(owner)}</span>
          <a
            href={migrationHref(headOwnerSource)}
            className="font-medium hover:underline"
            style={{ color: 'var(--ds-color-primary, #2271b1)' }}
          >
            {!row ? __('What to do', 'digispot-ai') : imported ? sprintf(_x('Switch off %s', '%s: owner', 'digispot-ai'), owner) : sprintf(_x('Import from %s', '%s: owner', 'digispot-ai'), owner)}
          </a>
        </p>
      );
    }

    // The full prompt lives where the move happens (Settings → Migration),
    // not on every screen.
    if (variant === 'dashboard') {
      return null;
    }

    const importAction = row ? (
      onImport ? (
        <Button size="sm" variant={imported ? 'outline' : 'default'} onClick={() => onImport(row)}>
          <Download /> {imported ? __('Import again', 'digispot-ai') : sprintf(_x('Import from %s', '%s: owner', 'digispot-ai'), owner)}
        </Button>
      ) : (
        <a
          href={migrationHref(row.id)}
          className={`inline-flex h-9 items-center gap-2 rounded-md px-3 text-sm font-medium no-underline ${
            imported ? 'border border-gray-300 bg-white text-gray-700 hover:border-gray-400' : 'bg-brand-500 text-white hover:bg-brand-600'
          }`}
        >
          <Download size={16} /> {imported ? __('Import again', 'digispot-ai') : sprintf(_x('Import from %s', '%s: owner', 'digispot-ai'), owner)}
        </a>
      )
    ) : null;

    return (
      <div
        role="status"
        className="rounded-card border border-amber-200 border-l-4 border-l-amber-500 bg-white p-4"
      >
        <div className="flex items-start gap-3">
          <AlertTriangle size={20} className="mt-0.5 shrink-0 text-amber-600" aria-hidden />
          <div className="min-w-0 flex-1">
            <p className="text-sm font-semibold text-gray-900">{COEXIST_HEADLINE}</p>
            <p className="mt-1 text-sm text-gray-700">
              {coexistBody({ owner, imported, importedOn, changedSince: changed, importable: !!row })}
            </p>
            <div className="mt-3 flex flex-wrap items-center gap-2">
              {imported ? (
                <>
                  <SwitchOffButton
                    source={row as MigrationSource}
                    primary={!changed}
                    leftBehind={row?.progress ? leftBehindCount(row.progress.totals) : undefined}
                    onDone={(updated) => {
                      if (updated) updateSource(updated);
                      void refresh(true);
                    }}
                  />
                  {changed && importAction}
                </>
              ) : (
                importAction ?? (
                  <a href="plugins.php" className="text-sm font-medium text-brand-600 hover:underline">
                    {__('Open Plugins', 'digispot-ai')}
                  </a>
                )
              )}
            </div>
          </div>
        </div>
      </div>
    );
  }

  // ---- Data waiting to be imported (Dashboard only) ------------------------
  if (variant !== 'dashboard') {
    return null;
  }

  // Sources with data that haven't been imported yet.
  const pending = sources.filter((s) => s.has_data && s.progress?.status !== 'done');
  if (pending.length === 0 || dismissedData) {
    return null;
  }
  // Lead with an SEO plugin; Redirection alone only handles redirects.
  const seo = pending.filter((s) => s.supports.includes('postmeta'));
  const lead = seo.find((s) => s.active) ?? seo[0] ?? pending[0];
  const name = lead.label;
  const names = pending.map((s) => s.label);
  const found = names.length > 1 ? sprintf(_x('%1$s and %2$s', '%1$s: join, %2$s: names', 'digispot-ai'), names.slice(0, -1).join(', '), names[names.length - 1]) : name;
  const posts = pending.reduce((sum, s) => sum + s.counts.posts, 0);
  const redirects = pending.reduce((sum, s) => sum + s.counts.redirects, 0);

  const handleDismiss = () => {
    writeLocal(DATA_DISMISS_KEY, 'true');
    setDismissedData(true);
  };

  // Collapsed view
  if (collapsed) {
    return (
      <div className="bg-blue-50 border border-blue-200 rounded-card p-3 mb-6">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2">
            <span className="text-sm font-medium text-brand-900">{sprintf(_x('Using %s + Digispot AI', '%s: name', 'digispot-ai'), name)}</span>
            <span className="text-xs bg-blue-100 text-blue-700 px-2 py-0.5 rounded-full">{__('You can consolidate', 'digispot-ai')}</span>
          </div>
          <button
            onClick={() => setCollapsed(false)}
            className="text-blue-600 hover:text-blue-700 text-sm flex items-center gap-1"
          >
            {__('Learn More', 'digispot-ai')} <ChevronDown size={14} />
          </button>
        </div>
      </div>
    );
  }

  // Expanded view
  return (
    <div className="mb-6 rounded-card border border-gray-200 bg-white p-5 shadow-card">
      <div className="flex items-start justify-between mb-4">
        <div className="flex items-center gap-3">
          <div className="flex h-10 w-10 items-center justify-center rounded-md bg-brand-50">
            <Import className="h-5 w-5 text-brand-600" />
          </div>
          <div>
            <h3 className="text-base font-semibold text-gray-900">{sprintf(_x('Using %s + Digispot AI?', '%s: name', 'digispot-ai'), name)}</h3>
            <p className="text-sm text-gray-600">
              {names.length > 1
                ? sprintf(_x('We found SEO data from %s. Bring it into Digispot in one step.', '%s: found', 'digispot-ai'), found)
                : sprintf(_x('You can replace %s completely and get more features', '%s: name', 'digispot-ai'), name)}
            </p>
          </div>
        </div>
        <button onClick={() => setCollapsed(true)} className="text-gray-400 hover:text-gray-600">
          <ChevronUp size={20} />
        </button>
      </div>

      <div className="mb-4">
        <p className="text-sm font-medium text-gray-700 mb-2">{sprintf(_x('Everything %s does, plus:', '%s: name', 'digispot-ai'), name)}</p>
        <ul className="space-y-1.5">
          <li className="flex items-start gap-2 text-sm text-gray-700">
            <CheckCircle size={16} className="text-green-600 mt-0.5 flex-shrink-0" />
            <span>{__('Real-time Google Search Console data', 'digispot-ai')}</span>
          </li>
          <li className="flex items-start gap-2 text-sm text-gray-700">
            <CheckCircle size={16} className="text-green-600 mt-0.5 flex-shrink-0" />
            <span>{__('SEO audit with 75+ checks per page', 'digispot-ai')}</span>
          </li>
          <li className="flex items-start gap-2 text-sm text-gray-700">
            <CheckCircle size={16} className="text-green-600 mt-0.5 flex-shrink-0" />
            <span>{__('AI-powered content optimization', 'digispot-ai')}</span>
          </li>
          {lead.id === 'yoast' && (
            <li className="flex items-start gap-2 text-sm text-gray-700">
              <CheckCircle size={16} className="text-green-600 mt-0.5 flex-shrink-0" />
              <span>{__('Multi-location local SEO, included free', 'digispot-ai')}</span>
            </li>
          )}
        </ul>
      </div>

      {(posts > 0 || redirects > 0) && (
        <div className="bg-white border border-blue-200 rounded-card p-3 mb-4">
          <p className="text-sm text-gray-700">
            <strong>{__('Ready to import:', 'digispot-ai')}</strong>{' '}
            {posts > 0 && redirects > 0
              ? sprintf(
                  _x('%1$s and %2$s', '%1$s: "N pages with SEO data", %2$s: "N redirects"', 'digispot-ai'),
                  sprintf(_nx('%s page with SEO data', '%s pages with SEO data', posts, '%s: number of pages', 'digispot-ai'), posts.toLocaleString()),
                  sprintf(_nx('%s redirect', '%s redirects', redirects, '%s: number of redirects', 'digispot-ai'), redirects.toLocaleString()),
                )
              : posts > 0
                ? sprintf(_nx('%s page with SEO data', '%s pages with SEO data', posts, '%s: number of pages', 'digispot-ai'), posts.toLocaleString())
                : sprintf(_nx('%s redirect', '%s redirects', redirects, '%s: number of redirects', 'digispot-ai'), redirects.toLocaleString())}
          </p>
        </div>
      )}

      <div className="flex items-center gap-3">
        <a
          href={migrationHref(names.length > 1 ? null : lead.id)}
          className="px-4 py-2 bg-blue-600 text-white rounded-md hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 font-medium text-sm flex items-center gap-2 no-underline"
        >
          {names.length > 1 ? __('Import your SEO data', 'digispot-ai') : sprintf(_x('Migrate from %s', '%s: name', 'digispot-ai'), name)} <ArrowRight size={16} />
        </a>
        <button onClick={handleDismiss} className="text-sm text-gray-600 hover:text-gray-800">
          {__('Keep using both', 'digispot-ai')}
        </button>
      </div>
    </div>
  );
}
