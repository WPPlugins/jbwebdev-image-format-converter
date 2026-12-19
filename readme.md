# JBWEBDEV Image Format Converter

**Version:** 1.0.15
**Requires at least:** WordPress 6.9 / PHP 8.0
**Tested up to:** WordPress 7.2
**License:** [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html)

---

Free local WebP and AVIF converter. Bulk compress JPEG, PNG, GIF, and BMP images and serve them to supported browsers — no API or CDN needed.

## Overview

JBWEBDEV Image Format Converter is a free, lightweight WordPress image optimizer and WebP/AVIF converter that compresses your media library locally — no external API keys, monthly credits, or CDN required. Automatically convert new uploads and bulk optimize existing JPEG, PNG, GIF, and BMP images into modern next-gen WebP and AVIF formats to reduce file size, save bandwidth and disk space, and improve page speed and Core Web Vitals while keeping original files intact.

## Features

### Automatic Conversion on Upload
Every JPEG, PNG, GIF, and BMP you upload is instantly converted to WebP and, if you switch AVIF on (it is off by default) and your server's image library supports it, AVIF — using WordPress's native image libraries (GD or Imagick — whichever is available on your server).

### Bulk Conversion
Convert your entire media library in background batches with a real-time progress bar. Stop or pause at any time without breaking your site.

### Smart HTML Rewriting
The plugin hooks into WordPress's template enhancement output buffer (WordPress 6.9+) and swaps original image URLs for `.webp`/`.avif` equivalents — only for browsers that declare support via the `Accept` header, preferring AVIF when both exist. Rewritten pages send `Vary: Accept` so shared caches keep a separate copy per browser type.

### Server-Level WebP/AVIF Serving
Generates Apache (`.htaccess`) or Nginx configuration snippets for zero-PHP-overhead image serving. When the server can handle it directly, WordPress never touches the request.

### Original Preservation
Original files are never deleted. Optionally back them up to a configurable sub-folder (`webp-originals/` by default).

### Quality Control
Set your preferred WebP quality from 1–100 (default: 82). Higher values mean better quality but larger files; lower values mean smaller files but some quality loss.

### srcset Support
WordPress-generated `srcset` attributes are handled correctly — width/density descriptors are preserved through the rewrite process.

### Stop Signal Safety
Bulk conversion listens for stop signals between every batch. Clicking **Stop** completes the current batch cleanly and then halts — no orphaned state or half-converted media.

## How It Works

### Conversion Pipeline

1. An image is uploaded via WordPress media uploader or bulk conversion is triggered.
2. `Converter::convert()` is called with the attachment ID.
3. The plugin detects available libraries (Imagick → GD → WP_Image_Editor fallback).
4. The image is loaded, converted to WebP, and saved alongside the original.
5. If `keep_originals` is disabled, the original is replaced in place (WebP becomes the primary file).

### HTML Rewrite Pipeline

1. `wp_headers` adds/merges `Vary: Accept` on eligible front-end HTML responses so shared caches vary by browser capability.
2. `template_redirect` fires — if `rewrite_enabled` is on and the browser advertises AVIF or WebP in `Accept`, the plugin hooks `wp_template_enhancement_output_buffer` (WordPress 6.9+'s core-managed template enhancement buffer).
3. `Rewriter::rewrite_html()` receives the full page HTML.
4. For every `<img src=...>`, `<source srcset=...>`, and CSS `url(...)` pointing to the uploads directory:
   - The `.avif` (preferred when accepted) or `.webp` equivalent path is checked on disk.
   - If the modern-format file exists, the URL is replaced.
   - Width/density descriptors (e.g. ` 600w`, ` 2x`) are preserved.
5. The rewritten HTML is returned to the client.

### Apache Rewrite Rules

When WebP files exist at the same path as originals, Apache serves them directly:

```apache
# BEGIN JBWEBDEV Image Format Converter
<IfModule mod_rewrite.c>
  RewriteEngine On

  # Serve WebP if browser supports it and a .webp file (with replaced extension) exists.
  # %1 backreference captures the filesystem path without the original extension.
  RewriteCond %{HTTP_ACCEPT} image/webp
  RewriteCond %{REQUEST_FILENAME} ^(.+)\.(jpe?g|png|gif|bmp)$
  RewriteCond %1.webp -f
  RewriteRule ^(.+)\.(jpe?g|png|gif|bmp)$ $1.webp [T=image/webp,E=WEBPAVOP_WEBP:1,L]
</IfModule>

<IfModule mod_headers.c>
  SetEnvIf Request_URI "\.(?:jpe?g|png|gif|bmp)$" WEBPAVOP_IMAGE
  Header merge Vary Accept env=WEBPAVOP_IMAGE
</IfModule>

<IfModule mod_mime.c>
  AddType image/webp .webp
  AddType image/avif .avif
</IfModule>
# END JBWEBDEV Image Format Converter
```

The `Vary: Accept` header ensures CDN and proxy caches correctly serve the right format based on browser capability.

### Nginx Rewrite Rules

```nginx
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
    # Dual-Accept clients try AVIF then WebP then the original (Apache does this too).
    try_files $1$avif_suffix $1$webp_suffix $uri =404;
    expires 365d;
}
```

## Requirements

- WordPress 6.9 or higher
- PHP 8.0 or higher
- **Either:** Imagick with WebP support **or** GD with WebP support
- Apache with `mod_rewrite` enabled (for server-level serving) — or equivalent Nginx config

## Installation

1. Upload the `jbwebdev-image-format-converter` folder to `/wp-content/plugins/`.
2. Activate the plugin via **Plugins → Installed Plugins** in WordPress.
3. Navigate to **Tools → Format Converter** to configure quality, backup, and rewrite options.
4. (Optional) Click **Apply .htaccess Rules** to enable server-level WebP/AVIF serving.

## Configuration

| Setting | Default | Description |
|---|---|---|
| **Quality** | 82 | WebP encoding quality (1–100). |
| **Auto-convert on upload** | Enabled | Automatically convert new uploads. |
| **Rewrite HTML output** | Enabled | Swap image URLs to `.webp` in page HTML. |
| **Keep originals** | Enabled | Store originals in `webp-originals/` sub-folder. |
| **Backup folder** | `webp-originals` | Sub-folder name for original file backups. |
| **srcset support** | Enabled | Include `srcset` URLs in HTML rewriting. |
| **Formats to convert** | JPEG/PNG/GIF/BMP all enabled | Per-format opt-out — uncheck a format to leave it untouched. |
| **Lossless PNG encoding** | Disabled | Encode PNGs as lossless WebP instead of using the quality setting. |
| **Skip if WebP is larger** | Enabled | Discard the WebP and keep the original if conversion didn't actually save space. |
| **Clean up on delete** | Enabled | Delete generated WebP/backup files when the original attachment is deleted. |
| **CDN base URL** | (none) | Optional CDN/offload base URL so HTML rewriting also matches CDN-served image URLs. |
| **Bulk batch size** | 10 | Images processed per AJAX batch during bulk conversion (1–50). |

## Frequently Asked Questions

### Does this plugin delete my original images?

No. By default, originals are preserved in `wp-content/uploads/webp-originals/`. If you disable **Keep originals**, the WebP file replaces the original in place — but the original can be restored from the backup folder.

### What happens if my server doesn't support WebP?

The plugin detects GD (with WebP) or Imagick (with WebP) at boot. If neither is available, an admin notice is shown and conversion is gracefully disabled. Existing uploads are unaffected.

### Will this break images for users on old browsers?

No. The HTML rewriter checks the browser's `Accept` header and only swaps URLs when `image/webp` is present. Browsers without WebP support receive the original files unchanged.

### Can I stop a bulk conversion mid-run?

Yes. Click **Stop** on the settings page. The current batch completes, then the process halts cleanly. All images processed before the stop signal are saved.

### What about `srcset` and responsive images?

The HTML rewriter correctly handles `srcset` attributes. Width descriptors (` 600w`) and density descriptors (` 2x`) are captured separately and restored after the URL swap, so responsive image markup remains valid.

### Does this work with CDN caches?

Yes — when `mod_headers` is available, the `Vary: Accept` header is set so CDN and proxy caches key on the browser's WebP support. For setups without `mod_headers`, the PHP-based HTML rewrite still works correctly, though a CDN may need configuration to respect `Vary: Accept`.

## Changelog

All notable changes are documented below. Versions follow [Semantic Versioning](https://semver.org/).

---

### 1.0.15 — 2026-12-18

#### Added & Changed
- **Output Buffer Fallback:** Added automatic fragment-filter fallback (`the_content`, `wp_content_img_tag`, `wp_get_attachment_image`, `post_thumbnail_html`, `widget_text_content`, and `elementor/frontend/the_content`) when WordPress 6.9+'s template enhancement output buffer is disabled (e.g. Elementor 4.x), using whole-request caching and single-pass directory indexing.
- **WordPress.org Search & Readme Optimization:** Updated `readme.txt` tags, short description, overview, compatibility summary, and FAQs, and tightened the plugin header description.

---

### 1.0.14 — 2026-12-12

#### Changed & Optimized
- **Front-End Bootstrap:** Gated admin-only classes and requirement notices behind `is_admin()`, eliminating uncached capability transient queries on public requests.
- **HTML Rewriting:** Switched to `wp_upload_dir( null, false )`, cached directory containment per folder before `file_exists()`, gated unused regex passes, and added `filemtime`-keyed object caching for `srcset` directory variant indexes.
- **Converter & Bulk Pipeline:** Added per-attachment directory/MIME/GIF caching with single-image `\GdImage` reuse across WebP and AVIF, primed post/meta caches in bulk batches and stats backfills, deduplicated original `filesize()` calls, and optimized `Settings::get()`.
- **Dead-Code Cleanup:** Removed unused constants, dead CSS/JS classes, shadowed i18n keys, and redundant pre-WP-6.9 compatibility guards.

#### Fixed
- **Imagick PHP 8.x Compatibility:** Removed deprecated `Imagick::flattenImages()` and preserved static GIF alpha transparency in the Imagick fallback.
- **Upgrade Migration Safety:** Prevented deactivate → upgrade → reactivate from stamping `webpavop_db_version` before `admin_init` migrations run.
- **Bulk Stop / Reset Races & Live AVIF Counter:** Added `runId` stale-callback guards and post-release stop checks, disabled Reset while in-flight, and updated the "AVIF Generated" stat tile live during bulk runs.
- **Uninstall & Hardening:** Eliminated duplicate blog #1 cleanup on multisite, hardened `.htaccess` writability checks, guarded the backup root directory with `index.php`, and added clipboard `.catch()` fallback.

---

### 1.0.13 — 2026-11-21

#### Changed
- **HTML Rewriting:** Uses WordPress's template enhancement output buffer (`wp_template_enhancement_output_buffer` filter, WordPress 6.9+) instead of a plugin-owned `ob_start()`.
- **Admin Notices:** Version and missing-WebP notices show only on the Plugins screen; the missing-AVIF notice shows there and on the settings page. None on the Dashboard.
- **Readme:** No "without losing quality" claim; documents that AVIF is off by default and the AVIF quality setting.

#### Fixed
- **Vary Header:** Pages handled by the HTML rewriter now send `Vary: Accept`, so shared caches keep separate copies per browser type.
- **Folder Scans:** srcset size lookup reads each uploads folder once per page instead of once per image.
- **Duplicate Notice:** The settings page no longer shows the missing-WebP warning twice.

---

### 1.0.12 — 2026-11-16

#### Fixed
- **Space Saved Statistic:** No longer double-counts images that have both a WebP and an AVIF file — each file counts only its best variant. Cached values are cleared on upgrade (DB version `1.0.1`) and recalculated lazily.
- **AVIF Backfill:** Bulk Convert now generates AVIF for images that were converted before AVIF was enabled. Each attempt is recorded in `_webpavop_avif_attempted` so failed or not-smaller results are not re-encoded on every run.
- **Bulk Summary:** The "Skipped" count was always 0 because skipped images were counted as converted.
- **Pending Count:** Images of a format switched off in settings no longer count as pending forever or get retried on every bulk run. Pending is computed from the bulk query's own condition (`webpavop_pending_query_args()`, shared by the count and the bulk query), so it always matches what Bulk Convert processes. Total only counts formats switched on. While an AVIF backfill is outstanding, Pending also includes converted images waiting for AVIF, so Total = Converted + Pending only while no backfill is outstanding (an image whose original file is missing stays pending).
- **Orphan Backups:** Originals are backed up only once the WebP is kept, not before a conversion that may fail or be discarded.
- **PHP 8.5:** Removed the deprecated no-op `imagedestroy()` call.

#### Changed
- Merged the duplicated WebP/AVIF single-file conversion code into one shared pipeline.
- Settings checkboxes and number inputs render through two shared callbacks (identical HTML).
- Removed dead code: the never-read `_webpavop_webp_path` post meta, legacy lock/cursor transient fallbacks, unused `Admin` constructor dependencies.

---

### 1.0.11 — 2026-08-17

#### Fixed
- **Nginx Server Config Fallback:** Fixed Nginx snippet generation to define `$avif_suffix` and `$webp_suffix` separately, ensuring `try_files` checks AVIF, then WebP, and finally the original image rather than skipping WebP fallback.
- **`srcset` Comma Parsing:** Fixed candidate splitting in HTML rewriter to correctly handle URLs with embedded commas (such as query parameters).
- **Picture `<source>` Tag Synchronization:** Updated the HTML rewriter to replace `<source type="...">` with the appropriate MIME type (`image/avif` or `image/webp`) when rewriting picture sources.
- **Anchor `<a href>` Tag Protection:** Prevented image links inside anchor tags from being rewritten to WebP/AVIF so direct image download/view links remain unchanged.
- **Payload & Sitemap Guards:** Added checks in the rewriter to bail on XML output (e.g. sitemaps), treat `Accept` headers with `q=0` as unsupported, and skip output buffer initialization on sitemap URIs.
- **Bulk Processor Concurrency & Lock Coordination:** Separated the atomic batch mutex (`webpavop_bulk_inflight`) from the persistent job heartbeat (`webpavop_bulk_running`), eliminating race conditions between manual Stop/Reset actions and live batch execution.
- **Backup Directory Sanitization:** Hardened backup folder setting validation to strip dots and slashes, blocking path traversal attempts.
- **Uninstall Data Hygiene:** Ensured `uninstall.php` cleans up `_webpavop_size_saved` postmeta, clears scheduled cron events, and deletes all plugin transients on both single-site and multisite installs.

### 1.0.10 — 2026-07-13

#### Changed (second WordPress.org review response)
- Renamed the plugin a second time, from "WebP & AVIF Optimizer" to "JB Webdev Image Format Converter" (slug/text domain: `jbwebdev-image-format-converter`, main file `jbwebdev-image-format-converter.php`) — the WordPress.org review team rejected the format-first name as too generic and asked for a distinctive, brand-first name.
- Renamed every internal code identifier that previously used the `WP_WebP_Optimizer`/`WPWO_`/`wpwo_` family — PHP namespace, constants, function/hook names, option and transient keys, post meta keys, AJAX actions, and enqueue handles — to `JB_Webdev_Image_Format_Converter`/`WEBPAVOP_`/`webpavop_`, per the review team's requirement that global-namespace prefixes be at least 4 characters and highly unique.
- Fixed a readme inconsistency where the short description and several sections mentioned only WebP despite the plugin also converting to AVIF.

#### Fixed
- Fixed the "Start Bulk Conversion" button staying visible after a bulk conversion finished with zero images remaining — it now only reappears when images are still pending.
- Fixed the readme.txt Upgrade Notice for 1.0.9 exceeding Plugin Check's 300-character limit.
- Fixed `.distignore` leaving an empty `docs/` folder in the built plugin zip — excluded the whole directory instead of individual file patterns.

### 1.0.9 — 2026-06-27

#### Fixed
- Fixed other plugins' admin notices (e.g. license nags) being relocated into the middle of this plugin's custom settings-page header instead of appearing above it.
- Fixed WebP/AVIF conversion silently failing on palette/indexed-color source images (8-bit "PNG-8" logos, all GIFs) — `try_wp_image_editor()` no longer treats a 0-byte output as success, and the GD fallback now promotes the image to truecolor before encoding.

#### Added
- Added debug logging (gated behind `WP_DEBUG_LOG`) for conversion failures, including the underlying GD/Imagick encoder exception message, to make troubleshooting failed conversions easier.

#### Changed (WordPress.org submission readiness)
- Scoped the PHP/WP version, WebP support, and AVIF support `admin_notices` to the plugin's own settings screen, the Plugins list, and the Dashboard instead of every wp-admin page, per the Plugin Directory guideline that notices must be limited in scope.
- Updated `Tested up to` to WordPress 7.0 across readme.txt and readme.md.
- Renamed the plugin from "WP WebP Optimizer" to "WebP & AVIF Optimizer" (slug/text domain: `webp-avif-optimizer`) after Plugin Check flagged "wp" as a restricted trademarked term. Internal code identifiers (`WP_WebP_Optimizer` namespace, `wpwo_`/`WPWO_` prefixes, option/meta keys, main file name) were intentionally left unchanged.
- Fixed every error and warning from a Plugin Check run: missing translators comments, unescaped numeric output in three settings fields, `is_writable()` → `wp_is_writable()`, documented two intentionally-safe dynamic `$wpdb->prepare()` IN-clause queries and the chunked animated-GIF reader, prefixed all flagged local variables in `settings-page.php`/`uninstall.php` with `wpwo_`, and removed the discouraged `load_plugin_textdomain()` call.

### 1.0.8 — 2026-06-26

#### Fixed
- Hardened `srcset` rewriting so every comma-separated candidate is processed, not only the first entry.
- Added malformed-candidate recovery: when a candidate lacks a descriptor, the rewriter infers `Nw` from the filename `-WxH` suffix.
- Added defensive variant remapping for builder-generated markup that points `360w`/`780w` descriptors at full-size files.
- Reduced oversized-image audits by dropping marginally larger full-size candidates and capping `<img>` `srcset` width candidates above each tag's declared `width`.
- Added regression coverage for multi-entry `srcset` rewrites, descriptor injection, variant remapping, and width-cap filtering.

### 1.0.7 — 2026-06-20

#### Added
- Added AVIF encoder support and AVIF-first rewriting when supported by browser and server.
- Added `wp_ajax_wpwo_bulk_reset` escape hatch and running-lock heartbeat refresh for bulk jobs.
- Added zero-byte encoder guard for both WebP and AVIF outputs.
- Added rewriter response guards for sitemaps and non-HTML payloads.

#### Fixed
- Hardened AVIF stats query behavior and MIME IN-clause parameterization.
- Extended uninstall cleanup to remove `_wpwo_avif_path` metadata.
- Added `.distignore` and release artifact checks for cleaner package builds.

### 1.0.6 — 2026-06-17

#### Added
- Added lossless PNG encoding option to preserve high-fidelity PNG sources during WebP conversion.
- Added option to skip WebP serving/generation if the resulting WebP file is larger than the original image.
- Added cleanup-on-delete option to automatically remove generated WebP files and backups when an attachment is deleted.
- Added CDN base URL support to rewriting logic for offloaded media libraries.
- Added per-format opt-out settings (JPEG, PNG, GIF, BMP) to disable WebP conversion for specific formats.
- Added configurable bulk batch size setting via the admin UI.

#### Fixed
- Fixed unique WebP basename check to use glob() to avoid collisions with case-insensitive file extensions.

### 1.0.5 — 2026-06-13

#### Added
- Added collision prevention for WebP targets during upload (e.g., `logo.jpg` and `logo.png` will now safely generate unique `.webp` files).

#### Fixed
- Refactored core conversion and rewrite logic into dedicated service classes.

### 1.0.4 — 2026-06-11

#### Fixed
- Refactored MIME type handling to adhere to DRY principles.
- Fixed HTML rewriter regex to use the single source of truth for WebP path generation.
- Removed unused imports in admin classes.

### 1.0.3 — 2026-06-03

#### Added
- Moved settings page from Settings menu to Tools menu.
- Added Settings link to plugin actions list.
- Added PHP 8.0 and WordPress 6.0 startup requirement checks.

#### Fixed
- Fixed critical path traversal vulnerability in uploads directory validation.
- Fixed HTML rewrite regex failing on image URLs containing query parameters.
- Fixed Nginx config missing `add_header` global inheritance warning.
- Fixed misleading description for the "Backup original files" setting.
- Fixed Apache snippet CDN caching bug by unconditionally applying `Vary: Accept` for image paths.
- Fixed animated GIFs losing animation upon WebP conversion (animated GIFs are now skipped).
- Fixed double slash appearing in WebP URL when images are in the root upload directory.
- Fixed multisite uninstaller transient leak.
- Removed redundant database writes on bulk conversion processing batches.

---

### 1.0.2 — 2026-05-30

#### Fixed
- Restored browser compatibility by keeping original attachment MIME/path canonical (no forced primary promotion to WebP).
- Upload conversion now uses in-memory metadata from `wp_generate_attachment_metadata`, avoiding size-metadata timing gaps.
- Improved admin action button layout consistency for bulk and server-config controls.

---

### 1.0.1 — 2026-05-30

#### Fixed
- Bulk conversion now resumes safely after page reload using server-side cursor tracking.
- Bulk stop signaling now correctly halts processing after the current batch.
- Conversion stats now exclude existing WebP uploads for consistent totals.
- Apache rewrite target corrected to `$1.$2.webp` and explicit env-gated `Vary: Accept` behavior.
- Nginx snippet path resolution corrected to `$uri$webp_suffix` with `$uri` fallback.
- HTML rewrite buffer now skips additional non-HTML frontend contexts (feeds, trackbacks, robots, embeds).

---

### 1.0.0 — 2026-05-30

#### Added
- Initial release.
- Automatic conversion on upload for JPEG, PNG, GIF, and BMP via GD, Imagick, or WP_Image_Editor.
- Bulk conversion with AJAX-powered batch processing and real-time progress UI.
- HTML output rewriter that swaps image URLs to `.webp` for WebP-capable browsers.
- Apache `.htaccess` rules generation (and Nginx snippet for reference).
- `srcset` attribute support — width/density descriptors preserved through rewrite.
- Original file backup to configurable sub-folder.
- Per-setting quality control (1–100).
- Activation hook with database schema version tracking for future migrations.
- Stop/resume signal for bulk conversion (clean interruption between batches).
- Quality-aware WebP encoding via Imagick (uses the quality setting).

#### Fixed
- Imagick resource leak: `flattenImages()` returns a new object — the original `Imagick` instance is now properly unset before reassignment.
- Bulk stop signal: consolidated to a single authoritative check point in `process_batch()` instead of inconsistent pre/post-batch checks.
- Unused uninstall entries: removed dead individual option deletes (`wpwo_quality`, etc.) — these were never stored under those names.
- Multiple-dot filenames: `wpwo_get_webp_path()` now correctly handles filenames like `photo.2024-01-15.jpg` (was grabbing only `photo` as the name part via `PATHINFO_FILENAME`).
- srcset regex: replaced variable-width lookbehind (broken on some PHP builds) with a fixed-width capturing group; descriptor preservation now works in all return paths.
- WordPress globals in namespace: `get_home_path()` and `insert_with_markers()` now called with `\ ` prefix to prevent namespace resolution failure.
- Missing `misc.php` include: `insert_with_markers()` lives in `wp-admin/includes/misc.php`, not `file.php` — now correctly required.

#### Security
- All image paths validated via `realpath()` against the uploads directory.
- `wp_verify_nonce()` and `current_user_can()` gate all AJAX endpoints.
- `current_user_can('manage_options')` required for settings changes and .htaccess writes.
- CSRF tokens on all settings form submissions.
- Output escaped with `esc_url()`, `esc_html()`, and `esc_attr()` throughout.
- `texturize()` and `convert_chars()` sanitization on upload filenames.
- `application/json` content-type set on AJAX responses.
- No `eval()`, no `unserialize()`, no dynamic SQL.

---

## Upgrade Notice

### 1.0.15
Adds automatic fragment-filter fallback for sites where the WP 6.9+ output buffer is disabled (e.g. Elementor 4.x), plus updated readme metadata and search-friendly FAQs.

### 1.0.14
Faster front-end HTML rewriting and zero front-end capability queries, PHP 8.x Imagick fix, live AVIF bulk counter, and Stop/Reset race-condition fixes.

### 1.0.13
Requires WordPress 6.9. HTML rewriting now uses WordPress's output buffer and sends Vary: Accept. Fewer admin notices.

### 1.0.12
Fixes the inflated "space saved" statistic, AVIF not being generated for already-converted images, the bulk "skipped" counter, and orphaned backup files.

### 1.0.11
Fixes Nginx dual-format fallback, srcset comma parsing, source type attribute rewriting, bulk conversion lock concurrency, backup folder sanitization, and uninstall metadata cleanup.

### 1.0.10
Renames the plugin to "JB Webdev Image Format Converter" (new slug `jbwebdev-image-format-converter`) and all internal `webpavop_`/`WEBPAVOP_` code identifiers per WordPress.org review feedback — reinstall from the new slug if you had a prior build active. Also fixes a bulk-conversion UI bug and a readme length issue.

### 1.0.9
Bug-fix release resolving silent conversion failures on indexed-color images (logos, GIFs) and an admin-notice placement issue. Enable `WP_DEBUG_LOG` to capture conversion-failure detail going forward.

### 1.0.8
Responsive-image hardening release focused on `srcset` correctness and oversized-image reductions in Lighthouse.

### 1.0.7
Adds AVIF output, bulk reset controls, and stronger rewriter/stats/uninstall safety.

### 1.0.6
Feature release adding Lossless PNG conversion, larger-file skip, cleanup on delete, CDN URL support, per-format toggles, and bulk batch settings.

### 1.0.5
Maintenance release decoupling conversion logic and adding upload target collision safeguards.

### 1.0.4
Maintenance release resolving DRY violations and codebase cleanup.

### 1.0.3
Major security and bugfix release. Highly recommended to upgrade immediately.

### 1.0.2
Compatibility and reliability update. Recommended for accurate upload conversion and non-WebP browser fallback behavior.

### 1.0.1
Production hardening release. Re-generate and reapply Apache/Nginx snippets after upgrading.

### 1.0.0
Initial release. No upgrade steps required.

## Release QA

For ship readiness and sign-off, use:

- `docs/qa-smoke-test-matrix-1.0.7.md`
- `docs/release-checklist-1.0.7.md`

Historical checklists for older releases are kept in `docs/` with their version suffix.
