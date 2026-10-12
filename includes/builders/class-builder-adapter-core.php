<?php
/**
 * Core (plain WordPress editor) adapter.
 *
 * The fallback every post that no other adapter claims gets — always last in
 * Digispot_Builder_Registry::all() so a real builder gets first refusal.
 * set_h1()/patch_text() are the pre-adapters Gutenberg/Classic write paths,
 * moved verbatim from Digispot_Fix_Executor.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-builder-adapter-base.php';
require_once __DIR__ . '/class-block-heading-patcher.php';

class Digispot_Builder_Adapter_Core extends Digispot_Builder_Adapter_Base {

	/**
	 * @return string
	 */
	public function id(): string {
		return 'core';
	}

	/**
	 * @return string
	 */
	public function label(): string {
		return __( 'WordPress editor', 'digispot-ai' );
	}

	/**
	 * @return bool
	 */
	public function plugin_active(): bool {
		return true;
	}

	/**
	 * Always owns a post — this adapter is last in the registry's order, so
	 * it only ever gets asked once every real builder has said no.
	 *
	 * @param WP_Post $post
	 * @return bool
	 */
	public function owns_post( WP_Post $post ): bool {
		return true;
	}

	/**
	 * @return bool
	 */
	public function can_write(): bool {
		return true;
	}

	/**
	 * @return string
	 */
	public function readonly_reason(): string {
		return '';
	}

	/**
	 * Moved verbatim from Digispot_Fix_Executor::set_post_h1()'s non-Elementor
	 * branch (content-H1 patch/insert), falling through to the shared
	 * post_title path when the content has no H1 to patch or insert.
	 *
	 * @param int    $post_id
	 * @param string $text
	 * @param bool   $dry_run
	 * @return array
	 */
	public function set_h1( int $post_id, string $text, bool $dry_run ): array {
		$post  = get_post( $post_id );
		$text  = sanitize_text_field( $text );
		$error = self::guard_h1_input( $post, $post_id, $text );
		if ( null !== $error ) {
			return $error;
		}

		$content     = (string) $post->post_content;
		$live_h1     = self::rendered_first_h1( $post_id );
		$new_content = null;
		$before      = null;
		$target      = '';
		$is_block    = function_exists( 'has_blocks' ) && has_blocks( $content );

		if ( $is_block ) {
			$found = Digispot_Block_Heading_Patcher::find_main_h1( $content );

			if ( null === $found ) {
				// No block's own markup has an <h1 at all — same as the classic case below.
				if ( '' === $live_h1 ) {
					$safe        = esc_html( $text );
					$class       = version_compare( get_bloginfo( 'version' ), '6.2', '>=' ) ? ' class="wp-block-heading"' : '';
					$new_content = "<!-- wp:heading {\"level\":1} -->\n<h1{$class}>{$safe}</h1>\n<!-- /wp:heading -->\n\n" . $content;
					$target      = 'gutenberg_heading_inserted';
				}
			} elseif ( is_string( $live_h1 ) && '' !== $live_h1 && self::normalize_heading( $live_h1 ) === self::normalize_heading( $found['text'] ) ) {
				switch ( $found['status'] ) {
					case 'ok':
						$safe     = esc_html( $text );
						$replaced = Digispot_Block_Heading_Patcher::replace_h1( $content, $found, $safe );
						if ( null === $replaced ) {
							return $this->unsupported_h1( $post_id, self::msg_unsafe() );
						}
						$new_content = $replaced;
						$before      = $found['text'];
						$target      = in_array( $found['block'], array( '', 'core/freeform', 'core/html', 'core/heading' ), true ) ? 'post_content_h1' : 'block_heading';
						break;
					case 'title_source':
						return self::set_post_title_h1( $post_id, $text, $dry_run );
					case 'dynamic':
						return $this->unsupported_h1( $post_id, self::msg_dynamic() );
					case 'unsafe':
					default:
						return $this->unsupported_h1( $post_id, self::msg_unsafe() );
				}
			}
			// Text doesn't match the live H1 (or no block-level H1 and the live page has one) — fall through to post_title below.
		} else {
			$content_h1 = preg_match( '/<h1\b[^>]*>(.*?)<\/h1>/is', $content, $m ) ? $m[1] : null;

			if ( null !== $content_h1 ) {
				// Only edit the content H1 when it is the page's main H1 (theme does not render its own first).
				if ( is_string( $live_h1 ) && '' !== $live_h1 && self::normalize_heading( $live_h1 ) === self::normalize_heading( $content_h1 ) ) {
					$before      = trim( html_entity_decode( wp_strip_all_tags( $content_h1 ), ENT_QUOTES, 'UTF-8' ) );
					$safe        = esc_html( $text );
					$new_content = preg_replace_callback(
						'/(<h1\b[^>]*>)(.*?)(<\/h1>)/is',
						static function ( $mm ) use ( $safe ) {
							return $mm[1] . $safe . $mm[3];
						},
						$content,
						1
					);
					$target = 'post_content_h1';
				}
			} elseif ( '' === $live_h1 ) {
				// Live page confirmed to have no H1 — insert one at the top of the content.
				$safe        = esc_html( $text );
				$new_content = '<h1>' . $safe . '</h1>' . "\n\n" . $content;
				$target      = 'post_content_h1_inserted';
			}
		}

		if ( is_string( $new_content ) ) {
			if ( ! $dry_run ) {
				wp_save_post_revision( $post_id );
				$updated = wp_update_post(
					array(
						'ID'           => $post_id,
						'post_content' => wp_slash( $new_content ),
						'post_title'   => wp_slash( $text ),
					),
					true
				);
				if ( is_wp_error( $updated ) ) {
					return array(
						'status'  => 'failed',
						'message' => $updated->get_error_message(),
						'post_id' => $post_id,
						'before'  => $before,
						'after'   => null,
						'target'  => $target,
					);
				}
			}
			return array(
				'status'  => 'applied',
				'message' => sprintf( '%s content H1 on post %d (%s).', $dry_run ? 'Would update' : 'Updated', $post_id, $target ),
				'post_id' => $post_id,
				'before'  => $before,
				'after'   => $text,
				'target'  => $target,
			);
		}

		// Standard path: the post title is the rendered H1 on standard themes.
		return self::set_post_title_h1( $post_id, $text, $dry_run );
	}

	/**
	 * The 422-mapped shape update_content() returns as-is when a block
	 * heading can't be changed safely.
	 *
	 * @param int    $post_id
	 * @param string $message
	 * @return array
	 */
	private function unsupported_h1( int $post_id, string $message ): array {
		return array(
			'status'  => 'unsupported',
			'message' => $message,
			'post_id' => $post_id,
			'before'  => null,
			'after'   => null,
			'target'  => 'none',
		);
	}

	/**
	 * @return string
	 */
	private static function msg_unsafe(): string {
		return __( "This page's main heading is in a block Digispot can't change safely. Edit the H1 in the block editor, then re-check the page.", 'digispot-ai' );
	}

	/**
	 * @return string
	 */
	private static function msg_dynamic(): string {
		return __( 'This page\'s main heading is filled in automatically from other data. Change it where that data comes from, then re-check the page.', 'digispot-ai' );
	}

	/**
	 * Moved verbatim from Digispot_Fix_Executor::op_patch_content(), adapted
	 * to take the diff/post_id directly instead of a Digispot_Fix object.
	 *
	 * @param int   $post_id
	 * @param array $diff
	 * @param bool  $dry_run
	 * @return array
	 */
	public function patch_text( int $post_id, array $diff, bool $dry_run ): array {
		if ( empty( $diff ) ) {
			throw new Exception( 'patch_content diff must be a non-empty array of {find, replace} operations.' );
		}

		$post     = get_post( $post_id );
		$before   = $post->post_content;
		$working  = $before;
		$applied  = 0;
		$is_block = function_exists( 'has_blocks' ) && has_blocks( $before );

		foreach ( $diff as $i => $op ) {
			if ( ! is_array( $op ) || ! isset( $op['find'], $op['replace'] ) ) {
				throw new Exception( esc_html( "patch_content op #{$i} must have 'find' and 'replace'." ) );
			}
			$find    = (string) $op['find'];
			$replace = wp_kses_post( (string) $op['replace'] );

			if ( '' === $find ) {
				throw new Exception( esc_html( "patch_content op #{$i} has an empty 'find'." ) );
			}

			if ( $is_block ) {
				if ( false !== strpos( $find, '<!-- wp:' ) || false !== strpos( $find, '<!-- /wp:' ) ) {
					throw new Exception( esc_html( "patch_content op #{$i}: 'find' crosses a block boundary." ) );
				}
				if ( Digispot_Block_Heading_Patcher::attrs_contain( $working, $find ) ) {
					throw new Exception( esc_html( "patch_content op #{$i}: this text is also stored in a block's settings; change it in the block editor." ) );
				}

				$parts = Digispot_Block_Heading_Patcher::split_markup( $working );
				$count = 0;
				foreach ( $parts as $idx => $part ) {
					if ( 0 === $idx % 2 ) {
						$count += substr_count( $part, $find );
					}
				}
				if ( 0 === $count ) {
					throw new Exception( esc_html( "patch_content op #{$i}: 'find' text not present in content." ) );
				}
				if ( isset( $op['expect_count'] ) && (int) $op['expect_count'] !== $count ) {
					throw new Exception( esc_html( sprintf( "patch_content op #%d: expected %d occurrence(s) of 'find' but found %d.", $i, (int) $op['expect_count'], $count ) ) );
				}

				foreach ( $parts as $idx => $part ) {
					if ( 0 === $idx % 2 ) {
						$parts[ $idx ] = str_replace( $find, $replace, $part );
					}
				}
				$working = implode( '', $parts );
			} else {
				$count = substr_count( $working, $find );
				if ( 0 === $count ) {
					throw new Exception( esc_html( "patch_content op #{$i}: 'find' text not present in content." ) );
				}
				if ( isset( $op['expect_count'] ) && (int) $op['expect_count'] !== $count ) {
					throw new Exception( esc_html( sprintf( "patch_content op #%d: expected %d occurrence(s) of 'find' but found %d.", $i, (int) $op['expect_count'], $count ) ) );
				}

				$working = str_replace( $find, $replace, $working );
			}
			$applied++;
		}

		if ( ! $dry_run ) {
			wp_save_post_revision( $post_id );
			$result = wp_update_post( array( 'ID' => $post_id, 'post_content' => wp_slash( $working ) ), true );
			if ( is_wp_error( $result ) ) {
				throw new Exception( esc_html( $result->get_error_message() ) );
			}
		}

		return array(
			'status'  => 'applied',
			'message' => sprintf( '%s %d content patch(es) on post %d.', $dry_run ? 'Would apply' : 'Applied', $applied, $post_id ),
			'post_id' => $post_id,
			'before'  => $before,
			'after'   => $working,
		);
	}
}
