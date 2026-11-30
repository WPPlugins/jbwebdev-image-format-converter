<?php
/**
 * Settings page template — no business logic, only presentation.
 *
 * Rendered by Admin::render_settings_page() after a capability check.
 *
 * Element IDs used by admin/assets/admin.js (webpavop-start-bulk,
 * webpavop-stat-*, webpavop-progress-*, webpavop-bulk-*, tab/panel IDs)
 * must keep their names.
 *
 * @package JB_Webdev_Image_Format_Converter
 */

declare(strict_types=1);

use JB_Webdev_Image_Format_Converter\Bulk_Processor;
use JB_Webdev_Image_Format_Converter\Rewriter;
use JB_Webdev_Image_Format_Converter\Settings;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Handle .htaccess write form submission.
$webpavop_htaccess_notice = '';
if (
	isset( $_POST['webpavop_write_htaccess'] ) &&
	check_admin_referer( 'webpavop_write_htaccess', 'webpavop_htaccess_nonce' ) &&
	current_user_can( 'manage_options' )
) {
	$webpavop_success = Rewriter::write_htaccess_rules();
	$webpavop_class   = $webpavop_success ? 'notice-success' : 'notice-error';
	$webpavop_msg     = $webpavop_success
		? esc_html__( 'WebP rules added to .htaccess successfully.', 'jbwebdev-image-format-converter' )
		: esc_html__( 'Could not write to .htaccess. Please add the rules manually.', 'jbwebdev-image-format-converter' );

	$webpavop_htaccess_notice = sprintf(
		'<div class="notice %s is-dismissible webpavop-notice webpavop-notice--inline"><p>%s</p></div>',
		esc_attr( $webpavop_class ),
		$webpavop_msg
	);
}

// Retrieve current stats for the dashboard.
$webpavop_stats           = \JB_Webdev_Image_Format_Converter\webpavop_get_conversion_stats();
$webpavop_webp_support    = \JB_Webdev_Image_Format_Converter\webpavop_server_supports_webp();
$webpavop_total           = (int) $webpavop_stats['total'];
$webpavop_converted       = (int) $webpavop_stats['converted'];
$webpavop_pending         = (int) $webpavop_stats['pending'];
$webpavop_size_saved      = isset( $webpavop_stats['size_saved'] ) ? (int) $webpavop_stats['size_saved'] : 0;
// Share of the library with nothing left to do. Based on pending (not converted)
// so an outstanding AVIF backfill keeps it below 100%; floored so it only reads
// 100% once pending is 0. Mirrors computeProgressPct() in admin.js.
$webpavop_progress_pct    = $webpavop_total > 0 ? (int) floor( ( max( 0, $webpavop_total - $webpavop_pending ) / $webpavop_total ) * 100 ) : 0;
$webpavop_avif_enabled    = (bool) \JB_Webdev_Image_Format_Converter\Settings::get( 'avif_enabled' );
$webpavop_avif_stats      = $webpavop_avif_enabled ? \JB_Webdev_Image_Format_Converter\webpavop_get_avif_stats() : null;
$webpavop_avif_converted  = $webpavop_avif_stats ? (int) $webpavop_avif_stats['avif_converted'] : 0;
// Bulk controls render while work is pending OR a run still holds its heartbeat,
// so a run resumed by admin.js always has its Stop button, progress and log.
$webpavop_show_bulk       = $webpavop_pending > 0 || Bulk_Processor::is_heartbeat_held();
// Empty state only when there is truly nothing to show and no run to follow;
// a held heartbeat keeps the readout, bar and stats so admin.js can update them.
$webpavop_is_empty        = 0 === $webpavop_total && ! $webpavop_show_bulk;
$webpavop_avif_support    = $webpavop_avif_enabled && \JB_Webdev_Image_Format_Converter\webpavop_server_supports_avif();

// AVIF capability chip: on, off (setting disabled), or unsupported — the
// error style only when AVIF is switched on but the server can't encode it.
if ( $webpavop_avif_enabled && ! $webpavop_avif_support ) {
	$webpavop_avif_state = 'bad';
	$webpavop_avif_label = __( 'AVIF unsupported', 'jbwebdev-image-format-converter' );
} elseif ( $webpavop_avif_enabled ) {
	$webpavop_avif_state = 'ok';
	$webpavop_avif_label = __( 'AVIF', 'jbwebdev-image-format-converter' );
} else {
	$webpavop_avif_state = 'off';
	$webpavop_avif_label = __( 'AVIF off', 'jbwebdev-image-format-converter' );
}

?>
<div class="wrap webpavop-wrap" id="webpavop-settings">

	<?php
	// WordPress's admin JS relocates other plugins' admin_notices to right
	// after the first <h1> it finds in .wrap. Without this marker, that H1
	// (buried inside .webpavop-header below) causes notices to land mid-header
	// instead of above it. The marker tells WP where to put them instead.
	?>
	<hr class="wp-header-end">

	<header class="webpavop-header">
		<div class="webpavop-header__brand">
			<svg class="webpavop-header__mark" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40" width="40" height="40" aria-hidden="true" focusable="false">
				<rect x="1" y="1" width="38" height="38" rx="9" fill="#1d2327" />
				<rect x="9" y="9" width="14" height="14" rx="2.5" fill="none" stroke="#fff" stroke-width="2" />
				<rect x="17" y="17" width="14" height="14" rx="2.5" fill="currentColor" stroke="#fff" stroke-width="2" />
			</svg>
			<div class="webpavop-header__text">
				<h1 class="webpavop-header__title"><?php esc_html_e( 'JBWEBDEV Image Format Converter', 'jbwebdev-image-format-converter' ); ?></h1>
				<p class="webpavop-header__byline">v<?php echo esc_html( WEBPAVOP_VERSION ); ?></p>
			</div>
		</div>

		<ul class="webpavop-chips" aria-label="<?php esc_attr_e( 'Server capability', 'jbwebdev-image-format-converter' ); ?>">
			<li class="webpavop-chip webpavop-chip--<?php echo esc_attr( $webpavop_webp_support ? 'ok' : 'bad' ); ?>">
				<span class="webpavop-chip__dot" aria-hidden="true"></span>
				<?php echo $webpavop_webp_support ? esc_html__( 'WebP', 'jbwebdev-image-format-converter' ) : esc_html__( 'WebP unsupported', 'jbwebdev-image-format-converter' ); ?>
			</li>
			<li class="webpavop-chip webpavop-chip--<?php echo esc_attr( $webpavop_avif_state ); ?>">
				<span class="webpavop-chip__dot" aria-hidden="true"></span>
				<?php echo esc_html( $webpavop_avif_label ); ?>
			</li>
			<li class="webpavop-chip webpavop-chip--plain">
				<?php esc_html_e( 'Runs on this server only', 'jbwebdev-image-format-converter' ); ?>
			</li>
		</ul>
	</header>

	<?php
	// Core prints "Settings saved." (and sanitize errors) only on Settings-menu
	// pages; this page lives under Tools, so show them here.
	// Skip when another plugin already prints them on every screen, so
	// "Settings saved." never shows twice.
	if ( ! has_action( 'admin_notices', 'settings_errors' ) ) {
		settings_errors();
	}

	// Output htaccess write notice if set.
	if ( ! empty( $webpavop_htaccess_notice ) ) {
		echo wp_kses_post( $webpavop_htaccess_notice );
	}
	?>

	<div id="webpavop-resume-notice" class="notice notice-info is-dismissible webpavop-notice" style="display:none;">
		<p id="webpavop-resume-notice-text"></p>
	</div>

	<?php if ( ! $webpavop_webp_support ) : ?>
		<div class="notice notice-warning webpavop-notice">
			<p>
				<strong><?php esc_html_e( 'WebP Not Supported', 'jbwebdev-image-format-converter' ); ?></strong> —
				<?php esc_html_e( 'Your server does not have GD with WebP or Imagick with WebP available. Conversion is disabled. Please contact your host.', 'jbwebdev-image-format-converter' ); ?>
			</p>
		</div>
	<?php endif; ?>

	<!-- ============================================================
		 STATUS: library state, bulk conversion, stats
		 ============================================================ -->
	<section class="webpavop-card webpavop-hero" aria-labelledby="webpavop-hero-title">
		<div class="webpavop-hero__top">
			<div class="webpavop-hero__state">
				<?php if ( ! $webpavop_is_empty ) : ?>
					<h2 class="webpavop-hero__headline" id="webpavop-hero-title">
						<span class="webpavop-hero__pct" id="webpavop-progress-pct"><?php echo esc_html( $webpavop_progress_pct ); ?>%</span>
						<span class="webpavop-hero__caption" id="webpavop-hero-caption"><?php esc_html_e( 'of the media library converted', 'jbwebdev-image-format-converter' ); ?></span>
					</h2>
					<p class="webpavop-hero__saved">
						<?php
						printf(
							/* translators: %s: disk space saved, e.g. "27.1 MB" */
							esc_html__( '%s saved', 'jbwebdev-image-format-converter' ),
							'<strong id="webpavop-stat-savings">' . esc_html( size_format( $webpavop_size_saved ) ) . '</strong>'
						);
						?>
					</p>
				<?php else : ?>
					<?php $webpavop_formats_on = ! empty( \JB_Webdev_Image_Format_Converter\webpavop_get_enabled_mime_types() ); ?>
					<h2 class="webpavop-hero__headline webpavop-hero__headline--empty" id="webpavop-hero-title">
						<?php
						if ( $webpavop_formats_on ) {
							esc_html_e( 'No images to convert yet', 'jbwebdev-image-format-converter' );
						} else {
							esc_html_e( 'No formats are switched on', 'jbwebdev-image-format-converter' );
						}
						?>
					</h2>
					<p class="webpavop-hint">
						<?php
						if ( ! $webpavop_formats_on ) {
							esc_html_e( 'Turn on at least one format under Formats to Convert to start converting images.', 'jbwebdev-image-format-converter' );
						} elseif ( ! $webpavop_webp_support ) {
							esc_html_e( 'Uploads can’t be converted until the server supports WebP.', 'jbwebdev-image-format-converter' );
						} elseif ( Settings::get( 'auto_convert' ) ) {
							esc_html_e( 'New uploads in the formats switched on below will be converted automatically.', 'jbwebdev-image-format-converter' );
						} else {
							esc_html_e( 'Auto-convert is off, so new uploads stay as they are until you run a bulk conversion.', 'jbwebdev-image-format-converter' );
						}
						?>
					</p>
				<?php endif; ?>
			</div>

			<?php if ( $webpavop_show_bulk ) : ?>
				<div class="webpavop-bulk-actions">
					<button type="button" id="webpavop-start-bulk" class="button button-primary webpavop-btn webpavop-btn--start"
						<?php disabled( ! $webpavop_webp_support ); ?>>
						<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
						<?php esc_html_e( 'Start Bulk Conversion', 'jbwebdev-image-format-converter' ); ?>
					</button>
					<button type="button" id="webpavop-stop-bulk" class="button webpavop-btn webpavop-btn--stop"
						style="display:none;">
						<span class="dashicons dashicons-controls-pause" aria-hidden="true"></span>
						<?php esc_html_e( 'Stop', 'jbwebdev-image-format-converter' ); ?>
					</button>
					<button type="button" id="webpavop-reset-bulk" class="button webpavop-btn">
						<?php esc_html_e( 'Reset lock', 'jbwebdev-image-format-converter' ); ?>
					</button>
				</div>
			<?php endif; ?>
		</div>

		<?php if ( ! $webpavop_is_empty ) : ?>
		<div class="webpavop-progress-wrapper">
			<div class="webpavop-progress-bar" id="webpavop-progress-bar" role="progressbar"
				aria-label="<?php esc_attr_e( 'Media library converted', 'jbwebdev-image-format-converter' ); ?>"
				aria-valuenow="<?php echo esc_attr( $webpavop_progress_pct ); ?>" aria-valuemin="0" aria-valuemax="100">
				<div class="webpavop-progress-bar__fill" id="webpavop-progress-fill"
					style="width: <?php echo esc_attr( $webpavop_progress_pct ); ?>%">
				</div>
			</div>
			<?php if ( $webpavop_show_bulk ) : ?>
				<p class="webpavop-hint" id="webpavop-bulk-hint"<?php echo $webpavop_pending > 0 ? '' : ' hidden'; ?>>
					<?php
					printf(
						/* translators: 1: pending image count, 2: batch size */
						esc_html__( 'Convert %1$s remaining image(s) in batches of %2$s.', 'jbwebdev-image-format-converter' ),
						'<strong id="webpavop-bulk-pending">' . esc_html( number_format_i18n( $webpavop_pending ) ) . '</strong>',
						'<strong>' . esc_html( number_format_i18n( (int) Settings::get( 'batch_size' ) ) ) . '</strong>'
					);
					?>
					<?php esc_html_e( 'A run resumes if you reload this page.', 'jbwebdev-image-format-converter' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php endif; ?>

		<?php if ( $webpavop_show_bulk ) : ?>
			<!-- Running progress indicator -->
			<div id="webpavop-bulk-progress" style="display:none;" class="webpavop-bulk-progress" aria-live="polite">
				<div class="webpavop-bulk-progress__bar-wrap">
					<div class="webpavop-progress-bar webpavop-progress-bar--run">
						<div class="webpavop-progress-bar__fill webpavop-progress-bar__fill--animated" id="webpavop-bulk-bar">
						</div>
					</div>
					<span class="webpavop-progress-pct" id="webpavop-bulk-pct">0%</span>
				</div>
				<p class="webpavop-bulk-status" id="webpavop-bulk-status-text"></p>
			</div>

			<!-- Completion summary -->
			<div id="webpavop-bulk-summary" style="display:none;" class="webpavop-summary" role="alert"></div>

			<!-- Status log -->
			<div id="webpavop-bulk-log-wrap" style="display:none;" class="webpavop-log-wrap">
				<h3 class="webpavop-log__title"><?php esc_html_e( 'Conversion Log', 'jbwebdev-image-format-converter' ); ?></h3>
				<div id="webpavop-bulk-log" class="webpavop-log" role="log" aria-live="polite" aria-atomic="false"></div>
			</div>
		<?php endif; ?>

		<?php if ( ! $webpavop_is_empty ) : ?>
		<dl class="webpavop-stats webpavop-stats--<?php echo $webpavop_avif_enabled ? 'four' : 'three'; ?>">
			<div class="webpavop-stat">
				<dt class="webpavop-stat__label"><?php esc_html_e( 'Total Images', 'jbwebdev-image-format-converter' ); ?></dt>
				<dd class="webpavop-stat__value" id="webpavop-stat-total"><?php echo esc_html( number_format_i18n( $webpavop_total ) ); ?></dd>
			</div>
			<div class="webpavop-stat">
				<dt class="webpavop-stat__label"><?php esc_html_e( 'Converted', 'jbwebdev-image-format-converter' ); ?></dt>
				<dd class="webpavop-stat__value" id="webpavop-stat-converted"><?php echo esc_html( number_format_i18n( $webpavop_converted ) ); ?></dd>
			</div>
			<div class="webpavop-stat webpavop-stat--pending<?php echo $webpavop_pending > 0 ? ' is-due' : ''; ?>">
				<dt class="webpavop-stat__label"><?php esc_html_e( 'Pending', 'jbwebdev-image-format-converter' ); ?></dt>
				<dd class="webpavop-stat__value" id="webpavop-stat-pending" data-pending="<?php echo esc_attr( (string) $webpavop_pending ); ?>"><?php echo esc_html( number_format_i18n( $webpavop_pending ) ); ?></dd>
			</div>
			<?php if ( $webpavop_avif_enabled ) : ?>
			<div class="webpavop-stat">
				<dt class="webpavop-stat__label"><?php esc_html_e( 'AVIF Generated', 'jbwebdev-image-format-converter' ); ?></dt>
				<dd class="webpavop-stat__value" id="webpavop-stat-avif-converted"><?php echo esc_html( number_format_i18n( $webpavop_avif_converted ) ); ?></dd>
			</div>
			<?php endif; ?>
		</dl>
		<?php endif; ?>
	</section>

	<div class="webpavop-grid">

		<!-- ============================================================
			 LEFT: Settings form (Settings API markup, restyled in CSS)
			 ============================================================ -->
		<div class="webpavop-card webpavop-settings">
			<form method="post" action="options.php" id="webpavop-settings-form">
				<?php
				settings_fields( 'webpavop_settings_group' );
				do_settings_sections( 'webpavop_settings_page' );
				?>
				<div class="webpavop-settings__footer">
					<p class="webpavop-hint"><?php esc_html_e( 'Quality changes apply to images converted from now on; existing files are not re-encoded.', 'jbwebdev-image-format-converter' ); ?></p>
					<?php submit_button( __( 'Save Settings', 'jbwebdev-image-format-converter' ), 'primary', 'submit', false ); ?>
				</div>
			</form>
		</div>

		<!-- ============================================================
			 RIGHT: Server rules
			 ============================================================ -->
		<aside class="webpavop-sidebar">
			<section class="webpavop-card webpavop-card--config" aria-labelledby="webpavop-config-title">
				<h2 class="webpavop-card__title" id="webpavop-config-title"><?php esc_html_e( 'Server Configuration', 'jbwebdev-image-format-converter' ); ?></h2>
				<p class="webpavop-card__description">
					<?php esc_html_e( 'Optional. Serve WebP straight from the web server, with no PHP overhead.', 'jbwebdev-image-format-converter' ); ?>
				</p>

				<div class="webpavop-tabs" id="webpavop-config-tabs">
					<div class="webpavop-tabs__nav" role="tablist" aria-label="<?php esc_attr_e( 'Server type', 'jbwebdev-image-format-converter' ); ?>">
						<button type="button" class="webpavop-tab webpavop-tab--active" role="tab" id="webpavop-tab-apache"
							aria-controls="webpavop-panel-apache" aria-selected="true">
							Apache / .htaccess
						</button>
						<button type="button" class="webpavop-tab" role="tab" id="webpavop-tab-nginx" aria-controls="webpavop-panel-nginx"
							aria-selected="false" tabindex="-1">
							Nginx
						</button>
					</div>

					<div class="webpavop-tab-panel webpavop-tab-panel--active" id="webpavop-panel-apache" role="tabpanel"
						aria-labelledby="webpavop-tab-apache">
						<pre class="webpavop-code" tabindex="0"
							id="webpavop-htaccess-snippet"><?php echo esc_html( Rewriter::get_htaccess_snippet() ); ?></pre>
						<div class="webpavop-code-actions">
							<button type="button" class="button webpavop-btn-copy" data-target="webpavop-htaccess-snippet">
								<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
								<?php esc_html_e( 'Copy', 'jbwebdev-image-format-converter' ); ?>
							</button>
							<form method="post" action="" class="webpavop-inline-form">
								<?php wp_nonce_field( 'webpavop_write_htaccess', 'webpavop_htaccess_nonce' ); ?>
								<button type="submit" name="webpavop_write_htaccess" value="1"
									class="button webpavop-btn-secondary">
									<span class="dashicons dashicons-download" aria-hidden="true"></span>
									<?php esc_html_e( 'Apply to .htaccess', 'jbwebdev-image-format-converter' ); ?>
								</button>
							</form>
						</div>
					</div>

					<div class="webpavop-tab-panel" id="webpavop-panel-nginx" role="tabpanel" aria-labelledby="webpavop-tab-nginx"
						hidden>
						<pre class="webpavop-code" tabindex="0"
							id="webpavop-nginx-snippet"><?php echo esc_html( Rewriter::get_nginx_snippet() ); ?></pre>
						<div class="webpavop-code-actions">
							<button type="button" class="button webpavop-btn-copy" data-target="webpavop-nginx-snippet">
								<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>
								<?php esc_html_e( 'Copy', 'jbwebdev-image-format-converter' ); ?>
							</button>
						</div>
					</div>
				</div>
			</section>
		</aside>

	</div><!-- /.webpavop-grid -->

	<div id="webpavop-live" class="screen-reader-text" role="status" aria-live="polite"></div>

</div><!-- /.wrap.webpavop-wrap -->
