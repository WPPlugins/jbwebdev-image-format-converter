<?php
/**
 * Rewriter class — serves WebP/AVIF images to supporting browsers.
 *
 * Two delivery strategies:
 *   1. WordPress 6.9+ template enhancement output buffer HTML rewriting (enabled by default when rewrite is on).
 *   2. .htaccess / Nginx snippet generation for server-level serving (preferred).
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
 * Class Rewriter
 *
 * Intercepts HTML output and rewrites image URLs to .webp equivalents
 * for browsers that advertise WebP support in their Accept header.
 * Also generates server config snippets for Apache/Nginx.
 */
class Rewriter {

	/**
	 * Maximum directory entries scanned per uploads directory during a single
	 * request's variant indexing pass, bounding filesystem work on huge flat dirs.
	 *
	 * @var int
	 */
	private const MAX_DIR_SCAN_ENTRIES = 10000;

	/**
	 * Matches `srcset="..."` or `srcset='...'` without per-character lookaheads.
	 *
	 * Group 1: attribute prefix (`srcset=`).
	 * Group 2/3: double-quote delimiter and value.
	 * Group 4/5: single-quote delimiter and value.
	 *
	 * @var string
	 */
	private const SRCSET_ATTR_PATTERN = '/(\bsrcset\s*=\s*)(?:(")([^"]*)"|(\')([^\']*)\')/is';

	/**
	 * Registers front-end hooks to advertise Vary: Accept and rewrite page HTML.
	 *
	 * Only hooks if the rewrite feature is enabled in settings.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( ! Settings::get( 'rewrite_enabled' ) ) {
			return;
		}

		// Advertise Vary: Accept on eligible front-end HTML responses (even when the
		// requesting browser does not accept AVIF/WebP) so shared caches key by Accept.
		// Late priority ensures we merge after plugins that overwrite Vary or set Content-Type.
		add_filter( 'wp_headers', [ $this, 'add_vary_accept_header' ], 999 );

		// Attach to WordPress 6.9+'s core-managed template enhancement output buffer
		// on template_redirect (before wp_before_include_template starts the buffer).
		add_action( 'template_redirect', [ $this, 'register_output_buffer_filter' ] );
	}

	/**
	 * Determines whether the current request is an eligible front-end HTML page.
	 *
	 * @return bool True when the request may be HTML-rewritten.
	 */
	private function should_rewrite_request(): bool {
		// Skip admin, REST API, and XML/JSON responses.
		if ( is_admin() || wp_is_json_request() || is_feed() || is_trackback() || is_robots() || is_embed() ) {
			return false;
		}

		// Core WP sitemaps (since 5.5) render XML on template_redirect.
		if ( function_exists( 'is_sitemap' ) && is_sitemap() ) {
			return false;
		}

		// Third-party XML sitemaps (Yoast, RankMath, wp-sitemap-*.xml) often
		// skip is_sitemap() and only declare Content-Type later.
		if ( self::request_looks_like_sitemap() ) {
			return false;
		}

		return true;
	}

	/**
	 * Adds or merges `Vary: Accept` on eligible front-end HTML responses.
	 *
	 * Fired on `wp_headers` (after `query_posts()` and before `template_redirect`)
	 * so shared proxies/CDNs cache variants per browser `Accept` header regardless
	 * of whether the first request came from a modern or legacy client.
	 *
	 * @param array<string, string> $headers Associative array of HTTP headers.
	 * @return array<string, string> Filtered HTTP headers.
	 */
	public function add_vary_accept_header( array $headers ): array {
		if ( ! $this->should_rewrite_request() ) {
			return $headers;
		}

		$vary_key = null;
		foreach ( $headers as $name => $value ) {
			$lower = strtolower( (string) $name );
			if ( 'content-type' === $lower && is_string( $value ) ) {
				$trimmed = trim( $value );
				if ( '' !== $trimmed && 0 !== stripos( $trimmed, 'text/html' ) ) {
					return $headers;
				}
			} elseif ( 'vary' === $lower ) {
				$vary_key = (string) $name;
			}
		}

		if ( null === $vary_key || ! is_string( $headers[ $vary_key ] ) || '' === trim( $headers[ $vary_key ] ) ) {
			$headers[ $vary_key ?? 'Vary' ] = 'Accept';
			return $headers;
		}

		$existing = trim( $headers[ $vary_key ] );
		$tokens   = array_map(
			static fn( string $token ): string => strtolower( trim( $token ) ),
			explode( ',', $existing )
		);

		if ( in_array( '*', $tokens, true ) || in_array( 'accept', $tokens, true ) ) {
			return $headers;
		}

		$cleaned              = rtrim( $existing, " \t," );
		$headers[ $vary_key ] = '' === $cleaned ? 'Accept' : $cleaned . ', Accept';
		return $headers;
	}

	/**
	 * Hooks our HTML rewriter into WordPress 6.9+'s template enhancement output buffer.
	 *
	 * Only registers the filter for eligible front-end requests from browsers that
	 * advertise AVIF or WebP support so unsupported clients continue streaming unbuffered.
	 *
	 * @return void
	 */
	public function register_output_buffer_filter(): void {
		if ( ! $this->should_rewrite_request() ) {
			return;
		}

		$accepts_avif = $this->browser_accepts_avif();
		$accepts_webp = $this->browser_accepts_webp();

		// Only rewrite for browsers that accept at least one modern image format.
		if ( ! $accepts_avif && ! $accepts_webp ) {
			return;
		}

		add_filter(
			'wp_template_enhancement_output_buffer',
			fn( string $html ): string => $this->rewrite_html( $html, $accepts_avif, $accepts_webp )
		);
	}

	/**
	 * Output buffer callback — rewrites image URLs in the HTML string.
	 *
	 * Prefers AVIF over WebP when the browser accepts both and a local AVIF
	 * file exists. Falls back to WebP, then leaves the URL unchanged.
	 *
	 * @param string $html         The raw HTML output string.
	 * @param bool   $accepts_avif Whether the browser's Accept header includes image/avif.
	 * @param bool   $accepts_webp Whether the browser's Accept header includes image/webp.
	 * @return string The (potentially) rewritten HTML.
	 */
	public function rewrite_html( string $html, bool $accepts_avif = false, bool $accepts_webp = true ): string {
		if ( empty( $html ) ) {
			return $html;
		}

		// Bail when an upstream component has declared a non-HTML response (CSV
		// exports, PDF generators, image proxies). If a downstream plugin sets the
		// Content-Type after this callback fires, the guard cannot catch it —
		// acceptable tradeoff for keeping the regex out of binary payloads.
		if ( function_exists( 'headers_list' ) ) {
			foreach ( headers_list() as $header ) {
				if ( 0 === stripos( $header, 'Content-Type:' ) ) {
					$value = trim( substr( $header, strlen( 'Content-Type:' ) ) );
					if ( '' !== $value && 0 !== stripos( $value, 'text/html' ) ) {
						return $html;
					}
					break;
				}
			}
		}

		if ( self::looks_like_non_html( $html ) ) {
			return $html;
		}

		$upload_dir  = wp_upload_dir();
		$upload_url  = untrailingslashit( $upload_dir['baseurl'] );
		$upload_base = $upload_dir['basedir'];

		// A configured CDN/offload base URL is treated as an alias for the uploads
		// URL: we assume it mirrors the uploads tree 1:1, so the same relative path
		// resolves to the same local .webp file for the file_exists()/security checks.
		$cdn_url   = untrailingslashit( (string) Settings::get( 'cdn_url' ) );
		$url_bases = array_values( array_unique( array_filter( [ $upload_url, $cdn_url ] ) ) );

		if ( empty( $url_bases ) ) {
			return $html;
		}

		// Pass 2: single-URL src= and CSS url(...) only. srcset is Pass 1;
		// href is left alone so <a href> download/canonical links stay original.
		$pattern = '/(\bsrc)\s*=\s*["\']([^"\']+)["\']|url\s*\(\s*["\']?([^"\')\s]+)["\']?\s*\)/i';

		// Per-pass lookup cache — pages typically reference the same image at 4–6
		// srcset widths and reuse logos/thumbnails dozens of times. Caching the
		// resolved replacement path collapses N stat calls to 1 per unique source.
		$lookup       = [];
		$dir_variants = [];

		// Pre-collect the full-size srcset (dir => [ lower_key => true ]) targets
		// present on this page so each referenced uploads directory is scanned at
		// most once via opendir()/readdir() and only variants for images on this
		// page are retained in memory.
		$wanted_by_dir = [];
		if ( false !== stripos( $html, 'srcset' ) && preg_match_all( self::SRCSET_ATTR_PATTERN, $html, $srcset_matches, PREG_SET_ORDER ) ) {
			foreach ( $srcset_matches as $sm ) {
				$srcset_val = '' !== $sm[2] ? $sm[3] : ( $sm[5] ?? '' );
				foreach ( self::split_srcset( $srcset_val ) as $candidate ) {
					if ( '' === $candidate['url'] || '' === $candidate['descriptor'] || ! preg_match( '/\b\d+w\b/', $candidate['descriptor'] ) ) {
						continue;
					}
					$target = self::parse_fullsize_upload_target( $candidate['url'], $url_bases );
					if ( null !== $target ) {
						$abs_dir                                     = '' === $target['dir_prefix'] ? $upload_base : $upload_base . $target['dir_prefix'];
						$wanted_by_dir[ $abs_dir ][ $target['key'] ] = true;
					}
				}
			}
		}

		// Some page builders (e.g. Spectra/UAGB) emit srcset candidates that point
		// at the full-size file but pair them with a small width descriptor like
		// " 360w" — the browser then picks the full multi-MB file for a mobile
		// slot, killing Lighthouse. When the URL has no -WxH suffix and a `w`
		// descriptor is present, swap to the closest sized sibling on disk before
		// the AVIF/WebP resolver runs.
		$find_better_variant = function ( string $url, int $target_width ) use ( $url_bases, $upload_base, $wanted_by_dir, &$dir_variants ): ?string {
			$target = self::parse_fullsize_upload_target( $url, $url_bases );
			if ( null === $target ) {
				return null;
			}

			$abs_dir = '' === $target['dir_prefix'] ? $upload_base : $upload_base . $target['dir_prefix'];
			if ( ! array_key_exists( $abs_dir, $dir_variants ) ) {
				$dir_variants[ $abs_dir ] = self::index_directory_variants( $abs_dir, $upload_base, $wanted_by_dir[ $abs_dir ] ?? [] );
			}

			$variants = $dir_variants[ $abs_dir ][ $target['key'] ] ?? [];
			if ( empty( $variants ) ) {
				return null;
			}

			$largest_width = (int) end( $variants )['width'];

			// If the descriptor width is at or above the largest sibling, the full
			// file would only be selected for DPR > 1 retina contexts. When the full
			// file is only marginally larger (< 1.5×) than the biggest sibling,
			// drop it entirely: the sibling serves DPR=1 well, and Lighthouse's
			// uses-responsive-images audit normalises to DPR=1 — it flags the full
			// file as oversized for the CSS display slot. When the ratio is >= 1.5×
			// the full file provides meaningful additional quality; keep it.
			//
			// Return '' as a sentinel meaning "drop this srcset candidate".
			if ( $target_width >= $largest_width ) {
				if ( ( $target_width / $largest_width ) < 1.5 ) {
					return ''; // Drop sentinel.
				}
				return null; // Keep: ratio >= 1.5×, full file meaningfully larger.
			}

			// Pick the smallest sibling >= target (no upscaling). If none qualify,
			// fall back to the largest available, which is still smaller than the
			// (probably oversize) full file.
			$chosen = null;
			foreach ( $variants as $v ) {
				if ( $v['width'] >= $target_width ) {
					$chosen = $v;
					break;
				}
			}
			if ( null === $chosen ) {
				$chosen = end( $variants );
			}

			return $target['base'] . $target['dir_prefix'] . '/' . $chosen['name'];
		};

		$resolver = function ( string $url ) use ( $url_bases, $upload_base, $accepts_avif, $accepts_webp, &$lookup ): ?string {
			$match = self::match_upload_url( $url, $url_bases );
			if ( null === $match ) {
				return null;
			}
			$matched_base = $match['base'];
			$path_clean   = $match['path'];
			$query_string = $match['query'];

			if ( ! preg_match( '/\.(?:jpe?g|png|gif|bmp)$/i', $path_clean ) ) {
				return null;
			}

			if ( ! array_key_exists( $path_clean, $lookup ) ) {
				$source_path  = $upload_base . $path_clean;
				$resolved_ext = null;

				if ( $accepts_avif ) {
					$avif_path = webpavop_get_avif_path( $source_path );
					if ( file_exists( $avif_path ) && webpavop_is_path_in_uploads( $avif_path ) ) {
						$resolved_ext = webpavop_get_avif_path( $path_clean );
					}
				}

				if ( null === $resolved_ext && $accepts_webp ) {
					$webp_path = webpavop_get_webp_path( $source_path );
					if ( file_exists( $webp_path ) && webpavop_is_path_in_uploads( $webp_path ) ) {
						$resolved_ext = webpavop_get_webp_path( $path_clean );
					}
				}

				$lookup[ $path_clean ] = $resolved_ext;
			}

			$replacement_path = $lookup[ $path_clean ];
			if ( null === $replacement_path ) {
				return null;
			}

			return $matched_base . $replacement_path . $query_string;
		};

		// Pass 1: rewrite every candidate inside srcset="..." / srcset='...'.
		// WordPress emits multiple comma-separated URLs in a single attribute;
		// each one needs its own resolver pass, and the width/density descriptor
		// (e.g. " 1024w", " 2x") must be preserved.
		$html = preg_replace_callback(
			self::SRCSET_ATTR_PATTERN,
			function ( array $m ) use ( $resolver, $find_better_variant ): string {
				$attr_prefix = $m[1];
				$quote       = '' !== $m[2] ? $m[2] : ( $m[4] ?? '"' );
				$value       = '' !== $m[2] ? $m[3] : ( $m[5] ?? '' );

				$candidates = self::split_srcset( $value );
				foreach ( $candidates as $i => $candidate ) {
					$url  = $candidate['url'];
					$rest = $candidate['descriptor'];
					if ( '' === $url ) {
						$candidates[ $i ] = null;
						continue;
					}

					// If the descriptor is a width and the URL points at the full
					// file, try to swap to the closest sized variant on disk.
					if ( '' !== $rest && preg_match( '/\b(\d+)w\b/', $rest, $dm ) ) {
						$better = $find_better_variant( $url, (int) $dm[1] );
						if ( '' === $better ) {
							// Drop sentinel: full file is marginally larger than the
							// biggest sibling — remove this candidate from srcset.
							$candidates[ $i ] = null;
							continue;
						}
						if ( null !== $better ) {
							$url = $better;
						}
					}

					$new_url = $resolver( $url );
					// Resolve to the best available URL (AVIF/WebP > original).
					$final_url = $new_url ?? $url;

					// If there is still no descriptor (e.g. Spectra emits
					// "thumb-1024x576.jpg ," with no "w"), derive one from the
					// -WxH suffix in the filename so the srcset is spec-valid.
					// An invalid/missing descriptor causes browsers to treat the
					// whole srcset as broken and fall back to src, which Lighthouse
					// penalises as an oversized image.
					if ( '' === trim( $rest ) && preg_match( '/-(\d+)x\d+\./', $final_url, $wm ) ) {
						$rest = ' ' . $wm[1] . 'w';
					}

					$candidates[ $i ] = $final_url . $rest;
				}

				// Remove any candidates that were marked for dropping (set to null).
				$candidates = array_values( array_filter( $candidates, static fn ( $c ) => null !== $c ) );

				return $attr_prefix . $quote . implode( ', ', $candidates ) . $quote;
			},
			$html
		) ?? $html;

		// After rewriting <source srcset>, keep the sibling type= MIME in sync.
		$html = preg_replace_callback(
			'/<source\b([^>]*)>/i',
			static function ( array $m ): string {
				$tag = $m[0];
				if ( ! preg_match( '/\bsrcset\s*=\s*(["\'])(.*?)\1/is', $tag, $sm ) ) {
					return $tag;
				}
				$srcset = $sm[2];
				$mime   = null;
				if ( preg_match( '/\.avif(?:[?#\s]|$)/i', $srcset ) ) {
					$mime = 'image/avif';
				} elseif ( preg_match( '/\.webp(?:[?#\s]|$)/i', $srcset ) ) {
					$mime = 'image/webp';
				}
				if ( null === $mime ) {
					return $tag;
				}
				if ( preg_match( '/\btype\s*=\s*(["\'])[^"\']*\1/i', $tag ) ) {
					return preg_replace( '/\btype\s*=\s*(["\'])[^"\']*\1/i', 'type=$1' . $mime . '$1', $tag, 1 ) ?? $tag;
				}
				return preg_replace( '/<source\b/i', '<source type="' . $mime . '"', $tag, 1 ) ?? $tag;
			},
			$html
		) ?? $html;

		// Pass 1.5: cap img srcset width candidates to the image's declared
		// width attribute. This keeps responsive sets from advertising larger
		// resources than the slot's nominal CSS width, which avoids Lighthouse
		// oversized-image warnings on default WP image blocks.
		$html = preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( array $m ): string {
				$tag = $m[0];

				if ( ! preg_match( '/\bwidth\s*=\s*["\']?(\d+)/i', $tag, $wm ) ) {
					return $tag;
				}
				$max_width = (int) $wm[1];
				if ( $max_width <= 0 ) {
					return $tag;
				}

				if ( ! preg_match( '/\bsrcset\s*=\s*(["\'])(.*?)\1/i', $tag, $sm ) ) {
					return $tag;
				}

				$srcset_quote = $sm[1];
				$srcset_value = $sm[2];

				$parts    = self::split_srcset( $srcset_value );
				$filtered = [];
				$removed  = false;

				foreach ( $parts as $part ) {
					if ( '' === $part['url'] ) {
						continue;
					}

					$width    = 0;
					$densityx = false;
					if ( preg_match( '/(\d+)w/', $part['descriptor'], $cm ) ) {
						$width = (int) $cm[1];
					}
					if ( preg_match( '/\d+(?:\.\d+)?x/', $part['descriptor'] ) ) {
						$densityx = true;
					}

					if ( $width > 0 && ! $densityx && $width > $max_width ) {
						$removed = true;
						continue;
					}

					$filtered[] = trim( $part['url'] . $part['descriptor'] );
				}

				if ( ! $removed || empty( $filtered ) ) {
					return $tag;
				}

				$new_srcset = implode( ', ', $filtered );
				$replacement = 'srcset=' . $srcset_quote . $new_srcset . $srcset_quote;
				$pos = strpos( $tag, $sm[0] );
				if ( false === $pos ) {
					return $tag;
				}

				return substr_replace( $tag, $replacement, $pos, strlen( $sm[0] ) );
			},
			$html
		) ?? $html;

		// Pass 2: rewrite single URL candidates in src/href attributes and CSS url(...) values.
		$html = preg_replace_callback(
			$pattern,
			function ( array $matches ) use ( $resolver ): string {
				// CSS url(...) matches $matches[3] due to the alternation.
				$url = ! empty( $matches[3] ) ? $matches[3] : $matches[2];
				if ( '' === $url ) {
					return $matches[0];
				}

				$new_url = $resolver( $url );
				if ( null === $new_url ) {
					return $matches[0];
				}

				return str_replace( $url, $new_url, $matches[0] );
			},
			$html
		) ?? $html;

		return $html;
	}

	/**
	 * Splits a URL under one of the upload URL bases into base, path and query.
	 *
	 * @param string   $url   Candidate URL from the markup.
	 * @param string[] $bases Upload URL bases (uploads URL and optional CDN alias).
	 * @return array{base: string, path: string, query: string}|null Null when the
	 *         URL is not under any base, has no path, or contains a `..` segment.
	 */
	private static function match_upload_url( string $url, array $bases ): ?array {
		foreach ( $bases as $base ) {
			if ( ! str_starts_with( $url, $base ) ) {
				continue;
			}

			$tail = substr( $url, strlen( $base ) );
			if ( ! str_starts_with( $tail, '/' ) ) {
				continue;
			}

			$query_pos = strpos( $tail, '?' );
			$path      = false === $query_pos ? $tail : substr( $tail, 0, $query_pos );
			$query     = false === $query_pos ? '' : substr( $tail, $query_pos );

			if ( '' === $path || str_contains( $path, '..' ) || str_contains( $path, '\\' ) || str_contains( $path, "\0" ) ) {
				return null;
			}

			return [
				'base'  => $base,
				'path'  => $path,
				'query' => $query,
			];
		}

		return null;
	}

	/**
	 * Parses a full-size (non-`-WxH`) upload image URL into its directory prefix and lookup key.
	 *
	 * @param string   $url   Candidate URL from a `srcset` attribute.
	 * @param string[] $bases Upload URL bases (uploads URL and optional CDN alias).
	 * @return array{base: string, dir_prefix: string, key: string}|null
	 */
	private static function parse_fullsize_upload_target( string $url, array $bases ): ?array {
		$match = self::match_upload_url( $url, $bases );
		if ( null === $match ) {
			return null;
		}

		$info      = pathinfo( $match['path'] );
		$dir       = (string) ( $info['dirname'] ?? '' );
		$base_name = (string) ( $info['filename'] ?? '' );
		$ext       = strtolower( (string) ( $info['extension'] ?? '' ) );

		if ( '' === $base_name || ! preg_match( '/^(?:jpe?g|png|gif|bmp)$/i', $ext ) ) {
			return null;
		}

		// URL is already a sized variant — trust it.
		if ( preg_match( '/-\d+x\d+$/', $base_name ) ) {
			return null;
		}

		return [
			'base'       => $match['base'],
			'dir_prefix' => rtrim( $dir, '/\\' ),
			'key'        => strtolower( $base_name . '.' . $ext ),
		];
	}

	/**
	 * Scans an uploads directory once and indexes sized `-WxH` siblings for requested images.
	 *
	 * Uses a streaming `opendir()`/`readdir()` pass rather than sorting the entire
	 * directory, verifies `realpath()` containment inside `$upload_base` to block
	 * symlinks/traversal, caps scanned entries on huge flat directories, and retains
	 * only entries matching keys present on the current page.
	 *
	 * @param string              $abs_dir     Absolute filesystem path to the directory.
	 * @param string              $upload_base Absolute filesystem path to the uploads root.
	 * @param array<string, true> $wanted_keys Lowercased `basename.ext` keys needed from this directory.
	 * @return array<string, list<array{name: string, width: int}>> Variants grouped by key, sorted by width ascending.
	 */
	private static function index_directory_variants( string $abs_dir, string $upload_base, array $wanted_keys ): array {
		if ( empty( $wanted_keys ) || ! is_dir( $abs_dir ) || ! is_readable( $abs_dir ) ) {
			return [];
		}

		$real_base = realpath( $upload_base );
		$real_dir  = realpath( $abs_dir );
		if ( false === $real_base || false === $real_dir ) {
			return [];
		}
		if ( $real_dir !== $real_base && ! str_starts_with( $real_dir, $real_base . DIRECTORY_SEPARATOR ) ) {
			return [];
		}

		$handle = opendir( $real_dir );
		if ( false === $handle ) {
			return [];
		}

		$indexed = [];
		$scanned = 0;
		while ( false !== ( $entry = readdir( $handle ) ) ) {
			if ( ++$scanned > self::MAX_DIR_SCAN_ENTRIES ) {
				break;
			}
			if ( ! preg_match( '/^(.+)-(\d+)x(\d+)\.(jpe?g|png|gif|bmp)$/i', $entry, $m ) ) {
				continue;
			}

			$key = strtolower( $m[1] . '.' . $m[4] );
			if ( ! isset( $wanted_keys[ $key ] ) ) {
				continue;
			}

			$indexed[ $key ][] = [
				'name'  => $entry,
				'width' => (int) $m[2],
			];
		}
		closedir( $handle );

		foreach ( $indexed as &$variants ) {
			usort( $variants, static fn ( array $a, array $b ): int => $a['width'] <=> $b['width'] );
		}
		unset( $variants );

		return $indexed;
	}

	/**
	 * Checks whether the current browser's Accept header includes WebP.
	 *
	 * @return bool True if the browser supports WebP.
	 */
	private function browser_accepts_webp(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- used only for a token parse, never output.
		$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? wp_unslash( $_SERVER['HTTP_ACCEPT'] ) : '';
		return self::accept_header_includes( (string) $accept, 'image/webp' );
	}

	/**
	 * Checks whether the current browser's Accept header includes AVIF.
	 *
	 * @return bool True if the browser supports AVIF.
	 */
	private function browser_accepts_avif(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- used only for a token parse, never output.
		$accept = isset( $_SERVER['HTTP_ACCEPT'] ) ? wp_unslash( $_SERVER['HTTP_ACCEPT'] ) : '';
		return self::accept_header_includes( (string) $accept, 'image/avif' );
	}

	/**
	 * True when $accept lists $mime with q > 0.
	 *
	 * @param string $accept Raw Accept header.
	 * @param string $mime   MIME type such as image/webp.
	 */
	public static function accept_header_includes( string $accept, string $mime ): bool {
		foreach ( explode( ',', $accept ) as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			$bits     = array_map( 'trim', explode( ';', $part ) );
			$listed   = strtolower( (string) ( $bits[0] ?? '' ) );
			$wanted   = strtolower( $mime );
			if ( $listed !== $wanted ) {
				continue;
			}
			$q = 1.0;
			foreach ( array_slice( $bits, 1 ) as $param ) {
				if ( preg_match( '/^q\s*=\s*([0-9.]+)/i', $param, $qm ) ) {
					$q = (float) $qm[1];
				}
			}
			return $q > 0;
		}
		return false;
	}

	/**
	 * Split a srcset attribute on candidate boundaries, not raw commas inside URLs.
	 *
	 * @return list<array{url: string, descriptor: string}>
	 */
	private static function split_srcset( string $value ): array {
		$out = [];
		if ( ! preg_match_all( '/\s*(\S+)(?:\s+(\d+w|\d+(?:\.\d+)?x))?\s*(?:,|$)/', $value, $matches, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $matches as $m ) {
			$out[] = [
				'url'        => $m[1],
				'descriptor' => isset( $m[2] ) ? ' ' . $m[2] : '',
			];
		}
		return $out;
	}

	/**
	 * Cheap leading-bytes sniff for non-HTML payloads with no Content-Type header.
	 */
	private static function looks_like_non_html( string $html ): bool {
		$head = ltrim( substr( $html, 0, 256 ) );
		if ( '' === $head ) {
			return false;
		}
		if ( str_starts_with( $head, '<?xml' ) || str_starts_with( $head, '{' ) || str_starts_with( $head, '[' ) || str_starts_with( $head, '%PDF' ) ) {
			return true;
		}
		if ( preg_match( '/^<(?:rss|feed|sitemapindex|urlset)\b/i', $head ) ) {
			return true;
		}
		return false;
	}

	/**
	 * True when REQUEST_URI looks like a sitemap XML document.
	 */
	private static function request_looks_like_sitemap(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- path match only, never output.
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = strtok( $uri, '?' );
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}
		return (bool) preg_match( '#(?:^|/)(?:sitemap(?:[_-]index)?\d*\.xml|wp-sitemap[^/]*\.xml)$#i', $path );
	}

	/**
	 * Generates an Apache .htaccess snippet for server-level WebP serving.
	 *
	 * The snippet should be added to the WordPress .htaccess inside the
	 * WordPress block, before the standard WordPress rewrite rules.
	 *
	 * @return string The Apache .htaccess configuration snippet.
	 */
	public static function get_htaccess_snippet(): string {
		return <<<'HTACCESS'
# BEGIN JBWEBDEV Image Format Converter
<IfModule mod_rewrite.c>
  RewriteEngine On

  # Serve AVIF first (best compression) if browser supports it and an .avif file exists.
  RewriteCond %{HTTP_ACCEPT} image/avif
  RewriteCond %{REQUEST_FILENAME} ^(.+)\.(jpe?g|png|gif|bmp)$
  RewriteCond %1.avif -f
  RewriteRule ^(.+)\.(jpe?g|png|gif|bmp)$ $1.avif [T=image/avif,E=WEBPAVOP_AVIF:1,L]

  # Fall back to WebP if browser supports it and a .webp file exists.
  RewriteCond %{HTTP_ACCEPT} image/webp
  RewriteCond %{REQUEST_FILENAME} ^(.+)\.(jpe?g|png|gif|bmp)$
  RewriteCond %1.webp -f
  RewriteRule ^(.+)\.(jpe?g|png|gif|bmp)$ $1.webp [T=image/webp,E=WEBPAVOP_WEBP:1,L]
</IfModule>

<IfModule mod_headers.c>
  # Unconditionally vary Accept for all matching image types to ensure correct CDN/proxy caching
  SetEnvIf Request_URI "\.(?:jpe?g|png|gif|bmp)$" WEBPAVOP_IMAGE
  Header merge Vary Accept env=WEBPAVOP_IMAGE
</IfModule>

<IfModule mod_mime.c>
  AddType image/webp .webp
  AddType image/avif .avif
</IfModule>
# END JBWEBDEV Image Format Converter
HTACCESS;
	}

	/**
	 * Generates an Nginx configuration snippet for server-level WebP serving.
	 *
	 * Include this in the Nginx server block for the WordPress site.
	 *
	 * @return string The Nginx configuration snippet.
	 */
	public static function get_nginx_snippet(): string {
		return <<<'NGINX'
# JBWEBDEV Image Format Converter — Nginx config snippet
# Add this inside your WordPress server {} block:

# WARNING: Adding add_header inside a location block in Nginx prevents inheritance
# of global server-level headers (e.g. X-Frame-Options, Content-Security-Policy).
# If you use these headers, you must re-declare them inside this location block.

# NOTE: Also add "image/avif avif;" to your mime.types file (or an include block) if
# Nginx does not already serve AVIF with the correct Content-Type header.

map $http_accept $avif_suffix {
    default        "";
    "~*image/avif" ".avif";
}

map $http_accept $webp_suffix {
    default        "";
    "~*image/webp" ".webp";
}

location ~* ^(.+)\.(jpe?g|png|gif|bmp)$ {
    add_header Vary Accept;
    # Re-declare global headers here if needed, for example:
    # add_header X-Frame-Options "SAMEORIGIN";
    # Dual-Accept clients try AVIF then WebP then the original (Apache does this too).
    try_files $1$avif_suffix $1$webp_suffix $uri =404;
    expires 365d;
}
NGINX;
	}

	/**
	 * Attempts to inject the .htaccess snippet into the WordPress .htaccess file.
	 *
	 * Uses WordPress's insert_with_markers() to safely add/update the block.
	 *
	 * @return bool True on success, false on failure.
	 */
	public static function write_htaccess_rules(): bool {
		if ( ! function_exists( 'get_home_path' ) || ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		$htaccess_file = \get_home_path() . '.htaccess';

		if ( ! \wp_is_writable( $htaccess_file ) && ! \wp_is_writable( \get_home_path() ) ) {
			return false;
		}

		$lines = explode( "\n", self::get_htaccess_snippet() );

		// Strip the BEGIN/END markers since insert_with_markers adds them.
		$lines = array_filter( $lines, static function ( string $line ): bool {
			return ! str_contains( $line, '# BEGIN JBWEBDEV Image Format Converter' )
				&& ! str_contains( $line, '# END JBWEBDEV Image Format Converter' );
		} );

		return (bool) \insert_with_markers( $htaccess_file, 'JBWEBDEV Image Format Converter', array_values( $lines ) );
	}

	/**
	 * Removes the .htaccess snippet written by this plugin.
	 *
	 * @return bool True on success.
	 */
	public static function remove_htaccess_rules(): bool {
		if ( ! function_exists( 'get_home_path' ) || ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		$htaccess_file = \get_home_path() . '.htaccess';

		if ( ! file_exists( $htaccess_file ) ) {
			return true;
		}

		return (bool) \insert_with_markers( $htaccess_file, 'JBWEBDEV Image Format Converter', [] );
	}
}
