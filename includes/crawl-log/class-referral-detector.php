<?php
/**
 * Referral Detector — the "human arrived from an AI answer" signal.
 *
 * The crawl logger records BOTS crawling the site. This detector records the
 * other half of the AI story: a HUMAN landing on the site after clicking a link
 * inside an AI answer engine (ChatGPT, Claude, Perplexity, Gemini, Copilot,
 * Google AI Mode). Together they close the funnel:
 *
 *     AI crawled you  →  AI cited you  →  a person clicked through.
 *
 * IMPORTANT — this is attribution of a click-through, NOT proof the LLM quoted
 * you (that would require querying the LLMs; we don't). The signal is the
 * referrer / UTM / Fetch-Metadata of the incoming page view.
 *
 * The detector is PURE and header-only: given $_SERVER, $_GET and whether the
 * request is a singular page, it returns a match or null. No DB, no DNS, no HTTP
 * — so it is safe to run on the request path (shutdown@99), preserving the
 * crawl-log module's zero-request-delay contract.
 *
 * Detection cascade (first match wins), confidence from strongest→weakest:
 *   0. prefetch requests are dropped (browsers speculatively fetch links)
 *   1. utm_source names an AI platform            → confidence 1.0
 *   2. HTTP_REFERER host is a known AI platform    → confidence 0.95
 *      (Google referrer counts ONLY with udm=50; Bing ONLY with form=MA*)
 *   3. no referrer but Sec-Fetch says cross-site   → confidence 0.5 (opt-in)
 *      top-level navigation (catches Claude, which strips the referrer)
 *
 * Browsers send only the origin (https://www.google.com/) for most cross-site
 * clicks, so udm=50 / form=MA* are rarely visible: AI Overviews, AI Mode and
 * Copilot-in-Bing clicks mostly count as organic search, which the UI says.
 * srsltid (Shopping click id) never counts as AI.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Referral_Detector {

    /**
     * Detect an AI-referral for the current request.
     *
     * @param array $server      $_SERVER (unslashed lazily inside).
     * @param array $get         $_GET.
     * @param bool  $is_singular Whether this is a singular content page.
     * @return array|null {platform, platform_label, platform_color,
     *                     detection_method, confidence, search_query, referer_host}
     */
    public function detect( array $server, array $get, $is_singular ) {
        // (0) Never attribute a browser prefetch — it's speculative, not a visit.
        if ( $this->is_prefetch( $server ) ) {
            return null;
        }

        // (1) Explicit UTM tagging — the strongest, unambiguous signal.
        $utm = $this->clean( isset( $get['utm_source'] ) ? $get['utm_source'] : '' );
        if ( '' !== $utm ) {
            $hit = $this->match_utm( strtolower( $utm ) );
            if ( null !== $hit ) {
                return $this->result( $hit, 'utm', 1.0, null, null );
            }
        }

        // (2) Referrer host — the primary real-world signal.
        $referer = $this->clean( isset( $server['HTTP_REFERER'] ) ? $server['HTTP_REFERER'] : '' );
        if ( '' !== $referer ) {
            $ref = $this->match_referer( $referer, $get );
            if ( null !== $ref ) {
                return $ref; // already a full result (carries query/host)
            }
        }

        // (3) Hidden-referrer fallback (opt-in): platforms like Claude strip the
        //     referrer, but Fetch-Metadata still reveals a cross-site top-level
        //     navigation. Low confidence, platform unknown.
        if ( $is_singular && get_option( 'digispot_referral_detect_hidden', false ) ) {
            if ( '' === $referer && $this->looks_cross_site_nav( $server ) ) {
                return $this->result(
                    array( 'id' => 'other_ai' ),
                    'sec_fetch',
                    0.5,
                    null,
                    null
                );
            }
        }

        return null;
    }

    // ---- Cascade steps ------------------------------------------------------

    /** Match utm_source against each platform's utm substrings. */
    private function match_utm( $utm_source ) {
        foreach ( digispot_referral_platforms() as $id => $p ) {
            foreach ( $p['utm'] as $needle ) {
                if ( '' !== $needle && false !== strpos( $utm_source, $needle ) ) {
                    return array( 'id' => $id );
                }
            }
        }
        return null;
    }

    /**
     * Match a referrer URL against the platform host map.
     *
     * Order matters: a specific platform HOST (e.g. gemini.google.com) is matched
     * FIRST, so a Gemini/Bard referrer is never swallowed by the generic Google
     * gate below (which shares the "google." label). Only after no explicit host
     * matches do the two search-engine gates apply:
     *   - Google: a bare google.<tld> search referrer is ORGANIC. It counts as AI
     *     only with udm=50 (AI Mode) — in the referrer query or the landing URL.
     *     srsltid (a Shopping click id) is intentionally NOT accepted, so a
     *     Shopping click stays organic (returns null).
     *   - Bing: a bare bing.com referrer is organic; counts as Copilot only when
     *     the form param starts with "MA".
     *
     * @return array|null full result or null.
     */
    private function match_referer( $referer, array $get ) {
        $host  = $this->host_of( $referer );
        if ( '' === $host ) {
            return null;
        }
        $query = $this->query_of( $referer );

        // (a) Explicit platform host — checked first so gemini.google.com /
        //     bard.google.com win over the generic Google gate.
        foreach ( digispot_referral_platforms() as $id => $p ) {
            foreach ( $p['hosts'] as $needle ) {
                if ( $this->host_is( $host, $needle ) ) {
                    $sq = ( 'perplexity' === $id ) ? $this->perplexity_query( $referer ) : null;
                    return $this->result( array( 'id' => $id ), 'referer', 0.95, $sq, $host );
                }
            }
        }

        // (b) Google search — AI Mode only (udm=50), else organic.
        if ( $this->host_is( $host, 'google.' ) ) {
            $udm = isset( $query['udm'] ) ? $query['udm'] : ( isset( $get['udm'] ) ? $this->clean( $get['udm'] ) : '' );
            if ( '50' === (string) $udm ) {
                return $this->result( array( 'id' => 'google_ai' ), 'referer', 0.9, null, $host );
            }
            return null; // organic Google (incl. srsltid Shopping clicks) — not ours.
        }

        // (c) Bing — Copilot only (form=MA*).
        if ( $this->host_is( $host, 'bing.com' ) ) {
            $form = isset( $query['form'] ) ? (string) $query['form'] : '';
            if ( 0 === strpos( $form, 'MA' ) ) {
                return $this->result( array( 'id' => 'copilot' ), 'referer', 0.9, null, $host );
            }
            return null; // organic Bing.
        }

        return null;
    }

    /**
     * Fetch-Metadata heuristic for referrer-stripping platforms: a top-level
     * navigation that originated on another site.
     *   Sec-Fetch-Site: cross-site  (came from elsewhere)
     *   Sec-Fetch-Mode: navigate    (a real page navigation)
     *   Sec-Fetch-Dest: document    (a document load, when the header is present)
     */
    private function looks_cross_site_nav( array $server ) {
        $site = strtolower( $this->clean( isset( $server['HTTP_SEC_FETCH_SITE'] ) ? $server['HTTP_SEC_FETCH_SITE'] : '' ) );
        $mode = strtolower( $this->clean( isset( $server['HTTP_SEC_FETCH_MODE'] ) ? $server['HTTP_SEC_FETCH_MODE'] : '' ) );
        $dest = strtolower( $this->clean( isset( $server['HTTP_SEC_FETCH_DEST'] ) ? $server['HTTP_SEC_FETCH_DEST'] : '' ) );

        if ( 'cross-site' !== $site || 'navigate' !== $mode ) {
            return false;
        }
        // If Dest is present it must be a document; absent is tolerated.
        return '' === $dest || 'document' === $dest;
    }

    /** Browser prefetch/prerender — speculative, must not count as a visit. */
    private function is_prefetch( array $server ) {
        $purpose = strtolower( $this->clean( isset( $server['HTTP_SEC_PURPOSE'] ) ? $server['HTTP_SEC_PURPOSE'] : '' ) );
        if ( false !== strpos( $purpose, 'prefetch' ) || false !== strpos( $purpose, 'prerender' ) ) {
            return true;
        }
        $fp = strtolower( $this->clean( isset( $server['HTTP_SEC_FETCH_PURPOSE'] ) ? $server['HTTP_SEC_FETCH_PURPOSE'] : '' ) );
        if ( false !== strpos( $fp, 'prefetch' ) ) {
            return true;
        }
        $moz = strtolower( $this->clean( isset( $server['HTTP_X_MOZ'] ) ? $server['HTTP_X_MOZ'] : '' ) );
        return 'prefetch' === $moz;
    }

    // ---- Perplexity query extraction ---------------------------------------

    /**
     * Perplexity's newer URLs are /search/<slug>-<shortid>. Turn the slug into a
     * readable query: drop the trailing id segment, hyphens → spaces.
     */
    private function perplexity_query( $referer ) {
        $path = (string) wp_parse_url( $referer, PHP_URL_PATH );
        if ( '' === $path || 0 !== strpos( $path, '/search/' ) ) {
            return null;
        }
        $slug = trim( substr( $path, strlen( '/search/' ) ), '/' );
        if ( '' === $slug ) {
            return null;
        }
        // Strip a trailing id-like segment only when it actually looks like an id
        // (mixed letters AND digits, 6+ chars) — never a plain trailing word like
        // "database", which would otherwise be lost from a real query.
        $parts = explode( '-', $slug );
        $last  = end( $parts );
        if ( count( $parts ) > 1 && strlen( $last ) >= 6
            && preg_match( '/[a-z]/i', $last ) && preg_match( '/[0-9]/', $last ) ) {
            array_pop( $parts );
        }
        $q = trim( implode( ' ', $parts ) );
        return '' !== $q ? substr( $q, 0, 255 ) : null;
    }

    // ---- Result shaping -----------------------------------------------------

    private function result( $hit, $method, $confidence, $search_query, $referer_host ) {
        $platforms = digispot_referral_platforms();
        $id        = $hit['id'];
        $p         = isset( $platforms[ $id ] ) ? $platforms[ $id ] : $platforms['other_ai'];
        return array(
            'platform'         => $id,
            'platform_label'   => $p['label'],
            'platform_color'   => $p['color'],
            'detection_method' => $method,
            'confidence'       => (float) $confidence,
            'search_query'     => $search_query,
            'referer_host'     => $referer_host,
        );
    }

    // ---- Small helpers ------------------------------------------------------

    /** wp_unslash + sanitize a scalar request value; always returns a string. */
    private function clean( $v ) {
        if ( ! is_scalar( $v ) ) {
            return '';
        }
        return sanitize_text_field( wp_unslash( (string) $v ) );
    }

    /** Lowercased referrer host with a leading www. stripped. */
    private function host_of( $url ) {
        $host = (string) wp_parse_url( $url, PHP_URL_HOST );
        $host = strtolower( $host );
        return preg_replace( '/^www\./', '', $host );
    }

    /** Parse the referrer's query string into an assoc array. */
    private function query_of( $url ) {
        $qs = (string) wp_parse_url( $url, PHP_URL_QUERY );
        if ( '' === $qs ) {
            return array();
        }
        $out = array();
        parse_str( $qs, $out );
        return is_array( $out ) ? $out : array();
    }

    /**
     * Host equality/suffix test, always dot-bounded so "notgoogle.com" never
     * matches "google.". `$needle` may be a full host ("claude.ai") or a dotted
     * fragment used as a label prefix match:
     *   - "claude.ai"  → host === "claude.ai" OR host ends with ".claude.ai"
     *   - "google."    → host === "google.<tld>" OR contains a ".google." label,
     *                    i.e. the "google" label bounded by dots on both sides
     *                    (matches google.com, www stripped, google.co.uk, etc.)
     */
    private function host_is( $host, $needle ) {
        $needle = strtolower( $needle );

        if ( '.' === substr( $needle, -1 ) ) {
            // Fragment like "google." — the label must appear dot-bounded:
            // start-of-host ("google.") or as an interior label (".google.").
            $label = $needle; // e.g. "google."
            return 0 === strpos( $host, $label ) || false !== strpos( $host, '.' . $label );
        }

        // Full host: exact or dot-bounded suffix ("sub.claude.ai").
        if ( $host === $needle ) {
            return true;
        }
        $suffix = '.' . $needle;
        $slen   = strlen( $suffix );
        return $slen <= strlen( $host ) && 0 === substr_compare( $host, $suffix, -$slen );
    }
}
