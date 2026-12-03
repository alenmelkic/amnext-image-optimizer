<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Rest;

use AMNext\ImageOptimizer\Repository\StatusRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /wp-json/amnext-io/v1/attachment-status?include=12,34,56
 *
 * Per-attachment conversion state for the block editor warning and any
 * frontend that wants to know whether an image is safe to render with
 * AVIF/WebP sources.
 *
 * Public read (exposes only status counts, no paths), never cached.
 *
 * Response: { "12": { "state": "converting", "pending": 4, ... }, ... }
 * state ∈ converting | failed | complete | unknown ('unknown' = image predates
 * the plugin — treat as complete).
 */
final class AttachmentStatusEndpoint {

    private const NAMESPACE = 'amnext-io/v1';
    private const MAX_IDS   = 100;

    private StatusRepository $status_repo;

    public function __construct( StatusRepository $status_repo ) {
        $this->status_repo = $status_repo;
    }

    public function register(): void {
        register_rest_route( self::NAMESPACE, '/attachment-status', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'handle' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'include' => [
                    'type'        => 'string',
                    'required'    => true,
                    'description' => 'Comma-separated attachment IDs (max 100).',
                ],
            ],
        ] );
    }

    public function handle( WP_REST_Request $request ): WP_REST_Response {
        $include = (string) $request->get_param( 'include' );
        $ids     = array_slice(
            array_values( array_filter( array_map( 'intval', explode( ',', $include ) ) ) ),
            0,
            self::MAX_IDS
        );

        $states = $this->status_repo->get_states_for_attachments( $ids );

        $response = rest_ensure_response( (object) $states );
        $response->header( 'Cache-Control', 'no-store' );

        return $response;
    }
}
