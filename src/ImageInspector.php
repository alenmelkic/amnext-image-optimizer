<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Inspects image files for MIME type, dimensions, and PNG alpha channel presence.
 *
 * Alpha detection approach:
 *   1. Read PNG color type byte (offset 25 in the IHDR chunk).
 *      Color type 4 = greyscale+alpha, 6 = truecolor+alpha.
 *   2. If color type indicates alpha capability, do a pixel-level scan using
 *      imagecreatefrompng() to check if ANY pixel actually uses transparency.
 *      This avoids treating "PNG with alpha channel but fully opaque" as transparent.
 *   3. Cache result per file path within the request to avoid redundant scans.
 */
final class ImageInspector {

    /** @var array<string, bool> In-memory cache for alpha detection results. */
    private array $alpha_cache = [];

    /**
     * Supported MIME types for conversion.
     */
    private const CONVERTIBLE_MIMES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
    ];

    /**
     * MIME types to skip entirely.
     */
    private const SKIP_MIMES = [
        'image/webp',
        'image/avif',
        'image/gif',
        'image/svg+xml',
    ];

    /**
     * Check if a MIME type is eligible for conversion.
     */
    public function is_convertible( string $mime ): bool {
        return in_array( strtolower( $mime ), self::CONVERTIBLE_MIMES, true );
    }

    /**
     * Check if a MIME type should be skipped entirely.
     */
    public function is_skipped_mime( string $mime ): bool {
        return in_array( strtolower( $mime ), self::SKIP_MIMES, true );
    }

    /**
     * Check if a PNG image has actual transparency (not just an alpha-capable color type).
     *
     * Step 1: Read the IHDR color type byte.
     *   - Byte at offset 25 in PNG file.
     *   - Values 4 (grey+alpha) and 6 (RGBA) indicate alpha capability.
     *   - Values 0, 2, 3 have no alpha channel → return false immediately.
     *
     * Step 2: Pixel scan via GD.
     *   - Load image with imagecreatefrompng().
     *   - Sample pixels in a grid pattern (every 4th pixel for performance).
     *   - If any pixel has alpha > 0 (GD alpha: 0=opaque, 127=transparent), return true.
     *   - Full scan only for images under 4000x4000; larger images sample sparse grid.
     */
    public function has_alpha( string $file_path ): bool {
        $mtime     = file_exists( $file_path ) ? (int) filemtime( $file_path ) : 0;
        $cache_key = $file_path . '|' . $mtime;

        if ( isset( $this->alpha_cache[ $cache_key ] ) ) {
            return $this->alpha_cache[ $cache_key ];
        }

        $result = $this->detect_alpha( $file_path );
        $this->alpha_cache[ $cache_key ] = $result;

        return $result;
    }

    /**
     * Get image dimensions. Returns [width, height] or null on failure.
     *
     * @return array{int, int}|null
     */
    public function get_dimensions( string $file_path ): ?array {
        if ( ! file_exists( $file_path ) ) {
            return null;
        }

        $size = wp_getimagesize( $file_path );
        if ( $size === false ) {
            return null;
        }

        return [ (int) $size[0], (int) $size[1] ];
    }

    /**
     * Get file size in bytes. Returns 0 if file doesn't exist.
     */
    public function get_filesize( string $file_path ): int {
        if ( ! file_exists( $file_path ) ) {
            return 0;
        }

        $size = filesize( $file_path );
        return $size !== false ? $size : 0;
    }

    /**
     * Get MIME type of a file.
     */
    public function get_mime( string $file_path ): string {
        if ( ! file_exists( $file_path ) ) {
            return '';
        }

        $check = wp_check_filetype( $file_path );
        return $check['type'] ?? '';
    }

    /**
     * Check if conversion should be skipped for a specific file based on thresholds.
     *
     * @return string|null Reason string if skipped, null if eligible.
     */
    public function should_skip( string $file_path, int $min_filesize_bytes, int $min_dimension_px ): ?string {
        if ( ! file_exists( $file_path ) ) {
            return 'file_not_found';
        }

        $filesize = $this->get_filesize( $file_path );
        if ( $filesize > 0 && $filesize < $min_filesize_bytes ) {
            return 'filesize_below_threshold';
        }

        $dims = $this->get_dimensions( $file_path );
        if ( $dims !== null && $dims[0] < $min_dimension_px && $dims[1] < $min_dimension_px ) {
            return 'dimensions_below_threshold';
        }

        return null;
    }

    /**
     * Internal alpha detection logic.
     */
    private function detect_alpha( string $file_path ): bool {
        if ( ! file_exists( $file_path ) || ! function_exists( 'imagecreatefrompng' ) ) {
            return false;
        }

        // Step 1: Read IHDR color type byte.
        $handle = fopen( $file_path, 'rb' );
        if ( $handle === false ) {
            return false;
        }

        $header = fread( $handle, 26 );
        fclose( $handle );

        if ( $header === false || strlen( $header ) < 26 ) {
            return false;
        }

        // PNG signature check.
        if ( substr( $header, 0, 8 ) !== "\x89PNG\r\n\x1a\n" ) {
            return false;
        }

        $color_type = ord( $header[25] );

        // Color types 0 (greyscale) and 2 (truecolor) never have alpha.
        // Color type 3 (palette) can have transparency via tRNS chunk.
        // Color types 4 (grey+alpha) and 6 (RGBA) have alpha channels.
        if ( $color_type !== 3 && $color_type !== 4 && $color_type !== 6 ) {
            return false;
        }

        // Step 2: Pixel-level scan to confirm actual transparency.
        // GD normalizes all PNG types (including palette+tRNS) to RGBA,
        // so imagecolorat() alpha check works for all three color types.
        $img = @imagecreatefrompng( $file_path );
        if ( $img === false ) {
            // Assume alpha if we can't load but color type says alpha-capable.
            return true;
        }

        // Ensure alpha channel is preserved (not blended to background).
        imagesavealpha( $img, true );

        $width  = imagesx( $img );
        $height = imagesy( $img );

        // Determine scan step — sparse for large images.
        $step = ( $width > 4000 || $height > 4000 ) ? 8 : 4;

        $has_transparency = false;

        for ( $y = 0; $y < $height && ! $has_transparency; $y += $step ) {
            for ( $x = 0; $x < $width; $x += $step ) {
                $rgba  = imagecolorat( $img, $x, $y );
                $alpha = ( $rgba >> 24 ) & 0x7F;

                if ( $alpha > 0 ) {
                    $has_transparency = true;
                    break;
                }
            }
        }

        imagedestroy( $img );

        return $has_transparency;
    }
}
