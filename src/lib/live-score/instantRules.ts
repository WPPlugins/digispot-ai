/**
 * Evaluates the server-declared instant-hint rules against a draft in the
 * browser. Zero-latency typing feedback without a second scoring engine —
 * thresholds come from PHP checker constants (instant_rule()); this file only
 * knows how to read three generic rule "kinds". It NEVER produces a score
 * (R9) — the gauge only ever shows a server number.
 */
import type { InstantHint, InstantRule } from './types';
import { __, _x, _nx, sprintf } from '@wordpress/i18n';

export interface DraftSnapshot {
    meta_title: string;
    meta_description: string;
    slug: string;
    first_paragraph: string;
    content_words: number;
    post_type: 'page' | 'post' | string;
}

function lengthBand(rule: InstantRule, value: string): InstantHint | null {
    if (!rule.bands) return null;
    const len = value.length;
    for (const [min, max, label] of rule.bands) {
        if (len >= min && (max === null || len <= max)) {
            const tone = label === 'good' ? 'good' : label === 'missing' ? 'muted' : 'warn';
            const fieldLabel = rule.field === 'meta_title' ? 'Title' : 'Description';
            return {
                id: rule.id,
                tone,
                label: len === 0 ? sprintf(_x('%s missing', '%s: field label', 'digispot-ai'), fieldLabel) : sprintf(_x('%1$s %2$s chars · %3$s', '%1$s: field label, %2$s: len, %3$s: label', 'digispot-ai'), fieldLabel, len, label),
            };
        }
    }
    return null;
}

function keywordIn(rule: InstantRule, snapshot: DraftSnapshot, keyword: string): InstantHint | null {
    if (!rule.targets || !keyword.trim()) return null;
    const needle = keyword.trim().toLowerCase();
    const hits = rule.targets.map((target) => {
        const haystack = String((snapshot as unknown as Record<string, unknown>)[target] ?? '').toLowerCase();
        return haystack.includes(needle);
    });
    const allGood = hits.every(Boolean);
    const anyGood = hits.some(Boolean);
    if (rule.id === 'url_structure') {
        return { id: rule.id, tone: anyGood ? 'good' : 'warn', label: anyGood ? __('Keyword in URL ✓', 'digispot-ai') : __('Keyword not in URL', 'digispot-ai') };
    }
    const targetLabel: Record<string, string> = { meta_title: 'title', meta_description: 'description', first_paragraph: 'intro' };
    const label = rule.targets
        .map((t, i) => `${targetLabel[t] || t} ${hits[i] ? '✓' : '✗'}`)
        .join(' · ');
    return { id: rule.id, tone: allGood ? 'good' : anyGood ? 'warn' : 'muted', label: sprintf(_x('Keyword in %s', '%s: label', 'digispot-ai'), label) };
}

function countBand(rule: InstantRule, snapshot: DraftSnapshot): InstantHint | null {
    if (!rule.bands_by_type) return null;
    const bands = rule.bands_by_type[snapshot.post_type] || rule.bands_by_type.post;
    if (!bands) return null;
    const [min, good, excellent] = bands;
    const words = snapshot.content_words;
    let tone: InstantHint['tone'] = 'warn';
    if (words >= excellent) tone = 'good';
    else if (words >= good) tone = 'good';
    else if (words === 0) tone = 'muted';
    else if (words < min) tone = 'warn';
    else tone = 'muted';
    return { id: rule.id, tone, label: sprintf(_nx('%s word', '%s words', words, '%s: words', 'digispot-ai'), words) };
}

/**
 * @param rules   Digispot_SEO_Analyzer::instant_rules() (bootstrapped once).
 * @param snapshot Current draft field values.
 * @param focusKeyword Current focus keyword (targets of keyword_in rules).
 */
export function evaluateInstantHints(
    rules: InstantRule[],
    snapshot: DraftSnapshot,
    focusKeyword: string
): InstantHint[] {
    const hints: InstantHint[] = [];
    for (const rule of rules) {
        let hint: InstantHint | null = null;
        if (rule.kind === 'length_band') {
            const value = rule.field === 'meta_title' ? snapshot.meta_title : snapshot.meta_description;
            hint = lengthBand(rule, value || '');
        } else if (rule.kind === 'keyword_in') {
            hint = keywordIn(rule, snapshot, focusKeyword);
        } else if (rule.kind === 'count_band') {
            hint = countBand(rule, snapshot);
        }
        if (hint) hints.push(hint);
    }
    return hints;
}
