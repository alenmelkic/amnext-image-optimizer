<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Batch;

use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * Serial queue runner + watchdog.
 *
 * The status table is the queue. Instead of scheduling one cron event per
 * attachment (10 bulk uploads = 10 simultaneous jobs in one wp-cron request,
 * which times out under encode load), a single runner event drains pending
 * attachments one at a time within a small time budget, then re-schedules
 * itself until the queue is empty.
 *
 * The watchdog runs every 5 minutes and provides self-healing:
 *   - requeues rows stuck in 'processing' (worker died mid-run), failing them
 *     permanently after MAX_ATTEMPTS so they surface in the dashboard
 *   - re-runs the finalize pass (metadata rewrite + cleanup) for attachments
 *     where a worker died between conversion and metadata rewrite
 *   - kicks the runner whenever pending work exists
 *
 * For reliable production behavior pair this with a real server cron hitting
 * wp-cron.php every minute (see INSTALL.md) — wp-cron alone only fires on
 * traffic.
 */
final class QueueRunner {

    public const RUN_HOOK      = 'amnext_io_run_queue';
    public const WATCHDOG_HOOK = 'amnext_io_watchdog';
    public const PAUSE_OPTION  = 'amnext_io_queue_paused';

    private const LOCK_OPTION  = 'amnext_io_runner_lock';
    private const LOCK_TTL     = 600; // Steal a lock older than 10 minutes (dead runner).
    private const TIME_BUDGET  = 20;  // Seconds of conversion work per runner invocation.
    private const CHAIN_DELAY  = 10;  // Seconds until the next runner event when work remains.

    private const STALE_MINUTES = 10;
    private const MAX_ATTEMPTS  = 3;

    private const FINALIZE_TRANSIENT = 'amnext_io_finalize_attempted';

    private StatusRepository $status_repo;

    public function __construct( StatusRepository $status_repo ) {
        $this->status_repo = $status_repo;
    }

    public function register(): void {
        add_action( self::RUN_HOOK, [ $this, 'run' ] );
        add_action( self::WATCHDOG_HOOK, [ $this, 'watchdog' ] );
        add_filter( 'cron_schedules', [ $this, 'add_interval' ] );
        add_action( 'init', [ $this, 'ensure_watchdog_scheduled' ] );
    }

    /**
     * @param array<string, array{interval: int, display: string}> $schedules
     * @return array<string, array{interval: int, display: string}>
     */
    public function add_interval( array $schedules ): array {
        $schedules['amnext_io_5min'] = [
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display'  => 'Every 5 Minutes (amNext Image Optimizer)',
        ];
        return $schedules;
    }

    public function ensure_watchdog_scheduled(): void {
        if ( ! wp_next_scheduled( self::WATCHDOG_HOOK ) ) {
            wp_schedule_event( time() + MINUTE_IN_SECONDS, 'amnext_io_5min', self::WATCHDOG_HOOK );
        }
    }

    /**
     * Schedule a runner event ASAP (idempotent — one event serves any number
     * of enqueued attachments). Clears a paused queue: a fresh upload means
     * the editor expects conversion to happen.
     */
    public function kick(): void {
        delete_option( self::PAUSE_OPTION );

        if ( ! wp_next_scheduled( self::RUN_HOOK ) ) {
            wp_schedule_single_event( time(), self::RUN_HOOK );
        }

        if ( function_exists( 'spawn_cron' ) ) {
            spawn_cron();
        }
    }

    /**
     * Pause the queue (Stop Batch). Runner and watchdog no-op until the next
     * kick() / Start Batch / Retry Failed.
     */
    public function pause(): void {
        update_option( self::PAUSE_OPTION, '1', false );
        wp_clear_scheduled_hook( self::RUN_HOOK );
    }

    public function is_paused(): bool {
        return (bool) get_option( self::PAUSE_OPTION );
    }

    /**
     * Drain pending attachments serially within the time budget, then
     * re-schedule if work remains.
     */
    public function run(): void {
        if ( $this->is_paused() || ! $this->acquire_lock() ) {
            return;
        }

        try {
            $deadline = time() + $this->time_budget();
            $last_id  = 0;

            while ( time() < $deadline ) {
                $ids = $this->status_repo->get_pending_attachments( 1 );
                if ( empty( $ids ) ) {
                    break;
                }

                $id = $ids[0];

                // Stall guard: after a pass an attachment must have no pending
                // rows. Seeing it again means no handler ran — bail out instead
                // of spinning hot until the deadline.
                if ( $id === $last_id ) {
                    error_log( sprintf( '[amnext-io] QueueRunner stalled on attachment #%d — aborting run.', $id ) );
                    break;
                }
                $last_id = $id;

                do_action( 'amnext_io_process_attachment', $id );
            }
        } finally {
            delete_option( self::LOCK_OPTION );
        }

        $this->chain_if_needed();
    }

    /**
     * Every 5 minutes: recover stuck rows, finalize half-committed attachments,
     * restart the runner if pending work exists.
     */
    public function watchdog(): void {
        if ( $this->is_paused() ) {
            return;
        }

        $released = $this->status_repo->release_stale( self::STALE_MINUTES, self::MAX_ATTEMPTS );
        if ( $released['failed'] > 0 || $released['requeued'] > 0 ) {
            error_log( sprintf(
                '[amnext-io] Watchdog: %d stale rows requeued, %d permanently failed.',
                $released['requeued'],
                $released['failed']
            ) );
        }

        // Finalize attachments where a worker died between conversion and
        // metadata rewrite. Recently attempted IDs are skipped for a while so
        // permanently unfinalizable attachments (full-size encode failed —
        // repair is the fix for those) don't hot-loop every 5 minutes.
        $recent     = get_transient( self::FINALIZE_TRANSIENT );
        $recent     = is_array( $recent ) ? $recent : [];
        $candidates = $this->status_repo->get_attachments_needing_finalize( 20 );
        $todo       = array_slice( array_values( array_diff( $candidates, $recent ) ), 0, 10 );

        foreach ( $todo as $id ) {
            do_action( 'amnext_io_process_attachment', $id );
        }

        if ( ! empty( $todo ) ) {
            $recent = array_slice( array_unique( array_merge( $recent, $todo ) ), -200 );
            set_transient( self::FINALIZE_TRANSIENT, $recent, 6 * HOUR_IN_SECONDS );
        }

        $this->chain_if_needed();
    }

    /**
     * Schedule the next runner event when pending rows exist.
     */
    private function chain_if_needed(): void {
        if ( $this->is_paused() ) {
            return;
        }

        if ( empty( $this->status_repo->get_pending_attachments( 1 ) ) ) {
            return;
        }

        if ( ! wp_next_scheduled( self::RUN_HOOK ) ) {
            wp_schedule_single_event( time() + self::CHAIN_DELAY, self::RUN_HOOK );
        }

        if ( function_exists( 'spawn_cron' ) ) {
            spawn_cron();
        }
    }

    /**
     * Option-based lock: add_option is atomic (fails if the key exists).
     * A lock older than LOCK_TTL belongs to a dead runner and is stolen.
     */
    private function acquire_lock(): bool {
        if ( add_option( self::LOCK_OPTION, (string) time(), '', 'no' ) ) {
            return true;
        }

        $ts = (int) get_option( self::LOCK_OPTION, 0 );
        if ( $ts > 0 && ( time() - $ts ) > self::LOCK_TTL ) {
            update_option( self::LOCK_OPTION, (string) time(), false );
            return true;
        }

        return false;
    }

    /**
     * Stay well under PHP's max_execution_time; encodes started inside the
     * budget may still run past it (each has its own 30s BinaryRunner cap).
     */
    private function time_budget(): int {
        $max = (int) ini_get( 'max_execution_time' );
        if ( $max <= 0 ) {
            return self::TIME_BUDGET; // Unlimited (CLI/cron) — use the default.
        }
        return max( 5, min( self::TIME_BUDGET, $max - 10 ) );
    }
}
