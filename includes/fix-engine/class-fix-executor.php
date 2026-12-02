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

require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-page-fetcher.php';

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
        $meta_keys      = array();

        // Local plans (bulk-apply) reuse deterministic fix ids per post+field, so
        // only Cloud plans are tracked (and deduplicated) by fix id; every plan's
        // changes share its plan id as the change-history batch.
        $cloud_plan = 0 !== strpos( $plan->id(), 'local_' );
        // The fix engine labels its own writes unless a caller (AI, agent) already did.
        Digispot_Fix_Log_Recorder::begin(
            array(
                'batch_id' => $plan->id(),
                'source'   => Digispot_Fix_Log_Recorder::in_context() ? '' : 'fix',
            )
        );

        foreach ( $plan->fixes() as $fix ) {
            if ( ! $dry_run && $cloud_plan && Digispot_Fix_Log::fix_applied( $plan->id(), $fix->id() ) ) {
                $results[] = array(
                    'fix_id'    => $fix->id(),
                    'operation' => $fix->operation(),
                    'post_id'   => $fix->post_id(),
                    'status'    => 'skipped',
                    'message'   => 'Already applied.',
                    'before'    => null,
                    'after'     => null,
                );
                continue;
            }
            Digispot_Fix_Log_Recorder::begin( array( 'fix_id' => $cloud_plan ? $fix->id() : '' ) );
            try {
                $result = $this->execute_fix( $fix, $dry_run );
            } finally {
                Digispot_Fix_Log_Recorder::end();
            }
            if ( 'set_post_meta' === $fix->operation() ) {
                $meta_keys[ $fix->id() ] = (string) $fix->param( 'meta_key' );
            }
            if ( 'applied' === $result['status'] && ! empty( $result['post_id'] ) ) {
                $touched_posts[] = (int) $result['post_id'];
            }
            $results[] = $result;
        }

        Digispot_Fix_Log_Recorder::end();

        if ( ! $dry_run ) {
            $unique_touched = array_values( array_unique( $touched_posts ) );

            // Purge page caches → check the live page → re-analyse (the verifier seeds the
            // rendered-HTML cache, so the re-analysis below needs no second fetch). A problem
            // here must never turn an applied fix into a failure.
            try {
                $results = $this->purge_and_verify( $results, $unique_touched, $meta_keys );
            } catch ( \Throwable $e ) {
                foreach ( $unique_touched as $post_id ) {
                    Digispot_Page_Fetcher::cache_forget( (int) $post_id );
                }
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
                case 'delete_redirect':
                    return array_merge( $base, $this->op_delete_redirect( $fix, $dry_run ) );
                case 'patch_content':
                    return array_merge( $base, $this->op_patch_content( $fix, $dry_run ) );
                case 'regenerate_sitemap':
                    return array_merge( $base, $this->op_regenerate_sitemap( $dry_run ) );
                case 'enable_title_rewrite':
                    return array_merge( $base, $this->op_enable_title_rewrite( $dry_run ) );
                case 'set_search_visibility':
                    return array_merge( $base, $this->op_set_search_visibility( $fix, $dry_run ) );
                case 'update_site_seo_settings':
                    return array_merge( $base, $this->op_update_site_seo_settings( $fix, $dry_run ) );
                case 'set_lcp_image':
                    return array_merge( $base, $this->op_set_lcp_image( $fix, $dry_run ) );
                case 'submit_to_index':
                    return array_merge( $base, $this->op_submit_to_index( $fix, $dry_run ) );
                case 'update_title_template':
                    return array_merge( $base, $this->op_update_title_template( $fix, $dry_run ) );
                default:
                    return array_merge( $base, array(
                        'status'  => 'unsupported',
                        'message' => sprintf( 'Operation %s is whitelisted but has no executor yet.', $fix->operation() ),
                    ) );
            }
        } catch ( \Throwable $e ) {
            // \Throwable (not just Exception) so a PHP 8 Error inside an
            // adapter write (TypeError, DivisionByZeroError) is isolated to
            // this one fix instead of fatalling the whole plan/bulk-apply —
            // same rationale as the checker registry's own \Throwable catch.
            return array_merge( $base, array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * Clear page caches for every touched post, then verify the live page for
     * up to Digispot_Live_Verifier::MAX_PER_REQUEST posts and attach the outcome
     * to each fix result as `verification`.
     *
     * @param array $results        Fix results.
     * @param int[] $touched_posts  Posts with at least one applied fix.
     * @param array $meta_keys      fix_id => meta_key for set_post_meta fixes.
     * @return array Results with `verification` added.
     */
    private function purge_and_verify( array $results, array $touched_posts, array $meta_keys ): array {
        require_once dirname( __DIR__ ) . '/compat/class-cache-purger.php';
        require_once __DIR__ . '/class-live-verifier.php';

        // Which live fields each post's applied fixes should change.
        $fields    = array();
        $overrides = array();
        foreach ( $results as $i => $result ) {
            $field = ( 'applied' === $result['status'] ) ? $this->verifiable_field( $result, $meta_keys ) : null;
            if ( null !== $field && ! empty( $result['post_id'] ) ) {
                $pid              = (int) $result['post_id'];
                $fields[ $pid ][] = $field;
                if ( 'h1' === $field && is_string( $result['after'] ) ) {
                    $overrides[ $pid ]['h1'] = $result['after'];
                }
            }
        }

        $verifications     = array();
        $checked           = 0;
        // Once the server can't reach its own front end for one post, further
        // fetches will time out the same way; stop trying for the rest of this
        // request instead of stacking up 15s-timeout attempts, and mark them
        // so the re-analysis that follows doesn't try to fetch them either.
        $site_unreachable  = false;
        foreach ( $touched_posts as $post_id ) {
            $purge = Digispot_Cache_Purger::purge_post( (int) $post_id );
            if ( empty( $fields[ $post_id ] ) ) {
                continue;
            }
            if ( $checked >= Digispot_Live_Verifier::MAX_PER_REQUEST || $site_unreachable ) {
                $verifications[ $post_id ] = array(
                    'status'  => Digispot_Live_Verifier::DEFERRED,
                    'url'     => (string) get_permalink( $post_id ),
                    'fields'  => array(),
                    'hint'    => $site_unreachable
                        ? __( 'Saved. Digispot couldn\'t reach your site to check earlier changes, so it skipped checking this one too.', 'digispot-ai' )
                        : __( 'Saved. The next audit will check this page live.', 'digispot-ai' ),
                    'vendors' => $purge['vendors'],
                    'fix'     => null,
                );
                if ( $site_unreachable ) {
                    // Skip the checker's own fetch during the analyze_post() pass below.
                    Digispot_Page_Fetcher::cache_set( (int) $post_id, '', 5 * MINUTE_IN_SECONDS );
                }
                continue;
            }
            ++$checked;
            $expected                  = Digispot_Live_Verifier::expected_from_meta( (int) $post_id, $fields[ $post_id ], $overrides[ $post_id ] ?? array() );
            $verifications[ $post_id ] = Digispot_Live_Verifier::verify( (int) $post_id, $expected, $purge['vendors'] );
            if ( Digispot_Live_Verifier::UNREACHABLE === $verifications[ $post_id ]['status'] ) {
                $site_unreachable = true;
            }
        }

        $skipped = array(
            'status'  => Digispot_Live_Verifier::SKIPPED,
            'url'     => '',
            'fields'  => array(),
            'hint'    => '',
            'vendors' => array(),
            'fix'     => null,
        );
        foreach ( $results as $i => $result ) {
            $pid   = (int) ( $result['post_id'] ?? 0 );
            $field = ( 'applied' === $result['status'] ) ? $this->verifiable_field( $result, $meta_keys ) : null;
            if ( 'applied' !== $result['status'] ) {
                continue;
            }
            $results[ $i ]['verification'] = ( null !== $field && isset( $verifications[ $pid ] ) ) ? $verifications[ $pid ] : $skipped;
        }
        return $results;
    }

    /**
     * The live field an applied fix changes, or null when there is nothing to check live.
     */
    private function verifiable_field( array $result, array $meta_keys ): ?string {
        switch ( $result['operation'] ?? '' ) {
            case 'set_canonical':
                return 'canonical';
            case 'set_robots':
                return 'robots';
            case 'set_h1':
                return 'h1';
            case 'set_post_meta':
                // Only meta the head prints; other keys (focus keyword…) aren't visible.
                $key = (string) ( $meta_keys[ $result['fix_id'] ?? '' ] ?? '' );
                if ( '_digispot_meta_title' === $key ) {
                    return 'title';
                }
                if ( '_digispot_meta_description' === $key ) {
                    return 'description';
                }
                return null;
        }
        return null;
    }

    /**
     * Site-wide switch: rewrite hard-coded theme titles. Clears all page caches.
     */
    private function op_enable_title_rewrite( bool $dry_run ): array {
        require_once dirname( __DIR__ ) . '/compat/class-theme-compat.php';
        $before = Digispot_Theme_Compat::title_rewrite_enabled();
        if ( ! $dry_run ) {
            Digispot_Theme_Compat::set_title_rewrite( true );
        }
        return array(
            'status'  => 'applied',
            'post_id' => null,
            'before'  => $before,
            'after'   => true,
            'message' => $dry_run ? 'Would turn on Title rewrite.' : 'Title rewrite turned on.',
        );
    }

    /** Site scope: flip blog_public. */
    /**
     * Only enabling visibility is a whitelisted one-click action (only
     * reversible, low-blast site fixes only). Discouraging search engines is
     * a deliberate, high-consequence choice a site owner makes in Settings ->
     * Reading itself, never something the audit's own "Fix" button should be
     * able to do to a site.
     */
    /** Title template for one post type (Titles & meta), recorded as an option change. */
    private function op_update_title_template( Digispot_Fix $fix, bool $dry_run ): array {
        if ( ! class_exists( 'Digispot_Template_Store' ) ) {
            throw new Exception( 'Titles & meta is not available.' );
        }
        $object = 'pt_' . sanitize_key( (string) $fix->param( 'post_type' ) );
        if ( ! Digispot_Template_Store::is_object( $object ) ) {
            throw new Exception( 'Unknown post type.' );
        }
        $template = Digispot_Template_Store::clean_template( (string) $fix->param( 'template' ) );
        if ( '' === $template ) {
            throw new Exception( 'The title template is empty.' );
        }
        $saved = Digispot_Template_Store::get( $object );
        if ( ! $dry_run ) {
            Digispot_Template_Store::set( $object, array( 'title' => $template ) );
        }
        return array(
            'status'  => 'applied',
            'message' => sprintf( '%s the title template for %s.', $dry_run ? 'Would set' : 'Set', $object ),
            'before'  => $saved ? $saved['title'] : null,
            'after'   => $template,
        );
    }

    private function op_set_search_visibility( Digispot_Fix $fix, bool $dry_run ): array {
        $before = (int) get_option( 'blog_public', 1 );

        if ( ! (bool) $fix->param( 'public' ) ) {
            return array(
                'status'  => 'failed',
                'post_id' => null,
                'before'  => $before,
                'after'   => $before,
                'message' => 'Only enabling visibility is supported',
            );
        }

        if ( ! $dry_run ) {
            update_option( 'blog_public', 1 );
        }
        return array(
            'status'  => 'applied',
            'post_id' => null,
            'before'  => $before,
            'after'   => 1,
            'message' => $dry_run ? 'Would make the site visible to search engines.' : 'Site is now visible to search engines.',
        );
    }

    /**
     * Site scope: Titles & meta. Merges only the separator and the per-type
     * fields sent (unknown types/fields are refused), cleans templates with
     * Digispot_Template_Store's own rules, and writes the option once so the
     * change history holds one undoable row.
     *
     * @throws Exception On invalid input.
     */
    private function op_update_site_seo_settings( Digispot_Fix $fix, bool $dry_run ): array {
        if ( ! class_exists( 'Digispot_Template_Store' ) ) {
            throw new Exception( 'Titles & meta is not available.' );
        }
        $input = $fix->param( 'titles_meta' );
        if ( ! is_array( $input ) || ! $input ) {
            throw new Exception( 'titles_meta must be an object with "separator" and/or "types".' );
        }
        $unknown = array_diff( array_keys( $input ), array( 'separator', 'types' ) );
        if ( $unknown ) {
            throw new Exception( esc_html( 'Unknown Titles & meta settings: ' . implode( ', ', $unknown ) ) );
        }

        $raw    = get_option( Digispot_Template_Store::OPTION, array() );
        $next   = is_array( $raw ) ? $raw : array();
        $before = array();
        $after  = array();

        if ( array_key_exists( 'separator', $input ) ) {
            $sep = (string) $input['separator'];
            if ( ! in_array( $sep, Digispot_Template_Store::SEPARATORS, true ) ) {
                throw new Exception( esc_html( 'Unknown title separator. Use one of: ' . implode( ' ', Digispot_Template_Store::SEPARATORS ) ) );
            }
            $before['separator'] = Digispot_Template_Store::separator();
            $after['separator']  = $sep;
            $next['separator']   = $sep;
        }

        $types = $input['types'] ?? array();
        if ( ! is_array( $types ) ) {
            throw new Exception( '"types" must be an object of page type id => settings.' );
        }
        foreach ( $types as $object => $settings ) {
            $object = (string) $object;
            if ( ! Digispot_Template_Store::is_object( $object ) ) {
                throw new Exception( esc_html( sprintf( 'Unknown page type: %s.', $object ) ) );
            }
            if ( ! is_array( $settings ) || ! $settings ) {
                throw new Exception( esc_html( sprintf( 'Settings for %s must be an object.', $object ) ) );
            }
            $extra = array_diff( array_keys( $settings ), array( 'title', 'description', 'noindex', 'nofollow' ) );
            if ( $extra ) {
                throw new Exception( esc_html( sprintf( 'Unknown settings for %1$s: %2$s.', $object, implode( ', ', $extra ) ) ) );
            }
            $saved   = Digispot_Template_Store::get( $object );
            $current = $saved ?? digispot_titles_meta_recommended( $object );
            $row     = array(
                'title'       => array_key_exists( 'title', $settings ) ? Digispot_Template_Store::clean_template( $settings['title'] ) : (string) ( $current['title'] ?? '' ),
                'description' => array_key_exists( 'description', $settings ) ? Digispot_Template_Store::clean_template( $settings['description'] ) : (string) ( $current['description'] ?? '' ),
                'noindex'     => array_key_exists( 'noindex', $settings ) ? (bool) $settings['noindex'] : ! empty( $current['noindex'] ),
                'nofollow'    => array_key_exists( 'nofollow', $settings ) ? (bool) $settings['nofollow'] : ! empty( $current['nofollow'] ),
            );
            $before['types'][ $object ] = $saved;
            $after['types'][ $object ]  = $row;
            $next['types']              = (array) ( $next['types'] ?? array() );
            $next['types'][ $object ]   = $row;
        }

        if ( ! $after ) {
            throw new Exception( 'Send a separator or at least one page type to change.' );
        }
        if ( ! $dry_run ) {
            update_option( Digispot_Template_Store::OPTION, $next, true );
        }

        return array(
            'status'  => 'applied',
            'post_id' => null,
            'before'  => $before,
            'after'   => $after,
            'message' => $dry_run ? 'Would update the Titles & meta settings.' : 'Titles & meta settings updated.',
        );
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
        // Titles and descriptions may hold %variables%, which sanitize_textarea_field() mangles.
        $value = in_array( $meta_key, array( '_digispot_meta_title', '_digispot_meta_description' ), true )
            ? Digispot_Template_Store::clean_text( (string) $fix->param( 'value' ) )
            : sanitize_textarea_field( (string) $fix->param( 'value' ) );
        return $this->op_set_meta_value( $fix, $meta_key, $value, $dry_run );
    }

    private function op_set_meta_value( Digispot_Fix $fix, string $meta_key, string $value, bool $dry_run ): array {
        $post_id = $this->require_post_id( $fix );
        $before  = get_post_meta( $post_id, $meta_key, true );

        if ( ! $dry_run ) {
            update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
            // A registered sanitizer may refuse the value (invalid JSON stored as
            // ''): report what really landed, not what was asked for.
            $stored = (string) get_post_meta( $post_id, $meta_key, true );
            if ( '' !== $value && '' === $stored ) {
                update_post_meta( $post_id, $meta_key, wp_slash( $before ) ); // Leave the page as it was.
                throw new Exception( sprintf( 'The value for %s was not accepted.', esc_html( $meta_key ) ) );
            }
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
        // consume it directly (page-detail API, imported-schema parity).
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

            update_post_meta( $post_id, '_digispot_schema_markup', wp_slash( $json ) );
        }

        return array(
            'status'  => 'applied',
            'message' => sprintf( '%s page schema on post %d.', $dry_run ? 'Would set' : 'Set', $post_id ),
            'post_id' => $post_id,
            'before'  => $before,
            'after'   => $json,
        );
    }

    /**
     * Main image priority: store (or clear) the page's LCP image. Output is
     * Digispot_Lcp_Image's; the meta write purges the page cache.
     */
    private function op_set_lcp_image( Digispot_Fix $fix, bool $dry_run ): array {
        $post_id = $this->require_post_id( $fix );
        if ( ! class_exists( 'Digispot_Lcp_Image' ) ) {
            require_once dirname( __DIR__ ) . '/performance/class-lcp-image.php';
        }
        $before = get_post_meta( $post_id, Digispot_Lcp_Image::META, true );
        if ( $fix->param( 'clear' ) ) {
            if ( ! $dry_run ) {
                delete_post_meta( $post_id, Digispot_Lcp_Image::META );
            }
            return array(
                'status'  => 'applied',
                'message' => $dry_run ? 'Would clear the main image.' : 'Main image cleared.',
                'post_id' => $post_id,
                'before'  => $before,
                'after'   => '',
            );
        }
        $value = Digispot_Lcp_Image::build_value( $post_id, (string) $fix->param( 'url' ), (int) $fix->param( 'attachment_id' ), (string) $fix->param( 'type' ), (string) $fix->param( 'source' ) );
        if ( '' === $value['url'] && ! $value['attachment_id'] ) {
            throw new Exception( 'Choose an image: give its address or media library id.' );
        }
        if ( ! $dry_run ) {
            update_post_meta( $post_id, Digispot_Lcp_Image::META, $value );
        }
        return array(
            'status'  => 'applied',
            'message' => $dry_run ? 'Would set the main image.' : 'Main image set.',
            'post_id' => $post_id,
            'before'  => $before,
            'after'   => $value,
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
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $alt ) );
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
        // Optional 1.0.1 fields: start/end dates and group.
        $extras = array();
        foreach ( array( 'starts_at', 'ends_at', 'group' ) as $key ) {
            if ( null !== $fix->param( $key ) && '' !== (string) $fix->param( $key ) ) {
                $extras[ $key ] = (string) $fix->param( $key );
            }
        }
        if ( isset( $extras['starts_at'] ) || isset( $extras['ends_at'] ) ) {
            $window = Digispot_Redirects_Manager::validate_window( $extras['starts_at'] ?? '', $extras['ends_at'] ?? '', true );
            if ( is_wp_error( $window ) ) {
                throw new Exception( esc_html( $window->get_error_message() ) );
            }
        }

        $manager = new Digispot_Redirects_Manager();
        // Existing redirects into the source get re-pointed at the new target
        // (A -> B plus new B -> C makes A -> C). Shown in the preview and kept
        // in the same change batch, so one undo reverts all of it.
        $repoint = $manager->chain_redirects_to_repoint( $source, $target );
        $also    = '';
        if ( $repoint ) {
            $also = ' ' . sprintf(
                '%s %d existing redirect(s) to %s so they skip the extra hop: %s.',
                $dry_run ? 'Would also re-point' : 'Also re-pointed',
                count( $repoint ),
                $target,
                implode( ', ', array_map( static function ( $r ) { return $r['source'] . ' -> ' . $r['target']; }, $repoint ) )
            );
        }

        if ( $dry_run ) {
            if ( $manager->id_for_source( $source ) ) {
                throw new Exception( esc_html( sprintf( 'A redirect from %s already exists. Delete it first (delete-redirect), then create the new one.', $source ) ) );
            }
            return array(
                'status'    => 'applied',
                'message'   => sprintf( 'Would create %d redirect %s -> %s.', $type, $source, $target ) . $also,
                'after'     => compact( 'source', 'target', 'type' ),
                'repointed' => $repoint,
            );
        }

        $created = $manager->create_redirect( $source, $target, $type );
        if ( is_wp_error( $created ) ) {
            throw new Exception( esc_html( $created->get_error_message() ) );
        }

        if ( ! empty( $created['id'] ) ) {
            if ( $extras ) {
                $manager->set_extras( (int) $created['id'], $extras, true );
            }
            Digispot_Fix_Log_Recorder::record( 'redirect', (int) $created['id'], '@redirect', 'add', null, compact( 'source', 'target', 'type' ) );
        }

        return array(
            'status'  => 'applied',
            'message'   => sprintf( 'Created %d redirect %s -> %s.', $type, $source, $target ) . $also,
            'after'     => compact( 'source', 'target', 'type' ),
            'repointed' => $repoint,
        );
    }

    /**
     * Delete one redirect. The whole row goes into change history, so undo
     * puts it back exactly (same id, hits and settings).
     */
    private function op_delete_redirect( Digispot_Fix $fix, bool $dry_run ): array {
        global $wpdb;
        $id  = (int) $fix->param( 'redirect_id' );
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'digispot_redirects', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        if ( ! $row ) {
            throw new Exception( esc_html( sprintf( 'Redirect %d not found.', $id ) ) );
        }
        $shown = array( 'source' => (string) $row['old_url'], 'target' => (string) $row['new_url'], 'type' => (int) $row['redirect_type'] );
        if ( $dry_run ) {
            return array(
                'status'  => 'applied',
                'message' => sprintf( 'Would delete redirect %d: %s -> %s.', $id, $shown['source'], $shown['target'] ),
                'before'  => $shown,
            );
        }
        if ( ! class_exists( 'Digispot_Redirects_Manager' ) ) {
            require_once dirname( __DIR__ ) . '/redirects-management.php';
        }
        if ( ! ( new Digispot_Redirects_Manager() )->delete_redirect( $id ) ) {
            throw new Exception( esc_html( sprintf( 'Redirect %d could not be deleted.', $id ) ) );
        }
        Digispot_Fix_Log_Recorder::record( 'redirect', $id, '@redirect', 'delete', $row, null );
        return array(
            'status'  => 'applied',
            'message' => sprintf( 'Deleted redirect %d: %s -> %s.', $id, $shown['source'], $shown['target'] ),
            'before'  => $shown,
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

        $registry = Digispot_Builder_Registry::instance();
        $adapter  = $registry->for_post( $post_id );

        if ( ! $adapter->can_write() ) {
            return array(
                'status'  => 'unsupported',
                'message' => $adapter->readonly_reason(),
                'post_id' => $post_id,
                'before'  => null,
                'after'   => null,
            );
        }

        $snapshot = $dry_run ? null : Digispot_Fix_Log::content_snapshot( $post_id );
        $result   = $adapter->patch_text( $post_id, $diff, $dry_run );

        if ( 'applied' === $result['status'] && ! $dry_run ) {
            $registry->write_and_purge( $adapter, $post_id );
            Digispot_Fix_Log_Recorder::record_content( $post_id, $snapshot, Digispot_Fix_Log::content_snapshot( $post_id ) );
        }

        return $result;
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
            require_once dirname( __DIR__ ) . '/sitemap/class-sitemap-generator.php';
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
        $registry = Digispot_Builder_Registry::instance();
        $adapter  = $registry->for_post( $post_id );

        if ( ! $adapter->can_write() ) {
            return array(
                'status'  => 'unsupported',
                'message' => $adapter->readonly_reason(),
                'post_id' => $post_id,
                'before'  => null,
                'after'   => null,
                'target'  => 'none',
            );
        }

        $snapshot = $dry_run ? null : Digispot_Fix_Log::content_snapshot( $post_id );
        try {
            $result = $adapter->set_h1( $post_id, sanitize_text_field( $text ), $dry_run );
        } catch ( \Throwable $e ) {
            return array(
                'status'  => 'failed',
                'message' => $e->getMessage(),
                'post_id' => $post_id,
                'before'  => null,
                'after'   => null,
                'target'  => 'none',
            );
        }

        if ( 'applied' === $result['status'] && ! $dry_run ) {
            $registry->write_and_purge( $adapter, $post_id );
            Digispot_Fix_Log_Recorder::record_content( $post_id, $snapshot, Digispot_Fix_Log::content_snapshot( $post_id ) );
        }

        return $result;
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
