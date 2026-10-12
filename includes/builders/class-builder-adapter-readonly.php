<?php
/**
 * Read-only builder adapter.
 *
 * One class for every page builder Digispot can detect but not licence to
 * write to (Bricks, Divi, WPBakery, SiteOrigin Page Builder). They differ
 * only in the ownership test and label — everything else (fail-closed
 * writes, image extraction) is shared, so adding the next read-only builder
 * (Oxygen, ... — see spec §10) is a one-line addition to
 * registry_ids()/labels() rather than a new file.
 *
 * content_html() returns null: the audit source falls back to the rendered
 * live page (already works today for these builders — see
 * Digispot_Audit_Source::content_html()), so no vendor rendering API and no
 * licence is needed to audit them.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-builder-adapter-base.php';

class Digispot_Builder_Adapter_Readonly extends Digispot_Builder_Adapter_Base {

	/** @var string */
	private $adapter_id;

	/**
	 * @param string $id 'bricks' | 'divi' | 'wpbakery' | 'siteorigin'.
	 */
	public function __construct( string $id ) {
		$this->adapter_id = $id;
	}

	/**
	 * @return array<string,string>
	 */
	private static function labels(): array {
		return array(
			'bricks'     => 'Bricks',
			'divi'       => 'Divi',
			'wpbakery'   => 'WPBakery',
			'siteorigin' => 'SiteOrigin Page Builder',
		);
	}

	/**
	 * @return string
	 */
	public function id(): string {
		return $this->adapter_id;
	}

	/**
	 * @return string
	 */
	public function label(): string {
		return self::labels()[ $this->adapter_id ] ?? ucfirst( $this->adapter_id );
	}

	/**
	 * @return bool
	 */
	public function plugin_active(): bool {
		switch ( $this->adapter_id ) {
			case 'bricks':
				return class_exists( '\Bricks\Frontend' ) || defined( 'BRICKS_VERSION' );
			case 'divi':
				return class_exists( 'ET_Builder_Plugin' ) || defined( 'ET_BUILDER_VERSION' ) || function_exists( 'et_core_is_fb_enabled' );
			case 'wpbakery':
				return class_exists( 'Vc_Manager' ) || defined( 'WPB_VC_VERSION' );
			case 'siteorigin':
				return defined( 'SITEORIGIN_PANELS_VERSION' ) || class_exists( 'SiteOrigin_Panels' );
		}
		return false;
	}

	/**
	 * Same tests Digispot_Audit_Source::builder_for() used pre-adapters
	 * (divi/wpbakery), plus Bricks (new — audit-source never detected it).
	 *
	 * @param WP_Post $post
	 * @return bool
	 */
	public function owns_post( WP_Post $post ): bool {
		switch ( $this->adapter_id ) {
			case 'bricks':
				$meta_key = defined( 'BRICKS_DB_EDITOR_MODE' ) ? BRICKS_DB_EDITOR_MODE : '_bricks_editor_mode';
				return get_post_meta( $post->ID, $meta_key, true ) === 'bricks';
			case 'divi':
				return get_post_meta( $post->ID, '_et_pb_use_builder', true ) === 'on'
					|| strpos( (string) $post->post_content, '[et_pb_' ) !== false;
			case 'wpbakery':
				return strpos( (string) $post->post_content, '[vc_row' ) !== false;
			case 'siteorigin':
				$pd = get_post_meta( $post->ID, 'panels_data', true );
				return is_array( $pd ) && ( ! empty( $pd['widgets'] ) || ! empty( $pd['grids'] ) );
		}
		return false;
	}

	/**
	 * No licence to write any of these builders' own data — always false.
	 *
	 * @return bool
	 */
	public function can_write(): bool {
		return false;
	}

	/**
	 * @return string
	 */
	public function readonly_reason(): string {
		$label = $this->label();
		return sprintf(
			/* translators: %1$s: page builder name (used twice in the string). */
			__( 'This page is built with %1$s. Change headings and text in %1$s; Digispot still applies meta, canonical, robots and schema.', 'digispot-ai' ),
			$label
		);
	}

	/**
	 * Absolute image URLs from post_content, plus (Bricks only) a walk of the
	 * stored element tree for `image.url` settings when present — R10, never
	 * a render loop over the page.
	 *
	 * @param int $post_id
	 * @return string[]
	 */
	public function image_urls( int $post_id ): array {
		$images = parent::image_urls( $post_id );

		if ( 'bricks' === $this->adapter_id ) {
			$data = get_post_meta( $post_id, '_bricks_page_content_2', true );
			if ( is_string( $data ) ) {
				$decoded = json_decode( $data, true );
				$data    = is_array( $decoded ) ? $decoded : null;
			}
			if ( is_array( $data ) ) {
				self::walk_bricks_images( $data, $images );
			}
		}

		if ( 'siteorigin' === $this->adapter_id ) {
			$pd = get_post_meta( $post_id, 'panels_data', true );
			if ( is_array( $pd ) && ! empty( $pd['widgets'] ) && is_array( $pd['widgets'] ) ) {
				self::walk_siteorigin_images( $pd['widgets'], $images );
			}
		}

		return array_values( array_unique( array_filter( $images ) ) );
	}

	/**
	 * @param array    $nodes
	 * @param string[] $images
	 * @return void
	 */
	private static function walk_bricks_images( array $nodes, array &$images ): void {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$url = $node['settings']['image']['url'] ?? null;
			if ( is_string( $url ) && '' !== $url ) {
				$images[] = $url;
			}
			foreach ( $node as $value ) {
				if ( is_array( $value ) ) {
					self::walk_bricks_images( $value, $images );
				}
			}
		}
	}

	/**
	 * Walk a SiteOrigin `panels_data['widgets']` array for image URLs. A
	 * widget can itself carry a nested `panels_data` (a Layout Builder
	 * widget embedding another layout), so this recurses into that too.
	 *
	 * @param array    $widgets
	 * @param string[] $images
	 * @return void
	 */
	private static function walk_siteorigin_images( array $widgets, array &$images ): void {
		foreach ( $widgets as $widget ) {
			if ( ! is_array( $widget ) ) {
				continue;
			}

			foreach ( array( 'attachment_id', 'image' ) as $id_key ) {
				if ( isset( $widget[ $id_key ] ) && is_numeric( $widget[ $id_key ] ) && (int) $widget[ $id_key ] > 0 ) {
					$url = wp_get_attachment_url( (int) $widget[ $id_key ] );
					if ( is_string( $url ) && '' !== $url ) {
						$images[] = $url;
					}
				}
			}

			foreach ( array( 'url', 'image', 'image_fallback' ) as $url_key ) {
				if ( isset( $widget[ $url_key ] ) && is_string( $widget[ $url_key ] ) && preg_match( '#^https?://.+\.(jpe?g|png|gif|webp|avif|svg)(\?.*)?$#i', $widget[ $url_key ] ) ) {
					$images[] = $widget[ $url_key ];
				}
			}

			if ( isset( $widget['text'] ) && is_string( $widget['text'] ) && preg_match_all( '/<img[^>]+src=["\'](.*?)["\'][^>]*>/i', $widget['text'], $matches ) && ! empty( $matches[1] ) ) {
				foreach ( $matches[1] as $src ) {
					$images[] = 0 === strpos( $src, 'http' ) ? $src : home_url( $src );
				}
			}

			// A widget's own nested panels_data means an embedded layout.
			if ( isset( $widget['panels_data']['widgets'] ) && is_array( $widget['panels_data']['widgets'] ) ) {
				self::walk_siteorigin_images( $widget['panels_data']['widgets'], $images );
			}
		}
	}
}
