import { AppNotice } from '../ui/app-notice'
import { TASK_LABELS, type RunnerState } from '../../hooks/useMigrationRunner'
import { __ } from '@wordpress/i18n';

/**
 * Running progress bar + failed-state notice for an in-flight migration
 * batch run, shared by the Setup Wizard and Settings -> Migration. Neither
 * caller uses this for the 'done' phase — each renders its own results
 * afterwards (compact ImportResults in the wizard, full ImportResults +
 * AuditHandoff in Migration).
 */
export function RunProgress({
  run,
  onResume,
  hint,
}: {
  run: RunnerState
  onResume: () => void
  /** Extra line under the progress bar. Only Migration passes one — it's the page a reload/close is most likely mid-run. */
  hint?: string
}) {
  if (run.phase === 'running') {
    return (
      <div className="space-y-2" aria-live="polite">
        <div className="flex items-center justify-between gap-3 text-sm">
          <span className="text-gray-800">{run.task ? TASK_LABELS[run.task] : TASK_LABELS.start}</span>
          <span className="font-medium tabular-nums text-brand-600">{run.progressPct}%</span>
        </div>
        <div className="h-2 overflow-hidden rounded-full bg-gray-200">
          <div className="h-full bg-brand-500 transition-all duration-300" style={{ width: `${run.progressPct}%` }} />
        </div>
        {hint && <p className="text-xs text-gray-500">{hint}</p>}
      </div>
    )
  }

  if (run.phase === 'failed') {
    return (
      <AppNotice
        variant="error"
        title={__('The import stopped', 'digispot-ai')}
        message={run.error ?? __('Nothing was lost; press Resume to continue.', 'digispot-ai')}
        action={{ label: __('Resume import', 'digispot-ai'), onClick: onResume }}
      />
    )
  }

  return null
}
