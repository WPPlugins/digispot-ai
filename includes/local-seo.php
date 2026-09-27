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
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY user_id (user_id)
    ) $charset_collate;";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

/**
 * Get all local SEO data for a user
 */
function digispot_get_local_seo_data($user_id) {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'digispot_local_seo_data';
    
    $results = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM $table_name WHERE user_id = %d ORDER BY created_at DESC",
            $user_id
        ),
        ARRAY_A
    );
    
    if ($results) {
        // Prefer the live renderer config; fall back to the legacy option.
        $site_profile_id = 0;
        $config = get_option('digispot_schema_config', array());
        if (is_array($config)
            && ($config['schema_source'] ?? '') === 'local-seo'
            && ! empty($config['local_seo_profile_id'])
        ) {
            $site_profile_id = (int) $config['local_seo_profile_id'];
        } else {
            $site_profile_id = (int) get_option('_digispot_site_schema_record_id', 0);
        }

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
        'street_address' => sanitize_textarea_field($data['streetAddress']),
        'city' => sanitize_text_field($data['city']),
        'state_province' => sanitize_text_field($data['stateProvince']),
        'country' => sanitize_text_field($data['country']),
        'postal_code' => sanitize_text_field($data['postalCode'] ?? ''),
        'latitude' => !empty($data['latitude']) ? floatval($data['latitude']) : null,
        'longitude' => !empty($data['longitude']) ? floatval($data['longitude']) : null,
        'phone_numbers' => wp_json_encode($data['phoneNumbers']),
        'website_url' => esc_url_raw($data['websiteUrl']),
        'email' => sanitize_email($data['email']),
        'business_type' => sanitize_text_field($data['businessType']),
        'description' => sanitize_textarea_field($data['description']),
        'price_range' => sanitize_text_field($data['priceRange'] ?? ''),
        'business_hours' => wp_json_encode($data['businessHours']),
        'google_business_profile_url' => !empty($data['googleBusinessProfileUrl']) ? esc_url_raw($data['googleBusinessProfileUrl']) : null,
        'google_maps_url' => !empty($data['googleMapsUrl']) ? esc_url_raw($data['googleMapsUrl']) : null,
        'google_place_id' => !empty($data['googlePlaceId']) ? sanitize_text_field($data['googlePlaceId']) : null
    );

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
        '%s'  // google_place_id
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
        
        if (!$existing_record || $existing_record->user_id != $user_id) {
            Digispot_Logger::debug( 'Digispot AI: Unauthorized attempt to update record ID: ' . $record_id );
            return array('success' => false, 'error' => 'Unauthorized or record not found');
        }
        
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
            do_action('digispot_local_seo_data_updated');
            Digispot_Logger::info( 'Digispot AI: Local SEO data created successfully with ID: ' . $wpdb->insert_id );
            return array('success' => true, 'id' => $wpdb->insert_id, 'action' => 'created');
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
    
    if (!$existing_record || $existing_record->user_id != $user_id) {
        Digispot_Logger::debug( 'Digispot AI: Unauthorized attempt to delete record ID: ' . $record_id );
        return false;
    }
    
    $result = $wpdb->delete(
        $table_name,
        array('id' => $record_id, 'user_id' => $user_id),
        array('%d', '%d')
    );
    
    if ($result !== false) {
        Digispot_Logger::info( 'Digispot AI: Local SEO record deleted successfully: ' . $record_id );
        do_action('digispot_local_seo_data_updated');
    }
    
    return $result !== false;
}

/**
 * Validate local SEO form data
 */
function digispot_validate_local_seo_data($data) {
    $errors = array();
    
    // Required fields validation
    $required_fields = array(
        'businessName' => 'Business name is required',
        'streetAddress' => 'Street address is required',
        'city' => 'City is required',
        'stateProvince' => 'State/Province is required',
        'country' => 'Country is required',
        'postalCode' => 'Postal code is required',
        'websiteUrl' => 'Website URL is required',
        'email' => 'Email address is required',
        'businessType' => 'Business type is required',
        'description' => 'Business description is required',
        'priceRange' => 'Price range is required'
    );
    
    foreach ($required_fields as $field => $message) {
        if (empty($data[$field]) || trim($data[$field]) === '') {
            $errors[$field] = $message;
        }
    }
    
    // Validate phone numbers
    if (empty($data['phoneNumbers']) || !is_array($data['phoneNumbers'])) {
        $errors['phoneNumbers'] = 'At least one phone number is required';
    } else {
        $hasValidPhone = false;
        foreach ($data['phoneNumbers'] as $phone) {
            if (!empty($phone['number']) && trim($phone['number']) !== '') {
                $hasValidPhone = true;
                break;
            }
        }
        if (!$hasValidPhone) {
            $errors['phoneNumbers'] = 'At least one phone number is required';
        }
    }
    
    // Validate email format
    if (!empty($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address';
    }
    
    // Validate URL format
    if (!empty($data['websiteUrl']) && !filter_var($data['websiteUrl'], FILTER_VALIDATE_URL)) {
        $errors['websiteUrl'] = 'Please enter a valid URL (starting with http:// or https://)';
    }
    
    // Validate business hours
    if (empty($data['businessHours']) || !is_array($data['businessHours'])) {
        $errors['businessHours'] = 'Business hours are required';
    } else {
        $days = array('monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday');
        foreach ($days as $day) {
            if (empty($data['businessHours'][$day]) || trim($data['businessHours'][$day]) === '') {
                $errors['businessHours'][$day] = ucfirst($day) . ' hours are required';
            }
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
        return new WP_Error('not_authenticated', 'User must be logged in', array('status' => 401));
    }
    
    $data = digispot_get_local_seo_data($current_user->ID);
    
    Digispot_Logger::debug( 'Digispot AI: Retrieved ' . (is_array($data) ? count($data) : 0) . ' local SEO records for user ' . $current_user->ID );
    
    return new WP_REST_Response(array(
        'success' => true,
        'data' => $data,
        'count' => is_array($data) ? count($data) : 0
    ), 200);
}

/**
 * API callback for POST requests (create/update)
 */
function digispot_local_seo_post_callback($request) {
    // Check user authentication
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', 'User must be logged in', array('status' => 401));
    }
    
    $data = $request->get_json_params();
    
    if (empty($data)) {
        return new WP_Error('no_data', 'No data provided', array('status' => 400));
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
            'message' => 'Local SEO data saved successfully',
            'id' => $result['id'],
            'action' => $result['action']
        ), 200);
    } else {
        return new WP_Error('save_failed', 'Failed to save data: ' . $result['error'], array('status' => 500));
    }
}

/**
 * API callback for DELETE requests
 */
function digispot_local_seo_delete_callback($request) {
    // Check user authentication
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', 'User must be logged in', array('status' => 401));
    }
    
    // Check if specific record ID is provided
    $record_id = $request->get_param('id');
    
    if ($record_id) {
        // Delete specific record
        $result = digispot_delete_local_seo_record(intval($record_id), $current_user->ID);
        
        if ($result) {
            return new WP_REST_Response(array(
                'success' => true,
                'message' => 'Local SEO record deleted successfully'
            ), 200);
        } else {
            return new WP_Error('delete_failed', 'Failed to delete record or unauthorized', array('status' => 500));
        }
    } else {
        // Delete all records for user (existing functionality)
        $result = digispot_delete_local_seo_data($current_user->ID);
        
        if ($result) {
            return new WP_REST_Response(array(
                'success' => true,
                'message' => 'All Local SEO data deleted successfully'
            ), 200);
        } else {
            return new WP_Error('delete_failed', 'Failed to delete data', array('status' => 500));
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
        $schema['@type'] = $data['businessType'] === 'Restaurant' ? 'Restaurant' : 'LocalBusiness';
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
            "SELECT * FROM $table_name WHERE id = %d AND user_id = %d",
            $record_id,
            $user_id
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

    return array('success' => true, 'message' => 'Site schema updated successfully');
}

/**
 * Get current site schema record ID
 */
function digispot_get_site_schema_record_id() {
    return get_option('_digispot_site_schema_record_id', null);
}

/**
 * API callback for setting site schema
 */
function digispot_set_site_schema_callback($request) {
    // Check user authentication
    $current_user = wp_get_current_user();
    if (!$current_user || $current_user->ID === 0) {
        return new WP_Error('not_authenticated', 'User must be logged in', array('status' => 401));
    }
    
    $data = $request->get_json_params();
    
    if (empty($data['id'])) {
        return new WP_Error('missing_id', 'Record ID is required', array('status' => 400));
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
        return new WP_Error('not_authenticated', 'User must be logged in', array('status' => 401));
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
        return new WP_Error('not_authenticated', 'User must be logged in', array('status' => 401));
    }

    $data = $request->get_json_params();

    // Validate schema source
    if (empty($data['schema_source']) || !in_array($data['schema_source'], array('local-seo', 'manual', 'imported'))) {
        return new WP_Error('invalid_source', 'Invalid schema source', array('status' => 400));
    }

    $config = array(
        'schema_source' => sanitize_text_field($data['schema_source'])
    );

    // Handle different schema sources
    if ($data['schema_source'] === 'local-seo') {
        if (empty($data['local_seo_profile_id'])) {
            return new WP_Error('missing_profile', 'Local SEO profile ID is required', array('status' => 400));
        }
        $config['local_seo_profile_id'] = intval($data['local_seo_profile_id']);
    } elseif ($data['schema_source'] === 'manual') {
        if (empty($data['manual_schema'])) {
            return new WP_Error('missing_manual_schema', 'Manual schema data is required', array('status' => 400));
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
            return new WP_Error('method_not_allowed', 'Method not allowed', array('status' => 405));
    }
} 