<?php
/**
 * Plugin Name:       JBWEBDEV Image Format Converter
 * Plugin URI:        https://jbwebdev.com/plugin/image-format-converter/
 * Description:       Automatically converts your images to WebP and AVIF using configurable compression quality (plus optional lossless WebP for PNGs), then serves the new formats only to browsers that support them — via HTML rewriting or server rules, no CDN required. Also bulk-converts your entire existing media library in the background.
 * Version:           1.0.14
 * Requires at least: 6.9
 * Requires PHP:      8.0
 * Author:            Jon Blaze
 * Author URI:        https://jbwebdev.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       jbwebdev-image-format-converter
 * Domain Path:       /languages
 *
 * @package JB_Webdev_Image_Format_Converter
 */

declare(strict_types=1);

// Prevent direct file access.
if (!defined('ABSPATH')) {
	exit;
}

// Define plugin constants.
define('WEBPAVOP_VERSION', '1.0.14');
define('WEBPAVOP_PLUGIN_FILE', __FILE__);
define('WEBPAVOP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WEBPAVOP_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WEBPAVOP_DB_VERSION', '1.0.1');

// Minimum supported runtime versions. Kept as constants so the runtime gates,
// the plugin header, and the readme.txt requirements can be cross-checked by
// tests — a mismatch was historically a WP.org submission blocker.
define('WEBPAVOP_MIN_PHP_VERSION', '8.0');
define('WEBPAVOP_MIN_WP_VERSION', '6.9');

// Restricts requirement-failure notices to the Plugins list, where the plugin
// is activated, instead of showing them on every admin page.
function webpavop_should_show_requirements_notice(): bool
{
	if (!function_exists('get_current_screen')) {
		return false;
	}

	$screen = get_current_screen();
	return $screen && 'plugins' === $screen->id;
}

// Check for minimum PHP version requirements before requiring classes.
if (version_compare(PHP_VERSION, WEBPAVOP_MIN_PHP_VERSION, '<')) {
	add_action('admin_notices', static function (): void {
		if (!webpavop_should_show_requirements_notice()) {
			return;
		}
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e('JBWEBDEV Image Format Converter:', 'jbwebdev-image-format-converter'); ?></strong>
				<?php
				/* translators: 1: Minimum required PHP version. 2: PHP version currently running. */
				echo esc_html(sprintf(__('This plugin requires PHP version %1$s or higher. Your server is running PHP version %2$s. Please upgrade PHP to use this plugin.', 'jbwebdev-image-format-converter'), WEBPAVOP_MIN_PHP_VERSION, PHP_VERSION));
				?>
			</p>
		</div>
		<?php
	});
	return;
}

// Check for minimum WordPress version requirements before requiring classes.
global $wp_version;
if (version_compare($wp_version, WEBPAVOP_MIN_WP_VERSION, '<')) {
	add_action('admin_notices', static function (): void {
		if (!webpavop_should_show_requirements_notice()) {
			return;
		}
		global $wp_version;
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e('JBWEBDEV Image Format Converter:', 'jbwebdev-image-format-converter'); ?></strong>
				<?php
				/* translators: 1: Minimum required WordPress version. 2: WordPress version currently running. */
				echo esc_html(sprintf(__('This plugin requires WordPress version %1$s or higher. Your site is running WordPress version %2$s. Please upgrade WordPress to use this plugin.', 'jbwebdev-image-format-converter'), WEBPAVOP_MIN_WP_VERSION, $wp_version));
				?>
			</p>
		</div>
		<?php
	});
	return;
}

// Require all plugin class files.
require_once WEBPAVOP_PLUGIN_DIR . 'includes/helpers.php';
require_once WEBPAVOP_PLUGIN_DIR . 'includes/class-settings.php';
require_once WEBPAVOP_PLUGIN_DIR . 'includes/class-converter.php';
require_once WEBPAVOP_PLUGIN_DIR . 'includes/class-bulk-processor.php';
require_once WEBPAVOP_PLUGIN_DIR . 'includes/class-rewriter.php';
require_once WEBPAVOP_PLUGIN_DIR . 'includes/class-plugin.php';
require_once WEBPAVOP_PLUGIN_DIR . 'admin/class-admin.php';
require_once WEBPAVOP_PLUGIN_DIR . 'admin/class-plugin-details.php';

/**
 * Returns the singleton instance of the main Plugin class.
 *
 * @return JB_Webdev_Image_Format_Converter\Plugin
 */
function webpavop(): JB_Webdev_Image_Format_Converter\Plugin
{
	return JB_Webdev_Image_Format_Converter\Plugin::get_instance();
}

// Bootstrap the plugin after all plugins are loaded so dependencies are available.
add_action('plugins_loaded', static function (): void {
	webpavop()->init();
});

// Translations are auto-loaded by WordPress.org for hosted plugins since 4.6 —
// load_plugin_textdomain() is unnecessary and discouraged for this slug.

/**
 * Runs on plugin activation.
 *
 * Sets the initial DB version and defaults so that fresh installs always have
 * a known schema state, regardless of whether Settings has been saved.
 *
 * @return void
 */
function webpavop_activate(): void
{
	$is_fresh_install = false === get_option(\JB_Webdev_Image_Format_Converter\Settings::OPTION_KEY)
		&& false === get_option('webpavop_db_version');

	// Store defaults as the initial stored settings so upgrades can diff.
	$defaults = \JB_Webdev_Image_Format_Converter\Settings::defaults();
	add_option(\JB_Webdev_Image_Format_Converter\Settings::OPTION_KEY, $defaults);

	// Only stamp the DB version on a genuinely fresh install so a deactivate →
	// upgrade → reactivate cycle still runs pending admin_init migrations.
	if ($is_fresh_install) {
		add_option('webpavop_db_version', WEBPAVOP_DB_VERSION);
	}
}
register_activation_hook(WEBPAVOP_PLUGIN_FILE, 'webpavop_activate');

/**
 * Runs on plugin deactivation.
 *
 * @return void
 */
function webpavop_deactivate(): void
{
	// Clear any deferred conversion events so they don't fire after deactivation.
	wp_clear_scheduled_hook(\JB_Webdev_Image_Format_Converter\Plugin::CRON_HOOK);
}
register_deactivation_hook(WEBPAVOP_PLUGIN_FILE, 'webpavop_deactivate');

/**
 * Handles database upgrades when the stored schema version differs from the
 * current code's expected version.
 *
 * @return void
 */
add_action('admin_init', static function (): void {
	$installed_version = get_option('webpavop_db_version');
	if (WEBPAVOP_DB_VERSION === $installed_version) {
		return;
	}

	// 1.0.1: cached "space saved" values summed WebP + AVIF savings per file,
	// overstating savings. Drop the cache; it is recomputed lazily on next read.
	if (version_compare((string) $installed_version, '1.0.1', '<')) {
		delete_post_meta_by_key('_webpavop_size_saved');
		\JB_Webdev_Image_Format_Converter\webpavop_seed_avif_attempts();
		\JB_Webdev_Image_Format_Converter\webpavop_invalidate_stats_cache();
	}

	update_option('webpavop_db_version', WEBPAVOP_DB_VERSION);
});
