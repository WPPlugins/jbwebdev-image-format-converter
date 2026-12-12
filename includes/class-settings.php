<?php
/**
 * Settings class — registers, retrieves, and sanitizes all plugin options.
 *
 * All option access throughout the plugin must go through Settings::get()
 * to maintain a single source of truth.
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
 * Class Settings
 *
 * Handles the WordPress Settings API registration and option retrieval.
 */
class Settings {

	/**
	 * The single option key used to store all plugin settings as an array.
	 *
	 * @var string
	 */
	const OPTION_KEY = 'webpavop_settings';

	/**
	 * Settings section ID for the main plugin settings.
	 *
	 * @var string
	 */
	const SECTION_GENERAL = 'webpavop_section_general';

	/**
	 * Settings section ID for per-format conversion rules.
	 *
	 * @var string
	 */
	const SECTION_FORMATS = 'webpavop_section_formats';

	/**
	 * Settings section ID for safety/cleanup behavior.
	 *
	 * @var string
	 */
	const SECTION_SAFETY = 'webpavop_section_safety';

	/**
	 * Settings section ID for advanced/performance options.
	 *
	 * @var string
	 */
	const SECTION_ADVANCED = 'webpavop_section_advanced';

	/**
	 * Settings section ID for AVIF generation options.
	 *
	 * @var string
	 */
	const SECTION_AVIF = 'webpavop_section_avif';

	/**
	 * Default values for all plugin settings.
	 *
	 * @var array<string, mixed>
	 */
	private const DEFAULTS = [
		'quality'            => 82,
		'keep_originals'     => true,
		'auto_convert'       => true,
		'backup_folder'      => 'webp-originals',
		'rewrite_enabled'    => true,
		'convert_jpeg'       => true,
		'convert_png'        => true,
		'convert_gif'        => true,
		'convert_bmp'        => true,
		'lossless_png'       => false,
		'skip_if_larger'     => true,
		'cleanup_on_delete'  => true,
		'cdn_url'            => '',
		'batch_size'         => 10,
		'avif_enabled'       => false,
		'avif_quality'       => 60,
	];

	/**
	 * Returns the default values for all plugin settings.
	 *
	 * @return array<string, mixed> Associative array of setting key => default value.
	 */
	public static function defaults(): array {
		return self::DEFAULTS;
	}

	/**
	 * Retrieves a single setting value by key.
	 *
	 * Falls back to the default if the key is not set.
	 *
	 * @param string $key The setting key to retrieve.
	 * @return mixed The setting value.
	 */
	public static function get( string $key ): mixed {
		$stored = get_option( self::OPTION_KEY, [] );

		if ( is_array( $stored ) && array_key_exists( $key, $stored ) ) {
			return $stored[ $key ];
		}

		return self::DEFAULTS[ $key ] ?? null;
	}

	/**
	 * Returns all settings, merged with defaults to ensure completeness.
	 *
	 * @return array<string, mixed> All settings with defaults applied.
	 */
	public static function get_all(): array {
		$stored = get_option( self::OPTION_KEY, [] );

		if ( ! is_array( $stored ) ) {
			$stored = [];
		}

		return array_merge( self::DEFAULTS, $stored );
	}

	/**
	 * Registers all plugin settings with the WordPress Settings API.
	 *
	 * Should be called on the `admin_init` hook.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( is_admin() ) {
			add_action( 'admin_init', [ $this, 'register_settings' ] );
		}
		// Pending counts depend on settings (e.g. AVIF backfill); don't serve stale cache after a save.
		add_action( 'update_option_' . self::OPTION_KEY, __NAMESPACE__ . '\\webpavop_invalidate_stats_cache' );
		// A site's first save goes through add_option() instead.
		add_action( 'add_option_' . self::OPTION_KEY, __NAMESPACE__ . '\\webpavop_invalidate_stats_cache' );
	}

	/**
	 * Registers the single settings group with its fields and sanitization.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			'webpavop_settings_group',
			self::OPTION_KEY,
			[
				'sanitize_callback' => [ $this, 'sanitize' ],
				'default'           => self::defaults(),
			]
		);

		add_settings_section(
			self::SECTION_GENERAL,
			esc_html__( 'General Settings', 'jbwebdev-image-format-converter' ),
			[ $this, 'render_section_description' ],
			'webpavop_settings_page'
		);

		add_settings_section(
			self::SECTION_FORMATS,
			esc_html__( 'Format Rules', 'jbwebdev-image-format-converter' ),
			[ $this, 'render_formats_section_description' ],
			'webpavop_settings_page'
		);

		add_settings_section(
			self::SECTION_SAFETY,
			esc_html__( 'Safety & Cleanup', 'jbwebdev-image-format-converter' ),
			[ $this, 'render_safety_section_description' ],
			'webpavop_settings_page'
		);

		add_settings_section(
			self::SECTION_ADVANCED,
			esc_html__( 'Advanced', 'jbwebdev-image-format-converter' ),
			[ $this, 'render_advanced_section_description' ],
			'webpavop_settings_page'
		);

		add_settings_section(
			self::SECTION_AVIF,
			esc_html__( 'AVIF Support', 'jbwebdev-image-format-converter' ),
			[ $this, 'render_avif_section_description' ],
			'webpavop_settings_page'
		);

		$this->add_settings_fields();
	}

	/**
	 * Renders the description text for the general settings section.
	 *
	 * @return void
	 */
	public function render_section_description(): void {
		echo '<p>' . esc_html__( 'Configure how JBWEBDEV Image Format Converter converts and serves your images.', 'jbwebdev-image-format-converter' ) . '</p>';
	}

	/**
	 * Renders the description text for the format rules section.
	 *
	 * @return void
	 */
	public function render_formats_section_description(): void {
		echo '<p>' . esc_html__( 'Choose which source formats get converted and how PNGs are encoded.', 'jbwebdev-image-format-converter' ) . '</p>';
	}

	/**
	 * Renders the description text for the safety & cleanup section.
	 *
	 * @return void
	 */
	public function render_safety_section_description(): void {
		echo '<p>' . esc_html__( 'Guard rails that prevent wasted disk space and orphaned files.', 'jbwebdev-image-format-converter' ) . '</p>';
	}

	/**
	 * Renders the description text for the advanced section.
	 *
	 * @return void
	 */
	public function render_advanced_section_description(): void {
		echo '<p>' . esc_html__( 'CDN and performance tuning options.', 'jbwebdev-image-format-converter' ) . '</p>';
	}

	/**
	 * Renders the description text for the AVIF support section.
	 *
	 * @return void
	 */
	public function render_avif_section_description(): void {
		echo '<p>' . esc_html__( 'Generate AVIF files alongside WebP for even better compression. Requires PHP 8.1+ with GD 2.3.2+, or ImageMagick 7.0.25+ compiled with libheif.', 'jbwebdev-image-format-converter' ) . '</p>';
	}

	/**
	 * Registers all individual settings fields.
	 *
	 * Checkbox and number fields share one renderer each; their per-field
	 * strings travel through add_settings_field()'s $args.
	 *
	 * @return void
	 */
	private function add_settings_fields(): void {
		$checkbox = [ $this, 'render_checkbox_field' ];
		$number   = [ $this, 'render_number_field' ];

		$fields = [
			[
				'id'       => 'webpavop_quality',
				'title'    => __( 'WebP Quality', 'jbwebdev-image-format-converter' ),
				'callback' => $number,
				'section'  => self::SECTION_GENERAL,
				'args'     => [
					'key'         => 'quality',
					'max'         => 100,
					'description' => __( 'WebP compression quality (1–100). Default: 82. Higher values = larger files with better quality.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_keep_originals',
				'title'    => __( 'Backup Original Files', 'jbwebdev-image-format-converter' ),
				'callback' => $checkbox,
				'section'  => self::SECTION_GENERAL,
				'args'     => [
					'key'         => 'keep_originals',
					'label'       => __( 'Back up original files to a separate sub-folder', 'jbwebdev-image-format-converter' ),
					'description' => __( 'When enabled, a duplicate copy of each original JPEG/PNG/GIF/BMP is preserved in the backup folder before WebP conversion. Note: The primary original files are always kept in the main uploads folder to support browsers without WebP support.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_auto_convert',
				'title'    => __( 'Auto-Convert on Upload', 'jbwebdev-image-format-converter' ),
				'callback' => $checkbox,
				'section'  => self::SECTION_GENERAL,
				'args'     => [
					'key'         => 'auto_convert',
					'label'       => __( 'Automatically convert images when uploaded', 'jbwebdev-image-format-converter' ),
					'description' => __( 'When enabled, every new image upload is automatically converted to WebP.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_backup_folder',
				'title'    => __( 'Backup Folder Name', 'jbwebdev-image-format-converter' ),
				'callback' => [ $this, 'render_backup_folder_field' ],
				'section'  => self::SECTION_GENERAL,
			],
			[
				'id'       => 'webpavop_rewrite_enabled',
				'title'    => __( 'Enable URL Rewriting', 'jbwebdev-image-format-converter' ),
				'callback' => $checkbox,
				'section'  => self::SECTION_GENERAL,
				'args'     => [
					'key'         => 'rewrite_enabled',
					'label'       => __( 'Serve WebP to browsers that support it', 'jbwebdev-image-format-converter' ),
					'description' => __( 'Rewrites image URLs in HTML output so WebP-capable browsers receive .webp files automatically.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_convert_formats',
				'title'    => __( 'Formats to Convert', 'jbwebdev-image-format-converter' ),
				'callback' => [ $this, 'render_convert_formats_field' ],
				'section'  => self::SECTION_FORMATS,
			],
			[
				'id'       => 'webpavop_lossless_png',
				'title'    => __( 'Lossless PNG Encoding', 'jbwebdev-image-format-converter' ),
				'callback' => $checkbox,
				'section'  => self::SECTION_FORMATS,
				'args'     => [
					'key'         => 'lossless_png',
					'label'       => __( 'Encode PNGs as lossless WebP instead of using the quality setting', 'jbwebdev-image-format-converter' ),
					'description' => __( 'Recommended for flat-color images (logos, icons, screenshots), where lossless WebP is often both smaller and sharper than lossy. Only applies to PNG sources.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_skip_if_larger',
				'title'    => __( 'Skip if WebP is Larger', 'jbwebdev-image-format-converter' ),
				'callback' => $checkbox,
				'section'  => self::SECTION_SAFETY,
				'args'     => [
					'key'         => 'skip_if_larger',
					'label'       => __( 'Discard the WebP file if it is not smaller than the original', 'jbwebdev-image-format-converter' ),
					'description' => __( 'Some already-optimized or very small images produce a larger WebP file. When enabled, those conversions are skipped and the original is served instead.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_cleanup_on_delete',
				'title'    => __( 'Clean Up on Delete', 'jbwebdev-image-format-converter' ),
				'callback' => $checkbox,
				'section'  => self::SECTION_SAFETY,
				'args'     => [
					'key'         => 'cleanup_on_delete',
					'label'       => __( 'Delete WebP and backup files when the original attachment is deleted', 'jbwebdev-image-format-converter' ),
					'description' => __( 'When disabled, converted WebP files and backups are left on disk after an attachment is removed from the Media Library.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_cdn_url',
				'title'    => __( 'CDN Base URL', 'jbwebdev-image-format-converter' ),
				'callback' => [ $this, 'render_cdn_url_field' ],
				'section'  => self::SECTION_ADVANCED,
			],
			[
				'id'       => 'webpavop_batch_size',
				'title'    => __( 'Bulk Conversion Batch Size', 'jbwebdev-image-format-converter' ),
				'callback' => $number,
				'section'  => self::SECTION_ADVANCED,
				'args'     => [
					'key'         => 'batch_size',
					'max'         => 50,
					'description' => __( 'Number of images processed per AJAX batch during bulk conversion (1–50). Default: 10. Lower this on slow or resource-limited hosting to avoid timeouts.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_avif_enabled',
				'title'    => __( 'Generate AVIF Files', 'jbwebdev-image-format-converter' ),
				'callback' => $checkbox,
				'section'  => self::SECTION_AVIF,
				'args'     => [
					'key'         => 'avif_enabled',
					'label'       => __( 'Generate AVIF files in addition to WebP', 'jbwebdev-image-format-converter' ),
					'description' => __( 'Requires PHP 8.1+ with GD 2.3.2+, or ImageMagick 7.0.25+ with libheif. AVIF offers better compression than WebP but encoding is slower — test on your host before enabling in production.', 'jbwebdev-image-format-converter' ),
				],
			],
			[
				'id'       => 'webpavop_avif_quality',
				'title'    => __( 'AVIF Quality', 'jbwebdev-image-format-converter' ),
				'callback' => $number,
				'section'  => self::SECTION_AVIF,
				'args'     => [
					'key'         => 'avif_quality',
					'max'         => 100,
					'description' => __( 'AVIF compression quality (1–100). Default: 60. AVIF compresses more efficiently than WebP, so lower values still produce excellent quality.', 'jbwebdev-image-format-converter' ),
				],
			],
		];

		foreach ( $fields as $field ) {
			add_settings_field(
				$field['id'],
				$field['title'],
				$field['callback'],
				'webpavop_settings_page',
				$field['section'],
				$field['args'] ?? []
			);
		}
	}

	/**
	 * Renders a single on/off checkbox field.
	 *
	 * @param array{key: string, label: string, description: string} $args Setting key plus its label and help text.
	 * @return void
	 */
	public function render_checkbox_field( array $args ): void {
		printf(
			'<label><input type="checkbox" id="webpavop_%1$s" name="%2$s[%1$s]" value="1" %3$s /> %4$s</label>
			<p class="description">%5$s</p>',
			esc_attr( $args['key'] ),
			esc_attr( self::OPTION_KEY ),
			checked( (bool) self::get( $args['key'] ), true, false ),
			esc_html( $args['label'] ),
			esc_html( $args['description'] )
		);
	}

	/**
	 * Renders a number input field with a 1–max range.
	 *
	 * @param array{key: string, max: int, description: string} $args Setting key, upper bound and help text.
	 * @return void
	 */
	public function render_number_field( array $args ): void {
		printf(
			'<input type="number" id="webpavop_%1$s" name="%2$s[%1$s]" value="%3$d" min="1" max="%4$d" class="small-text" />
			<p class="description">%5$s</p>',
			esc_attr( $args['key'] ),
			esc_attr( self::OPTION_KEY ),
			absint( self::get( $args['key'] ) ),
			absint( $args['max'] ),
			esc_html( $args['description'] )
		);
	}

	/**
	 * Renders the backup folder name input field.
	 *
	 * @return void
	 */
	public function render_backup_folder_field(): void {
		$value = sanitize_text_field( (string) self::get( 'backup_folder' ) );
		printf(
			'<input type="text" id="webpavop_backup_folder" name="%s[backup_folder]" value="%s" class="regular-text" />
			<p class="description">%s</p>',
			esc_attr( self::OPTION_KEY ),
			esc_attr( $value ),
			esc_html__( 'Sub-folder name within the uploads directory where original files are backed up. Default: webp-originals', 'jbwebdev-image-format-converter' )
		);
	}

	/**
	 * Renders the per-format conversion checkboxes (JPEG/PNG/GIF/BMP).
	 *
	 * @return void
	 */
	public function render_convert_formats_field(): void {
		$formats = [
			'convert_jpeg' => __( 'JPEG', 'jbwebdev-image-format-converter' ),
			'convert_png'  => __( 'PNG', 'jbwebdev-image-format-converter' ),
			'convert_gif'  => __( 'GIF', 'jbwebdev-image-format-converter' ),
			'convert_bmp'  => __( 'BMP', 'jbwebdev-image-format-converter' ),
		];

		foreach ( $formats as $key => $label ) {
			printf(
				'<label style="margin-right: 1em;"><input type="checkbox" name="%s[%s]" value="1" %s /> %s</label>',
				esc_attr( self::OPTION_KEY ),
				esc_attr( $key ),
				checked( (bool) self::get( $key ), true, false ),
				esc_html( $label )
			);
		}

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Uncheck a format to leave it untouched by both auto-convert and bulk conversion — useful for excluding logos/icons that look worse after lossy conversion.', 'jbwebdev-image-format-converter' )
		);
	}

	/**
	 * Renders the CDN base URL field.
	 *
	 * @return void
	 */
	public function render_cdn_url_field(): void {
		$value = (string) self::get( 'cdn_url' );
		printf(
			'<input type="url" id="webpavop_cdn_url" name="%s[cdn_url]" value="%s" class="regular-text" placeholder="https://cdn.example.com/wp-content/uploads" />
			<p class="description">%s</p>',
			esc_attr( self::OPTION_KEY ),
			esc_attr( $value ),
			esc_html__( 'If your media is served from a CDN or offload service that mirrors the uploads folder structure, enter its base URL here so WebP rewriting still matches those URLs. Leave blank if images are served directly from this site.', 'jbwebdev-image-format-converter' )
		);
	}

	/**
	 * Sanitizes the incoming settings array before it is saved to the database.
	 *
	 * @param mixed $input Raw input from the settings form.
	 * @return array<string, mixed> Sanitized settings array.
	 */
	public function sanitize( mixed $input ): array {
		$defaults  = self::defaults();
		$sanitized = [];

		if ( ! is_array( $input ) ) {
			return $defaults;
		}

		// Quality: integer clamped to 1–100.
		$sanitized['quality'] = isset( $input['quality'] )
			? max( 1, min( 100, (int) $input['quality'] ) )
			: $defaults['quality'];

		// Boolean toggles — checkbox presence means true.
		$sanitized['keep_originals']    = ! empty( $input['keep_originals'] );
		$sanitized['auto_convert']      = ! empty( $input['auto_convert'] );
		$sanitized['rewrite_enabled']   = ! empty( $input['rewrite_enabled'] );
		$sanitized['convert_jpeg']      = ! empty( $input['convert_jpeg'] );
		$sanitized['convert_png']       = ! empty( $input['convert_png'] );
		$sanitized['convert_gif']       = ! empty( $input['convert_gif'] );
		$sanitized['convert_bmp']       = ! empty( $input['convert_bmp'] );
		$sanitized['lossless_png']      = ! empty( $input['lossless_png'] );
		$sanitized['skip_if_larger']    = ! empty( $input['skip_if_larger'] );
		$sanitized['cleanup_on_delete'] = ! empty( $input['cleanup_on_delete'] );

		// Backup folder: single path segment, alphanumeric + dash only.
		$backup_folder = isset( $input['backup_folder'] ) ? (string) $input['backup_folder'] : '';
		$sanitized['backup_folder'] = preg_match( '/^[A-Za-z0-9-]+$/', $backup_folder )
			? $backup_folder
			: $defaults['backup_folder'];

		// CDN base URL: optional, validated as a URL. Empty disables CDN aliasing.
		$sanitized['cdn_url'] = isset( $input['cdn_url'] )
			? esc_url_raw( trim( (string) $input['cdn_url'] ) )
			: $defaults['cdn_url'];

		// Batch size: integer clamped to 1–50.
		$sanitized['batch_size'] = isset( $input['batch_size'] )
			? max( 1, min( 50, (int) $input['batch_size'] ) )
			: $defaults['batch_size'];

		// AVIF generation toggle.
		$sanitized['avif_enabled'] = ! empty( $input['avif_enabled'] );

		// AVIF quality: integer clamped to 1–100.
		$sanitized['avif_quality'] = isset( $input['avif_quality'] )
			? max( 1, min( 100, (int) $input['avif_quality'] ) )
			: $defaults['avif_quality'];

		return $sanitized;
	}
}
