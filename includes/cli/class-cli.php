<?php
/**
 * WP-CLI commands: `wp digispot …`
 *
 * Every write goes through the plugin's own REST routes (rest_do_request),
 * so the CLI gets the same validation, capability checks, change history
 * (source `cli`), AI-agent guardrails and undo as the admin screens. Run as
 * an administrator: `--user=<login>`.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/cli
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Audit pages, edit SEO fields, undo changes, manage redirects and sitemaps,
 * and import from another SEO plugin.
 */
class Digispot_CLI {

	/** Posts per import batch (the REST route caps it at 200). */
	const IMPORT_BATCH = 100;

	/** Register `wp digispot`. */
	public static function register(): void {
		WP_CLI::add_command( 'digispot', __CLASS__ );
	}

	/**
	 * Audit pages now and show their SEO score.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Post or page IDs.
	 *
	 * [--all]
	 * : Every published post and page.
	 *
	 * [--limit=<n>]
	 * : With --all, stop after this many pages.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp digispot audit 42 57 --user=admin
	 *     wp digispot audit --all --limit=50 --format=csv --user=admin
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function audit( $args, $assoc ) {
		$this->require_admin();
		$ids = array_map( 'absint', $args );
		if ( ! empty( $assoc['all'] ) ) {
			$ids = get_posts(
				array(
					'post_type'      => array( 'post', 'page' ),
					'post_status'    => 'publish',
					'posts_per_page' => isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : -1,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
		}
		$ids = array_values( array_filter( $ids ) );
		if ( ! $ids ) {
			WP_CLI::error( 'Give one or more post IDs, or --all.' );
		}

		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-seo-analyzer.php';
		$analyzer = new Digispot_SEO_Analyzer();
		$rows     = array();
		$progress = count( $ids ) > 1 ? \WP_CLI\Utils\make_progress_bar( 'Auditing', count( $ids ) ) : null;
		foreach ( $ids as $id ) {
			if ( ! get_post( $id ) ) {
				WP_CLI::warning( "Post {$id} not found." );
				continue;
			}
			$analyzer->analyze_post( $id );
			$report = $this->rest( 'GET', '/seo-audit/analysis/' . $id );
			$rows[] = $this->audit_row( $id, $report );
			if ( $progress ) {
				$progress->tick();
			}
		}
		if ( $progress ) {
			$progress->finish();
		}
		\WP_CLI\Utils\format_items( $assoc['format'], $rows, array( 'id', 'title', 'score', 'critical', 'warnings', 'top_issue' ) );
	}

	/**
	 * Show or set a page's search title, description, focus keyword or canonical.
	 *
	 * Changes are recorded in SEO change history (source: WP-CLI) and can be
	 * undone with `wp digispot changes undo`.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : get or set.
	 * ---
	 * options:
	 *   - get
	 *   - set
	 * ---
	 *
	 * <id>
	 * : Post or page ID.
	 *
	 * [--title=<title>]
	 * : Search title.
	 *
	 * [--description=<description>]
	 * : Meta description.
	 *
	 * [--focus-keyword=<keyword>]
	 * : Focus keyword.
	 *
	 * [--canonical=<url>]
	 * : Canonical URL ('' clears it).
	 *
	 * [--format=<format>]
	 * : For get: table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp digispot meta get 42 --user=admin
	 *     wp digispot meta set 42 --title="Teeth Whitening in Bengaluru" --user=admin
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function meta( $args, $assoc ) {
		$this->require_admin();
		list( $action, $id ) = array( $args[0], absint( $args[1] ?? 0 ) );
		$post                = get_post( $id );
		if ( ! $post ) {
			WP_CLI::error( "Post {$id} not found." );
		}
		if ( 'set' === $action ) {
			$map  = array( 'title' => 'title', 'description' => 'description', 'focus-keyword' => 'focus_keyword', 'canonical' => 'canonical' );
			$meta = array();
			foreach ( $map as $flag => $key ) {
				if ( array_key_exists( $flag, $assoc ) ) {
					$meta[ $key ] = (string) $assoc[ $flag ];
				}
			}
			if ( ! $meta ) {
				WP_CLI::error( 'Nothing to set. Use --title, --description, --focus-keyword or --canonical.' );
			}
			$this->rest( 'POST', '/update-content', array( 'id' => $id, 'type' => $post->post_type, 'changes' => array( 'meta' => $meta ) ) );
			WP_CLI::success( sprintf( 'Updated %s on post %d.', implode( ', ', array_keys( $meta ) ), $id ) );
			return;
		}
		$row = array(
			'title'         => (string) get_post_meta( $id, '_digispot_meta_title', true ),
			'description'   => (string) get_post_meta( $id, '_digispot_meta_description', true ),
			'focus_keyword' => (string) get_post_meta( $id, '_digispot_focus_keyword', true ),
			'canonical'     => (string) get_post_meta( $id, '_digispot_canonical_url', true ),
		);
		\WP_CLI\Utils\format_items( $assoc['format'], array( $row ), array_keys( $row ) );
	}

	/**
	 * List or undo SEO changes (change history).
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list or undo.
	 * ---
	 * options:
	 *   - list
	 *   - undo
	 * ---
	 *
	 * [<change_id>]
	 * : For undo: the change ID from `changes list`.
	 *
	 * [--post=<id>]
	 * : For list: only changes to this post.
	 *
	 * [--source=<source>]
	 * : For list: ui, bulk, ai, fix, import, agent, cli or system.
	 *
	 * [--per-page=<n>]
	 * : For list: how many (max 100).
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--force]
	 * : For undo: undo even if the field was edited again since.
	 *
	 * [--format=<format>]
	 * : For list: table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp digispot changes list --post=42 --user=admin
	 *     wp digispot changes undo 318 --user=admin
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function changes( $args, $assoc ) {
		$this->require_admin();
		if ( 'undo' === $args[0] ) {
			$id = absint( $args[1] ?? 0 );
			if ( ! $id ) {
				WP_CLI::error( 'Give the change ID to undo.' );
			}
			$this->rest( 'POST', '/changes/' . $id . '/undo', array( 'force' => ! empty( $assoc['force'] ) ) );
			WP_CLI::success( "Change {$id} undone." );
			return;
		}
		$query = array( 'per_page' => min( 100, max( 1, (int) $assoc['per-page'] ) ) );
		if ( ! empty( $assoc['post'] ) ) {
			$query['object_type'] = 'post';
			$query['object_id']   = absint( $assoc['post'] );
		}
		if ( ! empty( $assoc['source'] ) ) {
			$query['source'] = sanitize_key( $assoc['source'] );
		}
		$data = $this->rest( 'GET', '/changes', $query );
		$rows = array();
		foreach ( (array) ( $data['changes'] ?? $data['items'] ?? array() ) as $c ) {
			$rows[] = array(
				'id'     => $c['id'] ?? '',
				'when'   => $c['created_at'] ?? '',
				'source' => $c['source'] ?? '',
				'object' => ( $c['object_type'] ?? '' ) . ' ' . ( $c['object_id'] ?? '' ),
				'field'  => $c['field'] ?? '',
				'status' => $c['status'] ?? '',
			);
		}
		\WP_CLI\Utils\format_items( $assoc['format'], $rows, array( 'id', 'when', 'source', 'object', 'field', 'status' ) );
	}

	/**
	 * Rebuild the XML sitemaps now.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : regenerate
	 * ---
	 * options:
	 *   - regenerate
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp digispot sitemap regenerate --user=admin
	 *
	 * @param array $args
	 */
	public function sitemap( $args ) {
		$this->require_admin();
		$this->rest( 'POST', '/sitemap/regenerate' );
		WP_CLI::success( 'Sitemaps rebuilt.' );
	}

	/**
	 * List, add or delete redirects.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, add or delete.
	 * ---
	 * options:
	 *   - list
	 *   - add
	 *   - delete
	 * ---
	 *
	 * [<from>]
	 * : For add: the old path (e.g. /old-page). For delete: the redirect ID.
	 *
	 * [<to>]
	 * : For add: where it goes (path or full URL). Leave out with --type=410.
	 *
	 * [--type=<code>]
	 * : For add: 301, 302, 307, 308, 410 or 451.
	 * ---
	 * default: 301
	 * ---
	 *
	 * [--match=<match>]
	 * : For add: exact or regex.
	 * ---
	 * default: exact
	 * ---
	 *
	 * [--limit=<n>]
	 * : For list: how many.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : For list: table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp digispot redirect add /old-offer /offers/ --user=admin
	 *     wp digispot redirect delete 12 --user=admin
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function redirect( $args, $assoc ) {
		$this->require_admin();
		switch ( $args[0] ) {
			case 'add':
				if ( empty( $args[1] ) ) {
					WP_CLI::error( 'Give the old path.' );
				}
				$data = $this->rest(
					'POST',
					'/redirects',
					array(
						'old_url'       => (string) $args[1],
						'new_url'       => (string) ( $args[2] ?? '' ),
						'redirect_type' => (int) $assoc['type'],
						'match_type'    => 'regex' === $assoc['match'] ? 'regex' : 'exact',
					)
				);
				WP_CLI::success( sprintf( 'Redirect added%s.', isset( $data['id'] ) ? ' (ID ' . (int) $data['id'] . ')' : '' ) );
				return;
			case 'delete':
				$id = absint( $args[1] ?? 0 );
				if ( ! $id ) {
					WP_CLI::error( 'Give the redirect ID.' );
				}
				$this->rest( 'DELETE', '/redirects/' . $id );
				WP_CLI::success( "Redirect {$id} deleted." );
				return;
			default:
				$data = $this->rest( 'GET', '/redirects', array( 'limit' => max( 1, (int) $assoc['limit'] ) ) );
				$list = $data['redirects'] ?? array();
				$rows = array();
				foreach ( (array) $list as $r ) {
					$rows[] = array(
						'id'    => $r['id'] ?? '',
						'from'  => $r['path'] ?? $r['sourceUrl'] ?? '',
						'to'    => $r['targetUrl'] ?? '',
						'type'  => $r['type'] ?? '',
						'hits'  => $r['hits'] ?? '',
						'state' => $r['status'] ?? '',
					);
				}
				\WP_CLI\Utils\format_items( $assoc['format'], $rows, array( 'id', 'from', 'to', 'type', 'hits', 'state' ) );
		}
	}

	/**
	 * Import from another SEO plugin, list past imports, or undo one.
	 *
	 * Imports run as one session: `wp digispot import undo <session>` puts
	 * back everything it changed (values edited since are kept unless --force).
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : yoast, rankmath, aioseo, seopress or redirection; or `sources`, `list`, `undo`.
	 *
	 * [<session>]
	 * : For undo: the session ID from `wp digispot import list`.
	 *
	 * [--mode=<mode>]
	 * : keep = never overwrite values already set in Digispot; overwrite = replace them.
	 * ---
	 * default: keep
	 * options:
	 *   - keep
	 *   - overwrite
	 * ---
	 *
	 * [--force]
	 * : For undo: also undo values edited again after the import.
	 *
	 * [--format=<format>]
	 * : For sources and list: table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp digispot import sources --user=admin
	 *     wp digispot import rankmath --mode=keep --user=admin
	 *     wp digispot import list --user=admin
	 *     wp digispot import undo import-5b0c…-… --user=admin
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function import( $args, $assoc ) {
		$this->require_admin();
		$what = sanitize_key( $args[0] );

		if ( 'sources' === $what ) {
			$data = $this->rest( 'GET', '/migration/sources', array( 'fresh' => 1 ) );
			$rows = array();
			foreach ( (array) ( $data['sources'] ?? array() ) as $s ) {
				$rows[] = array(
					'id'        => $s['id'] ?? '',
					'plugin'    => $s['label'] ?? '',
					'active'    => ! empty( $s['active'] ) ? 'yes' : 'no',
					'has_data'  => ! empty( $s['has_data'] ) ? 'yes' : 'no',
					'posts'     => $s['counts']['posts'] ?? 0,
					'redirects' => $s['counts']['redirects'] ?? 0,
				);
			}
			\WP_CLI\Utils\format_items( $assoc['format'], $rows, array( 'id', 'plugin', 'active', 'has_data', 'posts', 'redirects' ) );
			return;
		}

		if ( 'list' === $what ) {
			$data = $this->rest( 'GET', '/migration/sessions' );
			$rows = array();
			foreach ( (array) ( $data['sessions'] ?? array() ) as $s ) {
				$rows[] = array(
					'session' => $s['id'] ?? '',
					'source'  => $s['source'] ?? '',
					'mode'    => $s['mode'] ?? '',
					'started' => $s['started_at'] ?? '',
					'status'  => $s['status'] ?? '',
					'changes' => $s['applied'] ?? $s['counts']['applied'] ?? '',
				);
			}
			\WP_CLI\Utils\format_items( $assoc['format'], $rows, array( 'session', 'source', 'mode', 'started', 'status', 'changes' ) );
			return;
		}

		if ( 'undo' === $what ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/migration/class-migration-session.php';
			$session = (string) ( $args[1] ?? '' );
			if ( ! preg_match( '/' . Digispot_Migration_Session::ID_PATTERN . '/', $session ) ) {
				WP_CLI::error( 'Give the session ID from `wp digispot import list`.' );
			}
			$undone    = 0;
			$conflicts = 0;
			$before    = 0;
			do {
				$res        = $this->rest( 'POST', '/migration/sessions/' . $session . '/undo', array( 'force' => ! empty( $assoc['force'] ), 'before_id' => $before ) );
				$undone    += (int) ( $res['undone'] ?? 0 );
				$conflicts += count( (array) ( $res['conflicts'] ?? array() ) );
				$before     = (int) ( $res['next_before_id'] ?? 0 );
			} while ( empty( $res['done'] ) && $before > 0 );
			if ( $conflicts ) {
				WP_CLI::warning( sprintf( '%d value(s) were edited after the import and were kept. Run again with --force to undo them too.', $conflicts ) );
			}
			WP_CLI::success( sprintf( 'Undid %d change(s) from %s.', $undone, $session ) );
			return;
		}

		$this->run_import( $what, (string) $assoc['mode'] );
	}

	/** One full import run, in the same order as the admin screen. */
	private function run_import( string $source, string $mode ): void {
		$sources = $this->rest( 'GET', '/migration/sources' );
		$found   = null;
		foreach ( (array) ( $sources['sources'] ?? array() ) as $s ) {
			if ( ( $s['id'] ?? '' ) === $source ) {
				$found = $s;
			}
		}
		if ( ! $found ) {
			WP_CLI::error( "Unknown source '{$source}'. See `wp digispot import sources`." );
		}
		if ( empty( $found['has_data'] ) ) {
			WP_CLI::error( sprintf( '%s has no data to import on this site.', $found['label'] ?? $source ) );
		}

		$route = '/migration/' . $source;
		$this->rest( 'POST', $route, array( 'task' => 'start', 'mode' => $mode ) );
		foreach ( array( 'settings', 'postmeta', 'redirects' ) as $task ) {
			if ( ! in_array( $task, (array) ( $found['supports'] ?? array() ), true ) ) {
				continue;
			}
			$after = 0;
			do {
				$res   = $this->rest( 'POST', $route, array( 'task' => $task, 'after_id' => $after, 'limit' => self::IMPORT_BATCH ) );
				$done  = 'settings' === $task || ! empty( $res['done'] ) || (int) ( $res['processed'] ?? 0 ) < self::IMPORT_BATCH;
				$after = (int) ( $res['next_after_id'] ?? 0 );
				WP_CLI::log( sprintf( '%s: %d processed', $task, (int) ( $res['processed'] ?? 0 ) ) );
			} while ( ! $done && $after > 0 );
		}
		$fin = $this->rest( 'POST', $route, array( 'task' => 'finish' ) );
		WP_CLI::success( sprintf( 'Imported from %s. Undo with: wp digispot import undo %s', $found['label'] ?? $source, $fin['session_id'] ?? '' ) );
	}

	/* ---------------------------------------------------------------- helpers */

	private function require_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Run as an administrator, e.g. --user=admin.' );
		}
	}

	/**
	 * Call a Digispot REST route in-process; exits with its message on error.
	 *
	 * @return array
	 */
	private function rest( string $method, string $route, array $params = array() ): array {
		$request = new WP_REST_Request( $method, '/digispot-ai/v1' . $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( $params ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		}
		$response = rest_do_request( $request );
		$data     = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		if ( $response->is_error() || ( is_array( $data ) && isset( $data['success'] ) && false === $data['success'] ) ) {
			$message = is_array( $data ) ? ( $data['message'] ?? $data['error'] ?? '' ) : '';
			if ( is_array( $data ) && ! empty( $data['errors'] ) && is_array( $data['errors'] ) ) {
				$message = implode( ' ', array_filter( array_map( 'strval', array_filter( $data['errors'], 'is_scalar' ) ) ) ) ?: $message;
			}
			WP_CLI::error( '' !== (string) $message ? (string) $message : sprintf( 'Request failed (HTTP %d).', $response->get_status() ) );
		}
		return is_array( $data ) ? $data : array();
	}

	private function audit_row( int $id, array $report ): array {
		$issues   = (array) ( $report['issues'] ?? $report['data']['issues'] ?? array() );
		$critical = 0;
		$warnings = 0;
		$top      = '';
		foreach ( $issues as $issue ) {
			if ( ! empty( $issue['ignored'] ) || 'active' !== ( $issue['status'] ?? 'active' ) ) {
				continue;
			}
			$sev = (string) ( $issue['severity'] ?? '' );
			if ( 'critical' === $sev ) {
				++$critical;
				$top = $top ?: (string) ( $issue['message'] ?? '' );
			} elseif ( 'warning' === $sev ) {
				++$warnings;
			}
		}
		if ( '' === $top ) {
			foreach ( $issues as $issue ) {
				if ( 'warning' === ( $issue['severity'] ?? '' ) ) {
					$top = (string) ( $issue['message'] ?? '' );
					break;
				}
			}
		}
		$score = $report['overall_score'] ?? $report['score'] ?? $report['data']['overall_score'] ?? '';
		return array(
			'id'        => $id,
			'title'     => html_entity_decode( get_the_title( $id ), ENT_QUOTES ),
			'score'     => is_numeric( $score ) ? (int) round( (float) $score ) : '',
			'critical'  => (int) ( $report['critical_issues'] ?? $critical ),
			'warnings'  => (int) ( $report['warning_issues'] ?? $warnings ),
			'top_issue' => mb_substr( $top, 0, 80 ),
		);
	}
}
