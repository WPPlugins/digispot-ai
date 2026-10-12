import React from 'react';
import { Info } from 'lucide-react';

export function InfoTooltip({
  content,
  children,
  className = ''
}: {
  content: React.ReactNode;
  children?: React.ReactNode;
  className?: string;
}) {
  return (
    <div className={`group relative inline-flex items-center justify-center ${className}`}>
      {children || <Info size={14} className="text-gray-400 hover:text-brand-500 cursor-help transition-colors" />}
      {/* Out of layout until shown: an invisible but positioned bubble near the
          right edge would widen the page and add sideways scroll on phones.
          Screen readers get the text from the sr-only copy instead. */}
      <span className="sr-only">{content}</span>
      <div aria-hidden="true" className="pointer-events-none absolute bottom-full left-1/2 -translate-x-1/2 mb-2 w-max max-w-[min(240px,calc(100vw-2rem))] hidden group-hover:block group-focus-within:block z-50">
        <div className="ds-fade-up rounded-lg bg-gray-900/95 px-3 py-2 text-2xs font-normal text-white shadow-xl backdrop-blur-sm border border-gray-700/50 normal-case tracking-normal text-left whitespace-normal">
          {content}
          <div className="absolute left-1/2 top-full -mt-0.5 -translate-x-1/2 border-4 border-transparent border-t-gray-900/95"></div>
        </div>
      </div>
    </div>
  );
}
