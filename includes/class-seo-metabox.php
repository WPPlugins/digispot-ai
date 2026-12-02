<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * SEO Metabox for Post Edit Screen
 *
 * Adds comprehensive SEO metabox below the post editor.
 * Displays live SEO score, top issues, and all SEO fields in tabbed interface.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

class Digispot_SEO_Metabox {

	/**
	 * Initialize metabox
	 */
	public function __construct() {
		$this->init_hooks();
	}

	/**
	 * Initialize WordPress hooks
	 */
	private function init_hooks() {
		// Add metabox to post edit screen
		add_action( 'add_meta_boxes', array( $this, 'add_seo_metabox' ) );

		// Save metabox data
		add_action( 'save_post', array( $this, 'save_metabox_data' ), 10, 2 );

		// Enqueue scripts and styles
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Add SEO metabox to post/page edit screens
	 */
	public function add_seo_metabox() {
		// Skip this metabox when the Gutenberg block editor is active — the
		// Gutenberg sidebar panel already provides SEO Meta, Social Cards, and
		// Schema editing.  Registering here would create duplicate fields at the
		// bottom of the editor that hide the content area.  The metabox still
		// loads normally for the Classic Editor, Elementor, and other builders.
		global $post;
		if ( $post && function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) {
			return;
		}

		// Users who may not change this post's SEO don't get the fields.
		if ( $post && ! Digispot_Role_Manager::can_edit_post_seo( $post->ID ) ) {
			return;
		}

		$post_types = array( 'post', 'page' );

		foreach ( $post_types as $post_type ) {
			add_meta_box(
				'digispot_seo_metabox',
				__( 'Digispot AI - SEO Optimization', 'digispot-ai' ),
				array( $this, 'render_metabox' ),
				$post_type,
				'normal',
				'high'
			);
		}
	}

	/**
	 * Render metabox content
	 *
	 * @param WP_Post $post Current post object
	 */
	public function render_metabox( $post ) {
		// Add nonce for security
		wp_nonce_field( 'digispot_seo_metabox', 'digispot_seo_metabox_nonce' );

		// Get current SEO data
		$seo_data = $this->get_seo_data( $post->ID );
		$analysis = $this->get_analysis_data( $post->ID );

		?>
		<div id="digispot-metabox-container" class="digispot-metabox-wrapper">

			<!-- SEO Score Dashboard (Always Visible) -->
			<div class="digispot-score-dashboard">
				<?php $this->render_score_dashboard( $post->ID, $analysis ); ?>
			</div>

			<!-- Tabbed Interface for SEO Fields -->
			<div class="digispot-metabox-tabs">
				<!-- Tab Navigation -->
				<div class="digispot-tab-nav">
					<button type="button" class="digispot-tab-btn active" data-tab="metadata">
						<span class="dashicons dashicons-search"></span> SEO Metadata
					</button>
					<button type="button" class="digispot-tab-btn" data-tab="schema">
						<span class="dashicons dashicons-editor-code"></span> Schema Markup
					</button>
					<button type="button" class="digispot-tab-btn" data-tab="social">
						<span class="dashicons dashicons-share"></span> Social Cards
					</button>
					<button type="button" class="digispot-tab-btn" data-tab="analysis">
						<span class="dashicons dashicons-chart-line"></span> SEO Analysis
					</button>
				</div>

				<!-- Tab Content -->
				<div class="digispot-tab-content">

					<!-- SEO Metadata Tab -->
					<div class="digispot-tab-panel active" id="tab-metadata">
						<?php $this->render_metadata_tab( $post, $seo_data ); ?>
					</div>

					<!-- Schema Markup Tab -->
					<div class="digispot-tab-panel" id="tab-schema">
						<?php $this->render_schema_tab( $post, $seo_data ); ?>
					</div>

					<!-- Social Cards Tab -->
					<div class="digispot-tab-panel" id="tab-social">
						<?php $this->render_social_tab( $post, $seo_data ); ?>
					</div>

					<!-- SEO Analysis Tab -->
					<div class="digispot-tab-panel" id="tab-analysis">
						<?php $this->render_analysis_tab( $post->ID, $analysis ); ?>
					</div>

				</div>
			</div>

		</div>
		<?php
	}

	/**
	 * Render SEO Score Dashboard (compact, always visible)
	 *
	 * @param int   $post_id  Post ID
	 * @param array $analysis Analysis data
	 */
	/**
	 * The post's own builder adapter (core for a plain WordPress post) — one
	 * lookup point for the notice below, instead of separately re-deriving
	 * the builder name and whether it can be written to.
	 *
	 * @param int $post_id
	 * @return Digispot_Builder_Adapter
	 */
	private function builder_adapter( $post_id ) {
		return Digispot_Builder_Registry::instance()->for_post( (int) $post_id );
	}

	private function render_score_dashboard( $post_id, $analysis ) {
		$score = isset( $analysis['overall_score'] ) ? $analysis['overall_score'] : 0;
		$grade = isset( $analysis['grade'] ) ? $analysis['grade'] : 'Not analyzed';
		$issues = isset( $analysis['issues'] ) ? $analysis['issues'] : array();

		// Determine color
		$color = '#94a3b8'; // Gray (not analyzed)
		if ( $score >= 90 ) {
			$color = '#00a32a'; // WP-native green
		} elseif ( $score >= 60 ) {
			$color = '#dba617'; // WP-native amber
		} elseif ( $score > 0 ) {
			$color = '#d63638'; // WP-native red
		}

		// Filter critical and warning issues
		$critical_issues = array_filter( $issues, function( $issue ) {
			return isset( $issue['severity'] ) && $issue['severity'] === 'critical' && $issue['score'] < 90;
		} );
		$warning_issues = array_filter( $issues, function( $issue ) {
			return isset( $issue['severity'] ) && $issue['severity'] === 'warning' && $issue['score'] < 90;
		} );

		// Get top 3 most critical issues
		usort( $critical_issues, function( $a, $b ) {
			return $a['score'] <=> $b['score'];
		} );
		$top_issues = array_slice( array_merge( $critical_issues, $warning_issues ), 0, 3 );

		$builder_adapter = $this->builder_adapter( $post_id );
		$is_builder      = 'core' !== $builder_adapter->id();
		$live_enabled    = digispot_live_score_enabled();
		?>
		<?php if ( $is_builder && $live_enabled ) : ?>
			<div class="digispot-live-builder-notice" style="margin-bottom: 12px; padding: 8px 12px; font-size: 12px; color: #674e00; background: #fcf9e8; border: 1px solid #f0e6b8; border-radius: 4px;">
				<?php if ( $builder_adapter->can_write() ) : ?>
					Open this page in <?php echo esc_html( $builder_adapter->label() ); ?> to see your score update while you edit.
				<?php else : ?>
					Content edits made in <?php echo esc_html( $builder_adapter->label() ); ?> are scored after you save. Meta fields still update live.
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<div class="digispot-score-summary" style="display: flex; align-items: center; gap: 20px; padding: 16px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; margin-bottom: 8px;">

			<!-- Score Circle -->
			<div class="score-circle-large" style="flex-shrink: 0;">
				<div data-live-circle style="width: 80px; height: 80px; border-radius: 50%; background: <?php echo esc_attr( $color ); ?>; display: flex; flex-direction: column; align-items: center; justify-content: center; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1);">
					<span data-live-score style="font-size: 28px; font-weight: bold; color: white; line-height: 1;"><?php echo esc_html( $score ); ?></span>
					<span style="font-size: 11px; color: white; opacity: 0.9; margin-top: 2px;">/100</span>
				</div>
			</div>

			<!-- Score Details -->
			<div class="score-details" style="flex: 1; min-width: 0;">
				<div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
					<h3 style="margin: 0; font-size: 16px; font-weight: 600; color: #111827;">
						SEO Grade: <span style="color: <?php echo esc_attr( $color ); ?>;" data-live-grade><?php echo esc_html( ucfirst( $grade ) ); ?></span>
					</h3>
					<?php if ( $live_enabled ) : ?>
						<span data-live-chip style="display: none; font-size: 10px; font-weight: 700; padding: 2px 8px; border-radius: 10px;"></span>
					<?php endif; ?>
					<?php if ( $live_enabled || $score > 0 ) : ?>
						<button type="button" class="button button-small digispot-refresh-score" style="height: 24px; padding: 0 8px; font-size: 11px;">
							<span class="dashicons dashicons-update" style="font-size: 14px; line-height: 24px;"></span> <?php echo $live_enabled ? 'Re-check' : 'Refresh'; ?>
						</button>
					<?php endif; ?>
				</div>

				<?php if ( $live_enabled ) : ?>
					<div data-live-hints style="display: flex; flex-wrap: wrap; gap: 4px; margin: 6px 0;"></div>
				<?php endif; ?>

				<div data-live-top-issues>
				<?php if ( ! empty( $top_issues ) ) : ?>
					<!-- Top 3 Issues (Compact Display) -->
					<div class="top-issues" style="margin-top: 8px;">
						<p style="margin: 0 0 6px 0; font-size: 12px; color: #6b7280; font-weight: 500;">Top Issues to Fix:</p>
						<div style="display: flex; flex-direction: column; gap: 4px;">
							<?php foreach ( $top_issues as $issue ) :
								$severity_color = $issue['severity'] === 'critical' ? '#d63638' : '#dba617';
								$severity_icon = $issue['severity'] === 'critical' ? '⚠️' : '⚡';
							?>
								<div style="display: flex; align-items: center; gap: 6px; font-size: 12px;">
									<span style="color: <?php echo esc_attr( $severity_color ); ?>; font-weight: 600;"><?php echo esc_html( $severity_icon ); ?></span>
									<span style="color: #374151; flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
										<?php echo esc_html( Digispot_Checker_Registry::instance()->name_of( $issue['checker_id'] ?? '', $issue['checker_name'] ) ); ?>
									</span>
									<span style="color: #6b7280; font-size: 11px; white-space: nowrap;">
										Score: <?php echo esc_html( $issue['score'] ); ?>/100
									</span>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				<?php elseif ( $score === 0 ) : ?>
					<p style="margin: 8px 0 0 0; font-size: 12px; color: #6b7280;">
						<span class="dashicons dashicons-info" style="font-size: 14px; vertical-align: middle;"></span>
						<?php echo $live_enabled
							? 'Start writing — your score appears as you type.'
							: 'SEO analysis will run automatically after you publish or update this post.'; ?>
					</p>
				<?php else : ?>
					<p style="margin: 8px 0 0 0; font-size: 12px; color: #00a32a; font-weight: 500;">
						✓ No critical issues found. Great job!
					</p>
				<?php endif; ?>
				</div>
			</div>

			<!-- Quick Actions -->
			<div class="score-actions" style="flex-shrink: 0;">
				<?php if ( $score > 0 ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=digispot-ai#/seo-audit/analysis/' . $post_id ) ); ?>"
					   class="button button-primary"
					   style="display: block; text-align: center; margin-bottom: 8px; white-space: nowrap;">
						View Full Report
					</a>
				<?php endif; ?>
				<button type="button" class="button digispot-ai-generate-all" style="display: block; width: 100%; white-space: nowrap;">
					<span class="dashicons dashicons-sparkles" style="font-size: 16px; vertical-align: middle;"></span> AI Generate All
				</button>
			</div>

		</div>
		<?php
	}

	/**
	 * Render SEO Metadata tab
	 *
	 * @param WP_Post $post     Post object
	 * @param array   $seo_data SEO data
	 */
	private function render_metadata_tab( $post, $seo_data ) {
		$meta_title = isset( $seo_data['meta_title'] ) ? $seo_data['meta_title'] : '';
		$meta_desc = isset( $seo_data['meta_description'] ) ? $seo_data['meta_description'] : '';
		$canonical = isset( $seo_data['canonical_url'] ) ? $seo_data['canonical_url'] : '';
		$robots = isset( $seo_data['meta_robots'] ) ? $seo_data['meta_robots'] : 'index,follow';
		$focus_keyword = isset( $seo_data['focus_keyword'] ) ? $seo_data['focus_keyword'] : '';

		?>
		<div class="digispot-metadata-fields" style="padding: 16px;">

			<!-- Meta Title -->
			<div class="digispot-field-group" style="margin-bottom: 20px;">
				<div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
					<label for="digispot_meta_title" style="font-weight: 600; color: #374151; font-size: 13px;">
						Meta Title
					</label>
					<button type="button" class="button-link digispot-ai-generate" data-field="meta_title" style="color: #7c3aed; font-size: 12px;">
						<span class="dashicons dashicons-sparkles" style="font-size: 14px; vertical-align: middle;"></span> AI Generate
					</button>
				</div>
				<input type="text"
					   id="digispot_meta_title"
					   name="digispot_meta_title"
					   class="large-text digispot-char-counter-field"
					   data-max-length="60"
					   value="<?php echo esc_attr( $meta_title ); ?>"
					   placeholder="<?php echo esc_attr( $post->post_title ); ?>"
					   style="width: 100%; padding: 8px; border: 1px solid #d1d5db; border-radius: 4px; font-size: 14px;" />
				<div class="digispot-field-footer" style="display: flex; justify-content: space-between; margin-top: 4px;">
					<span class="description" style="font-size: 11px; color: #6b7280;">Optimal: 50-60 characters</span>
					<span class="char-counter" style="font-size: 11px; font-weight: 600;">0 / 60</span>
				</div>
			</div>

			<!-- Meta Description -->
			<div class="digispot-field-group" style="margin-bottom: 20px;">
				<div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
					<label for="digispot_meta_description" style="font-weight: 600; color: #374151; font-size: 13px;">
						Meta Description
					</label>
					<button type="button" class="button-link digispot-ai-generate" data-field="meta_description" style="color: #7c3aed; font-size: 12px;">
						<span class="dashicons dashicons-sparkles" style="font-size: 14px; vertical-align: middle;"></span> AI Generate
					</button>
				</div>
				<textarea id="digispot_meta_description"
						  name="digispot_meta_description"
						  class="large-text digispot-char-counter-field"
						  data-max-length="160"
						  rows="3"
						  placeholder="Write a compelling meta description..."
						  style="width: 100%; padding: 8px; border: 1px solid #d1d5db; border-radius: 4px; font-size: 14px; resize: vertical;"><?php echo esc_textarea( $meta_desc ); ?></textarea>
				<div class="digispot-field-footer" style="display: flex; justify-content: space-between; margin-top: 4px;">
					<span class="description" style="font-size: 11px; color: #6b7280;">Optimal: 150-160 characters</span>
					<span class="char-counter" style="font-size: 11px; font-weight: 600;">0 / 160</span>
				</div>
			</div>

			<!-- Focus Keyword -->
			<div class="digispot-field-group" style="margin-bottom: 20px;">
				<div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
					<label for="digispot_focus_keyword" style="font-weight: 600; color: #374151; font-size: 13px;">
						Focus Keyword
					</label>
					<button type="button" class="button-link digispot-ai-generate" data-field="focus_keyword" style="color: #7c3aed; font-size: 12px;">
						<span class="dashicons dashicons-sparkles" style="font-size: 14px; vertical-align: middle;"></span> AI Generate
					</button>
				</div>
				<input type="text"
					   id="digispot_focus_keyword"
					   name="digispot_focus_keyword"
					   class="large-text"
					   value="<?php echo esc_attr( $focus_keyword ); ?>"
					   placeholder="e.g. wordpress seo plugin"
					   style="width: 100%; padding: 8px; border: 1px solid #d1d5db; border-radius: 4px; font-size: 14px;" />
				<p class="description" style="margin: 4px 0 0 0; font-size: 11px; color: #6b7280;">
					The main keyword you want to rank for with this content.
				</p>
			</div>

			<!-- Canonical URL -->
			<div class="digispot-field-group" style="margin-bottom: 20px;">
				<label for="digispot_canonical_url" style="display: block; font-weight: 600; color: #374151; font-size: 13px; margin-bottom: 6px;">
					Canonical URL
				</label>
				<input type="url"
					   id="digispot_canonical_url"
					   name="digispot_canonical_url"
					   class="large-text"
					   value="<?php echo esc_attr( $canonical ); ?>"
					   placeholder="<?php echo esc_url( get_permalink( $post->ID ) ); ?>"
					   style="width: 100%; padding: 8px; border: 1px solid #d1d5db; border-radius: 4px; font-size: 14px;" />
				<p class="description" style="margin: 4px 0 0 0; font-size: 11px; color: #6b7280;">
					Leave empty to use the permalink. Specify only if this content is a duplicate of another URL.
				</p>
			</div>

			<!-- Meta Robots -->
			<div class="digispot-field-group">
				<label for="digispot_meta_robots" style="display: block; font-weight: 600; color: #374151; font-size: 13px; margin-bottom: 6px;">
					Meta Robots
				</label>
				<select id="digispot_meta_robots"
						name="digispot_meta_robots"
						style="width: 100%; max-width: 400px; padding: 8px; border: 1px solid #d1d5db; border-radius: 4px; font-size: 14px;">
					<option value="index,follow" <?php selected( $robots, 'index,follow' ); ?>>Index, Follow (Default)</option>
					<option value="noindex,follow" <?php selected( $robots, 'noindex,follow' ); ?>>No Index, Follow</option>
					<option value="index,nofollow" <?php selected( $robots, 'index,nofollow' ); ?>>Index, No Follow</option>
					<option value="noindex,nofollow" <?php selected( $robots, 'noindex,nofollow' ); ?>>No Index, No Follow</option>
					<option value="noarchive" <?php selected( $robots, 'noarchive' ); ?>>No Archive</option>
					<option value="nosnippet" <?php selected( $robots, 'nosnippet' ); ?>>No Snippet</option>
					<option value="noimageindex" <?php selected( $robots, 'noimageindex' ); ?>>No Image Index</option>
					<?php
					// A value set elsewhere (bulk actions, the list dialog, an import) may
					// combine directives, e.g. "noindex,follow,noarchive". Keep it as the
					// selected option so saving this form never silently changes it.
					$listed_robots = array( 'index,follow', 'noindex,follow', 'index,nofollow', 'noindex,nofollow', 'noarchive', 'nosnippet', 'noimageindex' );
					if ( '' !== (string) $robots && ! in_array( $robots, $listed_robots, true ) ) :
						?>
						<option value="<?php echo esc_attr( $robots ); ?>" selected><?php echo esc_html( sprintf( /* translators: %s: robots directives */ __( 'Current setting: %s', 'digispot-ai' ), $robots ) ); ?></option>
					<?php endif; ?>
				</select>
				<p class="description" style="margin: 4px 0 0 0; font-size: 11px; color: #6b7280;">
					Control how search engines crawl and index this page.
				</p>
			</div>

		</div>
		<?php
	}

	/**
	 * Render Schema Markup tab
	 *
	 * @param WP_Post $post     Post object
	 * @param array   $seo_data SEO data
	 */
	private function render_schema_tab( $post, $seo_data ) {
		// Get page schema configuration from hierarchical system
		// Same config the front end renders from (a table row, else legacy
		// hand-written markup). No config at all means the page gets
		// auto-generated schema, so the checkbox starts ticked.
		$page_config = Digispot_Page_Schema_Manager::get_page_schema_with_fallback( $post->ID );
		$schema_mode = $page_config ? $page_config['schema_mode'] : 'site_and_page';
		$auto_generate = $page_config ? (bool) $page_config['auto_generate'] : true;
		$schema_json = '';
		if ( $page_config && ! empty( $page_config['schema_json'] ) ) {
			$schema_json = wp_json_encode( $page_config['schema_json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		}

		// Check if site schema is configured
		$site_schema_config = get_option( 'digispot_schema_config' );
		$site_schema_exists = ! empty( $site_schema_config['schema_source'] );

		// Resolve which type this page uses and why, so the dropdown can say
		// where its default came from instead of silently pre-selecting one.
		require_once dirname( __FILE__ ) . '/page-schema/class-schema-types.php';
		$schema_fields = get_post_meta( $post->ID, '_digispot_schema_fields', true );
		$schema_fields = is_array( $schema_fields ) ? $schema_fields : array();

		$selected_type = ! empty( $schema_fields['type'] ) ? $schema_fields['type'] : '';
		$template_type = Digispot_Page_Schema_Manager::resolve_template_type( $post );
		$default_type  = $this->get_schema_type_for_post_type( $post->post_type );

		if ( $selected_type ) {
			$type_origin = 'Set on this page.';
		} elseif ( $template_type ) {
			$type_origin = sprintf( 'Defaulting to %s from a site-wide template rule.', $template_type );
		} else {
			$type_origin = sprintf( 'Defaulting to %s for the "%s" post type.', $default_type, $post->post_type );
		}

		$type_groups = array();
		$group_names = array(
			'content'  => __( 'Content', 'digispot-ai' ),
			'page'     => __( 'Page', 'digispot-ai' ),
			'rich'     => __( 'Rich results', 'digispot-ai' ),
			'business' => __( 'Business', 'digispot-ai' ),
			'commerce' => __( 'Products & reviews', 'digispot-ai' ),
		);
		$type_defs   = Digispot_Schema_Types::definitions();
		foreach ( Digispot_Schema_Types::assignable() as $type ) {
			$group = isset( $group_names[ $type_defs[ $type ]['group'] ] ) ? $group_names[ $type_defs[ $type ]['group'] ] : __( 'Other', 'digispot-ai' );
			$type_groups[ $group ][ $type ] = $type_defs[ $type ]['label'];
		}

		?>
		<div class="digispot-schema-fields" style="padding: 16px;">

			<!-- Schema Mode Selection -->
			<div class="digispot-field-group" style="margin-bottom: 20px;">
				<label style="display: block; font-weight: 600; color: #374151; font-size: 13px; margin-bottom: 8px;">
					Schema Mode
				</label>

				<div style="display: flex; flex-direction: column; gap: 10px;">
					<label style="display: flex; align-items: start; gap: 8px; padding: 10px; border: 1px solid #d1d5db; border-radius: 4px; cursor: pointer; background: white;">
						<input type="radio" name="digispot_schema_mode" value="site_only" <?php checked( $schema_mode, 'site_only' ); ?> style="margin-top: 2px;" />
						<div style="flex: 1;">
							<strong style="display: block; color: #111827; font-size: 13px;">Site Schema Only</strong>
							<small style="color: #6b7280; font-size: 11px;">Use only organization/business schema from site settings</small>
							<?php if ( ! $site_schema_exists ) : ?>
								<span style="display: block; color: #dc3232; font-size: 11px; margin-top: 4px;">⚠️ No site schema configured</span>
							<?php endif; ?>
						</div>
					</label>

					<label style="display: flex; align-items: start; gap: 8px; padding: 10px; border: 1px solid #d1d5db; border-radius: 4px; cursor: pointer; background: white;">
						<input type="radio" name="digispot_schema_mode" value="site_and_page" <?php checked( $schema_mode, 'site_and_page' ); ?> style="margin-top: 2px;" />
						<div style="flex: 1;">
							<strong style="display: block; color: #111827; font-size: 13px;">Site Schema + Page Schema (Recommended)</strong>
							<small style="color: #6b7280; font-size: 11px;">Combines organization schema with page-specific schema (Article/Product/WebPage)</small>
						</div>
					</label>

					<label style="display: flex; align-items: start; gap: 8px; padding: 10px; border: 1px solid #d1d5db; border-radius: 4px; cursor: pointer; background: white;">
						<input type="radio" name="digispot_schema_mode" value="page_only" <?php checked( $schema_mode, 'page_only' ); ?> style="margin-top: 2px;" />
						<div style="flex: 1;">
							<strong style="display: block; color: #111827; font-size: 13px;">Page Schema Only (Override)</strong>
							<small style="color: #6b7280; font-size: 11px;">Use only page-specific schema, exclude site schema</small>
						</div>
					</label>
				</div>
			</div>

			<?php
			$digispot_locations = function_exists( 'digispot_local_locations' ) ? digispot_local_locations() : array( 'list' => array(), 'site' => 0 );
			if ( ! empty( $digispot_locations['list'] ) ) :
				$digispot_site_loc = $digispot_locations['site'] && isset( $digispot_locations['list'][ $digispot_locations['site'] ] ) ? $digispot_locations['list'][ $digispot_locations['site'] ] : get_bloginfo( 'name' );
				$digispot_page_loc = (int) get_post_meta( $post->ID, '_digispot_local_location', true );
				?>
			<!-- Branch location (adds that location's LocalBusiness to this page) -->
			<div class="digispot-field-group" style="margin-bottom: 20px;">
				<label for="digispot_local_location" style="display: block; font-weight: 600; color: #374151; font-size: 13px; margin-bottom: 8px;">
					<?php esc_html_e( 'Location', 'digispot-ai' ); ?>
				</label>
				<select name="digispot_local_location" id="digispot_local_location" style="min-width: 260px;">
					<?php /* translators: %s: the site's own business / location name */ ?>
					<option value="0"><?php echo esc_html( sprintf( __( 'Site default (%s)', 'digispot-ai' ), $digispot_site_loc ) ); ?></option>
					<?php foreach ( $digispot_locations['list'] as $digispot_loc_id => $digispot_loc_name ) : ?>
						<?php if ( $digispot_loc_id !== $digispot_locations['site'] ) : ?>
							<option value="<?php echo esc_attr( $digispot_loc_id ); ?>" <?php selected( $digispot_page_loc, $digispot_loc_id ); ?>><?php echo esc_html( $digispot_loc_name ); ?></option>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
				<p style="margin: 6px 0 0; color: #6b7280; font-size: 12px;"><?php esc_html_e( 'For a branch page: adds that location’s LocalBusiness (address, hours, phone) to this page’s schema.', 'digispot-ai' ); ?></p>
			</div>
			<?php endif; ?>

			<!-- Auto-generate Option -->
			<div class="digispot-field-group" style="margin-bottom: 20px; <?php echo esc_attr( $schema_mode === 'site_only' ? 'display:none;' : '' ); ?>" id="digispot-page-schema-options">
				<label style="display: flex; align-items: center; gap: 8px;">
					<input type="checkbox" name="digispot_auto_generate_schema" value="1" <?php checked( $auto_generate ); ?> id="digispot_auto_generate_schema" />
					<strong style="color: #374151; font-size: 13px;">Auto-generate page schema from content</strong>
				</label>
				<p class="description" style="margin: 4px 0 0 24px; font-size: 11px; color: #6b7280;">
					Automatically creates <?php echo esc_html( $this->get_schema_type_for_post_type( $post->post_type ) ); ?> schema from your post content.
				</p>
			</div>

			<!-- Schema Type + AI generation -->
			<div class="digispot-field-group" style="margin-bottom: 20px; <?php echo esc_attr( $schema_mode === 'site_only' ? 'display:none;' : '' ); ?>" id="digispot-schema-type-group">
				<label for="digispot_schema_type" style="display: block; font-weight: 600; color: #374151; font-size: 13px; margin-bottom: 8px;">
					Schema Type
				</label>

				<select name="digispot_schema_type" id="digispot_schema_type"
						style="width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 4px; font-size: 13px;">
					<option value=""><?php echo esc_html( sprintf( 'Automatic (%s)', $template_type ? $template_type : $default_type ) ); ?></option>
					<?php foreach ( $type_groups as $group_label => $group_types ) : ?>
					<optgroup label="<?php echo esc_attr( $group_label ); ?>">
						<?php foreach ( $group_types as $type => $type_label ) : ?>
							<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $selected_type, $type ); ?>><?php echo esc_html( $type_label ); ?></option>
						<?php endforeach; ?>
					</optgroup>
					<?php endforeach; ?>
				</select>

				<p class="description" style="margin: 6px 0 0 0; font-size: 11px; color: #6b7280;">
					<?php echo esc_html( $type_origin ); ?>
				</p>

				<button type="button" class="button button-secondary digispot-schema-ai-generate"
						style="margin-top: 10px; width: 100%; height: 32px; font-size: 12px;">
					✨ Generate with AI from page content
				</button>

				<div class="digispot-schema-ai-status"
					 style="margin-top: 8px; padding: 8px 12px; border-radius: 4px; font-size: 12px; display: none;"></div>

				<p class="description" style="margin: 8px 0 0 0; font-size: 11px; color: #6b7280;">
					AI reads this page's content and fills the fields the selected type needs.
					Structured data must describe what is visible on the page, so anything the
					content does not state is left empty rather than invented.
				</p>
			</div>

			<!-- Custom Schema JSON -->
			<div class="digispot-field-group" style="<?php echo esc_attr( $auto_generate || $schema_mode === 'site_only' ? 'display:none;' : '' ); ?>" id="digispot-custom-schema-json">
				<div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
					<label for="digispot_schema_markup" style="font-weight: 600; color: #374151; font-size: 13px;">
						Custom Page Schema (JSON-LD)
					</label>
					<div class="schema-tools" style="display: flex; gap: 8px;">
						<button type="button" class="button button-small digispot-schema-validate" style="height: 28px; padding: 0 10px; font-size: 12px;">
							Validate
						</button>
						<button type="button" class="button button-small digispot-schema-format" style="height: 28px; padding: 0 10px; font-size: 12px;">
							Format
						</button>
						<button type="button" class="button button-small digispot-schema-example" style="height: 28px; padding: 0 10px; font-size: 12px;">
							Load Example
						</button>
					</div>
				</div>

				<textarea id="digispot_schema_markup"
						  name="digispot_schema_markup"
						  class="large-text code"
						  rows="12"
						  placeholder='{"@context": "https://schema.org", "@type": "Article", ...}'
						  style="width: 100%; padding: 10px; border: 1px solid #d1d5db; border-radius: 4px; font-family: monospace; font-size: 13px; resize: vertical;"><?php echo esc_textarea( $schema_json ); ?></textarea>

				<div class="schema-status" style="margin-top: 8px; padding: 8px 12px; border-radius: 4px; font-size: 12px; display: none;"></div>

				<p class="description" style="margin: 8px 0 0 0; font-size: 11px; color: #6b7280;">
					ℹ️ This schema applies only to this page.
					<a href="https://schema.org/" target="_blank" style="color: #2563eb;">Learn more about Schema.org</a>
				</p>
			</div>

			<?php if ( ! $site_schema_exists ) : ?>
				<div style="background: #fff3cd; border: 1px solid #ffc107; padding: 12px; border-radius: 4px; margin-top: 16px;">
					<p style="margin: 0; font-size: 12px; color: #856404;">
						<strong>💡 Tip:</strong> No site-level schema configured.
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=digispot-ai#/site-settings' ) ); ?>" style="color: #0073aa;">Configure site schema</a>
						for better SEO (Organization/LocalBusiness).
					</p>
				</div>
			<?php endif; ?>

		</div>
		<?php
	}

	/**
	 * Get schema type for post type.
	 *
	 * @param string $post_type Post type
	 * @return string Schema type
	 */
	private function get_schema_type_for_post_type( $post_type ) {
		$types = array(
			'post'    => 'Article',
			'page'    => 'WebPage',
			'product' => 'Product',
		);

		return isset( $types[ $post_type ] ) ? $types[ $post_type ] : 'WebPage';
	}

	/**
	 * Render Social Cards tab
	 *
	 * @param WP_Post $post     Post object
	 * @param array   $seo_data SEO data
	 */
	private function render_social_tab( $post, $seo_data ) {
		$social_image = isset( $seo_data['social_cards_image'] ) ? $seo_data['social_cards_image'] : array();
		$image_url = isset( $social_image['url'] ) ? $social_image['url'] : '';
		$image_alt = isset( $social_image['alt'] ) ? $social_image['alt'] : '';

		// Get meta title/desc for preview
		$meta_title = isset( $seo_data['meta_title'] ) ? $seo_data['meta_title'] : $post->post_title;
		$meta_desc = isset( $seo_data['meta_description'] ) ? $seo_data['meta_description'] : '';

		?>
		<div class="digispot-social-fields" style="padding: 16px;">

			<!-- Preview Cards -->
			<div class="social-previews" style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 24px;">

				<!-- Facebook Preview -->
				<div class="social-preview-card" style="border: 1px solid #e5e7eb; border-radius: 8px; overflow: hidden; background: white;">
					<div style="padding: 8px 12px; background: #f3f4f6; border-bottom: 1px solid #e5e7eb; font-size: 11px; font-weight: 600; color: #6b7280;">
						📘 Facebook Preview
					</div>
					<div class="preview-content">
						<?php if ( $image_url ) : ?>
							<img src="<?php echo esc_url( $image_url ); ?>" alt="" style="width: 100%; height: 180px; object-fit: cover; display: block;" />
						<?php else : ?>
							<div style="width: 100%; height: 180px; background: #f3f4f6; display: flex; align-items: center; justify-content: center; color: #9ca3af; font-size: 13px;">
								🖼️ No image selected
							</div>
						<?php endif; ?>
						<div style="padding: 12px;">
							<div class="preview-title" style="font-size: 14px; font-weight: 600; color: #111827; margin-bottom: 4px; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;">
								<?php echo esc_html( $meta_title ); ?>
							</div>
							<div class="preview-desc" style="font-size: 12px; color: #6b7280; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;">
								<?php echo esc_html( $meta_desc ?: 'Meta description will appear here...' ); ?>
							</div>
							<div style="font-size: 11px; color: #9ca3af; margin-top: 6px; text-transform: uppercase;">
								<?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>
							</div>
						</div>
					</div>
				</div>

				<!-- Twitter Preview -->
				<div class="social-preview-card" style="border: 1px solid #e5e7eb; border-radius: 8px; overflow: hidden; background: white;">
					<div style="padding: 8px 12px; background: #f3f4f6; border-bottom: 1px solid #e5e7eb; font-size: 11px; font-weight: 600; color: #6b7280;">
						🐦 Twitter Preview
					</div>
					<div class="preview-content">
						<?php if ( $image_url ) : ?>
							<img src="<?php echo esc_url( $image_url ); ?>" alt="" style="width: 100%; height: 180px; object-fit: cover; display: block;" />
						<?php else : ?>
							<div style="width: 100%; height: 180px; background: #f3f4f6; display: flex; align-items: center; justify-content: center; color: #9ca3af; font-size: 13px;">
								🖼️ No image selected
							</div>
						<?php endif; ?>
						<div style="padding: 12px;">
							<div class="preview-title" style="font-size: 14px; font-weight: 600; color: #111827; margin-bottom: 4px; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;">
								<?php echo esc_html( $meta_title ); ?>
							</div>
							<div class="preview-desc" style="font-size: 12px; color: #6b7280; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;">
								<?php echo esc_html( $meta_desc ?: 'Meta description will appear here...' ); ?>
							</div>
							<div style="font-size: 11px; color: #9ca3af; margin-top: 6px;">
								<?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>
							</div>
						</div>
					</div>
				</div>

			</div>

			<!-- Image Selector -->
			<div class="digispot-field-group">
				<label style="display: block; font-weight: 600; color: #374151; font-size: 13px; margin-bottom: 8px;">
					Social Cards Image
				</label>

				<div class="image-selector" style="border: 1px dashed #d1d5db; border-radius: 8px; padding: 20px; text-align: center; background: #f9fafb;">
					<?php if ( $image_url ) : ?>
						<div class="selected-image-preview">
							<img src="<?php echo esc_url( $image_url ); ?>" alt="" style="max-width: 300px; max-height: 200px; border-radius: 4px; margin-bottom: 12px;" />
							<input type="hidden" name="digispot_social_image_url" value="<?php echo esc_url( $image_url ); ?>" />
							<input type="hidden" name="digispot_social_image_alt" value="<?php echo esc_attr( $image_alt ); ?>" />
							<div>
								<button type="button" class="button digispot-select-image">Change Image</button>
								<button type="button" class="button-link digispot-remove-image" style="color: #ef4444; margin-left: 8px;">Remove</button>
							</div>
						</div>
					<?php else : ?>
						<div class="no-image-placeholder">
							<span class="dashicons dashicons-format-image" style="font-size: 48px; color: #d1d5db; margin-bottom: 8px;"></span>
							<p style="margin: 0 0 12px 0; color: #6b7280; font-size: 13px;">No social cards image selected</p>
							<input type="hidden" name="digispot_social_image_url" value="" />
							<input type="hidden" name="digispot_social_image_alt" value="" />
							<button type="button" class="button button-primary digispot-select-image">Select Image</button>
						</div>
					<?php endif; ?>
				</div>

				<p class="description" style="margin: 8px 0 0 0; font-size: 11px; color: #6b7280;">
					Recommended size: 1200 x 630 pixels. This image will be shown when sharing on Facebook, Twitter, LinkedIn, etc.
				</p>
			</div>

		</div>
		<?php
	}

	/**
	 * Render SEO Analysis tab (full detailed report)
	 *
	 * @param int   $post_id  Post ID
	 * @param array $analysis Analysis data
	 */
	private function render_analysis_tab( $post_id, $analysis ) {
		$issues = isset( $analysis['issues'] ) ? $analysis['issues'] : array();

		// Group issues by pack (1.0.1) -- get_analysis() stamps `pack` onto
		// every issue already; the registry fallback only covers a row from
		// before that (or a checker id no longer loaded).
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/packs.php';
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/audit/class-checker-registry.php';
		$groups = array(); // pack id => array('label' => ..., 'order' => ..., 'issues' => [...]).
		foreach ( $issues as $issue ) {
			$pack = $issue['pack'] ?? '';
			if ( '' === $pack ) {
				$pack = Digispot_Checker_Registry::instance()->pack_of( $issue['checker_id'] ?? '' );
			}
			$manifest = Digispot_Audit_Packs::get( $pack );
			if ( ! isset( $groups[ $pack ] ) ) {
				$groups[ $pack ] = array(
					'label'  => $manifest ? $manifest['label'] : ucfirst( $pack ),
					'order'  => $manifest ? (int) ( $manifest['order'] ?? 0 ) : 999,
					'issues' => array(),
				);
			}
			$groups[ $pack ]['issues'][] = $issue;
		}
		uasort( $groups, static fn( $a, $b ) => $a['order'] <=> $b['order'] );
		$issues_by_category = array();
		foreach ( $groups as $group ) {
			$issues_by_category[ $group['label'] ] = $group['issues'];
		}

		?>
		<div class="digispot-analysis-results" data-live-issues style="padding: 16px;">

			<?php if ( empty( $issues ) ) : ?>
				<div style="text-align: center; padding: 40px 20px; background: #f0fdf4; border: 1px solid #86efac; border-radius: 8px;">
					<span class="dashicons dashicons-yes-alt" style="font-size: 48px; color: #10b981; margin-bottom: 12px;"></span>
					<h3 style="margin: 0 0 8px 0; color: #065f46; font-size: 16px;">SEO Analysis Not Available Yet</h3>
					<p style="margin: 0; color: #047857; font-size: 13px;">Analysis will run automatically after you publish or update this post.</p>
				</div>
			<?php else : ?>

				<?php foreach ( $issues_by_category as $category => $category_issues ) : ?>
					<div class="category-section" style="margin-bottom: 24px;">
						<h3 style="margin: 0 0 12px 0; padding-bottom: 8px; border-bottom: 2px solid #e5e7eb; color: #111827; font-size: 15px;">
							<?php echo esc_html( $category ); ?>
						</h3>

						<div class="issues-list" style="display: flex; flex-direction: column; gap: 12px;">
							<?php foreach ( $category_issues as $issue ) :
								$score = isset( $issue['score'] ) ? $issue['score'] : 0;
								$severity = isset( $issue['severity'] ) ? $issue['severity'] : 'info';

								// Determine colors
								$score_color = '#94a3b8';
								if ( $score >= 90 ) {
									$score_color = '#00a32a';
								} elseif ( $score >= 60 ) {
									$score_color = '#dba617';
								} elseif ( $score > 0 ) {
									$score_color = '#d63638';
								}

								$severity_badge_color = '#e0e7ff';
								$severity_text_color = '#4338ca';
								if ( $severity === 'critical' ) {
									$severity_badge_color = '#fee2e2';
									$severity_text_color = '#991b1b';
								} elseif ( $severity === 'warning' ) {
									$severity_badge_color = '#fef3c7';
									$severity_text_color = '#92400e';
								}
							?>
								<div class="issue-item" style="display: flex; align-items: start; gap: 12px; padding: 12px; background: white; border: 1px solid #e5e7eb; border-radius: 6px;">

									<!-- Score Badge -->
									<div class="issue-score" style="flex-shrink: 0;">
										<div style="width: 48px; height: 48px; border-radius: 50%; background: <?php echo esc_attr( $score_color ); ?>; display: flex; align-items: center; justify-content: center;">
											<span style="font-size: 16px; font-weight: bold; color: white;"><?php echo esc_html( $score ); ?></span>
										</div>
									</div>

									<!-- Issue Details -->
									<div class="issue-details" style="flex: 1; min-width: 0;">
										<div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
											<h4 style="margin: 0; font-size: 14px; font-weight: 600; color: #111827;">
												<?php echo esc_html( Digispot_Checker_Registry::instance()->name_of( $issue['checker_id'] ?? '', $issue['checker_name'] ) ); ?>
											</h4>
											<span style="display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 10px; font-weight: 600; text-transform: uppercase; background: <?php echo esc_attr( $severity_badge_color ); ?>; color: <?php echo esc_attr( $severity_text_color ); ?>;">
												<?php echo esc_html( $severity ); ?>
											</span>
										</div>

										<?php if ( ! empty( $issue['message'] ) ) : ?>
											<p style="margin: 0 0 6px 0; font-size: 13px; color: #374151;">
												<?php echo esc_html( $issue['message'] ); ?>
											</p>
										<?php endif; ?>

										<?php if ( ! empty( $issue['recommendation'] ) ) : ?>
											<p style="margin: 0; font-size: 12px; color: #6b7280; padding: 8px 12px; background: #f9fafb; border-left: 3px solid #3b82f6; border-radius: 4px;">
												<strong style="color: #1f2937;">Recommendation:</strong> <?php echo esc_html( $issue['recommendation'] ); ?>
											</p>
										<?php endif; ?>
									</div>

								</div>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endforeach; ?>

			<?php endif; ?>

		</div>
		<?php
	}

	/**
	 * Get SEO data for a post
	 *
	 * @param int $post_id Post ID
	 * @return array SEO data
	 */
	private function get_seo_data( $post_id ) {
		$social_image = get_post_meta( $post_id, '_digispot_social_cards_image', true );

		return array(
			'meta_title'         => get_post_meta( $post_id, '_digispot_meta_title', true ),
			'meta_description'   => get_post_meta( $post_id, '_digispot_meta_description', true ),
			'canonical_url'      => get_post_meta( $post_id, '_digispot_canonical_url', true ),
			'meta_robots'        => get_post_meta( $post_id, '_digispot_meta_robots', true ),
			'schema_markup'      => get_post_meta( $post_id, '_digispot_schema_markup', true ),
			'focus_keyword'      => get_post_meta( $post_id, '_digispot_focus_keyword', true ),
			'social_cards_image' => is_array( $social_image ) ? $social_image : array(),
		);
	}

	/**
	 * Get SEO analysis data for a post
	 *
	 * @param int $post_id Post ID
	 * @return array Analysis data
	 */
	private function get_analysis_data( $post_id ) {
		global $wpdb;

		$table_analysis = $wpdb->prefix . 'digispot_seo_analysis';
		$table_issues = $wpdb->prefix . 'digispot_seo_issues';

		// Get overall score
		$analysis = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT overall_score, grade FROM $table_analysis WHERE post_id = %d",
				$post_id
			),
			ARRAY_A
		);

		// Get all issues
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		$issues = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT checker_id, checker_name, category, severity, score, message, recommendation
				 FROM $table_issues
				 WHERE post_id = %d
				 ORDER BY
					 CASE severity
						 WHEN 'critical' THEN 1
						 WHEN 'warning' THEN 2
						 ELSE 3
					 END,
					 score ASC",
				$post_id
			),
			ARRAY_A
		);

		return array(
			'overall_score' => isset( $analysis['overall_score'] ) ? $analysis['overall_score'] : 0,
			'grade'         => isset( $analysis['grade'] ) ? $analysis['grade'] : 'Not analyzed',
			'issues'        => $issues,
		);
	}

	/**
	 * Save metabox data
	 *
	 * @param int     $post_id Post ID
	 * @param WP_Post $post    Post object
	 */
	public function save_metabox_data( $post_id, $post ) {
		// Verify nonce
		if ( ! isset( $_POST['digispot_seo_metabox_nonce'] ) ||
			 ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['digispot_seo_metabox_nonce'] ) ), 'digispot_seo_metabox' ) ) {
			return;
		}

		// Check autosave
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Check permissions
		if ( ! Digispot_Role_Manager::can_edit_post_seo( $post_id ) ) {
			return;
		}

		// Save basic meta fields
		$fields = array(
			'digispot_meta_title'       => '_digispot_meta_title',
			'digispot_meta_description' => '_digispot_meta_description',
			'digispot_canonical_url'    => '_digispot_canonical_url',
			'digispot_meta_robots'      => '_digispot_meta_robots',
			'digispot_focus_keyword'    => '_digispot_focus_keyword',
		);

		foreach ( $fields as $field => $meta_key ) {
			if ( isset( $_POST[ $field ] ) ) {
				$value = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );

				// Title and description may hold %variables% (Titles & meta), which
				// sanitize_text_field() would mangle (%category% → "tegory%").
				if ( in_array( $field, array( 'digispot_meta_title', 'digispot_meta_description' ), true ) ) {
					$value = Digispot_Template_Store::clean_text( wp_unslash( $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_text() strips tags and control whitespace.
				}

				if ( '' === $value ) {
					// Empty means "use the automatic value" — store nothing.
					delete_post_meta( $post_id, $meta_key );
				} elseif ( '_digispot_meta_robots' === $meta_key && 'index,follow' === $value && ! metadata_exists( 'post', $post_id, $meta_key ) ) {
					// The default; nothing to record.
					continue;
				} else {
					// update_post_meta() unslashes; re-slash so a literal backslash survives.
					update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
				}
			}
		}

		if ( isset( $_POST['digispot_local_location'] ) && function_exists( 'digispot_set_page_location' ) ) {
			digispot_set_page_location( $post_id, absint( $_POST['digispot_local_location'] ) );
		}

		// Save schema configuration to hierarchical system
		$schema_mode = isset( $_POST['digispot_schema_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['digispot_schema_mode'] ) ) : 'site_and_page';
		$auto_generate = isset( $_POST['digispot_auto_generate_schema'] ) ? true : false;
		// JSON text: strip tags/NULs here, then json_decode() + sanitize_schema_json() validate the structure and values.
		$schema_json = isset( $_POST['digispot_schema_markup'] ) ? sanitize_textarea_field( wp_unslash( $_POST['digispot_schema_markup'] ) ) : '';

		// Validate schema mode
		if ( ! in_array( $schema_mode, Digispot_Page_Schema_Manager::VALID_MODES, true ) ) {
			Digispot_Logger::warning( "Digispot AI: Invalid schema mode '{$schema_mode}' for post {$post_id}, defaulting to site_and_page" );
			$schema_mode = 'site_and_page';
		}

		// Persist the chosen schema type on the page itself. This is what makes
		// the page authoritative over site-wide template rules — the resolution
		// order in auto_generate_schema() reads this meta before any rule.
		require_once dirname( __FILE__ ) . '/page-schema/class-schema-types.php';
		$selected_type = isset( $_POST['digispot_schema_type'] ) ? sanitize_text_field( wp_unslash( $_POST['digispot_schema_type'] ) ) : '';
		$known_types   = Digispot_Schema_Types::assignable();

		$stored_fields = get_post_meta( $post_id, '_digispot_schema_fields', true );
		$stored_fields = is_array( $stored_fields ) ? $stored_fields : array();

		if ( $selected_type && in_array( $selected_type, $known_types, true ) ) {
			$stored_fields['type'] = $selected_type;
			update_post_meta( $post_id, '_digispot_schema_fields', $stored_fields );
		} elseif ( '' === $selected_type && isset( $stored_fields['type'] ) ) {
			// "Automatic" selected: drop the page override so template rules and
			// post-type defaults take over again, but keep any filled field values.
			unset( $stored_fields['type'] );
			update_post_meta( $post_id, '_digispot_schema_fields', $stored_fields );
		}

		// Prepare schema data
		$schema_data = array(
			'schema_mode'   => $schema_mode,
			'auto_generate' => $auto_generate,
		);

		// Validate and parse JSON if provided
		if ( ! empty( $schema_json ) && ! $auto_generate ) {
			$decoded = json_decode( $schema_json, true );
			if ( json_last_error() === JSON_ERROR_NONE ) {
				$decoded = Digispot_Page_Schema_Manager::sanitize_schema_json( $decoded );
				$schema_data['schema_json'] = $decoded;
				$schema_data['schema_type'] = isset( $decoded['@type'] ) ? $decoded['@type'] : null;
				// Clear schema error if successfully parsed
				delete_post_meta( $post_id, '_digispot_schema_error' );
			} else {
				// Invalid JSON, store error
				update_post_meta( $post_id, '_digispot_schema_error', 'Invalid JSON: ' . json_last_error_msg() );
				// Don't return, continue saving other data
			}
		} else {
			// Auto-generate or empty
			$schema_data['schema_json'] = null;
			$schema_data['schema_type'] = $this->get_schema_type_for_post_type( $post->post_type );
			// Clear schema error
			delete_post_meta( $post_id, '_digispot_schema_error' );
		}

		// Save only when the schema tab actually changed. Re-saving an untouched
		// form must not turn a page's automatic schema into a stored row, or
		// replace hand-written (legacy) markup.
		$current = Digispot_Page_Schema_Manager::get_page_schema_with_fallback( $post_id );
		$current_mode = $current ? (string) $current['schema_mode'] : 'site_and_page';
		$current_auto = $current ? (bool) $current['auto_generate'] : true;
		$current_json = ( $current && ! empty( $current['schema_json'] ) ) ? wp_json_encode( $current['schema_json'] ) : '';
		$posted_json  = ! empty( $schema_data['schema_json'] ) ? wp_json_encode( $schema_data['schema_json'] ) : '';
		$unchanged    = $schema_mode === $current_mode
			&& $auto_generate === $current_auto
			&& ( $auto_generate || $posted_json === $current_json );
		if ( ! $unchanged ) {
			Digispot_Page_Schema_Manager::save_page_schema( $post_id, $schema_data );
		}

		// Save social image
		if ( isset( $_POST['digispot_social_image_url'] ) ) {
			$social_image = array(
				'url'    => esc_url_raw( wp_unslash( $_POST['digispot_social_image_url'] ) ),
				'alt'    => isset( $_POST['digispot_social_image_alt'] ) ? sanitize_text_field( wp_unslash( $_POST['digispot_social_image_alt'] ) ) : '',
				'width'  => isset( $_POST['digispot_social_image_width'] ) ? absint( $_POST['digispot_social_image_width'] ) : 0,
				'height' => isset( $_POST['digispot_social_image_height'] ) ? absint( $_POST['digispot_social_image_height'] ) : 0,
			);
			if ( '' === $social_image['url'] ) {
				delete_post_meta( $post_id, '_digispot_social_cards_image' );
			} else {
				update_post_meta( $post_id, '_digispot_social_cards_image', $social_image );
			}
		}

		// Queue re-analysis
		do_action( 'digispot_queue_analysis', $post_id );
	}

	/**
	 * Enqueue metabox assets
	 *
	 * @param string $hook Current admin page hook
	 */
	public function enqueue_assets( $hook ) {
		// Only load on post edit screens
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ) ) ) {
			return;
		}

		// Enqueue WordPress media library
		wp_enqueue_media();

		// Enqueue custom CSS
		wp_add_inline_style( 'wp-admin', $this->get_inline_css() );

		// REST endpoint + nonce for the schema AI-generate button. Added as its
		// own inline script because get_inline_js() is a static string.
		wp_add_inline_script(
			'jquery',
			'window.digispotSeoMetabox = ' . wp_json_encode(
				array(
					'apiUrl' => rest_url( 'digispot-ai/v1/' ),
					'nonce'  => wp_create_nonce( 'wp_rest' ),
					'postId' => get_the_ID(),
				)
			) . ';',
			'before'
		);

		// Live score bootstrap — same shape as the Gutenberg sidebar's, built
		// once by digispot_live_score_bootstrap_data() (includes/core/module-helpers.php).
		// get_inline_js() needs the enabled flag even on a block-editor screen
		// (where the metabox itself isn't registered — see add_seo_metabox() —
		// but enqueue_assets() still runs) so the 'Refresh'/'Re-check' choice
		// stays correct if a filter ever changes mid-request; it's cheap.
		global $post;
		$live_score_data = digispot_live_score_bootstrap_data( $post );
		$live_enabled    = ! empty( $live_score_data['enabled'] );

		// Enqueue custom JS
		wp_add_inline_script( 'jquery', $this->get_inline_js( $live_enabled ) );

		// Only when the metabox is actually rendered for this post (the block
		// editor renders its own sidebar panel instead — see add_seo_metabox()).
		if ( $post && ! ( function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) ) {
			wp_add_inline_script( 'jquery', 'window.digispotLiveScore = ' . wp_json_encode( $live_score_data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );

			$classic_js_file = DIGISPOT_AI_PLUGIN_DIR . 'admin/js/digispot-ai-classic-editor.js';
			wp_enqueue_script(
				'digispot-ai-classic-editor',
				DIGISPOT_AI_PLUGIN_URL . 'admin/js/digispot-ai-classic-editor.js',
				array( 'jquery', 'wp-i18n' ),
				file_exists( $classic_js_file ) ? filemtime( $classic_js_file ) : DIGISPOT_AI_VERSION,
				true
			);
			Digispot_Script_Translations::set( 'digispot-ai-classic-editor' );
		}
	}

	/**
	 * Get inline CSS for metabox
	 *
	 * @return string CSS code
	 */
	private function get_inline_css() {
		return '
		.digispot-metabox-wrapper {
			background: white;
			margin: -6px -12px -12px -12px;
		}
		.digispot-tab-nav {
			display: flex;
			border-bottom: 1px solid #e5e7eb;
			background: #f9fafb;
			padding: 0;
			margin: 0;
		}
		.digispot-tab-btn {
			flex: 1;
			padding: 12px 16px;
			border: none;
			background: transparent;
			cursor: pointer;
			font-size: 13px;
			font-weight: 500;
			color: #6b7280;
			transition: all 0.2s;
			display: flex;
			align-items: center;
			justify-content: center;
			gap: 6px;
			border-bottom: 3px solid transparent;
		}
		.digispot-tab-btn:hover {
			background: #f3f4f6;
			color: #111827;
		}
		.digispot-tab-btn.active {
			color: #2563eb;
			background: white;
			border-bottom-color: #2563eb;
		}
		.digispot-tab-btn .dashicons {
			font-size: 18px;
			width: 18px;
			height: 18px;
		}
		.digispot-tab-panel {
			display: none;
		}
		.digispot-tab-panel.active {
			display: block;
		}
		.digispot-char-counter-field {
			transition: border-color 0.2s;
		}
		.digispot-char-counter-field:focus {
			border-color: #3b82f6;
			outline: none;
			box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
		}
		.char-counter.optimal {
			color: #10b981;
		}
		.char-counter.warning {
			color: #f59e0b;
		}
		.char-counter.error {
			color: #ef4444;
		}
		.schema-status {
			border-left: 4px solid;
		}
		.schema-status.success {
			background: #f0fdf4;
			border-color: #10b981;
			color: #065f46;
		}
		.schema-status.error {
			background: #fef2f2;
			border-color: #ef4444;
			color: #991b1b;
		}
		.schema-status.warning {
			background: #fffbeb;
			border-color: #f59e0b;
			color: #92400e;
		}
		';
	}

	/**
	 * Get inline JavaScript for metabox
	 *
	 * @return string JavaScript code
	 */
	private function get_inline_js( $live_enabled = true ) {
		// When live scoring is off (module disabled, or the
		// digispot_live_score_enabled filter returns false), the classic-editor
		// bundle never boots (it checks window.digispotLiveScore.enabled itself)
		// and the button reverts to what it was before this task: queue a full
		// re-analysis over AJAX, then reload the page 2s later so the freshly
		// analyzed score renders server-side.
		$refresh_score_js = $live_enabled ? '' : "
			// 'Refresh' — live scoring is off, so this is the pre-1.0.1 behaviour:
			// queue a full re-analysis, then reload once it's likely done.
			$('.digispot-refresh-score').on('click', function() {
				var \$btn = $(this);
				\$btn.prop('disabled', true).find('.dashicons').addClass('spin');

				$.post(ajaxurl, {
					action: 'digispot_queue_analysis',
					post_id: $('#post_ID').val(),
					nonce: $('#digispot_seo_metabox_nonce').val()
				}, function() {
					setTimeout(function() {
						location.reload();
					}, 2000);
				});
			});
		";

		return "
		jQuery(document).ready(function($) {

			// Tab switching
			$('.digispot-tab-btn').on('click', function() {
				var tab = $(this).data('tab');
				$('.digispot-tab-btn').removeClass('active');
				$('.digispot-tab-panel').removeClass('active');
				$(this).addClass('active');
				$('#tab-' + tab).addClass('active');
			});

			// Character counter for meta fields
			function updateCharCounter(\$field) {
				var maxLength = \$field.data('max-length');
				var currentLength = \$field.val().length;
				var \$counter = \$field.closest('.digispot-field-group').find('.char-counter');

				\$counter.text(currentLength + ' / ' + maxLength);

				// Color coding
				\$counter.removeClass('optimal warning error');
				if (maxLength === 60) {
					// Meta title
					if (currentLength >= 50 && currentLength <= 60) {
						\$counter.addClass('optimal');
					} else if (currentLength > 60) {
						\$counter.addClass('error');
					} else if (currentLength > 0) {
						\$counter.addClass('warning');
					}
				} else if (maxLength === 160) {
					// Meta description
					if (currentLength >= 150 && currentLength <= 160) {
						\$counter.addClass('optimal');
					} else if (currentLength > 160) {
						\$counter.addClass('error');
					} else if (currentLength > 0) {
						\$counter.addClass('warning');
					}
				}
			}

			// Initialize char counters
			$('.digispot-char-counter-field').each(function() {
				updateCharCounter($(this));
			});

			// Update on input
			$('.digispot-char-counter-field').on('input', function() {
				updateCharCounter($(this));
			});

			// Schema validation
			$('.digispot-schema-validate').on('click', function() {
				var \$textarea = $('#digispot_schema_markup');
				var \$status = $('.schema-status');
				var value = \$textarea.val().trim();

				if (value === '') {
					\$status.removeClass('success error warning').addClass('warning').text('Schema markup is empty').show();
					return;
				}

				try {
					var json = JSON.parse(value);
					if (!json['@context'] || !json['@type']) {
						\$status.removeClass('success error').addClass('warning').text('⚠️ Missing @context or @type').show();
					} else {
						\$status.removeClass('error warning').addClass('success').text('✓ Valid JSON-LD schema').show();
					}
				} catch (e) {
					\$status.removeClass('success warning').addClass('error').text('✗ Invalid JSON: ' + e.message).show();
				}
			});

			// Schema formatting
			$('.digispot-schema-format').on('click', function() {
				var \$textarea = $('#digispot_schema_markup');
				var \$status = $('.schema-status');
				try {
					var json = JSON.parse(\$textarea.val());
					\$textarea.val(JSON.stringify(json, null, 2));
					\$status.removeClass('error warning').addClass('success').text('✓ JSON formatted').show();
					setTimeout(function() { \$status.hide(); }, 3000);
				} catch (e) {
					\$status.removeClass('success warning').addClass('error').text('✗ Invalid JSON').show();
				}
			});

			// Schema example
			$('.digispot-schema-example').on('click', function() {
				var example = {
					'@context': 'https://schema.org',
					'@type': 'Article',
					'headline': 'Sample Article Title',
					'description': 'Sample article description',
					'author': {
						'@type': 'Person',
						'name': 'Author Name'
					},
					'datePublished': '2025-01-01'
				};
				$('#digispot_schema_markup').val(JSON.stringify(example, null, 2));
				$('.schema-status').removeClass('error warning').addClass('success').text('✓ Example loaded').show();
			});

			// Generate schema fields with AI, then drop the built JSON-LD into
			// the editor. The endpoint returns markup built by the PHP builders,
			// never raw model output, so what lands here is always well-formed.
			$('.digispot-schema-ai-generate').on('click', function() {
				var \$btn = $(this);
				var \$status = $('.digispot-schema-ai-status');
				var type = $('#digispot_schema_type').val();

				if (!type) {
					\$status.css({ background: '#fff3cd', color: '#856404' })
						.text('Pick a specific schema type first — AI fill needs to know which fields to look for.')
						.show();
					return;
				}

				\$btn.prop('disabled', true).text('Generating…');
				\$status.css({ background: '#f1f5f9', color: '#475569' }).text('Reading page content…').show();

				$.ajax({
					url: digispotSeoMetabox.apiUrl + 'page-schema/' + digispotSeoMetabox.postId + '/ai-generate',
					method: 'POST',
					contentType: 'application/json',
					beforeSend: function(xhr) {
						xhr.setRequestHeader('X-WP-Nonce', digispotSeoMetabox.nonce);
					},
					data: JSON.stringify({ type: type })
				}).done(function(res) {
					if (res.schema) {
						$('#digispot_schema_markup').val(JSON.stringify(res.schema, null, 2));
						$('#digispot_auto_generate_schema').prop('checked', false);
						$('#digispot-custom-schema-json').show();
					}
					// A kept-fields note is additive, not an alternative: problems
					// still need reporting when both apply.
					var kept = (res.preserved && res.preserved.length)
						? '<br><br>Kept your existing ' + res.preserved.join(', ') +
						  ' — your edits are never overwritten. Clear a field and regenerate to let AI fill it.'
						: '';

					if (res.problems && res.problems.length) {
						\$status.css({ background: '#fff3cd', color: '#856404' })
							.html('The page content did not supply everything this type needs:<br>• ' +
								res.problems.join('<br>• ') +
								'<br><br>Fill the gaps by hand, or pick a type that matches this page.' + kept);
					} else {
						\$status.css({ background: '#d1fae5', color: '#065f46' })
							.html('✓ Schema generated. Review it below, then update the post to save.' + kept);
					}
				}).fail(function(xhr) {
					var msg = (xhr.responseJSON && (xhr.responseJSON.error || xhr.responseJSON.message)) || 'Generation failed.';
					\$status.css({ background: '#fee2e2', color: '#991b1b' }).text('✗ ' + msg);
				}).always(function() {
					\$btn.prop('disabled', false).text('✨ Generate with AI from page content');
				});
			});

			// Schema mode radio buttons - show/hide page schema options
			$('input[name=\"digispot_schema_mode\"]').on('change', function() {
				var mode = $(this).val();
				if (mode === 'site_only') {
					$('#digispot-page-schema-options').hide();
					$('#digispot-schema-type-group').hide();
					$('#digispot-custom-schema-json').hide();
				} else {
					$('#digispot-page-schema-options').show();
					$('#digispot-schema-type-group').show();
					// Check if auto-generate is checked
					if (!$('#digispot_auto_generate_schema').is(':checked')) {
						$('#digispot-custom-schema-json').show();
					}
				}
			});

			// Auto-generate checkbox - show/hide custom JSON textarea
			$('#digispot_auto_generate_schema').on('change', function() {
				if ($(this).is(':checked')) {
					$('#digispot-custom-schema-json').hide();
				} else {
					$('#digispot-custom-schema-json').show();
				}
			});

			// Media library for social image
			var mediaFrame;
			$('.digispot-select-image').on('click', function(e) {
				e.preventDefault();

				if (mediaFrame) {
					mediaFrame.open();
					return;
				}

				mediaFrame = wp.media({
					title: 'Select Social Cards Image',
					button: { text: 'Use This Image' },
					multiple: false,
					library: { type: 'image' }
				});

				mediaFrame.on('select', function() {
					var attachment = mediaFrame.state().get('selection').first().toJSON();

					// Update hidden fields
					$('input[name=\"digispot_social_image_url\"]').val(attachment.url);
					$('input[name=\"digispot_social_image_alt\"]').val(attachment.alt || '');

					// Update preview
					var preview = '<div class=\"selected-image-preview\">' +
						'<img src=\"' + attachment.url + '\" style=\"max-width: 300px; max-height: 200px; border-radius: 4px; margin-bottom: 12px;\" />' +
						'<div>' +
						'<button type=\"button\" class=\"button digispot-select-image\">Change Image</button> ' +
						'<button type=\"button\" class=\"button-link digispot-remove-image\" style=\"color: #ef4444;\">Remove</button>' +
						'</div>' +
						'</div>';

					$('.image-selector').html(preview);

					// Update social card previews
					$('.social-preview-card img').attr('src', attachment.url);
					$('.social-preview-card .no-image-placeholder').remove();
				});

				mediaFrame.open();
			});

			// Remove image
			$(document).on('click', '.digispot-remove-image', function(e) {
				e.preventDefault();
				$('input[name=\"digispot_social_image_url\"]').val('');
				$('input[name=\"digispot_social_image_alt\"]').val('');

				var placeholder = '<div class=\"no-image-placeholder\">' +
					'<span class=\"dashicons dashicons-format-image\" style=\"font-size: 48px; color: #d1d5db; margin-bottom: 8px;\"></span>' +
					'<p style=\"margin: 0 0 12px 0; color: #6b7280; font-size: 13px;\">No social cards image selected</p>' +
					'<button type=\"button\" class=\"button button-primary digispot-select-image\">Select Image</button>' +
					'</div>';

				$('.image-selector').html(placeholder);
				$('.social-preview-card img').remove();
			});

			// Update social previews when meta fields change
			$('#digispot_meta_title, #digispot_meta_description').on('input', function() {
				var title = $('#digispot_meta_title').val() || $('#title').val();
				var desc = $('#digispot_meta_description').val();

				$('.preview-title').text(title);
				$('.preview-desc').text(desc || 'Meta description will appear here...');
			});

			// AI Generate buttons (placeholder - will be implemented with AJAX)
			$('.digispot-ai-generate').on('click', function() {
				var field = $(this).data('field');
				alert('AI generation for ' + field + ' - Coming soon!');
			});

			$('.digispot-ai-generate-all').on('click', function() {
				alert('AI Generate All - Coming soon!');
			});

			// When live scoring is on, 'Re-check' is owned by the live-score
			// classic-editor bundle (src/editors/classic/main.ts), which calls
			// its own schedule() on click instead of reloading the page.
			{$refresh_score_js}
		});
		";
	}

}
