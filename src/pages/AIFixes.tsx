import { useNavigate, useSearchParams } from 'react-router-dom';
import { Sparkles, Settings2 } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import SiteWideIssuesList from '../components/SiteWideIssuesList';
import { __ } from '@wordpress/i18n';

/**
 * SEO Audit → Issues: the fix workspace — site-wide issues, bulk AI fixes and Quick Edit.
 * The Pages tab shows scores per page; this tab is where fixes happen.
 */
export default function AIFixes() {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const expandedIssue = searchParams.get('issue');

  return (
    <div className="space-y-4">
      <PageHeader
        title={__('Issues', 'digispot-ai')}
        description={__('Review issues found by SEO Audit and apply AI fixes across one page or your whole site.', 'digispot-ai')}
        icon={<Sparkles className="h-5 w-5" />}
        actions={
          <div className="flex items-center gap-2">
            <button
              onClick={() => navigate('/settings/ai-provider')}
              className="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 shadow-2xs transition-colors"
            >
              <Settings2 size={14} className="text-gray-500" />
              {__('AI Provider', 'digispot-ai')}
            </button>
          </div>
        }
      />
      <SiteWideIssuesList initialExpandedChecker={expandedIssue} onlyAiFixable autoOpenImageAltFix={searchParams.get('fix') === 'image-alt'} />
    </div>
  );
}
