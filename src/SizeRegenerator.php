<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Regenerates missing amnext_* intermediate sizes from the source image.
 *
 * Extracted from BatchProcessor so the repair routine can reuse it.
 */
final class SizeRegenerator {

    /**
     * Regenerate amnext_* intermediate sizes for an attachment if they don't
     * exist (missing from metadata, or metadata entry's file missing on disk).
     *
     * Uses wp_get_image_editor() to resize from the source full-size image.
     * Updates wp_attachment_metadata with new sizes.
     *
     * @return bool True if metadata was updated with regenerated sizes.
     */
    public function regenerate( int $attachment_id ): bool {
        $file = get_attached_file( $attachment_id );
        if ( ! $file ) {
            return false;
        }

        // Always resize from the source JPG/PNG, even when the primary was
        // rewritten to .webp.
        $file = MetadataRewriter::strip_webp_suffix( wp_normalize_path( $file ) );
        if ( ! file_exists( $file ) ) {
            return false;
        }

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( ! $metadata ) {
            return false;
        }

        $existing_sizes = $metadata['sizes'] ?? [];
        $size_defs      = SizeManager::get_size_definitions();
        $new_sizes      = [];

        foreach ( $size_defs as $slug => [ $max_w, $max_h ] ) {
            // Skip if this size already exists in metadata.
            if ( ! empty( $existing_sizes[ $slug ]['file'] ) ) {
                // Also verify the file actually exists on disk.
                $dir       = dirname( $file );
                $size_file = $dir . '/' . $existing_sizes[ $slug ]['file'];
                if ( file_exists( $size_file ) ) {
                    continue;
                }
            }

            // Generate this size from the original. Use high quality — these
            // intermediates are conversion sources for avifenc/cwebp, not final output.
            $editor = wp_get_image_editor( $file );
            if ( is_wp_error( $editor ) ) {
                error_log( sprintf(
                    '[amnext-io] Cannot load image editor for attachment #%d: %s',
                    $attachment_id,
                    $editor->get_error_message()
                ) );
                break; // If editor fails, stop — but still save sizes already made.
            }

            $editor->set_quality( 95 );
            $resized = $editor->resize( $max_w, $max_h, false );
            if ( is_wp_error( $resized ) ) {
                error_log( sprintf(
                    '[amnext-io] Resize failed for #%d size %s: %s',
                    $attachment_id,
                    $slug,
                    $resized->get_error_message()
                ) );
                continue;
            }

            // Build filename: photo-{width}x{height}.jpg
            $dir      = dirname( $file );
            $ext      = pathinfo( $file, PATHINFO_EXTENSION );
            $basename = wp_basename( $file, '.' . $ext );
            $dims     = $editor->get_size();
            $new_name = sprintf( '%s-%dx%d.%s', $basename, $dims['width'], $dims['height'], $ext );
            $new_path = $dir . '/' . $new_name;

            $saved = $editor->save( $new_path );
            if ( is_wp_error( $saved ) ) {
                error_log( sprintf(
                    '[amnext-io] Save failed for #%d size %s: %s',
                    $attachment_id,
                    $slug,
                    $saved->get_error_message()
                ) );
                continue;
            }

            // Update metadata.
            $new_sizes[ $slug ] = [
                'file'      => wp_basename( $saved['path'] ),
                'width'     => $saved['width'],
                'height'    => $saved['height'],
                'mime-type' => $saved['mime-type'],
            ];
        }

        if ( empty( $new_sizes ) ) {
            return false;
        }

        // Resizing takes seconds — merge into the CURRENT metadata, not the
        // snapshot read above, so a concurrent writer's changes aren't lost.
        wp_cache_delete( $attachment_id, 'post_meta' );
        $fresh = wp_get_attachment_metadata( $attachment_id );
        if ( is_array( $fresh ) ) {
            $metadata = $fresh;
        }

        $metadata['sizes'] = array_merge( $metadata['sizes'] ?? [], $new_sizes );
        wp_update_attachment_metadata( $attachment_id, $metadata );

        return true;
    }
}
