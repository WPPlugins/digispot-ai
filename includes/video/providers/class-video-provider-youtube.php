<?php
/**
 * YouTube: oEmbed gives title and thumbnail (no date or duration).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Video_Provider_Youtube extends Digispot_Video_Provider {

	public function slug() {
		return 'youtube';
	}

	public function match( $url ) {
		if ( preg_match( '#(?:youtube(?:-nocookie)?\.com/(?:embed/|watch\?(?:.*&)?v=|shorts/|live/|v/)|youtu\.be/)([\w-]{11})#i', (string) $url, $m ) ) {
			return $m[1];
		}
		return '';
	}

	public function canonical( $id ) {
		return 'https://www.youtube.com/watch?v=' . rawurlencode( $id );
	}

	public function embed( $id, $src ) {
		return 'https://www.youtube.com/embed/' . rawurlencode( $id );
	}

	/** YouTube's fixed thumbnail address for every public video. */
	public function fallback_thumbnail( $id ) {
		return 'https://i.ytimg.com/vi/' . rawurlencode( $id ) . '/hqdefault.jpg';
	}
}
