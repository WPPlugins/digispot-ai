<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Video Schema Checker (1.0.1, C8)
 *
 * Pages that show a video should describe it with VideoObject schema.
 * Digispot adds it automatically (Digispot_Video_Index); this check reports
 * when it cannot: automatic video schema is off and the page has no Video
 * type of its own, or a video has no thumbnail anywhere. YouTube does not
 * share upload dates through oEmbed, so those use the post date: reported as
 * info. Reads the page's rendered content and the stored video list; never
 * makes a request.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Video_Schema extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'video_schema';
		$this->name     = __( 'Video Schema', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 2;
	}

	public function pack() {
		return 'schema';
	}

	public function check( $post_id ) {
		if ( ! class_exists( 'Digispot_Video_Index' ) ) {
			return null;
		}
		$found = Digispot_Video_Index::detect( $this->source( $post_id )->content_html() );
		if ( ! $found ) {
			return $this->not_applicable( __( 'No video on this page', 'digispot-ai' ) );
		}
		$post   = $this->source( $post_id )->post();
		$stored = array();
		foreach ( Digispot_Video_Index::get( $post_id ) as $v ) {
			$stored[ $v['provider'] . ':' . $v['video_id'] ] = Digispot_Video_Index::resolved( $v, $post );
		}
		$count = count( $found );

		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';
		$types    = Digispot_JsonLd_Extractor::types( Digispot_JsonLd_Extractor::from_html( $this->get_rendered_page_html( $post_id ) ) );
		$has_type = in_array( 'VideoObject', $types, true );

		if ( ! Digispot_Video_Index::auto_on() && ! $has_type ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 60,
				'impact'         => 'medium',
				'message'        => self::missing_schema_message( $count ),
				'recommendation' => __( 'Turn on "Add video schema automatically" in Search Appearance → Site & schema, or choose the Video schema type for this page, so the video can show in Google\'s video results.', 'digispot-ai' ),
				'evidence'       => array( 'videos' => $count, 'auto' => false ),
				'fix'            => array( 'label' => __( 'Open schema settings', 'digispot-ai' ), 'href' => '/appearance/schema' ),
			) );
		}

		$no_thumb  = 0;
		$estimated = 0;
		foreach ( $found as $hit ) {
			$key = $hit[0]->slug() . ':' . $hit[1];
			$v   = $stored[ $key ] ?? null;
			if ( ! $v ) {
				// Not indexed yet: only the page's own featured image or a known provider thumbnail helps.
				$thumb = $hit['poster'] ? $hit['poster'] : ( '' !== $hit[0]->fallback_thumbnail( $hit[1] ) ? 'provider' : (string) get_the_post_thumbnail_url( $post, 'full' ) );
				$no_thumb += '' === $thumb ? 1 : 0;
				continue;
			}
			if ( empty( $v['thumbnail_url'] ) ) {
				++$no_thumb;
			} elseif ( 'youtube' === $v['provider'] && 'post' === ( $v['upload_date_source'] ?? 'post' ) ) {
				++$estimated;
			}
		}

		if ( $no_thumb > 0 ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 60,
				'impact'         => 'medium',
				'message'        => self::missing_schema_message( $no_thumb ),
				'recommendation' => __( 'Google needs a thumbnail image for video schema and none was found for this video. Set a featured image for the page, or add a poster image to the video.', 'digispot-ai' ),
				'evidence'       => array( 'videos' => $count, 'without_thumbnail' => $no_thumb ),
			) );
		}

		if ( $estimated > 0 ) {
			return $this->finding( array(
				'severity'       => 'info',
				'score'          => 95,
				'impact'         => 'low',
				'message'        => __( 'Video date is estimated from the post date', 'digispot-ai' ),
				'recommendation' => __( 'YouTube does not share upload dates, so the video schema uses this page\'s publish date. For the exact date, choose the Video schema type for this page and enter it.', 'digispot-ai' ),
				'evidence'       => array( 'videos' => $count, 'estimated_dates' => $estimated ),
			) );
		}

		return $this->finding( array(
			'severity' => 'success',
			'score'    => 100,
			'message'  => 1 === $count
				? __( 'Video schema describes the video on this page', 'digispot-ai' )
				/* translators: %d: number of videos */
				: sprintf( _n( 'Video schema describes the %d video on this page', 'Video schema describes the %d videos on this page', $count, 'digispot-ai' ), $count ),
			'evidence' => array( 'videos' => $count ),
		) );
	}

	private static function missing_schema_message( int $count ): string {
		if ( 1 === $count ) {
			return __( 'This page has a video without video schema', 'digispot-ai' );
		}
		/* translators: %d: number of videos */
		return sprintf( _n( 'This page has %d video without video schema', 'This page has %d videos without video schema', $count, 'digispot-ai' ), $count );
	}
}
