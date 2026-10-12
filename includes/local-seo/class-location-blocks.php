<?php
/**
 * Location blocks and shortcodes: show the business details kept for schema
 * on the site itself. One render function per block, shared with its
 * shortcode:
 *
 *   digispot/location-details  [digispot_location]       name, address, phone, email, hours, directions
 *   digispot/opening-hours     [digispot_opening_hours]  hours table, today highlighted, open now
 *   digispot/location-map      [digispot_location_map]   map that loads only after a click
 *   digispot/locations         [digispot_locations]      every location, filter box, "Near me"
 *
 * Location: `locationId` / `id` attribute → the page's location
 * (_digispot_local_location) → the site's main location → the first one.
 * Locations are read once per request (see rows()).
 * No JSON-LD here: schema stays with the schema renderer. The style and
 * script (assets/css/location-blocks.css, assets/js/locations.js) load only
 * on pages that render one of these.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Location_Blocks {

	const STYLE  = 'digispot-location-blocks';
	const SCRIPT = 'digispot-locations';
	const DAYS   = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );

	/** @var DateTimeImmutable|null Test hook: "now" in the site timezone. */
	public static $now = null;

	/** @var array<int,array>|null Locations for this request, id => row. */
	private static $rows = null;

	/** @var bool Rendering as a block (the wrapper then carries the block's supports). */
	private static $in_block = false;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_data' ) );
	}

	public static function register() {
		wp_register_style( self::STYLE, DIGISPOT_AI_PLUGIN_URL . 'assets/css/location-blocks.css', array(), self::ver( 'assets/css/location-blocks.css' ) );
		wp_register_script( self::SCRIPT, DIGISPOT_AI_PLUGIN_URL . 'assets/js/locations.js', array(), self::ver( 'assets/js/locations.js' ), version_compare( get_bloginfo( 'version' ), '6.3', '>=' ) ? array( 'strategy' => 'defer', 'in_footer' => true ) : true );

		add_shortcode( 'digispot_location', array( __CLASS__, 'shortcode_details' ) );
		add_shortcode( 'digispot_opening_hours', array( __CLASS__, 'shortcode_hours' ) );
		add_shortcode( 'digispot_location_map', array( __CLASS__, 'shortcode_map' ) );
		add_shortcode( 'digispot_locations', array( __CLASS__, 'shortcode_locations' ) );

		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		$dir = dirname( __DIR__ ) . '/blocks/';
		foreach ( array( 'location-details' => 'render_details', 'opening-hours' => 'render_hours', 'location-map' => 'render_map', 'locations' => 'render_locations' ) as $folder => $render ) {
			register_block_type(
				$dir . $folder,
				array(
					'render_callback' => static function ( $attributes ) use ( $render ) {
						self::$in_block = true;
						try {
							return call_user_func( array( __CLASS__, $render ), $attributes );
						} finally {
							self::$in_block = false;
						}
					},
				)
			);
		}
	}

	private static function ver( $file ) {
		$path = DIGISPOT_AI_PLUGIN_DIR . $file;
		return file_exists( $path ) ? (string) filemtime( $path ) : DIGISPOT_AI_VERSION;
	}

	/** Location ids and names for the block sidebar picker (no other data). */
	public static function editor_data() {
		$list = array();
		foreach ( self::rows() as $id => $row ) {
			$list[] = array(
				'id'   => $id,
				'name' => $row['name'],
			);
		}
		wp_register_script( 'digispot-location-data', false, array(), DIGISPOT_AI_VERSION, false );
		wp_enqueue_script( 'digispot-location-data' );
		wp_add_inline_script( 'digispot-location-data', 'window.digispotLocations=' . wp_json_encode( $list ) . ';' );
	}

	/* ------------------------------------------------------------ data */

	/** Forget the per-request cache (tests, after a save). */
	public static function reset() {
		self::$rows = null;
	}

	/**
	 * id => normalised location, read once per request. Not kept in a
	 * persistent cache: the REST screen, the business profile and importers
	 * all write the table, and a stale address on the site is worse than one
	 * small query on pages that show these blocks.
	 *
	 * @return array<int,array>
	 */
	public static function rows() {
		if ( null !== self::$rows ) {
			return self::$rows;
		}
		self::$rows = array();
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_local_seo_data';
		if ( ! class_exists( 'Digispot_Database_Helper' ) || ! Digispot_Database_Helper::table_exists( $table ) ) {
			return self::$rows;
		}
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			$phones = json_decode( (string) $r['phone_numbers'], true );
			$phone  = '';
			foreach ( is_array( $phones ) ? $phones : array() as $p ) {
				$number = is_array( $p ) ? (string) ( $p['number'] ?? '' ) : (string) $p;
				if ( '' !== trim( $number ) ) {
					$phone = trim( $number );
					break;
				}
			}
			$areas = json_decode( (string) ( $r['areas_served'] ?? '' ), true );
			$mode  = class_exists( 'Digispot_Business_Profile' ) ? Digispot_Business_Profile::sanitize_service_mode( $r['service_mode'] ?? 'storefront' ) : 'storefront';
			self::$rows[ (int) $r['id'] ] = array(
				'id'       => (int) $r['id'],
				'name'     => html_entity_decode( (string) $r['business_name'], ENT_QUOTES, 'UTF-8' ),
				'street'   => (string) $r['street_address'],
				'city'     => (string) $r['city'],
				'region'   => (string) $r['state_province'],
				'postcode' => (string) ( $r['postal_code'] ?? '' ),
				'country'  => (string) $r['country'],
				'lat'      => is_numeric( $r['latitude'] ) ? (float) $r['latitude'] : null,
				'lng'      => is_numeric( $r['longitude'] ) ? (float) $r['longitude'] : null,
				'phone'    => $phone,
				'email'    => (string) $r['email'],
				'hours'    => (string) $r['business_hours'],
				'maps_url' => (string) ( $r['google_maps_url'] ?? '' ),
				'mode'     => $mode,
				'areas'    => is_array( $areas ) ? array_values( array_filter( array_map( 'strval', $areas ) ) ) : array(),
			);
		}
		return self::$rows;
	}

	/** The location for a block: attribute → page → site main → first. */
	public static function resolve( $location_id = 0 ) {
		$rows = self::rows();
		if ( ! $rows ) {
			return null;
		}
		$location_id = (int) $location_id;
		if ( $location_id > 0 ) {
			return $rows[ $location_id ] ?? null;
		}
		$page = (int) get_post_meta( (int) get_the_ID(), '_digispot_local_location', true );
		if ( $page && isset( $rows[ $page ] ) ) {
			return $rows[ $page ];
		}
		$site = function_exists( 'digispot_local_locations' ) ? (int) digispot_local_locations()['site'] : 0;
		if ( $site && isset( $rows[ $site ] ) ) {
			return $rows[ $site ];
		}
		return reset( $rows );
	}

	/** The street address is public only for storefront businesses. */
	private static function shows_street( array $loc ) {
		return 'storefront' === $loc['mode'];
	}

	/* ------------------------------------------------------------ hours */

	/**
	 * Hours as day index (0 = Sunday) => ['closed' => bool, 'all_day' => bool,
	 * 'ranges' => [[open_min, close_min], …]], or null when they cannot be read.
	 * Accepts full or short day names and ranges ("mon-sat"), and values like
	 * "09:00-17:00", "9:00 AM - 5:00 PM", "Closed", "24 Hours" or {open, close}.
	 */
	public static function parse_hours( $json ) {
		$raw = json_decode( (string) $json, true );
		if ( ! is_array( $raw ) || ! $raw ) {
			return null;
		}
		$short = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );
		$days  = array();
		foreach ( $raw as $key => $value ) {
			$targets = array();
			foreach ( preg_split( '/\s*,\s*/', strtolower( (string) $key ) ) as $part ) {
				$ends = array_map(
					static function ( $d ) use ( $short ) {
						$i = array_search( substr( trim( $d ), 0, 3 ), $short, true );
						return false === $i ? -1 : (int) $i;
					},
					explode( '-', $part, 2 )
				);
				if ( in_array( -1, $ends, true ) ) {
					return null;
				}
				if ( 1 === count( $ends ) ) {
					$targets[] = $ends[0];
				} else {
					for ( $d = $ends[0], $n = 0; $n < 7; $d = ( $d + 1 ) % 7, $n++ ) {
						$targets[] = $d;
						if ( $d === $ends[1] ) {
							break;
						}
					}
				}
			}
			$day = self::parse_day_value( $value );
			if ( null === $day ) {
				return null;
			}
			foreach ( $targets as $t ) {
				$days[ $t ] = $day;
			}
		}
		for ( $d = 0; $d < 7; $d++ ) {
			if ( ! isset( $days[ $d ] ) ) {
				$days[ $d ] = array( 'closed' => true, 'all_day' => false, 'ranges' => array() );
			}
		}
		ksort( $days );
		return $days;
	}

	private static function parse_day_value( $value ) {
		if ( is_array( $value ) ) {
			$value = ( isset( $value['open'], $value['close'] ) && '' !== $value['open'] ) ? $value['open'] . '-' . $value['close'] : 'closed';
		}
		$text = strtolower( trim( (string) $value ) );
		if ( '' === $text || false !== strpos( $text, 'closed' ) ) {
			return array( 'closed' => true, 'all_day' => false, 'ranges' => array() );
		}
		if ( preg_match( '/24\s*(h|hours)|24\/7|open\s+24/', $text ) ) {
			return array( 'closed' => false, 'all_day' => true, 'ranges' => array() );
		}
		$ranges = array();
		foreach ( preg_split( '/\s*[,;]\s*/', $text ) as $span ) {
			if ( ! preg_match( '/^(.+?)\s*(?:-|–|—|to)\s*(.+)$/u', $span, $m ) ) {
				return null;
			}
			$open  = self::minutes( $m[1] );
			$close = self::minutes( $m[2] );
			if ( null === $open || null === $close ) {
				return null;
			}
			$ranges[] = array( $open, 0 === $close ? 1440 : $close );
		}
		return array( 'closed' => false, 'all_day' => false, 'ranges' => $ranges );
	}

	/** "9:00 AM", "17:30", "9am" → minutes after midnight. */
	private static function minutes( $text ) {
		if ( ! preg_match( '/^(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm|a\.m\.|p\.m\.)?$/i', trim( $text ), $m ) ) {
			return null;
		}
		$h   = (int) $m[1];
		$min = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 0;
		$ap  = isset( $m[3] ) ? strtolower( str_replace( '.', '', $m[3] ) ) : '';
		if ( 'pm' === $ap && $h < 12 ) {
			$h += 12;
		} elseif ( 'am' === $ap && 12 === $h ) {
			$h = 0;
		}
		return ( $h > 24 || $min > 59 ) ? null : $h * 60 + $min;
	}

	private static function now() {
		return self::$now instanceof DateTimeImmutable ? self::$now : new DateTimeImmutable( 'now', wp_timezone() );
	}

	/** Open right now, in the site timezone (overnight hours carry to the next day). */
	public static function is_open( array $days ) {
		$now = self::now();
		$d   = (int) $now->format( 'w' );
		$min = (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' );
		$today = $days[ $d ];
		if ( $today['all_day'] ) {
			return true;
		}
		foreach ( $today['ranges'] as $r ) {
			if ( $r[1] > $r[0] ? ( $min >= $r[0] && $min < $r[1] ) : ( $min >= $r[0] ) ) {
				return true;
			}
		}
		foreach ( $days[ ( $d + 6 ) % 7 ]['ranges'] as $r ) {
			if ( $r[1] <= $r[0] && $min < $r[1] ) {
				return true;
			}
		}
		return false;
	}

	private static function format_minutes( $minutes ) {
		$date = self::now()->setTime( intdiv( $minutes % 1440, 60 ), $minutes % 60 );
		return wp_date( (string) get_option( 'time_format', 'g:i a' ), $date->getTimestamp(), wp_timezone() );
	}

	/** Hours table HTML, week starting on the site's start_of_week. */
	public static function hours_html( array $days, $open_now = true ) {
		global $wp_locale;
		$start = (int) get_option( 'start_of_week', 1 );
		$today = (int) self::now()->format( 'w' );
		$rows  = '';
		for ( $i = 0; $i < 7; $i++ ) {
			$d    = ( $start + $i ) % 7;
			$day  = $days[ $d ];
			$name = $wp_locale ? $wp_locale->get_weekday( $d ) : ucfirst( self::DAYS[ $d ] );
			if ( $day['all_day'] ) {
				$text = __( 'Open 24 hours', 'digispot-ai' );
			} elseif ( $day['closed'] || ! $day['ranges'] ) {
				$text = __( 'Closed', 'digispot-ai' );
			} else {
				$parts = array();
				foreach ( $day['ranges'] as $r ) {
					$parts[] = self::format_minutes( $r[0] ) . '–' . self::format_minutes( $r[1] );
				}
				$text = implode( ', ', $parts );
			}
			$rows .= '<tr class="digispot-hours__day' . ( $d === $today ? ' digispot-hours__day--today' : '' ) . '"><th scope="row">' . esc_html( $name ) . '</th><td>' . esc_html( $text ) . '</td></tr>';
		}
		$status = '';
		if ( $open_now ) {
			$open   = self::is_open( $days );
			$status = '<p class="digispot-hours__status digispot-hours__status--' . ( $open ? 'open' : 'closed' ) . '">' . esc_html( $open ? __( 'Open now', 'digispot-ai' ) : __( 'Closed now', 'digispot-ai' ) ) . '</p>';
		}
		return $status . '<table class="digispot-hours"><tbody>' . $rows . '</tbody></table>';
	}

	/* ------------------------------------------------------------ pieces */

	private static function address_html( array $loc ) {
		if ( ! self::shows_street( $loc ) ) {
			if ( ! $loc['areas'] ) {
				return '';
			}
			/* translators: %s: comma-separated places the business serves */
			return '<p class="digispot-location__areas">' . esc_html( sprintf( __( 'Serves: %s', 'digispot-ai' ), implode( ', ', $loc['areas'] ) ) ) . '</p>';
		}
		$lines = array_filter(
			array(
				$loc['street'],
				trim( implode( ' ', array_filter( array( $loc['postcode'], $loc['city'] ) ) ) ),
				$loc['region'],
				$loc['country'],
			),
			static function ( $v ) {
				return '' !== trim( (string) $v );
			}
		);
		return $lines ? '<address class="digispot-location__address">' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</address>' : '';
	}

	/**
	 * The map pin is as private as the street: a business that travels to
	 * customers (or is online only) never publishes its coordinates, so no
	 * map, directions link or "Near me" point is built from them.
	 */
	public static function has_public_point( array $loc ) {
		return self::shows_street( $loc ) && null !== $loc['lat'] && null !== $loc['lng'];
	}

	/** Directions link: coordinates, else the address text (storefront only). */
	public static function directions_url( array $loc ) {
		if ( self::has_public_point( $loc ) ) {
			$dest = $loc['lat'] . ',' . $loc['lng'];
		} elseif ( self::shows_street( $loc ) && '' !== $loc['street'] ) {
			$dest = implode( ', ', array_filter( array( $loc['street'], $loc['city'], $loc['country'] ) ) );
		} else {
			return '';
		}
		return 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $dest );
	}

	/** Keyless map embed URL, or '' when the location has no place to show. */
	public static function embed_url( array $loc ) {
		if ( self::has_public_point( $loc ) ) {
			$q = $loc['lat'] . ',' . $loc['lng'];
		} elseif ( self::shows_street( $loc ) && '' !== $loc['street'] ) {
			$q = implode( ', ', array_filter( array( $loc['name'], $loc['street'], $loc['city'], $loc['country'] ) ) );
		} else {
			return '';
		}
		return 'https://maps.google.com/maps?q=' . rawurlencode( $q ) . '&z=15&output=embed';
	}

	private static function flag( $attrs, $key, $default ) {
		if ( ! array_key_exists( $key, (array) $attrs ) ) {
			return $default;
		}
		$v = $attrs[ $key ];
		return is_bool( $v ) ? $v : ! in_array( strtolower( trim( (string) $v ) ), array( '0', 'no', 'false', 'off', '' ), true );
	}

	private static function wrap( $class, $inner, $extra = array() ) {
		self::assets();
		$attrs = array( 'class' => $class ) + $extra;
		// As a block, the wrapper carries the block's alignment and colours.
		$html_attrs = self::$in_block && function_exists( 'get_block_wrapper_attributes' )
			? get_block_wrapper_attributes( $attrs )
			: implode(
				' ',
				array_map(
					static function ( $k, $v ) {
						return $k . '="' . esc_attr( $v ) . '"';
					},
					array_keys( $attrs ),
					$attrs
				)
			);
		return '<div ' . $html_attrs . '>' . $inner . '</div>';
	}

	private static function assets( $script = false ) {
		wp_enqueue_style( self::STYLE );
		if ( $script ) {
			wp_enqueue_script( self::SCRIPT );
		}
	}

	private static function editor_hint() {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'edit_posts' ) ) {
			return '<p class="digispot-location__hint">' . esc_html__( 'Add your business address in Local SEO to show it here.', 'digispot-ai' ) . '</p>';
		}
		return '';
	}

	/* ------------------------------------------------------------ renders */

	public static function render_details( $attrs ) {
		$attrs = (array) $attrs;
		$loc   = self::resolve( $attrs['locationId'] ?? 0 );
		if ( ! $loc ) {
			return self::editor_hint();
		}
		$html = '';
		if ( self::flag( $attrs, 'showName', true ) ) {
			$html .= '<p class="digispot-location__name"><strong>' . esc_html( $loc['name'] ) . '</strong></p>';
		}
		if ( self::flag( $attrs, 'showAddress', true ) ) {
			$html .= self::address_html( $loc );
		}
		$contact = '';
		if ( self::flag( $attrs, 'showPhone', true ) && '' !== $loc['phone'] ) {
			$tel      = preg_replace( '/[^\d+]/', '', $loc['phone'] );
			$contact .= '<li><a href="' . esc_url( 'tel:' . $tel, array( 'tel' ) ) . '">' . esc_html( $loc['phone'] ) . '</a></li>';
		}
		if ( self::flag( $attrs, 'showEmail', true ) && is_email( $loc['email'] ) ) {
			$contact .= '<li><a href="' . esc_url( 'mailto:' . $loc['email'], array( 'mailto' ) ) . '">' . esc_html( $loc['email'] ) . '</a></li>';
		}
		if ( self::flag( $attrs, 'showDirections', true ) ) {
			$url = self::directions_url( $loc );
			if ( '' !== $url ) {
				$contact .= '<li><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get directions', 'digispot-ai' ) . '</a></li>';
			}
		}
		if ( '' !== $contact ) {
			$html .= '<ul class="digispot-location__contact">' . $contact . '</ul>';
		}
		if ( self::flag( $attrs, 'showHours', false ) ) {
			$days = self::parse_hours( $loc['hours'] );
			if ( $days ) {
				$html .= self::hours_html( $days, self::flag( $attrs, 'showOpenNow', true ) );
			}
		}
		return '' === $html ? '' : self::wrap( 'digispot-location', $html );
	}

	public static function render_hours( $attrs ) {
		$attrs = (array) $attrs;
		$loc   = self::resolve( $attrs['locationId'] ?? 0 );
		$days  = $loc ? self::parse_hours( $loc['hours'] ) : null;
		if ( ! $days ) {
			return $loc ? '' : self::editor_hint();
		}
		return self::wrap( 'digispot-opening-hours', self::hours_html( $days, self::flag( $attrs, 'showOpenNow', true ) ) );
	}

	public static function render_map( $attrs ) {
		$attrs = (array) $attrs;
		$loc   = self::resolve( $attrs['locationId'] ?? 0 );
		$src   = $loc ? self::embed_url( $loc ) : '';
		if ( '' === $src ) {
			return $loc ? '' : self::editor_hint();
		}
		$height = max( 150, min( 800, (int) ( $attrs['height'] ?? 320 ) ) );
		self::assets( true );
		$inner  = '<div class="digispot-location-map__placeholder">'
			. self::address_html( $loc )
			. '<button type="button" class="digispot-location-map__show">' . esc_html__( 'Show map', 'digispot-ai' ) . '</button>'
			. '<p class="digispot-location-map__note">' . esc_html__( 'The map is loaded from Google Maps when you click.', 'digispot-ai' ) . '</p>'
			. '</div>';
		return self::wrap(
			'digispot-location-map',
			$inner,
			array(
				'data-src'    => $src,
				/* translators: %s: business name */
				'data-title'  => sprintf( __( 'Map: %s', 'digispot-ai' ), $loc['name'] ),
				'data-height' => (string) $height,
				'style'       => 'min-height:' . $height . 'px',
			)
		);
	}

	public static function render_locations( $attrs ) {
		$attrs = (array) $attrs;
		$rows  = self::rows();
		if ( ! $rows ) {
			return self::editor_hint();
		}
		$group  = self::flag( $attrs, 'groupByCity', false );
		$unit   = in_array( $attrs['unit'] ?? '', array( 'km', 'mi' ), true ) ? $attrs['unit'] : ( in_array( get_locale(), array( 'en_US', 'en_GB' ), true ) ? 'mi' : 'km' );
		$points = array();
		$cards  = array();
		foreach ( $rows as $loc ) {
			$search = strtolower( implode( ' ', array( $loc['name'], $loc['city'], $loc['postcode'], $loc['region'] ) ) );
			$card   = '<li class="digispot-locations__card" data-id="' . (int) $loc['id'] . '" data-search="' . esc_attr( $search ) . '">'
				. '<p class="digispot-location__name"><strong>' . esc_html( $loc['name'] ) . '</strong> <span class="digispot-locations__distance" aria-live="polite"></span></p>'
				. self::address_html( $loc );
			$links = '';
			if ( '' !== $loc['phone'] ) {
				$links .= '<a href="' . esc_url( 'tel:' . preg_replace( '/[^\d+]/', '', $loc['phone'] ), array( 'tel' ) ) . '">' . esc_html( $loc['phone'] ) . '</a>';
			}
			$dir = self::directions_url( $loc );
			if ( '' !== $dir ) {
				$links .= ( '' !== $links ? ' · ' : '' ) . '<a href="' . esc_url( $dir ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get directions', 'digispot-ai' ) . '</a>';
			}
			$card .= '' !== $links ? '<p class="digispot-locations__links">' . $links . '</p>' : '';
			$card .= '</li>';
			$cards[ $group ? ( '' !== $loc['city'] ? $loc['city'] : __( 'Other', 'digispot-ai' ) ) : '' ][] = $card;
			if ( self::has_public_point( $loc ) ) {
				$points[] = array(
					'id'   => (int) $loc['id'],
					'name' => $loc['name'],
					'lat'  => $loc['lat'],
					'lng'  => $loc['lng'],
				);
			}
		}
		ksort( $cards );
		$list = '';
		foreach ( $cards as $city => $items ) {
			$list .= ( '' !== $city ? '<h3 class="digispot-locations__city">' . esc_html( $city ) . '</h3>' : '' ) . '<ul class="digispot-locations__list">' . implode( '', $items ) . '</ul>';
		}
		$tools = '';
		if ( self::flag( $attrs, 'showFilter', true ) && count( $rows ) > 1 ) {
			$tools .= '<label class="digispot-locations__filter"><span>' . esc_html__( 'Find a location', 'digispot-ai' ) . '</span><input type="search" placeholder="' . esc_attr__( 'Name, city or postcode', 'digispot-ai' ) . '"></label>';
		}
		if ( self::flag( $attrs, 'showNearMe', true ) && $points ) {
			$tools .= '<button type="button" class="digispot-locations__near">' . esc_html__( 'Near me', 'digispot-ai' ) . '</button>';
		}
		self::assets( '' !== $tools );
		return self::wrap(
			'digispot-locations',
			( '' !== $tools ? '<div class="digispot-locations__tools">' . $tools . '</div>' : '' ) . $list,
			array(
				'data-digispot-locations' => (string) wp_json_encode( $points ),
				'data-unit'               => $unit,
				'data-unit-label'         => 'mi' === $unit ? _x( 'mi', 'miles, short', 'digispot-ai' ) : _x( 'km', 'kilometres, short', 'digispot-ai' ),
			)
		);
	}

	/* ------------------------------------------------------------ shortcodes */

	private static function sc_attrs( $atts, array $map ) {
		$atts = is_array( $atts ) ? $atts : array();
		$out  = array( 'locationId' => (int) ( $atts['id'] ?? 0 ) );
		foreach ( $map as $short => $attr ) {
			if ( array_key_exists( $short, $atts ) ) {
				$out[ $attr ] = $atts[ $short ];
			}
		}
		return $out;
	}

	public static function shortcode_details( $atts ) {
		return self::render_details( self::sc_attrs( $atts, array( 'name' => 'showName', 'address' => 'showAddress', 'phone' => 'showPhone', 'email' => 'showEmail', 'hours' => 'showHours', 'directions' => 'showDirections', 'open_now' => 'showOpenNow' ) ) );
	}

	public static function shortcode_hours( $atts ) {
		return self::render_hours( self::sc_attrs( $atts, array( 'open_now' => 'showOpenNow' ) ) );
	}

	public static function shortcode_map( $atts ) {
		return self::render_map( self::sc_attrs( $atts, array( 'height' => 'height' ) ) );
	}

	public static function shortcode_locations( $atts ) {
		return self::render_locations( self::sc_attrs( $atts, array( 'group' => 'groupByCity', 'filter' => 'showFilter', 'near_me' => 'showNearMe', 'unit' => 'unit' ) ) );
	}
}
