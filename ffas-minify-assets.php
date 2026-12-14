<?php
/**
 * Plugin Name: FFAS Minify Assets
 * Description: Minify HTML, CSS, and JavaScript assets with cache-safe controls.
 * Version: 1.0.2
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Fernando Fas
 * Author URI: https://profiles.wordpress.org/fernandofas2909/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ffas-minify-assets
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
define( 'FFASMINIFY_VERSION', '1.0.2' );
define( 'FFASMINIFY_PLUGIN_FILE', __FILE__ );
define( 'FFASMINIFY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FFASMINIFY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
require_once FFASMINIFY_PLUGIN_DIR . 'includes/class-ffasminify-minify-tools.php';
require_once FFASMINIFY_PLUGIN_DIR . 'includes/class-ffasminify-settings-transfer.php';

add_action( 'admin_init', array( 'FFASMINIFY_Minify_Tools', 'register_settings' ) );
add_action( 'admin_post_ffasminify_minify_assets', array( 'FFASMINIFY_Minify_Tools', 'handle_minify' ) );
add_action( 'admin_post_ffasminify_clear_minify', array( 'FFASMINIFY_Minify_Tools', 'handle_clear' ) );
add_filter( 'style_loader_src', array( 'FFASMINIFY_Minify_Tools', 'filter_style_src' ), 20, 2 );
add_filter( 'script_loader_src', array( 'FFASMINIFY_Minify_Tools', 'filter_script_src' ), 20, 2 );
add_filter( 'script_loader_tag', array( 'FFASMINIFY_Minify_Tools', 'filter_script_tag' ), 20, 3 );
add_action( 'wp_before_include_template', array( 'FFASMINIFY_Minify_Tools', 'register_html_filter' ) );
add_action( 'admin_post_ffasminify_clear_minify_files', array( 'FFASMINIFY_Minify_Tools', 'handle_clear_files' ) );
add_action( 'save_post', array( 'FFASMINIFY_Minify_Tools', 'maybe_schedule_regenerate' ), 10, 2 );
add_action( 'ffasminify_minify_regenerate', array( 'FFASMINIFY_Minify_Tools', 'handle_regenerate' ), 10, 1 );
add_action( 'wp_head', array( 'FFASMINIFY_Minify_Tools', 'preload_featured_image' ), 1 );
FFASMINIFY_Settings_Transfer::hooks();

function ffasminify_admin_menu() {
    $title = __( 'FFAS Minify Assets', 'ffas-minify-assets' );
    add_menu_page( $title, $title, 'manage_options', 'ffasminify-minify-tools', array( 'FFASMINIFY_Minify_Tools', 'render_page' ), 'dashicons-admin-tools' );
    $transfer = __( 'Export / Import', 'ffas-minify-assets' );
    add_submenu_page( 'ffasminify-minify-tools', $transfer, $transfer, 'manage_options', 'ffasminify-settings-transfer', array( 'FFASMINIFY_Settings_Transfer', 'render_page' ) );
}
add_action( 'admin_menu', 'ffasminify_admin_menu' );

function ffasminify_admin_assets( $hook ) {
    if ( 'toplevel_page_ffasminify-minify-tools' === $hook ) {
        wp_enqueue_style( 'ffasminify-admin', FFASMINIFY_PLUGIN_URL . 'assets/admin.min.css', array(), FFASMINIFY_VERSION );
    }
}
add_action( 'admin_enqueue_scripts', 'ffasminify_admin_assets' );
