<?php
/**
 * Plugin Name: CRO Buddy for WooCommerce
 * Description: Check your WooCommerce store for conversion opportunities, build funnels, run A/B tests, and track orders and revenue by variant.
 * Version: 0.13.0
 * Requires at least: 7.1
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 11.1
 * Author: Sol J
 * Author URI: https://github.com/solstudioim
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cro-buddy
 *
 * @package CROBuddy
 */

defined( 'ABSPATH' ) || exit;

define( 'CROBUDDY_VERSION', '0.13.0' );
define( 'CROBUDDY_FILE', __FILE__ );
define( 'CROBUDDY_PATH', plugin_dir_path( __FILE__ ) );
define( 'CROBUDDY_URL', plugin_dir_url( __FILE__ ) );

/** Keep missing or unsupported WooCommerce installs out of storefront callbacks. */
function crobuddy_dependency_ready(): bool {
	return class_exists( 'WooCommerce' ) && defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '11.1', '>=' );
}

/** Explain the dependency without blocking access to WordPress administration. */
function crobuddy_dependency_notice(): void {
	$screen = get_current_screen();
	if ( $screen && 'plugins' === $screen->base && current_user_can( 'activate_plugins' ) ) {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'CRO Buddy needs WooCommerce 11.1 or newer. Install or update WooCommerce to enable toolkit features. Your settings are retained.', 'cro-buddy' ) . '</p></div>';
	}
}

/** Wait until all plugin files load, regardless of alphabetical plugin order. */
function crobuddy_load(): void {
	if ( ! crobuddy_dependency_ready() ) {
		add_action( 'admin_notices', 'crobuddy_dependency_notice' );
		add_action( 'network_admin_notices', 'crobuddy_dependency_notice' );
		return;
	}
	require_once CROBUDDY_PATH . 'includes/runtime.php';
}
// WooCommerce loads its Blocks package at plugins_loaded -1; register before it.
add_action( 'plugins_loaded', 'crobuddy_load', -20 );

// WordPress loads a newly activated plugin after plugins_loaded has already run.
if ( did_action( 'plugins_loaded' ) ) {
	crobuddy_load();
}

/** Validate dependencies during activation, then seed defaults without replacing data. */
function crobuddy_activate(): void {
	if ( ! crobuddy_dependency_ready() ) {
		wp_die( esc_html__( 'Install and activate WooCommerce 11.1 or newer before activating CRO Buddy.', 'cro-buddy' ) );
	}
	crobuddy_load();
	crobuddy_activate_runtime();
}
register_activation_hook( __FILE__, 'crobuddy_activate' );

require_once __DIR__ . '/modules/insights/bootstrap.php';
