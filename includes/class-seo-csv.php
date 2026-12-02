<?php
/**
 * SEO meta CSV import / export.
 *
 * Bulk round-trips the per-post SEO fields (title, description, canonical,
 * robots, focus keyword, secondary keywords) so site owners can edit metadata
 * in a spreadsheet and re-import them in bulk.
 *
 * Export streams a CSV; import parses CSV text and writes the recognized
 * columns back to post meta (keyed by post_id), skipping unknown/blank cells.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_SEO_CSV {

    /** CSV columns ↔ meta keys. `post_id` is the join key; title/url are context only. */
    const COLUMNS = array(
        'post_id'            => null, // identity
        'post_title'         => null, // context (read-only on import)
        'url'                => null, // context (read-only on import)
        'meta_title'         => '_digispot_meta_title',
        'meta_description'   => '_digispot_meta_description',
        'canonical_url'      => '_digispot_canonical_url',
        'meta_robots'        => '_digispot_meta_robots',
        'focus_keyword'      => '_digispot_focus_keyword',
        'secondary_keywords' => '_digispot_secondary_keywords',
    );

    /**
     * Build the CSV export as a string.
     *
     * @param array $args { post_type?: string[], per_page?: int, page?: int }
     * @return string CSV text (with header row).
     */
    public function export( $args = array() ) {
        $post_types = isset( $args['post_type'] ) ? (array) $args['post_type'] : array( 'post', 'page' );
        $per_page   = isset( $args['per_page'] ) ? min( 2000, max( 1, (int) $args['per_page'] ) ) : 1000;
        $page       = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;

        $query = new WP_Query( array(
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ) );

        $rows   = array();
        $rows[] = array_keys( self::COLUMNS );

        foreach ( $query->posts as $post_id ) {
            $row = array();
            foreach ( self::COLUMNS as $col => $meta_key ) {
                if ( 'post_id' === $col ) {
                    $row[] = $post_id;
                } elseif ( 'post_title' === $col ) {
                    $row[] = get_the_title( $post_id );
                } elseif ( 'url' === $col ) {
                    $row[] = get_permalink( $post_id );
                } else {
                    $val = get_post_meta( $post_id, $meta_key, true );
                    // Secondary keywords flatten to a comma list. The value may already be
                    // an array (get_post_meta unserializes stored arrays) or a JSON string
                    // (what this plugin's own writers save) — handle both. Passing an array
                    // to json_decode() is a TypeError on PHP 8 and used to fatal the export.
                    if ( '_digispot_secondary_keywords' === $meta_key && '' !== $val ) {
                        if ( is_string( $val ) ) {
                            $decoded = json_decode( $val, true );
                            if ( is_array( $decoded ) ) {
                                $val = $decoded;
                            }
                        }
                        if ( is_array( $val ) ) {
                            $val = implode( ', ', array_map( 'strval', $val ) );
                        }
                    }
                    $row[] = is_scalar( $val ) ? (string) $val : '';
                }
            }
            $rows[] = $row;
        }

        return $this->rows_to_csv( $rows );
    }

    /**
     * Import CSV text and apply recognized columns to post meta.
     *
     * @param string $csv  Raw CSV text (must include a header row with post_id).
     * @return array{updated:int, skipped:int, errors:string[]}
     */
    public function import( $csv ) {
        $result = array( 'updated' => 0, 'skipped' => 0, 'errors' => array() );

        $rows = $this->parse_csv( (string) $csv );
        if ( count( $rows ) < 2 ) {
            $result['errors'][] = 'CSV has no data rows.';
            return $result;
        }

        $header = array_map( 'trim', array_shift( $rows ) );
        $idx    = array_flip( $header );

        if ( ! isset( $idx['post_id'] ) ) {
            $result['errors'][] = 'CSV must include a post_id column.';
            return $result;
        }

        // Which writable columns are present in this CSV?
        $writable = array();
        foreach ( self::COLUMNS as $col => $meta_key ) {
            if ( null !== $meta_key && isset( $idx[ $col ] ) ) {
                $writable[ $col ] = $meta_key;
            }
        }
        if ( empty( $writable ) ) {
            $result['errors'][] = 'CSV has no recognized writable SEO columns.';
            return $result;
        }

        foreach ( $rows as $line => $row ) {
            $post_id = isset( $row[ $idx['post_id'] ] ) ? (int) trim( $row[ $idx['post_id'] ] ) : 0;
            if ( ! $post_id ) {
                continue; // skip blank trailing lines
            }
            if ( ! get_post( $post_id ) || ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
                $result['skipped']++;
                $result['errors'][] = "Row " . ( $line + 2 ) . ": post {$post_id} not found or not editable.";
                continue;
            }

            $changed = false;
            foreach ( $writable as $col => $meta_key ) {
                if ( ! isset( $row[ $idx[ $col ] ] ) ) {
                    continue;
                }
                // Undo the export's spreadsheet-formula guard before sanitising.
                $value = self::unguard( trim( $row[ $idx[ $col ] ] ) );

                $value = $this->sanitize_for( $meta_key, $value );
                // update_post_meta() unslashes; re-slash so a literal backslash survives.
                update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
                $changed = true;
            }

            if ( $changed ) {
                $result['updated']++;
                clean_post_cache( $post_id );
            }
        }

        return $result;
    }

    private function sanitize_for( $meta_key, $value ) {
        switch ( $meta_key ) {
            case '_digispot_canonical_url':
                return esc_url_raw( $value );
            case '_digispot_meta_title':
            case '_digispot_meta_description':
                // Keeps %variables% (sanitize_text_field() would turn %category% into "tegory%").
                return Digispot_Template_Store::clean_text( $value );
            case '_digispot_secondary_keywords':
                $parts = array_filter( array_map( 'trim', preg_split( '/\s*,\s*/', $value ) ) );
                $clean = array();
                foreach ( $parts as $p ) { $clean[ strtolower( $p ) ] = sanitize_text_field( $p ); }
                return wp_json_encode( array_values( $clean ) );
            default:
                return sanitize_text_field( $value );
        }
    }

    // ---- CSV helpers (no temp files; pure string in/out) -----------------

    /**
     * CSV text from rows (first row = header), formula-injection guarded.
     * Shared by other exports (e.g. the AI agent activity log).
     */
    public static function build( array $rows ) {
        return ( new self() )->rows_to_csv( $rows );
    }

    /**
     * Rows from CSV text (empty lines skipped). Shared by other imports
     * (e.g. redirects).
     *
     * @return array<int,array<int,string|null>>
     */
    public static function parse( $text ) {
        return ( new self() )->parse_csv( (string) $text );
    }

    /** Undo the export's formula guard: "'=x" → "=x" (a leading apostrophe before = + - @). */
    public static function unguard( $value ) {
        $value = (string) $value;
        return ( strlen( $value ) > 1 && "'" === $value[0] && in_array( $value[1], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? substr( $value, 1 ) : $value;
    }

    private function rows_to_csv( array $rows ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory stream, not the filesystem; WP_Filesystem cannot handle it.
        $out = fopen( 'php://temp', 'r+' );
        foreach ( $rows as $i => $row ) {
            // Guard data rows (not the header) against CSV formula injection: a
            // cell beginning with = + - @ tab or CR is treated as a formula by
            // Excel/Sheets and can execute on whoever opens the export. A
            // lower-privileged author could plant such a payload in SEO meta, so
            // neutralize it with a leading apostrophe before writing.
            if ( $i > 0 ) {
                $row = array_map( array( $this, 'csv_guard' ), $row );
            }
            fputcsv( $out, $row );
        }
        rewind( $out );
        $csv = stream_get_contents( $out );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://temp is an in-memory stream, not the filesystem; WP_Filesystem cannot handle it.
        fclose( $out );
        return $csv;
    }

    /**
     * Neutralize a CSV cell that could be interpreted as a spreadsheet formula.
     */
    private function csv_guard( $value ) {
        $value = (string) $value;
        if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
            return "'" . $value;
        }
        return $value;
    }

    private function parse_csv( $text ) {
        $rows = array();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory stream, not the filesystem; WP_Filesystem cannot handle it.
        $fh   = fopen( 'php://temp', 'r+' );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- php://temp is an in-memory stream, not the filesystem; WP_Filesystem cannot handle it.
        fwrite( $fh, $text );
        rewind( $fh );
        while ( ( $row = fgetcsv( $fh ) ) !== false ) {
            // Skip fully-empty lines.
            if ( 1 === count( $row ) && ( null === $row[0] || '' === $row[0] ) ) {
                continue;
            }
            $rows[] = $row;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://temp is an in-memory stream, not the filesystem; WP_Filesystem cannot handle it.
        fclose( $fh );
        return $rows;
    }
}
