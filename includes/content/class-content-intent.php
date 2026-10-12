<?php
/**
 * Page intent, rule-based and explainable.
 *
 * Four intents (informational, commercial, transactional, navigational), the
 * same vocabulary and URL rules the Digispot Spider uses, so the plugin and
 * the Spider agree on what a page is for. Every point a page earns is kept as
 * a signal, so the UI can say why. Free and local: no AI, no remote call.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Content_Intent {

	const INFORMATIONAL = 'informational';
	const COMMERCIAL    = 'commercial';
	const TRANSACTIONAL = 'transactional';
	const NAVIGATIONAL  = 'navigational';
	const UNKNOWN       = 'unknown';

	/** Tie order: a page that could be either is treated as the money page. */
	const ORDER = array( self::TRANSACTIONAL, self::COMMERCIAL, self::INFORMATIONAL, self::NAVIGATIONAL );

	/** Page role (Digispot_Page_Role) → intent, +3. */
	const ROLE_INTENT = array(
		'front'    => self::NAVIGATIONAL,
		'product'  => self::TRANSACTIONAL,
		'location' => self::TRANSACTIONAL,
		'faq'      => self::INFORMATIONAL,
		'post'     => self::INFORMATIONAL,
	);

	/** URL path tokens → intent, +2 once per intent. */
	const URL_TOKENS = array(
		self::INFORMATIONAL => array( 'blog', 'article', 'articles', 'guide', 'guides', 'learn', 'resource', 'resources', 'faq', 'faqs', 'tips', 'news', 'insight', 'insights', 'symptom', 'symptoms' ),
		self::COMMERCIAL    => array( 'pricing', 'price', 'prices', 'cost', 'costs', 'compare', 'comparison', 'best', 'review', 'reviews', 'vs', 'alternative', 'alternatives' ),
		self::TRANSACTIONAL => array( 'service', 'services', 'specialties', 'specialty', 'treatment', 'treatments', 'procedure', 'procedures', 'product', 'products', 'book', 'booking', 'appointment', 'appointments', 'consult', 'consultation', 'shop', 'buy', 'order', 'quote' ),
		self::NAVIGATIONAL  => array( 'contact', 'about', 'login', 'careers', 'locations' ),
	);

	/** Multi-word URL slugs, +2 (matched on the dashed path). */
	const URL_PHRASES = array(
		self::INFORMATIONAL => array( 'what-is', 'how-to' ),
	);

	/** Title/H1/keyword words (English only), +2 per field once per intent. */
	const WORDS = array(
		self::INFORMATIONAL => array( 'what', 'how', 'why', 'when', 'guide', 'tips', 'ideas', 'tutorial', 'learn', 'explained', 'meaning', 'definition', 'symptoms', 'causes', 'checklist', 'steps', 'ways', 'faq', 'questions', 'history' ),
		self::COMMERCIAL    => array( 'best', 'top', 'review', 'reviews', 'compare', 'comparison', 'vs', 'versus', 'alternative', 'alternatives', 'cost', 'costs', 'price', 'prices', 'pricing', 'cheap', 'affordable', 'rated', 'worth' ),
		self::TRANSACTIONAL => array( 'buy', 'order', 'book', 'booking', 'appointment', 'schedule', 'hire', 'quote', 'shop', 'purchase', 'subscribe', 'discount', 'deal', 'deals', 'coupon', 'consultation', 'near me', 'sign up', 'get started', 'free trial' ),
		self::NAVIGATIONAL  => array( 'contact', 'about', 'login', 'log in', 'sign in', 'account', 'careers', 'locations', 'our team' ),
	);

	/**
	 * Classify one page.
	 *
	 * @param array $in {
	 *     @type string   $path         URL path.
	 *     @type string   $title        SEO title (or post title).
	 *     @type string   $h1           First H1 text.
	 *     @type string[] $headings     H2–H6 texts.
	 *     @type string   $role         Digispot_Page_Role value.
	 *     @type string   $post_type    Post type.
	 *     @type string[] $schema_types JSON-LD @type values on the page.
	 *     @type bool     $has_cta      tel: link, form or add-to-cart present.
	 * }
	 * @return array{primary:string, secondary:string, confidence:string, signals:array<int,array{i:string,k:string,v:string}>}
	 */
	public static function classify( array $in ): array {
		$scores  = array_fill_keys( self::ORDER, 0 );
		$signals = array();
		$add     = function ( $intent, $points, $kind, $value ) use ( &$scores, &$signals ) {
			$scores[ $intent ] += $points;
			$signals[]          = array( 'i' => $intent, 'k' => $kind, 'v' => (string) $value );
		};

		$role = (string) ( $in['role'] ?? '' );
		if ( isset( self::ROLE_INTENT[ $role ] ) ) {
			$add( self::ROLE_INTENT[ $role ], 3, 'role', $role );
		}

		$schema_seen = array();
		foreach ( (array) ( $in['schema_types'] ?? array() ) as $type ) {
			$intent = self::schema_intent( (string) $type );
			if ( '' !== $intent && ! isset( $schema_seen[ $intent ] ) ) {
				$schema_seen[ $intent ] = true;
				$add( $intent, 3, 'schema', $type );
			}
		}

		$path = strtolower( trim( (string) ( $in['path'] ?? '' ), '/' ) );
		if ( '' !== $path ) {
			$tokens = preg_split( '/[\/\-_.]+/', $path, -1, PREG_SPLIT_NO_EMPTY );
			foreach ( self::URL_TOKENS as $intent => $words ) {
				$hit = array_values( array_intersect( $tokens, $words ) );
				if ( ! $hit && isset( self::URL_PHRASES[ $intent ] ) ) {
					foreach ( self::URL_PHRASES[ $intent ] as $phrase ) {
						if ( false !== strpos( $path, $phrase ) ) {
							$hit = array( $phrase );
							break;
						}
					}
				}
				if ( $hit ) {
					$add( $intent, 2, 'url', $hit[0] );
				}
			}
		}

		if ( self::english() ) {
			foreach ( array( 'title', 'h1' ) as $field ) {
				$text = (string) ( $in[ $field ] ?? '' );
				foreach ( self::ORDER as $intent ) {
					$word = self::first_word( $text, $intent );
					if ( '' !== $word ) {
						$add( $intent, 2, $field, $word );
					}
				}
			}

			$questions = self::question_count( (array) ( $in['headings'] ?? array() ) );
			if ( $questions >= 3 ) {
				$add( self::INFORMATIONAL, 1, 'questions', $questions );
			}
		}

		if ( ! empty( $in['has_cta'] ) ) {
			$add( self::TRANSACTIONAL, 1, 'cta', '1' );
		}

		// Stable sort: highest score first, ties by ORDER.
		$ranked = self::ORDER;
		usort(
			$ranked,
			function ( $a, $b ) use ( $scores ) {
				return $scores[ $b ] <=> $scores[ $a ] ?: array_search( $a, self::ORDER, true ) <=> array_search( $b, self::ORDER, true );
			}
		);
		$top    = $scores[ $ranked[0] ];
		$runner = $scores[ $ranked[1] ];

		if ( 0 === $top ) {
			return array(
				'primary'    => self::UNKNOWN,
				'secondary'  => '',
				'confidence' => 'low',
				'signals'    => $signals,
			);
		}

		if ( $top >= 5 && $top - $runner >= 3 ) {
			$confidence = 'high';
		} elseif ( $top >= 3 ) {
			$confidence = 'medium';
		} else {
			$confidence = 'low';
		}

		return array(
			'primary'    => $ranked[0],
			'secondary'  => ( $runner > 0 && $top - $runner <= 2 ) ? $ranked[1] : '',
			'confidence' => $confidence,
			'signals'    => $signals,
		);
	}

	/**
	 * Intent of a focus keyword from the same word lists; '' when nothing
	 * matches (or the site isn't English).
	 */
	public static function keyword( string $kw ): string {
		if ( '' === trim( $kw ) || ! self::english() ) {
			return '';
		}
		foreach ( self::ORDER as $intent ) {
			if ( '' !== self::first_word( $kw, $intent ) ) {
				return $intent;
			}
		}
		return '';
	}

	/**
	 * Whether two intents serve the same goal: equal, either unknown, or both
	 * money intents (commercial vs transactional is a labelling nuance, not a
	 * different page). Only the informational/money line separates pages.
	 */
	public static function collide( string $a, string $b ): bool {
		if ( '' === $a || '' === $b || self::UNKNOWN === $a || self::UNKNOWN === $b || $a === $b ) {
			return true;
		}
		$money = array( self::COMMERCIAL, self::TRANSACTIONAL );
		return in_array( $a, $money, true ) && in_array( $b, $money, true );
	}

	/**
	 * Whether a focus keyword aims at a different goal than the page serves.
	 * Not a mismatch: intents that collide, a keyword matching the page's
	 * runner-up intent, or a commercial keyword ("x vs y", "cost of x") on an
	 * informational article, which is how research-stage searches are served.
	 */
	public static function mismatch( string $page, string $page_secondary, string $keyword ): bool {
		if ( '' === $keyword || self::collide( $page, $keyword ) || $keyword === $page_secondary ) {
			return false;
		}
		return ! ( self::INFORMATIONAL === $page && self::COMMERCIAL === $keyword );
	}

	/** Intent a JSON-LD type signals, or ''. */
	private static function schema_intent( string $type ): string {
		if ( in_array( $type, array( 'Product', 'Offer', 'AggregateOffer', 'Service' ), true ) ) {
			return self::TRANSACTIONAL;
		}
		if ( in_array( $type, array( 'Review', 'AggregateRating' ), true ) ) {
			return self::COMMERCIAL;
		}
		if ( in_array( $type, array( 'FAQPage', 'HowTo', 'Article', 'BlogPosting', 'NewsArticle' ), true ) ) {
			return self::INFORMATIONAL;
		}
		if ( in_array( $type, array( 'ContactPage', 'AboutPage' ), true ) ) {
			return self::NAVIGATIONAL;
		}
		if ( class_exists( 'Digispot_Page_Role' ) && 'LocalBusiness' !== $type && in_array( $type, Digispot_Page_Role::local_business_types(), true ) ) {
			return self::TRANSACTIONAL;
		}
		return '';
	}

	/** First word/phrase from an intent's list found in $text (whole words), or ''. */
	private static function first_word( string $text, string $intent ): string {
		$text = ' ' . strtolower( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) ) . ' ';
		if ( '  ' === $text ) {
			return '';
		}
		foreach ( self::WORDS[ $intent ] as $word ) {
			if ( false !== strpos( $text, ' ' . $word . ' ' ) ) {
				return $word;
			}
		}
		return '';
	}

	private static function question_count( array $headings ): int {
		if ( ! class_exists( 'Digispot_Text_Analyzer' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-text-analyzer.php';
		}
		return count( Digispot_Text_Analyzer::question_headings( $headings ) );
	}

	private static function english(): bool {
		if ( ! class_exists( 'Digispot_Text_Analyzer' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/lib/class-text-analyzer.php';
		}
		return Digispot_Text_Analyzer::is_english();
	}
}
