<?php
/**
 * Base for video providers: turn a detected embed URL into a stable id, the
 * canonical page URL oEmbed understands, and metadata from WordPress's own
 * oEmbed client (no page scraping, no API key). Subclasses override match()
 * and canonical(); metadata() works for any provider WordPress knows.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

abstract class Digispot_Video_Provider {

	/** Short name stored with the video (youtube, vimeo, …). */
	abstract public function slug();

	/** Video id from an embed or page URL, or '' when this provider does not own the URL. */
	abstract public function match( $url );

	/** Public page URL for the id (what oEmbed endpoints expect). */
	abstract public function canonical( $id );

	/** Player URL for the id (schema embedUrl). */
	public function embed( $id, $src ) {
		return $src;
	}

	/** Thumbnail to use when oEmbed gives none ('' = none). */
	public function fallback_thumbnail( $id ) {
		return '';
	}

	/**
	 * Metadata from WordPress's oEmbed client: title, description, thumbnail,
	 * duration (seconds), upload date. Empty array on failure.
	 *
	 * @return array{name?:string,description?:string,thumbnail_url?:string,duration?:int,upload_date?:string}
	 */
	public function metadata( $id ) {
		if ( ! function_exists( '_wp_oembed_get_object' ) ) {
			require_once ABSPATH . WPINC . '/class-wp-oembed.php';
		}
		$data = _wp_oembed_get_object()->get_data( $this->canonical( $id ), array( 'discover' => false ) );
		if ( ! $data ) {
			return array();
		}
		$data = (array) $data;
		$out  = array();
		if ( ! empty( $data['title'] ) ) {
			$out['name'] = wp_strip_all_tags( (string) $data['title'] );
		}
		if ( ! empty( $data['description'] ) ) {
			$out['description'] = wp_strip_all_tags( (string) $data['description'] );
		}
		if ( ! empty( $data['thumbnail_url'] ) && wp_http_validate_url( (string) $data['thumbnail_url'] ) ) {
			$out['thumbnail_url'] = esc_url_raw( (string) $data['thumbnail_url'] );
		}
		if ( ! empty( $data['duration'] ) && is_numeric( $data['duration'] ) ) {
			$out['duration'] = (int) $data['duration'];
		}
		if ( ! empty( $data['upload_date'] ) && false !== strtotime( (string) $data['upload_date'] ) ) {
			$out['upload_date'] = gmdate( 'c', strtotime( (string) $data['upload_date'] ) );
		}
		return $out;
	}
}
