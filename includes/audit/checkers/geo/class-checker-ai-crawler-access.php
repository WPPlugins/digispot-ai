<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * AI Crawler Access Checker (1.0.1 site health, GEO pack)
 *
 * Whether the AI search crawlers (OAI-SearchBot, ChatGPT-User,
 * Claude-SearchBot, Claude-User, PerplexityBot) may fetch the site: blocked,
 * ChatGPT, Claude and Perplexity cannot cite it. Training crawlers (GPTBot,
 * ClaudeBot, Google-Extended, CCBot...) are left to the owner. Note
 * (R11): these are the crawler dictionary's own product/bot ids, not SEO
 * competitor names.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_AI_Crawler_Access extends Digispot_Checker_Base {

	const KNOWN_BOTS = array( 'OAI-SearchBot', 'ChatGPT-User', 'Claude-SearchBot', 'Claude-User', 'PerplexityBot' );

	public function __construct() {
		$this->id       = 'ai_crawler_access';
		$this->name     = __( 'AI Crawler Access', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 4;
	}

	public function pack() {
		return 'geo';
	}

	public function scope() {
		return 'site';
	}

	public function check( $post_id ) {
		$blocked = array();

		$access = function_exists( 'digispot_ai_crawler_access' ) ? digispot_ai_crawler_access() : null;
		if ( null !== $access ) {
			// Training crawlers are a content-licensing choice, not a visibility
			// problem: only blocked AI search crawlers count here.
			foreach ( $access['search'] as $c ) {
				if ( ! $c['allowed'] ) {
					$blocked[] = $c['name'];
				}
			}
		} else {
			require_once dirname( __DIR__, 2 ) . '/lib/class-site-probe.php';
			$is_preview = $this->source( $post_id )->is_preview();
			$probe      = $is_preview ? Digispot_Site_Probe::cached_only( 'robots_txt' ) : Digispot_Site_Probe::robots_txt();
			$body       = is_array( $probe ) ? (string) ( $probe['body'] ?? '' ) : '';

			foreach ( self::KNOWN_BOTS as $bot ) {
				if ( preg_match(
					'/User-agent:\s*' . preg_quote( $bot, '/' ) . '\s*\n(?:\s*\n)*Disallow:\s*\/\s*(?:\n|$)/i',
					$body
				) ) {
					$blocked[] = $bot;
				}
			}
		}

		if ( empty( $blocked ) ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'AI search crawlers can access this site', 'digispot-ai' ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'warning',
			'score'          => 55,
			'message'        => sprintf( /* translators: %s: blocked */ __( 'AI search crawlers blocked: %s', 'digispot-ai' ), implode( ', ', $blocked ) ),
			'recommendation' => __( 'Allow these crawlers in robots.txt if you want ChatGPT, Claude and Perplexity to cite and link your pages. Blocking training crawlers such as GPTBot or Google-Extended is a separate choice and does not affect this.', 'digispot-ai' ),
			'evidence'       => array( 'blocked' => $blocked ),
			'fix'            => array( 'label' => __( 'Open Robots.txt settings', 'digispot-ai' ), 'href' => '/technical/robots' ),
		) );
	}
}
