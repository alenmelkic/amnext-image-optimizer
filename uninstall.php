<?php

declare(strict_types=1);

/**
 * Fired when the plugin is uninstalled (deleted via WP admin).
 *
 * Drops the status table and removes all amnext_io_* options.
 * Does NOT delete generated .avif/.webp files — admin can remove those manually.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Drop status table.
$table = $wpdb->prefix . 'amnext_io_status';
$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// Remove options.
delete_option( 'amnext_io_settings' );
delete_option( 'amnext_io_db_version' );
delete_option( 'amnext_io_batch_running' );
