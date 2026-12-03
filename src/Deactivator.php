<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Runs on plugin deactivation.
 *
 * Cancels scheduled batch jobs but preserves all data (DB table, options, variants).
 */
final class Deactivator {

    public static function deactivate(): void {
        self::cancel_action_scheduler_jobs();
        self::clear_batch_running_flag();
    }

    private static function cancel_action_scheduler_jobs(): void {
        // Cancel Action Scheduler jobs if available.
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( 'amnext_io_convert_attachment' );
            as_unschedule_all_actions( 'amnext_io_batch_chunk' );
        }

        // Also clear wp-cron fallback + queue runner/watchdog events.
        wp_clear_scheduled_hook( 'amnext_io_convert_attachment' );
        wp_clear_scheduled_hook( 'amnext_io_batch_chunk' );
        wp_clear_scheduled_hook( 'amnext_io_process_attachment' );
        wp_clear_scheduled_hook( 'amnext_io_run_queue' );
        wp_clear_scheduled_hook( 'amnext_io_watchdog' );
    }

    private static function clear_batch_running_flag(): void {
        delete_option( 'amnext_io_batch_running' );
        delete_option( 'amnext_io_runner_lock' );
        delete_option( 'amnext_io_queue_paused' );
    }
}
