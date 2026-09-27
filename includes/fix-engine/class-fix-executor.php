<?php
/**
 * FixPlan executor.
 *
 * Applies the fixes of a validated Digispot_FixPlan. Plan validation is atomic
 * (see Digispot_FixPlan_Validator); execution is best-effort per fix so a
 * single failing fix does not roll back the others. Every result carries the
 * before value so a fix can be reverted by issuing the inverse fix.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

require_once __DIR__ . '/class-fixplan.php';

class Digispot_Fix_Executor {

    /**
     * Execute every fix in a plan.
     *
     * @param Digispot_FixPlan $plan    Validated plan.
     * @param bool             $dry_run When true, report what would change without writing.
     * @return array{fix_plan_id: string, dry_run: bool, results: array}
     */
    public function execute_plan( Digispot_FixPlan $plan, bool $dry_run = false ): array {
        $results        = array();
        $touched_posts  = array();

        foreach ( $plan->fixes() as $fix ) {
            $result = $this->execute_fix( $fix, $dry_run );
            if ( 'applied' === $result['status'] && ! empty( $result['post_id'] ) ) {
                $touched_posts[] = (int) $result['post_id'];
            }
            $results[] = $result;
        }

        if ( ! $dry_run ) {
            $unique_touched = array_unique( $touched_posts );
            foreach ( $unique_touched as $post_id ) {
                delete_transient( 'digispot_rendered_' . $post_id );
            }
            $this->queue_reanalysis( $unique_touched );
            if ( file_exists( dirname( __DIR__ ) . '/audit/class-seo-analyzer.php' ) ) {
                require_once dirname( __DIR__ ) . '/audit/class-seo-analyzer.php';
                if ( class_exists( 'Digispot_SEO_Analyzer' ) ) {
                    $analyzer = new Digispot_SEO_Analyzer();
                    foreach ( $unique_touched as $post_id ) {
                        try {
                            $analyzer->analyze_post( $post_id );
                        } catch ( \Throwable $e ) {
                            // ignore error
                        }
                    }
                }
            }
        }

        return array(
            'fix_plan_id' => $plan->id(),
            'dry_run'     => $dry_run,
            'results'     => $results,
        );
    }

    /**
     * Execute one fix. Never throws; failures are reported in the result.
     *
     * @return array{fix_id: string, operation: string, status: string, message: string, post_id: ?int, before: mixed, after: mixed}
     */
    private function execute_fix( Digispot_Fix $fix, bool $dry_run ): array {
        $base = array(
            'fix_id'    => $fix->id(),
            'operation' => $fix->operation(),
            'post_id'   => $fix->post_id(),
            'status'    => 'failed',
            'message'   => '',
            'before'    => null,
            'after'     => null,
        );

        try {
            switch ( $fix->operation() ) {
                case 'set_post_meta':
                    return array_merge( $base, $this->op_set_post_meta( $fix, $dry_run ) );
                case 'set_canonical':
                    return array_merge( $base, $this->op_set_meta_value( $fix, '_digispot_canonical_url', esc_url_raw( (string) $fix->param( 'url' ) ), $dry_run ) );
                case 'set_robots':
                    $directives = $fix->param( 'directives' );
                    $directives = is_array( $directives ) ? implode( ',', array_map( 'sanitize_text_field', $directives ) ) : sanitize_text_field( (string) $directives );
                    return array_merge( $base, $this->op_set_meta_value( $fix, '_digispot_meta_robots', $directives, $dry_run ) );
                case 'set_schema':
                    return array_merge( $base, $this->op_set_schema( $fix, $dry_run ) );
                case 'set_image_alt':
                    return array_merge( $base, $this->op_set_image_alt( $fix, $dry_run ) );
                case 'set_h1':
                    return array_merge( $base, self::set_post_h1( (int) $this->require_post_id( $fix ), (string) $fix->param( 'text' ), $dry_run ) );
                case 'create_redirect':
                    return array_merge( $base, $this->op_create_redirect( $fix, $dry_run ) );
                case 'patch_content':
                    return array_merge( $base, $this->op_patch_content( $fix, $dry_run ) );
                case 'regenerate_sitemap':
                    return array_merge( $base, $this->op_regenerate_sitemap( $dry_run ) );
                case 'submit_to_index':
                    return array_merge( $base, $this->op_submit_to_index( $fix, $dry_run ) );
                default:
                    return array_merge( $base, array(
                        'status'  => 'unsupported',
                        'message' => sprintf( 'Operation %s is whitelisted but has no executor yet.', $fix->operation() ),
                    ) );
            }
        } catch ( Exception $e ) {
            return array_merge( $base, array( 'message' => $e->getMessage() ) );
        }
    }

    /** @throws Exception When the fix has no valid post. */
    private function require_post_id( Digispot_Fix $fix ): int {
        $post_id = $fix->post_id() ?: (int) $fix->param( 'post_id' );
        if ( ! $post_id || ! get_post( $post_id ) ) {
            throw new Exception( esc_html( "Post {$post_id} not found." ) );
        }
        return $post_id;
    }

    private function op_set_post_meta( Digispot_Fix $fix, bool $dry_run ): array {
        // The validator already restricts meta_key to ^_digispot_[a-z_]+$.
        $meta_key = (string) $fix->param( 'meta_key' );
        $value    = sanitize_textarea_field( (string) $fix->param( 'value' ) );
        return $this->op_set_meta_value( $fix, $meta_key, $value, $dry_run );
    }

    private function op_set_meta_value( Digispot_Fix $fix, string $meta_key, string $value, bool $dry_run ): array {
        $post_id = $this->require_post_id( $fix );
        $before  = get_post_meta( $post_id, $meta_key, true );

        if ( ! $dry_run ) {
            update_post_meta( $post_id, $meta_key, $value );
        }

        return array(
            'status'  => 'applied',
            'message' => sprintf( '%s %s on post %d.', $dry_run ? 'Would set' : 'Set', $meta_key, $post_id ),
            'post_id' => $post_id,
            'before'  => $before,
            'after'   => $value,
        );
    }

    private function op_set_schema( Digispot_Fix $fix, bool $dry_run ): array {
        $post_id = $this->require_post_id( $fix );
        $schema  = $fix->param( 'schema' );
        $decoded = is_array( $schema ) ? $schema : json_decode( (string) $schema, true );

        if ( ! is_array( $decoded ) ) {
            throw new Exception( 'Schema is not valid JSON.' );
        }

        $json = wp_json_encode( $decoded );

        // Write to the page-schemas table: that is the store Digispot_Schema_Renderer
        // reads, so writing only the legacy meta made applied fixes a no-op on the
        // rendered page. The legacy meta is kept in sync for the readers that still
        // consume it directly (page-detail API, Rank Math import parity).
        $existing = class_exists( 'Digispot_Page_Schema_Manager' )
            ? Digispot_Page_Schema_Manager::get_page_schema_with_fallback( $post_id )
            : null;
        $before   = ( $existing && ! empty( $existing['schema_json'] ) )
            ? wp_json_encode( $existing['schema_json'] )
            : get_post_meta( $post_id, '_digispot_schema_markup', true );

        if ( ! $dry_run ) {
            if ( class_exists( 'Digispot_Page_Schema_Manager' ) ) {
                Digispot_Page_Schema_Manager::save_page_schema(
                    $post_id,
                    array(
                        'schema_mode'   => ( $existing && ! empty( $existing['schema_mode'] ) )
                            ? $existing['schema_mode']
                            : 'site_and_page',
                        'schema_type'   => isset( $decoded['@type'] ) ? $decoded['@type'] : null,
                        'schema_json'   => $decoded,
                        'auto_generate' => false,
                    )
                );
            }

            update_post_meta( $post_id, '_digispot_schema_markup', $json );
        }

        return array(
            'status'  => 'applied',
            'message' => sprintf( '%s page schema on post %d.', $dry_run ? 'Would set' : 'Set', $post_id ),
            'post_id' => $post_id,
            'before'  => $before,
            'after'   => $json,
        );
    }

    private function op_set_image_alt( Digispot_Fix $fix, bool $dry_run ): array {
        $result = self::set_image_alt( (int) $fix->param( 'attachment_id' ), (string) $fix->param( 'alt' ), $dry_run );
        if ( 'applied' !== $result['status'] ) {
            throw new Exception( esc_html( $result['message'] ) );
        }
        return $result;
    }

    /**
     * Set the alt text on a media-library attachment.
     *
     * Shared by the FixPlan executor and the /image-alt REST endpoint so there
     * is one validated code path that writes `_wp_attachment_image_alt`.
     *
     * @return array{status: string, message: string, attachment_id: int, before: mixed, after: mixed}
     */
    public static function set_image_alt( int $attachment_id, string $alt, bool $dry_run = false ): array {
        $alt        = sanitize_text_field( $alt );
        $attachment = get_post( $attachment_id );

        if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
            return array(
                'status'        => 'failed',
                'message'       => "Attachment {$attachment_id} not found.",
                'attachment_id' => $attachment_id,
                'before'        => null,
                'after'         => null,
            );
        }

        $before = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );

        if ( ! $dry_run ) {
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
        }

        return array(
            'status'        => 'applied',
            'message'       => sprintf( '%s alt text on attachment %d.', $dry_run ? 'Would set' : 'Set', $attachment_id ),
            'attachment_id' => $attachment_id,
            'before'        => $before,
            'after'         => $alt,
        );
    }

    private function op_create_redirect( Digispot_Fix $fix, bool $dry_run ): array {
        if ( ! class_exists( 'Digispot_Redirects_Manager' ) ) {
            require_once dirname( __DIR__ ) . '/redirects-management.php';
        }

        $source = (string) $fix->param( 'source' );
        $target = (string) $fix->param( 'target' );
        $type   = (int) $fix->param( 'type' );

        if ( $dry_run ) {
            return array(
                'status'  => 'applied',
                'message' => sprintf( 'Would create %d redirect %s -> %s.', $type, $source, $target ),
                'after'   => compact( 'source', 'target', 'type' ),
            );
        }

        $manager = new Digispot_Redirects_Manager();
        $created = $manager->create_redirect( $source, $target, $type );
        if ( is_wp_error( $created ) ) {
            throw new Exception( esc_html( $created->get_error_message() ) );
        }

        return array(
            'status'  => 'applied',
            'message' => sprintf( 'Created %d redirect %s -> %s.', $type, $source, $target ),
            'after'   => compact( 'source', 'target', 'type' ),
        );
    }

    /**
     * Apply a structured content patch to a post's post_content.
     *
     * The `diff` param is an ordered list of literal find/replace operations:
     *   [ { "find": "exact old text", "replace": "new text", "expect_count"?: int }, ... ]
     *
     * Semantics (deliberately conservative — content edits are high-risk):
     *  - `find` must be a non-empty literal string (no regex) and must be
     *    present in the current content; a missing `find` fails the whole patch.
     *  - If `expect_count` is given, the number of occurrences of `find` must
     *    match exactly, else the patch fails — this guards against an edit
     *    landing in more places than intended.
     *  - All operations are validated against a working copy first, then
     *    applied together; the patch is atomic (all-or-nothing) and a revision
     *    is saved before writing so it is reversible.
     */
    private function op_patch_content( Digispot_Fix $fix, bool $dry_run ): array {
        $post_id = $this->require_post_id( $fix );
        $diff    = $fix->param( 'diff' );

        if ( ! is_array( $diff ) || empty( $diff ) ) {
            throw new Exception( 'patch_content diff must be a non-empty array of {find, replace} operations.' );
        }

        $post    = get_post( $post_id );
        $before  = $post->post_content;
        $working = $before;
        $applied = 0;

        foreach ( $diff as $i => $op ) {
            if ( ! is_array( $op ) || ! isset( $op['find'], $op['replace'] ) ) {
                throw new Exception( esc_html( "patch_content op #{$i} must have 'find' and 'replace'." ) );
            }
            $find    = (string) $op['find'];
            $replace = wp_kses_post( (string) $op['replace'] );

            if ( '' === $find ) {
                throw new Exception( esc_html( "patch_content op #{$i} has an empty 'find'." ) );
            }

            $count = substr_count( $working, $find );
            if ( 0 === $count ) {
                throw new Exception( esc_html( "patch_content op #{$i}: 'find' text not present in content." ) );
            }
            if ( isset( $op['expect_count'] ) && (int) $op['expect_count'] !== $count ) {
                throw new Exception( esc_html( sprintf( "patch_content op #%d: expected %d occurrence(s) of 'find' but found %d.", $i, (int) $op['expect_count'], $count ) ) );
            }

            $working = str_replace( $find, $replace, $working );
            $applied++;
        }

        if ( ! $dry_run ) {
            wp_save_post_revision( $post_id );
            $result = wp_update_post( array( 'ID' => $post_id, 'post_content' => $working ), true );
            if ( is_wp_error( $result ) ) {
                throw new Exception( esc_html( $result->get_error_message() ) );
            }
        }

        return array(
            'status'  => 'applied',
            'message' => sprintf( '%s %d content patch(es) on post %d.', $dry_run ? 'Would apply' : 'Applied', $applied, $post_id ),
            'post_id' => $post_id,
            'before'  => $before,
            'after'   => $working,
        );
    }

    private function op_submit_to_index( Digispot_Fix $fix, bool $dry_run ): array {
        if ( ! class_exists( 'Digispot_IndexNow' ) ) {
            require_once dirname( __DIR__ ) . '/class-indexnow.php';
        }
        $urls = $fix->param( 'urls' );
        $urls = is_array( $urls ) ? $urls : array_filter( array_map( 'trim', explode( "\n", (string) $urls ) ) );

        $result = ( new Digispot_IndexNow() )->submit( $urls, $dry_run );
        if ( 'applied' !== $result['status'] ) {
            throw new Exception( esc_html( $result['message'] ) );
        }
        return array(
            'status'  => 'applied',
            'message' => $result['message'],
            'after'   => array( 'submitted' => $result['submitted'], 'host' => $result['host'] ),
        );
    }

    private function op_regenerate_sitemap( bool $dry_run ): array {
        if ( $dry_run ) {
            return array(
                'status'  => 'applied',
                'message' => 'Would regenerate all sitemaps.',
            );
        }

        if ( ! class_exists( 'Digispot_Sitemap_Generator' ) ) {
            require_once dirname( __DIR__ ) . '/sitemap-generator.php';
        }

        $generator = new Digispot_Sitemap_Generator();
        $generator->digispot_generate_custom_sitemaps();

        return array(
            'status'  => 'applied',
            'message' => 'Regenerated sitemaps.',
        );
    }

    /**
     * Set the H1 of a post so the live rendered page shows the requested text.
     *
     * Never overwrites other headings. Order:
     * 1. Elementor: rewrite the first heading widget already set to h1.
     * 2. Content &lt;h1&gt; that IS the page's main (first rendered) H1: edit its text in place.
     * 3. Live page confirmed to have no H1: insert one (Elementor widget / core/heading block / &lt;h1&gt;).
     * 4. Otherwise post_title (the theme-rendered H1 on standard themes).
     *
     * Shared with the update-content REST handler.
     *
     * @return array{status: string, message: string, post_id: int, before: mixed, after: mixed, target: string}
     */
    public static function set_post_h1( int $post_id, string $text, bool $dry_run = false ): array {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return array(
                'status'  => 'failed',
                'message' => "Post {$post_id} not found.",
                'post_id' => $post_id,
                'before'  => null,
                'after'   => null,
                'target'  => 'none',
            );
        }

        $text = sanitize_text_field( $text );
        if ( '' === $text ) {
            return array(
                'status'  => 'failed',
                'message' => 'H1 text cannot be empty.',
                'post_id' => $post_id,
                'before'  => null,
                'after'   => null,
                'target'  => 'none',
            );
        }

        $elementor_raw = get_post_meta( $post_id, '_elementor_data', true );
        $is_elementor  = ! empty( $elementor_raw ) && 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true );

        if ( $is_elementor ) {
            $data = json_decode( $elementor_raw, true );
            if ( is_array( $data ) ) {
                $before  = null;
                $target  = '';
                $patched = self::patch_first_h1_heading( $data, $text, $before );
                if ( $patched ) {
                    $target = 'elementor_heading_widget';
                } elseif ( '' === self::rendered_first_h1( $post_id ) ) {
                    // Live page has no H1 at all (theme title hidden) — add one.
                    $patched = self::insert_h1_heading_at_top( $data, $text );
                    $target  = 'elementor_heading_inserted';
                }

                if ( $patched ) {
                    if ( ! $dry_run ) {
                        update_post_meta( $post_id, '_elementor_data', wp_slash( wp_json_encode( $data ) ) );
                        // Keep WP title in sync (does not alone fix Elementor-hidden titles).
                        wp_update_post(
                            array(
                                'ID'         => $post_id,
                                'post_title' => $text,
                            ),
                            true
                        );
                        if ( class_exists( '\Elementor\Plugin' ) ) {
                            \Elementor\Plugin::$instance->files_manager->clear_cache();
                        }
                        delete_post_meta( $post_id, '_elementor_css' );
                    }
                    return array(
                        'status'  => 'applied',
                        'message' => sprintf(
                            '%s Elementor H1 on post %d (%s).',
                            $dry_run ? 'Would update' : 'Updated',
                            $post_id,
                            $target
                        ),
                        'post_id' => $post_id,
                        'before'  => $before,
                        'after'   => $text,
                        'target'  => $target,
                    );
                }
            }
        } else {
            $content    = (string) $post->post_content;
            $content_h1 = preg_match( '/<h1\b[^>]*>(.*?)<\/h1>/is', $content, $m ) ? $m[1] : null;
            $live_h1    = self::rendered_first_h1( $post_id );
            $new_content = null;
            $before      = null;
            $target      = '';

            if ( null !== $content_h1 ) {
                // Only edit the content H1 when it is the page's main H1 (theme does not render its own first).
                if ( is_string( $live_h1 ) && '' !== $live_h1 && self::normalize_heading( $live_h1 ) === self::normalize_heading( $content_h1 ) ) {
                    $before      = trim( html_entity_decode( wp_strip_all_tags( $content_h1 ), ENT_QUOTES, 'UTF-8' ) );
                    $safe        = esc_html( $text );
                    $new_content = preg_replace_callback(
                        '/(<h1\b[^>]*>)(.*?)(<\/h1>)/is',
                        static function ( $mm ) use ( $safe ) {
                            return $mm[1] . $safe . $mm[3];
                        },
                        $content,
                        1
                    );
                    $target = 'post_content_h1';
                }
            } elseif ( '' === $live_h1 ) {
                // Live page confirmed to have no H1 — insert one at the top of the content.
                $safe = esc_html( $text );
                if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
                    $class       = version_compare( get_bloginfo( 'version' ), '6.2', '>=' ) ? ' class="wp-block-heading"' : '';
                    $new_content = "<!-- wp:heading {\"level\":1} -->\n<h1{$class}>{$safe}</h1>\n<!-- /wp:heading -->\n\n" . $content;
                    $target      = 'gutenberg_heading_inserted';
                } else {
                    $new_content = '<h1>' . $safe . '</h1>' . "\n\n" . $content;
                    $target      = 'post_content_h1_inserted';
                }
            }

            if ( is_string( $new_content ) ) {
                if ( ! $dry_run ) {
                    wp_save_post_revision( $post_id );
                    $updated = wp_update_post(
                        array(
                            'ID'           => $post_id,
                            'post_content' => $new_content,
                            'post_title'   => $text,
                        ),
                        true
                    );
                    if ( is_wp_error( $updated ) ) {
                        return array(
                            'status'  => 'failed',
                            'message' => $updated->get_error_message(),
                            'post_id' => $post_id,
                            'before'  => $before,
                            'after'   => null,
                            'target'  => $target,
                        );
                    }
                }
                return array(
                    'status'  => 'applied',
                    'message' => sprintf( '%s content H1 on post %d (%s).', $dry_run ? 'Would update' : 'Updated', $post_id, $target ),
                    'post_id' => $post_id,
                    'before'  => $before,
                    'after'   => $text,
                    'target'  => $target,
                );
            }
        }

        // Standard path: the post title is the rendered H1 on standard themes.
        $before = $post->post_title;
        if ( ! $dry_run ) {
            wp_save_post_revision( $post_id );
            $updated = wp_update_post(
                array(
                    'ID'         => $post_id,
                    'post_title' => $text,
                ),
                true
            );
            if ( is_wp_error( $updated ) ) {
                return array(
                    'status'  => 'failed',
                    'message' => $updated->get_error_message(),
                    'post_id' => $post_id,
                    'before'  => $before,
                    'after'   => null,
                    'target'  => 'post_title',
                );
            }
        }

        return array(
            'status'  => 'applied',
            'message' => sprintf( '%s post_title on post %d.', $dry_run ? 'Would update' : 'Updated', $post_id ),
            'post_id' => $post_id,
            'before'  => $before,
            'after'   => $text,
            'target'  => 'post_title',
        );
    }

    /**
     * First H1 text on the live rendered page (same cached fetch the audit uses).
     *
     * @return string|null Heading text, '' when the page has no H1, null when the page could not be fetched.
     */
    private static function rendered_first_h1( int $post_id ) {
        if ( ! class_exists( 'Digispot_Checker_Base' ) ) {
            $base = dirname( __DIR__ ) . '/audit/class-checker-base.php';
            if ( ! file_exists( $base ) ) {
                return null;
            }
            require_once $base;
        }

        $reader = new class() extends Digispot_Checker_Base {
            public function check( $post_id ) {
                return array();
            }
            public function html( $post_id ) {
                return $this->get_rendered_page_html( $post_id );
            }
        };

        $html = (string) $reader->html( $post_id );
        if ( '' === $html ) {
            return null;
        }
        return preg_match( '/<h1\b[^>]*>(.*?)<\/h1>/is', $html, $m ) ? $m[1] : '';
    }

    /**
     * Plain, comparable heading text.
     */
    private static function normalize_heading( string $html ): string {
        $text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
        return strtolower( trim( preg_replace( '/\s+/u', ' ', $text ) ) );
    }

    /**
     * Depth-first search for the first heading widget with header_size h1 and
     * replace its title. Returns true when a widget was patched; $before
     * receives the previous heading text.
     */
    private static function patch_first_h1_heading( array &$elements, string $text, &$before ): bool {
        foreach ( $elements as &$element ) {
            if ( ( $element['widgetType'] ?? '' ) === 'heading'
                && ( $element['settings']['header_size'] ?? 'h2' ) === 'h1' ) {
                $before                       = $element['settings']['title'] ?? '';
                $element['settings']['title'] = $text;
                return true;
            }
            if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
                if ( self::patch_first_h1_heading( $element['elements'], $text, $before ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Insert a new Elementor H1 heading widget at the top of the first column/container.
     */
    private static function insert_h1_heading_at_top( array &$data, string $text ): bool {
        $widget = array(
            'id'         => self::generate_elementor_id(),
            'elType'     => 'widget',
            'widgetType' => 'heading',
            'isInner'    => false,
            'settings'   => array(
                'title'       => $text,
                'header_size' => 'h1',
            ),
            'elements'   => array(),
        );

        if ( empty( $data ) ) {
            $data[] = array(
                'id'       => self::generate_elementor_id(),
                'elType'   => 'section',
                'isInner'  => false,
                'settings' => array(),
                'elements' => array(
                    array(
                        'id'       => self::generate_elementor_id(),
                        'elType'   => 'column',
                        'isInner'  => false,
                        'settings' => array( '_column_size' => 100 ),
                        'elements' => array( $widget ),
                    ),
                ),
            );
            return true;
        }

        if ( self::prepend_widget_to_first_host( $data, $widget ) ) {
            return true;
        }

        // Fallback: new section at the top of the document.
        array_unshift(
            $data,
            array(
                'id'       => self::generate_elementor_id(),
                'elType'   => 'section',
                'isInner'  => false,
                'settings' => array(),
                'elements' => array(
                    array(
                        'id'       => self::generate_elementor_id(),
                        'elType'   => 'column',
                        'isInner'  => false,
                        'settings' => array( '_column_size' => 100 ),
                        'elements' => array( $widget ),
                    ),
                ),
            )
        );
        return true;
    }

    /**
     * Prepend a widget into the first Elementor column or container found.
     */
    private static function prepend_widget_to_first_host( array &$elements, array $widget ): bool {
        foreach ( $elements as &$el ) {
            $type = $el['elType'] ?? '';
            if ( 'column' === $type || 'container' === $type ) {
                if ( ! isset( $el['elements'] ) || ! is_array( $el['elements'] ) ) {
                    $el['elements'] = array();
                }
                array_unshift( $el['elements'], $widget );
                return true;
            }
            if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
                if ( self::prepend_widget_to_first_host( $el['elements'], $widget ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return string 7-char Elementor-style element id
     */
    private static function generate_elementor_id(): string {
        return substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 7 );
    }

    /**
     * Queue re-analysis for posts changed by this plan so audit scores refresh.
     *
     * @param int[] $post_ids
     */
    private function queue_reanalysis( array $post_ids ): void {
        if ( empty( $post_ids ) || ! class_exists( 'Digispot_SEO_Async_Handler' ) ) {
            return;
        }

        $handler = new Digispot_SEO_Async_Handler();
        foreach ( $post_ids as $post_id ) {
            $post = get_post( $post_id );
            if ( $post ) {
                $handler->on_post_save( $post_id, $post, true );
            }
        }
    }
}
