import React, { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { X, Save, AlertCircle, Check, ExternalLink, Wand2 } from 'lucide-react';
import { generateMetaTitle, generateMetaDescription, suggestFocusKeyword } from '../api/aiApi';
import { getAPIBase, getDefaultHeaders } from '../api/apiConfig';

interface QuickEditSEOProps {
  postId: number;
  postTitle: string;
  postUrl: string;
  onClose: () => void;
  onSave: () => void;
}

/** Fields the AI can draft a suggestion for. */
type AiField = 'title' | 'description' | 'focus_keyword' | 'og_title' | 'og_description';

interface SEOMetaData {
  title: string;
  description: string;
  canonical: string;
  meta_robots: string;
  focus_keyword: string;
  og_title: string;
  og_description: string;
  og_image: string;
  twitter_title: string;
  twitter_description: string;
  twitter_image: string;
}

const AI_SETUP_MESSAGE =
  'AI suggestions are optional. Add your AI provider or API key in Settings to use this button.';

const getAiSuggestMessage = (rawMessage?: string): { type: 'setup' | 'error'; text: string } => {
  const message = rawMessage || '';

  if (
    /api error:\s*not found/i.test(message) ||
    /\bnot found\b/i.test(message) ||
    /api key|provider|not configured|configure|no ai/i.test(message)
  ) {
    return {
      type: 'setup',
      text: AI_SETUP_MESSAGE,
    };
  }

  return {
    type: 'error',
    text: 'AI could not generate a suggestion right now. You can keep editing manually and try again later.',
  };
};

const QuickEditSEO: React.FC<QuickEditSEOProps> = ({ postId, postTitle, postUrl, onClose, onSave }) => {
  const navigate = useNavigate();
  const [activeTab, setActiveTab] = useState<'basic' | 'og' | 'twitter'>('basic');
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [aiSetupNotice, setAiSetupNotice] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [hasChanges, setHasChanges] = useState(false);
  const [initialData, setInitialData] = useState<SEOMetaData | null>(null);
  const [aiGenerating, setAiGenerating] = useState<AiField | null>(null);

  const [metaData, setMetaData] = useState<SEOMetaData>({
    title: '',
    description: '',
    canonical: '',
    meta_robots: 'index,follow',
    focus_keyword: '',
    og_title: '',
    og_description: '',
    og_image: '',
    twitter_title: '',
    twitter_description: '',
    twitter_image: '',
  });

  useEffect(() => {
    fetchMetaData();
  }, [postId]);

  // ESC key to close
  useEffect(() => {
    const handleEsc = (e: KeyboardEvent) => {
      if (e.key === 'Escape' && !saving) {
        handleClose();
      }
    };
    window.addEventListener('keydown', handleEsc);
    return () => window.removeEventListener('keydown', handleEsc);
  }, [saving, hasChanges]);

  // Cmd+S / Ctrl+S to save
  useEffect(() => {
    const handleSaveShortcut = (e: KeyboardEvent) => {
      if ((e.metaKey || e.ctrlKey) && e.key === 's') {
        e.preventDefault();
        if (hasChanges && !saving) {
          handleSave();
        }
      }
    };
    window.addEventListener('keydown', handleSaveShortcut);
    return () => window.removeEventListener('keydown', handleSaveShortcut);
  }, [hasChanges, saving]);

  // Track changes
  useEffect(() => {
    if (initialData && !loading) {
      const changed = JSON.stringify(metaData) !== JSON.stringify(initialData);
      setHasChanges(changed);
    }
  }, [metaData, initialData, loading]);

  const fetchMetaData = async () => {
    try {
      const response = await fetch(`${getAPIBase()}/meta/post/${postId}`, {
        headers: getDefaultHeaders(),
      });

      if (!response.ok) throw new Error('Failed to fetch meta data');

      const data = await response.json();
      const loadedData: SEOMetaData = {
        title: data.title || postTitle || '',
        description: data.description || data.fallback_description || '',
        canonical: data.canonical || data.fallback_canonical || postUrl,
        meta_robots: data.meta_robots || 'index,follow',
        focus_keyword: data.focus_keyword || '',
        og_title: data.og_title || data.title || postTitle || '',
        og_description: data.og_description || data.description || data.fallback_description || '',
        og_image: data.og_image || '',
        twitter_title: data.twitter_title || data.title || postTitle || '',
        twitter_description: data.twitter_description || data.description || data.fallback_description || '',
        twitter_image: data.twitter_image || '',
      };
      setMetaData(loadedData);
      setInitialData(loadedData); // Store initial state for change detection
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load SEO data');
    } finally {
      setLoading(false);
    }
  };

  const handleClose = () => {
    if (hasChanges && !saving) {
      if (confirm('You have unsaved changes. Are you sure you want to close?')) {
        onClose();
      }
    } else {
      onClose();
    }
  };

  const handleSave = async () => {
    setSaving(true);
    setError(null);
    setSuccessMessage(null);

    try {
      const response = await fetch(`${getAPIBase()}/update-content`, {
        method: 'POST',
        headers: getDefaultHeaders(),
        body: JSON.stringify({
          id: postId,
          type: 'post',
          changes: {
            meta: metaData,
          },
        }),
      });

      if (!response.ok) throw new Error('Failed to save SEO data');

      setSuccessMessage('SEO data saved successfully!');
      setTimeout(() => {
        onSave();
        onClose();
      }, 1000);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to save SEO data');
    } finally {
      setSaving(false);
    }
  };

  const handleAiSuggest = async (field: AiField) => {
    if (aiGenerating) return;
    setAiGenerating(field);
    setError(null);
    setAiSetupNotice(null);
    setSuccessMessage(null);

    try {
      const focusKeyword = metaData.focus_keyword || postTitle;
      const currentForField =
        field === 'title'
          ? metaData.title
          : field === 'description'
            ? metaData.description
            : field === 'focus_keyword'
              ? metaData.focus_keyword
              : field === 'og_title'
                ? metaData.og_title || metaData.title
                : metaData.og_description || metaData.description;

      // Explicit "AI Suggest" must always call the model (or show a real error).
      // Without this, filled fields infer preserve_if_good → skip_llm → UI looks dead.
      const generationMode = currentForField.trim() ? ('rewrite' as const) : ('create' as const);

      let result;
      switch (field) {
        case 'title':
          result = await generateMetaTitle({
            title: postTitle,
            focusKeyword,
            currentValue: metaData.title,
            description: metaData.description,
            postId,
            generationMode,
          });
          break;
        case 'description':
          result = await generateMetaDescription({
            title: postTitle,
            focusKeyword,
            currentValue: metaData.description,
            description: metaData.description,
            postId,
            generationMode,
          });
          break;
        case 'focus_keyword':
          result = await suggestFocusKeyword({
            title: postTitle,
            content: `${metaData.title} ${metaData.description}`.trim() || postTitle,
            currentValue: metaData.focus_keyword,
            postId,
            generationMode,
          });
          break;
        case 'og_title':
          result = await generateMetaTitle({
            title: postTitle,
            focusKeyword,
            currentValue: metaData.og_title || metaData.title,
            description: metaData.og_description || metaData.description,
            postId,
            generationMode,
          });
          break;
        case 'og_description':
          result = await generateMetaDescription({
            title: postTitle,
            focusKeyword,
            currentValue: metaData.og_description || metaData.description,
            description: metaData.description,
            postId,
            generationMode,
          });
          break;
      }

      if (result.success && typeof result.data === 'string' && result.data.trim()) {
        const value = result.data.trim().replace(/^["']|["']$/g, '');
        const unchanged = value === String(currentForField || '').trim();
        setMetaData((prev) => ({ ...prev, [field]: value }));
        if (result.skipped_llm || unchanged) {
          setSuccessMessage('Kept the current value (already looked fine). Click again after clearing the field to force a new draft.');
        } else {
          setSuccessMessage('AI suggestion applied — review and Save when ready.');
        }
      } else {
        const message = getAiSuggestMessage(result?.error);
        if (message.type === 'setup') {
          setAiSetupNotice(message.text);
        } else {
          setError(message.text);
        }
      }
    } catch (err) {
      const message = getAiSuggestMessage(err instanceof Error ? err.message : undefined);
      if (message.type === 'setup') {
        setAiSetupNotice(message.text);
      } else {
        setError(message.text);
      }
    } finally {
      setAiGenerating(null);
    }
  };

  const openAiSettings = () => {
    onClose();
    navigate('/settings/ai-provider');
  };

  const AiSuggestButton = ({ field, label = 'AI Suggest' }: { field: AiField; label?: string }) => (
    <button
      type="button"
      onClick={() => handleAiSuggest(field)}
      disabled={aiGenerating !== null || saving}
      className="inline-flex items-center gap-1 rounded-md border border-brand-200 bg-brand-50 px-2 py-1 text-xs font-medium text-brand-700 transition-colors hover:bg-brand-100 hover:border-brand-300 disabled:opacity-50 disabled:cursor-not-allowed"
      title="Generate a suggestion with AI"
    >
      {aiGenerating === field ? (
        <>
          <div className="h-3 w-3 animate-spin rounded-full border-b-2 border-brand-500"></div>
          Generating...
        </>
      ) : (
        <>
          <Wand2 size={12} />
          {label}
        </>
      )}
    </button>
  );

  const getCharCount = (text: string, max: number) => {
    const count = text.length;
    const color = count > max ? 'text-red-600' : count > max * 0.9 ? 'text-yellow-600' : 'text-green-600';
    return (
      <span className={`text-xs ${color}`}>
        {count}/{max}
      </span>
    );
  };

  if (loading) {
    return (
      <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
        <div className="bg-white rounded-lg p-8">
          <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-brand-500 mx-auto"></div>
          <p className="mt-4 text-gray-600">Loading SEO data...</p>
        </div>
      </div>
    );
  }

  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
      <div className="bg-white rounded-xl shadow-sm border border-gray-200 hover:shadow-md transition-all duration-200 max-w-4xl w-full max-h-[90vh] overflow-hidden flex flex-col">
        {/* Header */}
        <div className="px-6 py-4 border-b border-gray-200 flex items-center justify-between bg-gray-50">
          <div>
            <h2 className="text-xl font-bold text-gray-900">Quick Edit SEO</h2>
            <p className="text-sm text-gray-600 mt-1">{postTitle}</p>
            <a
              href={postUrl}
              target="_blank"
              rel="noopener noreferrer"
              className="text-xs text-brand-600 hover:text-brand-700 flex items-center gap-1 mt-1"
            >
              View Page <ExternalLink size={12} />
            </a>
          </div>
          <button
            onClick={handleClose}
            className="text-gray-400 hover:text-gray-600 transition-colors"
            aria-label="Close"
            disabled={saving}
          >
            <X size={24} />
          </button>
        </div>

        {/* Tabs */}
        <div className="flex border-b border-gray-200 px-6 bg-white">
          <button
            onClick={() => setActiveTab('basic')}
            className={`px-4 py-3 text-sm font-medium border-b-2 transition-colors ${
              activeTab === 'basic'
                ? 'border-brand-500 text-brand-600'
                : 'border-transparent text-gray-600 hover:text-gray-900'
            }`}
          >
            Basic SEO
          </button>
          <button
            onClick={() => setActiveTab('og')}
            className={`px-4 py-3 text-sm font-medium border-b-2 transition-colors ${
              activeTab === 'og'
                ? 'border-brand-500 text-brand-600'
                : 'border-transparent text-gray-600 hover:text-gray-900'
            }`}
          >
            Open Graph
          </button>
          <button
            onClick={() => setActiveTab('twitter')}
            className={`px-4 py-3 text-sm font-medium border-b-2 transition-colors ${
              activeTab === 'twitter'
                ? 'border-brand-500 text-brand-600'
                : 'border-transparent text-gray-600 hover:text-gray-900'
            }`}
          >
            Twitter Cards
          </button>
        </div>

        {/* Content */}
        <div className="flex-1 overflow-y-auto px-6 py-6">
          {/* Messages */}
          {error && (
            <div className="mb-4 bg-red-50 border-l-4 border-red-500 p-4 flex items-start">
              <AlertCircle className="h-5 w-5 text-red-400 mr-3 flex-shrink-0" />
              <p className="text-sm text-red-700">{error}</p>
            </div>
          )}

          {aiSetupNotice && (
            <div className="mb-4 rounded-lg border border-brand-200 bg-brand-50 p-4">
              <div className="flex items-start gap-3">
                <Wand2 className="h-5 w-5 text-brand-500 flex-shrink-0" />
                <div className="flex-1">
                  <p className="text-sm font-medium text-brand-900">AI Suggest is ready when you are</p>
                  <p className="mt-1 text-sm text-brand-800">{aiSetupNotice}</p>
                  <button
                    type="button"
                    onClick={openAiSettings}
                    className="mt-3 inline-flex items-center gap-1.5 rounded-md border border-brand-200 bg-white px-3 py-1.5 text-xs font-medium text-brand-700 hover:bg-brand-50"
                  >
                    Open AI Provider settings
                    <ExternalLink size={12} />
                  </button>
                </div>
                <button
                  type="button"
                  onClick={() => setAiSetupNotice(null)}
                  className="text-brand-400 hover:text-brand-700"
                  aria-label="Dismiss AI setup message"
                >
                  <X size={16} />
                </button>
              </div>
            </div>
          )}

          {successMessage && (
            <div className="mb-4 bg-green-50 border-l-4 border-green-500 p-4 flex items-start">
              <Check className="h-5 w-5 text-green-400 mr-3 flex-shrink-0" />
              <p className="text-sm text-green-700">{successMessage}</p>
            </div>
          )}

          {/* Basic SEO Tab */}
          {activeTab === 'basic' && (
            <div className="space-y-6">
              {/* Meta Title */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">
                    Meta Title
                    <span className="ml-2">{getCharCount(metaData.title, 60)}</span>
                  </label>
                  <AiSuggestButton field="title" />
                </div>
                <input
                  type="text"
                  value={metaData.title}
                  onChange={(e) => setMetaData({ ...metaData, title: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder="Enter meta title (50-60 characters recommended)"
                />
                <p className="text-xs text-gray-500 mt-1">
                  Shown in search engine results. Include your focus keyword near the beginning.
                </p>
              </div>

              {/* Meta Description */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">
                    Meta Description
                    <span className="ml-2">{getCharCount(metaData.description, 160)}</span>
                  </label>
                  <AiSuggestButton field="description" />
                </div>
                <textarea
                  value={metaData.description}
                  onChange={(e) => setMetaData({ ...metaData, description: e.target.value })}
                  rows={3}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder="Enter meta description (120-160 characters recommended)"
                />
                <p className="text-xs text-gray-500 mt-1">
                  Appears below the title in search results. Make it compelling to increase click-through rates.
                </p>
              </div>

              {/* Focus Keyword */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">Focus Keyword</label>
                  <AiSuggestButton field="focus_keyword" />
                </div>
                <input
                  type="text"
                  value={metaData.focus_keyword}
                  onChange={(e) => setMetaData({ ...metaData, focus_keyword: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder="e.g., WordPress SEO plugin"
                />
                <p className="text-xs text-gray-500 mt-1">
                  The main keyword you want this page to rank for.
                </p>
              </div>

              {/* Canonical URL */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">Canonical URL</label>
                <input
                  type="url"
                  value={metaData.canonical}
                  onChange={(e) => setMetaData({ ...metaData, canonical: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={postUrl}
                />
                <p className="text-xs text-gray-500 mt-1">
                  Specify the preferred URL for this content to avoid duplicate content issues.
                </p>
              </div>

              {/* Meta Robots */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">Meta Robots</label>
                <select
                  value={metaData.meta_robots}
                  onChange={(e) => setMetaData({ ...metaData, meta_robots: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                >
                  <option value="index,follow">Index, Follow (Default)</option>
                  <option value="noindex,follow">No Index, Follow</option>
                  <option value="index,nofollow">Index, No Follow</option>
                  <option value="noindex,nofollow">No Index, No Follow</option>
                </select>
                <p className="text-xs text-gray-500 mt-1">
                  Control how search engines index and follow links on this page.
                </p>
              </div>
            </div>
          )}

          {/* Open Graph Tab */}
          {activeTab === 'og' && (
            <div className="space-y-6">
              <div className="bg-brand-50 border-l-4 border-brand-500 p-4 mb-6">
                <p className="text-sm text-brand-700">
                  Open Graph tags control how your content appears when shared on Facebook, LinkedIn, and other
                  platforms. Leave blank to use default meta title/description.
                </p>
              </div>

              {/* OG Title */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">
                    OG Title
                    <span className="ml-2">{getCharCount(metaData.og_title, 60)}</span>
                  </label>
                  <AiSuggestButton field="og_title" />
                </div>
                <input
                  type="text"
                  value={metaData.og_title}
                  onChange={(e) => setMetaData({ ...metaData, og_title: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={metaData.title || postTitle}
                />
                <p className="text-xs text-gray-500 mt-1">Falls back to Meta Title if not set.</p>
              </div>

              {/* OG Description */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">
                    OG Description
                    <span className="ml-2">{getCharCount(metaData.og_description, 200)}</span>
                  </label>
                  <AiSuggestButton field="og_description" />
                </div>
                <textarea
                  value={metaData.og_description}
                  onChange={(e) => setMetaData({ ...metaData, og_description: e.target.value })}
                  rows={3}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={metaData.description}
                />
                <p className="text-xs text-gray-500 mt-1">Falls back to Meta Description if not set.</p>
              </div>

              {/* OG Image */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">OG Image URL</label>
                <input
                  type="url"
                  value={metaData.og_image}
                  onChange={(e) => setMetaData({ ...metaData, og_image: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder="https://example.com/image.jpg"
                />
                <p className="text-xs text-gray-500 mt-1">
                  Recommended: 1200x630 pixels. Falls back to featured image if not set.
                </p>
                {metaData.og_image && (
                  <img src={metaData.og_image} alt="OG Preview" className="mt-3 max-w-sm rounded border" />
                )}
              </div>
            </div>
          )}

          {/* Twitter Cards Tab */}
          {activeTab === 'twitter' && (
            <div className="space-y-6">
              <div className="bg-brand-50 border-l-4 border-brand-500 p-4 mb-6">
                <p className="text-sm text-brand-700">
                  Twitter Card tags control how your content appears when shared on Twitter/X. Leave blank to use OG
                  tags or default meta data.
                </p>
              </div>

              {/* Twitter Title */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">
                  Twitter Title
                  <span className="ml-2">{getCharCount(metaData.twitter_title, 70)}</span>
                </label>
                <input
                  type="text"
                  value={metaData.twitter_title}
                  onChange={(e) => setMetaData({ ...metaData, twitter_title: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={metaData.og_title || metaData.title || postTitle}
                />
                <p className="text-xs text-gray-500 mt-1">Falls back to OG Title → Meta Title if not set.</p>
              </div>

              {/* Twitter Description */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">
                  Twitter Description
                  <span className="ml-2">{getCharCount(metaData.twitter_description, 200)}</span>
                </label>
                <textarea
                  value={metaData.twitter_description}
                  onChange={(e) => setMetaData({ ...metaData, twitter_description: e.target.value })}
                  rows={3}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={metaData.og_description || metaData.description}
                />
                <p className="text-xs text-gray-500 mt-1">Falls back to OG Description → Meta Description if not set.</p>
              </div>

              {/* Twitter Image */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">Twitter Image URL</label>
                <input
                  type="url"
                  value={metaData.twitter_image}
                  onChange={(e) => setMetaData({ ...metaData, twitter_image: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={metaData.og_image || "https://example.com/image.jpg"}
                />
                <p className="text-xs text-gray-500 mt-1">
                  Recommended: 1200x675 pixels (16:9). Falls back to OG Image → Featured Image if not set.
                </p>
                {metaData.twitter_image && (
                  <img src={metaData.twitter_image} alt="Twitter Preview" className="mt-3 max-w-sm rounded border" />
                )}
              </div>
            </div>
          )}
        </div>

        {/* Footer */}
        <div className="px-6 py-4 border-t border-gray-200 flex items-center justify-between bg-gray-50">
          <div className="flex items-center gap-3">
            <button
              onClick={handleClose}
              className="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50 transition-colors"
              disabled={saving}
            >
              Cancel
            </button>
            {hasChanges && !saving && (
              <span className="text-xs text-gray-500 flex items-center gap-1">
                <span className="w-2 h-2 bg-yellow-500 rounded-full"></span>
                Unsaved changes
              </span>
            )}
          </div>
          <button
            onClick={handleSave}
            disabled={saving || !hasChanges}
            className="flex items-center gap-2 px-6 py-2 text-sm font-medium text-white bg-brand-500 rounded-md hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-brand-500/25 hover:ring-2 hover:ring-brand-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs transition-all duration-150 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            {saving ? (
              <>
                <div className="animate-spin rounded-full h-4 w-4 border-b-2 border-white"></div>
                Saving...
              </>
            ) : (
              <>
                <Save size={16} />
                Save Changes
              </>
            )}
          </button>
        </div>
      </div>
    </div>
  );
};

export default QuickEditSEO;
