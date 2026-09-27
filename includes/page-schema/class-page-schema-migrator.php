<?php
/**
 * Page Schema Migrator
 *
 * One-time backfill of legacy `_digispot_schema_markup` post meta into the
 * hierarchical `digispot_page_schemas` table.
 *
 * Non-destructive by design: the legacy meta is left in place so the change can
 * be rolled back, and so anything still reading that meta keeps working. Only
 * posts with no existing table row are touched, which makes the run idempotent
 * and safe to repeat.
 *
 * @package Digispot_AI
 */

if (!defined('WPINC')) {
    die;
}

class Digispot_Page_Schema_Migrator
{
    /** Option guarding the one-time run. */
    const OPTION_DONE = 'digispot_page_schema_migrated';

    /** Posts processed per batch, to keep a single admin_init cheap. */
    const BATCH_SIZE = 200;

    /**
     * Hook the one-time migration.
     *
     * @return void
     */
    public static function init()
    {
        add_action('admin_init', array(__CLASS__, 'maybe_run'));
    }

    /**
     * Run the backfill once, guarded by an option.
     *
     * @return void
     */
    public static function maybe_run()
    {
        if (get_option(self::OPTION_DONE)) {
            return;
        }

        $migrated = self::run();

        // Mark complete regardless of count: zero legacy rows is a valid outcome.
        update_option(self::OPTION_DONE, DIGISPOT_AI_VERSION);

        if ($migrated > 0) {
            Digispot_Logger::info( "Digispot AI: Migrated {$migrated} legacy page schema(s) into the page-schemas table" );
        }
    }

    /**
     * Copy legacy schema meta into the page-schemas table.
     *
     * Skips any post that already has a row, so re-running is a no-op.
     *
     * @return int Number of posts migrated.
     */
    public static function run()
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'digispot_page_schemas';

        // Legacy meta that has no counterpart row yet.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.post_id, pm.meta_value
                   FROM {$wpdb->postmeta} pm
                   LEFT JOIN `{$table_name}` ps ON ps.post_id = pm.post_id
                  WHERE pm.meta_key = %s
                    AND pm.meta_value <> ''
                    AND ps.post_id IS NULL
                  LIMIT %d",
                '_digispot_schema_markup',
                self::BATCH_SIZE
            ),
            ARRAY_A
        );

        if (empty($rows)) {
            return 0;
        }

        $migrated = 0;

        foreach ($rows as $row) {
            $decoded = json_decode($row['meta_value'], true);

            // Invalid JSON was never renderable; leave it alone rather than
            // writing a broken row into the new table.
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                Digispot_Logger::warning( "Digispot AI: Skipping post {$row['post_id']} during schema migration - invalid JSON" );
                continue;
            }

            $saved = Digispot_Page_Schema_Manager::save_page_schema(
                (int) $row['post_id'],
                array(
                    // Matches the legacy renderer, which always combined site + page.
                    'schema_mode'   => 'site_and_page',
                    'schema_type'   => isset($decoded['@type']) ? $decoded['@type'] : null,
                    'schema_json'   => $decoded,
                    'auto_generate' => false,
                )
            );

            if ($saved) {
                $migrated++;
            }
        }

        return $migrated;
    }
}
