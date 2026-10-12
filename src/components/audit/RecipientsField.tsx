import React, { useState } from 'react';
import { X } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';

interface RecipientsFieldProps {
  recipients: string[];
  /** Who gets the email when the list is empty (the site admin email). */
  fallback?: string;
  max?: number;
  disabled?: boolean;
  onChange: (recipients: string[]) => void;
}

/** Email recipient chips + add box, shared by the alert and report email cards. */
export const RecipientsField: React.FC<RecipientsFieldProps> = ({ recipients, fallback, max = 5, disabled = false, onChange }) => {
  const [draft, setDraft] = useState('');

  const add = () => {
    const email = draft.trim();
    if (!email) return;
    setDraft('');
    onChange(Array.from(new Set([...recipients, email])));
  };

  return (
    <div>
      <p className="mb-1.5 text-2xs font-semibold uppercase tracking-wider text-gray-400">{__('Recipients', 'digispot-ai')}</p>
      <div className="flex flex-wrap items-center gap-1.5">
        {recipients.length === 0 && (
          <span className="text-xs text-gray-500">
            {sprintf(_x('No recipients set — uses the site admin email (%s).', '%s: effective recipients', 'digispot-ai'), fallback ?? __('not set', 'digispot-ai'))}
          </span>
        )}
        {recipients.map((email) => (
          <span key={email} className="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2 py-0.5 text-2xs font-medium text-gray-700">
            {email}
            <button
              type="button"
              onClick={() => onChange(recipients.filter((r) => r !== email))}
              disabled={disabled}
              className="text-gray-400 hover:text-gray-700"
              aria-label={sprintf(_x('Remove %s', '%s: email', 'digispot-ai'), email)}
            >
              <X size={10} />
            </button>
          </span>
        ))}
      </div>
      {recipients.length < max && (
        <div className="mt-2 flex items-center gap-2">
          <input
            type="email"
            value={draft}
            onChange={(e) => setDraft(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault();
                add();
              }
            }}
            placeholder={__('name@example.com', 'digispot-ai')}
            aria-label={__('Add a recipient', 'digispot-ai')}
            className="w-56 max-w-full rounded-md border border-gray-200 px-2.5 py-1.5 text-xs focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-200"
          />
          <button
            type="button"
            onClick={add}
            disabled={disabled || !draft.trim()}
            className="text-xs font-semibold text-brand-600 hover:text-brand-700 disabled:opacity-50"
          >
            {__('Add', 'digispot-ai')}
          </button>
        </div>
      )}
    </div>
  );
};

export default RecipientsField;
