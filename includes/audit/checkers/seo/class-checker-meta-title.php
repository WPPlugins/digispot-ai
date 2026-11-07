<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Meta Title Checker
 *
 * Checks the served <title> length and optional focus-keyword presence.
 * Length bands are soft guidance — Google may rewrite titles.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Meta_Title extends Digispot_Checker_Base {

	// Length bands (characters). Shared with instant_rule() so the browser's
	// typing hint and the server score never disagree.
	const OPTIMAL_MIN = 50;
	const OPTIMAL_MAX = 60;
	const MAX_LENGTH  = 70;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'meta_title';
		$this->name     = __( 'Meta Title', 'digispot-ai' );
		$this->category = 'meta';
		$this->weight   = 10;
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'set_post_meta' );
	}

	/**
	 * @return array
	 */
	public function instant_rule() {
		return array(
			'id'    => 'meta_title',
			'kind'  => 'length_band',
			'field' => 'meta_title',
			'bands' => array(
				array( 0, 0, 'missing' ),
				array( 1, self::OPTIMAL_MIN - 1, 'short' ),
				array( self::OPTIMAL_MIN, self::OPTIMAL_MAX, 'good' ),
				array( self::OPTIMAL_MAX + 1, self::MAX_LENGTH, 'a bit long' ),
				array( self::MAX_LENGTH + 1, null, 'long' ),
			),
		);
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-rendered-meta.php';

		$html       = $this->get_rendered_page_html( $post_id );
		$rendered   = Digispot_Rendered_Meta::from_html( $html );
		$meta_title = $rendered['title'];
		$source     = 'rendered';
		$confidence = 'high';

		// Never invent success from post_title / Digispot meta when the page could
		// not be fetched or has no served <title>.
		if ( '' === $meta_title ) {
			$configured = $this->source( $post_id )->meta( '_digispot_meta_title' );
			$confidence = 'low';
			$source     = '' !== $html ? 'rendered-missing' : 'meta';

			if ( '' === trim( (string) $configured ) ) {
				return $this->finding( array(
					'severity'       => 'info',
					'score'          => 0,
					'impact'         => 'high',
					'confidence'     => $confidence,
					'message'        => __( 'Meta title is missing on the served page', 'digispot-ai' ),
					'recommendation' => __( 'Add a unique, descriptive title (rough guide: 50–60 characters). Google may rewrite titles in search results.', 'digispot-ai' ),
					'evidence'       => array( 'length' => 0, 'source' => $source ),
				) );
			}

			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 50,
				'impact'         => 'high',
				'confidence'     => $confidence,
				'message'        => __( 'Title is configured in Digispot but could not be verified on the live page', 'digispot-ai' ),
				'recommendation' => __( 'Confirm the title appears in the served HTML (Google Rich Results / View Source). Length was not scored from post title fallbacks.', 'digispot-ai' ),
				'evidence'       => array(
					'length'      => mb_strlen( (string) $configured ),
					'source'      => $source,
					'configured'  => true,
				),
			) );
		}

		$conflicts = $this->detect_seo_plugin_conflicts();
		$owned_by  = ! empty( $conflicts ) ? implode( ', ', wp_list_pluck( $conflicts, 'name' ) ) : '';

		// The owner set a title in Digispot but the live page shows another one:
		// the theme hard-codes <title> or another plugin rewrites it.
		$override = $this->title_override_finding( $post_id, $meta_title, $conflicts );
		if ( null !== $override ) {
			return $override;
		}

		$focus_keyword = $this->get_focus_keyword( $post_id );
		$title_length  = mb_strlen( $meta_title );

		$optimal_min = self::OPTIMAL_MIN;
		$optimal_max = self::OPTIMAL_MAX;
		$max_length  = self::MAX_LENGTH;

		$score          = 100;
		$severity       = 'success';
		$message        = __( 'Meta title looks well optimized', 'digispot-ai' );
		$recommendation = '';

		if ( $title_length < $optimal_min ) {
			$score          = 70;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: title length */ __( 'Meta title is short (%s characters)', 'digispot-ai' ), $title_length );
			$recommendation = sprintf( /* translators: 1: optimal min, 2: optimal max */ __( 'Consider closer to %1$s–%2$s characters if you want to use more of the SERP space. Short titles are not an SEO error.', 'digispot-ai' ), $optimal_min, $optimal_max );
		} elseif ( $title_length > $max_length ) {
			$score          = 60;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: title length */ __( 'Meta title is long (%s characters)', 'digispot-ai' ), $title_length );
			$recommendation = sprintf( /* translators: 1: optimal min, 2: optimal max */ __( 'Consider shortening toward %1$s–%2$s characters. Google may truncate longer titles.', 'digispot-ai' ), $optimal_min, $optimal_max );
		} elseif ( $title_length > $optimal_max ) {
			$score          = 85;
			$severity       = 'info';
			$message        = sprintf( /* translators: %s: title length */ __( 'Meta title length is acceptable (%s characters)', 'digispot-ai' ), $title_length );
			$recommendation = sprintf( /* translators: 1: optimal min, 2: optimal max */ __( 'Optional: keep around %1$s–%2$s characters.', 'digispot-ai' ), $optimal_min, $optimal_max );
		}

		$has_keyword = false;
		if ( ! empty( $focus_keyword ) ) {
			$has_keyword = $this->keyword_in_text( $focus_keyword, $meta_title );
			if ( ! $has_keyword ) {
				// Keyword miss is a soft recommendation only — do not raise severity.
				$recommendation = trim(
					$recommendation . ' ' . sprintf( /* translators: %s: focus keyword */ __( 'Consider including your focus keyword "%s" in the title when it reads naturally.', 'digispot-ai' ), esc_html( $focus_keyword ) )
				);
			} else {
				$keyword_position = stripos( $meta_title, $focus_keyword );
				if ( 0 === $keyword_position ) {
					$score = min( 100, $score + 5 );
				}
			}
		}

		$evidence = array(
			'length'  => $title_length,
			'optimal' => '50-60',
			'keyword' => $has_keyword ? 'present' : ( $focus_keyword ? 'missing' : 'n/a' ),
			'source'  => $source,
		);
		if ( '' !== $owned_by ) {
			$evidence['owned_by'] = $owned_by;
		}

		return $this->finding( array(
			'severity'       => $severity,
			'score'          => $score,
			'impact'         => 'high',
			'confidence'     => $confidence,
			'message'        => $message,
			'recommendation' => trim( $recommendation ),
			'evidence'       => $evidence,
		) );
	}

	/**
	 * Warning when the served <title> differs from the Digispot title, with a
	 * one-click fix (Title rewrite) when the theme hard-codes its title.
	 *
	 * @param int    $post_id    Post ID.
	 * @param string $rendered   Title on the live page.
	 * @param array  $conflicts  Other SEO plugins detected.
	 * @return array|null Finding, or null when titles match / not ours to judge.
	 */
	private function title_override_finding( $post_id, $rendered, array $conflicts ) {
		$configured = trim( (string) $this->source( $post_id )->meta( '_digispot_meta_title' ) );
		if ( '' === $configured || ! empty( $conflicts ) ) {
			return null;
		}
		if ( ! class_exists( 'Digispot_Head_Manager' ) || ! Digispot_Head_Manager::owns_head() || ! class_exists( 'Digispot_Theme_Compat' ) ) {
			return null;
		}
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/fix-engine/class-live-verifier.php';
		if ( Digispot_Live_Verifier::normalize( 'title', $configured ) === Digispot_Live_Verifier::normalize( 'title', (string) $rendered ) ) {
			return null;
		}

		$recommended = Digispot_Theme_Compat::title_rewrite_recommended();
		$enabled     = Digispot_Theme_Compat::title_rewrite_enabled();
		if ( $recommended && ! $enabled ) {
			$recommendation = __( 'Your theme writes its own page title. Turn on Title rewrite (Search Appearance → Site & schema → Theme & Cache) so your Digispot title is used.', 'digispot-ai' );
		} elseif ( $enabled ) {
			$recommendation = __( 'Title rewrite is on, but another plugin changes the page before Digispot can. Check your theme and plugin SEO options.', 'digispot-ai' );
		} else {
			$recommendation = __( 'Another plugin or your theme changes the title after Digispot. Check its SEO options.', 'digispot-ai' );
		}

		$result = $this->finding( array(
			'severity'       => 'warning',
			'score'          => 40,
			'impact'         => 'high',
			'confidence'     => 'high',
			'message'        => __( 'Your theme is showing a different title than the one you set', 'digispot-ai' ),
			'recommendation' => $recommendation,
			'evidence'       => array(
				'configured'      => $configured,
				'rendered'        => (string) $rendered,
				'source'          => 'rendered',
				'fix'             => ( $recommended && ! $enabled ) ? 'enable_title_rewrite' : null,
				'theme_title_tag' => (bool) current_theme_supports( 'title-tag' ),
			),
		) );
		$result['lock_severity'] = true;
		return $result;
	}
}
