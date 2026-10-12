<?php
/**
 * "Redirection" plugin importer (redirects only).
 *
 * Reads {prefix}redirection_items joined to its groups. Only plain URL rules
 * are imported: rules that fire conditionally (by referrer, browser, login
 * state, IP, cookie, header, role, server, page or language) would fire for
 * everyone here, so they are counted as unsupported with the reason.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/abstract-importer.php';

class Digispot_Redirection_Importer extends Digispot_Importer_Base {

	public function id(): string {
		return 'redirection';
	}

	public function label(): string {
		return 'Redirection';
	}

	public function plugin_files(): array {
		return array( 'redirection/redirection.php' );
	}

	public function active_constant(): string {
		return 'REDIRECTION_VERSION';
	}

	public function supports(): array {
		return array( 'redirects' );
	}

	public function count_posts(): int {
		return 0;
	}

	public function has_settings(): bool {
		return false;
	}

	protected function import_single_post( int $post_id, Digispot_Import_Stats $stats ): void {
	}

	private function items_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'redirection_items';
	}

	private function groups_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'redirection_groups';
	}

	public function count_redirects(): array {
		global $wpdb;
		if ( ! self::table_exists( $this->items_table() ) ) {
			return array(
				'importable' => 0,
				'total'      => 0,
			);
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$total      = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->items_table() ) );
		$importable = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i i LEFT JOIN %i g ON g.id = i.group_id
				 WHERE i.status = 'enabled' AND ( g.status IS NULL OR g.status <> 'disabled' )
				   AND i.match_type = 'url'
				   AND ( i.regex = 1 OR i.url NOT LIKE %s )
				   AND ( ( i.action_type = 'url' AND i.action_code IN (301,302,303,307,308) ) OR ( i.action_type = 'error' AND i.action_code IN (410,451) ) )",
				$this->items_table(),
				$this->groups_table(),
				'%' . $wpdb->esc_like( '?' ) . '%'
			)
		);
		// phpcs:enable
		return array(
			'importable' => $importable,
			'total'      => $total,
		);
	}

	protected function redirect_rows( int $after_id, int $offset, int $limit ): array {
		global $wpdb;
		if ( ! self::table_exists( $this->items_table() ) ) {
			return array();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$rows = $offset > 0
			? $wpdb->get_results( $wpdb->prepare( 'SELECT i.*, g.status AS group_status FROM %i i LEFT JOIN %i g ON g.id = i.group_id ORDER BY i.id ASC LIMIT %d OFFSET %d', $this->items_table(), $this->groups_table(), $limit, $offset ) )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT i.*, g.status AS group_status FROM %i i LEFT JOIN %i g ON g.id = i.group_id WHERE i.id > %d ORDER BY i.id ASC LIMIT %d', $this->items_table(), $this->groups_table(), $after_id, $limit ) );
		// phpcs:enable

		$out = array();
		foreach ( (array) $rows as $row ) {
			$source = trim( (string) $row->url );
			if ( '' === $source ) {
				$out[] = array(
					'cursor' => (int) $row->id,
					'items'  => array(),
				);
				continue;
			}
			$is_regex = 1 === (int) $row->regex;
			$code     = (int) $row->action_code;
			$target   = '';
			$reason   = null;

			if ( 'url' !== $row->match_type ) {
				$reason = 'unsupported_match_type:' . sanitize_key( (string) $row->match_type );
			} elseif ( 'url' === $row->action_type ) {
				$target = $this->target( $row->action_data );
				if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
					$reason = 'unsupported_code';
				} elseif ( '' === $target ) {
					$reason = 'invalid_target';
				}
			} elseif ( 'error' === $row->action_type ) {
				// A 404 rule can't be served as a redirect; the page 404s anyway.
				$reason = in_array( $code, array( 410, 451 ), true ) ? null : 'unsupported_code';
			} else {
				$reason = 'unsupported_action';
			}
			if ( null === $reason && ! $is_regex && false !== strpos( $source, '?' ) ) {
				$reason = 'unsupported_query_match';
			}

			$out[] = array(
				'cursor' => (int) $row->id,
				'items'  => array(
					array(
						// Redirection matches regexes against a leading-slash path already.
						'old_url' => $is_regex ? $source : self::normalize_path( $source ),
						'new_url' => $target,
						'type'    => $code,
						'regex'   => $is_regex,
						'hits'    => (int) $row->last_count,
						'enabled' => 'enabled' === $row->status && 'disabled' !== $row->group_status,
						'reason'  => $reason,
					),
				),
			);
		}
		return $out;
	}

	/**
	 * @param mixed $data action_data: a URL, or a serialized array for
	 *                    conditional rules.
	 */
	private function target( $data ): string {
		$data = maybe_unserialize( $data );
		if ( is_array( $data ) ) {
			$data = $data['url'] ?? ( $data['url_from'] ?? '' );
		}
		return is_string( $data ) ? trim( $data ) : '';
	}
}
