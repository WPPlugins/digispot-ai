<?php
/**
 * Shared HTTP client for Google API calls (GSC, GA4, GBP).
 *
 * Centralizes rate-limit survival so BOTH the automatic cron sync and the
 * manual sync manager get the same behavior:
 *   - Detects HTTP 429 / 403-quota responses.
 *   - Honors the `Retry-After` header when Google provides it.
 *   - Otherwise backs off exponentially with jitter, capped.
 *   - Enforces a max-retry cap so a persistently throttled call fails cleanly
 *     instead of hanging/looping.
 *
 * Previously only the manual `sync_batch` path had (crude, flat 15-min) 429
 * handling and the cron path treated 429 as a fatal error. Pagination of large
 * result sets raises call volume, which makes real backoff necessary.
 *
 * Wiring status (incremental migration): the GSC 7-day sync uses `post_json` +
 * `throttle_gsc_page`; the GA4 `sync_today_metrics` uses `ga4_run_report`. The
 * remaining GSC/GA4 window syncs still use raw wp_remote_post and are being
 * migrated to this client method-by-method. `ga4_has_token_headroom` is
 * available for GA4 offset-pagination once those sites are routed through here.
 *
 * @package Digispot_AI/includes/google-services
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Google_API_Client
{
    /** Max attempts (initial try + retries) before giving up. */
    const MAX_ATTEMPTS = 5;

    /** Base backoff in seconds; doubles each attempt, capped by MAX_BACKOFF. */
    const BASE_BACKOFF = 2;
    const MAX_BACKOFF = 60;

    /**
     * Google's documented ceilings (verified against developers.google.com,
     * 2026). We stay well under these; they define the "safe limits" we target.
     *
     * Search Console (searchAnalytics.query):
     *   - Per-site 1,200 QPM · per-project 40,000 QPM / 30M QPD
     *   - Plus a load quota (short-term 10-min + long-term daily). On quota
     *     exceeded Google's guidance is "wait 15 minutes".
     * We paginate a single window with startRow, so per-sync call count is small
     * (rows / 25,000). GSC_MIN_INTERVAL_MS spaces those page requests so we never
     * approach the per-minute ceiling even on very large sites.
     *
     * GA4 Data API (runReport), Standard property — TOKEN based, not QPM:
     *   - 14,000 Core tokens / project·property·hour, 40,000/hour, 200,000/day
     *   - Max 10 concurrent requests/property (our sync is sequential → safe)
     *   - A runReport costs ~10 tokens (more when complex).
     * We send returnPropertyQuota:true and pause when the remaining hourly token
     * balance drops below GA4_TOKEN_SAFETY_FLOOR, instead of firing into a 429.
     */
    const GSC_SITE_QPM_LIMIT = 1200;    // per-site queries/minute (Google)
    const GSC_MIN_INTERVAL_MS = 250;    // ~240 req/min ceiling we self-impose (well under 1200)
    const GA4_TOKENS_PER_PROJECT_PROPERTY_HOUR = 14000; // Google Standard-property bucket
    const GA4_TOKEN_SAFETY_FLOOR = 500; // pause GA4 paging when remaining < this

    /**
     * POST JSON to a Google API endpoint with retry/backoff on rate limits.
     *
     * @param string $url          Full endpoint URL.
     * @param array  $payload      Body to JSON-encode.
     * @param string $access_token OAuth bearer token.
     * @param int    $timeout      Per-request timeout (seconds).
     * @return array|WP_Error      Decoded JSON body on success, WP_Error on failure.
     */
    public static function post_json($url, array $payload, $access_token, $timeout = 30)
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            $response = wp_remote_post($url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type'  => 'application/json',
                ),
                'body'    => wp_json_encode($payload),
                'timeout' => $timeout,
            ));

            // Transport-level failure (DNS, connect, timeout). Retry a couple of
            // times with backoff — these are often transient — then give up.
            if (is_wp_error($response)) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    return $response;
                }
                self::sleep(self::backoff_seconds($attempt));
                continue;
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            $body   = wp_remote_retrieve_body($response);

            if ($status === 200) {
                $data = json_decode($body, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    return new WP_Error('json_error', __( 'Failed to parse Google API response', 'digispot-ai' ));
                }
                return $data;
            }

            // Rate limited / quota exceeded. 429 always; 403 only when the body
            // signals a rate/quota reason (403 is also plain "forbidden").
            if ($status === 429 || ($status === 403 && self::is_quota_error($body))) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    return new WP_Error(
                        'rate_limited',
                        sprintf( /* translators: %s: attempt */ __( 'Google API rate limit exceeded after %s attempts.', 'digispot-ai' ), $attempt ),
                        array('status' => $status, 'body' => $body)
                    );
                }
                $wait = self::retry_after_seconds($response);
                if ($wait === null) {
                    $wait = self::backoff_seconds($attempt);
                }
                self::sleep($wait);
                continue;
            }

            // Any other non-200 is a genuine error — don't retry.
            return new WP_Error(
                'api_error',
                self::parse_error_message($body, 'Google API returned status ' . $status),
                array('status' => $status, 'body' => $body)
            );
        }
    }

    /**
     * GA4 runReport with rate-limit protection. Automatically requests the
     * PropertyQuota so callers can self-govern, routes through post_json (429 /
     * Retry-After / backoff / retry-cap), and returns the decoded body or a
     * WP_Error. This is the single entry point the GA4 sync should use instead
     * of raw wp_remote_post, so every GA4 call gets the same safe behavior.
     *
     * @param string $property_id  GA4 property id (numeric).
     * @param array  $request_body runReport body (dateRanges/dimensions/metrics/limit…).
     * @param string $access_token OAuth bearer token.
     * @param int    $timeout
     * @return array|WP_Error
     */
    public static function ga4_run_report($property_id, array $request_body, $access_token, $timeout = 30)
    {
        // Ask Google to report quota consumption so we can pace ourselves.
        $request_body['returnPropertyQuota'] = true;
        $property_id = self::normalize_ga4_property_id($property_id);
        if (!$property_id) {
            return new WP_Error('no_property', __( 'No GA4 property ID provided', 'digispot-ai' ));
        }
        $url = 'https://analyticsdata.googleapis.com/v1beta/properties/' . rawurlencode($property_id) . ':runReport';
        return self::post_json($url, $request_body, $access_token, $timeout);
    }

    /** Exponential backoff with jitter, capped. */
    private static function backoff_seconds($attempt)
    {
        $base = min(self::MAX_BACKOFF, self::BASE_BACKOFF * pow(2, $attempt - 1));
        // Full jitter: random in [base/2, base] to avoid thundering-herd.
        $half = (int) floor($base / 2);
        $jitter = $half > 0 ? wp_rand(0, $half) : 0;
        return (int) ($half + $jitter);
    }

    /** Read Retry-After (seconds, or an HTTP-date) if Google sent it. */
    private static function retry_after_seconds($response)
    {
        $header = wp_remote_retrieve_header($response, 'retry-after');
        if (empty($header)) {
            return null;
        }
        if (is_numeric($header)) {
            return min(self::MAX_BACKOFF * 4, max(1, (int) $header));
        }
        $ts = strtotime($header);
        if ($ts === false) {
            return null;
        }
        $delta = $ts - time();
        return $delta > 0 ? min(self::MAX_BACKOFF * 4, $delta) : 1;
    }

    /** Does a 403 body indicate a rate/quota limit (vs a plain permission denial)? */
    private static function is_quota_error($body)
    {
        $lower = strtolower((string) $body);
        return strpos($lower, 'ratelimitexceeded') !== false
            || strpos($lower, 'quotaexceeded') !== false
            || strpos($lower, 'userratelimitexceeded') !== false
            || strpos($lower, 'rate limit') !== false;
    }

    /**
     * True when HTTP status indicates a retryable rate/quota limit (not permission denied).
     */
    public static function is_rate_limited_response($status_code, $body = '')
    {
        if ((int) $status_code === 429) {
            return true;
        }
        if ((int) $status_code === 403) {
            return self::is_quota_error($body);
        }
        return false;
    }

    /** Extract a human-readable message from a Google JSON error body. */
    public static function parse_error_message($body, $fallback = 'Google API request failed')
    {
        if (empty($body)) {
            return $fallback;
        }
        $data = json_decode($body, true);
        if (is_array($data) && !empty($data['error']['message'])) {
            return $data['error']['message'];
        }
        return $fallback;
    }

    /**
     * GA4 APIs expect the numeric id only (e.g. "434635027"), not "properties/434635027".
     */
    public static function normalize_ga4_property_id($property)
    {
        if ($property === null || $property === '') {
            return null;
        }
        $property = trim((string) $property);
        if (strpos($property, 'properties/') === 0) {
            return substr($property, strlen('properties/'));
        }
        return $property;
    }

    /** Sleep wrapper (kept isolated so it can be no-op'd in tests). */
    private static function sleep($seconds)
    {
        if ($seconds > 0) {
            sleep((int) $seconds);
        }
    }

    /**
     * Proactive inter-request spacing for paginated GSC pulls. Call between
     * successive startRow page requests to hold well under the per-site QPM
     * ceiling — this prevents 429s rather than only recovering from them.
     */
    public static function throttle_gsc_page()
    {
        // usleep takes microseconds. GSC_MIN_INTERVAL_MS is milliseconds.
        usleep(self::GSC_MIN_INTERVAL_MS * 1000);
    }

    /**
     * Given a GA4 runReport response (called with returnPropertyQuota:true),
     * decide whether it is safe to request another page. Returns true when the
     * remaining hourly project·property token balance is comfortably above the
     * safety floor, false when we should stop paging to avoid exhausting quota.
     *
     * If the quota object is absent (older responses / not requested), we
     * conservatively allow one more page — the reactive 429 backoff still guards.
     *
     * @param array $ga4_response Decoded runReport body.
     * @return bool
     */
    public static function ga4_has_token_headroom($ga4_response)
    {
        if (!is_array($ga4_response) || empty($ga4_response['propertyQuota'])) {
            return true;
        }
        $quota = $ga4_response['propertyQuota'];
        // The tightest Standard-property bucket for parallel projects.
        $bucket = isset($quota['tokensPerProjectPerHour'])
            ? $quota['tokensPerProjectPerHour']
            : (isset($quota['tokensPerHour']) ? $quota['tokensPerHour'] : null);
        if (!is_array($bucket) || !isset($bucket['remaining'])) {
            return true;
        }
        return (int) $bucket['remaining'] > self::GA4_TOKEN_SAFETY_FLOOR;
    }
}
