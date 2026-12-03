<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Graphql;

use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * WPGraphQL: exposes conversion status on MediaItem so the headless frontend
 * can decide whether it is safe to emit AVIF/WebP <source> tags.
 *
 *   mediaItem { amnextConversionState amnextConversionComplete }
 *
 * amnextConversionState:    complete | converting | failed | unknown
 *                           ('unknown' = image predates the plugin).
 * amnextConversionComplete: true unless state is converting or failed.
 *
 * No-op when WPGraphQL is not active.
 */
final class MediaItemFields {

    private StatusRepository $status_repo;

    public function __construct( StatusRepository $status_repo ) {
        $this->status_repo = $status_repo;
    }

    public function register(): void {
        add_action( 'graphql_register_types', [ $this, 'register_fields' ] );
    }

    public function register_fields(): void {
        if ( ! function_exists( 'register_graphql_field' ) ) {
            return;
        }

        register_graphql_field( 'MediaItem', 'amnextConversionState', [
            'type'        => 'String',
            'description' => 'amNext Image Optimizer conversion state: complete, converting, failed, or unknown (pre-plugin image).',
            'resolve'     => function ( $source ): string {
                return $this->resolve_state( $source );
            },
        ] );

        register_graphql_field( 'MediaItem', 'amnextConversionComplete', [
            'type'        => 'Boolean',
            'description' => 'True when AVIF/WebP conversion is finished (or the image predates the optimizer).',
            'resolve'     => function ( $source ): bool {
                $state = $this->resolve_state( $source );
                return ! in_array( $state, [ 'converting', 'failed' ], true );
            },
        ] );
    }

    /**
     * @param mixed $source WPGraphQL MediaItem model.
     */
    private function resolve_state( $source ): string {
        $id = 0;
        if ( is_object( $source ) && isset( $source->databaseId ) ) {
            $id = (int) $source->databaseId;
        }

        if ( $id <= 0 ) {
            return 'unknown';
        }

        $states = $this->status_repo->get_states_for_attachments( [ $id ] );

        return $states[ $id ]['state'] ?? 'unknown';
    }
}
