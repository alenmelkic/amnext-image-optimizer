<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Hooks;

use AMNext\ImageOptimizer\MetadataRewriter;
use AMNext\ImageOptimizer\OriginalsArchiver;
use AMNext\ImageOptimizer\VariantResolver;
use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * Cleans up generated variants and archived originals when an attachment is deleted.
 *
 * Handles both pre-rewrite (original JPG as primary) and post-rewrite (WebP as primary):
 *   - Deletes .avif variants for all sizes
 *   - Deletes .webp variants (if not the new primary)
 *   - Deletes archived original from /uploads/originals/
 *   - Clears DB rows
 *
 * WP itself deletes the "primary" file (whatever _wp_attached_file points at).
 */
final class DeleteHook {

    private VariantResolver $resolver;
    private StatusRepository $status_repo;
    private OriginalsArchiver $archiver;

    public function __construct( VariantResolver $resolver, StatusRepository $status_repo, OriginalsArchiver $archiver ) {
        $this->resolver    = $resolver;
        $this->status_repo = $status_repo;
        $this->archiver    = $archiver;
    }

    public function register(): void {
        // Priority 10, before WP deletes the primary file.
        add_action( 'delete_attachment', [ $this, 'on_delete' ], 10, 1 );
    }

    public function on_delete( int $attachment_id ): void {
        $deleted_files = 0;

        // Get the current attached file (may be .webp if rewritten).
        $current_file = get_attached_file( $attachment_id );
        $current_path = $current_file ? wp_normalize_path( $current_file ) : null;

        // Determine the original JPG/PNG path (for archive lookup).
        $original_path = $current_path;
        if ( $current_path && preg_match( '/\.webp$/i', $current_path ) ) {
            // Metadata was rewritten — strip .webp to get original JPG path.
            $original_path = MetadataRewriter::strip_webp_suffix( $current_path );
        }

        // Delete all variant files (.avif, .webp) for ALL sizes (unfiltered).
        // Uses the ORIGINAL jpg path for variant resolution (photo.jpg.avif, photo.jpg.webp).
        if ( $original_path ) {
            $all_paths = $this->resolver->get_all_size_paths_unfiltered_for_path( $attachment_id, $original_path );

            foreach ( $all_paths as $path ) {
                foreach ( [ 'avif', 'webp' ] as $format ) {
                    $variant = $this->resolver->get_variant_path( $path, $format );
                    if ( file_exists( $variant ) ) {
                        wp_delete_file( $variant );
                        ++$deleted_files;
                    }
                }
            }

            // Delete archived original.
            if ( $this->archiver->delete_archived( $original_path ) ) {
                ++$deleted_files;
            }
        }

        // Clean DB rows.
        $deleted_rows = $this->status_repo->delete_by_attachment( $attachment_id );

        if ( $deleted_files > 0 || $deleted_rows > 0 ) {
            error_log( sprintf(
                '[amnext-io] Cleaned up attachment #%d: %d files, %d DB rows.',
                $attachment_id,
                $deleted_files,
                $deleted_rows
            ) );
        }
    }
}
