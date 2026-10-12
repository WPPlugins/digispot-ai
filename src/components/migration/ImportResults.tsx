import { CheckCircle2 } from 'lucide-react'
import { AppNotice } from '../ui/app-notice'
import { SwitchOffButton } from './SwitchOffButton'
import { leftBehindCount, type ImportTotals, type MigrationSource } from '../../api/migrationApi'
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

const FIELD_LABELS: Record<string, string> = {
  meta_title: __('Meta titles', 'digispot-ai'),
  meta_description: __('Meta descriptions', 'digispot-ai'),
  focus_keyword: __('Focus keywords', 'digispot-ai'),
  secondary_keywords: __('Secondary keywords', 'digispot-ai'),
  canonical_url: __('Canonical URLs', 'digispot-ai'),
  meta_robots: __('Search visibility (noindex, nofollow)', 'digispot-ai'),
  primary_term: __('Primary category', 'digispot-ai'),
  og_title: __('Facebook titles', 'digispot-ai'),
  og_description: __('Facebook descriptions', 'digispot-ai'),
  og_image: __('Facebook images', 'digispot-ai'),
  twitter_title: __('X (Twitter) titles', 'digispot-ai'),
  twitter_description: __('X (Twitter) descriptions', 'digispot-ai'),
  twitter_image: __('X (Twitter) images', 'digispot-ai'),
  schema_markup: __('Custom schema', 'digispot-ai'),
  redirects: __('Redirects', 'digispot-ai'),
  site_description: __('Site-wide description', 'digispot-ai'),
  google_verification: __('Google verification code', 'digispot-ai'),
}

const MATCH_LABELS: Record<string, string> = {
  referrer: __('the referring site', 'digispot-ai'),
  agent: __('the visitor’s browser', 'digispot-ai'),
  login: __('login status', 'digispot-ai'),
  ip: __('the visitor’s IP address', 'digispot-ai'),
  cookie: __('a cookie', 'digispot-ai'),
  header: __('a request header', 'digispot-ai'),
  role: __('the user’s role', 'digispot-ai'),
  server: __('the server name', 'digispot-ai'),
  page: __('the page type', 'digispot-ai'),
  language: __('the visitor’s language', 'digispot-ai'),
}

/** One sentence per skip reason, with the rule count inside it. */
function skipLabel(reason: string, label: string, n: number): string {
  const count = n.toLocaleString()
  if (reason.startsWith('unsupported_match_type:')) {
    const kind = reason.split(':')[1] ?? ''
    return sprintf(_nx('%1$s rule depends on %2$s (not supported)', '%1$s rules depend on %2$s (not supported)', n, '%1$s: number of redirect rules, %2$s: what the rule matches on, e.g. a cookie', 'digispot-ai'), count, MATCH_LABELS[kind] ?? kind)
  }
  switch (reason) {
    case 'disabled':
      return sprintf(_nx('%1$s rule was turned off in %2$s', '%1$s rules were turned off in %2$s', n, '%1$s: number of redirect rules, %2$s: plugin name', 'digispot-ai'), count, label)
    case 'unsupported_query_match':
      return sprintf(_nx('%s rule must match a query string (not supported)', '%s rules must match a query string (not supported)', n, '%s: number of redirect rules', 'digispot-ai'), count)
    case 'unsupported_code':
      return sprintf(_nx('%s rule uses a status code Digispot doesn’t serve (such as 404)', '%s rules use a status code Digispot doesn’t serve (such as 404)', n, '%s: number of redirect rules', 'digispot-ai'), count)
    case 'unsupported_action':
      return sprintf(_nx('%s rule doesn’t send visitors anywhere (pass-through or random)', '%s rules don’t send visitors anywhere (pass-through or random)', n, '%s: number of redirect rules', 'digispot-ai'), count)
    case 'unsupported_condition':
      return sprintf(_nx('%s rule applies only to logged-in or logged-out visitors', '%s rules apply only to logged-in or logged-out visitors', n, '%s: number of redirect rules', 'digispot-ai'), count)
    case 'invalid_target':
      return sprintf(_nx('%s rule has no target address', '%s rules have no target address', n, '%s: number of redirect rules', 'digispot-ai'), count)
    case 'root_path':
      return sprintf(_nx('%s page redirect wasn’t imported because the page’s address has no path of its own, so it would redirect your home page', '%s page redirects weren’t imported because the pages’ addresses have no path of their own, so they would redirect your home page', n, '%s: number of redirect rules', 'digispot-ai'), count)
    case 'regex_limit':
      return sprintf(_nx('%s rule goes past the 100 pattern-matched rules Digispot checks on each page load, so it wasn’t imported', '%s rules go past the 100 pattern-matched rules Digispot checks on each page load, so they weren’t imported', n, '%s: number of redirect rules', 'digispot-ai'), count)
    default:
      return sprintf(_nx('%s rule couldn’t be read', '%s rules couldn’t be read', n, '%s: number of redirect rules', 'digispot-ai'), count)
  }
}

function notImportedLabel(key: string, count: number, label: string): string {
  switch (key) {
    case 'schema_graphs':
      return sprintf(_nx('%1$s schema block built in %2$s isn’t imported yet. It stops showing if %2$s is deactivated.', '%1$s schema blocks built in %2$s aren’t imported yet. They stop showing if %2$s is deactivated.', count, '%1$s: number of schema blocks, %2$s: plugin name', 'digispot-ai'), count, label)
    case 'home_title':
      return __('The home page title template isn’t imported yet. Set your home page title in its SEO panel.', 'digispot-ai')
    case 'separator':
      return __('The title separator isn’t imported yet.', 'digispot-ai')
    default:
      return sprintf(_x('%s: not imported yet.', '%s: name of the setting', 'digispot-ai'), key.replace(/_/g, ' '))
  }
}

interface ImportResultsProps {
  source: MigrationSource
  totals: ImportTotals
  /** Name of the plugin currently printing the SEO tags, if any. */
  headOwner?: string | null
  /** Fields table only (Setup Wizard). */
  compact?: boolean
  onDeactivated?: (row: MigrationSource | null) => void
}

export function ImportResults({ source, totals, headOwner, compact = false, onDeactivated }: ImportResultsProps) {
  const fields = Object.entries(totals.fields).filter(([, c]) => c.written + c.skipped_existing > 0)
  const skipped = Object.entries(totals.skipped).filter(([, n]) => n > 0)
  const notImported = Object.entries(totals.not_imported).filter(([, n]) => n > 0)
  // The plugin that prints the SEO tags gets its switch-off from the prompt
  // above (MigrationBanner); here only the redirects-only plugin needs one.
  const showDeactivate = source.active && source.id === 'redirection' && headOwner !== source.label
  const leftBehind = leftBehindCount(totals)

  return (
    <div className="space-y-3">
      <div className="flex items-center gap-2 text-sm font-medium text-green-700">
        <CheckCircle2 size={16} /> {sprintf(_x('Import from %s finished', '%s: label', 'digispot-ai'), source.label)}
      </div>

      {fields.length === 0 ? (
        <p className="text-sm text-gray-600">{__('Nothing new to bring over: everything was already set in Digispot.', 'digispot-ai')}</p>
      ) : (
        <div className="overflow-hidden rounded-md border border-gray-200">
          <table className="w-full text-sm">
            <thead className="bg-gray-50 text-xs text-gray-500">
              <tr>
                <th className="px-3 py-2 text-left font-medium">{__('What', 'digispot-ai')}</th>
                <th className="px-3 py-2 text-right font-medium">{__('Imported', 'digispot-ai')}</th>
                <th className="hidden px-3 py-2 text-right font-medium sm:table-cell">{__('Already set in Digispot', 'digispot-ai')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100">
              {fields.map(([key, c]) => (
                <tr key={key}>
                  <td className="px-3 py-2 text-gray-800">
                    {FIELD_LABELS[key] ?? key.replace(/_/g, ' ')}
                    {c.replaced > 0 && (
                      <span className="block text-xs text-amber-700">
                        {sprintf(_nx('%s replaced a Digispot value', '%s replaced Digispot values', c.replaced, '%s: number of replaced values', 'digispot-ai'), c.replaced.toLocaleString())}
                      </span>
                    )}
                    {c.skipped_existing > 0 && (
                      <span className="block text-xs text-gray-500 sm:hidden">
                        {sprintf(_x('%s already set in Digispot', '%s: skipped existing', 'digispot-ai'), c.skipped_existing.toLocaleString())}
                      </span>
                    )}
                  </td>
                  <td className="px-3 py-2 text-right font-semibold tabular-nums text-gray-900">{c.written.toLocaleString()}</td>
                  <td className="hidden px-3 py-2 text-right tabular-nums text-gray-500 sm:table-cell">
                    {c.skipped_existing.toLocaleString()}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {!compact && skipped.length > 0 && (
        <div className="rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-700">
          <p className="font-medium text-gray-800">{sprintf(_x('Redirects left in %s', '%s: label', 'digispot-ai'), source.label)}</p>
          <ul className="mt-1 list-disc space-y-0.5 pl-5">
            {skipped.map(([reason, n]) => (
              <li key={reason}>
                {skipLabel(reason, source.label, n)}
              </li>
            ))}
          </ul>
        </div>
      )}

      {!compact && notImported.length > 0 && (
        <ul className="space-y-1 text-sm text-gray-600">
          {notImported.map(([key, n]) => (
            <li key={key}>{notImportedLabel(key, n, source.label)}</li>
          ))}
        </ul>
      )}

      {!compact && totals.errors.count > 0 && (
        <AppNotice
          variant="warning"
          title={sprintf(_nx('%s page couldn’t be read', '%s pages couldn’t be read', totals.errors.count, '%s: count', 'digispot-ai'), totals.errors.count.toLocaleString())}
          message={totals.errors.sample.slice(0, 3).map((s) => `#${s.id}: ${s.message}`).join(' · ')}
        />
      )}

      {!compact && showDeactivate && (
        <div className="flex flex-col gap-2 rounded-md border border-gray-200 px-3 py-3 sm:flex-row sm:items-center sm:justify-between">
          {/* showDeactivate requires source.id === 'redirection', so that's the only copy that can ever show here. */}
          <p className="text-sm text-gray-700">{sprintf(_x('Switch off %s so only one plugin handles your redirects.', '%s: label', 'digispot-ai'), source.label)}</p>
          <SwitchOffButton source={source} onDone={onDeactivated} leftBehind={leftBehind} />
        </div>
      )}

    </div>
  )
}
