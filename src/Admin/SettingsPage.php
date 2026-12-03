<?php

declare(strict_types=1);

namespace AMNext\ImageOptimizer\Admin;

use AMNext\ImageOptimizer\BinaryDetector;
use AMNext\ImageOptimizer\Batch\BatchProcessor;
use AMNext\ImageOptimizer\Repository\StatusRepository;

/**
 * Admin settings page: Settings → amNext Image Optimizer.
 *
 * Registers the menu item, settings, and enqueues assets.
 * Rendering delegated to DashboardRenderer.
 */
final class SettingsPage {

    private const MENU_SLUG   = 'amnext-image-optimizer';
    private const OPTION_NAME = 'amnext_io_settings';
    private const PAGE_HOOK   = 'settings_page_amnext-image-optimizer';

    private BinaryDetector $detector;
    private StatusRepository $status_repo;
    private BatchProcessor $batch;

    public function __construct( BinaryDetector $detector, StatusRepository $status_repo, BatchProcessor $batch ) {
        $this->detector    = $detector;
        $this->status_repo = $status_repo;
        $this->batch       = $batch;
    }

    public function register(): void {
        add_action( 'admin_menu', [ $this, 'add_menu' ] );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'wp_ajax_amnext_io_clear_status', [ $this, 'ajax_clear_status' ] );
        add_action( 'admin_notices', [ $this, 'activation_notice' ] );
    }

    public function add_menu(): void {
        add_options_page(
            __( 'amNext Image Optimizer', 'amnext-image-optimizer' ),
            __( 'amNext Image Optimizer', 'amnext-image-optimizer' ),
            'manage_options',
            self::MENU_SLUG,
            [ $this, 'render_page' ]
        );
    }

    public function register_settings(): void {
        register_setting(
            'amnext_io_settings_group',
            self::OPTION_NAME,
            [
                'type'              => 'array',
                'sanitize_callback' => [ $this, 'sanitize_settings' ],
                'default'           => self::defaults(),
            ]
        );
    }

    /**
     * Enqueue admin CSS + JS only on our settings page.
     */
    public function enqueue_assets( string $hook_suffix ): void {
        if ( $hook_suffix !== self::PAGE_HOOK ) {
            return;
        }

        wp_enqueue_style(
            'amnext-io-admin',
            AMNEXT_IO_URL . 'src/Admin/assets/admin.css',
            [],
            AMNEXT_IO_VERSION
        );

        wp_enqueue_script(
            'amnext-io-admin',
            AMNEXT_IO_URL . 'src/Admin/assets/admin.js',
            [],
            AMNEXT_IO_VERSION,
            true
        );

        wp_localize_script( 'amnext-io-admin', 'AmnextIO', [
            'restUrl'         => esc_url_raw( rest_url( 'amnext-io/v1/' ) ),
            'nonce'           => wp_create_nonce( 'wp_rest' ),
            'clearStatusNonce' => wp_create_nonce( 'amnext_io_clear_status' ),
        ] );
    }

    /**
     * Render the settings page — delegates to DashboardRenderer.
     */
    public function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions.', 'amnext-image-optimizer' ) );
        }

        $renderer = new DashboardRenderer(
            $this->detector,
            $this->status_repo,
            $this->batch
        );

        $renderer->render();
    }

    /**
     * Sanitize and validate settings on save.
     */
    public function sanitize_settings( mixed $input ): array {
        if ( ! is_array( $input ) ) {
            $input = [];
        }

        $defaults = self::defaults();

        return [
            'enable_avif'          => ! empty( $input['enable_avif'] ),
            'enable_webp'          => ! empty( $input['enable_webp'] ),
            'avif_quality'         => self::clamp_int( $input['avif_quality'] ?? $defaults['avif_quality'], 30, 90 ),
            'avif_effort'          => self::clamp_int( $input['avif_effort'] ?? $defaults['avif_effort'], 0, 10 ),
            'webp_quality'         => self::clamp_int( $input['webp_quality'] ?? $defaults['webp_quality'], 30, 95 ),
            'skip_filesize_kb'     => self::clamp_int( $input['skip_filesize_kb'] ?? $defaults['skip_filesize_kb'], 0, 500 ),
            'skip_dimension_px'    => self::clamp_int( $input['skip_dimension_px'] ?? $defaults['skip_dimension_px'], 0, 1000 ),
            'disable_default_sizes' => ! empty( $input['disable_default_sizes'] ),
            'cleanup_legacy_sizes'  => ! empty( $input['cleanup_legacy_sizes'] ),
            'primary_webp_with_archive'     => ! empty( $input['primary_webp_with_archive'] ),
            'cwebp_path'           => self::validate_binary_path( $input['cwebp_path'] ?? '', 'cwebp' ),
            'avifenc_path'         => self::validate_binary_path( $input['avifenc_path'] ?? '', 'avifenc' ),
        ];
    }

    /**
     * Validate a user-supplied binary path.
     *
     * Requirements:
     *  - Must be an absolute path (starts with / on Unix, drive letter on Windows)
     *  - Basename must match the expected binary name (with optional .exe suffix)
     *  - Rejects path traversal sequences
     */
    private static function validate_binary_path( string $path, string $expected_name ): string {
        $path = sanitize_text_field( $path );
        if ( $path === '' ) {
            return '';
        }

        // Reject path traversal.
        if ( str_contains( $path, '..' ) ) {
            return '';
        }

        // Must be absolute: starts with / (Unix) or C:\ (Windows).
        $is_absolute = str_starts_with( $path, '/' )
            || preg_match( '/^[A-Za-z]:[\\\\\/]/', $path );
        if ( ! $is_absolute ) {
            return '';
        }

        // Basename must match expected binary name (allow .exe suffix on Windows).
        $basename = basename( $path );
        $allowed  = [ $expected_name, $expected_name . '.exe' ];
        if ( ! in_array( $basename, $allowed, true ) ) {
            return '';
        }

        return $path;
    }

    /**
     * AJAX handler: Clear Status Table.
     */
    public function ajax_clear_status(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Permission denied.', 403 );
        }

        // Verify dedicated nonce for this action.
        if ( ! check_ajax_referer( 'amnext_io_clear_status', '_wpnonce', false ) ) {
            wp_send_json_error( 'Invalid security token.', 403 );
        }

        $cleared = $this->status_repo->clear_all();
        wp_send_json_success( sprintf( 'Status table cleared. %d rows removed.', $cleared ) );
    }

    /**
     * Show one-time activation notice.
     */
    public function activation_notice(): void {
        if ( ! get_transient( 'amnext_io_activation_notice' ) ) {
            return;
        }

        delete_transient( 'amnext_io_activation_notice' );

        $url = admin_url( 'options-general.php?page=amnext-image-optimizer' );
        printf(
            '<div class="notice notice-info is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
            esc_html__( 'amNext Image Optimizer activated. Custom image sizes registered.', 'amnext-image-optimizer' ),
            esc_url( $url ),
            esc_html__( 'Go to Settings to start batch processing.', 'amnext-image-optimizer' )
        );
    }

    /**
     * Default option values.
     */
    public static function defaults(): array {
        return [
            'enable_avif'       => true,
            'enable_webp'       => true,
            'avif_quality'      => 65,
            'avif_effort'       => 6,
            'webp_quality'      => 80,
            'skip_filesize_kb'  => 10,
            'skip_dimension_px' => 200,
            'disable_default_sizes' => true,
            'cleanup_legacy_sizes'  => true,
            'primary_webp_with_archive'     => true,
            'cwebp_path'           => '',
            'avifenc_path'         => '',
        ];
    }

    private static function clamp_int( mixed $value, int $min, int $max ): int {
        return max( $min, min( $max, (int) $value ) );
    }
}
