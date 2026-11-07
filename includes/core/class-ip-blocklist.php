<?php
/**
 * IP block list: addresses and ranges the owner turned away, one list for the
 * whole site (Crawl Log, AI Agent activity and the IP panel all add to it).
 *
 * Checked on plugins_loaded, before WordPress routes the request, against the
 * visitor IP as Digispot_Client_Ip::visitor() reads it (the same address the
 * crawl log shows). A match gets a short 403. Never blocked: WP-CLI, cron,
 * wp-login.php and a browser signed in as an administrator, so an owner can
 * always get back in and lift a block. DIGISPOT_DISABLE_IP_BLOCKLIST (true in
 * wp-config.php) switches enforcement off without touching the list.
 *
 * Pages a page-cache plugin serves before WordPress loads never reach this
 * check; the IP panel offers the same list as Cloudflare / .htaccess / nginx
 * rules for that.
 *
 * Entries are refused when they would hurt the site rather than the caller:
 * the admin's own address, private space (the site's own proxy), Cloudflare's
 * edge (every visitor comes through it) and ranges wider than IPv4 /12 or IPv6
 * /28. A range holding official crawler addresses (Googlebot, GPTBot…) needs
 * `force`, since blocking it turns the real crawler away.
 *
 * Storage: autoloaded option `digispot_ip_blocklist`, a list of
 * {value, note, source, created_at, expires_at (0 = never), by, last_hit}.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Ip_Blocklist {

	const OPTION  = 'digispot_ip_blocklist';
	const MAX     = 500;
	const SOURCES = array( 'crawl', 'agent', 'manual' );
	/** Allowed lifetimes, seconds; 0 = until removed. */
	const TTLS = array( 0, DAY_IN_SECONDS, 7 * DAY_IN_SECONDS, 30 * DAY_IN_SECONDS );
	/** Widest range accepted, prefix bits. */
	const MIN_BITS_V4 = 12;
	const MIN_BITS_V6 = 28;
	/** last_hit is rewritten at most this often per entry. */
	const HIT_EVERY = 300;

	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_block' ), 1 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function enforced(): bool {
		return ! ( defined( 'DIGISPOT_DISABLE_IP_BLOCKLIST' ) && DIGISPOT_DISABLE_IP_BLOCKLIST );
	}

	/* ------------------------------------------------------------- storage */

	/** Every stored entry, expired ones included. */
	private static function all(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : array();
	}

	private static function is_live( array $e, int $now ): bool {
		return empty( $e['expires_at'] ) || (int) $e['expires_at'] > $now;
	}

	/** Live entries only. */
	public static function active(): array {
		$now = time();
		return array_values(
			array_filter(
				self::all(),
				static function ( $e ) use ( $now ) {
					return self::is_live( $e, $now );
				}
			)
		);
	}

	private static function save( array $list ) {
		$now  = time();
		$list = array_values(
			array_filter(
				$list,
				static function ( $e ) use ( $now ) {
					return self::is_live( $e, $now );
				}
			)
		);
		update_option( self::OPTION, array_slice( $list, -self::MAX ), true );
	}

	/** The live entry covering $ip, or null. */
	public static function match( string $ip ) {
		if ( '' === $ip ) {
			return null;
		}
		foreach ( self::active() as $e ) {
			if ( Digispot_Client_Ip::in_cidr( $ip, (string) $e['value'] ) ) {
				return $e;
			}
		}
		return null;
	}

	/* ---------------------------------------------------------- enforcement */

	/** plugins_loaded @1: answer a blocked address with a short 403. */
	public static function maybe_block() {
		try {
			if ( ! self::enforced() || ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
				return;
			}
			$list = get_option( self::OPTION, array() );
			if ( empty( $list ) || 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
				return;
			}
			$hit = self::match( Digispot_Client_Ip::visitor() );
			if ( null === $hit ) {
				return;
			}
			// A signed-in administrator's browser always gets through (cookie only:
			// application passwords and agent tokens are not owners).
			$uid = (int) wp_validate_auth_cookie( '', 'logged_in' );
			if ( $uid && user_can( $uid, 'manage_options' ) ) {
				return;
			}
			self::touch( (string) $hit['value'] );
		} catch ( \Throwable $e ) {
			return; // Fail open: an error never blocks a request.
		}
		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo 'Forbidden.';
		exit;
	}

	/** Record when an entry last turned a request away (throttled write). */
	private static function touch( string $value ) {
		$list = self::all();
		$now  = time();
		foreach ( $list as &$e ) {
			if ( $e['value'] === $value ) {
				if ( $now - (int) ( $e['last_hit'] ?? 0 ) < self::HIT_EVERY ) {
					return;
				}
				$e['last_hit'] = $now;
				break;
			}
		}
		unset( $e );
		update_option( self::OPTION, $list, true );
	}

	/* --------------------------------------------------------------- writes */

	/**
	 * Why $value cannot be blocked, or '' when it can. Codes: invalid, private,
	 * cloudflare, too_wide, self, crawler (crawler is the only one `force` lifts).
	 *
	 * @return array{code:string, message:string, crawlers?:string[]}|null
	 */
	public static function refusal( string $value, string $own_ip ) {
		$clean = Digispot_Client_Ip::clean_list( array( $value ) );
		if ( ! $clean ) {
			return array( 'code' => 'invalid', 'message' => __( 'Enter an IP address or a range such as 203.0.113.0/24.', 'digispot-ai' ) );
		}
		$value = $clean[0];
		list( $addr, $bits ) = array_pad( explode( '/', $value, 2 ), 2, null );
		$v6 = false !== strpos( $addr, ':' );
		if ( ! Digispot_Client_Ip::is_public( $addr ) ) {
			return array( 'code' => 'private', 'message' => __( 'This is a private or reserved address, usually your own server or proxy. Blocking it could turn every visitor away.', 'digispot-ai' ) );
		}
		if ( null !== $bits && (int) $bits < ( $v6 ? self::MIN_BITS_V6 : self::MIN_BITS_V4 ) ) {
			return array( 'code' => 'too_wide', 'message' => __( 'This range is too wide to block safely. Block smaller ranges.', 'digispot-ai' ) );
		}
		foreach ( Digispot_Client_Ip::CLOUDFLARE as $cf ) {
			if ( self::overlaps( $value, $cf ) ) {
				return array( 'code' => 'cloudflare', 'message' => __( 'This is a Cloudflare address: every visitor reaches your site through it. Turn on the Cloudflare option under AI Agent → Guardrails → Privacy & network so Digispot reads the real visitor address.', 'digispot-ai' ) );
			}
		}
		if ( '' !== $own_ip && Digispot_Client_Ip::in_cidr( $own_ip, $value ) ) {
			return array( 'code' => 'self', 'message' => __( 'This would block your own address.', 'digispot-ai' ) );
		}
		$crawlers = self::crawler_overlap( $value );
		if ( $crawlers ) {
			return array(
				'code'     => 'crawler',
				/* translators: %s: crawler list names, e.g. "Googlebot (common crawlers)" */
				'message'  => sprintf( __( 'This range holds official crawler addresses (%s). Blocking it turns the real crawler away.', 'digispot-ai' ), implode( ', ', $crawlers ) ),
				'crawlers' => $crawlers,
			);
		}
		return null;
	}

	/**
	 * Add or renew entries. Each value is checked on its own; refused ones come
	 * back in `skipped` with the reason, the rest are saved.
	 *
	 * @param string[] $values IPs or CIDR ranges.
	 * @param array    $args   {note, source, ttl, force, own_ip}.
	 * @return array{added: string[], skipped: array<int, array>}
	 */
	public static function add( array $values, array $args = array() ): array {
		$note   = substr( sanitize_text_field( (string) ( $args['note'] ?? '' ) ), 0, 120 );
		$source = in_array( $args['source'] ?? '', self::SOURCES, true ) ? $args['source'] : 'manual';
		$ttl    = (int) ( $args['ttl'] ?? 0 );
		$ttl    = in_array( $ttl, self::TTLS, true ) ? $ttl : 0;
		$force  = ! empty( $args['force'] );
		$own_ip = (string) ( $args['own_ip'] ?? '' );
		$now    = time();

		$list    = self::all();
		$added   = array();
		$skipped = array();
		foreach ( array_slice( array_values( array_unique( array_map( 'strval', $values ) ) ), 0, 50 ) as $raw ) {
			$why = self::refusal( trim( $raw ), $own_ip );
			if ( $why && ! ( $force && 'crawler' === $why['code'] ) ) {
				$skipped[] = array( 'value' => trim( $raw ) ) + $why;
				continue;
			}
			$value = Digispot_Client_Ip::clean_list( array( trim( $raw ) ) )[0];
			$list  = array_values(
				array_filter(
					$list,
					static function ( $e ) use ( $value ) {
						return $e['value'] !== $value;
					}
				)
			);
			$list[]  = array(
				'value'      => $value,
				'note'       => $note,
				'source'     => $source,
				'created_at' => $now,
				'expires_at' => $ttl ? $now + $ttl : 0,
				'by'         => get_current_user_id(),
				'last_hit'   => 0,
			);
			$added[] = $value;
		}
		if ( $added ) {
			self::save( $list );
		}
		return array(
			'added'   => $added,
			'skipped' => $skipped,
		);
	}

	public static function remove( string $value ): bool {
		$list = self::all();
		$keep = array_values(
			array_filter(
				$list,
				static function ( $e ) use ( $value ) {
					return $e['value'] !== $value;
				}
			)
		);
		if ( count( $keep ) === count( $list ) ) {
			return false;
		}
		self::save( $keep );
		return true;
	}

	/* -------------------------------------------------------------- helpers */

	/** Do two IPs/ranges share any address? (One contains the other's network.) */
	public static function overlaps( string $a, string $b ): bool {
		$net_a = explode( '/', $a, 2 )[0];
		$net_b = explode( '/', $b, 2 )[0];
		return Digispot_Client_Ip::in_cidr( $net_a, $b ) || Digispot_Client_Ip::in_cidr( $net_b, $a );
	}

	/**
	 * Labels of the published crawler lists that share addresses with $value.
	 *
	 * @return string[]
	 */
	public static function crawler_overlap( string $value ): array {
		if ( ! class_exists( 'Digispot_Crawl_Verifier' ) || ! function_exists( 'digispot_ip_range_sources' ) ) {
			return array();
		}
		$ranges  = get_option( Digispot_Crawl_Verifier::OPT_RANGES, array() );
		$lists   = isset( $ranges['lists'] ) && is_array( $ranges['lists'] ) ? $ranges['lists'] : array();
		$sources = digispot_ip_range_sources();
		$out     = array();
		foreach ( $lists as $id => $cidrs ) {
			if ( ! isset( $sources[ $id ] ) ) {
				continue;
			}
			foreach ( (array) $cidrs as $cidr ) {
				if ( self::overlaps( $value, (string) $cidr ) ) {
					$out[] = $sources[ $id ]['label'];
					break;
				}
			}
		}
		return $out;
	}

	/** API shape of the list. */
	public static function payload(): array {
		$items = array_map(
			static function ( $e ) {
				$user = ! empty( $e['by'] ) ? get_userdata( (int) $e['by'] ) : false;
				return array(
					'value'      => (string) $e['value'],
					'note'       => (string) ( $e['note'] ?? '' ),
					'source'     => (string) ( $e['source'] ?? 'manual' ),
					'created_at' => (int) ( $e['created_at'] ?? 0 ),
					'expires_at' => (int) ( $e['expires_at'] ?? 0 ),
					'by'         => $user ? $user->display_name : '',
					'last_hit'   => (int) ( $e['last_hit'] ?? 0 ),
				);
			},
			array_reverse( self::active() )
		);
		return array(
			'items'    => $items,
			'your_ip'  => Digispot_Client_Ip::visitor(),
			'enforced' => self::enforced(),
			'max'      => self::MAX,
		);
	}

	/* ----------------------------------------------------------------- REST */

	/** Site settings level, and never an agent credential (an agent must not lift its own block). */
	public static function permission() {
		$ok = class_exists( 'Digispot_Role_Manager' ) ? Digispot_Role_Manager::rest_can_manage_settings() : current_user_can( 'manage_options' );
		if ( ! $ok ) {
			return false;
		}
		if ( class_exists( 'Digispot_Agent_Credential' ) && Digispot_Agent_Credential::is_set() ) {
			return new WP_Error( 'digispot_blocklist_owner_only', __( 'The IP block list can be changed only in wp-admin, not by an AI agent or application password.', 'digispot-ai' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function register_routes() {
		register_rest_route(
			'digispot-ai/v1',
			'/ip-blocklist',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( __CLASS__, 'permission' ),
					'callback'            => static function () {
						return rest_ensure_response( self::payload() );
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( __CLASS__, 'permission' ),
					'args'                => array(
						'values' => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'string' ),
							'required' => true,
						),
						'note'   => array( 'type' => 'string' ),
						'source' => array(
							'type' => 'string',
							'enum' => self::SOURCES,
						),
						'ttl'    => array( 'type' => 'integer' ),
						'force'  => array( 'type' => 'boolean' ),
					),
					'callback'            => static function ( WP_REST_Request $request ) {
						$res = self::add(
							(array) $request->get_param( 'values' ),
							array(
								'note'   => $request->get_param( 'note' ),
								'source' => $request->get_param( 'source' ),
								'ttl'    => $request->get_param( 'ttl' ),
								'force'  => $request->get_param( 'force' ),
								'own_ip' => Digispot_Client_Ip::visitor(),
							)
						);
						return rest_ensure_response( $res + self::payload() );
					},
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => array( __CLASS__, 'permission' ),
					'args'                => array(
						'value' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
					'callback'            => static function ( WP_REST_Request $request ) {
						self::remove( trim( (string) $request->get_param( 'value' ) ) );
						return rest_ensure_response( self::payload() );
					},
				),
			)
		);
	}
}
