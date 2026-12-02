import React, { useEffect, useRef, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { Menu, X } from 'lucide-react';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { NAV_SECTIONS, isSectionActive, visibleSections } from '../constants/navigation';
import { getMcpApprovalCount } from '../api/mcpApi';
import { useApp } from '../context/AppContext';
import GoogleConnectionPills from './GoogleConnectionPills';
import AccountPill from './AccountPill';
import { useGoogleConnectionStatus } from '../hooks/useGoogleConnectionStatus';
import { useWpAdminMenuOffset } from '../hooks/useWpAdminMenuOffset';
import { FIXED_HEADER_ATTR } from '../hooks/useFixedHeaderOffset';
import { LoadProgressBar, SlowLoadNote, useLoadActivity } from './LoadProgress';
import { NewFeatureDot, useNewFeatureDots } from './NewFeatureDot';

const Header: React.FC = () => {
  const location = useLocation();
  const { siteScore } = useApp();
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const closeButtonRef = useRef<HTMLButtonElement>(null);
  const drawerRef = useRef<HTMLDivElement>(null);
  const { status: servicesStatus, loading: servicesLoading, connectedCount } = useGoogleConnectionStatus();
  const menuLeft = useWpAdminMenuOffset();
  const { activity, showBar, showNote } = useLoadActivity();
  const isNew = useNewFeatureDots(location.pathname);
  const hasAiAgentNav = visibleSections().some((section) => section.id === 'ai-agent');
  const [pendingApprovals, setPendingApprovals] = useState<number | null>(null);

  useEffect(() => {
    if (!hasAiAgentNav) {
      setPendingApprovals(null);
      return;
    }
    let active = true;
    const refreshApprovals = () => {
      if (document.visibilityState === 'hidden') return;
      getMcpApprovalCount()
        .then((result) => { if (active) setPendingApprovals(Math.max(0, result.pending || 0)); })
        .catch(() => undefined);
    };
    refreshApprovals();
    const interval = window.setInterval(refreshApprovals, 60_000);
    document.addEventListener('visibilitychange', refreshApprovals);
    window.addEventListener('digispot:mcp-approvals-changed', refreshApprovals);
    return () => {
      active = false;
      window.clearInterval(interval);
      document.removeEventListener('visibilitychange', refreshApprovals);
      window.removeEventListener('digispot:mcp-approvals-changed', refreshApprovals);
    };
  }, [hasAiAgentNav]);

  const approvalNotice = pendingApprovals !== null && pendingApprovals > 0
    ? sprintf(_n('%d agent change waiting for your approval', '%d agent changes waiting for your approval', pendingApprovals, 'digispot-ai'), pendingApprovals)
    : '';

  const isNavActive = (section: (typeof NAV_SECTIONS)[number]) =>
    isSectionActive(section, location.pathname);

  useEffect(() => {
    if (!sidebarOpen) return;

    const previouslyFocused = document.activeElement instanceof HTMLElement
      ? document.activeElement
      : null;
    const focusDrawer = window.requestAnimationFrame(() => closeButtonRef.current?.focus());
    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        setSidebarOpen(false);
        return;
      }
      if (event.key !== 'Tab' || !drawerRef.current) return;

      const focusable = Array.from(drawerRef.current.querySelectorAll<HTMLElement>(
        'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])',
      )).filter((element) => element.getClientRects().length > 0);
      if (focusable.length === 0) {
        event.preventDefault();
        drawerRef.current.focus();
        return;
      }

      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && (document.activeElement === first || document.activeElement === drawerRef.current)) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    };

    document.addEventListener('keydown', handleKeyDown);
    return () => {
      window.cancelAnimationFrame(focusDrawer);
      document.removeEventListener('keydown', handleKeyDown);
      if (previouslyFocused?.isConnected) previouslyFocused.focus();
    };
  }, [sidebarOpen]);

  return (
    <>
      <div
        className={`${sidebarOpen ? 'fixed' : 'hidden'} md:hidden z-20 inset-0 bg-gray-900/40`}
        onClick={() => setSidebarOpen(false)}
        aria-hidden={!sidebarOpen}
      />

      <div
        id="digispot-mobile-navigation"
        ref={drawerRef}
        role="dialog"
        aria-modal="true"
        aria-label={__('Digispot AI navigation', 'digispot-ai')}
        tabIndex={-1}
        className={`${
          sidebarOpen ? 'fixed' : 'hidden'
        } md:hidden z-30 inset-y-0 left-0 w-[min(18rem,calc(100vw-2rem))] flex flex-col overscroll-contain bg-white border-r border-gray-200 shadow-xl`}
      >
        <div className="flex items-center justify-between px-4 py-4 border-b border-gray-100">
          <h1 className="text-lg font-bold text-gray-900">Digispot AI</h1>
          <button
            type="button"
            ref={closeButtonRef}
            className="text-gray-500 hover:text-gray-900 p-1"
            onClick={() => setSidebarOpen(false)}
            aria-label={__('Close menu', 'digispot-ai')}
          >
            <X size={22} />
          </button>
        </div>

        {siteScore && (
          <div className="px-4 py-3 border-b border-gray-100 bg-blue-50/40">
            <p className="text-xs text-gray-500 mb-1">{__('Page Score', 'digispot-ai')}</p>
            <div className="flex items-center gap-2">
              <div className="flex-1 h-1.5 bg-blue-100 rounded-full overflow-hidden">
                <div
                  className="h-full bg-blue-600 rounded-full"
                  style={{ width: `${siteScore.score}%` }}
                />
              </div>
              <span className="text-sm font-bold text-blue-700 tabular-nums">
                {siteScore.score}/100
              </span>
            </div>
          </div>
        )}

        <div className="px-4 py-3 border-b border-gray-100">
          <p className="text-2xs font-medium text-gray-500 uppercase tracking-wide mb-2">
            {sprintf(_x('Google (%1$s/%2$s)', '%1$s: connected Google services, %2$s: total', 'digispot-ai'), connectedCount, 2)}
          </p>
          <GoogleConnectionPills status={servicesStatus} loading={servicesLoading} />
        </div>

        <nav className="flex-1 overflow-y-auto px-2 py-3">
          {visibleSections().map((item) => {
            const Icon = item.icon;
            const isActive = isNavActive(item);
            const hasPendingApprovals = item.id === 'ai-agent' && !!approvalNotice;
            return (
              <Link
                key={item.id}
                to={hasPendingApprovals ? '/ai-agent/activity' : item.path}
                aria-label={hasPendingApprovals ? `${item.label}, ${approvalNotice}` : undefined}
                className={`flex items-center gap-3 px-3 py-2.5 text-sm font-medium rounded-lg mb-0.5 ${
                  isActive
                    ? 'bg-blue-600 text-white'
                    : 'text-gray-700 hover:bg-gray-100'
                }`}
                onClick={() => setSidebarOpen(false)}
              >
                <Icon size={18} className={isActive ? 'text-white' : 'text-gray-500'} />
                {item.label}
                {hasPendingApprovals && <span className="h-2 w-2 shrink-0 rounded-full bg-amber-500 ring-2 ring-white" title={approvalNotice} aria-hidden="true" />}
                {isNew(item.id) && <NewFeatureDot />}
              </Link>
            );
          })}
        </nav>
      </div>

      <div
        {...{ [FIXED_HEADER_ATTR]: '' }}
        className="hidden md:block z-50 fixed top-8 right-0 bg-white border-b border-gray-200 shadow-sm"
        style={{ left: menuLeft }}
      >
        <div className="flex items-center justify-between gap-4 pl-6 pr-6 py-2">
          <div className="flex items-center gap-2.5 min-w-0">
            <img
              src={`${(window as any).digispotAiData?.pluginUrl || ''}includes/assets/images/digispot-ai-logo.svg`}
              alt=""
              className="w-8 h-8 shrink-0"
            />
            <h1 className="text-sm font-bold text-gray-900 truncate">Digispot AI</h1>
          </div>

          <div className="flex items-center gap-2 min-w-0">
            <AccountPill />
            <GoogleConnectionPills
              status={servicesStatus}
              loading={servicesLoading}
              responsiveLabels
            />
            {siteScore && (
              <div className="hidden lg:flex items-center gap-2 rounded-full border border-blue-100 bg-blue-50/60 px-3 py-1 shrink-0">
                <span className="text-xs text-gray-600">{__('Score', 'digispot-ai')}</span>
                <div className="w-12 h-1 bg-blue-200 rounded-full overflow-hidden">
                  <div
                    className="h-full bg-blue-600 rounded-full"
                    style={{ width: `${siteScore.score}%` }}
                  />
                </div>
                <span className="text-xs font-bold text-blue-700 tabular-nums">
                  {siteScore.score}
                </span>
              </div>
            )}
          </div>
        </div>

        <nav className="flex gap-0.5 overflow-x-auto border-t border-gray-100 pl-4 pr-4 py-1.5 scrollbar-thin 2xl:pl-6 2xl:pr-6">
          {visibleSections().map((item) => {
            const Icon = item.icon;
            const isActive = isNavActive(item);
            const hasPendingApprovals = item.id === 'ai-agent' && !!approvalNotice;
            return (
              <Link
                key={item.id}
                to={hasPendingApprovals ? '/ai-agent/activity' : item.path}
                aria-label={hasPendingApprovals ? `${item.label}, ${approvalNotice}` : undefined}
                className={`flex items-center gap-1.5 px-2 py-2 text-[13px] font-medium whitespace-nowrap rounded-md shrink-0 2xl:px-3 2xl:text-sm ${
                  isActive
                    ? 'text-blue-700 bg-blue-50'
                    : 'text-gray-600 hover:text-blue-700 hover:bg-gray-50'
                }`}
              >
                <Icon size={15} className={`hidden 2xl:block ${isActive ? 'text-blue-600' : 'text-gray-400'}`} />
                {item.label}
                {hasPendingApprovals && <span className="h-2 w-2 shrink-0 rounded-full bg-amber-500 ring-2 ring-white" title={approvalNotice} aria-hidden="true" />}
                {isNew(item.id) && <NewFeatureDot />}
              </Link>
            );
          })}
        </nav>
        <LoadProgressBar activity={activity} visible={showBar} />
      </div>
      <SlowLoadNote activity={activity} visible={showNote} />

      <div className="md:hidden flex items-center justify-between h-14 bg-white border-b border-gray-200 px-3 sticky top-0 z-40">
        <LoadProgressBar activity={activity} visible={showBar} />
        <button
          type="button"
          className="p-2 text-gray-600 hover:bg-gray-100 rounded-md"
          onClick={() => setSidebarOpen(true)}
          aria-label={__('Open menu', 'digispot-ai')}
          aria-expanded={sidebarOpen}
          aria-controls="digispot-mobile-navigation"
        >
          <Menu size={22} />
        </button>
        <div className="flex flex-col items-center min-w-0">
          <span className="text-sm font-bold text-gray-900 truncate">Digispot AI</span>
          {!servicesLoading && (
            <span className="text-2xs text-gray-500">{sprintf(_x('Google %1$s/%2$s', '%1$s: connected Google services, %2$s: total', 'digispot-ai'), connectedCount, 2)}</span>
          )}
        </div>
        {siteScore ? (
          <span className="text-xs font-bold text-blue-700 tabular-nums px-2 py-1 bg-blue-50 rounded-md">
            {siteScore.score}
          </span>
        ) : (
          <div className="w-8" />
        )}
      </div>
    </>
  );
};

export default Header;
