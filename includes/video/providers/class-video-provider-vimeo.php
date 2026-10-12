<?php
/**
 * Vimeo: oEmbed gives title, description, thumbnail, duration and upload date.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Video_Provider_Vimeo extends Digispot_Video_Provider {

	public function slug() {
		return 'vimeo';
	}

	public function match( $url ) {
		if ( preg_match( '#vimeo\.com/(?:video/|channels/[\w-]+/|groups/[\w-]+/videos/)?(\d{5,})#i', (string) $url, $m ) ) {
			return $m[1];
		}
		return '';
	}

	public function canonical( $id ) {
		return 'https://vimeo.com/' . rawurlencode( $id );
	}

	public function embed( $id, $src ) {
		return 'https://player.vimeo.com/video/' . rawurlencode( $id );
	}
}
