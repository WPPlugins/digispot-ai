import React from 'react';
import { AlertTriangle } from 'lucide-react';
import { __ } from '@wordpress/i18n';

interface ErrorBoundaryProps {
  children: React.ReactNode;
  /** Optional reset key — when it changes, the boundary clears its error
   *  state (e.g. pass the current route so navigating away recovers). */
  resetKey?: string;
  /** Rendered instead of the full-panel message (add-on slots use a compact one). */
  fallback?: React.ReactNode;
}

/**
 * A lazy chunk from an older build (the plugin was updated or rebuilt while this tab
 * stayed open) 404s. React.lazy keeps that rejection, so only a full page load recovers.
 */
const STALE_CHUNK = /dynamically imported module|Importing a module script failed|Loading (CSS )?chunk|error loading dynamically/i;
const RELOAD_KEY = 'digispot_chunk_reload_at';

function isStaleChunk(error: Error | null): boolean {
  return !!error && STALE_CHUNK.test(error.message);
}

/** Reloads once per minute at most, so a chunk that is really missing cannot loop. */
function reloadForStaleChunk(): boolean {
  try {
    const last = Number(sessionStorage.getItem(RELOAD_KEY)) || 0;
    if (Date.now() - last < 60_000) return false;
    sessionStorage.setItem(RELOAD_KEY, String(Date.now()));
  } catch {
    return false;
  }
  window.location.reload();
  return true;
}

interface ErrorBoundaryState {
  hasError: boolean;
  error: Error | null;
}

/**
 * Catches render/lifecycle errors in any descendant so a single page crash
 * shows a contained fallback instead of blanking the entire admin SPA (and
 * breaking all subsequent navigation).
 */
class ErrorBoundary extends React.Component<ErrorBoundaryProps, ErrorBoundaryState> {
  constructor(props: ErrorBoundaryProps) {
    super(props);
    this.state = { hasError: false, error: null };
  }

  static getDerivedStateFromError(error: Error): ErrorBoundaryState {
    return { hasError: true, error };
  }

  componentDidCatch(error: Error, info: React.ErrorInfo) {
    if (isStaleChunk(error) && reloadForStaleChunk()) return;
    // Surface to the console for debugging; the UI stays usable.
    console.error('Digispot AI: a page crashed and was contained by the error boundary.', error, info);
  }

  componentDidUpdate(prevProps: ErrorBoundaryProps) {
    // Recover automatically when the consumer's resetKey changes (e.g. route change).
    if (this.state.hasError && prevProps.resetKey !== this.props.resetKey) {
      this.setState({ hasError: false, error: null });
    }
  }

  render() {
    if (this.state.hasError) {
      if (this.props.fallback !== undefined) return this.props.fallback;
      const stale = isStaleChunk(this.state.error);
      return (
        <div className="flex flex-col items-center justify-center bg-white border border-gray-200 rounded-card shadow-card px-6 py-12 text-center">
          <AlertTriangle className="mb-3 h-10 w-10 text-red-500" />
          <h2 className="mb-1 text-lg font-semibold text-gray-900">
            {stale ? __('Digispot AI was updated', 'digispot-ai') : __('Something went wrong', 'digispot-ai')}
          </h2>
          <p className="mb-2 max-w-md text-sm text-gray-500">
            {stale
              ? __('This tab is still running the previous version. Reload the page to load the new one.', 'digispot-ai')
              : __('This page hit an unexpected error. You can retry, or use the navigation above to go to another page.', 'digispot-ai')}
          </p>
          {this.state.error && !stale && (
            <pre className="mb-4 max-w-xl overflow-x-auto rounded-lg bg-gray-50 p-2.5 text-left text-xs font-mono text-rose-600 border border-gray-200">
              {this.state.error.message}
            </pre>
          )}
          <button
            onClick={() => (stale ? window.location.reload() : this.setState({ hasError: false, error: null }))}
            className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white transition-all duration-150 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs cursor-pointer"
          >
            {stale ? __('Reload page', 'digispot-ai') : __('Try Again', 'digispot-ai')}
          </button>
        </div>
      );
    }

    return this.props.children;
  }
}

export default ErrorBoundary;
