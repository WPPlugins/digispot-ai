import { Link } from 'react-router-dom';
import { __ } from '@wordpress/i18n';
import { CrownIcon } from '../ui/premium-mark';

/**
 * A Pro cell when Pro is not installed: what the cell would show and where it lives.
 * Factual and quiet: no sample numbers, no banner. Only rendered when Pro teasers are on.
 */
export function LockedProCell({ text, to, className = '' }: { text: string; to: string; className?: string }) {
  return (
    <div className={`flex flex-col gap-1.5 ${className}`}>
      <p className="flex items-start gap-1.5 text-xs leading-snug text-gray-700">
        <CrownIcon size={13} className="mt-0.5" />
        <span>{text}</span>
      </p>
      <Link to={to} className="text-2xs font-medium text-brand-600 hover:underline">
        {__('Included in every paid Digispot AI plan', 'digispot-ai')} →
      </Link>
    </div>
  );
}

export default LockedProCell;
