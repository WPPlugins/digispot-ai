<?php
/**
 * Dailymotion: oEmbed gives title and thumbnail.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Video_Provider_Dailymotion extends Digispot_Video_Provider {

	public function slug() {
		return 'dailymotion';
	}

	public function match( $url ) {
		if ( preg_match( '#(?:dailymotion\.com/(?:embed/)?video/|dai\.ly/)([a-z0-9]+)#i', (string) $url, $m ) ) {
			return $m[1];
		}
		return '';
	}

	public function canonical( $id ) {
		return 'https://www.dailymotion.com/video/' . rawurlencode( $id );
	}

	public function embed( $id, $src ) {
		return 'https://www.dailymotion.com/embed/video/' . rawurlencode( $id );
	}
}
