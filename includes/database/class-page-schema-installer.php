<?php
/**
 * Page Schema Database Installer
 *
 * Handles creation and management of the page_schemas table.
 *
 * @package DigiSpot_AI
 * @subpackage Database
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Class Page_Schema_Installer
 *
 * Creates and manages the wp_digispot_page_schemas table for storing
 * page-level schema configurations.
 */
class Digispot_Page_Schema_Installer {

    /**
     * Create the page schemas table.
     *
     * This table stores schema configurations for individual posts/pages.
     * Each post can have one schema configuration that defines:
     * - schema_mode: How to combine with site schema (site_only, site_and_page, page_only)
     * - schema_type: Type of schema (Article, WebPage, Product, etc.)
     * - schema_json: Custom JSON-LD schema data
     * - auto_generate: Whether to auto-generate schema from content
     *
     * @return void
     */
    public static function create_table() {
        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_page_schemas';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            post_id bigint(20) NOT NULL,
            schema_mode varchar(20) NOT NULL DEFAULT 'site_only',
            schema_type varchar(100) DEFAULT NULL,
            schema_json longtext DEFAULT NULL,
            auto_generate tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY post_id (post_id),
            KEY schema_mode (schema_mode),
            KEY post_id_mode (post_id, schema_mode)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // Log table creation
        Digispot_Logger::info( 'Digispot AI: Page schemas table created or verified' );
    }

    /**
     * Drop the page schemas table.
     *
     * Used during plugin uninstall.
     *
     * @return void
     */
    public static function drop_table() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'digispot_page_schemas';
        $wpdb->query("DROP TABLE IF EXISTS $table_name");
        Digispot_Logger::debug( 'Digispot AI: Page schemas table dropped' );
    }

    /**
     * Check if the table exists.
     *
     * @return bool True if table exists, false otherwise
     */
    public static function table_exists() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'digispot_page_schemas';
        $query = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name));
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
        return $wpdb->get_var($query) === $table_name;
    }

    /**
     * Get table statistics.
     *
     * Returns count of page schemas by mode.
     *
     * @return array Statistics array with mode counts
     */
    public static function get_table_stats() {
        global $wpdb;
        $table_name = esc_sql($wpdb->prefix . 'digispot_page_schemas');

        if (!self::table_exists()) {
            return array(
                'total' => 0,
                'site_only' => 0,
                'site_and_page' => 0,
                'page_only' => 0
            );
        }

        $stats = array();
        $stats['total'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table_name}`"));
        $stats['site_only'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table_name}` WHERE schema_mode = %s", 'site_only'));
        $stats['site_and_page'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table_name}` WHERE schema_mode = %s", 'site_and_page'));
        $stats['page_only'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$table_name}` WHERE schema_mode = %s", 'page_only'));

        return $stats;
    }
}
