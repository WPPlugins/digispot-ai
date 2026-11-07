<?php
/**
 * Business profile: what the business is, where it serves, and how to find
 * that out from the site itself.
 *
 * - business_types(): one list of business types for Local SEO and the setup
 *   wizard, each mapped to a valid schema.org type (the stored value stays the
 *   English name 1.0.0 saved).
 * - coordinates_from_maps_url(): latitude/longitude from a pasted Google Maps
 *   link, so nobody has to look coordinates up.
 * - detect(): candidate values, each with where it was found, from the
 *   previous SEO plugin's settings, the site's own structured data, phone
 *   and email links, the WooCommerce store address and WordPress settings.
 *   Local only: no AI, no remote service. The owner confirms before anything
 *   is saved.
 *
 * Storage is the Local SEO table (wp_digispot_local_seo_data).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/local-seo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Business_Profile {

	/** Local SEO table layout version (service mode, areas served, services, audience). */
	const DB_VERSION = '1.1.0';

	const SERVICE_MODES = array( 'storefront', 'service_area', 'online' );

	/** @var array|null */
	private static $types = null;

	/** Bring the Local SEO table up to date once per version (dbDelta CREATE, never ALTER). */
	public static function maybe_upgrade(): void {
		if ( get_option( 'digispot_local_seo_db_version' ) === self::DB_VERSION ) {
			return;
		}
		digispot_create_local_seo_table();
		update_option( 'digispot_local_seo_db_version', self::DB_VERSION, true ); // Read on every request: autoloaded.
	}

	/**
	 * @return array<string, array{type:string, label:string, group:string, group_label:string}>
	 */
	public static function business_types(): array {
		if ( null === self::$types ) {
			$list        = include __DIR__ . '/data/business-types.php';
			self::$types = is_array( $list ) ? $list : array();
		}
		return self::$types;
	}

	/** Picker options for the admin UI: value, translated label, group. */
	public static function type_options(): array {
		$out = array();
		foreach ( self::business_types() as $key => $row ) {
			$out[] = array(
				'value'      => $key,
				'label'      => $row['label'],
				'group'      => $row['group'],
				'groupLabel' => $row['group_label'],
				'schemaType' => $row['type'],
			);
		}
		return $out;
	}

	/**
	 * schema.org type for a stored business type. Accepts the picker key, a
	 * schema.org type name, or anything else (→ LocalBusiness).
	 */
	public static function schema_type( string $business_type ): string {
		$business_type = trim( $business_type );
		$types         = self::business_types();
		if ( isset( $types[ $business_type ] ) ) {
			return $types[ $business_type ]['type'];
		}
		if ( preg_match( '/^[A-Z][A-Za-z]+$/', $business_type ) && class_exists( 'Digispot_Page_Role' ) && in_array( $business_type, Digispot_Page_Role::local_business_types(), true ) ) {
			return $business_type;
		}
		return 'LocalBusiness';
	}

	/** Plain-word name of a stored business type (for prompts and keyword ideas). */
	public static function type_label( string $business_type ): string {
		$types = self::business_types();
		return isset( $types[ $business_type ] ) ? (string) $types[ $business_type ]['label'] : $business_type;
	}

	public static function sanitize_service_mode( $mode ): string {
		$mode = sanitize_key( (string) $mode );
		return in_array( $mode, self::SERVICE_MODES, true ) ? $mode : 'storefront';
	}

	/**
	 * Clean a short list (areas served, services) from an array or a
	 * comma/newline separated string. Max 20 items of 80 characters.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	public static function sanitize_list( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[,\n]+/', $value );
		}
		$out = array();
		foreach ( (array) $value as $item ) {
			$item = trim( sanitize_text_field( is_scalar( $item ) ? (string) $item : '' ) );
			if ( '' !== $item ) {
				$out[] = mb_substr( $item, 0, 80 );
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 20 );
	}

	/**
	 * Coordinates from a Google Maps link, or null when the link carries none
	 * (short links such as maps.app.goo.gl only resolve with a request).
	 *
	 * Handles `@lat,lng,zoom`, `!3dlat!4dlng` (place pin — preferred, it is
	 * the business, not the map centre), and `q=` / `query=` / `ll=` /
	 * `center=` parameters.
	 *
	 * @return array{latitude:float, longitude:float}|null
	 */
	public static function coordinates_from_maps_url( string $url ): ?array {
		$url = rawurldecode( trim( $url ) );
		if ( '' === $url ) {
			return null;
		}
		$num = '(-?\d{1,3}(?:\.\d+)?)';
		$patterns = array(
			'/!3d' . $num . '!4d' . $num . '/',
			'/@' . $num . ',' . $num . '(?:,|$|\/|\?)/',
			'/[?&](?:q|query|ll|center|destination)=(?:loc:)?' . $num . ',\s*' . $num . '(?:&|$)/',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $url, $m ) ) {
				$lat = (float) $m[1];
				$lng = (float) $m[2];
				if ( $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180 && ( 0.0 !== $lat || 0.0 !== $lng ) ) {
					return array( 'latitude' => round( $lat, 7 ), 'longitude' => round( $lng, 7 ) );
				}
			}
		}
		return null;
	}

	/**
	 * Coordinates from any Maps link, following a Google short share link
	 * (maps.app.goo.gl, goo.gl/maps) one redirect to the full URL. Only those
	 * hosts are requested, never an arbitrary URL.
	 *
	 * @return array{latitude:float, longitude:float}|null
	 */
	public static function coordinates_from_any_maps_url( string $url ): ?array {
		$coords = self::coordinates_from_maps_url( $url );
		if ( $coords ) {
			return $coords;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 'maps.app.goo.gl' !== $host && ! ( 'goo.gl' === $host && 0 === strpos( $path, '/maps' ) ) ) {
			return null;
		}
		$response = wp_safe_remote_head( $url, array( 'redirection' => 0, 'timeout' => 5 ) );
		$location = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_header( $response, 'location' );
		return '' !== $location ? self::coordinates_from_maps_url( $location ) : null;
	}

	/* ------------------------------------------------------------------ detect */

	/**
	 * Candidate business details found on this site.
	 *
	 * @return array{fields: array<string, array{value:mixed, source:string}>, sources: string[]}
	 */
	public static function detect(): array {
		$found = array();
		$add   = static function ( string $field, $value, string $source ) use ( &$found ) {
			if ( is_string( $value ) ) {
				$value = trim( $value );
			}
			if ( '' === $value || null === $value || array() === $value || isset( $found[ $field ] ) ) {
				return; // First source wins; sources run most-trusted first.
			}
			$found[ $field ] = array( 'value' => $value, 'source' => $source );
		};

		self::from_seo_plugins( $add );
		self::from_pages( $add );
		self::from_woocommerce( $add );
		self::from_wordpress( $add );

		$sources = array_values( array_unique( wp_list_pluck( $found, 'source' ) ) );
		return array( 'fields' => $found, 'sources' => $sources );
	}

	/** Business settings a previous SEO plugin already holds. */
	private static function from_seo_plugins( callable $add ): void {
		$rm = get_option( 'rank-math-options-titles', array() );
		if ( is_array( $rm ) && ( ! empty( $rm['knowledgegraph_name'] ) || ! empty( $rm['local_address'] ) ) ) {
			$src = __( 'Rank Math settings', 'digispot-ai' );
			if ( 'company' === ( $rm['knowledgegraph_type'] ?? 'company' ) ) {
				$add( 'businessName', (string) ( $rm['knowledgegraph_name'] ?? '' ), $src );
			}
			$address = is_array( $rm['local_address'] ?? null ) ? $rm['local_address'] : array();
			$add( 'streetAddress', (string) ( $address['streetAddress'] ?? '' ), $src );
			$add( 'city', (string) ( $address['addressLocality'] ?? '' ), $src );
			$add( 'stateProvince', (string) ( $address['addressRegion'] ?? '' ), $src );
			$add( 'postalCode', (string) ( $address['postalCode'] ?? '' ), $src );
			$add( 'country', (string) ( $address['addressCountry'] ?? '' ), $src );
			foreach ( (array) ( $rm['phone_numbers'] ?? array() ) as $row ) {
				if ( is_array( $row ) && ! empty( $row['number'] ) ) {
					$add( 'phone', (string) $row['number'], $src );
				}
			}
			$add( 'email', sanitize_email( (string) ( $rm['email'] ?? '' ) ), $src );
			$add( 'priceRange', (string) ( $rm['price_range'] ?? '' ), $src );
			$geo = array_map( 'trim', explode( ',', (string) ( $rm['geo'] ?? '' ) ) );
			if ( 2 === count( $geo ) && is_numeric( $geo[0] ) && is_numeric( $geo[1] ) ) {
				$add( 'coordinates', array( 'latitude' => (float) $geo[0], 'longitude' => (float) $geo[1] ), $src );
			}
			if ( ! empty( $rm['local_business_type'] ) ) {
				$add( 'businessType', self::type_key_for_schema( (string) $rm['local_business_type'] ), $src );
			}
		}

		$yoast = get_option( 'wpseo_titles', array() );
		if ( is_array( $yoast ) && 'company' === ( $yoast['company_or_person'] ?? '' ) ) {
			$src = __( 'Yoast SEO settings', 'digispot-ai' );
			$add( 'businessName', (string) ( $yoast['company_name'] ?? '' ), $src );
			$add( 'phone', (string) ( $yoast['org-phone'] ?? '' ), $src );
			$add( 'email', sanitize_email( (string) ( $yoast['org-email'] ?? '' ) ), $src );
			$add( 'description', (string) ( $yoast['org-description'] ?? '' ), $src );
		}

		$aioseo = json_decode( (string) get_option( 'aioseo_options', '' ), true );
		$schema = is_array( $aioseo ) ? ( $aioseo['searchAppearance']['global']['schema'] ?? null ) : null;
		if ( is_array( $schema ) && 'organization' === ( $schema['siteRepresents'] ?? '' ) ) {
			$src = __( 'All in One SEO settings', 'digispot-ai' );
			$add( 'businessName', (string) ( $schema['organizationName'] ?? '' ), $src );
			$add( 'description', (string) ( $schema['organizationDescription'] ?? '' ), $src );
			$add( 'phone', (string) ( $schema['phone'] ?? '' ), $src );
			$add( 'email', sanitize_email( (string) ( $schema['email'] ?? '' ) ), $src );
		}

		$seopress = get_option( 'seopress_social_option_name', array() );
		if ( is_array( $seopress ) && 'Organization' === ( $seopress['seopress_social_knowledge_type'] ?? '' ) ) {
			$src = __( 'SEOPress settings', 'digispot-ai' );
			$add( 'businessName', (string) ( $seopress['seopress_social_knowledge_name'] ?? '' ), $src );
			$add( 'phone', (string) ( $seopress['seopress_social_knowledge_phone'] ?? '' ), $src );
		}
	}

	/** Structured data, phone/email links and map links on the home and contact pages. */
	private static function from_pages( callable $add ): void {
		$pages = array( home_url( '/' ) => __( 'your home page', 'digispot-ai' ) );
		foreach ( array( 'contact', 'contact-us', 'about', 'about-us' ) as $slug ) {
			$page = get_page_by_path( $slug );
			if ( $page && 'publish' === $page->post_status ) {
				/* translators: %s: page title, e.g. Contact */
				$pages[ (string) get_permalink( $page ) ] = sprintf( __( 'your "%s" page', 'digispot-ai' ), get_the_title( $page ) );
			}
		}
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-jsonld-extractor.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-role.php';
		$local_types = Digispot_Page_Role::local_business_types();

		foreach ( $pages as $url => $label ) {
			$html = self::page_html( $url );
			if ( '' === $html ) {
				continue;
			}
			foreach ( Digispot_JsonLd_Extractor::from_html( $html ) as $node ) {
				$types = (array) ( $node['@type'] ?? array() );
				$local = array_values( array_intersect( $types, $local_types ) );
				if ( ! $local && ! in_array( 'Organization', $types, true ) ) {
					continue;
				}
				// Our own output is not evidence of anything new.
				if ( false !== strpos( (string) ( $node['@id'] ?? '' ), '#location-' ) ) {
					continue;
				}
				/* translators: %s: where it was found, e.g. your home page */
				$src = sprintf( __( 'structured data on %s', 'digispot-ai' ), $label );
				$add( 'businessName', is_string( $node['name'] ?? null ) ? $node['name'] : '', $src );
				if ( $local && 'LocalBusiness' !== $local[0] ) {
					$add( 'businessType', self::type_key_for_schema( $local[0] ), $src );
				}
				$address = is_array( $node['address'] ?? null ) ? $node['address'] : array();
				foreach ( array( 'streetAddress' => 'streetAddress', 'addressLocality' => 'city', 'addressRegion' => 'stateProvince', 'postalCode' => 'postalCode' ) as $key => $field ) {
					$add( $field, is_scalar( $address[ $key ] ?? null ) ? (string) $address[ $key ] : '', $src );
				}
				$country = $address['addressCountry'] ?? '';
				$add( 'country', is_array( $country ) ? (string) ( $country['name'] ?? '' ) : (string) $country, $src );
				$add( 'phone', is_scalar( $node['telephone'] ?? null ) ? (string) $node['telephone'] : '', $src );
				$add( 'email', sanitize_email( is_scalar( $node['email'] ?? null ) ? (string) $node['email'] : '' ), $src );
				$geo = is_array( $node['geo'] ?? null ) ? $node['geo'] : array();
				if ( isset( $geo['latitude'], $geo['longitude'] ) && is_numeric( $geo['latitude'] ) && is_numeric( $geo['longitude'] ) ) {
					$add( 'coordinates', array( 'latitude' => (float) $geo['latitude'], 'longitude' => (float) $geo['longitude'] ), $src );
				}
				$add( 'priceRange', is_scalar( $node['priceRange'] ?? null ) ? (string) $node['priceRange'] : '', $src );
				$area = $node['areaServed'] ?? array();
				$area = is_array( $area ) && isset( $area['name'] ) ? array( $area ) : (array) $area;
				$add( 'areasServed', self::sanitize_list( array_map( static function ( $a ) { return is_array( $a ) ? ( $a['name'] ?? '' ) : $a; }, $area ) ), $src );
			}

			/* translators: %s: where it was found, e.g. your home page */
			$src = sprintf( __( 'a link on %s', 'digispot-ai' ), $label );
			if ( preg_match( '/href=["\']tel:([+\d][\d\s().\-]{5,})["\']/i', $html, $m ) ) {
				$add( 'phone', trim( $m[1] ), $src );
			}
			if ( preg_match( '/href=["\']mailto:([^"\'?]+)/i', $html, $m ) ) {
				$add( 'email', sanitize_email( $m[1] ), $src );
			}
			if ( preg_match( '#(https?://(?:www\.)?google\.[a-z.]+/maps[^"\'\s<>]*|https?://maps\.google\.[a-z.]+/[^"\'\s<>]*|https?://maps\.app\.goo\.gl/[^"\'\s<>]+)#i', $html, $m ) ) {
				$maps = html_entity_decode( $m[1] );
				$add( 'googleMapsUrl', esc_url_raw( $maps ), $src );
				$coords = self::coordinates_from_maps_url( $maps );
				if ( $coords ) {
					$add( 'coordinates', $coords, $src );
				}
			}
		}
	}

	/** WooCommerce store address (Settings → General). */
	private static function from_woocommerce( callable $add ): void {
		$street = (string) get_option( 'woocommerce_store_address', '' );
		if ( '' === $street && '' === (string) get_option( 'woocommerce_store_city', '' ) ) {
			return;
		}
		$src = __( 'WooCommerce store address', 'digispot-ai' );
		$line2 = (string) get_option( 'woocommerce_store_address_2', '' );
		$add( 'streetAddress', trim( $street . ( '' !== $line2 ? ', ' . $line2 : '' ) ), $src );
		$add( 'city', (string) get_option( 'woocommerce_store_city', '' ), $src );
		$add( 'postalCode', (string) get_option( 'woocommerce_store_postcode', '' ), $src );
		$parts = explode( ':', (string) get_option( 'woocommerce_default_country', '' ) );
		$add( 'country', strtoupper( $parts[0] ?? '' ), $src );
		if ( ! empty( $parts[1] ) ) {
			$add( 'stateProvince', strtoupper( $parts[1] ), $src );
		}
	}

	/** Site title, tagline, address and the country in the site language. */
	private static function from_wordpress( callable $add ): void {
		$src = __( 'WordPress settings', 'digispot-ai' );
		$add( 'businessName', html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ), $src );
		$add( 'description', html_entity_decode( (string) get_bloginfo( 'description' ), ENT_QUOTES ), $src );
		$add( 'websiteUrl', home_url( '/' ), $src );
		$locale = (string) get_locale();
		if ( preg_match( '/^[a-z]{2,3}_([A-Z]{2})/', $locale, $m ) && 'en_US' !== $locale ) {
			$add( 'country', $m[1], $src );
		}
	}

	/** Picker key whose schema type matches, else the schema type itself. */
	private static function type_key_for_schema( string $schema_type ): string {
		foreach ( self::business_types() as $key => $row ) {
			if ( $row['type'] === $schema_type || $key === $schema_type ) {
				return $key;
			}
		}
		return $schema_type;
	}

	private static function page_html( string $url ): string {
		/**
		 * Supply page HTML for business detection (tests, headless sites).
		 *
		 * @param string|null $html null = fetch the page.
		 * @param string      $url
		 */
		$html = apply_filters( 'digispot_business_detect_html', null, $url );
		if ( is_string( $html ) ) {
			return $html;
		}
		if ( ! class_exists( 'Digispot_Page_Fetcher' ) ) {
			return '';
		}
		$fetch = Digispot_Page_Fetcher::fetch( $url, array( 'timeout' => 10 ) );
		return is_string( $fetch['html'] ?? null ) ? $fetch['html'] : '';
	}

	/* -------------------------------------------------------------------- REST */

	/**
	 * The site's main business in plain words (for AI agents and prompts).
	 *
	 * @return array
	 */
	public static function summary(): array {
		if ( ! class_exists( 'Digispot_Site_Context_Assembler' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/prompts/class-site-context-assembler.php';
		}
		$p    = ( new Digispot_Site_Context_Assembler() )->resolve_business_profile();
		$type = (string) ( $p['business_type'] ?? '' );
		return array(
			'name'         => (string) ( $p['brand_name'] ?? '' ),
			'type'         => '' !== $type ? self::type_label( $type ) : '',
			'schema_type'  => '' !== $type ? self::schema_type( $type ) : '',
			'service_mode' => (string) ( $p['service_mode'] ?? '' ),
			'city'         => (string) ( $p['city'] ?? '' ),
			'region'       => (string) ( $p['region'] ?? '' ),
			'country'      => (string) ( $p['country'] ?? '' ),
			'areas_served' => array_values( (array) ( $p['areas_served'] ?? array() ) ),
			'services'     => array_values( (array) ( $p['services'] ?? array() ) ),
			'audience'     => (string) ( $p['audience'] ?? '' ),
			'site_url'     => home_url( '/' ),
		);
	}

	public static function register_routes(): void {
		register_rest_route(
			'digispot-ai/v1',
			'/local-seo/profile',
			array(
				'methods'             => 'GET',
				'callback'            => static function () {
					return rest_ensure_response( self::summary() );
				},
				'permission_callback' => array( 'Digispot_Role_Manager', 'rest_can_use_workspace' ),
			)
		);
		register_rest_route(
			'digispot-ai/v1',
			'/local-seo/detect',
			array(
				'methods'             => 'GET',
				'callback'            => static function () {
					return rest_ensure_response( array( 'success' => true ) + self::detect() );
				},
				'permission_callback' => static function () {
					return Digispot_Role_Manager::rest_can_manage_settings() && digispot_module_enabled( 'local_seo' );
				},
			)
		);
	}
}
