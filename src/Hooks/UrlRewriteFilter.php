<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Hooks;

use AMNext\ImageOptimizer\OriginalsArchiver;

/**
 * Safety-net URL rewriter for edge cases where WP resolves a missing file.
 *
 * With the "WebP as primary" strategy (MetadataRewriter), most URLs already
 * point at existing .webp files. This filter catches remaining edge cases:
 *   - Legacy attachments not yet re-batched (still referencing .jpg)
 *   - Deleted intermediates with no metadata rewrite yet
 *   - Cached URLs in plugins/themes
 *
 * Resolution order when file doesn't exist:
 *   1. Archived original (/uploads/originals/...) — native JPG for Library
 *   2. WebP variant (.jpg.webp)
 *   3. AVIF variant (.jpg.avif)
 *
 * Active on both frontend and admin.
 */
final class UrlRewriteFilter {

    /** @var array<string, string|null> Per-request resolve cache. */
    private static array $resolve_cache = [];

    /** @var array<string, bool> Per-request file_exists cache. */
    private static array $exists_cache = [];

    private OriginalsArchiver $archiver;

    public function __construct( OriginalsArchiver $archiver ) {
        $this->archiver = $archiver;
    }

    public function register(): void {
        add_filter( 'wp_get_attachment_image_src', [ $this, 'filter_image_src' ], 99, 4 );
        add_filter( 'wp_get_attachment_url', [ $this, 'filter_attachment_url' ], 99, 2 );
        add_filter( 'wp_prepare_attachment_for_js', [ $this, 'filter_attachment_for_js' ], 99, 3 );
    }

    /**
     * @param array|false $image
     */
    public function filter_image_src( $image, int $attachment_id, $size, bool $icon ) {
        if ( ! is_array( $image ) || empty( $image[0] ) ) {
            return $image;
        }

        $rewritten = $this->resolve_url( $image[0] );
        if ( $rewritten !== null ) {
            $image[0] = $rewritten;
        }

        return $image;
    }

    public function filter_attachment_url( string $url, int $attachment_id ): string {
        return $this->resolve_url( $url ) ?? $url;
    }

    /**
     * Rewrite URLs in Media Library JS data.
     */
    public function filter_attachment_for_js( array $response, $attachment, $meta ): array {
        if ( ! empty( $response['url'] ) ) {
            $rewritten = $this->resolve_url( $response['url'] );
            if ( $rewritten !== null ) {
                $response['url'] = $rewritten;
            }
        }

        if ( ! empty( $response['sizes'] ) && is_array( $response['sizes'] ) ) {
            foreach ( $response['sizes'] as &$size_data ) {
                if ( ! empty( $size_data['url'] ) ) {
                    $rewritten = $this->resolve_url( $size_data['url'] );
                    if ( $rewritten !== null ) {
                        $size_data['url'] = $rewritten;
                    }
                }
            }
            unset( $size_data );
        }

        return $response;
    }

    /**
     * Resolve a URL to an existing file.
     *
     * @return string|null Rewritten URL, or null if file exists or can't resolve.
     */
    private function resolve_url( string $url ): ?string {
        if ( ! preg_match( '/\.(jpe?g|png)$/i', $url ) ) {
            return null;
        }

        if ( array_key_exists( $url, self::$resolve_cache ) ) {
            return self::$resolve_cache[ $url ];
        }

        $path = $this->url_to_path( $url );
        if ( $path === null ) {
            self::$resolve_cache[ $url ] = null;
            return null;
        }

        // File exists — no rewrite.
        if ( $this->exists_cached( $path ) ) {
            self::$resolve_cache[ $url ] = null;
            return null;
        }

        // 1. Check archived original.
        $archive_path = $this->archiver->get_archive_path( $path );
        if ( $this->exists_cached( $archive_path ) ) {
            $result = $this->path_to_url( $archive_path );
            self::$resolve_cache[ $url ] = $result;
            return $result;
        }

        // 2. Check .webp variant.
        if ( $this->exists_cached( $path . '.webp' ) ) {
            $result = $url . '.webp';
            self::$resolve_cache[ $url ] = $result;
            return $result;
        }

        // 3. Check .avif variant.
        if ( $this->exists_cached( $path . '.avif' ) ) {
            $result = $url . '.avif';
            self::$resolve_cache[ $url ] = $result;
            return $result;
        }

        self::$resolve_cache[ $url ] = null;
        return null;
    }

    private function url_to_path( string $url ): ?string {
        $upload_dir  = wp_get_upload_dir();
        $upload_base = wp_normalize_path( $upload_dir['basedir'] );
        $candidate   = null;

        if ( strpos( $url, $upload_dir['baseurl'] ) === 0 ) {
            $relative  = substr( $url, strlen( $upload_dir['baseurl'] ) );
            $candidate = wp_normalize_path( $upload_dir['basedir'] . $relative );
        } else {
            $uploads_rel = '/wp-content/uploads/';
            $pos = strpos( $url, $uploads_rel );
            if ( $pos !== false ) {
                $relative  = substr( $url, $pos + strlen( $uploads_rel ) );
                $candidate = wp_normalize_path( $upload_dir['basedir'] . '/' . $relative );
            }
        }

        // Reject path traversal — result must stay within uploads base directory.
        if ( $candidate !== null && strpos( $candidate, $upload_base ) !== 0 ) {
            return null;
        }

        return $candidate;
    }

    private function path_to_url( string $path ): ?string {
        $upload_dir = wp_get_upload_dir();
        $base_dir   = wp_normalize_path( $upload_dir['basedir'] );
        $normalized = wp_normalize_path( $path );

        if ( strpos( $normalized, $base_dir ) === 0 ) {
            return $upload_dir['baseurl'] . substr( $normalized, strlen( $base_dir ) );
        }

        return null;
    }

    private function exists_cached( string $path ): bool {
        if ( ! isset( self::$exists_cache[ $path ] ) ) {
            self::$exists_cache[ $path ] = file_exists( $path );
        }

        return self::$exists_cache[ $path ];
    }
}
