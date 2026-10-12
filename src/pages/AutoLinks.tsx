import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Link2, Trash2 } from 'lucide-react';
import { __, _x, sprintf } from '@wordpress/i18n';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent } from '../components/ui/card';
import { Button } from '../components/ui/button';
import { ListSkeleton } from '../components/ui/skeleton';
import { EmptyState } from '../components/ui/empty-state';
import { ToggleSwitch } from '../components/ui/toggle-switch';
import AppNotice, { type AppNoticeData } from '../components/ui/app-notice';
import { toUserApiMessage } from '../api/apiErrors';
import {
  deleteAutoLinkRule,
  getAutoLinkRules,
  saveAutoLinkRule,
  searchLinkTargets,
  type AutoLinkRule,
  type AutoLinkRules,
  type LinkTarget,
} from '../api/linksApi';

const inputClass =
  'w-full rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20';

/** Technical SEO → Auto links: "these words → that page" rules, applied when a page is shown. */
const AutoLinks: React.FC = () => {
  const [data, setData] = useState<AutoLinkRules | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState<AppNoticeData | null>(null);

  const load = useCallback(() => {
    setError('');
    getAutoLinkRules()
      .then(setData)
      .catch((e) => setError(toUserApiMessage(e)));
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const update = async (rule: AutoLinkRule, input: Partial<AutoLinkRule>) => {
    try {
      const saved = await saveAutoLinkRule(input, rule.id);
      setData((d) => (d ? { ...d, rules: d.rules.map((r) => (r.id === rule.id ? saved : r)) } : d));
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) });
    }
  };

  const remove = async (rule: AutoLinkRule) => {
    try {
      await deleteAutoLinkRule(rule.id);
      setData((d) => (d ? { ...d, rules: d.rules.filter((r) => r.id !== rule.id) } : d));
    } catch (e) {
      setNotice({ variant: 'error', message: toUserApiMessage(e) });
    }
  };

  if (error) {
    return (
      <div className="space-y-4">
        <Header />
        <AppNotice variant="error" title={__('Could not load auto links', 'digispot-ai')} message={error} action={{ label: __('Retry', 'digispot-ai'), onClick: load }} />
      </div>
    );
  }
  if (!data) {
    return (
      <div className="space-y-4">
        <Header />
        <ListSkeleton rows={4} />
      </div>
    );
  }
  if (!data.module_enabled) {
    return (
      <div className="space-y-4">
        <Header />
        <Card>
          <EmptyState
            icon={<Link2 size={36} />}
            title={__('Auto links are turned off', 'digispot-ai')}
            description={__('When on, words you choose become links to the right page as each post or page is shown. Your content is never changed.', 'digispot-ai')}
            action={
              <Link to="/settings/modules" className="inline-flex items-center rounded-md bg-brand-500 px-4 py-2 text-sm font-medium text-white hover:bg-brand-600">
                {__('Turn on in Modules', 'digispot-ai')}
              </Link>
            }
          />
        </Card>
      </div>
    );
  }

  return (
    <div className="space-y-4 max-w-full mx-auto">
      <Header />
      {notice && <AppNotice {...notice} onDismiss={() => setNotice(null)} />}

      <Card>
        <CardContent className="space-y-3 p-4">
          <h2 className="text-sm font-semibold text-gray-900">{__('Add a rule', 'digispot-ai')}</h2>
          <RuleForm
            onSaved={(rule) => {
              setData((d) => (d ? { ...d, rules: [...d.rules, rule].sort((a, b) => a.phrase.localeCompare(b.phrase)) } : d));
              setNotice({ variant: 'success', message: sprintf(_x('“%s” will now link automatically.', '%s: words to link', 'digispot-ai'), rule.phrase), autoDismissMs: 4000 });
            }}
            onError={(message) => setNotice({ variant: 'error', message })}
          />
          <p className="text-xs text-gray-500">
            {sprintf(
              _x('Up to %d auto links per page, one per page linked to and one per paragraph. Never in headings, buttons or existing links, and never on the page being linked to.', '%d: links per page', 'digispot-ai'),
              data.limits.per_page,
            )}
          </p>
        </CardContent>
      </Card>

      <Card>
        {data.rules.length === 0 ? (
          <EmptyState icon={<Link2 size={32} />} title={__('No rules yet. Add the words you want linked and the page they should point to.', 'digispot-ai')} />
        ) : (
          <ul className="divide-y divide-gray-100">
            {data.rules.map((rule) => (
              <li key={rule.id} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-1.5 text-sm">
                    <span className="font-semibold text-gray-900">{rule.phrase}</span>
                    <ArrowRight size={13} className="shrink-0 text-gray-400" />
                    {rule.target_url ? (
                      <a href={rule.target_url} target="_blank" rel="noreferrer" className="min-w-0 truncate text-brand-600 hover:text-brand-700">
                        {rule.target_title || rule.target_url}
                      </a>
                    ) : (
                      <span className="text-gray-500">{rule.target_title || __('(page removed)', 'digispot-ai')}</span>
                    )}
                  </div>
                  {rule.target_missing && (
                    <p className="mt-0.5 text-xs text-amber-800">{__('The page this rule links to is no longer published, so the rule is skipped.', 'digispot-ai')}</p>
                  )}
                </div>
                <ToggleSwitch
                  id={`auto-link-${rule.id}`}
                  label={rule.status === 'active' ? __('Active', 'digispot-ai') : __('Paused', 'digispot-ai')}
                  checked={rule.status === 'active'}
                  onChange={(on) => update(rule, { status: on ? 'active' : 'paused' })}
                />
                <Button variant="ghost" size="sm" className="h-8 px-2" onClick={() => remove(rule)} aria-label={sprintf(_x('Delete rule “%s”', '%s: words to link', 'digispot-ai'), rule.phrase)}>
                  <Trash2 />
                </Button>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  );
};

/** Words + target page picker. */
function RuleForm({ onSaved, onError }: { onSaved: (rule: AutoLinkRule) => void; onError: (message: string) => void }) {
  const [phrase, setPhrase] = useState('');
  const [query, setQuery] = useState('');
  const [target, setTarget] = useState<LinkTarget | null>(null);
  const [options, setOptions] = useState<LinkTarget[]>([]);
  const [open, setOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const timer = useRef<number | undefined>(undefined);

  useEffect(() => {
    if (!open) return;
    window.clearTimeout(timer.current);
    timer.current = window.setTimeout(() => {
      searchLinkTargets(query)
        .then(setOptions)
        .catch(() => setOptions([]));
    }, 250);
    return () => window.clearTimeout(timer.current);
  }, [query, open]);

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!phrase.trim() || !target) return;
    setSaving(true);
    try {
      const rule = await saveAutoLinkRule({ phrase: phrase.trim(), target_post_id: target.id });
      onSaved(rule);
      setPhrase('');
      setQuery('');
      setTarget(null);
    } catch (err) {
      onError(toUserApiMessage(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <form onSubmit={submit} className="grid gap-2 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
      <label className="block text-xs font-medium text-gray-700">
        {__('Words to link', 'digispot-ai')}
        <input className={`${inputClass} mt-1`} value={phrase} maxLength={191} placeholder={__('e.g. teeth whitening', 'digispot-ai')} onChange={(e) => setPhrase(e.target.value)} />
      </label>
      <div className="relative">
        <label className="block text-xs font-medium text-gray-700">
          {__('Link to', 'digispot-ai')}
          <input
            className={`${inputClass} mt-1`}
            value={target ? target.title : query}
            placeholder={__('Search your pages', 'digispot-ai')}
            onFocus={() => setOpen(true)}
            onBlur={() => window.setTimeout(() => setOpen(false), 150)}
            onChange={(e) => {
              setTarget(null);
              setQuery(e.target.value);
              setOpen(true);
            }}
            role="combobox"
            aria-expanded={open}
            aria-autocomplete="list"
          />
        </label>
        {open && options.length > 0 && (
          <ul className="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-md border border-gray-200 bg-white py-1 shadow-sm" role="listbox">
            {options.map((o) => (
              <li key={o.id} role="option" aria-selected={target?.id === o.id}>
                <button
                  type="button"
                  className="block w-full px-2.5 py-1.5 text-left text-sm hover:bg-gray-50"
                  onMouseDown={(e) => e.preventDefault()}
                  onClick={() => {
                    setTarget(o);
                    setOpen(false);
                  }}
                >
                  <span className="block truncate text-gray-900">{o.title}</span>
                  <span className="block truncate text-3xs text-gray-500">{o.url.replace(/^https?:\/\/[^/]+/, '') || '/'}</span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </div>
      <Button type="submit" size="sm" disabled={saving || !phrase.trim() || !target}>
        {saving ? __('Adding…', 'digispot-ai') : __('Add rule', 'digispot-ai')}
      </Button>
    </form>
  );
}

function Header() {
  return (
    <PageHeader
      title={__('Auto links', 'digispot-ai')}
      description={__('Link chosen words to the right page everywhere they appear, without editing your content.', 'digispot-ai')}
      icon={<Link2 size={16} />}
    />
  );
}

export default AutoLinks;
