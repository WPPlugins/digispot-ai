<?php
/**
 * Analytics tag: installs the owner's Google Analytics 4 tag with consent
 * defaults, plus the events Google's Enhanced Measurement does not collect
 * (phone/email clicks, form submissions, shop events). Module
 * `analytics_tag`, default off.
 *
 * Option `digispot_analytics_tag`:
 *   enabled, measurement_id, exclude_roles, consent_mode,
 *   events {contact_clicks, forms, shop},
 *   detected {checked_at, found, source, ok}  (set by detect(), never on a visitor request)
 *
 * The tag prints only when every guard in should_print() passes.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Analytics_Tag {

	const OPTION        = 'digispot_analytics_tag';
	const HANDLE        = 'digispot-gtag';
	const EVENTS_HANDLE = 'digispot-analytics-events';
	/** Query arg the detection fetch adds so our own tag stays out of it. */
	const PROBE_ARG = 'digispot_tag_probe';

	/** Consent defaults are "denied" here (EEA, UK, Switzerland). */
	const CONSENT_REGIONS = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IS', 'IE', 'IT', 'LV', 'LI', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'CH' );

	/** @var string|null Test hook: environment type (null = wp_get_environment_type()). */
	public static $environment = null;

	private static function environment() {
		return null === self::$environment ? wp_get_environment_type() : (string) self::$environment;
	}

	/* ------------------------------------------------------------ settings */

	public static function defaults() {
		return array(
			'enabled'        => false,
			'measurement_id' => '',
			'exclude_roles'  => array( 'administrator', 'editor' ),
			'consent_mode'   => true,
			'events'         => array(
				'contact_clicks' => true,
				'forms'          => true,
				'shop'           => true,
			),
			'detected'       => array(
				'checked_at' => '',
				'ok'         => false,
				'found'      => false,
				'source'     => '',
				// Google Tag Manager is on the page: it may load GA4 itself, which
				// the page doesn't show. Not a block (many containers don't), a warning.
				'gtm'        => false,
			),
		);
	}

	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = self::defaults();
		foreach ( array( 'enabled', 'consent_mode' ) as $key ) {
			if ( array_key_exists( $key, $saved ) ) {
				$out[ $key ] = (bool) $saved[ $key ];
			}
		}
		if ( isset( $saved['measurement_id'] ) && self::valid_id( $saved['measurement_id'] ) ) {
			$out['measurement_id'] = strtoupper( (string) $saved['measurement_id'] );
		}
		if ( isset( $saved['exclude_roles'] ) && is_array( $saved['exclude_roles'] ) ) {
			$out['exclude_roles'] = array_values( array_filter( $saved['exclude_roles'], 'is_string' ) );
		}
		foreach ( array_keys( $out['events'] ) as $key ) {
			if ( isset( $saved['events'][ $key ] ) ) {
				$out['events'][ $key ] = (bool) $saved['events'][ $key ];
			}
		}
		if ( isset( $saved['detected'] ) && is_array( $saved['detected'] ) ) {
			$out['detected'] = array_merge( $out['detected'], array_intersect_key( $saved['detected'], $out['detected'] ) );
		}
		return $out;
	}

	/** A GA4 measurement ID: G- followed by letters and digits. */
	public static function valid_id( $id ) {
		return is_string( $id ) && (bool) preg_match( '/^G-[A-Z0-9]{4,20}$/i', trim( $id ) );
	}

	/**
	 * Save the keys present in $input.
	 *
	 * @return array|WP_Error Saved settings, or an error for a bad measurement ID.
	 */
	public static function save( array $input ) {
		$next = self::settings();
		if ( array_key_exists( 'measurement_id', $input ) ) {
			$id = strtoupper( trim( (string) $input['measurement_id'] ) );
			if ( '' !== $id && ! self::valid_id( $id ) ) {
				return new WP_Error( 'bad_measurement_id', __( 'A measurement ID starts with G- followed by letters and numbers, for example G-AB12CD34EF.', 'digispot-ai' ), array( 'status' => 400 ) );
			}
			$next['measurement_id'] = $id;
		}
		foreach ( array( 'enabled', 'consent_mode' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$next[ $key ] = (bool) $input[ $key ];
			}
		}
		if ( array_key_exists( 'exclude_roles', $input ) ) {
			$roles                 = array_keys( wp_roles()->get_names() );
			$next['exclude_roles'] = array_values( array_intersect( array_map( 'strval', (array) $input['exclude_roles'] ), $roles ) );
		}
		if ( isset( $input['events'] ) && is_array( $input['events'] ) ) {
			foreach ( array_keys( $next['events'] ) as $key ) {
				if ( array_key_exists( $key, $input['events'] ) ) {
					$next['events'][ $key ] = (bool) $input['events'][ $key ];
				}
			}
		}
		update_option( self::OPTION, $next, true );
		return $next;
	}

	private static function store_detected( array $detected ) {
		$all             = self::settings();
		$all['detected'] = $detected;
		update_option( self::OPTION, $all, true );
	}

	/* ------------------------------------------------------------ measurement ID */

	/**
	 * The web stream's measurement ID for the connected Analytics property,
	 * read with the existing Analytics permission. '' when not connected, no
	 * property is chosen or Google does not answer; the owner then types it.
	 */
	public static function lookup_measurement_id() {
		if ( ! function_exists( 'digispot_init_google_oauth' ) ) {
			return '';
		}
		$oauth    = digispot_init_google_oauth();
		$status   = $oauth->get_connection_status( 'analytics' );
		$property = is_array( $status ) ? (string) ( $status['selected_property'] ?? '' ) : '';
		$digits   = preg_replace( '/\D+/', '', $property );
		if ( '' === $digits ) {
			return '';
		}
		$token = $oauth->get_access_token( 'analytics' );
		if ( is_wp_error( $token ) || '' === (string) $token ) {
			return '';
		}
		$response = wp_remote_get(
			'https://analyticsadmin.googleapis.com/v1beta/properties/' . $digits . '/dataStreams',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
				'timeout' => 8,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		$body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$streams = isset( $body['dataStreams'] ) && is_array( $body['dataStreams'] ) ? $body['dataStreams'] : array();
		$host    = strtolower( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$first   = '';
		foreach ( $streams as $stream ) {
			$id = (string) ( $stream['webStreamData']['measurementId'] ?? '' );
			if ( ! self::valid_id( $id ) ) {
				continue;
			}
			$uri        = (string) ( $stream['webStreamData']['defaultUri'] ?? '' );
			$stream_host = strtolower( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( false === strpos( $uri, '://' ) ? 'https://' . $uri : $uri, PHP_URL_HOST ) ) );
			if ( $stream_host === $host ) {
				return strtoupper( $id );
			}
			if ( '' === $first ) {
				$first = strtoupper( $id );
			}
		}
		return $first;
	}

	/** Whether Analytics is connected (for the UI and the audit fix). */
	public static function analytics_connected() {
		if ( ! function_exists( 'digispot_init_google_oauth' ) ) {
			return false;
		}
		$status = digispot_init_google_oauth()->get_connection_status( 'analytics' );
		return is_array( $status ) && '' !== (string) ( $status['selected_property'] ?? '' );
	}

	/* ------------------------------------------------------------ detection */

	/**
	 * Fetch the home page without our tag and look for another GA4 tag.
	 * Admin, REST and cron only; never on a visitor's request.
	 *
	 * @param string|null $html Page HTML to read instead of fetching (tests).
	 * @return array {checked_at, ok, found, source}
	 */
	public static function detect( $html = null ) {
		if ( null === $html ) {
			if ( ! class_exists( 'Digispot_Page_Fetcher' ) ) {
				require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';
			}
			$res  = Digispot_Page_Fetcher::fetch( add_query_arg( self::PROBE_ARG, '1', home_url( '/' ) ), array( 'bust_cache' => true, 'timeout' => 15 ) );
			$html = 200 === (int) $res['status'] ? (string) $res['html'] : '';
		}
		$detected = array(
			'checked_at' => gmdate( 'c' ),
			'ok'         => '' !== $html,
			'found'      => false,
			'source'     => '',
			'gtm'        => false,
		);
		if ( '' !== $html ) {
			if ( ! class_exists( 'Digispot_Tag_Detector' ) ) {
				require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-tag-detector.php';
			}
			$found = Digispot_Tag_Detector::detect( $html );
			$detected['gtm'] = ! empty( $found['gtm'] ) && empty( $found['ga4'] );
			if ( ! empty( $found['ga4'] ) ) {
				$detected['found']  = true;
				$detected['source'] = $found['plugins'] ? implode( ', ', $found['plugins'] ) : __( 'another plugin or your theme', 'digispot-ai' );
			}
		}
		self::store_detected( $detected );
		return $detected;
	}

	/** Daily re-check after the site audit, while the tag is switched on. */
	public static function recheck_after_audit() {
		$s = self::settings();
		if ( $s['enabled'] && self::module_on() ) {
			self::detect();
		}
	}

	/* ------------------------------------------------------------ output */

	public static function module_on() {
		return function_exists( 'digispot_module_enabled' ) && digispot_module_enabled( 'analytics_tag' );
	}

	/** Wire the front end (module on only). */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 5 );
		add_action( 'digispot_site_audit_complete', array( __CLASS__, 'recheck_after_audit' ) );
		add_filter( 'wp_consent_api_registered_' . plugin_basename( DIGISPOT_AI_PLUGIN_DIR . 'digispot-ai.php' ), '__return_true' );
	}

	/**
	 * Every guard that must pass before the tag prints, and the first that
	 * failed ('' when all pass).
	 */
	public static function blocked_by() {
		$s = self::settings();
		if ( ! self::module_on() || ! $s['enabled'] ) {
			return 'off';
		}
		if ( ! self::valid_id( $s['measurement_id'] ) ) {
			return 'no_id';
		}
		if ( ! empty( $s['detected']['found'] ) ) {
			return 'other_tag';
		}
		if ( is_admin() || is_preview() || is_customize_preview() || wp_is_json_request() || is_feed() ) {
			return 'context';
		}
		if ( isset( $_GET[ self::PROBE_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only suppresses output.
			return 'probe';
		}
		if ( 'production' !== self::environment() && ! apply_filters( 'digispot_analytics_tag_force', false ) ) {
			return 'environment';
		}
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( array_intersect( (array) $user->roles, $s['exclude_roles'] ) ) {
				return 'role';
			}
		}
		return '';
	}

	public static function enqueue() {
		if ( '' !== self::blocked_by() ) {
			return;
		}
		$s  = self::settings();
		$id = $s['measurement_id'];

		$args = version_compare( get_bloginfo( 'version' ), '6.3', '>=' )
			? array( 'strategy' => 'async', 'in_footer' => false )
			: false;
		wp_register_script( self::HANDLE, 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $id ), array(), null, $args ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's loader must not carry a version arg.
		if ( false === $args ) {
			add_filter( 'script_loader_tag', array( __CLASS__, 'async_attribute' ), 10, 2 );
		}
		wp_add_inline_script( self::HANDLE, self::inline_setup( $s ), 'before' );
		wp_enqueue_script( self::HANDLE );

		$events = self::events_config( $s );
		if ( $events ) {
			$file = DIGISPOT_AI_PLUGIN_DIR . 'assets/js/analytics-events.js';
			$ver  = file_exists( $file ) ? (string) filemtime( $file ) : DIGISPOT_AI_VERSION;
			wp_register_script( self::EVENTS_HANDLE, DIGISPOT_AI_PLUGIN_URL . 'assets/js/analytics-events.js', array( self::HANDLE ), $ver, false === $args ? true : array( 'strategy' => 'defer', 'in_footer' => true ) );
			wp_add_inline_script( self::EVENTS_HANDLE, 'window.digispotAnalyticsEvents=' . wp_json_encode( $events ) . ';', 'before' );
			wp_enqueue_script( self::EVENTS_HANDLE );
		}
	}

	/** WordPress 6.0–6.2: add async by hand. */
	public static function async_attribute( $tag, $handle ) {
		if ( self::HANDLE !== $handle || false !== strpos( $tag, ' async' ) ) {
			return $tag;
		}
		return str_replace( ' src=', ' async src=', $tag );
	}

	/**
	 * Data layer, consent defaults (before anything else), WP Consent API
	 * bridge, then js/config.
	 */
	public static function inline_setup( array $s ) {
		$id  = $s['measurement_id'];
		$js  = 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}';
		if ( $s['consent_mode'] ) {
			$denied  = array(
				'ad_storage'         => 'denied',
				'ad_user_data'       => 'denied',
				'ad_personalization' => 'denied',
				'analytics_storage'  => 'denied',
				'region'             => self::CONSENT_REGIONS,
				'wait_for_update'    => 500,
			);
			$granted = array(
				'ad_storage'         => 'granted',
				'ad_user_data'       => 'granted',
				'ad_personalization' => 'granted',
				'analytics_storage'  => 'granted',
			);
			$js .= "gtag('consent','default'," . wp_json_encode( $denied ) . ');';
			$js .= "gtag('consent','default'," . wp_json_encode( $granted ) . ');';
			// WP Consent API (when a consent plugin provides it): follow its categories.
			$js .= '(function(){var m={statistics:["analytics_storage"],marketing:["ad_storage","ad_user_data","ad_personalization"]};'
				. 'function u(c,v){var o={};(m[c]||[]).forEach(function(k){o[k]=v==="allow"||v==="granted"||v===true?"granted":"denied";});if(Object.keys(o).length){gtag("consent","update",o);}}'
				. 'if(typeof window.wp_has_consent==="function"){Object.keys(m).forEach(function(c){u(c,window.wp_has_consent(c)?"granted":"denied");});}'
				. 'document.addEventListener("wp_listen_for_consent_change",function(e){var d=e.detail||{};Object.keys(d).forEach(function(c){u(c,d[c]);});});})();';
		}
		$js .= "gtag('js',new Date());gtag('config'," . wp_json_encode( $id ) . ');';
		return $js;
	}

	/**
	 * Settings for the events script, or null when no event is on or has
	 * anything to listen to on this site.
	 */
	public static function events_config( array $s ) {
		$config = array(
			'contact' => ! empty( $s['events']['contact_clicks'] ),
			'forms'   => array(),
			'shop'    => false,
		);
		if ( ! empty( $s['events']['forms'] ) ) {
			foreach ( Digispot_Analytics_Providers::active_forms() as $slug ) {
				$config['forms'][] = $slug;
			}
		}
		if ( ! empty( $s['events']['shop'] ) && Digispot_Analytics_Providers::shop_active() ) {
			$config['shop'] = true;
		}
		return ( $config['contact'] || $config['forms'] || $config['shop'] ) ? $config : null;
	}

	/** Status for the settings card. */
	public static function status() {
		$s     = self::settings();
		$block = self::module_on() && $s['enabled'] ? self::blocked_by_settings( $s ) : 'off';
		return array(
			'module_enabled'      => self::module_on(),
			'analytics_connected' => self::analytics_connected(),
			'environment'         => self::environment(),
			'blocked_by'          => $block,
			'forms'               => Digispot_Analytics_Providers::active_forms(),
			'shop'                => Digispot_Analytics_Providers::shop_active(),
			'consent_api'         => function_exists( 'wp_has_consent' ),
			'roles'               => wp_roles()->get_names(),
		);
	}

	/** The request-independent guards (for the admin status line). */
	private static function blocked_by_settings( array $s ) {
		if ( ! self::valid_id( $s['measurement_id'] ) ) {
			return 'no_id';
		}
		if ( ! empty( $s['detected']['found'] ) ) {
			return 'other_tag';
		}
		if ( 'production' !== self::environment() && ! apply_filters( 'digispot_analytics_tag_force', false ) ) {
			return 'environment';
		}
		return '';
	}
}
