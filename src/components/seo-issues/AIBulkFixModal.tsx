import React, { useState, useEffect } from 'react';
import { Sparkles, Loader, XCircle } from 'lucide-react';
import AIActionModal, { type AIActionItem, type ApplyOutcome } from '../AIActionModal';
import { verificationFromUpdate } from '../../api/headCompatApi';
import { verificationSummaryText } from '../../lib/fixVerification';
import { toUserApiMessage } from '../../api/apiErrors';
import { getPagesByIssue } from '../../api/seoIssuesApi';
import { getPageMeta, newChangeBatch, updateContent } from '../../api/pageContentApi';
import {
  AI_FIXABLE_CHECKERS,
  buildAiFixVariables,
  buildUpdateChanges,
  getAiFixCapability,
  isNoOpSuggestion,
  type IssueEvidenceData,
  type PageEnrichment,
} from '../../lib/ai-fix-checkers';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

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
        setError(sprintf(_x('"%s" is not AI-fixable yet. Use Quick Edit or open the page editor.', '%s: checker name', 'digispot-ai'), issue.checker_name));
        setLoading(false);
        return;
      }

      try {
        setLoading(true);
        setError(null);
        const data = await getPagesByIssue<{ items?: AffectedPage[] }>(issue.checker_id, { severity: issue.severity || undefined, perPage: 100 });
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
              : __('No AI-fixable pages found for this issue.', 'digispot-ai')
          );
          setLoading(false);
          return;
        }

        const enriched: Record<number, PageEnrichment> = {};
        await Promise.all(
          items.map(async (page) => {
            try {
              enriched[page.id] = await getPageMeta<PageEnrichment>(page.post_type || 'page', page.id);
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

  const handleApply = async (
    results: Array<{ id: number | string; value: string }>,
  ): Promise<ApplyOutcome[] | void> => {
    if (!aiConfig) return;
    setApplying(true);
    try {
      const outcomes: ApplyOutcome[] = [];
      let succeeded = 0;
      // One change-history batch for the whole run: "Undo all" reverts it.
      const changeBatch = newChangeBatch();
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

          const json = await updateContent({
            id: result.id,
            type: page?.post_type || 'page',
            changes: buildUpdateChanges(aiConfig.field, result.value),
            change_source: 'ai',
            change_batch: changeBatch,
          });
          outcomes.push({ id: result.id, status: 'success', verification: verificationFromUpdate(json) });
          succeeded++;
        } catch (err) {
          outcomes.push({ id: result.id, status: 'failed', error: err instanceof Error ? err.message : __('Update failed', 'digispot-ai') });
          failed++;
        }
      }
      const liveSummary = verificationSummaryText(outcomes.map((o) => o.verification));

      if (succeeded === 0 && failed === 0) {
        onNotify?.({
          variant: 'warning',
          title: __('Nothing to apply', 'digispot-ai'),
          message: skipped
            ? __('AI suggestions matched current values — no pages were updated.', 'digispot-ai')
            : __('No suggestions were applied.', 'digispot-ai'),
        });
      } else if (failed === 0) {
        onNotify?.({
          variant: 'success',
          title: __('AI fixes applied', 'digispot-ai'),
          message: liveSummary
            ? sprintf(_nx('Updated %1$s page · %2$s.', 'Updated %1$s pages · %2$s.', succeeded, '%1$s: number of pages, %2$s: summary of what changed', 'digispot-ai'), succeeded, liveSummary)
            : sprintf(_nx('Updated %s page with AI suggestions.', 'Updated %s pages with AI suggestions.', succeeded, '%s: number of pages', 'digispot-ai'), succeeded),
        });
      } else {
        onNotify?.({
          variant: 'warning',
          title: __('Partial success', 'digispot-ai'),
          message: sprintf(_x('Updated %1$s page(s)%2$s; %3$s failed.', '%1$s: succeeded, %2$s: live summary, %3$s: failed', 'digispot-ai'), succeeded, liveSummary ? ` · ${liveSummary}` : '', failed),
        });
      }
      onComplete();
      // Show the live check per page; the modal's Done button closes it.
      if (succeeded > 0) {
        return outcomes;
      }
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
          <p className="mt-4 text-gray-600 text-sm">{__('Loading affected pages…', 'digispot-ai')}</p>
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
              <h3 className="font-semibold text-gray-900">{__('AI Fix unavailable', 'digispot-ai')}</h3>
              <p className="text-sm text-gray-600 mt-1">{error || __('This issue type cannot be fixed with AI yet.', 'digispot-ai')}</p>
              <button
                type="button"
                onClick={onClose}
                className="mt-4 px-4 py-2 text-sm font-medium rounded-lg border border-gray-300 hover:bg-gray-50"
              >
                {__('Close', 'digispot-ai')}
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
          <p className="text-sm text-gray-700">{__('No affected pages found for this issue.', 'digispot-ai')}</p>
          <button
            type="button"
            onClick={onClose}
            className="mt-4 px-4 py-2 text-sm font-medium rounded-lg border border-gray-300 hover:bg-gray-50"
          >
            {__('Close', 'digispot-ai')}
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
            <p className="mt-3 text-sm text-gray-700">{__('Applying AI fixes…', 'digispot-ai')}</p>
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
          title={sprintf(_x('AI Fix: %s', '%s: checker name', 'digispot-ai'), issue.checker_name)}
          description={sprintf(_x('Generate and preview fixes for up to %s affected page(s).', '%s: pages count', 'digispot-ai'), pages.length)}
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
