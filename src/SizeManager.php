<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Manages custom image sizes for the amnext headless pipeline.
 *
 * Registers 5 custom sizes (all proportional, no hard crop) and optionally
 * disables WordPress default sizes (thumbnail, medium, large, etc.).
 *
 * Size strategy:
 *   amnext_max      — 1440×1080 — hero images, full-width on desktop
 *   amnext_standard — 1200×900  — standard article images
 *   amnext_tablet   —  980×735  — tablet breakpoint
 *   amnext_mobile   —  480×360  — mobile breakpoint
 *   amnext_small    —  150×113  — thumbnails, author avatars, tiny previews
 *
 * All sizes use crop=false (proportional fit within bounding box).
 */
final class SizeManager {

    /**
     * Maximum dimension for the "full" display size.
     * The true original is archived; the working full-size is resized to this bounding box.
     */
    public const FULL_MAX_WIDTH  = 1440;
    public const FULL_MAX_HEIGHT = 1080;

    /**
     * Size definitions: slug => [width, height].
     * Crop is always false for all sizes.
     */
    private const SIZES = [
        'amnext_max'      => [ 1440, 1080 ],
        'amnext_standard' => [ 1200, 900 ],
        'amnext_tablet'   => [ 980, 735 ],
        'amnext_mobile'   => [ 480, 360 ],
        'amnext_small'    => [ 150, 113 ],
    ];

    /**
     * WordPress default sizes that we can disable.
     */
    private const WP_DEFAULT_SIZES = [
        'thumbnail',
        'medium',
        'medium_large',
        'large',
        '1536x1536',
        '2048x2048',
    ];

    /**
     * Map from internal slug to clean API key (strip amnext_ prefix).
     */
    private const API_KEY_MAP = [
        'amnext_max'      => 'max',
        'amnext_standard' => 'standard',
        'amnext_tablet'   => 'tablet',
        'amnext_mobile'   => 'mobile',
        'amnext_small'    => 'small',
    ];

    /**
     * Register hooks for size management.
     */
    public function register(): void {
        // Register custom sizes early, after theme has set up its sizes.
        add_action( 'after_setup_theme', [ $this, 'register_sizes' ], 99 );

        // Set JPEG quality to 95 for WP-generated intermediates. These are conversion
        // sources for avifenc/cwebp, not final output — the converters handle compression.
        // WP default (82) loses quality before the converter even starts.
        add_filter( 'wp_editor_set_quality', [ $this, 'set_intermediate_quality' ], 99, 2 );

        // Conditionally disable WP default sizes + scaled images.
        $settings = get_option( 'amnext_io_settings', [] );
        if ( $settings['disable_default_sizes'] ?? true ) {
            // Whitelist: only amnext_* sizes survive, everything else stripped.
            add_filter( 'intermediate_image_sizes_advanced', [ $this, 'filter_image_sizes' ], 99 );

            // Disable WP 5.3+ "-scaled" auto-resize (big_image_size_threshold).
            // amnext_max at 1440px already handles large images.
            add_filter( 'big_image_size_threshold', '__return_false' );
        }
    }

    /**
     * Register our 5 custom image sizes via add_image_size().
     */
    public function register_sizes(): void {
        self::register_sizes_static();
    }

    /**
     * Static variant for use during plugin activation (before instance exists).
     */
    public static function register_sizes_static(): void {
        foreach ( self::SIZES as $slug => [ $width, $height ] ) {
            add_image_size( $slug, $width, $height, false );
        }
    }

    /**
     * Set JPEG quality to 95 for WP-generated intermediates.
     *
     * These are temporary conversion sources — avifenc/cwebp will compress them.
     * WP default q82 introduces generation loss BEFORE the converter runs.
     *
     * @param int    $quality  Current quality.
     * @param string $mime_type MIME type being saved.
     * @return int Adjusted quality.
     */
    public function set_intermediate_quality( int $quality, string $mime_type ): int {
        if ( $mime_type === 'image/jpeg' ) {
            return 95;
        }
        return $quality;
    }

    /**
     * Filter intermediate_image_sizes_advanced — whitelist approach.
     *
     * ONLY amnext_* sizes are kept. Everything else (WP defaults, theme sizes,
     * plugin sizes) is stripped. This is bulletproof regardless of what other
     * code registers.
     *
     * @param array<string, array> $sizes Size definitions from WP.
     * @return array<string, array> Filtered sizes — only amnext_* keys.
     */
    public function filter_image_sizes( array $sizes ): array {
        $allowed = array_flip( self::get_size_slugs() );
        return array_intersect_key( $sizes, $allowed );
    }

    /**
     * Get the list of amnext size slugs (without 'full').
     *
     * @return string[]
     */
    public static function get_size_slugs(): array {
        return array_keys( self::SIZES );
    }

    /**
     * Get full size definitions.
     *
     * @return array<string, array{int, int}> slug => [width, height]
     */
    public static function get_size_definitions(): array {
        return self::SIZES;
    }

    /**
     * Check if a size name is one of our managed sizes or 'full'.
     */
    public static function is_managed_size( string $size_name ): bool {
        return $size_name === 'full' || isset( self::SIZES[ $size_name ] );
    }

    /**
     * Check if a size is an intermediate amnext_* size (not full).
     */
    public static function is_amnext_intermediate( string $size_name ): bool {
        return isset( self::SIZES[ $size_name ] );
    }

    /**
     * Map a WP size slug to a clean API key for REST responses.
     *
     * amnext_max → max, amnext_standard → standard, etc.
     * 'full' passes through as 'full'.
     */
    public static function to_api_key( string $size_name ): string {
        return self::API_KEY_MAP[ $size_name ] ?? $size_name;
    }

    /**
     * Get the WP default size names (for cleanup purposes).
     *
     * @return string[]
     */
    public static function get_wp_default_sizes(): array {
        return self::WP_DEFAULT_SIZES;
    }
}
