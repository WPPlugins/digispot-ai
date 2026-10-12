<?php
/**
 * Self-hosted <video>: metadata from the media library when the file is
 * there (title, length, upload date); the poster attribute is the thumbnail.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Video_Provider_Self_Hosted extends Digispot_Video_Provider {

	public function slug() {
		return 'self-hosted';
	}

	public function match( $url ) {
		return preg_match( '#\.(mp4|m4v|webm|ogv|mov)(\?|$)#i', (string) $url ) ? (string) $url : '';
	}

	public function canonical( $id ) {
		return (string) $id;
	}

	public function metadata( $id ) {
		$attachment = (int) attachment_url_to_postid( (string) $id );
		if ( ! $attachment ) {
			return array();
		}
		$out   = array( 'name' => wp_strip_all_tags( get_the_title( $attachment ) ) );
		$meta  = wp_get_attachment_metadata( $attachment );
		if ( is_array( $meta ) && ! empty( $meta['length'] ) ) {
			$out['duration'] = (int) $meta['length'];
		}
		$date = get_post_field( 'post_date_gmt', $attachment );
		if ( $date && '0000-00-00 00:00:00' !== $date ) {
			$out['upload_date'] = gmdate( 'c', strtotime( $date . ' UTC' ) );
		}
		$caption = wp_get_attachment_caption( $attachment );
		if ( $caption ) {
			$out['description'] = wp_strip_all_tags( $caption );
		}
		$thumb = get_the_post_thumbnail_url( $attachment, 'full' );
		if ( $thumb ) {
			$out['thumbnail_url'] = $thumb;
		}
		return $out;
	}
}
