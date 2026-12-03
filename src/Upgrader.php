<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer;

/**
 * Runs schema upgrades when the plugin is updated in place
 * (activation hooks don't fire on plugin file replacement).
 */
final class Upgrader {

    /**
     * Re-run dbDelta when the stored DB version differs from the code version.
     * Activator::create_table() is idempotent and stamps amnext_io_db_version.
     */
    public static function maybe_upgrade(): void {
        self::migrate_settings();

        if ( get_option( 'amnext_io_db_version' ) === AMNEXT_IO_VERSION ) {
            return;
        }

        Activator::create_table();
    }

    /**
     * v0.4.0 renamed archive_originals → primary_webp_with_archive, but installs
     * upgraded in place kept the old key: Activator::set_defaults() skips existing
     * options, so the new key stayed absent and MetadataRewriter silently no-oped
     * (converted files on disk, metadata forever .jpg). Seed the new key from the
     * legacy value, defaulting to enabled like a fresh install.
     */
    private static function migrate_settings(): void {
        $settings = get_option( 'amnext_io_settings' );
        if ( ! is_array( $settings ) || array_key_exists( 'primary_webp_with_archive', $settings ) ) {
            return;
        }

        $settings['primary_webp_with_archive'] = array_key_exists( 'archive_originals', $settings )
            ? ! empty( $settings['archive_originals'] )
            : true;
        unset( $settings['archive_originals'] );

        update_option( 'amnext_io_settings', $settings );
    }
}
