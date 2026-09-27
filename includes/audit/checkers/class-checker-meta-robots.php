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
		$this->name     = 'Meta Robots';
		$this->category = 'meta';
		$this->weight   = 6;
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__ ) . '/lib/class-rendered-meta.php';

		$html         = $this->get_rendered_page_html( $post_id );
		$rendered     = Digispot_Rendered_Meta::from_html( $html );
		$digispot     = get_post_meta( $post_id, '_digispot_meta_robots', true );
		$post         = get_post( $post_id );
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
					'Robots directives could not be verified on the live page',
					'No Digispot robots meta is set. Confirm the live page does not output noindex from another plugin or theme.',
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
				'No restrictive robots meta detected on the page',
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
		$message        = 'Meta robots configured correctly';
		$recommendation = '';

		if ( $is_noindex && $is_published ) {
			if ( 'rendered' === $source ) {
				$score          = 20;
				$severity       = 'critical';
				$message        = 'Published page is set to NOINDEX';
				$recommendation = 'Remove the noindex directive if you want this page in search results.';
			} else {
				$score          = 40;
				$severity       = 'warning';
				$confidence     = 'low';
				$message        = 'Digispot robots meta includes NOINDEX (not verified on live page)';
				$recommendation = 'Confirm the live HTML outputs noindex. If Digispot is not the emitter, check other SEO plugins.';
			}
		} elseif ( $is_nofollow && $is_published ) {
			$score          = 70;
			$severity       = 'warning';
			$message        = 'Meta robots includes NOFOLLOW';
			$recommendation = 'Consider removing nofollow unless you intentionally want crawlers not to follow links on this page.';
		} elseif ( $is_noindex && ! $is_published ) {
			$score    = 100;
			$severity = 'info';
			$message  = 'Page is set to NOINDEX (appropriate for non-published content)';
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
