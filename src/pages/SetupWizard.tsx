import { useState, useEffect, useCallback } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import {
  Play,
  CheckCircle,
  AlertTriangle,
  ChevronRight,
  Rocket,
  Target,
  Sparkles,
  X,
  RefreshCw,
} from 'lucide-react';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';
import { getOnboarding, updateOnboarding } from '../api/onboardingApi';
import { useCompetitor } from '../hooks/useCompetitor';

type MigrationSource = 'rankmath' | 'yoast';

interface MigrationStats {
  posts: number;
  redirects: number;
}

interface MigrationData {
  is_active: boolean;
  stats: MigrationStats;
  source: MigrationSource;
}

const STEPS = [
  { id: 'welcome', title: 'Welcome' },
  { id: 'migrate', title: 'Import data' },
  { id: 'audit', title: 'Site audit' },
  { id: 'ai', title: 'AI provider' },
  { id: 'done', title: 'Done' },
] as const;

const MAX_STEP = STEPS.length - 1;

export default function SetupWizard() {
  const navigate = useNavigate();
  const { competitor, loading: competitorLoading } = useCompetitor();
  const [step, setStep] = useState(0);
  const [stepReady, setStepReady] = useState(false);
  const [dismissing, setDismissing] = useState(false);
  const [showClosePrompt, setShowClosePrompt] = useState(false);

  const [migrationSource, setMigrationSource] = useState<MigrationSource>('rankmath');
  const [migrationData, setMigrationData] = useState<MigrationData | null>(null);
  const [migrating, setMigrating] = useState(false);
  const [migrationProgress, setMigrationProgress] = useState(0);
  const [migrationTask, setMigrationTask] = useState('');
  const [migrationDone, setMigrationDone] = useState(false);
  const [migrationFailed, setMigrationFailed] = useState(false);
  const [migrationError, setMigrationError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    getOnboarding()
      .then((state) => {
        if (cancelled) return;
        const saved = typeof state.wizard_step === 'number' ? state.wizard_step : 0;
        setStep(Math.max(0, Math.min(MAX_STEP, saved)));
      })
      .catch(() => {
        /* start at welcome */
      })
      .finally(() => {
        if (!cancelled) setStepReady(true);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    if (competitor.plugin === 'yoast') setMigrationSource('yoast');
    else if (competitor.plugin === 'rankmath') setMigrationSource('rankmath');
  }, [competitor.plugin]);

  useEffect(() => {
    if (step !== 1) return;
    fetchMigrationStats(migrationSource);
  }, [step, migrationSource]);

  const goToStep = useCallback((next: number) => {
    const clamped = Math.max(0, Math.min(MAX_STEP, next));
    setStep(clamped);
    void updateOnboarding({ wizard_step: clamped }).catch(() => {});
  }, []);

  const fetchMigrationStats = async (source: MigrationSource) => {
    try {
      const res = await fetch(`${getAPIBase()}/migration/${source}/stats`, {
        headers: getDefaultHeaders(),
      });
      if (res.ok) {
        const json = await res.json();
        setMigrationData({ ...json, source });
      }
    } catch (e) {
      console.error(e);
    }
  };

  const runBatch = async (task: string, offset: number, limit: number) => {
    const res = await fetch(`${getAPIBase()}/migration/${migrationSource}`, {
      method: 'POST',
      headers: getDefaultHeaders(),
      body: JSON.stringify({ task, offset, limit }),
    });
    const result = await res.json();
    if (!res.ok) throw new Error(result.message || 'Migration failed');
    return result.processed || 0;
  };

  const runMigration = async () => {
    if (!migrationData) return;
    setMigrating(true);
    setMigrationProgress(0);
    setMigrationDone(false);
    setMigrationFailed(false);
    setMigrationError(null);

    const postTotal = migrationData.stats.posts;
    const redirectTotal = migrationData.stats.redirects;
    const totalSteps = 1 + postTotal + redirectTotal;
    let done = 0;

    try {
      setMigrationTask('Importing global settings…');
      await runBatch('settings', 0, 1);
      done += 1;
      setMigrationProgress(Math.min(100, (done / Math.max(totalSteps, 1)) * 100));

      setMigrationTask('Importing SEO metadata…');
      let offset = 0;
      while (offset < postTotal) {
        const n = await runBatch('postmeta', offset, 50);
        if (n === 0) break;
        offset += n;
        done += n;
        setMigrationProgress(Math.min(100, (done / Math.max(totalSteps, 1)) * 100));
      }

      setMigrationTask('Importing redirects…');
      offset = 0;
      while (offset < redirectTotal) {
        const n = await runBatch('redirects', offset, 50);
        if (n === 0) break;
        offset += n;
        done += n;
        setMigrationProgress(Math.min(100, (done / Math.max(totalSteps, 1)) * 100));
      }

      setMigrationProgress(100);
      setMigrationTask('Import complete.');
      setMigrationDone(true);
      await updateOnboarding({ migration_done: true }).catch(() => {});
    } catch (e) {
      const msg = e instanceof Error ? e.message : 'Migration failed';
      setMigrationFailed(true);
      setMigrationError(msg);
      setMigrationTask(msg);
    } finally {
      setMigrating(false);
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
    void updateOnboarding({ wizard_step: 2 }).catch(() => {});
  };

  const openAiProvider = () => {
    void updateOnboarding({ wizard_step: 3 }).catch(() => {});
  };

  if (!stepReady) {
    return (
      <div className="max-w-2xl mx-auto py-16 text-center text-sm text-gray-500">
        Loading setup wizard…
      </div>
    );
  }

  const showMigrationStart = !migrating && !migrationDone && !migrationFailed;

  return (
    <div className="max-w-2xl mx-auto py-8">
      <div className="flex items-center justify-between mb-8">
        <div className="flex items-center gap-2">
          <Rocket className="text-brand-600" size={24} />
          <h1 className="text-xl font-bold text-gray-900">Setup Wizard</h1>
        </div>
        <button
          type="button"
          onClick={() => setShowClosePrompt(true)}
          className="p-1.5 rounded-md text-gray-400 hover:text-gray-600 hover:bg-gray-50 transition-colors"
          aria-label="Close setup wizard"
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
              Close Setup Wizard?
            </h2>
            <p className="mt-2 text-sm text-gray-600 leading-relaxed">
              You can finish setup later from the dashboard, or hide the wizard permanently.
            </p>
            <div className="mt-6 flex flex-col gap-2">
              <button
                type="button"
                onClick={() => setShowClosePrompt(false)}
                disabled={dismissing}
                className="w-full rounded-lg bg-brand-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-brand-600 disabled:opacity-50 transition-colors"
              >
                Keep setting up
              </button>
              <button
                type="button"
                onClick={remindLater}
                disabled={dismissing}
                className="w-full rounded-lg border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 transition-colors"
              >
                Remind me later
              </button>
              <button
                type="button"
                onClick={dontShowAgain}
                disabled={dismissing}
                className="w-full px-4 py-2 text-sm text-gray-500 hover:text-gray-700 disabled:opacity-50 transition-colors"
              >
                Don&apos;t show again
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
          <h2 className="text-lg font-semibold text-gray-900">Welcome to Digispot AI</h2>
          <p className="text-sm text-gray-600 mt-2 max-w-md mx-auto leading-relaxed">
            Let&apos;s get your site set up in a few quick steps — import existing SEO data, run your
            first audit, and connect AI for one-click fixes.
          </p>
          {!competitorLoading && competitor.detected && (
            <p className="mt-4 text-sm text-brand-800 bg-brand-50 rounded-lg py-2 px-4 inline-block">
              We detected <strong>{competitor.name}</strong> — you can import your data in the next step.
            </p>
          )}
          <button
            type="button"
            onClick={() => goToStep(1)}
            className="mt-8 inline-flex items-center gap-2 px-6 py-3 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 transition-colors"
          >
            Get started <ChevronRight size={18} />
          </button>
        </div>
      )}

      {step === 1 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 space-y-6">
          <h2 className="text-lg font-semibold text-gray-900">Import from another SEO plugin</h2>
          <p className="text-sm text-gray-600 leading-relaxed">
            Safe to run multiple times — won&apos;t overwrite data you&apos;ve already set in Digispot.
          </p>

          <div className="flex gap-2">
            {(['rankmath', 'yoast'] as MigrationSource[]).map((src) => (
              <button
                key={src}
                type="button"
                onClick={() => setMigrationSource(src)}
                disabled={migrating}
                className={`px-4 py-2 rounded-lg text-sm font-medium border transition-colors ${
                  migrationSource === src
                    ? 'border-brand-500 bg-brand-50 text-brand-700'
                    : 'border-gray-200 text-gray-600 hover:bg-gray-50'
                }`}
              >
                {src === 'rankmath' ? 'Rank Math' : 'Yoast SEO'}
              </button>
            ))}
          </div>

          {migrationData && (
            <div className="grid grid-cols-2 gap-3 text-sm">
              <div className="bg-gray-50 rounded-lg p-3 border border-gray-100">
                <span className="text-gray-600">Posts with SEO meta</span>
                <p className="font-semibold text-lg text-gray-900">{migrationData.stats.posts}</p>
              </div>
              <div className="bg-gray-50 rounded-lg p-3 border border-gray-100">
                <span className="text-gray-600">Redirects</span>
                <p className="font-semibold text-lg text-gray-900">{migrationData.stats.redirects}</p>
              </div>
            </div>
          )}

          {showMigrationStart ? (
            <button
              type="button"
              onClick={runMigration}
              disabled={!migrationData || (migrationData.stats.posts === 0 && migrationData.stats.redirects === 0)}
              className="inline-flex items-center gap-2 px-4 py-2 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 disabled:opacity-50 transition-colors"
            >
              <Play size={16} /> Run import
            </button>
          ) : (
            <div className="space-y-3">
              {!migrationFailed && (
                <>
                  <div className="flex justify-between text-sm text-gray-700">
                    <span>{migrationTask}</span>
                    <span>{Math.round(migrationProgress)}%</span>
                  </div>
                  <div className="h-2 bg-gray-200 rounded-full overflow-hidden">
                    <div
                      className="h-full bg-brand-500 transition-all"
                      style={{ width: `${migrationProgress}%` }}
                    />
                  </div>
                </>
              )}
              {migrationDone && (
                <p className="text-sm text-emerald-700 flex items-center gap-1">
                  <CheckCircle size={16} /> Import finished
                </p>
              )}
              {migrationFailed && (
                <div className="rounded-lg border border-red-200 bg-red-50 p-4 space-y-3">
                  <div className="flex items-start gap-2 text-red-800">
                    <AlertTriangle size={18} className="mt-0.5 shrink-0" />
                    <div>
                      <p className="text-sm font-semibold">Import failed</p>
                      <p className="text-sm mt-1">{migrationError || migrationTask}</p>
                    </div>
                  </div>
                  <button
                    type="button"
                    onClick={runMigration}
                    disabled={migrating}
                    className="inline-flex items-center gap-2 px-3 py-1.5 rounded-md text-xs font-semibold text-white bg-brand-500 hover:bg-brand-600 disabled:opacity-50"
                  >
                    <RefreshCw size={14} className={migrating ? 'animate-spin' : ''} />
                    Retry import
                  </button>
                </div>
              )}
            </div>
          )}

          <div className="flex justify-between pt-4 border-t border-gray-100">
            <button
              type="button"
              onClick={() => goToStep(0)}
              className="text-sm text-gray-500 hover:text-gray-700 transition-colors"
            >
              Back
            </button>
            <button
              type="button"
              onClick={() => goToStep(2)}
              className="text-sm font-medium text-brand-600 hover:text-brand-700 transition-colors"
            >
              {migrationDone ? 'Continue' : 'Skip import'} →
            </button>
          </div>
        </div>
      )}

      {step === 2 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 text-center space-y-4">
          <Target className="mx-auto text-brand-600" size={40} />
          <h2 className="text-lg font-semibold text-gray-900">Run your first site audit</h2>
          <p className="text-sm text-gray-600 leading-relaxed">
            Digispot analyzes rendered HTML across all pages and scores 27 SEO factors.
          </p>
          <Link
            to="/seo-audit"
            onClick={openAudit}
            className="inline-flex items-center gap-2 px-4 py-2 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 no-underline transition-colors"
          >
            Open SEO Audit
          </Link>
          <p className="text-xs text-gray-500">
            Return here via <Link to="/setup-wizard" className="text-brand-600 font-medium no-underline hover:underline">Setup Wizard</Link> when you&apos;re done.
          </p>
          <div className="flex justify-between pt-4 border-t border-gray-100">
            <button type="button" onClick={() => goToStep(1)} className="text-sm text-gray-500 hover:text-gray-700">
              Back
            </button>
            <button type="button" onClick={() => goToStep(3)} className="text-sm font-medium text-brand-600 hover:text-brand-700">
              Continue →
            </button>
          </div>
        </div>
      )}

      {step === 3 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 text-center space-y-4">
          <Sparkles className="mx-auto text-brand-600" size={40} />
          <h2 className="text-lg font-semibold text-gray-900">Choose an AI provider</h2>
          <p className="text-sm text-gray-600 leading-relaxed">
            Connect Digispot managed AI or bring your own OpenAI / Anthropic / Gemini key for bulk fixes.
          </p>
          <Link
            to="/settings/ai-provider"
            onClick={openAiProvider}
            className="inline-flex items-center gap-2 px-4 py-2 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 no-underline transition-colors"
          >
            Configure AI Provider
          </Link>
          <p className="text-xs text-gray-500">
            Return here via <Link to="/setup-wizard" className="text-brand-600 font-medium no-underline hover:underline">Setup Wizard</Link> when you&apos;re done.
          </p>
          <div className="flex justify-between pt-4 border-t border-gray-100">
            <button type="button" onClick={() => goToStep(2)} className="text-sm text-gray-500 hover:text-gray-700">
              Back
            </button>
            <button type="button" onClick={() => goToStep(4)} className="text-sm font-medium text-brand-600 hover:text-brand-700">
              Continue →
            </button>
          </div>
        </div>
      )}

      {step === 4 && (
        <div className="bg-white border border-gray-200 rounded-xl p-6 text-center space-y-4">
          <CheckCircle className="mx-auto text-emerald-600" size={48} />
          <h2 className="text-lg font-semibold text-gray-900">You&apos;re all set!</h2>
          <p className="text-sm text-gray-600 leading-relaxed">
            Explore the dashboard, fix issues with AI, and connect Google for performance insights.
          </p>
          <button
            type="button"
            onClick={finishWizard}
            disabled={dismissing}
            className="inline-flex items-center gap-2 px-6 py-3 bg-brand-500 text-white rounded-lg text-sm font-semibold hover:bg-brand-600 disabled:opacity-50 transition-colors"
          >
            Go to Dashboard
          </button>
        </div>
      )}
    </div>
  );
}
