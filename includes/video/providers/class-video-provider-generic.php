<?php
/**
 * Any other embedded player (Wistia, Loom, TikTok, …): the player URL is the
 * id; metadata comes from oEmbed when WordPress knows the provider, else the
 * post's own title, excerpt and featured image are used.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Video_Provider_Generic extends Digispot_Video_Provider {

	/** @var string Provider label from the parser. */
	private $label = 'other';

	public function with_label( $label ) {
		$this->label = sanitize_key( (string) $label );
		return $this;
	}

	public function slug() {
		return '' !== $this->label ? $this->label : 'other';
	}

	public function match( $url ) {
		return wp_http_validate_url( (string) $url ) ? (string) $url : '';
	}

	public function canonical( $id ) {
		return (string) $id;
	}
}
