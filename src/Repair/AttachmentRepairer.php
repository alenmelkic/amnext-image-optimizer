<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Repair;

use AMNext\ImageOptimizer\Batch\AttachmentEnqueuer;
use AMNext\ImageOptimizer\MetadataRewriter;
use AMNext\ImageOptimizer\OriginalsArchiver;
use AMNext\ImageOptimizer\SizeRegenerator;
use AMNext\ImageOptimizer\VariantResolver;
use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * Finds and repairs attachments whose metadata references missing files.
 *
 * How attachments get broken (pre-0.4.0 pipeline bugs):
 *   - intermediate JPGs deleted before metadata rewrite, then the full-size
 *     encode failed → metadata points at deleted .jpg files
 *   - a worker died mid-run → variants never generated, no retry
 *   - metadata committed to .jpg.webp but the sibling .jpg.avif was never
 *     produced → AVIF-capable browsers get a 404
 *
 * Repair strategy: restore the source image (from /uploads/originals/ if
 * needed), revert dangling .webp pointers, drop dead size entries, regenerate
 * missing intermediates, wipe status rows and re-run the whole conversion
 * pipeline for the attachment.
 */
final class AttachmentRepairer {

    private VariantResolver $resolver;
    private StatusRepository $status_repo;
    private MetadataRewriter $rewriter;
    private OriginalsArchiver $archiver;
    private AttachmentEnqueuer $enqueuer;
    private SizeRegenerator $regenerator;

    public function __construct(
        VariantResolver $resolver,
        StatusRepository $status_repo,
        MetadataRewriter $rewriter,
        OriginalsArchiver $archiver,
        AttachmentEnqueuer $enqueuer,
        SizeRegenerator $regenerator
    ) {
        $this->resolver    = $resolver;
        $this->status_repo = $status_repo;
        $this->rewriter    = $rewriter;
        $this->archiver    = $archiver;
        $this->enqueuer    = $enqueuer;
        $this->regenerator = $regenerator;
    }

    /**
     * Scan a page of image attachments and report the broken ones.
     *
     * @return array{scanned: int, broken: array<int, string[]>, done: bool}
     *         'broken' maps attachment_id => list of missing file descriptions.
     *         'done' is true when there are no more attachments past this page.
     */
    public function find_broken( int $limit = 100, int $offset = 0 ): array {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                 WHERE post_type = 'attachment'
                   AND post_mime_type LIKE %s
                 ORDER BY ID ASC
                 LIMIT %d OFFSET %d",
                'image/%',
                $limit,
                $offset
            )
        );

        $broken = [];
        foreach ( $ids as $id ) {
            $id      = (int) $id;
            $missing = $this->get_missing_files( $id );
            if ( ! empty( $missing ) ) {
                $broken[ $id ] = $missing;
            }
        }

        return [
            'scanned' => count( $ids ),
            'broken'  => $broken,
            'done'    => count( $ids ) < $limit,
        ];
    }

    /**
     * List everything broken about an attachment's serving files.
     *
     * Checks that every file metadata references exists on disk, and that
     * committed .jpg.webp entries have their sibling .jpg.avif (the frontend
     * emits an AVIF <source> for every converted URL).
     *
     * @return string[] Human-readable descriptions; empty = healthy.
     */
    public function get_missing_files( int $attachment_id ): array {
        $missing = [];

        $attached = get_attached_file( $attachment_id );
        if ( ! $attached ) {
            return []; // No file meta at all — not something we can repair.
        }
        $attached = wp_normalize_path( $attached );

        if ( ! file_exists( $attached ) ) {
            $missing[] = 'full: ' . wp_basename( $attached );
        }

        $settings     = get_option( 'amnext_io_settings', [] );
        $avif_enabled = ! empty( $settings['enable_avif'] ?? true );

        // Full size committed to .webp → sibling .avif must exist too.
        $attached_source = MetadataRewriter::strip_webp_suffix( $attached );
        if ( $avif_enabled && $attached_source !== $attached && file_exists( $attached )
            && ! $this->resolver->variant_exists( $attached_source, 'avif' )
        ) {
            $missing[] = 'full avif: ' . wp_basename( $attached_source ) . '.avif';
        }

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( ! $metadata || empty( $metadata['sizes'] ) ) {
            return $missing;
        }

        $base_dir = dirname( $attached_source );

        foreach ( $metadata['sizes'] as $size_name => $size_data ) {
            if ( empty( $size_data['file'] ) ) {
                continue;
            }

            $size_path = wp_normalize_path( $base_dir . '/' . $size_data['file'] );

            if ( ! file_exists( $size_path ) ) {
                $missing[] = $size_name . ': ' . $size_data['file'];
                continue;
            }

            // Committed .jpg.webp entry → sibling .jpg.avif must exist.
            $size_source = MetadataRewriter::strip_webp_suffix( $size_path );
            if ( $avif_enabled && $size_source !== $size_path
                && ! $this->resolver->variant_exists( $size_source, 'avif' )
            ) {
                $missing[] = $size_name . ' avif: ' . wp_basename( $size_source ) . '.avif';
            }
        }

        return $missing;
    }

    /**
     * Repair one attachment.
     *
     * @return array{status: string, detail: string} status ∈ healthy|repaired|unrecoverable.
     */
    public function repair( int $attachment_id ): array {
        $missing = $this->get_missing_files( $attachment_id );
        if ( empty( $missing ) ) {
            return [ 'status' => 'healthy', 'detail' => 'All referenced files exist.' ];
        }

        $attached = get_attached_file( $attachment_id );
        if ( ! $attached ) {
            return [ 'status' => 'unrecoverable', 'detail' => 'Attachment has no _wp_attached_file meta.' ];
        }

        $attached = wp_normalize_path( $attached );
        $source   = MetadataRewriter::strip_webp_suffix( $attached );

        // Step 1: make sure the source JPG/PNG exists — restore from the
        // originals archive if needed.
        if ( ! file_exists( $source ) ) {
            $archive_path = $this->archiver->get_archive_path( $source );
            if ( $archive_path === null || ! file_exists( $archive_path ) ) {
                return [
                    'status' => 'unrecoverable',
                    'detail' => 'Source image and archived original are both missing — re-upload required. Missing: ' . implode( ', ', $missing ),
                ];
            }
            if ( ! @copy( $archive_path, $source ) ) {
                return [
                    'status' => 'unrecoverable',
                    'detail' => 'Failed to copy archived original back to ' . $source,
                ];
            }
            error_log( sprintf( '[amnext-io] Repair: restored source for #%d from originals archive.', $attachment_id ) );
        }

        // Step 2: if the primary points at a .webp that is missing, revert it
        // to the source so WP serves a file that exists.
        if ( $source !== $attached && ! file_exists( $attached ) ) {
            $this->rewriter->revert_primary( $attachment_id );
        }

        // Step 3: drop size entries whose referenced file is missing, or whose
        // committed .webp lacks the sibling .avif (regenerate + reconvert).
        $settings     = get_option( 'amnext_io_settings', [] );
        $avif_enabled = ! empty( $settings['enable_avif'] ?? true );

        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( $metadata && ! empty( $metadata['sizes'] ) ) {
            $base_dir = dirname( $source );
            $changed  = false;

            foreach ( $metadata['sizes'] as $size_name => $size_data ) {
                if ( empty( $size_data['file'] ) ) {
                    continue;
                }

                $size_path   = wp_normalize_path( $base_dir . '/' . $size_data['file'] );
                $size_source = MetadataRewriter::strip_webp_suffix( $size_path );

                $dead = ! file_exists( $size_path )
                    || ( $avif_enabled && $size_source !== $size_path && ! $this->resolver->variant_exists( $size_source, 'avif' ) );

                if ( $dead ) {
                    unset( $metadata['sizes'][ $size_name ] );
                    $changed = true;
                }
            }

            if ( $changed ) {
                wp_update_attachment_metadata( $attachment_id, $metadata );
            }
        }

        // Step 4: regenerate missing amnext_* intermediates from the source.
        $this->regenerator->regenerate( $attachment_id );

        // Step 5: wipe status rows and re-run the whole pipeline.
        $this->status_repo->delete_by_attachment( $attachment_id );

        $formats = $this->enqueuer->get_enabled_formats();
        $this->enqueuer->enqueue_attachment( $attachment_id, $formats );
        $this->enqueuer->schedule( $attachment_id );

        clean_attachment_cache( $attachment_id );

        return [
            'status' => 'repaired',
            'detail' => 'Re-enqueued for conversion. Was missing: ' . implode( ', ', $missing ),
        ];
    }
}
