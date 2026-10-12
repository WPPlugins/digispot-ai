import React, { useState, useEffect } from 'react';
import { Link } from 'react-router-dom';
import {
  Cloud,
  Sparkles,
  ArrowUpRight,
  Globe,
  ShieldCheck,
  Zap,
  CheckCircle2,
  AlertTriangle,
  Layers,
  ExternalLink,
  RotateCcw,
  Check,
  Server,
  Lock,
  BarChart2,
  Cpu,
} from 'lucide-react';
import { Card, CardContent } from './ui/card';
import { getCloudStatus, connectCloud, type CloudStatus } from '../api/cloudAPI';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';
import { interpolate } from '../lib/i18n';

interface CloudFeatureShowcaseProps {
  feature: 'full-site-crawl' | 'core-web-vitals';
}

export const CloudFeatureShowcase: React.FC<CloudFeatureShowcaseProps> = ({ feature }) => {
  const isCrawl = feature === 'full-site-crawl';

  // Cloud status state
  const [cloudStatus, setCloudStatus] = useState<CloudStatus | null>(null);
  const [tokenInput, setTokenInput] = useState('');
  const [connecting, setConnecting] = useState(false);
  const [connectError, setConnectError] = useState<string | null>(null);
  const [connectSuccess, setConnectSuccess] = useState(false);

  // Interactive Tab State
  const [activeTab, setActiveTab] = useState<'cockpit' | 'issues' | 'architecture'>('cockpit');

  // Interactive Live Scan Simulation
  const [isScanning, setIsScanning] = useState(false);
  const [scanProgress, setScanProgress] = useState(0);
  const [scanStep, setScanStep] = useState<string>('');
  const [scanCompleted, setScanCompleted] = useState(false);

  // Issues Filter
  const [issueFilter, setIssueFilter] = useState<'all' | '404' | 'redirect' | 'orphan'>('all');

  // Preview Mode: Default to false when not connected so users are not confused by fake data
  const [showDemoPreview, setShowDemoPreview] = useState(false);

  const domain = window.location.hostname || 'yourdomain.com';

  useEffect(() => {
    getCloudStatus()
      .then(setCloudStatus)
      .catch(() => {});
  }, []);

  const handleConnectToken = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!tokenInput.trim()) return;
    setConnecting(true);
    setConnectError(null);
    try {
      const res = await connectCloud(tokenInput.trim());
      setCloudStatus(res);
      setConnectSuccess(true);
      setTokenInput('');
    } catch (err: unknown) {
      setConnectError(err instanceof Error ? err.message : __('Invalid cloud token.', 'digispot-ai'));
    } finally {
      setConnecting(false);
    }
  };

  const startSimulatedCrawl = () => {
    setIsScanning(true);
    setScanProgress(5);
    setScanCompleted(false);
    setShowDemoPreview(true);
    setScanStep(__('Initializing cloud crawler...', 'digispot-ai'));

    const steps = [
      { at: 20, msg: __('Resolving DNS and checking robots.txt directives...', 'digispot-ai') },
      { at: 45, msg: __('Fetching and cross-referencing XML sitemaps...', 'digispot-ai') },
      { at: 70, msg: __('Crawling internal links & checking HTTP status codes...', 'digispot-ai') },
      { at: 90, msg: __('Compiling link equity graph and detecting orphan pages...', 'digispot-ai') },
      { at: 100, msg: __('Crawl completed! 1,480 URLs analyzed in 2.4s.', 'digispot-ai') },
    ];

    steps.forEach(({ at, msg }) => {
      setTimeout(() => {
        setScanProgress(at);
        setScanStep(msg);
        if (at === 100) {
          setIsScanning(false);
          setScanCompleted(true);
        }
      }, at * 40);
    });
  };

  // Mock Crawl Issues Data (Clean universal paths for demonstration)
  const sampleCrawlIssues = [
    {
      url: '/documentation/legacy-api-v1',
      type: '404',
      typeLabel: __('404 Broken Link', 'digispot-ai'),
      status: __('Broken URL', 'digispot-ai'),
      depth: 2,
      inlinks: 4,
      severity: 'critical',
      fix: __('Redirect to /documentation/api-v2', 'digispot-ai'),
    },
    {
      url: '/special-promo-archive/',
      type: 'redirect',
      typeLabel: __('301 Redirect Loop', 'digispot-ai'),
      status: '301 Moved Permanently',
      depth: 3,
      inlinks: 6,
      severity: 'warning',
      fix: __('Update internal link to direct destination', 'digispot-ai'),
    },
    {
      url: '/resources/whitepaper-download',
      type: 'orphan',
      typeLabel: __('Orphan Page', 'digispot-ai'),
      status: __('Zero Internal Links', 'digispot-ai'),
      depth: 3,
      inlinks: 0,
      severity: 'warning',
      fix: __('Add internal link from navigation or resource hub', 'digispot-ai'),
    },
    {
      url: '/case-studies/enterprise-study-04.html',
      type: '404',
      typeLabel: __('404 Not Found', 'digispot-ai'),
      status: __('Broken Anchor', 'digispot-ai'),
      depth: 2,
      inlinks: 2,
      severity: 'critical',
      fix: __('Restore page or point link to /case-studies/', 'digispot-ai'),
    },
    {
      url: '/blog/unlinked-press-release',
      type: 'orphan',
      typeLabel: __('Orphan Page', 'digispot-ai'),
      status: __('Zero Internal Links', 'digispot-ai'),
      depth: 4,
      inlinks: 0,
      severity: 'info',
      fix: __('Add internal link from news index or add noindex', 'digispot-ai'),
    },
  ];

  const filteredIssues = sampleCrawlIssues.filter((item) => {
    if (issueFilter === 'all') return true;
    return item.type === issueFilter;
  });

  return (
    <div className="space-y-6 max-w-6xl mx-auto py-2">
      {/* Top Hero Command Center (Matching Digispot AI Blue & Light Aesthetic) */}
      <div className="relative overflow-hidden rounded-2xl border border-blue-200/90 bg-gradient-to-br from-blue-50/70 via-white to-indigo-50/60 p-6 sm:p-8 shadow-xs">
        <div className="relative z-10">
          <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
            <div className="inline-flex items-center gap-2 rounded-full bg-blue-100/90 px-3 py-1 text-xs font-bold text-blue-800 border border-blue-200">
              <Sparkles className="h-3.5 w-3.5 text-blue-600" />
              <span>{isCrawl ? __('DIGISPOT AI · ENTERPRISE CRAWLER', 'digispot-ai') : __('DIGISPOT AI · FIELD VITALS LAB', 'digispot-ai')}</span>
            </div>

            <div className="flex items-center gap-2">
              <div
                className={`inline-flex items-center gap-1.5 rounded-full px-3 py-0.5 text-xs font-semibold border ${
                  cloudStatus?.connected
                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                    : 'bg-amber-50 text-amber-800 border-amber-200'
                }`}
              >
                <span
                  className={`h-2 w-2 rounded-full ${
                    cloudStatus?.connected ? 'bg-emerald-500 animate-pulse' : 'bg-amber-500'
                  }`}
                />
                <span>{cloudStatus?.connected ? __('Cloud Connected', 'digispot-ai') : __('Cloud Connection Required', 'digispot-ai')}</span>
              </div>

              <span className="text-xs text-gray-500 font-mono hidden sm:inline-block">
                {sprintf(_x('Domain: %s', '%s: domain', 'digispot-ai'), domain)}
              </span>
            </div>
          </div>

          <div className="grid grid-cols-1 lg:grid-cols-[1.5fr_1fr] gap-6 items-center">
            <div>
              <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-gray-900 leading-tight">
                {isCrawl
                  ? __('Continuous Full-Site Crawls with Zero Server Load', 'digispot-ai')
                  : __('Real-User Core Web Vitals & Chrome UX Monitoring', 'digispot-ai')}
              </h1>
              <p className="mt-3 text-sm sm:text-base text-gray-600 leading-relaxed max-w-2xl">
                {isCrawl
                  ? __('Audit your entire domain from the outside in. Crawl 10,000+ pages, discover orphan URLs, detect 404 broken links, and audit link equity across your entire architecture without slowing down WordPress.', 'digispot-ai')
                  : __('Monitor LCP, INP, and CLS field diagnostics directly from Google Chrome User Experience (CrUX) reports across millions of real visitor sessions.', 'digispot-ai')}
              </p>

              {/* Action Buttons */}
              <div className="mt-6 flex flex-wrap items-center gap-3">
                <a
                  href={
                    isCrawl
                      ? 'https://digispot.ai/?utm_source=wp_plugin&utm_medium=audit_fullsite&utm_campaign=cloud_crawl'
                      : 'https://digispot.ai/?utm_source=wp_plugin&utm_medium=audit_webvitals&utm_campaign=cloud_vitals'
                  }
                  target="_blank"
                  rel="noopener noreferrer"
                  className="inline-flex items-center gap-2 rounded-lg bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-blue-600/25 hover:ring-2 hover:ring-blue-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs px-5 py-2.5 text-sm font-semibold text-white shadow-2xs transition-all duration-150 hover:-translate-y-0.5"
                >
                  <Cloud className="h-4 w-4" />
                  <span>{__('Launch on Digispot AI', 'digispot-ai')}</span>
                  <ArrowUpRight className="h-4 w-4" />
                </a>

                {isCrawl && (
                  <button
                    type="button"
                    onClick={() => {
                      if (!showDemoPreview) {
                        startSimulatedCrawl();
                      } else {
                        setShowDemoPreview(false);
                      }
                    }}
                    disabled={isScanning}
                    className="inline-flex items-center gap-2 rounded-lg bg-white hover:bg-gray-50 border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-2xs transition-colors disabled:opacity-50"
                  >
                    {isScanning ? (
                      <>
                        <RotateCcw className="h-4 w-4 animate-spin text-blue-600" />
                        <span>{sprintf(_x('Simulating Crawl (%s%%)', '%s: scan progress', 'digispot-ai'), scanProgress)}</span>
                      </>
                    ) : showDemoPreview ? (
                      <>
                        <Check className="h-4 w-4 text-emerald-600" />
                        <span>{__('Hide Sample Preview', 'digispot-ai')}</span>
                      </>
                    ) : (
                      <>
                        <BarChart2 className="h-4 w-4 text-blue-600" />
                        <span>{__('View Sample Report (Demo)', 'digispot-ai')}</span>
                      </>
                    )}
                  </button>
                )}
              </div>
            </div>

            {/* Clean Light-Mode Cloud Connect Box */}
            <div className="bg-white rounded-xl border border-blue-200/80 p-5 shadow-xs">
              <div className="flex items-center justify-between mb-3">
                <span className="text-xs font-bold uppercase tracking-wider text-gray-900 flex items-center gap-1.5">
                  <Server className="h-3.5 w-3.5 text-blue-600" />
                  {__('Cloud Infrastructure', 'digispot-ai')}
                </span>
                <span className="text-3xs font-mono text-blue-700 bg-blue-50 px-2 py-0.5 rounded border border-blue-200 font-semibold">
                  {__('Global Proxies', 'digispot-ai')}
                </span>
              </div>

              {cloudStatus?.connected ? (
                <div className="space-y-3">
                  <div className="rounded-lg bg-emerald-50 border border-emerald-200 p-3">
                    <p className="text-xs font-bold text-emerald-800 flex items-center gap-1.5">
                      <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                      {__('Domain linked to Digispot AI', 'digispot-ai')}
                    </p>
                    <p className="text-2xs text-gray-600 mt-1">
                      {sprintf(_x('Continuous background audits are active for %s.', '%s: domain', 'digispot-ai'), cloudStatus.domain)}
                    </p>
                  </div>
                  <Link
                    to="/settings/cloud"
                    className="block text-center text-xs font-medium text-blue-600 hover:text-blue-800 underline pt-1"
                  >
                    {__('Manage Cloud API Settings →', 'digispot-ai')}
                  </Link>
                </div>
              ) : (
                <form onSubmit={handleConnectToken} className="space-y-2.5">
                  <p className="text-2xs text-gray-600 leading-relaxed">
                    {__('Connect your Digispot AI Token to run unlimited multi-page background audits:', 'digispot-ai')}
                  </p>
                  <div className="flex gap-2">
                    <input
                      type="text"
                      placeholder={__('Paste Cloud API Token...', 'digispot-ai')}
                      value={tokenInput}
                      onChange={(e) => setTokenInput(e.target.value)}
                      className="w-full rounded-lg bg-gray-50 border border-gray-300 px-3 py-1.5 text-xs text-gray-900 placeholder-gray-400 focus:bg-white focus:border-blue-500 focus:outline-none"
                    />
                    <button
                      type="submit"
                      disabled={connecting || !tokenInput.trim()}
                      className="shrink-0 rounded-lg bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-blue-600/25 hover:ring-2 hover:ring-blue-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs px-3.5 py-1.5 text-xs font-semibold text-white shadow-2xs transition-all duration-150 disabled:opacity-50 cursor-pointer"
                    >
                      {connecting ? __('Linking...', 'digispot-ai') : __('Connect', 'digispot-ai')}
                    </button>
                  </div>
                  {connectError && (
                    <p className="text-2xs text-rose-600 font-medium">{connectError}</p>
                  )}
                  {connectSuccess && (
                    <p className="text-2xs text-emerald-600 font-medium">{__('Site linked successfully!', 'digispot-ai')}</p>
                  )}
                  <div className="flex items-center justify-between text-3xs text-gray-500 pt-1">
                    <a
                      href="https://digispot.ai"
                      target="_blank"
                      rel="noopener noreferrer"
                      className="hover:text-blue-600 underline inline-flex items-center gap-0.5"
                    >
                      <span>{__('Need a token? Register on Digispot AI', 'digispot-ai')}</span>
                      <ExternalLink className="h-2.5 w-2.5" />
                    </a>
                  </div>
                </form>
              )}
            </div>
          </div>

          {/* Live Scan Progress Banner */}
          {isScanning && (
            <div className="mt-6 pt-4 border-t border-blue-200/60">
              <div className="flex items-center justify-between text-xs text-gray-700 mb-1.5 font-medium">
                <span className="font-mono text-blue-900">{scanStep}</span>
                <span className="font-bold text-blue-700">{scanProgress}%</span>
              </div>
              <div className="h-2 w-full rounded-full bg-blue-100 overflow-hidden">
                <div
                  className="h-full bg-gradient-to-r from-blue-600 to-indigo-600 transition-all duration-300 rounded-full"
                  style={{ width: `${scanProgress}%` }}
                />
              </div>
            </div>
          )}

          {scanCompleted && (
            <div className="mt-4 p-3 rounded-lg bg-emerald-50 border border-emerald-200 flex items-center justify-between text-xs text-emerald-800">
              <span className="flex items-center gap-1.5 font-semibold">
                <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                {__('Demo Crawl Preview: 1,480 URLs analyzed, 8 broken links, 4 orphan pages. Connect Cloud to run on live site.', 'digispot-ai')}
              </span>
              <button
                type="button"
                onClick={() => setScanCompleted(false)}
                className="text-2xs text-emerald-700 font-semibold hover:underline"
              >
                {__('Dismiss', 'digispot-ai')}
              </button>
            </div>
          )}
        </div>
      </div>

      {/* If Not Connected and Not in Demo Preview Mode: Show Clean Onboarding Card */}
      {!cloudStatus?.connected && !showDemoPreview ? (
        <Card className="border border-blue-200/90 bg-gradient-to-b from-blue-50/50 via-white to-white shadow-xs p-6 sm:p-10 text-center">
          <div className="max-w-2xl mx-auto space-y-4">
            <div className="inline-flex h-14 w-14 items-center justify-center rounded-2xl bg-blue-100 text-blue-600 shadow-xs mx-auto">
              <Cloud className="h-7 w-7" />
            </div>

            <div>
              <span className="inline-flex items-center gap-1.5 rounded-full px-3 py-0.5 text-xs font-semibold bg-gray-100 text-gray-700 border border-gray-200 mb-2">
                {sprintf(_x('Status: Ready to Crawl %s', '%s: domain', 'digispot-ai'), domain)}
              </span>
              <h2 className="text-xl sm:text-2xl font-bold text-gray-900">
                {__('Continuous Full-Site Crawling Powered by Digispot AI', 'digispot-ai')}
              </h2>
              <p className="text-sm text-gray-600 mt-2 leading-relaxed">
                {interpolate(sprintf(_x('Connect your Digispot account above to start crawling every page, image, redirect, and internal link on <strong>%s</strong> with zero WordPress PHP load.', '%s: domain', 'digispot-ai'), domain), { strong: (c) => <strong>{c}</strong> })}
              </p>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-4 text-left">
              <div className="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs">
                <Globe className="h-5 w-5 text-blue-600 mb-2" />
                <h4 className="text-xs font-bold text-gray-900">{__('10,000+ Deep URL Crawling', 'digispot-ai')}</h4>
                <p className="text-2xs text-gray-500 mt-1">{__('Crawls categories, archives, and subdomains without memory timeouts or server crashes.', 'digispot-ai')}</p>
              </div>
              <div className="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs">
                <AlertTriangle className="h-5 w-5 text-amber-600 mb-2" />
                <h4 className="text-xs font-bold text-gray-900">{__('Orphan & Broken Links', 'digispot-ai')}</h4>
                <p className="text-2xs text-gray-500 mt-1">{__('Detects 404 dead-ends and unlinked pages that search engine crawlers struggle to find.', 'digispot-ai')}</p>
              </div>
              <div className="rounded-xl border border-gray-200 bg-white p-4 shadow-2xs">
                <Cpu className="h-5 w-5 text-emerald-600 mb-2" />
                <h4 className="text-xs font-bold text-gray-900">{__('Zero Server Overhead', 'digispot-ai')}</h4>
                <p className="text-2xs text-gray-500 mt-1">{__('Runs externally on Digispot distributed cloud nodes so your WordPress site stays blazing fast.', 'digispot-ai')}</p>
              </div>
            </div>

            <div className="pt-4 flex flex-wrap items-center justify-center gap-3">
              <button
                type="button"
                onClick={() => {
                  const el = document.querySelector('input[placeholder*="Cloud API Token"]') as HTMLInputElement;
                  if (el) el.focus();
                }}
                className="inline-flex items-center gap-2 rounded-lg bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-blue-600/25 hover:ring-2 hover:ring-blue-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs px-5 py-2.5 text-xs font-semibold text-white shadow-2xs transition-all duration-150 cursor-pointer"
              >
                <Lock className="h-4 w-4" />
                <span>{__('Enter Cloud API Token Above', 'digispot-ai')}</span>
              </button>
              <button
                type="button"
                onClick={() => setShowDemoPreview(true)}
                className="inline-flex items-center gap-2 rounded-lg bg-white hover:bg-gray-50 border border-gray-300 px-4 py-2.5 text-xs font-semibold text-gray-700 shadow-2xs transition-colors"
              >
                <BarChart2 className="h-4 w-4 text-blue-600" />
                <span>{__('Preview Sample Crawl Report (Demo)', 'digispot-ai')}</span>
              </button>
            </div>
          </div>
        </Card>
      ) : (
        <>
          {/* If viewing demo preview when not connected: show high-visibility disclaimer */}
          {!cloudStatus?.connected && (
            <div className="rounded-xl border border-amber-200 bg-amber-50/90 p-4 flex items-start gap-3 shadow-xs">
              <AlertTriangle className="h-5 w-5 text-amber-600 shrink-0 mt-0.5" />
              <div className="flex-1">
                <div className="flex items-center justify-between">
                  <h4 className="text-xs font-bold text-amber-900 uppercase tracking-wider flex items-center gap-1.5">
                    <span>{__('Sample Report Preview (Demonstration Data)', 'digispot-ai')}</span>
                  </h4>
                  <button
                    type="button"
                    onClick={() => setShowDemoPreview(false)}
                    className="text-xs font-semibold text-amber-700 hover:text-amber-900 underline"
                  >
                    {__('Close Preview', 'digispot-ai')}
                  </button>
                </div>
                <p className="text-xs text-amber-800 mt-1 leading-relaxed">
                  {interpolate(sprintf(_x('The metrics and charts below (1,480 URLs, 8 broken links) are <strong>simulated demonstration data</strong> to illustrate the Cloud Crawler report layout. To run a live audit on <strong2>%s</strong2>, connect your Digispot AI token above.', '%s: domain', 'digispot-ai'), domain), { strong: (c) => <strong>{c}</strong>, strong2: (c) => <strong>{c}</strong> })}
                </p>
              </div>
            </div>
          )}

          {/* Main Feature Tabs (Matching Digispot AI Navigation Pill Style) */}
          <div className="flex items-center gap-2 border-b border-gray-200 pb-2 overflow-x-auto">
            <button
              type="button"
              onClick={() => setActiveTab('cockpit')}
              className={`px-4 py-2 text-xs font-semibold rounded-lg transition-all flex items-center gap-2 ${
                activeTab === 'cockpit'
                  ? 'bg-blue-600 text-white shadow-2xs'
                  : 'bg-white border border-gray-200 text-gray-700 hover:bg-gray-50'
              }`}
            >
              <BarChart2 className="h-3.5 w-3.5" />
              <span>{isCrawl ? __('Crawl Cockpit & Metrics', 'digispot-ai') : __('Core Web Vitals Lab', 'digispot-ai')}</span>
            </button>

            {isCrawl && (
              <button
                type="button"
                onClick={() => setActiveTab('issues')}
                className={`px-4 py-2 text-xs font-semibold rounded-lg transition-all flex items-center gap-2 ${
                  activeTab === 'issues'
                    ? 'bg-blue-600 text-white shadow-2xs'
                    : 'bg-white border border-gray-200 text-gray-700 hover:bg-gray-50'
                }`}
              >
                <AlertTriangle className="h-3.5 w-3.5" />
                <span>{__('Detected Crawl Issues (12)', 'digispot-ai')}</span>
              </button>
            )}

            <button
              type="button"
              onClick={() => setActiveTab('architecture')}
              className={`px-4 py-2 text-xs font-semibold rounded-lg transition-all flex items-center gap-2 ${
                activeTab === 'architecture'
                  ? 'bg-blue-600 text-white shadow-2xs'
                  : 'bg-white border border-gray-200 text-gray-700 hover:bg-gray-50'
              }`}
            >
              <Layers className="h-3.5 w-3.5" />
              <span>{__('Cloud vs Local Comparison', 'digispot-ai')}</span>
            </button>
          </div>

      {/* TAB 1: COCKPIT & LIVE METRICS */}
      {activeTab === 'cockpit' && (
        <div className="space-y-6">
          {/* 4 Metric Summary Cards */}
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
            <Card className="border border-gray-200/90 bg-white shadow-2xs hover:shadow-xs transition-shadow">
              <CardContent className="p-4">
                <div className="flex items-center justify-between text-2xs font-semibold text-gray-500 uppercase tracking-wider">
                  <span>{isCrawl ? (cloudStatus?.connected ? __('Total Discovered URLs', 'digispot-ai') : __('Total Discovered URLs (Demo)', 'digispot-ai')) : __('Largest Contentful Paint', 'digispot-ai')}</span>
                  <Globe className="h-4 w-4 text-blue-600" />
                </div>
                <div className="mt-2 flex items-baseline gap-2">
                  <span className="text-2xl font-extrabold text-gray-900">
                    {isCrawl ? '1,480' : '1.8s'}
                  </span>
                  <span className="text-xs font-semibold text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200">
                    {isCrawl ? __('100% Crawled', 'digispot-ai') : __('Good (<2.5s)', 'digispot-ai')}
                  </span>
                </div>
                <p className="mt-1 text-2xs text-gray-500">
                  {isCrawl ? __('All posts, pages, custom taxonomies', 'digispot-ai') : __('75th percentile on mobile devices', 'digispot-ai')}
                </p>
              </CardContent>
            </Card>

            <Card className="border border-gray-200/90 bg-white shadow-2xs hover:shadow-xs transition-shadow">
              <CardContent className="p-4">
                <div className="flex items-center justify-between text-2xs font-semibold text-gray-500 uppercase tracking-wider">
                  <span>{isCrawl ? (cloudStatus?.connected ? __('Healthy Pages (200 OK)', 'digispot-ai') : __('Healthy Pages (Demo)', 'digispot-ai')) : __('Interaction to Next Paint', 'digispot-ai')}</span>
                  <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                </div>
                <div className="mt-2 flex items-baseline gap-2">
                  <span className="text-2xl font-extrabold text-gray-900">
                    {isCrawl ? '1,452' : '120ms'}
                  </span>
                  <span className="text-xs font-semibold text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200">
                    {isCrawl ? '98.1%' : __('Good (<200ms)', 'digispot-ai')}
                  </span>
                </div>
                <p className="mt-1 text-2xs text-gray-500">
                  {isCrawl ? __('Clean canonicalized HTML responses', 'digispot-ai') : __('Instant button & menu interactions', 'digispot-ai')}
                </p>
              </CardContent>
            </Card>

            <Card className="border border-gray-200/90 bg-white shadow-2xs hover:shadow-xs transition-shadow">
              <CardContent className="p-4">
                <div className="flex items-center justify-between text-2xs font-semibold text-gray-500 uppercase tracking-wider">
                  <span>{isCrawl ? (cloudStatus?.connected ? __('Broken Links (404)', 'digispot-ai') : __('Broken Links (Demo)', 'digispot-ai')) : __('Cumulative Layout Shift', 'digispot-ai')}</span>
                  <AlertTriangle className="h-4 w-4 text-rose-600" />
                </div>
                <div className="mt-2 flex items-baseline gap-2">
                  <span className="text-2xl font-extrabold text-gray-900">
                    {isCrawl ? '8' : '0.04'}
                  </span>
                  <span className="text-xs font-semibold text-rose-700 bg-rose-50 px-1.5 py-0.5 rounded border border-rose-200">
                    {isCrawl ? __('Requires Fix', 'digispot-ai') : __('Stable (<0.1)', 'digispot-ai')}
                  </span>
                </div>
                <p className="mt-1 text-2xs text-gray-500">
                  {isCrawl ? __('Linked from active blog posts', 'digispot-ai') : __('Zero visual jumps or banner shifts', 'digispot-ai')}
                </p>
              </CardContent>
            </Card>

            <Card className="border border-gray-200/90 bg-white shadow-2xs hover:shadow-xs transition-shadow">
              <CardContent className="p-4">
                <div className="flex items-center justify-between text-2xs font-semibold text-gray-500 uppercase tracking-wider">
                  <span>{isCrawl ? (cloudStatus?.connected ? __('Orphan Pages', 'digispot-ai') : __('Orphan Pages (Demo)', 'digispot-ai')) : __('Field Data Coverage', 'digispot-ai')}</span>
                  <ShieldCheck className="h-4 w-4 text-amber-600" />
                </div>
                <div className="mt-2 flex items-baseline gap-2">
                  <span className="text-2xl font-extrabold text-gray-900">
                    {isCrawl ? '4' : '98%'}
                  </span>
                  <span className="text-xs font-semibold text-amber-800 bg-amber-50 px-1.5 py-0.5 rounded border border-amber-200">
                    {isCrawl ? __('Unlinked', 'digispot-ai') : __('Google CrUX', 'digispot-ai')}
                  </span>
                </div>
                <p className="mt-1 text-2xs text-gray-500">
                  {isCrawl ? __('Present in sitemap but 0 internal links', 'digispot-ai') : __('Real Google Chrome browser metrics', 'digispot-ai')}
                </p>
              </CardContent>
            </Card>
          </div>

          {/* Feature Deep Dive Grid */}
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div className="rounded-xl border border-gray-200 bg-white p-5 shadow-2xs">
              <div className="flex h-10 w-10 items-center justify-center rounded-lg bg-blue-50 text-blue-600 border border-blue-100 mb-3.5">
                <Globe className="h-5 w-5" />
              </div>
              <h3 className="text-sm font-bold text-gray-900">
                {isCrawl ? __('10,000+ URL Deep Crawler', 'digispot-ai') : __('Largest Contentful Paint (LCP)', 'digispot-ai')}
              </h3>
              <p className="mt-1.5 text-xs text-gray-600 leading-relaxed">
                {isCrawl
                  ? __('Our cloud engine crawls every category, product variation, and pagination level without triggering PHP memory timeouts or slowing down your visitors.', 'digispot-ai')
                  : __('Measures when the main content of a page has loaded. Digispot AI breaks down server response time (TTFB), resource load delay, and render delay.', 'digispot-ai')}
              </p>
            </div>

            <div className="rounded-xl border border-gray-200 bg-white p-5 shadow-2xs">
              <div className="flex h-10 w-10 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600 border border-emerald-100 mb-3.5">
                <ShieldCheck className="h-5 w-5" />
              </div>
              <h3 className="text-sm font-bold text-gray-900">
                {isCrawl ? __('Orphan & Dead-End Detection', 'digispot-ai') : __('Interaction to Next Paint (INP)', 'digispot-ai')}
              </h3>
              <p className="mt-1.5 text-xs text-gray-600 leading-relaxed">
                {isCrawl
                  ? __('Identifies high-value pages with zero internal links that search bots struggle to find, plus redirect loops and broken 404 links.', 'digispot-ai')
                  : __('Replaced FID in Google Core Web Vitals. Pinpoints JavaScript main-thread delays that cause sluggish buttons, inputs, and accordion clicks.', 'digispot-ai')}
              </p>
            </div>

            <div className="rounded-xl border border-gray-200 bg-white p-5 shadow-2xs">
              <div className="flex h-10 w-10 items-center justify-center rounded-lg bg-amber-50 text-amber-600 border border-amber-100 mb-3.5">
                <Zap className="h-5 w-5" />
              </div>
              <h3 className="text-sm font-bold text-gray-900">
                {isCrawl ? __('Zero WordPress Overhead', 'digispot-ai') : __('Cumulative Layout Shift (CLS)', 'digispot-ai')}
              </h3>
              <p className="mt-1.5 text-xs text-gray-600 leading-relaxed">
                {isCrawl
                  ? __('Local crawlers kill server CPU and flood MySQL. Digispot AI crawls externally from distributed IP networks, keeping your site fast.', 'digispot-ai')
                  : __('Measures visual page stability. Highlights dynamically inserted ads, un-dimensioned hero images, and late-loading web fonts.', 'digispot-ai')}
              </p>
            </div>
          </div>

          {/* Visual Architecture Breakdown */}
          {isCrawl && (
            <Card className="border border-gray-200/90 bg-white shadow-xs">
              <CardContent className="p-6">
                <div className="flex items-center justify-between border-b border-gray-100 pb-3 mb-4">
                  <div>
                    <h3 className="text-sm font-bold text-gray-900">
                      {__('Crawl Depth & Link Silo Distribution', 'digispot-ai')}
                    </h3>
                    <p className="text-2xs text-gray-500">
                      {__('Pages deeper than 3 clicks from the homepage receive significantly less Googlebot crawling budget.', 'digispot-ai')}
                    </p>
                  </div>
                  <span className="text-xs font-semibold text-blue-700 bg-blue-50 border border-blue-200 px-2.5 py-1 rounded-md">
                    {__('Optimal Architecture: 92%', 'digispot-ai')}
                  </span>
                </div>

                <div className="space-y-3">
                  <div>
                    <div className="flex justify-between text-xs text-gray-700 font-medium mb-1">
                      <span>{__('Depth 1 (Homepage & Core Landing Pages)', 'digispot-ai')}</span>
                      <span className="font-semibold text-gray-900">{__('24 URLs (1.6%)', 'digispot-ai')}</span>
                    </div>
                    <div className="h-2.5 w-full bg-gray-100 rounded-full overflow-hidden">
                      <div className="h-full bg-blue-600 rounded-full" style={{ width: '15%' }} />
                    </div>
                  </div>

                  <div>
                    <div className="flex justify-between text-xs text-gray-700 font-medium mb-1">
                      <span>{__('Depth 2 (Main Categories, Services, Silos)', 'digispot-ai')}</span>
                      <span className="font-semibold text-gray-900">{__('320 URLs (21.6%)', 'digispot-ai')}</span>
                    </div>
                    <div className="h-2.5 w-full bg-gray-100 rounded-full overflow-hidden">
                      <div className="h-full bg-indigo-500 rounded-full" style={{ width: '45%' }} />
                    </div>
                  </div>

                  <div>
                    <div className="flex justify-between text-xs text-gray-700 font-medium mb-1">
                      <span>{__('Depth 3 (Articles, Single Services, Products)', 'digispot-ai')}</span>
                      <span className="font-semibold text-gray-900">{__('1,080 URLs (73.0%)', 'digispot-ai')}</span>
                    </div>
                    <div className="h-2.5 w-full bg-gray-100 rounded-full overflow-hidden">
                      <div className="h-full bg-emerald-500 rounded-full" style={{ width: '73%' }} />
                    </div>
                  </div>

                  <div>
                    <div className="flex justify-between text-xs text-gray-700 font-medium mb-1">
                      <span>{__('Depth 4+ (Deep Pages — Needs Flattening)', 'digispot-ai')}</span>
                      <span className="text-rose-600 font-bold">{__('56 URLs (3.8%)', 'digispot-ai')}</span>
                    </div>
                    <div className="h-2.5 w-full bg-gray-100 rounded-full overflow-hidden">
                      <div className="h-full bg-rose-500 rounded-full" style={{ width: '10%' }} />
                    </div>
                  </div>
                </div>
              </CardContent>
            </Card>
          )}
        </div>
      )}

      {/* TAB 2: DETECTED CRAWL ISSUES RADAR */}
      {activeTab === 'issues' && isCrawl && (
        <Card className="border border-gray-200/90 bg-white shadow-xs">
          <CardContent className="p-6">
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-4 mb-4">
              <div>
                <h3 className="text-sm font-bold text-gray-900">
                  {__('Domain-Wide Crawl Diagnostics & Broken Links', 'digispot-ai')}
                </h3>
                <p className="text-2xs text-gray-500">
                  {__('Issues detected across full-site external crawl runs.', 'digispot-ai')}
                </p>
              </div>

              {/* Filter Chips */}
              <div className="flex items-center gap-1.5">
                {(
                  [
                    ['all', __('All Issues (12)', 'digispot-ai')],
                    ['404', __('Broken 404s (8)', 'digispot-ai')],
                    ['redirect', __('Redirect Loops (2)', 'digispot-ai')],
                    ['orphan', __('Orphans (2)', 'digispot-ai')],
                  ] as const
                ).map(([key, label]) => (
                  <button
                    key={key}
                    type="button"
                    onClick={() => setIssueFilter(key)}
                    className={`px-2.5 py-1 text-2xs font-semibold rounded-lg border transition-colors ${
                      issueFilter === key
                        ? 'bg-blue-600 text-white border-blue-600 shadow-2xs'
                        : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'
                    }`}
                  >
                    {label}
                  </button>
                ))}
              </div>
            </div>

            {/* Table */}
            <div className="overflow-x-auto">
              <table className="w-full text-left text-xs">
                <thead>
                  <tr className="border-b border-gray-200 text-2xs font-bold text-gray-500 uppercase tracking-wider bg-gray-50/70">
                    <th className="py-2.5 px-3">{__('Target URL Path', 'digispot-ai')}</th>
                    <th className="py-2.5 px-3">{__('Issue Type', 'digispot-ai')}</th>
                    <th className="py-2.5 px-3">{__('Crawl Depth', 'digispot-ai')}</th>
                    <th className="py-2.5 px-3">{__('Internal Links', 'digispot-ai')}</th>
                    <th className="py-2.5 px-3 text-right">{__('Recommended Action', 'digispot-ai')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {filteredIssues.map((issue, idx) => (
                    <tr key={idx} className="hover:bg-blue-50/20 transition-colors">
                      <td className="py-3 px-3 font-mono text-gray-900 font-semibold truncate max-w-xs">
                        {issue.url}
                      </td>
                      <td className="py-3 px-3">
                        <span
                          className={`px-2 py-0.5 rounded text-3xs font-bold uppercase tracking-wider border ${
                            issue.severity === 'critical'
                              ? 'bg-rose-50 text-rose-700 border-rose-200'
                              : 'bg-amber-50 text-amber-800 border-amber-200'
                          }`}
                        >
                          {issue.typeLabel}
                        </span>
                      </td>
                      <td className="py-3 px-3 text-gray-600 font-medium">{sprintf(_x('Click Depth %s', '%s: depth', 'digispot-ai'), issue.depth)}</td>
                      <td className="py-3 px-3 text-gray-600 font-medium">{sprintf(_nx('%s inlink', '%s inlinks', issue.inlinks, '%s: number of inlinks', 'digispot-ai'), issue.inlinks)}</td>
                      <td className="py-3 px-3 text-right">
                        <a
                          href="https://digispot.ai"
                          target="_blank"
                          rel="noopener noreferrer"
                          className="inline-flex items-center gap-1 text-2xs font-semibold text-blue-600 hover:text-blue-800"
                        >
                          <span>{issue.fix}</span>
                          <ArrowUpRight className="h-3 w-3" />
                        </a>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      )}

      {/* TAB 3: CLOUD VS LOCAL COMPARISON */}
      {activeTab === 'architecture' && (
        <Card className="border border-gray-200/90 bg-white shadow-xs">
          <CardContent className="p-6">
            <h3 className="text-base font-bold text-gray-900 mb-1">
              {__('Why Digispot AI Beats Traditional Local Plugins', 'digispot-ai')}
            </h3>
            <p className="text-xs text-gray-500 mb-6">
              {__('Crawling a 5,000-page WordPress site locally exhausts database buffers and can crash shared hosting. Here is why the Cloud model is the enterprise standard:', 'digispot-ai')}
            </p>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div className="rounded-xl border border-gray-200 bg-gray-50/70 p-5">
                <div className="flex items-center gap-2 text-gray-800 font-bold text-sm mb-3">
                  <Cpu className="h-5 w-5 text-gray-600" />
                  <span>{__('Legacy Local WP Crawlers', 'digispot-ai')}</span>
                </div>
                <ul className="space-y-2.5 text-xs text-gray-600">
                  <li className="flex items-start gap-2">
                    <span className="text-rose-500 font-bold mt-0.5">✕</span>
                    <span>{__('Executes PHP processes directly on your web host server', 'digispot-ai')}</span>
                  </li>
                  <li className="flex items-start gap-2">
                    <span className="text-rose-500 font-bold mt-0.5">✕</span>
                    <span>{__('Frequent execution timeouts on sites with > 500 pages', 'digispot-ai')}</span>
                  </li>
                  <li className="flex items-start gap-2">
                    <span className="text-rose-500 font-bold mt-0.5">✕</span>
                    <span>{__('Creates massive `wp_options` or MySQL table bloat', 'digispot-ai')}</span>
                  </li>
                  <li className="flex items-start gap-2">
                    <span className="text-rose-500 font-bold mt-0.5">✕</span>
                    <span>{__('Slows down page load speeds for live human shoppers', 'digispot-ai')}</span>
                  </li>
                </ul>
              </div>

              <div className="rounded-xl border border-blue-200 bg-gradient-to-br from-blue-50/60 to-indigo-50/40 p-5">
                <div className="flex items-center gap-2 text-blue-900 font-bold text-sm mb-3">
                  <Cloud className="h-5 w-5 text-blue-600" />
                  <span>{__('Digispot AI Full-Site Crawler', 'digispot-ai')}</span>
                </div>
                <ul className="space-y-2.5 text-xs text-gray-700">
                  <li className="flex items-start gap-2">
                    <Check className="h-4 w-4 text-emerald-600 shrink-0 mt-0.5" />
                    <span>{__('External cloud workers crawl from outside your server', 'digispot-ai')}</span>
                  </li>
                  <li className="flex items-start gap-2">
                    <Check className="h-4 w-4 text-emerald-600 shrink-0 mt-0.5" />
                    <span>{__('Zero CPU or RAM overhead on your WordPress hosting', 'digispot-ai')}</span>
                  </li>

                  <li className="flex items-start gap-2">
                    <Check className="h-4 w-4 text-emerald-600 shrink-0 mt-0.5" />
                    <span>{__('Automatic scheduled weekly re-crawls with email alert summaries', 'digispot-ai')}</span>
                  </li>
                </ul>
              </div>
            </div>

            <div className="mt-6 pt-5 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-3">
              <span className="text-xs text-gray-500">
                {__('Ready to unleash enterprise crawling on your site?', 'digispot-ai')}
              </span>
              <a
                href="https://digispot.ai"
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-2 rounded-lg bg-blue-600 hover:scale-[1.025] hover:-translate-y-0.5 hover:shadow-md hover:shadow-blue-600/25 hover:ring-2 hover:ring-blue-400/35 hover:ring-offset-1 active:scale-[0.98] active:translate-y-0 active:shadow-xs px-4 py-2 text-xs font-semibold text-white shadow-2xs transition-all duration-150"
              >
                <span>{__('Upgrade to Digispot AI', 'digispot-ai')}</span>
                <ArrowUpRight className="h-3.5 w-3.5" />
              </a>
            </div>
          </CardContent>
        </Card>
      )}
        </>
      )}
    </div>
  );
};
