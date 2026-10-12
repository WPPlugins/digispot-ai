import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Upload } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '../ui/dialog';
import { Button } from '../ui/button';
import AppNotice from '../ui/app-notice';
import { toUserApiMessage } from '../../api/apiErrors';
import { redirectsApi, type RedirectImportChunk, type RedirectImportPreview } from '../../api/handleRedirects';

type Step = 'pick' | 'preview' | 'running' | 'done';

const CSV_HEADER = 'id,source,target,type,match,status,group,starts_at,ends_at,note,hits';

/**
 * Import redirects from CSV: pick a file → preview what would change (nothing
 * saved) → confirm → chunks of 200 with a progress bar → result, undoable as
 * one entry in the change history.
 */
export function ImportRedirectsDialog({ open, onOpenChange, onImported }: { open: boolean; onOpenChange: (open: boolean) => void; onImported: () => void }) {
  const [step, setStep] = useState<Step>('pick');
  const [csv, setCsv] = useState('');
  const [preview, setPreview] = useState<RedirectImportPreview | null>(null);
  const [progress, setProgress] = useState(0);
  const [result, setResult] = useState({ created: 0, updated: 0, failed: [] as RedirectImportChunk['result']['failed'] });
  const [error, setError] = useState('');

  const reset = () => {
    setStep('pick');
    setCsv('');
    setPreview(null);
    setProgress(0);
    setResult({ created: 0, updated: 0, failed: [] });
    setError('');
  };

  const pick = async (file: File | undefined) => {
    if (!file) return;
    setError('');
    try {
      const text = await file.text();
      const res = (await redirectsApi.importCsv(text, true)) as RedirectImportPreview;
      setCsv(text);
      setPreview(res);
      setStep('preview');
    } catch (e) {
      setError(toUserApiMessage(e));
    }
  };

  const run = async () => {
    if (!preview) return;
    setStep('running');
    let offset = 0;
    const totals = { created: 0, updated: 0, failed: [] as RedirectImportChunk['result']['failed'] };
    try {
      for (let guard = 0; guard < 100; guard++) {
        const res = (await redirectsApi.importCsv(csv, false, offset, preview.import_id)) as RedirectImportChunk;
        totals.created += res.result.created;
        totals.updated += res.result.updated;
        totals.failed = totals.failed.concat(res.result.failed);
        offset = res.next_offset;
        setProgress(res.total ? Math.round((res.processed / res.total) * 100) : 100);
        if (res.done) break;
      }
      setResult(totals);
      setStep('done');
      onImported();
    } catch (e) {
      setResult(totals);
      setError(sprintf(_x('The import stopped at row %1$d: %2$s Run it again to continue; rows already imported show as unchanged.', '%1$d: row number, %2$s: error', 'digispot-ai'), offset + 1, toUserApiMessage(e)));
      setStep('done');
      onImported();
    }
  };

  const changes = preview ? preview.counts.created + preview.counts.updated : 0;

  return (
    <Dialog
      open={open}
      onOpenChange={(o) => {
        if (step !== 'running') {
          onOpenChange(o);
          if (!o) reset();
        }
      }}
    >
      <DialogContent className="sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>{__('Import redirects', 'digispot-ai')}</DialogTitle>
          <DialogDescription>
            {__('A CSV file with a header row. Only source and target are required; type (301), match (exact) and status (active) have defaults. Rows with an id or an existing source update that redirect. Nothing is deleted.', 'digispot-ai')}
          </DialogDescription>
        </DialogHeader>

        {error && <AppNotice variant="error" message={error} />}

        {step === 'pick' && (
          <label className="flex cursor-pointer flex-col items-center gap-2 rounded-lg border border-dashed border-gray-300 p-6 text-sm text-gray-600 hover:border-brand-400">
            <Upload size={20} />
            {__('Choose a CSV file', 'digispot-ai')}
            <input type="file" accept=".csv,text/csv" className="sr-only" onChange={(e) => pick(e.target.files?.[0])} />
            <code className="text-2xs text-gray-500">{CSV_HEADER}</code>
          </label>
        )}

        {step === 'preview' && preview && (
          <div className="space-y-3 text-sm">
            <ul className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              {(
                [
                  ['created', __('New', 'digispot-ai')],
                  ['updated', __('Updated', 'digispot-ai')],
                  ['unchanged', __('Unchanged', 'digispot-ai')],
                  ['invalid', __('Skipped', 'digispot-ai')],
                ] as const
              ).map(([key, label]) => (
                <li key={key} className="rounded-md border border-gray-200 p-2 text-center">
                  <div className="text-lg font-semibold tabular-nums">{preview.counts[key]}</div>
                  <div className="text-2xs text-gray-500">{label}</div>
                </li>
              ))}
            </ul>
            {preview.invalid.length > 0 && (
              <div className="max-h-48 overflow-auto rounded-md border border-gray-200">
                <table className="w-full text-left text-xs">
                  <thead className="bg-gray-50 text-2xs uppercase text-gray-500">
                    <tr>
                      <th className="px-2 py-1">{__('Line', 'digispot-ai')}</th>
                      <th className="px-2 py-1">{__('Source', 'digispot-ai')}</th>
                      <th className="px-2 py-1">{__('Why it is skipped', 'digispot-ai')}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {preview.invalid.map((r) => (
                      <tr key={r.line} className="border-t border-gray-100">
                        <td className="px-2 py-1 tabular-nums">{r.line}</td>
                        <td className="max-w-[12rem] truncate px-2 py-1 font-mono">{r.source}</td>
                        <td className="px-2 py-1">{r.reason}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        )}

        {step === 'running' && (
          <div className="space-y-2">
            <div className="h-2 w-full overflow-hidden rounded-full bg-gray-100" role="progressbar" aria-valuenow={progress} aria-valuemin={0} aria-valuemax={100}>
              <div className="h-full bg-brand-500 transition-all" style={{ width: `${progress}%` }} />
            </div>
            <p className="text-xs text-gray-600">{sprintf(_x('Importing… %s%%', '%s: percent done', 'digispot-ai'), progress)}</p>
          </div>
        )}

        {step === 'done' && (
          <div className="space-y-2 text-sm text-gray-700">
            <p>{sprintf(_x('%1$d created, %2$d updated.', '%1$d, %2$d: counts', 'digispot-ai'), result.created, result.updated)}</p>
            {result.failed.length > 0 && (
              <p className="text-xs text-amber-800">
                {sprintf(_x('%d rows could not be saved, for example line %d: %s', 'count, line, reason', 'digispot-ai'), result.failed.length, result.failed[0].line, result.failed[0].reason)}
              </p>
            )}
            <p className="text-xs text-gray-500">
              {__('The whole import is one entry in the change history, where you can undo it.', 'digispot-ai')}{' '}
              <Link to="/seo-audit/changes" className="text-brand-600 hover:text-brand-700">{__('Open change history', 'digispot-ai')}</Link>
            </p>
          </div>
        )}

        <DialogFooter>
          {step === 'preview' && (
            <>
              <Button variant="outline" size="sm" onClick={reset}>{__('Choose another file', 'digispot-ai')}</Button>
              <Button size="sm" disabled={changes === 0} onClick={run}>
                {sprintf(_x('Import %d redirects', '%d: number of new or updated redirects', 'digispot-ai'), changes)}
              </Button>
            </>
          )}
          {step === 'done' && (
            <Button
              size="sm"
              onClick={() => {
                onOpenChange(false);
                reset();
              }}
            >
              {__('Done', 'digispot-ai')}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
