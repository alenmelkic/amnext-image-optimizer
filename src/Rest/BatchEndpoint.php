<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Rest;

use AMNext\ImageOptimizer\Batch\AttachmentEnqueuer;
use AMNext\ImageOptimizer\Batch\BatchProcessor;
use AMNext\ImageOptimizer\Repair\AttachmentRepairer;
use AMNext\ImageOptimizer\Repository\StatusRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * POST endpoints for batch operations.
 *
 * All routes require manage_options capability + valid nonce.
 *
 * POST /wp-json/amnext-io/v1/batch/start
 * POST /wp-json/amnext-io/v1/batch/stop
 * POST /wp-json/amnext-io/v1/batch/retry-failed
 */
final class BatchEndpoint {

    private const NAMESPACE   = 'amnext-io/v1';
    private const NONCE_ACTION = 'amnext_io_batch';

    private BatchProcessor $batch;
    private StatusRepository $status_repo;
    private AttachmentEnqueuer $enqueuer;
    private AttachmentRepairer $repairer;

    public function __construct( BatchProcessor $batch, StatusRepository $status_repo, AttachmentEnqueuer $enqueuer, AttachmentRepairer $repairer ) {
        $this->batch       = $batch;
        $this->status_repo = $status_repo;
        $this->enqueuer    = $enqueuer;
        $this->repairer    = $repairer;
    }

    public function register(): void {
        $auth = [ $this, 'check_permissions' ];

        register_rest_route( self::NAMESPACE, '/batch/start', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'handle_start' ],
            'permission_callback' => $auth,
        ] );

        register_rest_route( self::NAMESPACE, '/batch/stop', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'handle_stop' ],
            'permission_callback' => $auth,
        ] );

        register_rest_route( self::NAMESPACE, '/batch/retry-failed', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'handle_retry_failed' ],
            'permission_callback' => $auth,
        ] );

        register_rest_route( self::NAMESPACE, '/cleanup-orphaned', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'handle_cleanup_orphaned' ],
            'permission_callback' => $auth,
        ] );

        register_rest_route( self::NAMESPACE, '/repair', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ $this, 'handle_repair' ],
            'permission_callback' => $auth,
            'args'                => [
                'offset'  => [ 'type' => 'integer', 'default' => 0, 'minimum' => 0 ],
                'limit'   => [ 'type' => 'integer', 'default' => 100, 'minimum' => 1, 'maximum' => 500 ],
                'dry_run' => [ 'type' => 'boolean', 'default' => false ],
            ],
        ] );
    }

    /**
     * Permission check: manage_options + valid nonce.
     *
     * @return true|WP_Error
     */
    public function check_permissions( WP_REST_Request $request ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error(
                'amnext_io_forbidden',
                'You do not have permission to perform this action.',
                [ 'status' => 403 ]
            );
        }

        $nonce = $request->get_header( 'X-WP-Nonce' );
        if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
            return new WP_Error(
                'amnext_io_nonce_invalid',
                'Invalid or missing security token.',
                [ 'status' => 403 ]
            );
        }

        return true;
    }

    /**
     * POST /batch/start — enqueue entire media library.
     */
    public function handle_start( WP_REST_Request $request ): WP_REST_Response {
        if ( $this->batch->is_running() ) {
            return rest_ensure_response( [
                'enqueued' => 0,
                'message'  => 'Batch is already running.',
            ] );
        }

        $enqueued = $this->batch->enqueue_existing_library();

        return rest_ensure_response( [
            'enqueued' => $enqueued,
            'message'  => sprintf( '%d attachments enqueued for conversion.', $enqueued ),
        ] );
    }

    /**
     * POST /batch/stop — cancel all scheduled conversion jobs.
     */
    public function handle_stop( WP_REST_Request $request ): WP_REST_Response {
        if ( ! $this->batch->is_running() ) {
            return rest_ensure_response( [
                'cancelled' => 0,
                'message'   => 'No batch is currently running.',
            ] );
        }

        $cancelled = $this->batch->stop_batch();

        return rest_ensure_response( [
            'cancelled' => $cancelled,
            'message'   => sprintf( 'Batch stopped. %d pending items remain.', $cancelled ),
        ] );
    }

    /**
     * POST /batch/retry-failed — reset failed rows to pending and re-schedule.
     */
    public function handle_retry_failed( WP_REST_Request $request ): WP_REST_Response {
        // Get failed attachment IDs before reset.
        $failed_rows = $this->status_repo->get_recent_failures( 1000 );
        $attachment_ids = array_unique( array_map(
            static fn( object $row ): int => (int) $row->attachment_id,
            $failed_rows
        ) );

        // Reset failed → pending.
        $reset = $this->status_repo->reset_failed();

        // Re-schedule affected attachments.
        foreach ( $attachment_ids as $id ) {
            $this->enqueuer->schedule( $id );
        }

        return rest_ensure_response( [
            'reset'   => $reset,
            'message' => sprintf( '%d failed items reset to pending and re-scheduled.', $reset ),
        ] );
    }

    /**
     * POST /repair — scan a chunk of the library for attachments whose
     * metadata references missing files, and re-run the pipeline for them.
     *
     * Chunked: call again with next_offset until it returns null.
     */
    public function handle_repair( WP_REST_Request $request ): WP_REST_Response {
        $offset  = (int) $request->get_param( 'offset' );
        $limit   = (int) $request->get_param( 'limit' );
        $dry_run = (bool) $request->get_param( 'dry_run' );

        $page = $this->repairer->find_broken( $limit, $offset );

        $repaired      = 0;
        $unrecoverable = 0;
        $details       = [];

        foreach ( $page['broken'] as $id => $missing ) {
            $id = (int) $id;

            if ( $dry_run ) {
                $details[] = [
                    'id'      => $id,
                    'status'  => 'broken',
                    'missing' => $missing,
                ];
                continue;
            }

            $result    = $this->repairer->repair( $id );
            $details[] = [
                'id'      => $id,
                'status'  => $result['status'],
                'missing' => $missing,
                'detail'  => $result['detail'],
            ];

            if ( $result['status'] === 'repaired' ) {
                ++$repaired;
            } elseif ( $result['status'] === 'unrecoverable' ) {
                ++$unrecoverable;
            }
        }

        return rest_ensure_response( [
            'scanned'       => $page['scanned'],
            'broken'        => count( $page['broken'] ),
            'repaired'      => $repaired,
            'unrecoverable' => $unrecoverable,
            'details'       => $details,
            'next_offset'   => $page['done'] ? null : $offset + $page['scanned'],
            'message'       => sprintf(
                '%s %d attachments: %d broken, %d repaired, %d unrecoverable.',
                $dry_run ? 'Scanned (dry run)' : 'Scanned',
                $page['scanned'],
                count( $page['broken'] ),
                $repaired,
                $unrecoverable
            ),
        ] );
    }

    /**
     * POST /cleanup-orphaned — delete .avif/.webp files that don't match amnext_* sizes.
     */
    public function handle_cleanup_orphaned( WP_REST_Request $request ): WP_REST_Response {
        // Mutex: prevent concurrent cleanup scans.
        if ( get_transient( 'amnext_io_cleanup_running' ) ) {
            return rest_ensure_response( [
                'deleted' => 0,
                'scanned' => 0,
                'message' => 'Cleanup already in progress. Try again later.',
            ] );
        }
        set_transient( 'amnext_io_cleanup_running', true, 300 ); // 5min auto-expire.

        $upload_dir = wp_get_upload_dir();
        $base_dir   = $upload_dir['basedir'];

        if ( ! is_dir( $base_dir ) ) {
            delete_transient( 'amnext_io_cleanup_running' );
            return rest_ensure_response( [
                'deleted' => 0,
                'scanned' => 0,
                'message' => 'Uploads directory not found.',
            ] );
        }

        // Build regex for valid amnext_* size patterns in filenames.
        $size_defs = \AMNext\ImageOptimizer\SizeManager::get_size_definitions();
        $dim_patterns = [];
        foreach ( $size_defs as [ $w, $h ] ) {
            // WP may produce smaller dimensions for images that don't fill the bounding box.
            // Match any dimension pattern like -1440x1080, -1200x900, etc.
            $dim_patterns[] = preg_quote( "{$w}x{$h}", '/' );
        }

        // A valid variant is either:
        // 1. Full original: photo.jpg.avif (no dimension suffix before extension)
        // 2. Amnext size: photo-{WxH}.jpg.avif where WxH matches a known size
        // We consider "orphaned" any variant with a dimension suffix that doesn't match.
        $scanned   = 0;
        $deleted   = 0;
        $max_files = 50000; // Safety cap to prevent runaway scans.

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $base_dir, \FilesystemIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ( $iterator as $file ) {
            $path = $file->getPathname();
            $name = $file->getFilename();

            // Only check .avif and .webp files.
            if ( ! preg_match( '/\.(avif|webp)$/i', $name ) ) {
                continue;
            }

            ++$scanned;

            // Safety cap.
            if ( $scanned > $max_files ) {
                break;
            }

            // Strip the .avif/.webp extension to get the base image name.
            $base_name = preg_replace( '/\.(avif|webp)$/i', '', $name );

            // Check if this has a dimension suffix (e.g. photo-150x150.jpg).
            if ( ! preg_match( '/-(\d+x\d+)\.[a-z]+$/i', $base_name, $m ) ) {
                // No dimension suffix = full-size variant, always valid.
                continue;
            }

            $dims = $m[1];

            // Check if dims match any amnext_* size definition.
            $is_valid = false;
            foreach ( $size_defs as [ $w, $h ] ) {
                if ( $dims === "{$w}x{$h}" ) {
                    $is_valid = true;
                    break;
                }
            }

            // Also allow dimensions that are proportionally smaller (WP may
            // produce e.g. 1440x810 instead of 1440x1080 for wide images).
            // We check: does either the width or height match a defined size?
            if ( ! $is_valid ) {
                [ $dw, $dh ] = explode( 'x', $dims );
                foreach ( $size_defs as [ $w, $h ] ) {
                    if ( (int) $dw === $w || (int) $dh === $h ) {
                        $is_valid = true;
                        break;
                    }
                }
            }

            if ( ! $is_valid ) {
                $normalized = wp_normalize_path( $path );
                // Skip symlinks — only delete regular files.
                if ( is_link( $path ) ) {
                    continue;
                }
                // Verify path stays within uploads (defence in depth).
                if ( strpos( $normalized, wp_normalize_path( $base_dir ) ) !== 0 ) {
                    continue;
                }
                wp_delete_file( $normalized );
                ++$deleted;
            }
        }

        delete_transient( 'amnext_io_cleanup_running' );

        return rest_ensure_response( [
            'deleted' => $deleted,
            'scanned' => $scanned,
            'message' => sprintf( 'Scanned %d variant files, deleted %d orphans.', $scanned, $deleted ),
        ] );
    }
}
