<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Cli;

use AMNext\ImageOptimizer\Repair\AttachmentRepairer;
use WP_CLI;

/**
 * WP-CLI: find and repair attachments whose metadata references missing files.
 *
 *   wp amnext-io repair --dry-run          Scan the whole library, report only.
 *   wp amnext-io repair                    Scan and repair everything broken.
 *   wp amnext-io repair --ids=12,34        Repair specific attachments.
 *   wp amnext-io repair --limit=20         Stop after 20 broken attachments.
 */
final class RepairCommand {

    private const PAGE_SIZE = 100;

    private AttachmentRepairer $repairer;

    public function __construct( AttachmentRepairer $repairer ) {
        $this->repairer = $repairer;
    }

    /**
     * Find and repair broken attachments.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Report broken attachments without repairing them.
     *
     * [--ids=<ids>]
     * : Comma-separated attachment IDs to check/repair (skips the full scan).
     *
     * [--limit=<n>]
     * : Stop after this many broken attachments.
     *
     * @param string[]              $args
     * @param array<string, string> $assoc_args
     */
    public function __invoke( array $args, array $assoc_args ): void {
        $dry_run = isset( $assoc_args['dry-run'] );
        $limit   = (int) ( $assoc_args['limit'] ?? 0 );

        $found         = 0;
        $repaired      = 0;
        $unrecoverable = 0;

        $handle_broken = function ( int $id, array $missing ) use ( $dry_run, &$repaired, &$unrecoverable ): void {
            WP_CLI::log( sprintf( '#%d broken — missing: %s', $id, implode( ', ', $missing ) ) );

            if ( $dry_run ) {
                return;
            }

            $result = $this->repairer->repair( $id );
            if ( $result['status'] === 'repaired' ) {
                ++$repaired;
                WP_CLI::log( sprintf( '#%d repaired: %s', $id, $result['detail'] ) );
            } elseif ( $result['status'] === 'unrecoverable' ) {
                ++$unrecoverable;
                WP_CLI::warning( sprintf( '#%d unrecoverable: %s', $id, $result['detail'] ) );
            }
        };

        if ( ! empty( $assoc_args['ids'] ) ) {
            $ids = array_filter( array_map( 'intval', explode( ',', (string) $assoc_args['ids'] ) ) );

            foreach ( $ids as $id ) {
                $missing = $this->repairer->get_missing_files( $id );
                if ( empty( $missing ) ) {
                    WP_CLI::log( sprintf( '#%d healthy.', $id ) );
                    continue;
                }
                ++$found;
                $handle_broken( $id, $missing );
            }
        } else {
            $offset = 0;

            while ( true ) {
                $page = $this->repairer->find_broken( self::PAGE_SIZE, $offset );

                foreach ( $page['broken'] as $id => $missing ) {
                    ++$found;
                    $handle_broken( (int) $id, $missing );

                    if ( $limit > 0 && $found >= $limit ) {
                        break 2;
                    }
                }

                if ( $page['done'] ) {
                    break;
                }

                $offset += self::PAGE_SIZE;
            }
        }

        if ( $dry_run ) {
            WP_CLI::success( sprintf( 'Dry run: %d broken attachment(s) found.', $found ) );
        } else {
            WP_CLI::success( sprintf(
                '%d broken found, %d repaired (re-enqueued for conversion), %d unrecoverable.',
                $found,
                $repaired,
                $unrecoverable
            ) );
        }
    }
}
