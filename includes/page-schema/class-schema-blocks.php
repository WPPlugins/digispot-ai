<?php
/**
 * FAQ, How-to and Table of Contents blocks (includes/blocks/{faq,howto,toc}).
 *
 * All three are server-rendered from their attributes, so markup changes and
 * translations apply to existing content without block validation errors.
 * FAQ and How-to content also feeds the page's FAQPage / HowTo schema
 * (Digispot_Schema_Graph::block_nodes()); the TOC gives the headings it lists
 * stable jump-link ids.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Schema_Blocks {

	/** @var array<int,array> post_id => heading anchors [ ['level','text','id'] ], per request. */
	private static $anchors = array();

	/** @var array<int,int[]> post_id => anchor indexes already given to a rendered heading. */
	private static $used = array();

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'render_block_core/heading', array( __CLASS__, 'add_heading_id' ), 10, 2 );
		// Each render of a post hands out the heading ids afresh (a page
		// rendered twice in one request — link map, audit, feed — kept no ids
		// the second time, so the TOC links broke).
		add_filter( 'the_content', array( __CLASS__, 'reset_used' ), 1 );
	}

	/** the_content@1: start a new render of the current post. */
	public static function reset_used( $content ) {
		$post_id = (int) get_the_ID();
		if ( $post_id ) {
			unset( self::$used[ $post_id ] );
		}
		return $content;
	}

	public static function register() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		$dir = dirname( __DIR__ ) . '/blocks/';
		register_block_type( $dir . 'faq', array( 'render_callback' => array( __CLASS__, 'render_faq' ) ) );
		register_block_type( $dir . 'howto', array( 'render_callback' => array( __CLASS__, 'render_howto' ) ) );
		register_block_type( $dir . 'toc', array( 'render_callback' => array( __CLASS__, 'render_toc' ) ) );
	}

	private static function level( $attributes ) {
		$level = isset( $attributes['headingLevel'] ) ? (int) $attributes['headingLevel'] : 3;
		return ( $level >= 2 && $level <= 6 ) ? $level : 3;
	}

	/** Plain text of a RichText value that allows no formats. */
	private static function text( $value ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * FAQ block markup. Rows missing a question or an answer are left out
	 * here exactly as they are left out of the FAQPage schema.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_faq( $attributes ) {
		$items     = isset( $attributes['items'] ) && is_array( $attributes['items'] ) ? $attributes['items'] : array();
		$tag       = 'h' . self::level( $attributes );
		$accordion = isset( $attributes['layout'] ) && 'accordion' === $attributes['layout'];
		$html      = '';

		foreach ( $items as $item ) {
			$question = is_array( $item ) && isset( $item['question'] ) ? self::text( $item['question'] ) : '';
			$answer   = is_array( $item ) && isset( $item['answer'] ) ? trim( (string) $item['answer'] ) : '';
			if ( '' === $question || '' === wp_strip_all_tags( $answer ) ) {
				continue;
			}
			$q = sprintf( '<%1$s class="digispot-faq__question">%2$s</%1$s>', $tag, esc_html( $question ) );
			$a = '<div class="digispot-faq__answer">' . wpautop( wp_kses_post( $answer ) ) . '</div>';
			$html .= $accordion
				? '<details class="digispot-faq__item"><summary>' . $q . '</summary>' . $a . '</details>'
				: '<div class="digispot-faq__item">' . $q . $a . '</div>';
		}

		if ( '' === $html ) {
			return '';
		}
		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'digispot-faq' ) ) . '>' . $html . '</div>';
	}

	/**
	 * How-to block markup.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_howto( $attributes ) {
		$steps = isset( $attributes['steps'] ) && is_array( $attributes['steps'] ) ? $attributes['steps'] : array();
		$tag   = 'h' . self::level( $attributes );
		$list  = '';

		foreach ( $steps as $step ) {
			$name = is_array( $step ) && isset( $step['name'] ) ? self::text( $step['name'] ) : '';
			$text = is_array( $step ) && isset( $step['text'] ) ? trim( (string) $step['text'] ) : '';
			if ( '' === wp_strip_all_tags( $text ) ) {
				continue;
			}
			$list .= '<li class="digispot-howto__step">'
				. ( '' !== $name ? sprintf( '<%1$s class="digispot-howto__step-name">%2$s</%1$s>', $tag, esc_html( $name ) ) : '' )
				. '<div class="digispot-howto__step-text">' . wpautop( wp_kses_post( $text ) ) . '</div></li>';
		}
		if ( '' === $list ) {
			return '';
		}

		$html = '';
		if ( ! empty( $attributes['description'] ) ) {
			$html .= '<p class="digispot-howto__description">' . wp_kses_post( $attributes['description'] ) . '</p>';
		}
		$time = self::readable_duration( isset( $attributes['totalTime'] ) ? (string) $attributes['totalTime'] : '' );
		if ( '' !== $time ) {
			/* translators: %s: duration, e.g. "1 hr 30 min" */
			$html .= '<p class="digispot-howto__time">' . esc_html( sprintf( __( 'Total time: %s', 'digispot-ai' ), $time ) ) . '</p>';
		}
		$html .= '<ol class="digispot-howto__steps">' . $list . '</ol>';

		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'digispot-howto' ) ) . '>' . $html . '</div>';
	}

	/** "PT1H30M" → "1 hr 30 min"; '' for anything else. */
	private static function readable_duration( $iso ) {
		if ( ! preg_match( '/^PT(?:(\d+)H)?(?:(\d+)M)?$/', $iso, $m ) || ( empty( $m[1] ) && empty( $m[2] ) ) ) {
			return '';
		}
		$parts = array();
		if ( ! empty( $m[1] ) ) {
			/* translators: %d: hours */
			$parts[] = sprintf( _n( '%d hr', '%d hrs', (int) $m[1], 'digispot-ai' ), (int) $m[1] );
		}
		if ( ! empty( $m[2] ) ) {
			/* translators: %d: minutes */
			$parts[] = sprintf( _n( '%d min', '%d mins', (int) $m[2], 'digispot-ai' ), (int) $m[2] );
		}
		return implode( ' ', $parts );
	}

	/**
	 * The headings a TOC on this post lists, with the ids they get.
	 *
	 * Computed from the saved content rather than the rendered page, so the
	 * TOC and the headings agree no matter which renders first.
	 *
	 * @param int $post_id
	 * @return array[] [ ['level' => int, 'text' => string, 'id' => string] ]
	 */
	public static function heading_anchors( $post_id ) {
		if ( isset( self::$anchors[ $post_id ] ) ) {
			return self::$anchors[ $post_id ];
		}
		$post = get_post( $post_id );
		$out  = array();
		if ( $post && has_block( 'digispot/toc', $post ) ) {
			$seen = array();
			foreach ( self::headings( parse_blocks( $post->post_content ) ) as $block ) {
				$text = self::text( $block['innerHTML'] );
				if ( '' === $text ) {
					continue;
				}
				$id = ! empty( $block['attrs']['anchor'] ) ? (string) $block['attrs']['anchor'] : '';
				if ( '' === $id ) {
					$id = urldecode( sanitize_title( $text ) );
					$id = '' !== $id ? $id : 'section';
				}
				$base = $id;
				for ( $n = 2; isset( $seen[ $id ] ); $n++ ) {
					$id = $base . '-' . $n;
				}
				$seen[ $id ] = true;
				$out[]       = array(
					'level'  => isset( $block['attrs']['level'] ) ? (int) $block['attrs']['level'] : 2,
					'text'   => $text,
					'id'     => $id,
					'anchor' => ! empty( $block['attrs']['anchor'] ),
				);
			}
		}
		self::$anchors[ $post_id ] = $out;
		return $out;
	}

	/** core/heading blocks, depth-first. */
	private static function headings( array $blocks ) {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( 'core/heading' === $block['blockName'] ) {
				$out[] = $block;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$out = array_merge( $out, self::headings( $block['innerBlocks'] ) );
			}
		}
		return $out;
	}

	/**
	 * render_block_core/heading: give a heading without an id the id the TOC links to.
	 *
	 * @param string $html  Rendered heading.
	 * @param array  $block Parsed block.
	 * @return string
	 */
	public static function add_heading_id( $html, $block ) {
		$post_id = (int) get_the_ID();
		if ( ! $post_id || ! empty( $block['attrs']['anchor'] ) || preg_match( '/^\s*<h[1-6][^>]*\sid=/i', $html ) ) {
			return $html;
		}
		$anchors = self::heading_anchors( $post_id );
		if ( ! $anchors ) {
			return $html;
		}
		$text = self::text( $html );
		foreach ( $anchors as $i => $anchor ) {
			if ( $anchor['anchor'] || $anchor['text'] !== $text || in_array( $i, self::$used[ $post_id ] ?? array(), true ) ) {
				continue;
			}
			self::$used[ $post_id ][] = $i;
			return preg_replace( '/^(\s*<h[1-6])\b/i', '$1 id="' . esc_attr( $anchor['id'] ) . '"', $html, 1 );
		}
		return $html;
	}

	/**
	 * Table of Contents markup: a nested list of the page's headings.
	 *
	 * @param array    $attributes Block attributes.
	 * @param string   $content    Unused (dynamic block).
	 * @param WP_Block $block      Block instance (for the post context).
	 * @return string
	 */
	public static function render_toc( $attributes, $content = '', $block = null ) {
		$post_id = ( $block instanceof WP_Block && ! empty( $block->context['postId'] ) ) ? (int) $block->context['postId'] : (int) get_the_ID();
		$levels  = isset( $attributes['levels'] ) && is_array( $attributes['levels'] ) && $attributes['levels'] ? array_map( 'intval', $attributes['levels'] ) : array( 2, 3 );
		$items   = array_values(
			array_filter(
				self::heading_anchors( $post_id ),
				function ( $h ) use ( $levels ) {
					return in_array( $h['level'], $levels, true );
				}
			)
		);
		if ( ! $items ) {
			return '';
		}

		$list_tag = ! empty( $attributes['ordered'] ) ? 'ol' : 'ul';
		$min      = min( wp_list_pluck( $items, 'level' ) );
		$html     = '<' . $list_tag . '>';
		$depth    = 0;
		foreach ( $items as $i => $h ) {
			$target = max( 0, $h['level'] - $min );
			if ( $i > 0 ) {
				if ( $target > $depth ) {
					$html .= str_repeat( '<' . $list_tag . '><li>', $target - $depth - 1 ) . '<' . $list_tag . '>';
					$depth = $target;
				} else {
					$html .= '</li>';
					while ( $depth > $target ) {
						$html .= '</' . $list_tag . '></li>';
						$depth--;
					}
				}
			} elseif ( $target > 0 ) {
				$html .= str_repeat( '<li><' . $list_tag . '>', $target );
				$depth = $target;
			}
			$html .= '<li><a href="#' . esc_attr( $h['id'] ) . '">' . esc_html( $h['text'] ) . '</a>';
		}
		$html .= '</li>' . str_repeat( '</' . $list_tag . '></li>', $depth ) . '</' . $list_tag . '>';

		$title = isset( $attributes['title'] ) && '' !== trim( $attributes['title'] ) ? $attributes['title'] : __( 'Table of contents', 'digispot-ai' );
		$inner = ! empty( $attributes['collapsible'] )
			? '<details open><summary class="digispot-toc__title">' . esc_html( $title ) . '</summary>' . $html . '</details>'
			: '<p class="digispot-toc__title">' . esc_html( $title ) . '</p>' . $html;

		return '<nav ' . get_block_wrapper_attributes( array( 'class' => 'digispot-toc', 'aria-label' => $title ) ) . '>' . $inner . '</nav>';
	}
}

Digispot_Schema_Blocks::init();
