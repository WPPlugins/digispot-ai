<?php
/**
 * Title rewrite for themes that hard-code <title> in header.php instead of
 * declaring `title-tag` support (so WordPress's title filters never reach it).
 *
 * Opt-in (option `digispot_title_rewrite`, default off). Opens an output
 * buffer on get_header@0 and closes it at the end of wp_head, so normally only
 * the header is held. The buffer rewrites itself through its callback, so a
 * plugin that opens its own page-wide buffer inside ours (Elementor's image
 * optimiser does) cannot break it: ours is then closed by WordPress at
 * shutdown and the callback still only touches text before </head>.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Title_Rewriter {

	/** @var int Buffer level we opened at; 0 = not buffering. */
	private $level = 0;

	/** @var string|null Title to insert ('' = none); computed outside the buffer callback. */
	private $title = null;

	/** @var bool Title already replaced in an earlier chunk. */
	private $done = false;

	/** @var bool A chunk already contained </head>: later chunks are body and must not be touched. */
	private $past_head = false;

	/** @var bool Whether a title was replaced in this request. */
	private static $applied = false;

	public function hook(): void {
		add_action( 'get_header', array( $this, 'start' ), 0 );
		add_action( 'wp_head', array( $this, 'finish' ), 99999 );
	}

	public static function applied(): bool {
		return self::$applied;
	}

	public function start(): void {
		if ( 0 !== $this->level || is_feed() || is_embed() || is_robots() || is_trackback() ) {
			return;
		}
		ob_start( array( $this, 'on_flush' ) );
		$this->level = ob_get_level();
	}

	/**
	 * End of wp_head: close our buffer if it is the innermost one. If another
	 * buffer was opened inside it, leave both to their owners; WordPress flushes
	 * ours at shutdown and on_flush() runs then.
	 */
	public function finish(): void {
		if ( 0 === $this->level ) {
			return;
		}
		// Resolve the title now: filters must not run inside an output-buffer callback.
		$this->prepare();
		if ( ob_get_level() === $this->level ) {
			ob_end_flush();
			$this->level = 0;
		}
	}

	/**
	 * Output-buffer callback. May be called once (normal) or per chunk if
	 * something flushes early; the title is replaced once.
	 *
	 * @param string $buffer Buffered output.
	 * @return string
	 */
	public function on_flush( $buffer ) {
		// Theme never reached the end of wp_head: leave its output alone. Once a
		// previous chunk already carried </head>, every later chunk is body
		// content (a plugin flushing the buffer early) and must be left untouched.
		if ( ! is_string( $buffer ) || $this->done || $this->past_head || '' === $buffer || null === $this->title ) {
			return $buffer;
		}
		try {
			$head_end = stripos( $buffer, '</head>' );
			if ( false === $head_end ) {
				$out = $this->rewrite( $buffer );
			} else {
				$out             = $this->rewrite( substr( $buffer, 0, $head_end ) ) . substr( $buffer, $head_end );
				$this->past_head = true;
			}
			if ( self::$applied ) {
				$this->done = true;
			}
			return $out;
		} catch ( \Throwable $e ) {
			return $buffer;
		}
	}

	/**
	 * Replace the first <title> with the Digispot title and drop any others.
	 * Unchanged when we have no title of our own for this page.
	 */
	public function rewrite( string $html ): string {
		if ( null === $this->title ) {
			$this->prepare();
		}
		$title = (string) $this->title;
		if ( '' === $title || false === stripos( $html, '<title' ) ) {
			return $html;
		}
		$count  = 0;
		$result = preg_replace_callback(
			'#<title\b[^>]*>.*?</title>#is',
			function () use ( $title, &$count ) {
				++$count;
				return 1 === $count ? '<title>' . esc_html( $title ) . '</title>' : '';
			},
			$html
		);
		// preg_replace_callback() returns null on a regex engine error (e.g. the
		// backtrack/recursion limit on an unusually large buffer); the original
		// markup must survive rather than being blanked.
		if ( null === $result ) {
			return $html;
		}
		self::$applied = self::$applied || $count > 0;
		return $result;
	}

	private function prepare(): void {
		$this->title = '' !== Digispot_Head_Context::current()->title() ? (string) wp_get_document_title() : '';
	}
}
