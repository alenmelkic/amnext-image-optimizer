<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

use AMNext\ImageOptimizer\Admin\SettingsPage;
use AMNext\ImageOptimizer\Batch\BatchProcessor;
use AMNext\ImageOptimizer\Hooks\DeleteHook;
use AMNext\ImageOptimizer\Hooks\MediaResponseFilter;
use AMNext\ImageOptimizer\Hooks\UploadHook;
use AMNext\ImageOptimizer\Repository\StatusRepository;
use AMNext\ImageOptimizer\Rest\BatchEndpoint;
use AMNext\ImageOptimizer\Rest\StatusEndpoint;
use AMNext\ImageOptimizer\Rest\VariantsEndpoint;

/**
 * Main plugin bootstrap — singleton.
 *
 * Wires all three layers:
 *   L1 Generation: Converters + BatchProcessor + UploadHook
 *   L2 Discovery:  VariantResolver
 *   L3 Delivery:   REST endpoints + MediaResponseFilter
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
        // Shared services.
        $binary_runner    = new BinaryRunner();
        $binary_detector  = new BinaryDetector( $binary_runner );
        $image_inspector  = new ImageInspector();
        $variant_resolver = new VariantResolver();
        $status_repo      = new StatusRepository();

        // L1 — Generation.
        $converters = $this->build_converters( $binary_runner, $binary_detector );
        $batch      = new BatchProcessor( $converters, $image_inspector, $variant_resolver, $status_repo );
        $upload     = new UploadHook( $batch, $image_inspector, $status_repo );
        $upload->register();

        // Cleanup.
        $delete = new DeleteHook( $variant_resolver, $status_repo );
        $delete->register();

        // L3 — Delivery (REST + media filter).
        add_action( 'rest_api_init', function () use ( $status_repo, $variant_resolver, $batch ) {
            ( new StatusEndpoint( $status_repo ) )->register();
            ( new VariantsEndpoint( $variant_resolver ) )->register();
            ( new BatchEndpoint( $batch, $status_repo ) )->register();
        } );

        $media_filter = new MediaResponseFilter( $variant_resolver );
        $media_filter->register();

        // Admin UI.
        if ( is_admin() ) {
            $settings = new SettingsPage( $binary_detector, $status_repo );
            $settings->register();
        }
    }

    /**
     * Build enabled converter instances.
     *
     * @return array<\AMNext\ImageOptimizer\Converter\ConverterInterface>
     */
    private function build_converters( BinaryRunner $runner, BinaryDetector $detector ): array {
        $converters = [];

        $opts = get_option( 'amnext_io_settings', [] );

        if ( ( $opts['enable_avif'] ?? true ) && $detector->has_avifenc() ) {
            $converters[] = new Converter\AvifConverter( $runner, $detector );
        }

        if ( ( $opts['enable_webp'] ?? true ) && $detector->has_cwebp() ) {
            $converters[] = new Converter\WebpConverter( $runner, $detector );
        }

        return $converters;
    }
}
