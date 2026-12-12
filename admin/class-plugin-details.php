<?php
/**
 * Plugin_Details class — the "View details" link and dialog on the Plugins screen.
 *
 * Core only renders "View details" for plugins WordPress.org knows about, and
 * fills the dialog from api.wordpress.org. Until this plugin is listed there,
 * this class adds the same link and answers core's `plugins_api` request for
 * this plugin's own slug from the bundled readme.txt and plugin header, so the
 * dialog works without any external request.
 *
 * @package JB_Webdev_Image_Format_Converter
 */

declare(strict_types=1);

namespace JB_Webdev_Image_Format_Converter\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Plugin_Details
 *
 * Once WordPress.org lists the plugin, core's update check records it in the
 * `update_plugins` site transient. From then on core adds its own "View details"
 * link and this class steps aside entirely: the row-meta filter sees the `slug`
 * core merged in, and the `plugins_api` filter returns core's result untouched so
 * the dialog shows WordPress.org's data. Updates never depend on this class — core
 * takes the update package from that transient, which this class only reads.
 */
class Plugin_Details {

	/**
	 * The plugin's WordPress.org slug (also its folder name and text domain).
	 *
	 * @var string
	 */
	const SLUG = 'jbwebdev-image-format-converter';

	/**
	 * Readme sections shown in the dialog, keyed by the readme heading (lowercase)
	 * and mapped to the section keys core's dialog knows.
	 *
	 * @var array<string, string>
	 */
	const SECTIONS = [
		'description'                => 'description',
		'installation'               => 'installation',
		'frequently asked questions' => 'faq',
		'changelog'                  => 'changelog',
	];

	/**
	 * Registers the row-meta filter, and the plugins_api filter only for the dialog request.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_filter( 'plugin_row_meta', [ $this, 'add_view_details_link' ], 10, 3 );
		// Core renders the dialog on this action at priority 10 and exits, so the local
		// answer exists only there: install, update, AJAX and WP-CLI flows never see it.
		add_action( 'install_plugins_pre_plugin-information', [ $this, 'add_plugins_api_filter' ], 9 );
	}

	/**
	 * Hooks the plugins_api filter for the plugin-information dialog request.
	 *
	 * @return void
	 */
	public function add_plugins_api_filter(): void {
		add_filter( 'plugins_api', [ $this, 'filter_plugins_api' ], 10, 3 );
	}

	/**
	 * Adds a "View details" link to this plugin's row on the Plugins screen,
	 * rendered exactly like core's own (Thickbox is already loaded by plugins.php).
	 *
	 * Core shows either "View details" or "Visit plugin site", never both, so the
	 * link takes the site link's place; the dialog still links the homepage.
	 *
	 * Untyped parameters: another plugin's filter may hand over a non-array, and a
	 * TypeError here would take down the whole Plugins screen.
	 *
	 * @param string[]|mixed             $plugin_meta Row meta links.
	 * @param string|mixed               $plugin_file Plugin basename of the row.
	 * @param array<string, mixed>|mixed $plugin_data Plugin data, including `slug` when WordPress.org knows the plugin.
	 * @return string[]|mixed
	 */
	public function add_view_details_link( $plugin_meta, $plugin_file, $plugin_data ) {
		// Core already rendered its own link when it has a slug; plugin-install.php needs install_plugins.
		if ( ! is_array( $plugin_meta ) || ! is_array( $plugin_data )
			|| plugin_basename( WEBPAVOP_PLUGIN_FILE ) !== $plugin_file
			|| isset( $plugin_data['slug'] )
			|| ! current_user_can( 'install_plugins' )
		) {
			return $plugin_meta;
		}

		$plugin_name = isset( $plugin_data['Name'] ) ? (string) $plugin_data['Name'] : '';

		$details_link = sprintf(
			'<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
			esc_url(
				network_admin_url(
					'plugin-install.php?tab=plugin-information&plugin=' . self::SLUG .
					'&TB_iframe=true&width=600&height=550'
				)
			),
			/* translators: %s: Plugin name. */
			esc_attr( sprintf( __( 'More information about %s', 'jbwebdev-image-format-converter' ), $plugin_name ) ),
			esc_attr( $plugin_name ),
			esc_html__( 'View details', 'jbwebdev-image-format-converter' )
		);

		// Core's site link is exactly '<a href="{PluginURI}" aria-label=...'; the author byline starts with "By ".
		$site_link = empty( $plugin_data['PluginURI'] ) ? '' : '<a href="' . esc_url( (string) $plugin_data['PluginURI'] ) . '" aria-label=';
		foreach ( $plugin_meta as $i => $meta ) {
			if ( '' !== $site_link && is_string( $meta ) && str_starts_with( $meta, $site_link ) ) {
				$plugin_meta[ $i ] = $details_link;
				return $plugin_meta;
			}
		}

		$plugin_meta[] = $details_link;
		return $plugin_meta;
	}

	/**
	 * Answers core's plugin_information request for this plugin from local files.
	 *
	 * Any other action or slug, an earlier filter's answer, or a plugin WordPress.org
	 * already lists is passed through untouched. The response has no download_link,
	 * so the dialog shows no Install/Update button.
	 *
	 * @param false|object|array<mixed> $result Result so far (false = let core query WordPress.org).
	 * @param string                    $action Requested API action.
	 * @param object|mixed              $args   Request arguments.
	 * @return false|object|array<mixed>
	 */
	public function filter_plugins_api( $result, $action, $args ) {
		if ( false !== $result
			|| 'plugin_information' !== $action
			|| ! is_object( $args )
			|| ! isset( $args->slug )
			|| self::SLUG !== $args->slug
			|| $this->is_listed_on_wporg()
		) {
			return $result;
		}

		return $this->build_plugin_information();
	}

	/**
	 * Whether WordPress.org's update check returned this plugin (read-only).
	 *
	 * @return bool
	 */
	private function is_listed_on_wporg(): bool {
		$updates = get_site_transient( 'update_plugins' );
		$file    = plugin_basename( WEBPAVOP_PLUGIN_FILE );

		return is_object( $updates )
			&& ( isset( $updates->response[ $file ] ) || isset( $updates->no_update[ $file ] ) );
	}

	/**
	 * Builds the plugins_api response object from the plugin header and readme.txt.
	 *
	 * @return object
	 */
	private function build_plugin_information(): object {
		$header = get_file_data(
			WEBPAVOP_PLUGIN_FILE,
			[
				'Name'        => 'Plugin Name',
				'PluginURI'   => 'Plugin URI',
				'Author'      => 'Author',
				'AuthorURI'   => 'Author URI',
				'RequiresWP'  => 'Requires at least',
				'RequiresPHP' => 'Requires PHP',
			]
		);

		$readme_path = WEBPAVOP_PLUGIN_DIR . 'readme.txt';
		$readme      = is_readable( $readme_path ) ? self::parse_readme( (string) file_get_contents( $readme_path ) ) : [ 'headers' => [], 'sections' => [] ];

		// WordPress.org reports "Tested up to: 7.1" as the newest 7.1.x release; do the same so
		// core doesn't flag the plugin as untested on 7.1.4.
		$tested     = $readme['headers']['tested up to'] ?? '';
		$wp_version = (string) get_bloginfo( 'version' );
		if ( preg_match( '/^\d+\.\d+$/', $tested ) && str_starts_with( $wp_version, $tested . '.' ) ) {
			$tested = $wp_version;
		}

		$author = esc_html( $header['Author'] );
		if ( '' !== $header['AuthorURI'] ) {
			$author = sprintf( '<a href="%s">%s</a>', esc_url( $header['AuthorURI'] ), $author );
		}

		return (object) [
			// Core echoes `name` without escaping; everything here is escaped first.
			'name'         => esc_html( $header['Name'] ),
			'slug'         => self::SLUG,
			'version'      => esc_html( WEBPAVOP_VERSION ),
			'author'       => $author,
			'homepage'     => esc_url_raw( $header['PluginURI'] ),
			'requires'     => esc_html( $header['RequiresWP'] ),
			'requires_php' => esc_html( $header['RequiresPHP'] ),
			'tested'       => esc_html( $tested ),
			'sections'     => $readme['sections'],
			// Not listed on WordPress.org yet: hides core's "WordPress.org Plugin Page" link.
			'external'     => true,
		];
	}

	/**
	 * Parses readme.txt into its header fields and the dialog's sections as safe HTML.
	 *
	 * @param string $readme Raw readme.txt contents.
	 * @return array{headers: array<string, string>, sections: array<string, string>}
	 */
	public static function parse_readme( string $readme ): array {
		$headers  = [];
		$bodies   = [];
		$current  = null;
		$in_intro = true;

		foreach ( preg_split( '/\R/', $readme ) ?: [] as $line ) {
			if ( preg_match( '/^==\s*(.+?)\s*==\s*$/', $line, $m ) && ! str_starts_with( $line, '===' ) ) {
				$in_intro = false;
				$title    = strtolower( $m[1] );
				$current  = self::SECTIONS[ $title ] ?? null;
				if ( null !== $current ) {
					$bodies[ $current ] = [];
				}
				continue;
			}

			if ( $in_intro ) {
				// Header fields end at the first blank line after them; the short description follows.
				if ( preg_match( '/^([A-Za-z ]+):\s*(.+?)\s*$/', $line, $m ) ) {
					$headers[ strtolower( $m[1] ) ] = $m[2];
				} elseif ( '' === trim( $line ) && [] !== $headers ) {
					$in_intro = false;
				}
				continue;
			}

			if ( null !== $current ) {
				$bodies[ $current ][] = $line;
			}
		}

		$sections = [];
		foreach ( $bodies as $key => $lines ) {
			$sections[ $key ] = wp_kses_post( self::to_html( $lines ) );
		}

		return [
			'headers'  => $headers,
			'sections' => $sections,
		];
	}

	/**
	 * Converts readme section lines (headings, lists, paragraphs) to HTML.
	 *
	 * @param string[] $lines Section lines.
	 * @return string
	 */
	private static function to_html( array $lines ): string {
		$html  = '';
		$block = null; // 'p', 'ul' or 'ol'.
		$items = [];

		$flush = static function () use ( &$html, &$block, &$items ): void {
			if ( 'p' === $block ) {
				$html .= '<p>' . implode( ' ', $items ) . "</p>\n";
			} elseif ( null !== $block ) {
				$html .= "<{$block}>\n<li>" . implode( "</li>\n<li>", $items ) . "</li>\n</{$block}>\n";
			}
			$block = null;
			$items = [];
		};

		foreach ( $lines as $raw ) {
			$line = trim( $raw );

			if ( '' !== $line && ( 'ul' === $block || 'ol' === $block ) && preg_match( '/^\s/', $raw ) ) {
				// Indented line under a list item continues that item.
				$items[ count( $items ) - 1 ] .= ' ' . self::inline( $line );
			} elseif ( '' === $line ) {
				$flush();
			} elseif ( preg_match( '/^=\s*(.+?)\s*=$/', $line, $m ) ) {
				$flush();
				$html .= '<h4>' . self::inline( $m[1] ) . "</h4>\n";
			} elseif ( preg_match( '/^(?:([*-])|\d+\.)\s+(.+)$/', $line, $m ) ) {
				$type = '' !== $m[1] ? 'ul' : 'ol';
				if ( $type !== $block ) {
					$flush();
					$block = $type;
				}
				$items[] = self::inline( $m[2] );
			} else {
				if ( 'p' !== $block ) {
					$flush();
					$block = 'p';
				}
				$items[] = self::inline( $line );
			}
		}
		$flush();

		return $html;
	}

	/**
	 * Escapes one line of readme text, then applies `code`, **bold** and http(s) [links](url).
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function inline( string $text ): string {
		$html = '';

		// Odd parts are `code` spans: their contents stay literal (no bold or links).
		foreach ( preg_split( '/`([^`]+)`/', esc_html( $text ), -1, PREG_SPLIT_DELIM_CAPTURE ) ?: [] as $i => $part ) {
			if ( 1 === $i % 2 ) {
				$html .= '<code>' . $part . '</code>';
				continue;
			}
			$part  = (string) preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $part );
			$html .= (string) preg_replace_callback(
				'/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/',
				static fn( array $m ): string => '<a href="' . esc_url( html_entity_decode( $m[2], ENT_QUOTES ) ) . '">' . $m[1] . '</a>',
				$part
			);
		}

		return $html;
	}
}
