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
 *
 * Only managed sizes (amnext_* + full) are returned. Legacy WP sizes
 * (thumbnail, medium, large) are filtered out.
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
     * @param string $size_name     WP image size name ('full', 'amnext_max', etc.).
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
        $candidate  = wp_normalize_path( $upload_dir . '/' . $metadata['sizes'][ $size_name ]['file'] );

        // Reject path traversal — result must stay within uploads base directory.
        $upload_base = wp_normalize_path( wp_get_upload_dir()['basedir'] );
        if ( strpos( $candidate, $upload_base ) !== 0 ) {
            return null;
        }

        return $candidate;
    }

    /**
     * Get all managed size paths for an attachment (amnext_* + full only).
     *
     * Filters out legacy WP sizes (thumbnail, medium, large, etc.).
     *
     * @return array<string, string> Map of size_name => absolute_path.
     */
    public function get_all_size_paths( int $attachment_id ): array {
        $paths = [];

        $file = get_attached_file( $attachment_id );
        if ( ! $file ) {
            return $paths;
        }

        $full_path = wp_normalize_path( $file );
        $base_dir  = dirname( $full_path );

        // Full size — always included.
        $paths['full'] = $full_path;

        // Intermediate sizes — only managed (amnext_*) sizes.
        $metadata    = wp_get_attachment_metadata( $attachment_id );
        $upload_base = wp_normalize_path( wp_get_upload_dir()['basedir'] );

        if ( $metadata && ! empty( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                if ( ! SizeManager::is_managed_size( $size_name ) ) {
                    continue;
                }
                if ( ! empty( $size_data['file'] ) ) {
                    $candidate = wp_normalize_path( $base_dir . '/' . $size_data['file'] );
                    // Reject path traversal.
                    if ( strpos( $candidate, $upload_base ) === 0 ) {
                        $paths[ $size_name ] = $candidate;
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * Get ALL size paths including non-managed (for cleanup/deletion purposes).
     *
     * @return array<string, string> Map of size_name => absolute_path.
     */
    public function get_all_size_paths_unfiltered( int $attachment_id ): array {
        $paths = [];

        $file = get_attached_file( $attachment_id );
        if ( ! $file ) {
            return $paths;
        }

        $full_path   = wp_normalize_path( $file );
        $base_dir    = dirname( $full_path );
        $upload_base = wp_normalize_path( wp_get_upload_dir()['basedir'] );

        $paths['full'] = $full_path;

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( $metadata && ! empty( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                if ( ! empty( $size_data['file'] ) ) {
                    $candidate = wp_normalize_path( $base_dir . '/' . $size_data['file'] );
                    if ( strpos( $candidate, $upload_base ) === 0 ) {
                        $paths[ $size_name ] = $candidate;
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * Get all size paths based on an explicit full-size path (not from metadata).
     *
     * Used by DeleteHook when metadata has been rewritten to .webp but we need
     * the original .jpg paths for variant cleanup (photo.jpg.avif, photo.jpg.webp).
     *
     * Strips .webp suffix from metadata file entries if they end with e.g. .jpg.webp.
     *
     * @return string[] Flat array of absolute paths (original JPG/PNG paths).
     */
    public function get_all_size_paths_unfiltered_for_path( int $attachment_id, string $original_full_path ): array {
        $paths       = [ $original_full_path ];
        $base_dir    = dirname( wp_normalize_path( $original_full_path ) );
        $upload_base = wp_normalize_path( wp_get_upload_dir()['basedir'] );

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( $metadata && ! empty( $metadata['sizes'] ) ) {
            foreach ( $metadata['sizes'] as $size_data ) {
                if ( empty( $size_data['file'] ) ) {
                    continue;
                }

                $file = $size_data['file'];
                $file = \AMNext\ImageOptimizer\MetadataRewriter::strip_webp_suffix( $file );
                $candidate = wp_normalize_path( $base_dir . '/' . $file );
                // Reject path traversal.
                if ( strpos( $candidate, $upload_base ) === 0 ) {
                    $paths[] = $candidate;
                }
            }
        }

        return array_unique( $paths );
    }

    /**
     * Build variant map for REST API response.
     *
     * Returns data keyed by clean API name (max, standard, tablet, mobile, small, full)
     * with available format URLs, width, and height.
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

            // After metadata rewrite, path may be photo.jpg.webp.
            // Variants are stored as photo.jpg.avif and photo.jpg.webp,
            // so we need the original base path for lookup.
            $base_path = \AMNext\ImageOptimizer\MetadataRewriter::strip_webp_suffix( $path );

            // WebP: if metadata was rewritten, the primary IS the webp.
            // Otherwise, look for .webp variant of the original.
            if ( $base_path !== $path ) {
                // Rewritten: $path IS the .webp file.
                $webp_url = $this->get_relative_url_if_exists( $path );
                if ( $webp_url !== null ) {
                    $entry['webp'] = $webp_url;
                }
            } else {
                // Not rewritten: look for .webp variant.
                $webp_url = $this->get_variant_relative_url( $base_path, 'webp' );
                if ( $webp_url !== null ) {
                    $entry['webp'] = $webp_url;
                }
            }

            // AVIF: always stored as photo.jpg.avif (based on original path).
            $avif_url = $this->get_variant_relative_url( $base_path, 'avif' );
            if ( $avif_url !== null ) {
                $entry['avif'] = $avif_url;
            }

            // Only include size if at least one variant exists.
            if ( isset( $entry['avif'] ) || isset( $entry['webp'] ) ) {
                $api_key = SizeManager::to_api_key( $size_name );
                $result[ $api_key ] = $entry;
            }
        }

        return $result;
    }

    /**
     * Get relative URL for a file if it exists on disk.
     * Unlike get_variant_relative_url, this takes a direct path (not original+format).
     */
    public function get_relative_url_if_exists( string $path ): ?string {
        if ( ! file_exists( $path ) ) {
            return null;
        }

        $content_dir = wp_normalize_path( WP_CONTENT_DIR );
        $normalized  = wp_normalize_path( $path );

        if ( strpos( $normalized, $content_dir ) !== 0 ) {
            return null;
        }

        $relative = substr( $normalized, strlen( $content_dir ) );
        return '/wp-content' . $relative;
    }

    /**
     * Delete all variant files for an attachment (all sizes, including legacy).
     *
     * Uses unfiltered paths so cleanup catches everything.
     *
     * @return int Number of files deleted.
     */
    public function delete_all_variants( int $attachment_id ): int {
        $deleted = 0;
        $paths   = $this->get_all_size_paths_unfiltered( $attachment_id );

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
