import { useEffect, useState } from 'react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { Card, CardContent } from '../ui/card';
import { ToggleSwitch } from '../ui/toggle-switch';
import AppNotice from '../ui/app-notice';
import { toUserApiMessage } from '../../api/apiErrors';
import { getLcpRules, saveLcpRules, type LcpRules } from '../../api/lcpImageApi';

/** Core Web Vitals → Main image rules: "the featured image is the main image" per post type. */
export default function MainImageRules() {
  const [data, setData] = useState<LcpRules | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    getLcpRules()
      .then(setData)
      .catch(() => setData(null));
  }, []);

  if (!data || data.types.length === 0) return null;

  const toggle = async (postType: string, on: boolean) => {
    setError('');
    try {
      setData(await saveLcpRules({ [postType]: { featured_image_is_main: on } }));
    } catch (e) {
      setError(toUserApiMessage(e));
    }
  };

  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <div>
          <h2 className="text-sm font-semibold text-gray-900">{__('Main image rules', 'digispot-ai')}</h2>
          <p className="mt-0.5 text-xs text-gray-500">
            {__('When every page of a type opens with its featured image, switch it on and that image loads first everywhere. Pick a different image for one page in its report.', 'digispot-ai')}
          </p>
        </div>
        {error && <AppNotice variant="error" message={error} />}
        {data.manager ? (
          <p className="text-sm text-gray-600">{sprintf(_x('%s already manages image loading. We left it in charge.', '%s: plugin name', 'digispot-ai'), data.manager)}</p>
        ) : (
          <div className="space-y-1.5">
            {data.types.map((t) => (
              <ToggleSwitch
                key={t.post_type}
                id={`lcp-rule-${t.post_type}`}
                label={sprintf(_x('%s: the featured image is the main image', '%s: post type name', 'digispot-ai'), t.label)}
                checked={t.featured_image_is_main}
                onChange={(on) => toggle(t.post_type, on)}
              />
            ))}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
