# amNext Image Optimizer — Installation Guide

## Server Prerequisites

### PHP 8.1+ with GD extension
```bash
php -v                     # Verify PHP version
php -m | grep gd           # Verify GD is loaded
```

### cwebp (WebP encoder)
```bash
sudo apt install webp
cwebp -version             # Should output e.g. "1.3.2"
which cwebp                # Should output /usr/bin/cwebp
```

### avifenc (AVIF encoder)
```bash
sudo apt install libavif-bin
avifenc --version           # Should output e.g. "Version: 1.0.4 ..."
which avifenc               # Should output /usr/bin/avifenc
```

### Real server cron (REQUIRED in production, v0.4.0+)
Since v0.4.0 the plugin uses its own serial queue runner + self-healing
watchdog on top of wp-cron. wp-cron only fires on site traffic — on a
headless site the WP admin gets little traffic, so conversions can lag for
minutes or stall. Fix this with a real cron job.

**CloudPanel / any Linux server:**

1. Add a cron entry for the site user (CloudPanel: Sites → your WP site →
   Cron Jobs, or `crontab -e -u <site-user>`):

   ```
   * * * * * curl -s 'https://admin.radiovkladusa.ba/wp-cron.php?doing_wp_cron' >/dev/null 2>&1
   ```

2. Disable traffic-triggered wp-cron in `wp-config.php` (avoids double runs):

   ```php
   define( 'DISABLE_WP_CRON', true );
   ```

With this in place: uploads convert within ~1 minute, the watchdog runs every
5 minutes (requeues jobs whose worker died, finalizes half-committed
metadata), and failed conversions retry up to 3 times before surfacing in
the dashboard's Recent Errors.

**Local by Flywheel (dev):** not needed — admin/dashboard traffic triggers
wp-cron often enough; the dashboard's 5-second status polling also spawns it.

### Action Scheduler
No longer used. v0.4.0+ ships its own queue (the status table) — Action
Scheduler is ignored even if installed.

## Installation

### Option A: Upload via WP Admin
1. Download `amnext-image-optimizer-v0.1.0.zip`
2. Go to **Plugins → Add New → Upload Plugin**
3. Upload the zip, click **Install Now**, then **Activate**

### Option B: Manual Upload
```bash
# Copy plugin folder to your WP installation
cp -r amnext-image-optimizer/ /path/to/wp-content/plugins/

# Or if deploying to a specific server:
scp -r amnext-image-optimizer/ user@server:/var/www/wp-content/plugins/
```

### Option C: Local Dev (CyberPanel / OpenLiteSpeed)
```bash
# Copy to local WP plugins folder
cp -r amnext-image-optimizer/ "D:/WP_LocalServer/headless/app/public/wp-content/plugins/"
```

## First-Run Checklist

1. **Activate** the plugin in WP Admin → Plugins
2. Go to **Settings → amNext Image Optimizer**
3. **Verify binaries:** Both cwebp and avifenc should show green "Available" with version numbers
4. **Review settings:** Default quality (AVIF 65, WebP 80) is good for most news sites
5. **Test single image:** Upload one JPEG via Media Library, then check:
   - Settings page shows 1 pending → processing → done
   - `.avif` and `.webp` files appear next to the original in `wp-content/uploads/`
6. **Test REST API:**
   ```bash
   curl -s https://your-site.com/wp-json/amnext-io/v1/status | jq .
   curl -s https://your-site.com/wp-json/amnext-io/v1/variants/42 | jq .
   ```

## 5-Image Test Plan

Before running a full batch, test with 5 diverse images:

| # | Type | Expected Result |
|---|------|-----------------|
| 1 | Large JPEG (>500KB, 2000px+) | Both .avif and .webp generated, significant size savings |
| 2 | Small JPEG (<10KB, 100px) | Skipped — below filesize threshold |
| 3 | PNG with transparency (logo) | .avif lossy + .webp **lossless** (preserves alpha) |
| 4 | PNG without transparency | .avif lossy + .webp **lossy** (no alpha = lossy is fine) |
| 5 | Medium JPEG (~100KB) | Both variants generated for all sizes (full, medium, thumbnail, etc.) |

After each upload, verify:
- Admin dashboard counts update correctly
- Files exist on disk: `ls wp-content/uploads/2026/05/test-image.*`
- REST endpoint returns variants: `curl .../amnext-io/v1/variants/{id}`

## Running Full Batch

1. Click **Start Batch** in the admin dashboard
2. Monitor progress bar (polls every 5 seconds)
3. Large libraries (1000+ images): expect 1-3 hours depending on server
4. You can **Stop Batch** at any time — resume later picks up unconverted items
5. Check **Recent Errors** section for any failures
6. Use **Retry Failed** to re-attempt failed conversions

## Disk Space Estimate

For a typical news site with JPEG photos:
- AVIF variants: ~30-50% of original file size
- WebP variants: ~50-70% of original file size
- **Total disk increase: ~25-35%** over originals

Example: 10GB media library → expect ~2.5-3.5GB additional for variants.

## Troubleshooting

### Binary not detected
```bash
# Check if binaries are accessible by the web server user
sudo -u www-data cwebp -version
sudo -u www-data avifenc --version

# If permission denied, check binary permissions
ls -la /usr/bin/cwebp /usr/bin/avifenc
```

### proc_open disabled
Some hosts disable `proc_open` in PHP. Check:
```bash
php -i | grep disable_functions
```
If `proc_open` is listed, contact your host or edit `php.ini`:
```ini
; Remove proc_open from disable_functions
disable_functions = ...
```

### Conversion fails with timeout
Increase the per-image timeout in the plugin source (default: 30s).
For very large images (10000px+), consider increasing to 60s.

### Batch seems stuck
1. Check **Recent Errors** in the admin dashboard
2. Check PHP error log: `tail -f /var/log/php_errors.log | grep amnext-io`
3. Try **Stop Batch** → **Retry Failed** → **Start Batch**
4. If using wp-cron fallback, ensure cron is running:
   ```bash
   curl https://your-site.com/wp-cron.php
   ```

### Variants not showing in REST API
- Verify files exist on disk: `ls *.avif *.webp` in the uploads folder
- Clear any object cache: `wp cache flush`
- Check that the attachment ID is correct and is an image type

### WebP as Primary (v0.3.0+)
When `primary_webp_with_archive` is enabled (default), after conversion:
- WP metadata is rewritten to point at `.webp` files
- Original JPG/PNG is moved to `/uploads/originals/`
- Media Library shows WebP natively
- Edit Image works on WebP (requires WP 5.8+ with GD or Imagick WebP support)

To verify your server supports WebP editing:
```php
// In wp-admin, check Imagick WebP support:
$imagick = new Imagick();
var_dump(in_array('WEBP', $imagick->queryFormats()));
```

### Upgrading from v0.2.x to v0.3.0
v0.3.0 changes the attachment metadata strategy. To upgrade:
1. Deactivate old plugin version
2. Upload and activate v0.3.0
3. **Clear Status Table** in Settings
4. Delete old variants: `find wp-content/uploads -name "*.avif" -o -name "*.webp" | xargs rm`
5. **Start Batch** — this will regenerate sizes, convert, rewrite metadata, and archive originals
6. After batch completes: verify Media Library shows WebP thumbnails
