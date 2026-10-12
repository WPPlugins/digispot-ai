<?php
/**
 * Search guard: spam searches (very long terms, emoji, links) get a 404
 * without running the search query, so crawlers stop spending visits on
 * made-up result pages. Part of crawl cleanup; registered only when its
 * switch is on.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Search_Guard {

	/** @var self|null */
	private static $instance = null;

	/** @var array */
	private $settings = array();

	/** @var bool */
	private $blocked = false;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function register( array $settings ): void {
		$this->settings = $settings;
		add_action( 'pre_get_posts', array( $this, 'inspect' ) );
		add_action( 'template_redirect', array( $this, 'reject' ), 2 );
	}

	/** Short-circuit the main search query for spam terms. */
	public function inspect( $query ): void {
		if ( ! $query instanceof WP_Query || is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
			return;
		}
		if ( $this->is_spam( (string) $query->get( 's' ) ) ) {
			$query->set( 'post__in', array( 0 ) );
			$this->blocked = true;
		}
	}

	/** Blocked searches answer 404 so they drop out of crawls. */
	public function reject(): void {
		if ( ! $this->blocked ) {
			return;
		}
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
		Digispot_Crawl_Cleanup::instance()->count( 'search_blocked' );
	}

	public function is_spam( string $term ): bool {
		$term = trim( $term );
		if ( '' === $term ) {
			return false;
		}
		$max    = max( 20, (int) ( $this->settings['search_max_length'] ?? 100 ) );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $term, 'UTF-8' ) : strlen( $term );
		if ( $length > $max ) {
			return true;
		}
		if ( ! empty( $this->settings['search_block_emoji'] ) && preg_match( '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $term ) ) {
			return true;
		}
		if ( ! empty( $this->settings['search_block_links'] ) && preg_match( '#https?://|www\.|\.[a-z]{2,6}/#i', $term ) ) {
			return true;
		}
		return false;
	}
}
