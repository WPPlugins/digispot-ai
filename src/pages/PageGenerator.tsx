import React, { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
  Sparkles,
  Loader2,
  CheckCircle2,
  ExternalLink,
  Eye,
  ChevronDown,
  Copy,
  Check,
  Globe,
  Tag,
  FileCode,
} from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent, CardTitle } from '../components/ui/card';
import { Button } from '../components/ui/button';
import { Textarea } from '../components/ui/textarea';
import AppNotice from '../components/ui/app-notice';
import { AppSelect } from '../components/ui/app-select';
import {
  generatePage,
  GenerationError,
  type PageType,
  type GeneratePageResult,
  type BusinessInfo,
} from '../api/pageGeneratorApi';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

const PAGE_TYPES: { value: PageType; label: string }[] = [
  { value: 'homepage', label: __('Homepage', 'digispot-ai') },
  { value: 'service_page', label: __('Service page', 'digispot-ai') },
  { value: 'about_page', label: __('About page', 'digispot-ai') },
  { value: 'contact_page', label: __('Contact page', 'digispot-ai') },
];

const fieldClass =
  'flex h-9 w-full rounded-md border border-gray-300 bg-white px-3 text-sm text-gray-900 placeholder:text-gray-400 focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500 disabled:cursor-not-allowed disabled:opacity-50';

const PageGenerator: React.FC = () => {
  const navigate = useNavigate();

  const [description, setDescription] = useState('');
  const [pageType, setPageType] = useState<PageType>('homepage');
  const [showAdvanced, setShowAdvanced] = useState(false);
  const [business, setBusiness] = useState<BusinessInfo>({ name: '', location: '', industry: '' });
  const [contextMode, setContextMode] = useState<'site' | 'fresh'>('site');

  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [errorCode, setErrorCode] = useState<string | undefined>(undefined);
  const [result, setResult] = useState<GeneratePageResult | null>(null);
  const [copiedCanonical, setCopiedCanonical] = useState(false);

  // The failure code is language-independent; the text check covers older servers.
  const isMissingKey = !!error && (errorCode === 'not_configured' || (!errorCode && /not configured|api key/i.test(error)));

  if (!window.digispotAiData?.elementor) {
    return (
      <div className="space-y-4">
        <PageHeader title={__('Page Generator', 'digispot-ai')} />
        <AppNotice variant="info" message={__('The Page Generator builds Elementor pages. Install and activate Elementor to use it.', 'digispot-ai')} />
      </div>
    );
  }

  const handleGenerate = async () => {
    if (!description.trim()) {
      setError(__('Please describe the page you want to generate.', 'digispot-ai'));
      return;
    }
    setSubmitting(true);
    setError(null);
    setResult(null);
    try {
      const business_info =
        business.name || business.location || business.industry ? business : undefined;
      const res = await generatePage({
        description: description.trim(),
        page_type: pageType,
        business_info,
        context_mode: contextMode,
      });
      setResult(res);
    } catch (e) {
      setErrorCode(e instanceof GenerationError ? e.code : undefined);
      setError(e instanceof Error ? e.message : __('Generation failed. Please try again.', 'digispot-ai'));
    } finally {
      setSubmitting(false);
    }
  };

  const reset = () => {
    setResult(null);
    setError(null);
    setDescription('');
    setBusiness({ name: '', location: '', industry: '' });
    setPageType('homepage');
    setContextMode('site');
  };

  return (
    <div className="space-y-4 w-full">
      <PageHeader
        title={__('Page Generator', 'digispot-ai')}
        description={__('Describe a page and Digispot AI builds it in Elementor with SEO meta ready.', 'digispot-ai')}
        icon={<Sparkles size={16} />}
        actions={
          <span className="inline-flex items-center rounded-md border border-brand-200 bg-brand-50 px-2 py-0.5 text-2xs font-semibold uppercase tracking-wider text-brand-700">
            {__('Beta', 'digispot-ai')}
          </span>
        }
      />

      {result ? (
        <div className="space-y-4">
          <Card>
            <CardContent className="pt-4 space-y-4">
              <div className="flex items-start gap-3">
                <CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0 text-emerald-500" />
                <div className="min-w-0 flex-1 space-y-1">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <CardTitle>{__('Page generated successfully', 'digispot-ai')}</CardTitle>
                    <span className="inline-flex items-center rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-2xs font-semibold text-emerald-700">
                      {sprintf(_x('SEO score %s/100', '%s: seo score', 'digispot-ai'), result.seo_score ?? '—')}
                    </span>
                  </div>
                  <p className="text-xs text-gray-500">
                    {sprintf(_nx('%1$s section · %2$s words · %3$s', '%1$s sections · %2$s words · %3$s', result.sections_generated, '%1$s: sections generated, %2$s: estimated words, %3$s: time taken', 'digispot-ai'), result.sections_generated, result.estimated_words, result.time_taken)}
                  </p>
                </div>
              </div>

              <div className="flex flex-wrap gap-2">
                <Button size="sm" asChild>
                  <a href={result.edit_url} target="_blank" rel="noopener noreferrer">
                    <ExternalLink className="h-4 w-4" />
                    {__('Open in Elementor', 'digispot-ai')}
                  </a>
                </Button>
                <Button variant="outline" size="sm" asChild>
                  <a href={result.preview_url} target="_blank" rel="noopener noreferrer">
                    <Eye className="h-4 w-4" />
                    {__('Preview', 'digispot-ai')}
                  </a>
                </Button>
                <Button variant="ghost" size="sm" onClick={reset}>
                  {__('Generate another', 'digispot-ai')}
                </Button>
              </div>

              {result.warnings && result.warnings.length > 0 && (
                <AppNotice
                  variant="warning"
                  title={sprintf(_nx('%s section skipped', '%s sections skipped', result.warnings.length, '%s: warnings count', 'digispot-ai'), result.warnings.length)}
                  message={result.warnings.map((w) => `${w.widget}: ${w.message}`).join(' · ')}
                />
              )}
            </CardContent>
          </Card>

          {result.seo && (
            <Card>
              <CardContent className="pt-4 space-y-4">
                <div className="flex items-center justify-between gap-2 border-b border-gray-100 pb-3">
                  <h3 className="flex items-center gap-2 text-sm font-semibold text-gray-900">
                    <Globe className="h-4 w-4 text-brand-500" />
                    {__('SEO & SERP preview', 'digispot-ai')}
                  </h3>
                  <span className="text-2xs text-gray-400">{__('Pre-configured', 'digispot-ai')}</span>
                </div>

                <div className="rounded-md border border-gray-200 bg-gray-50/60 p-3">
                  <div className="flex items-center gap-1.5 truncate text-2xs text-gray-500">
                    <Globe className="h-3.5 w-3.5 shrink-0 text-gray-400" />
                    <span className="truncate">{result.seo.canonical_url}</span>
                  </div>
                  <h4 className="mt-1 truncate text-sm font-medium text-brand-700">
                    {result.seo.meta_title || __('Generated SEO title', 'digispot-ai')}
                  </h4>
                  <p className="mt-1 line-clamp-2 text-xs text-gray-600">
                    {result.seo.meta_description || __('Generated SEO description.', 'digispot-ai')}
                  </p>
                </div>

                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-3">
                  <div className="rounded-md border border-gray-100 bg-white p-3">
                    <span className="block text-2xs font-medium uppercase tracking-wider text-gray-400">
                      {__('Canonical URL', 'digispot-ai')}
                    </span>
                    <div className="mt-1 flex items-center justify-between gap-1 text-xs text-gray-800">
                      <span className="truncate font-mono" title={result.seo.canonical_url}>
                        {result.seo.canonical_url}
                      </span>
                      <button
                        type="button"
                        onClick={() => {
                          if (result.seo?.canonical_url) {
                            navigator.clipboard.writeText(result.seo.canonical_url);
                            setCopiedCanonical(true);
                            setTimeout(() => setCopiedCanonical(false), 2000);
                          }
                        }}
                        className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-700"
                        title={__('Copy canonical URL', 'digispot-ai')}
                      >
                        {copiedCanonical ? (
                          <Check className="h-3.5 w-3.5 text-emerald-600" />
                        ) : (
                          <Copy className="h-3.5 w-3.5" />
                        )}
                      </button>
                    </div>
                  </div>

                  <div className="rounded-md border border-gray-100 bg-white p-3">
                    <span className="block text-2xs font-medium uppercase tracking-wider text-gray-400">
                      {__('Focus keyword', 'digispot-ai')}
                    </span>
                    <div className="mt-1 flex items-center gap-1.5 text-xs font-semibold text-gray-900">
                      <Tag className="h-3.5 w-3.5 text-brand-500" />
                      <span className="truncate">{result.seo.focus_keyword || __('Auto-extracted', 'digispot-ai')}</span>
                    </div>
                  </div>

                  <div className="rounded-md border border-gray-100 bg-white p-3">
                    <span className="block text-2xs font-medium uppercase tracking-wider text-gray-400">
                      {__('Schema & robots', 'digispot-ai')}
                    </span>
                    <div className="mt-1 flex items-center gap-2 text-xs">
                      <span className="inline-flex items-center gap-1 rounded bg-brand-50 px-2 py-0.5 font-semibold text-brand-700">
                        <FileCode className="h-3 w-3" />
                        {result.seo.schema_type}
                      </span>
                      <span className="font-mono text-2xs text-gray-500">{result.seo.robots}</span>
                    </div>
                  </div>
                </div>
              </CardContent>
            </Card>
          )}
        </div>
      ) : (
        <Card>
          <CardContent className="pt-4 space-y-4">
            {error && (
              <AppNotice
                variant="error"
                title={isMissingKey ? __('AI provider required', 'digispot-ai') : __('Could not generate', 'digispot-ai')}
                message={error}
                action={
                  isMissingKey
                    ? { label: __('Go to AI Provider', 'digispot-ai'), onClick: () => navigate('/settings/ai-provider') }
                    : undefined
                }
                onDismiss={() => setError(null)}
              />
            )}

            <Textarea
              label={__('What page do you want?', 'digispot-ai')}
              placeholder={__('e.g. A premium taxi homepage with a hero, booking form, fleet showcase, services, reviews, and a Book Now CTA.', 'digispot-ai')}
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              disabled={submitting}
              rows={5}
            />

            <div>
              <label htmlFor="page-generator-type" className="mb-1 block text-xs font-medium text-gray-700">{__('Page type', 'digispot-ai')}</label>
              <AppSelect
                id="page-generator-type"
                value={pageType}
                onChange={(v) => setPageType(v as PageType)}
                disabled={submitting}
                options={PAGE_TYPES.map((t) => ({ value: t.value, label: t.label }))}
              />
            </div>

            <div>
              <label className="mb-1.5 block text-xs font-medium text-gray-700">{__('Context mode', 'digispot-ai')}</label>
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {(
                  [
                    {
                      id: 'site' as const,
                      title: __('Use site memory & profile', 'digispot-ai'),
                      desc: __('Inherits brand, local SEO, and links to existing pages.', 'digispot-ai'),
                    },
                    {
                      id: 'fresh' as const,
                      title: __('Fresh / standalone', 'digispot-ai'),
                      desc: __('Ignores site profile — derives copy only from your prompt.', 'digispot-ai'),
                    },
                  ] as const
                ).map((opt) => (
                  <button
                    key={opt.id}
                    type="button"
                    disabled={submitting}
                    onClick={() => setContextMode(opt.id)}
                    className={`rounded-md border p-3 text-left transition-colors disabled:opacity-50 ${
                      contextMode === opt.id
                        ? 'border-brand-500 bg-brand-50/60 ring-1 ring-brand-500/20'
                        : 'border-gray-200 bg-white hover:border-gray-300'
                    }`}
                  >
                    <div className="flex items-center gap-2">
                      <span
                        className={`h-2 w-2 rounded-full ${
                          contextMode === opt.id ? 'bg-brand-500' : 'bg-gray-300'
                        }`}
                      />
                      <span className="text-sm font-semibold text-gray-900">{opt.title}</span>
                    </div>
                    <p className="mt-1 pl-4 text-xs text-gray-500">{opt.desc}</p>
                  </button>
                ))}
              </div>
            </div>

            <div>
              <button
                type="button"
                onClick={() => setShowAdvanced((v) => !v)}
                className="flex items-center gap-1 text-xs font-medium text-gray-600 hover:text-gray-900"
              >
                <ChevronDown
                  className={`h-3.5 w-3.5 transition-transform ${showAdvanced ? 'rotate-180' : ''}`}
                />
                {__('Business details (optional)', 'digispot-ai')}
              </button>
              {showAdvanced && (
                <div className="mt-3 grid gap-3 sm:grid-cols-3">
                  {(
                    [
                      ['name', __('Business name', 'digispot-ai')],
                      ['location', 'Location'],
                      ['industry', 'Industry'],
                    ] as const
                  ).map(([key, label]) => (
                    <div key={key}>
                      <label className="mb-1 block text-xs font-medium text-gray-700">{label}</label>
                      <input
                        type="text"
                        value={business[key] || ''}
                        onChange={(e) => setBusiness((b) => ({ ...b, [key]: e.target.value }))}
                        disabled={submitting}
                        className={fieldClass}
                      />
                    </div>
                  ))}
                </div>
              )}
            </div>

            <div className="flex items-center gap-3 border-t border-gray-100 pt-4">
              <Button size="sm" onClick={handleGenerate} disabled={submitting || !description.trim()}>
                {submitting ? (
                  <>
                    <Loader2 className="h-4 w-4 animate-spin" />
                    {__('Generating…', 'digispot-ai')}
                  </>
                ) : (
                  <>
                    <Sparkles className="h-4 w-4" />
                    {__('Generate page', 'digispot-ai')}
                  </>
                )}
              </Button>
              {submitting && (
                <span className="text-xs text-gray-500">{__('This can take about 30 seconds.', 'digispot-ai')}</span>
              )}
            </div>
          </CardContent>
        </Card>
      )}
    </div>
  );
};

export default PageGenerator;
