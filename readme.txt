=== amNext Image Optimizer ===
Contributors: amenmelkic
Tags: image optimization, avif, webp, headless, next.js
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generates AVIF and WebP variants alongside original uploads for headless Next.js image optimization.

== Description ==

amNext Image Optimizer generates optimized AVIF and WebP image variants for every upload in your WordPress media library. Designed for headless WordPress setups where Next.js serves the frontend via a proxy.

**Key features:**

* Generates AVIF (lossy q65) and WebP (lossy q80 / lossless for transparent PNGs)
* Originals are NEVER modified or deleted
* Auto-converts new uploads via Action Scheduler (async, non-blocking)
* Batch converts existing media library
* REST API for headless frontends to discover variant URLs
* Smart PNG alpha detection — lossless WebP only when actual transparency exists
* Skips tiny images below configurable thresholds
* Uses system cwebp and avifenc binaries (no PHP-level encoding)

== Installation ==

1. Ensure `cwebp` and `avifenc` are installed on your server (`apt install webp libavif-bin`)
2. Upload the plugin folder to `/wp-content/plugins/`
3. Activate via Plugins admin
4. Go to Settings → amNext Image Optimizer
5. Verify binary detection shows green status
6. Test on a single image before running batch

== Changelog ==

= 0.1.0 =
* Initial release — safe v0.1, additive only
