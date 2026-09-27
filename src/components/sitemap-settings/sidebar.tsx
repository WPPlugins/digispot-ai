import { Settings, FileType, Tags } from 'lucide-react';

export const SITEMAP_SECTIONS = [
  { id: 'general', label: 'General', icon: Settings },
  { id: 'post-types', label: 'Post types', icon: FileType },
  { id: 'taxonomy', label: 'Taxonomy', icon: Tags },
] as const;

export type SitemapSectionId = (typeof SITEMAP_SECTIONS)[number]['id'];

interface SitemapSectionTabsProps {
  activeSection: SitemapSectionId;
  onSectionChange: (section: SitemapSectionId) => void;
}

/** Horizontal section tabs — matches SectionShell styling. */
export function SitemapSectionTabs({
  activeSection,
  onSectionChange,
}: SitemapSectionTabsProps) {
  return (
    <nav
      className="flex flex-wrap gap-1 border-b border-gray-200 pb-px mb-4"
      aria-label="Sitemap settings sections"
    >
      {SITEMAP_SECTIONS.map((item) => {
        const Icon = item.icon;
        const isActive = activeSection === item.id;
        return (
          <button
            key={item.id}
            type="button"
            onClick={() => onSectionChange(item.id)}
            className={`inline-flex items-center gap-1.5 rounded-t-md px-3 py-2 text-sm font-medium transition-colors ${
              isActive
                ? 'border-b-2 border-blue-600 text-blue-700 bg-blue-50/60'
                : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'
            }`}
            aria-current={isActive ? 'page' : undefined}
          >
            <Icon size={15} className={isActive ? 'text-blue-600' : 'text-gray-400'} />
            {item.label}
          </button>
        );
      })}
    </nav>
  );
}
