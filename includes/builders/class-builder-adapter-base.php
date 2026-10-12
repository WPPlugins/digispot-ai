<?php
/**
 * Builder adapter base.
 *
 * Shared defaults + the heading-write helpers moved verbatim from
 * Digispot_Fix_Executor::set_post_h1() (1.0.0/1.0.1-pre-adapters): every
 * concrete adapter that can't write falls back to these fail-closed
 * defaults; every adapter that CAN write to headings shares
 * rendered_first_h1()/normalize_heading()/set_post_title_h1() rather than
 * re-implementing them.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interface-builder-adapter.php';

abstract class Digispot_Builder_Adapter_Base implements Digispot_Builder_Adapter {

	/**
	 * No own renderer by default — the audit source falls back to the
	 * rendered live page (see Digispot_Audit_Source::content_html()).
	 *
	 * @param int $post_id
	 * @return null
	 */
	public function content_html( int $post_id ) {
		return null;
	}

	/**
	 * Unsupported by default — callers fall back to the last saved score.
	 *
	 * @param int   $post_id
	 * @param array $draft
	 * @return null
	 */
	public function render_draft( int $post_id, array $draft ) {
		return null;
	}

	/**
	 * Default image extraction: today's sitemap-generator regex over
	 * post_content, relative URLs resolved against home_url(). Adapters
	 * whose real content lives elsewhere (builder JSON, not post_content)
	 * override this.
	 *
	 * @param int $post_id
	 * @return string[]
	 */
	public function image_urls( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$images = array();
		if ( preg_match_all( '/<img[^>]+src=["\'](.*?)["\'][^>]*>/i', (string) $post->post_content, $matches ) && ! empty( $matches[1] ) ) {
			foreach ( $matches[1] as $src ) {
				if ( 0 !== strpos( $src, 'http' ) ) {
					$src = home_url( $src );
				}
				$images[] = $src;
			}
		}

		return $images;
	}

	/**
	 * Fail closed by default — a builder can't be written to unless its own
	 * adapter overrides this.
	 *
	 * @param int    $post_id
	 * @param array  $diff
	 * @param bool   $dry_run
	 * @return array
	 */
	public function patch_text( int $post_id, array $diff, bool $dry_run ): array {
		return array(
			'status'  => 'unsupported',
			'message' => $this->readonly_reason(),
			'post_id' => $post_id,
			'before'  => null,
			'after'   => null,
			'target'  => 'none',
		);
	}

	/**
	 * Fail closed by default — see patch_text().
	 *
	 * @param int    $post_id
	 * @param string $text
	 * @param bool   $dry_run
	 * @return array
	 */
	public function set_h1( int $post_id, string $text, bool $dry_run ): array {
		return array(
			'status'  => 'unsupported',
			'message' => $this->readonly_reason(),
			'post_id' => $post_id,
			'before'  => null,
			'after'   => null,
			'target'  => 'none',
		);
	}

	/**
	 * @return bool
	 */
	public function is_editor_request(): bool {
		return false;
	}

	/**
	 * @return array
	 */
	public function editor_hooks(): array {
		return array();
	}

	/**
	 * No builder-specific cache to clear by default.
	 *
	 * @param int $post_id
	 * @return void
	 */
	public function after_write( int $post_id ): void {
		// no-op
	}

	/**
	 * Shared "post exists + text non-empty" guard for set_h1() implementations.
	 * Mirrors the top-of-method validation every set_post_h1() caller relied
	 * on pre-adapters (1.0.0's inline checks).
	 *
	 * @param WP_Post|null $post
	 * @param int          $post_id
	 * @param string       $text    Already-sanitized text.
	 * @return array|null Error result, or null when the input is valid.
	 */
	protected static function guard_h1_input( $post, int $post_id, string $text ) {
		if ( ! $post ) {
			return array(
				'status'  => 'failed',
				'message' => "Post {$post_id} not found.",
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		if ( '' === $text ) {
			return array(
				'status'  => 'failed',
				'message' => 'H1 text cannot be empty.',
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		return null;
	}

	/**
	 * First H1 text on the live rendered page (same cached fetch the audit
	 * uses). Moved verbatim from Digispot_Fix_Executor::rendered_first_h1().
	 *
	 * @param int $post_id
	 * @return string|null Heading text, '' when the page has no H1, null when
	 *                      the page could not be fetched.
	 */
	protected static function rendered_first_h1( int $post_id ) {
		if ( ! class_exists( 'Digispot_Checker_Base' ) ) {
			$base = dirname( __DIR__ ) . '/audit/class-checker-base.php';
			if ( ! file_exists( $base ) ) {
				return null;
			}
			require_once $base;
		}

		$reader = new class() extends Digispot_Checker_Base {
			public function check( $post_id ) {
				return array();
			}
			public function html( $post_id ) {
				return $this->get_rendered_page_html( $post_id );
			}
		};

		$html = (string) $reader->html( $post_id );
		if ( '' === $html ) {
			return null;
		}
		return preg_match( '/<h1\b[^>]*>(.*?)<\/h1>/is', $html, $m ) ? $m[1] : '';
	}

	/**
	 * Plain, comparable heading text. Moved verbatim from
	 * Digispot_Fix_Executor::normalize_heading().
	 *
	 * @param string $html
	 * @return string
	 */
	protected static function normalize_heading( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		return strtolower( trim( preg_replace( '/\s+/u', ' ', $text ) ) );
	}

	/**
	 * The standard path every set_h1() implementation falls back to: the post
	 * title is the rendered H1 on standard themes. Moved verbatim from
	 * Digispot_Fix_Executor::set_post_h1()'s post_title fallback.
	 *
	 * @param int    $post_id
	 * @param string $text    Already-sanitized text.
	 * @param bool   $dry_run
	 * @return array
	 */
	protected static function set_post_title_h1( int $post_id, string $text, bool $dry_run ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array(
				'status'  => 'failed',
				'message' => "Post {$post_id} not found.",
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		$before = $post->post_title;
		if ( ! $dry_run ) {
			wp_save_post_revision( $post_id );
			$updated = wp_update_post(
				array(
					'ID'         => $post_id,
					'post_title' => wp_slash( $text ),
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
					'target'  => 'post_title',
				);
			}
		}

		return array(
			'status'  => 'applied',
			'message' => sprintf( '%s post_title on post %d.', $dry_run ? 'Would update' : 'Updated', $post_id ),
			'post_id' => $post_id,
			'before'  => $before,
			'after'   => $text,
			'target'  => 'post_title',
		);
	}

	/**
	 * One-slot backup of a builder's raw stored value before a write (until
	 * a fix log supersedes it). Overwritten on every write, never
	 * accumulated, so a page's layout JSON never grows unbounded backup meta.
	 *
	 * @param int    $post_id
	 * @param string $meta_key The builder meta key being overwritten (e.g. '_elementor_data').
	 * @param mixed  $raw      The value before the write (raw meta value, not decoded).
	 * @return void
	 */
	protected function backup( int $post_id, string $meta_key, $raw ): void {
		// update_post_meta() runs its $meta_value through wp_unslash() before
		// storing, so an already-JSON-encoded string (which legitimately
		// contains backslash-escaped quotes from the nested builder JSON in
		// `value`) has those backslashes stripped and comes back corrupted
		// from json_decode() unless we wp_slash() it first — same convention
		// as every other raw-JSON post meta write in this codebase (e.g.
		// `_elementor_data` itself).
		update_post_meta(
			$post_id,
			'_digispot_backup_builder',
			wp_slash(
				wp_json_encode(
					array(
						'builder' => $this->id(),
						'key'     => $meta_key,
						'value'   => $raw,
						'at'      => current_time( 'mysql' ),
					)
				)
			)
		);
	}
}
