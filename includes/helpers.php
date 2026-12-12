<?php
/**
 * Pure utility/helper functions for JBWEBDEV Image Format Converter.
 *
 * All functions in this file are stateless and free of side-effects.
 * They may be called from any class without instantiation.
 *
 * @package JB_Webdev_Image_Format_Converter
 */

declare(strict_types=1);

namespace JB_Webdev_Image_Format_Converter;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes a message to the PHP error log, gated behind WP_DEBUG_LOG.
 *
 * Conversion failures are otherwise silent — encoder exceptions are caught
 * and discarded so a single bad image can't fatal a batch. This is the only
 * record of *why* a given attempt failed, so it only fires when the site
 * owner has opted into debug logging (matches core's own WP_DEBUG_LOG gate),
 * keeping production logs quiet by default.
 *
 * @param string $message Message to log; a plugin prefix is added automatically.
 * @return void
 */
function webpavop_log( string $message ): void {
	if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
		return;
	}

	error_log( '[JBWEBDEV Image Format Converter] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

/**
 * Checks whether the current server environment supports WebP encoding.
 *
 * Tests for GD with WebP support and Imagick with WebP read/write support.
 * Result is memoized per-request and cached in a transient since encoder
 * availability cannot change between PHP restarts.
 *
 * @return bool True if at least one WebP-capable library is available.
 */
function webpavop_server_supports_webp(): bool {
	static $supported = null;
	if ( null !== $supported ) {
		return $supported;
	}

	$cached = get_transient( 'webpavop_supports_webp' );
	if ( '1' === $cached || '0' === $cached ) {
		$supported = ( '1' === $cached );
		return $supported;
	}

	$supported = false;

	// Check GD.
	if ( function_exists( 'imagewebp' ) && function_exists( 'imagecreatefromjpeg' ) ) {
		$supported = true;
	} elseif ( class_exists( 'Imagick' ) ) {
		try {
			$formats = \Imagick::queryFormats( 'WEBP' );
			if ( ! empty( $formats ) ) {
				$supported = true;
			}
		} catch ( \ImagickException $e ) {
			// Imagick is present but couldn't query — treat as unsupported.
		}
	}

	set_transient( 'webpavop_supports_webp', $supported ? '1' : '0', DAY_IN_SECONDS );
	return $supported;
}

/**
 * Returns the MIME type for a given file path.
 *
 * Uses WordPress's wp_check_filetype() for consistency with core.
 *
 * @param string $file_path Absolute path to the file.
 * @return string The MIME type string, or empty string if unknown.
 */
function webpavop_get_mime_type( string $file_path ): string {
	$file_info = wp_check_filetype( $file_path );
	return is_string( $file_info['type'] ) ? $file_info['type'] : '';
}

/**
 * Checks whether the current server environment supports AVIF encoding.
 *
 * Tests for GD with AVIF support (PHP 8.1+ / GD 2.3.2+) and Imagick with
 * AVIF read/write support (ImageMagick 7.0.25+ with libheif). Result is
 * memoized per-request and cached in a transient since encoder availability
 * cannot change between PHP restarts.
 *
 * @return bool True if at least one AVIF-capable library is available.
 */
function webpavop_server_supports_avif(): bool {
	static $supported = null;
	if ( null !== $supported ) {
		return $supported;
	}

	$cached = get_transient( 'webpavop_supports_avif' );
	if ( '1' === $cached || '0' === $cached ) {
		$supported = ( '1' === $cached );
		return $supported;
	}

	$supported = false;

	// Check GD — imageavif() was added in PHP 8.1 with GD 2.3.2+.
	if ( function_exists( 'imageavif' ) && function_exists( 'imagecreatefromjpeg' ) ) {
		$supported = true;
	} elseif ( class_exists( 'Imagick' ) ) {
		try {
			$formats = \Imagick::queryFormats( 'AVIF' );
			if ( ! empty( $formats ) ) {
				$supported = true;
			}
		} catch ( \ImagickException $e ) {
			// Imagick is present but couldn't query — treat as unsupported.
		}
	}

	set_transient( 'webpavop_supports_avif', $supported ? '1' : '0', DAY_IN_SECONDS );
	return $supported;
}

/**
 * Returns the AVIF counterpart path for a given image file path.
 *
 * Replaces the file extension with `.avif`. Uses the same regex approach as
 * webpavop_get_webp_path() so multi-dot filenames are handled correctly.
 *
 * @param string $file_path Absolute path to the original image.
 * @return string The expected AVIF file path.
 */
function webpavop_get_avif_path( string $file_path ): string {
	$pattern = '/\.(?:jpe?g|png|gif|bmp)$/i';
	return preg_replace( $pattern, '.avif', $file_path, 1 ) ?? $file_path;
}

/**
 * Returns the list of MIME types supported for WebP conversion.
 *
 * @return string[]
 */
function webpavop_get_supported_mime_types(): array {
	return [
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/bmp',
		'image/x-bmp',
		'image/x-ms-bmp',
	];
}

/**
 * Determines whether a given MIME type is supported for WebP conversion.
 *
 * @param string $mime_type The MIME type to check.
 * @return bool True if conversion is supported.
 */
function webpavop_is_convertible_mime( string $mime_type ): bool {
	return in_array( $mime_type, webpavop_get_supported_mime_types(), true );
}

/**
 * Maps a convertible MIME type to its corresponding "convert_*" settings key.
 *
 * Pure mapping only — callers are responsible for reading the setting value.
 *
 * @param string $mime_type The MIME type to look up.
 * @return string|null The settings key, or null if the MIME type has no toggle.
 */
function webpavop_get_mime_setting_key( string $mime_type ): ?string {
	$map = [
		'image/jpeg'     => 'convert_jpeg',
		'image/png'      => 'convert_png',
		'image/gif'      => 'convert_gif',
		'image/bmp'      => 'convert_bmp',
		'image/x-bmp'    => 'convert_bmp',
		'image/x-ms-bmp' => 'convert_bmp',
	];

	return $map[ $mime_type ] ?? null;
}

/**
 * Returns the WebP counterpart path for a given image file path.
 *
 * Replaces the file extension with `.webp`. Uses a regex approach so that
 * filenames with multiple dots (e.g. `photo.2024-01-15.jpg`) produce the
 * correct WebP path (`photo.2024-01-15.webp`) rather than relying on
 * PATHINFO_FILENAME which only grabs the segment after the last dot.
 *
 * @param string $file_path Absolute path to the original image.
 * @return string The expected WebP file path.
 */
function webpavop_get_webp_path( string $file_path ): string {
	// Supported image extensions anchored at end-of-string so paths already
	// ending in .webp (e.g. /uploads/2024/image.jpg.webp) are left untouched.
	$pattern = '/\.(?:jpe?g|png|gif|bmp)$/i';
	return preg_replace( $pattern, '.webp', $file_path, 1 ) ?? $file_path;
}

/**
 * Ensures an uploaded image's base name will not collide on its .webp target.
 *
 * The WebP path is derived by replacing the extension (logo.jpg -> logo.webp),
 * so two source images that share a base name but differ only by extension
 * (logo.jpg and logo.png) would map to the same logo.webp file: the second
 * conversion would be skipped and the rewriter would serve the wrong image.
 * This guard appends a numeric suffix so each convertible upload keeps a unique
 * WebP target.
 *
 * Intended as a `wp_unique_filename` filter callback. Only convertible image
 * uploads are affected; every other file passes through unchanged.
 *
 * @param string $filename The unique filename core already resolved (with extension).
 * @param string $ext      The file extension including the leading dot (e.g. ".png"). Empty if none.
 * @param string $dir      Absolute path to the target upload directory.
 * @return string The (possibly suffixed) filename guaranteed not to collide on its WebP target.
 */
function webpavop_unique_webp_basename( string $filename, string $ext, string $dir ): string {
	// Extensionless uploads have no WebP target to collide on.
	if ( '' === $ext ) {
		return $filename;
	}

	// Only convertible images can produce a .webp collision.
	if ( ! webpavop_is_convertible_mime( webpavop_get_mime_type( $filename ) ) ) {
		return $filename;
	}

	$dir  = trailingslashit( $dir );
	$base = substr( $filename, 0, -strlen( $ext ) ); // Strip the trailing extension.

	// Pass $filename as the fixed ignore throughout — it's the file being uploaded
	// and doesn't change as the candidate suffix increments. Cap at 1000 to avoid
	// runaway filesystem scans when many same-base files already exist.
	$candidate = $base;
	$number    = 1;
	while ( $number <= 1000 && webpavop_webp_target_taken( $dir, $candidate, $filename ) ) {
		$candidate = $base . '-' . $number;
		++$number;
	}

	return $candidate . $ext;
}

/**
 * Checks whether a base name's .webp target is already claimed in a directory.
 *
 * A target is considered taken when another convertible source file shares the
 * same base name and would therefore produce the same .webp on conversion.
 * A bare .webp on disk with no accompanying source file is treated as an orphan
 * and does not block a new upload — the source file is what claims the slot.
 *
 * Uses glob() rather than a hardcoded extension list so the check stays in sync
 * with webpavop_get_supported_mime_types() automatically and works case-insensitively
 * (via wp_check_filetype()) on case-sensitive Linux filesystems.
 *
 * @param string $dir    Trailing-slashed absolute directory path.
 * @param string $base   Base name without extension (the collision candidate).
 * @param string $ignore Filename of the file being uploaded — never treated as a sibling.
 * @return bool True if another convertible file already claims this WebP target.
 */
function webpavop_webp_target_taken( string $dir, string $base, string $ignore ): bool {
	foreach ( glob( $dir . $base . '.*' ) ?: [] as $path ) {
		$name = basename( $path );
		if ( $name !== $ignore && webpavop_is_convertible_mime( webpavop_get_mime_type( $name ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Returns the backup path for an original image file.
 *
 * @param string $file_path    Absolute path to the original image.
 * @param string $backup_folder Name of the backup sub-folder (relative to upload dir).
 * @return string The absolute path where the backup should be stored.
 */
function webpavop_get_backup_path( string $file_path, string $backup_folder ): string {
	$upload_dir  = wp_upload_dir( null, false );
	$upload_base = $upload_dir['basedir'];

	// Build the backup dir mirroring the original directory structure.
	$relative    = str_replace( $upload_base, '', dirname( $file_path ) );
	$backup_base = $upload_base . DIRECTORY_SEPARATOR . ltrim( $backup_folder, '/\\' );
	$backup_dir  = $backup_base . $relative;

	$filename = basename( $file_path );

	return $backup_dir . DIRECTORY_SEPARATOR . $filename;
}

/**
 * Lists the absolute paths of an attachment's original and every registered size.
 *
 * Sizes live next to the original, so each `sizes[].file` is resolved against
 * the original's directory. Entries without a file are ignored.
 *
 * @param string $file_path Absolute path to the attachment's original file.
 * @param mixed  $metadata  Attachment metadata (as from wp_get_attachment_metadata()).
 * @return array<string, string> Size name => absolute path, with 'full' first.
 */
function webpavop_get_attachment_file_paths( string $file_path, mixed $metadata ): array {
	$paths = [ 'full' => $file_path ];

	if ( is_array( $metadata ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
		$dir = trailingslashit( dirname( $file_path ) );
		foreach ( $metadata['sizes'] as $size_name => $size_data ) {
			if ( ! empty( $size_data['file'] ) ) {
				// 'full' is the original; a size with that name must not replace it.
				if ( 'full' !== (string) $size_name ) {
					$paths[ (string) $size_name ] = $dir . $size_data['file'];
				}
			}
		}
	}

	return $paths;
}

/**
 * Ensures a directory exists, creating it recursively if necessary.
 *
 * @param string $dir Absolute directory path.
 * @return bool True on success, false on failure.
 */
function webpavop_ensure_dir( string $dir ): bool {
	if ( is_dir( $dir ) ) {
		return true;
	}

	// wp_mkdir_p is WordPress's recursive mkdir.
	return wp_mkdir_p( $dir );
}

/**
 * Validates that a file path is inside the WordPress uploads directory.
 *
 * Prevents path traversal attacks on file operations.
 *
 * @param string $file_path Absolute file path to validate.
 * @return bool True if the path is within the uploads directory.
 */
function webpavop_is_path_in_uploads( string $file_path ): bool {
	$upload_dir  = wp_upload_dir( null, false );
	$upload_base = realpath( $upload_dir['basedir'] );

	if ( false === $upload_base ) {
		return false;
	}

	$real_path = realpath( dirname( $file_path ) );

	// realpath returns false for non-existent paths — allow paths that don't exist yet
	// by resolving the parent directory instead.
	if ( false === $real_path ) {
		// Walk up until we find a real directory.
		$candidate = $file_path;
		while ( ! is_dir( $candidate ) && $candidate !== dirname( $candidate ) ) {
			$candidate = dirname( $candidate );
		}
		$real_path = realpath( $candidate );
	}

	if ( false === $real_path ) {
		return false;
	}

	return $real_path === $upload_base || str_starts_with( $real_path, $upload_base . DIRECTORY_SEPARATOR );
}

/**
 * Returns conversion statistics for the media library.
 *
 * Results are cached in a short-lived transient to avoid repeated DB queries on
 * every admin page load. Call webpavop_invalidate_stats_cache() to force a fresh read.
 *
 * @return array{total: int, converted: int, pending: int, size_saved: int}
 */
function webpavop_get_conversion_stats(): array {
	$cached = get_transient( 'webpavop_stats_cache' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	global $wpdb;

	// Only formats switched on count toward Total, matching webpavop_count_pending_attachments().
	// With no AVIF backfill outstanding, Total = Converted + Pending. The IN list is
	// built here from array_fill() placeholders so Plugin Check can trace it.
	// With no format switched on, Total is just the converted attachments (set below).
	$mimes = webpavop_get_enabled_mime_types();
	$total = null;

	if ( ! empty( $mimes ) ) {
		$mimes_format = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );

		// Total image attachments.
		// Includes:
		// - still-convertible originals of formats switched on (jpeg/png/gif/bmp variants)
		// - attachments already converted by this plugin (_webpavop_converted),
		//   even if their post_mime_type has been promoted to image/webp.
		$total_args = array_merge( [ '_webpavop_converted', 'attachment' ], $mimes );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $mimes_format is a dynamically-sized list of literal %s placeholders (array_fill()), not user input; $total_args supplies exactly one value per placeholder via the array form of prepare(). The sniff can't statically count either.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} pmc ON p.ID = pmc.post_id AND pmc.meta_key = %s
				WHERE p.post_type = %s
				AND (
					p.post_mime_type IN ({$mimes_format})
					OR pmc.post_id IS NOT NULL
				)",
				$total_args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// Attachments that have already been converted (have the webpavop_converted meta).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$converted = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			WHERE p.post_type = %s
			AND pm.meta_key = %s",
			'attachment',
			'_webpavop_converted'
		)
	);

	if ( null === $total ) {
		// No format switched on: only already-converted attachments count.
		$total = $converted;
	}

	// Sum of already cached size savings.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$total_saved = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT SUM(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = %s",
			'_webpavop_size_saved'
		)
	);

	// Find any converted attachments that don't have the _webpavop_size_saved meta yet.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$missing_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
			WHERE pm.meta_key = %s
			AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} pm2
				WHERE pm2.post_id = pm.post_id AND pm2.meta_key = %s
			)
			LIMIT %d",
			'_webpavop_converted',
			'_webpavop_size_saved',
			200
		)
	);

	if ( ! empty( $missing_ids ) ) {
		$missing_ids = array_map( 'intval', $missing_ids );
		if ( function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $missing_ids );
		}
		foreach ( $missing_ids as $id ) {
			$total_saved += webpavop_get_attachment_size_saved( $id );
		}
	}

	// Pending uses the bulk query itself, so the number shown always equals what
	// Bulk Convert will process: images still needing WebP plus, while AVIF is
	// active, converted images still waiting for their AVIF backfill.
	$pending = webpavop_count_pending_attachments();

	$stats = [
		'total'      => $total,
		'converted'  => $converted,
		'pending'    => $pending,
		'size_saved' => $total_saved,
	];

	set_transient( 'webpavop_stats_cache', $stats, 30 );

	return $stats;
}

/**
 * Calculates and returns the size savings (in bytes) for a given attachment.
 *
 * It compares the size of the original full-size image and its thumbnails
 * against the generated WebP (and AVIF) counterparts. The result is saved
 * to post meta so it only needs to be computed once.
 *
 * @param int                       $attachment_id The attachment ID.
 * @param array<string, mixed>|null $metadata      Optional attachment metadata to avoid a duplicate lookup.
 * @return int Total bytes saved.
 */
function webpavop_get_attachment_size_saved( int $attachment_id, ?array $metadata = null ): int {
	// Check if already saved in meta.
	$meta_val = get_post_meta( $attachment_id, '_webpavop_size_saved', true );
	if ( '' !== $meta_val ) {
		return (int) $meta_val;
	}

	$saved     = 0;
	$file_path = get_attached_file( $attachment_id );
	if ( ! $file_path || ! file_exists( $file_path ) ) {
		// Nothing to measure. Cache the 0 for converted attachments, or the stats
		// backfill would pick the same row again on every rebuild and could stall.
		if ( get_post_meta( $attachment_id, '_webpavop_converted', true ) ) {
			update_post_meta( $attachment_id, '_webpavop_size_saved', 0 );
		}
		return 0;
	}

	$meta = is_array( $metadata ) ? $metadata : wp_get_attachment_metadata( $attachment_id );

	// A visitor is served the AVIF or the WebP, never both, so each file
	// contributes only its best variant's savings. Stat each original path once.
	foreach ( webpavop_get_attachment_file_paths( $file_path, $meta ) as $path ) {
		if ( ! file_exists( $path ) ) {
			continue;
		}
		$orig_size = (int) filesize( $path );
		$best      = 0;

		$webp_path = webpavop_get_webp_path( $path );
		if ( file_exists( $webp_path ) ) {
			$best = max( $best, $orig_size - (int) filesize( $webp_path ) );
		}

		$avif_path = webpavop_get_avif_path( $path );
		if ( file_exists( $avif_path ) ) {
			$best = max( $best, $orig_size - (int) filesize( $avif_path ) );
		}

		$saved += $best;
	}

	// Cache the result in meta if the attachment is marked as converted.
	if ( get_post_meta( $attachment_id, '_webpavop_converted', true ) ) {
		update_post_meta( $attachment_id, '_webpavop_size_saved', $saved );
	}

	return $saved;
}

/**
 * Invalidates the cached conversion stats so the next call recomputes from DB.
 *
 * Call after any operation that changes conversion counts (individual conversion,
 * batch completion, bulk stop).
 *
 * @return void
 */
function webpavop_invalidate_stats_cache(): void {
	delete_transient( 'webpavop_stats_cache' );
	delete_transient( 'webpavop_avif_stats_cache' );
}

/**
 * Whether AVIF files should be generated right now.
 *
 * True only when AVIF is enabled in settings and the server can actually
 * encode it. Gating on server support means no attachment gets marked as
 * "AVIF attempted" on a host that can't encode AVIF, so they are still picked
 * up for backfill if support is added later.
 *
 * @return bool
 */
function webpavop_avif_active(): bool {
	return (bool) Settings::get( 'avif_enabled' ) && webpavop_server_supports_avif();
}

/**
 * Returns the convertible MIME types whose per-format setting is switched on.
 *
 * @return string[]
 */
function webpavop_get_enabled_mime_types(): array {
	return array_values(
		array_filter(
			webpavop_get_supported_mime_types(),
			static function ( string $mime ): bool {
				$key = webpavop_get_mime_setting_key( $mime );
				return null === $key || (bool) Settings::get( $key );
			}
		)
	);
}

/**
 * Bound values for the "needs work" query, in placeholder order.
 *
 * An attachment needs work when its format is switched on in settings and either:
 * - it has no WebP conversion yet, or
 * - AVIF is active and no AVIF attempt is recorded (backfill after enabling AVIF).
 *
 * Formats switched off are left out entirely: the converter would skip them, so
 * counting them would leave "pending" stuck, and marking them attempted would
 * stop them getting AVIF once the format is switched back on.
 *
 * The SQL itself is written out in webpavop_count_pending_attachments() and
 * webpavop_get_pending_attachment_ids_after(): Plugin Check only trusts
 * interpolated SQL it can trace inside the querying function, so it can't come
 * from a helper. Keep the two WHERE clauses identical — AvifBackfillTest checks
 * that the count always equals the number of IDs returned.
 *
 * @param string[] $mimes Enabled MIME types (non-empty).
 * @return array<int, int|string>
 */
function webpavop_pending_query_args( array $mimes ): array {
	return array_merge(
		[ 'attachment' ],
		$mimes,
		// The AVIF backfill branch is always in the SQL, switched by a bound 1/0
		// ("%d = 1"), so no SQL text is assembled conditionally.
		[ '_webpavop_converted', webpavop_avif_active() ? 1 : 0, '_webpavop_avif_attempted' ]
	);
}

/**
 * Counts the attachments the bulk converter still has work for.
 *
 * Same WHERE clause as webpavop_get_pending_attachment_ids_after(), so the
 * pending stat always equals what Bulk Convert will process.
 *
 * @return int
 */
function webpavop_count_pending_attachments(): int {
	global $wpdb;

	$mimes = webpavop_get_enabled_mime_types();
	if ( empty( $mimes ) ) {
		return 0;
	}

	$mimes_format = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $mimes_format is a dynamically-sized list of literal %s placeholders (array_fill()), never user input; webpavop_pending_query_args() supplies exactly one value per placeholder via the array form of prepare(). The sniff can't statically count either.
	$count = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			WHERE p.post_type = %s
			AND p.post_mime_type IN ({$mimes_format})
			AND ( NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} pm
				WHERE pm.post_id = p.ID AND pm.meta_key = %s
			) OR ( %d = 1 AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} pma
				WHERE pma.post_id = p.ID AND pma.meta_key = %s
			) ) )",
			webpavop_pending_query_args( $mimes )
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return $count;
}

/**
 * Returns attachment IDs that still need work from the bulk converter.
 *
 * See webpavop_pending_query_args() for what "needs work" means. Same WHERE
 * clause as webpavop_count_pending_attachments().
 *
 * @param int $last_id Only attachments with IDs greater than this are returned.
 * @param int $limit   Maximum number of records to return.
 * @return int[] Array of attachment post IDs.
 */
function webpavop_get_pending_attachment_ids_after( int $last_id, int $limit ): array {
	global $wpdb;

	$mimes = webpavop_get_enabled_mime_types();
	if ( empty( $mimes ) ) {
		return [];
	}

	$mimes_format = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
	$args         = array_merge( webpavop_pending_query_args( $mimes ), [ $last_id, $limit ] );

	// NOT EXISTS scales better than LEFT JOIN ... IS NULL on large wp_postmeta
	// tables: it can short-circuit on the first matching row per post.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $mimes_format is a dynamically-sized list of literal %s placeholders (array_fill()), never user input; $args supplies exactly one value per placeholder via the array form of prepare(). The sniff can't statically count either.
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			WHERE p.post_type = %s
			AND p.post_mime_type IN ({$mimes_format})
			AND ( NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} pm
				WHERE pm.post_id = p.ID AND pm.meta_key = %s
			) OR ( %d = 1 AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} pma
				WHERE pma.post_id = p.ID AND pma.meta_key = %s
			) ) )
			AND p.ID > %d
			ORDER BY p.ID ASC
			LIMIT %d",
			$args
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return array_map( 'intval', $ids );
}

/**
 * Marks attachments that already have an AVIF file as attempted.
 *
 * Run by the 1.0.1 upgrade so attachments that already got an AVIF before the
 * marker existed aren't re-encoded. Attachments whose earlier AVIF was skipped
 * (not smaller) or failed have no `_webpavop_avif_path`, so they are retried once.
 * One set-based INSERT, no loop.
 *
 * @return void
 */
function webpavop_seed_avif_attempts(): void {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single set-based INSERT ... SELECT; no core API for it.
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
			SELECT pm.post_id, %s, %s FROM {$wpdb->postmeta} pm
			WHERE pm.meta_key = %s
			AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} pma
				WHERE pma.post_id = pm.post_id AND pma.meta_key = %s
			)",
			'_webpavop_avif_attempted',
			current_time( 'mysql' ),
			'_webpavop_avif_path',
			'_webpavop_avif_attempted'
		)
	);
}

/**
 * Returns AVIF conversion statistics for the media library.
 *
 * Counts total image attachments alongside how many have an AVIF file
 * generated (have the `_webpavop_avif_path` post meta key). Results are cached
 * in a short-lived transient to avoid repeated DB queries.
 *
 * @return array{total: int, avif_converted: int, pending: int}
 */
function webpavop_get_avif_stats(): array {
	$cached = get_transient( 'webpavop_avif_stats_cache' );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	global $wpdb;

	// Reuse the total from webpavop_get_conversion_stats() instead of re-running the
	// same LEFT JOIN total-count query. On settings-page loads both stat helpers
	// fire; sharing the total cuts settings-page COUNT queries from 4 to 3.
	$total = (int) webpavop_get_conversion_stats()['total'];

	// Attachments that have an AVIF file generated.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$avif_converted = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			WHERE p.post_type = %s
			AND pm.meta_key = %s",
			'attachment',
			'_webpavop_avif_path'
		)
	);

	$stats = [
		'total'          => $total,
		'avif_converted' => $avif_converted,
		'pending'        => max( 0, $total - $avif_converted ),
	];

	set_transient( 'webpavop_avif_stats_cache', $stats, 30 );

	return $stats;
}

/**
 * Checks whether a GIF image is animated.
 *
 * An animated GIF contains multiple graphic control extensions and image descriptors.
 *
 * @param string $file_path Absolute path to the GIF file.
 * @return bool True if the GIF is animated.
 */
function webpavop_is_animated_gif( string $file_path ): bool {
	if ( ! file_exists( $file_path ) ) {
		return false;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read-only streaming access to the plugin's own already-validated source file; WP_Filesystem::get_contents() has no chunked-read equivalent and would force large GIFs fully into memory just to check the first couple of chunks.
	$fp = fopen( $file_path, 'rb' );
	if ( ! $fp ) {
		return false;
	}

	$count   = 0;
	$overlap = '';
	// Read 100KB chunks, overlapping the last 9 bytes (pattern length − 1) into the
	// next read so a 10-byte marker that straddles a chunk boundary is not missed.
	while ( ! feof( $fp ) && $count < 2 ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See fopen() justification above; chunked read is intentional.
		$chunk = fread( $fp, 1024 * 100 );
		if ( false === $chunk ) {
			break;
		}
		$count  += preg_match_all( '#\x00\x21\xF9\x04.{4}\x00\x2C#s', $overlap . $chunk );
		$overlap = substr( $chunk, -9 );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with the fopen() above.
	fclose( $fp );

	return $count > 1;
}
