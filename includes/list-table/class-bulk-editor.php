<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Bulk Editor for SEO Data
 *
 * Adds SEO columns to WordPress post list and enables inline editing.
 * Edit SEO fields for many posts at once from a single table.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes
 */

class Digispot_Bulk_Editor
{

	/**
	 * Audit rows for the posts on the current list screen, keyed by post ID.
	 * Null until the first cell renders.
	 *
	 * @var array|null
	 */
	private $analysis_rows = null;

	/**
	 * Google metrics rows for the posts on the current list screen, keyed by post ID.
	 *
	 * @var array
	 */
	private $metrics_rows = array();

	/**
	 * Google index verdicts (indexed / not_indexed / excluded / unknown) keyed by post ID.
	 *
	 * @var array
	 */
	private $index_rows = array();

	/**
	 * Page-schema rows for the posts on the current list screen (post_id => row).
	 *
	 * @var array
	 */
	private $schema_rows = array();

	/**
	 * seo_fields() results for this request, keyed by post ID (two cells per row use them).
	 *
	 * @var array
	 */
	private $fields_cache = array();

	/**
	 * Sitemap exclusion map (id => true), read once per request and refreshed on save.
	 *
	 * @var array|null
	 */
	private $excluded_cache = null;

	/**
	 * row_access() results for this request, keyed by post ID.
	 *
	 * @var array
	 */
	private $access_cache = array();

	/**
	 * Selected pages the current bulk request left out because the user
	 * cannot edit their SEO; set_bulk_notice() reports them.
	 *
	 * @var int
	 */
	private $skipped = 0;

	/**
	 * SEO filter choices for the list dropdown, value => label.
	 *
	 * @return array
	 */
	private function seo_filters()
	{
		$filters = array(
			'critical'    => __('Critical issues', 'digispot-ai'),
			'needs_work'  => __('Score under 60', 'digispot-ai'),
			'not_audited' => __('Not audited', 'digispot-ai'),
			'noindex'     => __('Set to noindex', 'digispot-ai'),
		);
		if ($this->gsc_connected()) {
			$filters['opportunity'] = __('Getting impressions, score under 80', 'digispot-ai');
			$filters['not_indexed'] = __('Not indexed by Google', 'digispot-ai');
		}
		return $filters;
	}

	/**
	 * Whether Search Console is connected (and the Google module on).
	 *
	 * @return bool
	 */
	private function gsc_connected()
	{
		return $this->performance_enabled() && digispot_google_services_is_gsc_connected();
	}

	/**
	 * Whether the Google index-status table exists yet (it is created on first inspection).
	 *
	 * @return bool
	 */
	private function index_table_ready()
	{
		static $ready = null;
		if (null === $ready) {
			global $wpdb;
			$table = $wpdb->prefix . 'digispot_index_status';
			$ready = $this->gsc_connected() && $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
		}
		return $ready;
	}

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
		// Every Digispot column on the Posts and Pages lists is owned here, so
		// both screens show the same columns in the same order.
		$post_types = array('post', 'page');
		foreach ($post_types as $post_type) {
			add_filter("manage_{$post_type}_posts_columns", array($this, 'add_seo_columns'));
			add_action("manage_{$post_type}_posts_custom_column", array($this, 'render_seo_columns'), 10, 2);
		}

		// Make columns sortable
		add_filter('manage_edit-post_sortable_columns', array($this, 'make_columns_sortable'));
		add_filter('manage_edit-page_sortable_columns', array($this, 'make_columns_sortable'));

		// Sort by score and the SEO filter dropdown
		add_filter('posts_clauses', array($this, 'handle_column_sorting'), 10, 2);
		add_action('restrict_manage_posts', array($this, 'render_seo_filter'), 10, 2);

		// One Digispot summary strip above the list (the per-row link stays small)
		add_action('admin_notices', array($this, 'render_summary_strip'));

		// Save from the Edit SEO dialog
		add_action('wp_ajax_digispot_list_save_seo', array($this, 'ajax_save_seo'));

		// Bulk SEO editor dialog (find & replace, title pattern, AI fill, redirect)
		add_action('wp_ajax_digispot_bulk_seo', array($this, 'ajax_bulk_seo'));

		// Same page settings in the core Bulk Edit panel
		add_action('bulk_edit_custom_box', array($this, 'render_bulk_edit_fields'), 10, 2);
		add_action('bulk_edit_posts', array($this, 'save_bulk_edit_fields'), 10, 2);
		// admin_footer runs before footer scripts print, so the dialog exists when bulk-editor.js looks for it.
		add_action('admin_footer', array($this, 'render_edit_dialog'));

		// Assets are enqueued by Digispot_List_Table::enqueue_assets().

		// Undo for bulk changes, and the one-time result notice
		add_action('load-edit.php', array($this, 'maybe_undo'));
		add_action('admin_notices', array($this, 'render_bulk_notice'));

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
				// Branded header so the column is recognisably Digispot's.
				$new_columns['digispot_seo_score'] = '<span class="digispot-brand-mark" aria-hidden="true"></span>' . esc_html__('Digispot SEO', 'digispot-ai');
				$new_columns['digispot_snippet'] = __('Search Snippet', 'digispot-ai');
				$new_columns['digispot_focus_keyword'] = __('Focus Keyword', 'digispot-ai');
			}
		}

		// Search Console / Analytics clicks and sessions, only once one is connected.
		if ($this->performance_enabled()) {
			$new_columns['google_metrics'] = __('Performance (7d)', 'digispot-ai');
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

			case 'digispot_snippet':
				$this->render_snippet_column($post_id);
				break;

			case 'digispot_focus_keyword':
				$this->render_keyword_column($post_id);
				break;

			case 'google_metrics':
				$this->render_performance_column($post_id);
				break;
		}
	}

	/**
	 * Link to one page's audit in the Digispot app.
	 *
	 * @param int    $post_id Post ID
	 * @param string $section Optional section of the page to open (e.g. 'performance')
	 * @return string
	 */
	private function audit_url($post_id, $section = '')
	{
		$route = '/seo-audit/' . (int) $post_id . ($section ? '?section=' . rawurlencode($section) : '');
		return admin_url('admin.php?page=digispot-ai-seo-audit#' . $route);
	}

	/**
	 * Whether the current user can open the Digispot app screens.
	 *
	 * @return bool
	 */
	private function app_access()
	{
		return current_user_can('manage_options');
	}

	/**
	 * How much of one row's SEO the current user may see:
	 * 'edit' — everything, with Edit buttons;
	 * 'view' — read only (a public page, or one they can edit but not its SEO);
	 * 'none' — someone else's unpublished or password-protected page, whose
	 *          text stays as private here as it is in the post editor.
	 *
	 * @param int $post_id Post ID
	 * @return string
	 */
	private function row_access($post_id)
	{
		if (!isset($this->access_cache[$post_id])) {
			$post = get_post($post_id);
			if ($post && 'trash' !== $post->post_status && Digispot_Role_Manager::can_edit_post_seo($post_id)) {
				$access = 'edit';
			} elseif (current_user_can('edit_post', $post_id) || ($post && 'publish' === $post->post_status && '' === $post->post_password)) {
				$access = 'view';
			} else {
				$access = 'none';
			}
			$this->access_cache[$post_id] = $access;
		}
		return $this->access_cache[$post_id];
	}

	/**
	 * Placeholder for a row whose SEO text the user may not see.
	 */
	private function render_private_cell()
	{
		echo '<span class="digispot-col-empty" title="' . esc_attr__('Only people who can edit this page see its SEO details.', 'digispot-ai') . '">—</span>';
	}

	/**
	 * The selected IDs whose SEO the current user may change (optionally of
	 * the given post types). Counts the ones refused for permission in
	 * $this->skipped so the result notice can say so.
	 *
	 * @param array      $post_ids Requested IDs
	 * @param array|null $types    Allowed post types, or null for any
	 * @return int[]
	 */
	private function editable_ids($post_ids, $types = null)
	{
		$ids           = array();
		$this->skipped = 0;
		foreach (array_unique(array_map('absint', (array) $post_ids)) as $id) {
			if (!$id || (null !== $types && !in_array(get_post_type($id), $types, true))) {
				continue;
			}
			if (Digispot_Role_Manager::can_edit_post_seo($id)) {
				$ids[] = $id;
			} else {
				$this->skipped++;
			}
		}
		return $ids;
	}

	/**
	 * Message for a bulk request where every selected page was refused.
	 *
	 * @return string
	 */
	private function nothing_editable_message()
	{
		return __('You can’t change the SEO of the selected pages. Ask an editor or administrator to make this change.', 'digispot-ai');
	}

	/**
	 * Open a cell wrapper: a link when there is somewhere to go, else a plain
	 * span (get_edit_post_link() is empty for pages the user cannot edit).
	 *
	 * @param string $class CSS class
	 * @param string $url   Link target, may be empty
	 * @param string $title Tooltip
	 * @return string Closing tag to print after the cell content
	 */
	private function open_cell($class, $url, $title)
	{
		if ('' === $url) {
			echo '<span class="' . esc_attr($class) . '" title="' . esc_attr($title) . '">';
			return '</span>';
		}
		echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '" title="' . esc_attr($title) . '">';
		return '</a>';
	}

	/**
	 * Whether the Performance column applies: the Google module is on and
	 * Search Console or Analytics is connected.
	 *
	 * @return bool
	 */
	private function performance_enabled()
	{
		if (!function_exists('digispot_module_enabled') || !digispot_module_enabled('google_services')) {
			return false;
		}
		if (!function_exists('digispot_google_services_is_gsc_connected')) {
			return false;
		}
		return digispot_google_services_is_gsc_connected() || digispot_google_services_is_ga4_connected();
	}

	/**
	 * Load the audit and performance rows for every post on the current list
	 * screen in one query each, instead of one query per cell.
	 */
	private function prime_rows()
	{
		if (null !== $this->analysis_rows) {
			return;
		}
		$this->analysis_rows = array();
		$this->metrics_rows = array();

		global $wp_query, $wpdb;
		$ids = array();
		if ($wp_query instanceof WP_Query && !empty($wp_query->posts)) {
			foreach ($wp_query->posts as $post) {
				$ids[] = (int) (is_object($post) ? $post->ID : $post);
			}
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core checked the inline-save nonce before rendering the row.
		if (empty($ids) && wp_doing_ajax() && isset($_POST['action'], $_POST['post_ID']) && 'inline-save' === $_POST['action']) {
			// Quick Edit re-renders its one row over AJAX, outside the list query.
			$ids[] = absint($_POST['post_ID']); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		$ids = array_values(array_filter(array_unique($ids)));
		if (empty($ids)) {
			return;
		}
		$placeholders = implode(',', array_fill(0, count($ids), '%d'));

		$table = $wpdb->prefix . 'digispot_seo_analysis';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix, IDs bound below.
		$rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, overall_score, grade, total_issues, critical_issues, warning_issues, last_analyzed FROM {$table} WHERE post_id IN ({$placeholders})", $ids), ARRAY_A);
		foreach ((array) $rows as $row) {
			$this->analysis_rows[(int) $row['post_id']] = $row;
		}

		if ($this->performance_enabled()) {
			$metrics_table = $wpdb->prefix . 'digispot_page_metrics';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix, IDs bound below.
			$rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, gsc_clicks_7d, gsc_clicks_14d, gsc_impressions_7d, ga4_sessions_7d, synced_7d_at FROM {$metrics_table} WHERE post_id IN ({$placeholders})", $ids), ARRAY_A);
			foreach ((array) $rows as $row) {
				$this->metrics_rows[(int) $row['post_id']] = $row;
			}
		}

		$schema_table = $wpdb->prefix . 'digispot_page_schemas';
		if ($schema_table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $schema_table))) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix, IDs bound below.
			$rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, schema_mode, auto_generate, schema_json FROM {$schema_table} WHERE post_id IN ({$placeholders})", $ids), ARRAY_A);
			foreach ((array) $rows as $row) {
				$this->schema_rows[(int) $row['post_id']] = $row;
			}
		}

		if ($this->index_table_ready()) {
			$index_table = $wpdb->prefix . 'digispot_index_status';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix, IDs bound below.
			$rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, bucket, coverage_state FROM {$index_table} WHERE post_id IN ({$placeholders})", $ids), ARRAY_A);
			foreach ((array) $rows as $row) {
				$this->index_rows[(int) $row['post_id']] = $row;
			}
		}
	}

	/**
	 * Whether the page's own robots setting keeps it out of search.
	 *
	 * @param int $post_id Post ID
	 * @return bool
	 */
	private function is_noindex($post_id)
	{
		// The list query primes the post meta cache, so this is not a query per row.
		$robots = (string) get_post_meta($post_id, '_digispot_meta_robots', true);
		return false !== strpos($robots, 'noindex') || false !== strpos($robots, 'none');
	}

	/**
	 * Status chip shown under the score: noindex beats Google's verdict,
	 * since the page asked not to be indexed.
	 *
	 * @param int $post_id Post ID
	 * @return array|null array( label, class, title ) or null for no chip
	 */
	private function index_chip($post_id)
	{
		if ($this->is_noindex($post_id)) {
			return array(__('noindex', 'digispot-ai'), 'is-muted', __('This page asks search engines not to index it.', 'digispot-ai'));
		}
		if (!array_key_exists($post_id, $this->index_rows) && $this->index_table_ready()) {
			global $wpdb;
			$table = $wpdb->prefix . 'digispot_index_status';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			$this->index_rows[$post_id] = $wpdb->get_row($wpdb->prepare("SELECT post_id, bucket, coverage_state FROM {$table} WHERE post_id = %d", $post_id), ARRAY_A);
		}
		$row = isset($this->index_rows[$post_id]) ? $this->index_rows[$post_id] : null;
		if (!$row || !in_array($row['bucket'], array('not_indexed', 'excluded'), true)) {
			return null;
		}
		$label = 'excluded' === $row['bucket'] ? __('Excluded by Google', 'digispot-ai') : __('Not indexed', 'digispot-ai');
		$title = '' !== $row['coverage_state'] ? $row['coverage_state'] : __('Google has not indexed this page.', 'digispot-ai');
		return array($label, 'is-alert', $title);
	}

	/**
	 * Audit row for a post, or null when it has not been audited yet.
	 *
	 * @param int $post_id Post ID
	 * @return array|null
	 */
	private function get_analysis_row($post_id)
	{
		$this->prime_rows();
		if (!array_key_exists($post_id, $this->analysis_rows)) {
			// Row not on the primed screen (e.g. a quick-edit save re-rendering one row).
			global $wpdb;
			$table = $wpdb->prefix . 'digispot_seo_analysis';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			$this->analysis_rows[$post_id] = $wpdb->get_row($wpdb->prepare("SELECT post_id, overall_score, grade, total_issues, critical_issues, warning_issues, last_analyzed FROM {$table} WHERE post_id = %d", $post_id), ARRAY_A);
		}
		return $this->analysis_rows[$post_id];
	}

	/**
	 * Render SEO score column with color indicator
	 *
	 * @param int $post_id Post ID
	 */
	private function render_score_column($post_id)
	{
		$row = $this->get_analysis_row($post_id);
		// Admins go to the page in the Digispot app; others to the editor's Digispot panel.
		$app = $this->app_access();
		$url = $app ? $this->audit_url($post_id) : (string) get_edit_post_link($post_id);

		$chip = $this->index_chip($post_id);
		if (!$row) {
			$close = $this->open_cell('digispot-score-cell', '' !== $url ? $url . ($app ? '?audit=1' : '') : '', __('This page has not been audited yet.', 'digispot-ai'));
			echo '<span class="digispot-score-circle is-none">–</span>';
			if ('' !== $url) {
				echo '<span class="digispot-cta">' . esc_html__('Audit', 'digispot-ai') . ' ›</span>';
			}
			echo $close; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed closing tag.
			$this->render_chip($chip);
			return;
		}

		$score = (int) $row['overall_score'];

		// Same bands as the grade used across the plugin:
		// >= 80 Excellent, 60-79 Good, 40-59 Needs improvement, < 40 Poor.
		if ($score >= 80) {
			$band = 'excellent';
		} elseif ($score >= 60) {
			$band = 'good';
		} elseif ($score >= 40) {
			$band = 'fair';
		} else {
			$band = 'poor';
		}

		$critical   = (int) $row['critical_issues'];
		$actionable = $critical + (int) $row['warning_issues'];
		if ($actionable > 0) {
			/* translators: %d: number of issues */
			$issues_label = sprintf(_n('%d issue', '%d issues', $actionable, 'digispot-ai'), $actionable);
			$issues_class = $critical > 0 ? 'is-critical' : 'is-warning';
		} else {
			$issues_label = __('No issues', 'digispot-ai');
			$issues_class = 'is-clear';
		}

		$audited = '';
		if (!empty($row['last_analyzed'])) {
			/* translators: %s: human-readable time, e.g. "2 hours" */
			$audited = sprintf(__('Audited %s ago', 'digispot-ai'), human_time_diff(strtotime(get_gmt_from_date((string) $row['last_analyzed']) . ' UTC')));
		}

		/* translators: 1: score out of 100, 2: grade */
		$title = sprintf(__('SEO score %1$d/100 (%2$s). Open the page audit.', 'digispot-ai'), $score, ucfirst(str_replace('_', ' ', (string) $row['grade'])));

		$close = $this->open_cell('digispot-score-cell', $url, trim($title . ' ' . $audited));
		echo '<span class="digispot-score-circle is-' . esc_attr($band) . '">' . esc_html($score) . '</span>';
		echo '<span class="digispot-score-issues ' . esc_attr($issues_class) . '">' . esc_html($issues_label) . '</span>';
		if ('' !== $url) {
			echo '<span class="digispot-cta">' . esc_html__('View', 'digispot-ai') . ' ›</span>';
		}
		echo $close; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed closing tag.
		$this->render_chip($chip);
	}

	/**
	 * Print the index-status chip from index_chip().
	 *
	 * @param array|null $chip Chip data
	 */
	private function render_chip($chip)
	{
		if ($chip) {
			echo '<span class="digispot-index-chip ' . esc_attr($chip[1]) . '" title="' . esc_attr($chip[2]) . '">' . esc_html($chip[0]) . '</span>';
		}
	}

	/**
	 * Render the Performance (7d) column: Search Console clicks and Analytics
	 * sessions, linking to the page's audit where the full numbers live.
	 *
	 * @param int $post_id Post ID
	 */
	private function render_performance_column($post_id)
	{
		$this->prime_rows();
		$row = isset($this->metrics_rows[$post_id]) ? $this->metrics_rows[$post_id] : null;

		if (!$row || empty($row['synced_7d_at'])) {
			echo '<span class="digispot-col-empty">' . esc_html__('No data yet', 'digispot-ai') . '</span>';
			return;
		}

		$gsc = digispot_google_services_is_gsc_connected();
		$ga4 = digispot_google_services_is_ga4_connected();

		/* translators: %s: human-readable time, e.g. "2 hours" */
		$synced = sprintf(__('Synced %s ago. Open this page\'s search performance.', 'digispot-ai'), human_time_diff(strtotime($row['synced_7d_at'])));

		$perf_url = $this->app_access() ? $this->audit_url($post_id, 'performance') : (string) get_edit_post_link($post_id);
		$close    = $this->open_cell('digispot-perf-cell', $perf_url, $synced);
		if ($gsc) {
			$clicks = (int) $row['gsc_clicks_7d'];
			echo '<span><strong>' . esc_html(number_format_i18n($clicks)) . '</strong> ' . esc_html(_n('click', 'clicks', $clicks, 'digispot-ai')) . $this->clicks_trend($clicks, (int) $row['gsc_clicks_14d'] - $clicks) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- clicks_trend() escapes its own markup.
			$impressions = (int) $row['gsc_impressions_7d'];
			echo '<span class="digispot-perf-sub">' . esc_html(number_format_i18n($impressions)) . ' ' . esc_html(_n('impression', 'impressions', $impressions, 'digispot-ai')) . '</span>';
		}
		if ($ga4) {
			$sessions = (int) $row['ga4_sessions_7d'];
			echo '<span><strong>' . esc_html(number_format_i18n($sessions)) . '</strong> ' . esc_html(_n('session', 'sessions', $sessions, 'digispot-ai')) . '</span>';
		}
		echo $close; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed closing tag.
	}

	/**
	 * Week-over-week clicks change, as a small arrow and percentage.
	 *
	 * @param int $current  Clicks in the last 7 days
	 * @param int $previous Clicks in the 7 days before that
	 * @return string Escaped HTML
	 */
	private function clicks_trend($current, $previous)
	{
		if ($previous <= 0) {
			return $current > 0 ? ' <span class="digispot-trend is-up" title="' . esc_attr__('No clicks the week before', 'digispot-ai') . '">' . esc_html__('new', 'digispot-ai') . '</span>' : '';
		}
		$pct = (int) round((($current - $previous) / $previous) * 100);
		if (0 === $pct) {
			return '';
		}
		/* translators: %d: clicks the week before */
		$title = sprintf(__('%d clicks the week before', 'digispot-ai'), $previous);
		$arrow = $pct > 0 ? '▲' : '▼';
		return ' <span class="digispot-trend ' . ($pct > 0 ? 'is-up' : 'is-down') . '" title="' . esc_attr($title) . '">' . esc_html($arrow . abs($pct) . '%') . '</span>';
	}

	/**
	 * Title, description and keyword for one post, plus the values WordPress
	 * falls back to when a field is empty. Feeds both the cells and the dialog.
	 *
	 * @param int $post_id Post ID
	 * @return array
	 */
	private function seo_fields($post_id)
	{
		if (isset($this->fields_cache[$post_id])) {
			return $this->fields_cache[$post_id];
		}
		$this->prime_rows(); // batch the screen's schema rows even if the score column is hidden
		$post = get_post($post_id);
		$auto_desc = '';
		if ($post) {
			$auto_desc = '' !== $post->post_excerpt ? $post->post_excerpt : wp_trim_words(wp_strip_all_tags(strip_shortcodes($post->post_content)), 30, '…');
		}
		$fields = array(
			'id'        => (int) $post_id,
			'title'     => (string) get_post_meta($post_id, '_digispot_meta_title', true),
			'desc'      => (string) get_post_meta($post_id, '_digispot_meta_description', true),
			'keyword'   => (string) get_post_meta($post_id, '_digispot_focus_keyword', true),
			'autoTitle' => $post ? html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8') : '',
			'autoDesc'  => html_entity_decode($auto_desc, ENT_QUOTES, 'UTF-8'),
			'url'       => (string) get_permalink($post_id),
			'settings'  => $this->page_settings($post_id),
		);
		$this->fields_cache[$post_id] = $fields;
		return $fields;
	}

	/**
	 * Schema types a page can declare. Types that need content on the page
	 * (questions, steps, ingredients…) are checked before saving.
	 *
	 * @return array type => label
	 */
	private function schema_types()
	{
		return array(
			'Article'  => __('Article', 'digispot-ai'),
			'WebPage'  => __('Web page', 'digispot-ai'),
			'Service'  => __('Service', 'digispot-ai'),
			'FAQPage'  => __('FAQ', 'digispot-ai'),
			'HowTo'    => __('How-to', 'digispot-ai'),
			'Event'    => __('Event', 'digispot-ai'),
			'Course'   => __('Course', 'digispot-ai'),
			'Recipe'   => __('Recipe', 'digispot-ai'),
		);
	}

	/**
	 * Local SEO locations (id => name), and the one the site entity uses.
	 *
	 * @return array array( 'list' => array, 'site' => int )
	 */
	private function locations()
	{
		return function_exists('digispot_local_locations') ? digispot_local_locations() : array('list' => array(), 'site' => 0);
	}

	/**
	 * IDs excluded from the XML sitemap (Settings → Sitemap), as id => true.
	 *
	 * @return array
	 */
	private function sitemap_excluded()
	{
		if (null !== $this->excluded_cache) {
			return $this->excluded_cache;
		}
		$this->excluded_cache = Digispot_Sitemap_Generator::excluded_id_map(
			json_decode((string) get_option('digispot_exclude_posts', '[]'), true)
		);
		return $this->excluded_cache;
	}

	/**
	 * The page-level SEO switches for one post, as the dialog shows them.
	 * Empty values mean "follow the site default".
	 *
	 * @param int $post_id Post ID
	 * @return array
	 */
	private function page_settings($post_id)
	{
		$excluded = $this->sitemap_excluded();

		$robots = (string) get_post_meta($post_id, '_digispot_meta_robots', true);
		if (isset($this->schema_rows[$post_id])) {
			// Primed with the list screen; same shape the manager returns.
			$config = $this->schema_rows[$post_id];
		} else {
			$config = class_exists('Digispot_Page_Schema_Manager') ? Digispot_Page_Schema_Manager::get_page_schema_with_fallback($post_id) : null;
		}
		$fields = get_post_meta($post_id, '_digispot_schema_fields', true);
		$fields = is_array($fields) ? $fields : array();

		$custom = $config && empty($config['auto_generate']) && !empty($config['schema_json']);
		$mode   = $config ? (string) $config['schema_mode'] : 'site_and_page';

		$post      = get_post($post_id);
		$auto_type = 'Article';
		if ($post) {
			$rule      = class_exists('Digispot_Page_Schema_Manager') ? Digispot_Page_Schema_Manager::resolve_template_type($post) : null;
			$auto_type = $rule ? $rule : ('post' === $post->post_type ? 'Article' : 'WebPage');
		}

		return array(
			'index'      => false === strpos($robots, 'noindex') && false === strpos($robots, 'none'),
			'follow'     => false === strpos($robots, 'nofollow') && false === strpos($robots, 'none'),
			'canonical'  => (string) get_post_meta($post_id, '_digispot_canonical_url', true),
			'sitemap'    => !isset($excluded[(int) $post_id]),
			'business'   => 'page_only' !== $mode,
			'schemaType' => 'site_only' === $mode ? 'none' : ($custom ? 'custom' : (string) ($fields['type'] ?? '')),
			'autoType'   => $auto_type,
			'location'   => (int) get_post_meta($post_id, '_digispot_local_location', true),
		);
	}

	/**
	 * Apply page-level SEO switches. Keys left out (or null) are not changed,
	 * so the Bulk Edit panel's "No change" maps straight onto this.
	 *
	 * @param int   $post_id  Post ID
	 * @param array $changes  Subset of page_settings() keys
	 * @param array $excluded Sitemap exclusion map, updated in place; the caller saves it once
	 * @return true|WP_Error
	 */
	private function apply_page_settings($post_id, array $changes, array &$excluded)
	{
		$current = $this->page_settings($post_id);

		// Validate the schema choice before writing anything.
		$type     = array_key_exists('schemaType', $changes) && null !== $changes['schemaType'] ? (string) $changes['schemaType'] : $current['schemaType'];
		$business = array_key_exists('business', $changes) && null !== $changes['business'] ? (bool) $changes['business'] : $current['business'];
		$touch_schema = (isset($changes['schemaType']) && $changes['schemaType'] !== $current['schemaType']) || (isset($changes['business']) && (bool) $changes['business'] !== $current['business']);

		if ($touch_schema) {
			if ('none' === $type && !$business) {
				return new WP_Error('digispot_schema', __('Keep the business schema or pick a page type — the page would have no schema at all.', 'digispot-ai'));
			}
			if ('' !== $type && !in_array($type, array('none', 'custom'), true) && !isset($this->schema_types()[$type])) {
				return new WP_Error('digispot_schema', __('Unknown schema type.', 'digispot-ai'));
			}
			if (in_array($type, array('FAQPage', 'HowTo', 'Recipe', 'Event', 'Course'), true)) {
				require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/page-schema/class-schema-types.php';
				$fields   = get_post_meta($post_id, '_digispot_schema_fields', true);
				$fields   = is_array($fields) ? $fields : array();
				$built    = Digispot_Schema_Types::build($type, get_post($post_id), $fields);
				$problems = $built ? Digispot_Schema_Types::validate($built) : array(__('This page has no content for that schema type.', 'digispot-ai'));
				if (!empty($problems)) {
					return new WP_Error('digispot_schema', implode(' ', $problems));
				}
			}
		}

		if (isset($changes['canonical'])) {
			$url = trim((string) $changes['canonical']);
			if ('' !== $url && !preg_match('#^https?://#i', $url)) {
				return new WP_Error('digispot_canonical', __('The canonical URL must start with http:// or https://', 'digispot-ai'));
			}
		}

		// Robots: keep any other directives (noarchive, max-snippet…) as they are.
		if (isset($changes['index']) || isset($changes['follow'])) {
			$index  = isset($changes['index']) ? (bool) $changes['index'] : $current['index'];
			$follow = isset($changes['follow']) ? (bool) $changes['follow'] : $current['follow'];
			update_post_meta($post_id, '_digispot_meta_robots', digispot_merge_robots(
				get_post_meta($post_id, '_digispot_meta_robots', true),
				array($index ? 'index' : 'noindex', $follow ? 'follow' : 'nofollow'),
				array('index', 'noindex', 'follow', 'nofollow', 'none', 'all')
			));
		}

		// Canonical: empty = the page itself.
		if (isset($changes['canonical'])) {
			$url = trim((string) $changes['canonical']);
			if ('' === $url) {
				delete_post_meta($post_id, '_digispot_canonical_url');
			} else {
				update_post_meta($post_id, '_digispot_canonical_url', esc_url_raw($url));
			}
		}

		if (isset($changes['sitemap'])) {
			if ($changes['sitemap']) {
				unset($excluded[(int) $post_id]);
			} else {
				$excluded[(int) $post_id] = true;
			}
		}

		if ($touch_schema && 'custom' !== $type) {
			// Declared type lives on the page (it outranks template rules).
			$fields = get_post_meta($post_id, '_digispot_schema_fields', true);
			$fields = is_array($fields) ? $fields : array();
			if ('' === $type || 'none' === $type) {
				unset($fields['type']);
			} else {
				$fields['type'] = $type;
			}
			if (empty($fields)) {
				delete_post_meta($post_id, '_digispot_schema_fields');
			} else {
				update_post_meta($post_id, '_digispot_schema_fields', $fields);
			}
		}
		if ($touch_schema && class_exists('Digispot_Page_Schema_Manager')) {
			$config = Digispot_Page_Schema_Manager::get_page_schema_with_fallback($post_id);
			$custom = 'custom' === $type;
			$mode   = 'none' === $type ? 'site_only' : ($business ? 'site_and_page' : 'page_only');
			$data   = array(
				'schema_mode'   => $mode,
				'auto_generate' => !$custom,
			);
			if ($custom && $config && !empty($config['schema_json'])) {
				$data['schema_json'] = $config['schema_json'];
				$data['schema_type'] = $config['schema_type'] ?? null;
			}
			Digispot_Page_Schema_Manager::save_page_schema($post_id, $data);
			unset($this->schema_rows[$post_id], $this->fields_cache[$post_id]);
		}

		if (isset($changes['location']) && function_exists('digispot_set_page_location')) {
			digispot_set_page_location($post_id, (int) $changes['location']);
		}

		return true;
	}

	/**
	 * Save the sitemap exclusion list if it changed.
	 *
	 * @param array $excluded id => true map
	 */
	private function save_sitemap_excluded(array $excluded)
	{
		$before = $this->sitemap_excluded();
		ksort($before);
		ksort($excluded);
		if (array_keys($before) !== array_keys($excluded)) {
			update_option('digispot_exclude_posts', wp_json_encode(array_map('intval', array_keys($excluded))));
		}
		$this->excluded_cache = $excluded;
	}

	/**
	 * Length verdict for a title or description: good inside the range, warn outside.
	 *
	 * @param int $length Character count
	 * @param int $min    Low end of the good range
	 * @param int $max    Recommended maximum
	 * @return string CSS modifier
	 */
	private function length_class($length, $min, $max)
	{
		if (0 === $length) {
			return 'is-empty';
		}
		return ($length >= $min && $length <= $max) ? 'is-good' : 'is-warn';
	}

	/**
	 * Edit button that opens the Edit SEO dialog for this row.
	 *
	 * @param array  $fields Output of seo_fields()
	 * @param string $focus  Field to focus when the dialog opens
	 * @param string $label  Button text
	 */
	private function render_edit_button($fields, $focus, $label)
	{
		echo '<button type="button" class="button-link digispot-seo-edit" data-focus="' . esc_attr($focus) . '" data-seo="' . esc_attr(wp_json_encode($fields)) . '">' . esc_html($label) . '</button>';
	}

	/**
	 * Search Snippet column: the title and description as Google would show
	 * them, two lines each, with length checks and one Edit button.
	 *
	 * @param int $post_id Post ID
	 */
	private function render_snippet_column($post_id)
	{
		$access = $this->row_access($post_id);
		if ('none' === $access) {
			$this->render_private_cell();
			return;
		}
		$f = $this->seo_fields($post_id);

		$title      = '' !== $f['title'] ? $f['title'] : $f['autoTitle'];
		$desc       = '' !== $f['desc'] ? $f['desc'] : $f['autoDesc'];
		$title_len  = mb_strlen($title);
		$desc_len   = mb_strlen($desc);
		$auto_label = __('Auto', 'digispot-ai');

		echo '<div class="digispot-snippet">';
		echo '<span class="digispot-snippet-title' . ('' === $f['title'] ? ' is-auto' : '') . '">' . esc_html($title) . '</span>';
		if ('' !== $desc) {
			echo '<span class="digispot-snippet-desc' . ('' === $f['desc'] ? ' is-auto' : '') . '">' . esc_html($desc) . '</span>';
		} else {
			echo '<span class="digispot-snippet-desc is-missing">' . esc_html__('No description', 'digispot-ai') . '</span>';
		}
		echo '<span class="digispot-snippet-meta">';
		if ('edit' === $access) {
			$this->render_edit_button($f, 'title', __('Edit', 'digispot-ai'));
		}
		/* translators: 1: title length, 2: recommended max */
		echo '<span class="digispot-len ' . esc_attr($this->length_class($title_len, 30, 60)) . '" title="' . esc_attr__('Title length (aim for 30–60)', 'digispot-ai') . '">' . esc_html(sprintf(__('Title %1$d/%2$d', 'digispot-ai'), $title_len, 60)) . ('' === $f['title'] ? ' · ' . esc_html($auto_label) : '') . '</span>';
		/* translators: 1: description length, 2: recommended max */
		echo '<span class="digispot-len ' . esc_attr($this->length_class($desc_len, 120, 160)) . '" title="' . esc_attr__('Description length (aim for 120–160)', 'digispot-ai') . '">' . esc_html(sprintf(__('Desc %1$d/%2$d', 'digispot-ai'), $desc_len, 160)) . ('' === $f['desc'] && '' !== $desc ? ' · ' . esc_html($auto_label) : '') . '</span>';
		echo '</span>';
		$this->render_override_tags($f);
		echo '</div>';
	}

	/**
	 * Small tags for every page-level setting that differs from the site
	 * default, so overrides are visible without opening the page.
	 * (noindex is shown in the SEO Score cell.)
	 *
	 * @param array $f Output of seo_fields()
	 */
	private function render_override_tags($f)
	{
		$st   = $f['settings'];
		$tags = array();
		if ('' !== $st['canonical'] && untrailingslashit($st['canonical']) !== untrailingslashit($f['url'])) {
			$tags[] = array(__('Canonical → other URL', 'digispot-ai'), $st['canonical'], 'is-warn');
		}
		if ($st['index'] && !$st['sitemap']) {
			$tags[] = array(__('Not in sitemap', 'digispot-ai'), __('Excluded from the XML sitemap', 'digispot-ai'), '');
		}
		if (!$st['follow']) {
			$tags[] = array(__('nofollow', 'digispot-ai'), __('Search engines are told not to follow links on this page', 'digispot-ai'), '');
		}
		if ('custom' === $st['schemaType']) {
			$tags[] = array(__('Custom schema', 'digispot-ai'), __('JSON-LD written in the page editor', 'digispot-ai'), '');
		} elseif ('none' === $st['schemaType']) {
			$tags[] = array(__('Business schema only', 'digispot-ai'), __('No page-type schema on this page', 'digispot-ai'), '');
		} elseif ('' !== $st['schemaType'] && isset($this->schema_types()[$st['schemaType']])) {
			/* translators: %s: schema type, e.g. Service */
			$tags[] = array(sprintf(__('%s schema', 'digispot-ai'), $this->schema_types()[$st['schemaType']]), __('Page type set on this page', 'digispot-ai'), '');
		}
		if (!$st['business']) {
			$tags[] = array(__('No business schema', 'digispot-ai'), __('The site business entity is left off this page', 'digispot-ai'), '');
		}
		$locations = $this->locations()['list'];
		if ($st['location'] && isset($locations[$st['location']])) {
			$tags[] = array('📍 ' . $locations[$st['location']], __('LocalBusiness for this location is added to the page', 'digispot-ai'), 'is-local');
		}
		if (empty($tags)) {
			return;
		}
		echo '<span class="digispot-tags">';
		foreach ($tags as $tag) {
			echo '<span class="digispot-tag ' . esc_attr($tag[2]) . '" title="' . esc_attr($tag[1]) . '">' . esc_html($tag[0]) . '</span>';
		}
		echo '</span>';
	}

	/**
	 * Focus Keyword column: the keyword (two lines max) and an Edit button.
	 *
	 * @param int $post_id Post ID
	 */
	private function render_keyword_column($post_id)
	{
		$access = $this->row_access($post_id);
		if ('none' === $access) {
			$this->render_private_cell();
			return;
		}
		$f = $this->seo_fields($post_id);
		echo '<div class="digispot-snippet">';
		if ('' !== $f['keyword']) {
			echo '<span class="digispot-keyword">' . esc_html($f['keyword']) . '</span>';
		} else {
			echo '<span class="digispot-snippet-desc is-missing">' . esc_html__('Not set', 'digispot-ai') . '</span>';
		}
		if ('edit' === $access) {
			echo '<span class="digispot-snippet-meta">';
			$this->render_edit_button($f, 'keyword', '' !== $f['keyword'] ? __('Edit', 'digispot-ai') : __('Add keyword', 'digispot-ai'));
			echo '</span>';
		}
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
	 * One-line Digispot summary above the Posts/Pages list: average score,
	 * what needs attention (each a filter link), search clicks, and the one
	 * prominent way into the Digispot app. Per-row links stay small.
	 */
	public function render_summary_strip()
	{
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (!$screen || !in_array($screen->id, array('edit-post', 'edit-page'), true)) {
			return;
		}
		$post_type = $screen->post_type;

		global $wpdb;
		$analysis = $wpdb->prefix . 'digispot_seo_analysis';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb.
		$stats = $wpdb->get_row($wpdb->prepare(
			"SELECT COUNT(*) AS total, ROUND(AVG(sa.overall_score)) AS avg_score,
				SUM(sa.critical_issues > 0) AS critical, SUM(sa.post_id IS NULL) AS not_audited
			 FROM {$wpdb->posts} p LEFT JOIN {$analysis} sa ON sa.post_id = p.ID
			 WHERE p.post_type = %s AND p.post_status IN ('publish','future','draft','pending','private')",
			$post_type
		), ARRAY_A);
		if (!$stats || !(int) $stats['total']) {
			return;
		}

		$clicks = null;
		if ($this->gsc_connected()) {
			$metrics = $wpdb->prefix . 'digispot_page_metrics';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb.
			$clicks = $wpdb->get_row($wpdb->prepare(
				"SELECT SUM(pm.gsc_clicks_7d) AS now_7d, SUM(pm.gsc_clicks_14d) AS both_14d
				 FROM {$metrics} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = %s",
				$post_type
			), ARRAY_A);
		}

		$base    = admin_url('edit.php?post_type=' . $post_type);
		$current = $this->current_seo_filter();
		$items   = array();

		if (null !== $stats['avg_score']) {
			/* translators: %d: average SEO score */
			$items[] = '<span class="digispot-strip-stat">' . sprintf(esc_html__('Avg score %s', 'digispot-ai'), '<strong>' . (int) $stats['avg_score'] . '</strong>') . '</span>';
		}
		$links = array(
			/* translators: %d: number of pages */
			'critical'    => array((int) $stats['critical'], _n('%d with critical issues', '%d with critical issues', (int) $stats['critical'], 'digispot-ai'), 'is-critical'),
			/* translators: %d: number of pages */
			'not_audited' => array((int) $stats['not_audited'], _n('%d not audited', '%d not audited', (int) $stats['not_audited'], 'digispot-ai'), ''),
		);
		foreach ($links as $filter => $link) {
			if ($link[0] <= 0) {
				continue;
			}
			$active  = $current === $filter;
			$href    = $active ? $base : add_query_arg('digispot_seo', $filter, $base);
			$items[] = '<a class="digispot-strip-link ' . esc_attr($link[2]) . ($active ? ' is-active' : '') . '" href="' . esc_url($href) . '">' . esc_html(sprintf($link[1], $link[0])) . '</a>';
		}
		if (0 === (int) $stats['critical'] && 0 === (int) $stats['not_audited']) {
			$items[] = '<span class="digispot-strip-stat is-good">' . esc_html__('No critical issues', 'digispot-ai') . '</span>';
		}
		if ($clicks && null !== $clicks['now_7d']) {
			$now   = (int) $clicks['now_7d'];
			/* translators: %s: number of search clicks in the last 7 days */
			$label = sprintf(esc_html__('%s search clicks (7d)', 'digispot-ai'), '<strong>' . esc_html(number_format_i18n($now)) . '</strong>');
			$items[] = '<span class="digispot-strip-stat">' . $label . $this->clicks_trend($now, (int) $clicks['both_14d'] - $now) . '</span>';
		}

		echo '<div class="notice digispot-strip">';
		echo '<span class="digispot-brand-mark" aria-hidden="true"></span><strong class="digispot-strip-name">' . esc_html__('Digispot SEO', 'digispot-ai') . '</strong>';
		echo '<span class="digispot-strip-items">' . implode('<span class="digispot-strip-sep" aria-hidden="true">·</span>', $items) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each item is escaped above.
		if ($this->app_access()) {
			$app_url = admin_url('admin.php?page=digispot-ai-seo-audit#/seo-audit?type=' . rawurlencode($post_type));
			/* translators: %s: post type plural label, e.g. Pages */
			echo '<a class="button button-primary digispot-strip-cta" href="' . esc_url($app_url) . '">' . esc_html(sprintf(__('Open %s in Digispot', 'digispot-ai'), get_post_type_object($post_type)->labels->name)) . ' ›</a>';
		}
		echo '</div>';
	}

	/**
	 * Selected SEO filter from the list dropdown, or '' when none.
	 *
	 * @return string
	 */
	private function current_seo_filter()
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$value = isset($_GET['digispot_seo']) ? sanitize_key(wp_unslash($_GET['digispot_seo'])) : '';
		return isset($this->seo_filters()[$value]) ? $value : '';
	}

	/**
	 * Print the SEO filter dropdown next to "All dates".
	 *
	 * @param string $post_type Post type of the list
	 * @param string $which     'top' or 'bottom'
	 */
	public function render_seo_filter($post_type, $which = 'top')
	{
		if ('top' !== $which || !in_array($post_type, array('post', 'page'), true)) {
			return;
		}
		$current = $this->current_seo_filter();
		echo '<label for="digispot-seo-filter" class="screen-reader-text">' . esc_html__('Filter by SEO', 'digispot-ai') . '</label>';
		echo '<select name="digispot_seo" id="digispot-seo-filter">';
		echo '<option value="">' . esc_html__('All SEO states', 'digispot-ai') . '</option>';
		foreach ($this->seo_filters() as $value => $label) {
			echo '<option value="' . esc_attr($value) . '"' . selected($current, $value, false) . '>' . esc_html($label) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Order the list by SEO score and apply the SEO filter. Pages not audited
	 * yet sort last in either direction.
	 *
	 * @param array    $clauses Query clauses
	 * @param WP_Query $query   Query object
	 * @return array
	 */
	public function handle_column_sorting($clauses, $query)
	{
		if (!is_admin() || !$query->is_main_query() || !in_array($query->get('post_type'), array('post', 'page'), true)) {
			return $clauses;
		}

		$sort   = 'digispot_seo_score' === $query->get('orderby');
		$filter = $this->current_seo_filter();
		if (!$sort && '' === $filter) {
			return $clauses;
		}

		global $wpdb;
		$analysis = $wpdb->prefix . 'digispot_seo_analysis';
		$clauses['join'] .= " LEFT JOIN {$analysis} AS digispot_sa ON digispot_sa.post_id = {$wpdb->posts}.ID";

		switch ($filter) {
			case 'critical':
				$clauses['where'] .= ' AND digispot_sa.critical_issues > 0';
				break;
			case 'needs_work':
				$clauses['where'] .= ' AND digispot_sa.overall_score < 60';
				break;
			case 'not_audited':
				$clauses['where'] .= ' AND digispot_sa.post_id IS NULL';
				break;
			case 'noindex':
				$clauses['where'] .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} digispot_rm WHERE digispot_rm.post_id = {$wpdb->posts}.ID AND digispot_rm.meta_key = '_digispot_meta_robots' AND (digispot_rm.meta_value LIKE '%noindex%' OR digispot_rm.meta_value LIKE '%none%'))";
				break;
			case 'opportunity':
				$metrics = $wpdb->prefix . 'digispot_page_metrics';
				$clauses['join']  .= " INNER JOIN {$metrics} AS digispot_pm ON digispot_pm.post_id = {$wpdb->posts}.ID";
				$clauses['where'] .= ' AND digispot_pm.gsc_impressions_7d > 0 AND digispot_sa.overall_score < 80';
				if (!$sort) {
					// Most-seen pages first: fixing those pays back soonest.
					$clauses['orderby'] = "digispot_pm.gsc_impressions_7d DESC, {$wpdb->posts}.post_date DESC";
				}
				break;
			case 'not_indexed':
				if ($this->index_table_ready()) {
					$index = $wpdb->prefix . 'digispot_index_status';
					$clauses['join']  .= " INNER JOIN {$index} AS digispot_ix ON digispot_ix.post_id = {$wpdb->posts}.ID";
					$clauses['where'] .= " AND digispot_ix.bucket IN ('not_indexed', 'excluded')";
				} else {
					$clauses['where'] .= ' AND 1 = 0';
				}
				break;
		}

		if ($sort) {
			$order = 'ASC' === strtoupper((string) $query->get('order')) ? 'ASC' : 'DESC';
			$clauses['orderby'] = "digispot_sa.overall_score IS NULL, digispot_sa.overall_score {$order}, {$wpdb->posts}.post_date DESC";
		}

		return $clauses;
	}

	/**
	 * Save the Edit SEO dialog: title, description and focus keyword in one
	 * request. Returns the re-rendered cells so the row updates in place.
	 */
	public function ajax_save_seo()
	{
		check_ajax_referer('digispot-bulk-edit', 'nonce');

		$post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
		if (!$post_id || !Digispot_Role_Manager::can_edit_post_seo($post_id)) {
			wp_send_json_error(array('message' => __('You can’t change this page’s SEO. Ask an editor or administrator to make this change.', 'digispot-ai')), 403);
		}

		// Plain text only: these land in <title> and <meta> tags, never HTML.
		$fields = array(
			'_digispot_meta_title'       => isset($_POST['title']) ? sanitize_text_field(wp_unslash($_POST['title'])) : null,
			'_digispot_meta_description' => isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : null,
			'_digispot_focus_keyword'    => isset($_POST['keyword']) ? sanitize_text_field(wp_unslash($_POST['keyword'])) : null,
		);
		// Page settings first: a rejected schema or canonical saves nothing.
		$raw      = isset($_POST['settings']) && is_array($_POST['settings']) ? wp_unslash($_POST['settings']) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key is cast/sanitized below.
		$changes  = array();
		foreach (array('index', 'follow', 'sitemap', 'business') as $flag) {
			if (isset($raw[$flag])) {
				$changes[$flag] = '1' === (string) $raw[$flag];
			}
		}
		if (isset($raw['canonical'])) {
			$changes['canonical'] = sanitize_text_field((string) $raw['canonical']);
		}
		if (isset($raw['schemaType'])) {
			$changes['schemaType'] = sanitize_text_field((string) $raw['schemaType']);
		}
		if (isset($raw['location'])) {
			$changes['location'] = absint($raw['location']);
		}
		$excluded = $this->sitemap_excluded();
		$result   = $this->apply_page_settings($post_id, $changes, $excluded);
		if (is_wp_error($result)) {
			wp_send_json_error(array('message' => $result->get_error_message()), 400);
		}
		$this->save_sitemap_excluded($excluded);

		foreach ($fields as $key => $value) {
			if (null === $value) {
				continue;
			}
			if ('' === $value) {
				delete_post_meta($post_id, $key);
			} else {
				update_post_meta($post_id, $key, wp_slash($value));
			}
		}

		// Re-audit so the score column catches up.
		do_action('digispot_queue_analysis', $post_id);

		// Re-rendered cells must show what was just saved, not the values read before it.
		unset($this->fields_cache[$post_id], $this->schema_rows[$post_id]);

		ob_start();
		$this->render_snippet_column($post_id);
		$snippet = ob_get_clean();
		ob_start();
		$this->render_keyword_column($post_id);
		$keyword = ob_get_clean();
		$this->analysis_rows = null; // score cell re-reads the (possibly re-queued) audit row
		ob_start();
		$this->render_score_column($post_id);
		$score = ob_get_clean();

		wp_send_json_success(array(
			'message' => __('SEO details saved. The page is queued for a fresh audit.', 'digispot-ai'),
			'cells'   => array(
				'digispot_snippet'       => $snippet,
				'digispot_focus_keyword' => $keyword,
				'digispot_seo_score'     => $score,
			),
		));
	}

	/**
	 * Page settings block of the Edit SEO dialog: indexing, canonical,
	 * sitemap, schema and location, each showing what the site does by default.
	 */
	private function render_settings_fields()
	{
		$loc        = $this->locations();
		$site_name  = $loc['site'] && isset($loc['list'][$loc['site']]) ? $loc['list'][$loc['site']] : get_bloginfo('name');
		?>
		<fieldset class="digispot-seo-settings">
			<legend><?php esc_html_e('Search engines', 'digispot-ai'); ?></legend>

			<div class="digispot-seo-row">
				<span class="digispot-seo-row-label"><?php esc_html_e('Indexing', 'digispot-ai'); ?></span>
				<span class="digispot-seg" role="radiogroup">
					<label><input type="radio" name="s_index" value="1" /><span><?php esc_html_e('Index', 'digispot-ai'); ?></span></label>
					<label><input type="radio" name="s_index" value="0" /><span><?php esc_html_e('Noindex', 'digispot-ai'); ?></span></label>
				</span>
				<span class="digispot-seg" role="radiogroup">
					<label><input type="radio" name="s_follow" value="1" /><span><?php esc_html_e('Follow links', 'digispot-ai'); ?></span></label>
					<label><input type="radio" name="s_follow" value="0" /><span><?php esc_html_e('Nofollow', 'digispot-ai'); ?></span></label>
				</span>
			</div>

			<div class="digispot-seo-row">
				<span class="digispot-seo-row-label"><?php esc_html_e('XML sitemap', 'digispot-ai'); ?></span>
				<span class="digispot-seg" role="radiogroup">
					<label><input type="radio" name="s_sitemap" value="1" /><span><?php esc_html_e('Include', 'digispot-ai'); ?></span></label>
					<label><input type="radio" name="s_sitemap" value="0" /><span><?php esc_html_e('Exclude', 'digispot-ai'); ?></span></label>
				</span>
				<span class="digispot-seo-note" data-note="sitemap"><?php esc_html_e('Noindex pages are always left out.', 'digispot-ai'); ?></span>
			</div>

			<div class="digispot-seo-row">
				<span class="digispot-seo-row-label"><?php esc_html_e('Canonical', 'digispot-ai'); ?></span>
				<span class="digispot-seg" role="radiogroup">
					<label><input type="radio" name="s_canonical_mode" value="self" /><span><?php esc_html_e('This page', 'digispot-ai'); ?></span></label>
					<label><input type="radio" name="s_canonical_mode" value="custom" /><span><?php esc_html_e('Another URL', 'digispot-ai'); ?></span></label>
				</span>
				<input type="url" name="s_canonical" class="digispot-seo-canonical" placeholder="https://" hidden />
			</div>
		</fieldset>

		<fieldset class="digispot-seo-settings">
			<legend><?php esc_html_e('Schema markup', 'digispot-ai'); ?></legend>

			<div class="digispot-seo-row">
				<span class="digispot-seo-row-label"><?php esc_html_e('Business', 'digispot-ai'); ?></span>
				<span class="digispot-seg" role="radiogroup">
					<label><input type="radio" name="s_business" value="1" /><span><?php esc_html_e('Show', 'digispot-ai'); ?></span></label>
					<label><input type="radio" name="s_business" value="0" /><span><?php esc_html_e('Hide', 'digispot-ai'); ?></span></label>
				</span>
				<?php /* translators: %s: business name from Local SEO / site settings */ ?>
				<span class="digispot-seo-note"><?php echo esc_html(sprintf(__('Site entity: %s', 'digispot-ai'), $site_name)); ?></span>
			</div>

			<div class="digispot-seo-row">
				<label class="digispot-seo-row-label" for="digispot-seo-type"><?php esc_html_e('Page type', 'digispot-ai'); ?></label>
				<select id="digispot-seo-type" name="s_schemaType">
					<option value="" data-auto><?php esc_html_e('Automatic', 'digispot-ai'); ?></option>
					<?php foreach ($this->schema_types() as $value => $label) : ?>
						<option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
					<?php endforeach; ?>
					<option value="none"><?php esc_html_e('None (business only)', 'digispot-ai'); ?></option>
					<option value="custom" disabled><?php esc_html_e('Custom JSON-LD (page editor)', 'digispot-ai'); ?></option>
				</select>
				<span class="digispot-seo-note" data-note="type"></span>
			</div>

			<?php if (!empty($loc['list'])) : ?>
			<div class="digispot-seo-row">
				<label class="digispot-seo-row-label" for="digispot-seo-location"><?php esc_html_e('Location', 'digispot-ai'); ?></label>
				<select id="digispot-seo-location" name="s_location">
					<?php /* translators: %s: the site's own business / location name */ ?>
					<option value="0"><?php echo esc_html(sprintf(__('Site default (%s)', 'digispot-ai'), $site_name)); ?></option>
					<?php foreach ($loc['list'] as $id => $name) : ?>
						<?php if ($id !== $loc['site']) : ?>
							<option value="<?php echo esc_attr($id); ?>"><?php echo esc_html($name); ?></option>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
				<span class="digispot-seo-note"><?php esc_html_e('Adds that branch’s LocalBusiness (address, hours, phone) to this page.', 'digispot-ai'); ?></span>
			</div>
			<?php endif; ?>
		</fieldset>
		<?php
	}

	/**
	 * Digispot block in the core Bulk Edit panel: the same page settings as
	 * the Edit SEO dialog, each defaulting to "No change".
	 *
	 * @param string $column_name Column the box is printed for
	 * @param string $post_type   Post type of the list
	 */
	public function render_bulk_edit_fields($column_name, $post_type)
	{
		static $done = false;
		if ($done || 'digispot_seo_score' !== $column_name || !in_array($post_type, array('post', 'page'), true) || !Digispot_Role_Manager::can_use_seo_tools()) {
			return;
		}
		$done = true;

		$no_change = '<option value="">' . esc_html__('— No Change —', 'digispot-ai') . '</option>';
		$loc       = $this->locations();
		wp_nonce_field('digispot-bulk-seo', 'digispot_bulk_seo_nonce');
		?>
		<fieldset class="inline-edit-col-right digispot-bulk-seo">
			<div class="inline-edit-col">
				<span class="title inline-edit-categories-label"><?php esc_html_e('Digispot SEO', 'digispot-ai'); ?></span>
				<label class="inline-edit-status alignleft">
					<span class="title"><?php esc_html_e('Indexing', 'digispot-ai'); ?></span>
					<select name="digispot_bulk[index]"><?php echo $no_change; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
						<option value="1"><?php esc_html_e('Index', 'digispot-ai'); ?></option>
						<option value="0"><?php esc_html_e('Noindex', 'digispot-ai'); ?></option>
					</select>
				</label>
				<label class="inline-edit-status alignleft">
					<span class="title"><?php esc_html_e('Links', 'digispot-ai'); ?></span>
					<select name="digispot_bulk[follow]"><?php echo $no_change; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
						<option value="1"><?php esc_html_e('Follow', 'digispot-ai'); ?></option>
						<option value="0"><?php esc_html_e('Nofollow', 'digispot-ai'); ?></option>
					</select>
				</label>
				<label class="inline-edit-status alignleft">
					<span class="title"><?php esc_html_e('Sitemap', 'digispot-ai'); ?></span>
					<select name="digispot_bulk[sitemap]"><?php echo $no_change; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
						<option value="1"><?php esc_html_e('Include', 'digispot-ai'); ?></option>
						<option value="0"><?php esc_html_e('Exclude', 'digispot-ai'); ?></option>
					</select>
				</label>
				<label class="inline-edit-status alignleft">
					<span class="title"><?php esc_html_e('Canonical', 'digispot-ai'); ?></span>
					<select name="digispot_bulk[canonical]"><?php echo $no_change; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
						<option value="self"><?php esc_html_e('Reset to self', 'digispot-ai'); ?></option>
					</select>
				</label>
				<label class="inline-edit-status alignleft">
					<span class="title"><?php esc_html_e('Business', 'digispot-ai'); ?></span>
					<select name="digispot_bulk[business]"><?php echo $no_change; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
						<option value="1"><?php esc_html_e('Show schema', 'digispot-ai'); ?></option>
						<option value="0"><?php esc_html_e('Hide schema', 'digispot-ai'); ?></option>
					</select>
				</label>
				<label class="inline-edit-status alignleft">
					<span class="title"><?php esc_html_e('Page type', 'digispot-ai'); ?></span>
					<select name="digispot_bulk[schemaType]"><?php echo $no_change; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
						<option value="auto"><?php esc_html_e('Automatic', 'digispot-ai'); ?></option>
						<option value="Article"><?php esc_html_e('Article', 'digispot-ai'); ?></option>
						<option value="WebPage"><?php esc_html_e('Web page', 'digispot-ai'); ?></option>
						<option value="Service"><?php esc_html_e('Service', 'digispot-ai'); ?></option>
					</select>
				</label>
				<?php if (!empty($loc['list'])) : ?>
				<label class="inline-edit-status alignleft">
					<span class="title"><?php esc_html_e('Location', 'digispot-ai'); ?></span>
					<select name="digispot_bulk[location]"><?php echo $no_change; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
						<option value="0"><?php esc_html_e('Site default', 'digispot-ai'); ?></option>
						<?php foreach ($loc['list'] as $id => $name) : ?>
							<?php if ($id !== $loc['site']) : ?>
								<option value="<?php echo esc_attr($id); ?>"><?php echo esc_html($name); ?></option>
							<?php endif; ?>
						<?php endforeach; ?>
					</select>
				</label>
				<?php endif; ?>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Save the Digispot block of the Bulk Edit panel for every updated post.
	 * Pages that would end up with an invalid setting are skipped, not half-saved.
	 *
	 * @param int[] $updated     IDs WordPress updated
	 * @param array $shared_data Submitted bulk-edit data
	 */
	public function save_bulk_edit_fields($updated, $shared_data)
	{
		if (empty($_REQUEST['digispot_bulk']) || !is_array($_REQUEST['digispot_bulk']) || !isset($_REQUEST['digispot_bulk_seo_nonce'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified on the next line.
			return;
		}
		if (!wp_verify_nonce(sanitize_key(wp_unslash($_REQUEST['digispot_bulk_seo_nonce'])), 'digispot-bulk-seo')) {
			return;
		}
		$raw     = wp_unslash($_REQUEST['digispot_bulk']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key is cast below.
		$changes = array();
		foreach (array('index', 'follow', 'sitemap', 'business') as $flag) {
			if (isset($raw[$flag]) && '' !== $raw[$flag]) {
				$changes[$flag] = '1' === (string) $raw[$flag];
			}
		}
		if (isset($raw['canonical']) && 'self' === $raw['canonical']) {
			$changes['canonical'] = '';
		}
		if (isset($raw['schemaType']) && '' !== $raw['schemaType']) {
			$type = sanitize_text_field((string) $raw['schemaType']);
			$changes['schemaType'] = 'auto' === $type ? '' : $type;
		}
		if (isset($raw['location']) && '' !== $raw['location']) {
			$changes['location'] = absint($raw['location']);
		}
		if (empty($changes)) {
			return;
		}

		$ids = $this->editable_ids($updated, array('post', 'page'));
		if (empty($ids)) {
			if ($this->skipped) {
				$this->set_bulk_notice($this->nothing_editable_message(), '', 'error');
			}
			return;
		}
		$token    = $this->snapshot($ids);
		$excluded = $this->sitemap_excluded();
		foreach ($ids as $post_id) {
			$post_changes = $changes;
			// Never replace JSON-LD someone wrote by hand in the page editor from a bulk run.
			if (isset($post_changes['schemaType']) && 'custom' === $this->page_settings($post_id)['schemaType']) {
				unset($post_changes['schemaType']);
			}
			$this->apply_page_settings($post_id, $post_changes, $excluded);
		}
		$this->save_sitemap_excluded($excluded);
		/* translators: %d: number of pages */
		$this->set_bulk_notice(sprintf(_n('Updated the Digispot SEO settings of %d page.', 'Updated the Digispot SEO settings of %d pages.', count($ids), 'digispot-ai'), count($ids)), $token);
	}

	/**
	 * Whether an AI provider (BYOK or Digispot managed) is set up.
	 *
	 * @return bool
	 */
	private function ai_ready()
	{
		if (!defined('DIGISPOT_AI_PLUGIN_DIR') || !file_exists(DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php')) {
			return false;
		}
		require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/ai/class-ai-manager.php';
		return Digispot_AI_Manager::instance()->is_configured();
	}

	/**
	 * Fill a title pattern's tokens for one post.
	 *
	 * @param string $pattern e.g. "{title} in {city} | {site}"
	 * @param int    $post_id Post ID
	 * @return string
	 */
	private function fill_pattern($pattern, $post_id)
	{
		$post = get_post($post_id);
		$loc  = $this->locations();
		$city = '';
		$location_id = (int) get_post_meta($post_id, '_digispot_local_location', true) ?: $loc['site'];
		if ($location_id) {
			global $wpdb;
			$table = $wpdb->prefix . 'digispot_local_seo_data';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			$city = (string) $wpdb->get_var($wpdb->prepare("SELECT city FROM {$table} WHERE id = %d", $location_id));
		}
		$cats     = 'post' === get_post_type($post_id) ? get_the_category($post_id) : array();
		$replace  = array(
			'{title}'    => $post ? html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8') : '',
			'{site}'     => html_entity_decode(get_bloginfo('name'), ENT_QUOTES, 'UTF-8'),
			'{city}'     => $city,
			'{category}' => !empty($cats) ? html_entity_decode($cats[0]->name, ENT_QUOTES, 'UTF-8') : '',
			'{year}'     => wp_date('Y'),
		);
		$out = strtr($pattern, $replace);
		// A token that resolved to nothing must not leave "in  |" behind.
		$out = preg_replace('/\s+(in|at|for|-|–|\|)\s+(?=(\||–|-|$))/u', ' ', $out);
		return trim(preg_replace('/\s{2,}/u', ' ', $out), " \t|–-");
	}

	/**
	 * Work out what one bulk operation would change on one post.
	 *
	 * @param string $op      replace | pattern | ai | redirect
	 * @param int    $post_id Post ID
	 * @param array  $args    Operation options
	 * @return array List of array( field, before, after ) — empty when nothing changes
	 */
	private function plan_change($op, $post_id, array $args)
	{
		$fields = array(
			'title'       => '_digispot_meta_title',
			'description' => '_digispot_meta_description',
		);
		$targets = 'both' === ($args['field'] ?? '') ? array('title', 'description') : array(('description' === ($args['field'] ?? '')) ? 'description' : 'title');
		$plan    = array();

		if ('replace' === $op) {
			$find = (string) ($args['find'] ?? '');
			if ('' === $find) {
				return array();
			}
			foreach ($targets as $field) {
				$before = (string) get_post_meta($post_id, $fields[$field], true);
				if ('' === $before) {
					continue; // automatic values stay automatic
				}
				$after = str_ireplace($find, (string) ($args['replace'] ?? ''), $before);
				if ($after !== $before) {
					$plan[] = array($field, $before, $after);
				}
			}
		} elseif ('pattern' === $op) {
			$before = (string) get_post_meta($post_id, '_digispot_meta_title', true);
			if ('' !== $before && 'overwrite' !== ($args['mode'] ?? '')) {
				return array();
			}
			$after = $this->fill_pattern((string) ($args['pattern'] ?? ''), $post_id);
			if ('' !== $after && $after !== $before) {
				$plan[] = array('title', $before, $after);
			}
		} elseif ('ai' === $op) {
			foreach ($targets as $field) {
				if ('' === (string) get_post_meta($post_id, $fields[$field], true)) {
					$plan[] = array($field, '', __('(written by AI when you apply)', 'digispot-ai'));
				}
			}
		} elseif ('redirect' === $op) {
			if ('publish' !== get_post_status($post_id)) {
				return array();
			}
			$from   = wp_make_link_relative((string) get_permalink($post_id));
			$target = '410' === (string) ($args['type'] ?? '') ? __('410 Gone', 'digispot-ai') : (string) ($args['target'] ?? '');
			$plan[] = array('redirect', $from, $target . (!empty($args['draft']) ? ' · ' . __('moved to draft', 'digispot-ai') : ''));
		}
		return $plan;
	}

	/**
	 * Bulk SEO editor endpoint. step = preview | snapshot | apply | finish.
	 * The dialog previews, snapshots once (for undo), applies in small
	 * batches (AI calls are slow) and finishes by queueing the result notice.
	 */
	public function ajax_bulk_seo()
	{
		check_ajax_referer('digispot-bulk-edit', 'nonce');

		$step = isset($_POST['step']) ? sanitize_key(wp_unslash($_POST['step'])) : '';
		$op   = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
		if (!in_array($op, array('replace', 'pattern', 'ai', 'redirect'), true)) {
			wp_send_json_error(array('message' => __('Unknown operation.', 'digispot-ai')), 400);
		}
		$raw_args = isset($_POST['args']) && is_array($_POST['args']) ? wp_unslash($_POST['args']) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each key sanitized below.
		$args     = array(
			'field'   => sanitize_key($raw_args['field'] ?? 'title'),
			'find'    => sanitize_text_field($raw_args['find'] ?? ''),
			'replace' => sanitize_text_field($raw_args['replace'] ?? ''),
			'pattern' => sanitize_text_field($raw_args['pattern'] ?? ''),
			'mode'    => sanitize_key($raw_args['mode'] ?? 'empty'),
			'type'    => sanitize_key($raw_args['type'] ?? '301'),
			'target'  => esc_url_raw(trim((string) ($raw_args['target'] ?? ''))),
			'draft'   => !empty($raw_args['draft']) && '0' !== (string) $raw_args['draft'],
		);

		$ids = $this->editable_ids((array) ($_POST['ids'] ?? array()), array('post', 'page')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint() per ID.
		if (empty($ids) && 'finish' !== $step) {
			$message = $this->skipped ? $this->nothing_editable_message() : __('Select at least one page you can edit.', 'digispot-ai');
			wp_send_json_error(array('message' => $message), $this->skipped ? 403 : 400);
		}

		if ('ai' === $op && !$this->ai_ready()) {
			wp_send_json_error(array('message' => __('Set up an AI provider in Settings → AI provider first.', 'digispot-ai')), 400);
		}
		if ('redirect' === $op && '410' !== $args['type'] && '' === $args['target']) {
			wp_send_json_error(array('message' => __('Enter the URL these pages should redirect to.', 'digispot-ai')), 400);
		}
		if ('redirect' === $op && (!current_user_can('manage_options') || !class_exists('Digispot_Redirects_Manager'))) {
			wp_send_json_error(array('message' => __('Only administrators can create redirects.', 'digispot-ai')), 403);
		}

		if ('preview' === $step) {
			$rows  = array();
			$total = 0;
			foreach ($ids as $id) {
				foreach ($this->plan_change($op, $id, $args) as $change) {
					$total++;
					if (count($rows) < 50) {
						$rows[] = array(
							'page'   => html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8'),
							'field'  => $change[0],
							'before' => $change[1],
							'after'  => $change[2],
						);
					}
				}
			}
			wp_send_json_success(array('rows' => $rows, 'total' => $total, 'pages' => count($ids), 'skipped' => $this->skipped));
		}

		if ('snapshot' === $step) {
			wp_send_json_success(array('token' => 'redirect' === $op ? '' : $this->snapshot($ids)));
		}

		if ('apply' === $step) {
			$changed = 0;
			$errors  = array();
			// Each page is changed once per run: a repeated request (timeout retry,
			// double submit) must not apply a find/replace to its own output again.
			$run_token = isset($_POST['token']) ? sanitize_key(wp_unslash($_POST['token'])) : '';
			if ('' !== $run_token) {
				$done_key = 'digispot_bulk_done_' . $run_token;
				$done     = (array) get_transient($done_key);
				$ids      = array_values(array_diff($ids, array_map('intval', $done)));
				set_transient($done_key, array_values(array_unique(array_merge(array_map('intval', $done), $ids))), DAY_IN_SECONDS);
			}
			$redirects = 'redirect' === $op ? new Digispot_Redirects_Manager() : null;
			$stopped = false;
			foreach ($ids as $id) {
				if ('ai' === $op) {
					if ($stopped) {
						break;
					}
					require_once DIGISPOT_AI_PLUGIN_DIR . 'includes/class-ai-generator.php';
					$generator = new Digispot_AI_Generator();
					foreach ($this->plan_change($op, $id, $args) as $change) {
						$result = $generator->generate($id, 'title' === $change[0] ? 'meta_title' : 'meta_description');
						if (!empty($result['success'])) {
							$changed++;
						} else {
							$message  = (string) ($result['error'] ?? __('AI request failed.', 'digispot-ai'));
							$errors[] = $message;
							// Out of credits, a rejected key or no provider fails every
							// page the same way: stop instead of calling the AI again.
							$kind = class_exists('Digispot_AI_Manager') ? Digispot_AI_Manager::error_kind($message) : 'other';
							if (in_array($kind, array('credits', 'auth', 'setup'), true)) {
								$stopped = true;
								break;
							}
						}
					}
					continue;
				}
				foreach ($this->plan_change($op, $id, $args) as $change) {
					if ('redirect' === $change[0]) {
						$type   = '410' === $args['type'] ? 410 : 301;
						$target = 410 === $type ? '' : $args['target'];
						$result = $redirects->create_redirect($change[1], $target, $type);
						if (is_wp_error($result)) {
							$errors[] = $result->get_error_message();
							continue;
						}
						// In SEO change history (source: bulk), so it can be undone there.
						if (class_exists('Digispot_Fix_Log_Recorder') && !empty($result['id'])) {
							Digispot_Fix_Log_Recorder::run(
								array('source' => 'bulk'),
								static function () use ($result, $change, $target, $type) {
									Digispot_Fix_Log_Recorder::record('redirect', (int) $result['id'], '@redirect', 'add', null, array('source' => $change[1], 'target' => $target, 'type' => $type));
								}
							);
						}
						if ($args['draft']) {
							wp_update_post(array('ID' => $id, 'post_status' => 'draft'));
						}
						$changed++;
						continue;
					}
					update_post_meta($id, 'title' === $change[0] ? '_digispot_meta_title' : '_digispot_meta_description', wp_slash($change[2]));
					do_action('digispot_queue_analysis', $id);
					$changed++;
				}
			}
			wp_send_json_success(array('changed' => $changed, 'failed' => count($errors), 'errors' => array_values(array_unique($errors)), 'stopped' => !empty($stopped)));
		}

		if ('finish' === $step) {
			$changed = isset($_POST['changed']) ? absint($_POST['changed']) : 0;
			$token   = isset($_POST['token']) ? sanitize_key(wp_unslash($_POST['token'])) : '';
			$labels  = array(
				/* translators: %d: number of changes */
				'replace'  => _n('Find & replace changed %d field.', 'Find & replace changed %d fields.', $changed, 'digispot-ai'),
				/* translators: %d: number of titles */
				'pattern'  => _n('Applied the title pattern to %d page.', 'Applied the title pattern to %d pages.', $changed, 'digispot-ai'),
				/* translators: %d: number of fields */
				'ai'       => _n('AI wrote %d missing field.', 'AI wrote %d missing fields.', $changed, 'digispot-ai'),
				/* translators: %d: number of redirects */
				'redirect' => _n('Created %d redirect. Manage it under Technical SEO → Redirects & 404s.', 'Created %d redirects. Manage them under Technical SEO → Redirects.', $changed, 'digispot-ai'),
			);
			$message = sprintf($labels[$op], $changed);
			$failed  = isset($_POST['failed']) ? absint($_POST['failed']) : 0;
			if ($failed > 0) {
				$reason   = isset($_POST['error']) ? sanitize_text_field(wp_unslash($_POST['error'])) : '';
				/* translators: 1: number of fields or pages not changed, 2: reason */
				$message .= ' ' . sprintf(_n('%1$d could not be changed: %2$s', '%1$d could not be changed: %2$s', $failed, 'digispot-ai'), $failed, '' !== $reason ? $reason : __('unknown error', 'digispot-ai'));
			}
			$this->set_bulk_notice($message, $changed > 0 ? $token : '', $failed > 0 ? 'warning' : 'success'); // No Undo when nothing changed.
			wp_send_json_success();
		}

		wp_send_json_error(array('message' => __('Unknown step.', 'digispot-ai')), 400);
	}

	/**
	 * Bulk SEO editor dialog, opened from the "Bulk SEO editor…" bulk action.
	 */
	private function render_bulk_dialog()
	{
		$ai = $this->ai_ready();
		?>
		<dialog id="digispot-bulk-dialog" class="digispot-seo-dialog" aria-labelledby="digispot-bulk-title">
			<form method="dialog" class="digispot-seo-form">
				<header class="digispot-seo-head">
					<h2 id="digispot-bulk-title"><?php esc_html_e('Bulk SEO editor', 'digispot-ai'); ?></h2>
					<p class="digispot-seo-page" data-bulk-count></p>
					<button type="button" class="digispot-seo-close" data-close aria-label="<?php esc_attr_e('Close', 'digispot-ai'); ?>">&times;</button>
				</header>

				<div class="digispot-bulk-ops" role="radiogroup">
					<label><input type="radio" name="op" value="replace" checked /><span><strong><?php esc_html_e('Find & replace', 'digispot-ai'); ?></strong><?php esc_html_e('Change text in custom titles or descriptions', 'digispot-ai'); ?></span></label>
					<label><input type="radio" name="op" value="pattern" /><span><strong><?php esc_html_e('Title pattern', 'digispot-ai'); ?></strong><?php esc_html_e('e.g. {title} in {city} | {site}', 'digispot-ai'); ?></span></label>
					<label><input type="radio" name="op" value="ai" <?php disabled(!$ai); ?> /><span><strong><?php esc_html_e('AI: write missing', 'digispot-ai'); ?></strong><?php echo $ai ? esc_html__('Only fills empty titles/descriptions', 'digispot-ai') : esc_html__('Set up an AI provider first', 'digispot-ai'); ?></span></label>
					<?php if (current_user_can('manage_options')) : ?>
					<label><input type="radio" name="op" value="redirect" /><span><strong><?php esc_html_e('Redirect & retire', 'digispot-ai'); ?></strong><?php esc_html_e('301 to a URL or 410 gone', 'digispot-ai'); ?></span></label>
					<?php endif; ?>
				</div>

				<div class="digispot-bulk-args" data-op="replace">
					<div class="digispot-seo-row">
						<select name="field"><option value="title"><?php esc_html_e('SEO titles', 'digispot-ai'); ?></option><option value="description"><?php esc_html_e('Meta descriptions', 'digispot-ai'); ?></option><option value="both"><?php esc_html_e('Both', 'digispot-ai'); ?></option></select>
						<input type="text" name="find" placeholder="<?php esc_attr_e('Find (e.g. 2025)', 'digispot-ai'); ?>" />
						<input type="text" name="replace" placeholder="<?php esc_attr_e('Replace with (e.g. 2026)', 'digispot-ai'); ?>" />
					</div>
					<p class="digispot-seo-hint"><?php esc_html_e('Case-insensitive. Pages using the automatic title/description are left as they are.', 'digispot-ai'); ?></p>
				</div>
				<div class="digispot-bulk-args" data-op="pattern" hidden>
					<div class="digispot-seo-row">
						<input type="text" name="pattern" value="{title} in {city} | {site}" class="digispot-seo-canonical" />
						<select name="mode"><option value="empty"><?php esc_html_e('Only pages without a title', 'digispot-ai'); ?></option><option value="overwrite"><?php esc_html_e('Overwrite existing titles', 'digispot-ai'); ?></option></select>
					</div>
					<p class="digispot-seo-hint"><?php esc_html_e('Tokens: {title} {site} {city} {category} {year}. {city} comes from the page’s location, else the site’s.', 'digispot-ai'); ?></p>
				</div>
				<div class="digispot-bulk-args" data-op="ai" hidden>
					<div class="digispot-seo-row">
						<select name="field"><option value="both"><?php esc_html_e('Titles and descriptions', 'digispot-ai'); ?></option><option value="title"><?php esc_html_e('Titles only', 'digispot-ai'); ?></option><option value="description"><?php esc_html_e('Descriptions only', 'digispot-ai'); ?></option></select>
					</div>
					<p class="digispot-seo-hint"><?php esc_html_e('Uses your AI provider (Digispot credits when managed). Runs a few pages at a time.', 'digispot-ai'); ?></p>
				</div>
				<div class="digispot-bulk-args" data-op="redirect" hidden>
					<div class="digispot-seo-row">
						<select name="type"><option value="301"><?php esc_html_e('301 to URL', 'digispot-ai'); ?></option><option value="410"><?php esc_html_e('410 Gone', 'digispot-ai'); ?></option></select>
						<input type="url" name="target" placeholder="https://" class="digispot-seo-canonical" />
						<label><input type="checkbox" name="draft" value="1" checked /> <?php esc_html_e('Move to draft', 'digispot-ai'); ?></label>
					</div>
					<p class="digispot-seo-hint"><?php esc_html_e('Redirects are not part of Undo — remove them under Technical SEO → Redirects & 404s.', 'digispot-ai'); ?></p>
				</div>

				<div class="digispot-bulk-preview" hidden></div>
				<p class="digispot-seo-error" role="alert" hidden></p>

				<footer class="digispot-seo-foot">
					<span class="digispot-seo-hint" data-bulk-status></span>
					<span class="digispot-seo-actions">
						<button type="button" class="button" data-close><?php esc_html_e('Cancel', 'digispot-ai'); ?></button>
						<button type="button" class="button" data-bulk-preview><?php esc_html_e('Preview', 'digispot-ai'); ?></button>
						<button type="button" class="button button-primary" data-bulk-apply disabled><?php esc_html_e('Apply', 'digispot-ai'); ?></button>
					</span>
				</footer>
			</form>
		</dialog>
		<?php
	}

	/**
	 * The Edit SEO dialog, printed once per Posts/Pages list screen.
	 */
	public function render_edit_dialog()
	{
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (!$screen || !in_array($screen->id, array('edit-post', 'edit-page'), true)) {
			return;
		}
		?>
		<dialog id="digispot-seo-dialog" class="digispot-seo-dialog" aria-labelledby="digispot-seo-dialog-title">
			<form method="dialog" class="digispot-seo-form">
				<header class="digispot-seo-head">
					<h2 id="digispot-seo-dialog-title"><?php esc_html_e('Edit SEO', 'digispot-ai'); ?></h2>
					<p class="digispot-seo-page"></p>
					<button type="button" class="digispot-seo-close" data-close aria-label="<?php esc_attr_e('Close', 'digispot-ai'); ?>">&times;</button>
				</header>

				<div class="digispot-seo-preview" aria-label="<?php esc_attr_e('Google preview', 'digispot-ai'); ?>">
					<span class="digispot-seo-preview-label"><?php esc_html_e('Google preview', 'digispot-ai'); ?></span>
					<span class="digispot-seo-preview-url"></span>
					<span class="digispot-seo-preview-title"></span>
					<span class="digispot-seo-preview-desc"></span>
				</div>

				<label class="digispot-seo-field">
					<span class="digispot-seo-label"><?php esc_html_e('SEO title', 'digispot-ai'); ?> <span class="digispot-seo-count" data-count="title" data-min="30" data-max="60"></span></span>
					<input type="text" name="title" autocomplete="off" />
					<span class="digispot-seo-hint"><?php esc_html_e('Leave empty to use the page title. Aim for 30–60 characters.', 'digispot-ai'); ?></span>
				</label>

				<label class="digispot-seo-field">
					<span class="digispot-seo-label"><?php esc_html_e('Meta description', 'digispot-ai'); ?> <span class="digispot-seo-count" data-count="description" data-min="120" data-max="160"></span></span>
					<textarea name="description" rows="3"></textarea>
					<span class="digispot-seo-hint"><?php esc_html_e('Leave empty to use the excerpt. Aim for 120–160 characters.', 'digispot-ai'); ?></span>
				</label>

				<label class="digispot-seo-field">
					<span class="digispot-seo-label"><?php esc_html_e('Focus keyword', 'digispot-ai'); ?></span>
					<input type="text" name="keyword" autocomplete="off" />
					<span class="digispot-seo-hint digispot-seo-kw-check"></span>
				</label>

				<?php $this->render_settings_fields(); ?>

				<p class="digispot-seo-error" role="alert" hidden></p>

				<footer class="digispot-seo-foot">
					<a class="digispot-seo-audit-link" href="#"><?php esc_html_e('Open full page audit', 'digispot-ai'); ?></a>
					<span class="digispot-seo-actions">
						<button type="button" class="button" data-close><?php esc_html_e('Cancel', 'digispot-ai'); ?></button>
						<button type="submit" class="button button-primary digispot-seo-save"><?php esc_html_e('Save', 'digispot-ai'); ?></button>
					</span>
				</footer>
			</form>
		</dialog>
		<?php
		$this->render_bulk_dialog();
	}

	/**
	 * Enqueue admin scripts and styles
	 *
	 * @param string $hook Current admin page hook
	 */
	public function enqueue_scripts($hook)
	{
		// edit.php also lists products and other custom post types; the columns
		// (and these list-wide styles) belong to Posts and Pages only.
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if ($hook !== 'edit.php' || !$screen || !in_array($screen->post_type, array('post', 'page'), true)) {
			return;
		}

		wp_enqueue_script(
			'digispot-bulk-editor',
			DIGISPOT_AI_PLUGIN_URL . 'admin/js/bulk-editor.js',
			array('jquery'),
			(string) filemtime(DIGISPOT_AI_PLUGIN_DIR . 'admin/js/bulk-editor.js'),
			true
		);

		wp_localize_script(
			'digispot-bulk-editor',
			'digispotBulkEditor',
			array(
				'ajaxUrl'  => admin_url('admin-ajax.php'),
				'nonce'    => wp_create_nonce('digispot-bulk-edit'),
				'auditUrl' => $this->app_access() ? admin_url('admin.php?page=digispot-ai-seo-audit#/seo-audit/') : '',
				'i18n'     => array(
					'saving'     => __('Saving…', 'digispot-ai'),
					'save'       => __('Save', 'digispot-ai'),
					'failed'     => __('Save failed. Please try again.', 'digispot-ai'),
					'kwInTitle'  => __('In title', 'digispot-ai'),
					'kwNoTitle'  => __('Not in title', 'digispot-ai'),
					'kwInDesc'   => __('in description', 'digispot-ai'),
					'kwNoDesc'   => __('not in description', 'digispot-ai'),
					'auto'       => __('auto', 'digispot-ai'),
					'automatic'  => __('Automatic', 'digispot-ai'),
					'customNote'   => __('Written by hand in the page editor. Edit it there.', 'digispot-ai'),
					'noSchemaNote' => __('With the business hidden, pick a page type or the page has no schema.', 'digispot-ai'),
					'contentNote'  => __('Needs matching content on the page (questions, steps…). Checked when you save.', 'digispot-ai'),
					/* translators: %d: number of pages */
					'bulkCount'      => __('%d pages selected', 'digispot-ai'),
					'bulkNone'       => __('Select pages in the list first, then choose Bulk SEO editor again.', 'digispot-ai'),
					'bulkNothing'    => __('Nothing would change on the selected pages.', 'digispot-ai'),
					/* translators: %d: number of pages */
					'bulkSkipped'    => __('%d selected pages are left out because you can’t edit them.', 'digispot-ai'),
					'bulkPage'       => __('Page', 'digispot-ai'),
					'bulkBefore'     => __('Now', 'digispot-ai'),
					'bulkAfter'      => __('After', 'digispot-ai'),
					/* translators: %d: number of changes */
					'bulkWillChange' => __('%d changes. Title/description changes can be undone for 24 hours.', 'digispot-ai'),
					/* translators: 1: pages done so far, 2: total pages */
					'bulkProgress'   => __('Applying… %1$d of %2$d pages', 'digispot-ai'),
					'resetConfirm' => __('Reset the SEO title, description, keyword, canonical, robots, schema and location of the selected pages to the site defaults? You can undo this for 24 hours.', 'digispot-ai'),
				),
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
			/* Digispot columns get the same fixed widths on Posts and Pages */
			.wp-list-table .column-digispot_seo_score { width: 124px; }
			.wp-list-table .column-digispot_snippet { width: 300px; }
			.wp-list-table .column-digispot_focus_keyword { width: 130px; }
			.wp-list-table th.column-digispot_seo_score,
			.wp-list-table th.column-digispot_snippet,
			.wp-list-table th.column-digispot_focus_keyword { white-space: nowrap; }
			.wp-list-table .column-google_metrics { width: 118px; white-space: nowrap; }
			.wp-list-table td.column-google_metrics { white-space: normal; }

			/* Protect standard WordPress columns from being severely squished */
			.wp-list-table .column-author { min-width: 60px; }
			.wp-list-table .column-comments { min-width: 50px; }
			.wp-list-table .column-date { min-width: 110px; }
			.wp-list-table .column-categories { min-width: 90px; }
			.wp-list-table .column-tags { min-width: 90px; }

			/* Search snippet and keyword cells: two lines each, then an ellipsis */
			.digispot-snippet { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
			.digispot-snippet-title, .digispot-snippet-desc, .digispot-keyword {
				display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2;
				overflow: hidden; word-break: break-word;
			}
			.digispot-snippet-title { color: #1a0dab; font-size: 13px; line-height: 1.35; font-weight: 500; }
			.digispot-snippet-desc { color: #4d5156; font-size: 12px; line-height: 1.4; }
			.digispot-keyword { color: #1d2327; font-size: 12px; font-weight: 500; line-height: 1.4; }
			.digispot-snippet .is-auto { color: #6b7280; font-style: italic; font-weight: 400; }
			.digispot-snippet .is-missing { color: #9ca3af; font-style: italic; }
			.digispot-snippet-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; margin-top: 3px; font-size: 11px; }
			.digispot-seo-edit { color: #2271b1; font-size: 12px; font-weight: 500; }
			.digispot-seo-edit:hover { color: #135e96; text-decoration: underline; }
			.digispot-len { color: #9ca3af; white-space: nowrap; }
			.digispot-len.is-good { color: #15803d; }
			.digispot-len.is-warn { color: #b45309; }
			/* Brand mark + summary strip (the one prominent entry into the app) */
			.digispot-brand-mark { display: inline-block; width: 14px; height: 14px; margin-right: 5px; vertical-align: -2px; border-radius: 3px; background: #4E68F0 url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 20 20%27%3E%3Ctext x=%2710%27 y=%2715%27 font-family=%27Arial%27 font-weight=%27700%27 font-size=%2714%27 fill=%27white%27 text-anchor=%27middle%27%3ED%3C/text%3E%3C/svg%3E") center/contain no-repeat; }
			.digispot-strip.notice { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; margin: 12px 0 4px; padding: 8px 12px; border: 1px solid #dfe3fb; border-left: 3px solid #4E68F0; background: #f7f8ff; box-shadow: none; }
			.digispot-strip-name { color: #1d2327; margin-right: 4px; }
			.digispot-strip-items { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; color: #50575e; font-size: 13px; }
			.digispot-strip-sep { color: #c3c4c7; }
			.digispot-strip-link { text-decoration: none; font-weight: 500; }
			.digispot-strip-link.is-critical { color: #b32d2e; }
			.digispot-strip-link.is-active { text-decoration: underline; }
			.digispot-strip-stat.is-good { color: #15803d; }
			.digispot-strip-cta.button { margin-left: auto; background: #4E68F0; border-color: #4E68F0; }
			.digispot-strip-cta.button:hover, .digispot-strip-cta.button:focus { background: #3b54d6; border-color: #3b54d6; }
			.digispot-cta { font-size: 11px; font-weight: 600; color: #4E68F0; line-height: 1.2; opacity: .75; }
			.digispot-score-cell:hover .digispot-cta, .digispot-score-cell:focus .digispot-cta, tr:hover .digispot-cta { opacity: 1; }
			.digispot-score-circle.is-none { background: #e5e7eb; color: #6b7280; }
			.digispot-tags { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; }
			.digispot-tag { font-size: 10px; line-height: 1.6; padding: 0 6px; border-radius: 9px; background: #f3f4f6; color: #374151; border: 1px solid #e5e7eb; white-space: nowrap; }
			.digispot-tag.is-warn { background: #fffbeb; color: #92400e; border-color: #fde68a; }
			.digispot-tag.is-local { background: #eff6ff; color: #1e40af; border-color: #bfdbfe; }
			.digispot-row-saved td { transition: background-color 1.2s; background-color: #f0fdf4; }

			/* Edit SEO dialog */
			.digispot-seo-dialog { border: 0; border-radius: 10px; padding: 0; width: min(680px, calc(100vw - 32px)); max-height: calc(100vh - 48px); box-shadow: 0 20px 50px rgba(0,0,0,.25); }
			.digispot-seo-dialog::backdrop { background: rgba(15,23,42,.45); }
			.digispot-seo-form { display: flex; flex-direction: column; gap: 14px; padding: 20px 22px; margin: 0; }
			.digispot-seo-head { position: relative; padding-right: 32px; }
			.digispot-seo-head h2 { margin: 0; font-size: 17px; }
			.digispot-seo-page { margin: 2px 0 0; color: #6b7280; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
			.digispot-seo-close { position: absolute; top: -4px; right: -6px; border: 0; background: none; font-size: 24px; line-height: 1; color: #6b7280; cursor: pointer; padding: 4px 8px; }
			.digispot-seo-close:hover { color: #1d2327; }
			.digispot-seo-preview { display: flex; flex-direction: column; gap: 2px; padding: 12px 14px; border: 1px solid #e5e7eb; border-radius: 8px; background: #fff; font-family: arial, sans-serif; }
			.digispot-seo-preview-label { font-size: 10px; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: #9ca3af; margin-bottom: 2px; }
			.digispot-seo-preview-url { font-size: 12px; color: #202124; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
			.digispot-seo-preview-title { font-size: 18px; line-height: 1.3; color: #1a0dab; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
			.digispot-seo-preview-desc { font-size: 13px; line-height: 1.5; color: #4d5156; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; }
			.digispot-seo-field { display: flex; flex-direction: column; gap: 4px; }
			.digispot-seo-label { display: flex; justify-content: space-between; font-weight: 600; font-size: 13px; }
			.digispot-seo-field input, .digispot-seo-field textarea { width: 100%; font-size: 13px; }
			.digispot-seo-field textarea { resize: vertical; min-height: 64px; }
			.digispot-seo-count { font-weight: 500; font-size: 12px; color: #9ca3af; }
			.digispot-seo-count.is-good { color: #15803d; }
			.digispot-seo-count.is-warn { color: #b45309; }
			.digispot-seo-hint { color: #6b7280; font-size: 12px; }
			.digispot-seo-hint .is-good { color: #15803d; }
			.digispot-seo-hint .is-warn { color: #b45309; }
			.digispot-seo-error { margin: 0; padding: 8px 10px; border-radius: 6px; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-size: 12px; }
			.digispot-seo-foot { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding-top: 4px; border-top: 1px solid #f0f0f1; padding-top: 14px; }
			.digispot-seo-actions { display: flex; gap: 8px; }
			.digispot-seo-foot { position: sticky; bottom: -20px; background: #fff; padding-bottom: 20px; margin-bottom: -20px; z-index: 1; }
			.digispot-seo-settings { border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 14px 12px; margin: 0; display: flex; flex-direction: column; gap: 10px; }
			.digispot-seo-settings legend { font-weight: 600; font-size: 13px; padding: 0 4px; }
			.digispot-seo-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
			.digispot-seo-row-label { width: 92px; flex: none; font-size: 12px; font-weight: 600; color: #374151; }
			.digispot-seo-row select { min-width: 200px; }
			.digispot-seo-note { color: #6b7280; font-size: 12px; flex: 1 1 180px; }
			.digispot-seo-note.is-warn { color: #b45309; }
			.digispot-seo-canonical { flex: 1 1 240px; font-size: 13px; }
			.digispot-seg { display: inline-flex; border: 1px solid #c3c4c7; border-radius: 6px; overflow: hidden; }
			.digispot-seg label { margin: 0; }
			.digispot-seg input { position: absolute; opacity: 0; pointer-events: none; }
			.digispot-seg span { display: inline-block; padding: 4px 12px; font-size: 12px; cursor: pointer; color: #1d2327; background: #fff; }
			.digispot-seg label + label span { border-left: 1px solid #c3c4c7; }
			.digispot-seg input:checked + span { background: #2271b1; color: #fff; }
			.digispot-seg input[value="0"]:checked + span { background: #b45309; }
			.digispot-seg input:focus-visible + span { box-shadow: inset 0 0 0 2px #72aee6; }
			.digispot-bulk-seo .inline-edit-status { margin-right: 12px; }
			.digispot-bulk-ops { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
			.digispot-bulk-ops label { display: block; margin: 0; }
			.digispot-bulk-ops input[type="radio"] { position: absolute; opacity: 0 !important; pointer-events: none; }
			.digispot-bulk-ops span { display: flex; flex-direction: column; gap: 2px; padding: 8px 10px; border: 1px solid #dcdcde; border-radius: 8px; cursor: pointer; font-size: 12px; color: #50575e; }
			.digispot-bulk-ops strong { font-size: 13px; color: #1d2327; }
			.digispot-bulk-ops input:checked + span { border-color: #2271b1; box-shadow: 0 0 0 1px #2271b1; background: #f0f6fc; }
			.digispot-bulk-ops input:disabled + span { opacity: .55; cursor: not-allowed; }
			.digispot-bulk-ops input:focus-visible + span { outline: 2px solid #72aee6; }
			.digispot-bulk-args .digispot-seo-row input[type="text"] { flex: 1 1 160px; }
			.digispot-bulk-preview { max-height: 260px; overflow: auto; border: 1px solid #e5e7eb; border-radius: 8px; }
			.digispot-bulk-preview table { width: 100%; border-collapse: collapse; font-size: 12px; }
			.digispot-bulk-preview th { position: sticky; top: 0; background: #f6f7f7; text-align: left; padding: 6px 8px; font-weight: 600; }
			.digispot-bulk-preview td { padding: 6px 8px; border-top: 1px solid #f0f0f1; vertical-align: top; word-break: break-word; }
			.digispot-bulk-preview td.is-before { color: #8a2424; text-decoration: line-through; text-decoration-color: rgba(138,36,36,.4); }
			.digispot-bulk-preview td.is-after { color: #15622e; }
			.digispot-bulk-preview p { margin: 10px; }
			.digispot-bulk-seo .inline-edit-status select { max-width: 150px; }

			/* Score, issues and performance cells open the page in Digispot */
			.digispot-score-cell {
				display: inline-flex; flex-direction: column; align-items: center; gap: 4px;
				text-decoration: none; border-radius: 6px; padding: 2px 4px;
			}
			.digispot-score-cell:hover .digispot-score-issues,
			.digispot-perf-cell:hover strong { text-decoration: underline; }
			.digispot-score-cell:focus, .digispot-perf-cell:focus { box-shadow: 0 0 0 2px #2271b1; outline: none; }
			.digispot-score-circle {
				display: inline-block; width: 28px; height: 28px; border-radius: 50%;
				color: #fff; text-align: center; line-height: 28px; font-weight: 700; font-size: 12px;
			}
			.digispot-score-circle.is-excellent { background: #10b981; }
			.digispot-score-circle.is-good { background: #f59e0b; }
			.digispot-score-circle.is-fair { background: #f97316; }
			.digispot-score-circle.is-poor { background: #ef4444; }
			.digispot-score-issues { font-size: 11px; font-weight: 500; line-height: 1.2; white-space: nowrap; }
			.digispot-score-issues.is-critical { color: #dc2626; }
			.digispot-score-issues.is-warning { color: #b45309; }
			.digispot-score-issues.is-clear { color: #6b7280; }
			.digispot-perf-cell {
				display: flex; flex-direction: column; gap: 1px; font-size: 12px;
				color: #1d2327; text-decoration: none;
			}
			.digispot-perf-cell strong { color: #2271b1; }
			.digispot-perf-sub { color: #6b7280; font-size: 11px; }
			.digispot-col-empty { color: #9ca3af; font-size: 12px; }
			.digispot-index-chip {
				display: inline-block; margin-top: 4px; padding: 1px 6px; border-radius: 9px;
				font-size: 10px; font-weight: 600; line-height: 1.5; white-space: nowrap;
			}
			.digispot-index-chip.is-alert { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
			.digispot-index-chip.is-muted { background: #f3f4f6; color: #4b5563; border: 1px solid #e5e7eb; }
			.column-digispot_seo_score { text-align: center; }
			.digispot-trend { font-size: 10px; font-weight: 600; margin-left: 2px; }
			.digispot-trend.is-up { color: #15803d; }
			.digispot-trend.is-down { color: #b91c1c; }
			a.digispot-col-empty:hover { color: #2271b1; }
		');
	}

	/**
	 * Meta keys a bulk change can touch; all of them are saved for undo.
	 */
	const UNDO_META_KEYS = array(
		'_digispot_meta_title',
		'_digispot_meta_description',
		'_digispot_focus_keyword',
		'_digispot_canonical_url',
		'_digispot_meta_robots',
		'_digispot_schema_markup',
		'_digispot_schema_fields',
		'_digispot_local_location',
	);

	/** How long a bulk change can be undone. */
	const UNDO_TTL = DAY_IN_SECONDS;

	/**
	 * Digispot bulk actions, grouped under one heading in the dropdown.
	 *
	 * @param array $actions Existing bulk actions
	 * @return array
	 */
	public function add_bulk_actions($actions)
	{
		if (!Digispot_Role_Manager::can_use_seo_tools()) {
			return $actions;
		}
		$group = array(
			'digispot_noindex'          => __('Set to noindex', 'digispot-ai'),
			'digispot_index'            => __('Set to index', 'digispot-ai'),
			'digispot_nofollow'         => __('Set to nofollow', 'digispot-ai'),
			'digispot_follow'           => __('Set to follow', 'digispot-ai'),
			'digispot_canonical_self'   => __('Canonical: point to itself', 'digispot-ai'),
			'digispot_sitemap_exclude'  => __('Exclude from XML sitemap', 'digispot-ai'),
			'digispot_sitemap_include'  => __('Include in XML sitemap', 'digispot-ai'),
		);
		if (class_exists('Digispot_IndexNow') && get_option(Digispot_IndexNow::OPT_ENABLED, false)) {
			$group['digispot_indexnow'] = __('Submit to IndexNow', 'digispot-ai');
		}
		$group['digispot_bulk_editor'] = __('Bulk SEO editor…', 'digispot-ai');
		$group['digispot_reanalyze'] = __('Re-audit SEO', 'digispot-ai');
		$group['digispot_reset']     = __('Reset SEO fields…', 'digispot-ai');

		// WordPress renders a nested array as an <optgroup>.
		$actions[__('Digispot SEO', 'digispot-ai')] = $group;
		return $actions;
	}

	/**
	 * Run a Digispot bulk action. Every change is saved first so it can be
	 * undone from the notice that follows.
	 *
	 * @param string $redirect_to Redirect URL
	 * @param string $action      Action name
	 * @param array  $post_ids    Selected post IDs
	 * @return string
	 */
	public function handle_bulk_actions($redirect_to, $action, $post_ids)
	{
		$changes_by_action = array(
			'digispot_noindex'         => array('index' => false),
			'digispot_index'           => array('index' => true),
			'digispot_nofollow'        => array('follow' => false),
			'digispot_follow'          => array('follow' => true),
			'digispot_canonical_self'  => array('canonical' => ''),
			'digispot_sitemap_exclude' => array('sitemap' => false),
			'digispot_sitemap_include' => array('sitemap' => true),
		);
		$known = array_merge(array_keys($changes_by_action), array('digispot_indexnow', 'digispot_reanalyze', 'digispot_reset'));
		if (!in_array($action, $known, true)) {
			return $redirect_to;
		}

		// Core only checks the bulk-posts nonce and edit_posts before calling
		// custom bulk handlers, never each post, so check every ID here.
		$ids = $this->editable_ids($post_ids);
		if (empty($ids)) {
			if ($this->skipped) {
				$this->set_bulk_notice($this->nothing_editable_message(), '', 'error');
			}
			return $redirect_to;
		}
		$count = count($ids);

		if ('digispot_reanalyze' === $action) {
			foreach ($ids as $post_id) {
				do_action('digispot_queue_analysis', $post_id);
			}
			/* translators: %d: number of pages */
			$this->set_bulk_notice(sprintf(_n('%d page queued for a fresh SEO audit.', '%d pages queued for a fresh SEO audit.', $count, 'digispot-ai'), $count));
			return $redirect_to;
		}

		if ('digispot_indexnow' === $action) {
			$urls = array();
			foreach ($ids as $post_id) {
				if ('publish' === get_post_status($post_id)) {
					$urls[] = get_permalink($post_id);
				}
			}
			$result = (new Digispot_IndexNow())->submit($urls);
			$this->set_bulk_notice('applied' === $result['status']
				/* translators: %d: number of URLs */
				? sprintf(_n('%d URL submitted to IndexNow (Bing, Yandex and others).', '%d URLs submitted to IndexNow (Bing, Yandex and others).', (int) $result['submitted'], 'digispot-ai'), (int) $result['submitted'])
				/* translators: %s: error from IndexNow */
				: sprintf(__('IndexNow did not accept the submission: %s', 'digispot-ai'), $result['message']), '', 'applied' === $result['status'] ? 'success' : 'error');
			return $redirect_to;
		}

		$token = $this->snapshot($ids);

		if ('digispot_reset' === $action) {
			$excluded = $this->sitemap_excluded();
			foreach ($ids as $post_id) {
				foreach (self::UNDO_META_KEYS as $key) {
					delete_post_meta($post_id, $key);
				}
				if (class_exists('Digispot_Page_Schema_Manager')) {
					Digispot_Page_Schema_Manager::delete_page_schema($post_id);
				}
				unset($excluded[$post_id]);
			}
			$this->save_sitemap_excluded($excluded);
			/* translators: %d: number of pages */
			$this->set_bulk_notice(sprintf(_n('Reset the SEO fields of %d page to the site defaults.', 'Reset the SEO fields of %d pages to the site defaults.', $count, 'digispot-ai'), $count), $token);
			return $redirect_to;
		}

		$excluded = $this->sitemap_excluded();
		foreach ($ids as $post_id) {
			$this->apply_page_settings($post_id, $changes_by_action[$action], $excluded);
		}
		$this->save_sitemap_excluded($excluded);

		$labels = array(
			/* translators: %d: number of pages */
			'digispot_noindex'         => _n('Set %d page to noindex.', 'Set %d pages to noindex.', $count, 'digispot-ai'),
			/* translators: %d: number of pages */
			'digispot_index'           => _n('Set %d page to index.', 'Set %d pages to index.', $count, 'digispot-ai'),
			/* translators: %d: number of pages */
			'digispot_nofollow'        => _n('Set %d page to nofollow.', 'Set %d pages to nofollow.', $count, 'digispot-ai'),
			/* translators: %d: number of pages */
			'digispot_follow'          => _n('Set %d page to follow.', 'Set %d pages to follow.', $count, 'digispot-ai'),
			/* translators: %d: number of pages */
			'digispot_canonical_self'  => _n('%d page now points its canonical to itself.', '%d pages now point their canonical to themselves.', $count, 'digispot-ai'),
			/* translators: %d: number of pages */
			'digispot_sitemap_exclude' => _n('Excluded %d page from the XML sitemap.', 'Excluded %d pages from the XML sitemap.', $count, 'digispot-ai'),
			/* translators: %d: number of pages */
			'digispot_sitemap_include' => _n('Included %d page in the XML sitemap.', 'Included %d pages in the XML sitemap.', $count, 'digispot-ai'),
		);
		$this->set_bulk_notice(sprintf($labels[$action], $count), $token);
		return $redirect_to;
	}

	/**
	 * Save everything a bulk change can touch on these posts, for undo.
	 *
	 * @param int[] $ids Post IDs
	 * @return string Undo token
	 */
	private function snapshot(array $ids)
	{
		$excluded = $this->sitemap_excluded();
		$posts    = array();
		foreach ($ids as $post_id) {
			$meta = array();
			foreach (self::UNDO_META_KEYS as $key) {
				$meta[$key] = metadata_exists('post', $post_id, $key) ? get_post_meta($post_id, $key, true) : null;
			}
			$row = class_exists('Digispot_Page_Schema_Manager') ? Digispot_Page_Schema_Manager::get_page_schema($post_id) : null;
			$posts[$post_id] = array(
				'meta'     => $meta,
				'schema'   => $row ? array(
					'schema_mode'   => $row['schema_mode'],
					'schema_type'   => $row['schema_type'],
					'schema_json'   => $row['schema_json'],
					'auto_generate' => (bool) $row['auto_generate'],
				) : null,
				'excluded' => isset($excluded[$post_id]),
			);
		}
		// Lowercase: the Undo link is read back through sanitize_key(), which lowercases.
		$token = strtolower(wp_generate_password(12, false));
		set_transient('digispot_undo_' . get_current_user_id() . '_' . $token, $posts, self::UNDO_TTL);
		return $token;
	}

	/**
	 * Put posts back the way snapshot() found them.
	 *
	 * @param array $posts Snapshot data
	 * @return int Posts restored
	 */
	private function restore(array $posts)
	{
		$excluded      = $this->sitemap_excluded();
		$restored      = 0;
		$this->skipped = 0;
		foreach ($posts as $post_id => $saved) {
			$post_id = (int) $post_id;
			if (!Digispot_Role_Manager::can_edit_post_seo($post_id)) {
				// Access can change within the 24 hours an undo lasts.
				$this->skipped++;
				continue;
			}
			foreach ((array) $saved['meta'] as $key => $value) {
				if (!in_array($key, self::UNDO_META_KEYS, true)) {
					continue;
				}
				$current = metadata_exists('post', $post_id, $key) ? get_post_meta($post_id, $key, true) : null;
				// Skip keys the action never changed so Undo does not rewrite schema JSON.
				if (null === $value && null === $current) {
					continue;
				}
				if (null !== $value && null !== $current && maybe_serialize($current) === maybe_serialize($value)) {
					continue;
				}
				if (null === $value) {
					delete_post_meta($post_id, $key);
				} else {
					update_post_meta($post_id, $key, wp_slash($value));
				}
			}
			if (class_exists('Digispot_Page_Schema_Manager')) {
				if (empty($saved['schema'])) {
					Digispot_Page_Schema_Manager::delete_page_schema($post_id);
				} else {
					Digispot_Page_Schema_Manager::save_page_schema($post_id, $saved['schema']);
				}
			}
			if (!empty($saved['excluded'])) {
				$excluded[$post_id] = true;
			} else {
				unset($excluded[$post_id]);
			}
			$restored++;
		}
		$this->save_sitemap_excluded($excluded);
		return $restored;
	}

	/**
	 * Undo link target: restore a snapshot, then return to the clean list URL.
	 */
	public function maybe_undo()
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		$token = isset($_GET['digispot_undo']) ? sanitize_key(wp_unslash($_GET['digispot_undo'])) : '';
		if ('' === $token) {
			return;
		}
		check_admin_referer('digispot-undo-' . $token);

		$key   = 'digispot_undo_' . get_current_user_id() . '_' . $token;
		$posts = get_transient($key);
		if (is_array($posts)) {
			delete_transient($key);
			$restored = $this->restore($posts);
			if (0 === $restored && $this->skipped) {
				$this->set_bulk_notice($this->nothing_editable_message(), '', 'error');
			} else {
				/* translators: %d: number of pages */
				$this->set_bulk_notice(sprintf(_n('Undone: %d page is back to how it was.', 'Undone: %d pages are back to how they were.', $restored, 'digispot-ai'), $restored));
			}
		} else {
			$this->set_bulk_notice(__('That change can no longer be undone (undo lasts 24 hours).', 'digispot-ai'), '', 'error');
		}
		wp_safe_redirect(remove_query_arg(array('digispot_undo', '_wpnonce')));
		exit;
	}

	/**
	 * Queue the one-time result notice for the next list screen load.
	 *
	 * @param string $message Plain-text message
	 * @param string $token   Undo token, when the change can be undone
	 * @param string $type    success | error
	 */
	private function set_bulk_notice($message, $token = '', $type = 'success')
	{
		if ($this->skipped > 0 && 'error' !== $type) {
			/* translators: %d: number of pages */
			$message .= ' ' . sprintf(_n('%d page was left unchanged because you can’t edit it.', '%d pages were left unchanged because you can’t edit them.', $this->skipped, 'digispot-ai'), $this->skipped);
			$type     = 'warning';
		}
		set_transient('digispot_bulk_notice_' . get_current_user_id(), array('message' => $message, 'token' => $token, 'type' => $type), 5 * MINUTE_IN_SECONDS);
	}

	/**
	 * Show (once) the result of the last bulk change, with its Undo link.
	 */
	public function render_bulk_notice()
	{
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (!$screen || !in_array($screen->id, array('edit-post', 'edit-page'), true)) {
			return;
		}
		$key    = 'digispot_bulk_notice_' . get_current_user_id();
		$notice = get_transient($key);
		if (!is_array($notice) || empty($notice['message'])) {
			return;
		}
		delete_transient($key);

		$classes = array('error' => 'notice-error', 'warning' => 'notice-warning');
		$class   = isset($classes[$notice['type']]) ? $classes[$notice['type']] : 'notice-success';
		echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($notice['message']);
		if (!empty($notice['token'])) {
			$undo = wp_nonce_url(add_query_arg('digispot_undo', $notice['token'], admin_url('edit.php?post_type=' . $screen->post_type)), 'digispot-undo-' . $notice['token']);
			echo ' <a href="' . esc_url($undo) . '"><strong>' . esc_html__('Undo', 'digispot-ai') . '</strong></a>';
		}
		echo '</p></div>';
	}
}
