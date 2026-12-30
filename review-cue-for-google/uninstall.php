<?php
/**
 * Graded uninstall (Stage 6): deactivate / remove / delete-data /
 * export are separate. Default mode 'keep' drops nothing and keeps
 * optouts; 'delete_data' drops data tables but keeps optouts +
 * consent_records; only explicit 'delete_all' removes them. Mode is
 * chosen in Settings (reviewcue_uninstall_mode option) before removal.
 * Multisite: 1.3.0 is single-site (network activation unsupported);
 * uninstall still walks each site so per-site installs clean up.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once plugin_dir_path( __FILE__ ) . 'includes/class-reviewcue-schema.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-reviewcue-admin.php';

$reviewcue_uninstall_site = static function (): void {
	global $wpdb;
	wp_clear_scheduled_hook( 'reviewcue_process_due' );
	$mode = ReviewCue_Uninstall_Plan::normalise_mode( (string) get_option( 'reviewcue_uninstall_mode', 'keep' ) );
	foreach ( ReviewCue_Uninstall_Plan::tables_to_drop( $mode ) as $logical ) {
		$table = ReviewCue_Schema::table_name( $wpdb->prefix, $logical );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table from allowlist.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
	foreach ( ReviewCue_Uninstall_Plan::options_to_delete( $mode ) as $option ) {
		delete_option( $option );
	}
	if ( 'keep' !== $mode ) {
		delete_option( 'reviewcue_network_activation_unsupported' );
	}
};

if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
	foreach ( get_sites( [ 'fields' => 'ids' ] ) as $reviewcue_blog_id ) {
		switch_to_blog( (int) $reviewcue_blog_id );
		$reviewcue_uninstall_site();
		restore_current_blog();
	}
} else {
	$reviewcue_uninstall_site();
}
unset( $reviewcue_uninstall_site );
