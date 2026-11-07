/**
 * `window.digispotAi`: the surface a separate plugin (Digispot AI Pro) uses to extend this
 * admin app without bundling its own React, router or UI kit. Installed once at startup
 * (src/main.tsx); an add-on bundle is enqueued after the `digispot-ai-app` handle and
 * calls `window.digispotAi.registerRoute/registerTab/registerSlot`. Breaking changes to
 * this shape bump DIGISPOT_AI_ADDON_API_VERSION. Documented in AGENTS.md › Add-on API.
 */
import * as React from 'react';
import * as ReactDOM from 'react-dom';
import * as jsxRuntime from 'react/jsx-runtime';
import * as ReactRouterDOM from 'react-router-dom';
import * as kit from './kit';
import { registerRoute, registerTab, registerSlot, registerTableColumns, registerTableActions, registerRowDetail, subscribe, getSnapshot } from './registry';
import { useAddonRegistry } from './hooks';
import {
  getApi, apiJson, apiSend, apiCall, apiResponse, readResponseJson,
} from '../api/getApi';
import { pluginRestUrl, getRestRoot, getAPIBase, getWpApiBase, getNonce, getDefaultHeaders } from '../api/apiConfig';
import { canAccess } from '../lib/access';
import { interpolate, valueLabel } from '../lib/i18n';
import { useAccess, loadAccess, invalidateAccess } from '../hooks/useAccess';
import { usePeriod } from '../context/PeriodContext';

type WpHooks = {
  doAction: (name: string, ...args: unknown[]) => void;
  addAction: (name: string, ns: string, cb: (...args: never[]) => void, priority?: number) => void;
  addFilter: (name: string, ns: string, cb: (...args: never[]) => unknown, priority?: number) => void;
  applyFilters: (name: string, value: unknown, ...args: unknown[]) => unknown;
};

export interface DigispotAiApi {
  apiVersion: number;
  version: string;
  addons: Record<string, string>;
  proUrl: string;
  proTeasers: boolean;
  registerRoute: typeof registerRoute;
  registerTab: typeof registerTab;
  registerSlot: typeof registerSlot;
  /** Extra columns in a host table ('keywords.tracked'). Added in 1.0.3 (API 1, additive). */
  registerTableColumns: typeof registerTableColumns;
  /** Selection-bar buttons and a status text for a host table. Added in 1.0.3 (API 1, additive). */
  registerTableActions: typeof registerTableActions;
  /** The dialog a row click opens in a host table. Added in 1.0.3 (API 1, additive). */
  registerRowDetail: typeof registerRowDetail;
  subscribe: typeof subscribe;
  getSnapshot: typeof getSnapshot;
  hooks: WpHooks | undefined;
  ui: {
    React: typeof React;
    ReactDOM: typeof ReactDOM;
    jsxRuntime: typeof jsxRuntime;
    ReactRouterDOM: typeof ReactRouterDOM;
    kit: typeof kit;
    api: {
      getApi: typeof getApi; apiJson: typeof apiJson; apiSend: typeof apiSend; apiCall: typeof apiCall;
      apiResponse: typeof apiResponse; readResponseJson: typeof readResponseJson;
      pluginRestUrl: typeof pluginRestUrl; getRestRoot: typeof getRestRoot; getAPIBase: typeof getAPIBase;
      getWpApiBase: typeof getWpApiBase; getNonce: typeof getNonce; getDefaultHeaders: typeof getDefaultHeaders;
    };
    access: { canAccess: typeof canAccess };
    i18n: { interpolate: typeof interpolate; valueLabel: typeof valueLabel };
    hooks: {
      useAccess: typeof useAccess; loadAccess: typeof loadAccess; invalidateAccess: typeof invalidateAccess;
      usePeriod: typeof usePeriod; useAddonRegistry: typeof useAddonRegistry;
    };
  };
}

declare global {
  interface Window {
    digispotAi?: DigispotAiApi;
  }
}

/** Sets `window.digispotAi` once (idempotent) and returns it. */
export function installAddonApi(): DigispotAiApi {
  if (window.digispotAi) return window.digispotAi;
  const data = window.digispotAiData;
  // wp-hooks is a script dependency of the app bundle (class-digispot-ai.php).
  const hooks = (window as unknown as { wp?: { hooks?: WpHooks } }).wp?.hooks;
  const api: DigispotAiApi = {
    apiVersion: data?.addonApi ?? 1,
    version: data?.version ?? '',
    addons: data?.addons ?? {},
    proUrl: data?.proUrl ?? '',
    proTeasers: !!data?.proTeasers,
    registerRoute, registerTab, registerSlot, registerTableColumns, registerTableActions, registerRowDetail, subscribe, getSnapshot,
    hooks,
    ui: {
      React, ReactDOM, jsxRuntime, ReactRouterDOM, kit,
      api: { getApi, apiJson, apiSend, apiCall, apiResponse, readResponseJson, pluginRestUrl, getRestRoot, getAPIBase, getWpApiBase, getNonce, getDefaultHeaders },
      access: { canAccess },
      i18n: { interpolate, valueLabel },
      hooks: { useAccess, loadAccess, invalidateAccess, usePeriod, useAddonRegistry },
    },
  };
  window.digispotAi = api;
  try {
    hooks?.doAction('digispotAi.ready', api);
  } catch (e) {
    // @wordpress/hooks runners have no catch: one bad add-on handler must not stop the app mounting.
    console.error('digispotAi: add-on failed during digispotAi.ready', e);
  }
  return api;
}
