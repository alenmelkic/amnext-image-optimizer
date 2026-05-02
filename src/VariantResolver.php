<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Layer 2 — Discovery.
 *
 * Resolves attachment + size → absolute file paths and relative URLs for variants.
 * This is the bridge between Generation (L1) and Delivery (L3).
 * v0.2 HtmlRewriter will reuse this same service.
 *
 * Naming convention:
 *   original: /uploads/2026/04/photo.jpg
 *   avif:     /uploads/2026/04/photo.jpg.avif
 *   webp:     /uploads/2026/04/photo.jpg.webp
 */
final class VariantResolver {

    /**
     * Get the absolute filesystem path for a variant.
     */
    public function get_variant_path( string $original_path, string $format ): string {
        return wp_normalize_path( $original_path . '.' . $format );
    }

    /**
     * Check if a variant file exists on disk.
     */
    public function variant_exists( string $original_path, string $format ): bool {
        return file_exists( $this->get_variant_path( $original_path, $format ) );
    }

    /**
     * Check if a variant is newer than its source file.
     */
    public function variant_is_current( string $original_path, string $format ): bool {
        $variant_path = $this->get_variant_path( $original_path, $format );

        if ( ! file_exists( $variant_path ) || ! file_exists( $original_path ) ) {
            return false;
        }

        return filemtime( $variant_path ) >= filemtime( $original_path );
    }

    /**
     * Get the relative URL path for a variant (starting with /wp-content/).
     * CRITICAL: Never returns absolute URLs — keeps admin domain hidden.
     */
    public function get_variant_relative_url( string $original_path, string $format ): ?string {
        $variant_path = $this->get_variant_path( $original_path, $format );

        if ( ! file_exists( $variant_path ) ) {
            return null;
        }

        // Convert absolute path to relative /wp-content/... path.
        $content_dir = wp_normalize_path( WP_CONTENT_DIR );
        $normalized  = wp_normalize_path( $variant_path );

        if ( strpos( $normalized, $content_dir ) !== 0 ) {
            return null;
        }

        $relative = substr( $normalized, strlen( $content_dir ) );
        return '/wp-content' . $relative;
    }

    /**
     * Get the absolute file path for an attachment's specific size.
     *
     * @param int    $attachment_id WP attachment ID.
     * @param string $size_name     WP image size name ('full', 'thumbnail', 'medium', etc.).
     * @return string|null Absolute path or null if not found.
     */
    public function get_size_path( int $attachment_id, string $size_name ): ?string {
        if ( $size_name === 'full' ) {
            $file = get_attached_file( $attachment_id );
            return $file ? wp_normalize_path( $file ) : null;
        }

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( ! $metadata || empty( $metadata['sizes'][ $size_name ]['file'] ) ) {
            return null;
        }

        $upload_dir = wp_normalize_path( dirname( get_attached_file( $attachment_id ) ) );
        return $upload_dir . '/' . $metadata['sizes'][ $size_name ]['file'];
    }

    /**
     * Get all size paths for an attachment (full + all registered sizes that exist).
     *
     * @return array<string, string> Map of size_name => absolute_path.
     */
    public function get_all_size_paths( int $attachment_id ): array {
        $paths = [];

        // Full size.
        $full = $this->get_size_path( $attachment_id, 'full' );
        if ( $full !== null ) {
            $paths['full'] = $full;
        }

        // Intermediate sizes.
        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( $metadata && ! empty( $metadata['sizes'] ) ) {
            $base_dir = wp_normalize_path( dirname( get_attached_file( $attachment_id ) ) );

            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                if ( ! empty( $size_data['file'] ) ) {
                    $paths[ $size_name ] = $base_dir . '/' . $size_data['file'];
                }
            }
        }

        return $paths;
    }

    /**
     * Build variant map for REST API response.
     *
     * Returns data keyed by size name with available format URLs, width, and height.
     *
     * @return array<string, array{avif?: string, webp?: string, width: int, height: int}>
     */
    public function get_variants_for_api( int $attachment_id ): array {
        $result   = [];
        $metadata = wp_get_attachment_metadata( $attachment_id );

        if ( ! $metadata ) {
            return $result;
        }

        $paths = $this->get_all_size_paths( $attachment_id );

        foreach ( $paths as $size_name => $path ) {
            $entry = [];

            // Dimensions.
            if ( $size_name === 'full' ) {
                $entry['width']  = (int) ( $metadata['width'] ?? 0 );
                $entry['height'] = (int) ( $metadata['height'] ?? 0 );
            } else {
                $entry['width']  = (int) ( $metadata['sizes'][ $size_name ]['width'] ?? 0 );
                $entry['height'] = (int) ( $metadata['sizes'][ $size_name ]['height'] ?? 0 );
            }

            // Variant URLs — only include if file exists.
            foreach ( [ 'avif', 'webp' ] as $format ) {
                $url = $this->get_variant_relative_url( $path, $format );
                if ( $url !== null ) {
                    $entry[ $format ] = $url;
                }
            }

            // Only include size if at least one variant exists.
            if ( isset( $entry['avif'] ) || isset( $entry['webp'] ) ) {
                $result[ $size_name ] = $entry;
            }
        }

        return $result;
    }

    /**
     * Delete all variant files for an attachment.
     *
     * @return int Number of files deleted.
     */
    public function delete_all_variants( int $attachment_id ): int {
        $deleted = 0;
        $paths   = $this->get_all_size_paths( $attachment_id );

        foreach ( $paths as $path ) {
            foreach ( [ 'avif', 'webp' ] as $format ) {
                $variant = $this->get_variant_path( $path, $format );
                if ( file_exists( $variant ) ) {
                    wp_delete_file( $variant );
                    ++$deleted;
                }
            }
        }

        return $deleted;
    }
}
