<?php
/**
 * Database Security Helper
 *
 * Provides secure database operations with SQL injection prevention
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Database_Helper {

	/**
	 * Validate table name to prevent SQL injection
	 *
	 * @param string $table_name Table name to validate
	 * @return string|WP_Error Validated table name or error
	 */
	public static function validate_table_name( $table_name ) {
		// Table names must contain only alphanumeric characters and underscores
		if ( ! preg_match( '/^[a-zA-Z0-9_]+$/', $table_name ) ) {
			return new WP_Error(
				'invalid_table_name',
				'Invalid table name: contains illegal characters',
				array( 'table' => $table_name )
			);
		}

		// Additional length check (MySQL limit is 64 chars)
		if ( strlen( $table_name ) > 64 ) {
			return new WP_Error(
				'table_name_too_long',
				'Table name exceeds 64 character limit',
				array( 'table' => $table_name, 'length' => strlen( $table_name ) )
			);
		}

		return $table_name;
	}

	/**
	 * Get validated table name with prefix
	 *
	 * @param string $table_suffix Table name without prefix (e.g., 'digispot_redirects')
	 * @return string|WP_Error Validated full table name or error
	 */
	public static function get_table_name( $table_suffix ) {
		global $wpdb;

		$full_name = $wpdb->prefix . $table_suffix;
		return self::validate_table_name( $full_name );
	}

	/**
	 * Safely execute query with table name validation
	 *
	 * @param string $query SQL query with %i placeholder for table name
	 * @param string $table_name Table name to validate and insert
	 * @param array  $params Optional query parameters
	 * @return mixed Query result or WP_Error
	 */
	public static function safe_query( $query, $table_name, $params = array() ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return $validated_table;
		}

		// Replace %i placeholder with validated table name
		$safe_query = str_replace( '%i', $validated_table, $query );

		// If additional parameters, prepare them
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			$safe_query = $wpdb->prepare( $safe_query, ...$params );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		return $wpdb->query( $safe_query );
	}

	/**
	 * Safely get results with table name validation
	 *
	 * @param string $query SQL query with %i placeholder for table name
	 * @param string $table_name Table name to validate and insert
	 * @param array  $params Optional query parameters
	 * @param string $output Type of output (OBJECT, ARRAY_A, ARRAY_N)
	 * @return mixed Query results or WP_Error
	 */
	public static function safe_get_results( $query, $table_name, $params = array(), $output = OBJECT ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return $validated_table;
		}

		$safe_query = str_replace( '%i', $validated_table, $query );

		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			$safe_query = $wpdb->prepare( $safe_query, ...$params );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		return $wpdb->get_results( $safe_query, $output );
	}

	/**
	 * Safely get single var with table name validation
	 *
	 * @param string $query SQL query with %i placeholder for table name
	 * @param string $table_name Table name to validate and insert
	 * @param array  $params Optional query parameters
	 * @return mixed Query result or WP_Error
	 */
	public static function safe_get_var( $query, $table_name, $params = array() ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return $validated_table;
		}

		$safe_query = str_replace( '%i', $validated_table, $query );

		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			$safe_query = $wpdb->prepare( $safe_query, ...$params );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		return $wpdb->get_var( $safe_query );
	}

	/**
	 * Safely get single row with table name validation
	 *
	 * @param string $query SQL query with %i placeholder for table name
	 * @param string $table_name Table name to validate and insert
	 * @param array  $params Optional query parameters
	 * @param string $output Type of output (OBJECT, ARRAY_A, ARRAY_N)
	 * @return mixed Query result or WP_Error
	 */
	public static function safe_get_row( $query, $table_name, $params = array(), $output = OBJECT ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return $validated_table;
		}

		$safe_query = str_replace( '%i', $validated_table, $query );

		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			$safe_query = $wpdb->prepare( $safe_query, ...$params );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		return $wpdb->get_row( $safe_query, $output );
	}

	/**
	 * Check if table exists safely
	 *
	 * @param string $table_name Full table name (with prefix)
	 * @return bool True if table exists
	 */
	public static function table_exists( $table_name ) {
		global $wpdb;

		$validated_table = self::validate_table_name( $table_name );
		if ( is_wp_error( $validated_table ) ) {
			return false;
		}

		$result = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $validated_table )
		);

		return $result === $validated_table;
	}
}
