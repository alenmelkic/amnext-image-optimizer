<?php

declare(strict_types=1);

/**
 * Fired when the plugin is uninstalled (deleted via WP admin).
 *
 * - Drops the amnext_io_status table
 * - Removes all amnext_io_* options in a single query
 * - Cancels scheduled Action Scheduler actions
 *
 * Does NOT delete generated .avif/.webp variant files on disk.
 * Admin can remove those manually if desired:
 *   find wp-content/uploads -name "*.avif" -o -name "*.webp" | xargs rm
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// 1. Drop status table.
// Table name is $wpdb->prefix (server config) + fixed suffix — not user input.
$table = $wpdb->prefix . 'amnext_io_status';
$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// 2. Remove all amnext_io_* options in a single query.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        'amnext\_io\_%'
    )
);

// 3. Cancel Action Scheduler actions (if AS is available).
if ( function_exists( 'as_unschedule_all_actions' ) ) {
    as_unschedule_all_actions( 'amnext_io_convert_attachment' );
    as_unschedule_all_actions( 'amnext_io_process_attachment' );
    as_unschedule_all_actions( 'amnext_io_batch_chunk' );
}

// 4. Clear wp-cron fallback hooks.
wp_clear_scheduled_hook( 'amnext_io_convert_attachment' );
wp_clear_scheduled_hook( 'amnext_io_process_attachment' );
