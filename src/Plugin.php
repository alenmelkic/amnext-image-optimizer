<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

use AMNext\ImageOptimizer\Admin\MediaLibraryStatus;
use AMNext\ImageOptimizer\Admin\SettingsPage;
use AMNext\ImageOptimizer\Batch\AttachmentEnqueuer;
use AMNext\ImageOptimizer\Batch\BatchProcessor;
use AMNext\ImageOptimizer\Batch\ConversionJob;
use AMNext\ImageOptimizer\Batch\QueueRunner;
use AMNext\ImageOptimizer\Cli\RepairCommand;
use AMNext\ImageOptimizer\Editor\EditorAssets;
use AMNext\ImageOptimizer\Graphql\MediaItemFields;
use AMNext\ImageOptimizer\Hooks\ContentImageFilter;
use AMNext\ImageOptimizer\Hooks\DeleteHook;
use AMNext\ImageOptimizer\Hooks\MediaResponseFilter;
use AMNext\ImageOptimizer\Hooks\UploadHook;
use AMNext\ImageOptimizer\Hooks\UrlRewriteFilter;
use AMNext\ImageOptimizer\Repair\AttachmentRepairer;
use AMNext\ImageOptimizer\Repository\StatusRepository;
use AMNext\ImageOptimizer\Rest\AttachmentStatusEndpoint;
use AMNext\ImageOptimizer\Rest\BatchEndpoint;
use AMNext\ImageOptimizer\Rest\StatusEndpoint;
use AMNext\ImageOptimizer\Rest\VariantsEndpoint;

/**
 * Main plugin bootstrap — singleton.
 *
 * Wires all three layers:
 *   L1 Generation: Converters + ConversionJob + BatchProcessor + UploadHook
 *   L2 Discovery:  VariantResolver + SizeManager
 *   L3 Delivery:   REST endpoints + MediaResponseFilter + UrlRewriteFilter
 */
final class Plugin {

    private static ?self $instance = null;

    private function __construct() {}

    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Wire everything up. Called on `plugins_loaded`.
     */
    public function init(): void {
        // Schema upgrades on plugin update (activation hooks don't re-fire).
        Upgrader::maybe_upgrade();

        // Image size management — register custom sizes, optionally disable defaults.
        $size_manager = new SizeManager();
        $size_manager->register();

        // Shared services.
        $binary_runner    = new BinaryRunner();
        $binary_detector  = new BinaryDetector( $binary_runner );
        $image_inspector  = new ImageInspector();
        $variant_resolver = new VariantResolver();
        $status_repo      = new StatusRepository();
        $metadata_rewriter = new MetadataRewriter();
        $archiver         = new OriginalsArchiver();

        // Serial queue runner + self-healing watchdog.
        $queue_runner = new QueueRunner( $status_repo );
        $queue_runner->register();

        // Shared enqueue logic (used by UploadHook + BatchProcessor).
        $enqueuer = new AttachmentEnqueuer( $image_inspector, $variant_resolver, $status_repo, $queue_runner );

        // L1 — Generation.
        $converters = $this->build_converters( $binary_runner, $binary_detector, $image_inspector );

        // ConversionJob: handles actual conversion when scheduled action fires.
        $size_regenerator = new SizeRegenerator();
        $conversion_job   = new ConversionJob( $variant_resolver, $status_repo, $image_inspector, $metadata_rewriter, $archiver, $size_regenerator, $converters );
        $conversion_job->register();

        // BatchProcessor: bulk-enqueue for "Start Batch" admin action.
        $batch = new BatchProcessor( $enqueuer, $status_repo, $variant_resolver, $queue_runner, $size_regenerator );

        // Repairer: heals attachments whose metadata references missing files.
        $repairer = new AttachmentRepairer(
            $variant_resolver,
            $status_repo,
            $metadata_rewriter,
            $archiver,
            $enqueuer,
            $size_regenerator
        );

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            \WP_CLI::add_command( 'amnext-io repair', new RepairCommand( $repairer ) );
        }

        // UploadHook: enqueue on new uploads.
        $upload = new UploadHook( $enqueuer );
        $upload->register();

        // Cleanup hooks.
        $delete = new DeleteHook( $variant_resolver, $status_repo, $archiver );
        $delete->register();

        // URL rewrite filter (frontend + admin — for deleted intermediates + archived originals).
        $url_rewrite = new UrlRewriteFilter( $archiver );
        $url_rewrite->register();

        // Content filter: wraps classic-editor <img> tags in <picture> with
        // AVIF/WebP sources (baked-in URLs never pass through metadata rewriting).
        $content_filter = new ContentImageFilter();
        $content_filter->register();

        // L3 — Delivery (REST + media filter).
        add_action( 'rest_api_init', function () use ( $status_repo, $variant_resolver, $batch, $binary_detector, $enqueuer, $repairer ) {
            ( new StatusEndpoint( $status_repo, $binary_detector, $batch ) )->register();
            ( new VariantsEndpoint( $variant_resolver ) )->register();
            ( new BatchEndpoint( $batch, $status_repo, $enqueuer, $repairer ) )->register();
            ( new AttachmentStatusEndpoint( $status_repo ) )->register();
        } );

        $media_filter = new MediaResponseFilter( $variant_resolver );
        $media_filter->register();

        // Block editor "images still optimizing" warning.
        $editor_assets = new EditorAssets();
        $editor_assets->register();

        // WPGraphQL conversion-status fields (no-op without WPGraphQL).
        $graphql_fields = new MediaItemFields( $status_repo );
        $graphql_fields->register();

        // Admin UI.
        if ( is_admin() ) {
            $settings = new SettingsPage( $binary_detector, $status_repo, $batch );
            $settings->register();

            // "Optimizacija u toku…" badges in the Media Library + media modal.
            $media_status = new MediaLibraryStatus( $status_repo );
            $media_status->register();
        }
    }

    /**
     * Build enabled converter instances.
     *
     * @return array<\AMNext\ImageOptimizer\Converter\ConverterInterface>
     */
    private function build_converters( BinaryRunner $runner, BinaryDetector $detector, ImageInspector $inspector ): array {
        $converters = [];

        $opts = get_option( 'amnext_io_settings', [] );

        if ( ( $opts['enable_avif'] ?? true ) && $detector->has_avifenc() ) {
            $converters[] = new Converter\AvifConverter( $runner, $detector );
        }

        if ( ( $opts['enable_webp'] ?? true ) && $detector->has_cwebp() ) {
            $converters[] = new Converter\WebpConverter( $runner, $detector, $inspector );
        }

        return $converters;
    }
}
