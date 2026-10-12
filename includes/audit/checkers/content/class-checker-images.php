<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Images & Media Checker
 *
 * Leverages WordPress media library (wp_posts, wp_postmeta) for comprehensive analysis:
 * - Images: Alt text, title, caption, dimensions, file size, format, lazy loading
 * - Videos: Title, description, duration, file size, format
 * - 2024 SEO: WebP format, lazy loading, CLS prevention (width/height)
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Images extends Digispot_Checker_Base {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id       = 'images';
		$this->name     = __( 'Images & Media', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 7;
	}

	/**
	 * @return string[]
	 */
	public function fix_ops() {
		return array( 'set_image_alt' );
	}

	/**
	 * Run the check
	 *
	 * @param int $post_id Post ID
	 * @return array Check result
	 */
	public function check( $post_id ) {
		$post = $this->source( $post_id )->post();
		if ( ! $post ) {
			return $this->build_result( 0, 'error', __( 'Post not found', 'digispot-ai' ), '', array() );
		}

		// Get all media used in this post
		$media_analysis = $this->analyze_post_media( $post_id, $post );

		// Calculate score and build recommendations
		$result = $this->calculate_media_score( $media_analysis );

		return $this->build_result(
			$result['score'],
			$result['severity'],
			$result['message'],
			$result['recommendation'],
			$media_analysis
		);
	}

	/**
	 * Analyze all media (images and videos) in post
	 *
	 * @param int     $post_id Post ID
	 * @param WP_Post $post    Post object
	 * @return array Media analysis data
	 */
	private function analyze_post_media( $post_id, $post ) {
		// Prefer the REAL rendered page so builder-output <img> tags (and CSS
		// background images) are seen. Fall back to content extraction when the
		// page can't be fetched.
		$rendered = $this->get_rendered_page_html( $post_id );
		if ( '' !== $rendered ) {
			$content = $this->extract_main_region( $rendered );
		} else {
			// No live page to fetch — Digispot_Audit_Source::content_html() is
			// the single builder-aware fallback (elementor/beaver-builder/
			// divi/wpbakery/default), memoized per source.
			$content = $this->source( $post_id )->content_html();
		}

		// Extract image data from HTML + WordPress media library
		$images = $this->extract_images_with_metadata( $content, $post_id );

		// Extract video data from HTML + WordPress media library
		$videos = $this->extract_videos_with_metadata( $content, $post_id );

		// Analyze featured image
		$featured_image = $this->analyze_featured_image( $post_id );

		// Tally CSS background images. These are decorative by design (no alt
		// text expected), so they are informational only — never penalized.
		$bg_source = '' !== $rendered ? $rendered : $content;
		$bg_count  = (int) preg_match_all( '/background(?:-image)?\s*:\s*url\(/i', $bg_source, $bg_matches );

		return array(
			'images'                 => $images,
			'videos'                 => $videos,
			'featured_image'         => $featured_image,
			'background_image_count' => $bg_count,
			'total_media'            => count( $images ) + count( $videos ),
			'summary'                => $this->build_media_summary( $images, $videos, $featured_image, $bg_count ),
		);
	}

	/**
	 * Extract images with full WordPress metadata
	 *
	 * @param string $content Rendered HTML content
	 * @param int    $post_id Post ID
	 * @return array Images with metadata
	 */
	private function extract_images_with_metadata( $content, $post_id ) {
		$images = array();

		// Extract img tags from HTML
		preg_match_all( '/<img[^>]+>/i', $content, $img_matches );

		foreach ( $img_matches[0] as $img_tag ) {
			$image_data = $this->parse_image_tag( $img_tag );

			// Try to get WordPress attachment ID from src
			$attachment_id = $this->get_attachment_id_from_url( $image_data['src'] );

			if ( $attachment_id ) {
				// Enrich with WordPress media library data
				$image_data = array_merge( $image_data, $this->get_attachment_metadata( $attachment_id ) );
			}
			// Hand-written alt="" (decorative), not WordPress's or a builder's generated one.
			$image_data['decorative'] = class_exists( 'Digispot_Image_SEO' )
				? Digispot_Image_SEO::is_decorative_image( $image_data, $post_id )
				: $image_data['has_alt_attribute'] && '' === trim( (string) $image_data['alt'] );

			$images[] = $image_data;
		}

		return $images;
	}

	/**
	 * Parse image tag attributes
	 *
	 * @param string $img_tag Image HTML tag
	 * @return array Image data
	 */
	private function parse_image_tag( $img_tag ) {
		$data = array(
			'src'        => '',
			'alt'        => '',
			'title'      => '',
			'width'      => null,
			'height'     => null,
			'loading'    => '', // lazy, eager, or empty
			'class'      => '',
			'has_dimensions' => false,
			'has_alt_attribute' => false,
		);

		// Resolve the REAL src, preferring lazy-load data attributes (data-src,
		// data-srcset, data-large_image) over placeholder src that caching /
		// optimization plugins inject. Without this, optimized sites score 0%
		// alt/WebP/dimensions because src is a 1x1 placeholder.
		require_once dirname( __DIR__, 2 ) . '/lib/class-image-parser.php';
		$parsed = Digispot_Image_Parser::from_html( $img_tag );
		if ( ! empty( $parsed[0]['src'] ) ) {
			$data['src'] = $parsed[0]['src'];
		} elseif ( preg_match( '/src=["\']([^"\']+)["\']/', $img_tag, $match ) ) {
			$data['src'] = $match[1];
		}
		// Mark lazy-loaded images (data-* present) so they aren't mis-scored.
		if ( ! empty( $parsed[0]['is_lazy'] ) ) {
			$data['loading'] = $data['loading'] ?: 'lazy';
		}

		// Extract alt
		if ( preg_match( '/alt=(["\'])(.*?)\1/', $img_tag, $match ) ) {
			$data['alt'] = $match[2];
			$data['has_alt_attribute'] = true;
		}

		// class / role / aria-hidden tell a hand-written decorative alt="" from
		// WordPress's generated one (Digispot_Image_SEO::is_decorative_image()).
		foreach ( array( 'class' => 'class', 'role' => 'role', 'aria-hidden' => 'aria_hidden' ) as $attr => $key ) {
			if ( preg_match( '/\s' . $attr . '\s*=\s*(["\'])(.*?)\1/is', $img_tag, $match ) ) {
				$data[ $key ] = $match[2];
			}
		}

		// Extract title
		if ( preg_match( '/title=["\']([^"\']+)["\']/', $img_tag, $match ) ) {
			$data['title'] = $match[1];
		}

		// Extract width
		if ( preg_match( '/width=["\']?(\d+)["\']?/', $img_tag, $match ) ) {
			$data['width'] = (int) $match[1];
		}

		// Extract height
		if ( preg_match( '/height=["\']?(\d+)["\']?/', $img_tag, $match ) ) {
			$data['height'] = (int) $match[1];
		}

		// Extract loading attribute (for lazy loading)
		if ( preg_match( '/loading=["\']([^"\']+)["\']/', $img_tag, $match ) ) {
			$data['loading'] = $match[1];
		}

		// Check if has dimensions (prevents CLS)
		$data['has_dimensions'] = ( $data['width'] !== null && $data['height'] !== null );

		return $data;
	}

	/**
	 * Get WordPress attachment metadata
	 *
	 * @param int $attachment_id Attachment ID
	 * @return array Attachment metadata
	 */
	private function get_attachment_metadata( $attachment_id ) {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$post     = get_post( $attachment_id );

		return array(
			'attachment_id'   => $attachment_id,
			'wp_alt'          => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'wp_title'        => $post ? $post->post_title : '',
			'wp_caption'      => $post ? $post->post_excerpt : '',
			'wp_description'  => $post ? $post->post_content : '',
			'mime_type'       => get_post_mime_type( $attachment_id ),
			'wp_width'        => isset( $metadata['width'] ) ? $metadata['width'] : null,
			'wp_height'       => isset( $metadata['height'] ) ? $metadata['height'] : null,
			'filesize'        => isset( $metadata['filesize'] ) ? $metadata['filesize'] : null,
			'filesize_human'  => isset( $metadata['filesize'] ) ? size_format( $metadata['filesize'] ) : 'Unknown',
			'filename'        => basename( get_attached_file( $attachment_id ) ),
			'is_webp'         => in_array( get_post_mime_type( $attachment_id ), array( 'image/webp', 'image/avif' ), true ),
			'is_avif'         => get_post_mime_type( $attachment_id ) === 'image/avif',
			'has_thumbnails'  => isset( $metadata['sizes'] ) && ! empty( $metadata['sizes'] ),
		);
	}

	/**
	 * Get attachment ID from image URL
	 *
	 * @param string $url Image URL
	 * @return int|false Attachment ID or false
	 */
	private function get_attachment_id_from_url( $url ) {
		global $wpdb;

		// Remove query string and size suffix
		$url = preg_replace( '/(-\d+x\d+)(\.\w+)$/', '$2', $url );
		$url = strtok( $url, '?' );

		// Per-request memo: the same image often appears multiple times in a
		// page (and across re-analysis in one request). Without this each
		// occurrence re-ran a leading-wildcard LIKE scan on wp_postmeta.
		static $cache = array();
		if ( array_key_exists( $url, $cache ) ) {
			return $cache[ $url ];
		}

		// Prefer WordPress core's resolver — it's object-cache aware and avoids
		// the unindexed leading-wildcard scan for the common case.
		$attachment_id = attachment_url_to_postid( $url );
		if ( $attachment_id ) {
			return $cache[ $url ] = (int) $attachment_id;
		}

		// Fallback: direct GUID match.
		$attachment_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE guid = %s AND post_type = 'attachment'",
				$url
			)
		);
		if ( $attachment_id ) {
			return $cache[ $url ] = (int) $attachment_id;
		}

		// The legacy fallback using `LIKE %filename` on wp_postmeta was removed
		// because a leading wildcard causes a massive Full Table Scan, locking the
		// database on large sites. If the image cannot be found via GUID or core
		// resolver, it's safer to treat it as an external/unmanaged image.

		return $cache[ $url ] = false;
	}

	/**
	 * Extract videos with metadata
	 *
	 * @param string $content Rendered content
	 * @param int    $post_id Post ID
	 * @return array Videos with metadata
	 */
	private function extract_videos_with_metadata( $content, $post_id ) {
		$videos = array();

		// Extract video tags
		preg_match_all( '/<video[^>]+>.*?<\/video>/is', $content, $video_matches );

		foreach ( $video_matches[0] as $video_tag ) {
			$video_data = $this->parse_video_tag( $video_tag );

			// Try to get WordPress attachment ID
			if ( ! empty( $video_data['src'] ) ) {
				$attachment_id = $this->get_attachment_id_from_url( $video_data['src'] );

				if ( $attachment_id ) {
					$video_data = array_merge( $video_data, $this->get_video_attachment_metadata( $attachment_id ) );
				}
			}

			$videos[] = $video_data;
		}

		// Broaden coverage: more providers (Wistia/Loom/Twitch/TikTok/Facebook)
		// and consent/lazy facades that replace the iframe with a thumbnail div.
		// Dedupe against already-found native videos by src.
		require_once dirname( __DIR__, 2 ) . '/lib/class-video-parser.php';
		$seen = array();
		foreach ( $videos as $v ) {
			if ( ! empty( $v['src'] ) ) {
				$seen[ $v['src'] ] = true;
			}
		}
		foreach ( Digispot_Video_Parser::from_html( $content ) as $v ) {
			if ( 'native' === $v['type'] ) {
				continue; // already handled above with attachment enrichment.
			}
			if ( '' !== $v['src'] && isset( $seen[ $v['src'] ] ) ) {
				continue;
			}
			$videos[] = array(
				'type'     => $v['type'],
				'platform' => strtolower( $v['provider'] ),
				'src'      => $v['src'],
			);
		}

		return $videos;
	}

	/**
	 * Parse video tag
	 *
	 * @param string $video_tag Video HTML tag
	 * @return array Video data
	 */
	private function parse_video_tag( $video_tag ) {
		$data = array(
			'type'   => 'native',
			'src'    => '',
			'poster' => '',
			'width'  => null,
			'height' => null,
		);

		// Extract source
		if ( preg_match( '/src=["\']([^"\']+)["\']/', $video_tag, $match ) ) {
			$data['src'] = $match[1];
		} elseif ( preg_match( '/<source[^>]+src=["\']([^"\']+)["\']/', $video_tag, $match ) ) {
			$data['src'] = $match[1];
		}

		// Extract poster
		if ( preg_match( '/poster=["\']([^"\']+)["\']/', $video_tag, $match ) ) {
			$data['poster'] = $match[1];
		}

		return $data;
	}

	/**
	 * Get video attachment metadata
	 *
	 * @param int $attachment_id Attachment ID
	 * @return array Video metadata
	 */
	private function get_video_attachment_metadata( $attachment_id ) {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$post     = get_post( $attachment_id );

		return array(
			'attachment_id'  => $attachment_id,
			'wp_title'       => $post ? $post->post_title : '',
			'wp_description' => $post ? $post->post_content : '',
			'mime_type'      => get_post_mime_type( $attachment_id ),
			'duration'       => isset( $metadata['length'] ) ? $metadata['length'] : null,
			'duration_human' => isset( $metadata['length'] ) ? gmdate( 'i:s', $metadata['length'] ) : 'Unknown',
			'filesize'       => isset( $metadata['filesize'] ) ? $metadata['filesize'] : null,
			'filesize_human' => isset( $metadata['filesize'] ) ? size_format( $metadata['filesize'] ) : 'Unknown',
		);
	}

	/**
	 * Parse iframe embed
	 *
	 * @param string $iframe_tag Iframe HTML tag
	 * @return array Embed data
	 */
	private function parse_iframe_embed( $iframe_tag ) {
		$data = array(
			'type' => 'embed',
			'src'  => '',
			'platform' => 'unknown',
		);

		if ( preg_match( '/src=["\']([^"\']+)["\']/', $iframe_tag, $match ) ) {
			$data['src'] = $match[1];

			if ( strpos( $match[1], 'youtube' ) !== false ) {
				$data['platform'] = 'youtube';
			} elseif ( strpos( $match[1], 'vimeo' ) !== false ) {
				$data['platform'] = 'vimeo';
			}
		}

		return $data;
	}

	/**
	 * Analyze featured image
	 *
	 * @param int $post_id Post ID
	 * @return array|null Featured image data or null
	 */
	private function analyze_featured_image( $post_id ) {
		$attachment_id = $this->source( $post_id )->thumbnail_id();
		if ( ! $attachment_id ) {
			return null;
		}

		$metadata = $this->get_attachment_metadata( $attachment_id );
		$metadata['is_featured'] = true;

		return $metadata;
	}

	/**
	 * Build media summary statistics
	 *
	 * @param array $images         Images data
	 * @param array $videos         Videos data
	 * @param array $featured_image Featured image data
	 * @return array Summary statistics
	 */
	private function build_media_summary( $images, $videos, $featured_image, $bg_count = 0 ) {
		$summary = array(
			'image_count'          => count( $images ),
			'video_count'          => count( $videos ),
			'has_featured_image'   => $featured_image !== null,
			// CSS background images: decorative, informational only (no alt needed).
			'background_image_count' => (int) $bg_count,
			// Image statistics
			'images_with_alt'      => 0,
			'images_with_wp_alt'   => 0,
			// Missing alt that visitors still get from Digispot's automatic alt text.
			'images_auto_alt'      => 0,
			'images_with_dimensions' => 0,
			'images_with_lazy_loading' => 0,
			'images_webp'          => 0,
			'images_optimized_names' => 0,
			'images_over_1mb'      => 0,
			// Video statistics
			'videos_native'        => 0,
			'videos_embed'         => 0,
			'videos_with_title'    => 0,
		);

		// The audit renders pages without Digispot's automatic alt text, so these
		// images are the author's own markup.
		$auto_alt        = class_exists( 'Digispot_Image_SEO' ) && Digispot_Image_SEO::fills_missing_alt();
		$keep_decorative = ! class_exists( 'Digispot_Image_SEO' ) || Digispot_Image_SEO::respects_decorative();

		foreach ( $images as $image ) {
			// Alt coverage:
			// - nonempty HTML alt → covered
			// - hand-written alt="" → decorative (covered/exempt); do NOT credit library wp_alt
			//   (unless the owner turned decorative images off: then it counts as missing)
			// - no alt attribute, or a generated alt="" (attachment-* / wp-image-{id} / page builder)
			//   → credit library wp_alt only (Digispot prints it on render)
			$html_alt         = isset( $image['alt'] ) ? trim( (string) $image['alt'] ) : '';
			$has_library_alt  = ! empty( $image['wp_alt'] );
			$is_decorative    = $keep_decorative && ! empty( $image['decorative'] );
			$has_meaningful   = '' !== $html_alt;
			$covered          = $is_decorative || $has_meaningful || ( ! $is_decorative && $has_library_alt );

			if ( $covered ) {
				$summary['images_with_alt']++;
			} elseif ( $auto_alt ) {
				$summary['images_auto_alt']++;
			}
			if ( $has_library_alt ) {
				$summary['images_with_wp_alt']++;
			}

			// Dimensions check (CLS prevention)
			if ( $image['has_dimensions'] ) {
				$summary['images_with_dimensions']++;
			}

			// Lazy loading check
			if ( $image['loading'] === 'lazy' ) {
				$summary['images_with_lazy_loading']++;
			}

			// WebP format check
			if ( isset( $image['is_webp'] ) && $image['is_webp'] ) {
				$summary['images_webp']++;
			}

			// Filename optimization check
			$filename = isset( $image['filename'] ) ? $image['filename'] : basename( $image['src'] );
			if ( ! preg_match( '/^(image|img|photo|picture)[\d-]+\.(jpg|jpeg|png|gif|webp)/i', $filename ) ) {
				$summary['images_optimized_names']++;
			}

			// File size check (over 1MB is bad for performance)
			if ( isset( $image['filesize'] ) && $image['filesize'] > 1048576 ) {
				$summary['images_over_1mb']++;
			}
		}

		foreach ( $videos as $video ) {
			if ( $video['type'] === 'native' ) {
				$summary['videos_native']++;
			} elseif ( $video['type'] === 'embed' ) {
				$summary['videos_embed']++;
			}

			if ( ! empty( $video['wp_title'] ) ) {
				$summary['videos_with_title']++;
			}
		}

		return $summary;
	}

	/**
	 * Calculate media score and build recommendations
	 *
	 * @param array $media_analysis Media analysis data
	 * @return array Score, severity, message, recommendation
	 */
	private function calculate_media_score( $media_analysis ) {
		$summary = $media_analysis['summary'];
		$images  = $media_analysis['images'];
		$videos  = $media_analysis['videos'];

		$score          = 100;
		$issues         = array();
		$recommendations = array();

		// No media at all
		if ( $summary['image_count'] === 0 && $summary['video_count'] === 0 ) {
			return array(
				'score'          => 70,
				'severity'       => 'info',
				'message'        => __( 'No images or videos found', 'digispot-ai' ),
				'recommendation' => __( 'Consider adding relevant images or videos to improve user engagement and SEO.', 'digispot-ai' ),
			);
		}

		// --- IMAGE CHECKS ---

		if ( $summary['image_count'] > 0 ) {
			// Alt text check
			$alt_percentage = ( $summary['images_with_alt'] / $summary['image_count'] ) * 100;
			if ( $alt_percentage < 50 ) {
				$score -= 30;
				$issues[] = __( 'most images missing alt text', 'digispot-ai' );
				$recommendations[] = sprintf( /* translators: 1: images with alt, 2: image count */ __( 'Add meaningful alt text to images (%1$s/%2$s have nonempty alt)', 'digispot-ai' ), $summary['images_with_alt'], $summary['image_count'] );
			} elseif ( $alt_percentage < 100 ) {
				$score -= 15;
				$issues[] = __( 'some images missing alt text', 'digispot-ai' );
				$recommendations[] = sprintf( /* translators: 1: images with alt, 2: image count */ __( 'Add alt text to remaining images (%1$s/%2$s have nonempty alt)', 'digispot-ai' ), $summary['images_with_alt'], $summary['image_count'] );
			}

			if ( $summary['images_auto_alt'] > 0 ) {
				$recommendations[] = sprintf(
					/* translators: %d: number of images */
					_n(
						'%d image relies on automatic alt text. Write real alt text for it: AI Fixes → Images & Media → AI Alt Text Fix.',
						'%d images rely on automatic alt text. Write real alt text for them: AI Fixes → Images & Media → AI Alt Text Fix.',
						$summary['images_auto_alt'],
						'digispot-ai'
					),
					$summary['images_auto_alt']
				);
			}

			// Dimensions check (CLS prevention - Core Web Vitals)
			$dimensions_percentage = ( $summary['images_with_dimensions'] / $summary['image_count'] ) * 100;
			if ( $dimensions_percentage < 80 ) {
				$score -= 20;
				$issues[] = __( 'images missing width/height attributes', 'digispot-ai' );
				$recommendations[] = sprintf( /* translators: 1: images with dimensions, 2: image count */ __( 'Add width/height to images to reduce layout shift (%1$s/%2$s have dimensions)', 'digispot-ai' ), $summary['images_with_dimensions'], $summary['image_count'] );
			}

			// Lazy loading tip only — do not penalize score (LCP heroes should not be lazy).
			if ( $summary['image_count'] > 2 && $summary['images_with_lazy_loading'] === 0 ) {
				$recommendations[] = __( 'Tip: consider loading="lazy" on below-the-fold images (keep LCP images eager).', 'digispot-ai' );
			}

			// Modern formats (WebP/AVIF)
			$webp_percentage = ( $summary['images_webp'] / $summary['image_count'] ) * 100;
			if ( $webp_percentage < 50 ) {
				$score -= 10;
				$issues[] = __( 'few modern image formats', 'digispot-ai' );
				$recommendations[] = sprintf( /* translators: 1: images webp, 2: image count */ __( 'Consider WebP or AVIF where practical (%1$s/%2$s use modern formats)', 'digispot-ai' ), $summary['images_webp'], $summary['image_count'] );
			}

			// File size check (Performance)
			if ( $summary['images_over_1mb'] > 0 ) {
				$score -= 15;
				$issues[] = sprintf( /* translators: %s: images over 1mb */ __( '%s images over 1MB', 'digispot-ai' ), $summary['images_over_1mb'] );
				$recommendations[] = sprintf( /* translators: %s: images over 1mb */ __( 'Compress %s large images (over 1MB each)', 'digispot-ai' ), $summary['images_over_1mb'] );
			}

			// Filename optimization
			$optimized_percentage = ( $summary['images_optimized_names'] / $summary['image_count'] ) * 100;
			if ( $optimized_percentage < 70 ) {
				$score -= 5;
				$recommendations[] = __( 'Use descriptive filenames (avoid image1.jpg, img-001.png)', 'digispot-ai' );
			}
		}

		// --- VIDEO CHECKS ---

		if ( $summary['video_count'] > 0 ) {
			// Video title check
			if ( $summary['videos_native'] > 0 && $summary['videos_with_title'] === 0 ) {
				$score -= 10;
				$issues[] = __( 'videos missing titles', 'digispot-ai' );
				$recommendations[] = __( 'Add titles to videos in media library for SEO', 'digispot-ai' );
			}
		}

		// --- FEATURED IMAGE CHECK ---

		if ( ! $summary['has_featured_image'] ) {
			$score -= 10;
			$issues[] = __( 'no featured image', 'digispot-ai' );
			$recommendations[] = __( 'Set a featured image for better social sharing and SEO', 'digispot-ai' );
		}

		// Determine severity — cap at warning (media heuristics are not critical SEO failures).
		$severity = 'success';
		if ( $score < 80 ) {
			$severity = 'warning';
		} elseif ( $score < 90 ) {
			$severity = 'info';
		}

		// Build message
		$message = '';
		if ( $score >= 90 ) {
			$message = sprintf( /* translators: 1: image count, 2: video count */ __( 'Media optimization is excellent (%1$s images, %2$s videos)', 'digispot-ai' ), $summary['image_count'], $summary['video_count'] );
		} else {
			$message = sprintf( /* translators: 1: issues, 2: issues */ __( '%1$s media issues found: %2$s', 'digispot-ai' ), count( $issues ), implode( ', ', array_slice( $issues, 0, 3 ) ) );
		}

		return array(
			'score'          => max( 0, $score ),
			'severity'       => $severity,
			'message'        => $message,
			'recommendation' => implode( "\n", $recommendations ),
		);
	}
}
