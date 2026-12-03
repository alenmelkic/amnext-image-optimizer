<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Rewrites WP attachment metadata to use .webp as the primary file.
 *
 * After AVIF + WebP conversion, this updates:
 *   - _wp_attached_file meta → photo.jpg.webp
 *   - wp_attachment_metadata['file'] → YYYY/MM/photo.jpg.webp
 *   - wp_attachment_metadata['sizes'][$size]['file'] → photo-WxH.jpg.webp
 *   - wp_attachment_metadata['sizes'][$size]['mime-type'] → image/webp
 *   - wp_posts.post_mime_type → image/webp
 *
 * Result: WP Media Library, Edit Image, REST API, sitemaps all see .webp natively.
 * Frontend still gets AVIF via the VariantsEndpoint REST API.
 */
final class MetadataRewriter {

    /**
     * Rewrite attachment metadata to point at WebP files.
     *
     * Partial-tolerant and idempotent: each size is rewritten independently as
     * soon as its variants exist on disk; the primary (_wp_attached_file,
     * metadata['file'], post_mime_type) is rewritten only when the full-size
     * variants exist. A failed full-size encode no longer blocks committing the
     * sizes that did convert, and re-running after a crash is safe.
     *
     * A committed .jpg.webp metadata URL is the frontend's signal that derived
     * variant URLs are safe to emit — including the .jpg.avif sibling it builds
     * by suffix swap. When $require_avif is true (AVIF converter active), a
     * size is therefore only committed once BOTH .webp and .avif exist, so the
     * frontend never derives a URL that 404s.
     *
     * @return array{primary: bool, sizes_webp: string[]} 'primary' true when the
     *         primary file points at .webp (now or from an earlier run);
     *         'sizes_webp' lists size names whose metadata points at .webp —
     *         ONLY these may have their intermediate JPG deleted.
     */
    public function rewrite( int $attachment_id, VariantResolver $resolver, bool $require_avif = false ): array {
        $result = [
            'primary'    => false,
            'sizes_webp' => [],
        ];

        $settings = get_option( 'amnext_io_settings', [] );
        if ( empty( $settings['primary_webp_with_archive'] ) ) {
            return $result;
        }

        $original_path = get_attached_file( $attachment_id );
        if ( ! $original_path ) {
            return $result;
        }

        $original_path = wp_normalize_path( $original_path );

        // Base .jpg path — works whether or not the primary was already rewritten.
        $primary_source    = self::strip_webp_suffix( $original_path );
        $already_rewritten = ( $primary_source !== $original_path );

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( ! $metadata ) {
            return $result;
        }

        $changed = false;

        if ( $already_rewritten ) {
            $result['primary'] = true;
        } elseif ( $this->variants_ready( $primary_source, $resolver, $require_avif ) ) {
            // Rewrite _wp_attached_file: '2026/05/photo.jpg' → '2026/05/photo.jpg.webp'
            $attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
            if ( $attached_file && ! preg_match( '/\.webp$/i', $attached_file ) ) {
                update_post_meta( $attachment_id, '_wp_attached_file', $attached_file . '.webp' );
            }

            // Rewrite metadata['file']: 'YYYY/MM/photo.jpg' → 'YYYY/MM/photo.jpg.webp'
            if ( ! empty( $metadata['file'] ) && ! preg_match( '/\.webp$/i', $metadata['file'] ) ) {
                $metadata['file'] = $metadata['file'] . '.webp';
                $changed          = true;
            }

            // Update post_mime_type in wp_posts.
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->update(
                $wpdb->posts,
                [ 'post_mime_type' => 'image/webp' ],
                [ 'ID' => $attachment_id ],
                [ '%s' ],
                [ '%d' ]
            );

            $result['primary'] = true;
            $changed           = true;
        }

        // Rewrite each size independently of the full-size result.
        if ( ! empty( $metadata['sizes'] ) ) {
            $base_dir = dirname( $primary_source );

            foreach ( $metadata['sizes'] as $size_name => &$size_data ) {
                if ( empty( $size_data['file'] ) ) {
                    continue;
                }

                if ( preg_match( '/\.webp$/i', $size_data['file'] ) ) {
                    // Already committed in an earlier run.
                    $result['sizes_webp'][] = (string) $size_name;
                    continue;
                }

                $size_original = $base_dir . '/' . $size_data['file'];

                if ( $this->variants_ready( $size_original, $resolver, $require_avif ) ) {
                    $size_data['file']      = $size_data['file'] . '.webp';
                    $size_data['mime-type']  = 'image/webp';
                    $result['sizes_webp'][] = (string) $size_name;
                    $changed                = true;
                }
            }
            unset( $size_data );
        }

        if ( $changed ) {
            wp_update_attachment_metadata( $attachment_id, $metadata );

            // Flush caches so WP picks up changes immediately.
            clean_attachment_cache( $attachment_id );

            error_log( sprintf(
                '[amnext-io] Metadata rewritten for attachment #%d (primary=%s, sizes=%s).',
                $attachment_id,
                $result['primary'] ? 'webp' : 'kept',
                implode( ',', $result['sizes_webp'] ) ?: 'none'
            ) );
        }

        return $result;
    }

    /**
     * All variants a committed metadata URL vouches for exist on disk:
     * .webp always; .avif additionally when the AVIF converter is active.
     */
    private function variants_ready( string $source, VariantResolver $resolver, bool $require_avif ): bool {
        if ( ! file_exists( $resolver->get_variant_path( $source, 'webp' ) ) ) {
            return false;
        }
        if ( $require_avif && ! file_exists( $resolver->get_variant_path( $source, 'avif' ) ) ) {
            return false;
        }
        return true;
    }

    /**
     * Revert the primary file pointers from .webp back to the source image.
     *
     * Used by the repair routine when the full-size .webp went missing but
     * metadata still points at it. Sizes are handled by regeneration, not here.
     *
     * @return bool True if anything was reverted.
     */
    public function revert_primary( int $attachment_id ): bool {
        $attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
        if ( ! $attached_file || ! preg_match( '/\.webp$/i', $attached_file ) ) {
            return false;
        }

        $stripped = self::strip_webp_suffix( $attached_file );
        if ( $stripped === $attached_file ) {
            return false; // Native .webp upload — nothing to revert to.
        }

        update_post_meta( $attachment_id, '_wp_attached_file', $stripped );

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( $metadata && ! empty( $metadata['file'] ) ) {
            $metadata['file'] = self::strip_webp_suffix( $metadata['file'] );
            wp_update_attachment_metadata( $attachment_id, $metadata );
        }

        $mime = preg_match( '/\.png$/i', $stripped ) ? 'image/png' : 'image/jpeg';

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->update(
            $wpdb->posts,
            [ 'post_mime_type' => $mime ],
            [ 'ID' => $attachment_id ],
            [ '%s' ],
            [ '%d' ]
        );

        clean_attachment_cache( $attachment_id );

        return true;
    }

    /**
     * Check if an attachment has already been rewritten to WebP primary.
     */
    public function is_rewritten( int $attachment_id ): bool {
        $attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
        return $attached_file && preg_match( '/\.webp$/i', $attached_file );
    }

    /**
     * Get the original JPG/PNG path from a rewritten WebP path.
     *
     * '2026/05/photo.jpg.webp' → '2026/05/photo.jpg'
     */
    public static function strip_webp_suffix( string $path ): string {
        if ( preg_match( '/^(.+\.(jpe?g|png))\.webp$/i', $path, $m ) ) {
            return $m[1];
        }
        return $path;
    }
}
