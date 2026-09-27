import React, { useState, useEffect } from 'react';
import { Sparkles, Loader, XCircle } from 'lucide-react';
import AIActionModal, { type AIActionItem } from '../AIActionModal';
import { getAPIBase, getDefaultHeaders } from '../../api/apiConfig';
import { readApiErrorMessage, toUserApiMessage } from '../../api/apiErrors';
import {
  AI_FIXABLE_CHECKERS,
  buildAiFixVariables,
  buildUpdateChanges,
  getAiFixCapability,
  isNoOpSuggestion,
  type IssueEvidenceData,
  type PageEnrichment,
} from '../../lib/ai-fix-checkers';

interface Issue {
  checker_id: string;
  checker_name: string;
  category: string;
  severity: string;
  affected_pages: number;
}

interface AffectedPage {
  id: number;
  title: string;
  url: string;
  edit_url: string;
  post_type?: string;
  issue_score: number;
  message: string;
  recommendation: string;
  data?: IssueEvidenceData | null;
}

interface AIBulkFixModalProps {
  issue: Issue;
  onClose: () => void;
  onComplete: () => void;
  /** Prefer in-plugin notice over browser alert(). */
  onNotify?: (notice: { variant: 'success' | 'error' | 'warning' | 'info'; title?: string; message: string }) => void;
}

/**
 * Legacy issues-summary entry point. Uses the same AIActionModal +
 * /update-content path as SiteWideIssuesList so Elementor / Woo / CPT pages
 * get preview-before-apply and correct meta persistence.
 */
const AIBulkFixModal: React.FC<AIBulkFixModalProps> = ({ issue, onClose, onComplete, onNotify }) => {
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [pages, setPages] = useState<AffectedPage[]>([]);
  const [enrichedData, setEnrichedData] = useState<Record<number, PageEnrichment>>({});
  const [modalOpen, setModalOpen] = useState(false);
  const [applying, setApplying] = useState(false);

  const aiConfig = AI_FIXABLE_CHECKERS[issue.checker_id];

  useEffect(() => {
    let cancelled = false;

    const load = async () => {
      if (!aiConfig) {
        setError(`"${issue.checker_name}" is not AI-fixable yet. Use Quick Edit or open the page editor.`);
        setLoading(false);
        return;
      }

      try {
        setLoading(true);
        setError(null);
        const severityParam = issue.severity ? `&severity=${encodeURIComponent(issue.severity)}` : '';
        const response = await fetch(
          `${getAPIBase()}/seo-audit/pages/by-issue?checker_id=${encodeURIComponent(issue.checker_id)}${severityParam}&per_page=100`,
          { headers: getDefaultHeaders() },
        );
        if (!response.ok) {
          throw new Error(await readApiErrorMessage(response, 'ai-fix'));
        }
        const data = await response.json();
        const items: AffectedPage[] = (data.items || [])
          .slice(0, 25)
          .filter((page: AffectedPage) => getAiFixCapability(issue.checker_id, page).canFix);

        if (cancelled) return;

        if (items.length === 0) {
          const sample = (data.items || [])[0] as AffectedPage | undefined;
          const capability = getAiFixCapability(issue.checker_id, sample || {});
          setError(
            capability.canFix === false
              ? capability.userHint
              : 'No AI-fixable pages found for this issue.'
          );
          setLoading(false);
          return;
        }

        const enriched: Record<number, PageEnrichment> = {};
        await Promise.all(
          items.map(async (page) => {
            try {
              const postType = encodeURIComponent(page.post_type || 'page');
              const metaRes = await fetch(`${getAPIBase()}/meta/${postType}/${page.id}`, {
                headers: getDefaultHeaders(),
              });
              if (metaRes.ok) {
                enriched[page.id] = await metaRes.json();
              }
            } catch {
              /* keep going with empty enrichment */
            }
          }),
        );

        if (cancelled) return;
        setPages(items);
        setEnrichedData(enriched);
        setModalOpen(true);
      } catch (err) {
        if (!cancelled) {
          setError(toUserApiMessage(err, 'ai-fix'));
        }
      } finally {
        if (!cancelled) setLoading(false);
      }
    };

    load();
    return () => {
      cancelled = true;
    };
  }, [issue.checker_id, issue.severity, issue.checker_name, aiConfig]);

  const handleApply = async (results: Array<{ id: number | string; value: string }>) => {
    if (!aiConfig) return;
    setApplying(true);
    try {
      let succeeded = 0;
      let failed = 0;
      let skipped = 0;

      for (const result of results) {
        try {
          const page = pages.find((p) => p.id === Number(result.id));
          const built = buildAiFixVariables(aiConfig.field, {
            title: page?.title || '',
            message: page?.message,
            recommendation: page?.recommendation,
            enriched: enrichedData[page?.id || 0],
            issueData: page?.data,
          });
          if (isNoOpSuggestion(built.currentValue, result.value)) {
            skipped++;
            continue;
          }

          const response = await fetch(`${getAPIBase()}/update-content`, {
            method: 'POST',
            headers: getDefaultHeaders(),
            body: JSON.stringify({
              id: result.id,
              type: page?.post_type || 'page',
              changes: buildUpdateChanges(aiConfig.field, result.value),
            }),
          });
          if (!response.ok) {
            throw new Error(await readApiErrorMessage(response, 'ai-fix'));
          }
          succeeded++;
        } catch {
          failed++;
        }
      }

      if (succeeded === 0 && failed === 0) {
        onNotify?.({
          variant: 'warning',
          title: 'Nothing to apply',
          message: skipped
            ? 'AI suggestions matched current values — no pages were updated.'
            : 'No suggestions were applied.',
        });
      } else if (failed === 0) {
        onNotify?.({
          variant: 'success',
          title: 'AI fixes applied',
          message: `Updated ${succeeded} page${succeeded === 1 ? '' : 's'} with AI suggestions.`,
        });
      } else {
        onNotify?.({
          variant: 'warning',
          title: 'Partial success',
          message: `Updated ${succeeded} page(s); ${failed} failed.`,
        });
      }
      onComplete();
      onClose();
    } finally {
      setApplying(false);
    }
  };

  if (loading) {
    return (
      <div className="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
        <div className="bg-white rounded-lg p-8 shadow-lg">
          <Loader className="w-8 h-8 animate-spin text-brand-500 mx-auto" />
          <p className="mt-4 text-gray-600 text-sm">Loading affected pages…</p>
        </div>
      </div>
    );
  }

  if (error || !aiConfig) {
    return (
      <div className="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
        <div className="bg-white rounded-lg max-w-md w-full p-6 shadow-lg">
          <div className="flex items-start gap-3">
            <XCircle className="w-5 h-5 text-red-500 shrink-0 mt-0.5" />
            <div>
              <h3 className="font-semibold text-gray-900">AI Fix unavailable</h3>
              <p className="text-sm text-gray-600 mt-1">{error || 'This issue type cannot be fixed with AI yet.'}</p>
              <button
                type="button"
                onClick={onClose}
                className="mt-4 px-4 py-2 text-sm font-medium rounded-lg border border-gray-300 hover:bg-gray-50"
              >
                Close
              </button>
            </div>
          </div>
        </div>
      </div>
    );
  }

  if (pages.length === 0) {
    return (
      <div className="fixed inset-0 bg-black/50 flex items-center justify-center z-50 p-4">
        <div className="bg-white rounded-lg max-w-md w-full p-6 shadow-lg text-center">
          <Sparkles className="w-8 h-8 text-brand-600 mx-auto mb-3" />
          <p className="text-sm text-gray-700">No affected pages found for this issue.</p>
          <button
            type="button"
            onClick={onClose}
            className="mt-4 px-4 py-2 text-sm font-medium rounded-lg border border-gray-300 hover:bg-gray-50"
          >
            Close
          </button>
        </div>
      </div>
    );
  }

  return (
    <>
      {applying && (
        <div className="fixed inset-0 bg-black/40 flex items-center justify-center z-[60]">
          <div className="bg-white rounded-lg p-6 shadow-lg text-center">
            <Loader className="w-8 h-8 animate-spin text-brand-600 mx-auto" />
            <p className="mt-3 text-sm text-gray-700">Applying AI fixes…</p>
          </div>
        </div>
      )}
      {modalOpen && (
        <AIActionModal
          isOpen={modalOpen}
          onClose={() => {
            if (!applying) {
              setModalOpen(false);
              onClose();
            }
          }}
          templateId={aiConfig.templateId}
          title={`AI Fix: ${issue.checker_name}`}
          description={`Generate and preview fixes for up to ${pages.length} affected page(s).`}
          items={pages.map((page): AIActionItem => {
            const siblingTitles = pages.map((p) => p.title);
            const capability = getAiFixCapability(issue.checker_id, page);
            const built = buildAiFixVariables(aiConfig.field, {
              title: page.title,
              url: page.url,
              message: page.message,
              recommendation: page.recommendation,
              enriched: enrichedData[page.id],
              issueData: page.data,
              reasonCode: capability.canFix ? capability.reasonCode : page.message,
              siblingTitles,
            });
            return {
              id: page.id,
              title: page.title,
              currentValue: built.currentValue,
              variables: built.variables,
            };
          })}
          onApply={handleApply}
        />
      )}
    </>
  );
};

export default AIBulkFixModal;
