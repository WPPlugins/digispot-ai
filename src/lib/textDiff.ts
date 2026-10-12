/**
 * Small line + word diff for reviewing a content rewrite: which lines
 * changed, and inside a changed line which words. Plain LCS over the part
 * that differs (common head and tail are trimmed first), capped so a huge
 * rewrite degrades to "whole block changed" instead of freezing the tab.
 */

export type DiffOp = { type: 'same' | 'del' | 'add'; text: string };

/** Max cells in one LCS table (lines × lines or words × words). */
const MAX_CELLS = 4_000_000;

function lcsOps(a: string[], b: string[]): DiffOp[] {
  let head = 0;
  while (head < a.length && head < b.length && a[head] === b[head]) head++;
  let tail = 0;
  while (tail < a.length - head && tail < b.length - head && a[a.length - 1 - tail] === b[b.length - 1 - tail]) tail++;

  const ops: DiffOp[] = a.slice(0, head).map((text) => ({ type: 'same', text }));
  const midA = a.slice(head, a.length - tail);
  const midB = b.slice(head, b.length - tail);
  const n = midA.length;
  const m = midB.length;

  if (n * m > MAX_CELLS) {
    midA.forEach((text) => ops.push({ type: 'del', text }));
    midB.forEach((text) => ops.push({ type: 'add', text }));
  } else if (n || m) {
    // dp[i][j] = LCS length of midA[i..] and midB[j..], flattened.
    const w = m + 1;
    const dp = new Uint32Array((n + 1) * w);
    for (let i = n - 1; i >= 0; i--) {
      for (let j = m - 1; j >= 0; j--) {
        dp[i * w + j] = midA[i] === midB[j] ? dp[(i + 1) * w + j + 1] + 1 : Math.max(dp[(i + 1) * w + j], dp[i * w + j + 1]);
      }
    }
    let i = 0;
    let j = 0;
    while (i < n && j < m) {
      if (midA[i] === midB[j]) {
        ops.push({ type: 'same', text: midA[i] });
        i++;
        j++;
      } else if (dp[(i + 1) * w + j] >= dp[i * w + j + 1]) {
        ops.push({ type: 'del', text: midA[i++] });
      } else {
        ops.push({ type: 'add', text: midB[j++] });
      }
    }
    while (i < n) ops.push({ type: 'del', text: midA[i++] });
    while (j < m) ops.push({ type: 'add', text: midB[j++] });
  }

  a.slice(a.length - tail).forEach((text) => ops.push({ type: 'same', text }));
  return ops;
}

/** Split HTML/text into lines, breaking after block-level closing tags too. */
export function toLines(text: string): string[] {
  return text
    .replace(/\r\n?/g, '\n')
    .replace(/(<\/(?:p|h[1-6]|li|ul|ol|div|figure|table|tr|blockquote|section)>)(?!\n)/gi, '$1\n')
    .split('\n')
    .map((l) => l.trimEnd())
    .filter((l) => l.trim() !== '');
}

export function diffLines(before: string, after: string): DiffOp[] {
  return lcsOps(toLines(before), toLines(after));
}

/** Word-level diff of two lines (whitespace kept as its own token). */
export function diffWords(before: string, after: string): DiffOp[] {
  const split = (s: string) => s.match(/\s+|[^\s]+/g) ?? [];
  const ops = lcsOps(split(before), split(after));
  // Merge runs so the renderer emits few spans.
  const merged: DiffOp[] = [];
  for (const op of ops) {
    const last = merged[merged.length - 1];
    if (last && last.type === op.type) last.text += op.text;
    else merged.push({ ...op });
  }
  return merged;
}

export type Hunk = { ops: DiffOp[]; skippedBefore: number };

/**
 * Changed regions with `context` unchanged lines around each; the unchanged
 * stretches between them are reported as a count.
 */
export function hunks(ops: DiffOp[], context = 1): Hunk[] {
  const keep = new Array(ops.length).fill(false);
  ops.forEach((op, i) => {
    if (op.type === 'same') return;
    for (let k = Math.max(0, i - context); k <= Math.min(ops.length - 1, i + context); k++) keep[k] = true;
  });
  const out: Hunk[] = [];
  let skipped = 0;
  let current: Hunk | null = null;
  ops.forEach((op, i) => {
    if (!keep[i]) {
      skipped++;
      current = null;
      return;
    }
    if (!current) {
      current = { ops: [], skippedBefore: skipped };
      out.push(current);
      skipped = 0;
    }
    current.ops.push(op);
  });
  return out;
}
