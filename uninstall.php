<?php
/**
 * Uninstall script — runs when the plugin is deleted from the WordPress admin.
 *
 * Removes all plugin options and transients from the database.
 *
 * NOTE: Generated WebP files in the uploads directory are NOT deleted here.
 * They are user content (produced during normal site operation) and should
 * not be removed by a plugin uninstall. If site operators want them gone,
 * they can delete them manually or via a separate cleanup tool.
 *
 * @package JB_Webdev_Image_Format_Converter
 */

declare(strict_types=1);

// Only run during a legitimate uninstall request.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Clean up .htaccess rules written by the plugin.
if ( file_exists( dirname( __FILE__ ) . '/includes/class-rewriter.php' ) ) {
	require_once dirname( __FILE__ ) . '/includes/class-rewriter.php';
	\JB_Webdev_Image_Format_Converter\Rewriter::remove_htaccess_rules();
}

global $wpdb;

// ---------------------------------------------------------------------------
// Remove all plugin options.
// Only webpavop_settings (the single-namespaced option) and webpavop_db_version
// were ever stored. The others are removed from the array as they were never
// written and the deletes were no-ops (kept here for historical safety).
// ---------------------------------------------------------------------------
$webpavop_option_names = [
	'webpavop_settings',
	'webpavop_db_version',
	'webpavop_bulk_running',
	'webpavop_bulk_cursor',
	'webpavop_bulk_inflight',
];

foreach ( $webpavop_option_names as $webpavop_option ) {
	delete_option( $webpavop_option );
}

// ---------------------------------------------------------------------------
// Plugin post meta keys to remove from all attachments.
// Direct bulk deletes are faster than looping with delete_post_meta().
// ---------------------------------------------------------------------------
$webpavop_postmeta_keys = [
	'_webpavop_converted',
	'_webpavop_webp_path',
	'_webpavop_avif_path',
	'_webpavop_size_saved',
	'_webpavop_avif_attempted',
];

foreach ( $webpavop_postmeta_keys as $webpavop_meta_key ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- uninstall-time bulk cleanup, not a hot path; meta_key lookup speed is irrelevant here.
	$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => $webpavop_meta_key ], [ '%s' ] );
}

// ---------------------------------------------------------------------------
// Helper to remove all transients prefixed with webpavop_.
// ---------------------------------------------------------------------------
$webpavop_uninstall_transients = static function () use ( $wpdb ): void {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$transient_keys = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_webpavop_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_webpavop_' ) . '%'
		)
	);

	foreach ( $transient_keys as $transient_key ) {
		// Strip the _transient_ prefix to get the raw key for delete_transient().
		$key = preg_replace( '/^_transient_(timeout_)?/', '', $transient_key );
		if ( $key ) {
			delete_transient( $key );
		}
	}
};

// Known transients — delete_transient() hits an external object cache too.
$webpavop_known_transients = [
	'webpavop_bulk_stop',
	'webpavop_supports_webp',
	'webpavop_supports_avif',
	'webpavop_stats_cache',
	'webpavop_avif_stats_cache',
];
foreach ( $webpavop_known_transients as $webpavop_transient ) {
	delete_transient( $webpavop_transient );
}

if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
	wp_clear_scheduled_hook( 'webpavop_convert_attachment' );
}

// Run transient cleanup for the current/main blog.
$webpavop_uninstall_transients();

// ---------------------------------------------------------------------------
// Multisite: repeat for each blog.
// ---------------------------------------------------------------------------
if ( is_multisite() ) {
	$blog_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" ); // phpcs:ignore
	foreach ( $blog_ids as $blog_id ) {
		switch_to_blog( (int) $blog_id );
		foreach ( $webpavop_option_names as $webpavop_option ) {
			delete_option( $webpavop_option );
		}
		foreach ( $webpavop_postmeta_keys as $webpavop_meta_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- uninstall-time bulk cleanup, not a hot path; meta_key lookup speed is irrelevant here.
			$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => $webpavop_meta_key ], [ '%s' ] );
		}
		foreach ( $webpavop_known_transients as $webpavop_transient ) {
			delete_transient( $webpavop_transient );
		}
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'webpavop_convert_attachment' );
		}
		// Clean up transients for this subsite.
		$webpavop_uninstall_transients();
		restore_current_blog();
	}
}
