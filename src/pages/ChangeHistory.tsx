import React from 'react';
import { History } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { PageHeader } from '../components/ui/page-header';
import { ChangeHistoryList } from '../components/change-history/ChangeHistoryList';

/** SEO Audit → Change history: every SEO field change on the site, with undo. */
const ChangeHistory: React.FC = () => (
  <div>
    <PageHeader
      title={__('Change history', 'digispot-ai')}
      description={__('Every SEO change on your site — from the editor, bulk edits, AI, one-click fixes, imports and AI agents — with one-click undo. Kept for 180 days.', 'digispot-ai')}
      icon={<History size={16} />}
    />
    <ChangeHistoryList />
  </div>
);

export default ChangeHistory;
