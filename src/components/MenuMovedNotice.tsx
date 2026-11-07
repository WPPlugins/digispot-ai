import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import AppNotice from './ui/app-notice';
import { Button } from './ui/button';
import { canAccess } from '../lib/access';
import { visibleMenuMoves } from '../lib/menu-moves';
import { dismissMenuNotice } from '../api/menuNoticeApi';

/**
 * One-time notice after an update from a version before the 1.0.3 menu
 * (window.digispotAiData.menuNotice, Digispot_Menu_Notice). Closing it, or following
 * one of its links, records it as seen for this user.
 */
const MenuMovedNotice: React.FC = () => {
  const [open, setOpen] = useState(() => window.digispotAiData?.menuNotice === true);
  if (!open) return null;
  const moves = visibleMenuMoves(canAccess, window.digispotAiData?.elementor === true);
  const dismiss = () => {
    setOpen(false);
    // Best effort: if it fails, the notice simply shows again on the next visit.
    dismissMenuNotice().catch(() => undefined);
  };

  return (
    <AppNotice
      variant="info"
      title={__('The Digispot AI menu is reorganised', 'digispot-ai')}
      message={__('Some tools moved so each one sits with the work it belongs to. Here is where to find them:', 'digispot-ai')}
      onDismiss={dismiss}
      className="mb-4"
    >
      <ul className="mt-2 grid max-w-4xl grid-cols-1 gap-x-6 gap-y-1 text-[13px] leading-5 lg:grid-cols-2">
        {moves.map((m) => (
          <li key={m.id} className="flex min-w-0 items-baseline gap-1.5">
            <span className="min-w-0 text-gray-600">{m.from}</span>
            <ArrowRight size={12} className="shrink-0 self-center text-gray-400" aria-label={__('now', 'digispot-ai')} />
            <Link to={m.path} onClick={dismiss} className="shrink-0 font-medium !text-brand-600 hover:underline">
              {m.to}
            </Link>
          </li>
        ))}
      </ul>
      <div className="mt-3 flex items-center gap-3">
        <Button size="sm" variant="outline" className="h-8" onClick={dismiss}>
          {__('Got it', 'digispot-ai')}
        </Button>
        <span className="text-[13px] text-gray-600">{__('Old links and bookmarks still work.', 'digispot-ai')}</span>
      </div>
    </AppNotice>
  );
};

export default MenuMovedNotice;
