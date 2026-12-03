<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Executes CLI binaries via proc_open with non-blocking I/O.
 *
 * This is the ONLY way external processes are invoked in this plugin.
 * No shell_exec, no exec, no Symfony Process — proc_open only.
 */
final class BinaryRunner {

    private const DEFAULT_TIMEOUT = 30;

    /**
     * Execute a binary with arguments.
     *
     * Uses array-mode proc_open (PHP 7.4+) to bypass shell entirely.
     * No shell metacharacters are interpreted — arguments are passed directly.
     *
     * @param string   $binary  Absolute path to the binary.
     * @param string[] $args    Arguments (passed directly, no escaping needed).
     * @param int      $timeout Timeout in seconds.
     *
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function execute( string $binary, array $args = [], int $timeout = self::DEFAULT_TIMEOUT ): array {
        // Array mode: bypass shell entirely. Each element is a separate argv entry.
        $command = array_merge( [ $binary ], array_map( 'strval', $args ) );

        $descriptors = [
            0 => [ 'pipe', 'r' ],  // stdin
            1 => [ 'pipe', 'w' ],  // stdout
            2 => [ 'pipe', 'w' ],  // stderr
        ];

        // Suppress warning: on Windows, array-mode proc_open emits
        // "CreateProcess failed, error code: 2" when binary doesn't exist.
        // This is expected during detection — we handle the failure below.
        $process = @proc_open( $command, $descriptors, $pipes );

        if ( ! is_resource( $process ) ) {
            return [
                'exitCode' => -1,
                'stdout'   => '',
                'stderr'   => 'Failed to start process: ' . $binary,
            ];
        }

        // Close stdin — we don't send any input.
        fclose( $pipes[0] );

        // Set stdout and stderr to non-blocking.
        stream_set_blocking( $pipes[1], false );
        stream_set_blocking( $pipes[2], false );

        $stdout  = '';
        $stderr  = '';
        $start   = time();

        while ( true ) {
            $read   = [];
            $write  = null;
            $except = null;

            if ( is_resource( $pipes[1] ) ) {
                $read[] = $pipes[1];
            }
            if ( is_resource( $pipes[2] ) ) {
                $read[] = $pipes[2];
            }

            // Both pipes closed — process finished output.
            if ( empty( $read ) ) {
                break;
            }

            // Timeout check.
            $elapsed = time() - $start;
            if ( $elapsed >= $timeout ) {
                $this->terminate( $process, $pipes );
                return [
                    'exitCode' => -1,
                    'stdout'   => $stdout,
                    'stderr'   => 'Process timed out after ' . $timeout . 's',
                ];
            }

            $remaining = $timeout - $elapsed;
            $changed   = @stream_select( $read, $write, $except, min( $remaining, 1 ) );

            if ( $changed === false ) {
                break;
            }

            foreach ( $read as $pipe ) {
                $chunk = fread( $pipe, 8192 );

                if ( $chunk === false || $chunk === '' ) {
                    if ( feof( $pipe ) ) {
                        fclose( $pipe );
                        // Mark as closed by replacing with null reference.
                        if ( $pipe === $pipes[1] ) {
                            $pipes[1] = null;
                        } else {
                            $pipes[2] = null;
                        }
                    }
                    continue;
                }

                if ( $pipe === $pipes[1] ) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }

            // Re-check if pipes are still open.
            if ( ! is_resource( $pipes[1] ?? null ) && ! is_resource( $pipes[2] ?? null ) ) {
                break;
            }
        }

        // Clean up any remaining open pipes.
        foreach ( [ 1, 2 ] as $i ) {
            if ( is_resource( $pipes[ $i ] ?? null ) ) {
                fclose( $pipes[ $i ] );
            }
        }

        $exit_code = proc_close( $process );

        return [
            'exitCode' => $exit_code,
            'stdout'   => $stdout,
            'stderr'   => $stderr,
        ];
    }

    /**
     * Terminate a running process and close all pipes.
     */
    private function terminate( $process, array &$pipes ): void {
        foreach ( [ 1, 2 ] as $i ) {
            if ( is_resource( $pipes[ $i ] ?? null ) ) {
                fclose( $pipes[ $i ] );
            }
        }

        // Send SIGTERM (15) on Unix; on Windows proc_terminate sends TerminateProcess.
        proc_terminate( $process, 15 );
        proc_close( $process );
    }
}
