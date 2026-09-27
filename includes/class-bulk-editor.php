<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Bulk Editor for SEO Data
 *
 * Adds SEO columns to WordPress post list and enables inline editing.
 * Mimics Rank Math's bulk editing functionality.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

class Digispot_Bulk_Editor
{

	/**
	 * Initialize bulk editor
	 */
	public function __construct()
	{
		$this->init_hooks();
	}

	/**
	 * Initialize WordPress hooks
	 */
	private function init_hooks()
	{
		// Add SEO columns to post types
		$post_types = array('post', 'page');
		foreach ($post_types as $post_type) {
			add_filter("manage_{$post_type}_posts_columns", array($this, 'add_seo_columns'));
			add_action("manage_{$post_type}_posts_custom_column", array($this, 'render_seo_columns'), 10, 2);
		}

		// Make columns sortable
		add_filter('manage_edit-post_sortable_columns', array($this, 'make_columns_sortable'));
		add_filter('manage_edit-page_sortable_columns', array($this, 'make_columns_sortable'));

		// Handle sorting
		add_action('pre_get_posts', array($this, 'handle_column_sorting'));

		// AJAX handlers for inline editing
		add_action('wp_ajax_digispot_inline_save', array($this, 'ajax_inline_save'));

		// Enqueue admin scripts
		add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));

		// Add bulk actions
		add_filter('bulk_actions-edit-post', array($this, 'add_bulk_actions'));
		add_filter('bulk_actions-edit-page', array($this, 'add_bulk_actions'));
		add_filter('handle_bulk_actions-edit-post', array($this, 'handle_bulk_actions'), 10, 3);
		add_filter('handle_bulk_actions-edit-page', array($this, 'handle_bulk_actions'), 10, 3);
	}

	/**
	 * Add SEO columns to post list
	 *
	 * @param array $columns Existing columns
	 * @return array Modified columns
	 */
	public function add_seo_columns($columns)
	{
		$new_columns = array();

		// Insert SEO columns after title
		foreach ($columns as $key => $value) {
			$new_columns[$key] = $value;

			if ($key === 'title') {
				$new_columns['digispot_seo_score'] = __('SEO Score', 'digispot-ai');
				$new_columns['digispot_meta_title'] = __('Meta Title', 'digispot-ai');
				$new_columns['digispot_meta_desc'] = __('Meta Description', 'digispot-ai');
				$new_columns['digispot_focus_keyword'] = __('Focus Keyword', 'digispot-ai');
			}
		}

		// Remove author column on pages as it is rarely useful and takes up space
		if (function_exists('get_current_screen')) {
			$screen = get_current_screen();
			if ($screen && $screen->post_type === 'page' && isset($new_columns['author'])) {
				unset($new_columns['author']);
			}
		}

		return $new_columns;
	}

	/**
	 * Render SEO column content
	 *
	 * @param string $column_name Column name
	 * @param int    $post_id     Post ID
	 */
	public function render_seo_columns($column_name, $post_id)
	{
		switch ($column_name) {
			case 'digispot_seo_score':
				$this->render_score_column($post_id);
				break;

			case 'digispot_meta_title':
				$this->render_editable_column($post_id, '_digispot_meta_title', 60);
				break;

			case 'digispot_meta_desc':
				$this->render_editable_column($post_id, '_digispot_meta_description', 160);
				break;

			case 'digispot_focus_keyword':
				$this->render_editable_column($post_id, '_digispot_focus_keyword', 50);
				break;
		}
	}

	/**
	 * Render SEO score column with color indicator
	 *
	 * @param int $post_id Post ID
	 */
	private function render_score_column($post_id)
	{
		global $wpdb;

		$table = $wpdb->prefix . 'digispot_seo_analysis';
		$result = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT overall_score, grade FROM $table WHERE post_id = %d",
				$post_id
			)
		);

		if ($result) {
			$score = (int) $result->overall_score;
			$grade = $result->grade;

			// Synchronize bands with calculate_grade across plugin:
			// >= 80: Excellent (Green)
			// 60-79: Good (Amber/Yellow)
			// 40-59: Needs Improvement (Orange)
			// < 40: Poor (Red)
			$color = '#9ca3af'; // Gray default
			if ($score >= 80) {
				$color = '#10b981'; // Green
			} elseif ($score >= 60) {
				$color = '#f59e0b'; // Amber / Yellow
			} elseif ($score >= 40) {
				$color = '#f97316'; // Orange
			} elseif ($score > 0) {
				$color = '#ef4444'; // Red
			}

			echo '<div class="digispot-score-badge" style="display: flex; flex-direction: column; align-items: center; gap: 4px; text-align: center;">';
			echo '<span class="score-circle" style="display: inline-block; width: 28px; height: 28px; flex-shrink: 0; border-radius: 50%; background: ' . esc_attr($color) . '; color: white; text-align: center; line-height: 28px; font-weight: bold; font-size: 12px;">';
			echo esc_html($score);
			echo '</span>';
			echo '<span style="color: #6b7280; font-size: 11px; font-weight: 500; line-height: 1;">' . esc_html(ucfirst(str_replace('_', ' ', $grade))) . '</span>';
			echo '</div>';
		} else {
			echo '<span style="color: #9ca3af; font-size: 12px;">—</span>';
		}
	}

	/**
	 * Render editable column with inline editing
	 *
	 * @param int    $post_id   Post ID
	 * @param string $meta_key  Meta key to edit
	 * @param int    $max_length Max character length
	 */
	private function render_editable_column($post_id, $meta_key, $max_length)
	{
		$value = get_post_meta($post_id, $meta_key, true);

		// Fallback to post title/excerpt if empty
		if (empty($value)) {
			$post = get_post($post_id);
			if ($meta_key === '_digispot_meta_title' && $post) {
				$value = $post->post_title;
			} elseif ($meta_key === '_digispot_meta_description' && $post) {
				$value = $post->post_excerpt ?: wp_trim_words($post->post_content, 30);
			}
			$is_fallback = true;
		} else {
			$is_fallback = false;
		}

		$length = !empty($value) ? mb_strlen($value) : 0;

		// Color-code based on length
		$length_color = '#9ca3af'; // Gray
		if ($meta_key === '_digispot_meta_title') {
			if ($length >= 50 && $length <= 60) {
				$length_color = '#10b981'; // Green
			} elseif ($length > 0 && ($length < 50 || $length > 60)) {
				$length_color = '#f59e0b'; // Yellow
			}
		} elseif ($meta_key === '_digispot_meta_description') {
			if ($length >= 150 && $length <= 160) {
				$length_color = '#10b981'; // Green
			} elseif ($length > 0 && ($length < 150 || $length > 160)) {
				$length_color = '#f59e0b'; // Yellow
			}
		} elseif ($meta_key === '_digispot_focus_keyword') {
			if ($length > 0) {
				$length_color = '#10b981'; // Green
			}
		}

		$field_name = str_replace('_digispot_', '', $meta_key);

		echo '<div class="digispot-editable-field" data-post-id="' . esc_attr($post_id) . '" data-field="' . esc_attr($meta_key) . '" data-value="' . esc_attr($value) . '">';
		echo '<div class="field-content">';

		if ($is_fallback && !empty($value)) {
			echo '<span style="color: #9ca3af; font-style: italic; font-size: 12px;" title="' . esc_attr__('Default value from page content', 'digispot-ai') . '">';
			echo esc_html(wp_trim_words($value, 8));
			echo '</span>';
		} elseif (!empty($value)) {
			echo '<span style="font-size: 12px; font-weight: 500;">';
			echo esc_html(wp_trim_words($value, 8));
			echo '</span>';
		} else {
			echo '<span style="color: #9ca3af; font-style: italic; font-size: 12px;">' . esc_html__('Not set', 'digispot-ai') . '</span>';
		}
		echo '</div>';

		echo '<div class="field-footer" style="display: flex; justify-content: space-between; align-items: center; margin-top: 4px;">';
		echo '<button type="button" class="button-link digispot-edit-btn" style="color: #2563eb; cursor: pointer; font-size: 11px; padding: 0;">Edit</button>';
		
		echo '<div class="field-length" style="font-size: 11px; color: ' . esc_attr($length_color) . ';">';
		echo esc_html($length) . ' / ' . esc_html($max_length);
		if ($is_fallback && !empty($value)) {
			echo ' <span style="color: #9ca3af; font-size: 10px;">(Auto)</span>';
		}
		echo '</div>';
		
		echo '</div>'; // close footer
		echo '</div>';
	}

	/**
	 * Make SEO columns sortable
	 *
	 * @param array $columns Sortable columns
	 * @return array Modified columns
	 */
	public function make_columns_sortable($columns)
	{
		$columns['digispot_seo_score'] = 'digispot_seo_score';
		return $columns;
	}

	/**
	 * Handle column sorting
	 *
	 * @param WP_Query $query Query object
	 */
	public function handle_column_sorting($query)
	{
		if (!is_admin() || !$query->is_main_query()) {
			return;
		}

		$orderby = $query->get('orderby');

		if ($orderby === 'digispot_seo_score') {
			global $wpdb;
			$table = $wpdb->prefix . 'digispot_seo_analysis';

			$query->set('meta_query', array(
				'relation' => 'LEFT',
				array(
					'key' => '_digispot_seo_analyzed',
					'compare' => 'EXISTS',
				),
			));

			// Custom ordering via posts_join and posts_orderby filters would be needed
			// For now, this is a placeholder
		}
	}

	/**
	 * AJAX handler for inline save
	 */
	public function ajax_inline_save()
	{
		check_ajax_referer('digispot-bulk-edit', 'nonce');

		$post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
		$field = isset($_POST['field']) ? sanitize_text_field(wp_unslash($_POST['field'])) : '';

		if (!$post_id || !$field) {
			wp_send_json_error(array('message' => 'Invalid parameters'));
		}

		if (!current_user_can('edit_post', $post_id)) {
			wp_send_json_error(array('message' => 'Insufficient permissions'));
		}

		// Only the meta keys this editor renders may be written — an open
		// $field would let any editor-level user write arbitrary post meta.
		// All three are plain text (rendered in <title>/<meta>), never HTML.
		$allowed_fields = array(
			'_digispot_meta_title'       => 'sanitize_text_field',
			'_digispot_meta_description' => 'sanitize_textarea_field',
			'_digispot_focus_keyword'    => 'sanitize_text_field',
		);
		if (!isset($allowed_fields[$field])) {
			wp_send_json_error(array('message' => 'Field not editable'));
		}
		if ('_digispot_meta_description' === $field) {
			$value = isset($_POST['value']) ? sanitize_textarea_field(wp_unslash($_POST['value'])) : '';
		} else {
			$value = isset($_POST['value']) ? sanitize_text_field(wp_unslash($_POST['value'])) : '';
		}

		// Update meta field
		update_post_meta($post_id, $field, $value);

		// Trigger re-analysis
		do_action('digispot_queue_analysis', $post_id);

		wp_send_json_success(array(
			'message' => 'Saved successfully',
			'length' => mb_strlen($value),
		));
	}

	/**
	 * Enqueue admin scripts and styles
	 *
	 * @param string $hook Current admin page hook
	 */
	public function enqueue_scripts($hook)
	{
		if ($hook !== 'edit.php') {
			return;
		}

		wp_enqueue_script(
			'digispot-bulk-editor',
			plugin_dir_url(dirname(__FILE__)) . 'admin/js/bulk-editor.js',
			array('jquery'),
			'1.0.0',
			true
		);

		wp_localize_script(
			'digispot-bulk-editor',
			'digispotBulkEditor',
			array(
				'ajaxUrl' => admin_url('admin-ajax.php'),
				'nonce' => wp_create_nonce('digispot-bulk-edit'),
			)
		);

		// Inline styles
		wp_add_inline_style('wp-admin', '
			/* Hide the duplicate column-header row WordPress repeats as a table
			   footer; with the wide Digispot SEO columns it just adds clutter. */
			.wp-list-table tfoot { display: none; }

			/* Ensure the primary title column does not get crushed by our new columns */
			.wp-list-table .column-title { width: 20% !important; }
			
			/* Column widths so headers do not wrap awkwardly and rows stay compact */
			.wp-list-table .column-digispot_seo_score { width: 80px; }
			.wp-list-table .column-digispot_meta_title { width: 11%; }
			.wp-list-table .column-digispot_meta_desc { width: 12%; }
			.wp-list-table .column-digispot_focus_keyword { width: 9%; }
			.wp-list-table .column-google_metrics { width: 8%; }
			.wp-list-table .column-digispot_seo_audit { width: 110px; }

			/* Protect standard WordPress columns from being severely squished */
			.wp-list-table .column-author { min-width: 60px; }
			.wp-list-table .column-comments { min-width: 50px; }
			.wp-list-table .column-date { min-width: 110px; }
			.wp-list-table .column-categories { min-width: 90px; }
			.wp-list-table .column-tags { min-width: 90px; }

			.digispot-editable-field {
				line-height: 1.4;
			}
			/* Clamp value text to a single line with ellipsis to prevent row-height inflation */
			.digispot-editable-field .field-content {
				max-width: 100%;
			}
			.digispot-editable-field .field-content > span {
				display: block;
				min-width: 0;
				overflow: hidden;
				text-overflow: ellipsis;
				white-space: nowrap;
			}
			.digispot-edit-btn:hover {
				text-decoration: underline;
			}
		');
	}

	/**
	 * Add bulk actions dropdown
	 *
	 * @param array $actions Existing bulk actions
	 * @return array Modified actions
	 */
	public function add_bulk_actions($actions)
	{
		$actions['digispot_reanalyze'] = __('Re-analyze SEO', 'digispot-ai');
		$actions['digispot_clear_seo'] = __('Clear SEO Data', 'digispot-ai');
		return $actions;
	}

	/**
	 * Handle bulk actions
	 *
	 * @param string $redirect_to Redirect URL
	 * @param string $action      Action name
	 * @param array  $post_ids    Selected post IDs
	 * @return string Modified redirect URL
	 */
	public function handle_bulk_actions($redirect_to, $action, $post_ids)
	{
		if ($action === 'digispot_reanalyze') {
			foreach ($post_ids as $post_id) {
				do_action('digispot_queue_analysis', $post_id);
			}

			$redirect_to = add_query_arg('digispot_reanalyzed', count($post_ids), $redirect_to);
		} elseif ($action === 'digispot_clear_seo') {
			foreach ($post_ids as $post_id) {
				delete_post_meta($post_id, '_digispot_meta_title');
				delete_post_meta($post_id, '_digispot_meta_description');
				delete_post_meta($post_id, '_digispot_focus_keyword');
				delete_post_meta($post_id, '_digispot_canonical_url');
				delete_post_meta($post_id, '_digispot_meta_robots');
				delete_post_meta($post_id, '_digispot_schema_markup');
			}

			$redirect_to = add_query_arg('digispot_cleared', count($post_ids), $redirect_to);
		}

		return $redirect_to;
	}
}
