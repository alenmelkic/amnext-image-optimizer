<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Runs on plugin activation.
 *
 * Creates the status tracking table and sets default options.
 */
final class Activator {

    public static function activate(): void {
        self::create_table();
        self::set_defaults();
        self::register_image_sizes();
        self::set_activation_notice();
    }

    public static function create_table(): void {
        global $wpdb;

        $table   = $wpdb->prefix . 'amnext_io_status';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            attachment_id BIGINT UNSIGNED NOT NULL,
            size_name VARCHAR(64) NOT NULL,
            format VARCHAR(8) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            error_msg TEXT NULL,
            file_size BIGINT UNSIGNED NULL,
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            claimed_at DATETIME NULL,
            processed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_variant (attachment_id, size_name, format),
            KEY idx_status (status),
            KEY idx_attachment (attachment_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        update_option( 'amnext_io_db_version', AMNEXT_IO_VERSION );
    }

    private static function set_defaults(): void {
        $defaults = [
            'enable_avif'           => true,
            'enable_webp'           => true,
            'avif_quality'          => 65,
            'avif_effort'           => 6,
            'webp_quality'          => 80,
            'skip_filesize_kb'      => 10,
            'skip_dimension_px'     => 200,
            'batch_chunk_size'      => 50,
            'disable_default_sizes' => true,
            'cleanup_legacy_sizes'  => true,
            'primary_webp_with_archive'     => true,
            'cwebp_path'            => '',   // empty = auto-detect
            'avifenc_path'          => '',   // empty = auto-detect
        ];

        // Only set if option doesn't already exist (preserves user settings on reactivation).
        if ( get_option( 'amnext_io_settings' ) === false ) {
            add_option( 'amnext_io_settings', $defaults );
        }
    }

    private static function register_image_sizes(): void {
        SizeManager::register_sizes_static();
    }

    private static function set_activation_notice(): void {
        set_transient( 'amnext_io_activation_notice', true, 300 );
    }
}
