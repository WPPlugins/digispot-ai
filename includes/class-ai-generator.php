<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * AI Content Generator
 *
 * Generates SEO-optimized content using OpenAI GPT API.
 * Falls back to template-based generation if API key not configured.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

class Digispot_AI_Generator {

	/**
	 * Generate content for a specific field
	 *
	 * @param int    $post_id Post ID
	 * @param string $field   Field to generate (meta_title, meta_description, etc.)
	 * @param array  $context Additional context
	 * @return array Result with generated value
	 */
	public function generate( $post_id, $field, $context = array() ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array(
				'success' => false,
				'error'   => 'Post not found',
			);
		}
		// Only the SEO fields this writes; anything else would be a freeform
		// prompt spending the site's AI credits.
		if ( ! $this->get_meta_key( (string) $field ) ) {
			return array(
				'success' => false,
				'error'   => __( 'This field cannot be generated.', 'digispot-ai' ),
			);
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			unset( $context['custom_prompt'] );
		}

		// Route through the multi-provider AI Manager. Any configured provider
		// (OpenAI/Anthropic/Gemini/DeepSeek BYOK, or Digispot managed) handles it.
		// Falls back to templates only when NO provider is configured.
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php';
		$manager = Digispot_AI_Manager::instance();

		if ( $manager->is_configured() ) {
			$content = wp_strip_all_tags( $post->post_content );
			$excerpt = ! empty( $post->post_excerpt ) ? $post->post_excerpt : wp_trim_words( $content, 30 );
			$ai_context = array(
				'title'         => $post->post_title,
				'excerpt'       => $excerpt,
				'content'       => mb_substr( $content, 0, 8000 ),
				'custom_prompt' => $context['custom_prompt'] ?? '',
			);
			$value = $manager->run( $field, $ai_context, array( 'language_post_id' => (int) $post_id ) );
			if ( is_wp_error( $value ) ) {
				$generated = array( 'success' => false, 'error' => $value->get_error_message() );
			} elseif ( '' === trim( (string) $value ) ) {
				// Never save an empty answer over what the page has.
				$generated = array( 'success' => false, 'error' => __( 'The AI returned an empty answer. Nothing was changed.', 'digispot-ai' ) );
			} else {
				$generated = array( 'success' => true, 'value' => $value, 'method' => $manager->selected_provider() );
			}
		} else {
			$generated = $this->generate_with_template( $post, $field, $context );
		}

		if ( $generated['success'] ) {
			// Save to post meta
			$meta_key = $this->get_meta_key( $field );
			if ( $meta_key ) {
				Digispot_Fix_Log_Recorder::run(
					array( 'source' => 'ai' ),
					static function () use ( $post_id, $meta_key, $generated ) {
						update_post_meta( $post_id, $meta_key, $generated['value'] );
					}
				);
			}

			// Queue re-analysis
			do_action( 'digispot_queue_analysis', $post_id );
		}

		return $generated;
	}

	/**
	 * Generate content using template (fallback when no AI provider configured)
	 *
	 * @param WP_Post $post    Post object
	 * @param string  $field   Field type
	 * @param array   $context Additional context
	 * @return array Result
	 */
	private function generate_with_template( $post, $field, $context ) {
		$title    = $post->post_title;
		$excerpt  = ! empty( $post->post_excerpt ) ? $post->post_excerpt : wp_trim_words( $post->post_content, 20 );
		$site_name = get_bloginfo( 'name' );

		$templates = array(
			'meta_title'       => $title . ' | ' . $site_name,
			'meta_description' => $excerpt . ' Learn more on ' . $site_name . '.',
			'focus_keyword'    => $this->extract_keywords( $title )[0] ?? strtolower( $title ),
			'h1'               => $title,
			'og_title'         => $title . ' - ' . $site_name,
			'twitter_title'    => $title,
		);

		$generated = $templates[ $field ] ?? $title;

		// Validate and truncate if needed
		$validated = $this->validate_generated_content( $generated, $field );

		return array(
			'success' => true,
			'value'   => $validated,
			'method'  => 'template',
		);
	}

	/**
	 * Validate and enforce length constraints
	 *
	 * @param string $content Generated content
	 * @param string $field   Field type
	 * @return string Validated content
	 */
	private function validate_generated_content( $content, $field ) {
		$max_lengths = array(
			'meta_title'       => 60,
			'meta_description' => 160,
			'focus_keyword'    => 50,
			'h1'               => 100,
			'og_title'         => 70,
			'twitter_title'    => 70,
		);

		$max_length = $max_lengths[ $field ] ?? 200;

		if ( mb_strlen( $content ) > $max_length ) {
			// Truncate at word boundary
			$content = wp_trim_words( $content, 15, '' );
			if ( mb_strlen( $content ) > $max_length ) {
				$content = mb_substr( $content, 0, $max_length - 3 ) . '...';
			}
		}

		return $content;
	}

	/**
	 * Extract keywords from text
	 *
	 * @param string $text Input text
	 * @return array Keywords
	 */
	private function extract_keywords( $text ) {
		// Remove common stop words
		$stop_words = array( 'the', 'a', 'an', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for', 'of', 'with', 'by', 'from', 'is', 'are', 'was', 'were', 'be', 'been' );

		$words = str_word_count( strtolower( $text ), 1 );
		$words = array_diff( $words, $stop_words );

		// Get most common words
		$word_counts = array_count_values( $words );
		arsort( $word_counts );

		return array_keys( $word_counts );
	}

	/**
	 * Get WordPress meta key for field
	 *
	 * @param string $field Field type
	 * @return string|null Meta key
	 */
	private function get_meta_key( $field ) {
		$meta_keys = array(
			'meta_title'       => '_digispot_meta_title',
			'meta_description' => '_digispot_meta_description',
			'focus_keyword'    => '_digispot_focus_keyword',
			'og_title'         => '_digispot_og_title',
			'og_description'   => '_digispot_og_description',
			'twitter_title'    => '_digispot_twitter_title',
			'twitter_description' => '_digispot_twitter_description',
		);

		return $meta_keys[ $field ] ?? null;
	}

	/**
	 * Bulk generate for multiple posts
	 *
	 * @param array  $post_ids Post IDs
	 * @param string $field    Field to generate
	 * @return array Results for each post
	 */
	public function bulk_generate( $post_ids, $field ) {
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php';
		$results = array();

		foreach ( $post_ids as $post_id ) {
			$results[ $post_id ] = $this->generate( $post_id, $field );

			// Small delay to avoid provider rate limits (only when a real provider runs).
			if ( Digispot_AI_Manager::instance()->is_configured() ) {
				usleep( 500000 ); // 0.5 seconds
			}
		}

		return $results;
	}
}
