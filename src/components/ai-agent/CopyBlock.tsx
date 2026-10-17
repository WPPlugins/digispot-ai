import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Check, Copy, Download, XCircle } from 'lucide-react';

/**
 * A copyable block (command, config, token, prompt). Copies with the Clipboard
 * API, falls back to execCommand, and says so when neither works (plain-http
 * admin, locked-down browsers) instead of claiming "Copied": a token shown once
 * must never be lost to a silent copy failure.
 */
export function CopyBlock({ text, label, prose = false, downloadFilename }: { text: string; label: string; prose?: boolean; downloadFilename?: string }) {
  const [state, setState] = useState<'idle' | 'copied' | 'failed'>('idle');
  const copy = async () => {
    let ok = false;
    try {
      await navigator.clipboard.writeText(text);
      ok = true;
    } catch {
      try {
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        ok = document.execCommand('copy');
        area.remove();
      } catch {
        ok = false;
      }
    }
    setState(ok ? 'copied' : 'failed');
    window.setTimeout(() => setState('idle'), ok ? 1500 : 4000);
  };
  const download = () => {
    const blob = new Blob([text], { type: 'text/plain' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = downloadFilename || 'config.txt';
    a.click();
    URL.revokeObjectURL(url);
  };
  return (
    <div className="relative group">
      <pre className={`max-h-56 overflow-auto whitespace-pre-wrap rounded-md border border-gray-200 bg-gray-50 border-gray-200/60 p-3.5 shadow-inner leading-relaxed text-gray-800 ${downloadFilename ? 'pr-32' : 'pr-16'} ${prose ? 'break-words font-sans text-xs' : 'break-all font-mono text-3xs'}`}>{text}</pre>
      <div className="absolute right-1.5 top-1.5 flex items-center gap-1">
        {downloadFilename && (
          <button
            type="button"
            onClick={download}
            aria-label={__('Download config', 'digispot-ai')}
            className="inline-flex items-center gap-1 rounded border border-gray-200 bg-white px-1.5 py-0.5 text-3xs text-gray-700 hover:bg-gray-50 shadow-2xs"
          >
            <Download size={11} />
            {__('Download', 'digispot-ai')}
          </button>
        )}
        <button
          type="button"
          onClick={copy}
          aria-label={label}
          className="inline-flex items-center gap-1 rounded border border-gray-200 bg-white px-1.5 py-0.5 text-3xs text-gray-700 hover:bg-gray-50 shadow-2xs"
        >
          {state === 'copied' ? <Check size={11} className="text-emerald-500" /> : state === 'failed' ? <XCircle size={11} className="text-red-500" /> : <Copy size={11} />}
          {state === 'copied' ? __('Copied', 'digispot-ai') : state === 'failed' ? __('Select and copy', 'digispot-ai') : __('Copy', 'digispot-ai')}
        </button>
      </div>
      {state === 'failed' && (
        <p role="alert" className="mt-1 text-3xs text-red-600">
          {__('Your browser blocked copying. Select the text above and copy it yourself (Ctrl+C or Cmd+C).', 'digispot-ai')}
        </p>
      )}
    </div>
  );
}
