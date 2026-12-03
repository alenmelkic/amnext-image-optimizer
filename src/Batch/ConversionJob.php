<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Batch;

use AMNext\ImageOptimizer\Converter\ConverterInterface;
use AMNext\ImageOptimizer\ImageInspector;
use AMNext\ImageOptimizer\MetadataRewriter;
use AMNext\ImageOptimizer\OriginalsArchiver;
use AMNext\ImageOptimizer\SizeManager;
use AMNext\ImageOptimizer\SizeRegenerator;
use AMNext\ImageOptimizer\VariantResolver;
use AMNext\ImageOptimizer\Repository\StatusRepository;
use Throwable;

/**
 * Processes all pending variant conversions for a single attachment.
 *
 * Hooked into 'amnext_io_process_attachment' action.
 * Each pending row is processed independently — one failure doesn't stop others.
 *
 * After all rows for an amnext_* intermediate size are done (both AVIF + WebP),
 * the source JPG/PNG is deleted to save disk space. Full-size originals are never deleted.
 */
final class ConversionJob {

    private const ATTACHMENT_TIMEOUT = 300; // 5 minutes per attachment.

    private VariantResolver $resolver;
    private StatusRepository $status_repo;
    private ImageInspector $inspector;
    private MetadataRewriter $rewriter;
    private OriginalsArchiver $archiver;
    private SizeRegenerator $regenerator;

    /** @var array<string, ConverterInterface> Keyed by format name. */
    private array $converters;

    /**
     * @param ConverterInterface[] $converters Array of converters (keyed or indexed).
     */
    public function __construct(
        VariantResolver $resolver,
        StatusRepository $status_repo,
        ImageInspector $inspector,
        MetadataRewriter $rewriter,
        OriginalsArchiver $archiver,
        SizeRegenerator $regenerator,
        array $converters
    ) {
        $this->resolver    = $resolver;
        $this->status_repo = $status_repo;
        $this->inspector   = $inspector;
        $this->rewriter    = $rewriter;
        $this->archiver    = $archiver;
        $this->regenerator = $regenerator;

        // Index by format for easy lookup.
        $this->converters = [];
        foreach ( $converters as $converter ) {
            $this->converters[ $converter->get_format() ] = $converter;
        }
    }

    /**
     * Register the action hook.
     */
    public function register(): void {
        add_action( 'amnext_io_process_attachment', [ $this, 'process' ] );
    }

    /**
     * Process all pending conversions for an attachment.
     *
     * Flow:
     *   1. Archive true original (full resolution) to /uploads/originals/
     *   2. Resize the working full-size to max 1440px (in-place)
     *   3. Convert all sizes to AVIF/WebP
     *   4. Rewrite WP metadata to use .webp as primary
     *   5. Cleanup intermediate JPGs (only sizes committed to .webp in step 4)
     *
     * Metadata MUST be rewritten before any intermediate is deleted — otherwise
     * a crash or failed full-size encode leaves metadata pointing at files that
     * no longer exist (permanent 404s).
     *
     * With no pending rows this is a finalize-only pass (steps 4–5): the
     * watchdog uses it to heal attachments where a previous worker died
     * between conversion and metadata rewrite.
     */
    public function process( int $attachment_id ): void {
        // Extend time limit for this attachment.
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( self::ATTACHMENT_TIMEOUT );
        }

        // Attachment deleted while its rows were queued (e.g. the block editor
        // auto-deletes an upload whose request failed) — drop the rows instead
        // of failing every one with "Source file not found".
        if ( ! $this->attachment_exists( $attachment_id ) ) {
            $this->status_repo->delete_by_attachment( $attachment_id );
            return;
        }

        $pending_rows = $this->status_repo->get_pending_for_attachment( $attachment_id );

        if ( ! empty( $pending_rows ) ) {
            // Get original full path BEFORE any resize. On retry passes the
            // attached file may already be the .webp — always work on the
            // source JPG/PNG (never deleted for the full size).
            $original_full = get_attached_file( $attachment_id );
            $original_full = $original_full ? MetadataRewriter::strip_webp_suffix( wp_normalize_path( $original_full ) ) : null;

            // Step 1: Archive true original to /uploads/originals/ BEFORE resizing.
            if ( $original_full !== null && file_exists( $original_full ) ) {
                $this->archiver->archive_if_original( $attachment_id, $original_full, $this->resolver );
            }

            // Step 2: Resize full-size to max 1440px bounding box.
            if ( $original_full !== null ) {
                $this->resize_full_if_needed( $attachment_id, $original_full );
            }
        }

        // Pre-fetch all size paths (now includes resized full).
        $size_paths = $this->resolver->get_all_size_paths( $attachment_id );

        // Pending rows can reference sizes that metadata no longer lists (a
        // concurrent writer overwrote it between enqueue and now) or whose
        // intermediate file is gone. Regenerate them before converting.
        if ( ! empty( $pending_rows ) ) {
            $size_paths = $this->heal_missing_sizes( $attachment_id, $pending_rows, $size_paths );
        }

        // Step 3: Convert all pending rows.
        foreach ( $pending_rows as $row ) {
            try {
                $this->process_row( $attachment_id, $row, $size_paths );
            } catch ( Throwable $e ) {
                $this->status_repo->upsert(
                    $attachment_id,
                    $row->size_name,
                    $row->format,
                    'failed',
                    'Exception: ' . $e->getMessage()
                );

                error_log( sprintf(
                    '[amnext-io] Exception processing attachment #%d, size=%s, format=%s: %s',
                    $attachment_id,
                    $row->size_name,
                    $row->format,
                    $e->getMessage()
                ) );
            }
        }

        // Attachment deleted mid-run: the upserts above re-created its rows
        // and may have written variants WP's delete no longer knows about.
        if ( ! $this->attachment_exists( $attachment_id ) ) {
            $this->purge_deleted_attachment( $attachment_id, $size_paths );
            return;
        }

        // Step 4: Rewrite WP metadata to .webp primary BEFORE deleting anything.
        // With an active AVIF converter, a size only commits when its .avif
        // sibling also exists — committed metadata is the frontend's proof
        // that derived variant URLs (suffix swap) can never 404.
        $rewrite = $this->rewriter->rewrite( $attachment_id, $this->resolver, isset( $this->converters['avif'] ) );

        // Step 5: Cleanup intermediate JPGs — only sizes whose metadata now
        // points at .webp (committed in step 4 or an earlier run).
        $this->cleanup_intermediates( $attachment_id, $size_paths, $rewrite['sizes_webp'] );
    }

    /**
     * Fresh existence check — get_post() may be served from this process's
     * object cache, which doesn't see a delete done by another request.
     */
    private function attachment_exists( int $attachment_id ): bool {
        wp_cache_delete( $attachment_id, 'posts' );
        return get_post_type( $attachment_id ) === 'attachment';
    }

    /**
     * True when a pending row's size is absent from metadata or its source
     * file is missing on disk.
     *
     * @param object[]              $rows
     * @param array<string, string> $size_paths
     */
    private function has_unresolved_size( array $rows, array $size_paths ): bool {
        foreach ( $rows as $row ) {
            $path = $size_paths[ $row->size_name ] ?? null;
            if ( $path === null || ! file_exists( MetadataRewriter::strip_webp_suffix( $path ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Re-read metadata and regenerate amnext_* intermediates that pending rows
     * need but that are missing from metadata or disk.
     *
     * @param object[]              $pending_rows
     * @param array<string, string> $size_paths
     * @return array<string, string> Refreshed size paths.
     */
    private function heal_missing_sizes( int $attachment_id, array $pending_rows, array $size_paths ): array {
        if ( ! $this->has_unresolved_size( $pending_rows, $size_paths ) ) {
            return $size_paths;
        }

        // Rule out a stale in-process copy of the metadata first.
        wp_cache_delete( $attachment_id, 'post_meta' );
        $size_paths = $this->resolver->get_all_size_paths( $attachment_id );

        if ( ! $this->has_unresolved_size( $pending_rows, $size_paths ) ) {
            return $size_paths;
        }

        if ( $this->regenerator->regenerate( $attachment_id ) ) {
            error_log( sprintf( '[amnext-io] Regenerated missing intermediate sizes for attachment #%d before conversion.', $attachment_id ) );
            $size_paths = $this->resolver->get_all_size_paths( $attachment_id );
        }

        return $size_paths;
    }

    /**
     * Whether an amnext_* size can exist for this attachment: WP only creates
     * a sub-size when the full image is larger than the size's bounding box.
     *
     * @param array<string, string> $size_paths
     */
    private function size_is_producible( string $size_name, array $size_paths ): bool {
        $defs = SizeManager::get_size_definitions();
        $full = isset( $size_paths['full'] ) ? MetadataRewriter::strip_webp_suffix( $size_paths['full'] ) : '';

        if ( ! isset( $defs[ $size_name ] ) || $full === '' || ! file_exists( $full ) ) {
            return true; // Can't tell — let the caller report a failure.
        }

        $dims = wp_getimagesize( $full );
        if ( ! $dims ) {
            return true;
        }

        [ $max_w, $max_h ] = $defs[ $size_name ];

        return (bool) image_resize_dimensions( (int) $dims[0], (int) $dims[1], $max_w, $max_h, false );
    }

    /**
     * Remove status rows and variants written for an attachment that was
     * deleted while this job was running.
     *
     * @param array<string, string> $size_paths
     */
    private function purge_deleted_attachment( int $attachment_id, array $size_paths ): void {
        foreach ( $size_paths as $path ) {
            $source = MetadataRewriter::strip_webp_suffix( $path );

            // Source still on disk → the name may already belong to a new
            // upload; leave its variants alone.
            if ( file_exists( $source ) ) {
                continue;
            }

            foreach ( [ 'avif', 'webp' ] as $format ) {
                $variant = $this->resolver->get_variant_path( $source, $format );
                if ( file_exists( $variant ) ) {
                    wp_delete_file( $variant );
                }
            }
        }

        $this->status_repo->delete_by_attachment( $attachment_id );

        error_log( sprintf( '[amnext-io] Attachment #%d was deleted during conversion — status rows and stray variants removed.', $attachment_id ) );
    }

    /**
     * Resize the full-size image to max 1440px bounding box (in-place).
     *
     * Only resizes if the image exceeds FULL_MAX_WIDTH or FULL_MAX_HEIGHT.
     * The true original is already archived before this runs.
     * Updates WP attachment metadata with new dimensions.
     */
    private function resize_full_if_needed( int $attachment_id, string $full_path ): void {
        if ( ! file_exists( $full_path ) ) {
            return;
        }

        $max_w = SizeManager::FULL_MAX_WIDTH;
        $max_h = SizeManager::FULL_MAX_HEIGHT;

        // Check current dimensions.
        $size = wp_getimagesize( $full_path );
        if ( ! $size ) {
            return;
        }

        $orig_w = (int) $size[0];
        $orig_h = (int) $size[1];

        // Already within bounds — no resize needed.
        if ( $orig_w <= $max_w && $orig_h <= $max_h ) {
            return;
        }

        $editor = wp_get_image_editor( $full_path );
        if ( is_wp_error( $editor ) ) {
            error_log( sprintf(
                '[amnext-io] Cannot load editor to resize full #%d: %s',
                $attachment_id,
                $editor->get_error_message()
            ) );
            return;
        }

        // Set high quality for the resize output — this is a conversion source,
        // not the final file. WP default (82) loses too much quality before
        // avifenc/cwebp even start compressing.
        $editor->set_quality( 95 );

        $resized = $editor->resize( $max_w, $max_h, false );
        if ( is_wp_error( $resized ) ) {
            error_log( sprintf(
                '[amnext-io] Resize failed for full #%d: %s',
                $attachment_id,
                $resized->get_error_message()
            ) );
            return;
        }

        // Overwrite the original file in-place (true original is already archived).
        $saved = $editor->save( $full_path );
        if ( is_wp_error( $saved ) ) {
            error_log( sprintf(
                '[amnext-io] Save resized full failed for #%d: %s',
                $attachment_id,
                $saved->get_error_message()
            ) );
            return;
        }

        // Update metadata with new dimensions.
        $metadata = wp_get_attachment_metadata( $attachment_id );
        if ( $metadata ) {
            $new_dims = $editor->get_size();
            $metadata['width']  = $new_dims['width'];
            $metadata['height'] = $new_dims['height'];
            wp_update_attachment_metadata( $attachment_id, $metadata );
        }

        error_log( sprintf(
            '[amnext-io] Resized full #%d from %dx%d to %dx%d (max %dx%d).',
            $attachment_id,
            $orig_w,
            $orig_h,
            $saved['width'],
            $saved['height'],
            $max_w,
            $max_h
        ) );
    }

    /**
     * Process a single pending row.
     */
    private function process_row( int $attachment_id, object $row, array $size_paths ): void {
        // Optimistic lock: mark as processing. Skips if already not pending.
        $this->status_repo->mark_processing( (int) $row->id );

        // Resolve source path. On retry passes after a partial metadata
        // rewrite the resolved path may be the .webp — conversion must always
        // run from the source JPG/PNG so variants get the right names.
        $source_path = $size_paths[ $row->size_name ] ?? null;
        if ( $source_path !== null ) {
            $source_path = MetadataRewriter::strip_webp_suffix( $source_path );
        }

        if ( $source_path === null ) {
            // Size is not in metadata even after regeneration. When the full
            // image is no larger than this size's box the size simply doesn't
            // exist for this attachment — not a failure.
            if ( ! $this->size_is_producible( (string) $row->size_name, $size_paths ) ) {
                $this->status_repo->upsert( $attachment_id, $row->size_name, $row->format, 'skipped', 'size_not_applicable' );
                return;
            }

            $this->status_repo->upsert(
                $attachment_id,
                $row->size_name,
                $row->format,
                'failed',
                'Size missing from attachment metadata and could not be regenerated'
            );
            return;
        }

        if ( ! file_exists( $source_path ) ) {
            $this->status_repo->upsert(
                $attachment_id,
                $row->size_name,
                $row->format,
                'failed',
                'Source file not found: ' . wp_basename( $source_path )
            );
            return;
        }

        // Get converter for this format.
        $converter = $this->converters[ $row->format ] ?? null;

        if ( $converter === null ) {
            $this->status_repo->upsert(
                $attachment_id,
                $row->size_name,
                $row->format,
                'failed',
                'No converter available for format: ' . $row->format
            );
            return;
        }

        // Destination path.
        $dest_path = $this->resolver->get_variant_path( $source_path, $row->format );

        // Build options from settings.
        $options = $this->get_converter_options( $row->format );

        // Convert.
        $success = $converter->convert( $source_path, $dest_path, $options );

        if ( $success ) {
            $file_size = file_exists( $dest_path ) ? (int) filesize( $dest_path ) : null;

            $this->status_repo->upsert(
                $attachment_id,
                $row->size_name,
                $row->format,
                'done',
                null,
                $file_size
            );
        } else {
            $this->status_repo->upsert(
                $attachment_id,
                $row->size_name,
                $row->format,
                'failed',
                'Converter returned false — check error_log for details'
            );
        }
    }

    /**
     * After metadata rewrite: delete intermediate JPG/PNG for amnext_* sizes
     * where all enabled formats are resolved (done or skipped) AND the size's
     * metadata entry already points at .webp ($rewritten_sizes).
     *
     * Terminal states that allow deletion: 'done', 'skipped'.
     * States that block deletion: 'failed', 'pending', 'processing'.
     *
     * When a format is 'done', we verify the variant file exists on disk.
     * When a format is 'skipped', no variant exists — but the intermediate
     * is still pointless (too small to convert = too small to keep).
     *
     * Never deletes the full-size original.
     * Only runs if disable_default_sizes setting is enabled.
     *
     * @param string[] $rewritten_sizes Size names whose metadata points at .webp
     *                                  (from MetadataRewriter::rewrite()). Sizes
     *                                  not in this list keep their JPG — it is
     *                                  still the file metadata serves.
     */
    private function cleanup_intermediates( int $attachment_id, array $size_paths, array $rewritten_sizes ): void {
        $settings = get_option( 'amnext_io_settings', [] );

        // In purely additive mode, skip deletion.
        if ( empty( $settings['disable_default_sizes'] ) ) {
            return;
        }

        $rows = $this->status_repo->get_by_attachment( $attachment_id );

        // Group statuses by size_name => format => status.
        $status_map = [];
        foreach ( $rows as $row ) {
            $status_map[ $row->size_name ][ $row->format ] = $row->status;
        }

        $terminal_states = [ 'done', 'skipped' ];
        $avif_enabled    = $settings['enable_avif'] ?? true;
        $webp_enabled    = $settings['enable_webp'] ?? true;

        foreach ( $size_paths as $size_name => $path ) {
            // Never delete full-size original.
            if ( ! SizeManager::is_amnext_intermediate( $size_name ) ) {
                continue;
            }

            // Only delete once metadata for this size points at .webp —
            // until then the JPG is the file WP is actually serving.
            if ( ! in_array( (string) $size_name, $rewritten_sizes, true ) ) {
                continue;
            }

            // On finalize-only passes metadata may already be rewritten, so the
            // resolved path can be the .webp itself — always operate on the
            // intermediate JPG/PNG base path, never delete the variant.
            $path = MetadataRewriter::strip_webp_suffix( $path );

            $avif_status = $status_map[ $size_name ]['avif'] ?? '';
            $webp_status = $status_map[ $size_name ]['webp'] ?? '';

            // All enabled formats must be in a terminal state (done or skipped).
            $all_resolved = true;
            if ( $avif_enabled && ! in_array( $avif_status, $terminal_states, true ) ) {
                $all_resolved = false;
            }
            if ( $webp_enabled && ! in_array( $webp_status, $terminal_states, true ) ) {
                $all_resolved = false;
            }

            if ( ! $all_resolved ) {
                continue;
            }

            // Safety net: if ALL enabled formats are 'skipped', no variant exists
            // to replace the intermediate — keep the JPG/PNG as the serving file.
            $all_skipped = true;
            if ( $avif_enabled && $avif_status !== 'skipped' ) {
                $all_skipped = false;
            }
            if ( $webp_enabled && $webp_status !== 'skipped' ) {
                $all_skipped = false;
            }
            if ( $all_skipped ) {
                continue;
            }

            // For formats that are 'done', verify variant file exists on disk.
            if ( $avif_status === 'done' && ! $this->resolver->variant_exists( $path, 'avif' ) ) {
                continue;
            }
            if ( $webp_status === 'done' && ! $this->resolver->variant_exists( $path, 'webp' ) ) {
                continue;
            }

            // Delete the intermediate JPG/PNG.
            if ( file_exists( $path ) ) {
                wp_delete_file( $path );

                error_log( sprintf(
                    '[amnext-io] Deleted intermediate %s for attachment #%d (avif=%s, webp=%s).',
                    wp_basename( $path ),
                    $attachment_id,
                    $avif_enabled ? $avif_status : 'disabled',
                    $webp_enabled ? $webp_status : 'disabled'
                ) );
            }
        }
    }

    /**
     * Get converter options from plugin settings.
     *
     * @return array<string, mixed>
     */
    private function get_converter_options( string $format ): array {
        $settings = get_option( 'amnext_io_settings', [] );

        if ( $format === 'avif' ) {
            return [
                'quality' => (int) ( $settings['avif_quality'] ?? 65 ),
                'effort'  => (int) ( $settings['avif_effort'] ?? 6 ),
            ];
        }

        if ( $format === 'webp' ) {
            return [
                'quality' => (int) ( $settings['webp_quality'] ?? 80 ),
            ];
        }

        return [];
    }
}
