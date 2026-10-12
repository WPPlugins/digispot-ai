<?php

/**
 * Local SEO functionality for Digispot AI plugin
 * Handles business information storage and API endpoints
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Create the local SEO data table
 */
function digispot_create_local_seo_table() {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'digispot_local_seo_data';
    
    $charset_collate = $wpdb->get_charset_collate();
    
    $sql = "CREATE TABLE $table_name (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        user_id bigint(20) NOT NULL,
        business_name varchar(255) NOT NULL,
        street_address text NOT NULL,
        city varchar(100) NOT NULL,
        state_province varchar(100) NOT NULL,
        country varchar(100) NOT NULL,
        postal_code varchar(20) NOT NULL DEFAULT '',
        latitude decimal(10,8) NULL,
        longitude decimal(11,8) NULL,
        phone_numbers longtext NOT NULL,
        website_url varchar(255) NOT NULL,
        email varchar(255) NOT NULL,
        business_type varchar(100) NOT NULL,
        description text NOT NULL,
        price_range varchar(10) NOT NULL DEFAULT '',
        business_hours longtext NOT NULL,
        google_business_profile_url varchar(500) DEFAULT NULL,
        google_maps_url varchar(500) DEFAULT NULL,
        google_place_id varchar(255) DEFAULT NULL,
        service_mode varchar(20) NOT NULL DEFAULT 'storefront',
        areas_served text NULL,
        services text NULL,
        audience varchar(255) NOT NULL DEFAULT '',
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY user_id (user_id)
    ) $charset_collate;";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

require_once __DIR__ . '/local-seo/class-business-profile.php';
add_action('init', array('Digispot_Business_Profile', 'maybe_upgrade'), 5);
add_action('rest_api_init', array('Digispot_Business_Profile', 'register_routes'));

/**
 * Local SEO locations for pickers (id => business name), plus the one the
 * site-wide schema entity uses. A page can name another location as its
 * branch (post meta _digispot_local_location; see Digispot_Schema_Renderer).
 *
 * @return array{list: array<int,string>, site: int}
 */
function digispot_local_locations() {
    static $cache = null;
    if (null !== $cache) {
        return $cache;
    }
    global $wpdb;
    $cache = array('list' => array(), 'site' => 0);
    $table = $wpdb->prefix . 'digispot_local_seo_data';
    if ($table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table))) {
        return $cache;
    }
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
    foreach ((array) $wpdb->get_results("SELECT id, business_name FROM {$table} ORDER BY id ASC", ARRAY_A) as $row) {
        $cache['list'][(int) $row['id']] = html_entity_decode((string) $row['business_name'], ENT_QUOTES, 'UTF-8');
    }
    $config = get_option('digispot_schema_config');
    if (is_array($config) && 'local-seo' === ($config['schema_source'] ?? '')) {
        $cache['site'] = (int) ($config['local_seo_profile_id'] ?? 0);
    }
    return $cache;
}

/**
 * Save (or clear, with 0) the branch location a page represents.
 *
 * @param int $post_id     Post ID
 * @param int $location_id Local SEO profile id; 0 = site default
 */
function digispot_set_page_location($post_id, $location_id) {
    $location_id = (int) $location_id;
    if ($location_id > 0 && isset(digispot_local_locations()['list'][$location_id])) {
        update_post_meta($post_id, '_digispot_local_location', $location_id);
    } else {
        delete_post_meta($post_id, '_digispot_local_location');
    }
}

/**
 * Get all local SEO data for a user
 */
function digispot_get_local_seo_data($user_id) {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'digispot_local_seo_data';
    
    // Site-wide: every admin manages the same business locations ($user_id kept for callers).
    $results = $wpdb->get_results("SELECT * FROM $table_name ORDER BY created_at DESC", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.

    
    if ($results) {
        // The live renderer config is the one source of truth for "primary".
        $site_profile_id = digispot_local_seo_primary_id();

        $formatted_results = array();
        foreach ($results as $result) {
            // Transform database fields to frontend format
            $formatted_result = array(
                'id' => $result['id'],
                'businessName' => $result['business_name'],
                'streetAddress' => $result['street_address'],
                'city' => $result['city'],
                'stateProvince' => $result['state_province'],
                'country' => $result['country'],
                'postalCode' => $result['postal_code'] ?? '',
                'latitude' => $result['latitude'] ?? '',
                'longitude' => $result['longitude'] ?? '',
                'phoneNumbers' => json_decode($result['phone_numbers'], true) ?: array(),
                'websiteUrl' => $result['website_url'],
                'email' => $result['email'],
                'businessType' => $result['business_type'],
                'description' => $result['description'],
                'priceRange' => $result['price_range'] ?? '',
                'businessHours' => json_decode($result['business_hours'], true) ?: array(),
                'googleBusinessProfileUrl' => $result['google_business_profile_url'] ?? '',
                'googleMapsUrl' => $result['google_maps_url'] ?? '',
                'googlePlaceId' => $result['google_place_id'] ?? '',
                'serviceMode' => Digispot_Business_Profile::sanitize_service_mode($result['service_mode'] ?? 'storefront'),
                'areasServed' => json_decode((string) ($result['areas_served'] ?? ''), true) ?: array(),
                'services' => json_decode((string) ($result['services'] ?? ''), true) ?: array(),
                'audience' => (string) ($result['audience'] ?? ''),
                'createdAt' => $result['created_at'],
                'updatedAt' => $result['updated_at'],
                'isSiteSchema' => ((int) $result['id'] === $site_profile_id),
            );
            $formatted_results[] = $formatted_result;
        }
        return $formatted_results;
    }
    
    return array();
}

/**
 * Save local SEO data for a user (create new or update existing)
 */
function digispot_save_local_seo_data($data, $user_id) {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'digispot_local_seo_data';
    
    // Prepare data for database
    $db_data = array(
        'user_id' => $user_id,
        'business_name' => sanitize_text_field($data['businessName']),
        'street_address' => sanitize_textarea_field($data['streetAddress'] ?? ''),
        'city' => sanitize_text_field($data['city'] ?? ''),
        'state_province' => sanitize_text_field($data['stateProvince'] ?? ''),
        'country' => sanitize_text_field($data['country'] ?? ''),
        'postal_code' => sanitize_text_field($data['postalCode'] ?? ''),
        'latitude' => !empty($data['latitude']) ? floatval($data['latitude']) : null,
        'longitude' => !empty($data['longitude']) ? floatval($data['longitude']) : null,
        'phone_numbers' => wp_json_encode(is_array($data['phoneNumbers'] ?? null) ? $data['phoneNumbers'] : array()),
        'website_url' => esc_url_raw($data['websiteUrl'] ?? ''),
        'email' => sanitize_email($data['email'] ?? ''),
        'business_type' => sanitize_text_field($data['businessType'] ?? ''),
        'description' => sanitize_textarea_field($data['description'] ?? ''),
        'price_range' => sanitize_text_field($data['priceRange'] ?? ''),
        'business_hours' => wp_json_encode(is_array($data['businessHours'] ?? null) ? $data['businessHours'] : array()),
        'google_business_profile_url' => !empty($data['googleBusinessProfileUrl']) ? esc_url_raw($data['googleBusinessProfileUrl']) : null,
        'google_maps_url' => !empty($data['googleMapsUrl']) ? esc_url_raw($data['googleMapsUrl']) : null,
        'google_place_id' => !empty($data['googlePlaceId']) ? sanitize_text_field($data['googlePlaceId']) : null,
        'service_mode' => Digispot_Business_Profile::sanitize_service_mode($data['serviceMode'] ?? 'storefront'),
        'areas_served' => wp_json_encode(Digispot_Business_Profile::sanitize_list($data['areasServed'] ?? array())),
        'services' => wp_json_encode(Digispot_Business_Profile::sanitize_list($data['services'] ?? array())),
        'audience' => mb_substr(sanitize_text_field((string) ($data['audience'] ?? '')), 0, 255)
    );

    // Read the pin from the Google Maps link when no coordinates were typed in,
    // or when the link changed and the coordinates are still the old link's.
    $maps_changed = false;
    if (!empty($data['id']) && !empty($db_data['google_maps_url'])) {
        $stored = $wpdb->get_row($wpdb->prepare("SELECT google_maps_url, latitude, longitude FROM $table_name WHERE id = %d", intval($data['id'])), ARRAY_A);
        if ($stored && (string) $stored['google_maps_url'] !== (string) $db_data['google_maps_url']) {
            $same_coords = null === $db_data['latitude'] || null === $db_data['longitude']
                || ((float) $stored['latitude'] === (float) $db_data['latitude'] && (float) $stored['longitude'] === (float) $db_data['longitude']);
            $maps_changed = $same_coords;
        }
    }
    if ((null === $db_data['latitude'] || null === $db_data['longitude'] || $maps_changed) && !empty($db_data['google_maps_url'])) {
        $coords = Digispot_Business_Profile::coordinates_from_any_maps_url((string) $db_data['google_maps_url']);
        if ($coords) {
            $db_data['latitude'] = $coords['latitude'];
            $db_data['longitude'] = $coords['longitude'];
        }
    }

    $format = array(
        '%d', // user_id
        '%s', // business_name
        '%s', // street_address
        '%s', // city
        '%s', // state_province
        '%s', // country
        '%s', // postal_code
        '%f', // latitude
        '%f', // longitude
        '%s', // phone_numbers
        '%s', // website_url
        '%s', // email
        '%s', // business_type
        '%s', // description
        '%s', // price_range
        '%s', // business_hours
        '%s', // google_business_profile_url
        '%s', // google_maps_url
        '%s', // google_place_id
        '%s', // service_mode
        '%s', // areas_served
        '%s', // services
        '%s'  // audience
    );
    
    // Check if this is an update (ID provided) or insert (new record)
    if (!empty($data['id'])) {
        // UPDATE existing record
        $record_id = intval($data['id']);
        
        // Verify the record belongs to the current user
        $existing_record = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT user_id FROM $table_name WHERE id = %d",
                $record_id
            )
        );
        
        if (!$existing_record) {
            return array('success' => false, 'error' => 'Record not found');
        }
        // Site-wide record: keep whoever created it as its owner.
        $db_data['user_id'] = (int) $existing_record->user_id;

        // Update the record
        $result = $wpdb->update(
            $table_name,
            $db_data,
            array('id' => $record_id),
            $format,
            array('%d')
        );
        
        if ($result !== false) {
            do_action('digispot_local_seo_data_updated');
            Digispot_Logger::info( 'Digispot AI: Local SEO data updated successfully for ID: ' . $record_id );
            return array('success' => true, 'id' => $record_id, 'action' => 'updated');
        }
    } else {
        // INSERT new record
        $result = $wpdb->insert($table_name, $db_data, $format);
        
        if ($result !== false) {
            // Read the id before the hook: listeners write to other tables and move insert_id.
            $new_id = (int) $wpdb->insert_id;
            // The first location becomes the primary one when the site has no
            // business schema yet, so saving it puts the schema live.
            $config = get_option('digispot_schema_config', array());
            if (!is_array($config) || empty($config['schema_source'])) {
                digispot_set_site_schema($new_id, $user_id);
            }
            do_action('digispot_local_seo_data_updated');
            Digispot_Logger::info( 'Digispot AI: Local SEO data created successfully with ID: ' . $new_id );
            return array('success' => true, 'id' => $new_id, 'action' => 'created');
        }
    }
    
    Digispot_Logger::error( 'Digispot AI: Failed to save local SEO data: ' . $wpdb->last_error );
    return array('success' => false, 'error' => $wpdb->last_error);
}

/**
 * Delete local SEO data for a user (all records)
 */
function digispot_delete_local_seo_data($user_id) {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'digispot_local_seo_data';
    
    $result = $wpdb->delete(
        $table_name,
        array('user_id' => $user_id),
        array('%d')
    );
    
    return $result !== false;
}

/**
 * Delete a specific local SEO record by ID
 */
function digispot_delete_local_seo_record($record_id, $user_id) {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'digispot_local_seo_data';
    
    // Verify the record belongs to the current user
    $existing_record = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT user_id FROM $table_name WHERE id = %d",
            $record_id
        )
    );
    
    if (!$existing_record) {
        return false;
    }

    $result = $wpdb->delete(
        $table_name,
        array('id' => $record_id),
        array('%d')
    );
    
    if ($result !== false) {
        Digispot_Logger::info( 'Digispot AI: Local SEO record deleted successfully: ' . $record_id );
        // Pages assigned to this location fall back to the primary one.
        delete_metadata('post', 0, '_digispot_local_location', (string) (int) $record_id, true);
        // Deleting the primary location promotes the newest remaining one, or
        // clears the site schema, instead of pointing at a missing record.
        if ((int) $record_id === digispot_local_seo_primary_id()) {
            $next = (int) $wpdb->get_var("SELECT id FROM $table_name ORDER BY created_at DESC, id DESC LIMIT 1");
            if ($next) {
                digispot_set_site_schema($next, $user_id);
            } else {
                update_option('digispot_schema_config', array(
                    'schema_source'        => '',
                    'local_seo_profile_id' => null,
                    'manual_schema'        => null,
                    'imported_schema'      => null,
                ));
                delete_option('_digispot_site_schema');
                delete_option('_digispot_site_schema_record_id');
                if (class_exists('Digispot_Schema_Renderer')) {
                    Digispot_Schema_Renderer::clear_site_schema_cache();
                }
            }
        }
        do_action('digispot_local_seo_data_updated');
    }
    
    return $result !== false;
}

/**
 * Validate local SEO form data
 */
function digispot_validate_local_seo_data($data) {
    $errors = array();
    $mode   = Digispot_Business_Profile::sanitize_service_mode($data['serviceMode'] ?? 'storefront');
    $blank  = static function ($key) use ($data) {
        return !isset($data[$key]) || !is_scalar($data[$key]) || '' === trim((string) $data[$key]);
    };

    // Only what search engines need to place the business; everything else is optional.
    if ($blank('businessName')) {
        $errors['businessName'] = __('Business name is required', 'digispot-ai');
    }
    if ($blank('businessType')) {
        $errors['businessType'] = __('Business type is required', 'digispot-ai');
    }
    if ($blank('country')) {
        $errors['country'] = __('Country is required', 'digispot-ai');
    }
    if ('storefront' === $mode) {
        if ($blank('streetAddress')) {
            $errors['streetAddress'] = __('Street address is required for a business customers visit', 'digispot-ai');
        }
        if ($blank('city')) {
            $errors['city'] = __('City is required', 'digispot-ai');
        }
    } elseif ('service_area' === $mode && $blank('city') && array() === Digispot_Business_Profile::sanitize_list($data['areasServed'] ?? array())) {
        $errors['areasServed'] = __('Add at least one city or area you serve', 'digispot-ai');
    }

    if ('online' !== $mode) {
        $has_phone = false;
        foreach ((array) ($data['phoneNumbers'] ?? array()) as $phone) {
            if (is_array($phone) && !empty($phone['number']) && '' !== trim((string) $phone['number'])) {
                $has_phone = true;
                break;
            }
        }
        if (!$has_phone) {
            $errors['phoneNumbers'] = __('At least one phone number is required', 'digispot-ai');
        }
    }

    // Format checks on whatever was filled in.
    if (!$blank('email') && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = __('Please enter a valid email address', 'digispot-ai');
    }
    if (!$blank('websiteUrl') && !filter_var($data['websiteUrl'], FILTER_VALIDATE_URL)) {
        $errors['websiteUrl'] = __('Please enter a valid URL (starting with http:// or https://)', 'digispot-ai');
    }
    foreach (array('latitude' => 90, 'longitude' => 180) as $key => $max) {
        if (!$blank($key) && (!is_numeric($data[$key]) || abs((float) $data[$key]) > $max)) {
            $errors[$key] = __('Enter a number, or paste your Google Maps link instead', 'digispot-ai');
        }
    }

    return $errors;
}

/**
 * API callback for GET requests
 */
function digispot_local_seo_get_callback($request) {
    // Check user authentication
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', __( 'User must be logged in', 'digispot-ai' ), array('status' => 401));
    }
    
    $data = digispot_get_local_seo_data($current_user->ID);
    
    Digispot_Logger::debug( 'Digispot AI: Retrieved ' . (is_array($data) ? count($data) : 0) . ' local SEO records for user ' . $current_user->ID );
    
    return new WP_REST_Response(array(
        'success' => true,
        'data' => $data,
        'count' => is_array($data) ? count($data) : 0,
        'businessTypes' => Digispot_Business_Profile::type_options()
    ), 200);
}

/**
 * API callback for POST requests (create/update)
 */
function digispot_local_seo_post_callback($request) {
    // Check user authentication
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', __( 'User must be logged in', 'digispot-ai' ), array('status' => 401));
    }
    
    $data = $request->get_json_params();
    
    if (empty($data)) {
        return new WP_Error('no_data', __( 'No data provided', 'digispot-ai' ), array('status' => 400));
    }
    
    // Validate data
    $validation_errors = digispot_validate_local_seo_data($data);
    
    if (!empty($validation_errors)) {
        return new WP_REST_Response(array(
            'success' => false,
            'errors' => $validation_errors
        ), 400);
    }
    
    // Save data
    $result = digispot_save_local_seo_data($data, $current_user->ID);

    if ($result['success']) {
        // Clear schema cache since Local SEO data might be used in site schema
        if (class_exists('Digispot_Schema_Renderer')) {
            Digispot_Schema_Renderer::clear_site_schema_cache();
        }

        return new WP_REST_Response(array(
            'success' => true,
            'message' => __( 'Local SEO data saved successfully', 'digispot-ai' ),
            'id' => $result['id'],
            'action' => $result['action']
        ), 200);
    } else {
        return new WP_Error('save_failed', sprintf( /* translators: %s: error */ __( 'Failed to save data: %s', 'digispot-ai' ), $result['error'] ), array('status' => 500));
    }
}

/**
 * API callback for DELETE requests
 */
function digispot_local_seo_delete_callback($request) {
    // Check user authentication
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', __( 'User must be logged in', 'digispot-ai' ), array('status' => 401));
    }
    
    // Check if specific record ID is provided
    $record_id = $request->get_param('id');
    
    if ($record_id) {
        // Delete specific record
        $result = digispot_delete_local_seo_record(intval($record_id), $current_user->ID);
        
        if ($result) {
            return new WP_REST_Response(array(
                'success' => true,
                'message' => __( 'Local SEO record deleted successfully', 'digispot-ai' )
            ), 200);
        } else {
            return new WP_Error('delete_failed', __( 'Failed to delete record or unauthorized', 'digispot-ai' ), array('status' => 500));
        }
    } else {
        // Delete all records for user (existing functionality)
        $result = digispot_delete_local_seo_data($current_user->ID);
        
        if ($result) {
            return new WP_REST_Response(array(
                'success' => true,
                'message' => __( 'All Local SEO data deleted successfully', 'digispot-ai' )
            ), 200);
        } else {
            return new WP_Error('delete_failed', __( 'Failed to delete data', 'digispot-ai' ), array('status' => 500));
        }
    }
}

/**
 * Convert Local SEO data to JSON-LD LocalBusiness schema
 */
function digispot_convert_to_local_business_schema($data) {
    $schema = array(
        '@context' => 'https://schema.org',
        '@type' => 'LocalBusiness'
    );
    
    // Basic information
    if (!empty($data['businessName'])) {
        $schema['name'] = $data['businessName'];
    }
    
    if (!empty($data['description'])) {
        $schema['description'] = $data['description'];
    }
    
    // Address
    $address = array('@type' => 'PostalAddress');
    if (!empty($data['streetAddress'])) $address['streetAddress'] = $data['streetAddress'];
    if (!empty($data['city'])) $address['addressLocality'] = $data['city'];
    if (!empty($data['stateProvince'])) $address['addressRegion'] = $data['stateProvince'];
    if (!empty($data['postalCode'])) $address['postalCode'] = $data['postalCode'];
    if (!empty($data['country'])) $address['addressCountry'] = $data['country'];
    
    if (count($address) > 1) { // More than just @type
        $schema['address'] = $address;
    }
    
    // Geographic coordinates
    if (!empty($data['latitude']) && !empty($data['longitude'])) {
        $schema['geo'] = array(
            '@type' => 'GeoCoordinates',
            'latitude' => floatval($data['latitude']),
            'longitude' => floatval($data['longitude'])
        );
    }
    
    // Contact information
    if (!empty($data['phoneNumbers']) && is_array($data['phoneNumbers'])) {
        $phones = array_filter($data['phoneNumbers'], function($phone) {
            return !empty($phone['number']);
        });
        if (!empty($phones)) {
            $schema['telephone'] = array_map(function($phone) {
                return $phone['number'];
            }, $phones);
            // If only one phone, use string instead of array
            if (count($schema['telephone']) === 1) {
                $schema['telephone'] = $schema['telephone'][0];
            }
        }
    }
    
    if (!empty($data['email'])) {
        $schema['email'] = $data['email'];
    }
    
    if (!empty($data['websiteUrl'])) {
        $schema['url'] = $data['websiteUrl'];
    }
    
    // Business details
    if (!empty($data['businessType'])) {
        $schema['@type'] = Digispot_Business_Profile::schema_type((string) $data['businessType']);
    }
    
    if (!empty($data['priceRange'])) {
        $schema['priceRange'] = $data['priceRange'];
    }

    // Add Google profile URLs if available
    if (!empty($data['googleMapsUrl'])) {
        $schema['hasMap'] = $data['googleMapsUrl'];
    }

    if (!empty($data['googlePlaceId'])) {
        $schema['identifier'] = array(
            '@type' => 'PropertyValue',
            'propertyID' => 'google_place_id',
            'value' => $data['googlePlaceId']
        );
    }

    // Business hours
    if (!empty($data['businessHours']) && is_array($data['businessHours'])) {
        $openingHours = array();
        $dayMap = array(
            'monday' => 'Mo',
            'tuesday' => 'Tu', 
            'wednesday' => 'We',
            'thursday' => 'Th',
            'friday' => 'Fr',
            'saturday' => 'Sa',
            'sunday' => 'Su'
        );
        
        foreach ($data['businessHours'] as $day => $hours) {
            if (!empty($hours) && isset($dayMap[$day])) {
                $openingHours[] = $dayMap[$day] . ' ' . $hours;
            }
        }
        
        if (!empty($openingHours)) {
            $schema['openingHours'] = $openingHours;
        }
    }
    
    return $schema;
}

/**
 * Set a Local SEO profile as site-level schema
 */
function digispot_set_site_schema($record_id, $user_id) {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'digispot_local_seo_data';
    
    // Get the record
    $record = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM $table_name WHERE id = %d",
            $record_id
        ),
        ARRAY_A
    );
    
    if (!$record) {
        return array('success' => false, 'error' => 'Record not found or unauthorized');
    }
    
    // Convert database format to frontend format
    $data = array(
        'businessName' => $record['business_name'],
        'streetAddress' => $record['street_address'],
        'city' => $record['city'],
        'stateProvince' => $record['state_province'],
        'country' => $record['country'],
        'postalCode' => $record['postal_code'] ?? '',
        'latitude' => $record['latitude'] ?? '',
        'longitude' => $record['longitude'] ?? '',
        'phoneNumbers' => json_decode($record['phone_numbers'], true) ?: array(),
        'websiteUrl' => $record['website_url'],
        'email' => $record['email'],
        'businessType' => $record['business_type'],
        'description' => $record['description'],
        'priceRange' => $record['price_range'] ?? '',
        'businessHours' => json_decode($record['business_hours'], true) ?: array(),
        'googleBusinessProfileUrl' => $record['google_business_profile_url'] ?? '',
        'googleMapsUrl' => $record['google_maps_url'] ?? '',
        'googlePlaceId' => $record['google_place_id'] ?? ''
    );
    
    // Convert to schema (legacy option — kept for older readers)
    $schema = digispot_convert_to_local_business_schema($data);
    $schema_json = wp_json_encode($schema);
    update_option('_digispot_site_schema', $schema_json);
    update_option('_digispot_site_schema_record_id', $record_id);

    // Live renderer reads digispot_schema_config only — writing just the legacy
    // options left Local SEO "Set as site schema" with no JSON-LD in <head>.
    update_option('digispot_schema_config', array(
        'schema_source'         => 'local-seo',
        'local_seo_profile_id'  => (int) $record_id,
        'manual_schema'         => null,
        'imported_schema'       => null,
    ));

    if (class_exists('Digispot_Schema_Renderer')) {
        Digispot_Schema_Renderer::clear_site_schema_cache();
    }

    Digispot_Logger::debug( 'Digispot AI: Set Local SEO record ' . $record_id . ' as site schema' );

    return array('success' => true, 'message' => __( 'Site schema updated successfully', 'digispot-ai' ));
}

/**
 * Get current site schema record ID
 */
function digispot_get_site_schema_record_id() {
    $id = digispot_local_seo_primary_id();
    return $id ? $id : null;
}

/**
 * The primary location: the Local SEO record the live site schema uses, or 0.
 * digispot_schema_config is the one source of truth (Site & Branding and
 * Local SEO both write it); the legacy record-id option is not read.
 */
function digispot_local_seo_primary_id() {
    $config = get_option('digispot_schema_config', array());
    $source = is_array($config) ? (string) ($config['schema_source'] ?? '') : '';
    if ('local-seo' === $source) {
        return (int) ($config['local_seo_profile_id'] ?? 0);
    }
    // Older sites recorded the choice only in the legacy option; it counts
    // until a site schema source is chosen (manual or imported wins).
    return '' === $source ? (int) get_option('_digispot_site_schema_record_id', 0) : 0;
}

/**
 * API callback for setting site schema
 */
function digispot_set_site_schema_callback($request) {
    // Check user authentication
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', __( 'User must be logged in', 'digispot-ai' ), array('status' => 401));
    }
    
    $data = $request->get_json_params();
    
    if (empty($data['id'])) {
        return new WP_Error('missing_id', __( 'Record ID is required', 'digispot-ai' ), array('status' => 400));
    }
    
    $result = digispot_set_site_schema(intval($data['id']), $current_user->ID);
    
    if ($result['success']) {
        return new WP_REST_Response($result, 200);
    } else {
        return new WP_Error('set_schema_failed', $result['error'], array('status' => 500));
    }
}

/**
 * API callback for getting site schema record ID
 */
function digispot_get_site_schema_id_callback($request) {
    // Check user authentication
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', __( 'User must be logged in', 'digispot-ai' ), array('status' => 401));
    }

    $record_id = digispot_get_site_schema_record_id();

    return new WP_REST_Response(array(
        'success' => true,
        'data' => array('id' => $record_id ? intval($record_id) : null)
    ), 200);
}

/**
 * Get schema configuration
 */
function digispot_get_schema_config_callback($request) {
    $config = get_option('digispot_schema_config', array(
        'schema_source' => 'local-seo',
        'local_seo_profile_id' => null,
        'manual_schema' => null,
        'imported_schema' => null
    ));

    return new WP_REST_Response(array(
        'success' => true,
        'data' => $config
    ), 200);
}

/**
 * Save schema configuration
 */
function digispot_save_schema_config_callback($request) {
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', __( 'User must be logged in', 'digispot-ai' ), array('status' => 401));
    }

    $data = $request->get_json_params();

    // Validate schema source
    if (empty($data['schema_source']) || !in_array($data['schema_source'], array('local-seo', 'manual', 'imported'))) {
        return new WP_Error('invalid_source', __( 'Invalid schema source', 'digispot-ai' ), array('status' => 400));
    }

    $config = array(
        'schema_source' => sanitize_text_field($data['schema_source'])
    );

    // Handle different schema sources
    if ($data['schema_source'] === 'local-seo') {
        if (empty($data['local_seo_profile_id'])) {
            return new WP_Error('missing_profile', __( 'Local SEO profile ID is required', 'digispot-ai' ), array('status' => 400));
        }
        $config['local_seo_profile_id'] = intval($data['local_seo_profile_id']);
    } elseif ($data['schema_source'] === 'manual') {
        if (empty($data['manual_schema'])) {
            return new WP_Error('missing_manual_schema', __( 'Manual schema data is required', 'digispot-ai' ), array('status' => 400));
        }
        $config['manual_schema'] = array(
            'name' => sanitize_text_field($data['manual_schema']['name']),
            'type' => sanitize_text_field($data['manual_schema']['type']),
            'logo' => esc_url_raw($data['manual_schema']['logo'] ?? ''),
            'description' => sanitize_textarea_field($data['manual_schema']['description'] ?? '')
        );
    } elseif ($data['schema_source'] === 'imported') {
        // Imported schema is handled by the existing import function
        $config['imported_schema'] = $data['imported_schema'] ?? null;
    }

    // Save configuration
    update_option('digispot_schema_config', $config);

    // Clear schema cache to pick up new configuration
    if (class_exists('Digispot_Schema_Renderer')) {
        Digispot_Schema_Renderer::clear_site_schema_cache();
    }

    return new WP_REST_Response(array(
        'success' => true,
        'data' => $config
    ), 200);
}

/**
 * Main API handler - routes requests to appropriate callbacks
 */
function digispot_local_seo_api_handler($request) {
    $method = $request->get_method();
    
    switch ($method) {
        case 'GET':
            return digispot_local_seo_get_callback($request);
        case 'POST':
            return digispot_local_seo_post_callback($request);
        case 'DELETE':
            return digispot_local_seo_delete_callback($request);
        default:
            return new WP_Error('method_not_allowed', __( 'Method not allowed', 'digispot-ai' ), array('status' => 405));
    }
} 