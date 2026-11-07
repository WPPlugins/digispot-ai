import { __ } from '@wordpress/i18n';
import { AddonSlot } from '../../sdk/AddonSlot';
import { useAddonRegistry } from '../../sdk/hooks';
import { slotEntries } from '../../sdk/registry';
import type { Overview } from '../../api/overviewApi';
import { Band, CELL, CellHead } from './Band';
import { LockedProCell } from './LockedProCell';

/** "How do you compare with competitors?" — Pro's cell, a quiet locked cell, or nothing. */
export function CompetitorsBand({ connections }: { connections: Overview['connections'] }) {
  const reg = useAddonRegistry();
  const has = slotEntries('overview.competitors', reg).length > 0;
  const locked = !has && connections.teasers && !connections.pro;
  if (!has && !locked) return null;
  return (
    <Band question={__('How do you compare with competitors?', 'digispot-ai')} to="/search-ai/competitors" cta={__('Competitors', 'digispot-ai')}>
      {has ? (
        <AddonSlot name="overview.competitors" />
      ) : (
        <div className={CELL}>
          <CellHead label={__('Competitors', 'digispot-ai')} />
          <LockedProCell className="mt-2" text={__('Compare your site with up to 4 competitors: pages, keywords in the top 10, AI answers and linking sites.', 'digispot-ai')} to="/search-ai/competitors" />
        </div>
      )}
    </Band>
  );
}

export default CompetitorsBand;
