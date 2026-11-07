import { Link } from 'react-router-dom';
import { __, _n, sprintf } from '@wordpress/i18n';
import type { Overview, Severity } from '../../api/overviewApi';
import { CELL, CellFallback, CellHead, fmt, HUE } from './Band';
import { SEVERITY } from './DoNextList';
import { SourceChip } from './SourceChip';

/** Severity band → the audit's own severity filter (high and medium are both warnings there). */
const BAND_FILTER: Record<Severity, string> = { critical: 'critical', high: 'warning', medium: 'warning', low: 'info' };
const ORDER: Severity[] = ['critical', 'high', 'medium', 'low'];

const scoreColor = (s: number | null) => (s == null ? HUE.gray : s >= 80 ? HUE.green : s >= 50 ? HUE.amber : HUE.red);

type Props = { issues: Overview['issues']; onRetry: () => void; onRunAudit: () => void; className?: string };

/** Issues by severity: four bands as a 2×2 that fills the card beside Do next (types of issue, pages affected). */
export function IssuesSeverity({ issues, onRetry, onRunAudit, className = '' }: Props) {
  const d = issues.data;
  return (
    <div className={`${CELL} flex flex-col ${className}`}>
      <CellHead label={__('Issues by severity', 'digispot-ai')} info={__('Open audit issues on published pages. High and medium split warnings by how far below the bar a page scores.', 'digispot-ai')} to="/seo-audit/issues" cta={__('Issues', 'digispot-ai')} />
      {issues.state === 'ok' && d ? (
        <div className="mt-2.5 grid flex-1 grid-cols-2 gap-2">
          {ORDER.map((k) => {
            const b = d.bands[k] ?? { issues: 0, types: 0, pages: 0 };
            return (
              <Link key={k} to={`/seo-audit/issues?severity=${BAND_FILTER[k]}`} className={`flex min-w-0 flex-col rounded-md bg-gray-50 px-2.5 py-2 hover:bg-gray-100 ${b.types === 0 ? 'opacity-60' : ''}`}>
                <span className="flex items-center gap-1.5 text-2xs text-gray-600">
                  <i className="h-2 w-2 shrink-0 rounded-full" style={{ background: SEVERITY[k].color }} />
                  {SEVERITY[k].label}
                </span>
                <span className="mt-auto block pt-0.5 text-xl font-semibold leading-tight tabular-nums text-gray-900">{fmt(b.types)}</span>
                <span className="block truncate text-2xs text-gray-500">{sprintf(_n('%s page', '%s pages', b.pages, 'digispot-ai'), fmt(b.pages))}</span>
              </Link>
            );
          })}
        </div>
      ) : (
        <CellFallback state={issues.state} onRetry={onRetry} onRunAudit={onRunAudit} />
      )}
      <div className="mt-auto flex items-center justify-between gap-2 pt-2">
        <SourceChip source="audit" />
        {issues.state === 'ok' && <span className="text-2xs text-gray-500">{__('Number = types of issue found.', 'digispot-ai')}</span>}
      </div>
    </div>
  );
}

function PackHead() {
  return (
    <div className="grid grid-cols-[120px_1fr_44px_40px] gap-2 text-3xs text-gray-500">
      <span />
      <span>{__('Open issues', 'digispot-ai')}</span>
      <span className="text-right">{__('Issues', 'digispot-ai')}</span>
      <span className="text-right">{__('Score', 'digispot-ai')}</span>
    </div>
  );
}

/** Issues by audit category: average score and open issues, two columns. */
export function IssuesCategories({ issues, onRetry, onRunAudit, className = '' }: Props) {
  const packs = issues.data?.packs ?? [];
  const maxIssues = Math.max(1, ...packs.map((p) => p.issues));
  const half = Math.ceil(packs.length / 2);
  const cols = [packs.slice(0, half), packs.slice(half)].filter((c) => c.length);
  return (
    <div className={`${CELL} ${className}`}>
      <CellHead label={__('By category', 'digispot-ai')} info={__('Average score and open issues for each audit category you have switched on.', 'digispot-ai')} to="/seo-audit" cta={__('SEO Audit', 'digispot-ai')} />
      {issues.state === 'ok' && packs.length ? (
        <div className="mt-2.5 grid grid-cols-2 gap-x-6 gap-y-1">
          {cols.map((col, ci) => (
            <div key={ci} className="min-w-0 space-y-0.5">
              <PackHead />
              {col.map((p) => (
                <Link key={p.id} to={`/seo-audit?pack=${encodeURIComponent(p.id)}`} className="-mx-1 grid grid-cols-[120px_1fr_44px_40px] items-center gap-2 rounded px-1 py-0.5 hover:bg-gray-50">
                  <span className="truncate text-xs text-gray-700">{p.label}</span>
                  <span className="h-1.5 overflow-hidden rounded-full bg-gray-100">
                    <span className="block h-full rounded-full bg-brand-500" style={{ width: `${p.issues ? Math.max(2, (p.issues / maxIssues) * 100) : 0}%` }} />
                  </span>
                  <span className="text-right text-xs tabular-nums text-gray-900">{fmt(p.issues)}</span>
                  <span className="text-right text-xs font-semibold tabular-nums" style={{ color: scoreColor(p.score) }}>
                    {p.score == null ? '—' : p.score}
                  </span>
                </Link>
              ))}
            </div>
          ))}
        </div>
      ) : (
        <CellFallback state={issues.state === 'ok' ? 'empty' : issues.state} onRetry={onRetry} onRunAudit={onRunAudit} />
      )}
      <div className="pt-2">
        <SourceChip source="audit" />
      </div>
    </div>
  );
}
