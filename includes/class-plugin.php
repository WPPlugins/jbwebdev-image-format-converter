<?php
/**
 * Plugin class — main singleton that bootstraps and wires all components.
 *
 * Responsible for instantiating all classes and delegating hook registration
 * to each component. No business logic lives here.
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
 * Class Plugin
 *
 * The central bootstrap singleton. Wires together Settings, Converter,
 * Bulk_Processor, Rewriter, and Admin.
 */
class Plugin {

	/**
	 * The singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings instance.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Converter instance.
	 *
	 * @var Converter
	 */
	private Converter $converter;

	/**
	 * Bulk_Processor instance.
	 *
	 * @var Bulk_Processor
	 */
	private Bulk_Processor $bulk_processor;

	/**
	 * Rewriter instance.
	 *
	 * @var Rewriter
	 */
	private Rewriter $rewriter;

	/**
	 * Admin instance (instantiated only on admin requests).
	 *
	 * @var \JB_Webdev_Image_Format_Converter\Admin\Admin|null
	 */
	private ?Admin\Admin $admin = null;

	/**
	 * Plugin_Details instance ("View details" link and dialog on the Plugins screen).
	 *
	 * @var \JB_Webdev_Image_Format_Converter\Admin\Plugin_Details|null
	 */
	private ?Admin\Plugin_Details $plugin_details = null;

	/**
	 * Cron hook name used to run deferred conversions scheduled from the upload pipeline.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'webpavop_convert_attachment';

	/**
	 * Private constructor — use get_instance().
	 */
	private function __construct() {}

	/**
	 * Returns the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function get_instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialises the plugin by instantiating components and registering hooks.
	 *
	 * Called on `plugins_loaded`.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->instantiate_components();
		$this->register_hooks();
	}

	/**
	 * Renders WebP/AVIF capability notices lazily on the relevant admin screens.
	 *
	 * Checking screen scope before querying capability transients avoids
	 * non-autoloaded wp_options reads on front-end, REST, AJAX, cron, and
	 * unrelated wp-admin requests.
	 *
	 * @return void
	 */
	public function render_requirement_notices(): void {
		if ( $this->is_admin_screen( [ 'plugins' ] ) && ! webpavop_server_supports_webp() ) {
			$this->notice_no_webp_support();
		}

		if (
			$this->is_admin_screen( [ self::SETTINGS_SCREEN_ID, 'plugins' ] )
			&& Settings::get( 'avif_enabled' )
			&& ! webpavop_server_supports_avif()
		) {
			$this->notice_no_avif_support();
		}
	}

	/**
	 * The plugin's own settings screen ID (Tools → Format Converter).
	 *
	 * Matches Admin\Admin::PAGE_SLUG ('webpavop-settings') without requiring that
	 * class to be loaded just to check the current screen.
	 *
	 * @var string
	 */
	const SETTINGS_SCREEN_ID = 'tools_page_webpavop-settings';

	/**
	 * Whether the current admin screen is one of the given screens.
	 *
	 * WP.org guidelines require notices to be limited in scope rather than
	 * shown dashboard-wide, so each notice names the few screens where it is
	 * actionable: the Plugins list and, where the page itself doesn't already
	 * say it, the plugin's own settings page. Never the Dashboard.
	 *
	 * @param string[] $screen_ids Screen IDs the notice may show on.
	 * @return bool
	 */
	private function is_admin_screen( array $screen_ids ): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}

		return in_array( $screen->id, $screen_ids, true );
	}

	/**
	 * Instantiates all plugin component classes.
	 *
	 * @return void
	 */
	private function instantiate_components(): void {
		$this->settings       = new Settings();
		$this->converter      = new Converter();
		$this->bulk_processor = new Bulk_Processor( $this->converter );
		$this->rewriter       = new Rewriter();

		if ( is_admin() ) {
			$this->admin          = new Admin\Admin();
			$this->plugin_details = new Admin\Plugin_Details();
		}
	}

	/**
	 * Calls register_hooks() on each component.
	 *
	 * All hook wiring is delegated to the individual classes.
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		$this->settings->register_hooks();
		$this->bulk_processor->register_hooks();
		$this->rewriter->register_hooks();

		if ( is_admin() ) {
			add_action( 'admin_notices', [ $this, 'render_requirement_notices' ] );
			if ( null !== $this->admin ) {
				$this->admin->register_hooks();
			}
			if ( null !== $this->plugin_details ) {
				$this->plugin_details->register_hooks();
			}
		}

		// Upload hook — schedule a deferred conversion for new images so the upload
		// request returns quickly. Synchronous conversion (especially AVIF) of a
		// full-size image plus every registered thumbnail size can easily exceed
		// max_execution_time on real-world uploads.
		add_filter( 'wp_generate_attachment_metadata', [ $this, 'on_attachment_metadata_generated' ], 20, 2 );

		// Cron handler that performs the actual conversion off the upload request.
		add_action( self::CRON_HOOK, [ $this, 'run_deferred_conversion' ] );

		// Ensure uploaded images keep a unique .webp target so two source images
		// sharing a base name (logo.jpg / logo.png) cannot collide on logo.webp.
		// Only needed when auto-conversion is on — skip when conversion is disabled
		// so uploads are never renamed unnecessarily.
		if ( Settings::get( 'auto_convert' ) ) {
			add_filter( 'wp_unique_filename', __NAMESPACE__ . '\\webpavop_unique_webp_basename', 10, 3 );
		}

		// Clean up generated WebP/backup files when the original attachment is deleted.
		// `delete_attachment` fires before WordPress removes the attachment's own
		// files, so get_attached_file()/metadata are still readable here.
		add_action( 'delete_attachment', [ $this, 'on_attachment_deleted' ] );
	}

	/**
	 * Fires when WordPress has finished generating attachment metadata.
	 *
	 * Schedules a deferred conversion via WP-Cron so encoding runs out of the
	 * upload request. The synchronous path was prone to timing out on AVIF
	 * uploads where every registered thumbnail size is re-encoded.
	 *
	 * @param array<string, mixed> $metadata      Attachment metadata array.
	 * @param int                  $attachment_id The attachment post ID.
	 * @return array<string, mixed> Attachment metadata (unchanged).
	 */
	public function on_attachment_metadata_generated( array $metadata, int $attachment_id ): array {
		// Bail immediately on invalid IDs — WordPress passes 0 (or a non-attachment
		// post ID) when this filter fires during plugin/theme ZIP installation.
		// Without this guard a fatal error is thrown under strict_types=1.
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return $metadata;
		}

		if ( ! Settings::get( 'auto_convert' ) ) {
			return $metadata;
		}

		if ( ! webpavop_server_supports_webp() ) {
			return $metadata;
		}

		$mime_type = get_post_mime_type( $attachment_id );
		if ( ! webpavop_is_convertible_mime( (string) $mime_type ) ) {
			return $metadata;
		}

		// Skip scheduling if an event for this attachment is already queued —
		// avoids duplicate work when multiple uploaders fire the filter twice
		// (e.g. some media-replace plugins regenerate metadata mid-request).
		if ( ! wp_next_scheduled( self::CRON_HOOK, [ $attachment_id ] ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK, [ $attachment_id ] );
		}

		return $metadata;
	}

	/**
	 * Cron callback — runs the deferred conversion for a single attachment.
	 *
	 * By the time this fires, the attachment metadata has been saved by core,
	 * so the converter can rely on wp_get_attachment_metadata() to enumerate
	 * registered thumbnail sizes.
	 *
	 * @param int $attachment_id The attachment post ID to convert.
	 * @return void
	 */
	public function run_deferred_conversion( int $attachment_id ): void {
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return;
		}

		if ( ! Settings::get( 'auto_convert' ) ) {
			return;
		}

		if ( Bulk_Processor::is_lock_held() ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK, [ $attachment_id ] ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK, [ $attachment_id ] );
			}
			return;
		}

		// Cron fires after wp_generate_attachment_metadata has committed, so
		// wp_get_attachment_metadata() returns the full sizes map. Do not call
		// this method before that filter completes.
		$this->converter->convert( $attachment_id );
		webpavop_invalidate_stats_cache();
	}

	/**
	 * Fires when an attachment is about to be deleted.
	 *
	 * Removes this plugin's generated WebP and backup files so they don't
	 * linger as orphans after the attachment itself is gone.
	 *
	 * @param int $attachment_id The attachment post ID being deleted.
	 * @return void
	 */
	public function on_attachment_deleted( int $attachment_id ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}

		if ( ! Settings::get( 'cleanup_on_delete' ) ) {
			return;
		}

		$this->converter->delete_converted_files( $attachment_id );
		webpavop_invalidate_stats_cache();
	}

	/**
	 * Displays an admin notice when AVIF is enabled but the server cannot encode AVIF.
	 *
	 * @return void
	 */
	public function notice_no_avif_support(): void {
		if ( ! $this->is_admin_screen( [ self::SETTINGS_SCREEN_ID, 'plugins' ] ) ) {
			return;
		}
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<strong><?php esc_html_e( 'JBWEBDEV Image Format Converter:', 'jbwebdev-image-format-converter' ); ?></strong>
				<?php esc_html_e( 'AVIF is enabled in settings but your server does not support AVIF encoding (requires PHP 8.1+ with GD 2.3.2+, or ImageMagick 7.0.25+ with libheif). AVIF generation will be skipped.', 'jbwebdev-image-format-converter' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Displays an admin notice when the server lacks WebP encoding support.
	 *
	 * @return void
	 */
	public function notice_no_webp_support(): void {
		// The settings page shows its own WebP warning, so only the Plugins list
		// gets this one (showing both there printed the same warning twice).
		if ( ! $this->is_admin_screen( [ 'plugins' ] ) ) {
			return;
		}
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<strong><?php esc_html_e( 'JBWEBDEV Image Format Converter:', 'jbwebdev-image-format-converter' ); ?></strong>
				<?php esc_html_e( 'Your server does not appear to support WebP encoding (GD with WebP or Imagick with WebP). Automatic conversion is disabled until WebP support is available. Please contact your hosting provider.', 'jbwebdev-image-format-converter' ); ?>
			</p>
		</div>
		<?php
	}

}

