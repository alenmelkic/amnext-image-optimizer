<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Hooks;

use AMNext\ImageOptimizer\Batch\AttachmentEnqueuer;

/**
 * Hooks into new media uploads to enqueue conversion jobs.
 *
 * Lightweight wrapper: delegates enumerate+skip+insert logic to AttachmentEnqueuer.
 * Actual conversion happens in ConversionJob.
 */
final class UploadHook {

    private const CONVERT_HOOK = 'amnext_io_convert_attachment';

    private AttachmentEnqueuer $enqueuer;

    public function __construct( AttachmentEnqueuer $enqueuer ) {
        $this->enqueuer = $enqueuer;
    }

    public function register(): void {
        add_filter( 'wp_generate_attachment_metadata', [ $this, 'on_metadata_generated' ], 20, 2 );

        // Legacy bridge: pre-0.4.0 scheduled events fire this hook — keep it
        // so already-queued events still process after an upgrade.
        add_action( self::CONVERT_HOOK, [ $this, 'handle_scheduled_conversion' ] );
    }

    /**
     * Called after WP generates intermediate sizes for an upload.
     *
     * @return array Unmodified metadata (filter passthrough).
     */
    public function on_metadata_generated( array $metadata, int $attachment_id ): array {
        $formats = $this->enqueuer->get_enabled_formats();

        if ( empty( $formats ) ) {
            return $metadata;
        }

        $has_pending = $this->enqueuer->enqueue_attachment( $attachment_id, $formats );

        if ( $has_pending ) {
            $this->enqueuer->schedule( $attachment_id );
        }

        return $metadata;
    }

    /**
     * Bridge handler: convert hook → process action that ConversionJob listens to.
     */
    public function handle_scheduled_conversion( int $attachment_id ): void {
        do_action( 'amnext_io_process_attachment', $attachment_id );
    }
}
