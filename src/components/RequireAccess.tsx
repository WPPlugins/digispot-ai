import React from 'react';
import { Lock } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { canAccess, type AccessLevel } from '../lib/access';

const MESSAGES: Record<AccessLevel, string> = {
  workspace: __('Your role does not include the Digispot SEO tools. Ask an administrator to give your role “Use SEO tools” under Settings → Team access.', 'digispot-ai'),
  settings: __('Site-wide SEO settings are managed by administrators and roles given “Change Digispot settings”. Ask an administrator if you need to change this.', 'digispot-ai'),
  admin: __('Only administrators can open this screen.', 'digispot-ai'),
};

/** Shows the screen only to users with the access level (old links show a short explanation instead). */
const RequireAccess: React.FC<{ level: AccessLevel; children: React.ReactNode }> = ({ level, children }) => {
  if (canAccess(level)) {
    return <>{children}</>;
  }
  return (
    <div className="mx-auto mt-10 max-w-lg bg-white border border-gray-200 rounded-card shadow-card p-6 text-center shadow-sm">
      <Lock className="mx-auto mb-3 h-6 w-6 text-gray-400" aria-hidden="true" />
      <p className="text-sm text-gray-700">{MESSAGES[level]}</p>
    </div>
  );
};

export default RequireAccess;
