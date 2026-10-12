/**
 * Per-viewer Site Graph conveniences in localStorage: view settings and
 * node positions (so a reload or rebuild does not reshuffle the map). Every
 * access is wrapped: private windows and blocked storage just fall back.
 */
const PREFIX = 'digispot-ai:site-graph:';
const MAX_POSITIONS = 4000;

function read<T>(key: string): T | null {
  try {
    const raw = window.localStorage.getItem(PREFIX + key);
    return raw ? (JSON.parse(raw) as T) : null;
  } catch {
    return null;
  }
}

function write(key: string, value: unknown) {
  try {
    window.localStorage.setItem(PREFIX + key, JSON.stringify(value));
  } catch {
    // Quota or blocked storage: the map just lays out again next time.
  }
}

export function readSettings<T extends object>(defaults: T): T {
  const saved = read<Partial<T>>('settings:v3');
  return saved && typeof saved === 'object' ? { ...defaults, ...saved } : defaults;
}

export function writeSettings(value: object) {
  write('settings:v3', value);
}

/** Positions are kept per view ("clusters" / "pages"), per site. */
// v3: separated community layout; older positions are dropped.
const posKey = (view: string) => `pos:v3:${window.location.host}:${view}`;

export function readPositions(view: string): Record<string, [number, number]> | null {
  const p = read<Record<string, [number, number]>>(posKey(view));
  if (!p || typeof p !== 'object') return null;
  for (const v of Object.values(p)) {
    if (!Array.isArray(v) || v.length !== 2 || !Number.isFinite(v[0]) || !Number.isFinite(v[1])) return null;
  }
  return p;
}

export function writePositions(view: string, positions: Record<string, [number, number]>) {
  const merged = { ...(readPositions(view) ?? {}), ...positions };
  const keys = Object.keys(merged);
  if (keys.length > MAX_POSITIONS) {
    for (const k of keys.slice(0, keys.length - MAX_POSITIONS)) delete merged[k];
  }
  write(posKey(view), merged);
}

export function clearPositions() {
  try {
    for (const view of ['clusters', 'pages']) window.localStorage.removeItem(PREFIX + posKey(view));
  } catch {
    // Nothing to clear.
  }
}
