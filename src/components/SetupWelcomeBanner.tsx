import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { Rocket, X, Sparkles } from 'lucide-react';
import {
  getOnboarding,
  updateOnboarding,
  shouldShowWizardPrompt,
  SETUP_PANEL_HIDE_EVENT,
  type OnboardingState,
} from '../api/onboardingApi';
import { __ } from '@wordpress/i18n';

/**
 * First-run banner for the Setup Wizard.
 * Hidden when complete, permanently suppressed, snoozed, or after Remind later.
 */
export default function SetupWelcomeBanner() {
  const [state, setState] = useState<OnboardingState | null>(null);
  const [hidden, setHidden] = useState(false);
  const markedShown = useRef(false);

  useEffect(() => {
    getOnboarding()
      .then(setState)
      .catch(() => setState(null));
  }, []);

  useEffect(() => {
    const onHide = () => setHidden(true);
    window.addEventListener(SETUP_PANEL_HIDE_EVENT, onHide);
    return () => window.removeEventListener(SETUP_PANEL_HIDE_EVENT, onHide);
  }, []);

  const visible = !hidden && shouldShowWizardPrompt(state) && !state?.dismissed;

  useEffect(() => {
    if (!visible || markedShown.current) return;
    markedShown.current = true;
    updateOnboarding({ wizard_shown: true }).catch(() => {});
  }, [visible]);

  if (!visible) {
    return null;
  }

  const remindLater = () => {
    setHidden(true);
    updateOnboarding({ wizard_remind_later: true }).catch(() => {});
  };

  const dontShowAgain = () => {
    setHidden(true);
    updateOnboarding({ wizard_suppressed: true }).catch(() => {});
  };

  return (
    <div className="rounded-xl border border-gray-200 bg-white p-4 shadow-xs">
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div className="flex items-start gap-3 min-w-0">
          <div className="rounded-lg bg-brand-50 p-2 shrink-0 text-brand-600">
            <Rocket size={22} />
          </div>
          <div>
            <h2 className="text-base font-semibold text-gray-900 leading-snug">
              {__('Welcome to Digispot AI', 'digispot-ai')}
            </h2>
            <p className="text-sm text-gray-600 mt-1 max-w-xl leading-relaxed">
              {__('Run the 5-minute setup wizard to import SEO data, queue your first audit, and connect an AI provider for one-click fixes.', 'digispot-ai')}
            </p>
          </div>
        </div>
        <div className="flex items-center gap-1.5 shrink-0 flex-wrap justify-end">
          <Link
            to="/setup-wizard"
            className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-600 transition-colors"
          >
            <Sparkles size={16} />
            {__('Start setup wizard', 'digispot-ai')}
          </Link>
          <button
            type="button"
            onClick={remindLater}
            className="rounded-md px-3 py-2 text-sm text-gray-500 hover:text-gray-800 hover:bg-gray-50 transition-colors"
          >
            {__('Remind later', 'digispot-ai')}
          </button>
          <button
            type="button"
            onClick={dontShowAgain}
            className="rounded-md px-3 py-2 text-sm text-gray-400 hover:text-gray-600 hover:bg-gray-50 transition-colors"
          >
            {__('Don\'t show again', 'digispot-ai')}
          </button>
          <button
            type="button"
            onClick={remindLater}
            className="p-2 rounded-md text-gray-400 hover:text-gray-600 hover:bg-gray-50 transition-colors"
            aria-label={__('Dismiss welcome banner for now', 'digispot-ai')}
            title={__('Remind later', 'digispot-ai')}
          >
            <X size={18} />
          </button>
        </div>
      </div>
    </div>
  );
}
