<?php
/**
 * IndexNow.
 *
 * Submits URLs to the IndexNow protocol so participating engines (Bing,
 * Yandex, Seznam, Naver, and others sharing the IndexNow network) learn about
 * new/updated/removed content immediately instead of waiting for a crawl.
 *
 * How it works:
 *  - A per-site API key is generated and stored once.
 *  - The key is verified by hosting `<key>.txt` at the site root containing the
 *    key (served via a rewrite-free template_redirect handler).
 *  - URLs are POSTed as JSON to https://api.indexnow.org/indexnow.
 *
 * This backs the whitelisted `submit_to_index` FixPlan operation and also
 * auto-submits on publish/update when enabled.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_IndexNow {

    const OPT_KEY      = 'digispot_indexnow_key';
    const OPT_ENABLED  = 'digispot_indexnow_enabled';
    const ENDPOINT     = 'https://api.indexnow.org/indexnow';
    const CRON_HOOK    = 'digispot_indexnow_submit';
    /** URLs accepted per day (site date), last 14 days, plus the last success time. Autoload off. */
    const OPT_LOG      = 'digispot_indexnow_log';

    public function init() {
        // Serve the key verification file at /<key>.txt.
        add_action( 'template_redirect', array( $this, 'maybe_serve_key_file' ), 0 );

        // Auto-submit on publish/update when enabled. The ping runs a moment
        // later in the background, never inside the editor's save.
        add_action( self::CRON_HOOK, array( $this, 'submit_post' ) );
        if ( get_option( self::OPT_ENABLED, false ) ) {
            add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
        }
    }

    /**
     * Get the site's IndexNow key, generating + persisting one on first use.
     */
    public function get_key() {
        $key = get_option( self::OPT_KEY, '' );
        if ( '' === $key ) {
            // IndexNow keys are 8–128 hex chars; 32 is plenty.
            $key = bin2hex( wp_generate_password( 16, false, false ) );
            // wp_generate_password without special chars isn't guaranteed hex;
            // derive a clean hex key deterministically from it.
            $key = substr( hash( 'sha256', $key . wp_salt() ), 0, 32 );
            update_option( self::OPT_KEY, $key, false );
        }
        return $key;
    }

    public function key_file_path() {
        return '/' . $this->get_key() . '.txt';
    }

    /**
     * Serve /<key>.txt with the key as its body, so engines can verify ownership.
     */
    public function maybe_serve_key_file() {
        $uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
        $path = wp_parse_url( $uri, PHP_URL_PATH );
        if ( ! is_string( $path ) ) {
            return;
        }
        // Match /<32-hex>.txt exactly against our key, under the site's own path
        // (keyLocation is home_url(), so a site in /blog/ serves /blog/<key>.txt).
        $base = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
        if ( $path === $base . $this->key_file_path() ) {
            status_header( 200 );
            header( 'Content-Type: text/plain; charset=utf-8' );
            echo esc_html( $this->get_key() );
            exit;
        }
    }

    /**
     * Submit one or more URLs to IndexNow.
     *
     * @param string[] $urls Absolute URLs on this site's host.
     * @param bool     $dry_run When true, validate + report without POSTing.
     * @return array{status: string, message: string, submitted: int, host: string, http_code: int|null}
     */
    public function submit( array $urls, bool $dry_run = false ) {
        $host = wp_parse_url( home_url(), PHP_URL_HOST );

        // Keep only well-formed URLs on our own host (IndexNow rejects mixed hosts).
        $clean = array();
        foreach ( $urls as $url ) {
            $url = esc_url_raw( trim( (string) $url ) );
            if ( '' === $url ) {
                continue;
            }
            if ( wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
                continue;
            }
            $clean[] = $url;
        }
        $clean = array_values( array_unique( $clean ) );

        if ( empty( $clean ) ) {
            return array(
                'status'    => 'failed',
                'message'   => 'No valid same-host URLs to submit.',
                'submitted' => 0,
                'host'      => $host,
                'http_code' => null,
            );
        }

        if ( $dry_run ) {
            return array(
                'status'    => 'applied',
                'message'   => sprintf( 'Would submit %d URL(s) to IndexNow.', count( $clean ) ),
                'submitted' => count( $clean ),
                'host'      => $host,
                'http_code' => null,
            );
        }

        $key  = $this->get_key();
        $body = wp_json_encode(
            array(
                'host'        => $host,
                'key'         => $key,
                'keyLocation' => home_url( $this->key_file_path() ),
                'urlList'     => $clean,
            )
        );

        $response = wp_remote_post(
            self::ENDPOINT,
            array(
                'timeout' => 15,
                'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
                'body'    => $body,
            )
        );

        if ( is_wp_error( $response ) ) {
            return array(
                'status'    => 'failed',
                'message'   => $response->get_error_message(),
                'submitted' => 0,
                'host'      => $host,
                'http_code' => null,
            );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        // IndexNow returns 200 or 202 on success.
        $ok = in_array( $code, array( 200, 202 ), true );
        if ( $ok ) {
            self::record_submission( count( $clean ) );
        }

        return array(
            'status'    => $ok ? 'applied' : 'failed',
            'message'   => $ok
                ? sprintf( 'Submitted %d URL(s) to IndexNow (HTTP %d).', count( $clean ), $code )
                : sprintf( 'IndexNow rejected the submission (HTTP %d).', $code ),
            'submitted' => $ok ? count( $clean ) : 0,
            'host'      => $host,
            'http_code' => $code,
        );
    }

    /** Adds accepted URLs to today's count; keeps 14 days. */
    private static function record_submission( int $urls ) {
        $log  = get_option( self::OPT_LOG, array() );
        $days = is_array( $log ) && isset( $log['days'] ) && is_array( $log['days'] ) ? $log['days'] : array();
        $today          = wp_date( 'Y-m-d' );
        $days[ $today ] = (int) ( $days[ $today ] ?? 0 ) + $urls;
        krsort( $days );
        update_option( self::OPT_LOG, array( 'days' => array_slice( $days, 0, 14, true ), 'last_at' => time() ), false );
    }

    /**
     * URLs accepted by IndexNow over the last 7 days (today included) and the last success time.
     *
     * @return array{sent_7d:int, last_at:int|null}
     */
    public static function submission_log(): array {
        $log  = get_option( self::OPT_LOG, array() );
        $days = is_array( $log ) && isset( $log['days'] ) && is_array( $log['days'] ) ? $log['days'] : array();
        $from = wp_date( 'Y-m-d', time() - 6 * DAY_IN_SECONDS );
        $sent = 0;
        foreach ( $days as $day => $n ) {
            if ( (string) $day >= $from ) {
                $sent += (int) $n;
            }
        }
        return array( 'sent_7d' => $sent, 'last_at' => ! empty( $log['last_at'] ) ? (int) $log['last_at'] : null );
    }

    /**
     * Auto-submit a post's URL when it becomes (or is updated while) published.
     */
    public function on_transition( $new_status, $old_status, $post ) {
        if ( 'publish' !== $new_status ) {
            return;
        }
        if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) && ! is_post_type_viewable( $post->post_type ) ) {
            return;
        }
        if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
            return;
        }
        // One background ping per post, however many saves happen meanwhile.
        $args = array( (int) $post->ID );
        if ( ! wp_next_scheduled( self::CRON_HOOK, $args ) ) {
            wp_schedule_single_event( time() + 30, self::CRON_HOOK, $args );
        }
    }

    /**
     * Cron: submit one post's URL if it is still published and indexable
     * (noindex, password-protected and sitemap-excluded pages are skipped).
     *
     * @param int $post_id Post ID.
     */
    public function submit_post( $post_id ) {
        if ( ! get_option( self::OPT_ENABLED, false ) ) {
            return;
        }
        $post = get_post( (int) $post_id );
        if ( ! $post || 'publish' !== $post->post_status ) {
            return;
        }
        if ( class_exists( 'Digispot_Sitemap_Generator' ) && ! ( new Digispot_Sitemap_Generator() )->is_indexable_post( $post ) ) {
            return;
        }
        $this->submit( array( get_permalink( $post ) ) );
    }
}
