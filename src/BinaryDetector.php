<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Detects and validates cwebp and avifenc binaries.
 *
 * Detection strategy:
 *   1. Check user-configured path from amnext_io_settings option.
 *   2. Try hard-coded path: /usr/bin/cwebp or /usr/bin/avifenc.
 *   3. Fallback: run `which cwebp` / `which avifenc` to locate.
 *   4. Validate by running `--version` and parsing output.
 *
 * Results are cached for the duration of the request.
 */
final class BinaryDetector {

    private const CWEBP_DEFAULT_PATH   = '/usr/bin/cwebp';
    private const AVIFENC_DEFAULT_PATH = '/usr/bin/avifenc';
    private const DETECT_TIMEOUT       = 5;

    private BinaryRunner $runner;

    /** @var array<string, array{path: string|null, version: string|null, error: string|null}> */
    private array $cache = [];

    public function __construct( BinaryRunner $runner ) {
        $this->runner = $runner;
    }

    /**
     * Check if cwebp is available.
     */
    public function has_cwebp(): bool {
        return $this->detect_cwebp()['path'] !== null;
    }

    /**
     * Check if avifenc is available.
     */
    public function has_avifenc(): bool {
        return $this->detect_avifenc()['path'] !== null;
    }

    /**
     * Get cwebp path, or null if unavailable.
     */
    public function get_cwebp_path(): ?string {
        return $this->detect_cwebp()['path'];
    }

    /**
     * Get avifenc path, or null if unavailable.
     */
    public function get_avifenc_path(): ?string {
        return $this->detect_avifenc()['path'];
    }

    /**
     * Get full detection info for cwebp.
     *
     * @return array{path: string|null, version: string|null, error: string|null}
     */
    public function detect_cwebp(): array {
        if ( isset( $this->cache['cwebp'] ) ) {
            return $this->cache['cwebp'];
        }

        $this->cache['cwebp'] = $this->detect_binary(
            'cwebp',
            self::CWEBP_DEFAULT_PATH,
            'cwebp_path'
        );

        return $this->cache['cwebp'];
    }

    /**
     * Get full detection info for avifenc.
     *
     * @return array{path: string|null, version: string|null, error: string|null}
     */
    public function detect_avifenc(): array {
        if ( isset( $this->cache['avifenc'] ) ) {
            return $this->cache['avifenc'];
        }

        $this->cache['avifenc'] = $this->detect_binary(
            'avifenc',
            self::AVIFENC_DEFAULT_PATH,
            'avifenc_path'
        );

        return $this->cache['avifenc'];
    }

    /**
     * Get a summary for the admin settings page.
     *
     * @return array{cwebp: array{path: string|null, version: string|null, error: string|null}, avifenc: array{path: string|null, version: string|null, error: string|null}}
     */
    public function get_status_summary(): array {
        return [
            'cwebp'   => $this->detect_cwebp(),
            'avifenc' => $this->detect_avifenc(),
        ];
    }

    /**
     * Clear cached detection results (useful after settings change).
     */
    public function clear_cache(): void {
        $this->cache = [];
    }

    /**
     * Detect a binary by name.
     *
     * @param string $name         Binary name (cwebp or avifenc).
     * @param string $default_path Hard-coded default path.
     * @param string $option_key   Key in amnext_io_settings for user-configured path.
     *
     * @return array{path: string|null, version: string|null, error: string|null}
     */
    private function detect_binary( string $name, string $default_path, string $option_key ): array {
        $error_result = static fn( string $msg ): array => [
            'path'    => null,
            'version' => null,
            'error'   => $msg,
        ];

        // 1. User-configured path.
        $settings  = get_option( 'amnext_io_settings', [] );
        $user_path = $settings[ $option_key ] ?? '';

        if ( $user_path !== '' ) {
            $result = $this->validate_binary( $name, $user_path );
            if ( $result['path'] !== null ) {
                return $result;
            }
            // User path invalid — fall through to defaults but note the error.
            error_log( "[amnext-io] Configured {$name} path invalid: {$user_path}" );
        }

        // 2. Hard-coded default path.
        $result = $this->validate_binary( $name, $default_path );
        if ( $result['path'] !== null ) {
            return $result;
        }

        // 3. Fallback: `which` command.
        $which_path = $this->find_via_which( $name );
        if ( $which_path !== null ) {
            $result = $this->validate_binary( $name, $which_path );
            if ( $result['path'] !== null ) {
                return $result;
            }
        }

        return $error_result(
            sprintf(
                '%s not found. Checked: %s, %s, `which %s`.',
                $name,
                $user_path !== '' ? $user_path : '(no custom path)',
                $default_path,
                $name
            )
        );
    }

    /**
     * Validate a binary at a given path by running its version flag.
     *
     * cwebp uses `-version` (single dash), avifenc uses `--version` (double dash).
     *
     * @return array{path: string|null, version: string|null, error: string|null}
     */
    private function validate_binary( string $name, string $path ): array {
        // cwebp uses single-dash `-version`; avifenc uses `--version`.
        $version_flag = ( $name === 'cwebp' ) ? '-version' : '--version';

        $result = $this->runner->execute( $path, [ $version_flag ], self::DETECT_TIMEOUT );

        if ( $result['exitCode'] !== 0 ) {
            return [
                'path'    => null,
                'version' => null,
                'error'   => sprintf(
                    'Failed to run %s %s (exit %d): %s',
                    $path,
                    $version_flag,
                    $result['exitCode'],
                    trim( $result['stderr'] )
                ),
            ];
        }

        $version = $this->parse_version( $name, $result['stdout'] );

        return [
            'path'    => $path,
            'version' => $version,
            'error'   => null,
        ];
    }

    /**
     * Parse version string from binary output.
     *
     * cwebp --version outputs:    "1.3.2\nlibsharpyuv: 0.2.1"
     * avifenc --version outputs:  "Version: 1.0.4 (dav1d [dec]:1.4.1, ...)"
     */
    private function parse_version( string $name, string $output ): ?string {
        $output = trim( $output );

        if ( $output === '' ) {
            return null;
        }

        if ( $name === 'cwebp' ) {
            // cwebp: first line is the version number, e.g. "1.3.2"
            $first_line = strtok( $output, "\n" );
            $first_line = trim( $first_line );

            if ( preg_match( '/^(\d+\.\d+\.\d+)/', $first_line, $matches ) ) {
                return $matches[1];
            }

            return $first_line;
        }

        if ( $name === 'avifenc' ) {
            // avifenc: "Version: 1.0.4 (dav1d [dec]:1.4.1, ...)"
            if ( preg_match( '/Version:\s*(\d+\.\d+\.\d+)/', $output, $matches ) ) {
                return $matches[1];
            }

            // Fallback: try to find any semver-like pattern.
            if ( preg_match( '/(\d+\.\d+\.\d+)/', $output, $matches ) ) {
                return $matches[1];
            }

            return $output;
        }

        return null;
    }

    /**
     * Try to locate a binary via `which` (Unix) or `where` (Windows).
     */
    private function find_via_which( string $name ): ?string {
        $is_windows = PHP_OS_FAMILY === 'Windows';

        if ( $is_windows ) {
            // Windows: use `where` command.
            $result = $this->runner->execute( 'where', [ $name ], self::DETECT_TIMEOUT );
        } else {
            // Unix: try absolute path first, then bare `which`.
            $result = $this->runner->execute( '/usr/bin/which', [ $name ], self::DETECT_TIMEOUT );

            if ( $result['exitCode'] !== 0 ) {
                $result = $this->runner->execute( 'which', [ $name ], self::DETECT_TIMEOUT );
            }
        }

        if ( $result['exitCode'] !== 0 ) {
            return null;
        }

        // `where` on Windows can return multiple lines — take the first.
        $path = trim( strtok( trim( $result['stdout'] ), "\n" ) );

        if ( $path === '' ) {
            return null;
        }

        // Unix paths start with /, Windows paths start with drive letter (e.g. C:\).
        if ( ! $is_windows && ! str_starts_with( $path, '/' ) ) {
            return null;
        }

        // Reject path traversal sequences.
        if ( str_contains( $path, '..' ) ) {
            return null;
        }

        // Validate resolved path is a real file.
        if ( ! is_file( $path ) ) {
            return null;
        }

        return $path;
    }
}
