import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { CheckCircle2, Circle, X, ArrowRight, Rocket, Sparkles } from 'lucide-react';
import {
  getOnboarding,
  updateOnboarding,
  shouldShowWizardPrompt,
  shouldShowSetupChecklist,
  SETUP_PANEL_HIDE_EVENT,
  type OnboardingState,
} from '../api/onboardingApi';
import { __, _x, sprintf } from '@wordpress/i18n';

/**
 * First-run setup checklist. Hidden when dismissed, complete, or after
 * "Remind later" (checklist_snoozed / same-session hide).
 */
export default function SetupChecklist() {
  const [state, setState] = useState<OnboardingState | null>(null);
  const [hidden, setHidden] = useState(false);
  const markedShown = useRef(false);

  useEffect(() => {
    getOnboarding()
      .then(setState)
      .catch(() => setState(null));
  }, []);

  // Same-session: banner/wizard "Remind later" must hide this panel immediately.
  useEffect(() => {
    const onHide = () => setHidden(true);
    window.addEventListener(SETUP_PANEL_HIDE_EVENT, onHide);
    return () => window.removeEventListener(SETUP_PANEL_HIDE_EVENT, onHide);
  }, []);

  const showWizardCta = shouldShowWizardPrompt(state);

  useEffect(() => {
    if (!showWizardCta || markedShown.current) return;
    markedShown.current = true;
    updateOnboarding({ wizard_shown: true }).catch(() => {});
  }, [showWizardCta]);

  if (hidden || !shouldShowSetupChecklist(state)) return null;

  const dismiss = () => {
    setHidden(true);
    updateOnboarding({ dismissed: true }).catch(() => {});
  };

  const doneCount = state!.steps.filter((s) => s.done || s.skipped).length;
  const total = state!.steps.length;

  const visibleSteps =
    state!.wizard_suppressed || state!.wizard_complete
      ? state!.steps.filter((s) => s.id !== 'wizard')
      : state!.steps;

  return (
    <div className="bg-white border border-gray-200/90 rounded-xl p-4 shadow-xs">
      <div className="flex items-center justify-between gap-3 pb-3 border-b border-gray-100">
        <div className="flex items-center gap-2.5 min-w-0">
          <div className="rounded-lg bg-brand-50 p-2 text-brand-600 shrink-0">
            <Rocket size={17} />
          </div>
          <div className="min-w-0">
            <div className="flex items-center gap-2 flex-wrap">
              <h3 className="text-sm font-semibold text-gray-900">{__('Finish Setting Up Digispot', 'digispot-ai')}</h3>
              <span className="text-xs font-medium px-2 py-0.5 rounded-md bg-gray-100 text-gray-600">
                {sprintf(_x('%1$s of %2$s complete', '%1$s: done count, %2$s: total', 'digispot-ai'), doneCount, total)}
              </span>
            </div>
            <div className="h-1.5 w-36 rounded-full bg-gray-100 overflow-hidden mt-1.5">
              <div
                className="h-full rounded-full bg-brand-500 transition-all duration-300"
                style={{ width: `${total ? (doneCount / total) * 100 : 0}%` }}
              />
            </div>
          </div>
        </div>

        <div className="flex items-center gap-1.5 shrink-0">
          {showWizardCta && (
            <Link
              to="/setup-wizard"
              className="inline-flex items-center gap-1 px-3 py-1.5 rounded-md text-sm font-semibold bg-brand-500 text-white hover:bg-brand-600 transition-colors"
            >
              <Sparkles size={13} />
              {__('Setup Wizard', 'digispot-ai')}
            </Link>
          )}
          <button
            type="button"
            onClick={dismiss}
            className="p-1.5 text-gray-400 hover:text-gray-600 rounded-md hover:bg-gray-50 transition-colors"
            aria-label={__('Dismiss setup checklist', 'digispot-ai')}
            title={__('Hide checklist', 'digispot-ai')}
          >
            <X size={15} />
          </button>
        </div>
      </div>

      <ul className="mt-3 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-1.5">
        {visibleSteps.map((step) => (
          <li key={step.id}>
            <Link
              to={step.href}
              className="flex items-center gap-2 rounded-lg p-2 hover:bg-gray-50 border border-transparent transition-colors group"
            >
              {step.done ? (
                <CheckCircle2 size={16} className="text-emerald-600 shrink-0" />
              ) : (
                <Circle size={16} className="text-gray-300 shrink-0" />
              )}
              <span
                className={`text-sm flex-1 truncate leading-snug ${
                  step.done || step.skipped
                    ? 'text-gray-400 line-through'
                    : 'text-gray-800 group-hover:text-brand-600'
                }`}
              >
                {step.label}
              </span>
              {!step.done && !step.skipped && (
                <ArrowRight
                  size={12}
                  className="text-gray-300 opacity-0 group-hover:opacity-100 transition-opacity shrink-0"
                />
              )}
            </Link>
          </li>
        ))}
      </ul>
    </div>
  );
}
