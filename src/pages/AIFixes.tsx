import { useNavigate, useSearchParams, Link } from 'react-router-dom';
import { Sparkles, Settings2, Target } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import SiteWideIssuesList from '../components/SiteWideIssuesList';

/**
 * Canonical fix workspace — site-wide issues, bulk AI fixes, and Quick Edit.
 * SEO Audit surfaces scores and a summary; this screen is where fixes happen.
 */
export default function AIFixes() {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const expandedIssue = searchParams.get('issue');

  return (
    <div className="space-y-4">
      <PageHeader
        title="AI Fixes"
        description="Review issues found by SEO Audit and apply AI fixes across one page or your whole site."
        icon={<Sparkles className="h-5 w-5" />}
        actions={
          <div className="flex items-center gap-2">
            <Link
              to="/seo-audit"
              className="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 shadow-2xs transition-colors"
            >
              <Target size={14} className="text-blue-600" />
              View Full Audit
            </Link>
            <button
              onClick={() => navigate('/settings/ai-provider')}
              className="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 shadow-2xs transition-colors"
            >
              <Settings2 size={14} className="text-gray-500" />
              AI Provider
            </button>
          </div>
        }
      />
      <SiteWideIssuesList initialExpandedChecker={expandedIssue} onlyAiFixable />
    </div>
  );
}
