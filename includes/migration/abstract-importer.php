<?php
/**
 * Shared base for every SEO-data importer (Yoast, Rank Math, All in One SEO,
 * SEOPress, Redirection).
 *
 * One importer = one class that says where the source plugin keeps its data
 * and how each field maps onto ours. The base owns everything that must behave
 * the same for every source:
 *
 * - batching: keyset pages on the post id (`after_id`), with the 1.0.0
 *   LIMIT/OFFSET path kept for callers that still send `offset`;
 * - the "never overwrite a value already set in Digispot" rule, per field;
 * - per-field counters, skip reasons and a capped error sample, so the UI can
 *   say exactly what came over and what didn't;
 * - one bad post or rule never stops a run (`\Throwable` caught per row);
 * - redirect inserts through Digispot_Redirects_Manager::import_redirect().
 *
 * Source plugin data is only ever read, never changed or deleted.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counters for one import batch (or, merged, for a whole run).
 */
class Digispot_Import_Stats {

	const MAX_ERROR_SAMPLES = 10;

	/** @var array<string, array{written:int, skipped_existing:int, replaced:int}> */
	private $fields = array();

	/** @var array<string, int> reason => count */
	private $skipped = array();

	/** @var array<string, int> label => count */
	private $not_imported = array();

	/** @var array{count:int, sample:array<int, array{id:int, message:string}>} */
	private $errors = array(
		'count'  => 0,
		'sample' => array(),
	);

	public function written( string $field, int $n = 1 ): void {
		$this->field( $field );
		$this->fields[ $field ]['written'] += $n;
	}

	public function skipped_existing( string $field, int $n = 1 ): void {
		$this->field( $field );
		$this->fields[ $field ]['skipped_existing'] += $n;
	}

	/** A Digispot value was replaced (overwrite mode); also counted as written. */
	public function replaced( string $field, int $n = 1 ): void {
		$this->written( $field, $n );
		$this->fields[ $field ]['replaced'] += $n;
	}

	public function skip( string $reason, int $n = 1 ): void {
		$this->skipped[ $reason ] = ( $this->skipped[ $reason ] ?? 0 ) + $n;
	}

	public function not_imported( string $label, int $n = 1 ): void {
		$this->not_imported[ $label ] = ( $this->not_imported[ $label ] ?? 0 ) + $n;
	}

	/** Take back a written/replaced count when the stored value does not match. */
	public function revoke_last( string $field, bool $replaced ): void {
		if ( ! isset( $this->fields[ $field ] ) ) {
			return;
		}
		if ( $this->fields[ $field ]['written'] > 0 ) {
			--$this->fields[ $field ]['written'];
		}
		if ( $replaced && $this->fields[ $field ]['replaced'] > 0 ) {
			--$this->fields[ $field ]['replaced'];
		}
	}

	public function error( int $id, string $message ): void {
		++$this->errors['count'];
		if ( count( $this->errors['sample'] ) < self::MAX_ERROR_SAMPLES ) {
			$this->errors['sample'][] = array(
				'id'      => $id,
				'message' => wp_strip_all_tags( $message ),
			);
		}
	}

	/**
	 * @return array{fields:array, skipped:array, not_imported:array, errors:array}
	 */
	public function to_array(): array {
		return array(
			'fields'       => (object) $this->fields,
			'skipped'      => (object) $this->skipped,
			'not_imported' => (object) $this->not_imported,
			'errors'       => $this->errors,
		);
	}

	/**
	 * Add one batch's stats array into a running total (both plain arrays, as
	 * stored in the progress option).
	 *
	 * @param array $total Running total (may be empty).
	 * @param array $batch A to_array() result (objects allowed).
	 * @return array
	 */
	public static function merge( array $total, array $batch ): array {
		$batch = json_decode( wp_json_encode( $batch ), true );
		$batch = is_array( $batch ) ? $batch : array();
		$out   = array(
			'fields'       => isset( $total['fields'] ) && is_array( $total['fields'] ) ? $total['fields'] : array(),
			'skipped'      => isset( $total['skipped'] ) && is_array( $total['skipped'] ) ? $total['skipped'] : array(),
			'not_imported' => isset( $total['not_imported'] ) && is_array( $total['not_imported'] ) ? $total['not_imported'] : array(),
			'errors'       => isset( $total['errors'] ) && is_array( $total['errors'] ) ? $total['errors'] : array(
				'count'  => 0,
				'sample' => array(),
			),
		);

		foreach ( (array) ( $batch['fields'] ?? array() ) as $field => $counts ) {
			foreach ( array( 'written', 'skipped_existing', 'replaced' ) as $k ) {
				$out['fields'][ $field ][ $k ] = (int) ( $out['fields'][ $field ][ $k ] ?? 0 ) + (int) ( $counts[ $k ] ?? 0 );
			}
		}
		foreach ( array( 'skipped', 'not_imported' ) as $bucket ) {
			foreach ( (array) ( $batch[ $bucket ] ?? array() ) as $key => $n ) {
				$out[ $bucket ][ $key ] = (int) ( $out[ $bucket ][ $key ] ?? 0 ) + (int) $n;
			}
		}
		$out['errors']['count'] = (int) ( $out['errors']['count'] ?? 0 ) + (int) ( $batch['errors']['count'] ?? 0 );
		$sample                 = array_merge( (array) ( $out['errors']['sample'] ?? array() ), (array) ( $batch['errors']['sample'] ?? array() ) );
		$out['errors']['sample'] = array_slice( $sample, 0, self::MAX_ERROR_SAMPLES );

		return $out;
	}

	private function field( string $field ): void {
		if ( ! isset( $this->fields[ $field ] ) ) {
			$this->fields[ $field ] = array(
				'written'          => 0,
				'skipped_existing' => 0,
				'replaced'         => 0,
			);
		}
	}
}

abstract class Digispot_Importer_Base {

	/** Upper bound for one batch, whatever the client asks for. */
	const MAX_LIMIT = 500;

	/** @var array<string, bool> SHOW TABLES results, per request. */
	private static $tables = array();

	/** @var bool Whether this request already suspended the cache purger. */
	private static $purge_suspended = false;

	/** @var int|null Active regex-redirect rows this request; null until first checked. */
	private static $active_regex_count = null;

	/** @var string Import session (change-history batch id) the writes belong to. */
	private $session_id = '';

	/** @var string keep (fill empty Digispot fields only) | overwrite (replace them). */
	private $mode = 'keep';

	/**
	 * Tie this importer's writes to an import session so the run can be
	 * undone as one unit, and choose how it treats values Digispot already has.
	 */
	public function set_session( string $session_id, string $mode = 'keep' ): void {
		$this->session_id = $session_id;
		$this->mode       = 'overwrite' === $mode ? 'overwrite' : 'keep';
	}

	protected function overwrites(): bool {
		return 'overwrite' === $this->mode;
	}

	/** Run $fn with its writes labelled as this import in the SEO change history. */
	private function logged( callable $fn ) {
		return Digispot_Fix_Log_Recorder::run(
			array(
				'source'   => 'import',
				'batch_id' => $this->session_id,
				'note'     => $this->label(),
			),
			$fn
		);
	}

	/**
	 * Whether to write $dst_key: always when empty; when set, only in
	 * overwrite mode and only if the value differs. Records the outcome.
	 *
	 * @param mixed $current Current Digispot value.
	 * @param mixed $incoming Value about to be written.
	 */
	private function claim( $current, $incoming, string $field, Digispot_Import_Stats $stats ): bool {
		if ( ! $current ) {
			$stats->written( $field );
			return true;
		}
		if ( ! $this->overwrites() || (string) $current === (string) $incoming ) {
			$stats->skipped_existing( $field );
			return false;
		}
		$stats->replaced( $field );
		return true;
	}

	/**
	 * Suspend page-cache purging for the rest of this request. An import run
	 * writes `_digispot_*` post meta on every row of every batch; purging per
	 * row (or even once per batch, since a batch alone can be over the
	 * bulk-purge threshold) would mean many page-cache flushes over a run of
	 * hundreds of posts. Only the REST `finish` task purges once, for the
	 * whole run. Resuming is deferred to a late `shutdown` callback so the
	 * purger's own end-of-request queue flush (`shutdown`@5) still sees the
	 * suspension for *this* batch.
	 */
	protected static function suspend_cache_purge_for_batch(): void {
		if ( self::$purge_suspended || ! class_exists( 'Digispot_Cache_Purger' ) ) {
			return;
		}
		self::$purge_suspended = true;
		Digispot_Cache_Purger::suspend();
		add_action( 'shutdown', array( 'Digispot_Cache_Purger', 'resume' ), 20 );
	}

	// ------------------------------------------------------------------
	// Identity.
	// ------------------------------------------------------------------

	/** Source id: yoast | rankmath | aioseo | seopress | redirection. */
	abstract public function id(): string;

	/** Display name, matching digispot_other_seo_plugin_active()'s names. */
	abstract public function label(): string;

	/** @return string[] Plugin basenames (free + pro variants). */
	abstract public function plugin_files(): array;

	/** Constant the source plugin defines while loaded ('' if none). */
	public function active_constant(): string {
		return '';
	}

	/** @return string[] Subset of settings | postmeta | redirects. */
	public function supports(): array {
		return array( 'settings', 'postmeta', 'redirects' );
	}

	/** Short note when the source's data is only partly readable, else ''. */
	public function source_note(): string {
		return '';
	}

	// ------------------------------------------------------------------
	// Detection (by stored data, so a deactivated plugin is still importable).
	// ------------------------------------------------------------------

	/** Posts carrying at least one field this importer takes. */
	public function count_posts(): int {
		global $wpdb;
		$condition = $this->source_meta_condition();
		if ( '' === $condition ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- condition is built from literal meta keys via esc_sql().
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE {$condition}" );
	}

	/**
	 * @return array{importable:int, total:int}
	 */
	public function count_redirects(): array {
		return array(
			'importable' => 0,
			'total'      => 0,
		);
	}

	/**
	 * Only settings we actually import count: a home-title template or a
	 * separator is written by every SEO plugin on install and would make an
	 * unused plugin look like it holds data.
	 */
	public function has_settings(): bool {
		$values = $this->settings_values();
		foreach ( array( 'meta_description', 'google_verification' ) as $key ) {
			if ( isset( $values[ $key ] ) && is_string( $values[ $key ] ) && '' !== trim( $values[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	public function has_data(): bool {
		$redirects = $this->count_redirects();
		return $this->count_posts() > 0 || $redirects['total'] > 0 || $this->has_settings();
	}

	public function is_active(): bool {
		$constant = $this->active_constant();
		if ( '' !== $constant && defined( $constant ) ) {
			return true;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( $this->plugin_files() as $file ) {
			if ( is_plugin_active( $file ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cheap signature of the source's importable data, compared with the one
	 * saved when an import finished to tell the owner their old plugin's data
	 * changed since. Post meta: row count + checksum of the values (one
	 * aggregate query on the meta_key index); redirects and settings: counts
	 * and values. Importers with their own tables override post_fingerprint().
	 */
	public function fingerprint(): string {
		$redirects = in_array( 'redirects', $this->supports(), true ) ? $this->count_redirects() : array();
		return md5(
			wp_json_encode(
				array(
					in_array( 'postmeta', $this->supports(), true ) ? $this->post_fingerprint() : '',
					$redirects,
					in_array( 'settings', $this->supports(), true ) ? $this->settings_values() : array(),
				)
			)
		);
	}

	protected function post_fingerprint(): string {
		global $wpdb;
		$condition = $this->source_meta_condition();
		if ( '' === $condition ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- condition is built from literal meta keys via esc_sql().
		$row = $wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(SUM(CRC32(meta_value)), 0) AS c FROM {$wpdb->postmeta} WHERE {$condition}", ARRAY_A );
		return is_array( $row ) ? $row['n'] . ':' . $row['c'] : '';
	}

	/**
	 * Counts in the shape GET /migration/{source}/stats has returned since 1.0.0.
	 *
	 * @return array{posts:int, redirects:int}
	 */
	public function counts(): array {
		$redirects = $this->count_redirects();
		return array(
			'posts'     => $this->count_posts(),
			'redirects' => (int) $redirects['total'],
		);
	}

	// ------------------------------------------------------------------
	// Settings.
	// ------------------------------------------------------------------

	/**
	 * Raw site-wide values from the source plugin. Recognised keys:
	 * meta_description, google_verification, home_title, home_description,
	 * separator. Missing keys mean "not present".
	 *
	 * @return array<string, string>
	 */
	protected function settings_values(): array {
		return array();
	}

	public function import_settings(): array {
		return $this->logged(
			function () {
				return $this->fill_site_settings( $this->settings_values() );
			}
		);
	}

	/**
	 * Apply source settings, filling only what is empty in Digispot:
	 * 1. site-wide fallback description (site settings table),
	 * 2. Google site verification.
	 * The home title is never written to the site-settings table: there it
	 * is the fallback <title> for every untitled page.
	 *
	 * @param array<string, string> $values
	 */
	protected function fill_site_settings( array $values ): array {
		global $wpdb;
		$stats = new Digispot_Import_Stats();

		// 1. Site-wide description in the table the head output reads.
		$description = isset( $values['meta_description'] ) ? $this->materialize( (string) $values['meta_description'] ) : '';
		$description = is_string( $description ) ? sanitize_textarea_field( $description ) : '';
		if ( '' !== $description && self::table_exists( $wpdb->prefix . 'digispot_site_settings' ) ) {
			$table = $wpdb->prefix . 'digispot_site_settings';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, meta_description FROM %i ORDER BY id DESC LIMIT 1', $table ) );
			if ( ! $row ) {
				// Same default row create_site_settings_table() inserts.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->insert(
					$table,
					array(
						'meta_description'              => '',
						'social_media_platforms'        => '',
						'site_level_schema'             => '',
						'llms_txt_enabled'              => 1,
						'llms_txt_include_all_posts'    => 1,
						'llms_txt_include_custom_types' => 1,
					)
				);
				$row = (object) array(
					'id'               => (int) $wpdb->insert_id,
					'meta_description' => '',
				);
			}
			$before = (string) $row->meta_description;
			if ( $this->claim( trim( $before ), $description, 'site_description', $stats ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( false !== $wpdb->update( $table, array( 'meta_description' => $description ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) ) ) {
					wp_cache_delete( 'digispot_ai_site_settings', 'options' );
					// A table row, not an option or meta: recorded explicitly.
					Digispot_Fix_Log_Recorder::record( 'option', 0, Digispot_Fix_Log::SITE_DESCRIPTION, '' === $before ? 'add' : 'update', $before, $description );
				}
			}
		}

		// The home title/description option keys 1.0.0 wrote are read by
		// nothing, so they are no longer written (values already there stay).
		// The home description reaches the site through step 1; the home
		// title is reported as not imported below.

		// 2. Google site verification.
		$code = self::verification_code( (string) ( $values['google_verification'] ?? '' ) );
		if ( '' !== $code ) {
			if ( $this->claim( (string) get_option( 'digispot_google_site_verification', '' ), $code, 'google_verification', $stats ) ) {
				update_option( 'digispot_google_site_verification', $code );
			}
		}

		// Values with no Digispot home yet: say so instead of pretending.
		if ( ! empty( $values['home_title'] ) ) {
			$stats->not_imported( 'home_title' );
		}
		if ( ! empty( $values['separator'] ) ) {
			$stats->not_imported( 'separator' );
		}

		return array(
			'success'   => true,
			'message'   => 'Settings migrated successfully',
			'processed' => 1,
			'stats'     => $stats->to_array(),
		);
	}

	/**
	 * Accept a bare code or a pasted <meta … content="…"> tag.
	 */
	public static function verification_code( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( preg_match( '/content\s*=\s*["\']([^"\']+)["\']/i', $raw, $m ) ) {
			$raw = trim( $m[1] );
		}
		return preg_match( '/^[A-Za-z0-9_-]{10,100}$/', $raw ) ? $raw : '';
	}

	// ------------------------------------------------------------------
	// Post meta.
	// ------------------------------------------------------------------

	/**
	 * SQL condition over wp_postmeta selecting the source keys this importer
	 * takes ('' when the source doesn't use post meta).
	 */
	protected function source_meta_condition(): string {
		return '';
	}

	/**
	 * @return int[] Post ids with importable data, id > $after_id, ascending.
	 */
	protected function post_ids_after( int $after_id, int $limit ): array {
		global $wpdb;
		$condition = $this->source_meta_condition();
		if ( '' === $condition ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- condition is built from literal meta keys via esc_sql(); values are bound.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE {$condition} AND post_id > %d ORDER BY post_id ASC LIMIT %d", $after_id, $limit ) ) );
	}

	/**
	 * Legacy LIMIT/OFFSET page (1.0.0 clients send `offset`).
	 *
	 * @return int[]
	 */
	protected function post_ids_offset( int $offset, int $limit ): array {
		global $wpdb;
		$condition = $this->source_meta_condition();
		if ( '' === $condition ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- condition is built from literal meta keys via esc_sql(); values are bound.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE {$condition} ORDER BY post_id ASC LIMIT %d OFFSET %d", $limit, $offset ) ) );
	}

	/**
	 * Hook for importers that read a whole batch in one query (AIOSEO).
	 *
	 * @param int[] $post_ids
	 */
	protected function prime_batch( array $post_ids ): void {
	}

	abstract protected function import_single_post( int $post_id, Digispot_Import_Stats $stats ): void;

	/**
	 * Import one batch of posts.
	 *
	 * `processed` keeps its 1.0.0 meaning (rows consumed, including ones that
	 * had nothing to write) so the legacy client loop still terminates.
	 */
	public function import_postmeta( int $limit, int $after_id = 0, int $offset = 0 ): array {
		return $this->logged(
			function () use ( $limit, $after_id, $offset ) {
				return $this->import_postmeta_batch( $limit, $after_id, $offset );
			}
		);
	}

	/** import_postmeta() body; the wrapper labels its writes as an import in the change history. */
	private function import_postmeta_batch( int $limit, int $after_id, int $offset ): array {
		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );
		$stats = new Digispot_Import_Stats();

		$legacy = $offset > 0 && 0 === $after_id;
		$ids    = $legacy ? $this->post_ids_offset( $offset, $limit ) : $this->post_ids_after( max( 0, $after_id ), $limit );

		if ( empty( $ids ) ) {
			return array(
				'success'       => true,
				'processed'     => 0,
				'message'       => 'No more posts to process',
				'next_after_id' => $after_id,
				'done'          => true,
				'stats'         => $stats->to_array(),
			);
		}

		update_meta_cache( 'post', $ids );
		$this->prime_batch( $ids );
		self::suspend_cache_purge_for_batch();

		$processed = 0;
		foreach ( $ids as $post_id ) {
			try {
				$this->import_single_post( (int) $post_id, $stats );
			} catch ( \Throwable $e ) {
				$stats->error( (int) $post_id, $e->getMessage() );
				if ( class_exists( 'Digispot_Logger' ) ) {
					Digispot_Logger::warning(
						'Import skipped a post',
						array(
							'source'  => $this->id(),
							'post_id' => (int) $post_id,
							'error'   => $e->getMessage(),
						)
					);
				}
			}
			++$processed;
		}

		return array(
			'success'       => true,
			'processed'     => $processed,
			'message'       => "Processed {$processed} posts",
			'next_after_id' => (int) end( $ids ),
			'done'          => count( $ids ) < $limit,
			'stats'         => $stats->to_array(),
		);
	}

	/**
	 * Write one text / textarea / url value unless Digispot already has one.
	 *
	 * @param mixed  $value Source value.
	 * @param string $kind  text | textarea | url.
	 */
	protected function write_meta( int $post_id, string $dst_key, $value, Digispot_Import_Stats $stats, string $kind = 'text' ): void {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
			return;
		}
		$field   = self::field_name( $dst_key );
		$current = get_post_meta( $post_id, $dst_key, true );
		if ( $current && ! $this->overwrites() ) {
			$stats->skipped_existing( $field );
			return;
		}

		$value = (string) $value;
		if ( 'url' === $kind ) {
			// URLs never go through variable conversion: the unknown-token
			// cleanup would eat percent-encoded spans ('%20image%2024').
			$value = trim( $value );
			if ( str_starts_with( $value, '/' ) && ! str_starts_with( $value, '//' ) ) {
				// Site-relative canonical/image: store it absolute so the tag
				// is unambiguous wherever it's printed.
				$value = home_url( $value );
			}
			$clean = esc_url_raw( $value );
		} elseif ( 'textarea' === $kind ) {
			$clean = sanitize_textarea_field( (string) $this->materialize( $value, $post_id ) );
		} else {
			$clean = sanitize_text_field( (string) $this->materialize( $value, $post_id ) );
		}
		if ( '' === $clean || ! $this->claim( $current, $clean, $field, $stats ) ) {
			return;
		}
		$this->persist_meta( $post_id, $dst_key, $clean, $field, $stats, (bool) $current && $this->overwrites() );
	}

	/**
	 * Write slashed meta and count it only when the value reads back the same.
	 * update_post_meta() unslashes, and the schema sanitizer drops invalid JSON.
	 */
	protected function persist_meta( int $post_id, string $key, $clean, string $field, Digispot_Import_Stats $stats, bool $replaced ): bool {
		update_post_meta( $post_id, $key, wp_slash( $clean ) );
		$stored = get_post_meta( $post_id, $key, true );
		$same   = is_scalar( $clean ) ? (string) $stored === (string) $clean : maybe_serialize( $stored ) === maybe_serialize( $clean );
		if ( $same ) {
			return true;
		}
		$stats->revoke_last( $field, $replaced );
		$stats->error( $post_id, sprintf( /* translators: %s: field name */ __( '%s could not be stored.', 'digispot-ai' ), $field ) );
		return false;
	}

	/**
	 * First keyword → focus keyword, the rest → secondary keywords (JSON).
	 * Skipped as a whole when a focus keyword is already set.
	 *
	 * @param string[] $keywords
	 */
	protected function write_keywords( int $post_id, array $keywords, Digispot_Import_Stats $stats ): void {
		$clean = array();
		foreach ( $keywords as $kw ) {
			if ( ! is_scalar( $kw ) ) {
				continue;
			}
			$kw = sanitize_text_field( (string) $this->materialize( trim( (string) $kw ), $post_id ) );
			if ( '' !== $kw && ! in_array( $kw, $clean, true ) ) {
				$clean[] = $kw;
			}
		}
		if ( empty( $clean ) ) {
			return;
		}
		$focus = array_shift( $clean );
		if ( $this->claim( get_post_meta( $post_id, '_digispot_focus_keyword', true ), $focus, 'focus_keyword', $stats ) ) {
			$this->persist_meta( $post_id, '_digispot_focus_keyword', $focus, 'focus_keyword', $stats, (bool) get_post_meta( $post_id, '_digispot_focus_keyword', true ) );
		} elseif ( ! $this->overwrites() ) {
			// Keep mode: the keyword set is the user's as a whole.
			return;
		}

		if ( ! empty( $clean ) ) {
			$secondary = wp_json_encode( array_values( $clean ) );
			if ( $this->claim( get_post_meta( $post_id, '_digispot_secondary_keywords', true ), $secondary, 'secondary_keywords', $stats ) ) {
				$this->persist_meta( $post_id, '_digispot_secondary_keywords', $secondary, 'secondary_keywords', $stats, (bool) get_post_meta( $post_id, '_digispot_secondary_keywords', true ) );
			}
		}
	}

	/**
	 * @param string[] $directives e.g. ['noindex','nofollow'].
	 */
	protected function write_robots( int $post_id, array $directives, Digispot_Import_Stats $stats ): void {
		$directives = array_values( array_filter( array_map( 'trim', array_map( 'strval', $directives ) ) ) );
		if ( empty( $directives ) ) {
			return;
		}
		$robots = sanitize_text_field( implode( ',', $directives ) );
		if ( $this->claim( get_post_meta( $post_id, '_digispot_meta_robots', true ), $robots, 'meta_robots', $stats ) ) {
			$this->persist_meta( $post_id, '_digispot_meta_robots', $robots, 'meta_robots', $stats, (bool) get_post_meta( $post_id, '_digispot_meta_robots', true ) );
		}
	}

	/**
	 * Primary term (e.g. primary category) → `_digispot_primary_{taxonomy}`,
	 * only when the term is still assigned to the post.
	 */
	protected function write_primary_term( int $post_id, string $taxonomy, $term_id, Digispot_Import_Stats $stats ): void {
		$term_id = absint( $term_id );
		if ( $term_id <= 0 || ! class_exists( 'Digispot_Primary_Term' ) || ! taxonomy_exists( $taxonomy ) || ! has_term( $term_id, $taxonomy, $post_id ) ) {
			return;
		}
		$key = Digispot_Primary_Term::meta_key( $taxonomy );
		if ( $this->claim( max( 0, (int) get_post_meta( $post_id, $key, true ) ), $term_id, 'primary_term', $stats ) ) {
			update_post_meta( $post_id, $key, wp_slash( $term_id ) );
		}
	}

	/**
	 * @param array<int, array> $graphs Decoded JSON-LD objects.
	 */
	protected function write_schema( int $post_id, array $graphs, Digispot_Import_Stats $stats ): void {
		$graphs = array_values( array_filter( $graphs, 'is_array' ) );
		if ( empty( $graphs ) ) {
			return;
		}
		// The renderer reads this meta only while the page has no row in the
		// page-schemas table (the live store); a page with its own Digispot
		// schema keeps it, and imported markup would never be shown.
		// Even in overwrite mode: the page's own schema row would still win.
		if ( self::has_page_schema_row( $post_id ) ) {
			$stats->skipped_existing( 'schema_markup' );
			return;
		}
		$payload = wp_json_encode( 1 === count( $graphs ) ? $graphs[0] : array( '@graph' => $graphs ) );
		if ( $this->claim( get_post_meta( $post_id, '_digispot_schema_markup', true ), $payload, 'schema_markup', $stats ) ) {
			$this->persist_meta( $post_id, '_digispot_schema_markup', $payload, 'schema_markup', $stats, (bool) get_post_meta( $post_id, '_digispot_schema_markup', true ) );
		}
	}

	// ------------------------------------------------------------------
	// Template variables.
	// ------------------------------------------------------------------

	/** Character sequence that marks a value as holding tokens ('' = never). */
	protected function token_marker(): string {
		return '';
	}

	/**
	 * @return array<string, string> token => value for this post.
	 */
	protected function variable_map( int $post_id ): array {
		return array();
	}

	/** Regex for leftover tokens to drop ('' = drop nothing). */
	protected function unknown_token_pattern(): string {
		return '';
	}

	/**
	 * Replace the source plugin's template tokens with static text. Digispot
	 * has no template engine yet, so a token left in place would render
	 * literally on the front end.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	protected function materialize( $value, int $post_id = 0 ) {
		$marker = $this->token_marker();
		if ( ! is_string( $value ) || '' === $marker || false === strpos( $value, $marker ) ) {
			return $value;
		}
		$value   = strtr( $value, $this->variable_map( $post_id ) );
		$pattern = $this->unknown_token_pattern();
		if ( '' !== $pattern ) {
			$value = (string) preg_replace( $pattern, '', $value );
		}
		return trim( (string) preg_replace( '/\s{2,}/', ' ', trim( $value ) ), " \t-|" );
	}

	/**
	 * Collapse whitespace and strip separators left dangling at either end
	 * once tokens were removed ("Title | " when the site name is empty).
	 * The separator may be multibyte ('•', '—'), so it's trimmed as a string.
	 */
	protected static function trim_separators( string $value, string $sep = '-' ): string {
		$value   = trim( (string) preg_replace( '/\s{2,}/', ' ', trim( $value ) ) );
		$edge    = '(?:\s|-|\|' . ( '' !== $sep ? '|' . preg_quote( $sep, '/' ) : '' ) . ')+';
		$trimmed = preg_replace( '/^' . $edge . '|' . $edge . '$/u', '', $value );
		// Invalid UTF-8 makes a /u pattern fail (null): never lose the value over it.
		return null === $trimmed ? trim( $value, " \t-|" ) : $trimmed;
	}

	// ------------------------------------------------------------------
	// Redirects.
	// ------------------------------------------------------------------

	/**
	 * One page of source redirect rules. Each entry is one source row:
	 * [ 'cursor' => int, 'items' => [ [ 'old_url', 'new_url', 'type',
	 * 'regex' => bool, 'hits' => int, 'enabled' => bool, 'reason' => ?string ] ] ].
	 * A row with no items is malformed; it is still consumed.
	 *
	 * @return array<int, array{cursor:int, items:array}>
	 */
	protected function redirect_rows( int $after_id, int $offset, int $limit ): array {
		return array();
	}

	public function import_redirects( int $limit, int $after_id = 0, int $offset = 0 ): array {
		return $this->logged(
			function () use ( $limit, $after_id, $offset ) {
				return $this->import_redirects_batch( $limit, $after_id, $offset );
			}
		);
	}

	/** import_redirects() body; each inserted rule is recorded so the import can remove it again. */
	private function import_redirects_batch( int $limit, int $after_id, int $offset ): array {
		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );
		$stats = new Digispot_Import_Stats();

		$legacy = $offset > 0 && 0 === $after_id;
		$rows   = $this->redirect_rows( $legacy ? 0 : max( 0, $after_id ), $legacy ? $offset : 0, $limit );

		if ( empty( $rows ) ) {
			return array(
				'success'       => true,
				'processed'     => 0,
				'message'       => 'No more redirects to process',
				'next_after_id' => $after_id,
				'done'          => true,
				'stats'         => $stats->to_array(),
			);
		}

		self::suspend_cache_purge_for_batch();

		$processed = 0;
		$cursor    = $after_id;
		foreach ( $rows as $row ) {
			$cursor = (int) $row['cursor'];
			++$processed;
			if ( empty( $row['items'] ) ) {
				$stats->skip( 'invalid' );
				continue;
			}
			foreach ( $row['items'] as $item ) {
				try {
					$this->import_redirect_row( $item, $stats );
				} catch ( \Throwable $e ) {
					$stats->error( $cursor, $e->getMessage() );
				}
			}
		}

		return array(
			'success'       => true,
			'processed'     => $processed,
			'message'       => "Processed {$processed} redirect rules",
			'next_after_id' => $cursor,
			'done'          => count( $rows ) < $limit,
			'stats'         => $stats->to_array(),
		);
	}

	protected function import_redirect_row( array $item, Digispot_Import_Stats $stats ): void {
		if ( empty( $item['enabled'] ) ) {
			$stats->skip( 'disabled' );
			return;
		}
		if ( ! empty( $item['reason'] ) ) {
			$stats->skip( (string) $item['reason'] );
			return;
		}

		// A site that ran an import before this build's redirect-pattern fixes
		// may already have a row stored in the exact form 1.0.0 (or an earlier
		// 1.0.1_dev build) used for this same source rule — which can differ
		// from the value this build now computes (see each importer's
		// legacy_old_url()/comment). Re-running the import must never insert
		// a second, duplicate row alongside it; the existing row is left as is.
		$legacy_old_url = isset( $item['legacy_old_url'] ) ? (string) $item['legacy_old_url'] : (string) ( $item['old_url'] ?? '' );
		if ( '' !== $legacy_old_url && self::redirect_row_exists( $legacy_old_url ) ) {
			$stats->skipped_existing( 'redirects' );
			return;
		}

		if ( ! class_exists( 'Digispot_Redirects_Manager' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/redirects-management.php';
		}

		$is_regex = ! empty( $item['regex'] );
		// The redirect engine only ever evaluates the first REGEX_MAX_RULES
		// active regex rows (ReDoS guard, id order); a regex row imported past
		// that cap would sit in the table but never fire. Importing it anyway
		// would silently misrepresent the import as complete.
		if ( $is_regex && ! self::regex_capacity_available() ) {
			$stats->skip( 'regex_limit' );
			return;
		}

		$manager = new Digispot_Redirects_Manager();
		$old_url = (string) ( $item['old_url'] ?? '' );
		$result  = $manager->import_redirect(
			$is_regex ? self::whole_path_regex( $old_url ) : $old_url,
			(string) ( $item['new_url'] ?? '' ),
			(int) ( $item['type'] ?? 301 ),
			$is_regex ? 'regex' : 'exact',
			(int) ( $item['hits'] ?? 0 )
		);
		if ( 'inserted' === $result ) {
			global $wpdb;
			$stats->written( 'redirects' );
			// Existing redirects are never replaced, so an import only ever adds rows.
			Digispot_Fix_Log_Recorder::record(
				'redirect',
				(int) $wpdb->insert_id,
				'@redirect',
				'add',
				null,
				array(
					'source' => $old_url,
					'target' => (string) ( $item['new_url'] ?? '' ),
					'type'   => (int) ( $item['type'] ?? 301 ),
				)
			);
			if ( $is_regex ) {
				++self::$active_regex_count;
			}
		} elseif ( 'exists' === $result ) {
			$stats->skipped_existing( 'redirects' );
		} else {
			$stats->skip( 'invalid' );
		}
	}

	/**
	 * Whether another active regex redirect can still be imported without
	 * exceeding Digispot_Redirects_Manager::REGEX_MAX_RULES (memoised for the
	 * request, incremented as this run inserts more).
	 */
	private static function regex_capacity_available(): bool {
		if ( null === self::$active_regex_count ) {
			global $wpdb;
			$table                     = $wpdb->prefix . 'digispot_redirects';
			self::$active_regex_count = self::table_exists( $table )
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'active' AND match_type = 'regex'" )
				: 0;
		}
		return self::$active_regex_count < Digispot_Redirects_Manager::REGEX_MAX_RULES;
	}

	/**
	 * Whether a redirect with this exact old_url is already stored, checked
	 * directly against the table (Digispot_Redirects_Manager's own table
	 * property isn't exposed) so import_redirect_row() can dedupe against a
	 * legacy-form value before it ever builds the new-form one.
	 */
	private static function redirect_row_exists( string $old_url ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'digispot_redirects';
		if ( ! self::table_exists( $table ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE old_url = %s", $old_url ) );
	}

	/**
	 * Digispot's matcher substitutes the target for the matched part of the
	 * path only, so a pattern that doesn't cover the whole path would keep
	 * the unmatched rest ('/summer-2026' → '/offers/-2026'). Source plugins
	 * redirect to the target itself, so imported patterns must span the
	 * whole path. Back-references keep their numbers (non-capturing group).
	 */
	public static function whole_path_regex( string $pattern ): string {
		$starts = str_starts_with( $pattern, '^' );
		$ends   = str_ends_with( $pattern, '$' ) && ! str_ends_with( $pattern, '\\$' );
		if ( '' === $pattern || ( $starts && $ends ) ) {
			return $pattern;
		}
		return '^.*?(?:' . $pattern . ').*$';
	}

	private static function has_page_schema_row( int $post_id ): bool {
		if ( ! class_exists( 'Digispot_Page_Schema_Manager' ) ) {
			$file = DIGISPOT_AI_PLUGIN_DIR . 'includes/page-schema/class-page-schema-manager.php';
			if ( ! file_exists( $file ) ) {
				return false;
			}
			require_once $file;
		}
		return null !== Digispot_Page_Schema_Manager::get_page_schema( $post_id );
	}

	/** Whether Digispot's redirect engine serves this status code. */
	protected static function served_code( int $code ): bool {
		if ( ! class_exists( 'Digispot_Redirects_Manager' ) ) {
			require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/redirects-management.php';
		}
		return in_array( $code, array_merge( Digispot_Redirects_Manager::LOCATION_CODES, Digispot_Redirects_Manager::NO_LOCATION_CODES ), true );
	}

	/**
	 * Regexes authored against a slash-stripped URI ('^old/(.*)') must be
	 * anchored on the leading-slash path Digispot matches against.
	 */
	protected static function anchor_regex( string $pattern ): string {
		if ( str_starts_with( $pattern, '^' ) && ! str_starts_with( $pattern, '^/' ) ) {
			return '^/' . ltrim( substr( $pattern, 1 ), '/' );
		}
		return $pattern;
	}

	/**
	 * Normalize a stored source into the path form the runtime matcher
	 * compares against: leading slash, no trailing slash, no host/query.
	 */
	public static function normalize_path( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '/';
		}
		if ( preg_match( '#^https?://#i', $url ) ) {
			$url = (string) wp_parse_url( $url, PHP_URL_PATH );
		}
		$url = '/' . ltrim( $url, '/' );
		$url = rtrim( $url, '/' );
		return '' === $url ? '/' : $url;
	}

	// ------------------------------------------------------------------
	// Helpers.
	// ------------------------------------------------------------------

	protected static function table_exists( string $table ): bool {
		global $wpdb;
		if ( ! array_key_exists( $table, self::$tables ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::$tables[ $table ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		return self::$tables[ $table ];
	}

	/** Forget memoised SHOW TABLES answers (tests drop/create tables). */
	public static function reset_table_cache(): void {
		self::$tables = array();
	}

	/**
	 * @param string[] $keys Literal meta keys.
	 */
	protected static function meta_in( array $keys ): string {
		return "meta_key IN ('" . implode( "','", array_map( 'esc_sql', $keys ) ) . "') AND meta_value <> ''";
	}

	private static function field_name( string $meta_key ): string {
		return str_starts_with( $meta_key, '_digispot_' ) ? substr( $meta_key, 10 ) : $meta_key;
	}

	// ------------------------------------------------------------------
	// Static entry points kept from 1.0.0 (Yoast / Rank Math callers).
	// ------------------------------------------------------------------

	public static function migrate_settings() {
		return ( new static() )->import_settings();
	}

	public static function migrate_postmeta( $offset = 0, $limit = 50 ) {
		return ( new static() )->import_postmeta( (int) $limit, 0, (int) $offset );
	}

	public static function migrate_redirects( $offset = 0, $limit = 50 ) {
		return ( new static() )->import_redirects( (int) $limit, 0, (int) $offset );
	}

	/**
	 * @return array{posts:int, redirects:int}
	 */
	public static function get_stats() {
		return ( new static() )->counts();
	}
}
