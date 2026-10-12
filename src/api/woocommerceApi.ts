import { apiCall } from './getApi';

/** Store settings, option `digispot_woocommerce` (GET/POST /woocommerce/settings). */
export interface WooSettings {
  remove_product_base: boolean;
  remove_category_base: boolean;
  unpublished_redirect: 'suggest' | 'auto' | 'off';
  return_policy: '' | 'finite' | 'unlimited' | 'none';
  return_days: number;
  return_fees: 'free' | 'customer';
  shipping_rate: string;
  handling_min: number;
  handling_max: number;
  transit_min: number;
  transit_max: number;
}

export interface WooState {
  active: boolean;
  settings: WooSettings;
  store: {
    currency?: string;
    country?: string;
    product_base?: string;
    category_base?: string;
    can_remove_product_base?: boolean;
    conflicts?: { products: string[]; categories: string[] };
  };
}

export function getWooSettings(): Promise<WooState> {
  return apiCall('/woocommerce/settings');
}

export function saveWooSettings(patch: Partial<WooSettings>): Promise<WooState> {
  return apiCall('/woocommerce/settings', { method: 'POST', body: JSON.stringify(patch) });
}
