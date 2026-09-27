import React from 'react';
import { Link } from 'react-router-dom';
import {
  Bot,
  FileCode,
  FileText,
  Map,
  Sparkles,
  Wrench,
} from 'lucide-react';

const ACTIONS = [
  { to: '/seo-audit', label: 'Run audit', icon: Wrench },
  { to: '/ai-seo', label: 'AI fixes', icon: Sparkles },
  { to: '/technical', label: 'Sitemap', icon: Map },
  { to: '/technical/robots', label: 'Robots.txt', icon: FileCode },
  { to: '/crawl-log', label: 'Crawl Log', icon: Bot },
  { to: '/content', label: 'Pages', icon: FileText },
];

export default function QuickActions() {
  return (
    <div className="bg-white rounded-xl border border-gray-200 shadow-sm px-3 py-2.5">
      <p className="text-2xs font-semibold uppercase tracking-wide text-gray-500 px-1 mb-2">
        Shortcuts
      </p>
      <div className="grid grid-cols-3 sm:grid-cols-6 gap-1.5">
        {ACTIONS.map((action) => {
          const Icon = action.icon;
          return (
            <Link
              key={action.to}
              to={action.to}
              className="flex flex-col items-center gap-1 rounded-lg px-2 py-2.5 text-gray-700 hover:bg-gray-50 hover:text-blue-700 transition-colors"
            >
              <Icon size={16} className="text-blue-600" />
              <span className="text-2xs font-medium text-center leading-tight">{action.label}</span>
            </Link>
          );
        })}
      </div>
    </div>
  );
}
