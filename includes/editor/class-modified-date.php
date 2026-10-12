<?php
/**
 * "Don't update the modified date" for one save.
 *
 * Small fixes (a typo, an SEO title) shouldn't make a page look freshly
 * updated to search and AI engines, which read dateModified. The choice is
 * per save, never stored on the post:
 *  - block editor: the save request carries `digispot_keep_modified: true`
 *    (a write-only REST field set by a checkbox in the post's Summary panel);
 *  - classic editor: a checkbox in the Publish box.
 * The block editor saves legacy meta boxes in a second request right after
 * the REST save; a 60-second per-user flag carries the choice over to it.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Modified_Date {

	const FIELD = 'digispot_keep_modified';
	const NONCE = 'digispot_keep_modified_nonce';

	/** @var array<int, bool> Posts whose next update keeps the modified date. */
	private static $keep = array();

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_field' ) );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'keep_date' ), 99, 4 );
		add_action( 'post_submitbox_misc_actions', array( __CLASS__, 'classic_checkbox' ), 20 );
	}

	/** Write-only REST field on every post type the editor saves over REST. */
	public static function register_field(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'names' ) as $post_type ) {
			register_rest_field(
				$post_type,
				self::FIELD,
				array(
					'get_callback'    => static function () {
						return false;
					},
					// Read before the insert (rest_pre_insert_*); nothing to store afterwards.
					'update_callback' => '__return_true',
					'schema'          => array(
						'description' => 'Keep the modified date on this save.',
						'type'        => 'boolean',
						'context'     => array( 'edit' ),
					),
				)
			);
		}
		// REST fields update after the post is saved, so read the flag before the insert.
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'names' ) as $post_type ) {
			add_filter(
				"rest_pre_insert_{$post_type}",
				static function ( $prepared, $request ) {
					if ( ! empty( $request[ self::FIELD ] ) && ! empty( $prepared->ID ) && current_user_can( 'edit_post', (int) $prepared->ID ) ) {
						self::remember( (int) $prepared->ID );
					}
					return $prepared;
				},
				10,
				2
			);
		}
	}

	private static function remember( int $post_id ): void {
		self::$keep[ $post_id ] = true;
		set_transient( self::transient( $post_id ), 1, MINUTE_IN_SECONDS );
	}

	private static function transient( int $post_id ): string {
		return 'digispot_keepmod_' . get_current_user_id() . '_' . $post_id;
	}

	/** Should this update of $post_id keep its modified date? */
	private static function wanted( int $post_id ): bool {
		if ( isset( self::$keep[ $post_id ] ) ) {
			return true;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified below.
		if ( isset( $_POST[ self::NONCE ], $_POST[ self::FIELD ] ) ) {
			return (bool) wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE . $post_id );
		}
		// phpcs:enable
		// Legacy meta-box save that follows a block-editor save.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing flag.
		if ( isset( $_GET['meta-box-loader'] ) && get_transient( self::transient( $post_id ) ) ) {
			return true;
		}
		return false;
	}

	/**
	 * wp_insert_post_data: restore the stored modified date.
	 *
	 * @param array $data                Sanitized post data.
	 * @param array $postarr             Raw post array.
	 * @param array $unsanitized_postarr Unsanitized post array.
	 * @param bool  $update              Whether this is an update.
	 */
	public static function keep_date( $data, $postarr, $unsanitized_postarr = array(), $update = false ) {
		$post_id = (int) ( $postarr['ID'] ?? 0 );
		if ( ! $update || $post_id <= 0 || ! self::wanted( $post_id ) ) {
			return $data;
		}
		unset( self::$keep[ $post_id ] ); // One save only.
		$current = get_post( $post_id );
		// Publishing a draft is a real change of state: let WordPress stamp it.
		if ( ! $current || 'publish' !== $current->post_status ) {
			return $data;
		}
		$data['post_modified']     = $current->post_modified;
		$data['post_modified_gmt'] = $current->post_modified_gmt;
		return $data;
	}

	/**
	 * Classic editor: checkbox in the Publish box, for published posts.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	public static function classic_checkbox( $post ): void {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ( function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) ) {
			return;
		}
		wp_nonce_field( self::NONCE . $post->ID, self::NONCE );
		echo '<div class="misc-pub-section"><label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '" value="1" /> ';
		echo esc_html__( "Don't update the modified date", 'digispot-ai' );
		echo '</label></div>';
	}
}

Digispot_Modified_Date::init();
