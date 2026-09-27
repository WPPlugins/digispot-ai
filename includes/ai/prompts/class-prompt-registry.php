<?php
/**
 * Canonical AI prompt registry (action definitions).
 *
 * Template IDs from the frontend (hyphenated) map to action_ids (underscored).
 * Digispot managed API expects verbatim action_type codes where applicable.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Prompt_Registry {

	const MODES = array( 'create', 'fix_issue', 'rewrite', 'preserve_if_good' );

	/**
	 * Map frontend template_id → registry action_id.
	 *
	 * @var array<string, string>
	 */
	private static $template_map = array(
		'meta-title'             => 'meta_title',
		'meta-description'       => 'meta_description',
		'h1-tag'                 => 'h1',
		'focus-keyword'          => 'focus_keyword',
		'og-title'               => 'og_title',
		'og-description'         => 'og_description',
		'alt-text'               => 'alt_text',
		'content-rephrase'       => 'content_rephrase',
		'content-expand'         => 'content_expand',
		'slug-optimization'      => 'slug_optimization',
		'bulk-meta-title'        => 'meta_title',
		'bulk-meta-description'  => 'meta_description',
		// schema-markup intentionally not registered for LLM JSON-LD;
		// Schema AI filler owns structured data extraction.
	);

	/**
	 * @return array<string, array{
	 *   label:string,
	 *   provider_action:string,
	 *   max_chars:int,
	 *   max_tokens:int,
	 *   temperature:float,
	 *   response_format:string,
	 *   system_extra:string,
	 *   field_label:string
	 * }>
	 */
	public static function all(): array {
		$seo = Digispot_SEO_Skill_Foundations::system_prompt();

		return array(
			'meta_title' => array(
				'label'            => 'Meta Title',
				'provider_action'  => 'meta_title',
				'max_chars'        => 60,
				'max_tokens'       => 120,
				'temperature'      => 0.55,
				'response_format'  => 'text',
				'system_extra'     => Digispot_SEO_Skill_Foundations::skill_meta_title(),
				'field_label'      => 'meta title',
				'base_system'      => $seo,
			),
			'meta_description' => array(
				'label'            => 'Meta Description',
				'provider_action'  => 'meta_description',
				'max_chars'        => 155,
				'max_tokens'       => 200,
				'temperature'      => 0.55,
				'response_format'  => 'text',
				'system_extra'     => Digispot_SEO_Skill_Foundations::skill_meta_description(),
				'field_label'      => 'meta description',
				'base_system'      => $seo,
			),
			'focus_keyword' => array(
				'label'            => 'Focus Keyword',
				'provider_action'  => 'focus_keyword',
				'max_chars'        => 80,
				'max_tokens'       => 80,
				'temperature'      => 0.4,
				'response_format'  => 'text',
				'system_extra'     => Digispot_SEO_Skill_Foundations::skill_focus_keyword(),
				'field_label'      => 'focus keyword',
				'base_system'      => $seo,
			),
			'h1' => array(
				'label'            => 'H1 Heading',
				'provider_action'  => 'h1',
				'max_chars'        => 70,
				'max_tokens'       => 100,
				'temperature'      => 0.5,
				'response_format'  => 'text',
				'system_extra'     => Digispot_SEO_Skill_Foundations::skill_h1(),
				'field_label'      => 'H1',
				'base_system'      => $seo,
			),
			'og_title' => array(
				'label'            => 'Social (OG) Title',
				'provider_action'  => 'og_title',
				'max_chars'        => 70,
				'max_tokens'       => 80,
				'temperature'      => 0.65,
				'response_format'  => 'text',
				'system_extra'     => 'Open Graph title: attention-grabbing, ~60–70 chars, can be slightly more casual than meta title. Return only the title.',
				'field_label'      => 'Open Graph title',
				'base_system'      => $seo,
			),
			'og_description' => array(
				'label'            => 'Social (OG) Description',
				'provider_action'  => 'custom',
				'max_chars'        => 200,
				'max_tokens'       => 120,
				'temperature'      => 0.65,
				'response_format'  => 'text',
				'system_extra'     => 'Open Graph description: engaging, ~200 chars, soft CTA when appropriate. Never invent facts. Return only the description.',
				'field_label'      => 'Open Graph description',
				'base_system'      => $seo,
			),
			'alt_text' => array(
				'label'            => 'Image Alt Text',
				'provider_action'  => 'custom',
				'max_chars'        => 125,
				'max_tokens'       => 60,
				'temperature'      => 0.45,
				'response_format'  => 'text',
				'system_extra'     => Digispot_SEO_Skill_Foundations::skill_alt_text(),
				'field_label'      => 'image alt text',
				'base_system'      => $seo,
			),
			'content_rephrase' => array(
				'label'            => 'Rephrase Content',
				'provider_action'  => 'custom',
				'max_chars'        => 0,
				'max_tokens'       => 500,
				'temperature'      => 0.7,
				'response_format'  => 'text',
				'system_extra'     => 'Rephrase to improve clarity and flow while keeping meaning, facts, and important keywords. Keep similar length. Return only the rephrased text.',
				'field_label'      => 'content',
				'base_system'      => 'You are Digispot\'s senior SEO content editor.',
			),
			'content_expand' => array(
				'label'            => 'Expand Content',
				'provider_action'  => 'custom',
				'max_chars'        => 0,
				'max_tokens'       => 1000,
				'temperature'      => 0.65,
				'response_format'  => 'text',
				'system_extra'     => 'Expand with relevant substance (not fluff). Maintain tone and topic. Naturally incorporate the focus keyword when provided. Return only the expanded text.',
				'field_label'      => 'content',
				'base_system'      => 'You are Digispot\'s senior SEO content editor.',
			),
			'slug_optimization' => array(
				'label'            => 'URL Slug',
				'provider_action'  => 'custom',
				'max_chars'        => 60,
				'max_tokens'       => 30,
				'temperature'      => 0.3,
				'response_format'  => 'text',
				'system_extra'     => 'URL slug: lowercase, hyphen-separated, 3–5 words, include focus keyword when it fits, drop stop words. Return only the slug.',
				'field_label'      => 'URL slug',
				'base_system'      => $seo,
			),
			'page_schema_fields' => array(
				'label'            => 'Page Schema Fields',
				'provider_action'  => 'page_schema_fields',
				'max_chars'        => 0,
				'max_tokens'       => 2000,
				'temperature'      => 0.2,
				'response_format'  => 'json',
				'system_extra'     => '',
				'field_label'      => 'schema fields',
				'base_system'      => 'You are a structured-data extractor. You read a web page and report only what the page itself states. You never invent facts, and you return a single JSON object with no markdown fences and no commentary.',
			),
			'content_analyze' => array(
				'label'            => 'Content Analysis',
				'provider_action'  => 'content_analyze',
				'max_chars'        => 0,
				'max_tokens'       => 2000,
				'temperature'      => 0.4,
				'response_format'  => 'text',
				'system_extra'     => 'Provide structured, actionable SEO analysis in clear bullet points.',
				'field_label'      => 'analysis',
				'base_system'      => 'You are Digispot\'s senior SEO consultant.',
			),
			'custom' => array(
				'label'            => 'Custom Prompt',
				'provider_action'  => 'custom',
				'max_chars'        => 0,
				'max_tokens'       => 2000,
				'temperature'      => 0.5,
				'response_format'  => 'text',
				'system_extra'     => '',
				'field_label'      => 'output',
				'base_system'      => 'You are Digispot\'s expert SEO assistant. Follow the instruction exactly and return only the requested output.',
			),
		);
	}

	public static function get( string $action_id ): ?array {
		$all = self::all();
		return $all[ $action_id ] ?? null;
	}

	public static function has( string $action_id ): bool {
		return null !== self::get( $action_id );
	}

	/**
	 * Resolve action_id from template_id and/or explicit action_type.
	 */
	public static function resolve_action_id( $template_id = null, $action_type = null ): string {
		if ( ! empty( $action_type ) && self::has( (string) $action_type ) ) {
			return (string) $action_type;
		}
		$tid = (string) $template_id;
		if ( '' !== $tid && isset( self::$template_map[ $tid ] ) ) {
			return self::$template_map[ $tid ];
		}
		if ( '' !== $tid && self::has( $tid ) ) {
			return $tid;
		}
		// Hyphen → underscore fallback.
		$normalized = str_replace( '-', '_', $tid );
		if ( self::has( $normalized ) ) {
			return $normalized;
		}
		return 'custom';
	}

	public static function normalize_mode( $mode ): string {
		$mode = is_string( $mode ) ? strtolower( trim( $mode ) ) : '';
		return in_array( $mode, self::MODES, true ) ? $mode : 'fix_issue';
	}

	/**
	 * Infer mode from variables when client omits generation_mode.
	 *
	 * @param array $vars
	 */
	public static function infer_mode( array $vars ): string {
		$instruction = trim( (string) ( $vars['userInstruction'] ?? $vars['user_instruction'] ?? '' ) );
		if ( '' !== $instruction ) {
			return 'rewrite';
		}
		$current = trim( (string) ( $vars['currentValue'] ?? $vars['current_value'] ?? '' ) );
		$empty   = ( '' === $current || '(none)' === strtolower( $current ) || '(no alt text)' === strtolower( $current ) );
		if ( $empty ) {
			return 'create';
		}
		$reason = strtolower( trim( (string) ( $vars['issueReason'] ?? $vars['issue_reason'] ?? '' ) ) );
		if ( '' === $reason || false !== strpos( $reason, 'improve_' ) || 'improve_field' === $reason ) {
			return 'preserve_if_good';
		}
		return 'fix_issue';
	}

	/** Whitelisted frontend template IDs (permission gate). */
	public static function allowed_template_ids(): array {
		return array_merge(
			array_keys( self::$template_map ),
			array( 'schema-markup' ) // legacy; prefer Schema AI filler for JSON-LD
		);
	}
}
