<?php
/**
 * Plugin Name:       amNext Image Optimizer
 * Plugin URI:        https://radiovkladusa.ba
 * Description:       Generates AVIF and WebP variants alongside original uploads for headless Next.js image optimization. Custom amnext_* image sizes with automatic intermediate cleanup.
 * Version:           0.4.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Alen Melkic
 * Author URI:        https://radiovkladusa.ba
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       amnext-image-optimizer
 * Domain Path:       /languages
 */

declare(strict_types=1);

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Plugin constants.
define( 'AMNEXT_IO_VERSION', '0.4.1' );
define( 'AMNEXT_IO_FILE', __FILE__ );
define( 'AMNEXT_IO_DIR', plugin_dir_path( __FILE__ ) );
define( 'AMNEXT_IO_URL', plugin_dir_url( __FILE__ ) );
define( 'AMNEXT_IO_BASENAME', plugin_basename( __FILE__ ) );

// PSR-4 manual autoloader.
spl_autoload_register( static function ( string $class ): void {
    $prefix    = 'AMNext\\ImageOptimizer\\';
    $base_dir  = AMNEXT_IO_DIR . 'src/';

    $len = strlen( $prefix );
    if ( strncmp( $prefix, $class, $len ) !== 0 ) {
        return;
    }

    $relative_class = substr( $class, $len );
    $file           = $base_dir . str_replace( '\\', '/', $relative_class ) . '.php';

    if ( file_exists( $file ) ) {
        require $file;
    }
} );

// Activation / deactivation hooks (must be in main file).
register_activation_hook( __FILE__, [ \AMNext\ImageOptimizer\Activator::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \AMNext\ImageOptimizer\Deactivator::class, 'deactivate' ] );

// Bootstrap the plugin.
add_action( 'plugins_loaded', static function (): void {
    \AMNext\ImageOptimizer\Plugin::instance()->init();
} );
