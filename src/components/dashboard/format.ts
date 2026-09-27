export function formatCompact(num: number | null | undefined): string {
  const n = Number(num) || 0;
  if (Math.abs(n) >= 1_000_000) return `${(n / 1_000_000).toFixed(1)}M`;
  if (Math.abs(n) >= 1_000) return `${(n / 1_000).toFixed(1)}K`;
  return n.toLocaleString();
}

export function formatPercent(num: number | null | undefined, digits = 1): string {
  return `${(Number(num) || 0).toFixed(digits)}%`;
}

export function formatPosition(num: number | null | undefined): string {
  const n = Number(num) || 0;
  return n > 0 ? n.toFixed(1) : '—';
}

export function percentChange(delta: number, current: number): number {
  if (!current) return 0;
  const previous = current - delta;
  if (previous === 0) return delta > 0 ? 100 : 0;
  return (delta / previous) * 100;
}

export function pathFromUrl(url: string): string {
  try {
    const u = new URL(url);
    return u.pathname || url;
  } catch {
    return url;
  }
}
