import type React from 'react';
import { Link } from 'react-router-dom';
import { __, _n, sprintf, _x } from '@wordpress/i18n';
import { ScoreGauge } from '../ui/ScoreGauge';
import { timeAgo } from '../../lib/time';
import type { Overview } from '../../api/overviewApi';
import { CELL, CellHead, DeltaChip, fmt } from './Band';
import { SourceChip } from './SourceChip';

const TILE = 'flex min-w-0 items-center gap-2.5 rounded-md bg-gray-50 px-2.5 py-2';

function Tile({ to, children }: { to: string | null; children: React.ReactNode }) {
  return to ? (
    <Link to={to} className={`${TILE} hover:bg-gray-100`}>
      {children}
    </Link>
  ) : (
    <div className={TILE}>{children}</div>
  );
}

/**
 * The two health scores side by side, never merged: site health (site-wide
 * setup, checked once) and the page audit (average of every audited page).
 */
export function HealthCard({ health, auditRunning, onRunAudit }: { health: Overview['health']; auditRunning: boolean; onRunAudit: () => void }) {
  const { site, audit } = health;
  return (
    <div className={CELL}>
      <CellHead label={__('Health', 'digispot-ai')} info={__('Two separate scores. Site health checks site-wide setup such as HTTPS, sitemap and robots. The page audit is the average score of your audited pages.', 'digispot-ai')} to="/seo-audit" cta={__('SEO Audit', 'digispot-ai')} />
      <div className="mt-2.5 grid grid-cols-2 gap-2 [--ds-gauge:56px] min-[1600px]:[--ds-gauge:64px]">
        <Link to="/seo-audit" className="flex min-w-0 items-center gap-2.5 rounded-md bg-gray-50 px-2.5 py-2 hover:bg-gray-100">
          <ScoreGauge score={site.score} size={64} strokeWidth={7} diameter="var(--ds-gauge)" />
          <div className="min-w-0">
            <div className="text-xs font-semibold text-gray-900">{__('Site health', 'digispot-ai')}</div>
            <div className="mt-0.5 text-2xs text-gray-600">
              {site.score == null
                ? __('Not checked yet', 'digispot-ai')
                : site.failing > 0
                  ? sprintf(_n('%s check needs attention', '%s checks need attention', site.failing, 'digispot-ai'), fmt(site.failing))
                  : __('All site checks pass', 'digispot-ai')}
            </div>
            {site.checked_at && <div className="text-2xs text-gray-500">{sprintf(_x('Checked %s', '%s: relative time', 'digispot-ai'), timeAgo(site.checked_at))}</div>}
          </div>
        </Link>
        <Tile to={audit.score == null ? null : '/seo-audit'}>
          <ScoreGauge score={audit.score} size={64} strokeWidth={7} diameter="var(--ds-gauge)" />
          <div className="min-w-0">
            <div className="flex items-center gap-1.5 text-xs font-semibold text-gray-900">
              {__('Page audit', 'digispot-ai')}
              <DeltaChip value={audit.delta_28d} suffix="" />
            </div>
            <div className="mt-0.5 text-2xs text-gray-600">
              {audit.score == null
                ? __('No pages audited yet', 'digispot-ai')
                : sprintf(_x('%1$s of %2$s pages audited', '%1$s: audited, %2$s: published', 'digispot-ai'), fmt(audit.analyzed), fmt(audit.total))}
            </div>
            {audit.delta_28d != null && <div className="text-2xs text-gray-500">{__('Change over 28 days', 'digispot-ai')}</div>}
            {audit.score == null && (
              <button type="button" onClick={onRunAudit} disabled={auditRunning} className="mt-1 text-2xs font-medium text-brand-600 hover:underline disabled:opacity-60">
                {auditRunning ? __('Audit running…', 'digispot-ai') : __('Run your first audit', 'digispot-ai')} →
              </button>
            )}
          </div>
        </Tile>
      </div>
      <div className="mt-2">
        <SourceChip source="audit" label={__('Site health + Audit', 'digispot-ai')} />
      </div>
    </div>
  );
}

export default HealthCard;
