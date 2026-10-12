<?php
/**
 * Builder registry.
 *
 * The single place that decides which Digispot_Builder_Adapter owns a post
 * (for_post()) or the current request (current_editor()). Replaces the
 * inline builder-detection switches that used to live in
 * Digispot_Audit_Source, Digispot_Fix_Executor and the sitemap generator.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interface-builder-adapter.php';
require_once __DIR__ . '/class-builder-adapter-base.php';
require_once __DIR__ . '/class-builder-adapter-core.php';
require_once __DIR__ . '/class-builder-adapter-elementor.php';
require_once __DIR__ . '/class-builder-adapter-beaver.php';
require_once __DIR__ . '/class-builder-adapter-readonly.php';

class Digispot_Builder_Registry {

	/** @var Digispot_Builder_Registry|null */
	private static $instance = null;

	/** @var Digispot_Builder_Adapter[]|null */
	private $adapters = null;

	/** @var array<int,Digispot_Builder_Adapter> post_id => adapter, per-request memo. */
	private $memo = array();

	/**
	 * @return Digispot_Builder_Registry
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Every known adapter, in ownership-check order: real builders first
	 * (elementor, beaver-builder once added, bricks, divi, wpbakery,
	 * siteorigin), core always last so it only wins when nothing else claims
	 * the post.
	 *
	 * @return Digispot_Builder_Adapter[]
	 */
	public function all(): array {
		if ( null === $this->adapters ) {
			$adapters = array(
				new Digispot_Builder_Adapter_Elementor(),
				new Digispot_Builder_Adapter_Beaver(),
				new Digispot_Builder_Adapter_Readonly( 'bricks' ),
				new Digispot_Builder_Adapter_Readonly( 'divi' ),
				new Digispot_Builder_Adapter_Readonly( 'wpbakery' ),
				new Digispot_Builder_Adapter_Readonly( 'siteorigin' ),
				new Digispot_Builder_Adapter_Core(),
			);

			/**
			 * Filter the full adapter list. Order matters — for_post() returns
			 * the first adapter whose owns_post() is true, so a new adapter
			 * belongs before 'core'.
			 *
			 * @param Digispot_Builder_Adapter[] $adapters
			 */
			$this->adapters = apply_filters( 'digispot_builder_adapters', $adapters );
		}
		return $this->adapters;
	}

	/**
	 * @param string $id
	 * @return Digispot_Builder_Adapter|null
	 */
	public function get( string $id ) {
		foreach ( $this->all() as $adapter ) {
			if ( $adapter->id() === $id ) {
				return $adapter;
			}
		}
		return null;
	}

	/**
	 * The adapter that owns a post — first owns_post() match, core as the
	 * guaranteed fallback. Memoised per request per post id.
	 *
	 * @param WP_Post|int $post_or_id
	 * @return Digispot_Builder_Adapter
	 */
	public function for_post( $post_or_id ): Digispot_Builder_Adapter {
		$post_id = $post_or_id instanceof WP_Post ? $post_or_id->ID : (int) $post_or_id;

		if ( isset( $this->memo[ $post_id ] ) ) {
			return $this->memo[ $post_id ];
		}

		$post = $post_or_id instanceof WP_Post ? $post_or_id : get_post( $post_id );
		if ( ! $post ) {
			return $this->memo[ $post_id ] = $this->get( 'core' );
		}

		foreach ( $this->all() as $adapter ) {
			try {
				if ( $adapter->owns_post( $post ) ) {
					return $this->memo[ $post_id ] = $adapter;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}

		return $this->memo[ $post_id ] = $this->get( 'core' );
	}

	/**
	 * The adapter whose own editor the CURRENT request is in, or null when
	 * this isn't a builder-editor request (e.g. WP-CLI, a REST call, a
	 * Gutenberg/Classic screen).
	 *
	 * @return Digispot_Builder_Adapter|null
	 */
	public function current_editor() {
		foreach ( $this->all() as $adapter ) {
			if ( 'core' === $adapter->id() ) {
				continue;
			}
			try {
				if ( $adapter->is_editor_request() ) {
					return $adapter;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return null;
	}

	/**
	 * Single source of truth for "is this a builder post, and which one" —
	 * same contract Digispot_Audit_Source::builder_for() had pre-adapters.
	 *
	 * @param WP_Post|null $post
	 * @return string 'elementor' | 'beaver-builder' | 'bricks' | 'divi' | 'wpbakery' | 'siteorigin' | '' (not a builder post / core).
	 */
	public static function builder_for( $post ): string {
		if ( ! $post ) {
			return '';
		}
		$adapter = self::instance()->for_post( $post );
		return 'core' === $adapter->id() ? '' : $adapter->id();
	}

	/**
	 * Called right after a successful, non-dry-run write: let the adapter
	 * clear its own builder-specific cache, then run the shared page-cache
	 * purge. Neither step can turn an applied fix into a failure.
	 *
	 * @param Digispot_Builder_Adapter $adapter
	 * @param int                      $post_id
	 * @return void
	 */
	public function write_and_purge( Digispot_Builder_Adapter $adapter, int $post_id ): void {
		try {
			$adapter->after_write( $post_id );
		} catch ( \Throwable $e ) {
			// A builder-cache-clear failure must never break the write itself.
		}

		try {
			if ( ! class_exists( 'Digispot_Cache_Purger' ) ) {
				require_once dirname( __DIR__ ) . '/compat/class-cache-purger.php';
			}
			Digispot_Cache_Purger::purge_post( $post_id );
		} catch ( \Throwable $e ) {
			// Same rationale as Digispot_Fix_Executor::execute_plan()'s own catch.
		}
	}
}
