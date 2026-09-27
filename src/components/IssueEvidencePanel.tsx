import React from 'react';
import { ExternalLink } from 'lucide-react';

/** Keys rendered elsewhere (badges, headers) or handled specially. */
const META_KEYS = new Set(['impact', 'confidence', 'evidence', 'fix', 'docs_url']);

const LABEL_OVERRIDES: Record<string, string> = {
  length: 'Length',
  optimal: 'Optimal range',
  keyword: 'Focus keyword',
  source: 'Data source',
  owned_by: 'Managed by',
  managed_by: 'Managed by',
  h1_count: 'H1 count',
  h1_tags: 'H1 tags',
  h2: 'H2 headings',
  h3: 'H3 headings',
  h2_count: 'H2 count',
  h3_count: 'H3 count',
  h4_count: 'H4 count',
  total_headings: 'Total headings',
  order_ok: 'Heading order',
  skipped: 'Skipped levels',
  skipped_levels: 'Skipped levels',
  word_count: 'Word count',
  types_found: 'Schema types found',
  current_value: 'Current value',
  min_recommended: 'Minimum recommended',
  good_count: 'Good target',
  excellent_count: 'Excellent target',
  reading_time: 'Reading time',
  has_keyword: 'Keyword in H1',
  secondary_keywords: 'Secondary keywords',
};

function humanizeKey(key: string): string {
  if (LABEL_OVERRIDES[key]) return LABEL_OVERRIDES[key];
  return key
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (char) => char.toUpperCase());
}

function isComplexValue(value: unknown): boolean {
  if (Array.isArray(value)) {
    return value.length > 0 && (typeof value[0] === 'object' || value.length > 3);
  }
  return typeof value === 'object' && value !== null;
}

function formatScalar(value: unknown): React.ReactNode {
  if (value == null || value === '') return '—';
  if (typeof value === 'boolean') return value ? 'Yes' : 'No';
  if (typeof value === 'number') return value.toLocaleString();
  if (typeof value === 'string') {
    if (value.length > 240) {
      return (
        <span className="break-words" title={value}>
          {value.slice(0, 240)}…
        </span>
      );
    }
    return <span className="break-words">{value}</span>;
  }
  return String(value);
}

function formatValue(value: unknown, depth = 0): React.ReactNode {
  if (value == null || value === '') return '—';

  if (typeof value === 'boolean' || typeof value === 'number' || typeof value === 'string') {
    return formatScalar(value);
  }

  if (Array.isArray(value)) {
    if (value.length === 0) return 'None';

    if (value.every((item) => typeof item === 'string' || typeof item === 'number')) {
      return (
        <ul className="list-disc pl-4 space-y-0.5 text-sm text-gray-800">
          {value.map((item, index) => (
            <li key={index}>{String(item)}</li>
          ))}
        </ul>
      );
    }

    return (
      <div className="space-y-2">
        {value.map((item, index) => (
          <div
            key={index}
            className="rounded border border-gray-200 bg-white px-2 py-1.5 text-xs text-gray-800"
          >
            {typeof item === 'object' && item !== null ? (
              <dl className="space-y-1">
                {Object.entries(item as Record<string, unknown>).map(([k, v]) => (
                  <div key={k} className="flex gap-2">
                    <dt className="shrink-0 text-gray-500">{humanizeKey(k)}:</dt>
                    <dd className="min-w-0">{formatValue(v, depth + 1)}</dd>
                  </div>
                ))}
              </dl>
            ) : (
              formatScalar(item)
            )}
          </div>
        ))}
      </div>
    );
  }

  if (typeof value === 'object') {
    const entries = Object.entries(value as Record<string, unknown>);
    if (entries.length === 0) return '—';
    if (depth >= 2) return formatScalar(JSON.stringify(value));

    return (
      <dl className="space-y-1 text-sm text-gray-800">
        {entries.map(([k, v]) => (
          <div key={k} className="flex flex-wrap gap-x-2 gap-y-0.5">
            <dt className="text-gray-500">{humanizeKey(k)}:</dt>
            <dd className="min-w-0 font-medium text-gray-900">{formatValue(v, depth + 1)}</dd>
          </div>
        ))}
      </dl>
    );
  }

  return String(value);
}

function EvidenceGrid({ entries }: { entries: Array<[string, unknown]> }) {
  if (entries.length === 0) return null;

  return (
    <dl className="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
      {entries.map(([key, value]) => (
        <div key={key} className="min-w-0">
          <dt className="text-xs font-medium text-gray-500">{humanizeKey(key)}</dt>
          <dd className="mt-0.5 text-sm font-medium text-gray-900">{formatValue(value)}</dd>
        </div>
      ))}
    </dl>
  );
}

export interface IssueEvidencePanelProps {
  data?: Record<string, unknown> | null;
  className?: string;
}

/**
 * Human-readable audit evidence — replaces raw JSON dumps in issue detail UIs.
 */
const IssueEvidencePanel: React.FC<IssueEvidencePanelProps> = ({ data, className = '' }) => {
  if (!data || typeof data !== 'object') return null;

  const evidence =
    data.evidence && typeof data.evidence === 'object' && !Array.isArray(data.evidence)
      ? (data.evidence as Record<string, unknown>)
      : null;

  const evidenceEntries = evidence ? Object.entries(evidence) : [];
  const supplementaryEntries = Object.entries(data).filter(([key]) => !META_KEYS.has(key));

  const docsUrl = typeof data.docs_url === 'string' && data.docs_url ? data.docs_url : null;
  const fix = data.fix;

  const flatEntries =
    evidenceEntries.length === 0 && supplementaryEntries.length > 0
      ? supplementaryEntries
      : [];

  const analysisEntries =
    evidenceEntries.length > 0 ? supplementaryEntries : [];

  const hasFix = fix != null && fix !== false;
  const hasContent =
    evidenceEntries.length > 0 ||
    flatEntries.length > 0 ||
    analysisEntries.length > 0 ||
    hasFix ||
    !!docsUrl;

  if (!hasContent) return null;

  const analysisIsComplex =
    analysisEntries.length > 4 ||
    analysisEntries.some(([, value]) => isComplexValue(value));

  const renderSection = (
    title: string,
    entries: Array<[string, unknown]>,
    options?: { nested?: boolean },
  ) => {
    if (entries.length === 0) return null;

    const body = options?.nested ? (
      <div className="space-y-3">
        {entries.map(([key, value]) => (
          <div key={key}>
            <p className="text-xs font-medium text-gray-500 mb-1">{humanizeKey(key)}</p>
            <div className="text-sm text-gray-900">{formatValue(value)}</div>
          </div>
        ))}
      </div>
    ) : (
      <EvidenceGrid entries={entries} />
    );

    return (
      <div className="rounded-md border border-gray-200 bg-gray-50/80 p-3">
        {title ? (
          <h4 className="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500">
            {title}
          </h4>
        ) : null}
        {body}
      </div>
    );
  };

  return (
    <div className={`space-y-3 ${className}`.trim()}>
      {evidenceEntries.length > 0 && renderSection('What we found', evidenceEntries)}

      {flatEntries.length > 0 && renderSection('Details', flatEntries)}

      {analysisEntries.length > 0 &&
        (analysisIsComplex ? (
          <details className="group rounded-md border border-gray-200 bg-white">
            <summary className="cursor-pointer list-none px-3 py-2 text-sm font-medium text-gray-700 hover:text-gray-900 [&::-webkit-details-marker]:hidden">
              <span className="inline-flex items-center gap-1.5">
                <span className="text-gray-400 transition-transform group-open:rotate-90">›</span>
                Analysis details
              </span>
            </summary>
            <div className="border-t border-gray-100 px-3 pb-3 pt-2">
              <div className="space-y-3">
                {analysisEntries.map(([key, value]) => (
                  <div key={key}>
                    <p className="text-xs font-medium text-gray-500 mb-1">{humanizeKey(key)}</p>
                    <div className="text-sm text-gray-900">{formatValue(value)}</div>
                  </div>
                ))}
              </div>
            </div>
          </details>
        ) : (
          renderSection('Analysis details', analysisEntries)
        ))}

      {hasFix && (
        <div className="rounded-md border border-emerald-200 bg-emerald-50/60 p-3">
          <h4 className="mb-2 text-xs font-semibold uppercase tracking-wide text-emerald-800">
            Suggested fix
          </h4>
          <div className="text-sm text-emerald-900">{formatValue(fix)}</div>
        </div>
      )}

      {docsUrl && (
        <a
          href={docsUrl}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 hover:text-blue-800"
        >
          Learn more about this check
          <ExternalLink size={12} />
        </a>
      )}
    </div>
  );
};

export default IssueEvidencePanel;
