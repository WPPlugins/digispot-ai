import React, { useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { BarChart3, Settings, FileText, Menu, X, Target, Link as LinkIcon, Network, Sparkles as AiIcon, Bot } from 'lucide-react';
import { useApp } from '../context/AppContext';
import GoogleConnectionPills from './GoogleConnectionPills';
import { useGoogleConnectionStatus } from '../hooks/useGoogleConnectionStatus';
import { useWpAdminMenuOffset } from '../hooks/useWpAdminMenuOffset';

const Header: React.FC = () => {
  const location = useLocation();
  const { siteScore } = useApp();
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const { status: servicesStatus, loading: servicesLoading, connectedCount } = useGoogleConnectionStatus();
  const menuLeft = useWpAdminMenuOffset();

  const navigation = [
    { name: 'Dashboard', path: '/', icon: BarChart3 },
    { name: 'SEO Audit', path: '/seo-audit', icon: Target },
    { name: 'Performance', path: '/performance', icon: LinkIcon },
    { name: 'AI Fixes', path: '/ai-seo', icon: AiIcon },
    { name: 'Content', path: '/content', icon: FileText },
    { name: 'Technical SEO', path: '/technical', icon: Network },
    { name: 'Crawl Log', path: '/crawl-log', icon: Bot },
    { name: 'Settings', path: '/settings', icon: Settings },
  ];

  const isNavActive = (path: string) =>
    path === '/' ? location.pathname === '/' : location.pathname.startsWith(path);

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
            aria-label="Close menu"
          >
            <X size={22} />
          </button>
        </div>

        {siteScore && (
          <div className="px-4 py-3 border-b border-gray-100 bg-blue-50/40">
            <p className="text-xs text-gray-500 mb-1">Site Score</p>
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
            Google ({connectedCount}/2)
          </p>
          <GoogleConnectionPills status={servicesStatus} loading={servicesLoading} />
        </div>

        <nav className="flex-1 overflow-y-auto px-2 py-3">
          {navigation.map((item) => {
            const Icon = item.icon;
            const isActive = isNavActive(item.path);
            return (
              <Link
                key={item.name}
                to={item.path}
                className={`flex items-center gap-3 px-3 py-2.5 text-sm font-medium rounded-lg mb-0.5 ${
                  isActive
                    ? 'bg-blue-600 text-white'
                    : 'text-gray-700 hover:bg-gray-100'
                }`}
                onClick={() => setSidebarOpen(false)}
              >
                <Icon size={18} className={isActive ? 'text-white' : 'text-gray-500'} />
                {item.name}
              </Link>
            );
          })}
        </nav>
      </div>

      <div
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
            <GoogleConnectionPills
              status={servicesStatus}
              loading={servicesLoading}
              responsiveLabels
            />
            {siteScore && (
              <div className="hidden lg:flex items-center gap-2 rounded-full border border-blue-100 bg-blue-50/60 px-3 py-1 shrink-0">
                <span className="text-xs text-gray-600">Score</span>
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

        <nav className="flex gap-0.5 overflow-x-auto border-t border-gray-100 pl-6 pr-6 py-1.5 scrollbar-thin">
          {navigation.map((item) => {
            const Icon = item.icon;
            const isActive = isNavActive(item.path);
            return (
              <Link
                key={item.name}
                to={item.path}
                className={`flex items-center gap-1.5 px-3 py-2 text-sm font-medium whitespace-nowrap rounded-md shrink-0 ${
                  isActive
                    ? 'text-blue-700 bg-blue-50'
                    : 'text-gray-600 hover:text-blue-700 hover:bg-gray-50'
                }`}
              >
                <Icon size={15} className={isActive ? 'text-blue-600' : 'text-gray-400'} />
                {item.name}
              </Link>
            );
          })}
        </nav>
      </div>

      <div className="md:hidden flex items-center justify-between h-14 bg-white border-b border-gray-200 px-3 sticky top-0 z-40">
        <button
          type="button"
          className="p-2 text-gray-600 hover:bg-gray-100 rounded-md"
          onClick={() => setSidebarOpen(true)}
          aria-label="Open menu"
        >
          <Menu size={22} />
        </button>
        <div className="flex flex-col items-center min-w-0">
          <span className="text-sm font-bold text-gray-900 truncate">Digispot AI</span>
          {!servicesLoading && (
            <span className="text-2xs text-gray-500">Google {connectedCount}/2</span>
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
