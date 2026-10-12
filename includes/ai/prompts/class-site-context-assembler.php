<?php
/**
 * Assembles stable Website & SEO context for AI prompts.
 *
 * Replaces ad-hoc enrich_prompt_with_context in the AI endpoints class.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Digispot_Site_Context_Assembler {

	/**
	 * Build context lines (without the --- header wrapper).
	 *
	 * @param int|null $post_id
	 * @param array    $vars Client variables (may include siblingPages, filename, etc.)
	 * @return string[]
	 */
	public function build_lines( $post_id = null, array $vars = array() ): array {
		$context_lines = array();

		$site_name = get_bloginfo( 'name' );
		$site_desc = get_bloginfo( 'description' );
		$site_url  = get_site_url();

		if ( ! empty( $site_name ) ) {
			$context_lines[] = 'Website Brand: ' . $site_name . ( ! empty( $site_desc ) ? " - {$site_desc}" : '' );
		}
		if ( ! empty( $site_url ) ) {
			$context_lines[] = 'Website Domain: ' . $site_url;
		}

		$site_settings = get_option( 'digispot_site_settings', array() );
		if ( ! empty( $site_settings['meta_description'] ) ) {
			$context_lines[] = 'Website Core Description: ' . $site_settings['meta_description'];
		}

		$profile = $this->resolve_business_profile();
		if ( ! empty( $profile['brand_name'] ) ) {
			$context_lines[] = 'Business / Brand Name: ' . $profile['brand_name'];
		}
		if ( ! empty( $profile['business_type'] ) ) {
			$context_lines[] = 'Business Type: ' . ( class_exists( 'Digispot_Business_Profile' ) ? Digispot_Business_Profile::type_label( $profile['business_type'] ) : $profile['business_type'] );
		}
		if ( ! empty( $profile['services'] ) ) {
			$context_lines[] = 'Main Services: ' . implode( ', ', $profile['services'] );
		}
		if ( ! empty( $profile['audience'] ) ) {
			$context_lines[] = 'Customers: ' . $profile['audience'];
		}
		if ( ! empty( $profile['areas_served'] ) ) {
			$context_lines[] = 'Areas Served (a service-area business; never invent a street address): ' . implode( ', ', $profile['areas_served'] );
		} elseif ( 'online' === ( $profile['service_mode'] ?? '' ) ) {
			$context_lines[] = 'The business is online only: do not add a city or "near me" wording.';
		}
		$location_bits = array_filter(
			array(
				$profile['city'] ?? '',
				$profile['region'] ?? '',
				$profile['country'] ?? '',
			)
		);
		if ( ! empty( $location_bits ) ) {
			$context_lines[] = 'Business Location (use only when page intent is local): ' . implode( ', ', $location_bits );
		}

		$context_lines[] = Digispot_SEO_Skill_Foundations::context_checklist();

		if ( ! empty( $post_id ) && is_numeric( $post_id ) ) {
			$post = get_post( (int) $post_id );
			if ( $post ) {
				$permalink = get_permalink( $post->ID );
				$context_lines[] = 'Page Permalink: ' . $permalink;
				$context_lines[] = 'Post Type: ' . $post->post_type;
				$context_lines[] = 'Inferred Page Role: ' . $this->infer_page_role( $post );

				$clean_text = $this->visible_page_text( $post );
				if ( ! empty( $clean_text ) ) {
					$context_lines[] = 'Page Content Excerpt: ' . mb_substr( $clean_text, 0, 1200 );
				}

				$cats = wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) );
				if ( empty( $cats ) || ! is_array( $cats ) ) {
					$terms = wp_get_post_terms( $post->ID, array( 'category', 'product_cat', 'post_tag' ), array( 'fields' => 'names' ) );
					if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
						$cats = $terms;
					}
				}
				if ( ! empty( $cats ) && is_array( $cats ) ) {
					$context_lines[] = 'Page Category: ' . implode( ', ', array_slice( $cats, 0, 8 ) );
				}

				$existing_kw = get_post_meta( $post->ID, '_digispot_focus_keyword', true );
				if ( ! empty( $existing_kw ) ) {
					$context_lines[] = 'Existing Focus Keyword: ' . $existing_kw;
				}
				$meta_title = get_post_meta( $post->ID, '_digispot_meta_title', true );
				if ( ! empty( $meta_title ) ) {
					$context_lines[] = 'Existing Meta Title: ' . $meta_title;
				}
				$meta_desc = get_post_meta( $post->ID, '_digispot_meta_description', true );
				if ( ! empty( $meta_desc ) ) {
					$context_lines[] = 'Existing Meta Description: ' . $meta_desc;
				}

				$gsc = $this->gsc_top_queries( $permalink );
				if ( ! empty( $gsc ) ) {
					$context_lines[] = 'Google Search Console Top Ranking Queries: ' . $gsc;
				}
			}
		}

		// Sibling enrichment: titles and keywords when client sends structured siblings,
		// or expand title-only siblingPages with DB lookups when post_id list provided.
		$sibling_block = $this->format_siblings( $vars );
		if ( '' !== $sibling_block ) {
			$context_lines[] = $sibling_block;
		}

		// Alt-specific context from client vars.
		$filename = trim( (string) ( $vars['filename'] ?? '' ) );
		if ( '' !== $filename ) {
			$context_lines[] = 'Image Filename: ' . $filename;
			$tokens = $this->filename_tokens( $filename );
			if ( '' !== $tokens ) {
				$context_lines[] = 'Filename Tokens (guess cues only): ' . $tokens;
			}
		}
		$heading = trim( (string) ( $vars['nearbyHeading'] ?? $vars['nearby_heading'] ?? $vars['imageContext'] ?? '' ) );
		if ( '' !== $heading && $heading !== trim( (string) ( $vars['pageTitle'] ?? $vars['title'] ?? '' ) ) ) {
			$context_lines[] = 'Nearby Heading / Caption: ' . mb_substr( $heading, 0, 200 );
		}

		return $context_lines;
	}

	/**
	 * Wrap lines as a header block for legacy prepend, or return empty.
	 */
	public function format_header( array $lines ): string {
		if ( empty( $lines ) ) {
			return '';
		}
		return "--- Website & SEO Context ---\n" . implode( "\n", $lines ) . "\n-----------------------------\n\n";
	}

	/**
	 * @param array $vars
	 */
	private function format_siblings( array $vars ): string {
		if ( ! empty( $vars['siblings'] ) && is_array( $vars['siblings'] ) ) {
			$parts = array();
			foreach ( array_slice( $vars['siblings'], 0, 40 ) as $sib ) {
				if ( ! is_array( $sib ) ) {
					continue;
				}
				$title = trim( (string) ( $sib['title'] ?? '' ) );
				if ( '' === $title ) {
					continue;
				}
				$kw   = trim( (string) ( $sib['focus_keyword'] ?? $sib['focusKeyword'] ?? '' ) );
				$meta = trim( (string) ( $sib['meta_title'] ?? $sib['metaTitle'] ?? '' ) );
				$bits = array( $title );
				if ( '' !== $kw ) {
					$bits[] = 'kw: ' . $kw;
				}
				if ( '' !== $meta ) {
					$bits[] = 'meta: ' . $meta;
				}
				$parts[] = implode( ' | ', $bits );
			}
			if ( ! empty( $parts ) ) {
				return 'Sibling pages (avoid cannibalization): ' . implode( ' || ', $parts );
			}
		}

		$raw = trim( (string) ( $vars['siblingPages'] ?? '' ) );
		if ( '' !== $raw && 'none' !== strtolower( $raw ) ) {
			// Enrich title-only list with keywords from posts that match titles (best-effort, capped).
			$titles = array_filter( array_map( 'trim', explode( '|', $raw ) ) );
			$enriched = array();
			foreach ( array_slice( $titles, 0, 15 ) as $title ) {
				$kw = $this->lookup_keyword_by_title( $title );
				$enriched[] = '' !== $kw ? ( $title . ' | kw: ' . $kw ) : $title;
			}
			return 'Sibling pages (avoid cannibalization): ' . implode( ' || ', $enriched );
		}

		return '';
	}

	private function lookup_keyword_by_title( string $title ): string {
		$title = trim( $title );
		if ( '' === $title || strlen( $title ) < 3 ) {
			return '';
		}
		$q = new WP_Query(
			array(
				'post_type'              => array( 'post', 'page', 'product' ),
				'post_status'            => 'publish',
				'title'                  => $title,
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);
		if ( empty( $q->posts[0] ) ) {
			// Fallback: search.
			$q2 = new WP_Query(
				array(
					'post_type'      => array( 'post', 'page' ),
					'post_status'    => 'publish',
					's'              => $title,
					'posts_per_page' => 1,
					'no_found_rows'  => true,
				)
			);
			if ( empty( $q2->posts[0] ) ) {
				return '';
			}
			$post = $q2->posts[0];
		} else {
			$post = $q->posts[0];
		}
		$kw = (string) get_post_meta( $post->ID, '_digispot_focus_keyword', true );
		return trim( $kw );
	}

	private function filename_tokens( string $filename ): string {
		$base = pathinfo( $filename, PATHINFO_FILENAME );
		$base = preg_replace( '/[_\-\.]+/', ' ', (string) $base );
		$base = preg_replace( '/\s+/', ' ', (string) $base );
		$base = trim( (string) $base );
		// Drop pure numeric noise and very short tokens.
		$parts = array_filter(
			explode( ' ', strtolower( $base ) ),
			function ( $t ) {
				return strlen( $t ) > 2 && ! preg_match( '/^\d+$/', $t );
			}
		);
		return implode( ' ', array_slice( $parts, 0, 12 ) );
	}

	public function infer_page_role( $post ): string {
		if ( (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
			return 'homepage — prefer brand + primary offering; avoid stealing specific service keywords';
		}

		$hay = strtolower( trim( (string) $post->post_name . ' ' . (string) $post->post_title ) );

		if ( preg_match( '/\b(about|our[- ]?team|our[- ]?story|who[- ]we[- ]are|meet[- ]the[- ]team)\b/', $hay ) ) {
			return 'about — prefer brand/entity navigational keywords, not generic "best service city"';
		}
		if ( preg_match( '/\b(faq|frequently[- ]asked|questions)\b/', $hay ) ) {
			return 'faq — prefer FAQ/topic phrases; avoid the site\'s broadest money keyword';
		}
		if ( preg_match( '/\b(contact|get[- ]in[- ]touch|book[- ](an[- ]?)?appointment|locations?)\b/', $hay ) ) {
			return 'contact_or_location — navigational / local finder intent';
		}
		if ( 'post' === $post->post_type || preg_match( '/\b(blog|news|guide|how[- ]to|tips)\b/', $hay ) ) {
			return 'blog_or_article — informational long-tail matching the article topic';
		}
		if ( preg_match( '/\b(service|services|treatment|treatments|pricing|product|products|solution)\b/', $hay )
			|| 'product' === $post->post_type
		) {
			return 'service_or_product — specific commercial/transactional phrase for THIS offer';
		}
		if ( preg_match( '/\b(home|welcome|front[- ]?page)\b/', $hay ) ) {
			return 'homepage — prefer brand + primary offering';
		}

		return 'general — match the page title and content topic precisely';
	}

	/**
	 * @return array{brand_name?:string,business_type?:string,city?:string,region?:string,country?:string,service_mode?:string,areas_served?:string[],services?:string[],audience?:string}
	 */
	public function resolve_business_profile(): array {
		$profile = array(
			'brand_name'    => '',
			'business_type' => '',
			'city'          => '',
			'region'        => '',
			'country'       => '',
		);

		global $wpdb;
		$table = $wpdb->prefix . 'digispot_local_seo_data';
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', $table );
		if ( ! empty( $table ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			$schema_id = function_exists( 'digispot_local_seo_primary_id' ) ? digispot_local_seo_primary_id() : (int) get_option( '_digispot_site_schema_record_id', 0 );
			$row       = null;
			if ( $schema_id > 0 ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$row = $wpdb->get_row(
					$wpdb->prepare( "SELECT business_name, business_type, city, state_province, country, service_mode, areas_served, services, audience FROM `{$table}` WHERE id = %d LIMIT 1", $schema_id ),
					ARRAY_A
				);
			}
			if ( empty( $row ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$row = $wpdb->get_row(
					"SELECT business_name, business_type, city, state_province, country, service_mode, areas_served, services, audience FROM `{$table}` ORDER BY id DESC LIMIT 1",
					ARRAY_A
				);
			}
			if ( is_array( $row ) ) {
				$profile['brand_name']    = (string) ( $row['business_name'] ?? '' );
				$profile['business_type'] = (string) ( $row['business_type'] ?? '' );
				$profile['city']          = (string) ( $row['city'] ?? '' );
				$profile['region']        = (string) ( $row['state_province'] ?? '' );
				$profile['country']       = (string) ( $row['country'] ?? '' );
				$profile['service_mode']  = (string) ( $row['service_mode'] ?? '' );
				$profile['areas_served']  = (array) ( json_decode( (string) ( $row['areas_served'] ?? '' ), true ) ?: array() );
				$profile['services']      = (array) ( json_decode( (string) ( $row['services'] ?? '' ), true ) ?: array() );
				$profile['audience']      = (string) ( $row['audience'] ?? '' );
			}
		}

		if ( '' === $profile['brand_name'] ) {
			$profile['brand_name'] = (string) get_bloginfo( 'name' );
		}

		return $profile;
	}

	public function visible_page_text( $post ): string {
		$filler = DIGISPOT_AI_PLUGIN_DIR . 'includes/page-schema/class-schema-ai-filler.php';
		if ( file_exists( $filler ) ) {
			require_once $filler;
			if ( class_exists( 'Digispot_Schema_AI_Filler' ) && method_exists( 'Digispot_Schema_AI_Filler', 'visible_text' ) ) {
				$text = Digispot_Schema_AI_Filler::visible_text( $post );
				if ( is_string( $text ) && '' !== trim( $text ) ) {
					return trim( preg_replace( '/\s+/u', ' ', $text ) );
				}
			}
		}

		$chunks  = array();
		$content = trim( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) );
		if ( '' !== $content ) {
			$chunks[] = $content;
		}
		$excerpt = trim( wp_strip_all_tags( (string) $post->post_excerpt ) );
		if ( '' !== $excerpt ) {
			$chunks[] = $excerpt;
		}
		if ( 'product' === $post->post_type ) {
			$short = get_post_meta( $post->ID, '_product_short_description', true );
			if ( is_string( $short ) && '' !== trim( wp_strip_all_tags( $short ) ) ) {
				$chunks[] = trim( wp_strip_all_tags( $short ) );
			}
		}

		return trim( preg_replace( '/\s+/u', ' ', implode( ' ', $chunks ) ) );
	}

	private function gsc_top_queries( string $permalink ): string {
		global $wpdb;
		$gsc_table = $wpdb->prefix . 'digispot_gsc_query_daily';
		$gsc_table = preg_replace( '/[^A-Za-z0-9_]/', '', $gsc_table );
		$path      = wp_parse_url( $permalink, PHP_URL_PATH );

		if ( empty( $path ) || empty( $gsc_table ) || ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $gsc_table ) ) ) {
			return '';
		}

		// page_key is Digispot_URL_Utils::get_slug_key() ("about", "__homepage__"). Match it
		// exactly: a LIKE on the path matched every row for the homepage and /about-us for /about.
		if ( ! class_exists( 'Digispot_URL_Utils' ) ) {
			$utils = DIGISPOT_AI_PLUGIN_DIR . 'includes/google-services/class-url-utils.php';
			if ( ! file_exists( $utils ) ) {
				return '';
			}
			require_once $utils;
		}
		$page_key = Digispot_URL_Utils::get_slug_key( $permalink );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$top_queries = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT `query`, SUM(clicks) as total_clicks, SUM(impressions) as total_impressions
				 FROM `{$gsc_table}`
				 WHERE page_key = %s
				 GROUP BY `query`
				 ORDER BY total_impressions DESC, total_clicks DESC
				 LIMIT 4",
				$page_key
			)
		);

		if ( empty( $top_queries ) || ! is_array( $top_queries ) ) {
			return '';
		}

		$gsc_snippets = array();
		foreach ( $top_queries as $q ) {
			if ( ! empty( $q->query ) ) {
				$gsc_snippets[] = '"' . esc_html( $q->query ) . '" (' . intval( $q->total_impressions ) . ' impressions)';
			}
		}
		return implode( ', ', $gsc_snippets );
	}
}
