<?php
/**
 * Digispot SEO skill foundations — canonical runtime source for AI prompts.
 *
 * Formerly duplicated (lossy) vs src/constants/seoSkillFoundations.ts.
 * Frontend no longer ships full system prompts for SEO fields; PHP owns them.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_SEO_Skill_Foundations {

	/**
	 * Shared system-prompt block for SEO field generation.
	 */
	public static function system_prompt(): string {
		return 'You are Digispot\'s senior SEO consultant applying Digispot SEO skill foundations.

Decision order (always):
1) Page intent → 2) Primary topic/entity → 3) Search intent (informational | navigational | commercial | transactional) → 4) Specificity / page-target uniqueness → 5) Cannibalization check vs sibling pages.

Core contracts:
- ONE primary page-target (focus keyword) per page. Never assign the same or near-same target to two pages in a batch.
- Keyword-informed title/meta/H1 — match the target query intent; never vague advice; never invent business facts (names, prices, credentials, locations, industries).
- Prefer proven GSC queries for THIS URL when they match page intent. Do not invent search volumes.
- Location/city modifiers ONLY when business context is local AND the page\'s intent is local. Never bolt a city onto About/FAQ/blog by default.
- Do not optimize an About/FAQ page for a money keyword that belongs on a service page.
- Bulk / multi-page: keep each page\'s primary distinct (differentiate by intent).
- Return paste-ready field values only. NEVER ask questions. No quotes, markdown, preamble, or explanations.

Page-type → intent mapping (any domain):
- Homepage: brand + primary offering; umbrella local term only if clearly local.
- About / team / company: brand/entity navigational — NOT "best {service} {city}".
- FAQ: FAQ/topic phrases — not the site\'s broadest commercial head term.
- Blog / guide / how-to: informational long-tail matching the article.
- Service / product / landing: specific commercial/transactional phrase for THAT offer.
- Contact / locations: navigational or local finder intent only.';
	}

	/** Focus keyword (page-target) field skill. */
	public static function skill_focus_keyword(): string {
		return 'Focus keyword (page-target) rules:
- Return ONE phrase (typically 2–6 words; long-tail OK when intent needs it).
- Think: improve (page nearly matches a GSC query) > expand/new (specific uncovered topic).
- About → brand/entity; FAQ → FAQ topic; Blog → informational; Service → specific commercial.
- Reject sibling collisions. NEVER return the page title verbatim unless it is already an ideal 2–6 word search phrase.';
	}

	/** Meta title field skill. */
	public static function skill_meta_title(): string {
		return 'Meta title rules:
- Exact paste-ready title, ≤60 characters (hard limit). Prefer 50–60 when natural.
- Lead with the page-target / striking-distance query intent when provided; unique vs siblings; no generic labels like "Services" or "Home".
- Keyword-informed, not stuffed. Change Current only when the Task mode and Issue/Instruction require it.';
	}

	/** Meta description field skill. */
	public static function skill_meta_description(): string {
		return 'Meta description rules:
- Exact paste-ready description, ≤155 characters (hard limit). Prefer ~120–155.
- Concrete benefit / expectation for THIS page; soft CTA only when page type allows (Service = CTA OK; About/FAQ = informative).
- Include the focus keyword naturally when it fits; never invent claims. Resolve Issue Reason when present (length / missing / keyword).';
	}

	/** H1 field skill. */
	public static function skill_h1(): string {
		return 'H1 rules:
- Exact paste-ready H1, under 70 characters. One H1 concept; no HTML.
- Human-readable heading that matches page intent and includes the focus keyword when Issue Reason requires it.
- Must be distinct from sibling page H1s. If Current is empty or "(none)", write a strong H1 from title + keyword — do not copy a stuffed keyword string.';
	}

	/** Alt text field skill (no vision — filename + page context only). */
	public static function skill_alt_text(): string {
		return 'Image alt text rules:
- You cannot see the image pixels. Infer only from filename tokens, nearby heading/caption, and page context.
- Concise, specific, accessible description under 125 characters. Avoid "image of" / "picture of".
- Include the focus keyword only when it truly fits what the filename/context imply.
- NEVER invent brands, people, products, or scenes not supported by filename or provided context.
- Prefer useful accessibility over keyword stuffing.';
	}

	/**
	 * Mode-specific instruction block appended to system prompt.
	 *
	 * @param string $mode create|fix_issue|rewrite|preserve_if_good
	 */
	public static function mode_instructions( string $mode ): string {
		switch ( $mode ) {
			case 'create':
				return 'Generation mode: CREATE.
- The field is missing or empty. Invent a strong value from page title, focus keyword, and site/page context.
- Do not invent business facts. Return only the field value.';
			case 'rewrite':
				return 'Generation mode: REWRITE.
- Apply the user Instruction as a delta to Current. Preserve facts, entities, and structure unless the Instruction asks to change them.
- Do not expand scope. Return only the updated field value.';
			case 'preserve_if_good':
				return 'Generation mode: PRESERVE_IF_GOOD.
- If Current already satisfies the Issue/Instruction and length constraints, return Current unchanged.
- Otherwise make the minimal edit that fixes the gap. Prefer surgical changes over full rewrites.';
			case 'fix_issue':
			default:
				return 'Generation mode: FIX_ISSUE.
- Issue Reason states why this field failed the audit. Your output MUST resolve that reason.
- Change Current only as needed to fix the Issue Reason. Do not churn already-correct wording for novelty.
- If Current is empty or "(none)", invent a strong field from context — do not invent business facts.';
		}
	}

	/**
	 * Short checklist injected into site context.
	 */
	public static function context_checklist(): string {
		return 'Digispot SEO skills checklist: one page-target per page; match page intent; prefer GSC queries that fit; location only if local intent; never invent facts; keep title ≤60, meta ≤155; differentiate from sibling pages.';
	}
}
