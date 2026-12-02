import React, { useState, useEffect, useRef } from 'react';
import { useNavigate } from 'react-router-dom';
import { X, Save, AlertCircle, Check, ExternalLink, Wand2, RefreshCw, Info } from 'lucide-react';
import { generateMetaTitle, generateMetaDescription, suggestFocusKeyword } from '../api/aiApi';
import { getPageMeta, updateContent } from '../api/pageContentApi';
import KeywordDemandChip from './keywords/KeywordDemandChip';
import { AppSelect } from './ui/app-select';
import { classifyAiError } from '../lib/aiErrors';
import { __, _n, sprintf } from '@wordpress/i18n';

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
  __('AI suggestions are optional. Add your AI provider or API key in Settings to use this button.', 'digispot-ai');

const getAiSuggestMessage = (rawMessage?: string, kind?: string): { type: 'setup' | 'error'; text: string } => {
  // Shared classifier: out-of-credits and rejected keys get their own honest copy
  // (the credits message mentions "provider", which used to read as "set up AI").
  const info = classifyAiError(rawMessage, kind);
  if (info.kind === 'setup') {
    return { type: 'setup', text: AI_SETUP_MESSAGE };
  }
  return { type: 'error', text: info.text };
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
  // AI drafts waiting for a decision. A draft never touches the form until
  // the user accepts it, and nothing is stored until Save Changes.
  const [suggestions, setSuggestions] = useState<Partial<Record<AiField, string>>>({});
  const [aiInfo, setAiInfo] = useState<string | null>(null);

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

  // Cmd+S / Ctrl+S to save. The listener calls the latest handleSave through a ref, so it
  // saves what is in the fields now, not what they held when the listener was attached.
  const saveRef = useRef<() => void>(() => {});
  useEffect(() => {
    const handleSaveShortcut = (e: KeyboardEvent) => {
      if ((e.metaKey || e.ctrlKey) && e.key === 's') {
        e.preventDefault();
        if (hasChanges && !saving) {
          saveRef.current();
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
      const data = await getPageMeta<any>('post', postId);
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
      setError(err instanceof Error ? err.message : __('Failed to load SEO data', 'digispot-ai'));
    } finally {
      setLoading(false);
    }
  };

  const handleClose = () => {
    if (hasChanges && !saving) {
      if (confirm(__('You have unsaved changes. Are you sure you want to close?', 'digispot-ai'))) {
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
      // Send only what the user changed. The form starts from fallbacks (post
      // title, automatic description, permalink, index,follow); saving those
      // would pin them as real settings, so templates, post-type noindex and
      // the canonical would stop following the page.
      const changed = Object.fromEntries(
        (Object.keys(metaData) as (keyof SEOMetaData)[])
          .filter((k) => metaData[k] !== initialData?.[k])
          .map((k) => [k, metaData[k]]),
      ) as Partial<SEOMetaData>;
      if (Object.keys(changed).length > 0) {
        await updateContent({ id: postId, type: 'post', changes: { meta: changed }, change_source: 'quick_edit' }, 'generic');
      }

      setSuccessMessage(__('SEO data saved successfully!', 'digispot-ai'));
      setTimeout(() => {
        onSave();
        onClose();
      }, 1000);
    } catch (err) {
      setError(err instanceof Error ? err.message : __('Failed to save SEO data', 'digispot-ai'));
    } finally {
      setSaving(false);
    }
  };
  useEffect(() => {
    saveRef.current = () => { void handleSave(); };
  });

  const handleAiSuggest = async (field: AiField) => {
    if (aiGenerating) return;
    setAiGenerating(field);
    setError(null);
    setAiSetupNotice(null);
    setAiInfo(null);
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
        if (result.skipped_llm || unchanged) {
          // Nothing new to review: say so and leave any earlier draft alone.
          setAiInfo(__('The AI kept the current value (it already looks fine). Clear the field and try again for a fresh draft.', 'digispot-ai'));
        } else {
          setSuggestions((prev) => ({ ...prev, [field]: value }));
        }
      } else {
        const message = getAiSuggestMessage(result?.error, result?.error_kind);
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

  const acceptSuggestion = (field: AiField) => {
    const value = suggestions[field];
    if (value === undefined) return;
    setMetaData((prev) => ({ ...prev, [field]: value }));
    setSuggestions(({ [field]: _accepted, ...rest }) => rest);
  };

  const rejectSuggestion = (field: AiField) => {
    setSuggestions(({ [field]: _rejected, ...rest }) => rest);
  };

  const pendingSuggestions = Object.keys(suggestions).length;

  /** The AI draft for a field, under it, with Accept / Reject / Try again. */
  const renderSuggestion = (field: AiField, max?: number) => {
    const value = suggestions[field];
    if (value === undefined) return null;
    const regenerating = aiGenerating === field;
    return (
      <div className="mt-2 rounded-md border border-brand-200 bg-brand-50/60 p-3" role="group" aria-label={__('AI suggestion', 'digispot-ai')}>
        <div className="mb-1 flex items-center justify-between gap-2">
          <span className="inline-flex items-center gap-1 text-xs font-semibold text-brand-800">
            <Wand2 size={12} aria-hidden="true" />
            {__('AI suggestion', 'digispot-ai')}
          </span>
          {max !== undefined && getCharCount(value, max)}
        </div>
        <p className={`whitespace-pre-wrap break-words text-sm text-gray-900 ${regenerating ? 'opacity-50' : ''}`}>{value}</p>
        <div className="mt-2.5 flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => acceptSuggestion(field)}
            disabled={regenerating || saving}
            className="inline-flex items-center gap-1 rounded-md bg-brand-500 px-2.5 py-1 text-xs font-medium text-white hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-50"
          >
            <Check size={12} aria-hidden="true" />
            {__('Accept', 'digispot-ai')}
          </button>
          <button
            type="button"
            onClick={() => rejectSuggestion(field)}
            disabled={regenerating || saving}
            className="inline-flex items-center gap-1 rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
          >
            <X size={12} aria-hidden="true" />
            {__('Reject', 'digispot-ai')}
          </button>
          <button
            type="button"
            onClick={() => handleAiSuggest(field)}
            disabled={aiGenerating !== null || saving}
            className="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-brand-700 hover:bg-brand-100 disabled:cursor-not-allowed disabled:opacity-50"
          >
            <RefreshCw size={12} className={regenerating ? 'animate-spin' : ''} aria-hidden="true" />
            {regenerating ? __('Generating...', 'digispot-ai') : __('Try again', 'digispot-ai')}
          </button>
          <span className="text-xs text-gray-500">{__('Accept puts it in the field; nothing is saved until Save Changes.', 'digispot-ai')}</span>
        </div>
      </div>
    );
  };

  const openAiSettings = () => {
    onClose();
    navigate('/settings/ai-provider');
  };

  const AiSuggestButton = ({ field, label = __('AI Suggest', 'digispot-ai') }: { field: AiField; label?: string }) => (
    <button
      type="button"
      onClick={() => handleAiSuggest(field)}
      disabled={aiGenerating !== null || saving}
      className="inline-flex items-center gap-1 rounded-md border border-brand-200 bg-brand-50 px-2 py-1 text-xs font-medium text-brand-700 transition-colors hover:bg-brand-100 hover:border-brand-300 disabled:opacity-50 disabled:cursor-not-allowed"
      title={__('Generate a suggestion with AI', 'digispot-ai')}
    >
      {aiGenerating === field ? (
        <>
          <div className="h-3 w-3 animate-spin rounded-full border-b-2 border-brand-500"></div>
          {__('Generating...', 'digispot-ai')}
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
          <p className="mt-4 text-gray-600">{__('Loading SEO data...', 'digispot-ai')}</p>
        </div>
      </div>
    );
  }

  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
      <div className="bg-white rounded-card border border-gray-200 shadow-card hover:shadow-md transition-all duration-200 max-w-4xl w-full max-h-[90vh] overflow-hidden flex flex-col">
        {/* Header */}
        <div className="px-6 py-4 border-b border-gray-200 flex items-center justify-between bg-gray-50">
          <div>
            <h2 className="text-base font-semibold text-gray-900">{__('Quick Edit SEO', 'digispot-ai')}</h2>
            <p className="text-sm text-gray-600 mt-1">{postTitle}</p>
            <a
              href={postUrl}
              target="_blank"
              rel="noopener noreferrer"
              className="text-xs text-brand-600 hover:text-brand-700 flex items-center gap-1 mt-1"
            >
              {__('View Page', 'digispot-ai')} <ExternalLink size={12} />
            </a>
          </div>
          <button
            onClick={handleClose}
            className="text-gray-400 hover:text-gray-600 transition-colors"
            aria-label={__('Close', 'digispot-ai')}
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
            {__('Basic SEO', 'digispot-ai')}
          </button>
          <button
            onClick={() => setActiveTab('og')}
            className={`px-4 py-3 text-sm font-medium border-b-2 transition-colors ${
              activeTab === 'og'
                ? 'border-brand-500 text-brand-600'
                : 'border-transparent text-gray-600 hover:text-gray-900'
            }`}
          >
            {__('Open Graph', 'digispot-ai')}
          </button>
          <button
            onClick={() => setActiveTab('twitter')}
            className={`px-4 py-3 text-sm font-medium border-b-2 transition-colors ${
              activeTab === 'twitter'
                ? 'border-brand-500 text-brand-600'
                : 'border-transparent text-gray-600 hover:text-gray-900'
            }`}
          >
            {__('Twitter Cards', 'digispot-ai')}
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
                  <p className="text-sm font-medium text-brand-900">{__('AI Suggest is ready when you are', 'digispot-ai')}</p>
                  <p className="mt-1 text-sm text-brand-800">{aiSetupNotice}</p>
                  <button
                    type="button"
                    onClick={openAiSettings}
                    className="mt-3 inline-flex items-center gap-1.5 rounded-md border border-brand-200 bg-white px-3 py-1.5 text-xs font-medium text-brand-700 hover:bg-brand-50"
                  >
                    {__('Open AI Provider settings', 'digispot-ai')}
                    <ExternalLink size={12} />
                  </button>
                </div>
                <button
                  type="button"
                  onClick={() => setAiSetupNotice(null)}
                  className="text-brand-400 hover:text-brand-700"
                  aria-label={__('Dismiss AI setup message', 'digispot-ai')}
                >
                  <X size={16} />
                </button>
              </div>
            </div>
          )}

          {aiInfo && (
            <div className="mb-4 bg-brand-50 border-l-4 border-brand-400 p-4 flex items-start">
              <Info className="h-5 w-5 text-brand-500 mr-3 flex-shrink-0" aria-hidden="true" />
              <p className="flex-1 text-sm text-brand-800">{aiInfo}</p>
              <button
                type="button"
                onClick={() => setAiInfo(null)}
                className="text-brand-400 hover:text-brand-700"
                aria-label={__('Dismiss', 'digispot-ai')}
              >
                <X size={16} />
              </button>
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
                    {__('Meta Title', 'digispot-ai')}
                    <span className="ml-2">{getCharCount(metaData.title, 60)}</span>
                  </label>
                  <AiSuggestButton field="title" />
                </div>
                <input
                  type="text"
                  value={metaData.title}
                  onChange={(e) => setMetaData({ ...metaData, title: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={__('Enter meta title (50-60 characters recommended)', 'digispot-ai')}
                />
                {renderSuggestion('title', 60)}
                <p className="text-xs text-gray-500 mt-1">
                  {__('Shown in search engine results. Include your focus keyword near the beginning.', 'digispot-ai')}
                </p>
              </div>

              {/* Meta Description */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">
                    {__('Meta Description', 'digispot-ai')}
                    <span className="ml-2">{getCharCount(metaData.description, 160)}</span>
                  </label>
                  <AiSuggestButton field="description" />
                </div>
                <textarea
                  value={metaData.description}
                  onChange={(e) => setMetaData({ ...metaData, description: e.target.value })}
                  rows={3}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={__('Enter meta description (120-160 characters recommended)', 'digispot-ai')}
                />
                {renderSuggestion('description', 160)}
                <p className="text-xs text-gray-500 mt-1">
                  {__('Appears below the title in search results. Make it compelling to increase click-through rates.', 'digispot-ai')}
                </p>
              </div>

              {/* Focus Keyword */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">{__('Focus Keyword', 'digispot-ai')}</label>
                  <AiSuggestButton field="focus_keyword" />
                </div>
                <input
                  type="text"
                  value={metaData.focus_keyword}
                  onChange={(e) => setMetaData({ ...metaData, focus_keyword: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={__('e.g., WordPress SEO plugin', 'digispot-ai')}
                />
                {renderSuggestion('focus_keyword')}
                <KeywordDemandChip
                  keyword={metaData.focus_keyword}
                  onApplyClosest={(kw) => setMetaData({ ...metaData, focus_keyword: kw })}
                  className="mt-1.5"
                />
                <p className="text-xs text-gray-500 mt-1">
                  {__('The main keyword you want this page to rank for.', 'digispot-ai')}
                </p>
              </div>

              {/* Canonical URL */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">{__('Canonical URL', 'digispot-ai')}</label>
                <input
                  type="url"
                  value={metaData.canonical}
                  onChange={(e) => setMetaData({ ...metaData, canonical: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={postUrl}
                />
                <p className="text-xs text-gray-500 mt-1">
                  {__('Specify the preferred URL for this content to avoid duplicate content issues.', 'digispot-ai')}
                </p>
              </div>

              {/* Meta Robots */}
              <div>
                <label htmlFor="digispot-quickedit-robots" className="block text-sm font-medium text-gray-700 mb-2">{__('Meta Robots', 'digispot-ai')}</label>
                <AppSelect
                  id="digispot-quickedit-robots"
                  value={metaData.meta_robots}
                  onChange={(v) => setMetaData({ ...metaData, meta_robots: v })}
                  options={[
                    { value: 'index,follow', label: __('Index, Follow (Default)', 'digispot-ai') },
                    { value: 'noindex,follow', label: __('No Index, Follow', 'digispot-ai') },
                    { value: 'index,nofollow', label: __('Index, No Follow', 'digispot-ai') },
                    { value: 'noindex,nofollow', label: __('No Index, No Follow', 'digispot-ai') },
                  ]}
                />
                <p className="text-xs text-gray-500 mt-1">
                  {__('Control how search engines index and follow links on this page.', 'digispot-ai')}
                </p>
              </div>
            </div>
          )}

          {/* Open Graph Tab */}
          {activeTab === 'og' && (
            <div className="space-y-6">
              <div className="bg-brand-50 border-l-4 border-brand-500 p-4 mb-6">
                <p className="text-sm text-brand-700">
                  {__('Open Graph tags control how your content appears when shared on Facebook, LinkedIn, and other platforms. Leave blank to use default meta title/description.', 'digispot-ai')}
                </p>
              </div>

              {/* OG Title */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">
                    {__('OG Title', 'digispot-ai')}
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
                {renderSuggestion('og_title', 60)}
                <p className="text-xs text-gray-500 mt-1">{__('Falls back to Meta Title if not set.', 'digispot-ai')}</p>
              </div>

              {/* OG Description */}
              <div>
                <div className="mb-2 flex items-center justify-between">
                  <label className="block text-sm font-medium text-gray-700">
                    {__('OG Description', 'digispot-ai')}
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
                {renderSuggestion('og_description', 200)}
                <p className="text-xs text-gray-500 mt-1">{__('Falls back to Meta Description if not set.', 'digispot-ai')}</p>
              </div>

              {/* OG Image */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">{__('OG Image URL', 'digispot-ai')}</label>
                <input
                  type="url"
                  value={metaData.og_image}
                  onChange={(e) => setMetaData({ ...metaData, og_image: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder="https://example.com/image.jpg"
                />
                <p className="text-xs text-gray-500 mt-1">
                  {__('Recommended: 1200x630 pixels. Falls back to featured image if not set.', 'digispot-ai')}
                </p>
                {metaData.og_image && (
                  <img src={metaData.og_image} alt={__('OG Preview', 'digispot-ai')} className="mt-3 max-w-sm rounded border" />
                )}
              </div>
            </div>
          )}

          {/* Twitter Cards Tab */}
          {activeTab === 'twitter' && (
            <div className="space-y-6">
              <div className="bg-brand-50 border-l-4 border-brand-500 p-4 mb-6">
                <p className="text-sm text-brand-700">
                  {__('Twitter Card tags control how your content appears when shared on Twitter/X. Leave blank to use OG tags or default meta data.', 'digispot-ai')}
                </p>
              </div>

              {/* Twitter Title */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">
                  {__('Twitter Title', 'digispot-ai')}
                  <span className="ml-2">{getCharCount(metaData.twitter_title, 70)}</span>
                </label>
                <input
                  type="text"
                  value={metaData.twitter_title}
                  onChange={(e) => setMetaData({ ...metaData, twitter_title: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={metaData.og_title || metaData.title || postTitle}
                />
                <p className="text-xs text-gray-500 mt-1">{__('Falls back to OG Title → Meta Title if not set.', 'digispot-ai')}</p>
              </div>

              {/* Twitter Description */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">
                  {__('Twitter Description', 'digispot-ai')}
                  <span className="ml-2">{getCharCount(metaData.twitter_description, 200)}</span>
                </label>
                <textarea
                  value={metaData.twitter_description}
                  onChange={(e) => setMetaData({ ...metaData, twitter_description: e.target.value })}
                  rows={3}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={metaData.og_description || metaData.description}
                />
                <p className="text-xs text-gray-500 mt-1">{__('Falls back to OG Description → Meta Description if not set.', 'digispot-ai')}</p>
              </div>

              {/* Twitter Image */}
              <div>
                <label className="block text-sm font-medium text-gray-700 mb-2">{__('Twitter Image URL', 'digispot-ai')}</label>
                <input
                  type="url"
                  value={metaData.twitter_image}
                  onChange={(e) => setMetaData({ ...metaData, twitter_image: e.target.value })}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-brand-500"
                  placeholder={metaData.og_image || "https://example.com/image.jpg"}
                />
                <p className="text-xs text-gray-500 mt-1">
                  {__('Recommended: 1200x675 pixels (16:9). Falls back to OG Image → Featured Image if not set.', 'digispot-ai')}
                </p>
                {metaData.twitter_image && (
                  <img src={metaData.twitter_image} alt={__('Twitter Preview', 'digispot-ai')} className="mt-3 max-w-sm rounded border" />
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
              {__('Cancel', 'digispot-ai')}
            </button>
            {hasChanges && !saving && (
              <span className="text-xs text-gray-500 flex items-center gap-1">
                <span className="w-2 h-2 bg-yellow-500 rounded-full"></span>
                {__('Unsaved changes', 'digispot-ai')}
              </span>
            )}
            {pendingSuggestions > 0 && !saving && (
              <span className="text-xs text-brand-700 flex items-center gap-1">
                <Wand2 size={12} aria-hidden="true" />
                {sprintf(_n('%d AI suggestion waiting for review', '%d AI suggestions waiting for review', pendingSuggestions, 'digispot-ai'), pendingSuggestions)}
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
                {__('Saving...', 'digispot-ai')}
              </>
            ) : (
              <>
                <Save size={16} />
                {__('Save Changes', 'digispot-ai')}
              </>
            )}
          </button>
        </div>
      </div>
    </div>
  );
};

export default QuickEditSEO;
