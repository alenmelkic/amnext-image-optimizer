<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Rest;

use AMNext\ImageOptimizer\VariantResolver;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * GET /wp-json/amnext-io/v1/variants/{id}
 *
 * Public read — returns optimized variant paths for a given attachment.
 * CRITICAL: Returns /wp-content/... relative paths only. No absolute URLs.
 */
final class VariantsEndpoint {

    private const NAMESPACE = 'amnext-io/v1';

    private VariantResolver $resolver;

    public function __construct( VariantResolver $resolver ) {
        $this->resolver = $resolver;
    }

    public function register(): void {
        register_rest_route( self::NAMESPACE, '/variants/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ $this, 'handle' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'id' => [
                    'required'          => true,
                    'validate_callback' => static function ( $param ): bool {
                        return is_numeric( $param ) && (int) $param > 0;
                    },
                    'sanitize_callback' => static function ( $param ): int {
                        return absint( $param );
                    },
                ],
            ],
        ] );
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function handle( WP_REST_Request $request ) {
        $attachment_id = (int) $request->get_param( 'id' );

        // Verify attachment exists and is an image.
        $post = get_post( $attachment_id );

        if ( ! $post || $post->post_type !== 'attachment' ) {
            return new WP_Error(
                'amnext_io_not_found',
                'Attachment not found.',
                [ 'status' => 404 ]
            );
        }

        $mime = get_post_mime_type( $attachment_id );
        if ( ! $mime || ! str_starts_with( $mime, 'image/' ) ) {
            return new WP_Error(
                'amnext_io_not_image',
                'Attachment is not an image.',
                [ 'status' => 404 ]
            );
        }

        $variants = $this->resolver->get_variants_for_api( $attachment_id );

        $response = rest_ensure_response( $variants );
        $response->header( 'Cache-Control', 'public, max-age=3600' );

        return $response;
    }
}
