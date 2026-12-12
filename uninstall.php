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
// Plugin option, postmeta, and transient keys to remove on uninstall.
// ---------------------------------------------------------------------------
$webpavop_option_names = [
	'webpavop_settings',
	'webpavop_db_version',
	'webpavop_bulk_running',
	'webpavop_bulk_cursor',
	'webpavop_bulk_inflight',
];

$webpavop_postmeta_keys = [
	'_webpavop_converted',
	'_webpavop_webp_path',
	'_webpavop_avif_path',
	'_webpavop_size_saved',
	'_webpavop_avif_attempted',
];

// Known transients — delete_transient() hits an external object cache too.
$webpavop_known_transients = [
	'webpavop_bulk_stop',
	'webpavop_supports_webp',
	'webpavop_supports_avif',
	'webpavop_stats_cache',
	'webpavop_avif_stats_cache',
];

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

	$names = [];
	foreach ( $transient_keys as $transient_key ) {
		// Strip the _transient_ prefix to get the raw key for delete_transient().
		$key = preg_replace( '/^_transient_(timeout_)?/', '', (string) $transient_key );
		if ( is_string( $key ) && '' !== $key ) {
			$names[ $key ] = true;
		}
	}

	foreach ( array_keys( $names ) as $key ) {
		delete_transient( $key );
	}
};

// ---------------------------------------------------------------------------
// Single-site cleanup (skipped on multisite so blog #1 is not cleaned twice).
// ---------------------------------------------------------------------------
if ( ! is_multisite() ) {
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

	wp_clear_scheduled_hook( 'webpavop_convert_attachment' );
	$webpavop_uninstall_transients();
}

// ---------------------------------------------------------------------------
// Multisite: clean up every site in the network.
// ---------------------------------------------------------------------------
if ( is_multisite() ) {
	$webpavop_blog_ids = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);
	foreach ( $webpavop_blog_ids as $webpavop_blog_id ) {
		switch_to_blog( (int) $webpavop_blog_id );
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
		wp_clear_scheduled_hook( 'webpavop_convert_attachment' );
		$webpavop_uninstall_transients();
		restore_current_blog();
	}
}
