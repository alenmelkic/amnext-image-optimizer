=== amNext Image Optimizer ===
Contributors: alenmelkic
Tags: webp, avif, image-optimization, headless, performance
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 0.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generate AVIF and WebP variants alongside originals for headless WordPress + Next.js stacks.

== Description ==

**amNext Image Optimizer** generates optimized AVIF and WebP image variants for every upload in your WordPress media library. Designed specifically for headless WordPress setups where Next.js serves the frontend.

= How It Works =

When you upload an image (JPEG or PNG), the plugin generates `.avif` and `.webp` variants alongside the original for every registered image size. Originals are **never** modified or deleted.

Your Next.js frontend queries the REST API to discover variant paths and serves them via `<picture>` elements for optimal browser support.

= Key Features =

* **AVIF + WebP generation** using system `avifenc` and `cwebp` binaries (fast, native)
* **Smart PNG handling** — lossless WebP for transparent PNGs, lossy for opaque
* **Originals untouched** — variants live alongside as `.jpg.avif`, `.jpg.webp`
* **Async processing** — new uploads convert via Action Scheduler (non-blocking)
* **Batch converter** — process your entire existing media library with progress tracking
* **REST API** — `/amnext-io/v1/variants/{id}` returns relative paths for headless frontends
* **Skip rules** — configurable thresholds to skip tiny images (saves CPU)
* **Admin dashboard** — binary status, quality sliders, live progress, error log

= Architecture =

* **Layer 1 — Generation:** Converters + BatchProcessor + UploadHook
* **Layer 2 — Discovery:** VariantResolver (attachment + size -> paths)
* **Layer 3 — Delivery:** REST API endpoints + WP Media filter

= v0.1 Scope (Safe / Additive Only) =

This is a "safe v0.1" release: additive only, zero destructive operations. It generates variant files alongside originals and exposes them via REST API.

= Future v0.2 Plans =

* HTML rewriting for standalone mode (auto `<picture>` injection without Next.js)
* OG/social image format negotiation
* CDN-aware cache headers
* WP-CLI commands for batch operations

== Installation ==

= Server Requirements =

1. **PHP 8.1+** with GD extension
2. **WordPress 6.4+**
3. **cwebp** binary (for WebP conversion):
   `sudo apt install webp`
4. **avifenc** binary (for AVIF conversion):
   `sudo apt install libavif-bin`
5. **Action Scheduler** plugin recommended (bundled with WooCommerce, or install standalone)

= Install Steps =

1. Upload the `amnext-image-optimizer` folder to `/wp-content/plugins/`
2. Activate the plugin via Plugins admin
3. Go to **Settings -> amNext Image Optimizer**
4. Verify binary detection shows green checkmarks for cwebp and avifenc
5. Test on a single image upload before running batch conversion
6. Use "Start Batch" to process existing media library

== Frequently Asked Questions ==

= Does this delete or modify my original images? =

No. Originals are never touched. The plugin only adds `.avif` and `.webp` files alongside them.

= What happens if I deactivate the plugin? =

Scheduled jobs are cancelled, but all data (DB table, settings, variant files) is preserved. Reactivating picks up where it left off.

= What happens if I delete (uninstall) the plugin? =

The DB table and plugin options are removed. Variant files on disk are **not** automatically deleted. You can remove them manually:
`find wp-content/uploads -name "*.avif" -o -name "*.webp" | xargs rm`

= Why are some images skipped? =

Images below the configured thresholds (default: <10KB or both dimensions <200px) are skipped to save CPU. Check the "Skipped Items" section in the admin dashboard for details.

= How does the Next.js frontend use this? =

Query `GET /wp-json/amnext-io/v1/variants/{attachment_id}` to get relative paths:
`{ "full": { "avif": "/wp-content/uploads/2026/04/photo.jpg.avif", "webp": "...", "width": 1200, "height": 800 } }`

Use these paths in a `<picture>` element with `<source>` tags for AVIF and WebP.

= Does this work without Next.js? =

In v0.1, the plugin generates variants and exposes them via REST API. It does not rewrite HTML output. v0.2 will add standalone HTML rewriting for non-headless setups.

= What if cwebp or avifenc is not installed? =

The plugin gracefully disables the corresponding format. Check Settings -> amNext Image Optimizer for binary status. Only the available format(s) will be used.

== Changelog ==

= 0.4.1 =
* **Fix:** Settings migration for installs upgraded in place — v0.4.0 renamed archive_originals → primary_webp_with_archive but never seeded the new key on existing installs, so MetadataRewriter silently no-oped (variants on disk, metadata forever .jpg). Upgrader now migrates the legacy value (default: enabled).
* **New:** ContentImageFilter — the_content filter wraps classic-editor <img> tags in <picture> with AVIF/WebP sources. Every variant URL is gated on file_exists(); already-webp images gain their missing AVIF source; dead .jpg URLs (deleted intermediates) are repointed at their .webp variant. Idempotent — images already inside <picture> are never re-wrapped.

= 0.3.2 =
* **Security:** Switch proc_open to array mode — bypasses shell entirely, eliminates all shell injection surface
* **Security:** Validate binary paths in settings — basename must match cwebp/avifenc, absolute path required
* **Security:** Strip filesystem paths from public /status REST endpoint (only shown to manage_options users)
* **Security:** Path traversal protection in VariantResolver, UrlRewriteFilter, and OriginalsArchiver
* **Security:** Atomic batch start lock via add_option() prevents race conditions
* **Security:** Cleanup-orphaned endpoint: mutex via transient, 50K file safety cap, symlink skip
* **Security:** Dedicated nonce for AJAX clear_status action (was using shared wp_rest nonce)
* **Security:** Strip full paths from error messages stored in DB — only basename exposed
* **Security:** Validate which/where resolved paths (reject traversal, verify is_file)
* All SQL queries with interpolated table name annotated with safety comments

= 0.3.1 =
* Resize full-size original to max 1440x1080 bounding box before AVIF/WebP conversion
* True full-resolution original archived to /uploads/originals/ BEFORE resize (preserves untouched)
* Significantly reduces AVIF/WebP file sizes for large uploads (e.g. 4000px → 1440px source)
* Archive uses copy (not move) — ConversionJob still needs file for resize + convert pipeline
* SizeManager exposes FULL_MAX_WIDTH/FULL_MAX_HEIGHT constants (1440/1080)
* amnext_small confirmed at 150x113 (meets WCAG 2.5.8 minimum touch target 44x44px)

= 0.3.0 =
* **Breaking:** "WebP as primary" strategy — WP metadata rewritten to use .webp as primary file
* New: MetadataRewriter updates _wp_attached_file, metadata sizes, and post_mime_type to image/webp
* New: Setting renamed: archive_originals → primary_webp_with_archive (default: true)
* Media Library natively displays WebP — no more broken thumbnails
* Edit Image works on WebP files (WP 5.8+ with GD/Imagick)
* WP REST API, sitemaps, OG scrapers all serve .webp natively
* AVIF variants available via /amnext-io/v1/variants/{id} REST endpoint
* VariantResolver handles both pre-rewrite (JPG primary) and post-rewrite (WebP primary) states
* DeleteHook handles cleanup of .avif, .webp variants AND archived originals
* ConversionJob order: convert → cleanup intermediates → rewrite metadata → archive original

= 0.2.3 =
* Fix: Media Library broken thumbnails when archive_originals enabled
* UrlRewriteFilter now active on both frontend AND admin (removed is_admin skip)
* New filter: wp_prepare_attachment_for_js — rewrites all size URLs for Media Library modal
* URL resolution order: archived original (JPG) first, then WebP, then AVIF
* UrlRewriteFilter now accepts OriginalsArchiver for archive path resolution
* Known limitation: WP "Edit Image" unavailable when original is archived

= 0.2.2 =
* Fix: Intermediate JPG/PNG now deleted when conversion is skipped (e.g. below filesize threshold)
* cleanup_intermediates() treats 'skipped' as terminal state alongside 'done'
* Disk-check guard only applies to 'done' variants (skipped = no variant expected)

= 0.2.1 =
* Fix: Disable WP 5.3+ "-scaled" auto-resize (big_image_size_threshold) when default sizes disabled
* Fix: Whitelist-based size filtering — only amnext_* sizes survive regardless of theme/plugin registrations
* New: Archive originals to /uploads/originals/ after successful AVIF + WebP conversion (configurable)
* New: archive_originals setting (default: true) — moves full-size JPG/PNG to separate folder
* UrlRewriteFilter now handles archived originals (rewrites URLs to AVIF/WebP variants)
* DeleteHook cleans up archived originals on attachment deletion

= 0.2.0 =
* **Breaking:** Custom image size strategy — 5 amnext_* sizes (max 1440x1080, standard 1200x900, tablet 980x735, mobile 480x360, small 150x113)
* Optionally disable WordPress default image sizes (thumbnail, medium, large)
* Cleanup legacy WP sizes during batch processing (configurable)
* Intermediate JPG/PNG deleted after successful AVIF + WebP conversion
* Batch processor regenerates amnext_* sizes for legacy uploads via wp_get_image_editor()
* URL rewrite filter for backward compatibility (deleted intermediates resolve to AVIF/WebP)
* Cleanup Orphaned Files admin action — removes stale .avif/.webp that don't match amnext_* sizes
* REST API: /variants/{id} now returns clean keys (max, standard, tablet, mobile, small, full)
* REST API: new POST /cleanup-orphaned endpoint
* Fix: cwebp detection — uses `-version` (single dash) instead of `--version`
* Fix: avifenc quality — uses `-q` flag instead of deprecated `--min`/`--max`
* Fix: avifenc strips ICC/EXIF/XMP metadata (prevents bloated output)
* Fix: Windows support — `where` command for binary detection, PHP_OS_FAMILY check

= 0.1.0 =
* Initial release — safe v0.1, additive only
* AVIF generation via avifenc (lossy q65, configurable)
* WebP generation via cwebp (lossy q80, lossless for transparent PNGs)
* Auto-convert new uploads via Action Scheduler (wp-cron fallback)
* Batch convert existing media library with progress tracking
* REST API: /status, /variants/{id}, /batch/start, /batch/stop, /batch/retry-failed
* Admin dashboard with binary detection, quality settings, live progress
* Smart skip rules for tiny images
* PNG alpha detection (IHDR byte + GD pixel scan)
* Cleanup on attachment deletion (removes variants + DB rows)
* amnext_optimized_formats field added to /wp/v2/media responses
