import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { CheckCircle2, Cloud, ExternalLink, Gauge } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { Card, CardContent } from './ui/card';
import { Button } from './ui/button';
import { getCloudStatus, type CloudStatus } from '../api/cloudAPI';

interface CloudFeatureShowcaseProps {
  feature: 'full-site-crawl' | 'core-web-vitals';
}

const APP_URL = 'https://app.digispot.ai/?utm_source=wp_plugin&utm_medium=audit_fullsite&utm_campaign=cloud_crawl';

/**
 * A feature that runs on the Digispot AI cloud rather than in WordPress: what it does, what it
 * needs and where to start it. Plain facts only; no sample numbers, so nothing can be mistaken
 * for this site's own results.
 */
export const CloudFeatureShowcase: React.FC<CloudFeatureShowcaseProps> = ({ feature }) => {
  const [status, setStatus] = useState<CloudStatus | null>(null);
  useEffect(() => {
    getCloudStatus()
      .then(setStatus)
      .catch(() => setStatus(null));
  }, []);
  const connected = !!status?.connected;
  const isCrawl = feature === 'full-site-crawl';

  const title = isCrawl ? __('Full-site crawl', 'digispot-ai') : __('Core Web Vitals from real visitors', 'digispot-ai');
  const intro = isCrawl
    ? __('The On-page Audit checks each page from inside WordPress. A full-site crawl follows every link from the outside, the way a search engine does, so it can also find problems between pages. It runs on Digispot AI, not on your server.', 'digispot-ai')
    : __('Loading speed, responsiveness and layout stability as measured for real Chrome visitors to this site (Google’s Chrome UX Report). Free with a Digispot AI account.', 'digispot-ai');
  const checks = isCrawl
    ? [
        __('Broken links and redirect chains across the whole site', 'digispot-ai'),
        __('Orphan pages that no other page links to', 'digispot-ai'),
        __('Pages buried too many clicks from the home page', 'digispot-ai'),
        __('Sitemap pages that the crawl cannot reach, and reachable pages missing from the sitemap', 'digispot-ai'),
      ]
    : [
        __('Largest Contentful Paint, Interaction to Next Paint and Cumulative Layout Shift', 'digispot-ai'),
        __('Mobile and desktop, with Google’s good / needs improvement / poor rating', 'digispot-ai'),
        __('Field data for your origin, not a single lab test', 'digispot-ai'),
      ];

  return (
    <div className="max-w-3xl">
      <Card>
        <CardContent className="flex flex-col gap-4 p-5">
          <div className="flex items-start gap-3">
            <span className="mt-0.5 rounded-md bg-brand-50 p-2 text-brand-700">{isCrawl ? <Cloud size={18} /> : <Gauge size={18} />}</span>
            <div>
              <h2 className="text-base font-semibold text-gray-900">{title}</h2>
              <p className="mt-1 text-sm text-gray-700">{intro}</p>
            </div>
          </div>

          <div>
            <p className="text-xs font-semibold text-gray-900">{isCrawl ? __('What it checks', 'digispot-ai') : __('What you get', 'digispot-ai')}</p>
            <ul className="mt-1.5 space-y-1.5">
              {checks.map((c) => (
                <li key={c} className="flex items-start gap-2 text-sm text-gray-700">
                  <CheckCircle2 size={15} className="mt-0.5 shrink-0 text-brand-600" aria-hidden />
                  {c}
                </li>
              ))}
            </ul>
          </div>

          <div className="flex flex-wrap items-center gap-3 border-t border-gray-100 pt-4">
            {isCrawl ? (
              <>
                <Button asChild>
                  <a href={APP_URL} target="_blank" rel="noreferrer">
                    {__('Open Digispot AI', 'digispot-ai')} <ExternalLink />
                  </a>
                </Button>
                <p className="text-xs text-gray-600">
                  {connected
                    ? __('Your Digispot AI account is connected. Start the crawl there.', 'digispot-ai')
                    : __('Needs a Digispot AI account. Sign in there to start a crawl.', 'digispot-ai')}
                </p>
              </>
            ) : (
              <>
                <Button asChild>
                  <Link to="/settings/connections">{__('Connect your account', 'digispot-ai')}</Link>
                </Button>
                <p className="text-xs text-gray-600">{__('In Settings → Connections. Sites with too few Chrome visitors have no field data yet.', 'digispot-ai')}</p>
              </>
            )}
          </div>
        </CardContent>
      </Card>
    </div>
  );
};

export default CloudFeatureShowcase;
