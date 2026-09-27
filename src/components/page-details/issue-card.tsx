import React, { useState, useEffect } from 'react';
import { AlertCircle, ChevronDown, ChevronUp, CheckCircle, Wand2 } from 'lucide-react';
import { generateContent } from '../../api/generateContent';

interface IssueCardProps {
  pageId: number;
  issueType: string;
  title: string;
  description: string;
  currentValue: string;
  suggestion: string;
}

function getIssueFixedStatus(pageId: number, issueType: string): boolean {
  const stored = localStorage.getItem('digispot_fixed_issues');
  if (!stored) return false;
  const fixedIssues = JSON.parse(stored);
  return !!fixedIssues[`${pageId}_${issueType}`];
}

const IssueCard: React.FC<IssueCardProps> = ({
  pageId,
  issueType,
  title,
  description,
  currentValue,
  suggestion,
}) => {
  const [expanded, setExpanded] = useState(false);
  const [success] = useState(false);
  const [error] = useState<string | null>(null);
  const [isFixed, setIsFixed] = useState(getIssueFixedStatus(pageId, issueType));
  const [isGenerating, setIsGenerating] = useState(false);
  const [generatedSuggestion, setGeneratedSuggestion] = useState<string>('');
  const [hasGenerated, setHasGenerated] = useState(false);

  useEffect(() => {
    setIsFixed(getIssueFixedStatus(pageId, issueType));
  }, [pageId, issueType]);

  useEffect(() => {
    function handleStorageChange(e: StorageEvent) {
      if (e.key === 'digispot_fixed_issues') {
        setIsFixed(getIssueFixedStatus(pageId, issueType));
      }
    }
    window.addEventListener('storage', handleStorageChange);
    return () => window.removeEventListener('storage', handleStorageChange);
  }, [pageId, issueType]);

  useEffect(() => {
    function onVisibilityChange() {
      if (document.visibilityState === 'visible') {
        setIsFixed(getIssueFixedStatus(pageId, issueType));
      }
    }
    document.addEventListener('visibilitychange', onVisibilityChange);
    return () => document.removeEventListener('visibilitychange', onVisibilityChange);
  }, [pageId, issueType]);

  const handleGenerateContent = async () => {
    setIsGenerating(true);
    try {
      const result = await generateContent({
        pageId,
        issueType,
        title,
        description,
        currentValue,
      });
      setGeneratedSuggestion(result.suggestedValue);
      setHasGenerated(true);
    } catch (err) {
      console.error('Failed to generate content:', err);
    } finally {
      setIsGenerating(false);
    }
  };

  const displaySuggestion = hasGenerated ? generatedSuggestion : suggestion;

  return (
    <div className="bg-white shadow rounded-lg overflow-hidden mb-4 border border-gray-200">
      <div
        className="px-4 py-5 sm:px-6 flex justify-between items-center cursor-pointer"
        onClick={() => setExpanded(!expanded)}
      >
        <div className="flex items-center">
          <AlertCircle size={20} className="text-orange-500 mr-2" />
          <h3 className="text-lg font-medium text-gray-900">{title}</h3>
        </div>

        <div className="flex items-center space-x-3">
          {isFixed ? (
            <div className="inline-flex items-center bg-green-50 text-green-700 text-xs font-semibold px-2.5 py-1 rounded-full border border-green-200">
              <CheckCircle size={14} className="mr-1" />
              Fixed
            </div>
          ) : (
            <div className="inline-flex items-center bg-red-50 text-red-700 text-xs font-semibold px-2.5 py-1 rounded-full border border-red-200">
              <AlertCircle size={14} className="mr-1" />
              Not Fixed
            </div>
          )}
          <button className="text-gray-400 hover:text-gray-500">
            {expanded ? <ChevronUp size={20} /> : <ChevronDown size={20} />}
          </button>
        </div>
      </div>

      {expanded && (
        <div className="border-t border-gray-200 px-4 py-5 sm:px-6 transition-all duration-300 ease-in-out">
          <p className="text-sm text-gray-500 mb-4">{description}</p>

          <div className="mb-4">
            <h4 className="text-sm font-medium text-gray-700 mb-1">Current Value:</h4>
            <div className="bg-gray-50 p-3 rounded text-sm text-gray-800 border border-gray-200">
              {currentValue || <span className="italic text-gray-400">No value set</span>}
            </div>
          </div>

          <div className="mb-6">
            <h4 className="text-sm font-medium text-gray-700 mb-1">Suggested Value:</h4>
            {!hasGenerated && !suggestion ? (
              <div className="bg-gray-50 p-4 rounded text-sm text-gray-600 border border-gray-200 text-center">
                <p className="italic">No suggested value generated yet.</p>
                <p className="text-xs mt-1">Click "Generate Content" to create an optimized suggestion using AI.</p>
              </div>
            ) : (
              <div className="bg-blue-50 p-3 rounded text-sm text-blue-800 border border-blue-100">
                {isGenerating ? (
                  <div className="flex items-center justify-center">
                    <div className="animate-spin rounded-full h-4 w-4 border-b-2 border-blue-600 mr-2"></div>
                    <span>Generating optimized content...</span>
                  </div>
                ) : (
                  displaySuggestion
                )}
              </div>
            )}
          </div>

          {success ? (
            <div className="bg-green-50 p-3 rounded text-sm text-green-800 border border-green-100 mb-4 flex items-center">
              <CheckCircle size={16} className="mr-2" />
              Successfully applied the fix!
            </div>
          ) : error ? (
            <div className="bg-red-50 p-3 rounded text-sm text-red-800 border border-red-100 mb-4">
              {error}
            </div>
          ) : null}

          <div className="flex justify-end space-x-3">
            {(!hasGenerated && !suggestion) && (
              <button
                className="px-4 py-2 rounded-lg bg-blue-600 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50 disabled:cursor-not-allowed flex items-center"
                onClick={handleGenerateContent}
                disabled={isGenerating}
              >
                <Wand2 size={16} className="mr-2" />
                {isGenerating ? 'Generating...' : 'Generate Content'}
              </button>
            )}
            
            {(hasGenerated || suggestion) && (
              <button
                className="px-4 py-2 rounded-lg bg-blue-600 text-white hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150"
                onClick={() => {
                  const suggested_fix = {
                    pageId,
                    issueType,
                    currentValue,
                    suggestion: displaySuggestion,
                  };
                  sessionStorage.setItem('digispot_suggestion', JSON.stringify(suggested_fix));
                  window.open(`/wp-admin/post.php?post=${pageId}&action=edit`, '_blank');
                }}
              >
                Apply Fix
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  );
};

export default IssueCard;