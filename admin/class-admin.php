<?php
/**
 * Admin class — registers the admin menu page and enqueues admin assets.
 *
 * Responsible only for admin-side integration: menu, asset enqueueing,
 * and passing config to JavaScript. No business logic here.
 *
 * @package JB_Webdev_Image_Format_Converter
 */

declare(strict_types=1);

namespace JB_Webdev_Image_Format_Converter\Admin;

use JB_Webdev_Image_Format_Converter\Settings;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Admin
 *
 * Manages the WordPress admin integration: options page menu, asset
 * enqueueing, and JavaScript configuration data.
 */
class Admin {

	/**
	 * The admin page slug used to identify this plugin's settings page.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'webpavop-settings';

	/**
	 * The hook suffix returned by add_management_page (set during menu registration).
	 *
	 * @var string|null
	 */
	private ?string $hook_suffix = null;

	/**
	 * Registers all admin hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( WEBPAVOP_PLUGIN_FILE ), [ $this, 'add_plugin_action_links' ] );
	}

	/**
	 * Registers the management page under the Tools menu.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		$this->hook_suffix = add_management_page(
			esc_html__( 'JBWEBDEV Image Format Converter', 'jbwebdev-image-format-converter' ),
			esc_html__( 'Format Converter', 'jbwebdev-image-format-converter' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_settings_page' ]
		) ?: null;
	}

	/**
	 * Enqueues CSS and JS assets only on this plugin's settings page.
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( $this->hook_suffix !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'webpavop-admin',
			WEBPAVOP_PLUGIN_URL . 'admin/assets/admin.css',
			[],
			WEBPAVOP_VERSION
		);

		wp_enqueue_script(
			'webpavop-admin',
			WEBPAVOP_PLUGIN_URL . 'admin/assets/admin.js',
			[ 'jquery' ],
			WEBPAVOP_VERSION,
			true // Load in footer.
		);

		// Pass PHP config to the JS script using wp_add_inline_script (never echo inline JS).
		$config = [
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'webpavop_bulk_nonce' ),
			'batchSize' => (int) Settings::get( 'batch_size' ),
			'i18n'      => [
				'starting'      => __( 'Starting bulk conversion…', 'jbwebdev-image-format-converter' ),
				'processing'    => __( 'Processing batch…', 'jbwebdev-image-format-converter' ),
				'resumed'       => __( 'Resumed bulk conversion after page reload.', 'jbwebdev-image-format-converter' ),
				/* translators: %s: Time the bulk conversion was resumed at, substituted client-side in admin.js. */
				'resumedAt'     => __( 'Resumed bulk conversion after page reload at %s.', 'jbwebdev-image-format-converter' ),
				'complete'      => __( 'Bulk conversion complete!', 'jbwebdev-image-format-converter' ),
				'stopped'       => __( 'Conversion stopped.', 'jbwebdev-image-format-converter' ),
				'error'         => __( 'An error occurred. Please try again.', 'jbwebdev-image-format-converter' ),
				'stopping'      => __( 'Stopping after current batch…', 'jbwebdev-image-format-converter' ),
				'reset'         => __( 'Bulk conversion state reset.', 'jbwebdev-image-format-converter' ),
				'resetting'     => __( 'Resetting bulk lock…', 'jbwebdev-image-format-converter' ),
				'converted'     => __( 'Converted', 'jbwebdev-image-format-converter' ),
				'skipped'       => __( 'Skipped', 'jbwebdev-image-format-converter' ),
				'failed'        => __( 'Failed', 'jbwebdev-image-format-converter' ),
				'copied'        => __( 'Copied!', 'jbwebdev-image-format-converter' ),
			],
		];

		wp_add_inline_script(
			'webpavop-admin',
			'const webpavopConfig = ' . wp_json_encode( $config ) . ';',
			'before'
		);
	}

	/**
	 * Renders the settings page by including the view template.
	 *
	 * Capability check is handled by WordPress via add_management_page.
	 *
	 * @return void
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		require_once WEBPAVOP_PLUGIN_DIR . 'admin/views/settings-page.php';
	}

	/**
	 * Adds a settings link to the plugin actions list on the plugins page.
	 *
	 * @param string[] $links An array of plugin action links.
	 * @return string[]
	 */
	public function add_plugin_action_links( array $links ): array {
		$settings_link = '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'jbwebdev-image-format-converter' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}
}
