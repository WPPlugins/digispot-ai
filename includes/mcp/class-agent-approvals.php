<?php
/**
 * Approval queue for AI agent writes.
 *
 * A queued write stores the ability, its input and a dry-run preview. The
 * owner approves or rejects it on the AI Agent page; approving runs the
 * write as the approver (their permissions apply), recorded in the SEO
 * change history as source `agent` with the agent's name and an
 * "Approved by …" note, so it is undoable like any other change.
 * Pending items expire after 7 days.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Agent_Approvals {

	const DB_OPTION  = 'digispot_agent_approvals_db';
	const DB_VERSION = '1';
	const EXPIRY     = 7; // days
	const STATUSES   = array( 'pending', 'approved', 'rejected', 'expired', 'failed' );

	/** @var array<string, callable> Ability name => apply callback( array $args ): array|WP_Error. */
	private static $appliers = array();

	/** @var array<string, callable|false> Ability name => preview builder; false = no staleness check. */
	private static $previews = array();

	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_table' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'digispot_agent_approvals';
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			agent_key VARCHAR(64) NOT NULL DEFAULT '',
			agent_name VARCHAR(100) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			ability VARCHAR(160) NOT NULL DEFAULT '',
			reason VARCHAR(20) NOT NULL DEFAULT '',
			args_json LONGTEXT NULL,
			preview_json LONGTEXT NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'pending',
			decided_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			decided_at DATETIME NULL,
			result_json LONGTEXT NULL,
			batch_id VARCHAR(64) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY status_created (status, created_at)
		) {$charset};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	public static function ensure_table() {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::create_table();
		}
	}

	/**
	 * Register how an ability applies an approved write.
	 *
	 * @param string              $ability Ability name.
	 * @param callable            $apply   Applier: array $args → array|WP_Error.
	 * @param callable|false|null $preview Preview builder for the staleness check (null: $apply
	 *                                     with dry_run; false: none — the write checks conflicts itself).
	 */
	public static function register_applier( $ability, callable $apply, $preview = null ) {
		self::$appliers[ $ability ] = $apply;
		self::$previews[ $ability ] = null === $preview ? static function ( array $args ) use ( $apply ) {
			return call_user_func( $apply, array_merge( $args, array( 'dry_run' => true ) ) );
		} : $preview;
	}

	/** Every "before" value in a preview, in order: what the owner approved against. */
	private static function befores( $preview ) {
		$out = array();
		if ( is_array( $preview ) ) {
			foreach ( $preview as $key => $value ) {
				if ( 'before' === $key ) {
					$out[] = $value;
				} elseif ( is_array( $value ) ) {
					$out = array_merge( $out, self::befores( $value ) );
				}
			}
		}
		return $out;
	}

	/**
	 * The page changed after the write was queued (someone edited it): store
	 * the fresh preview and keep the item pending, so the owner approves what
	 * the change will really replace.
	 *
	 * @return WP_Error|null
	 */
	private static function stale( array $row, array $args ) {
		$preview = self::$previews[ $row['ability'] ] ?? false;
		if ( ! $preview ) {
			return null;
		}
		$fresh = call_user_func( $preview, $args );
		if ( is_wp_error( $fresh ) || ! is_array( $fresh ) ) {
			return null; // The apply step reports the real error.
		}
		$queued = json_decode( (string) $row['preview_json'], true );
		if ( wp_json_encode( self::befores( $queued ) ) === wp_json_encode( self::befores( $fresh ) ) ) {
			return null;
		}
		global $wpdb;
		$wpdb->update( self::table(), array( 'preview_json' => wp_json_encode( $fresh ) ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return new WP_Error(
			'digispot_approval_stale',
			__( 'The page changed after the agent asked for this. The preview now shows the current values; review it and approve again.', 'digispot-ai' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Queue a write. Returns the agent-facing response.
	 *
	 * @param string $ability Ability name.
	 * @param array  $args    Validated input (dry_run stripped).
	 * @param array  $preview Dry-run result.
	 * @param string $reason  high_impact|suggest|approval.
	 */
	public static function queue( $ability, array $args, array $preview, $reason ) {
		global $wpdb;
		$agent = Digispot_Agent_Guard::agent();
		$agent = $agent ? $agent : array( 'key' => 'user-' . get_current_user_id(), 'name' => '', 'user_id' => get_current_user_id() );
		unset( $args['dry_run'] );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::table(),
			array(
				'created_at'   => current_time( 'mysql', true ),
				'agent_key'    => substr( $agent['key'], 0, 64 ),
				'agent_name'   => substr( sanitize_text_field( $agent['name'] ), 0, 100 ),
				'user_id'      => (int) $agent['user_id'],
				'ability'      => substr( $ability, 0, 160 ),
				'reason'       => $reason,
				'args_json'    => wp_json_encode( $args ),
				'preview_json' => wp_json_encode( $preview ),
				'status'       => 'pending',
			)
		);
		$id = (int) $wpdb->insert_id;
		Digispot_Agent_Guard::alert( 'approval', $agent, $ability );
		return array(
			'status'      => 'pending_approval',
			'approval_id' => $id,
			'reason'      => $reason,
			'message'     => ( 'high_impact' === $reason
				? __( 'This is a high-impact SEO change (canonical, indexing, redirects or page content), so the site owner must approve it first. Nothing has changed yet.', 'digispot-ai' )
				: ( 'suggest' === $reason
					? __( 'This app is approved to suggest changes only. Your suggestion is waiting for the site owner to preview and approve it; nothing has changed yet.', 'digispot-ai' )
					: __( 'The site owner reviews AI agent changes before they go live. The change is queued; nothing has changed yet.', 'digispot-ai' ) ) )
				. ' ' . __( 'Check the outcome later with get-approval-status (approval_id).', 'digispot-ai' ),
			'preview'     => $preview,
		);
	}

	/** Key the queue stores for the current caller (see queue()). */
	private static function caller_key() {
		$agent = Digispot_Agent_Guard::agent();
		return $agent ? (string) $agent['key'] : 'user-' . get_current_user_id();
	}

	/**
	 * Outcome of the caller's queued writes, for get-approval-status: one
	 * request by id, or the 20 most recent. Agents only see their own;
	 * administrators can look up any id.
	 *
	 * @return array|WP_Error
	 */
	public static function status_for_caller( $id = 0 ) {
		global $wpdb;
		self::expire();
		$key   = substr( self::caller_key(), 0, 64 );
		$table = self::table();
		if ( $id ) {
			$row = self::get( $id );
			$own = $row && ( $key === $row['agent_key'] || ( ! Digispot_Agent_Guard::agent() && current_user_can( 'manage_options' ) ) );
			if ( ! $own ) {
				return new WP_Error( 'digispot_approval_missing', __( 'No approval request with that id was made by this account.', 'digispot-ai' ), array( 'status' => 404 ) );
			}
			return self::status_row( $row );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE agent_key = %s ORDER BY id DESC LIMIT 20", $key ), ARRAY_A );
		$out  = array_map( array( __CLASS__, 'status_row' ), (array) $rows );
		return array(
			'pending' => count( array_filter( $out, static fn( $r ) => 'pending' === $r['status'] ) ),
			'items'   => $out,
		);
	}

	private static function status_row( array $row ) {
		$result  = json_decode( (string) $row['result_json'], true );
		$decider = (int) $row['decided_by'] ? get_userdata( (int) $row['decided_by'] ) : false;
		$who     = $decider ? $decider->display_name : __( 'the site owner', 'digispot-ai' );
		$expires = strtotime( $row['created_at'] . ' UTC' ) + self::EXPIRY * DAY_IN_SECONDS;
		$error   = is_array( $result ) && isset( $result['error'] ) ? (string) $result['error'] : '';
		if ( '' === $error && 'failed' === $row['status'] && is_array( $result ) ) {
			foreach ( (array) ( $result['results'] ?? array() ) as $r ) {
				if ( is_array( $r ) && ! in_array( $r['status'] ?? '', array( 'applied', 'skipped' ), true ) ) {
					$error = (string) ( $r['message'] ?? '' );
					break;
				}
			}
		}
		switch ( $row['status'] ) {
			case 'pending':
				/* translators: %s: date */
				$message = sprintf( __( 'Waiting for the site owner. Expires %s if nobody decides.', 'digispot-ai' ), gmdate( 'Y-m-d', $expires ) );
				break;
			case 'approved':
				/* translators: %s: person who approved */
				$message = sprintf( __( 'Approved by %s and applied.', 'digispot-ai' ), $who ) . ( '' !== $row['batch_id'] ? ' ' . __( 'Undo with undo-change and this batch_id.', 'digispot-ai' ) : '' );
				break;
			case 'rejected':
				/* translators: %s: person who rejected */
				$message = sprintf( __( 'Rejected by %s. Nothing changed; ask the owner before proposing it again.', 'digispot-ai' ), $who );
				break;
			case 'failed':
				$message = __( 'Approved, but applying it failed. Nothing changed.', 'digispot-ai' );
				break;
			default:
				/* translators: %d: days */
				$message = sprintf( __( 'Expired after %d days without a decision. Nothing changed.', 'digispot-ai' ), self::EXPIRY );
		}
		return array(
			'approval_id' => (int) $row['id'],
			'ability'     => (string) $row['ability'],
			'status'      => (string) $row['status'],
			'message'     => $message,
			'created_at'  => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
			'decided_at'  => $row['decided_at'] ? mysql2date( 'c', $row['decided_at'] . '+00:00', false ) : null,
			'decided_by'  => $decider ? $decider->display_name : '',
			'batch_id'    => (string) $row['batch_id'],
			'error'       => $error,
		);
	}

	/** Mark pending items past EXPIRY as expired. */
	public static function expire() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'expired' WHERE status = 'pending' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::EXPIRY * DAY_IN_SECONDS ) ) );
	}

	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Newest first; pending ones first.
	 *
	 * @param string $status One of STATUSES, or '' for all.
	 */
	public static function items( $status = '', $limit = 50 ) {
		global $wpdb;
		self::expire();
		$table = self::table();
		$limit = max( 1, min( 200, (int) $limit ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = in_array( $status, self::STATUSES, true )
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d", $status, $limit ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY status = 'pending' DESC, id DESC LIMIT %d", $limit ), ARRAY_A );
		// phpcs:enable
		return array_map( array( __CLASS__, 'present' ), (array) $rows );
	}

	/**
	 * Pending requests that would change one post (for the editor panel), newest first.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function pending_for_post( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;
		self::expire();
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE status = 'pending' ORDER BY id DESC LIMIT 200", ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			if ( in_array( $post_id, self::post_ids( json_decode( (string) $row['args_json'], true ) ), true ) ) {
				$out[] = self::present( $row );
			}
		}
		return $out;
	}

	/** Post IDs a queued request would change: post_id / source_id, and each page of a batch. */
	private static function post_ids( $args ) {
		if ( ! is_array( $args ) ) {
			return array();
		}
		$ids = array();
		foreach ( array( 'post_id', 'source_id' ) as $k ) {
			if ( isset( $args[ $k ] ) && is_numeric( $args[ $k ] ) ) {
				$ids[] = (int) $args[ $k ];
			}
		}
		foreach ( (array) ( $args['pages'] ?? array() ) as $page ) {
			if ( is_array( $page ) && isset( $page['post_id'] ) && is_numeric( $page['post_id'] ) ) {
				$ids[] = (int) $page['post_id'];
			}
		}
		return $ids;
	}

	public static function pending_count() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending' AND created_at >= %s", gmdate( 'Y-m-d H:i:s', time() - self::EXPIRY * DAY_IN_SECONDS ) ) );
	}

	public static function present( array $row ) {
		$decider = (int) $row['decided_by'] ? get_userdata( (int) $row['decided_by'] ) : false;
		$user    = (int) $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : false;
		return array(
			'id'         => (int) $row['id'],
			'created_at' => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
			'agent_key'  => (string) $row['agent_key'],
			'agent_name' => (string) $row['agent_name'],
			'user'       => $user ? $user->user_login : '',
			'ability'    => (string) $row['ability'],
			'reason'     => (string) $row['reason'],
			'args'       => json_decode( (string) $row['args_json'], true ),
			'preview'    => self::readable_preview( json_decode( (string) $row['preview_json'], true ) ),
			'status'     => (string) $row['status'],
			'decided_by' => $decider ? $decider->display_name : '',
			'decided_at' => $row['decided_at'] ? mysql2date( 'c', $row['decided_at'] . '+00:00', false ) : null,
			'result'     => json_decode( (string) $row['result_json'], true ),
			'batch_id'   => (string) $row['batch_id'],
		);
	}

	/** Field each fix operation changes, when its message does not name a meta key. */
	const OPERATION_FIELDS = array(
		'set_canonical'       => '_digispot_canonical_url',
		'set_robots'          => '_digispot_meta_robots',
		'set_schema'          => '@page_schema',
		'patch_content'       => '@content',
		'update_post_content' => '@content',
		'add_internal_link'   => '@content',
		'create_redirect'     => '@redirect',
		'delete_redirect'     => '@redirect',
	);

	/**
	 * Preview rows with the page title, its address and a readable field name,
	 * so the owner sees "Focus keyword on Emergency Dental Care" rather than a
	 * meta key and a post ID.
	 *
	 * @param mixed $preview Decoded preview_json.
	 * @return mixed
	 */
	private static function readable_preview( $preview ) {
		if ( ! is_array( $preview ) || empty( $preview['results'] ) || ! is_array( $preview['results'] ) ) {
			return $preview;
		}
		foreach ( $preview['results'] as $i => $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$field = '';
			if ( preg_match( '/\b(_digispot_[a-z_]+)\b/', (string) ( $r['message'] ?? '' ), $m ) ) {
				$field = $m[1];
			} elseif ( isset( self::OPERATION_FIELDS[ (string) ( $r['operation'] ?? '' ) ] ) ) {
				$field = self::OPERATION_FIELDS[ (string) $r['operation'] ];
			}
			if ( '' !== $field && class_exists( 'Digispot_Fix_Log_Rest' ) ) {
				$preview['results'][ $i ]['field_label'] = Digispot_Fix_Log_Rest::field_label( 'post', $field );
			}
			$post = ! empty( $r['post_id'] ) ? get_post( (int) $r['post_id'] ) : null;
			if ( $post ) {
				$preview['results'][ $i ]['page_title'] = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
				$preview['results'][ $i ]['page_url']   = (string) get_permalink( $post );
			}
		}
		return $preview;
	}

	/**
	 * Approve (run the write as the current user) or reject a pending item.
	 *
	 * @param int    $id       Approval id.
	 * @param string $decision approve|reject.
	 * @return array|WP_Error Presented row.
	 */
	public static function decide( $id, $decision ) {
		global $wpdb;
		self::expire();
		$row = self::get( $id );
		if ( ! $row ) {
			return new WP_Error( 'digispot_approval_missing', __( 'That approval request no longer exists.', 'digispot-ai' ), array( 'status' => 404 ) );
		}
		if ( 'pending' !== $row['status'] ) {
			return new WP_Error( 'digispot_approval_decided', __( 'This request was already decided or has expired.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		if ( 'reject' !== $decision ) {
			$queued_args = json_decode( (string) $row['args_json'], true );
			$stale       = self::stale( $row, is_array( $queued_args ) ? $queued_args : array() );
			if ( $stale ) {
				return $stale;
			}
		}
		// Claim the row first so a double click cannot apply it twice.
		$claimed = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::table(),
			array(
				'status'     => 'reject' === $decision ? 'rejected' : 'approved',
				'decided_by' => get_current_user_id(),
				'decided_at' => current_time( 'mysql', true ),
			),
			array(
				'id'     => (int) $id,
				'status' => 'pending',
			)
		);
		if ( 1 !== $claimed ) {
			return new WP_Error( 'digispot_approval_decided', __( 'This request was already decided or has expired.', 'digispot-ai' ), array( 'status' => 409 ) );
		}
		if ( 'reject' === $decision ) {
			return self::present( self::get( $id ) );
		}

		$apply = self::$appliers[ $row['ability'] ] ?? null;
		$args  = json_decode( (string) $row['args_json'], true );
		if ( ! $apply ) {
			$result = new WP_Error( 'digispot_approval_unknown', __( 'This tool is no longer available on the site.', 'digispot-ai' ) );
		} else {
			$approver = wp_get_current_user();
			$result   = Digispot_Fix_Log_Recorder::run(
				array(
					'source' => 'agent',
					'agent'  => (string) $row['agent_name'],
					/* translators: %s: name of the person who approved the change */
					'note'   => sprintf( __( 'Approved by %s', 'digispot-ai' ), $approver->display_name ),
				),
				static function () use ( $apply, $args ) {
					return call_user_func( $apply, is_array( $args ) ? $args : array() );
				}
			);
		}
		$failed = is_wp_error( $result ) || ( is_array( $result ) && (
			( isset( $result['success'] ) && ! $result['success'] )
			|| ( isset( $result['ok'] ) && ! $result['ok'] ) // undo: conflicts or denied rows
		) );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::table(),
			array(
				'status'      => $failed ? 'failed' : 'approved',
				'result_json' => wp_json_encode( is_wp_error( $result ) ? array( 'error' => $result->get_error_message() ) : $result ),
				'batch_id'    => is_array( $result ) ? substr( (string) ( $result['batch_id'] ?? '' ), 0, 64 ) : '',
			),
			array( 'id' => (int) $id )
		);
		return self::present( self::get( $id ) );
	}
}
