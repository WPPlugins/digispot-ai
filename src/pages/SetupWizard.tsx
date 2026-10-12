import { useState, useEffect, useCallback } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { CheckCircle, ChevronRight, Rocket, Target, Sparkles, X } from 'lucide-react';
import { getOnboarding, updateOnboarding } from '../api/onboardingApi';
import { getMigrationSources, normalizeSource, type MigrationSource } from '../api/migrationApi';
import { useMigrationRunner } from '../hooks/useMigrationRunner';
import { SourceCard } from '../components/migration/SourceCard';
import { ImportResults } from '../components/migration/ImportResults';
import { RunProgress } from '../components/migration/RunProgress';
import { ListSkeleton } from '../components/ui/skeleton';
import { AppNotice } from '../components/ui/app-notice';
import { __, _x, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';
import { BusinessProfileWizardStep } from '../components/local-seo/BusinessProfileWizardStep';

const STEPS = [
  { id: 'welcome', title: __('Welcome', 'digispot-ai') },
  { id: 'migrate', title: __('Import data', 'digispot-ai') },
  { id: 'business', title: __('Your business', 'digispot-ai') },
  { id: 'audit', title: __('Site audit', 'digispot-ai') },
  { id: 'ai', title: __('AI provider', 'digispot-ai') },
  { id: 'done', title: __('Done', 'digispot-ai') },
] as const;

const MAX_STEP = STEPS.length - 1;

export default function SetupWizard() {
  const navigate = useNavigate();
  const [step, setStep] = useState(0);
  const [stepReady, setStepReady] = useState(false);
  const [dismissing, setDismissing] = useState(false);
  const [showClosePrompt, setShowClosePrompt] = useState(false);

  // Import sources arrive with the onboarding state (no extra request).
  const [sources, setSources] = useState<MigrationSource[] | null>(null);
  const [sourcesError, setSourcesError] = useState(false);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const { state: run, run: runImport } = useMigrationRunner();

  const applySources = useCallback((list: MigrationSource[]) => {
    const withData = list.filter((s) => s.has_data);
    setSources(withData);
    setSourcesError(false);
    setSelectedId((prev) => prev ?? (withData.find((s) => s.active) ?? withData[0])?.id ?? null);
  }, []);

  useEffect(() => {
    let cancelled = false;
    getOnboarding()
      .then((state) => {
        if (cancelled) return;
        const saved = typeof state.wizard_step === 'number' ? state.wizard_step : 0;
        setStep(Math.max(0, Math.min(MAX_STEP, saved)));
        if (Array.isArray(state.migration_sources)) {
          applySources(state.migration_sources.map(normalizeSource));
        } else {
          setSourcesError(true);
        }
      })
      .catch(() => {
        if (!cancelled) setSourcesError(true);
      })
      .finally(() => {
        if (!cancelled) setStepReady(true);
      });
    return () => {
      cancelled = true;
    };
  }, [applySources]);

  const retrySources = useCallback(() => {
    setSources(null);
    setSourcesError(false);
    getMigrationSources(true)
      .then((d) => applySources(d.sources))
      .catch(() => setSourcesError(true));
  }, [applySources]);

  const goToStep = useCallback((next: number) => {
    const clamped = Math.max(0, Math.min(MAX_STEP, next));
    setStep(clamped);
    void updateOnboarding({ wizard_step: clamped }).catch(() => {});
  }, []);

  const startImport = async (source: MigrationSource, resume: boolean) => {
    setSelectedId(source.id);
    const progress = await runImport(source, { resume });
    if (progress) {
      // The finish task itself marks the onboarding source done server-side
      // now (Digispot_Onboarding::mark_migration_source_done); no separate
      // POST /onboarding round trip needed here.
      setSources((prev) => (prev ?? []).map((x) => (x.id === source.id ? { ...x, progress } : x)));
    }
  };

  const finishWizard = async () => {
    setDismissing(true);
    try {
      await updateOnboarding({ dismissed: true, wizard_complete: true, wizard_step: MAX_STEP });
    } catch {
      /* non-fatal */
    }
    navigate('/');
  };

  /** Leave without deciding permanently — hide prompts ~3.5 days (~2×/week). */
  const remindLater = async () => {
    setDismissing(true);
    try {
      await updateOnboarding({ wizard_remind_later: true, wizard_step: step });
    } catch {
      /* non-fatal */
    }
    setShowClosePrompt(false);
    navigate('/');
  };

  /** Permanently hide Setup Wizard CTAs on the Dashboard. */
  const dontShowAgain = async () => {
    setDismissing(true);
    try {
      await updateOnboarding({ wizard_suppressed: true, wizard_step: step });
    } catch {
      /* non-fatal */
    }
    setShowClosePrompt(false);
    navigate('/');
  };

  const openAudit = () => {
    void updateOnboarding({ wizard_step: 3 }).catch(() => {});
  };

  const openAiProvider = () => {
    void updateOnboarding({ wizard_step: 4 }).catch(() => {});
  };

  if (!stepReady) {
    return (
      <div className="max-w-2xl mx-auto py-16 text-center text-sm text-gray-500">
        {__('Loading setup wizard…', 'digispot-ai')}
      </div>
    );
  }

  const selectedSource = sources?.find((x) => x.id === selectedId) ?? null;
  const importDone = run.phase === 'done';
  const importing = run.phase === 'running';

  return (
    <div className="max-w-2xl mx-auto py-8">
      <div className="flex items-center justify-between mb-8">
        <div className="flex items-center gap-2">
          <Rocket className="text-brand-600" size={24} />
          <h1 className="text-xl font-bold text-gray-900">{__('Setup Wizard', 'digispot-ai')}</h1>
        </div>
        <button
          type="button"
          onClick={() => setShowClosePrompt(true)}
          className="p-1.5 rounded-md text-gray-400 hover:text-gray-600 hover:bg-gray-50 transition-colors"
          aria-label={__('Close setup wizard', 'digispot-ai')}
        >
          <X size={20} />
        </button>
      </div>

      {showClosePrompt && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
          role="dialog"
          aria-modal="true"
          aria-labelledby="wizard-close-title"
        >
          <div className="w-full max-w-md rounded-xl bg-white p-6 shadow-xl border border-gray-200">
            <h2 id="wizard-close-title" className="text-base font-semibold text-gray-900">
              {__('Close Setup Wizard?', 'digispot-ai')}
            </h2>
            <p className="mt-2 text-sm text-gray-600 leading-relaxed">
              {__('You can finish setup later from the dashboard, or hide the wizard permanently.', 'digispot-ai')}
            </p>
            <div className="mt-6 flex flex-col gap-2">
              <button
                type="button"
                onClick={() => setShowClosePrompt(false)}
                disabled={dismissing}
                className="w-full rounded-lg bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-brand-600 disabled:opacity-50 transition-colors"
              >
                {__('Keep setting up', 'digispot-ai')}
              </button>
              <button
                type="button"
                onClick={remindLater}
                disabled={dismissing}
                className="w-full bg-white border border-gray-200 rounded-card shadow-card px-4 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 transition-colors"
              >
                {__('Remind me later', 'digispot-ai')}
              </button>
              <button
                type="button"
                onClick={dontShowAgain}
                disabled={dismissing}
                className="w-full px-4 py-2 text-sm text-gray-500 hover:text-gray-700 disabled:opacity-50 transition-colors"
              >
                {__('Don\'t show again', 'digispot-ai')}
              </button>
            </div>
          </div>
        </div>
      )}

      <div className="flex gap-1 mb-8">
        {STEPS.map((s, i) => (
          <div
            key={s.id}
            className={`h-1 flex-1 rounded-full ${i <= step ? 'bg-brand-500' : 'bg-gray-200'}`}
          />
        ))}
      </div>

      {step === 0 && (
        <div className="bg-white border border-gray-200 rounded-xl p-8 text-center">
          <h2 className="text-lg font-semibold text-gray-900">{__('Welcome to Digispot AI', 'digispot-ai')}</h2>
          <p className="text-sm text-gray-600 mt-2 max-w-md mx-auto leading-relaxed">
            {__('Let\'s get your site set up in a few quick steps — import existing SEO data, add your business details, run your first audit, and connect AI for one-click fixes.', 'digispot-ai')}
          </p>
          {sources && sources.length > 0 && (
            <p className="mt-4 text-sm text-brand-800 bg-brand-50 rounded-lg py-2 px-4 inline-block">
              {interpolate(sprintf(_x('We found SEO data from <strong>%s</strong>. You can bring it over in the next step.', '%s: SEO plugin names', 'digispot-ai'), sources.map((x) => x.label).join(' and ')), { strong: (c) => <strong>{c}</strong> })}
            </p>
          )}
          <button
            type="button"
            onClick={() => goToStep(1)}
            className="mt-8 inline-flex items-center gap-2 px-6 py-3 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 transition-colors"
          >
            {__('Get started', 'digispot-ai')} <ChevronRight size={18} />
          </button>
        </div>
      )}

      {step === 1 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 space-y-5">
          <div>
            <h2 className="text-lg font-semibold text-gray-900">{__('Bring your SEO data', 'digispot-ai')}</h2>
            <p className="mt-1 text-sm text-gray-600 leading-relaxed">
              {__('Keep the titles, descriptions, keywords, social cards and redirects you set up in your previous SEO plugin. Safe to run again: values you already set in Digispot are never overwritten.', 'digispot-ai')}
            </p>
          </div>

          {sources === null && !sourcesError && <ListSkeleton rows={2} />}

          {sourcesError && (
            <AppNotice
              variant="error"
              message={__('Couldn\'t check for other SEO plugins. You can try again or skip this step.', 'digispot-ai')}
              action={{ label: __('Try again', 'digispot-ai'), onClick: retrySources }}
            />
          )}

          {sources !== null && !sourcesError && sources.length === 0 && (
            <p className="text-sm text-gray-600">{__('We didn\'t find data from another SEO plugin. Nothing to import.', 'digispot-ai')}</p>
          )}

          {sources !== null && sources.length > 0 && (
            <div className="space-y-3">
              {sources.map((src) => (
                <SourceCard
                  key={src.id}
                  source={src}
                  selected={src.id === selectedId}
                  busy={importing}
                  onSelect={(x) => !importing && setSelectedId(x.id)}
                  onImport={startImport}
                />
              ))}
            </div>
          )}

          {selectedSource && run.sourceId === selectedSource.id && (
            <RunProgress run={run} onResume={() => void startImport(selectedSource, true)} />
          )}

          {selectedSource && run.sourceId === selectedSource.id && importDone && (
            <ImportResults source={selectedSource} totals={run.totals} compact />
          )}

          <div className="flex justify-between pt-4 border-t border-gray-100">
            <button
              type="button"
              onClick={() => goToStep(0)}
              disabled={importing}
              className="text-sm text-gray-500 hover:text-gray-700 transition-colors disabled:opacity-50"
            >
              {__('Back', 'digispot-ai')}
            </button>
            <button
              type="button"
              onClick={() => goToStep(2)}
              disabled={importing}
              className="text-sm font-medium text-brand-600 hover:text-brand-700 transition-colors disabled:opacity-50"
            >
              {importDone ? __('Continue', 'digispot-ai') : sources && sources.length > 0 ? __('Skip for now', 'digispot-ai') : __('Continue', 'digispot-ai')} →
            </button>
          </div>
        </div>
      )}

      {step === 2 && <BusinessProfileWizardStep onBack={() => goToStep(1)} onNext={() => goToStep(3)} />}

      {step === 3 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 text-center space-y-4">
          <Target className="mx-auto text-brand-600" size={40} />
          <h2 className="text-lg font-semibold text-gray-900">{__('Run your first site audit', 'digispot-ai')}</h2>
          <p className="text-sm text-gray-600 leading-relaxed">
            {__('Digispot analyzes rendered HTML across all pages and scores 27 SEO factors.', 'digispot-ai')}
          </p>
          <Link
            to="/seo-audit"
            onClick={openAudit}
            className="inline-flex items-center gap-2 px-4 py-2 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 no-underline transition-colors"
          >
            {__('Open SEO Audit', 'digispot-ai')}
          </Link>
          <p className="text-xs text-gray-500">
            {interpolate(__('Return here via <link>Setup Wizard</link> when you\'re done.', 'digispot-ai'), { link: (c) => <Link to="/setup-wizard" className="text-brand-600 font-medium no-underline hover:underline">{c}</Link> })}
          </p>
          <div className="flex justify-between pt-4 border-t border-gray-100">
            <button type="button" onClick={() => goToStep(2)} className="text-sm text-gray-500 hover:text-gray-700">
              {__('Back', 'digispot-ai')}
            </button>
            <button type="button" onClick={() => goToStep(4)} className="text-sm font-medium text-brand-600 hover:text-brand-700">
              {__('Continue →', 'digispot-ai')}
            </button>
          </div>
        </div>
      )}

      {step === 4 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 text-center space-y-4">
          <Sparkles className="mx-auto text-brand-600" size={40} />
          <h2 className="text-lg font-semibold text-gray-900">{__('Choose an AI provider', 'digispot-ai')}</h2>
          <p className="text-sm text-gray-600 leading-relaxed">
            {__('Connect Digispot managed AI or bring your own OpenAI / Anthropic / Gemini key for bulk fixes.', 'digispot-ai')}
          </p>
          <Link
            to="/settings/ai-provider"
            onClick={openAiProvider}
            className="inline-flex items-center gap-2 px-4 py-2 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 no-underline transition-colors"
          >
            {__('Configure AI Provider', 'digispot-ai')}
          </Link>
          <p className="text-xs text-gray-500">
            {interpolate(__('Return here via <link>Setup Wizard</link> when you\'re done.', 'digispot-ai'), { link: (c) => <Link to="/setup-wizard" className="text-brand-600 font-medium no-underline hover:underline">{c}</Link> })}
          </p>
          <div className="flex justify-between pt-4 border-t border-gray-100">
            <button type="button" onClick={() => goToStep(3)} className="text-sm text-gray-500 hover:text-gray-700">
              {__('Back', 'digispot-ai')}
            </button>
            <button type="button" onClick={() => goToStep(5)} className="text-sm font-medium text-brand-600 hover:text-brand-700">
              {__('Continue →', 'digispot-ai')}
            </button>
          </div>
        </div>
      )}

      {step === 5 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 text-center space-y-4">
          <CheckCircle className="mx-auto text-emerald-600" size={48} />
          <h2 className="text-lg font-semibold text-gray-900">{__('You\'re all set!', 'digispot-ai')}</h2>
          <p className="text-sm text-gray-600 leading-relaxed">
            {__('Explore the dashboard, fix issues with AI, and connect Google for performance insights.', 'digispot-ai')}
          </p>
          <button
            type="button"
            onClick={finishWizard}
            disabled={dismissing}
            className="inline-flex items-center gap-2 px-6 py-3 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 disabled:opacity-50 transition-colors"
          >
            {__('Go to Dashboard', 'digispot-ai')}
          </button>
        </div>
      )}
    </div>
  );
}
