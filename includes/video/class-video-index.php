<?php
/**
 * Video index: the videos each published page shows, with the metadata
 * video schema and the video sitemap need.
 *
 * Post meta _digispot_videos (max MAX entries):
 *   {provider, video_id, embed_url, content_url, name, description, thumbnail_url,
 *    duration (seconds), upload_date, upload_date_source: provider|post, fetched_at, failed_at}
 *
 * Built from the rendered content the audit reads (Digispot_Audit_Source,
 * so builder and block videos count) after each page audit, and for pages
 * audited before this existed by a small backfill. Rebuilt every run, so a
 * removed video drops out. Provider metadata comes from WordPress's oEmbed
 * client and is kept for 30 days; a failed lookup keeps the previous values
 * and is retried after a day. Never runs on a visitor's request.
 *
 * Option digispot_video_schema {auto: true}; filter digispot_auto_video_schema.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Video_Index {

	const META         = '_digispot_videos';
	const OPTION       = 'digispot_video_schema';
	const BACKFILL     = 'digispot_video_backfill';
	const BACKFILL_CRON = 'digispot_video_backfill_run';
	const MAX          = 5;
	const FRESH        = 30 * DAY_IN_SECONDS;
	const RETRY        = DAY_IN_SECONDS;

	public static function init() {
		add_action( self::BACKFILL_CRON, array( __CLASS__, 'backfill_run' ) );
		if ( (int) get_option( self::BACKFILL, 0 ) >= 0 && ( is_admin() || wp_doing_cron() ) && ! wp_next_scheduled( self::BACKFILL_CRON ) ) {
			wp_schedule_single_event( time() + 120, self::BACKFILL_CRON );
		}
	}

	/* ------------------------------------------------------------ settings */

	public static function auto_on() {
		$saved = get_option( self::OPTION, array() );
		$on    = ! is_array( $saved ) || ! array_key_exists( 'auto', $saved ) || (bool) $saved['auto'];
		return (bool) apply_filters( 'digispot_auto_video_schema', $on );
	}

	public static function set_auto( $on ) {
		update_option( self::OPTION, array( 'auto' => (bool) $on ), true );
	}

	/* ------------------------------------------------------------ providers */

	/** @return Digispot_Video_Provider[] */
	private static function providers() {
		static $list = null;
		if ( null === $list ) {
			$dir = __DIR__ . '/providers/';
			require_once $dir . 'class-video-provider.php';
			foreach ( array( 'youtube', 'vimeo', 'dailymotion', 'self-hosted', 'generic' ) as $f ) {
				require_once $dir . 'class-video-provider-' . $f . '.php';
			}
			$list = array(
				new Digispot_Video_Provider_Youtube(),
				new Digispot_Video_Provider_Vimeo(),
				new Digispot_Video_Provider_Dailymotion(),
				new Digispot_Video_Provider_Self_Hosted(),
			);
		}
		return $list;
	}

	/**
	 * Provider and id for a detected video.
	 *
	 * @param array $video {type, provider, src} from Digispot_Video_Parser.
	 * @return array{0:Digispot_Video_Provider,1:string}|null
	 */
	private static function identify( array $video ) {
		$src = html_entity_decode( trim( (string) ( $video['src'] ?? '' ) ), ENT_QUOTES, 'UTF-8' );
		if ( '' === $src ) {
			return null;
		}
		if ( 0 === strpos( $src, '//' ) ) {
			$src = 'https:' . $src;
		} elseif ( 0 === strpos( $src, '/' ) ) {
			$src = home_url( $src );
		}
		foreach ( self::providers() as $provider ) {
			$id = $provider->match( $src );
			if ( '' !== $id ) {
				return array( $provider, $id, $src );
			}
		}
		$generic = ( new Digispot_Video_Provider_Generic() )->with_label( (string) ( $video['provider'] ?? 'other' ) );
		$id      = $generic->match( $src );
		return '' !== $id ? array( $generic, $id, $src ) : null;
	}

	/**
	 * Videos in rendered HTML, in page order, one per provider + id. Native
	 * <video> sources and posters are read here (the parser sees the tag only).
	 *
	 * @return array<int,array{0:Digispot_Video_Provider,1:string,2:string,poster:string}>
	 */
	public static function detect( $html ) {
		if ( ! class_exists( 'Digispot_Video_Parser' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-video-parser.php';
		}
		$found = array();
		$seen  = array();
		$add   = static function ( array $video, $poster = '' ) use ( &$found, &$seen ) {
			$hit = self::identify( $video );
			if ( ! $hit ) {
				return;
			}
			$key = $hit[0]->slug() . ':' . $hit[1];
			if ( isset( $seen[ $key ] ) ) {
				return;
			}
			$seen[ $key ]  = true;
			$hit['poster'] = $poster;
			$found[]       = $hit;
		};
		// Native players: src on the tag or on its first <source>, plus the poster.
		if ( preg_match_all( '#<video\b([^>]*)>(.*?)</video>#is', (string) $html, $vm, PREG_SET_ORDER ) ) {
			foreach ( $vm as $set ) {
				$src = self::attr( $set[1], 'src' );
				if ( '' === $src && preg_match( '#<source\b([^>]*)>#i', $set[2], $sm ) ) {
					$src = self::attr( $sm[1], 'src' );
				}
				$add( array( 'type' => 'native', 'provider' => 'self-hosted', 'src' => $src ), self::attr( $set[1], 'poster' ) );
			}
		}
		foreach ( Digispot_Video_Parser::from_html( (string) $html ) as $video ) {
			if ( 'native' !== ( $video['type'] ?? '' ) ) {
				$add( $video );
			}
		}
		// Embed blocks whose oEmbed lookup failed show the bare URL in their wrapper.
		if ( preg_match_all( '#<figure\b[^>]*\bwp-block-embed\b[^>]*>\s*<div class="wp-block-embed__wrapper">\s*(https?://[^\s<]+)\s*</div>#i', (string) $html, $em ) ) {
			foreach ( $em[1] as $url ) {
				// Only URLs a video provider owns (a failed tweet or song embed is not a video).
				foreach ( self::providers() as $provider ) {
					if ( 'self-hosted' !== $provider->slug() && '' !== $provider->match( $url ) ) {
						$add( array( 'type' => 'embed', 'provider' => $provider->slug(), 'src' => $url ) );
						break;
					}
				}
			}
		}
		// Page-builder video widgets that build the player in JavaScript keep
		// the URL in a JSON data-settings attribute (e.g. Elementor's video widget).
		if ( preg_match_all( '/\bdata-settings\s*=\s*(["\'])(.*?)\1/is', (string) $html, $dm ) ) {
			foreach ( $dm[2] as $raw ) {
				if ( false === stripos( $raw, 'video_type' ) ) {
					continue;
				}
				$settings = json_decode( html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ), true );
				if ( ! is_array( $settings ) || empty( $settings['video_type'] ) ) {
					continue;
				}
				$type = (string) $settings['video_type'];
				$url  = 'hosted' === $type
					? (string) ( $settings['hosted_url']['url'] ?? ( $settings['external_url']['url'] ?? '' ) )
					: (string) ( $settings[ $type . '_url' ] ?? '' );
				if ( '' !== $url ) {
					$add( array( 'type' => 'hosted' === $type ? 'native' : 'embed', 'provider' => $type, 'src' => $url ) );
				}
			}
		}
		return $found;
	}

	private static function attr( $attrs, $name ) {
		return preg_match( '/\b' . preg_quote( $name, '/' ) . '\s*=\s*(["\'])(.*?)\1/is', (string) $attrs, $m ) ? html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) : '';
	}

	/* ------------------------------------------------------------ index */

	/**
	 * Rebuild one post's video list (after its audit, or from the backfill).
	 *
	 * @param int                        $post_id Post.
	 * @param Digispot_Audit_Source|null $source  The audit's source (rendered content), or null to build one.
	 * @return array The stored list.
	 */
	public static function record( $post_id, $source = null ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			delete_post_meta( $post_id, self::META );
			return array();
		}
		if ( ! $source instanceof Digispot_Audit_Source ) {
			if ( ! class_exists( 'Digispot_Audit_Source' ) ) {
				require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-audit-source.php';
			}
			$source = new Digispot_Audit_Source( $post_id );
		}
		if ( $source->is_preview() ) {
			return self::get( $post_id );
		}
		$previous = array();
		foreach ( self::get( $post_id ) as $old ) {
			$previous[ $old['provider'] . ':' . $old['video_id'] ] = $old;
		}

		$list = array();
		foreach ( array_slice( self::detect( $source->content_html() ), 0, self::MAX ) as $hit ) {
			list( $provider, $id, $src ) = $hit;
			$key   = $provider->slug() . ':' . $id;
			$entry = $previous[ $key ] ?? array(
				'provider' => $provider->slug(),
				'video_id' => (string) $id,
			);
			$is_file              = 'self-hosted' === $provider->slug();
			$entry['embed_url']   = $is_file ? '' : esc_url_raw( $provider->embed( $id, $src ) );
			$entry['content_url'] = $is_file ? esc_url_raw( $src ) : '';
			$entry                = self::with_metadata( $entry, $provider, $id );
			if ( '' !== $hit['poster'] && empty( $entry['thumbnail_url'] ) ) {
				$entry['thumbnail_url'] = esc_url_raw( $hit['poster'] );
			}
			if ( empty( $entry['thumbnail_url'] ) ) {
				$fallback = $provider->fallback_thumbnail( $id );
				if ( '' !== $fallback ) {
					$entry['thumbnail_url'] = $fallback;
				}
			}
			$list[] = $entry;
		}

		if ( $list ) {
			update_post_meta( $post_id, self::META, $list );
		} else {
			delete_post_meta( $post_id, self::META );
		}
		return $list;
	}

	/** Provider metadata, fetched when missing or older than FRESH (not within RETRY of a failure). */
	private static function with_metadata( array $entry, Digispot_Video_Provider $provider, $id ) {
		$now     = time();
		$fetched = ! empty( $entry['fetched_at'] ) ? strtotime( $entry['fetched_at'] ) : 0;
		$failed  = ! empty( $entry['failed_at'] ) ? strtotime( $entry['failed_at'] ) : 0;
		if ( ( $fetched && $now - $fetched < self::FRESH ) || ( $failed && $now - $failed < self::RETRY ) ) {
			return $entry;
		}
		try {
			$meta = $provider->metadata( $id );
		} catch ( \Throwable $e ) {
			$meta = array();
		}
		if ( ! $meta ) {
			$entry['failed_at'] = gmdate( 'c', $now );
			return $entry;
		}
		foreach ( array( 'name', 'description', 'thumbnail_url', 'duration', 'upload_date' ) as $k ) {
			if ( isset( $meta[ $k ] ) && '' !== $meta[ $k ] ) {
				$entry[ $k ] = $meta[ $k ];
			}
		}
		$entry['upload_date_source'] = ! empty( $meta['upload_date'] ) ? 'provider' : ( $entry['upload_date_source'] ?? 'post' );
		$entry['fetched_at']         = gmdate( 'c', $now );
		unset( $entry['failed_at'] );
		return $entry;
	}

	/** @return array<int,array> The stored list for a post. */
	public static function get( $post_id ) {
		$list = get_post_meta( (int) $post_id, self::META, true );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : array();
	}

	/**
	 * A stored video completed with the page's fallbacks: name → post title,
	 * description → excerpt → name, thumbnail → featured image, upload date →
	 * publish date (upload_date_source post). thumbnail_url '' = no schema.
	 */
	public static function resolved( array $v, $post ) {
		$post  = get_post( $post );
		$title = $post ? html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' ) : '';
		$name  = trim( (string) ( $v['name'] ?? '' ) );
		$v['name'] = '' !== $name ? $name : $title;
		$desc = trim( (string) ( $v['description'] ?? '' ) );
		if ( '' === $desc && $post ) {
			$desc = trim( html_entity_decode( wp_strip_all_tags( get_the_excerpt( $post ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		$v['description'] = '' !== $desc ? wp_html_excerpt( $desc, 2000, '…' ) : $v['name'];
		if ( empty( $v['thumbnail_url'] ) && $post ) {
			$v['thumbnail_url'] = (string) get_the_post_thumbnail_url( $post, 'full' );
		}
		if ( empty( $v['upload_date'] ) && $post ) {
			$v['upload_date']        = get_the_date( 'c', $post );
			$v['upload_date_source'] = 'post';
		}
		return $v;
	}

	/** ISO 8601 duration (PT4M30S) for seconds, '' for none. */
	public static function iso_duration( $seconds ) {
		$s = (int) $seconds;
		if ( $s <= 0 ) {
			return '';
		}
		$h = intdiv( $s, 3600 );
		$m = intdiv( $s % 3600, 60 );
		$r = $s % 60;
		return 'PT' . ( $h ? $h . 'H' : '' ) . ( $m ? $m . 'M' : '' ) . ( $r || ( ! $h && ! $m ) ? $r . 'S' : '' );
	}

	/** The URL a video is known by (embed or file). */
	public static function url_of( array $v ) {
		return ! empty( $v['embed_url'] ) ? (string) $v['embed_url'] : (string) ( $v['content_url'] ?? '' );
	}

	/**
	 * VideoObject nodes for a page, skipping videos an explicit schema already
	 * describes ($known URLs). Videos without any thumbnail get none.
	 *
	 * @param WP_Post  $post      Page.
	 * @param string   $webpage   WebPage @id.
	 * @param string[] $known     URLs already in the page's own VideoObject(s).
	 * @return array[]
	 */
	public static function schema_nodes( $post, $webpage, array $known = array() ) {
		if ( ! self::auto_on() ) {
			return array();
		}
		$permalink = (string) get_permalink( $post );
		$known     = array_map( array( __CLASS__, 'url_key' ), $known );
		$nodes     = array();
		foreach ( self::get( $post->ID ) as $i => $v ) {
			$v = self::resolved( $v, $post );
			if ( empty( $v['thumbnail_url'] ) || in_array( self::url_key( self::url_of( $v ) ), $known, true ) ) {
				continue;
			}
			$node = array(
				'@type'        => 'VideoObject',
				'@id'          => $permalink . '#video-' . ( $i + 1 ),
				'name'         => $v['name'],
				'description'  => $v['description'],
				'thumbnailUrl' => $v['thumbnail_url'],
				'uploadDate'   => $v['upload_date'],
				'isPartOf'     => array( '@id' => $webpage ),
			);
			$duration = self::iso_duration( $v['duration'] ?? 0 );
			if ( '' !== $duration ) {
				$node['duration'] = $duration;
			}
			if ( ! empty( $v['embed_url'] ) ) {
				$node['embedUrl'] = $v['embed_url'];
			}
			if ( ! empty( $v['content_url'] ) ) {
				$node['contentUrl'] = $v['content_url'];
			}
			$nodes[] = $node;
		}
		return $nodes;
	}

	/** Comparable URL: no scheme, www, query or trailing slash; YouTube/Vimeo ids normalised. */
	public static function url_key( $url ) {
		$url = strtolower( trim( (string) $url ) );
		foreach ( self::providers() as $provider ) {
			$id = $provider->match( $url );
			if ( '' !== $id && 'self-hosted' !== $provider->slug() ) {
				return $provider->slug() . ':' . strtolower( $id );
			}
		}
		return rtrim( (string) preg_replace( '#^https?://(www\.)?|[?\#].*$#', '', $url ), '/' );
	}

	/* ------------------------------------------------------------ backfill */

	/**
	 * Index pages audited before the video index existed, a few per run,
	 * resuming from the stored post id (-1 = done).
	 *
	 * @return int Posts indexed.
	 */
	public static function backfill_batch( $limit = 10 ) {
		$cursor = (int) get_option( self::BACKFILL, 0 );
		if ( $cursor < 0 ) {
			return 0;
		}
		global $wpdb;
		$types = array_values( array_filter( (array) apply_filters( 'digispot_seo_supported_post_types', array( 'post', 'page' ) ), 'is_string' ) );
		if ( ! $types ) {
			update_option( self::BACKFILL, -1, false );
			return 0;
		}
		$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ID > %d ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
				array_merge( $types, array( $cursor, max( 1, (int) $limit ) ) )
			)
		);
		foreach ( $ids as $id ) {
			try {
				self::record( (int) $id );
			} catch ( \Throwable $e ) {
				if ( class_exists( 'Digispot_Logger' ) ) {
					Digispot_Logger::error( 'Video index failed', array( 'post_id' => (int) $id, 'error' => $e->getMessage() ) );
				}
			}
			$cursor = (int) $id;
		}
		update_option( self::BACKFILL, count( $ids ) < $limit ? -1 : $cursor, false );
		return count( $ids );
	}

	public static function backfill_run() {
		self::backfill_batch( 10 );
		if ( (int) get_option( self::BACKFILL, 0 ) >= 0 ) {
			wp_schedule_single_event( time() + 60, self::BACKFILL_CRON );
		}
	}
}
