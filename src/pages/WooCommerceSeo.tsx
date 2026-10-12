import React, { useCallback, useEffect, useState } from 'react';
import { Info, ShoppingBag } from 'lucide-react';
import { PageHeader } from '../components/ui/page-header';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../components/ui/card';
import { ToggleSwitch } from '../components/ui/toggle-switch';
import { ListSkeleton } from '../components/ui/skeleton';
import { EmptyState } from '../components/ui/empty-state';
import AppNotice from '../components/ui/app-notice';
import { AppSelect } from '../components/ui/app-select';
import { toUserApiMessage } from '../api/apiErrors';
import { getWooSettings, saveWooSettings, type WooSettings, type WooState } from '../api/woocommerceApi';
import { __, _x, sprintf } from '@wordpress/i18n';

const inputClass =
  'rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20 disabled:bg-gray-50 disabled:text-gray-400';

type NumberKey = 'return_days' | 'handling_min' | 'handling_max' | 'transit_min' | 'transit_max';

/**
 * Technical SEO → WooCommerce: short product/category URLs, what happens to
 * an unpublished product's URL, and the shipping/returns facts Google shows
 * on product results. Product schema itself is automatic.
 */
const WooCommerceSeo: React.FC = () => {
  const [state, setState] = useState<WooState | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [saveError, setSaveError] = useState<string | null>(null);
  const [draft, setDraft] = useState<Partial<Record<NumberKey | 'shipping_rate', string>>>({});

  const load = useCallback(async () => {
    setLoading(true);
    setLoadError(null);
    try {
      setState(await getWooSettings());
    } catch (e) {
      setLoadError(toUserApiMessage(e));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const save = async (patch: Partial<WooSettings>) => {
    if (!state) return;
    const previous = state;
    setSaveError(null);
    setState({ ...state, settings: { ...state.settings, ...patch } });
    try {
      setState(await saveWooSettings(patch));
      setDraft({});
    } catch (e) {
      setState(previous);
      setSaveError(toUserApiMessage(e));
    }
  };

  if (loading && !state) {
    return (
      <div className="space-y-4">
        <HeaderBlock />
        <ListSkeleton rows={5} />
      </div>
    );
  }

  if (loadError || !state) {
    return (
      <div className="space-y-4">
        <HeaderBlock />
        <AppNotice
          variant="error"
          title={__('Could not load WooCommerce settings', 'digispot-ai')}
          message={loadError || __('Something went wrong.', 'digispot-ai')}
          action={{ label: __('Retry', 'digispot-ai'), onClick: load }}
        />
      </div>
    );
  }

  if (!state.active) {
    return (
      <div className="space-y-4">
        <HeaderBlock />
        <Card>
          <EmptyState
            icon={<ShoppingBag size={36} />}
            title={__('WooCommerce is not active', 'digispot-ai')}
            description={__('Activate WooCommerce to get product schema, product social tags and store URL settings.', 'digispot-ai')}
          />
        </Card>
      </div>
    );
  }

  const s = state.settings;
  const store = state.store;
  const conflicts = store.conflicts || { products: [], categories: [] };

  const numberField = (key: NumberKey | 'shipping_rate', label: string, suffix?: string) => (
    <label className="flex flex-col gap-1 text-xs font-semibold text-gray-700">
      {label}
      <span className="flex items-center gap-1.5">
        <input
          type="number"
          min={0}
          step={key === 'shipping_rate' ? '0.01' : '1'}
          value={draft[key] ?? String(s[key])}
          onChange={(e) => setDraft({ ...draft, [key]: e.target.value })}
          onBlur={() => {
            const value = draft[key];
            if (value === undefined || value === String(s[key])) return;
            save({ [key]: key === 'shipping_rate' ? value : Number(value) } as Partial<WooSettings>);
          }}
          className={`${inputClass} w-24`}
        />
        {suffix && <span className="font-normal text-gray-500">{suffix}</span>}
      </span>
    </label>
  );

  return (
    <div className="space-y-4 max-w-4xl">
      <HeaderBlock />

      {saveError && (
        <AppNotice variant="error" title={__('Not saved', 'digispot-ai')} message={saveError} onDismiss={() => setSaveError(null)} />
      )}

      <AppNotice
        variant="info"
        message={__('Product pages get Product schema automatically: price, sale price, stock, GTIN, brand, customer reviews and every variation. WooCommerce\'s own product markup is replaced so Google sees one product, not two.', 'digispot-ai')}
      />

      {/* Short URLs */}
      <Card>
        <CardHeader>
          <CardTitle>{__('Shorter store URLs', 'digispot-ai')}</CardTitle>
          <CardDescription>{__('Off by default. Old links keep working with a permanent redirect.', 'digispot-ai')}</CardDescription>
        </CardHeader>
        <CardContent className="divide-y divide-gray-100">
          <ToggleSwitch
            id="woo-remove-product-base"
            label={sprintf(_x('Remove /%s/ from product links', '%s: product base', 'digispot-ai'), store.product_base || 'product')}
            description={
              store.can_remove_product_base
                ? __('Product pages move to example.com/product-name/.', 'digispot-ai')
                : __('Not available: your product permalink includes the category. Change it under Settings → Permalinks first.', 'digispot-ai')
            }
            checked={s.remove_product_base}
            disabled={!store.can_remove_product_base}
            onChange={(checked) => save({ remove_product_base: checked })}
          />
          <ToggleSwitch
            id="woo-remove-category-base"
            label={sprintf(_x('Remove /%s/ from product category links', '%s: category base', 'digispot-ai'), store.category_base || 'product-category')}
            description={__('Category pages move to example.com/category-name/.', 'digispot-ai')}
            checked={s.remove_category_base}
            onChange={(checked) => save({ remove_category_base: checked })}
          />
          {(conflicts.products.length > 0 || conflicts.categories.length > 0) && (
            <p className="flex items-start gap-1.5 pt-2 text-xs text-gray-600" data-testid="woo-conflicts">
              <Info size={13} className="mt-0.5 shrink-0 text-gray-400" aria-hidden />
              <span>
                {__('A page or post already uses these addresses, so it keeps them and the short link would not reach the product or category:', 'digispot-ai')}{' '}
                {[...conflicts.products, ...conflicts.categories].map((slug, i) => (
                  <span key={`${slug}-${i}`}>
                    {i > 0 && ', '}
                    <code className="rounded bg-gray-100 px-1 text-2xs">/{slug}/</code>
                  </span>
                ))}
              </span>
            </p>
          )}
        </CardContent>
      </Card>

      {/* Unpublished products */}
      <Card>
        <CardHeader>
          <CardTitle>{__('When a product is unpublished', 'digispot-ai')}</CardTitle>
          <CardDescription>
            {__('A product moved to draft or the trash leaves a dead link. Its category is usually the best place to send visitors.', 'digispot-ai')}
          </CardDescription>
        </CardHeader>
        <CardContent>
          <AppSelect
            aria-label={__('When a product is unpublished', 'digispot-ai')}
            value={s.unpublished_redirect}
            onChange={(v) => save({ unpublished_redirect: v as WooSettings['unpublished_redirect'] })}
            className="w-auto min-w-[18rem]"
            options={[
              { value: 'suggest', label: __('Suggest a redirect to its category (recommended)', 'digispot-ai') },
              { value: 'auto', label: __('Redirect to its category automatically', 'digispot-ai') },
              { value: 'off', label: __('Do nothing', 'digispot-ai') },
            ]}
          />
          <p className="mt-2 text-xs text-gray-500">
            {__('Suggestions appear on the Redirects tab. If the product is published again, the redirect is removed.', 'digispot-ai')}
          </p>
        </CardContent>
      </Card>

      {/* Shipping + returns */}
      <Card>
        <CardHeader>
          <CardTitle>{__('Shipping and returns in search results', 'digispot-ai')}</CardTitle>
          <CardDescription>
            {sprintf(
              _x('Google can show delivery cost, delivery time and return terms next to your products. Applies to shoppers in %s. Leave empty if you don\'t want to state them.', '%s: store country code', 'digispot-ai'),
              store.country || '—',
            )}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="flex flex-wrap gap-4">
            {numberField('shipping_rate', __('Standard shipping cost', 'digispot-ai'), store.currency)}
            {numberField('handling_min', __('Handling, from', 'digispot-ai'), __('days', 'digispot-ai'))}
            {numberField('handling_max', __('to', 'digispot-ai'), __('days', 'digispot-ai'))}
            {numberField('transit_min', __('Delivery, from', 'digispot-ai'), __('days', 'digispot-ai'))}
            {numberField('transit_max', __('to', 'digispot-ai'), __('days', 'digispot-ai'))}
          </div>
          <p className="text-2xs text-gray-500">{__('Enter 0 for free shipping. Clear the cost to stop showing shipping details.', 'digispot-ai')}</p>
          <div className="flex flex-wrap items-end gap-4 border-t border-gray-100 pt-4">
            <div className="flex flex-col gap-1 text-xs font-semibold text-gray-700">
              <span id="woo-return-policy-label">{__('Returns', 'digispot-ai')}</span>
              <AppSelect
                aria-labelledby="woo-return-policy-label"
                value={s.return_policy}
                onChange={(v) => save({ return_policy: v as WooSettings['return_policy'] })}
                className="w-auto min-w-[12rem] font-normal"
                options={[
                  { value: '', label: __('Not stated', 'digispot-ai') },
                  { value: 'finite', label: __('Within a number of days', 'digispot-ai') },
                  { value: 'unlimited', label: __('Any time', 'digispot-ai') },
                  { value: 'none', label: __('No returns', 'digispot-ai') },
                ]}
              />
            </div>
            {s.return_policy === 'finite' && numberField('return_days', __('Return window', 'digispot-ai'), __('days', 'digispot-ai'))}
            {(s.return_policy === 'finite' || s.return_policy === 'unlimited') && (
              <div className="flex flex-col gap-1 text-xs font-semibold text-gray-700">
                <span id="woo-return-fees-label">{__('Return shipping', 'digispot-ai')}</span>
                <AppSelect
                  aria-labelledby="woo-return-fees-label"
                  value={s.return_fees}
                  onChange={(v) => save({ return_fees: v as WooSettings['return_fees'] })}
                  className="w-auto min-w-[12rem] font-normal"
                  options={[
                    { value: 'free', label: __('Free for the customer', 'digispot-ai') },
                    { value: 'customer', label: __('Paid by the customer', 'digispot-ai') },
                  ]}
                />
              </div>
            )}
          </div>
        </CardContent>
      </Card>
    </div>
  );
};

function HeaderBlock() {
  return (
    <PageHeader
      title={__('WooCommerce', 'digispot-ai')}
      description={__('Store URLs, product redirects and the shipping and return facts Google shows on product results.', 'digispot-ai')}
      icon={<ShoppingBag size={16} />}
    />
  );
}

export default WooCommerceSeo;
