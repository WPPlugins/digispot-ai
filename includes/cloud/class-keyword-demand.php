<?php
/**
 * Keyword demand — pure logic shared by every Keyword Pulse surface.
 *
 * A PHP port of the Chrome extension's keywordPulseLogic.ts so a page gets the
 * same answer in the browser and in wp-admin: one keyword normaliser, one market
 * ladder, one candidate order, one result shape (measured terms, closest searched
 * forms, unmatched phrases) and the same short, deterministic insight lines.
 * No storage and no network here — Digispot_Page_Demand drives it.
 *
 * WordPress-only additions over the extension: the page's focus/secondary
 * keywords and its real Search Console queries lead the candidate list, and a
 * phrase can match the slug. The slug is reported, never suggested for change
 * (renaming a live URL costs redirects and rankings).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Keyword_Demand {

    const MAX_CANDIDATES = 20;
    const MIN_LEN        = 3;
    const MAX_LEN        = 100;

    /** The dataset's markets when the server's coverage list is unavailable. */
    const MARKETS = array( 'AU', 'CA', 'GB', 'IE', 'IN', 'NZ', 'SG', 'US' );

    const MARKET_LABELS = array(
        'AU' => 'Australia',
        'CA' => 'Canada',
        'GB' => 'United Kingdom',
        'IE' => 'Ireland',
        'IN' => 'India',
        'NZ' => 'New Zealand',
        'SG' => 'Singapore',
        'US' => 'United States',
    );

    // Small, deliberately conservative: only drops fragments that are never a query on their own.
    const STOPWORDS = array(
        'the', 'and', 'for', 'with', 'your', 'you', 'our', 'from', 'that', 'this', 'are', 'was', 'were', 'have', 'has',
        'not', 'but', 'all', 'can', 'will', 'more', 'about', 'into', 'than', 'then', 'they', 'them', 'their', 'what',
        'when', 'where', 'which', 'who', 'how', 'why', 'get', 'one', 'out', 'also', 'here', 'there', 'home', 'page',
        'welcome', 'official', 'site', 'website', 'menu', 'contact', 'read', 'learn', 'click', 'now', 'new', 'best',
    );

    // Words a body n-gram may not start or end on ('of the', 'teeth in'); unlike STOPWORDS,
    // 'best' and 'new' stay so 'best dentist' and 'new york' survive.
    const EDGE_WORDS = array(
        'a', 'an', 'the', 'and', 'or', 'but', 'of', 'to', 'in', 'on', 'at', 'by', 'for', 'with', 'from', 'into', 'as',
        'is', 'are', 'was', 'were', 'be', 'been', 'it', 'its', 'we', 'us', 'our', 'you', 'your', 'they', 'their', 'them',
        'this', 'that', 'these', 'those', 'if', 'so', 'do', 'can', 'will', 'has', 'have', 'not', 'than', 'then', 'also',
        'what', 'when', 'where', 'which', 'who', 'how', 'why', 'more', 'most', 'all', 'any', 'each', 'about', 'here', 'there',
        'vs', 'versus', 'before', 'after', 'it’s', 'its', 'because', 'while', 'though', 'although', 'unless', 'every',
    );

    /** Single words are only worth a lookup when a page has few multi-word phrases. */
    const UNIGRAM_BELOW = 12;

    const BOILERPLATE_SEGMENT = '/^(home|welcome|official (site|website)|contact( us)?|about( us)?|menu|blog|news)$/i';

    const CCTLD_TO_MARKET = array(
        'au' => 'AU', 'com.au' => 'AU', 'net.au' => 'AU', 'org.au' => 'AU',
        'ca' => 'CA',
        'uk' => 'GB', 'co.uk' => 'GB', 'org.uk' => 'GB', 'ac.uk' => 'GB', 'gov.uk' => 'GB',
        'ie' => 'IE',
        'in' => 'IN', 'co.in' => 'IN', 'org.in' => 'IN', 'net.in' => 'IN', 'ac.in' => 'IN', 'edu.in' => 'IN', 'gov.in' => 'IN',
        'nz' => 'NZ', 'co.nz' => 'NZ', 'org.nz' => 'NZ',
        'sg' => 'SG', 'com.sg' => 'SG', 'org.sg' => 'SG',
        'us' => 'US',
    );

    // Country-code TLDs known to be outside the dataset, so a .de site gets an honest
    // "not available" instead of a US guess. Generic TLDs are absent on purpose.
    const UNCOVERED_CCTLDS = array(
        'de', 'fr', 'it', 'es', 'nl', 'be', 'at', 'ch', 'se', 'no', 'dk', 'fi', 'pl', 'pt', 'cz', 'gr', 'hu', 'ro',
        'ru', 'ua', 'tr', 'br', 'mx', 'ar', 'cl', 'co', 'pe', 'jp', 'kr', 'cn', 'tw', 'hk', 'th', 'vn', 'id', 'my',
        'ph', 'pk', 'bd', 'lk', 'ae', 'sa', 'il', 'za', 'ng', 'ke', 'eg',
    );

    const COUNTRY_NAME_TO_MARKET = array(
        'australia' => 'AU', 'canada' => 'CA', 'united kingdom' => 'GB', 'uk' => 'GB', 'great britain' => 'GB',
        'england' => 'GB', 'scotland' => 'GB', 'wales' => 'GB', 'ireland' => 'IE', 'india' => 'IN',
        'new zealand' => 'NZ', 'singapore' => 'SG', 'united states' => 'US', 'united states of america' => 'US',
        'usa' => 'US', 'u.s.' => 'US', 'u.s.a.' => 'US', 'america' => 'US',
    );

    // +1 is shared by US and CA — deliberately not mapped.
    const PHONE_PREFIX_TO_MARKET = array(
        '+353' => 'IE', '+91' => 'IN', '+44' => 'GB', '+61' => 'AU', '+64' => 'NZ', '+65' => 'SG',
    );

    // Country names only: demonyms mislead ('indian restaurant london' is a UK search). Order matters.
    const TEXT_COUNTRIES = array(
        '/\bnorthern ireland\b/'                                                        => 'GB',
        '/\bnew south wales\b/'                                                         => 'AU',
        '/\b(united kingdom|uk|scotland|britain)\b|(?<!new )\bengland\b|\bwales\b/'    => 'GB',
        '/\b(united states|usa)\b/'                                                     => 'US',
        '/\bindia\b/'                                                                   => 'IN',
        '/\baustralia\b/'                                                               => 'AU',
        '/\bcanada\b/'                                                                  => 'CA',
        '/\bsingapore\b/'                                                               => 'SG',
        '/\bireland\b/'                                                                 => 'IE',
        '/\b(new zealand|nz)\b/'                                                        => 'NZ',
    );

    // Sources a page chose or Google proved, ranked ahead of phrases read off the copy.
    const SOURCE_TIER = array(
        'focus'     => 3,
        'secondary' => 3,
        'gsc'       => 3,
        'title'     => 2,
        'h1'        => 2,
        'slug'      => 2,
        'trigram'   => 1,
        'bigram'    => 1,
        'phrase'    => 1,
    );

    // ---- Keywords ---------------------------------------------------------

    /**
     * The extension's normaliser: lower-case, quotes dropped, punctuation other
     * than & and - turned into spaces, whitespace collapsed. May return a string
     * outside the length bounds; is_usable() decides whether to look it up.
     */
    public static function normalize( $raw ) {
        $kw = is_scalar( $raw ) ? (string) $raw : '';
        // Tags end words ("guide</a><span>admin" is two words), entities are their
        // characters ("&amp;" is "&"), and addresses are not phrases.
        $kw = wp_strip_all_tags( preg_replace( '/<[^>]*>/', ' ', $kw ) );
        $kw = html_entity_decode( $kw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $kw = preg_replace( '#\b(?:https?://|www\.)\S+|\S+@\S+\.\S+|\b[\p{L}\d-]+(?:\.[\p{L}\d-]+)*\.(?:com|net|org|io|co|info|biz|dev|app|ai|uk|in|de|fr|au|ca|us|eu)\b#iu', ' ', $kw );
        $kw = function_exists( 'mb_strtolower' ) ? mb_strtolower( $kw, 'UTF-8' ) : strtolower( $kw );
        $kw = preg_replace( '/[“”"\'’`]/u', '', $kw );
        $kw = preg_replace( '/[^\p{L}\p{N}&\s-]/u', ' ', $kw );
        return trim( preg_replace( '/\s+/u', ' ', (string) $kw ) );
    }

    public static function length( $s ) {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
    }

    public static function is_usable( $kw ) {
        $len = self::length( $kw );
        if ( $len < self::MIN_LEN || $len > self::MAX_LEN ) {
            return false;
        }
        if ( preg_match( '/^[\d\s.,-]+$/', $kw ) ) {
            return false;
        }
        $all_stop = true;
        foreach ( explode( ' ', $kw ) as $t ) {
            if ( ! in_array( $t, self::STOPWORDS, true ) ) {
                $all_stop = false;
                break;
            }
        }
        if ( $all_stop ) {
            return false;
        }
        return ! preg_match( self::BOILERPLATE_SEGMENT, $kw );
    }

    public static function word_count( $kw ) {
        return '' === $kw ? 0 : count( explode( ' ', $kw ) );
    }

    // ---- Market ------------------------------------------------------------

    /** Covered market code (upper-case) or ''. */
    public static function covered( $code, array $covered = array() ) {
        $c = strtoupper( trim( (string) $code ) );
        return in_array( $c, $covered ? $covered : self::MARKETS, true ) ? $c : '';
    }

    public static function market_label( $code ) {
        return self::MARKET_LABELS[ $code ] ?? $code;
    }

    /** Region from a BCP-47 tag or WP locale ("en-IN", "en_GB", "en-Latn-US") → ISO code or ''. */
    public static function region_from_lang_tag( $tag ) {
        $t = str_replace( '_', '-', trim( (string) $tag ) );
        return preg_match( '/^[a-z]{2,3}(?:-[a-z]{4})?-([a-z]{2})(?:-|$)/i', $t, $m ) ? strtoupper( $m[1] ) : '';
    }

    /** ['market' => code] | ['uncovered' => code] | null for generic TLDs. */
    public static function market_from_hostname( $hostname ) {
        $parts = array_values( array_filter( explode( '.', strtolower( (string) $hostname ) ), 'strlen' ) );
        $n     = count( $parts );
        if ( $n < 2 ) {
            return null;
        }
        $last2 = $parts[ $n - 2 ] . '.' . $parts[ $n - 1 ];
        $last1 = $parts[ $n - 1 ];
        if ( isset( self::CCTLD_TO_MARKET[ $last2 ] ) ) {
            return array( 'market' => self::CCTLD_TO_MARKET[ $last2 ] );
        }
        if ( isset( self::CCTLD_TO_MARKET[ $last1 ] ) ) {
            return array( 'market' => self::CCTLD_TO_MARKET[ $last1 ] );
        }
        if ( in_array( $last1, self::UNCOVERED_CCTLDS, true ) ) {
            return array( 'uncovered' => strtoupper( $last1 ) );
        }
        return null;
    }

    /** A country value from schema/Local SEO ("IN", "India", "United Kingdom") → market or ''. */
    public static function market_from_country_value( $value ) {
        $v = strtolower( trim( (string) $value ) );
        if ( '' === $v ) {
            return '';
        }
        if ( 2 === strlen( $v ) ) {
            $code = 'uk' === $v ? 'GB' : strtoupper( $v );
            return in_array( $code, self::MARKETS, true ) ? $code : '';
        }
        return self::COUNTRY_NAME_TO_MARKET[ $v ] ?? '';
    }

    public static function market_from_phone( $phone ) {
        $compact = preg_replace( '/[\s().-]/', '', (string) $phone );
        foreach ( self::PHONE_PREFIX_TO_MARKET as $prefix => $market ) {
            if ( 0 === strpos( $compact, $prefix ) ) {
                return $market;
            }
        }
        return '';
    }

    /** A country named in free text (site title, tagline) → market or ''. */
    public static function market_from_text( $text ) {
        $q = strtolower( (string) $text );
        foreach ( self::TEXT_COUNTRIES as $re => $market ) {
            if ( preg_match( $re, $q ) ) {
                return $market;
            }
        }
        return '';
    }

    /**
     * The site's market, strongest signal first — the extension's ladder with the
     * site's own settings standing in for page markup:
     * saved choice → Local SEO country → locale region → home-URL ccTLD → Local SEO
     * phone prefix → (uncovered country ⇒ unsupported) → country named in the site
     * title/tagline (a guess) → US (a guess).
     *
     * @param array    $signals override, schema_country, locale, home_url, phone, site_text.
     * @param string[] $covered Markets the server reports; empty = the built-in eight.
     * @return array{market:string,source:string,guessed:bool,unsupported:string}
     */
    public static function resolve_market( array $signals, array $covered = array() ) {
        $pick = function ( $market, $source, $guessed = false ) {
            return array( 'market' => $market, 'source' => $source, 'guessed' => $guessed, 'unsupported' => '' );
        };

        $override = self::covered( $signals['override'] ?? '', $covered );
        if ( '' !== $override ) {
            return $pick( $override, 'override' );
        }

        $schema = self::covered( self::market_from_country_value( $signals['schema_country'] ?? '' ), $covered );
        if ( '' !== $schema ) {
            return $pick( $schema, 'schema' );
        }

        // en_US is WordPress's install default, not a choice — it only decides when nothing else does.
        $locale = (string) ( $signals['locale'] ?? '' );
        $region = 'en_US' === $locale ? '' : self::region_from_lang_tag( $locale );
        if ( '' !== self::covered( $region, $covered ) ) {
            return $pick( $region, 'lang' );
        }

        $host = (string) wp_parse_url( (string) ( $signals['home_url'] ?? '' ), PHP_URL_HOST );
        $tld  = self::market_from_hostname( preg_replace( '/^www\./', '', $host ) );
        if ( $tld && isset( $tld['market'] ) && '' !== self::covered( $tld['market'], $covered ) ) {
            return $pick( $tld['market'], 'tld' );
        }

        $phone = self::covered( self::market_from_phone( $signals['phone'] ?? '' ), $covered );
        if ( '' !== $phone ) {
            return $pick( $phone, 'phone' );
        }

        $unsupported = '';
        if ( $tld && isset( $tld['uncovered'] ) ) {
            $unsupported = $tld['uncovered'];
        } elseif ( '' !== $region ) {
            $unsupported = $region;
        }

        $named = self::covered( self::market_from_text( $signals['site_text'] ?? '' ), $covered );
        if ( '' !== $named && '' === $unsupported ) {
            return $pick( $named, 'title', true );
        }

        $out                = $pick( 'US', 'default', true );
        $out['unsupported'] = $unsupported;
        return $out;
    }

    // ---- Candidates --------------------------------------------------------

    /**
     * Word n-grams of body text: [['word' => 'teeth whitening', 'count' => 4], …]
     * sorted by count. Phrases may not start or end on a stop word, and a phrase
     * must appear at least twice to count as something the page is about.
     */
    public static function ngrams( $text, $n, $limit = 10 ) {
        // A phrase never runs across a block, sentence or clause: "take home. Ask about"
        // holds no "home ask", "the same answer, because" no "answer because".
        $text   = preg_replace( '#<(?:br|/?(?:p|div|h[1-6]|li|ul|ol|tr|td|th|table|section|article|blockquote|figcaption|dt|dd))\b[^>]*>#i', "\n", (string) $text );
        $counts = array();
        foreach ( preg_split( '/[.!?;:,…]+(?=\s|$)|[()\[\]|]|\R/u', (string) $text ) as $part ) {
            $norm   = self::normalize( $part );
            $tokens = '' === $norm ? array() : explode( ' ', $norm );
            $total  = count( $tokens );
            for ( $i = 0; $i + $n <= $total; $i++ ) {
                $gram = array_slice( $tokens, $i, $n );
                if ( in_array( $gram[0], self::EDGE_WORDS, true ) || in_array( $gram[ $n - 1 ], self::EDGE_WORDS, true ) ) {
                    continue;
                }
                if ( 1 === $n && self::length( $gram[0] ) <= 3 ) {
                    continue;
                }
                $has_digit_only = false;
                foreach ( $gram as $t ) {
                    if ( preg_match( '/^[\d.,-]+$/', $t ) ) {
                        $has_digit_only = true;
                        break;
                    }
                }
                if ( $has_digit_only ) {
                    continue;
                }
                $key            = implode( ' ', $gram );
                $counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
            }
        }
        $out = array();
        foreach ( $counts as $word => $count ) {
            if ( $count >= 2 ) {
                $out[] = array( 'word' => $word, 'count' => $count );
            }
        }
        usort(
            $out,
            function ( $a, $b ) {
                return $b['count'] <=> $a['count'] ?: strcmp( $a['word'], $b['word'] );
            }
        );
        return array_slice( $out, 0, $limit );
    }

    /**
     * Up to 20 query-shaped candidates in priority order. The extension's order
     * (title segments, H1, trigrams, bigrams, unigrams) behind the phrases this
     * page chose or already earns impressions for (focus, secondary, GSC).
     *
     * @param array $in focus, secondary[], gsc[] (query strings, best first), title, h1, slug, body.
     * @return array<int, array{keyword:string, source:string, count?:int}>
     */
    public static function select_candidates( array $in ) {
        $seen = array();
        $out  = array();
        $push = function ( $raw, $source, $count = null ) use ( &$seen, &$out ) {
            if ( count( $out ) >= self::MAX_CANDIDATES ) {
                return;
            }
            $kw = self::normalize( $raw );
            if ( ! self::is_usable( $kw ) || isset( $seen[ $kw ] ) ) {
                return;
            }
            $seen[ $kw ] = true;
            $row         = array( 'keyword' => $kw, 'source' => $source );
            if ( null !== $count ) {
                $row['count'] = (int) $count;
            }
            $out[] = $row;
        };

        $push( $in['focus'] ?? '', 'focus' );
        foreach ( array_slice( (array) ( $in['secondary'] ?? array() ), 0, 3 ) as $kw ) {
            $push( $kw, 'secondary' );
        }
        foreach ( array_slice( (array) ( $in['gsc'] ?? array() ), 0, 5 ) as $q ) {
            $push( $q, 'gsc' );
        }
        $segments = preg_split( '/\s*[|–—•·:]\s*/u', (string) ( $in['title'] ?? '' ) );
        foreach ( array_slice( (array) $segments, 0, 3 ) as $seg ) {
            $push( $seg, 'title' );
        }
        $push( $in['h1'] ?? '', 'h1' );
        $slug = str_replace( array( '-', '_' ), ' ', urldecode( (string) ( $in['slug'] ?? '' ) ) );
        if ( self::word_count( self::normalize( $slug ) ) >= 2 ) {
            $push( $slug, 'slug' );
        }
        $body = (string) ( $in['body'] ?? '' );
        if ( '' !== $body ) {
            // Most specific first: a page is about its three-word phrases before its single words.
            foreach ( self::ngrams( $body, 3, 6 ) as $g ) {
                $push( $g['word'], 'trigram', $g['count'] );
            }
            foreach ( self::ngrams( $body, 2, 8 ) as $g ) {
                $push( $g['word'], 'bigram', $g['count'] );
            }
            // Single words cost a lookup each and rarely make a target; only fill a thin list with them.
            if ( count( $out ) < self::UNIGRAM_BELOW ) {
                foreach ( self::ngrams( $body, 1, 3 ) as $g ) {
                    $push( $g['word'], 'phrase', $g['count'] );
                }
            }
        }
        return $out;
    }

    // ---- Result ------------------------------------------------------------

    /** Whole-phrase match on normalised text (so "whitening" does not match "whitenings"). */
    public static function contains_phrase( $haystack_norm, $phrase_norm ) {
        if ( '' === $phrase_norm || '' === $haystack_norm ) {
            return false;
        }
        return false !== strpos( ' ' . $haystack_norm . ' ', ' ' . $phrase_norm . ' ' );
    }

    /** Where a phrase appears: title, h1, slug, body. $text holds pre-normalised strings. */
    public static function presence( $kw, array $text ) {
        return array(
            'title' => self::contains_phrase( $text['title'] ?? '', $kw ),
            'h1'    => self::contains_phrase( $text['h1'] ?? '', $kw ),
            'slug'  => self::contains_phrase( $text['slug'] ?? '', $kw ),
            'body'  => self::contains_phrase( $text['body'] ?? '', $kw ),
        );
    }

    /** Normalise the page text once so presence() is a string search. */
    public static function page_text( array $in ) {
        return array(
            'title' => self::normalize( $in['title'] ?? '' ),
            'h1'    => self::normalize( $in['h1'] ?? '' ),
            'slug'  => self::normalize( str_replace( array( '-', '_' ), ' ', urldecode( (string) ( $in['slug'] ?? '' ) ) ) ),
            'body'  => self::normalize( $in['body'] ?? '' ),
        );
    }

    public static function measured( array $t ) {
        return 'OK' === ( $t['volume_status'] ?? '' ) && (int) ( $t['volume'] ?? 0 ) > 0;
    }

    /**
     * Terms / stand-ins / unmatched from a batch answer.
     *
     * @param array $items      Batch items: keyword, found, metrics, closest.
     * @param array $candidates select_candidates() output.
     * @param array $text       page_text() output.
     * @param array $gsc        Normalised query → ['impressions','clicks','position'] for this page.
     * @param array $brands     The site's own names (site title, business name). A term containing
     *                          one is still listed but flagged `brand` and never leads: a page's
     *                          headline keyword is what strangers search, not its name.
     */
    public static function build_result( array $items, array $candidates, array $text, array $gsc = array(), array $brands = array() ) {
        $brands = array_values( array_filter( array_map( array( __CLASS__, 'normalize' ), $brands ), function ( $b ) {
            return self::length( $b ) >= self::MIN_LEN;
        } ) );
        $by_kw = array();
        foreach ( $candidates as $c ) {
            $by_kw[ $c['keyword'] ] = $c;
        }
        $terms     = array();
        $stand_ins = array();
        $unmatched = array();

        $to_term = function ( $page_phrase, array $m, $stand_in ) use ( $by_kw, $text, $gsc, $brands ) {
            $searched = self::normalize( $m['keyword'] ?? $page_phrase );
            $c        = $by_kw[ $page_phrase ] ?? array( 'source' => 'phrase' );
            $on_s     = self::presence( $searched, $text );
            $on_p     = self::presence( $page_phrase, $text );
            $on       = array();
            foreach ( $on_s as $k => $v ) {
                $on[ $k ] = $v || $on_p[ $k ];
            }
            $cpc   = isset( $m['cpc'] ) && is_numeric( $m['cpc'] ) ? round( (float) $m['cpc'], 2 ) : null;
            $comp  = isset( $m['competition'] ) && is_numeric( $m['competition'] ) ? (float) $m['competition'] : null;
            $g     = $gsc[ $searched ] ?? ( $gsc[ $page_phrase ] ?? null );
            $term  = array(
                'keyword'       => $searched,
                'source'        => $c['source'],
                'volume'        => isset( $m['searchVolume'] ) && is_numeric( $m['searchVolume'] ) ? (int) $m['searchVolume'] : null,
                'volume_status' => (string) ( $m['volumeStatus'] ?? 'NO_DATA' ),
                'cpc'           => $cpc,
                'competition'   => $comp,
                'on_page'       => $on,
                'gsc'           => $g,
                'brand'         => self::is_brand( $searched, $brands ),
                // Most specific page phrase first (3 words > 2 > 1), then how often the page uses it.
                'specificity'   => min( 3, self::word_count( $page_phrase ) ) * 1000000 + (int) ( $c['count'] ?? 0 ),
                'tier'          => self::SOURCE_TIER[ $c['source'] ] ?? 1,
            );
            if ( $stand_in ) {
                $term['closest_to'] = $page_phrase;
            } elseif ( $searched !== $page_phrase ) {
                $term['page_form'] = $page_phrase;
            }
            return $term;
        };

        foreach ( $items as $item ) {
            $kw = self::normalize( $item['keyword'] ?? '' );
            if ( '' === $kw ) {
                continue;
            }
            if ( ! empty( $item['found'] ) && ! empty( $item['metrics'] ) ) {
                $terms[] = $to_term( $kw, (array) $item['metrics'], false );
            } elseif ( ! empty( $item['closest'] ) && 'OK' === ( $item['closest']['volumeStatus'] ?? '' ) && self::on_topic( self::normalize( $item['closest']['keyword'] ?? '' ), $text ) ) {
                $stand_ins[] = $to_term( $kw, (array) $item['closest'], true );
            } else {
                $unmatched[] = array( 'keyword' => $kw, 'source' => $by_kw[ $kw ]['source'] ?? 'phrase' );
            }
        }

        $order = function ( $a, $b ) {
            return $a['brand'] <=> $b['brand']
                ?: $b['tier'] <=> $a['tier']
                ?: $b['specificity'] <=> $a['specificity']
                ?: ( $b['volume'] ?? -1 ) <=> ( $a['volume'] ?? -1 );
        };
        usort( $terms, $order );
        usort( $stand_ins, $order );
        $terms     = self::unique( $terms, array() );
        $stand_ins = self::unique( $stand_ins, wp_list_pluck( $terms, 'keyword' ) );
        foreach ( array( &$terms, &$stand_ins ) as &$list ) {
            foreach ( $list as &$t ) {
                unset( $t['specificity'], $t['tier'] );
            }
            unset( $t );
        }
        unset( $list );

        return array(
            'terms'     => $terms,
            'stand_ins' => $stand_ins,
            'unmatched' => $unmatched,
        );
    }

    /**
     * A "closest searched form" is only worth showing when the page talks
     * about every word of it: "fitness ultimate" is no stand-in for "ultimate
     * guide" on an aerospace page.
     */
    public static function on_topic( $kw, array $text ) {
        $all = implode( ' ', $text );
        foreach ( self::content_tokens( $kw ) as $t ) {
            if ( ! self::contains_phrase( $all, $t ) ) {
                return false;
            }
        }
        return '' !== $kw;
    }

    /** True when the keyword contains one of the site's own names. */
    public static function is_brand( $kw, array $brands ) {
        foreach ( $brands as $b ) {
            if ( self::contains_phrase( $kw, $b ) ) {
                return true;
            }
        }
        return false;
    }

    private static function unique( array $list, array $taken ) {
        $seen = array_fill_keys( $taken, true );
        $out  = array();
        foreach ( $list as $t ) {
            if ( isset( $seen[ $t['keyword'] ] ) ) {
                continue;
            }
            $seen[ $t['keyword'] ] = true;
            $out[]                 = $t;
        }
        return $out;
    }

    /**
     * The page's headline term: the first measured non-brand term, else the first
     * measured non-brand stand-in, else the first measured brand term.
     */
    public static function top_term( array $result ) {
        $brand = null;
        foreach ( array( 'terms', 'stand_ins' ) as $k ) {
            foreach ( (array) ( $result[ $k ] ?? array() ) as $t ) {
                if ( ! self::measured( $t ) ) {
                    continue;
                }
                if ( empty( $t['brand'] ) ) {
                    return $t;
                }
                $brand = $brand ? $brand : $t;
            }
        }
        return $brand;
    }

    // ---- Formatting + insights ---------------------------------------------

    /** "33,000", "<100", "—" — full numbers; the UI already says they are estimates. */
    public static function format_volume( $volume, $status = 'OK' ) {
        if ( 'UNDER_100' === $status ) {
            return '<100';
        }
        if ( null === $volume || ! is_numeric( $volume ) ) {
            return '—';
        }
        return number_format( (float) round( $volume ) );
    }

    /** Cost per click in USD (the dataset's currency); '—' when unknown or zero. */
    public static function format_cpc( $cpc ) {
        return ( null !== $cpc && is_numeric( $cpc ) && $cpc > 0 ) ? '$' . number_format( (float) $cpc, 2 ) : '—';
    }

    /** Country-level monthly volume band. */
    public static function volume_band( $volume ) {
        return $volume >= 10000 ? 'high' : ( $volume >= 1000 ? 'mid' : 'low' );
    }

    private static function where( array $on ) {
        $w = array();
        if ( ! empty( $on['title'] ) ) {
            $w[] = 'title';
        }
        if ( ! empty( $on['h1'] ) ) {
            $w[] = 'H1';
        }
        if ( ! empty( $on['body'] ) ) {
            $w[] = 'body';
        }
        return $w;
    }

    /**
     * At most three consultant-grade lines, each naming the keyword so the user
     * can act without opening anything else. Kinds: top-term, title-gap,
     * vocabulary-gap, focus-gap, set-focus, no-demand.
     *
     * @param string $focus Normalised focus keyword ('' when none is set).
     */
    public static function derive_insights( array $result, $market_label, $focus = '' ) {
        $out       = array();
        $measured  = array_values( array_filter( (array) $result['terms'], array( __CLASS__, 'measured' ) ) );
        $close     = array_values( array_filter( (array) $result['stand_ins'], array( __CLASS__, 'measured' ) ) );
        $unmatched = (array) $result['unmatched'];

        if ( empty( $measured ) && ! empty( $close ) ) {
            $list = array();
            foreach ( array_slice( $close, 0, 3 ) as $t ) {
                $list[] = sprintf( '“%s” (%s/mo)', $t['keyword'], self::format_volume( $t['volume'] ) );
            }
            $out[] = array(
                'kind'    => 'vocabulary-gap',
                'keyword' => $close[0]['keyword'],
                'text'    => sprintf(
                    'None of this page\'s phrases are searched verbatim in %s. The closest searched forms are %s — lead with them in the title and H1 where they fit.',
                    $market_label,
                    implode( ', ', $list )
                ),
            );
            return $out;
        }
        if ( empty( $measured ) ) {
            $out[] = array(
                'kind' => 'no-demand',
                'text' => sprintf( 'No measured demand for this page\'s terms in %s. Long-tail or niche — verify in Search Console, or check a keyword under Search & AI → Keywords.', $market_label ),
            );
            return $out;
        }

        $top = $measured[0];
        foreach ( $measured as $t ) {
            if ( empty( $t['brand'] ) ) {
                $top = $t;
                break;
            }
        }
        $where = self::where( $top['on_page'] );
        $out[] = array(
            'kind'    => 'top-term',
            'keyword' => $top['keyword'],
            'text'    => sprintf(
                'Main searched phrase: “%s” (%s/mo, %s)%s.',
                $top['keyword'],
                self::format_volume( $top['volume'] ),
                $market_label,
                $where ? ' — in ' . implode( ', ', $where ) : ' — not found in title, H1 or body'
            ),
        );

        // Focus keyword: nobody searches it, or none is set yet.
        if ( '' !== $focus ) {
            $focus_measured = false;
            foreach ( $measured as $t ) {
                if ( $t['keyword'] === $focus || ( $t['page_form'] ?? '' ) === $focus ) {
                    $focus_measured = true;
                    break;
                }
            }
            if ( ! $focus_measured ) {
                $alt = null;
                foreach ( $close as $t ) {
                    if ( ( $t['closest_to'] ?? '' ) === $focus ) {
                        $alt = $t;
                        break;
                    }
                }
                $alt   = $alt ? $alt : $top;
                $out[] = array(
                    'kind'    => 'focus-gap',
                    'keyword' => $alt['keyword'],
                    'text'    => sprintf(
                        'Your focus keyword “%s” has no measured demand; “%s” (%s/mo) is %s.',
                        $focus,
                        $alt['keyword'],
                        self::format_volume( $alt['volume'] ),
                        isset( $alt['closest_to'] ) ? 'its closest searched form' : 'the main searched phrase here'
                    ),
                );
            }
        } else {
            $out[] = array(
                'kind'    => 'set-focus',
                'keyword' => $top['keyword'],
                'text'    => sprintf( 'No focus keyword set. “%s” (%s/mo) is the strongest searched phrase on this page.', $top['keyword'], self::format_volume( $top['volume'] ) ),
            );
        }

        if ( empty( $top['on_page']['title'] ) ) {
            $out[] = array(
                'kind'    => 'title-gap',
                'keyword' => $top['keyword'],
                'text'    => sprintf( 'Your main phrase “%s” is not in the title tag. Worth weighing when you next revise it.', $top['keyword'] ),
            );
        }

        // Vocabulary gap: a title/H1 phrase nobody searches — name its closest searched form.
        $title_standin = null;
        foreach ( $close as $t ) {
            if ( in_array( $t['source'], array( 'title', 'h1' ), true ) && ! empty( $t['closest_to'] ) ) {
                $title_standin = $t;
                break;
            }
        }
        if ( $title_standin ) {
            $out[] = array(
                'kind'    => 'vocabulary-gap',
                'keyword' => $title_standin['keyword'],
                'text'    => sprintf(
                    '“%s” has no measured demand; the closest searched form is “%s” (%s/mo)%s.',
                    $title_standin['closest_to'],
                    $title_standin['keyword'],
                    self::format_volume( $title_standin['volume'] ),
                    ! empty( $title_standin['on_page']['title'] ) ? ', already in your title' : ' — consider it in the title or H1'
                ),
            );
        } else {
            foreach ( $unmatched as $u ) {
                if ( ! in_array( $u['source'], array( 'title', 'h1' ), true ) ) {
                    continue;
                }
                $toks = self::content_tokens( $u['keyword'] );
                foreach ( $measured as $t ) {
                    if ( $t['keyword'] !== $u['keyword'] && array_intersect( self::content_tokens( $t['keyword'] ), $toks ) ) {
                        $out[] = array(
                            'kind'    => 'vocabulary-gap',
                            'keyword' => $t['keyword'],
                            'text'    => sprintf(
                                '“%s” has no measured demand; searchers use “%s” (%s/mo)%s.',
                                $u['keyword'],
                                $t['keyword'],
                                self::format_volume( $t['volume'] ),
                                ! empty( $t['on_page']['title'] ) ? ', already in your title' : ' — consider it in headings and copy'
                            ),
                        );
                        break 2;
                    }
                }
                break;
            }
        }
        return array_slice( $out, 0, 3 );
    }

    public static function content_tokens( $kw ) {
        return array_values(
            array_filter(
                explode( ' ', $kw ),
                function ( $t ) {
                    return self::length( $t ) > 2 && ! in_array( $t, self::STOPWORDS, true );
                }
            )
        );
    }

    /**
     * One line for AI prompts: the main searched phrase with its band and up to 4
     * other page terms. Null when nothing is measured — unmeasured terms are never
     * mentioned, so the model cannot invent a volume.
     */
    public static function demand_line( array $result, $market ) {
        $measured = array_values(
            array_filter(
                array_merge( (array) ( $result['terms'] ?? array() ), (array) ( $result['stand_ins'] ?? array() ) ),
                array( __CLASS__, 'measured' )
            )
        );
        if ( empty( $measured ) ) {
            return null;
        }
        $notes  = array(
            'high' => 'high volume: competitive, harder to rank',
            'mid'  => 'mid volume: a realistic target',
            'low'  => 'low volume: easier to rank, limited traffic',
        );
        $main   = array_shift( $measured );
        $others = array();
        foreach ( array_slice( $measured, 0, 4 ) as $t ) {
            $others[] = sprintf( '%s %s (%s)', $t['keyword'], self::format_volume( $t['volume'] ), self::volume_band( $t['volume'] ) );
        }
        return sprintf(
            'Search demand (%s, monthly estimates): main phrase "%s" %s/mo — %s.%s',
            self::market_label( $market ),
            $main['keyword'],
            self::format_volume( $main['volume'] ),
            $notes[ self::volume_band( $main['volume'] ) ],
            $others ? ' Other page terms: ' . implode( ', ', $others ) . '.' : ''
        );
    }
}
