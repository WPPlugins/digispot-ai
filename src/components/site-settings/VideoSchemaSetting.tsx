import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { ToggleSwitch } from '../ui/toggle-switch';
import { apiCall, apiSend } from '../../api/getApi';

/** "Add video schema automatically" (option digispot_video_schema, server: includes/video/rest.php). */
export function VideoSchemaSetting() {
  const [auto, setAuto] = useState<boolean | null>(null);
  const [error, setError] = useState(false);

  useEffect(() => {
    apiCall<{ auto: boolean }>('/schema/video-settings')
      .then((d) => setAuto(d.auto))
      .catch(() => setAuto(null));
  }, []);

  if (null === auto) return null;
  return (
    <div className="rounded-xl border border-gray-200 bg-white p-4">
      <ToggleSwitch
        id="digispot-video-schema-auto"
        label={__('Add video schema automatically', 'digispot-ai')}
        checked={auto}
        onChange={(on) => {
          setError(false);
          apiSend<{ auto: boolean }>('/schema/video-settings', { auto: on })
            .then((d) => setAuto(d.auto))
            .catch(() => setError(true));
        }}
      />
      <p className="mt-1 text-xs text-gray-500">
        {__('Pages with a YouTube, Vimeo or other video get VideoObject schema with the video’s title, thumbnail and date, so they can show in Google’s video results. A Video type you choose on a page always wins.', 'digispot-ai')}
      </p>
      {error && <p className="mt-1 text-xs text-red-700">{__('Could not save. Please try again.', 'digispot-ai')}</p>}
    </div>
  );
}
