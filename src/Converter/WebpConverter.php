<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Converter;

use AMNext\ImageOptimizer\BinaryDetector;
use AMNext\ImageOptimizer\BinaryRunner;
use AMNext\ImageOptimizer\ImageInspector;

/**
 * Converts JPEG/PNG images to WebP using cwebp.
 *
 * Smart mode for PNGs:
 *   - If PNG has actual alpha transparency → cwebp -lossless (preserves transparency cleanly)
 *   - If PNG has no alpha or is fully opaque → cwebp -q 80 (lossy, better compression)
 *   - JPEGs are always lossy -q 80
 */
final class WebpConverter implements ConverterInterface {

    private const DEFAULT_QUALITY = 80;

    private BinaryRunner $runner;
    private BinaryDetector $detector;
    private ImageInspector $inspector;

    public function __construct( BinaryRunner $runner, BinaryDetector $detector, ImageInspector $inspector ) {
        $this->runner    = $runner;
        $this->detector  = $detector;
        $this->inspector = $inspector;
    }

    public function convert( string $source_path, string $dest_path, array $options = [] ): bool {
        // Idempotency: skip if variant exists and is newer than source.
        if ( file_exists( $dest_path ) && filemtime( $dest_path ) >= filemtime( $source_path ) ) {
            return true;
        }

        $binary = $this->detector->get_cwebp_path();
        if ( $binary === null ) {
            error_log( '[amnext-io] cwebp binary not found, cannot convert: ' . $source_path );
            return false;
        }

        $quality    = (int) ( $options['quality'] ?? self::DEFAULT_QUALITY );
        $use_lossless = $this->should_use_lossless( $source_path );

        $args = $this->build_args( $source_path, $dest_path, $quality, $use_lossless );

        $result = $this->runner->execute( $binary, $args );

        if ( $result['exitCode'] !== 0 ) {
            error_log( sprintf(
                '[amnext-io] cwebp failed (exit %d) for %s: %s',
                $result['exitCode'],
                $source_path,
                trim( $result['stderr'] )
            ) );

            // Clean up partial output.
            if ( file_exists( $dest_path ) ) {
                wp_delete_file( $dest_path );
            }

            return false;
        }

        // Verify output was actually created.
        if ( ! file_exists( $dest_path ) ) {
            error_log( '[amnext-io] cwebp reported success but output missing: ' . $dest_path );
            return false;
        }

        return true;
    }

    public function get_format(): string {
        return 'webp';
    }

    public function get_name(): string {
        return 'WebP (cwebp)';
    }

    /**
     * Determine if lossless mode should be used.
     *
     * Only for PNGs with actual pixel-level transparency.
     */
    private function should_use_lossless( string $source_path ): bool {
        $mime = $this->inspector->get_mime( $source_path );

        if ( strtolower( $mime ) !== 'image/png' ) {
            return false;
        }

        return $this->inspector->has_alpha( $source_path );
    }

    /**
     * Build cwebp argument list.
     *
     * @return string[]
     */
    private function build_args( string $source_path, string $dest_path, int $quality, bool $lossless ): array {
        $args = [];

        if ( $lossless ) {
            // -lossless preserves transparency cleanly.
            $args[] = '-lossless';
            // -z compression method (0=fast, 9=slowest/best). 6 is good balance.
            $args[] = '-z';
            $args[] = '6';
        } else {
            $args[] = '-q';
            $args[] = (string) $quality;
        }

        // Alpha compression for lossy mode (if source has alpha but we still use lossy).
        // -alpha_q 100 preserves alpha quality in lossy mode.
        $args[] = '-alpha_q';
        $args[] = '100';

        // Metadata: strip all (EXIF, XMP, ICC) — we only need pixels.
        $args[] = '-metadata';
        $args[] = 'none';

        // Multi-threaded encoding.
        $args[] = '-mt';

        // Input and output.
        $args[] = $source_path;
        $args[] = '-o';
        $args[] = $dest_path;

        return $args;
    }
}
