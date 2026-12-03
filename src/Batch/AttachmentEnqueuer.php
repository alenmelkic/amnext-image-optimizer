<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Batch;

use AMNext\ImageOptimizer\ImageInspector;
use AMNext\ImageOptimizer\MetadataRewriter;
use AMNext\ImageOptimizer\SizeManager;
use AMNext\ImageOptimizer\VariantResolver;
use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * Shared service: enumerate an attachment's sizes, apply skip rules, insert pending rows.
 *
 * Used by both UploadHook (single upload) and BatchProcessor (bulk library scan).
 * Only processes managed sizes (amnext_* + full).
 */
final class AttachmentEnqueuer {

    private ImageInspector $inspector;
    private VariantResolver $resolver;
    private StatusRepository $status_repo;
    private QueueRunner $runner;

    public function __construct(
        ImageInspector $inspector,
        VariantResolver $resolver,
        StatusRepository $status_repo,
        QueueRunner $runner
    ) {
        $this->inspector   = $inspector;
        $this->resolver    = $resolver;
        $this->status_repo = $status_repo;
        $this->runner      = $runner;
    }

    /**
     * Enumerate managed sizes for an attachment, apply skip rules, insert pending/skipped rows.
     *
     * Only processes sizes where SizeManager::is_managed_size() returns true.
     * Legacy WP sizes (thumbnail, medium, large) are silently skipped.
     *
     * @param int      $attachment_id  The attachment ID.
     * @param string[] $enabled_formats e.g. ['avif', 'webp'].
     *
     * @return bool True if at least one pending row was inserted.
     */
    public function enqueue_attachment( int $attachment_id, array $enabled_formats ): bool {
        if ( empty( $enabled_formats ) ) {
            return false;
        }

        $mime = get_post_mime_type( $attachment_id );
        if ( ! $mime ) {
            return false;
        }

        if ( ! $this->inspector->is_convertible( $mime ) ) {
            // Already-rewritten attachments report image/webp — re-enqueueing
            // (repair, batch) must look at the underlying JPG/PNG source.
            $attached = get_attached_file( $attachment_id );
            $attached = $attached ? wp_normalize_path( $attached ) : '';
            if ( $attached === '' || MetadataRewriter::strip_webp_suffix( $attached ) === $attached ) {
                return false; // Genuinely non-convertible (native webp, gif, …).
            }
        }

        $settings      = get_option( 'amnext_io_settings', [] );
        $min_filesize  = ( (int) ( $settings['skip_filesize_kb'] ?? 10 ) ) * 1024;
        $min_dimension = (int) ( $settings['skip_dimension_px'] ?? 200 );

        // get_all_size_paths already filters to managed sizes only.
        $paths       = $this->resolver->get_all_size_paths( $attachment_id );
        $has_pending = false;

        foreach ( $paths as $size_name => $path ) {
            if ( ! file_exists( $path ) ) {
                continue;
            }

            // Double-check: only managed sizes.
            if ( ! SizeManager::is_managed_size( $size_name ) ) {
                continue;
            }

            // Rewritten entries resolve to photo.jpg.webp — conversion always
            // works from the underlying JPG/PNG source.
            $source_path = MetadataRewriter::strip_webp_suffix( $path );

            if ( ! file_exists( $source_path ) ) {
                // Intermediate deleted after a completed conversion: record
                // existing variants as done. A missing variant can't be
                // regenerated from a missing source (Scan & Repair regenerates
                // intermediates before re-enqueueing).
                foreach ( $enabled_formats as $format ) {
                    if ( $this->resolver->variant_exists( $source_path, $format ) ) {
                        $this->status_repo->upsert( $attachment_id, $size_name, $format, 'done' );
                    } else {
                        $this->status_repo->upsert(
                            $attachment_id,
                            $size_name,
                            $format,
                            'failed',
                            'Source intermediate missing — run Scan & Repair'
                        );
                    }
                }
                continue;
            }

            // Skip rules only apply to 'full' size.
            // amnext_* sizes are explicitly registered — always convert them.
            $skip_reason = null;
            if ( $size_name === 'full' ) {
                $skip_reason = $this->inspector->should_skip( $source_path, $min_filesize, $min_dimension );
            }

            foreach ( $enabled_formats as $format ) {
                if ( $skip_reason !== null ) {
                    $this->status_repo->upsert(
                        $attachment_id,
                        $size_name,
                        $format,
                        'skipped',
                        $skip_reason
                    );
                    continue;
                }

                // Idempotent: skip if variant already exists and is current.
                if ( $this->resolver->variant_is_current( $source_path, $format ) ) {
                    $this->status_repo->upsert(
                        $attachment_id,
                        $size_name,
                        $format,
                        'done'
                    );
                    continue;
                }

                $this->status_repo->upsert(
                    $attachment_id,
                    $size_name,
                    $format,
                    'pending'
                );
                $has_pending = true;
            }
        }

        return $has_pending;
    }

    /**
     * Schedule async conversion for an attachment.
     *
     * The pending rows inserted by enqueue_attachment() ARE the queue —
     * a single QueueRunner event drains them serially, so bulk uploads no
     * longer fire one cron job per attachment (which piled dozens of encodes
     * into one wp-cron request and timed out).
     */
    public function schedule( int $attachment_id ): void {
        $this->runner->kick();
    }

    /**
     * Get enabled format list from settings.
     *
     * @return string[]
     */
    public function get_enabled_formats(): array {
        $settings = get_option( 'amnext_io_settings', [] );
        $formats  = [];

        if ( $settings['enable_avif'] ?? true ) {
            $formats[] = 'avif';
        }
        if ( $settings['enable_webp'] ?? true ) {
            $formats[] = 'webp';
        }

        return $formats;
    }
}
