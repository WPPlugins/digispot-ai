<?php
/**
 * Logger Helper Class
 *
 * Provides centralized logging with production controls
 * Only logs when WP_DEBUG or DIGISPOT_DEBUG is enabled
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Logger {

	/**
	 * Log levels
	 */
	const LEVEL_DEBUG = 'DEBUG';
	const LEVEL_INFO = 'INFO';
	const LEVEL_WARNING = 'WARNING';
	const LEVEL_ERROR = 'ERROR';
	const LEVEL_CRITICAL = 'CRITICAL';

	/**
	 * Check if logging is enabled
	 *
	 * @return bool True if logging should occur
	 */
	private static function is_logging_enabled() {
		// Check for WordPress debug mode
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			return true;
		}

		// Check for plugin-specific debug constant
		if ( defined( 'DIGISPOT_DEBUG' ) && DIGISPOT_DEBUG ) {
			return true;
		}

		return false;
	}

	/**
	 * Log a debug message
	 *
	 * @param string $message Log message
	 * @param array  $context Optional context data
	 */
	public static function debug( $message, $context = array() ) {
		self::log( self::LEVEL_DEBUG, $message, $context );
	}

	/**
	 * Log an info message
	 *
	 * @param string $message Log message
	 * @param array  $context Optional context data
	 */
	public static function info( $message, $context = array() ) {
		self::log( self::LEVEL_INFO, $message, $context );
	}

	/**
	 * Log a warning message
	 *
	 * @param string $message Log message
	 * @param array  $context Optional context data
	 */
	public static function warning( $message, $context = array() ) {
		self::log( self::LEVEL_WARNING, $message, $context );
	}

	/**
	 * Log an error message
	 *
	 * @param string $message Log message
	 * @param array  $context Optional context data
	 */
	public static function error( $message, $context = array() ) {
		self::log( self::LEVEL_ERROR, $message, $context );
	}

	/**
	 * Log a critical message
	 *
	 * Always logs regardless of debug mode
	 *
	 * @param string $message Log message
	 * @param array  $context Optional context data
	 */
	public static function critical( $message, $context = array() ) {
		// Critical messages always log
		self::write_log( self::LEVEL_CRITICAL, $message, $context );
	}

	/**
	 * Main log method
	 *
	 * @param string $level Log level
	 * @param string $message Log message
	 * @param array  $context Optional context data
	 */
	private static function log( $level, $message, $context = array() ) {
		// Only log if debug mode is enabled (except for critical)
		if ( ! self::is_logging_enabled() && $level !== self::LEVEL_CRITICAL ) {
			return;
		}

		self::write_log( $level, $message, $context );
	}

	/**
	 * Write log entry
	 *
	 * @param string $level Log level
	 * @param string $message Log message
	 * @param array  $context Optional context data
	 */
	private static function write_log( $level, $message, $context = array() ) {
		// Format: [LEVEL] Digispot AI: Message {context}
		$log_entry = sprintf( '[%s] Digispot AI: %s', $level, $message );

		// Append context if provided
		if ( ! empty( $context ) ) {
			$log_entry .= ' ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES );
		}

		// Use WordPress error_log wrapper if available
		if ( function_exists( 'wp_error_log' ) ) {
			wp_error_log( $log_entry );
		} else {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only runs when WP_DEBUG or DIGISPOT_DEBUG is enabled.
			error_log( $log_entry );
		}
	}

	/**
	 * Log API request/response
	 *
	 * @param string $service Service name (GSC, GA4, GBP)
	 * @param string $endpoint API endpoint
	 * @param array  $request_data Request data
	 * @param mixed  $response Response data
	 * @param float  $duration Request duration in seconds
	 */
	public static function log_api_call( $service, $endpoint, $request_data = array(), $response = null, $duration = 0 ) {
		if ( ! self::is_logging_enabled() ) {
			return;
		}

		$context = array(
			'service'  => $service,
			'endpoint' => $endpoint,
			'duration' => round( $duration, 3 ) . 's',
		);

		if ( ! empty( $request_data ) ) {
			$context['request'] = $request_data;
		}

		if ( is_wp_error( $response ) ) {
			$context['error'] = $response->get_error_message();
			self::error( 'API call failed', $context );
		} else {
			self::debug( 'API call completed', $context );
		}
	}

	/**
	 * Log database query performance
	 *
	 * @param string $query Query description
	 * @param float  $duration Query duration in seconds
	 * @param int    $rows Rows affected/returned
	 */
	public static function log_query( $query, $duration = 0, $rows = 0 ) {
		if ( ! self::is_logging_enabled() ) {
			return;
		}

		$context = array(
			'query'    => $query,
			'duration' => round( $duration, 4 ) . 's',
			'rows'     => $rows,
		);

		// Warn if query is slow
		if ( $duration > 1.0 ) {
			self::warning( 'Slow query detected', $context );
		} else {
			self::debug( 'Query executed', $context );
		}
	}

	/**
	 * Log sync operation
	 *
	 * @param string $service Service name
	 * @param string $operation Operation type
	 * @param array  $stats Operation statistics
	 */
	public static function log_sync( $service, $operation, $stats = array() ) {
		if ( ! self::is_logging_enabled() ) {
			return;
		}

		$context = array_merge(
			array(
				'service'   => $service,
				'operation' => $operation,
			),
			$stats
		);

		self::info( 'Sync operation', $context );
	}
}
