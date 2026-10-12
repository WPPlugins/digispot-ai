import React from 'react';
import { AlertTriangle } from 'lucide-react';
import { __ } from '@wordpress/i18n';

interface ErrorBoundaryProps {
  children: React.ReactNode;
  /** Optional reset key — when it changes, the boundary clears its error
   *  state (e.g. pass the current route so navigating away recovers). */
  resetKey?: string;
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
      return (
        <div className="flex flex-col items-center justify-center bg-white border border-gray-200 rounded-card shadow-card px-6 py-12 text-center">
          <AlertTriangle className="mb-3 h-10 w-10 text-red-500" />
          <h2 className="mb-1 text-lg font-semibold text-gray-900">{__('Something went wrong', 'digispot-ai')}</h2>
          <p className="mb-2 max-w-md text-sm text-gray-500">
            {__('This page hit an unexpected error. You can retry, or use the navigation above to go to another page.', 'digispot-ai')}
          </p>
          {this.state.error && (
            <pre className="mb-4 max-w-xl overflow-x-auto rounded-lg bg-gray-50 p-2.5 text-left text-xs font-mono text-rose-600 border border-gray-200">
              {this.state.error.message}
            </pre>
          )}
          <button
            onClick={() => this.setState({ hasError: false, error: null })}
            className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white transition-all duration-150 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs cursor-pointer"
          >
            {__('Try Again', 'digispot-ai')}
          </button>
        </div>
      );
    }

    return this.props.children;
  }
}

export default ErrorBoundary;
