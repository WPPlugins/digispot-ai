import { useState, useEffect } from 'react';
import { Play, CheckCircle, AlertTriangle, Loader2, Database, RefreshCw } from 'lucide-react';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';
import { updateOnboarding } from '../api/onboardingApi';
import { useCompetitor } from '../hooks/useCompetitor';
import { PageHeader } from '../components/ui/page-header';

type MigrationSource = 'rankmath' | 'yoast';

interface MigrationStats {
  posts: number;
  redirects: number;
}

interface MigrationData {
  is_active: boolean;
  stats: MigrationStats;
  source?: MigrationSource;
}

export default function Migration() {
  const { competitor } = useCompetitor();
  const [source, setSource] = useState<MigrationSource>('rankmath');
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<MigrationData | null>(null);
  const [migrating, setMigrating] = useState(false);
  const [progress, setProgress] = useState(0);
  const [currentTask, setCurrentTask] = useState('');
  const [failed, setFailed] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  useEffect(() => {
    if (competitor.plugin === 'yoast') setSource('yoast');
    else if (competitor.plugin === 'rankmath') setSource('rankmath');
  }, [competitor.plugin]);

  useEffect(() => {
    fetchStats(source);
  }, [source]);

  const fetchStats = async (src: MigrationSource) => {
    setLoading(true);
    try {
      const response = await fetch(`${getAPIBase()}/migration/${src}/stats`, {
        headers: getDefaultHeaders(),
      });
      if (response.ok) {
        setData(await response.json());
      }
    } catch (e) {
      console.error(e);
    } finally {
      setLoading(false);
    }
  };

  const runBatch = async (task: string, offset: number, limit: number): Promise<number> => {
    const response = await fetch(`${getAPIBase()}/migration/${source}`, {
      method: 'POST',
      headers: getDefaultHeaders(),
      body: JSON.stringify({ task, offset, limit }),
    });
    const result = await response.json();
    if (!response.ok) {
      throw new Error(result.message || 'Migration failed');
    }
    return result.processed || 0;
  };

  const startMigration = async () => {
    if (!data) return;

    setMigrating(true);
    setFailed(false);
    setErrorMessage(null);
    setProgress(0);

    const postTotal = data.stats.posts;
    const redirectTotal = data.stats.redirects;
    const totalSteps = 1 + postTotal + redirectTotal;
    let done = 0;

    try {
      setCurrentTask('Importing global settings…');
      await runBatch('settings', 0, 1);
      done += 1;
      setProgress((done / Math.max(totalSteps, 1)) * 100);

      setCurrentTask('Importing SEO metadata (titles, descriptions, robots, schema)…');
      let postOffset = 0;
      while (postOffset < postTotal) {
        const processed = await runBatch('postmeta', postOffset, 50);
        if (processed === 0) break;
        postOffset += processed;
        done += processed;
        setProgress((done / Math.max(totalSteps, 1)) * 100);
      }

      setCurrentTask('Importing redirections…');
      let redirectOffset = 0;
      while (redirectOffset < redirectTotal) {
        const processed = await runBatch('redirects', redirectOffset, 50);
        if (processed === 0) break;
        redirectOffset += processed;
        done += processed;
        setProgress((done / Math.max(totalSteps, 1)) * 100);
      }

      setProgress(100);
      setCurrentTask('Migration completed successfully!');
      await updateOnboarding({ migration_done: true }).catch(() => {});
    } catch (e) {
      const msg = e instanceof Error ? e.message : 'Migration failed.';
      setFailed(true);
      setErrorMessage(msg);
      setCurrentTask(msg);
    } finally {
      setMigrating(false);
    }
  };

  const label = source === 'rankmath' ? 'Rank Math SEO' : 'Yoast SEO';
  const showStart = !migrating && progress < 100 && !failed;

  if (loading) {
    return (
      <div className="flex items-center justify-center min-h-[400px]">
        <Loader2 className="w-8 h-8 animate-spin text-brand-500" />
      </div>
    );
  }

  return (
    <div className="space-y-4">
      <PageHeader
        title="Migration"
        description="Import SEO metadata, global settings, and redirects from Rank Math or Yoast"
        icon={<Database size={16} />}
      />

      <div className="flex gap-2">
        {(['rankmath', 'yoast'] as MigrationSource[]).map((src) => (
          <button
            key={src}
            type="button"
            onClick={() => setSource(src)}
            disabled={migrating}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold border transition-colors ${
              source === src
                ? 'border-brand-500 bg-brand-50 text-brand-700 shadow-2xs'
                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50'
            }`}
          >
            {src === 'rankmath' ? 'Rank Math' : 'Yoast SEO'}
          </button>
        ))}
      </div>

      <div className="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <div className="p-6 sm:p-8">
          <div className="flex items-start space-x-4">
            <div className="w-12 h-12 bg-brand-50 rounded-xl flex items-center justify-center border border-brand-100 shrink-0">
              <Database className="w-6 h-6 text-brand-600" />
            </div>
            <div>
              <h2 className="text-sm font-semibold text-gray-900">{label}</h2>
              <div className="flex items-center mt-1 space-x-3">
                {data?.is_active ? (
                  <span className="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800">
                    Plugin active
                  </span>
                ) : (
                  <span className="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-800">
                    Legacy data in database
                  </span>
                )}
              </div>
            </div>
          </div>

          <div className="mt-8 border-t border-gray-100 pt-6">
            <h3 className="text-sm font-medium text-gray-900 mb-4">Data available to import</h3>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div className="bg-gray-50 rounded-lg p-4 flex justify-between items-center border border-gray-100">
                <span className="text-gray-600 text-sm">Posts with SEO metadata</span>
                <span className="font-semibold text-gray-900">{data?.stats.posts.toLocaleString() || 0}</span>
              </div>
              <div className="bg-gray-50 rounded-lg p-4 flex justify-between items-center border border-gray-100">
                <span className="text-gray-600 text-sm">Redirection rules</span>
                <span className="font-semibold text-gray-900">{data?.stats.redirects.toLocaleString() || 0}</span>
              </div>
            </div>

            <div className="mt-6 text-xs text-gray-500">
              Imports: meta title & description, focus keyword, canonical, robots, OG/Twitter fields,
              schema JSON-LD, and redirect rules. Skips fields already set in Digispot.
            </div>

            <div className="mt-6 bg-brand-50 border border-brand-100 rounded-lg p-5">
              <div className="flex items-start">
                <AlertTriangle className="w-5 h-5 text-brand-600 mt-0.5 shrink-0" />
                <div className="ml-3">
                  <h3 className="text-sm font-medium text-brand-900">Migration safety</h3>
                  <p className="mt-1 text-sm text-brand-700">
                    Safe to run multiple times on large sites. Existing Digispot data is never overwritten.
                  </p>
                </div>
              </div>
            </div>

            <div className="mt-8">
              {showStart ? (
                <button
                  type="button"
                  onClick={startMigration}
                  disabled={!data || (data.stats.posts === 0 && data.stats.redirects === 0)}
                  className="inline-flex items-center justify-center px-6 py-3 rounded-lg text-sm font-medium text-white bg-brand-500 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  <Play className="w-4 h-4 mr-2" />
                  Start migration
                </button>
              ) : (
                <div className="bg-gray-50 border border-gray-200 rounded-lg p-6">
                  {!failed && (
                    <>
                      <div className="flex justify-between items-center mb-2">
                        <span className="text-sm font-medium text-gray-900">{currentTask}</span>
                        <span className="text-sm font-medium text-brand-600">{Math.round(progress)}%</span>
                      </div>
                      <div className="w-full bg-gray-200 rounded-full h-2.5 overflow-hidden">
                        <div
                          className="bg-brand-500 h-2.5 rounded-full transition-all duration-300"
                          style={{ width: `${progress}%` }}
                        />
                      </div>
                    </>
                  )}
                  {progress === 100 && !failed && (
                    <div className="mt-6 flex items-center text-green-600">
                      <CheckCircle className="w-5 h-5 mr-2" />
                      <span className="text-sm font-medium">
                        Data imported. You can safely deactivate {label}.
                      </span>
                    </div>
                  )}
                  {failed && (
                    <div className="space-y-4">
                      <div className="flex items-start gap-2 text-red-700">
                        <AlertTriangle className="w-5 h-5 mt-0.5 shrink-0" />
                        <div>
                          <p className="text-sm font-semibold">Migration failed</p>
                          <p className="text-sm mt-1">{errorMessage || currentTask}</p>
                        </div>
                      </div>
                      <button
                        type="button"
                        onClick={startMigration}
                        disabled={migrating}
                        className="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-semibold text-white bg-brand-500 hover:bg-brand-600 disabled:opacity-50"
                      >
                        <RefreshCw className={`w-4 h-4 ${migrating ? 'animate-spin' : ''}`} />
                        Retry migration
                      </button>
                    </div>
                  )}
                </div>
              )}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
