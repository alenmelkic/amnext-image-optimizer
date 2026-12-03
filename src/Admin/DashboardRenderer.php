<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Admin;

use AMNext\ImageOptimizer\BinaryDetector;
use AMNext\ImageOptimizer\Batch\BatchProcessor;
use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * Renders the admin dashboard HTML.
 *
 * All output escaped. Uses WP admin CSS classes.
 */
final class DashboardRenderer {

    private BinaryDetector $detector;
    private StatusRepository $status_repo;
    private BatchProcessor $batch;

    public function __construct( BinaryDetector $detector, StatusRepository $status_repo, BatchProcessor $batch ) {
        $this->detector    = $detector;
        $this->status_repo = $status_repo;
        $this->batch       = $batch;
    }

    public function render(): void {
        $settings = get_option( 'amnext_io_settings', SettingsPage::defaults() );
        $binaries = $this->detector->get_status_summary();
        $counts   = $this->status_repo->get_counts();
        $failures = $this->status_repo->get_recent_failures( 20 );
        $skipped  = $this->status_repo->get_recent_skipped( 20 );
        $running  = $this->batch->is_running();

        ?>
        <div class="wrap amnext-io-wrap">
            <h1><?php echo esc_html__( 'amNext Image Optimizer', 'amnext-image-optimizer' ); ?></h1>

            <?php settings_errors( 'amnext_io_settings' ); ?>

            <?php $this->render_binary_status( $binaries ); ?>
            <?php $this->render_settings_form( $settings ); ?>
            <?php $this->render_library_status( $counts, $running ); ?>
            <?php $this->render_batch_actions( $running ); ?>
            <?php $this->render_recent_errors( $failures ); ?>
            <?php $this->render_skipped_items( $skipped ); ?>
        </div>
        <?php
    }

    /**
     * Section A: Binary Detection Status.
     */
    private function render_binary_status( array $binaries ): void {
        ?>
        <div class="amnext-io-section">
            <h2><?php echo esc_html__( 'Binary Status', 'amnext-image-optimizer' ); ?></h2>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html__( 'Binary', 'amnext-image-optimizer' ); ?></th>
                        <th><?php echo esc_html__( 'Status', 'amnext-image-optimizer' ); ?></th>
                        <th><?php echo esc_html__( 'Path', 'amnext-image-optimizer' ); ?></th>
                        <th><?php echo esc_html__( 'Version', 'amnext-image-optimizer' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( [ 'cwebp' => 'cwebp (WebP)', 'avifenc' => 'avifenc (AVIF)' ] as $key => $label ) : ?>
                        <?php $info = $binaries[ $key ]; ?>
                        <tr>
                            <td><strong><?php echo esc_html( $label ); ?></strong></td>
                            <td>
                                <?php if ( $info['path'] !== null ) : ?>
                                    <span class="amnext-io-status-ok">&#10003; <?php echo esc_html__( 'Available', 'amnext-image-optimizer' ); ?></span>
                                <?php else : ?>
                                    <span class="amnext-io-status-error">&#10007; <?php echo esc_html__( 'Not Found', 'amnext-image-optimizer' ); ?></span>
                                <?php endif; ?>
                            </td>
                            <td><code><?php echo esc_html( $info['path'] ?? $info['error'] ?? 'N/A' ); ?></code></td>
                            <td><?php echo esc_html( $info['version'] ?? '—' ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /**
     * Section B: Settings Form.
     */
    private function render_settings_form( array $settings ): void {
        ?>
        <div class="amnext-io-section">
            <h2><?php echo esc_html__( 'Settings', 'amnext-image-optimizer' ); ?></h2>
            <form method="post" action="options.php">
                <?php settings_fields( 'amnext_io_settings_group' ); ?>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Enable Formats', 'amnext-image-optimizer' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="amnext_io_settings[enable_avif]" value="1"
                                    <?php checked( ! empty( $settings['enable_avif'] ) ); ?>>
                                <?php echo esc_html__( 'AVIF', 'amnext-image-optimizer' ); ?>
                            </label>
                            <br>
                            <label>
                                <input type="checkbox" name="amnext_io_settings[enable_webp]" value="1"
                                    <?php checked( ! empty( $settings['enable_webp'] ) ); ?>>
                                <?php echo esc_html__( 'WebP', 'amnext-image-optimizer' ); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="amnext_avif_quality"><?php echo esc_html__( 'AVIF Quality', 'amnext-image-optimizer' ); ?></label>
                        </th>
                        <td>
                            <input type="range" id="amnext_avif_quality" name="amnext_io_settings[avif_quality]"
                                min="30" max="90" step="1"
                                value="<?php echo esc_attr( (string) ( $settings['avif_quality'] ?? 65 ) ); ?>"
                                oninput="document.getElementById('amnext_avif_quality_val').textContent=this.value">
                            <span id="amnext_avif_quality_val"><?php echo esc_html( (string) ( $settings['avif_quality'] ?? 65 ) ); ?></span>
                            <p class="description"><?php echo esc_html__( '30 (smallest file) — 90 (highest quality). Default: 65', 'amnext-image-optimizer' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="amnext_avif_effort"><?php echo esc_html__( 'AVIF Effort', 'amnext-image-optimizer' ); ?></label>
                        </th>
                        <td>
                            <input type="range" id="amnext_avif_effort" name="amnext_io_settings[avif_effort]"
                                min="0" max="10" step="1"
                                value="<?php echo esc_attr( (string) ( $settings['avif_effort'] ?? 6 ) ); ?>"
                                oninput="document.getElementById('amnext_avif_effort_val').textContent=this.value">
                            <span id="amnext_avif_effort_val"><?php echo esc_html( (string) ( $settings['avif_effort'] ?? 6 ) ); ?></span>
                            <p class="description"><?php echo esc_html__( '0 (fastest) — 10 (slowest/best compression). Default: 6', 'amnext-image-optimizer' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="amnext_webp_quality"><?php echo esc_html__( 'WebP Quality', 'amnext-image-optimizer' ); ?></label>
                        </th>
                        <td>
                            <input type="range" id="amnext_webp_quality" name="amnext_io_settings[webp_quality]"
                                min="30" max="95" step="1"
                                value="<?php echo esc_attr( (string) ( $settings['webp_quality'] ?? 80 ) ); ?>"
                                oninput="document.getElementById('amnext_webp_quality_val').textContent=this.value">
                            <span id="amnext_webp_quality_val"><?php echo esc_html( (string) ( $settings['webp_quality'] ?? 80 ) ); ?></span>
                            <p class="description"><?php echo esc_html__( '30 (smallest) — 95 (highest). PNGs with transparency use lossless. Default: 80', 'amnext-image-optimizer' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="amnext_skip_kb"><?php echo esc_html__( 'Skip Filesize Threshold', 'amnext-image-optimizer' ); ?></label>
                        </th>
                        <td>
                            <input type="number" id="amnext_skip_kb" name="amnext_io_settings[skip_filesize_kb]"
                                min="0" max="500" step="1"
                                value="<?php echo esc_attr( (string) ( $settings['skip_filesize_kb'] ?? 10 ) ); ?>"
                                class="small-text"> KB
                            <p class="description"><?php echo esc_html__( 'Skip images smaller than this. Default: 10 KB', 'amnext-image-optimizer' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="amnext_skip_px"><?php echo esc_html__( 'Skip Dimension Threshold', 'amnext-image-optimizer' ); ?></label>
                        </th>
                        <td>
                            <input type="number" id="amnext_skip_px" name="amnext_io_settings[skip_dimension_px]"
                                min="0" max="1000" step="1"
                                value="<?php echo esc_attr( (string) ( $settings['skip_dimension_px'] ?? 200 ) ); ?>"
                                class="small-text"> px
                            <p class="description"><?php echo esc_html__( 'Skip images where BOTH dimensions are below this. Default: 200 px', 'amnext-image-optimizer' ); ?></p>
                        </td>
                    </tr>
                </table>

                <h3 class="amnext-io-subsection-title"><?php echo esc_html__( 'Image Size Strategy', 'amnext-image-optimizer' ); ?></h3>
                <p class="description" style="margin-bottom:12px;">
                    <?php echo esc_html__( 'Controls how WordPress generates image sizes. In headless mode, only amnext_* sizes are created (max, standard, tablet, mobile, small).', 'amnext-image-optimizer' ); ?>
                </p>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Disable WP Default Sizes', 'amnext-image-optimizer' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="amnext_io_settings[disable_default_sizes]" value="1"
                                    <?php checked( ! empty( $settings['disable_default_sizes'] ) ); ?>>
                                <?php echo esc_html__( 'Disable WordPress default image sizes', 'amnext-image-optimizer' ); ?>
                            </label>
                            <p class="description">
                                <?php echo esc_html__( 'Prevents WP from generating thumbnail, medium, large, and other default sizes on upload. Only amnext_* sizes will be created. Recommended for headless setups.', 'amnext-image-optimizer' ); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Cleanup Legacy Sizes', 'amnext-image-optimizer' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="amnext_io_settings[cleanup_legacy_sizes]" value="1"
                                    <?php checked( ! empty( $settings['cleanup_legacy_sizes'] ) ); ?>>
                                <?php echo esc_html__( 'Cleanup legacy WP sizes during batch', 'amnext-image-optimizer' ); ?>
                            </label>
                            <p class="description">
                                <?php echo esc_html__( 'Removes thumbnail, medium, large JPG/PNG files that aren\'t amnext sizes. Recommended for headless setups. Disable if other plugins depend on default WP sizes.', 'amnext-image-optimizer' ); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'WebP as Primary', 'amnext-image-optimizer' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="amnext_io_settings[primary_webp_with_archive]" value="1"
                                    <?php checked( ! empty( $settings['primary_webp_with_archive'] ) ); ?>>
                                <?php echo esc_html__( 'Replace originals with WebP and archive originals', 'amnext-image-optimizer' ); ?>
                            </label>
                            <p class="description">
                                <?php echo esc_html__( 'After conversion, WP attachments use the .webp file as primary. Original JPG/PNG is archived to /uploads/originals/. Library, Edit Image, and WP REST API all show WebP natively. Disable to keep originals in place.', 'amnext-image-optimizer' ); ?>
                            </p>
                        </td>
                    </tr>
                </table>

                <h3 class="amnext-io-subsection-title"><?php echo esc_html__( 'Binary Paths', 'amnext-image-optimizer' ); ?></h3>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <label for="amnext_cwebp_path"><?php echo esc_html__( 'cwebp Path (optional)', 'amnext-image-optimizer' ); ?></label>
                        </th>
                        <td>
                            <input type="text" id="amnext_cwebp_path" name="amnext_io_settings[cwebp_path]"
                                value="<?php echo esc_attr( $settings['cwebp_path'] ?? '' ); ?>"
                                class="regular-text" placeholder="/usr/bin/cwebp">
                            <p class="description"><?php echo esc_html__( 'Leave empty for auto-detection.', 'amnext-image-optimizer' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="amnext_avifenc_path"><?php echo esc_html__( 'avifenc Path (optional)', 'amnext-image-optimizer' ); ?></label>
                        </th>
                        <td>
                            <input type="text" id="amnext_avifenc_path" name="amnext_io_settings[avifenc_path]"
                                value="<?php echo esc_attr( $settings['avifenc_path'] ?? '' ); ?>"
                                class="regular-text" placeholder="/usr/bin/avifenc">
                            <p class="description"><?php echo esc_html__( 'Leave empty for auto-detection.', 'amnext-image-optimizer' ); ?></p>
                        </td>
                    </tr>
                </table>

                <?php submit_button( __( 'Save Settings', 'amnext-image-optimizer' ) ); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Section C: Library Status — counts + progress bar.
     */
    private function render_library_status( array $counts, bool $running ): void {
        $total    = $counts['total'];
        $done     = $counts['done'];
        $percent  = $total > 0 ? round( ( $done / $total ) * 100 ) : 0;
        ?>
        <div class="amnext-io-section">
            <h2><?php echo esc_html__( 'Library Status', 'amnext-image-optimizer' ); ?></h2>

            <div class="amnext-io-counts" id="amnext-io-counts">
                <div class="amnext-io-count">
                    <span class="amnext-io-count-num" id="amnext-io-total"><?php echo esc_html( (string) $total ); ?></span>
                    <span class="amnext-io-count-label"><?php echo esc_html__( 'Total', 'amnext-image-optimizer' ); ?></span>
                </div>
                <div class="amnext-io-count amnext-io-count-done">
                    <span class="amnext-io-count-num" id="amnext-io-done"><?php echo esc_html( (string) $done ); ?></span>
                    <span class="amnext-io-count-label"><?php echo esc_html__( 'Done', 'amnext-image-optimizer' ); ?></span>
                </div>
                <div class="amnext-io-count amnext-io-count-pending">
                    <span class="amnext-io-count-num" id="amnext-io-pending"><?php echo esc_html( (string) $counts['pending'] ); ?></span>
                    <span class="amnext-io-count-label"><?php echo esc_html__( 'Pending', 'amnext-image-optimizer' ); ?></span>
                </div>
                <div class="amnext-io-count amnext-io-count-processing">
                    <span class="amnext-io-count-num" id="amnext-io-processing"><?php echo esc_html( (string) $counts['processing'] ); ?></span>
                    <span class="amnext-io-count-label"><?php echo esc_html__( 'Processing', 'amnext-image-optimizer' ); ?></span>
                </div>
                <div class="amnext-io-count amnext-io-count-failed">
                    <span class="amnext-io-count-num" id="amnext-io-failed"><?php echo esc_html( (string) $counts['failed'] ); ?></span>
                    <span class="amnext-io-count-label"><?php echo esc_html__( 'Failed', 'amnext-image-optimizer' ); ?></span>
                </div>
                <div class="amnext-io-count amnext-io-count-skipped">
                    <span class="amnext-io-count-num" id="amnext-io-skipped"><?php echo esc_html( (string) $counts['skipped'] ); ?></span>
                    <span class="amnext-io-count-label"><?php echo esc_html__( 'Skipped', 'amnext-image-optimizer' ); ?></span>
                </div>
            </div>

            <div class="amnext-io-progress-wrap">
                <div class="amnext-io-progress-bar" id="amnext-io-progress-bar"
                     style="width: <?php echo esc_attr( (string) $percent ); ?>%;">
                    <span id="amnext-io-progress-text"><?php echo esc_html( $percent . '%' ); ?></span>
                </div>
            </div>

            <?php if ( $running ) : ?>
                <p class="amnext-io-batch-status" id="amnext-io-batch-status">
                    <span class="spinner is-active" style="float:none;margin:0 4px 0 0;"></span>
                    <?php echo esc_html__( 'Batch is running...', 'amnext-image-optimizer' ); ?>
                </p>
            <?php else : ?>
                <p class="amnext-io-batch-status" id="amnext-io-batch-status"></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Section D: Batch Actions.
     */
    private function render_batch_actions( bool $running ): void {
        ?>
        <div class="amnext-io-section">
            <h2><?php echo esc_html__( 'Batch Actions', 'amnext-image-optimizer' ); ?></h2>

            <div class="amnext-io-actions">
                <button type="button" class="button button-primary" id="amnext-io-btn-start"
                    <?php disabled( $running ); ?>>
                    <?php echo esc_html__( 'Start Batch', 'amnext-image-optimizer' ); ?>
                </button>

                <button type="button" class="button" id="amnext-io-btn-stop"
                    <?php disabled( ! $running ); ?>>
                    <?php echo esc_html__( 'Stop Batch', 'amnext-image-optimizer' ); ?>
                </button>

                <button type="button" class="button" id="amnext-io-btn-retry">
                    <?php echo esc_html__( 'Retry Failed', 'amnext-image-optimizer' ); ?>
                </button>

                <button type="button" class="button amnext-io-btn-danger" id="amnext-io-btn-clear">
                    <?php echo esc_html__( 'Clear Status Table', 'amnext-image-optimizer' ); ?>
                </button>

                <button type="button" class="button amnext-io-btn-danger" id="amnext-io-btn-cleanup-orphaned">
                    <?php echo esc_html__( 'Cleanup Orphaned Files', 'amnext-image-optimizer' ); ?>
                </button>

                <button type="button" class="button" id="amnext-io-btn-repair">
                    <?php echo esc_html__( 'Scan & Repair Broken Images', 'amnext-image-optimizer' ); ?>
                </button>
            </div>

            <div id="amnext-io-action-msg" class="amnext-io-action-msg"></div>
        </div>
        <?php
    }

    /**
     * Section E: Recent Errors.
     */
    private function render_recent_errors( array $failures ): void {
        ?>
        <div class="amnext-io-section">
            <h2><?php echo esc_html__( 'Recent Errors', 'amnext-image-optimizer' ); ?> <small>(<?php echo esc_html__( 'last 20', 'amnext-image-optimizer' ); ?>)</small></h2>

            <?php if ( empty( $failures ) ) : ?>
                <p class="description"><?php echo esc_html__( 'No failures recorded.', 'amnext-image-optimizer' ); ?></p>
            <?php else : ?>
                <table class="widefat striped amnext-io-log-table">
                    <thead>
                        <tr>
                            <th><?php echo esc_html__( 'Attachment', 'amnext-image-optimizer' ); ?></th>
                            <th><?php echo esc_html__( 'Size', 'amnext-image-optimizer' ); ?></th>
                            <th><?php echo esc_html__( 'Format', 'amnext-image-optimizer' ); ?></th>
                            <th><?php echo esc_html__( 'Error', 'amnext-image-optimizer' ); ?></th>
                            <th><?php echo esc_html__( 'Time', 'amnext-image-optimizer' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $failures as $row ) : ?>
                            <tr class="amnext-io-row-failed">
                                <td>
                                    <?php
                                    $edit_link = get_edit_post_link( (int) $row->attachment_id );
                                    if ( $edit_link ) {
                                        printf(
                                            '<a href="%s">#%d</a>',
                                            esc_url( $edit_link ),
                                            (int) $row->attachment_id
                                        );
                                    } else {
                                        printf( '#%d', (int) $row->attachment_id );
                                    }
                                    ?>
                                </td>
                                <td><?php echo esc_html( $row->size_name ); ?></td>
                                <td><?php echo esc_html( strtoupper( $row->format ) ); ?></td>
                                <td><code><?php echo esc_html( $row->error_msg ?? '' ); ?></code></td>
                                <td><?php echo esc_html( $row->processed_at ?? '' ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Section F: Skipped Items.
     */
    private function render_skipped_items( array $skipped ): void {
        ?>
        <div class="amnext-io-section">
            <h2><?php echo esc_html__( 'Skipped Items', 'amnext-image-optimizer' ); ?> <small>(<?php echo esc_html__( 'last 20', 'amnext-image-optimizer' ); ?>)</small></h2>

            <?php if ( empty( $skipped ) ) : ?>
                <p class="description"><?php echo esc_html__( 'No items skipped.', 'amnext-image-optimizer' ); ?></p>
            <?php else : ?>
                <table class="widefat striped amnext-io-log-table">
                    <thead>
                        <tr>
                            <th><?php echo esc_html__( 'Attachment', 'amnext-image-optimizer' ); ?></th>
                            <th><?php echo esc_html__( 'Size', 'amnext-image-optimizer' ); ?></th>
                            <th><?php echo esc_html__( 'Format', 'amnext-image-optimizer' ); ?></th>
                            <th><?php echo esc_html__( 'Reason', 'amnext-image-optimizer' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $skipped as $row ) : ?>
                            <tr class="amnext-io-row-skipped">
                                <td>
                                    <?php
                                    $edit_link = get_edit_post_link( (int) $row->attachment_id );
                                    if ( $edit_link ) {
                                        printf(
                                            '<a href="%s">#%d</a>',
                                            esc_url( $edit_link ),
                                            (int) $row->attachment_id
                                        );
                                    } else {
                                        printf( '#%d', (int) $row->attachment_id );
                                    }
                                    ?>
                                </td>
                                <td><?php echo esc_html( $row->size_name ); ?></td>
                                <td><?php echo esc_html( strtoupper( $row->format ) ); ?></td>
                                <td><?php echo esc_html( $row->error_msg ?? '' ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
}
