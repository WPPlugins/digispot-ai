import { useEffect, useRef, useState } from 'react'
import { AlignLeft, RefreshCw, AlertTriangle, CheckCircle } from 'lucide-react'
import { __, _x, _nx, sprintf } from '@wordpress/i18n'
import { getPageContent, type IntentSignal, type PageContentFacts } from '../../api/contentApi'
import { triggerPageAudit } from '../../api/auditQueueApi'
import { toUserApiMessage } from '../../api/apiErrors'
import { IntentChip } from '../content/IntentChip'
import { intentLabel } from '../../lib/content-intent'
import { Skeleton } from '../ui/skeleton'
import AppNotice from '../ui/app-notice'

/** Why the page reads as its intent, one short clause per signal. */
function signalText(s: IntentSignal): string {
  switch (s.k) {
    case 'role':
      return s.v === 'front'
        ? __('it is your home page', 'digispot-ai')
        : s.v === 'post'
          ? __('it is a blog post', 'digispot-ai')
          : s.v === 'location'
            ? __('it is a location page', 'digispot-ai')
            : s.v === 'product'
              ? __('it is a product', 'digispot-ai')
              : s.v === 'faq'
                ? __('it is laid out as questions and answers', 'digispot-ai')
                : s.v
    case 'schema':
      return sprintf(_x('%s structured data', '%s: schema.org type name', 'digispot-ai'), s.v)
    case 'url':
      return sprintf(_x('“%s” in the address', '%s: word from the page URL', 'digispot-ai'), s.v)
    case 'title':
      return sprintf(_x('“%s” in the title', '%s: word from the page title', 'digispot-ai'), s.v)
    case 'h1':
      return sprintf(_x('“%s” in the main heading', '%s: word from the H1', 'digispot-ai'), s.v)
    case 'questions':
      return sprintf(_x('%s question headings', '%s: number of headings', 'digispot-ai'), s.v)
    case 'cta':
      return __('a phone link, form or buy button', 'digispot-ai')
    default:
      return s.v
  }
}

/**
 * Page report → Content: what the page is for and why, whether the focus
 * keyword aims at the same goal, length, heading outline and lead phrases.
 * Stored at audit time; nothing is fetched from the live page here.
 */
export function PageContentPanel({ postId, focus = false }: { postId: number; focus?: boolean }) {
  const [data, setData] = useState<PageContentFacts | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [queued, setQueued] = useState(false)
  const [reload, setReload] = useState(0)
  const ref = useRef<HTMLElement>(null)

  useEffect(() => {
    let alive = true
    setError(null)
    getPageContent(postId)
      .then((d) => alive && setData(d))
      .catch((e) => alive && setError(toUserApiMessage(e)))
    return () => {
      alive = false
    }
  }, [postId, reload])

  useEffect(() => {
    if (focus && data) ref.current?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  }, [focus, data])

  if (data?.state === 'module_off') return null

  const reaudit = async () => {
    try {
      await triggerPageAudit(postId)
      setQueued(true)
    } catch (e) {
      setError(toUserApiMessage(e, 'audit-queue'))
    }
  }

  const title = (
    <h2 className="flex items-center gap-1.5 text-sm font-semibold text-gray-900">
      <AlignLeft size={14} className="text-brand-600" /> {__('Content', 'digispot-ai')}
    </h2>
  )

  return (
    <section
      ref={ref}
      id="page-content"
      className={`bg-white rounded-xl border p-4 shadow-xs ${focus ? 'border-brand-300 ring-2 ring-brand-100' : 'border-gray-200/90'}`}
    >
      <div className="mb-3 flex items-center justify-between gap-2">{title}</div>

      {error ? (
        <AppNotice variant="error" message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: () => setReload((r) => r + 1) }} />
      ) : !data ? (
        <div className="space-y-2">
          <Skeleton className="h-5 w-2/3" />
          <Skeleton className="h-16 w-full" />
        </div>
      ) : !data.ready ? (
        <div className="flex flex-wrap items-center justify-between gap-2 text-sm text-gray-600">
          <span>{queued ? __('Queued. Content details appear once the audit finishes.', 'digispot-ai') : __('Content details appear after this page is audited.', 'digispot-ai')}</span>
          {!queued && (
            <button type="button" onClick={reaudit} className="inline-flex items-center gap-1 text-xs font-semibold text-brand-600 hover:text-brand-700">
              <RefreshCw size={12} /> {__('Audit this page', 'digispot-ai')}
            </button>
          )}
        </div>
      ) : (
        <ContentBody data={data} />
      )}
    </section>
  )
}

function ContentBody({ data }: { data: PageContentFacts }) {
  const intent = data.intent!
  const reasons = intent.signals.filter((s) => s.i === intent.primary).map(signalText)
  const kw = data.keyword!
  const words = data.word_count ?? 0
  const headings = data.headings!
  const outline = data.outline ?? []

  return (
    <div className="space-y-4 text-sm">
      <div className="space-y-1.5">
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-gray-600">{__('Purpose', 'digispot-ai')}</span>
          <IntentChip intent={intent.primary} />
          {intent.secondary && (
            <span className="text-xs text-gray-500">{sprintf(_x('also %s', '%s: second intent label', 'digispot-ai'), intentLabel(intent.secondary).toLowerCase())}</span>
          )}
          <span className="text-2xs text-gray-400">
            {intent.confidence === 'high'
              ? __('clear signals', 'digispot-ai')
              : intent.confidence === 'medium'
                ? __('some signals', 'digispot-ai')
                : __('weak signals', 'digispot-ai')}
          </span>
        </div>
        {reasons.length > 0 && (
          <p className="text-xs text-gray-500">
            {sprintf(_x('Because of %s.', '%s: comma-separated reasons', 'digispot-ai'), reasons.join(', '))}
          </p>
        )}
        {kw.text && (
          <p className={`flex items-start gap-1.5 text-xs ${data.intent_mismatch ? 'text-amber-800' : 'text-gray-600'}`}>
            {data.intent_mismatch ? <AlertTriangle size={13} className="mt-px shrink-0" /> : <CheckCircle size={13} className="mt-px shrink-0 text-emerald-600" />}
            <span>
              {data.intent_mismatch
                ? sprintf(_x('Focus keyword “%1$s” reads as %2$s. Searchers using it want something this page does not offer; pick a keyword that matches the page, or write a page for that goal.', '%1$s: focus keyword, %2$s: intent label', 'digispot-ai'), kw.text, intentLabel(kw.intent).toLowerCase())
                : kw.intent
                  ? sprintf(_x('Focus keyword “%1$s” reads as %2$s, the same goal as the page.', '%1$s: focus keyword, %2$s: intent label', 'digispot-ai'), kw.text, intentLabel(kw.intent).toLowerCase())
                  : sprintf(_x('Focus keyword “%s” gives no clear goal on its own.', '%s: focus keyword', 'digispot-ai'), kw.text)}
            </span>
          </p>
        )}
      </div>

      <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
        <Stat
          label={__('Words', 'digispot-ai')}
          value={words.toLocaleString()}
          warn={!!data.is_thin}
          hint={data.is_thin ? sprintf(_x('Under %s words', '%s: word threshold', 'digispot-ai'), (data.thin_threshold ?? 300).toLocaleString()) : undefined}
        />
        <Stat label={__('Reading time', 'digispot-ai')} value={sprintf(_nx('%s min', '%s min', data.reading_minutes ?? 1, '%s: minutes', 'digispot-ai'), data.reading_minutes ?? 1)} />
        <Stat
          label={__('Links in / out', 'digispot-ai')}
          value={`${data.links?.inbound ?? '—'} / ${data.links?.outbound_internal ?? '—'}`}
          warn={data.links?.inbound === 0}
        />
        <Stat label={__('Readability', 'digispot-ai')} value={data.flesch == null ? '—' : String(Math.round(data.flesch))} warn={data.flesch != null && data.flesch < 50} hint={__('Flesch reading ease: 60 or more is easy to read', 'digispot-ai')} />
      </div>

      <div>
        <div className="mb-1 flex flex-wrap items-center gap-2 text-xs text-gray-600">
          <span className="font-semibold text-gray-700">{__('Outline', 'digispot-ai')}</span>
          {headings.h1_count !== 1 && (
            <span className="text-amber-700">
              {headings.h1_count === 0 ? __('no H1', 'digispot-ai') : sprintf(_x('%s H1 headings', '%s: count', 'digispot-ai'), headings.h1_count)}
            </span>
          )}
          {headings.skipped_levels > 0 && (
            <span className="text-amber-700">{sprintf(_nx('skips a level once', 'skips a level %s times', headings.skipped_levels, '%s: count', 'digispot-ai'), headings.skipped_levels)}</span>
          )}
        </div>
        {outline.length ? (
          <ol className="max-h-56 space-y-0.5 overflow-y-auto rounded-lg border border-gray-100 bg-gray-50/60 p-2 text-xs">
            {outline.map((h, i) => (
              <li key={i} className="flex items-baseline gap-1.5" style={{ paddingLeft: `${Math.max(0, h.l - 1) * 12}px` }}>
                <span className={`shrink-0 font-mono text-3xs ${h.skip ? 'font-bold text-amber-700' : 'text-gray-400'}`} title={h.skip ? __('Skips a heading level', 'digispot-ai') : undefined}>
                  {/* eslint-disable-next-line digispot-i18n/no-untranslated -- HTML heading tag name (H1–H6), not prose */}
                  {`H${h.l}`}
                </span>
                <span className={h.t ? 'text-gray-700' : 'italic text-gray-400'}>{h.t || __('(empty heading)', 'digispot-ai')}</span>
              </li>
            ))}
          </ol>
        ) : (
          <p className="text-xs text-gray-500">{__('No headings found on this page.', 'digispot-ai')}</p>
        )}
      </div>

      <div>
        <div className="mb-1 text-xs font-semibold text-gray-700">{__('Phrases used most', 'digispot-ai')}</div>
        <div className="flex flex-wrap gap-1.5">
          {(['3', '2', '1'] as const).flatMap((n) => (data.terms?.[n] ?? []).slice(0, n === '1' ? 5 : 4).map((t) => (
            <span key={`${n}-${t.term}`} className="rounded-full border border-gray-200 bg-white px-2 py-0.5 text-2xs text-gray-700">
              {t.term} <span className="text-gray-400">×{t.frequency}</span>
            </span>
          )))}
          {!['1', '2', '3'].some((n) => (data.terms?.[n as '1'] ?? []).length) && (
            <span className="text-xs text-gray-500">{__('No phrase is repeated often enough to list.', 'digispot-ai')}</span>
          )}
        </div>
      </div>
    </div>
  )
}

function Stat({ label, value, warn = false, hint }: { label: string; value: string; warn?: boolean; hint?: string }) {
  return (
    <div title={hint} className="rounded-xl border border-gray-100 bg-gray-50/70 px-3 py-2">
      <span className="block text-3xs font-semibold uppercase tracking-wider text-gray-400">{label}</span>
      <span className={`mt-0.5 block text-sm font-bold ${warn ? 'text-amber-700' : 'text-gray-800'}`}>{value}</span>
    </div>
  )
}
