<?php
/**
 * Head manager: owns every hook through which Digispot writes SEO tags into
 * the front-end <head>.
 *
 *  - document_title_parts@15 / wp_title@15  → the SEO title
 *  - wp_robots@20                           → per-page robots, merged into core's single tag
 *  - wp_head@1 → do_action( 'digispot_head', $context ) with fixed slots:
 *        10 description · 20 canonical · 30 Open Graph + Twitter
 *
 * Favicon/logo (wp_head@5), breadcrumbs JSON-LD (@11) and schema (@99) keep
 * their own hooks.
 *
 * When another SEO plugin owns the head (see digispot_other_seo_plugin_active())
 * nothing is registered and WordPress's own canonical stays in place, so a
 * page never gets two sets of tags.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Head_Manager {

	/** Robots directives a page-level setting replaces (others, e.g. max-image-preview, are kept). */
	const INDEXING_DIRECTIVES = array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex', 'none' );

	/** @var self|null */
	private static $instance = null;

	/** @var bool */
	private $registered = false;

	/** @var bool */
	private $booted = false;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Called from Digispot_AI::define_meta_hooks() at plugin load. The real
	 * wiring waits for after_setup_theme so every other plugin and the theme
	 * have loaded (other SEO plugins load after us alphabetically, and themes
	 * may use the digispot_head_enabled filter).
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;
		add_action( 'after_setup_theme', array( $this, 'boot' ), 100 );
	}

	/**
	 * Whether Digispot prints the head tags on this site.
	 */
	public static function owns_head(): bool {
		$other = function_exists( 'digispot_other_seo_plugin_active' ) ? digispot_other_seo_plugin_active() : false;
		/**
		 * Filters whether Digispot AI prints SEO head tags (title, description,
		 * canonical, robots, social cards).
		 *
		 * @param bool $enabled True unless another SEO plugin is active.
		 */
		return (bool) apply_filters( 'digispot_head_enabled', false === $other );
	}

	public function boot(): void {
		if ( $this->booted || ! self::owns_head() ) {
			return;
		}
		$this->booted = true;

		// We print our own canonical (and nothing on search/404).
		remove_action( 'wp_head', 'rel_canonical' );

		add_action( 'wp_head', array( $this, 'output_head' ), 1 );
		add_filter( 'document_title_parts', array( $this, 'filter_title_parts' ), 15 );
		add_filter( 'wp_title', array( $this, 'filter_wp_title' ), 15, 2 );
		add_filter( 'wp_robots', array( $this, 'filter_robots' ), 20 );

		add_action( 'digispot_head', array( $this, 'print_description' ), 10 );
		add_action( 'digispot_head', array( $this, 'print_canonical' ), 20 );
		add_action( 'digispot_head', array( $this, 'print_social' ), 30 );
	}

	/**
	 * wp_head@1: our tags, in a fixed order, between marker comments.
	 */
	public function output_head(): void {
		if ( is_admin() || is_feed() || is_robots() || is_trackback() || is_embed() ) {
			return;
		}
		echo $this->capture_block( Digispot_Head_Context::current() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every tag is escaped by the slot printers.
	}

	/**
	 * Runs the digispot_head slots with the main query in place (a theme that
	 * ran a secondary loop before wp_head must not change what we print) and
	 * returns the marked block.
	 */
	private function capture_block( Digispot_Head_Context $context ): string {
		global $wp_query, $wp_the_query;

		$swapped = false;
		$saved   = $wp_query;
		if ( isset( $wp_the_query ) && $wp_query !== $wp_the_query ) {
			$wp_query = $wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
			$swapped  = true;
		}

		ob_start();
		try {
			/**
			 * Prints Digispot AI's head tags. Slots: 10 description, 20 canonical, 30 social.
			 *
			 * @param Digispot_Head_Context $context Resolved request context.
			 */
			do_action( 'digispot_head', $context );
		} finally {
			$tags = (string) ob_get_clean();
			if ( $swapped ) {
				$wp_query = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}

		if ( '' === trim( $tags ) ) {
			return '';
		}
		return "<!-- Digispot AI -->\n" . $tags . "<!-- /Digispot AI -->\n";
	}

	/**
	 * document_title_parts@15.
	 *
	 * @param array $parts Title parts.
	 * @return array
	 */
	public function filter_title_parts( $parts ) {
		if ( ! is_array( $parts ) ) {
			return $parts;
		}
		$title = Digispot_Head_Context::current()->title();
		if ( '' !== $title ) {
			$parts['title'] = $title;
			// The SEO title is complete; don't let core append site name / tagline.
			unset( $parts['site'], $parts['tagline'] );
		}
		return $parts;
	}

	/**
	 * wp_title@15 for themes that still call wp_title().
	 *
	 * @param string $title Title.
	 * @param string $sep   Separator.
	 * @return string
	 */
	public function filter_wp_title( $title, $sep = '' ) {
		$ours = Digispot_Head_Context::current()->title();
		if ( '' !== $ours ) {
			return $ours . ( $sep ? ' ' . $sep . ' ' : ' ' );
		}
		return $title;
	}

	/**
	 * wp_robots@20: page-level robots replace the indexing directives but keep
	 * core's other keys. A site that discourages search engines always wins.
	 *
	 * @param array $robots Directives.
	 * @return array
	 */
	public function filter_robots( $robots ) {
		if ( ! is_array( $robots ) || '0' === (string) get_option( 'blog_public' ) ) {
			return $robots;
		}
		$ours = Digispot_Head_Context::current()->robots();
		if ( empty( $ours ) ) {
			return $robots;
		}
		foreach ( self::INDEXING_DIRECTIVES as $key ) {
			unset( $robots[ $key ] );
		}
		return array_merge( $robots, $ours );
	}

	public function print_description( Digispot_Head_Context $context ): void {
		$description = $context->description();
		if ( '' !== $description ) {
			echo '<meta name="description" content="' . esc_attr( $description ) . '" />' . "\n";
		}
	}

	public function print_canonical( Digispot_Head_Context $context ): void {
		$canonical = $context->canonical();
		if ( '' !== $canonical ) {
			echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";
		}
	}

	public function print_social( Digispot_Head_Context $context ): void {
		$s = $context->social();
		if ( empty( $s ) || '' === $s['title'] ) {
			return;
		}
		$img = $s['image'];

		// Open Graph.
		$this->meta( 'property', 'og:title', $s['title'] );
		$this->meta( 'property', 'og:site_name', $s['site_name'] );
		if ( '' !== $s['description'] ) {
			$this->meta( 'property', 'og:description', $s['description'] );
		}
		$this->meta( 'property', 'og:type', $s['type'] );
		$this->meta( 'property', 'og:locale', $s['locale'] );
		foreach ( $s['locale_alternates'] ?? array() as $alt ) {
			$this->meta( 'property', 'og:locale:alternate', $alt );
		}
		$this->meta( 'property', 'og:url', $s['url'], true );
		$this->image_tags( 'property', 'og:image', $img );

		// Twitter.
		$this->meta( 'name', 'twitter:card', 'summary_large_image' );
		if ( '' !== $s['twitter_handle'] ) {
			$this->meta( 'name', 'twitter:site', $s['twitter_handle'] );
		}
		// Twitter-specific values fall back to the Open Graph ones (older
		// context arrays carry no twitter_* keys).
		$tw_description = $s['twitter_description'] ?? $s['description'];
		$this->meta( 'name', 'twitter:title', $s['twitter_title'] ?? $s['title'] );
		if ( '' !== $tw_description ) {
			$this->meta( 'name', 'twitter:description', $tw_description );
		}
		$this->image_tags( 'name', 'twitter:image', $s['twitter_image'] ?? $img );
	}

	/**
	 * The head block a decoupled front end needs: title, robots, our tags and
	 * the JSON-LD schema. Used by the headless endpoint.
	 */
	public function render_head_html( Digispot_Head_Context $context ): string {
		$schema_html = '';
		if ( class_exists( 'Digispot_Schema_Renderer' ) && method_exists( 'Digispot_Schema_Renderer', 'render_schemas' ) ) {
			$schema_html = $this->capture( array( 'Digispot_Schema_Renderer', 'render_schemas' ) );
		}
		// The page graph points at #breadcrumb, so the headless head carries it too.
		if ( class_exists( 'Digispot_Breadcrumbs' ) ) {
			$schema_html .= $this->capture( array( new Digispot_Breadcrumbs(), 'output_jsonld' ) );
		}
		return $this->render_head_html_for( $context, wp_get_document_title(), $schema_html );
	}

	/**
	 * Same head block as render_head_html(), but with the document title and
	 * schema HTML supplied by the caller instead of derived from the current
	 * query — used by the live-score preview, which has no real query to
	 * derive them from (see Digispot_Preview_Source::rendered_html()).
	 *
	 * @param Digispot_Head_Context $context
	 * @param string                $document_title Already the final <title> text (unescaped).
	 * @param string                $schema_html    Pre-rendered <script type="application/ld+json"> block(s), or ''.
	 * @return string
	 */
	public function render_head_html_for( Digispot_Head_Context $context, string $document_title, string $schema_html ): string {
		$html  = '<title>' . esc_html( $document_title ) . "</title>\n";
		$html .= $this->capture( 'wp_robots' );
		$html .= $this->capture_block( $context );
		$html .= $schema_html;
		return $html;
	}

	/**
	 * @param callable $callback Printer.
	 */
	private function capture( $callback ): string {
		if ( ! is_callable( $callback ) ) {
			return '';
		}
		ob_start();
		try {
			call_user_func( $callback );
		} finally {
			$out = (string) ob_get_clean();
		}
		return $out;
	}

	private function meta( string $attr, string $key, string $value, bool $is_url = false ): void {
		echo '<meta ' . $attr . '="' . esc_attr( $key ) . '" content="' . ( $is_url ? esc_url( $value ) : esc_attr( $value ) ) . '" />' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attr is a literal from this class.
	}

	private function image_tags( string $attr, string $prefix, array $img ): void {
		if ( empty( $img['url'] ) ) {
			return;
		}
		$this->meta( $attr, $prefix, $img['url'], true );
		foreach ( array( 'width', 'height', 'alt' ) as $field ) {
			if ( '' !== $img[ $field ] ) {
				$this->meta( $attr, $prefix . ':' . $field, $img[ $field ] );
			}
		}
	}
}
