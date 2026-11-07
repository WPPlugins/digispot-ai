<?php
/**
 * Auto-suggested keywords: up to 50 free keyword ideas saved once while Your keywords is (nearly)
 * empty, so the Keywords screen never starts blank.
 *
 * Seeds come only from what the site already holds: Search Console's busiest searches, focus
 * keywords, Local SEO services and the biggest categories. Each seed is widened with one free
 * Keyword Pulse lookup (cached for a month, counted against the account's daily allowance, no
 * credits) and only ideas that share a word with their seed, carry search demand and are not a
 * brand or navigational search are kept. Without a Digispot account nothing is sent and nothing is
 * saved. It runs once (a marker option stops repeats); the owner can remove every idea they did
 * not act on in one click (`remove_all()`, an add-on keeps the ones it tracks or watches).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Keyword_Starter {

	const OPTION = 'digispot_keyword_starter';
	const SOURCE = 'starter';

	/** A list with this many keywords is the owner's own; the pick leaves it alone. */
	const SAVED_FEW = 5;
	/** A run that saved nothing because lookups failed is retried, but not before this transient expires. */
	const RETRY_TRANSIENT = 'digispot_keyword_starter_retry';
	const RETRY_AFTER     = 6 * HOUR_IN_SECONDS;
	/** Seconds of lookups one request may spend; what fits by then is kept. */
	const TIME_BUDGET = 20;
	/** At most this many ideas are saved. */
	const CAP = 50;
	/** Ideas kept per seed, so one topic cannot fill the list. */
	const PER_SEED = 12;
	/** Seeds looked up (one free lookup each). */
	const SEED_MAX = 10;
	const SEEDS_GSC        = 4;
	const SEEDS_FOCUS      = 2;
	const SEEDS_SERVICES   = 2;
	const SEEDS_CATEGORIES = 5;
	const WORDS_MIN        = 2;
	const WORDS_MAX        = 5;

	/**
	 * What the screen needs: whether the pick ran, how it went, how many ideas are in the list, and
	 * whether it should run now (`eligible`).
	 *
	 * @return array{ran:bool, at:?string, status:?string, saved:int, count:int, market:?string, eligible:bool}
	 */
	public static function state(): array {
		$marker = get_option( self::OPTION, array() );
		$marker = is_array( $marker ) ? $marker : array();
		$ran    = ! empty( $marker['at'] );
		$count  = count( Digispot_Tracked_Keywords::ids_by_source( self::SOURCE ) );
		return array(
			'ran'      => $ran,
			'at'       => $ran ? gmdate( 'c', (int) $marker['at'] ) : null,
			'status'   => isset( $marker['status'] ) ? (string) $marker['status'] : null,
			'saved'    => isset( $marker['saved'] ) ? (int) $marker['saved'] : 0,
			'count'    => $count,
			'market'   => isset( $marker['market'] ) ? (string) $marker['market'] : null,
			'eligible' => ! $ran && ! get_transient( self::RETRY_TRANSIENT ) && self::can_run(),
		);
	}

	/** The list is ready, still (nearly) empty, and a Digispot account is connected. */
	private static function can_run(): bool {
		if ( ! Digispot_Tracked_Keywords::ready() || Digispot_Tracked_Keywords::count() >= self::SAVED_FEW || ! class_exists( 'Digispot_Keyword_Pulse' ) ) {
			return false;
		}
		$client = new Digispot_Cloud_Client();
		return $client->is_connected();
	}

	/**
	 * Pick and save the ideas. Once only, unless `$force`.
	 *
	 * @return array{status:string, saved:int}
	 *   status ok | partial (the daily allowance ran out part way) | not-connected | unsupported-market
	 *   | no-seeds | empty (nothing fit) | skipped (already ran, or the list is the owner's own).
	 */
	public static function run( bool $force = false, ?Digispot_Cloud_Client $client = null ): array {
		$state = self::state();
		if ( ( $state['ran'] && ! $force ) || ! Digispot_Tracked_Keywords::ready() || Digispot_Tracked_Keywords::count() >= self::SAVED_FEW ) {
			return array( 'status' => 'skipped', 'saved' => 0 );
		}
		$client = $client ? $client : new Digispot_Cloud_Client();
		if ( ! $client->is_connected() ) {
			// Not marked: the pick runs once the account is connected.
			return array( 'status' => 'not-connected', 'saved' => 0 );
		}
		$pulse   = new Digispot_Keyword_Pulse( $client );
		$markets = wp_list_pluck( $pulse->markets(), 'market' );
		$market  = $pulse->effective_default_market();
		if ( $markets && ! in_array( $market, $markets, true ) ) {
			return self::finish( 'unsupported-market', 0, $market );
		}

		$seeds = self::seeds();
		if ( ! $seeds ) {
			return self::finish( 'no-seeds', 0, $market );
		}

		$brands  = class_exists( 'Digispot_Keywords_Overview' ) ? Digispot_Keywords_Overview::brand_terms() : array();
		$groups  = array();
		$partial = false;
		$started = microtime( true );
		foreach ( $seeds as $seed ) {
			if ( microtime( true ) - $started > self::TIME_BUDGET ) {
				$partial = true; // Keep the request short; what fits so far is saved.
				break;
			}
			try {
				$res = $pulse->lookup( $seed, $market );
			} catch ( \Throwable $e ) {
				$partial = true;
				break;
			}
			if ( empty( $res['ok'] ) ) {
				$code = isset( $res['error'] ) ? (string) $res['error'] : '';
				if ( 'NOT_FOUND' === $code ) {
					continue;
				}
				// Allowance used up, cooling down, or the service is down: keep what fits so far.
				$partial = true;
				break;
			}
			$groups[ $seed ] = self::ideas( $seed, is_array( $res['data'] ?? null ) ? $res['data'] : array(), $brands );
		}

		$picked = self::interleave( $groups );
		if ( ! $picked && $partial ) {
			// Lookups failed before anything fit (allowance used up, cloud down): not marked as done,
			// so the pick runs again later instead of never.
			set_transient( self::RETRY_TRANSIENT, 1, self::RETRY_AFTER );
			return array( 'status' => 'partial', 'saved' => 0 );
		}
		if ( ! $picked ) {
			return self::finish( 'empty', 0, $market );
		}
		$added = Digispot_Tracked_Keywords::add( $picked, self::SOURCE );
		$saved = is_wp_error( $added ) ? 0 : count( $added['added'] );
		return self::finish( $partial ? 'partial' : 'ok', $saved, $market );
	}

	/** Store the marker and answer. */
	private static function finish( string $status, int $saved, string $market ): array {
		update_option(
			self::OPTION,
			array(
				'at'     => time(),
				'status' => $status,
				'saved'  => $saved,
				'market' => $market,
			),
			false
		);
		return array( 'status' => $status, 'saved' => $saved );
	}

	/**
	 * Remove every Auto-suggested keyword the owner did not act on. An add-on keeps the ones it
	 * tracks, watches or researched (`digispot_keyword_starter_keep`).
	 *
	 * @return array{removed:int, kept:int}
	 */
	public static function remove_all(): array {
		$ids = Digispot_Tracked_Keywords::ids_by_source( self::SOURCE );
		if ( ! $ids ) {
			return array( 'removed' => 0, 'kept' => 0 );
		}
		try {
			/**
			 * Auto-suggested keyword ids an add-on wants kept on "Remove all auto-suggested"
			 * (tracked on Google, watched in AI, researched).
			 *
			 * @param int[] $keep Ids to keep.
			 * @param int[] $ids  Every Auto-suggested keyword id.
			 */
			$keep = apply_filters( 'digispot_keyword_starter_keep', array(), $ids );
		} catch ( \Throwable $e ) {
			$keep = array();
		}
		$keep    = array_flip( array_map( 'intval', is_array( $keep ) ? $keep : array() ) );
		$removed = 0;
		foreach ( $ids as $id ) {
			if ( isset( $keep[ $id ] ) ) {
				continue;
			}
			try {
				if ( Digispot_Tracked_Keywords::remove( $id ) ) {
					$removed++;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return array( 'removed' => $removed, 'kept' => count( $ids ) - $removed );
	}

	/**
	 * Seeds, in order: Search Console's busiest searches, focus keywords, Local SEO services, the
	 * biggest categories. Normalised, de-duplicated, brand searches left out.
	 *
	 * @return string[]
	 */
	public static function seeds(): array {
		global $wpdb;
		$brands = class_exists( 'Digispot_Keywords_Overview' ) ? Digispot_Keywords_Overview::brand_terms() : array();
		$out    = array();
		$push   = static function ( $raw, int $limit, int &$taken, int $min_words = 1 ) use ( &$out, $brands ) {
			if ( $taken >= $limit || count( $out ) >= self::SEED_MAX ) {
				return;
			}
			$kw    = Digispot_Keyword_Demand::normalize( $raw );
			$words = Digispot_Keyword_Demand::word_count( $kw );
			if ( ! Digispot_Keyword_Demand::is_usable( $kw ) || $words < $min_words || $words > 4 || isset( $out[ $kw ] ) ) {
				return;
			}
			if ( class_exists( 'Digispot_Keywords_Overview' ) && Digispot_Keywords_Overview::is_brand( $kw, $brands ) ) {
				return;
			}
			$out[ $kw ] = true;
			$taken++;
		};

		// Search Console: busiest searches of the last 28 days (the table is absent while the module is off).
		$n     = 0;
		$table = $wpdb->prefix . 'digispot_gsc_query_daily';
		if ( Digispot_Database_Helper::table_exists( $table ) ) {
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefixed plugin table.
					"SELECT query FROM {$table} WHERE metric_date >= %s GROUP BY query ORDER BY SUM(impressions) DESC LIMIT 40",
					gmdate( 'Y-m-d', time() - 28 * DAY_IN_SECONDS )
				)
			);
			foreach ( (array) $rows as $q ) {
				$push( $q, self::SEEDS_GSC, $n, 2 );
			}
		}

		// Focus keywords on the newest published pages.
		$n    = 0;
		$rows = $wpdb->get_col(
			"SELECT pm.meta_value FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_digispot_focus_keyword' AND pm.meta_value <> '' AND p.post_status = 'publish'
			 ORDER BY p.post_date DESC LIMIT 40"
		);
		foreach ( (array) $rows as $q ) {
			$push( $q, self::SEEDS_FOCUS, $n );
		}

		// Services the owner listed in Local SEO.
		$n     = 0;
		$local = $wpdb->prefix . 'digispot_local_seo_data';
		if ( Digispot_Database_Helper::table_exists( $local ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- prefixed plugin table, no input.
			foreach ( (array) $wpdb->get_col( "SELECT services FROM {$local} ORDER BY id ASC LIMIT 20" ) as $json ) {
				foreach ( (array) json_decode( (string) $json, true ) as $service ) {
					$push( is_array( $service ) ? ( $service['name'] ?? '' ) : $service, self::SEEDS_SERVICES, $n );
				}
			}
		}

		// The site's biggest categories (the default "Uncategorized" left out).
		$n     = 0;
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => 12,
				'hide_empty' => true,
				'exclude'    => array( (int) get_option( 'default_category' ) ),
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$push( wp_specialchars_decode( $term->name, ENT_QUOTES ), self::SEEDS_CATEGORIES, $n );
		}

		return array_keys( $out );
	}

	/**
	 * Ideas from one lookup: the seed itself when measured, then its family and topic neighbours.
	 * Kept: 2–5 words, some search demand, not navigational, not a brand search, sharing a word
	 * with the seed. Biggest demand first, at most PER_SEED.
	 *
	 * @return string[]
	 */
	public static function ideas( string $seed, array $data, array $brands ): array {
		$candidates = array();
		if ( isset( $data['match']['type'], $data['match']['metrics'] ) && 'exact' === $data['match']['type'] ) {
			$candidates[] = $data['match']['metrics'];
		}
		foreach ( (array) ( $data['similar'] ?? array() ) as $s ) {
			if ( is_array( $s ) && in_array( $s['relation'] ?? '', array( 'family', 'topic' ), true ) && is_array( $s['metrics'] ?? null ) ) {
				$candidates[] = $s['metrics'];
			}
		}
		$seed_words = self::content_words( $seed );
		$kept       = array();
		foreach ( $candidates as $m ) {
			$kw    = Digispot_Keyword_Demand::normalize( $m['keyword'] ?? '' );
			$words = Digispot_Keyword_Demand::word_count( $kw );
			if ( '' === $kw || isset( $kept[ $kw ] ) || $words < self::WORDS_MIN || $words > self::WORDS_MAX || ! Digispot_Keyword_Demand::is_usable( $kw ) ) {
				continue;
			}
			if ( 'NO_DATA' === ( $m['volumeStatus'] ?? 'NO_DATA' ) || 'navigational' === ( $m['intent'] ?? '' ) ) {
				continue;
			}
			if ( class_exists( 'Digispot_Keywords_Overview' ) && Digispot_Keywords_Overview::is_brand( $kw, $brands ) ) {
				continue;
			}
			if ( ! array_intersect( $seed_words, self::content_words( $kw ) ) ) {
				continue;
			}
			$kept[ $kw ] = (int) ( $m['searchVolume'] ?? 0 );
		}
		arsort( $kept );
		return array_slice( array_keys( $kept ), 0, self::PER_SEED );
	}

	/** One idea from each seed in turn, so every topic is represented, up to CAP. */
	public static function interleave( array $groups ): array {
		$out = array();
		for ( $i = 0; $i < self::PER_SEED && count( $out ) < self::CAP; $i++ ) {
			foreach ( $groups as $ideas ) {
				if ( isset( $ideas[ $i ] ) && ! isset( $out[ $ideas[ $i ] ] ) ) {
					$out[ $ideas[ $i ] ] = true;
					if ( count( $out ) >= self::CAP ) {
						break;
					}
				}
			}
		}
		return array_keys( $out );
	}

	/** Words of three or more letters that are not stop words (plural "s" dropped). */
	private static function content_words( string $kw ): array {
		$out = array();
		foreach ( explode( ' ', $kw ) as $w ) {
			if ( strlen( $w ) >= 3 && ! in_array( $w, Digispot_Keyword_Demand::STOPWORDS, true ) ) {
				$out[] = strlen( $w ) > 3 ? rtrim( $w, 's' ) : $w;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
