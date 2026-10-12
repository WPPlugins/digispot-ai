<?php
/**
 * Posts/Pages list tools: one bootstrap and one asset path for the Digispot
 * columns, Edit SEO dialog, bulk actions and bulk SEO editor
 * (Digispot_Bulk_Editor) and the Quick Edit SEO panel (Digispot_Quick_SEO_Edit).
 *
 * Quick Edit loads in wp-admin on every request, as before; the bulk editor
 * boots with the SEO audit module (Digispot_AI::init_seo_audit()). Both keep
 * their class, method, AJAX action and nonce names.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-bulk-editor.php';
require_once __DIR__ . '/quick-edit/class-digispot-quick-seo-edit.php';

final class Digispot_List_Table {

	/** @var Digispot_Quick_SEO_Edit|null */
	private static $quick_edit = null;

	/** @var Digispot_Bulk_Editor|null */
	private static $bulk_editor = null;

	/** Quick Edit panel (wp-admin only) and the shared asset hook. */
	public static function boot() {
		if ( ! is_admin() || null !== self::$quick_edit ) {
			return;
		}
		self::$quick_edit = new Digispot_Quick_SEO_Edit();
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/** Columns, dialogs, bulk actions and the bulk SEO editor (SEO audit module). */
	public static function boot_bulk_editor() {
		if ( null === self::$bulk_editor ) {
			self::$bulk_editor = new Digispot_Bulk_Editor();
		}
		return self::$bulk_editor;
	}

	/** @param string $hook Admin page hook suffix. */
	public static function enqueue_assets( $hook ) {
		if ( self::$quick_edit ) {
			self::$quick_edit->enqueue_assets( $hook );
		}
		if ( self::$bulk_editor ) {
			self::$bulk_editor->enqueue_scripts( $hook );
		}
	}
}
