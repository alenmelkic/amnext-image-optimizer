<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Editor;

/**
 * Block editor integration: persistent "images still optimizing" warning
 * notice + pre-publish panel listing unconverted images.
 *
 * Plain JS (no build step) — see assets/pre-publish.js.
 */
final class EditorAssets {

    public function register(): void {
        add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue' ] );
    }

    public function enqueue(): void {
        wp_enqueue_script(
            'amnext-io-editor',
            AMNEXT_IO_URL . 'src/Editor/assets/pre-publish.js',
            [ 'wp-plugins', 'wp-edit-post', 'wp-data', 'wp-element', 'wp-components', 'wp-api-fetch' ],
            AMNEXT_IO_VERSION,
            true
        );
    }
}
