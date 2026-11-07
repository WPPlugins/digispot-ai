import React, { useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { Menu, X } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { NAV_SECTIONS, isSectionActive, visibleSections } from '../constants/navigation';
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
  const { status: servicesStatus, loading: servicesLoading, connectedCount } = useGoogleConnectionStatus();
  const menuLeft = useWpAdminMenuOffset();
  const { activity, showBar, showNote } = useLoadActivity();
  const isNew = useNewFeatureDots(location.pathname);

  const isNavActive = (section: (typeof NAV_SECTIONS)[number]) =>
    isSectionActive(section, location.pathname);

  return (
    <>
      <div
        className={`${sidebarOpen ? 'fixed' : 'hidden'} md:hidden z-20 inset-0 bg-gray-600/50`}
        onClick={() => setSidebarOpen(false)}
        aria-hidden={!sidebarOpen}
      />

      <div
        className={`${
          sidebarOpen ? 'fixed' : 'hidden'
        } md:hidden z-30 inset-y-0 left-0 w-72 flex flex-col bg-white border-r border-gray-200 shadow-xl`}
      >
        <div className="flex items-center justify-between px-4 py-4 border-b border-gray-100">
          <h1 className="text-lg font-bold text-gray-900">Digispot AI</h1>
          <button
            type="button"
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
            return (
              <Link
                key={item.id}
                to={item.path}
                className={`flex items-center gap-3 px-3 py-2.5 text-sm font-medium rounded-lg mb-0.5 ${
                  isActive
                    ? 'bg-blue-600 text-white'
                    : 'text-gray-700 hover:bg-gray-100'
                }`}
                onClick={() => setSidebarOpen(false)}
              >
                <Icon size={18} className={isActive ? 'text-white' : 'text-gray-500'} />
                {item.label}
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
            return (
              <Link
                key={item.id}
                to={item.path}
                className={`flex items-center gap-1.5 px-2 py-2 text-[13px] font-medium whitespace-nowrap rounded-md shrink-0 2xl:px-3 2xl:text-sm ${
                  isActive
                    ? 'text-blue-700 bg-blue-50'
                    : 'text-gray-600 hover:text-blue-700 hover:bg-gray-50'
                }`}
              >
                <Icon size={15} className={`hidden 2xl:block ${isActive ? 'text-blue-600' : 'text-gray-400'}`} />
                {item.label}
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
