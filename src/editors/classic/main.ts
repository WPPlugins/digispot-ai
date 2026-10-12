/**
 * Live score for the Classic editor metabox (class-seo-metabox.php). Shares
 * src/lib/live-score/ with the Gutenberg bundle — same client, same
 * instant-hint rules, same POST /seo-audit/preview contract. Plain jQuery:
 * no React needed for reading form fields and patching a few DOM nodes.
 */
import { createLiveScoreClient, reconcileSavedScore } from '../../lib/live-score/client';
import { evaluateInstantHints } from '../../lib/live-score/instantRules';
import type { DraftSnapshot } from '../../lib/live-score/instantRules';
import { collectAcfFields } from '../../lib/live-score/acf';
import { scoreColor } from '../../lib/live-score/colors';
import type { LivePreviewIssue, LivePreviewResponse, LiveScorePayload, LiveScoreBootstrap, LiveScoreState, InstantHint } from '../../lib/live-score/types';
import { packLabel, packOfIssue, sortPackIds } from '../../lib/audit-packs';
import { __, _x, sprintf } from '@wordpress/i18n';

declare const window: any;

const CHIP_COLORS: Record<string, { bg: string; fg: string }> = {
    good: { bg: '#edfaef', fg: '#00450c' },
    warn: { bg: '#fcf9e8', fg: '#674e00' },
    muted: { bg: '#f1f5f9', fg: '#64748b' },
    bad: { bg: '#fcf0f1', fg: '#8a1f28' },
};

function escapeHtml(s: string): string {
    const div = document.createElement('div');
    div.textContent = s;
    return div.innerHTML;
}

function countWords(html: string): number {
    const text = String(html || '').replace(/<[^>]+>/g, ' ');
    return text.trim().length ? text.trim().split(/\s+/).length : 0;
}

function firstParagraph(html: string): string {
    const m = String(html || '').match(/<p[^>]*>(.*?)<\/p>/is);
    return m ? m[1].replace(/<[^>]+>/g, ' ').trim() : '';
}

function boot() {
    const bootstrap: LiveScoreBootstrap | undefined = window.digispotLiveScore;
    const $ = window.jQuery;
    if (!bootstrap || !bootstrap.enabled || !$) return;

    $(function () {
        init(bootstrap, $);
    });
}

function getContent($: any): string {
    const tinymce = window.tinymce;
    if (tinymce) {
        const ed = tinymce.get('content');
        if (ed && typeof ed.isHidden === 'function' && !ed.isHidden()) {
            return ed.getContent();
        }
    }
    return $('#content').val() || '';
}

function getSlug($: any): string {
    const explicit = $('#post_name').val();
    if (explicit) return explicit;
    const editable = $('#editable-post-name-full').text();
    return editable ? editable.trim() : '';
}

function buildPayload(bootstrap: LiveScoreBootstrap, $: any): LiveScorePayload {
    const checkedMode = $('input[name="digispot_schema_mode"]:checked').val();
    return {
        post_id: bootstrap.postId,
        title: $('#title').val() || '',
        content: getContent($),
        excerpt: $('#excerpt').val() || '',
        slug: getSlug($),
        status: $('#original_post_status').val() || $('#post_status').val() || '',
        featured_media: parseInt($('#_thumbnail_id').val() || '0', 10) || 0,
        meta: {
            _digispot_meta_title: $('#digispot_meta_title').val() || '',
            _digispot_meta_description: $('#digispot_meta_description').val() || '',
            _digispot_focus_keyword: $('#digispot_focus_keyword').val() || '',
            _digispot_canonical_url: $('#digispot_canonical_url').val() || '',
            _digispot_meta_robots: $('#digispot_meta_robots').val() || 'index,follow',
        },
        schema: {
            schema_mode: checkedMode || 'site_and_page',
            schema_type: $('#digispot_schema_type').val() || '',
            auto_generate: $('#digispot_auto_generate_schema').is(':checked'),
            page_level_schema: $('#digispot_schema_markup').val() || '',
        },
        acf: collectAcfFields(),
    };
}

function renderIssueRow(issue: LivePreviewIssue): string {
    const color = issue.severity === 'critical' ? '#d63638' : issue.severity === 'warning' ? '#dba617' : issue.severity === 'success' ? '#00a32a' : '#2271b1';
    const badgeBg = issue.severity === 'critical' ? '#fcf0f1' : issue.severity === 'warning' ? '#fcf9e8' : '#f1f5f9';
    const name = issue.stored ? sprintf(_x('%s · after save', '%s: checker name', 'digispot-ai'), issue.checker_name) : issue.checker_name;
    return `
        <div class="issue-item" style="display: flex; align-items: start; gap: 12px; padding: 12px; background: white; border: 1px solid #dcdcde; border-radius: 6px; margin-bottom: 12px;">
            <div style="flex-shrink: 0;">
                <div style="width: 48px; height: 48px; border-radius: 50%; background: ${scoreColor(issue.score)}; display: flex; align-items: center; justify-content: center;">
                    <span style="font-size: 16px; font-weight: bold; color: white;">${issue.score}</span>
                </div>
            </div>
            <div style="flex: 1; min-width: 0;">
                <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
                    <h4 style="margin: 0; font-size: 14px; font-weight: 600; color: #1e1e1e;">${escapeHtml(name)}</h4>
                    <span style="display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 10px; font-weight: 600; text-transform: uppercase; background: ${badgeBg}; color: ${color};">${escapeHtml(issue.severity)}</span>
                </div>
                ${issue.message ? `<p style="margin: 0 0 6px 0; font-size: 13px; color: #374151;">${escapeHtml(issue.message)}</p>` : ''}
                ${issue.recommendation ? `<p style="margin: 0; font-size: 12px; color: #50575e; padding: 8px 12px; background: #f6f7f7; border-left: 3px solid #2271b1; border-radius: 4px;"><strong style="color: #1e1e1e;">Recommendation:</strong> ${escapeHtml(issue.recommendation)}</p>` : ''}
            </div>
        </div>`;
}

function renderIssuesList(result: LivePreviewResponse): string {
    const actionable = result.issues.filter((i) => i.severity !== 'success');
    const byPack: Record<string, LivePreviewIssue[]> = {};
    actionable.forEach((i) => {
        const pack = packOfIssue(i);
        byPack[pack] = byPack[pack] || [];
        byPack[pack].push(i);
    });

    let html = '';
    if (actionable.length === 0) {
        html = `<div style="text-align: center; padding: 40px 20px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 8px;">
            <span class="dashicons dashicons-yes-alt" style="font-size: 48px; color: #00a32a; margin-bottom: 12px;"></span>
            <h3 style="margin: 0 0 8px 0; color: #1e1e1e; font-size: 16px;">No issues found</h3>
        </div>`;
    } else {
        sortPackIds(Object.keys(byPack)).forEach((pack) => {
            html += `<div class="category-section" style="margin-bottom: 24px;">
                <h3 style="margin: 0 0 12px 0; padding-bottom: 8px; border-bottom: 2px solid #dcdcde; color: #1e1e1e; font-size: 15px;">${escapeHtml(packLabel(pack))}</h3>
                <div class="issues-list">${byPack[pack].map(renderIssueRow).join('')}</div>
            </div>`;
        });
    }

    if (result.pending_checkers.length > 0) {
        html += `<div style="padding: 8px 12px; font-size: 12px; color: #50575e; text-align: center;">${result.pending_checkers.length} check${result.pending_checkers.length === 1 ? '' : 's'} run on the live page after you save</div>`;
    }

    return html;
}

function init(bootstrap: LiveScoreBootstrap, $: any) {
    const client = createLiveScoreClient({
        postId: bootstrap.postId,
        restRoot: bootstrap.restRoot,
        nonce: bootstrap.nonce,
        debounceMs: bootstrap.debounceMs || 800,
    });

    let state: LiveScoreState = 'idle';
    let reconciling = false;

    function setChip(s: LiveScoreState) {
        const $chip = $('[data-live-chip]');
        const map: Record<string, [string, string]> = {
            checking: ['Checking…', 'muted'],
            live: ['Live', 'good'],
            saving: ['Saving…', 'muted'],
            saved: ['Saved', 'good'],
            error: [__('Couldn\'t check', 'digispot-ai'), 'bad'],
        };
        const entry = map[s];
        if (!entry) {
            $chip.hide();
            return;
        }
        const [label, tone] = entry;
        const colors = CHIP_COLORS[tone] || CHIP_COLORS.muted;
        $chip.text(label).css({ display: 'inline-block', background: colors.bg, color: colors.fg });
    }

    function renderResult(result: LivePreviewResponse) {
        $('[data-live-score]').text(result.overall_score);
        $('[data-live-circle]').css('background', scoreColor(result.overall_score));
        $('[data-live-grade]').text(result.grade.charAt(0).toUpperCase() + result.grade.slice(1)).css('color', scoreColor(result.overall_score));
        $('[data-live-top-issues]').html(
            result.overall_score !== result.saved_score && result.saved_score !== null
                ? `<p style="margin: 8px 0 0; font-size: 12px; color: #50575e;">Saved ${result.saved_score} → Live ${result.overall_score}</p>`
                : ''
        );
        $('[data-live-issues]').html(renderIssuesList(result));
    }

    function renderHints(hints: InstantHint[]) {
        const $hints = $('[data-live-hints]');
        $hints.empty();
        hints.slice(0, 4).forEach((h) => {
            const colors = CHIP_COLORS[h.tone] || CHIP_COLORS.muted;
            $hints.append(
                $('<span></span>')
                    .text(h.label)
                    .css({ fontSize: '10px', padding: '2px 6px', borderRadius: '8px', background: colors.bg, color: colors.fg })
            );
        });
    }

    client.subscribe((event) => {
        if (event.type === 'checking') {
            state = reconciling ? state : 'checking';
            setChip(state);
        } else if (event.type === 'result') {
            state = 'live';
            setChip(state);
            renderResult(event.data);
        } else if (event.type === 'error') {
            state = 'error';
            setChip(state);
        }
    });

    function schedule() {
        client.schedule(() => buildPayload(bootstrap, $));
    }

    function evaluateHints() {
        const content = getContent($);
        const snapshot: DraftSnapshot = {
            meta_title: $('#digispot_meta_title').val() || '',
            meta_description: $('#digispot_meta_description').val() || '',
            slug: getSlug($),
            first_paragraph: firstParagraph(content),
            content_words: countWords(content),
            post_type: bootstrap.postType,
        };
        renderHints(evaluateInstantHints(bootstrap.instantRules || [], snapshot, $('#digispot_focus_keyword').val() || ''));
    }

    const watchedFields = '#title, #excerpt, #digispot_meta_title, #digispot_meta_description, #digispot_focus_keyword, #digispot_canonical_url, #digispot_schema_type, #digispot_schema_markup';
    $(document).on('input change', watchedFields, () => {
        schedule();
        evaluateHints();
    });
    $(document).on('change', '#digispot_meta_robots, #digispot_auto_generate_schema', () => {
        schedule();
        evaluateHints();
    });
    $(document).on('change', 'input[name="digispot_schema_mode"]', schedule);
    $(document).on('input', '#content', () => {
        schedule();
        evaluateHints();
    });
    // TinyMCE (rich text mode).
    $(document).on('tinymce-editor-init', (_e: any, ed: any) => {
        if (ed && ed.id === 'content') {
            // TinyMCE loads after our first evaluateHints()/schedule() call, so
            // the very first read of #content (Visual mode's hidden textarea
            // isn't synced yet) sees '' — re-evaluate once the editor is ready.
            evaluateHints();
            schedule();
            ed.on('keyup change SetContent Undo Redo', () => {
                schedule();
                evaluateHints();
            });
        }
    });
    // Permalink slug editor.
    $(document).on('input change', '#post_name, #new-post-slug', () => {
        schedule();
        evaluateHints();
    });
    // Featured image: WP's AJAX set/remove finishes shortly after the click.
    $(document).on('click', '.set-post-thumbnail, #remove-post-thumbnail', () => setTimeout(schedule, 800));
    // ACF (when the plugin is active).
    $(document).on('change input', '.acf-field', schedule);
    if (window.acf && typeof window.acf.addAction === 'function') {
        window.acf.addAction('wysiwyg_tinymce_init', (ed: any) => {
            if (ed && typeof ed.on === 'function') ed.on('keyup change', schedule);
        });
    }

    // 'Re-check' button — was a full-page reload; now just forces a preview.
    $(document).on('click', '.digispot-refresh-score', (e: any) => {
        e.preventDefault();
        schedule();
    });

    // Save reconciliation: on submit, remember we're mid-save; on the next
    // load, poll for a fresher analysis instead of trusting the stale render.
    $('#post').on('submit', () => {
        try {
            window.sessionStorage.setItem('digispot_live_pending_save', String(bootstrap.postId));
        } catch { /* private browsing, etc. */ }
    });

    function reconcileFromSession() {
        let pendingPostId = '';
        try {
            pendingPostId = window.sessionStorage.getItem('digispot_live_pending_save') || '';
            window.sessionStorage.removeItem('digispot_live_pending_save');
        } catch { /* ignore */ }
        if (String(bootstrap.postId) !== pendingPostId) return;

        reconciling = true;
        state = 'saving';
        setChip(state);

        reconcileSavedScore({
            restRoot: bootstrap.restRoot,
            nonce: bootstrap.nonce,
            postId: bootstrap.postId,
            since: Date.now() - 60000, // grace window: this fires on the NEXT page load, not at save time
            onDone: (score) => {
                reconciling = false;
                state = 'saved';
                setChip(state);
                if (typeof score === 'number') {
                    $('[data-live-score]').text(score);
                    $('[data-live-circle]').css('background', scoreColor(score));
                }
            },
        });
    }

    reconcileFromSession();
    evaluateHints();
    if (!reconciling) schedule();
}

boot();
