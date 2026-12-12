<?php
/**
 * Converter class — encapsulates all image-to-WebP conversion logic.
 *
 * Used by both the upload hook (single image) and the Bulk_Processor (batch).
 * Conversion logic lives exclusively here — no duplication elsewhere.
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
 * Class Converter
 *
 * Converts JPEG, PNG, GIF, and BMP images to WebP format.
 * Uses WP_Image_Editor first, with direct GD/Imagick fallback.
 */
class Converter {

	/**
	 * Per-attachment caches populated during convert() / delete_converted_files()
	 * and cleared on exit so standalone calls never retain stale state or memory.
	 *
	 * @var array<string, bool>
	 */
	private array $uploads_dir_cache = [];

	/**
	 * Per-attachment source path => MIME type cache.
	 *
	 * @var array<string, string>
	 */
	private array $mime_cache = [];

	/**
	 * Per-attachment source path => animated GIF cache.
	 *
	 * @var array<string, bool>
	 */
	private array $animated_gif_cache = [];

	/**
	 * Single-entry GD image cache so encoding WebP then AVIF for the same source
	 * file reuses the decoded \GdImage without holding multiple bitmaps in RAM.
	 *
	 * @var string|null
	 */
	private ?string $last_gd_path = null;

	/**
	 * Cached \GdImage corresponding to $last_gd_path.
	 *
	 * @var \GdImage|null
	 */
	private ?\GdImage $last_gd_image = null;

	/**
	 * Whether per-attachment caching is active for the current convert() call.
	 *
	 * @var bool
	 */
	private bool $in_attachment_run = false;

	/**
	 * Converts a single attachment and all its registered sizes to WebP.
	 *
	 * Records a `_webpavop_converted` post meta key on success to track
	 * conversion status; attachment metadata itself is not modified.
	 *
	 * @param int                       $attachment_id       The WordPress attachment post ID.
	 * @param array<string, mixed>|null $attachment_metadata Optional attachment metadata to use instead of reading from DB.
	 * @param bool                      $avif_only           Skip the WebP step (AVIF backfill of an already-converted attachment).
	 * @return array{
	 *   success: bool,
	 *   message: string,
	 *   files: array<string, array{source: string, webp: string, status: string, message: string}>,
	 *   avif_files?: array<string, array{source: string, avif: string, status: string, message: string}>
	 * } Result array.
	 */
	public function convert( int $attachment_id, ?array $attachment_metadata = null, bool $avif_only = false ): array {
		$result = [
			'success' => false,
			'message' => '',
			'files'   => [],
		];

		// Verify this is an attachment.
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			$result['message'] = __( 'Post is not an attachment.', 'jbwebdev-image-format-converter' );
			return $result;
		}

		// Get the attachment file path.
		$file_path = get_attached_file( $attachment_id );
		if ( ! $file_path || ! file_exists( $file_path ) ) {
			$result['message'] = __( 'Attachment file not found.', 'jbwebdev-image-format-converter' );
			return $result;
		}

		// Validate that the file is within the uploads directory.
		if ( ! webpavop_is_path_in_uploads( $file_path ) ) {
			$result['message'] = __( 'File is outside the uploads directory.', 'jbwebdev-image-format-converter' );
			return $result;
		}

		// Check MIME type support.
		$mime_type = get_post_mime_type( $attachment_id );
		if ( ! $mime_type || ! webpavop_is_convertible_mime( $mime_type ) ) {
			$result['message'] = sprintf(
				/* translators: %s: MIME type string */
				__( 'MIME type not supported for conversion: %s', 'jbwebdev-image-format-converter' ),
				$mime_type ?: 'unknown'
			);
			return $result;
		}

		// Check that this format hasn't been opted out of via the per-format settings.
		$format_setting_key = webpavop_get_mime_setting_key( $mime_type );
		if ( null !== $format_setting_key && ! Settings::get( $format_setting_key ) ) {
			$result['message'] = sprintf(
				/* translators: %s: MIME type string */
				__( 'Conversion disabled in settings for MIME type: %s', 'jbwebdev-image-format-converter' ),
				$mime_type
			);
			return $result;
		}

		// Retrieve attachment metadata (contains sizes).
		$metadata    = is_array( $attachment_metadata ) ? $attachment_metadata : wp_get_attachment_metadata( $attachment_id );
		$paths       = webpavop_get_attachment_file_paths( $file_path, $metadata );
		$avif_active = webpavop_avif_active();

		$this->in_attachment_run                         = true;
		$this->uploads_dir_cache[ dirname( $file_path ) ] = true;

		try {
			$quality      = $avif_only ? 0 : (int) Settings::get( 'quality' );
			$avif_quality = $avif_active ? (int) Settings::get( 'avif_quality' ) : 0;

			// Process each size for WebP then AVIF back-to-back so a GD-decoded
			// image can be reused immediately and freed before the next size.
			foreach ( $paths as $size_name => $path ) {
				if ( ! $avif_only ) {
					$result['files'][ $size_name ] = $this->convert_single_file( $path, $quality );
				}
				if ( $avif_active ) {
					$result['avif_files'][ $size_name ] = $this->convert_single_file_avif( $path, $avif_quality );
				}
				// Release the cached GdImage before moving to the next size.
				$this->last_gd_path  = null;
				$this->last_gd_image = null;
			}
		} finally {
			$this->reset_attachment_caches();
		}

		// AVIF backfill: the WebP step already ran for this attachment, so don't
		// redo it (and don't re-encode WebPs that were discarded as "not smaller").
		if ( $avif_only ) {
			$result['success'] = true;
			$result['message'] = __( 'Conversion complete.', 'jbwebdev-image-format-converter' );
		} else {
			// Overall success follows the full-size result: 'converted' means a
			// fresh WebP was written; 'skipped' means there is nothing more to do
			// (WebP exists, not smaller, or animated GIF). Both mark the attachment
			// so it stops appearing as pending in subsequent bulk runs.
			$full_status = $result['files']['full']['status'] ?? 'failed';

			if ( 'converted' === $full_status || 'skipped' === $full_status ) {
				update_post_meta( $attachment_id, '_webpavop_converted', current_time( 'mysql' ) );

				$result['success'] = true;
				$result['message'] = __( 'Conversion complete.', 'jbwebdev-image-format-converter' );
			} else {
				$result['message'] = __( 'All conversion attempts failed.', 'jbwebdev-image-format-converter' );
				webpavop_log( sprintf(
					'Attachment #%d (%s) failed WebP conversion: %s',
					$attachment_id,
					$file_path,
					$result['files']['full']['message'] ?? 'unknown reason'
				) );
			}
		}

		// AVIF meta updates — independent of the WebP outcome while active.
		if ( $avif_active ) {
			if ( 'converted' === ( $result['avif_files']['full']['status'] ?? '' ) ) {
				update_post_meta( $attachment_id, '_webpavop_avif_path', webpavop_get_avif_path( $file_path ) );
			}

			// Record the attempt whatever the outcome, so a failed or "not smaller"
			// AVIF isn't re-encoded on every bulk run.
			update_post_meta( $attachment_id, '_webpavop_avif_attempted', current_time( 'mysql' ) );
		}

		if ( $result['success'] ) {
			// Force recalculation of saved size and update meta.
			delete_post_meta( $attachment_id, '_webpavop_size_saved' );
			webpavop_get_attachment_size_saved( $attachment_id, is_array( $metadata ) ? $metadata : null );
		}

		return $result;
	}

	/**
	 * Clears per-attachment caches and releases any cached GdImage.
	 *
	 * @return void
	 */
	private function reset_attachment_caches(): void {
		$this->in_attachment_run  = false;
		$this->uploads_dir_cache  = [];
		$this->mime_cache         = [];
		$this->animated_gif_cache = [];
		$this->last_gd_path       = null;
		$this->last_gd_image      = null;
	}

	/**
	 * Validates uploads containment, caching per directory during attachment runs.
	 *
	 * @param string $path File path to check.
	 * @return bool True if the file's directory is within uploads.
	 */
	private function is_in_uploads_cached( string $path ): bool {
		if ( ! $this->in_attachment_run ) {
			return webpavop_is_path_in_uploads( $path );
		}

		$dir = dirname( $path );
		if ( ! array_key_exists( $dir, $this->uploads_dir_cache ) ) {
			$this->uploads_dir_cache[ $dir ] = webpavop_is_path_in_uploads( $path );
		}

		return $this->uploads_dir_cache[ $dir ];
	}

	/**
	 * Resolves a source file's MIME type, caching per path during attachment runs.
	 *
	 * @param string $source_path Absolute path to the source image.
	 * @return string MIME type string.
	 */
	private function get_mime_cached( string $source_path ): string {
		if ( ! $this->in_attachment_run ) {
			return webpavop_get_mime_type( $source_path );
		}

		if ( ! array_key_exists( $source_path, $this->mime_cache ) ) {
			$this->mime_cache[ $source_path ] = webpavop_get_mime_type( $source_path );
		}

		return $this->mime_cache[ $source_path ];
	}

	/**
	 * Checks whether a GIF file is animated, caching per path during attachment runs.
	 *
	 * @param string $source_path Absolute path to the GIF file.
	 * @return bool True if animated.
	 */
	private function is_animated_gif_cached( string $source_path ): bool {
		if ( ! $this->in_attachment_run ) {
			return webpavop_is_animated_gif( $source_path );
		}

		if ( ! array_key_exists( $source_path, $this->animated_gif_cache ) ) {
			$this->animated_gif_cache[ $source_path ] = webpavop_is_animated_gif( $source_path );
		}

		return $this->animated_gif_cache[ $source_path ];
	}

	/**
	 * Converts a single image file to WebP.
	 *
	 * Attempts conversion via WP_Image_Editor first, then falls back
	 * to direct GD or Imagick calls if the editor doesn't support WebP.
	 *
	 * @param string $source_path Absolute path to the source image.
	 * @param int    $quality     WebP quality (1–100).
	 * @return array{source: string, webp: string, status: string, message: string}
	 */
	public function convert_single_file( string $source_path, int $quality ): array {
		return $this->convert_file_to( 'webp', $source_path, $quality );
	}

	/**
	 * Converts a single image file to AVIF.
	 *
	 * Attempts conversion via GD first, then Imagick. No WP_Image_Editor path
	 * since WordPress does not support AVIF output natively.
	 *
	 * @param string $source_path Absolute path to the source image.
	 * @param int    $quality     AVIF quality (1–100).
	 * @return array{source: string, avif: string, status: string, message: string}
	 */
	public function convert_single_file_avif( string $source_path, int $quality ): array {
		return $this->convert_file_to( 'avif', $source_path, $quality );
	}

	/**
	 * Shared single-file pipeline for both target formats.
	 *
	 * Guards (exists, inside uploads, supported extension, target already
	 * present, animated GIF) → encode → reject empty output → discard when not
	 * smaller (skip_if_larger) → back up the original (WebP only) once kept.
	 *
	 * @param string $format      Target format: 'webp' or 'avif'.
	 * @param string $source_path Absolute path to the source image.
	 * @param int    $quality     Encoder quality (1–100).
	 * @return array{source: string, status: string, message: string, webp?: string, avif?: string}
	 */
	private function convert_file_to( string $format, string $source_path, int $quality ): array {
		$is_webp     = 'webp' === $format;
		$target_path = $is_webp ? webpavop_get_webp_path( $source_path ) : webpavop_get_avif_path( $source_path );

		$file_result = [
			'source'  => $source_path,
			$format   => $target_path,
			'status'  => 'failed',
			'message' => '',
		];

		if ( ! file_exists( $source_path ) ) {
			$file_result['message'] = __( 'Source file does not exist.', 'jbwebdev-image-format-converter' );
			return $file_result;
		}

		if ( ! $this->is_in_uploads_cached( $source_path ) ) {
			$file_result['message'] = __( 'Source path is outside the uploads directory.', 'jbwebdev-image-format-converter' );
			return $file_result;
		}

		if ( $target_path === $source_path ) {
			$file_result['message'] = __( 'Unsupported source type.', 'jbwebdev-image-format-converter' );
			return $file_result;
		}

		if ( file_exists( $target_path ) ) {
			$file_result['status']  = 'skipped';
			$file_result['message'] = $is_webp
				? __( 'WebP file already exists.', 'jbwebdev-image-format-converter' )
				: __( 'AVIF file already exists.', 'jbwebdev-image-format-converter' );
			return $file_result;
		}

		// Skip animated GIFs to preserve animation.
		$mime = $this->get_mime_cached( $source_path );
		if ( 'image/gif' === $mime && $this->is_animated_gif_cached( $source_path ) ) {
			$file_result['status']  = 'skipped';
			$file_result['message'] = __( 'Animated GIF skipped to preserve animation.', 'jbwebdev-image-format-converter' );
			return $file_result;
		}

		// Lossless encoding only makes sense (and is only wired up) for PNG → WebP.
		$lossless = $is_webp && 'image/png' === $mime && (bool) Settings::get( 'lossless_png' );

		$converted_via = $this->encode( $format, $source_path, $target_path, $quality, $lossless );
		if ( null === $converted_via ) {
			// An encoder can open the output file before failing; don't leave a partial file behind.
			if ( file_exists( $target_path ) ) {
				wp_delete_file( $target_path );
			}
			$file_result['message'] = $is_webp
				? __( 'No suitable image library available for WebP conversion.', 'jbwebdev-image-format-converter' )
				: __( 'No suitable image library available for AVIF conversion.', 'jbwebdev-image-format-converter' );
			return $file_result;
		}

		// Reject zero-byte output (disk-full partial write, encoder crash) before
		// the skip-if-larger comparison — 0 >= N would otherwise let a corrupt file
		// be kept and served.
		clearstatcache( true, $target_path );
		$target_size = file_exists( $target_path ) ? (int) filesize( $target_path ) : 0;
		if ( 0 === $target_size ) {
			if ( file_exists( $target_path ) ) {
				wp_delete_file( $target_path );
			}
			$file_result['message'] = __( 'Encoder produced an empty file.', 'jbwebdev-image-format-converter' );
			return $file_result;
		}

		// Some already-optimized or very small images produce an output that isn't
		// actually smaller. Discard it and keep serving the original.
		if ( Settings::get( 'skip_if_larger' ) && $target_size >= (int) filesize( $source_path ) ) {
			wp_delete_file( $target_path );
			$file_result['status']  = 'skipped';
			$file_result['message'] = $is_webp
				? __( 'WebP would not be smaller than the original; kept original.', 'jbwebdev-image-format-converter' )
				: __( 'AVIF would not be smaller than the original; kept original.', 'jbwebdev-image-format-converter' );
			return $file_result;
		}

		// Back up only once the WebP is kept, so failed or discarded conversions
		// don't leave orphan copies in the backup folder.
		if ( $is_webp && Settings::get( 'keep_originals' ) ) {
			$this->backup_original( $source_path );
		}

		$file_result['status']  = 'converted';
		$file_result['message'] = $converted_via;
		return $file_result;
	}

	/**
	 * Runs the encoder chain for a format; first success wins.
	 *
	 * WebP: WP_Image_Editor → GD → Imagick. AVIF: GD → Imagick.
	 * Protected so tests can substitute a fake encoder.
	 *
	 * @param string $format      Target format: 'webp' or 'avif'.
	 * @param string $source_path Absolute path to the source image.
	 * @param string $target_path Absolute path for the output file.
	 * @param int    $quality     Encoder quality (1–100).
	 * @param bool   $lossless    Whether lossless WebP was requested.
	 * @return string|null Human-readable "converted via" message, or null if every encoder failed.
	 */
	protected function encode( string $format, string $source_path, string $target_path, int $quality, bool $lossless ): ?string {
		if ( 'webp' === $format && $this->try_wp_image_editor( $source_path, $target_path, $quality, $lossless ) ) {
			return __( 'Converted via WP_Image_Editor.', 'jbwebdev-image-format-converter' );
		}

		if ( $this->try_gd( $format, $source_path, $target_path, $quality, $lossless ) ) {
			return __( 'Converted via GD.', 'jbwebdev-image-format-converter' );
		}

		if ( $this->try_imagick( $format, $source_path, $target_path, $quality, $lossless ) ) {
			return __( 'Converted via Imagick.', 'jbwebdev-image-format-converter' );
		}

		return null;
	}

	/**
	 * Attempts to convert an image to WebP using the WP_Image_Editor abstraction.
	 *
	 * @param string $source_path Absolute path to the source image.
	 * @param string $webp_path   Absolute path for the output WebP file.
	 * @param int    $quality     WebP quality (1–100).
	 * @param bool   $lossless    Whether lossless encoding was requested.
	 * @return bool True on success.
	 */
	private function try_wp_image_editor( string $source_path, string $webp_path, int $quality, bool $lossless ): bool {
		// WP_Image_Editor::set_quality() only validates 0-100 and has no lossless
		// concept, so this path can't honor a lossless request. Returning false here
		// lets the GD/Imagick fallbacks (which support lossless directly) take over.
		if ( $lossless ) {
			return false;
		}

		$editor = wp_get_image_editor( $source_path, [ 'mime_type' => 'image/webp' ] );

		if ( is_wp_error( $editor ) || ! $editor instanceof \WP_Image_Editor ) {
			return false;
		}

		$editor->set_quality( $quality );

		$saved = $editor->save( $webp_path, 'image/webp' );

		// WP core's GD save path doesn't always turn an encoder-level failure (e.g.
		// imagewebp() rejecting a palette/indexed-color image) into a WP_Error — it
		// can leave a 0-byte file and still report success. Require real bytes here
		// so a fake "success" doesn't block the GD/Imagick fallbacks below from
		// getting a chance to actually produce a valid file.
		clearstatcache( true, $webp_path );
		if ( is_wp_error( $saved ) ) {
			if ( file_exists( $webp_path ) && 0 === (int) filesize( $webp_path ) ) {
				wp_delete_file( $webp_path );
			}
			return false;
		}

		if ( ! file_exists( $webp_path ) ) {
			return false;
		}

		if ( 0 === (int) filesize( $webp_path ) ) {
			wp_delete_file( $webp_path );
			return false;
		}

		return true;
	}

	/**
	 * Attempts to encode an image with the GD library directly.
	 *
	 * AVIF needs PHP 8.1+ with GD 2.3.2+ (imageavif()). GD has no lossless AVIF.
	 *
	 * @param string $format      Target format: 'webp' or 'avif'.
	 * @param string $source_path Absolute path to the source image.
	 * @param string $target_path Absolute path for the output file.
	 * @param int    $quality     Encoder quality (1–100).
	 * @param bool   $lossless    Whether to encode lossless WebP instead of using $quality.
	 * @return bool True on success.
	 */
	private function try_gd( string $format, string $source_path, string $target_path, int $quality, bool $lossless ): bool {
		$encoder = 'webp' === $format ? 'imagewebp' : 'imageavif';
		if ( ! function_exists( $encoder ) ) {
			return false;
		}

		try {
			if ( $this->in_attachment_run && $this->last_gd_path === $source_path && $this->last_gd_image instanceof \GdImage ) {
				$image = $this->last_gd_image;
			} else {
				$image = $this->gd_load( $source_path, $this->get_mime_cached( $source_path ) );
				if ( null === $image ) {
					return false;
				}
				if ( $this->in_attachment_run ) {
					$this->last_gd_path  = $source_path;
					$this->last_gd_image = $image;
				}
			}

			// IMG_WEBP_LOSSLESS is passed in place of a quality value to request
			// lossless WebP encoding.
			if ( 'webp' === $format && $lossless && defined( 'IMG_WEBP_LOSSLESS' ) ) {
				$quality = IMG_WEBP_LOSSLESS;
			}

			// GdImage objects are freed automatically when they go out of scope
			// (imagedestroy() is a no-op since PHP 8.0 and deprecated in 8.5).
			return $encoder( $image, $target_path, $quality ) && file_exists( $target_path );
		} catch ( \Throwable $e ) {
			webpavop_log( sprintf( 'GD %s encode failed for %s: %s', strtoupper( $format ), $source_path, $e->getMessage() ) );
			return false;
		}
	}

	/**
	 * Loads a source image into GD, ready for WebP/AVIF encoding.
	 *
	 * Keeps PNG transparency and promotes palette images to truecolor:
	 * imagewebp()/imageavif() reject palette/indexed-color images outright (every
	 * GIF is indexed, as are many "PNG-8" logos/icons). Promoting is a no-op for
	 * images that already are truecolor.
	 *
	 * @param string      $source_path Absolute path to the source image.
	 * @param string|null $mime        Optional pre-resolved MIME type.
	 * @return \GdImage|null The loaded image, or null when it can't be read.
	 */
	private function gd_load( string $source_path, ?string $mime = null ): ?\GdImage {
		$loaders = [
			'image/jpeg'     => 'imagecreatefromjpeg',
			'image/png'      => 'imagecreatefrompng',
			'image/gif'      => 'imagecreatefromgif',
			'image/bmp'      => 'imagecreatefrombmp',
			'image/x-bmp'    => 'imagecreatefrombmp',
			'image/x-ms-bmp' => 'imagecreatefrombmp',
		];

		$mime   = $mime ?? webpavop_get_mime_type( $source_path );
		$loader = $loaders[ $mime ] ?? null;
		if ( null === $loader || ! function_exists( $loader ) ) {
			return null;
		}

		$image = @$loader( $source_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $image instanceof \GdImage ) {
			return null;
		}

		if ( 'image/png' === $mime ) {
			imagealphablending( $image, true );
			imagesavealpha( $image, true );
		}

		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}

		return $image;
	}

	/**
	 * Attempts to encode an image with the Imagick library directly.
	 *
	 * AVIF needs ImageMagick 7.0.25+ compiled with libheif. Lossless is only
	 * honored for WebP (libheif lossless support is inconsistent).
	 *
	 * @param string $format      Target format: 'webp' or 'avif'.
	 * @param string $source_path Absolute path to the source image.
	 * @param string $target_path Absolute path for the output file.
	 * @param int    $quality     Encoder quality (1–100).
	 * @param bool   $lossless    Whether to encode lossless WebP instead of using $quality.
	 * @return bool True on success.
	 */
	private function try_imagick( string $format, string $source_path, string $target_path, int $quality, bool $lossless ): bool {
		if ( ! class_exists( 'Imagick' ) ) {
			return false;
		}

		$imagick = null;
		$success = false;

		try {
			$imagick = new \Imagick( $source_path );
			$imagick->setImageFormat( strtoupper( $format ) );

			if ( 'webp' === $format && $lossless ) {
				// libwebp coder option — takes precedence over compression quality.
				$imagick->setOption( 'webp:lossless', 'true' );
			} else {
				$imagick->setImageCompressionQuality( $quality );
			}

			$success = $imagick->writeImage( $target_path );
		} catch ( \ImagickException $e ) {
			webpavop_log( sprintf( 'Imagick %s encode failed for %s: %s', strtoupper( $format ), $source_path, $e->getMessage() ) );
		} finally {
			// Always release the native Imagick handle on every exit path.
			if ( $imagick instanceof \Imagick ) {
				$imagick->destroy();
			}
		}

		return $success && file_exists( $target_path );
	}

	/**
	 * Deletes the WebP and backup files associated with an attachment.
	 *
	 * Intended for use on the `delete_attachment` hook (fired before WordPress
	 * removes the attachment's own files), so the original is left untouched —
	 * only this plugin's generated .webp and backup copies are cleaned up.
	 *
	 * @param int $attachment_id The WordPress attachment post ID.
	 * @return void
	 */
	public function delete_converted_files( int $attachment_id ): void {
		$file_path = get_attached_file( $attachment_id );
		if ( ! $file_path ) {
			return;
		}

		$paths         = webpavop_get_attachment_file_paths( $file_path, wp_get_attachment_metadata( $attachment_id ) );
		$backup_folder = (string) Settings::get( 'backup_folder' );

		$this->in_attachment_run = true;
		try {
			foreach ( $paths as $path ) {
				$webp_path = webpavop_get_webp_path( $path );
				if ( $this->is_in_uploads_cached( $webp_path ) && file_exists( $webp_path ) ) {
					wp_delete_file( $webp_path );
				}

				// Delete AVIF regardless of whether avif_enabled is currently on — a file
				// generated when AVIF was enabled must be cleaned up even if later disabled.
				$avif_path = webpavop_get_avif_path( $path );
				if ( $this->is_in_uploads_cached( $avif_path ) && file_exists( $avif_path ) ) {
					wp_delete_file( $avif_path );
				}

				$backup_path = webpavop_get_backup_path( $path, $backup_folder );
				if ( $this->is_in_uploads_cached( $backup_path ) && file_exists( $backup_path ) ) {
					wp_delete_file( $backup_path );
				}
			}
		} finally {
			$this->reset_attachment_caches();
		}
	}

	/**
	 * Backs up an original image file to the configured backup folder.
	 *
	 * Silently fails if the backup directory cannot be created or the
	 * file cannot be copied — backup failure should not block conversion.
	 *
	 * @param string $source_path Absolute path to the original image.
	 * @return bool True if backup was created successfully.
	 */
	private function backup_original( string $source_path ): bool {
		$backup_folder = (string) Settings::get( 'backup_folder' );
		if ( ! preg_match( '/^[A-Za-z0-9-]+$/', $backup_folder ) ) {
			return false;
		}

		$backup_path = webpavop_get_backup_path( $source_path, $backup_folder );

		// Don't overwrite an existing backup.
		if ( file_exists( $backup_path ) ) {
			return true;
		}

		$backup_dir = dirname( $backup_path );

		if ( ! webpavop_ensure_dir( $backup_dir ) ) {
			return false;
		}

		if ( ! $this->is_in_uploads_cached( $backup_path ) ) {
			return false;
		}

		// Drop a silent index.php in both the backup root and leaf YYYY/MM directory
		// so neither level can be browsed via HTTP.
		$upload_dir  = wp_upload_dir( null, false );
		$backup_root = trailingslashit( $upload_dir['basedir'] ) . $backup_folder;
		foreach ( array_unique( [ $backup_root, $backup_dir ] ) as $dir_to_guard ) {
			$index = $dir_to_guard . DIRECTORY_SEPARATOR . 'index.php';
			if ( is_dir( $dir_to_guard ) && ! file_exists( $index ) ) {
				file_put_contents( $index, '<?php // Silence is golden.' );
			}
		}

		return copy( $source_path, $backup_path );
	}

}
