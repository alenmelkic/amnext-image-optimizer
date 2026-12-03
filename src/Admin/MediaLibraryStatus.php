<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Admin;

use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * Per-attachment conversion status in the Media Library and media modal.
 *
 * - List mode: an "Optimizacija" column (server-rendered, batch query).
 * - Grid mode + media modal (incl. block editor): media-status.js overlays a
 *   badge on every tile that is still converting or failed, polling the
 *   attachment-status REST endpoint until everything settles. The badge
 *   disappearing = image ready to use.
 */
final class MediaLibraryStatus {

    private const COLUMN = 'amnext_io_status';

    private StatusRepository $status_repo;

    /** @var array<int, array{state: string}>|null Batch cache for the list table page. */
    private ?array $primed = null;

    public function __construct( StatusRepository $status_repo ) {
        $this->status_repo = $status_repo;
    }

    public function register(): void {
        add_filter( 'manage_media_columns', [ $this, 'add_column' ] );
        add_action( 'manage_media_custom_column', [ $this, 'render_column' ], 10, 2 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public function add_column( array $columns ): array {
        $columns[ self::COLUMN ] = __( 'Optimizacija', 'amnext-image-optimizer' );
        return $columns;
    }

    public function render_column( string $column_name, int $attachment_id ): void {
        if ( $column_name !== self::COLUMN ) {
            return;
        }

        if ( ! wp_attachment_is_image( $attachment_id ) ) {
            echo '&mdash;';
            return;
        }

        $state = $this->get_state( $attachment_id );

        switch ( $state ) {
            case 'converting':
                printf(
                    '<span class="amnext-io-state amnext-io-state--converting" data-amnext-state-for="%d">%s</span>',
                    (int) $attachment_id,
                    esc_html__( 'Optimizacija u toku…', 'amnext-image-optimizer' )
                );
                break;
            case 'failed':
                printf(
                    '<span class="amnext-io-state amnext-io-state--failed" data-amnext-state-for="%d">%s</span>',
                    (int) $attachment_id,
                    esc_html__( 'Greška — Retry Failed / Scan & Repair', 'amnext-image-optimizer' )
                );
                break;
            default: // complete | unknown (pre-plugin image) — both safe to use.
                printf(
                    '<span class="amnext-io-state amnext-io-state--complete" data-amnext-state-for="%d">&#10003; %s</span>',
                    (int) $attachment_id,
                    esc_html__( 'Spremno', 'amnext-image-optimizer' )
                );
        }
    }

    /**
     * Batch-fetch states for the whole list-table page on first use
     * (one GROUP BY query instead of one per row).
     */
    private function get_state( int $attachment_id ): string {
        if ( $this->primed === null ) {
            global $wp_query;

            $ids = [];
            foreach ( (array) ( $wp_query->posts ?? [] ) as $post ) {
                if ( isset( $post->ID ) ) {
                    $ids[] = (int) $post->ID;
                }
            }
            $ids[] = $attachment_id;

            $this->primed = $this->status_repo->get_states_for_attachments( $ids );
        }

        if ( ! isset( $this->primed[ $attachment_id ] ) ) {
            $this->primed += $this->status_repo->get_states_for_attachments( [ $attachment_id ] );
        }

        return $this->primed[ $attachment_id ]['state'] ?? 'unknown';
    }

    /**
     * Badge overlay JS/CSS wherever attachment tiles can appear:
     * Media Library (upload.php) and anything with the media modal
     * (post editor, block editor, widgets…).
     */
    public function enqueue_assets( string $hook_suffix ): void {
        $media_screens = [ 'upload.php', 'post.php', 'post-new.php', 'media-new.php' ];
        if ( ! in_array( $hook_suffix, $media_screens, true ) ) {
            return;
        }

        wp_enqueue_style(
            'amnext-io-media-status',
            AMNEXT_IO_URL . 'src/Admin/assets/media-status.css',
            [],
            AMNEXT_IO_VERSION
        );

        wp_enqueue_script(
            'amnext-io-media-status',
            AMNEXT_IO_URL . 'src/Admin/assets/media-status.js',
            [],
            AMNEXT_IO_VERSION,
            true
        );

        wp_localize_script( 'amnext-io-media-status', 'AmnextIOMedia', [
            'restUrl' => esc_url_raw( rest_url( 'amnext-io/v1/' ) ),
            'nonce'   => wp_create_nonce( 'wp_rest' ),
            'labels'  => [
                'converting' => __( 'Optimizacija u toku…', 'amnext-image-optimizer' ),
                'failed'     => __( 'Optimizacija nije uspjela', 'amnext-image-optimizer' ),
                'ready'      => __( 'Spremno', 'amnext-image-optimizer' ),
            ],
        ] );
    }
}
