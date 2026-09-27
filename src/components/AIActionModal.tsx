/**
 * AI Action Modal
 *
 * Generic, reusable modal for AI-powered actions.
 * Supports both single and bulk operations with preview and apply workflow,
 * plus friendly, guided onboarding if no AI provider is configured.
 */

import React, { useState, useEffect, useRef } from 'react';
import {
  X,
  Sparkles,
  AlertCircle,
  Check,
  Loader,
  Key,
  ExternalLink,
  RefreshCw
} from 'lucide-react';
import {
  executeAIAction,
  executeBulkAIAction,
  checkAIConfiguration,
  inferGenerationMode,
} from '../api/aiApi';
import { getAITemplate } from '../constants/aiPromptTemplates';
import { isNoOpSuggestion } from '../lib/ai-fix-checkers';

export interface AIActionItem {
  id: number | string;
  title: string;
  currentValue?: string;
  variables: Record<string, string>;
  preview?: boolean; // Show in preview list
}

export interface AIActionModalProps {
  isOpen: boolean;
  onClose: () => void;
  templateId: string;
  items: AIActionItem[];
  onApply: (results: Array<{ id: number | string; value: string }>) => Promise<void>;
  title?: string;
  description?: string;
}

type ItemState = 'pending' | 'generating' | 'success' | 'error';

interface ItemResult {
  id: number | string;
  state: ItemState;
  suggestion?: string;
  error?: string;
}

const AIActionModal: React.FC<AIActionModalProps> = ({
  isOpen,
  onClose,
  templateId,
  items,
  onApply,
  title,
  description,
}) => {
  const [results, setResults] = useState<Map<number | string, ItemResult>>(new Map());
  const [generating, setGenerating] = useState(false);
  const [applying, setApplying] = useState(false);
  const [generated, setGenerated] = useState(false);
  const [isMissingProvider, setIsMissingProvider] = useState(false);
  const [checkingProvider, setCheckingProvider] = useState(false);
  const [banner, setBanner] = useState<{ type: 'error' | 'warning'; message: string } | null>(null);

  // False once the modal closes/unmounts
  const aliveRef = useRef(true);
  useEffect(() => {
    aliveRef.current = isOpen;
    return () => {
      aliveRef.current = false;
    };
  }, [isOpen]);

  const template = getAITemplate(templateId);

  // Reset state when modal opens/closes & verify AI status
  useEffect(() => {
    if (!isOpen) {
      setResults(new Map());
      setGenerating(false);
      setApplying(false);
      setGenerated(false);
      setIsMissingProvider(false);
      setBanner(null);
    } else {
      // Check if AI is configured upon opening
      checkAIConfiguration().then(status => {
        if (!status.configured) {
          setIsMissingProvider(true);
        }
      }).catch(() => {});
    }
  }, [isOpen]);

  // Initialize results
  useEffect(() => {
    if (isOpen && items.length > 0) {
      const initialResults = new Map<number | string, ItemResult>();
      items.forEach(item => {
        initialResults.set(item.id, {
          id: item.id,
          state: 'pending'
        });
      });
      setResults(initialResults);
    }
  }, [isOpen, items]);

  const isProviderError = (msg?: string): boolean => {
    if (!msg) return false;
    return /no ai provider|api key|not configured|choose a provider|invalid api key/i.test(msg);
  };

  /**
   * Generate AI suggestions.
   */
  const handleGenerate = async (): Promise<Map<number | string, ItemResult>> => {
    if (!template) {
      console.error('Template not found:', templateId);
      return new Map();
    }

    setGenerating(true);
    setGenerated(false);
    setIsMissingProvider(false);

    try {
      // Update all to generating state
      const newResults = new Map(results);
      items.forEach(item => {
        newResults.set(item.id, {
          id: item.id,
          state: 'generating'
        });
      });
      setResults(new Map(newResults));

      if (items.length === 1) {
        // Single item - use single API
        const item = items[0];
        const response = await executeAIAction({
          templateId,
          variables: item.variables,
          generationMode: inferGenerationMode(item.variables || {}),
          postId: typeof item.id === 'number' ? item.id : Number(item.id) || undefined,
        });

        if (!response.success && isProviderError(response.error)) {
          setIsMissingProvider(true);
        }

        if (response.success && response.data) {
          const current = String(item.currentValue || '');
          if (isNoOpSuggestion(current, String(response.data))) {
            newResults.set(item.id, {
              id: item.id,
              state: 'error',
              suggestion: response.data,
              error:
                'AI returned the same value as Current — skipped to avoid wasting a fix. Edit manually or regenerate with clearer page context.',
            });
          } else {
            newResults.set(item.id, {
              id: item.id,
              state: 'success',
              suggestion: response.data,
            });
          }
        } else {
          newResults.set(item.id, {
            id: item.id,
            state: 'error',
            suggestion: response.data,
            error: response.error,
          });
        }
      } else {
        // Multiple items - use bulk API
        const response = await executeBulkAIAction({
          templateId,
          items: items.map(item => ({
            id: item.id,
            variables: item.variables,
            generationMode: inferGenerationMode(item.variables || {}),
          })),
          options: {
            parallel: true
          }
        });

        if (!response.success && isProviderError(response.error)) {
          setIsMissingProvider(true);
        }

        if (response.success && response.results) {
          response.results.forEach(result => {
            if (!result.success && isProviderError(result.error)) {
              setIsMissingProvider(true);
            }
            const item = items.find((i) => i.id === result.id);
            const current = String(item?.currentValue || '');
            if (result.success && result.data && isNoOpSuggestion(current, String(result.data))) {
              newResults.set(result.id, {
                id: result.id,
                state: 'error',
                suggestion: result.data,
                error:
                  'AI returned the same value as Current — skipped to avoid a no-op apply.',
              });
            } else {
              newResults.set(result.id, {
                id: result.id,
                state: result.success ? 'success' : 'error',
                suggestion: result.data,
                error: result.error,
              });
            }
          });
        } else {
          // All failed
          items.forEach(item => {
            newResults.set(item.id, {
              id: item.id,
              state: 'error',
              error: response.error || 'Bulk generation failed'
            });
          });
        }
      }

      setResults(new Map(newResults));
      setGenerated(true);
      return newResults;
    } catch (error) {
      console.error('Generation error:', error);
      const errMsg = error instanceof Error ? error.message : 'Unknown error';
      if (isProviderError(errMsg)) {
        setIsMissingProvider(true);
      }
      // Update all to error state
      const newResults = new Map(results);
      items.forEach(item => {
        newResults.set(item.id, {
          id: item.id,
          state: 'error',
          error: errMsg
        });
      });
      setResults(new Map(newResults));
      setGenerated(true);
      return newResults;
    } finally {
      setGenerating(false);
    }
  };

  /**
   * Apply the successful suggestions from a results map.
   */
  const applyResults = async (resultsMap: Map<number | string, ItemResult>) => {
    setApplying(true);
    setBanner(null);

    try {
      const successfulResults: Array<{ id: number | string; value: string }> = [];

      resultsMap.forEach((result, id) => {
        if (result.state !== 'success' || !result.suggestion) return;
        const item = items.find((i) => i.id === id);
        if (isNoOpSuggestion(String(item?.currentValue || ''), result.suggestion)) {
          return;
        }
        successfulResults.push({
          id,
          value: result.suggestion,
        });
      });

      if (successfulResults.length === 0) {
        throw new Error(
          'No useful suggestions to apply — AI output matched Current on every item. Try regenerating or edit the field manually.'
        );
      }

      await onApply(successfulResults);
      onClose();
    } catch (error) {
      console.error('Apply error:', error);
      setBanner({
        type: 'error',
        message: error instanceof Error ? error.message : 'Failed to apply changes',
      });
    } finally {
      setApplying(false);
    }
  };

  const handleApplyAll = () => applyResults(results);

  const handleRetryAfterConfig = async () => {
    setCheckingProvider(true);
    try {
      const status = await checkAIConfiguration();
      if (status.configured) {
        setIsMissingProvider(false);
        setBanner(null);
        await handleGenerate();
      } else {
        setBanner({
          type: 'warning',
          message: 'AI provider is not active yet. Save your API key in AI Provider and try again.',
        });
      }
    } catch {
      setBanner({
        type: 'error',
        message: 'Could not verify AI settings. Please check your API key.',
      });
    } finally {
      setCheckingProvider(false);
    }
  };

  const openAISettings = () => {
    const settingsUrl = `${window.location.pathname}?page=digispot-ai-ai-settings#/settings/ai-provider`;
    window.open(settingsUrl, '_blank');
  };

  const handleEditSuggestion = (id: number | string, newValue: string) => {
    const newResults = new Map(results);
    const current = newResults.get(id);
    if (current) {
      newResults.set(id, {
        ...current,
        suggestion: newValue
      });
      setResults(new Map(newResults));
    }
  };

  if (!isOpen) return null;

  const successCount = Array.from(results.values()).filter(r => r.state === 'success').length;
  const errorCount = Array.from(results.values()).filter(r => r.state === 'error').length;

  return (
    <div className="fixed inset-0 bg-black/50 backdrop-blur-2xs flex items-center justify-center z-50 p-4">
      <div className="bg-white rounded-2xl shadow-xl border border-gray-200 max-w-3xl w-full max-h-[90vh] overflow-hidden flex flex-col animate-in fade-in zoom-in-95 duration-200">
        {/* Header */}
        <div className="flex items-center justify-between p-5 sm:p-6 border-b border-gray-100 bg-gradient-to-r from-blue-50/80 via-indigo-50/30 to-white">
          <div className="flex items-center space-x-3">
            <div className="w-10 h-10 bg-brand-500 rounded-xl flex items-center justify-center shadow-xs">
              <Sparkles className="w-5 h-5 text-white" />
            </div>
            <div>
              <h2 className="text-lg font-bold text-gray-900">
                {title || template?.name || 'AI Fix Generator'}
              </h2>
              <p className="text-xs text-gray-500 mt-0.5">
                {description || template?.description || `Processing ${items.length} item${items.length > 1 ? 's' : ''}`}
              </p>
            </div>
          </div>
          <button
            onClick={onClose}
            className="text-gray-400 hover:text-gray-600 p-1.5 rounded-lg hover:bg-gray-100 transition-colors"
          >
            <X size={20} />
          </button>
        </div>

        {/* Content */}
        <div className="flex-1 overflow-y-auto p-5 sm:p-6 space-y-4">
          {banner && (
            <div
              role="alert"
              className={`flex items-start gap-2 rounded-lg border px-3 py-2.5 text-sm ${
                banner.type === 'error'
                  ? 'border-red-200 bg-red-50 text-red-800'
                  : 'border-amber-200 bg-amber-50 text-amber-900'
              }`}
            >
              <AlertCircle size={16} className="mt-0.5 shrink-0" />
              <p className="flex-1">{banner.message}</p>
              <button
                type="button"
                onClick={() => setBanner(null)}
                className="shrink-0 rounded p-0.5 opacity-60 hover:opacity-100"
                aria-label="Dismiss"
              >
                <X size={14} />
              </button>
            </div>
          )}
          {/* Missing AI Provider Guided State */}
          {isMissingProvider ? (
            <div className="bg-gradient-to-br from-blue-50/60 via-indigo-50/30 to-white border border-brand-200/80 rounded-2xl p-6 shadow-xs space-y-5">
              <div className="flex items-start gap-4">
                <div className="w-12 h-12 rounded-2xl bg-brand-500 text-white flex items-center justify-center shrink-0 shadow-md">
                  <Key className="w-6 h-6" />
                </div>
                <div className="space-y-1">
                  <div className="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-brand-100 text-brand-800 text-3xs font-bold uppercase tracking-wider">
                    <Sparkles size={11} /> 1-Minute Quick Setup
                  </div>
                  <h3 className="text-base font-bold text-gray-900">
                    Connect an AI Provider to Generate Fixes
                  </h3>
                  <p className="text-xs text-gray-600 leading-relaxed">
                    Digispot AI connects directly with your preferred AI provider to generate high-ranking meta tags, fix headings, and optimize SEO in 1 click.
                  </p>
                </div>
              </div>

              {/* Supported Providers Grid */}
              <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-1">
                {[
                  { name: 'OpenAI', model: 'GPT-4o / mini', color: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
                  { name: 'Anthropic', model: 'Claude 3.5', color: 'bg-amber-50 text-amber-700 border-amber-200' },
                  { name: 'Google Gemini', model: 'Gemini 2.0', color: 'bg-brand-50 text-brand-700 border-brand-200' },
                  { name: 'DeepSeek', model: 'DeepSeek V3 / R1', color: 'bg-brand-50 text-brand-700 border-brand-200' },
                ].map((prov) => (
                  <div key={prov.name} className={`p-2.5 rounded-xl border text-center ${prov.color}`}>
                    <p className="text-xs font-bold">{prov.name}</p>
                    <p className="text-3xs opacity-80 mt-0.5">{prov.model}</p>
                  </div>
                ))}
              </div>

              {/* Step Checklist */}
              <div className="bg-white/80 border border-gray-200/80 rounded-xl p-4 space-y-2 text-xs text-gray-700">
                <div className="flex items-center gap-2 font-medium">
                  <span className="w-5 h-5 rounded-full bg-brand-100 text-brand-700 flex items-center justify-center text-3xs font-bold">1</span>
                  <span>Open <strong>AI Provider Settings</strong> in a new tab</span>
                </div>
                <div className="flex items-center gap-2 font-medium">
                  <span className="w-5 h-5 rounded-full bg-brand-100 text-brand-700 flex items-center justify-center text-3xs font-bold">2</span>
                  <span>Select your preferred provider & paste your API key (stored securely with AES encryption)</span>
                </div>
                <div className="flex items-center gap-2 font-medium">
                  <span className="w-5 h-5 rounded-full bg-brand-100 text-brand-700 flex items-center justify-center text-3xs font-bold">3</span>
                  <span>Click <strong>"I've Added My Key"</strong> below to generate your fixes instantly</span>
                </div>
              </div>

              {/* Action Buttons */}
              <div className="flex flex-wrap items-center gap-3 pt-2">
                <button
                  type="button"
                  onClick={openAISettings}
                  className="inline-flex items-center gap-2 px-4 py-2.5 bg-brand-500 text-white hover:text-white text-xs font-bold rounded-xl hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 cursor-pointer"
                >
                  <Key size={14} />
                  Configure AI Provider
                  <ExternalLink size={13} />
                </button>

                <button
                  type="button"
                  onClick={handleRetryAfterConfig}
                  disabled={checkingProvider}
                  className="inline-flex items-center gap-2 px-4 py-2.5 bg-white text-gray-700 border border-gray-300 text-xs font-bold rounded-xl hover:bg-gray-50 shadow-2xs transition-colors cursor-pointer disabled:opacity-50"
                >
                  {checkingProvider ? <Loader size={14} className="animate-spin text-brand-600" /> : <RefreshCw size={14} />}
                  I've Added My Key — Retry Fix
                </button>
              </div>
            </div>
          ) : (
            /* Standard Items List */
            items.map(item => {
              const result = results.get(item.id);
              const state = result?.state || 'pending';

              return (
                <div
                  key={item.id}
                  className={`border rounded-xl p-4 transition-all ${
                    state === 'success'
                      ? 'border-emerald-200 bg-emerald-50/50'
                      : state === 'error'
                        ? 'border-rose-200 bg-rose-50/50'
                        : state === 'generating'
                          ? 'border-brand-200 bg-brand-50/50'
                          : 'border-gray-200/90 bg-white'
                  }`}
                >
                  {/* Item Header */}
                  <div className="flex items-start justify-between mb-2">
                    <div className="flex-1">
                      <h3 className="text-xs font-bold text-gray-900">{item.title}</h3>
                      {item.currentValue && (
                        <div className="text-2xs text-gray-600 mt-0.5">
                          <span className="font-semibold text-gray-500 uppercase tracking-wide">Current:</span> {item.currentValue}
                        </div>
                      )}
                    </div>
                    {/* State Icon */}
                    {state === 'generating' && (
                      <Loader className="w-4 h-4 text-brand-600 animate-spin" />
                    )}
                    {state === 'success' && (
                      <Check className="w-4 h-4 text-emerald-600" />
                    )}
                    {state === 'error' && (
                      <AlertCircle className="w-4 h-4 text-rose-600" />
                    )}
                  </div>

                  {/* AI Suggestion */}
                  {state === 'success' && result?.suggestion && (
                    <div className="mt-3">
                      <label className="text-3xs font-bold text-brand-700 uppercase tracking-wider mb-1.5 block">
                        AI Recommended Fix
                      </label>
                      <textarea
                        value={result.suggestion}
                        onChange={e => handleEditSuggestion(item.id, e.target.value)}
                        className="w-full px-3 py-2 border border-brand-200 rounded-lg text-xs font-medium text-gray-900 bg-white focus:outline-none focus:ring-2 focus:ring-brand-500/30 focus:border-brand-500"
                        rows={Math.min(Math.ceil(result.suggestion.length / 60), 4)}
                      />
                      <p className="text-3xs text-gray-400 mt-1">
                        {result.suggestion.length} characters · Click inside to edit if desired
                      </p>
                    </div>
                  )}

                  {/* Error Message */}
                  {state === 'error' && result?.error && (
                    <div className="mt-2 text-2xs text-rose-700 flex items-start space-x-2 bg-rose-50 border border-rose-100 p-2 rounded-lg">
                      <AlertCircle className="w-3.5 h-3.5 mt-0.5 shrink-0 text-rose-600" />
                      <span>{result.error}</span>
                    </div>
                  )}
                </div>
              );
            })
          )}
        </div>

        {/* Footer */}
        <div className="border-t border-gray-100 p-4 sm:p-5 bg-gray-50/80">
          {generated && !isMissingProvider && (
            <div className="mb-3 flex items-center justify-between text-xs">
              <div className="flex items-center space-x-4">
                <span className="text-emerald-700 font-bold">
                  ✓ {successCount} suggestion{successCount !== 1 ? 's' : ''} generated
                </span>
                {errorCount > 0 && (
                  <span className="text-rose-600 font-medium">
                    ✗ {errorCount} failed
                  </span>
                )}
              </div>
            </div>
          )}

          {isMissingProvider ? (
            <div className="flex items-center justify-between">
              <span className="text-xs text-gray-500">
                AI provider connection required to run fixes.
              </span>
              <button
                type="button"
                onClick={onClose}
                className="px-4 py-2 border border-gray-300 rounded-xl text-xs font-semibold text-gray-700 hover:bg-gray-100 transition-colors cursor-pointer"
              >
                Close
              </button>
            </div>
          ) : (
            <div className="flex items-center justify-end space-x-3">
              <button
                onClick={onClose}
                disabled={applying}
                className="px-4 py-2 border border-gray-300 rounded-xl text-xs font-semibold text-gray-700 hover:bg-gray-100 transition-colors disabled:opacity-50 cursor-pointer"
              >
                Cancel
              </button>

              {!generated && (
                <button
                  onClick={handleGenerate}
                  disabled={generating}
                  className="px-5 py-2 bg-brand-500 text-white hover:text-white text-xs font-bold rounded-xl hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50 flex items-center space-x-2 shadow-xs cursor-pointer"
                >
                  {generating ? (
                    <>
                      <Loader className="w-3.5 h-3.5 animate-spin" />
                      <span>Generating suggestions…</span>
                    </>
                  ) : (
                    <>
                      <Sparkles className="w-3.5 h-3.5" />
                      <span>Generate AI Fixes</span>
                    </>
                  )}
                </button>
              )}

              {generated && successCount > 0 && (
                <button
                  onClick={handleApplyAll}
                  disabled={applying}
                  className="px-5 py-2 bg-emerald-600 text-white hover:text-white text-xs font-bold rounded-xl hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-emerald-600/25 hover:ring-2 hover:ring-emerald-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50 flex items-center space-x-2 shadow-xs cursor-pointer"
                >
                  {applying ? (
                    <>
                      <Loader className="w-3.5 h-3.5 animate-spin" />
                      <span>Applying changes…</span>
                    </>
                  ) : (
                    <>
                      <Check className="w-3.5 h-3.5" />
                      <span>Apply All ({successCount})</span>
                    </>
                  )}
                </button>
              )}
            </div>
          )}
        </div>
      </div>
    </div>
  );
};

export default AIActionModal;
