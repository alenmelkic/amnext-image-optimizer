<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Converter;

use AMNext\ImageOptimizer\BinaryDetector;
use AMNext\ImageOptimizer\BinaryRunner;

/**
 * Converts JPEG/PNG images to AVIF using avifenc.
 *
 * Default: lossy q65, speed 4 (effort 6 → speed = 10 - effort).
 * Uses modern `-q` flag (avifenc >= 1.0). The deprecated `--min`/`--max` flags
 * are NOT used — they silently produce q0 (worst quality) in avifenc >= 1.0.
 *
 * ICC profiles are stripped by default (`--ignore-icc`) to avoid bloated output.
 * A 557KB ICC profile in the source would otherwise be copied verbatim into the AVIF.
 */
final class AvifConverter implements ConverterInterface {

    private const DEFAULT_QUALITY = 65;
    private const DEFAULT_EFFORT  = 6;

    private BinaryRunner $runner;
    private BinaryDetector $detector;

    public function __construct( BinaryRunner $runner, BinaryDetector $detector ) {
        $this->runner   = $runner;
        $this->detector = $detector;
    }

    public function convert( string $source_path, string $dest_path, array $options = [] ): bool {
        // Idempotency: skip if variant exists and is newer than source.
        if ( file_exists( $dest_path ) && filemtime( $dest_path ) >= filemtime( $source_path ) ) {
            return true;
        }

        $binary = $this->detector->get_avifenc_path();
        if ( $binary === null ) {
            error_log( '[amnext-io] avifenc binary not found, cannot convert: ' . $source_path );
            return false;
        }

        $quality = (int) ( $options['quality'] ?? self::DEFAULT_QUALITY );
        $effort  = (int) ( $options['effort'] ?? self::DEFAULT_EFFORT );

        // avifenc "speed" is inverse of effort: speed = 10 - effort.
        $speed = max( 0, min( 10, 10 - $effort ) );

        $args = [
            '-q', (string) $quality,
            '--speed', (string) $speed,
            '--jobs', '1',
            '--depth', '8',
            '--yuv', '420',
            '--ignore-icc',
            '--ignore-exif',
            '--ignore-xmp',
            $source_path,
            $dest_path,
        ];

        $result = $this->runner->execute( $binary, $args );

        if ( $result['exitCode'] !== 0 ) {
            error_log( sprintf(
                '[amnext-io] avifenc failed (exit %d) for %s: %s',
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
            error_log( '[amnext-io] avifenc reported success but output missing: ' . $dest_path );
            return false;
        }

        return true;
    }

    public function get_format(): string {
        return 'avif';
    }

    public function get_name(): string {
        return 'AVIF (avifenc)';
    }
}
