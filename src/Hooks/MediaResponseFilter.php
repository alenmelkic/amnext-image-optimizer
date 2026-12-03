<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Hooks;

use AMNext\ImageOptimizer\VariantResolver;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Adds `amnext_optimized_formats` field to /wp/v2/media REST responses.
 *
 * Returns the list of optimized format names that exist for the 'full' size.
 * Example: ['avif', 'webp'] when both variants exist.
 */
final class MediaResponseFilter {

    private VariantResolver $resolver;

    public function __construct( VariantResolver $resolver ) {
        $this->resolver = $resolver;
    }

    public function register(): void {
        add_filter( 'rest_prepare_attachment', [ $this, 'add_formats_field' ], 10, 3 );
    }

    /**
     * @param WP_REST_Response $response
     * @param WP_Post          $post
     * @param WP_REST_Request  $request
     * @return WP_REST_Response
     */
    public function add_formats_field( WP_REST_Response $response, WP_Post $post, WP_REST_Request $request ): WP_REST_Response {
        $attachment_id = $post->ID;

        $full_path = $this->resolver->get_size_path( $attachment_id, 'full' );
        if ( $full_path === null ) {
            $response->data['amnext_optimized_formats'] = [];
            return $response;
        }

        $formats = [];

        if ( $this->resolver->variant_exists( $full_path, 'avif' ) ) {
            $formats[] = 'avif';
        }
        if ( $this->resolver->variant_exists( $full_path, 'webp' ) ) {
            $formats[] = 'webp';
        }

        $response->data['amnext_optimized_formats'] = $formats;

        return $response;
    }
}
