import { Save, RotateCcw, Loader2, RefreshCw } from 'lucide-react';
import { __ } from '@wordpress/i18n';

interface ActionButtonsProps {
  onSave: () => void;
  onReset: () => void;
  onRegenerate?: () => void;
  isSaving?: boolean;
  isRegenerating?: boolean;
  hasUnsavedChanges?: boolean;
}

export function ActionButtons({
  onSave,
  onReset,
  onRegenerate,
  isSaving = false,
  isRegenerating = false,
  hasUnsavedChanges = false,
}: ActionButtonsProps) {
  const busy = isSaving || isRegenerating;

  return (
    <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 pt-4 mt-6 border-t border-gray-200">
      <div className="order-2 sm:order-1">
        <button
          type="button"
          onClick={onReset}
          disabled={busy}
          className="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
        >
          <RotateCcw size={15} />
          {__('Reset', 'digispot-ai')}
        </button>
      </div>

      <div className="flex flex-col sm:flex-row items-start sm:items-center gap-3 order-1 sm:order-2 w-full sm:w-auto">
        <p className="text-xs text-gray-500 sm:text-right">
          {isRegenerating
            ? __('Rebuilding XML sitemap files…', 'digispot-ai')
            : isSaving
              ? __('Saving settings…', 'digispot-ai')
              : hasUnsavedChanges
                ? __('You have unsaved changes.', 'digispot-ai')
                : __('Sitemap regenerates automatically after saving.', 'digispot-ai')}
        </p>
        <div className="flex items-center gap-2 shrink-0">
          {onRegenerate && (
            <button
              type="button"
              onClick={onRegenerate}
              disabled={busy}
              className="inline-flex items-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
            >
              {isRegenerating ? (
                <Loader2 size={15} className="animate-spin" />
              ) : (
                <RefreshCw size={15} />
              )}
              {isRegenerating ? __('Regenerating…', 'digispot-ai') : __('Regenerate now', 'digispot-ai')}
            </button>
          )}
          <button
            type="button"
            onClick={onSave}
            disabled={busy}
            className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-3 py-1.5 text-sm font-medium text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50"
          >
            {isSaving ? <Loader2 size={15} className="animate-spin" /> : <Save size={15} />}
            {isSaving ? __('Saving…', 'digispot-ai') : __('Save settings', 'digispot-ai')}
          </button>
        </div>
      </div>
    </div>
  );
}
