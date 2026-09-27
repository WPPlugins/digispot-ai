<?php
/**
 * Legacy AI action registry — thin compatibility shim over Digispot_Prompt_Registry.
 *
 * Prefer Digispot_Prompt_Builder / Digispot_AI_Manager::run() for new code.
 * Kept so callers that still use Digispot_AI_Actions::get() continue to work.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_AI_Actions {

	/**
	 * @return array<string, array{
	 *   label:string, system:string, max_chars:int,
	 *   build:callable(array):string, post?:callable(string):string
	 * }>
	 */
	public static function registry(): array {
		$out = array();
		foreach ( Digispot_Prompt_Registry::all() as $id => $def ) {
			$out[ $id ] = array(
				'label'     => $def['label'],
				'system'    => trim( $def['base_system'] . "\n\n" . $def['system_extra'] ),
				'max_chars' => (int) $def['max_chars'],
				'build'     => function ( array $c ) use ( $id ): string {
					$mode    = Digispot_Prompt_Registry::infer_mode( $c );
					$builder = new Digispot_Prompt_Builder();
					$built   = $builder->build( $id, $mode, $c, $c['post_id'] ?? null );
					if ( is_wp_error( $built ) ) {
						return '';
					}
					if ( ! empty( $built['skip_llm'] ) ) {
						return (string) ( $built['skip_value'] ?? '' );
					}
					return (string) $built['user'];
				},
			);
		}

		// Alias twitter_title → og_title shape for older callers.
		if ( isset( $out['og_title'] ) && ! isset( $out['twitter_title'] ) ) {
			$out['twitter_title'] = $out['og_title'];
			$out['twitter_title']['label'] = 'Twitter Title';
		}

		return $out;
	}

	public static function get( string $action_type ): ?array {
		$reg = self::registry();
		return $reg[ $action_type ] ?? null;
	}

	/** List for the UI (action types + labels). */
	public static function list(): array {
		$out = array();
		foreach ( self::registry() as $type => $def ) {
			$out[] = array( 'type' => $type, 'label' => $def['label'] );
		}
		return $out;
	}

	/** Enforce a length cap at a word boundary. */
	public static function cap( string $text, int $max_chars ): string {
		if ( $max_chars <= 0 || mb_strlen( $text ) <= $max_chars ) {
			return $text;
		}
		$trimmed = mb_substr( $text, 0, $max_chars );
		$space   = mb_strrpos( $trimmed, ' ' );
		if ( $space && $space > $max_chars * 0.6 ) {
			$trimmed = mb_substr( $trimmed, 0, $space );
		}
		return rtrim( $trimmed );
	}
}
