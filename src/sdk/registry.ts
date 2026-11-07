/**
 * Add-on registry: the store behind `window.digispotAi` (src/sdk/index.ts).
 *
 * A separate plugin (Digispot AI Pro) enqueues its own bundle after `digispot-ai-app`
 * and registers routes, section tabs and slot components here. The app reads the
 * registry while rendering (useAddonRegistry in ./hooks.ts), so anything registered
 * before the first paint is there on load and anything registered later re-renders.
 *
 * No React import: this file is also exercised by tests/js/addon-registry.test.mjs.
 */
import type { ComponentType } from 'react';
import type { AccessLevel } from '../lib/access';
import type { SectionTab } from '../components/SectionShell';

/** The primary sections of the admin app (src/constants/navigation.ts). */
export type SectionId =
  | 'dashboard'
  | 'seo-audit'
  | 'search-ai'
  | 'performance'
  | 'appearance'
  | 'technical'
  // 1.0.2 sections, merged into SEO Audit / Search Appearance in 1.0.3. Still accepted so an
  // older add-on keeps registering; their routes render without section chrome.
  | 'ai-seo'
  | 'content'
  | 'crawl-log'
  | 'ai-agent'
  | 'settings';

/** Route prefix of each section; an add-on route under a section is relative to it. */
export const SECTION_BASE: Record<SectionId, string> = {
  dashboard: '/',
  'seo-audit': '/seo-audit',
  'search-ai': '/search-ai',
  performance: '/performance',
  appearance: '/appearance',
  'ai-seo': '/ai-seo',
  content: '/content',
  technical: '/technical',
  'crawl-log': '/crawl-log',
  'ai-agent': '/ai-agent',
  settings: '/settings',
};

export interface AddonRoute {
  /** Absolute SPA path, e.g. '/content/rank-tracker'. */
  path: string;
  /**
   * Section whose tab strip hosts the page (the path must start with that section's
   * prefix). Omit for a standalone page without section chrome.
   */
  section?: SectionId;
  component: ComponentType<Record<string, never>>;
  /** Access level the page needs (src/lib/access.ts); omitted = everyone in the section. */
  need?: AccessLevel;
}

export interface AddonTab extends SectionTab {
  section: SectionId;
  /** Lower first among add-on tabs; add-on tabs follow the built-in ones. */
  order?: number;
}

export interface AddonSlotEntry {
  /** Slot name, e.g. 'dashboard.cards'. */
  name: string;
  component: ComponentType<Record<string, unknown>>;
  order?: number;
  /** Stable key for React. */
  id: string;
}

/** One extra column an add-on adds to a host table. `data` is what the extension's `useData` returned. */
export interface AddonColumn {
  key: string;
  label: string;
  align?: 'left' | 'right' | 'center';
  title?: string;
  render: (row: Record<string, unknown>, data: unknown) => unknown;
}

type TableRow = Record<string, unknown>;

/** What a bulk action can do to the host table once it has run. */
export interface AddonActionContext {
  /** What the extension's `useData` returned. */
  data: unknown;
  clearSelection: () => void;
  /** Reload the host table (rows and counts). */
  reload: () => void;
}

/** Props of an action's own dialog (`dialog`); the host mounts it while it is open. */
export interface AddonActionDialogProps {
  rows: TableRow[];
  data: unknown;
  onClose: () => void;
  /** The change is made: the host clears the selection, reloads and closes the dialog. */
  onDone: () => void;
}

/** A confirmation the host shows before an action runs. */
export interface AddonConfirm {
  title: string;
  message: string;
  details?: string[];
  confirmText: string;
  danger?: boolean;
}

/**
 * One button of a host table's selection bar (1.0.3, additive). It acts on the selected rows of
 * the current page. `run` resolves to an error message (shown in the bar) or nothing; `dialog`
 * opens the add-on's own dialog instead. `order` places it among the host's buttons (the host's
 * Delete sits at 100).
 */
export interface AddonTableAction {
  key: string;
  label: (rows: TableRow[], data: unknown) => string;
  /** Shown only when this answers true (default: whenever rows are selected). */
  when?: (rows: TableRow[], data: unknown) => boolean;
  /** Hover text. */
  title?: (rows: TableRow[], data: unknown) => string | undefined;
  disabled?: (rows: TableRow[], data: unknown) => boolean;
  /** Spends Digispot AI Cloud credits: the host shows the premium crown on the button. */
  premium?: boolean;
  order?: number;
  confirm?: (rows: TableRow[], data: unknown) => AddonConfirm | null;
  run?: (rows: TableRow[], ctx: AddonActionContext) => void | string | null | Promise<void | string | null>;
  dialog?: ComponentType<AddonActionDialogProps>;
}

/** Props of an add-on's row detail (`detail`): the host opens it when a row is clicked. */
export interface AddonRowDetailProps {
  row: TableRow;
  data: unknown;
  onClose: () => void;
  /** Something changed: the host reloads the table. */
  onChanged: () => void;
  /** The host's own remove (the row leaves the table); resolves to an error message or null. */
  remove: () => Promise<string | null>;
}

/**
 * What an add-on adds to a host table (e.g. 'keywords.tracked'): columns, and since 1.0.3 also
 * selection-bar actions, a status text beside them and a row detail. `useData` is a React hook
 * the host calls once per render with the visible rows, so the add-on loads its data in one
 * request; columns, actions, status and detail all receive what it returned.
 */
export interface AddonTableExtension {
  table: string;
  columns: AddonColumn[];
  useData?: (rows: ReadonlyArray<TableRow>) => unknown;
  /** Buttons of the selection bar. Registering any turns the table's selection column on. */
  actions?: AddonTableAction[];
  /** A short text at the end of the bar, e.g. "12 of 50 tracking slots". */
  status?: (data: unknown) => unknown;
  /** Opened when a row is clicked; the first extension (by order) with one wins. */
  detail?: ComponentType<AddonRowDetailProps>;
  /** An extra sentence for the host's Delete confirmation about these rows, or null. */
  deleteNote?: (rows: TableRow[], data: unknown) => string | null;
  order?: number;
  id: string;
}

/** Input of registerTableColumns / registerTableActions / registerRowDetail. */
export type AddonTableInput = Omit<AddonTableExtension, 'table' | 'id' | 'columns'> & { columns?: AddonColumn[] };

export interface RegistrySnapshot {
  routes: readonly AddonRoute[];
  tabs: readonly AddonTab[];
  slots: Readonly<Record<string, readonly AddonSlotEntry[]>>;
  tables: Readonly<Record<string, readonly AddonTableExtension[]>>;
}

type Listener = () => void;

const state: { routes: AddonRoute[]; tabs: AddonTab[]; slots: Record<string, AddonSlotEntry[]>; tables: Record<string, AddonTableExtension[]> } = {
  routes: [],
  tabs: [],
  slots: {},
  tables: {},
};
let snapshot: RegistrySnapshot = { routes: [], tabs: [], slots: {}, tables: {} };
const listeners = new Set<Listener>();
let nextId = 1;

function commit(): void {
  const slots: Record<string, AddonSlotEntry[]> = {};
  for (const [name, entries] of Object.entries(state.slots)) {
    slots[name] = [...entries].sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
  }
  const tables: Record<string, AddonTableExtension[]> = {};
  for (const [name, entries] of Object.entries(state.tables)) {
    tables[name] = [...entries].sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
  }
  snapshot = {
    routes: [...state.routes],
    tabs: [...state.tabs].sort((a, b) => (a.order ?? 0) - (b.order ?? 0)),
    slots,
    tables,
  };
  listeners.forEach((l) => l());
}

const normalizePath = (path: string): string => '/' + path.replace(/^\/+/, '').replace(/\/+$/, '');

function assertSectionPath(path: string, section: SectionId | undefined): void {
  if (!section || section === 'dashboard') return;
  const base = SECTION_BASE[section];
  if (path !== base && !path.startsWith(base + '/')) {
    // eslint-disable-next-line digispot-i18n/no-untranslated -- developer error for add-on authors
    throw new Error(`digispotAi: route "${path}" must start with "${base}" to sit in section "${section}"`);
  }
}

/** Add a page. Returns a function that removes it again. */
export function registerRoute(route: AddonRoute): () => void {
  const path = normalizePath(route.path);
  assertSectionPath(path, route.section);
  if (state.routes.some((r) => r.path === path)) {
    // eslint-disable-next-line digispot-i18n/no-untranslated -- developer error for add-on authors
    throw new Error(`digispotAi: route "${path}" is already registered`);
  }
  const entry = { ...route, path };
  state.routes.push(entry);
  commit();
  return () => {
    state.routes = state.routes.filter((r) => r !== entry);
    commit();
  };
}

/** Add a tab to a section's strip. Returns a function that removes it again. */
export function registerTab(tab: AddonTab): () => void {
  const path = normalizePath(tab.path);
  assertSectionPath(path, tab.section);
  const entry = { ...tab, path };
  state.tabs.push(entry);
  commit();
  return () => {
    state.tabs = state.tabs.filter((t) => t !== entry);
    commit();
  };
}

/** Render a component inside a named slot of the app. Returns a function that removes it. */
export function registerSlot(name: string, component: AddonSlotEntry['component'], order = 0): () => void {
  const entry: AddonSlotEntry = { name, component, order, id: `addon-slot-${nextId++}` };
  (state.slots[name] ??= []).push(entry);
  commit();
  return () => {
    state.slots[name] = (state.slots[name] ?? []).filter((e) => e !== entry);
    if (!state.slots[name].length) delete state.slots[name];
    commit();
  };
}

/**
 * Extend a host table: columns, and optionally selection-bar actions, a status text and a row
 * detail sharing one `useData`. Returns a function that removes the extension again.
 */
export function registerTableColumns(table: string, ext: AddonTableInput): () => void {
  const entry: AddonTableExtension = { ...ext, columns: ext.columns ?? [], table, id: `addon-table-${nextId++}` };
  (state.tables[table] ??= []).push(entry);
  commit();
  return () => {
    state.tables[table] = (state.tables[table] ?? []).filter((e) => e !== entry);
    if (!state.tables[table].length) delete state.tables[table];
    commit();
  };
}

/** Selection-bar actions only (no columns). Returns a function that removes them. */
export function registerTableActions(table: string, ext: Pick<AddonTableInput, 'actions' | 'status' | 'useData' | 'deleteNote' | 'order'>): () => void {
  return registerTableColumns(table, { ...ext, columns: [] });
}

/** A row detail only: opened when a row of `table` is clicked. Returns a function that removes it. */
export function registerRowDetail(table: string, detail: ComponentType<AddonRowDetailProps>, opts: Pick<AddonTableInput, 'useData' | 'order'> = {}): () => void {
  return registerTableColumns(table, { ...opts, columns: [], detail });
}

export function tableExtensions(table: string, snap: RegistrySnapshot = snapshot): readonly AddonTableExtension[] {
  return snap.tables[table] ?? [];
}

/** Every selection-bar action of a table with the extension it belongs to, by order (Delete = 100). */
export function tableActions(table: string, snap: RegistrySnapshot = snapshot): Array<AddonTableAction & { ext: string; id: string }> {
  return tableExtensions(table, snap)
    .flatMap((e) => (e.actions ?? []).map((a) => ({ ...a, ext: e.id, id: `${e.id}:${a.key}` })))
    .sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
}

/** Whether the table shows its selection column: some extension registered actions or a status. */
export function tableSelectable(table: string, snap: RegistrySnapshot = snapshot): boolean {
  return tableExtensions(table, snap).some((e) => (e.actions?.length ?? 0) > 0 || !!e.status);
}

/** The row detail a row click opens (first extension by order with one), or null. */
export function tableDetail(table: string, snap: RegistrySnapshot = snapshot): { ext: string; component: ComponentType<AddonRowDetailProps> } | null {
  const e = tableExtensions(table, snap).find((x) => !!x.detail);
  return e && e.detail ? { ext: e.id, component: e.detail } : null;
}

export function subscribe(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function getSnapshot(): RegistrySnapshot {
  return snapshot;
}

/** Routes hosted by `section` ('standalone' = routes with no section). */
export function routesFor(section: SectionId | 'standalone', snap: RegistrySnapshot = snapshot): AddonRoute[] {
  return snap.routes.filter((r) => (section === 'standalone' ? !r.section : r.section === section));
}

export function tabsFor(section: SectionId, snap: RegistrySnapshot = snapshot): AddonTab[] {
  return snap.tabs.filter((t) => t.section === section);
}

export function slotEntries(name: string, snap: RegistrySnapshot = snapshot): readonly AddonSlotEntry[] {
  return snap.slots[name] ?? [];
}

/** Path of a route relative to its section, as react-router nests it. */
export function relativePath(route: AddonRoute): string {
  if (!route.section || route.section === 'dashboard') return route.path;
  const base = SECTION_BASE[route.section];
  const rest = route.path.slice(base.length).replace(/^\//, '');
  return rest;
}

/** Tests only: forget everything. */
export function resetRegistry(): void {
  state.routes = [];
  state.tabs = [];
  state.slots = {};
  state.tables = {};
  commit();
}
