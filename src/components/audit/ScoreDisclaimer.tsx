import React from 'react';
import { Info, ArrowUpRight } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { digispotAppUrl } from '../../lib/digispotAppUrl';

/**
 * Local-audit disclaimer for a single page report: the score only reflects
 * what the plugin can check locally, with a link to the Cloud crawl-based
 * audit. Shown only on SeoPageDetail, and only when the site isn't already
 * connected to Digispot Cloud (the caller gates on that).
 */
const CLOUD_AUDIT_URL = digispotAppUrl('/', 'score_disclaimer', 'cloud_audit');

export const ScoreDisclaimer: React.FC<{ className?: string }> = ({ className = '' }) => (
  <p className={`flex items-start gap-1.5 text-2xs leading-snug text-gray-500 ${className}`}>
    <Info size={12} className="mt-0.5 shrink-0 text-gray-400" aria-hidden="true" />
    <span>
      {__('Scores reflect what the plugin can check locally. For a full crawler-based audit,', 'digispot-ai')}
      <a
        href={CLOUD_AUDIT_URL}
        target="_blank"
        rel="noopener noreferrer"
        className="inline-flex items-center gap-0.5 font-semibold text-brand-600 hover:text-brand-700"
      >
        {__('try Digispot AI', 'digispot-ai')}
        <ArrowUpRight size={10} />
      </a>
    </span>
  </p>
);

export default ScoreDisclaimer;
