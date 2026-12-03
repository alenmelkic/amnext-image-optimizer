<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Batch;

use AMNext\ImageOptimizer\SizeManager;
use AMNext\ImageOptimizer\SizeRegenerator;
use AMNext\ImageOptimizer\VariantResolver;
use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * Bulk-enqueues conversion jobs for the entire media library.
 *
 * Triggered by admin "Start Batch" button via REST.
 * Uses AttachmentEnqueuer for the shared enumerate+skip+insert logic.
 *
 * For legacy uploads without amnext_* sizes: regenerates them from the original
 * using wp_get_image_editor() before enqueuing.
 */
final class BatchProcessor {

    private const CHUNK_SIZE  = 50;
    private const ACTION_HOOK = 'amnext_io_process_attachment';

    private AttachmentEnqueuer $enqueuer;
    private StatusRepository $status_repo;
    private VariantResolver $resolver;
    private QueueRunner $runner;
    private SizeRegenerator $regenerator;

    public function __construct( AttachmentEnqueuer $enqueuer, StatusRepository $status_repo, VariantResolver $resolver, QueueRunner $runner, SizeRegenerator $regenerator ) {
        $this->enqueuer    = $enqueuer;
        $this->status_repo = $status_repo;
        $this->resolver    = $resolver;
        $this->runner      = $runner;
        $this->regenerator = $regenerator;
    }

    /**
     * Scan entire media library and enqueue conversion jobs.
     *
     * For legacy uploads: regenerates amnext_* intermediate sizes first.
     * Optionally cleans up legacy WP sizes (thumbnail, medium, large).
     *
     * @return int Number of attachments enqueued for conversion.
     */
    public function enqueue_existing_library(): int {
        global $wpdb;

        // Atomic lock: add_option returns false if key already exists (unlike update_option).
        // This prevents race conditions from concurrent batch/start requests.
        if ( get_option( 'amnext_io_batch_running' ) ) {
            return 0;
        }
        // Use add_option for atomic check-and-set. If another request already set it, this returns false.
        if ( ! add_option( 'amnext_io_batch_running', true, '', 'no' ) ) {
            // Already set by another concurrent request.
            update_option( 'amnext_io_batch_running', true );
        }

        $enabled_formats = $this->enqueuer->get_enabled_formats();
        if ( empty( $enabled_formats ) ) {
            delete_option( 'amnext_io_batch_running' );
            return 0;
        }

        $settings        = get_option( 'amnext_io_settings', [] );
        $cleanup_legacy  = ! empty( $settings['cleanup_legacy_sizes'] );
        $enqueued_count  = 0;
        $offset          = 0;
        $chunk_size      = self::CHUNK_SIZE;

        while ( true ) {
            // Check if batch was stopped.
            if ( ! get_option( 'amnext_io_batch_running', false ) ) {
                break;
            }

            // Direct query for efficiency — no WP_Query overhead.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $attachment_ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts}
                     WHERE post_type = 'attachment'
                       AND post_mime_type LIKE %s
                     ORDER BY ID ASC
                     LIMIT %d OFFSET %d",
                    'image/%',
                    $chunk_size,
                    $offset
                )
            );

            if ( empty( $attachment_ids ) ) {
                break;
            }

            foreach ( $attachment_ids as $id ) {
                $id = (int) $id;

                // Regenerate amnext_* sizes if missing from metadata.
                $this->regenerator->regenerate( $id );

                // Cleanup legacy WP intermediate files if enabled.
                if ( $cleanup_legacy ) {
                    $this->cleanup_legacy_intermediate_files( $id );
                }

                // Enqueue for conversion.
                $has_pending = $this->enqueuer->enqueue_attachment( $id, $enabled_formats );

                if ( $has_pending ) {
                    $this->enqueuer->schedule( $id );
                    ++$enqueued_count;
                }
            }

            $offset += $chunk_size;

            // Brief pause between chunks to avoid overwhelming the server.
            if ( count( $attachment_ids ) === $chunk_size ) {
                sleep( 1 );
            }
        }

        return $enqueued_count;
    }

    /**
     * Stop the running batch — pause the queue and cancel scheduled events.
     *
     * The pause flag keeps the watchdog from immediately resuming the queue.
     * It clears on the next Start Batch, Retry Failed, or new upload.
     *
     * @return int Approximate number of cancelled actions.
     */
    public function stop_batch(): int {
        delete_option( 'amnext_io_batch_running' );

        // Pause queue + clear runner events (watchdog no-ops while paused).
        $this->runner->pause();

        // Clear legacy per-attachment events (pre-0.4.0).
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::ACTION_HOOK, null, 'amnext-image-optimizer' );
        }
        wp_clear_scheduled_hook( self::ACTION_HOOK );
        wp_clear_scheduled_hook( 'amnext_io_convert_attachment' );

        $counts    = $this->status_repo->get_counts();
        $cancelled = $counts['pending'] + $counts['processing'];

        // Reset processing rows back to pending so nothing is left stuck.
        global $wpdb;
        $table = $wpdb->prefix . 'amnext_io_status';
        // Table name is $wpdb->prefix (server config) + fixed suffix — not user input.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query(
            "UPDATE {$table} SET status = 'pending', claimed_at = NULL WHERE status = 'processing'"
        );

        return $cancelled;
    }

    /**
     * Check if a batch is currently running.
     */
    public function is_running(): bool {
        return (bool) get_option( 'amnext_io_batch_running', false );
    }

    /**
     * Delete legacy WP intermediate JPG/PNG files (thumbnail, medium, large, etc.)
     * that aren't amnext_* sizes.
     *
     * Only runs when cleanup_legacy_sizes setting is enabled.
     */
    private function cleanup_legacy_intermediate_files( int $attachment_id ): void {
        $all_paths = $this->resolver->get_all_size_paths_unfiltered( $attachment_id );

        foreach ( $all_paths as $size_name => $path ) {
            // Keep full original + all amnext_* sizes.
            if ( SizeManager::is_managed_size( $size_name ) ) {
                continue;
            }

            // This is a legacy size (thumbnail, medium, large, etc.) — delete it.
            if ( file_exists( $path ) ) {
                wp_delete_file( $path );

                // Also delete any orphaned variants for this legacy size.
                foreach ( [ 'avif', 'webp' ] as $fmt ) {
                    $variant = $this->resolver->get_variant_path( $path, $fmt );
                    if ( file_exists( $variant ) ) {
                        wp_delete_file( $variant );
                    }
                }

                error_log( sprintf(
                    '[amnext-io] Deleted legacy size %s (%s) for attachment #%d.',
                    $size_name,
                    wp_basename( $path ),
                    $attachment_id
                ) );
            }
        }
    }
}
