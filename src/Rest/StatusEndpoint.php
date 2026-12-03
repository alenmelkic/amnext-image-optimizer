<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Rest;

use AMNext\ImageOptimizer\BinaryDetector;
use AMNext\ImageOptimizer\Batch\BatchProcessor;
use AMNext\ImageOptimizer\Repository\StatusRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /wp-json/amnext-io/v1/status
 *
 * Public read — used for admin UI polling and external monitoring.
 * Returns counts, batch state, and binary detection info.
 */
final class StatusEndpoint {

    private const NAMESPACE = 'amnext-io/v1';

    private StatusRepository $status_repo;
    private BinaryDetector $detector;
    private BatchProcessor $batch;

    public function __construct( StatusRepository $status_repo, BinaryDetector $detector, BatchProcessor $batch ) {
        $this->status_repo = $status_repo;
        $this->detector    = $detector;
        $this->batch       = $batch;
    }

    public function register(): void {
        register_rest_route( self::NAMESPACE, '/status', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'handle' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public function handle( WP_REST_Request $request ): WP_REST_Response {
        $counts  = $this->status_repo->get_counts();
        $cwebp   = $this->detector->detect_cwebp();
        $avifenc = $this->detector->detect_avifenc();

        // Never expose filesystem paths publicly. Only include path for
        // authenticated admins who need it for debugging.
        $is_admin = current_user_can( 'manage_options' );

        $data = [
            'counts'        => $counts,
            'batch_running' => $this->batch->is_running(),
            'binaries'      => [
                'cwebp'   => [
                    'available' => $cwebp['path'] !== null,
                    'version'   => $cwebp['version'],
                ] + ( $is_admin ? [ 'path' => $cwebp['path'] ] : [] ),
                'avifenc' => [
                    'available' => $avifenc['path'] !== null,
                    'version'   => $avifenc['version'],
                ] + ( $is_admin ? [ 'path' => $avifenc['path'] ] : [] ),
            ],
            'timestamp'     => gmdate( 'c' ),
        ];

        $response = rest_ensure_response( $data );
        $response->header( 'Cache-Control', 'no-store' );

        return $response;
    }
}
