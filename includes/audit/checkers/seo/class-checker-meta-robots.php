<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Meta Robots Checker
 *
 * Prefers served <meta name="robots">. Digispot post meta is secondary.
 * Published noindex is critical only when confirmed on the rendered page.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Meta_Robots extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'meta_robots';
		$this->name     = __( 'Meta Robots', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 6;
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'set_robots' );
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';

		$source       = $this->source( $post_id );
		$html         = $this->get_rendered_page_html( $post_id );
		$rendered     = Digispot_Rendered_Meta::from_html( $html );
		$digispot     = $source->meta( '_digispot_meta_robots' );
		$post         = $source->post();
		$is_published = $post && 'publish' === $post->post_status;

		$meta_robots = $rendered['robots'];
		$source      = 'rendered';
		$confidence  = '' !== $html ? 'high' : 'low';

		if ( '' === $meta_robots && ! empty( $digispot ) ) {
			$meta_robots = $digispot;
			$source      = 'meta';
			$confidence  = 'low';
		}

		if ( empty( $meta_robots ) ) {
			if ( '' === $html ) {
				return $this->build_result(
					70,
					'info',
					__( 'Robots directives could not be verified on the live page', 'digispot-ai' ),
					__( 'No Digispot robots meta is set. Confirm the live page does not output noindex from another plugin or theme.', 'digispot-ai' ),
					array(
						'robots'     => '',
						'source'     => 'unverified',
						'is_noindex' => false,
					),
					'low'
				);
			}

			return $this->build_result(
				100,
				'success',
				__( 'No restrictive robots meta detected on the page', 'digispot-ai' ),
				'',
				array(
					'robots'      => 'index,follow (default assumed)',
					'is_noindex'  => false,
					'is_nofollow' => false,
					'source'      => $source,
				),
				$confidence
			);
		}

		$robots_lower = strtolower( $meta_robots );
		$is_noindex   = false !== strpos( $robots_lower, 'noindex' );
		$is_nofollow  = false !== strpos( $robots_lower, 'nofollow' );

		$score          = 100;
		$severity       = 'success';
		$message        = __( 'Meta robots configured correctly', 'digispot-ai' );
		$recommendation = '';

		if ( $is_noindex && $is_published ) {
			if ( 'rendered' === $source ) {
				$score          = 20;
				$severity       = 'critical';
				$message        = __( 'Published page is set to NOINDEX', 'digispot-ai' );
				$recommendation = __( 'Remove the noindex directive if you want this page in search results.', 'digispot-ai' );
			} else {
				$score          = 40;
				$severity       = 'warning';
				$confidence     = 'low';
				$message        = __( 'Digispot robots meta includes NOINDEX (not verified on live page)', 'digispot-ai' );
				$recommendation = __( 'Confirm the live HTML outputs noindex. If Digispot is not the emitter, check other SEO plugins.', 'digispot-ai' );
			}
		} elseif ( $is_nofollow && $is_published ) {
			$score          = 70;
			$severity       = 'warning';
			$message        = __( 'Meta robots includes NOFOLLOW', 'digispot-ai' );
			$recommendation = __( 'Consider removing nofollow unless you intentionally want crawlers not to follow links on this page.', 'digispot-ai' );
		} elseif ( $is_noindex && ! $is_published ) {
			$score    = 100;
			$severity = 'info';
			$message  = __( 'Page is set to NOINDEX (appropriate for non-published content)', 'digispot-ai' );
		}

		$result = $this->build_result(
			$score,
			$severity,
			$message,
			$recommendation,
			array(
				'robots'       => $meta_robots,
				'is_noindex'   => $is_noindex,
				'is_nofollow'  => $is_nofollow,
				'is_published' => $is_published,
				'source'       => $source,
			),
			$confidence
		);

		// Digispot-only published noindex must stay warning despite low confidence.
		if ( $is_noindex && $is_published && 'meta' === $source ) {
			$result['lock_severity'] = true;
		}

		return $result;
	}
}
