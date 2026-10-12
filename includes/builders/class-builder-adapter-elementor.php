<?php
/**
 * Elementor adapter.
 *
 * Owns any post whose `_elementor_edit_mode` meta is 'builder' — same test
 * Digispot_Audit_Source::builder_for() used pre-adapters. Reads/writes
 * `_elementor_data` directly (meta only), so content_html()/set_h1() work
 * even when Elementor itself is deactivated; can_write() is false then
 * (there is no safe way to regenerate Elementor's CSS/cache without the
 * plugin loaded), so writes fail closed with a plain-English reason instead
 * of silently touching the JSON.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-builder-adapter-base.php';

class Digispot_Builder_Adapter_Elementor extends Digispot_Builder_Adapter_Base {

	/** Elementor widget settings this adapter's patch_text() treats as free text. */
	const TEXT_SETTINGS = array(
		'title',
		'editor',
		'text',
		'title_text',
		'description_text',
		'description',
		'testimonial_content',
		'alert_title',
		'alert_description',
	);

	/**
	 * @return string
	 */
	public function id(): string {
		return 'elementor';
	}

	/**
	 * @return string
	 */
	public function label(): string {
		return __( 'Elementor', 'digispot-ai' );
	}

	/**
	 * @return bool
	 */
	public function plugin_active(): bool {
		return did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Plugin' );
	}

	/**
	 * Same test Digispot_Audit_Source::builder_for() used for 'elementor'.
	 *
	 * @param WP_Post $post
	 * @return bool
	 */
	public function owns_post( WP_Post $post ): bool {
		return get_post_meta( $post->ID, '_elementor_edit_mode', true ) === 'builder';
	}

	/**
	 * Data reads/writes work without Elementor active (meta only), but
	 * without the plugin loaded there is no safe way to regenerate CSS/cache,
	 * so writes are refused then.
	 *
	 * @return bool
	 */
	public function can_write(): bool {
		return $this->plugin_active()
			&& defined( 'ELEMENTOR_VERSION' )
			&& version_compare( ELEMENTOR_VERSION, '3.0', '>=' );
	}

	/**
	 * @return string
	 */
	public function readonly_reason(): string {
		if ( $this->can_write() ) {
			return '';
		}
		if ( ! $this->plugin_active() ) {
			return __( "Elementor is not active, so its layout can't be changed safely.", 'digispot-ai' );
		}
		return __( "This page needs a newer version of Elementor before Digispot can change its layout safely.", 'digispot-ai' );
	}

	/**
	 * Moved verbatim from Digispot_Audit_Source::elementor_content().
	 *
	 * @param int $post_id
	 * @return string|null
	 */
	public function content_html( int $post_id ) {
		if ( ! did_action( 'elementor/loaded' ) || ! class_exists( '\Elementor\Plugin' ) ) {
			return null;
		}

		try {
			$elementor = \Elementor\Plugin::instance();
			$document  = $elementor->documents->get( $post_id );
			if ( ! $document ) {
				return null;
			}
			$content = $elementor->frontend->get_builder_content_for_display( $post_id );
			return $content ? $content : '';
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Server-side render of an unsaved Elementor draft's element tree — same
	 * rule set the checkers run against the saved layout, no browser DOM
	 * scan. Failure/empty degrades to null so the caller falls back to the
	 * last saved score.
	 *
	 * @param int   $post_id
	 * @param array $draft Elementor `elements` array (elementor.elements.toJSON()).
	 * @return string|null
	 */
	public function render_draft( int $post_id, array $draft ) {
		if ( ! $this->plugin_active() ) {
			return null;
		}

		// Document::print_elements() consults Elementor's own element cache
		// (_elementor_element_cache post meta, default TTL 24h — active
		// whenever the elementor_element_cache_ttl option isn't literally
		// 'disable') BEFORE looking at the $elements_data argument at all, so
		// a page rendered even once before this call would otherwise return
		// the stale cached HTML and silently ignore the draft entirely.
		// Force the uncached branch for the duration of this one render.
		$force_uncached = static function () {
			return 'disable';
		};
		add_filter( 'pre_option_elementor_element_cache_ttl', $force_uncached );

		$documents = null;
		$html      = null;
		$ob_level  = ob_get_level();
		try {
			$documents = \Elementor\Plugin::$instance->documents;
			$document  = $documents->get( $post_id );
			if ( ! $document ) {
				return null;
			}
			$documents->switch_to_document( $document );
			ob_start();
			$document->print_elements_with_wrapper( $draft );
			$html = ob_get_clean();
		} catch ( \Throwable $e ) {
			$html = null;
		} finally {
			// Close only levels WE opened — a widget that throws mid-render
			// can leave our own ob_start() (or one it opened itself) open;
			// a bare ob_get_level()>0 check would also close a buffer
			// something else on the call stack owns.
			while ( ob_get_level() > $ob_level ) {
				ob_end_clean();
			}
			remove_filter( 'pre_option_elementor_element_cache_ttl', $force_uncached );
			if ( $documents ) {
				try {
					$documents->restore_document();
				} catch ( \Throwable $e ) {
					// Nothing to restore to — the caller already fell back to null.
				}
			}
		}

		return ( is_string( $html ) && '' !== trim( $html ) ) ? $html : null;
	}

	/**
	 * Moved verbatim from Digispot_Fix_Executor::set_post_h1()'s Elementor
	 * branch. Falls back to the shared post_title path when there is no
	 * Elementor data to patch, the data can't be decoded, or nothing matched.
	 *
	 * @param int    $post_id
	 * @param string $text
	 * @param bool   $dry_run
	 * @return array
	 */
	public function set_h1( int $post_id, string $text, bool $dry_run ): array {
		$post  = get_post( $post_id );
		$text  = sanitize_text_field( $text );
		$error = self::guard_h1_input( $post, $post_id, $text );
		if ( null !== $error ) {
			return $error;
		}

		$elementor_raw = get_post_meta( $post_id, '_elementor_data', true );
		if ( empty( $elementor_raw ) ) {
			return self::set_post_title_h1( $post_id, $text, $dry_run );
		}

		$data = json_decode( $elementor_raw, true );
		if ( ! is_array( $data ) ) {
			return self::set_post_title_h1( $post_id, $text, $dry_run );
		}

		$before  = null;
		$target  = '';
		$patched = self::patch_first_h1_heading( $data, $text, $before );
		$live_h1 = self::rendered_first_h1( $post_id );

		if ( $patched ) {
			$target = 'elementor_heading_widget';
		} elseif ( '' === $live_h1 ) {
			// Live page has no H1 at all (theme title hidden) — add one.
			$patched = self::insert_h1_heading_at_top( $data, $text );
			$target  = 'elementor_heading_inserted';
		}

		if ( ! $patched ) {
			// Only fall back to post_title when the live H1 truly matches it:
			// an H1 rendered by a Theme Builder
			// header/Themer template, or inside a Text Editor widget
			// patch_first_h1_heading() doesn't touch, would otherwise get
			// silently "fixed" by rewriting post_title while the visible H1
			// stays exactly the same.
			// wptexturize() (part of the `the_title`/`the_content` filter
			// chain) turns a plain hyphen/quote in the stored title into an
			// en dash/curly quote on the rendered page, so it has to run on
			// post_title here too or an ordinary title would never match.
			if ( is_string( $live_h1 ) && '' !== $live_h1 && self::normalize_heading( $live_h1 ) === self::normalize_heading( wptexturize( (string) $post->post_title ) ) ) {
				return self::set_post_title_h1( $post_id, $text, $dry_run );
			}
			return array(
				'status'  => 'unsupported',
				'message' => __( "This page's H1 isn't in a widget Digispot can change safely (for example a Theme Builder header, or a Text Editor widget). Change it there, then re-check the page.", 'digispot-ai' ),
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		if ( ! $dry_run ) {
			$this->backup( $post_id, '_elementor_data', $elementor_raw );
			update_post_meta( $post_id, '_elementor_data', wp_slash( wp_json_encode( $data ) ) );
			// Keep WP title in sync (does not alone fix Elementor-hidden titles).
			wp_update_post(
				array(
					'ID'         => $post_id,
					'post_title' => wp_slash( $text ),
				),
				true
			);
		}

		return array(
			'status'  => 'applied',
			'message' => sprintf(
				'%s Elementor H1 on post %d (%s).',
				$dry_run ? 'Would update' : 'Updated',
				$post_id,
				$target
			),
			'post_id' => $post_id,
			'before'  => $before,
			'after'   => $text,
			'target'  => $target,
		);
	}

	/**
	 * Patches free-text Elementor widget settings (TEXT_SETTINGS) tree-wide.
	 * Same find/replace/expect_count contract as the core adapter's
	 * patch_content, but counted/applied across every matching setting in
	 * the element tree rather than a single post_content string. Validates
	 * every op on a copy first (nothing is written on a count mismatch), then
	 * writes once.
	 *
	 * @param int   $post_id
	 * @param array $diff
	 * @param bool  $dry_run
	 * @return array
	 */
	public function patch_text( int $post_id, array $diff, bool $dry_run ): array {
		if ( empty( $diff ) ) {
			throw new Exception( 'patch_content diff must be a non-empty array of {find, replace} operations.' );
		}

		$raw = get_post_meta( $post_id, '_elementor_data', true );
		if ( empty( $raw ) ) {
			return array(
				'status'  => 'unsupported',
				'message' => __( 'This page has no Elementor content to patch.', 'digispot-ai' ),
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return array(
				'status'  => 'failed',
				'message' => __( "Could not read this page's Elementor layout.", 'digispot-ai' ),
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		// Pass 1: count occurrences of every 'find' tree-wide before touching anything.
		$counts = array();
		foreach ( $diff as $i => $op ) {
			if ( ! is_array( $op ) || ! isset( $op['find'], $op['replace'] ) ) {
				throw new Exception( esc_html( "patch_content op #{$i} must have 'find' and 'replace'." ) );
			}
			$find = (string) $op['find'];
			if ( '' === $find ) {
				throw new Exception( esc_html( "patch_content op #{$i} has an empty 'find'." ) );
			}
			$counts[ $find ] = 0;
		}
		self::count_text_settings( $data, $counts );

		foreach ( $diff as $i => $op ) {
			$find  = (string) $op['find'];
			$count = $counts[ $find ] ?? 0;
			if ( 0 === $count ) {
				throw new Exception( esc_html( "patch_content op #{$i}: 'find' text not present in content." ) );
			}
			if ( isset( $op['expect_count'] ) && (int) $op['expect_count'] !== $count ) {
				throw new Exception( esc_html( sprintf( "patch_content op #%d: expected %d occurrence(s) of 'find' but found %d.", $i, (int) $op['expect_count'], $count ) ) );
			}
		}

		// Pass 2: apply on a working copy.
		$working = $data;
		$touched = array();
		foreach ( $diff as $op ) {
			$find    = (string) $op['find'];
			$replace = wp_kses_post( (string) $op['replace'] );
			self::replace_text_settings( $working, $find, $replace, $touched );
		}

		if ( empty( $touched ) ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'No matching text was found to patch.', 'digispot-ai' ),
				'post_id' => $post_id,
				'before'  => null,
				'after'   => null,
				'target'  => 'none',
			);
		}

		if ( ! $dry_run ) {
			$this->backup( $post_id, '_elementor_data', $raw );
			update_post_meta( $post_id, '_elementor_data', wp_slash( wp_json_encode( $working ) ) );
		}

		return array(
			'status'  => 'applied',
			'message' => sprintf( '%s %d Elementor text setting(s) on post %d.', $dry_run ? 'Would update' : 'Updated', count( $touched ), $post_id ),
			'post_id' => $post_id,
			'before'  => wp_list_pluck( $touched, 'before' ),
			'after'   => wp_list_pluck( $touched, 'after' ),
			'target'  => 'elementor_text_settings',
		);
	}

	/**
	 * Per-post Elementor CSS delete instead of the site-wide
	 * files_manager->clear_cache() when the modern CSS class is available.
	 *
	 * @param int $post_id
	 * @return void
	 */
	public function after_write( int $post_id ): void {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return;
		}
		try {
			if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
				\Elementor\Core\Files\CSS\Post::create( $post_id )->delete();
			} elseif ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			}
		} catch ( \Throwable $e ) {
			// A CSS-cache failure must never break the write itself.
		}
		delete_post_meta( $post_id, '_elementor_css' );
		// Same element-render cache render_draft() bypasses for a preview
		// (see there) — without clearing it here too, the front end would
		// keep serving the pre-fix HTML for up to its ~24h TTL after a real
		// H1/text write, and the live verifier would report a mismatch.
		delete_post_meta( $post_id, '_elementor_element_cache' );
	}

	/**
	 * @return bool
	 */
	public function is_editor_request(): bool {
		if ( isset( $_GET['action'] ) && 'elementor' === $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}
		return $this->plugin_active() && \Elementor\Plugin::$instance->editor->is_edit_mode();
	}

	/**
	 * @return array
	 */
	public function editor_hooks(): array {
		return array(
			'enqueue' => 'elementor/editor/after_enqueue_scripts',
			'footer'  => 'elementor/editor/footer',
		);
	}

	// -- Internal helpers (moved verbatim from Digispot_Fix_Executor) --

	/**
	 * Depth-first search for the first heading widget with header_size h1 and
	 * replace its title. Returns true when a widget was patched; $before
	 * receives the previous heading text.
	 */
	private static function patch_first_h1_heading( array &$elements, string $text, &$before ): bool {
		foreach ( $elements as &$element ) {
			if ( ( $element['widgetType'] ?? '' ) === 'heading'
				&& ( $element['settings']['header_size'] ?? 'h2' ) === 'h1' ) {
				$before                       = $element['settings']['title'] ?? '';
				$element['settings']['title'] = $text;
				return true;
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				if ( self::patch_first_h1_heading( $element['elements'], $text, $before ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Insert a new Elementor H1 heading widget at the top of the first column/container.
	 */
	private static function insert_h1_heading_at_top( array &$data, string $text ): bool {
		$widget = array(
			'id'         => self::generate_elementor_id(),
			'elType'     => 'widget',
			'widgetType' => 'heading',
			'isInner'    => false,
			'settings'   => array(
				'title'       => $text,
				'header_size' => 'h1',
			),
			'elements'   => array(),
		);

		if ( empty( $data ) ) {
			$data[] = array(
				'id'       => self::generate_elementor_id(),
				'elType'   => 'section',
				'isInner'  => false,
				'settings' => array(),
				'elements' => array(
					array(
						'id'       => self::generate_elementor_id(),
						'elType'   => 'column',
						'isInner'  => false,
						'settings' => array( '_column_size' => 100 ),
						'elements' => array( $widget ),
					),
				),
			);
			return true;
		}

		if ( self::prepend_widget_to_first_host( $data, $widget ) ) {
			return true;
		}

		// Fallback: new section at the top of the document.
		array_unshift(
			$data,
			array(
				'id'       => self::generate_elementor_id(),
				'elType'   => 'section',
				'isInner'  => false,
				'settings' => array(),
				'elements' => array(
					array(
						'id'       => self::generate_elementor_id(),
						'elType'   => 'column',
						'isInner'  => false,
						'settings' => array( '_column_size' => 100 ),
						'elements' => array( $widget ),
					),
				),
			)
		);
		return true;
	}

	/**
	 * Prepend a widget into the first Elementor column or container found.
	 */
	private static function prepend_widget_to_first_host( array &$elements, array $widget ): bool {
		foreach ( $elements as &$el ) {
			$type = $el['elType'] ?? '';
			if ( 'column' === $type || 'container' === $type ) {
				if ( ! isset( $el['elements'] ) || ! is_array( $el['elements'] ) ) {
					$el['elements'] = array();
				}
				array_unshift( $el['elements'], $widget );
				return true;
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				if ( self::prepend_widget_to_first_host( $el['elements'], $widget ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * @return string 7-char Elementor-style element id
	 */
	private static function generate_elementor_id(): string {
		return substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 7 );
	}

	/**
	 * Tree-wide occurrence count of every key in $counts across every
	 * TEXT_SETTINGS string value. Mutates $counts in place.
	 */
	private static function count_text_settings( array $elements, array &$counts ): void {
		foreach ( $elements as $element ) {
			if ( isset( $element['settings'] ) && is_array( $element['settings'] ) ) {
				foreach ( self::TEXT_SETTINGS as $key ) {
					if ( isset( $element['settings'][ $key ] ) && is_string( $element['settings'][ $key ] ) ) {
						$value = $element['settings'][ $key ];
						foreach ( $counts as $find => $c ) {
							if ( '' !== $find ) {
								$counts[ $find ] += substr_count( $value, $find );
							}
						}
					}
				}
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::count_text_settings( $element['elements'], $counts );
			}
		}
	}

	/**
	 * Tree-wide find/replace across every TEXT_SETTINGS string value.
	 * Records each touched element/setting's before/after in $touched.
	 */
	private static function replace_text_settings( array &$elements, string $find, string $replace, array &$touched ): void {
		foreach ( $elements as &$element ) {
			if ( isset( $element['settings'] ) && is_array( $element['settings'] ) ) {
				foreach ( self::TEXT_SETTINGS as $key ) {
					if ( isset( $element['settings'][ $key ] ) && is_string( $element['settings'][ $key ] ) && false !== strpos( $element['settings'][ $key ], $find ) ) {
						$before                        = $element['settings'][ $key ];
						$element['settings'][ $key ]   = str_replace( $find, $replace, $before );
						$touched[ ( $element['id'] ?? '' ) . '.' . $key ] = array(
							'before' => $before,
							'after'  => $element['settings'][ $key ],
						);
					}
				}
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::replace_text_settings( $element['elements'], $find, $replace, $touched );
			}
		}
	}
}
