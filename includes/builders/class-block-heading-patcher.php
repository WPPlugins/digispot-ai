<?php
/**
 * Block-aware H1 locate/replace for the five block types whose main heading
 * text is `source:html`/`source:rich-text` (see AGENTS.md > Page builders).
 *
 * `find_main_h1()` walks parse_blocks() depth-first to find the block that
 * owns the page's first <h1>, classifies it (ok / title_source / dynamic /
 * unsafe) without ever touching comment-JSON attributes, and `replace_h1()`
 * splices new text into the text container only, verifying the result
 * re-parses cleanly before it is ever written. A container-only edit is
 * valid by construction for all five block types; unknown block
 * types and anything Digispot can't prove safe fail closed.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/builders
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Block_Heading_Patcher {

	/**
	 * blockName => class of the text container inside the block's own
	 * innerHTML ('' = the <h1> element itself). A blockName of '' stands in
	 * for parse_blocks()'s null blockName (a freeform/classic HTML chunk
	 * inside otherwise block-based content).
	 *
	 * @var array<string,string>
	 */
	const CONTAINERS = array(
		''                        => '',
		'core/freeform'           => '',
		'core/html'               => '',
		'core/heading'            => '',
		'uagb/advanced-heading'   => 'uagb-heading-text',
		'kadence/advancedheading' => '',
		'generateblocks/headline' => 'gb-headline-text',
		'generateblocks/text'     => 'gb-text',
	);

	/**
	 * Locate the block that owns the page's first <h1>, and classify how
	 * safe it is to rewrite.
	 *
	 * @param string $content post_content.
	 * @return array{status:string,block:string,text:string,inner_html:string,start:int,end:int}|null
	 *         null when no block's own markup contains an <h1 at all.
	 */
	public static function find_main_h1( string $content ): ?array {
		$blocks = parse_blocks( $content );
		$block  = self::find_h1_block( $blocks );
		if ( null === $block ) {
			return null;
		}

		$inner_html = (string) $block['innerHTML'];
		if ( ! preg_match( '/<h1\b[^>]*>/i', $inner_html, $open_m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$h1_full_start    = $open_m[0][1];
		$h1_content_start = $h1_full_start + strlen( $open_m[0][0] );
		$h1_content_end   = self::find_matching_close( $inner_html, $h1_content_start, 'h1' );
		if ( null === $h1_content_end ) {
			// Malformed markup (no closing </h1>) — never guess at "no H1 at
			// all" (which could insert a second, real one on top of this) or
			// let a text mismatch silently fall through to the post_title
			// path. Best-effort text from the rest of the block's markup, so
			// the caller's live-H1 match check still has something to compare.
			$fallback_text = trim( html_entity_decode( wp_strip_all_tags( substr( $inner_html, $h1_content_start ) ), ENT_QUOTES, 'UTF-8' ) );
			return array(
				'block'      => null === $block['blockName'] ? '' : $block['blockName'],
				'text'       => $fallback_text,
				'inner_html' => $inner_html,
				'status'     => 'unsafe',
				'start'      => $h1_content_start,
				'end'        => strlen( $inner_html ),
			);
		}
		$h1_full_end = $h1_content_end + strlen( '</h1>' );

		$h1_inner = substr( $inner_html, $h1_content_start, $h1_content_end - $h1_content_start );
		$text     = trim( html_entity_decode( wp_strip_all_tags( $h1_inner ), ENT_QUOTES, 'UTF-8' ) );

		$block_name = null === $block['blockName'] ? '' : $block['blockName'];
		$attrs      = is_array( $block['attrs'] ) ? $block['attrs'] : array();

		$base = array(
			'block'      => $block_name,
			'text'       => $text,
			'inner_html' => $inner_html,
		);

		// Rule 1: unknown block.
		if ( ! array_key_exists( $block_name, self::CONTAINERS ) ) {
			return $base + array(
				'status' => 'unsafe',
				'start'  => $h1_content_start,
				'end'    => $h1_content_end,
			);
		}

		// Rule 1b: WP core Block Bindings API (any block type) — a bound attribute's rendered value can come from a
		// source (post meta, a pattern override, …) chosen at render time,
		// so editing the static attribute here wouldn't change what's shown.
		if ( ! empty( $attrs['metadata']['bindings'] ) ) {
			return $base + array(
				'status' => 'dynamic',
				'start'  => $h1_content_start,
				'end'    => $h1_content_end,
			);
		}

		// Rule 2: GenerateBlocks dynamic data.
		if ( 'generateblocks/headline' === $block_name && ! empty( $attrs['useDynamicData'] ) ) {
			$status = ( isset( $attrs['dynamicContentType'] ) && 'post-title' === $attrs['dynamicContentType'] ) ? 'title_source' : 'dynamic';
			return $base + array(
				'status' => $status,
				'start'  => $h1_content_start,
				'end'    => $h1_content_end,
			);
		}

		// Rule 3: locate the text container.
		$class = self::CONTAINERS[ $block_name ];
		$loc   = self::locate_container( $inner_html, $class, $h1_content_start, $h1_content_end, $h1_full_start, $h1_full_end );
		if ( null === $loc ) {
			return $base + array(
				'status' => 'unsafe',
				'start'  => $h1_content_start,
				'end'    => $h1_content_end,
			);
		}
		list( $start, $end ) = $loc;
		$container_inner = substr( $inner_html, $start, $end - $start );

		// Rule 4: {{ }} dynamic tags.
		if ( false !== strpos( $container_inner, '{{' ) ) {
			return $base + array(
				'status' => 'dynamic',
				'start'  => $start,
				'end'    => $end,
			);
		}

		// Rule 5: typed-text animation.
		if ( false !== strpos( $container_inner, 'kt-typed-text' ) ) {
			return $base + array(
				'status' => 'unsafe',
				'start'  => $start,
				'end'    => $end,
			);
		}

		// Rule 6: text duplicated in a settings attribute.
		if ( mb_strlen( $text ) >= 3 && self::attrs_leaf_contains( $attrs, $text ) ) {
			return $base + array(
				'status' => 'unsafe',
				'start'  => $start,
				'end'    => $end,
			);
		}

		// Rule 7: nested blocks, or the innerHTML we matched isn't verbatim in $content.
		if ( ! empty( $block['innerBlocks'] ) || false === strpos( $content, $inner_html ) ) {
			return $base + array(
				'status' => 'unsafe',
				'start'  => $start,
				'end'    => $end,
			);
		}

		// Rule 8.
		return $base + array(
			'status' => 'ok',
			'start'  => $start,
			'end'    => $end,
		);
	}

	/**
	 * Splice $safe_text into the found container and re-parse to prove the
	 * result is still valid before any write happens.
	 *
	 * @param string $content   post_content.
	 * @param array  $found     find_main_h1() result with status 'ok'.
	 * @param string $safe_text Already-escaped replacement text (esc_html()).
	 * @return string|null New post_content, or null when the splice or the
	 *                      post-check fails.
	 */
	public static function replace_h1( string $content, array $found, string $safe_text ): ?string {
		$inner_html = $found['inner_html'];
		$pos        = strpos( $content, $inner_html );
		if ( false === $pos ) {
			return null;
		}

		$new_inner   = substr( $inner_html, 0, $found['start'] ) . $safe_text . substr( $inner_html, $found['end'] );
		$new_content = substr( $content, 0, $pos ) . $new_inner . substr( $content, $pos + strlen( $inner_html ) );

		$check = self::find_main_h1( $new_content );
		if ( null === $check || 'ok' !== $check['status'] ) {
			return null;
		}
		if ( self::normalize( $check['text'] ) !== self::normalize( html_entity_decode( $safe_text, ENT_QUOTES, 'UTF-8' ) ) ) {
			return null;
		}

		return $new_content;
	}

	/**
	 * True when any string leaf of any block's attrs (anywhere in $content)
	 * contains $needle. Used by patch_text() to refuse a text edit that
	 * would otherwise leave a block's own settings out of sync.
	 *
	 * @param string $content post_content.
	 * @param string $needle
	 * @return bool
	 */
	public static function attrs_contain( string $content, string $needle ): bool {
		if ( '' === $needle ) {
			return false;
		}
		return self::blocks_attrs_contain( parse_blocks( $content ), $needle );
	}

	/**
	 * Split post_content on block-comment delimiters. Even indices are
	 * markup (safe to text-replace inside), odd indices are the
	 * `<!-- wp:… -->` / `<!-- /wp:… -->` delimiters themselves (never
	 * touched by patch_text() on block content).
	 *
	 * @param string $content
	 * @return string[]
	 */
	public static function split_markup( string $content ): array {
		return preg_split( '/(<!--\s+\/?wp:[^>]*?-->)/s', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
	}

	/**
	 * Depth-first search for the first block whose OWN innerHTML (not its
	 * children's) contains an <h1. Recurses into innerBlocks only when the
	 * block's own markup has none.
	 *
	 * @param array[] $blocks
	 * @return array|null
	 */
	private static function find_h1_block( array $blocks ) {
		foreach ( $blocks as $block ) {
			if ( isset( $block['innerHTML'] ) && preg_match( '/<h1\b/i', (string) $block['innerHTML'] ) ) {
				return $block;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = self::find_h1_block( $block['innerBlocks'] );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		return null;
	}

	/**
	 * Locate the text container inside a block's innerHTML.
	 *
	 * @param string $inner_html
	 * @param string $class             '' = the <h1> element itself.
	 * @param int    $h1_content_start  Offset just after the first <h1…> open tag.
	 * @param int    $h1_content_end    Offset of the matching </h1>.
	 * @param int    $h1_full_start     Offset of the first <h1…> open tag's own '<'.
	 * @param int    $h1_full_end       Offset just after the matching </h1>.
	 * @return array{0:int,1:int}|null  [start, end) offsets into $inner_html.
	 */
	private static function locate_container( string $inner_html, string $class, int $h1_content_start, int $h1_content_end, int $h1_full_start, int $h1_full_end ) {
		if ( '' === $class ) {
			return array( $h1_content_start, $h1_content_end );
		}

		// Search the whole first <h1>…</h1> span, including the h1's own
		// opening tag: GenerateBlocks (without an icon) puts the container
		// class directly on the <h1> itself rather than on an inner <span>.
		$search_region = substr( $inner_html, $h1_full_start, $h1_full_end - $h1_full_start );
		$pattern       = '/<([a-z][a-z0-9]*)\b[^>]*\bclass="[^"]*(?<![\w-])' . preg_quote( $class, '/' ) . '(?![\w-])[^"]*"[^>]*>/i';
		if ( ! preg_match( $pattern, $search_region, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$tag_name      = $m[1][0];
		$open_tag_full = $m[0][0];
		$open_start    = $h1_full_start + $m[0][1];
		$open_end      = $open_start + strlen( $open_tag_full );

		$close_start = self::find_matching_close( $inner_html, $open_end, $tag_name );
		if ( null === $close_start ) {
			return null;
		}

		return array( $open_end, $close_start );
	}

	/**
	 * Find the offset of the </tag> that matches the open tag ending at
	 * $pos, counting nested same-tag opens/closes so an inner element with
	 * the same tag name doesn't fool a naive first-match search.
	 *
	 * @param string $html
	 * @param int    $pos  Offset to start scanning from (just after the opening tag).
	 * @param string $tag
	 * @return int|null Offset of the matching </tag>, or null when unbalanced.
	 */
	private static function find_matching_close( string $html, int $pos, string $tag ) {
		$depth    = 1;
		$offset   = $pos;
		$open_re  = '/<' . preg_quote( $tag, '/' ) . '\b/i';
		$close_re = '/<\/' . preg_quote( $tag, '/' ) . '>/i';
		$len      = strlen( $html );

		while ( $offset < $len ) {
			$has_open  = preg_match( $open_re, $html, $om, PREG_OFFSET_CAPTURE, $offset );
			$has_close = preg_match( $close_re, $html, $cm, PREG_OFFSET_CAPTURE, $offset );

			if ( ! $has_close ) {
				return null;
			}

			if ( $has_open && $om[0][1] < $cm[0][1] ) {
				$depth++;
				$offset = $om[0][1] + strlen( $om[0][0] );
				continue;
			}

			--$depth;
			if ( 0 === $depth ) {
				return $cm[0][1];
			}
			$offset = $cm[0][1] + strlen( $cm[0][0] );
		}

		return null;
	}

	/**
	 * @param array[] $blocks
	 * @param string  $needle
	 * @return bool
	 */
	private static function blocks_attrs_contain( array $blocks, string $needle ): bool {
		foreach ( $blocks as $block ) {
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			if ( self::attrs_leaf_contains( $attrs, $needle ) ) {
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && self::blocks_attrs_contain( $block['innerBlocks'], $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param mixed  $value
	 * @param string $needle
	 * @return bool
	 */
	private static function attrs_leaf_contains( $value, string $needle ): bool {
		if ( is_string( $value ) ) {
			return '' !== $needle && false !== strpos( $value, $needle );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $leaf ) {
				if ( self::attrs_leaf_contains( $leaf, $needle ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Plain, comparable heading text (same semantics as
	 * Digispot_Builder_Adapter_Base::normalize_heading(), duplicated here so
	 * this class has no dependency on the adapter class hierarchy).
	 *
	 * @param string $html
	 * @return string
	 */
	private static function normalize( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		return strtolower( trim( preg_replace( '/\s+/u', ' ', $text ) ) );
	}
}
